<?php
/**
 * Auto-link Run Service
 *
 * Bulk internal linking for posts that need inbound links. A run visits
 * every orphan (or every post below the "Suggest Links" threshold), finds
 * inbound suggestions with AIPS_Inbound_Links_Service, and lets
 * AIPS_Autolink_Policy decide per suggestion:
 *
 *  - apply  → inserted immediately (only when Bulk Auto-Linking is enabled
 *             in Settings and the run is not a dry run),
 *  - review → left pending in the review queue,
 *  - skip   → discarded.
 *
 * Runs are a chain of single cron events (TICK_HOOK), so they can be paused,
 * resumed and cancelled between batches. Every inserted link records the run
 * ID, so a whole run can be undone.
 *
 * @package AI_Post_Scheduler
 * @since 3.7.5
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Autolink_Run_Service
 */
class AIPS_Autolink_Run_Service {

	/**
	 * Job store type for runs.
	 */
	const JOB_TYPE = 'autolink_run';

	/**
	 * Cron hook processing one run batch.
	 */
	const TICK_HOOK = 'aips_autolink_run_tick';

	/**
	 * Option holding the current (most recent) run state.
	 */
	const CURRENT_OPTION = 'aips_autolink_current_run';

	/**
	 * Option holding summaries of finished runs.
	 */
	const HISTORY_OPTION = 'aips_autolink_run_history';

	/**
	 * Finished runs kept in history.
	 */
	const HISTORY_LIMIT = 20;

	/**
	 * Target posts processed per tick.
	 */
	const TARGETS_PER_TICK = 5;

	/**
	 * Seconds of work allowed per tick.
	 */
	const TICK_TIME_BUDGET = 20;

	/**
	 * Seconds without progress after which a batch is considered dead. Recovery
	 * fails a run that is silent for 15 minutes, so this must be shorter.
	 */
	const BATCH_TTL = 300;

	/** @var AIPS_Job_Activity_Recorder|null */
	private $activity = null;

	/**
	 * Suggestions generated per target.
	 */
	const SUGGESTIONS_PER_TARGET = 10;

	/**
	 * Scope: posts with no inbound links.
	 */
	const SCOPE_ORPHANS = 'orphans';

	/**
	 * Scope: posts below the "Suggest Links" threshold.
	 */
	const SCOPE_LOW = 'low';

	/**
	 * Scope of the small runs made when an AIPS post is published.
	 */
	const SCOPE_PUBLISH = 'publish';

	/**
	 * Scope: fix a silo (members → pillar, see AIPS_Silo_Service).
	 */
	const SCOPE_SILO = 'silo';

	/**
	 * @var AIPS_Inbound_Links_Service
	 */
	private $inbound;

	/**
	 * @var AIPS_Link_Index_Service
	 */
	private $link_index;

	/**
	 * @var AIPS_Internal_Links_Repository
	 */
	private $links_repo;

	/**
	 * @var AIPS_Autolink_Policy
	 */
	private $policy;

	/**
	 * @var AIPS_Config
	 */
	private $config;

	/**
	 * @var AIPS_Job_Repository
	 */
	private $job_repo;

	/**
	 * @param AIPS_Inbound_Links_Service|null     $inbound    Inbound suggestions.
	 * @param AIPS_Link_Index_Service|null        $link_index Link index.
	 * @param AIPS_Internal_Links_Repository|null $links_repo Suggestions repository.
	 * @param AIPS_Autolink_Policy|null           $policy     Auto-link policy.
	 * @param AIPS_Config|null                    $config     Config.
	 * @param AIPS_Job_Repository|null            $job_repo   Job repository.
	 */
	public function __construct(
		?AIPS_Inbound_Links_Service $inbound = null,
		?AIPS_Link_Index_Service $link_index = null,
		?AIPS_Internal_Links_Repository $links_repo = null,
		?AIPS_Autolink_Policy $policy = null,
		?AIPS_Config $config = null,
		?AIPS_Job_Repository $job_repo = null
	) {
		$container        = AIPS_Container::get_instance();
		$this->link_index = $link_index ?: ($container->has(AIPS_Link_Index_Service::class) ? $container->make(AIPS_Link_Index_Service::class) : new AIPS_Link_Index_Service());
		$this->inbound    = $inbound ?: ($container->has(AIPS_Inbound_Links_Service::class) ? $container->make(AIPS_Inbound_Links_Service::class) : new AIPS_Inbound_Links_Service(null, $this->link_index));
		$this->links_repo = $links_repo ?: new AIPS_Internal_Links_Repository();
		$this->policy     = $policy ?: new AIPS_Autolink_Policy();
		$this->config     = $config ?: AIPS_Config::get_instance();
		$this->job_repo   = $job_repo ?: new AIPS_Job_Repository();
	}

	/**
	 * Start a run.
	 *
	 * @param string $scope   SCOPE_ORPHANS or SCOPE_LOW.
	 * @param bool   $dry_run Only create suggestions for review, even when auto-linking is enabled.
	 * @return array|WP_Error Current run state.
	 */
	public function start(string $scope = self::SCOPE_ORPHANS, bool $dry_run = false) {
		$current = $this->get_current();
		if ($current && in_array($current['status'], array(AIPS_Job_Record::STATUS_RUNNING, 'processing', AIPS_Link_Index_Service::STATUS_PAUSED), true)) {
			return new WP_Error('aips_autolink_run_in_progress', __('An auto-link run is already running or paused. Resume or cancel it first.', 'ai-post-scheduler'));
		}

		if (!$this->link_index->is_built()) {
			return new WP_Error('aips_autolink_no_index', __('Build the link index first so auto-linking knows which posts need links.', 'ai-post-scheduler'));
		}

		$scope   = ($scope === self::SCOPE_LOW) ? self::SCOPE_LOW : self::SCOPE_ORPHANS;
		$below   = ($scope === self::SCOPE_LOW) ? (int) apply_filters('aips_inbound_suggest_below', AIPS_Inbound_Links_Service::SUGGEST_BELOW_INBOUND) : 1;
		$targets = $this->link_index->get_repository()->get_post_ids_with_inbound_below($this->link_index->get_post_types(), $below);

		if (empty($targets)) {
			return new WP_Error('aips_autolink_nothing_to_do', __('No posts need inbound links right now.', 'ai-post-scheduler'));
		}

		$job_id   = wp_generate_uuid4();
		$inserted = $this->job_repo->insert(
			array(
				'job_id'      => $job_id,
				'job_type'    => self::JOB_TYPE,
				'group_name'  => AIPS_Job_Registry::GROUP_INDEXER,
				'status'      => AIPS_Job_Record::STATUS_RUNNING,
				'total'       => count( $targets ),
				'payload'     => array( 'items' => $targets, 'scope' => $scope ),
				'origin'      => array( 'source' => AIPS_Job_Origin::SOURCE_LINK_REPORT ),
				'next_run_at' => time(),
			)
		);
		if (!$inserted) {
			return new WP_Error('aips_autolink_not_saved', __('The auto-link run could not be saved.', 'ai-post-scheduler'));
		}

		$state = array(
			'job_id'      => $job_id,
			'scope'       => $scope,
			'apply'       => !$dry_run && $this->policy->is_enabled(),
			'dry_run'     => $dry_run,
			'user_id'     => get_current_user_id(),
			'started_at'  => time(),
			'finished_at' => 0,
			'status'      => AIPS_Job_Record::STATUS_RUNNING,
			'processed'   => 0,
			'total'       => count($targets),
			'applied'     => 0,
			'review'      => 0,
			'skipped'     => 0,
			'errors'      => 0,
			'reverted'    => false,
			'source_new'  => array(),
		);
		$this->save_current($state);
		$this->schedule_tick($job_id, 0);
		$this->get_activity()->record_action(
			$job_id,
			self::JOB_TYPE,
			AIPS_Job_Activity_Recorder::EVENT_STARTED,
			__('Started.', 'ai-post-scheduler'),
			/* translators: %s: user display name. */
			__('Started by %s.', 'ai-post-scheduler')
		);

		return $this->public_state($state);
	}

	/**
	 * Cron handler: process the next batch of target posts.
	 *
	 * A batch holds a lock until it has exited. Without it, pausing and resuming
	 * a run during a batch would start a second one on the same posts, because
	 * the position is only saved when a batch ends.
	 *
	 * @param string $job_id Run ID.
	 * @return void
	 */
	public function process_tick($job_id): void {
		$job_id = (string) $job_id;
		$lock   = AIPS_Job_Manager::get_slice_lock($job_id);

		if (!AIPS_Lock::acquire_connection($lock, 0, self::BATCH_TTL)) {
			$this->postpone_tick($job_id);
			return;
		}

		// The lock is lost when the database connection drops; the marker is not.
		$marker = new AIPS_Job_Slice_Marker($this->job_repo, $job_id, self::BATCH_TTL);
		try {
			if ($marker->take()) {
				AIPS_Job_Scope::run(
					$job_id,
					function () use ($job_id, $marker) {
						$this->process_batch($job_id, $marker);
					}
				);
			} else {
				$this->postpone_tick($job_id);
			}
		} finally {
			$marker->release();
			AIPS_Lock::release_connection($lock);
		}
	}

	/**
	 * Try a running run again later, because its previous batch is still working.
	 *
	 * @param string $job_id Run ID.
	 * @return void
	 */
	private function postpone_tick(string $job_id): void {
		$job = $this->job_repo->find($job_id);
		if ($job && $job->status === AIPS_Job_Record::STATUS_RUNNING) {
			$this->schedule_tick($job_id, AIPS_Job_Manager::WAIT_SECONDS);
		}
	}

	/**
	 * Process one batch of target posts. The caller holds the run's lock and marker.
	 *
	 * @param string                $job_id Run ID.
	 * @param AIPS_Job_Slice_Marker $marker The batch's marker.
	 * @return void
	 */
	private function process_batch(string $job_id, AIPS_Job_Slice_Marker $marker): void {
		$state = $this->get_raw_current();
		if (!$state || $job_id !== $state['job_id']) {
			return;
		}

		$job = $this->job_repo->find($state['job_id']);
		if (!$job || !in_array($job->status, array(AIPS_Job_Record::STATUS_RUNNING, 'processing'), true)) {
			return;
		}

		// Act as the admin who started the run: content saved from cron is
		// otherwise filtered by kses as an anonymous user, stripping embeds.
		$previous_user = get_current_user_id();
		if (!empty($state['user_id'])) {
			wp_set_current_user((int) $state['user_id']);
		}
		add_filter('aips_content_indexer_skip_post_save', '__return_true');

		$offset  = (int) $job->processed;
		$batch   = array_slice((array) $job->items, $offset, self::TARGETS_PER_TICK);
		$started = microtime(true);
		$done    = 0;

		try {
			foreach ($batch as $target_id) {
				$this->process_target((int) $target_id, $state);
				$done++;

				if (!$marker->refresh() || !$this->save_position($state, $offset + $done)) {
					break;
				}

				if ((microtime(true) - $started) > self::TICK_TIME_BUDGET) {
					break;
				}
			}
		} finally {
			remove_filter('aips_content_indexer_skip_post_save', '__return_true');
			wp_set_current_user($previous_user);
		}

		if ($marker->is_lost()) {
			// The batch that took over owns the run's position and status.
			return;
		}

		$processed          = $offset + $done;
		$state['processed'] = $processed;

		// A run paused during its last batch is done too. One stopped meanwhile stays stopped.
		$open      = array(AIPS_Job_Record::STATUS_RUNNING, 'processing', AIPS_Link_Index_Service::STATUS_PAUSED);
		$completed = $processed >= (int) $job->total
			&& $this->change_job_status($state['job_id'], $open, array('status' => AIPS_Job_Record::STATUS_COMPLETED, 'processed' => $processed, 'finished_at' => time()));

		if ($completed) {
			$state['status']      = AIPS_Job_Record::STATUS_COMPLETED;
			$state['finished_at'] = time();
			$this->save_current($state);
			$this->archive($state);
			$this->get_activity()->record(
				$state['job_id'],
				self::JOB_TYPE,
				AIPS_Job_Activity_Recorder::EVENT_COMPLETED,
				$this->describe_counts($state)
			);
			return;
		}

		// The status is only read here: a pause or stop during the batch must stay.
		$this->job_repo->update($state['job_id'], array('processed' => $processed));
		$latest = $this->job_repo->find($state['job_id']);
		$status = $latest ? $latest->status : AIPS_Job_Record::STATUS_RUNNING;
		if ($status === AIPS_Link_Index_Service::STATUS_CANCELLED) {
			// cancel() has already saved and archived the run.
			return;
		}

		$state['status'] = $status;
		$this->save_current($state);

		if (in_array($status, array(AIPS_Job_Record::STATUS_RUNNING, 'processing'), true)) {
			if (AIPS_Job_Activity_Recorder::is_progress_step($offset, $processed, (int) $job->total)) {
				$this->get_activity()->record($state['job_id'], self::JOB_TYPE, AIPS_Job_Activity_Recorder::EVENT_PROGRESS, $this->describe_counts($state));
			}
			$this->schedule_tick($state['job_id'], min(600, max(0, (int) $this->config->get_option('aips_link_index_batch_delay', 20))));
		}
	}

	/**
	 * Save the position and counts after a target post, so an interrupted batch
	 * repeats at most the post it was working on.
	 *
	 * @param array $state     Run state.
	 * @param int   $processed Target posts checked so far.
	 * @return bool False when the position could not be saved.
	 */
	private function save_position(array $state, int $processed): bool {
		if (!$this->job_repo->update($state['job_id'], array('processed' => $processed))) {
			(new AIPS_Logger())->log(sprintf('Auto-link run %s: the position could not be saved.', $state['job_id']), 'error');
			return false;
		}

		// cancel() has already saved and archived a stopped run.
		$job = $this->job_repo->find($state['job_id']);
		if ($job && in_array($job->status, self::active_statuses(), true)) {
			$state['processed'] = $processed;
			$state['status']    = $job->status;
			$this->save_current($state);
		}

		return true;
	}

	/**
	 * Run inbound linking for a few targets right away (no cron ticks) and
	 * record it in the run history, so it can be undone like any other run.
	 *
	 * Used for generation-time linking. Does not touch the current run slot,
	 * so it can happen while a bulk run is going.
	 *
	 * @param int[]  $target_ids Posts that should receive links.
	 * @param bool   $apply      Insert links the policy approves (false = suggestions only).
	 * @param int    $user_id    User to act as (kses: must be able to post unfiltered HTML).
	 * @param string $scope      Scope label for the history.
	 * @param array  $extra      Extra fields stored with the run (e.g. post_id, post_title).
	 *                           Two keys change the run and are not stored:
	 *                           'only_sources' (source ID => similarity) limits
	 *                           link sources; 'ignore_target_cap' lifts the
	 *                           per-target inbound cap.
	 * @return array Public run state.
	 */
	public function run_now(array $target_ids, bool $apply, int $user_id, string $scope = self::SCOPE_PUBLISH, array $extra = array()): array {
		$target_ids = array_values(array_filter(array_map('absint', $target_ids)));

		$state = array_merge($extra, array(
			'job_id'      => wp_generate_uuid4(), // Fits aips_internal_links.batch_id (varchar 36).
			'scope'       => $scope,
			'apply'       => $apply,
			'dry_run'     => !$apply,
			'user_id'     => $user_id,
			'started_at'  => time(),
			'finished_at' => 0,
			'status'      => AIPS_Job_Record::STATUS_RUNNING,
			'processed'   => 0,
			'total'       => count($target_ids),
			'applied'     => 0,
			'review'      => 0,
			'skipped'     => 0,
			'errors'      => 0,
			'reverted'    => false,
			'source_new'  => array(),
		));

		$previous_user = get_current_user_id();
		if ($user_id > 0) {
			wp_set_current_user($user_id);
		}
		add_filter('aips_content_indexer_skip_post_save', '__return_true');

		try {
			foreach ($target_ids as $target_id) {
				$this->process_target($target_id, $state);
				$state['processed']++;
			}
		} finally {
			remove_filter('aips_content_indexer_skip_post_save', '__return_true');
			wp_set_current_user($previous_user);
		}

		unset($state['only_sources'], $state['ignore_target_cap']);
		$state['status']      = AIPS_Job_Record::STATUS_COMPLETED;
		$state['finished_at'] = time();
		$this->archive($state);

		return $this->public_state($state);
	}

	/**
	 * Pause the running run after its current batch.
	 *
	 * @return bool
	 */
	public function pause(): bool {
		return $this->transition(array(AIPS_Job_Record::STATUS_RUNNING, 'processing'), AIPS_Link_Index_Service::STATUS_PAUSED);
	}

	/**
	 * Resume a paused run.
	 *
	 * @return bool
	 */
	public function resume(): bool {
		if (!$this->transition(array(AIPS_Link_Index_Service::STATUS_PAUSED), AIPS_Job_Record::STATUS_RUNNING)) {
			return false;
		}
		$state = $this->get_raw_current();
		$this->schedule_tick($state['job_id'], 0);
		return true;
	}

	/**
	 * Cancel the running or paused run. Links already inserted stay (use undo).
	 *
	 * @return bool
	 */
	public function cancel(): bool {
		if (!$this->transition(array(AIPS_Job_Record::STATUS_RUNNING, 'processing', AIPS_Link_Index_Service::STATUS_PAUSED), AIPS_Link_Index_Service::STATUS_CANCELLED)) {
			return false;
		}
		$state                = $this->get_raw_current();
		$state['finished_at'] = time();
		$this->save_current($state);
		$this->archive($state);
		return true;
	}

	/**
	 * Undo every link a run inserted.
	 *
	 * @param string $job_id Run ID.
	 * @return array{reverted:int, conflicts:int}|WP_Error
	 */
	public function undo_run(string $job_id) {
		$current = $this->get_raw_current();
		if ($current && $current['job_id'] === $job_id && in_array($current['status'], array(AIPS_Job_Record::STATUS_RUNNING, 'processing', AIPS_Link_Index_Service::STATUS_PAUSED), true)) {
			return new WP_Error('aips_autolink_run_active', __('Cancel the run before undoing it.', 'ai-post-scheduler'));
		}

		$ids = $this->links_repo->get_ids_by_batch($job_id, 'inserted');
		if (empty($ids)) {
			return new WP_Error('aips_autolink_nothing_to_undo', __('This run has no inserted links left to undo.', 'ai-post-scheduler'));
		}

		add_filter('aips_content_indexer_skip_post_save', '__return_true');
		$reverted  = 0;
		$conflicts = 0;

		try {
			foreach ($ids as $id) {
				if (is_wp_error($this->inbound->revert($id))) {
					$conflicts++;
				} else {
					$reverted++;
				}
			}
		} finally {
			remove_filter('aips_content_indexer_skip_post_save', '__return_true');
		}

		$this->mark_reverted($job_id);

		/**
		 * Fires after a run was undone, so features that key off a run's scope
		 * (e.g. AIPS_Publish_Linking_Service, whose one-time "already linked"
		 * flag would otherwise never clear) can react.
		 *
		 * @param array $run Archived run state (job_id, scope, post_id when set, ...).
		 */
		do_action('aips_autolink_run_undone', $this->find_history($job_id));

		return array(
			'reverted'  => $reverted,
			'conflicts' => $conflicts,
		);
	}

	/**
	 * A run's archived record by job ID, or an empty array.
	 *
	 * @param string $job_id Run ID.
	 * @return array
	 */
	private function find_history(string $job_id): array {
		foreach ((array) $this->config->get_option(self::HISTORY_OPTION, array()) as $run) {
			if (isset($run['job_id']) && $run['job_id'] === $job_id) {
				return $run;
			}
		}

		return array();
	}

	/**
	 * Re-queue a running run whose next tick went missing.
	 *
	 * @return void
	 */
	public function ensure_scheduled(): void {
		$state = $this->get_synced_current();
		if ($state && $state['status'] === AIPS_Job_Record::STATUS_RUNNING && !wp_next_scheduled(self::TICK_HOOK, array($state['job_id']))) {
			$this->schedule_tick($state['job_id'], 0);
		}
	}

	/**
	 * Current (most recent) run for the UI, or null.
	 *
	 * @return array|null
	 */
	public function get_current(): ?array {
		$state = $this->get_synced_current();
		return $state ? $this->public_state($state) : null;
	}

	/**
	 * Current run state, brought in line with its job row.
	 *
	 * The run state option and the aips_jobs row are written together, but
	 * the row can change without the option (e.g. the 3.8.0 job migration
	 * copied runs as bulk generation jobs). An active run whose row is gone,
	 * belongs to another job type, or has finished can never tick again, so
	 * it is retired instead of showing as running forever. The legacy
	 * 'processing' status is normalised to 'running'.
	 *
	 * @return array|null
	 */
	private function get_synced_current(): ?array {
		$state = $this->get_raw_current();
		if (!$state || !in_array($state['status'], self::active_statuses(), true)) {
			return $state;
		}

		$job    = $this->job_repo->find($state['job_id']);
		$status = null;

		if ($job && $job->job_type === self::JOB_TYPE) {
			$status = $job->status;
			if ($status === 'processing') {
				$status = AIPS_Job_Record::STATUS_RUNNING;
			}
			if ($status === AIPS_Job_Record::STATUS_PENDING) {
				// Never written by this service; claim it as running so ticks proceed.
				$this->job_repo->update($state['job_id'], array('status' => AIPS_Job_Record::STATUS_RUNNING));
				$status = AIPS_Job_Record::STATUS_RUNNING;
			}
		}

		if (in_array($status, array(AIPS_Job_Record::STATUS_RUNNING, AIPS_Link_Index_Service::STATUS_PAUSED), true)) {
			if ($state['status'] !== $status) {
				$state['status'] = $status;
				$this->save_current($state);
				if ($status !== AIPS_Job_Record::STATUS_RUNNING) {
					wp_clear_scheduled_hook(self::TICK_HOOK, array($state['job_id']));
				}
			}
			return $state;
		}

		// Missing, foreign or finished job row: the run cannot continue.
		$finished = array(AIPS_Job_Record::STATUS_COMPLETED, AIPS_Job_Record::STATUS_CANCELLED, AIPS_Job_Record::STATUS_FAILED);
		$state['status']      = in_array($status, $finished, true) ? $status : AIPS_Job_Record::STATUS_FAILED;
		$state['finished_at'] = time();
		wp_clear_scheduled_hook(self::TICK_HOOK, array($state['job_id']));
		$this->save_current($state);
		$this->archive($state);

		return $state;
	}

	/**
	 * Statuses of a run that is still going (running or paused).
	 *
	 * @return string[]
	 */
	private static function active_statuses(): array {
		return array(AIPS_Job_Record::STATUS_PENDING, AIPS_Job_Record::STATUS_RUNNING, 'processing', AIPS_Link_Index_Service::STATUS_PAUSED);
	}

	/**
	 * Finished runs, newest first.
	 *
	 * @return array[]
	 */
	public function get_history(): array {
		return array_values(array_map(array($this, 'public_state'), (array) $this->config->get_option(self::HISTORY_OPTION, array())));
	}

	/**
	 * Generate suggestions for one target and act on the policy decision.
	 *
	 * @param int   $target_id Target post ID.
	 * @param array $state     Run state (updated in place).
	 * @return void
	 */
	private function process_target(int $target_id, array &$state): void {
		$only   = isset($state['only_sources']) ? (array) $state['only_sources'] : array();
		$result = $this->inbound->generate_for_target($target_id, $only ? count($only) : self::SUGGESTIONS_PER_TARGET, $only);
		if (is_wp_error($result)) {
			$state['skipped']++;
			return;
		}

		$index_repo = $this->link_index->get_repository();
		$added      = 0;

		// One eligible suggestion may have several rows in the same list (rare,
		// but cheaper to guard than to assume); dedupe before the batch query.
		$eligible_ids = array();
		foreach ($result['suggestions'] as $suggestion) {
			$source_id = (int) $suggestion['source_id'];
			if ($suggestion['status'] === 'pending' && (!$only || isset($only[$source_id]))) {
				$eligible_ids[$source_id] = true;
			}
		}
		$counts = $eligible_ids ? $index_repo->get_counts_for_posts(array_keys($eligible_ids)) : array();

		foreach ($result['suggestions'] as $suggestion) {
			if ($suggestion['status'] !== 'pending') {
				continue;
			}

			$source_id = (int) $suggestion['source_id'];
			if ($only && !isset($only[$source_id])) {
				continue;
			}

			$decision = $this->policy->evaluate(
				array(
					'source_post_id' => $source_id,
					'target_post_id' => $target_id,
					'confidence'     => $suggestion['confidence'] / 100,
					'has_anchor'     => $suggestion['anchor'] !== '',
				),
				array(
					'source_internal_links' => isset($counts[$source_id]) ? $counts[$source_id]['outbound'] : 0,
					'source_new_links'      => isset($state['source_new'][$source_id]) ? (int) $state['source_new'][$source_id] : 0,
					'target_new_inbound'    => empty($state['ignore_target_cap']) ? $added : 0,
				)
			);

			if ($decision['decision'] === AIPS_Autolink_Policy::DECISION_SKIP) {
				$this->links_repo->delete($suggestion['id']);
				$state['skipped']++;
				continue;
			}

			if ($decision['decision'] === AIPS_Autolink_Policy::DECISION_APPLY && $state['apply']) {
				$applied = $this->inbound->apply($suggestion['id'], $state['job_id']);
				if (is_wp_error($applied)) {
					$state['errors']++;
					(new AIPS_Logger())->log(
						sprintf(
							'Auto-link run %s: the link from post %d to post %d could not be added: %s',
							$state['job_id'],
							$source_id,
							$target_id,
							$applied->get_error_message()
						),
						'warning'
					);
					continue;
				}
				$state['applied']++;
				$state['source_new'][$source_id] = (isset($state['source_new'][$source_id]) ? (int) $state['source_new'][$source_id] : 0) + 1;
				$added++;
				continue;
			}

			$state['review']++;
		}
	}

	/**
	 * Move the current run between statuses.
	 *
	 * @param string[] $from Allowed current statuses.
	 * @param string   $to   New status.
	 * @return bool
	 */
	private function transition(array $from, string $to): bool {
		$state = $this->get_synced_current();
		if (!$state || !in_array($state['status'], $from, true)) {
			return false;
		}

		// The row of an older run can still say 'processing'.
		if (!$this->change_job_status($state['job_id'], array_unique(array($state['status'], 'processing')), array('status' => $to))) {
			return false;
		}
		$state['status'] = $to;
		$this->save_current($state);

		if (!in_array($to, array(AIPS_Job_Record::STATUS_RUNNING, 'processing'), true)) {
			wp_clear_scheduled_hook(self::TICK_HOOK, array($state['job_id']));
		}

		$this->record_transition($state['job_id'], $to);

		return true;
	}

	/**
	 * Update the job row only while it has one of the given statuses.
	 *
	 * @param string   $job_id Run ID.
	 * @param string[] $from   Statuses the change is allowed from.
	 * @param array    $fields Columns to set.
	 * @return bool
	 */
	private function change_job_status(string $job_id, array $from, array $fields): bool {
		foreach ($from as $status) {
			if ($this->job_repo->update_if_status($job_id, $status, $fields)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What a run has done so far, for its activity.
	 *
	 * @param array $state Run state.
	 * @return string
	 */
	private function describe_counts(array $state): string {
		return sprintf(
			/* translators: 1: posts checked, 2: links added, 3: suggestions left for review, 4: posts or suggestions skipped, 5: links that could not be added. */
			__('Posts checked: %1$s. Links added: %2$s. Left for review: %3$s. Skipped: %4$s. Errors: %5$s.', 'ai-post-scheduler'),
			number_format_i18n((int) $state['processed']),
			number_format_i18n((int) $state['applied']),
			number_format_i18n((int) $state['review']),
			number_format_i18n((int) $state['skipped']),
			number_format_i18n((int) $state['errors'])
		);
	}

	/**
	 * Note a pause, resume or cancel in the run's activity.
	 *
	 * @param string $job_id Run ID.
	 * @param string $to     New status.
	 * @return void
	 */
	private function record_transition(string $job_id, string $to): void {
		if ($to === AIPS_Link_Index_Service::STATUS_PAUSED) {
			$event   = AIPS_Job_Activity_Recorder::EVENT_PAUSED;
			$message = __('Paused.', 'ai-post-scheduler');
			/* translators: %s: user display name. */
			$by      = __('Paused by %s.', 'ai-post-scheduler');
		} elseif ($to === AIPS_Link_Index_Service::STATUS_CANCELLED) {
			$event   = AIPS_Job_Activity_Recorder::EVENT_CANCELLED;
			$message = __('Stopped.', 'ai-post-scheduler');
			/* translators: %s: user display name. */
			$by      = __('Stopped by %s.', 'ai-post-scheduler');
		} else {
			$event   = AIPS_Job_Activity_Recorder::EVENT_RESUMED;
			$message = __('Resumed.', 'ai-post-scheduler');
			/* translators: %s: user display name. */
			$by      = __('Resumed by %s.', 'ai-post-scheduler');
		}

		$this->get_activity()->record_action($job_id, self::JOB_TYPE, $event, $message, $by);
	}

	/**
	 * @return AIPS_Job_Activity_Recorder
	 */
	private function get_activity(): AIPS_Job_Activity_Recorder {
		if ($this->activity === null) {
			$this->activity = new AIPS_Job_Activity_Recorder();
		}

		return $this->activity;
	}

	/**
	 * Add a finished run to history (newest first, capped).
	 *
	 * @param array $state Run state.
	 * @return void
	 */
	private function archive(array $state): void {
		unset($state['source_new']);
		$history = (array) $this->config->get_option(self::HISTORY_OPTION, array());
		$history = array_filter($history, function ($run) use ($state) {
			return isset($run['job_id']) && $run['job_id'] !== $state['job_id'];
		});
		array_unshift($history, $state);
		$this->config->set_option(self::HISTORY_OPTION, array_slice(array_values($history), 0, self::HISTORY_LIMIT), false);
	}

	/**
	 * Flag a run as undone in the current state and history.
	 *
	 * @param string $job_id Run ID.
	 * @return void
	 */
	private function mark_reverted(string $job_id): void {
		$history = (array) $this->config->get_option(self::HISTORY_OPTION, array());
		foreach ($history as &$run) {
			if (isset($run['job_id']) && $run['job_id'] === $job_id) {
				$run['reverted'] = true;
			}
		}
		unset($run);
		$this->config->set_option(self::HISTORY_OPTION, $history, false);

		$state = $this->get_raw_current();
		if ($state && $state['job_id'] === $job_id) {
			$state['reverted'] = true;
			$this->save_current($state);
		}
	}

	/**
	 * @return array|null
	 */
	private function get_raw_current(): ?array {
		$state = $this->config->get_option(self::CURRENT_OPTION, array());
		return (is_array($state) && !empty($state['job_id'])) ? $state : null;
	}

	/**
	 * @param array $state Run state.
	 * @return void
	 */
	private function save_current(array $state): void {
		$this->config->set_option(self::CURRENT_OPTION, $state, false);
	}

	/**
	 * Run state without internal bookkeeping, for the UI.
	 *
	 * @param array $state Raw state.
	 * @return array
	 */
	private function public_state(array $state): array {
		unset($state['source_new'], $state['user_id']);
		return $state;
	}

	/**
	 * @param string $job_id Run ID.
	 * @param int    $delay  Seconds from now.
	 * @return void
	 */
	private function schedule_tick(string $job_id, int $delay): void {
		if ($job_id !== '' && !wp_next_scheduled(self::TICK_HOOK, array($job_id))) {
			wp_schedule_single_event(time() + max(0, $delay), self::TICK_HOOK, array($job_id));
		}
	}
}

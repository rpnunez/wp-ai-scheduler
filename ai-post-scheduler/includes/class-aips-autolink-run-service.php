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
 * Runs execute in slices via AIPS_Job_Manager, so they can be paused,
 * resumed and cancelled between batches. Every inserted link records the run
 * ID, so a whole run can be undone.
 *
 * @package AI_Post_Scheduler
 * @since 3.7.5
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Autolink_Run_Service
 */
class AIPS_Autolink_Run_Service {

	/**
	 * Job store type for runs.
	 */
	const JOB_TYPE = AIPS_Job_Registry::TYPE_AUTOLINK_RUN;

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
	 * @var AIPS_Job_Manager|null
	 */
	private $job_manager;

	/**
	 * @param AIPS_Inbound_Links_Service|null     $inbound     Inbound suggestions.
	 * @param AIPS_Link_Index_Service|null        $link_index  Link index.
	 * @param AIPS_Internal_Links_Repository|null $links_repo  Suggestions repository.
	 * @param AIPS_Autolink_Policy|null           $policy      Auto-link policy.
	 * @param AIPS_Config|null                    $config      Config.
	 * @param AIPS_Job_Repository|null            $job_repo    Job repository.
	 * @param AIPS_Job_Manager|null               $job_manager Job manager.
	 */
	public function __construct(
		?AIPS_Inbound_Links_Service $inbound = null,
		?AIPS_Link_Index_Service $link_index = null,
		?AIPS_Internal_Links_Repository $links_repo = null,
		?AIPS_Autolink_Policy $policy = null,
		?AIPS_Config $config = null,
		?AIPS_Job_Repository $job_repo = null,
		?AIPS_Job_Manager $job_manager = null
	) {
		$container         = AIPS_Container::get_instance();
		$this->link_index  = $link_index ?: ($container->has(AIPS_Link_Index_Service::class) ? $container->make(AIPS_Link_Index_Service::class) : new AIPS_Link_Index_Service());
		$this->inbound     = $inbound ?: ($container->has(AIPS_Inbound_Links_Service::class) ? $container->make(AIPS_Inbound_Links_Service::class) : new AIPS_Inbound_Links_Service(null, $this->link_index));
		$this->links_repo  = $links_repo ?: new AIPS_Internal_Links_Repository();
		$this->policy      = $policy ?: new AIPS_Autolink_Policy();
		$this->config      = $config ?: AIPS_Config::get_instance();
		$this->job_repo    = $job_repo ?: $container->get_job_repository();
		$this->job_manager = $job_manager;
	}

	/**
	 * Lazily resolve AIPS_Job_Manager from the container when not injected.
	 *
	 * @return AIPS_Job_Manager
	 */
	private function get_job_manager(): AIPS_Job_Manager {
		if (null === $this->job_manager) {
			$this->job_manager = AIPS_Container::get_instance()->get_job_manager();
		}

		return $this->job_manager;
	}

	/**
	 * Start a run (backward-compatible alias of start_run()).
	 *
	 * @param string $scope   SCOPE_ORPHANS or SCOPE_LOW.
	 * @param bool   $dry_run Only create suggestions for review, even when auto-linking is enabled.
	 * @return array|WP_Error Current run state.
	 */
	public function start(string $scope = self::SCOPE_ORPHANS, bool $dry_run = false) {
		return $this->start_run($scope, $dry_run);
	}

	/**
	 * Start a run via AIPS_Job_Manager.
	 *
	 * @param string $scope   SCOPE_ORPHANS or SCOPE_LOW.
	 * @param bool   $dry_run Only create suggestions for review, even when auto-linking is enabled.
	 * @return array|WP_Error Current run state.
	 */
	public function start_run(string $scope = self::SCOPE_ORPHANS, bool $dry_run = false) {
		$current = $this->get_current();
		if ($current && in_array($current['status'], array(AIPS_Job_Record::STATUS_PENDING, AIPS_Job_Record::STATUS_RUNNING, 'processing', AIPS_Job_Record::STATUS_PAUSED), true)) {
			return new WP_Error('aips_autolink_run_in_progress', __('An auto-link run is already running or paused. Resume or cancel it first.', 'ai-post-scheduler'));
		}

		$open = $this->job_repo->get_open_jobs(AIPS_Job_Registry::TYPE_AUTOLINK_RUN);
		if (!empty($open)) {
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

		$apply  = !$dry_run && $this->policy->is_enabled();
		$job_id = $this->get_job_manager()->dispatch_batch(
			AIPS_Job_Registry::TYPE_AUTOLINK_RUN,
			$targets,
			array(
				'scope'          => $scope,
				'apply'          => $apply,
				'batch_size'     => self::TARGETS_PER_TICK,
				'user_id'        => get_current_user_id(),
				'defer_schedule' => true,
			)
		);

		$state = array(
			'job_id'      => $job_id,
			'scope'       => $scope,
			'apply'       => $apply,
			'dry_run'     => $dry_run,
			'user_id'     => get_current_user_id(),
			'started_at'  => time(),
			'finished_at' => 0,
			'status'      => AIPS_Job_Record::STATUS_PENDING,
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
		if (!$this->get_job_manager()->schedule_tick($job_id)) {
			$this->get_job_manager()->cancel($job_id);
			$this->config->set_option(self::CURRENT_OPTION, array(), false);
			return new WP_Error('aips_autolink_schedule_failed', __('Could not schedule the auto-link run. Try again.', 'ai-post-scheduler'));
		}

		$latest = $this->get_raw_current();
		return $this->public_state($latest ?: $state);
	}

	/**
	 * Job Manager slice handler: process the next batch of target posts.
	 *
	 * @param AIPS_Job_Context $context Slice execution context.
	 * @return AIPS_Job_Slice_Result
	 */
	public function handle_job_slice(AIPS_Job_Context $context): AIPS_Job_Slice_Result {
		$record  = $context->get_job();
		$job_id  = $record->get_job_id();
		$payload = $record->get_payload();
		$items   = isset($payload['items']) && is_array($payload['items']) ? array_values($payload['items']) : array();
		$cursor  = max(0, $record->get_cursor_id());
		$total   = count($items);

		$state = $this->get_synced_current();
		if ($record->get_job_type() !== self::JOB_TYPE) {
			// 3.8.2 migration could attach an autolink run ID to a bulk job row.
			// Synchronize first so the stale option is retired instead of revived.
			return ($state && $state['job_id'] === $job_id)
				? AIPS_Job_Slice_Result::complete(0, 0, $this->public_state($state))
				: AIPS_Job_Slice_Result::complete();
		}

		if ($state && $state['job_id'] === $job_id && !in_array($state['status'], array(AIPS_Job_Record::STATUS_PENDING, AIPS_Job_Record::STATUS_RUNNING), true)) {
			// A migrated, missing or already-finished job row must not be revived by a slice.
			return AIPS_Job_Slice_Result::complete(0, 0, $this->public_state($state));
		}
		if ($state && $state['job_id'] !== $job_id && in_array($state['status'], self::active_statuses(), true)) {
			// Never replace a different active run when an orphaned tick arrives.
			return AIPS_Job_Slice_Result::complete();
		}
		if (!$state || $state['job_id'] !== $job_id) {
			$scope = isset($payload['scope']) && $payload['scope'] === self::SCOPE_LOW ? self::SCOPE_LOW : self::SCOPE_ORPHANS;
			$apply = isset($payload['apply']) ? (bool) $payload['apply'] : $this->policy->is_enabled();
			$state = array(
				'job_id'      => $job_id,
				'scope'       => $scope,
				'apply'       => $apply,
				'dry_run'     => !$apply,
				'user_id'     => isset($payload['user_id']) ? absint($payload['user_id']) : 0,
				'started_at'  => $record->get_created_at() ?: time(),
				'finished_at' => 0,
				'status'      => AIPS_Job_Record::STATUS_RUNNING,
				'processed'   => $cursor,
				'total'       => $total,
				'applied'     => 0,
				'review'      => 0,
				'skipped'     => 0,
				'errors'      => 0,
				'reverted'    => false,
				'source_new'  => array(),
			);
		}

		if ($cursor >= $total) {
			$state['status']      = AIPS_Job_Record::STATUS_COMPLETED;
			$state['finished_at'] = time();
			$this->save_current($state);
			$this->archive($state);
			return AIPS_Job_Slice_Result::complete(0, 0, $this->public_state($state));
		}

		// Act as the admin who started the run: content saved from cron is
		// otherwise filtered by kses as an anonymous user, stripping embeds.
		$previous_user = get_current_user_id();
		if (!empty($state['user_id'])) {
			wp_set_current_user((int) $state['user_id']);
		}
		add_filter('aips_content_indexer_skip_post_save', '__return_true');

		$batch_size    = max(1, $context->get_batch_size());
		$slice         = array_slice($items, $cursor, $batch_size);
		$done          = 0;
		$errors_before = (int) $state['errors'];
		$started       = microtime(true);

		try {
			foreach ($slice as $target_id) {
				if ($done > 0) {
					$latest = $this->job_repo->find($job_id);
					if (!$latest || ($latest->is_paused() || $latest->is_cancelled()) || $context->should_yield() || (microtime(true) - $started) > self::TICK_TIME_BUDGET) {
						break;
					}
				}
				$this->process_target((int) $target_id, $state);
				$done++;
			}
		} finally {
			remove_filter('aips_content_indexer_skip_post_save', '__return_true');
			wp_set_current_user($previous_user);
		}

		$next               = $cursor + $done;
		$slice_errors       = max(0, (int) $state['errors'] - $errors_before);
		$state['processed'] = $next;

		$latest = $this->job_repo->find($job_id);
		if ($latest && ($latest->is_paused() || $latest->is_cancelled())) {
			$state['status'] = $latest->get_status();
			if ($latest->is_cancelled() && (int) $state['finished_at'] === 0) {
				$state['finished_at'] = time();
				$this->archive($state);
			}
			$this->save_current($state);

			return $next >= $total
				? AIPS_Job_Slice_Result::complete($done, $slice_errors)
				: AIPS_Job_Slice_Result::continue($done, $next, $slice_errors);
		}

		if ($next >= $total) {
			$state['status']      = AIPS_Job_Record::STATUS_COMPLETED;
			$state['finished_at'] = time();
			$this->save_current($state);
			$this->archive($state);

			return AIPS_Job_Slice_Result::complete($done, $slice_errors, $this->public_state($state));
		}

		$state['status'] = AIPS_Job_Record::STATUS_PENDING;
		$this->save_current($state);
		$delay = min(600, max(0, (int) $this->config->get_option('aips_link_index_batch_delay', 20)));

		return AIPS_Job_Slice_Result::continue($done, $next, $slice_errors)->with_retry_delay($delay);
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
		$state  = $this->get_raw_current();
		$job_id = '';

		if ($state && !empty($state['job_id'])) {
			$job = $this->job_repo->find($state['job_id']);
			if ($job && $job->is_active()) {
				$job_id = $job->get_job_id();
			}
		}

		if ('' === $job_id) {
			$active = $this->job_repo->get_active_jobs(AIPS_Job_Registry::TYPE_AUTOLINK_RUN);
			if (!empty($active)) {
				$job_id = $active[0]->get_job_id();
			}
		}

		if ('' === $job_id) {
			return false;
		}

		$ok = $this->get_job_manager()->pause($job_id);
		if ($ok && $state && $state['job_id'] === $job_id) {
			$state['status'] = AIPS_Job_Record::STATUS_PAUSED;
			$this->save_current($state);
		}

		return $ok;
	}

	/**
	 * Resume a paused run.
	 *
	 * @return bool
	 */
	public function resume(): bool {
		$state  = $this->get_raw_current();
		$job_id = '';

		if ($state && !empty($state['job_id'])) {
			$job = $this->job_repo->find($state['job_id']);
			if ($job && $job->is_paused()) {
				$job_id = $job->get_job_id();
			}
		}

		if ('' === $job_id) {
			$paused = $this->job_repo->query(
				array(
					'job_type' => AIPS_Job_Registry::TYPE_AUTOLINK_RUN,
					'status'   => AIPS_Job_Record::STATUS_PAUSED,
				),
				1
			);
			if (!empty($paused)) {
				$job_id = $paused[0]->get_job_id();
			}
		}

		if ('' === $job_id) {
			return false;
		}

		$ok = $this->get_job_manager()->resume($job_id);
		if ($ok && $state && $state['job_id'] === $job_id) {
			$state['status'] = AIPS_Job_Record::STATUS_PENDING;
			$this->save_current($state);
		}

		return $ok;
	}

	/**
	 * Cancel the running or paused run. Links already inserted stay (use undo).
	 *
	 * @return bool
	 */
	public function cancel(): bool {
		$state  = $this->get_raw_current();
		$job_id = '';

		if ($state && !empty($state['job_id'])) {
			$job = $this->job_repo->find($state['job_id']);
			if ($job && ($job->is_active() || $job->is_paused())) {
				$job_id = $job->get_job_id();
			}
		}

		if ('' === $job_id) {
			$open = $this->job_repo->get_open_jobs(AIPS_Job_Registry::TYPE_AUTOLINK_RUN);
			if (!empty($open)) {
				$job_id = $open[0]->get_job_id();
			}
		}

		if ('' === $job_id) {
			return false;
		}

		$ok = $this->get_job_manager()->cancel($job_id);
		if ($ok && $state && $state['job_id'] === $job_id) {
			$state['status']      = AIPS_Job_Record::STATUS_CANCELLED;
			$state['finished_at'] = time();
			$this->save_current($state);
			$this->archive($state);
		}

		return $ok;
	}

	/**
	 * Undo every link a run inserted.
	 *
	 * @param string $job_id Run ID.
	 * @return array{reverted:int, conflicts:int}|WP_Error
	 */
	public function undo_run(string $job_id) {
		$current = $this->get_raw_current();
		$job     = $this->job_repo->find($job_id);
		$status  = $job ? $job->get_status() : (($current && $current['job_id'] === $job_id) ? $current['status'] : '');
		if (in_array($status, array(AIPS_Job_Record::STATUS_PENDING, AIPS_Job_Record::STATUS_RUNNING, 'processing', AIPS_Job_Record::STATUS_PAUSED), true)) {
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
		}

		if (in_array($status, array(AIPS_Job_Record::STATUS_PENDING, AIPS_Job_Record::STATUS_RUNNING, AIPS_Link_Index_Service::STATUS_PAUSED), true)) {
			if ($state['status'] !== $status) {
				$state['status'] = $status;
				$this->save_current($state);
				if ($status === AIPS_Link_Index_Service::STATUS_PAUSED) {
					$this->get_job_manager()->get_cron_backend()->unschedule(
						AIPS_Job_Registry::DEFAULT_TICK_HOOK,
						array($state['job_id'])
					);
				}
			}
			return $state;
		}

		// Missing, foreign or finished job row: the run cannot continue.
		$finished = array(AIPS_Job_Record::STATUS_COMPLETED, AIPS_Job_Record::STATUS_CANCELLED, AIPS_Job_Record::STATUS_FAILED);
		$state['status']      = in_array($status, $finished, true) ? $status : AIPS_Job_Record::STATUS_FAILED;
		$state['finished_at'] = time();
		$this->get_job_manager()->get_cron_backend()->unschedule(
			AIPS_Job_Registry::DEFAULT_TICK_HOOK,
			array($state['job_id'])
		);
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
}

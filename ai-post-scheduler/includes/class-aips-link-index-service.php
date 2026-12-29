<?php
/**
 * Link Index Service
 *
 * Keeps the aips_link_index table in sync with post content: extracts the
 * <a href> links of a post, resolves them to internal/external targets and
 * stores them via AIPS_Link_Index_Repository. Runs on save_post, cleans up
 * on post deletion, and provides a backfill job for existing content.
 *
 * @package AI_Post_Scheduler
 * @since 3.7.4
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Link_Index_Service
 */
class AIPS_Link_Index_Service {

	/**
	 * Bulk batch job type for the backfill.
	 */
	const BACKFILL_JOB_TYPE = 'link_index_backfill';

	/**
	 * Post meta holding the content hash the index was built from.
	 */
	const HASH_META_KEY = '_aips_link_index_hash';

	/**
	 * Option holding the most recent backfill job ID.
	 */
	const BACKFILL_JOB_OPTION = 'aips_link_index_backfill_job';

	/**
	 * Single cron event that processes one scan batch and schedules the next.
	 */
	const SCAN_TICK_HOOK = 'aips_link_index_scan_tick';

	/**
	 * Scan only published posts that have never been indexed.
	 */
	const MODE_MISSING = 'missing';

	/**
	 * Scan published posts modified in the last N days.
	 */
	const MODE_RECENT = 'recent';

	/**
	 * Re-scan every published post.
	 */
	const MODE_ALL = 'all';

	/**
	 * Scan paused by the user; resumable.
	 */
	const STATUS_PAUSED = 'paused';

	/**
	 * Scan cancelled by the user.
	 */
	const STATUS_CANCELLED = 'cancelled';

	/**
	 * Seconds of work allowed per batch before deferring the rest to the next tick.
	 */
	const TICK_TIME_BUDGET = 20;

	/**
	 * @var AIPS_Link_Index_Repository
	 */
	private $repository;

	/**
	 * @var AIPS_Link_Extractor
	 */
	private $extractor;

	/**
	 * @var AIPS_Link_Url_Resolver
	 */
	private $resolver;

	/**
	 * @var AIPS_Config
	 */
	private $config;

	/**
	 * @var AIPS_Job_Repository|null
	 */
	private $job_repo;

	/**
	 * @param AIPS_Link_Index_Repository|null $repository          Link index repository.
	 * @param AIPS_Link_Extractor|null        $extractor           HTML link extractor.
	 * @param AIPS_Link_Url_Resolver|null     $resolver            URL resolver.
	 * @param AIPS_Config|null                $config              Config.
	 * @param AIPS_Job_Repository|null        $job_repo            Job repository.
	 */
	public function __construct(
		?AIPS_Link_Index_Repository $repository = null,
		?AIPS_Link_Extractor $extractor = null,
		?AIPS_Link_Url_Resolver $resolver = null,
		?AIPS_Config $config = null,
		?AIPS_Job_Repository $job_repo = null
	) {
		$this->repository          = $repository ?: new AIPS_Link_Index_Repository();
		$this->extractor           = $extractor ?: new AIPS_Link_Extractor();
		$this->resolver            = $resolver ?: new AIPS_Link_Url_Resolver();
		$this->config              = $config ?: AIPS_Config::get_instance();
		$this->job_repo            = $job_repo;
	}

	/**
	 * @return AIPS_Job_Repository
	 */
	private function get_job_repo(): AIPS_Job_Repository {
		if ($this->job_repo === null) {
			$this->job_repo = AIPS_Container::get_instance()->get_job_repository();
		}
		return $this->job_repo;
	}

	/**
	 * @return AIPS_Job_Manager
	 */
	private function get_job_manager(): AIPS_Job_Manager {
		return AIPS_Container::get_instance()->get_job_manager();
	}

	/**
	 * @return AIPS_Link_Index_Repository
	 */
	public function get_repository(): AIPS_Link_Index_Repository {
		return $this->repository;
	}

	/**
	 * Whether automatic link indexing is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return (bool) $this->config->get_option('aips_link_index_enabled', true);
	}

	/**
	 * Post types whose links are indexed (registered types only).
	 *
	 * @return string[]
	 */
	public function get_post_types(): array {
		$types = (array) $this->config->get_option('aips_link_index_post_types', array('post', 'page'));
		$types = array_values(array_filter(array_map('sanitize_key', $types), 'post_type_exists'));

		return !empty($types) ? $types : array('post');
	}

	/**
	 * Whether the link index has been built (at least one post scanned).
	 *
	 * Uses the scan marker rather than stored links, so a site whose posts
	 * contain no links yet still counts as indexed.
	 *
	 * @return bool
	 */
	public function is_built(): bool {
		$ids = get_posts(array(
			'post_type'              => $this->get_post_types(),
			'post_status'            => 'publish',
			'posts_per_page'         => 1,
			'fields'                 => 'ids',
			'meta_key'               => self::HASH_META_KEY,
			'no_found_rows'          => true,
			'suppress_filters'       => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		));

		return !empty($ids);
	}

	/**
	 * Whether every published in-scope post has been scanned.
	 *
	 * Only then does a missing inbound link mean the post really has none. False
	 * while a first scan is pending, running or paused, and after one that was
	 * cancelled or failed part-way.
	 *
	 * @return bool
	 */
	public function is_complete(): bool {
		if (!$this->is_built()) {
			return false;
		}

		$unscanned = get_posts(array(
			'post_type'              => $this->get_post_types(),
			'post_status'            => 'publish',
			'posts_per_page'         => 1,
			'fields'                 => 'ids',
			'orderby'                => 'none',
			'meta_query'             => array(
				array(
					'key'     => self::HASH_META_KEY,
					'compare' => 'NOT EXISTS',
				),
			),
			'no_found_rows'          => true,
			'suppress_filters'       => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		));

		return empty($unscanned);
	}

	/**
	 * Whether a post's links belong in the index (published, indexed type).
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public function is_post_in_scope(WP_Post $post): bool {
		return $post->post_status === 'publish' && in_array($post->post_type, $this->get_post_types(), true);
	}

	/**
	 * Build (or refresh) the index rows for one post.
	 *
	 * Out-of-scope posts (drafts, trashed, other types) have their rows
	 * removed. In-scope posts are skipped when their content hash matches the
	 * last indexed version unless $force is true.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $force   Re-index even when the content is unchanged.
	 * @return array{status:string, links:int}|WP_Error status is indexed, unchanged or removed.
	 */
	public function index_post(int $post_id, bool $force = false) {
		$post = get_post($post_id);
		if (!$post instanceof WP_Post) {
			return new WP_Error('aips_link_index_post_not_found', __('Post not found.', 'ai-post-scheduler'));
		}

		if (!$this->is_post_in_scope($post)) {
			$this->remove_post($post_id);
			return array('status' => 'removed', 'links' => 0);
		}

		// Index the post as visitors see it: keyword link rules are applied at
		// render time, so include them (and their version in the hash).
		$rules = AIPS_Container::get_instance()->has(AIPS_Link_Rules_Service::class)
			? AIPS_Container::get_instance()->make(AIPS_Link_Rules_Service::class)
			: new AIPS_Link_Rules_Service($this->config);

		/**
		 * Filters extra state mixed into a post's index hash, so render-time
		 * additions (such as a silo's "In this guide" list) trigger re-indexing.
		 *
		 * @param string $salt    Extra state.
		 * @param int    $post_id Post ID.
		 */
		$salt = (string) apply_filters('aips_link_index_hash_salt', '', $post_id);
		$hash = md5((string) $post->post_content . '|rules:' . ($rules->is_enabled() ? $rules->get_version() : 'off') . $salt);
		if (!$force && get_post_meta($post_id, self::HASH_META_KEY, true) === $hash) {
			return array('status' => 'unchanged', 'links' => 0);
		}

		$html    = $rules->apply_to_html((string) $post->post_content, $post_id)['html'];

		/**
		 * Filters the HTML indexed for a post, after keyword link rules, so
		 * links added when the post is displayed are counted.
		 *
		 * @param string $html    HTML to index.
		 * @param int    $post_id Post ID.
		 */
		$html    = (string) apply_filters('aips_link_index_render_html', $html, $post_id);
		$rows    = $this->build_rows($html);
		$written = $this->repository->sync_for_source($post_id, $rows);

		update_post_meta($post_id, self::HASH_META_KEY, $hash);

		return array('status' => 'indexed', 'links' => $written);
	}

	/**
	 * Resolve the links in some HTML into link index rows.
	 *
	 * @param string $html Post content.
	 * @return array[] Rows for AIPS_Link_Index_Repository::sync_for_source().
	 */
	public function build_rows(string $html): array {
		$rows = array();

		foreach ($this->extractor->extract($html) as $link) {
			$resolved = $this->resolver->resolve_link($link['href']);
			if ($resolved === null) {
				continue;
			}

			$rows[] = array_merge(
				$resolved,
				array(
					'anchor_text'      => $link['anchor_text'],
					'rel'              => $link['rel'],
					'is_nofollow'      => $link['is_nofollow'],
					'inserted_by_aips' => $link['inserted_by_aips'],
					'position'         => $link['position'],
				)
			);
		}

		return $rows;
	}

	/**
	 * Remove a post's own rows and forget its content hash.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function remove_post(int $post_id): void {
		$this->repository->delete_for_source($post_id);
		delete_post_meta($post_id, self::HASH_META_KEY);
	}

	/**
	 * save_post handler.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @return void
	 */
	public function on_post_save($post_id, $post): void {
		if (!$post instanceof WP_Post || !$this->is_enabled()) {
			return;
		}

		if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id) || $post->post_type === 'revision') {
			return;
		}

		$this->index_post((int) $post_id);
	}

	/**
	 * before_delete_post handler: drop the post's links and turn links that
	 * point at it into broken internal links.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function on_before_delete_post($post_id): void {
		$post_id = (int) $post_id;
		if ($post_id <= 0 || wp_is_post_revision($post_id)) {
			return;
		}

		$this->repository->delete_for_source($post_id);
		$this->repository->clear_target($post_id);
	}

	/**
	 * Published in-scope post IDs a scan should visit.
	 *
	 * @param string $mode One of the MODE_* constants.
	 * @param int    $days Look-back window for MODE_RECENT.
	 * @return int[]
	 */
	public function get_scan_post_ids(string $mode = self::MODE_ALL, int $days = 30): array {
		$query = array(
			'post_type'              => $this->get_post_types(),
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'suppress_filters'       => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		if ($mode === self::MODE_MISSING) {
			$query['meta_query'] = array(
				array(
					'key'     => self::HASH_META_KEY,
					'compare' => 'NOT EXISTS',
				),
			);
		} elseif ($mode === self::MODE_RECENT) {
			$query['date_query'] = array(
				array(
					'column' => 'post_modified_gmt',
					'after'  => gmdate('Y-m-d H:i:s', time() - max(1, $days) * DAY_IN_SECONDS),
				),
			);
		}

		return array_map('intval', (array) get_posts($query));
	}

	/**
	 * Start a background link scan.
	 *
	 * The scan runs as a unified AIPS_Job_Manager job (type
	 * {@see AIPS_Job_Registry::TYPE_LINK_INDEX_SCAN}): the manager claims each
	 * slice, calls {@see self::handle_job_slice()} to index one batch, and
	 * schedules the next tick, so a scan can be paused, resumed or cancelled at
	 * any batch boundary through the manager. Only MODE_ALL forces a re-parse of
	 * unchanged posts; other modes skip content that has not changed since it
	 * was last indexed.
	 *
	 * @param string $mode MODE_MISSING, MODE_RECENT or MODE_ALL.
	 * @param int    $days Look-back window for MODE_RECENT (1 - 3650).
	 * @param string $source Screen that started the scan (AIPS_Job_Origin::SOURCE_*).
	 * @param string $method Manual or automatic start (AIPS_Generation_Trigger::METHOD_*); empty to detect it.
	 * @return array{job_id:string, total:int, mode:string}|WP_Error
	 */
	public function start_backfill(string $mode = self::MODE_MISSING, int $days = 30, string $source = AIPS_Job_Origin::SOURCE_LINK_REPORT, string $method = '') {
		if (!in_array($mode, array(self::MODE_MISSING, self::MODE_RECENT, self::MODE_ALL), true)) {
			$mode = self::MODE_MISSING;
		}
		$days = min(3650, max(1, $days));

		return AIPS_Job_Type_Lock::run(
			AIPS_Job_Registry::TYPE_LINK_INDEX_SCAN,
			function () use ($mode, $days, $source, $method) {
				$current = $this->get_backfill_status();
				$is_open = $current && in_array($current['status'], array(AIPS_Job_Record::STATUS_PENDING, AIPS_Job_Record::STATUS_RUNNING, self::STATUS_PAUSED), true);
				// An older scan that was retried from the Jobs table is not the current one.
				if ($is_open || !empty($this->get_job_repo()->get_open_jobs(AIPS_Job_Registry::TYPE_LINK_INDEX_SCAN))) {
					return new WP_Error('aips_link_scan_in_progress', __('A link scan is already running or paused. Resume or cancel it first.', 'ai-post-scheduler'));
				}

				$post_ids = $this->get_scan_post_ids($mode, $days);
				if (empty($post_ids)) {
					$message = ($mode === self::MODE_MISSING)
						? __('Every published post is already in the link index.', 'ai-post-scheduler')
						: __('No published posts match this scan.', 'ai-post-scheduler');
					return new WP_Error('aips_link_index_nothing_to_index', $message);
				}

				try {
					$job_id = $this->get_job_manager()->dispatch(
						AIPS_Job_Registry::TYPE_LINK_INDEX_SCAN,
						array(
							'items'   => array_values( $post_ids ),
							'options' => array(
								'mode' => $mode,
								'days' => $days,
							),
						),
						array(
							'total'  => count( $post_ids ),
							'group'  => AIPS_Job_Registry::GROUP_INDEXER,
							'origin' => array( 'source' => $source, 'method' => $method ),
						)
					);
				} catch (RuntimeException $e) {
					return new WP_Error('aips_link_index_dispatch_failed', $e->getMessage());
				}

				$this->config->set_option(self::BACKFILL_JOB_OPTION, $job_id);

				return array(
					'job_id' => $job_id,
					'total'  => count($post_ids),
					'mode'   => $mode,
				);
			}
		);
	}

	/**
	 * Index one batch of a link_index_scan job.
	 *
	 * AIPS_Job_Manager claims the job, calls this handler for each slice, and
	 * schedules the next tick. The payload holds the post IDs to scan under
	 * 'items' and the scan options (mode/days) under 'options'.
	 *
	 * @param AIPS_Job_Context $context
	 * @return AIPS_Job_Slice_Result
	 */
	public function handle_job_slice( AIPS_Job_Context $context ): AIPS_Job_Slice_Result {
		$record = $context->get_job();
		$payload = $record->get_payload();
		$items   = isset( $payload['items'] ) && is_array( $payload['items'] ) ? array_values( $payload['items'] ) : array();
		$cursor  = $record->get_cursor_id();
		$total   = count( $items );

		if ( $cursor >= $total ) {
			return AIPS_Job_Slice_Result::complete();
		}

		$options    = isset( $payload['options'] ) && is_array( $payload['options'] ) ? $payload['options'] : array();
		$force      = ( isset( $options['mode'] ) ? $options['mode'] : '' ) === self::MODE_ALL;
		$batch_size = isset( $payload['batch_size'] ) ? max( 1, (int) $payload['batch_size'] ) : $this->get_batch_size();
		$slice      = array_slice( $items, $cursor, $batch_size );
		$done       = 0;
		$started    = microtime( true );

		foreach ( $slice as $post_id ) {
			if ( $done > 0 && ( $context->should_yield() || ( microtime( true ) - $started ) > self::TICK_TIME_BUDGET ) ) {
				break;
			}

			try {
				$this->index_post( (int) $post_id, $force );
			} catch ( Throwable $e ) {
				( new AIPS_Logger() )->log( sprintf( 'Link index scan: post %d failed: %s', (int) $post_id, $e->getMessage() ), 'warning' );
			}
			$done++;
		}

		$next = $cursor + $done;
		if ( $next >= $total ) {
			return AIPS_Job_Slice_Result::complete( $done, 0 );
		}

		return AIPS_Job_Slice_Result::continue( $done, $next, 0 );
	}

	/**
	 * Pause the running scan after its current batch.
	 *
	 * @return bool True when a running scan was paused.
	 */
	public function pause_backfill(): bool {
		$job_id = $this->get_current_job_id();
		return '' !== $job_id && $this->get_job_manager()->pause($job_id);
	}

	/**
	 * Resume a paused scan from where it stopped.
	 *
	 * @return bool True when a paused scan was resumed.
	 */
	public function resume_backfill(): bool {
		$job_id = $this->get_current_job_id();
		if ('' === $job_id) {
			return false;
		}

		$resumed = AIPS_Job_Type_Lock::run(
			AIPS_Job_Registry::TYPE_LINK_INDEX_SCAN,
			function () use ($job_id) {
				return empty($this->get_job_repo()->get_active_jobs(AIPS_Job_Registry::TYPE_LINK_INDEX_SCAN)) && $this->get_job_manager()->resume($job_id);
			}
		);

		return true === $resumed;
	}

	/**
	 * Cancel the running or paused scan. Posts already scanned stay indexed.
	 *
	 * @return bool True when a scan was cancelled.
	 */
	public function cancel_backfill(): bool {
		$job_id = $this->get_current_job_id();
		return '' !== $job_id && $this->get_job_manager()->cancel($job_id);
	}

	/**
	 * The job ID of the most recent scan, or '' when none has run.
	 *
	 * @return string
	 */
	private function get_current_job_id(): string {
		return (string) $this->config->get_option(self::BACKFILL_JOB_OPTION, '');
	}

	/**
	 * Progress of the most recent scan.
	 *
	 * @return array{job_id:string, status:string, processed:int, total:int, mode:string, days:int}|null Null when no scan has run.
	 */
	public function get_backfill_status(): ?array {
		$job_id = (string) $this->config->get_option(self::BACKFILL_JOB_OPTION, '');
		if ($job_id === '') {
			return null;
		}

		$job = $this->get_job_repo()->find($job_id);
		if (!$job) {
			return null;
		}

		return array(
			'job_id'    => $job_id,
			'status'    => (string) $job->status,
			'processed' => (int) $job->processed,
			'total'     => (int) $job->total,
			'mode'      => isset($job->options['mode']) ? (string) $job->options['mode'] : self::MODE_ALL,
			'days'      => isset($job->options['days']) ? (int) $job->options['days'] : 0,
		);
	}

	/**
	 * Posts indexed per scan batch (setting, 10 - 500).
	 *
	 * @return int
	 */
	private function get_batch_size(): int {
		return min(500, max(10, (int) $this->config->get_option('aips_link_index_batch_size', 50)));
	}
}


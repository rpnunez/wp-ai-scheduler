<?php
/**
 * Background Jobs controller.
 *
 * AJAX endpoints behind the Jobs panel on Diagnostics → Background Processes:
 * a filterable, paginated list of every row in `wp_aips_jobs`, a detail view,
 * and per-job Pause / Resume / Cancel / Retry.
 *
 * Per-job actions are offered only for job types registered in
 * AIPS_Job_Registry. Rows of other types (for example `link_index_backfill`,
 * which runs on its own hook and state machine) are read-only here and are
 * controlled from their process row instead.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Background_Jobs_Controller {

	/** Nonce shared with the Background Processes page. */
	const NONCE_ACTION = AIPS_Background_Processes_Controller::NONCE_ACTION;

	const PER_PAGE_DEFAULT = 25;
	const PER_PAGE_MAX     = 100;

	/** Error messages longer than this are truncated in list rows. */
	const LIST_ERROR_MAX_CHARS = 300;

	/** Status pill keys and the job statuses each one selects. */
	const STATUS_FILTER_ALL  = 'all';
	const STATUS_FILTER_OPEN = 'open';

	/** @var AIPS_Job_Manager */
	private $job_manager;

	/** @var AIPS_Job_Repository */
	private $job_repo;

	/** @var AIPS_Job_Registry */
	private $registry;

	/** @var AIPS_Background_Processes_Controller */
	private $processes;

	/** @var AIPS_Job_Origin */
	private $origin;

	/** @var AIPS_Job_Timeline_Service|null */
	private $timeline;

	/** @var array<string,array{key:string,label:string}>|null job_type => owning process */
	private $process_by_type = null;

	/**
	 * @param AIPS_Job_Manager|null                     $job_manager
	 * @param AIPS_Job_Repository|null                  $job_repo
	 * @param AIPS_Job_Registry|null                    $registry
	 * @param AIPS_Background_Processes_Controller|null $processes
	 * @param AIPS_Job_Timeline_Service|null            $timeline
	 */
	public function __construct(
		?AIPS_Job_Manager $job_manager = null,
		?AIPS_Job_Repository $job_repo = null,
		?AIPS_Job_Registry $registry = null,
		?AIPS_Background_Processes_Controller $processes = null,
		?AIPS_Job_Timeline_Service $timeline = null
	) {
		$container         = AIPS_Container::get_instance();
		$this->job_manager = $job_manager ?: $container->get_job_manager();
		$this->job_repo    = $job_repo ?: $container->get_job_repository();
		$this->registry    = $registry ?: $container->get_job_registry();
		$this->processes   = $processes ?: $container->make( AIPS_Background_Processes_Controller::class );
		$this->timeline    = $timeline;
		$this->origin      = new AIPS_Job_Origin();

		add_action( 'wp_ajax_aips_jobs_query', array( $this, 'ajax_query' ) );
		add_action( 'wp_ajax_aips_jobs_get', array( $this, 'ajax_get' ) );
		add_action( 'wp_ajax_aips_jobs_pause', array( $this, 'ajax_pause' ) );
		add_action( 'wp_ajax_aips_jobs_resume', array( $this, 'ajax_resume' ) );
		add_action( 'wp_ajax_aips_jobs_cancel', array( $this, 'ajax_cancel' ) );
		add_action( 'wp_ajax_aips_jobs_retry', array( $this, 'ajax_retry' ) );
	}

	// -------------------------------------------------------------------------
	// Vocabulary
	// -------------------------------------------------------------------------

	/**
	 * Every job status, in display order.
	 *
	 * @return string[]
	 */
	public static function get_job_statuses(): array {
		return array(
			AIPS_Job_Record::STATUS_RUNNING,
			AIPS_Job_Record::STATUS_PENDING,
			AIPS_Job_Record::STATUS_PAUSED,
			AIPS_Job_Record::STATUS_FAILED,
			AIPS_Job_Record::STATUS_COMPLETED,
			AIPS_Job_Record::STATUS_CANCELLED,
		);
	}

	/**
	 * Statuses that still occupy a slot (can be cancelled).
	 *
	 * @return string[]
	 */
	public static function get_open_statuses(): array {
		return array( AIPS_Job_Record::STATUS_PENDING, AIPS_Job_Record::STATUS_RUNNING, AIPS_Job_Record::STATUS_PAUSED );
	}

	/**
	 * Registered job types that must not be retried from the Jobs panel.
	 *
	 * `schedule_post_generation` re-runs the whole schedule rather than resuming:
	 * a manual ("Run now") run always starts fresh, so retrying one that created
	 * some posts before failing creates them again; a cron run has already moved
	 * the schedule's next_run, so a retry finds nothing due and does nothing.
	 * Re-run the schedule from its own screen instead.
	 *
	 * Filterable via `aips_jobs_non_retryable_types`.
	 *
	 * @return string[]
	 */
	public static function get_non_retryable_types(): array {
		$types = (array) apply_filters(
			'aips_jobs_non_retryable_types',
			array( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION )
		);

		return array_values( array_filter( array_map( 'sanitize_key', $types ) ) );
	}

	/**
	 * Job types of which only one job may work at a time.
	 *
	 * Two of them would do the same items twice, so a paused job of these types
	 * cannot be resumed while another one is pending or running, and a failed one
	 * cannot be retried while another one is open. Every place that opens a job of
	 * these types checks and writes inside AIPS_Job_Type_Lock::run().
	 *
	 * @return string[]
	 */
	private static function get_single_run_types(): array {
		return array(
			AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS,
			AIPS_Job_Registry::TYPE_INTERNAL_LINKS_INDEXING,
			AIPS_Job_Registry::TYPE_LINK_INDEX_SCAN,
			AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE,
			AIPS_Job_Registry::TYPE_AFFILIATE_LINKS_SCAN,
			AIPS_Job_Registry::TYPE_OFFER_EXPIRATION,
		);
	}

	/**
	 * Why a failed job of a non-retryable type has no Retry button.
	 *
	 * @return string
	 */
	public static function get_not_retryable_message(): string {
		return __( 'Retry is not available for this job type: it would start the work over and can create duplicate posts. Run it again from the screen that started it (for a schedule, the Schedules screen).', 'ai-post-scheduler' );
	}

	/**
	 * Localized label for every job status.
	 *
	 * @return array<string,string>
	 */
	public static function get_status_labels(): array {
		return array(
			AIPS_Job_Record::STATUS_RUNNING   => __( 'Running', 'ai-post-scheduler' ),
			AIPS_Job_Record::STATUS_PENDING   => __( 'Pending', 'ai-post-scheduler' ),
			AIPS_Job_Record::STATUS_PAUSED    => __( 'Paused', 'ai-post-scheduler' ),
			AIPS_Job_Record::STATUS_FAILED    => __( 'Failed', 'ai-post-scheduler' ),
			AIPS_Job_Record::STATUS_COMPLETED => __( 'Completed', 'ai-post-scheduler' ),
			AIPS_Job_Record::STATUS_CANCELLED => __( 'Stopped', 'ai-post-scheduler' ),
		);
	}

	/**
	 * Status pill keys, in display order, with labels.
	 *
	 * @return array<string,string>
	 */
	public static function get_status_filter_labels(): array {
		return array_merge(
			array(
				self::STATUS_FILTER_ALL  => __( 'All', 'ai-post-scheduler' ),
				self::STATUS_FILTER_OPEN => __( 'Open', 'ai-post-scheduler' ),
			),
			self::get_status_labels()
		);
	}

	/**
	 * Job type filter options: every registered type plus every type a process owns.
	 *
	 * @return array<string,string> job_type => label, sorted by label.
	 */
	public function get_job_type_options(): array {
		$options = array();

		foreach ( $this->registry->get_definitions() as $slug => $definition ) {
			$options[ (string) $slug ] = $this->get_type_label( (string) $slug );
		}

		foreach ( array_keys( $this->get_process_by_type() ) as $slug ) {
			if ( ! isset( $options[ $slug ] ) ) {
				$options[ $slug ] = $this->get_type_label( $slug );
			}
		}

		asort( $options, SORT_NATURAL | SORT_FLAG_CASE );

		return $options;
	}

	/**
	 * Group filter options.
	 *
	 * @return string[]
	 */
	public function get_group_options(): array {
		$groups = $this->registry->get_groups();
		sort( $groups, SORT_NATURAL );
		return $groups;
	}

	/**
	 * Process key → label and job types, for the "View jobs" links.
	 *
	 * @return array<string,array{label:string,job_types:string[]}>
	 */
	public function get_process_directory(): array {
		return $this->processes->get_process_directory();
	}

	// -------------------------------------------------------------------------
	// Query
	// -------------------------------------------------------------------------

	/**
	 * Parse and validate list filters from raw request values.
	 *
	 * Unknown status keys, job types and groups are discarded, so the result
	 * only ever narrows to values the plugin knows about.
	 *
	 * @param array $request Raw (unslashed) request values.
	 * @return array{status:string,job_type:string[],group_name:string,search:string,page:int,per_page:int}
	 */
	public function parse_filters( array $request ): array {
		$status = isset( $request['status'] ) && is_scalar( $request['status'] ) ? sanitize_key( (string) $request['status'] ) : '';
		if ( ! array_key_exists( $status, self::get_status_filter_labels() ) ) {
			$status = self::STATUS_FILTER_ALL;
		}

		$allowed_types = $this->get_job_type_options();
		$raw_types     = isset( $request['job_type'] ) ? (array) $request['job_type'] : array();
		$job_types     = array();
		foreach ( $raw_types as $type ) {
			if ( ! is_scalar( $type ) ) {
				continue;
			}
			$type = sanitize_key( (string) $type );
			if ( '' !== $type && isset( $allowed_types[ $type ] ) ) {
				$job_types[ $type ] = $type;
			}
		}

		$group = isset( $request['group_name'] ) && is_scalar( $request['group_name'] ) ? sanitize_text_field( (string) $request['group_name'] ) : '';
		if ( '' !== $group && ! in_array( $group, $this->get_group_options(), true ) ) {
			$group = '';
		}

		$search = isset( $request['search'] ) && is_scalar( $request['search'] ) ? sanitize_text_field( (string) $request['search'] ) : '';
		$search = function_exists( 'mb_substr' ) ? mb_substr( $search, 0, AIPS_Job_Repository::SEARCH_MAX_LENGTH ) : substr( $search, 0, AIPS_Job_Repository::SEARCH_MAX_LENGTH );

		$page     = isset( $request['page'] ) && is_scalar( $request['page'] ) ? max( 1, absint( $request['page'] ) ) : 1;
		$per_page = isset( $request['per_page'] ) && is_scalar( $request['per_page'] ) ? absint( $request['per_page'] ) : self::PER_PAGE_DEFAULT;
		$per_page = $per_page > 0 ? min( self::PER_PAGE_MAX, $per_page ) : self::PER_PAGE_DEFAULT;

		return array(
			'status'     => $status,
			'job_type'   => array_values( $job_types ),
			'group_name' => $group,
			'search'     => $search,
			'page'       => $page,
			'per_page'   => $per_page,
		);
	}

	/**
	 * Repository filters for parsed list filters.
	 *
	 * @param array $parsed Output of parse_filters().
	 * @return array
	 */
	private function to_repository_filters( array $parsed ): array {
		$filters = array(
			'job_type'   => $parsed['job_type'],
			'group_name' => $parsed['group_name'],
			'search'     => $parsed['search'],
		);

		if ( self::STATUS_FILTER_OPEN === $parsed['status'] ) {
			$filters['status'] = self::get_open_statuses();
		} elseif ( self::STATUS_FILTER_ALL !== $parsed['status'] ) {
			$filters['status'] = $parsed['status'];
		}

		return $filters;
	}

	/**
	 * One page of jobs plus totals and per-status counts.
	 *
	 * @param array $parsed Output of parse_filters().
	 * @return array{jobs:array[],total:int,page:int,per_page:int,total_pages:int,status_counts:array<string,int>,filters:array}
	 */
	public function query_jobs( array $parsed ): array {
		$filters = $this->to_repository_filters( $parsed );
		$total   = $this->job_repo->count( $filters );

		$per_page    = (int) $parsed['per_page'];
		$total_pages = max( 1, (int) ceil( $total / $per_page ) );
		$page        = min( (int) $parsed['page'], $total_pages );

		$records = $total > 0 ? $this->job_repo->query( $filters, $per_page, ( $page - 1 ) * $per_page ) : array();

		$parsed['page'] = $page;
		$this->origin->preload_names( $records );

		return array(
			'jobs'          => array_map( array( $this, 'format_job' ), $records ),
			'total'         => $total,
			'page'          => $page,
			'per_page'      => $per_page,
			'total_pages'   => $total_pages,
			'status_counts' => $this->get_status_counts( $filters ),
			'filters'       => $parsed,
		);
	}

	/**
	 * Counts for every status pill under the given (non-status) filters.
	 *
	 * @param array $filters Repository filters; `status` is ignored.
	 * @return array<string,int> Keyed by status pill key.
	 */
	public function get_status_counts( array $filters = array() ): array {
		$by_status = $this->job_repo->get_status_counts( self::get_job_statuses(), $filters );

		$open = 0;
		foreach ( self::get_open_statuses() as $status ) {
			$open += isset( $by_status[ $status ] ) ? (int) $by_status[ $status ] : 0;
		}

		return array_merge(
			array(
				self::STATUS_FILTER_ALL  => (int) array_sum( $by_status ),
				self::STATUS_FILTER_OPEN => $open,
			),
			$by_status
		);
	}

	// -------------------------------------------------------------------------
	// Formatting
	// -------------------------------------------------------------------------

	/**
	 * List-row representation of a job.
	 *
	 * @param AIPS_Job_Record $job Job.
	 * @return array
	 */
	public function format_job( AIPS_Job_Record $job ): array {
		$type    = $job->get_job_type();
		$status  = $job->get_status();
		$labels  = self::get_status_labels();
		$process = $this->get_process_for_type( $type );
		$managed = $this->registry->has( $type );
		$is_open = in_array( $status, self::get_open_statuses(), true );
		$percent = AIPS_Job_Record::STATUS_COMPLETED === $status ? 100 : (int) min( 100, round( $job->get_progress_percentage() ) );
		$error   = (string) $job->get_error_message();

		$read_only_reason = '';
		if ( AIPS_Autolink_Run_Service::JOB_TYPE === $type ) {
			$read_only_reason = __( 'Auto-link runs are paused, resumed and stopped from the Link Report.', 'ai-post-scheduler' );
		} elseif ( ! $managed ) {
			$read_only_reason = $process
				/* translators: %s: background process name, e.g. "Link Index Scan". */
				? sprintf( __( 'Managed by %s. Use its controls in the Processes table.', 'ai-post-scheduler' ), $process['label'] )
				: __( 'This job type is not managed by the job manager, so it cannot be controlled here.', 'ai-post-scheduler' );
		}

		$is_failed  = AIPS_Job_Record::STATUS_FAILED === $status;
		$retryable  = $managed && ! in_array( $type, self::get_non_retryable_types(), true );
		$retry_note = ( $is_failed && $managed && ! $retryable ) ? self::get_not_retryable_message() : '';

		$row = array(
			'job_id'           => $job->get_job_id(),
			'job_type'         => $type,
			'type_label'       => $this->get_type_label( $type ),
			'group_name'       => $job->get_group_name(),
			'status'           => $status,
			'status_label'     => isset( $labels[ $status ] ) ? $labels[ $status ] : $status,
			'is_open'          => $is_open,
			'processed'        => $job->get_processed(),
			'total'            => $job->get_total(),
			'failed'           => $job->get_failed(),
			'percent'          => max( 0, $percent ),
			'attempts'         => $job->get_attempts(),
			'max_retries'      => $job->get_max_retries(),
			'error_message'    => $this->truncate( $error, self::LIST_ERROR_MAX_CHARS ),
			'has_error'        => '' !== $error,
			'initiated_by'     => $this->origin->describe( $job )['short'],
			'process_key'      => $process ? $process['key'] : '',
			'process_label'    => $process ? $process['label'] : '',
			'is_managed'       => $managed,
			'read_only_reason' => $read_only_reason,
			'can_pause'        => $managed && $job->is_active(),
			'can_resume'       => $managed && $job->is_paused(),
			'can_cancel'       => $managed && $is_open,
			'can_retry'        => $retryable && $is_failed,
			'retry_note'       => $retry_note,
		);

		foreach ( array( 'created_at', 'started_at', 'next_run_at', 'finished_at', 'updated_at' ) as $field ) {
			$getter                       = 'get_' . $field;
			$timestamp                    = (int) $job->$getter();
			$row[ $field ]                = $timestamp;
			$row[ $field . '_display' ] = $this->format_timestamp( $timestamp );
		}

		// Only a pending or running job has a next run; the column keeps the old
		// time after a job is paused or ends.
		if ( ! $job->is_active() ) {
			$row['next_run_at']         = 0;
			$row['next_run_at_display'] = '';
		}

		return $row;
	}

	/**
	 * Detail representation of a job: the list row plus the full error, why it
	 * is waiting, and its history timeline.
	 *
	 * @param AIPS_Job_Record $job Job.
	 * @return array
	 */
	public function format_job_details( AIPS_Job_Record $job ): array {
		$row      = $this->format_job( $job );
		$timeline = $this->get_timeline_service()->get_timeline( $job->get_job_id() );

		$row['initiated_by']      = $this->origin->describe( $job )['full'];
		$row['error_message']     = (string) $job->get_error_message();
		$row['cursor_id']         = $job->get_cursor_id();
		$row['last_activity']     = $this->get_last_activity_text( $job, $timeline['items'] );
		$row['next_run_text']     = $this->get_next_run_text( $job );
		$row['status_note']       = $this->get_status_note( $job );
		$row['timeline']          = $timeline['items'];
		$row['timeline_has_more'] = $timeline['has_more'];
		$row['timeline_failed']   = $timeline['failed'];
		// Jobs created before 3.12.2 have no origin. History written before the
		// upgrade is not linked to them, so their timeline may be incomplete.
		$row['timeline_complete'] = array() !== $job->get_origin();

		return $row;
	}

	/**
	 * When something last happened to a job: a work slice, a status change or a
	 * timeline entry, whichever is newest.
	 *
	 * @param AIPS_Job_Record $job   Job.
	 * @param array           $items Timeline items.
	 * @return string
	 */
	private function get_last_activity_text( AIPS_Job_Record $job, array $items ): string {
		$times = array_merge(
			array( 0, $job->get_last_tick_at(), $job->get_started_at(), $job->get_finished_at() ),
			array_map( 'intval', wp_list_pluck( $items, 'timestamp' ) )
		);

		// Creating the job also sets updated_at, which is not activity yet.
		if ( $job->get_updated_at() > $job->get_created_at() ) {
			$times[] = $job->get_updated_at();
		}

		$latest = max( $times );

		return $latest > 0 ? $this->format_timestamp( $latest ) : __( 'None yet', 'ai-post-scheduler' );
	}

	/**
	 * When a job runs next, or why it does not.
	 *
	 * @param AIPS_Job_Record $job Job.
	 * @return string
	 */
	private function get_next_run_text( AIPS_Job_Record $job ): string {
		switch ( $job->get_status() ) {
			case AIPS_Job_Record::STATUS_RUNNING:
				return __( 'Running now', 'ai-post-scheduler' );
			case AIPS_Job_Record::STATUS_PAUSED:
				return __( 'None: job is paused', 'ai-post-scheduler' );
			case AIPS_Job_Record::STATUS_COMPLETED:
				return __( 'None: job is completed', 'ai-post-scheduler' );
			case AIPS_Job_Record::STATUS_CANCELLED:
				return __( 'None: job was stopped', 'ai-post-scheduler' );
			case AIPS_Job_Record::STATUS_FAILED:
				return __( 'None: job failed', 'ai-post-scheduler' );
		}

		return $job->get_next_run_at() > 0
			? $this->format_timestamp( $job->get_next_run_at() )
			: __( 'Not scheduled', 'ai-post-scheduler' );
	}

	/**
	 * Why a job is paused or waiting. '' when it is running, finished, or due
	 * within AIPS_Job_Manager::WAIT_SECONDS.
	 *
	 * @param AIPS_Job_Record $job Job.
	 * @return string
	 */
	private function get_status_note( AIPS_Job_Record $job ): string {
		if ( $job->is_paused() ) {
			if ( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION === $job->get_job_type() ) {
				return __( 'Paused. The schedule makes no posts until this job is resumed or cancelled.', 'ai-post-scheduler' );
			}

			return AIPS_Background_Processes_Controller::has_used_ai_budget( $job )
				? __( 'Paused because it reached its AI call limit. Resuming it continues without that limit.', 'ai-post-scheduler' )
				: __( 'Paused. It does nothing until it is resumed.', 'ai-post-scheduler' );
		}

		$next_run = $job->get_next_run_at();
		if ( AIPS_Job_Record::STATUS_PENDING !== $job->get_status() || $next_run < AIPS_DateTime::now()->timestamp() + AIPS_Job_Manager::WAIT_SECONDS ) {
			return '';
		}

		$when = $this->format_timestamp( $next_run );
		if ( $job->get_attempts() > 0 ) {
			/* translators: %s: date and time. */
			return sprintf( __( 'The last attempt failed. It tries again at %s.', 'ai-post-scheduler' ), $when );
		}

		$embeddings_started = in_array( $job->get_job_type(), array( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS, AIPS_Job_Registry::TYPE_INTERNAL_LINKS_INDEXING ), true ) && $job->get_started_at() > 0;
		if ( $embeddings_started ) {
			$cooldown = ( new AIPS_Embeddings_Rate_Limiter() )->get_cooldown_status();
			if ( ! empty( $cooldown['is_paused'] ) && ! empty( $cooldown['reason'] ) ) {
				/* translators: 1: reason, 2: date and time. */
				return sprintf( __( 'Waiting: %1$s Next try: %2$s.', 'ai-post-scheduler' ), $cooldown['reason'], $when );
			}
		}

		// Any AI job type can wait for its turn, also on its first tick (started_at stays 0).
		$type_spec = $this->registry->get( $job->get_job_type() );
		$pacing    = AIPS_Config::get_instance()->get_ai_job_delay_seconds();
		if ( $type_spec && $type_spec->uses_ai() && $pacing > 0 && $next_run <= AIPS_DateTime::now()->timestamp() + $pacing + 1 ) {
			/* translators: %s: date and time. */
			return sprintf( __( 'Waiting for the delay between AI background jobs. Next try: %s.', 'ai-post-scheduler' ), $when );
		}

		if ( $embeddings_started ) {
			/* translators: %s: date and time. */
			return sprintf( __( 'Waiting for the embeddings quota. Next try: %s.', 'ai-post-scheduler' ), $when );
		}

		/* translators: %s: date and time. */
		return sprintf( __( 'Waiting to run at %s.', 'ai-post-scheduler' ), $when );
	}

	/**
	 * @return AIPS_Job_Timeline_Service
	 */
	private function get_timeline_service(): AIPS_Job_Timeline_Service {
		if ( null === $this->timeline ) {
			$this->timeline = new AIPS_Job_Timeline_Service();
		}

		return $this->timeline;
	}

	/**
	 * Human label for a job type: the registry label, else the slug made readable
	 * ("link_index_backfill" → "Link index backfill").
	 *
	 * @param string $type Job type slug.
	 * @return string
	 */
	private function get_type_label( string $type ): string {
		$spec = $this->registry->get( $type );
		if ( $spec && '' !== $spec->get_label() ) {
			return $spec->get_label();
		}

		$readable = trim( str_replace( array( '_', '-' ), ' ', $type ) );

		return '' !== $readable ? ucfirst( $readable ) : $type;
	}

	/**
	 * The process that owns a job type, if any.
	 *
	 * @param string $type Job type slug.
	 * @return array{key:string,label:string}|null
	 */
	private function get_process_for_type( string $type ): ?array {
		$map = $this->get_process_by_type();
		return isset( $map[ $type ] ) ? $map[ $type ] : null;
	}

	/**
	 * job_type → owning process, built once per request.
	 *
	 * @return array<string,array{key:string,label:string}>
	 */
	private function get_process_by_type(): array {
		if ( null === $this->process_by_type ) {
			$this->process_by_type = array();
			foreach ( $this->get_process_directory() as $key => $process ) {
				foreach ( $process['job_types'] as $type ) {
					if ( ! isset( $this->process_by_type[ $type ] ) ) {
						$this->process_by_type[ $type ] = array(
							'key'   => (string) $key,
							'label' => (string) $process['label'],
						);
					}
				}
			}
		}

		return $this->process_by_type;
	}

	/**
	 * Site-local date and time for a Unix timestamp, or '' for 0.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	private function format_timestamp( int $timestamp ): string {
		return AIPS_DateTime::formatDisplayOrFallback( $timestamp );
	}

	/**
	 * Truncate text to a character limit with an ellipsis.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Max characters.
	 * @return string
	 */
	private function truncate( string $text, int $limit ): string {
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
		if ( $length <= $limit ) {
			return $text;
		}

		$cut = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit - 1 ) : substr( $text, 0, $limit - 1 );

		return $cut . "\u{2026}";
	}

	// -------------------------------------------------------------------------
	// Actions
	// -------------------------------------------------------------------------

	/**
	 * Detail view of one job.
	 *
	 * @param string $job_id Job ID.
	 * @return array|WP_Error
	 */
	public function get_job_details( string $job_id ) {
		$job = $this->find_job( $job_id );
		if ( is_wp_error( $job ) ) {
			return $job;
		}

		return $this->format_job_details( $job );
	}

	/**
	 * Pause one pending or running, registry-managed job.
	 *
	 * @param string $job_id Job ID.
	 * @return array|WP_Error The updated list row.
	 */
	public function pause_job( string $job_id ) {
		$job = $this->find_managed_job( $job_id );
		if ( is_wp_error( $job ) ) {
			return $job;
		}

		if ( ! $job->is_active() ) {
			return new WP_Error( 'aips_job_cannot_pause', __( 'Only pending or running jobs can be paused.', 'ai-post-scheduler' ) );
		}

		if ( ! $this->job_manager->pause( $job->get_job_id() ) ) {
			return new WP_Error( 'aips_job_pause_failed', __( 'The job could not be paused. It may have finished in the meantime.', 'ai-post-scheduler' ) );
		}

		return $this->after_action( $job->get_job_id() );
	}

	/**
	 * Resume one paused, registry-managed job.
	 *
	 * @param string $job_id Job ID.
	 * @return array|WP_Error The updated list row.
	 */
	public function resume_job( string $job_id ) {
		$job = $this->find_managed_job( $job_id );
		if ( is_wp_error( $job ) ) {
			return $job;
		}

		if ( ! $job->is_paused() ) {
			return new WP_Error( 'aips_job_cannot_resume', __( 'Only paused jobs can be resumed.', 'ai-post-scheduler' ) );
		}

		$resumed = $this->run_locked(
			$job->get_job_type(),
			function ( bool $single_run ) use ( $job ) {
				if ( $single_run && ! empty( $this->job_repo->get_active_jobs( $job->get_job_type() ) ) ) {
					return new WP_Error( 'aips_job_type_active', __( 'Another job of this type is already active. Wait for it to finish, or pause or cancel it first.', 'ai-post-scheduler' ) );
				}

				return $this->processes->resume_job( $job )
					?: new WP_Error( 'aips_job_resume_failed', __( 'The job could not be resumed.', 'ai-post-scheduler' ) );
			}
		);

		return is_wp_error( $resumed ) ? $resumed : $this->after_action( $job->get_job_id() );
	}

	/**
	 * Cancel one open, registry-managed job.
	 *
	 * @param string $job_id Job ID.
	 * @return array|WP_Error The updated list row.
	 */
	public function cancel_job( string $job_id ) {
		$job = $this->find_managed_job( $job_id );
		if ( is_wp_error( $job ) ) {
			return $job;
		}

		if ( ! in_array( $job->get_status(), self::get_open_statuses(), true ) ) {
			return new WP_Error( 'aips_job_cannot_cancel', __( 'Only pending, running or paused jobs can be stopped.', 'ai-post-scheduler' ) );
		}

		if ( ! $this->job_manager->cancel( $job->get_job_id() ) ) {
			return new WP_Error( 'aips_job_cancel_failed', __( 'The job could not be stopped. It may have finished in the meantime.', 'ai-post-scheduler' ) );
		}

		return $this->after_action( $job->get_job_id() );
	}

	/**
	 * Retry one failed, registry-managed job.
	 *
	 * @param string $job_id Job ID.
	 * @return array|WP_Error The updated list row.
	 */
	public function retry_job( string $job_id ) {
		$job = $this->find_managed_job( $job_id );
		if ( is_wp_error( $job ) ) {
			return $job;
		}

		if ( in_array( $job->get_job_type(), self::get_non_retryable_types(), true ) ) {
			return new WP_Error( 'aips_job_not_retryable', self::get_not_retryable_message() );
		}

		if ( AIPS_Job_Record::STATUS_FAILED !== $job->get_status() ) {
			return new WP_Error( 'aips_job_cannot_retry', __( 'Only failed jobs can be retried.', 'ai-post-scheduler' ) );
		}

		$retried = $this->run_locked(
			$job->get_job_type(),
			function ( bool $single_run ) use ( $job ) {
				// Paused counts too: resuming that job later would repeat the same items.
				if ( $single_run && ! empty( $this->job_repo->get_open_jobs( $job->get_job_type() ) ) ) {
					return new WP_Error( 'aips_job_type_open', __( 'Another job of this type is pending, running or paused. Let it finish or cancel it before retrying this one.', 'ai-post-scheduler' ) );
				}

				return $this->job_manager->retry( $job->get_job_id() )
					?: new WP_Error( 'aips_job_retry_failed', __( 'The job could not be scheduled for a retry.', 'ai-post-scheduler' ) );
			}
		);

		return is_wp_error( $retried ) ? $retried : $this->after_action( $job->get_job_id() );
	}

	/**
	 * Run a status change, under the type's lock when only one job may work at a time.
	 *
	 * @param string   $job_type Job type slug.
	 * @param callable $change   Receives whether the type is a single-run type.
	 * @return mixed What $change returns, or a WP_Error when another request holds the lock.
	 */
	private function run_locked( string $job_type, callable $change ) {
		if ( ! in_array( $job_type, self::get_single_run_types(), true ) ) {
			return $change( false );
		}

		return AIPS_Job_Type_Lock::run(
			$job_type,
			static function () use ( $change ) {
				return $change( true );
			}
		);
	}

	/**
	 * Refresh caches after a lifecycle action and return the fresh row.
	 *
	 * @param string $job_id Job ID.
	 * @return array|WP_Error
	 */
	private function after_action( string $job_id ) {
		$this->processes->flush_summary();

		$job = $this->find_job( $job_id );

		return is_wp_error( $job ) ? $job : $this->format_job( $job );
	}

	/**
	 * Look up a job by ID.
	 *
	 * @param string $job_id Job ID.
	 * @return AIPS_Job_Record|WP_Error
	 */
	private function find_job( string $job_id ) {
		if ( ! self::is_valid_job_id( $job_id ) ) {
			return new WP_Error( 'invalid_request', __( 'Invalid job ID.', 'ai-post-scheduler' ) );
		}

		$job = $this->job_repo->find( $job_id );
		if ( $job ) {
			return $job;
		}

		$error = $this->job_repo->get_last_error();
		if ( '' !== $error ) {
			( new AIPS_Logger() )->log( sprintf( 'Job %s could not be loaded: %s', $job_id, $error ), 'error' );
			return new WP_Error( 'aips_job_lookup_failed', __( 'The job could not be loaded because of a database error. Refresh the list to see its current status.', 'ai-post-scheduler' ) );
		}

		return $this->not_found_error();
	}

	/**
	 * Look up a job by ID and make sure the job manager owns its type.
	 *
	 * @param string $job_id Job ID.
	 * @return AIPS_Job_Record|WP_Error
	 */
	private function find_managed_job( string $job_id ) {
		$job = $this->find_job( $job_id );
		if ( is_wp_error( $job ) ) {
			return $job;
		}

		if ( ! $this->registry->has( $job->get_job_type() ) ) {
			$row = $this->format_job( $job );
			return new WP_Error( 'aips_job_not_managed', $row['read_only_reason'] );
		}

		return $job;
	}

	/**
	 * @return WP_Error
	 */
	private function not_found_error(): WP_Error {
		return new WP_Error( 'aips_job_not_found', __( 'This job no longer exists. Finished jobs are removed after 7 days.', 'ai-post-scheduler' ) );
	}

	/**
	 * Whether a string looks like a job ID (UUIDs and legacy slugs).
	 *
	 * @param string $job_id Candidate.
	 * @return bool
	 */
	public static function is_valid_job_id( string $job_id ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_.\-]{1,64}$/', $job_id );
	}

	// -------------------------------------------------------------------------
	// AJAX Endpoints
	// -------------------------------------------------------------------------

	/**
	 * AJAX: one page of jobs.
	 *
	 * @return void
	 */
	public function ajax_query() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in verify_request().
		$request = wp_unslash( $_POST );

		AIPS_Ajax_Response::success( $this->query_jobs( $this->parse_filters( is_array( $request ) ? $request : array() ) ) );
	}

	/**
	 * AJAX: detail view of one job.
	 *
	 * @return void
	 */
	public function ajax_get() {
		$this->verify_request();

		$this->respond( $this->get_job_details( $this->get_job_id_from_request() ), '' );
	}

	/**
	 * AJAX: pause one job.
	 *
	 * @return void
	 */
	public function ajax_pause() {
		$this->verify_request();

		$this->respond( $this->pause_job( $this->get_job_id_from_request() ), __( 'Job paused.', 'ai-post-scheduler' ) );
	}

	/**
	 * AJAX: resume one job.
	 *
	 * @return void
	 */
	public function ajax_resume() {
		$this->verify_request();

		$this->respond( $this->resume_job( $this->get_job_id_from_request() ), __( 'Job resumed.', 'ai-post-scheduler' ) );
	}

	/**
	 * AJAX: cancel one job.
	 *
	 * @return void
	 */
	public function ajax_cancel() {
		$this->verify_request();

		$this->respond( $this->cancel_job( $this->get_job_id_from_request() ), __( 'Job stopped.', 'ai-post-scheduler' ) );
	}

	/**
	 * AJAX: retry one failed job.
	 *
	 * @return void
	 */
	public function ajax_retry() {
		$this->verify_request();

		$this->respond( $this->retry_job( $this->get_job_id_from_request() ), __( 'Job queued for retry.', 'ai-post-scheduler' ) );
	}

	/**
	 * Send the result of a single-job request.
	 *
	 * @param array|WP_Error $result  Row or error.
	 * @param string         $message Success message.
	 * @return void
	 */
	private function respond( $result, string $message ): void {
		if ( is_wp_error( $result ) ) {
			$code = $result->get_error_code();
			AIPS_Ajax_Response::error( $result->get_error_message(), $code, 'invalid_request' === $code ? 400 : 200 );
		}

		AIPS_Ajax_Response::success( array( 'job' => $result ), $message );
	}

	/**
	 * Raw job ID from the request.
	 *
	 * @return string
	 */
	private function get_job_id_from_request(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in verify_request().
		$raw = isset( $_POST['job_id'] ) ? wp_unslash( $_POST['job_id'] ) : '';

		return is_scalar( $raw ) ? trim( (string) $raw ) : '';
	}

	/**
	 * Verify nonce and capability.
	 *
	 * @return void
	 */
	private function verify_request(): void {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			AIPS_Ajax_Response::error( __( 'Invalid nonce.', 'ai-post-scheduler' ), 'invalid_nonce', 403 );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
		}
	}
}

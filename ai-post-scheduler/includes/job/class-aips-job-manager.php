<?php
/**
 * AIPS Job Manager — orchestrator for asynchronous background jobs and tasks.
 *
 * Implements high-level job lifecycle management, async and synchronous dispatching,
 * staggered batch execution, time/memory budgeting, and retry backoff.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Job_Manager {

	/**
	 * A gap of at least this many seconds before the next slice counts as a wait:
	 * it is recorded in the activity and explained in the job details. Also how
	 * long a tick is put off while another slice of the job is still running.
	 */
	const WAIT_SECONDS = 30;

	/** @var AIPS_Job_Registry */
	private $registry;

	/** @var AIPS_Job_Repository */
	private $repository;

	/** @var AIPS_Cron_Manager */
	private $cron_manager;

	/** @var AIPS_Cron_Backend_Interface */
	private $cron_backend;

	/** @var AIPS_Logger_Interface */
	private $logger;

	/** @var AIPS_Job_Activity_Recorder */
	private $activity;

	/**
	 * @param AIPS_Job_Registry|null            $registry
	 * @param AIPS_Job_Repository|null          $repository
	 * @param AIPS_Cron_Manager|null           $cron_manager
	 * @param AIPS_Logger_Interface|null       $logger
	 * @param AIPS_Cron_Backend_Interface|null $cron_backend
	 * @param AIPS_Job_Activity_Recorder|null  $activity
	 */
	public function __construct(
		?AIPS_Job_Registry $registry = null,
		?AIPS_Job_Repository $repository = null,
		?AIPS_Cron_Manager $cron_manager = null,
		?AIPS_Logger_Interface $logger = null,
		?AIPS_Cron_Backend_Interface $cron_backend = null,
		?AIPS_Job_Activity_Recorder $activity = null
	) {
		$container          = AIPS_Container::get_instance();
		$this->registry     = $registry ?: ( $container->has( AIPS_Job_Registry::class ) ? $container->make( AIPS_Job_Registry::class ) : new AIPS_Job_Registry() );
		$this->repository   = $repository ?: ( $container->has( AIPS_Job_Repository::class ) ? $container->make( AIPS_Job_Repository::class ) : new AIPS_Job_Repository() );
		$this->cron_manager = $cron_manager ?: ( $container->has( AIPS_Cron_Manager::class ) ? $container->make( AIPS_Cron_Manager::class ) : new AIPS_Cron_Manager() );
		$this->cron_backend = $cron_backend ?: ( $container->has( AIPS_Cron_Backend_Interface::class ) ? $container->make( AIPS_Cron_Backend_Interface::class ) : AIPS_Cron_Backend_Resolver::resolve( $this->cron_manager ) );
		$this->logger       = $logger ?: ( $container->has( AIPS_Logger_Interface::class ) ? $container->make( AIPS_Logger_Interface::class ) : new AIPS_Logger() );
		$this->activity     = $activity ?: new AIPS_Job_Activity_Recorder( null, $this->logger );

		$this->register_hook_listeners();
	}

	/**
	 * Access the backing cron backend.
	 *
	 * @return AIPS_Cron_Backend_Interface
	 */
	public function get_cron_backend(): AIPS_Cron_Backend_Interface {
		return $this->cron_backend;
	}

	/**
	 * Register actions for all registered job hooks.
	 */
	public function register_hook_listeners(): void {
		foreach ( $this->registry->get_hooks() as $hook ) {
			if ( ! has_action( $hook ) ) {
				add_action( $hook, array( $this, 'handle_tick' ), 10, 1 );
			}
		}
	}

	// -------------------------------------------------------------------------
	// Dispatching & Scheduling API
	// -------------------------------------------------------------------------

	/**
	 * Queue an asynchronous background job.
	 *
	 * @param string $job_type Job type slug registered in AIPS_Job_Registry.
	 * @param array  $payload  Arbitrary input payload.
	 * @param array  $options  Scheduling options (delay, group, total, max_retries) and `origin`,
	 *                         what started the job (see AIPS_Job_Origin).
	 * @return string Unique job ID (UUID).
	 * @throws InvalidArgumentException When job type is unknown.
	 * @throws RuntimeException When the job could not be saved.
	 */
	public function dispatch( string $job_type, array $payload = array(), array $options = array() ): string {
		$type_spec = $this->registry->get( $job_type );
		if ( null === $type_spec ) {
			throw new InvalidArgumentException( sprintf( 'Unknown job type: %s', $job_type ) );
		}

		$job_id      = wp_generate_uuid4();
		$group_name  = isset( $options['group'] ) ? (string) $options['group'] : $type_spec->get_group();
		$delay       = isset( $options['delay'] ) ? max( 0, (int) $options['delay'] ) : 0;
		$next_run_at = AIPS_DateTime::now()->timestamp() + $delay;
		$total       = isset( $options['total'] ) ? max( 0, (int) $options['total'] ) : 0;
		$max_retries = isset( $options['max_retries'] ) ? max( 0, (int) $options['max_retries'] ) : $type_spec->get_max_retries();

		$inserted = $this->repository->insert(
			array(
				'job_id'      => $job_id,
				'job_type'    => $job_type,
				'group_name'  => $group_name,
				'status'      => AIPS_Job_Record::STATUS_PENDING,
				'total'       => $total,
				'payload'     => $payload,
				'origin'      => isset( $options['origin'] ) ? (array) $options['origin'] : array(),
				'max_retries' => $max_retries,
				'next_run_at' => $next_run_at,
			)
		);
		if ( ! $inserted ) {
			throw new RuntimeException( __( 'The background job could not be saved.', 'ai-post-scheduler' ) );
		}

		$hook = $type_spec->get_hook();
		$this->schedule_tick( $job_id, $next_run_at, $hook, $group_name );

		$this->logger->log( sprintf( 'Dispatched job %s (%s) with run at %d', $job_id, $job_type, $next_run_at ), 'info' );

		return $job_id;
	}

	/**
	 * Execute a job immediately in the current PHP request (for WP-CLI, AJAX, tests).
	 *
	 * @param string $job_type Job type slug.
	 * @param array  $payload  Job input payload.
	 * @param array  $options  Execution options.
	 * @return AIPS_Job_Record Final state of the executed job.
	 */
	public function dispatch_sync( string $job_type, array $payload = array(), array $options = array() ): AIPS_Job_Record {
		$type_spec = $this->registry->get( $job_type );
		if ( null === $type_spec ) {
			throw new InvalidArgumentException( sprintf( 'Unknown job type: %s', $job_type ) );
		}

		$job_id      = wp_generate_uuid4();
		$group_name  = isset( $options['group'] ) ? (string) $options['group'] : $type_spec->get_group();
		$total       = isset( $options['total'] ) ? max( 0, (int) $options['total'] ) : ( isset( $payload['items'] ) && is_array( $payload['items'] ) ? count( $payload['items'] ) : 0 );
		$max_retries = isset( $options['max_retries'] ) ? max( 0, (int) $options['max_retries'] ) : $type_spec->get_max_retries();

		$inserted = $this->repository->insert(
			array(
				'job_id'      => $job_id,
				'job_type'    => $job_type,
				'group_name'  => $group_name,
				'status'      => AIPS_Job_Record::STATUS_PENDING,
				'total'       => $total,
				'payload'     => $payload,
				'origin'      => isset( $options['origin'] ) ? (array) $options['origin'] : array(),
				'max_retries' => $max_retries,
				'next_run_at' => AIPS_DateTime::now()->timestamp(),
			)
		);
		if ( ! $inserted ) {
			return $this->get_unsaved_record( $job_id, $job_type, __( 'The background job could not be saved.', 'ai-post-scheduler' ) );
		}

		$this->run_tick( $job_id, false );

		return $this->repository->find( $job_id )
			?: $this->get_unsaved_record( $job_id, $job_type, __( 'The result of the background job could not be read.', 'ai-post-scheduler' ) );
	}

	/**
	 * A failed job for callers of dispatch_sync() when there is no row to return.
	 *
	 * @param string $job_id   Job ID.
	 * @param string $job_type Job type slug.
	 * @param string $message  What went wrong.
	 * @return AIPS_Job_Record
	 */
	private function get_unsaved_record( string $job_id, string $job_type, string $message ): AIPS_Job_Record {
		$this->logger->log( sprintf( 'Job %s (%s): %s %s', $job_id, $job_type, $message, $this->repository->get_last_error() ), 'error' );

		return new AIPS_Job_Record(
			array(
				'job_id'        => $job_id,
				'job_type'      => $job_type,
				'status'        => AIPS_Job_Record::STATUS_FAILED,
				'error_message' => $message,
			)
		);
	}

	/**
	 * Slice a collection of items into batches and queue them under one parent tracking job.
	 *
	 * @param string $job_type Job type slug.
	 * @param array  $items    Collection of items to process.
	 * @param array  $options  Batch options (batch_size, delay, group).
	 * @return string Root job ID tracking the batch.
	 */
	public function dispatch_batch( string $job_type, array $items, array $options = array() ): string {
		$type_spec = $this->registry->get( $job_type );
		$batch_size = isset( $options['batch_size'] ) ? max( 1, (int) $options['batch_size'] ) : ( $type_spec ? $type_spec->get_batch_size() : 10 );

		// Re-index so a sparse/filtered caller array cannot leave a gap at cursor 0.
		$items            = array_values( $items );
		$options['total'] = count( $items );
		$payload          = array_merge(
			array_diff_key( $options, array( 'origin' => true ) ),
			array(
				'items'      => $items,
				'batch_size' => $batch_size,
			)
		);

		return $this->dispatch( $job_type, $payload, $options );
	}

	/**
	 * Schedule multiple items with staggered delays between them.
	 *
	 * @param string $job_type Job type slug.
	 * @param array  $items    List of payload arrays.
	 * @param array  $options  Stagger options (interval_seconds, start_delay).
	 * @return string[] Array of scheduled job IDs.
	 */
	public function dispatch_staggered( string $job_type, array $items, array $options = array() ): array {
		$interval_seconds = isset( $options['interval_seconds'] ) ? max( 0, (int) $options['interval_seconds'] ) : 30;
		$delay            = isset( $options['start_delay'] ) ? max( 0, (int) $options['start_delay'] ) : 0;

		$job_ids = array();
		foreach ( $items as $item_payload ) {
			$item_options          = $options;
			$item_options['delay'] = $delay;
			$payload               = is_array( $item_payload ) ? $item_payload : array( 'data' => $item_payload );

			$job_ids[] = $this->dispatch( $job_type, $payload, $item_options );
			$delay    += $interval_seconds;
		}

		return $job_ids;
	}

	// -------------------------------------------------------------------------
	// Lifecycle & State Control
	// -------------------------------------------------------------------------

	/**
	 * Pause an active or running job.
	 *
	 * @param string $job_id
	 * @return bool
	 */
	public function pause( string $job_id ): bool {
		$record = $this->repository->find( $job_id );
		if ( ! $record || ! $record->is_active() ) {
			return false;
		}

		$type_spec = $this->registry->get( $record->get_job_type() );
		$hook      = $type_spec ? $type_spec->get_hook() : AIPS_Job_Registry::DEFAULT_TICK_HOOK;

		$paused = $this->change_status(
			$record,
			array( AIPS_Job_Record::STATUS_PENDING, AIPS_Job_Record::STATUS_RUNNING ),
			array( 'status' => AIPS_Job_Record::STATUS_PAUSED )
		);
		if ( ! $paused ) {
			return false;
		}

		$this->cron_backend->unschedule( $hook, array( $job_id ) );
		$this->activity->record_action(
			$job_id,
			$record->get_job_type(),
			AIPS_Job_Activity_Recorder::EVENT_PAUSED,
			__( 'Paused automatically.', 'ai-post-scheduler' ),
			/* translators: %s: user display name. */
			__( 'Paused by %s.', 'ai-post-scheduler' )
		);

		return true;
	}

	/**
	 * Resume a paused job, scheduling its next tick.
	 *
	 * @param string $job_id
	 * @return bool
	 */
	public function resume( string $job_id ): bool {
		$record = $this->repository->find( $job_id );
		if ( ! $record || ! $record->is_paused() ) {
			return false;
		}

		$type_spec = $this->registry->get( $record->get_job_type() );
		$hook      = $type_spec ? $type_spec->get_hook() : AIPS_Job_Registry::DEFAULT_TICK_HOOK;
		$group     = $type_spec ? $type_spec->get_group() : AIPS_Job_Registry::GROUP_DEFAULT;
		$next_run  = AIPS_DateTime::now()->timestamp();

		$resumed = $this->change_status(
			$record,
			array( AIPS_Job_Record::STATUS_PAUSED ),
			array(
				'status'      => AIPS_Job_Record::STATUS_PENDING,
				'next_run_at' => $next_run,
			)
		);
		if ( ! $resumed ) {
			return false;
		}

		$this->schedule_tick( $job_id, $next_run, $hook, $group );
		$this->activity->record_action(
			$job_id,
			$record->get_job_type(),
			AIPS_Job_Activity_Recorder::EVENT_RESUMED,
			__( 'Resumed.', 'ai-post-scheduler' ),
			/* translators: %s: user display name. */
			__( 'Resumed by %s.', 'ai-post-scheduler' )
		);

		return true;
	}

	/**
	 * Cancel a job and unschedule any pending ticks.
	 *
	 * @param string $job_id
	 * @return bool
	 */
	public function cancel( string $job_id ): bool {
		$record = $this->repository->find( $job_id );
		if ( ! $record || $record->is_completed() || $record->is_cancelled() ) {
			return false;
		}

		$type_spec = $this->registry->get( $record->get_job_type() );
		$hook      = $type_spec ? $type_spec->get_hook() : AIPS_Job_Registry::DEFAULT_TICK_HOOK;

		$cancelled = $this->change_status(
			$record,
			array( AIPS_Job_Record::STATUS_PENDING, AIPS_Job_Record::STATUS_RUNNING, AIPS_Job_Record::STATUS_PAUSED ),
			array(
				'status'      => AIPS_Job_Record::STATUS_CANCELLED,
				'finished_at' => AIPS_DateTime::now()->timestamp(),
			)
		);
		if ( ! $cancelled ) {
			return false;
		}

		$this->cron_backend->unschedule( $hook, array( $job_id ) );
		$this->activity->record_action(
			$job_id,
			$record->get_job_type(),
			AIPS_Job_Activity_Recorder::EVENT_CANCELLED,
			__( 'Stopped.', 'ai-post-scheduler' ),
			/* translators: %s: user display name. */
			__( 'Stopped by %s.', 'ai-post-scheduler' )
		);

		return true;
	}

	/**
	 * Change a job's status unless another request already moved it elsewhere.
	 *
	 * A slice moves its job between pending and running at any moment, so each
	 * allowed status is tried, and the one that was read is tried again last.
	 *
	 * @param AIPS_Job_Record $record Job as it was read.
	 * @param string[]        $from   Statuses the change is allowed from.
	 * @param array           $fields Columns to set.
	 * @return bool False when the job is in another status now, or the write failed.
	 */
	private function change_status( AIPS_Job_Record $record, array $from, array $fields ): bool {
		$read  = $record->get_status();
		$tries = array_merge( array( $read ), array_diff( $from, array( $read ) ), array( $read ) );

		foreach ( $tries as $status ) {
			$written = $this->repository->update_if_status( $record->get_job_id(), $status, $fields );
			if ( false === $written ) {
				$this->logger->log( sprintf( 'Job %s could not be changed to %s: the database write failed.', $record->get_job_id(), $fields['status'] ), 'error' );
				return false;
			}
			if ( $written > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Schedule a job's next tick, and log it when that fails.
	 *
	 * @param string $job_id   Job ID.
	 * @param int    $next_run Unix timestamp.
	 * @param string $hook     Cron hook.
	 * @param string $group    Job group.
	 * @return void
	 */
	private function schedule_tick( string $job_id, int $next_run, string $hook, string $group ): void {
		if ( ! $this->cron_backend->schedule_single( $next_run, $hook, array( $job_id ), $group ) ) {
			// The job stays open; recover_stalled_jobs() schedules it again.
			$this->logger->log( sprintf( 'Job %s: its next tick could not be scheduled.', $job_id ), 'error' );
		}
	}

	/**
	 * Read the job of a tick, and log it when the query failed. Such a tick ends
	 * without a next one, so the job waits for recover_stalled_jobs().
	 *
	 * @param string $job_id Job ID.
	 * @return AIPS_Job_Record|null
	 */
	private function find_for_tick( string $job_id ): ?AIPS_Job_Record {
		$record = $this->repository->find( $job_id );
		$error  = $record ? '' : $this->repository->get_last_error();
		if ( '' !== $error ) {
			$this->logger->log( sprintf( 'Job %s: its tick ended because the job could not be read: %s', $job_id, $error ), 'error' );
		}

		return $record;
	}

	/**
	 * Manually retry a failed or stalled job.
	 *
	 * @param string $job_id
	 * @return bool
	 */
	public function retry( string $job_id ): bool {
		$record = $this->repository->find( $job_id );
		if ( ! $record || ! $record->is_failed() ) {
			return false;
		}

		$type_spec = $this->registry->get( $record->get_job_type() );
		$hook      = $type_spec ? $type_spec->get_hook() : AIPS_Job_Registry::DEFAULT_TICK_HOOK;
		$group     = $type_spec ? $type_spec->get_group() : AIPS_Job_Registry::GROUP_DEFAULT;
		$next_run  = AIPS_DateTime::now()->timestamp();

		$retried = $this->change_status(
			$record,
			array( AIPS_Job_Record::STATUS_FAILED ),
			array(
				'status'        => AIPS_Job_Record::STATUS_PENDING,
				'attempts'      => 0,
				'error_message' => null,
				'next_run_at'   => $next_run,
				'finished_at'   => 0,
			)
		);
		if ( ! $retried ) {
			return false;
		}

		$this->schedule_tick( $job_id, $next_run, $hook, $group );
		$this->activity->record_action(
			$job_id,
			$record->get_job_type(),
			AIPS_Job_Activity_Recorder::EVENT_RETRIED,
			__( 'Queued for retry.', 'ai-post-scheduler' ),
			/* translators: %s: user display name. */
			__( 'Queued for retry by %s.', 'ai-post-scheduler' )
		);

		return true;
	}

	/**
	 * Pause all active jobs, optionally filtered by job type.
	 *
	 * @param string|null $job_type
	 * @return int Number of paused jobs.
	 */
	public function pause_all( ?string $job_type = null ): int {
		$active = $this->repository->get_active_jobs( $job_type );
		$paused = 0;
		foreach ( $active as $job ) {
			if ( $this->pause( $job->get_job_id() ) ) {
				$paused++;
			}
		}
		return $paused;
	}

	/**
	 * Cancel all active jobs, optionally filtered by job type.
	 *
	 * @param string|null $job_type
	 * @return int Number of cancelled jobs.
	 */
	public function cancel_all( ?string $job_type = null ): int {
		$active    = $this->repository->get_active_jobs( $job_type );
		$cancelled = 0;
		foreach ( $active as $job ) {
			if ( $this->cancel( $job->get_job_id() ) ) {
				$cancelled++;
			}
		}
		return $cancelled;
	}

	// -------------------------------------------------------------------------
	// Observability & Diagnostics API
	// -------------------------------------------------------------------------

	public function get_job( string $job_id ): ?AIPS_Job_Record {
		return $this->repository->find( $job_id );
	}

	public function get_status( string $job_id ): ?string {
		$record = $this->repository->find( $job_id );
		return $record ? $record->get_status() : null;
	}

	public function get_active_jobs( ?string $job_type = null ): array {
		return $this->repository->get_active_jobs( $job_type );
	}

	public function get_jobs( array $filters = array(), int $limit = 50, int $offset = 0 ): array {
		return $this->repository->query( $filters, $limit, $offset );
	}

	public function cleanup_finished_jobs( int $older_than_seconds ): int {
		$cutoff  = AIPS_DateTime::now()->timestamp() - $older_than_seconds;
		$deleted = $this->repository->prune_finished( $cutoff );

		$this->activity->prune( $cutoff );

		return $deleted;
	}

	// -------------------------------------------------------------------------
	// Runner Tick Entrypoint
	// -------------------------------------------------------------------------

	/**
	 * Cron execution handler invoked when a job hook fires.
	 *
	 * A slice holds a lock until it has exited. Without it, pausing and resuming
	 * a job during a slice would start a second one on the same items, because
	 * the cursor only moves when an item or a slice ends. The marker does the
	 * same when the lock is lost together with the database connection.
	 *
	 * @param string $job_id
	 * @return void
	 */
	public function handle_tick( string $job_id ): void {
		$this->run_tick( $job_id, true );
	}

	/**
	 * Run one slice of a job under its lock and marker.
	 *
	 * @param string $job_id Job ID.
	 * @param bool   $paced  Whether AI-backed types wait for their turn (see AIPS_AI_Job_Pacer).
	 * @return void
	 */
	private function run_tick( string $job_id, bool $paced ): void {
		$lock = self::get_slice_lock( $job_id );
		if ( ! AIPS_Lock::acquire_connection( $lock, 0, $this->claim_stale_seconds() ) ) {
			$this->postpone_tick( $job_id );
			return;
		}

		$marker = new AIPS_Job_Slice_Marker( $this->repository, $job_id, $this->stalled_seconds() );
		try {
			if ( $marker->take() ) {
				$this->run_slice( $job_id, $marker, $paced );
			} else {
				$this->postpone_tick( $job_id );
			}
		} finally {
			$marker->release();
			AIPS_Lock::release_connection( $lock );
		}
	}

	/**
	 * Name of the lock that a job's slice holds while it runs.
	 *
	 * @param string $job_id Job ID.
	 * @return string
	 */
	public static function get_slice_lock( string $job_id ): string {
		return 'aips-job-' . md5( $job_id );
	}

	/**
	 * Try a resumed job again later, because its previous slice is still working.
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function postpone_tick( string $job_id ): void {
		$record    = $this->find_for_tick( $job_id );
		$type_spec = $record ? $this->registry->get( $record->get_job_type() ) : null;
		if ( ! $type_spec || AIPS_Job_Record::STATUS_PENDING !== $record->get_status() ) {
			return;
		}

		$next_tick = AIPS_DateTime::now()->timestamp() + self::WAIT_SECONDS;
		if ( false === $this->repository->update_if_status( $job_id, AIPS_Job_Record::STATUS_PENDING, array( 'next_run_at' => $next_tick ) ) ) {
			$this->logger->log( sprintf( 'Job %s: the time of its next try could not be saved.', $job_id ), 'warning' );
		}
		$this->schedule_tick( $job_id, $next_tick, $type_spec->get_hook(), $type_spec->get_group() );
	}

	/**
	 * End a job whose slice must not be repeated.
	 *
	 * This also ends a job that was paused, or paused and resumed, during that
	 * slice. Leaving it open would repeat the slice later.
	 *
	 * @param string $job_id Job ID.
	 * @param array  $fields Columns to set.
	 * @return int|false Rows updated, or false on a database error.
	 */
	private function write_final_status( string $job_id, array $fields ) {
		foreach ( array( AIPS_Job_Record::STATUS_RUNNING, AIPS_Job_Record::STATUS_PAUSED, AIPS_Job_Record::STATUS_PENDING ) as $status ) {
			$written = $this->repository->update_if_status( $job_id, $status, $fields );
			if ( false === $written || $written > 0 ) {
				return $written;
			}
		}

		return 0;
	}

	/**
	 * Run one slice of a job. The caller holds the job's lock and marker.
	 *
	 * @param string                $job_id Job ID.
	 * @param AIPS_Job_Slice_Marker $marker The slice's marker.
	 * @param bool                  $paced  Whether AI-backed types wait for their turn.
	 * @return void
	 */
	private function run_slice( string $job_id, AIPS_Job_Slice_Marker $marker, bool $paced ): void {
		$record = $this->find_for_tick( $job_id );
		if ( ! $record ) {
			return;
		}

		if ( $record->is_paused() || $record->is_cancelled() || $record->is_completed() || $record->is_failed() ) {
			return;
		}

		$type_spec = $this->registry->get( $record->get_job_type() );
		if ( ! $type_spec ) {
			$written = $this->repository->update(
				$job_id,
				array(
					'status'        => AIPS_Job_Record::STATUS_FAILED,
					'error_message' => sprintf( 'Unregistered job type: %s', $record->get_job_type() ),
					'finished_at'   => AIPS_DateTime::now()->timestamp(),
				)
			);
			if ( ! $written ) {
				$this->logger->log( sprintf( 'Job %s has the unregistered type %s and could not be marked failed.', $job_id, $record->get_job_type() ), 'error' );
			}
			return;
		}

		// Claim is the lock. A second overlapping tick updates zero rows and returns.
		if ( ! $this->repository->claim( $job_id, $this->claim_stale_seconds() ) ) {
			$error = $this->repository->get_last_error();
			if ( '' !== $error ) {
				$this->logger->log( sprintf( 'Job %s: its tick ended because the job could not be claimed: %s', $job_id, $error ), 'error' );
			}
			return;
		}

		$pacer = $paced && $type_spec->uses_ai() ? new AIPS_AI_Job_Pacer() : null;
		$wait  = $pacer ? $pacer->begin() : 0;
		if ( $wait > 0 ) {
			$this->defer_claimed_tick( $record, $type_spec, $wait );
			return;
		}

		$context = new AIPS_Job_Context( $record, $this->logger );
		$context->attach_slice( $this->repository, $marker );

		if ( 0 === $record->get_started_at() ) {
			$this->activity->record( $job_id, $record->get_job_type(), AIPS_Job_Activity_Recorder::EVENT_STARTED, __( 'Started.', 'ai-post-scheduler' ) );
		}

		try {
			$handler = $this->resolve_handler( $type_spec );
			if ( ! is_callable( $handler ) ) {
				throw new RuntimeException( sprintf( 'Handler for %s is not callable', $record->get_job_type() ) );
			}

			/** @var AIPS_Job_Slice_Result|mixed $result */
			$result = AIPS_Job_Scope::run(
				$job_id,
				static function () use ( $handler, $context ) {
					return call_user_func( $handler, $context );
				}
			);
			if ( $pacer ) {
				$pacer->end();
			}

			$slice_result = ( $result instanceof AIPS_Job_Slice_Result )
				? $result
				: ( is_array( $result )
					? new AIPS_Job_Slice_Result(
						isset( $result['processed'] ) ? (int) $result['processed'] : 0,
						isset( $result['failed'] ) ? (int) $result['failed'] : 0,
						isset( $result['cursor'] ) ? (int) $result['cursor'] : 0,
						isset( $result['complete'] ) ? (bool) $result['complete'] : true,
						isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array()
					)
					: AIPS_Job_Slice_Result::complete() );

			if ( ! $marker->refresh() ) {
				// The slice that took over owns the job's position and status.
				return;
			}

			$saved = $context->save_progress(
				$slice_result->get_processed_count(),
				$slice_result->get_failed_count(),
				$slice_result->should_update_cursor() ? $slice_result->get_next_cursor() : null
			);
			if ( ! $saved && ! $slice_result->is_complete() && ! $slice_result->is_failed() ) {
				$this->fail_unsaved_job( $job_id, $record->get_job_type(), $type_spec );
				return;
			}

			$fresh_record = $this->repository->find( $job_id );
			if ( $fresh_record && $fresh_record->is_cancelled() ) {
				return;
			}

			if ( $slice_result->is_failed() ) {
				$errors = $slice_result->get_result_data();
				$message = isset( $errors['errors'] ) && is_array( $errors['errors'] )
					? implode( '; ', $errors['errors'] )
					: __( 'Job failed.', 'ai-post-scheduler' );
				$written = $this->repository->update_if_status(
					$job_id,
					AIPS_Job_Record::STATUS_RUNNING,
					array(
						'status'        => AIPS_Job_Record::STATUS_FAILED,
						'error_message' => $message,
						'result'        => $slice_result->get_result_data(),
						'finished_at'   => AIPS_DateTime::now()->timestamp(),
					)
				);
				if ( false === $written ) {
					$context->log( 'Slice failed but the failed status could not be written; scheduling a recovery tick.', 'error' );
					$this->schedule_recovery_tick( $job_id, $type_spec );
					return;
				}
				if ( $written < 1 ) {
					$context->log( 'Slice failed after its status changed; leaving the job as it is.', 'warning' );
					return;
				}
				// Terminal failure: ensure no stale tick remains scheduled for this job.
				$this->cron_backend->unschedule( $type_spec->get_hook(), array( $job_id ) );
				$context->log( 'Failed: ' . $message, 'error' );
				$this->record_failure( $job_id, $record->get_job_type(), $message );
				return;
			}

			// A pause during the slice wins over the next tick.
			if ( $fresh_record && $fresh_record->is_paused() && ! $slice_result->is_complete() ) {
				return;
			}

			if ( $slice_result->is_complete() ) {
				$written = $this->write_final_status(
					$job_id,
					array(
						'status'      => AIPS_Job_Record::STATUS_COMPLETED,
						'result'      => $slice_result->get_result_data(),
						'finished_at' => AIPS_DateTime::now()->timestamp(),
					)
				);
				if ( false === $written ) {
					$context->log( 'Slice completed but the completed status could not be written; scheduling a recovery tick.', 'error' );
					$this->schedule_recovery_tick( $job_id, $type_spec );
					return;
				}
				if ( $written < 1 ) {
					$context->log( 'Slice completed after its status changed; leaving the job as it is.', 'warning' );
					return;
				}
				// Terminal completion: clear any lingering scheduled tick for this job.
				$this->cron_backend->unschedule( $type_spec->get_hook(), array( $job_id ) );
				$context->log( 'Completed successfully.' );
				$this->activity->record(
					$job_id,
					$record->get_job_type(),
					AIPS_Job_Activity_Recorder::EVENT_COMPLETED,
					$this->describe_counts( $fresh_record ?: $record )
				);
				return;
			}

			$delay     = $slice_result->get_retry_delay() > 0 ? $slice_result->get_retry_delay() : 5;
			$next_tick = AIPS_DateTime::now()->timestamp() + ( $pacer ? $pacer->next_slice_delay( $delay ) : $delay );
			$written   = $this->repository->update_if_status(
				$job_id,
				AIPS_Job_Record::STATUS_RUNNING,
				array(
					'status'      => AIPS_Job_Record::STATUS_PENDING,
					'next_run_at' => $next_tick,
					// The slice worked, so earlier transient failures no longer count.
					'attempts'    => 0,
				)
			);
			if ( false === $written ) {
				$context->log( 'Yield could not be written; scheduling a recovery tick.', 'error' );
				$this->schedule_recovery_tick( $job_id, $type_spec, $next_tick );
				return;
			}
			if ( $written < 1 ) {
				// A stop or pause landed during the slice: do not schedule a continuation.
				$context->log( 'Yield skipped; the job was stopped or paused during the slice.', 'warning' );
				return;
			}

			$this->schedule_tick( $job_id, $next_tick, $type_spec->get_hook(), $type_spec->get_group() );

			$context->log( sprintf( 'Yielded slice; next tick scheduled at %d', $next_tick ) );
			$this->record_yield( $record, $fresh_record ?: $record, $delay, $next_tick );
		} catch ( Throwable $exception ) {
			if ( $pacer ) {
				$pacer->end();
			}
			if ( ! $marker->refresh() ) {
				$context->log( 'Slice failed after another one took over: ' . $exception->getMessage(), 'error' );
				return;
			}
			$this->handle_tick_failure( $job_id, $record, $type_spec, $exception );
		}
	}

	/**
	 * Hand back a claimed job that must wait for its turn to call the AI provider.
	 *
	 * Waiting is not a failure, so attempts stay as they are.
	 *
	 * @param AIPS_Job_Record $record    Job as it was before the claim.
	 * @param AIPS_Job_Type   $type_spec Job type.
	 * @param int             $wait      Seconds to wait.
	 * @return void
	 */
	private function defer_claimed_tick( AIPS_Job_Record $record, AIPS_Job_Type $type_spec, int $wait ): void {
		$job_id    = $record->get_job_id();
		$next_tick = AIPS_DateTime::now()->timestamp() + $wait;
		$written   = $this->repository->update_if_status(
			$job_id,
			AIPS_Job_Record::STATUS_RUNNING,
			array(
				'status'      => AIPS_Job_Record::STATUS_PENDING,
				'next_run_at' => $next_tick,
				'started_at'  => $record->get_started_at(),
			)
		);
		if ( false === $written ) {
			$this->schedule_recovery_tick( $job_id, $type_spec, $next_tick );
			return;
		}
		if ( $written < 1 ) {
			// Stopped or paused since the claim.
			return;
		}

		$this->schedule_tick( $job_id, $next_tick, $type_spec->get_hook(), $type_spec->get_group() );
		$this->logger->log( sprintf( 'Job %s waits %d seconds for the delay between AI jobs.', $job_id, $wait ), 'info' );
	}

	/**
	 * Stop a job whose position could not be saved.
	 *
	 * Its next slice would start from the old position and repeat finished items.
	 *
	 * @param string        $job_id    Job ID.
	 * @param string        $job_type  Job type slug.
	 * @param AIPS_Job_Type $type_spec Job type.
	 * @return void
	 */
	private function fail_unsaved_job( string $job_id, string $job_type, AIPS_Job_Type $type_spec ): void {
		$message = __( 'The job was stopped because its position could not be saved. Retrying it can repeat the last items.', 'ai-post-scheduler' );
		$written = $this->write_final_status(
			$job_id,
			array(
				'status'        => AIPS_Job_Record::STATUS_FAILED,
				'error_message' => $message,
				'finished_at'   => AIPS_DateTime::now()->timestamp(),
			)
		);
		if ( ! $written ) {
			$this->logger->log( sprintf( 'Job %s: the position could not be saved and the job could not be stopped.', $job_id ), 'error' );
			return;
		}

		$this->cron_backend->unschedule( $type_spec->get_hook(), array( $job_id ) );
		$this->record_failure( $job_id, $job_type, $message );
	}

	/**
	 * Record what a slice that did not finish the job achieved.
	 *
	 * Slices are frequent, so progress is noted once per tenth of the total, and
	 * a wait only when the newest entry is known and not already a wait.
	 *
	 * @param AIPS_Job_Record $before    Job before the slice.
	 * @param AIPS_Job_Record $after     Job after the slice.
	 * @param int             $delay     Seconds the slice itself asked to wait, without the delay between AI jobs.
	 * @param int             $next_tick When the next slice runs.
	 * @return void
	 */
	private function record_yield( AIPS_Job_Record $before, AIPS_Job_Record $after, int $delay, int $next_tick ): void {
		$handled_before = $before->get_processed() + $before->get_failed();
		$handled_after  = $after->get_processed() + $after->get_failed();
		if ( AIPS_Job_Activity_Recorder::is_progress_step( $handled_before, $handled_after, $after->get_total() ) ) {
			$this->activity->record( $after->get_job_id(), $after->get_job_type(), AIPS_Job_Activity_Recorder::EVENT_PROGRESS, $this->describe_counts( $after ) );
		}

		if ( $delay >= self::WAIT_SECONDS
			&& AIPS_Job_Activity_Recorder::applies_to( $after->get_job_type() )
			&& ! in_array( $this->activity->get_last_event( $after->get_job_id() ), array( null, AIPS_Job_Activity_Recorder::EVENT_WAITING ), true )
		) {
			$this->activity->record(
				$after->get_job_id(),
				$after->get_job_type(),
				AIPS_Job_Activity_Recorder::EVENT_WAITING,
				sprintf(
					/* translators: %s: date and time. */
					__( 'Waiting for the rate limit or quota to allow more work. Next try: %s.', 'ai-post-scheduler' ),
					AIPS_DateTime::fromTimestamp( $next_tick )->toDisplay()
				)
			);
		}
	}

	/**
	 * Record that a job failed for good.
	 *
	 * @param string $job_id   Job ID.
	 * @param string $job_type Job type slug.
	 * @param string $error    Error message.
	 * @return void
	 */
	private function record_failure( string $job_id, string $job_type, string $error ): void {
		$this->activity->record(
			$job_id,
			$job_type,
			AIPS_Job_Activity_Recorder::EVENT_FAILED,
			/* translators: %s: error message. */
			sprintf( __( 'Failed: %s', 'ai-post-scheduler' ), $error )
		);
	}

	/**
	 * Item counts for the activity record, e.g. "Items done: 40 of 100. Failed: 2."
	 *
	 * @param AIPS_Job_Record $job Job.
	 * @return string
	 */
	private function describe_counts( AIPS_Job_Record $job ): string {
		$done   = number_format_i18n( $job->get_processed() );
		$total  = number_format_i18n( $job->get_total() );
		$failed = number_format_i18n( $job->get_failed() );

		if ( $job->get_total() <= 0 ) {
			/* translators: 1: items done, 2: items failed. */
			return sprintf( __( 'Items done: %1$s. Failed: %2$s.', 'ai-post-scheduler' ), $done, $failed );
		}

		/* translators: 1: items done, 2: total items, 3: items failed. */
		return sprintf( __( 'Items done: %1$s of %2$s. Failed: %3$s.', 'ai-post-scheduler' ), $done, $total, $failed );
	}

	/**
	 * Restart or fail open jobs that no tick will ever pick up again.
	 *
	 * A worker killed by a fatal error or timeout leaves its job `running`, and a
	 * lost cron event leaves it `pending`. Either would stay open forever and block
	 * new work of the same kind.
	 *
	 * @return int Number of jobs restarted or failed.
	 */
	public function recover_stalled_jobs(): int {
		$now       = AIPS_DateTime::now()->timestamp();
		$silence   = $this->stalled_seconds();
		$recovered = 0;

		$stalled = $this->repository->get_stalled_jobs( $now - $silence );
		$error   = $stalled ? '' : $this->repository->get_last_error();
		if ( '' !== $error ) {
			$this->logger->log( 'Stalled jobs could not be looked up: ' . $error, 'error' );
		}

		foreach ( $stalled as $record ) {
			$job_id    = $record->get_job_id();
			$type_spec = $this->registry->get( $record->get_job_type() );
			$hook      = $type_spec ? $type_spec->get_hook() : AIPS_Job_Registry::DEFAULT_TICK_HOOK;
			$running   = AIPS_Job_Record::STATUS_RUNNING === $record->get_status();

			// Cron is only behind; its tick will still come.
			if ( ! $running && false !== $this->cron_backend->next_scheduled( $hook, array( $job_id ) ) ) {
				continue;
			}

			$attempts = $record->get_attempts() + ( $running ? 1 : 0 );
			$is_dead  = ! $type_spec || ( $running && $attempts >= $record->get_max_retries() );
			$fields   = $is_dead
				? array(
					'status'        => AIPS_Job_Record::STATUS_FAILED,
					'attempts'      => $attempts,
					'error_message' => __( 'The background worker stopped before finishing this job.', 'ai-post-scheduler' ),
					'finished_at'   => $now,
				)
				: array(
					'status'      => AIPS_Job_Record::STATUS_PENDING,
					'attempts'    => $attempts,
					'next_run_at' => $now,
				);

			$written = $this->repository->update_if_status( $job_id, $record->get_status(), $fields );
			if ( false === $written ) {
				$this->logger->log( sprintf( 'Stalled job %s could not be changed to %s: the database write failed.', $job_id, $fields['status'] ), 'error' );
			}
			if ( ! $written ) {
				continue;
			}

			if ( ! $is_dead ) {
				$this->cron_backend->unschedule( $hook, array( $job_id ) );
				$this->schedule_tick( $job_id, $now, $hook, $type_spec->get_group() );
			}

			$this->logger->log( sprintf( 'Stalled job %s (%s) was %s.', $job_id, $record->get_job_type(), $is_dead ? 'marked failed' : 'restarted' ), 'warning' );
			if ( $is_dead ) {
				$this->record_failure( $job_id, $record->get_job_type(), $fields['error_message'] );
			} else {
				$this->activity->record( $job_id, $record->get_job_type(), AIPS_Job_Activity_Recorder::EVENT_RETRIED, __( 'Restarted after the background worker stopped responding.', 'ai-post-scheduler' ) );
			}
			++$recovered;
		}

		return $recovered;
	}

	/**
	 * How long a job may stay silent before its worker is considered dead.
	 *
	 * @return int
	 */
	private function stalled_seconds(): int {
		return max( $this->claim_stale_seconds(), (int) apply_filters( 'aips_job_stalled_seconds', 15 * MINUTE_IN_SECONDS ) );
	}

	/**
	 * How long a running tick may stay silent before another runner may reclaim it.
	 *
	 * @return int
	 */
	private function claim_stale_seconds(): int {
		return max( 30, (int) apply_filters( 'aips_job_claim_stale_seconds', 180 ) );
	}

	/**
	 * Handle failure with retry backoff policy.
	 */
	private function handle_tick_failure( string $job_id, AIPS_Job_Record $record, AIPS_Job_Type $type_spec, Throwable $exception ): void {
		$attempts    = $record->get_attempts() + 1;
		$max_retries = $record->get_max_retries();
		$error_msg   = $exception->getMessage();

		$this->logger->log(
			sprintf( 'Job %s attempt %d/%d failed: %s', $job_id, $attempts, $max_retries, $error_msg ),
			'error'
		);

		// Each write is guarded by status = running (this tick's claim). If an admin
		// stopped or paused the job while the slice ran, the guard matches no row and
		// their decision wins: nothing is rescheduled or overwritten.
		if ( $attempts < $max_retries ) {
			$backoff   = $type_spec->get_retry_backoff_sec() * ( 2 ** ( $attempts - 1 ) );
			$next_tick = AIPS_DateTime::now()->timestamp() + $backoff;

			$written = $this->repository->update_if_status(
				$job_id,
				AIPS_Job_Record::STATUS_RUNNING,
				array(
					'status'        => AIPS_Job_Record::STATUS_PENDING,
					'attempts'      => $attempts,
					'error_message' => $error_msg,
					'next_run_at'   => $next_tick,
				)
			);

			if ( false === $written ) {
				// Transient write failure: the row is still running under this tick's
				// claim and this tick already fired. Schedule a tick late enough for
				// claim() to treat that claim as stale; at the plain backoff it would
				// find a fresh claim, exit, and leave the job stuck.
				$this->logger->log( sprintf( 'Job %s slice failed; retry state was not written, scheduling a recovery tick: %s', $job_id, $error_msg ), 'error' );
				$this->schedule_recovery_tick( $job_id, $type_spec, $next_tick );
				return;
			}
			if ( $written < 1 ) {
				$this->logger->log( sprintf( 'Job %s slice failed after its status changed; leaving it as is: %s', $job_id, $error_msg ), 'warning' );
				return;
			}

			$this->schedule_tick( $job_id, $next_tick, $type_spec->get_hook(), $type_spec->get_group() );
			$this->activity->record(
				$job_id,
				$record->get_job_type(),
				AIPS_Job_Activity_Recorder::EVENT_ERROR,
				sprintf(
					/* translators: 1: attempt number, 2: maximum attempts, 3: error message, 4: date and time. */
					__( 'Attempt %1$d of %2$d failed: %3$s Next try: %4$s.', 'ai-post-scheduler' ),
					$attempts,
					$max_retries,
					$error_msg,
					AIPS_DateTime::fromTimestamp( $next_tick )->toDisplay()
				)
			);
		} else {
			$written = $this->repository->update_if_status(
				$job_id,
				AIPS_Job_Record::STATUS_RUNNING,
				array(
					'status'        => AIPS_Job_Record::STATUS_FAILED,
					'attempts'      => $attempts,
					'error_message' => $error_msg,
					'finished_at'   => AIPS_DateTime::now()->timestamp(),
				)
			);

			if ( false === $written ) {
				$this->logger->log( sprintf( 'Job %s slice failed; failed status was not written, scheduling a recovery tick: %s', $job_id, $error_msg ), 'error' );
				$this->schedule_recovery_tick( $job_id, $type_spec );
				return;
			}
			if ( $written < 1 ) {
				$this->logger->log( sprintf( 'Job %s slice failed after its status changed; leaving it as is: %s', $job_id, $error_msg ), 'warning' );
				return;
			}

			$this->cron_backend->unschedule( $type_spec->get_hook(), array( $job_id ) );
			$this->record_failure( $job_id, $record->get_job_type(), $error_msg );
		}
	}

	/**
	 * Schedule one more tick after a guarded status write failed with a database error.
	 *
	 * The row is still `running` under this tick's claim and its cron event has
	 * already fired, so without another tick the job would stay running forever.
	 * claim() only takes over a running row once its last tick is older than
	 * claim_stale_seconds(), so the tick is scheduled after that point (and never
	 * earlier than $earliest).
	 *
	 * @param string        $job_id    Job ID.
	 * @param AIPS_Job_Type $type_spec Job type.
	 * @param int           $earliest  Earliest timestamp for the tick (e.g. the planned backoff).
	 * @return void
	 */
	private function schedule_recovery_tick( string $job_id, AIPS_Job_Type $type_spec, int $earliest = 0 ): void {
		$next_tick = max( $earliest, AIPS_DateTime::now()->timestamp() + $this->claim_stale_seconds() + 5 );

		$this->schedule_tick( $job_id, $next_tick, $type_spec->get_hook(), $type_spec->get_group() );
	}

	/**
	 * Resolve handler callable from job type specification.
	 *
	 * @param AIPS_Job_Type $type_spec
	 * @return callable|null
	 */
	private function resolve_handler( AIPS_Job_Type $type_spec ) {
		$handler = $type_spec->get_handler();

		if ( is_callable( $handler ) ) {
			return $handler;
		}

		if ( is_string( $handler ) ) {
			$container = AIPS_Container::get_instance();
			$instance  = $container->has( $handler )
				? $container->make( $handler )
				: ( class_exists( $handler ) ? new $handler() : null );

			if ( $instance ) {
				if ( method_exists( $instance, 'handle_job_slice' ) ) {
					return array( $instance, 'handle_job_slice' );
				}
				if ( is_callable( $instance ) ) {
					return $instance;
				}
			}
		}

		return null;
	}
}

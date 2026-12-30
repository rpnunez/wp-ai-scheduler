<?php
/**
 * AIPS Job Context — runtime execution context passed to background job handlers.
 *
 * Provides time/memory execution budgeting guards, cursor state, and logging.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Job_Context {

	/** @var AIPS_Job_Record */
	private $job_record;

	/** @var AIPS_Logger_Interface */
	private $logger;

	/** @var float */
	private $start_time;

	/** @var int */
	private $time_budget_seconds;

	/** @var int */
	private $memory_limit_bytes;

	/** @var AIPS_Job_Repository|null Set by the job manager; null when a handler is called directly. */
	private $repository = null;

	/** @var AIPS_Job_Slice_Marker|null */
	private $marker = null;

	/** @var int Items of this slice already added to the job's processed count. */
	private $saved_processed = 0;

	/** @var int Items of this slice already added to the job's failed count. */
	private $saved_failed = 0;

	/** @var int|null Cursor saved last. */
	private $saved_cursor = null;

	/**
	 * @param AIPS_Job_Record           $job_record
	 * @param AIPS_Logger_Interface|null $logger
	 * @param int|null                  $time_budget_seconds Defaults to 20 seconds or filter.
	 */
	public function __construct( AIPS_Job_Record $job_record, ?AIPS_Logger_Interface $logger = null, ?int $time_budget_seconds = null ) {
		$this->job_record          = $job_record;
		$this->logger              = $logger ?: new AIPS_Logger();
		$this->start_time          = microtime( true );
		$this->time_budget_seconds = ( null !== $time_budget_seconds && $time_budget_seconds > 0 )
			? $time_budget_seconds
			: (int) apply_filters( 'aips_job_time_budget_seconds', 20, $job_record->get_job_type() );
		$this->memory_limit_bytes  = $this->calculate_memory_limit();
	}

	/**
	 * Let this slice save its position while it runs.
	 *
	 * @param AIPS_Job_Repository   $repository Job repository.
	 * @param AIPS_Job_Slice_Marker $marker     The slice's marker.
	 * @return void
	 */
	public function attach_slice( AIPS_Job_Repository $repository, AIPS_Job_Slice_Marker $marker ): void {
		$this->repository   = $repository;
		$this->marker       = $marker;
		$this->saved_cursor = $this->get_cursor_id();
	}

	/**
	 * Save the position after an item, so an interrupted slice repeats at most
	 * the item it was working on.
	 *
	 * Handlers still return the totals of the whole slice; what was saved here
	 * is not counted twice.
	 *
	 * @param int $processed Items of this slice that succeeded so far.
	 * @param int $failed    Items of this slice that failed so far.
	 * @param int $cursor    Where the next item starts.
	 * @return bool False when the slice must stop before the next item.
	 */
	public function checkpoint( int $processed, int $failed, int $cursor ): bool {
		if ( null === $this->marker ) {
			return true;
		}

		return $this->marker->refresh() && $this->save_progress( $processed, $failed, $cursor );
	}

	/**
	 * Add what is not saved yet to the job's counts, and move its cursor.
	 *
	 * @param int      $processed Items of this slice that succeeded so far.
	 * @param int      $failed    Items of this slice that failed so far.
	 * @param int|null $cursor    New cursor, or null to leave it.
	 * @return bool False when progress was made but could not be saved.
	 */
	public function save_progress( int $processed, int $failed, ?int $cursor ): bool {
		if ( null === $this->repository ) {
			return true;
		}

		$new_processed = max( 0, $processed - $this->saved_processed );
		$new_failed    = max( 0, $failed - $this->saved_failed );
		$has_progress  = $new_processed > 0 || $new_failed > 0 || ( null !== $cursor && $cursor !== $this->saved_cursor );

		$saved = $this->repository->increment_progress( $this->get_job_id(), $new_processed, $new_failed, $cursor )
			// A second try, because WordPress reconnects after a dropped connection.
			|| $this->repository->increment_progress( $this->get_job_id(), $new_processed, $new_failed, $cursor );
		if ( ! $saved ) {
			$this->log( 'The position could not be saved.', 'error' );
			return ! $has_progress;
		}

		$this->saved_processed += $new_processed;
		$this->saved_failed    += $new_failed;
		$this->saved_cursor     = null !== $cursor ? $cursor : $this->saved_cursor;

		return true;
	}

	public function get_job(): AIPS_Job_Record {
		return $this->job_record;
	}

	/**
	 * Alias of get_job() used by domain slice handlers.
	 *
	 * @return AIPS_Job_Record
	 */
	public function get_record(): AIPS_Job_Record {
		return $this->get_job();
	}

	public function get_job_id(): string {
		return $this->job_record->get_job_id();
	}

	public function get_job_type(): string {
		return $this->job_record->get_job_type();
	}

	public function get_payload(): array {
		return $this->job_record->get_payload();
	}

	public function get_cursor_id(): int {
		return $this->job_record->get_cursor_id();
	}

	/**
	 * Batch size for this slice: payload override, otherwise the registered type default.
	 *
	 * @return int
	 */
	public function get_batch_size(): int {
		$payload = $this->get_payload();
		if ( isset( $payload['batch_size'] ) ) {
			return max( 1, (int) $payload['batch_size'] );
		}

		if ( class_exists( 'AIPS_Container' ) ) {
			$registry = AIPS_Container::get_instance()->get_job_registry();
			$type     = $registry ? $registry->get( $this->get_job_type() ) : null;
			if ( $type ) {
				return max( 1, $type->get_batch_size() );
			}
		}

		return 10;
	}

	public function get_logger(): AIPS_Logger_Interface {
		return $this->logger;
	}

	/**
	 * Log a message with job context.
	 *
	 * @param string $message
	 * @param string $level
	 */
	public function log( string $message, string $level = 'info' ): void {
		$prefix = sprintf( '[Job %s:%s] ', $this->job_record->get_job_type(), substr( $this->job_record->get_job_id(), 0, 8 ) );
		$this->logger->log( $prefix . $message, $level );
	}

	/**
	 * Seconds elapsed since context initialization.
	 *
	 * @return float
	 */
	public function get_elapsed_seconds(): float {
		return microtime( true ) - $this->start_time;
	}

	/**
	 * Check whether the runner should yield (due to time or memory limit).
	 *
	 * @param int $reserve_seconds Minimum seconds required to continue another item. Default 3s.
	 * @return bool True if execution budget is exhausted and slice should yield.
	 */
	public function should_yield( int $reserve_seconds = 3 ): bool {
		$elapsed = $this->get_elapsed_seconds();
		if ( ( $elapsed + $reserve_seconds ) >= $this->time_budget_seconds ) {
			return true;
		}

		if ( $this->memory_limit_bytes > 0 ) {
			$current_memory = memory_get_usage( true );
			if ( $current_memory >= ( $this->memory_limit_bytes * 0.85 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve PHP's memory_limit to bytes via WordPress core's wp_convert_hr_to_bytes().
	 *
	 * @return int Memory limit in bytes. 0 means unlimited ('-1') or unknown
	 *             (unset/empty), which disables the memory guard in should_yield().
	 */
	private function calculate_memory_limit(): int {
		$limit = ini_get( 'memory_limit' );
		if ( false === $limit || '' === trim( $limit ) ) {
			return 0;
		}

		$bytes = wp_convert_hr_to_bytes( $limit );

		return $bytes > 0 ? $bytes : 0;
	}
}

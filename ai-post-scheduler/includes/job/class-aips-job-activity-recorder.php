<?php
/**
 * AIPS Job Activity Recorder — what happened to a job, for its timeline.
 *
 * Each job gets one history record, created on first use, whose log entries are
 * the events (see the EVENT_* constants). Post-generation jobs write their own
 * history for batches and posts, so only their pauses, resumes, retries,
 * cancellations and failures are recorded here. Other jobs (embeddings,
 * indexing, affiliate scans, auto-link runs) create no such records, so all
 * their events are.
 *
 * The record is an 'event', which keeps it out of the History list. It is
 * stored as completed from the start: it is a log, not a run, so it must never
 * be counted as in progress, stalled or failed.
 *
 * Recording is best effort. A failure here is logged and must never affect the job.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.2
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Job_Activity_Recorder {

	/** creation_method of the activity record. */
	const CREATION_METHOD = 'job_activity';

	const EVENT_STARTED   = 'started';
	const EVENT_PROGRESS  = 'progress';
	const EVENT_WAITING   = 'waiting';
	const EVENT_PAUSED    = 'paused';
	const EVENT_RESUMED   = 'resumed';
	const EVENT_RETRIED   = 'retried';
	const EVENT_ERROR     = 'error';
	const EVENT_FAILED    = 'failed';
	const EVENT_CANCELLED = 'cancelled';
	const EVENT_COMPLETED = 'completed';

	/** @var AIPS_History_Repository|null */
	private $history_repository;

	/** @var AIPS_Logger_Interface */
	private $logger;

	/** @var array<string,int> Activity record IDs found in this request, by job ID. */
	private $record_ids = array();

	/**
	 * @param AIPS_History_Repository|null $history_repository History storage.
	 * @param AIPS_Logger_Interface|null   $logger             Logger.
	 */
	public function __construct( ?AIPS_History_Repository $history_repository = null, ?AIPS_Logger_Interface $logger = null ) {
		$this->history_repository = $history_repository;
		$this->logger             = $logger ?: new AIPS_Logger();
	}

	/**
	 * Whether a job type needs an activity record.
	 *
	 * @param string $job_type Job type slug.
	 * @return bool False for types that write generation history themselves.
	 */
	public static function applies_to( string $job_type ): bool {
		return ! in_array(
			$job_type,
			array(
				AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_SLICE,
				AIPS_Job_Registry::TYPE_BULK_BATCH_SLICE,
				AIPS_Job_Registry::TYPE_BULK_POST_GENERATION,
				AIPS_Job_Registry::TYPE_BULK_POST_PUBLISH,
				AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION,
				AIPS_Job_Registry::TYPE_SCHEDULE_BATCH_SLICE,
			),
			true
		);
	}

	/**
	 * Add one entry to a job's activity.
	 *
	 * Jobs that write generation history get only the events that history does not
	 * show: what people did to the job, and that it failed.
	 *
	 * @param string $job_id   Job ID.
	 * @param string $job_type Job type slug.
	 * @param string $event    One of the EVENT_* constants.
	 * @param string $message  Translated text shown on the timeline.
	 * @return void
	 */
	public function record( string $job_id, string $job_type, string $event, string $message ): void {
		$always = array( self::EVENT_PAUSED, self::EVENT_RESUMED, self::EVENT_RETRIED, self::EVENT_CANCELLED, self::EVENT_FAILED );
		if ( '' === $job_id || ( ! in_array( $event, $always, true ) && ! self::applies_to( $job_type ) ) || ! AIPS_Job_Repository::has_link_columns() ) {
			return;
		}

		try {
			$record_id = $this->get_record_id( $job_id );
			$is_error  = in_array( $event, array( self::EVENT_ERROR, self::EVENT_FAILED ), true );
			$log_id    = $this->get_repository()->add_log_entry(
				$record_id,
				array(
					'log_subtype' => $is_error ? 'error' : 'activity',
					'message'     => $message,
					'timestamp'   => AIPS_DateTime::now()->timestamp(),
					'context'     => array( 'job_event' => $event ),
				),
				$is_error ? AIPS_History_Type::ERROR : AIPS_History_Type::ACTIVITY
			);
			if ( ! $log_id ) {
				throw new RuntimeException( 'the entry was not saved. ' . $this->get_repository()->get_last_error() );
			}
		} catch ( Throwable $e ) {
			$this->logger->log( sprintf( 'Could not record "%s" in the activity of job %s: %s', $event, $job_id, $e->getMessage() ), 'warning' );
		}
	}

	/**
	 * Add an entry, naming the signed-in user when a person did it.
	 *
	 * @param string $job_id    Job ID.
	 * @param string $job_type  Job type slug.
	 * @param string $event     One of the EVENT_* constants.
	 * @param string $message   Text when nobody is signed in.
	 * @param string $by_format Text with a %s placeholder for the user's name.
	 * @return void
	 */
	public function record_action( string $job_id, string $job_type, string $event, string $message, string $by_format ): void {
		// A slice may act as a user, but what it does is still the job's own doing.
		$user = '' === AIPS_Job_Scope::get() ? wp_get_current_user() : null;

		if ( $user && $user->exists() ) {
			try {
				$message = sprintf( $by_format, $user->display_name );
			} catch ( Throwable $e ) {
				// A translation with a wrong placeholder: keep the text without the name.
				$this->logger->log( sprintf( 'Could not name the user in the activity of job %s: %s', $job_id, $e->getMessage() ), 'warning' );
			}
		}

		$this->record( $job_id, $job_type, $event, $message );
	}

	/**
	 * The event a log row of an activity record stands for.
	 *
	 * @param object $log Log row.
	 * @return string One of the EVENT_* constants, or ''.
	 */
	public static function get_event( object $log ): string {
		$details = json_decode( (string) $log->details, true );

		return isset( $details['context']['job_event'] ) ? (string) $details['context']['job_event'] : '';
	}

	/**
	 * The newest event recorded for a job.
	 *
	 * @param string $job_id Job ID.
	 * @return string|null One of the EVENT_* constants, '' when nothing is recorded,
	 *                     or null when it could not be read.
	 */
	public function get_last_event( string $job_id ): ?string {
		if ( ! AIPS_Job_Repository::has_link_columns() ) {
			return '';
		}

		try {
			$record_id = $this->get_repository()->find_id_by_job( $job_id, self::CREATION_METHOD );
			$this->throw_on_failed_read();
			if ( $record_id <= 0 ) {
				return '';
			}

			$logs = $this->get_repository()->get_logs_by_history_id( $record_id, array(), 1 );
			$this->throw_on_failed_read();

			return ! empty( $logs ) ? self::get_event( $logs[0] ) : '';
		} catch ( Throwable $e ) {
			$this->logger->log( sprintf( 'Could not read the last activity of job %s: %s', $job_id, $e->getMessage() ), 'warning' );
			return null;
		}
	}

	/**
	 * Whether progress is worth an entry: once per tenth of the total.
	 *
	 * @param int $before Items handled before the slice.
	 * @param int $after  Items handled after it.
	 * @param int $total  Items in the job.
	 * @return bool
	 */
	public static function is_progress_step( int $before, int $after, int $total ): bool {
		return $total > 0 && (int) floor( 10 * $after / $total ) > (int) floor( 10 * $before / $total );
	}

	/**
	 * Delete the activity of jobs that have been removed.
	 *
	 * @param int $cutoff Only records created before this Unix timestamp.
	 * @return void
	 */
	public function prune( int $cutoff ): void {
		if ( ! AIPS_Job_Repository::has_link_columns() ) {
			return;
		}

		try {
			$repository = $this->get_repository();
			$record_ids = $repository->get_orphaned_job_record_ids( self::CREATION_METHOD, $cutoff );
			$this->throw_on_failed_read();

			if ( false === $repository->delete_bulk( $record_ids ) ) {
				throw new RuntimeException( $repository->get_last_error() );
			}
		} catch ( Throwable $e ) {
			$this->logger->log( 'Could not delete the activity of removed jobs: ' . $e->getMessage(), 'warning' );
		}
	}

	/**
	 * The job's activity record, created on first use.
	 *
	 * @param string $job_id Job ID.
	 * @return int
	 * @throws RuntimeException When it could not be read or created.
	 */
	private function get_record_id( string $job_id ): int {
		if ( empty( $this->record_ids[ $job_id ] ) ) {
			$repository = $this->get_repository();
			$record_id  = $repository->find_id_by_job( $job_id, self::CREATION_METHOD );
			$this->throw_on_failed_read();

			if ( $record_id <= 0 ) {
				$now       = AIPS_DateTime::now()->timestamp();
				$record_id = (int) $repository->create(
					array(
						'uuid'            => AIPS_Utilities::generate_uuid(),
						'job_id'          => $job_id,
						'creation_method' => self::CREATION_METHOD,
						'record_kind'     => AIPS_History_Record_Kind::EVENT,
						'status'          => 'completed',
						'created_at'      => $now,
					)
				);
				$error     = $repository->get_last_error();

				// Another request may have created one since the lookup. The timeline
				// reads only the lowest ID, so both must write to that one.
				$record_id = $repository->find_id_by_job( $job_id, self::CREATION_METHOD ) ?: $record_id;
				if ( $record_id <= 0 ) {
					throw new RuntimeException( 'the record was not created. ' . $error );
				}
			}

			$this->record_ids[ $job_id ] = $record_id;
		}

		return $this->record_ids[ $job_id ];
	}

	/**
	 * Tell a failed query from one that found nothing. Call right after a read.
	 *
	 * @return void
	 * @throws RuntimeException When the last query failed.
	 */
	private function throw_on_failed_read(): void {
		$error = $this->get_repository()->get_last_error();
		if ( '' !== $error ) {
			throw new RuntimeException( $error );
		}
	}

	/**
	 * @return AIPS_History_Repository
	 */
	private function get_repository(): AIPS_History_Repository {
		if ( null === $this->history_repository ) {
			$this->history_repository = AIPS_History_Repository::instance();
		}

		return $this->history_repository;
	}
}

<?php
/**
 * AIPS Job Activity Recorder — history for jobs that generate no posts.
 *
 * Post-generation jobs already write history for every batch and post. Other
 * jobs (embeddings, indexing, affiliate scans, auto-link runs) wrote none, so
 * each of them gets one history record whose log entries say what happened:
 * started, progress, waiting, paused, resumed, failed, finished.
 *
 * The record is an 'event', which keeps it out of the History list. It is
 * stored as completed from the start: it is a log, not a run, so it must never
 * be counted as in progress, stalled or failed.
 *
 * Recording is best effort. A failure here must never affect the job.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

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

	/** @var array<string,int> Activity record IDs found in this request, by job ID. */
	private $record_ids = array();

	/**
	 * @param AIPS_History_Repository|null $history_repository History storage.
	 */
	public function __construct( ?AIPS_History_Repository $history_repository = null ) {
		$this->history_repository = $history_repository;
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
			if ( $record_id <= 0 ) {
				return;
			}

			$is_error = in_array( $event, array( self::EVENT_ERROR, self::EVENT_FAILED ), true );
			$this->get_repository()->add_log_entry(
				$record_id,
				array(
					'log_subtype' => $is_error ? 'error' : 'activity',
					'message'     => $message,
					'timestamp'   => AIPS_DateTime::now()->timestamp(),
					'context'     => array( 'job_event' => $event ),
				),
				$is_error ? AIPS_History_Type::ERROR : AIPS_History_Type::ACTIVITY
			);
		} catch ( Throwable $e ) {
			( new AIPS_Logger() )->log( sprintf( 'Could not record activity for job %s: %s', $job_id, $e->getMessage() ), 'warning' );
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
				( new AIPS_Logger() )->log( sprintf( 'Could not name the user in the activity of job %s: %s', $job_id, $e->getMessage() ), 'warning' );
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
	 * @return string One of the EVENT_* constants, or '' when nothing is recorded.
	 */
	public function get_last_event( string $job_id ): string {
		try {
			$record_id = $this->get_repository()->find_id_by_job( $job_id, self::CREATION_METHOD );
			$logs      = $record_id > 0 ? $this->get_repository()->get_logs_by_history_id( $record_id, array(), 1 ) : array();

			return ! empty( $logs ) ? self::get_event( $logs[0] ) : '';
		} catch ( Throwable $e ) {
			return '';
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
		try {
			$repository = $this->get_repository();
			$repository->delete_bulk( $repository->get_orphaned_job_record_ids( self::CREATION_METHOD, $cutoff ) );
		} catch ( Throwable $e ) {
			( new AIPS_Logger() )->log( 'Could not delete the activity of removed jobs: ' . $e->getMessage(), 'warning' );
		}
	}

	/**
	 * The job's activity record, created on first use.
	 *
	 * @param string $job_id Job ID.
	 * @return int 0 when it could not be created.
	 */
	private function get_record_id( string $job_id ): int {
		if ( empty( $this->record_ids[ $job_id ] ) ) {
			$repository = $this->get_repository();
			$record_id  = $repository->find_id_by_job( $job_id, self::CREATION_METHOD );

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

				// Another request may have created one since the lookup. The timeline
				// reads only the lowest ID, so both must write to that one.
				$record_id = $repository->find_id_by_job( $job_id, self::CREATION_METHOD ) ?: $record_id;
			}

			$this->record_ids[ $job_id ] = $record_id;
		}

		return $this->record_ids[ $job_id ];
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

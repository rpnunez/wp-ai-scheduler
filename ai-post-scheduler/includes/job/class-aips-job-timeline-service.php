<?php
/**
 * AIPS Job Timeline Service — the history shown in the Job details modal.
 *
 * Merges two things linked to a job, newest first:
 * - the history records its slices created (batches and generated posts);
 * - the entries of its activity record (see AIPS_Job_Activity_Recorder).
 *
 * @package AI_Post_Scheduler
 * @since 3.12.2
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Job_Timeline_Service {

	/** Most entries shown for one job. */
	const MAX_ITEMS = 100;

	/** @var AIPS_History_Repository */
	private $history_repository;

	/** @var AIPS_Logger_Interface */
	private $logger;

	/**
	 * @param AIPS_History_Repository|null $history_repository History storage.
	 * @param AIPS_Logger_Interface|null   $logger             Logger.
	 */
	public function __construct( ?AIPS_History_Repository $history_repository = null, ?AIPS_Logger_Interface $logger = null ) {
		$this->logger             = $logger ?: new AIPS_Logger();
		$this->history_repository = $history_repository ?: AIPS_History_Repository::instance();
	}

	/**
	 * Timeline of a job, newest first.
	 *
	 * @param string $job_id Job ID.
	 * @return array{items:array[],has_more:bool,failed:bool} `failed` when a query
	 *         failed, so entries may be missing.
	 */
	public function get_timeline( string $job_id ): array {
		// Nothing is linked to jobs until the 3.12.2 upgrade has finished.
		if ( ! AIPS_Job_Repository::has_link_columns() ) {
			return array(
				'items'    => array(),
				'has_more' => false,
				'failed'   => false,
			);
		}

		// One more than is shown, to know whether older entries were left out.
		$limit = self::MAX_ITEMS + 1;
		$items = array();
		$runs  = $this->history_repository->get_runs_by_job( $job_id, $limit );
		// A failed query returns no rows, so read the error after each one.
		$errors = array( $this->history_repository->get_last_error() );

		// Load the posts with one query; format_run() needs each of them.
		_prime_post_caches( array_filter( array_map( 'intval', wp_list_pluck( $runs, 'post_id' ) ) ), false, false );

		foreach ( $runs as $run ) {
			$items[] = $this->format_run( $run );
		}

		$activity_id = $this->history_repository->find_id_by_job( $job_id, AIPS_Job_Activity_Recorder::CREATION_METHOD );
		$errors[]    = $this->history_repository->get_last_error();
		if ( $activity_id > 0 ) {
			$logs     = $this->history_repository->get_logs_by_history_id( $activity_id, array(), $limit );
			$errors[] = $this->history_repository->get_last_error();
			foreach ( $logs as $log ) {
				$items[] = $this->format_activity( $log );
			}
		}

		$errors = array_unique( array_filter( $errors, 'strlen' ) );
		if ( $errors ) {
			$this->logger->log( sprintf( 'The timeline of job %s could not be loaded completely: %s', $job_id, implode( '; ', $errors ) ), 'error' );
		}

		usort(
			$items,
			static function ( array $a, array $b ): int {
				// Activity entries have no history_id. They go above history of the
				// same second, because sort IDs of the two are from different tables.
				return array( $b['timestamp'], 0 === $b['history_id'], $b['sort_id'] ) <=> array( $a['timestamp'], 0 === $a['history_id'], $a['sort_id'] );
			}
		);

		return array(
			'items'    => array_slice( $items, 0, self::MAX_ITEMS ),
			'has_more' => count( $items ) > self::MAX_ITEMS,
			'failed'   => ! empty( $errors ),
		);
	}

	/**
	 * @param object $run History row.
	 * @return array
	 */
	private function format_run( object $run ): array {
		// 'stalled' when a 'processing' run has logged nothing for longer than
		// AIPS_History_Stalled_Policy allows, usually because its worker was killed.
		$status  = (string) $run->effective_status;
		$post_id = (int) $run->post_id;
		$post    = $post_id > 0 ? get_post( $post_id ) : null;

		return array(
			'history_id'   => (int) $run->id,
			'sort_id'      => (int) $run->id,
			'title'        => AIPS_History_Labels::get_display_title( $run ),
			'message'      => (string) $run->error_message,
			'status'       => sanitize_html_class( $status ),
			'status_label' => $this->get_run_status_label( $status ),
			'post_url'     => $post ? (string) get_edit_post_link( $post_id, 'raw' ) : '',
			'timestamp'    => (int) $run->created_at,
			'date'         => AIPS_DateTime::formatDisplayOrFallback( (int) $run->created_at ),
		);
	}

	/**
	 * @param object $log Log row of the activity record.
	 * @return array
	 */
	private function format_activity( object $log ): array {
		$details = json_decode( (string) $log->details, true );
		$details = is_array( $details ) ? $details : array();
		$event   = AIPS_Job_Activity_Recorder::get_event( $log );

		return array(
			'history_id'   => 0,
			'sort_id'      => (int) $log->id,
			'title'        => isset( $details['message'] ) ? (string) $details['message'] : '',
			'message'      => '',
			'status'       => sanitize_html_class( $event ),
			'status_label' => $this->get_event_label( $event ),
			'post_url'     => '',
			'timestamp'    => (int) $log->timestamp,
			'date'         => AIPS_DateTime::formatDisplayOrFallback( (int) $log->timestamp ),
		);
	}

	/**
	 * Label for the status of a history record (`aips_history.status`).
	 *
	 * @param string $status Stored status, or 'stalled'.
	 * @return string
	 */
	private function get_run_status_label( string $status ): string {
		$labels = array(
			'pending'    => __( 'Pending', 'ai-post-scheduler' ),
			'processing' => __( 'Running', 'ai-post-scheduler' ),
			'completed'  => __( 'Completed', 'ai-post-scheduler' ),
			'partial'    => __( 'Partial', 'ai-post-scheduler' ),
			'stalled'    => __( 'Stalled', 'ai-post-scheduler' ),
			'failed'     => __( 'Failed', 'ai-post-scheduler' ),
			'terminated' => __( 'Stopped', 'ai-post-scheduler' ),
		);

		return isset( $labels[ $status ] ) ? $labels[ $status ] : ucfirst( str_replace( '_', ' ', $status ) );
	}

	/**
	 * Label for an entry of the activity record.
	 *
	 * @param string $event One of the AIPS_Job_Activity_Recorder::EVENT_* constants.
	 * @return string
	 */
	private function get_event_label( string $event ): string {
		$labels = array(
			AIPS_Job_Activity_Recorder::EVENT_STARTED   => __( 'Started', 'ai-post-scheduler' ),
			AIPS_Job_Activity_Recorder::EVENT_PROGRESS  => __( 'Progress', 'ai-post-scheduler' ),
			AIPS_Job_Activity_Recorder::EVENT_WAITING   => __( 'Waiting', 'ai-post-scheduler' ),
			AIPS_Job_Activity_Recorder::EVENT_PAUSED    => __( 'Paused', 'ai-post-scheduler' ),
			AIPS_Job_Activity_Recorder::EVENT_RESUMED   => __( 'Resumed', 'ai-post-scheduler' ),
			AIPS_Job_Activity_Recorder::EVENT_RETRIED   => __( 'Retried', 'ai-post-scheduler' ),
			AIPS_Job_Activity_Recorder::EVENT_ERROR     => __( 'Error', 'ai-post-scheduler' ),
			AIPS_Job_Activity_Recorder::EVENT_FAILED    => __( 'Failed', 'ai-post-scheduler' ),
			AIPS_Job_Activity_Recorder::EVENT_CANCELLED => __( 'Stopped', 'ai-post-scheduler' ),
			AIPS_Job_Activity_Recorder::EVENT_COMPLETED => __( 'Completed', 'ai-post-scheduler' ),
		);

		return isset( $labels[ $event ] ) ? $labels[ $event ] : ucfirst( $event );
	}
}

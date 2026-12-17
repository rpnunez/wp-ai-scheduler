<?php
/**
 * Daily Summary Service
 *
 * Builds the daily operational summary for a given date (used by both the
 * scheduled daily summary notification/webhook and the REST/Ability endpoints).
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AIPS_Daily_Summary_Service
 */
class AIPS_Daily_Summary_Service {

	/**
	 * Cron hook for daily summary.
	 */
	const CRON_HOOK = 'aips_daily_summary';

	/**
	 * @var AIPS_History_Repository
	 */
	private $history_repo;

	/**
	 * @var AIPS_Schedule_Repository
	 */
	private $schedule_repo;

	/**
	 * Constructor.
	 *
	 * @param AIPS_History_Repository|null  $history_repo  History repository.
	 * @param AIPS_Schedule_Repository|null $schedule_repo Schedule repository.
	 */
	public function __construct(
		?AIPS_History_Repository $history_repo = null,
		?AIPS_Schedule_Repository $schedule_repo = null
	) {
		$this->history_repo  = $history_repo ?: AIPS_History_Repository::instance();
		$this->schedule_repo = $schedule_repo ?: AIPS_Schedule_Repository::instance();
	}

	/**
	 * Build a summary for the given date (YYYY-MM-DD in site timezone).
	 *
	 * @param string $date Optional date string (Y-m-d). Defaults to today.
	 * @return array<string, mixed>
	 */
	public function get_summary( $date = '' ) {
		if ( '' === $date || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			$date = AIPS_DateTime::now()->toSiteTimezone()->format( 'Y-m-d' );
		}

		$counts = array(
			'completed'  => 0,
			'failed'     => 0,
			'partial'    => 0,
			'processing' => 0,
		);

		$recent_failures = array();
		$history_result  = $this->history_repo->get_history(
			array(
				'per_page' => 200,
				'page'     => 1,
			)
		);

		$items = isset( $history_result['items'] ) && is_array( $history_result['items'] ) ? $history_result['items'] : array();
		foreach ( $items as $item ) {
			$created_at = isset( $item->created_at ) ? (string) $item->created_at : '';
			if ( 0 !== strpos( $created_at, $date ) ) {
				continue;
			}
			$status = isset( $item->status ) ? (string) $item->status : '';
			if ( isset( $counts[ $status ] ) ) {
				$counts[ $status ]++;
			}
			if ( in_array( $status, array( 'failed', 'partial' ), true ) && count( $recent_failures ) < 10 ) {
				$recent_failures[] = array(
					'id'            => (int) $item->id,
					'template_id'   => isset( $item->template_id ) ? (int) $item->template_id : 0,
					'status'        => $status,
					'error_message' => isset( $item->error_message ) ? (string) $item->error_message : '',
					'created_at'    => $created_at,
				);
			}
		}

		$all_schedules    = $this->schedule_repo->get_all( false );
		$active_schedules = 0;
		$paused_schedules = 0;
		if ( is_array( $all_schedules ) ) {
			foreach ( $all_schedules as $schedule ) {
				if ( ! empty( $schedule->is_active ) ) {
					$active_schedules++;
				} else {
					$paused_schedules++;
				}
			}
		}

		return array(
			'date'            => $date,
			'totals'          => $counts,
			'schedules'       => array(
				'active' => $active_schedules,
				'paused' => $paused_schedules,
			),
			'recent_failures' => $recent_failures,
			'generated_at'    => AIPS_DateTime::now()->toIso8601(),
		);
	}

	/**
	 * Build and dispatch today's daily summary notification/webhook.
	 *
	 * @return array<string, mixed>
	 */
	public function send_daily_summary() {
		$summary = $this->get_summary();
		$totals  = $summary['totals'];

		$title = sprintf(
			/* translators: %s: date */
			__( 'AIPS Daily Summary (%s)', 'ai-post-scheduler' ),
			$summary['date']
		);

		$message = sprintf(
			/* translators: 1: completed count, 2: failed count, 3: partial count, 4: active schedules */
			__( 'Completed: %1$d | Failed: %2$d | Partial: %3$d | Active schedules: %4$d', 'ai-post-scheduler' ),
			$totals['completed'],
			$totals['failed'],
			$totals['partial'],
			$summary['schedules']['active']
		);

		do_action( 'aips_daily_summary_ready', $summary, $title, $message );

		return $summary;
	}
}

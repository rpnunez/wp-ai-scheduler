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
	 * Build a summary for the given date (YYYY-MM-DD in site timezone).
	 *
	 * @param string $date Optional date string (Y-m-d). Defaults to today.
	 * @return array<string, mixed>
	 */
	public function get_summary( $date = '' ) {
		global $wpdb;

		if ( '' === $date || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			$date = current_time( 'Y-m-d' );
		}

		$start_dt = $date . ' 00:00:00';
		$end_dt   = $date . ' 23:59:59';

		$history_table  = $wpdb->prefix . 'aips_history';
		$schedule_table = $wpdb->prefix . 'aips_schedule';

		$status_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT status, COUNT(*) AS cnt FROM {$history_table} WHERE created_at BETWEEN %s AND %s GROUP BY status",
				$start_dt,
				$end_dt
			)
		);

		$counts = array(
			'completed'  => 0,
			'failed'     => 0,
			'partial'    => 0,
			'processing' => 0,
		);

		if ( is_array( $status_rows ) ) {
			foreach ( $status_rows as $row ) {
				$status = (string) $row->status;
				if ( isset( $counts[ $status ] ) ) {
					$counts[ $status ] = (int) $row->cnt;
				}
			}
		}

		$recent_failures = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, template_id, status, error_message, created_at FROM {$history_table} WHERE status IN ('failed', 'partial') AND created_at BETWEEN %s AND %s ORDER BY id DESC LIMIT 10",
				$start_dt,
				$end_dt
			),
			ARRAY_A
		);

		$active_schedules = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$schedule_table} WHERE is_active = 1" );
		$paused_schedules = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$schedule_table} WHERE is_active = 0" );

		return array(
			'date'             => $date,
			'totals'           => $counts,
			'schedules'        => array(
				'active' => $active_schedules,
				'paused' => $paused_schedules,
			),
			'recent_failures'  => is_array( $recent_failures ) ? $recent_failures : array(),
			'generated_at'     => gmdate( 'c' ),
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

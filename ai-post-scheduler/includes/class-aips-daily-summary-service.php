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
	 * Keep one single event scheduled for the next configured summary time.
	 *
	 * A single event (re-scheduled after each run) rather than a daily recurrence,
	 * so the site-local time holds across DST and setting changes.
	 *
	 * @return void
	 */
	public static function ensure_schedule() {
		$time = (string) AIPS_Config::get_instance()->get_option( 'aips_daily_summary_time' );
		if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ) {
			$time = '08:00';
		}

		$now  = AIPS_DateTime::now();
		$day  = $now->toSiteTimezone();
		$next = AIPS_DateTime::fromSiteLocal( $day->format( 'Y-m-d' ) . ' ' . $time );
		if ( $next->timestamp() <= $now->timestamp() ) {
			$next = AIPS_DateTime::fromSiteLocal( $day->advance( '+1 day' )->format( 'Y-m-d' ) . ' ' . $time );
		}

		$scheduled = wp_next_scheduled( self::CRON_HOOK );
		// An overdue event is left alone so WP-Cron can still run it.
		if ( $scheduled && ( $scheduled <= $now->timestamp() || $scheduled === $next->timestamp() ) ) {
			return;
		}
		if ( $scheduled ) {
			wp_unschedule_event( $scheduled, self::CRON_HOOK );
		}
		wp_schedule_single_event( $next->timestamp(), self::CRON_HOOK );
	}

	/**
	 * Build a summary for the given date (YYYY-MM-DD in site timezone).
	 *
	 * @param string $date Optional date string (Y-m-d). Defaults to today.
	 * @return array<string, mixed>
	 */
	public function get_summary( $date = '' ) {
		$valid_date = false;
		if ( is_string( $date ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) ) {
			$valid_date = checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
		}

		if ( ! $valid_date ) {
			$date = AIPS_DateTime::now()->toSiteTimezone()->format( 'Y-m-d' );
		}

		$counts = array(
			'completed'  => 0,
			'failed'     => 0,
			'partial'    => 0,
			'processing' => 0,
		);

		$recent_failures = array();
		$day_start       = AIPS_DateTime::fromSiteLocal( $date . ' 00:00:00' )->timestamp();
		$day_end         = AIPS_DateTime::fromSiteLocal( $date . ' 23:59:59' )->timestamp();
		$page            = 1;

		do {
			$history_result = $this->history_repo->get_history(
				array(
					'per_page'     => 200,
					'page'         => $page,
					'fields'       => 'summary',
					'created_from' => $day_start,
					'created_to'   => $day_end,
				)
			);

			$items = isset( $history_result['items'] ) && is_array( $history_result['items'] ) ? $history_result['items'] : array();
			foreach ( $items as $item ) {
				$status = isset( $item->status ) ? (string) $item->status : '';
				if ( 'indexed' === $status ) {
					$status = 'completed';
				}
				if ( isset( $counts[ $status ] ) ) {
					$counts[ $status ]++;
				}
				if ( in_array( $status, array( 'failed', 'partial' ), true ) && count( $recent_failures ) < 10 ) {
					$recent_failures[] = array(
						'id'            => (int) $item->id,
						'template_id'   => isset( $item->template_id ) ? (int) $item->template_id : 0,
						'status'        => $status,
						'error_message' => isset( $item->error_message ) ? (string) $item->error_message : '',
						'created_at'    => AIPS_DateTime::fromTimestamp( (int) $item->created_at )->toIso8601(),
					);
				}
			}

			$page++;
		} while ( $page <= (int) ( $history_result['pages'] ?? 0 ) );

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

		// Records the admin notification and enqueues subscribed webhooks.
		AIPS_Notifications::instance()->dispatch_notification(
			'daily_summary',
			array(
				'title'         => $title,
				'message'       => $message,
				'url'           => admin_url( 'admin.php?page=aips-history' ),
				'level'         => 'info',
				'meta'          => $summary,
				'dedupe_key'    => 'daily_summary_' . $summary['date'],
				'dedupe_window' => DAY_IN_SECONDS,
			)
		);

		do_action( 'aips_daily_summary_ready', $summary, $title, $message );

		return $summary;
	}
}

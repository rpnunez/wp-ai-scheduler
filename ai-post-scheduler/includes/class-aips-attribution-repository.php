<?php
/**
 * Repository for Outbound Affiliate Clicks, Ad Impressions & Revenue Attribution.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Attribution_Repository {

	/** @var wpdb */
	private $wpdb;

	/** @var string */
	private $table;

	public function __construct( $wpdb = null ) {
		global $wpdb;
		$this->wpdb  = $wpdb ? $wpdb : $GLOBALS['wpdb'];
		$this->table = $this->wpdb->prefix . 'aips_affiliate_clicks';
	}

	/**
	 * Record an attribution event (click, impression, or conversion).
	 *
	 * @param array $data Event fields.
	 * @return int|false
	 */
	public function record_event( array $data ) {
		$inserted = $this->wpdb->insert(
			$this->table,
			array(
				'offer_id'         => absint( $data['offer_id'] ?? 0 ),
				'post_id'          => absint( $data['post_id'] ?? 0 ),
				'ad_set_id'        => absint( $data['ad_set_id'] ?? 0 ),
				'event_type'       => sanitize_key( $data['event_type'] ?? 'click' ),
				'revenue_estimate' => (float) ( $data['revenue_estimate'] ?? 0.0 ),
				'created_at'       => AIPS_DateTime::now()->timestamp(),
			),
			array( '%d', '%d', '%d', '%s', '%f', '%d' )
		);

		return $inserted ? (int) $this->wpdb->insert_id : false;
	}

	/**
	 * Get aggregated attribution summary.
	 *
	 * @param int $days Lookback window in days.
	 * @return object|null
	 */
	public function get_summary( $days = 30 ) {
		$since = AIPS_DateTime::now()->timestamp() - ( absint( $days ) * DAY_IN_SECONDS );
		return $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT
					SUM(CASE WHEN event_type = 'click' THEN 1 ELSE 0 END) AS total_clicks,
					SUM(CASE WHEN event_type = 'impression' THEN 1 ELSE 0 END) AS total_impressions,
					SUM(CASE WHEN event_type = 'conversion' THEN 1 ELSE 0 END) AS total_conversions,
					COALESCE(SUM(CASE WHEN event_type = 'conversion' THEN revenue_estimate ELSE 0 END), 0) AS total_revenue
				 FROM {$this->table}
				 WHERE created_at >= %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$since
			)
		);
	}

	/**
	 * Per-ad-set impressions and clicks over the lookback window.
	 *
	 * @param int $days Lookback window in days.
	 * @return array Rows: ad_set_id, ad_set_name, impressions, clicks.
	 */
	public function get_stats_by_ad_set( $days = 30 ) {
		$ad_sets = $this->wpdb->prefix . 'aips_ad_sets';
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT e.ad_set_id, COALESCE(a.name, '') AS ad_set_name,
					SUM(CASE WHEN e.event_type = 'impression' THEN 1 ELSE 0 END) AS impressions,
					SUM(CASE WHEN e.event_type = 'click' THEN 1 ELSE 0 END) AS clicks
				 FROM {$this->table} e
				 LEFT JOIN {$ad_sets} a ON a.id = e.ad_set_id
				 WHERE e.ad_set_id > 0 AND e.created_at >= %d
				 GROUP BY e.ad_set_id, a.name
				 ORDER BY impressions DESC, clicks DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$this->since( $days )
			)
		);
	}

	/**
	 * Per-offer clicks and conversions over the lookback window.
	 *
	 * @param int $days Lookback window in days.
	 * @return array Rows: offer_id, offer_label, clicks, conversions, revenue.
	 */
	public function get_stats_by_offer( $days = 30 ) {
		$offers = $this->wpdb->prefix . 'aips_affiliate_links';
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT e.offer_id, COALESCE(NULLIF(o.label, ''), o.tag, '') AS offer_label,
					SUM(CASE WHEN e.event_type = 'click' THEN 1 ELSE 0 END) AS clicks,
					SUM(CASE WHEN e.event_type = 'conversion' THEN 1 ELSE 0 END) AS conversions,
					COALESCE(SUM(CASE WHEN e.event_type = 'conversion' THEN e.revenue_estimate ELSE 0 END), 0) AS revenue
				 FROM {$this->table} e
				 LEFT JOIN {$offers} o ON o.id = e.offer_id
				 WHERE e.offer_id > 0 AND e.created_at >= %d
				 GROUP BY e.offer_id, o.label, o.tag
				 ORDER BY clicks DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$this->since( $days )
			)
		);
	}

	/**
	 * Daily impression/click series for one ad set (or all events when 0).
	 *
	 * @param int $ad_set_id Ad set ID, or 0 for every event.
	 * @param int $days      Lookback window in days.
	 * @return array Rows: day (unix start of day, UTC), impressions, clicks.
	 */
	public function get_daily_series( $ad_set_id = 0, $days = 30 ) {
		$ad_set_id = absint( $ad_set_id );
		$where     = $ad_set_id > 0 ? 'AND ad_set_id = %d' : '';
		$params    = $ad_set_id > 0 ? array( $this->since( $days ), $ad_set_id ) : array( $this->since( $days ) );
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT FLOOR(created_at / 86400) * 86400 AS day,
					SUM(CASE WHEN event_type = 'impression' THEN 1 ELSE 0 END) AS impressions,
					SUM(CASE WHEN event_type = 'click' THEN 1 ELSE 0 END) AS clicks
				 FROM {$this->table}
				 WHERE created_at >= %d {$where}
				 GROUP BY day
				 ORDER BY day ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
				$params
			)
		);
	}

	/**
	 * Delete every event recorded for an ad set (used when the ad set is deleted).
	 *
	 * @param int $ad_set_id Ad set ID.
	 * @return void
	 */
	public function delete_for_ad_set( $ad_set_id ) {
		$this->wpdb->delete( $this->table, array( 'ad_set_id' => absint( $ad_set_id ) ), array( '%d' ) );
	}

	/**
	 * @param int $days Lookback window in days.
	 * @return int Unix timestamp.
	 */
	private function since( $days ) {
		return AIPS_DateTime::now()->timestamp() - ( max( 1, absint( $days ) ) * DAY_IN_SECONDS );
	}
}

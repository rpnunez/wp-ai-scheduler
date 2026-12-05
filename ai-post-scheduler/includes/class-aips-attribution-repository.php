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
				'created_at'       => time(),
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
		$since = time() - ( absint( $days ) * DAY_IN_SECONDS );
		return $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT
					SUM(CASE WHEN event_type = 'click' THEN 1 ELSE 0 END) AS total_clicks,
					SUM(CASE WHEN event_type = 'impression' THEN 1 ELSE 0 END) AS total_impressions,
					SUM(CASE WHEN event_type = 'conversion' THEN 1 ELSE 0 END) AS total_conversions,
					COALESCE(SUM(revenue_estimate), 0) AS total_revenue
				 FROM {$this->table}
				 WHERE created_at >= %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$since
			)
		);
	}
}

<?php
/**
 * Repository for Outbound Affiliate Clicks, Ad Impressions & Revenue Attribution.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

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
	 * Get aggregated attribution summary over a rolling lookback window.
	 *
	 * Kept for callers that pass a day count; see get_totals_between().
	 *
	 * @param int $days Lookback window in days.
	 * @return object|null
	 */
	public function get_summary( $days = 30 ) {
		return $this->get_totals_between( $this->since( $days ), AIPS_DateTime::now()->timestamp() );
	}

	/**
	 * Totals for a time range, split so ad and affiliate metrics never mix.
	 *
	 * Columns: total_clicks, ad_clicks, offer_clicks, total_impressions (ad
	 * impressions, i.e. impression events tied to an ad set), total_conversions,
	 * ad_conversions, offer_conversions, total_revenue, ad_revenue, offer_revenue.
	 * Revenue is the sum of revenue_estimate on conversion events only.
	 *
	 * @param int $start Range start, Unix timestamp (UTC, inclusive).
	 * @param int $end   Range end, Unix timestamp (UTC, inclusive).
	 * @return object|null
	 */
	public function get_totals_between( $start, $end ) {
		return $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT
					SUM(CASE WHEN event_type = 'click' THEN 1 ELSE 0 END) AS total_clicks,
					SUM(CASE WHEN event_type = 'click' AND ad_set_id > 0 THEN 1 ELSE 0 END) AS ad_clicks,
					SUM(CASE WHEN event_type = 'click' AND offer_id > 0 THEN 1 ELSE 0 END) AS offer_clicks,
					SUM(CASE WHEN event_type = 'impression' AND ad_set_id > 0 THEN 1 ELSE 0 END) AS total_impressions,
					SUM(CASE WHEN event_type = 'conversion' THEN 1 ELSE 0 END) AS total_conversions,
					SUM(CASE WHEN event_type = 'conversion' AND ad_set_id > 0 THEN 1 ELSE 0 END) AS ad_conversions,
					SUM(CASE WHEN event_type = 'conversion' AND offer_id > 0 THEN 1 ELSE 0 END) AS offer_conversions,
					COALESCE(SUM(CASE WHEN event_type = 'conversion' THEN revenue_estimate ELSE 0 END), 0) AS total_revenue,
					COALESCE(SUM(CASE WHEN event_type = 'conversion' AND ad_set_id > 0 THEN revenue_estimate ELSE 0 END), 0) AS ad_revenue,
					COALESCE(SUM(CASE WHEN event_type = 'conversion' AND offer_id > 0 THEN revenue_estimate ELSE 0 END), 0) AS offer_revenue
				 FROM {$this->table}
				 WHERE created_at BETWEEN %d AND %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				absint( $start ),
				absint( $end )
			)
		);
	}

	/**
	 * Per-ad-set impressions and clicks over a rolling lookback window.
	 *
	 * @param int $days Lookback window in days.
	 * @return array Rows: ad_set_id, ad_set_name, impressions, clicks, conversions, revenue.
	 */
	public function get_stats_by_ad_set( $days = 30 ) {
		return $this->get_ad_set_stats_between( $this->since( $days ), AIPS_DateTime::now()->timestamp() );
	}

	/**
	 * Per-ad-set stats for a time range, only for ad sets with recorded events.
	 *
	 * @param int $start     Range start, Unix timestamp (UTC, inclusive).
	 * @param int $end       Range end, Unix timestamp (UTC, inclusive).
	 * @param int $ad_set_id Limit to one ad set, or 0 for all.
	 * @param int $limit     Page size, or 0 for every row.
	 * @param int $offset    Page offset (used with $limit).
	 * @return array Rows: ad_set_id, ad_set_name, impressions, clicks, conversions, revenue.
	 */
	public function get_ad_set_stats_between( $start, $end, $ad_set_id = 0, $limit = 0, $offset = 0 ) {
		$ad_sets   = $this->wpdb->prefix . 'aips_ad_sets';
		$ad_set_id = absint( $ad_set_id );
		$params    = array( absint( $start ), absint( $end ) );
		$where     = '';
		if ( $ad_set_id > 0 ) {
			$where    = 'AND e.ad_set_id = %d';
			$params[] = $ad_set_id;
		}
		$paging = $this->paging_clause( $limit, $offset, $params );

		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT e.ad_set_id, COALESCE(a.name, '') AS ad_set_name,
					SUM(CASE WHEN e.event_type = 'impression' THEN 1 ELSE 0 END) AS impressions,
					SUM(CASE WHEN e.event_type = 'click' THEN 1 ELSE 0 END) AS clicks,
					SUM(CASE WHEN e.event_type = 'conversion' THEN 1 ELSE 0 END) AS conversions,
					COALESCE(SUM(CASE WHEN e.event_type = 'conversion' THEN e.revenue_estimate ELSE 0 END), 0) AS revenue
				 FROM {$this->table} e
				 LEFT JOIN {$ad_sets} a ON a.id = e.ad_set_id
				 WHERE e.ad_set_id > 0 AND e.created_at BETWEEN %d AND %d {$where}
				 GROUP BY e.ad_set_id, a.name
				 ORDER BY impressions DESC, clicks DESC, e.ad_set_id ASC {$paging}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);
	}

	/**
	 * Per-offer clicks and conversions over a rolling lookback window.
	 *
	 * @param int $days Lookback window in days.
	 * @return array Rows: offer_id, offer_label, clicks, conversions, revenue.
	 */
	public function get_stats_by_offer( $days = 30 ) {
		return $this->get_offer_stats_between( $this->since( $days ), AIPS_DateTime::now()->timestamp() );
	}

	/**
	 * Per-offer stats for a time range, only for offers with recorded events.
	 *
	 * @param int $start    Range start, Unix timestamp (UTC, inclusive).
	 * @param int $end      Range end, Unix timestamp (UTC, inclusive).
	 * @param int $offer_id Limit to one offer, or 0 for all.
	 * @param int $limit    Page size, or 0 for every row.
	 * @param int $offset   Page offset (used with $limit).
	 * @return array Rows: offer_id, offer_label, clicks, conversions, revenue.
	 */
	public function get_offer_stats_between( $start, $end, $offer_id = 0, $limit = 0, $offset = 0 ) {
		$offers   = $this->wpdb->prefix . 'aips_affiliate_links';
		$offer_id = absint( $offer_id );
		$params   = array( absint( $start ), absint( $end ) );
		$where    = '';
		if ( $offer_id > 0 ) {
			$where    = 'AND e.offer_id = %d';
			$params[] = $offer_id;
		}
		$paging = $this->paging_clause( $limit, $offset, $params );

		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT e.offer_id, COALESCE(NULLIF(o.label, ''), o.tag, '') AS offer_label,
					SUM(CASE WHEN e.event_type = 'click' THEN 1 ELSE 0 END) AS clicks,
					SUM(CASE WHEN e.event_type = 'conversion' THEN 1 ELSE 0 END) AS conversions,
					COALESCE(SUM(CASE WHEN e.event_type = 'conversion' THEN e.revenue_estimate ELSE 0 END), 0) AS revenue
				 FROM {$this->table} e
				 LEFT JOIN {$offers} o ON o.id = e.offer_id
				 WHERE e.offer_id > 0 AND e.created_at BETWEEN %d AND %d {$where}
				 GROUP BY e.offer_id, o.label, o.tag
				 ORDER BY clicks DESC, conversions DESC, e.offer_id ASC {$paging}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);
	}

	/**
	 * Daily impression/click series for one ad set (or all events when 0)
	 * over a rolling lookback window.
	 *
	 * @param int $ad_set_id Ad set ID, or 0 for every event.
	 * @param int $days      Lookback window in days.
	 * @return array Rows: day (unix start of day, UTC), impressions, clicks, ad_clicks, offer_clicks, conversions.
	 */
	public function get_daily_series( $ad_set_id = 0, $days = 30 ) {
		return $this->get_daily_series_between( $this->since( $days ), AIPS_DateTime::now()->timestamp(), $ad_set_id );
	}

	/**
	 * Daily series for a time range, bucketed by UTC day.
	 *
	 * Only days with at least one event are returned; callers fill gaps.
	 *
	 * @param int $start     Range start, Unix timestamp (UTC, inclusive).
	 * @param int $end       Range end, Unix timestamp (UTC, inclusive).
	 * @param int $ad_set_id Limit to one ad set, or 0.
	 * @param int $offer_id  Limit to one offer, or 0.
	 * @return array Rows: day (unix start of day, UTC), impressions, clicks, ad_clicks, offer_clicks, conversions.
	 */
	public function get_daily_series_between( $start, $end, $ad_set_id = 0, $offer_id = 0 ) {
		$ad_set_id = absint( $ad_set_id );
		$offer_id  = absint( $offer_id );
		$params    = array( absint( $start ), absint( $end ) );
		$where     = '';
		if ( $ad_set_id > 0 ) {
			$where   .= ' AND ad_set_id = %d';
			$params[] = $ad_set_id;
		}
		if ( $offer_id > 0 ) {
			$where   .= ' AND offer_id = %d';
			$params[] = $offer_id;
		}

		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT FLOOR(created_at / 86400) * 86400 AS day,
					SUM(CASE WHEN event_type = 'impression' AND ad_set_id > 0 THEN 1 ELSE 0 END) AS impressions,
					SUM(CASE WHEN event_type = 'click' THEN 1 ELSE 0 END) AS clicks,
					SUM(CASE WHEN event_type = 'click' AND ad_set_id > 0 THEN 1 ELSE 0 END) AS ad_clicks,
					SUM(CASE WHEN event_type = 'click' AND offer_id > 0 THEN 1 ELSE 0 END) AS offer_clicks,
					SUM(CASE WHEN event_type = 'conversion' THEN 1 ELSE 0 END) AS conversions
				 FROM {$this->table}
				 WHERE created_at BETWEEN %d AND %d{$where}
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
	 * Build a LIMIT/OFFSET clause and append its values to $params.
	 *
	 * @param int   $limit  Page size, or 0 for no limit.
	 * @param int   $offset Offset.
	 * @param array $params Prepared-statement params (by reference).
	 * @return string
	 */
	private function paging_clause( $limit, $offset, array &$params ) {
		$limit = absint( $limit );
		if ( $limit <= 0 ) {
			return '';
		}
		$params[] = $limit;
		$params[] = absint( $offset );
		return 'LIMIT %d OFFSET %d';
	}

	/**
	 * @param int $days Lookback window in days.
	 * @return int Unix timestamp.
	 */
	private function since( $days ) {
		return AIPS_DateTime::now()->timestamp() - ( max( 1, absint( $days ) ) * DAY_IN_SECONDS );
	}
}

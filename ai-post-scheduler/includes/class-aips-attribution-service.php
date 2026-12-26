<?php
/**
 * Service for Revenue & Conversion Attribution Dashboard.
 *
 * Metric definitions (issue #2507). Every ratio is null ("unavailable") when
 * its denominator is zero or the revenue it needs was never recorded; a null
 * is never reported as 0.
 *
 * - CTR    = ad-set clicks / ad-set impressions x 100. Affiliate offer clicks
 *            are not counted, because offers have no impression events.
 * - EPC    = offer revenue / offer clicks (earnings per affiliate click).
 * - Ad RPM = ad-set revenue / ad-set impressions x 1000. This is revenue per
 *            thousand ad impressions, not page RPM.
 * - Revenue is the sum of revenue_estimate on recorded conversion events.
 *   With no conversion events in scope it is unavailable (null), because
 *   clicks and impressions never carry revenue.
 *
 * All ranges and daily buckets are in UTC.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Attribution_Service {

	/** Longest range (days) a preset or custom range may cover. */
	const MAX_RANGE_DAYS = 366;

	/** @var AIPS_Attribution_Repository */
	private $repo;

	public function __construct( $repo = null ) {
		$this->repo = $repo ? $repo : new AIPS_Attribution_Repository();
	}

	/**
	 * Resolve a reporting range in UTC.
	 *
	 * A preset of N days covers today (UTC) and the N-1 full days before it:
	 * from 00:00:00 UTC N-1 days ago until now. A custom range covers
	 * start_date 00:00:00 to end_date 23:59:59 UTC, both inclusive.
	 *
	 * @param int      $days       Preset length in days (ignored for a custom range).
	 * @param string   $start_date Optional custom start, Y-m-d.
	 * @param string   $end_date   Optional custom end, Y-m-d.
	 * @param int|null $now        Current Unix timestamp (for tests).
	 * @return array|null Keys: start, end, days, start_date, end_date, timezone, custom. Null when a custom range is invalid.
	 */
	public static function resolve_range( $days = 30, $start_date = '', $end_date = '', $now = null ) {
		$now = null === $now ? AIPS_DateTime::now()->timestamp() : (int) $now;

		if ( '' !== (string) $start_date || '' !== (string) $end_date ) {
			$start = self::parse_date( $start_date );
			$end   = self::parse_date( $end_date );
			if ( null === $start || null === $end || $start > $end ) {
				return null;
			}
			$span = (int) ( ( $end - $start ) / DAY_IN_SECONDS ) + 1;
			if ( $span > self::MAX_RANGE_DAYS ) {
				return null;
			}

			return array(
				'start'      => $start,
				'end'        => $end + DAY_IN_SECONDS - 1,
				'days'       => $span,
				'start_date' => gmdate( 'Y-m-d', $start ),
				'end_date'   => gmdate( 'Y-m-d', $end ),
				'timezone'   => 'UTC',
				'custom'     => true,
			);
		}

		$days  = min( self::MAX_RANGE_DAYS, max( 1, absint( $days ) ) );
		$today = $now - ( $now % DAY_IN_SECONDS );
		$start = $today - ( ( $days - 1 ) * DAY_IN_SECONDS );

		return array(
			'start'      => $start,
			'end'        => $now,
			'days'       => $days,
			'start_date' => gmdate( 'Y-m-d', $start ),
			'end_date'   => gmdate( 'Y-m-d', $now ),
			'timezone'   => 'UTC',
			'custom'     => false,
		);
	}

	/**
	 * Click-through rate in percent, or null when there were no impressions.
	 *
	 * @param int $clicks      Ad-set clicks.
	 * @param int $impressions Ad-set impressions.
	 * @return float|null
	 */
	public static function compute_ctr( $clicks, $impressions ) {
		return $impressions > 0 ? round( ( $clicks / $impressions ) * 100, 2 ) : null;
	}

	/**
	 * Earnings per click, or null with no clicks or unknown revenue.
	 *
	 * @param float|null $revenue Offer revenue, null when unknown.
	 * @param int        $clicks  Offer clicks.
	 * @return float|null
	 */
	public static function compute_epc( $revenue, $clicks ) {
		return ( null !== $revenue && $clicks > 0 ) ? round( $revenue / $clicks, 4 ) : null;
	}

	/**
	 * Ad revenue per 1,000 ad impressions, or null with no impressions or unknown revenue.
	 *
	 * @param float|null $revenue     Ad-set revenue, null when unknown.
	 * @param int        $impressions Ad-set impressions.
	 * @return float|null
	 */
	public static function compute_rpm( $revenue, $impressions ) {
		return ( null !== $revenue && $impressions > 0 ) ? round( ( $revenue / $impressions ) * 1000, 2 ) : null;
	}

	/**
	 * Compute dashboard KPIs (clicks, impressions, conversions, revenue, CTR, EPC, ad RPM).
	 *
	 * @param int|array $range Lookback days, or a range from resolve_range().
	 * @return array
	 */
	public function get_dashboard_metrics( $range = 30 ) {
		$range   = $this->normalize_range( $range );
		$summary = $this->repo->get_totals_between( $range['start'], $range['end'] );
		$get     = function ( $key ) use ( $summary ) {
			return ( $summary && isset( $summary->$key ) ) ? $summary->$key : 0;
		};

		$impressions       = (int) $get( 'total_impressions' );
		$ad_clicks         = (int) $get( 'ad_clicks' );
		$offer_clicks      = (int) $get( 'offer_clicks' );
		$conversions       = (int) $get( 'total_conversions' );
		$ad_conversions    = (int) $get( 'ad_conversions' );
		$offer_conversions = (int) $get( 'offer_conversions' );

		$revenue       = $this->revenue_or_null( $get( 'total_revenue' ), $conversions );
		$ad_revenue    = $this->revenue_or_null( $get( 'ad_revenue' ), $ad_conversions );
		$offer_revenue = $this->revenue_or_null( $get( 'offer_revenue' ), $offer_conversions );

		return array(
			'total_clicks'      => (int) $get( 'total_clicks' ),
			'ad_clicks'         => $ad_clicks,
			'offer_clicks'      => $offer_clicks,
			'total_impressions' => $impressions,
			'total_conversions' => $conversions,
			'ad_conversions'    => $ad_conversions,
			'offer_conversions' => $offer_conversions,
			'total_revenue'     => $revenue,
			'ad_revenue'        => $ad_revenue,
			'offer_revenue'     => $offer_revenue,
			'ctr'               => self::compute_ctr( $ad_clicks, $impressions ),
			'epc'               => self::compute_epc( $offer_revenue, $offer_clicks ),
			'rpm'               => self::compute_rpm( $ad_revenue, $impressions ),
		);
	}

	/**
	 * Impressions, clicks and CTR for one ad set, with a daily series (stats modal).
	 *
	 * @param int       $ad_set_id Ad set ID.
	 * @param int|array $range     Lookback days, or a range from resolve_range().
	 * @return array
	 */
	public function get_ad_set_stats( $ad_set_id, $range = 30 ) {
		$ad_set_id = absint( $ad_set_id );
		$range     = $this->normalize_range( $range );
		$rows      = $ad_set_id > 0 ? $this->repo->get_ad_set_stats_between( $range['start'], $range['end'], $ad_set_id ) : array();
		$row       = ! empty( $rows ) ? $this->format_ad_set_row( $rows[0] ) : null;

		return array(
			'ad_set_id'   => $ad_set_id,
			'name'        => $row ? $row['name'] : '',
			'impressions' => $row ? $row['impressions'] : 0,
			'clicks'      => $row ? $row['clicks'] : 0,
			'ctr'         => $row ? $row['ctr'] : null,
			'conversions' => $row ? $row['conversions'] : 0,
			'revenue'     => $row ? $row['revenue'] : null,
			'rpm'         => $row ? $row['rpm'] : null,
			'daily'       => $this->format_daily( $this->repo->get_daily_series_between( $range['start'], $range['end'], $ad_set_id, 0 ), $range ),
			'range'       => $this->public_range( $range ),
		);
	}

	/**
	 * Clicks, conversions, revenue and EPC for one affiliate offer, with a daily series.
	 *
	 * @param int       $offer_id Offer ID.
	 * @param int|array $range    Lookback days, or a range from resolve_range().
	 * @return array
	 */
	public function get_offer_stats( $offer_id, $range = 30 ) {
		$offer_id = absint( $offer_id );
		$range    = $this->normalize_range( $range );
		$rows     = $offer_id > 0 ? $this->repo->get_offer_stats_between( $range['start'], $range['end'], $offer_id ) : array();
		$row      = ! empty( $rows ) ? $this->format_offer_row( $rows[0] ) : null;

		return array(
			'offer_id'    => $offer_id,
			'label'       => $row ? $row['label'] : '',
			'clicks'      => $row ? $row['clicks'] : 0,
			'conversions' => $row ? $row['conversions'] : 0,
			'revenue'     => $row ? $row['revenue'] : null,
			'epc'         => $row ? $row['epc'] : null,
			'daily'       => $this->format_daily( $this->repo->get_daily_series_between( $range['start'], $range['end'], 0, $offer_id ), $range ),
			'range'       => $this->public_range( $range ),
		);
	}

	/**
	 * Analytics for every ad set and offer plus overall totals and a daily series.
	 *
	 * @param int|array $range Lookback days, or a range from resolve_range().
	 * @return array
	 */
	public function get_analytics( $range = 30 ) {
		$range = $this->normalize_range( $range );

		$ad_sets = array();
		foreach ( $this->repo->get_ad_set_stats_between( $range['start'], $range['end'] ) as $row ) {
			$ad_sets[] = $this->format_ad_set_row( $row );
		}

		$offers = array();
		foreach ( $this->repo->get_offer_stats_between( $range['start'], $range['end'] ) as $row ) {
			$offers[] = $this->format_offer_row( $row );
		}

		return array(
			'totals'  => $this->get_dashboard_metrics( $range ),
			'ad_sets' => $ad_sets,
			'offers'  => $offers,
			'daily'   => $this->format_daily( $this->repo->get_daily_series_between( $range['start'], $range['end'] ), $range ),
			'range'   => $this->public_range( $range ),
		);
	}

	/**
	 * CSV export: hand one row per ad set and per offer to $write.
	 *
	 * Rows are read in pages so memory stays bounded. Each row is an array in
	 * the order of get_export_columns(); unavailable values are null.
	 *
	 * @param array    $range     Range from resolve_range().
	 * @param callable $write     Receives one row array at a time.
	 * @param int      $page_size Rows per query.
	 * @return int Rows written (excluding the header).
	 */
	public function export_rows( array $range, $write, $page_size = 500 ) {
		$range     = $this->normalize_range( $range );
		$page_size = max( 1, absint( $page_size ) );
		$start_iso = gmdate( 'Y-m-d\TH:i:s\Z', $range['start'] );
		$end_iso   = gmdate( 'Y-m-d\TH:i:s\Z', $range['end'] );
		$generated = gmdate( 'Y-m-d\TH:i:s\Z', AIPS_DateTime::now()->timestamp() );
		$count     = 0;

		for ( $offset = 0; ; $offset += $page_size ) {
			$rows = $this->repo->get_ad_set_stats_between( $range['start'], $range['end'], 0, $page_size, $offset );
			foreach ( $rows as $raw ) {
				$row = $this->format_ad_set_row( $raw );
				call_user_func( $write, array( 'ad_set', $row['ad_set_id'], $row['name'], $row['impressions'], $row['clicks'], $row['ctr'], $row['conversions'], $row['revenue'], null, $start_iso, $end_iso, $generated ) );
				++$count;
			}
			if ( count( $rows ) < $page_size ) {
				break;
			}
		}

		for ( $offset = 0; ; $offset += $page_size ) {
			$rows = $this->repo->get_offer_stats_between( $range['start'], $range['end'], 0, $page_size, $offset );
			foreach ( $rows as $raw ) {
				$row = $this->format_offer_row( $raw );
				call_user_func( $write, array( 'offer', $row['offer_id'], $row['label'], null, $row['clicks'], null, $row['conversions'], $row['revenue'], $row['epc'], $start_iso, $end_iso, $generated ) );
				++$count;
			}
			if ( count( $rows ) < $page_size ) {
				break;
			}
		}

		return $count;
	}

	/**
	 * CSV header row, in column order.
	 *
	 * type: "ad_set" or "offer". impressions and ctr are blank for offers
	 * (offers have no impression events); epc is blank for ad sets. revenue,
	 * ctr and epc are blank when unavailable. Times are ISO 8601 UTC.
	 *
	 * @return array
	 */
	public static function get_export_columns() {
		return array( 'type', 'id', 'name', 'impressions', 'clicks', 'ctr', 'conversions', 'revenue', 'epc', 'range_start', 'range_end', 'generated_at_utc' );
	}

	/**
	 * @param object $row Repository row.
	 * @return array
	 */
	private function format_ad_set_row( $row ) {
		$impressions = (int) $row->impressions;
		$clicks      = (int) $row->clicks;
		$conversions = isset( $row->conversions ) ? (int) $row->conversions : 0;
		$revenue     = $this->revenue_or_null( isset( $row->revenue ) ? $row->revenue : 0, $conversions );

		return array(
			'ad_set_id'   => (int) $row->ad_set_id,
			'name'        => (string) $row->ad_set_name,
			'impressions' => $impressions,
			'clicks'      => $clicks,
			'ctr'         => self::compute_ctr( $clicks, $impressions ),
			'conversions' => $conversions,
			'revenue'     => $revenue,
			'rpm'         => self::compute_rpm( $revenue, $impressions ),
		);
	}

	/**
	 * @param object $row Repository row.
	 * @return array
	 */
	private function format_offer_row( $row ) {
		$clicks      = (int) $row->clicks;
		$conversions = (int) $row->conversions;
		$revenue     = $this->revenue_or_null( $row->revenue, $conversions );

		return array(
			'offer_id'    => (int) $row->offer_id,
			'label'       => (string) $row->offer_label,
			'clicks'      => $clicks,
			'conversions' => $conversions,
			'revenue'     => $revenue,
			'epc'         => self::compute_epc( $revenue, $clicks ),
		);
	}

	/**
	 * Revenue is only known when at least one conversion was recorded.
	 *
	 * @param mixed $revenue     Summed revenue estimate.
	 * @param int   $conversions Conversion events in scope.
	 * @return float|null
	 */
	private function revenue_or_null( $revenue, $conversions ) {
		return $conversions > 0 ? round( (float) $revenue, 2 ) : null;
	}

	/**
	 * @param int|array $range Lookback days, or a resolved range.
	 * @return array
	 */
	private function normalize_range( $range ) {
		if ( is_array( $range ) && isset( $range['start'], $range['end'] ) ) {
			return $range;
		}
		return self::resolve_range( is_numeric( $range ) ? (int) $range : 30 );
	}

	/**
	 * @param array $range Resolved range.
	 * @return array
	 */
	private function public_range( array $range ) {
		return array(
			'start'      => gmdate( 'Y-m-d\TH:i:s\Z', $range['start'] ),
			'end'        => gmdate( 'Y-m-d\TH:i:s\Z', $range['end'] ),
			'start_date' => gmdate( 'Y-m-d', $range['start'] ),
			'end_date'   => gmdate( 'Y-m-d', $range['end'] ),
			'days'       => isset( $range['days'] ) ? (int) $range['days'] : 0,
			'timezone'   => 'UTC',
		);
	}

	/**
	 * Fill every UTC day of the range, so days with no events show as zero.
	 *
	 * @param array $rows  Daily rows from the repository.
	 * @param array $range Resolved range.
	 * @return array
	 */
	private function format_daily( array $rows, array $range ) {
		$by_day = array();
		foreach ( $rows as $row ) {
			$by_day[ (int) $row->day ] = $row;
		}

		$out   = array();
		$first = $range['start'] - ( $range['start'] % DAY_IN_SECONDS );
		for ( $day = $first; $day <= $range['end']; $day += DAY_IN_SECONDS ) {
			$row   = isset( $by_day[ $day ] ) ? $by_day[ $day ] : null;
			$out[] = array(
				'date'         => gmdate( 'Y-m-d', $day ),
				'impressions'  => $row ? (int) $row->impressions : 0,
				'clicks'       => $row ? (int) $row->clicks : 0,
				'ad_clicks'    => ( $row && isset( $row->ad_clicks ) ) ? (int) $row->ad_clicks : 0,
				'offer_clicks' => ( $row && isset( $row->offer_clicks ) ) ? (int) $row->offer_clicks : 0,
				'conversions'  => ( $row && isset( $row->conversions ) ) ? (int) $row->conversions : 0,
			);
		}
		return $out;
	}

	/**
	 * @param string $date Y-m-d.
	 * @return int|null Midnight UTC, or null when not a real date.
	 */
	private static function parse_date( $date ) {
		$date = (string) $date;
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		$ts = AIPS_DateTime::fromDate( $date )->timestamp();
		return $ts >= 0 ? $ts : null;
	}
}

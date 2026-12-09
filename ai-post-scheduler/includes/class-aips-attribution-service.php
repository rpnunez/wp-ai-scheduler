<?php
/**
 * Service for Revenue & Conversion Attribution Dashboard.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Attribution_Service {

	/** @var AIPS_Attribution_Repository */
	private $repo;

	public function __construct( $repo = null ) {
		$this->repo = $repo ? $repo : new AIPS_Attribution_Repository();
	}

	/**
	 * Compute dashboard KPIs (clicks, impressions, conversions, revenue, EPC, RPM).
	 *
	 * @param int $days Lookback window in days.
	 * @return array
	 */
	public function get_dashboard_metrics( $days = 30 ) {
		$summary     = $this->repo->get_summary( $days );
		$clicks      = $summary ? (int) $summary->total_clicks : 0;
		$impressions = $summary ? (int) $summary->total_impressions : 0;
		$conversions = $summary ? (int) $summary->total_conversions : 0;
		$revenue     = $summary ? (float) $summary->total_revenue : 0.0;

		$epc = $clicks > 0 ? round( $revenue / $clicks, 4 ) : 0.0;
		$rpm = $impressions > 0 ? round( ( $revenue / $impressions ) * 1000, 2 ) : 0.0;

		return array(
			'total_clicks'      => $clicks,
			'total_impressions' => $impressions,
			'total_conversions' => $conversions,
			'total_revenue'     => round( $revenue, 2 ),
			'epc'               => $epc,
			'rpm'               => $rpm,
		);
	}

	/**
	 * Impressions, clicks and CTR for one ad set, with a daily series (stats modal).
	 *
	 * @param int $ad_set_id Ad set ID.
	 * @param int $days      Lookback window in days.
	 * @return array
	 */
	public function get_ad_set_stats( $ad_set_id, $days = 30 ) {
		$ad_set_id   = absint( $ad_set_id );
		$impressions = 0;
		$clicks      = 0;
		foreach ( $this->repo->get_stats_by_ad_set( $days ) as $row ) {
			if ( (int) $row->ad_set_id === $ad_set_id ) {
				$impressions = (int) $row->impressions;
				$clicks      = (int) $row->clicks;
				break;
			}
		}

		return array(
			'ad_set_id'   => $ad_set_id,
			'impressions' => $impressions,
			'clicks'      => $clicks,
			'ctr'         => $this->ctr( $clicks, $impressions ),
			'daily'       => $this->format_daily( $this->repo->get_daily_series( $ad_set_id, $days ) ),
		);
	}

	/**
	 * Analytics for every ad set and offer plus overall totals and a daily series.
	 *
	 * @param int $days Lookback window in days.
	 * @return array
	 */
	public function get_analytics( $days = 30 ) {
		$ad_sets = array();
		foreach ( $this->repo->get_stats_by_ad_set( $days ) as $row ) {
			$ad_sets[] = array(
				'ad_set_id'   => (int) $row->ad_set_id,
				'name'        => (string) $row->ad_set_name,
				'impressions' => (int) $row->impressions,
				'clicks'      => (int) $row->clicks,
				'ctr'         => $this->ctr( (int) $row->clicks, (int) $row->impressions ),
			);
		}

		$offers = array();
		foreach ( $this->repo->get_stats_by_offer( $days ) as $row ) {
			$clicks   = (int) $row->clicks;
			$revenue  = (float) $row->revenue;
			$offers[] = array(
				'offer_id'    => (int) $row->offer_id,
				'label'       => (string) $row->offer_label,
				'clicks'      => $clicks,
				'conversions' => (int) $row->conversions,
				'revenue'     => round( $revenue, 2 ),
				'epc'         => $clicks > 0 ? round( $revenue / $clicks, 4 ) : 0.0,
			);
		}

		return array(
			'totals'  => $this->get_dashboard_metrics( $days ),
			'ad_sets' => $ad_sets,
			'offers'  => $offers,
			'daily'   => $this->format_daily( $this->repo->get_daily_series( 0, $days ) ),
		);
	}

	/**
	 * @param int $clicks      Clicks.
	 * @param int $impressions Impressions.
	 * @return float Click-through rate as a percentage.
	 */
	private function ctr( $clicks, $impressions ) {
		return $impressions > 0 ? round( ( $clicks / $impressions ) * 100, 2 ) : 0.0;
	}

	/**
	 * @param array $rows Daily rows from the repository.
	 * @return array
	 */
	private function format_daily( array $rows ) {
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'date'        => gmdate( 'Y-m-d', (int) $row->day ),
				'impressions' => (int) $row->impressions,
				'clicks'      => (int) $row->clicks,
			);
		}
		return $out;
	}
}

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
}

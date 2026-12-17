<?php
/**
 * AJAX Controller for Revenue & Conversion Attribution Dashboard.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Attribution_Controller {

	/** @var AIPS_Attribution_Repository */
	private $repo;

	/** @var AIPS_Attribution_Service */
	private $service;

	public function __construct( $repo = null, $service = null ) {
		$this->repo    = $repo ? $repo : new AIPS_Attribution_Repository();
		$this->service = $service ? $service : new AIPS_Attribution_Service( $this->repo );

		add_action( 'wp_ajax_aips_attribution_metrics', array( $this, 'ajax_metrics' ) );
		add_action( 'wp_ajax_aips_attribution_record_event', array( $this, 'ajax_record_event' ) );
		add_action( 'wp_ajax_aips_attribution_ad_set_stats', array( $this, 'ajax_ad_set_stats' ) );
		add_action( 'wp_ajax_aips_attribution_analytics', array( $this, 'ajax_analytics' ) );
	}

	private function verify_request() {
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Security check failed.', 'ai-post-scheduler' ) ), 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
		}
	}

	public function ajax_metrics() {
		$this->verify_request();
		$days = isset( $_POST['days'] ) ? max( 1, absint( wp_unslash( $_POST['days'] ) ) ) : 30;
		AIPS_Ajax_Response::success( array( 'metrics' => $this->service->get_dashboard_metrics( $days ) ) );
	}

	/**
	 * Impressions, clicks, CTR and a daily series for one ad set (stats modal).
	 */
	public function ajax_ad_set_stats() {
		$this->verify_request();
		$ad_set_id = isset( $_POST['ad_set_id'] ) ? absint( wp_unslash( $_POST['ad_set_id'] ) ) : 0;
		if ( ! $ad_set_id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Invalid ad set ID.', 'ai-post-scheduler' ) ) );
		}
		$days = isset( $_POST['days'] ) ? max( 1, absint( wp_unslash( $_POST['days'] ) ) ) : 30;
		AIPS_Ajax_Response::success( array( 'stats' => $this->service->get_ad_set_stats( $ad_set_id, $days ) ) );
	}

	/**
	 * Analytics across every ad set and affiliate offer.
	 */
	public function ajax_analytics() {
		$this->verify_request();
		$days = isset( $_POST['days'] ) ? max( 1, absint( wp_unslash( $_POST['days'] ) ) ) : 30;
		AIPS_Ajax_Response::success( array( 'analytics' => $this->service->get_analytics( $days ) ) );
	}

	/**
	 * Admin-only manual event entry (e.g. conversions). Public clicks and
	 * impressions are recorded by AIPS_Monetization_Tracking_Service.
	 */
	public function ajax_record_event() {
		$this->verify_request();
		$event_type = isset( $_POST['event_type'] ) ? sanitize_key( wp_unslash( $_POST['event_type'] ) ) : 'click';
		if ( ! in_array( $event_type, array( 'click', 'impression', 'conversion' ), true ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Invalid attribution event type.', 'ai-post-scheduler' ) ) );
		}
		$data = array(
			'offer_id'         => isset( $_POST['offer_id'] ) ? absint( wp_unslash( $_POST['offer_id'] ) ) : 0,
			'post_id'          => isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0,
			'ad_set_id'        => isset( $_POST['ad_set_id'] ) ? absint( wp_unslash( $_POST['ad_set_id'] ) ) : 0,
			'event_type'       => $event_type,
			'revenue_estimate' => isset( $_POST['revenue_estimate'] ) ? (float) wp_unslash( $_POST['revenue_estimate'] ) : 0.0,
		);

		$id = $this->repo->record_event( $data );
		if ( ! $id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Failed to record attribution event.', 'ai-post-scheduler' ) ) );
		}

		AIPS_Ajax_Response::success( array( 'id' => $id, 'message' => __( 'Attribution event recorded.', 'ai-post-scheduler' ) ) );
	}
}

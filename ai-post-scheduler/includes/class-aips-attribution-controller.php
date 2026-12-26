<?php
/**
 * AJAX Controller for Revenue & Conversion Attribution Dashboard.
 *
 * Every read endpoint takes the same range parameters, so cards, tables,
 * modals and exports always agree: `days` (preset length, default 30) or a
 * custom `start_date` + `end_date` (Y-m-d). Ranges are in UTC; see
 * AIPS_Attribution_Service::resolve_range().
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Attribution_Controller {

	/** Characters that make a spreadsheet treat a cell as a formula. */
	const CSV_FORMULA_TRIGGERS = array( '=', '+', '-', '@', "\t", "\r" );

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
		add_action( 'wp_ajax_aips_attribution_offer_stats', array( $this, 'ajax_offer_stats' ) );
		add_action( 'wp_ajax_aips_attribution_analytics', array( $this, 'ajax_analytics' ) );
		add_action( 'wp_ajax_aips_attribution_export_csv', array( $this, 'ajax_export_csv' ) );
	}

	private function verify_request() {
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) ) {
			AIPS_Ajax_Response::error( __( 'Security check failed.', 'ai-post-scheduler' ), 'invalid_nonce', 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
		}
	}

	/**
	 * Read a request parameter from POST, then GET (the CSV export may be either).
	 *
	 * @param string $key Parameter name.
	 * @return string
	 */
	private function param( $key ) {
		// phpcs:disable WordPress.Security.NonceVerification -- verify_request() runs first in every handler.
		if ( isset( $_POST[ $key ] ) ) {
			return sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
		}
		if ( isset( $_GET[ $key ] ) ) {
			return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
		}
		// phpcs:enable
		return '';
	}

	/**
	 * Resolve the requested range, or end the request with an error.
	 *
	 * @return array
	 */
	private function request_range() {
		$days  = '' !== $this->param( 'days' ) ? absint( $this->param( 'days' ) ) : 30;
		$range = AIPS_Attribution_Service::resolve_range( $days, $this->param( 'start_date' ), $this->param( 'end_date' ) );
		if ( null === $range ) {
			AIPS_Ajax_Response::invalid_request(
				sprintf(
					/* translators: %d: maximum number of days in a custom range */
					__( 'Invalid date range. Use YYYY-MM-DD dates, a start on or before the end, and at most %d days.', 'ai-post-scheduler' ),
					AIPS_Attribution_Service::MAX_RANGE_DAYS
				)
			);
		}
		return $range;
	}

	public function ajax_metrics() {
		$this->verify_request();
		AIPS_Ajax_Response::success( array( 'metrics' => $this->service->get_dashboard_metrics( $this->request_range() ) ) );
	}

	/**
	 * Impressions, clicks, CTR and a daily series for one ad set (stats modal).
	 */
	public function ajax_ad_set_stats() {
		$this->verify_request();
		$ad_set_id = absint( $this->param( 'ad_set_id' ) );
		if ( ! $ad_set_id ) {
			AIPS_Ajax_Response::invalid_request( __( 'Invalid ad set ID.', 'ai-post-scheduler' ) );
		}
		AIPS_Ajax_Response::success( array( 'stats' => $this->service->get_ad_set_stats( $ad_set_id, $this->request_range() ) ) );
	}

	/**
	 * Clicks, conversions, revenue, EPC and a daily series for one offer (stats modal).
	 */
	public function ajax_offer_stats() {
		$this->verify_request();
		$offer_id = absint( $this->param( 'offer_id' ) );
		if ( ! $offer_id ) {
			AIPS_Ajax_Response::invalid_request( __( 'Invalid offer ID.', 'ai-post-scheduler' ) );
		}
		AIPS_Ajax_Response::success( array( 'stats' => $this->service->get_offer_stats( $offer_id, $this->request_range() ) ) );
	}

	/**
	 * Analytics across every ad set and affiliate offer.
	 */
	public function ajax_analytics() {
		$this->verify_request();
		AIPS_Ajax_Response::success( array( 'analytics' => $this->service->get_analytics( $this->request_range() ) ) );
	}

	/**
	 * Stream the active range as CSV (one row per ad set and per offer).
	 *
	 * Columns: see AIPS_Attribution_Service::get_export_columns(). Rows are
	 * written as they are read, page by page, so the dataset is never held
	 * in memory or in an output buffer.
	 */
	public function ajax_export_csv() {
		$this->verify_request();
		$range = $this->request_range();

		$filename = sprintf( 'aips-monetization-analytics-%s-to-%s.csv', $range['start_date'], $range['end_date'] );

		// Drop any buffers so rows go straight to the client.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		$out = fopen( 'php://output', 'w' );
		$this->write_csv( $out, $range );
		fclose( $out );

		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * Write the header and every row for $range to a stream.
	 *
	 * @param resource $handle Writable stream.
	 * @param array    $range  Range from AIPS_Attribution_Service::resolve_range().
	 * @return int Data rows written.
	 */
	public function write_csv( $handle, array $range ) {
		fputcsv( $handle, AIPS_Attribution_Service::get_export_columns(), ',', '"', '' );

		return $this->service->export_rows(
			$range,
			function ( array $row ) use ( $handle ) {
				fputcsv( $handle, array_map( array( __CLASS__, 'escape_csv_cell' ), $row ), ',', '"', '' );
				fflush( $handle );
			}
		);
	}

	/**
	 * Neutralise spreadsheet formula injection in one CSV cell.
	 *
	 * Text starting with = + - @ tab or carriage return gets a leading single
	 * quote. Numbers the plugin computed (int/float) are left alone, so a
	 * negative revenue stays numeric. Null becomes an empty cell.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	public static function escape_csv_cell( $value ) {
		if ( null === $value ) {
			return '';
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}

		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], self::CSV_FORMULA_TRIGGERS, true ) ) {
			return "'" . $value;
		}
		return $value;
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

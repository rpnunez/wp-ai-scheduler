<?php
/**
 * AJAX Controller for ads.txt management.
 *
 * Actions (all require the aips_ajax_nonce nonce and manage_options):
 * - aips_ads_txt_get:      body, switch, validation and serving status.
 * - aips_ads_txt_save:     validate and store body + switch. Refused when the
 *                          body has hard errors; saved with warnings.
 * - aips_ads_txt_validate: validate a body without storing it.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Ads_Txt_Controller {

	/** @var AIPS_Ads_Txt_Service */
	private $service;

	/**
	 * @param AIPS_Ads_Txt_Service|null $service Service.
	 */
	public function __construct( $service = null ) {
		$this->service = $service ? $service : new AIPS_Ads_Txt_Service();

		add_action( 'wp_ajax_aips_ads_txt_get', array( $this, 'ajax_get' ) );
		add_action( 'wp_ajax_aips_ads_txt_save', array( $this, 'ajax_save' ) );
		add_action( 'wp_ajax_aips_ads_txt_validate', array( $this, 'ajax_validate' ) );
	}

	/**
	 * Stop the request unless the nonce and capability check pass.
	 *
	 * @return void
	 */
	private function verify_request() {
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) ) {
			AIPS_Ajax_Response::error( __( 'Security check failed.', 'ai-post-scheduler' ), 'invalid_nonce', 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
		}
	}

	/**
	 * Raw body from the request (not run through text sanitizers, which would
	 * strip percent-encoded octets; the service normalizes and validates it).
	 *
	 * @return string|null Null when the field is missing or not a string.
	 */
	private function read_body() {
		if ( ! isset( $_POST['body'] ) || ! is_string( $_POST['body'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in verify_request().
			return null;
		}
		return (string) wp_unslash( $_POST['body'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- normalized and validated by AIPS_Ads_Txt_Service.
	}

	/**
	 * Return the current ads.txt state.
	 *
	 * @return void
	 */
	public function ajax_get() {
		$this->verify_request();
		AIPS_Ajax_Response::success( $this->service->get_state() );
	}

	/**
	 * Validate and store the body and the managed switch.
	 *
	 * @return void
	 */
	public function ajax_save() {
		$this->verify_request();

		$body = $this->read_body();
		if ( null === $body ) {
			AIPS_Ajax_Response::invalid_request( __( 'The ads.txt content is missing.', 'ai-post-scheduler' ) );
		}
		$enabled = isset( $_POST['enabled'] ) ? filter_var( wp_unslash( $_POST['enabled'] ), FILTER_VALIDATE_BOOLEAN ) : false; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified above; parsed as a boolean.

		$result = $this->service->save( $body, (bool) $enabled );

		if ( ! $result['saved'] ) {
			AIPS_Ajax_Response::error(
				__( 'ads.txt was not saved: fix the errors listed first.', 'ai-post-scheduler' ),
				'invalid_ads_txt',
				200,
				array( 'validation' => $result['validation'] )
			);
		}

		AIPS_Ajax_Response::success( $this->service->get_state(), __( 'ads.txt saved.', 'ai-post-scheduler' ) );
	}

	/**
	 * Validate a body without storing it.
	 *
	 * @return void
	 */
	public function ajax_validate() {
		$this->verify_request();

		$body = $this->read_body();
		if ( null === $body ) {
			AIPS_Ajax_Response::invalid_request( __( 'The ads.txt content is missing.', 'ai-post-scheduler' ) );
		}

		AIPS_Ajax_Response::success( array( 'validation' => $this->service->validate( $body ) ) );
	}
}

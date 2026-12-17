<?php
/**
 * Webhooks Controller
 *
 * Handles AJAX endpoints for saving webhook endpoints, sending test webhooks,
 * and fetching recent webhook deliveries.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AIPS_Webhooks_Controller
 */
class AIPS_Webhooks_Controller {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'wp_ajax_aips_save_webhooks', array( $this, 'save_webhooks' ) );
		add_action( 'wp_ajax_aips_test_webhook', array( $this, 'test_webhook' ) );
		add_action( 'wp_ajax_aips_get_webhook_deliveries', array( $this, 'get_webhook_deliveries' ) );
	}

	/**
	 * Save webhook endpoints via atomic group sync.
	 *
	 * @return void
	 */
	public function save_webhooks() {
		check_ajax_referer( 'aips_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::error( __( 'Unauthorized permission.', 'ai-post-scheduler' ) );
		}

		$raw_endpoints = isset( $_POST['endpoints'] ) ? wp_unslash( $_POST['endpoints'] ) : array();
		if ( is_string( $raw_endpoints ) ) {
			$decoded       = json_decode( $raw_endpoints, true );
			$raw_endpoints = is_array( $decoded ) ? $decoded : array();
		}

		if ( ! is_array( $raw_endpoints ) ) {
			$raw_endpoints = array();
		}

		$sanitized = array();
		foreach ( $raw_endpoints as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$sanitized[] = array(
				'id'           => isset( $item['id'] ) ? absint( $item['id'] ) : 0,
				'name'         => isset( $item['name'] ) ? sanitize_text_field( (string) $item['name'] ) : '',
				'type'         => isset( $item['type'] ) ? sanitize_key( (string) $item['type'] ) : 'generic',
				'url'          => isset( $item['url'] ) ? esc_url_raw( (string) $item['url'] ) : '',
				'secret'       => isset( $item['secret'] ) ? sanitize_text_field( (string) $item['secret'] ) : '',
				'access_token' => isset( $item['access_token'] ) ? sanitize_text_field( (string) $item['access_token'] ) : '',
				'events'       => isset( $item['events'] ) && is_array( $item['events'] ) ? array_map( 'sanitize_key', $item['events'] ) : array(),
				'is_active'    => filter_var( $item['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN ),
			);
		}

		$repo     = AIPS_Webhooks_Repository::instance();
		$kept_ids = $repo->sync_endpoints( $sanitized );

		AIPS_Ajax_Response::success(
			array(
				'kept_ids'  => $kept_ids,
				'endpoints' => $repo->get_all(),
			)
		);
	}

	/**
	 * Send a test webhook to a specific endpoint.
	 *
	 * @return void
	 */
	public function test_webhook() {
		check_ajax_referer( 'aips_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::error( __( 'Unauthorized permission.', 'ai-post-scheduler' ) );
		}

		$endpoint_id = isset( $_POST['endpoint_id'] ) ? absint( $_POST['endpoint_id'] ) : 0;
		if ( $endpoint_id <= 0 ) {
			AIPS_Ajax_Response::error( __( 'Invalid endpoint ID.', 'ai-post-scheduler' ) );
		}

		$sender = new AIPS_Webhook_Sender();
		$result = $sender->send_test( $endpoint_id );

		if ( ! empty( $result['success'] ) ) {
			AIPS_Ajax_Response::success( $result );
		} else {
			AIPS_Ajax_Response::error(
				! empty( $result['error'] ) ? $result['error'] : __( 'Webhook test failed.', 'ai-post-scheduler' ),
				$result
			);
		}
	}

	/**
	 * Fetch recent webhook deliveries.
	 *
	 * @return void
	 */
	public function get_webhook_deliveries() {
		check_ajax_referer( 'aips_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::error( __( 'Unauthorized permission.', 'ai-post-scheduler' ) );
		}

		$limit       = isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 50;
		$endpoint_id = isset( $_POST['endpoint_id'] ) ? absint( $_POST['endpoint_id'] ) : 0;

		$repo       = AIPS_Webhook_Deliveries_Repository::instance();
		$deliveries = $repo->get_recent( $limit, $endpoint_id );

		AIPS_Ajax_Response::success( array( 'deliveries' => $deliveries ) );
	}
}

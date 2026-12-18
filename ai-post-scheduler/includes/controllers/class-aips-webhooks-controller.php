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
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) ) {
			AIPS_Ajax_Response::error( __( 'Invalid nonce.', 'ai-post-scheduler' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
		}

		// Saving replaces the whole set, so anything unreadable must be rejected rather than treated as empty.
		$raw_endpoints = isset( $_POST['endpoints'] ) ? wp_unslash( $_POST['endpoints'] ) : null;
		if ( is_string( $raw_endpoints ) ) {
			$raw_endpoints = json_decode( $raw_endpoints, true );
		}

		if ( ! is_array( $raw_endpoints ) ) {
			AIPS_Ajax_Response::error( __( 'Invalid webhook endpoint data. Nothing was changed.', 'ai-post-scheduler' ) );
		}

		$sanitized = array();
		foreach ( $raw_endpoints as $item ) {
			if ( ! is_array( $item ) ) {
				AIPS_Ajax_Response::error( __( 'Invalid webhook endpoint data. Nothing was changed.', 'ai-post-scheduler' ) );
			}

			$endpoint = array( 'id' => isset( $item['id'] ) ? absint( $item['id'] ) : 0 );
			$is_new   = 0 === $endpoint['id'];

			foreach ( array( 'name', 'secret', 'access_token' ) as $field ) {
				if ( isset( $item[ $field ] ) ) {
					$endpoint[ $field ] = sanitize_text_field( (string) $item[ $field ] );
				}
			}
			if ( isset( $item['type'] ) ) {
				$endpoint['type'] = sanitize_key( (string) $item['type'] );
			}
			if ( isset( $item['events'] ) ) {
				$endpoint['events'] = is_array( $item['events'] )
					? array_map(
						static function ( $event ) {
							return '*' === trim( (string) $event ) ? '*' : sanitize_key( (string) $event );
						},
						$item['events']
					)
					: array();
			}
			if ( isset( $item['is_active'] ) || $is_new ) {
				$endpoint['is_active'] = filter_var( $item['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN );
			}
			if ( isset( $item['url'] ) || $is_new ) {
				$raw_url         = trim( (string) ( $item['url'] ?? '' ) );
				$endpoint['url'] = esc_url_raw( $raw_url, array( 'http', 'https' ) );
				$may_be_blank    = '' === $raw_url && 'ntfy' === ( $endpoint['type'] ?? '' );

				if ( ! $may_be_blank && ! preg_match( '#^https?://#i', $endpoint['url'] ) ) {
					AIPS_Ajax_Response::error( __( 'Each webhook endpoint needs a valid http(s) URL. Nothing was changed.', 'ai-post-scheduler' ) );
				}

				// Delivery uses wp_safe_remote_post(), so refuse now what it would refuse on every attempt.
				if ( ! $may_be_blank && ! wp_http_validate_url( $endpoint['url'] ) ) {
					AIPS_Ajax_Response::error(
						sprintf(
							/* translators: %s: webhook URL */
							__( 'WordPress will not send requests to %s. The host must resolve, private network addresses are blocked, and the port must be 80, 443 or 8080. Nothing was changed.', 'ai-post-scheduler' ),
							$endpoint['url']
						)
					);
				}
			}

			$sanitized[] = $endpoint;
		}

		$repo     = AIPS_Webhooks_Repository::instance();
		$kept_ids = $repo->sync_endpoints( $sanitized );
		if ( is_wp_error( $kept_ids ) ) {
			AIPS_Ajax_Response::error( $kept_ids->get_error_message(), 'webhook_save_failed', 500 );
		}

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
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) ) {
			AIPS_Ajax_Response::error( __( 'Invalid nonce.', 'ai-post-scheduler' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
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
				'webhook_test_failed',
				200,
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
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) ) {
			AIPS_Ajax_Response::error( __( 'Invalid nonce.', 'ai-post-scheduler' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
		}

		$limit       = isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 50;
		$endpoint_id = isset( $_POST['endpoint_id'] ) ? absint( $_POST['endpoint_id'] ) : 0;

		$repo       = AIPS_Webhook_Deliveries_Repository::instance();
		$deliveries = $repo->get_recent( $limit, $endpoint_id );

		AIPS_Ajax_Response::success( array( 'deliveries' => $deliveries ) );
	}
}

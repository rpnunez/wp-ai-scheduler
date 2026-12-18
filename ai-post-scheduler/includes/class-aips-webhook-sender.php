<?php
/**
 * Webhook Sender
 *
 * Enqueues and delivers signed generic webhooks and ntfy.sh notifications
 * with WP-Cron retry backoff (1m, 5m, 30m).
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AIPS_Webhook_Sender
 */
class AIPS_Webhook_Sender {

	/**
	 * Cron hook for processing the webhook delivery queue.
	 */
	const CRON_HOOK = 'aips_process_webhook_queue';

	/**
	 * Maximum delivery attempts (initial + 3 retries = 4 total, or 3 retries).
	 * Backoff intervals in seconds: 1m, 5m, 30m.
	 *
	 * @var array<int, int>
	 */
	private static $retry_delays = array( 60, 300, 1800 );

	/**
	 * @var AIPS_Webhooks_Repository
	 */
	private $endpoints_repo;

	/**
	 * @var AIPS_Webhook_Deliveries_Repository
	 */
	private $deliveries_repo;

	/**
	 * Constructor.
	 *
	 * @param AIPS_Webhooks_Repository|null           $endpoints_repo  Endpoints repository.
	 * @param AIPS_Webhook_Deliveries_Repository|null $deliveries_repo Deliveries repository.
	 */
	public function __construct(
		?AIPS_Webhooks_Repository $endpoints_repo = null,
		?AIPS_Webhook_Deliveries_Repository $deliveries_repo = null
	) {
		$this->endpoints_repo  = $endpoints_repo ?: AIPS_Webhooks_Repository::instance();
		$this->deliveries_repo = $deliveries_repo ?: AIPS_Webhook_Deliveries_Repository::instance();
	}

	/**
	 * Build the standard webhook payload envelope.
	 *
	 * @param string $event Event slug.
	 * @param array  $data  Event data.
	 * @return array<string, mixed>
	 */
	public function build_payload( $event, array $data = array() ) {
		$correlation_id = class_exists( 'AIPS_Correlation_Id' ) ? AIPS_Correlation_Id::get() : '';

		return array(
			'event'          => sanitize_key( $event ),
			'occurred_at'    => AIPS_DateTime::now()->toIso8601(),
			'site'           => array(
				'name' => get_bloginfo( 'name' ),
				'url'  => home_url( '/' ),
			),
			'correlation_id' => $correlation_id,
			'data'           => $data,
			'links'          => array(
				'admin'   => admin_url( 'admin.php?page=ai-post-scheduler' ),
				'history' => admin_url( 'admin.php?page=aips-history' ),
			),
		);
	}

	/**
	 * Enqueue an event for all matching active webhook endpoints.
	 *
	 * @param string $event Event slug.
	 * @param array  $data  Event data.
	 * @return int Number of deliveries enqueued.
	 */
	public function enqueue_event( $event, array $data = array() ) {
		$endpoints = $this->endpoints_repo->get_active_for_event( $event );
		if ( empty( $endpoints ) ) {
			return 0;
		}

		$payload_json = wp_json_encode( $this->build_payload( $event, $data ) );
		if ( false === $payload_json ) {
			return 0;
		}
		$enqueued     = 0;

		foreach ( $endpoints as $endpoint ) {
			if ( $this->deliveries_repo->enqueue( $endpoint->id, $event, $payload_json ) ) {
				$enqueued++;
			}
		}

		if ( $enqueued > 0 ) {
			$this->schedule_queue_run( AIPS_DateTime::now()->timestamp() );
		}

		return $enqueued;
	}

	/**
	 * Process due deliveries in the queue, then schedule the next run.
	 *
	 * @param int $limit Max deliveries to process per run.
	 * @return int Number of deliveries processed.
	 */
	public function process_queue( $limit = 20 ) {
		$this->deliveries_repo->release_stale_claims();

		$due       = $this->deliveries_repo->get_due_deliveries( $limit );
		$processed = 0;

		foreach ( $due as $delivery ) {
			if ( ! $this->deliveries_repo->claim( $delivery->id ) ) {
				continue;
			}

			$attempts = (int) $delivery->attempts + 1;
			$endpoint = $this->endpoints_repo->get_by_id( $delivery->endpoint_id );
			$processed++;

			if ( ! $endpoint || ! $endpoint->is_active ) {
				$this->deliveries_repo->mark_failed(
					$delivery->id,
					$attempts,
					0,
					$endpoint ? __( 'Endpoint is inactive.', 'ai-post-scheduler' ) : __( 'Endpoint not found.', 'ai-post-scheduler' )
				);
				continue;
			}

			$result = $this->dispatch_http( $endpoint, $delivery->event, $delivery->payload );

			if ( $result['success'] ) {
				$this->deliveries_repo->mark_delivered( $delivery->id, $result['response_code'], $attempts );
			} elseif ( isset( self::$retry_delays[ $attempts - 1 ] ) ) {
				$this->deliveries_repo->mark_retry(
					$delivery->id,
					$attempts,
					$result['response_code'],
					$result['error'],
					AIPS_DateTime::now()->timestamp() + self::$retry_delays[ $attempts - 1 ]
				);
			} else {
				$this->deliveries_repo->mark_failed( $delivery->id, $attempts, $result['response_code'], $result['error'] );
			}
		}

		$next_due = $this->deliveries_repo->get_next_due_at();
		if ( $next_due > 0 ) {
			$this->schedule_queue_run( max( $next_due, AIPS_DateTime::now()->timestamp() ) );
		}

		return $processed;
	}

	/**
	 * Ensure a queue run is scheduled no later than the given time.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return void
	 */
	private function schedule_queue_run( $timestamp ) {
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( $next && $next <= $timestamp ) {
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, self::CRON_HOOK );
		}
		wp_schedule_single_event( $timestamp, self::CRON_HOOK );
	}

	/**
	 * Send a synchronous test webhook to a specific endpoint.
	 *
	 * @param int $endpoint_id Endpoint ID.
	 * @return array<string, mixed> Result with success, response_code, error.
	 */
	public function send_test( $endpoint_id ) {
		$endpoint = $this->endpoints_repo->get_by_id( $endpoint_id );
		if ( ! $endpoint ) {
			return array(
				'success'       => false,
				'response_code' => 0,
				'error'         => __( 'Webhook endpoint not found.', 'ai-post-scheduler' ),
			);
		}

		$payload_json = wp_json_encode(
			$this->build_payload(
				'webhook_test',
				array(
					'title'   => __( 'AIPS Webhook Test', 'ai-post-scheduler' ),
					'message' => sprintf(
						/* translators: %s: site name */
						__( 'Test notification from %s.', 'ai-post-scheduler' ),
						get_bloginfo( 'name' )
					),
					'level'   => 'info',
				)
			)
		);
		if ( false === $payload_json ) {
			return array(
				'success'       => false,
				'response_code' => 0,
				'error'         => __( 'The webhook test payload could not be encoded.', 'ai-post-scheduler' ),
			);
		}

		// Inserted already claimed so a concurrent cron run cannot send it too.
		$delivery_id = $this->deliveries_repo->enqueue( $endpoint->id, 'webhook_test', $payload_json, true );
		$result      = $this->dispatch_http( $endpoint, 'webhook_test', $payload_json );

		if ( $delivery_id > 0 ) {
			if ( $result['success'] ) {
				$this->deliveries_repo->mark_delivered( $delivery_id, $result['response_code'], 1 );
			} else {
				$this->deliveries_repo->mark_failed( $delivery_id, 1, $result['response_code'], $result['error'] );
			}
		}

		return $result;
	}

	/**
	 * Perform the HTTP POST for either generic or ntfy endpoints.
	 *
	 * @param object $endpoint     Endpoint record.
	 * @param string $event        Event slug.
	 * @param string $payload_json JSON payload string.
	 * @return array<string, mixed>
	 */
	private function dispatch_http( $endpoint, $event, $payload_json ) {
		if ( 'ntfy' === $endpoint->type ) {
			$decoded = json_decode( $payload_json, true );
			$data    = is_array( $decoded ) && isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : array();
			$title   = ! empty( $data['title'] ) ? (string) $data['title'] : sprintf( 'AIPS: %s', $event );
			$title   = trim( preg_replace( '/[\r\n]+/', ' ', $title ) );
			$message = ! empty( $data['message'] ) ? (string) $data['message'] : wp_json_encode( $data );

			$is_high_priority = in_array(
				$event,
				array(
					'generation_failed',
					'quota_alert',
					'integration_error',
					'scheduler_error',
					'system_error',
					'circuit_breaker_opened',
					'partial_generation_exhausted',
				),
				true
			) || ( isset( $data['level'] ) && 'error' === $data['level'] );

			$headers = array(
				'Title'    => $title,
				'Priority' => $is_high_priority ? 'high' : 'default',
				'Tags'     => $is_high_priority ? 'rotating_light,warning' : 'robot',
			);

			if ( ! empty( $endpoint->access_token ) ) {
				$headers['Authorization'] = 'Bearer ' . $endpoint->access_token;
			}

			$body = $message;
		} else {
			$headers = array(
				'Content-Type' => 'application/json; charset=utf-8',
				'X-AIPS-Event' => $event,
			);

			if ( ! empty( $endpoint->secret ) ) {
				$headers['X-AIPS-Signature'] = 'sha256=' . hash_hmac( 'sha256', $payload_json, $endpoint->secret );
			}

			$body = $payload_json;
		}

		$response = wp_safe_remote_post(
			$endpoint->url,
			array(
				'timeout' => 15,
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success'       => false,
				'response_code' => 0,
				'error'         => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return array(
				'success'       => true,
				'response_code' => $code,
				'error'         => '',
			);
		}

		return array(
			'success'       => false,
			'response_code' => $code,
			'error'         => sprintf( 'HTTP %d: %s', $code, wp_remote_retrieve_response_message( $response ) ),
		);
	}
}

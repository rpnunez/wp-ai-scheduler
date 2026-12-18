<?php
/**
 * Webhook Deliveries Repository
 *
 * Manages persistence and retry state for queued webhook deliveries.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AIPS_Webhook_Deliveries_Repository
 */
class AIPS_Webhook_Deliveries_Repository {

	/**
	 * Seconds after which a claimed delivery is presumed abandoned (the worker died).
	 */
	const STALE_CLAIM_SECONDS = 900;

	/**
	 * Singleton instance.
	 *
	 * @var AIPS_Webhook_Deliveries_Repository|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return AIPS_Webhook_Deliveries_Repository
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Get the table name.
	 *
	 * @return string
	 */
	private function get_table() {
		global $wpdb;
		return $wpdb->prefix . 'aips_webhook_deliveries';
	}

	/**
	 * Enqueue a new webhook delivery.
	 *
	 * @param int    $endpoint_id Endpoint ID.
	 * @param string $event       Event slug.
	 * @param string $payload     JSON-encoded payload.
	 * @param bool   $claimed     Insert already claimed, for a caller that sends it itself.
	 * @return int Inserted delivery ID, or 0 on failure.
	 */
	public function enqueue( $endpoint_id, $event, $payload, $claimed = false ) {
		global $wpdb;
		$now = AIPS_DateTime::now()->timestamp();

		$inserted = $wpdb->insert(
			$this->get_table(),
			array(
				'endpoint_id'     => absint( $endpoint_id ),
				'event'           => sanitize_key( $event ),
				'payload'         => (string) $payload,
				'status'          => $claimed ? 'processing' : 'pending',
				'attempts'        => 0,
				'response_code'   => 0,
				'last_error'      => null,
				'next_attempt_at' => $now,
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		);

		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Fetch deliveries due for processing.
	 *
	 * @param int $limit Maximum rows to fetch.
	 * @return array<int, object>
	 */
	public function get_due_deliveries( $limit = 20 ) {
		global $wpdb;
		$table = $this->get_table();
		$now   = AIPS_DateTime::now()->timestamp();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status IN ('pending', 'retrying') AND next_attempt_at <= %d ORDER BY next_attempt_at ASC, id ASC LIMIT %d",
				$now,
				absint( $limit )
			)
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Atomically claim a due delivery and count the attempt, so that overlapping
	 * queue runs never send the same row twice.
	 *
	 * @param int $id Delivery ID.
	 * @return bool True when this caller now owns the delivery.
	 */
	public function claim( $id ) {
		global $wpdb;
		$table = $this->get_table();
		$now   = AIPS_DateTime::now()->timestamp();

		return 1 === (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'processing', attempts = attempts + 1, updated_at = %d WHERE id = %d AND status IN ('pending', 'retrying') AND next_attempt_at <= %d",
				$now,
				absint( $id ),
				$now
			)
		);
	}

	/**
	 * Return deliveries whose claim was abandoned to the retry queue.
	 *
	 * @return void
	 */
	public function release_stale_claims() {
		global $wpdb;
		$table = $this->get_table();
		$now   = AIPS_DateTime::now()->timestamp();

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'retrying', next_attempt_at = %d, updated_at = %d WHERE status = 'processing' AND updated_at <= %d",
				$now,
				$now,
				$now - self::STALE_CLAIM_SECONDS
			)
		);
	}

	/**
	 * Earliest time the queue has work again, including stale-claim recovery.
	 *
	 * @return int Unix timestamp, or 0 when the queue is idle.
	 */
	public function get_next_due_at() {
		global $wpdb;
		$table = $this->get_table();

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN(CASE WHEN status = 'processing' THEN updated_at + %d ELSE next_attempt_at END) FROM {$table} WHERE status IN ('pending', 'retrying', 'processing')",
				self::STALE_CLAIM_SECONDS
			)
		);
	}

	/**
	 * Mark a delivery as successfully delivered.
	 *
	 * @param int $id            Delivery ID.
	 * @param int $response_code HTTP status code.
	 * @param int $attempts      Total attempts made.
	 * @return void
	 */
	public function mark_delivered( $id, $response_code, $attempts ) {
		global $wpdb;
		$wpdb->update(
			$this->get_table(),
			array(
				'status'        => 'delivered',
				'response_code' => absint( $response_code ),
				'attempts'      => absint( $attempts ),
				'last_error'    => null,
				'updated_at'    => AIPS_DateTime::now()->timestamp(),
			),
			array( 'id' => absint( $id ) )
		);
	}

	/**
	 * Mark a delivery for retry.
	 *
	 * @param int    $id              Delivery ID.
	 * @param int    $attempts        Total attempts made.
	 * @param int    $response_code   HTTP status code (0 if transport error).
	 * @param string $last_error      Error message.
	 * @param int    $next_attempt_at Unix timestamp for next attempt.
	 * @return void
	 */
	public function mark_retry( $id, $attempts, $response_code, $last_error, $next_attempt_at ) {
		global $wpdb;
		$wpdb->update(
			$this->get_table(),
			array(
				'status'          => 'retrying',
				'attempts'        => absint( $attempts ),
				'response_code'   => absint( $response_code ),
				'last_error'      => sanitize_text_field( (string) $last_error ),
				'next_attempt_at' => absint( $next_attempt_at ),
				'updated_at'      => AIPS_DateTime::now()->timestamp(),
			),
			array( 'id' => absint( $id ) )
		);
	}

	/**
	 * Mark a delivery as permanently failed.
	 *
	 * @param int    $id            Delivery ID.
	 * @param int    $attempts      Total attempts made.
	 * @param int    $response_code HTTP status code.
	 * @param string $last_error    Error message.
	 * @return void
	 */
	public function mark_failed( $id, $attempts, $response_code, $last_error ) {
		global $wpdb;
		$wpdb->update(
			$this->get_table(),
			array(
				'status'        => 'failed',
				'attempts'      => absint( $attempts ),
				'response_code' => absint( $response_code ),
				'last_error'    => sanitize_text_field( (string) $last_error ),
				'updated_at'    => AIPS_DateTime::now()->timestamp(),
			),
			array( 'id' => absint( $id ) )
		);
	}

	/**
	 * Get recent deliveries joined with endpoint metadata.
	 *
	 * @param int $limit       Max rows.
	 * @param int $endpoint_id Optional endpoint filter.
	 * @return array<int, object>
	 */
	public function get_recent( $limit = 50, $endpoint_id = 0 ) {
		global $wpdb;
		$deliveries_table = $this->get_table();
		$endpoints_table  = $wpdb->prefix . 'aips_webhook_endpoints';
		$limit            = max( 1, min( 200, absint( $limit ) ) );

		if ( $endpoint_id > 0 ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT d.*, e.name AS endpoint_name, e.type AS endpoint_type, e.url AS endpoint_url
					 FROM {$deliveries_table} d
					 LEFT JOIN {$endpoints_table} e ON d.endpoint_id = e.id
					 WHERE d.endpoint_id = %d
					 ORDER BY d.id DESC
					 LIMIT %d",
					absint( $endpoint_id ),
					$limit
				)
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT d.*, e.name AS endpoint_name, e.type AS endpoint_type, e.url AS endpoint_url
					 FROM {$deliveries_table} d
					 LEFT JOIN {$endpoints_table} e ON d.endpoint_id = e.id
					 ORDER BY d.id DESC
					 LIMIT %d",
					$limit
				)
			);
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count pending/retrying deliveries in the queue.
	 *
	 * @return int
	 */
	public function count_pending() {
		global $wpdb;
		$table = $this->get_table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status IN ('pending', 'retrying')" );
	}
}

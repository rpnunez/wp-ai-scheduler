<?php
/**
 * Webhooks Repository
 *
 * Manages persistence for webhook endpoints (generic signed webhooks and ntfy presets).
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AIPS_Webhooks_Repository
 */
class AIPS_Webhooks_Repository {

	/**
	 * Singleton instance.
	 *
	 * @var AIPS_Webhooks_Repository|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return AIPS_Webhooks_Repository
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
		return $wpdb->prefix . 'aips_webhook_endpoints';
	}

	/**
	 * Get all webhook endpoints.
	 *
	 * @return array<int, object>
	 */
	public function get_all() {
		global $wpdb;
		$table = $this->get_table();
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id ASC" );

		return is_array( $rows ) ? array_map( array( $this, 'hydrate_row' ), $rows ) : array();
	}

	/**
	 * Get all active webhook endpoints.
	 *
	 * @return array<int, object>
	 */
	public function get_active() {
		global $wpdb;
		$table = $this->get_table();
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} WHERE is_active = 1 ORDER BY id ASC" );

		return is_array( $rows ) ? array_map( array( $this, 'hydrate_row' ), $rows ) : array();
	}

	/**
	 * Get a single endpoint by ID.
	 *
	 * @param int $id Endpoint ID.
	 * @return object|null
	 */
	public function get_by_id( $id ) {
		global $wpdb;
		$table = $this->get_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $id ) ) );

		return $row ? $this->hydrate_row( $row ) : null;
	}

	/**
	 * Get active endpoints subscribed to a specific event.
	 *
	 * @param string $event Event slug.
	 * @return array<int, object>
	 */
	public function get_active_for_event( $event ) {
		$active    = $this->get_active();
		$matching  = array();

		foreach ( $active as $endpoint ) {
			if ( empty( $endpoint->events ) || in_array( '*', $endpoint->events, true ) || in_array( $event, $endpoint->events, true ) ) {
				$matching[] = $endpoint;
			}
		}

		return $matching;
	}

	/**
	 * Atomic group sync for webhook endpoints.
	 *
	 * @param array<int, array<string, mixed>> $endpoints List of endpoint payloads.
	 * @return array<int, int>|WP_Error Kept/created endpoint IDs or a save error.
	 */
	public function sync_endpoints( array $endpoints ) {
		global $wpdb;
		$table        = $this->get_table();
		$lock_name    = 'aips_webhook_sync_' . md5( $table );
		$lock_acquired = 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( ! $lock_acquired ) {
			return new WP_Error( 'aips_webhook_save_failed', __( 'Webhook endpoints could not be saved. Please try again.', 'ai-post-scheduler' ) );
		}

		$transaction_started = false;
		try {
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return new WP_Error( 'aips_webhook_save_failed', __( 'Webhook endpoints could not be saved.', 'ai-post-scheduler' ) );
			}
			$transaction_started = true;

			$existing_ids = $wpdb->get_col( "SELECT id FROM {$table} FOR UPDATE" );
			if ( ! is_array( $existing_ids ) || '' !== $wpdb->last_error ) {
				return new WP_Error( 'aips_webhook_save_failed', __( 'Webhook endpoints could not be saved.', 'ai-post-scheduler' ) );
			}
			$existing_ids = array_map( 'intval', $existing_ids );
			$kept_ids     = array();
			$now          = AIPS_DateTime::now()->timestamp();

			foreach ( $endpoints as $item ) {
				$id      = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
				$current = ( $id > 0 && in_array( $id, $existing_ids, true ) ) ? $this->get_by_id( $id ) : null;

				// Fields omitted for an existing endpoint keep their stored value.
				if ( $current ) {
					$item = array_merge( (array) $current, $item );
				}

				$type = isset( $item['type'] ) && 'ntfy' === $item['type'] ? 'ntfy' : 'generic';
				$url  = isset( $item['url'] ) ? esc_url_raw( trim( (string) $item['url'] ) ) : '';

				// An unusable URL must never delete an existing endpoint.
				if ( '' === $url && $current ) {
					$url = $current->url;
				}

				if ( 'ntfy' === $type && '' === $url ) {
					$url = 'https://ntfy.sh/aips-' . wp_generate_password( 20, false, false );
				}

				if ( '' === $url ) {
					continue;
				}

				$events = array();
				if ( isset( $item['events'] ) && is_array( $item['events'] ) ) {
					$events = array_values( array_filter( array_map(
						static function ( $ev ) {
							return '*' === trim( (string) $ev ) ? '*' : sanitize_key( (string) $ev );
						},
						$item['events']
					) ) );
				}

				$secret = isset( $item['secret'] ) ? sanitize_text_field( (string) $item['secret'] ) : '';
				if ( '' === $secret && $current ) {
					$secret = $current->secret;
				}
				if ( 'generic' === $type && '' === $secret ) {
					$secret = wp_generate_password( 32, false, false );
				}

				$data = array(
					'name'         => isset( $item['name'] ) ? sanitize_text_field( (string) $item['name'] ) : '',
					'type'         => $type,
					'url'          => $url,
					'secret'       => $secret,
					'access_token' => isset( $item['access_token'] ) ? sanitize_text_field( (string) $item['access_token'] ) : '',
					'events'       => wp_json_encode( $events ),
					'is_active'    => ! empty( $item['is_active'] ) ? 1 : 0,
					'updated_at'   => $now,
				);

				if ( $current ) {
					if ( false === $wpdb->update( $table, $data, array( 'id' => $id ) ) ) {
						return new WP_Error( 'aips_webhook_save_failed', __( 'Webhook endpoints could not be saved.', 'ai-post-scheduler' ) );
					}
					$kept_ids[] = $id;
				} else {
					$data['created_at'] = $now;
					if ( false === $wpdb->insert( $table, $data ) ) {
						return new WP_Error( 'aips_webhook_save_failed', __( 'Webhook endpoints could not be saved.', 'ai-post-scheduler' ) );
					}
					$kept_ids[] = (int) $wpdb->insert_id;
				}
			}

			$to_delete = array_diff( $existing_ids, $kept_ids );
			if ( ! empty( $to_delete ) ) {
				$to_delete    = array_values( array_map( 'intval', $to_delete ) );
				$placeholders = implode( ',', array_fill( 0, count( $to_delete ), '%d' ) );
				if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $to_delete ) ) ) {
					return new WP_Error( 'aips_webhook_save_failed', __( 'Webhook endpoints could not be saved.', 'ai-post-scheduler' ) );
				}
			}

			if ( false === $wpdb->query( 'COMMIT' ) ) {
				return new WP_Error( 'aips_webhook_save_failed', __( 'Webhook endpoints could not be saved.', 'ai-post-scheduler' ) );
			}
			$transaction_started = false;

			return $kept_ids;
		} finally {
			if ( $transaction_started ) {
				$wpdb->query( 'ROLLBACK' );
			}
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Hydrate a database row.
	 *
	 * @param object $row Raw DB row.
	 * @return object
	 */
	private function hydrate_row( $row ) {
		$events = array();
		if ( ! empty( $row->events ) ) {
			$decoded = json_decode( $row->events, true );
			if ( is_array( $decoded ) ) {
				$events = $decoded;
			}
		}
		$row->id        = (int) $row->id;
		$row->is_active = (bool) $row->is_active;
		$row->events    = $events;

		return $row;
	}
}

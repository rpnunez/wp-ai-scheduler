<?php
/**
 * Atomic option storage for execution leases.
 *
 * @package AI_Post_Scheduler
 */
// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Lock_Repository {
	/**
	 * Read the authoritative row, bypassing possibly stale option caches.
	 *
	 * @param string $key Option name.
	 * @return array|null Stored lease, or null when absent.
	 */
	public function get( string $key ): ?array {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
		$value = null === $value ? null : maybe_unserialize( $value );
		return is_array( $value ) ? $value : null;
	}

	/**
	 * Insert only: the unique option_name index arbitrates competing workers.
	 *
	 * @param string $key Option name.
	 * @param array  $lease Ownership token and expiry.
	 * @return bool Whether this worker inserted the row.
	 */
	public function insert( string $key, array $lease ): bool {
		global $wpdb;
		// Never upsert: an existing lease must not be overwritten, even with stale caches.
		$inserted = 1 === $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			$key,
			maybe_serialize( $lease )
		) );
		if ( $inserted ) {
			$this->invalidate_cache( $key );
		}
		return $inserted;
	}

	/**
	 * Compare and delete atomically, protecting replacement leases.
	 *
	 * @param string $key Option name.
	 * @param array  $lease Exact lease observed or owned by the caller.
	 * @return bool Whether that exact row was removed.
	 */
	public function delete_if_matches( string $key, array $lease ): bool {
		global $wpdb;
		$deleted = 1 === $wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = %s",
			$key,
			maybe_serialize( $lease )
		) );
		if ( $deleted ) {
			$this->invalidate_cache( $key );
		}
		return $deleted;
	}

	/**
	 * Compare and replace atomically, protecting leases written by other workers.
	 *
	 * @param string $key         Option name.
	 * @param array  $lease       Exact lease observed or owned by the caller.
	 * @param array  $replacement Lease to store instead; must differ from $lease.
	 * @return bool Whether that exact row was replaced.
	 */
	public function replace_if_matches( string $key, array $lease, array $replacement ): bool {
		global $wpdb;
		$replaced = 1 === $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s",
			maybe_serialize( $replacement ),
			$key,
			maybe_serialize( $lease )
		) );
		if ( $replaced ) {
			$this->invalidate_cache( $key );
		}
		return $replaced;
	}

	/**
	 * Take a database connection lock.
	 *
	 * @param string $key     Lock name, at most 64 characters.
	 * @param int    $timeout Seconds to wait.
	 * @return bool|null True when taken, false when another connection holds it,
	 *                   null when the database server cannot provide the lock.
	 */
	public function take_connection_lock( string $key, int $timeout ): ?bool {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$result     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $key, $timeout ) );
		$wpdb->suppress_errors( $suppressed );
		return null === $result ? null : 1 === (int) $result;
	}

	/**
	 * Release a database connection lock.
	 *
	 * @param string $key Lock name.
	 * @return bool
	 */
	public function release_connection_lock( string $key ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
	}

	/** @param string $key Changed option name. */
	private function invalidate_cache( string $key ): void {
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}

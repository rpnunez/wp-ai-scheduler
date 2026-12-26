<?php
/**
 * AIPS Concurrency & In-Flight Lock Helper
 *
 * Provides atomic, ownership-safe option-based lock acquisition and release to prevent
 * simultaneous or duplicate executions of sensitive operations (such as
 * manual generation runs, schedule triggers, or batch tasks).
 *
 * @package AI_Post_Scheduler
 * @since   3.7.1
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Lock {

	/**
	 * Lock prefix.
	 */
	private const PREFIX = 'aips_lock_';

	/**
	 * Default lock TTL in seconds.
	 */
	private const DEFAULT_TTL = 30;

	/** @var array<string,array> Leases owned by this request, scoped by blog. */
	private static $owned = array();

	/**
	 * Attempt to acquire an execution lock for a given key.
	 *
	 * Uses insert-only option storage with bounded, ownership-safe stale recovery.
	 *
	 * @param string $key Name of the lock (e.g., 'run_now_template_12').
	 * @param int    $ttl Lock expiration in seconds (default 30).
	 * @return bool True if lock acquired, false if already locked.
	 */
	public static function acquire(string $key, int $ttl = self::DEFAULT_TTL): bool {
		$option_key = self::PREFIX . sanitize_key( $key );
		$scope = get_current_blog_id() . ':' . $option_key;
		// Never replace a locally owned lease: a nested caller must not steal it.
		if ( isset( self::$owned[ $scope ] ) || false !== get_transient( $option_key ) ) {
			return false;
		}

		$repository = new AIPS_Lock_Repository();
		$lease = array(
			'token' => wp_generate_uuid4(),
			'expires_at' => AIPS_DateTime::now()->timestamp() + max( 5, $ttl ),
		);
		$acquired = $repository->insert( $option_key, $lease );
		if ( ! $acquired ) {
			$existing = $repository->get( $option_key );
			if ( is_array( $existing ) && isset( $existing['expires_at'] ) && (int) $existing['expires_at'] <= AIPS_DateTime::now()->timestamp() ) {
				// Delete only the observed lease, never a concurrent replacement.
				if ( $repository->delete_if_matches( $option_key, $existing ) ) {
					$acquired = $repository->insert( $option_key, $lease );
				}
			}
		}
		if ( $acquired ) {
			self::$owned[ $scope ] = $lease;
		}
		return $acquired;
	}

	/**
	 * Release an execution lock for a given key.
	 *
	 * @param string $key Name of the lock.
	 * @return bool True if lock was released.
	 */
	public static function release(string $key): bool {
		$option_key = self::PREFIX . sanitize_key( $key );
		$scope = get_current_blog_id() . ':' . $option_key;
		if ( ! isset( self::$owned[ $scope ] ) ) {
			return false;
		}
		$lease = self::$owned[ $scope ];
		unset( self::$owned[ $scope ] );
		return ( new AIPS_Lock_Repository() )->delete_if_matches( $option_key, $lease );
	}

	/**
	 * Acquire a lock that the database drops when this connection ends.
	 *
	 * Some managed or clustered databases do not support GET_LOCK. An option
	 * lease with an expiry replaces it there.
	 *
	 * @param string                    $key        Lock name, at most 64 characters.
	 * @param int                       $wait       Seconds to wait for another holder.
	 * @param int                       $ttl        Expiry of the option lease, in seconds.
	 * @param AIPS_Lock_Repository|null $repository Lock storage.
	 * @return bool
	 */
	public static function acquire_connection(string $key, int $wait = 5, int $ttl = 60, ?AIPS_Lock_Repository $repository = null): bool {
		$taken = ( $repository ?? new AIPS_Lock_Repository() )->take_connection_lock( $key, $wait );
		if ( null !== $taken ) {
			return $taken;
		}

		$deadline = microtime( true ) + $wait;
		while ( ! self::acquire( $key, $ttl ) ) {
			if ( microtime( true ) >= $deadline ) {
				return false;
			}
			usleep( 200000 );
		}
		return true;
	}

	/**
	 * Release a lock taken with acquire_connection().
	 *
	 * @param string $key Lock name.
	 * @return bool
	 */
	public static function release_connection(string $key): bool {
		if ( isset( self::$owned[ get_current_blog_id() . ':' . self::PREFIX . sanitize_key( $key ) ] ) ) {
			return self::release( $key );
		}
		return ( new AIPS_Lock_Repository() )->release_connection_lock( $key );
	}

	/**
	 * Check whether a lock is currently active.
	 *
	 * @param string $key Name of the lock.
	 * @return bool True if locked, false otherwise.
	 */
	public static function is_locked(string $key): bool {
		$option_key = self::PREFIX . sanitize_key( $key );
		if ( false !== get_transient( $option_key ) ) {
			return true;
		}
		$lease = ( new AIPS_Lock_Repository() )->get( $option_key );
		return null !== $lease && ( ! isset( $lease['expires_at'] ) || (int) $lease['expires_at'] > AIPS_DateTime::now()->timestamp() );
	}

	/**
	 * Execute a callable safely inside an acquired lock.
	 *
	 * Automatically releases the lock when execution finishes (even if an
	 * exception occurs).
	 *
	 * @param string   $key      Lock key.
	 * @param callable $callback Operation to run under lock.
	 * @param int      $ttl      Lock TTL.
	 * @return mixed Return value of the callback, or WP_Error if locked.
	 */
	public static function with_lock(string $key, callable $callback, int $ttl = self::DEFAULT_TTL) {
		if (!self::acquire($key, $ttl)) {
			return new WP_Error('resource_locked', __('An operation is already in progress for this item. Please wait.', 'ai-post-scheduler'));
		}

		try {
			return call_user_func($callback);
		} finally {
			self::release($key);
		}
	}
}

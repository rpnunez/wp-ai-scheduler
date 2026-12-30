<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Cache_Db_Driver
 *
 * Persistent cache driver backed by the WordPress database.
 *
 * Stores serialized values in the `{prefix}aips_cache` table.
 * Handles TTL-based expiration and allows an optional key namespace/prefix to
 * isolate entries from different callers when sharing the same table.
 *
 * The table schema is managed by AIPS_DB_Manager; this class never creates or
 * alters the table itself.
 *
 * @package AI_Post_Scheduler
 * @since   2.3.0
 */
class AIPS_Cache_Db_Driver implements AIPS_Cache_Driver {

	/**
	 * Optional prefix applied to every cache key before writing to the DB.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Constructor.
	 *
	 * @param string $prefix Optional key prefix/namespace. Default ''.
	 */
	public function __construct( $prefix = '' ) {
		$this->prefix = (string) $prefix;
	}

	public function is_available() {
		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get( $key, $group = 'default' ) {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_cache';
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT value, expires_at FROM `{$table}` WHERE cache_key = %s AND cache_group = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$this->namespace_key( $key ),
				(string) $group
			)
		);

		if (!$row) {
			return null;
		}

		// Honour TTL: 0 means "never expires"; only expire when expires_at > 0 and in the past.
		if ((int) $row->expires_at > 0 && (int) $row->expires_at < AIPS_DateTime::now()->timestamp()) {
			$this->delete( $key, $group );
			return null;
		}

		return maybe_unserialize( $row->value );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_multiple( array $keys, $group = 'default' ) {
		$results = array();
		if ( empty( $keys ) ) {
			return $results;
		}

		foreach ( $keys as $key ) {
			$results[ (string) $key ] = null;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'aips_cache';
		$now   = AIPS_DateTime::now()->timestamp();

		$namespaced_map = array();
		foreach ( $keys as $key ) {
			$namespaced_map[ $this->namespace_key( $key ) ] = (string) $key;
		}

		$db_keys      = array_keys( $namespaced_map );
		$placeholders = implode( ',', array_fill( 0, count( $db_keys ), '%s' ) );
		$query_args   = array_merge( array( (string) $group ), $db_keys );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cache_key, value, expires_at FROM `{$table}` WHERE cache_group = %s AND cache_key IN ($placeholders)",
				$query_args
			)
		);

		$expired_keys = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$raw_key = isset( $namespaced_map[ $row->cache_key ] ) ? $namespaced_map[ $row->cache_key ] : $row->cache_key;
				if ( (int) $row->expires_at > 0 && (int) $row->expires_at < $now ) {
					$expired_keys[] = $raw_key;
					continue;
				}
				$results[ $raw_key ] = maybe_unserialize( $row->value );
			}
		}

		if ( ! empty( $expired_keys ) ) {
			$expired_db_keys = array();
			foreach ( $expired_keys as $exp_key ) {
				$expired_db_keys[] = $this->namespace_key( $exp_key );
			}
			$expired_in = implode( ',', array_fill( 0, count( $expired_db_keys ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM `{$table}` WHERE cache_group = %s AND cache_key IN ($expired_in)",
					array_merge( array( (string) $group ), $expired_db_keys )
				)
			);
		}

		return $results;
	}

	/**
	 * {@inheritdoc}
	 */
	public function set( $key, $value, $ttl = 0, $group = 'default' ) {
		global $wpdb;

		$table       = $wpdb->prefix . 'aips_cache';
		$cache_key   = $this->namespace_key( $key );
		$cache_group = (string) $group;
		// maybe_serialize() stores ints, floats and booleans as bare strings, so
		// they would read back as '42' / '' / '1'. Serialize every non-string
		// so values keep their type; strings keep the existing format, and
		// maybe_unserialize() still reads rows written before this change.
		$cache_value = is_string( $value ) ? maybe_serialize( $value ) : serialize( $value );

		$now_ts = AIPS_DateTime::now()->timestamp();

		if ($ttl > 0) {
			$expires_at = $now_ts + (int) $ttl;

			$result = $wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				array(
					'cache_key'   => $cache_key,
					'cache_group' => $cache_group,
					'value'       => $cache_value,
					'expires_at'  => $expires_at,
					'updated_at'  => $now_ts,
				),
				array( '%s', '%s', '%s', '%d', '%d' )
			);
		} else {
			// TTL = 0 means "never expires". Store expires_at = 0 to match the NOT NULL DEFAULT 0
			// schema contract. The get() and purge_expired() methods treat 0 as "never expires".
			$result = $wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				array(
					'cache_key'   => $cache_key,
					'cache_group' => $cache_group,
					'value'       => $cache_value,
					'expires_at'  => 0,
					'updated_at'  => $now_ts,
				),
				array( '%s', '%s', '%s', '%d', '%d' )
			);
		}

		$ok = (false !== $result && '' === $wpdb->last_error);
		if (!$ok) {
			error_log(sprintf('AIPS_Cache_Db_Driver::set failed for key "%s" (group "%s"): %s', $cache_key, $cache_group, $wpdb->last_error));
		}

		return $ok;
	}

	/**
	 * {@inheritdoc}
	 */
	public function delete( $key, $group = 'default' ) {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_cache';
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'cache_key'   => $this->namespace_key( $key ),
				'cache_group' => (string) $group,
			),
			array( '%s', '%s' )
		);

		return true;
	}

	/**
	 * {@inheritdoc}
	 *
	 * Removes ALL rows from the cache table (not prefix-scoped).
	 */
	public function flush() {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_cache';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// TRUNCATE is a DDL statement and cannot be used with $wpdb->prepare().
		// $table is constructed from $wpdb->prefix which is set and sanitized by WordPress core.
		$wpdb->query( "TRUNCATE TABLE `{$table}`" );

		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function has( $key, $group = 'default' ) {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_cache';
		$row   = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT 1 FROM `{$table}` WHERE cache_key = %s AND cache_group = %s AND " . $this->get_non_expired_predicate_sql() . " LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$this->namespace_key( $key ),
				(string) $group,
				AIPS_DateTime::now()->timestamp()
			)
		);

		return null !== $row;
	}

	/**
	 * Delete all expired entries from the cache table.
	 *
	 * Intended to be called periodically (e.g., via a cron job) to keep the
	 * table from growing unbounded.
	 *
	 * @return int|false Number of rows deleted, or false on failure.
	 */
	public function purge_expired() {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_cache';
		$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE FROM `{$table}` WHERE expires_at > 0 AND expires_at < %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				AIPS_DateTime::now()->timestamp()
			)
		);

		if ( false === $deleted ) {
			( new AIPS_Logger() )->error( 'purge_expired: could not delete expired cache rows', array( 'db_error' => $wpdb->last_error ) );
		}

		return $deleted;
	}

	/**
	 * Delete all entries in a cache group.
	 *
	 * @param string $group Cache group name.
	 * @return bool True on success.
	 */
	public function delete_group( $group ) {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_cache';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete(
			$table,
			array( 'cache_group' => (string) $group ),
			array( '%s' )
		);

		return true;
	}

	// -----------------------------------------------------------------------
	// Internal helpers
	// -----------------------------------------------------------------------

	/**
	 * SQL predicate for rows that should be treated as non-expired.
	 *
	 * Mirrors get() semantics: expires_at = 0 never expires, otherwise
	 * expires_at must be greater than or equal to the current timestamp.
	 *
	 * @return string
	 */
	private function get_non_expired_predicate_sql() {
		return '(expires_at = 0 OR expires_at >= %d)';
	}

	/**
	 * Optionally prepend the configured prefix to a cache key, hashing keys
	 * that exceed the 191-character VARCHAR(191) index limit.
	 *
	 * @param string $key Raw cache key.
	 * @return string Namespaced key (at most 191 characters).
	 */
	private function namespace_key( $key ) {
		$namespaced = !empty( $this->prefix ) ? $this->prefix . ':' . $key : (string) $key;
		if ( strlen( $namespaced ) > 191 ) {
			$prefix = function_exists( 'mb_strcut' ) ? mb_strcut( $namespaced, 0, 158, 'UTF-8' ) : substr( $namespaced, 0, 158 );
			return $prefix . ':' . md5( $namespaced );
		}
		return $namespaced;
	}
}

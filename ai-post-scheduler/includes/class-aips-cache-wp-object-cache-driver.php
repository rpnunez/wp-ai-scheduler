<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Cache_Wp_Object_Cache_Driver
 *
 * Cache driver that delegates to the WordPress Object Cache API.
 *
 * Uses the public WordPress functions `wp_cache_get`, `wp_cache_set`,
 * `wp_cache_delete`, and `wp_cache_flush` — never the internal
 * WP_Object_Cache class directly — so that any persistent object-cache
 * drop-in (Redis, Memcached, etc.) installed on the site is automatically
 * used as the backend.
 *
 * Without a persistent drop-in, the WordPress object cache is request-scoped
 * only. In that scenario this driver behaves similarly to ArrayDriver.
 *
 * Group names are prefixed with 'aips' (or the configured default group) to
 * avoid collisions with other plugins using the same WP object cache.
 *
 * flush() uses a generation counter instead of calling wp_cache_flush(), so
 * only entries written by this driver instance become unreachable — all other
 * plugin or WordPress cache data is left untouched.
 *
 * @package AI_Post_Scheduler
 * @since   2.3.0
 */
class AIPS_Cache_Wp_Object_Cache_Driver implements AIPS_Cache_Driver {

	/**
	 * Base group name used as the prefix for all groups.
	 *
	 * @var string
	 */
	private $base_group;

	/**
	 * Current flush generation counter.
	 *
	 * Incremented on each flush() call. Included as a suffix in every group
	 * name so "flushed" entries become unreachable without touching unrelated
	 * cache data. Loaded from the object cache at construction time.
	 *
	 * @var int
	 */
	private $generation;

	/**
	 * WP object cache group used to store the generation counter.
	 *
	 * Intentionally separate from all content groups so it is never affected
	 * by a generation bump.
	 *
	 * @var string
	 */
	private $meta_group = 'aips__flush_meta';

	/** @var array<string,int> Flush generation per base group, shared by every instance in this request. */
	private static $generations = array();

	/** @var array<string,int> Delete-group generation per base group and cache group. */
	private static $group_generations = array();

	/**
	 * Constructor.
	 *
	 * @param string $base_group Base group name. Default 'aips'.
	 */
	public function __construct( $base_group = 'aips' ) {
		$this->base_group = !empty( $base_group ) ? (string) $base_group : 'aips';
		// Load the persisted generation so persistent-cache drop-ins carry the
		// generation across requests correctly.
		$this->generation = self::load_generation( $this->base_group, $this->meta_group );
	}

	public function is_available() {
		return true;
	}

	// -----------------------------------------------------------------------
	// AIPS_Cache_Driver implementation
	// -----------------------------------------------------------------------

	/**
	 * {@inheritdoc}
	 */
	public function get( $key, $group = 'default' ) {
		$found = false;
		$value = wp_cache_get( $key, $this->resolve_group( $group ), false, $found );

		return $found ? $value : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_multiple( array $keys, $group = 'default' ) {
		$results = array();
		if ( empty( $keys ) ) {
			return $results;
		}

		$resolved_group = $this->resolve_group( $group );

		if ( function_exists( 'wp_cache_get_multiple' ) ) {
			$raw_results = wp_cache_get_multiple( $keys, $resolved_group );
			if ( is_array( $raw_results ) ) {
				foreach ( $keys as $key ) {
					$key_str = (string) $key;
					if ( ! array_key_exists( $key, $raw_results ) || false === $raw_results[ $key ] ) {
						// wp_cache_get_multiple() reports misses as false and has
						// no $found flag, so a stored false is indistinguishable
						// from a miss. Resolve it through get(), which does use
						// $found, to keep get() and get_multiple() consistent.
						$results[ $key_str ] = false === ( $raw_results[ $key ] ?? null )
							? $this->get( $key, $group )
							: null;
						continue;
					}
					$results[ $key_str ] = $raw_results[ $key ];
				}
				return $results;
			}
		}

		foreach ( $keys as $key ) {
			$results[ (string) $key ] = $this->get( $key, $group );
		}

		return $results;
	}

	/**
	 * {@inheritdoc}
	 */
	public function set( $key, $value, $ttl = 0, $group = 'default' ) {
		return wp_cache_set( $key, $value, $this->resolve_group( $group ), (int) $ttl );
	}

	/**
	 * {@inheritdoc}
	 */
	public function delete( $key, $group = 'default' ) {
		return wp_cache_delete( $key, $this->resolve_group( $group ) );
	}

	/**
	 * {@inheritdoc}
	 *
	 * Increments the internal generation counter and persists it in the
	 * object cache. All previously stored entries become unreachable because
	 * their group names no longer match the new generation suffix. This avoids
	 * calling wp_cache_flush() which would wipe unrelated plugin/WP data.
	 */
	public function flush() {
		// Re-read before bumping so a flush by a sibling instance (or another
		// request) is never overwritten with a lower number.
		$stored = self::read_generation( $this->base_group, $this->meta_group );
		$next   = max( $this->generation, self::$generations[ $this->base_group ] ?? 0, $stored ) + 1;

		$this->generation                        = $next;
		self::$generations[ $this->base_group ] = $next;
		wp_cache_set( $this->base_group, $next, $this->meta_group );

		return true;
	}

	public function has( $key, $group = 'default' ) {
		$found = false;
		wp_cache_get( $key, $this->resolve_group( $group ), false, $found );
		return $found;
	}

	// -----------------------------------------------------------------------
	// Internal helpers
	// -----------------------------------------------------------------------

	/**
	 * Build the WP object cache group name, incorporating the current flush
	 * generation so that entries from before the last flush() call are
	 * automatically shadowed by a new (empty) group name.
	 *
	 * Groups that are already 'default' or empty are mapped to the base
	 * group; otherwise the group is appended as `{base}_{group}`.
	 * A non-zero generation appends `_g{N}` to the group name.
	 *
	 * @param string $group Logical group name.
	 * @return string WP object cache group name.
	 */
	private function resolve_group( $group ) {
		$base = ( empty( $group ) || $group === 'default' )
			? $this->base_group
			: $this->base_group . '_' . $group;

		// Instances of the same base group share one generation within a request,
		// so a flush through one is immediately visible to the others.
		$generation = max( $this->generation, self::$generations[ $this->base_group ] ?? 0 );
		$base       = $generation > 0 ? $base . '_g' . $generation : $base;

		$group_generation = $this->get_group_generation( (string) $group );

		return $group_generation > 0 ? $base . '_s' . $group_generation : $base;
	}

	/**
	 * Delete a whole cache group by bumping its generation, which makes every
	 * existing entry in it unreachable (the object cache API has no group flush).
	 *
	 * @param string $group Cache group name.
	 * @return bool
	 */
	public function delete_group( $group ) {
		$group = (string) $group;
		if ( '' === $group || 'default' === $group ) {
			$group = 'default';
		}

		$key     = $this->base_group . ':' . $group;
		$stored  = self::read_generation( $key, $this->meta_group );
		$current = $this->get_group_generation( $group );
		$next    = max( $current, $stored ) + 1;

		self::$group_generations[ $key ] = $next;

		return (bool) wp_cache_set( $key, $next, $this->meta_group );
	}

	/**
	 * @param string $group Cache group name.
	 * @return int
	 */
	private function get_group_generation( string $group ): int {
		if ( '' === $group || 'default' === $group ) {
			$group = 'default';
		}

		$key = $this->base_group . ':' . $group;
		if ( ! isset( self::$group_generations[ $key ] ) ) {
			self::$group_generations[ $key ] = self::read_generation( $key, $this->meta_group );
		}

		return self::$group_generations[ $key ];
	}

	/**
	 * Read a persisted generation counter.
	 *
	 * Some persistent drop-ins (Redis stores integers unserialized) return the
	 * number as a string, so any numeric value counts.
	 *
	 * @param string $key        Counter key.
	 * @param string $meta_group Meta group.
	 * @return int
	 */
	private static function read_generation( string $key, string $meta_group ): int {
		$stored = wp_cache_get( $key, $meta_group );

		return is_numeric( $stored ) ? max( 0, (int) $stored ) : 0;
	}

	/**
	 * Load (once per request) the persisted flush generation for a base group.
	 *
	 * @param string $base_group Base group.
	 * @param string $meta_group Meta group.
	 * @return int
	 */
	private static function load_generation( string $base_group, string $meta_group ): int {
		if ( ! isset( self::$generations[ $base_group ] ) ) {
			self::$generations[ $base_group ] = self::read_generation( $base_group, $meta_group );
		}

		return self::$generations[ $base_group ];
	}

	/**
	 * Reset the per-request generation memo (tests and forced re-init).
	 *
	 * @return void
	 */
	public static function reset_generation_cache() {
		self::$generations       = array();
		self::$group_generations = array();
	}
}

<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Repository cache tier configuration and cache-instance resolution.
 */
class AIPS_Repository_Cache_Config {

	const TIER_REQUEST = 'request';
	const TIER_SHORT = 'short';
	const TIER_MEDIUM = 'medium';
	const TIER_LONG = 'long';
	const TIER_NONE = 'none';

	/**
	 * Memoized persistent driver name (resolved once per request).
	 *
	 * @var string|null
	 */
	private static $driver_name_cache = null;

	/**
	 * Clear the memoized persistent driver name.
	 *
	 * The driver name is normally memoized once per request, but tests that
	 * change the 'aips_cache_driver' option mid-process need a way to force
	 * it to be re-read; otherwise the first value resolved in the process
	 * sticks for every later test.
	 *
	 * @return void
	 */
	public static function reset_driver_name_cache(): void {
		self::$driver_name_cache = null;
	}

	/** Non-autoloaded option holding the last repository mutation time (one global epoch). */
	const SLOW_EPOCH_OPTION = 'aips_rc_epoch';

	/**
	 * Whether a slow-result transient was read or written since the last epoch bump
	 * in this process. Lets a read -> write -> read cycle within one second always
	 * invalidate immediately while keeping write bursts throttled to 1 write/sec.
	 *
	 * @var bool
	 */
	private static $slow_result_accessed_since_bump = false;

	/** @var float Time of the last epoch write in this process. */
	private static $last_epoch_bump = 0.0;

	/** @var int Epoch writes in this process. */
	private static $epoch_bump_count = 0;

	/** @var bool Whether a throttled bump still has to be written. */
	private static $epoch_bump_pending = false;

	/** Option holding a value that changes whenever any post changes. */
	const POSTS_VERSION_OPTION = 'aips_posts_version';

	/**
	 * Version of the site's posts, for caches that outlive the request.
	 *
	 * wp_cache_get_last_changed('posts') cannot be used for those: without a
	 * persistent object cache it is a new value in every request.
	 *
	 * @return string
	 */
	public static function posts_version(): string {
		return (string) get_option( self::POSTS_VERSION_OPTION, '0' );
	}

	/**
	 * Register the hook that keeps posts_version() current.
	 *
	 * @return void
	 */
	public static function register_posts_version_hook(): void {
		add_action( 'clean_post_cache', array( __CLASS__, 'on_clean_post_cache' ), 10, 2 );
	}

	/**
	 * Change the posts version. Core cleans a post's cache on every insert, update,
	 * status change and delete.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Post object.
	 * @return void
	 */
	public static function on_clean_post_cache( $post_id, $post = null ): void {
		if ( $post instanceof WP_Post && ( 'revision' === $post->post_type || 'auto-draft' === $post->post_status ) ) {
			return;
		}

		update_option( self::POSTS_VERSION_OPTION, uniqid( '', true ), false );
	}

	/**
	 * Current invalidation epoch for slow-result transients.
	 *
	 * Stored inside each entry and compared on read, so bumping it retires every
	 * entry at once while keys stay fixed and rows are overwritten. It is
	 * global rather than per repository because aggregates (Dashboard, Diagnostics)
	 * read tables other repositories write. It is not autoloaded, so writes leave
	 * alloptions alone.
	 *
	 * @return string
	 */
	public static function slow_epoch(): string {
		return (string) get_option( self::SLOW_EPOCH_OPTION, '0' );
	}

	/**
	 * Invalidate every slow-result transient.
	 *
	 * Writes are throttled to one per second during write bursts (e.g. a generation
	 * run writing dozens of history rows), unless a slow result was read/stored
	 * since the last bump so same-request read-after-write is never stale. A
	 * throttled bump is written on shutdown, so the last write of a burst always
	 * retires what another request cached in the meantime.
	 *
	 * @return void
	 */
	public static function bump_slow_epoch(): void {
		if ( ! self::$slow_result_accessed_since_bump && ( microtime( true ) - self::$last_epoch_bump ) < 1.0 ) {
			self::$epoch_bump_pending = true;
			if ( false === has_action( 'shutdown', array( __CLASS__, 'flush_pending_epoch_bump' ) ) ) {
				add_action( 'shutdown', array( __CLASS__, 'flush_pending_epoch_bump' ), PHP_INT_MAX );
			}
			return;
		}

		self::write_slow_epoch();
	}

	/**
	 * Write the bump that throttling skipped, if there is one.
	 *
	 * @return void
	 */
	public static function flush_pending_epoch_bump(): void {
		if ( self::$epoch_bump_pending ) {
			self::write_slow_epoch();
		}
	}

	/**
	 * Store a new epoch.
	 *
	 * @return void
	 */
	private static function write_slow_epoch(): void {
		self::$last_epoch_bump                 = microtime( true );
		self::$epoch_bump_pending              = false;
		self::$slow_result_accessed_since_bump = false;
		self::$epoch_bump_count++;

		update_option( self::SLOW_EPOCH_OPTION, sprintf( '%.6f:%d', self::$last_epoch_bump, self::$epoch_bump_count ), false );
	}

	/**
	 * Number of database errors so far in this request.
	 *
	 * Compare it before and after a read to see whether any of its queries failed.
	 * $wpdb->last_error only describes the most recent query; wpdb adds every error
	 * to this list, also while errors are suppressed.
	 *
	 * @return int
	 */
	public static function query_error_count(): int {
		return isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] ) ? count( $GLOBALS['EZSQL_ERROR'] ) : 0;
	}

	/**
	 * Cache a result in a transient, but only when computing it was slow.
	 *
	 * The default repository cache driver is per-request, so aggregate queries over
	 * large tables re-run on every page load. A transient fixes that for the
	 * expensive ones; results that were cheap to compute are never stored, so small
	 * sites and tests always read live data. A result is not stored when one of its
	 * queries failed: a timeout is slow too, and would be kept as a zero or empty list.
	 *
	 * @param string   $key       Transient key (<= 150 chars).
	 * @param int      $ttl       Seconds to keep a slow result.
	 * @param callable $callback  Computes the value.
	 * @param int      $threshold Milliseconds above which the value is stored.
	 * @return mixed
	 */
	public static function remember_if_slow( string $key, int $ttl, callable $callback, int $threshold = 150 ) {
		// Any repository mutation bumps the epoch, which retires every stored result.
		$epoch  = self::slow_epoch();
		$key    = substr( $key, 0, 150 );
		$cached = get_transient( $key );
		if (is_array( $cached ) && array_key_exists( 'v', $cached ) && ( $cached['e'] ?? null ) === $epoch) {
			self::$slow_result_accessed_since_bump = true;
			return $cached['v'];
		}

		$errors = self::query_error_count();
		$start  = microtime( true );
		$value  = $callback();
		if (( microtime( true ) - $start ) * 1000 >= $threshold && self::query_error_count() === $errors) {
			set_transient( $key, array( 'e' => $epoch, 'v' => $value ), $ttl );
			self::$slow_result_accessed_since_bump = true;
		}

		return $value;
	}

	/**
	 * Return the resolved configuration for a repository cache tier.
	 *
	 * @param string $tier Tier name.
	 * @return array<string, mixed>
	 */
	public static function get_tier_config( string $tier ): array {
		$tier              = self::normalize_tier( $tier );
		$persistent_driver = self::get_persistent_driver_name();

		// Note: stale-read serving is not yet implemented in AIPS_Cacheable_Repository.
		// The 'allow_stale_reads' key is intentionally absent from tier configs to avoid
		// implying that behaviour. Per-policy allow_stale_reads is accepted but has no
		// effect until the feature is built out.
		$configs = array(
			self::TIER_REQUEST => array(
				'tier'               => self::TIER_REQUEST,
				'driver_name'        => 'array',
				'default_ttl'        => 0,
				'persistent_allowed' => false,
				'bypass_on_cron'     => false,
			),
			self::TIER_SHORT   => array(
				'tier'               => self::TIER_SHORT,
				'driver_name'        => $persistent_driver,
				'default_ttl'        => 5 * MINUTE_IN_SECONDS,
				'persistent_allowed' => true,
				'bypass_on_cron'     => true,
			),
			self::TIER_MEDIUM  => array(
				'tier'               => self::TIER_MEDIUM,
				'driver_name'        => $persistent_driver,
				'default_ttl'        => HOUR_IN_SECONDS,
				'persistent_allowed' => true,
				'bypass_on_cron'     => false,
			),
			self::TIER_LONG    => array(
				'tier'               => self::TIER_LONG,
				'driver_name'        => $persistent_driver,
				'default_ttl'        => DAY_IN_SECONDS,
				'persistent_allowed' => true,
				'bypass_on_cron'     => false,
			),
			self::TIER_NONE    => array(
				'tier'               => self::TIER_NONE,
				'driver_name'        => 'none',
				'default_ttl'        => 0,
				'persistent_allowed' => false,
				'bypass_on_cron'     => true,
			),
		);

		return $configs[ $tier ];
	}

	/**
	 * Resolve the effective TTL for a repository cache policy.
	 *
	 * @param array $policy Repository cache policy.
	 * @return int
	 */
	public static function resolve_ttl( array $policy ): int {
		if (isset( $policy['ttl'] ) && is_numeric( $policy['ttl'] )) {
			return max( 0, (int) $policy['ttl'] );
		}

		$config = self::get_tier_config( self::policy_tier( $policy ) );

		return max( 0, (int) $config['default_ttl'] );
	}

	/**
	 * Resolve the cache instance for a repository cache group and policy.
	 *
	 * Returns null when the policy disables caching or when the tier should
	 * bypass cache reads/writes during cron execution.
	 *
	 * @param string $group Repository cache group.
	 * @param array  $policy Repository cache policy.
	 * @return AIPS_Cache|null
	 */
	public static function resolve_cache_instance( string $group, array $policy ): ?AIPS_Cache {
		$config = self::get_tier_config( self::policy_tier( $policy ) );

		if (self::TIER_NONE === $config['tier']) {
			return null;
		}

		$bypass_on_cron = array_key_exists( 'bypass_on_cron', $policy ) ? (bool) $policy['bypass_on_cron'] : (bool) $config['bypass_on_cron'];
		if ($bypass_on_cron && self::is_doing_cron()) {
			return null;
		}

		$cache_name = self::build_cache_name( $group, (string) $config['tier'] );
		if (!empty( $config['persistent_allowed'] )) {
			return AIPS_Cache_Factory::named( $cache_name );
		}

		return AIPS_Cache_Factory::named( $cache_name, 'array' );
	}

	/**
	 * Normalize a requested tier.
	 *
	 * @param string $tier Tier name.
	 * @return string
	 */
	private static function normalize_tier( string $tier ): string {
		$tier = strtolower( trim( $tier ) );

		if (in_array( $tier, array( self::TIER_REQUEST, self::TIER_SHORT, self::TIER_MEDIUM, self::TIER_LONG, self::TIER_NONE ), true )) {
			return $tier;
		}

		return self::TIER_NONE;
	}

	/**
	 * Resolve the persistent cache driver from plugin settings.
	 *
	 * The driver name is memoized in a static property after the first
	 * resolution so that repeated cache lookups within a single request
	 * do not re-read the options table.
	 *
	 * @return string
	 */
	private static function get_persistent_driver_name(): string {
		if (self::$driver_name_cache !== null) {
			return self::$driver_name_cache;
		}

		$driver_name = AIPS_Cache_Factory::resolve_driver_name( get_option( 'aips_cache_driver', 'auto' ) );
		$driver_name = '' !== $driver_name ? $driver_name : 'array';

		self::$driver_name_cache = $driver_name;

		return self::$driver_name_cache;
	}

	/**
	 * Resolve the policy tier with a safe default.
	 *
	 * @param array $policy Repository cache policy.
	 * @return string
	 */
	private static function policy_tier( array $policy ): string {
		if (isset( $policy['tier'] ) && is_scalar( $policy['tier'] )) {
			return self::normalize_tier( (string) $policy['tier'] );
		}

		return self::TIER_NONE;
	}

	/**
	 * Build a stable named-cache identifier for a tier/group pair.
	 *
	 * @param string $group Repository cache group.
	 * @param string $tier Cache tier.
	 * @return string
	 */
	private static function build_cache_name( string $group, string $tier ): string {
		$group = sanitize_key( $group );

		return 'aips_repository_cache_' . sanitize_key( $tier ) . '_' . ( $group ? $group : 'default' );
	}

	/**
	 * Determine whether the current request is running in cron context.
	 *
	 * @return bool
	 */
	private static function is_doing_cron(): bool {
		if (function_exists( 'wp_doing_cron' )) {
			return wp_doing_cron();
		}

		return defined( 'DOING_CRON' ) && DOING_CRON;
	}
}

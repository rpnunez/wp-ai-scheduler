<?php
/**
 * Post Generation Limiter
 *
 * Enforces safety rate limits and ceiling controls on post generation across
 * hourly, daily, weekly, and monthly time horizons using native WordPress
 * WP_Query date queries against generated post meta, with transient caching.
 *
 * @package AI_Post_Scheduler
 * @since 3.7.20
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Post_Generation_Limiter
 */
class AIPS_Post_Generation_Limiter {

	/** Option holding the cache version that keys the count transients. */
	const CACHE_VERSION_OPTION = 'aips_limiter_cache_version';

	/**
	 * Transient key prefix for count caches.
	 *
	 * @var string
	 */
	const TRANSIENT_PREFIX = 'aips_pgen_cnt_';

	/**
	 * Transient key for the 4-hour notification cooldown.
	 *
	 * @var string
	 */
	const NOTIF_COOLDOWN_TRANSIENT = 'aips_pgen_notif_cd';
	const RESERVATIONS_OPTION = 'aips_post_generation_reservations';
	const RESERVATION_LOCK_OPTION = 'aips_post_generation_reservation_lock';
	const RESERVATION_TTL = 7200;

	/**
	 * Meta key marking a generated post in WordPress.
	 *
	 * @var string
	 */
	const META_KEY_GENERATED = '_aips_generated_post';

	/**
	 * In-memory flag for session notification deduplication.
	 *
	 * @var bool
	 */
	private static $session_notified = false;

	/**
	 * Configuration instance.
	 *
	 * @var AIPS_Config
	 */
	private $config;

	/**
	 * Logger instance.
	 *
	 * @var AIPS_Logger_Interface
	 */
	private $logger;

	/**
	 * Notifications repository instance.
	 *
	 * @var AIPS_Notifications_Repository_Interface
	 */
	private $notifications;

	/**
	 * In-memory cache for counts during the current request.
	 *
	 * @var array<string, int>
	 */
	private $in_memory_counts = array();

	/**
	 * Count from the database instead of the shared transients. Set while a slot is
	 * being reserved: this process may still hold an old cache version, and the count
	 * stored under it misses posts that other processes have finished since.
	 *
	 * @var bool
	 */
	private $bypass_count_cache = false;

	/** @var string|null Reservation held by the current request. */
	private $reservation_id = null;

	/**
	 * Constructor.
	 *
	 * @param AIPS_Config|null                            $config        Config instance.
	 * @param AIPS_Logger_Interface|null                  $logger        Logger instance.
	 * @param AIPS_Notifications_Repository_Interface|null $notifications Notifications repository.
	 */
	public function __construct(
		?AIPS_Config $config = null,
		?AIPS_Logger_Interface $logger = null,
		?AIPS_Notifications_Repository_Interface $notifications = null
	) {
		$container           = AIPS_Container::get_instance();
		$this->config        = $config ?: ($container->has(AIPS_Config::class) ? $container->make(AIPS_Config::class) : AIPS_Config::get_instance());
		$this->logger        = $logger ?: ($container->has(AIPS_Logger_Interface::class) ? $container->make(AIPS_Logger_Interface::class) : AIPS_Logger::instance());
		$this->notifications = $notifications ?: ($container->has(AIPS_Notifications_Repository_Interface::class) ? $container->make(AIPS_Notifications_Repository_Interface::class) : AIPS_Notifications_Repository::instance());
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_filter('aips_pre_generate_post', array($this, 'check_pre_generate'), 10, 2);
		add_action('aips_post_generated', array($this, 'on_post_generated'), 10, 0);
		add_action('transition_post_status', array($this, 'on_post_status_changed'), 10, 3);
		add_action('before_delete_post', array($this, 'on_post_deleted'), 10, 1);
		add_action('update_option_aips_generation_limiter_post_types', array($this, 'clear_cache'), 10, 0);
		add_action('update_option_aips_generation_limiter_post_statuses', array($this, 'clear_cache'), 10, 0);
	}

	/**
	 * Clear cached counts when a generated post changes status.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Old post status.
	 * @param WP_Post $post       Post object.
	 * @return void
	 */
	public function on_post_status_changed($new_status, $old_status, $post): void {
		if ($new_status === $old_status || !($post instanceof WP_Post)) {
			return;
		}
		if ('1' === get_post_meta($post->ID, self::META_KEY_GENERATED, true)) {
			$this->clear_cache();
		}
	}

	/**
	 * Clear cached counts when a generated post is deleted.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function on_post_deleted($post_id): void {
		if ('1' === get_post_meta((int) $post_id, self::META_KEY_GENERATED, true)) {
			$this->clear_cache();
		}
	}

	/** Clear persisted counts and release an in-flight claim after a post is recorded. */
	public function on_post_generated(): void {
		$this->clear_cache();
		$this->release_generation_slot();
	}

	/**
	 * Check whether the generation limiter is enabled.
	 *
	 * @return bool True if active, false if disabled by admin.
	 */
	public function is_enabled(): bool {
		return ! (bool) $this->config->get_option('aips_disable_generation_limiter', false);
	}

	/**
	 * Check whether manual generations bypass the ceiling.
	 *
	 * @return bool True if manual triggers can bypass limits.
	 */
	public function is_manual_bypass_enabled(): bool {
		return (bool) $this->config->get_option('aips_generation_limiter_bypass_manual', true);
	}

	/**
	 * Get the post types counted against the limits.
	 *
	 * @return array<string> List of post type slugs.
	 */
	public function get_counted_post_types(): array {
		$selectable = class_exists('AIPS_Utilities') ? array_keys(AIPS_Utilities::get_selectable_post_types()) : array('post', 'page');
		$default    = !empty($selectable) ? $selectable : array('post', 'page');
		$post_types = $this->config->get_option('aips_generation_limiter_post_types', $default);

		if (!is_array($post_types) || empty($post_types)) {
			return $default;
		}

		$sanitized = array();
		foreach ($post_types as $pt) {
			$pt = sanitize_key((string) $pt);
			if (in_array($pt, $selectable, true)) {
				$sanitized[] = $pt;
			}
		}

		return !empty($sanitized) ? array_values(array_unique($sanitized)) : $default;
	}

	/**
	 * Get the post statuses counted against the limits.
	 *
	 * @return array<string> List of post status slugs.
	 */
	public function get_counted_post_statuses(): array {
		$allowed_defaults = array('publish', 'draft', 'pending', 'future', 'private');
		$statuses         = $this->config->get_option('aips_generation_limiter_post_statuses', $allowed_defaults);

		if (!is_array($statuses) || empty($statuses)) {
			return $allowed_defaults;
		}

		$sanitized = array();
		foreach ($statuses as $status) {
			$status = sanitize_key($status);
			if (in_array($status, $allowed_defaults, true)) {
				$sanitized[] = $status;
			}
		}

		return !empty($sanitized) ? array_values(array_unique($sanitized)) : $allowed_defaults;
	}

	/**
	 * Retrieve configured generation limits, optionally resolving for a specific post type.
	 *
	 * @param string|null $post_type Optional post type to resolve specific overrides for.
	 * @return array<string, int> Associative array of period => limit.
	 */
	public function get_limits(?string $post_type = null): array {
		$limits = array(
			'hourly'  => absint($this->config->get_option('aips_generation_limit_hourly', 50)),
			'daily'   => absint($this->config->get_option('aips_generation_limit_daily', 200)),
			'weekly'  => absint($this->config->get_option('aips_generation_limit_weekly', 1000)),
			'monthly' => absint($this->config->get_option('aips_generation_limit_monthly', 3500)),
		);

		/**
		 * Filter generation limits for a specific post type or overall.
		 *
		 * @param array<string, int> $limits    Base limits array.
		 * @param string|null        $post_type Target post type if specified.
		 */
		return (array) apply_filters('aips_generation_limits_for_post_type', $limits, $post_type);
	}

	/**
	 * Get the date string for the given time period.
	 *
	 * @param string $period Time period ('hourly', 'daily', 'weekly', 'monthly').
	 * @return string Date relative expression for WP_Query date_query.
	 */
	private function get_period_date_after(string $period): string {
		$offsets = array(
			'hourly'  => HOUR_IN_SECONDS,
			'daily'   => DAY_IN_SECONDS,
			'weekly'  => 7 * DAY_IN_SECONDS,
			'monthly' => 30 * DAY_IN_SECONDS,
		);
		$offset = isset($offsets[$period]) ? $offsets[$period] : DAY_IN_SECONDS;
		return gmdate('Y-m-d H:i:s', time() - $offset);
	}

	/**
	 * Get the transient key for a given period, post types, and post statuses.
	 *
	 * @param string        $period     Period key.
	 * @param array<string> $post_types Post types array.
	 * @param array<string> $statuses   Post statuses array.
	 * @return string Transient cache key.
	 */
	private function get_transient_key(string $period, array $post_types, array $statuses): string {
		sort($post_types);
		sort($statuses);
		$version = (string) get_option(self::CACHE_VERSION_OPTION, '0');
		return self::TRANSIENT_PREFIX . $period . '_' . md5(implode(',', $post_types) . '|' . implode(',', $statuses) . '|' . $version);
	}

	/**
	 * Count generated posts for a specific time period.
	 *
	 * Uses a direct COUNT(DISTINCT p.ID) query against wp_posts + wp_postmeta.
	 *
	 * Note on counting integrity:
	 * post_type and post_status are evaluated simultaneously as an SQL AND conjunction
	 * (e.g. `WHERE p.post_type IN (...) AND p.post_status IN (...)`), meaning every matching post ID is evaluated
	 * and counted exactly once. There is zero double- or triple-counting of the same post ID
	 * across post types and post statuses.
	 *
	 * Backed by in-memory caching and a 15-minute WordPress transient.
	 *
	 * @param string      $period    Time period ('hourly', 'daily', 'weekly', 'monthly').
	 * @param string|null $post_type Optional specific post type to count. If null, counts across all configured post types.
	 * @return int Total generated posts within the period.
	 */
	public function get_count_for_period(string $period, ?string $post_type = null): int {
		$target_types = $post_type ? array($post_type) : $this->get_counted_post_types();
		$statuses     = $this->get_counted_post_statuses();
		$cache_key    = $period . '_' . ($post_type ?: 'all');

		if (isset($this->in_memory_counts[$cache_key])) {
			return $this->in_memory_counts[$cache_key];
		}

		$transient_key = $this->get_transient_key($period, $target_types, $statuses);
		$cached        = $this->bypass_count_cache ? false : get_transient($transient_key);

		if (false !== $cached && is_numeric($cached)) {
			$this->in_memory_counts[$cache_key] = (int) $cached;
			return (int) $cached;
		}

		global $wpdb;
		$type_placeholders   = implode(',', array_fill(0, count($target_types), '%s'));
		$status_placeholders = implode(',', array_fill(0, count($statuses), '%s'));
		$after_gmt           = $this->get_period_date_after($period);

		$sql = $wpdb->prepare(
			"SELECT COUNT(DISTINCT p.ID)
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
			WHERE p.post_type IN ($type_placeholders)
			AND p.post_status IN ($status_placeholders)
			AND (
				p.post_date_gmt >= %s
				-- Drafts and pending posts have no GMT date until they are published.
				OR (p.post_date_gmt = '0000-00-00 00:00:00' AND p.post_date >= %s)
			)
			AND pm.meta_key = %s
			AND pm.meta_value = %s",
			array_merge($target_types, $statuses, array($after_gmt, get_date_from_gmt($after_gmt), self::META_KEY_GENERATED, '1'))
		);

		$count = (int) $wpdb->get_var($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		set_transient($transient_key, $count, 15 * MINUTE_IN_SECONDS);

		$this->in_memory_counts[$cache_key] = $count;
		return $count;
	}

	/**
	 * Get current usage stats against all configured limits.
	 *
	 * @param string|null $post_type Optional post type to resolve usage for.
	 * @return array<string, array{limit: int, count: int, reached: bool}> Usage data per period.
	 */
	public function get_usage(?string $post_type = null): array {
		$limits         = $this->get_limits($post_type);
		$usage          = array();
		$reservations   = $this->get_active_reservations();
		$is_exempt_type = null !== $post_type && '' !== $post_type && !in_array($post_type, $this->get_counted_post_types(), true);

		foreach ($limits as $period => $limit) {
			$count          = $this->get_count_for_period($period, $post_type);
			foreach ($reservations as $reservation) {
				$matches_scope = null === $post_type || empty($reservation['post_type']) || $reservation['post_type'] === $post_type;
				if ($matches_scope && !empty($reservation['periods'][$period])) {
					$count++;
				}
			}
			$usage[$period] = array(
				'limit'   => $limit,
				'count'   => $count,
				'reached' => (!$is_exempt_type && $limit > 0 && $count >= $limit),
			);
		}

		return $usage;
	}

	/**
	 * Check if generation can proceed without exceeding any ceiling.
	 *
	 * @param bool        $is_manual Whether this generation was triggered manually by an admin.
	 * @param mixed       $context   Optional generation context.
	 * @param string|null $post_type Optional specific post type being generated.
	 * @return true|WP_Error True if permitted, WP_Error if ceiling reached.
	 */
	public function check_limits(bool $is_manual = false, $context = null, ?string $post_type = null) {
		if (!$this->is_enabled()) {
			return true;
		}

		if ($is_manual && $this->is_manual_bypass_enabled()) {
			return true;
		}

		// Resolve target post type from context if not explicitly passed
		if (null === $post_type) {
			if (is_object($context) && method_exists($context, 'get_post_type')) {
				$post_type = $context->get_post_type() ?: 'post';
			} elseif (is_object($context) && isset($context->post_type)) {
				$post_type = $context->post_type ?: 'post';
			}
		}

		// If a target post type is identified and not in counted post types, exempt it from rate limiting.
		if ($post_type && !in_array($post_type, $this->get_counted_post_types(), true)) {
			return true;
		}

		$order = array('hourly', 'daily', 'weekly', 'monthly');
		$period_labels = array(
			'hourly'  => __('hour (60 minutes)', 'ai-post-scheduler'),
			'daily'   => __('day (24 hours)', 'ai-post-scheduler'),
			'weekly'  => __('week (7 days)', 'ai-post-scheduler'),
			'monthly' => __('month (30 days)', 'ai-post-scheduler'),
		);

		$global_limits = $this->get_limits(null);
		$type_limits   = $post_type ? $this->get_limits($post_type) : null;

		// Tier 1: Check post-type specific limit if defined and distinct from global
		if ($post_type && $type_limits && $type_limits !== $global_limits) {
			foreach ($order as $period) {
				$limit = isset($type_limits[$period]) ? $type_limits[$period] : 0;
				if ($limit <= 0) {
					continue;
				}

				$count = $this->get_count_for_period($period, $post_type);
				if ($count >= $limit) {
					$this->handle_limit_breach($period, $limit, $count, $context, $post_type);

					$label = isset($period_labels[$period]) ? $period_labels[$period] : $period;

					return new WP_Error(
						'aips_generation_rate_limit_exceeded',
						sprintf(
							/* translators: 1: post type, 2: period label, 3: current count, 4: max limit */
							__('Post generation halted by Safety Limiter: Maximum %1$s limit for the %2$s reached (%3$d/%4$d posts).', 'ai-post-scheduler'),
							$post_type,
							$label,
							$count,
							$limit
						),
						array(
							'period'    => $period,
							'limit'     => $limit,
							'count'     => $count,
							'post_type' => $post_type,
						)
					);
				}
			}
		}

		// Tier 2: Check global aggregate ceiling across all counted post types
		foreach ($order as $period) {
			$limit = isset($global_limits[$period]) ? $global_limits[$period] : 0;
			if ($limit <= 0) {
				continue; // 0 = unlimited
			}

			$count = $this->get_count_for_period($period, null);
			if ($count >= $limit) {
				$this->handle_limit_breach($period, $limit, $count, $context, null);

				$label = isset($period_labels[$period]) ? $period_labels[$period] : $period;

				return new WP_Error(
					'aips_generation_rate_limit_exceeded',
					sprintf(
						/* translators: 1: period label, 2: current count, 3: max limit */
						__('Post generation halted by Safety Limiter: Maximum limit for the %1$s reached (%2$d/%3$d posts).', 'ai-post-scheduler'),
						$label,
						$count,
						$limit
					),
					array(
						'period'    => $period,
						'limit'     => $limit,
						'count'     => $count,
						'post_type' => $post_type,
					)
				);
			}
		}

		return true;
	}

	/**
	 * Pre-generation filter callback for `aips_pre_generate_post`.
	 *
	 * @param mixed $pre_result Existing filter value or WP_Error.
	 * @param mixed $context    Generation context.
	 * @return mixed WP_Error if limit exceeded, else incoming $pre_result.
	 */
	public function check_pre_generate($pre_result, $context = null) {
		if (is_wp_error($pre_result)) {
			return $pre_result;
		}

		$is_manual = false;
		$post_type = null;
		if (is_object($context)) {
			if (method_exists($context, 'get_creation_method')) {
				$method = $context->get_creation_method();
				if (class_exists('AIPS_Generation_Trigger')) {
					$is_manual = (AIPS_Generation_Trigger::classify_creation_method($method) === AIPS_Generation_Trigger::METHOD_MANUAL);
				} else {
					$is_manual = ($method === 'manual');
				}
			}
			if (method_exists($context, 'get_post_type')) {
				$post_type = $context->get_post_type() ?: 'post';
			} elseif (isset($context->post_type)) {
				$post_type = $context->post_type ?: 'post';
			}
		}

		if ($is_manual && $this->is_manual_bypass_enabled()) {
			return $pre_result;
		}

		$check = $this->reserve_generation_slot($context, $post_type);
		if (is_wp_error($check)) {
			return $check;
		}

		return $pre_result;
	}

	/**
	 * Atomically reserve one generation slot so overlapping cron runs cannot
	 * both consume the last available ceiling slot.
	 *
	 * @param mixed       $context   Generation context.
	 * @param string|null $post_type Target post type.
	 * @return true|WP_Error
	 */
	private function reserve_generation_slot($context, ?string $post_type) {
		if ($this->reservation_id) {
			return true;
		}
		if (!$this->is_enabled() || ($post_type && !in_array($post_type, $this->get_counted_post_types(), true))) {
			return true;
		}

		if (!$this->acquire_reservation_lock()) {
			return new WP_Error(
				'aips_generation_reservation_busy',
				__('Another generation request is checking its ceiling. Please retry shortly.', 'ai-post-scheduler')
			);
		}

		try {
			$reservations = $this->get_active_reservations();
			$this->in_memory_counts = array();
			$this->bypass_count_cache = true;
			$base_check = $this->check_limits(false, $context, $post_type);
			if (is_wp_error($base_check)) {
				return $base_check;
			}
			$scopes = array(null);
			if ($post_type && $this->get_limits($post_type) !== $this->get_limits(null)) {
				$scopes[] = $post_type;
			}
			$order  = array('hourly', 'daily', 'weekly', 'monthly');
			foreach ($scopes as $scope) {
				$limits = $this->get_limits($scope);
				foreach ($order as $period) {
					$limit = isset($limits[$period]) ? (int) $limits[$period] : 0;
					if ($limit <= 0) {
						continue;
					}
					$count = $this->get_count_for_period($period, $scope);
					foreach ($reservations as $reservation) {
						$matches_scope = null === $scope || empty($reservation['post_type']) || $reservation['post_type'] === $scope;
						if (!empty($reservation['periods'][$period]) && $matches_scope) {
							$count++;
						}
					}
					if ($count >= $limit) {
						$this->handle_limit_breach($period, $limit, $count, $context, $scope);
						return new WP_Error(
							'aips_generation_rate_limit_exceeded',
							sprintf(__('Post generation halted by Safety Limiter: Maximum limit for the %1$s reached (%2$d/%3$d posts).', 'ai-post-scheduler'), $period, $count, $limit),
							array('period' => $period, 'limit' => $limit, 'count' => $count, 'post_type' => $scope)
						);
					}
				}
			}

			$this->reservation_id = wp_generate_uuid4();
			$reservations[$this->reservation_id] = array(
				'post_type' => $post_type,
				'created'   => time(),
				'periods'   => array_fill_keys($order, true),
			);
			update_option(self::RESERVATIONS_OPTION, $reservations, false);
			return true;
		} finally {
			$this->bypass_count_cache = false;
			delete_option(self::RESERVATION_LOCK_OPTION);
		}
	}

	/** Acquire a short-lived atomic mutex for reservation updates. */
	private function acquire_reservation_lock(): bool {
		$deadline = microtime(true) + 1.0;
		while (microtime(true) < $deadline) {
			$lock = array('token' => wp_generate_uuid4(), 'created' => time());
			if (add_option(self::RESERVATION_LOCK_OPTION, $lock, '', false)) {
				return true;
			}
			$current = get_option(self::RESERVATION_LOCK_OPTION);
			if (is_array($current) && (time() - (int) ($current['created'] ?? 0)) > 120) {
				delete_option(self::RESERVATION_LOCK_OPTION);
			}
			usleep(10000);
		}
		return false;
	}

	/** Return unexpired reservations and prune crashed requests. */
	private function get_active_reservations(): array {
		$reservations = get_option(self::RESERVATIONS_OPTION, array());
		if (!is_array($reservations)) {
			return array();
		}
		$cutoff = time() - self::RESERVATION_TTL;
		foreach ($reservations as $id => $reservation) {
			if (!is_array($reservation) || (int) ($reservation['created'] ?? 0) < $cutoff) {
				unset($reservations[$id]);
			}
		}
		return $reservations;
	}

	/** Release the slot reserved by this request when generation returns. */
	public function release_generation_slot(): void {
		if (!$this->reservation_id || !$this->acquire_reservation_lock()) {
			return;
		}
		try {
			$reservations = $this->get_active_reservations();
			unset($reservations[$this->reservation_id]);
			if ($reservations) {
				update_option(self::RESERVATIONS_OPTION, $reservations, false);
			} else {
				delete_option(self::RESERVATIONS_OPTION);
			}
			$this->reservation_id = null;
		} finally {
			delete_option(self::RESERVATION_LOCK_OPTION);
		}
	}

	/**
	 * Handle a limit breach event: fires action, logs warning, and dispatches throttled notification.
	 *
	 * @param string      $period    Period key that exceeded ceiling.
	 * @param int         $limit     The maximum limit configured.
	 * @param int         $count     Current count reached.
	 * @param mixed       $context   Generation context.
	 * @param string|null $post_type Optional post type if breach was for a specific type.
	 * @return void
	 */
	private function handle_limit_breach(string $period, int $limit, int $count, $context = null, ?string $post_type = null): void {
		/**
		 * Action fired when a post generation ceiling is breached.
		 *
		 * @param string      $period    Period name ('hourly', 'daily', 'weekly', 'monthly').
		 * @param int         $limit     Configured limit ceiling.
		 * @param int         $count     Current generated post count in period.
		 * @param mixed       $context   Generation context.
		 * @param string|null $post_type Specific post type if breached for that type, or null for aggregate.
		 */
		do_action('aips_generation_rate_limit_exceeded', $period, $limit, $count, $context, $post_type);

		$message = $post_type
			? sprintf('Post generation halted by Safety Limiter: %s %s limit reached (%d/%d posts).', $post_type, $period, $count, $limit)
			: sprintf('Post generation halted by Safety Limiter: %s limit reached (%d/%d posts).', $period, $count, $limit);

		$this->logger->log(
			$message,
			'warning',
			array(
				'period'    => $period,
				'limit'     => $limit,
				'count'     => $count,
				'post_type' => $post_type,
			)
		);

		$this->maybe_send_notification($period, $limit, $count, $post_type);
	}

	/**
	 * Send an admin notification if not in cooldown.
	 *
	 * Throttled to maximum once every 4 hours and once per user session.
	 *
	 * @param string      $period    Period key.
	 * @param int         $limit     Limit ceiling.
	 * @param int         $count     Current count.
	 * @param string|null $post_type Optional post type if breached for a specific type.
	 * @return bool True if notification was sent, false if throttled.
	 */
	private function maybe_send_notification(string $period, int $limit, int $count, ?string $post_type = null): bool {
		// Session throttle: do not send more than once in the same PHP process/session.
		if (self::$session_notified) {
			return false;
		}

		// 4-Hour transient throttle.
		if (get_transient(self::NOTIF_COOLDOWN_TRANSIENT)) {
			return false;
		}

		$period_labels = array(
			'hourly'  => __('hourly (1 hour)', 'ai-post-scheduler'),
			'daily'   => __('daily (24 hours)', 'ai-post-scheduler'),
			'weekly'  => __('weekly (7 days)', 'ai-post-scheduler'),
			'monthly' => __('monthly (30 days)', 'ai-post-scheduler'),
		);
		$label = isset($period_labels[$period]) ? $period_labels[$period] : $period;

		if ($post_type) {
			$message = sprintf(
				/* translators: 1: post type, 2: period label, 3: max limit, 4: current count */
				__('Post generation has been paused because the %1$s %2$s ceiling of %3$d posts has been reached (%4$d posts created). You can adjust this ceiling or disable the limiter in Settings > Resilience & Limits.', 'ai-post-scheduler'),
				$post_type,
				$label,
				$limit,
				$count
			);
		} else {
			$message = sprintf(
				/* translators: 1: period label, 2: max limit, 3: current count */
				__('Post generation has been paused because the %1$s ceiling of %2$d posts has been reached (%3$d posts created). You can adjust this ceiling or disable the limiter in Settings > Resilience & Limits.', 'ai-post-scheduler'),
				$label,
				$limit,
				$count
			);
		}

		if ($this->notifications && method_exists($this->notifications, 'create_notification')) {
			$this->notifications->create_notification(
				array(
					'type'       => 'generation_limit_exceeded',
					'title'      => __('Post Generation Limit Reached', 'ai-post-scheduler'),
					'message'    => $message,
					'url'        => admin_url('admin.php?page=aips-settings&tab=settings-resilience'),
					'level'      => 'warning',
					'dedupe_key' => 'generation_limit_exceeded_' . $period . ($post_type ? '_' . $post_type : ''),
				)
			);
		}

		self::$session_notified = true;
		set_transient(self::NOTIF_COOLDOWN_TRANSIENT, 1, 4 * HOUR_IN_SECONDS);

		return true;
	}

	/**
	 * Reset session notification flag (primarily for testing and request recycling).
	 *
	 * @return void
	 */
	public static function reset_session_notified(): void {
		self::$session_notified = false;
	}

	/**
	 * Invalidate all cached counts.
	 *
	 * @return void
	 */
	public function clear_cache(): void {
		$this->in_memory_counts = array();
		self::$session_notified = false;

		// One write instead of 4 x (1 + N) transient deletes: counts are keyed by
		// this version, so bumping it orphans every cached count at once (they
		// expire on their own within 15 minutes).
		update_option(self::CACHE_VERSION_OPTION, (string) microtime(true), true);
	}
}

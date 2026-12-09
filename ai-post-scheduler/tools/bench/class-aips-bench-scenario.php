<?php
/** Immutable, finite Bench scenario. Numeric limits bound accidental local overload. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Scenario {
	private array $data;

	public static function defaults(): array {
		return array(
			'schema_version' => 1,
			'name' => 'ci-smoke',
			'seed' => 74291,
			'runner' => 'ci',
			'workload' => array(
				'path' => 'template_schedule', 'templates' => 2, 'schedules' => 4,
				'posts_per_schedule' => 5, 'authors' => 2, 'topics_per_author' => 10,
				'arrival' => array('mode' => 'burst', 'every_seconds' => 900, 'bursts' => 1),
				'post_profile' => 'standard', 'post_status' => 'private', 'article_words' => 800,
			),
			'execution' => array('mode' => 'controlled', 'backend' => 'site_default', 'cron_tick_seconds' => 60, 'max_trigger_processes' => 1, 'preserve_site_limits' => true),
			'ai' => array(
				'transport' => 'in_process',
				'http' => array('url' => '', 'timeout_seconds' => 10, 'status' => 200, 'malformed' => false),
				'latency' => array('distribution' => 'weighted', 'fast_ms' => array(500, 2000), 'slow_ms' => array(8000, 15000), 'slow_probability' => .05),
				'failures' => array('transient_probability' => .05, 'permanent_probability' => .01),
				'incidents' => array(), 'embedding_dimensions' => 256,
			),
			'traffic' => array('requests_per_second' => 2, 'max_in_flight' => 8, 'timeout_seconds' => 10, 'routes' => 'default_mix', 'cache_profile' => 'unknown'),
			'measurement' => array('warmup_seconds' => 30, 'baseline_seconds' => 120, 'cooldown_seconds' => 60, 'sample_seconds' => 5),
			'limits' => array('arrival_seconds' => 900, 'drain_seconds' => 900, 'max_posts' => 10000, 'max_total_seconds' => 7200, 'max_provider_attempts' => 100000, 'max_artifact_bytes' => 104857600),
			'thresholds' => array('frontend_p95_ms' => 2000, 'admin_p95_ms' => 3000, 'max_p95_ratio' => 2.0, 'http_error_fraction' => .01, 'lateness_p95_seconds' => 120),
			'cleanup' => array('on_success' => 'delete_owned_data', 'on_failure' => 'retain'),
		);
	}

	public static function resolve(array $preset, array $file, array $overrides): self {
		return self::from_array(self::merge(self::merge($preset, $file), $overrides));
	}

	public static function from_array(array $input): self {
		self::validate_keys($input, self::defaults());
		$self = new self();
		$self->data = self::merge(self::defaults(), $input);
		$d = $self->data;
		if (!is_string($d['name']) || '' === trim($d['name']) || 'default_mix' !== $d['traffic']['routes']) {
			throw new InvalidArgumentException('Invalid scenario name or traffic route profile.');
		}
		if (!is_array($d['ai']['incidents']) || array_values($d['ai']['incidents']) !== $d['ai']['incidents']) {
			throw new InvalidArgumentException('Incidents must be a list.');
		}
		foreach ($d['ai']['incidents'] as $incident) {
			if (!is_array($incident) || array_diff(array('start_seconds', 'duration_seconds', 'error'), array_keys($incident)) || array_diff(array_keys($incident), array('start_seconds', 'duration_seconds', 'error', 'component'))) {
				throw new InvalidArgumentException('Invalid incident fields.');
			}
			self::integer($incident['start_seconds'], 0, 1073741824, 'incident start');
			self::integer($incident['duration_seconds'], 1, 1073741824, 'incident duration');
			if (!in_array($incident['error'], array('server_error', 'rate_limit_exceeded', 'timeout', 'invalid_request_error', 'empty_response'), true) || (isset($incident['component']) && !is_string($incident['component']))) {
				throw new InvalidArgumentException('Unsupported incident error or component.');
			}
		}
		if (1 !== $d['schema_version'] || !is_int($d['seed']) || $d['seed'] < 0) {
			throw new InvalidArgumentException('Unsupported schema version or seed.');
		}
		foreach (array('templates', 'schedules', 'posts_per_schedule', 'authors', 'topics_per_author', 'article_words') as $key) {
			self::integer($d['workload'][$key], 1, 100000, 'workload.' . $key);
		}
		self::integer($d['workload']['arrival']['bursts'], 1, 100000, 'bursts');
		self::integer($d['workload']['arrival']['every_seconds'], 1, 86400, 'every_seconds');
		foreach ($d['limits'] as $key => $value) {
			self::integer($value, 1, 1073741824, 'limits.' . $key);
		}
		foreach ($d['measurement'] as $key => $value) {
			self::integer($value, 'sample_seconds' === $key ? 1 : 0, 86400, 'measurement.' . $key);
		}
		foreach (array('cron_tick_seconds' => 86400, 'max_trigger_processes' => 32) as $key => $max) {
			self::integer($d['execution'][$key], 1, $max, 'execution.' . $key);
		}
		self::integer($d['traffic']['max_in_flight'], 1, 128, 'max_in_flight');
		self::integer($d['traffic']['timeout_seconds'], 1, 120, 'timeout_seconds');
		self::number($d['traffic']['requests_per_second'], 0, 1000, 'requests_per_second');
		foreach ($d['ai']['failures'] as $key => $probability) {
			self::number($probability, 0, 1, $key);
		}
		if (array_sum($d['ai']['failures']) > 1) {
			throw new InvalidArgumentException('Failure probabilities must sum to at most one.');
		}
		self::number($d['ai']['latency']['slow_probability'], 0, 1, 'slow_probability');
		foreach (array('fast_ms', 'slow_ms') as $key) {
			$range = $d['ai']['latency'][$key];
			if (!is_array($range) || array_keys($range) !== array(0, 1)) {
				throw new InvalidArgumentException('Latency ranges require two integers.');
			}
			self::integer($range[0], 0, 300000, $key);
			self::integer($range[1], $range[0], 300000, $key);
		}
		self::integer($d['ai']['embedding_dimensions'], 1, 4096, 'embedding_dimensions');
		self::integer($d['ai']['http']['timeout_seconds'], 1, 120, 'ai.http.timeout_seconds');
		self::integer($d['ai']['http']['status'], 100, 599, 'ai.http.status');
		if (!is_bool($d['ai']['http']['malformed'])) {
			throw new InvalidArgumentException('ai.http.malformed must be boolean.');
		}
		foreach ($d['thresholds'] as $key => $value) {
			self::number($value, 0, 'http_error_fraction' === $key ? 1 : 1000000, $key);
		}
		$enums = array(
			'runner' => array('ci', 'local'),
			'workload.path' => array('template_schedule', 'author_posts', 'bulk', 'mixed'),
			'workload.arrival.mode' => array('burst', 'even'),
			'workload.post_profile' => array('standard', 'light', 'heavy'),
			'workload.post_status' => array('private', 'draft'),
			'execution.mode' => array('controlled', 'web_cron', 'traffic_cron', 'external_cron'),
			'execution.backend' => array('site_default', 'wp_cron', 'action_scheduler'),
			'ai.transport' => array('in_process', 'http'),
			'ai.latency.distribution' => array('weighted', 'fixed'),
			'traffic.cache_profile' => array('unknown', 'cached_verified', 'uncached_verified'),
			'cleanup.on_success' => array('delete_owned_data', 'retain'),
			'cleanup.on_failure' => array('retain'),
		);
		foreach ($enums as $path => $allowed) {
			$value = $d;
			foreach (explode('.', $path) as $key) {
				$value = $value[$key];
			}
			if (!in_array($value, $allowed, true)) {
				throw new InvalidArgumentException('Unsupported value for ' . $path);
			}
		}
		if ('http' === $d['ai']['transport']) {
			$url = wp_parse_url($d['ai']['http']['url']);
			if (!is_array($url) || 'http' !== ($url['scheme'] ?? '') || !in_array($url['host'] ?? '', array('127.0.0.1', 'localhost', '::1'), true) || empty($url['port'])) {
				throw new InvalidArgumentException('HTTP Bench transport requires an explicit loopback URL and port.');
			}
		}
		if (true !== $d['execution']['preserve_site_limits']) {
			throw new InvalidArgumentException('Implicit modification of site limits is forbidden.');
		}
		if ($self->total_posts() > $d['limits']['max_posts']) {
			throw new InvalidArgumentException('Workload exceeds max_posts.');
		}
		if ('burst' === $d['workload']['arrival']['mode'] && ($d['workload']['arrival']['bursts'] - 1) * $d['workload']['arrival']['every_seconds'] >= $d['limits']['arrival_seconds']) {
			throw new InvalidArgumentException('An arrival falls outside the arrival window.');
		}
		return $self;
	}

	private static function validate_keys(array $input, array $shape, string $path = ''): void {
		foreach ($input as $key => $value) {
			if (!array_key_exists($key, $shape)) {
				throw new InvalidArgumentException('Unknown scenario field: ' . $path . $key);
			}
			if (is_array($shape[$key]) && !empty($shape[$key]) && !is_int(array_key_first($shape[$key]))) {
				if (!is_array($value)) {
					throw new InvalidArgumentException('Expected object: ' . $path . $key);
				}
				self::validate_keys($value, $shape[$key], $path . $key . '.');
			}
		}
	}

	private static function integer($value, int $min, int $max, string $key): void {
		if (!is_int($value) || $value < $min || $value > $max) {
			throw new InvalidArgumentException('Invalid integer: ' . $key);
		}
	}

	private static function number($value, float $min, float $max, string $key): void {
		if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < $min || $value > $max) {
			throw new InvalidArgumentException('Invalid number: ' . $key);
		}
	}

	private static function merge(array $base, array $overrides): array {
		foreach ($overrides as $key => $value) {
			$base[$key] = is_array($value) && isset($base[$key]) && is_array($base[$key]) && !empty($value) && !is_int(array_key_first($value))
				? self::merge($base[$key], $value) : $value;
		}
		return $base;
	}

	public function total_posts(): int {
		$w = $this->data['workload'];
		$bulk = $w['schedules'] * $w['posts_per_schedule'];
		$author = $w['authors'] * $w['topics_per_author'];
		$count = 'author_posts' === $w['path'] ? $author : ('mixed' === $w['path'] ? $bulk + $author : $bulk);
		return $count * $w['arrival']['bursts'];
	}

	public function arrival_offsets(): array {
		$a = $this->data['workload']['arrival'];
		return array_map(static fn($i) => $i * $a['every_seconds'], range(0, $a['bursts'] - 1));
	}

	public function to_array(): array {
		return $this->data;
	}

	public function hash(): string {
		return hash('sha256', wp_json_encode($this->data));
	}
}

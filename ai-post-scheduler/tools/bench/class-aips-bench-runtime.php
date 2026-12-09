<?php
/** Request-scoped activation. Missing/expired ownership retains a blocking provider. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Runtime {
	private static ?self $development_runtime = null;
	private ?string $run_id = null;
	private ?AIPS_Bench_Provider $provider = null;
	private string $identity = '';
	private ?string $request_id = null;
	private bool $worker_registered = false;
	private AIPS_Bench_Run_Store $store;

	public function __construct() {
		$this->store = new AIPS_Bench_Run_Store();
	}

	/** Called before AIPS init by the explicitly installed development MU loader. */
	public static function boot_development_site(): ?self {
		if (!class_exists('AIPS_AI_Provider_Factory')) { return null; }
		if (self::$development_runtime && null !== self::$development_runtime->run_id) {
			return self::$development_runtime;
		}
		$runtime = new self();
		$id = $runtime->store->active_id();
		$runtime->activate($id ?? '00000000-0000-0000-0000-000000000000');
		self::$development_runtime = $runtime;
		if (null === $id) { return $runtime; }
		$state = $runtime->store->read($id);
		if (wp_doing_cron() && 'cleaned' !== $state['phase']) {
			$runtime->register_worker();
		}
		$provider = $runtime->resolve(null);
		if ('cli' !== PHP_SAPI && $provider instanceof AIPS_Bench_Provider) {
			$runtime->store->mutate($id, static function ($current) use ($id) {
				$current['last_boot_run_id'] = $id;
				$current['last_web_boot_at'] = microtime(true);
				$current['web_sapi'] = PHP_SAPI;
				$current['web_php_version'] = PHP_VERSION;
				$current['web_document_root'] = wp_normalize_path($_SERVER['DOCUMENT_ROOT'] ?? ABSPATH);
				$current['web_memory_limit'] = ini_get('memory_limit');
				return $current;
			});
		}
		return $runtime;
	}

	public function activate(string $run_id): void {
		$this->deactivate();
		$this->run_id = $run_id;
		$this->request_id = wp_generate_uuid4();
		add_filter('aips_ai_provider_override', array($this, 'resolve'), PHP_INT_MAX);
		add_action('aips_generation_context_started', array($this, 'begin_context'));
		add_filter('aips_post_insert_data', array($this, 'tag_post'), 10, 2);
		add_filter('pre_http_request', array($this, 'guard_http'), PHP_INT_MAX, 3);
		add_filter('http_request_args', array($this, 'disable_http_redirects'), PHP_INT_MAX, 2);
		add_filter('pre_wp_mail', array($this, 'suppress_mail'), PHP_INT_MAX, 2);
		// Keep the request marked busy through history writes and all completion
		// listeners, not just until aips_post_generated fires inside the pipeline.
		register_shutdown_function(function () { $this->finish_context(); });
		AIPS_AI_Provider_Factory::reset_cache();
	}

	public function begin_context(AIPS_Generation_Context $context): void {
		$state = $this->store->read($this->run_id);
		$owned_templates = array();
		foreach ($state['intents'] as $intent) {
			if ('template' === $intent['kind'] && $intent['id']) {
				$owned_templates[] = (int) $intent['id'];
			}
		}
		$trigger = method_exists($context, 'get_trigger_context') ? (array) $context->get_trigger_context() : array();
		$owned_topics = array();
		foreach ($state['intents'] as $intent) {
			if ('topic' === $intent['kind'] && $intent['id']) {
				$owned_topics[] = (int) $intent['id'];
			}
		}
		$is_template = $context instanceof AIPS_Template_Context && in_array((int) $context->get_id(), $owned_templates, true) && !empty($trigger['schedule_slot']);
		$is_topic = class_exists('AIPS_Topic_Context') && $context instanceof AIPS_Topic_Context && in_array((int) $context->get_id(), $owned_topics, true) && ($trigger['bench_run_id'] ?? '') === $this->run_id;
		if (!$is_template && !$is_topic) {
			throw new RuntimeException('Bench refused generation without an owned scheduled work identity: ' . wp_json_encode(array('type' => $context->get_type(), 'context_id' => $context->get_id(), 'owned_template_ids' => $owned_templates, 'trigger' => $trigger)));
		}
		$provider = $this->resolve(null);
		if (!$provider instanceof AIPS_Bench_Provider) {
			throw new RuntimeException('Bench run is blocked.');
		}
		$this->identity = $is_template ? $this->run_id . ':' . $trigger['schedule_slot'] : $this->run_id . ':topic:' . (int) $context->get_id();
		$this->register_worker();
		$this->store->mutate($this->run_id, function ($current) {
			$current['workers'][$this->request_id]['identity'] = $this->identity;
			$current['generation_sapis'][PHP_SAPI] = true;
			return $current;
		});
		$stable_identity = $state['logical_identities'][$this->identity] ?? $this->identity;
		$provider->set_identity($this->identity, $stable_identity);
	}

	private function register_worker(): void {
		if ($this->worker_registered) { return; }
		$this->store->mutate($this->run_id, function ($state) {
			$state['workers'][$this->request_id] = array('pid' => getmypid(), 'sapi' => PHP_SAPI, 'started_at' => AIPS_DateTime::now()->timestamp(), 'identity' => $this->identity);
			return $state;
		});
		$this->worker_registered = true;
	}

	public function finish_context(): void {
		if ($this->worker_registered && $this->run_id && $this->request_id) {
			$this->store->mutate($this->run_id, function ($state) { unset($state['workers'][$this->request_id]); return $state; });
			$this->worker_registered = false;
		}
		$this->identity = '';
		if ($this->provider) { $this->provider->set_identity(''); }
	}

	public function tag_post(array $data, $context): array {
		if ('' === $this->identity) {
			throw new RuntimeException('Bench cannot persist an unowned post.');
		}
		$data['meta_input']['_aips_bench_run'] = $this->run_id;
		$data['meta_input']['_aips_bench_identity'] = $this->identity;
		return $data;
	}

	/** Only same-site requests are permitted; no provider or asset fallback may escape. */
	public function guard_http($previous, array $args, string $url) {
		$site = wp_parse_url(home_url());
		$target = wp_parse_url($url);
		$state = $this->store->read($this->run_id);
		$owned = wp_parse_url($state['scenario']['ai']['http']['url'] ?? '');
		$site_port = $site['port'] ?? ('https' === ($site['scheme'] ?? '') ? 443 : 80);
		$target_port = $target['port'] ?? ('https' === ($target['scheme'] ?? '') ? 443 : 80);
		$owned_fixture = is_array($owned) && strtolower($target['host'] ?? '') === strtolower($owned['host'] ?? '') && (int) $target_port === (int) ($owned['port'] ?? 0) && ($target['scheme'] ?? '') === ($owned['scheme'] ?? '');
		if (is_array($target) && in_array($target['scheme'] ?? '', array('http', 'https'), true)
			&& ($owned_fixture || (strtolower($target['host'] ?? '') === strtolower($site['host'] ?? '') && $site_port === $target_port)) && empty($target['user']) && empty($target['pass'])) {
			return $previous;
		}
		return new WP_Error('aips_bench_external_http_blocked', 'External HTTP is blocked while AIPS Bench owns this development site.');
	}

	public function disable_http_redirects(array $args, string $url): array {
		$args['redirection'] = 0;
		return $args;
	}

	/** Benchmark faults may exercise notifications, but never deliver messages. */
	public function suppress_mail($previous, array $attributes): bool {
		return false;
	}

	public function resolve($original): AIPS_AI_Provider_Interface {
		try {
			$state = $this->store->read($this->run_id);
			$now = AIPS_DateTime::now()->timestamp();
			$allowed_environment = 'ci' === $state['scenario']['runner'] && defined('WP_TESTS_DIR')
				|| (defined('AIPS_BENCH_ENABLED') && true === AIPS_BENCH_ENABLED && in_array(wp_get_environment_type(), array('local', 'development'), true));
			$valid = $allowed_environment && $this->store->active_id() === $this->run_id
				&& $state['blog_id'] === get_current_blog_id() && hash_equals($state['site'], hash('sha256', home_url()))
				&& $state['expires_at'] > $now && !$state['stop_requested'] && !in_array($state['phase'], array('cleaned', 'failed', 'aborted'), true);
			if (!$valid) {
				return new AIPS_Bench_Blocked_Provider();
			}
			if (!$this->provider) {
				$sleeper = 'ci' === $state['scenario']['runner'] ? static function ($ms) {} : null;
				$started_at = $state['load_started_at'] ?? $state['created_at'];
				$guard = function ($event) {
					$this->store->mutate($this->run_id, function ($current) use ($event) {
						$now = AIPS_DateTime::now()->timestamp();
						$attempts = (int) ($current['provider_attempts'] ?? 0);
						$heartbeat_expired = 'local' === $current['scenario']['runner'] && $now - $current['heartbeat_at'] > 90;
						if ($current['stop_requested'] || $current['expires_at'] <= $now || $heartbeat_expired || $this->store->active_id() !== $this->run_id || $attempts >= $current['scenario']['limits']['max_provider_attempts']) {
							throw new RuntimeException('invalid_request_error: Bench stopped, expired, or exceeded its provider attempt ceiling.');
						}
						$current['provider_attempts'] = $attempts + 1;
						return $current;
					});
				};
				$observer = function ($event) use ($guard) {
					$guard($event);
					$this->store->mutate($this->run_id, function ($current) use ($event) {
						$current['last_provider_event'] = array(
							'component' => $event['component'] ?? '',
							'attempt' => (int) ($event['attempt'] ?? 0),
							'error' => $event['error'] ?? '',
							'latency_ms' => (int) ($event['latency_ms'] ?? 0),
							'http_status' => (int) ($event['http_status'] ?? 0),
						);
						return $current;
					});
				};
				$this->provider = new AIPS_Bench_Provider(AIPS_Bench_Scenario::from_array($state['scenario']), $sleeper, $observer, static fn() => microtime(true) - $started_at);
			}
			return $this->provider;
		} catch (Throwable $error) {
			return new AIPS_Bench_Blocked_Provider();
		}
	}

	public function deactivate(): void {
		$this->finish_context();
		remove_filter('aips_ai_provider_override', array($this, 'resolve'), PHP_INT_MAX);
		remove_action('aips_generation_context_started', array($this, 'begin_context'));
		remove_filter('aips_post_insert_data', array($this, 'tag_post'), 10);
		remove_filter('pre_http_request', array($this, 'guard_http'), PHP_INT_MAX);
		remove_filter('http_request_args', array($this, 'disable_http_redirects'), PHP_INT_MAX);
		remove_filter('pre_wp_mail', array($this, 'suppress_mail'), PHP_INT_MAX);
		AIPS_AI_Provider_Factory::reset_cache();
		$this->provider = null;
		$this->run_id = null;
		$this->request_id = null;
		$this->identity = '';
	}
}

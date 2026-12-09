<?php
/** Local environment validation before any run lease, fixture or MU-loader mutation. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Local_Runner {
	private string $artifact_root;

	public function __construct(?string $artifact_root = null) {
		$this->artifact_root = $artifact_root ?? (defined('AIPS_BENCH_ARTIFACT_DIR') ? AIPS_BENCH_ARTIFACT_DIR : dirname(__DIR__, 3) . '/.artifacts/aips-bench');
	}

	public function preflight(AIPS_Bench_Scenario $scenario): array {
		if (!defined('AIPS_BENCH_ENABLED') || true !== AIPS_BENCH_ENABLED || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
			throw new RuntimeException('Bench requires AIPS_BENCH_ENABLED=true on a dedicated local/development WordPress site.');
		}
		if ('local' !== $scenario->to_array()['runner'] || !function_exists('proc_open')) {
			throw new RuntimeException('Local Bench requires a local scenario and PHP proc_open support.');
		}
		if ((new AIPS_Bench_Run_Store())->active_id()) {
			throw new RuntimeException('An existing run owns this site; inspect or clean it before starting another.');
		}
		if ((new AIPS_Schedule_Repository())->get_all(true) || AIPS_Container::get_instance()->get_job_repository()->get_open_jobs()) {
			throw new RuntimeException('Use an isolated site without unrelated active AIPS schedules or jobs.');
		}
		$d = $scenario->to_array();
		if (is_multisite() || !in_array($d['workload']['path'], array('template_schedule', 'author_posts', 'bulk', 'mixed'), true) || 1 !== $d['workload']['arrival']['bursts'] || 'web_cron' !== $d['execution']['mode']) {
			throw new RuntimeException('This local adapter currently supports one template-schedule, author-post, bulk, or mixed burst through web cron on a single site.');
		}
		$host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
		if (!in_array($host, array('localhost', '127.0.0.1', '[::1]', '::1'), true)) {
			throw new RuntimeException('Live Bench is restricted to an explicit loopback WordPress URL.');
		}
		$this->assert_private_path($this->artifact_root);
		$backend = AIPS_Cron_Backend_Resolver::resolve()->get_backend_name();
		if ('site_default' !== $d['execution']['backend'] && str_replace('-', '_', $backend) !== $d['execution']['backend']) {
			throw new RuntimeException('Requested cron backend is unavailable; Bench will not replace the site backend.');
		}
		return array('environment' => wp_get_environment_type(), 'backend' => $backend, 'php_sapi' => PHP_SAPI, 'mode' => $d['execution']['mode'], 'website_capacity' => 'not_measured', 'discovery_policy' => 'owned_initial_kick_then_native_site_events');
	}

	/** Preflight is read-only and precedes the exclusive lease and every fixture write. */
	public function run(AIPS_Bench_Scenario $scenario): array {
		$environment = $this->preflight($scenario);
		$store = new AIPS_Bench_Run_Store();
		$id = $store->create($scenario);
		$runtime = new AIPS_Bench_Runtime();
		$http_server = null;
		try {
			if (!wp_mkdir_p($this->artifact_root)) {
				throw new RuntimeException('Cannot create private Bench artifact root.');
			}
			$this->assert_private_path($this->artifact_root);
			$directory = rtrim($this->artifact_root, '/\\') . '/' . $id;
			if (!mkdir($directory, 0700)) {
				throw new RuntimeException('Run artifact directory already exists or is not writable.');
			}
			$store->mutate($id, static function ($state) use ($directory, $environment) {
				$state['artifact_dir'] = $directory;
				$state['environment'] = $environment;
				return $state;
			});
			$http_fixture = null;
			if ('http' === $scenario->to_array()['ai']['transport']) {
				$store->transition($id, 'http_starting');
				$http_server = new AIPS_Bench_Http_Server();
				$latency = $scenario->to_array()['ai']['latency'];
				$http_server->start((int) wp_parse_url($scenario->to_array()['ai']['http']['url'], PHP_URL_PORT), array('delay_ms' => (int) floor(($latency['fast_ms'][0] + $latency['fast_ms'][1]) / 2), 'status' => $scenario->to_array()['ai']['http']['status'], 'malformed' => $scenario->to_array()['ai']['http']['malformed'], 'body' => array('text' => 'AIPS Bench HTTP fixture')));
				$http_fixture = array('url' => $http_server->url(), 'owned' => true, 'started_at' => microtime(true));
				$environment['http_fixture'] = $http_fixture;
				$store->transition($id, 'http_ready');
			}
			$this->write_json($id, 'effective-scenario.json', $scenario->to_array());
			$this->write_json($id, 'manifest.json', array('schema_version' => 1, 'run_id' => $id, 'environment' => $environment, 'wordpress_version' => get_bloginfo('version'), 'controller_php_version' => PHP_VERSION, 'scenario_hash' => $scenario->hash(), 'created_at' => AIPS_DateTime::now()->timestamp()));
			$store->mutate($id, static function ($state) use ($environment) { $state['environment'] = $environment; return $state; });
			(new AIPS_Bench_Fixture_Manager())->seed($id, $scenario);
			(new AIPS_Bench_Loader())->ensure($id);
			$runtime->activate($id);
			$result = $this->execute($id, $scenario);
			$store->mutate($id, static function ($state) use ($result) { $state['summary'] = $result; return $state; });
			$this->write_json($id, 'summary.json', $result);
			if ('pass' === $result['verdict'] && 'delete_owned_data' === $scenario->to_array()['cleanup']['on_success']) {
				$cleanup = (new AIPS_Bench_Fixture_Manager())->cleanup($id);
				(new AIPS_Bench_Loader())->remove($id);
				$this->write_json($id, 'cleanup.json', $cleanup);
			}
			return $result;
		} catch (Throwable $error) {
			$store->mutate($id, static function ($state) use ($error) {
				$state['stop_requested'] = true;
				$state['phase'] = 'failed';
				$state['infrastructure_error'] = $error->getMessage();
				return $state;
			});
			$result = array('run_id' => $id, 'verdict' => 'aborted', 'exit_code' => 4, 'infrastructure_error' => $error->getMessage(), 'retained' => true);
			if (!empty($store->read($id)['artifact_dir'])) {
				$this->write_json($id, 'summary.json', $result);
			}
			return $result;
		} finally {
			$runtime->deactivate();
			if ($http_server) {
				$http_server->stop();
			}
		}
	}

	public function execute(string $run_id, AIPS_Bench_Scenario $scenario): array {
		$store = new AIPS_Bench_Run_Store();
		$store->transition($run_id, 'arming');
		$this->trigger_cron();
		$handshake_deadline = microtime(true) + 15;
		do {
			$state = $store->read($run_id);
			if (($state['last_boot_run_id'] ?? '') === $run_id && !empty($state['last_web_boot_at'])) {
				break;
			}
			usleep(100000);
		} while (microtime(true) < $handshake_deadline);
		if (($state['last_boot_run_id'] ?? '') !== $run_id || empty($state['last_web_boot_at'])) {
			throw new RuntimeException('Cross-request mock readiness handshake failed; no generation work was admitted. Inspect the private run artifacts and local web log.');
		}

		$d = $scenario->to_array();
		$fixtures = (new AIPS_Bench_Fixture_Manager())->owned($run_id);
		$repository = new AIPS_Schedule_Repository();
		$started = microtime(true);
		$phase_clock = new AIPS_Bench_Phase_Clock($d['measurement'], $started);
		$traffic = null;
		$traffic_observer = null;
		$traffic_totals = array('sent' => 0, 'completed' => 0, 'errors' => 0);
		$resources = new AIPS_Bench_Resource_Collector();
		if ($d['traffic']['requests_per_second'] > 0) {
			$traffic_observer = new AIPS_Bench_Observer($store->read($run_id)['artifact_dir'], $d['limits']['max_artifact_bytes']);
			$traffic = new AIPS_Bench_Traffic_Driver(null, $traffic_observer);
			foreach (array('warmup_seconds', 'baseline_seconds') as $window) {
				if ($d['measurement'][$window] > 0) {
					$this->run_traffic_window($traffic, $d['traffic'], $run_id, $d['measurement'][$window], $traffic_totals);
				}
			}
		}
		$due = AIPS_DateTime::now()->timestamp();
		$identities = array();
		$logical = array();
		$events = array();
		if (in_array($d['workload']['path'], array('bulk', 'mixed'), true)) {
			$count = max(1, (int) $d['workload']['schedules'] * (int) $d['workload']['posts_per_schedule']);
			for ($i = 0; $i < $count; $i++) {
				$identity = $run_id . ':bulk:0:item:' . $i;
				$identities[] = $identity;
				$logical[$identity] = 'bulk:0:item:' . $i;
			}
			$events[] = array('hook' => 'aips_bench_process_bulk', 'timestamp' => $due, 'args' => array($run_id));
		}
		if (in_array($d['workload']['path'], array('author_posts', 'mixed'), true)) {
			foreach ($fixtures['topics'] as $index => $topic_id) {
				$identity = $run_id . ':topic:' . (int) $topic_id;
				$identities[] = $identity;
				$logical[$identity] = 'author:' . floor($index / max(1, $d['workload']['topics_per_author'])) . ':topic:' . ($index % max(1, $d['workload']['topics_per_author']));
			}
			foreach ($fixtures['authors'] as $author_id) {
				$events[] = array('hook' => 'aips_process_author_post_slice', 'timestamp' => $due, 'args' => array((int) $author_id, $run_id, array('bench_run_id' => $run_id)));
			}
		} else {
			foreach ($fixtures['schedules'] as $index => $schedule_id) {
				for ($i = 0; $i < $d['workload']['posts_per_schedule']; $i++) {
					$identity = $run_id . ':' . $schedule_id . ':' . $due . ':' . $i;
					$identities[] = $identity;
					$logical[$identity] = 'schedule:' . $index . ':burst:0:item:' . $i;
				}
			}
			$events[] = array('hook' => 'aips_generate_scheduled_posts', 'timestamp' => $due, 'args' => array($run_id));
		}
		$store->mutate($run_id, static function ($state) use ($identities, $logical, $started, $events) {
			$state['expected_identities'] = $identities;
			$state['logical_identities'] = $logical;
			$state['load_started_at'] = $started;
			$state['owned_events'] = array_merge((array) ($state['owned_events'] ?? array()), $events);
			return $state;
		});
		foreach ($fixtures['schedules'] as $schedule_id) {
			$repository->update($schedule_id, array('is_active' => 1, 'next_run' => $due));
		}
		foreach ($events as $event) {
			if (!(new AIPS_Cron_Manager())->schedule_single($event['hook'], $event['timestamp'], $event['args'])) {
				throw new RuntimeException('Failed to schedule the explicitly recorded initial generation kick.');
			}
		}
		$store->transition($run_id, 'load');
		$last_trigger = 0;
		$last_heartbeat = 0;
		$reason = 'drain_timeout';
		$correctness = (new AIPS_Bench_Verifier())->verify($run_id);
		while (true) {
			$now = microtime(true);
			$elapsed = $now - $started;
			$state = $store->read($run_id);
			if ($state['stop_requested']) { $reason = 'manual_stop'; break; }
			if ($now - $last_heartbeat >= 5) {
				$store->mutate($run_id, static function ($current) { $current['heartbeat_at'] = AIPS_DateTime::now()->timestamp(); return $current; });
				$resources->sample($phase_clock->phase($now, 'drain' === ($state['phase'] ?? '')));
				$last_heartbeat = $now;
			}
			if ($now - $last_trigger >= $d['execution']['cron_tick_seconds']) {
				$this->trigger_cron();
				$last_trigger = $now;
			}
			if ($traffic && $elapsed < $d['limits']['arrival_seconds']) {
				$traffic_result = $traffic->run($d['traffic'], $run_id, 1);
				foreach (array('sent', 'completed', 'errors') as $metric) {
					$traffic_totals[$metric] += (int) ($traffic_result[$metric] ?? 0);
				}
			}
			$correctness = (new AIPS_Bench_Verifier())->verify($run_id);
			if ($elapsed >= $d['limits']['arrival_seconds'] && 'pass' === $correctness['verdict'] && empty($store->read($run_id)['workers'])) {
				$reason = 'complete';
				break;
			}
			if ($elapsed >= $d['limits']['max_total_seconds']) { $reason = 'max_duration'; break; }
			if ($elapsed >= $d['limits']['arrival_seconds'] + $d['limits']['drain_seconds']) { break; }
			if ($elapsed >= $d['limits']['arrival_seconds'] && 'drain' !== $state['phase']) {
				$store->transition($run_id, 'drain');
			}
			usleep(250000);
		}
		if ($traffic && $d['measurement']['cooldown_seconds'] > 0) {
			$this->run_traffic_window($traffic, $d['traffic'], $run_id, $d['measurement']['cooldown_seconds'], $traffic_totals);
		}
		$passed = 'complete' === $reason;
		$store->transition($run_id, $passed ? 'verified' : 'aborted');
		return array(
			'run_id' => $run_id, 'verdict' => $passed ? 'pass' : ('manual_stop' === $reason ? 'aborted' : 'fail'),
			'exit_code' => $passed ? 0 : ('manual_stop' === $reason ? 3 : 1),
			'evidence_class' => 'local_functional_web_cron', 'stop_reason' => $reason,
			'correctness' => $correctness, 'duration_seconds' => microtime(true) - $started,
			'generation_sapis' => array_keys($store->read($run_id)['generation_sapis'] ?? array()),
			'website_capacity' => $traffic_totals['completed'] > 0
				? array('verdict' => 'measured', 'traffic' => $traffic_totals, 'delivery_fraction' => $traffic_totals['sent'] ? $traffic_totals['completed'] / $traffic_totals['sent'] : 0, 'reason' => 'Traffic samples were delivered during the owned generation window; resource collectors remain optional.')
				: array('verdict' => 'unsupported', 'reason' => 'This scenario recorded no competing website traffic samples.'),
			'resources' => $resources->summary(),
			'phase_windows_requested' => $phase_clock->durations(),
			'traffic_metrics' => $traffic_observer ? $traffic_observer->sample($run_id) : array('evidence' => 'unavailable', 'events' => 0),
		);
	}

	private function run_traffic_window(AIPS_Bench_Traffic_Driver $traffic, array $configuration, string $run_id, int $seconds, array &$totals): void {
		$result = $traffic->run($configuration, $run_id, $seconds);
		foreach (array('sent', 'completed', 'errors') as $metric) {
			$totals[$metric] += (int) ($result[$metric] ?? 0);
		}
	}

	private function trigger_cron(): void {
		$result = wp_remote_post(site_url('/wp-cron.php'), array('blocking' => false, 'timeout' => 1, 'redirection' => 0));
		if (is_wp_error($result)) {
			throw new RuntimeException('Local cron HTTP dispatch failed: ' . $result->get_error_message());
		}
	}

	private function assert_private_path(string $path): void {
		$normalized = wp_normalize_path($path);
		if (!preg_match('~^(?:[A-Za-z]:/|/)~', $normalized) || preg_match('~(?:^|/)\.\.?(/|$)~', $normalized)) {
			throw new RuntimeException('Artifact root must be an absolute private filesystem path without dot segments.');
		}
		$ancestor = $normalized;
		while (!file_exists($ancestor) && dirname($ancestor) !== $ancestor) { $ancestor = dirname($ancestor); }
		$real = realpath($ancestor);
		$web = realpath(ABSPATH);
		if (false === $real || false === $web) { throw new RuntimeException('Cannot resolve artifact or WordPress root.'); }
		$real = strtolower(rtrim(wp_normalize_path($real), '/') . '/');
		$web = strtolower(rtrim(wp_normalize_path($web), '/') . '/');
		if (0 === strpos($real, $web)) {
			throw new RuntimeException('Bench artifacts cannot be written inside the WordPress document root.');
		}
	}

	private function write_json(string $run_id, string $name, array $value): void {
		$state = (new AIPS_Bench_Run_Store())->read($run_id);
		$data = wp_json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
		$used = 0;
		foreach (glob($state['artifact_dir'] . '/*') ?: array() as $file) { $used += is_file($file) ? filesize($file) : 0; }
		if (false === $data || $used + strlen($data) > $state['scenario']['limits']['max_artifact_bytes']) {
			throw new RuntimeException('Bench artifact budget exceeded or JSON encoding failed.');
		}
		if (file_put_contents($state['artifact_dir'] . '/' . $name, $data . "\n", LOCK_EX) !== strlen($data) + 1) {
			throw new RuntimeException('Cannot write private Bench artifact.');
		}
	}
}

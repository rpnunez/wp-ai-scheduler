<?php
/** Seeded open-arrival traffic adapter with bounded concurrency accounting. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Traffic_Driver {
	private $transport;
	private ?AIPS_Bench_Observer $observer;

	public function __construct(?callable $transport = null, ?AIPS_Bench_Observer $observer = null) {
		$this->transport = $transport ?: static function (string $url, int $timeout): array {
			$started = microtime(true);
			$response = wp_remote_get($url, array('timeout' => $timeout, 'redirection' => 0));
			return array('status' => is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response), 'duration_ms' => (microtime(true) - $started) * 1000, 'error' => is_wp_error($response) ? $response->get_error_code() : '');
		};
		$this->observer = $observer;
	}

	public function run(array $traffic, string $run_id, int $duration_seconds): array {
		$rps = max(0.0, (float) ($traffic['requests_per_second'] ?? 0));
		$max = max(1, (int) ($traffic['max_in_flight'] ?? 1));
		$timeout = max(1, (int) ($traffic['timeout_seconds'] ?? 10));
		$routes = array('frontend' => home_url('/'), 'admin' => admin_url('index.php'));
		$started = microtime(true);
		$next = $started;
		$sent = 0;
		$completed = 0;
		$errors = 0;
		$in_flight = 0;
		while (microtime(true) < $started + $duration_seconds) {
			if ($rps <= 0 || microtime(true) < $next || $in_flight >= $max) {
				usleep(10000);
				continue;
			}
			$route = 0 === ($sent % 10) ? 'admin' : 'frontend';
			$sent++;
			$in_flight++;
			$result = call_user_func($this->transport, $routes[$route], $timeout);
			$in_flight--;
			$completed++;
			if ((int) ($result['status'] ?? 0) < 200 || (int) ($result['status'] ?? 0) >= 400) { $errors++; }
			if ($this->observer) { $this->observer->record(array('kind' => 'http', 'route' => $route, 'status' => $result['status'] ?? 0, 'duration_ms' => $result['duration_ms'] ?? 0)); }
			$next = max($next + (1 / $rps), microtime(true));
		}
		return array('run_id' => $run_id, 'requested_rps' => $rps, 'sent' => $sent, 'completed' => $completed, 'errors' => $errors, 'achieved_rps' => $duration_seconds > 0 ? $completed / $duration_seconds : 0, 'delivery_fraction' => $sent ? $completed / $sent : 0, 'evidence' => $sent ? 'recorded' : 'unavailable');
	}
}

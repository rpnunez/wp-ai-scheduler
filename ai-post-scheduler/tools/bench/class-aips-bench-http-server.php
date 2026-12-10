<?php
/** Owns an external PHP fixture server for optional HTTP-backed Bench runs. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Http_Server {
	private AIPS_Bench_Process $process;
	private string $url = '';
	private $request;

	public function __construct(?AIPS_Bench_Process $process = null, ?callable $request = null) {
		$this->process = $process ?: new AIPS_Bench_Process();
		$this->request = $request ?: static function (string $url) {
			$context = stream_context_create(array('http' => array('method' => 'GET', 'timeout' => 2, 'ignore_errors' => true, 'follow_location' => 0)));
			$body = @file_get_contents($url, false, $context);
			$code = 0;
			foreach (($http_response_header ?? array()) as $header) {
				if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $match)) { $code = (int) $match[1]; break; }
			}
			return array('response' => array('code' => $code), 'body' => false === $body ? '' : $body);
		};
	}

	public function start(int $port, array $config = array(), string $host = '127.0.0.1'): string {
		if ($port < 1024 || $port > 65535 || !filter_var($host, FILTER_VALIDATE_IP)) {
			throw new InvalidArgumentException('Bench HTTP server requires a valid loopback host and user-space port.');
		}
		if ('127.0.0.1' !== $host && '::1' !== $host) {
			throw new InvalidArgumentException('Bench HTTP server is restricted to loopback.');
		}
		$router = __DIR__ . '/http/router.php';
		if (!is_file($router)) {
			throw new RuntimeException('Bench HTTP fixture router is missing.');
		}
		$this->url = 'http://' . $host . ':' . $port;
		$config_json = wp_json_encode($config);
		$previous_config = getenv('AIPS_BENCH_HTTP_CONFIG');
		putenv('AIPS_BENCH_HTTP_CONFIG=' . $config_json);
		try {
			$this->process->start(array(PHP_BINARY, '-S', $host . ':' . $port, $router), array('AIPS_BENCH_HTTP_CONFIG' => $config_json), false);
		} finally {
			putenv(false === $previous_config ? 'AIPS_BENCH_HTTP_CONFIG' : 'AIPS_BENCH_HTTP_CONFIG=' . $previous_config);
		}
		$deadline = microtime(true) + 5;
		do {
			if (!$this->process->is_running()) {
				throw new RuntimeException('Bench HTTP fixture server exited before readiness.');
			}
			$response = call_user_func($this->request, $this->url . '/health');
			$code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
			if (is_array($response) && isset($response['response']['code'])) { $code = (int) $response['response']['code']; }
			if (!is_wp_error($response) && 200 === $code) {
				return $this->url;
			}
			usleep(50000);
		} while (microtime(true) < $deadline);
		$this->stop();
		throw new RuntimeException('Bench HTTP fixture server failed its readiness check.');
	}

	public function stop(): array {
		if (!$this->process->is_running()) {
			return array('exit_code' => null, 'stdout' => '', 'stderr' => '');
		}
		$this->process->terminate();
		return $this->process->finish(5);
	}

	public function url(): string { return $this->url; }
}

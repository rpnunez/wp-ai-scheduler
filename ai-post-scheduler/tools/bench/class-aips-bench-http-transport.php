<?php
/** Optional local HTTP fixture transport; callers inject the owned mock endpoint. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Http_Transport {
	private $request;

	public function __construct(?callable $request = null) {
		$this->request = $request ?: static function (string $url, array $body, int $timeout) {
			return wp_remote_post($url, array('timeout' => $timeout, 'redirection' => 0, 'headers' => array('Content-Type' => 'application/json'), 'body' => wp_json_encode($body)));
		};
	}

	public function request(string $url, array $body, int $timeout): array {
		$started = microtime(true);
		$response = call_user_func($this->request, $url, $body, $timeout);
		$duration = (microtime(true) - $started) * 1000;
		if (is_wp_error($response)) {
			$error_code = $response->get_error_code();
			$error = $response->get_error_message();
			if ('http_request_failed' === $error_code && preg_match('/timed?\s*out|timeout/i', $error)) {
				$error_code = 'timeout';
			}
			return array('ok' => false, 'status' => 0, 'duration_ms' => $duration, 'error_code' => $error_code, 'error' => $error);
		}
		$status = (int) wp_remote_retrieve_response_code($response);
		$raw = wp_remote_retrieve_body($response);
		if ($status < 200 || $status >= 300) {
			return array('ok' => false, 'status' => $status, 'duration_ms' => $duration, 'error_code' => $status >= 500 ? 'server_error' : 'rate_limit_exceeded', 'error' => 'HTTP fixture returned a non-success response.');
		}
		$data = json_decode($raw, true);
		if (!is_array($data)) {
			return array('ok' => false, 'status' => $status, 'duration_ms' => $duration, 'error_code' => 'empty_response', 'error' => 'HTTP fixture returned malformed JSON.');
		}
		return array('ok' => true, 'status' => $status, 'duration_ms' => $duration, 'error_code' => '', 'data' => $data);
	}
}

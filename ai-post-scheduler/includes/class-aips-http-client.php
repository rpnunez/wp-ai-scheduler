<?php
/**
 * Dedicated HTTP Client Helper
 *
 * Wraps WordPress HTTP API calls with explicit timeouts, selective retries
 * for idempotent requests, exponential backoff with full jitter, and
 * Retry-After header support.
 *
 * @package AI_Post_Scheduler
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Http_Client
 */
class AIPS_Http_Client {

	/**
	 * HTTP status codes that are safe to retry on transient failures.
	 *
	 * @var int[]
	 */
	const RETRYABLE_STATUSES = array(429, 500, 502, 503, 504);

	/**
	 * HTTP methods considered idempotent for automatic retries.
	 *
	 * @var string[]
	 */
	const IDEMPOTENT_METHODS = array('GET', 'HEAD');

	/**
	 * Default request timeout in seconds.
	 *
	 * @var int
	 */
	const DEFAULT_TIMEOUT = 15;

	/**
	 * Perform an HTTP GET request with retry support.
	 *
	 * @param string $url           Target URL.
	 * @param array  $args          WordPress HTTP API arguments.
	 * @param array  $retry_options Retry configuration overrides.
	 * @return array|WP_Error WordPress HTTP response array or WP_Error.
	 */
	public static function get($url, $args = array(), $retry_options = array()) {
		$args['method'] = 'GET';
		return self::request($url, $args, $retry_options);
	}

	/**
	 * Perform an HTTP HEAD request with retry support.
	 *
	 * @param string $url           Target URL.
	 * @param array  $args          WordPress HTTP API arguments.
	 * @param array  $retry_options Retry configuration overrides.
	 * @return array|WP_Error WordPress HTTP response array or WP_Error.
	 */
	public static function head($url, $args = array(), $retry_options = array()) {
		$args['method'] = 'HEAD';
		return self::request($url, $args, $retry_options);
	}

	/**
	 * Execute an HTTP request with explicit timeout and selective retry logic.
	 *
	 * @param string $url           Target URL.
	 * @param array  $args          WordPress HTTP API arguments.
	 * @param array  $retry_options {
	 *     Optional retry configuration.
	 *
	 *     @type int      $max_attempts Maximum attempts (default: 3).
	 *     @type float    $base_delay   Base delay in seconds for backoff (default: 0.5).
	 *     @type float    $max_delay    Maximum delay in seconds (default: 30.0).
	 *     @type bool     $safe         Use wp_safe_remote_request (default: true).
	 *     @type callable $sleep_fn     Optional sleep callback for testing.
	 * }
	 * @return array|WP_Error WordPress HTTP response array or WP_Error.
	 */
	public static function request($url, $args = array(), $retry_options = array()) {
		if (!isset($args['timeout'])) {
			$args['timeout'] = self::DEFAULT_TIMEOUT;
		}

		$method       = isset($args['method']) ? strtoupper((string) $args['method']) : 'GET';
		$is_idempotent = in_array($method, self::IDEMPOTENT_METHODS, true);

		$max_attempts = isset($retry_options['max_attempts']) ? max(1, (int) $retry_options['max_attempts']) : 3;
		if (!$is_idempotent) {
			$max_attempts = 1;
		}

		$base_delay = isset($retry_options['base_delay']) ? (float) $retry_options['base_delay'] : 0.5;
		$max_delay  = isset($retry_options['max_delay']) ? (float) $retry_options['max_delay'] : 30.0;
		$use_safe   = isset($retry_options['safe']) ? (bool) $retry_options['safe'] : true;
		$sleep_fn   = isset($retry_options['sleep_fn']) && is_callable($retry_options['sleep_fn'])
			? $retry_options['sleep_fn']
			: 'sleep';

		$last_response = null;

		for ($attempt = 0; $attempt < $max_attempts; $attempt++) {
			$response = $use_safe
				? wp_safe_remote_request($url, $args)
				: wp_remote_request($url, $args);

			$last_response = $response;

			if (!self::should_retry($response)) {
				return $response;
			}

			if ($attempt === $max_attempts - 1) {
				break;
			}

			$delay = self::get_retry_delay($response, $attempt, $base_delay, $max_delay);
			if ($sleep_fn === 'sleep') {
				usleep((int) round(max(0.0, $delay) * 1000000));
			} else {
				$sleep_seconds = max(1, (int) ceil($delay));
				call_user_func($sleep_fn, $sleep_seconds);
			}
		}

		return $last_response;
	}

	/**
	 * Determine whether a response represents a transient, retryable failure.
	 *
	 * @param array|WP_Error $response WordPress HTTP response or WP_Error.
	 * @return bool
	 */
	public static function should_retry($response) {
		if (is_wp_error($response)) {
			return true;
		}

		$status_code = (int) wp_remote_retrieve_response_code($response);
		return in_array($status_code, self::RETRYABLE_STATUSES, true);
	}

	/**
	 * Calculate the delay before the next retry attempt.
	 *
	 * Respects Retry-After on 429/503 responses (capped at $max_delay),
	 * falling back to exponential backoff with full jitter.
	 *
	 * @param array|WP_Error $response   WordPress HTTP response or WP_Error.
	 * @param int            $attempt    Zero-based attempt index.
	 * @param float          $base_delay Base delay in seconds.
	 * @param float          $max_delay  Maximum delay in seconds.
	 * @return float Delay in seconds.
	 */
	public static function get_retry_delay($response, $attempt, $base_delay = 0.5, $max_delay = 30.0) {
		if (!is_wp_error($response)) {
			$status_code = (int) wp_remote_retrieve_response_code($response);
			if ($status_code === 429 || $status_code === 503) {
				$retry_after = wp_remote_retrieve_header($response, 'retry-after');
				if (is_string($retry_after) && $retry_after !== '' && is_numeric($retry_after)) {
					return min((float) $retry_after, $max_delay);
				}
			}
		}

		$cap = min($max_delay, $base_delay * pow(2, $attempt));
		return (mt_rand() / mt_getrandmax()) * $cap;
	}
}

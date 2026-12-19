<?php
/**
 * Tests for AIPS_Http_Client.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Http_Client extends WP_UnitTestCase {

	/**
	 * Tear down after each test.
	 */
	public function tearDown(): void {
		remove_all_filters('pre_http_request');
		parent::tearDown();
	}

	/**
	 * Test that a default timeout is applied when none is provided.
	 */
	public function test_applies_default_timeout() {
		$captured_args = null;
		add_filter('pre_http_request', function ($preempt, $args, $url) use (&$captured_args) {
			$captured_args = $args;
			return array(
				'response' => array('code' => 200, 'message' => 'OK'),
				'body'     => 'ok',
			);
		}, 10, 3);

		$response = AIPS_Http_Client::get('https://example.com/test', array(), array('safe' => false));

		$this->assertNotWPError($response);
		$this->assertSame(AIPS_Http_Client::DEFAULT_TIMEOUT, $captured_args['timeout']);
	}

	/**
	 * Test that 400/401/403/404 are not retried.
	 */
	public function test_does_not_retry_non_retryable_status_codes() {
		$attempts = 0;
		add_filter('pre_http_request', function () use (&$attempts) {
			$attempts++;
			return array(
				'response' => array('code' => 404, 'message' => 'Not Found'),
				'body'     => '',
			);
		});

		$sleeps = array();
		$response = AIPS_Http_Client::get('https://example.com/missing', array(), array(
			'safe'     => false,
			'sleep_fn' => function ($s) use (&$sleeps) {
				$sleeps[] = $s;
			},
		));

		$this->assertSame(1, $attempts);
		$this->assertEmpty($sleeps);
		$this->assertSame(404, wp_remote_retrieve_response_code($response));
	}

	/**
	 * Test that 503 retries and succeeds on a later attempt, with no sleep on final success.
	 */
	public function test_retries_transient_503_and_succeeds() {
		$attempts = 0;
		add_filter('pre_http_request', function () use (&$attempts) {
			$attempts++;
			if ($attempts < 3) {
				return array(
					'response' => array('code' => 503, 'message' => 'Service Unavailable'),
					'body'     => '',
				);
			}
			return array(
				'response' => array('code' => 200, 'message' => 'OK'),
				'body'     => 'recovered',
			);
		});

		$sleeps = array();
		$response = AIPS_Http_Client::get('https://example.com/flaky', array(), array(
			'safe'         => false,
			'max_attempts' => 3,
			'sleep_fn'     => function ($s) use (&$sleeps) {
				$sleeps[] = $s;
			},
		));

		$this->assertSame(3, $attempts);
		$this->assertCount(2, $sleeps);
		$this->assertSame(200, wp_remote_retrieve_response_code($response));
	}

	/**
	 * Test that non-idempotent POST requests are not retried automatically.
	 */
	public function test_does_not_retry_non_idempotent_post() {
		$attempts = 0;
		add_filter('pre_http_request', function () use (&$attempts) {
			$attempts++;
			return new WP_Error('http_request_failed', 'Connection timed out');
		});

		$response = AIPS_Http_Client::request('https://example.com/submit', array('method' => 'POST'), array(
			'safe'         => false,
			'max_attempts' => 3,
		));

		$this->assertSame(1, $attempts);
		$this->assertWPError($response);
	}

	/**
	 * Test that Retry-After header on 429 is respected and capped at max_delay.
	 */
	public function test_respects_and_caps_retry_after_header() {
		$response = array(
			'response' => array('code' => 429, 'message' => 'Too Many Requests'),
			'headers'  => array('retry-after' => '120'),
			'body'     => '',
		);

		$delay = AIPS_Http_Client::get_retry_delay($response, 0, 0.5, 30.0);
		$this->assertSame(30.0, $delay);
	}
}

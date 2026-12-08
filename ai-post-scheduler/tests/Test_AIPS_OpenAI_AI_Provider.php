<?php
/**
 * Tests for AIPS_OpenAI_AI_Provider (and the shared AIPS_Abstract_HTTP_AI_Provider).
 *
 * HTTP is intercepted with pre_http_request: each test queues canned responses
 * and asserts on the captured request URL, headers and decoded body.
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

class Test_AIPS_OpenAI_AI_Provider extends WP_UnitTestCase {

	/** @var array<int, array{url: string, args: array, body: mixed}> Captured requests. */
	private $requests = array();

	/** @var array Queued responses (WP HTTP response arrays or WP_Error). */
	private $responses = array();

	public function setUp(): void {
		parent::setUp();
		$this->requests  = array();
		$this->responses = array();
		add_filter('pre_http_request', array($this, 'intercept_http'), 10, 3);
	}

	public function tearDown(): void {
		remove_filter('pre_http_request', array($this, 'intercept_http'), 10);
		foreach (array('aips_openai_api_key', 'aips_openai_base_url', 'aips_openai_model', 'aips_openai_image_model', 'aips_openai_image_size', 'aips_embeddings_dimensions') as $option) {
			delete_option($option);
		}
		AIPS_Config::get_instance()->flush_option_cache();
		AIPS_Secret_Encryption::reset_cleared_state();
		AIPS_AI_Provider_Factory::reset_cache();
		parent::tearDown();
	}

	/**
	 * pre_http_request callback: capture the request, return the next queued response.
	 */
	public function intercept_http($pre, $args, $url) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
			'body' => isset($args['body']) ? json_decode($args['body'], true) : null,
		);

		if (empty($this->responses)) {
			return new WP_Error('http_request_failed', 'No queued test response.');
		}

		return array_shift($this->responses);
	}

	private function queue_response($body, int $status = 200): void {
		$this->responses[] = array(
			'body'     => is_string($body) ? $body : wp_json_encode($body),
			'response' => array('code' => $status, 'message' => $status === 200 ? 'OK' : 'Error'),
			'headers'  => array(),
			'cookies'  => array(),
			'filename' => '',
		);
	}

	private function queue_completion(string $content, string $finish_reason = 'stop'): void {
		$this->queue_response(array(
			'choices' => array(
				array(
					'message'       => array('role' => 'assistant', 'content' => $content),
					'finish_reason' => $finish_reason,
				),
			),
		));
	}

	private function make_provider(string $key = 'sk-test-1234'): AIPS_OpenAI_AI_Provider {
		if ($key !== '') {
			AIPS_Config::get_instance()->set_option('aips_openai_api_key', AIPS_Secret_Encryption::encrypt($key));
		}

		return new AIPS_OpenAI_AI_Provider();
	}

	/**
	 * Run a callable expected to throw and return the canonical error code.
	 */
	private function capture_error_code(AIPS_OpenAI_AI_Provider $provider, callable $call, ?string &$message = null): string {
		try {
			$call();
		} catch (Exception $e) {
			$message = $e->getMessage();
			return $provider->extract_error_code($message);
		}

		$this->fail('Expected an exception.');
	}

	// ------------------------------------------------------------------
	// Availability
	// ------------------------------------------------------------------

	public function test_unavailable_without_api_key() {
		$provider = $this->make_provider('');

		$this->assertSame('openai', $provider->get_id());
		$this->assertFalse($provider->is_available());
		$this->assertFalse($provider->supports_native_json());
		$this->assertFalse($provider->supports_conversation());
		$this->assertStringContainsString('No OpenAI API key', $provider->get_unavailable_reason());
	}

	public function test_available_with_encrypted_key() {
		$provider = $this->make_provider();

		$this->assertTrue($provider->is_available());
		$this->assertSame('', $provider->get_unavailable_reason());
		$this->assertSame('sk-test-1234', $provider->get_api_key());
		$this->assertTrue($provider->supports_embeddings());
	}

	public function test_undecryptable_key_reports_specific_reason() {
		AIPS_Config::get_instance()->set_option('aips_openai_api_key', AIPS_Secret_Encryption::PREFIX . 'bm90LXZhbGlk');
		$provider = new AIPS_OpenAI_AI_Provider();

		$this->assertFalse($provider->is_available());
		$this->assertStringContainsString('could not be decrypted', $provider->get_unavailable_reason());
	}

	// ------------------------------------------------------------------
	// Request mapping
	// ------------------------------------------------------------------

	public function test_generate_text_builds_chat_completions_request() {
		$provider = $this->make_provider();
		$this->queue_completion('Hello there');

		$result = $provider->generate_text('Write a title', array(
			'model'        => 'gpt-4.1',
			'temperature'  => 0.5,
			'max_tokens'   => 500,
			'context'      => 'You are a travel writer.',
			'instructions' => 'Plain text only.',
			'messages'     => array(
				array('role' => 'user', 'text' => 'Write an article.'),
				array('role' => 'model', 'text' => 'Here is the article.'),
			),
		));

		$this->assertSame('Hello there', $result);
		$this->assertCount(1, $this->requests);

		$request = $this->requests[0];
		$this->assertSame('https://api.openai.com/v1/chat/completions', $request['url']);
		$this->assertSame('Bearer sk-test-1234', $request['args']['headers']['Authorization']);
		$this->assertSame('gpt-4.1', $request['body']['model']);
		$this->assertSame(0.5, $request['body']['temperature']);
		$this->assertSame(500, $request['body']['max_completion_tokens']);
		$this->assertArrayNotHasKey('max_tokens', $request['body']);
		$this->assertArrayNotHasKey('reasoning_effort', $request['body']);
		$this->assertSame(
			array(
				array('role' => 'system', 'content' => "You are a travel writer.\n\nPlain text only."),
				array('role' => 'user', 'content' => 'Write an article.'),
				array('role' => 'assistant', 'content' => 'Here is the article.'),
				array('role' => 'user', 'content' => 'Write a title'),
			),
			$request['body']['messages']
		);
	}

	public function test_system_message_is_omitted_without_context() {
		$provider = $this->make_provider();
		$this->queue_completion('ok');

		$provider->generate_text('Prompt', array('model' => 'gpt-4.1'));

		$this->assertSame(array(array('role' => 'user', 'content' => 'Prompt')), $this->requests[0]['body']['messages']);
	}

	public function test_malformed_history_throws() {
		$provider = $this->make_provider();

		$code = $this->capture_error_code($provider, function () use ($provider) {
			$provider->generate_text('Prompt', array('messages' => array(array('role' => 'model'))));
		});

		$this->assertSame('invalid_conversation_history', $code);
		$this->assertCount(0, $this->requests);
	}

	public function test_reasoning_model_omits_temperature_and_sends_effort() {
		$provider = $this->make_provider();
		$this->queue_completion('ok');

		$provider->generate_text('Prompt', array('model' => 'gpt-5-mini', 'temperature' => 0.7));

		$this->assertArrayNotHasKey('temperature', $this->requests[0]['body']);
		$this->assertSame('low', $this->requests[0]['body']['reasoning_effort']);
	}

	public function test_model_resolution_order() {
		$provider = $this->make_provider();

		$this->queue_completion('ok');
		$provider->generate_text('Prompt', array());
		$this->assertSame(AIPS_OpenAI_AI_Provider::DEFAULT_MODEL, $this->requests[0]['body']['model']);

		AIPS_Config::get_instance()->set_option('aips_openai_model', 'gpt-4.1-mini');
		$this->queue_completion('ok');
		$provider->generate_text('Prompt', array());
		$this->assertSame('gpt-4.1-mini', $this->requests[1]['body']['model']);

		$this->queue_completion('ok');
		$provider->generate_text('Prompt', array('model' => 'gpt-4o, gpt-4.1'));
		$this->assertSame('gpt-4o', $this->requests[2]['body']['model']);
	}

	public function test_custom_base_url_uses_max_tokens_and_text_json_fallback() {
		AIPS_Config::get_instance()->set_option('aips_openai_base_url', 'http://localhost:11434/v1/');
		$provider = $this->make_provider();
		$this->queue_completion('ok');

		$provider->generate_text('Prompt', array('model' => 'llama3', 'max_tokens' => 256));

		$this->assertSame('http://localhost:11434/v1/chat/completions', $this->requests[0]['url']);
		$this->assertSame(256, $this->requests[0]['body']['max_tokens']);
		$this->assertArrayNotHasKey('max_completion_tokens', $this->requests[0]['body']);

		$this->assertFalse($provider->supports_native_json());
		$this->assertNull($provider->generate_json('Prompt', array('json_schema' => array('type' => 'object'))));
		$this->assertCount(1, $this->requests);
	}

	// ------------------------------------------------------------------
	// Native JSON
	// ------------------------------------------------------------------

	public function test_generate_json_without_schema_requests_text_fallback() {
		$provider = $this->make_provider();

		$this->assertNull($provider->generate_json('Prompt', array()));
		$this->assertCount(0, $this->requests);
	}

	public function test_generate_json_sends_object_schema_unchanged() {
		$provider = $this->make_provider();
		$schema   = array('type' => 'object', 'properties' => array('title' => array('type' => 'string')));
		$this->queue_completion('{"title":"Hello"}');

		$result = $provider->generate_json('Prompt', array('model' => 'gpt-4.1', 'json_schema' => $schema));

		$this->assertSame(array('title' => 'Hello'), $result);
		$format = $this->requests[0]['body']['response_format'];
		$this->assertSame('json_schema', $format['type']);
		$this->assertSame($schema, $format['json_schema']['schema']);
	}

	public function test_generate_json_wraps_and_unwraps_non_object_schema() {
		$provider = $this->make_provider();
		$schema   = array('type' => 'array', 'items' => array('type' => 'object'));
		$this->queue_completion('{"result":[{"title":"A"},{"title":"B"}]}');

		$result = $provider->generate_json('Prompt', array('model' => 'gpt-4.1', 'json_schema' => $schema));

		$this->assertSame(array(array('title' => 'A'), array('title' => 'B')), $result);
		$sent = $this->requests[0]['body']['response_format']['json_schema']['schema'];
		$this->assertSame('object', $sent['type']);
		$this->assertSame($schema, $sent['properties']['result']);
	}

	public function test_generate_json_falls_back_when_schema_is_rejected() {
		$provider = $this->make_provider();
		$this->queue_response(array('error' => array('type' => 'invalid_request_error', 'code' => null, 'message' => "Invalid schema for response_format 'aips_response'.")), 400);

		$this->assertNull($provider->generate_json('Prompt', array('model' => 'gpt-4.1', 'json_schema' => array('type' => 'object'))));
	}

	// ------------------------------------------------------------------
	// Responses and errors
	// ------------------------------------------------------------------

	public function test_refusal_is_a_content_policy_violation() {
		$provider = $this->make_provider();
		$this->queue_response(array(
			'choices' => array(
				array('message' => array('role' => 'assistant', 'content' => null, 'refusal' => 'I cannot help with that.'), 'finish_reason' => 'stop'),
			),
		));

		$this->assertSame('content_policy_violation', $this->capture_error_code($provider, function () use ($provider) {
			$provider->generate_text('Prompt', array('model' => 'gpt-4.1'));
		}));
	}

	public function test_truncated_empty_output_is_reported() {
		$provider = $this->make_provider();
		$this->queue_completion('', 'length');

		$this->assertSame('context_length_exceeded', $this->capture_error_code($provider, function () use ($provider) {
			$provider->generate_text('Prompt', array('model' => 'gpt-5-mini'));
		}));
	}

	public function test_http_errors_map_to_canonical_codes() {
		$cases = array(
			array(401, array('code' => 'invalid_api_key', 'type' => 'invalid_request_error', 'message' => 'Incorrect API key provided: sk-tes*****1234.'), 'invalid_api_key'),
			array(429, array('code' => 'rate_limit_exceeded', 'type' => 'requests', 'message' => 'Rate limit reached for gpt-4.1.'), AIPS_Abstract_HTTP_AI_Provider::ERROR_RATE_LIMITED),
			array(429, array('code' => 'insufficient_quota', 'type' => 'insufficient_quota', 'message' => 'You exceeded your current quota.'), 'insufficient_quota'),
			array(404, array('code' => 'model_not_found', 'type' => 'invalid_request_error', 'message' => 'The model `gpt-9` does not exist.'), 'model_not_found'),
			array(400, array('code' => 'context_length_exceeded', 'type' => 'invalid_request_error', 'message' => "This model's maximum context length is 128000 tokens."), 'context_length_exceeded'),
			array(400, array('code' => null, 'type' => 'invalid_request_error', 'message' => "Unrecognized request argument supplied: foo"), 'invalid_request_error'),
			array(503, array('message' => 'The server is overloaded.'), AIPS_Abstract_HTTP_AI_Provider::ERROR_UNAVAILABLE),
		);

		foreach ($cases as $case) {
			list($status, $error, $expected) = $case;
			$provider = $this->make_provider();
			$this->queue_response(array('error' => $error), $status);

			$message = '';
			$code    = $this->capture_error_code($provider, function () use ($provider) {
				$provider->generate_text('Prompt', array('model' => 'gpt-4.1'));
			}, $message);

			$this->assertSame($expected, $code, "HTTP {$status} {$error['message']}");
			$this->assertNotSame('rate_limit_exceeded', $code);
			$this->assertStringContainsString("(HTTP {$status})", $message);
		}
	}

	public function test_transport_failure_is_retryable_http_error() {
		$provider          = $this->make_provider();
		$this->responses[] = new WP_Error('http_request_failed', 'cURL error 28: Operation timed out');

		$this->assertSame(AIPS_Abstract_HTTP_AI_Provider::ERROR_HTTP, $this->capture_error_code($provider, function () use ($provider) {
			$provider->generate_text('Prompt', array('model' => 'gpt-4.1'));
		}));
	}

	// ------------------------------------------------------------------
	// Images
	// ------------------------------------------------------------------

	public function test_generate_image_returns_data_uri() {
		$provider = $this->make_provider();
		$this->queue_response(array('data' => array(array('b64_json' => base64_encode('png-bytes')))));

		$result = $provider->generate_image('A lighthouse at dusk', array());

		$this->assertSame('data:image/png;base64,' . base64_encode('png-bytes'), $result);
		$request = $this->requests[0];
		$this->assertSame('https://api.openai.com/v1/images/generations', $request['url']);
		$this->assertSame(AIPS_OpenAI_AI_Provider::DEFAULT_IMAGE_MODEL, $request['body']['model']);
		$this->assertSame('A lighthouse at dusk', $request['body']['prompt']);
		$this->assertSame(AIPS_OpenAI_AI_Provider::DEFAULT_IMAGE_SIZE, $request['body']['size']);
		$this->assertSame(1, $request['body']['n']);
		$this->assertArrayNotHasKey('response_format', $request['body']);
		$this->assertSame(120.0, (float) $request['args']['timeout']);
	}

	public function test_generate_image_uses_output_format_and_settings() {
		AIPS_Config::get_instance()->set_option('aips_openai_image_model', 'gpt-image-1-mini');
		AIPS_Config::get_instance()->set_option('aips_openai_image_size', '1024x1024');
		$provider = $this->make_provider();
		$this->queue_response(array('output_format' => 'webp', 'data' => array(array('b64_json' => 'QUJD'))));

		$this->assertSame('data:image/webp;base64,QUJD', $provider->generate_image('Prompt', array()));
		$this->assertSame('gpt-image-1-mini', $this->requests[0]['body']['model']);
		$this->assertSame('1024x1024', $this->requests[0]['body']['size']);
	}

	public function test_dall_e_requests_base64_with_supported_size() {
		$provider = $this->make_provider();
		$this->queue_response(array('data' => array(array('b64_json' => 'QUJD'))));

		$provider->generate_image('Prompt', array('model' => 'dall-e-3'));

		$this->assertSame('b64_json', $this->requests[0]['body']['response_format']);
		$this->assertSame('1792x1024', $this->requests[0]['body']['size']);
	}

	public function test_image_url_response_is_returned_unchanged() {
		$provider = $this->make_provider();
		$this->queue_response(array('data' => array(array('url' => 'https://example.com/image.png'))));

		$this->assertSame('https://example.com/image.png', $provider->generate_image('Prompt', array()));
	}

	public function test_moderated_image_prompt_is_content_policy_violation() {
		$provider = $this->make_provider();
		$this->queue_response(array('error' => array('code' => 'moderation_blocked', 'message' => 'Your request was rejected as a result of our safety system.')), 400);

		$this->assertSame('content_policy_violation', $this->capture_error_code($provider, function () use ($provider) {
			$provider->generate_image('Prompt', array());
		}));
	}

	// ------------------------------------------------------------------
	// Embeddings
	// ------------------------------------------------------------------

	public function test_generate_embedding_sends_model_and_dimensions() {
		$provider = $this->make_provider();
		$this->queue_response(array('data' => array(array('embedding' => array(0.1, -0.2, 3)))));

		$result = $provider->generate_embedding('Some text', array('model' => 'text-embedding-3-large', 'dimensions' => 1024, 'embeddings_env_id' => 'ignored'));

		$this->assertSame(array(0.1, -0.2, 3.0), $result);
		$request = $this->requests[0];
		$this->assertSame('https://api.openai.com/v1/embeddings', $request['url']);
		$this->assertSame(array('model' => 'text-embedding-3-large', 'input' => 'Some text', 'dimensions' => 1024), $request['body']);
	}

	public function test_embedding_dimensions_default_to_setting_and_skip_legacy_models() {
		AIPS_Config::get_instance()->set_option('aips_embeddings_dimensions', 512);
		$provider = $this->make_provider();

		$this->queue_response(array('data' => array(array('embedding' => array(0.5)))));
		$provider->generate_embedding('Text', array());
		$this->assertSame(AIPS_OpenAI_AI_Provider::DEFAULT_EMBEDDING_MODEL, $this->requests[0]['body']['model']);
		$this->assertSame(512, $this->requests[0]['body']['dimensions']);

		$this->queue_response(array('data' => array(array('embedding' => array(0.5)))));
		$provider->generate_embedding('Text', array('model' => 'text-embedding-ada-002'));
		$this->assertArrayNotHasKey('dimensions', $this->requests[1]['body']);
	}

	public function test_malformed_embedding_is_rejected() {
		$provider = $this->make_provider();
		$this->queue_response(array('data' => array(array('embedding' => array('a', 'b')))));

		$this->assertSame(AIPS_Abstract_HTTP_AI_Provider::ERROR_INVALID_RESPONSE, $this->capture_error_code($provider, function () use ($provider) {
			$provider->generate_embedding('Text', array());
		}));
	}

	// ------------------------------------------------------------------
	// End to end through AIPS_AI_Service's resilience layer
	// ------------------------------------------------------------------

	private function make_service(AIPS_OpenAI_AI_Provider $provider): AIPS_AI_Service {
		$config = new class extends AIPS_Config {
			public function __construct() {}
			public function get_retry_config() { return array('enabled' => true, 'max_attempts' => 3, 'initial_delay' => 0, 'jitter' => false); }
			public function get_circuit_breaker_config() { return array('enabled' => false); }
			public function get_rate_limit_config() { return array('enabled' => false); }
		};

		return new AIPS_AI_Service(null, null, new AIPS_Resilience_Service(null, $config), $provider);
	}

	public function test_service_retries_upstream_rate_limit() {
		$provider = $this->make_provider();
		$service  = $this->make_service($provider);
		$this->queue_response(array('error' => array('code' => 'rate_limit_exceeded', 'message' => 'Rate limit reached.')), 429);
		$this->queue_completion('Recovered');

		$this->assertSame('Recovered', $service->generate_text('Prompt', array('model' => 'gpt-4.1')));
		$this->assertCount(2, $this->requests);
	}

	public function test_service_does_not_retry_invalid_api_key() {
		$provider = $this->make_provider();
		$service  = $this->make_service($provider);
		$this->queue_response(array('error' => array('code' => 'invalid_api_key', 'message' => 'Incorrect API key provided.')), 401);

		$result = $service->generate_text('Prompt', array('model' => 'gpt-4.1'));

		$this->assertWPError($result);
		$this->assertSame('invalid_api_key', $result->get_error_code());
		$this->assertCount(1, $this->requests);
	}

	public function test_service_classifies_embedding_errors_with_the_embeddings_provider() {
		// The text provider is a stub that cannot classify anything; the
		// embeddings provider (OpenAI) must classify its own errors.
		$text_provider = new class extends AIPS_Null_AI_Provider {
			public function is_available(): bool { return true; }
			public function extract_error_code(string $message): string { return ''; }
		};
		$this->make_provider();
		$config = new class extends AIPS_Config {
			public function __construct() {}
			public function get_retry_config() { return array('enabled' => false); }
			public function get_circuit_breaker_config() { return array('enabled' => false); }
			public function get_rate_limit_config() { return array('enabled' => false); }
		};
		$service = new AIPS_AI_Service(null, null, new AIPS_Resilience_Service(null, $config), $text_provider);
		$this->queue_response(array('error' => array('code' => 'invalid_api_key', 'message' => 'Incorrect API key provided.')), 401);

		$result = $service->generate_embedding('Text', array('provider' => 'openai'));

		$this->assertWPError($result);
		$this->assertSame('invalid_api_key', $result->get_error_code());
	}
}

<?php
/**
 * Tests for AIPS_Gemini_AI_Provider.
 *
 * HTTP is intercepted with pre_http_request: each test queues canned responses
 * and asserts on the captured request URL, headers and decoded body.
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

class Test_AIPS_Gemini_AI_Provider extends WP_UnitTestCase {

	/** @var array<int, array{url: string, args: array, body: mixed}> Captured requests. */
	private $requests = array();

	/** @var array Queued responses. */
	private $responses = array();

	public function setUp(): void {
		parent::setUp();
		$this->requests  = array();
		$this->responses = array();
		add_filter('pre_http_request', array($this, 'intercept_http'), 10, 3);
	}

	public function tearDown(): void {
		remove_filter('pre_http_request', array($this, 'intercept_http'), 10);
		delete_option('aips_gemini_api_key');
		delete_option('aips_gemini_model');
		delete_option('aips_gemini_image_model');
		delete_option('aips_gemini_embeddings_model');
		AIPS_Config::get_instance()->flush_option_cache();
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

	private function queue_candidate(array $parts, string $finish_reason = 'STOP'): void {
		$this->queue_response(array(
			'candidates' => array(
				array(
					'content'      => array('role' => 'model', 'parts' => $parts),
					'finishReason' => $finish_reason,
				),
			),
		));
	}

	private function make_provider(): AIPS_Gemini_AI_Provider {
		AIPS_Config::get_instance()->set_option('aips_gemini_api_key', AIPS_Secret_Encryption::encrypt('AIzaTestKey123'));

		return new AIPS_Gemini_AI_Provider();
	}

	private function capture_error_code(AIPS_Gemini_AI_Provider $provider, callable $call): string {
		try {
			$call();
		} catch (Exception $e) {
			return $provider->extract_error_code($e->getMessage());
		}

		$this->fail('Expected an exception.');
	}

	public function test_unavailable_without_api_key() {
		$provider = new AIPS_Gemini_AI_Provider();

		$this->assertSame('gemini', $provider->get_id());
		$this->assertFalse($provider->is_available());
		$this->assertStringContainsString('No Google Gemini API key', $provider->get_unavailable_reason());
	}

	public function test_generate_text_builds_generate_content_request() {
		$provider = $this->make_provider();
		$this->queue_candidate(array(array('text' => 'A title')));

		$result = $provider->generate_text('Write a title', array(
			'model'        => 'gemini-2.5-pro',
			'temperature'  => 0.4,
			'max_tokens'   => 800,
			'context'      => 'You are a travel writer.',
			'instructions' => 'Plain text only.',
			'messages'     => array(
				array('role' => 'user', 'text' => 'Write an article.'),
				array('role' => 'model', 'text' => 'Here is the article.'),
			),
		));

		$this->assertSame('A title', $result);

		$request = $this->requests[0];
		$this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-pro:generateContent', $request['url']);
		$this->assertSame('AIzaTestKey123', $request['args']['headers']['x-goog-api-key']);
		$this->assertStringNotContainsString('AIzaTestKey123', $request['url']);
		$this->assertSame(
			array('parts' => array(array('text' => "You are a travel writer.\n\nPlain text only."))),
			$request['body']['system_instruction']
		);
		$this->assertSame(
			array(
				array('role' => 'user', 'parts' => array(array('text' => 'Write an article.'))),
				array('role' => 'model', 'parts' => array(array('text' => 'Here is the article.'))),
				array('role' => 'user', 'parts' => array(array('text' => 'Write a title'))),
			),
			$request['body']['contents']
		);
		$this->assertSame(0.4, $request['body']['generationConfig']['temperature']);
		$this->assertSame(800, $request['body']['generationConfig']['maxOutputTokens']);
	}

	public function test_default_model_and_resource_name_prefix() {
		$provider = $this->make_provider();

		$this->queue_candidate(array(array('text' => 'ok')));
		$provider->generate_text('Prompt', array());
		$this->assertStringContainsString('/models/' . AIPS_Gemini_AI_Provider::DEFAULT_MODEL . ':generateContent', $this->requests[0]['url']);

		$this->queue_candidate(array(array('text' => 'ok')));
		$provider->generate_text('Prompt', array('model' => 'models/gemini-2.5-flash-lite'));
		$this->assertStringContainsString('/models/gemini-2.5-flash-lite:generateContent', $this->requests[1]['url']);
	}

	public function test_thought_parts_are_skipped_and_text_parts_joined() {
		$provider = $this->make_provider();
		$this->queue_candidate(array(
			array('text' => 'Thinking about the answer...', 'thought' => true),
			array('text' => 'Hello, '),
			array('text' => 'world.'),
		));

		$this->assertSame('Hello, world.', $provider->generate_text('Prompt', array()));
	}

	public function test_blocked_prompt_and_response_are_content_policy_violations() {
		$provider = $this->make_provider();

		$this->queue_response(array('promptFeedback' => array('blockReason' => 'SAFETY')));
		$this->assertSame('content_policy_violation', $this->capture_error_code($provider, function () use ($provider) {
			$provider->generate_text('Prompt', array());
		}));

		$this->queue_candidate(array(), 'SAFETY');
		$this->assertSame('content_policy_violation', $this->capture_error_code($provider, function () use ($provider) {
			$provider->generate_text('Prompt', array());
		}));
	}

	public function test_empty_output_at_token_limit_is_reported() {
		$provider = $this->make_provider();
		$this->queue_candidate(array(array('text' => 'Planning...', 'thought' => true)), 'MAX_TOKENS');

		$this->assertSame('context_length_exceeded', $this->capture_error_code($provider, function () use ($provider) {
			$provider->generate_text('Prompt', array());
		}));
	}

	public function test_generate_json_sends_schema_without_wrapping() {
		$provider = $this->make_provider();
		$schema   = array('type' => 'array', 'items' => array('type' => 'object', 'properties' => array('title' => array('type' => 'string'))));
		$this->queue_candidate(array(array('text' => '[{"title":"A"}]')));

		$result = $provider->generate_json('Prompt', array('json_schema' => $schema));

		$this->assertSame(array(array('title' => 'A')), $result);
		$config = $this->requests[0]['body']['generationConfig'];
		$this->assertSame('application/json', $config['responseMimeType']);
		$this->assertSame($schema, $config['responseJsonSchema']);
	}

	public function test_generate_image_returns_inline_data_as_data_uri() {
		$provider = $this->make_provider();
		$this->queue_candidate(array(
			array('text' => 'Here is your image.'),
			array('inlineData' => array('mimeType' => 'image/jpeg', 'data' => base64_encode('jpeg-bytes'))),
		));

		$result = $provider->generate_image('A lighthouse at dusk', array());

		$this->assertSame('data:image/jpeg;base64,' . base64_encode('jpeg-bytes'), $result);
		$request = $this->requests[0];
		$this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/' . AIPS_Gemini_AI_Provider::DEFAULT_IMAGE_MODEL . ':generateContent', $request['url']);
		$this->assertSame(array('IMAGE'), $request['body']['generationConfig']['responseModalities']);
		$this->assertSame('16:9', $request['body']['generationConfig']['imageConfig']['aspectRatio']);
		$this->assertSame('A lighthouse at dusk', $request['body']['contents'][0]['parts'][0]['text']);
	}

	public function test_generate_image_uses_image_model_setting() {
		AIPS_Config::get_instance()->set_option('aips_gemini_image_model', 'models/gemini-3-pro-image-preview');
		$provider = $this->make_provider();
		$this->queue_candidate(array(array('inlineData' => array('mimeType' => 'image/png', 'data' => 'QUJD'))));

		$provider->generate_image('Prompt', array());

		$this->assertStringContainsString('/models/gemini-3-pro-image-preview:generateContent', $this->requests[0]['url']);
	}

	public function test_image_without_inline_data_is_reported() {
		$provider = $this->make_provider();

		$this->queue_candidate(array(), 'IMAGE_SAFETY');
		$this->assertSame('content_policy_violation', $this->capture_error_code($provider, function () use ($provider) {
			$provider->generate_image('Prompt', array());
		}));

		$this->queue_candidate(array(array('text' => 'I can only produce text.')));
		$this->assertSame(AIPS_Abstract_HTTP_AI_Provider::ERROR_INVALID_RESPONSE, $this->capture_error_code($provider, function () use ($provider) {
			$provider->generate_image('Prompt', array());
		}));
	}

	public function test_generate_embedding_normalises_and_sends_dimensions() {
		$provider = $this->make_provider();
		$this->queue_response(array('embedding' => array('values' => array(3, 4))));

		$result = $provider->generate_embedding('Some text', array('model' => 'gemini-embedding-001', 'dimensions' => 768));

		$this->assertEqualsWithDelta(array(0.6, 0.8), $result, 0.000001);
		$request = $this->requests[0];
		$this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-embedding-001:embedContent', $request['url']);
		$this->assertSame(array('parts' => array(array('text' => 'Some text'))), $request['body']['content']);
		$this->assertSame(768, $request['body']['outputDimensionality']);
	}

	public function test_openai_embedding_model_name_is_replaced() {
		AIPS_Config::get_instance()->set_option('aips_gemini_embeddings_model', 'text-embedding-004');
		$provider = $this->make_provider();

		$this->queue_response(array('embedding' => array('values' => array(1))));
		$provider->generate_embedding('Text', array('model' => 'text-embedding-3-small'));
		$this->assertStringContainsString('/models/text-embedding-004:embedContent', $this->requests[0]['url']);

		delete_option('aips_gemini_embeddings_model');
		AIPS_Config::get_instance()->flush_option_cache();

		$this->queue_response(array('embedding' => array('values' => array(1))));
		$provider->generate_embedding('Text', array());
		$this->assertStringContainsString('/models/' . AIPS_Gemini_AI_Provider::DEFAULT_EMBEDDING_MODEL . ':embedContent', $this->requests[1]['url']);
	}

	public function test_http_errors_map_to_canonical_codes() {
		$cases = array(
			array(400, 'INVALID_ARGUMENT', 'API key not valid. Please pass a valid API key.', 'invalid_api_key'),
			array(403, 'PERMISSION_DENIED', 'Method doesn\'t allow unregistered callers.', 'invalid_api_key'),
			// Gemini words per-minute throttling as a quota; it must stay retryable.
			array(429, 'RESOURCE_EXHAUSTED', 'You exceeded your current quota, please check your plan and billing details.', AIPS_Abstract_HTTP_AI_Provider::ERROR_RATE_LIMITED),
			array(404, 'NOT_FOUND', 'models/gemini-9 is not found for API version v1beta.', 'model_not_found'),
			array(400, 'INVALID_ARGUMENT', 'The input token count (2000000) exceeds the maximum number of tokens allowed (1048576).', 'context_length_exceeded'),
			array(400, 'INVALID_ARGUMENT', 'Invalid JSON payload received.', 'invalid_request_error'),
			array(400, 'FAILED_PRECONDITION', 'User location is not supported for the API use.', 'billing_not_active'),
			array(500, 'INTERNAL', 'An internal error has occurred.', AIPS_Abstract_HTTP_AI_Provider::ERROR_UNAVAILABLE),
		);

		foreach ($cases as $case) {
			list($status, $reason, $message, $expected) = $case;
			$provider = $this->make_provider();
			$this->queue_response(array('error' => array('code' => $status, 'message' => $message, 'status' => $reason)), $status);

			$code = $this->capture_error_code($provider, function () use ($provider) {
				$provider->generate_text('Prompt', array());
			});

			$this->assertSame($expected, $code, "{$status} {$reason}: {$message}");
		}
	}
}

<?php
/**
 * Abstract HTTP AI Provider
 *
 * Shared base for providers that call a vendor's HTTP API directly with a
 * site-supplied API key (OpenAI, Gemini, ...), rather than delegating to another
 * plugin. It owns credential resolution, the JSON-over-HTTP round trip, error
 * normalisation and the canonical parameter helpers; subclasses only describe
 * their request/response shapes and how their error bodies map to the plugin's
 * canonical error codes.
 *
 * Text, native JSON, conversation history, image generation (returned as a
 * data URI or URL) and embeddings are supported. Like every
 * AIPS_AI_Provider_Interface implementation this stays a thin adapter: retries, circuit breaking, logging and JSON extraction remain in
 * AIPS_AI_Service.
 *
 * Errors are thrown as "code: message (HTTP n)" so extract_error_code() can
 * recover the canonical code. Transient upstream failures use their own
 * retryable codes (provider_rate_limited, provider_unavailable,
 * provider_http_error) and must never use 'rate_limit_exceeded' — that code is
 * reserved for the plugin's local rate limiter and is treated as a non-fault
 * (no retry, no circuit-breaker accounting) by AIPS_Resilience_Service.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

if (!defined('ABSPATH')) {
	exit;
}

abstract class AIPS_Abstract_HTTP_AI_Provider implements AIPS_AI_Provider_Interface {

	/**
	 * Default request timeout. Full article generations regularly exceed the
	 * WordPress HTTP API's 5-second default.
	 */
	const REQUEST_TIMEOUT_SECONDS = 90;

	/** Default timeout for image generation, which is slower than text. */
	const IMAGE_REQUEST_TIMEOUT_SECONDS = 120;

	/** Upstream throttling (HTTP 429 that is not a hard quota). Retryable. */
	const ERROR_RATE_LIMITED = 'provider_rate_limited';

	/** Upstream server failure (HTTP 5xx). Retryable. */
	const ERROR_UNAVAILABLE = 'provider_unavailable';

	/** Transport failure or unclassified HTTP error. Retryable. */
	const ERROR_HTTP = 'provider_http_error';

	/** Successful HTTP status with a body that could not be used. Retryable. */
	const ERROR_INVALID_RESPONSE = 'provider_invalid_response';

	/**
	 * Option name holding the (encrypted) API key.
	 *
	 * @return string
	 */
	abstract protected function get_api_key_option(): string;

	/**
	 * wp-config.php constant that, when defined, overrides the stored API key.
	 *
	 * @return string
	 */
	abstract protected function get_api_key_constant(): string;

	/**
	 * Option name holding the provider-specific default model.
	 *
	 * @return string
	 */
	abstract protected function get_model_option(): string;

	/**
	 * Model used when neither the request nor the settings name one.
	 *
	 * @return string
	 */
	abstract protected function get_default_model(): string;

	/**
	 * Build the text-generation request.
	 *
	 * @param string     $prompt      Prompt text.
	 * @param array      $params      Canonical parameters.
	 * @param array|null $json_schema JSON schema for native structured output, or null for plain text.
	 * @return array{url: string, headers: array, body: array}
	 */
	abstract protected function build_text_request(string $prompt, array $params, ?array $json_schema): array;

	/**
	 * Extract generated text from a successful response body.
	 *
	 * @param array $data Decoded response body.
	 * @return string Generated text.
	 * @throws Exception When the response carries no usable text (blocked, truncated, ...).
	 */
	abstract protected function parse_text_response(array $data): string;

	/**
	 * Map a failed HTTP response to a canonical error code.
	 *
	 * @param int    $status  HTTP status code.
	 * @param array  $data    Decoded error body (may be empty).
	 * @param string $message Upstream error message.
	 * @return string Canonical error code (never empty, never 'rate_limit_exceeded').
	 */
	abstract protected function classify_error(int $status, array $data, string $message): string;

	/**
	 * Build the image-generation request.
	 *
	 * @param string $prompt Prompt text.
	 * @param array  $params Canonical parameters.
	 * @return array{url: string, headers: array, body: array}
	 */
	abstract protected function build_image_request(string $prompt, array $params): array;

	/**
	 * Extract the generated image from a successful response body.
	 *
	 * @param array $data Decoded response body.
	 * @return string Image data URI or URL.
	 * @throws Exception When the response carries no image.
	 */
	abstract protected function parse_image_response(array $data): string;

	/**
	 * Build the embedding request.
	 *
	 * @param string $text   Text to embed.
	 * @param array  $params Canonical parameters (model, dimensions, ...).
	 * @return array{url: string, headers: array, body: array}
	 */
	abstract protected function build_embedding_request(string $text, array $params): array;

	/**
	 * Extract the embedding vector from a successful response body.
	 *
	 * @param array $data Decoded response body.
	 * @return array Raw vector values.
	 */
	abstract protected function parse_embedding_response(array $data): array;

	/**
	 * Resolve the API key: a wp-config.php constant wins over the stored option.
	 *
	 * @return string API key, or '' when none is configured or it cannot be decrypted.
	 */
	public function get_api_key(): string {
		if ($this->is_api_key_constant_defined()) {
			return trim((string) constant($this->get_api_key_constant()));
		}

		$stored = (string) AIPS_Config::get_instance()->get_option($this->get_api_key_option(), '');

		if ($stored === '') {
			return '';
		}

		return trim(AIPS_Secret_Encryption::decrypt($stored));
	}

	/**
	 * Whether the API key is supplied by a non-empty wp-config.php constant.
	 *
	 * @return bool
	 */
	public function is_api_key_constant_defined(): bool {
		$constant = $this->get_api_key_constant();

		if ($constant === '' || !defined($constant)) {
			return false;
		}

		$value = constant($constant);

		return is_string($value) && trim($value) !== '';
	}

	/**
	 * {@inheritDoc}
	 *
	 * Purely local: the factory and settings screens call this on every page
	 * load, so it never makes a network request. Key validity is checked when a
	 * request is attempted (an invalid key surfaces as 'invalid_api_key').
	 */
	public function is_available(): bool {
		return $this->get_api_key() !== '';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_unavailable_reason(): string {
		if ($this->is_available()) {
			return '';
		}

		$stored = (string) AIPS_Config::get_instance()->get_option($this->get_api_key_option(), '');

		if (AIPS_Secret_Encryption::is_encrypted($stored)) {
			/* translators: %s: provider label, e.g. "OpenAI API". */
			return sprintf(__('The saved %s key could not be decrypted (the site security salts may have changed). Enter the key again under Settings → API Keys.', 'ai-post-scheduler'), $this->get_label());
		}

		/* translators: %s: provider label, e.g. "OpenAI API". */
		return sprintf(__('No %s key is configured. Add one under Settings → API Keys.', 'ai-post-scheduler'), $this->get_label());
	}

	/**
	 * {@inheritDoc}
	 */
	public function generate_text(string $prompt, array $params): string {
		$this->assert_available();

		$request = $this->build_text_request($prompt, $params, null);
		$data    = $this->post_json($request['url'], $request['headers'], $request['body'], $params);

		return $this->parse_text_response($data);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Without a schema there is no native path, so null requests the service's
	 * text-based JSON fallback. A schema the endpoint rejects
	 * (invalid_request_error) also falls back rather than failing the step: the
	 * text path will surface a genuinely malformed request on its own.
	 */
	public function generate_json(?string $prompt, array $params): ?array {
		if (empty($params['json_schema']) || !is_array($params['json_schema']) || !$this->supports_native_json()) {
			return null;
		}

		$this->assert_available();

		$schema = $params['json_schema'];

		try {
			$request = $this->build_text_request((string) $prompt, $params, $schema);
			$data    = $this->post_json($request['url'], $request['headers'], $request['body'], $params);
		} catch (Exception $e) {
			if ($this->extract_error_code($e->getMessage()) === 'invalid_request_error') {
				return null;
			}

			throw $e;
		}

		$decoded = json_decode($this->strip_code_fences($this->parse_text_response($data)), true);

		if (!is_array($decoded)) {
			return null;
		}

		return $this->unwrap_json_result($decoded, $schema);
	}

	/**
	 * Undo any schema wrapping applied by a subclass when building the request.
	 *
	 * @param array $decoded Decoded model output.
	 * @param array $schema  Caller's original schema.
	 * @return array|null
	 */
	protected function unwrap_json_result(array $decoded, array $schema): ?array {
		return $decoded;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Returns a data URI when the API returns image bytes (AIPS_Image_Service
	 * uploads data URIs directly) or the hosted URL when it returns one.
	 */
	public function generate_image(string $prompt, array $params): string {
		$this->assert_available();

		$request = $this->build_image_request($prompt, $params);
		$data    = $this->post_json($request['url'], $request['headers'], $request['body'], $params, 'image');

		return $this->parse_image_response($data);
	}

	/**
	 * {@inheritDoc}
	 */
	public function generate_embedding(string $text, array $params): array {
		$this->assert_available();

		$request = $this->build_embedding_request($text, $params);
		$data    = $this->post_json($request['url'], $request['headers'], $request['body'], $params, 'embedding');
		$vector  = $this->parse_embedding_response($data);

		if (empty($vector)) {
			/* translators: %s: provider label. */
			throw new Exception(self::ERROR_INVALID_RESPONSE . ': ' . sprintf(__('%s returned no embedding values.', 'ai-post-scheduler'), $this->get_label()));
		}

		foreach ($vector as $value) {
			if (!is_int($value) && !is_float($value)) {
				/* translators: %s: provider label. */
				throw new Exception(self::ERROR_INVALID_RESPONSE . ': ' . sprintf(__('%s returned a malformed embedding.', 'ai-post-scheduler'), $this->get_label()));
			}
		}

		return array_map('floatval', array_values($vector));
	}

	/**
	 * {@inheritDoc}
	 */
	public function supports_native_json(): bool {
		return $this->is_available();
	}

	/**
	 * {@inheritDoc}
	 */
	public function supports_embeddings(): bool {
		return $this->is_available();
	}

	/**
	 * {@inheritDoc}
	 */
	public function supports_conversation(): bool {
		return $this->is_available();
	}

	/**
	 * {@inheritDoc}
	 *
	 * Errors raised by this class are prefixed "code: message"; recover the code
	 * when present, otherwise fall back to free-text pattern matching.
	 */
	public function extract_error_code(string $message): string {
		if (preg_match('/^([a-z0-9_\-]+):\s/i', $message, $matches)) {
			return $matches[1];
		}

		return AIPS_Resilience_Service::extract_error_code_from_message($message);
	}

	/**
	 * Throw a non-retryable error when no API key is configured.
	 *
	 * AIPS_AI_Service checks is_available() before calling a provider, so this
	 * only guards direct callers.
	 *
	 * @return void
	 * @throws Exception When the provider has no usable API key.
	 */
	protected function assert_available(): void {
		if (!$this->is_available()) {
			throw new Exception('invalid_api_key: ' . $this->get_unavailable_reason());
		}
	}

	/**
	 * Resolve the model for a request.
	 *
	 * Order: the canonical 'model' parameter (from the request or the shared
	 * aips_ai_model setting), then the provider's own model setting, then the
	 * class default. 'model' may be a comma-separated preference list (a WP AI
	 * Client convention); only the first entry is used here.
	 *
	 * @param array $params Canonical parameters.
	 * @return string
	 */
	protected function resolve_model(array $params): string {
		$candidates = array(
			isset($params['model']) ? (string) $params['model'] : '',
			(string) AIPS_Config::get_instance()->get_option($this->get_model_option(), ''),
		);

		foreach ($candidates as $candidate) {
			foreach (explode(',', $candidate) as $model) {
				$model = trim($model);

				if ($model !== '') {
					return $model;
				}
			}
		}

		return $this->get_default_model();
	}

	/**
	 * Resolve a model from an explicit parameter, a provider option, then a default.
	 *
	 * Used for the image model, which has its own setting separate from the
	 * text model.
	 *
	 * @param array  $params  Canonical parameters.
	 * @param string $key     Parameter key to read first.
	 * @param string $option  Provider option name.
	 * @param string $default Fallback model.
	 * @return string
	 */
	protected function resolve_secondary_model(array $params, string $key, string $option, string $default): string {
		$model = isset($params[$key]) ? trim((string) $params[$key]) : '';

		if ($model === '') {
			$model = trim((string) AIPS_Config::get_instance()->get_option($option, ''));
		}

		return $model !== '' ? $model : $default;
	}

	/**
	 * Requested embedding dimensions: the 'dimensions' parameter, then the
	 * aips_embeddings_dimensions setting.
	 *
	 * @param array $params Canonical parameters.
	 * @return int|null Positive dimension count, or null to use the model default.
	 */
	protected function get_embedding_dimensions(array $params): ?int {
		$dimensions = isset($params['dimensions'])
			? (int) $params['dimensions']
			: (int) AIPS_Config::get_instance()->get_option('aips_embeddings_dimensions', 0);

		return $dimensions > 0 ? $dimensions : null;
	}

	/**
	 * Build a data URI from base64 image bytes.
	 *
	 * @param string $base64    Base64-encoded image.
	 * @param string $mime_type Image MIME type.
	 * @return string
	 */
	protected function to_data_uri(string $base64, string $mime_type): string {
		$mime_type = preg_match('#^image/[a-z0-9.+-]+$#i', $mime_type) ? strtolower($mime_type) : 'image/png';

		return 'data:' . $mime_type . ';base64,' . preg_replace('/\s+/', '', $base64);
	}

	/**
	 * Read the output token cap from canonical parameters.
	 *
	 * @param array $params Canonical parameters.
	 * @return int|null
	 */
	protected function get_max_tokens(array $params): ?int {
		if (isset($params['max_tokens'])) {
			return max(1, (int) $params['max_tokens']);
		}

		if (isset($params['maxTokens'])) {
			return max(1, (int) $params['maxTokens']);
		}

		return null;
	}

	/**
	 * Assemble the system instruction from the canonical context/instructions keys.
	 *
	 * Same semantics as AIPS_WP_AI_Client_Provider: context first, then any
	 * explicit instructions, joined by a blank line.
	 *
	 * @param array $params Canonical parameters.
	 * @return string System instruction text, or '' when neither key is set.
	 */
	protected function build_system_instruction(array $params): string {
		$parts = array();

		foreach (array('context', 'instructions') as $key) {
			if (!isset($params[$key]) || !is_string($params[$key])) {
				continue;
			}

			$value = trim($params[$key]);

			if ($value !== '') {
				$parts[] = $value;
			}
		}

		return implode("\n\n", $parts);
	}

	/**
	 * Normalise conversation history into canonical user/model turns.
	 *
	 * Accepts the plugin's canonical shape (role user|model, 'text') and the
	 * OpenAI-style shape (role user|assistant, 'content') that callers could pass
	 * before conversation support existed. A malformed turn throws rather than
	 * being skipped: a follow-up prompt that omits the article ("title the article
	 * you just wrote") would otherwise yield a confidently fabricated answer.
	 *
	 * @param mixed $turns Value of the canonical 'messages' parameter.
	 * @return array<int, array{role: string, text: string}>
	 * @throws Exception When a turn cannot be represented.
	 */
	protected function normalize_history($turns): array {
		if (empty($turns) || !is_array($turns)) {
			return array();
		}

		$history = array();

		foreach ($turns as $turn) {
			$text = '';

			if (is_array($turn) && isset($turn['text']) && is_string($turn['text'])) {
				$text = $turn['text'];
			} elseif (is_array($turn) && isset($turn['content']) && is_string($turn['content'])) {
				$text = $turn['content'];
			}

			if (!is_array($turn) || !isset($turn['role']) || trim($text) === '') {
				throw new Exception('invalid_conversation_history: ' . __('Conversation history contains a malformed turn.', 'ai-post-scheduler'));
			}

			$is_model = in_array($turn['role'], array(AIPS_AI_Conversation::ROLE_MODEL, 'assistant'), true);

			$history[] = array(
				'role' => $is_model ? AIPS_AI_Conversation::ROLE_MODEL : AIPS_AI_Conversation::ROLE_USER,
				'text' => $text,
			);
		}

		return $history;
	}

	/**
	 * POST a JSON body and return the decoded JSON response.
	 *
	 * @param string $url     Endpoint URL.
	 * @param array  $headers Extra request headers (auth).
	 * @param array  $body    Request body.
	 * @param array  $params    Canonical parameters (passed to the body filter).
	 * @param string $operation 'text', 'image' or 'embedding'.
	 * @return array Decoded response body.
	 * @throws Exception On transport failure, non-2xx status, or a non-JSON body.
	 */
	protected function post_json(string $url, array $headers, array $body, array $params = array(), string $operation = 'text'): array {
		/**
		 * Filters the request body sent by an AIPS HTTP AI provider.
		 *
		 * Use this for vendor options AIPS does not expose, e.g. a Gemini
		 * thinkingConfig or an OpenAI-compatible endpoint's extra parameters.
		 *
		 * @param array                          $body      Request body.
		 * @param string                         $provider  Provider id ('openai', 'gemini').
		 * @param array                          $params    Canonical request parameters.
		 * @param AIPS_Abstract_HTTP_AI_Provider $instance  Provider instance.
		 * @param string                         $operation 'text', 'image' or 'embedding'.
		 */
		$body = (array) apply_filters('aips_http_ai_request_body', $body, $this->get_id(), $params, $this, $operation);

		/**
		 * Filters the request timeout (seconds) for AIPS HTTP AI providers.
		 *
		 * @param float                          $timeout   Timeout in seconds.
		 * @param AIPS_Abstract_HTTP_AI_Provider $instance  Provider instance.
		 * @param string                         $operation 'text', 'image' or 'embedding'.
		 */
		$default = $operation === 'image' ? self::IMAGE_REQUEST_TIMEOUT_SECONDS : self::REQUEST_TIMEOUT_SECONDS;
		$timeout = (float) apply_filters('aips_http_ai_request_timeout', (float) $default, $this, $operation);

		// wp_remote_post (not wp_safe_remote_post) so a custom base URL can point
		// at a local OpenAI-compatible server such as Ollama or LM Studio.
		$response = wp_remote_post($url, array(
			'headers'     => array_merge(array('Content-Type' => 'application/json'), $headers),
			'body'        => wp_json_encode($body),
			'timeout'     => max(1.0, $timeout),
			'data_format' => 'body',
		));

		if (is_wp_error($response)) {
			throw new Exception(self::ERROR_HTTP . ': ' . sprintf(
				/* translators: 1: provider label, 2: transport error message. */
				__('%1$s request failed: %2$s', 'ai-post-scheduler'),
				$this->get_label(),
				$response->get_error_message()
			));
		}

		$status = (int) wp_remote_retrieve_response_code($response);
		$data   = json_decode((string) wp_remote_retrieve_body($response), true);
		$data   = is_array($data) ? $data : array();

		if ($status < 200 || $status >= 300) {
			$message = $this->extract_response_error_message($data);

			if ($message === '') {
				$message = (string) wp_remote_retrieve_response_message($response);
			}

			if ($message === '') {
				$message = __('Unknown error.', 'ai-post-scheduler');
			}

			$code = $this->classify_error($status, $data, $message);

			throw new Exception(sprintf('%s: %s (HTTP %d)', $code !== '' ? $code : self::ERROR_HTTP, $message, $status));
		}

		if (empty($data)) {
			/* translators: %s: provider label. */
			throw new Exception(self::ERROR_INVALID_RESPONSE . ': ' . sprintf(__('%s returned a response that is not valid JSON.', 'ai-post-scheduler'), $this->get_label()));
		}

		return $data;
	}

	/**
	 * Read the human-readable message from an error body.
	 *
	 * OpenAI and Gemini both use {"error": {"message": "..."}}.
	 *
	 * @param array $data Decoded error body.
	 * @return string
	 */
	protected function extract_response_error_message(array $data): string {
		if (isset($data['error']['message']) && is_string($data['error']['message'])) {
			return trim($data['error']['message']);
		}

		if (isset($data['error']) && is_string($data['error'])) {
			return trim($data['error']);
		}

		return '';
	}

	/**
	 * Classification shared by every HTTP provider for statuses the subclass did
	 * not recognise.
	 *
	 * @param int    $status  HTTP status code.
	 * @param string $message Upstream error message.
	 * @return string
	 */
	protected function classify_common_error(int $status, string $message): string {
		if ($status === 401 || $status === 403) {
			return 'invalid_api_key';
		}

		if ($status === 429) {
			return self::ERROR_RATE_LIMITED;
		}

		if ($status >= 500) {
			return self::ERROR_UNAVAILABLE;
		}

		$code = AIPS_Resilience_Service::extract_error_code_from_message($message);

		// Never surface the local limiter's code for an upstream response.
		if ($code === '' || $code === 'rate_limit_exceeded') {
			return $status === 400 ? 'invalid_request_error' : self::ERROR_HTTP;
		}

		return $code;
	}

	/**
	 * Remove a Markdown code fence some models wrap around JSON output.
	 *
	 * @param string $text Model output.
	 * @return string
	 */
	protected function strip_code_fences(string $text): string {
		$text = trim($text);

		if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $text, $matches)) {
			return $matches[1];
		}

		return $text;
	}
}

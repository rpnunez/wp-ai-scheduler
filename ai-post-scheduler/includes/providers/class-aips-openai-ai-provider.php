<?php
/**
 * OpenAI Provider
 *
 * Calls the OpenAI Chat Completions API directly with a site-supplied API key.
 * The base URL is configurable, so any OpenAI-compatible endpoint (OpenRouter,
 * Azure OpenAI, Groq, Ollama, LM Studio, ...) can be used as well.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

if (!defined('ABSPATH')) {
	exit;
}

class AIPS_OpenAI_AI_Provider extends AIPS_Abstract_HTTP_AI_Provider {

	/** Official OpenAI API base URL. */
	const DEFAULT_BASE_URL = 'https://api.openai.com/v1';

	/** Model used when no model is configured. */
	const DEFAULT_MODEL = 'gpt-5-mini';

	/** Reasoning effort sent to reasoning models (o-series, gpt-5). */
	const DEFAULT_REASONING_EFFORT = 'low';

	/** Wrapper property used when a non-object schema is sent as structured output. */
	const JSON_WRAPPER_KEY = 'result';

	/** Image model used when none is configured. */
	const DEFAULT_IMAGE_MODEL = 'gpt-image-1';

	/** Image size used when none is configured (landscape suits featured images). */
	const DEFAULT_IMAGE_SIZE = '1536x1024';

	/** Embedding model used when none is configured. */
	const DEFAULT_EMBEDDING_MODEL = 'text-embedding-3-small';

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'openai';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return __('OpenAI API', 'ai-post-scheduler');
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_api_key_option(): string {
		return 'aips_openai_api_key';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_api_key_constant(): string {
		return 'AIPS_OPENAI_API_KEY';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_model_option(): string {
		return 'aips_openai_model';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_default_model(): string {
		/**
		 * Filters the model the OpenAI provider uses when none is configured.
		 *
		 * @param string $model Model id.
		 */
		return (string) apply_filters('aips_openai_default_model', self::DEFAULT_MODEL);
	}

	/**
	 * API base URL without a trailing slash.
	 *
	 * @return string
	 */
	public function get_base_url(): string {
		$url = trim((string) AIPS_Config::get_instance()->get_option('aips_openai_base_url', ''));

		return untrailingslashit($url !== '' ? $url : self::DEFAULT_BASE_URL);
	}

	/**
	 * Whether requests go to OpenAI itself rather than a compatible endpoint.
	 *
	 * @return bool
	 */
	public function is_official_endpoint(): bool {
		$host = wp_parse_url($this->get_base_url(), PHP_URL_HOST);

		return is_string($host) && strtolower($host) === 'api.openai.com';
	}

	/**
	 * {@inheritDoc}
	 *
	 * Structured output (response_format json_schema) is an OpenAI feature that
	 * compatible endpoints implement unevenly, so it is enabled by default only
	 * for the official API; elsewhere the service's text-based JSON path is used.
	 */
	public function supports_native_json(): bool {
		if (!$this->is_available()) {
			return false;
		}

		/**
		 * Filters whether the OpenAI provider uses native structured output.
		 *
		 * @param bool   $supported Default: true for api.openai.com only.
		 * @param string $base_url  Configured base URL.
		 */
		return (bool) apply_filters('aips_openai_native_json', $this->is_official_endpoint(), $this->get_base_url());
	}

	/**
	 * Whether a model id belongs to a reasoning family (o1, o3, o4-mini, gpt-5...).
	 *
	 * Reasoning models reject a non-default temperature and accept reasoning_effort.
	 * Prefixed ids such as OpenRouter's "openai/gpt-5" are matched on the last segment.
	 *
	 * @param string $model Model id.
	 * @return bool
	 */
	public function is_reasoning_model(string $model): bool {
		$segments = explode('/', strtolower($model));
		$name     = (string) end($segments);
		$matches  = (bool) preg_match('/^(o\d|gpt-5)/', $name);

		/**
		 * Filters whether a model is treated as an OpenAI reasoning model.
		 *
		 * @param bool   $matches Default detection result.
		 * @param string $model   Model id.
		 */
		return (bool) apply_filters('aips_openai_is_reasoning_model', $matches, $model);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function build_text_request(string $prompt, array $params, ?array $json_schema): array {
		$model    = $this->resolve_model($params);
		$messages = array();
		$system   = $this->build_system_instruction($params);

		if ($system !== '') {
			$messages[] = array('role' => 'system', 'content' => $system);
		}

		foreach ($this->normalize_history($params['messages'] ?? array()) as $turn) {
			$messages[] = array(
				'role'    => $turn['role'] === AIPS_AI_Conversation::ROLE_MODEL ? 'assistant' : 'user',
				'content' => $turn['text'],
			);
		}

		$messages[] = array('role' => 'user', 'content' => $prompt);

		$body = array(
			'model'    => $model,
			'messages' => $messages,
		);

		$reasoning = $this->is_reasoning_model($model);
		$max       = $this->get_max_tokens($params);

		if ($max !== null) {
			// OpenAI's reasoning models reject max_tokens; most compatible
			// endpoints only understand max_tokens.
			$field = $this->is_official_endpoint() ? 'max_completion_tokens' : 'max_tokens';

			/**
			 * Filters the request field used for the output token cap.
			 *
			 * @param string $field    'max_completion_tokens' or 'max_tokens'.
			 * @param string $model    Model id.
			 * @param string $base_url Configured base URL.
			 */
			$field = (string) apply_filters('aips_openai_max_tokens_field', $field, $model, $this->get_base_url());

			$body[$field] = $max;
		}

		if (isset($params['temperature']) && !$reasoning) {
			$body['temperature'] = (float) $params['temperature'];
		}

		if ($reasoning) {
			/**
			 * Filters the reasoning effort sent to OpenAI reasoning models.
			 *
			 * The AIPS token budgets size max_completion_tokens for the visible
			 * output, and reasoning tokens count against that cap, so a low effort
			 * keeps short components (titles, excerpts) from being truncated.
			 * Return '' to omit the parameter and use the model default.
			 *
			 * @param string $effort 'minimal', 'low', 'medium', 'high', or ''.
			 * @param string $model  Model id.
			 */
			$effort = (string) apply_filters('aips_openai_reasoning_effort', self::DEFAULT_REASONING_EFFORT, $model);

			if ($effort !== '') {
				$body['reasoning_effort'] = $effort;
			}
		}

		if ($json_schema !== null) {
			$body['response_format'] = array(
				'type'        => 'json_schema',
				'json_schema' => array(
					'name'   => 'aips_response',
					'schema' => $this->wrap_schema($json_schema),
					'strict' => false,
				),
			);
		}

		return array(
			'url'     => $this->get_base_url() . '/chat/completions',
			'headers' => array('Authorization' => 'Bearer ' . $this->get_api_key()),
			'body'    => $body,
		);
	}

	/**
	 * Structured output requires an object at the schema root; wrap anything else.
	 *
	 * @param array $schema Caller's schema.
	 * @return array
	 */
	private function wrap_schema(array $schema): array {
		if ($this->is_object_schema($schema)) {
			return $schema;
		}

		return array(
			'type'       => 'object',
			'properties' => array(self::JSON_WRAPPER_KEY => $schema),
			'required'   => array(self::JSON_WRAPPER_KEY),
		);
	}

	/**
	 * @param array $schema JSON schema.
	 * @return bool
	 */
	private function is_object_schema(array $schema): bool {
		return isset($schema['type']) && $schema['type'] === 'object';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function unwrap_json_result(array $decoded, array $schema): ?array {
		if ($this->is_object_schema($schema)) {
			return $decoded;
		}

		if (array_key_exists(self::JSON_WRAPPER_KEY, $decoded)) {
			return is_array($decoded[self::JSON_WRAPPER_KEY]) ? $decoded[self::JSON_WRAPPER_KEY] : null;
		}

		return $decoded;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function parse_text_response(array $data): string {
		$choice  = isset($data['choices'][0]) && is_array($data['choices'][0]) ? $data['choices'][0] : null;
		$message = $choice && isset($choice['message']) && is_array($choice['message']) ? $choice['message'] : array();

		if ($choice === null) {
			throw new Exception(self::ERROR_INVALID_RESPONSE . ': ' . __('OpenAI returned no choices.', 'ai-post-scheduler'));
		}

		if (!empty($message['refusal']) && is_string($message['refusal'])) {
			throw new Exception('content_policy_violation: ' . $message['refusal']);
		}

		$content = isset($message['content']) && is_string($message['content']) ? $message['content'] : '';
		$finish  = isset($choice['finish_reason']) ? (string) $choice['finish_reason'] : '';

		if (trim($content) === '' && $finish === 'length') {
			throw new Exception('context_length_exceeded: ' . __('OpenAI stopped at the output token limit before producing any text. Raise the max token settings or lower the reasoning effort.', 'ai-post-scheduler'));
		}

		if (trim($content) === '' && $finish === 'content_filter') {
			throw new Exception('content_policy_violation: ' . __('OpenAI withheld the response because of its content filter.', 'ai-post-scheduler'));
		}

		return $content;
	}

	/**
	 * {@inheritDoc}
	 *
	 * POST {base}/images/generations. GPT Image models always return base64;
	 * DALL·E models are asked for base64 too, so the result never depends on a
	 * short-lived hosted URL.
	 */
	protected function build_image_request(string $prompt, array $params): array {
		/**
		 * Filters the image model the OpenAI provider uses when none is configured.
		 *
		 * @param string $model Model id.
		 */
		$default = (string) apply_filters('aips_openai_default_image_model', self::DEFAULT_IMAGE_MODEL);
		$model   = $this->resolve_secondary_model($params, 'model', 'aips_openai_image_model', $default);
		$size    = $this->resolve_secondary_model($params, 'size', 'aips_openai_image_size', self::DEFAULT_IMAGE_SIZE);

		$body = array(
			'model'  => $model,
			'prompt' => $prompt,
			'n'      => 1,
			'size'   => $this->map_image_size($model, $size),
		);

		if (stripos($model, 'dall-e') !== false) {
			$body['response_format'] = 'b64_json';
		}

		return array(
			'url'     => $this->get_base_url() . '/images/generations',
			'headers' => array('Authorization' => 'Bearer ' . $this->get_api_key()),
			'body'    => $body,
		);
	}

	/**
	 * Translate the GPT Image size names to the closest size a DALL·E model accepts.
	 *
	 * @param string $model Model id.
	 * @param string $size  Requested size.
	 * @return string
	 */
	private function map_image_size(string $model, string $size): string {
		$model = strtolower($model);

		if (strpos($model, 'dall-e-2') !== false) {
			return '1024x1024';
		}

		if (strpos($model, 'dall-e-3') !== false) {
			$map = array(
				'1536x1024' => '1792x1024',
				'1024x1536' => '1024x1792',
				'auto'      => '1024x1024',
			);

			return isset($map[$size]) ? $map[$size] : $size;
		}

		return $size;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function parse_image_response(array $data): string {
		$image = isset($data['data'][0]) && is_array($data['data'][0]) ? $data['data'][0] : array();

		if (!empty($image['b64_json']) && is_string($image['b64_json'])) {
			$format = isset($data['output_format']) && is_string($data['output_format']) ? strtolower($data['output_format']) : 'png';
			$format = $format === 'jpg' ? 'jpeg' : $format;

			return $this->to_data_uri($image['b64_json'], 'image/' . $format);
		}

		if (!empty($image['url']) && is_string($image['url'])) {
			return $image['url'];
		}

		throw new Exception(self::ERROR_INVALID_RESPONSE . ': ' . __('OpenAI returned no image.', 'ai-post-scheduler'));
	}

	/**
	 * {@inheritDoc}
	 *
	 * POST {base}/embeddings. The model comes from the canonical 'model'
	 * parameter (AIPS_Embeddings_Service fills it from aips_embeddings_model).
	 * 'dimensions' is only sent to text-embedding-3 models; older models reject it.
	 */
	protected function build_embedding_request(string $text, array $params): array {
		$model = isset($params['model']) && trim((string) $params['model']) !== '' ? trim((string) $params['model']) : self::DEFAULT_EMBEDDING_MODEL;
		$body  = array(
			'model' => $model,
			'input' => $text,
		);

		$dimensions = $this->get_embedding_dimensions($params);

		/**
		 * Filters whether the OpenAI provider sends the 'dimensions' parameter.
		 *
		 * @param bool   $send  Default: true for text-embedding-3 models.
		 * @param string $model Embedding model id.
		 */
		$send_dimensions = (bool) apply_filters('aips_openai_send_embedding_dimensions', stripos($model, 'text-embedding-3') !== false, $model);

		if ($dimensions !== null && $send_dimensions) {
			$body['dimensions'] = $dimensions;
		}

		return array(
			'url'     => $this->get_base_url() . '/embeddings',
			'headers' => array('Authorization' => 'Bearer ' . $this->get_api_key()),
			'body'    => $body,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function parse_embedding_response(array $data): array {
		return isset($data['data'][0]['embedding']) && is_array($data['data'][0]['embedding']) ? $data['data'][0]['embedding'] : array();
	}

	/**
	 * {@inheritDoc}
	 */
	protected function classify_error(int $status, array $data, string $message): string {
		$code = isset($data['error']['code']) && is_string($data['error']['code']) ? $data['error']['code'] : '';
		$type = isset($data['error']['type']) && is_string($data['error']['type']) ? $data['error']['type'] : '';

		if ($code === 'insufficient_quota' || $type === 'insufficient_quota') {
			return 'insufficient_quota';
		}

		// Image prompts rejected by the safety system.
		if (in_array($code, array('moderation_blocked', 'content_policy_violation'), true) || stripos($message, 'safety system') !== false) {
			return 'content_policy_violation';
		}

		if ($code === 'invalid_api_key' || $status === 401) {
			return 'invalid_api_key';
		}

		if ($code === 'model_not_found' || $status === 404) {
			return 'model_not_found';
		}

		if ($code === 'context_length_exceeded') {
			return 'context_length_exceeded';
		}

		// OpenAI's own 429 code is 'rate_limit_exceeded' — the same string as the
		// local limiter's non-fault code — so it must be remapped, never passed on.
		if ($status === 429) {
			return self::ERROR_RATE_LIMITED;
		}

		return $this->classify_common_error($status, $message);
	}
}

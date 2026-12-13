<?php
/**
 * Google Gemini Provider
 *
 * Calls the Gemini API (generateContent) directly with a site-supplied API key.
 * The key travels in the x-goog-api-key header, never in the URL, so it cannot
 * leak into proxy, server or error logs.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Gemini_AI_Provider extends AIPS_Abstract_HTTP_AI_Provider {

	/** Gemini API base URL. */
	const API_BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';

	/** Model used when no model is configured. */
	const DEFAULT_MODEL = 'gemini-2.5-flash';

	/** Image model used when none is configured (an image-capable Gemini model). */
	const DEFAULT_IMAGE_MODEL = 'gemini-2.5-flash-image';

	/** Aspect ratio requested for generated images (landscape suits featured images). */
	const DEFAULT_IMAGE_ASPECT_RATIO = '16:9';

	/** Embedding model used when none is configured. */
	const DEFAULT_EMBEDDING_MODEL = 'gemini-embedding-001';

	/** Finish reasons meaning the response was withheld for policy reasons. */
	const BLOCKED_FINISH_REASONS = array('SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII', 'RECITATION', 'IMAGE_SAFETY');

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'gemini';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return __('Google Gemini API', 'ai-post-scheduler');
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_api_key_option(): string {
		return 'aips_gemini_api_key';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_api_key_constant(): string {
		return 'AIPS_GEMINI_API_KEY';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_model_option(): string {
		return 'aips_gemini_model';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_default_model(): string {
		/**
		 * Filters the model the Gemini provider uses when none is configured.
		 *
		 * @param string $model Model id.
		 */
		return (string) apply_filters('aips_gemini_default_model', self::DEFAULT_MODEL);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function resolve_model(array $params): string {
		// Accept the resource-name form ("models/gemini-2.5-flash") as well.
		return $this->strip_models_prefix(parent::resolve_model($params));
	}

	/**
	 * {@inheritDoc}
	 */
	protected function build_text_request(string $prompt, array $params, ?array $json_schema): array {
		$model    = $this->resolve_model($params);
		$contents = array();

		foreach ($this->normalize_history($params['messages'] ?? array()) as $turn) {
			$contents[] = array(
				'role'  => $turn['role'],
				'parts' => array(array('text' => $turn['text'])),
			);
		}

		$contents[] = array(
			'role'  => 'user',
			'parts' => array(array('text' => $prompt)),
		);

		$body   = array('contents' => $contents);
		$system = $this->build_system_instruction($params);

		if ($system !== '') {
			$body['system_instruction'] = array('parts' => array(array('text' => $system)));
		}

		$config = array();

		if (isset($params['temperature'])) {
			$config['temperature'] = (float) $params['temperature'];
		}

		$max = $this->get_max_tokens($params);

		if ($max !== null) {
			$config['maxOutputTokens'] = $max;
		}

		if ($json_schema !== null) {
			$config['responseMimeType']   = 'application/json';
			$config['responseJsonSchema'] = $json_schema;
		}

		if (!empty($config)) {
			$body['generationConfig'] = $config;
		}

		return array(
			'url'     => self::API_BASE_URL . '/models/' . rawurlencode($model) . ':generateContent',
			'headers' => array('x-goog-api-key' => $this->get_api_key()),
			'body'    => $body,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function parse_text_response(array $data): string {
		if (!empty($data['promptFeedback']['blockReason'])) {
			/* translators: %s: Gemini block reason, e.g. SAFETY. */
			throw new Exception('content_policy_violation: ' . sprintf(__('Gemini blocked the prompt (%s).', 'ai-post-scheduler'), (string) $data['promptFeedback']['blockReason']));
		}

		$candidate = isset($data['candidates'][0]) && is_array($data['candidates'][0]) ? $data['candidates'][0] : null;

		if ($candidate === null) {
			throw new Exception(self::ERROR_INVALID_RESPONSE . ': ' . __('Gemini returned no candidates.', 'ai-post-scheduler'));
		}

		// Thinking models return thought summaries as separate parts; only the
		// non-thought text parts are the answer.
		$text  = '';
		$parts = isset($candidate['content']['parts']) && is_array($candidate['content']['parts']) ? $candidate['content']['parts'] : array();

		foreach ($parts as $part) {
			if (!is_array($part) || !empty($part['thought']) || !isset($part['text']) || !is_string($part['text'])) {
				continue;
			}

			$text .= $part['text'];
		}

		$finish = isset($candidate['finishReason']) ? (string) $candidate['finishReason'] : '';

		if (trim($text) === '' && in_array($finish, self::BLOCKED_FINISH_REASONS, true)) {
			/* translators: %s: Gemini finish reason, e.g. SAFETY. */
			throw new Exception('content_policy_violation: ' . sprintf(__('Gemini withheld the response (%s).', 'ai-post-scheduler'), $finish));
		}

		if (trim($text) === '' && $finish === 'MAX_TOKENS') {
			throw new Exception('context_length_exceeded: ' . __('Gemini stopped at the output token limit before producing any text. Raise the max token settings.', 'ai-post-scheduler'));
		}

		return $text;
	}

	/**
	 * Strip the "models/" resource-name prefix from a model id.
	 *
	 * @param string $model Model id.
	 * @return string
	 */
	private function strip_models_prefix(string $model): string {
		return strpos($model, 'models/') === 0 ? substr($model, strlen('models/')) : $model;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Uses generateContent on an image-capable Gemini model with IMAGE output.
	 * Imagen models (which use the separate :predict endpoint) are not supported.
	 */
	protected function build_image_request(string $prompt, array $params): array {
		/**
		 * Filters the image model the Gemini provider uses when none is configured.
		 *
		 * @param string $model Model id.
		 */
		$default = (string) apply_filters('aips_gemini_default_image_model', self::DEFAULT_IMAGE_MODEL);
		$model   = $this->strip_models_prefix($this->resolve_secondary_model($params, 'model', 'aips_gemini_image_model', $default));

		$config = array('responseModalities' => array('IMAGE'));

		/**
		 * Filters the aspect ratio requested from Gemini image models.
		 *
		 * Return '' to omit imageConfig for models that do not accept it.
		 *
		 * @param string $ratio Aspect ratio, e.g. '16:9'.
		 * @param string $model Image model id.
		 */
		$ratio = (string) apply_filters('aips_gemini_image_aspect_ratio', self::DEFAULT_IMAGE_ASPECT_RATIO, $model);

		if ($ratio !== '') {
			$config['imageConfig'] = array('aspectRatio' => $ratio);
		}

		return array(
			'url'     => self::API_BASE_URL . '/models/' . rawurlencode($model) . ':generateContent',
			'headers' => array('x-goog-api-key' => $this->get_api_key()),
			'body'    => array(
				'contents'         => array(
					array(
						'role'  => 'user',
						'parts' => array(array('text' => $prompt)),
					),
				),
				'generationConfig' => $config,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function parse_image_response(array $data): string {
		if (!empty($data['promptFeedback']['blockReason'])) {
			/* translators: %s: Gemini block reason, e.g. SAFETY. */
			throw new Exception('content_policy_violation: ' . sprintf(__('Gemini blocked the prompt (%s).', 'ai-post-scheduler'), (string) $data['promptFeedback']['blockReason']));
		}

		$candidate = isset($data['candidates'][0]) && is_array($data['candidates'][0]) ? $data['candidates'][0] : array();
		$parts     = isset($candidate['content']['parts']) && is_array($candidate['content']['parts']) ? $candidate['content']['parts'] : array();
		$text      = '';

		foreach ($parts as $part) {
			if (!is_array($part)) {
				continue;
			}

			// REST responses use camelCase; tolerate snake_case as well.
			$inline = isset($part['inlineData']) ? $part['inlineData'] : (isset($part['inline_data']) ? $part['inline_data'] : null);

			if (is_array($inline) && !empty($inline['data']) && is_string($inline['data'])) {
				$mime = isset($inline['mimeType']) ? (string) $inline['mimeType'] : (isset($inline['mime_type']) ? (string) $inline['mime_type'] : 'image/png');

				return $this->to_data_uri($inline['data'], $mime);
			}

			if (empty($part['thought']) && isset($part['text']) && is_string($part['text'])) {
				$text .= $part['text'];
			}
		}

		$finish = isset($candidate['finishReason']) ? (string) $candidate['finishReason'] : '';

		if (in_array($finish, self::BLOCKED_FINISH_REASONS, true)) {
			/* translators: %s: Gemini finish reason, e.g. IMAGE_SAFETY. */
			throw new Exception('content_policy_violation: ' . sprintf(__('Gemini withheld the image (%s).', 'ai-post-scheduler'), $finish));
		}

		$message = __('Gemini returned no image. Check that the Gemini image model supports image output.', 'ai-post-scheduler');

		if (trim($text) !== '') {
			$message .= ' ' . sprintf(
				/* translators: %s: start of the model's text reply. */
				__('Model reply: %s', 'ai-post-scheduler'),
				function_exists('mb_substr') ? mb_substr(trim($text), 0, 200) : substr(trim($text), 0, 200)
			);
		}

		throw new Exception(self::ERROR_INVALID_RESPONSE . ': ' . $message);
	}

	/**
	 * {@inheritDoc}
	 *
	 * The canonical 'model' comes from the shared aips_embeddings_model setting,
	 * whose default is an OpenAI model. OpenAI model names are ignored here in
	 * favour of the Gemini embeddings setting.
	 */
	protected function build_embedding_request(string $text, array $params): array {
		$model = isset($params['model']) ? $this->strip_models_prefix(trim((string) $params['model'])) : '';

		if ($model === '' || preg_match('/^text-embedding-(3|ada)/i', $model)) {
			$model = $this->strip_models_prefix($this->resolve_secondary_model(array(), 'model', 'aips_gemini_embeddings_model', self::DEFAULT_EMBEDDING_MODEL));
		}

		$body = array(
			'content' => array('parts' => array(array('text' => $text))),
		);

		$dimensions = $this->get_embedding_dimensions($params);

		if ($dimensions !== null) {
			$body['outputDimensionality'] = $dimensions;
		}

		return array(
			'url'     => self::API_BASE_URL . '/models/' . rawurlencode($model) . ':embedContent',
			'headers' => array('x-goog-api-key' => $this->get_api_key()),
			'body'    => $body,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Gemini only normalises full-size (3072) vectors, so truncated outputs are
	 * L2-normalised here to keep dot-product and cosine comparisons consistent.
	 */
	protected function parse_embedding_response(array $data): array {
		$values = isset($data['embedding']['values']) && is_array($data['embedding']['values']) ? $data['embedding']['values'] : array();

		$norm = 0.0;

		foreach ($values as $value) {
			if (!is_int($value) && !is_float($value)) {
				return $values;
			}

			$norm += $value * $value;
		}

		if ($norm <= 0.0) {
			return $values;
		}

		$norm = sqrt($norm);

		return array_map(static function($value) use ($norm) {
			return $value / $norm;
		}, $values);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Gemini's error.code is the bare HTTP status; error.status carries the
	 * meaningful gRPC-style reason.
	 */
	protected function classify_error(int $status, array $data, string $message): string {
		$reason = isset($data['error']['status']) && is_string($data['error']['status']) ? $data['error']['status'] : '';

		if (in_array($reason, array('UNAUTHENTICATED', 'PERMISSION_DENIED'), true) || stripos($message, 'API key not valid') !== false) {
			return 'invalid_api_key';
		}

		// Gemini reports per-minute throttling with "You exceeded your current
		// quota" text, which the shared message patterns would classify as a hard
		// quota and open the circuit breaker. Treat it as retryable throttling.
		if ($reason === 'RESOURCE_EXHAUSTED' || $status === 429) {
			return self::ERROR_RATE_LIMITED;
		}

		if ($reason === 'NOT_FOUND' || $status === 404) {
			return 'model_not_found';
		}

		if ($reason === 'FAILED_PRECONDITION') {
			return 'billing_not_active';
		}

		if ($reason === 'INVALID_ARGUMENT' || $status === 400) {
			if (stripos($message, 'token') !== false && (stripos($message, 'exceed') !== false || stripos($message, 'limit') !== false)) {
				return 'context_length_exceeded';
			}

			return 'invalid_request_error';
		}

		return $this->classify_common_error($status, $message);
	}
}

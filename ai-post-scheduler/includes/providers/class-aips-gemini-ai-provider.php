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
		$model = parent::resolve_model($params);

		// Accept the resource-name form ("models/gemini-2.5-flash") as well.
		return strpos($model, 'models/') === 0 ? substr($model, strlen('models/')) : $model;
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

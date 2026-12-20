<?php
/**
 * AI Request Options Builder
 *
 * Normalizes and builds canonical AI request options, computes output token
 * budgets, expands conversational transcripts, and isolates internal
 * submission-tracking callbacks from provider payloads and audit logs.
 *
 * @package AI_Post_Scheduler
 * @since   3.8.1
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_AI_Request_Options_Builder
 *
 * Extracted from AIPS_AI_Service to keep request-option canonicalization and
 * token-budget calculation decoupled from provider transport and resilience.
 */
class AIPS_AI_Request_Options_Builder {

	/**
	 * Minimum provider output allowance for short-form requests.
	 *
	 * Reasoning-capable models may count hidden reasoning tokens against
	 * max_tokens before emitting the title or excerpt. The administrator's
	 * per-type setting remains the desired visible-output budget; this floor
	 * supplies transport headroom and is still bounded by the global hard cap.
	 */
	public const SHORT_FORM_MIN_TOKENS = 1200;

	/**
	 * Request types subject to the post generation parameter policy.
	 */
	private const POST_REQUEST_TYPES = array(
		'content',
		'content_preview',
		'title',
		'slug',
		'excerpt',
		'content_variants',
		'title_variants',
		'slug_variants',
		'excerpt_variants',
		'post_metadata',
		'post_image_prompt_recovery',
		'post_ai_variables',
	);

	/**
	 * Optional canonical query option keys forwarded to providers.
	 */
	public const OPTIONAL_QUERY_OPTION_KEYS = array(
		'context',
		'instructions',
		'messages',
		'env_id',
		'embeddings_env_id',
		'max_results',
		'api_key',
	);

	/**
	 * Configuration manager.
	 *
	 * @var mixed
	 */
	private $config;

	/**
	 * Initialize the request options builder.
	 *
	 * @param mixed $config Configuration manager. Defaults to AIPS_Config::get_instance().
	 */
	public function __construct($config = null) {
		$this->config = $config ?: AIPS_Config::get_instance();
	}

	/**
	 * Extract and wrap the internal submission callback before logging or preparing options.
	 *
	 * Returns an idempotent Closure that invokes the caller's `_aips_on_submission`
	 * callback at most once, while removing the internal key from `$options`.
	 *
	 * @param array $options Request options array (modified in place).
	 * @return Closure Idempotent submission callback.
	 */
	public function take_submission_callback(array &$options): Closure {
		$callback = isset($options['_aips_on_submission']) ? $options['_aips_on_submission'] : null;
		unset($options['_aips_on_submission']);
		$submitted = false;
		return static function () use ($callback, &$submitted) {
			if (!$submitted) {
				$submitted = true;
				if (is_callable($callback)) {
					$callback();
				}
			}
		};
	}

	/**
	 * Prepare and normalize AI generation options.
	 *
	 * Merges user-provided options with defaults from plugin settings.
	 * When the caller has not explicitly set max_tokens / maxTokens, the value
	 * is calculated dynamically via calculate_max_tokens() based on the prompt
	 * and request type.
	 *
	 * @param array|string $options User-provided options.
	 * @param string       $prompt  The prompt that will be sent to the AI (used for dynamic token calculation).
	 * @return array Normalized options array ready for provider consumption.
	 */
	public function prepare_options($options, $prompt = '') {
		$ai_config = $this->config->get_ai_config();

		$default_options = array(
			'env_id'      => $ai_config['env_id'],
			'temperature' => $ai_config['temperature'],
		);

		$options = wp_parse_args($options);

		// Accept legacy 'envId' from callers; canonicalize to 'env_id'.
		if (isset($options['envId']) && !isset($options['env_id'])) {
			$options['env_id'] = $options['envId'];
		}

		$options = wp_parse_args($options, $default_options);
		$params  = array();

		if (!empty($options['model'])) {
			$params['model'] = $options['model'];
		}

		if (!empty($options['env_id'])) {
			$params['env_id'] = $options['env_id'];
		}

		$request_type       = $options['request_type'] ?? null;
		$is_post_generation = in_array($request_type, self::POST_REQUEST_TYPES, true);
		if ($is_post_generation) {
			$params['post_generation'] = true;
		}

		// Accept the legacy camelCase name. An explicit post cap still respects the site ceiling.
		$explicit_max_tokens = $options['max_tokens'] ?? $options['maxTokens'] ?? null;
		if ($explicit_max_tokens === null) {
			$params['max_tokens'] = $this->calculate_max_tokens($prompt, $request_type ?? 'content');
		} elseif ($is_post_generation) {
			$params['max_tokens'] = AIPS_Token_Budget::clamp((int) $explicit_max_tokens, 1, $this->get_site_ceiling());
		} else {
			$params['max_tokens'] = $explicit_max_tokens;
		}

		if (isset($options['temperature'])) {
			$params['temperature'] = $options['temperature'];
		}

		// Forward optional advanced canonical keys; providers translate them to
		// their native API as needed.
		foreach (self::OPTIONAL_QUERY_OPTION_KEYS as $key) {
			// env_id is already handled above.
			if ('env_id' === $key) {
				continue;
			}

			if (isset($options[$key])) {
				$params[$key] = $options[$key];
			}
		}

		// Pass through a JSON schema for providers that support native structured JSON.
		if (isset($options['json_schema'])) {
			$params['json_schema'] = $options['json_schema'];
		}

		// Expand a conversation transcript into the canonical 'messages' payload.
		// Providers that report supports_conversation() === false simply ignore it,
		// so callers never need to branch on provider capability when forwarding.
		if (isset($options['conversation']) && $options['conversation'] instanceof AIPS_AI_Conversation) {
			if (!$options['conversation']->is_empty()) {
				$params['messages'] = $options['conversation']->to_array();
			}
		}

		return $params;
	}

	/**
	 * Calculate the appropriate maxTokens for an AI request.
	 *
	 * maxTokens is an output-only cap on every backend the plugin supports (Meow
	 * forwards it verbatim; the WordPress AI Client maps it to the model config's
	 * maxTokens). The budget is therefore derived purely from the expected output
	 * size for the request type, plus a 25% safety buffer, capped at the
	 * configured aips_max_tokens_limit setting. Title and excerpt calls also
	 * receive a short-form minimum so reasoning-capable models cannot consume
	 * the complete allowance before returning the visible response.
	 *
	 * The prompt length is deliberately NOT part of this figure. Adding it made a
	 * long prompt silently raise the response allowance well above the configured
	 * per-type budget, and would make the same request shrink once conversational
	 * generation moves the article out of the prompt and into the transcript.
	 *
	 * @param string     $prompt Unused; retained so the signature stays compatible
	 *                           with callers and the request-type dispatch below.
	 * @param string|int $type   Request type: 'title', 'slug', 'excerpt', 'content', or a
	 *                           custom integer expected-output token count. Unknown
	 *                           string types fall back to 'content' sizing. Slug uses
	 *                           the title token budget.
	 * @return int The calculated maxTokens value (always >= 1).
	 */
	public function calculate_max_tokens($prompt, $type = 'content') {
		$minimum_tokens = 1;

		// Determine the expected output token requirement for this request type.
		if (is_int($type) && $type > 0) {
			// Caller supplied a custom output token count as the base.
			$output_tokens = $type;
		} else {
			switch ($type) {
				case 'title':
				case 'slug':
					// Short titles: ~10-20 words.
					$output_tokens  = (int) $this->config->get_option('aips_max_tokens_title');
					$minimum_tokens = self::SHORT_FORM_MIN_TOKENS;
					break;
				case 'excerpt':
					// 2-3 sentence summary: ~50-75 words.
					$output_tokens  = (int) $this->config->get_option('aips_max_tokens_excerpt');
					$minimum_tokens = self::SHORT_FORM_MIN_TOKENS;
					break;
				case 'content':
				default:
					// Previews and variants retain the existing content budget until tuned separately.
					$output_tokens = (int) $this->config->get_option('aips_max_tokens_content');
					break;
			}

			// Option values can be empty or zero after sanitization/casting.
			// Ensure a minimum non-zero output budget for calculation safety.
			$output_tokens = max(1, $output_tokens);
		}

		return AIPS_Token_Budget::calculate(
			$prompt,
			$output_tokens,
			array(
				'buffer_ratio'          => 0.25,
				'minimum_tokens'        => $minimum_tokens,
				'maximum_tokens'        => $this->get_site_ceiling(),
				'include_prompt_tokens' => false,
			)
		);
	}

	/**
	 * Get the configured output ceiling. Zero disables the site ceiling.
	 */
	private function get_site_ceiling(): int {
		return max(0, (int) $this->config->get_option('aips_max_tokens_limit'));
	}
}

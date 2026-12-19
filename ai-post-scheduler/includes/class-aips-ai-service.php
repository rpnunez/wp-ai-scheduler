<?php
/**
 * AI Service Layer
 *
 * Abstracts AI provider interactions and provides a clean interface for AI
 * operations. Separates AI communication logic from content generation
 * orchestration; the raw transport is delegated to the active
 * AIPS_AI_Provider_Interface implementation.
 *
 * @package AI_Post_Scheduler
 * @since 1.4.0
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Class AIPS_AI_Service
 *
 * Provides AI content generation capabilities through the active AI provider.
 * Handles error recovery, logging, and provides a consistent interface for AI operations.
 */
class AIPS_AI_Service implements AIPS_AI_Service_Interface {

	/**
	 * Minimum provider output allowance for short-form requests.
	 *
	 * Reasoning-capable models may count hidden reasoning tokens against
	 * max_tokens before emitting the title or excerpt. The administrator's
	 * per-type setting remains the desired visible-output budget; this floor
	 * supplies transport headroom and is still bounded by the global hard cap.
	 */
	private const SHORT_FORM_MIN_TOKENS = 1200;

    /**
     * @var AIPS_AI_Provider_Interface Active AI transport provider
     */
    private $provider;

    /**
     * @var AIPS_Logger_Interface Logger instance
     */
    private $logger;
    
    /**
     * @var array Array to store AI call logs for debugging
     */
    private $call_log;
    
    /**
     * @var AIPS_Config Configuration manager
     */
    private $config;
    
    /**
     * @var AIPS_Resilience_Service Resilience service
     */
    private $resilience_service;

    /**
     * Optional canonical query option keys forwarded to providers.
     */
    private const OPTIONAL_QUERY_OPTION_KEYS = array(
        'context',
        'instructions',
        'messages',
        'env_id',
        'embeddings_env_id',
        'max_results',
        'api_key',
    );
    
    /**
     * Initialize the AI Service.
     *
     * @param AIPS_Logger_Interface|null       $logger             Logger.
     * @param mixed                            $config             Config manager.
     * @param mixed                            $resilience_service Resilience service.
     * @param AIPS_AI_Provider_Interface|null  $provider           AI transport provider.
     *                                                             Defaults to the
     *                                                             provider chosen by
     *                                                             AIPS_AI_Provider_Factory.
     */
    public function __construct(?AIPS_Logger_Interface $logger = null, $config = null, $resilience_service = null, ?AIPS_AI_Provider_Interface $provider = null) {
        if ($logger) {
            $this->logger = $logger;
        } else {
            $container = AIPS_Container::get_instance();
            if ($container->has(AIPS_Logger_Interface::class)) {
                $this->logger = $container->make(AIPS_Logger_Interface::class);
            } else {
                $this->logger = AIPS_Logger::instance();
            }
        }
        $this->config = $config ?: AIPS_Config::get_instance();
        $this->resilience_service = $resilience_service ?: new AIPS_Resilience_Service($this->logger, $this->config);
        $this->provider = $provider ?: AIPS_AI_Provider_Factory::create();

        $this->call_log = array();
    }

    /**
     * Get the active AI provider.
     *
     * @return AIPS_AI_Provider_Interface
     */
    private function get_ai_engine() {
        return $this->provider;
    }

    /**
     * Check if an AI provider is available and ready to use.
     *
     * @return bool True if a provider is available, false otherwise.
     */
    public function is_available() {
        return $this->provider->is_available();
    }
    
    /**
     * Generate text content using AI.
     *
     * Sends a text prompt to the AI Engine and returns the generated content.
     * Includes retry logic, circuit breaker, and rate limiting.
     *
     * @param string $prompt  The prompt to send to the AI.
     * @param array  $options Optional. AI generation options (model, max_tokens, temperature).
     * @return string|WP_Error The generated content or WP_Error on failure.
     */
    public function generate_text($prompt, $options = array()) {
        $on_submission = $this->take_submission_callback($options);
        if (!$this->provider->is_available()) {
            $error = new WP_Error('ai_unavailable', __('The selected AI provider is not available.', 'ai-post-scheduler'));
            $this->log_call('text', $prompt, $options, $error);
            $this->emit_integration_error_notification('text', $error, $options);
            return $error;
        }

        $params = $this->prepare_options($options, $prompt, 'text');

        $log_context = array(
            'model' => isset($params['model']) ? $params['model'] : '',
            'max_tokens' => isset($params['maxTokens']) ? $params['maxTokens'] : ( isset($params['max_tokens']) ? $params['max_tokens'] : '' ),
            'temperature' => isset($params['temperature']) ? $params['temperature'] : '',
            'prompt_length' => is_string($prompt) ? strlen($prompt) : 0,
            'has_prompt' => !empty($prompt),
        );

        if (defined('AIPS_AI_DEBUG_LOG_PROMPTS') && AIPS_AI_DEBUG_LOG_PROMPTS) {
            $prompt_preview = is_string($prompt) ? substr($prompt, 0, 500) : '';

            if (is_string($prompt) && strlen($prompt) > 500) {
                $prompt_preview .= '... [truncated]';
            }

            $log_context['prompt_preview'] = $prompt_preview;
            $log_context['options_keys'] = array_keys($options);
            $log_context['params_keys'] = array_keys($params);
        }

        $this->logger->addSeparator('[AIPS_AI_Service->generate_text] New AI Text Generation Request');
        $this->logger->log(
            'Calling AI Engine for text generation: ' . wp_json_encode($log_context),
            'info'
        );
        
        // Execute safely with retry, circuit breaker, and rate limiting.
        // CB state (record_failure / record_success) is managed by execute_safely — do NOT
        // call those methods inside this closure.
        $result = $this->resilience_service->execute_safely(function() use ($prompt, $options, $params, $on_submission) {
            try {
                $on_submission();
                $result = $this->provider->generate_text($prompt, $params);

                $this->logger->log('Received response from provider text generation', 'debug', array(
                    'response' => $result,
                ));

                if ($result && !empty($result)) {
                    $this->log_call('text', $prompt, $options, null, $result);
                    return $result;
                }

                $error = new WP_Error('empty_response', __('AI Engine returned an empty response.', 'ai-post-scheduler'));
                $this->log_call('text', $prompt, $options, $error);
                return $error;

            } catch (Exception $e) {
                $provider_code = $this->provider->extract_error_code($e->getMessage());
                $error = new WP_Error($provider_code ?: 'generation_failed', $e->getMessage());
                $this->log_call('text', $prompt, $options, $error);
                return $error;
            }
        }, 'text', $prompt, $options);

        // Log resilience failures (circuit breaker, rate limit)
        if (is_wp_error($result)) {
            $code = $result->get_error_code();
            
            if (in_array($code, array('circuit_breaker_open', 'rate_limit_exceeded'), true)) {
                $this->log_call('text', $prompt, $options, $result);
                $this->emit_quota_alert_notification('text', $result, $options);
            }
        }

        return $result;
    }
    
    /**
     * Generate structured JSON data using AI.
     *
     * Uses AI Engine's simpleJsonQuery method for structured data generation.
     * This is particularly useful for generating lists, topics, or any structured data
     * that needs to be reliably parsed as JSON.
     *
     * @param string $prompt  The prompt to send to the AI.
     * @param array  $options Optional. AI generation options (model, max_tokens, temperature).
     * @return array|WP_Error The parsed JSON data as an array, or WP_Error on failure.
     */
    public function generate_json($prompt, $options = array()) {
        $on_submission = $this->take_submission_callback($options);
        $available = $this->provider->is_available();

        $this->logger->log(
            sprintf(
                'Attempting to generate JSON with AI provider. AI available: %s',
                $available ? 'Yes' : 'No'
             ),
             'info'
        );

        // If no provider is available, log and emit notification, then return error.
        if (!$available) {
            $this->logger->log('AI provider is not available.', 'error');

            $error = new WP_Error('ai_unavailable', __('The selected AI provider is not available.', 'ai-post-scheduler'));

            $this->log_call('json', $prompt, $options, $error);
            $this->emit_integration_error_notification('json', $error, $options);

            return $error;
        }

        // If the provider has no native structured-JSON path, fall back to text-based JSON.
        if (!$this->provider->supports_native_json()) {
            $this->logger->log('Using fallback JSON generation (native JSON not supported)', 'info');

            return $this->fallback_json_generation($prompt, $options + array('_aips_on_submission' => $on_submission));
        }

        $params = $this->prepare_options($options, $prompt, 'json');
        
        // Execute safely with retry, circuit breaker, and rate limiting.
        // CB state is managed by execute_safely — do NOT call record_failure / record_success
        // inside this closure.
        // The closure must NOT invoke fallback_json_generation() because that method calls
        // generate_text() → execute_safely(), creating a nested resilience context inside a
        // retry iteration.  Instead, return WP_Error('json_query_unavailable', …) as a
        // sentinel so the caller can invoke the fallback after execute_safely() returns.
        $result = $this->resilience_service->execute_safely(function() use ($prompt, $options, $params, $on_submission) {
            try {
                // Use the provider's native structured-JSON path. It returns a
                // decoded array, or null to request the text-based fallback.
                $on_submission();
                $result = $this->provider->generate_json($prompt, $params);

                if ($result === null) {
                    $this->logger->log('Provider requested text-based JSON fallback', 'info');

                    return new WP_Error('json_query_unavailable', __('Native JSON generation unavailable.', 'ai-post-scheduler'));
                }

                $this->logger->log('AI provider JSON response: ' . print_r($result, true), 'debug');

                if (empty($result)) {
                    $error = new WP_Error('empty_response', __('AI Engine returned an empty JSON response.', 'ai-post-scheduler'));

                    $this->logger->log('AI provider returned an empty native JSON response.', 'error');

                    $this->log_call('json', $prompt, $options, $error);

                    return $error;
                }
                
                // Validate that we got valid JSON data
                if (!is_array($result)) {
                    $error = new WP_Error('invalid_json', __('AI Engine did not return valid JSON data.', 'ai-post-scheduler'));

                    $this->logger->log('AI provider returned invalid native JSON data.', 'error', array(
                        'response_preview' => substr(print_r($result, true), 0, 200),
                    ));

                    $this->log_call('json', $prompt, $options, $error);

                    return $error;
                }
                
                $this->log_call('json', $prompt, $options, null, wp_json_encode($result));

                return $result;
            } catch (Exception $e) {
                // Extract the provider error code from the message.
                // If a known provider code is found, propagate it so the retry loop can classify
                // it (permanent codes abort immediately; others are retried normally).
                // If the exception is not a recognisable provider error (e.g. the method itself
                // rejected the params), return the 'json_query_unavailable' sentinel so the
                // caller triggers the text-based fallback path outside this closure.
                $provider_code = $this->provider->extract_error_code($e->getMessage());

                if ($provider_code !== '') {
                    $error = new WP_Error($provider_code, $e->getMessage());
                    $this->log_call('json', $prompt, $options, $error);
                    return $error;
                }

                $this->logger->log('Native JSON generation failed with non-provider error, will try fallback: ' . $e->getMessage(), 'warning');

                return new WP_Error('json_query_unavailable', $e->getMessage());
            }
        }, 'json', $prompt, $options);

        // If simpleJsonQuery failed with a non-provider error, fall back to text-based JSON
        // generation.  The fallback calls generate_text() which runs its own execute_safely()
        // pass — no nesting within the retry closure above.
        if (is_wp_error($result) && $result->get_error_code() === 'json_query_unavailable') {
            $this->logger->log('Falling back to text-based JSON generation after simpleJsonQuery failure', 'info');
            return $this->fallback_json_generation($prompt, $options + array('_aips_on_submission' => $on_submission));
        }

        // Log resilience failures (circuit breaker, rate limit)
        if (is_wp_error($result)) {
            $code = $result->get_error_code();

            if (in_array($code, array('circuit_breaker_open', 'rate_limit_exceeded'), true)) {
                $this->log_call('json', $prompt, $options, $result);
                $this->emit_quota_alert_notification('json', $result, $options);
            }
        }

        return $result;
    }
    
    /**
     * Fallback JSON generation using text query with JSON parsing.
     *
     * Used when simpleJsonQuery is not available. Generates text and parses as JSON.
     *
     * @param string $prompt  The prompt to send to the AI.
     * @param array  $options Optional. AI generation options.
     * @return array|WP_Error The parsed JSON data or WP_Error on failure.
     */
    private function fallback_json_generation($prompt, $options = array()) {
        $this->logger->log('Using fallback JSON generation (simpleJsonQuery not available)', 'info');

        return $this->generate_json_from_text($prompt, $options);
    }

    /**
     * Generate JSON via text completion with robust extraction.
     *
     * This path intentionally does not rely on simpleJsonQuery(). Retries,
     * rate limiting, and circuit-breaker behavior are delegated to
     * AIPS_Resilience_Service::execute_safely().
     *
     * @param string $prompt  Prompt instructing JSON output.
     * @param array  $options Optional generation options.
     * @return array|WP_Error
     */
    public function generate_json_from_text($prompt, $options = array()) {
        $on_submission = $this->take_submission_callback($options);
        if (!$this->provider->is_available()) {
            $error = new WP_Error('ai_unavailable', __('The selected AI provider is not available.', 'ai-post-scheduler'));
            $this->log_call('json', $prompt, $options, $error);
            $this->emit_integration_error_notification('json', $error, $options);
            return $error;
        }

        $params = $this->prepare_options($options, $prompt, 'json');

        $log_context = array(
            'model'         => isset($params['model']) ? $params['model'] : '',
            'max_tokens'    => isset($params['maxTokens']) ? $params['maxTokens'] : (isset($params['max_tokens']) ? $params['max_tokens'] : ''),
            'temperature'   => isset($params['temperature']) ? $params['temperature'] : '',
            'prompt_length' => is_string($prompt) ? strlen($prompt) : 0,
            'has_prompt'    => !empty($prompt),
        );

        if (defined('AIPS_AI_DEBUG_LOG_PROMPTS') && AIPS_AI_DEBUG_LOG_PROMPTS) {
            $prompt_preview = is_string($prompt) ? substr($prompt, 0, 500) : '';

            if (is_string($prompt) && strlen($prompt) > 500) {
                $prompt_preview .= '... [truncated]';
            }

            $log_context['prompt_preview'] = $prompt_preview;
            $log_context['params_keys']    = array_keys($params);
        }

        $this->logger->log('Calling AI Engine for text-based JSON generation: ' . wp_json_encode($log_context), 'info');

        $result = $this->resilience_service->execute_safely(function() use ($prompt, $options, $params, $on_submission) {
            try {
                $on_submission();
                $text_response = $this->provider->generate_text($prompt, $params);

                if (!$text_response || empty($text_response)) {
                    $error = new WP_Error('empty_response', __('AI Engine returned an empty response.', 'ai-post-scheduler'));
                    $this->log_call('json', $prompt, $options, $error);
                    return $error;
                }

                $data = AIPS_JSON_Extractor::decode_json_response((string) $text_response);

                if (is_wp_error($data)) {
                    $error = new WP_Error('json_parse_error', $data->get_error_message());

                    $this->logger->log('JSON extraction failed for text-based JSON generation.', 'error', array(
                        'response_preview' => substr((string) $text_response, 0, 220),
                        'response_full' => (string) $text_response,
                    ));

                    $this->log_call('json', $prompt, $options, $error);

                    return $error;
                }

                $this->log_call('json', $prompt, $options, null, wp_json_encode($data));

                return $data;
            } catch (Exception $e) {
                $provider_code = $this->provider->extract_error_code($e->getMessage());
                $error = new WP_Error($provider_code ?: 'generation_failed', $e->getMessage());
                $this->log_call('json', $prompt, $options, $error);
                return $error;
            }
        }, 'json', $prompt, $options);

        if (is_wp_error($result)) {
            $code = $result->get_error_code();

            if (in_array($code, array('circuit_breaker_open', 'rate_limit_exceeded'), true)) {
                $this->log_call('json', $prompt, $options, $result);
                $this->emit_quota_alert_notification('json', $result, $options);
            }
        }

        return $result;
    }

    /**
     * Generate an image using AI.
     *
     * Sends an image prompt to the AI Engine and returns the generated image URL.
     * Includes retry logic, circuit breaker, and rate limiting.
     *
     * @param string $prompt  The image generation prompt.
     * @param array  $options Optional. AI generation options.
     * @return string|WP_Error The image URL or WP_Error on failure.
     */
    public function generate_image($prompt, $options = array()) {
        if (!$this->provider->is_available()) {
            $error = new WP_Error('ai_unavailable', __('The selected AI provider is not available.', 'ai-post-scheduler'));

            $this->log_call('image', $prompt, $options, $error);
            $this->emit_integration_error_notification('image', $error, $options);

            return $error;
        }

        // Image options are passed through to the provider as-is (no token
        // budgeting), preserving historical behavior. Providers translate the
        // canonical keys they understand.
        $params = is_array($options) ? $options : array();
        if ($this->provider->get_id() === 'wp_ai_client') {
            $params['_aips_model_type'] = 'image';
        }

        // Execute safely with retry, circuit breaker, and rate limiting.
        // CB state is managed by execute_safely — do NOT call record_failure / record_success
        // inside this closure.
        $result = $this->resilience_service->execute_safely(function() use ($prompt, $options, $params) {
            try {
                $image_url = $this->provider->generate_image($prompt, $params);

                if (empty($image_url)) {
                    $error = new WP_Error('empty_response', __('AI Engine returned an empty response for image generation.', 'ai-post-scheduler'));

                    $this->log_call('image', $prompt, $options, $error);

                    return $error;
                }

                // Data URIs can be megabytes of base64 — never log them verbatim.
                $loggable_url = $image_url;

                if (is_string($loggable_url) && strpos($loggable_url, 'data:') === 0 && strlen($loggable_url) > 100) {
                    $loggable_url = substr($loggable_url, 0, 100) . '... [data URI truncated]';
                }

                $this->log_call('image', $prompt, $options, null, $loggable_url);

                return $image_url;
            } catch (Exception $e) {
                $provider_code = $this->provider->extract_error_code($e->getMessage());
                $error = new WP_Error($provider_code ?: 'generation_failed', $e->getMessage());

                $this->log_call('image', $prompt, $options, $error);

                return $error;
            }
        }, 'image', $prompt, $options);

        // Log resilience failures (circuit breaker, rate limit)
        if (is_wp_error($result)) {
            $code = $result->get_error_code();
            
            if (in_array($code, array('circuit_breaker_open', 'rate_limit_exceeded'), true)) {
                $this->log_call('image', $prompt, $options, $result);
                $this->emit_quota_alert_notification('image', $result, $options);
            }
        }

        return $result;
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
    private function calculate_max_tokens($prompt, $type = 'content') {
		$minimum_tokens = 1;

        // Determine the expected output token requirement for this request type.
        if (is_int($type) && $type > 0) {
            // Caller supplied a custom output token count as the base.
            $output_tokens = $type;
        } else {
            $config = AIPS_Config::get_instance();
            switch ($type) {
                case 'title':
                case 'slug':
                    // Short titles: ~10-20 words.
                    $output_tokens = (int) $config->get_option('aips_max_tokens_title');
					$minimum_tokens = self::SHORT_FORM_MIN_TOKENS;
                    break;
                case 'excerpt':
                    // 2-3 sentence summary: ~50-75 words.
                    $output_tokens = (int) $config->get_option('aips_max_tokens_excerpt');
					$minimum_tokens = self::SHORT_FORM_MIN_TOKENS;
                    break;
                case 'content':
                default:
                    // Full article body: use the configured content output token budget.
                    $output_tokens = (int) $config->get_option('aips_max_tokens_content');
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
                'buffer_ratio' => 0.25,
				'minimum_tokens' => $minimum_tokens,
                'respect_config_limit' => true,
                'include_prompt_tokens' => false,
            )
        );
    }

    /** Remove internal bookkeeping before logging or preparing provider options. */
    private function take_submission_callback(array &$options): Closure {
        $callback = $options['_aips_on_submission'] ?? null;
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
     * When the caller has not explicitly set maxTokens, the value is calculated
     * dynamically via calculate_max_tokens() based on the prompt and request type.
     *
     * @param array  $options User-provided options.
     * @param string $prompt  The prompt that will be sent to the AI (used for dynamic token calculation).
     * @return array Normalized options array.
     */
    /**
     * Resolve the AI model to use for a specific generation type.
     *
     * Explicit caller models take precedence. Saved WP AI Client model choices
     * resolve for the primary connector; Meow receives no WP-specific defaults.
     *
     * @param string $type    Generation type: 'text', 'json', 'image', or 'embeddings'.
     * @param array  $options Caller options array.
     * @return string Resolved model identifier, or empty string for provider default.
     */
    public function resolve_model_for_type($type, $options = array(), $provider_id = null) {
        if (is_array($options) && !empty($options['model'])) {
            return (string) $options['model'];
        }

        $provider_id = $provider_id !== null
            ? (string) $provider_id
            : (is_array($options) && !empty($options['provider']) ? (string) $options['provider'] : $this->provider->get_id());
        if ($provider_id !== 'wp_ai_client') {
            return '';
        }

        if (class_exists('AIPS_WP_AI_Client_Provider')) {
            $provider = AIPS_AI_Provider_Factory::create('wp_ai_client');
            if (method_exists($provider, 'get_model_for_primary_connector')) {
                $model = $provider->get_model_for_primary_connector((string) $type);
                if ($model !== '') {
                    return $model;
                }
            }
        }

        return '';
    }

    /**
     * Prepare options for AI generation calls.
     *
     * @param array  $options         Caller options.
     * @param string $prompt          Prompt string for token budgeting.
     * @param string $generation_type Generation type ('text' or 'json').
     * @return array
     */
    private function prepare_options($options, $prompt = '', $generation_type = 'text') {
        $ai_config = AIPS_Config::get_instance()->get_ai_config();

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
        if ($this->provider->get_id() === 'wp_ai_client') {
            $params['_aips_model_type'] = $generation_type;
        }

        if (!empty($options['env_id'])) {
            $params['env_id'] = $options['env_id'];
        }

        // Determine max_tokens: respect any explicit developer override; otherwise
        // calculate dynamically based on the prompt and request type.
        if (isset($options['max_tokens'])) {
            $params['max_tokens'] = $options['max_tokens'];
        } elseif (isset($options['maxTokens'])) {
            // Backward compatibility for legacy callers using camelCase.
            $params['max_tokens'] = $options['maxTokens'];
        } else {
            $type                 = isset($options['request_type']) ? $options['request_type'] : 'content';
            $params['max_tokens'] = $this->calculate_max_tokens($prompt, $type);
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
     * Generate an embedding vector for a text string.
     *
     * Delegates the raw call to the active provider while reusing the service's
     * resilience and logging. Providers that cannot do embeddings surface an
     * 'embeddings_not_supported' error.
     *
     * Callers may pass 'embeddings_env_id' to target a specific Meow embeddings
     * environment; there is no plugin setting for it, so by default embeddings
     * run against the provider's default environment.
     *
     * @param string $text    The text to embed.
     * @param array  $options Optional. Canonical options (e.g. embeddings_env_id).
     * @return array|WP_Error The embedding vector or WP_Error on failure.
     */
    public function generate_embedding($text, $options = array()) {
        $config      = AIPS_Config::get_instance();
        $provider_id = !empty($options['provider']) ? (string) $options['provider'] : (string) $config->get_option('aips_embeddings_provider');
        $provider    = !empty($provider_id) ? AIPS_AI_Provider_Factory::create($provider_id) : $this->provider;

        if (!$provider->is_available()) {
            if ($provider !== $this->provider && $this->provider->is_available() && $this->provider->supports_embeddings()) {
                $provider = $this->provider;
            } else {
                $error = new WP_Error('ai_unavailable', __('The selected AI embeddings provider is not available.', 'ai-post-scheduler'));
                $this->log_call('embedding', $text, $options, $error, null, $provider);
                $this->emit_integration_error_notification('embedding', $error, $options);
                return $error;
            }
        }

        if (!$provider->supports_embeddings()) {
            return new WP_Error('embeddings_not_supported', __('Embeddings are not supported by the current AI provider.', 'ai-post-scheduler'));
        }

        $params = is_array($options) ? $options : array();
        if ($provider->get_id() === 'wp_ai_client') {
            $params['_aips_model_type'] = 'embeddings';
        }

        $result = $this->resilience_service->execute_safely(function() use ($provider, $text, $params, $options) {
            try {
                $embedding = $provider->generate_embedding($text, $params);

                if (empty($embedding) || !is_array($embedding)) {
                    $error = new WP_Error('empty_response', __('AI provider returned an empty embedding response.', 'ai-post-scheduler'));
                    $this->log_call('embedding', $text, $options, $error, null, $provider);
                    return $error;
                }

                $this->log_call('embedding', $text, $options, null, wp_json_encode($embedding), $provider);
                return $embedding;
            } catch (Exception $e) {
                $provider_code = $this->provider->extract_error_code($e->getMessage());
                $error = new WP_Error($provider_code ?: 'embedding_failed', $e->getMessage());
                $this->log_call('embedding', $text, $options, $error, null, $provider);
                return $error;
            }
        }, 'embedding', $text, $options);

        if (is_wp_error($result)) {
            $code = $result->get_error_code();

            if (in_array($code, array('circuit_breaker_open', 'rate_limit_exceeded'), true)) {
                $this->log_call('embedding', $text, $options, $result);
                $this->emit_quota_alert_notification('embedding', $result, $options);
            }
        }

        return $result;
    }

    /**
     * Whether the active provider can generate embeddings.
     *
     * @return bool
     */
    public function supports_embeddings() {
        return $this->provider->is_available() && $this->provider->supports_embeddings();
    }

    /**
     * Whether the active provider can replay conversation history.
     *
     * Callers use this to decide between conversational follow-up prompts and
     * self-contained prompts that paste prior output back in.
     *
     * @return bool
     */
    public function supports_conversation() {
        return $this->provider->is_available() && $this->provider->supports_conversation();
    }

    /**
     * Emit an integration error notification payload.
     *
     * @param string   $request_type Request type.
     * @param WP_Error $error        Error object.
     * @param array    $options      Request options.
     * @return void
     */
    private function emit_integration_error_notification($request_type, WP_Error $error, $options = array()) {
        $type_map = array(
            'embedding' => 'embeddings',
        );
        $resolved_type = isset($type_map[$request_type]) ? $type_map[$request_type] : $request_type;
        do_action('aips_integration_error', array(
            'request_type'   => $request_type,
            'error_code'     => $error->get_error_code(),
            'error_message'  => $error->get_error_message(),
            'dedupe_key'     => 'integration_error_' . sanitize_key($request_type) . '_' . sanitize_key($error->get_error_code()),
            'dedupe_window'  => 1800,
            'url'            => admin_url('admin.php?page=aips-settings'),
            'ai_model'       => $this->resolve_model_for_type($resolved_type, is_array($options) ? $options : array()),
        ));
    }

    /**
     * Emit a quota alert notification payload.
     *
     * @param string   $request_type Request type.
     * @param WP_Error $error        Error object.
     * @param array    $options      Request options.
     * @return void
     */
    private function emit_quota_alert_notification($request_type, WP_Error $error, $options = array()) {
        $type_map = array(
            'embedding' => 'embeddings',
        );
        $resolved_type = isset($type_map[$request_type]) ? $type_map[$request_type] : $request_type;
        do_action('aips_quota_alert', array(
            'request_type'   => $request_type,
            'error_code'     => $error->get_error_code(),
            'error_message'  => $error->get_error_message(),
            'dedupe_key'     => 'quota_alert_' . sanitize_key($request_type) . '_' . sanitize_key($error->get_error_code()),
            'dedupe_window'  => 1800,
            'url'            => admin_url('admin.php?page=aips-settings'),
            'ai_model'       => $this->resolve_model_for_type($resolved_type, is_array($options) ? $options : array()),
        ));
    }
    
    /**
     * Error codes raised before any request reaches the provider. Calls ending
     * with these are not counted as AI calls.
     */
    private const UNSENT_CALL_ERROR_CODES = array(
        'ai_unavailable',
        'embeddings_not_supported',
        'circuit_breaker_open',
        'rate_limit_exceeded',
    );

    /**
     * Add a call to the lifetime per-provider AI call counter.
     *
     * @param string                          $type     Call type.
     * @param WP_Error|Exception|string|null  $error    Error, if the call failed.
     * @param AIPS_AI_Provider_Interface|null $provider Provider that served the call.
     * @return void
     */
    private function count_call($type, $error, $provider = null) {
        if ($error instanceof WP_Error && in_array($error->get_error_code(), self::UNSENT_CALL_ERROR_CODES, true)) {
            return;
        }

        $provider = $provider instanceof AIPS_AI_Provider_Interface ? $provider : $this->provider;

        AIPS_AI_Call_Counter::increment($provider->get_id(), $type, $error === null);
    }

    /**
     * Log an AI call for debugging and auditing.
     *
     * Stores call information in memory and writes to the system logger.
     *
     * @param string                         $type     The type of AI call ('text' or 'image').
     * @param string                         $prompt   The prompt sent to AI.
     * @param array                          $options  The options used for the call.
     * @param WP_Error|Exception|string|null $error    Error object or message, if call failed.
     * @param string|null                    $response The AI response, if successful.
     * @param AIPS_AI_Provider_Interface|null $provider Provider that served the call. Defaults to the active provider.
     */
    private function log_call($type, $prompt, $options, $error = null, $response = null, $provider = null) {
        $this->count_call($type, $error, $provider);

        $prompt_for_length   = (string) $prompt;
        $response_for_length = (string) $response;

        // A conversation transcript holds the full article text. Logging it
        // verbatim on every call would balloon the log and the history record, so
        // reduce it to a summary.
        $options = $this->summarize_conversation_option($options);

        // Normalize error to a string message if a WP_Error is provided.
        if ($error instanceof WP_Error) {
            $error_message = $error->get_error_message();
        } elseif ($error instanceof Exception) {
            $error_message = $error->getMessage();
        } else {
            $error_message = $error;
        }

        $call_data = array(
            'type' => $type,
            'timestamp' => AIPS_DateTime::now()->toIso8601(),
            'request' => array(
                'prompt' => $prompt,
                'options' => $options,
            ),
            'response' => array(
                'success' => $error_message === null,
                'content' => $response,
                'error' => $error_message,
            ),
        );
        
        $this->call_log[] = $call_data;
        
        // Log to system logger
        $level   = $error_message ? 'error' : 'info';
        $message = $error_message ? "AI {$type} generation failed: {$error_message}" : "AI {$type} generation successful";
        
        $this->logger->log($message, $level, array(
            'type' => $type,
            'prompt_length' => strlen($prompt_for_length),
            'prompt' => $prompt,
            'response_length' => strlen($response_for_length),
            'response' => $response,
            'options' => $options,
            'error_message' => $error_message,
        ));
    }
    
    /**
     * Replace a conversation transcript in an options array with a summary.
     *
     * @param mixed $options Options array as supplied by the caller.
     * @return array Options safe to serialize into logs and history records.
     */
    private function summarize_conversation_option($options) {
        if (!is_array($options) || !isset($options['conversation'])) {
            return is_array($options) ? $options : array();
        }

        $conversation = $options['conversation'];

        if ($conversation instanceof AIPS_AI_Conversation) {
            $options['conversation'] = sprintf(
                '[conversation: %d exchanges, ~%d tokens]',
                $conversation->count_exchanges(),
                $conversation->estimated_tokens()
            );
        }

        return $options;
    }

    /**
     * Get all AI call logs from this session.
     *
     * Useful for debugging and displaying generation history.
     *
     * @return array Array of call log entries.
     */
    public function get_call_log() {
        return $this->call_log;
    }
    
    /**
     * Clear the call log.
     *
     * Resets the in-memory call log. Useful when starting a new generation task.
     */
    public function clear_call_log() {
        $this->call_log = array();
    }
    
    /**
     * Get statistics about AI calls in this session.
     *
     * @return array Statistics including total calls, successes, failures.
     */
    public function get_call_statistics() {
        $total = count($this->call_log);
        $successes = 0;
        $failures = 0;
        $types = array();
        
        foreach ($this->call_log as $call) {
            if ($call['response']['success']) {
                $successes++;
            } else {
                $failures++;
            }
            
            $type = $call['type'];
            if (!isset($types[$type])) {
                $types[$type] = 0;
            }
            $types[$type]++;
        }
        
        return array(
            'total' => $total,
            'successes' => $successes,
            'failures' => $failures,
            'by_type' => $types,
        );
    }
    
    // Delegate methods to Resilience Service for backward compatibility and access
    
    /**
     * Reset circuit breaker manually.
     *
     * @return bool True on success.
     */
    public function reset_circuit_breaker() {
        return $this->resilience_service->reset_circuit_breaker();
    }
    
    /**
     * Get circuit breaker status.
     *
     * @return array Circuit breaker status.
     */
    public function get_circuit_breaker_status() {
        return $this->resilience_service->get_circuit_breaker_status();
    }
    
    /**
     * Get rate limiter status.
     *
     * @return array Rate limiter status.
     */
    public function get_rate_limiter_status() {
        return $this->resilience_service->get_rate_limiter_status();
    }
    
    /**
     * Reset rate limiter manually.
     *
     * @return bool True on success.
     */
    public function reset_rate_limiter() {
        return $this->resilience_service->reset_rate_limiter();
    }
}

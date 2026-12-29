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

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_AI_Service
 *
 * Provides AI content generation capabilities through the active AI provider.
 * Handles error recovery and provides a consistent interface for AI operations.
 * Session call auditing is delegated to AIPS_AI_Call_Log, and request option
 * normalization / token budgeting is delegated to AIPS_AI_Request_Options_Builder.
 */
class AIPS_AI_Service implements AIPS_AI_Service_Interface {

    /**
     * @var AIPS_AI_Provider_Interface Active AI transport provider
     */
    private $provider;

    /**
     * @var AIPS_Logger_Interface Logger instance
     */
    private $logger;
    
    /**
     * Session audit log. Public getters on this service delegate here.
     *
     * @var AIPS_AI_Call_Log
     */
    private $calls;

    /**
     * @var array Safe resolved request metadata from the most recent AI call.
     */
    private $last_request_params = array();
    
    /**
     * @var AIPS_Config Configuration manager
     */
    private $config;
    
    /**
     * @var AIPS_Resilience_Service Resilience service
     */
    private $resilience_service;

    /**
     * Request options builder.
     *
     * @var AIPS_AI_Request_Options_Builder
     */
    private $options_builder;
    
    /**
     * Initialize the AI Service.
     *
     * @param AIPS_Logger_Interface|null           $logger             Logger.
     * @param mixed                                $config             Config manager.
     * @param mixed                                $resilience_service Resilience service.
     * @param AIPS_AI_Provider_Interface|null      $provider           AI transport provider.
     *                                                                 Defaults to the
     *                                                                 provider chosen by
     *                                                                 AIPS_AI_Provider_Factory.
     * @param AIPS_AI_Call_Log|null                $calls              Session call log.
     *                                                                 Defaults to a new log
     *                                                                 bound to this service's logger.
     * @param AIPS_AI_Request_Options_Builder|null $options_builder    Request options builder.
     *                                                                 Defaults to a new builder
     *                                                                 bound to this service's config.
     */
    public function __construct(?AIPS_Logger_Interface $logger = null, $config = null, $resilience_service = null, ?AIPS_AI_Provider_Interface $provider = null, ?AIPS_AI_Call_Log $calls = null, ?AIPS_AI_Request_Options_Builder $options_builder = null) {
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
        $this->calls    = $calls ?: new AIPS_AI_Call_Log($this->logger);
        $this->options_builder = $options_builder ?: new AIPS_AI_Request_Options_Builder($this->config);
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
        $this->last_request_params = array();
        $on_submission = $this->take_submission_callback($options);
        if (!$this->provider->is_available()) {
            $error = new WP_Error('ai_unavailable', __('The selected AI provider is not available.', 'ai-post-scheduler'));
            $this->log_call('text', $prompt, $options, $error);
            $this->emit_integration_error_notification('text', $error, $options);
            return $error;
        }

        $params         = $this->prepare_options($options, $prompt, 'text');
        $logged_options = $this->build_logged_options($options, $params);
        $this->last_request_params = $this->extract_request_metadata($params, $options);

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
        $result = $this->execute_text_request($prompt, $logged_options, $params, $on_submission);

        // Optional one-shot max_tokens escalation when the model hits its output cap.
        $result = $this->maybe_escalate_text_on_output_limit($result, $prompt, $options, $params, $on_submission);

        // Log resilience failures (circuit breaker, rate limit)
        if (is_wp_error($result)) {
            $code = $result->get_error_code();

            if (in_array($code, array('circuit_breaker_open', 'rate_limit_exceeded'), true)) {
                $this->log_call('text', $prompt, $logged_options, $result);
                $this->emit_quota_alert_notification('text', $result, $options);
            }
        }

        return $result;
    }

    /**
     * Send one request through the resilience wrapper.
     *
     * Lets the provider treat all retries as one request, when it supports that.
     *
     * @param AIPS_AI_Provider_Interface $provider Provider that serves the request.
     * @param Closure                    $attempt  Runs one attempt.
     * @param string                     $type     Request type.
     * @param string                     $prompt   Prompt text.
     * @param array                      $options  Options for logging.
     * @return mixed Attempt result or WP_Error.
     */
    private function execute_provider_request(AIPS_AI_Provider_Interface $provider, Closure $attempt, $type, $prompt, $options) {
        $request = function() use ($attempt, $type, $prompt, $options) {
            return $this->resilience_service->execute_safely($attempt, $type, $prompt, $options);
        };

        return method_exists($provider, 'run_as_single_request') ? $provider->run_as_single_request($request) : $request();
    }

    /**
     * Execute a single text generation pass through the resilience wrapper.
     *
     * @param string  $prompt         Prompt text.
     * @param array   $logged_options Sanitized options for call logging.
     * @param array   $params         Prepared provider parameters.
     * @param Closure $on_submission  One-shot submission callback.
     * @return string|WP_Error
     */
    private function execute_text_request($prompt, array $logged_options, array $params, Closure $on_submission) {
        return $this->execute_provider_request($this->provider, function() use ($prompt, $logged_options, $params, $on_submission) {
            $outcome = array();
            try {
                $result = $this->invoke_generation('generate_text', $prompt, $params, $on_submission, $outcome);

                $this->logger->log('Received response from provider text generation', 'debug', array(
                    'response' => $result,
                ));

                if ($result && !empty($result)) {
                    $this->log_call('text', $prompt, $logged_options, null, $result, null, $outcome);
                    return $result;
                }

                $error = new WP_Error('empty_response', __('AI Engine returned an empty response.', 'ai-post-scheduler'));
                $this->log_call('text', $prompt, $logged_options, $error, null, null, $outcome);
                return $error;

            } catch (Exception $e) {
                $provider_code = $this->provider->extract_error_code($e->getMessage());
                $error = new WP_Error($provider_code ?: 'generation_failed', $this->redact_provider_error($e, $params));
                $this->log_call('text', $prompt, $logged_options, $error, null, null, $outcome);
                return $error;
            }
        }, 'text', $prompt, $logged_options);
    }

    /**
     * Retry a text request once with a higher max_tokens allowance when
     * auto-escalation is enabled and the provider hit output_token_limit_reached.
     *
     * @param mixed   $result        Result from the initial attempt.
     * @param string  $prompt        Prompt text.
     * @param array   $options       Original caller options.
     * @param array   $params        Resolved provider parameters from the initial attempt.
     * @param Closure $on_submission One-shot submission callback.
     * @return mixed
     */
    private function maybe_escalate_text_on_output_limit($result, $prompt, array $options, array $params, Closure $on_submission) {
        if (!is_wp_error($result) || $result->get_error_code() !== 'output_token_limit_reached') {
            return $result;
        }

        if (!(bool) $this->config->get_option('aips_max_tokens_auto_escalate')) {
            return $result;
        }

        $current_max  = isset($params['max_tokens']) ? (int) $params['max_tokens'] : 0;
        $config_limit = (int) $this->config->get_option('aips_max_tokens_limit');

        if ($current_max <= 0 || $config_limit <= $current_max) {
            return $result;
        }

        $escalated_max = min($config_limit, max($current_max * 2, 8000));
        if ($escalated_max <= $current_max) {
            return $result;
        }

        $this->logger->log(
            sprintf(
                'Output token limit reached at %d tokens; auto-escalating max_tokens to %d and retrying once.',
                $current_max,
                $escalated_max
            ),
            'info',
            array(
                'previous_max_tokens' => $current_max,
                'escalated_max_tokens' => $escalated_max,
                'max_tokens_limit' => $config_limit,
            )
        );

        $escalated_params               = $params;
        $escalated_params['max_tokens'] = $escalated_max;

        $escalated_options                              = $options;
        $escalated_options['max_tokens']                = $escalated_max;
        $escalated_options['max_tokens_escalated_from'] = $current_max;

        $logged_options            = $this->build_logged_options($escalated_options, $escalated_params);
        $this->last_request_params = $this->extract_request_metadata($escalated_params, $escalated_options);

        return $this->execute_text_request($prompt, $logged_options, $escalated_params, $on_submission);
    }

    /**
     * Return safe resolved request metadata from the most recent AI call.
     *
     * Useful for enriching history and error logs with the effective max_tokens,
     * model, temperature, and provider actually sent to the backend.
     *
     * @return array
     */
    public function get_last_request_params() {
        return $this->last_request_params;
    }

    /**
     * Extract non-sensitive resolved metadata from prepared provider parameters.
     *
     * @param array $params  Prepared provider parameters.
     * @param array $options Caller options (for request_type / escalation metadata).
     * @return array
     */
    private function extract_request_metadata(array $params, array $options = array()) {
        $meta = array(
            'provider' => $this->provider->get_id(),
        );

        if (isset($params['max_tokens'])) {
            $meta['max_tokens'] = (int) $params['max_tokens'];
        } elseif (isset($params['maxTokens'])) {
            $meta['max_tokens'] = (int) $params['maxTokens'];
        }

        if (!empty($params['model'])) {
            $meta['model'] = (string) $params['model'];
        }

        if (isset($params['temperature'])) {
            $meta['temperature'] = $params['temperature'];
        }

        if (!empty($options['request_type'])) {
            $meta['request_type'] = $options['request_type'];
        }

        if (!empty($options['max_tokens_escalated_from'])) {
            $meta['max_tokens_escalated_from'] = (int) $options['max_tokens_escalated_from'];
        }

        return $meta;
    }

    /**
     * Merge caller options with safe resolved provider metadata for logging.
     *
     * Never exposes API keys, submission callbacks, or raw conversation messages.
     *
     * @param array $options Caller options.
     * @param array $params  Prepared provider parameters.
     * @return array
     */
    private function build_logged_options(array $options, array $params = array()) {
        $logged = $options;
        if (isset($logged['conversation']) && $logged['conversation'] instanceof AIPS_AI_Conversation) {
            $logged['conversation'] = sprintf(
                '[conversation: %d exchanges, ~%d tokens]',
                $logged['conversation']->count_exchanges(),
                $logged['conversation']->estimated_tokens()
            );
        }
        unset($logged['api_key'], $logged['apiKey'], $logged['_aips_on_submission'], $logged['messages']);

        return array_merge($logged, $this->extract_request_metadata($params, $options));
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
        $this->last_request_params = array();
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
        $this->last_request_params = $this->extract_request_metadata($params, $options);
        
        // Execute safely with retry, circuit breaker, and rate limiting.
        // CB state is managed by execute_safely — do NOT call record_failure / record_success
        // inside this closure.
        // The closure must NOT invoke fallback_json_generation() because that method calls
        // generate_text() → execute_safely(), creating a nested resilience context inside a
        // retry iteration.  Instead, return WP_Error('json_query_unavailable', …) as a
        // sentinel so the caller can invoke the fallback after execute_safely() returns.
        $result = $this->execute_provider_request($this->provider, function() use ($prompt, $options, $params, $on_submission) {
            $outcome = array();
            try {
                // Use the provider's native structured-JSON path. It returns a
                // decoded array, or null to request the text-based fallback.
                $result = $this->invoke_generation('generate_json', $prompt, $params, $on_submission, $outcome);

                if ($result === null) {
                    $this->logger->log('Provider requested text-based JSON fallback', 'info');

                    $error = new WP_Error('json_query_unavailable', __('Native JSON generation unavailable.', 'ai-post-scheduler'));
                    if ($outcome['submitted'] === true) {
                        $this->log_call('json', $prompt, $options, $error, null, null, $outcome);
                    }
                    return $error;
                }

                $this->logger->log('AI provider JSON response: ' . print_r($result, true), 'debug');

                if (empty($result)) {
                    $error = new WP_Error('empty_response', __('AI Engine returned an empty JSON response.', 'ai-post-scheduler'));

                    $this->logger->log('AI provider returned an empty native JSON response.', 'error');

                    $this->log_call('json', $prompt, $options, $error, null, null, $outcome);

                    return $error;
                }
                
                // Validate that we got valid JSON data
                if (!is_array($result)) {
                    $error = new WP_Error('invalid_json', __('AI Engine did not return valid JSON data.', 'ai-post-scheduler'));

                    $this->logger->log('AI provider returned invalid native JSON data.', 'error', array(
                        'response_preview' => substr(print_r($result, true), 0, 200),
                    ));

                    $this->log_call('json', $prompt, $options, $error, null, null, $outcome);

                    return $error;
                }
                
                $error = $this->validate_post_json($result, $params, $options);
                if (is_wp_error($error)) {
                    $this->log_call('json', $prompt, $options, $error, null, null, $outcome);
                    return $error;
                }

                $this->log_call('json', $prompt, $options, null, wp_json_encode($result), null, $outcome);

                return $result;
            } catch (Exception $e) {
                // Extract the provider error code from the message.
                // If a known provider code is found, propagate it so the retry loop can classify
                // it (permanent codes abort immediately; others are retried normally).
                // If the exception is not a recognisable provider error (e.g. the method itself
                // rejected the params), return the 'json_query_unavailable' sentinel so the
                // caller triggers the text-based fallback path outside this closure.
                $provider_code = $this->provider->extract_error_code($e->getMessage());
                $message = $this->redact_provider_error($e, $params);

                if ($provider_code !== '') {
                    $error = new WP_Error($provider_code, $message);
                    $this->log_call('json', $prompt, $options, $error, null, null, $outcome);
                    return $error;
                }

                $error = new WP_Error('json_query_unavailable', $message);
                if (($outcome['submitted'] ?? null) === true) {
                    $this->log_call('json', $prompt, $options, $error, null, null, $outcome);
                }

                return $error;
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
     * Execute one provider operation and capture its outcome even when it throws.
     *
     * Rich metadata is optional so existing provider implementations keep the
     * same string and array return contract.
     */
    private function invoke_generation(string $method, ?string $prompt, array $params, Closure $on_submission, array &$outcome) {
        $reports_outcome = method_exists($this->provider, 'get_last_request_metadata')
            && is_callable(array($this->provider, 'get_last_request_metadata'));
        $confirm_submission = !empty($params['post_generation']) && $reports_outcome;
        if (!$confirm_submission) {
            $on_submission();
        }

        $started_at = hrtime(true);

        try {
            return $this->provider->$method($prompt, $params);
        } finally {
            $duration_ms = (int) round((hrtime(true) - $started_at) / 1000000);
            $metadata = array();
            if ($reports_outcome) {
                try {
                    $metadata = (array) $this->provider->get_last_request_metadata();
                } catch (Throwable $exception) {
                    // Observability must never replace a result or cause a transport retry.
                }
            }
            $outcome = array(
                'adapter' => $this->provider->get_id(),
                'duration_ms' => $duration_ms,
                'route' => $metadata['route'] ?? null,
                'model' => $metadata['model'] ?? null,
                'max_tokens' => $metadata['max_tokens'] ?? null,
                'temperature' => $metadata['temperature'] ?? null,
                'omitted_options' => $metadata['omitted_options'] ?? null,
                'usage' => $metadata['usage'] ?? null,
                'usage_accuracy' => $metadata['usage_accuracy'] ?? null,
                'finish_reason' => $metadata['finish_reason'] ?? null,
                'submitted' => $metadata['submitted'] ?? null,
            );
            $this->merge_outcome_into_last_request_params($outcome);
            // Local rejections must leave a source selection available for recovery.
            if ($confirm_submission && $outcome['submitted'] !== false) {
                $on_submission();
            }
        }
    }

    /**
     * Enrich last_request_params with non-sensitive provider-resolved metadata
     * (actual model, route, token usage including reasoning_tokens, finish_reason,
     * omitted_options, and duration_ms) captured after the transport call completes.
     *
     * @param array $outcome Outcome array produced by invoke_generation().
     * @return void
     */
    private function merge_outcome_into_last_request_params(array $outcome): void {
        if (!empty($outcome['route']) && is_string($outcome['route'])) {
            $this->last_request_params['route'] = $outcome['route'];
        }

        if (!empty($outcome['model']) && is_string($outcome['model'])) {
            $this->last_request_params['model'] = $outcome['model'];
        }

        if (isset($outcome['max_tokens']) && is_numeric($outcome['max_tokens'])) {
            $this->last_request_params['max_tokens'] = (int) $outcome['max_tokens'];
        }

        if (isset($outcome['temperature']) && is_numeric($outcome['temperature'])) {
            $this->last_request_params['temperature'] = (float) $outcome['temperature'];
        } elseif (!empty($outcome['omitted_options']) && is_array($outcome['omitted_options']) && array_key_exists('temperature', $outcome['omitted_options'])) {
            // The provider dropped temperature; do not log the locally seeded default as if it were sent.
            unset($this->last_request_params['temperature']);
        }

        if (!empty($outcome['finish_reason']) && is_string($outcome['finish_reason'])) {
            $this->last_request_params['finish_reason'] = $outcome['finish_reason'];
        }

        if (isset($outcome['duration_ms']) && is_numeric($outcome['duration_ms'])) {
            $this->last_request_params['duration_ms'] = (int) $outcome['duration_ms'];
        }

        if (!empty($outcome['omitted_options']) && is_array($outcome['omitted_options'])) {
            $this->last_request_params['omitted_options'] = $outcome['omitted_options'];
        }

        if (!empty($outcome['usage']) && is_array($outcome['usage'])) {
            $usage = array_filter($outcome['usage'], static function ($value) {
                return $value !== null;
            });
            if (!empty($usage)) {
                $this->last_request_params['usage'] = $usage;
            }
        }
    }

    /**
     * Validate returned post fields while preserving recovery of omitted optional fields.
     */
    private function validate_post_json(array $data, array $params, array $options): ?WP_Error {
        $type = $options['request_type'] ?? '';
        $schema = $params['json_schema'] ?? null;
        if (!in_array($type, array('post_metadata', 'post_image_prompt_recovery'), true) || !is_array($schema) || empty($schema['properties'])) {
            return null;
        }

        $schema['required'] = $type === 'post_metadata' && isset($schema['properties']['title']) ? array('title') : array();
        if ($type === 'post_image_prompt_recovery' && isset($data['content_image_prompts']) && is_array($data['content_image_prompts'])) {
            $data = $data['content_image_prompts'];
        }
        foreach ($schema['properties'] as $key => $field) {
            if (($field['type'] ?? '') === 'object') {
                unset($schema['properties'][$key]['required']);
            }
        }

        if (is_wp_error(rest_validate_value_from_schema($data, $schema, 'post'))) {
            return new WP_Error('invalid_post_json_shape', __('The AI response did not match the expected post fields.', 'ai-post-scheduler'));
        }

        return null;
    }

    /**
     * Keep credential overrides and provider-reported secrets out of error logs.
     */
    private function redact_provider_error(Exception $error, array $params): string {
        $message = $error->getMessage();
        $api_key = $params['api_key'] ?? '';
        if (is_string($api_key) && $api_key !== '') {
            $message = str_replace($api_key, '[REDACTED]', $message);
        }

        return AIPS_AI_Error_Classifier::redact_secrets($message);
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
        $this->last_request_params = array();
        $on_submission = $this->take_submission_callback($options);
        if (!$this->provider->is_available()) {
            $error = new WP_Error('ai_unavailable', __('The selected AI provider is not available.', 'ai-post-scheduler'));
            $this->log_call('json', $prompt, $options, $error);
            $this->emit_integration_error_notification('json', $error, $options);
            return $error;
        }

        $params = $this->prepare_options($options, $prompt, 'json');
        $this->last_request_params = $this->extract_request_metadata($params, $options);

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

        $result = $this->execute_provider_request($this->provider, function() use ($prompt, $options, $params, $on_submission) {
            $outcome = array();
            try {
                $text_response = $this->invoke_generation('generate_text', $prompt, $params, $on_submission, $outcome);

                if (!$text_response || empty($text_response)) {
                    $error = new WP_Error('empty_response', __('AI Engine returned an empty response.', 'ai-post-scheduler'));
                    $this->log_call('json', $prompt, $options, $error, null, null, $outcome);
                    return $error;
                }

                $data = AIPS_JSON_Extractor::decode_json_response((string) $text_response);

                if (is_wp_error($data)) {
                    $error = new WP_Error('json_parse_error', $data->get_error_message());

                    $this->logger->log('JSON extraction failed for text-based JSON generation.', 'error', array(
                        'response_preview' => substr((string) $text_response, 0, 220),
                        'response_full' => (string) $text_response,
                    ));

                    $this->log_call('json', $prompt, $options, $error, null, null, $outcome);

                    return $error;
                }

                $error = $this->validate_post_json($data, $params, $options);
                if (is_wp_error($error)) {
                    $this->log_call('json', $prompt, $options, $error, null, null, $outcome);
                    return $error;
                }

                $this->log_call('json', $prompt, $options, null, wp_json_encode($data), null, $outcome);

                return $data;
            } catch (Exception $e) {
                $provider_code = $this->provider->extract_error_code($e->getMessage());
                $error = new WP_Error($provider_code ?: 'generation_failed', $this->redact_provider_error($e, $params));
                $this->log_call('json', $prompt, $options, $error, null, null, $outcome);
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
        $result = $this->execute_provider_request($this->provider, function() use ($prompt, $options, $params) {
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
                $error = new WP_Error($provider_code ?: 'generation_failed', $this->redact_provider_error($e, $params));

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
     * Delegates to AIPS_AI_Request_Options_Builder::calculate_max_tokens();
     * retained as a thin private wrapper for Reflection-based unit tests.
     *
     * @param string     $prompt Unused; retained for signature compatibility.
     * @param string|int $type   Request type or custom integer token count.
     * @return int The calculated maxTokens value (always >= 1).
     */
    private function calculate_max_tokens($prompt, $type = 'content') {
        return $this->options_builder->calculate_max_tokens($prompt, $type);
    }

    /**
     * Remove internal bookkeeping before logging or preparing provider options.
     *
     * @param array $options Request options array (modified in place).
     * @return Closure Idempotent submission callback.
     */
    private function take_submission_callback(array &$options): Closure {
        return $this->options_builder->take_submission_callback($options);
    }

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
     * Prepare request options with provider model context.
     */
    private function prepare_options($options, $prompt = '', $generation_type = 'text') {
        $params = $this->options_builder->prepare_options($options, $prompt);
        if ($this->provider->get_id() === 'wp_ai_client') {
            $parsed_options             = wp_parse_args($options);
            $params['_aips_model_type'] = $generation_type;
            if (empty($parsed_options['model'])) {
                unset($params['model']);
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
     * environment. AIPS_Embeddings_Service fills it from the aips_embeddings_env_id
     * setting; when empty, Meow uses its own default embeddings environment.
     *
     * Embedding calls run behind their own circuit breaker (the 'embedding'
     * capability in AIPS_Resilience_Service), so embedding failures do not block
     * text or JSON generation.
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

        $result = $this->execute_provider_request($provider, function() use ($provider, $text, $params, $options) {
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
                // Parse with the provider that served the call: it may differ from the text provider.
                $provider_code = $provider->extract_error_code($e->getMessage());
                $error = new WP_Error($provider_code ?: 'embedding_failed', $e->getMessage());
                $this->log_call('embedding', $text, $options, $error, null, $provider);
                return $error;
            }
        }, 'embedding', $text, $options);

        if (is_wp_error($result)) {
            $code = $result->get_error_code();

            if (in_array($code, array('circuit_breaker_open', 'rate_limit_exceeded'), true)) {
                $this->log_call('embedding', $text, $options, $result, null, $provider);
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
     * Log an AI call for debugging and auditing.
     *
     * The active provider is used when $provider is omitted, matching the
     * previous count_call() fallback. Recording, counter updates, and
     * conversation redaction live on AIPS_AI_Call_Log.
     *
     * @param string                          $type     The type of AI call ('text', 'json', 'image', or 'embedding').
     * @param string                          $prompt   The prompt sent to AI.
     * @param array                           $options  The options used for the call.
     * @param WP_Error|Exception|string|null  $error    Error object or message, if the call failed.
     * @param string|null                     $response The AI response, if successful.
     * @param AIPS_AI_Provider_Interface|null $provider Provider that served the call. Defaults to the active provider.
     * @param array                           $outcome  Redacted provider outcome fields, when available.
     * @return void
     */
    private function log_call($type, $prompt, $options, $error = null, $response = null, $provider = null, array $outcome = array()) {
        if (!($provider instanceof AIPS_AI_Provider_Interface)) {
            $provider = $this->provider;
        }

        $this->calls->record($type, $prompt, $options, $error, $response, $provider, $outcome);
    }

    /**
     * Get all AI call logs from this session.
     *
     * Useful for debugging and displaying generation history.
     *
     * @return array Array of call log entries.
     */
    public function get_call_log() {
        return $this->calls->get_entries();
    }

    /**
     * Clear the call log.
     *
     * Resets the in-memory call log. Useful when starting a new generation task.
     *
     * @return void
     */
    public function clear_call_log() {
        $this->calls->clear();
    }

    /**
     * Get statistics about AI calls in this session.
     *
     * @return array Statistics including total calls, successes, failures.
     */
    public function get_call_statistics() {
        return $this->calls->get_statistics();
    }
    
    // Delegate methods to Resilience Service for backward compatibility and access
    
    /**
     * Reset circuit breaker manually.
     *
     * @param string|null $capability Optional. Capability to reset ('text' or 'embedding'). Null resets all.
     * @return bool True on success.
     */
    public function reset_circuit_breaker($capability = null) {
        return $this->resilience_service->reset_circuit_breaker($capability);
    }
    
    /**
     * Get circuit breaker status.
     *
     * @param string $capability Optional. Capability ('text' or 'embedding'). Default 'text'.
     * @return array Circuit breaker status.
     */
    public function get_circuit_breaker_status($capability = AIPS_Resilience_Service::CAPABILITY_TEXT) {
        return $this->resilience_service->get_circuit_breaker_status($capability);
    }
    
    /**
     * Get rate limiter status.
     *
     * @return array Rate limiter status.
     */
    public function get_rate_limiter_status($capability = AIPS_Resilience_Service::CAPABILITY_TEXT) {
        return $this->resilience_service->get_rate_limiter_status($capability);
    }
    
    /**
     * Reset rate limiter manually.
     *
     * @param string|null $capability Optional. Capability to reset; null resets every window.
     * @return bool True on success.
     */
    public function reset_rate_limiter($capability = null) {
        return $this->resilience_service->reset_rate_limiter($capability);
    }
}

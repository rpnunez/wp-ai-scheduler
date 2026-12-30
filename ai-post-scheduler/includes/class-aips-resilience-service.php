<?php
/**
 * Resilience Service Layer
 *
 * Handles Retry Logic, Circuit Breaker, and Rate Limiting.
 *
 * @package AI_Post_Scheduler
 * @since 1.5.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Resilience_Service
 *
 * Encapsulates resilience patterns to improve system stability.
 */
class AIPS_Resilience_Service {

    /**
     * Error codes that represent permanent "user error" conditions (4xx equivalent).
     * Retrying these wastes tokens and time — the loop exits immediately on a match.
     *
     * These codes are returned by OpenAI/compatible providers and may appear either as
     * structured JSON fields ({"error":{"code":"..."}}) or as substrings within
     * human-readable exception messages forwarded by the active AI provider (Meow
     * forwards raw provider messages; the WordPress AI Client adapter prefixes
     * WP_Error codes as "code: message" and recovers them in extract_error_code()).
     *
     * @var string[]
     */
    const NON_RETRYABLE_CODES = array(
        'invalid_api_key',
        'context_length_exceeded',
        'output_token_limit_reached',
        'model_not_found',
        'invalid_request_error',
        'content_policy_violation',
        'billing_not_active',
        'no_connector',
    );

    /**
     * Capability codes raised by a provider adapter before any remote call is made
     * (e.g. the WordPress AI Client connector cannot do image generation). They are
     * configuration facts, not service faults: retrying cannot succeed, and they
     * must not count toward the circuit breaker for the otherwise-healthy backend.
     *
     * @var string[]
     */
    const PERMANENT_CAPABILITY_CODES = array(
        'text_generation_not_supported',
        'image_generation_not_supported',
        'embeddings_not_supported',
    );

    /**
     * Error codes that should immediately open the circuit breaker without waiting
     * for the failure threshold to be reached.
     *
     * @var string[]
     */
    const IMMEDIATE_OPEN_CODES = array(
        'insufficient_quota',
    );

    /**
     * Error codes that execute_safely() must NOT record as circuit-breaker failures.
     *
     * - circuit_breaker_open / rate_limit_exceeded: self-generated resilience errors;
     *   the CB is already in the correct state.
     * - json_query_unavailable: non-fault sentinel returned by the generate_json closure
     *   when simpleJsonQuery fails due to a method-level issue (not a provider error);
     *   the caller will invoke the text-based fallback instead.
     * - Post output limits and schema errors go to component recovery. Repeating
     *   the same request or opening the circuit cannot fix its result.
     *
     * @var string[]
     */
    const NON_FAULT_CODES = array(
        'circuit_breaker_open',
        'rate_limit_exceeded',
        'json_query_unavailable',
        'output_token_limit_reached',
        'ai_output_budget_invalid',
        'invalid_post_json_shape',
    );

    // Bounds for retrying the local rate-limiter gate inside execute_safely().
    //
    // The local sliding-window limiter (check_rate_limit()) is self-imposed, not a
    // provider error — a burst of calls for a single post (title/content/excerpt)
    // can exhaust it even though the provider itself is healthy. These bounds keep
    // the wait short enough to be safe for synchronous callers (e.g. the "Run Now"
    // AJAX request, subject to PHP max_execution_time) while still giving the
    // window a real chance to free up.
    //
    // If a slot cannot free up within RATE_LIMIT_RETRY_MAX_WAIT_SECONDS, the gate
    // fails immediately instead of sleeping — waiting out a window that is longer
    // than the budget only delays an error that is already unavoidable.

    /**
     * Maximum number of times the local rate-limit gate is re-checked.
     *
     * @var int
     */
    const RATE_LIMIT_RETRY_MAX_ATTEMPTS = 3;

    /**
     * Maximum seconds to sleep on a single rate-limit retry attempt. Doubles as
     * the "is waiting worth it at all?" budget — see wait_for_rate_limit_capacity().
     *
     * @var int
     */
    const RATE_LIMIT_RETRY_MAX_WAIT_SECONDS = 10;

    /**
     * Message-based pattern map.
     *
     * AI provider adapters may forward the raw upstream error message as the PHP
     * exception message with no structured error code to inspect (Meow AI Engine
     * does this).  These patterns match the English-language strings that OpenAI
     * (and compatible providers) actually send so that free-text messages can be
     * mapped to canonical internal codes.
     *
     * Each entry: 'substring_pattern' => 'canonical_code'
     * Patterns are matched case-insensitively via stripos().
     *
     * Transient errors ("high demand", "rate limit exceeded", "overloaded") are
     * intentionally ABSENT — they should be retried normally.
     *
     * @var array<string, string>
     */
    const MESSAGE_PATTERNS = array(
        // ---- Permanent auth / configuration errors ----
        'incorrect api key'             => 'invalid_api_key',
        'invalid api key'               => 'invalid_api_key',
        'no api key provided'           => 'invalid_api_key',
        'api key not found'             => 'invalid_api_key',
        // ---- Quota / billing errors (immediate open) ----
        'exceeded your current quota'   => 'insufficient_quota',
        'you have exceeded your quota'  => 'insufficient_quota',
        'insufficient_quota'            => 'insufficient_quota',
        'quota exceeded'                => 'insufficient_quota',
        'billing_not_active'            => 'billing_not_active',
        'account is not active'         => 'billing_not_active',
        // ---- Output token limit errors (distinct from input context overflow) ----
        'output_token_limit_reached'    => 'output_token_limit_reached',
        'output-token limit'            => 'output_token_limit_reached',
        'output token limit'            => 'output_token_limit_reached',
        'max_output_tokens'             => 'output_token_limit_reached',
        // ---- Context / token limit errors ----
        'maximum context length'        => 'context_length_exceeded',
        'context_length_exceeded'       => 'context_length_exceeded',
        'context window'                => 'context_length_exceeded',
        'token limit'                   => 'context_length_exceeded',
        "reduce the length of your messages" => 'context_length_exceeded',
        // ---- Model errors ----
        'model not found'               => 'model_not_found',
        'does not exist'                => 'model_not_found',
        'model_not_found'               => 'model_not_found',
        // ---- Content policy errors ----
        'content policy'                => 'content_policy_violation',
        'violates our usage policies'   => 'content_policy_violation',
        'content_policy_violation'      => 'content_policy_violation',
        // ---- Invalid request errors ----
        'invalid_request_error'         => 'invalid_request_error',
    );

    /**
     * @var AIPS_Logger_Interface Logger instance
     */
    private $logger;

    /**
     * @var AIPS_Config Configuration manager
     */
    private $config;

    /**
     * Circuit-breaker capability for text, JSON, and image requests.
     *
     * Stored under the legacy transient keys so existing state survives upgrade.
     */
    const CAPABILITY_TEXT = 'text';

    /**
     * Circuit-breaker capability for embedding requests.
     *
     * Embeddings often run on a different backend than text (for example text on
     * Gemini through the WP AI Client while embeddings still go through AI Engine
     * to OpenAI), so their failures must not block text generation.
     */
    const CAPABILITY_EMBEDDING = 'embedding';

    /**
     * @var array<string,array> Circuit breaker state, keyed by capability.
     */
    private $circuit_breaker_states = array();

    /**
     * @var array<string,bool> Whether this instance holds the half-open probe lock, keyed by capability.
     */
    private $owns_half_open_probe = array();

    /**
     * Initialize the Resilience Service.
     *
     * @param AIPS_Logger_Interface|null $logger Logger instance.
     * @param AIPS_Config|null $config Config instance.
     */
    public function __construct(?AIPS_Logger_Interface $logger = null, $config = null) {
        $container = AIPS_Container::get_instance();
        $this->logger = $logger ?: ($container->has(AIPS_Logger_Interface::class) ? $container->make(AIPS_Logger_Interface::class) : new AIPS_Logger());
        $this->config = $config ?: AIPS_Config::get_instance();
        foreach (self::get_capabilities() as $capability) {
            $this->load_circuit_breaker_state($capability);
        }
    }

    // ========================================
    // Retry Logic with Exponential Backoff
    // ========================================

    /**
     * Execute a function with retry logic.
     *
     * Implements exponential backoff with jitter for retry attempts.
     *
     * @param callable $function Function to execute.
     * @param string   $type     Request type for logging.
     * @param string   $prompt   Prompt for logging.
     * @param array    $options  Options for logging.
     * @return mixed Function result or WP_Error.
     */
    public function execute_with_retry($function, $type, $prompt, $options) {
        $retry_config = $this->config->get_retry_config();

        if (!$retry_config['enabled']) {
            return $function();
        }

        $max_attempts = $retry_config['max_attempts'];
        $initial_delay = $retry_config['initial_delay'];
        $attempt = 0;
        $last_error = null;

        while ($attempt < $max_attempts) {
            $attempt++;

            $result = $function();

            // If successful (not a WP_Error), return immediately
            if (!is_wp_error($result)) {
                if ($attempt > 1) {
                    $this->logger->log("Retry successful on attempt {$attempt}", 'info', array(
                        'type' => $type,
                        'attempts' => $attempt,
                    ));
                }
                return $result;
            }

            $error_code = $result->get_error_code();

            // An earlier attempt can pause the only connector. Keep the code, which
            // callers treat as temporary, but say what actually went wrong.
            $previous_message = $last_error !== null ? trim((string) $last_error->get_error_message()) : '';
            if ('' !== $previous_message && 'no_connector' === $error_code) {
                $result = new WP_Error($error_code, sprintf(
                    /* translators: 1: error of the latest attempt, 2: error of the attempt before it. */
                    __('%1$s Previous error: %2$s', 'ai-post-scheduler'),
                    $result->get_error_message(),
                    $previous_message
                ), $result->get_error_data());
            }

            $last_error = $result;

            // Non-fault sentinels (e.g. json_query_unavailable) are not provider errors —
            // retrying them wastes time; the caller handles them via a dedicated fallback path.
            if (in_array($error_code, self::NON_FAULT_CODES, true)) {
                break;
            }

            // Do not retry permanent "user error" conditions, capability gaps, or immediate-open codes — retrying wastes tokens.
            $non_retryable = array_merge(self::NON_RETRYABLE_CODES, self::IMMEDIATE_OPEN_CODES, self::PERMANENT_CAPABILITY_CODES);
            if (in_array($error_code, $non_retryable, true)) {
                $this->logger->log("Non-retryable error '{$error_code}', aborting retry loop", 'error', array(
                    'type'       => $type,
                    'error_code' => $error_code,
                    'error'      => $result->get_error_message(),
                ));
                break;
            }

            // If we've reached max attempts, return the error
            if ($attempt >= $max_attempts) {
                $this->logger->log("Max retry attempts reached ({$max_attempts})", 'error', array(
                    'type' => $type,
                    'error' => $result->get_error_message(),
                ));
                break;
            }

            // Calculate delay with exponential backoff and jitter
            $delay = $this->calculate_retry_delay($attempt, $initial_delay, $retry_config);

            $this->logger->log("Retry attempt {$attempt} failed, waiting {$delay}s before retry", 'warning', array(
                'type' => $type,
                'error' => $result->get_error_message(),
            ));

            sleep($delay);
        }

        return $last_error;
    }

    /**
     * Execute a function with full resilience (Circuit Breaker, Rate Limiter, Retry).
     *
     * Circuit-breaker state is mutated exactly once per execute_safely() call,
     * regardless of how many retry attempts were made internally. Only the
     * breaker for the request's capability (see capability_for_request_type())
     * is checked and mutated.  Callers must
     * NOT call record_failure() / record_success() inside the $function closure;
     * those side-effects are handled here after the retry loop completes.
     *
     * @param callable $function Function to execute.  Must return a non-WP_Error value
     *                           on success, or a WP_Error (with a meaningful error code)
     *                           on failure.  Must NOT call record_failure/record_success.
     * @param string   $type     Request type for logging.
     * @param string   $prompt   Prompt for logging.
     * @param array    $options  Options for logging.
     * @return mixed Function result or WP_Error.
     */
    public function execute_safely($function, $type, $prompt, $options) {
        // Each capability has its own breaker, so embedding failures cannot block text.
        $capability = self::capability_for_request_type($type);

        // Check circuit breaker
        if (!$this->check_circuit_breaker($capability)) {
            $message = self::CAPABILITY_EMBEDDING === $capability
                ? __('Embeddings circuit breaker is open. Too many recent embedding failures.', 'ai-post-scheduler')
                : __('Circuit breaker is open. Too many recent failures.', 'ai-post-scheduler');
            return new WP_Error('circuit_breaker_open', $message, array('capability' => $capability));
        }

        // Check rate limiting, waiting (bounded) for capacity to free up rather than
        // failing a burst of calls (e.g. title/content/excerpt for one post) outright.
        if (!$this->wait_for_rate_limit_capacity($type)) {
            return new WP_Error('rate_limit_exceeded', __('Rate limit exceeded. Please try again later.', 'ai-post-scheduler'));
        }

        // Execute with retry logic
        $result = $this->execute_with_retry($function, $type, $prompt, $options);

        // Mutate circuit-breaker state exactly once per execute_safely() call.
        // Self-generated resilience errors (circuit already open / rate-limited) and
        // the 'json_query_unavailable' signal (a non-fault fallback sentinel) are
        // excluded so that the caller's fallback path can record its own outcome.
        // Permanent capability gaps are configuration facts raised before any remote
        // call — they must not poison the breaker for the healthy request types.
        if (is_wp_error($result)) {
            $code = $result->get_error_code();

            if (!in_array($code, self::NON_FAULT_CODES, true) && !in_array($code, self::PERMANENT_CAPABILITY_CODES, true)) {
                $this->record_failure($code, $capability);
            }
        } else {
            $this->record_success($capability);
        }

        return $result;
    }

    /**
     * Execute a callable with simple retry and exponential backoff.
     *
     * Unlike execute_with_retry() which is designed for AI operations and expects
     * WP_Error returns, this method supports any boolean-returning callable and
     * provides a simple, configurable retry mechanism with exponential backoff.
     *
     * @param callable $callable     Function to execute. Must return true on success, false on failure.
     * @param int      $max_attempts Maximum number of attempts (default: 3, clamped 1-5).
     * @param int      $initial_delay Initial delay in seconds between retries (default: 1).
     * @param bool     $use_backoff  Whether to use exponential backoff (default: true).
     * @return bool True if any attempt succeeded, false if all failed.
     */
    public function retry_with_backoff(callable $callable, int $max_attempts = 3, int $initial_delay = 1, bool $use_backoff = true): bool {
        $max_attempts = max(1, min(5, $max_attempts)); // Clamp between 1-5
        $initial_delay = max(1, $initial_delay); // At least 1 second

        for ($attempt = 1; $attempt <= $max_attempts; $attempt++) {
            $result = $callable();

            if ($result === true) {
                return true;
            }

            // If not the last attempt, wait before retrying
            if ($attempt < $max_attempts) {
                if ($use_backoff) {
                    // Exponential backoff: 1s, 2s, 4s, 8s, etc., capped at 60s
                    $delay = min(60, $initial_delay * pow(2, $attempt - 1));
                } else {
                    $delay = min(60, $initial_delay);
                }
                // Add jitter (0-25% of delay) to prevent thundering herd
                $delay += rand(0, (int) ($delay * 0.25));
                sleep((int) $delay);
            }
        }

        return false;
    }

    /**
     * Calculate retry delay with exponential backoff and jitter.
     *
     * @param int   $attempt       Current attempt number.
     * @param int   $initial_delay Initial delay in seconds.
     * @param array $config        Retry configuration.
     * @return int Delay in seconds.
     */
    private function calculate_retry_delay($attempt, $initial_delay, $config) {
        // Exponential backoff: delay = initial_delay * (2 ^ (attempt - 1))
        $delay = $initial_delay * pow(2, $attempt - 1);

        // Cap at 60 seconds
        $delay = min($delay, 60);

        // Add jitter (random 0-25% of delay) to prevent thundering herd
        if ($config['jitter']) {
            $jitter = rand(0, (int)($delay * 0.25));
            $delay += $jitter;
        }

        return (int) $delay;
    }

    // ========================================
    // Circuit Breaker Pattern
    // ========================================

    /**
     * List the circuit-breaker capabilities, each with its own independent state.
     *
     * @return string[]
     */
    public static function get_capabilities(): array {
        return array(self::CAPABILITY_TEXT, self::CAPABILITY_EMBEDDING);
    }

    /**
     * Map an execute_safely() request type onto a circuit-breaker capability.
     *
     * Only embedding requests get their own breaker. Text, JSON, image, and any
     * other request type share the text breaker.
     *
     * @param string $type Request type (e.g. 'text', 'json', 'image', 'embedding').
     * @return string Capability key.
     */
    public static function capability_for_request_type($type): string {
        $type = is_string($type) ? strtolower($type) : '';
        return in_array($type, array('embedding', 'embeddings'), true) ? self::CAPABILITY_EMBEDDING : self::CAPABILITY_TEXT;
    }

    /**
     * Normalize a capability argument, falling back to the text breaker for unknown values.
     *
     * @param mixed $capability Capability key.
     * @return string
     */
    private function normalize_capability($capability): string {
        return in_array($capability, self::get_capabilities(), true) ? $capability : self::CAPABILITY_TEXT;
    }

    /**
     * Transient key holding a capability's breaker state.
     *
     * The text breaker keeps the legacy key so state persists across upgrade.
     *
     * @param string $capability Capability key.
     * @return string
     */
    private function state_transient_key($capability): string {
        return self::CAPABILITY_TEXT === $capability ? 'aips_circuit_breaker_state' : 'aips_circuit_breaker_state_' . $capability;
    }

    /**
     * Transient key holding a capability's half-open probe lock.
     *
     * @param string $capability Capability key.
     * @return string
     */
    private function probe_lock_key($capability): string {
        return self::CAPABILITY_TEXT === $capability ? 'aips_cb_half_open_probe_lock' : 'aips_cb_half_open_probe_lock_' . $capability;
    }

    /**
     * Default (closed) breaker state.
     *
     * @return array
     */
    private function default_circuit_breaker_state(): array {
        return array(
            'failures' => 0,
            'last_failure_time' => 0,
            'state' => 'closed', // closed, open, half_open
        );
    }

    /**
     * Load a capability's circuit breaker state from its transient.
     *
     * @param string $capability Capability key.
     */
    private function load_circuit_breaker_state($capability = self::CAPABILITY_TEXT) {
        $capability = $this->normalize_capability($capability);
        $state      = get_transient($this->state_transient_key($capability));

        $this->circuit_breaker_states[$capability] = is_array($state)
            ? array_merge($this->default_circuit_breaker_state(), $state)
            : $this->default_circuit_breaker_state();
    }

    /**
     * Save a capability's circuit breaker state to its transient.
     *
     * Uses a TTL longer than the open timeout (at least 7 days) so state
     * cannot silently evaporate mid-outage.
     *
     * @param string $capability Capability key.
     */
    private function save_circuit_breaker_state($capability = self::CAPABILITY_TEXT) {
        $capability = $this->normalize_capability($capability);
        $cb_config  = $this->config->get_circuit_breaker_config();
        $timeout    = isset($cb_config['timeout']) ? (int) $cb_config['timeout'] : 300;
        $ttl        = max(WEEK_IN_SECONDS, $timeout * 4);
        set_transient($this->state_transient_key($capability), $this->circuit_breaker_states[$capability], $ttl);
    }

    /**
     * Whether this instance holds a capability's half-open probe lock.
     *
     * @param string $capability Capability key.
     * @return bool
     */
    private function owns_probe($capability): bool {
        return !empty($this->owns_half_open_probe[$capability]);
    }

    /**
     * Non-mutating check for whether a capability's circuit breaker is currently blocking requests.
     *
     * Returns true only when the breaker is enabled, in 'open' state, and the
     * open timeout has not yet elapsed. Does not transition state or write transients.
     *
     * Scheduling gates should use the default text capability: an open
     * embeddings breaker must not stop posts from being generated.
     *
     * @param string|null $capability Optional. Capability key; null means 'text'. Default 'text'.
     * @return bool True if requests are currently blocked.
     */
    public function is_blocking(?string $capability = self::CAPABILITY_TEXT): bool {
        $capability = $this->normalize_capability($capability);
        $this->load_circuit_breaker_state($capability);
        $cb_config = $this->config->get_circuit_breaker_config();

        if (!$cb_config['enabled']) {
            return false;
        }

        $cb_state = $this->circuit_breaker_states[$capability];
        $state    = $cb_state['state'];
        if ($state === 'half_open') {
            return !$this->owns_probe($capability) && (bool) get_transient($this->probe_lock_key($capability));
        }

        if ($state !== 'open') {
            return false;
        }

        $time_since_failure = time() - (int) $cb_state['last_failure_time'];
        return $time_since_failure < (int) $cb_config['timeout'];
    }

    /**
     * Check if a capability's circuit breaker allows requests.
     *
     * @param string $capability Optional. Capability key. Default 'text'.
     * @return bool True if requests are allowed.
     */
    public function check_circuit_breaker($capability = self::CAPABILITY_TEXT) {
        $capability = $this->normalize_capability($capability);
        $this->load_circuit_breaker_state($capability);
        $cb_config = $this->config->get_circuit_breaker_config();

        if (!$cb_config['enabled']) {
            return true;
        }

        $state        = $this->circuit_breaker_states[$capability]['state'];
        $last_failure = $this->circuit_breaker_states[$capability]['last_failure_time'];
        $timeout      = $cb_config['timeout'];
        $lock_key     = $this->probe_lock_key($capability);
        $log_context  = array('capability' => $capability);

        // Circuit is open (blocking requests)
        if ($state === 'open') {
            $time_since_failure = time() - $last_failure;

            // Check if timeout has passed
            if ($time_since_failure >= $timeout) {
                if (get_transient($lock_key)) {
                    $this->logger->log('Circuit breaker half-open probe already in progress, blocking concurrent request', 'warning', $log_context);
                    return false;
                }

                // Try half-open state
                set_transient($lock_key, 1, 30);
                $this->owns_half_open_probe[$capability] = true;
                $this->circuit_breaker_states[$capability]['state'] = 'half_open';
                $this->save_circuit_breaker_state($capability);
                $this->logger->log('Circuit breaker entering half-open state', 'info', $log_context);
                return true;
            }

            $this->logger->log('Circuit breaker is open, blocking request', 'warning', $log_context);
            return false;
        }

        if ($state === 'half_open') {
            if ($this->owns_probe($capability)) {
                return true;
            }
            if (get_transient($lock_key)) {
                $this->logger->log('Circuit breaker half-open probe already in progress, blocking concurrent request', 'warning', $log_context);
                return false;
            }
            set_transient($lock_key, 1, 30);
            $this->owns_half_open_probe[$capability] = true;
            return true;
        }

        // Circuit is closed, allow requests
        return true;
    }

    /**
     * Record a successful request for a capability's circuit breaker.
     *
     * @param string $capability Optional. Capability key. Default 'text'.
     */
    public function record_success($capability = self::CAPABILITY_TEXT) {
        $capability = $this->normalize_capability($capability);
        $this->load_circuit_breaker_state($capability);
        $cb_config = $this->config->get_circuit_breaker_config();

        if (!$cb_config['enabled']) {
            return;
        }

        $state = $this->circuit_breaker_states[$capability]['state'];

        // If half-open, close the circuit
        if ($state === 'half_open') {
            $previous_failures = (int) $this->circuit_breaker_states[$capability]['failures'];
            $last_failure_time = (int) $this->circuit_breaker_states[$capability]['last_failure_time'];
            $this->circuit_breaker_states[$capability]['state'] = 'closed';
            $this->circuit_breaker_states[$capability]['failures'] = 0;
            $this->owns_half_open_probe[$capability] = false;
            delete_transient($this->probe_lock_key($capability));
            $this->save_circuit_breaker_state($capability);
            $this->logger->log('Circuit breaker closed after successful request', 'info', array('capability' => $capability));

            do_action('aips_circuit_breaker_closed', array(
                'capability'        => $capability,
                'previous_failures' => $previous_failures,
                'last_failure_time' => $last_failure_time,
                'dedupe_key'        => $this->event_dedupe_key('circuit_breaker_closed', $capability),
                'dedupe_window'     => 1800,
            ));
        } elseif ($state === 'closed') {
            // Reset failure count on success
            $this->owns_half_open_probe[$capability] = false;
            $this->circuit_breaker_states[$capability]['failures'] = 0;
            $this->save_circuit_breaker_state($capability);
        }
    }

    /**
     * Record a failed request for a capability's circuit breaker.
     *
     * @param string $error_code Optional. Provider error code.  If this matches one of the
     *                           IMMEDIATE_OPEN_CODES (e.g. 'insufficient_quota'), the circuit
     *                           is opened right away without waiting for the failure threshold.
     * @param string $capability Optional. Capability key. Default 'text'.
     */
    public function record_failure($error_code = '', $capability = self::CAPABILITY_TEXT) {
        $capability = $this->normalize_capability($capability);
        $this->load_circuit_breaker_state($capability);
        $cb_config = $this->config->get_circuit_breaker_config();

        if (!$cb_config['enabled']) {
            return;
        }

        $threshold = $cb_config['failure_threshold'];
        $cb_state  = &$this->circuit_breaker_states[$capability];

        $cb_state['failures']++;
        $cb_state['last_failure_time'] = time();

        // Determine whether to open the circuit
        $was_half_open = $cb_state['state'] === 'half_open';
        $immediate_open = !empty($error_code) && in_array($error_code, self::IMMEDIATE_OPEN_CODES, true);
        $threshold_reached = $cb_state['failures'] >= $threshold;

        if ($was_half_open || $immediate_open || $threshold_reached) {
            $was_already_open = $cb_state['state'] === 'open';
            $cb_state['state'] = 'open';

            $reason = $immediate_open
                ? sprintf('immediate open due to error code: %s', $error_code)
                : ($was_half_open
                    ? 'half-open probe failed'
                    : sprintf('failure threshold reached (%d/%d)', $cb_state['failures'], $threshold));

            $this->logger->log('Circuit breaker opened — ' . $reason, 'error', array(
                'capability' => $capability,
                'failures'   => $cb_state['failures'],
                'threshold'  => $threshold,
                'error_code' => $error_code,
            ));

            // Fire notification action once per transition to open
            if (!$was_already_open) {
                do_action('aips_circuit_breaker_opened', array(
                    'capability'  => $capability,
                    'failures'    => $cb_state['failures'],
                    'threshold'   => $threshold,
                    'error_code'  => $error_code,
                    'reason_code' => $immediate_open ? 'immediate_open' : ($was_half_open ? 'half_open_probe_failed' : 'threshold_reached'),
                    'dedupe_key'    => $this->event_dedupe_key('circuit_breaker_opened', $capability),
                    'dedupe_window' => 1800,
                ));
            }
        }
        unset($cb_state);

        $this->owns_half_open_probe[$capability] = false;
        delete_transient($this->probe_lock_key($capability));
        $this->save_circuit_breaker_state($capability);
    }

    /**
     * Notification dedupe key for a breaker event.
     *
     * The text breaker keeps the legacy key; other capabilities get a suffix so an
     * embeddings alert cannot suppress (or be suppressed by) a text alert.
     *
     * @param string $event      Event slug.
     * @param string $capability Capability key.
     * @return string
     */
    private function event_dedupe_key($event, $capability): string {
        return self::CAPABILITY_TEXT === $capability ? $event : $event . '_' . $capability;
    }

    /**
     * Reset circuit breaker(s) manually.
     *
     * @param string|null $capability Optional. Capability to reset. Null (default) resets every capability.
     * @return bool True on success.
     */
    public function reset_circuit_breaker($capability = null) {
        $capabilities = null === $capability ? self::get_capabilities() : array($this->normalize_capability($capability));

        foreach ($capabilities as $cap) {
            $this->circuit_breaker_states[$cap] = $this->default_circuit_breaker_state();
            $this->owns_half_open_probe[$cap]   = false;
            delete_transient($this->probe_lock_key($cap));
            $this->save_circuit_breaker_state($cap);
        }

        $this->logger->log('Circuit breaker manually reset', 'info', array('capabilities' => $capabilities));
        return true;
    }

    /**
     * Get a capability's circuit breaker status.
     *
     * The returned shape (state, failures, last_failure_time) is unchanged from
     * the single-breaker era, plus a 'capability' key.
     *
     * @param string $capability Optional. Capability key. Default 'text'.
     * @return array Circuit breaker status.
     */
    public function get_circuit_breaker_status($capability = self::CAPABILITY_TEXT) {
        $capability = $this->normalize_capability($capability);
        $this->load_circuit_breaker_state($capability);
        return array_merge($this->circuit_breaker_states[$capability], array('capability' => $capability));
    }

    /**
     * Get every capability's circuit breaker status.
     *
     * @return array<string,array> Status arrays keyed by capability.
     */
    public function get_all_circuit_breaker_statuses(): array {
        $statuses = array();
        foreach (self::get_capabilities() as $capability) {
            $statuses[$capability] = $this->get_circuit_breaker_status($capability);
        }
        return $statuses;
    }

    // ========================================
    // Error Code Helpers
    // ========================================

    /**
     * Attempt to extract a structured provider error code from an exception message.
     *
     * Provider adapters may forward the raw upstream (OpenAI, etc.) error as the PHP
     * exception message — there is no guaranteed structured error code field.  (The
     * WordPress AI Client adapter recovers its own "code: message" prefix before
     * delegating here.)  This method uses a two-step approach:
     *
     * 1. Scan the raw message text for known human-readable patterns (MESSAGE_PATTERNS).
     *    This is the primary path because Meow AI Engine typically surfaces plain-text
     *    OpenAI/provider error strings.
     *
     * 2. If the message contains a JSON blob (OpenAI-style {"error":{"code":...}}),
     *    extract the code/type field and map it through MESSAGE_PATTERNS and the
     *    known code lists for a final lookup.
     *
     * Transient errors ("This model is currently experiencing high demand", empty
     * responses, rate-limit retries) intentionally return '' so the retry loop
     * continues normally.
     *
     * @param string $message Raw exception or error message.
     * @return string Canonical provider error code, or '' when none can be identified.
     */
    public static function extract_error_code_from_message($message) {
        // Step 1: Message pattern matching (primary — covers free-text provider errors)
        foreach (self::MESSAGE_PATTERNS as $pattern => $code) {
            if (stripos($message, $pattern) !== false) {
                return $code;
            }
        }

        // Step 2: JSON blob embedded in the message (OpenAI API response body style)
        $json_start = strpos($message, '{');
        if ($json_start !== false) {
            $json_str = substr($message, $json_start);
            $decoded  = json_decode($json_str, true);
            if (is_array($decoded)) {
                // e.g. {"error": {"code": "invalid_api_key", "type": "...", "message": "..."}}
                $raw_code = '';
                if (!empty($decoded['error']['code'])) {
                    $raw_code = (string) $decoded['error']['code'];
                } elseif (!empty($decoded['error']['type'])) {
                    $raw_code = (string) $decoded['error']['type'];
                }

                if ($raw_code !== '') {
                    // Check against known code lists first (exact match)
                    $all_codes = array_merge(self::NON_RETRYABLE_CODES, self::IMMEDIATE_OPEN_CODES);
                    if (in_array($raw_code, $all_codes, true)) {
                        return $raw_code;
                    }
                    // Fall through to pattern matching on the extracted code string itself
                    foreach (self::MESSAGE_PATTERNS as $pattern => $code) {
                        if (stripos($raw_code, $pattern) !== false) {
                            return $code;
                        }
                    }
                    // Return the raw code from JSON as-is (may be useful for logging)
                    return $raw_code;
                }
            }
        }

        return '';
    }

    // ========================================
    // Rate Limiting
    // ========================================

    /**
     * Check if rate limit allows requests.
     *
     * Each capability has its own sliding window with the configured size, so a
     * bulk embeddings re-index cannot use up the slots that text generation needs.
     *
     * @param string|null $capability Optional. Capability key; null means 'text'. Default 'text'.
     * @return bool True if requests are allowed.
     */
    public function check_rate_limit(?string $capability = self::CAPABILITY_TEXT) {
        $capability = $this->normalize_capability($capability);
        $key        = $this->rate_limit_transient_key($capability);
        $rl_config  = $this->config->get_rate_limit_config();

        if (!$rl_config['enabled']) {
            return true;
        }

        $max_requests = $rl_config['requests'];
        $period = $rl_config['period'];
        $current_time = time();

        // Load rate limiter state from transient. Anything other than an array
        // (missing, or corrupted by an external writer) is treated as empty —
        // array_filter() would otherwise raise a TypeError on PHP 8.
        $requests = get_transient($key);
        if (!is_array($requests)) {
            $requests = array();
        }

        // Remove old requests outside the time window
        $requests = array_filter($requests, function($timestamp) use ($current_time, $period) {
            return ($current_time - $timestamp) < $period;
        });

        // Check if limit exceeded
        if (count($requests) >= $max_requests) {
            $this->logger->log('Rate limit exceeded', 'warning', array(
                'requests'   => count($requests),
                'max'        => $max_requests,
                'period'     => $period,
                'capability' => $capability,
            ));

            do_action('aips_rate_limit_reached', array(
                'current_requests' => count($requests),
                'max_requests'     => $max_requests,
                'period_seconds'   => $period,
                'capability'       => $capability,
                'dedupe_key'       => self::CAPABILITY_TEXT === $capability ? 'rate_limit_reached' : 'rate_limit_reached_' . $capability,
                'dedupe_window'    => 900,
            ));

            return false;
        }

        // Add current request
        $requests[] = $current_time;
        set_transient($key, $requests, $period);

        return true;
    }

    /**
     * Get rate limiter status for one capability.
     *
     * @param string|null $capability Optional. Capability key; null means 'text'. Default 'text'.
     * @return array Rate limiter status.
     */
    public function get_rate_limiter_status(?string $capability = self::CAPABILITY_TEXT) {
        $capability = $this->normalize_capability($capability);
        $rl_config  = $this->config->get_rate_limit_config();
        $requests   = get_transient($this->rate_limit_transient_key($capability));

        if (!is_array($requests)) {
            $requests = array();
        }

        $current_time = time();
        $period = $rl_config['period'];

        // Count recent requests
        $recent_requests = array_filter($requests, function($timestamp) use ($current_time, $period) {
            return ($current_time - $timestamp) < $period;
        });

        return array(
            'enabled' => $rl_config['enabled'],
            'current_requests' => count($recent_requests),
            'max_requests' => $rl_config['requests'],
            'period' => $period,
            'remaining' => max(0, $rl_config['requests'] - count($recent_requests)),
            'capability' => $capability,
        );
    }

    /**
     * Reset rate limiter manually.
     *
     * @param string|null $capability Optional. Capability to reset; null resets every window.
     * @return bool True on success.
     */
    public function reset_rate_limiter(?string $capability = null) {
        $capabilities = null === $capability ? self::get_capabilities() : array($this->normalize_capability($capability));

        foreach ($capabilities as $cap) {
            delete_transient($this->rate_limit_transient_key($cap));
        }

        $this->logger->log('Rate limiter manually reset', 'info', array('capability' => $capability ?? 'all'));
        return true;
    }

    /**
     * Transient key holding a capability's rate-limit window.
     *
     * The text window keeps the legacy key so in-flight counts carry over.
     *
     * @param string $capability Capability key.
     * @return string
     */
    private function rate_limit_transient_key($capability): string {
        return self::CAPABILITY_TEXT === $capability ? 'aips_rate_limiter_requests' : 'aips_rate_limiter_requests_' . $capability;
    }

    /**
     * Wait (bounded, with backoff) for the local rate limiter to allow a request.
     *
     * Unlike execute_with_retry() — which retries a provider call that already
     * failed — this retries the local rate-limit *gate* itself, so a burst of
     * calls (e.g. title/content/excerpt for one post) doesn't fail outright just
     * because it briefly exhausted the sliding window.
     *
     * @param string $type Request type for logging.
     * @return bool True once the rate limiter allows the request (a slot has
     *              already been recorded), false if capacity did not free up
     *              within RATE_LIMIT_RETRY_MAX_ATTEMPTS or if the next slot is
     *              further out than RATE_LIMIT_RETRY_MAX_WAIT_SECONDS.
     */
    private function wait_for_rate_limit_capacity($type) {
        $capability = self::capability_for_request_type($type);

        for ($attempt = 1; $attempt <= self::RATE_LIMIT_RETRY_MAX_ATTEMPTS; $attempt++) {
            if ($this->check_rate_limit($capability)) {
                if ($attempt > 1) {
                    $this->logger->log("Rate limit capacity freed up on attempt {$attempt}", 'info', array(
                        'type' => $type,
                    ));
                }
                return true;
            }

            if ($attempt >= self::RATE_LIMIT_RETRY_MAX_ATTEMPTS) {
                break;
            }

            $wait = $this->seconds_until_rate_limit_slot_frees($capability);

            // Sleeping longer than the budget can never succeed, so don't burn the
            // caller's request time (or PHP's max_execution_time) on a wait we
            // already know is too short to matter — fail fast instead.
            if ($wait > self::RATE_LIMIT_RETRY_MAX_WAIT_SECONDS) {
                $this->logger->log(
                    "Rate limit reached, next slot frees in {$wait}s (over the " . self::RATE_LIMIT_RETRY_MAX_WAIT_SECONDS . 's wait budget) — failing fast',
                    'warning',
                    array('type' => $type)
                );

                return false;
            }

            // A freshly-expired or untracked slot reports 0; still pause briefly so
            // the retry isn't a busy spin.
            $wait = max(1, $wait);

            $this->logger->log("Rate limit reached, waiting {$wait}s before retry (attempt {$attempt})", 'warning', array(
                'type' => $type,
            ));

            sleep($wait);
        }

        return false;
    }

    /**
     * Compute how many seconds remain until enough requests age out of the current
     * rate-limit window for one more request to be admitted.
     *
     * Mirrors the sliding-window filtering in check_rate_limit(): the stored
     * transient can retain timestamps older than the window (check_rate_limit()
     * does not persist its filtered array when it denies a request, and each
     * successful write extends the transient's TTL by a full period), so expired
     * entries are dropped here before measuring. Counting them would understate
     * the wait and make wait_for_rate_limit_capacity() retry too early.
     *
     * When the configured limit has been lowered while requests were already
     * tracked, more than one entry may need to expire; this returns the wait for
     * the newest of those, not merely the oldest tracked request.
     *
     * @param string $capability Optional. Capability key. Default 'text'.
     * @return int Seconds until a slot frees (0 if none are tracked or all have expired).
     */
    private function seconds_until_rate_limit_slot_frees($capability = self::CAPABILITY_TEXT) {
        $rl_config = $this->config->get_rate_limit_config();
        $period = (int) $rl_config['period'];
        $max_requests = (int) $rl_config['requests'];

        $requests = get_transient($this->rate_limit_transient_key($this->normalize_capability($capability)));
        if (!is_array($requests) || empty($requests) || $max_requests < 1) {
            return 0;
        }

        $current_time = time();

        // Drop entries that have already aged out of the window.
        $requests = array_values(array_filter($requests, function($timestamp) use ($current_time, $period) {
            return ($current_time - $timestamp) < $period;
        }));

        if (empty($requests) || count($requests) < $max_requests) {
            return 0;
        }

        sort($requests);

        // Admitting one more request means getting below the limit, so
        // count() - $max_requests + 1 entries must expire; the last of those is at
        // index count() - $max_requests.
        $slot_frees_at = $requests[count($requests) - $max_requests] + $period;

        return max(0, $slot_frees_at - $current_time);
    }
}

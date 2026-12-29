<?php
/**
 * WordPress AI Client Provider
 *
 * Adapts the native WordPress core AI Client (wp_ai_client_prompt(), introduced
 * with the WordPress 7.0 Connectors API) to AIPS_AI_Provider_Interface.
 * Credentials and model selection are handled by core. AIPS applies the site
 * administrator's connector allowlist and failover policy around those calls.
 *
 * The AI Client uses a fluent builder and returns WP_Error on failure. We convert
 * those into exceptions so AIPS_AI_Service's existing try/catch + error
 * classification path applies uniformly across providers.
 *
 * @package AI_Post_Scheduler
 * @since 3.1.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

class AIPS_WP_AI_Client_Provider implements AIPS_AI_Provider_Interface {

	/** Connector failures that should cool down immediately. */
	private const CONNECTOR_CONFIGURATION_FAILURE_CODES = array(
		'invalid_api_key',
		'billing_not_active',
		'insufficient_quota',
		'wpai_connector_not_approved',
	);

	/** Connector failure codes caused by the request rather than the connector. */
	private const NON_FAILOVER_CODES = array(
		'content_policy_violation',
		'context_length_exceeded',
		'invalid_request_error',
		'json_query_unavailable',
		'output_token_limit_reached',
		'ai_output_budget_invalid',
	);

	/** @var array<string,bool> Embeddings support per "connector|model|dimensions". */
	private $embedding_support_cache = array();

	/** @var array<string,true>|null Connectors already counted as failed in the current request, or null outside one. */
	private $request_failures = null;

	/** @var array<string,mixed> Diagnostics for the latest text or JSON request. */
	private $last_request_metadata = array();

	/**
	 * Run one logical request, including its retries.
	 *
	 * A connector that fails several attempts of the same request counts as one
	 * failure, so retrying a single request cannot pause the connector by itself.
	 *
	 * @param callable $request Runs the request and all its attempts.
	 * @return mixed Return value of the callable.
	 */
	public function run_as_single_request(callable $request) {
		$outer                  = $this->request_failures;
		$this->request_failures = array();

		try {
			return $request();
		} finally {
			$this->request_failures = $outer;
		}
	}

	/**
	 * Return safe diagnostics for the latest text or JSON request.
	 *
	 * @return array<string,mixed> Request diagnostics.
	 */
	public function get_last_request_metadata(): array {
		return $this->last_request_metadata;
	}

    /**
     * {@inheritDoc}
     */
    public function get_id(): string {
        return 'wp_ai_client';
    }

    /**
     * {@inheritDoc}
     */
    public function get_label(): string {
        return __('WordPress AI Client', 'ai-post-scheduler');
    }

    /**
     * {@inheritDoc}
     */
    public function is_available(): bool {
        return $this->has_configured_connector();
    }

    /**
     * Explain why the provider cannot currently serve generation requests.
     *
     * @return string Human-readable unavailable reason, or an empty string when ready.
     */
    public function get_unavailable_reason(): string {
        if (!function_exists('wp_ai_client_prompt')) {
            return __('WordPress AI Client is not installed or active.', 'ai-post-scheduler');
        }

        $connectors = $this->get_active_ai_connectors();

        if (empty($connectors)) {
            return __('WordPress AI Client has no active AI connector registered.', 'ai-post-scheduler');
        }

		$config = AIPS_Config::get_instance();
		if ((string) $config->get_option('aips_wp_ai_connector_mode') === 'selected'
			&& empty((array) $config->get_option('aips_wp_ai_connector_ids'))) {
			return __('WordPress AI Client is limited to selected connectors, but none are selected.', 'ai-post-scheduler');
		}

        if (!$this->has_configured_connector($connectors)) {
			return __('WordPress AI Client has no allowed connector with configured credentials.', 'ai-post-scheduler');
        }

        return '';
    }

    /**
     * Return active connectors registered as AI providers.
     *
     * This is intentionally a local registry check. Calling the AI Client's
     * is_supported_for_* methods can make a remote model-catalog request, so it
     * must not be used to decide whether to show a missing-provider notice.
     *
     * @return array<string,array<string,mixed>> Active AI connectors keyed by ID.
     */
	public function get_active_ai_connectors(): array {
        if (!function_exists('wp_get_connectors')) {
            return array();
        }

        $active = array();

        foreach (wp_get_connectors() as $id => $connector) {
            if (!is_array($connector) || ($connector['type'] ?? '') !== 'ai_provider') {
                continue;
            }

            $is_active = $connector['plugin']['is_active'] ?? null;

            if (is_callable($is_active)) {
                try {
                    if (!$is_active()) {
                        continue;
                    }
                } catch (Throwable $e) {
                    continue;
                }
            }

            $active[(string) $id] = $connector;
        }

		/**
		 * Filters active WordPress AI connectors visible to AIPS.
		 *
		 * @param array $active Active AI connectors keyed by provider ID.
		 */
		return (array) apply_filters('aips_wp_ai_client_connectors', $active);
    }

	/**
	 * Whether a connector has locally configured authentication.
	 *
	 * This deliberately does not make a network request. WordPress and the
	 * connector own live credential validation when a request is attempted.
	 *
	 * @param array $connector Connector registry entry.
	 * @return bool
	 */
	public function is_connector_configured(array $connector): bool {
		$authentication = isset($connector['authentication']) && is_array($connector['authentication'])
			? $connector['authentication']
			: array();
		$method = isset($authentication['method']) ? (string) $authentication['method'] : '';

		if ($method === 'none') {
			return true;
		}

		if ($method !== '' && $method !== 'api_key') {
			return true;
		}

		if ($method === '') {
			return false;
		}

		$env_name = isset($authentication['env_var_name']) ? (string) $authentication['env_var_name'] : '';
		if ($env_name !== '') {
			$env_value = getenv($env_name);
			if ($env_value !== false && $env_value !== '') {
				return true;
			}
		}

		$constant_name = isset($authentication['constant_name']) ? (string) $authentication['constant_name'] : '';
		if ($constant_name !== '' && defined($constant_name)) {
			$constant_value = constant($constant_name);
			if (is_string($constant_value) && $constant_value !== '') {
				return true;
			}
		}

		$setting_name = isset($authentication['setting_name']) ? (string) $authentication['setting_name'] : '';
		$stored_value = $setting_name !== '' ? get_option($setting_name, '') : '';

		return is_string($stored_value) && $stored_value !== '';
	}

    /**
     * Whether at least one active AI connector has local authentication.
     *
     * Credential presence is distinct from operational health. The latter may
     * require a remote request and is checked when generation is attempted.
     * Connectors using non-API-key authentication are treated as configured;
     * their provider owns any additional authentication validation.
     *
     * @param array|null $connectors Optional pre-fetched active connectors.
     * @return bool True when a connector is locally configured.
     */
    private function has_configured_connector(?array $connectors = null): bool {
        $connectors = $connectors ?? $this->get_active_ai_connectors();
		$connectors = $this->apply_connector_selection($connectors);
        $configured = false;

        foreach ($connectors as $connector) {
			if (is_array($connector) && $this->is_connector_configured($connector)) {
				$configured = true;
				break;
			}
        }

        /**
         * Filters whether the WordPress AI Client has a configured connector.
         *
         * This supports connectors with authentication mechanisms not represented
         * by the core API-key metadata, without forcing a network health probe.
         *
         * @param bool  $configured Whether local connector configuration was found.
         * @param array $connectors Active AI connector definitions.
         */
        return (bool) apply_filters('aips_wp_ai_client_has_configured_connector', $configured, $connectors);
    }

	/**
	 * Apply the administrator's connector allowlist and priority.
	 *
	 * @param array $connectors Active connector definitions.
	 * @return array
	 */
	private function apply_connector_selection(array $connectors): array {
		$config = AIPS_Config::get_instance();
		$mode   = (string) $config->get_option('aips_wp_ai_connector_mode');

		if ($mode !== 'selected') {
			return $connectors;
		}

		$selected = (array) $config->get_option('aips_wp_ai_connector_ids');
		$ordered  = array();

		foreach ($selected as $connector_id) {
			$connector_id = (string) $connector_id;
			if (isset($connectors[$connector_id])) {
				$ordered[$connector_id] = $connectors[$connector_id];
			}
		}

		return $ordered;
	}

	/**
	 * Resolve configured connectors in the order they should be attempted.
	 *
	 * A null entry preserves compatibility with AI Client implementations that
	 * predate the Connectors registry while still supporting automatic routing.
	 *
	 * @return array<int,string|null>
	 */
	private function get_routing_connector_ids(): array {
		$connectors = $this->apply_connector_selection($this->get_active_ai_connectors());
		$configured = array();

		foreach ($connectors as $connector_id => $connector) {
			if (!is_array($connector) || !$this->is_connector_configured($connector)) {
				continue;
			}

			$configured[] = (string) $connector_id;
		}

		if (!empty($configured)) {
			$failover_enabled = (bool) AIPS_Config::get_instance()->get_option('aips_wp_ai_connector_failover');

			if (!$failover_enabled) {
				return $this->is_connector_cooling_down($configured[0]) ? array() : array($configured[0]);
			}

			return array_values(array_filter($configured, function($connector_id) {
				return !$this->is_connector_cooling_down($connector_id);
			}));
		}

		$config = AIPS_Config::get_instance();
		if ((string) $config->get_option('aips_wp_ai_connector_mode') !== 'selected' && empty($connectors)) {
			return array(null);
		}

		return array();
	}

	/**
	 * Execute an operation against allowed connectors with sequential failover.
	 *
	 * @param callable $operation Receives a connector ID or null for legacy auto-routing.
	 * @return mixed
	 * @throws Exception When no connector can complete the operation.
	 */
	private function execute_with_connector_failover(callable $operation) {
		$connector_ids = $this->get_routing_connector_ids();

		if (empty($connector_ids)) {
			throw new Exception('no_connector: ' . __('No allowed WordPress AI connector is currently available.', 'ai-post-scheduler'));
		}

		$failover_enabled = (bool) AIPS_Config::get_instance()->get_option('aips_wp_ai_connector_failover');
		$last_exception   = null;

		foreach ($connector_ids as $index => $connector_id) {
			try {
				$result = $operation($connector_id);

				if ($connector_id !== null) {
					$this->record_connector_success($connector_id);
				}

				return $result;
			} catch (Throwable $e) {
				$last_exception = $e instanceof Exception ? $e : new Exception($e->getMessage(), 0, $e);
				$error_code     = $this->extract_error_code($e->getMessage());

				$should_fail_over = $this->should_fail_over($error_code, $e->getMessage());

				if ($connector_id !== null && $should_fail_over) {
					$this->record_connector_failure($connector_id, $error_code);
				}

				$has_next = isset($connector_ids[$index + 1]);
				if (!$failover_enabled || !$has_next || !$should_fail_over) {
					break;
				}
			}
		}

		throw $last_exception ?: new Exception('no_connector: ' . __('No WordPress AI connector could complete the request.', 'ai-post-scheduler'));
	}

	/**
	 * Whether an error is appropriate to retry against another connector.
	 *
	 * @param string $error_code Canonical provider error code.
	 * @param string $message    Provider error message.
	 * @return bool
	 */
	private function should_fail_over(string $error_code, string $message = ''): bool {
		if ($error_code === 'prompt_invalid_argument') {
			return stripos($message, 'No models found for provider') !== false;
		}

		return !in_array($error_code, self::NON_FAILOVER_CODES, true);
	}

	/**
	 * Read connector health state.
	 *
	 * @param string $connector_id Connector ID.
	 * @return array
	 */
	public function get_connector_health(string $connector_id): array {
		$health = get_transient($this->get_connector_health_key($connector_id));

		return is_array($health) ? $health : array();
	}

	/**
	 * Return the optional AI plugin's approval state for this caller.
	 *
	 * Connector Approval is experimental and not part of WordPress core, so null
	 * means no active approval layer was detected.
	 *
	 * @param string $connector_id Connector ID.
	 * @return bool|null
	 */
	public function get_connector_approval_status(string $connector_id): ?bool {
		$feature_class = 'WordPress\\AI\\Experiments\\Connector_Approval\\Connector_Approval';
		$store_class   = 'WordPress\\AI\\Connector_Approval\\Approvals_Store';

		if (!defined('AIPS_PLUGIN_BASENAME') || !class_exists($feature_class) || !class_exists($store_class)) {
			return null;
		}

		try {
			$feature = new $feature_class();
			if (!method_exists($feature, 'is_enabled') || !$feature->is_enabled()) {
				return null;
			}

			$store = new $store_class();

			return (bool) $store->is_approved(AIPS_PLUGIN_BASENAME, $connector_id);
		} catch (Throwable $e) {
			return null;
		}
	}

	/**
	 * Whether a connector remains inside its failure cooldown.
	 *
	 * @param string $connector_id Connector ID.
	 * @return bool
	 */
	public function is_connector_cooling_down(string $connector_id): bool {
		$health = $this->get_connector_health($connector_id);
		$error  = isset($health['last_error_code']) ? (string) $health['last_error_code'] : '';

		if ($error === 'wpai_connector_not_approved' && $this->get_connector_approval_status($connector_id) === true) {
			return false;
		}

		$ready_to_cool_down = (int) ($health['failures'] ?? 0) >= 2
			|| in_array($error, self::CONNECTOR_CONFIGURATION_FAILURE_CODES, true);

		return $ready_to_cool_down
			&& !empty($health['cooldown_until'])
			&& (int) $health['cooldown_until'] > time();
	}

	/**
	 * Record a successful connector operation.
	 *
	 * @param string $connector_id Connector ID.
	 * @return void
	 */
	private function record_connector_success(string $connector_id): void {
		set_transient(
			$this->get_connector_health_key($connector_id),
			array(
				'state'        => 'healthy',
				'failures'     => 0,
				'last_success' => time(),
			),
			DAY_IN_SECONDS
		);
	}

	/**
	 * Shortest time to allow one AI request, in seconds.
	 *
	 * Full article and image generations regularly exceed the core client's
	 * 30-second default even when the connector remains healthy.
	 *
	 * @return float
	 */
	private function get_minimum_request_timeout(): float {
		$timeout = (float) AIPS_Config::get_instance()->get_option('aips_wp_ai_request_timeout');

		return max(0.0, (float) apply_filters('aips_wp_ai_client_request_timeout', $timeout));
	}

	/**
	 * Record connector-specific failure state and cooldown.
	 *
	 * @param string $connector_id Connector ID.
	 * @param string $error_code   Canonical error code when available.
	 * @return void
	 */
	private function record_connector_failure(string $connector_id, string $error_code): void {
		$health   = $this->get_connector_health($connector_id);
		$failures = (int) ($health['failures'] ?? 0);
		if (!isset($this->request_failures[$connector_id])) {
			$failures++;
		}
		if ($this->request_failures !== null) {
			$this->request_failures[$connector_id] = true;
		}
		$cooldown = (int) AIPS_Config::get_instance()->get_option(
			in_array($error_code, self::CONNECTOR_CONFIGURATION_FAILURE_CODES, true)
				? 'aips_wp_ai_connector_config_cooldown'
				: 'aips_wp_ai_connector_cooldown'
		);
		$now      = time();

		set_transient(
			$this->get_connector_health_key($connector_id),
			array(
				'state'          => 'cooling_down',
				'failures'       => max(1, $failures),
				'last_failure'   => $now,
				'last_error_code'=> sanitize_key($error_code),
				'cooldown_until' => $now + $cooldown,
			),
			DAY_IN_SECONDS
		);
	}

	/**
	 * Build the private transient key for connector health.
	 *
	 * @param string $connector_id Connector ID.
	 * @return string
	 */
	private function get_connector_health_key(string $connector_id): string {
		return 'aips_wp_ai_health_' . md5($connector_id);
	}

    /**
     * Create a probe builder for capability checks (always uses an empty prompt).
     *
     * Uses WeakMap so that entries are automatically removed when the provider
     * instance is GC'd, preventing stale-cache hits when PHP recycles object
     * identities (which spl_object_hash-keyed static arrays suffer from).
     *
     * @return object|null Prompt builder, or null when unavailable/errored.
     */
    private function create_prompt_builder() {
        static $cache = null;

        if ($cache === null) {
            $cache = new WeakMap();
        }

        // offsetExists() must be used instead of isset() because isset() returns
        // false for null values. We store false in WeakMap to represent unavailable/errored
        // states because WeakMap::offsetExists() in PHP treats null values as unset.
        if ($cache->offsetExists($this)) {
            return false === $cache[$this] ? null : $cache[$this];
        }

        if (!function_exists('wp_ai_client_prompt')) {
            $cache[$this] = false;
            return null;
        }

        $builder = $this->create_client_builder('');
        $cache[$this] = is_wp_error($builder) ? false : $builder;

        return false === $cache[$this] ? null : $cache[$this];
    }

    /**
     * Create an AI Client builder with an AIPS-scoped request timeout.
     *
     * WordPress reads wp_ai_client_default_request_timeout only while the
     * builder is constructed. Registering and removing the filter around that
     * call avoids changing requests made by other plugins.
     *
     * @param string      $prompt  Prompt text.
     * @param object|null $message Original message object for a scoped model event.
     * @return object|WP_Error Prompt builder or client error.
     */
    private function create_client_builder(string $prompt, ?object $message = null) {
		/**
		 * Filters an optional prebuilt WordPress AI prompt builder.
		 *
		 * Returning null delegates builder creation to wp_ai_client_prompt().
		 *
		 * @param object|WP_Error|null       $builder  Replacement builder.
		 * @param string                     $prompt   Prompt text.
		 * @param AIPS_WP_AI_Client_Provider $provider Current provider adapter.
		 * @param object|null                $message  Original message for scoped model events.
		 */
		$builder = apply_filters('aips_wp_ai_client_prompt_builder', null, $prompt, $this, $message);

		if ($builder !== null) {
			if (is_object($builder) && method_exists($builder, 'set_prompt')) {
				$builder->set_prompt($prompt);
			}

			return $builder;
		}

        $minimum_timeout = $this->get_minimum_request_timeout();

        $timeout_filter = static function($default_timeout) use ($minimum_timeout) {
            return max((float) $default_timeout, $minimum_timeout);
        };

        add_filter('wp_ai_client_default_request_timeout', $timeout_filter, PHP_INT_MAX);

        try {
            return wp_ai_client_prompt($message === null ? $prompt : array($message));
        } finally {
            remove_filter('wp_ai_client_default_request_timeout', $timeout_filter, PHP_INT_MAX);
        }
    }

    /**
     * Check whether the builder can perform text generation.
     *
     * @param object|null $builder Optional existing builder to avoid probing twice.
     * @return bool True when the AI Client reports text generation support.
     */
    public function supports_text_generation($builder = null): bool {
        if ($builder === null) {
            $builder = $this->create_prompt_builder();
        }

        if (!is_object($builder)) {
            return false;
        }

        return (bool) $builder->is_supported_for_text_generation();
    }

    /**
     * Check whether the builder can perform image generation.
     *
     * @param object|null $builder Optional existing builder to avoid probing twice.
     * @return bool True when the AI Client reports image generation support.
     */
    public function supports_image_generation($builder = null): bool {
        if ($builder === null) {
            $builder = $this->create_prompt_builder();
        }

        if (!is_object($builder)) {
            return false;
        }

        return (bool) $builder->is_supported_for_image_generation();
    }

    /**
     * Call a fluent builder method, guarding against WP_Error returns.
     *
     * The core builder proxies snake_case calls via __call and converts SDK
     * exceptions into WP_Error returns even for chainable configuration methods.
     * Without this guard a mid-chain WP_Error would fatal on the next chained
     * call (WP_Error has no such methods). The is_callable check is always true
     * for the real __call-based builder; it exists so duck-typed builders (test
     * stubs, future implementations) without the method are skipped gracefully.
     *
     * @param object $builder Current builder instance.
     * @param string $method  Builder method to invoke.
     * @param mixed  ...$args Arguments for the method.
     * @return object The (possibly new) builder instance.
     * @throws Exception When the builder method returns a WP_Error.
     */
    private function chain($builder, string $method, ...$args) {
        if (!is_callable(array($builder, $method))) {
            return $builder;
        }

        $result = $builder->$method(...$args);

        if (is_wp_error($result)) {
            $this->throw_from_wp_error($result);
        }

        return $result;
    }

    /**
     * Build a configured prompt builder from canonical parameters.
     *
     * @param string $prompt Prompt text.
     * @param array       $params       Canonical parameters.
     * @param string|null $connector_id Connector/provider ID, or null for automatic routing.
     * @param object|null $message      Original message for a scoped model event.
     * @return object The Prompt_Builder_With_WP_Error instance.
     * @throws Exception When the AI Client rejects the prompt or a configuration step.
     */
    private function build_prompt(string $prompt, array $params, ?string $connector_id = null, ?object $message = null) {
        $builder = $this->create_client_builder($prompt, $message);

        if (is_wp_error($builder)) {
            $this->throw_from_wp_error($builder);
        }

		if ($connector_id !== null) {
			$builder = $this->chain($builder, 'using_provider', $connector_id);
		}

        // The canonical 'context' and 'instructions' keys carry the stable guidance
        // (voice instructions, output formatting rules) that must apply to every turn.
        // The AI Client models that as a system instruction rather than prompt text.
        $system_instruction = $this->build_system_instruction($params);

        if ($system_instruction !== '') {
            $builder = $this->chain($builder, 'using_system_instruction', $system_instruction);
        }

        // Prior turns are replayed so follow-up prompts can refer back to text the
        // model already produced. withHistory() PREPENDS to the message list, so it
        // must be called exactly once with the full ordered transcript.
        if (!empty($params['messages']) && is_array($params['messages'])) {
            $history = $this->to_history_messages($params['messages']);

            if (!empty($history)) {
                $builder = $this->chain($builder, 'with_history', ...$history);
            }
        }

        // Explicit request models take precedence; otherwise resolve the model
        // for the connector currently being attempted.
        $model = !empty($params['model'])
            ? (string) $params['model']
            : $this->get_model_for_connector(
                (string) $connector_id,
                isset($params['_aips_model_type']) ? (string) $params['_aips_model_type'] : 'text'
            );

        // Model IDs may be a comma-separated preference list.
        if ($model !== '') {
            $preferences = array_filter(array_map('trim', explode(',', $model)));

            if (!empty($preferences)) {
                $builder = $this->chain($builder, 'using_model_preference', ...array_values($preferences));
            }
        }

        if (isset($params['temperature'])) {
            $builder = $this->chain($builder, 'using_temperature', (float) $params['temperature']);
        }

        $max_tokens = isset($params['max_tokens']) ? $params['max_tokens'] : (isset($params['maxTokens']) ? $params['maxTokens'] : null);

        if ($max_tokens !== null) {
            $builder = $this->chain($builder, 'using_max_tokens', (int) $max_tokens);
        }

        return $builder;
    }

    /**
     * Fully-qualified names of the AI Client message DTOs.
     *
     * These are raw SDK classes shipped with WordPress core's AI Client — unlike
     * the prompt builder they are not wrapped, so every use must be guarded to
     * keep the plugin loadable when the AI Client is absent.
     */
    private const DTO_USER_MESSAGE  = 'WordPress\\AiClient\\Messages\\DTO\\UserMessage';
    private const DTO_MODEL_MESSAGE = 'WordPress\\AiClient\\Messages\\DTO\\ModelMessage';
    private const DTO_MESSAGE_PART  = 'WordPress\\AiClient\\Messages\\DTO\\MessagePart';

    /**
     * Whether the AI Client message DTOs needed for history are present.
     *
     * @return bool
     */
    private function has_message_dtos(): bool {
        return class_exists(self::DTO_USER_MESSAGE)
            && class_exists(self::DTO_MODEL_MESSAGE)
            && class_exists(self::DTO_MESSAGE_PART);
    }

    /**
     * Convert canonical conversation turns into AI Client Message objects.
     *
     * MessagePart infers a TEXT part from a string, and UserMessage/ModelMessage
     * each take an array of parts.
     *
     * Any malformed turn throws rather than being skipped. A conversational
     * follow-up prompt deliberately omits the article ("generate a title for the
     * article you just wrote"), so quietly sending it without the history behind
     * it would not fail — it would produce a confidently fabricated answer that
     * gets saved to the post. Failing loudly lets the resilience layer surface it
     * and the caller mark the component incomplete.
     *
     * @param array $turns Canonical turns from AIPS_AI_Conversation.
     * @return array List of Message objects; empty when the DTOs are unavailable.
     * @throws Exception When a turn cannot be represented as a Message.
     */
    private function to_history_messages(array $turns): array {
        if (!$this->has_message_dtos()) {
            return array();
        }

        $user_class  = self::DTO_USER_MESSAGE;
        $model_class = self::DTO_MODEL_MESSAGE;
        $part_class  = self::DTO_MESSAGE_PART;

        $messages = array();

        foreach ($turns as $turn) {
            // MessagePart rejects empty strings, and a skipped turn would break the
            // strict user/model alternation the SDK validates before generating.
            if (!is_array($turn) || !isset($turn['role'], $turn['text']) || trim((string) $turn['text']) === '') {
                throw new Exception('invalid_conversation_history: ' . __('Conversation history contains a malformed turn.', 'ai-post-scheduler'));
            }

            $part = new $part_class((string) $turn['text']);

            $messages[] = ($turn['role'] === AIPS_AI_Conversation::ROLE_MODEL)
                ? new $model_class(array($part))
                : new $user_class(array($part));
        }

        return $messages;
    }

    /**
     * Assemble the system instruction from the canonical context/instructions keys.
     *
     * AIPS_AI_Service forwards both keys for every provider; Meow passes them to
     * simpleTextQuery() as separate channels. The AI Client has a single system
     * instruction slot, so the two are joined in the order the plugin builds them
     * (context first, then any explicit instructions).
     *
     * @param array $params Canonical parameters.
     * @return string System instruction text, or '' when neither key is set.
     */
    private function build_system_instruction(array $params): string {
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
     * Convert a WP_Error result into an exception carrying its code and message.
     *
     * @param WP_Error $error Error returned by the AI Client.
     * @return void
     * @throws Exception Always.
     */
    private function throw_from_wp_error(WP_Error $error): void {
        // Prefix with the error code so extract_error_code() can recover it.
        $code = $error->get_error_code();
        $message = $error->get_error_message();

        throw new Exception($code ? $code . ': ' . $message : $message);
    }

	/**
	 * Generate text on one connector while observing the model chosen by WordPress.
	 *
	 * Applying optional sampling after model selection preserves the eligible
	 * model set and also works when a preference or connector falls back.
	 *
	 * @param string      $prompt       Prompt text.
	 * @param array       $params       Canonical parameters.
	 * @param string|null $connector_id Connector selected for this attempt.
	 * @param array|null  $schema       Requested JSON schema, if any.
	 * @return string|array|null Text, legacy decoded JSON, or a JSON fallback signal.
	 * @throws Exception When the connector or selected model cannot serve the request.
	 */
	private function run_text_attempt(string $prompt, array $params, ?string $connector_id, ?array $schema = null) {
		$submitted = !empty($this->last_request_metadata['submitted']);
		$post_generation = !empty($params['post_generation']);
		$temperature = isset($params['temperature']) ? (float) $params['temperature'] : null;
		$max_tokens = $params['max_tokens'] ?? $params['maxTokens'] ?? null;
		$this->last_request_metadata = array(
			'route'           => $connector_id === null ? null : 'wp_ai_client:' . $connector_id,
			'model'           => null,
			'max_tokens'      => $max_tokens === null ? null : (int) $max_tokens,
			'temperature'     => $post_generation ? null : $temperature,
			'omitted_options' => $post_generation && $temperature !== null
				? array('temperature' => 'model_support_unknown')
				: array(),
			'usage'           => null,
			'finish_reason'   => null,
			'submitted'       => $submitted,
		);

		$message = null;
		if ($prompt !== '' && $this->has_message_dtos()) {
			$user_class = self::DTO_USER_MESSAGE;
			$part_class = self::DTO_MESSAGE_PART;
			$message = new $user_class(array(new $part_class($prompt)));
		}
		if ($post_generation) {
			unset($params['temperature']);
		}
		$builder = $this->build_prompt($prompt, $params, $connector_id, $message);
		if ($schema !== null) {
			if (!is_callable(array($builder, 'as_json_response'))) {
				return null;
			}
			$builder = $this->chain($builder, 'as_json_response', $schema);
		}

		$schema_unavailable = false;
		$budget_error = null;
		$managed = false;
		$selected_model = null;
		$original_config = null;
		$observe_model = function($event) use ($message, $post_generation, $temperature, $schema, &$managed, &$schema_unavailable, &$budget_error, &$selected_model, &$original_config) {
			// Other plugins may generate in WordPress hooks while our request is
			// pending. Only act on the original AIPS message in the model event.
			if (!is_object($event) || !method_exists($event, 'getMessages') || !method_exists($event, 'getModel')
				|| !in_array($message, $event->getMessages(), true)) {
				return;
			}
			$model = $event->getModel();
			$provider_id = $model->providerMetadata()->getId();
			$metadata = $model->metadata();
			$model_id = $metadata->getId();
			$managed = is_a($model, 'Meow_MWAI_Labs_WPAI_Gateway_Model');
			$this->last_request_metadata['route'] = ($managed ? 'wp_ai_client:meow_managed:' : 'wp_ai_client:') . $provider_id;
			$this->last_request_metadata['model'] = $model_id;
			$config = $model->getConfig();
			$this->last_request_metadata['max_tokens'] = $config->getMaxTokens();
			$this->last_request_metadata['temperature'] = $config->getTemperature();

			if ($post_generation && $managed && $schema !== null) {
				$schema_unavailable = true;
				throw new Exception('json_query_unavailable: ' . __('The Meow-managed connector does not enforce JSON schemas.', 'ai-post-scheduler'));
			}
			if ($post_generation && $this->uses_standard_openai_responses($model)
				&& isset($this->last_request_metadata['max_tokens']) && $this->last_request_metadata['max_tokens'] < 16) {
				$budget_error = new Exception('ai_output_budget_invalid: ' . __('OpenAI Responses requires at least 16 output tokens.', 'ai-post-scheduler'));
				throw $budget_error;
			}
			$this->last_request_metadata['submitted'] = true;
			if (!$post_generation || $temperature === null) {
				return;
			}

			$reason = $this->get_temperature_omission_reason($model, $model_id, $metadata, $config, $temperature);
			if ($reason !== null) {
				$this->last_request_metadata['omitted_options']['temperature'] = $reason;
				return;
			}
			$selected_model = $model;
			$original_config = $config;
			$config = clone $config;
			$config->setTemperature($temperature);
			$model->setConfig($config);
			$this->last_request_metadata['temperature'] = $temperature;
			unset($this->last_request_metadata['omitted_options']['temperature']);
		};

		$hook = 'wp_ai_client_before_generate_result';
		if ($message !== null) {
			add_action($hook, $observe_model, PHP_INT_MAX);
		}
		try {
			$uses_core_builder = is_a($builder, 'WP_AI_Client_Prompt_Builder');
			if (!$uses_core_builder || $message === null) {
				$this->last_request_metadata['submitted'] = true;
			}
			$has_rich_result = method_exists($builder, 'generate_text_result')
				|| ($uses_core_builder
					&& method_exists('WordPress\AiClient\Builders\PromptBuilder', 'generateTextResult'));
			$result = $has_rich_result ? $builder->generate_text_result() : $builder->generate_text();
		} catch (Throwable $error) {
			$result = $error;
		} finally {
			if ($message !== null) {
				remove_action($hook, $observe_model, PHP_INT_MAX);
			}
			if ($selected_model !== null) {
				$selected_model->setConfig($original_config);
			}
		}

		if ($schema_unavailable || $budget_error !== null) {
			$this->last_request_metadata['submitted'] = $submitted;
			if ($budget_error !== null) {
				throw $budget_error;
			}
			return null;
		}
		if ($result instanceof Throwable) {
			throw $result;
		}
		if (is_wp_error($result)) {
			if ($result->get_error_code() === 'prompt_token_limit_reached') {
				$this->last_request_metadata['finish_reason'] = 'length';
				if ($post_generation) {
					throw new Exception('output_token_limit_reached: ' . $result->get_error_message());
				}
			}
			$this->throw_from_wp_error($result);
		}
		$this->last_request_metadata['submitted'] = true;
		if (is_object($result) && method_exists($result, 'toText')) {
			$this->read_text_result_metadata($result, $managed);
			if ($post_generation && $this->last_request_metadata['finish_reason'] === 'length') {
				throw new Exception('output_token_limit_reached: ' . __('The model reached its output-token limit.', 'ai-post-scheduler'));
			}
			return $result->toText();
		}
		return is_array($result) ? $result : (string) $result;
	}

	/**
	 * Check both the known connector mapping and the resolved model's option metadata.
	 *
	 * @param object $model       Resolved model instance.
	 * @param string $model_id    Resolved model identifier.
	 * @param object $metadata    SDK model metadata.
	 * @param object $config      SDK model configuration.
	 * @param float  $temperature Requested temperature.
	 * @return string|null A safe omission reason, or null when supported.
	 */
	private function get_temperature_omission_reason($model, string $model_id, $metadata, $config, float $temperature): ?string {
		if ($this->uses_standard_openai_responses($model)) {
			$effort = $config->getCustomOptions()['reasoning']['effort'] ?? 'none';
			if ($effort !== 'none'
				|| !preg_match('/^gpt-(?:4o(?:-mini)?|4\.1(?:-mini|-nano)?|5\.[24](?:-mini|-nano)?)(?:-\d{4}-\d{2}-\d{2})?$/D', $model_id)) {
				return 'model_sampling_unverified';
			}
		} elseif (is_a($model, 'WordPress\GoogleAiProvider\Models\GoogleTextGenerationModel')) {
			// Older Gemini aliases can resolve to newer sampling-free models.
			// Use only model IDs qualified with a supported, explicit version.
			if (str_ends_with($model_id, '-latest')
				|| !preg_match('/^gemini-3\.[01]-(?:flash|pro)(?:-[a-z0-9]+)*$/D', $model_id)) {
				return 'model_sampling_unverified';
			}
		} else {
			return 'connector_sampling_unverified';
		}

		foreach ($metadata->getSupportedOptions() as $option) {
			if (($option->getName()->value ?? null) === 'temperature' && $option->isSupportedValue($temperature)) {
				return null;
			}
		}
		return 'model_option_unsupported';
	}

	/**
	 * Whether the official OpenAI connector has its standard Responses transport.
	 *
	 * API profiles can replace the endpoint and rewrite the payload. A profile
	 * filter is therefore enough to mark this route unverified.
	 *
	 * @param object $model Resolved model.
	 * @return bool
	 */
	private function uses_standard_openai_responses($model): bool {
		if (!is_a($model, 'WordPress\OpenAiAiProvider\Models\OpenAiTextGenerationModel')
			|| has_filter('ai_provider_for_openai_api_profile') !== false) {
			return false;
		}
		return !is_a($model->getRequestAuthentication(), 'WordPress\OpenAiAiProvider\Contracts\OpenAiApiProfileAwareAuthenticationInterface');
	}

	/**
	 * Add metadata supplied by a rich WordPress text result.
	 *
	 * @param object $result  WordPress AI result.
	 * @param bool   $managed Whether a Meow gateway supplied the result.
	 * @return void
	 */
	private function read_text_result_metadata($result, bool $managed): void {
		if (method_exists($result, 'getProviderMetadata')) {
			$provider_id = $result->getProviderMetadata()->getId();
			$this->last_request_metadata['route'] = ($managed ? 'wp_ai_client:meow_managed:' : 'wp_ai_client:') . $provider_id;
		}
		if (method_exists($result, 'getModelMetadata')) {
			$this->last_request_metadata['model'] = $result->getModelMetadata()->getId();
		}
		if (method_exists($result, 'getTokenUsage')) {
			$usage = $result->getTokenUsage();
			if (is_object($usage)) {
				foreach (array(
					'input_tokens' => 'getPromptTokens',
					'output_tokens' => 'getCompletionTokens',
					'reasoning_tokens' => 'getThoughtTokens',
					'total_tokens' => 'getTotalTokens',
				) as $key => $getter) {
					$this->last_request_metadata['usage'][$key] = method_exists($usage, $getter) ? $usage->$getter() : null;
				}
			}
		}
		if (!$managed && method_exists($result, 'getCandidates')) {
			$candidate = $result->getCandidates()[0] ?? null;
			if (is_object($candidate) && method_exists($candidate, 'getFinishReason')) {
				$reason = $candidate->getFinishReason();
				$this->last_request_metadata['finish_reason'] = is_string($reason) ? $reason : ($reason->value ?? null);
			}
		}
	}

    /**
     * {@inheritDoc}
     */
    public function generate_text(string $prompt, array $params): string {
		$this->last_request_metadata = array('submitted' => false);
		return (string) $this->execute_with_connector_failover(function($connector_id) use ($prompt, $params) {
			return $this->run_text_attempt($prompt, $params, $connector_id);
		});
    }

    /**
     * {@inheritDoc}
     */
    public function generate_json(?string $prompt, array $params): ?array {
        $this->last_request_metadata = array('submitted' => false);
        // Native structured JSON requires a schema; without one, fall back to the
        // service's text-based JSON extraction.
        if (empty($params['json_schema']) || !is_array($params['json_schema'])) {
            return null;
        }

		return $this->execute_with_connector_failover(function($connector_id) use ($prompt, $params) {
			$result = $this->run_text_attempt((string) $prompt, $params, $connector_id, $params['json_schema']);
			if ($result === null) {
				return null;
			}

			$decoded = is_array($result) ? $result : json_decode((string) $result, true);

			return is_array($decoded) ? $decoded : null;
		});
    }

    /**
     * {@inheritDoc}
     */
    public function generate_image(string $prompt, array $params): string {
		return $this->execute_with_connector_failover(function($connector_id) use ($prompt, $params) {
			$builder = $this->build_prompt($prompt, $params, $connector_id);
			$result  = $builder->generate_image();

			if (is_wp_error($result)) {
				$this->throw_from_wp_error($result);
			}

			// The client returns a file object; expose a usable URL/data URI string.
			if (is_object($result) && method_exists($result, 'getDataUri')) {
				return $result->getDataUri();
			}

			if (is_array($result) && !empty($result[0])) {
				$first = $result[0];

				return (is_object($first) && method_exists($first, 'getDataUri')) ? $first->getDataUri() : (string) $first;
			}

			return is_string($result) ? $result : '';
		});
    }

    /**
     * {@inheritDoc}
     *
     * Uses WordPress's native embeddings API (wp_ai_client_embedding(), WordPress 7.2+)
     * on the first configured connector that supports the requested model. Meow
     * Apps AI Engine is used only when no connector can serve the model natively
     * (for example the native API is missing, or the model is an OpenAI model and
     * only the Google connector is configured), which keeps existing installs working.
     *
     * Embedding vectors are only comparable within one model, so the model is
     * always explicit: params['model'] (AIPS_Embeddings_Service fills it from
     * aips_embeddings_model).
     */
    public function generate_embedding(string $text, array $params): array {
        $model      = isset($params['model']) ? trim((string) $params['model']) : '';
        $dimensions = isset($params['dimensions']) ? (int) $params['dimensions'] : 0;

        $native = $this->generate_native_embedding($text, $model, $dimensions);
        if ($native !== null) {
            return $native;
        }

        // Compatibility with AI Client versions exposing embeddings on the prompt builder.
        if (!function_exists('wp_ai_client_embedding') && !has_filter('aips_wp_ai_client_embedding_builder') && $this->is_available() && $this->supports_native_embeddings()) {
            $params['_aips_model_type'] = 'embeddings';
            return $this->execute_with_connector_failover(function($connector_id) use ($text, $params) {
                $builder = $this->build_prompt($text, $params, $connector_id);
                $result = $builder->generate_embedding();
                if (is_wp_error($result)) { $this->throw_from_wp_error($result); }
                if (is_array($result) && !empty($result)) { return $result; }
                throw new Exception('empty_response: ' . __('AI provider returned an empty embedding response.', 'ai-post-scheduler'));
            });
        }

        $meow = new AIPS_Meow_AI_Provider();
        if ($meow->is_available() && $meow->supports_embeddings()) {
            return $meow->generate_embedding($text, $params);
        }

        throw new Exception('embeddings_not_supported: ' . __('No WordPress AI connector supports the configured embeddings model, and Meow Apps AI Engine is not available.', 'ai-post-scheduler'));
    }

    /**
     * Generate an embedding through wp_ai_client_embedding() on a supporting connector.
     *
     * Connectors that do not support the model are skipped without counting as
     * failures. Once a connector supports the model, its errors are real provider
     * errors: they follow the same failover rules as text and are thrown, never
     * silently routed to AI Engine.
     *
     * @param string $text       Text to embed.
     * @param string $model      Embeddings model ID.
     * @param int    $dimensions Requested vector size, or 0 for the model default.
     * @return array|null Embedding vector, or null when no connector supports the model natively.
     * @throws Exception When a supporting connector fails.
     */
    private function generate_native_embedding(string $text, string $model, int $dimensions): ?array {
        $connector_ids = $this->get_embedding_connector_ids();

        if (empty($connector_ids)) {
            return null;
        }

        $failover_enabled     = (bool) AIPS_Config::get_instance()->get_option('aips_wp_ai_connector_failover');
        $last_exception       = null;
        $supported_ids        = array();
        $available_embeddings = null;

        foreach ($connector_ids as $connector_id) {
            $connector_model = $model !== '' ? $model : $this->get_model_for_connector((string) $connector_id, 'embeddings');
            $builder         = null;

            if ($connector_model !== '') {
                $builder = $this->build_embedding_request($text, (string) $connector_id, $connector_model, $dimensions);
            } else {
                if ($available_embeddings === null) {
                    $available_embeddings = $this->get_available_models_by_connector(false, 'embeddings', true);
                }

                $candidates                  = array();
                $configured_embeddings_model = trim((string) AIPS_Config::get_instance()->get_option('aips_embeddings_model', ''));
                if ($configured_embeddings_model !== '') {
                    $candidates[] = $configured_embeddings_model;
                }

                if (isset($available_embeddings[$connector_id]['models']) && is_array($available_embeddings[$connector_id]['models'])) {
                    foreach (array_keys($available_embeddings[$connector_id]['models']) as $candidate_id) {
                        $candidate_id = trim((string) $candidate_id);
                        if ($candidate_id !== '' && !in_array($candidate_id, $candidates, true)) {
                            $candidates[] = $candidate_id;
                        }
                    }
                }

                foreach ($candidates as $candidate_model) {
                    $builder = $this->build_embedding_request($text, (string) $connector_id, $candidate_model, $dimensions);
                    if ($builder !== null) {
                        break;
                    }
                }
            }

            if ($builder !== null) {
                $supported_ids[$connector_id] = $builder;
            }
        }

        if (empty($supported_ids)) {
            return null;
        }

        // Once a connector supports the model, embeddings stay native: a cooldown
        // must never send them to AI Engine, whose vectors live in another space.
        if (!$failover_enabled) {
            $supported_ids = array_slice($supported_ids, 0, 1, true);
        }

        foreach (array_keys($supported_ids) as $connector_id) {
            if ($this->is_connector_cooling_down((string) $connector_id)) {
                unset($supported_ids[$connector_id]);
            }
        }

        if (empty($supported_ids)) {
            throw new Exception('no_connector: ' . __('Every WordPress AI connector that supports the embeddings model is cooling down after recent failures.', 'ai-post-scheduler'));
        }

        $remaining = count($supported_ids);

        foreach ($supported_ids as $connector_id => $builder) {
            $remaining--;

            try {
                $result = $builder->generate_embedding();

                if (is_wp_error($result)) {
                    $this->throw_from_wp_error($result);
                }

                $vector = $this->embedding_to_array($result);
                if (empty($vector)) {
                    throw new Exception('empty_response: ' . __('The WordPress AI connector returned an empty embedding.', 'ai-post-scheduler'));
                }

                $this->record_connector_success($connector_id);
                return $vector;
            } catch (Throwable $e) {
                $last_exception   = $e instanceof Exception ? $e : new Exception($e->getMessage(), 0, $e);
                $error_code       = $this->extract_error_code($e->getMessage());
                $should_fail_over = $this->should_fail_over($error_code, $e->getMessage());

                if ($should_fail_over) {
                    $this->record_connector_failure($connector_id, $error_code);
                }

                if (!$failover_enabled || $remaining < 1 || !$should_fail_over) {
                    break;
                }
            }
        }

        throw $last_exception;
    }

    /**
     * Allowed, configured connectors to check for embeddings, in priority order.
     *
     * Unlike text routing, every allowed connector is considered even when failover
     * is off: a connector that cannot serve the embeddings model is not a failure.
     * Cooldown is applied later, after model support is known, so a cooling
     * connector neither hides embeddings support nor triggers an AI Engine fallback.
     *
     * @return string[]
     */
    public function get_embedding_connector_ids(): array {
        if (!function_exists('wp_ai_client_embedding') && !has_filter('aips_wp_ai_client_embedding_builder')) {
            return array();
        }

        $connectors = $this->apply_connector_selection($this->get_active_ai_connectors());
        $ids        = array();

        foreach ($connectors as $connector_id => $connector) {
            $connector_id = (string) $connector_id;
            if (is_array($connector) && $this->is_connector_configured($connector)) {
                $ids[] = $connector_id;
            }
        }

        return $ids;
    }

    /**
     * Build an embeddings request for one connector, or null when it cannot serve it.
     *
     * Support checks can query the connector's model catalog, so results are
     * memoized for the lifetime of this provider instance.
     *
     * @param string $text         Text to embed.
     * @param string $connector_id Connector (provider) ID.
     * @param string $model        Embeddings model ID.
     * @param int    $dimensions   Requested vector size, or 0 for the model default.
     * @return object|null Configured builder, or null when unsupported.
     */
    private function build_embedding_request(string $text, string $connector_id, string $model, int $dimensions) {
        $support_key = $connector_id . '|' . $model . '|' . $dimensions;
        $supported   = &$this->embedding_support_cache;
        if (isset($supported[$support_key]) && false === $supported[$support_key]) {
            return null;
        }

        try {
            $builder = $this->create_embedding_builder($text);
            if (!is_object($builder) || is_wp_error($builder)) {
                return null;
            }

            $builder = $this->chain($builder, 'using_provider_model', $connector_id, $model);
            if ($dimensions > 0) {
                $builder = $this->chain($builder, 'using_dimensions', $dimensions);
            }

            if (!isset($supported[$support_key])) {
                $supported[$support_key] = !is_callable(array($builder, 'is_supported')) || (bool) $builder->is_supported();
            }

            return $supported[$support_key] ? $builder : null;
        } catch (Throwable $e) {
            // Unknown model for this provider, or a configuration error: not a provider failure.
            $supported[$support_key] = false;
            return null;
        }
    }

    /**
     * Create a WordPress AI Client embedding builder for one input text.
     *
     * Embeddings get their own builder from wp_ai_client_embedding(); the prompt
     * builder has no embeddings method.
     *
     * @param string $text Text to embed.
     * @return object|WP_Error|null Embedding builder, client error, or null when unavailable.
     */
    private function create_embedding_builder(string $text) {
        /**
         * Filters an optional prebuilt WordPress AI embedding builder.
         *
         * Returning null delegates builder creation to wp_ai_client_embedding().
         *
         * @param object|WP_Error|null       $builder  Replacement builder.
         * @param string                     $text     Text to embed.
         * @param AIPS_WP_AI_Client_Provider $provider Current provider adapter.
         */
        $builder = apply_filters('aips_wp_ai_client_embedding_builder', null, $text, $this);

        if ($builder !== null) {
            return $builder;
        }

        if (!function_exists('wp_ai_client_embedding')) {
            return null;
        }

        $minimum_timeout = $this->get_minimum_request_timeout();
        $timeout_filter  = static function($default_timeout) use ($minimum_timeout) {
            return max((float) $default_timeout, $minimum_timeout);
        };

        add_filter('wp_ai_client_default_request_timeout', $timeout_filter, PHP_INT_MAX);

        try {
            return wp_ai_client_embedding($text);
        } finally {
            remove_filter('wp_ai_client_default_request_timeout', $timeout_filter, PHP_INT_MAX);
        }
    }

    /**
     * Convert an AI Client embedding result into a list of floats.
     *
     * @param mixed $embedding Embedding DTO, or an array of floats.
     * @return float[]
     */
    private function embedding_to_array($embedding): array {
        if (is_object($embedding) && method_exists($embedding, 'getValues')) {
            $embedding = $embedding->getValues();
        }

        if (!is_array($embedding)) {
            return array();
        }

        return array_map('floatval', array_values($embedding));
    }

    /**
     * {@inheritDoc}
     */
    public function supports_native_json(): bool {
        $builder = $this->create_prompt_builder();

        return is_object($builder) && is_callable([$builder, 'as_json_response']);
    }

    /**
     * {@inheritDoc}
     */
    public function supports_embeddings(): bool {
        // Local check only: whether a connector can serve the configured model is
        // decided per request, with AI Engine as the fallback.
        if (!empty($this->get_embedding_connector_ids())) {

            return true;
        }

        $meow = new AIPS_Meow_AI_Provider();
        return $meow->is_available() && $meow->supports_embeddings();
    }

    /**
     * Whether the native WordPress AI Client builder supports embeddings.
     *
     * @return bool
     */
    public function supports_native_embeddings(): bool {
        $builder = $this->create_prompt_builder();

        return is_object($builder) && is_callable(array($builder, 'generate_embedding'));
    }

    /**
     * {@inheritDoc}
     *
     * Requires local connector configuration and the AI Client message DTOs used
     * to build the history payload. Live text capability is checked by the
     * generation call so temporary network failures do not disable the UI.
     */
    public function supports_conversation(): bool {
        return $this->has_message_dtos() && $this->is_available();
    }

    /**
     * {@inheritDoc}
     */
    public function extract_error_code(string $message): string {
        // generate_*() prefix WP_Error codes as "code: message"; recover the code
        // when present, otherwise fall back to free-text pattern matching.
        if (preg_match('/^([a-z0-9_\-]+):\s/i', $message, $matches)) {
            return $matches[1];
        }

        return AIPS_Resilience_Service::extract_error_code_from_message($message);
    }

    /**
     * Transient key for caching discovered WP AI Client models.
     */
    private const MODELS_CACHE_TRANSIENT = 'aips_wp_ai_available_models_v2';

    /**
     * Clear the cached WP AI Client model catalog.
     *
     * @return void
     */
    public static function clear_available_models_cache(): void {
        delete_transient(self::MODELS_CACHE_TRANSIENT);
    }

    /**
     * Return available models grouped by active/allowed connector.
     *
     * @param bool $force_refresh Whether to bypass the transient cache.
     * @return array<string,array{label:string,models:array<string,string>}>
     */
    public function get_available_models_by_connector(bool $force_refresh = false, ?string $generation_type = null, bool $include_disallowed = false): array {
        $connectors = $this->get_active_ai_connectors();
        $catalog = !$force_refresh ? get_transient(self::MODELS_CACHE_TRANSIENT) : false;
        $catalog_ids = is_array($catalog) ? array_keys($catalog) : array();
        $connector_ids = array_keys($connectors);

        if (!is_array($catalog)
            || array_diff($connector_ids, $catalog_ids)
            || array_diff($catalog_ids, $connector_ids)) {
            $catalog   = array();

            foreach ($connectors as $connector_id => $connector) {
                $label = isset($connector['name']) && is_string($connector['name']) && $connector['name'] !== ''
                    ? $connector['name']
                    : ucfirst((string) $connector_id);
                $catalog[(string) $connector_id] = array(
                    'label'  => $label,
                    'models' => $this->discover_models_for_connector((string) $connector_id),
                );
            }

            if (!empty($catalog)) {
                set_transient(self::MODELS_CACHE_TRANSIENT, $catalog, 12 * HOUR_IN_SECONDS);
            } else {
                delete_transient(self::MODELS_CACHE_TRANSIENT);
            }
        }

        $allowed = $include_disallowed
            ? array_keys($catalog)
            : array_keys($this->apply_connector_selection($this->get_active_ai_connectors()));
        $capability = $this->model_capability_for_type($generation_type);
        $grouped = array();

        foreach ($catalog as $connector_id => $group) {
            if (!in_array($connector_id, $allowed, true)) {
                continue;
            }

            $models = array();
            foreach ((array) ($group['models'] ?? array()) as $model_id => $metadata) {
                $capabilities = isset($metadata['capabilities']) && is_array($metadata['capabilities'])
                    ? $metadata['capabilities']
                    : array();

                if ($capability !== '' && !in_array($capability, $capabilities, true)) {
                    continue;
                }

                $models[(string) $model_id] = isset($metadata['label']) ? (string) $metadata['label'] : (string) $model_id;
            }

            $grouped[$connector_id] = array(
                'label'  => isset($group['label']) ? (string) $group['label'] : ucfirst((string) $connector_id),
                'models' => $models,
            );
        }

        return $grouped;
    }

    /**
     * Discover model metadata for a single WP AI Client connector, with curated fallback.
     *
     * @param string $connector_id Connector identifier (e.g. 'openai', 'anthropic', 'google').
     * @return array<string,array{label:string,capabilities:array<int,string>}> Model metadata keyed by ID.
     */
    private function discover_models_for_connector(string $connector_id): array {
        $models = array();

        if (class_exists('WordPress\AiClient\AiClient') && method_exists('WordPress\AiClient\AiClient', 'defaultRegistry')) {
            try {
                $registry = \WordPress\AiClient\AiClient::defaultRegistry();
                if (is_object($registry) && method_exists($registry, 'findProviderModelsMetadataForSupport')) {
                    $requirements_class = 'WordPress\\AiClient\\Providers\\Models\\DTO\\ModelRequirements';
                    $capability_class   = 'WordPress\\AiClient\\Providers\\Models\\Enums\\CapabilityEnum';
                    $requirements_map   = array(
                        'text_generation'      => 'textGeneration',
                        'image_generation'     => 'imageGeneration',
                        'embedding_generation' => 'embeddingGeneration',
                    );

                    if (class_exists($requirements_class) && class_exists($capability_class)) {
                        foreach ($requirements_map as $capability => $method) {
                            if (!is_callable(array($capability_class, $method))) {
                                continue;
                            }

                            $requirements = new $requirements_class(
                                array(call_user_func(array($capability_class, $method))),
                                array()
                            );
                            $provider_models = $registry->findProviderModelsMetadataForSupport($connector_id, $requirements);

                            foreach ((array) $provider_models as $model_meta) {
                                if (!is_object($model_meta) || !method_exists($model_meta, 'getId')) {
                                    continue;
                                }
                                $id = (string) $model_meta->getId();
                                if ($id === '') {
                                    continue;
                                }
                                $name = method_exists($model_meta, 'getName') ? (string) $model_meta->getName() : $id;
                                $models[$id]['label'] = $name !== '' ? $name : $id;
                                $models[$id]['capabilities'] = array_values(array_unique(array_merge(
                                    $models[$id]['capabilities'] ?? array(),
                                    array($capability)
                                )));
                            }
                        }
                    }
                } elseif (is_object($registry) && method_exists($registry, 'getProviderModels')) {
                    $provider_models = $registry->getProviderModels($connector_id);
                    if (is_array($provider_models)) {
                        foreach ($provider_models as $model_id => $model_meta) {
                            $id = is_string($model_id) ? $model_id : '';
                            if ($id === '' && is_object($model_meta) && method_exists($model_meta, 'getId')) {
                                $id = (string) $model_meta->getId();
                            }
                            if ($id !== '') {
                                $models[$id] = array(
                                    'label' => is_object($model_meta) && method_exists($model_meta, 'getName')
                                        ? (string) $model_meta->getName()
                                        : (is_string($model_meta) && $model_meta !== '' ? $model_meta : $id),
                                    'capabilities' => array('text_generation'),
                                );
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Fall back to curated defaults if the registry lookup fails.
            }
        }

        if (empty($models)) {
            $models = $this->get_fallback_models_for_connector($connector_id);
        }

        return $models;
    }

    /**
     * Curated fallback models when a connector does not expose a live catalog.
     *
     * @param string $connector_id Connector identifier.
     * @return array<string,array{label:string,capabilities:array<int,string>}>
     */
    private function get_fallback_models_for_connector(string $connector_id): array {
        $catalog = array(
            'openai' => array(
                'gpt-4o'                 => array('GPT-4o', 'text_generation'),
                'gpt-4o-mini'            => array('GPT-4o mini', 'text_generation'),
                'gpt-4.1'                => array('GPT-4.1', 'text_generation'),
                'gpt-4.1-mini'           => array('GPT-4.1 mini', 'text_generation'),
                'o3-mini'                => array('o3-mini', 'text_generation'),
                'gpt-image-1'            => array('GPT Image 1', 'image_generation'),
                'dall-e-3'               => array('DALL-E 3', 'image_generation'),
                'text-embedding-3-small' => array('text-embedding-3-small', 'embedding_generation'),
                'text-embedding-3-large' => array('text-embedding-3-large', 'embedding_generation'),
            ),
            'anthropic' => array(
                'claude-sonnet-4-20250514'   => array('Claude Sonnet 4', 'text_generation'),
                'claude-3-7-sonnet-latest'   => array('Claude 3.7 Sonnet', 'text_generation'),
                'claude-3-5-sonnet-latest'   => array('Claude 3.5 Sonnet', 'text_generation'),
                'claude-3-5-haiku-latest'    => array('Claude 3.5 Haiku', 'text_generation'),
            ),
            'google' => array(
                'gemini-2.5-pro'          => array('Gemini 2.5 Pro', 'text_generation'),
                'gemini-2.5-flash'        => array('Gemini 2.5 Flash', 'text_generation'),
                'gemini-2.0-flash'        => array('Gemini 2.0 Flash', 'text_generation'),
                'imagen-3.0-generate-002' => array('Imagen 3', 'image_generation'),
                'text-embedding-004'      => array('text-embedding-004', 'embedding_generation'),
            ),
        );

        $models = array();
        foreach (($catalog[$connector_id] ?? array()) as $model_id => $metadata) {
            $models[$model_id] = array(
                'label'        => $metadata[0],
                'capabilities' => array($metadata[1]),
            );
        }

        return $models;
    }

    /**
     * Map a generation type to its WordPress AI Client model capability.
     *
     * @param string|null $generation_type Generation type.
     * @return string Capability value, or an empty string when unrestricted.
     */
    private function model_capability_for_type(?string $generation_type): string {
        $capabilities = array(
            'text'       => 'text_generation',
            'json'       => 'text_generation',
            'image'      => 'image_generation',
            'embeddings' => 'embedding_generation',
        );

        return isset($capabilities[$generation_type]) ? $capabilities[$generation_type] : '';
    }

    /**
     * Resolve the model for one connector attempt, falling back to legacy shared
     * overrides only for the first allowed, locally configured connector.
     *
     * @param string $connector_id Connector currently being attempted.
     * @param string $type         Request type.
     * @return string Model preference, or empty string for connector default.
     */
    private function get_model_for_connector(string $connector_id, string $type): string {
        $models       = AIPS_Config::get_instance()->get_option('aips_wp_ai_connector_models', array());
        $sanitized_id = sanitize_key((string) $connector_id);
        if (isset($models[$connector_id][$type]) && is_string($models[$connector_id][$type]) && $models[$connector_id][$type] !== '') {
            return $models[$connector_id][$type];
        }
        if ($sanitized_id !== $connector_id && isset($models[$sanitized_id][$type]) && is_string($models[$sanitized_id][$type]) && $models[$sanitized_id][$type] !== '') {
            return $models[$sanitized_id][$type];
        }

        if ($connector_id !== $this->get_primary_connector_id()) {
            return '';
        }

        $config = AIPS_Config::get_instance();
        $typed  = (string) $config->get_option('aips_ai_model_' . $type, '');
        if ($typed !== '') {
            return $typed;
        }

        if (in_array($type, array('text', 'json'), true)) {
            return (string) $config->get_option('aips_ai_model', '');
        }

        return '';
    }

    /**
     * Return the first allowed, locally configured connector before cooldown filtering.
     *
     * @return string|null Connector ID, or null when none is configured.
     */
    public function get_primary_connector_id(): ?string {
        $connectors = $this->apply_connector_selection($this->get_active_ai_connectors());
        foreach ($connectors as $connector_id => $connector) {
            if (is_array($connector) && $this->is_connector_configured($connector)) {
                return (string) $connector_id;
            }
        }

        return null;
    }

    /**
     * Get the model selected for the primary connector.
     *
     * @param string $type Generation type.
     * @return string Model preference, or empty for the connector default.
     */
    public function get_model_for_primary_connector(string $type): string {
        $connector_id = $this->get_primary_connector_id();

        return $connector_id !== null ? $this->get_model_for_connector($connector_id, $type) : '';
    }

    /**
     * Create a stable model-routing signature for cache identity.
     *
     * @param string $type Generation type.
     * @return string Routing signature across the allowed connector order.
     */
    public function get_model_selection_signature(string $type): string {
        $routes = $this->get_model_routing_data($type);

        return empty($routes) ? '' : hash('sha256', wp_json_encode($routes));
    }

    /**
     * Return a readable label for the configured connector model routes.
     *
     * @param string $type Generation type.
     * @return string Routing label.
     */
    public function get_model_routing_label(string $type): string {
        $routes = $this->get_model_routing_data($type);
        $labels = array();

        foreach ($routes as $connector_id => $model) {
            $labels[] = $connector_id . ':' . $model;
        }

        return implode(', ', $labels);
    }

    /**
     * Check whether any configured connector specifies an explicit model for a type.
     *
     * @param string $type Generation type.
     * @return bool
     */
    public function has_explicit_model_for_type(string $type): bool {
        foreach ($this->get_model_routing_data($type) as $model) {
            if ($model !== 'default' && $model !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Count allowed, locally configured connectors that may be tried.
     *
     * @return int Connector count.
     */
    public function get_routing_connector_count(): int {
        return count($this->get_model_routing_data('embeddings'));
    }

    /**
     * Get models for each configured connector in routing order.
     *
     * @param string $type Generation type.
     * @return array<string,string> Connector ID to model ID or "default".
     */
    private function get_model_routing_data(string $type): array {
        $connectors = $this->apply_connector_selection($this->get_active_ai_connectors());
        $routes     = array();

        foreach ($connectors as $connector_id => $connector) {
            if (!is_array($connector) || !$this->is_connector_configured($connector)) {
                continue;
            }
            $routes[(string) $connector_id] = $this->get_model_for_connector((string) $connector_id, $type) ?: 'default';
        }

        return $routes;
    }
}

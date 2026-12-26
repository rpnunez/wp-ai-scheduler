<?php
/**
 * Meow Apps AI Engine Provider
 *
 * Adapts the Meow Apps AI Engine plugin (the global $mwai / $mwai_core objects)
 * to AIPS_AI_Provider_Interface. This is the historical default backend; its
 * behavior preserves what AIPS_AI_Service did before the provider abstraction was
 * introduced.
 *
 * @package AI_Post_Scheduler
 * @since 3.1.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Meow_AI_Provider implements AIPS_AI_Provider_Interface {

    /**
     * @var mixed Cached AI Engine instance (the global $mwai).
     */
    private $ai_engine = null;

	/** @var array Safe diagnostics for the most recent text or JSON request. */
	private array $last_request_metadata = array();

	/**
	 * Get diagnostics from the most recent text or JSON request.
	 *
	 * @return array Request metadata without prompt or credential data.
	 */
	public function get_last_request_metadata(): array {
		return $this->last_request_metadata;
	}

    /**
     * {@inheritDoc}
     */
    public function get_id(): string {
        return 'meow';
    }

    /**
     * {@inheritDoc}
     */
    public function get_label(): string {
        return __('Meow Apps AI Engine', 'ai-post-scheduler');
    }

    /**
     * Lazy-load and cache the AI Engine instance from the global scope.
     *
     * @return mixed|null
     */
    private function get_ai_engine() {
        if ($this->ai_engine === null && isset($GLOBALS['mwai'])) {
            $this->ai_engine = $GLOBALS['mwai'];
        }

        return $this->ai_engine;
    }

    /**
     * {@inheritDoc}
     */
    public function is_available(): bool {
        return $this->get_ai_engine() !== null;
    }

    /**
     * {@inheritDoc}
     */
    public function get_unavailable_reason(): string {
        return __('Meow Apps AI Engine plugin is not installed or active.', 'ai-post-scheduler');
    }

    /**
     * Translate canonical parameters into Meow AI Engine's native param names.
     *
     * Meow expects camelCase keys (maxTokens, envId). The plugin's canonical
     * contract uses snake_case (max_tokens, env_id) plus a set of optional
     * pass-through keys that Meow's simpleTextQuery() understands.
     *
     * @param array $params Canonical parameters.
     * @return array Meow-native parameters.
     */
    private function map_params(array $params): array {
        $native = array();

        if (!empty($params['model'])) {
            $native['model'] = $params['model'];
        }

        // Translate canonical env_id to Meow's native envId parameter,
        // tolerating the legacy camelCase key for backward compatibility.
        if (!empty($params['env_id'])) {
            $native['envId'] = $params['env_id'];
        } elseif (!empty($params['envId'])) {
            $native['envId'] = $params['envId'];
        }

        if (isset($params['max_tokens'])) {
            $native['maxTokens'] = $params['max_tokens'];
        }

        if (isset($params['temperature'])) {
            $native['temperature'] = $params['temperature'];
        }

        // Optional advanced keys forwarded verbatim to simpleTextQuery().
        foreach (array('context', 'instructions', 'embeddings_env_id', 'max_results', 'api_key') as $key) {
            if (isset($params[$key])) {
                $native[$key] = $params[$key];
            }
        }

        // Conversation history uses the plugin's canonical role names; AI Engine
        // expects OpenAI-style 'assistant' for model turns and a 'content' key.
        if (!empty($params['messages']) && is_array($params['messages'])) {
            $messages = $this->map_messages($params['messages']);

            if (!empty($messages)) {
                $native['messages'] = $messages;
            }
        }

        return $native;
    }

    /**
     * Translate conversation turns into AI Engine's message format.
     *
     * Accepts the plugin's canonical shape (role user|model, 'text') and passes
     * through entries already in AI Engine's own shape ('content'). The
     * pass-through matters because 'messages' was a documented free-form option
     * forwarded verbatim before conversation support existed — dropping
     * unrecognised entries would silently discard a caller's history.
     *
     * @param array $turns Canonical turns from AIPS_AI_Conversation, or native messages.
     * @return array AI Engine messages.
     */
    private function map_messages(array $turns): array {
        $messages = array();

        foreach ($turns as $turn) {
            if (!is_array($turn) || !isset($turn['role'])) {
                continue;
            }

            if (isset($turn['text'])) {
                $messages[] = array(
                    'role'    => ($turn['role'] === AIPS_AI_Conversation::ROLE_MODEL) ? 'assistant' : 'user',
                    'content' => (string) $turn['text'],
                );

                continue;
            }

            if (isset($turn['content'])) {
                // Already native; forward unchanged.
                $messages[] = $turn;
            }
        }

        return $messages;
    }

	/**
	 * Resolve a candidate route using only Meow's local configuration.
	 *
	 * Meow can select an environment from a model name or from separate text
	 * and JSON defaults. Keep the submitted routing options unchanged.
	 *
	 * @param array $native Meow request options.
	 * @param bool  $json Whether the JSON helper will choose defaults.
	 * @return array Resolved route and locally available model metadata.
	 */
	private function describe_request(array $native, bool $json = false): array {
		$core = $GLOBALS['mwai_core'] ?? null;
		$env_id = $native['envId'] ?? '';
		$model = $native['model'] ?? '';
		$type = null;
		$route = 'meow';
		$model_info = array();

		if (!is_callable(array($core, 'get_option')) || !is_callable(array($core, 'get_ai_env'))) {
			return array($route, $model ?: null, $type, $model_info);
		}

		if ($env_id === '' && $model === '' && $json) {
			$env_id = (string) $core->get_option('ai_json_default_env');
			$model = (string) $core->get_option('ai_json_default_model');

			if ($env_id === '' && defined('MWAI_VERSION') && version_compare(MWAI_VERSION, '3.9.9', '>=')) {
				$env_id = (string) $core->get_option('ai_default_env');
				$default_env = $core->get_ai_env($env_id);
				if (($default_env['type'] ?? '') !== 'openai') {
					$model = '';
				}
			}

			if ($env_id === '' && $model === '') {
				$model = defined('MWAI_FALLBACK_MODEL_JSON') ? MWAI_FALLBACK_MODEL_JSON : '';
				if ($model === '') {
					return array($route, null, $type, $model_info);
				}
			}
		}

		if ($env_id === '' && $model === '' && !$json) {
			$env_id = (string) $core->get_option('ai_default_env');
			$model = (string) $core->get_option('ai_default_model');
		}

		if (($env_id === '' || $model === '') && is_callable(array($core, 'validate_env_model'))) {
			try {
				// Meow accepts this lightweight text-query shape for its local
				// routing validation. A real query constructor creates a session.
				$probe = (object) array('envId' => $env_id, 'model' => $model);
				$core->validate_env_model($probe);
				$env_id = $probe->envId ?? $env_id;
				$model = $probe->model ?? $model;
			} catch (Throwable $e) {
				// Resolve authoritative configuration errors on the real request.
				return array($route, $model ?: null, $type, $model_info);
			}
		}

		$env = $env_id === '' ? null : $core->get_ai_env($env_id);
		$type = $env['type'] ?? null;
		$models = (array) ($env['models'] ?? array());
		if (in_array($type, array('openai', 'azure'), true) && defined('MWAI_OPENAI_MODELS')) {
			$models = array_merge(MWAI_OPENAI_MODELS, $models);
		}

		foreach ($models as $entry) {
			if (is_array($entry) && ($entry['model'] ?? '') === $model) {
				$model_info = $entry;
				// Meow can replace a retired model after routing. A replacement's
				// sampling compatibility must not be inferred from the old model.
				if ($type === 'openai' && !empty($entry['shutdown']) && !empty($entry['replacement'])
					&& time() >= strtotime($entry['shutdown'] . ' 00:00:00 UTC')) {
					$model_info = array();
				}
				break;
			}
		}

		if ($type === 'openai' || $type === 'azure') {
			$route = 'meow_' . $type;
			if (isset($model_info['tags'])) {
				$route .= in_array('responses', (array) $model_info['tags'], true) ? '_responses' : '_chat_completions';
			}
		} elseif ($type === 'google') {
			$route = class_exists('Meow_MWAI_Engines_GoogleInteractions') && !$core->get_option('google_use_standard_api')
				? 'meow_gemini_interactions'
				: 'meow_gemini_generate_content';
		}

		return array($route, $model ?: null, $type, $model_info);
	}

	/**
	 * Identify explicitly supported first-party sampling routes.
	 *
	 * Gemini aliases and retired model IDs can resolve to a model that ignores
	 * sampling, even when the original ID used to accept it.
	 *
	 * @param string|null $type Meow environment type.
	 * @param string|null $model Resolved model ID.
	 * @param array       $model_info Local model metadata.
	 * @return bool
	 */
	private function supports_temperature(?string $type, ?string $model, array $model_info): bool {
		if (($type === 'openai' || $type === 'azure') && !empty($model_info['tags'])) {
			$tags = (array) $model_info['tags'];
			return preg_match('/^gpt-(?:3\.5-turbo|4(?:o|\.1)?)(?:-|$)/', (string) $model) === 1
				&& !array_intersect($tags, array('no-temperature', 'reasoning', 'o1-model'));
		}

		// Restrict Gemini requests to known text models predating sampling
		// deprecation that are not listed as automatically rerouted.
		return $type === 'google' && in_array($model, array(
			'gemini-2.5-flash-lite',
			'gemini-3-flash-preview',
			'gemini-3.1-pro-preview',
			'gemini-3.1-flash-lite',
		), true);
	}

	/**
	 * Apply post-generation option rules and initialize request diagnostics.
	 *
	 * @param array $params Canonical parameters.
	 * @param bool  $json Whether the request uses the native JSON helper.
	 * @return array Meow request options.
	 */
	private function prepare_request(array $params, bool $json = false): array {
		$native = $this->map_params($params);
		list($route, $model, $type, $model_info) = $this->describe_request($native, $json);
		$omitted = array();

		if (!empty($params['post_generation'])) {
			if (isset($native['temperature'])) {
				if ($this->supports_temperature($type, $model, $model_info)) {
					$native['temperature'] = round(max(0.0, min(1.0, (float) $native['temperature'])), 2);
				} else {
					unset($native['temperature']);
					$omitted['temperature'] = 'unsupported_or_unverified';
				}
			}

			$model_limit = (int) ($model_info['maxCompletionTokens'] ?? 0);
			if (isset($native['maxTokens']) && $model_limit > 0) {
				$native['maxTokens'] = min((int) $native['maxTokens'], $model_limit);
			}
		}

		$this->last_request_metadata = array(
			'route'           => $route,
			'model'           => $model,
			'max_tokens'      => $native['maxTokens'] ?? null,
			'temperature'     => $native['temperature'] ?? null,
			'omitted_options' => $omitted,
			'usage'           => null,
			'finish_reason'   => null,
			'submitted'       => false,
		);

		if (!empty($params['post_generation']) && $route === 'meow_openai_responses'
			&& isset($native['maxTokens']) && $native['maxTokens'] < 16) {
			throw new Exception('ai_output_budget_invalid: ' . __('OpenAI Responses requires an output ceiling of at least 16 tokens.', 'ai-post-scheduler'));
		}

		return $native;
	}

	/**
	 * Preserve formatting context on helper paths that ignore the context key.
	 *
	 * @param array $native Meow request options.
	 * @return array
	 */
	private function merge_context_into_instructions(array $native): array {
		if (isset($native['context']) && trim((string) $native['context']) !== '') {
			$native['instructions'] = trim($native['context'] . "\n\n" . ($native['instructions'] ?? ''));
		}
		unset($native['context']);

		return $native;
	}

	/**
	 * Capture observable engine results and return whether the token cap was hit.
	 *
	 * Gemini Interactions sets the same flag for every incomplete status.
	 *
	 * @param mixed $reply Meow reply.
	 * @param mixed $query Submitted Meow query.
	 * @param bool  $json  Whether the reply came from a JSON query.
	 * @return bool True for confirmed token exhaustion.
	 */
	private function capture_reply($reply, $query, bool $json = false): bool {
		$query = $reply->query ?? $query;
		if (is_object($query) && isset($query->envId, $query->model)) {
			list($route, $model) = $this->describe_request(array(
				'envId' => $query->envId,
				'model' => $query->model,
			), $json);
			$this->last_request_metadata['route'] = $route;
			$this->last_request_metadata['model'] = $model;
			$this->last_request_metadata['max_tokens'] = $query->maxTokens ?? null;
			$this->last_request_metadata['temperature'] = $query->temperature ?? null;
		}

		// Meow can leave the reply's model empty when the query used its JSON
		// defaults; keep the model resolved from those defaults in that case.
		if (!empty($reply->model)) {
			$this->last_request_metadata['model'] = $reply->model;
		}
		$usage = $reply->usage ?? array();
		if (is_array($usage) && ($usage['accuracy'] ?? null) !== 'none') {
			foreach (array(
				'prompt_tokens'     => 'input_tokens',
				'completion_tokens' => 'output_tokens',
				'reasoning_tokens'  => 'reasoning_tokens',
				'total_tokens'      => 'total_tokens',
			) as $source => $target) {
				if (isset($usage[$source]) && is_numeric($usage[$source])) {
					$this->last_request_metadata['usage'][$target] = (int) $usage[$source];
				}
			}
			$this->last_request_metadata['usage_accuracy'] = $usage['accuracy'] ?? null;
		}

		if (empty($reply->truncated)) {
			return false;
		}

		$route = $this->last_request_metadata['route'];
		$token_limit = str_starts_with($route, 'meow_openai') || str_starts_with($route, 'meow_azure') || $route === 'meow_gemini_generate_content';
		$this->last_request_metadata['finish_reason'] = $token_limit ? 'length' : 'incomplete';

		return $token_limit;
	}

	/**
	 * {@inheritDoc}
	 */
	public function generate_text(string $prompt, array $params): string {
		$this->last_request_metadata = array('submitted' => false);
		$ai = $this->get_ai_engine();

		if (!$ai) {
			throw new Exception(__('AI Engine plugin is not available.', 'ai-post-scheduler'));
		}

		$native = $this->prepare_request($params);
		$core = $GLOBALS['mwai_core'] ?? null;

		if (!is_callable(array($core, 'run_query')) || !class_exists('Meow_MWAI_Query_Text')
			|| !method_exists('Meow_MWAI_Query_Text', 'inject_params') || !method_exists('Meow_MWAI_Query_Text', 'set_context')) {
			$this->last_request_metadata['submitted'] = true;
			return (string) $ai->simpleTextQuery($prompt, $this->merge_context_into_instructions($native));
		}

		$query = new Meow_MWAI_Query_Text($prompt);
		$query->inject_params($native);
		if (isset($native['context']) && trim((string) $native['context']) !== '') {
			$query->set_context((string) $native['context']);
		}

		$this->last_request_metadata['submitted'] = true;
		$reply = $core->run_query($query);
		if ($this->capture_reply($reply, $query) && !empty($params['post_generation'])) {
			throw new Exception('output_token_limit_reached: ' . __('The AI response reached its output-token ceiling.', 'ai-post-scheduler'));
		}

		return (string) ($reply->result ?? '');
	}

	/**
	 * {@inheritDoc}
	 */
	public function generate_json(?string $prompt, array $params): ?array {
		$this->last_request_metadata = array('submitted' => false);
		$ai = $this->get_ai_engine();

		if (!$ai) {
			throw new Exception(__('AI Engine plugin is not available.', 'ai-post-scheduler'));
		}

		if (!$this->supports_native_json() || (!empty($params['post_generation']) && !empty($params['json_schema']))) {
			return null;
		}

		$helper = new ReflectionMethod($ai, 'simpleJsonQuery');
		$legacy_helper = $helper->getNumberOfParameters() === 2 && !$helper->isVariadic();

		// Meow injects current history through its typed query. Older helper
		// substitutes may not support it.
		if (!empty($params['messages']) && (empty($params['post_generation']) || $legacy_helper
			|| !method_exists('Meow_MWAI_Query_Text', 'set_messages'))) {
			return null;
		}

		// Older Meow releases overwrote explicit routing with the JSON defaults.
		// Their text helper can preserve AIPS's caller-specified route.
		if (defined('MWAI_VERSION') && version_compare(MWAI_VERSION, '3.7.0', '<')
			&& (!empty($params['env_id']) || !empty($params['envId']) || !empty($params['model']))) {
			return null;
		}

		$native = $this->merge_context_into_instructions($this->prepare_request($params, true));

		// Tagged Meow releases use four arguments. Retain compatibility with
		// existing integrations that supply a two-argument substitute instead.
		$this->last_request_metadata['submitted'] = true;
		if ($legacy_helper) {
			$result = $ai->simpleJsonQuery($prompt, $native);
			return is_array($result) ? $result : null;
		}

		// The helper owns JSON defaults and parsing. Capture its reply through a
		// request-scoped hook so truncated JSON never succeeds as a complete result.
		$tracked_query = null;
		$token_limit = false;
		$expected_prompt = $prompt . "\nYour reply must be a formatted JSON.";
		$track_query = static function ($query) use (&$tracked_query, $expected_prompt) {
			if ($tracked_query === null && $query instanceof Meow_MWAI_Query_Text && ($query->message ?? '') === $expected_prompt) {
				$tracked_query = $query;
			}
			return $query;
		};
		$track_reply = function ($reply, $query) use (&$tracked_query, &$token_limit) {
			if ($tracked_query !== null && $query === $tracked_query) {
				$token_limit = $this->capture_reply($reply, $query, true);
			}
			return $reply;
		};
		add_filter('mwai_ai_query', $track_query, PHP_INT_MIN);
		add_filter('mwai_ai_reply', $track_reply, PHP_INT_MAX, 2);

		try {
			$result = $ai->simpleJsonQuery($prompt, null, null, $native);
		} catch (Exception $e) {
			if (!$token_limit || empty($params['post_generation'])) {
				throw $e;
			}
			// A cut-off response can fail the helper's JSON parser first.
			$result = null;
		} finally {
			remove_filter('mwai_ai_query', $track_query, PHP_INT_MIN);
			remove_filter('mwai_ai_reply', $track_reply, PHP_INT_MAX);
		}

		if ($token_limit && !empty($params['post_generation'])) {
			throw new Exception('output_token_limit_reached: ' . __('The AI response reached its output-token ceiling.', 'ai-post-scheduler'), 0, $e ?? null);
		}

		return is_array($result) ? $result : null;
	}

    /**
     * {@inheritDoc}
     */
    public function generate_image(string $prompt, array $params): string {
        $ai = $this->get_ai_engine();

        if (!$ai) {
            throw new Exception(__('AI Engine plugin is not available.', 'ai-post-scheduler'));
        }

        // Historically the image path passed the caller options straight through.
        $image = $ai->simpleImageQuery($prompt, $params);

        // Some engines return an array of URLs; unwrap the first.
        if (is_array($image)) {
            if (empty($image[0])) {
                throw new Exception(__('AI Engine returned an empty image response.', 'ai-post-scheduler'));
            }
            $image = $image[0];
        }

        return is_string($image) ? $image : (string) $image;
    }

    /**
     * {@inheritDoc}
     */
    public function generate_embedding(string $text, array $params): array {
        if (!$this->supports_embeddings()) {
            throw new Exception(__('Embeddings are not supported by the current AI Engine configuration.', 'ai-post-scheduler'));
        }

        $core = isset($GLOBALS['mwai_core']) ? $GLOBALS['mwai_core'] : null;

        if (!$core) {
            throw new Exception(__('AI Engine plugin is not available.', 'ai-post-scheduler'));
        }

        $query = new Meow_MWAI_Query_Embed($text);

        if (!empty($params['embeddings_env_id'])) {
            if (method_exists($query, 'set_embeddings_env_id')) {
                $query->set_embeddings_env_id($params['embeddings_env_id']);
            } elseif (method_exists($query, 'set_env_id')) {
                $query->set_env_id($params['embeddings_env_id']);
            } elseif (property_exists($query, 'envId')) {
                $query->envId = $params['embeddings_env_id'];
            }
        }

        if (!empty($params['model'])) {
            if (method_exists($query, 'set_model')) {
                $query->set_model($params['model']);
            } elseif (property_exists($query, 'model')) {
                $query->model = $params['model'];
            }
        }

        $response = $core->run_query($query);

        if (!$response || empty($response->result)) {
            throw new Exception(__('AI Engine returned an empty embedding response.', 'ai-post-scheduler'));
        }

        return $response->result;
    }

    /**
     * Fetch configured embedding environments / connections from Meow Apps AI Engine.
     *
     * Queries AI Engine configuration for custom vector environments (e.g. Percona,
     * OpenAI, Pinecone, Qdrant, Ollama) and returns normalized metadata.
     *
     * @return array<int, array{id: string, name: string, model: string, dimensions: int, serverType: string}>
     */
    public function get_embeddings_environments(): array {
        $environments = array();

        if (function_exists('mwai_get_embeddings_environments')) {
            $raw = mwai_get_embeddings_environments();
            if (is_array($raw)) {
                $environments = $raw;
            }
        }

        if (empty($environments) && isset($GLOBALS['mwai_core']) && is_object($GLOBALS['mwai_core']) && method_exists($GLOBALS['mwai_core'], 'get_embeddings_environments')) {
            $raw = $GLOBALS['mwai_core']->get_embeddings_environments();
            if (is_array($raw)) {
                $environments = $raw;
            }
        }

        if (empty($environments)) {
            $opt = get_option('mwai_embeddings', array());
            if (is_array($opt) && !empty($opt['environments']) && is_array($opt['environments'])) {
                $environments = $opt['environments'];
            } elseif (is_array($opt) && !empty($opt)) {
                $environments = $opt;
            } else {
                $mwai_opt = get_option('mwai_options', array());
                if (is_array($mwai_opt) && !empty($mwai_opt['embeddings_environments']) && is_array($mwai_opt['embeddings_environments'])) {
                    $environments = $mwai_opt['embeddings_environments'];
                }
            }
        }

        $normalized = array();
        foreach ($environments as $key => $env) {
            if (!is_array($env)) {
                continue;
            }
            $id         = !empty($env['id']) ? (string) $env['id'] : (string) $key;
            $name       = !empty($env['name']) ? (string) $env['name'] : (!empty($env['label']) ? (string) $env['label'] : $id);
            $model      = !empty($env['model']) ? (string) $env['model'] : (!empty($env['embeddingsModel']) ? (string) $env['embeddingsModel'] : 'text-embedding-3-small');
            $dimensions = !empty($env['dimensions']) ? absint($env['dimensions']) : (!empty($env['dims']) ? absint($env['dims']) : 1536);
            $serverType = !empty($env['serverType']) ? (string) $env['serverType'] : (!empty($env['type']) ? (string) $env['type'] : 'default');

            $normalized[] = array(
                'id'         => $id,
                'name'       => $name,
                'model'      => $model,
                'dimensions' => $dimensions,
                'serverType' => $serverType,
            );
        }

        return $normalized;
    }

    /**
     * {@inheritDoc}
     */
    public function supports_native_json(): bool {
        $ai = $this->get_ai_engine();

        return $ai !== null && method_exists($ai, 'simpleJsonQuery');
    }

    /**
     * {@inheritDoc}
     */
    public function supports_embeddings(): bool {
        return class_exists('Meow_MWAI_Query_Embed') && isset($GLOBALS['mwai_core']) && $GLOBALS['mwai_core'] !== null;
    }

    /**
     * {@inheritDoc}
     *
     * AI Engine's simpleTextQuery() accepts a 'messages' parameter carrying prior
     * turns. map_messages() converts the plugin's canonical roles to the
     * user/assistant pair it expects.
     */
    public function supports_conversation(): bool {
        return $this->is_available();
    }

    /**
     * {@inheritDoc}
     */
    public function extract_error_code(string $message): string {
        // Meow forwards the raw provider (OpenAI, etc.) error as the exception
        // message; the resilience service already knows how to classify those.
		foreach (array('output_token_limit_reached', 'ai_output_budget_invalid') as $code) {
			if (str_starts_with($message, $code . ':')) {
				return $code;
			}
		}

        return AIPS_Resilience_Service::extract_error_code_from_message($message);
    }
}

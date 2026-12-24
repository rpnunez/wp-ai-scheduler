<?php
/**
 * Tests AIPS_AI_Service orchestration against an injected stub provider.
 *
 * This exercises the provider-agnostic behavior (canonical params, native-JSON
 * vs text fallback, embeddings, error classification) without depending on any
 * real AI backend.
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

/**
 * Configurable stub implementing the low-level provider contract.
 */
class AIPS_Stub_AI_Provider implements AIPS_AI_Provider_Interface {

    public $available = true;
    public $native_json = true;
    public $embeddings = true;
    public $conversation = true;

    /** @var array Captured params from the last call. */
    public $last_params = array();
    public $last_prompt = null;

    /** @var mixed Value returned by generate_text. */
    public $text_return = 'stub text';
    /** @var mixed Value returned by generate_json (null triggers fallback). */
    public $json_return = array('ok' => true);
    public $image_return = 'https://example.com/image.png';
    public $embedding_return = array(0.1, 0.2, 0.3);

    /** @var string|null When set, generate_text throws with this message. */
    public $text_throw = null;

    public function get_id(): string { return 'stub'; }
    public function get_label(): string { return 'Stub'; }
    public function is_available(): bool { return $this->available; }

    public function get_unavailable_reason(): string { return $this->available ? '' : 'Stub provider disabled.'; }

    public function generate_text(string $prompt, array $params): string {
        $this->last_prompt = $prompt;
        $this->last_params = $params;
        if ($this->text_throw !== null) {
            throw new Exception($this->text_throw);
        }
        return $this->text_return;
    }

    public function generate_json(?string $prompt, array $params): ?array {
        $this->last_prompt = $prompt;
        $this->last_params = $params;
        return $this->json_return;
    }

    public function generate_image(string $prompt, array $params): string {
        $this->last_prompt = $prompt;
        $this->last_params = $params;
        return $this->image_return;
    }

    public function generate_embedding(string $text, array $params): array {
        $this->last_prompt = $text;
        $this->last_params = $params;
        return $this->embedding_return;
    }

    public function supports_native_json(): bool { return $this->native_json; }
    public function supports_embeddings(): bool { return $this->embeddings; }
    public function supports_conversation(): bool { return $this->conversation; }

    public function extract_error_code(string $message): string {
        return strpos($message, 'invalid_api_key') !== false ? 'invalid_api_key' : '';
    }
}

class Test_AIPS_AI_Service_With_Provider extends WP_UnitTestCase {

	public function test_submission_callback_is_not_called_for_unavailable_provider() {
		$provider = new AIPS_Stub_AI_Provider();
		$provider->available = false;
		$calls = 0;
		$service = $this->make_service($provider);
		$this->assertWPError($service->generate_text('References', array('_aips_on_submission' => function () use (&$calls) { $calls++; })));
		$this->assertSame(0, $calls);
		$this->assertArrayNotHasKey('_aips_on_submission', $service->get_call_log()[0]['request']['options']);
	}

	public function test_submission_callback_is_not_called_when_resilience_rejects_request() {
		foreach (array('circuit_breaker_open', 'rate_limit_exceeded') as $code) {
			$provider = new AIPS_Stub_AI_Provider();
			$calls = 0;
			$config = new class($code) extends AIPS_Config {
				private $code;
				public function __construct($code) { $this->code = $code; }
				public function get_circuit_breaker_config() { return array('enabled' => $this->code === 'circuit_breaker_open', 'failure_threshold' => 1, 'timeout' => 3600); }
				public function get_rate_limit_config() { return array('enabled' => $this->code === 'rate_limit_exceeded', 'requests' => 1, 'period' => 3600); }
			};
			set_transient('aips_circuit_breaker_state', array('state' => 'open', 'failures' => 1, 'last_failure_time' => time()), HOUR_IN_SECONDS);
			set_transient('aips_rate_limiter_requests', array(time()), HOUR_IN_SECONDS);
			$resilience = new AIPS_Resilience_Service(null, $config);
			$service = new AIPS_AI_Service(null, null, $resilience, $provider);
			try {
				$result = $service->generate_json('References', array('_aips_on_submission' => function () use (&$calls) { $calls++; }));
				$this->assertSame($code, $result->get_error_code());
				$this->assertSame(0, $calls);
				$this->assertNull($provider->last_prompt);
			} finally {
				delete_transient('aips_circuit_breaker_state');
				delete_transient('aips_rate_limiter_requests');
			}
		}
	}

	public function test_failed_transport_commits_once_and_does_not_expose_callback() {
		$provider = new AIPS_Stub_AI_Provider();
		$provider->text_throw = 'invalid_api_key';
		$calls = 0;
		$service = $this->make_service($provider);
		$this->assertWPError($service->generate_text('References', array('_aips_on_submission' => function () use (&$calls) { $calls++; })));
		$this->assertSame(1, $calls);
		$this->assertArrayNotHasKey('_aips_on_submission', $provider->last_params);
		$this->assertArrayNotHasKey('_aips_on_submission', $service->get_call_log()[0]['request']['options']);
	}

	public function test_retried_transport_commits_only_once() {
		$provider = new class extends AIPS_Stub_AI_Provider {
			public $attempts = 0;
			public function generate_text(string $prompt, array $params): string {
				$this->attempts++;
				if ($this->attempts === 1) { throw new Exception('Temporary provider failure'); }
				return parent::generate_text($prompt, $params);
			}
		};
		$config = new class extends AIPS_Config {
			public function __construct() {}
			public function get_retry_config() { return array('enabled' => true, 'max_attempts' => 2, 'initial_delay' => 0, 'jitter' => false); }
			public function get_circuit_breaker_config() { return array('enabled' => false); }
			public function get_rate_limit_config() { return array('enabled' => false); }
		};
		$resilience = new AIPS_Resilience_Service(null, $config);
		$service = new AIPS_AI_Service(null, null, $resilience, $provider);
		$calls = 0;
		$this->assertSame('stub text', $service->generate_text('References', array('_aips_on_submission' => function () use (&$calls) { $calls++; })));
		$this->assertSame(2, $provider->attempts);
		$this->assertSame(1, $calls);
	}

	public function test_native_json_fallback_commits_only_once() {
		$provider = new AIPS_Stub_AI_Provider();
		$provider->json_return = null;
		$provider->text_return = '{"ok":true}';
		$calls = 0;
		$service = $this->make_service($provider);
		$this->assertSame(array('ok' => true), $service->generate_json('References', array('_aips_on_submission' => function () use (&$calls) { $calls++; })));
		$this->assertSame(1, $calls);
		$this->assertArrayNotHasKey('_aips_on_submission', $provider->last_params);
		foreach ($service->get_call_log() as $entry) {
			$this->assertArrayNotHasKey('_aips_on_submission', $entry['request']['options']);
		}
	}

	public function test_reached_output_cap_is_logged_without_retry_or_circuit_failure() {
		$provider = new class extends AIPS_Stub_AI_Provider {
			public $attempts = 0;

			public function generate_text(string $prompt, array $params): string {
				$this->attempts++;
				throw new Exception('output_token_limit_reached: reached cap with test-supplied-credential');
			}

			public function extract_error_code(string $message): string {
				return 'output_token_limit_reached';
			}

			public function get_last_request_metadata(): array {
				return array(
					'route' => 'openai',
					'model' => 'test-model',
					'max_tokens' => 200,
					'temperature' => 0.0,
					'usage' => array('output_tokens' => 200),
					'finish_reason' => 'length',
					'submitted' => true,
				);
			}
		};
		$config = new class extends AIPS_Config {
			public function __construct() {}
			public function get_retry_config() { return array('enabled' => true, 'max_attempts' => 3, 'initial_delay' => 0, 'jitter' => false); }
			public function get_circuit_breaker_config() { return array('enabled' => true, 'failure_threshold' => 1, 'timeout' => 3600); }
			public function get_rate_limit_config() { return array('enabled' => false); }
		};
		$resilience = new AIPS_Resilience_Service(null, $config);
		$resilience->reset_circuit_breaker();
		$service = new AIPS_AI_Service(null, null, $resilience, $provider);

		try {
			$result = $service->generate_text('Title prompt', array(
				'request_type' => 'title',
				'api_key' => 'test-supplied-credential',
			));

			$this->assertWPError($result);
			$this->assertSame('output_token_limit_reached', $result->get_error_code());
			$this->assertStringNotContainsString('test-supplied-credential', $result->get_error_message());
			$this->assertSame(1, $provider->attempts);
			$this->assertTrue($resilience->check_circuit_breaker());
			$entry = $service->get_call_log()[0];
			$this->assertArrayNotHasKey('api_key', $entry['request']['options']);
			$this->assertSame('test-model', $entry['provider_outcome']['model']);
			$this->assertSame(0.0, $entry['provider_outcome']['temperature']);
			$this->assertSame('length', $entry['provider_outcome']['finish_reason']);
			$this->assertSame(array('output_tokens' => 200), $entry['provider_outcome']['usage']);
			$this->assertIsInt($entry['provider_outcome']['duration_ms']);
		} finally {
			$resilience->reset_circuit_breaker();
		}
	}

	public function test_post_metadata_fallback_validates_core_fields_and_allows_missing_image_prompts() {
		$provider = new AIPS_Stub_AI_Provider();
		$provider->native_json = false;
		$service = $this->make_service($provider);
		$schema = array(
			'type' => 'object',
			'properties' => array(
				'title' => array('type' => 'string'),
				'excerpt' => array('type' => 'string'),
				'content_image_prompts' => array(
					'type' => 'object',
					'properties' => array(1 => array('type' => 'string'), 2 => array('type' => 'string')),
					'required' => array('1', '2'),
				),
			),
			'required' => array('title', 'excerpt', 'content_image_prompts'),
		);
		$options = array('request_type' => 'post_metadata', 'json_schema' => $schema);

		$provider->text_return = '{"title":"A title","excerpt":[]}';
		$result = $service->generate_json('Post metadata', $options);
		$this->assertWPError($result);
		$this->assertSame('invalid_post_json_shape', $result->get_error_code());

		$provider->text_return = '{"title":"A title","content_image_prompts":{"1":"First image"}}';
		$result = $service->generate_json('Post metadata', $options);
		$this->assertSame(array(1 => 'First image'), $result['content_image_prompts']);
	}

	public function test_post_image_recovery_accepts_partial_wrapped_response() {
		$provider = new AIPS_Stub_AI_Provider();
		$provider->native_json = false;
		$provider->text_return = '{"content_image_prompts":{"2":"Recovered prompt"}}';
		$service = $this->make_service($provider);
		$schema = array(
			'type' => 'object',
			'properties' => array(1 => array('type' => 'string'), 2 => array('type' => 'string')),
			'required' => array('1', '2'),
			'additionalProperties' => false,
		);

		$this->assertSame(array('content_image_prompts' => array(2 => 'Recovered prompt')), $service->generate_json('Recover image prompts', array(
			'request_type' => 'post_image_prompt_recovery',
			'json_schema' => $schema,
		)));
	}

	public function test_locally_rejected_post_budget_does_not_consume_source_selection() {
		$provider = new class extends AIPS_Stub_AI_Provider {
			public function generate_text(string $prompt, array $params): string {
				throw new Exception('ai_output_budget_invalid: cap below endpoint minimum');
			}

			public function extract_error_code(string $message): string {
				return 'ai_output_budget_invalid';
			}

			public function get_last_request_metadata(): array {
				return array('submitted' => false);
			}
		};
		$service = $this->make_service($provider);
		$submissions = 0;
		$result = $service->generate_text('Post with a local cap error', array(
			'request_type' => 'content',
			'_aips_on_submission' => function () use (&$submissions) {
				$submissions++;
			},
		));

		$this->assertWPError($result);
		$this->assertSame('ai_output_budget_invalid', $result->get_error_code());
		$this->assertSame(0, $submissions);
	}

    private function make_service(AIPS_Stub_AI_Provider $provider) {
        return new AIPS_AI_Service(null, null, null, $provider);
    }

    public function test_generate_text_delegates_to_provider() {
        $stub = new AIPS_Stub_AI_Provider();
        $stub->text_return = 'hello world';
        $service = $this->make_service($stub);

        $result = $service->generate_text('Prompt');

        $this->assertSame('hello world', $result);
        // Canonical params are passed through to the provider.
        $this->assertArrayHasKey('max_tokens', $stub->last_params);
        $this->assertIsInt($stub->last_params['max_tokens']);
    }

    public function test_generate_text_classifies_provider_error_code() {
        $stub = new AIPS_Stub_AI_Provider();
        $stub->text_throw = 'invalid_api_key: bad key';
        $service = $this->make_service($stub);

        $result = $service->generate_text('Prompt');

        $this->assertInstanceOf('WP_Error', $result);
        $this->assertSame('invalid_api_key', $result->get_error_code());
    }

    public function test_generate_text_unavailable_provider_returns_error() {
        $stub = new AIPS_Stub_AI_Provider();
        $stub->available = false;
        $service = $this->make_service($stub);

        $result = $service->generate_text('Prompt');

        $this->assertInstanceOf('WP_Error', $result);
        $this->assertSame('ai_unavailable', $result->get_error_code());
    }

    public function test_generate_json_native_path() {
        $stub = new AIPS_Stub_AI_Provider();
        $stub->json_return = array('items' => array(1, 2, 3));
        $service = $this->make_service($stub);

        $result = $service->generate_json('Prompt');

        $this->assertIsArray($result);
        $this->assertSame(array(1, 2, 3), $result['items']);
    }

    public function test_generate_json_falls_back_to_text_when_native_unsupported() {
        $stub = new AIPS_Stub_AI_Provider();
        $stub->native_json = false;
        // The text fallback parses JSON out of the text response.
        $stub->text_return = 'Here is your data: {"a": 1, "b": 2} thanks';
        $service = $this->make_service($stub);

        $result = $service->generate_json('Prompt');

        $this->assertIsArray($result);
        $this->assertSame(1, $result['a']);
        $this->assertSame(2, $result['b']);
    }

    public function test_generate_json_falls_back_when_provider_returns_null() {
        $stub = new AIPS_Stub_AI_Provider();
        $stub->native_json = true;
        $stub->json_return = null; // provider requests fallback at call time
        $stub->text_return = '{"x": 42}';
        $service = $this->make_service($stub);

        $result = $service->generate_json('Prompt');

        $this->assertIsArray($result);
        $this->assertSame(42, $result['x']);
    }

    public function test_generate_image_delegates_to_provider() {
        $stub = new AIPS_Stub_AI_Provider();
        $stub->image_return = 'https://cdn.example/x.png';
        $service = $this->make_service($stub);

        $result = $service->generate_image('A cat');

        $this->assertSame('https://cdn.example/x.png', $result);
    }

    public function test_generate_embedding_delegates_to_provider() {
        $stub = new AIPS_Stub_AI_Provider();
        $stub->embedding_return = array(0.5, 0.6);
        $service = $this->make_service($stub);

        $result = $service->generate_embedding('text');

        $this->assertSame(array(0.5, 0.6), $result);
    }

    public function test_generate_embedding_unsupported_returns_error() {
        $stub = new AIPS_Stub_AI_Provider();
        $stub->embeddings = false;
        $service = $this->make_service($stub);

        $result = $service->generate_embedding('text');

        $this->assertInstanceOf('WP_Error', $result);
        $this->assertSame('embeddings_not_supported', $result->get_error_code());
    }

    public function test_supports_embeddings_reflects_provider() {
        $stub = new AIPS_Stub_AI_Provider();
        $stub->embeddings = true;
        $this->assertTrue($this->make_service($stub)->supports_embeddings());

        $stub2 = new AIPS_Stub_AI_Provider();
        $stub2->embeddings = false;
        $this->assertFalse($this->make_service($stub2)->supports_embeddings());
    }

    public function test_env_id_setting_propagates_to_provider_params() {
        update_option('aips_ai_env_id', 'env-123');

        try {
            $stub = new AIPS_Stub_AI_Provider();
            $service = $this->make_service($stub);

            $service->generate_text('Prompt');

            $this->assertArrayHasKey('env_id', $stub->last_params);
            $this->assertSame('env-123', $stub->last_params['env_id']);
        } finally {
            delete_option('aips_ai_env_id');
        }
    }

    public function test_json_schema_option_propagates_to_provider_params() {
        $stub = new AIPS_Stub_AI_Provider();
        $service = $this->make_service($stub);
        $schema = array('type' => 'object');

        $service->generate_json('Prompt', array('json_schema' => $schema));

        $this->assertArrayHasKey('json_schema', $stub->last_params);
        $this->assertSame($schema, $stub->last_params['json_schema']);
    }

    public function test_successful_call_increments_provider_counter() {
        delete_option(AIPS_AI_Call_Counter::OPTION); AIPS_AI_Call_Counter::reset_pending();
        $service = $this->make_service(new AIPS_Stub_AI_Provider());

        $service->generate_text('Prompt');
        $service->generate_text('Prompt');
        $service->generate_image('Prompt');

        $counts = AIPS_AI_Call_Counter::get_counts();
        $this->assertGreaterThan(0, $counts['since']);
        $this->assertSame(3, $counts['providers']['stub']['total']);
        $this->assertSame(0, $counts['providers']['stub']['failed']);
        $this->assertSame(2, $counts['providers']['stub']['by_type']['text']);
        $this->assertSame(1, $counts['providers']['stub']['by_type']['image']);
    }

    public function test_failed_call_increments_failed_counter() {
        delete_option(AIPS_AI_Call_Counter::OPTION); AIPS_AI_Call_Counter::reset_pending();
        $stub = new AIPS_Stub_AI_Provider();
        $stub->text_throw = 'invalid_api_key';
        $service = $this->make_service($stub);

        $service->generate_text('Prompt');

        $counts = AIPS_AI_Call_Counter::get_counts();
        $this->assertGreaterThanOrEqual(1, $counts['providers']['stub']['total']);
        $this->assertSame($counts['providers']['stub']['total'], $counts['providers']['stub']['failed']);
    }

    public function test_unavailable_provider_is_not_counted() {
        delete_option(AIPS_AI_Call_Counter::OPTION); AIPS_AI_Call_Counter::reset_pending();
        $stub = new AIPS_Stub_AI_Provider();
        $stub->available = false;
        $service = $this->make_service($stub);

        $service->generate_text('Prompt');

        $this->assertSame(array(), AIPS_AI_Call_Counter::get_counts()['providers']);
    }

    public function test_counter_option_is_not_autoloaded() {
        global $wpdb;
        delete_option(AIPS_AI_Call_Counter::OPTION); AIPS_AI_Call_Counter::reset_pending();

        AIPS_AI_Call_Counter::increment('stub', 'text');
        AIPS_AI_Call_Counter::flush();

        $autoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", AIPS_AI_Call_Counter::OPTION));
        $this->assertContains($autoload, array('no', 'off'));
    }

    public function test_generate_image_redacts_api_key_and_secrets_from_exception() {
        $stub = new class extends AIPS_Stub_AI_Provider {
            public function generate_image(string $prompt, array $params): string {
                throw new Exception('Image gateway rejected sk-custom-secret-999 and Bearer tok-1234567890abcdefghij');
            }
        };
        $service = $this->make_service($stub);

        $result = $service->generate_image('A mountain sunrise', array('api_key' => 'sk-custom-secret-999'));

        $this->assertWPError($result);
        $this->assertStringNotContainsString('sk-custom-secret-999', $result->get_error_message());
        $this->assertStringNotContainsString('tok-1234567890abcdefghij', $result->get_error_message());
        $this->assertStringContainsString('[REDACTED]', $result->get_error_message());
    }

    public function test_output_token_limit_does_not_escalate_when_opt_in_disabled() {
        $provider = new class extends AIPS_Stub_AI_Provider {
            public $attempts = 0;
            public function generate_text(string $prompt, array $params): string {
                $this->attempts++;
                throw new Exception('output_token_limit_reached: The model reached its output-token limit.');
            }
            public function extract_error_code(string $message): string {
                return AIPS_Resilience_Service::extract_error_code_from_message($message);
            }
        };

        $config = AIPS_Config::get_instance();
        $orig_escalate = $config->get_option('aips_max_tokens_auto_escalate');
        $orig_content  = $config->get_option('aips_max_tokens_content');
        $orig_limit    = $config->get_option('aips_max_tokens_limit');

        $config->set_option('aips_max_tokens_auto_escalate', false);
        $config->set_option('aips_max_tokens_content', 4000);
        $config->set_option('aips_max_tokens_limit', 16000);

        try {
            $service = $this->make_service($provider);
            $result  = $service->generate_text('Write a tutorial', array('request_type' => 'content'));

            $this->assertWPError($result);
            $this->assertSame('output_token_limit_reached', $result->get_error_code());
            $this->assertSame(1, $provider->attempts, 'Should not retry when auto-escalation is disabled.');

            $last_meta = $service->get_last_request_params();
            $this->assertSame(5000, $last_meta['max_tokens']);
            $this->assertSame('stub', $last_meta['provider']);
            $this->assertSame('content', $last_meta['request_type']);
        } finally {
            $config->set_option('aips_max_tokens_auto_escalate', $orig_escalate);
            $config->set_option('aips_max_tokens_content', $orig_content);
            $config->set_option('aips_max_tokens_limit', $orig_limit);
        }
    }

    public function test_output_token_limit_auto_escalates_once_when_enabled() {
        $provider = new class extends AIPS_Stub_AI_Provider {
            public $attempts = 0;
            public $seen_max_tokens = array();
            public function generate_text(string $prompt, array $params): string {
                $this->attempts++;
                $this->seen_max_tokens[] = isset($params['max_tokens']) ? (int) $params['max_tokens'] : 0;
                if ($this->attempts === 1) {
                    throw new Exception('output_token_limit_reached: The model reached its output-token limit.');
                }
                return '<p>Completed tutorial</p>';
            }
            public function extract_error_code(string $message): string {
                return AIPS_Resilience_Service::extract_error_code_from_message($message);
            }
        };

        $config = AIPS_Config::get_instance();
        $orig_escalate = $config->get_option('aips_max_tokens_auto_escalate');
        $orig_content  = $config->get_option('aips_max_tokens_content');
        $orig_limit    = $config->get_option('aips_max_tokens_limit');

        $config->set_option('aips_max_tokens_auto_escalate', true);
        $config->set_option('aips_max_tokens_content', 4000);
        $config->set_option('aips_max_tokens_limit', 16000);

        $submission_calls = 0;

        try {
            $service = $this->make_service($provider);
            $result  = $service->generate_text('Write a tutorial', array(
                'request_type'        => 'content',
                '_aips_on_submission' => function () use (&$submission_calls) { $submission_calls++; },
            ));

            $this->assertSame('<p>Completed tutorial</p>', $result);
            $this->assertSame(2, $provider->attempts);
            $this->assertSame(array(5000, 10000), $provider->seen_max_tokens);
            $this->assertSame(1, $submission_calls, 'One-shot submission callback must still fire only once across escalation.');

            $last_meta = $service->get_last_request_params();
            $this->assertSame(10000, $last_meta['max_tokens']);
            $this->assertSame(5000, $last_meta['max_tokens_escalated_from']);

            $call_log = $service->get_call_log();
            $this->assertCount(2, $call_log);
            $this->assertSame(5000, $call_log[0]['request']['options']['max_tokens']);
            $this->assertSame(10000, $call_log[1]['request']['options']['max_tokens']);
            $this->assertSame(5000, $call_log[1]['request']['options']['max_tokens_escalated_from']);
        } finally {
            $config->set_option('aips_max_tokens_auto_escalate', $orig_escalate);
            $config->set_option('aips_max_tokens_content', $orig_content);
            $config->set_option('aips_max_tokens_limit', $orig_limit);
        }
    }

    public function test_output_token_limit_does_not_escalate_when_already_at_hard_cap() {
        $provider = new class extends AIPS_Stub_AI_Provider {
            public $attempts = 0;
            public function generate_text(string $prompt, array $params): string {
                $this->attempts++;
                throw new Exception('output_token_limit_reached: The model reached its output-token limit.');
            }
            public function extract_error_code(string $message): string {
                return AIPS_Resilience_Service::extract_error_code_from_message($message);
            }
        };

        $config = AIPS_Config::get_instance();
        $orig_escalate = $config->get_option('aips_max_tokens_auto_escalate');
        $orig_limit    = $config->get_option('aips_max_tokens_limit');

        $config->set_option('aips_max_tokens_auto_escalate', true);
        $config->set_option('aips_max_tokens_limit', 16000);

        try {
            $service = $this->make_service($provider);
            $result  = $service->generate_text('Write a tutorial', array(
                'request_type' => 'content',
                'max_tokens'   => 16000,
            ));

            $this->assertWPError($result);
            $this->assertSame('output_token_limit_reached', $result->get_error_code());
            $this->assertSame(1, $provider->attempts, 'Should not escalate when already at aips_max_tokens_limit.');
        } finally {
            $config->set_option('aips_max_tokens_auto_escalate', $orig_escalate);
            $config->set_option('aips_max_tokens_limit', $orig_limit);
        }
    }

    public function test_last_request_params_merges_provider_outcome_metadata_on_output_limit_error() {
        $provider = new class extends AIPS_Stub_AI_Provider {
            public function get_id(): string {
                return 'wp_ai_client';
            }
            public function generate_text(string $prompt, array $params): string {
                throw new Exception('output_token_limit_reached: The model reached its output-token limit.');
            }
            public function extract_error_code(string $message): string {
                return AIPS_Resilience_Service::extract_error_code_from_message($message);
            }
            public function get_last_request_metadata(): array {
                return array(
                    'route'           => 'wp_ai_client:google',
                    'model'           => 'gemini-2.5-pro',
                    'max_tokens'      => 5000,
                    'temperature'     => null,
                    'omitted_options' => array('temperature' => 'unsupported_by_model'),
                    'finish_reason'   => 'length',
                    'usage'           => array(
                        'input_tokens'     => 1120,
                        'output_tokens'    => 180,
                        'reasoning_tokens' => 4820,
                        'total_tokens'     => null,
                    ),
                    'submitted'       => true,
                );
            }
        };

        $config = AIPS_Config::get_instance();
        $orig_escalate = $config->get_option('aips_max_tokens_auto_escalate');
        $config->set_option('aips_max_tokens_auto_escalate', false);

        try {
            $service = $this->make_service($provider);
            $result  = $service->generate_text('Write an architectural guide', array(
                'request_type' => 'content',
                'max_tokens'   => 5000,
            ));

            $this->assertWPError($result);
            $this->assertSame('output_token_limit_reached', $result->get_error_code());

            $meta = $service->get_last_request_params();
            $this->assertSame('wp_ai_client', $meta['provider']);
            $this->assertSame('wp_ai_client:google', $meta['route']);
            $this->assertSame('gemini-2.5-pro', $meta['model']);
            $this->assertSame(5000, $meta['max_tokens']);
            $this->assertSame('length', $meta['finish_reason']);
            $this->assertSame('content', $meta['request_type']);
            $this->assertSame(array('temperature' => 'unsupported_by_model'), $meta['omitted_options']);
            $this->assertArrayNotHasKey('temperature', $meta, 'An omitted temperature must not be logged with the seeded default.');
            $this->assertSame(
                array(
                    'input_tokens'     => 1120,
                    'output_tokens'    => 180,
                    'reasoning_tokens' => 4820,
                ),
                $meta['usage']
            );
            $this->assertArrayHasKey('duration_ms', $meta);
            $this->assertIsInt($meta['duration_ms']);
        } finally {
            $config->set_option('aips_max_tokens_auto_escalate', $orig_escalate);
        }
    }

    public function test_last_request_params_omits_usage_when_all_usage_fields_are_null() {
        $provider = new class extends AIPS_Stub_AI_Provider {
            public function generate_text(string $prompt, array $params): string {
                return '<p>Hello world</p>';
            }
            public function get_last_request_metadata(): array {
                return array(
                    'route' => 'wp_ai_client:openai',
                    'model' => 'gpt-5',
                    'usage' => array(
                        'input_tokens'     => null,
                        'output_tokens'    => null,
                        'reasoning_tokens' => null,
                        'total_tokens'     => null,
                    ),
                );
            }
        };

        $service = $this->make_service($provider);
        $result  = $service->generate_text('Say hello', array('request_type' => 'content'));

        $this->assertSame('<p>Hello world</p>', $result);
        $meta = $service->get_last_request_params();
        $this->assertSame('gpt-5', $meta['model']);
        $this->assertSame('wp_ai_client:openai', $meta['route']);
        $this->assertArrayNotHasKey('usage', $meta);
    }
}

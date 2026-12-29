<?php
/**
 * Tests for AIPS_WP_AI_Client_Provider readiness and capabilities.
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

if (!function_exists('wp_ai_client_prompt')) {
    function wp_ai_client_prompt($prompt) {
        global $aips_wp_ai_client_test_builder;

        if ($aips_wp_ai_client_test_builder instanceof WP_Error) {
            return $aips_wp_ai_client_test_builder;
        }

        if (is_object($aips_wp_ai_client_test_builder) && method_exists($aips_wp_ai_client_test_builder, 'set_prompt')) {
            $aips_wp_ai_client_test_builder->set_prompt($prompt);
        }

        return $aips_wp_ai_client_test_builder;
    }
}

/**
 * Override local connector readiness in provider unit tests.
 *
 * @param bool $configured Detected connector readiness.
 * @return bool
 */
if (!function_exists('aips_test_wp_ai_client_connector_configured')) {
    function aips_test_wp_ai_client_connector_configured($configured) {
        global $aips_wp_ai_client_test_configured;

        return isset($aips_wp_ai_client_test_configured)
            ? (bool) $aips_wp_ai_client_test_configured
            : $configured;
    }
}

/**
 * Supply connector definitions for routing tests.
 *
 * @param array $connectors Registered connector definitions.
 * @return array
 */
if (!function_exists('aips_test_wp_ai_client_connectors')) {
	function aips_test_wp_ai_client_connectors($connectors) {
		global $aips_wp_ai_client_test_connectors;

		return isset($aips_wp_ai_client_test_connectors) ? $aips_wp_ai_client_test_connectors : $connectors;
	}
}

/**
 * Inject the test prompt builder on every supported WordPress version.
 *
 * @param mixed  $builder Existing override.
 * @param string $prompt  Prompt text.
 * @return mixed
 */
if (!function_exists('aips_test_wp_ai_client_prompt_builder')) {
	function aips_test_wp_ai_client_prompt_builder($builder, $prompt, $provider = null, $message = null) {
		global $aips_wp_ai_client_test_builder;

		if (is_object($aips_wp_ai_client_test_builder) && method_exists($aips_wp_ai_client_test_builder, 'set_request_message')) {
			$aips_wp_ai_client_test_builder->set_request_message($message);
		}
		return isset($aips_wp_ai_client_test_builder) ? $aips_wp_ai_client_test_builder : $builder;
	}
}

class AIPS_Test_WP_AI_Client_Builder {
    public $text_supported = true;
    public $image_supported = true;
    public $text_response = '{"fallback":true}';
    public $image_response = 'data:image/png;base64,abc';
    public $prompt = '';

    // Captured configuration for asserting canonical-parameter mapping.
    public $captured_model_preferences = null;
    public $captured_temperature = null;
    public $captured_max_tokens = null;
    public $captured_json_schema = null;
    public $captured_system_instruction = null;
    public $captured_history = null;
    public $with_history_call_count = 0;
	public $captured_provider = null;
	public $attempted_providers = array();
	public $attempted_model_preferences = array();
	public $provider_text_responses = array();
	public $embedding_response = array(0.1, 0.2, 0.3);

    public function set_prompt($prompt) {
        $this->prompt = $prompt;
        $this->captured_model_preferences = null;
        return $this;
    }

    public function is_supported_for_text_generation() {
        return $this->text_supported;
    }

    public function is_supported_for_image_generation() {
        return $this->image_supported;
    }

    public function using_model_preference(...$models) {
        $this->captured_model_preferences = $models;
        return $this;
    }

	public function using_provider($provider_id) {
		$this->captured_provider = $provider_id;
		return $this;
	}

    public function using_temperature($temperature) {
        $this->captured_temperature = $temperature;
        return $this;
    }

    public function using_max_tokens($max_tokens) {
        $this->captured_max_tokens = $max_tokens;
        return $this;
    }

    public function as_json_response($schema) {
        $this->captured_json_schema = $schema;
        return $this;
    }

    public function using_system_instruction($instruction) {
        $this->captured_system_instruction = $instruction;
        return $this;
    }

    public function with_history(...$messages) {
        $this->with_history_call_count++;
        $this->captured_history = $messages;
        return $this;
    }

    public function generate_text() {
		if ($this->captured_provider !== null) {
			$this->attempted_providers[] = $this->captured_provider;
			$this->attempted_model_preferences[] = $this->captured_model_preferences;
			if (array_key_exists($this->captured_provider, $this->provider_text_responses)) {
				return $this->provider_text_responses[$this->captured_provider];
			}
		}

        return $this->text_response;
    }

	public function generate_embedding() {
		return $this->embedding_response;
	}

    public function generate_image() {
        return $this->image_response;
    }
}

/**
 * Builder whose chainable configuration methods return WP_Error, mimicking the
 * real core builder's __call converting SDK exceptions to WP_Error mid-chain.
 */
class AIPS_Test_WP_AI_Client_Builder_Erroring_Chain extends AIPS_Test_WP_AI_Client_Builder {
    public $failing_method = 'using_temperature';
    public $chain_error_code = 'provider_down';

    public function using_temperature($temperature) {
        if ($this->failing_method === 'using_temperature') {
            return new WP_Error($this->chain_error_code, 'boom');
        }
        return parent::using_temperature($temperature);
    }

    public function as_json_response($schema) {
        if ($this->failing_method === 'as_json_response') {
            return new WP_Error($this->chain_error_code, 'boom');
        }
        return parent::as_json_response($schema);
    }
}

class AIPS_Test_WP_AI_Client_Builder_Rich_Result extends AIPS_Test_WP_AI_Client_Builder {
	public $request_message = null;
	public $resolved_model = null;
	public $temperature_at_generation = null;

	public function set_request_message($message): void {
		$this->request_message = $message;
	}

	public function generate_text_result() {
		if ($this->request_message !== null && $this->resolved_model !== null) {
			$model = $this->resolved_model;
			$event = new class($this->request_message, $model) {
				public function __construct(private $message, private $model) {}
				public function getMessages(): array {
					return array($this->message);
				}
				public function getModel() {
					return $this->model;
				}
			};
			do_action('wp_ai_client_before_generate_result', $event);
			$this->temperature_at_generation = $model->getConfig()->getTemperature();
		}
		return $this->generate_text();
	}
}

/**
 * File-object stand-in for the AI Client's generated-image result.
 */
class AIPS_Test_WP_AI_Client_Image_File {
    private $data_uri;

    public function __construct($data_uri) {
        $this->data_uri = $data_uri;
    }

    public function getDataUri() {
        return $this->data_uri;
    }
}

class AIPS_Test_WP_AI_Client_Builder_Without_JSON {
    public $text_supported = true;
    public $text_response = '{"fallback":true}';

    public function is_supported_for_text_generation() {
        return $this->text_supported;
    }

    public function is_supported_for_image_generation() {
        return true;
    }

    public function generate_text() {
        return $this->text_response;
    }

    public function generate_image() {
        return 'data:image/png;base64,abc';
    }
}

class Test_AIPS_WP_AI_Client_Provider extends WP_UnitTestCase {

    public function setUp(): void {
		global $aips_wp_ai_client_test_configured, $aips_wp_ai_client_test_connectors;

        parent::setUp();
        $aips_wp_ai_client_test_configured = true;
		$aips_wp_ai_client_test_connectors = $this->get_routing_test_connectors();
        add_filter('aips_wp_ai_client_has_configured_connector', 'aips_test_wp_ai_client_connector_configured');
		add_filter('aips_wp_ai_client_connectors', 'aips_test_wp_ai_client_connectors');
        add_filter('aips_wp_ai_client_prompt_builder', 'aips_test_wp_ai_client_prompt_builder', 10, 4);
        delete_option('aips_ai_provider');
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_mode', 'all');
		$config->set_option('aips_wp_ai_connector_ids', array());
		$config->set_option('aips_wp_ai_connector_failover', true);
		delete_option('aips_wp_ai_connector_models');
		foreach (array('aips_ai_model', 'aips_ai_model_text', 'aips_ai_model_json', 'aips_ai_model_image', 'aips_ai_model_embeddings') as $option) {
			$config->set_option($option, '');
		}
		AIPS_WP_AI_Client_Provider::clear_available_models_cache();
		foreach (array('google', 'openai', 'anthropic') as $connector_id) {
			delete_transient('aips_wp_ai_health_' . md5($connector_id));
		}
        AIPS_AI_Provider_Factory::reset_cache();
    }

    public function tearDown(): void {
		global $aips_wp_ai_client_test_builder, $aips_wp_ai_client_test_configured, $aips_wp_ai_client_test_connectors, $mwai;

        $aips_wp_ai_client_test_builder = null;
        $aips_wp_ai_client_test_configured = null;
		$aips_wp_ai_client_test_connectors = null;
        $mwai = null;
        remove_filter('aips_wp_ai_client_has_configured_connector', 'aips_test_wp_ai_client_connector_configured');
		remove_filter('aips_wp_ai_client_connectors', 'aips_test_wp_ai_client_connectors');
		remove_filter('aips_wp_ai_client_prompt_builder', 'aips_test_wp_ai_client_prompt_builder', 10);
        delete_option('aips_ai_provider');
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_mode', 'all');
		$config->set_option('aips_wp_ai_connector_ids', array());
		$config->set_option('aips_wp_ai_connector_failover', true);
		delete_option('aips_wp_ai_connector_models');
		foreach (array('aips_ai_model', 'aips_ai_model_text', 'aips_ai_model_json', 'aips_ai_model_image', 'aips_ai_model_embeddings') as $option) {
			$config->set_option($option, '');
		}
		AIPS_WP_AI_Client_Provider::clear_available_models_cache();
		foreach (array('google', 'openai', 'anthropic') as $connector_id) {
			delete_transient('aips_wp_ai_health_' . md5($connector_id));
		}
        AIPS_AI_Provider_Factory::reset_cache();
        parent::tearDown();
    }

    public function test_is_available_does_not_require_live_text_generation_probe() {
        global $aips_wp_ai_client_test_builder;

        $builder = new AIPS_Test_WP_AI_Client_Builder();
        $builder->text_supported = false;
        $aips_wp_ai_client_test_builder = $builder;

        $provider = new AIPS_WP_AI_Client_Provider();

        $this->assertTrue($provider->is_available());
        $this->assertSame('', $provider->get_unavailable_reason());
    }

    public function test_is_available_returns_false_when_no_connector_is_configured() {
        global $aips_wp_ai_client_test_builder, $aips_wp_ai_client_test_configured;

        $aips_wp_ai_client_test_builder = new WP_Error('no_connector', 'No connector configured.');
        $aips_wp_ai_client_test_configured = false;

        $provider = new AIPS_WP_AI_Client_Provider();

        $this->assertFalse($provider->is_available());
    }

    public function test_factory_autodetect_selects_configured_wp_ai_client_when_live_probe_is_offline() {
        global $aips_wp_ai_client_test_builder, $mwai;

        $mwai = null;
        $builder = new AIPS_Test_WP_AI_Client_Builder();
        $builder->text_supported = false;
        $aips_wp_ai_client_test_builder = $builder;

        $provider = AIPS_AI_Provider_Factory::create();

        $this->assertInstanceOf('AIPS_WP_AI_Client_Provider', $provider);
        $this->assertArrayHasKey('wp_ai_client', AIPS_AI_Provider_Factory::available_providers());
    }

    public function test_factory_available_providers_includes_wp_ai_client_when_text_ready() {
        global $aips_wp_ai_client_test_builder, $mwai;

        $mwai = null;
        $aips_wp_ai_client_test_builder = new AIPS_Test_WP_AI_Client_Builder();

        $available = AIPS_AI_Provider_Factory::available_providers();

        $this->assertArrayHasKey('wp_ai_client', $available);
    }

    public function test_supports_native_json_requires_json_api_without_live_probe() {
        global $aips_wp_ai_client_test_builder;

        $aips_wp_ai_client_test_builder = new AIPS_Test_WP_AI_Client_Builder();
        $provider = new AIPS_WP_AI_Client_Provider();
        $this->assertTrue($provider->supports_native_json());

        $aips_wp_ai_client_test_builder = new AIPS_Test_WP_AI_Client_Builder_Without_JSON();
        $provider = new AIPS_WP_AI_Client_Provider();
        $this->assertFalse($provider->supports_native_json());

        $builder = new AIPS_Test_WP_AI_Client_Builder();
        $builder->text_supported = false;
        $aips_wp_ai_client_test_builder = $builder;
        $provider = new AIPS_WP_AI_Client_Provider();
        $this->assertTrue($provider->supports_native_json());
    }

    public function test_generate_image_surfaces_client_capability_error() {
        global $aips_wp_ai_client_test_builder;

        $builder = new AIPS_Test_WP_AI_Client_Builder();
        $builder->image_supported = false;
        $builder->image_response = new WP_Error('prompt_builder_error', 'No image-capable model was found.');
        $aips_wp_ai_client_test_builder = $builder;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('prompt_builder_error');

        (new AIPS_WP_AI_Client_Provider())->generate_image('Image prompt', array());
    }

    public function test_generate_text_surfaces_network_error_instead_of_unsupported_error() {
        global $aips_wp_ai_client_test_builder;

        $builder = new AIPS_Test_WP_AI_Client_Builder();
        $builder->text_supported = false;
        $builder->text_response = new WP_Error('prompt_network_error', 'Could not reach the connector.');
        $aips_wp_ai_client_test_builder = $builder;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('prompt_network_error');

        (new AIPS_WP_AI_Client_Provider())->generate_text('Prompt', array());
    }

    public function test_service_falls_back_directly_when_wp_provider_native_json_unsupported() {
        global $aips_wp_ai_client_test_builder;

        $builder = new AIPS_Test_WP_AI_Client_Builder_Without_JSON();
        $builder->text_response = '{"fallback":true}';
        $aips_wp_ai_client_test_builder = $builder;

        $service = new AIPS_AI_Service(null, null, null, new AIPS_WP_AI_Client_Provider());
        $result = $service->generate_json('Return JSON');

        $this->assertIsArray($result);
        $this->assertTrue($result['fallback']);
    }

    public function test_generate_text_forwards_temperature_max_tokens_and_model_preferences() {
        global $aips_wp_ai_client_test_builder;

        $builder = new AIPS_Test_WP_AI_Client_Builder();
        $builder->text_response = 'Generated text';
        $aips_wp_ai_client_test_builder = $builder;

        $result = (new AIPS_WP_AI_Client_Provider())->generate_text('Prompt', array(
            'model'       => 'model-a, model-b',
            'temperature' => 0.4,
            'max_tokens'  => 512,
        ));

        $this->assertSame('Generated text', $result);
        $this->assertSame(array('model-a', 'model-b'), $builder->captured_model_preferences);
        $this->assertSame(0.4, $builder->captured_temperature);
        $this->assertSame(512, $builder->captured_max_tokens);
    }

	public function test_post_generation_omits_temperature_when_model_cannot_be_observed() {
		global $aips_wp_ai_client_test_builder;

		$builder = new AIPS_Test_WP_AI_Client_Builder();
		$builder->text_response = 'Generated text';
		$aips_wp_ai_client_test_builder = $builder;
		$provider = new AIPS_WP_AI_Client_Provider();

		$result = $provider->generate_text('Prompt', array(
			'post_generation' => true,
			'model'           => 'model-a, model-b',
			'temperature'     => 0,
			'max_tokens'      => 512,
		));

		$this->assertSame('Generated text', $result);
		$this->assertSame(array('model-a', 'model-b'), $builder->captured_model_preferences);
		$this->assertNull($builder->captured_temperature);
		$this->assertSame(512, $builder->captured_max_tokens);
		$this->assertSame(array('temperature' => 'model_support_unknown'), $provider->get_last_request_metadata()['omitted_options']);
		$this->assertTrue($provider->get_last_request_metadata()['submitted']);
	}

	public function test_post_generation_applies_zero_after_a_supported_model_is_selected() {
		global $aips_wp_ai_client_test_builder;

		$model_class = 'WordPress\GoogleAiProvider\Models\GoogleTextGenerationModel';
		$connector_autoloader = WP_PLUGIN_DIR . '/ai-provider-for-google/src/autoload.php';
		if (!class_exists($model_class) && is_readable($connector_autoloader)) {
			require_once $connector_autoloader;
		}
		if (!class_exists($model_class) || !class_exists('WordPress\AiClient\Messages\DTO\UserMessage')) {
			$this->markTestSkipped('This case requires the official Google connector and WordPress AI Client DTOs.');
		}

		$metadata = new \WordPress\AiClient\Providers\Models\DTO\ModelMetadata(
			'gemini-3.1-pro-preview', 'Gemini', array(),
			array(new \WordPress\AiClient\Providers\Models\DTO\SupportedOption(
				\WordPress\AiClient\Providers\Models\Enums\OptionEnum::temperature()
			))
		);
		$provider_metadata = new \WordPress\AiClient\Providers\DTO\ProviderMetadata(
			'google', 'Google', \WordPress\AiClient\Providers\Enums\ProviderTypeEnum::cloud()
		);
		$builder = new AIPS_Test_WP_AI_Client_Builder_Rich_Result();
		$builder->resolved_model = new $model_class($metadata, $provider_metadata);
		$builder->text_response = 'Generated text';
		$aips_wp_ai_client_test_builder = $builder;
		$provider = new AIPS_WP_AI_Client_Provider();

		$this->assertSame('Generated text', $provider->generate_text('Prompt', array(
			'post_generation' => true,
			'temperature'     => 0,
		)));
		$this->assertNull($builder->captured_temperature);
		$this->assertSame(0.0, $builder->temperature_at_generation);
		$this->assertNull($builder->resolved_model->getConfig()->getTemperature());
		$this->assertSame(0.0, $provider->get_last_request_metadata()['temperature']);
		$this->assertSame('gemini-3.1-pro-preview', $provider->get_last_request_metadata()['model']);
		$this->assertSame(array(), $provider->get_last_request_metadata()['omitted_options']);
	}

	public function test_post_generation_rejects_rich_result_truncation_without_connector_failover() {
		global $aips_wp_ai_client_test_builder;

		$builder = new AIPS_Test_WP_AI_Client_Builder_Rich_Result();
		$builder->text_response = new class {
			public function getCandidates(): array {
				return array(new class {
					public function getFinishReason(): string {
						return 'length';
					}
				});
			}
			public function getTokenUsage(): object {
				return new class {
					public function getPromptTokens(): int {
						return 4;
					}
					public function getCompletionTokens(): int {
						return 16;
					}
				};
			}
			public function toText(): string {
				return 'Partial text';
			}
		};
		$aips_wp_ai_client_test_builder = $builder;
		$provider = new AIPS_WP_AI_Client_Provider();

		try {
			$provider->generate_text('Prompt', array('post_generation' => true));
			$this->fail('Expected the truncated result to reach recovery.');
		} catch (Exception $error) {
			$this->assertSame('output_token_limit_reached', $provider->extract_error_code($error->getMessage()));
			$this->assertCount(1, $builder->attempted_providers);
			$this->assertSame('length', $provider->get_last_request_metadata()['finish_reason']);
			$this->assertSame(16, $provider->get_last_request_metadata()['usage']['output_tokens']);
			$this->assertTrue($provider->get_last_request_metadata()['submitted']);
		}
	}

	public function test_post_json_normalizes_wordpress_token_limit_error() {
		global $aips_wp_ai_client_test_builder;

		$builder = new AIPS_Test_WP_AI_Client_Builder_Rich_Result();
		$builder->text_response = new WP_Error('prompt_token_limit_reached', 'Output stopped.');
		$aips_wp_ai_client_test_builder = $builder;
		$provider = new AIPS_WP_AI_Client_Provider();

		try {
			$provider->generate_json('Prompt', array(
				'post_generation' => true,
				'json_schema' => array('type' => 'object'),
			));
			$this->fail('Expected the output-token limit to be surfaced.');
		} catch (Exception $error) {
			$this->assertSame('output_token_limit_reached', $provider->extract_error_code($error->getMessage()));
			$this->assertCount(1, $builder->attempted_providers);
			$this->assertSame('length', $provider->get_last_request_metadata()['finish_reason']);
		}
	}

	public function test_selected_connectors_are_attempted_in_saved_order_with_failover() {
		global $aips_wp_ai_client_test_builder, $aips_wp_ai_client_test_connectors;

		$aips_wp_ai_client_test_connectors = $this->get_routing_test_connectors();
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_mode', 'selected');
		$config->set_option('aips_wp_ai_connector_ids', array('google', 'openai'));
		$config->set_option('aips_wp_ai_connector_failover', true);

		$builder = new AIPS_Test_WP_AI_Client_Builder();
		$builder->provider_text_responses = array(
			'google' => new WP_Error('prompt_network_error', 'Google is temporarily unavailable.'),
			'openai' => 'Generated by OpenAI',
		);
		$aips_wp_ai_client_test_builder = $builder;

		$result = (new AIPS_WP_AI_Client_Provider())->generate_text('Prompt', array());

		$this->assertSame('Generated by OpenAI', $result);
		$this->assertSame(array('google', 'openai'), $builder->attempted_providers);
		$this->assertNotContains('anthropic', $builder->attempted_providers);
	}

	public function test_failover_uses_the_model_configured_for_each_connector() {
		global $aips_wp_ai_client_test_builder, $aips_wp_ai_client_test_connectors;

		$aips_wp_ai_client_test_connectors = $this->get_routing_test_connectors();
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_mode', 'selected');
		$config->set_option('aips_wp_ai_connector_ids', array('google', 'openai'));
		$config->set_option('aips_wp_ai_connector_failover', true);
		$config->set_option('aips_wp_ai_connector_models', array(
			'google' => array('text' => 'gemini-selected'),
			'openai' => array('text' => 'gpt-selected'),
		));

		$builder = new AIPS_Test_WP_AI_Client_Builder();
		$builder->provider_text_responses = array(
			'google' => new WP_Error('prompt_network_error', 'Google is temporarily unavailable.'),
			'openai' => 'Generated by OpenAI',
		);
		$aips_wp_ai_client_test_builder = $builder;

		$result = (new AIPS_WP_AI_Client_Provider())->generate_text('Prompt', array('_aips_model_type' => 'text'));

		$this->assertSame('Generated by OpenAI', $result);
		$this->assertSame(array('google', 'openai'), $builder->attempted_providers);
		$this->assertSame(array(array('gemini-selected'), array('gpt-selected')), $builder->attempted_model_preferences);
	}

	public function test_text_generation_uses_the_text_legacy_fallback_not_json() {
		global $aips_wp_ai_client_test_builder, $aips_wp_ai_client_test_connectors;

		$aips_wp_ai_client_test_connectors = $this->get_routing_test_connectors();
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_mode', 'selected');
		$config->set_option('aips_wp_ai_connector_ids', array('google'));
		$config->set_option('aips_ai_model_text', 'text-only-model');
		$config->set_option('aips_ai_model_json', 'json-only-model');

		$builder = new AIPS_Test_WP_AI_Client_Builder();
		$builder->text_response = 'Generated text';
		$aips_wp_ai_client_test_builder = $builder;

		$service = new AIPS_AI_Service(null, null, null, new AIPS_WP_AI_Client_Provider());
		$this->assertSame('Generated text', $service->generate_text('Prompt'));
		$this->assertSame(array(array('text-only-model')), $builder->attempted_model_preferences);
	}

	public function test_embeddings_apply_the_configured_model_to_the_native_builder() {
		global $aips_wp_ai_client_test_builder, $aips_wp_ai_client_test_connectors;

		$aips_wp_ai_client_test_connectors = $this->get_routing_test_connectors();
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_mode', 'selected');
		$config->set_option('aips_wp_ai_connector_ids', array('openai'));
		$config->set_option('aips_wp_ai_connector_models', array(
			'openai' => array('embeddings' => 'text-embedding-selected'),
		));

		$builder = new AIPS_Test_WP_AI_Client_Builder();
		$aips_wp_ai_client_test_builder = $builder;

		$result = (new AIPS_WP_AI_Client_Provider())->generate_embedding('Text to embed', array());

		$this->assertSame(array(0.1, 0.2, 0.3), $result);
		$this->assertSame(array('text-embedding-selected'), $builder->captured_model_preferences);
	}

	public function test_model_catalog_filters_models_by_capability() {
		global $aips_wp_ai_client_test_connectors;

		$aips_wp_ai_client_test_connectors = $this->get_routing_test_connectors();
		$provider = new AIPS_WP_AI_Client_Provider();

		$text_models = $provider->get_available_models_by_connector(true, 'text', true);
		$image_models = $provider->get_available_models_by_connector(false, 'image', true);
		$embedding_models = $provider->get_available_models_by_connector(false, 'embeddings', true);

		$this->assertArrayHasKey('gpt-4o', $text_models['openai']['models']);
		$this->assertArrayNotHasKey('gpt-image-1', $text_models['openai']['models']);
		$this->assertArrayHasKey('gpt-image-1', $image_models['openai']['models']);
		$this->assertArrayHasKey('text-embedding-3-small', $embedding_models['openai']['models']);
	}

	public function test_content_policy_failure_does_not_try_another_connector() {
		global $aips_wp_ai_client_test_builder, $aips_wp_ai_client_test_connectors;

		$aips_wp_ai_client_test_connectors = $this->get_routing_test_connectors();
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_mode', 'selected');
		$config->set_option('aips_wp_ai_connector_ids', array('google', 'openai'));
		$config->set_option('aips_wp_ai_connector_failover', true);

		$builder = new AIPS_Test_WP_AI_Client_Builder();
		$builder->provider_text_responses = array(
			'google' => new WP_Error('content_policy_violation', 'Prompt rejected.'),
			'openai' => 'Should not be used',
		);
		$aips_wp_ai_client_test_builder = $builder;

		try {
			(new AIPS_WP_AI_Client_Provider())->generate_text('Prompt', array());
			$this->fail('Expected the policy error to be surfaced.');
		} catch (Exception $e) {
			$this->assertStringStartsWith('content_policy_violation:', $e->getMessage());
		}

		$this->assertSame(array('google'), $builder->attempted_providers);
	}

	public function test_output_token_limit_failure_does_not_try_another_connector() {
		global $aips_wp_ai_client_test_builder, $aips_wp_ai_client_test_connectors;

		$aips_wp_ai_client_test_connectors = $this->get_routing_test_connectors();
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_mode', 'selected');
		$config->set_option('aips_wp_ai_connector_ids', array('google', 'openai'));
		$config->set_option('aips_wp_ai_connector_failover', true);

		$builder = new AIPS_Test_WP_AI_Client_Builder();
		$builder->provider_text_responses = array(
			'google' => new WP_Error('output_token_limit_reached', 'The model reached its output-token limit.'),
			'openai' => 'Should not be used',
		);
		$aips_wp_ai_client_test_builder = $builder;

		$provider = new AIPS_WP_AI_Client_Provider();

		try {
			$provider->generate_text('Prompt', array());
			$this->fail('Expected the output token limit error to be surfaced.');
		} catch (Exception $e) {
			$this->assertStringStartsWith('output_token_limit_reached:', $e->getMessage());
		}

		$this->assertSame(array('google'), $builder->attempted_providers);
		$this->assertSame(array(), $provider->get_connector_health('google'), 'Output token limit should not record a connector failure.');
	}

	public function test_disabled_failover_does_not_try_the_next_connector() {
		global $aips_wp_ai_client_test_builder, $aips_wp_ai_client_test_connectors;

		$aips_wp_ai_client_test_connectors = $this->get_routing_test_connectors();
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_mode', 'selected');
		$config->set_option('aips_wp_ai_connector_ids', array('google', 'openai'));
		$config->set_option('aips_wp_ai_connector_failover', false);

		$builder = new AIPS_Test_WP_AI_Client_Builder();
		$builder->provider_text_responses = array(
			'google' => new WP_Error('prompt_network_error', 'Unavailable.'),
			'openai' => 'Should not be used',
		);
		$aips_wp_ai_client_test_builder = $builder;

		try {
			(new AIPS_WP_AI_Client_Provider())->generate_text('Prompt', array());
			$this->fail('Expected the first connector error to be surfaced.');
		} catch (Exception $e) {
			$this->assertStringStartsWith('prompt_network_error:', $e->getMessage());
		}

		$this->assertSame(array('google'), $builder->attempted_providers);
	}

	public function test_all_mode_uses_every_configured_connector_without_saved_selection() {
		global $aips_wp_ai_client_test_builder, $aips_wp_ai_client_test_connectors;

		$aips_wp_ai_client_test_connectors = $this->get_routing_test_connectors();
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_mode', 'all');
		$config->set_option('aips_wp_ai_connector_ids', array('anthropic'));
		$config->set_option('aips_wp_ai_connector_failover', true);

		$builder = new AIPS_Test_WP_AI_Client_Builder();
		$builder->provider_text_responses = array(
			'google'    => new WP_Error('prompt_network_error', 'Unavailable.'),
			'openai'    => 'Generated by OpenAI',
			'anthropic' => 'Generated by Anthropic',
		);
		$aips_wp_ai_client_test_builder = $builder;

		$result = (new AIPS_WP_AI_Client_Provider())->generate_text('Prompt', array());

		$this->assertSame('Generated by OpenAI', $result);
		$this->assertSame(array('google', 'openai'), $builder->attempted_providers);
	}

	/**
	 * Service with retries on (3 attempts, no delay) and one failing connector.
	 *
	 * @param WP_Error $error Error the connector returns.
	 * @return array{0:AIPS_AI_Service,1:AIPS_WP_AI_Client_Provider,2:AIPS_Test_WP_AI_Client_Builder}
	 */
	private function make_retrying_service(WP_Error $error): array {
		global $aips_wp_ai_client_test_builder, $aips_wp_ai_client_test_connectors;

		$aips_wp_ai_client_test_connectors = array('google' => $this->get_routing_test_connectors()['google']);
		$aips_wp_ai_client_test_builder    = new AIPS_Test_WP_AI_Client_Builder();
		$aips_wp_ai_client_test_builder->provider_text_responses = array('google' => $error);

		$config = $this->getMockBuilder(AIPS_Config::class)
			->disableOriginalConstructor()
			->onlyMethods(array('get_retry_config', 'get_circuit_breaker_config', 'get_rate_limit_config'))
			->getMock();
		$config->method('get_retry_config')->willReturn(array('enabled' => true, 'max_attempts' => 3, 'initial_delay' => 0, 'jitter' => false, 'exponential' => false));
		$config->method('get_circuit_breaker_config')->willReturn(array('enabled' => false, 'failure_threshold' => 5, 'timeout' => 300));
		$config->method('get_rate_limit_config')->willReturn(array('enabled' => false, 'requests' => 0, 'period' => 60));

		$provider = new AIPS_WP_AI_Client_Provider();
		$service  = new AIPS_AI_Service(null, null, new AIPS_Resilience_Service(new AIPS_Logger(), $config), $provider);

		return array($service, $provider, $aips_wp_ai_client_test_builder);
	}

	public function test_retries_of_one_request_do_not_pause_the_connector() {
		list($service, $provider, $builder) = $this->make_retrying_service(new WP_Error('prompt_network_error', 'Upstream timed out.'));

		$result = $service->generate_text('Prompt');

		$this->assertSame('prompt_network_error', $result->get_error_code(), 'The real error is reported.');
		$this->assertCount(3, $builder->attempted_providers, 'Every retry reaches the connector.');
		$this->assertSame(1, $provider->get_connector_health('google')['failures'], 'One request is one failure.');

		$builder->provider_text_responses = array('google' => 'Recovered');
		$this->assertSame('Recovered', $service->generate_text('Next prompt'), 'The next request is not blocked.');
	}

	public function test_json_retries_of_one_request_do_not_pause_the_connector() {
		list($service, $provider) = $this->make_retrying_service(new WP_Error('prompt_network_error', 'Upstream timed out.'));

		$result = $service->generate_json('Prompt', array('json_schema' => array('type' => 'object')));

		$this->assertSame('prompt_network_error', $result->get_error_code());
		$this->assertSame(1, $provider->get_connector_health('google')['failures']);
	}

	public function test_two_failed_requests_still_pause_the_connector_and_keep_the_cause() {
		list($service, $provider, $builder) = $this->make_retrying_service(new WP_Error('prompt_network_error', 'Upstream timed out.'));

		$service->generate_text('First');
		$second = $service->generate_text('Second');

		$this->assertSame(2, $provider->get_connector_health('google')['failures']);
		$this->assertCount(4, $builder->attempted_providers, 'The second request stops once the connector is paused.');
		$this->assertSame('no_connector', $second->get_error_code());
		$this->assertStringContainsString('Upstream timed out.', $second->get_error_message());
	}

	public function test_settings_show_a_connector_as_unavailable_only_while_it_is_paused() {
		list($service, $provider) = $this->make_retrying_service(new WP_Error('prompt_network_error', 'Upstream timed out.'));
		$render = static function(callable $callback): string {
			ob_start();
			$returned = $callback();
			return ob_get_clean() . (string) $returned;
		};
		$fields = array(
			AIPS_Settings_Registry::instance()->get_definition('aips_wp_ai_connectors')->get_render_callback(),
			array(new AIPS_Settings_UI(), 'wp_ai_connectors_field_callback'),
		);

		$service->generate_text('First');
		$this->assertFalse($provider->is_connector_cooling_down('google'));
		foreach ($fields as $field) {
			$this->assertStringContainsString('Google (connected)', $render($field), 'One failed request does not pause the connector.');
		}

		$service->generate_text('Second');
		$this->assertTrue($provider->is_connector_cooling_down('google'));
		foreach ($fields as $field) {
			$this->assertStringContainsString('Google (temporarily unavailable)', $render($field));
		}
	}

	public function test_pause_lengths_follow_the_settings() {
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_cooldown', 120);
		$config->set_option('aips_wp_ai_connector_config_cooldown', 1800);

		try {
			list($service, $provider) = $this->make_retrying_service(new WP_Error('prompt_network_error', 'Upstream timed out.'));
			$service->generate_text('Prompt');
			$health = $provider->get_connector_health('google');
			$this->assertSame(120, $health['cooldown_until'] - $health['last_failure']);

			list($service, $provider) = $this->make_retrying_service(new WP_Error('billing_not_active', 'Billing is off.'));
			$service->generate_text('Prompt');
			$health = $provider->get_connector_health('google');
			$this->assertSame(1800, $health['cooldown_until'] - $health['last_failure']);
		} finally {
			$config->set_option('aips_wp_ai_connector_cooldown', 60);
			$config->set_option('aips_wp_ai_connector_config_cooldown', 900);
		}
	}

	public function test_zero_pause_never_blocks_the_connector() {
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_cooldown', 0);

		try {
			list($service, , $builder) = $this->make_retrying_service(new WP_Error('prompt_network_error', 'Upstream timed out.'));
			$service->generate_text('First');
			$this->assertSame('prompt_network_error', $service->generate_text('Second')->get_error_code());
			$this->assertCount(6, $builder->attempted_providers);
		} finally {
			$config->set_option('aips_wp_ai_connector_cooldown', 60);
		}
	}

	public function test_request_timeout_follows_the_setting_and_filter() {
		$config   = AIPS_Config::get_instance();
		$provider = new AIPS_WP_AI_Client_Provider();
		$timeout  = new ReflectionMethod($provider, 'get_minimum_request_timeout');
		$timeout->setAccessible(true);
		$config->set_option('aips_wp_ai_request_timeout', 180);

		try {
			$this->assertSame(180.0, $timeout->invoke($provider));
			add_filter('aips_wp_ai_client_request_timeout', static function($seconds) {
				return $seconds + 5;
			});
			$this->assertSame(185.0, $timeout->invoke($provider));
		} finally {
			remove_all_filters('aips_wp_ai_client_request_timeout');
			$config->set_option('aips_wp_ai_request_timeout', 90);
		}
	}

	public function test_billing_failure_still_pauses_the_connector_at_once() {
		list($service, , $builder) = $this->make_retrying_service(new WP_Error('billing_not_active', 'Billing is off.'));

		$this->assertSame('billing_not_active', $service->generate_text('First')->get_error_code());
		$this->assertSame('no_connector', $service->generate_text('Second')->get_error_code());
		$this->assertCount(1, $builder->attempted_providers);
	}

	/**
	 * Connector registry entries used by routing tests.
	 *
	 * @return array
	 */
	private function get_routing_test_connectors(): array {
		$connector = static function($name) {
			return array(
				'name'           => $name,
				'type'           => 'ai_provider',
				'authentication' => array('method' => 'none'),
			);
		};

		return array(
			'google'    => $connector('Google'),
			'openai'    => $connector('OpenAI'),
			'anthropic' => $connector('Anthropic'),
		);
	}

    public function test_generate_text_forwards_context_and_instructions_as_system_instruction() {
        global $aips_wp_ai_client_test_builder;

        $builder = new AIPS_Test_WP_AI_Client_Builder();
        $aips_wp_ai_client_test_builder = $builder;

        (new AIPS_WP_AI_Client_Provider())->generate_text('Prompt', array(
            'context'      => 'Voice guidance.',
            'instructions' => 'Output HTML only.',
        ));

        $this->assertSame("Voice guidance.\n\nOutput HTML only.", $builder->captured_system_instruction);
    }

    public function test_generate_text_omits_system_instruction_when_context_absent() {
        global $aips_wp_ai_client_test_builder;

        $builder = new AIPS_Test_WP_AI_Client_Builder();
        $aips_wp_ai_client_test_builder = $builder;

        (new AIPS_WP_AI_Client_Provider())->generate_text('Prompt', array('context' => '   '));

        $this->assertNull($builder->captured_system_instruction);
    }

    public function test_generate_text_forwards_conversation_history_once_in_order() {
        global $aips_wp_ai_client_test_builder;

        if (!class_exists('WordPress\\AiClient\\Messages\\DTO\\UserMessage')) {
            $this->markTestSkipped('WordPress AI Client message DTOs are not available.');
        }

        $builder = new AIPS_Test_WP_AI_Client_Builder();
        $aips_wp_ai_client_test_builder = $builder;

        $conversation = new AIPS_AI_Conversation();
        $conversation->add_exchange('Write the article.', 'The article body.');

        (new AIPS_WP_AI_Client_Provider())->generate_text('Now the title.', array(
            'messages' => $conversation->to_array(),
        ));

        // withHistory() prepends, so it must be called exactly once with the whole
        // transcript rather than once per turn.
        $this->assertSame(1, $builder->with_history_call_count);
        $this->assertCount(2, $builder->captured_history);
        $this->assertTrue($builder->captured_history[0]->getRole()->isUser());
        $this->assertFalse($builder->captured_history[1]->getRole()->isUser());
    }

    public function test_generate_text_skips_history_when_message_dtos_missing() {
        global $aips_wp_ai_client_test_builder;

        if (class_exists('WordPress\\AiClient\\Messages\\DTO\\UserMessage')) {
            $this->markTestSkipped('Message DTOs are present; the missing-DTO path cannot be exercised.');
        }

        $builder = new AIPS_Test_WP_AI_Client_Builder();
        $aips_wp_ai_client_test_builder = $builder;

        $result = (new AIPS_WP_AI_Client_Provider())->generate_text('Now the title.', array(
            'messages' => array(
                array('role' => 'user', 'text' => 'Write the article.'),
                array('role' => 'model', 'text' => 'The article body.'),
            ),
        ));

        $this->assertSame(0, $builder->with_history_call_count);
        $this->assertNotEmpty($result);
        $this->assertFalse((new AIPS_WP_AI_Client_Provider())->supports_conversation());
    }

    public function test_generate_json_forwards_schema_to_as_json_response() {
        global $aips_wp_ai_client_test_builder;

        $schema = array(
            'type'       => 'object',
            'properties' => array('topic' => array('type' => 'string')),
        );

        $builder = new AIPS_Test_WP_AI_Client_Builder();
        $builder->text_response = '{"topic":"Example"}';
        $aips_wp_ai_client_test_builder = $builder;

        $result = (new AIPS_WP_AI_Client_Provider())->generate_json('Prompt', array(
            'json_schema' => $schema,
        ));

        $this->assertSame($schema, $builder->captured_json_schema);
        $this->assertSame(array('topic' => 'Example'), $result);
    }

    public function test_mid_chain_wp_error_throws_exception_with_code_prefix() {
        global $aips_wp_ai_client_test_builder;

        $builder = new AIPS_Test_WP_AI_Client_Builder_Erroring_Chain();
        $aips_wp_ai_client_test_builder = $builder;

        $provider = new AIPS_WP_AI_Client_Provider();

        try {
            $provider->generate_text('Prompt', array('temperature' => 0.5));
            $this->fail('Expected an exception for a mid-chain WP_Error.');
        } catch (Exception $e) {
            $this->assertStringStartsWith('provider_down: ', $e->getMessage());
            $this->assertSame('provider_down', $provider->extract_error_code($e->getMessage()));
        }
    }

    public function test_generate_json_mid_chain_wp_error_throws_not_null() {
        global $aips_wp_ai_client_test_builder;

        $builder = new AIPS_Test_WP_AI_Client_Builder_Erroring_Chain();
        $builder->failing_method = 'as_json_response';
        $aips_wp_ai_client_test_builder = $builder;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('provider_down');

        (new AIPS_WP_AI_Client_Provider())->generate_json('Prompt', array(
            'json_schema' => array('type' => 'object'),
        ));
    }

    public function test_extract_error_code_recovers_prefixed_code() {
        $provider = new AIPS_WP_AI_Client_Provider();

        $this->assertSame('no_connector', $provider->extract_error_code('no_connector: nothing configured'));
    }

    public function test_generate_image_unwraps_file_object_data_uri() {
        global $aips_wp_ai_client_test_builder;

        $data_uri = 'data:image/png;base64,dGVzdA==';
        $builder = new AIPS_Test_WP_AI_Client_Builder();
        $builder->image_response = new AIPS_Test_WP_AI_Client_Image_File($data_uri);
        $aips_wp_ai_client_test_builder = $builder;

        $result = (new AIPS_WP_AI_Client_Provider())->generate_image('Prompt', array());

        $this->assertSame($data_uri, $result);
    }

    public function test_probe_call_passes_empty_string_not_null_to_wp_ai_client_prompt() {
        global $aips_wp_ai_client_test_builder;

        $builder = new AIPS_Test_WP_AI_Client_Builder();
        $aips_wp_ai_client_test_builder = $builder;

        $provider = new AIPS_WP_AI_Client_Provider();
        $provider->supports_text_generation(); // Triggers create_prompt_builder().

        // The test stub captures the argument via set_prompt(). A null would cause
        // a PHP 8 TypeError on any non-nullable string parameter in the real function.
        $this->assertSame('', $builder->prompt, 'Probe must pass empty string, not null.');
    }

    public function test_supports_native_embeddings_requires_a_builder_with_embedding_method() {
        global $aips_wp_ai_client_test_builder;

        $aips_wp_ai_client_test_builder = new AIPS_Test_WP_AI_Client_Builder();
        $provider = new AIPS_WP_AI_Client_Provider();
        $this->assertTrue($provider->supports_native_embeddings());

        $aips_wp_ai_client_test_builder = new WP_Error('no_connector', 'No connector.');
        $provider = new AIPS_WP_AI_Client_Provider();
        $this->assertFalse($provider->supports_native_embeddings());
    }

    public function test_unavailable_null_is_cached_and_not_re_probed_on_subsequent_calls() {
        global $aips_wp_ai_client_test_builder;

        // First probe: builder creation fails → null stored in WeakMap.
        $aips_wp_ai_client_test_builder = new WP_Error('no_connector', 'No connector.');
        $provider = new AIPS_WP_AI_Client_Provider();
        $this->assertFalse($provider->supports_text_generation());

        // Swap to a working builder. Without the offsetExists fix (i.e. using isset),
        // the null would not be seen as a cache hit and the provider would re-probe,
        // find the new builder, and incorrectly return true.
        $aips_wp_ai_client_test_builder = new AIPS_Test_WP_AI_Client_Builder();
        $this->assertFalse($provider->supports_text_generation(), 'Cached null must be honoured; provider must not re-probe.');
    }
}

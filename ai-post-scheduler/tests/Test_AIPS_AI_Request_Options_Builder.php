<?php
/**
 * Request option canonicalization, token budgeting, and submission callback
 * isolation extracted from AIPS_AI_Service into AIPS_AI_Request_Options_Builder.
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

/**
 * @group ai-request-options-builder
 */
class Test_AIPS_AI_Request_Options_Builder extends WP_UnitTestCase {

	/**
	 * Build an AIPS_Config test double with controllable AI and token options.
	 *
	 * @param array $ai_config Config returned by get_ai_config().
	 * @param array $options   Option map returned by get_option().
	 * @return AIPS_Config
	 */
	private function make_config(array $ai_config = array(), array $options = array()): AIPS_Config {
		$ai_defaults = array(
			'model'       => 'gpt-4o-mini',
			'env_id'      => 'env-default',
			'temperature' => 0.7,
		);
		$opt_defaults = array(
			'aips_max_tokens_title'   => 100,
			'aips_max_tokens_excerpt' => 200,
			'aips_max_tokens_content' => 2000,
			'aips_max_tokens_limit'   => 16000,
		);

		return new class(array_merge($ai_defaults, $ai_config), array_merge($opt_defaults, $options)) extends AIPS_Config {
			private $ai_config;
			private $options;

			public function __construct(array $ai_config, array $options) {
				$this->ai_config = $ai_config;
				$this->options   = $options;
			}

			public function get_ai_config() {
				return $this->ai_config;
			}

			public function get_option($key, $default = null) {
				return array_key_exists($key, $this->options) ? $this->options[$key] : $default;
			}
		};
	}

	public function test_prepare_options_applies_config_defaults_and_legacy_aliases() {
		$builder = new AIPS_AI_Request_Options_Builder($this->make_config());

		$params = $builder->prepare_options(array(
			'envId'     => 'legacy-env',
			'maxTokens' => 777,
		), 'Hello');

		$this->assertSame('gpt-4o-mini', $params['model']);
		$this->assertSame('legacy-env', $params['env_id']);
		$this->assertSame(777, $params['max_tokens']);
		$this->assertSame(0.7, $params['temperature']);
		$this->assertArrayNotHasKey('envId', $params);
		$this->assertArrayNotHasKey('maxTokens', $params);
	}

	public function test_prepare_options_prefers_canonical_keys_over_legacy_aliases() {
		$builder = new AIPS_AI_Request_Options_Builder($this->make_config());

		$params = $builder->prepare_options(array(
			'env_id'     => 'modern-env',
			'envId'      => 'legacy-env',
			'max_tokens' => 900,
			'maxTokens'  => 500,
		));

		$this->assertSame('modern-env', $params['env_id']);
		$this->assertSame(900, $params['max_tokens']);
	}

	public function test_prepare_options_forwards_optional_query_keys_and_json_schema() {
		$builder = new AIPS_AI_Request_Options_Builder($this->make_config());
		$schema  = array('type' => 'object');

		$params = $builder->prepare_options(array(
			'context'           => 'site-context',
			'instructions'      => 'Be concise',
			'embeddings_env_id' => 'emb-1',
			'max_results'       => 5,
			'api_key'           => 'sk-test',
			'json_schema'       => $schema,
			'ignored_extra_key' => 'nope',
		));

		$this->assertSame('site-context', $params['context']);
		$this->assertSame('Be concise', $params['instructions']);
		$this->assertSame('emb-1', $params['embeddings_env_id']);
		$this->assertSame(5, $params['max_results']);
		$this->assertSame('sk-test', $params['api_key']);
		$this->assertSame($schema, $params['json_schema']);
		$this->assertArrayNotHasKey('ignored_extra_key', $params);
	}

	public function test_prepare_options_expands_non_empty_conversation_and_skips_empty_one() {
		$builder = new AIPS_AI_Request_Options_Builder($this->make_config());

		$empty_conv = new AIPS_AI_Conversation();
		$params_empty = $builder->prepare_options(array('conversation' => $empty_conv));
		$this->assertArrayNotHasKey('messages', $params_empty);

		$conv = new AIPS_AI_Conversation();
		$conv->add_user('Write an intro');
		$conv->add_model('Here is the intro');
		$params_full = $builder->prepare_options(array('conversation' => $conv));
		$this->assertArrayHasKey('messages', $params_full);
		$this->assertSame($conv->to_array(), $params_full['messages']);
	}

	public function test_calculate_max_tokens_uses_short_form_minimum_for_title_slug_and_excerpt() {
		$builder = new AIPS_AI_Request_Options_Builder($this->make_config());

		$this->assertSame(
			AIPS_AI_Request_Options_Builder::SHORT_FORM_MIN_TOKENS,
			$builder->calculate_max_tokens('Prompt', 'title')
		);
		$this->assertSame(
			AIPS_AI_Request_Options_Builder::SHORT_FORM_MIN_TOKENS,
			$builder->calculate_max_tokens('Prompt', 'slug')
		);
		$this->assertSame(
			AIPS_AI_Request_Options_Builder::SHORT_FORM_MIN_TOKENS,
			$builder->calculate_max_tokens('Prompt', 'excerpt')
		);
	}

	public function test_calculate_max_tokens_scales_content_and_custom_integer_and_clamps_zero() {
		$builder = new AIPS_AI_Request_Options_Builder($this->make_config(array(), array(
			'aips_max_tokens_content' => 0,
		)));

		// Zero content setting is clamped to 1 output token before budget calculation (+25% rounded => 2).
		$this->assertGreaterThanOrEqual(1, $builder->calculate_max_tokens('Prompt', 'content'));

		// Custom integer output token count (e.g., 4000 * 1.25 = 5000).
		$this->assertSame(5000, $builder->calculate_max_tokens('Prompt', 4000));
	}

	public function test_post_generation_uses_the_injected_ceiling_for_calculated_and_explicit_budgets() {
		$builder = new AIPS_AI_Request_Options_Builder($this->make_config(array(), array(
			'aips_max_tokens_limit' => 96,
		)));

		$title = $builder->prepare_options(array('request_type' => 'title', 'temperature' => 0.0));
		$this->assertSame(96, $title['max_tokens']);
		$this->assertSame(0.0, $title['temperature']);
		$this->assertTrue($title['post_generation']);
		$this->assertArrayNotHasKey('request_type', $title);

		$metadata = $builder->prepare_options(array('request_type' => 'post_metadata', 'max_tokens' => 1200));
		$this->assertSame(96, $metadata['max_tokens']);
		$this->assertTrue($metadata['post_generation']);

		$recovery = $builder->prepare_options(array('request_type' => 'post_image_prompt_recovery', 'maxTokens' => 400));
		$this->assertSame(96, $recovery['max_tokens']);
		$this->assertTrue($recovery['post_generation']);

		$other = $builder->prepare_options(array('request_type' => 'planner_topics', 'max_tokens' => 1200));
		$this->assertSame(1200, $other['max_tokens']);
		$this->assertArrayNotHasKey('post_generation', $other);
	}

	public function test_zero_site_ceiling_preserves_post_budgets_and_variant_defaults() {
		$builder = new AIPS_AI_Request_Options_Builder($this->make_config(array(), array(
			'aips_max_tokens_content' => 20000,
			'aips_max_tokens_limit'   => 0,
		)));

		$body = $builder->prepare_options(array('request_type' => 'content'));
		$this->assertSame(25000, $body['max_tokens']);
		$this->assertTrue($body['post_generation']);

		$variants = $builder->prepare_options(array('request_type' => 'excerpt_variants'));
		$this->assertSame(25000, $variants['max_tokens']);
		$this->assertTrue($variants['post_generation']);

		$metadata = $builder->prepare_options(array('request_type' => 'post_metadata', 'max_tokens' => 20000));
		$this->assertSame(20000, $metadata['max_tokens']);
		$this->assertTrue($metadata['post_generation']);
	}

	public function test_take_submission_callback_strips_key_and_invokes_once() {
		$builder = new AIPS_AI_Request_Options_Builder($this->make_config());
		$calls   = 0;
		$options = array(
			'model'               => 'gpt-4o',
			'_aips_on_submission' => function () use (&$calls) {
				$calls++;
			},
		);

		$cb = $builder->take_submission_callback($options);

		$this->assertArrayNotHasKey('_aips_on_submission', $options);
		$this->assertSame(0, $calls);

		$cb();
		$cb();

		$this->assertSame(1, $calls);
	}

	public function test_ai_service_uses_injected_options_builder() {
		$config = $this->make_config();
		$custom_builder = new class($config) extends AIPS_AI_Request_Options_Builder {
			public $prepared_calls = 0;

			public function prepare_options($options, $prompt = '') {
				$this->prepared_calls++;
				$params = parent::prepare_options($options, $prompt);
				$params['model'] = 'injected-builder-model';
				return $params;
			}
		};

		$provider = new class implements AIPS_AI_Provider_Interface {
			public $last_params = array();
			public function get_id(): string { return 'stub'; }
			public function get_label(): string { return 'Stub'; }
			public function is_available(): bool { return true; }
			public function get_unavailable_reason(): string { return ''; }
			public function generate_text(string $prompt, array $params): string {
				$this->last_params = $params;
				return 'ok';
			}
			public function generate_json(?string $prompt, array $params): ?array { return array('ok' => true); }
			public function generate_image(string $prompt, array $params): string { return ''; }
			public function generate_embedding(string $text, array $params): array { return array(); }
			public function supports_native_json(): bool { return true; }
			public function supports_embeddings(): bool { return false; }
			public function supports_conversation(): bool { return true; }
			public function extract_error_code(string $message): string { return ''; }
		};

		$service = new AIPS_AI_Service(null, $config, null, $provider, null, $custom_builder);
		$result  = $service->generate_text('Hello');

		$this->assertSame('ok', $result);
		$this->assertSame(1, $custom_builder->prepared_calls);
		$this->assertSame('injected-builder-model', $provider->last_params['model']);
	}

	public function test_prepare_options_omits_default_model_for_wp_ai_client_but_keeps_it_for_other_providers() {
		$meow_builder = new AIPS_AI_Request_Options_Builder($this->make_config(array(
			'provider' => 'meow',
			'model'    => 'gpt-4o-mini',
		)));
		$meow_params = $meow_builder->prepare_options(array(), 'Hello');
		$this->assertSame('gpt-4o-mini', $meow_params['model']);

		$wp_ai_builder = new AIPS_AI_Request_Options_Builder($this->make_config(array(
			'provider' => 'wp_ai_client',
			'model'    => 'gpt-4o-mini',
		)));
		$wp_ai_params = $wp_ai_builder->prepare_options(array(), 'Hello');
		$this->assertArrayNotHasKey('model', $wp_ai_params);

		$wp_ai_explicit = $wp_ai_builder->prepare_options(array('model' => 'claude-sonnet-4-20250514'), 'Hello');
		$this->assertSame('claude-sonnet-4-20250514', $wp_ai_explicit['model']);
	}
}

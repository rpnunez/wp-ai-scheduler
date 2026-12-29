<?php
/**
 * Tests for AIPS_Meow_AI_Provider.
 *
 * Covers availability gating, parameter translation (canonical → Meow-native),
 * generate_text/json/image delegation, and error-code extraction. Every test
 * uses the $GLOBALS['mwai'] injection pattern already established in this suite
 * (see Test_AIPS_AI_Service.php / Test_AIPS_AI_Conversation.php).
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

class Test_AIPS_Meow_AI_Provider extends WP_UnitTestCase {

	private $original_mwai;
	private $original_mwai_core;

	public function setUp(): void {
		parent::setUp();
		global $mwai, $mwai_core;
		$this->original_mwai      = $mwai;
		$this->original_mwai_core = $mwai_core;
		AIPS_AI_Provider_Factory::reset_cache();
	}

	public function tearDown(): void {
		global $mwai, $mwai_core;
		$mwai      = $this->original_mwai;
		$mwai_core = $this->original_mwai_core;
		AIPS_AI_Provider_Factory::reset_cache();
		parent::tearDown();
	}

	// -------------------------------------------------------------------------
	// Availability
	// -------------------------------------------------------------------------

	public function test_is_available_returns_true_when_mwai_is_set() {
		global $mwai;
		$mwai = new AIPS_Test_Meow_Engine_Stub();

		$this->assertTrue( ( new AIPS_Meow_AI_Provider() )->is_available() );
	}

	public function test_is_available_returns_false_when_mwai_is_null() {
		global $mwai;
		$mwai = null;

		$provider = new AIPS_Meow_AI_Provider();
		$this->assertFalse( $provider->is_available() );
	}

	public function test_get_unavailable_reason_is_non_empty_when_mwai_absent() {
		global $mwai;
		$mwai = null;

		$this->assertNotEmpty( ( new AIPS_Meow_AI_Provider() )->get_unavailable_reason() );
	}

	// -------------------------------------------------------------------------
	// Parameter mapping (canonical → Meow-native)
	// -------------------------------------------------------------------------

	public function test_map_params_translates_canonical_keys_to_meow_native() {
		$provider   = new AIPS_Meow_AI_Provider();
		$reflection = new ReflectionMethod( $provider, 'map_params' );
		$reflection->setAccessible( true );

		$native = $reflection->invoke( $provider, array(
			'model'        => 'gpt-4',
			'env_id'       => 'env-123',
			'max_tokens'   => 2000,
			'temperature'  => 0.7,
			'context'      => 'Voice style.',
			'instructions' => 'Output HTML.',
		) );

		$this->assertSame( 'gpt-4',        $native['model'] );
		$this->assertSame( 'env-123',      $native['envId'] );     // canonical env_id → envId
		$this->assertSame( 2000,           $native['maxTokens'] ); // canonical max_tokens → maxTokens
		$this->assertSame( 0.7,            $native['temperature'] );
		$this->assertSame( 'Voice style.', $native['context'] );
		$this->assertSame( 'Output HTML.', $native['instructions'] );

		// Canonical keys must not leak through alongside the native names.
		$this->assertArrayNotHasKey( 'env_id',    $native );
		$this->assertArrayNotHasKey( 'max_tokens', $native );
	}

	public function test_map_params_tolerates_legacy_camel_case_env_id() {
		$provider   = new AIPS_Meow_AI_Provider();
		$reflection = new ReflectionMethod( $provider, 'map_params' );
		$reflection->setAccessible( true );

		$native = $reflection->invoke( $provider, array( 'envId' => 'env-legacy' ) );

		$this->assertSame( 'env-legacy', $native['envId'] );
		// The key must appear exactly once (not duplicated under env_id as well).
		$env_keys = array_filter( array_keys( $native ), fn( $k ) => stripos( $k, 'env' ) !== false );
		$this->assertCount( 1, $env_keys );
	}

	public function test_map_params_canonical_env_id_takes_priority_over_legacy_envId() {
		$provider   = new AIPS_Meow_AI_Provider();
		$reflection = new ReflectionMethod( $provider, 'map_params' );
		$reflection->setAccessible( true );

		$native = $reflection->invoke( $provider, array(
			'env_id' => 'canonical',
			'envId'  => 'legacy',
		) );

		$this->assertSame( 'canonical', $native['envId'] );
	}

	public function test_map_params_translates_model_role_to_assistant_for_meow() {
		$provider   = new AIPS_Meow_AI_Provider();
		$reflection = new ReflectionMethod( $provider, 'map_params' );
		$reflection->setAccessible( true );

		$native = $reflection->invoke( $provider, array(
			'messages' => array(
				array( 'role' => AIPS_AI_Conversation::ROLE_USER,  'text' => 'Write an article.' ),
				array( 'role' => AIPS_AI_Conversation::ROLE_MODEL, 'text' => 'The article body.' ),
			),
		) );

		$this->assertArrayHasKey( 'messages', $native );
		$this->assertSame( 'user',      $native['messages'][0]['role'] );
		$this->assertSame( 'assistant', $native['messages'][1]['role'] );
		$this->assertSame( 'Write an article.', $native['messages'][0]['content'] );
		$this->assertSame( 'The article body.', $native['messages'][1]['content'] );
	}

	// -------------------------------------------------------------------------
	// generate_text
	// -------------------------------------------------------------------------

	public function test_generate_text_delegates_to_simple_text_query_with_mapped_params() {
		global $mwai;
		$stub = new AIPS_Test_Meow_Engine_Stub();
		$mwai = $stub;

		$result = ( new AIPS_Meow_AI_Provider() )->generate_text( 'Write something.', array(
			'model'      => 'gpt-4',
			'max_tokens' => 1000,
			'temperature' => 0.5,
		) );

		$this->assertSame( 'The generated text.', $result );
		$this->assertSame( 'Write something.', $stub->last_text_prompt );
		$this->assertSame( 'gpt-4', $stub->last_text_params['model'] );
		$this->assertSame( 1000,    $stub->last_text_params['maxTokens'] );
		$this->assertSame( 0.5,     $stub->last_text_params['temperature'] );
	}

	// -------------------------------------------------------------------------
	// generate_json
	// -------------------------------------------------------------------------

	public function test_generate_json_returns_null_when_simple_json_query_unavailable() {
		global $mwai;
		// Stub without simpleJsonQuery to simulate a Meow version that lacks the method.
		$mwai = new class {
			public function simpleTextQuery( $prompt, $params = array() ) {
				return '{}';
			}
		};

		$result = ( new AIPS_Meow_AI_Provider() )->generate_json( 'Return JSON.', array() );
		$this->assertNull( $result, 'Provider must signal text-based fallback by returning null.' );
	}

	public function test_generate_json_returns_null_for_schema_meow_cannot_enforce() {
		global $mwai;
		$mwai = new AIPS_Test_Meow_Engine_Stub();
		$provider = new AIPS_Meow_AI_Provider();

		$this->assertNull($provider->generate_json('Metadata prompt.', array(
			'json_schema'     => array('type' => 'object'),
			'post_generation' => true,
		)));
		$this->assertSame(0, $mwai->json_call_count);
		$this->assertFalse($provider->get_last_request_metadata()['submitted']);
	}

	public function test_generate_json_passes_options_in_meows_fourth_argument() {
		global $mwai;
		$mwai = new AIPS_Test_Meow_Engine_Stub();
		$provider = new AIPS_Meow_AI_Provider();

		$result = $provider->generate_json('Return JSON.', array(
			'model'       => 'gpt-4',
			'env_id'      => 'env-123',
			'max_tokens'  => 2000,
			'temperature' => 0.0,
		));

		$this->assertSame(array('ok' => true), $result);
		$this->assertSame(1, $mwai->json_call_count);
		$this->assertSame(array(
			'model'       => 'gpt-4',
			'envId'       => 'env-123',
			'maxTokens'   => 2000,
			'temperature' => 0.0,
		), $mwai->last_json_params);
		$this->assertTrue($provider->get_last_request_metadata()['submitted']);
	}

	public function test_generate_json_leaves_unspecified_meow_routing_defaults_to_helper() {
		global $mwai;
		$mwai = new AIPS_Test_Meow_Engine_Stub();

		(new AIPS_Meow_AI_Provider())->generate_json('Return JSON.', array('max_tokens' => 1200));

		$this->assertSame(array('maxTokens' => 1200), $mwai->last_json_params);
	}

	public function test_fallback_text_helper_preserves_context_as_instructions() {
		global $mwai, $mwai_core;
		$mwai = new AIPS_Test_Meow_Engine_Stub();
		$mwai_core = null;

		(new AIPS_Meow_AI_Provider())->generate_text('Article prompt.', array(
			'context'      => 'Formatting guidance.',
			'instructions' => 'Use headings.',
		));

		$this->assertSame("Formatting guidance.\n\nUse headings.", $mwai->last_text_params['instructions']);
		$this->assertArrayNotHasKey('context', $mwai->last_text_params);
	}

	public function test_text_object_delivers_context_and_captures_resolved_reply() {
		global $mwai, $mwai_core;
		$mwai = new AIPS_Test_Meow_Engine_Stub();
		$mwai_core = new AIPS_Test_Meow_Core_Stub();
		$provider = new AIPS_Meow_AI_Provider();

		$this->assertSame('Generated article.', $provider->generate_text('Article prompt.', array(
			'context'         => 'Formatting guidance.',
			'instructions'    => 'Use headings.',
			'max_tokens'      => 2000,
			'temperature'     => 0.0,
			'post_generation' => true,
		)));

		$this->assertNull($mwai->last_text_prompt);
		$this->assertSame('Formatting guidance.', $mwai_core->last_query->context);
		$this->assertSame('Use headings.', $mwai_core->last_query->instructions);
		$this->assertSame(0.0, $mwai_core->last_query->temperature);
		$this->assertSame('meow_openai_responses', $provider->get_last_request_metadata()['route']);
		$this->assertSame('gpt-4o', $provider->get_last_request_metadata()['model']);
		$this->assertSame(array('input_tokens' => 20, 'output_tokens' => 10, 'total_tokens' => 30),
			$provider->get_last_request_metadata()['usage']);
	}

	public function test_text_object_omits_unknown_temperature_and_rejects_confirmed_truncation() {
		global $mwai, $mwai_core;
		$mwai = new AIPS_Test_Meow_Engine_Stub();
		$mwai_core = new AIPS_Test_Meow_Core_Stub();
		$mwai_core->truncate = true;
		$provider = new AIPS_Meow_AI_Provider();

		try {
			$provider->generate_text('Article prompt.', array(
				'model'           => 'gpt-6-astra',
				'env_id'          => 'env-openai',
				'temperature'     => 0.7,
				'post_generation' => true,
			));
			$this->fail('A truncated reply must not be returned as the article.');
		} catch (Exception $e) {
			$this->assertSame('output_token_limit_reached', $provider->extract_error_code($e->getMessage()));
		}

		$this->assertNull($mwai_core->last_query->temperature);
		$this->assertSame('unsupported_or_unverified', $provider->get_last_request_metadata()['omitted_options']['temperature']);
		$this->assertSame('length', $provider->get_last_request_metadata()['finish_reason']);
	}

	public function test_native_json_truncation_takes_precedence_over_parse_failure() {
		global $mwai, $mwai_core;
		$mwai = new AIPS_Test_Meow_Engine_Stub();
		$mwai->emulate_json_query = true;
		$mwai_core = new AIPS_Test_Meow_Core_Stub();
		$mwai_core->truncate = true;
		$provider = new AIPS_Meow_AI_Provider();
		$existing_query_hooks = has_filter('mwai_ai_query');
		$existing_reply_hooks = has_filter('mwai_ai_reply');

		try {
			$provider->generate_json('Metadata prompt.', array(
				'env_id'          => 'env-openai',
				'model'           => 'gpt-4o',
				'max_tokens'      => 16,
				'post_generation' => true,
			));
			$this->fail('Truncated JSON must use the token-limit error.');
		} catch (Exception $e) {
			$this->assertSame('output_token_limit_reached', $provider->extract_error_code($e->getMessage()));
		}

		$this->assertSame('length', $provider->get_last_request_metadata()['finish_reason']);
		$this->assertSame($existing_query_hooks, has_filter('mwai_ai_query'));
		$this->assertSame($existing_reply_hooks, has_filter('mwai_ai_reply'));
	}

	public function test_current_json_helper_can_carry_history_with_no_schema() {
		global $mwai;
		$mwai = new AIPS_Test_Meow_Engine_Stub();

		$result = (new AIPS_Meow_AI_Provider())->generate_json('Return JSON.', array(
			'messages'        => array(array('role' => 'model', 'text' => 'Article body.')),
			'post_generation' => true,
		));

		$this->assertSame(array('ok' => true), $result);
		$this->assertSame(array(array('role' => 'assistant', 'content' => 'Article body.')), $mwai->last_json_params['messages']);
	}

	// -------------------------------------------------------------------------
	// generate_image
	// -------------------------------------------------------------------------

	public function test_generate_image_returns_string_url() {
		global $mwai;
		$stub                 = new AIPS_Test_Meow_Engine_Stub();
		$stub->image_response = 'https://example.com/image.png';
		$mwai                 = $stub;

		$result = ( new AIPS_Meow_AI_Provider() )->generate_image( 'A photo of a garden.', array() );

		$this->assertSame( 'https://example.com/image.png', $result );
	}

	public function test_generate_image_unwraps_single_element_array_to_url() {
		global $mwai;
		$stub                 = new AIPS_Test_Meow_Engine_Stub();
		$stub->image_response = array( 'https://example.com/image.png' );
		$mwai                 = $stub;

		$result = ( new AIPS_Meow_AI_Provider() )->generate_image( 'A photo.', array() );

		$this->assertSame( 'https://example.com/image.png', $result );
	}

	public function test_generate_image_throws_on_empty_array_response() {
		global $mwai;
		$stub                 = new AIPS_Test_Meow_Engine_Stub();
		$stub->image_response = array();
		$mwai                 = $stub;

		$this->expectException( Exception::class );

		( new AIPS_Meow_AI_Provider() )->generate_image( 'A photo.', array() );
	}

	// -------------------------------------------------------------------------
	// Capability flags
	// -------------------------------------------------------------------------

	public function test_supports_conversation_returns_true_when_mwai_available() {
		global $mwai;
		$mwai = new AIPS_Test_Meow_Engine_Stub();

		$this->assertTrue( ( new AIPS_Meow_AI_Provider() )->supports_conversation() );
	}

	public function test_supports_conversation_returns_false_when_mwai_absent() {
		global $mwai;
		$mwai = null;

		$this->assertFalse( ( new AIPS_Meow_AI_Provider() )->supports_conversation() );
	}

	public function test_supports_embeddings_requires_query_embed_class_and_mwai_core() {
		global $mwai_core;
		$original = $mwai_core;

		$mwai_core = null;
		$this->assertFalse( ( new AIPS_Meow_AI_Provider() )->supports_embeddings() );

		$mwai_core = $original;
	}

	public function test_supports_native_json_requires_simple_json_query_method() {
		global $mwai;

		$mwai = new AIPS_Test_Meow_Engine_Stub(); // has simpleJsonQuery
		$this->assertTrue( ( new AIPS_Meow_AI_Provider() )->supports_native_json() );

		$mwai = new class {
			public function simpleTextQuery( $prompt, $params = array() ) {
				return '';
			}
		};
		$this->assertFalse( ( new AIPS_Meow_AI_Provider() )->supports_native_json() );
	}

	// -------------------------------------------------------------------------
	// Error-code extraction
	// -------------------------------------------------------------------------

	public function test_extract_error_code_delegates_to_resilience_service() {
		$provider = new AIPS_Meow_AI_Provider();

		// Known patterns must match what the resilience service classifies.
		$this->assertSame(
			AIPS_Resilience_Service::extract_error_code_from_message( 'rate limit exceeded' ),
			$provider->extract_error_code( 'rate limit exceeded' )
		);

		// Unrecognised messages must produce an empty string (not a fabricated code).
		$this->assertSame(
			AIPS_Resilience_Service::extract_error_code_from_message( 'some completely unknown error text' ),
			$provider->extract_error_code( 'some completely unknown error text' )
		);
	}

	public function test_capture_reply_uses_json_defaults_for_empty_query_route() {
		$stub = new AIPS_Test_Meow_Engine_Stub();
		$stub->emulate_json_query = true;
		$GLOBALS['mwai'] = $stub;
		$GLOBALS['mwai_core'] = new class extends AIPS_Test_Meow_Core_Stub {
			public function get_option($key) {
				return array(
					'ai_default_env'        => 'env-anthropic',
					'ai_default_model'      => 'claude-sonnet',
					'ai_json_default_env'   => 'env-openai',
					'ai_json_default_model' => 'gpt-4o',
				)[$key] ?? null;
			}
			public function get_ai_env($id) {
				if ($id === 'env-anthropic') {
					return array('type' => 'anthropic', 'models' => array());
				}
				return parent::get_ai_env($id);
			}
			public function validate_env_model($query): void {}
		};
		add_filter('mwai_ai_query', function ($query) {
			$query->envId = '';
			$query->model = '';
			return $query;
		});
		add_filter('mwai_ai_reply', function ($reply, $query) {
			$reply->truncated = true;
			return $reply;
		}, 10, 2);

		$provider = new AIPS_Meow_AI_Provider();

		try {
			$provider->generate_json('Return JSON', array('post_generation' => true));
			$this->fail('Expected output_token_limit_reached exception.');
		} catch (Exception $e) {
			$this->assertStringStartsWith('output_token_limit_reached:', $e->getMessage());
			$metadata = $provider->get_last_request_metadata();
			$this->assertSame('meow_openai_responses', $metadata['route']);
			$this->assertSame('gpt-4o', $metadata['model']);
			$this->assertSame('length', $metadata['finish_reason']);
		} finally {
			remove_all_filters('mwai_ai_query');
			remove_all_filters('mwai_ai_reply');
		}
	}

	public function test_generate_text_ignores_whitespace_only_context() {
		$stub = new AIPS_Test_Meow_Engine_Stub();
		$core = new AIPS_Test_Meow_Core_Stub();
		$GLOBALS['mwai'] = $stub;
		$GLOBALS['mwai_core'] = $core;

		$provider = new AIPS_Meow_AI_Provider();
		$provider->generate_text('Hello', array('context' => '   '));

		$this->assertNull($core->last_query->context);
	}

	public function test_post_generation_allows_temperature_for_azure_openai_models() {
		$stub = new AIPS_Test_Meow_Engine_Stub();
		$core = new class extends AIPS_Test_Meow_Core_Stub {
			public function get_option($key) {
				return array(
					'ai_default_env'   => 'env-azure',
					'ai_default_model' => 'gpt-4o',
				)[$key] ?? null;
			}
			public function get_ai_env($id) {
				if ($id !== 'env-azure') {
					return null;
				}
				return array(
					'type'   => 'azure',
					'models' => array(
						array('model' => 'gpt-4o', 'tags' => array('responses'), 'maxCompletionTokens' => 16384),
					),
				);
			}
		};
		$GLOBALS['mwai'] = $stub;
		$GLOBALS['mwai_core'] = $core;

		$provider = new AIPS_Meow_AI_Provider();
		$provider->generate_text('Hello', array(
			'post_generation' => true,
			'temperature'     => 0.6,
			'max_tokens'      => 100,
		));

		$metadata = $provider->get_last_request_metadata();
		$this->assertSame('meow_azure_responses', $metadata['route']);
		$this->assertSame(0.6, $metadata['temperature']);
		$this->assertSame(array(), $metadata['omitted_options']);
	}
}

// -----------------------------------------------------------------------------
// Test stubs
// -----------------------------------------------------------------------------

/**
 * Minimal Meow AI Engine stand-in that captures call arguments for assertion.
 */
class AIPS_Test_Meow_Engine_Stub {

	public $last_text_prompt  = null;
	public $last_text_params  = array();
	public $text_response     = 'The generated text.';

	public $json_call_count   = 0;
	public $last_json_prompt  = null;
	public $last_json_params  = array();
	public $json_response     = array( 'ok' => true );
	public bool $emulate_json_query = false;

	/** @var string|array */
	public $image_response = 'https://example.com/image.png';

	public function simpleTextQuery( $prompt, $params = array() ) {
		$this->last_text_prompt = $prompt;
		$this->last_text_params = $params;
		return $this->text_response;
	}

	public function simpleJsonQuery( $prompt, $url = null, $path = null, $params = array() ) {
		if ($url !== null || $path !== null) {
			throw new Exception('Meow JSON only accepts options in argument four.');
		}

		$this->json_call_count++;
		$this->last_json_prompt = $prompt;
		$this->last_json_params = $params;

		if ($this->emulate_json_query) {
			global $mwai_core;
			$query = new Meow_MWAI_Query_Text($prompt . "\nYour reply must be a formatted JSON.");
			$query->inject_params($params);
			$query = apply_filters('mwai_ai_query', $query);
			$reply = apply_filters('mwai_ai_reply', $mwai_core->run_query($query), $query);
			if ($reply->truncated) {
				throw new Exception('The result is not a valid JSON.');
			}
		}

		return $this->json_response;
	}

	public function simpleImageQuery( $prompt, $params = array() ) {
		return $this->image_response;
	}
}


/** Minimal typed text query matching the PHP API used by the adapter. */
if (!class_exists('Meow_MWAI_Query_Text', false)) {
	eval(<<<'PHP'
	class Meow_MWAI_Query_Text {
		public $envId = '';
		public $model = null;
		public $maxTokens = null;
		public $temperature = null;
		public $context = null;
		public $instructions = null;
		public $messages = array();

		public function __construct(public string $message = '') {}

		public function inject_params(array $params): void {
			foreach (array('envId', 'model', 'maxTokens', 'temperature', 'instructions', 'messages') as $key) {
				if (isset($params[$key])) {
					$this->$key = $params[$key];
				}
			}
		}

		public function set_context(string $context): void {
			$this->context = $context;
		}

		public function set_env_id(string $env_id): void {
			$this->envId = $env_id;
		}

		public function set_model(string $model): void {
			$this->model = $model;
		}

		public function set_messages(array $messages): void {
			$this->messages = $messages;
		}
	}
PHP
	);
}

/** Local model resolution and predictable reply, without a remote call. */
class AIPS_Test_Meow_Core_Stub {
	public $last_query;
	public bool $truncate = false;

	public function get_option($key) {
		return array(
			'ai_default_env'   => 'env-openai',
			'ai_default_model' => 'gpt-4o',
		)[$key] ?? null;
	}

	public function get_ai_env($id) {
		if ($id !== 'env-openai') {
			return null;
		}

		return array(
			'type'   => 'openai',
			'models' => array(
				array('model' => 'gpt-4o', 'tags' => array('responses'), 'maxCompletionTokens' => 16384),
				array('model' => 'gpt-6-astra', 'tags' => array('responses', 'no-temperature', 'reasoning')),
			),
		);
	}

	public function validate_env_model($query): void {
		$query->envId = $query->envId ?: $this->get_option('ai_default_env');
		$query->model = $query->model ?: $this->get_option('ai_default_model');
	}

	public function run_query($query) {
		$this->validate_env_model($query);
		$this->last_query = $query;

		return (object) array(
			'result'    => 'Generated article.',
			'model'     => $query->model,
			'query'     => $query,
			'truncated' => $this->truncate,
			'usage'     => array('prompt_tokens' => 20, 'completion_tokens' => 10, 'total_tokens' => 30, 'accuracy' => 'tokens'),
		);
	}
}

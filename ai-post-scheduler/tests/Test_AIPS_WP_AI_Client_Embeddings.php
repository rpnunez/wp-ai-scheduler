<?php
/**
 * Tests for native WordPress AI Client embeddings in AIPS_WP_AI_Client_Provider.
 *
 * Embeddings must go through wp_ai_client_embedding() on a connector that
 * supports the configured model, and only fall back to Meow Apps AI Engine when
 * no connector can serve the model natively. See issue #2493.
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

/**
 * Meow core stub that records embedding queries.
 */
class AIPS_Test_Embeddings_Meow_Core {
	public $queries = array();
	public function run_query($query) {
		$this->queries[] = $query;
		return (object) array('result' => array(9.0, 9.0));
	}
}

/**
 * Embedding DTO stub matching WordPress\AiClient\Results\DTO\Embedding::getValues().
 */
class AIPS_Test_Embedding_Result {
	private $values;
	public function __construct(array $values) {
		$this->values = $values;
	}
	public function getValues(): array {
		return $this->values;
	}
}

/**
 * Embedding builder stub matching WP_AI_Client_Embedding_Builder's fluent API.
 */
class AIPS_Test_WP_AI_Embedding_Builder {
	/** @var array<string,string[]> Models each provider supports. */
	public static $supported = array();
	/** @var array<string,mixed> Result (vector or WP_Error) per provider. */
	public static $results = array();
	/** @var array Log of generate calls: array(provider, model, dimensions, text). */
	public static $calls = array();
	/** @var int Number of is_supported() calls. */
	public static $support_checks = 0;

	public $text;
	public $provider;
	public $model;
	public $dimensions = 0;

	public function __construct($text) {
		$this->text = $text;
	}

	public function using_provider_model($provider, $model) {
		$this->provider = $provider;
		$this->model    = $model;
		return $this;
	}

	public function using_dimensions($dimensions) {
		$this->dimensions = (int) $dimensions;
		return $this;
	}

	public function is_supported() {
		self::$support_checks++;
		return in_array($this->model, isset(self::$supported[$this->provider]) ? self::$supported[$this->provider] : array(), true);
	}

	public function generate_embedding() {
		self::$calls[] = array($this->provider, $this->model, $this->dimensions, $this->text);
		$result = isset(self::$results[$this->provider]) ? self::$results[$this->provider] : array(0.1, 0.2, 0.3);
		return is_array($result) ? new AIPS_Test_Embedding_Result($result) : $result;
	}
}

class Test_AIPS_WP_AI_Client_Embeddings extends WP_UnitTestCase {

	/** @var array|null Connector definitions returned to the provider. */
	private $connectors;

	public function setUp(): void {
		global $mwai, $mwai_core;
		parent::setUp();

		$mwai      = null;
		$mwai_core = null;

		AIPS_Test_WP_AI_Embedding_Builder::$supported      = array();
		AIPS_Test_WP_AI_Embedding_Builder::$results        = array();
		AIPS_Test_WP_AI_Embedding_Builder::$calls          = array();
		AIPS_Test_WP_AI_Embedding_Builder::$support_checks = 0;

		$connector = static function($name) {
			return array('name' => $name, 'type' => 'ai_provider', 'authentication' => array('method' => 'none'));
		};
		$this->connectors = array('google' => $connector('Google'), 'openai' => $connector('OpenAI'));

		add_filter('aips_wp_ai_client_connectors', array($this, 'filter_connectors'));
		add_filter('aips_wp_ai_client_embedding_builder', array($this, 'filter_embedding_builder'), 10, 2);

		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_mode', 'all');
		$config->set_option('aips_wp_ai_connector_ids', array());
		$config->set_option('aips_wp_ai_connector_failover', true);
		foreach (array('google', 'openai') as $id) {
			delete_transient('aips_wp_ai_health_' . md5($id));
		}
	}

	public function tearDown(): void {
		global $mwai, $mwai_core;
		$mwai      = null;
		$mwai_core = null;
		remove_filter('aips_wp_ai_client_connectors', array($this, 'filter_connectors'));
		remove_filter('aips_wp_ai_client_embedding_builder', array($this, 'filter_embedding_builder'), 10);
		foreach (array('google', 'openai') as $id) {
			delete_transient('aips_wp_ai_health_' . md5($id));
		}
		parent::tearDown();
	}

	public function filter_connectors($connectors) {
		return $this->connectors;
	}

	public function filter_embedding_builder($builder, $text) {
		return new AIPS_Test_WP_AI_Embedding_Builder($text);
	}

	private function enable_meow() {
		global $mwai, $mwai_core;
		if (!class_exists('Meow_MWAI_Query_Embed', false)) {
			// Minimal AI Engine query stub, declared at runtime so Composer's dev
			// classmap never maps the real AI Engine class name to this test file.
			eval('class Meow_MWAI_Query_Embed { public $text; public $model; public function __construct($text) { $this->text = $text; } public function set_model($model) { $this->model = $model; } }');
		}
		$mwai      = new stdClass();
		$mwai_core = new AIPS_Test_Embeddings_Meow_Core();
		return $mwai_core;
	}

	public function test_native_embedding_is_used_and_meow_is_not_called() {
		$core = $this->enable_meow();
		AIPS_Test_WP_AI_Embedding_Builder::$supported = array('google' => array('gemini-embedding-t1'));

		$vector = (new AIPS_WP_AI_Client_Provider())->generate_embedding('Hello world', array('model' => 'gemini-embedding-t1', 'dimensions' => 768));

		$this->assertSame(array(0.1, 0.2, 0.3), $vector);
		$this->assertSame(array(array('google', 'gemini-embedding-t1', 768, 'Hello world')), AIPS_Test_WP_AI_Embedding_Builder::$calls, 'The actual input text must reach the embeddings builder.');
		$this->assertSame(array(), $core->queries, 'AI Engine must not be called when a connector serves the model.');
	}

	public function test_skips_connectors_that_do_not_support_the_model() {
		AIPS_Test_WP_AI_Embedding_Builder::$supported = array('openai' => array('text-embedding-t2'));

		(new AIPS_WP_AI_Client_Provider())->generate_embedding('x', array('model' => 'text-embedding-t2'));

		$this->assertSame('openai', AIPS_Test_WP_AI_Embedding_Builder::$calls[0][0]);
	}

	public function test_falls_back_to_meow_when_no_connector_supports_the_model() {
		$core = $this->enable_meow();
		AIPS_Test_WP_AI_Embedding_Builder::$supported = array('google' => array('gemini-embedding-t3'));

		$vector = (new AIPS_WP_AI_Client_Provider())->generate_embedding('x', array('model' => 'text-embedding-3-small-t3'));

		$this->assertSame(array(9.0, 9.0), $vector);
		$this->assertCount(1, $core->queries);
		$this->assertSame(array(), AIPS_Test_WP_AI_Embedding_Builder::$calls);
	}

	public function test_native_failure_is_thrown_not_routed_to_meow() {
		$core = $this->enable_meow();
		AIPS_Test_WP_AI_Embedding_Builder::$supported = array('google' => array('gemini-embedding-t4'));
		AIPS_Test_WP_AI_Embedding_Builder::$results   = array('google' => new WP_Error('rate_limit_exceeded', 'Too many requests'));

		try {
			(new AIPS_WP_AI_Client_Provider())->generate_embedding('x', array('model' => 'gemini-embedding-t4'));
			$this->fail('Expected the connector error to be thrown.');
		} catch (Exception $e) {
			$this->assertStringStartsWith('rate_limit_exceeded:', $e->getMessage());
		}

		$this->assertSame(array(), $core->queries);
	}

	public function test_fails_over_to_next_supporting_connector() {
		AIPS_Test_WP_AI_Embedding_Builder::$supported = array(
			'google' => array('shared-embedding-t5'),
			'openai' => array('shared-embedding-t5'),
		);
		AIPS_Test_WP_AI_Embedding_Builder::$results = array(
			'google' => new WP_Error('server_error', 'Upstream 503'),
			'openai' => array(0.4, 0.5),
		);

		$vector = (new AIPS_WP_AI_Client_Provider())->generate_embedding('x', array('model' => 'shared-embedding-t5'));

		$this->assertSame(array(0.4, 0.5), $vector);
		$this->assertSame(array('google', 'openai'), array_column(AIPS_Test_WP_AI_Embedding_Builder::$calls, 0));
	}

	public function test_without_native_support_or_meow_throws_embeddings_not_supported() {
		try {
			(new AIPS_WP_AI_Client_Provider())->generate_embedding('x', array('model' => 'unknown-embedding-t6'));
			$this->fail('Expected embeddings_not_supported.');
		} catch (Exception $e) {
			$provider = new AIPS_WP_AI_Client_Provider();
			$this->assertSame('embeddings_not_supported', $provider->extract_error_code($e->getMessage()));
		}
	}

	public function test_support_check_is_memoized() {
		AIPS_Test_WP_AI_Embedding_Builder::$supported = array('google' => array('gemini-embedding-t7'));
		$provider = new AIPS_WP_AI_Client_Provider();

		$provider->generate_embedding('a', array('model' => 'gemini-embedding-t7'));
		$checks_after_first = AIPS_Test_WP_AI_Embedding_Builder::$support_checks;
		$provider->generate_embedding('b', array('model' => 'gemini-embedding-t7'));

		$this->assertSame(2, $checks_after_first, 'One support check per connector on the first call.');
		$this->assertSame($checks_after_first, AIPS_Test_WP_AI_Embedding_Builder::$support_checks, 'No support checks on later calls.');
		$this->assertCount(2, AIPS_Test_WP_AI_Embedding_Builder::$calls);
	}

	public function test_supports_embeddings_is_true_with_a_configured_connector() {
		$this->assertTrue((new AIPS_WP_AI_Client_Provider())->supports_embeddings());
	}

	public function test_supports_embeddings_without_connectors_depends_on_meow() {
		$this->connectors = array();
		$this->assertFalse((new AIPS_WP_AI_Client_Provider())->supports_embeddings());

		$this->enable_meow();
		$this->assertTrue((new AIPS_WP_AI_Client_Provider())->supports_embeddings());
	}
	private function cool_down($connector_id) {
		set_transient('aips_wp_ai_health_' . md5($connector_id), array(
			'failures'        => 2,
			'last_error_code' => 'server_error',
			'cooldown_until'  => time() + 300,
		), 600);
	}

	public function test_cooling_supporting_connector_throws_no_connector_instead_of_meow() {
		$core = $this->enable_meow();
		AIPS_Test_WP_AI_Embedding_Builder::$supported = array('google' => array('gemini-embedding-t8'));
		$this->cool_down('google');

		try {
			(new AIPS_WP_AI_Client_Provider())->generate_embedding('x', array('model' => 'gemini-embedding-t8'));
			$this->fail('Expected no_connector while the only supporting connector cools down.');
		} catch (Exception $e) {
			$this->assertStringStartsWith('no_connector:', $e->getMessage());
		}

		$this->assertSame(array(), $core->queries, 'A cooldown must not route embeddings to AI Engine.');
		$this->assertSame(array(), AIPS_Test_WP_AI_Embedding_Builder::$calls);
	}

	public function test_cooling_connector_is_skipped_for_the_next_supporting_one() {
		AIPS_Test_WP_AI_Embedding_Builder::$supported = array(
			'google' => array('shared-embedding-t9'),
			'openai' => array('shared-embedding-t9'),
		);
		$this->cool_down('google');

		(new AIPS_WP_AI_Client_Provider())->generate_embedding('x', array('model' => 'shared-embedding-t9'));

		$this->assertSame(array('openai'), array_column(AIPS_Test_WP_AI_Embedding_Builder::$calls, 0));
	}

	public function test_failover_off_uses_only_the_first_supporting_connector() {
		AIPS_Config::get_instance()->set_option('aips_wp_ai_connector_failover', false);
		AIPS_Test_WP_AI_Embedding_Builder::$supported = array(
			'google' => array('shared-embedding-t10'),
			'openai' => array('shared-embedding-t10'),
		);
		$this->cool_down('google');

		try {
			(new AIPS_WP_AI_Client_Provider())->generate_embedding('x', array('model' => 'shared-embedding-t10'));
			$this->fail('Expected no_connector: with failover off, the cooling primary is not replaced.');
		} catch (Exception $e) {
			$this->assertStringStartsWith('no_connector:', $e->getMessage());
		}

		$this->assertSame(array(), AIPS_Test_WP_AI_Embedding_Builder::$calls);
	}

	public function test_failover_off_still_skips_connectors_without_the_model() {
		AIPS_Config::get_instance()->set_option('aips_wp_ai_connector_failover', false);
		AIPS_Test_WP_AI_Embedding_Builder::$supported = array('openai' => array('text-embedding-t11'));

		(new AIPS_WP_AI_Client_Provider())->generate_embedding('x', array('model' => 'text-embedding-t11'));

		$this->assertSame(array('openai'), array_column(AIPS_Test_WP_AI_Embedding_Builder::$calls, 0));
	}

	public function test_supports_embeddings_stays_true_while_connectors_cool_down() {
		$this->cool_down('google');
		$this->cool_down('openai');

		$this->assertTrue((new AIPS_WP_AI_Client_Provider())->supports_embeddings());
	}

	public function test_support_cache_is_per_provider_instance() {
		AIPS_Test_WP_AI_Embedding_Builder::$supported = array('google' => array('gemini-embedding-t12'));

		(new AIPS_WP_AI_Client_Provider())->generate_embedding('a', array('model' => 'gemini-embedding-t12'));
		$checks_after_first = AIPS_Test_WP_AI_Embedding_Builder::$support_checks;
		(new AIPS_WP_AI_Client_Provider())->generate_embedding('b', array('model' => 'gemini-embedding-t12'));

		$this->assertSame($checks_after_first * 2, AIPS_Test_WP_AI_Embedding_Builder::$support_checks, 'A new provider instance must re-check support.');
	}

	public function test_multi_connector_default_embeddings_discovers_connector_models_and_fails_over() {
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_embeddings_model', '');
		$config->set_option('aips_ai_model_embeddings', '');
		$config->set_option('aips_wp_ai_connector_models', array());
		delete_transient('aips_wp_ai_available_models_v2');

		$core = $this->enable_meow();
		AIPS_Test_WP_AI_Embedding_Builder::$supported = array(
			'google' => array('text-embedding-004'),
			'openai' => array('text-embedding-3-small'),
		);
		AIPS_Test_WP_AI_Embedding_Builder::$results = array(
			'google' => new WP_Error('server_error', 'Google upstream 503'),
			'openai' => array(0.7, 0.8),
		);

		try {
			$vector = (new AIPS_WP_AI_Client_Provider())->generate_embedding('Default route text', array());
		} finally {
			delete_option('aips_embeddings_model');
			delete_option('aips_ai_model_embeddings');
			delete_option('aips_wp_ai_connector_models');
			delete_transient('aips_wp_ai_available_models_v2');
		}

		$this->assertSame(array(0.7, 0.8), $vector);
		$this->assertSame(
			array(
				array('google', 'text-embedding-004', 0, 'Default route text'),
				array('openai', 'text-embedding-3-small', 0, 'Default route text'),
			),
			AIPS_Test_WP_AI_Embedding_Builder::$calls
		);
		$this->assertSame(array(), $core->queries, 'Native connector discovery must run before Meow fallback.');
	}
}

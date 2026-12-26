<?php
/**
 * Tests for the embeddings model catalog, settings field, and model-change banner.
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

class Test_AIPS_Embeddings_Model_Catalog extends WP_UnitTestCase {

	/** @var array Connectors returned to the WP AI adapter. */
	private $connectors;

	/** @var array|null Registry override: connector ID => list of models. */
	private $registry;

	/** @var int Registry lookups. */
	private $lookups = 0;

	public function setUp(): void {
		global $mwai, $mwai_core;
		parent::setUp();

		$mwai      = null;
		$mwai_core = null;
		$this->lookups = 0;

		$connector = static function ($name) {
			return array('name' => $name, 'type' => 'ai_provider', 'authentication' => array('method' => 'none'));
		};
		$this->connectors = array('google' => $connector('Google'), 'openai' => $connector('OpenAI'));
		$this->registry   = array(
			'google' => array(
				array('id' => 'gemini-embedding-2', 'name' => 'Gemini Embedding 2'),
				array('id' => 'gemini-embedding-001', 'name' => 'Gemini Embedding 001'),
			),
			'openai' => array(
				array('id' => 'text-embedding-3-small', 'name' => 'Text Embedding 3 Small'),
			),
		);

		add_filter('aips_wp_ai_client_connectors', array($this, 'filter_connectors'));
		add_filter('aips_wp_ai_client_embedding_builder', '__return_null');
		add_filter('aips_embeddings_model_registry', array($this, 'filter_registry'), 10, 2);

		$config = AIPS_Config::get_instance();
		$config->set_option('aips_wp_ai_connector_mode', 'all');
		$config->set_option('aips_wp_ai_connector_ids', array());
		$config->set_option('aips_ai_provider', 'wp_ai_client');
		$config->set_option('aips_embeddings_provider', '');
		AIPS_AI_Provider_Factory::reset_cache();
		$this->flush_catalog_cache();
	}

	public function tearDown(): void {
		global $mwai, $mwai_core;
		$mwai      = null;
		$mwai_core = null;
		remove_filter('aips_wp_ai_client_connectors', array($this, 'filter_connectors'));
		remove_filter('aips_wp_ai_client_embedding_builder', '__return_null');
		remove_filter('aips_embeddings_model_registry', array($this, 'filter_registry'));
		foreach (array('aips_ai_provider', 'aips_embeddings_provider', 'aips_embeddings_model', 'aips_embeddings_dimensions') as $option) {
			delete_option($option);
		}
		AIPS_Config::get_instance()->flush_option_cache();
		AIPS_AI_Provider_Factory::reset_cache();
		$this->flush_catalog_cache();
		parent::tearDown();
	}

	private function flush_catalog_cache() {
		foreach (array('google,openai', 'google', 'openai', '') as $set) {
			delete_transient(AIPS_Embeddings_Model_Catalog::CACHE_PREFIX . md5($set));
		}
	}

	public function filter_connectors() {
		return $this->connectors;
	}

	public function filter_registry($models, $provider_ids) {
		$this->lookups++;
		return $this->registry;
	}

	private function enable_meow() {
		global $mwai, $mwai_core;
		if (!class_exists('Meow_MWAI_Query_Embed', false)) {
			eval('class Meow_MWAI_Query_Embed { public function __construct($t) {} }');
		}
		$mwai      = new stdClass();
		$mwai_core = new stdClass();
	}

	public function test_discovers_models_per_connector_and_caches_them() {
		$catalog = new AIPS_Embeddings_Model_Catalog();
		$models  = $catalog->get_discovered_models();

		$this->assertSame(array('gemini-embedding-2', 'gemini-embedding-001', 'text-embedding-3-small'), array_column($models, 'id'));
		$this->assertSame('Google', $models[0]['provider_label']);

		$catalog->get_discovered_models();
		$this->assertSame(1, $this->lookups, 'Second call must come from the cache.');

		$catalog->get_discovered_models(true);
		$this->assertSame(2, $this->lookups, 'Refresh must bypass the cache.');
	}

	public function test_real_registry_with_unknown_connectors_returns_no_models_without_errors() {
		remove_filter('aips_embeddings_model_registry', array($this, 'filter_registry'), 10);

		$this->assertSame(array(), (new AIPS_Embeddings_Model_Catalog())->get_discovered_models(true));
	}

	public function test_choices_list_discovered_models_first_then_unlisted_presets() {
		$choices = (new AIPS_Embeddings_Model_Catalog())->get_choices();
		$ids     = array_column($choices, 'id');

		$this->assertSame(array('gemini-embedding-2', 'gemini-embedding-001', 'text-embedding-3-small', 'text-embedding-3-large'), $ids);
		$this->assertSame('wp_ai', $choices[0]['source']);
		$this->assertSame('preset', $choices[3]['source']);
	}

	public function test_no_connectors_means_presets_only() {
		$this->connectors = array();
		$choices = (new AIPS_Embeddings_Model_Catalog())->get_choices();

		$this->assertSame(array('preset'), array_values(array_unique(array_column($choices, 'source'))));
		$this->assertSame(0, $this->lookups);
	}

	public function test_routing_reports_native_connector() {
		$routing = (new AIPS_Embeddings_Model_Catalog())->describe_routing('gemini-embedding-2');

		$this->assertSame('wp_ai', $routing['backend']);
		$this->assertSame('info', $routing['level']);
		$this->assertSame(array('google'), $routing['providers']);
	}

	public function test_routing_warns_when_model_falls_back_to_ai_engine() {
		$this->registry = array('google' => $this->registry['google']);
		$this->enable_meow();

		$routing = (new AIPS_Embeddings_Model_Catalog())->describe_routing('text-embedding-3-small');

		$this->assertSame('ai_engine', $routing['backend']);
		$this->assertSame('warning', $routing['level']);
	}

	public function test_routing_errors_when_nothing_can_embed_the_model() {
		$routing = (new AIPS_Embeddings_Model_Catalog())->describe_routing('made-up-embedding');

		$this->assertSame('none', $routing['backend']);
		$this->assertSame('error', $routing['level']);
	}

	public function test_routing_warns_when_embeddings_forced_to_ai_engine_but_text_is_wp_ai() {
		$this->enable_meow();
		AIPS_Config::get_instance()->set_option('aips_embeddings_provider', 'meow');

		$routing = (new AIPS_Embeddings_Model_Catalog())->describe_routing('text-embedding-3-small');

		$this->assertSame('ai_engine', $routing['backend']);
		$this->assertSame('warning', $routing['level']);
	}

	public function test_validate_dimensions() {
		$this->assertSame('', AIPS_Embeddings_Model_Catalog::validate_dimensions('gemini-embedding-2', 1536));
		$this->assertSame('', AIPS_Embeddings_Model_Catalog::validate_dimensions('unknown-model', 99999));
		$this->assertStringContainsString('1536', AIPS_Embeddings_Model_Catalog::validate_dimensions('text-embedding-3-small', 3072));
	}

	public function test_model_field_renders_datalist_and_routing_notice() {
		$html = AIPS_Embeddings_Model_Field::render_model_field('gemini-embedding-2', new AIPS_Embeddings_Model_Catalog());

		$this->assertStringContainsString('name="aips_embeddings_model"', $html);
		$this->assertStringContainsString('id="aips_embeddings_model"', $html, 'admin-settings.js targets this ID.');
		$this->assertStringContainsString('list="aips_embeddings_model_options"', $html);
		$this->assertStringContainsString('<option value="gemini-embedding-001"', $html);
		$this->assertStringContainsString('notice-info', $html);
		$this->assertStringContainsString('3 embedding models found', $html);
	}

	public function test_model_field_escapes_values() {
		$html = AIPS_Embeddings_Model_Field::render_model_field('"><script>x</script>', new AIPS_Embeddings_Model_Catalog());
		$this->assertStringNotContainsString('<script>x</script>', $html);
	}

	public function test_dimensions_field_shows_range_and_warning() {
		$ok = AIPS_Embeddings_Model_Field::render_dimensions_field(1536, 'gemini-embedding-2');
		$this->assertStringContainsString('name="aips_embeddings_dimensions"', $ok);
		$this->assertStringContainsString('768, 1536, 3072', $ok);
		$this->assertStringNotContainsString('aips-embeddings-dimensions-notice', $ok);

		$bad = AIPS_Embeddings_Model_Field::render_dimensions_field(3072, 'text-embedding-3-small');
		$this->assertStringContainsString('aips-embeddings-dimensions-notice', $bad);
	}

	public function test_content_intelligence_banner_flags_model_change() {
		AIPS_DB_Manager::install_tables();
		$repo = new AIPS_Embeddings_Repository();
		$repo->upsert('post', 987654, array(0.1, 0.2), 'text-embedding-3-small', 1536);

		$config = AIPS_Config::get_instance();
		$config->set_option('aips_embeddings_dimensions', 1536);
		$config->set_option('aips_embeddings_model', 'text-embedding-3-small');
		$view = (new AIPS_Content_Indexer_Controller())->get_intelligence_hub_view_data();
		$this->assertFalse($view['banners']['dimension_mismatch']['model_mismatch']);
		$this->assertFalse($view['banners']['dimension_mismatch']['active']);

		$config->set_option('aips_embeddings_model', 'gemini-embedding-2');
		$view = (new AIPS_Content_Indexer_Controller())->get_intelligence_hub_view_data();
		$banner = $view['banners']['dimension_mismatch'];
		$this->assertTrue($banner['active']);
		$this->assertTrue($banner['model_mismatch']);
		$this->assertSame(array('text-embedding-3-small'), $banner['stored_models']);
		$this->assertStringContainsString('gemini-embedding-2', $banner['message']);

		// install_tables() commits implicitly, so the row outlives the test transaction.
		$repo->delete('post', 987654);
	}

	public function test_routing_falls_back_to_wp_ai_text_provider_when_ai_engine_is_unavailable() {
		AIPS_Config::get_instance()->set_option('aips_embeddings_provider', 'meow');

		$routing = (new AIPS_Embeddings_Model_Catalog())->describe_routing('gemini-embedding-2');

		$this->assertSame('wp_ai', $routing['backend'], 'AIPS_AI_Service falls back to the available text provider.');
		$this->assertSame('info', $routing['level']);
		$this->assertSame(array('google'), $routing['providers']);
	}

	public function test_routing_falls_back_to_ai_engine_text_provider_when_wp_ai_is_unavailable() {
		$this->connectors = array();
		$this->enable_meow();
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_ai_provider', 'meow');
		$config->set_option('aips_embeddings_provider', 'wp_ai_client');

		$routing = (new AIPS_Embeddings_Model_Catalog())->describe_routing('text-embedding-3-small');

		$this->assertSame('ai_engine', $routing['backend']);
		$this->assertSame('info', $routing['level'], 'Text and embeddings both use AI Engine, so there is nothing to warn about.');
	}

	public function test_routing_errors_when_wp_ai_is_unavailable_for_both_text_and_embeddings() {
		$this->connectors = array();
		$this->enable_meow();
		AIPS_Config::get_instance()->set_option('aips_embeddings_provider', 'wp_ai_client');

		$routing = (new AIPS_Embeddings_Model_Catalog())->describe_routing('text-embedding-3-small');

		$this->assertSame('none', $routing['backend'], 'AIPS_AI_Service returns ai_unavailable here, even though AI Engine is installed.');
		$this->assertSame('error', $routing['level']);
	}

	public function test_routing_errors_when_no_provider_is_available() {
		$this->connectors = array();
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_ai_provider', '');
		$config->set_option('aips_embeddings_provider', '');

		$routing = (new AIPS_Embeddings_Model_Catalog())->describe_routing('text-embedding-3-small');

		$this->assertSame('none', $routing['backend']);
		$this->assertSame('error', $routing['level']);
		$this->assertStringNotContainsString('none provider', $routing['message']);
	}

	public function test_empty_model_setting_is_normalized_to_the_default() {
		$this->assertSame('text-embedding-3-small', AIPS_Embeddings_Model_Catalog::sanitize_model(''));
		$this->assertSame('text-embedding-3-small', AIPS_Embeddings_Model_Catalog::sanitize_model('   '));
		$this->assertSame('gemini-embedding-2', AIPS_Embeddings_Model_Catalog::sanitize_model(' gemini-embedding-2 '));

		$config = AIPS_Config::get_instance();
		$config->set_option('aips_embeddings_model', '');
		$html = AIPS_Embeddings_Model_Field::render_model_field(AIPS_Embeddings_Model_Catalog::sanitize_model($config->get_option('aips_embeddings_model')), new AIPS_Embeddings_Model_Catalog());
		$this->assertStringContainsString('value="text-embedding-3-small"', $html);
		$this->assertStringContainsString('aips-embeddings-routing-notice', $html, 'The routing notice must still render for an empty setting.');
	}

	public function test_content_intelligence_banner_uses_wp_ai_connector_model_without_false_positive_mismatch() {
		AIPS_DB_Manager::install_tables();
		$repo = new AIPS_Embeddings_Repository();
		$repo->upsert('post', 987655, array(0.1, 0.2), 'gemini-embedding-001', 1536);

		$previous_connectors = $this->connectors;
		$this->connectors    = array('google' => $previous_connectors['google']);

		$config = AIPS_Config::get_instance();
		$config->set_option('aips_embeddings_dimensions', 1536);
		$config->set_option('aips_embeddings_model', 'text-embedding-3-small');
		$config->set_option('aips_ai_provider', 'wp_ai_client');
		$config->set_option('aips_embeddings_provider', '');
		$config->set_option('aips_wp_ai_connector_models', array('google' => array('embeddings' => 'gemini-embedding-001')));
		$config->set_option('aips_ai_model_embeddings', '');

		try {
			$view   = (new AIPS_Content_Indexer_Controller())->get_intelligence_hub_view_data();
			$banner = $view['banners']['dimension_mismatch'];

			$this->assertSame('gemini-embedding-001', $banner['active_model']);
			$this->assertFalse($banner['model_mismatch'], 'Connector-level override matching stored model must not trigger false-positive mismatch.');
			$this->assertFalse($banner['active']);

			$config->set_option('aips_wp_ai_connector_models', array());
			$config->set_option('aips_ai_model_embeddings', 'gemini-embedding-2');

			$view2   = (new AIPS_Content_Indexer_Controller())->get_intelligence_hub_view_data();
			$banner2 = $view2['banners']['dimension_mismatch'];

			$this->assertSame('gemini-embedding-2', $banner2['active_model']);
			$this->assertTrue($banner2['model_mismatch']);
			$this->assertTrue($banner2['active']);
			$this->assertStringContainsString('gemini-embedding-2', $banner2['message']);
		} finally {
			$this->connectors = $previous_connectors;
			delete_option('aips_wp_ai_connector_models');
			delete_option('aips_ai_model_embeddings');
			AIPS_Config::get_instance()->flush_option_cache();
			$repo->delete('post', 987655);
		}
	}
}

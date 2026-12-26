<?php
/**
 * Tests for AIPS_Settings_AJAX.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Settings_Ajax extends WP_UnitTestCase {

	/**
	 * @var AIPS_Container
	 */
	private $container;

	/**
	 * @var int
	 */
	private $admin_user_id;

	public function setUp(): void {
		parent::setUp();

		$this->container = AIPS_Container::get_instance();
		$this->container->clear();
		$this->admin_user_id = $this->factory->user->create(array('role' => 'administrator'));

		$_POST = array();
		$_REQUEST = array();
	}

	public function tearDown(): void {
		$this->container->clear();
		// Restore the real plugin bindings: the container is a process-wide
		// singleton, so leaving it empty (from clear() above) would break every
		// later test that resolves a service (e.g. the save_post indexer hook).
		AI_Post_Scheduler::get_instance()->register_container_bindings();
		$_POST = array();
		$_REQUEST = array();
		delete_option('aips_wp_ai_connector_mode');
		delete_option('aips_wp_ai_connector_ids');
		delete_option('aips_wp_ai_connector_failover');
		delete_option('aips_ai_assistance_contexts');
		delete_option('aips_topic_similarity_threshold');
		AIPS_Config::get_instance()->set_option('aips_wp_ai_connector_mode', 'all');
		AIPS_Config::get_instance()->set_option('aips_wp_ai_connector_ids', array());
		AIPS_Config::get_instance()->set_option('aips_wp_ai_connector_failover', true);

		parent::tearDown();
	}

	/**
	 * Capture JSON output produced by an AJAX handler.
	 *
	 * @param callable $callable AJAX handler to invoke.
	 * @return array
	 */
	private function capture_ajax(callable $callable) {
		ob_start();

		try {
			$callable();
		} catch (WPAjaxDieContinueException $e) {
			// Expected after wp_send_json_*.
		}

		return json_decode(ob_get_clean(), true);
	}

	public function test_ajax_test_connection_uses_container_services_and_records_history() {
		$ai_service = new Test_AIPS_Settings_Ajax_Fake_AI_Service('Hello World');
		$history_service = new Test_AIPS_Settings_Ajax_Fake_History_Service();

		$this->container->singleton(AIPS_AI_Service_Interface::class, function() use ($ai_service) {
			return $ai_service;
		});
		$this->container->singleton(AIPS_History_Service_Interface::class, function() use ($history_service) {
			return $history_service;
		});

		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];

		$controller = new AIPS_Settings_AJAX();
		$response = $this->capture_ajax(array($controller, 'ajax_test_connection'));

		$this->assertTrue($response['success']);
		$this->assertStringContainsString('Hello World', $response['data']['message']);

		$this->assertCount(1, $ai_service->calls);
		$this->assertSame('Say "Hello World" in 2 words.', $ai_service->calls[0]['prompt']);
		$this->assertSame(array('max_tokens' => 20), $ai_service->calls[0]['options']);

		$this->assertCount(1, $history_service->created);
		$this->assertSame('settings_connection_test', $history_service->created[0]['type']);
		$this->assertSame($this->admin_user_id, $history_service->created[0]['metadata']['user_id']);

		$container = $history_service->created[0]['container'];
		$this->assertSame(array('activity', 'ai_request', 'ai_response'), array_column($container->records, 'type'));
		$this->assertSame(array(), $container->success_data);
	}

	public function test_ajax_test_connection_records_failure_history_for_wp_error() {
		$history_service = new Test_AIPS_Settings_Ajax_Fake_History_Service();
		$controller = new AIPS_Settings_AJAX(
			new Test_AIPS_Settings_Ajax_Fake_AI_Service(new WP_Error('ai_failed', 'Connection failed')),
			$history_service
		);

		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];

		$response = $this->capture_ajax(array($controller, 'ajax_test_connection'));

		$this->assertFalse($response['success']);
		$this->assertSame('Connection failed', $response['data']['message']);

		$container = $history_service->created[0]['container'];
		$this->assertCount(1, $container->errors);
		$this->assertSame('Connection failed', $container->failure_message);
		$this->assertSame(array('error_code' => 'ai_failed'), $container->failure_data);
	}

	public function test_ajax_save_settings_sanitizes_and_updates_registered_options() {
		$settings = new AIPS_Settings();
		$settings->register_settings();

		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['settings'] = array(
			'aips_ai_model' => '  GPT-5  ',
			'aips_enable_retry' => '1',
			'aips_notification_preferences' => array(
				'author_topics_generated' => 'invalid-mode',
			),
			'aips_topic_similarity_threshold' => '4.5',
		);

		$controller = new AIPS_Settings_AJAX();
		$response = $this->capture_ajax(array($controller, 'ajax_save_settings'));

		$this->assertTrue($response['success']);
		$this->assertSame('GPT-5', get_option('aips_ai_model'));
		$this->assertSame(1, (int) get_option('aips_enable_retry'));
		$this->assertSame(1.0, (float) get_option('aips_topic_similarity_threshold'));

		$stored_preferences = get_option('aips_notification_preferences');
		$registry = AIPS_Notifications::get_notification_type_registry();
		$expected_mode = isset($registry['author_topics_generated']['default_mode']) ? $registry['author_topics_generated']['default_mode'] : AIPS_Notifications::MODE_BOTH;
		$this->assertSame($expected_mode, $stored_preferences['author_topics_generated']);
	}

	public function test_ajax_save_settings_accepts_ordered_connector_ids() {
		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['settings'] = array(
			'aips_wp_ai_connector_mode'     => 'selected',
			'aips_wp_ai_connector_ids'      => array('', 'google', array('nested'), 'openai', 'google', 'invalid connector'),
			'aips_wp_ai_connector_failover' => '1',
		);

		$controller = new AIPS_Settings_AJAX();
		$response = $this->capture_ajax(array($controller, 'ajax_save_settings'));

		$this->assertTrue($response['success']);
		$this->assertSame('selected', get_option('aips_wp_ai_connector_mode'));
		$this->assertSame(array('google', 'openai'), get_option('aips_wp_ai_connector_ids'));
		$this->assertSame(1, (int) get_option('aips_wp_ai_connector_failover'));
	}

	public function test_ajax_save_settings_accepts_ai_assistance_contexts() {
		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['settings'] = array(
			'aips_ai_assistance_contexts' => array('', 'authors', 'templates', 'invalid'),
		);

		$controller = new AIPS_Settings_AJAX();
		$response = $this->capture_ajax(array($controller, 'ajax_save_settings'));

		$this->assertTrue($response['success']);
		$this->assertSame(array('authors', 'templates'), get_option('aips_ai_assistance_contexts'));
		$this->assertContains('aips_ai_assistance_contexts', $response['data']['updated']);
	}

	public function test_ajax_save_settings_rejects_empty_or_unknown_payloads() {
		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['settings'] = array(
			'not_a_real_setting' => 'value',
		);

		$controller = new AIPS_Settings_AJAX();
		$response = $this->capture_ajax(array($controller, 'ajax_save_settings'));

		$this->assertFalse($response['success']);
		$this->assertSame('invalid_request', $response['data']['code']);
	}

	public function test_ajax_save_settings_rejects_invalid_nonce() {
		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = 'invalid';
		$_REQUEST['nonce'] = 'invalid';
		$_POST['settings'] = array('aips_wp_ai_connector_mode' => 'all');

		$controller = new AIPS_Settings_AJAX();
		$response = $this->capture_ajax(array($controller, 'ajax_save_settings'));

		$this->assertFalse($response['success']);
		$this->assertSame('error', $response['data']['code']);
	}

	public function test_ajax_save_settings_requires_manage_options() {
		$subscriber_id = $this->factory->user->create(array('role' => 'subscriber'));
		wp_set_current_user($subscriber_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['settings'] = array('aips_wp_ai_connector_mode' => 'selected');

		$controller = new AIPS_Settings_AJAX();
		$response = $this->capture_ajax(array($controller, 'ajax_save_settings'));

		$this->assertFalse($response['success']);
		$this->assertSame('permission_denied', $response['data']['code']);
		$this->assertNotSame('selected', get_option('aips_wp_ai_connector_mode'));
	}

	public function test_ajax_save_settings_ignores_array_payload_for_scalar_option() {
		update_option('aips_ai_model', 'existing-model');

		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['settings'] = array(
			'aips_ai_model' => array('bad' => 'value'),
			'aips_enable_retry' => '1',
		);

		$controller = new AIPS_Settings_AJAX();
		$response = $this->capture_ajax(array($controller, 'ajax_save_settings'));

		$this->assertTrue($response['success']);
		$this->assertSame('existing-model', get_option('aips_ai_model'));
		$this->assertNotContains('aips_ai_model', $response['data']['updated']);
		$this->assertContains('aips_enable_retry', $response['data']['updated']);
		$this->assertSame(1, (int) get_option('aips_enable_retry'));
	}

	public function test_settings_sections_registered_for_resilience_and_notifications() {
		global $wp_settings_sections, $wp_settings_fields;

		$settings = new AIPS_Settings();
		$settings->register_settings();

		// Resilience sections
		$this->assertArrayHasKey('aips_resilience_retry_section', $wp_settings_sections['aips-settings']);
		$this->assertArrayHasKey('aips_resilience_rate_limit_section', $wp_settings_sections['aips-settings']);
		$this->assertArrayHasKey('aips_resilience_batch_section', $wp_settings_sections['aips-settings']);
		$this->assertArrayHasKey('aips_resilience_circuit_breaker_section', $wp_settings_sections['aips-settings']);

		// Notifications sections
		$this->assertArrayHasKey('aips_notifications_delivery_section', $wp_settings_sections['aips-settings']);
		$this->assertArrayHasKey('aips_notifications_system_section', $wp_settings_sections['aips-settings']);
		$this->assertArrayHasKey('aips_notifications_content_section', $wp_settings_sections['aips-settings']);
		$this->assertArrayHasKey('aips_notifications_automation_section', $wp_settings_sections['aips-settings']);
		$this->assertArrayHasKey('aips_notifications_digests_section', $wp_settings_sections['aips-settings']);

		// Check fields mapped to sections
		$this->assertArrayHasKey('aips_enable_retry', $wp_settings_fields['aips-settings']['aips_resilience_retry_section']);
		$this->assertArrayHasKey('aips_enable_rate_limiting', $wp_settings_fields['aips-settings']['aips_resilience_rate_limit_section']);
		$this->assertArrayHasKey('aips_generation_delay_seconds', $wp_settings_fields['aips-settings']['aips_resilience_batch_section']);
		$this->assertArrayHasKey('aips_enable_circuit_breaker', $wp_settings_fields['aips-settings']['aips_resilience_circuit_breaker_section']);
		$this->assertArrayHasKey('aips_review_notifications_email', $wp_settings_fields['aips-settings']['aips_notifications_delivery_section']);
		$this->assertArrayHasKey('aips_notification_preferences_generation_failed', $wp_settings_fields['aips-settings']['aips_notifications_system_section']);
		$this->assertArrayHasKey('aips_notification_preferences_post_generated', $wp_settings_fields['aips-settings']['aips_notifications_content_section']);
		$this->assertArrayHasKey('aips_notification_preferences_template_generated', $wp_settings_fields['aips-settings']['aips_notifications_automation_section']);
		$this->assertArrayHasKey('aips_notification_preferences_daily_digest', $wp_settings_fields['aips-settings']['aips_notifications_digests_section']);
	}

	public function test_ajax_reset_settings_tab_restores_defaults_and_preserves_secrets() {
		AIPS_Config::get_instance()->set_option('aips_retry_max_attempts', 9);
		AIPS_Config::get_instance()->set_option('aips_unsplash_access_key', 'super-secret-key');

		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['tab'] = 'settings-resilience';

		$controller = new AIPS_Settings_AJAX();
		$response = $this->capture_ajax(array($controller, 'ajax_reset_settings_tab'));

		$this->assertTrue($response['success']);
		$this->assertContains('aips_retry_max_attempts', $response['data']['reset']);
		$this->assertSame(3, (int) get_option('aips_retry_max_attempts'));
		$this->assertSame('super-secret-key', get_option('aips_unsplash_access_key'));

		delete_option('aips_retry_max_attempts');
		delete_option('aips_unsplash_access_key');
	}

	public function test_ajax_export_and_import_settings_exclude_secrets() {
		AIPS_Config::get_instance()->set_option('aips_retry_max_attempts', 7);
		AIPS_Config::get_instance()->set_option('aips_unsplash_access_key', 'top-secret-key');

		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];

		$controller = new AIPS_Settings_AJAX();
		$export_response = $this->capture_ajax(array($controller, 'ajax_export_settings'));

		$this->assertTrue($export_response['success']);
		$exported_settings = $export_response['data']['payload']['settings'];
		$this->assertSame(7, (int) $exported_settings['aips_retry_max_attempts']);
		$this->assertArrayNotHasKey('aips_unsplash_access_key', $exported_settings);
		$this->assertArrayNotHasKey('aips_gsc_service_account', $exported_settings);
		$this->assertArrayNotHasKey('aips_log_secret', $exported_settings);

		// Import modified payload attempting to overwrite a secret, a null value, a sub-key, and an unknown option.
		$_POST['payload'] = wp_json_encode(array(
			'settings' => array(
				'aips_retry_max_attempts'                          => 5,
				'aips_unsplash_access_key'                         => 'hacked-key',
				'aips_cache_default_ttl'                           => null,
				'aips_notification_preferences_generation_failed'  => 'email',
				'aips_unknown_option_xyz'                          => 'ignored',
			),
		));
		$import_response = $this->capture_ajax(array($controller, 'ajax_import_settings'));

		$this->assertTrue($import_response['success']);
		$this->assertSame(1, (int) $import_response['data']['imported_count']);
		$this->assertSame(4, (int) $import_response['data']['skipped_count']);
		$this->assertSame(5, (int) get_option('aips_retry_max_attempts'));
		$this->assertSame('top-secret-key', get_option('aips_unsplash_access_key'));
		$this->assertFalse(get_option('aips_notification_preferences_generation_failed'));

		delete_option('aips_retry_max_attempts');
		delete_option('aips_unsplash_access_key');
	}

	public function test_ajax_save_settings_persists_notif_digest_types() {
		$settings = new AIPS_Settings();
		$settings->register_settings();

		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['settings'] = array(
			'aips_notif_digest_enabled'   => '1',
			'aips_notif_digest_threshold' => '10',
			'aips_notif_digest_types'     => array('post_generated', 'template_generated', 'invalid_type'),
		);

		$controller = new AIPS_Settings_AJAX();
		$response = $this->capture_ajax(array($controller, 'ajax_save_settings'));

		$this->assertTrue($response['success']);
		$this->assertSame(1, (int) get_option('aips_notif_digest_enabled'));
		$this->assertSame(10, (int) get_option('aips_notif_digest_threshold'));

		$stored_types = get_option('aips_notif_digest_types');
		$this->assertIsArray($stored_types);
		$this->assertContains('post_generated', $stored_types);
		$this->assertContains('template_generated', $stored_types);
		$this->assertNotContains('invalid_type', $stored_types);
	}

	public function test_ajax_import_settings_rejects_tabless_internal_options_and_surfaces_validation_errors() {
		update_option('aips_db_version', '3.11.0');
		update_option('aips_research_niches', array(array('name' => 'Tech')));
		update_option('aips_ai_model', 'gpt-4o-mini');

		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$controller = new AIPS_Settings_AJAX();

		// 1. Tabless internal options must be skipped while valid UI options import.
		$_POST['payload'] = wp_json_encode(array(
			'settings' => array(
				'aips_db_version'      => '0.0.1',
				'aips_research_niches' => array('flattened'),
				'aips_ai_model'        => 'gpt-4.1',
			),
		));
		$import_response = $this->capture_ajax(array($controller, 'ajax_import_settings'));

		$this->assertTrue($import_response['success']);
		$this->assertSame(1, (int) $import_response['data']['imported_count']);
		$this->assertSame(2, (int) $import_response['data']['skipped_count']);
		$this->assertSame('3.11.0', get_option('aips_db_version'));
		$this->assertSame(array(array('name' => 'Tech')), get_option('aips_research_niches'));
		$this->assertSame('gpt-4.1', get_option('aips_ai_model'));

		// 2. Settings errors emitted during sanitization must abort import and surface the error message.
		$error_filter = static function($value) {
			add_settings_error('aips_ai_model', 'invalid_model', 'Imported model is invalid.', 'error');
			return $value;
		};
		add_filter('sanitize_option_aips_ai_model', $error_filter);
		try {
			$_POST['payload'] = wp_json_encode(array(
				'settings' => array(
					'aips_ai_model' => 'bad-model',
				),
			));
			$error_response = $this->capture_ajax(array($controller, 'ajax_import_settings'));
		} finally {
			remove_filter('sanitize_option_aips_ai_model', $error_filter);
			delete_option('aips_db_version');
			delete_option('aips_research_niches');
			delete_option('aips_ai_model');
		}

		$this->assertFalse($error_response['success']);
		$this->assertSame('Imported model is invalid.', $error_response['data']['message']);
		$this->assertSame(0, (int) $error_response['data']['imported_count']);
		$this->assertSame(array(), $error_response['data']['imported']);
	}

	public function test_boolean_string_coercion_across_save_reset_and_import() {
		$settings = new AIPS_Settings();
		$settings->register_settings();

		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$controller = new AIPS_Settings_AJAX();

		try {
			// Save with "true" / "false" strings on TYPE_BOOL options using absint callback.
			$_POST['settings'] = array(
				'aips_enable_retry'         => 'true',
				'aips_notif_digest_enabled' => 'false',
			);
			$save_response = $this->capture_ajax(array($controller, 'ajax_save_settings'));
			$this->assertTrue($save_response['success']);
			$this->assertSame(1, (int) get_option('aips_enable_retry'));
			$this->assertSame(0, (int) get_option('aips_notif_digest_enabled'));

			// Reset notifications tab restores boolean default (true -> 1).
			$_POST['tab'] = 'settings-notifications';
			$reset_response = $this->capture_ajax(array($controller, 'ajax_reset_settings_tab'));
			$this->assertTrue($reset_response['success']);
			$this->assertSame(1, $reset_response['data']['defaults']['aips_notif_digest_enabled']);
			$this->assertSame(1, (int) get_option('aips_notif_digest_enabled'));

			// Import with "false" / "true" strings coerces properly rather than absint("true") === 0.
			$_POST['payload'] = wp_json_encode(array(
				'settings' => array(
					'aips_enable_retry'         => 'false',
					'aips_notif_digest_enabled' => 'true',
				),
			));
			$import_response = $this->capture_ajax(array($controller, 'ajax_import_settings'));
			$this->assertTrue($import_response['success']);
			$this->assertSame(0, (int) get_option('aips_enable_retry'));
			$this->assertSame(1, (int) get_option('aips_notif_digest_enabled'));
		} finally {
			delete_option('aips_enable_retry');
			delete_option('aips_notif_digest_enabled');
		}
	}

	public function test_ajax_refresh_ai_models_returns_groups_and_connector_groups() {
		$connectors_filter = static function() {
			$connector = static function($name) {
				return array('name' => $name, 'type' => 'ai_provider', 'authentication' => array('method' => 'none'));
			};
			return array(
				'openai' => $connector('OpenAI'),
				'google' => $connector('Google'),
			);
		};

		add_filter('aips_wp_ai_client_connectors', $connectors_filter);
		AIPS_Config::get_instance()->set_option('aips_wp_ai_connector_mode', 'selected');
		AIPS_Config::get_instance()->set_option('aips_wp_ai_connector_ids', array('openai'));

		wp_set_current_user($this->admin_user_id);
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$controller = new AIPS_Settings_AJAX();

		try {
			$response = $this->capture_ajax(array($controller, 'ajax_refresh_ai_models'));
		} finally {
			remove_filter('aips_wp_ai_client_connectors', $connectors_filter);
			delete_transient('aips_wp_ai_available_models_v2');
		}

		$this->assertTrue($response['success']);
		$this->assertArrayHasKey('groups', $response['data']);
		$this->assertArrayHasKey('connectorGroups', $response['data']);

		foreach (array('text', 'json', 'image', 'embeddings') as $type) {
			$this->assertArrayHasKey($type, $response['data']['groups']);
			$this->assertArrayHasKey($type, $response['data']['connectorGroups']);
		}

		$this->assertArrayHasKey('openai', $response['data']['groups']['text']);
		$this->assertArrayNotHasKey('google', $response['data']['groups']['text']);

		$this->assertArrayHasKey('openai', $response['data']['connectorGroups']['text']);
		$this->assertArrayHasKey('google', $response['data']['connectorGroups']['text']);
	}
}

class Test_AIPS_Settings_Ajax_Fake_AI_Service implements AIPS_AI_Service_Interface {

	/**
	 * @var string|WP_Error
	 */
	private $result;

	/**
	 * @var array<int,array<string,mixed>>
	 */
	public $calls = array();

	/**
	 * @param string|WP_Error $result Result to return for generate_text().
	 */
	public function __construct($result) {
		$this->result = $result;
	}

	public function is_available() {
		return true;
	}

	public function generate_text($prompt, $options = array()) {
		$this->calls[] = array(
			'prompt'  => $prompt,
			'options' => $options,
		);

		return $this->result;
	}

	public function generate_json($prompt, $options = array()) {
		return array();
	}

	public function generate_image($prompt, $options = array()) {
		return '';
	}

	public function generate_embedding($text, $options = array()) {
		return array();
	}

	public function supports_embeddings() {
		return false;
	}

	public function supports_conversation() {
		return false;
	}

	public function get_call_log() {
		return array();
	}
}

class Test_AIPS_Settings_Ajax_Fake_History_Service implements AIPS_History_Service_Interface {

	/**
	 * @var array<int,array<string,mixed>>
	 */
	public $created = array();

	public function create($type, $metadata = array()) {
		$container = new Test_AIPS_Settings_Ajax_Fake_History_Container();
		$this->created[] = array(
			'type'      => $type,
			'metadata'  => $metadata,
			'container' => $container,
		);

		return $container;
	}

	public function get_activity_feed($limit = 50, $offset = 0, $filters = array()) {
		return array();
	}

	public function post_has_history_and_completed($post_id) {
		return false;
	}

	public function get_by_id($history_id) {
		return null;
	}

	public function update_history_record($history_id, $data) {
		return false;
	}

	public function find_incomplete($type, $metadata = array()) {
		return null;
	}
}

class Test_AIPS_Settings_Ajax_Fake_History_Container {

	/**
	 * @var array<int,array<string,mixed>>
	 */
	public $records = array();

	/**
	 * @var array<int,array<string,mixed>>
	 */
	public $errors = array();

	/**
	 * @var array<string,mixed>
	 */
	public $success_data = array();

	/**
	 * @var string
	 */
	public $failure_message = '';

	/**
	 * @var array<string,mixed>
	 */
	public $failure_data = array();

	public function record($type, $message, $input = null, $output = null, $context = array()) {
		$this->records[] = array(
			'type'    => $type,
			'message' => $message,
			'input'   => $input,
			'output'  => $output,
			'context' => $context,
		);

		return count($this->records);
	}

	public function record_error($message, $error_details = array(), $wp_error = null) {
		$this->errors[] = array(
			'message'       => $message,
			'error_details' => $error_details,
			'wp_error'      => $wp_error,
		);

		return count($this->errors);
	}

	public function complete_success($result_data = array()) {
		$this->success_data = $result_data;
		return true;
	}

	public function complete_failure($error_message, $error_data = array()) {
		$this->failure_message = $error_message;
		$this->failure_data = $error_data;
		return true;
	}
}

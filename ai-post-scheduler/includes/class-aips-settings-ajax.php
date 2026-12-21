<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Class AIPS_Settings_AJAX
 *
 * Handles the AJAX endpoints for the settings page.
 *
 * @package AI_Post_Scheduler
 */
class AIPS_Settings_AJAX {

	/**
	 * @var AIPS_AI_Service_Interface
	 */
	private $ai_service;

	/**
	 * @var AIPS_History_Service_Interface
	 */
	private $history_service;

	/**
	 * Initialize the AJAX handler.
	 *
	 * Hooks into wp_ajax.
	 *
	 * @param AIPS_AI_Service_Interface|null      $ai_service AI service dependency.
	 * @param AIPS_History_Service_Interface|null $history_service History service dependency.
	 */
	public function __construct(?AIPS_AI_Service_Interface $ai_service = null, ?AIPS_History_Service_Interface $history_service = null) {
		$container = AIPS_Container::get_instance();

		$this->ai_service = $ai_service ?: ($container->has(AIPS_AI_Service_Interface::class) ? $container->make(AIPS_AI_Service_Interface::class) : new AIPS_AI_Service());
		$this->history_service = $history_service ?: ($container->has(AIPS_History_Service_Interface::class) ? $container->make(AIPS_History_Service_Interface::class) : new AIPS_History_Service());

		add_action('wp_ajax_aips_save_settings', array($this, 'ajax_save_settings'));
		add_action('wp_ajax_aips_test_connection', array($this, 'ajax_test_connection'));
		add_action('wp_ajax_aips_flush_notification_digest', array($this, 'ajax_flush_notification_digest'));
		add_action('wp_ajax_aips_reset_settings_tab', array($this, 'ajax_reset_settings_tab'));
		add_action('wp_ajax_aips_export_settings', array($this, 'ajax_export_settings'));
		add_action('wp_ajax_aips_import_settings', array($this, 'ajax_import_settings'));
		add_action('wp_ajax_aips_refresh_ai_models', array($this, 'ajax_refresh_ai_models'));
	}

	/**
	 * Save one settings payload via AJAX without reloading the page.
	 *
	 * @return void
	 */
	public function ajax_save_settings() {
		$this->verify_request();

		$settings = isset($_POST['settings']) ? wp_unslash($_POST['settings']) : array();

		if (!is_array($settings)) {
			AIPS_Ajax_Response::invalid_request(__('Invalid settings payload.', 'ai-post-scheduler'));
		}

		AIPS_Settings::register_setting_schema(new AIPS_Settings_UI());
		$registry = AIPS_Settings_Registry::instance();
		$updated = array();

		$pending_writes = array();
		foreach ($settings as $option_name => $raw_value) {
			$option_name = is_string($option_name) ? sanitize_key($option_name) : '';

			if (empty($option_name) || !$registry->has_definition($option_name)) {
				continue;
			}

			$definition = $registry->get_definition($option_name);
			if (null === $definition->get_type() || $definition->is_action() || !empty($definition->get_control_option('sub_key')) || '_action_virtual' === $definition->get_control_option('parent_key')) {
				continue;
			}
			if (is_array($raw_value) && $definition->get_type() !== AIPS_Setting_Definition::TYPE_ARRAY) {
				continue;
			}

			$sanitized_value = has_filter("sanitize_option_{$option_name}")
				? sanitize_option($option_name, $raw_value)
				: $definition->sanitize($raw_value);
			$pending_writes[$option_name] = $sanitized_value;
		}

		if (empty($pending_writes)) {
			AIPS_Ajax_Response::invalid_request(__('No valid settings were provided.', 'ai-post-scheduler'));
		}

		if (function_exists('get_settings_errors')) {
			$errors = array_filter(get_settings_errors(), static function($err) {
				return isset($err['type']) && 'error' === $err['type'];
			});
			if (!empty($errors)) {
				$first = reset($errors);
				AIPS_Ajax_Response::error(array(
					'message' => isset($first['message']) ? (string) $first['message'] : __('One or more settings failed validation.', 'ai-post-scheduler'),
					'updated' => array(),
				));
			}
		}

		$updated = array();
		foreach ($pending_writes as $option_name => $sanitized_value) {
			AIPS_Config::get_instance()->set_option($option_name, $sanitized_value);
			$this->cleanup_legacy_option($option_name);
			$updated[] = $option_name;
		}

		AIPS_Ajax_Response::success(array(
			'message' => __('Settings saved successfully.', 'ai-post-scheduler'),
			'updated' => array_values($updated),
		));
	}

	/**
	 * Delete deprecated legacy options superseded by a saved, reset, or imported primary option.
	 *
	 * @param string $option_name Primary option name.
	 * @return void
	 */
	private function cleanup_legacy_option($option_name) {
		if ('aips_topic_similarity_threshold' === $option_name) {
			delete_option('aips_author_topic_auto_approval_max_similarity');
		} elseif ('aips_indexer_similarity_threshold' === $option_name) {
			delete_option('aips_indexer_post_cluster_threshold');
		}
	}

	/**
	 * Handle AJAX request to test AI connection.
	 *
	 * @return void
	 */
	public function ajax_test_connection() {
		$this->verify_request();

		$prompt  = 'Say "Hello World" in 2 words.';
		$options = array(
			'max_tokens' => 20,
		);
		$history = $this->history_service->create(
			'settings_connection_test',
			array(
				'user_id' => get_current_user_id(),
			)
		);

		$history->record(
			'activity',
			__('Testing AI connection from the settings screen.', 'ai-post-scheduler'),
			array(
				'source' => 'settings_ui',
			)
		);
		$history->record(
			'ai_request',
			__('Settings connection test prompt sent to AI.', 'ai-post-scheduler'),
			array(
				'prompt'  => $prompt,
				'options' => $options,
			)
		);

		$result = $this->ai_service->generate_text($prompt, $options);

		if (is_wp_error($result)) {
			$history->record_error(
				__('AI settings connection test failed.', 'ai-post-scheduler'),
				array(
					'error_code' => $result->get_error_code(),
				),
				$result
			);
			$history->complete_failure(
				$result->get_error_message(),
				array(
					'error_code' => $result->get_error_code(),
				)
			);

			AIPS_Ajax_Response::error(array('message' => wp_strip_all_tags($result->get_error_message())));
		}

		$history->record(
			'ai_response',
			__('Settings connection test response received.', 'ai-post-scheduler'),
			null,
			$result
		);
		$history->complete_success();

		// SECURITY: Both messages are plain text. The AI response and provider error
		// text are untrusted, so every client must insert them as text or escape
		// them first (admin.js escapes; admin-ai-errors.js uses .text()).
		AIPS_Ajax_Response::success(array('message' => __('Connection successful! AI response: ', 'ai-post-scheduler') . wp_strip_all_tags((string) $result)));
	}

	/**
	 * Flush and send the pending summarized notification digest immediately.
	 *
	 * @return void
	 */
	public function ajax_flush_notification_digest() {
		$this->verify_request();

		$notifications = AIPS_Notifications::instance();
		$queue_count = $notifications->get_digest_queue_count();

		if ($queue_count === 0) {
			AIPS_Ajax_Response::success(array(
				'message'     => __('There are no pending notifications in the digest queue.', 'ai-post-scheduler'),
				'queue_count' => 0,
			));
		}

		$flushed = $notifications->flush_digest_queue();

		AIPS_Ajax_Response::success(array(
			'message'     => sprintf(
				/* translators: %d: number of flushed notifications */
				_n('Successfully sent digest with %d notification.', 'Successfully sent digest with %d notifications.', $flushed, 'ai-post-scheduler'),
				$flushed
			),
			'queue_count' => 0,
		));
	}

	/**
	 * Reset all persisted, non-secret settings on the active tab back to their registry defaults.
	 *
	 * @return void
	 */
	public function ajax_reset_settings_tab() {
		$this->verify_request();

		$tab = isset($_POST['tab']) ? sanitize_key(wp_unslash($_POST['tab'])) : '';
		$registry = AIPS_Settings_Registry::instance();

		if (empty($tab) || !$registry->get_tab($tab)) {
			AIPS_Ajax_Response::invalid_request(__('Invalid settings tab.', 'ai-post-scheduler'));
		}

		$definitions = $registry->get_persisted_definitions_by_tab($tab);
		if (empty($definitions)) {
			AIPS_Ajax_Response::invalid_request(__('No resettable settings found for this tab.', 'ai-post-scheduler'));
		}

		AIPS_Settings::register_setting_schema(new AIPS_Settings_UI());
		$config   = AIPS_Config::get_instance();
		$reset    = array();
		$defaults = array();

		foreach ($definitions as $key => $definition) {
			$default   = $definition->get_default();
			$sanitized = has_filter("sanitize_option_{$key}")
				? sanitize_option($key, $default)
				: $definition->sanitize($default);
			$config->set_option($key, $sanitized);
			$this->cleanup_legacy_option($key);
			$reset[]        = $key;
			$defaults[$key] = $sanitized;
		}

		AIPS_Ajax_Response::success(array(
			'message'  => sprintf(
				/* translators: %d: number of reset settings */
				_n('Reset %d setting to its default value.', 'Reset %d settings to their default values.', count($reset), 'ai-post-scheduler'),
				count($reset)
			),
			'reset'    => $reset,
			'defaults' => $defaults,
		));
	}

	/**
	 * Export all persisted, non-secret AIPS settings as a versioned JSON payload.
	 *
	 * @return void
	 */
	public function ajax_export_settings() {
		$this->verify_request();

		$registry = AIPS_Settings_Registry::instance();
		$config   = AIPS_Config::get_instance();
		$secrets  = $registry->get_secret_keys();
		$exported = array();

		foreach ($registry->get_all_definitions() as $key => $definition) {
			if (null === $definition->get_type() || $definition->is_action()) {
				continue;
			}
			if (!empty($definition->get_control_option('sub_key')) || '_action_virtual' === $definition->get_control_option('parent_key')) {
				continue;
			}
			if (in_array($key, $secrets, true)) {
				continue;
			}
			// Only export user-configurable settings (skip internal state markers with no tab/section unless notification preferences).
			if (empty($definition->get_tab()) && 'aips_notification_preferences' !== $key) {
				continue;
			}

			$exported[$key] = $config->get_option($key, $definition->get_default());
		}

		AIPS_Ajax_Response::success(array(
			'filename' => 'aips-settings-' . gmdate('Y-m-d') . '.json',
			'payload'  => array(
				'plugin'      => 'ai-post-scheduler',
				'version'     => defined('AIPS_VERSION') ? AIPS_VERSION : '1.0.0',
				'exported_at' => gmdate('c'),
				'settings'    => $exported,
			),
		));
	}

	/**
	 * Import AIPS settings from a JSON payload, ignoring unknown and secret keys.
	 *
	 * @return void
	 */
	public function ajax_import_settings() {
		$this->verify_request();

		$raw_payload = isset($_POST['payload']) ? wp_unslash($_POST['payload']) : '';
		if (is_string($raw_payload)) {
			$decoded = json_decode($raw_payload, true);
		} elseif (is_array($raw_payload)) {
			$decoded = $raw_payload;
		} else {
			$decoded = null;
		}

		if (!is_array($decoded) || empty($decoded['settings']) || !is_array($decoded['settings'])) {
			AIPS_Ajax_Response::invalid_request(__('Invalid settings JSON file. Expected an object with a "settings" map.', 'ai-post-scheduler'));
		}

		AIPS_Settings::register_setting_schema(new AIPS_Settings_UI());
		$registry = AIPS_Settings_Registry::instance();
		$config   = AIPS_Config::get_instance();
		$secrets  = $registry->get_secret_keys();
		$imported = array();
		$skipped  = array();

		foreach ($decoded['settings'] as $option_name => $raw_value) {
			$option_name = is_string($option_name) ? sanitize_key($option_name) : '';

			if (empty($option_name) || !$registry->has_definition($option_name) || in_array($option_name, $secrets, true)) {
				$skipped[] = $option_name;
				continue;
			}

			$definition = $registry->get_definition($option_name);
			if (null === $raw_value || null === $definition->get_type() || $definition->is_action() || !empty($definition->get_control_option('sub_key')) || '_action_virtual' === $definition->get_control_option('parent_key')) {
				$skipped[] = $option_name;
				continue;
			}
			if (is_array($raw_value) && $definition->get_type() !== AIPS_Setting_Definition::TYPE_ARRAY) {
				$skipped[] = $option_name;
				continue;
			}

			$sanitized_value = has_filter("sanitize_option_{$option_name}")
				? sanitize_option($option_name, $raw_value)
				: $definition->sanitize($raw_value);
			$config->set_option($option_name, $sanitized_value);
			$this->cleanup_legacy_option($option_name);
			$imported[] = $option_name;
		}

		if (empty($imported)) {
			AIPS_Ajax_Response::invalid_request(__('No valid settings were found in the imported file.', 'ai-post-scheduler'));
		}

		AIPS_Ajax_Response::success(array(
			'message'        => sprintf(
				/* translators: %d: number of imported settings */
				_n('Imported %d setting successfully. Reloading page…', 'Imported %d settings successfully. Reloading page…', count($imported), 'ai-post-scheduler'),
				count($imported)
			),
			'imported_count' => count($imported),
			'skipped_count'  => count($skipped),
			'imported'       => $imported,
		));
	}

	/**
	 * Refresh the cached WordPress AI Client model catalog.
	 *
	 * @return void
	 */
	public function ajax_refresh_ai_models() {
		$this->verify_request();

		$provider = new AIPS_WP_AI_Client_Provider();
		$models   = array();
		foreach ( array( 'text', 'json', 'image', 'embeddings' ) as $type ) {
			$models[ $type ] = $provider->get_available_models_by_connector( 'text' === $type, $type, true );
		}

		AIPS_Ajax_Response::success(array(
			'message' => __('AI model catalog refreshed.', 'ai-post-scheduler'),
			'groups'  => $models,
		));
	}

	/**
	 * Validate AJAX nonce and permissions.
	 *
	 * @return void
	 */
	private function verify_request() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
	}
}

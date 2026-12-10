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
		add_action('wp_ajax_aips_send_test_notification_email', array($this, 'ajax_send_test_notification_email'));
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

		foreach ($settings as $option_name => $raw_value) {
			$option_name = is_string($option_name) ? sanitize_key($option_name) : '';

			if (empty($option_name) || !$registry->has_definition($option_name)) {
				continue;
			}

			$definition = $registry->get_definition($option_name);
			if (is_array($raw_value) && $definition->get_type() !== AIPS_Setting_Definition::TYPE_ARRAY) {
				continue;
			}

			$sanitized_value = $definition->sanitize($raw_value);
			$sanitized_value = sanitize_option($option_name, $sanitized_value);
			AIPS_Config::get_instance()->set_option($option_name, $sanitized_value);
			$updated[] = $option_name;
		}

		if (empty($updated)) {
			AIPS_Ajax_Response::invalid_request(__('No valid settings were provided.', 'ai-post-scheduler'));
		}

		AIPS_Ajax_Response::success(array(
			'message' => __('Settings saved successfully.', 'ai-post-scheduler'),
			'updated' => array_values($updated),
		));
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

			AIPS_Ajax_Response::error(array('message' => $result->get_error_message()));
		}

		$history->record(
			'ai_response',
			__('Settings connection test response received.', 'ai-post-scheduler'),
			null,
			$result
		);
		$history->complete_success();

		// SECURITY: Escape the AI response before sending it to the browser to prevent XSS.
		// Even though the prompt is hardcoded ("Say Hello World"), the AI response should be treated as untrusted.
		AIPS_Ajax_Response::success(array('message' => __('Connection successful! AI response: ', 'ai-post-scheduler') . esc_html($result)));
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
	 * Send a test notification email so the design can be checked in a real client.
	 *
	 * Renders the chosen notification type through the live view factory and
	 * renderer, with representative sample data, and mails it to the current user.
	 *
	 * @return void
	 */
	public function ajax_send_test_notification_email() {
		$this->verify_request();

		$type = isset($_POST['notification_type']) ? sanitize_key(wp_unslash($_POST['notification_type'])) : '';

		$selectable = AIPS_Email_Preview::selectable_types();

		if ('' === $type || !isset($selectable[$type])) {
			AIPS_Ajax_Response::invalid_request(__('Choose a notification type to preview.', 'ai-post-scheduler'));
		}

		// Test emails go to the requesting administrator, never to the configured
		// recipient list: this is a design check, not a notification.
		$recipient = sanitize_email((string) wp_get_current_user()->user_email);

		if (empty($recipient) || !is_email($recipient)) {
			AIPS_Ajax_Response::error(array(
				'message' => __('Your user account has no valid email address to send the test to.', 'ai-post-scheduler'),
			));
		}

		$notifications = AIPS_Notifications::instance();

		// Mirror the live gate. A type whose template a plugin registered or
		// replaced sends its own `{{token}}` body, so rendering the designed
		// layout here would show a preview that no real send ever produces.
		if (!$notifications->uses_design_system_for($type)) {
			AIPS_Ajax_Response::error(array(
				'message' => sprintf(
					/* translators: %s: notification type label */
					__('"%s" uses a custom template body, so there is no designed layout to preview.', 'ai-post-scheduler'),
					$selectable[$type]
				),
			));
		}

		$preview = new AIPS_Email_Preview();
		$view    = $notifications->build_email_view($type, $preview->context_for($type));

		if (!$view instanceof AIPS_Email_View) {
			AIPS_Ajax_Response::error(array(
				'message' => __('Could not build a preview for that notification type.', 'ai-post-scheduler'),
			));
		}

		$subject = sprintf(
			/* translators: %s: notification type label */
			__('[Test] %s', 'ai-post-scheduler'),
			$view->get('subject', $selectable[$type])
		);

		// Goes out through the same renderer and multipart path as a live send.
		$sent = $notifications->send_rendered_email($recipient, $subject, $view);

		if (!$sent) {
			AIPS_Ajax_Response::error(array(
				'message' => __('The test email could not be rendered or sent. Check this site\'s mail configuration.', 'ai-post-scheduler'),
			));
		}

		AIPS_Ajax_Response::success(array(
			'message' => sprintf(
				/* translators: 1: notification type label, 2: recipient email address */
				__('Sent a "%1$s" test email to %2$s.', 'ai-post-scheduler'),
				$selectable[$type],
				$recipient
			),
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

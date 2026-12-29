<?php
/**
 * Tests for AIPS_Settings_Registry.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Settings_Registry extends WP_UnitTestCase {

	public function tearDown(): void {
		AIPS_Settings_Registry::reset();
		parent::tearDown();
	}

	public function test_singleton_instance() {
		$instance1 = AIPS_Settings_Registry::instance();
		$instance2 = AIPS_Settings_Registry::instance();
		$this->assertSame( $instance1, $instance2 );

		AIPS_Settings_Registry::reset();
		$instance3 = AIPS_Settings_Registry::instance();
		$this->assertNotSame( $instance1, $instance3 );
	}

	public function test_default_tabs_registered() {
		$registry = AIPS_Settings_Registry::instance();
		$tabs     = $registry->get_tabs();

		$expected_tabs = array(
			'settings-general',
			'settings-ai',
			'settings-ai-models',
			'settings-embeddings',
			'settings-ai-assistance',
			'settings-content-strategy',
			'settings-linking',
			'settings-feedback',
			'settings-notifications',
			'settings-resilience',
			'settings-cache',
			'settings-api-keys',
			'settings-developers',
		);

		foreach ( $expected_tabs as $tab_key ) {
			$this->assertArrayHasKey( $tab_key, $tabs, "Expected tab {$tab_key} to be registered" );
			$this->assertNotEmpty( $tabs[ $tab_key ]['label'] );
		}
	}

	public function test_connector_model_setting_is_registered_and_sanitized() {
			$registry = AIPS_Settings_Registry::instance();
			$definition = $registry->get_definition( 'aips_wp_ai_connector_models' );

			$this->assertNotNull( $definition );
			$this->assertSame( AIPS_Setting_Definition::TYPE_ARRAY, $definition->get_type() );
			$this->assertSame( 'settings-ai-models', $definition->get_tab() );
			$this->assertSame(
				array(
					'anthropic' => array( 'text' => 'claude-sonnet', 'embeddings' => 'embed-model' ),
				),
				$definition->sanitize( array(
					'Anthropic' => array(
						'text'       => 'claude-sonnet',
						'embeddings' => 'embed-model',
						'unknown'    => 'ignored',
					),
					'openai' => 'invalid',
				) )
			);
		}

		public function test_new_provider_dependencies_use_supported_shape() {
			$registry = AIPS_Settings_Registry::instance();

			$expected = array(
				'aips_ai_model'                  => 'wp_ai_client',
				'aips_ai_model_text'             => 'wp_ai_client',
				'aips_ai_model_json'             => 'wp_ai_client',
				'aips_ai_model_image'            => 'wp_ai_client',
				'aips_ai_model_embeddings'       => 'wp_ai_client',
				'aips_ai_env_id'                 => 'meow',
			);
			foreach ( $expected as $key => $expected_value ) {
				$definition = $registry->get_definition( $key );
				$this->assertNotNull( $definition );
				$this->assertSame( 'aips_ai_provider', $definition->get_dependencies()['field'] );
				$this->assertSame( $expected_value, $definition->get_dependencies()['value'] );
			}

			$this->assertEmpty( $registry->get_definition( 'aips_refresh_ai_models_action' )->get_dependencies() );
			$this->assertEmpty( $registry->get_definition( 'aips_wp_ai_connector_models' )->get_dependencies() );
		}

		public function test_model_selector_has_accessible_label() {
			$html = AIPS_Settings_Registry::render_model_selector_field(
				'aips_ai_model_text',
				'Use connector default',
				'Text Generation Model',
				'text'
			);

			$this->assertStringContainsString( 'class="screen-reader-text" for="aips_ai_model_text_select"', $html );
			$this->assertStringContainsString( '<select id="aips_ai_model_text_select"', $html );
	}

	public function test_sections_by_tab() {
		$registry = AIPS_Settings_Registry::instance();
		$general_sections = $registry->get_sections_by_tab( 'settings-general' );

		$this->assertArrayHasKey( 'aips_general_section', $general_sections );
		$this->assertArrayHasKey( 'aips_post_images_section', $general_sections );
	}

	public function test_get_definition() {
		$registry = AIPS_Settings_Registry::instance();

		$this->assertTrue( $registry->has_definition( 'aips_default_post_status' ) );
		$this->assertFalse( $registry->has_definition( 'aips_non_existent_key_123' ) );

		$def = $registry->get_definition( 'aips_default_post_status' );
		$this->assertInstanceOf( AIPS_Setting_Definition::class, $def );
		$this->assertSame( 'draft', $def->get_default() );
		$this->assertSame( 'settings-general', $def->get_tab() );
		$this->assertSame( 'aips_general_section', $def->get_section() );
	}

	public function test_select_definitions_have_renderable_choices() {
		$registry = AIPS_Settings_Registry::instance();
		$renderer = new AIPS_Settings_Form_Renderer();
		$definitions = $registry->get_all_definitions();

		foreach ( $definitions as $key => $definition ) {
			$control_type = $definition->get_control_type();
			if ( ! in_array( $control_type, array( AIPS_Setting_Definition::CONTROL_SELECT, AIPS_Setting_Definition::CONTROL_MULTISELECT ), true ) ) {
				continue;
			}
			if ( ! empty( $definition->get_control_option( 'visual_parent' ) ) ) {
				continue;
			}

			$options        = $definition->get_control_option( 'options' );
			$render_callback = $definition->get_render_callback();
			$this->assertTrue(
				is_array( $options ) || is_callable( $options ) || is_callable( $render_callback ),
				sprintf( 'Choice control "%s" must define choices or a custom renderer.', $key )
			);
			if ( ! is_callable( $render_callback ) ) {
				$choices = is_callable( $options ) ? call_user_func( $options ) : $options;
				$this->assertNotEmpty( $choices, sprintf( 'Choice control "%s" must have at least one available choice.', $key ) );
			}

			$html = $renderer->get_field_html( $definition, $definition->get_default() );
			if ( AIPS_Setting_Definition::CONTROL_SELECT === $control_type ) {
				$this->assertStringContainsString( '<select', $html, sprintf( 'Select setting "%s" must render a select element.', $key ) );
				$this->assertStringContainsString( '<option', $html, sprintf( 'Select setting "%s" must render at least one option.', $key ) );
			} else {
				$this->assertNotEmpty( $html, sprintf( 'Multiselect setting "%s" must render its control.', $key ) );
			}
		}
	}

	public function test_get_definitions_by_tab_and_section() {
		$registry = AIPS_Settings_Registry::instance();

		$general_settings = $registry->get_definitions_by_tab( 'settings-general' );
		$this->assertArrayHasKey( 'aips_default_post_status', $general_settings );
		$this->assertArrayHasKey( 'aips_default_category', $general_settings );

		$general_section_settings = $registry->get_definitions_by_section( 'aips_general_section' );
		$this->assertArrayHasKey( 'aips_default_post_status', $general_section_settings );
		$this->assertArrayNotHasKey( 'aips_max_post_images_limit', $general_section_settings );
	}

	public function test_custom_registration() {
		$registry = AIPS_Settings_Registry::instance();

		$custom_def = new AIPS_Setting_Definition( array(
			'key'     => 'aips_custom_test_option',
			'type'    => AIPS_Setting_Definition::TYPE_STRING,
			'default' => 'custom_default',
			'tab'     => 'settings-developers',
			'section' => 'aips_developers_section',
		) );

		$registry->register( $custom_def );

		$this->assertTrue( $registry->has_definition( 'aips_custom_test_option' ) );
		$defaults = $registry->get_defaults();
		$this->assertArrayHasKey( 'aips_custom_test_option', $defaults );
		$this->assertSame( 'custom_default', $defaults['aips_custom_test_option'] );
	}

	public function test_defaults_match_aips_config() {
		$registry = AIPS_Settings_Registry::instance();
		$defaults = $registry->get_defaults();

		$config_defaults = AIPS_Config::get_instance()->get_default_options();

		$this->assertSame( count( $defaults ), count( $config_defaults ) );
		$this->assertSame( $defaults, $config_defaults );
	}

	/**
	 * Connector timing settings: key, default, minimum, maximum.
	 *
	 * @return array<string,array{0:string,1:int,2:int,3:int}>
	 */
	public function connector_timing_settings() {
		return array(
			'request timeout' => array( 'aips_wp_ai_request_timeout', 90, 30, 300 ),
			'failure pause'   => array( 'aips_wp_ai_connector_cooldown', 60, 0, 3600 ),
			'account pause'   => array( 'aips_wp_ai_connector_config_cooldown', 900, 0, 86400 ),
		);
	}

	/**
	 * @dataProvider connector_timing_settings
	 */
	public function test_connector_timing_settings_have_defaults_and_limits( $key, $default, $min, $max ) {
		$definition = AIPS_Settings_Registry::instance()->get_definition( $key );

		$this->assertSame( 'settings-resilience', $definition->get_tab() );
		$this->assertSame( $default, AIPS_Config::get_instance()->get_default_options()[ $key ] );
		$this->assertSame( $min, $definition->sanitize( '' ) );
		$this->assertSame( $max, $definition->sanitize( (string) ( $max + 1 ) ) );
		$this->assertSame( $default, $definition->sanitize( (string) $default ) );
	}

	public function test_section_alignments() {
		$registry = AIPS_Settings_Registry::instance();

		// Clicks and silos section alignment
		$click_def = $registry->get_definition( 'aips_link_click_tracking_enabled' );
		$this->assertNotNull( $click_def );
		$this->assertSame( 'aips_link_clicks_section', $click_def->get_section() );

		$silo_def = $registry->get_definition( 'aips_silo_guide_enabled' );
		$this->assertNotNull( $silo_def );
		$this->assertSame( 'aips_silo_section', $silo_def->get_section() );

		// Notifications sections
		$email_def = $registry->get_definition( 'aips_review_notifications_email' );
		$this->assertNotNull( $email_def );
		$this->assertSame( 'aips_notifications_delivery_section', $email_def->get_section() );

		$gen_failed_def = $registry->get_definition( 'aips_notification_preferences_generation_failed' );
		$this->assertNotNull( $gen_failed_def );
		$this->assertSame( 'aips_notifications_system_section', $gen_failed_def->get_section() );

		$post_gen_def = $registry->get_definition( 'aips_notification_preferences_post_generated' );
		$this->assertNotNull( $post_gen_def );
		$this->assertSame( 'aips_notifications_content_section', $post_gen_def->get_section() );

		$tmpl_def = $registry->get_definition( 'aips_notification_preferences_template_generated' );
		$this->assertNotNull( $tmpl_def );
		$this->assertSame( 'aips_notifications_automation_section', $tmpl_def->get_section() );

		$digest_def = $registry->get_definition( 'aips_notification_preferences_daily_digest' );
		$this->assertNotNull( $digest_def );
		$this->assertSame( 'aips_notifications_digests_section', $digest_def->get_section() );

		$action_def = $registry->get_definition( 'aips_notif_digest_actions' );
		$this->assertNotNull( $action_def );
		$this->assertSame( 'aips_notifications_summarized_digest_section', $action_def->get_section() );

		// Custom dropdown render callbacks for native WP functions
		$cat_def = $registry->get_definition( 'aips_default_category' );
		$this->assertNotNull( $cat_def );
		$this->assertTrue( is_callable( $cat_def->get_control_option( 'render_callback' ) ) );

		$author_def = $registry->get_definition( 'aips_default_post_author' );
		$this->assertNotNull( $author_def );
		$this->assertTrue( is_callable( $author_def->get_control_option( 'render_callback' ) ) );
	}

	public function test_composite_controls_and_visual_parents() {
		$registry = AIPS_Settings_Registry::instance();

		// 1. AI Connectors
		$connectors_def = $registry->get_definition( 'aips_wp_ai_connectors' );
		$this->assertNotNull( $connectors_def );
		$this->assertTrue( $connectors_def->is_action() );
		$this->assertNull( $connectors_def->get_type() );
		$this->assertTrue( is_callable( $connectors_def->get_render_callback() ) );

		$mode_def = $registry->get_definition( 'aips_wp_ai_connector_mode' );
		$this->assertNotNull( $mode_def );
		$this->assertSame( 'aips_wp_ai_connectors', $mode_def->get_control_option( 'visual_parent' ) );

		$ids_def = $registry->get_definition( 'aips_wp_ai_connector_ids' );
		$this->assertNotNull( $ids_def );
		$this->assertSame( 'aips_wp_ai_connectors', $ids_def->get_control_option( 'visual_parent' ) );

		// 2. GSC Panel
		$gsc_def = $registry->get_definition( 'aips_gsc' );
		$this->assertNotNull( $gsc_def );
		$this->assertTrue( $gsc_def->is_action() );
		$this->assertTrue( is_callable( $gsc_def->get_render_callback() ) );

		$gsc_sa_def = $registry->get_definition( 'aips_gsc_service_account' );
		$this->assertNotNull( $gsc_sa_def );
		$this->assertSame( 'aips_gsc', $gsc_sa_def->get_control_option( 'visual_parent' ) );

		// 3. Shortcode Action Card
		$shortcode_def = $registry->get_definition( 'aips_related_posts_shortcode' );
		$this->assertNotNull( $shortcode_def );
		$this->assertTrue( $shortcode_def->is_action() );
		$this->assertTrue( is_callable( $shortcode_def->get_render_callback() ) );

		// 4. Specialized render callbacks
		$env_def = $registry->get_definition( 'aips_embeddings_env_id' );
		$this->assertNotNull( $env_def );
		$this->assertTrue( is_callable( $env_def->get_render_callback() ) );

		$retention_def = $registry->get_definition( 'aips_source_archive_retention_days' );
		$this->assertNotNull( $retention_def );
		$this->assertTrue( is_callable( $retention_def->get_render_callback() ) );

		$approval_def = $registry->get_definition( 'aips_author_topic_auto_approval_mode' );
		$this->assertNotNull( $approval_def );
		$this->assertTrue( is_callable( $approval_def->get_render_callback() ) );
	}

	public function test_dead_settings_removed_and_gsc_registered() {
		$registry = AIPS_Settings_Registry::instance();

		$removed = array(
			'aips_log_retention_days',
			'aips_cache_monitor_metrics_enabled',
			'aips_cache_monitor_full_value_debug_only',
			'aips_cache_monitor_live_refresh_enabled',
			'aips_cache_monitor_live_refresh_interval',
		);
		foreach ( $removed as $key ) {
			$this->assertFalse( $registry->has_definition( $key ), "Expected dead setting {$key} to be removed" );
		}

		$sections = $registry->get_sections();
		$this->assertArrayHasKey( 'aips_gsc_section', $sections );
		$this->assertSame( 'settings-api-keys', $sections['aips_gsc_section']['tab'] );

		$gsc_sa = $registry->get_definition( 'aips_gsc_service_account' );
		$this->assertSame( array( 'AIPS_GSC_Client', 'sanitize_credentials' ), $gsc_sa->get_sanitize_callback() );
	}

	public function test_all_ui_sections_and_select_options_are_valid() {
		$registry = AIPS_Settings_Registry::instance();
		$sections = $registry->get_sections();

		foreach ( $sections as $section_id => $section ) {
			$this->assertNotEmpty( $section['description'], "Expected section {$section_id} to have a description" );
		}

		foreach ( $registry->get_all_definitions() as $key => $def ) {
			$section = $def->get_section();
			if ( empty( $section ) ) {
				continue;
			}

			$this->assertArrayHasKey( $section, $sections, "Setting {$key} references unregistered section {$section}" );
			$this->assertSame(
				$sections[ $section ]['tab'],
				$def->get_tab(),
				"Setting {$key} tab ({$def->get_tab()}) does not match section {$section} tab ({$sections[ $section ]['tab']})"
			);

			// Skip visual children, virtual actions, and notification sub-keys for select/description checks.
			if ( ! empty( $def->get_control_option( 'visual_parent' ) ) || ! empty( $def->get_control_option( 'sub_key' ) ) ) {
				continue;
			}

			$control_type = $def->get_control_type();
			if ( in_array( $control_type, array( AIPS_Setting_Definition::CONTROL_SELECT, AIPS_Setting_Definition::CONTROL_MULTISELECT ), true ) ) {
				$has_options  = null !== $def->get_control_option( 'options' );
				$has_callback = is_callable( $def->get_render_callback() ) || is_callable( $def->get_control_option( 'render_callback' ) );
				$this->assertTrue( $has_options || $has_callback, "Select/multiselect setting {$key} must define options or a render_callback" );
			}

			if ( ! $def->is_action() ) {
				$this->assertNotEmpty( $def->get_description(), "UI setting {$key} must have a non-empty description" );
			}
		}
	}

	public function test_duration_control_renders_inline_number_and_unit() {
		$registry = AIPS_Settings_Registry::instance();
		$def      = $registry->get_definition( 'aips_history_log_retention_value' );
		$renderer = new AIPS_Settings_Form_Renderer();
		$html     = $renderer->get_field_html( $def, 60 );

		$this->assertStringContainsString( 'aips-duration-field', $html );
		$this->assertStringContainsString( 'name="aips_history_log_retention_value"', $html );
		$this->assertStringContainsString( 'name="aips_history_log_retention_unit"', $html );
	}

	public function test_cache_default_ttl_is_wired_to_aips_cache() {
		AIPS_Cache::reset_default_ttl_cache();
		update_option( 'aips_cache_default_ttl', 1200 );
		AIPS_Cache::reset_default_ttl_cache();
		$this->assertSame( 1200, AIPS_Cache::get_default_ttl() );

		update_option( 'aips_cache_default_ttl', 10 );
		AIPS_Cache::reset_default_ttl_cache();
		$this->assertSame( 60, AIPS_Cache::get_default_ttl() );

		delete_option( 'aips_cache_default_ttl' );
		AIPS_Cache::reset_default_ttl_cache();
		$this->assertSame( 3600, AIPS_Cache::get_default_ttl() );
	}

	public function test_render_callback_fields_preserve_dependencies_and_descriptions() {
		$manager = new AIPS_Settings_Manager();
		ob_start();
		$manager->render_field_callback( array( 'key' => 'aips_embeddings_env_id' ) );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'data-aips-depends-on="aips_embeddings_enabled"', $html );
		$this->assertStringContainsString( 'id="aips_embeddings_env_id_desc"', $html );

		$gsc_prop = AIPS_Settings_Registry::instance()->get_definition( 'aips_gsc_property' );
		$this->assertSame( array( 'AIPS_GSC_Client', 'sanitize_property' ), $gsc_prop->get_sanitize_callback() );
	}

	public function test_retired_telemetry_and_cache_monitor_options_are_not_registered() {
		$registry = AIPS_Settings_Registry::instance();

		$this->assertFalse( $registry->has_definition( 'aips_enable_telemetry' ) );
		$this->assertFalse( $registry->has_definition( 'aips_telemetry_retention_value' ) );
		$this->assertFalse( $registry->has_definition( 'aips_telemetry_retention_unit' ) );
		$this->assertFalse( $registry->has_definition( 'aips_telemetry_prune_interval' ) );
		$this->assertFalse( $registry->has_definition( 'aips_cache_monitor_enabled' ) );
		$this->assertTrue( $registry->has_definition( 'aips_db_prune_interval' ) );
		$this->assertArrayNotHasKey( 'aips_cache_monitor_section', $registry->get_sections_by_tab( 'settings-cache' ) );
	}

	public function test_catchup_settings_sanitization_and_bounds() {
		$registry = AIPS_Settings_Registry::instance();

		$mode_def = $registry->get_definition( 'aips_catchup_mode' );
		$this->assertNotNull( $mode_def );
		$this->assertSame( 'off', $mode_def->sanitize( 'off' ) );
		$this->assertSame( 'manual', $mode_def->sanitize( 'manual' ) );
		$this->assertSame( 'auto', $mode_def->sanitize( 'auto' ) );
		$this->assertSame( 'off', $mode_def->sanitize( 'invalid_mode' ) );
		$this->assertSame( 'off', $mode_def->sanitize( array( 'auto' ) ) );

		$pub_def = $registry->get_definition( 'aips_catchup_publish_mode' );
		$this->assertNotNull( $pub_def );
		$this->assertSame( 'now', $pub_def->sanitize( 'now' ) );
		$this->assertSame( 'stagger_future', $pub_def->sanitize( 'stagger_future' ) );
		$this->assertSame( 'now', $pub_def->sanitize( 'invalid_publish_mode' ) );

		foreach ( array( 'aips_catchup_max_age_hours', 'aips_catchup_max_posts_per_tick', 'aips_catchup_max_attempts' ) as $num_key ) {
			$def = $registry->get_definition( $num_key );
			$this->assertNotNull( $def );
			$this->assertSame( 1, $def->get_control_option( 'min' ) );
			$this->assertSame( 1, $def->sanitize( 0 ) );
			$this->assertSame( 1, $def->sanitize( '0' ) );
			$this->assertSame( 5, $def->sanitize( -5 ) );
			$this->assertSame( 10, $def->sanitize( '10' ) );
		}
	}

	public function test_partial_repair_options_are_registered_in_resilience_retry_section() {
		$registry = AIPS_Settings_Registry::instance();

		$auto_repair = $registry->get_definition( 'aips_partial_auto_repair' );
		$this->assertNotNull( $auto_repair );
		$this->assertFalse( $auto_repair->get_default() );
		$this->assertSame( 'settings-resilience', $auto_repair->get_tab() );
		$this->assertSame( 'aips_resilience_retry_section', $auto_repair->get_section() );

		$max_retries = $registry->get_definition( 'aips_partial_max_retries' );
		$this->assertNotNull( $max_retries );
		$this->assertSame( 3, $max_retries->get_default() );
		$this->assertSame( 'settings-resilience', $max_retries->get_tab() );
		$this->assertSame( 'aips_resilience_retry_section', $max_retries->get_section() );
	}

	public function test_restored_notification_digest_and_generation_limit_defaults() {
		$registry = AIPS_Settings_Registry::instance();

		$digest_def = $registry->get_definition( 'aips_notif_digest_enabled' );
		$this->assertNotNull( $digest_def );
		$this->assertTrue( $digest_def->get_default() );

		$limit_def = $registry->get_definition( 'aips_generation_limit_monthly' );
		$this->assertNotNull( $limit_def );
		$this->assertSame( 3500, $limit_def->get_default() );

		$tabs = $registry->get_tabs();
		$this->assertArrayHasKey( 'settings-monetization', $tabs );
	}

	public function test_render_connector_model_settings_emits_data_connector_id_and_sanitizes_connector_keys() {
		$connectors_filter = static function() {
			return array(
				'OpenAI_Custom' => array(
					'name'           => 'OpenAI Custom',
					'type'           => 'ai_provider',
					'authentication' => array( 'method' => 'none' ),
				),
				'google' => array(
					'name'           => 'Google',
					'type'           => 'ai_provider',
					'authentication' => array( 'method' => 'none' ),
				),
			);
		};

		add_filter( 'aips_wp_ai_client_connectors', $connectors_filter );
		set_transient(
			'aips_wp_ai_available_models_v2',
			array(
				'OpenAI_Custom' => array(
					'label'  => 'OpenAI Custom',
					'models' => array(
						'gpt-4o' => array(
							'label'        => 'GPT-4o',
							'capabilities' => array( 'text_generation' ),
						),
					),
				),
				'google' => array(
					'label'  => 'Google',
					'models' => array(
						'gemini-2.5-flash' => array(
							'label'        => 'Gemini 2.5 Flash',
							'capabilities' => array( 'text_generation' ),
						),
					),
				),
			),
			HOUR_IN_SECONDS
		);

		try {
			$html = AIPS_Settings_Registry::render_connector_model_settings( array(
				'openai_custom' => array(
					'text' => 'gpt-4o',
				),
				'google' => array(
					'json' => 'gemini-custom-json',
				),
			) );
		} finally {
			remove_filter( 'aips_wp_ai_client_connectors', $connectors_filter );
			delete_transient( 'aips_wp_ai_available_models_v2' );
		}

		$this->assertStringContainsString( 'data-connector-id="openai_custom"', $html );
		$this->assertStringContainsString( 'data-connector-id="google"', $html );
		$this->assertStringNotContainsString( 'data-connector-id="OpenAI_Custom"', $html );
		$this->assertStringContainsString( 'name="aips_wp_ai_connector_models[openai_custom][text]"', $html );
		$this->assertStringNotContainsString( 'name="aips_wp_ai_connector_models[OpenAI_Custom][text]"', $html );
		$this->assertStringContainsString( '<option value="gpt-4o"  selected=\'selected\'>', $html );
		$this->assertStringContainsString( 'value="gemini-custom-json"', $html );
	}
}

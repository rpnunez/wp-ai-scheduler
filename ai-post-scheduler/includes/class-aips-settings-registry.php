<?php
/**
 * AIPS Settings Registry — declarative single source of truth for all plugin settings,
 * tabs, sections, default values, and validation rules.
 *
 * @package AI_Post_Scheduler
 * @since   3.7.25
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Settings_Registry {

	/**
	 * Singleton instance.
	 *
	 * @var AIPS_Settings_Registry|null
	 */
	private static $instance = null;

	/**
	 * Registered setting definitions indexed by option key.
	 *
	 * @var array<string, AIPS_Setting_Definition>
	 */
	private $definitions = array();

	/**
	 * Registered tabs.
	 *
	 * @var array<string, array>
	 */
	private $tabs = array();

	/**
	 * Registered sections.
	 *
	 * @var array<string, array>
	 */
	private $sections = array();

	/**
	 * Flag indicating whether default schema definitions have been loaded.
	 *
	 * @var bool
	 */
	private $bootstrapped = false;

	/**
	 * Get the singleton registry instance.
	 *
	 * @return AIPS_Settings_Registry
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Reset instance state (primarily for isolated unit tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$instance = null;
	}

	/**
	 * Protected constructor.
	 */
	protected function __construct() {
		$this->ensure_bootstrapped();
	}

	/**
	 * Ensure core tabs, sections, and setting definitions are loaded.
	 *
	 * @return void
	 */
	public function ensure_bootstrapped() {
		if ( $this->bootstrapped ) {
			return;
		}

		$this->bootstrapped = true;
		$this->register_default_tabs();
		$this->register_default_sections();
		$this->register_default_definitions();
	}

	/**
	 * Register a setting definition.
	 *
	 * @param AIPS_Setting_Definition $definition Setting definition object.
	 * @return void
	 */
	public function register( AIPS_Setting_Definition $definition ) {
		$this->definitions[ $definition->get_key() ] = $definition;
	}

	/**
	 * Register multiple setting definitions from array of raw arguments or definition objects.
	 *
	 * @param array $definitions List of definitions or arg arrays.
	 * @return void
	 */
	public function register_many( array $definitions ) {
		foreach ( $definitions as $def ) {
			if ( $def instanceof AIPS_Setting_Definition ) {
				$this->register( $def );
			} elseif ( is_array( $def ) && ! empty( $def['key'] ) ) {
				$this->register( new AIPS_Setting_Definition( $def ) );
			}
		}
	}

	/**
	 * Register a tab.
	 *
	 * @param string $key  Tab identifier (e.g. 'settings-general').
	 * @param array  $args Tab arguments (label, icon, description, order).
	 * @return void
	 */
	public function register_tab( $key, array $args ) {
		$key = sanitize_key( $key );
		$this->tabs[ $key ] = array_merge(
			array(
				'key'         => $key,
				'label'       => '',
				'icon'        => 'dashicons-admin-generic',
				'description' => '',
				'order'       => 10,
			),
			$args
		);
	}

	/**
	 * Register a settings section.
	 *
	 * @param string        $id       Section identifier.
	 * @param string        $title    Localized section title.
	 * @param string        $tab      Parent tab key.
	 * @param callable|null $callback Optional section header description callback.
	 * @param int           $order    Display order.
	 * @return void
	 */
	public function register_section( $id, $title, $tab, $callback = null, $order = 10 ) {
		$id  = sanitize_key( $id );
		$tab = sanitize_key( $tab );

		$this->sections[ $id ] = array(
			'id'       => $id,
			'title'    => $title,
			'tab'      => $tab,
			'callback' => $callback,
			'order'    => $order,
		);
	}

	/**
	 * Get all registered tab definitions.
	 *
	 * @return array<string, array>
	 */
	public function get_tabs() {
		$this->ensure_bootstrapped();
		$tabs = $this->tabs;
		uasort( $tabs, function( $a, $b ) {
			$order_a = isset( $a['order'] ) ? (int) $a['order'] : 10;
			$order_b = isset( $b['order'] ) ? (int) $b['order'] : 10;
			return $order_a <=> $order_b;
		} );
		return $tabs;
	}

	/**
	 * Get a specific tab definition.
	 *
	 * @param string $tab Tab key.
	 * @return array|null
	 */
	public function get_tab( $tab ) {
		$this->ensure_bootstrapped();
		$tab = sanitize_key( $tab );
		return isset( $this->tabs[ $tab ] ) ? $this->tabs[ $tab ] : null;
	}

	/**
	 * Get all registered section definitions.
	 *
	 * @return array<string, array>
	 */
	public function get_sections() {
		$this->ensure_bootstrapped();
		return $this->sections;
	}

	/**
	 * Get sections registered for a given tab.
	 *
	 * @param string $tab Tab identifier.
	 * @return array<string, array>
	 */
	public function get_sections_by_tab( $tab ) {
		$this->ensure_bootstrapped();
		$tab      = sanitize_key( $tab );
		$filtered = array();

		foreach ( $this->sections as $id => $section ) {
			if ( $section['tab'] === $tab ) {
				$filtered[ $id ] = $section;
			}
		}

		uasort( $filtered, function( $a, $b ) {
			$order_a = isset( $a['order'] ) ? (int) $a['order'] : 10;
			$order_b = isset( $b['order'] ) ? (int) $b['order'] : 10;
			return $order_a <=> $order_b;
		} );

		return $filtered;
	}

	/**
	 * Retrieve a setting definition by option key.
	 *
	 * @param string $key Option key.
	 * @return AIPS_Setting_Definition|null
	 */
	public function get_definition( $key ) {
		$this->ensure_bootstrapped();
		$key = sanitize_key( $key );
		return isset( $this->definitions[ $key ] ) ? $this->definitions[ $key ] : null;
	}

	/**
	 * Check if a setting definition exists.
	 *
	 * @param string $key Option key.
	 * @return bool
	 */
	public function has_definition( $key ) {
		$this->ensure_bootstrapped();
		return isset( $this->definitions[ sanitize_key( $key ) ] );
	}

	/**
	 * Get all registered setting definitions.
	 *
	 * @return array<string, AIPS_Setting_Definition>
	 */
	public function get_all_definitions() {
		$this->ensure_bootstrapped();
		return $this->definitions;
	}

	/**
	 * Get setting definitions belonging to a specific section.
	 *
	 * @param string $section Section identifier.
	 * @return array<string, AIPS_Setting_Definition>
	 */
	public function get_definitions_by_section( $section ) {
		$this->ensure_bootstrapped();
		$section  = sanitize_key( $section );
		$filtered = array();

		foreach ( $this->definitions as $key => $definition ) {
			if ( $definition->get_section() === $section ) {
				$filtered[ $key ] = $definition;
			}
		}

		return $filtered;
	}

	/**
	 * Get setting definitions belonging to a specific tab.
	 *
	 * @param string $tab Tab key.
	 * @return array<string, AIPS_Setting_Definition>
	 */
	public function get_definitions_by_tab( $tab ) {
		$this->ensure_bootstrapped();
		$tab      = sanitize_key( $tab );
		$filtered = array();

		foreach ( $this->definitions as $key => $definition ) {
			if ( $definition->get_tab() === $tab ) {
				$filtered[ $key ] = $definition;
			}
		}

		return $filtered;
	}

	/**
	 * Return the canonical associative array of all option default values.
	 *
	 * Powers AIPS_Config::get_default_options().
	 *
	 * @return array<string, mixed>
	 */
	public function get_defaults() {
		$this->ensure_bootstrapped();
		$defaults = array();

		foreach ( $this->definitions as $key => $definition ) {
			if ( null === $definition->get_type() || $definition->is_action() ) {
				continue;
			}
			if ( ! empty( $definition->get_control_option( 'sub_key' ) ) || '_action_virtual' === $definition->get_control_option( 'parent_key' ) ) {
				continue;
			}
			$defaults[ $key ] = $definition->get_default();
		}

		return $defaults;
	}

	/**
	 * Register the core default admin settings tabs.
	 *
	 * @return void
	 */
	private function register_default_tabs() {
		$tabs = array(
			'settings-general'          => array(
				'label'       => __( 'General', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-admin-generic',
				'description' => __( 'Defaults & post settings', 'ai-post-scheduler' ),
				'order'       => 10,
			),
			'settings-ai'               => array(
				'label'       => __( 'Engine', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-rest-api',
				'description' => __( 'Models & AI connection', 'ai-post-scheduler' ),
				'order'       => 20,
			),
			'settings-ai-assistance'    => array(
				'label'       => __( 'AI Assistance', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-superhero-alt',
				'description' => __( 'Suggestion behavior & privacy', 'ai-post-scheduler' ),
				'order'       => 30,
			),
			'settings-linking'          => array(
				'label'       => __( 'Internal Linking', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-admin-links',
				'description' => __( 'Link index & auto-linking', 'ai-post-scheduler' ),
				'order'       => 40,
			),
			'settings-monetization'     => array(
				'label'       => __( 'Monetization', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-money-alt',
				'description' => __( 'Affiliate links & disclosures', 'ai-post-scheduler' ),
				'order'       => 45,
			),
			'settings-feedback'         => array(
				'label'       => __( 'Feedback & Topics', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-thumbs-up',
				'description' => __( 'Deduplication & scoring', 'ai-post-scheduler' ),
				'order'       => 50,
			),
			'settings-notifications'    => array(
				'label'       => __( 'Notifications', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-email-alt',
				'description' => __( 'Email & alert channels', 'ai-post-scheduler' ),
				'order'       => 60,
			),
			'settings-resilience'       => array(
				'label'       => __( 'Resilience & Limits', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-shield',
				'description' => __( 'Failover & circuit breaker', 'ai-post-scheduler' ),
				'order'       => 70,
			),
			'settings-content-strategy' => array(
				'label'       => __( 'Content Strategy', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-art',
				'description' => __( 'Brand voice & persona', 'ai-post-scheduler' ),
				'order'       => 80,
			),
			'settings-cache'            => array(
				'label'       => __( 'Performance', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-performance',
				'description' => __( 'Caching layer & driver', 'ai-post-scheduler' ),
				'order'       => 90,
			),
			'settings-api-keys'         => array(
				'label'       => __( 'API Keys', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-admin-network',
				'description' => __( 'Third-party credentials', 'ai-post-scheduler' ),
				'order'       => 100,
			),
			'settings-developers'       => array(
				'label'       => __( 'Developers', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-editor-code',
				'description' => __( 'Debug & dev tools', 'ai-post-scheduler' ),
				'order'       => 110,
			),
		);

		foreach ( $tabs as $key => $args ) {
			$this->register_tab( $key, $args );
		}
	}

	/**
	 * Register the core default admin settings sections.
	 *
	 * @return void
	 */
	private function register_default_sections() {
		$sections = array(
			// General Tab
			array( 'aips_general_section', __( 'General Defaults', 'ai-post-scheduler' ), 'settings-general', 10 ),
			array( 'aips_post_images_section', __( 'Post Content Images', 'ai-post-scheduler' ), 'settings-general', 20 ),

			// AI Engine Tab
			array( 'aips_ai_provider_section', __( 'Content Generation AI Provider', 'ai-post-scheduler' ), 'settings-ai', 10 ),
			array( 'aips_ai_tokens_section', __( 'Token Budgets & Prompt Optimization', 'ai-post-scheduler' ), 'settings-ai', 20 ),
			array( 'aips_ai_embeddings_section', __( 'Vector Embeddings Engine & Model', 'ai-post-scheduler' ), 'settings-ai', 30 ),
			array( 'aips_ai_scope_section', __( 'Indexing Scope, Continuous Sync & Rate Limits', 'ai-post-scheduler' ), 'settings-ai', 40 ),
			array( 'aips_ai_related_posts_section', __( 'Frontend Related Posts Engine', 'ai-post-scheduler' ), 'settings-ai', 50 ),
			array( 'aips_ai_deduplication_section', __( 'Semantic Duplicate Detection & Gatekeeper Guard', 'ai-post-scheduler' ), 'settings-ai', 60 ),

			// AI Assistance Tab
			array( 'aips_ai_assistance_section', __( 'AI Assistance', 'ai-post-scheduler' ), 'settings-ai-assistance', 10 ),

			// Internal Linking Tab
			array( 'aips_link_index_section', __( 'Internal Link Index & Graph', 'ai-post-scheduler' ), 'settings-linking', 10 ),
			array( 'aips_link_rules_section', __( 'Manual Link Rules & Anchor Optimization', 'ai-post-scheduler' ), 'settings-linking', 20 ),
			array( 'aips_link_clicks_section', __( 'Link Click Tracking', 'ai-post-scheduler' ), 'settings-linking', 25 ),
			array( 'aips_silo_section', __( 'Topic Silos & Silo Guide Insertion', 'ai-post-scheduler' ), 'settings-linking', 30 ),
			array( 'aips_ai_autolink_section', __( 'Contextual Internal Auto-Linking Engine', 'ai-post-scheduler' ), 'settings-linking', 40 ),

			// Monetization Tab
			array( 'aips_monetization_rules_section', __( 'Affiliate Linking Rules & Caps', 'ai-post-scheduler' ), 'settings-monetization', 10 ),
			array( 'aips_monetization_disclosure_section', __( 'FTC Affiliate Disclosure Notice', 'ai-post-scheduler' ), 'settings-monetization', 20 ),
			array( 'aips_monetization_lifecycle_section', __( 'Deal Expiration', 'ai-post-scheduler' ), 'settings-monetization', 30 ),

			// Feedback & Topics Tab
			array( 'aips_authors_section', __( 'Author Persona Management & Topic Approval', 'ai-post-scheduler' ), 'settings-feedback', 10 ),
			array( 'aips_feedback_section', __( 'Feedback & Scoring Configuration', 'ai-post-scheduler' ), 'settings-feedback', 20 ),

			// Notifications Tab
			array( 'aips_notifications_delivery_section', __( 'Email Routing & Delivery', 'ai-post-scheduler' ), 'settings-notifications', 10 ),
			array( 'aips_notifications_system_section', __( 'System Health & Resilience Alerts', 'ai-post-scheduler' ), 'settings-notifications', 20 ),
			array( 'aips_notifications_content_section', __( 'Content & Editorial Workflow Alerts', 'ai-post-scheduler' ), 'settings-notifications', 30 ),
			array( 'aips_notifications_automation_section', __( 'Automation & Operational Maintenance', 'ai-post-scheduler' ), 'settings-notifications', 40 ),
			array( 'aips_notifications_summarized_digest_section', __( 'Summarized Notification Digest', 'ai-post-scheduler' ), 'settings-notifications', 50 ),
			array( 'aips_notifications_digests_section', __( 'Scheduled Activity Digests & Reports', 'ai-post-scheduler' ), 'settings-notifications', 60 ),

			// Resilience & Limits Tab
			array( 'aips_resilience_retry_section', __( 'Retry & Backoff Policy', 'ai-post-scheduler' ), 'settings-resilience', 10 ),
			array( 'aips_resilience_connector_section', __( 'WordPress AI Connector Timeouts', 'ai-post-scheduler' ), 'settings-resilience', 15 ),
			array( 'aips_resilience_rate_limit_section', __( 'API Rate Limiting', 'ai-post-scheduler' ), 'settings-resilience', 20 ),
			array( 'aips_resilience_batch_section', __( 'Batch Pacing & Resume Cooldown', 'ai-post-scheduler' ), 'settings-resilience', 30 ),
			array( 'aips_resilience_circuit_breaker_section', __( 'Circuit Breaker Protection', 'ai-post-scheduler' ), 'settings-resilience', 40 ),
			array( 'aips_resilience_generation_limits_section', __( 'Post Generation Limits & Ceilings', 'ai-post-scheduler' ), 'settings-resilience', 50 ),
			array( 'aips_resilience_catchup_section', __( 'Missed-Run Catch-Up & Recovery', 'ai-post-scheduler' ), 'settings-resilience', 60 ),

			// Content Strategy Tab
			array( 'aips_content_strategy_section', __( 'Site Content Strategy', 'ai-post-scheduler' ), 'settings-content-strategy', 10 ),

			// Performance & Cache Tab
			array( 'aips_cache_section', __( 'Cache Framework & Storage Driver', 'ai-post-scheduler' ), 'settings-cache', 10 ),
			array( 'aips_database_retention_section', __( 'Database & Data Retention', 'ai-post-scheduler' ), 'settings-cache', 20 ),

			// API Keys Tab
			array( 'aips_api_keys_section', __( 'API Keys', 'ai-post-scheduler' ), 'settings-api-keys', 10 ),

			// Developers Tab
			array( 'aips_developers_section', __( 'Developer Settings', 'ai-post-scheduler' ), 'settings-developers', 10 ),
		);

		foreach ( $sections as $s ) {
			$this->register_section( $s[0], $s[1], $s[2], null, $s[3] );
		}
	}

	/**
	 * Register all core default setting definitions.
	 *
	 * Covers all options from AIPS_Config::get_default_options().
	 *
	 * @return void
	 */
	private function register_default_definitions() {
		$definitions = array(
			// -----------------------------------------------------------------
			// Non-UI / System State
			// -----------------------------------------------------------------
			array(
				'key'     => 'generated_posts_log_threshold_tmpfile',
				'type'    => AIPS_Setting_Definition::TYPE_INT,
				'default' => 200,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'     => 'generated_posts_log_threshold_client',
				'type'    => AIPS_Setting_Definition::TYPE_INT,
				'default' => 20,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'     => 'history_export_max_records',
				'type'    => AIPS_Setting_Definition::TYPE_INT,
				'default' => 10000,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'     => 'aips_db_version',
				'type'    => AIPS_Setting_Definition::TYPE_STRING,
				'default' => '0',
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'     => 'aips_onboarding_completed',
				'type'    => AIPS_Setting_Definition::TYPE_BOOL,
				'default' => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			array(
				'key'     => 'aips_log_secret',
				'type'    => AIPS_Setting_Definition::TYPE_STRING,
				'default' => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'     => 'aips_notif_daily_digest_last_sent',
				'type'    => AIPS_Setting_Definition::TYPE_STRING,
				'default' => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'     => 'aips_notif_weekly_summary_last_sent',
				'type'    => AIPS_Setting_Definition::TYPE_STRING,
				'default' => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'     => 'aips_notif_monthly_report_last_sent',
				'type'    => AIPS_Setting_Definition::TYPE_STRING,
				'default' => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'     => 'aips_post_clusters',
				'type'    => AIPS_Setting_Definition::TYPE_ARRAY,
				'default' => array(),
			),
			array(
				'key'     => 'aips_duplicate_dismissed',
				'type'    => AIPS_Setting_Definition::TYPE_ARRAY,
				'default' => array(),
			),

			// -----------------------------------------------------------------
			// Tab: General Settings ('settings-general')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_default_post_status',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'draft',
				'tab'          => 'settings-general',
				'section'      => 'aips_general_section',
				'label'        => __( 'Default Post Status', 'ai-post-scheduler' ),
				'description'  => __( 'Default status for newly generated posts.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'draft'   => __( 'Draft', 'ai-post-scheduler' ),
						'pending' => __( 'Pending Review', 'ai-post-scheduler' ),
						'publish' => __( 'Published', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_default_category',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 0,
				'tab'          => 'settings-general',
				'section'      => 'aips_general_section',
				'label'        => __( 'Default Category', 'ai-post-scheduler' ),
				'description'  => __( 'Default category for generated posts.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'render_callback' => function( AIPS_Setting_Definition $def, $value ) {
						if ( ! function_exists( 'wp_dropdown_categories' ) ) {
							return '';
						}
						return wp_dropdown_categories( array(
							'echo'             => 0,
							'name'             => $def->get_key(),
							'id'               => $def->get_key(),
							'selected'         => (int) $value,
							'show_option_none' => __( 'Select Category', 'ai-post-scheduler' ),
							'hide_empty'       => 0,
						) );
					},
				),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_default_post_author',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 1,
				'tab'          => 'settings-general',
				'section'      => 'aips_general_section',
				'label'        => __( 'Default Author', 'ai-post-scheduler' ),
				'description'  => __( 'WordPress user assigned to generated posts when no persona is matched.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'render_callback' => function( AIPS_Setting_Definition $def, $value ) {
						if ( ! function_exists( 'wp_dropdown_users' ) ) {
							return '';
						}
						return wp_dropdown_users( array(
							'echo'     => 0,
							'name'     => $def->get_key(),
							'id'       => $def->get_key(),
							'selected' => (int) $value,
						) );
					},
				),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_bulk_publish_async_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 30,
				'tab'          => 'settings-general',
				'section'      => 'aips_general_section',
				'label'        => __( 'Bulk Publish Background Threshold', 'ai-post-scheduler' ),
				'description'  => __( 'On the Pending Review screen, publishing this many drafts or more runs in the background via WP-Cron.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 2, 'max' => 500, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return min( 500, max( 2, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_max_post_images_limit',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 5,
				'tab'          => 'settings-general',
				'section'      => 'aips_post_images_section',
				'label'        => __( 'Maximum Post Images', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum number of images inserted into generated content.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'max' => 20, 'step' => 1 ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_allowed_image_sources',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array( 'ai_prompt', 'unsplash', 'media_library' ),
				'tab'          => 'settings-general',
				'section'      => 'aips_post_images_section',
				'label'        => __( 'Allowed Image Sources', 'ai-post-scheduler' ),
				'description'  => __( 'Enabled sources for content image insertion.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array(
					'options' => array(
						'ai_prompt'     => __( 'AI Prompt', 'ai-post-scheduler' ),
						'unsplash'      => __( 'Unsplash', 'ai-post-scheduler' ),
						'media_library' => __( 'Media Library', 'ai-post-scheduler' ),
					),
				),
			),
			array(
				'key'          => 'aips_enable_post_insights_ui',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-general',
				'section'      => 'aips_general_section',
				'label'        => __( 'Enable Post Insights UI', 'ai-post-scheduler' ),
				'description'  => __( 'Display SEO and content metrics in the WordPress post editor sidebar.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),

			// -----------------------------------------------------------------
			// Tab: Engine ('settings-ai')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_ai_provider',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_provider_section',
				'label'        => __( 'AI Provider', 'ai-post-scheduler' ),
				'description'  => __( 'Select the primary AI generation engine. Empty means auto-detect.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => function() {
						$choices = array( '' => __( 'Auto-detect (recommended)', 'ai-post-scheduler' ) );
						if ( class_exists( 'AIPS_AI_Provider_Factory' ) ) {
							$all       = AIPS_AI_Provider_Factory::all_providers();
							$available = AIPS_AI_Provider_Factory::available_providers();
							foreach ( $all as $id => $label ) {
								$suffix = isset( $available[ $id ] ) ? '' : ' ' . __( '(currently unavailable)', 'ai-post-scheduler' );
								$choices[ $id ] = $label . $suffix;
							}
						}
						return $choices;
					},
				),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_ai_model',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_provider_section',
				'label'        => __( 'AI Model', 'ai-post-scheduler' ),
				'description'  => __( 'Model identifier used for content generation.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_ai_env_id',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_provider_section',
				'label'        => __( 'AI Environment ID', 'ai-post-scheduler' ),
				'description'  => __( 'Environment identifier (e.g. Meow AI Engine environment).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_wp_ai_connectors',
				'type'         => null,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_provider_section',
				'label'        => __( 'WordPress AI Connectors', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_ACTION,
				'render_callback' => function() {
					$config          = AIPS_Config::get_instance();
					$mode            = (string) $config->get_option( 'aips_wp_ai_connector_mode', 'all' );
					$selected        = (array) $config->get_option( 'aips_wp_ai_connector_ids', array() );
					$failover        = (bool) $config->get_option( 'aips_wp_ai_connector_failover', true );
					$provider        = class_exists( 'AIPS_WP_AI_Client_Provider' ) ? new AIPS_WP_AI_Client_Provider() : null;
					$connectors      = $provider ? $provider->get_active_ai_connectors() : array();
					$ordered_ids     = array_values( array_unique( array_merge( $selected, array_keys( $connectors ) ) ) );
					$settings_url    = admin_url( 'options-general.php?page=connectors' );
					ob_start();
					?>
					<fieldset class="aips-wp-ai-connectors">
						<label>
							<input type="radio" name="aips_wp_ai_connector_mode" value="all" <?php checked( $mode, 'all' ); ?>>
							<?php esc_html_e( 'Use all available connectors (recommended)', 'ai-post-scheduler' ); ?>
						</label><br>
						<label>
							<input type="radio" name="aips_wp_ai_connector_mode" value="selected" <?php checked( $mode, 'selected' ); ?>>
							<?php esc_html_e( 'Use only selected connectors', 'ai-post-scheduler' ); ?>
						</label>

						<?php if ( ! empty( $ordered_ids ) ) : ?>
							<p><label for="aips_wp_ai_connector_ids"><strong><?php esc_html_e( 'Allowed connectors and priority', 'ai-post-scheduler' ); ?></strong></label></p>
							<input type="hidden" name="aips_wp_ai_connector_ids[]" value="">
							<select name="aips_wp_ai_connector_ids[]" id="aips_wp_ai_connector_ids" multiple size="<?php echo esc_attr( (string) min( 8, max( 3, count( $ordered_ids ) ) ) ); ?>" style="min-width: 24em;">
								<?php foreach ( $ordered_ids as $connector_id ) : ?>
									<?php
									$connector  = isset( $connectors[ $connector_id ] ) ? $connectors[ $connector_id ] : null;
									$name       = is_array( $connector ) && ! empty( $connector['name'] ) ? (string) $connector['name'] : $connector_id;
									$cooling    = $provider && $provider->is_connector_cooling_down( (string) $connector_id );
									$approved   = $provider ? $provider->get_connector_approval_status( $connector_id ) : true;
									$configured = is_array( $connector ) && $provider && $provider->is_connector_configured( $connector );
									$status     = ! $configured
										? __( 'currently unavailable', 'ai-post-scheduler' )
										: ( false === $approved
										? __( 'not approved for AI Post Scheduler', 'ai-post-scheduler' )
										: ( $cooling
										? __( 'temporarily unavailable', 'ai-post-scheduler' )
										: __( 'connected', 'ai-post-scheduler' ) ) );
									?>
									<option value="<?php echo esc_attr( $connector_id ); ?>" <?php selected( in_array( $connector_id, $selected, true ) ); ?>>
										<?php echo esc_html( sprintf( '%1$s (%2$s)', $name, $status ) ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p>
								<button type="button" class="button" data-aips-connector-move="up"><?php esc_html_e( 'Move up', 'ai-post-scheduler' ); ?></button>
								<button type="button" class="button" data-aips-connector-move="down"><?php esc_html_e( 'Move down', 'ai-post-scheduler' ); ?></button>
							</p>
							<p class="description"><?php esc_html_e( 'When selected-connector mode is active, highlighted connectors are attempted from top to bottom. Use Ctrl/Cmd to select more than one.', 'ai-post-scheduler' ); ?></p>
						<?php else : ?>
							<p class="description"><?php esc_html_e( 'No active WordPress AI connectors are registered.', 'ai-post-scheduler' ); ?></p>
						<?php endif; ?>

						<input type="hidden" name="aips_wp_ai_connector_failover" value="0">
						<label>
							<input type="checkbox" name="aips_wp_ai_connector_failover" value="1" <?php checked( $failover ); ?>>
							<?php esc_html_e( 'Try the next allowed connector when a connector-specific failure occurs', 'ai-post-scheduler' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'Credentials remain managed by WordPress. Request validation and content-policy failures do not trigger connector failover.', 'ai-post-scheduler' ); ?>
							<a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Manage Connectors', 'ai-post-scheduler' ); ?></a>
						</p>
					</fieldset>
					<?php
					return (string) ob_get_clean();
				},
			),
			array(
				'key'          => 'aips_wp_ai_connector_mode',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'all',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_provider_section',
				'label'        => __( 'WP AI Connector Mode', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array( 'visual_parent' => 'aips_wp_ai_connectors' ),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_wp_ai_connector_ids',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array(),
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_provider_section',
				'label'        => __( 'WP AI Connector IDs', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array( 'visual_parent' => 'aips_wp_ai_connectors' ),
				'sanitize_callback' => static function( $value ) {
					if ( ! is_array( $value ) ) {
						return array();
					}
					$ids = array();
					foreach ( $value as $id ) {
						if ( ! is_scalar( $id ) ) {
							continue;
						}
						$id = strtolower( trim( (string) $id ) );
						if ( '' !== $id && preg_match( '/^[a-z0-9_-]+$/', $id ) ) {
							$ids[] = $id;
						}
					}
					return array_values( array_unique( $ids ) );
				},
			),
			array(
				'key'          => 'aips_wp_ai_connector_failover',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_provider_section',
				'label'        => __( 'Enable Failover', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'control_options' => array( 'visual_parent' => 'aips_wp_ai_connectors' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_prevent_scheduled_ai_generation',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_provider_section',
				'label'        => __( 'Pause Scheduled AI Generation', 'ai-post-scheduler' ),
				'description'  => __( 'Temporarily pauses all background generation schedules without altering configuration.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_max_tokens_limit',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 16000,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_tokens_section',
				'label'        => __( 'Maximum Token Budget', 'ai-post-scheduler' ),
				'description'  => __( 'Hard upper cap on max_tokens sent to the AI provider for any single request.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_max_tokens_title',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 150,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_tokens_section',
				'label'        => __( 'Title Token Budget', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_max_tokens_excerpt',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 300,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_tokens_section',
				'label'        => __( 'Excerpt Token Budget', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_max_tokens_content',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 8000,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_tokens_section',
				'label'        => __( 'Content Token Budget', 'ai-post-scheduler' ),
				'description'  => __( 'Base output token allowance for full article content (a 25% buffer is added automatically up to Maximum Token Budget). Reasoning models share this allowance between hidden thinking tokens and visible HTML output.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'               => 'aips_max_tokens_auto_escalate',
				'type'              => AIPS_Setting_Definition::TYPE_BOOL,
				'default'           => false,
				'tab'               => 'settings-ai',
				'section'           => 'aips_ai_tokens_section',
				'label'             => __( 'Auto-Escalate on Output Token Limit', 'ai-post-scheduler' ),
				'description'       => __( 'When enabled, if an AI text request fails with output_token_limit_reached while below the Maximum Token Budget, automatically retry once with a higher max_tokens allowance (up to the Maximum Token Budget).', 'ai-post-scheduler' ),
				'control_type'      => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_temperature',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.7,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_tokens_section',
				'label'        => __( 'Generation Temperature', 'ai-post-scheduler' ),
				'description'  => __( 'Controls generation randomness (0.0 = deterministic, 1.0 = creative).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'control_options' => array( 'min' => 0.0, 'max' => 1.0, 'step' => 0.05 ),
				'sanitize_callback' => 'floatval',
			),
			array(
				'key'          => 'aips_conversational_generation',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_tokens_section',
				'label'        => __( 'Conversational Multi-Turn Generation', 'ai-post-scheduler' ),
				'description'  => __( 'The model keeps the article in context and generates the title, excerpt, slug, and image prompt in a single combined turn, cutting API calls in half and saving tokens. If structured metadata parsing fails, generation automatically falls back to individual conversational turns.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'               => 'aips_conversational_metadata_turn',
				'type'              => AIPS_Setting_Definition::TYPE_BOOL,
				'default'           => true,
				'sanitize_callback' => 'absint',
			),

			// Embeddings & Indexer
			array(
				'key'          => 'aips_embeddings_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_embeddings_section',
				'label'        => __( 'Enable Vector Embeddings', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_embeddings_persistent_cache_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_embeddings_section',
				'label'        => __( 'Persistent Embeddings Cache', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_embeddings_provider',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_embeddings_section',
				'label'        => __( 'Embeddings Provider', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => function() {
						$choices = array( '' => __( 'Auto-detect (recommended)', 'ai-post-scheduler' ) );
						if ( class_exists( 'AIPS_AI_Provider_Factory' ) ) {
							foreach ( AIPS_AI_Provider_Factory::all_providers() as $id => $label ) {
								$provider = AIPS_AI_Provider_Factory::create( $id );
								if ( $provider->supports_embeddings() ) {
									$choices[ $id ] = $label;
								}
							}
						}
						return $choices;
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_embeddings_model',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'text-embedding-3-small',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_embeddings_section',
				'label'        => __( 'Embeddings Model', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => array( 'AIPS_Embeddings_Model_Catalog', 'sanitize_model' ),
				'render_callback' => function( AIPS_Setting_Definition $def, $value ) {
					$model = AIPS_Embeddings_Model_Catalog::sanitize_model( null !== $value ? $value : AIPS_Config::get_instance()->get_option( 'aips_embeddings_model', AIPS_Embeddings_Model_Catalog::DEFAULT_MODEL ) );
					return AIPS_Embeddings_Model_Field::render_model_field( $model, new AIPS_Embeddings_Model_Catalog() );
				},
			),
			array(
				'key'          => 'aips_embeddings_env_id',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_embeddings_section',
				'label'        => __( 'Embeddings Environment ID', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => 'sanitize_text_field',
				'render_callback' => function( AIPS_Setting_Definition $def, $value ) {
					$val = (string) ( null !== $value ? $value : AIPS_Config::get_instance()->get_option( 'aips_embeddings_env_id', '' ) );
					ob_start();
					?>
					<div class="aips-env-input-wrap">
						<input type="text" name="aips_embeddings_env_id" id="aips_embeddings_env_id" value="<?php echo esc_attr( $val ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. default, percona_db, pinecone_env', 'ai-post-scheduler' ); ?>">
						<button type="button" id="aips-fetch-meow-envs-btn" class="aips-btn aips-btn-secondary aips-btn-sm">
							<span class="dashicons dashicons-rest-api"></span>
							<?php esc_html_e( 'Fetch Environments from Meow Apps', 'ai-post-scheduler' ); ?>
						</button>
					</div>
					<div id="aips-meow-envs-dropdown-container" class="aips-meow-envs-container aips-hidden">
						<select id="aips-meow-envs-select" class="regular-text">
							<option value=""><?php esc_html_e( '— Select a discovered environment —', 'ai-post-scheduler' ); ?></option>
						</select>
					</div>
					<p class="description"><?php esc_html_e( 'Optional connection / environment ID from Meow AI Engine (e.g. Percona Server vector database, OpenAI, Pinecone, Qdrant, Ollama).', 'ai-post-scheduler' ); ?></p>
					<?php
					return (string) ob_get_clean();
				},
			),
			array(
				'key'          => 'aips_embeddings_dimensions',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 1536,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_embeddings_section',
				'label'        => __( 'Vector Dimensions', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
				'render_callback' => function( AIPS_Setting_Definition $def, $value ) {
					$config     = AIPS_Config::get_instance();
					$dimensions = (int) ( null !== $value ? $value : $config->get_option( 'aips_embeddings_dimensions', 1536 ) );
					$model      = AIPS_Embeddings_Model_Catalog::sanitize_model( $config->get_option( 'aips_embeddings_model', AIPS_Embeddings_Model_Catalog::DEFAULT_MODEL ) );
					return AIPS_Embeddings_Model_Field::render_dimensions_field( $dimensions, $model );
				},
			),
			array(
				'key'          => 'aips_embeddings_scope',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'aips_only',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Indexing Scope', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'aips_only'  => __( 'AIPS-Generated Posts Only', 'ai-post-scheduler' ),
						'all'        => __( 'All WordPress Posts', 'ai-post-scheduler' ),
						'date_range' => __( 'Specific Publication Date Range', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $value ) {
					$value = sanitize_key( (string) $value );
					if ( 'all_posts' === $value ) {
						return 'all';
					}
					return in_array( $value, array( 'aips_only', 'date_range', 'all' ), true ) ? $value : 'aips_only';
				},
			),
			array(
				'key'          => 'aips_embeddings_date_days',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 30,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Embeddings Date Window (Days)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_embeddings_date_after',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Embeddings Date After', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_embeddings_rate_limits_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Embeddings Rate Limiting', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_embeddings_daily_limit',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 50,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Daily Embedding Limit', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_embeddings_weekly_limit',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 200,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Weekly Embedding Limit', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_embeddings_monthly_limit',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 500,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Monthly Embedding Limit', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_verbose_history',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Verbose Indexing History', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_post_types',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array( 'post' ),
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Indexed Post Types', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array(
					'options' => function() {
						$choices = array();
						foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $key => $post_type ) {
							$choices[ $key ] = $post_type->labels->singular_name;
						}
						return $choices;
					},
				),
			),
			array(
				'key'          => 'aips_indexer_similarity_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.65,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Indexing Similarity Threshold', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'control_options' => array( 'min' => 0.1, 'max' => 1.0, 'step' => 0.05 ),
				'sanitize_callback' => 'floatval',
			),
			array(
				'key'          => 'aips_auto_index_on_publish',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Auto Index on Publish', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_publish_execution_timing',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'queued',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Publish Execution Timing', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'queued'    => __( 'Debounced Background Batch Queue (Recommended)', 'ai-post-scheduler' ),
						'immediate' => __( 'Immediate (Synchronous on Publish)', 'ai-post-scheduler' ),
						'disabled'  => __( 'Disabled', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_indexer_batch_size',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 10,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Indexing Batch Size', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_queue_debounce_seconds',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 15,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Queue Debounce Seconds', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_quota_pause_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Pause on Quota Exhaustion', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_queue_notifications_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Queue Notifications Enabled', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_post_cluster_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.65,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Post Cluster Threshold', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'sanitize_callback' => 'floatval',
			),
			array(
				'key'          => 'aips_indexer_error_pause_duration',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 30,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Error Pause Duration', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_error_pause_unit',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'minutes',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Error Pause Unit', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'minutes' => __( 'Minutes', 'ai-post-scheduler' ),
						'hours'   => __( 'Hours', 'ai-post-scheduler' ),
						'days'    => __( 'Days', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_indexer_consecutive_error_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 2,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Consecutive Error Threshold', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_topics_continuous_sync',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Continuous Topic Sync', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_topics_execution_timing',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'immediate',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Topics Execution Timing', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'immediate' => __( 'Immediate', 'ai-post-scheduler' ),
						'queued'    => __( 'Queued', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_indexer_scan_entity_scope',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'all',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Scan Entity Scope', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'all'    => __( 'Posts and Topics', 'ai-post-scheduler' ),
						'posts'  => __( 'Posts Only', 'ai-post-scheduler' ),
						'topics' => __( 'Topics Only', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),

			// Related Posts Engine
			array(
				'key'          => 'aips_related_posts_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Enable Related Posts', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_related_posts_auto_append',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Auto Append to Content', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_related_posts_count',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 4,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Related Posts Count', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_related_posts_heading',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'Related Articles',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Related Posts Heading', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_related_posts_layout',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'grid',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Related Posts Layout', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'grid' => __( 'Card Grid', 'ai-post-scheduler' ),
						'list' => __( 'List Layout', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_related_posts_show_thumbnails',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Show Thumbnails', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_related_posts_show_excerpts',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Show Excerpts', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_related_posts_shortcode',
				'type'         => null,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Shortcode & Block Integration', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_ACTION,
				'render_callback' => function() {
					ob_start();
					?>
					<div class="aips-shortcode-preview-card">
						<div class="aips-shortcode-code-wrap">
							<code class="aips-shortcode-display" id="aips-related-posts-shortcode">[aips_related_posts]</code>
							<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-copy-btn" id="aips-copy-shortcode-btn" data-clipboard-text="[aips_related_posts]" title="<?php esc_attr_e( 'Copy shortcode to clipboard', 'ai-post-scheduler' ); ?>">
								<span class="dashicons dashicons-clipboard"></span>
								<span class="aips-copy-text"><?php esc_html_e( 'Copy Shortcode', 'ai-post-scheduler' ); ?></span>
							</button>
						</div>
						<p class="description">
							<?php esc_html_e( 'Place this shortcode anywhere in your content, page builders (Elementor, Divi, Beaver Builder), or widget templates to insert semantic related recommendations.', 'ai-post-scheduler' ); ?>
						</p>
						<div class="aips-shortcode-attributes-hint">
							<span class="aips-hint-tag"><strong><?php esc_html_e( 'Gutenberg Block:', 'ai-post-scheduler' ); ?></strong> <code>/Related Posts (AIPS)</code></span>
							<span class="aips-hint-tag"><strong><?php esc_html_e( 'Attributes:', 'ai-post-scheduler' ); ?></strong> <code>count="4"</code>, <code>heading="Related Articles"</code>, <code>layout="grid|list"</code></span>
						</div>
					</div>
					<?php
					return (string) ob_get_clean();
				},
			),

			// -----------------------------------------------------------------
			// Tab: AI Assistance ('settings-ai-assistance')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_ai_assistance_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-ai-assistance',
				'section'      => 'aips_ai_assistance_section',
				'label'        => __( 'Enable AI Assistance', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_ai_assistance_contexts',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array( 'authors', 'templates', 'sources', 'content_strategy' ),
				'tab'          => 'settings-ai-assistance',
				'section'      => 'aips_ai_assistance_section',
				'label'        => __( 'Assistance Contexts', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array(
					'options' => array(
						'authors'          => __( 'Authors', 'ai-post-scheduler' ),
						'templates'        => __( 'Templates', 'ai-post-scheduler' ),
						'sources'          => __( 'Sources', 'ai-post-scheduler' ),
						'content_strategy' => __( 'Content Strategy', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => array( 'AIPS_Settings', 'sanitize_ai_assistance_contexts' ),
			),
			array(
				'key'          => 'aips_ai_assistance_response_length',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'standard',
				'tab'          => 'settings-ai-assistance',
				'section'      => 'aips_ai_assistance_section',
				'label'        => __( 'Response Length', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'concise'  => __( 'Concise', 'ai-post-scheduler' ),
						'standard' => __( 'Standard', 'ai-post-scheduler' ),
						'detailed' => __( 'Detailed', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_ai_assistance_guidance',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai-assistance',
				'section'      => 'aips_ai_assistance_section',
				'label'        => __( 'Assistance Guidance', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXTAREA,
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			array(
				'key'          => 'aips_ai_assistance_overwrite_mode',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'preview',
				'tab'          => 'settings-ai-assistance',
				'section'      => 'aips_ai_assistance_section',
				'label'        => __( 'Overwrite Mode', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'preview' => __( 'Preview changes before applying', 'ai-post-scheduler' ),
						'replace' => __( 'Replace existing content', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_ai_assistance_retention_days',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 30,
				'tab'          => 'settings-ai-assistance',
				'section'      => 'aips_ai_assistance_section',
				'label'        => __( 'Assistance Retention (Days)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),

			// -----------------------------------------------------------------
			// Tab: Internal Linking ('settings-linking')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_link_index_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_index_section',
				'label'        => __( 'Enable Link Index', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_link_index_post_types',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array( 'post', 'page' ),
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_index_section',
				'label'        => __( 'Indexed Post Types', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array(
					'options' => function() {
						$choices = array();
						foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $key => $post_type ) {
							$choices[ $key ] = $post_type->labels->singular_name;
						}
						return $choices;
					},
				),
			),
			array(
				'key'          => 'aips_link_index_batch_size',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 50,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_index_section',
				'label'        => __( 'Index Batch Size', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_link_index_batch_delay',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 20,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_index_section',
				'label'        => __( 'Batch Delay (Seconds)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_link_rules_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_rules_section',
				'label'        => __( 'Enable Link Rules', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_link_rules_max_per_post',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_rules_section',
				'label'        => __( 'Max Rules Per Post', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_redirect_provider',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'auto',
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_rules_section',
				'label'        => __( 'Redirect Provider', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => function() {
						$choices = array( 'auto' => __( 'Automatic (recommended)', 'ai-post-scheduler' ) );
						$service = new AIPS_Redirects_Service();
						foreach ( $service->get_providers() as $key => $provider ) {
							$choices[ $key ] = $provider->get_label();
						}
						return $choices;
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_publish_linking_mode',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'review',
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_rules_section',
				'label'        => __( 'Publish Linking Mode', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'off'    => __( 'Off', 'ai-post-scheduler' ),
						'review' => __( 'Review before applying', 'ai-post-scheduler' ),
						'apply'  => __( 'Apply automatically', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_publish_linking_outbound',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_rules_section',
				'label'        => __( 'Outbound Linking on Publish', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_link_click_tracking_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_clicks_section',
				'label'        => __( 'Track Link Clicks', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_link_click_retention_days',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 365,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_clicks_section',
				'label'        => __( 'Click Data Retention (Days)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_source_archive_retention_days',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 0,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_rules_section',
				'label'        => __( 'Source Archive Retention (Days)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
				'render_callback' => function( AIPS_Setting_Definition $def, $value ) {
					$days        = absint( null !== $value ? $value : AIPS_Config::get_instance()->get_option( 'aips_source_archive_retention_days', 0 ) );
					$review_days = isset( $_GET['aips_retention_review_days'] ) ? absint( wp_unslash( $_GET['aips_retention_review_days'] ) ) : $days;
					$base        = admin_url( 'admin.php?page=aips-settings&tab=settings-general&aips_retention_review_days=' );
					ob_start();
					?>
					<input type="number" min="0" max="3650" step="1" id="aips_source_archive_retention_days" name="aips_source_archive_retention_days" value="<?php echo esc_attr( (string) $days ); ?>" class="small-text">
					<p class="description"><?php esc_html_e( 'Days to retain source snapshots. 0 disables deletion. Daily cleanup removes up to 100 expired snapshots per batch and always keeps the newest usable snapshot for each current source URL. Generation history keeps its metadata, but full archived content becomes unavailable after deletion.', 'ai-post-scheduler' ); ?></p>
					<label for="aips-retention-review-days"><?php esc_html_e( 'Review cutoff (days):', 'ai-post-scheduler' ); ?></label>
					<input type="number" id="aips-retention-review-days" min="1" max="3650" value="<?php echo esc_attr( (string) max( 1, $review_days ) ); ?>" class="small-text" oninput="this.nextElementSibling.href=this.nextElementSibling.dataset.base+encodeURIComponent(this.value)">
					<a class="button" data-base="<?php echo esc_url( $base ); ?>" href="<?php echo esc_url( $base . max( 1, $review_days ) ); ?>"><?php esc_html_e( 'Review eligible snapshots', 'ai-post-scheduler' ); ?></a>
					<?php
					if ( $review_days > 0 && class_exists( 'AIPS_Sources_Data_Repository' ) ) {
						try {
							$count = ( new AIPS_Sources_Data_Repository() )->count_prunable_archive( AIPS_DateTime::now()->timestamp() - $review_days * DAY_IN_SECONDS );
							echo '<p class="description">' . esc_html( sprintf( __( '%1$d snapshots are eligible for deletion with a %2$d-day cutoff. Review this count before saving a nonzero retention period.', 'ai-post-scheduler' ), $count, $review_days ) ) . '</p>';
						} catch ( Throwable $error ) {
							echo '<p class="description">' . esc_html__( 'The eligible snapshot count is unavailable. Check the database before enabling retention.', 'ai-post-scheduler' ) . '</p>';
						}
					}
					return (string) ob_get_clean();
				},
			),
			array(
				'key'          => 'aips_source_fetch_max_response_bytes',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 2097152,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_source_prompt_total_max_chars',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 16000,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_silo_guide_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-linking',
				'section'      => 'aips_silo_section',
				'label'        => __( 'Enable Silo Guides', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_silo_guide_position',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'end',
				'tab'          => 'settings-linking',
				'section'      => 'aips_silo_section',
				'label'        => __( 'Silo Guide Position', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'end'                    => __( 'At the end of the post', 'ai-post-scheduler' ),
						'after_first_paragraph' => __( 'After the first paragraph', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_silo_guide_max',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 10,
				'tab'          => 'settings-linking',
				'section'      => 'aips_silo_section',
				'label'        => __( 'Max Silo Articles', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_silo_guide_style',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'aips',
				'tab'          => 'settings-linking',
				'section'      => 'aips_silo_section',
				'label'        => __( 'Silo Guide Style', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'aips'  => __( 'AI Post Scheduler box', 'ai-post-scheduler' ),
						'theme' => __( 'Plain HTML (theme styles the heading and list)', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_silo_guide_heading',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-linking',
				'section'      => 'aips_silo_section',
				'label'        => __( 'Silo Guide Heading', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_autolink_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Enable Auto-Linking', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_autolink_auto_apply_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.85,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Auto Apply Threshold', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'sanitize_callback' => 'floatval',
			),
			array(
				'key'          => 'aips_autolink_review_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.70,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Review Threshold', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'sanitize_callback' => 'floatval',
			),
			array(
				'key'          => 'aips_autolink_max_links_per_post',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Max Auto-Links Per Post', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_autolink_max_total_internal_per_post',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 15,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Max Total Internal Links', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_autolink_max_inbound_per_target',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 5,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Max Inbound Per Target', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_autolink_skip_first_paragraph',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Skip First Paragraph', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_autolink_rel',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Link Rel Attribute', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_autolink_target_blank',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Open in New Tab', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_gsc',
				'type'         => null,
				'tab'          => 'settings-linking',
				'section'      => 'aips_gsc_section',
				'label'        => __( 'Google Search Console', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_ACTION,
				'render_callback' => function() {
					$config     = AIPS_Config::get_instance();
					$service    = AIPS_Container::get_instance()->has( AIPS_GSC_Keywords_Service::class )
						? AIPS_Container::get_instance()->make( AIPS_GSC_Keywords_Service::class )
						: null;
					$client     = $service ? $service->get_client() : null;
					$email      = $client ? $client->get_client_email() : '';
					$unreadable = $client ? $client->has_unreadable_credentials() : false;
					$property   = $client ? $client->get_property() : (string) $config->get_option( 'aips_gsc_property', '' );
					$anchor     = (bool) $config->get_option( 'aips_gsc_anchor_enabled', true );
					$status     = $service ? $service->get_status() : null;
					ob_start();
					?>
					<div class="aips-gsc-field" id="aips-gsc-field">
						<p class="aips-gsc-status">
							<?php if ( '' !== $email ) : ?>
								<span class="aips-badge aips-badge-success"><?php esc_html_e( 'Key saved', 'ai-post-scheduler' ); ?></span>
								<?php
								/* translators: %s: service account email */
								printf( esc_html__( 'Service account: %s', 'ai-post-scheduler' ), '<code>' . esc_html( $email ) . '</code>' );
								?>
							<?php elseif ( $unreadable ) : ?>
								<span class="aips-badge aips-badge-danger"><?php esc_html_e( 'Key unreadable', 'ai-post-scheduler' ); ?></span>
								<?php esc_html_e( 'The saved key can no longer be decrypted (the site\'s security salts changed). Paste the JSON key again.', 'ai-post-scheduler' ); ?>
							<?php else : ?>
								<span class="aips-badge aips-badge-neutral"><?php esc_html_e( 'Not connected', 'ai-post-scheduler' ); ?></span>
							<?php endif; ?>
						</p>

						<p>
							<label for="aips_gsc_service_account"><strong><?php esc_html_e( 'Service account JSON key', 'ai-post-scheduler' ); ?></strong></label><br>
							<textarea name="aips_gsc_service_account" id="aips_gsc_service_account" rows="4" class="large-text code" autocomplete="off" spellcheck="false" placeholder="<?php echo esc_attr( '' !== $email ? __( 'Leave empty to keep the saved key, or paste a new JSON key to replace it.', 'ai-post-scheduler' ) : __( 'Paste the contents of the downloaded JSON key file ({ "type": "service_account", ... })', 'ai-post-scheduler' ) ); ?>"></textarea>
						</p>

						<p>
							<label for="aips_gsc_property"><strong><?php esc_html_e( 'Property', 'ai-post-scheduler' ); ?></strong></label><br>
							<input type="text" name="aips_gsc_property" id="aips_gsc_property" value="<?php echo esc_attr( $property ); ?>" class="regular-text" placeholder="<?php echo esc_attr( 'sc-domain:' . wp_parse_url( home_url(), PHP_URL_HOST ) ); ?>">
							<span class="description"><?php esc_html_e( 'Exactly as shown in Search Console: sc-domain:example.com for a Domain property, or https://example.com/ for a URL-prefix property.', 'ai-post-scheduler' ); ?></span>
						</p>

						<p>
							<label for="aips_gsc_anchor_enabled">
								<input type="hidden" name="aips_gsc_anchor_enabled" value="0">
								<input type="checkbox" name="aips_gsc_anchor_enabled" id="aips_gsc_anchor_enabled" value="1" <?php checked( $anchor ); ?>>
								<?php esc_html_e( 'Prefer the search queries each post ranks for as anchor text in internal link suggestions', 'ai-post-scheduler' ); ?>
							</label>
						</p>

						<p class="aips-gsc-actions">
							<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary" id="aips-gsc-test"><?php esc_html_e( 'Test Connection', 'ai-post-scheduler' ); ?></button>
							<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary" id="aips-gsc-sync"><?php esc_html_e( 'Sync Keywords Now', 'ai-post-scheduler' ); ?></button>
							<?php if ( '' !== $email || $unreadable ) : ?>
							<button type="button" class="aips-btn aips-btn-sm aips-btn-ghost" id="aips-gsc-disconnect"><?php esc_html_e( 'Disconnect', 'ai-post-scheduler' ); ?></button>
							<?php endif; ?>
						</p>

						<p class="description" id="aips-gsc-last-sync">
							<?php
							if ( $status && ! empty( $status['error'] ) ) {
								/* translators: 1: time ago, 2: error message */
								printf( esc_html__( 'Last sync failed %1$s ago: %2$s', 'ai-post-scheduler' ), esc_html( human_time_diff( (int) $status['time'] ) ), esc_html( $status['error'] ) );
							} elseif ( $status && ! empty( $status['time'] ) ) {
								/* translators: 1: time ago, 2: number of keywords, 3: number of posts */
								printf( esc_html__( 'Last synced %1$s ago: %2$d target keywords for %3$d posts. Syncs daily.', 'ai-post-scheduler' ), esc_html( human_time_diff( (int) $status['time'] ) ), (int) $status['queries'], (int) $status['posts'] );
							} else {
								esc_html_e( 'Not synced yet. Save your settings first, then test and sync.', 'ai-post-scheduler' );
							}
							?>
						</p>

						<details class="aips-gsc-help">
							<summary><?php esc_html_e( 'How to connect (why not an API key?)', 'ai-post-scheduler' ); ?></summary>
							<p><?php esc_html_e( 'Search Console data is private to verified site owners, so Google does not allow reading it with a plain API key. A service account is a robot Google user you create once and grant read-only access:', 'ai-post-scheduler' ); ?></p>
							<ol>
								<li><?php esc_html_e( 'In Google Cloud Console, create (or pick) a project and enable the "Google Search Console API".', 'ai-post-scheduler' ); ?></li>
								<li><?php esc_html_e( 'Go to IAM & Admin → Service Accounts → Create service account (no roles needed).', 'ai-post-scheduler' ); ?></li>
								<li><?php esc_html_e( 'Open it → Keys → Add key → Create new key → JSON. Paste the downloaded file above.', 'ai-post-scheduler' ); ?></li>
								<li><?php esc_html_e( 'In Search Console → Settings → Users and permissions, add the service account email as a user with Restricted permission.', 'ai-post-scheduler' ); ?></li>
								<li><?php esc_html_e( 'Enter the property, save settings, then click Test Connection and Sync Keywords Now.', 'ai-post-scheduler' ); ?></li>
							</ol>
							<p><?php esc_html_e( 'The key is stored encrypted and only has read-only access. Only the top search queries per post are stored.', 'ai-post-scheduler' ); ?></p>
						</details>
					</div>
					<?php
					return (string) ob_get_clean();
				},
			),
			array(
				'key'          => 'aips_gsc_service_account',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-linking',
				'section'      => 'aips_gsc_section',
				'label'        => __( 'GSC Service Account JSON', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXTAREA,
				'control_options' => array( 'visual_parent' => 'aips_gsc' ),
			),
			array(
				'key'          => 'aips_gsc_property',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-linking',
				'section'      => 'aips_gsc_section',
				'label'        => __( 'GSC Property URL', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'control_options' => array( 'visual_parent' => 'aips_gsc' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_gsc_anchor_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-linking',
				'section'      => 'aips_gsc_section',
				'label'        => __( 'Optimize Anchors via GSC', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'control_options' => array( 'visual_parent' => 'aips_gsc' ),
				'sanitize_callback' => 'absint',
			),

			// -----------------------------------------------------------------
			// Tab: Monetization ('settings-monetization')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_affiliate_max_links_per_post',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 1,
				'tab'          => 'settings-monetization',
				'section'      => 'aips_monetization_rules_section',
				'label'        => __( 'Max Affiliate Links per Post', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum number of distinct affiliate links injected per generated article (Default: 1).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array(
					'min'  => 1,
					'max'  => 10,
					'step' => 1,
				),
				'sanitize_callback' => static function( $v ) {
					return max( 1, min( 10, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_affiliate_enforce_sponsored_rel',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-monetization',
				'section'      => 'aips_monetization_rules_section',
				'label'        => __( 'Automatically enforce rel="nofollow sponsored" and target="_blank"', 'ai-post-scheduler' ),
				'description'  => __( 'Recommended for SEO compliance to prevent search engine penalties for commercial affiliate links.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_affiliate_disclosure_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-monetization',
				'section'      => 'aips_monetization_disclosure_section',
				'label'        => __( 'Enable automated FTC affiliate disclosure banner', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_affiliate_disclosure_position',
				'type'         => AIPS_Setting_Definition::TYPE_ENUM,
				'default'      => 'top',
				'tab'          => 'settings-monetization',
				'section'      => 'aips_monetization_disclosure_section',
				'label'        => __( 'Placement Position', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'top'    => __( 'Top of Post (Recommended by FTC)', 'ai-post-scheduler' ),
						'bottom' => __( 'Bottom of Post', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $value ) {
					$value = sanitize_key( (string) $value );
					return in_array( $value, array( 'top', 'bottom' ), true ) ? $value : 'top';
				},
			),
			array(
				'key'          => 'aips_affiliate_disclosure_text',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '*Disclosure: This post contains affiliate links. If you make a purchase through these links, we may earn an affiliate commission at no extra cost to you.*',
				'tab'          => 'settings-monetization',
				'section'      => 'aips_monetization_disclosure_section',
				'label'        => __( 'Disclosure Notice Text', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXTAREA,
				'sanitize_callback' => 'wp_kses_post',
			),
			array(
				'key'          => 'aips_offer_expiry_unpublish',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-monetization',
				'section'      => 'aips_monetization_lifecycle_section',
				'label'        => __( 'Move expired deals without a fallback offer to Draft', 'ai-post-scheduler' ),
				'description'  => __( 'Off by default: when a post\'s offer_expires_at passes and it has no valid fallback_offer_id, or an affiliate offer injected into a published post expires with no usable fallback offer, the post is only marked expired and stays published with its content unchanged. Turn this on to unpublish such posts instead.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),

			// -----------------------------------------------------------------
			// Tab: Feedback & Topics ('settings-feedback')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_deduplication_mode',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'warn',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Deduplication Mode', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'warn'  => __( 'Warn and flag duplicates', 'ai-post-scheduler' ),
						'block' => __( 'Block generation when duplicates exist', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_subject_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Check automatic subjects for duplicates', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
			),
			array(
				'key'          => 'aips_subject_window',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 30,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Recent subjects to check (1–500)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
			),
			array(
				'key'          => 'aips_subject_attempts',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Subject attempts (1–10)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
			),
			array(
				'key'          => 'aips_subject_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 0,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Subject similarity percent (0 uses duplicate threshold)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
			),
			array(
				'key'          => 'aips_subject_fallback',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'skip',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Repeated subject fallback', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array('options' => array(
					'skip' => __('Skip post', 'ai-post-scheduler'),
					'draft' => __('Save as draft', 'ai-post-scheduler'),
					'accept' => __('Use least similar subject', 'ai-post-scheduler'),
				)),
				'sanitize_callback' => static function ($value) {
					return in_array($value, array('skip', 'draft', 'accept'), true) ? $value : 'skip';
				},
			),
			array(
				'key'          => 'aips_deduplication_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.85,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Duplicate Threshold', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'sanitize_callback' => 'floatval',
			),
			array(
				'key'          => 'aips_cluster_detection_max_posts',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 250,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Max Posts for Cluster Detection', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_cluster_detection_time_budget',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 8,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Cluster Detection Time Budget (s)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_duplicate_review_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.88,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Duplicate Review Threshold', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'sanitize_callback' => 'floatval',
			),
			array(
				'key'          => 'aips_duplicate_review_max_group_size',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 5,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Max Group Size', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_duplicate_review_max_pairs',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 1000,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Max Evaluated Pairs', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_duplicate_keep_strategy',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'balanced',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Canonical Keep Strategy', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => AIPS_Duplicate_Group_Service::get_keep_strategies(),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_duplicate_excluded_post_types',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array(),
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Excluded Post Types', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array(
					'options' => function() {
						$choices = array();
						foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $key => $post_type ) {
							$choices[ $key ] = $post_type->labels->singular_name;
						}
						return $choices;
					},
				),
			),
			array(
				'key'          => 'aips_duplicate_excluded_categories',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array(),
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Excluded Categories', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array(
					'options' => function() {
						$choices = array();
						$categories = get_categories( array( 'hide_empty' => false, 'number' => 200 ) );
						if ( ! is_wp_error( $categories ) ) {
							foreach ( $categories as $category ) {
								$choices[ $category->term_id ] = $category->name;
							}
						}
						return $choices;
					},
				),
			),
			array(
				'key'          => 'aips_duplicate_excluded_post_ids',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Excluded Post IDs', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_duplicate_exclude_pillars',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Exclude Pillar Articles', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_duplicate_protect_inbound_links',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 10,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Protect Inbound Links Threshold', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_duplicate_default_merge_mode',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'revision',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Default Merge Action', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'none'     => __( 'Do not change kept post', 'ai-post-scheduler' ),
						'revision' => __( 'Save merged draft as a revision', 'ai-post-scheduler' ),
						'rewrite'  => __( 'Rewrite the kept post', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_duplicate_scan_schedule',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'off',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Automated Scan Frequency', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'off'    => __( 'Off (review manually)', 'ai-post-scheduler' ),
						'daily'  => __( 'Daily', 'ai-post-scheduler' ),
						'weekly' => __( 'Weekly', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_cluster_default_min_size',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Minimum Cluster Size', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_cluster_tightness',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'balanced',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Cluster Tightness', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'loose'    => __( 'Loose', 'ai-post-scheduler' ),
						'balanced' => __( 'Balanced', 'ai-post-scheduler' ),
						'strict'   => __( 'Strict', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_pillar_spoke_similarity',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.75,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Pillar-Spoke Minimum Similarity', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'sanitize_callback' => 'floatval',
			),
			array(
				'key'          => 'aips_audit_result_limit',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 50,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Audit Result Limit', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_generation_inject_related_context',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Inject Related Context into Prompts', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_author_topic_auto_approval_mode',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'manual',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_authors_section',
				'label'        => __( 'Topic Auto-Approval Mode', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'sanitize_callback' => 'sanitize_key',
				'render_callback' => function( AIPS_Setting_Definition $def, $value ) {
					$mode       = (string) ( null !== $value ? $value : AIPS_Config::get_instance()->get_option( 'aips_author_topic_auto_approval_mode', 'manual' ) );
					$embeddings = AIPS_Container::get_instance()->has( AIPS_Embeddings_Service::class )
						? AIPS_Container::get_instance()->make( AIPS_Embeddings_Service::class )
						: null;
					$disabled   = ! $embeddings || ! $embeddings->is_enabled();
					ob_start();
					?>
					<select name="aips_author_topic_auto_approval_mode" id="aips_author_topic_auto_approval_mode">
						<option value="manual" <?php selected( $mode, 'manual' ); ?>><?php esc_html_e( 'Manual Review (Hold in Pending)', 'ai-post-scheduler' ); ?></option>
						<option value="all" <?php selected( $mode, 'all' ); ?>><?php esc_html_e( 'Auto-Approve All (Unfiltered)', 'ai-post-scheduler' ); ?></option>
						<option value="score" <?php selected( $mode, 'score' ); ?>><?php esc_html_e( 'Quality Score Threshold', 'ai-post-scheduler' ); ?></option>
						<option value="similarity" <?php selected( $mode, 'similarity' ); ?>><?php esc_html_e( 'Dual-Boundary Semantic Gate (Vector Similarity)', 'ai-post-scheduler' ); ?></option>
					</select>
					<p class="description"><?php esc_html_e( 'Applies only to authors whose Topic Auto-Approval Policy is set to "Use Global Settings". Changing this affects every one of those authors. Authors with their own policy are not affected.', 'ai-post-scheduler' ); ?></p>
					<p class="description aips-embeddings-warning<?php echo $disabled ? '' : ' aips-hidden'; ?>" id="aips-auto-approval-embeddings-warning" style="color: #b32d2e;<?php echo $disabled ? '' : ' display: none;'; ?>">
						<?php esc_html_e( 'Embeddings are currently disabled. The semantic gate cannot measure niche relevance until embeddings are enabled.', 'ai-post-scheduler' ); ?>
					</p>
					<?php
					return (string) ob_get_clean();
				},
			),
			array(
				'key'          => 'aips_author_topic_auto_approval_min_score',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 70,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_authors_section',
				'label'        => __( 'Minimum Topic Quality Score', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_author_topic_auto_approval_min_relevance',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 65,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_authors_section',
				'label'        => __( 'Minimum Author Relevance', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_author_topic_auto_approval_max_similarity',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.85,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_authors_section',
				'label'        => __( 'Max Duplicate Similarity', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'sanitize_callback' => 'floatval',
			),
			array(
				'key'          => 'aips_author_topic_auto_approval_fallback',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'smart_split',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_authors_section',
				'label'        => __( 'Approval Fallback Action', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'smart_split' => __( 'Reject duplicates, hold remaining topics in Pending', 'ai-post-scheduler' ),
						'pending'     => __( 'Leave all topics Pending', 'ai-post-scheduler' ),
						'rejected'    => __( 'Reject all non-qualifying topics', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_topic_similarity_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.85,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_feedback_section',
				'label'        => __( 'Topic Similarity Threshold', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'sanitize_callback' => static function( $value ) {
					if ( ! is_numeric( $value ) ) {
						return 0.85;
					}
					return min( 1.0, max( 0.1, (float) $value ) );
				},
			),

			// -----------------------------------------------------------------
			// Tab: Notifications ('settings-notifications')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_review_notifications_email',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_delivery_section',
				'label'        => __( 'Notification Email Addresses', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_notification_preferences',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array(
					'generation_failed'            => 'both',
					'quota_alert'                  => 'both',
					'integration_error'            => 'both',
					'scheduler_error'              => 'both',
					'system_error'                 => 'both',
					'template_generated'           => 'db',
					'manual_generation_completed'  => 'db',
					'post_ready_for_review'        => 'db',
					'post_rejected'                => 'db',
					'post_consolidated'            => 'both',
					'duplicate_groups_found'       => 'db',
					'partial_generation_completed' => 'db',
					'post_generated'               => 'both',
				),
				'sanitize_callback' => static function( $value ) {
					$preferences = is_array( $value ) ? $value : array();
					$defaults    = AIPS_Config::get_instance()->get_option( 'aips_notification_preferences' );
					$allowed_modes = class_exists( 'AIPS_Notifications' )
						? array_keys( AIPS_Notifications::get_channel_mode_options() )
						: array( 'both', 'email', 'db', 'none' );
					$registry    = class_exists( 'AIPS_Notifications' )
						? AIPS_Notifications::get_notification_type_registry()
						: array();
					$sanitized   = array();

					foreach ( $registry as $type => $meta ) {
						$fallback_mode = isset( $defaults[ $type ] ) ? $defaults[ $type ] : ( isset( $meta['default_mode'] ) ? $meta['default_mode'] : 'both' );
						$mode = isset( $preferences[ $type ] ) ? sanitize_key( $preferences[ $type ] ) : $fallback_mode;

						if ( ! in_array( $mode, $allowed_modes, true ) ) {
							$mode = $fallback_mode;
						}

						$sanitized[ $type ] = $mode;
					}

					return $sanitized;
				},
			),

			// System Health & Resilience Alerts
			array(
				'key'          => 'aips_notification_preferences_generation_failed',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'both',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_system_section',
				'label'        => __( 'Generation Failure Alerts', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[generation_failed]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'generation_failed',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_quota_alert',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'both',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_system_section',
				'label'        => __( 'Quota & Rate Exceeded', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[quota_alert]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'quota_alert',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_circuit_breaker_opened',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'both',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_system_section',
				'label'        => __( 'Circuit Breaker Triggered', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[circuit_breaker_opened]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'circuit_breaker_opened',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_rate_limit_reached',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'both',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_system_section',
				'label'        => __( 'API Rate Limit Encountered', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[rate_limit_reached]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'rate_limit_reached',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_integration_error',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'both',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_system_section',
				'label'        => __( 'AI Provider Integration Errors', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[integration_error]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'integration_error',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_scheduler_error',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'both',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_system_section',
				'label'        => __( 'Scheduler Execution Errors', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[scheduler_error]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'scheduler_error',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_system_error',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'both',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_system_section',
				'label'        => __( 'General System & Fatal Errors', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[system_error]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'system_error',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),

			// Content & Editorial Workflow Alerts
			array(
				'key'          => 'aips_notification_preferences_post_ready_for_review',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'db',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_content_section',
				'label'        => __( 'Post Ready for Review', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[post_ready_for_review]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'post_ready_for_review',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_post_generated',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'both',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_content_section',
				'label'        => __( 'Post Published / Generated', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[post_generated]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'post_generated',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_partial_generation_completed',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'db',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_content_section',
				'label'        => __( 'Partial Generation Completed', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[partial_generation_completed]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'partial_generation_completed',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_post_rejected',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'db',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_content_section',
				'label'        => __( 'Editorial Post Rejection', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[post_rejected]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'post_rejected',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_post_consolidated',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'both',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_content_section',
				'label'        => __( 'Topic Deduplication / Consolidation', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[post_consolidated]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'post_consolidated',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_duplicate_groups_found',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'db',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_content_section',
				'label'        => __( 'Duplicate Clusters Detected', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[duplicate_groups_found]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'duplicate_groups_found',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_author_topics_generated',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'db',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_content_section',
				'label'        => __( 'Author Persona Topics Generated', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[author_topics_generated]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'author_topics_generated',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_author_suggestions',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'db',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_content_section',
				'label'        => __( 'Author Persona Topic Suggestions', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[author_suggestions]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'author_suggestions',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_research_topics_ready',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'db',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_content_section',
				'label'        => __( 'Research Topics Ready', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[research_topics_ready]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'research_topics_ready',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),

			// Automation & Operational Maintenance
			array(
				'key'          => 'aips_notification_preferences_template_generated',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'db',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_automation_section',
				'label'        => __( 'Template Generation Finished', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[template_generated]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'template_generated',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_manual_generation_completed',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'db',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_automation_section',
				'label'        => __( 'Manual Generation Batch Completed', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[manual_generation_completed]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'manual_generation_completed',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_template_change',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'db',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_automation_section',
				'label'        => __( 'Template Configuration Changed', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[template_change]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'template_change',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_seeder_complete',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'db',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_automation_section',
				'label'        => __( 'Topic Seeder Run Finished', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[seeder_complete]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'seeder_complete',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_history_cleanup',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'db',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_automation_section',
				'label'        => __( 'Database History Pruned', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[history_cleanup]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'history_cleanup',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),

			// Scheduled Activity Digests & Reports
			array(
				'key'          => 'aips_notification_preferences_daily_digest',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'email',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_digests_section',
				'label'        => __( 'Daily Activity Digest', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[daily_digest]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'daily_digest',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_weekly_summary',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'email',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_digests_section',
				'label'        => __( 'Weekly Publishing Summary', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[weekly_summary]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'weekly_summary',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notification_preferences_monthly_report',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'email',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_digests_section',
				'label'        => __( 'Monthly Operations Report', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'name'       => 'aips_notification_preferences[monthly_report]',
					'parent_key' => 'aips_notification_preferences',
					'sub_key'    => 'monthly_report',
					'options'    => function() {
						return class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::get_channel_mode_options() : array( 'both' => 'Email & Admin Bar', 'email' => 'Email Only', 'db' => 'Admin Bar Only', 'none' => 'Disabled' );
					},
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_notif_digest_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_summarized_digest_section',
				'label'        => __( 'Enable Summarized Notification Digest', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_notif_digest_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 5,
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_summarized_digest_section',
				'label'        => __( 'Digest Event Threshold', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_notif_digest_max_delay',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3600,
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_summarized_digest_section',
				'label'        => __( 'Max Digest Delay (Seconds)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_notif_digest_types',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array( 'post_generated', 'post_ready_for_review' ),
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_summarized_digest_section',
				'label'        => __( 'Digest Event Types', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array(
					'options' => function() {
						$choices = array();
						foreach ( AIPS_Notification_Registry::get_digest_eligible_types() as $key => $meta ) {
							$choices[ $key ] = $meta['label'];
						}
						return $choices;
					},
				),
				// Drop types that are not digest-eligible (lost in the #2398 registry move).
				'sanitize_callback' => static function( $value ) {
					return ( new AIPS_Settings_UI() )->sanitize_digest_types( $value );
				},
			),
			array(
				'key'          => 'aips_notif_digest_actions',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_summarized_digest_section',
				'label'        => __( 'Queue Actions', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_ACTION,
				'control_options' => array(
					'id'           => 'aips-flush-digest-btn',
					'button_label' => __( 'Send Pending Digest Now', 'ai-post-scheduler' ),
					'parent_key'   => '_action_virtual',
					'extra_html'   => function() {
						$queue_count = class_exists( 'AIPS_Notifications' ) ? AIPS_Notifications::instance()->get_digest_queue_count() : 0;
						return sprintf(
							' <span class="description">' .
							/* translators: %s: span element containing pending count */
							esc_html__( 'Currently %s pending notifications in the digest queue.', 'ai-post-scheduler' ) .
							'</span>',
							'<strong id="aips-digest-queue-count">' . esc_html( $queue_count ) . '</strong>'
						);
					},
				),
			),

			// -----------------------------------------------------------------
			// Tab: Resilience & Limits ('settings-resilience')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_enable_retry',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_retry_section',
				'label'        => __( 'Enable Exponential Retry', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_retry_max_attempts',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_retry_section',
				'label'        => __( 'Maximum Retry Attempts', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_retry_initial_delay',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 1,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_retry_section',
				'label'        => __( 'Initial Retry Delay (s)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_partial_auto_repair',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_retry_section',
				'label'        => __( 'Auto-Repair Partial Posts', 'ai-post-scheduler' ),
				'description'  => __( 'Automatically retry and repair invalid components on partially generated draft posts every 15 minutes.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_partial_max_retries',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_retry_section',
				'label'        => __( 'Max Partial Repair Attempts', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum automatic repair attempts per partial post before requiring manual retry.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array(
					'min'  => 1,
					'max'  => 20,
					'step' => 1,
				),
				'sanitize_callback' => static function( $v ) {
					return max( 1, min( 20, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_wp_ai_request_timeout',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 90,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_connector_section',
				'label'        => __( 'AI Request Timeout (s)', 'ai-post-scheduler' ),
				'description'  => __( 'How long to wait for one AI response, from 30 to 300 seconds. Raise it if long posts or images time out.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 30, 'max' => 300, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return min( 300, max( 30, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_wp_ai_connector_cooldown',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 60,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_connector_section',
				'label'        => __( 'Pause After Failed Requests (s)', 'ai-post-scheduler' ),
				'description'  => __( 'How long to pause a connector after two failed requests in a row. Set to 0 for no pause.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'max' => 3600, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return min( 3600, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_wp_ai_connector_config_cooldown',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 900,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_connector_section',
				'label'        => __( 'Pause After Account Errors (s)', 'ai-post-scheduler' ),
				'description'  => __( 'How long to pause a connector after one API key, approval, billing, or quota error. Set to 0 for no pause.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'max' => 86400, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return min( 86400, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_enable_rate_limiting',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_rate_limit_section',
				'label'        => __( 'Enable API Rate Limiting', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_rate_limit_requests',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 10,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_rate_limit_section',
				'label'        => __( 'Max Requests per Window', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_rate_limit_period',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 60,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_rate_limit_section',
				'label'        => __( 'Rate Limit Window (s)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_generation_delay_seconds',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 2,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_batch_section',
				'label'        => __( 'Generation Delay (s)', 'ai-post-scheduler' ),
				'description'  => __( 'Delay between consecutive generation requests to smooth load on AI providers.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'max' => 30, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return min( 30, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_ai_job_delay_seconds',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 0,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_batch_section',
				'label'        => __( 'Delay Between AI Background Jobs (s)', 'ai-post-scheduler' ),
				'description'  => __( 'Minimum wait after one AI background job slice finishes before the next one starts, across all jobs. Use it to work through a large backlog slowly. A slice can make several AI calls. 0 turns it off.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'max' => 3600, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return min( 3600, max( 0, (int) $v ) );
				},
			),
			array(
				'key'          => 'aips_batch_resume_cooldown_minutes',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 5,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_batch_section',
				'label'        => __( 'Batch Resume Cooldown (Minutes)', 'ai-post-scheduler' ),
				'description'  => __( 'Cooldown period before resumed batches execute to avoid thrashing.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 1440, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return min( 1440, max( 1, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_enable_circuit_breaker',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_circuit_breaker_section',
				'label'        => __( 'Enable Circuit Breaker', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_circuit_breaker_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 5,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_circuit_breaker_section',
				'label'        => __( 'Consecutive Failure Threshold', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_circuit_breaker_timeout',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 300,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_circuit_breaker_section',
				'label'        => __( 'Circuit Open Timeout (s)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key' => 'aips_disable_generation_limiter', 'type' => AIPS_Setting_Definition::TYPE_BOOL, 'default' => false,
				'tab' => 'settings-resilience', 'section' => 'aips_resilience_generation_limits_section',
				'label' => __( 'Disable Post Generation Ceilings', 'ai-post-scheduler' ),
				'description' => __( 'Turn off hourly, daily, weekly, and monthly post generation ceilings.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE, 'sanitize_callback' => 'absint',
			),
			array(
				'key' => 'aips_generation_limiter_bypass_manual', 'type' => AIPS_Setting_Definition::TYPE_BOOL, 'default' => true,
				'tab' => 'settings-resilience', 'section' => 'aips_resilience_generation_limits_section',
				'label' => __( 'Allow manual generation to bypass ceilings', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE, 'sanitize_callback' => 'absint',
			),
			array(
				'key' => 'aips_generation_limiter_post_types', 'type' => AIPS_Setting_Definition::TYPE_ARRAY,
				'default' => array('post', 'page'), 'tab' => 'settings-resilience', 'section' => 'aips_resilience_generation_limits_section',
				'label' => __( 'Counted Post Types', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array('options' => static function() {
					$types = class_exists('AIPS_Utilities') ? AIPS_Utilities::get_selectable_post_types() : array();
					$options = array();
					foreach ($types as $key => $type) { $options[$key] = is_array($type) ? $type['label'] : $type; }
					return $options ?: array('post' => __('Posts', 'ai-post-scheduler'), 'page' => __('Pages', 'ai-post-scheduler'));
				}),
				'sanitize_callback' => static function($value) {
					$types = class_exists('AIPS_Utilities') ? AIPS_Utilities::get_selectable_post_types() : array('post' => 'post', 'page' => 'page');
					$valid = array_keys($types);
					$values = is_array($value) ? array_filter($value, 'is_scalar') : array();
					$clean = array_values(array_intersect(array_map('sanitize_key', $values), $valid));
					return $clean ?: $valid;
				},
			),
			array(
				'key' => 'aips_generation_limiter_post_statuses', 'type' => AIPS_Setting_Definition::TYPE_ARRAY,
				'default' => array('publish', 'draft', 'pending', 'future', 'private'), 'tab' => 'settings-resilience', 'section' => 'aips_resilience_generation_limits_section',
				'label' => __( 'Counted Post Statuses', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array('options' => array('publish' => __('Published', 'ai-post-scheduler'), 'draft' => __('Draft', 'ai-post-scheduler'), 'pending' => __('Pending Review', 'ai-post-scheduler'), 'future' => __('Scheduled', 'ai-post-scheduler'), 'private' => __('Private', 'ai-post-scheduler'))),
				'sanitize_callback' => static function($value) {
					$valid = array('publish', 'draft', 'pending', 'future', 'private');
					$values = is_array($value) ? array_filter($value, 'is_scalar') : $valid;
					$clean = array_values(array_intersect(array_map('sanitize_key', $values), $valid));
					return $clean ?: $valid;
				},
			),
			array(
				'key' => 'aips_generation_limit_hourly', 'type' => AIPS_Setting_Definition::TYPE_INT, 'default' => 50,
				'tab' => 'settings-resilience', 'section' => 'aips_resilience_generation_limits_section',
				'label' => __( 'Post Generation Ceiling per Hour', 'ai-post-scheduler' ), 'description' => __( 'Set to 0 for no hourly ceiling.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER, 'control_options' => array( 'min' => 0 ), 'sanitize_callback' => 'absint',
			),
			array(
				'key' => 'aips_generation_limit_daily', 'type' => AIPS_Setting_Definition::TYPE_INT, 'default' => 200,
				'tab' => 'settings-resilience', 'section' => 'aips_resilience_generation_limits_section',
				'label' => __( 'Post Generation Ceiling per Day', 'ai-post-scheduler' ), 'description' => __( 'Set to 0 for no daily ceiling.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER, 'control_options' => array( 'min' => 0 ), 'sanitize_callback' => 'absint',
			),
			array(
				'key' => 'aips_generation_limit_weekly', 'type' => AIPS_Setting_Definition::TYPE_INT, 'default' => 1000,
				'tab' => 'settings-resilience', 'section' => 'aips_resilience_generation_limits_section',
				'label' => __( 'Post Generation Ceiling per Week', 'ai-post-scheduler' ), 'description' => __( 'Set to 0 for no weekly ceiling.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER, 'control_options' => array( 'min' => 0 ), 'sanitize_callback' => 'absint',
			),
			array(
				'key' => 'aips_generation_limit_monthly', 'type' => AIPS_Setting_Definition::TYPE_INT, 'default' => 3500,
				'tab' => 'settings-resilience', 'section' => 'aips_resilience_generation_limits_section',
				'label' => __( 'Post Generation Ceiling per 30 Days', 'ai-post-scheduler' ), 'description' => __( 'Set to 0 for no monthly ceiling.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER, 'control_options' => array( 'min' => 0 ), 'sanitize_callback' => 'absint',
			),
			array(
				'key' => 'aips_generation_limits_usage', 'type' => null, 'default' => null,
				'tab' => 'settings-resilience', 'section' => 'aips_resilience_generation_limits_section',
				'label' => __( 'Current Usage', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_ACTION,
				'render_callback' => static function() {
					$limiter = AIPS_Container::get_instance()->make(AIPS_Post_Generation_Limiter::class);
					$usage = $limiter->get_usage();
					$labels = array('hourly' => __('Past hour', 'ai-post-scheduler'), 'daily' => __('Past 24 hours', 'ai-post-scheduler'), 'weekly' => __('Past 7 days', 'ai-post-scheduler'), 'monthly' => __('Past 30 days', 'ai-post-scheduler'));
					$html = '<div class="aips-generation-limits-usage">';
					foreach ($usage as $period => $data) {
						$limit = $data['limit'] > 0 ? (string) $data['limit'] : __('Unlimited', 'ai-post-scheduler');
						$html .= sprintf('<p><strong>%1$s:</strong> %2$s / %3$s</p>', esc_html($labels[$period] ?? $period), esc_html((string) $data['count']), esc_html($limit));
					}
					return $html . '</div>';
				},
			),
			array(
				'key'          => 'aips_catchup_mode',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'off',
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_catchup_section',
				'label'        => __( 'Missed-Run Catch-Up Mode', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'off'    => __( 'Off (Preview only)', 'ai-post-scheduler' ),
						'manual' => __( 'Manual (Admin button only)', 'ai-post-scheduler' ),
						'auto'   => __( 'Automatic (Background catch-up)', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $value ) {
					$value = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
					return in_array( $value, array( 'off', 'manual', 'auto' ), true ) ? $value : 'off';
				},
			),
			array(
				'key'          => 'aips_catchup_max_age_hours',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 168,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_catchup_section',
				'label'        => __( 'Catch-Up Max Age (Hours)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return max( 1, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_catchup_max_posts_per_tick',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_catchup_section',
				'label'        => __( 'Max Catch-Up Posts Per Tick', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return max( 1, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_catchup_max_attempts',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_catchup_section',
				'label'        => __( 'Max Catch-Up Attempts Per Slot', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return max( 1, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_catchup_include_paused',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_catchup_section',
				'label'        => __( 'Include Paused Schedules in Catch-Up', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_catchup_publish_mode',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'now',
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_catchup_section',
				'label'        => __( 'Catch-Up Publish Time Mode', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'now'            => __( 'Publish Immediately (Now)', 'ai-post-scheduler' ),
						'stagger_future' => __( 'Stagger Future (Reserved)', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $value ) {
					$value = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
					return in_array( $value, array( 'now', 'stagger_future' ), true ) ? $value : 'now';
				},
			),

			// -----------------------------------------------------------------
			// Tab: Content Strategy ('settings-content-strategy')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_site_niche',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-content-strategy',
				'section'      => 'aips_content_strategy_section',
				'label'        => __( 'Site Niche & Industry', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_site_target_audience',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-content-strategy',
				'section'      => 'aips_content_strategy_section',
				'label'        => __( 'Target Audience', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_site_content_goals',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-content-strategy',
				'section'      => 'aips_content_strategy_section',
				'label'        => __( 'Content Objectives & Goals', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXTAREA,
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			array(
				'key'          => 'aips_default_article_structure_id',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 0,
				'tab'          => 'settings-content-strategy',
				'section'      => 'aips_content_strategy_section',
				'label'        => __( 'Default Article Structure', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => function() {
						$choices = array( 0 => __( 'Select an article structure', 'ai-post-scheduler' ) );
						$repository = new AIPS_Article_Structure_Repository();
						$structures = $repository->get_all( false );
						foreach ( is_array( $structures ) ? $structures : array() as $structure ) {
							$id = isset( $structure->id ) ? absint( $structure->id ) : 0;
							if ( $id < 1 || empty( $structure->name ) ) {
								continue;
							}
							$is_active = ! isset( $structure->is_active ) || (bool) $structure->is_active;
							$label = (string) $structure->name;
							if ( ! $is_active ) {
								$label .= ' ' . __( '(Inactive)', 'ai-post-scheduler' );
							}
							$choices[ $id ] = $label;
						}
						return $choices;
					},
				),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_site_brand_voice',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-content-strategy',
				'section'      => 'aips_content_strategy_section',
				'label'        => __( 'Brand Voice & Persona', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXTAREA,
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			array(
				'key'          => 'aips_site_content_language',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'en',
				'tab'          => 'settings-content-strategy',
				'section'      => 'aips_content_strategy_section',
				'label'        => __( 'Content Language', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_site_content_guidelines',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-content-strategy',
				'section'      => 'aips_content_strategy_section',
				'label'        => __( 'Editorial Guidelines', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXTAREA,
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			array(
				'key'          => 'aips_site_excluded_topics',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-content-strategy',
				'section'      => 'aips_content_strategy_section',
				'label'        => __( 'Excluded Topics & Negative Keywords', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXTAREA,
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			array(
				'key'          => 'aips_research_niches',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array(),
				'tab'          => 'settings-content-strategy',
				'section'      => 'aips_content_strategy_section',
				'label'        => __( 'Target Research Niches', 'ai-post-scheduler' ),
				'description'  => __( 'One niche per line.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXTAREA,
				'render_callback' => static function( $definition, $value ) {
					$lines = is_array( $value ) ? implode( "\n", array_map( 'strval', $value ) ) : (string) $value;
					return sprintf(
						'<textarea name="%1$s" id="%1$s" rows="5" class="large-text">%2$s</textarea>',
						esc_attr( $definition->get_key() ),
						esc_textarea( $lines )
					);
				},
				'sanitize_callback' => static function( $value ) {
					if ( is_string( $value ) ) {
						$value = preg_split( '/[\r\n,]+/', $value );
					}
					if ( ! is_array( $value ) ) {
						return array();
					}
					$out = array();
					foreach ( $value as $item ) {
						$item = sanitize_text_field( (string) $item );
						if ( '' !== $item ) {
							$out[] = $item;
						}
					}
					return $out;
				},
			),

			// -----------------------------------------------------------------
			// Tab: Performance & Cache ('settings-cache')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_enable_cache_system',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-cache',
				'section'      => 'aips_cache_section',
				'label'        => __( 'Enable Caching Layer', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_cache_driver',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'auto',
				'tab'          => 'settings-cache',
				'section'      => 'aips_cache_section',
				'label'        => __( 'Cache Storage Driver', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'auto'            => __( 'Automatic (WP Object Cache when a persistent cache is installed, otherwise request-scoped) (default)', 'ai-post-scheduler' ),
						'array'           => __( 'Array (in-memory, request-scoped)', 'ai-post-scheduler' ),
						'wp_object_cache' => __( 'WP Object Cache (uses wp_cache_* functions)', 'ai-post-scheduler' ),
						'db'              => __( 'Database (persistent, uses plugin DB table)', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_cache_db_prefix',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-cache',
				'section'      => 'aips_cache_section',
				'label'        => __( 'Cache Key Prefix', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_cache_default_ttl',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3600,
				'tab'          => 'settings-cache',
				'section'      => 'aips_cache_section',
				'label'        => __( 'Default Cache TTL (s)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_auto_prune_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'Enable Automated Database Pruning', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_db_prune_interval',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'daily',
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'Prune Cleanup Interval', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'daily'      => __( 'Daily', 'ai-post-scheduler' ),
						'twicedaily' => __( 'Twice Daily', 'ai-post-scheduler' ),
						'weekly'     => __( 'Weekly', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_history_log_retention_value',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 60,
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'History Log Retention Value', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_history_log_retention_unit',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'days',
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'History Log Retention Unit', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'days'   => __( 'Days', 'ai-post-scheduler' ),
						'weeks'  => __( 'Weeks', 'ai-post-scheduler' ),
						'months' => __( 'Months', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_history_retention_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'Prune Old History Runs', 'ai-post-scheduler' ),
				'description'  => __( 'Deletes finished History runs older than the period below when automated pruning is on. Runs whose post still exists are kept. Lifetime totals go down as runs are deleted, and deleted runs cannot be restored.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_history_retention_value',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 365,
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'History Run Retention Value', 'ai-post-scheduler' ),
				'description'  => __( 'How long to keep finished runs. Only used when Prune Old History Runs is on.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_history_retention_unit',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'days',
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'History Run Retention Unit', 'ai-post-scheduler' ),
				'description'  => __( 'Days, weeks or months for the value above.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'days'   => __( 'Days', 'ai-post-scheduler' ),
						'weeks'  => __( 'Weeks', 'ai-post-scheduler' ),
						'months' => __( 'Months', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_ai_error_log_retention_value',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 30,
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'AI Error Log Retention Value', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_ai_error_log_retention_unit',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'days',
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'AI Error Log Retention Unit', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'days'   => __( 'Days', 'ai-post-scheduler' ),
						'weeks'  => __( 'Weeks', 'ai-post-scheduler' ),
						'months' => __( 'Months', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_clean_orphaned_embeddings',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'Clean Orphaned Embeddings', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_clean_expired_topics',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'Clean Expired Topics', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),

			// -----------------------------------------------------------------
			// Tab: API Keys ('settings-api-keys')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_unsplash_access_key',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-api-keys',
				'section'      => 'aips_api_keys_section',
				'label'        => __( 'Unsplash Access Key', 'ai-post-scheduler' ),
				'description'  => __( 'API credentials for fetching featured and inline images from Unsplash.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SECRET,
				'sanitize_callback' => 'sanitize_text_field',
			),

			// -----------------------------------------------------------------
			// Tab: Developers ('settings-developers')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_enable_logging',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-developers',
				'section'      => 'aips_developers_section',
				'label'        => __( 'Enable Execution Logging', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_developer_mode',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-developers',
				'section'      => 'aips_developers_section',
				'label'        => __( 'Developer / Debug Mode', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_persist_table_filters',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-developers',
				'section'      => 'aips_developers_section',
				'label'        => __( 'Persist Table Filters', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_log_retention_days',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 30,
				'tab'          => 'settings-developers',
				'section'      => 'aips_developers_section',
				'label'        => __( 'Log Retention Period (Days)', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => 'absint',
			),
		);

		$this->register_many( $definitions );
	}
}

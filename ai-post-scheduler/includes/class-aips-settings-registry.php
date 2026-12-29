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
	 * @param string        $id          Section identifier.
	 * @param string        $title       Localized section title.
	 * @param string        $tab         Parent tab key.
	 * @param callable|null $callback    Optional section header description callback.
	 * @param int           $order       Display order.
	 * @param string        $description Optional plain-text section intro description.
	 * @return void
	 */
	public function register_section( $id, $title, $tab, $callback = null, $order = 10, $description = '' ) {
		$id  = sanitize_key( $id );
		$tab = sanitize_key( $tab );

		$this->sections[ $id ] = array(
			'id'          => $id,
			'title'       => $title,
			'tab'         => $tab,
			'callback'    => $callback,
			'order'       => $order,
			'description' => (string) $description,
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
	 * Return option keys that contain secrets/credentials and must never be exported or silently reset.
	 *
	 * @return array<int, string>
	 */
	public function get_secret_keys() {
		$this->ensure_bootstrapped();
		$secrets = array(
			'aips_log_secret',
			'aips_unsplash_access_key',
			'aips_gsc_service_account',
		);

		foreach ( $this->definitions as $key => $definition ) {
			if ( AIPS_Setting_Definition::CONTROL_SECRET === $definition->get_control_type() ) {
				$secrets[] = $key;
			}
		}

		return array_values( array_unique( $secrets ) );
	}

	/**
	 * Return persisted, non-secret setting definitions belonging to a given tab.
	 *
	 * Used by "Reset Tab to Defaults" and tab-scoped operations.
	 *
	 * @param string $tab Tab key.
	 * @return array<string, AIPS_Setting_Definition>
	 */
	public function get_persisted_definitions_by_tab( $tab ) {
		$this->ensure_bootstrapped();
		$tab         = sanitize_key( $tab );
		$secrets     = $this->get_secret_keys();
		$sections    = $this->get_sections_by_tab( $tab );
		$section_ids = array_keys( $sections );
		$result      = array();

		foreach ( $this->definitions as $key => $definition ) {
			if ( null === $definition->get_type() || $definition->is_action() ) {
				continue;
			}
			if ( in_array( $key, $secrets, true ) ) {
				continue;
			}

			$parent_key = $definition->get_control_option( 'parent_key' );
			if ( '_action_virtual' === $parent_key ) {
				continue;
			}
			if ( ! empty( $definition->get_control_option( 'sub_key' ) ) && ! empty( $parent_key ) ) {
				// Include the parent option when any of its sub-keys live on this tab.
				if ( $definition->get_tab() === $tab || in_array( $definition->get_section(), $section_ids, true ) ) {
					$parent_def = $this->get_definition( $parent_key );
					if ( $parent_def && ! in_array( $parent_key, $secrets, true ) ) {
						$result[ $parent_key ] = $parent_def;
					}
				}
				continue;
			}

			if ( $definition->get_tab() === $tab || in_array( $definition->get_section(), $section_ids, true ) ) {
				$result[ $key ] = $definition;
			}
		}

		return $result;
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
				'description' => __( 'Defaults, images & sources', 'ai-post-scheduler' ),
				'order'       => 10,
			),
			'settings-ai'               => array(
				'label'       => __( 'AI Engine', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-rest-api',
				'description' => __( 'Providers, connectors & token budgets', 'ai-post-scheduler' ),
				'order'       => 20,
			),
			'settings-ai-models'        => array(
				'label'       => __( 'Models & Routing', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-randomize',
				'description' => __( 'Connector-specific model choices and routing fallbacks', 'ai-post-scheduler' ),
				'order'       => 25,
			),
			'settings-embeddings'       => array(
				'label'       => __( 'Embeddings & Indexing', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-networking',
				'description' => __( 'Vector search, sync & related posts', 'ai-post-scheduler' ),
				'order'       => 30,
			),
			'settings-ai-assistance'    => array(
				'label'       => __( 'AI Assistance', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-superhero-alt',
				'description' => __( 'Suggestion behavior & privacy', 'ai-post-scheduler' ),
				'order'       => 40,
			),
			'settings-content-strategy' => array(
				'label'       => __( 'Content Strategy', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-art',
				'description' => __( 'Brand voice & persona defaults', 'ai-post-scheduler' ),
				'order'       => 50,
			),
			'settings-linking'          => array(
				'label'       => __( 'Internal Linking', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-admin-links',
				'description' => __( 'Link index, rules & auto-linking', 'ai-post-scheduler' ),
				'order'       => 60,
			),
			'settings-monetization'     => array(
				'label'       => __( 'Monetization', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-money-alt',
				'description' => __( 'Affiliate links & disclosures', 'ai-post-scheduler' ),
				'order'       => 65,
			),
			'settings-feedback'         => array(
				'label'       => __( 'Topics & Deduplication', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-thumbs-up',
				'description' => __( 'Topic approval & duplicate guards', 'ai-post-scheduler' ),
				'order'       => 70,
			),
			'settings-notifications'    => array(
				'label'       => __( 'Notifications', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-email-alt',
				'description' => __( 'Email & alert channels', 'ai-post-scheduler' ),
				'order'       => 80,
			),
			'settings-resilience'       => array(
				'label'       => __( 'Resilience & Limits', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-shield',
				'description' => __( 'Retries, rate limits & circuit breaker', 'ai-post-scheduler' ),
				'order'       => 90,
			),
			'settings-cache'            => array(
				'label'       => __( 'Performance & Data', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-performance',
				'description' => __( 'Caching, pruning & backup', 'ai-post-scheduler' ),
				'order'       => 100,
			),
			'settings-api-keys'         => array(
				'label'       => __( 'Integrations & API Keys', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-admin-network',
				'description' => __( 'Unsplash & Search Console', 'ai-post-scheduler' ),
				'order'       => 110,
			),
			'settings-developers'       => array(
				'label'       => __( 'Developers', 'ai-post-scheduler' ),
				'icon'        => 'dashicons-editor-code',
				'description' => __( 'Logging, debug & telemetry', 'ai-post-scheduler' ),
				'order'       => 120,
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
			array(
				'aips_general_section',
				__( 'Post Creation Defaults', 'ai-post-scheduler' ),
				'settings-general',
				10,
				__( 'Default WordPress post attributes and editor preferences applied when generating or bulk-publishing content.', 'ai-post-scheduler' ),
			),
			array(
				'aips_post_images_section',
				__( 'Post Content Images', 'ai-post-scheduler' ),
				'settings-general',
				20,
				__( 'Control how many images can be inserted into generated posts and which image providers are allowed.', 'ai-post-scheduler' ),
			),
			array(
				'aips_sources_section',
				__( 'Sources & Prompt Ingestion', 'ai-post-scheduler' ),
				'settings-general',
				30,
				__( 'Configure fetch size limits, snippet truncation, and storage behavior when fetching external reference URLs as content sources.', 'ai-post-scheduler' ),
			),
			array(
				'aips_admin_ui_section',
				__( 'Admin Interface Preferences', 'ai-post-scheduler' ),
				'settings-general',
				40,
				__( 'Quality-of-life preferences for AIPS administration screens.', 'ai-post-scheduler' ),
			),

			// AI Engine Tab
			array(
				'aips_ai_provider_section',
				__( 'Content Generation AI Provider', 'ai-post-scheduler' ),
				'settings-ai',
				10,
				__( 'Choose which AI backend and WordPress AI Connectors power content generation, or temporarily pause all scheduled generation runs.', 'ai-post-scheduler' ),
			),
			array(
				'aips_ai_tokens_section',
				__( 'Token Budgets & Prompt Optimization', 'ai-post-scheduler' ),
				'settings-ai',
				20,
				__( 'Cap output length per generated field, tune creativity (temperature), and enable multi-turn conversational generation to save tokens.', 'ai-post-scheduler' ),
			),
			array(
				'aips_ai_models_section',
				__( 'Models & Connector Routing', 'ai-post-scheduler' ),
				'settings-ai-models',
				10,
				__( 'Choose task-specific models for each WordPress AI Connector. A blank connector-specific choice uses that connector’s own default; legacy shared overrides apply only to the highest-priority configured connector.', 'ai-post-scheduler' ),
			),

			// Embeddings & Indexing Tab
			array(
				'aips_ai_embeddings_section',
				__( 'Vector Embeddings Engine & Model', 'ai-post-scheduler' ),
				'settings-embeddings',
				10,
				__( 'Vector embeddings power semantic search, related posts, clustering, and duplicate detection. You can use a different provider or model than content generation.', 'ai-post-scheduler' ),
			),
			array(
				'aips_ai_scope_section',
				__( 'Indexing Scope, Continuous Sync & Rate Limits', 'ai-post-scheduler' ),
				'settings-embeddings',
				20,
				__( 'Control which posts and topics are indexed, how new content is queued on publish, and daily/weekly/monthly embedding quotas.', 'ai-post-scheduler' ),
			),
			array(
				'aips_ai_related_posts_section',
				__( 'Frontend Related Posts Engine', 'ai-post-scheduler' ),
				'settings-embeddings',
				30,
				__( 'Display semantically related articles on your site using automatic insertion, the [aips_related_posts] shortcode, or the Gutenberg block.', 'ai-post-scheduler' ),
			),

			// AI Assistance Tab
			array(
				'aips_ai_assistance_section',
				__( 'AI Assistance', 'ai-post-scheduler' ),
				'settings-ai-assistance',
				10,
				__( 'Configure in-admin AI writing assistants that help fill out author personas, templates, sources, and content strategy fields.', 'ai-post-scheduler' ),
			),

			// Content Strategy Tab
			array(
				'aips_content_strategy_section',
				__( 'Site Content Strategy', 'ai-post-scheduler' ),
				'settings-content-strategy',
				10,
				__( 'Define site-wide niche, audience, brand voice, and editorial rules injected automatically into generation prompts.', 'ai-post-scheduler' ),
			),

			// Internal Linking Tab
			array(
				'aips_link_index_section',
				__( 'Internal Link Index & Graph', 'ai-post-scheduler' ),
				'settings-linking',
				10,
				__( 'Maintain an internal link graph of your site to power the Link Report, orphan detection, and anchor recommendations.', 'ai-post-scheduler' ),
			),
			array(
				'aips_link_rules_section',
				__( 'Manual Link Rules & Publish Behavior', 'ai-post-scheduler' ),
				'settings-linking',
				20,
				__( 'Configure keyword-based internal link rules, redirect provider integration, and how links are applied when posts are published.', 'ai-post-scheduler' ),
			),
			array(
				'aips_link_clicks_section',
				__( 'Link Click Tracking', 'ai-post-scheduler' ),
				'settings-linking',
				25,
				__( 'Optionally track reader clicks on AIPS-managed internal links and set how long click analytics are retained.', 'ai-post-scheduler' ),
			),
			array(
				'aips_silo_section',
				__( 'Topic Silos & Silo Guide Insertion', 'ai-post-scheduler' ),
				'settings-linking',
				30,
				__( 'Automatically insert an "In this guide" navigation list of spoke articles into pillar posts.', 'ai-post-scheduler' ),
			),
			array(
				'aips_ai_autolink_section',
				__( 'Contextual Internal Auto-Linking Engine', 'ai-post-scheduler' ),
				'settings-linking',
				40,
				__( 'Use semantic similarity to automatically suggest or insert contextual internal links inside post content with strict density guardrails.', 'ai-post-scheduler' ),
			),

			// Monetization Tab
			array(
				'aips_monetization_rules_section',
				__( 'Affiliate Linking Rules & Caps', 'ai-post-scheduler' ),
				'settings-monetization',
				10,
				__( 'Control how many affiliate links can be injected per generated article and enforce SEO link attributes.', 'ai-post-scheduler' ),
			),
			array(
				'aips_monetization_disclosure_section',
				__( 'FTC Affiliate Disclosure Notice', 'ai-post-scheduler' ),
				'settings-monetization',
				20,
				__( 'Configure the optional automated affiliate disclosure banner and where it appears on monetized posts.', 'ai-post-scheduler' ),
			),
			array(
				'aips_monetization_lifecycle_section',
				__( 'Deal Expiration', 'ai-post-scheduler' ),
				'settings-monetization',
				30,
				__( 'Choose how published posts behave when their assigned affiliate offer expires without a fallback offer.', 'ai-post-scheduler' ),
			),

			// Topics & Deduplication Tab
			array(
				'aips_authors_section',
				__( 'Author Persona Management & Topic Approval', 'ai-post-scheduler' ),
				'settings-feedback',
				10,
				__( 'Set the global default policy for approving newly generated author topics. Individual authors can override this in their profile.', 'ai-post-scheduler' ),
			),
			array(
				'aips_feedback_section',
				__( 'Topic Deduplication & Similarity', 'ai-post-scheduler' ),
				'settings-feedback',
				20,
				__( 'Prevent duplicate or overly similar topics from entering an author\'s topic queue or passing automatic approval.', 'ai-post-scheduler' ),
			),
			array(
				'aips_ai_deduplication_section',
				__( 'Semantic Duplicate Detection & Cannibalization Shield', 'ai-post-scheduler' ),
				'settings-feedback',
				30,
				__( 'Detect overlapping content before generation (Gatekeeper Guard) and scan published posts for keyword cannibalization clusters to merge or review.', 'ai-post-scheduler' ),
			),

			// Notifications Tab
			array(
				'aips_notifications_delivery_section',
				__( 'Email Routing & Delivery', 'ai-post-scheduler' ),
				'settings-notifications',
				10,
				__( 'Specify who receives AIPS email alerts. Leave empty to fall back to the WordPress site admin email.', 'ai-post-scheduler' ),
			),
			array(
				'aips_notifications_system_section',
				__( 'System Health & Resilience Alerts', 'ai-post-scheduler' ),
				'settings-notifications',
				20,
				__( 'Choose how critical failures, quota alerts, rate limits, and circuit breaker trips are delivered.', 'ai-post-scheduler' ),
			),
			array(
				'aips_notifications_content_section',
				__( 'Content & Editorial Workflow Alerts', 'ai-post-scheduler' ),
				'settings-notifications',
				30,
				__( 'Control notifications for generated drafts, pending reviews, rejections, consolidations, and topic suggestions.', 'ai-post-scheduler' ),
			),
			array(
				'aips_notifications_automation_section',
				__( 'Automation & Operational Maintenance', 'ai-post-scheduler' ),
				'settings-notifications',
				40,
				__( 'Configure notifications for scheduled template runs, manual batches, seeder jobs, and database pruning.', 'ai-post-scheduler' ),
			),
			array(
				'aips_notifications_summarized_digest_section',
				__( 'Summarized Notification Digest', 'ai-post-scheduler' ),
				'settings-notifications',
				50,
				__( 'Batch high-volume routine notifications into a single summary email instead of sending one email per event. Critical system errors are never delayed.', 'ai-post-scheduler' ),
			),
			array(
				'aips_notifications_digests_section',
				__( 'Scheduled Activity Digests & Reports', 'ai-post-scheduler' ),
				'settings-notifications',
				60,
				__( 'Configure periodic daily, weekly, and monthly summary reports covering publishing activity and site health.', 'ai-post-scheduler' ),
			),

			// Resilience & Limits Tab
			array(
				'aips_resilience_retry_section',
				__( 'Retry & Backoff Policy', 'ai-post-scheduler' ),
				'settings-resilience',
				10,
				__( 'Automatically retries a single failed AI request when a transient network or API glitch occurs, doubling the wait between attempts (e.g. 1s → 2s → 4s with jitter).', 'ai-post-scheduler' ),
			),
			array(
				'aips_resilience_connector_section',
				__( 'WordPress AI Connector Timeouts', 'ai-post-scheduler' ),
				'settings-resilience',
				15,
				__( 'Configure per-request timeouts and connector cooldown pauses when using WordPress AI Client connectors.', 'ai-post-scheduler' ),
			),
			array(
				'aips_resilience_rate_limit_section',
				__( 'API Rate Limiting', 'ai-post-scheduler' ),
				'settings-resilience',
				20,
				__( 'Caps the total number of AI API calls AIPS can send across all schedules within a sliding time window so you stay safely under your provider\'s requests-per-minute (RPM) quota.', 'ai-post-scheduler' ),
			),
			array(
				'aips_resilience_batch_section',
				__( 'Batch Pacing & Resume Cooldown', 'ai-post-scheduler' ),
				'settings-resilience',
				30,
				__( 'Controls spacing between posts during multi-post batches (Generation Delay) and how long AIPS waits before resuming a batch that paused early to avoid a PHP script timeout (Resume Cooldown).', 'ai-post-scheduler' ),
			),
			array(
				'aips_resilience_circuit_breaker_section',
				__( 'Circuit Breaker Protection', 'ai-post-scheduler' ),
				'settings-resilience',
				40,
				__( 'An emergency trip-switch: if AI requests fail consecutively N times (such as during a provider outage or invalid API key), AIPS pauses all AI calls for the Open Timeout period instead of repeatedly timing out.', 'ai-post-scheduler' ),
			),
			array(
				'aips_resilience_generation_limits_section',
				__( 'Post Generation Limits & Ceilings', 'ai-post-scheduler' ),
				'settings-resilience',
				50,
				__( 'Cap the maximum number of posts generated per hour, day, week, or month to protect your site and API budget.', 'ai-post-scheduler' ),
			),
			array(
				'aips_resilience_catchup_section',
				__( 'Missed-Run Catch-Up & Recovery', 'ai-post-scheduler' ),
				'settings-resilience',
				60,
				__( 'Control whether and how AIPS recovers scheduled runs that were missed during downtime or cron delays.', 'ai-post-scheduler' ),
			),

			// Performance & Data Tab
			array(
				'aips_cache_section',
				__( 'Cache Framework & Storage Driver', 'ai-post-scheduler' ),
				'settings-cache',
				10,
				__( 'Configure the internal caching layer used to reduce database queries across admin pages, templates, and cron runs.', 'ai-post-scheduler' ),
			),
			array(
				'aips_database_retention_section',
				__( 'Database & Data Retention', 'ai-post-scheduler' ),
				'settings-cache',
				30,
				__( 'Automatically prune old telemetry, generation history, error logs, source snapshots, and orphaned records to keep your WordPress database lean.', 'ai-post-scheduler' ),
			),
			array(
				'aips_settings_migration_section',
				__( 'Backup & Migration (Export / Import)', 'ai-post-scheduler' ),
				'settings-cache',
				40,
				__( 'Export all non-secret AIPS settings to JSON for backup or staging-to-production migration, or import a previously exported settings file.', 'ai-post-scheduler' ),
			),

			// Integrations & API Keys Tab
			array(
				'aips_api_keys_section',
				__( 'Third-Party API Keys', 'ai-post-scheduler' ),
				'settings-api-keys',
				10,
				__( 'Manage API keys for external media and data integrations.', 'ai-post-scheduler' ),
			),
			array(
				'aips_gsc_section',
				__( 'Google Search Console Integration', 'ai-post-scheduler' ),
				'settings-api-keys',
				20,
				__( 'Connect a read-only Google Search Console service account so internal link suggestions can prioritize the real search queries each post ranks for.', 'ai-post-scheduler' ),
			),

			// Developers Tab
			array(
				'aips_developers_section',
				__( 'Developer & Diagnostic Controls', 'ai-post-scheduler' ),
				'settings-developers',
				10,
				__( 'Diagnostic tools intended for troubleshooting, staging environments, and plugin development.', 'ai-post-scheduler' ),
			),
		);

		foreach ( $sections as $s ) {
			$this->register_section( $s[0], $s[1], $s[2], null, $s[3], isset( $s[4] ) ? $s[4] : '' );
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
		$public_post_types_options = static function() {
			$choices = array();
			if ( function_exists( 'get_post_types' ) ) {
				foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt_slug => $pt_obj ) {
					if ( 'attachment' === $pt_slug ) {
						continue;
					}
					$choices[ $pt_slug ] = ! empty( $pt_obj->labels->name ) ? $pt_obj->labels->name : $pt_slug;
				}
			}
			if ( empty( $choices ) ) {
				$choices = array(
					'post' => __( 'Posts', 'ai-post-scheduler' ),
					'page' => __( 'Pages', 'ai-post-scheduler' ),
				);
			}
			return $choices;
		};

		$sanitize_post_types = static function( $value ) {
			if ( ! is_array( $value ) ) {
				return array( 'post' );
			}
			$sanitized = array();
			foreach ( $value as $pt ) {
				if ( is_scalar( $pt ) ) {
					$pt = sanitize_key( (string) $pt );
					if ( '' !== $pt ) {
						$sanitized[] = $pt;
					}
				}
			}
			return ! empty( $sanitized ) ? array_values( array_unique( $sanitized ) ) : array( 'post' );
		};

		$retention_unit_options = array(
			'days'   => __( 'Days', 'ai-post-scheduler' ),
			'weeks'  => __( 'Weeks', 'ai-post-scheduler' ),
			'months' => __( 'Months', 'ai-post-scheduler' ),
		);

		$sanitize_retention_unit = static function( $value ) {
			$value = sanitize_key( (string) $value );
			return in_array( $value, array( 'days', 'weeks', 'months' ), true ) ? $value : 'days';
		};

		$sanitize_wp_ai_connector_models = static function( $value ) {
			return self::sanitize_wp_ai_connector_models( $value );
		};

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
				'description'  => __( 'Upper limit on how many inline images can be inserted into a single generated post (0–20). Set to 0 to disable inline images.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'max' => 20, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return min( 20, max( 0, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_allowed_image_sources',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array( 'ai_prompt', 'unsplash', 'media_library' ),
				'tab'          => 'settings-general',
				'section'      => 'aips_post_images_section',
				'label'        => __( 'Allowed Image Sources', 'ai-post-scheduler' ),
				'description'  => __( 'Choose which image providers templates and authors are allowed to use when inserting post images.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array(
					'options' => array(
						'ai_prompt'     => __( 'AI Image Generation (Prompt)', 'ai-post-scheduler' ),
						'unsplash'      => __( 'Unsplash Stock Photos', 'ai-post-scheduler' ),
						'media_library' => __( 'WordPress Media Library', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $value ) {
					$allowed = array( 'ai_prompt', 'unsplash', 'media_library' );
					if ( ! is_array( $value ) ) {
						return $allowed;
					}
					return array_values( array_intersect( $allowed, array_map( 'sanitize_key', $value ) ) );
				},
			),
			array(
				'key'          => 'aips_enable_post_insights_ui',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-general',
				'section'      => 'aips_general_section',
				'label'        => __( 'Enable Post Insights UI', 'ai-post-scheduler' ),
				'description'  => __( 'Display SEO, readability, and internal link metrics inside the WordPress post editor sidebar.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_source_fetch_max_response_bytes',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 2097152,
				'tab'          => 'settings-general',
				'section'      => 'aips_sources_section',
				'label'        => __( 'Max Fetch Response Size', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum HTTP response payload accepted when fetching a source URL, in bytes (default: 2,097,152 = 2 MB). Protects memory against oversized pages.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 65536, 'max' => 10485760, 'step' => 65536, 'unit' => __( 'bytes', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 10485760, max( 65536, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_source_fetch_max_chars',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 5000,
				'tab'          => 'settings-general',
				'section'      => 'aips_sources_section',
				'label'        => __( 'Max Extracted Characters per Source', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum characters of cleaned text stored per fetched source snapshot (1,000–100,000, default 5,000). Larger values retain more detail but increase database storage.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1000, 'max' => 100000, 'step' => 500, 'unit' => __( 'chars', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 100000, max( 1000, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_source_snippet_max_chars',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 800,
				'tab'          => 'settings-general',
				'section'      => 'aips_sources_section',
				'label'        => __( 'Max Characters per Source Snippet', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum characters extracted from each individual source when injecting reference material into a generation prompt (200–16,000, default 800).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 200, 'max' => 16000, 'step' => 100, 'unit' => __( 'chars', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 16000, max( 200, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_source_prompt_total_max_chars',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 16000,
				'tab'          => 'settings-general',
				'section'      => 'aips_sources_section',
				'label'        => __( 'Total Source Prompt Budget', 'ai-post-scheduler' ),
				'description'  => __( 'Combined character budget across all source snippets injected into a single AI prompt (1,000–16,000, default 16,000). Keeps input token costs predictable.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1000, 'max' => 16000, 'step' => 500, 'unit' => __( 'chars', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 16000, max( 1000, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_source_store_raw_html',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-general',
				'section'      => 'aips_sources_section',
				'label'        => __( 'Store Raw Fetched HTML', 'ai-post-scheduler' ),
				'description'  => __( 'Archive the original unparsed HTML alongside extracted text for each source snapshot. Increases database size; disable unless you need raw HTML inspection.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_persist_table_filters',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-general',
				'section'      => 'aips_admin_ui_section',
				'label'        => __( 'Remember Table Filters', 'ai-post-scheduler' ),
				'description'  => __( 'Persist search queries, status filters, and sort choices in your browser localStorage across page reloads on AIPS admin screens.', 'ai-post-scheduler' ),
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
				'description'  => __( 'Select the primary AI generation backend. Leave on Auto-detect to automatically pick the first available provider (Meow Apps AI Engine preferred).', 'ai-post-scheduler' ),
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
				'sanitize_callback' => static function( $value ) {
					$value = sanitize_text_field( (string) $value );
					if ( '' === $value ) {
						return '';
					}
					if ( class_exists( 'AIPS_AI_Provider_Factory' ) ) {
						$known = array_keys( AIPS_AI_Provider_Factory::all_providers() );
						return in_array( $value, $known, true ) ? $value : '';
					}
					return $value;
				},
			),
			array(
				'key'          => 'aips_ai_model',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai-models',
				'section'      => 'aips_ai_models_section',
				'label'        => __( 'Legacy Text / JSON Model Fallback', 'ai-post-scheduler' ),
				'description'  => __( 'Compatibility fallback for older shared model settings. It applies only to the highest-priority configured connector when its task-specific and per-connector choices are blank.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'render_callback' => static function() {
					return self::render_model_selector_field( 'aips_ai_model', __( 'Use connector default', 'ai-post-scheduler' ), __( 'Legacy Text / JSON Model Fallback', 'ai-post-scheduler' ), 'text' );
				},
				'dependencies' => array(
					'field' => 'aips_ai_provider',
					'value' => 'wp_ai_client',
				),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_ai_model_text',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai-models',
				'section'      => 'aips_ai_models_section',
				'label'        => __( 'Legacy Text Generation Model', 'ai-post-scheduler' ),
				'description'  => __( 'Compatibility fallback for text requests on the highest-priority connector. Leave blank to use the legacy text / JSON fallback or connector default.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'render_callback' => static function() {
					return self::render_model_selector_field( 'aips_ai_model_text', __( 'Use connector default', 'ai-post-scheduler' ), __( 'Legacy Text Generation Model', 'ai-post-scheduler' ), 'text' );
				},
				'dependencies' => array(
					'field' => 'aips_ai_provider',
					'value' => 'wp_ai_client',
				),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_ai_model_json',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai-models',
				'section'      => 'aips_ai_models_section',
				'label'        => __( 'Legacy Structured JSON Model', 'ai-post-scheduler' ),
				'description'  => __( 'Compatibility fallback for structured JSON requests on the highest-priority connector. Leave blank to use the legacy text / JSON fallback or connector default.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'render_callback' => static function() {
					return self::render_model_selector_field( 'aips_ai_model_json', __( 'Use connector default', 'ai-post-scheduler' ), __( 'Legacy Structured JSON Model', 'ai-post-scheduler' ), 'json' );
				},
				'dependencies' => array(
					'field' => 'aips_ai_provider',
					'value' => 'wp_ai_client',
				),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_ai_model_image',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai-models',
				'section'      => 'aips_ai_models_section',
				'label'        => __( 'Legacy Image Generation Model', 'ai-post-scheduler' ),
				'description'  => __( 'Compatibility fallback for image requests on the highest-priority connector. Leave blank to use that connector’s configured default.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'render_callback' => static function() {
					return self::render_model_selector_field( 'aips_ai_model_image', __( 'Use connector default', 'ai-post-scheduler' ), __( 'Legacy Image Generation Model', 'ai-post-scheduler' ), 'image' );
				},
				'dependencies' => array(
					'field' => 'aips_ai_provider',
					'value' => 'wp_ai_client',
				),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_ai_model_embeddings',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai-models',
				'section'      => 'aips_ai_models_section',
				'label'        => __( 'Legacy Embeddings Model', 'ai-post-scheduler' ),
				'description'  => __( 'Compatibility fallback for embedding requests on the highest-priority connector. Leave blank to use that connector’s configured default.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'render_callback' => static function() {
					return self::render_model_selector_field( 'aips_ai_model_embeddings', __( 'Use connector default', 'ai-post-scheduler' ), __( 'Legacy Embeddings Model', 'ai-post-scheduler' ), 'embeddings' );
				},
				'dependencies' => array(
					'field' => 'aips_ai_provider',
					'value' => 'wp_ai_client',
				),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_refresh_ai_models_action',
				'type'         => null,
				'tab'          => 'settings-ai-models',
				'section'      => 'aips_ai_models_section',
				'label'        => __( 'Refresh Available Models', 'ai-post-scheduler' ),
				'description'  => __( 'Re-query your active WordPress AI Connectors to update the model dropdowns above.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_ACTION,
				'control_options' => array(
					'id'           => 'aips-refresh-ai-models',
					'button_label' => __( 'Refresh Models', 'ai-post-scheduler' ),
					'extra_html'   => '<span class="spinner" style="float:none;margin:0 4px;"></span><span id="aips-refresh-models-result"></span>',
					'parent_key'   => '_action_virtual',
				),
			),
			array(
				'key'          => 'aips_wp_ai_connector_models',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array(),
				'tab'          => 'settings-ai-models',
				'section'      => 'aips_ai_models_section',
				'label'        => __( 'Models by Connector', 'ai-post-scheduler' ),
				'description'  => __( 'Select a model for each task and connector. Custom IDs are supported; blank selections use that connector’s default.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'render_callback' => static function( $definition, $value ) {
					return self::render_connector_model_settings( $value );
				},
				'sanitize_callback' => $sanitize_wp_ai_connector_models,
			),
			array(
				'key'          => 'aips_ai_env_id',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_provider_section',
				'label'        => __( 'AI Environment ID', 'ai-post-scheduler' ),
				'description'  => __( 'Optional environment ID configured in Meow Apps AI Engine. Leave blank to use the default AI Engine environment.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'control_options' => array( 'placeholder' => __( 'Default environment', 'ai-post-scheduler' ) ),
				'dependencies' => array(
					'field' => 'aips_ai_provider',
					'value' => 'meow',
				),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_test_connection_action',
				'type'         => null,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_provider_section',
				'label'        => __( 'Test AI Connection', 'ai-post-scheduler' ),
				'description'  => __( 'Send a lightweight 2-word test prompt using your saved provider settings to verify connectivity and credentials.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_ACTION,
				'control_options' => array(
					'id'           => 'aips-test-connection',
					'button_label' => __( 'Test Connection', 'ai-post-scheduler' ),
					'extra_html'   => '<span class="spinner" style="float:none;margin:0 4px;"></span><span id="aips-connection-result"></span>',
					'parent_key'   => '_action_virtual',
				),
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
				'description'  => __( 'Emergency kill-switch that pauses all schedule-driven and manual "Run Now" AI generation runs without altering your schedules. Re-enabling automatically queues paused batches for resume.', 'ai-post-scheduler' ),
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
				'description'  => __( 'Hard upper cap on max_tokens sent to the AI provider for any single request. Prevents unexpectedly large or costly completions.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'step' => 1, 'unit' => __( 'tokens', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return max( 1, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_max_tokens_title',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 150,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_tokens_section',
				'label'        => __( 'Title Token Budget', 'ai-post-scheduler' ),
				'description'  => __( 'Output token budget allocated when generating a post title (default: 150).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'step' => 1, 'unit' => __( 'tokens', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return max( 1, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_max_tokens_excerpt',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 300,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_tokens_section',
				'label'        => __( 'Excerpt Token Budget', 'ai-post-scheduler' ),
				'description'  => __( 'Output token budget allocated when generating a post excerpt or meta summary (default: 300).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'step' => 1, 'unit' => __( 'tokens', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return max( 1, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_max_tokens_content',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 8000,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_tokens_section',
				'label'        => __( 'Article Content Token Budget', 'ai-post-scheduler' ),
				'description'  => __( 'Base output token allowance for full article content (a 25% buffer is added automatically up to Maximum Token Budget). Reasoning models share this allowance between hidden thinking tokens and visible HTML output.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'step' => 1, 'unit' => __( 'tokens', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return max( 1, absint( $v ) );
				},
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
				'description'  => __( 'Controls writing randomness: 0.0–0.3 is focused and factual, 0.7 is balanced (default), and 0.8–1.0 is more creative.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'control_options' => array( 'min' => 0.0, 'max' => 1.0, 'step' => 0.05 ),
				'sanitize_callback' => static function( $v ) {
					return round( min( 1.0, max( 0.0, (float) $v ) ), 2 );
				},
			),
			array(
				'key'          => 'aips_conversational_generation',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-ai',
				'section'      => 'aips_ai_tokens_section',
				'label'        => __( 'Conversational Multi-Turn Generation', 'ai-post-scheduler' ),
				'description'  => __( 'Keeps the generated article in context and produces title, excerpt, slug, and image prompt in one combined follow-up turn—cutting API calls in half. Automatically falls back to individual turns if parsing fails.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'               => 'aips_conversational_metadata_turn',
				'type'              => AIPS_Setting_Definition::TYPE_BOOL,
				'default'           => true,
				'sanitize_callback' => 'absint',
			),

			// -----------------------------------------------------------------
			// Tab: Embeddings & Indexing ('settings-embeddings')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_embeddings_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_embeddings_section',
				'label'        => __( 'Enable Vector Embeddings', 'ai-post-scheduler' ),
				'description'  => __( 'Master switch for generating and storing vector embeddings. Required for semantic related posts, topic clustering, auto-linking, and duplicate detection.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_embeddings_persistent_cache_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_embeddings_section',
				'label'        => __( 'Persistent Embeddings Cache', 'ai-post-scheduler' ),
				'description'  => __( 'Cache computed embeddings locally so unchanged posts and topics are not re-embedded on subsequent runs.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'dependencies' => array( 'field' => 'aips_embeddings_enabled', 'value' => '1' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_embeddings_provider',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_embeddings_section',
				'label'        => __( 'Embeddings Provider', 'ai-post-scheduler' ),
				'description'  => __( 'Select which AI subsystem produces vector embeddings. Decoupled from your primary content generation provider.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						''             => __( 'Auto-detect (Meow Apps AI Engine preferred)', 'ai-post-scheduler' ),
						'meow'         => __( 'Meow Apps AI Engine', 'ai-post-scheduler' ),
						'wp_ai_client' => __( 'WordPress AI Client (WP AI API)', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_embeddings_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					return in_array( $v, array( '', 'meow', 'wp_ai_client' ), true ) ? $v : '';
				},
			),
			array(
				'key'          => 'aips_embeddings_model',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'text-embedding-3-small',
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_embeddings_section',
				'label'        => __( 'Meow / Non-WP Connector Embeddings Model', 'ai-post-scheduler' ),
				'description'  => __( 'Model used by Meow AI Engine and non-WP connector paths. WordPress AI Client embeddings use Models & Routing, and changing models requires re-indexing existing content.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'dependencies' => array( 'field' => 'aips_embeddings_enabled', 'value' => '1' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_embeddings_env_id',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_embeddings_section',
				'label'        => __( 'Embeddings Environment ID', 'ai-post-scheduler' ),
				'description'  => __( 'Optional Meow Apps AI Engine environment ID for embeddings (e.g. OpenAI, Pinecone, Qdrant, Ollama).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'dependencies' => array( 'field' => 'aips_embeddings_enabled', 'value' => '1' ),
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
					<?php
					return (string) ob_get_clean();
				},
			),
			array(
				'key'          => 'aips_embeddings_dimensions',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 1536,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_embeddings_section',
				'label'        => __( 'Vector Dimensions', 'ai-post-scheduler' ),
				'description'  => __( 'Output vector length produced by your embeddings model (e.g. 1536 for text-embedding-3-small, 3072 for text-embedding-3-large).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 64, 'max' => 8192, 'step' => 1 ),
				'dependencies' => array( 'field' => 'aips_embeddings_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 8192, max( 64, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_embeddings_scope',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'aips_only',
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Indexing Scope', 'ai-post-scheduler' ),
				'description'  => __( 'Choose which site posts are eligible for vector indexing: only AIPS-generated posts, posts published within a date window, or all published posts.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'aips_only'  => __( 'AIPS-Generated Posts Only', 'ai-post-scheduler' ),
						'date_range' => __( 'Posts Within Date Range', 'ai-post-scheduler' ),
						'all'        => __( 'All Published Posts', 'ai-post-scheduler' ),
					),
				),
				'render_callback' => static function( AIPS_Setting_Definition $def, $value ) {
					$renderer = new AIPS_Settings_Form_Renderer();
					return $renderer->render_select( $def, 'all_posts' === $value ? 'all' : $value );
				},
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					if ( 'all_posts' === $v ) {
						$v = 'all';
					}
					return in_array( $v, array( 'aips_only', 'date_range', 'all' ), true ) ? $v : 'aips_only';
				},
			),
			array(
				'key'          => 'aips_embeddings_date_days',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 30,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Date Window (Rolling Days)', 'ai-post-scheduler' ),
				'description'  => __( 'When Indexing Scope is "Posts Within Date Range", index posts published within the last N days (used if Date After is blank).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 3650, 'step' => 1, 'unit' => __( 'days', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_embeddings_scope', 'value' => 'date_range' ),
				'sanitize_callback' => static function( $v ) {
					return min( 3650, max( 1, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_embeddings_date_after',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Index Posts Published After', 'ai-post-scheduler' ),
				'description'  => __( 'Optional fixed cutoff date (YYYY-MM-DD). When set, overrides the rolling Date Window above.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'control_options' => array( 'placeholder' => 'YYYY-MM-DD' ),
				'dependencies' => array( 'field' => 'aips_embeddings_scope', 'value' => 'date_range' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_indexer_post_types',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array( 'post' ),
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Indexed Post Types', 'ai-post-scheduler' ),
				'description'  => __( 'WordPress post types included in the vector embeddings index.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array( 'options' => $public_post_types_options ),
				'sanitize_callback' => $sanitize_post_types,
			),
			array(
				'key'          => 'aips_indexer_scan_entity_scope',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'all',
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Indexer Entity Scope', 'ai-post-scheduler' ),
				'description'  => __( 'Choose whether background indexing scans both posts and author topics, or restricts scanning to one entity type.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'all'    => __( 'Posts & Author Topics', 'ai-post-scheduler' ),
						'posts'  => __( 'Posts Only', 'ai-post-scheduler' ),
						'topics' => __( 'Author Topics Only', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					return in_array( $v, array( 'all', 'posts', 'topics' ), true ) ? $v : 'all';
				},
			),
			array(
				'key'          => 'aips_indexer_similarity_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.65,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Semantic Matching & Clustering Threshold', 'ai-post-scheduler' ),
				'description'  => __( 'Minimum cosine similarity (0.10–1.00, default 0.65) used for semantic search, related post matching, and grouping posts into topic clusters. Higher values return fewer, tighter matches.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'control_options' => array( 'min' => 0.10, 'max' => 1.00, 'step' => 0.05 ),
				'sanitize_callback' => static function( $v ) {
					return round( min( 1.0, max( 0.1, (float) $v ) ), 2 );
				},
			),
			array(
				'key'          => 'aips_indexer_post_cluster_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.65,
				'sanitize_callback' => 'floatval',
			),
			array(
				'key'          => 'aips_auto_index_on_publish',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Auto-Index on Publish', 'ai-post-scheduler' ),
				'description'  => __( 'Automatically generate or refresh vector embeddings whenever an eligible post is published or updated.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_publish_execution_timing',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'queued',
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Publish Indexing Timing', 'ai-post-scheduler' ),
				'description'  => __( 'Queued (recommended) defers embedding generation to background WP-Cron so publishing stays fast; Immediate embeds synchronously during save.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'queued'    => __( 'Queued (Background WP-Cron)', 'ai-post-scheduler' ),
						'immediate' => __( 'Immediate (On Publish)', 'ai-post-scheduler' ),
						'disabled'  => __( 'Disabled', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_auto_index_on_publish', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					return in_array( $v, array( 'queued', 'immediate', 'disabled' ), true ) ? $v : 'queued';
				},
			),
			array(
				'key'          => 'aips_indexer_topics_continuous_sync',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Continuous Topic Sync', 'ai-post-scheduler' ),
				'description'  => __( 'Automatically embed newly generated author topics so semantic deduplication and auto-approval stay up to date.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_topics_execution_timing',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'immediate',
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Topic Sync Timing', 'ai-post-scheduler' ),
				'description'  => __( 'Embed author topics immediately when created or defer them to the background indexing queue.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'immediate' => __( 'Immediate (During Topic Creation)', 'ai-post-scheduler' ),
						'queued'    => __( 'Queued (Background WP-Cron)', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_indexer_topics_continuous_sync', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					return in_array( $v, array( 'immediate', 'queued' ), true ) ? $v : 'immediate';
				},
			),
			array(
				'key'          => 'aips_indexer_batch_size',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 10,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Indexing Batch Size', 'ai-post-scheduler' ),
				'description'  => __( 'Number of posts or topics embedded per background cron tick (1–100, default 10). Lower this if your host has short PHP timeouts.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 100, 'step' => 1, 'unit' => __( 'items', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 100, max( 1, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_indexer_queue_debounce_seconds',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 15,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Queue Debounce Delay', 'ai-post-scheduler' ),
				'description'  => __( 'Seconds to wait after a post update before running the queued indexing job, avoiding redundant API calls during rapid edits.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'max' => 300, 'step' => 1, 'unit' => __( 'seconds', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 300, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_embeddings_rate_limits_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Enforce Embedding Quotas', 'ai-post-scheduler' ),
				'description'  => __( 'Cap how many embedding API calls the indexer can make per day, week, and month to control costs.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_embeddings_daily_limit',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 50,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Daily Embedding Limit', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum embedding requests allowed per 24 hours (0 = unlimited).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'step' => 10 ),
				'dependencies' => array( 'field' => 'aips_embeddings_rate_limits_enabled', 'value' => '1' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_embeddings_weekly_limit',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 200,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Weekly Embedding Limit', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum embedding requests allowed per 7 days (0 = unlimited).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'step' => 25 ),
				'dependencies' => array( 'field' => 'aips_embeddings_rate_limits_enabled', 'value' => '1' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_embeddings_monthly_limit',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 500,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Monthly Embedding Limit', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum embedding requests allowed per 30 days (0 = unlimited).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'step' => 50 ),
				'dependencies' => array( 'field' => 'aips_embeddings_rate_limits_enabled', 'value' => '1' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_quota_pause_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Auto-Pause on Quota Exhaustion', 'ai-post-scheduler' ),
				'description'  => __( 'Automatically pause the indexing queue when a daily, weekly, or monthly quota is reached and resume once the window resets.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'dependencies' => array( 'field' => 'aips_embeddings_rate_limits_enabled', 'value' => '1' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_consecutive_error_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 2,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Indexer Error Pause Threshold', 'ai-post-scheduler' ),
				'description'  => __( 'Number of consecutive embedding failures before the indexer pauses itself for the cooldown duration below (1–10).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 10, 'step' => 1, 'unit' => __( 'errors', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 10, max( 1, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_indexer_error_pause_duration',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 30,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Indexer Error Pause Duration', 'ai-post-scheduler' ),
				'description'  => __( 'How long the indexing queue stays paused after hitting the consecutive error threshold.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_DURATION,
				'control_options' => array(
					'min'          => 1,
					'max'          => 365,
					'step'         => 1,
					'unit_key'     => 'aips_indexer_error_pause_unit',
					'unit_default' => 'minutes',
					'unit_options' => array(
						'minutes' => __( 'Minutes', 'ai-post-scheduler' ),
						'hours'   => __( 'Hours', 'ai-post-scheduler' ),
						'days'    => __( 'Days', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $v ) {
					return max( 1, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_indexer_error_pause_unit',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'minutes',
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Indexer Error Pause Unit', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'visual_parent' => 'aips_indexer_error_pause_duration',
					'options'       => array(
						'minutes' => __( 'Minutes', 'ai-post-scheduler' ),
						'hours'   => __( 'Hours', 'ai-post-scheduler' ),
						'days'    => __( 'Days', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					return in_array( $v, array( 'minutes', 'hours', 'days' ), true ) ? $v : 'minutes';
				},
			),
			array(
				'key'          => 'aips_indexer_queue_notifications_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Indexer Queue Notifications', 'ai-post-scheduler' ),
				'description'  => __( 'Emit admin notifications when the indexing queue pauses due to quota limits or repeated errors.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_indexer_verbose_history',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_scope_section',
				'label'        => __( 'Verbose Indexing History', 'ai-post-scheduler' ),
				'description'  => __( 'Record detailed per-item entries in AIPS History for every indexing batch. Useful for debugging, but creates more history rows.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),

			// Related Posts Engine
			array(
				'key'          => 'aips_related_posts_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Enable Related Posts', 'ai-post-scheduler' ),
				'description'  => __( 'Enable the semantic Related Posts shortcode, Gutenberg block, and optional automatic content append.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_related_posts_auto_append',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Auto-Append to Post Content', 'ai-post-scheduler' ),
				'description'  => __( 'Automatically render the Related Articles block at the bottom of single posts without needing a shortcode.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'dependencies' => array( 'field' => 'aips_related_posts_enabled', 'value' => '1' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_related_posts_count',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 4,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Related Posts Count', 'ai-post-scheduler' ),
				'description'  => __( 'Default number of related articles displayed (1–12, default 4). Can be overridden per shortcode.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 12, 'step' => 1 ),
				'dependencies' => array( 'field' => 'aips_related_posts_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 12, max( 1, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_related_posts_heading',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'Related Articles',
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Related Posts Heading', 'ai-post-scheduler' ),
				'description'  => __( 'Heading displayed above the related posts list on the frontend.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'dependencies' => array( 'field' => 'aips_related_posts_enabled', 'value' => '1' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_related_posts_layout',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'grid',
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Related Posts Layout', 'ai-post-scheduler' ),
				'description'  => __( 'Visual presentation style for frontend related post recommendations.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'grid' => __( 'Card Grid', 'ai-post-scheduler' ),
						'list' => __( 'Vertical List', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_related_posts_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					return in_array( $v, array( 'grid', 'list' ), true ) ? $v : 'grid';
				},
			),
			array(
				'key'          => 'aips_related_posts_show_thumbnails',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Show Featured Thumbnails', 'ai-post-scheduler' ),
				'description'  => __( 'Include each related article\'s featured image when available.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'dependencies' => array( 'field' => 'aips_related_posts_enabled', 'value' => '1' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_related_posts_show_excerpts',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Show Excerpts', 'ai-post-scheduler' ),
				'description'  => __( 'Display a short excerpt beneath each related article title.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'dependencies' => array( 'field' => 'aips_related_posts_enabled', 'value' => '1' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_related_posts_shortcode',
				'type'         => null,
				'tab'          => 'settings-embeddings',
				'section'      => 'aips_ai_related_posts_section',
				'label'        => __( 'Shortcode & Block Integration', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_ACTION,
				'dependencies' => array( 'field' => 'aips_related_posts_enabled', 'value' => '1' ),
				'render_callback' => function() {
					ob_start();
					?>
					<div class="aips-shortcode-preview-card">
						<div class="aips-shortcode-code-wrap">
							<code class="aips-shortcode-display" id="aips-related-posts-shortcode">[aips_related_posts]</code>
							<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary" id="aips-copy-shortcode-btn" data-clipboard-text="[aips_related_posts]" title="<?php esc_attr_e( 'Copy shortcode to clipboard', 'ai-post-scheduler' ); ?>">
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
				'description'  => __( 'Show inline "Ask AI" helper buttons inside AIPS admin forms to draft personas, prompts, and strategy fields.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_ai_assistance_contexts',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array( 'authors', 'templates', 'sources', 'content_strategy' ),
				'tab'          => 'settings-ai-assistance',
				'section'      => 'aips_ai_assistance_section',
				'label'        => __( 'Enabled Admin Screens', 'ai-post-scheduler' ),
				'description'  => __( 'Choose which AIPS admin screens display AI Assistance suggestion buttons.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array(
					'options' => array(
						'authors'          => __( 'Authors & Personas', 'ai-post-scheduler' ),
						'templates'        => __( 'Post Templates', 'ai-post-scheduler' ),
						'sources'          => __( 'Content Sources', 'ai-post-scheduler' ),
						'content_strategy' => __( 'Site Content Strategy', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_ai_assistance_enabled', 'value' => '1' ),
				'sanitize_callback' => array( 'AIPS_Settings', 'sanitize_ai_assistance_contexts' ),
			),
			array(
				'key'          => 'aips_ai_assistance_response_length',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'standard',
				'tab'          => 'settings-ai-assistance',
				'section'      => 'aips_ai_assistance_section',
				'label'        => __( 'Suggestion Detail Level', 'ai-post-scheduler' ),
				'description'  => __( 'Controls how brief or thorough AI Assistance suggestions are when drafting form fields.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'concise'  => __( 'Concise (Short & Direct)', 'ai-post-scheduler' ),
						'standard' => __( 'Standard (Balanced)', 'ai-post-scheduler' ),
						'detailed' => __( 'Detailed (Comprehensive)', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_ai_assistance_enabled', 'value' => '1' ),
				'sanitize_callback' => array( 'AIPS_Settings', 'sanitize_ai_assistance_response_length' ),
			),
			array(
				'key'          => 'aips_ai_assistance_guidance',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-ai-assistance',
				'section'      => 'aips_ai_assistance_section',
				'label'        => __( 'Global Assistant Instructions', 'ai-post-scheduler' ),
				'description'  => __( 'Optional custom rules appended to every AI Assistance prompt (e.g. tone preferences, formatting constraints, or terminology to avoid).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXTAREA,
				'dependencies' => array( 'field' => 'aips_ai_assistance_enabled', 'value' => '1' ),
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			array(
				'key'          => 'aips_ai_assistance_overwrite_mode',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'preview',
				'tab'          => 'settings-ai-assistance',
				'section'      => 'aips_ai_assistance_section',
				'label'        => __( 'Field Apply Behavior', 'ai-post-scheduler' ),
				'description'  => __( 'Preview lets you inspect and confirm suggestions before replacing existing text; Replace writes suggestions directly into the field.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'preview' => __( 'Show Preview Before Applying (Recommended)', 'ai-post-scheduler' ),
						'replace' => __( 'Replace Field Automatically', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_ai_assistance_enabled', 'value' => '1' ),
				'sanitize_callback' => array( 'AIPS_Settings', 'sanitize_ai_assistance_overwrite_mode' ),
			),
			array(
				'key'          => 'aips_ai_assistance_retention_days',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 30,
				'tab'          => 'settings-ai-assistance',
				'section'      => 'aips_ai_assistance_section',
				'label'        => __( 'Suggestion History Retention', 'ai-post-scheduler' ),
				'description'  => __( 'How long past AI Assistance suggestion logs are kept before automatic cleanup.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'0'   => __( 'Do Not Retain (0 Days)', 'ai-post-scheduler' ),
						'7'   => __( '7 Days', 'ai-post-scheduler' ),
						'30'  => __( '30 Days (Default)', 'ai-post-scheduler' ),
						'90'  => __( '90 Days', 'ai-post-scheduler' ),
						'365' => __( '365 Days', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_ai_assistance_enabled', 'value' => '1' ),
				'sanitize_callback' => array( 'AIPS_Settings', 'sanitize_ai_assistance_retention_days' ),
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
				'description'  => __( 'Track internal and external links across your site to power the Link Report, orphan detection, and anchor text suggestions.', 'ai-post-scheduler' ),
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
				'description'  => __( 'WordPress post types scanned when building and refreshing the internal link graph.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array( 'options' => $public_post_types_options ),
				'dependencies' => array( 'field' => 'aips_link_index_enabled', 'value' => '1' ),
				'sanitize_callback' => $sanitize_post_types,
			),
			array(
				'key'          => 'aips_link_index_batch_size',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 50,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_index_section',
				'label'        => __( 'Index Batch Size', 'ai-post-scheduler' ),
				'description'  => __( 'Number of posts scanned per background rebuild batch (10–500, default 50).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 10, 'max' => 500, 'step' => 10, 'unit' => __( 'posts', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_link_index_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 500, max( 10, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_link_index_batch_delay',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 20,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_index_section',
				'label'        => __( 'Batch Delay', 'ai-post-scheduler' ),
				'description'  => __( 'Pause in seconds between link index rebuild batches to avoid database spikes on shared hosting (0–600, default 20).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'max' => 600, 'step' => 5, 'unit' => __( 'seconds', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_link_index_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 600, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_link_rules_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_rules_section',
				'label'        => __( 'Enable Keyword Link Rules', 'ai-post-scheduler' ),
				'description'  => __( 'Automatically apply your configured keyword-to-URL internal link rules when generating or publishing posts.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_link_rules_max_per_post',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_rules_section',
				'label'        => __( 'Max Rule Links per Post', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum number of keyword rule links inserted into a single post (1–20, default 3).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 20, 'step' => 1, 'unit' => __( 'links', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_link_rules_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 20, max( 1, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_redirect_provider',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'auto',
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_rules_section',
				'label'        => __( 'Redirect Provider', 'ai-post-scheduler' ),
				'description'  => __( 'Where AIPS creates 301 redirects when fixing broken links or consolidating duplicate posts. Auto detects installed SEO/redirect plugins.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'auto'        => __( 'Auto-detect (Recommended)', 'ai-post-scheduler' ),
						'aips'        => __( 'AIPS Built-in Redirects', 'ai-post-scheduler' ),
						'redirection' => __( 'Redirection Plugin', 'ai-post-scheduler' ),
						'yoast'       => __( 'Yoast SEO Premium', 'ai-post-scheduler' ),
						'rankmath'    => __( 'Rank Math SEO', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					return in_array( $v, array( 'auto', 'aips', 'redirection', 'yoast', 'rankmath' ), true ) ? $v : 'auto';
				},
			),
			array(
				'key'          => 'aips_publish_linking_mode',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'review',
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_rules_section',
				'label'        => __( 'Publish-Time Linking Mode', 'ai-post-scheduler' ),
				'description'  => __( 'Controls whether internal links suggested for newly generated posts are queued for manual review, applied automatically, or skipped.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'review' => __( 'Queue for Manual Review (Recommended)', 'ai-post-scheduler' ),
						'apply'  => __( 'Apply Automatically on Publish', 'ai-post-scheduler' ),
						'off'    => __( 'Off (Do Not Run on Publish)', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					return in_array( $v, array( 'off', 'review', 'apply' ), true ) ? $v : 'review';
				},
			),
			array(
				'key'          => 'aips_publish_linking_outbound',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_rules_section',
				'label'        => __( 'Suggest Outbound Links on Publish', 'ai-post-scheduler' ),
				'description'  => __( 'When a post is published, also scan it for outbound links pointing to relevant existing posts on your site.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'dependencies' => array( 'field' => 'aips_publish_linking_mode', 'value' => 'review,apply' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_link_click_tracking_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_clicks_section',
				'label'        => __( 'Track Internal Link Clicks', 'ai-post-scheduler' ),
				'description'  => __( 'Record lightweight click counts on AIPS-managed internal links to measure which links readers actually engage with.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_link_click_retention_days',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 365,
				'tab'          => 'settings-linking',
				'section'      => 'aips_link_clicks_section',
				'label'        => __( 'Click Data Retention', 'ai-post-scheduler' ),
				'description'  => __( 'Days to keep recorded link click analytics before automatic cleanup (30–730 days, default 365).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 30, 'max' => 730, 'step' => 1, 'unit' => __( 'days', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_link_click_tracking_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 730, max( 30, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_silo_guide_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-linking',
				'section'      => 'aips_silo_section',
				'label'        => __( 'Enable Silo Guides', 'ai-post-scheduler' ),
				'description'  => __( 'Automatically insert an "In this guide" list of spoke articles into pillar posts belonging to a topic silo.', 'ai-post-scheduler' ),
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
				'description'  => __( 'Where inside a pillar post the spoke article guide list is inserted.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'end'                   => __( 'End of Post', 'ai-post-scheduler' ),
						'after_first_paragraph' => __( 'After First Paragraph', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_silo_guide_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return 'after_first_paragraph' === $v ? 'after_first_paragraph' : 'end';
				},
			),
			array(
				'key'          => 'aips_silo_guide_max',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 10,
				'tab'          => 'settings-linking',
				'section'      => 'aips_silo_section',
				'label'        => __( 'Max Spoke Articles Shown', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum number of spoke articles listed inside a silo guide box (1–50, default 10).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 50, 'step' => 1, 'unit' => __( 'articles', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_silo_guide_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 50, max( 1, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_silo_guide_style',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'aips',
				'tab'          => 'settings-linking',
				'section'      => 'aips_silo_section',
				'label'        => __( 'Silo Guide Styling', 'ai-post-scheduler' ),
				'description'  => __( 'Use AIPS\'s built-in card styling or inherit plain markup from your active WordPress theme.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'aips'  => __( 'AIPS Styled Box (Default)', 'ai-post-scheduler' ),
						'theme' => __( 'Inherit Theme Styling (Minimal Markup)', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_silo_guide_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return 'theme' === $v ? 'theme' : 'aips';
				},
			),
			array(
				'key'          => 'aips_silo_guide_heading',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-linking',
				'section'      => 'aips_silo_section',
				'label'        => __( 'Silo Guide Heading', 'ai-post-scheduler' ),
				'description'  => __( 'Optional custom heading displayed above the silo guide list (leave blank for the default "In this guide").', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'control_options' => array( 'placeholder' => __( 'In this guide', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_silo_guide_enabled', 'value' => '1' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_autolink_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Enable Contextual Auto-Linking', 'ai-post-scheduler' ),
				'description'  => __( 'Allow AIPS to automatically insert high-confidence contextual internal links into post content based on semantic similarity.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_autolink_auto_apply_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.85,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Auto-Apply Confidence Threshold', 'ai-post-scheduler' ),
				'description'  => __( 'Minimum similarity score (0.50–1.00, default 0.85) required to insert an internal link automatically without manual approval.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'control_options' => array( 'min' => 0.50, 'max' => 1.00, 'step' => 0.05 ),
				'dependencies' => array( 'field' => 'aips_autolink_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return is_numeric( $v ) ? round( min( 1.0, max( 0.5, (float) $v ) ), 2 ) : 0.85;
				},
			),
			array(
				'key'          => 'aips_autolink_review_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.70,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Manual Review Suggestion Threshold', 'ai-post-scheduler' ),
				'description'  => __( 'Minimum similarity score (0.50–1.00, default 0.70) to surface a link suggestion for human review when it falls below the Auto-Apply threshold.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'control_options' => array( 'min' => 0.50, 'max' => 1.00, 'step' => 0.05 ),
				'dependencies' => array( 'field' => 'aips_autolink_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return is_numeric( $v ) ? round( min( 1.0, max( 0.5, (float) $v ) ), 2 ) : 0.70;
				},
			),
			array(
				'key'          => 'aips_autolink_max_links_per_post',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Max Auto-Links Added per Post', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum number of new contextual links the auto-linker may add to any single post (1–100, default 3).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 100, 'step' => 1, 'unit' => __( 'links', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_autolink_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 100, max( 1, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_autolink_max_total_internal_per_post',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 15,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Max Total Internal Links per Post', 'ai-post-scheduler' ),
				'description'  => __( 'Hard cap on combined existing + auto-inserted internal links per post (1–100, default 15) to avoid over-optimization.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 100, 'step' => 1, 'unit' => __( 'links', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_autolink_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 100, max( 1, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_autolink_max_inbound_per_target',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 5,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Max Auto-Links per Target Post', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum inbound links the auto-linker will point to the same target post across a run (1–100, default 5).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 100, 'step' => 1, 'unit' => __( 'links', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_autolink_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 100, max( 1, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_autolink_skip_first_paragraph',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Skip First Paragraph', 'ai-post-scheduler' ),
				'description'  => __( 'Keep article introductions clean by avoiding auto-inserted links in the opening paragraph.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'dependencies' => array( 'field' => 'aips_autolink_enabled', 'value' => '1' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_autolink_rel',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Link rel Attribute', 'ai-post-scheduler' ),
				'description'  => __( 'Optional rel attribute added to auto-inserted links. Leave on None (Standard) for normal SEO-passing internal links.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						''          => __( 'None (Standard Internal Link)', 'ai-post-scheduler' ),
						'nofollow'  => 'nofollow',
						'sponsored' => 'sponsored',
						'ugc'       => 'ugc',
					),
				),
				'dependencies' => array( 'field' => 'aips_autolink_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					return in_array( $v, array( 'nofollow', 'sponsored', 'ugc' ), true ) ? $v : '';
				},
			),
			array(
				'key'          => 'aips_autolink_target_blank',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-linking',
				'section'      => 'aips_ai_autolink_section',
				'label'        => __( 'Open Auto-Links in New Tab', 'ai-post-scheduler' ),
				'description'  => __( 'Add target="_blank" to auto-inserted internal links. Disabled by default for standard in-site navigation.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'dependencies' => array( 'field' => 'aips_autolink_enabled', 'value' => '1' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_gsc',
				'type'         => null,
				'tab'          => 'settings-api-keys',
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
				'key'               => 'aips_gsc_service_account',
				'type'              => AIPS_Setting_Definition::TYPE_STRING,
				'default'           => '',
				'tab'               => 'settings-api-keys',
				'section'           => 'aips_gsc_section',
				'label'             => __( 'GSC Service Account JSON', 'ai-post-scheduler' ),
				'control_type'      => AIPS_Setting_Definition::CONTROL_TEXTAREA,
				'control_options'   => array( 'visual_parent' => 'aips_gsc' ),
				'sanitize_callback' => array( 'AIPS_GSC_Client', 'sanitize_credentials' ),
			),
			array(
				'key'               => 'aips_gsc_property',
				'type'              => AIPS_Setting_Definition::TYPE_STRING,
				'default'           => '',
				'tab'               => 'settings-api-keys',
				'section'           => 'aips_gsc_section',
				'label'             => __( 'GSC Property URL', 'ai-post-scheduler' ),
				'control_type'      => AIPS_Setting_Definition::CONTROL_TEXT,
				'control_options'   => array( 'visual_parent' => 'aips_gsc' ),
				'sanitize_callback' => array( 'AIPS_GSC_Client', 'sanitize_property' ),
			),
			array(
				'key'               => 'aips_gsc_anchor_enabled',
				'type'              => AIPS_Setting_Definition::TYPE_BOOL,
				'default'           => true,
				'tab'               => 'settings-api-keys',
				'section'           => 'aips_gsc_section',
				'label'             => __( 'Optimize Anchors via GSC', 'ai-post-scheduler' ),
				'control_type'      => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'control_options'   => array( 'visual_parent' => 'aips_gsc' ),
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
				'description'  => __( 'Automatically prepend or append the configured affiliate disclosure notice to monetized posts.', 'ai-post-scheduler' ),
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
				'description'  => __( 'Where the FTC affiliate disclosure notice is displayed inside monetized articles.', 'ai-post-scheduler' ),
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
				'description'  => __( 'Text displayed inside the automated affiliate disclosure banner. Basic post HTML is allowed.', 'ai-post-scheduler' ),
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
			// Tab: Topics & Deduplication ('settings-feedback')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_deduplication_mode',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'warn',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Pre-Generation Gatekeeper Mode', 'ai-post-scheduler' ),
				'description'  => __( 'What happens when a planned post exceeds the Pre-Generation Duplicate Guard Threshold: Warn logs a notice and still generates, while Block skips generation to avoid cannibalization.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'warn'  => __( 'Warn Only (Log Warning & Continue)', 'ai-post-scheduler' ),
						'block' => __( 'Block Generation (Prevent Duplicate Post)', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					return in_array( $v, array( 'warn', 'block' ), true ) ? $v : 'warn';
				},
			),
			array(
				'key'          => 'aips_subject_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Check automatic subjects for duplicates', 'ai-post-scheduler' ),
				'description'  => __( 'When enabled, automatically generated post subjects are checked against recent subjects before writing to reduce repetition.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => static function( $v ) {
					return ( '1' === $v || 1 === $v || true === $v || 'true' === $v ) ? '1' : '0';
				},
			),
			array(
				'key'          => 'aips_subject_window',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 30,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Recent subjects to check (1–500)', 'ai-post-scheduler' ),
				'description'  => __( 'Number of most recent generated subjects to compare against when checking for duplicates (1–500, default: 30).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 500, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return min( 500, max( 1, (int) $v ) );
				},
			),
			array(
				'key'          => 'aips_subject_attempts',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Subject attempts (1–10)', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum number of attempts to generate a non-duplicate subject before applying the fallback action (1–10, default: 3).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 10, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return min( 10, max( 1, (int) $v ) );
				},
			),
			array(
				'key'          => 'aips_subject_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 0,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Subject similarity percent (0 uses duplicate threshold)', 'ai-post-scheduler' ),
				'description'  => __( 'Similarity percentage (1–100) at which an automatic subject is treated as a duplicate. Set to 0 to inherit the Pre-Generation Duplicate Guard Threshold.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'max' => 100, 'step' => 1 ),
				'sanitize_callback' => static function( $v ) {
					return min( 100, max( 0, (int) $v ) );
				},
			),
			array(
				'key'          => 'aips_subject_fallback',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'skip',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Repeated subject fallback', 'ai-post-scheduler' ),
				'description'  => __( 'Action to take when all subject generation attempts still match a recent subject: skip the post, save it as a draft, or proceed with the least similar subject.', 'ai-post-scheduler' ),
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
				'label'        => __( 'Pre-Generation Duplicate Guard Threshold', 'ai-post-scheduler' ),
				'description'  => __( 'Cosine similarity score (0.50–0.99, default 0.85) at which a planned article is flagged as too close to an existing published post before generation starts.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'control_options' => array( 'min' => 0.50, 'max' => 0.99, 'step' => 0.01 ),
				'sanitize_callback' => static function( $v ) {
					return round( min( 0.99, max( 0.50, (float) $v ) ), 2 );
				},
			),
			array(
				'key'          => 'aips_generation_inject_related_context',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Inject Related Site Context into Prompts', 'ai-post-scheduler' ),
				'description'  => __( 'Include summaries of your most relevant existing posts inside generation prompts so new articles take a fresh angle instead of repeating old coverage.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_duplicate_review_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.88,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Published Content Cannibalization Threshold', 'ai-post-scheduler' ),
				'description'  => __( 'Cosine similarity score (0.70–0.99, default 0.88) used by the Cannibalization Shield scanner to flag already-published posts as near-duplicates for review or consolidation.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'control_options' => array( 'min' => 0.70, 'max' => 0.99, 'step' => 0.01 ),
				'sanitize_callback' => static function( $v ) {
					$v = ( '' === $v || null === $v ) ? 0.88 : (float) $v;
					return round( max( 0.70, min( 0.99, $v ) ), 2 );
				},
			),
			array(
				'key'          => 'aips_duplicate_scan_schedule',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'off',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Automated Cannibalization Scan Schedule', 'ai-post-scheduler' ),
				'description'  => __( 'How often AIPS runs a background scan for duplicate/cannibalizing published posts.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'off'    => __( 'Off (Manual Scans Only)', 'ai-post-scheduler' ),
						'daily'  => __( 'Daily', 'ai-post-scheduler' ),
						'weekly' => __( 'Weekly', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					return in_array( $v, array( 'off', 'daily', 'weekly' ), true ) ? $v : 'off';
				},
			),
			array(
				'key'          => 'aips_duplicate_keep_strategy',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'balanced',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Canonical Keep Strategy', 'ai-post-scheduler' ),
				'description'  => __( 'Heuristic used to recommend which article to keep as the primary canonical post when consolidating a duplicate group.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => function() {
						if ( class_exists( 'AIPS_Duplicate_Group_Service' ) && method_exists( 'AIPS_Duplicate_Group_Service', 'get_keep_strategies' ) ) {
							return AIPS_Duplicate_Group_Service::get_keep_strategies();
						}
						return array(
							'balanced' => __( 'Balanced (Links, Length & Recency)', 'ai-post-scheduler' ),
							'oldest'   => __( 'Oldest Post', 'ai-post-scheduler' ),
							'newest'   => __( 'Newest Post', 'ai-post-scheduler' ),
							'longest'  => __( 'Longest Word Count', 'ai-post-scheduler' ),
						);
					},
				),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					if ( class_exists( 'AIPS_Duplicate_Group_Service' ) && method_exists( 'AIPS_Duplicate_Group_Service', 'get_keep_strategies' ) ) {
						return array_key_exists( $v, AIPS_Duplicate_Group_Service::get_keep_strategies() ) ? $v : 'balanced';
					}
					return $v ?: 'balanced';
				},
			),
			array(
				'key'          => 'aips_duplicate_default_merge_mode',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'revision',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Default Consolidation Merge Action', 'ai-post-scheduler' ),
				'description'  => __( 'Default merge mode pre-selected when consolidating duplicate posts: create a safe draft revision, AI-rewrite into the canonical post, or redirect only.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'revision' => __( 'Merge as Reviewable Revision (Safest)', 'ai-post-scheduler' ),
						'rewrite'  => __( 'AI-Assisted Full Rewrite', 'ai-post-scheduler' ),
						'none'     => __( 'Redirect Only (No Content Merge)', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					return in_array( $v, array( 'none', 'revision', 'rewrite' ), true ) ? $v : 'revision';
				},
			),
			array(
				'key'          => 'aips_duplicate_exclude_pillars',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Protect Pillar Articles', 'ai-post-scheduler' ),
				'description'  => __( 'Prevent designated topic silo pillar articles from being recommended for archival or deletion during duplicate consolidation.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_duplicate_protect_inbound_links',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 10,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Protect High-Link Posts Threshold', 'ai-post-scheduler' ),
				'description'  => __( 'Posts with at least this many inbound internal links are protected from automatic removal suggestions (0–1000, 0 disables).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'max' => 1000, 'step' => 1, 'unit' => __( 'inbound links', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 1000, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_duplicate_excluded_post_types',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array(),
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Excluded Post Types', 'ai-post-scheduler' ),
				'description'  => __( 'Post types ignored by duplicate scanning and consolidation.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array( 'options' => $public_post_types_options ),
				'sanitize_callback' => static function( $value ) {
					if ( ! is_array( $value ) ) {
						return array();
					}
					$valid = function_exists( 'get_post_types' ) ? array_keys( get_post_types( array( 'public' => true ) ) ) : array();
					$clean = array_filter( array_map( 'sanitize_key', $value ) );
					return ! empty( $valid ) ? array_values( array_intersect( $clean, $valid ) ) : array_values( array_unique( $clean ) );
				},
			),
			array(
				'key'          => 'aips_duplicate_excluded_categories',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array(),
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Excluded Categories', 'ai-post-scheduler' ),
				'description'  => __( 'Posts in these categories are skipped during duplicate detection.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array(
					'options' => function() {
						$choices = array();
						if ( function_exists( 'get_categories' ) ) {
							foreach ( get_categories( array( 'hide_empty' => false ) ) as $cat ) {
								$choices[ (int) $cat->term_id ] = $cat->name;
							}
						}
						return $choices;
					},
				),
				'sanitize_callback' => static function( $value ) {
					return array_values( array_unique( array_filter( array_map( 'absint', (array) $value ) ) ) );
				},
			),
			array(
				'key'          => 'aips_duplicate_excluded_post_ids',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Excluded Post IDs', 'ai-post-scheduler' ),
				'description'  => __( 'Comma-separated list of specific post IDs to permanently exclude from duplicate scans (e.g. 42, 108, 215).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'control_options' => array( 'placeholder' => 'e.g. 42, 108, 215' ),
				'sanitize_callback' => static function( $value ) {
					$ids = array_unique( array_filter( array_map( 'absint', preg_split( '/[^0-9]+/', (string) $value ) ) ) );
					return implode( ', ', $ids );
				},
			),
			array(
				'key'          => 'aips_duplicate_review_max_group_size',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 5,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Max Duplicate Group Size', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum number of posts grouped together into one duplicate cluster for review (2–10, default 5).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 2, 'max' => 10, 'step' => 1, 'unit' => __( 'posts', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 10, max( 2, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_duplicate_review_max_pairs',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 1000,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Max Evaluated Pairs per Scan', 'ai-post-scheduler' ),
				'description'  => __( 'Upper cap on post pairs compared in a single duplicate scan to keep execution fast (100–5000, default 1000).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 100, 'max' => 5000, 'step' => 100 ),
				'sanitize_callback' => static function( $v ) {
					return min( 5000, max( 100, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_cluster_detection_max_posts',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 250,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Max Posts for Cluster Detection', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum number of indexed posts analyzed per cluster detection pass (50–5000, default 250).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 50, 'max' => 5000, 'step' => 50, 'unit' => __( 'posts', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 5000, max( 50, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_cluster_detection_time_budget',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 8,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Cluster Detection Time Budget', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum seconds spent computing post clusters in a single request before returning partial results (2–25s, default 8s).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 2, 'max' => 25, 'step' => 1, 'unit' => __( 'seconds', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 25, max( 2, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_cluster_default_min_size',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Minimum Cluster Size', 'ai-post-scheduler' ),
				'description'  => __( 'Minimum number of semantically related posts required to form a topic cluster (2–50, default 3).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 2, 'max' => 50, 'step' => 1, 'unit' => __( 'posts', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 50, max( 2, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_cluster_tightness',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'balanced',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Cluster Tightness', 'ai-post-scheduler' ),
				'description'  => __( 'Controls how closely posts must match to join a topic cluster: Loose creates broader hubs, Strict creates tightly focused sub-topics.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'loose'    => __( 'Loose (Broader Topic Hubs)', 'ai-post-scheduler' ),
						'balanced' => __( 'Balanced (Recommended)', 'ai-post-scheduler' ),
						'strict'   => __( 'Strict (Tightly Focused Clusters)', 'ai-post-scheduler' ),
					),
				),
				'sanitize_callback' => static function( $v ) {
					$v = sanitize_key( (string) $v );
					return in_array( $v, array( 'loose', 'balanced', 'strict' ), true ) ? $v : 'balanced';
				},
			),
			array(
				'key'          => 'aips_pillar_spoke_similarity',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.75,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Pillar-Spoke Minimum Similarity', 'ai-post-scheduler' ),
				'description'  => __( 'Minimum semantic similarity (0.30–1.00, default 0.75) required to recommend linking a spoke article to a pillar page.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'control_options' => array( 'min' => 0.30, 'max' => 1.00, 'step' => 0.05 ),
				'sanitize_callback' => static function( $v ) {
					$v = ( '' === $v || null === $v ) ? 0.75 : (float) $v;
					return round( max( 0.30, min( 1.0, $v ) ), 2 );
				},
			),
			array(
				'key'          => 'aips_audit_result_limit',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 50,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_ai_deduplication_section',
				'label'        => __( 'Content Audit Result Limit', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum number of rows returned per section in Content Auditor reports (10–500, default 50).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 10, 'max' => 500, 'step' => 10, 'unit' => __( 'results', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 500, max( 10, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_author_topic_auto_approval_mode',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'manual',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_authors_section',
				'label'        => __( 'Topic Auto-Approval Mode', 'ai-post-scheduler' ),
				'description'  => __( 'Global default approval workflow for authors set to "Use Global Settings". Authors with a custom policy are unaffected.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'sanitize_callback' => static function( $v ) {
					return class_exists( 'AIPS_Author_Topic_Approval_Policy' ) ? AIPS_Author_Topic_Approval_Policy::normalize_mode( $v ) : sanitize_key( (string) $v );
				},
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
				'description'  => __( 'Topics must score at or above this value (1–100, default 70) to be automatically approved in Quality Score mode.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 100, 'step' => 1, 'unit' => '/ 100' ),
				'dependencies' => array( 'field' => 'aips_author_topic_auto_approval_mode', 'value' => 'score' ),
				'sanitize_callback' => static function( $v ) {
					return max( 1, min( 100, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_author_topic_auto_approval_min_relevance',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 65,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_authors_section',
				'label'        => __( 'Minimum Author Niche Relevance', 'ai-post-scheduler' ),
				'description'  => __( 'Minimum semantic relevance percentage (1–100%, default 65%) to the author\'s niche required in Semantic Gate mode.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 100, 'step' => 1, 'unit' => '%' ),
				'dependencies' => array( 'field' => 'aips_author_topic_auto_approval_mode', 'value' => 'similarity' ),
				'sanitize_callback' => static function( $v ) {
					return max( 1, min( 100, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_author_topic_auto_approval_max_similarity',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.85,
				'sanitize_callback' => 'floatval',
			),
			array(
				'key'          => 'aips_author_topic_auto_approval_fallback',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'smart_split',
				'tab'          => 'settings-feedback',
				'section'      => 'aips_authors_section',
				'label'        => __( 'When a Topic Fails Auto-Approval', 'ai-post-scheduler' ),
				'description'  => __( 'Action taken when a topic does not pass the Quality Score or Semantic Gate criteria.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'smart_split' => __( 'Smart Split (Reject Duplicates, Hold Borderline in Pending)', 'ai-post-scheduler' ),
						'pending'     => __( 'Hold in Pending for Manual Review', 'ai-post-scheduler' ),
						'rejected'    => __( 'Automatically Reject', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_author_topic_auto_approval_mode', 'value' => 'score,similarity' ),
				'sanitize_callback' => static function( $v ) {
					return class_exists( 'AIPS_Author_Topic_Approval_Policy' ) ? AIPS_Author_Topic_Approval_Policy::normalize_fallback( $v ) : sanitize_key( (string) $v );
				},
			),
			array(
				'key'          => 'aips_topic_similarity_threshold',
				'type'         => AIPS_Setting_Definition::TYPE_FLOAT,
				'default'      => 0.85,
				'tab'          => 'settings-feedback',
				'section'      => 'aips_feedback_section',
				'label'        => __( 'Topic Duplicate Similarity Threshold', 'ai-post-scheduler' ),
				'description'  => __( 'Maximum cosine similarity (0.10–1.00, default 0.85) allowed before a newly generated topic is treated as a duplicate in topic queues and the auto-approval semantic gate.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SLIDER,
				'control_options' => array( 'min' => 0.10, 'max' => 1.00, 'step' => 0.05 ),
				'sanitize_callback' => static function( $value ) {
					if ( ! is_numeric( $value ) ) {
						return 0.85;
					}
					return round( min( 1.0, max( 0.1, (float) $value ) ), 2 );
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
				'description'  => __( 'Comma-separated recipient email addresses for AIPS alerts (e.g. editor@example.com, ops@example.com). Leave blank to use the WordPress admin email.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'control_options' => array( 'placeholder' => __( 'admin@example.com, editor@example.com', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $value ) {
					$emails    = preg_split( '/\s*,\s*/', (string) $value );
					$emails    = is_array( $emails ) ? $emails : array();
					$sanitized = array();
					foreach ( $emails as $email ) {
						$email = sanitize_email( $email );
						if ( ! empty( $email ) && is_email( $email ) ) {
							$sanitized[] = $email;
						}
					}
					return implode( ', ', array_values( array_unique( $sanitized ) ) );
				},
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
					$preferences   = is_array( $value ) ? $value : array();
					$allowed_modes = class_exists( 'AIPS_Notifications' )
						? array_keys( AIPS_Notifications::get_channel_mode_options() )
						: array( 'both', 'email', 'db', 'off' );
					$registry      = class_exists( 'AIPS_Notifications' )
						? AIPS_Notifications::get_notification_type_registry()
						: array();
					$sanitized     = array();

					foreach ( $registry as $type => $meta ) {
						$fallback_mode = isset( $meta['default_mode'] ) ? $meta['default_mode'] : 'both';
						$mode          = isset( $preferences[ $type ] ) ? sanitize_key( $preferences[ $type ] ) : $fallback_mode;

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
				'description'  => __( 'Combine multiple routine email alerts into one summary email when either the event count threshold or max delay window is reached.', 'ai-post-scheduler' ),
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
				'description'  => __( 'Number of queued notifications that triggers an immediate summary email (2–50, default 5).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 2, 'max' => 50, 'step' => 1, 'unit' => __( 'events', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_notif_digest_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return is_numeric( $v ) ? min( 50, max( 2, intval( $v ) ) ) : 5;
				},
			),
			array(
				'key'          => 'aips_notif_digest_max_delay',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3600,
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_summarized_digest_section',
				'label'        => __( 'Maximum Digest Delay', 'ai-post-scheduler' ),
				'description'  => __( 'Longest time queued notifications wait before being sent even if the event count threshold has not been met.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'900'   => __( '15 Minutes', 'ai-post-scheduler' ),
						'1800'  => __( '30 Minutes', 'ai-post-scheduler' ),
						'3600'  => __( '1 Hour (Default)', 'ai-post-scheduler' ),
						'7200'  => __( '2 Hours', 'ai-post-scheduler' ),
						'21600' => __( '6 Hours', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_notif_digest_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					$v = absint( $v );
					return in_array( $v, array( 900, 1800, 3600, 7200, 21600 ), true ) ? $v : 3600;
				},
			),
			array(
				'key'          => 'aips_notif_digest_types',
				'type'         => AIPS_Setting_Definition::TYPE_ARRAY,
				'default'      => array( 'post_generated', 'post_ready_for_review' ),
				'tab'          => 'settings-notifications',
				'section'      => 'aips_notifications_summarized_digest_section',
				'label'        => __( 'Batched Event Types', 'ai-post-scheduler' ),
				'description'  => __( 'Select which notification types are grouped into the summarized digest. Critical errors and resilience alerts are always sent immediately.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_MULTISELECT,
				'control_options' => array(
					'options' => function() {
						$choices = array();
						if ( class_exists( 'AIPS_Notification_Registry' ) && method_exists( 'AIPS_Notification_Registry', 'get_digest_eligible_types' ) ) {
							foreach ( AIPS_Notification_Registry::get_digest_eligible_types() as $type_key => $meta ) {
								$choices[ $type_key ] = isset( $meta['label'] ) ? $meta['label'] : $type_key;
							}
						}
						if ( empty( $choices ) ) {
							$choices = array(
								'post_generated'        => __( 'Post Published / Generated', 'ai-post-scheduler' ),
								'post_ready_for_review' => __( 'Post Ready for Review', 'ai-post-scheduler' ),
							);
						}
						return $choices;
					},
				),
				'dependencies' => array( 'field' => 'aips_notif_digest_enabled', 'value' => '1' ),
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
				'description'  => __( 'Immediately dispatch any notifications currently waiting in the digest queue.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_ACTION,
				'dependencies' => array( 'field' => 'aips_notif_digest_enabled', 'value' => '1' ),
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
				'description'  => __( 'Automatically retry failed AI API calls when transient errors (network timeouts, HTTP 429/5xx) occur, waiting progressively longer between attempts.', 'ai-post-scheduler' ),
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
				'description'  => __( 'How many times AIPS retries a single failed AI request before giving up and marking it failed (1–10, default 3).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 10, 'step' => 1, 'unit' => __( 'attempts', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_enable_retry', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 10, max( 1, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_retry_initial_delay',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 1,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_retry_section',
				'label'        => __( 'Initial Retry Delay', 'ai-post-scheduler' ),
				'description'  => __( 'Starting wait time in seconds before the first retry (1–60s, default 1s). Each subsequent retry doubles this delay with random jitter (e.g. 1s → 2s → 4s).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 60, 'step' => 1, 'unit' => __( 'seconds', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_enable_retry', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 60, max( 1, absint( $v ) ) );
				},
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
				'description'  => __( 'Enforce a site-wide cap on outgoing AI API requests within a rolling time window to stay below your provider\'s RPM quota.', 'ai-post-scheduler' ),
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
				'description'  => __( 'Maximum AI API calls permitted within the window below (e.g. 10 requests per 60 seconds). Requests beyond this limit are deferred.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 1000, 'step' => 1, 'unit' => __( 'requests', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_enable_rate_limiting', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 1000, max( 1, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_rate_limit_period',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 60,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_rate_limit_section',
				'label'        => __( 'Rate Limit Window', 'ai-post-scheduler' ),
				'description'  => __( 'Duration of the sliding rate-limit window in seconds (10–3600s, default 60s = 1 minute).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 10, 'max' => 3600, 'step' => 10, 'unit' => __( 'seconds', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_enable_rate_limiting', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 3600, max( 10, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_generation_delay_seconds',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 2,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_batch_section',
				'label'        => __( 'Delay Between Batch Posts', 'ai-post-scheduler' ),
				'description'  => __( 'Pause inserted between consecutive posts inside a multi-post batch (0–30s, default 2s). Smooths burst traffic on your server and AI provider; set to 0 for no delay.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 0, 'max' => 30, 'step' => 1, 'unit' => __( 'seconds', 'ai-post-scheduler' ) ),
				'sanitize_callback' => static function( $v ) {
					return min( 30, absint( $v ) );
				},
			),
			array(
				'key'          => 'aips_batch_resume_cooldown_minutes',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 5,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_batch_section',
				'label'        => __( 'Batch Resume Cooldown', 'ai-post-scheduler' ),
				'description'  => __( 'Wait time before WP-Cron resumes a multi-post batch that stopped early to avoid a PHP execution timeout (1–1440 min, default 5 min). Prevents rapid retry loops.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 1440, 'step' => 1, 'unit' => __( 'minutes', 'ai-post-scheduler' ) ),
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
				'description'  => __( 'Automatically stop sending AI requests for a cooldown period after repeated consecutive failures, protecting your site from hung cron jobs during provider outages.', 'ai-post-scheduler' ),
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
				'description'  => __( 'Number of back-to-back AI failures required to trip ("open") the circuit breaker (1–50, default 5). A single successful call resets the counter to zero.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 1, 'max' => 50, 'step' => 1, 'unit' => __( 'failures', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_enable_circuit_breaker', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 50, max( 1, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_circuit_breaker_timeout',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 300,
				'tab'          => 'settings-resilience',
				'section'      => 'aips_resilience_circuit_breaker_section',
				'label'        => __( 'Circuit Open Cooldown', 'ai-post-scheduler' ),
				'description'  => __( 'How long (in seconds) AI calls remain paused after the circuit trips before AIPS allows a test request through (30–86400s, default 300s = 5 minutes).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 30, 'max' => 86400, 'step' => 30, 'unit' => __( 'seconds', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_enable_circuit_breaker', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 86400, max( 30, absint( $v ) ) );
				},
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
				'description' => __( 'When enabled, manual "Generate Now" and "Run Now" actions are not blocked by post generation ceilings.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE, 'sanitize_callback' => 'absint',
			),
			array(
				'key' => 'aips_generation_limiter_post_types', 'type' => AIPS_Setting_Definition::TYPE_ARRAY,
				'default' => array('post', 'page'), 'tab' => 'settings-resilience', 'section' => 'aips_resilience_generation_limits_section',
				'label' => __( 'Counted Post Types', 'ai-post-scheduler' ),
				'description' => __( 'WordPress post types counted toward hourly, daily, weekly, and monthly generation ceilings.', 'ai-post-scheduler' ),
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
				'description' => __( 'Post statuses included when calculating current usage against generation ceilings.', 'ai-post-scheduler' ),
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
				'label' => __( 'Post Generation Ceiling per 30 Days', 'ai-post-scheduler' ), 'description' => __( 'Set to 0 for no 30-day ceiling.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER, 'control_options' => array( 'min' => 0 ), 'sanitize_callback' => 'absint',
			),
			array(
				'key' => 'aips_generation_limits_usage', 'type' => null,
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
				'description'  => __( 'Choose whether missed schedule slots are ignored (preview only), run manually from the UI, or caught up automatically in the background.', 'ai-post-scheduler' ),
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
				'description'  => __( 'Maximum age (in hours) of a missed schedule slot eligible for catch-up (default: 168 = 7 days).', 'ai-post-scheduler' ),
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
				'description'  => __( 'Maximum number of missed posts processed during a single background catch-up tick (default: 3).', 'ai-post-scheduler' ),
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
				'description'  => __( 'Maximum retry attempts allowed for a single missed schedule slot before marking it failed (default: 3).', 'ai-post-scheduler' ),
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
				'description'  => __( 'When enabled, missed slots belonging to paused schedules are also eligible for catch-up.', 'ai-post-scheduler' ),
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
				'description'  => __( 'Whether caught-up posts publish immediately or are staggered into future slots.', 'ai-post-scheduler' ),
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
				'description'  => __( 'Primary subject matter of your site (e.g. "B2B SaaS DevOps" or "Organic Home Gardening"). Injected into prompts for topical relevance.', 'ai-post-scheduler' ),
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
				'description'  => __( 'Describe who reads your site (experience level, role, pain points) so articles are written at the right depth.', 'ai-post-scheduler' ),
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
				'description'  => __( 'What your content should achieve (e.g. educate beginners, drive newsletter signups, rank for how-to tutorials).', 'ai-post-scheduler' ),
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
				'description'  => __( 'Fallback article outline/structure used when a template or campaign does not specify its own.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => function() {
						$choices = array( '0' => __( '— None (Use Prompt Default) —', 'ai-post-scheduler' ) );
						if ( class_exists( 'AIPS_Article_Structure_Repository' ) ) {
							try {
								$repo       = new AIPS_Article_Structure_Repository();
								$structures = $repo->get_all( false );
								foreach ( (array) $structures as $structure ) {
									$id = isset( $structure->id ) ? absint( $structure->id ) : 0;
									if ( $id > 0 ) {
										$label = isset( $structure->name ) ? (string) $structure->name : ( '#' . $id );
										if ( isset( $structure->is_active ) && ! $structure->is_active ) {
											$label .= ' ' . __( '(Inactive)', 'ai-post-scheduler' );
										}
										$choices[ (string) $id ] = $label;
									}
								}
							} catch ( Throwable $e ) {
								// Ignore if table not installed yet.
							}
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
				'label'        => __( 'Brand Voice & Tone', 'ai-post-scheduler' ),
				'description'  => __( 'Describe your site\'s writing style (e.g. "Practical, direct, conversational, backed by concrete code examples").', 'ai-post-scheduler' ),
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
				'description'  => __( 'Default language code or name for generated articles (e.g. en, es, fr, de, pt-BR).', 'ai-post-scheduler' ),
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
				'description'  => __( 'Standing do\'s and don\'ts applied to every generated post (formatting rules, citation habits, banned clichés, etc.).', 'ai-post-scheduler' ),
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
				'description'  => __( 'Topics, competitors, or keywords the AI must never cover when brainstorming topics or drafting articles.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXTAREA,
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			array(
				'key'     => 'aips_research_niches',
				'type'    => AIPS_Setting_Definition::TYPE_ARRAY,
				'default' => array(),
			),

			// -----------------------------------------------------------------
			// Tab: Performance & Data ('settings-cache')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_enable_cache_system',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-cache',
				'section'      => 'aips_cache_section',
				'label'        => __( 'Enable Caching Layer', 'ai-post-scheduler' ),
				'description'  => __( 'Cache repeated database reads and computed data to speed up admin pages and cron runs. Disable temporarily when troubleshooting stale data.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => static function( $v ) {
					return ( '1' === $v || 1 === $v || true === $v ) ? '1' : '0';
				},
			),
			array(
				'key'          => 'aips_cache_driver',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => 'auto',
				'tab'          => 'settings-cache',
				'section'      => 'aips_cache_section',
				'label'        => __( 'Cache Storage Driver', 'ai-post-scheduler' ),
				'description'  => __( 'Auto picks WP Object Cache when a persistent object cache is active, otherwise Array. Array caches in PHP memory for a single request; WP Object Cache uses your site\'s Redis/Memcached drop-in; Database stores cached values in a dedicated table.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'auto'            => __( 'Auto (WP Object Cache when active, else Array) (default)', 'ai-post-scheduler' ),
						'array'           => __( 'In-Memory Array (Per-Request, Safest)', 'ai-post-scheduler' ),
						'wp_object_cache' => __( 'WordPress Object Cache (Redis / Memcached)', 'ai-post-scheduler' ),
						'db'              => __( 'Database Table (Persistent across requests)', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_enable_cache_system', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					$allowed = array( 'auto', 'array', 'db', 'wp_object_cache' );
					$legacy  = array( 'session', 'redis' );
					$v       = sanitize_text_field( (string) $v );
					if ( in_array( $v, $legacy, true ) ) {
						return 'wp_object_cache';
					}
					return in_array( $v, $allowed, true ) ? $v : 'auto';
				},
			),
			array(
				'key'          => 'aips_cache_db_prefix',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-cache',
				'section'      => 'aips_cache_section',
				'label'        => __( 'Database Cache Key Prefix', 'ai-post-scheduler' ),
				'description'  => __( 'Optional namespace prefix prepended to keys stored by the Database cache driver (useful when sharing a database across environments).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TEXT,
				'dependencies' => array( 'field' => 'aips_cache_driver', 'value' => 'db' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			array(
				'key'          => 'aips_cache_default_ttl',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 3600,
				'tab'          => 'settings-cache',
				'section'      => 'aips_cache_section',
				'label'        => __( 'Default Cache TTL', 'ai-post-scheduler' ),
				'description'  => __( 'Default expiration time in seconds applied to cache writes that do not specify an explicit TTL (60–86400s, default 3600s = 1 hour).', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'control_options' => array( 'min' => 60, 'max' => 86400, 'step' => 60, 'unit' => __( 'seconds', 'ai-post-scheduler' ) ),
				'dependencies' => array( 'field' => 'aips_enable_cache_system', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return min( 86400, max( 60, absint( $v ) ) );
				},
			),
			array(
				'key'          => 'aips_auto_prune_enabled',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => false,
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'Enable Automated Database Pruning', 'ai-post-scheduler' ),
				'description'  => __( 'Schedule automatic background cleanup of old generation history, AI error logs, orphaned embeddings, and expired topics.', 'ai-post-scheduler' ),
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
				'description'  => __( 'How often the background database pruning cron job runs.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_SELECT,
				'control_options' => array(
					'options' => array(
						'daily'      => __( 'Daily', 'ai-post-scheduler' ),
						'twicedaily' => __( 'Twice Daily', 'ai-post-scheduler' ),
						'weekly'     => __( 'Weekly', 'ai-post-scheduler' ),
					),
				),
				'dependencies' => array( 'field' => 'aips_auto_prune_enabled', 'value' => '1' ),
				'sanitize_callback' => 'sanitize_key',
			),
			array(
				'key'          => 'aips_history_log_retention_value',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 60,
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'Generation History Retention', 'ai-post-scheduler' ),
				'description'  => __( 'Delete generation history logs older than this period when automated pruning runs.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_DURATION,
				'control_options' => array(
					'min'          => 1,
					'max'          => 3650,
					'step'         => 1,
					'unit_key'     => 'aips_history_log_retention_unit',
					'unit_default' => 'days',
					'unit_options' => $retention_unit_options,
				),
				'dependencies' => array( 'field' => 'aips_auto_prune_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return max( 1, absint( $v ) );
				},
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
					'visual_parent' => 'aips_history_log_retention_value',
					'options'       => $retention_unit_options,
				),
				'sanitize_callback' => $sanitize_retention_unit,
			),
			array(
				'key'          => 'aips_ai_error_log_retention_value',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 30,
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'AI Error Log Retention', 'ai-post-scheduler' ),
				'description'  => __( 'Delete AI provider error log rows older than this period when automated pruning runs.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_DURATION,
				'control_options' => array(
					'min'          => 1,
					'max'          => 3650,
					'step'         => 1,
					'unit_key'     => 'aips_ai_error_log_retention_unit',
					'unit_default' => 'days',
					'unit_options' => $retention_unit_options,
				),
				'dependencies' => array( 'field' => 'aips_auto_prune_enabled', 'value' => '1' ),
				'sanitize_callback' => static function( $v ) {
					return max( 1, absint( $v ) );
				},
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
					'visual_parent' => 'aips_ai_error_log_retention_value',
					'options'       => $retention_unit_options,
				),
				'sanitize_callback' => $sanitize_retention_unit,
			),
			array(
				'key'          => 'aips_clean_orphaned_embeddings',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'Clean Orphaned Embeddings', 'ai-post-scheduler' ),
				'description'  => __( 'Remove stored vector embeddings belonging to posts or topics that have been permanently deleted.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'dependencies' => array( 'field' => 'aips_auto_prune_enabled', 'value' => '1' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_clean_expired_topics',
				'type'         => AIPS_Setting_Definition::TYPE_BOOL,
				'default'      => true,
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'Clean Expired Topics', 'ai-post-scheduler' ),
				'description'  => __( 'Remove stale rejected or expired topic suggestions during scheduled database pruning.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'dependencies' => array( 'field' => 'aips_auto_prune_enabled', 'value' => '1' ),
				'sanitize_callback' => 'absint',
			),
			array(
				'key'          => 'aips_source_archive_retention_days',
				'type'         => AIPS_Setting_Definition::TYPE_INT,
				'default'      => 0,
				'tab'          => 'settings-cache',
				'section'      => 'aips_database_retention_section',
				'label'        => __( 'Source Archive Retention (Days)', 'ai-post-scheduler' ),
				'description'  => __( 'Days to retain historical source snapshots (0 disables deletion). Daily cleanup always preserves the newest usable snapshot for each active source URL.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_NUMBER,
				'sanitize_callback' => static function( $v ) {
					return max( 0, min( 3650, (int) $v ) );
				},
				'render_callback' => function( AIPS_Setting_Definition $def, $value ) {
					$days        = absint( null !== $value ? $value : AIPS_Config::get_instance()->get_option( 'aips_source_archive_retention_days', 0 ) );
					$review_days = isset( $_GET['aips_retention_review_days'] ) ? absint( wp_unslash( $_GET['aips_retention_review_days'] ) ) : $days;
					$base        = admin_url( 'admin.php?page=aips-settings&tab=settings-cache&aips_retention_review_days=' );
					ob_start();
					?>
					<input type="number" min="0" max="3650" step="1" id="aips_source_archive_retention_days" name="aips_source_archive_retention_days" value="<?php echo esc_attr( (string) $days ); ?>" class="small-text">
					<span class="aips-unit"><?php esc_html_e( 'days', 'ai-post-scheduler' ); ?></span>
					<div class="aips-retention-review-row" style="margin-top: 8px;">
						<label for="aips-retention-review-days"><?php esc_html_e( 'Preview cutoff (days):', 'ai-post-scheduler' ); ?></label>
						<input type="number" id="aips-retention-review-days" min="1" max="3650" value="<?php echo esc_attr( (string) max( 1, $review_days ) ); ?>" class="small-text" oninput="this.nextElementSibling.href=this.nextElementSibling.dataset.base+encodeURIComponent(this.value)">
						<a class="button" data-base="<?php echo esc_url( $base ); ?>" href="<?php echo esc_url( $base . max( 1, $review_days ) ); ?>"><?php esc_html_e( 'Review eligible snapshots', 'ai-post-scheduler' ); ?></a>
					</div>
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
				'key'          => 'aips_settings_export_import',
				'type'         => null,
				'tab'          => 'settings-cache',
				'section'      => 'aips_settings_migration_section',
				'label'        => __( 'Export & Import Settings', 'ai-post-scheduler' ),
				'description'  => __( 'Secret credentials (API keys, service account JSON, log secrets) are automatically excluded from exports and ignored on import.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_ACTION,
				'render_callback' => function() {
					ob_start();
					?>
					<div class="aips-settings-migration-controls">
						<div class="aips-settings-action-row">
							<button type="button" id="aips-export-settings-btn" class="aips-btn aips-btn-secondary aips-btn-sm">
								<span class="dashicons dashicons-download"></span>
								<?php esc_html_e( 'Export Settings (JSON)', 'ai-post-scheduler' ); ?>
							</button>
							<label for="aips-import-settings-file" class="aips-btn aips-btn-secondary aips-btn-sm" style="cursor: pointer;">
								<span class="dashicons dashicons-upload"></span>
								<?php esc_html_e( 'Import Settings (JSON)', 'ai-post-scheduler' ); ?>
							</label>
							<input type="file" id="aips-import-settings-file" class="screen-reader-text" accept=".json,application/json">
						</div>
					</div>
					<?php
					return (string) ob_get_clean();
				},
			),

			// -----------------------------------------------------------------
			// Tab: Integrations & API Keys ('settings-api-keys')
			// -----------------------------------------------------------------
			array(
				'key'          => 'aips_unsplash_access_key',
				'type'         => AIPS_Setting_Definition::TYPE_STRING,
				'default'      => '',
				'tab'          => 'settings-api-keys',
				'section'      => 'aips_api_keys_section',
				'label'        => __( 'Unsplash Access Key', 'ai-post-scheduler' ),
				'description'  => __( 'API Access Key from your Unsplash Developer app for searching and importing featured and inline stock photos.', 'ai-post-scheduler' ),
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
				'description'  => __( 'Write detailed plugin activity and error messages to the AIPS log file (viewable under Diagnostics → Logs).', 'ai-post-scheduler' ),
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
				'description'  => __( 'Unlock verbose diagnostics, raw prompt/response inspection, and full cache value previews on diagnostic screens.', 'ai-post-scheduler' ),
				'control_type' => AIPS_Setting_Definition::CONTROL_TOGGLE,
				'sanitize_callback' => 'absint',
			),
		);

		$this->register_many( $definitions );
	}

	/**
	 * Render a connector-grouped model selector dropdown with custom ID fallback.
	 *
	 * @param string $option_key    Option name.
	 * @param string $default_label Label for the empty/default option.
	 * @param string $label         Accessible name for the model selector.
	 * @return string Rendered HTML.
	 */
	public static function render_model_selector_field( $option_key, $default_label, $label = '', $generation_type = null ) {
		$current       = (string) AIPS_Config::get_instance()->get_option( $option_key );
		$provider      = class_exists( 'AIPS_WP_AI_Client_Provider' ) ? new AIPS_WP_AI_Client_Provider() : null;
		$groups        = $provider ? $provider->get_available_models_by_connector( false, $generation_type ) : array();
		$known_models  = array();

		foreach ( $groups as $group ) {
			if ( ! empty( $group['models'] ) && is_array( $group['models'] ) ) {
				foreach ( $group['models'] as $model_id => $model_label ) {
					$known_models[ (string) $model_id ] = true;
				}
			}
		}

		$is_custom = ( '' !== $current && ! isset( $known_models[ $current ] ) );

		ob_start();
		?>
		<div class="aips-model-selector-wrap">
			<label class="screen-reader-text" for="<?php echo esc_attr( $option_key . '_select' ); ?>"><?php echo esc_html( $label ); ?></label>
			<select id="<?php echo esc_attr( $option_key . '_select' ); ?>" class="regular-text aips-model-select" data-aips-model-target="<?php echo esc_attr( $option_key ); ?>" data-model-type="<?php echo esc_attr( $generation_type ); ?>">
				<option value="" <?php selected( $current, '' ); ?>><?php echo esc_html( $default_label ); ?></option>
				<?php foreach ( $groups as $connector_id => $group ) : ?>
					<optgroup label="<?php echo esc_attr( $group['label'] ); ?>" data-connector-id="<?php echo esc_attr( $connector_id ); ?>">
						<?php foreach ( $group['models'] as $model_id => $model_label ) : ?>
							<option value="<?php echo esc_attr( $model_id ); ?>" <?php selected( $current, $model_id ); ?>>
								<?php echo esc_html( $model_label ); ?>
							</option>
						<?php endforeach; ?>
					</optgroup>
				<?php endforeach; ?>
				<option value="__custom__" <?php selected( $is_custom, true ); ?>><?php esc_html_e( 'Custom model ID…', 'ai-post-scheduler' ); ?></option>
			</select>
			<input
				type="text"
				id="<?php echo esc_attr( $option_key ); ?>"
				name="<?php echo esc_attr( $option_key ); ?>"
				value="<?php echo esc_attr( $current ); ?>"
				class="regular-text aips-model-custom-input"
				placeholder="<?php esc_attr_e( 'e.g. gpt-4o or comma-separated fallback list', 'ai-post-scheduler' ); ?>"
				<?php if ( ! $is_custom ) : ?>style="display:none;margin-top:6px;"<?php else : ?>style="margin-top:6px;"<?php endif; ?>
			>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Sanitize model overrides indexed by connector and generation type.
	 *
	 * @param mixed $value Submitted connector model map.
	 * @return array<string,array<string,string>>
	 */
	public static function sanitize_wp_ai_connector_models( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$types     = array( 'text', 'json', 'image', 'embeddings' );
		$sanitized = array();

		foreach ( array_slice( $value, 0, 100, true ) as $connector_id => $models ) {
			if ( ! is_scalar( $connector_id ) || ! is_array( $models ) ) {
				continue;
			}
			$connector_id = sanitize_key( (string) $connector_id );
			if ( '' === $connector_id ) {
				continue;
			}

			foreach ( $types as $type ) {
				if ( ! isset( $models[ $type ] ) || ! is_scalar( $models[ $type ] ) ) {
					continue;
				}
				$model = sanitize_text_field( (string) $models[ $type ] );
				if ( '' !== $model ) {
					$sanitized[ $connector_id ][ $type ] = $model;
				}
			}
		}

		return $sanitized;
	}

	/**
	 * Render model selectors for every active WordPress AI Connector.
	 *
	 * Existing shared overrides are displayed for the highest-priority configured
	 * connector only, preserving saved settings without applying them across failover.
	 *
	 * @param mixed $current_models Stored per-connector model overrides.
	 * @return string Rendered selector grid.
	 */
	public static function render_connector_model_settings( $current_models ) {
		$provider = class_exists( 'AIPS_WP_AI_Client_Provider' ) ? new AIPS_WP_AI_Client_Provider() : null;
		if ( ! $provider ) {
			return '';
		}

		$connectors = $provider->get_active_ai_connectors();
		if ( empty( $connectors ) ) {
			return '<p class="description">' . esc_html__( 'No active WordPress AI Connectors are registered.', 'ai-post-scheduler' ) . '</p>';
		}

		$config       = AIPS_Config::get_instance();
		$primary      = $provider->get_primary_connector_id();
		$current_models = is_array( $current_models ) ? $current_models : array();
		$types        = array(
			'text'       => __( 'Text generation', 'ai-post-scheduler' ),
			'json'       => __( 'Structured JSON', 'ai-post-scheduler' ),
			'image'      => __( 'Image generation', 'ai-post-scheduler' ),
			'embeddings' => __( 'Embeddings', 'ai-post-scheduler' ),
		);
		$mode         = (string) $config->get_option( 'aips_wp_ai_connector_mode', 'all' );
		$selected     = (array) $config->get_option( 'aips_wp_ai_connector_ids', array() );
		$ordered_ids  = 'selected' === $mode
			? array_values( array_unique( array_merge( $selected, array_keys( $connectors ) ) ) )
			: array_keys( $connectors );

		ob_start();
		?>
		<div class="aips-connector-model-settings">
			<?php foreach ( $ordered_ids as $connector_id ) : ?>
				<?php
				if ( ! isset( $connectors[ $connector_id ] ) ) {
					continue;
				}
				$connector    = $connectors[ $connector_id ];
				$sanitized_id = sanitize_key( (string) $connector_id );
				if ( '' === $sanitized_id ) {
					continue;
				}
				$name         = ! empty( $connector['name'] ) ? (string) $connector['name'] : (string) $connector_id;
				?>
				<fieldset class="aips-connector-model-settings__connector">
					<legend><strong><?php echo esc_html( $name ); ?></strong></legend>
					<?php foreach ( $types as $type => $type_label ) : ?>
						<?php
						$groups = $provider->get_available_models_by_connector( false, $type, true );
						$models = isset( $groups[ $connector_id ]['models'] )
							? $groups[ $connector_id ]['models']
							: ( isset( $groups[ $sanitized_id ]['models'] ) ? $groups[ $sanitized_id ]['models'] : array() );
						$model  = '';
						if ( isset( $current_models[ $sanitized_id ][ $type ] ) ) {
							$model = (string) $current_models[ $sanitized_id ][ $type ];
						} elseif ( isset( $current_models[ $connector_id ][ $type ] ) ) {
							$model = (string) $current_models[ $connector_id ][ $type ];
						}
						if ( '' === $model && ( $primary === $connector_id || ( null !== $primary && sanitize_key( (string) $primary ) === $sanitized_id ) ) ) {
							$model = (string) $config->get_option( 'aips_ai_model_' . $type, '' );
							if ( '' === $model && in_array( $type, array( 'text', 'json' ), true ) ) {
								$model = (string) $config->get_option( 'aips_ai_model', '' );
							}
						}
						$field_id  = 'aips_connector_model_' . sanitize_key( $sanitized_id . '_' . $type );
						$is_custom = '' !== $model && ! isset( $models[ $model ] );
						?>
						<div class="aips-connector-model-settings__field">
							<label for="<?php echo esc_attr( $field_id . '_select' ); ?>"><?php echo esc_html( $type_label ); ?></label>
							<select
								id="<?php echo esc_attr( $field_id . '_select' ); ?>"
								class="regular-text aips-model-select"
								data-aips-model-target="<?php echo esc_attr( $field_id ); ?>"
								data-connector-id="<?php echo esc_attr( $sanitized_id ); ?>"
								data-model-type="<?php echo esc_attr( $type ); ?>"
							>
								<option value="" <?php selected( $model, '' ); ?>><?php esc_html_e( 'Use this connector’s default', 'ai-post-scheduler' ); ?></option>
								<?php foreach ( $models as $model_id => $model_label ) : ?>
									<option value="<?php echo esc_attr( $model_id ); ?>" <?php selected( $model, $model_id ); ?>><?php echo esc_html( $model_label ); ?></option>
								<?php endforeach; ?>
								<option value="__custom__" <?php selected( $is_custom ); ?>><?php esc_html_e( 'Custom model ID…', 'ai-post-scheduler' ); ?></option>
							</select>
							<input
								type="text"
								id="<?php echo esc_attr( $field_id ); ?>"
								name="<?php echo esc_attr( 'aips_wp_ai_connector_models[' . $sanitized_id . '][' . $type . ']' ); ?>"
								value="<?php echo esc_attr( $model ); ?>"
								class="regular-text aips-model-custom-input"
								placeholder="<?php esc_attr_e( 'Custom model ID', 'ai-post-scheduler' ); ?>"
								<?php if ( ! $is_custom ) : ?>style="display:none;margin-top:6px;"<?php else : ?>style="margin-top:6px;"<?php endif; ?>
							>
						</div>
					<?php endforeach; ?>
				</fieldset>
			<?php endforeach; ?>
		</div>
		<?php

		return (string) ob_get_clean();
	}
}

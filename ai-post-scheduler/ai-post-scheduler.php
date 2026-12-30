<?php
/**
 * Plugin Name: AI Post Scheduler
 * Plugin URI: https://nunezserver.com/nunezscheduler
 * Version: 3.12.3
 * Author: Raymond Nunez
 * Author URI: https://nunezserver.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ai-post-scheduler
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 8.2
 */

if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
if (!defined('AIPS_VERSION')) {
    define('AIPS_VERSION', '3.12.3');
}

if (!defined('AIPS_PLUGIN_DIR')) {
    define('AIPS_PLUGIN_DIR', plugin_dir_path(__FILE__));
}

if (!defined('AIPS_PLUGIN_URL')) {
    define('AIPS_PLUGIN_URL', plugin_dir_url(__FILE__));
}

if (!defined('AIPS_PLUGIN_BASENAME')) {
    define('AIPS_PLUGIN_BASENAME', plugin_basename(__FILE__));
}

// Prompt-preview logging can expose generated content in logs. Off by default;
// opt-in by defining the constant to true earlier (e.g. in wp-config.php), or
// it will automatically enable when WP_DEBUG is true.
if (!defined('AIPS_AI_DEBUG_LOG_PROMPTS')) {
    define('AIPS_AI_DEBUG_LOG_PROMPTS', defined('WP_DEBUG') && WP_DEBUG);
}

if (!defined('AIPS_DEBUG')) {
    define('AIPS_DEBUG', defined('WP_DEBUG') && WP_DEBUG);
}

if (!defined('AIPS_DEBUG_LEVEL')) {
    define('AIPS_DEBUG_LEVEL', defined('WP_DEBUG') && WP_DEBUG ? 1 : 0);
}

final class AI_Post_Scheduler {
    
    /**
     * @var AI_Post_Scheduler|null Singleton instance
     */
    private static $instance = null;

    /**
     * Get plugin cron definitions.
     *
     * @return array<string,array<string,string>>
     */
    public static function get_cron_events() {
        // Backward-compatible shim: the canonical definitions now live in
        // AIPS_Cron_Registry (issue #2369). The registry's "active recurring"
        // view already applies the prune/digest feature flags, so consumers of
        // get_cron_events() (diagnostics, DB manager, the flush-cron AJAX
        // handler) keep seeing exactly the hooks they did before.
        return AIPS_Cron_Registry::instance()->get_active_recurring_events();
    }

    /**
     * Get the singleton instance.
     *
     * @return AI_Post_Scheduler
     */
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Construct the plugin bootstrap instance.
     *
     * Registers dependency checks, includes, and runtime hooks.
     */
    private function __construct() {
        $this->check_dependencies();
        $this->includes();
        $this->init_hooks();
    }

    /**
     * Register dependency checks for required runtime plugins.
     *
     * @return void
     */
    private function check_dependencies() {
        add_action('admin_init', function() {
            // The plugin needs at least one AI backend: the Meow Apps AI Engine
            // plugin OR a ready native WordPress AI Client text-generation connector.
            if (class_exists('AIPS_AI_Provider_Factory') && !AIPS_AI_Provider_Factory::has_available_provider()) {
                add_action('admin_notices', function() {
                    echo '<div class="notice notice-error"><p>';
                    echo esc_html__('AI Post Scheduler requires a configured AI provider. Activate Meow Apps AI Engine, or configure credentials for an active WordPress AI Client connector (WordPress 7.0+).', 'ai-post-scheduler');
                    echo '</p></div>';
                });
            }
        });
    }

    /**
     * Load required bootstrap files.
     *
     * @return void
     */
    private function includes() {
        // Primary autoloader: Composer-generated classmap (O(1) hash lookup, no filesystem hits).
        $vendor_autoload = AIPS_PLUGIN_DIR . 'vendor/autoload.php';
        
        if ( file_exists( $vendor_autoload ) ) {
            require_once $vendor_autoload;
        }

        // Fallback shim: the legacy autoloader handles any AIPS_ class that the
        // Composer classmap does not resolve (e.g. on installs without a vendor/
        // directory or after adding a new class before re-running composer dump-autoload).
        require_once AIPS_PLUGIN_DIR . 'includes/class-aips-autoloader.php';
        AIPS_Autoloader::register();

        // Helpers
        require_once AIPS_PLUGIN_DIR . 'includes/class-aips-admin-menu-helper.php';
    }

    /**
     * Register plugin lifecycle and runtime hooks.
     *
     * @return void
     */
    private function init_hooks() {
        add_action('plugins_loaded', array($this, 'check_upgrades'));
        add_action('init', array($this, 'init'));
		add_action('wp_scheduled_delete', array(AIPS_Subject_Repository::class, 'purge_orphans'));
    }

    /**
     * Handle plugin activation tasks.
     *
     * Seeds default options, runs upgrades/table checks, schedules cron events,
     * and applies onboarding redirect logic for first-time installs.
     *
     * @return void
     */
    public function activate() {
        // Ensure logger is available
        if (!class_exists('AIPS_Logger')) {
            require_once AIPS_PLUGIN_DIR . 'includes/class-aips-logger.php';
        }

        $logger = new AIPS_Logger();

        $logger->log('Running plugin activation.');

        // Detect a prior installation before set_default_options() writes defaults.
        $previously_installed = AIPS_Config::get_instance()->has_option('aips_db_version');
        $wizard_completed     = (bool) AIPS_Config::get_instance()->get_option('aips_onboarding_completed');

        $this->set_default_options();

        if ($previously_installed || $wizard_completed) {
            // Plugin already had data or the wizard was already run — mark it
            // complete so the wizard never resurfaces on future reactivations.
            if (!$wizard_completed) {
                update_option('aips_onboarding_completed', 1, false);
            }
        } else {
            // Fresh install: redirect admins to the onboarding wizard once.
            set_transient('aips_onboarding_redirect', 1, MINUTE_IN_SECONDS * 10);
        }
        $this->check_upgrades(true);

        // Ensure tables exist even if version matches (e.g. re-activation after manual deletion or partial install)
        $install_result = AIPS_DB_Manager::install_tables();

        if (is_wp_error($install_result)) {
            $logger->log('Table installation failed during activation: ' . $install_result->get_error_message(), 'error');

            $notifications = class_exists('AIPS_Notifications') ? new AIPS_Notifications() : null;
            if ($notifications instanceof AIPS_Notifications) {
                $notifications->system_error(array(
                    'title'         => __('Database installation failed', 'ai-post-scheduler'),
                    'error_code'    => $install_result->get_error_code(),
                    'error_message' => $install_result->get_error_message(),
                    'url'           => admin_url('admin.php?page=aips-status'),
                    'dedupe_key'    => 'db_install_failed_activation',
                    'dedupe_window' => 1800,
                ));
            }
        }
        
        // Reconcile every manager-owned recurring cron against the declarative
        // registry (issue #2369). The container is not yet bound this early in
        // the activation request, so construct the manager directly.
        $logger->log('Reconciling recurring cron schedules via AIPS_Cron_Manager.');
        ( new AIPS_Cron_Manager() )->sync_recurring_schedules();

        // Leaf-scheduled recurring jobs still own their scheduling logic. The
        // duplicate-scan and GSC-sync schedules are reconciled on the first admin
        // load (AIPS_Cron_Manager::reconcile_admin_schedules) and on their option
        // changes, matching historic behaviour, so they are not force-scheduled
        // here (and GSC cannot be built this early, before the container binds).
        AIPS_Sources_Cron::instance()->schedule();
        AIPS_Sources_Maintenance::instance();
        flush_rewrite_rules();

        $logger->log('Plugin activation finished.');
    }

    /**
     * Run versioned upgrade checks.
     *
     * Called both on plugin activation (via activate()) and on every page load
     * via the plugins_loaded hook. WordPress plugin auto-updates skip activation,
     * so this must be self-contained: AIPS_DB_Migrations::check_and_run() runs
     * migrations AND install_tables() (dbDelta) when an upgrade is detected,
     * ensuring the schema is fully applied regardless of the call path.
     *
     * Call-order guarantee inside AIPS_DB_Migrations::run_upgrade() (must not change):
     *   1. Versioned migrations run first — column renames/type changes/index ops
     *      that dbDelta cannot perform. Schema must be consistent before dbDelta.
     *   2. AIPS_DB_Manager::install_tables() (dbDelta) runs second — adds any new
     *      tables/columns introduced in the current plugin version.
     *
     * Note: activate() also calls install_tables() directly afterward for the
     * fresh-install / re-activation edge case. The double invocation is harmless
     * because dbDelta is fully idempotent.
     *
     * @return void
     */
    public function check_upgrades($force = false) {
        // A due schedule may be the first request after a plugin update. WP-CLI
        // defines DOING_CRON only when an event runs, which is after this check.
        $is_background = wp_doing_cron() || (defined('WP_CLI') && WP_CLI);
        $cron_upgrade = $is_background && version_compare((string) get_option('aips_db_version', ''), AIPS_VERSION, '<');
        if (!$force && !is_admin() && !$cron_upgrade) {
            return;
        }
        AIPS_DB_Migrations::check_and_run();
    }

    /**
     * Handle plugin deactivation cleanup.
     *
     * @return void
     */
    public function deactivate() {
        // Strip every plugin cron hook — recurring, optional leaf-scheduled,
        // parameterised single/tick (regardless of args), and legacy — via the
        // registry-backed manager so no orphaned events survive deactivation
        // (issue #2369). The container is not bound this early in the request,
        // so construct the manager directly.
        ( new AIPS_Cron_Manager() )->unschedule_all_plugin_crons();

        // Post changes are not recorded while the plugin is inactive.
        ( new AIPS_Offer_Posts_Repository() )->delete_change_log();
        flush_rewrite_rules();
    }

    /**
     * Seed plugin options with default values when missing.
     *
     * Uses AIPS_Config defaults as the source of truth and adds activation-
     * specific values where required.
     *
     * @return void
     */
    private function set_default_options() {
        $defaults = AIPS_Config::get_instance()->get_default_options();

        // Activation-specific fallback: if unset in defaults, use admin email.
        if (empty($defaults['aips_review_notifications_email'])) {
            $defaults['aips_review_notifications_email'] = get_option('admin_email');
        }

        // Keep DB version initialization during activation.
        $defaults['aips_db_version'] = AIPS_VERSION;
        
        foreach ($defaults as $key => $value) {
            if (!AIPS_Config::get_instance()->has_option($key)) {
                add_option($key, $value);
            }
        }
    }

    /**
     * Register initial container bindings for core singletons.
     *
     * Phase 1 registration as described in the container architecture plan:
     * Registers the most-duplicated singletons to validate the container works
     * correctly before more complex refactors.
     *
     * Public so tests that call AIPS_Container::clear() (e.g. to isolate
     * container behavior) can re-register the real bindings afterward and
     * avoid leaking an empty container into every later test in the process.
     *
     * @return void
     */
    public function register_container_bindings() {
        $container = AIPS_Container::get_instance();

        // Register AIPS_Config (uses get_instance() instead of instance())
        $container->singleton(AIPS_Config::class, function( $container ) {
            return AIPS_Config::get_instance();
        });

        // Register AIPS_Settings_Registry
        $container->singleton(AIPS_Settings_Registry::class, function( $container ) {
            return AIPS_Settings_Registry::instance();
        });

        // Register AIPS_Settings_Manager
        $container->singleton(AIPS_Settings_Manager::class, function( $container ) {
            return new AIPS_Settings_Manager(
                $container->make(AIPS_Settings_Registry::class),
                new AIPS_Settings_Form_Renderer()
            );
        });

        // Register AIPS_History_Repository
        $container->singleton(AIPS_History_Repository::class, function( $container ) {
            return AIPS_History_Repository::instance();
        });

		$container->singleton(AIPS_History_Repository_Interface::class, function( $container ) {
			return $container->make(AIPS_History_Repository::class);
		});

		$container->singleton(AIPS_History_Analytics_Repository::class, function( $container ) {
			return AIPS_History_Analytics_Repository::instance();
		});

		$container->singleton(AIPS_History_Error_Repository::class, function( $container ) {
			return AIPS_History_Error_Repository::instance();
		});

		$container->singleton(AIPS_History_Maintenance_Repository::class, function( $container ) {
			return AIPS_History_Maintenance_Repository::instance();
		});

        // Register AIPS_History_Service
        $container->singleton(AIPS_History_Service::class, function( $container ) {
            return AIPS_History_Service::instance();
        });

		$container->singleton(AIPS_History_Service_Interface::class, function( $container ) {
			return $container->make(AIPS_History_Service::class);
		});

        // Register AIPS_Notifications_Repository
        $container->singleton(AIPS_Notifications_Repository::class, function( $container ) {
            return AIPS_Notifications_Repository::instance();
        });

        $container->singleton(AIPS_Notifications_Repository_Interface::class, function( $container ) {
            return $container->make(AIPS_Notifications_Repository::class);
        });

        $container->singleton(AIPS_Logger::class, function( $container ) {
            return AIPS_Logger::instance();
        });

        $container->singleton(AIPS_Logger_Interface::class, function( $container ) {
            return $container->make(AIPS_Logger::class);
        });

        $container->singleton(AIPS_Post_Generation_Limiter::class, function( $container ) {
            return new AIPS_Post_Generation_Limiter(
                $container->make(AIPS_Config::class),
                $container->make(AIPS_Logger_Interface::class),
                $container->make(AIPS_Notifications_Repository_Interface::class)
            );
        });

        $container->singleton(AIPS_AI_Provider_Interface::class, function( $container ) {
            return AIPS_AI_Provider_Factory::create();
        });

        $container->singleton(AIPS_AI_Service::class, function( $container ) {
            return new AIPS_AI_Service(
                provider: $container->make(AIPS_AI_Provider_Interface::class)
            );
        });

        $container->singleton(AIPS_AI_Service_Interface::class, function( $container ) {
            return $container->make(AIPS_AI_Service::class);
        });

        // Cron core layer: declarative registry + WP-Cron manager (issue #2369)
        // and scheduling backend adapter (issue #2375).
        $container->singleton(AIPS_Cron_Registry::class, function( $container ) {
            return AIPS_Cron_Registry::instance();
        });

        $container->singleton(AIPS_Cron_Manager::class, function( $container ) {
            return new AIPS_Cron_Manager( $container->make(AIPS_Cron_Registry::class) );
        });

        $container->singleton(AIPS_Cron_Backend_Interface::class, function( $container ) {
            return AIPS_Cron_Backend_Resolver::resolve( $container->make(AIPS_Cron_Manager::class) );
        });

        // Background job infrastructure (issue #2376)
        $container->singleton(AIPS_Job_Registry::class, function( $container ) {
            return new AIPS_Job_Registry();
        });

        $container->singleton(AIPS_Job_Repository::class, function( $container ) {
            return new AIPS_Job_Repository();
        });

        $container->singleton(AIPS_Job_Manager::class, function( $container ) {
            return new AIPS_Job_Manager(
                $container->make(AIPS_Job_Registry::class),
                $container->make(AIPS_Job_Repository::class),
                $container->make(AIPS_Cron_Manager::class),
                $container->make(AIPS_Logger_Interface::class),
                $container->make(AIPS_Cron_Backend_Interface::class)
            );
        });

        // Universal Generation Strategy & Component Framework
        $container->singleton(AIPS_Generation_Component_Registry::class, function( $container ) {
            $registry = new AIPS_Generation_Component_Registry();
            $registry->register_default_post_components();
            $registry->register_default_topic_components();
            $registry->register_default_persona_components();
            $registry->register_default_campaign_components();
            $registry->register_default_research_components();
            $registry->register_default_taxonomy_components();
            $registry->register_default_planner_components();
            $registry->register_default_enrichment_components();
            $registry->register_default_ai_assistance_components();
            return $registry;
        });

        $container->singleton(AIPS_Post_Generation_Strategy::class, function( $container ) {
            return new AIPS_Post_Generation_Strategy(
                $container->make(AIPS_Generation_Component_Registry::class),
                null,
                null,
                $container->make(AIPS_History_Service_Interface::class),
                $container->make(AIPS_Logger_Interface::class)
            );
        });

        $container->singleton(AIPS_Topic_Generation_Strategy::class, function( $container ) {
            return new AIPS_Topic_Generation_Strategy(
                $container->make(AIPS_Generation_Component_Registry::class),
                $container->make(AIPS_AI_Service_Interface::class),
                $container->make(AIPS_Logger_Interface::class),
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                $container->make(AIPS_History_Service_Interface::class)
            );
        });

        $container->singleton(AIPS_Author_Persona_Strategy::class, function( $container ) {
            return new AIPS_Author_Persona_Strategy(
                $container->make(AIPS_Generation_Component_Registry::class),
                $container->make(AIPS_AI_Service_Interface::class),
                $container->make(AIPS_Logger_Interface::class),
                $container->make(AIPS_History_Service_Interface::class)
            );
        });

        $container->singleton(AIPS_Campaign_Generation_Strategy::class, function( $container ) {
            return new AIPS_Campaign_Generation_Strategy(
                $container->make(AIPS_Generation_Component_Registry::class),
                $container->make(AIPS_AI_Service_Interface::class),
                $container->make(AIPS_Logger_Interface::class),
                $container->make(AIPS_History_Service_Interface::class)
            );
        });

        $container->singleton(AIPS_Research_Generation_Strategy::class, function( $container ) {
            return new AIPS_Research_Generation_Strategy(
                $container->make(AIPS_Generation_Component_Registry::class),
                $container->make(AIPS_AI_Service_Interface::class),
                $container->make(AIPS_Logger_Interface::class)
            );
        });

        $container->singleton(AIPS_Taxonomy_Generation_Strategy::class, function( $container ) {
            return new AIPS_Taxonomy_Generation_Strategy(
                $container->make(AIPS_Generation_Component_Registry::class),
                $container->make(AIPS_AI_Service_Interface::class)
            );
        });

        $container->singleton(AIPS_Planner_Topic_Strategy::class, function( $container ) {
            return new AIPS_Planner_Topic_Strategy(
                $container->make(AIPS_Generation_Component_Registry::class)
            );
        });

        $container->singleton(AIPS_Consolidation_Generation_Strategy::class, function( $container ) {
            return new AIPS_Consolidation_Generation_Strategy(
                $container->make(AIPS_Generation_Component_Registry::class),
                $container->make(AIPS_AI_Service_Interface::class)
            );
        });

        $container->singleton(AIPS_Content_Audit_Strategy::class, function( $container ) {
            return new AIPS_Content_Audit_Strategy(
                $container->make(AIPS_Generation_Component_Registry::class),
                $container->make(AIPS_AI_Service_Interface::class)
            );
        });

        $container->singleton(AIPS_AI_Assistance_Strategy::class, function( $container ) {
            return new AIPS_AI_Assistance_Strategy(
                $container->make(AIPS_Generation_Component_Registry::class),
                $container->make(AIPS_AI_Service_Interface::class)
            );
        });

        $container->singleton(AIPS_Component_Regeneration_Coordinator::class, function( $container ) {
            return new AIPS_Component_Regeneration_Coordinator(
                $container->make(AIPS_Generation_Component_Registry::class),
                null,
                $container->make(AIPS_History_Repository_Interface::class)
            );
        });

        $container->singleton(AIPS_Schedule_Repository::class, function( $container ) {
            return AIPS_Schedule_Repository::instance();
        });

        $container->singleton(AIPS_Schedule_Repository_Interface::class, function( $container ) {
            return $container->make(AIPS_Schedule_Repository::class);
        });

        // Register AIPS_DB_Prune_Repository and AIPS_DB_Prune_Service
        $container->singleton(AIPS_DB_Prune_Repository::class, function( $container ) {
            return AIPS_DB_Prune_Repository::instance();
        });

        $container->singleton(AIPS_DB_Prune_Service::class, function( $container ) {
            return AIPS_DB_Prune_Service::instance();
        });

        // Register AIPS_Template_Repository
        $container->singleton(AIPS_Template_Repository::class, function( $container ) {
            return AIPS_Template_Repository::instance();
        });

        // Register AIPS_System_Diagnostics_Service
        $container->singleton(AIPS_System_Diagnostics_Service::class, function( $container ) {
            return new AIPS_System_Diagnostics_Service();
        });

        // Register AIPS_System_Status_Diagnostics_Service
        $container->singleton(AIPS_System_Status_Diagnostics_Service::class, function( $container ) {
            return new AIPS_System_Status_Diagnostics_Service();
        });

        // Register AIPS_Embeddings_Repository
        $container->singleton(AIPS_Embeddings_Repository::class, function( $container ) {
            return new AIPS_Embeddings_Repository();
        });

        // Register AIPS_Relationships_Repository
        $container->singleton(AIPS_Relationships_Repository::class, function( $container ) {
            return new AIPS_Relationships_Repository();
        });

        // Background process registry/controller (start, pause, resume, stop, Heartbeat snapshots)
        $container->singleton(AIPS_Background_Processes_Controller::class, function( $container ) {
            return new AIPS_Background_Processes_Controller();
        });

        // Jobs panel on Diagnostics → Background Processes (list, details, cancel, retry)
        $container->singleton(AIPS_Background_Jobs_Controller::class, function( $container ) {
            return new AIPS_Background_Jobs_Controller();
        });

        // Register the link index (actual <a href> links in post content)
        $container->singleton(AIPS_Link_Index_Repository::class, function( $container ) {
            return new AIPS_Link_Index_Repository();
        });

        $container->singleton(AIPS_Link_Index_Service::class, function( $container ) {
            return new AIPS_Link_Index_Service(
                $container->make(AIPS_Link_Index_Repository::class)
            );
        });

        $container->singleton(AIPS_Link_Rules_Service::class, function( $container ) {
            return new AIPS_Link_Rules_Service();
        });

        $container->singleton(AIPS_Redirects_Service::class, function( $container ) {
            return new AIPS_Redirects_Service();
        });

        $container->singleton(AIPS_Publish_Linking_Service::class, function( $container ) {
            return new AIPS_Publish_Linking_Service();
        });

        $container->singleton(AIPS_Silo_Service::class, function( $container ) {
            return new AIPS_Silo_Service();
        });

        $container->singleton(AIPS_GSC_Client::class, function( $container ) {
            return new AIPS_GSC_Client();
        });

        $container->singleton(AIPS_GSC_Keywords_Service::class, function( $container ) {
            return new AIPS_GSC_Keywords_Service($container->make(AIPS_GSC_Client::class));
        });

        $container->singleton(AIPS_Link_Clicks_Repository::class, function( $container ) {
            return new AIPS_Link_Clicks_Repository();
        });

        $container->singleton(AIPS_Link_Click_Tracking_Service::class, function( $container ) {
            return new AIPS_Link_Click_Tracking_Service(null, $container->make(AIPS_Link_Clicks_Repository::class));
        });

        $container->singleton(AIPS_Autolink_Run_Service::class, function( $container ) {
            return new AIPS_Autolink_Run_Service(
                $container->make(AIPS_Inbound_Links_Service::class),
                $container->make(AIPS_Link_Index_Service::class)
            );
        });

        $container->singleton(AIPS_Inbound_Links_Service::class, function( $container ) {
            return new AIPS_Inbound_Links_Service(
                null,
                $container->make(AIPS_Link_Index_Service::class),
                $container->make(AIPS_Relationships_Repository::class)
            );
        });

        // Register AIPS_Embeddings_Service
        $container->singleton(AIPS_Embeddings_Service::class, function( $container ) {
            return new AIPS_Embeddings_Service(
                $container->make(AIPS_AI_Service_Interface::class),
                $container->make(AIPS_Logger_Interface::class)
            );
        });

        // Register AIPS_Content_Indexer_Service
        $container->singleton(AIPS_Content_Indexer_Service::class, function( $container ) {
            return new AIPS_Content_Indexer_Service(
                $container->make(AIPS_Embeddings_Repository::class),
                $container->make(AIPS_Relationships_Repository::class),
                $container->make(AIPS_Embeddings_Service::class),
                $container->make(AIPS_History_Service_Interface::class),
                $container->make(AIPS_Logger_Interface::class),
                $container->make(AIPS_Config::class),
                $container->has(AIPS_Author_Topics_Repository::class) ? $container->make(AIPS_Author_Topics_Repository::class) : new AIPS_Author_Topics_Repository()
            );
        });

        // Register AIPS_Related_Posts_Service
        $container->singleton(AIPS_Related_Posts_Service::class, function( $container ) {
            return new AIPS_Related_Posts_Service(
                $container->make(AIPS_Relationships_Repository::class),
                $container->make(AIPS_Embeddings_Repository::class),
                null,
                $container->make(AIPS_Config::class)
            );
        });

        // Register AIPS_Deduplication_Service
        $container->singleton(AIPS_Deduplication_Service::class, function( $container ) {
            return new AIPS_Deduplication_Service(
                $container->make(AIPS_Embeddings_Repository::class),
                $container->make(AIPS_Relationships_Repository::class),
                $container->make(AIPS_Embeddings_Service::class),
                $container->make(AIPS_Config::class),
                $container->make(AIPS_Logger_Interface::class)
            );
        });

        // Register AIPS_Similarity_Evaluator
        $container->singleton(AIPS_Similarity_Evaluator::class, function( $container ) {
            return new AIPS_Similarity_Evaluator(
                $container->make(AIPS_Config::class)
            );
        });
        // Register AIPS_Post_Insights_Repository
        $container->singleton(AIPS_Post_Insights_Repository::class, function( $container ) {
            return new AIPS_Post_Insights_Repository();
        });

        // Register AIPS_Post_Insights_Controller
        $container->singleton(AIPS_Post_Insights_Controller::class, function( $container ) {
            return new AIPS_Post_Insights_Controller();
        });

        // Register Affiliate Links Repositories & Services
        $container->singleton(AIPS_Affiliate_Links_Repository::class, function( $container ) {
            return new AIPS_Affiliate_Links_Repository();
        });

        $container->singleton(AIPS_Affiliate_Link_Suggestions_Repository::class, function( $container ) {
            return new AIPS_Affiliate_Link_Suggestions_Repository();
        });

        $container->singleton(AIPS_Affiliate_Links_Service::class, function( $container ) {
            return new AIPS_Affiliate_Links_Service(
                $container->make(AIPS_Affiliate_Links_Repository::class),
                $container->make(AIPS_Logger_Interface::class)
            );
        });

        $container->singleton(AIPS_Affiliate_Link_Inserter_Service::class, function( $container ) {
            return new AIPS_Affiliate_Link_Inserter_Service(
                $container->make(AIPS_AI_Service_Interface::class),
                $container->make(AIPS_Logger_Interface::class)
            );
        });

        // Register repositories needed for post lifecycle operations
        $container->singleton(AIPS_Internal_Links_Repository::class, function( $container ) {
            return new AIPS_Internal_Links_Repository();
        });

        $container->singleton(AIPS_Author_Topic_Logs_Repository::class, function( $container ) {
            return new AIPS_Author_Topic_Logs_Repository();
        });

        $container->singleton(AIPS_Redirects_Repository::class, function( $container ) {
            return new AIPS_Redirects_Repository();
        });

        // Register AIPS_Post_Cleanup_Service
        $container->singleton(AIPS_Post_Cleanup_Service::class, function( $container ) {
            return new AIPS_Post_Cleanup_Service(
                $container->make(AIPS_Embeddings_Repository::class),
                $container->make(AIPS_Relationships_Repository::class),
                $container->make(AIPS_Internal_Links_Repository::class),
                $container->make(AIPS_Link_Index_Service::class),
                $container->make(AIPS_Link_Click_Tracking_Service::class),
                $container->make(AIPS_History_Repository::class),
                $container->make(AIPS_Redirects_Service::class),
                $container->make(AIPS_Author_Topic_Logs_Repository::class),
                $container->make(AIPS_Logger::class)
            );
        });
    }

    /**
     * Register thin lazy-resolving wp_ajax_* hooks for all actions in the registry.
     *
     * Each closure registered at priority 5 removes itself and then constructs the
     * correct controller (which registers its own handler at the default priority 10).
     * WordPress continues iterating priorities after priority 5 completes, so the
     * controller's handler at priority 10 fires automatically on the same request.
     *
     * This satisfies WordPress's requirement that wp_ajax_* hooks are added during
     * the init phase while deferring controller construction to request time, so
     * only one controller is constructed per AJAX request.
     *
     * Used as a fallback in boot_ajax() when an action is not found in the registry.
     *
     * @return void
     */
    private function register_lazy_ajax_hooks() {
        foreach (AIPS_Ajax_Registry::all_actions() as $action) {
            // $resolver is set to null first so the closure can capture it by reference
            // and call remove_action() on itself — PHP requires the variable to exist
            // before the closure is assigned.
            $resolver = null;
            $resolver = function() use ($action, &$resolver) {
                // Remove this resolver before constructing the controller so that
                // if do_action('wp_ajax_' . $action) is re-entered (e.g. via a
                // recursive call or test scaffolding) the closure does not fire twice.
                remove_action('wp_ajax_' . $action, $resolver, 5);

                $controller_class = AIPS_Ajax_Registry::get_controller_for($action);
                if ($controller_class && class_exists($controller_class)) {
                    // Intentionally not capturing the return value: each controller
                    // registers its own wp_ajax_{$action} handler at priority 10 as
                    // a constructor side-effect.  WordPress will invoke that handler
                    // as the next hook priority in this same wp_ajax_{$action} cycle.
                    new $controller_class();
                }
            };
            add_action('wp_ajax_' . $action, $resolver, 5);
        }
    }

    /**
     * Initialize plugin runtime.
     *
     * Dispatches to the appropriate context-specific boot method based on the
     * current request type, ensuring only the subsystems required for that
     * context are instantiated.
     *
     * @return void
     */
    public function init() {
        $this->boot_common();

        if (wp_doing_cron()) {
            $this->boot_cron();
        } elseif (wp_doing_ajax()) {
            $this->boot_ajax();
        } elseif (is_admin()) {
            $this->boot_admin();
        } else {
            $this->boot_frontend();

            // `wp cron event run` defines DOING_CRON only when an event runs, which
            // is after this dispatch, so WP-CLI needs the cron handlers and the
            // restore of missing events as well (issue #2634).
            if (defined('WP_CLI') && WP_CLI) {
                $this->boot_cron();
            }
        }
    }

    /**
     * Boot subsystems required in every request context.
     *
     * Loads text domain, registers container bindings, and registers the
     * Source Group taxonomy. Called before any context-specific boot method.
     *
     * @return void
     */
    private function boot_common() {
        load_plugin_textdomain('ai-post-scheduler', false, dirname(AIPS_PLUGIN_BASENAME) . '/languages');

        add_filter('wp_kses_allowed_html', array('AIPS_Post_Images_Service', 'allow_figure_attributes'), 10, 2);

        // Register initial container bindings for core singletons.
        $this->register_container_bindings();

        // Reconcile source scheduling in every request, including upgrades without activation.
        AIPS_Sources_Cron::instance();
        AIPS_Sources_Maintenance::instance();

        // Register the Source Group taxonomy (not attached to any post type).
        register_taxonomy(
            'aips_source_group',
            array(),
            array(
                'labels'            => array(
                    'name'              => __('Source Groups', 'ai-post-scheduler'),
                    'singular_name'     => __('Source Group', 'ai-post-scheduler'),
                    'add_new_item'      => __('Add New Source Group', 'ai-post-scheduler'),
                    'edit_item'         => __('Edit Source Group', 'ai-post-scheduler'),
                    'new_item'          => __('New Source Group', 'ai-post-scheduler'),
                    'not_found'         => __('No source groups found.', 'ai-post-scheduler'),
                ),
                'hierarchical'      => false,
                'show_ui'           => false,
                'show_in_nav_menus' => false,
                'show_in_rest'      => false,
                'public'            => false,
                'rewrite'           => false,
                'query_var'         => false,
            )
        );

        // Integration bridge: listens for 'aips_post_generated' and
        // 'aips_template_changed' in every request context (cron and AJAX
        // both trigger generation). Registered as lazy closures rather than
        // an eagerly-constructed object — AIPS_Integration_Manager resolves
        // AIPS_AI_Service (and, through it, AIPS_Resilience_Service, whose
        // constructor reads a transient) via the container, which is not
        // lazy, so constructing it here would do real work on every request
        // even when no post is ever generated.
        add_action('aips_post_generated', function ($post_id, $template_or_context, $history_id, $context) {
            (new AIPS_Integration_Manager())->handle_post_generated($post_id, $template_or_context, $history_id, $context);
        }, 10, 4);
        add_action('aips_template_changed', function ($args) {
            (new AIPS_Integration_Manager())->handle_template_deleted($args);
        });

        // Continuous semantic indexing: automatically index published posts and refresh relationships
        add_action('save_post', function ($post_id, $post) {
            if (!is_object($post) || !isset($post->post_status)) {
                return;
            }
            AIPS_Container::get_instance()->make(AIPS_Content_Indexer_Service::class)->on_post_save($post_id, $post);
        }, 10, 2);

        // Link index: record the links each published post contains, and turn
        // links to a deleted post into broken internal links.
        add_action('save_post', function ($post_id, $post) {
            if (!is_object($post) || !isset($post->post_status)) {
                return;
            }
            AIPS_Container::get_instance()->make(AIPS_Link_Index_Service::class)->on_post_save($post_id, $post);
        }, 20, 2);

        add_action('before_delete_post', function ($post_id) {
            AIPS_Container::get_instance()->make(AIPS_Post_Cleanup_Service::class)->on_before_delete_post($post_id);
        });

        // Silos: keep the link index and the "In this guide" cache in step with
        // pillar, cluster and settings changes (see AIPS_Silo_Service).
        AIPS_Container::get_instance()->make(AIPS_Silo_Service::class)->register_common_hooks();

        // Enforce post generation ceilings in cron, AJAX, and admin contexts.
        AIPS_Container::get_instance()->make(AIPS_Post_Generation_Limiter::class)->init();

        // Generation-time linking: when an AIPS post goes live, link older
        // related posts to it in the background (see AIPS_Publish_Linking_Service).
        add_action('transition_post_status', function ($new_status, $old_status, $post) {
            if ($new_status === 'publish' && $old_status !== 'publish') {
                AIPS_Container::get_instance()->make(AIPS_Publish_Linking_Service::class)->on_transition($new_status, $old_status, $post);
            }
        }, 20, 3);

        add_action('aips_post_generated', function ($post_id) {
            AIPS_Container::get_instance()->make(AIPS_Publish_Linking_Service::class)->on_generated($post_id);
        }, 20);

        AIPS_Post_Review_Repository::register_cache_hooks();
        AIPS_Repository_Cache_Config::register_posts_version_hook();
        AIPS_Offer_Match_Index_Service::register_hooks();

        add_action('aips_migrate_history_has_context', function () {
            (new AIPS_DB_Migrations())->migrate_to_3_11_3();
        });

        add_action(AIPS_DB_Migrations::HISTORY_INDEX_RETRY_HOOK, function () {
            (new AIPS_DB_Migrations())->migrate_performance_audit_indexes();
        });

        // Re-qualify a post for generation-time linking on its next save, once
        // an earlier pass's "already linked" flag is cleared (see on_run_undone()
        // below) — a plain save doesn't fire transition_post_status when the
        // post was already published.
        add_action('save_post', function ($post_id, $post) {
            AIPS_Container::get_instance()->make(AIPS_Publish_Linking_Service::class)->on_saved($post_id, $post);
        }, 20, 2);

        // Undoing an auto-link run clears the one-time "already linked" flag
        // for a publish-linking run, so the post can be linked again.
        add_action('aips_autolink_run_undone', function ($run) {
            AIPS_Container::get_instance()->make(AIPS_Publish_Linking_Service::class)->on_run_undone($run);
        });

        // Cron hooks that must be dispatchable in every request context (so a
        // WP-CLI or "run now" invocation is handled, not consumed with no
        // callback): the pending-indexer-queue worker and the background-process
        // tick. Dispatch closures are defined centrally in AIPS_Cron_Registry
        // and registered lazily via the manager (issue #2369).
        AIPS_Container::get_instance()->make(AIPS_Cron_Manager::class)->register_dispatch_handlers('common');

        // Event-driven schedule reconciliation for the two leaf-scheduled
        // recurring jobs (issue #2369). These fire only when the relevant
        // option actually changes, so the heavy services are constructed on a
        // real transition rather than on every request. boot_admin() keeps a
        // lightweight drift-safety reconcile as a backstop.
        $reconcile_duplicate_scan = function () {
            (new AIPS_Duplicate_Group_Service())->ensure_schedule();
        };
        add_action('update_option_aips_duplicate_scan_schedule', $reconcile_duplicate_scan);
        add_action('add_option_aips_duplicate_scan_schedule', $reconcile_duplicate_scan);
        add_action('delete_option_aips_duplicate_scan_schedule', $reconcile_duplicate_scan);

        $reconcile_gsc_sync = function () {
            AIPS_Container::get_instance()->make(AIPS_GSC_Keywords_Service::class)->ensure_schedule();
        };
        foreach (array(AIPS_GSC_Client::CREDENTIALS_OPTION, AIPS_GSC_Client::PROPERTY_OPTION) as $gsc_option) {
            add_action('update_option_' . $gsc_option, $reconcile_gsc_sync);
            add_action('add_option_' . $gsc_option, $reconcile_gsc_sync);
            add_action('delete_option_' . $gsc_option, $reconcile_gsc_sync);
        }

        // Background processes: answer Heartbeat polls from the admin bar and
        // admin pages. Heartbeat requests are AJAX, so this must live here
        // rather than in boot_admin().
        add_filter('heartbeat_received', function ($response, $data) {
            if (empty($data['aips_bg'])) {
                return $response;
            }
            return AIPS_Container::get_instance()->make(AIPS_Background_Processes_Controller::class)->on_heartbeat_received($response, $data);
        }, 10, 2);

        // Content Intelligence: every open tab follows the scan over Heartbeat,
        // whichever tab is running it.
        add_filter('heartbeat_received', function ($response, $data) {
            if (empty($data['aips_indexer']) || !current_user_can('manage_options')) {
                return $response;
            }
            $post_types = (array) AIPS_Config::get_instance()->get_option('aips_indexer_post_types', array('post'));
            $response['aips_indexer'] = AIPS_Container::get_instance()->make(AIPS_Content_Indexer_Service::class)->get_live_state($post_types);
            return $response;
        }, 10, 2);

        // Link Report: follow backfill progress over Heartbeat instead of 5s AJAX polling.
        add_filter('heartbeat_received', function ($response, $data) {
            if (empty($data['aips_link_report']) || !current_user_can('manage_options')) {
                return $response;
            }
            $response['aips_link_report'] = array(
                'backfill' => AIPS_Container::get_instance()->make(AIPS_Link_Index_Service::class)->get_backfill_status(),
            );
            return $response;
        }, 10, 2);

        // Related Posts Frontend integration (content filter, shortcode, block)
        // Registers hooks without eagerly instantiating AIPS_Related_Posts_Service / AIPS_AI_Service.
        new AIPS_Related_Posts_Frontend();

        // Custom cron intervals (fifteen_minutes, every_2_hours, etc.) must be available
        // in every request context so wp_schedule_event recognizes them.
        add_filter('cron_schedules', function($schedules) {
            return AIPS_Scheduler::instance()->add_cron_intervals($schedules);
        });
    }

    /**
     * Boot subsystems required only during WP-Cron execution.
     *
     * Registers cron hook callbacks as closures that resolve the singleton
     * instance at runtime (when WordPress fires the event). This means that
     * a cron request dispatched for, say, aips_generate_author_topics will only
     * ever instantiate AIPS_Author_Topics_Scheduler — the other scheduler
     * objects are never constructed unless their own hooks fire in the same run.
     *
     * Also boots the notification event handler (for generation-failure and quota
     * alerts fired from cron) and the partial-generation reconciler
     * (save_post fires when cron creates posts).
     *
     * @return void
     */
    private function boot_cron() {
        // Lazy cron-hook dispatch: the registry maps each plugin cron hook to a
        // Register lazy cron dispatch handlers via AIPS_Cron_Manager.
        $cron_manager = AIPS_Container::get_instance()->make(AIPS_Cron_Manager::class);
        $cron_manager->register_dispatch_handlers('cron');

        // Any site event triggers this request, so the plugin's own recurring
        // events come back even when nobody opens an admin page (issue #2634).
        $cron_manager->restore_missing_recurring_events();

        // Research controller registers the aips_scheduled_research cron hook.
        new AIPS_Research_Controller();

        // Notification event handler receives generation-failure/quota alerts
        // from cron and registers the aips_notification_rollups dispatch.
        new AIPS_Notifications();

        // Reconciler's save_post hook fires when cron creates or updates posts.
        new AIPS_Partial_Generation_State_Reconciler();

        // Post-save affiliate link injection fallback only when generation-time
        // handling did not already evaluate the context (and opt-in is not disabled).
        add_action('aips_post_generated', function($post_id, $template_or_context = null, $history_id = 0, $context = null) {
            if ($context instanceof AIPS_Generation_Context) {
                return;
            }
            $service = AIPS_Container::get_instance()->makeIfExists(AIPS_Affiliate_Links_Service::class, AIPS_Affiliate_Links_Service::class);
            $service->inject_for_post(absint($post_id));
        }, 10, 4);
    }

    /**
     * Boot subsystems required only during an admin AJAX request.
     *
     * Resolves and instantiates only the single controller class mapped to the
     * current AJAX action in the registry.
     *
     * For plugin-owned actions (those starting with "aips_") that are not yet
     * registered in the registry, a lazy-resolving fallback is used so that
     * newly added controllers are still dispatched correctly.
     *
     * Non-plugin actions (from other plugins or WordPress core) are ignored
     * entirely — registering 100+ wp_ajax_* hooks for an action this plugin does
     * not own would be a performance regression rather than an improvement.
     *
     * @return void
     */
    private function boot_ajax() {
        $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';

        $controller_class = AIPS_Ajax_Registry::get_controller_for($action);
        if ($controller_class && class_exists($controller_class)) {
            // Constructing the controller registers its wp_ajax_* hooks; WordPress
            // will dispatch the matching action automatically after init completes.
            new $controller_class();
            return;
        }

        // Only fall back to lazy-hook registration for plugin-owned actions that
        // are not yet in the registry (e.g. a newly added controller). Actions
        // from other plugins or WordPress core are ignored.
        if (strncmp($action, 'aips_', 5) === 0) {
            $this->register_lazy_ajax_hooks();
        }
    }

    /**
     * Boot subsystems required for admin (non-AJAX) page views.
     *
     * Registers the admin menu, enqueues assets, initializes settings and
     * onboarding, adds the admin toolbar node, and binds the notification event
     * handler and partial-generation reconciler. All page-specific AJAX
     * controllers are intentionally omitted here; they are resolved on demand
     * via boot_ajax() when an AJAX request arrives.
     *
     * @return void
     */
    private function boot_admin() {
        new AIPS_Admin_Menu();
        new AIPS_Admin_Assets();
        new AIPS_Settings();
        new AIPS_Onboarding_Wizard();

        // Toolbar node is visible on WP admin pages as well as the frontend.
        new AIPS_Admin_Bar();

        // Notification event handler listens for plugin-level events on admin pages.
        new AIPS_Notifications();

        // Reconciler's save_post hook fires on post-save actions initiated from admin.
        new AIPS_Partial_Generation_State_Reconciler();

        // Native WordPress post list/editor History links for plugin containers.
        new AIPS_Post_History_UI();

        // "Internal Links" panel in the Classic and Block editors.
        new AIPS_Internal_Links_Editor_Panel();

        // Native "AI Edit" in the Classic and Block editors.
        new AIPS_Editor_Assets();

        // Lightweight drift-safety reconcile for recurring + leaf-scheduled
        // crons. Replaces the unconditional ensure_schedule() object
        // construction that previously ran on every admin request: the heavy
        // duplicate-scan / Search Console services are only instantiated when
        // there is actually something to reconcile (issue #2369). Routine
        // enable/disable/connect transitions are handled by the event-driven
        // reconcile hooks registered in boot_common().
        AIPS_Container::get_instance()->make(AIPS_Cron_Manager::class)->reconcile_admin_schedules();

        // AIPS_Internal_Links_Controller is constructed lazily in
        // AIPS_Automations_Controller when its admin tab renders (and on demand
        // via boot_ajax() for AJAX requests), avoiding 7 service/repo
        // instantiations on unrelated core admin pages.

        // Ensure Seeder admin hooks are registered when developer mode is enabled
        // so the Seeder JS will be enqueued on the Dev Tools diagnostics tab.
        if ( AIPS_Config::get_instance()->get_option('aips_developer_mode') ) {
            // Lazy instantiate the Seeder admin class so its admin_enqueue_scripts
            // hook is available on Diagnostics/Dev Tools pages.
            new AIPS_Seeder_Admin();
        }

        // Post Insights controller for editor metabox and post list column.
        new AIPS_Post_Insights_Controller();
    }

    /**
     * Boot subsystems required only for frontend (non-admin) page loads.
     *
     * Creates the admin toolbar node for users with manage_options capability.
     * No schedulers, controllers, or admin-only subsystems are instantiated here.
     *
     * @return void
     */
    private function boot_frontend() {
        new AIPS_Admin_Bar();

        // Keyword link rules are applied when posts are displayed (after
        // blocks render, before shortcodes and the Related Posts block).
        add_filter('the_content', function ($content) {
            return AIPS_Container::get_instance()->make(AIPS_Link_Rules_Service::class)->filter_content($content);
        }, 9);

        // Silo pillars get an "In this guide" list of their articles when
        // displayed (or where the [aips_silo_guide] shortcode is placed).
        AIPS_Container::get_instance()->make(AIPS_Silo_Service::class)->register_frontend_hooks();

        // Redirects AIPS serves itself (when no redirect plugin handles them).
        // Runs early so it wins over canonical redirects and 404 handling.
        add_action('template_redirect', function () {
            AIPS_Container::get_instance()->make(AIPS_Redirects_Service::class)->maybe_redirect();
        }, 1);

        // Internal link click tracking (opt-in): tags content links and
        // registers the aips/v1/link-click beacon endpoint.
        AIPS_Container::get_instance()->make(AIPS_Link_Click_Tracking_Service::class)->register_frontend();

        // Monetization tracking: ad impression beacon + click attribution for
        // cloaked affiliate offers and image-ad links served via /go/.
        (new AIPS_Monetization_Tracking_Service())->register_frontend();

        // ads.txt (opt-in): answers an exact GET/HEAD /ads.txt on parse_request,
        // before WordPress queries posts, sends 404 headers or runs canonical
        // redirects. Does nothing until the admin turns serving on.
        (new AIPS_Ads_Txt_Service())->register_frontend();

        // Product/Offer JSON-LD for deal and review posts with product custom
        // fields (issue #2480). Suppressible via `aips_output_product_jsonld`.
        (new AIPS_Schema_Jsonld_Service())->register_frontend();
    }
}

/**
 * Initialize and return the plugin singleton.
 *
 * @return AI_Post_Scheduler
 */
function aips_init() {
    return AI_Post_Scheduler::get_instance();
}

add_action('plugins_loaded', 'aips_init', 5);

/**
 * Tell Query Monitor that files under the real (symlink-resolved) plugin
 * directory belong to this plugin, not WordPress Core.
 *
 * When the plugin directory is a symlink, PHP's debug_backtrace() returns the
 * real path (e.g. C:/Projects/.../ai-post-scheduler) which does not start with
 * WP_PLUGIN_DIR, so QM falls back to "WordPress Core".
 *
 * The three companion filters together register the resolved path and map the
 * custom key back to TYPE_PLUGIN with the correct plugin-slug context so that
 * QM shows "Plugin: ai-post-scheduler" in the Component column.
 */
add_filter('qm/component_dirs', function( array $dirs ) {
    $real = realpath( AIPS_PLUGIN_DIR );
    if ( false === $real ) {
        return $dirs;
    }

    $real = rtrim( str_replace( '\\', '/', $real ), '/' );

    // Compare against the canonical WordPress plugins path, not AIPS_PLUGIN_DIR.
    // In symlinked installs plugin_dir_path(__FILE__) can already be resolved.
    $expected = rtrim( str_replace( '\\', '/', WP_PLUGIN_DIR . '/ai-post-scheduler' ), '/' );

    // Only add when the real path differs from the canonical WP plugin path
    // (i.e. a symlink is in use). Using a namespaced key avoids overwriting
    // QM's built-in 'plugin' entry which is appended after this filter runs.
    if ( $real !== $expected ) {
        $dirs['plugin:ai-post-scheduler'] = $real;
    }

    return $dirs;
});

// Map the custom dir-key type back to TYPE_PLUGIN so QM shows the correct
// component class and name rather than falling into the "unknown" branch.
add_filter('qm/component_type/plugin:ai-post-scheduler', function() {
    return 'plugin';
});

// Supply the plugin slug as the context so the component name becomes
// "Plugin: ai-post-scheduler" instead of "Plugin: plugin:ai-post-scheduler".
add_filter('qm/component_context/plugin', function( $context, $file ) {
    $real = realpath( AIPS_PLUGIN_DIR );
    
    if ( false === $real || ! is_string( $file ) ) {
        return $context;
    }

    $real = rtrim( str_replace( '\\', '/', $real ), '/' );
    $file = str_replace( '\\', '/', $file );

    if ( 0 === strpos( $file, $real . '/' ) || $file === $real ) {
        return 'ai-post-scheduler';
    }

    return $context;
}, 10, 2);

/**
 * Activation hook callback.
 *
 * @return void
 */
function aips_activate_callback() {
    AI_Post_Scheduler::get_instance()->activate();
}

register_activation_hook(__FILE__, 'aips_activate_callback');

/**
 * Deactivation hook callback.
 *
 * @return void
 */
function aips_deactivate_callback() {
    AI_Post_Scheduler::get_instance()->deactivate();
}

register_deactivation_hook(__FILE__, 'aips_deactivate_callback');

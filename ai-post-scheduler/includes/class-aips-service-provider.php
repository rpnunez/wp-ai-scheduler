<?php
/**
 * Service Provider
 *
 * Central composition root for registering AIPS_Container singleton bindings,
 * interface aliases, and factory-wired services.
 *
 * @package AI_Post_Scheduler
 * @since 3.7.25
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Service_Provider
 *
 * Registers plugin bindings in AIPS_Container.
 */
class AIPS_Service_Provider {

	/**
	 * Zero-argument singleton classes that share one instance per request.
	 *
	 * @var array<int, string>
	 */
	private static $zero_arg_singletons = array(
		AIPS_Job_Registry::class,
		AIPS_Job_Repository::class,
		AIPS_System_Diagnostics_Service::class,
		AIPS_System_Status_Diagnostics_Service::class,
		AIPS_Embeddings_Repository::class,
		AIPS_Relationships_Repository::class,
		AIPS_Background_Processes_Controller::class,
		AIPS_Background_Jobs_Controller::class,
		AIPS_Link_Index_Repository::class,
		AIPS_Link_Rules_Service::class,
		AIPS_Redirects_Service::class,
		AIPS_Publish_Linking_Service::class,
		AIPS_Silo_Service::class,
		AIPS_GSC_Client::class,
		AIPS_Link_Clicks_Repository::class,
		AIPS_Post_Insights_Repository::class,
		AIPS_Post_Insights_Controller::class,
		AIPS_Affiliate_Links_Repository::class,
		AIPS_Affiliate_Link_Suggestions_Repository::class,
		AIPS_Internal_Links_Repository::class,
		AIPS_Author_Topic_Logs_Repository::class,
		AIPS_Redirects_Repository::class,
	);

	/**
	 * Register all plugin bindings in the given container.
	 *
	 * @param AIPS_Container $container Container instance to populate.
	 * @return void
	 */
	public static function register(AIPS_Container $container) {
		self::register_static_singletons($container);
		self::register_interface_aliases($container);
		self::register_zero_arg_singletons($container);
		self::register_factory_services($container);
		self::register_generation_strategies($container);
	}

	/**
	 * Register classes that manage their own static ::instance() / ::get_instance().
	 *
	 * @param AIPS_Container $container Container instance.
	 * @return void
	 */
	private static function register_static_singletons(AIPS_Container $container) {
		$container->singleton(AIPS_Config::class, function() {
			return AIPS_Config::get_instance();
		});

		$instance_singletons = array(
			AIPS_Settings_Registry::class,
			AIPS_History_Repository::class,
			AIPS_History_Analytics_Repository::class,
			AIPS_History_Error_Repository::class,
			AIPS_History_Maintenance_Repository::class,
			AIPS_History_Service::class,
			AIPS_Notifications_Repository::class,
			AIPS_Logger::class,
			AIPS_Cron_Registry::class,
			AIPS_Schedule_Repository::class,
			AIPS_DB_Prune_Repository::class,
			AIPS_DB_Prune_Service::class,
			AIPS_Template_Repository::class,
		);

		foreach ($instance_singletons as $class_name) {
			$container->singleton($class_name, function() use ($class_name) {
				return $class_name::instance();
			});
		}
	}

	/**
	 * Register interface-to-implementation aliases.
	 *
	 * @param AIPS_Container $container Container instance.
	 * @return void
	 */
	private static function register_interface_aliases(AIPS_Container $container) {
		$aliases = array(
			AIPS_History_Repository_Interface::class       => AIPS_History_Repository::class,
			AIPS_History_Service_Interface::class          => AIPS_History_Service::class,
			AIPS_Notifications_Repository_Interface::class => AIPS_Notifications_Repository::class,
			AIPS_Logger_Interface::class                   => AIPS_Logger::class,
			AIPS_AI_Service_Interface::class               => AIPS_AI_Service::class,
			AIPS_Schedule_Repository_Interface::class      => AIPS_Schedule_Repository::class,
		);

		foreach ($aliases as $interface => $concrete) {
			$container->singleton($interface, function(AIPS_Container $c) use ($concrete) {
				return $c->make($concrete);
			});
		}

		// Lazily resolved so missing AI providers do not fail during registration.
		$container->singleton(AIPS_AI_Provider_Interface::class, function() {
			return AIPS_AI_Provider_Factory::create();
		});

		$container->singleton(AIPS_Cron_Backend_Interface::class, function(AIPS_Container $c) {
			return AIPS_Cron_Backend_Resolver::resolve($c->make(AIPS_Cron_Manager::class));
		});
	}

	/**
	 * Register zero-argument singletons from the declarative list.
	 *
	 * @param AIPS_Container $container Container instance.
	 * @return void
	 */
	private static function register_zero_arg_singletons(AIPS_Container $container) {
		foreach (self::$zero_arg_singletons as $class_name) {
			$container->singleton($class_name, function() use ($class_name) {
				return new $class_name();
			});
		}
	}

	/**
	 * Register core services with explicit constructor wiring.
	 *
	 * @param AIPS_Container $container Container instance.
	 * @return void
	 */
	private static function register_factory_services(AIPS_Container $container) {
		$container->singleton(AIPS_Settings_Manager::class, function(AIPS_Container $c) {
			return new AIPS_Settings_Manager(
				$c->make(AIPS_Settings_Registry::class),
				new AIPS_Settings_Form_Renderer()
			);
		});

		$container->singleton(AIPS_Post_Generation_Limiter::class, function(AIPS_Container $c) {
			return new AIPS_Post_Generation_Limiter(
				$c->make(AIPS_Config::class),
				$c->make(AIPS_Logger_Interface::class),
				$c->make(AIPS_Notifications_Repository_Interface::class)
			);
		});

		$container->singleton(AIPS_AI_Service::class, function(AIPS_Container $c) {
			return new AIPS_AI_Service(
				provider: $c->make(AIPS_AI_Provider_Interface::class)
			);
		});

		$container->singleton(AIPS_Cron_Manager::class, function(AIPS_Container $c) {
			return new AIPS_Cron_Manager($c->make(AIPS_Cron_Registry::class));
		});

		$container->singleton(AIPS_Job_Manager::class, function(AIPS_Container $c) {
			return new AIPS_Job_Manager(
				$c->make(AIPS_Job_Registry::class),
				$c->make(AIPS_Job_Repository::class),
				$c->make(AIPS_Cron_Manager::class),
				$c->make(AIPS_Logger_Interface::class),
				$c->make(AIPS_Cron_Backend_Interface::class)
			);
		});

		$container->singleton(AIPS_Link_Index_Service::class, function(AIPS_Container $c) {
			return new AIPS_Link_Index_Service(
				$c->make(AIPS_Link_Index_Repository::class)
			);
		});

		$container->singleton(AIPS_GSC_Keywords_Service::class, function(AIPS_Container $c) {
			return new AIPS_GSC_Keywords_Service($c->make(AIPS_GSC_Client::class));
		});

		$container->singleton(AIPS_Link_Click_Tracking_Service::class, function(AIPS_Container $c) {
			return new AIPS_Link_Click_Tracking_Service(null, $c->make(AIPS_Link_Clicks_Repository::class));
		});

		$container->singleton(AIPS_Autolink_Run_Service::class, function(AIPS_Container $c) {
			return new AIPS_Autolink_Run_Service(
				$c->make(AIPS_Inbound_Links_Service::class),
				$c->make(AIPS_Link_Index_Service::class)
			);
		});

		$container->singleton(AIPS_Inbound_Links_Service::class, function(AIPS_Container $c) {
			return new AIPS_Inbound_Links_Service(
				null,
				$c->make(AIPS_Link_Index_Service::class),
				$c->make(AIPS_Relationships_Repository::class)
			);
		});

		$container->singleton(AIPS_Embeddings_Service::class, function(AIPS_Container $c) {
			return new AIPS_Embeddings_Service(
				$c->make(AIPS_AI_Service_Interface::class),
				$c->make(AIPS_Logger_Interface::class)
			);
		});

		$container->singleton(AIPS_Content_Indexer_Service::class, function(AIPS_Container $c) {
			return new AIPS_Content_Indexer_Service(
				$c->make(AIPS_Embeddings_Repository::class),
				$c->make(AIPS_Relationships_Repository::class),
				$c->make(AIPS_Embeddings_Service::class),
				$c->make(AIPS_History_Service_Interface::class),
				$c->make(AIPS_Logger_Interface::class),
				$c->make(AIPS_Config::class),
				$c->has(AIPS_Author_Topics_Repository::class) ? $c->make(AIPS_Author_Topics_Repository::class) : new AIPS_Author_Topics_Repository()
			);
		});

		$container->singleton(AIPS_Related_Posts_Service::class, function(AIPS_Container $c) {
			return new AIPS_Related_Posts_Service(
				$c->make(AIPS_Relationships_Repository::class),
				$c->make(AIPS_Embeddings_Repository::class),
				null,
				$c->make(AIPS_Config::class)
			);
		});

		$container->singleton(AIPS_Deduplication_Service::class, function(AIPS_Container $c) {
			return new AIPS_Deduplication_Service(
				$c->make(AIPS_Embeddings_Repository::class),
				$c->make(AIPS_Relationships_Repository::class),
				$c->make(AIPS_Embeddings_Service::class),
				$c->make(AIPS_Config::class),
				$c->make(AIPS_Logger_Interface::class)
			);
		});

		$container->singleton(AIPS_Similarity_Evaluator::class, function(AIPS_Container $c) {
			return new AIPS_Similarity_Evaluator(
				$c->make(AIPS_Config::class)
			);
		});

		$container->singleton(AIPS_Affiliate_Links_Service::class, function(AIPS_Container $c) {
			return new AIPS_Affiliate_Links_Service(
				$c->make(AIPS_Affiliate_Links_Repository::class),
				$c->make(AIPS_Logger_Interface::class)
			);
		});

		$container->singleton(AIPS_Affiliate_Link_Inserter_Service::class, function(AIPS_Container $c) {
			return new AIPS_Affiliate_Link_Inserter_Service(
				$c->make(AIPS_AI_Service_Interface::class),
				$c->make(AIPS_Logger_Interface::class)
			);
		});

		$container->singleton(AIPS_Post_Cleanup_Service::class, function(AIPS_Container $c) {
			return new AIPS_Post_Cleanup_Service(
				$c->make(AIPS_Embeddings_Repository::class),
				$c->make(AIPS_Relationships_Repository::class),
				$c->make(AIPS_Internal_Links_Repository::class),
				$c->make(AIPS_Link_Index_Service::class),
				$c->make(AIPS_Link_Click_Tracking_Service::class),
				$c->make(AIPS_History_Repository::class),
				$c->make(AIPS_Redirects_Service::class),
				$c->make(AIPS_Author_Topic_Logs_Repository::class),
				$c->make(AIPS_Logger::class)
			);
		});
	}

	/**
	 * Register Universal Generation Strategy & Component Framework singletons.
	 *
	 * @param AIPS_Container $container Container instance.
	 * @return void
	 */
	private static function register_generation_strategies(AIPS_Container $container) {
		$container->singleton(AIPS_Generation_Component_Registry::class, function() {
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

		$container->singleton(AIPS_Post_Generation_Strategy::class, function(AIPS_Container $c) {
			return new AIPS_Post_Generation_Strategy(
				$c->make(AIPS_Generation_Component_Registry::class),
				null,
				null,
				$c->make(AIPS_History_Service_Interface::class),
				$c->make(AIPS_Logger_Interface::class)
			);
		});

		$container->singleton(AIPS_Topic_Generation_Strategy::class, function(AIPS_Container $c) {
			return new AIPS_Topic_Generation_Strategy(
				$c->make(AIPS_Generation_Component_Registry::class),
				$c->make(AIPS_AI_Service_Interface::class),
				$c->make(AIPS_Logger_Interface::class),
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
				$c->make(AIPS_History_Service_Interface::class)
			);
		});

		$container->singleton(AIPS_Author_Persona_Strategy::class, function(AIPS_Container $c) {
			return new AIPS_Author_Persona_Strategy(
				$c->make(AIPS_Generation_Component_Registry::class),
				$c->make(AIPS_AI_Service_Interface::class),
				$c->make(AIPS_Logger_Interface::class),
				$c->make(AIPS_History_Service_Interface::class)
			);
		});

		$container->singleton(AIPS_Campaign_Generation_Strategy::class, function(AIPS_Container $c) {
			return new AIPS_Campaign_Generation_Strategy(
				$c->make(AIPS_Generation_Component_Registry::class),
				$c->make(AIPS_AI_Service_Interface::class),
				$c->make(AIPS_Logger_Interface::class),
				$c->make(AIPS_History_Service_Interface::class)
			);
		});

		$container->singleton(AIPS_Research_Generation_Strategy::class, function(AIPS_Container $c) {
			return new AIPS_Research_Generation_Strategy(
				$c->make(AIPS_Generation_Component_Registry::class),
				$c->make(AIPS_AI_Service_Interface::class),
				$c->make(AIPS_Logger_Interface::class)
			);
		});

		$container->singleton(AIPS_Taxonomy_Generation_Strategy::class, function(AIPS_Container $c) {
			return new AIPS_Taxonomy_Generation_Strategy(
				$c->make(AIPS_Generation_Component_Registry::class),
				$c->make(AIPS_AI_Service_Interface::class)
			);
		});

		$container->singleton(AIPS_Planner_Topic_Strategy::class, function(AIPS_Container $c) {
			return new AIPS_Planner_Topic_Strategy(
				$c->make(AIPS_Generation_Component_Registry::class)
			);
		});

		$container->singleton(AIPS_Consolidation_Generation_Strategy::class, function(AIPS_Container $c) {
			return new AIPS_Consolidation_Generation_Strategy(
				$c->make(AIPS_Generation_Component_Registry::class),
				$c->make(AIPS_AI_Service_Interface::class)
			);
		});

		$container->singleton(AIPS_Content_Audit_Strategy::class, function(AIPS_Container $c) {
			return new AIPS_Content_Audit_Strategy(
				$c->make(AIPS_Generation_Component_Registry::class),
				$c->make(AIPS_AI_Service_Interface::class)
			);
		});

		$container->singleton(AIPS_AI_Assistance_Strategy::class, function(AIPS_Container $c) {
			return new AIPS_AI_Assistance_Strategy(
				$c->make(AIPS_Generation_Component_Registry::class),
				$c->make(AIPS_AI_Service_Interface::class)
			);
		});

		$container->singleton(AIPS_Component_Regeneration_Coordinator::class, function(AIPS_Container $c) {
			return new AIPS_Component_Regeneration_Coordinator(
				$c->make(AIPS_Generation_Component_Registry::class),
				null,
				$c->make(AIPS_History_Repository_Interface::class)
			);
		});
	}
}

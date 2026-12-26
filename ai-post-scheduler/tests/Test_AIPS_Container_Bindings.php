<?php
/**
 * Tests for container bindings registration
 *
 * Verifies that core singletons are properly registered in the container
 * during plugin initialization.
 *
 * @package AI_Post_Scheduler
 * @since 2.4.0
 */
class Test_AIPS_Container_Bindings extends WP_UnitTestCase {

	/**
	 * @var AIPS_Container
	 */
	private $container;

	/**
	 * Set up before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->container = AIPS_Container::get_instance();
		$this->container->clear();
	}

	/**
	 * Tear down after each test.
	 */
	public function tearDown(): void {
		$this->container->clear();
		// Restore the real plugin bindings: the container is a process-wide
		// singleton, so leaving it empty (from clear() above) would break every
		// test that runs later in this process and resolves a service (e.g.
		// the save_post indexer hook).
		AI_Post_Scheduler::get_instance()->register_container_bindings();
		parent::tearDown();
	}

	/**
	 * Test that core singletons are registered.
	 */
	public function test_core_singletons_are_registered() {
		// Simulate what the plugin does during init
		$plugin = AI_Post_Scheduler::get_instance();

		// Use reflection to call the private method
		$reflection = new ReflectionClass($plugin);
		$method = $reflection->getMethod('register_container_bindings');
		$method->setAccessible(true);
		$method->invoke($plugin);

		// Verify bindings are registered
		$this->assertTrue($this->container->has(AIPS_Config::class));
		$this->assertTrue($this->container->has(AIPS_History_Repository::class));
		$this->assertTrue($this->container->has(AIPS_History_Repository_Interface::class));
		$this->assertTrue($this->container->has(AIPS_History_Service::class));
		$this->assertTrue($this->container->has(AIPS_History_Service_Interface::class));
		$this->assertTrue($this->container->has(AIPS_Notifications_Repository::class));
		$this->assertTrue($this->container->has(AIPS_Notifications_Repository_Interface::class));
		$this->assertTrue($this->container->has(AIPS_Logger::class));
		$this->assertTrue($this->container->has(AIPS_Logger_Interface::class));
		$this->assertTrue($this->container->has(AIPS_AI_Service::class));
		$this->assertTrue($this->container->has(AIPS_AI_Service_Interface::class));
		$this->assertTrue($this->container->has(AIPS_Schedule_Repository::class));
		$this->assertTrue($this->container->has(AIPS_Schedule_Repository_Interface::class));
		$this->assertTrue($this->container->has(AIPS_Template_Repository::class));
	}

	/**
	 * Test that registered bindings return singleton instances.
	 */
	public function test_registered_bindings_return_singletons() {
		// Simulate what the plugin does during init
		$plugin = AI_Post_Scheduler::get_instance();

		$reflection = new ReflectionClass($plugin);
		$method = $reflection->getMethod('register_container_bindings');
		$method->setAccessible(true);
		$method->invoke($plugin);

		// Test AIPS_Config
		$config_a = $this->container->make(AIPS_Config::class);
		$config_b = $this->container->make(AIPS_Config::class);
		$this->assertSame($config_a, $config_b);
		$this->assertSame(AIPS_Config::get_instance(), $config_a);

		// Test AIPS_History_Repository
		$repo_a = $this->container->make(AIPS_History_Repository::class);
		$repo_b = $this->container->make(AIPS_History_Repository::class);
		$this->assertSame($repo_a, $repo_b);
		$this->assertSame(AIPS_History_Repository::instance(), $repo_a);

		// Test AIPS_History_Service
		$service_a = $this->container->make(AIPS_History_Service::class);
		$service_b = $this->container->make(AIPS_History_Service::class);
		$this->assertSame($service_a, $service_b);
		$this->assertSame(AIPS_History_Service::instance(), $service_a);

		// Test AIPS_Notifications_Repository
		$notif_a = $this->container->make(AIPS_Notifications_Repository::class);
		$notif_b = $this->container->make(AIPS_Notifications_Repository::class);
		$this->assertSame($notif_a, $notif_b);

		// Test AIPS_Template_Repository
		$template_a = $this->container->make(AIPS_Template_Repository::class);
		$template_b = $this->container->make(AIPS_Template_Repository::class);
		$this->assertSame($template_a, $template_b);
		$this->assertSame(AIPS_Template_Repository::instance(), $template_a);
	}

	/**
	 * Test that all registered bindings have singleton scope.
	 */
	public function test_all_registered_bindings_have_singleton_scope() {
		// Simulate what the plugin does during init
		$plugin = AI_Post_Scheduler::get_instance();

		$reflection = new ReflectionClass($plugin);
		$method = $reflection->getMethod('register_container_bindings');
		$method->setAccessible(true);
		$method->invoke($plugin);

		$registered = $this->container->get_registered_bindings();

		// All core bindings should be singleton scope
		$this->assertEquals('singleton', $registered[AIPS_Config::class]);
		$this->assertEquals('singleton', $registered[AIPS_History_Repository::class]);
		$this->assertEquals('singleton', $registered[AIPS_History_Repository_Interface::class]);
		$this->assertEquals('singleton', $registered[AIPS_History_Service::class]);
		$this->assertEquals('singleton', $registered[AIPS_History_Service_Interface::class]);
		$this->assertEquals('singleton', $registered[AIPS_Notifications_Repository::class]);
		$this->assertEquals('singleton', $registered[AIPS_Notifications_Repository_Interface::class]);
		$this->assertEquals('singleton', $registered[AIPS_Logger::class]);
		$this->assertEquals('singleton', $registered[AIPS_Logger_Interface::class]);
		$this->assertEquals('singleton', $registered[AIPS_AI_Service::class]);
		$this->assertEquals('singleton', $registered[AIPS_AI_Service_Interface::class]);
		$this->assertEquals('singleton', $registered[AIPS_Schedule_Repository::class]);
		$this->assertEquals('singleton', $registered[AIPS_Schedule_Repository_Interface::class]);
		$this->assertEquals('singleton', $registered[AIPS_Template_Repository::class]);
	}

	/**
	 * Test that binding registration produces valid singleton bindings with no transient entries.
	 */
	public function test_binding_count_is_correct() {
		AI_Post_Scheduler::get_instance()->register_container_bindings();

		$counts = $this->container->get_binding_counts();
		$this->assertEquals(0, $counts['transient']);
		$this->assertEquals(74, $counts['singleton']);
		$this->assertEquals(74, $counts['total']);
	}

	/**
	 * Smoke test that every registered binding ID exists and all non-provider bindings resolve cleanly.
	 */
	public function test_all_registered_bindings_reference_valid_types_and_resolve() {
		AIPS_Service_Provider::register($this->container);

		$registered = $this->container->get_registered_bindings();
		$this->assertNotEmpty($registered);

		// Bindings whose factories depend on an active external AI provider plugin.
		$provider_dependent = array(
			AIPS_AI_Provider_Interface::class,
			AIPS_AI_Service::class,
			AIPS_AI_Service_Interface::class,
			AIPS_Embeddings_Service::class,
			AIPS_Content_Indexer_Service::class,
			AIPS_Deduplication_Service::class,
			AIPS_Affiliate_Link_Inserter_Service::class,
			AIPS_Topic_Generation_Strategy::class,
			AIPS_Author_Persona_Strategy::class,
			AIPS_Campaign_Generation_Strategy::class,
			AIPS_Research_Generation_Strategy::class,
			AIPS_Taxonomy_Generation_Strategy::class,
			AIPS_Consolidation_Generation_Strategy::class,
			AIPS_Content_Audit_Strategy::class,
			AIPS_AI_Assistance_Strategy::class,
		);

		foreach ($registered as $id => $scope) {
			$this->assertEquals('singleton', $scope, "Expected singleton scope for {$id}");
			$this->assertTrue(
				class_exists($id) || interface_exists($id),
				"Registered binding {$id} does not match an existing class or interface"
			);

			if (in_array($id, $provider_dependent, true)) {
				continue;
			}

			$instance = $this->container->make($id);
			$this->assertInstanceOf($id, $instance, "Resolved binding {$id} must be an instance of {$id}");
		}
	}
}

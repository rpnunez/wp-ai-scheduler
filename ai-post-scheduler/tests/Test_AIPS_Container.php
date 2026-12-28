<?php
/**
 * Tests for AIPS_Container
 *
 * Verifies the dependency injection container implementation:
 *   - Singleton pattern for the container itself
 *   - Transient bindings (new instance per make())
 *   - Singleton bindings (shared instance across make() calls)
 *   - Exception handling for unregistered bindings
 *   - Container introspection methods
 *
 * @package AI_Post_Scheduler
 * @since 2.4.0
 */
class Test_AIPS_Container extends WP_UnitTestCase {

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
	 * Test that AIPS_Container::get_instance() returns a singleton.
	 */
	public function test_container_is_singleton() {
		$container_a = AIPS_Container::get_instance();
		$container_b = AIPS_Container::get_instance();

		$this->assertSame($container_a, $container_b, 'Container should return the same instance');
	}

	/**
	 * Test that bind() registers a transient binding.
	 */
	public function test_bind_registers_transient_binding() {
		$this->container->bind('test_class', function() {
			return new stdClass();
		});

		$this->assertTrue($this->container->has('test_class'));
	}

	/**
	 * Test that singleton() registers a singleton binding.
	 */
	public function test_singleton_registers_singleton_binding() {
		$this->container->singleton('test_class', function() {
			return new stdClass();
		});

		$this->assertTrue($this->container->has('test_class'));
	}

	/**
	 * Test that transient bindings create a new instance each time.
	 */
	public function test_transient_binding_creates_new_instance() {
		$this->container->bind('test_class', function() {
			return new stdClass();
		});

		$instance_a = $this->container->make('test_class');
		$instance_b = $this->container->make('test_class');

		$this->assertNotSame($instance_a, $instance_b, 'Transient bindings should create new instances');
	}

	/**
	 * Test that singleton bindings return the same instance.
	 */
	public function test_singleton_binding_returns_same_instance() {
		$this->container->singleton('test_class', function() {
			return new stdClass();
		});

		$instance_a = $this->container->make('test_class');
		$instance_b = $this->container->make('test_class');

		$this->assertSame($instance_a, $instance_b, 'Singleton bindings should return the same instance');
	}

	/**
	 * Test that make() throws exception for unregistered binding.
	 */
	public function test_make_throws_exception_for_unregistered_binding() {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Binding not found for: unregistered_class');

		$this->container->make('unregistered_class');
	}

	/**
	 * Test that makeIfExists returns bound service when present.
	 */
	public function test_make_if_exists_returns_bound_service() {
		$this->container->singleton('test_service', function() {
			$obj = new stdClass();
			$obj->source = 'binding';
			return $obj;
		});

		$result = $this->container->makeIfExists('test_service', function() {
			$obj = new stdClass();
			$obj->source = 'fallback';
			return $obj;
		});

		$this->assertInstanceOf(stdClass::class, $result);
		$this->assertEquals('binding', $result->source);
	}

	/**
	 * Test that makeIfExists executes closure fallback when binding is missing.
	 */
	public function test_make_if_exists_uses_closure_fallback_when_missing() {
		$result = $this->container->makeIfExists('missing_service', function() {
			$obj = new stdClass();
			$obj->source = 'fallback';
			return $obj;
		});

		$this->assertInstanceOf(stdClass::class, $result);
		$this->assertEquals('fallback', $result->source);
	}

	/**
	 * Test that makeIfExists instantiates class-string fallback when missing.
	 */
	public function test_make_if_exists_instantiates_class_string_fallback() {
		$result = $this->container->makeIfExists('missing_service', stdClass::class);

		$this->assertInstanceOf(stdClass::class, $result);
	}

	/**
	 * Test that has() returns false for unregistered binding.
	 */
	public function test_has_returns_false_for_unregistered_binding() {
		$this->assertFalse($this->container->has('unregistered_class'));
	}

	/**
	 * Test that clear() removes all bindings.
	 */
	public function test_clear_removes_all_bindings() {
		$this->container->bind('transient', function() {
			return new stdClass();
		});
		$this->container->singleton('singleton', function() {
			return new stdClass();
		});

		$this->container->clear();

		$this->assertFalse($this->container->has('transient'));
		$this->assertFalse($this->container->has('singleton'));
	}

	/**
	 * Test that clear() removes resolved singleton instances.
	 */
	public function test_clear_removes_resolved_singletons() {
		$this->container->singleton('test_class', function() {
			$obj = new stdClass();
			$obj->value = uniqid();
			return $obj;
		});

		$instance_a = $this->container->make('test_class');
		$value_a = $instance_a->value;

		$this->container->clear();

		// Re-register the same singleton binding
		$this->container->singleton('test_class', function() {
			$obj = new stdClass();
			$obj->value = uniqid();
			return $obj;
		});

		$instance_b = $this->container->make('test_class');
		$value_b = $instance_b->value;

		$this->assertNotSame($value_a, $value_b, 'Clear should remove cached singleton instances');
	}

	/**
	 * Test binding counts.
	 */
	public function test_get_binding_counts() {
		$this->container->bind('transient_a', function() { return new stdClass(); });
		$this->container->bind('transient_b', function() { return new stdClass(); });
		$this->container->singleton('singleton_a', function() { return new stdClass(); });

		$counts = $this->container->get_binding_counts();

		$this->assertEquals(2, $counts['transient']);
		$this->assertEquals(1, $counts['singleton']);
		$this->assertEquals(3, $counts['total']);
	}

	/**
	 * Test get_registered_bindings returns all bindings with their scopes.
	 */
	public function test_get_registered_bindings() {
		$this->container->bind('transient_class', function() { return new stdClass(); });
		$this->container->singleton('singleton_class', function() { return new stdClass(); });

		$registered = $this->container->get_registered_bindings();

		$this->assertArrayHasKey('transient_class', $registered);
		$this->assertArrayHasKey('singleton_class', $registered);
		$this->assertEquals('transient', $registered['transient_class']);
		$this->assertEquals('singleton', $registered['singleton_class']);
	}

	/**
	 * Test that factory closure receives container instance.
	 */
	public function test_factory_receives_container_instance() {
		$container_passed = null;

		$this->container->bind('test_class', function($c) use (&$container_passed) {
			$container_passed = $c;
			return new stdClass();
		});

		$this->container->make('test_class');

		$this->assertInstanceOf(AIPS_Container::class, $container_passed);
		$this->assertSame($this->container, $container_passed);
	}

	/**
	 * Test registering existing singletons with their instance() methods.
	 */
	public function test_register_existing_singleton_classes() {
		// Register AIPS_History_Repository singleton
		$this->container->singleton(AIPS_History_Repository::class, function() {
			return AIPS_History_Repository::instance();
		});

		// Register AIPS_History_Service singleton
		$this->container->singleton(AIPS_History_Service::class, function() {
			return AIPS_History_Service::instance();
		});

		// Register AIPS_Config singleton
		$this->container->singleton(AIPS_Config::class, function() {
			return AIPS_Config::get_instance();
		});

		// Verify all are registered
		$this->assertTrue($this->container->has(AIPS_History_Repository::class));
		$this->assertTrue($this->container->has(AIPS_History_Service::class));
		$this->assertTrue($this->container->has(AIPS_Config::class));

		// Verify singleton behavior
		$repo_a = $this->container->make(AIPS_History_Repository::class);
		$repo_b = $this->container->make(AIPS_History_Repository::class);
		$this->assertSame($repo_a, $repo_b);

		// Verify they match the existing singleton instances
		$this->assertSame(AIPS_History_Repository::instance(), $repo_a);
		$this->assertSame(AIPS_Config::get_instance(), $this->container->make(AIPS_Config::class));
	}

	/**
	 * Test dependency injection through container.
	 */
	public function test_dependency_injection_through_container() {
		// Register a dependency
		$this->container->singleton('dependency', function() {
			$obj = new stdClass();
			$obj->name = 'test_dependency';
			return $obj;
		});

		// Register a class that depends on it
		$this->container->bind('dependent_class', function($c) {
			$obj = new stdClass();
			$obj->dependency = $c->make('dependency');
			return $obj;
		});

		$instance_a = $this->container->make('dependent_class');
		$instance_b = $this->container->make('dependent_class');

		// Instances should be different (transient)
		$this->assertNotSame($instance_a, $instance_b);

		// But they should share the same dependency (singleton)
		$this->assertSame($instance_a->dependency, $instance_b->dependency);
		$this->assertEquals('test_dependency', $instance_a->dependency->name);
	}

	/**
	 * Test registering AIPS_Notifications_Repository.
	 */
	public function test_register_notifications_repository() {
		// Since AIPS_Notifications_Repository doesn't have a singleton method,
		// we can register it as a singleton with new instance creation
		$this->container->singleton(AIPS_Notifications_Repository::class, function() {
			return new AIPS_Notifications_Repository();
		});

		$instance_a = $this->container->make(AIPS_Notifications_Repository::class);
		$instance_b = $this->container->make(AIPS_Notifications_Repository::class);

		$this->assertInstanceOf(AIPS_Notifications_Repository::class, $instance_a);
		$this->assertSame($instance_a, $instance_b, 'Should return same instance for singleton binding');
	}

	/**
	 * Test overwriting a binding.
	 */
	public function test_overwriting_binding() {
		$this->container->bind('test_class', function() {
			$obj = new stdClass();
			$obj->version = 1;
			return $obj;
		});

		$instance_v1 = $this->container->make('test_class');
		$this->assertEquals(1, $instance_v1->version);

		// Overwrite the binding
		$this->container->bind('test_class', function() {
			$obj = new stdClass();
			$obj->version = 2;
			return $obj;
		});

		$instance_v2 = $this->container->make('test_class');
		$this->assertEquals(2, $instance_v2->version);
	}

	/**
	 * Test that overwriting a singleton binding invalidates the cached instance.
	 */
	public function test_overwriting_singleton_binding() {
		$this->container->singleton('test_class', function() {
			$obj = new stdClass();
			$obj->version = 1;
			return $obj;
		});

		$instance_v1 = $this->container->make('test_class');
		$this->assertEquals(1, $instance_v1->version);

		// Overwrite the singleton binding — cached instance must be invalidated.
		$this->container->singleton('test_class', function() {
			$obj = new stdClass();
			$obj->version = 2;
			return $obj;
		});

		$instance_v2 = $this->container->make('test_class');
		$this->assertEquals(2, $instance_v2->version);
		$this->assertNotSame($instance_v1, $instance_v2);
	}

	/**
	 * Test that instance() registers a pre-built object as a singleton and overrides prior bindings.
	 */
	public function test_instance_registers_prebuilt_singleton() {
		$original = new stdClass();
		$original->source = 'factory';
		$this->container->singleton('test_service', function() use ($original) {
			return $original;
		});
		$this->assertSame($original, $this->container->make('test_service'));

		$override = new stdClass();
		$override->source = 'instance';
		$this->container->instance('test_service', $override);

		$this->assertTrue($this->container->has('test_service'));
		$this->assertSame($override, $this->container->make('test_service'));
		$this->assertSame($override, $this->container->make('test_service'));
		$this->assertEquals('singleton', $this->container->get_registered_bindings()['test_service']);
	}

	/**
	 * Test that make() autowires an unregistered zero-argument concrete class.
	 */
	public function test_autowire_zero_arg_class() {
		$a = $this->container->make(stdClass::class);
		$b = $this->container->make(stdClass::class);

		$this->assertInstanceOf(stdClass::class, $a);
		$this->assertInstanceOf(stdClass::class, $b);
		$this->assertNotSame($a, $b, 'Autowiring should create a new instance unless bound as singleton');
	}

	/**
	 * Test that make() autowires typed dependencies, defaults, and nullable parameters.
	 */
	public function test_autowire_resolves_typed_dependencies_and_defaults() {
		$fixture_class = 'AIPS_Test_Autowire_Parent_' . uniqid();
		$child_class   = 'AIPS_Test_Autowire_Child_' . uniqid();

		eval("
			class {$child_class} {
				public \$value = 'child-ok';
			}
			class {$fixture_class} {
				public \$child;
				public \$label;
				public \$optional;
				public function __construct({$child_class} \$child, string \$label = 'default', ?int \$optional = null) {
					\$this->child    = \$child;
					\$this->label    = \$label;
					\$this->optional = \$optional;
				}
			}
		");

		$resolved = $this->container->make($fixture_class);
		$this->assertInstanceOf($fixture_class, $resolved);
		$this->assertInstanceOf($child_class, $resolved->child);
		$this->assertEquals('child-ok', $resolved->child->value);
		$this->assertEquals('default', $resolved->label);
		$this->assertNull($resolved->optional);

		// Bound singleton dependency takes precedence over fresh autowired instance.
		$shared_child = new $child_class();
		$shared_child->value = 'singleton-override';
		$this->container->instance($child_class, $shared_child);

		$resolved_with_override = $this->container->make($fixture_class);
		$this->assertSame($shared_child, $resolved_with_override->child);
		$this->assertEquals('singleton-override', $resolved_with_override->child->value);
	}

	/**
	 * Test that autowiring detects circular dependencies.
	 */
	public function test_autowire_detects_circular_dependency() {
		$class_a = 'AIPS_Test_Circular_A_' . uniqid();
		$class_b = 'AIPS_Test_Circular_B_' . uniqid();

		eval("
			class {$class_a} {
				public function __construct({$class_b} \$b) {}
			}
			class {$class_b} {
				public function __construct({$class_a} \$a) {}
			}
		");

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Circular dependency detected while resolving');

		$this->container->make($class_a);
	}

	/**
	 * Test that autowiring throws when a required scalar parameter has no default.
	 */
	public function test_autowire_throws_for_unresolvable_scalar_parameter() {
		$class_name = 'AIPS_Test_Unresolvable_' . uniqid();

		eval("
			class {$class_name} {
				public function __construct(string \$required) {}
			}
		");

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Cannot autowire parameter $required');

		$this->container->make($class_name);
	}

	/**
	 * Test empty container state.
	 */
	public function test_empty_container_state() {
		$counts = $this->container->get_binding_counts();
		$this->assertEquals(0, $counts['total']);

		$registered = $this->container->get_registered_bindings();
		$this->assertEmpty($registered);
	}
}

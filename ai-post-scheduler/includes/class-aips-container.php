<?php
/**
 * Dependency Injection Container
 *
 * Minimal service container for managing dependencies and their lifecycles.
 * Supports transient (new instance per resolution) and singleton (shared instance) scopes.
 *
 * @package AI_Post_Scheduler
 * @since 2.4.0
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Container
 *
 * Simple dependency injection container with singleton and transient support.
 * Provides explicit registration and resolution of class dependencies.
 */
class AIPS_Container {

	/**
	 * @var self|null Singleton instance of the container itself.
	 */
	private static $instance = null;

	/**
	 * @var array<string, Closure> Transient bindings (factory closures).
	 */
	private $bindings = array();

	/**
	 * @var array<string, Closure> Singleton bindings (factory closures).
	 */
	private $singleton_bindings = array();

	/**
	 * @var array<string, mixed> Resolved singleton instances.
	 */
	private $singletons = array();

	/**
	 * @var array<string, bool> Track currently resolving bindings to detect circular dependencies.
	 */
	private $resolving = array();

	/**
	 * @var array<string, array{instantiable: bool, params: array<int, array{name: string, type: string|null, is_class: bool, has_default: bool, default: mixed, allows_null: bool}>}> Cached reflection metadata for constructor autowiring.
	 */
	private static $reflection_cache = array();

	/**
	 * Get the global container instance.
	 *
	 * @return self
	 */
	public static function get_instance() {
		if (self::$instance === null) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor to enforce singleton pattern.
	 */
	private function __construct() {
		// Container is empty until bindings are registered
	}

	/**
	 * Register a transient binding.
	 *
	 * Transient bindings create a new instance each time make() is called.
	 *
	 * @param string  $id      Class name or abstract identifier.
	 * @param Closure $factory Factory closure that returns an instance.
	 * @return void
	 */
	public function bind($id, Closure $factory) {
		$this->bindings[$id] = $factory;
	}

	/**
	 * Register a singleton binding.
	 *
	 * Singleton bindings create an instance once and return the same instance on subsequent calls.
	 * Overwriting an existing singleton binding invalidates any previously cached instance.
	 *
	 * @param string  $id      Class name or abstract identifier.
	 * @param Closure $factory Factory closure that returns an instance.
	 * @return void
	 */
	public function singleton($id, Closure $factory) {
		$this->singleton_bindings[$id] = $factory;
		unset($this->singletons[$id], $this->bindings[$id]);
	}

	/**
	 * Register an existing object instance as a singleton binding.
	 *
	 * Useful for sharing pre-built instances or swapping in test doubles
	 * without wrapping them in a factory closure.
	 *
	 * @param string $id       Class name or abstract identifier.
	 * @param mixed  $instance Pre-built instance to return on make().
	 * @return void
	 */
	public function instance($id, $instance) {
		unset($this->bindings[$id], $this->resolving[$id]);
		$this->singleton_bindings[$id] = function() use ($instance) {
			return $instance;
		};
		$this->singletons[$id] = $instance;
	}

	/**
	 * Resolve a binding and return an instance.
	 *
	 * For singletons, the factory is called once and the result is cached.
	 * For transients, the factory is called on every resolution.
	 *
	 * @param string $id Class name or abstract identifier.
	 * @return mixed The resolved instance.
	 * @throws RuntimeException If the binding is not registered.
	 */
	public function make($id) {
		// Check if it's a singleton binding
		if (isset($this->singleton_bindings[$id])) {
			// Return cached instance if already resolved
			if (isset($this->singletons[$id])) {
				return $this->singletons[$id];
			}

			// Circular dependency check
			if (isset($this->resolving[$id])) {
				throw new RuntimeException("Circular dependency detected while resolving: {$id}");
			}

			// Resolve and cache the instance
			$this->resolving[$id] = true;
			try {
				$instance = $this->singleton_bindings[$id]($this);
				$this->singletons[$id] = $instance;
				return $instance;
			} finally {
				unset($this->resolving[$id]);
			}
		}

		// Check if it's a transient binding
		if (isset($this->bindings[$id])) {
			// Circular dependency check
			if (isset($this->resolving[$id])) {
				throw new RuntimeException("Circular dependency detected while resolving: {$id}");
			}

			// Always create a new instance for transient bindings
			$this->resolving[$id] = true;
			try {
				return $this->bindings[$id]($this);
			} finally {
				unset($this->resolving[$id]);
			}
		}

		// Fallback: autowire concrete classes that exist without requiring boilerplate bindings
		if (is_string($id) && class_exists($id)) {
			return $this->autowire($id);
		}

		// Binding not found
		throw new RuntimeException("Binding not found for: {$id}");
	}

	/**
	 * Instantiate a concrete class by recursively resolving its constructor dependencies.
	 *
	 * Reflection metadata is cached statically per class name to avoid repeated inspection.
	 *
	 * @param string $class_name Concrete class name to instantiate.
	 * @return object
	 * @throws RuntimeException If the class is not instantiable, has a circular dependency,
	 *                          or has an unresolvable required constructor parameter.
	 */
	private function autowire($class_name) {
		if (isset($this->resolving[$class_name])) {
			throw new RuntimeException("Circular dependency detected while resolving: {$class_name}");
		}

		$metadata = $this->get_constructor_metadata($class_name);
		if (!$metadata['instantiable']) {
			throw new RuntimeException("Cannot autowire non-instantiable class: {$class_name}");
		}

		$this->resolving[$class_name] = true;
		try {
			$args = array();
			foreach ($metadata['params'] as $param) {
				if ($param['is_class'] && $param['type'] !== null) {
					$dependency_class = $param['type'];
					if ($this->has($dependency_class) || $this->is_autowirable($dependency_class)) {
						$args[] = $this->make($dependency_class);
						continue;
					}

					if ($param['has_default']) {
						$args[] = $param['default'];
						continue;
					}

					if ($param['allows_null']) {
						$args[] = null;
						continue;
					}

					throw new RuntimeException(
						"Cannot resolve dependency {$dependency_class} for parameter \${$param['name']} of {$class_name}"
					);
				}

				if ($param['has_default']) {
					$args[] = $param['default'];
					continue;
				}

				if ($param['allows_null']) {
					$args[] = null;
					continue;
				}

				throw new RuntimeException(
					"Cannot autowire parameter \${$param['name']} of {$class_name}: no default value or resolvable type"
				);
			}

			return new $class_name(...$args);
		} finally {
			unset($this->resolving[$class_name]);
		}
	}

	/**
	 * Check whether a class name can be autowired directly.
	 *
	 * @param string $class_name Class name to check.
	 * @return bool
	 */
	private function is_autowirable($class_name) {
		if (!class_exists($class_name)) {
			return false;
		}
		$metadata = $this->get_constructor_metadata($class_name);
		return $metadata['instantiable'];
	}

	/**
	 * Reflect and cache constructor parameter metadata for a class.
	 *
	 * @param string $class_name Class name to inspect.
	 * @return array{instantiable: bool, params: array<int, array{name: string, type: string|null, is_class: bool, has_default: bool, default: mixed, allows_null: bool}>}
	 */
	private function get_constructor_metadata($class_name) {
		if (isset(self::$reflection_cache[$class_name])) {
			return self::$reflection_cache[$class_name];
		}

		$reflection = new ReflectionClass($class_name);
		if (!$reflection->isInstantiable()) {
			self::$reflection_cache[$class_name] = array(
				'instantiable' => false,
				'params'       => array(),
			);
			return self::$reflection_cache[$class_name];
		}

		$constructor = $reflection->getConstructor();
		$params      = array();

		if ($constructor !== null) {
			foreach ($constructor->getParameters() as $parameter) {
				$type      = $parameter->getType();
				$type_name = null;
				$is_class  = false;

				if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
					$type_name = $type->getName();
					$is_class  = true;
				}

				$has_default = $parameter->isDefaultValueAvailable();
				$default     = $has_default ? $parameter->getDefaultValue() : null;

				$params[] = array(
					'name'        => $parameter->getName(),
					'type'        => $type_name,
					'is_class'    => $is_class,
					'has_default' => $has_default,
					'default'     => $default,
					'allows_null' => $parameter->allowsNull(),
				);
			}
		}

		self::$reflection_cache[$class_name] = array(
			'instantiable' => true,
			'params'       => $params,
		);

		return self::$reflection_cache[$class_name];
	}

	/**
	 * Resolve a binding when it exists, otherwise return a fallback value.
	 *
	 * This is useful for gradual container adoption in classes that still need
	 * backward-compatible defaults.
	 *
	 * @param string $id       Class name or abstract identifier.
	 * @param mixed  $fallback Optional fallback when binding is not registered.
	 *                         Supported forms:
	 *                         - Closure: called with container and return value used.
	 *                         - class-string: instantiated when class exists.
	 *                         - any other value: returned as-is.
	 * @return mixed
	 */
	public function makeIfExists($id, $fallback = null) {
		if ($this->has($id)) {
			return $this->make($id);
		}

		if ($fallback instanceof Closure) {
			return $fallback($this);
		}

		if (is_string($fallback) && class_exists($fallback)) {
			return new $fallback();
		}

		return $fallback;
	}

	/**
	 * Check if a binding exists for the given identifier.
	 *
	 * @param string $id Class name or abstract identifier.
	 * @return bool True if a binding exists.
	 */
	public function has($id) {
		return isset($this->bindings[$id]) || isset($this->singleton_bindings[$id]);
	}

	/**
	 * Clear all bindings and resolved singletons.
	 *
	 * Useful for testing or resetting the container state.
	 *
	 * @return void
	 */
	public function clear() {
		$this->bindings = array();
		$this->singleton_bindings = array();
		$this->singletons = array();
		$this->resolving = array();
	}

	/**
	 * Get the count of registered bindings.
	 *
	 * @return array<string, int> Array with 'transient', 'singleton', and 'total' counts.
	 */
	public function get_binding_counts() {
		$transient_count = count($this->bindings);
		$singleton_count = count($this->singleton_bindings);

		return array(
			'transient' => $transient_count,
			'singleton' => $singleton_count,
			'total' => $transient_count + $singleton_count,
		);
	}

	/**
	 * Get all registered binding identifiers.
	 *
	 * @return array<string, string> Associative array of id => scope ('transient' or 'singleton').
	 */
	public function get_registered_bindings() {
		$registered = array();

		foreach ($this->bindings as $id => $factory) {
			$registered[$id] = 'transient';
		}

		foreach ($this->singleton_bindings as $id => $factory) {
			$registered[$id] = 'singleton';
		}

		return $registered;
	}

	/**
	 * Lazily resolve the shared AIPS_Job_Manager instance.
	 *
	 * Registers a singleton binding on first access so callers can resolve the
	 * unified job orchestrator without wiring it in every request context.
	 *
	 * @return AIPS_Job_Manager
	 */
	public function get_job_manager() {
		if ( ! $this->has( AIPS_Job_Manager::class ) ) {
			$this->singleton( AIPS_Job_Manager::class, static function () {
				return new AIPS_Job_Manager();
			} );
		}
		return $this->make( AIPS_Job_Manager::class );
	}

	/**
	 * Lazily resolve the shared AIPS_Job_Repository instance.
	 *
	 * @return AIPS_Job_Repository
	 */
	public function get_job_repository() {
		if ( ! $this->has( AIPS_Job_Repository::class ) ) {
			$this->singleton( AIPS_Job_Repository::class, static function () {
				return new AIPS_Job_Repository();
			} );
		}
		return $this->make( AIPS_Job_Repository::class );
	}

	/**
	 * Lazily resolve the shared AIPS_Job_Registry instance.
	 *
	 * @return AIPS_Job_Registry
	 */
	public function get_job_registry() {
		if ( ! $this->has( AIPS_Job_Registry::class ) ) {
			$this->singleton( AIPS_Job_Registry::class, static function () {
				return new AIPS_Job_Registry();
			} );
		}
		return $this->make( AIPS_Job_Registry::class );
	}
}

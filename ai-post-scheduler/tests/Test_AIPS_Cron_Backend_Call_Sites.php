<?php
/**
 * Tests for migrated ActionScheduler call sites and AS-A4 argument parity (issue #2375).
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Cron_Backend_Call_Sites extends WP_UnitTestCase {

	/**
	 * Test double / spy for AIPS_Cron_Backend_Interface.
	 *
	 * @var AIPS_Cron_Backend_Interface
	 */
	private $backend_spy;

	/**
	 * Log of recorded backend calls.
	 *
	 * @var array
	 */
	public $recorded_calls = array();

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		AIPS_DB_Manager::install_tables();
	}

	public function setUp(): void {
		parent::setUp();
		$this->recorded_calls = array();
		$this->clear_jobs_and_hooks();

		$spy = new class($this) implements AIPS_Cron_Backend_Interface {
			private $test_case;

			public function __construct($test_case) {
				$this->test_case = $test_case;
			}

			public function schedule_single($timestamp, $hook, array $args = array(), $group = '', $unique = true ) {
				$this->test_case->recorded_calls[] = array(
					'method'    => 'schedule_single',
					'timestamp' => $timestamp,
					'hook'      => $hook,
					'args'      => $args,
					'group'     => $group,
				);
				return true;
			}

			public function schedule_recurring($timestamp, $interval, $hook, array $args = array(), $group = '') {
				$this->test_case->recorded_calls[] = array(
					'method'    => 'schedule_recurring',
					'timestamp' => $timestamp,
					'interval'  => $interval,
					'hook'      => $hook,
					'args'      => $args,
					'group'     => $group,
				);
				return true;
			}

			public function next_scheduled($hook, array $args = array()) {
				return 1234567890;
			}

			public function has_scheduled($hook, array $args = array(), $group = '') {
				$this->test_case->recorded_calls[] = array(
					'method' => 'has_scheduled',
					'hook'   => $hook,
					'args'   => $args,
					'group'  => $group,
				);
				return true;
			}

			public function unschedule($hook, array $args = array()) {
				$this->test_case->recorded_calls[] = array(
					'method' => 'unschedule',
					'hook'   => $hook,
					'args'   => $args,
				);
				return true;
			}

			public function unschedule_all($hook, $group = '') {
				$this->test_case->recorded_calls[] = array(
					'method' => 'unschedule_all',
					'hook'   => $hook,
					'group'  => $group,
				);
				return true;
			}

			public function get_scheduled_actions($hook = '', $group = '') {
				return array();
			}

			public function unschedule_occurrence($timestamp, $hook, array $args = array()) {
				$this->test_case->recorded_calls[] = array(
					'method'    => 'unschedule_occurrence',
					'timestamp' => $timestamp,
					'hook'      => $hook,
					'args'      => $args,
				);
				return true;
			}

			public function get_backend_name() {
				return 'spy';
			}
		};

		$this->backend_spy = $spy;
	}

	public function tearDown(): void {
		$this->clear_jobs_and_hooks();
		parent::tearDown();
	}

	private function clear_jobs_and_hooks(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_jobs" );
		wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
	}

	// -------------------------------------------------------------------------
	// AS-A4 Fix: Author Embeddings Dispatch Argument Shape
	// -------------------------------------------------------------------------

	public function test_embeddings_cron_schedules_wrapped_args_and_group() {
		$embeddings_cron = new AIPS_Embeddings_Cron( null, null, null, $this->backend_spy );

		$reflector = new ReflectionClass( $embeddings_cron );
		$method    = $reflector->getMethod( 'schedule_next_batch' );
		$method->setAccessible( true );

		$method->invoke( $embeddings_cron, 123, 25, 500 );

		$this->assertCount( 1, $this->recorded_calls );
		$call = $this->recorded_calls[0];

		$this->assertSame( 'schedule_single', $call['method'] );
		$this->assertSame( 'aips_process_author_embeddings', $call['hook'] );
		$this->assertSame( AIPS_Cron_Registry::GROUP_EMBEDDINGS, $call['group'] );

		// AS-A4 assertion: $args must be wrapped in array($payload) so ActionScheduler
		// spreading does not unpack associative keys into separate parameters.
		$this->assertIsArray( $call['args'] );
		$this->assertCount( 1, $call['args'] );
		$this->assertSame(
			array(
				'author_id'         => 123,
				'batch_size'        => 25,
				'last_processed_id' => 500,
			),
			$call['args'][0]
		);
	}

	public function test_embeddings_cron_dispatch_handler_receives_associative_payload() {
		$registry = new AIPS_Cron_Registry();
		$handlers = $registry->get_dispatch_handlers( 'cron' );

		$this->assertArrayHasKey( 'aips_process_author_embeddings', $handlers );
		$entry = $handlers['aips_process_author_embeddings'];

		$this->assertSame( 1, $entry['accepted_args'] );
		$this->assertIsCallable( $entry['callback'] );
	}

	// -------------------------------------------------------------------------
	// Content Indexer Queue Worker Migration
	// -------------------------------------------------------------------------

	public function test_indexer_service_dispatches_via_job_manager_and_cron_backend() {
		$backend_mock = $this->createMock( AIPS_Cron_Backend_Interface::class );
		$backend_mock->expects( $this->once() )
			->method( 'schedule_single' )
			->with(
				$this->greaterThan( 0 ),
				AIPS_Job_Registry::DEFAULT_TICK_HOOK,
				$this->callback( function ( $args ) {
					return is_array( $args ) && count( $args ) === 1 && is_string( $args[0] ) && '' !== $args[0];
				} ),
				AIPS_Job_Registry::GROUP_INDEXER
			)
			->willReturn( true );

		$container   = AIPS_Container::get_instance();
		$job_repo    = $container->get_job_repository();
		$job_manager = new AIPS_Job_Manager(
			$container->get_job_registry(),
			$job_repo,
			null,
			null,
			$backend_mock
		);

		$indexer = new AIPS_Content_Indexer_Service(
			null,
			null,
			null,
			null,
			null,
			null,
			null,
			null,
			$backend_mock,
			$job_repo,
			$job_manager
		);

		$indexer->enqueue_post_for_indexing( 123 );
	}

	public function test_indexer_service_pause_unschedules_via_job_manager_and_cron_backend() {
		$container   = AIPS_Container::get_instance();
		$job_repo    = $container->get_job_repository();
		$job_manager = new AIPS_Job_Manager(
			$container->get_job_registry(),
			$job_repo,
			null,
			null,
			$this->backend_spy
		);

		$indexer = new AIPS_Content_Indexer_Service(
			null,
			null,
			null,
			null,
			null,
			null,
			null,
			null,
			$this->backend_spy,
			$job_repo,
			$job_manager
		);

		$indexer->enqueue_post_for_indexing( 456 );
		$open_jobs = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$this->assertCount( 1, $open_jobs );
		$job_id = $open_jobs[0]->get_job_id();

		$this->recorded_calls = array();
		$indexer->set_queue_paused( true );

		$this->assertCount( 1, $this->recorded_calls );
		$this->assertSame( 'unschedule', $this->recorded_calls[0]['method'] );
		$this->assertSame( AIPS_Job_Registry::DEFAULT_TICK_HOOK, $this->recorded_calls[0]['hook'] );
		$this->assertSame( array( $job_id ), $this->recorded_calls[0]['args'] );
	}

	public function test_indexer_service_clear_queue_unschedules_via_job_manager_and_cron_backend() {
		$container   = AIPS_Container::get_instance();
		$job_repo    = $container->get_job_repository();
		$job_manager = new AIPS_Job_Manager(
			$container->get_job_registry(),
			$job_repo,
			null,
			null,
			$this->backend_spy
		);

		$indexer = new AIPS_Content_Indexer_Service(
			null,
			null,
			null,
			null,
			null,
			null,
			null,
			null,
			$this->backend_spy,
			$job_repo,
			$job_manager
		);

		$indexer->enqueue_post_for_indexing( 789 );
		$open_jobs = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$this->assertCount( 1, $open_jobs );
		$job_id = $open_jobs[0]->get_job_id();

		$this->recorded_calls = array();
		$indexer->clear_queue();

		$this->assertCount( 2, $this->recorded_calls );
		$this->assertSame( 'unschedule_all', $this->recorded_calls[0]['method'] );
		$this->assertSame( 'aips_process_pending_indexer_queue', $this->recorded_calls[0]['hook'] );
		$this->assertSame( AIPS_Cron_Registry::GROUP_INDEXER, $this->recorded_calls[0]['group'] );
		$this->assertSame( 'unschedule', $this->recorded_calls[1]['method'] );
		$this->assertSame( AIPS_Job_Registry::DEFAULT_TICK_HOOK, $this->recorded_calls[1]['hook'] );
		$this->assertSame( array( $job_id ), $this->recorded_calls[1]['args'] );
	}

	// -------------------------------------------------------------------------
	// Internal Links Controller Migration
	// -------------------------------------------------------------------------

	public function test_internal_links_controller_schedules_via_cron_backend() {
		$controller = new AIPS_Internal_Links_Controller(
			null,
			null,
			null,
			null,
			null,
			null,
			$this->backend_spy
		);

		$reflector = new ReflectionClass( $controller );
		$method    = $reflector->getMethod( 'schedule_indexing_batch' );
		$method->setAccessible( true );

		$method->invoke( $controller, 999, 15 );

		$this->assertCount( 1, $this->recorded_calls );
		$call = $this->recorded_calls[0];

		$this->assertSame( 'schedule_single', $call['method'] );
		$this->assertSame( 'aips_index_posts_batch', $call['hook'] );
		$this->assertSame( AIPS_Cron_Registry::GROUP_INTERNAL_LINKS, $call['group'] );
		$this->assertSame(
			array(
				array(
					'last_post_id' => 999,
					'batch_size'   => 15,
				),
			),
			$call['args']
		);
	}

	public function test_production_php_does_not_call_wp_or_as_primitives_outside_adapters() {
		$allowed = array(
			'class-aips-cron-backend-wp-cron.php',
			'class-aips-cron-backend-actionscheduler.php',
			'class-aips-cron-backend-resolver.php',
		);
		$pattern = '/\b(wp_schedule_single_event|wp_schedule_event|wp_clear_scheduled_hook|wp_unschedule_event|wp_unschedule_hook|wp_next_scheduled|wp_get_scheduled_event|_get_cron_array|as_schedule_single_action|as_schedule_recurring_action|as_unschedule_action|as_unschedule_all_actions|as_next_scheduled_action|as_has_scheduled_action|as_get_scheduled_actions)\s*\(/';
		$roots   = array(
			AIPS_PLUGIN_DIR . 'includes',
			AIPS_PLUGIN_DIR . 'templates',
		);
		$leaks   = array();

		foreach ( $roots as $root ) {
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root ) );
			foreach ( $iterator as $file ) {
				if ( ! $file->isFile() || 'php' !== $file->getExtension() ) {
					continue;
				}
				if ( in_array( $file->getFilename(), $allowed, true ) ) {
					continue;
				}
				$contents = file_get_contents( $file->getPathname() );
				if ( ! is_string( $contents ) ) {
					continue;
				}
				$stripped = preg_replace( '#/\*.*?\*/#s', '', $contents );
				$stripped = preg_replace( '#//.*$#m', '', $stripped );
				if ( is_string( $stripped ) && preg_match( $pattern, $stripped ) ) {
					$leaks[] = str_replace( AIPS_PLUGIN_DIR, '', $file->getPathname() );
				}
			}
		}

		$this->assertSame( array(), $leaks, 'Direct WP-Cron / Action Scheduler calls must live in adapters only.' );
	}
}

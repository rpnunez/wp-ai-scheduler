<?php
/**
 * Tests for AIPS_Job_Manager, AIPS_Job_Context, and AIPS_Job_Slice_Result (issue #2376 Slice 2).
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Job_Manager extends WP_UnitTestCase {

	/** @var AIPS_Job_Registry */
	private $registry;

	/** @var AIPS_Job_Repository */
	private $repository;

	/** @var AIPS_Cron_Manager */
	private $cron_manager;

	/** @var AIPS_Job_Manager */
	private $manager;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();

		$this->registry     = new AIPS_Job_Registry();
		$this->repository   = new AIPS_Job_Repository();
		$this->cron_manager = new AIPS_Cron_Manager();
		$this->manager      = new AIPS_Job_Manager(
			$this->registry,
			$this->repository,
			$this->cron_manager
		);

		$this->clear_tables_and_hooks();
	}

	public function tearDown(): void {
		$this->clear_tables_and_hooks();
		parent::tearDown();
	}

	private function clear_tables_and_hooks() {
		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}aips_jobs" );
		wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
	}

	// -------------------------------------------------------------------------
	// Dispatching Tests
	// -------------------------------------------------------------------------

	public function test_dispatch_creates_pending_job_and_schedules_cron() {
		$payload = array( 'items' => array( 10, 20, 30 ) );
		$job_id  = $this->manager->dispatch(
			AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_SLICE,
			$payload,
			array( 'delay' => 60, 'total' => 3 )
		);

		$this->assertIsString( $job_id );
		$this->assertNotEmpty( $job_id );

		$record = $this->manager->get_job( $job_id );
		$this->assertInstanceOf( AIPS_Job_Record::class, $record );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $record->get_status() );
		$this->assertSame( AIPS_Job_Registry::GROUP_AUTHOR_TOPICS, $record->get_group_name() );
		$this->assertSame( 3, $record->get_total() );

		// Verify single event scheduled in cron_manager
		$next = $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
		$this->assertIsInt( $next );
	}

	public function test_dispatch_batch_slices_items() {
		$items  = range( 1, 55 );
		$job_id = $this->manager->dispatch_batch(
			AIPS_Job_Registry::TYPE_BULK_BATCH_SLICE,
			$items,
			array( 'batch_size' => 25 )
		);

		$record = $this->manager->get_job( $job_id );
		$this->assertSame( 55, $record->get_total() );
		$payload = $record->get_payload();
		$this->assertCount( 55, $payload['items'] );
		$this->assertSame( 25, $payload['batch_size'] );
	}

	public function test_dispatch_batch_can_defer_schedule_until_schedule_tick() {
		$job_id = $this->manager->dispatch_batch(
			AIPS_Job_Registry::TYPE_LINK_INDEX_SCAN,
			array( 1, 2, 3 ),
			array(
				'batch_size'     => 10,
				'defer_schedule' => true,
			)
		);

		$record = $this->manager->get_job( $job_id );
		$this->assertInstanceOf( AIPS_Job_Record::class, $record );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $record->get_status() );
		$this->assertArrayNotHasKey( 'defer_schedule', $record->get_payload() );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );

		$this->assertTrue( $this->manager->schedule_tick( $job_id ) );
		$this->assertIsInt( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
	}

	public function test_dispatch_staggered_creates_multiple_spaced_jobs() {
		$items = array(
			array( 'id' => 1 ),
			array( 'id' => 2 ),
			array( 'id' => 3 ),
		);

		$job_ids = $this->manager->dispatch_staggered(
			AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_SLICE,
			$items,
			array( 'interval_seconds' => 45 )
		);

		$this->assertCount( 3, $job_ids );

		$record1 = $this->manager->get_job( $job_ids[0] );
		$record2 = $this->manager->get_job( $job_ids[1] );
		$record3 = $this->manager->get_job( $job_ids[2] );

		$this->assertSame( $record1->get_next_run_at() + 45, $record2->get_next_run_at() );
		$this->assertSame( $record2->get_next_run_at() + 45, $record3->get_next_run_at() );
	}

	// -------------------------------------------------------------------------
	// Lifecycle State Control Tests
	// -------------------------------------------------------------------------

	public function test_pause_and_resume_job() {
		$job_id = $this->manager->dispatch( AIPS_Job_Registry::TYPE_LINK_INDEX_SCAN );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $this->manager->get_status( $job_id ) );

		// Pause
		$paused = $this->manager->pause( $job_id );
		$this->assertTrue( $paused );
		$this->assertSame( AIPS_Job_Record::STATUS_PAUSED, $this->manager->get_status( $job_id ) );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );

		// Resume
		$resumed = $this->manager->resume( $job_id );
		$this->assertTrue( $resumed );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $this->manager->get_status( $job_id ) );
		$this->assertIsInt( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
	}

	public function test_cancel_job() {
		$job_id = $this->manager->dispatch( AIPS_Job_Registry::TYPE_LINK_INDEX_SCAN );
		$this->assertTrue( $this->manager->cancel( $job_id ) );

		$record = $this->manager->get_job( $job_id );
		$this->assertTrue( $record->is_cancelled() );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
	}

	public function test_retry_failed_job() {
		$job_id = $this->manager->dispatch( AIPS_Job_Registry::TYPE_LINK_INDEX_SCAN );
		$this->repository->update( $job_id, array( 'status' => AIPS_Job_Record::STATUS_FAILED, 'error_message' => 'Test error' ) );

		$this->assertTrue( $this->manager->retry( $job_id ) );
		$record = $this->manager->get_job( $job_id );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $record->get_status() );
		$this->assertSame( 0, $record->get_attempts() );
		$this->assertNull( $record->get_error_message() );
	}

	// -------------------------------------------------------------------------
	// Runner Tick Execution & Slicing Tests
	// -------------------------------------------------------------------------

	public function test_handle_tick_completes_job_with_slice_result() {
		add_filter(
			'aips_registered_jobs',
			function( $defs ) {
				$defs['mock_success_job'] = array(
					'label'   => 'Mock Success Job',
					'hook'    => AIPS_Job_Registry::DEFAULT_TICK_HOOK,
					'handler' => function( AIPS_Job_Context $context ) {
						return AIPS_Job_Slice_Result::complete( 10, 0, array( 'done' => true ) );
					},
				);
				return $defs;
			}
		);

		// Re-initialize manager with mock type
		$this->manager = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->repository, $this->cron_manager );
		$job_id        = $this->manager->dispatch( 'mock_success_job', array(), array( 'total' => 10 ) );

		// Execute tick
		$this->manager->handle_tick( $job_id );

		$record = $this->manager->get_job( $job_id );
		$this->assertTrue( $record->is_completed() );
		$this->assertSame( 10, $record->get_processed() );
		$this->assertSame( array( 'done' => true ), $record->get_result() );
	}

	public function test_handle_tick_schedules_continuation_when_not_complete() {
		add_filter(
			'aips_registered_jobs',
			function( $defs ) {
				$defs['mock_continuation_job'] = array(
					'label'   => 'Mock Continuation Job',
					'hook'    => AIPS_Job_Registry::DEFAULT_TICK_HOOK,
					'handler' => function( AIPS_Job_Context $context ) {
						// Process 5 items, cursor 5, not complete
						return AIPS_Job_Slice_Result::continue( 5, 5, 0 );
					},
				);
				return $defs;
			}
		);

		$this->manager = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->repository, $this->cron_manager );
		$job_id        = $this->manager->dispatch( 'mock_continuation_job', array(), array( 'total' => 20 ) );

		// Execute first tick
		$this->manager->handle_tick( $job_id );

		$record = $this->manager->get_job( $job_id );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $record->get_status() );
		$this->assertSame( 5, $record->get_processed() );
		$this->assertSame( 5, $record->get_cursor_id() );

		// Continuation tick should be scheduled
		$next = $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
		$this->assertIsInt( $next );
	}

	public function test_handle_tick_handles_exception_and_retries_with_backoff() {
		add_filter(
			'aips_registered_jobs',
			function( $defs ) {
				$defs['mock_fail_job'] = array(
					'label'             => 'Mock Fail Job',
					'hook'              => AIPS_Job_Registry::DEFAULT_TICK_HOOK,
					'max_retries'       => 2,
					'retry_backoff_sec' => 30,
					'handler'           => function( AIPS_Job_Context $context ) {
						throw new RuntimeException( 'Simulated failure' );
					},
				);
				return $defs;
			}
		);

		$this->manager = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->repository, $this->cron_manager );
		$job_id        = $this->manager->dispatch( 'mock_fail_job' );

		// Attempt 1 fails -> retries
		$this->manager->handle_tick( $job_id );
		$record = $this->manager->get_job( $job_id );
		$this->assertSame( 1, $record->get_attempts() );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $record->get_status() );
		$this->assertSame( 'Simulated failure', $record->get_error_message() );

		// Attempt 2 fails -> reaches max_retries, marks failed
		$this->manager->handle_tick( $job_id );
		$record = $this->manager->get_job( $job_id );
		$this->assertSame( 2, $record->get_attempts() );
		$this->assertTrue( $record->is_failed() );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
	}

	public function test_retryable_failure_still_schedules_when_status_update_errors() {
		$repository = new class() extends AIPS_Job_Repository {
			public $fail_guarded_write = false;

			public function update_if_status( string $job_id, string $expected_status, array $fields ): int|false {
				if ( $this->fail_guarded_write ) {
					return false;
				}

				return parent::update_if_status( $job_id, $expected_status, $fields );
			}
		};

		add_filter(
			'aips_registered_jobs',
			function ( $defs ) {
				$defs['mock_write_error_job'] = array(
					'label'             => 'Mock Write Error Job',
					'hook'              => AIPS_Job_Registry::DEFAULT_TICK_HOOK,
					'max_retries'       => 3,
					'retry_backoff_sec' => 30,
					'handler'           => function () {
						throw new RuntimeException( 'Simulated failure' );
					},
				);
				return $defs;
			}
		);

		$this->repository = $repository;
		$this->manager    = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->repository, $this->cron_manager );
		$job_id           = $this->manager->dispatch( 'mock_write_error_job' );

		wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );

		$repository->fail_guarded_write = true;
		$before = time();
		$this->manager->handle_tick( $job_id );

		$record = $this->manager->get_job( $job_id );
		$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $record->get_status() );
		$this->assertSame( 0, $record->get_attempts() );

		// The 30 s backoff would fire while the claim is still fresh; the recovery
		// tick must land after the stale-claim threshold so claim() can take over.
		$next = $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
		$this->assertIsInt( $next );
		$this->assertGreaterThan( $before + 180, $next );
	}

	public function test_completed_slice_schedules_recovery_tick_when_status_update_errors() {
		$repository = new class() extends AIPS_Job_Repository {
			public $fail_guarded_write = false;

			public function update_if_status( string $job_id, string $expected_status, array $fields ): int|false {
				if ( $this->fail_guarded_write ) {
					return false;
				}

				return parent::update_if_status( $job_id, $expected_status, $fields );
			}
		};

		add_filter(
			'aips_registered_jobs',
			function ( $defs ) {
				$defs['mock_complete_write_error_job'] = array(
					'label'   => 'Mock Complete Write Error Job',
					'hook'    => AIPS_Job_Registry::DEFAULT_TICK_HOOK,
					'handler' => function () {
						return AIPS_Job_Slice_Result::complete( 1, 0 );
					},
				);
				return $defs;
			}
		);

		$this->repository = $repository;
		$this->manager    = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->repository, $this->cron_manager );
		$job_id           = $this->manager->dispatch( 'mock_complete_write_error_job' );

		wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );

		$repository->fail_guarded_write = true;
		$before = time();
		$this->manager->handle_tick( $job_id );

		// The completed status was not written, so the job is still running; a
		// recovery tick must exist, or nothing would ever finish it.
		$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $this->manager->get_job( $job_id )->get_status() );
		$next = $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
		$this->assertIsInt( $next );
		$this->assertGreaterThan( $before + 180, $next );
	}

	public function test_failing_slice_does_not_revive_a_job_cancelled_mid_slice() {
		$manager_ref = null;
		add_filter(
			'aips_registered_jobs',
			function( $defs ) use ( &$manager_ref ) {
				$defs['mock_cancel_then_fail_job'] = array(
					'label'             => 'Mock Cancel Then Fail Job',
					'hook'              => AIPS_Job_Registry::DEFAULT_TICK_HOOK,
					'max_retries'       => 3,
					'retry_backoff_sec' => 30,
					'handler'           => function( AIPS_Job_Context $context ) use ( &$manager_ref ) {
						// An admin stops the job while this slice is still running...
						$manager_ref->cancel( $context->get_job_id() );
						// ...and then the slice fails.
						throw new RuntimeException( 'Provider timeout' );
					},
				);
				return $defs;
			}
		);

		$this->manager = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->repository, $this->cron_manager );
		$manager_ref   = $this->manager;
		$job_id        = $this->manager->dispatch( 'mock_cancel_then_fail_job' );

		$this->manager->handle_tick( $job_id );

		$record = $this->manager->get_job( $job_id );
		$this->assertTrue( $record->is_cancelled(), 'A failing slice must not overwrite an admin cancel.' );
		$this->assertSame( 0, $record->get_attempts() );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
	}

	public function test_dispatch_sync_executes_immediately() {
		add_filter(
			'aips_registered_jobs',
			function( $defs ) {
				$defs['mock_sync_job'] = array(
					'label'   => 'Mock Sync Job',
					'handler' => function( AIPS_Job_Context $context ) {
						return AIPS_Job_Slice_Result::complete( 1, 0, array( 'synced' => true ) );
					},
				);
				return $defs;
			}
		);

		$this->manager = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->repository, $this->cron_manager );
		$record        = $this->manager->dispatch_sync( 'mock_sync_job' );

		$this->assertInstanceOf( AIPS_Job_Record::class, $record );
		$this->assertTrue( $record->is_completed() );
		$this->assertSame( array( 'synced' => true ), $record->get_result() );
	}

	public function test_job_context_yield_and_budgeting() {
		$record  = new AIPS_Job_Record( array( 'job_id' => 'test-id', 'job_type' => 'test-type' ) );
		$context = new AIPS_Job_Context( $record, null, 1 ); // 1 second budget

		// With reserve_seconds = 2, elapsed(0) + 2 >= 1 => should yield immediately
		$this->assertTrue( $context->should_yield( 2 ) );

		$large_budget_context = new AIPS_Job_Context( $record, null, 300 );
		$this->assertFalse( $large_budget_context->should_yield( 1 ) );
	}

	public function test_cleanup_finished_jobs_delegates_to_repository() {
		$old_job = wp_generate_uuid4();
		$this->repository->insert(
			array(
				'job_id'     => $old_job,
				'job_type'   => 'test_slice',
				'status'     => AIPS_Job_Record::STATUS_COMPLETED,
				'updated_at' => time() - 1000,
			)
		);

		$cleaned = $this->manager->cleanup_finished_jobs( 500 );
		$this->assertSame( 1, $cleaned );
		$this->assertNull( $this->manager->get_job( $old_job ) );
	}

	public function test_fresh_running_job_is_not_reentered() {
		add_filter(
			'aips_registered_jobs',
			function ( $defs ) {
				$defs['mock_claim_job'] = array(
					'label'   => 'Claim Job',
					'hook'    => AIPS_Job_Registry::DEFAULT_TICK_HOOK,
					'handler' => function () {
						return AIPS_Job_Slice_Result::complete( 4 );
					},
				);
				return $defs;
			}
		);

		$this->manager = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->repository, $this->cron_manager );
		$job_id        = $this->manager->dispatch( 'mock_claim_job', array(), array( 'total' => 4 ) );
		$this->repository->update(
			$job_id,
			array(
				'status'       => AIPS_Job_Record::STATUS_RUNNING,
				'last_tick_at' => time(),
			)
		);

		$this->manager->handle_tick( $job_id );

		$record = $this->manager->get_job( $job_id );
		$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $record->get_status() );
		$this->assertSame( 0, $record->get_processed() );
	}

	public function test_stale_running_job_is_reclaimed() {
		add_filter(
			'aips_registered_jobs',
			function ( $defs ) {
				$defs['mock_stale_job'] = array(
					'label'   => 'Stale Job',
					'hook'    => AIPS_Job_Registry::DEFAULT_TICK_HOOK,
					'handler' => function () {
						return AIPS_Job_Slice_Result::complete( 2 );
					},
				);
				return $defs;
			}
		);

		$this->manager = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->repository, $this->cron_manager );
		$job_id        = $this->manager->dispatch( 'mock_stale_job' );
		$this->repository->update(
			$job_id,
			array(
				'status'       => AIPS_Job_Record::STATUS_RUNNING,
				'last_tick_at' => time() - 1000,
			)
		);

		$this->manager->handle_tick( $job_id );

		$record = $this->manager->get_job( $job_id );
		$this->assertTrue( $record->is_completed() );
		$this->assertSame( 2, $record->get_processed() );
	}

	public function test_terminal_failure_is_not_retried() {
		add_filter(
			'aips_registered_jobs',
			function ( $defs ) {
				$defs['mock_terminal_job'] = array(
					'label'   => 'Terminal Job',
					'hook'    => AIPS_Job_Registry::DEFAULT_TICK_HOOK,
					'handler' => function () {
						return AIPS_Job_Slice_Result::failure( array( 'embeddings disabled' ) );
					},
				);
				return $defs;
			}
		);

		$this->manager = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->repository, $this->cron_manager );
		$job_id        = $this->manager->dispatch( 'mock_terminal_job' );
		$this->manager->handle_tick( $job_id );

		$record = $this->manager->get_job( $job_id );
		$this->assertTrue( $record->is_failed() );
		$this->assertSame( 0, $record->get_attempts() );
		$this->assertStringContainsString( 'embeddings disabled', (string) $record->get_error_message() );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
	}

	public function test_pause_during_slice_is_not_overwritten_by_completion() {
		$repository = $this->repository;
		add_filter(
			'aips_registered_jobs',
			function ( $defs ) use ( $repository ) {
				$defs['mock_pause_job'] = array(
					'label'   => 'Pause Job',
					'hook'    => AIPS_Job_Registry::DEFAULT_TICK_HOOK,
					'handler' => function ( AIPS_Job_Context $context ) use ( $repository ) {
						$repository->update( $context->get_job_id(), array( 'status' => AIPS_Job_Record::STATUS_PAUSED ) );
						return AIPS_Job_Slice_Result::complete( 1 );
					},
				);
				return $defs;
			}
		);

		$this->manager = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->repository, $this->cron_manager );
		$job_id        = $this->manager->dispatch( 'mock_pause_job' );
		$this->manager->handle_tick( $job_id );

		$record = $this->manager->get_job( $job_id );
		$this->assertTrue( $record->is_paused() );
		$this->assertSame( 1, $record->get_processed() );
	}
}

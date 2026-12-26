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
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_jobs" );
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

	/**
	 * Manager with one job type whose slices run the given callback.
	 *
	 * @param callable                 $handler    Receives the job context.
	 * @param AIPS_Job_Repository|null $repository Job storage.
	 * @return string ID of a queued job of that type.
	 */
	private function dispatch_with_handler( callable $handler, ?AIPS_Job_Repository $repository = null ): string {
		add_filter(
			'aips_registered_jobs',
			static function ( $defs ) use ( $handler ) {
				$defs['mock_control_job'] = array(
					'label'   => 'Control Job',
					'hook'    => AIPS_Job_Registry::DEFAULT_TICK_HOOK,
					'handler' => $handler,
				);
				return $defs;
			}
		);
		$this->manager = new AIPS_Job_Manager( new AIPS_Job_Registry(), $repository ?: $this->repository, $this->cron_manager );

		return $this->manager->dispatch( 'mock_control_job' );
	}

	public function test_pause_during_the_last_slice_does_not_keep_the_job_open() {
		$slices = 0;
		$job_id = $this->dispatch_with_handler( function ( AIPS_Job_Context $context ) use ( &$slices ) {
			++$slices;
			$this->assertTrue( $this->manager->pause( $context->get_job_id() ) );
			return AIPS_Job_Slice_Result::complete( 1 );
		} );
		$this->manager->handle_tick( $job_id );

		$record = $this->manager->get_job( $job_id );
		$this->assertTrue( $record->is_completed() );
		$this->assertSame( 1, $record->get_processed() );
		$this->assertFalse( $this->manager->resume( $job_id ), 'Resuming would repeat the finished slice.' );
		$this->manager->handle_tick( $job_id );
		$this->assertSame( 1, $slices );
	}

	public function test_pause_during_an_unfinished_slice_keeps_the_job_paused() {
		$job_id = $this->dispatch_with_handler( function ( AIPS_Job_Context $context ) {
			$this->manager->pause( $context->get_job_id() );
			return AIPS_Job_Slice_Result::continue( 1, 7 );
		} );
		$this->manager->handle_tick( $job_id );

		$record = $this->manager->get_job( $job_id );
		$this->assertTrue( $record->is_paused() );
		$this->assertSame( 7, $record->get_cursor_id() );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
	}

	public function test_pause_and_resume_during_the_last_slice_completes_the_job() {
		$job_id = $this->dispatch_with_handler( function ( AIPS_Job_Context $context ) {
			$this->manager->pause( $context->get_job_id() );
			$this->assertTrue( $this->manager->resume( $context->get_job_id() ) );
			return AIPS_Job_Slice_Result::complete( 1 );
		} );
		$this->manager->handle_tick( $job_id );

		$this->assertTrue( $this->manager->get_job( $job_id )->is_completed() );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
	}

	public function test_resumed_job_waits_for_its_previous_slice_to_exit() {
		$slices = 0;
		$job_id = $this->dispatch_with_handler( static function () use ( &$slices ) {
			++$slices;
			return AIPS_Job_Slice_Result::complete( 1 );
		} );

		// The previous slice works in another request, so on another connection.
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = AIPS_Job_Manager::get_slice_lock( $job_id );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );
		try {
			wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
			$this->manager->handle_tick( $job_id );

			$this->assertSame( 0, $slices );
			$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $this->manager->get_status( $job_id ) );
			$this->assertGreaterThan( time(), (int) $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
		} finally {
			$other->close();
		}

		// Closing a connection frees its locks shortly afterwards.
		$this->assertTrue( AIPS_Lock::acquire_connection( $lock, 5 ) );
		AIPS_Lock::release_connection( $lock );
		$this->manager->handle_tick( $job_id );
		$this->assertSame( 1, $slices );
		$this->assertTrue( $this->manager->get_job( $job_id )->is_completed() );
	}

	/**
	 * Another request changes the job right after this one has read it.
	 *
	 * @dataProvider provide_outdated_actions
	 */
	public function test_action_does_not_overwrite_a_newer_status( string $action, string $read, string $now ) {
		$repository = new class() extends AIPS_Job_Repository {
			public $newer_status = '';

			public function find( string $job_id ): ?AIPS_Job_Record {
				$record = parent::find( $job_id );
				if ( '' !== $this->newer_status ) {
					$status             = $this->newer_status;
					$this->newer_status = '';
					$this->update( $job_id, array( 'status' => $status ) );
				}
				return $record;
			}
		};
		$job_id = $this->dispatch_with_handler( '__return_null', $repository );
		wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
		$repository->update( $job_id, array( 'status' => $read ) );
		$repository->newer_status = $now;

		$this->assertFalse( $this->manager->$action( $job_id ) );
		$this->assertSame( $now, $this->manager->get_status( $job_id ) );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
		$this->assertSame( array(), ( new AIPS_Job_Timeline_Service() )->get_timeline( $job_id )['items'] );
	}

	public static function provide_outdated_actions(): array {
		return array(
			'pause after completion' => array( 'pause', 'running', 'completed' ),
			'resume after cancel'    => array( 'resume', 'paused', 'cancelled' ),
			'cancel after completion' => array( 'cancel', 'running', 'completed' ),
			'second retry'           => array( 'retry', 'failed', 'running' ),
		);
	}

	public function test_pause_works_when_a_slice_starts_in_the_meantime() {
		$job_id = $this->dispatch_with_handler( '__return_null' );
		$stale  = $this->repository->find( $job_id );
		$this->repository->update( $job_id, array( 'status' => AIPS_Job_Record::STATUS_RUNNING ) );

		$method = new ReflectionMethod( AIPS_Job_Manager::class, 'change_status' );
		$method->setAccessible( true );
		$this->assertTrue( $method->invoke( $this->manager, $stale, array( 'pending', 'running' ), array( 'status' => 'paused' ) ) );
	}

	/**
	 * @dataProvider provide_failed_writes
	 */
	public function test_action_reports_a_failed_write( string $action, string $status ) {
		$repository = new class() extends AIPS_Job_Repository {
			public function update_if_status( string $job_id, string $expected_status, array $fields ): int|false {
				return false;
			}
		};
		$job_id = $this->dispatch_with_handler( '__return_null', $repository );
		wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
		$repository->update( $job_id, array( 'status' => $status ) );

		$this->assertFalse( $this->manager->$action( $job_id ) );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
		$this->assertSame( array(), ( new AIPS_Job_Timeline_Service() )->get_timeline( $job_id )['items'] );
	}

	public static function provide_failed_writes(): array {
		return array( 'resume' => array( 'resume', 'paused' ), 'retry' => array( 'retry', 'failed' ) );
	}

	// -------------------------------------------------------------------------
	// Slice marker and saved position
	// -------------------------------------------------------------------------

	private function get_marker( string $job_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT slice_until FROM {$wpdb->prefix}aips_jobs WHERE job_id = %s", $job_id ) );
	}

	/**
	 * The previous slice lost its connection, and its lock with it.
	 */
	public function test_resumed_job_waits_for_a_slice_whose_lock_was_lost() {
		$slices = 0;
		$job_id = $this->dispatch_with_handler( static function () use ( &$slices ) {
			++$slices;
			return AIPS_Job_Slice_Result::complete( 1 );
		} );
		$previous = new AIPS_Job_Slice_Marker( $this->repository, $job_id, 900 );
		$this->assertTrue( $previous->take() );

		wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
		$this->manager->handle_tick( $job_id );

		$this->assertSame( 0, $slices );
		$this->assertGreaterThan( time(), (int) $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
		$this->assertGreaterThan( time(), $this->get_marker( $job_id ), 'The waiting tick must not clear the marker.' );

		$previous->release();
		$this->manager->handle_tick( $job_id );
		$this->assertSame( 1, $slices );
	}

	public function test_marker_is_held_during_a_slice_and_cleared_after_it() {
		$during = 0;
		$job_id = $this->dispatch_with_handler( function ( AIPS_Job_Context $context ) use ( &$during ) {
			$during = $this->get_marker( $context->get_job_id() );
			throw new RuntimeException( 'Boom' );
		} );

		$this->manager->handle_tick( $job_id );

		$this->assertGreaterThan( time(), $during );
		$this->assertSame( 0, $this->get_marker( $job_id ) );
	}

	public function test_marker_of_a_killed_slice_expires() {
		$slices = 0;
		$job_id = $this->dispatch_with_handler( static function () use ( &$slices ) {
			++$slices;
			return AIPS_Job_Slice_Result::complete( 1 );
		} );
		$this->repository->update( $job_id, array( 'slice_until' => time() - 1 ) );

		$this->manager->handle_tick( $job_id );

		$this->assertSame( 1, $slices );
	}

	public function test_slice_that_was_taken_over_writes_nothing() {
		$job_id = $this->dispatch_with_handler( function ( AIPS_Job_Context $context ) {
			$this->repository->update( $context->get_job_id(), array( 'slice_until' => time() + 5000, 'processed' => 7 ) );
			// Expiries have a resolution of one second.
			sleep( 1 );
			$this->assertFalse( $context->checkpoint( 1, 0, 1 ) );
			return AIPS_Job_Slice_Result::complete( 1 );
		} );

		$this->manager->handle_tick( $job_id );

		$record = $this->manager->get_job( $job_id );
		$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $record->get_status() );
		$this->assertSame( 7, $record->get_processed() );
		$this->assertGreaterThan( time() + 4000, $this->get_marker( $job_id ), 'The marker belongs to the other slice.' );
	}

	public function test_checkpoint_saves_the_position_and_counts_items_once() {
		$seen   = null;
		$job_id = $this->dispatch_with_handler( function ( AIPS_Job_Context $context ) use ( &$seen ) {
			$context->checkpoint( 1, 0, 1 );
			$context->checkpoint( 1, 1, 2 );
			$seen = $this->repository->find( $context->get_job_id() );
			return AIPS_Job_Slice_Result::continue( 2, 3, 1 );
		} );

		$this->manager->handle_tick( $job_id );

		$this->assertSame( array( 1, 1, 2 ), array( $seen->get_processed(), $seen->get_failed(), $seen->get_cursor_id() ) );
		$record = $this->manager->get_job( $job_id );
		$this->assertSame( array( 2, 1, 3 ), array( $record->get_processed(), $record->get_failed(), $record->get_cursor_id() ) );
	}

	public function test_failed_slice_retries_from_the_saved_position() {
		$cursors = array();
		$job_id  = $this->dispatch_with_handler( static function ( AIPS_Job_Context $context ) use ( &$cursors ) {
			$cursors[] = $context->get_cursor_id();
			if ( 1 === count( $cursors ) ) {
				$context->checkpoint( 1, 0, 1 );
				throw new RuntimeException( 'Boom' );
			}
			return AIPS_Job_Slice_Result::complete( 1 );
		} );

		$this->manager->handle_tick( $job_id );
		$this->manager->handle_tick( $job_id );

		$this->assertSame( array( 0, 1 ), $cursors );
		$this->assertSame( 2, $this->manager->get_job( $job_id )->get_processed() );
	}

	private function repository_that_cannot_save_progress(): AIPS_Job_Repository {
		return new class() extends AIPS_Job_Repository {
			public function increment_progress( string $job_id, int $processed_inc, int $failed_inc = 0, ?int $cursor_id = null ): bool {
				return false;
			}
		};
	}

	public function test_job_stops_when_its_position_cannot_be_saved() {
		$job_id = $this->dispatch_with_handler(
			static function () {
				return AIPS_Job_Slice_Result::continue( 1, 1 );
			},
			$this->repository_that_cannot_save_progress()
		);

		$this->manager->handle_tick( $job_id );

		$record = $this->manager->get_job( $job_id );
		$this->assertTrue( $record->is_failed() );
		$this->assertStringContainsString( 'position could not be saved', $record->get_error_message() );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
	}

	public function test_finished_or_idle_slice_survives_an_unsaved_position() {
		$results = array( AIPS_Job_Slice_Result::continue( 0, 0 ), AIPS_Job_Slice_Result::complete( 1 ) );
		$job_id  = $this->dispatch_with_handler(
			static function () use ( &$results ) {
				return array_shift( $results );
			},
			$this->repository_that_cannot_save_progress()
		);

		$this->manager->handle_tick( $job_id );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $this->manager->get_status( $job_id ), 'Nothing was done, so nothing can repeat.' );
		$this->manager->handle_tick( $job_id );
		$this->assertTrue( $this->manager->get_job( $job_id )->is_completed() );
	}

	public function test_bulk_generation_saves_its_position_after_each_post() {
		$seen = array();
		AIPS_Bulk_Generator_Service::register_strategy( 'checkpoint_strat', function ( $item, $job_id ) use ( &$seen ) {
			$record = $this->repository->find( $job_id );
			$seen[] = array( $item, $record->get_cursor_id(), $record->get_processed() );
			return $item;
		} );
		try {
			$job_id = $this->manager->dispatch(
				AIPS_Job_Registry::TYPE_BULK_POST_GENERATION,
				array( 'items' => array( 10, 20, 30 ), 'strategy' => 'checkpoint_strat' ),
				array( 'total' => 3 )
			);
			$this->manager->handle_tick( $job_id );
		} finally {
			AIPS_Bulk_Generator_Service::reset_strategies();
		}

		$this->assertSame( array( array( 10, 0, 0 ), array( 20, 1, 1 ), array( 30, 2, 2 ) ), $seen );
		$this->assertSame( 3, $this->manager->get_job( $job_id )->get_processed() );
	}

	/**
	 * Logger that keeps its messages.
	 */
	private function create_logger(): AIPS_Logger {
		return new class() extends AIPS_Logger {
			public $messages = array();

			public function log( $message, $level = 'info', $context = array() ) {
				$this->messages[] = $level . ': ' . $message;
			}
		};
	}

	public function test_a_tick_that_cannot_be_scheduled_is_logged() {
		$logger = $this->create_logger();
		$job_id = $this->dispatch_with_handler( static function () {
			return new AIPS_Job_Slice_Result( 1, 0, 1, false );
		} );
		wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
		$manager = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->repository, $this->cron_manager, $logger );

		add_filter( 'pre_schedule_event', '__return_false' );
		$manager->handle_tick( $job_id );
		remove_filter( 'pre_schedule_event', '__return_false' );

		$this->assertContains( "error: Job {$job_id}: its next tick could not be scheduled.", $logger->messages );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $manager->get_status( $job_id ) );
	}

	public function test_dispatch_sync_says_why_a_job_was_not_saved() {
		$logger     = $this->create_logger();
		$repository = new class() extends AIPS_Job_Repository {
			public function insert( array $data ): bool {
				return false;
			}
		};
		$manager    = new AIPS_Job_Manager( $this->registry, $repository, $this->cron_manager, $logger );

		$record = $manager->dispatch_sync( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE );

		$this->assertTrue( $record->is_failed() );
		$this->assertSame( 'The background job could not be saved.', $record->get_error_message() );
		$this->assertCount( 1, $logger->messages );
		$this->assertStringContainsString( $record->get_job_id(), $logger->messages[0] );
	}

	public function test_recovery_logs_a_failed_write() {
		$logger     = $this->create_logger();
		$repository = new class() extends AIPS_Job_Repository {
			public function update_if_status( string $job_id, string $expected_status, array $fields ): int|false {
				return false;
			}
		};
		$job_id     = wp_generate_uuid4();
		$repository->insert( array( 'job_id' => $job_id, 'job_type' => AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, 'status' => 'running', 'updated_at' => time() - DAY_IN_SECONDS ) );

		$manager = new AIPS_Job_Manager( $this->registry, $repository, $this->cron_manager, $logger );

		$this->assertSame( 0, $manager->recover_stalled_jobs() );
		$this->assertSame( array( "error: Stalled job {$job_id} could not be changed to pending: the database write failed." ), $logger->messages );
	}
}

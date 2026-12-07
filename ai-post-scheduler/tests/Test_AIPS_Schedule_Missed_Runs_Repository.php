<?php
/**
 * Tests for PR 3: missed-run ledger, slot recording, and post slot meta.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Schedule_Missed_Runs_Repository extends WP_UnitTestCase {

	/** @var AIPS_Schedule_Missed_Runs_Repository */
	private $repo;

	public function setUp(): void {
		parent::setUp();
		$db_manager = new AIPS_DB_Manager();
		$db_manager->install_tables();
		$this->repo = new AIPS_Schedule_Missed_Runs_Repository();
	}

	public function tearDown(): void {
		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}aips_schedule_missed_runs" );
		parent::tearDown();
	}

	public function test_record_missed_slot_is_idempotent_on_unique_key() {
		$slot_time = strtotime( '2026-12-06 10:00:00 UTC' );

		$id1 = $this->repo->record_missed_slot( 10, $slot_time, 'failed_run', 2 );
		$id2 = $this->repo->record_missed_slot( 10, $slot_time, 'safety_sweep', 2 );

		$this->assertGreaterThan( 0, $id1 );
		$this->assertSame( $id1, $id2, 'Duplicate (schedule_id, slot_time) must not insert a second ledger row.' );

		$row = $this->repo->get_by_id( $id1 );
		$this->assertNull( $row->post_ids, 'Empty post_ids must persist as SQL NULL, not empty string.' );

		$counts = $this->repo->count_pending_by_schedule();
		$this->assertSame( 1, $counts[10]['slots'] );
		$this->assertSame( 2, $counts[10]['posts'] );
	}

	public function test_defer_slot_with_empty_post_ids_stores_sql_null() {
		$slot_time = strtotime( '2026-12-06 10:30:00 UTC' );
		$id        = $this->repo->record_missed_slot( 15, $slot_time, 'failed_run', 2, array( 101 ) );

		$this->assertTrue( $this->repo->defer_slot( $id, time() + 300, true, 2, array() ) );
		$row = $this->repo->get_by_id( $id );
		$this->assertNull( $row->post_ids, 'Deferring with empty post_ids must store SQL NULL.' );
	}

	public function test_claim_defer_and_mark_done_lifecycle() {
		$slot_time = strtotime( '2026-12-06 11:00:00 UTC' );
		$id        = $this->repo->record_missed_slot( 20, $slot_time, 'cron_gap', 3 );

		$this->assertTrue( $this->repo->claim_slot( $id, 900 ) );
		$this->assertFalse( $this->repo->claim_slot( $id, 900 ), 'Concurrent worker must not claim an active running lease.' );

		$this->assertTrue( $this->repo->defer_slot( $id, time() + 300, true, 2, array( 501 ) ) );
		$row = $this->repo->get_by_id( $id );
		$this->assertSame( 'pending', $row->status );
		$this->assertSame( 1, (int) $row->attempts );
		$this->assertSame( 2, (int) $row->remaining_quantity );

		$this->assertTrue( $this->repo->mark_done( $id, array( 501, 502, 503 ) ) );
		$done_row = $this->repo->get_by_id( $id );
		$this->assertSame( 'done', $done_row->status );
		$this->assertSame( 0, (int) $done_row->remaining_quantity );
	}

	public function test_failed_claimed_run_records_ledger_row() {
		$slot_time = strtotime( '2026-12-06 12:00:00 UTC' );
		$repo      = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$history   = $this->createMock( AIPS_History_Service_Interface::class );
		$logger    = $this->createMock( AIPS_Logger_Interface::class );
		$handler   = new AIPS_Schedule_Result_Handler( $repo, $history, null, $logger );

		$schedule = (object) array(
			'schedule_id'   => 77,
			'template_id'   => 5,
			'name'          => 'Hourly Tech',
			'frequency'     => 'hourly',
			'post_quantity' => 2,
			'slot_time'     => $slot_time,
		);

		$handler->handle_post_execution_cleanup( $schedule, new WP_Error( 'gen_fail', 'boom' ) );

		$row = $this->repo->get_by_schedule_and_slot( 77, $slot_time );
		$this->assertNotNull( $row );
		$this->assertSame( 'failed_run', $row->reason );
		$this->assertSame( 2, (int) $row->remaining_quantity );
	}

	public function test_post_manager_writes_schedule_id_and_slot_meta() {
		$template = (object) array(
			'id'            => 5,
			'name'          => 'Test Template',
			'post_status'   => 'draft',
			'post_type'     => 'post',
			'post_author'   => 1,
			'post_category' => 0,
			'post_tags'     => '',
		);

		$slot_key = '88:1765022400:0';
		$pm       = new AIPS_Post_Manager();
		$post_id  = $pm->create_post( array(
			'title'         => 'Attributed Post',
			'content'       => '<p>Body content.</p>',
			'excerpt'       => 'Short summary for the attributed post.',
			'template'      => $template,
			'schedule_id'   => 88,
			'schedule_slot' => $slot_key,
		) );

		$this->assertIsInt( $post_id );
		$this->assertSame( '88', (string) get_post_meta( $post_id, AIPS_Post_Manager::META_SCHEDULE_ID, true ) );
		$this->assertSame( $slot_key, (string) get_post_meta( $post_id, AIPS_Post_Manager::META_SCHEDULE_SLOT, true ) );
		$this->assertTrue( $pm->has_post_for_slot( $slot_key ) );
		$this->assertFalse( $pm->has_post_for_slot( '88:1765022400:1' ) );
	}

	public function test_safety_sweep_queues_missing_slots_without_generating_posts() {
		$now          = AIPS_DateTime::now()->timestamp();
		$last_success = $now - 3 * HOUR_IN_SECONDS;
		$next_run     = $now + HOUR_IN_SECONDS;

		$sched_repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$sched_repo->method( 'get_all' )->with( true )->willReturn( array(
			(object) array(
				'id'               => 91,
				'template_id'      => 5,
				'frequency'        => 'hourly',
				'post_quantity'    => 1,
				'last_success_run' => $last_success,
				'next_run'         => $next_run,
			),
		) );

		$template_repo = $this->createMock( AIPS_Template_Repository::class );
		$template_repo->method( 'get_by_id' )->with( 5 )->willReturn( (object) array(
			'id'            => 5,
			'is_active'     => 1,
			'post_quantity' => 1,
		) );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->never() )->method( 'generate_post' );

		$service = new AIPS_Schedule_Generation_Service(
			$sched_repo,
			$template_repo,
			$generator
		);
		$service->set_missed_runs_repository( $this->repo );

		$queued = $service->run_missed_runs_sweep();

		$this->assertSame( 3, $queued );
		$pending = $this->repo->get_pending_for_schedule( 91 );
		$this->assertCount( 3, $pending );
		$this->assertSame( 'safety_sweep', $pending[0]->reason );
	}

	public function test_safety_sweep_skips_inactive_templates_and_in_flight_slots() {
		$now          = AIPS_DateTime::now()->timestamp();
		$last_success = $now - 3 * HOUR_IN_SECONDS;
		$in_flight    = $now - HOUR_IN_SECONDS;
		$next_run     = $now + HOUR_IN_SECONDS;

		$sched_repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$sched_repo->method( 'get_all' )->with( true )->willReturn( array(
			(object) array(
				'id'               => 92,
				'template_id'      => 6,
				'frequency'        => 'hourly',
				'post_quantity'    => 1,
				'last_success_run' => $last_success,
				'next_run'         => $next_run,
			),
			(object) array(
				'id'               => 93,
				'template_id'      => 7,
				'frequency'        => 'hourly',
				'post_quantity'    => 1,
				'last_success_run' => $last_success,
				'next_run'         => $next_run,
				'run_state'        => wp_json_encode( array(
					'status'        => 'batch_queued',
					'slot_time'     => $in_flight,
					'dispatched_at' => $now - 30,
				) ),
			),
			(object) array(
				'id'               => 94,
				'template_id'      => 7,
				'frequency'        => 'hourly',
				'post_quantity'    => 1,
				'last_success_run' => $last_success,
				'next_run'         => $next_run,
				'run_state'        => wp_json_encode( array(
					'status'    => AIPS_Schedule_Generation_Service::RUN_STATE_YIELDED,
					'slot_time' => $in_flight,
				) ),
			),
		) );

		$template_repo = $this->createMock( AIPS_Template_Repository::class );
		$template_repo->method( 'get_by_id' )->willReturnCallback( function ( $id ) {
			if ( 6 === (int) $id ) {
				return (object) array( 'id' => 6, 'is_active' => 0, 'post_quantity' => 1 );
			}
			return (object) array( 'id' => 7, 'is_active' => 1, 'post_quantity' => 1 );
		} );

		$batch_service = $this->getMockBuilder( AIPS_Batch_Queue_Service::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'has_pending_slices', 'get_window_seconds' ) )
			->getMock();
		$batch_service->method( 'has_pending_slices' )->willReturn( true );
		$batch_service->method( 'get_window_seconds' )->willReturn( 600 );

		$service = new AIPS_Schedule_Generation_Service(
			$sched_repo,
			$template_repo,
			$this->createMock( AIPS_Generator::class )
		);
		$service->set_missed_runs_repository( $this->repo );
		$service->set_batch_queue_service( $batch_service );

		$queued = $service->run_missed_runs_sweep();

		// Schedule 92 skipped (inactive template); schedules 93 & 94 each miss 2 non-in-flight slots (total 4).
		$this->assertSame( 4, $queued );
		$this->assertCount( 0, $this->repo->get_pending_for_schedule( 92 ) );
		$this->assertNull( $this->repo->get_by_schedule_and_slot( 93, $in_flight ) );
		$this->assertNull( $this->repo->get_by_schedule_and_slot( 94, $in_flight ) );
	}

	public function test_has_post_for_slot_detects_exclude_from_search_cpt_and_ignores_trash() {
		register_post_type( 'aips_hidden_cpt', array(
			'public'              => false,
			'exclude_from_search' => true,
		) );

		try {
			$post_id = self::factory()->post->create( array(
				'post_type'   => 'aips_hidden_cpt',
				'post_status' => 'publish',
			) );
			$slot_key = '99:1765022400:0';
			update_post_meta( $post_id, AIPS_Post_Manager::META_SCHEDULE_SLOT, $slot_key );

			$pm = new AIPS_Post_Manager();
			$this->assertTrue( $pm->has_post_for_slot( $slot_key ), 'has_post_for_slot must detect exclude_from_search CPTs.' );
			$this->assertSame( $post_id, $pm->get_post_id_for_slot( $slot_key ) );
			$this->assertSame( 0, $pm->get_post_id_for_slot( '' ) );

			wp_trash_post( $post_id );
			$this->assertFalse( $pm->has_post_for_slot( $slot_key ), 'Trashed posts must not count as existing slot posts.' );
			$this->assertSame( 0, $pm->get_post_id_for_slot( $slot_key ) );
		} finally {
			unregister_post_type( 'aips_hidden_cpt' );
		}
	}

	public function test_last_success_run_uses_slot_time_instead_of_wall_clock() {
		$slot_time = strtotime( '2026-12-06 10:00:00 UTC' );
		$repo      = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$history   = $this->createMock( AIPS_History_Service_Interface::class );
		$logger    = $this->createMock( AIPS_Logger_Interface::class );
		$handler   = new AIPS_Schedule_Result_Handler( $repo, $history, null, $logger );

		$schedule = (object) array(
			'schedule_id' => 78,
			'frequency'   => 'hourly',
			'slot_time'   => $slot_time,
		);

		$repo->expects( $this->once() )->method( 'update_last_run' )->with( 78, $this->isType( 'int' ) );
		$repo->expects( $this->once() )->method( 'update_last_success_run' )->with( 78, $slot_time );

		$handler->handle_post_execution_cleanup( $schedule, array( 101 ) );
	}

	public function test_cron_gap_slots_not_recorded_when_ai_generation_prevented() {
		update_option( 'aips_prevent_scheduled_ai_generation', 1 );
		AIPS_Config::get_instance()->flush_option_cache();

		$now      = AIPS_DateTime::now()->timestamp();
		$slot     = $now - 3 * HOUR_IN_SECONDS;
		$schedule = (object) array(
			'id'            => 95,
			'schedule_id'   => 95,
			'template_id'   => 5,
			'name'          => 'Paused Schedule',
			'frequency'     => 'hourly',
			'next_run'      => $slot,
			'post_quantity' => 1,
		);

		$repo       = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$resilience = $this->createMock( AIPS_Resilience_Service::class );
		$limiter    = $this->createMock( AIPS_Post_Generation_Limiter::class );
		$generator  = $this->createMock( AIPS_Generator::class );
		$history    = $this->createMock( AIPS_History_Service_Interface::class );
		$logger     = $this->createMock( AIPS_Logger_Interface::class );

		$resilience->method( 'is_blocking' )->willReturn( false );
		$limiter->method( 'is_enabled' )->willReturn( false );
		$repo->method( 'claim_due_schedule' )->willReturn( true );
		$repo->method( 'get_by_id' )->willReturn( $schedule );

		$runner = $this->getMockBuilder( AIPS_Generation_Execution_Runner::class )
			->setConstructorArgs( array( $history, $logger ) )
			->onlyMethods( array( 'run' ) )
			->getMock();
		$runner->method( 'run' )->willReturnCallback( function ( callable $cb ) {
			return $cb();
		} );

		$service = new AIPS_Schedule_Generation_Service( $repo, null, $generator, $history, null, $logger, $runner );
		$service->set_resilience_service( $resilience );
		$service->set_post_generation_limiter( $limiter );
		$service->set_missed_runs_repository( $this->repo );

		try {
			$result = $service->execute_schedule_with_lock( $schedule );
			$this->assertWPError( $result );
			$this->assertSame( 'ai_calls_disabled', $result->get_error_code() );
			$this->assertCount( 0, $this->repo->get_pending_for_schedule( 95 ), 'No cron_gap slots should be recorded while AI generation is prevented.' );
		} finally {
			delete_option( 'aips_prevent_scheduled_ai_generation' );
			AIPS_Config::get_instance()->flush_option_cache();
		}
	}

	public function test_small_batch_partial_failure_records_remaining_quantity_and_post_ids() {
		update_option( 'aips_generation_delay_seconds', 0 );
		AIPS_Config::get_instance()->flush_option_cache();

		$slot_time = strtotime( '2026-12-06 14:00:00 UTC' );
		$repo      = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$history   = $this->createMock( AIPS_History_Service_Interface::class );
		$logger    = $this->createMock( AIPS_Logger_Interface::class );
		$generator = $this->createMock( AIPS_Generator::class );

		$generator->expects( $this->exactly( 2 ) )
			->method( 'generate_post' )
			->willReturnOnConsecutiveCalls(
				401,
				new WP_Error( 'insufficient_quota', 'Quota exceeded' )
			);

		$schedule = (object) array(
			'id'            => 96,
			'schedule_id'   => 96,
			'template_id'   => 5,
			'name'          => 'Partial Batch',
			'frequency'     => 'hourly',
			'post_quantity' => 3,
			'slot_time'     => $slot_time,
		);
		$template = AIPS_Template_Entry::from_template_and_overrides( 5, (object) array( 'id' => 5, 'name' => 'T', 'prompt_template' => 'Write' ), 3, 0 );
		$context  = new AIPS_Template_Context( $template, null, null, 'scheduled' );

		$service = new AIPS_Schedule_Generation_Service( $repo, null, $generator, $history, null, $logger );
		try {
			list( $overall_result, $finished ) = $service->execute_batch_progress( $schedule, $context, 3, false );
		} finally {
			delete_option( 'aips_generation_delay_seconds' );
			AIPS_Config::get_instance()->flush_option_cache();
		}

		$this->assertFalse( $finished );
		$this->assertWPError( $overall_result );
		$this->assertSame( 'batch_partially_failed', $overall_result->get_error_code() );

		$handler = new AIPS_Schedule_Result_Handler( $repo, $history, null, $logger );
		$this->assertTrue( $handler->is_systemic_error( $overall_result ), 'batch_partially_failed must preserve systemic cause_code.' );

		$handler->handle_post_execution_cleanup( $schedule, $overall_result );
		$row = $this->repo->get_by_schedule_and_slot( 96, $slot_time );
		$this->assertNotNull( $row );
		$this->assertSame( 2, (int) $row->remaining_quantity );
		$this->assertSame( array( 401 ), json_decode( $row->post_ids, true ) );
	}

	public function test_dispatch_large_batch_failure_calls_cleanup_and_returns_wp_error() {
		$slot_time = strtotime( '2026-12-06 15:00:00 UTC' );
		$repo      = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$history   = $this->createMock( AIPS_History_Service_Interface::class );
		$logger    = $this->createMock( AIPS_Logger_Interface::class );

		$batch_service = $this->getMockBuilder( AIPS_Batch_Queue_Service::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'needs_batch_queue', 'dispatch', 'has_pending_slices' ) )
			->getMock();
		$batch_service->method( 'needs_batch_queue' )->willReturn( true );
		$batch_service->method( 'dispatch' )->willReturn( new WP_Error( 'dispatch_failed', 'Failed to schedule batch' ) );

		$result_handler = new AIPS_Schedule_Result_Handler( $repo, $history, null, $logger );
		$service        = new AIPS_Schedule_Generation_Service( $repo, null, $this->createMock( AIPS_Generator::class ), $history, null, $logger, null, $result_handler );
		$service->set_batch_queue_service( $batch_service );

		$schedule = (object) array(
			'id'            => 97,
			'schedule_id'   => 97,
			'template_id'   => 5,
			'name'          => 'Large Fail',
			'frequency'     => 'hourly',
			'post_quantity' => 6,
			'slot_time'     => $slot_time,
		);

		$repo->expects( $this->once() )->method( 'update_last_run' );

		$method = new ReflectionMethod( AIPS_Schedule_Generation_Service::class, 'dispatch_large_batch' );
		$method->setAccessible( true );
		$res = $method->invoke( $service, $schedule, $batch_service, 6, false, null );

		$this->assertWPError( $res );
		$this->assertSame( 'dispatch_failed', $res->get_error_code() );
		$row = $this->repo->get_by_schedule_and_slot( 97, $slot_time );
		$this->assertNotNull( $row );
		$this->assertSame( 'failed_run', $row->reason );
		$this->assertSame( 6, (int) $row->remaining_quantity );
	}

	public function test_yielded_batch_persists_and_restores_original_slot_time() {
		update_option( 'aips_generation_delay_seconds', 0 );
		AIPS_Config::get_instance()->flush_option_cache();

		$original_slot_time = strtotime( '2026-12-06 10:00:00 UTC' );
		$resume_at          = $original_slot_time + 120;
		$repo               = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$history            = $this->createMock( AIPS_History_Service_Interface::class );
		$logger             = $this->createMock( AIPS_Logger_Interface::class );
		$resilience         = $this->createMock( AIPS_Resilience_Service::class );
		$limiter            = $this->createMock( AIPS_Post_Generation_Limiter::class );
		$generator          = $this->createMock( AIPS_Generator::class );

		$resilience->method( 'is_blocking' )->willReturn( false );
		$limiter->method( 'is_enabled' )->willReturn( false );

		$persisted_state = null;
		$repo->method( 'update_run_state' )->willReturnCallback( function ( $id, $state ) use ( &$persisted_state ) {
			$persisted_state = $state;
			return true;
		} );

		$runner = $this->getMockBuilder( AIPS_Generation_Execution_Runner::class )
			->setConstructorArgs( array( $history, $logger ) )
			->onlyMethods( array( 'run' ) )
			->getMock();
		$runner->method( 'run' )->willReturnCallback( function ( callable $cb ) {
			return $cb();
		} );

		$service = new AIPS_Schedule_Generation_Service( $repo, null, $generator, $history, null, $logger, $runner );
		$service->set_resilience_service( $resilience );
		$service->set_post_generation_limiter( $limiter );

		$schedule = (object) array(
			'id'               => 98,
			'schedule_id'      => 98,
			'template_id'      => 5,
			'name'             => 'Yielded Schedule',
			'frequency'        => 'hourly',
			'post_quantity'    => 3,
			'slot_time'        => $original_slot_time,
			'claimed_next_run' => $original_slot_time + HOUR_IN_SECONDS,
		);

		$defer_method = new ReflectionMethod( AIPS_Schedule_Generation_Service::class, 'defer_yielded_batch' );
		$defer_method->setAccessible( true );
		$defer_method->invoke(
			$service,
			$schedule,
			new WP_Error( 'batch_interrupted_timeout', 'Timeout', array( 'completed' => 1, 'total' => 3 ) ),
			null
		);

		$this->assertIsArray( $persisted_state );
		$this->assertSame( $original_slot_time, $persisted_state['slot_time'], 'defer_yielded_batch must persist original slot_time.' );

		// Simulate resume tick at $resume_at: execute_schedule_with_lock must restore original slot_time.
		$resumed_schedule = (object) array(
			'id'            => 98,
			'schedule_id'   => 98,
			'template_id'   => 5,
			'name'          => 'Yielded Schedule',
			'frequency'     => 'hourly',
			'post_quantity' => 3,
			'next_run'      => $resume_at,
			'run_state'     => wp_json_encode( array(
				'status'          => AIPS_Schedule_Generation_Service::RUN_STATE_YIELDED,
				'completed'       => 1,
				'total'           => 3,
				'slot_time'       => $original_slot_time,
				'resume_next_run' => $original_slot_time + HOUR_IN_SECONDS,
			) ),
		);

		$repo->method( 'claim_due_schedule' )->willReturn( true );
		$repo->method( 'get_batch_progress' )->willReturn( array(
			'completed'  => 1,
			'total'      => 3,
			'last_index' => 0,
			'post_ids'   => array( 501 ),
		) );

		$captured_slot_times = array();
		$generator->expects( $this->exactly( 2 ) )
			->method( 'generate_post' )
			->willReturnCallback( function ( $context ) use ( &$captured_slot_times ) {
				$ctx                   = $context->get_trigger_context();
				$captured_slot_times[] = $ctx['schedule_slot'];
				return 502;
			} );

		$repo->expects( $this->once() )
			->method( 'update_last_success_run' )
			->with( 98, $original_slot_time );

		try {
			$service->execute_schedule_with_lock( $resumed_schedule );
		} finally {
			delete_option( 'aips_generation_delay_seconds' );
			AIPS_Config::get_instance()->flush_option_cache();
		}

		$this->assertSame(
			array(
				sprintf( '98:%d:1', $original_slot_time ),
				sprintf( '98:%d:2', $original_slot_time ),
			),
			$captured_slot_times,
			'Resumed yielded batch must attribute posts to the original slot_time.'
		);
	}
}

<?php
/**
 * Tests for PR 4: AIPS_Schedule_Catchup_Service and AIPS_Recovery_Budget.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Schedule_Catchup_Service extends WP_UnitTestCase {

	/** @var AIPS_Schedule_Missed_Runs_Repository */
	private $missed_repo;

	public function setUp(): void {
		parent::setUp();
		( new AIPS_DB_Manager() )->install_tables();
		$this->missed_repo = new AIPS_Schedule_Missed_Runs_Repository();
		delete_option( 'aips_catchup_mode' );
		delete_option( 'aips_catchup_max_posts_per_tick' );
		delete_option( 'aips_catchup_max_age_hours' );
		delete_option( 'aips_catchup_max_attempts' );
		delete_option( 'aips_catchup_include_paused' );
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		delete_option( 'aips_generation_delay_seconds' );
		AIPS_Config::get_instance()->flush_option_cache();
		AIPS_Correlation_ID::reset();
	}

	public function tearDown(): void {
		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}aips_schedule_missed_runs" );
		delete_option( 'aips_catchup_mode' );
		delete_option( 'aips_catchup_max_posts_per_tick' );
		delete_option( 'aips_catchup_max_age_hours' );
		delete_option( 'aips_catchup_max_attempts' );
		delete_option( 'aips_catchup_include_paused' );
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		delete_option( 'aips_generation_delay_seconds' );
		AIPS_Config::get_instance()->flush_option_cache();
		AIPS_Correlation_ID::reset();
		parent::tearDown();
	}

	private function make_schedule( int $id = 10, string $frequency = 'daily', int $is_active = 1 ): object {
		return (object) array(
			'id'                   => $id,
			'schedule_id'          => $id,
			'template_id'          => 5,
			'frequency'            => $frequency,
			'topic'                => 'Catchup Topic',
			'is_active'            => $is_active,
			'post_quantity'        => 1,
			'article_structure_id' => 0,
			'run_state'            => null,
		);
	}

	private function make_template(): object {
		return (object) array(
			'id'                   => 5,
			'name'                 => 'Catchup Template',
			'is_active'            => 1,
			'post_quantity'        => 1,
			'article_structure_id' => 0,
			'post_status'          => 'publish',
			'post_type'            => 'post',
			'post_author'          => 1,
			'post_category'        => 0,
			'prompt_template'      => 'Write about {{topic}}',
		);
	}

	public function test_tick_respects_active_lease_and_recovers_expired_lease() {
		$key = 'aips_lock_aips_catchup';
		$active = array( 'token' => 'other-worker', 'expires_at' => time() + 300 );
		$repository = new AIPS_Lock_Repository();
		$this->assertTrue( $repository->insert( $key, $active ) );
		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->never() )->method( 'generate_post' );
		$service = new AIPS_Schedule_Catchup_Service( $this->missed_repo, null, null, $generator );
		try {
			$this->assertSame( array( 'status' => 'locked', 'posts_created' => 0 ), $service->run_tick() );
			$this->assertSame( $active, $repository->get( $key ) );
			$this->assertTrue( $repository->delete_if_matches( $key, $active ) );
			$this->assertTrue( $repository->insert( $key, array( 'token' => 'dead-worker', 'expires_at' => time() - 1 ) ) );
			// A kill switch gives the unlocked callback a deterministic result without AI work.
			update_option( 'aips_prevent_scheduled_ai_generation', 1 );
			$this->assertSame( 'ai_calls_disabled', $service->run_tick()['status'] );
			$this->assertNull( $repository->get( $key ) );
		} finally {
			AIPS_Lock::release( 'aips_catchup' );
			delete_option( $key );
		}
	}

	public function test_off_mode_does_not_generate_posts() {
		update_option( 'aips_catchup_mode', 'off' );
		$this->missed_repo->record_missed_slot( 10, time() - 3600, 'failed_run', 1 );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->never() )->method( 'generate_post' );

		$service = new AIPS_Schedule_Catchup_Service( $this->missed_repo, null, null, $generator );
		$result  = $service->process_scheduled_tick();

		$this->assertSame( 'skipped', $result['status'] );
		$this->assertSame( 0, $result['posts_created'] );
	}

	public function test_recovery_budget_respects_breaker_limiter_and_rate_limiter() {
		$resilience = $this->createMock( AIPS_Resilience_Service::class );
		$limiter    = $this->createMock( AIPS_Post_Generation_Limiter::class );

		$resilience->method( 'is_blocking' )->willReturn( true );
		$budget = new AIPS_Recovery_Budget( $resilience, $limiter );
		$res    = $budget->calculate( 3 );
		$this->assertSame( 0, $res['budget'] );
		$this->assertTrue( $res['breaker_blocking'] );

		$resilience_open = $this->createMock( AIPS_Resilience_Service::class );
		$resilience_open->method( 'is_blocking' )->willReturn( false );
		$resilience_open->method( 'get_rate_limiter_status' )->willReturn( array(
			'enabled'   => true,
			'remaining' => 12, // 12 / 6 = 2 posts max
		) );

		$limiter_room = $this->createMock( AIPS_Post_Generation_Limiter::class );
		$limiter_room->method( 'is_enabled' )->willReturn( true );
		$limiter_room->method( 'get_usage' )->willReturn( array(
			'hourly' => array( 'limit' => 50, 'count' => 39, 'reached' => false ), // (50-39) - 10 = 1 post safe headroom
		) );

		$budget2 = new AIPS_Recovery_Budget( $resilience_open, $limiter_room );
		$res2    = $budget2->calculate( 5 );
		$this->assertSame( 1, $res2['budget'] );
		$this->assertSame( 1, $res2['limiter_headroom'] );
		$this->assertSame( 2, $res2['rate_limit_headroom'] );
	}

	public function test_regular_due_schedules_have_priority_over_catchup() {
		update_option( 'aips_catchup_mode', 'auto' );
		$this->missed_repo->record_missed_slot( 10, time() - 3600, 'failed_run', 1 );

		$sched_repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$sched_repo->method( 'get_due_schedules' )->willReturn( array( $this->make_schedule( 99 ) ) );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->never() )->method( 'generate_post' );

		$service = new AIPS_Schedule_Catchup_Service( $this->missed_repo, $sched_repo, null, $generator );
		$result  = $service->process_scheduled_tick();

		$this->assertSame( 'deferred_for_regular', $result['status'] );
		$this->assertSame( 0, $result['posts_created'] );
	}

	public function test_systemic_error_stops_tick_without_incrementing_attempts() {
		update_option( 'aips_catchup_mode', 'auto' );
		$slot_time = time() - 3600;
		$slot_id   = $this->missed_repo->record_missed_slot( 10, $slot_time, 'failed_run', 1 );

		$sched_repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$sched_repo->method( 'get_due_schedules' )->willReturn( array() );
		$sched_repo->method( 'get_by_id' )->with( 10 )->willReturn( $this->make_schedule( 10 ) );

		$tpl_repo = $this->createMock( AIPS_Template_Repository::class );
		$tpl_repo->method( 'get_by_id' )->with( 5 )->willReturn( $this->make_template() );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->once() )
			->method( 'generate_post' )
			->willReturn( new WP_Error( 'circuit_breaker_open', 'Breaker open' ) );

		$budget = $this->createMock( AIPS_Recovery_Budget::class );
		$budget->method( 'calculate' )->willReturn( array(
			'budget'              => 3,
			'limiter_headroom'    => 3,
			'rate_limit_headroom' => 3,
			'breaker_blocking'    => false,
		) );

		$post_manager = $this->createMock( AIPS_Post_Manager::class );
		$post_manager->method( 'get_post_id_for_slot' )->willReturn( 0 );

		$service = new AIPS_Schedule_Catchup_Service(
			$this->missed_repo,
			$sched_repo,
			$tpl_repo,
			$generator,
			null,
			$post_manager,
			null,
			$budget
		);
		$service->process_scheduled_tick();

		$row = $this->missed_repo->get_by_id( $slot_id );
		$this->assertSame( 'pending', $row->status );
		$this->assertSame( 0, (int) $row->attempts, 'Systemic error must not increment catch-up attempts.' );
		$this->assertGreaterThan( time(), (int) $row->next_attempt_at );
	}

	public function test_crash_after_post_idempotency_skips_existing_slot_index() {
		update_option( 'aips_catchup_mode', 'manual' );
		$slot_time = time() - 3600;
		$slot_id   = $this->missed_repo->record_missed_slot( 10, $slot_time, 'failed_run', 2 );
		$slot      = $this->missed_repo->get_by_id( $slot_id );

		$post_manager = $this->createMock( AIPS_Post_Manager::class );
		$post_manager->method( 'get_post_id_for_slot' )->willReturnCallback(
			function ( $key ) use ( $slot_time ) {
				return $key === "10:{$slot_time}:0" ? 776 : 0;
			}
		);

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->once() )->method( 'generate_post' )->willReturn( 777 );

		$sched_repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$sched_repo->expects( $this->once() )->method( 'update_last_success_run' );

		$service = new AIPS_Schedule_Catchup_Service(
			$this->missed_repo,
			$sched_repo,
			null,
			$generator,
			null,
			$post_manager
		);

		$res = $service->run_catchup_slot( $slot, $this->make_schedule( 10 ), $this->make_template(), 3 );
		$this->assertSame( 1, $res['created'] );

		$updated = $this->missed_repo->get_by_id( $slot_id );
		$this->assertSame( 'done', $updated->status );
		$this->assertSame( array( 776, 777 ), json_decode( (string) $updated->post_ids, true ) );
	}

	public function test_crash_after_insert_multi_tick_preserves_total_quantity_and_trailing_posts() {
		$slot_time = time() - 3600;
		$slot_id   = $this->missed_repo->record_missed_slot( 10, $slot_time, 'failed_run', 3 );
		$slot1     = $this->missed_repo->get_by_id( $slot_id );

		$post_manager = $this->createMock( AIPS_Post_Manager::class );
		$post_manager->method( 'get_post_id_for_slot' )->willReturnCallback(
			function ( $key ) use ( $slot_time ) {
				if ( $key === "10:{$slot_time}:0" ) {
					return 501;
				}
				return 0;
			}
		);

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->exactly( 2 ) )
			->method( 'generate_post' )
			->willReturnOnConsecutiveCalls( 502, 503 );

		$sched_repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$sched_repo->expects( $this->once() )->method( 'update_last_success_run' );

		$service = new AIPS_Schedule_Catchup_Service(
			$this->missed_repo,
			$sched_repo,
			null,
			$generator,
			null,
			$post_manager
		);

		// Tick 1: recovers 501 for index 0, generates 502 for index 1, then hits max_to_create = 1.
		$res1 = $service->run_catchup_slot( $slot1, $this->make_schedule( 10 ), $this->make_template(), 1 );
		$this->assertSame( 1, $res1['created'] );

		$mid = $this->missed_repo->get_by_id( $slot_id );
		$this->assertSame( 'pending', $mid->status );
		$this->assertSame( 1, (int) $mid->remaining_quantity );
		$this->assertSame( array( 501, 502 ), json_decode( (string) $mid->post_ids, true ) );

		// Tick 2: starts at index 2 and generates 503 without dropping trailing post.
		$res2 = $service->run_catchup_slot( $mid, $this->make_schedule( 10 ), $this->make_template(), 3 );
		$this->assertSame( 1, $res2['created'] );

		$done = $this->missed_repo->get_by_id( $slot_id );
		$this->assertSame( 'done', $done->status );
		$this->assertSame( 0, (int) $done->remaining_quantity );
		$this->assertSame( array( 501, 502, 503 ), json_decode( (string) $done->post_ids, true ) );
	}

	public function test_global_ai_generation_prevention_blocks_scheduled_and_manual_ticks() {
		update_option( 'aips_catchup_mode', 'auto' );
		update_option( 'aips_prevent_scheduled_ai_generation', 1 );
		AIPS_Config::get_instance()->flush_option_cache();

		$this->missed_repo->record_missed_slot( 10, time() - 3600, 'failed_run', 1 );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->never() )->method( 'generate_post' );

		$service = new AIPS_Schedule_Catchup_Service( $this->missed_repo, null, null, $generator );

		$sched_res = $service->process_scheduled_tick();
		$this->assertSame( 'ai_calls_disabled', $sched_res['status'] );
		$this->assertSame( 0, $sched_res['posts_created'] );

		$manual_res = $service->run_manual_catchup();
		$this->assertSame( 'ai_calls_disabled', $manual_res['status'] );
		$this->assertSame( 0, $manual_res['posts_created'] );
	}

	public function test_global_ai_generation_prevention_mid_slot_defers_without_burning_attempts() {
		$slot_time = time() - 3600;
		$slot_id   = $this->missed_repo->record_missed_slot( 10, $slot_time, 'failed_run', 2 );
		$slot      = $this->missed_repo->get_by_id( $slot_id );

		$post_manager = $this->createMock( AIPS_Post_Manager::class );
		$post_manager->method( 'get_post_id_for_slot' )->willReturn( 0 );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->once() )
			->method( 'generate_post' )
			->willReturnCallback( function () {
				update_option( 'aips_prevent_scheduled_ai_generation', 1 );
				return 801;
			} );

		$service = new AIPS_Schedule_Catchup_Service(
			$this->missed_repo,
			$this->createMock( AIPS_Schedule_Repository_Interface::class ),
			null,
			$generator,
			null,
			$post_manager
		);

		$res = $service->run_catchup_slot( $slot, $this->make_schedule( 10 ), $this->make_template(), 3 );
		$this->assertSame( 1, $res['created'] );
		$this->assertTrue( $res['systemic_stop'] );

		$row = $this->missed_repo->get_by_id( $slot_id );
		$this->assertSame( 'pending', $row->status );
		$this->assertSame( 0, (int) $row->attempts );
		$this->assertSame( 1, (int) $row->remaining_quantity );
		$this->assertSame( array( 801 ), json_decode( (string) $row->post_ids, true ) );
	}

	public function test_run_catchup_slot_uses_template_type_selector_and_invalidates_cache() {
		$slot_time = time() - 3600;
		$slot_id   = $this->missed_repo->record_missed_slot( 10, $slot_time, 'failed_run', 1 );
		$slot      = $this->missed_repo->get_by_id( $slot_id );

		$post_manager = $this->createMock( AIPS_Post_Manager::class );
		$post_manager->method( 'get_post_id_for_slot' )->willReturn( 0 );

		$selector = $this->createMock( AIPS_Template_Type_Selector::class );
		$selector->expects( $this->once() )->method( 'select_structure' )->willReturn( 42 );
		$selector->expects( $this->once() )->method( 'invalidate_count_cache' )->with( 10 );

		$captured_structure = null;
		$generator          = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->once() )
			->method( 'generate_post' )
			->willReturnCallback( function ( $context ) use ( &$captured_structure ) {
				$captured_structure = $context->get_article_structure_id();
				return 888;
			} );

		$sched_repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$sched_repo->expects( $this->once() )->method( 'update_last_success_run' );

		$service = new AIPS_Schedule_Catchup_Service(
			$this->missed_repo,
			$sched_repo,
			null,
			$generator,
			null,
			$post_manager,
			null,
			null,
			null,
			$selector
		);

		$res = $service->run_catchup_slot( $slot, $this->make_schedule( 10 ), $this->make_template(), 1 );
		$this->assertSame( 1, $res['created'] );
		$this->assertSame( 42, $captured_structure );
	}

	public function test_recovery_budget_is_time_exhausted_is_public() {
		$budget = new AIPS_Recovery_Budget(
			$this->createMock( AIPS_Resilience_Service::class ),
			$this->createMock( AIPS_Post_Generation_Limiter::class )
		);
		$this->assertIsBool( $budget->is_time_exhausted() );
	}

	public function test_time_exhausted_mid_slot_defers_remaining_posts_and_stops_tick() {
		update_option( 'aips_catchup_mode', 'auto' );
		update_option( 'aips_generation_delay_seconds', 0 );
		AIPS_Config::get_instance()->flush_option_cache();

		$slot1_id = $this->missed_repo->record_missed_slot( 10, time() - 3600, 'failed_run', 2 );
		$slot2_id = $this->missed_repo->record_missed_slot( 11, time() - 3500, 'failed_run', 1 );

		$sched_repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$sched_repo->method( 'get_due_schedules' )->willReturn( array() );
		$sched_repo->method( 'get_by_id' )->willReturnCallback( function ( $id ) {
			return $this->make_schedule( (int) $id );
		} );

		$tpl_repo = $this->createMock( AIPS_Template_Repository::class );
		$tpl_repo->method( 'get_by_id' )->willReturn( $this->make_template() );

		$post_manager = $this->createMock( AIPS_Post_Manager::class );
		$post_manager->method( 'get_post_id_for_slot' )->willReturn( 0 );

		$budget = $this->createMock( AIPS_Recovery_Budget::class );
		$budget->method( 'calculate' )->willReturn( array(
			'budget'              => 3,
			'limiter_headroom'    => 3,
			'rate_limit_headroom' => 3,
			'breaker_blocking'    => false,
		) );
		// Call 1 (do_run_tick before slot 1): false
		// Call 2 (slot 1 post 0): false
		// Call 3 (slot 1 post 1): true -> stops slot 1 and tick!
		$budget->method( 'is_time_exhausted' )->willReturnOnConsecutiveCalls( false, false, true );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->once() )->method( 'generate_post' )->willReturn( 901 );

		$service = new AIPS_Schedule_Catchup_Service(
			$this->missed_repo,
			$sched_repo,
			$tpl_repo,
			$generator,
			null,
			$post_manager,
			null,
			$budget
		);

		$res = $service->process_scheduled_tick();
		$this->assertSame( 1, $res['posts_created'] );

		$row1 = $this->missed_repo->get_by_id( $slot1_id );
		$this->assertSame( 'pending', $row1->status );
		$this->assertSame( 1, (int) $row1->remaining_quantity );
		$this->assertSame( array( 901 ), json_decode( (string) $row1->post_ids, true ) );

		$row2 = $this->missed_repo->get_by_id( $slot2_id );
		$this->assertSame( 'pending', $row2->status );
	}

	public function test_delay_before_first_propagated_across_schedules_and_guarded_by_time_check() {
		update_option( 'aips_catchup_mode', 'auto' );
		update_option( 'aips_generation_delay_seconds', 1 );
		AIPS_Config::get_instance()->flush_option_cache();

		$this->missed_repo->record_missed_slot( 10, time() - 3600, 'failed_run', 1 );
		$this->missed_repo->record_missed_slot( 11, time() - 3500, 'failed_run', 1 );

		$sched_repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$sched_repo->method( 'get_due_schedules' )->willReturn( array() );
		$sched_repo->method( 'get_by_id' )->willReturnCallback( function ( $id ) {
			return $this->make_schedule( (int) $id );
		} );

		$tpl_repo = $this->createMock( AIPS_Template_Repository::class );
		$tpl_repo->method( 'get_by_id' )->willReturn( $this->make_template() );

		$post_manager = $this->createMock( AIPS_Post_Manager::class );
		$post_manager->method( 'get_post_id_for_slot' )->willReturn( 0 );

		$delay_guard_margins = array();
		$budget              = $this->createMock( AIPS_Recovery_Budget::class );
		$budget->method( 'calculate' )->willReturn( array(
			'budget'              => 3,
			'limiter_headroom'    => 3,
			'rate_limit_headroom' => 3,
			'breaker_blocking'    => false,
		) );
		$budget->method( 'is_time_exhausted' )->willReturnCallback( function ( $margin = 15 ) use ( &$delay_guard_margins ) {
			$delay_guard_margins[] = $margin;
			// Return true for the sleep margin (16 = 1 + 15) so sleep() is skipped cleanly.
			return $margin > 15;
		} );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->exactly( 2 ) )->method( 'generate_post' )->willReturnOnConsecutiveCalls( 911, 912 );

		$service = new AIPS_Schedule_Catchup_Service(
			$this->missed_repo,
			$sched_repo,
			$tpl_repo,
			$generator,
			null,
			$post_manager,
			null,
			$budget
		);

		$res = $service->process_scheduled_tick();
		$this->assertSame( 2, $res['posts_created'] );
		$this->assertContains( 16, $delay_guard_margins, 'Cross-schedule delay must check is_time_exhausted(delay + 15) before sleeping.' );
	}

	public function test_run_tick_sets_and_resets_correlation_id() {
		update_option( 'aips_catchup_mode', 'auto' );
		$this->missed_repo->record_missed_slot( 10, time() - 3600, 'failed_run', 1 );

		$sched_repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$sched_repo->method( 'get_due_schedules' )->willReturn( array() );
		$sched_repo->method( 'get_by_id' )->with( 10 )->willReturn( $this->make_schedule( 10 ) );

		$tpl_repo = $this->createMock( AIPS_Template_Repository::class );
		$tpl_repo->method( 'get_by_id' )->with( 5 )->willReturn( $this->make_template() );

		$post_manager = $this->createMock( AIPS_Post_Manager::class );
		$post_manager->method( 'get_post_id_for_slot' )->willReturn( 0 );

		$captured_corr = null;
		$generator     = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->once() )
			->method( 'generate_post' )
			->willReturnCallback( function ( $context ) use ( &$captured_corr ) {
				$trigger       = $context->get_trigger_context();
				$captured_corr = array(
					'active'  => AIPS_Correlation_ID::get(),
					'trigger' => $trigger['correlation_id'] ?? '',
				);
				return 920;
			} );

		$service = new AIPS_Schedule_Catchup_Service(
			$this->missed_repo,
			$sched_repo,
			$tpl_repo,
			$generator,
			null,
			$post_manager
		);

		$this->assertNull( AIPS_Correlation_ID::get() );
		$service->process_scheduled_tick();

		$this->assertNotEmpty( $captured_corr['active'] );
		$this->assertSame( $captured_corr['active'], $captured_corr['trigger'] );
		$this->assertNull( AIPS_Correlation_ID::get(), 'Correlation ID must be reset after run_tick completes.' );
	}

	public function test_terminal_failure_preserves_partial_progress_and_attempts() {
		global $wpdb;
		$slot_time = time() - 3600;
		$slot_id   = $this->missed_repo->record_missed_slot( 10, $slot_time, 'failed_run', 2 );
		$wpdb->update(
			$wpdb->prefix . 'aips_schedule_missed_runs',
			array( 'attempts' => 2 ),
			array( 'id' => $slot_id ),
			array( '%d' ),
			array( '%d' )
		);
		$slot = $this->missed_repo->get_by_id( $slot_id );

		$post_manager = $this->createMock( AIPS_Post_Manager::class );
		$post_manager->method( 'get_post_id_for_slot' )->willReturn( 0 );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->exactly( 2 ) )
			->method( 'generate_post' )
			->willReturnOnConsecutiveCalls( 950, new WP_Error( 'generation_failed', 'Content error' ) );

		$failed_actions = 0;
		$listener       = function () use ( &$failed_actions ) {
			$failed_actions++;
		};
		add_action( 'aips_catchup_failed', $listener );

		try {
			$service = new AIPS_Schedule_Catchup_Service(
				$this->missed_repo,
				$this->createMock( AIPS_Schedule_Repository_Interface::class ),
				null,
				$generator,
				null,
				$post_manager
			);

			$res = $service->run_catchup_slot( $slot, $this->make_schedule( 10 ), $this->make_template(), 3, 3 );
			$this->assertSame( 1, $res['created'] );
			$this->assertFalse( $res['systemic_stop'] );

			$row = $this->missed_repo->get_by_id( $slot_id );
			$this->assertSame( 'failed', $row->status );
			$this->assertSame( 3, (int) $row->attempts );
			$this->assertSame( 1, (int) $row->remaining_quantity );
			$this->assertSame( array( 950 ), json_decode( (string) $row->post_ids, true ) );
			$this->assertSame( 1, $failed_actions );
		} finally {
			remove_action( 'aips_catchup_failed', $listener );
		}
	}

	/** @dataProvider reservation_busy_errors */
	public function test_reservation_busy_error_is_treated_as_systemic( WP_Error $error ) {
		update_option( 'aips_catchup_mode', 'auto' );
		$slot_time = time() - 3600;
		$slot_id   = $this->missed_repo->record_missed_slot( 10, $slot_time, 'failed_run', 1 );

		$sched_repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$sched_repo->method( 'get_due_schedules' )->willReturn( array() );
		$sched_repo->method( 'get_by_id' )->with( 10 )->willReturn( $this->make_schedule( 10 ) );

		$tpl_repo = $this->createMock( AIPS_Template_Repository::class );
		$tpl_repo->method( 'get_by_id' )->with( 5 )->willReturn( $this->make_template() );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->once() )
			->method( 'generate_post' )
			->willReturn( $error );

		$post_manager = $this->createMock( AIPS_Post_Manager::class );
		$post_manager->method( 'get_post_id_for_slot' )->willReturn( 0 );

		$service = new AIPS_Schedule_Catchup_Service(
			$this->missed_repo,
			$sched_repo,
			$tpl_repo,
			$generator,
			null,
			$post_manager
		);
		$service->process_scheduled_tick();

		$row = $this->missed_repo->get_by_id( $slot_id );
		$this->assertSame( 'pending', $row->status );
		$this->assertSame( 0, (int) $row->attempts );
		$this->assertGreaterThan( time(), (int) $row->next_attempt_at );
	}

	public static function reservation_busy_errors(): array {
		return array(
			'direct' => array( new WP_Error( 'aips_generation_reservation_busy', 'Lock busy' ) ),
			'wrapped' => array( new WP_Error( 'aips_generation_missing_required_content', 'Wrapped lock contention', array( 'cause_code' => 'aips_generation_reservation_busy' ) ) ),
		);
	}

	public function test_preview_includes_backoff_slots_without_making_them_due() {
		$slot_id = $this->missed_repo->record_missed_slot( 10, time() - 3600, 'failed_run', 2 );
		$this->missed_repo->defer_slot( $slot_id, time() + 3600, false, 2, array() );
		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->never() )->method( 'generate_post' );
		$service = new AIPS_Schedule_Catchup_Service( $this->missed_repo, null, null, $generator );
		$global_preview = $service->preview();
		$schedule_preview = $service->preview( 10 );
		$this->assertSame( 1, $global_preview['slots'] );
		$this->assertSame( 2, $global_preview['posts'] );
		$this->assertSame( $global_preview['slots'], $schedule_preview['slots'] );
		$this->assertSame( $global_preview['posts'], $schedule_preview['posts'] );
		$this->assertSame( array(), $this->missed_repo->get_pending() );
		$this->assertGreaterThan( time(), (int) $this->missed_repo->get_by_id( $slot_id )->next_attempt_at );
	}

	public function test_orphaned_slot_for_deleted_template_is_marked_skipped() {
		update_option( 'aips_catchup_mode', 'auto' );
		$slot_id = $this->missed_repo->record_missed_slot( 10, time() - 3600, 'failed_run', 1 );

		$sched_repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$sched_repo->method( 'get_due_schedules' )->willReturn( array() );
		$sched_repo->method( 'get_by_id' )->with( 10 )->willReturn( $this->make_schedule( 10 ) );

		$tpl_repo = $this->createMock( AIPS_Template_Repository::class );
		$tpl_repo->method( 'get_by_id' )->with( 5 )->willReturn( null );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->never() )->method( 'generate_post' );

		$service = new AIPS_Schedule_Catchup_Service(
			$this->missed_repo,
			$sched_repo,
			$tpl_repo,
			$generator
		);

		$service->process_scheduled_tick();
		$this->assertSame( 'skipped', $this->missed_repo->get_by_id( $slot_id )->status );
	}

	public function test_run_manual_catchup_rejects_invalid_mode_strings() {
		update_option( 'aips_catchup_mode', 'unexpected_mode' );
		$this->missed_repo->record_missed_slot( 10, time() - 3600, 'failed_run', 1 );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->never() )->method( 'generate_post' );

		$service = new AIPS_Schedule_Catchup_Service( $this->missed_repo, null, null, $generator );
		$result  = $service->run_manual_catchup();

		$this->assertSame( 'skipped', $result['status'] );
		$this->assertSame( 0, $result['posts_created'] );
	}

	public function test_skip_slots_without_schedule_id_skips_backed_off_rows() {
		$slot_id = $this->missed_repo->record_missed_slot( 10, time() - 3600, 'failed_run', 1 );
		$this->missed_repo->defer_slot( $slot_id, time() + 3600, true, 1, array() );

		$service = new AIPS_Schedule_Catchup_Service( $this->missed_repo );
		$skipped = $service->skip_slots( null );

		$this->assertSame( 1, $skipped );
		$this->assertSame( 'skipped', $this->missed_repo->get_by_id( $slot_id )->status );
	}

	public function test_generator_does_not_emit_generation_failed_notification_for_catchup_context() {
		$ai_service = $this->createMock( AIPS_AI_Service_Interface::class );
		$ai_service->method( 'is_available' )->willReturn( false );

		$history_container = $this->createMock( AIPS_History_Container::class );
		$history_container->method( 'with_session' )->willReturnSelf();
		$history_container->method( 'get_id' )->willReturn( 1 );

		$history_service = $this->createMock( AIPS_History_Service_Interface::class );
		$history_service->method( 'create' )->willReturn( $history_container );

		$generator = new AIPS_Generator(
			$this->createMock( AIPS_Logger_Interface::class ),
			$ai_service,
			null,
			null,
			null,
			null,
			$history_service
		);

		$template_entry = AIPS_Template_Entry::from_template_and_overrides( 5, $this->make_template(), 1, 0 );
		$catchup_ctx    = new AIPS_Template_Context( $template_entry, null, 'Topic', 'catchup' );

		$fired = 0;
		$cb    = function () use ( &$fired ) {
			$fired++;
		};
		add_action( 'aips_generation_failed', $cb );

		try {
			$res = $generator->generate_post( $catchup_ctx );
			$this->assertWPError( $res );
			$this->assertSame( 0, $fired, 'Catch-up context must not emit aips_generation_failed notification.' );
		} finally {
			remove_action( 'aips_generation_failed', $cb );
		}
	}

	public function test_expired_slots_are_marked_expired_and_preview_is_dry_run() {
		$old_slot = time() - ( 200 * HOUR_IN_SECONDS );
		$id       = $this->missed_repo->record_missed_slot( 10, $old_slot, 'cron_gap', 2 );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->never() )->method( 'generate_post' );

		$sched_repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$sched_repo->method( 'get_due_schedules' )->willReturn( array() );
		$sched_repo->method( 'get_by_id' )->with( 10 )->willReturn( $this->make_schedule( 10 ) );

		$tpl_repo = $this->createMock( AIPS_Template_Repository::class );
		$tpl_repo->method( 'get_by_id' )->with( 5 )->willReturn( $this->make_template() );

		$budget = $this->createMock( AIPS_Recovery_Budget::class );
		$budget->method( 'calculate' )->willReturn( array(
			'budget'              => 3,
			'limiter_headroom'    => 3,
			'rate_limit_headroom' => 3,
			'breaker_blocking'    => false,
		) );

		$service = new AIPS_Schedule_Catchup_Service(
			$this->missed_repo,
			$sched_repo,
			$tpl_repo,
			$generator,
			null,
			null,
			null,
			$budget
		);

		$preview = $service->preview();
		$this->assertSame( 1, $preview['slots'] );
		$this->assertSame( 2, $preview['posts'] );
		$this->assertSame( 12, $preview['estimated_ai_calls'] );

		update_option( 'aips_catchup_mode', 'auto' );
		$tick = $service->process_scheduled_tick();
		$this->assertSame( 1, $tick['expired'] );
		$this->assertSame( 'expired', $this->missed_repo->get_by_id( $id )->status );
	}
}

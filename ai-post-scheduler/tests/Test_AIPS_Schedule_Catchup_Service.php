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
	}

	public function tearDown(): void {
		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}aips_schedule_missed_runs" );
		delete_option( 'aips_catchup_mode' );
		delete_option( 'aips_catchup_max_posts_per_tick' );
		delete_option( 'aips_catchup_max_age_hours' );
		delete_option( 'aips_catchup_max_attempts' );
		delete_option( 'aips_catchup_include_paused' );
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
		$post_manager->method( 'has_post_for_slot' )->willReturn( false );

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
		$post_manager->method( 'has_post_for_slot' )->willReturnCallback(
			function ( $key ) use ( $slot_time ) {
				return $key === "10:{$slot_time}:0";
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

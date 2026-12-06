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

		$counts = $this->repo->count_pending_by_schedule();
		$this->assertSame( 1, $counts[10]['slots'] );
		$this->assertSame( 2, $counts[10]['posts'] );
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
		$sched_repo->method( 'get_active_schedules' )->willReturn( array(
			(object) array(
				'id'               => 91,
				'template_id'      => 5,
				'frequency'        => 'hourly',
				'post_quantity'    => 1,
				'last_success_run' => $last_success,
				'next_run'         => $next_run,
			),
		) );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->never() )->method( 'generate_post' );

		$service = new AIPS_Schedule_Generation_Service(
			$sched_repo,
			$this->createMock( AIPS_Template_Repository::class ),
			$generator
		);
		$service->set_missed_runs_repository( $this->repo );

		$queued = $service->run_missed_runs_sweep();

		$this->assertSame( 3, $queued );
		$pending = $this->repo->get_pending_for_schedule( 91 );
		$this->assertCount( 3, $pending );
		$this->assertSame( 'safety_sweep', $pending[0]->reason );
	}
}

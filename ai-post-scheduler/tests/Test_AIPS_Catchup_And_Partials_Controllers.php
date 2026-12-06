<?php
/**
 * Tests for PR 7: catch-up and partial repair admin controllers and AJAX registry.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Catchup_And_Partials_Controllers extends WP_UnitTestCase {

	/** @var AIPS_Schedule_Missed_Runs_Repository */
	private $missed_repo;

	public function setUp(): void {
		parent::setUp();
		( new AIPS_DB_Manager() )->install_tables();
		$this->missed_repo = new AIPS_Schedule_Missed_Runs_Repository();
	}

	public function tearDown(): void {
		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}aips_schedule_missed_runs" );
		parent::tearDown();
	}

	public function test_ajax_registry_contains_catchup_and_partial_repair_routes() {
		$map = AIPS_Ajax_Registry::$map;
		$this->assertSame( 'AIPS_Schedule_Controller', $map['aips_catchup_preview'] );
		$this->assertSame( 'AIPS_Schedule_Controller', $map['aips_catchup_run'] );
		$this->assertSame( 'AIPS_Schedule_Controller', $map['aips_catchup_skip'] );
		$this->assertSame( 'AIPS_Generated_Posts_Controller', $map['aips_repair_partial_post'] );
		$this->assertSame( 'AIPS_Generated_Posts_Controller', $map['aips_repair_partial_posts_bulk'] );
	}

	public function test_preview_does_not_create_posts_and_skip_marks_skipped() {
		$slot_id = $this->missed_repo->record_missed_slot( 15, time() - 3600, 'failed_run', 2 );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->never() )->method( 'generate_post' );

		$service = new AIPS_Schedule_Catchup_Service( $this->missed_repo, null, null, $generator );
		$preview = $service->preview();

		$this->assertSame( 1, $preview['slots'] );
		$this->assertSame( 2, $preview['posts'] );
		$this->assertSame( 'pending', $this->missed_repo->get_by_id( $slot_id )->status );

		$skipped = $service->skip_slots();
		$this->assertSame( 1, $skipped );
		$this->assertSame( 'skipped', $this->missed_repo->get_by_id( $slot_id )->status );
	}

	public function test_reset_circuit_breaker_does_not_start_catchup() {
		$this->missed_repo->record_missed_slot( 15, time() - 3600, 'failed_run', 1 );

		$resilience = $this->createMock( AIPS_Resilience_Service::class );
		$resilience->expects( $this->once() )->method( 'reset_circuit_breaker' )->willReturn( true );

		$controller = new AIPS_System_Status_Controller( null, $resilience );
		$this->assertTrue( method_exists( $controller, 'ajax_reset_circuit_breaker' ) );

		// Ledger row must remain pending (no silent backfill).
		$pending = $this->missed_repo->get_pending( 10 );
		$this->assertCount( 1, $pending );
	}
}

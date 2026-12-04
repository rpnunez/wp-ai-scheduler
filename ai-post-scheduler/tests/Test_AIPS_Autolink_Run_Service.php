<?php
/**
 * Tests for AIPS_Autolink_Run_Service running through AIPS_Job_Manager (issue #2396).
 *
 * The run's linking internals (AIPS_Inbound_Links_Service, AIPS_Autolink_Policy,
 * the link index) are mocked so these tests focus on the job lifecycle:
 * dispatch, slice progression, pause/resume/cancel delegation, and archiving.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Autolink_Run_Service extends WP_UnitTestCase {

	/** @var AIPS_Autolink_Run_Service */
	private $service;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		$this->clear_jobs_table();
		$this->reset_run_state();
	}

	public function tearDown(): void {
		$this->clear_jobs_table();
		$this->reset_run_state();
		parent::tearDown();
	}

	/**
	 * Clear the run/history options through AIPS_Config so its in-memory option
	 * cache (a plugin singleton that outlives the per-test DB rollback) does not
	 * leak a prior test's "running" state into the next test's start() guard.
	 */
	private function reset_run_state() {
		$config = AIPS_Config::get_instance();
		$config->set_option( AIPS_Autolink_Run_Service::CURRENT_OPTION, array(), false );
		$config->set_option( AIPS_Autolink_Run_Service::HISTORY_OPTION, array(), false );
	}

	private function clear_jobs_table() {
		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}aips_jobs" );
	}

	private function job_repo(): AIPS_Job_Repository {
		return AIPS_Container::get_instance()->get_job_repository();
	}

	/**
	 * Build a service whose linking collaborators are stubbed.
	 *
	 * @param int[] $targets        Target post IDs the scope query returns.
	 * @param bool  $policy_enabled Whether bulk auto-linking is "enabled".
	 */
	private function make_service( array $targets, bool $policy_enabled = false ): AIPS_Autolink_Run_Service {
		$index_repo = $this->createMock( AIPS_Link_Index_Repository::class );
		$index_repo->method( 'get_post_ids_with_inbound_below' )->willReturn( $targets );

		$link_index = $this->createMock( AIPS_Link_Index_Service::class );
		$link_index->method( 'is_built' )->willReturn( true );
		$link_index->method( 'get_post_types' )->willReturn( array( 'post' ) );
		$link_index->method( 'get_repository' )->willReturn( $index_repo );

		$inbound = $this->createMock( AIPS_Inbound_Links_Service::class );
		// No suggestions: each target is processed cleanly with no counter changes.
		$inbound->method( 'generate_for_target' )->willReturn( array( 'suggestions' => array() ) );

		$policy = $this->createMock( AIPS_Autolink_Policy::class );
		$policy->method( 'is_enabled' )->willReturn( $policy_enabled );

		return new AIPS_Autolink_Run_Service( $inbound, $link_index, null, $policy );
	}

	/** Run one slice of the current job against the stubbed service. */
	private function run_slice( string $job_id ): AIPS_Job_Slice_Result {
		$record = $this->job_repo()->find( $job_id );
		$this->assertInstanceOf( AIPS_Job_Record::class, $record );
		return $this->service->handle_job_slice( new AIPS_Job_Context( $record ) );
	}

	/** Apply a slice result to the job row the way AIPS_Job_Manager would. */
	private function apply_slice( string $job_id, AIPS_Job_Slice_Result $result ): void {
		$repo = $this->job_repo();
		$repo->increment_progress(
			$job_id,
			$result->get_processed_count(),
			$result->get_failed_count(),
			$result->should_update_cursor() ? $result->get_next_cursor() : null
		);
		if ( $result->is_complete() ) {
			$repo->update( $job_id, array( 'status' => AIPS_Job_Record::STATUS_COMPLETED, 'finished_at' => time() ) );
		}
	}

	public function test_start_dispatches_a_unified_autolink_run_job() {
		$this->service = $this->make_service( array( 11, 22, 33 ) );

		$state = $this->service->start( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true );

		$this->assertIsArray( $state );
		$this->assertSame( 3, $state['total'] );
		$this->assertArrayHasKey( 'job_id', $state );

		$record = $this->job_repo()->find( $state['job_id'] );
		$this->assertInstanceOf( AIPS_Job_Record::class, $record );
		$this->assertSame( AIPS_Job_Registry::TYPE_AUTOLINK_RUN, $record->get_job_type() );
		$this->assertSame( 3, $record->get_total() );
	}

	public function test_handle_job_slice_advances_in_batches_and_archives_on_completion() {
		$this->service = $this->make_service( range( 1, 7 ) );

		$job_id = $this->service->start( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true )['job_id'];

		// First slice: TARGETS_PER_TICK (5) processed, not complete.
		$first = $this->run_slice( $job_id );
		$this->assertSame( 5, $first->get_processed_count() );
		$this->assertFalse( $first->is_complete() );
		$this->assertSame( 5, $first->get_next_cursor() );
		$this->assertSame( 5, $this->service->get_current()['processed'] );
		$this->apply_slice( $job_id, $first );

		// Second slice: remaining 2 processed, complete, run archived.
		$second = $this->run_slice( $job_id );
		$this->assertSame( 2, $second->get_processed_count() );
		$this->assertTrue( $second->is_complete() );

		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $this->service->get_current()['status'] );
		$history = $this->service->get_history();
		$this->assertCount( 1, $history );
		$this->assertSame( $job_id, $history[0]['job_id'] );
	}

	public function test_pause_resume_and_cancel_delegate_to_job_manager() {
		$this->service = $this->make_service( range( 1, 5 ) );
		$manager       = AIPS_Container::get_instance()->get_job_manager();

		$job_id = $this->service->start( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true )['job_id'];

		$this->assertTrue( $this->service->pause() );
		$this->assertSame( AIPS_Job_Record::STATUS_PAUSED, $manager->get_status( $job_id ) );
		$this->assertSame( AIPS_Job_Record::STATUS_PAUSED, $this->service->get_current()['status'] );

		$this->assertTrue( $this->service->resume() );
		$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $this->service->get_current()['status'] );

		$this->assertTrue( $this->service->cancel() );
		$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $manager->get_status( $job_id ) );
		$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $this->service->get_current()['status'] );

		// Cancelled run is archived, so a new run may start.
		$this->assertCount( 1, $this->service->get_history() );
	}

	public function test_second_start_is_blocked_while_a_run_is_active() {
		$this->service = $this->make_service( range( 1, 5 ) );

		$this->service->start( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true );
		$this->assertWPError( $this->service->start( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true ) );
	}

	public function test_start_requires_a_built_index() {
		$link_index = $this->createMock( AIPS_Link_Index_Service::class );
		$link_index->method( 'is_built' )->willReturn( false );
		$link_index->method( 'get_post_types' )->willReturn( array( 'post' ) );

		$service = new AIPS_Autolink_Run_Service(
			$this->createMock( AIPS_Inbound_Links_Service::class ),
			$link_index,
			null,
			$this->createMock( AIPS_Autolink_Policy::class )
		);

		$this->assertWPError( $service->start() );
	}

	public function test_start_reports_nothing_to_do_when_no_targets() {
		$this->service = $this->make_service( array() );

		$this->assertWPError( $this->service->start() );
	}
}

<?php
/**
 * Tests for AIPS_Autolink_Run_Service run-state reconciliation.
 *
 * The run state option and its aips_jobs row can drift apart (the 3.8.0 job
 * migration copied runs as bulk generation jobs). These tests pin that the
 * service follows the job row instead of reporting a run that cannot tick.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Autolink_Run_Service extends WP_UnitTestCase {

	/** @var AIPS_Job_Repository */
	private $job_repo;

	/** @var AIPS_Autolink_Run_Service */
	private $service;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_jobs" );

		$this->job_repo = new AIPS_Job_Repository();
		$this->service  = new AIPS_Autolink_Run_Service( null, null, null, null, null, $this->job_repo );

		$config = AIPS_Config::get_instance();
		$config->set_option( AIPS_Autolink_Run_Service::CURRENT_OPTION, array(), false );
		$config->set_option( AIPS_Autolink_Run_Service::HISTORY_OPTION, array(), false );
	}

	public function tearDown(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_jobs" );
		wp_unschedule_hook( AIPS_Autolink_Run_Service::TICK_HOOK );

		$config = AIPS_Config::get_instance();
		$config->set_option( AIPS_Autolink_Run_Service::CURRENT_OPTION, array(), false );
		$config->set_option( AIPS_Autolink_Run_Service::HISTORY_OPTION, array(), false );
		parent::tearDown();
	}

	/**
	 * Store a run state option.
	 *
	 * @param string $job_id Run ID.
	 * @param string $status Status in the option.
	 * @return void
	 */
	private function set_run_state( string $job_id, string $status ): void {
		AIPS_Config::get_instance()->set_option(
			AIPS_Autolink_Run_Service::CURRENT_OPTION,
			array(
				'job_id'      => $job_id,
				'scope'       => AIPS_Autolink_Run_Service::SCOPE_ORPHANS,
				'apply'       => false,
				'dry_run'     => true,
				'user_id'     => 1,
				'started_at'  => time() - 3600,
				'finished_at' => 0,
				'status'      => $status,
				'processed'   => 2980,
				'total'       => 4963,
				'applied'     => 0,
				'review'      => 538,
				'skipped'     => 0,
				'errors'      => 0,
				'reverted'    => false,
				'source_new'  => array(),
			),
			false
		);
	}

	/**
	 * Insert a job row for a run.
	 *
	 * @param string $job_id   Run ID.
	 * @param string $job_type Job type.
	 * @param string $status   Job status.
	 * @return void
	 */
	private function insert_job( string $job_id, string $job_type, string $status ): void {
		$this->job_repo->insert(
			array(
				'job_id'     => $job_id,
				'job_type'   => $job_type,
				'group_name' => AIPS_Job_Registry::GROUP_INDEXER,
				'status'     => $status,
				'total'      => 3,
				'processed'  => 1,
				'payload'    => array( 'items' => array( 11, 12, 13 ), 'scope' => 'orphans' ),
			)
		);
	}

	public function test_legacy_processing_state_is_normalised_to_running() {
		$job_id = wp_generate_uuid4();
		$this->set_run_state( $job_id, 'processing' );
		$this->insert_job( $job_id, AIPS_Autolink_Run_Service::JOB_TYPE, AIPS_Job_Record::STATUS_RUNNING );

		$current = $this->service->get_current();

		$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $current['status'] );
		$this->assertSame( array(), $this->service->get_history() );
	}

	public function test_pause_works_for_a_run_saved_with_the_legacy_status() {
		$job_id = wp_generate_uuid4();
		$this->set_run_state( $job_id, 'processing' );
		$this->insert_job( $job_id, AIPS_Autolink_Run_Service::JOB_TYPE, AIPS_Job_Record::STATUS_RUNNING );

		$this->assertTrue( $this->service->pause() );
		$this->assertSame( AIPS_Link_Index_Service::STATUS_PAUSED, $this->service->get_current()['status'] );
		$this->assertSame( AIPS_Link_Index_Service::STATUS_PAUSED, $this->job_repo->find( $job_id )->get_status() );
	}

	public function test_paused_job_row_shows_the_run_as_paused() {
		$job_id = wp_generate_uuid4();
		$this->set_run_state( $job_id, 'processing' );
		$this->insert_job( $job_id, AIPS_Autolink_Run_Service::JOB_TYPE, AIPS_Job_Record::STATUS_PAUSED );

		$this->assertSame( AIPS_Link_Index_Service::STATUS_PAUSED, $this->service->get_current()['status'] );
		$this->assertFalse( $this->service->pause(), 'A paused run cannot be paused again.' );
		$this->assertTrue( $this->service->resume() );
		$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $this->service->get_current()['status'] );
	}

	/**
	 * The reported bug: the 3.8.0 migration turned the run's row into a bulk
	 * generation job, so the Link Report showed it running while pause said
	 * there was nothing to pause.
	 */
	public function test_run_whose_row_became_a_bulk_job_is_retired_not_left_running() {
		$job_id = wp_generate_uuid4();
		$this->set_run_state( $job_id, 'processing' );
		$this->insert_job( $job_id, AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, AIPS_Job_Record::STATUS_PENDING );
		wp_schedule_single_event( time() + 60, AIPS_Autolink_Run_Service::TICK_HOOK, array( $job_id ) );

		$current = $this->service->get_current();

		$this->assertSame( AIPS_Job_Record::STATUS_FAILED, $current['status'] );
		$this->assertGreaterThan( 0, $current['finished_at'] );
		$this->assertFalse( wp_next_scheduled( AIPS_Autolink_Run_Service::TICK_HOOK, array( $job_id ) ) );

		$history = $this->service->get_history();
		$this->assertCount( 1, $history );
		$this->assertSame( $job_id, $history[0]['job_id'] );
		$this->assertSame( 538, $history[0]['review'] );

		// The foreign row is left alone.
		$this->assertSame( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, $this->job_repo->find( $job_id )->get_job_type() );
	}

	public function test_retired_run_no_longer_blocks_a_new_run() {
		$job_id = wp_generate_uuid4();
		$this->set_run_state( $job_id, 'processing' );
		$this->insert_job( $job_id, AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, AIPS_Job_Record::STATUS_PENDING );

		$result = $this->service->start();

		$this->assertTrue( ! is_wp_error( $result ) || 'aips_autolink_run_in_progress' !== $result->get_error_code() );
	}

	public function test_run_with_missing_job_row_is_retired() {
		$job_id = wp_generate_uuid4();
		$this->set_run_state( $job_id, AIPS_Job_Record::STATUS_RUNNING );

		$this->assertSame( AIPS_Job_Record::STATUS_FAILED, $this->service->get_current()['status'] );
		$this->assertFalse( $this->service->pause() );
		$this->assertFalse( $this->service->cancel() );
	}

	public function test_finished_job_row_finishes_the_run_with_its_status() {
		$job_id = wp_generate_uuid4();
		$this->set_run_state( $job_id, AIPS_Job_Record::STATUS_RUNNING );
		$this->insert_job( $job_id, AIPS_Autolink_Run_Service::JOB_TYPE, AIPS_Job_Record::STATUS_CANCELLED );

		$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $this->service->get_current()['status'] );
		$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $this->service->get_history()[0]['status'] );
	}

	public function test_ensure_scheduled_does_not_requeue_a_retired_run() {
		$job_id = wp_generate_uuid4();
		$this->set_run_state( $job_id, 'processing' );
		$this->insert_job( $job_id, AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, AIPS_Job_Record::STATUS_PENDING );

		$this->service->ensure_scheduled();

		$this->assertFalse( wp_next_scheduled( AIPS_Autolink_Run_Service::TICK_HOOK, array( $job_id ) ) );
	}

	public function test_ensure_scheduled_requeues_a_running_run() {
		$job_id = wp_generate_uuid4();
		$this->set_run_state( $job_id, 'processing' );
		$this->insert_job( $job_id, AIPS_Autolink_Run_Service::JOB_TYPE, AIPS_Job_Record::STATUS_RUNNING );

		$this->service->ensure_scheduled();

		$this->assertNotFalse( wp_next_scheduled( AIPS_Autolink_Run_Service::TICK_HOOK, array( $job_id ) ) );
	}

	public function test_finished_run_state_is_left_untouched() {
		$job_id = wp_generate_uuid4();
		$this->set_run_state( $job_id, AIPS_Job_Record::STATUS_COMPLETED );

		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $this->service->get_current()['status'] );
		$this->assertSame( array(), $this->service->get_history(), 'An already finished run is not archived again.' );
	}
}

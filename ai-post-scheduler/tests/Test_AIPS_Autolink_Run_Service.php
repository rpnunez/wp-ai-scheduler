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

	/**
	 * Insert a running run over posts that do not exist, so each target is skipped
	 * without doing any work.
	 *
	 * @param int $total Number of targets.
	 * @return string Job ID.
	 */
	private function start_run_of_missing_posts( int $total ): string {
		$job_id = wp_generate_uuid4();
		$this->set_run_state( $job_id, AIPS_Job_Record::STATUS_RUNNING );
		$this->job_repo->insert(
			array(
				'job_id'     => $job_id,
				'job_type'   => AIPS_Autolink_Run_Service::JOB_TYPE,
				'group_name' => AIPS_Job_Registry::GROUP_INDEXER,
				'status'     => AIPS_Job_Record::STATUS_RUNNING,
				'total'      => $total,
				'payload'    => array( 'items' => range( 9000001, 9000000 + $total ), 'scope' => 'orphans' ),
			)
		);

		return $job_id;
	}

	private function timeline_statuses( string $job_id ): array {
		return wp_list_pluck( ( new AIPS_Job_Timeline_Service() )->get_timeline( $job_id )['items'], 'status' );
	}

	public function test_a_run_records_progress_and_completion() {
		$job_id = $this->start_run_of_missing_posts( 12 );

		$this->service->process_tick( $job_id );
		$this->service->process_tick( $job_id );
		$this->service->process_tick( $job_id );

		$this->assertSame( array( 'completed', 'progress', 'progress' ), $this->timeline_statuses( $job_id ) );
	}

	public function test_pause_resume_and_cancel_are_recorded() {
		$job_id = $this->start_run_of_missing_posts( 12 );

		$this->service->pause();
		$this->service->resume();
		$this->service->cancel();

		$this->assertSame( array( 'cancelled', 'resumed', 'paused' ), $this->timeline_statuses( $job_id ) );
	}

	public function test_a_run_whose_worker_died_records_one_failure() {
		$job_id = $this->start_run_of_missing_posts( 12 );
		$this->job_repo->update( $job_id, array( 'last_tick_at' => time() - DAY_IN_SECONDS, 'updated_at' => time() - DAY_IN_SECONDS ) );

		( new AIPS_Job_Manager( null, $this->job_repo ) )->recover_stalled_jobs();
		$current = $this->service->get_current();

		$this->assertSame( AIPS_Job_Record::STATUS_FAILED, $current['status'] );
		$this->assertSame( array( 'failed' ), $this->timeline_statuses( $job_id ) );
	}

	/**
	 * Service whose job row is changed by another request while a batch runs.
	 *
	 * @param string $status Status the row gets.
	 * @return AIPS_Autolink_Run_Service
	 */
	private function service_with_status_change( string $status ): AIPS_Autolink_Run_Service {
		$repo = new class() extends AIPS_Job_Repository {
			public $newer_status = '';

			public function find( string $job_id ): ?AIPS_Job_Record {
				$record = parent::find( $job_id );
				if ( '' !== $this->newer_status ) {
					$this->update( $job_id, array( 'status' => $this->newer_status ) );
					$this->newer_status = '';
				}
				return $record;
			}
		};
		$repo->newer_status = $status;

		return new AIPS_Autolink_Run_Service( null, null, null, null, null, $repo );
	}

	public function test_run_stopped_during_its_last_batch_is_not_completed() {
		$job_id = $this->start_run_of_missing_posts( 3 );

		$this->service_with_status_change( AIPS_Job_Record::STATUS_CANCELLED )->process_tick( $job_id );

		$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $this->job_repo->find( $job_id )->get_status() );
		$this->assertSame( array(), $this->timeline_statuses( $job_id ) );
	}

	public function test_run_paused_during_its_last_batch_is_completed() {
		$job_id = $this->start_run_of_missing_posts( 3 );

		$this->service_with_status_change( AIPS_Job_Record::STATUS_PAUSED )->process_tick( $job_id );

		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $this->job_repo->find( $job_id )->get_status() );
	}

	public function test_pause_is_not_recorded_when_the_write_fails() {
		$job_id = $this->start_run_of_missing_posts( 3 );
		$repo   = new class() extends AIPS_Job_Repository {
			public function update_if_status( string $job_id, string $expected_status, array $fields ): int|false {
				return false;
			}
		};

		$this->assertFalse( ( new AIPS_Autolink_Run_Service( null, null, null, null, null, $repo ) )->pause() );
		$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $this->service->get_current()['status'] );
		$this->assertSame( array(), $this->timeline_statuses( $job_id ) );
	}

	public function test_resumed_run_waits_for_its_previous_batch_to_exit() {
		$job_id = $this->start_run_of_missing_posts( 12 );

		// The previous batch works in another request, so on another connection.
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = AIPS_Job_Manager::get_slice_lock( $job_id );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );
		try {
			$this->assertTrue( $this->service->pause() );
			$this->assertTrue( $this->service->resume() );
			wp_unschedule_hook( AIPS_Autolink_Run_Service::TICK_HOOK );
			$this->service->process_tick( $job_id );

			$this->assertSame( 0, $this->job_repo->find( $job_id )->get_processed() );
			$this->assertGreaterThan( time(), (int) wp_next_scheduled( AIPS_Autolink_Run_Service::TICK_HOOK, array( $job_id ) ) );

			// A paused run is not queued again.
			$this->service->pause();
			$this->service->process_tick( $job_id );
			$this->assertFalse( wp_next_scheduled( AIPS_Autolink_Run_Service::TICK_HOOK, array( $job_id ) ) );
		} finally {
			$other->close();
		}

		// Closing a connection frees its locks shortly afterwards.
		$this->assertTrue( AIPS_Lock::acquire_connection( $lock, 5 ) );
		AIPS_Lock::release_connection( $lock );
		$this->service->resume();
		$this->service->process_tick( $job_id );
		$this->assertSame( 5, $this->job_repo->find( $job_id )->get_processed() );
	}

	public function test_resumed_run_waits_for_a_batch_whose_lock_was_lost() {
		$job_id   = $this->start_run_of_missing_posts( 12 );
		$previous = new AIPS_Job_Slice_Marker( $this->job_repo, $job_id, 300 );
		$this->assertTrue( $previous->take() );

		$this->service->process_tick( $job_id );
		$this->assertSame( 0, $this->job_repo->find( $job_id )->get_processed() );
		$this->assertGreaterThan( time(), (int) wp_next_scheduled( AIPS_Autolink_Run_Service::TICK_HOOK, array( $job_id ) ) );

		$previous->release();
		$this->service->process_tick( $job_id );
		$this->assertSame( 5, $this->job_repo->find( $job_id )->get_processed() );
	}

	/**
	 * Service that finds one link per target, which the policy approves.
	 *
	 * @param callable $apply Replaces AIPS_Inbound_Links_Service::apply().
	 * @return AIPS_Autolink_Run_Service
	 */
	private function service_with_links( callable $apply ): AIPS_Autolink_Run_Service {
		$inbound = $this->createMock( AIPS_Inbound_Links_Service::class );
		$inbound->method( 'generate_for_target' )->willReturn(
			array( 'suggestions' => array( array( 'id' => 5, 'source_id' => 77, 'status' => 'pending', 'confidence' => 90, 'anchor' => 'text' ) ) )
		);
		$inbound->method( 'apply' )->willReturnCallback( $apply );
		$policy = $this->createMock( AIPS_Autolink_Policy::class );
		$policy->method( 'evaluate' )->willReturn( array( 'decision' => AIPS_Autolink_Policy::DECISION_APPLY ) );

		return new AIPS_Autolink_Run_Service( $inbound, null, null, $policy, null, $this->job_repo );
	}

	private function allow_links(): void {
		$config         = AIPS_Config::get_instance();
		$state          = $config->get_option( AIPS_Autolink_Run_Service::CURRENT_OPTION );
		$state['apply'] = true;
		$config->set_option( AIPS_Autolink_Run_Service::CURRENT_OPTION, $state, false );
	}

	public function test_links_that_could_not_be_added_are_in_the_summary() {
		$job_id = $this->start_run_of_missing_posts( 2 );
		$this->allow_links();

		$this->service_with_links( static function () {
			return new WP_Error( 'conflict', 'The post changed.' );
		} )->process_tick( $job_id );

		$items = ( new AIPS_Job_Timeline_Service() )->get_timeline( $job_id )['items'];
		$this->assertSame( 'completed', $items[0]['status'] );
		$this->assertStringContainsString( 'Skipped: 0. Errors: 2.', $items[0]['title'] );
	}

	public function test_batch_saves_its_position_after_each_post() {
		$job_id = $this->start_run_of_missing_posts( 3 );
		$this->allow_links();
		$seen = array();

		$this->service_with_links( function () use ( &$seen, $job_id ) {
			$state  = AIPS_Config::get_instance()->get_option( AIPS_Autolink_Run_Service::CURRENT_OPTION );
			$seen[] = array( $this->job_repo->find( $job_id )->get_processed(), $state['applied'] );
			return true;
		} )->process_tick( $job_id );

		$this->assertSame( array( array( 0, 0 ), array( 1, 1 ), array( 2, 2 ) ), $seen );
		$this->assertSame( 3, $this->service->get_current()['applied'] );
	}

	public function test_history_created_during_a_run_is_linked_to_its_job() {
		$job_id  = $this->start_run_of_missing_posts( 2 );
		$inbound = new class() extends AIPS_Inbound_Links_Service {
			public $history_ids = array();

			public function generate_for_target( int $target_id, int $max = 10, array $only_sources = array() ) {
				$this->history_ids[] = ( new AIPS_History_Repository() )->create( array( 'creation_method' => 'manual', 'template_id' => 1, 'status' => 'completed' ) );
				return new WP_Error( 'skipped', 'Skipped.' );
			}
		};

		( new AIPS_Autolink_Run_Service( $inbound, null, null, null, null, $this->job_repo ) )->process_tick( $job_id );

		$linked = wp_list_pluck( ( new AIPS_History_Repository() )->get_runs_by_job( $job_id ), 'id' );
		$this->assertCount( 2, $inbound->history_ids );
		$this->assertEqualsCanonicalizing( $inbound->history_ids, array_map( 'intval', $linked ) );
		$this->assertSame( '', AIPS_Job_Scope::get() );
	}

	public function test_start_saves_who_started_the_run() {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator', 'display_name' => 'Jane Doe' ) );
		wp_set_current_user( $user_id );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $post_id, AIPS_Link_Index_Service::HASH_META_KEY, 'scanned' );

		$run = $this->service->start();

		$this->assertIsArray( $run );
		$job = $this->job_repo->find( $run['job_id'] );
		$this->assertContains( $post_id, $job->get_payload()['items'] );
		$this->assertSame(
			array( 'method' => AIPS_Generation_Trigger::METHOD_MANUAL, 'source' => AIPS_Job_Origin::SOURCE_LINK_REPORT, 'user_id' => $user_id ),
			$job->get_origin()
		);
		$this->assertNotFalse( wp_next_scheduled( AIPS_Autolink_Run_Service::TICK_HOOK, array( $run['job_id'] ) ) );

		$items = ( new AIPS_Job_Timeline_Service() )->get_timeline( $run['job_id'] )['items'];
		$this->assertSame( array( AIPS_Job_Activity_Recorder::EVENT_STARTED ), wp_list_pluck( $items, 'status' ) );
		$this->assertSame( 'Started by Jane Doe.', $items[0]['title'] );
	}
}

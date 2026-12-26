<?php
/**
 * Large batches count the posts that exist, and resume where they stopped.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Schedule_Large_Batches extends WP_UnitTestCase {

	/** @var AIPS_Schedule_Repository */
	private $schedules;

	/** @var AIPS_Schedule_Generation_Service */
	private $service;

	/** @var array Results the generator returns, in order; a new post when empty. */
	private $results = array();

	/** @var int Number of posts generated. */
	private $generated = 0;

	/** @var string[] Background job each post was generated for. */
	private $job_ids = array();

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		update_option( 'aips_generation_delay_seconds', 0 );
		AIPS_Config::get_instance()->flush_option_cache();
		wp_unschedule_hook( AIPS_Batch_Queue_Service::HOOK );

		$this->results   = array();
		$this->generated = 0;
		$this->job_ids   = array();
		$this->schedules = new AIPS_Schedule_Repository();
		$generator       = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willReturnCallback(
			function () {
				$this->job_ids[] = AIPS_Job_Scope::get();
				$result          = array_shift( $this->results );
				if ( null !== $result ) {
					return $result;
				}
				++$this->generated;
				return self::factory()->post->create();
			}
		);
		// The container's repository keeps the cache of an earlier test, so share this one.
		$this->service = new AIPS_Schedule_Generation_Service( $this->schedules );
		$this->service->set_generator( $generator );
	}

	public function tearDown(): void {
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	private function create_schedule( array $fields = array() ): int {
		$template_id = (int) ( new AIPS_Template_Repository() )->create( array(
			'name'            => 'Batch template',
			'prompt_template' => 'Prompt',
			'post_quantity'   => 6,
			'post_status'     => 'draft',
			'is_active'       => 1,
		) );
		return (int) $this->schedules->create( array_merge( array(
			'template_id' => $template_id,
			'frequency'   => 'daily',
			'next_run'    => time() - 60,
			'is_active'   => 1,
		), $fields ) );
	}

	/** Queued slices as [ schedule_id, start, size, total, correlation_id ], by start index. */
	private function slices(): array {
		$slices = array();
		foreach ( _get_cron_array() as $hooks ) {
			foreach ( $hooks[ AIPS_Batch_Queue_Service::HOOK ] ?? array() as $event ) {
				$slices[ $event['args'][1] ] = $event['args'];
			}
		}
		ksort( $slices );
		return array_values( $slices );
	}

	private function run_slice( array $args ) {
		wp_clear_scheduled_hook( AIPS_Batch_Queue_Service::HOOK, $args );
		return $this->service->process_batch_slice( ...$args );
	}

	private function state( int $id ): array {
		return (array) json_decode( (string) $this->schedules->get_by_id( $id )->run_state, true );
	}

	public function test_run_finishes_only_when_every_slice_has_run() {
		$id = $this->create_schedule();
		$this->service->process_due_schedules();
		$slices = $this->slices();
		$this->assertCount( 3, $slices );

		$this->run_slice( $slices[2] );
		$this->assertSame( 'batch_processing', $this->state( $id )['status'] );
		$this->assertSame( 2, $this->state( $id )['completed'] );

		$this->run_slice( $slices[0] );
		$this->run_slice( $slices[1] );
		$this->assertSame( 'success', $this->state( $id )['status'] );
		$this->assertSame( 6, $this->generated );
	}

	public function test_slice_of_an_older_run_is_ignored() {
		$id = $this->create_schedule();
		$this->service->process_due_schedules();
		$slice    = $this->slices()[0];
		$slice[4] = 'an-older-run';

		$this->assertNull( $this->service->process_batch_slice( ...$slice ) );
		$this->assertSame( 0, $this->generated );
	}

	public function test_lost_slices_go_to_catch_up_when_the_next_run_starts() {
		$id = $this->create_schedule();
		$this->service->process_due_schedules();
		$first = $this->state( $id );
		$this->run_slice( $this->slices()[0] );
		wp_unschedule_hook( AIPS_Batch_Queue_Service::HOOK );

		$state                  = $this->state( $id );
		$state['dispatched_at'] = time() - HOUR_IN_SECONDS;
		$this->schedules->update_run_state( $id, $state );
		$this->schedules->update( $id, array( 'next_run' => time() - 30 ) );
		$this->service->process_due_schedules();

		$row = ( new AIPS_Schedule_Missed_Runs_Repository() )->get_by_schedule_and_slot( $id, (int) $first['slot_time'] );
		$this->assertSame( 4, (int) $row->remaining_quantity );
		$this->assertSame( array(), $this->state( $id )['done'] );
		$this->assertNull( $this->schedules->get_batch_progress( $id ) );
	}

	public function test_resume_generates_only_the_missing_posts() {
		$id = $this->create_schedule();
		$this->service->process_due_schedules();
		$slices        = $this->slices();
		$this->results = array( null, new WP_Error( 'gen_fail', 'No' ) );
		$this->run_slice( $slices[0] );
		$this->assertSame( 'partial', $this->state( $id )['status'] );
		$next_run = $this->schedules->get_by_id( $id )->next_run;

		$this->results = array();
		$summary       = $this->service->resume_batch( $id );
		$this->assertSame( 5, $summary['remaining'] );
		$this->assertSame( $next_run, $this->schedules->get_by_id( $id )->next_run );

		$resumed = $this->slices();
		$this->assertSame( 1, $resumed[0][1] );
		array_map( array( $this, 'run_slice' ), $resumed );

		$this->assertSame( 6, $this->generated );
		$this->assertSame( 'success', $this->state( $id )['status'] );
		$this->assertWPError( $this->service->resume_batch( $id ) );
	}

	public function test_manual_batch_runs_on_a_paused_schedule() {
		$id = $this->create_schedule( array( 'is_active' => 0 ) );
		$this->service->process_single_schedule( $id );
		array_map( array( $this, 'run_slice' ), $this->slices() );

		$this->assertSame( 6, $this->generated );
	}

	public function test_manual_batch_keeps_a_one_time_schedule() {
		$id = $this->create_schedule( array( 'frequency' => 'once', 'next_run' => time() + DAY_IN_SECONDS ) );
		$this->service->process_single_schedule( $id, null, false );
		array_map( array( $this, 'run_slice' ), $this->slices() );
		$this->assertSame( 1, (int) $this->schedules->get_by_id( $id )->is_active );

		$this->service->process_single_schedule( $id );
		array_map( array( $this, 'run_slice' ), $this->slices() );
		$this->assertSame( 'completed', $this->schedules->get_by_id( $id )->status );
	}

	public function test_second_manual_run_reports_the_running_batch() {
		$id = $this->create_schedule();
		$this->service->process_single_schedule( $id );
		$result = $this->service->process_single_schedule( $id );

		$this->assertWPError( $result );
		$this->assertSame( 'batch_already_running', $result->get_error_code() );
		$this->assertCount( 3, $this->slices() );
	}

	public function test_deferred_one_time_batch_continues_where_it_stopped() {
		$id = $this->create_schedule( array( 'frequency' => 'once' ) );
		$this->service->process_due_schedules();
		$slices = $this->slices();
		$this->run_slice( $slices[0] );
		$this->results = array( new WP_Error( 'rate_limit_exceeded', '429' ) );
		$this->run_slice( $slices[1] );
		$this->assertSame( 'deferred', $this->state( $id )['status'] );

		$this->results = array();
		$this->schedules->update( $id, array( 'next_run' => time() - 30 ) );
		$this->service->process_due_schedules();
		$resumed = $this->slices();
		$this->assertSame( 2, $resumed[0][1] );
		array_map( array( $this, 'run_slice' ), $resumed );

		$this->assertSame( 6, $this->generated );
		$this->assertNull( $this->schedules->get_by_id( $id ) );
	}

	public function test_resume_does_not_repeat_posts_that_catch_up_made() {
		$id = $this->create_schedule();
		$this->service->process_due_schedules();
		$this->results = array( null, new WP_Error( 'gen_fail', 'No' ) );
		$this->run_slice( $this->slices()[0] );
		$slot = (int) $this->state( $id )['slot_time'];

		$caught_up = array();
		foreach ( range( 1, 4 ) as $index ) {
			$post_id = self::factory()->post->create();
			update_post_meta( $post_id, AIPS_Post_Manager::META_SCHEDULE_SLOT, "$id:$slot:$index" );
			$caught_up[] = $post_id;
		}
		$completed = array();
		$listener  = function ( $schedule_id, $post_ids ) use ( &$completed ) {
			$completed = $post_ids;
		};
		add_action( 'aips_schedule_execution_completed', $listener, 10, 2 );
		$this->results = array();
		$this->service->resume_batch( $id );
		array_map( array( $this, 'run_slice' ), $this->slices() );
		remove_action( 'aips_schedule_execution_completed', $listener );

		$this->assertSame( 2, $this->generated );
		$this->assertSame( 'success', $this->state( $id )['status'] );
		$this->assertCount( 6, $completed );
		$this->assertSame( array(), array_diff( $caught_up, $completed ) );
	}

	/** Start a Run Now batch, let its first slice succeed and return the slices. */
	private function half_done_manual_batch( int $id ): array {
		$this->service->process_single_schedule( $id );
		$slices = $this->slices();
		$this->run_slice( $slices[0] );
		$this->results = array( new WP_Error( 'gen_fail', 'No' ) );
		return $slices;
	}

	public function test_failed_manual_batch_gives_back_the_scheduled_run() {
		$next_run = time() + HOUR_IN_SECONDS;
		$id       = $this->create_schedule( array( 'next_run' => $next_run ) );
		$slices   = $this->half_done_manual_batch( $id );
		$this->assertGreaterThan( $next_run, (int) $this->schedules->get_by_id( $id )->next_run );

		$this->run_slice( $slices[1] );

		$this->assertSame( 'partial', $this->state( $id )['status'] );
		$this->assertSame( $next_run, (int) $this->schedules->get_by_id( $id )->next_run );
	}

	public function test_failed_manual_batch_keeps_a_date_changed_meanwhile() {
		$id     = $this->create_schedule( array( 'next_run' => time() + HOUR_IN_SECONDS ) );
		$slices = $this->half_done_manual_batch( $id );
		$moved  = time() + 5 * DAY_IN_SECONDS;
		$this->schedules->update( $id, array( 'next_run' => $moved ) );

		$this->run_slice( $slices[1] );

		$this->assertSame( $moved, (int) $this->schedules->get_by_id( $id )->next_run );
	}

	public function test_manual_batch_resumed_after_the_setting_still_gives_the_run_back() {
		$next_run = time() + HOUR_IN_SECONDS;
		$id       = $this->create_schedule( array( 'next_run' => $next_run ) );
		$slices   = $this->half_done_manual_batch( $id );
		update_option( 'aips_prevent_scheduled_ai_generation', 1 );
		AIPS_Config::get_instance()->flush_option_cache();
		$this->run_slice( $slices[1] );
		$this->assertSame( 'terminated', $this->state( $id )['status'] );

		delete_option( 'aips_prevent_scheduled_ai_generation' );
		AIPS_Config::get_instance()->flush_option_cache();
		$resume  = new AIPS_Schedule_Batch_Resume_Service( $this->schedules, new AIPS_Batch_Queue_Service(), new AIPS_Schedule_Result_Handler( $this->schedules, new AIPS_History_Service(), new AIPS_History_Repository(), new AIPS_Logger() ), new AIPS_Logger() );
		$summary = $resume->resume_all();
		$this->assertSame( 1, $summary['resumed'] );
		$this->run_slice( $this->slices()[0] );

		$this->assertSame( $next_run, (int) $this->schedules->get_by_id( $id )->next_run );
	}

	public function test_slices_stay_linked_to_the_job_that_started_the_run() {
		$id = $this->create_schedule();
		AIPS_Job_Scope::run( 'job-x', function () {
			$this->service->process_due_schedules();
		} );
		$slices = $this->slices();
		$this->assertCount( 3, $slices );

		// Slices fire on their own cron hook, after the job has finished.
		$this->run_slice( $slices[0] );
		$this->assertSame( 'job-x', $this->state( $id )['job_id'] );
		$this->results = array( new WP_Error( 'gen_fail', 'No' ) );
		$this->run_slice( $slices[1] );
		$this->run_slice( $slices[2] );

		$this->results = array();
		$this->service->resume_batch( $id );
		array_map( array( $this, 'run_slice' ), $this->slices() );

		$this->assertSame( 'success', $this->state( $id )['status'] );
		$this->assertSame( array( 'job-x' ), array_values( array_unique( $this->job_ids ) ) );
		$this->assertSame( '', AIPS_Job_Scope::get() );
	}

	public function test_run_started_outside_a_job_is_not_linked() {
		$this->create_schedule();
		$this->service->process_due_schedules();
		array_map( array( $this, 'run_slice' ), $this->slices() );

		$this->assertSame( array( '' ), array_values( array_unique( $this->job_ids ) ) );
	}

	public function test_a_queued_schedule_is_automatic_even_when_a_user_is_signed_in() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$ids = array( $this->create_schedule(), $this->create_schedule( array( 'title' => 'Evening run' ) ) );

		// The first due schedule runs at once, the others are queued as jobs.
		$this->service->process_due_schedules();

		$jobs = array_values( array_filter(
			( new AIPS_Job_Repository() )->get_open_jobs( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION ),
			static function ( $job ) use ( $ids ) {
				return in_array( (int) ( $job->get_payload()['schedule_id'] ?? 0 ), $ids, true );
			}
		) );
		$this->assertCount( 1, $jobs );
		$this->assertSame(
			array( 'method' => AIPS_Generation_Trigger::METHOD_AUTOMATIC, 'source' => AIPS_Job_Origin::SOURCE_SCHEDULE ),
			$jobs[0]->get_origin()
		);
	}
}

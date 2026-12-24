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

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		update_option( 'aips_generation_delay_seconds', 0 );
		AIPS_Config::get_instance()->flush_option_cache();
		wp_unschedule_hook( AIPS_Batch_Queue_Service::HOOK );

		$this->results   = array();
		$this->generated = 0;
		$this->schedules = new AIPS_Schedule_Repository();
		$generator       = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willReturnCallback(
			function () {
				$result = array_shift( $this->results );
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
}

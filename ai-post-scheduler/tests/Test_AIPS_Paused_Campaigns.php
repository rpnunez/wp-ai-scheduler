<?php
/**
 * A paused or archived campaign holds back its schedules; resuming moves overdue ones on.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Paused_Campaigns extends WP_UnitTestCase {

	/** @var AIPS_Schedule_Repository */
	private $schedules;

	/** @var AIPS_Campaigns_Repository */
	private $campaigns;

	/** @var AIPS_Schedule_Missed_Runs_Repository */
	private $missed;

	/** @var AIPS_Schedule_Generation_Service */
	private $service;

	/** @var int */
	private $campaign_id;

	/** @var int Number of posts generated. */
	private $generated = 0;

	/** @var int Pause the campaign once this many posts exist; 0 for never. */
	private $pause_after = 0;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		update_option( 'aips_generation_delay_seconds', 0 );
		update_option( 'timezone_string', 'UTC' );
		AIPS_Config::get_instance()->flush_option_cache();
		wp_unschedule_hook( AIPS_Batch_Queue_Service::HOOK );
		// Each tick runs only the oldest due schedule itself, so rows left by other tests must not come first.
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_schedule" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_schedule_missed_runs" );

		$this->generated   = 0;
		$this->pause_after = 0;
		$this->schedules   = new AIPS_Schedule_Repository();
		$this->schedules->flush_cache();
		$this->campaigns   = new AIPS_Campaigns_Repository( null, $this->schedules );
		$this->missed      = new AIPS_Schedule_Missed_Runs_Repository();
		$this->campaign_id = (int) $this->campaigns->create_campaign( array( 'name' => 'Campaign', 'is_active' => 1 ) );
		$this->service     = new AIPS_Schedule_Generation_Service( $this->schedules );
		$this->service->set_generator( $this->generator() );
	}

	public function tearDown(): void {
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	private function generator() {
		$generator = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willReturnCallback( function () {
			++$this->generated;
			if ( $this->generated === $this->pause_after ) {
				$this->campaigns->set_active( $this->campaign_id, 0 );
			}
			return self::factory()->post->create();
		} );
		return $generator;
	}

	private function create_schedule( array $fields = array(), int $quantity = 1 ): int {
		$template_id = (int) ( new AIPS_Template_Repository() )->create( array(
			'name'            => 'Campaign template',
			'prompt_template' => 'Prompt',
			'post_quantity'   => $quantity,
			'post_status'     => 'draft',
			'is_active'       => 1,
		) );
		return (int) $this->schedules->create( array_merge( array(
			'template_id' => $template_id,
			'campaign_id' => $this->campaign_id,
			'frequency'   => 'daily',
			'next_run'    => time() - 60,
			'is_active'   => 1,
		), $fields ) );
	}

	private function fresh( int $id ): object {
		return ( new AIPS_Schedule_Repository() )->get_by_id( $id );
	}

	private function state( int $id ): array {
		return (array) json_decode( (string) $this->fresh( $id )->run_state, true );
	}

	/** Queued slices, by start index. */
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

	private function catch_up(): void {
		$budget = $this->createMock( AIPS_Recovery_Budget::class );
		$budget->method( 'calculate' )->willReturn( array( 'budget' => 5 ) );
		( new AIPS_Schedule_Catchup_Service( $this->missed, $this->schedules, null, $this->generator(), null, null, null, $budget ) )->run_tick();
	}

	private function assert_untouched( int $id, object $before ): void {
		$after = $this->fresh( $id );
		$this->assertSame( 0, $this->generated );
		$this->assertSame(
			array( $before->next_run, $before->run_state, $before->status, '1' ),
			array( $after->next_run, $after->run_state, $after->status, (string) $after->is_active )
		);
		$this->assertSame( array(), $this->missed->get_pending_for_schedule( $id ) );
	}

	public function test_schedules_of_paused_and_archived_campaigns_are_skipped() {
		$id     = $this->create_schedule();
		$before = $this->fresh( $id );

		$this->campaigns->set_active( $this->campaign_id, 0 );
		$this->service->process_due_schedules();
		$this->assert_untouched( $id, $before );

		$this->campaigns->archive_campaign( $this->campaign_id );
		$this->service->process_due_schedules();
		$this->assert_untouched( $id, $before );
	}

	public function test_only_the_paused_campaigns_schedules_are_skipped() {
		$other = (int) $this->campaigns->create_campaign( array( 'name' => 'Running', 'is_active' => 1 ) );
		$held  = $this->create_schedule();
		$due   = array(
			$this->create_schedule( array( 'campaign_id' => $other ) ),
			$this->create_schedule( array( 'campaign_id' => null ) ),
		);
		$this->campaigns->set_active( $this->campaign_id, 0 );

		$this->assertEqualsCanonicalizing( $due, array_map( 'intval', array_column( $this->schedules->get_due_schedules(), 'schedule_id' ) ) );
		foreach ( $due as $id ) {
			$this->service->execute_schedule_with_lock( $this->schedules->get_due_schedule_by_id( $id ) );
		}

		$this->assertSame( 2, $this->generated );
		$this->assertNull( $this->schedules->get_due_schedule_by_id( $held ) );
	}

	public function test_a_campaign_paused_after_the_schedule_was_read_blocks_the_claim() {
		$id  = $this->create_schedule();
		$row = $this->schedules->get_due_schedule_by_id( $id );
		$this->campaigns->set_active( $this->campaign_id, 0 );
		$before = $this->fresh( $id );

		$this->service->execute_schedule_with_lock( $row );

		$this->assert_untouched( $id, $before );
	}

	public function test_queued_job_of_a_paused_campaign_is_not_a_failure() {
		$id = $this->create_schedule();
		// A retry is waiting: the job must not report the old failure again.
		$this->schedules->update_run_state( $id, array( 'status' => 'deferred', 'error_message' => 'Old error' ) );
		$this->campaigns->set_active( $this->campaign_id, 0 );
		$before = $this->fresh( $id );

		$record = $this->createMock( AIPS_Job_Record::class );
		$record->method( 'get_job_type' )->willReturn( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION );
		$record->method( 'get_payload' )->willReturn( array( 'schedule_id' => $id ) );
		$context = $this->createMock( AIPS_Job_Context::class );
		$context->method( 'get_record' )->willReturn( $record );

		$this->assertFalse( $this->service->handle_job_slice( $context )->is_failed() );
		$this->assert_untouched( $id, $before );
	}

	public function test_resume_moves_an_overdue_schedule_to_its_next_regular_date() {
		$slot = intdiv( time() - 10 * DAY_IN_SECONDS - 6 * HOUR_IN_SECONDS, 60 ) * 60;
		$id   = $this->create_schedule( array( 'next_run' => $slot ) );
		$this->schedules->update( $id, array( 'last_success_run' => $slot - DAY_IN_SECONDS ) );
		$this->campaigns->set_active( $this->campaign_id, 0 );

		$this->campaigns->set_active( $this->campaign_id, 1 );
		$this->service->process_due_schedules();
		$this->service->run_missed_runs_sweep();

		$this->assertSame( $slot + 11 * DAY_IN_SECONDS, (int) $this->fresh( $id )->next_run );
		$this->assertSame( 0, $this->generated );
		$this->assertSame( array(), $this->missed->get_pending_for_schedule( $id ) );

		$this->schedules->update( $id, array( 'next_run' => time() - 1 ) );
		$this->service->process_due_schedules();
		$this->assertSame( 1, $this->generated );
	}

	public function test_resume_keeps_a_date_still_ahead() {
		$next_run = time() + DAY_IN_SECONDS;
		$id       = $this->create_schedule( array( 'next_run' => $next_run ) );
		$once     = $this->create_schedule( array( 'next_run' => $next_run, 'frequency' => 'once' ) );

		$this->campaigns->set_active( $this->campaign_id, 0 );
		$this->campaigns->set_active( $this->campaign_id, 1 );

		foreach ( array( $id, $once ) as $schedule_id ) {
			$row = $this->fresh( $schedule_id );
			$this->assertSame( array( $next_run, 1 ), array( (int) $row->next_run, (int) $row->is_active ) );
		}
	}

	public function test_resume_does_not_turn_on_a_schedule_the_user_paused() {
		$paused = $this->create_schedule( array( 'is_active' => 0 ) );
		$active = $this->create_schedule();
		$before = $this->fresh( $paused );

		$this->campaigns->archive_campaign( $this->campaign_id );
		$this->campaigns->restore_campaign( $this->campaign_id );
		$this->assertSame( 1, (int) $this->fresh( $active )->is_active );
		$this->campaigns->set_active( $this->campaign_id, 1 );

		$this->assertEquals( $before, $this->fresh( $paused ) );
		$this->assertSame( 1, (int) $this->fresh( $active )->is_active );
	}

	public function test_resume_turns_off_an_overdue_one_time_schedule() {
		$id = $this->create_schedule( array( 'frequency' => 'once' ) );
		$this->campaigns->set_active( $this->campaign_id, 0 );
		$this->campaigns->set_active( $this->campaign_id, 1 );
		$this->service->process_due_schedules();

		$row = $this->fresh( $id );
		$this->assertSame( 0, $this->generated );
		$this->assertSame( array( 0, 'active' ), array( (int) $row->is_active, $row->status ) );

		$this->service->process_single_schedule( $id );
		$this->assertSame( 1, $this->generated );
	}

	public function test_run_now_works_on_a_paused_campaign() {
		$id = $this->create_schedule( array( 'next_run' => time() + DAY_IN_SECONDS ), 3 );
		$this->campaigns->set_active( $this->campaign_id, 0 );
		$this->service->process_single_schedule( $id );
		$this->assertSame( 3, $this->generated );

		$large = $this->create_schedule( array( 'next_run' => time() + DAY_IN_SECONDS ), 6 );
		$this->service->process_single_schedule( $large );
		$slices = $this->slices();
		$this->assertCount( 3, $slices );
		$this->run_slice( $slices[0] );
		// Resuming the campaign must not stop the manual batch either.
		$this->schedules->update( $large, array( 'next_run' => time() - 60 ) );
		$this->campaigns->set_active( $this->campaign_id, 1 );
		$this->run_slice( $slices[1] );
		$this->run_slice( $slices[2] );

		$this->assertSame( 9, $this->generated );
		$this->assertSame( 'success', $this->state( $large )['status'] );
	}

	public function test_queued_slices_of_a_recurring_run_stop_for_good() {
		$id = $this->create_schedule( array(), 6 );
		$this->service->process_due_schedules();
		$slices = $this->slices();
		$this->run_slice( $slices[0] );
		$this->campaigns->set_active( $this->campaign_id, 0 );

		$this->assertNull( $this->run_slice( $slices[1] ) );
		$this->assertSame( 'cancelled', $this->state( $id )['status'] );

		// A slice still queued when the campaign resumes belongs to the stopped run.
		$this->schedules->update( $id, array( 'next_run' => time() - 60 ) );
		$this->campaigns->set_active( $this->campaign_id, 1 );
		$this->assertNull( $this->run_slice( $slices[2] ) );
		$this->assertSame( 2, $this->generated );

		$this->schedules->update( $id, array( 'next_run' => time() - 1 ) );
		$this->service->process_due_schedules();
		array_map( array( $this, 'run_slice' ), $this->slices() );
		$this->assertSame( 8, $this->generated );
		$this->assertSame( array(), $this->missed->get_pending_for_schedule( $id ) );
	}

	public function test_slices_queued_across_a_whole_pause_do_not_run_after_resuming() {
		$id = $this->create_schedule( array(), 6 );
		$this->service->process_due_schedules();
		$this->campaigns->set_active( $this->campaign_id, 0 );
		$this->schedules->update( $id, array( 'next_run' => time() - 60 ) );
		$this->campaigns->set_active( $this->campaign_id, 1 );

		array_map( array( $this, 'run_slice' ), $this->slices() );

		$this->assertSame( 0, $this->generated );
	}

	public function test_pausing_during_a_slice_stops_before_the_next_post() {
		$id = $this->create_schedule( array(), 6 );
		$this->service->process_due_schedules();
		$this->pause_after = 1;
		array_map( array( $this, 'run_slice' ), $this->slices() );

		$this->assertSame( 1, $this->generated );
		$this->assertSame( 'cancelled', $this->state( $id )['status'] );
		$this->assertSame( array(), $this->missed->get_pending_for_schedule( $id ) );
	}

	public function test_pausing_during_a_small_run_stops_it_without_a_failure() {
		$id                = $this->create_schedule( array(), 3 );
		$this->pause_after = 1;
		$this->service->process_due_schedules();

		$row = $this->fresh( $id );
		$this->assertSame( 1, $this->generated );
		$this->assertSame( 'cancelled', $this->state( $id )['status'] );
		$this->assertSame( array( 'active', 1 ), array( $row->status, (int) $row->is_active ) );
		$this->assertNull( $this->schedules->get_batch_progress( $id ) );
		$this->assertSame( array(), $this->missed->get_pending_for_schedule( $id ) );
	}

	public function test_a_stopped_one_time_run_continues_if_resumed_in_time() {
		$id                = $this->create_schedule( array( 'frequency' => 'once' ), 3 );
		$this->pause_after = 1;
		$this->service->process_due_schedules();
		$this->campaigns->set_active( $this->campaign_id, 1 );
		$this->assertSame( 1, (int) $this->fresh( $id )->is_active );

		$this->schedules->update( $id, array( 'next_run' => time() - 1 ) );
		$this->service->process_due_schedules();

		$this->assertSame( 3, $this->generated );
	}

	public function test_terminated_batches_of_a_paused_campaign_are_not_resumed() {
		$state  = array( 'status' => AIPS_History_Event_Status::TERMINATED, 'total' => 6, 'resume_index' => 2, 'resumable' => true, 'correlation_id' => 'run' );
		$own    = $this->create_schedule( array(), 6 );
		$manual = $this->create_schedule( array(), 6 );
		$this->schedules->update_run_state( $own, $state );
		$this->schedules->update_run_state( $manual, $state + array( 'is_manual' => true ) );
		$this->campaigns->set_active( $this->campaign_id, 0 );

		$summary = ( new AIPS_Schedule_Batch_Resume_Service( $this->schedules, new AIPS_Batch_Queue_Service(), new AIPS_Schedule_Result_Handler( $this->schedules, new AIPS_History_Service(), new AIPS_History_Repository(), new AIPS_Logger() ), new AIPS_Logger() ) )->resume_all();

		$this->assertSame( array( 1, 1 ), array( $summary['resumed'], $summary['skipped'] ) );
		$this->assertSame( array( $manual ), array_values( array_unique( array_map( 'intval', array_column( $this->slices(), 0 ) ) ) ) );
	}

	public function test_catch_up_waits_while_the_campaign_is_paused() {
		update_option( 'aips_catchup_include_paused', 1 );
		AIPS_Config::get_instance()->flush_option_cache();
		$id   = $this->create_schedule( array( 'next_run' => time() + DAY_IN_SECONDS ) );
		$slot = $this->missed->record_missed_slot( $id, time() - HOUR_IN_SECONDS );
		$this->campaigns->set_active( $this->campaign_id, 0 );

		$this->catch_up();
		$this->assertSame( 0, $this->generated );
		$this->assertSame( 'pending', $this->missed->get_by_id( $slot )->status );

		// The slot was missed before the pause, so it is still owed. The paused days are not.
		$this->campaigns->set_active( $this->campaign_id, 1 );
		$this->catch_up();
		$this->assertSame( 1, $this->generated );
		$this->assertSame( 0, (int) $this->fresh( $id )->last_success_run );
	}

	public function test_sweep_does_not_record_slots_of_a_paused_campaign() {
		$id = $this->create_schedule( array( 'frequency' => 'hourly', 'next_run' => time() + HOUR_IN_SECONDS ) );
		$this->schedules->update( $id, array( 'last_success_run' => time() - 5 * HOUR_IN_SECONDS ) );
		$this->campaigns->set_active( $this->campaign_id, 0 );
		$this->service->run_missed_runs_sweep();
		$this->assertSame( array(), $this->missed->get_pending_for_schedule( $id ) );
	}

	public function test_moving_an_overdue_schedule_out_of_a_paused_campaign_does_not_run_it_at_once() {
		$slot = intdiv( time() - 2 * DAY_IN_SECONDS - HOUR_IN_SECONDS, 60 ) * 60;
		$id   = $this->create_schedule( array( 'next_run' => $slot ) );
		$this->campaigns->set_active( $this->campaign_id, 0 );

		$row = $this->fresh( $id );
		( new AIPS_Scheduler() )->save_schedule( array(
			'id'          => $id,
			'template_id' => $row->template_id,
			'frequency'   => 'daily',
			'start_time'  => gmdate( 'Y-m-d\TH:i', $slot ),
			'is_active'   => 1,
			'campaign_id' => '',
		) );

		$row = $this->fresh( $id );
		$this->assertEmpty( $row->campaign_id );
		$this->assertSame( $slot + 3 * DAY_IN_SECONDS, (int) $row->next_run );
	}

	public function test_duplicate_keeps_which_schedules_are_paused() {
		$this->create_schedule();
		$this->create_schedule( array( 'is_active' => 0 ) );
		$date = time() + 5 * DAY_IN_SECONDS;
		$this->create_schedule( array( 'frequency' => 'once', 'next_run' => $date ) );

		$copy = $this->campaigns->duplicate_campaign( $this->campaign_id );
		$rows = $this->campaigns->get_schedules_by_campaign( $copy );

		$this->assertTrue( $this->campaigns->is_on_hold( $copy ) );
		$this->assertSame( array( 1, 0, 1 ), array_map( 'intval', array_column( $rows, 'is_active' ) ) );
		$this->assertSame( $date, (int) $rows[2]->next_run );
	}

	public function test_upgrade_hands_schedules_turned_off_by_the_old_pause_to_the_campaign() {
		$paused = (int) $this->campaigns->create_campaign( array( 'name' => 'Paused', 'is_active' => 0 ) );
		$held   = $this->create_schedule( array( 'campaign_id' => $paused, 'is_active' => 0 ) );
		$failed = $this->create_schedule( array( 'campaign_id' => $paused, 'is_active' => 0, 'status' => 'failed' ) );
		$own    = $this->create_schedule( array( 'is_active' => 0 ) );

		$method = new ReflectionMethod( AIPS_DB_Migrations::class, 'migrate_to_3_12_1' );
		$method->setAccessible( true );
		$this->assertTrue( $method->invoke( new AIPS_DB_Migrations() ) );

		$active = array_map( function ( $id ) {
			return (int) $this->fresh( $id )->is_active;
		}, array( $held, $failed, $own ) );
		$this->assertSame( array( 1, 0, 0 ), $active );
		$this->service->process_due_schedules();
		$this->assertSame( 0, $this->generated );
	}
}

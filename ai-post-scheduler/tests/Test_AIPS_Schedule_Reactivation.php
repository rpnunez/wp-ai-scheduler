<?php
/**
 * Turning a paused schedule or author back on keeps its regular time.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Schedule_Reactivation extends WP_UnitTestCase {

	/** @var AIPS_Schedule_Repository */
	private $schedules;

	/** @var int Regular run date that passed 10 days and 6 hours ago. */
	private $slot;

	/** @var int First date of the same daily timetable that is still ahead. */
	private $next_slot;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		update_option( 'aips_generation_delay_seconds', 0 );
		update_option( 'timezone_string', 'UTC' );
		AIPS_Config::get_instance()->flush_option_cache();
		$this->schedules = new AIPS_Schedule_Repository();
		$this->slot      = intdiv( time() - 10 * DAY_IN_SECONDS - 6 * HOUR_IN_SECONDS, 60 ) * 60;
		$this->next_slot = $this->slot + 11 * DAY_IN_SECONDS;
	}

	public function tearDown(): void {
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	private function paused( array $fields = array(), int $quantity = 1 ): int {
		$template_id = (int) ( new AIPS_Template_Repository() )->create( array(
			'name'            => 'Reactivation template',
			'prompt_template' => 'Prompt',
			'post_quantity'   => $quantity,
			'post_status'     => 'draft',
			'is_active'       => 1,
		) );
		return (int) $this->schedules->create( array_merge( array(
			'template_id' => $template_id,
			'frequency'   => 'daily',
			'next_run'    => $this->slot,
			'is_active'   => 0,
		), $fields ) );
	}

	/** Save the edit form with "Active" ticked; it sends the shown date without seconds. */
	private function save_form( int $id, array $fields = array() ): object {
		$row = $this->schedules->get_by_id( $id );
		( new AIPS_Scheduler() )->save_schedule( array_merge( array(
			'id'          => $id,
			'template_id' => $row->template_id,
			'frequency'   => $row->frequency,
			'start_time'  => gmdate( 'Y-m-d\TH:i', (int) $row->next_run ),
			'is_active'   => 1,
		), $fields ) );
		return $this->fresh( $id );
	}

	private function fresh( int $id ): object {
		return ( new AIPS_Schedule_Repository() )->get_by_id( $id );
	}

	/** Run a due schedule and return the number of posts it made. */
	private function run_due( int $id ): int {
		$made      = 0;
		$generator = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willReturnCallback( function () use ( &$made ) {
			++$made;
			return self::factory()->post->create();
		} );
		$repository = new AIPS_Schedule_Repository();
		$service    = new AIPS_Schedule_Generation_Service( $repository );
		$service->set_generator( $generator );
		$service->execute_schedule_with_lock( $repository->get_due_schedule_by_id( $id ) );
		return $made;
	}

	public function test_turning_on_in_the_edit_form_keeps_the_regular_time() {
		$id = $this->paused();
		$this->schedules->update( $id, array( 'last_success_run' => $this->slot - DAY_IN_SECONDS ) );

		$row = $this->save_form( $id );

		$this->assertSame( array( 1, $this->next_slot, 0 ), array( (int) $row->is_active, (int) $row->next_run, (int) $row->last_success_run ) );
		$this->assertNull( ( new AIPS_Schedule_Repository() )->get_due_schedule_by_id( $id ) );

		// The first run after it must not report the paused days as missed.
		$this->schedules->update( $id, array( 'next_run' => time() - 1 ) );
		$this->assertSame( 1, $this->run_due( $id ) );
		$this->assertCount( 0, ( new AIPS_Schedule_Missed_Runs_Repository() )->get_pending_for_schedule( $id ) );
	}

	public function test_edit_form_applies_a_new_cadence_and_timing_rules() {
		$row = $this->save_form( $this->paused(), array( 'frequency' => 'weekly' ) );
		$this->assertSame( $this->slot + 2 * WEEK_IN_SECONDS, (int) $row->next_run );

		$row = $this->save_form( $this->paused( array( 'blackout_dates' => gmdate( 'Y-m-d', $this->next_slot ) ) ) );
		$this->assertSame( $this->next_slot + DAY_IN_SECONDS, (int) $row->next_run );
	}

	public function test_edit_form_keeps_a_date_the_user_picked() {
		$future = intdiv( time() + 3 * DAY_IN_SECONDS, 60 ) * 60;
		$id     = $this->paused();
		$this->schedules->update_batch_progress( $id, 1, 3, 0, array( 999 ) );
		$row = $this->save_form( $id, array( 'start_time' => gmdate( 'Y-m-d\TH:i', $future ) ) );
		$this->assertSame( $future, (int) $row->next_run );
		$this->assertEmpty( $row->batch_progress );

		// An empty date means "start now".
		$row = $this->save_form( $this->paused(), array( 'start_time' => '' ) );
		$this->assertEqualsWithDelta( time(), (int) $row->next_run, 5 );
	}

	public function test_edit_form_leaves_paused_active_and_one_time_schedules_alone() {
		$row = $this->save_form( $this->paused(), array( 'is_active' => 0 ) );
		$this->assertSame( array( 0, $this->slot ), array( (int) $row->is_active, (int) $row->next_run ) );

		$row = $this->save_form( $this->paused( array( 'is_active' => 1 ) ) );
		$this->assertSame( $this->slot, (int) $row->next_run );

		$row = $this->save_form( $this->paused( array( 'frequency' => 'once' ) ) );
		$this->assertSame( $this->slot, (int) $row->next_run );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function provide_switches(): array {
		return array( 'switch' => array( 'one' ), 'bulk' => array( 'bulk' ), 'edit form' => array( 'form' ) );
	}

	private function turn_on( int $id, string $how ): object {
		if ( 'form' === $how ) {
			return $this->save_form( $id );
		}
		'bulk' === $how ? $this->schedules->set_active_bulk( array( $id ), 1 ) : $this->schedules->set_active( $id, 1 );
		return $this->fresh( $id );
	}

	/**
	 * @dataProvider provide_switches
	 */
	public function test_next_run_does_not_count_posts_of_an_old_run( string $how ) {
		$id = $this->paused( array(), 3 );
		$this->schedules->update_batch_progress( $id, 1, 3, 0, array( 999 ) );
		$this->schedules->update_run_state( $id, array( 'status' => 'yielded', 'slot_time' => $this->slot ) );

		$row = $this->turn_on( $id, $how );
		$this->assertEmpty( $row->batch_progress );
		$this->assertEmpty( $row->run_state );

		$this->schedules->update( $id, array( 'next_run' => time() - 1 ) );
		$this->assertSame( 3, $this->run_due( $id ) );
	}

	/**
	 * @dataProvider provide_switches
	 */
	public function test_interrupted_run_does_not_move_the_regular_time( string $how ) {
		// The run stopped early and was to resume 5 minutes later.
		$id = $this->paused( array( 'next_run' => $this->slot + 5 * MINUTE_IN_SECONDS ), 3 );
		$this->schedules->update_run_state( $id, array(
			'status'          => 'yielded',
			'slot_time'       => $this->slot,
			'resume_next_run' => $this->slot + DAY_IN_SECONDS,
		) );

		$this->assertSame( $this->next_slot, (int) $this->turn_on( $id, $how )->next_run );
	}

	/**
	 * @dataProvider provide_switches
	 */
	public function test_run_still_waiting_to_resume_is_finished( string $how ) {
		$resume = intdiv( time() + 10 * MINUTE_IN_SECONDS, 60 ) * 60;
		$id     = $this->paused( array( 'next_run' => $resume ), 3 );
		$state  = array( 'status' => 'yielded', 'slot_time' => time() - 60, 'resume_next_run' => $this->next_slot );
		$this->schedules->update_batch_progress( $id, 1, 3, 0, array( 999 ) );
		$this->schedules->update_run_state( $id, $state );

		$row = $this->turn_on( $id, $how );
		$this->assertSame( $resume, (int) $row->next_run );
		$this->assertSame( $state, json_decode( $row->run_state, true ) );

		$this->schedules->update( $id, array( 'next_run' => time() - 1 ) );
		$this->assertSame( 2, $this->run_due( $id ) );
		$this->assertSame( $this->next_slot, (int) $this->fresh( $id )->next_run );
	}

	private function author( array $fields = array() ): int {
		return (int) ( new AIPS_Authors_Repository() )->create( array_merge( array(
			'name'                       => 'Author',
			'field_niche'                => 'Niche',
			'is_active'                  => 1,
			'topic_generation_is_active' => 0,
			'post_generation_is_active'  => 0,
			'topic_generation_frequency' => 'weekly',
			'post_generation_frequency'  => 'daily',
			'topic_generation_next_run'  => $this->slot,
			'post_generation_next_run'   => $this->slot,
			'topic_generation_last_run'  => $this->slot - WEEK_IN_SECONDS,
			'post_generation_last_run'   => $this->slot - DAY_IN_SECONDS,
		), $fields ) );
	}

	private function author_runs( int $id ): array {
		$author = ( new AIPS_Authors_Repository() )->get_by_id( $id );
		return array( (int) $author->topic_generation_next_run, (int) $author->post_generation_next_run );
	}

	public function test_author_stage_turned_back_on_keeps_its_regular_time() {
		$service = new AIPS_Unified_Schedule_Service();
		$weekly  = $this->slot + 2 * WEEK_IN_SECONDS;

		$id = $this->author();
		$service->toggle( $id, AIPS_Unified_Schedule_Service::TYPE_AUTHOR_TOPIC, 1 );
		$this->assertSame( array( $weekly, $this->slot ), $this->author_runs( $id ) );
		$service->toggle( $id, AIPS_Unified_Schedule_Service::TYPE_AUTHOR_POST, 1 );
		$this->assertSame( array( $weekly, $this->next_slot ), $this->author_runs( $id ) );

		$id = $this->author();
		$service->toggle( $id, AIPS_Unified_Schedule_Service::TYPE_BLUEPRINT, 1 );
		$this->assertSame( array( $weekly, $this->next_slot ), $this->author_runs( $id ) );

		// The author's own Active box, with only one stage switched on.
		$id = $this->author( array( 'is_active' => 0, 'post_generation_is_active' => 1 ) );
		( new AIPS_Authors_Repository() )->update( $id, array( 'is_active' => 1 ) );
		$this->assertSame( array( $this->slot, $this->next_slot ), $this->author_runs( $id ) );
	}

	public function test_author_dates_that_should_stay_are_left_alone() {
		$repository = new AIPS_Authors_Repository();
		$future     = time() + HOUR_IN_SECONDS;
		$cases      = array(
			'never ran'  => array( array( 'topic_generation_last_run' => 0 ), 1, $this->slot ),
			'future'     => array( array( 'topic_generation_next_run' => $future ), 1, $future ),
			'already on' => array( array( 'topic_generation_is_active' => 1 ), 1, $this->slot ),
			'turned off' => array( array( 'topic_generation_is_active' => 1 ), 0, $this->slot ),
		);
		foreach ( $cases as $name => $case ) {
			$id = $this->author( $case[0] );
			$repository->update_topic_generation_active( $id, $case[1] );
			$this->assertSame( $case[2], $this->author_runs( $id )[0], $name );
		}
	}

	/**
	 * @dataProvider provide_switches
	 */
	public function test_batch_stopped_by_the_setting_can_still_be_resumed( string $how ) {
		$id    = $this->paused( array( 'next_run' => $this->next_slot ), 20 );
		$state = array( 'status' => 'terminated', 'completed' => 8, 'total' => 20, 'resumable' => true, 'resume_index' => 8, 'slot_time' => $this->next_slot - DAY_IN_SECONDS );
		$this->schedules->update_run_state( $id, $state );

		$this->assertSame( $state, json_decode( (string) $this->turn_on( $id, $how )->run_state, true ) );
	}

	/**
	 * @dataProvider provide_switches
	 */
	public function test_active_schedule_keeps_its_missed_runs( string $how ) {
		// A run date with seconds, as "start now" schedules have; the form drops them.
		$next_run = $this->next_slot + 42;
		$last     = $next_run - 3 * DAY_IN_SECONDS;
		$id       = $this->paused( array( 'is_active' => 1, 'next_run' => $next_run ) );
		$this->schedules->update( $id, array( 'last_success_run' => $last ) );

		$row = $this->turn_on( $id, $how );
		$this->assertSame( array( $next_run, $last ), array( (int) $row->next_run, (int) $row->last_success_run ) );

		$repository = new AIPS_Schedule_Repository();
		( new AIPS_Schedule_Generation_Service( $repository ) )->run_missed_runs_sweep();
		$this->assertCount( 2, ( new AIPS_Schedule_Missed_Runs_Repository() )->get_pending_for_schedule( $id ) );
	}

	public function test_moving_an_active_schedule_starts_a_new_timetable() {
		$id = $this->paused( array( 'is_active' => 1, 'next_run' => $this->next_slot ) );
		$this->schedules->update( $id, array( 'last_success_run' => $this->slot ) );

		$row = $this->save_form( $id, array( 'start_time' => gmdate( 'Y-m-d\TH:i', $this->next_slot + HOUR_IN_SECONDS ) ) );

		$this->assertSame( array( $this->next_slot + HOUR_IN_SECONDS, 0 ), array( (int) $row->next_run, (int) $row->last_success_run ) );
	}
}

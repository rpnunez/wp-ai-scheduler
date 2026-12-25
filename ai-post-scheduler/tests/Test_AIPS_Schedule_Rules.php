<?php
/**
 * Campaign timing rules and post type rules are applied to scheduled runs.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Schedule_Rules extends WP_UnitTestCase {

	/** @var array[] Post type and prompt of each generated post. */
	private $generated = array();

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		update_option( 'timezone_string', 'America/New_York' );
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		update_option( 'aips_generation_delay_seconds', 0 );
		AIPS_Config::get_instance()->flush_option_cache();
		$this->generated = array();
	}

	public function tearDown(): void {
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	private function ts( string $local ): int {
		return ( new DateTimeImmutable( $local, wp_timezone() ) )->getTimestamp();
	}

	private function assert_next( array $rules, string $from, string $expected ): void {
		$next = AIPS_Schedule_Rules::next_allowed( (object) $rules, $this->ts( $from ) );
		$this->assertSame( $expected, wp_date( 'Y-m-d H:i', $next ) );
	}

	public function test_next_allowed_time() {
		$window = array( 'frequency' => 'hourly', 'time_window_start' => '09:00', 'time_window_end' => '17:00' );
		$this->assert_next( $window, '2030-06-10 03:15', '2030-06-10 09:00' );
		$this->assert_next( $window, '2030-06-10 12:15', '2030-06-10 12:15' );
		$this->assert_next( $window, '2030-06-10 18:15', '2030-06-11 09:00' );

		$overnight = array( 'frequency' => 'hourly', 'time_window_start' => '22:00', 'time_window_end' => '06:00' );
		$this->assert_next( $overnight, '2030-06-10 02:00', '2030-06-10 02:00' );
		$this->assert_next( $overnight, '2030-06-10 12:00', '2030-06-10 22:00' );
	}

	public function test_next_allowed_date() {
		// 2030-06-15 is a Saturday.
		$this->assert_next( array( 'frequency' => 'daily', 'day_preferences' => '1,2,3,4,5' ), '2030-06-15 10:00', '2030-06-17 10:00' );
		$this->assert_next( array( 'frequency' => 'every_monday', 'blackout_dates' => "2030-06-17\r\n2030-07-04" ), '2030-06-17 10:00', '2030-06-24 10:00' );
		// A cadence that never lands on an allowed day still runs on one.
		$this->assert_next( array( 'frequency' => 'every_monday', 'day_preferences' => '2' ), '2030-06-17 10:00', '2030-06-18 00:00' );
	}

	public function test_season_runs_through_its_end_date() {
		$schedule = (object) array( 'season_end_date' => strtotime( '2030-06-15 UTC' ) );
		$this->assertFalse( AIPS_Schedule_Rules::has_ended( $schedule, $this->ts( '2030-06-15 23:00' ) ) );
		$this->assertTrue( AIPS_Schedule_Rules::has_ended( $schedule, $this->ts( '2030-06-16 00:30' ) ) );
	}

	private function create_schedule( array $overrides ): int {
		$template_id = (int) ( new AIPS_Template_Repository() )->create( array(
			'name'            => 'Rules template',
			'prompt_template' => 'Main prompt',
			'post_quantity'   => 1,
			'post_status'     => 'draft',
			'is_active'       => 1,
		) );
		$campaigns   = AIPS_Campaigns_Repository::instance();
		$campaign_id = (int) $campaigns->create_campaign( array( 'name' => 'Rules campaign', 'is_active' => 1 ) );
		$campaigns->link_template( $campaign_id, $template_id, array( 'post_type' => 'post' ) );

		return (int) ( new AIPS_Schedule_Repository() )->create( array_merge( array(
			'template_id' => $template_id,
			'campaign_id' => $campaign_id,
			'frequency'   => 'daily',
			'next_run'    => time() - 60,
			'is_active'   => 1,
		), $overrides ) );
	}

	private function run_schedule( int $id ) {
		$generator = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willReturnCallback(
			function ( $context ) {
				$this->generated[] = array( $context->get_post_type(), $context->get_content_prompt() );
				return self::factory()->post->create();
			}
		);
		$scheduler = new AIPS_Scheduler();
		$scheduler->set_generator( $generator );
		$scheduler->process_queued_due_schedule( $id );

		return ( new AIPS_Schedule_Repository() )->get_by_id( $id );
	}

	public function test_blackout_postpones_a_due_run() {
		$due = time() - 5 * MINUTE_IN_SECONDS;
		$row = $this->run_schedule( $this->create_schedule( array(
			'next_run'       => $due,
			'blackout_dates' => wp_date( 'Y-m-d' ),
		) ) );

		$this->assertSame( array(), $this->generated );
		$this->assertSame( wp_date( 'H:i:s', $due ), wp_date( 'H:i:s', (int) $row->next_run ) );
		$this->assertGreaterThan( time(), (int) $row->next_run );
		$this->assertSame( 1, (int) $row->is_active );
	}

	public function test_finished_season_deactivates_schedule_and_campaign() {
		$row = $this->run_schedule( $this->create_schedule( array( 'season_end_date' => time() - 3 * DAY_IN_SECONDS ) ) );

		$this->assertSame( array(), $this->generated );
		$this->assertSame( 0, (int) $row->is_active );
		$this->assertSame( 0, (int) AIPS_Campaigns_Repository::instance()->get_campaign_by_id( (int) $row->campaign_id )->is_active );
	}

	public function test_post_type_rules_set_type_prompt_and_quantity() {
		$rules = wp_json_encode( array(
			array( 'post_type' => 'post', 'quantity' => 2, 'prompt_override' => '' ),
			array( 'post_type' => 'page', 'quantity' => 1, 'prompt_override' => 'Write a "landing" page' ),
		) );
		$this->run_schedule( $this->create_schedule( array( 'post_type_rules' => $rules ) ) );

		$this->assertSame(
			array(
				array( 'post', 'Main prompt' ),
				array( 'post', 'Main prompt' ),
				array( 'page', 'Write a "landing" page' ),
			),
			$this->generated
		);
	}

	public function test_save_schedule_stores_post_type_rules() {
		$rules = '[{"post_type":"page","quantity":1,"prompt_override":"Say \"hi\""}]';
		$id    = ( new AIPS_Scheduler() )->save_schedule( array(
			'template_id'     => 1,
			'frequency'       => 'daily',
			'start_time'      => '2030-06-15T10:00',
			'post_type_rules' => $rules,
			'day_preferences' => '1',
		) );
		$row   = ( new AIPS_Schedule_Repository() )->get_by_id( $id );

		$this->assertSame( $rules, $row->post_type_rules );
		$this->assertSame( $this->ts( '2030-06-17 10:00' ), (int) $row->next_run );
	}

	/**
	 * Weekly schedule whose slot passed 10 minutes ago, in a window that closed 5 minutes ago.
	 *
	 * @return array{0:int,1:int} Schedule ID and slot.
	 */
	private function late_weekly_schedule(): array {
		// Keep the window inside one day whatever the time of the test run.
		update_option( 'timezone_string', 'Etc/GMT' . ( ( $shift = (int) gmdate( 'G' ) - 12 ) >= 0 ? '+' : '' ) . $shift );
		$slot = intdiv( time(), 60 ) * 60 - 10 * MINUTE_IN_SECONDS;
		$id   = $this->create_schedule( array(
			'frequency'         => 'weekly',
			'next_run'          => $slot,
			'time_window_start' => wp_date( 'H:i', $slot - HOUR_IN_SECONDS ),
			'time_window_end'   => wp_date( 'H:i', $slot + 5 * MINUTE_IN_SECONDS ),
		) );
		return array( $id, $slot );
	}

	private function schedule_row( int $id ): object {
		return ( new AIPS_Schedule_Repository() )->get_by_id( $id );
	}

	/** Pretend the postponed date has come, while the window is open. */
	private function open_window( int $id ): void {
		global $wpdb;
		$row                            = $this->schedule_row( $id );
		$state                          = json_decode( $row->run_state, true );
		$state['postponed']['next_run'] = time() - 1;
		$wpdb->update( $wpdb->prefix . 'aips_schedule', array(
			'next_run'          => time() - 1,
			'run_state'         => wp_json_encode( $state ),
			'time_window_start' => '00:00',
			'time_window_end'   => '23:59',
		), array( 'id' => $id ) );
		AIPS_Cache::reset_request_cache();
	}

	public function test_late_cron_postpones_a_run_and_keeps_the_regular_day() {
		list( $id, $slot ) = $this->late_weekly_schedule();
		$row               = $this->run_schedule( $id );

		$this->assertSame( array(), $this->generated );
		$opening = $slot - HOUR_IN_SECONDS + DAY_IN_SECONDS;
		$this->assertSame( $opening, (int) $row->next_run );
		$this->assertSame(
			array( 'next_run' => $opening, 'slot_time' => $slot, 'resume_next_run' => $slot + WEEK_IN_SECONDS ),
			AIPS_Schedule_Rules::postponed_run( $row )
		);

		$this->open_window( $id );
		$row = $this->run_schedule( $id );

		$this->assertCount( 1, $this->generated );
		$this->assertSame( $slot + WEEK_IN_SECONDS, (int) $row->next_run );
		$this->assertSame( array(), AIPS_Schedule_Rules::postponed_run( $row ) );
	}

	public function test_run_now_and_pausing_keep_the_regular_day_of_a_postponed_run() {
		list( $id, $slot ) = $this->late_weekly_schedule();
		$this->run_schedule( $id );
		$postponed = AIPS_Schedule_Rules::postponed_run( $this->schedule_row( $id ) );

		$run_now = function ( $result ) use ( $id ) {
			$generator = $this->createMock( AIPS_Generator::class );
			$generator->method( 'generate_post' )->willReturn( $result );
			$service = new AIPS_Schedule_Generation_Service( new AIPS_Schedule_Repository() );
			$service->set_generator( $generator );
			$service->process_single_schedule( $id );
		};

		// A failed Run Now gives the postponed run back.
		$run_now( new WP_Error( 'gen_fail', 'No' ) );
		$this->assertSame( $postponed, AIPS_Schedule_Rules::postponed_run( $this->schedule_row( $id ) ) );

		$repository = new AIPS_Schedule_Repository();
		$repository->set_active( $id, 0 );
		$repository->set_active( $id, 1 );
		$this->assertSame( $postponed, AIPS_Schedule_Rules::postponed_run( $this->schedule_row( $id ) ) );

		// One that works replaces it.
		$run_now( self::factory()->post->create() );
		$this->assertSame( $slot + WEEK_IN_SECONDS, (int) $this->schedule_row( $id )->next_run );
	}

	public function test_late_run_goes_to_catch_up_while_a_batch_is_running() {
		list( $id, $slot ) = $this->late_weekly_schedule();
		$state             = array( 'status' => 'batch_processing', 'total' => 9, 'done' => array( 0 ), 'dispatched_at' => time(), 'correlation_id' => 'run' );
		( new AIPS_Schedule_Repository() )->update_run_state( $id, $state );

		$row = $this->run_schedule( $id );

		$this->assertSame( $slot + WEEK_IN_SECONDS, (int) $row->next_run );
		$this->assertSame( $state, json_decode( $row->run_state, true ) );
		$this->assertTrue( ( new AIPS_Schedule_Missed_Runs_Repository() )->has_slot( $id, $slot ) );
	}
}

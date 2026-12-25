<?php
/**
 * Schedules keep the local day, time and settings the user picked.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Schedule_Cadence extends WP_UnitTestCase {

	/** @var AIPS_Interval_Calculator */
	private $calculator;

	public function setUp(): void {
		parent::setUp();
		update_option( 'timezone_string', 'America/New_York' );
		$this->calculator = new AIPS_Interval_Calculator();
	}

	private function ts( string $local ): int {
		return ( new DateTimeImmutable( $local, wp_timezone() ) )->getTimestamp();
	}

	private function assert_next( string $frequency, string $from, string $expected ): void {
		$next = $this->calculator->calculate_next_timestamp( $frequency, $this->ts( $from ) );
		$this->assertSame( $expected, wp_date( 'Y-m-d H:i', $next ), "$frequency from $from" );
	}

	/** Monday 22:00 in New York is already Tuesday in UTC. */
	public function test_weekday_is_counted_in_site_time() {
		$this->assert_next( 'every_monday', '2030-06-10 22:00', '2030-06-17 22:00' );
	}

	public function test_time_of_day_survives_daylight_saving() {
		$this->assert_next( 'daily', '2030-03-09 09:00', '2030-03-10 09:00' );
		$this->assert_next( 'weekly', '2030-03-08 09:00', '2030-03-15 09:00' );
		$this->assert_next( 'every_monday', '2030-10-28 09:00', '2030-11-04 09:00' );
	}

	public function test_hourly_always_moves_an_hour_through_the_repeated_hour() {
		// 01:30 EDT on the day clocks go back; the next hour is 01:30 EST.
		$base = strtotime( '2030-11-03 05:30:00 UTC' );
		$this->assertSame( $base + 3600, $this->calculator->calculate_next_timestamp( 'hourly', $base ) );
	}

	public function test_monthly_anchor_survives_february() {
		$this->assert_next( 'monthly_last', '2030-01-31 09:00', '2030-02-28 09:00' );
		$this->assert_next( 'monthly_last', '2030-02-28 09:00', '2030-03-31 09:00' );
		$this->assert_next( 'monthly_30', '2030-02-28 09:00', '2030-03-30 09:00' );
		$this->assert_next( 'monthly', '2030-02-28 09:00', '2030-03-28 09:00' );
	}

	public function test_saving_monthly_on_a_late_day_picks_the_anchored_frequency() {
		$scheduler  = new AIPS_Scheduler();
		$repository = new AIPS_Schedule_Repository();

		foreach ( array( '31' => 'monthly_last', '30' => 'monthly_30', '29' => 'monthly_29', '15' => 'monthly' ) as $day => $expected ) {
			$id = $scheduler->save_schedule( array(
				'template_id' => 1,
				'frequency'   => 'monthly',
				'start_time'  => "2030-01-{$day}T21:00",
				'is_active'   => 1,
			) );
			$this->assertSame( $expected, $repository->get_by_id( $id )->frequency );
		}
	}

	public function test_blank_structure_and_pattern_clear_the_saved_values() {
		$scheduler  = new AIPS_Scheduler();
		$repository = new AIPS_Schedule_Repository();
		$base       = array(
			'template_id' => 1,
			'frequency'   => 'daily',
			'start_time'  => '2030-01-10T09:00',
			'is_active'   => 1,
		);

		$id = $scheduler->save_schedule( $base + array( 'article_structure_id' => 5, 'rotation_pattern' => 'random' ) );

		$scheduler->save_schedule( $base + array( 'id' => $id ) );
		$row = $repository->get_by_id( $id );
		$this->assertSame( 5, (int) $row->article_structure_id, 'Omitted keeps the value' );
		$this->assertSame( 'random', $row->rotation_pattern );

		$scheduler->save_schedule( $base + array( 'id' => $id, 'article_structure_id' => null, 'rotation_pattern' => null ) );
		$row = $repository->get_by_id( $id );
		$this->assertNull( $row->article_structure_id );
		$this->assertNull( $row->rotation_pattern );
	}
}

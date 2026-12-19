<?php
/**
 * Tests for AIPS_Scheduler::save_schedule().
 *
 * @package AI_Post_Scheduler
 */

if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() {
		return (object) array(
			'ID'         => 0,
			'user_login' => '',
		);
	}
}

class Test_AIPS_Scheduler_Save extends WP_UnitTestCase {

	/** @var AIPS_Scheduler */
	private $scheduler;

	/** @var AIPS_Schedule_Repository|\PHPUnit\Framework\MockObject\MockObject */
	private $repository;

	public function setUp(): void {
		parent::setUp();

		$this->scheduler = new AIPS_Scheduler();
		$this->repository = $this->getMockBuilder( 'AIPS_Schedule_Repository' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'create', 'get_by_id', 'update' ) )
			->getMock();

		$this->scheduler->set_repository( $this->repository );
	}

	public function test_save_schedule_creates_inactive_schedule_when_flag_is_zero() {
		$this->repository->expects( $this->once() )
			->method( 'create' )
			->with(
				$this->callback(
					function ( $data ) {
						return isset( $data['is_active'] )
							&& 0 === $data['is_active']
							&& 15 === $data['template_id']
							&& 'daily' === $data['frequency'];
					}
				)
			)
			->willReturn( false );

		$schedule_id = $this->scheduler->save_schedule(
			array(
				'template_id' => 15,
				'frequency'   => 'daily',
				'start_time'  => '2026-03-20 09:00:00',
				'is_active'   => 0,
				'topic'       => 'Inactive schedule',
			)
		);

		$this->assertFalse( $schedule_id );
	}

	public function test_save_schedule_updates_existing_schedule_to_inactive_when_flag_is_zero() {
		$this->repository->expects( $this->exactly( 3 ) )
			->method( 'get_by_id' )
			->with( 77 )
			->willReturn( null );

		$this->repository->expects( $this->once() )
			->method( 'update' )
			->with(
				77,
				$this->callback(
					function ( $data ) {
						return isset( $data['is_active'] )
							&& 0 === $data['is_active']
							&& 15 === $data['template_id']
							&& 'daily' === $data['frequency'];
					}
				)
			)
			->willReturn( true );

		$updated_id = $this->scheduler->save_schedule(
			array(
				'id'          => 77,
				'template_id' => 15,
				'frequency'   => 'daily',
				'start_time'  => '2026-03-20 10:00:00',
				'is_active'   => 0,
				'topic'       => 'Now inactive schedule',
			)
		);

		$this->assertSame( 77, $updated_id );
	}

	public function test_save_schedule_interprets_start_time_in_site_timezone_not_php_default() {
		$original_timezone_string = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'America/New_York' );

		$this->repository->expects( $this->once() )
			->method( 'create' )
			->with(
				$this->callback(
					function ( $data ) {
						// 2026-03-20T09:00 in America/New_York (EDT, UTC-4) is 13:00 UTC.
						$expected_utc = AIPS_DateTime::fromMysql( '2026-03-20 13:00:00' )->timestamp();
						return isset( $data['next_run'] ) && $expected_utc === (int) $data['next_run'];
					}
				)
			)
			->willReturn( 42 );

		$this->scheduler->save_schedule(
			array(
				'template_id' => 15,
				'frequency'   => 'daily',
				'start_time'  => '2026-03-20T09:00',
				'is_active'   => 1,
				'topic'       => 'Timezone-sensitive schedule',
			)
		);

		update_option( 'timezone_string', $original_timezone_string );
	}
	public function test_save_schedule_update_keeps_campaign_and_timing_fields_when_not_supplied() {
		$this->repository->method( 'get_by_id' )->willReturn( null );

		$this->repository->expects( $this->once() )
			->method( 'update' )
			->with(
				78,
				$this->callback(
					function ( $data ) {
						foreach ( array( 'campaign_id', 'campaign_mode', 'blackout_dates', 'time_window_start', 'time_window_end', 'day_preferences', 'season_end_date' ) as $key ) {
							if ( array_key_exists( $key, $data ) ) {
								return false;
							}
						}
						return true;
					}
				)
			)
			->willReturn( true );

		$this->scheduler->save_schedule(
			array(
				'id'          => 78,
				'template_id' => 15,
				'frequency'   => 'daily',
				'start_time'  => '2026-03-20 10:00:00',
				'is_active'   => 1,
			)
		);
	}

	public function test_save_schedule_update_writes_campaign_when_supplied() {
		$this->repository->method( 'get_by_id' )->willReturn( null );

		$this->repository->expects( $this->once() )
			->method( 'update' )
			->with(
				79,
				$this->callback(
					function ( $data ) {
						return array_key_exists( 'campaign_id', $data ) && 12 === $data['campaign_id'];
					}
				)
			)
			->willReturn( true );

		$this->scheduler->save_schedule(
			array(
				'id'          => 79,
				'template_id' => 15,
				'frequency'   => 'daily',
				'start_time'  => '2026-03-20 10:00:00',
				'is_active'   => 1,
				'campaign_id' => 12,
			)
		);
	}

	public function test_save_schedule_update_detaches_campaign_when_zero_is_supplied() {
		$this->repository->method( 'get_by_id' )->willReturn( null );

		$this->repository->expects( $this->once() )
			->method( 'update' )
			->with(
				80,
				$this->callback(
					function ( $data ) {
						return array_key_exists( 'campaign_id', $data ) && null === $data['campaign_id'];
					}
				)
			)
			->willReturn( true );

		$this->scheduler->save_schedule(
			array(
				'id'          => 80,
				'template_id' => 15,
				'frequency'   => 'daily',
				'start_time'  => '2026-03-20 10:00:00',
				'is_active'   => 1,
				'campaign_id' => 0,
			)
		);
	}

	public function test_save_schedule_create_defaults_campaign_mode_to_template() {
		$this->repository->expects( $this->once() )
			->method( 'create' )
			->with(
				$this->callback(
					function ( $data ) {
						return isset( $data['campaign_mode'] ) && 'template' === $data['campaign_mode'];
					}
				)
			)
			->willReturn( false );

		$this->scheduler->save_schedule(
			array(
				'template_id' => 15,
				'frequency'   => 'daily',
				'start_time'  => '2026-03-20 09:00:00',
				'is_active'   => 1,
			)
		);
	}
}

<?php
/**
 * Matrix-review coverage for the Action Scheduler cron defects.
 *
 * The Action Scheduler library is not vendored. When its functions are
 * absent, the support shim models Action Scheduler 3.9.3: recurrence is
 * stored and read back as seconds, and as_unschedule_action() cancels one
 * earliest match.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Cron_Backend_Matrix_Defects extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			require_once __DIR__ . '/support/aips-fake-action-scheduler.php';
		}
		if ( class_exists( 'AIPS_Fake_Action_Scheduler_Store' ) ) {
			AIPS_Fake_Action_Scheduler_Store::reset();
		}
		add_filter( 'cron_schedules', array( $this, 'register_fifteen_minutes' ) );
	}

	public function tearDown(): void {
		$hooks = array(
			'aips_matrix_h01',
			'aips_matrix_h01_change',
			'aips_matrix_m01',
			'aips_matrix_m01_occ',
			'aips_matrix_l01',
			'aips_matrix_orphan',
		);
		$hooks = array_merge( $hooks, ( new AIPS_Cron_Registry() )->get_all_hooks() );
		foreach ( array_unique( $hooks ) as $hook ) {
			wp_unschedule_hook( $hook );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, null, '' );
			}
		}
		if ( class_exists( 'AIPS_Fake_Action_Scheduler_Store' ) ) {
			AIPS_Fake_Action_Scheduler_Store::reset();
		}
		remove_filter( 'cron_schedules', array( $this, 'register_fifteen_minutes' ) );
		delete_option( 'aips_notif_digest_enabled' );
		parent::tearDown();
	}

	/**
	 * @param array<string,mixed> $schedules Schedules.
	 * @return array<string,mixed>
	 */
	public function register_fifteen_minutes( $schedules ) {
		$schedules['fifteen_minutes'] = array(
			'interval' => 900,
			'display'  => 'Every 15 Minutes',
		);
		return $schedules;
	}

	public function test_actionscheduler_slug_reschedule_is_a_noop_and_keeps_other_args() {
		$backend = new AIPS_Cron_Backend_ActionScheduler();
		$hook    = 'aips_matrix_h01';
		$start   = time() + 7200;

		$this->assertTrue( $backend->schedule_recurring( $start, 'hourly', $hook ) );
		$this->assertTrue( $backend->schedule_recurring( $start + 50, 'hourly', $hook, array( 99 ) ) );
		$this->assertTrue( $backend->schedule_recurring( $start + 5000, 'hourly', $hook ) );

		$primary = $this->actions_matching( $backend, $hook, array() );
		$sibling = $this->actions_matching( $backend, $hook, array( 99 ) );
		$this->assertCount( 1, $primary );
		$this->assertCount( 1, $sibling );
		$this->assertSame( $start, (int) $primary[0]['timestamp'] );
		$this->assertSame( '3600', (string) $primary[0]['schedule'] );
		$this->assertSame( $start + 50, (int) $sibling[0]['timestamp'] );
		$this->assertSame( '3600', (string) $sibling[0]['schedule'] );
	}

	public function test_actionscheduler_recurrence_change_replaces_only_matching_args() {
		$backend  = new AIPS_Cron_Backend_ActionScheduler();
		$hook     = 'aips_matrix_h01_change';
		$start    = time() + 8000;
		$daily_at = $start + DAY_IN_SECONDS;

		$this->assertTrue( $backend->schedule_recurring( $start, 'hourly', $hook, array( 1 ) ) );
		$this->assertTrue( $backend->schedule_recurring( $start, 'hourly', $hook, array( 2 ) ) );
		$this->assertTrue( $backend->schedule_recurring( $daily_at, 'daily', $hook, array( 1 ) ) );

		$changed = $this->actions_matching( $backend, $hook, array( 1 ) );
		$sibling = $this->actions_matching( $backend, $hook, array( 2 ) );
		$this->assertCount( 1, $changed );
		$this->assertCount( 1, $sibling );
		$this->assertSame( $daily_at, (int) $changed[0]['timestamp'] );
		$this->assertSame( '86400', (string) $changed[0]['schedule'] );
		$this->assertSame( $start, (int) $sibling[0]['timestamp'] );
		$this->assertSame( '3600', (string) $sibling[0]['schedule'] );
	}

	public function test_sync_recurring_schedules_does_not_reanchor_action_scheduler() {
		update_option( 'aips_notif_digest_enabled', 1 );
		$backend = new AIPS_Cron_Backend_ActionScheduler();
		$manager = new AIPS_Cron_Manager( new AIPS_Cron_Registry(), $backend );
		$manager->sync_recurring_schedules();

		$posts  = 'aips_generate_scheduled_posts';
		$digest = 'aips_notif_digest_cron';
		$this->assertTrue( $backend->schedule_recurring( time() + DAY_IN_SECONDS, 'daily', $posts, array( 'sibling' ) ) );
		$this->assertTrue( $backend->schedule_recurring( time() + DAY_IN_SECONDS, 'daily', $digest, array( 'sibling' ) ) );

		$posts_before  = $this->actions_matching( $backend, $posts, array() );
		$digest_before = $this->actions_matching( $backend, $digest, array() );
		$this->assertCount( 1, $posts_before );
		$this->assertCount( 1, $digest_before );
		$this->assertSame( '3600', (string) $posts_before[0]['schedule'] );
		$this->assertSame( '900', (string) $digest_before[0]['schedule'] );

		$manager->sync_recurring_schedules();

		$posts_after  = $this->actions_matching( $backend, $posts, array() );
		$digest_after = $this->actions_matching( $backend, $digest, array() );
		$this->assertCount( 1, $posts_after );
		$this->assertCount( 1, $digest_after );
		$this->assertSame( (int) $posts_before[0]['timestamp'], (int) $posts_after[0]['timestamp'] );
		$this->assertSame( (int) $digest_before[0]['timestamp'], (int) $digest_after[0]['timestamp'] );
		$this->assertCount( 1, $this->actions_matching( $backend, $posts, array( 'sibling' ) ) );
		$this->assertCount( 1, $this->actions_matching( $backend, $digest, array( 'sibling' ) ) );
	}

	public function test_deactivation_clears_wp_cron_and_action_scheduler() {
		$as   = new AIPS_Cron_Backend_ActionScheduler();
		$tick = AIPS_Job_Registry::DEFAULT_TICK_HOOK;
		$this->assertTrue( $as->schedule_recurring( time() + HOUR_IN_SECONDS, 'hourly', 'aips_generate_scheduled_posts' ) );
		$this->assertTrue( $as->schedule_single( time() + 50, 'aips_matrix_orphan', array( 1 ), AIPS_Cron_Registry::GROUP_INDEXER, false ) );
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'aips_generate_scheduled_posts' );
		wp_schedule_single_event( time() + 800, $tick, array( 'left-on-wp' ) );

		$manager = new AIPS_Cron_Manager(
			new AIPS_Cron_Registry(),
			$this->createMock( AIPS_Cron_Backend_Interface::class )
		);
		$manager->unschedule_all_plugin_crons();

		$this->assertFalse( wp_next_scheduled( 'aips_generate_scheduled_posts' ) );
		$this->assertFalse( wp_next_scheduled( $tick, array( 'left-on-wp' ) ) );
		$this->assertSame( array(), $as->get_scheduled_actions( 'aips_generate_scheduled_posts' ) );
		$this->assertSame( array(), $as->get_scheduled_actions( 'aips_matrix_orphan', AIPS_Cron_Registry::GROUP_INDEXER ) );
	}

	public function test_actionscheduler_unschedule_removes_every_copy_with_the_same_args() {
		$backend = new AIPS_Cron_Backend_ActionScheduler();
		$hook    = 'aips_matrix_m01';
		$args    = array( 9 );
		$first   = time() + 1000;
		$second  = $first + ( 11 * MINUTE_IN_SECONDS );

		$this->assertTrue( $backend->schedule_single( $first, $hook, $args, '', false ) );
		$this->assertTrue( $backend->schedule_single( $second, $hook, $args, '', false ) );
		$this->assertCount( 2, $this->actions_matching( $backend, $hook, $args ) );

		$this->assertTrue( $backend->unschedule( $hook, $args ) );
		$this->assertSame( array(), $this->actions_matching( $backend, $hook, $args ) );
		$this->assertFalse( $backend->has_scheduled( $hook, $args ) );
	}

	public function test_actionscheduler_unschedule_occurrence_honors_timestamp() {
		$backend = new AIPS_Cron_Backend_ActionScheduler();
		$hook    = 'aips_matrix_m01_occ';
		$args    = array( 9 );
		$first   = time() + 2000;
		$second  = $first + ( 11 * MINUTE_IN_SECONDS );

		$this->assertTrue( $backend->schedule_single( $first, $hook, $args, '', false ) );
		$this->assertTrue( $backend->schedule_single( $second, $hook, $args, '', false ) );
		$this->assertTrue( $backend->unschedule_occurrence( $second, $hook, $args ) );

		$left = $this->actions_matching( $backend, $hook, $args );
		$this->assertCount( 1, $left );
		$this->assertSame( $first, (int) $left[0]['timestamp'] );

		$this->assertTrue( $backend->schedule_single( $second, $hook, $args, '', false ) );
		$this->assertTrue( $backend->unschedule_occurrence( $second + 30, $hook, $args ) );
		$this->assertCount( 2, $this->actions_matching( $backend, $hook, $args ) );
	}

	public function test_running_action_next_scheduled_is_not_unix_epoch() {
		if ( ! class_exists( 'AIPS_Fake_Action_Scheduler_Store' ) ) {
			$this->markTestSkipped( 'Action Scheduler is installed; this double only simulates as_next_scheduled_action() returning true.' );
		}

		AIPS_Fake_Action_Scheduler_Store::$next_override = true;
		$backend = new AIPS_Cron_Backend_ActionScheduler();
		$result  = $backend->next_scheduled( 'aips_matrix_l01' );
		AIPS_Fake_Action_Scheduler_Store::$next_override = null;

		$this->assertIsInt( $result );
		$this->assertNotSame( 1, $result );
		$this->assertGreaterThanOrEqual( time() - 5, $result );
		$this->assertLessThanOrEqual( time(), $result );

		$timestamp = time() + 9000;
		$this->assertTrue( $backend->schedule_single( $timestamp, 'aips_matrix_l01', array( 3 ) ) );
		$this->assertSame( $timestamp, $backend->next_scheduled( 'aips_matrix_l01', array( 3 ) ) );
	}

	/**
	 * @param AIPS_Cron_Backend_ActionScheduler $backend Backend.
	 * @param string                            $hook    Hook.
	 * @param array                             $args    Arguments.
	 * @return array<int,array<string,mixed>>
	 */
	private function actions_matching( AIPS_Cron_Backend_ActionScheduler $backend, $hook, array $args ) {
		$matched = array();
		foreach ( $backend->get_scheduled_actions( $hook ) as $action ) {
			$action_args = isset( $action['args'] ) && is_array( $action['args'] ) ? $action['args'] : array();
			if ( $action_args === $args ) {
				$matched[] = $action;
			}
		}
		return $matched;
	}
}

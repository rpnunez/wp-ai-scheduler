<?php
/**
 * Dual-backend contract tests for Action Scheduler vs WP-Cron parity.
 *
 * @package AI_Post_Scheduler
 */

class AIPS_Cron_Backend_Memory implements AIPS_Cron_Backend_Interface {

	/**
	 * @var array<int,array<string,mixed>>
	 */
	private $events = array();

	public function schedule_single( $timestamp, $hook, array $args = array(), $group = '', $unique = true ) {
		if ( $unique && $this->has_scheduled( $hook, $args, $group ) ) {
			return true;
		}
		$this->events[] = array(
			'hook'      => $hook,
			'timestamp' => (int) $timestamp,
			'args'      => $args,
			'group'     => $group,
			'backend'   => 'memory',
			'schedule'  => '',
		);
		return true;
	}

	public function schedule_recurring( $timestamp, $interval, $hook, array $args = array(), $group = '' ) {
		$wanted = (string) $interval;
		foreach ( $this->events as $event ) {
			if ( $event['hook'] === $hook && $event['args'] === $args && (string) $event['schedule'] === $wanted ) {
				return true;
			}
		}
		$this->unschedule( $hook, $args );
		$this->events[] = array(
			'hook'      => $hook,
			'timestamp' => (int) $timestamp,
			'args'      => $args,
			'group'     => $group,
			'backend'   => 'memory',
			'schedule'  => $wanted,
		);
		return true;
	}

	public function next_scheduled( $hook, array $args = array() ) {
		$next = false;
		foreach ( $this->events as $event ) {
			if ( $event['hook'] !== $hook || $event['args'] !== $args ) {
				continue;
			}
			if ( false === $next || $event['timestamp'] < $next ) {
				$next = $event['timestamp'];
			}
		}
		return $next;
	}

	public function has_scheduled( $hook, array $args = array(), $group = '' ) {
		return false !== $this->next_scheduled( $hook, $args );
	}

	public function unschedule( $hook, array $args = array() ) {
		$this->events = array_values(
			array_filter(
				$this->events,
				function ( $event ) use ( $hook, $args ) {
					return ! ( $event['hook'] === $hook && $event['args'] === $args );
				}
			)
		);
		return true;
	}

	public function unschedule_all( $hook, $group = '' ) {
		$this->events = array_values(
			array_filter(
				$this->events,
				function ( $event ) use ( $hook, $group ) {
					$hook_match  = ( '' === $hook || $event['hook'] === $hook );
					$group_match = ( '' === $group || $event['group'] === $group );
					return ! ( $hook_match && $group_match );
				}
			)
		);
		return true;
	}

	public function get_scheduled_actions( $hook = '', $group = '' ) {
		$out = array();
		foreach ( $this->events as $event ) {
			if ( '' !== $hook && $event['hook'] !== $hook ) {
				continue;
			}
			if ( '' !== $group && $event['group'] !== $group ) {
				continue;
			}
			$out[] = $event;
		}
		return $out;
	}

	public function unschedule_occurrence( $timestamp, $hook, array $args = array() ) {
		$removed = false;
		$kept    = array();
		foreach ( $this->events as $event ) {
			if ( ! $removed && $event['hook'] === $hook && $event['args'] === $args && (int) $event['timestamp'] === (int) $timestamp ) {
				$removed = true;
				continue;
			}
			$kept[] = $event;
		}
		$this->events = $kept;
		return true;
	}

	public function get_backend_name() {
		return 'memory';
	}
}

class Test_AIPS_Cron_Backend_Contract extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		AIPS_Cron_Backend_Resolver::reset();
		wp_unschedule_hook( 'aips_contract_hook' );
		wp_unschedule_hook( 'aips_contract_recurring' );
	}

	public function tearDown(): void {
		wp_unschedule_hook( 'aips_contract_hook' );
		wp_unschedule_hook( 'aips_contract_recurring' );
		AIPS_Cron_Backend_Resolver::reset();
		parent::tearDown();
	}

	/**
	 * @return AIPS_Cron_Backend_Interface[]
	 */
	private function backends() {
		$backends = array(
			'wp_cron' => new AIPS_Cron_Backend_WP_Cron(),
			'memory'  => new AIPS_Cron_Backend_Memory(),
		);
		if ( AIPS_Cron_Backend_Resolver::is_action_scheduler_available() ) {
			$backends['action_scheduler'] = new AIPS_Cron_Backend_ActionScheduler();
		}
		return $backends;
	}

	public function test_schedule_next_unschedule_parity_across_backends() {
		$args = array( 'job-1' );
		$ts   = time() + 700;

		foreach ( $this->backends() as $name => $backend ) {
			$this->assertFalse( $backend->has_scheduled( 'aips_contract_hook', $args ), $name );
			$this->assertTrue( $backend->schedule_single( $ts, 'aips_contract_hook', $args, 'aips-indexer' ), $name );
			$this->assertTrue( $backend->has_scheduled( 'aips_contract_hook', $args ), $name );
			$this->assertSame( $ts, $backend->next_scheduled( 'aips_contract_hook', $args ), $name );
			$this->assertTrue( $backend->schedule_single( $ts + 50, 'aips_contract_hook', $args, 'aips-indexer' ), $name );
			$this->assertSame( $ts, $backend->next_scheduled( 'aips_contract_hook', $args ), $name );
			$this->assertTrue( $backend->unschedule( 'aips_contract_hook', $args ), $name );
			$this->assertFalse( $backend->has_scheduled( 'aips_contract_hook', $args ), $name );
		}
	}

	public function test_unique_false_allows_second_event() {
		foreach ( $this->backends() as $name => $backend ) {
			$hook = 'aips_contract_hook';
			$ts1  = time() + 800;
			// WP-Cron treats identical hook+args within 10 minutes as duplicates.
			$ts2  = $ts1 + ( 11 * MINUTE_IN_SECONDS );
			$this->assertTrue( $backend->schedule_single( $ts1, $hook, array(), '', false ), $name );
			$this->assertTrue( $backend->schedule_single( $ts2, $hook, array(), '', false ), $name );
			$actions = $backend->get_scheduled_actions( $hook );
			$this->assertGreaterThanOrEqual( 2, count( $actions ), $name );
			$backend->unschedule_all( $hook );
		}
	}

	public function test_unschedule_clears_all_matching_args() {
		$backend = new AIPS_Cron_Backend_WP_Cron();
		$hook    = 'aips_contract_hook';
		$args    = array( 9 );
		$first   = time() + 100;
		// WP-Cron drops a second identical hook+args event inside a 10-minute window.
		$second  = $first + ( 11 * MINUTE_IN_SECONDS );
		$this->assertTrue( $backend->schedule_single( $first, $hook, $args, '', false ) );
		$this->assertTrue( $backend->schedule_single( $second, $hook, $args, '', false ) );
		$this->assertGreaterThanOrEqual( 2, count( $backend->get_scheduled_actions( $hook ) ) );
		$backend->unschedule( $hook, $args );
		$this->assertFalse( $backend->has_scheduled( $hook, $args ) );
	}

	public function test_cron_manager_does_not_cross_read_calendars() {
		$memory  = new AIPS_Cron_Backend_Memory();
		$manager = new AIPS_Cron_Manager( new AIPS_Cron_Registry(), $memory );
		$hook    = 'aips_generate_scheduled_posts';

		wp_schedule_event( time() + 3600, 'hourly', $hook );
		$this->assertFalse( $manager->next_scheduled( $hook ) );

		$this->assertTrue( $manager->schedule_single( 'aips_contract_hook', time() + 90, array( 1 ) ) );
		$this->assertNotFalse( $manager->next_scheduled( 'aips_contract_hook', array( 1 ) ) );
		$this->assertFalse( wp_next_scheduled( 'aips_contract_hook', array( 1 ) ) );

		wp_unschedule_hook( $hook );
	}

	public function test_interval_to_recurrence_uses_exact_matches() {
		$backend   = new AIPS_Cron_Backend_WP_Cron();
		$reflector = new ReflectionClass( $backend );
		$method    = $reflector->getMethod( 'interval_to_recurrence' );
		$method->setAccessible( true );

		$this->assertSame( 'hourly', $method->invoke( $backend, 3600 ) );
		$this->assertSame( 'daily', $method->invoke( $backend, 86400 ) );
		$this->assertSame( 'hourly', $method->invoke( $backend, 3599 ) );
	}
}

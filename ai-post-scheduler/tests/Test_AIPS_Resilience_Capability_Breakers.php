<?php
/**
 * Tests for per-capability circuit breakers in AIPS_Resilience_Service.
 *
 * Embedding failures (for example OpenAI 429s through AI Engine) must not block
 * text or JSON generation that runs on a healthy provider. See issue #2493.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Resilience_Capability_Breakers extends WP_UnitTestCase {

	/**
	 * Events captured from aips_circuit_breaker_opened / _closed.
	 *
	 * @var array
	 */
	private $events = array();

	public function setUp(): void {
		parent::setUp();
		$this->clear_state();
		$this->events = array();
	}

	public function tearDown(): void {
		$this->clear_state();
		remove_all_actions( 'aips_circuit_breaker_opened' );
		remove_all_actions( 'aips_circuit_breaker_closed' );
		foreach ( array( 'aips_rate_limit_requests', 'aips_rate_limit_period', 'aips_enable_circuit_breaker', 'aips_circuit_breaker_threshold', 'aips_circuit_breaker_timeout', 'aips_enable_retry', 'aips_enable_rate_limiting' ) as $option ) {
			delete_option( $option );
		}
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	private function clear_state() {
		delete_transient( 'aips_circuit_breaker_state' );
		delete_transient( 'aips_circuit_breaker_state_embedding' );
		delete_transient( 'aips_cb_half_open_probe_lock' );
		delete_transient( 'aips_cb_half_open_probe_lock_embedding' );
		delete_transient( 'aips_rate_limiter_requests' );
		delete_transient( 'aips_rate_limiter_requests_embedding' );
	}

	/**
	 * Resilience service with the breaker enabled and retries/rate limiting off.
	 *
	 * @param int $threshold Failure threshold.
	 * @return AIPS_Resilience_Service
	 */
	private function make_service( $threshold = 3 ) {
		update_option( 'aips_enable_circuit_breaker', 1 );
		update_option( 'aips_circuit_breaker_threshold', $threshold );
		update_option( 'aips_circuit_breaker_timeout', 300 );
		update_option( 'aips_enable_retry', 0 );
		update_option( 'aips_enable_rate_limiting', 0 );
		AIPS_Config::get_instance()->flush_option_cache();

		return new AIPS_Resilience_Service();
	}

	private function fail_with( $code ) {
		return function () use ( $code ) {
			return new WP_Error( $code, 'provider error' );
		};
	}

	public function test_request_types_map_to_capabilities() {
		$this->assertSame( 'embedding', AIPS_Resilience_Service::capability_for_request_type( 'embedding' ) );
		$this->assertSame( 'text', AIPS_Resilience_Service::capability_for_request_type( 'text' ) );
		$this->assertSame( 'text', AIPS_Resilience_Service::capability_for_request_type( 'json' ) );
		$this->assertSame( 'text', AIPS_Resilience_Service::capability_for_request_type( 'image' ) );
		$this->assertSame( 'text', AIPS_Resilience_Service::capability_for_request_type( null ) );
	}

	public function test_embedding_insufficient_quota_opens_only_the_embedding_breaker() {
		$service = $this->make_service( 10 );

		$result = $service->execute_safely( $this->fail_with( 'insufficient_quota' ), 'embedding', 'text', array() );
		$this->assertWPError( $result );

		$this->assertSame( 'open', $service->get_circuit_breaker_status( 'embedding' )['state'] );
		$this->assertSame( 'closed', $service->get_circuit_breaker_status( 'text' )['state'] );
		$this->assertTrue( $service->is_blocking( 'embedding' ) );
		$this->assertFalse( $service->is_blocking(), 'Default (text) gate must stay open for scheduling.' );

		$text_result = $service->execute_safely(
			function () {
				return 'generated text';
			},
			'text',
			'prompt',
			array()
		);
		$this->assertSame( 'generated text', $text_result );
	}

	public function test_embedding_429s_reaching_threshold_do_not_block_text() {
		$service = $this->make_service( 2 );

		$service->execute_safely( $this->fail_with( 'rate_limit_exceeded_provider' ), 'embedding', 'a', array() );
		$service->execute_safely( $this->fail_with( 'rate_limit_exceeded_provider' ), 'embedding', 'b', array() );

		$this->assertSame( 'open', $service->get_circuit_breaker_status( 'embedding' )['state'] );

		$blocked = $service->execute_safely(
			function () {
				return array( 0.1, 0.2 );
			},
			'embedding',
			'c',
			array()
		);
		$this->assertWPError( $blocked );
		$this->assertSame( 'circuit_breaker_open', $blocked->get_error_code() );
		$this->assertSame( array( 'capability' => 'embedding' ), $blocked->get_error_data() );

		$this->assertSame(
			'{"ok":true}',
			$service->execute_safely(
				function () {
					return '{"ok":true}';
				},
				'json',
				'prompt',
				array()
			)
		);
	}

	public function test_open_text_breaker_does_not_block_embeddings() {
		$service = $this->make_service( 10 );

		$service->record_failure( 'insufficient_quota' );
		$this->assertTrue( $service->is_blocking( 'text' ) );
		$this->assertFalse( $service->is_blocking( 'embedding' ) );

		$this->assertSame(
			array( 0.5 ),
			$service->execute_safely(
				function () {
					return array( 0.5 );
				},
				'embedding',
				'x',
				array()
			)
		);
	}

	public function test_text_breaker_keeps_legacy_transient_key() {
		$service = $this->make_service( 10 );
		$service->record_failure( 'insufficient_quota' );

		$legacy = get_transient( 'aips_circuit_breaker_state' );
		$this->assertIsArray( $legacy );
		$this->assertSame( 'open', $legacy['state'] );
		$this->assertFalse( get_transient( 'aips_circuit_breaker_state_embedding' ) );
	}

	public function test_opened_and_closed_events_carry_capability_and_distinct_dedupe_keys() {
		add_action(
			'aips_circuit_breaker_opened',
			function ( $payload ) {
				$this->events[] = array( 'opened', $payload );
			}
		);
		add_action(
			'aips_circuit_breaker_closed',
			function ( $payload ) {
				$this->events[] = array( 'closed', $payload );
			}
		);

		$service = $this->make_service( 10 );
		$service->record_failure( 'insufficient_quota', 'embedding' );
		$service->record_failure( 'insufficient_quota', 'text' );

		$this->assertCount( 2, $this->events );
		$this->assertSame( 'embedding', $this->events[0][1]['capability'] );
		$this->assertSame( 'circuit_breaker_opened_embedding', $this->events[0][1]['dedupe_key'] );
		$this->assertSame( 'text', $this->events[1][1]['capability'] );
		$this->assertSame( 'circuit_breaker_opened', $this->events[1][1]['dedupe_key'] );

		// Expire the embedding breaker's open window, then probe successfully.
		set_transient(
			'aips_circuit_breaker_state_embedding',
			array(
				'state'             => 'open',
				'failures'          => 1,
				'last_failure_time' => time() - 301,
			),
			HOUR_IN_SECONDS
		);
		$this->assertTrue( $service->check_circuit_breaker( 'embedding' ) );
		$service->record_success( 'embedding' );

		$closed = end( $this->events );
		$this->assertSame( 'closed', $closed[0] );
		$this->assertSame( 'embedding', $closed[1]['capability'] );
		$this->assertSame( 'circuit_breaker_closed_embedding', $closed[1]['dedupe_key'] );
		$this->assertTrue( $service->is_blocking( 'text' ), 'Closing the embedding breaker must not close the text breaker.' );
	}

	public function test_reset_one_capability_leaves_the_other() {
		$service = $this->make_service( 10 );
		$service->record_failure( 'insufficient_quota', 'text' );
		$service->record_failure( 'insufficient_quota', 'embedding' );

		$service->reset_circuit_breaker( 'embedding' );
		$this->assertSame( 'closed', $service->get_circuit_breaker_status( 'embedding' )['state'] );
		$this->assertSame( 'open', $service->get_circuit_breaker_status( 'text' )['state'] );

		$service->record_failure( 'insufficient_quota', 'embedding' );
		$service->reset_circuit_breaker();
		foreach ( $service->get_all_circuit_breaker_statuses() as $capability => $status ) {
			$this->assertSame( 'closed', $status['state'], "Reset with no capability must close {$capability}." );
		}
	}

	public function test_status_shape_is_backward_compatible() {
		$service = $this->make_service();
		$status  = $service->get_circuit_breaker_status();

		foreach ( array( 'state', 'failures', 'last_failure_time' ) as $key ) {
			$this->assertArrayHasKey( $key, $status );
		}
		$this->assertSame( 'text', $status['capability'] );
		$this->assertSame( array( 'text', 'embedding' ), array_keys( $service->get_all_circuit_breaker_statuses() ) );
	}

	public function test_is_blocking_accepts_null_as_text() {
		$service = $this->make_service( 10 );
		$service->record_failure( 'insufficient_quota' );

		$this->assertTrue( $service->is_blocking( null ) );
		$this->assertFalse( $service->is_blocking( AIPS_Resilience_Service::CAPABILITY_EMBEDDING ) );
	}

	public function test_diagnostics_breaker_keys_do_not_collide_with_queue_health() {
		$provider = new AIPS_System_Diagnostics_Queue_Provider();
		$method   = new ReflectionMethod( $provider, 'check_resilience' );
		$method->setAccessible( true );
		$checks = $method->invoke( $provider );

		$this->assertArrayHasKey( 'circuit_breaker_text', $checks );
		$this->assertArrayHasKey( 'circuit_breaker_embedding', $checks );
		$this->assertArrayNotHasKey( 'circuit_breaker', $checks, 'check_queue_health() already uses this key.' );
	}

	public function test_unknown_capability_falls_back_to_text() {
		$service = $this->make_service( 10 );
		$service->record_failure( 'insufficient_quota', 'bogus' );
		$this->assertTrue( $service->is_blocking( 'text' ) );
		$this->assertFalse( $service->is_blocking( 'embedding' ) );
	}

	public function test_embedding_breaker_close_does_not_schedule_catchup() {
		$handlers = ( new AIPS_Cron_Registry() )->get_dispatch_handlers( 'common' );
		$callback = $handlers['aips_circuit_breaker_closed']['callback'];

		update_option( 'aips_catchup_mode', 'auto' );
		AIPS_Config::get_instance()->flush_option_cache();
		wp_unschedule_hook( 'aips_process_catchup' );

		try {
			call_user_func( $callback, array( 'capability' => 'embedding' ) );
			$this->assertFalse( wp_next_scheduled( 'aips_process_catchup', array( 'circuit_breaker_closed' ) ) );

			call_user_func( $callback, array( 'capability' => 'text' ) );
			$this->assertIsInt( wp_next_scheduled( 'aips_process_catchup', array( 'circuit_breaker_closed' ) ) );
		} finally {
			wp_unschedule_hook( 'aips_process_catchup' );
			delete_option( 'aips_catchup_mode' );
			AIPS_Config::get_instance()->flush_option_cache();
		}
	}
	private function make_rate_limited_service( $max ) {
		$service = $this->make_service( 10 );
		update_option( 'aips_enable_rate_limiting', 1 );
		update_option( 'aips_rate_limit_requests', $max );
		update_option( 'aips_rate_limit_period', 60 );
		AIPS_Config::get_instance()->flush_option_cache();
		return $service;
	}

	public function test_embeddings_have_their_own_rate_limit_window() {
		$service = $this->make_rate_limited_service( 2 );

		$this->assertTrue( $service->check_rate_limit( 'embedding' ) );
		$this->assertTrue( $service->check_rate_limit( 'embedding' ) );
		$this->assertFalse( $service->check_rate_limit( 'embedding' ), 'The embeddings window is full.' );

		$this->assertTrue( $service->check_rate_limit(), 'Text keeps its own budget while embeddings are limited.' );
		$this->assertSame( 2, $service->get_rate_limiter_status( 'embedding' )['current_requests'] );
		$this->assertSame( 1, $service->get_rate_limiter_status()['current_requests'] );
	}

	public function test_execute_safely_counts_embeddings_against_the_embedding_window() {
		$service = $this->make_rate_limited_service( 5 );
		$ok      = function () {
			return array( 0.1 );
		};

		$service->execute_safely( $ok, 'embedding', 'x', array() );

		$this->assertSame( 1, $service->get_rate_limiter_status( 'embedding' )['current_requests'] );
		$this->assertSame( 0, $service->get_rate_limiter_status()['current_requests'] );
	}

	public function test_text_window_keeps_legacy_transient_and_reset_clears_both() {
		$service = $this->make_rate_limited_service( 5 );
		$service->check_rate_limit();
		$service->check_rate_limit( 'embedding' );

		$this->assertIsArray( get_transient( 'aips_rate_limiter_requests' ) );

		$service->reset_rate_limiter( 'embedding' );
		$this->assertFalse( get_transient( 'aips_rate_limiter_requests_embedding' ) );
		$this->assertIsArray( get_transient( 'aips_rate_limiter_requests' ) );

		$service->reset_rate_limiter();
		$this->assertFalse( get_transient( 'aips_rate_limiter_requests' ) );
	}
	public function test_diagnostics_show_both_rate_limit_windows() {
		$this->make_rate_limited_service( 5 );
		$provider = new AIPS_System_Diagnostics_Queue_Provider();
		$method   = new ReflectionMethod( $provider, 'check_resilience' );
		$method->setAccessible( true );
		$checks = $method->invoke( $provider );

		$this->assertArrayHasKey( 'rate_limiter', $checks );
		$this->assertArrayHasKey( 'rate_limiter_embedding', $checks );
	}
}

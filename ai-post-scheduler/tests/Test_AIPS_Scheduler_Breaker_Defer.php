<?php
/**
 * Tests for PR 1: preserving schedule slots when generation is blocked or fails systemically.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Scheduler_Breaker_Defer extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		delete_transient( 'aips_circuit_breaker_state' );
		delete_transient( 'aips_cb_half_open_probe_lock' );
	}

	public function tearDown(): void {
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		delete_transient( 'aips_circuit_breaker_state' );
		delete_transient( 'aips_cb_half_open_probe_lock' );
		parent::tearDown();
	}

	private function make_schedule_row( string $frequency = 'hourly', int $next_run = 0 ): object {
		$next_run = $next_run ?: ( time() - 60 );
		return (object) array(
			'id'                   => 42,
			'schedule_id'          => 42,
			'template_id'          => 11,
			'name'                 => 'Test Template',
			'title'                => 'Test Schedule',
			'frequency'            => $frequency,
			'topic'                => 'PHP Testing',
			'next_run'             => $next_run,
			'last_run'             => 0,
			'last_success_run'     => 0,
			'is_active'            => 1,
			'status'               => 'active',
			'post_quantity'        => 1,
			'article_structure_id' => 0,
			'run_state'            => null,
			'batch_progress'       => null,
			'post_status'          => 'publish',
			'post_type'            => 'post',
			'post_author'          => 1,
			'post_category'        => 0,
			'prompt_template'      => 'Write about {{topic}}',
		);
	}

	private function make_service(
		$repo,
		$template_repo = null,
		$generator = null,
		$result_handler = null,
		$resilience = null,
		$limiter = null
	): AIPS_Schedule_Generation_Service {
		$history_service = $this->createMock( AIPS_History_Service_Interface::class );
		$logger          = $this->createMock( AIPS_Logger_Interface::class );
		$template_repo   = $template_repo ?: $this->createMock( AIPS_Template_Repository::class );
		$generator       = $generator ?: $this->createMock( AIPS_Generator::class );
		$result_handler  = $result_handler ?: new AIPS_Schedule_Result_Handler( $repo, $history_service, null, $logger );

		$runner = $this->getMockBuilder( AIPS_Generation_Execution_Runner::class )
			->setConstructorArgs( array( $history_service, $logger ) )
			->onlyMethods( array( 'run' ) )
			->getMock();
		$runner->method( 'run' )->willReturnCallback(
			function ( callable $callback ) {
				return $callback();
			}
		);

		$service = new AIPS_Schedule_Generation_Service(
			$repo,
			$template_repo,
			$generator,
			$history_service,
			null,
			$logger,
			$runner,
			$result_handler
		);

		if ( $resilience ) {
			$service->set_resilience_service( $resilience );
		}
		if ( $limiter ) {
			$service->set_post_generation_limiter( $limiter );
		}

		return $service;
	}

	public function test_process_due_schedules_does_not_claim_while_breaker_is_blocking() {
		$repo       = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$resilience = $this->createMock( AIPS_Resilience_Service::class );
		$limiter    = $this->createMock( AIPS_Post_Generation_Limiter::class );

		$resilience->expects( $this->once() )->method( 'is_blocking' )->willReturn( true );
		$repo->expects( $this->never() )->method( 'get_due_schedules' );
		$repo->expects( $this->never() )->method( 'claim_due_schedule' );

		$this->make_service( $repo, null, null, null, $resilience, $limiter )->process_due_schedules();
	}

	public function test_process_due_schedules_does_not_claim_when_limiter_at_cap() {
		$repo       = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$resilience = $this->createMock( AIPS_Resilience_Service::class );
		$limiter    = $this->createMock( AIPS_Post_Generation_Limiter::class );

		$resilience->method( 'is_blocking' )->willReturn( false );
		$limiter->method( 'is_enabled' )->willReturn( true );
		$limiter->method( 'get_usage' )->willReturn(
			array(
				'hourly' => array(
					'limit'   => 50,
					'count'   => 50,
					'reached' => true,
				),
			)
		);

		$repo->expects( $this->never() )->method( 'get_due_schedules' );
		$repo->expects( $this->never() )->method( 'claim_due_schedule' );

		$this->make_service( $repo, null, null, null, $resilience, $limiter )->process_due_schedules();
	}

	public function test_process_due_schedules_proceeds_after_breaker_timeout_elapses() {
		$schedule   = $this->make_schedule_row( 'hourly' );
		$repo       = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$resilience = $this->createMock( AIPS_Resilience_Service::class );
		$limiter    = $this->createMock( AIPS_Post_Generation_Limiter::class );
		$generator  = $this->createMock( AIPS_Generator::class );

		$resilience->method( 'is_blocking' )->willReturn( false );
		$limiter->method( 'is_enabled' )->willReturn( false );

		$repo->expects( $this->once() )->method( 'get_due_schedules' )->willReturn( array( $schedule ) );
		$repo->expects( $this->once() )->method( 'claim_due_schedule' )->willReturn( true );
		$generator->expects( $this->once() )->method( 'generate_post' )->willReturn( 999 );

		$this->make_service( $repo, null, $generator, null, $resilience, $limiter )->process_due_schedules();
	}

	public function test_once_schedule_with_systemic_error_stays_active_with_backoff() {
		$repo    = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$history = $this->createMock( AIPS_History_Service_Interface::class );
		$logger  = $this->createMock( AIPS_Logger_Interface::class );
		$handler = new AIPS_Schedule_Result_Handler( $repo, $history, null, $logger );

		$schedule            = $this->make_schedule_row( 'once' );
		$schedule->run_state = wp_json_encode( array( 'systemic_attempts' => 1 ) );

		$updated_payload = null;
		$repo->expects( $this->once() )
			->method( 'update' )
			->with( 42, $this->callback( function ( $data ) use ( &$updated_payload ) {
				$updated_payload = $data;
				return true;
			} ) )
			->willReturn( true );
		$repo->expects( $this->once() )->method( 'update_run_state' )->willReturn( true );
		$repo->expects( $this->never() )->method( 'delete' );

		$error = new WP_Error(
			'aips_generation_missing_required_content',
			'Circuit breaker open',
			array( 'cause_code' => 'circuit_breaker_open' )
		);

		$handler->handle_post_execution_cleanup( $schedule, $error );

		$this->assertIsArray( $updated_payload );
		$this->assertSame( 1, $updated_payload['is_active'], 'once schedule must stay active on systemic error.' );
		$this->assertSame( 'active', $updated_payload['status'] );
		$this->assertGreaterThan( time() + 300, $updated_payload['next_run'], 'once schedule must be deferred with exponential backoff.' );
	}

	public function test_setting_terminated_cron_run_restores_next_run_and_skips_last_success_run() {
		update_option( 'aips_prevent_scheduled_ai_generation', 1 );

		$original_next_run = time() - 120;
		$schedule          = $this->make_schedule_row( 'daily', $original_next_run );
		$repo              = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$resilience        = $this->createMock( AIPS_Resilience_Service::class );
		$limiter           = $this->createMock( AIPS_Post_Generation_Limiter::class );

		$resilience->method( 'is_blocking' )->willReturn( false );
		$limiter->method( 'is_enabled' )->willReturn( false );

		$repo->expects( $this->once() )->method( 'claim_due_schedule' )->willReturn( true );
		$repo->expects( $this->once() )
			->method( 'update' )
			->with( 42, array( 'next_run' => $original_next_run ) )
			->willReturn( true );
		$repo->expects( $this->never() )->method( 'update_last_run' );
		$repo->expects( $this->never() )->method( 'update_last_success_run' );

		$result = $this->make_service( $repo, null, null, null, $resilience, $limiter )
			->execute_schedule_with_lock( $schedule );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'ai_calls_disabled', $result->get_error_code() );
	}

	public function test_run_now_restores_next_run_on_failure() {
		$original_next_run = time() + 86400;
		$schedule          = $this->make_schedule_row( 'weekly', $original_next_run );
		$template          = (object) array(
			'id'                   => 11,
			'name'                 => 'Weekly Template',
			'post_quantity'        => 1,
			'article_structure_id' => 0,
			'prompt_template'      => 'Write',
		);

		$repo          = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$template_repo = $this->createMock( AIPS_Template_Repository::class );
		$generator     = $this->createMock( AIPS_Generator::class );

		$repo->method( 'get_by_id' )->with( 42 )->willReturn( $schedule );
		$template_repo->method( 'get_by_id' )->with( 11 )->willReturn( $template );
		$generator->expects( $this->once() )
			->method( 'generate_post' )
			->willReturn( new WP_Error( 'generation_failed', 'boom' ) );

		$next_run_updates = array();
		$repo->expects( $this->exactly( 2 ) )
			->method( 'update' )
			->willReturnCallback(
				function ( $id, $data ) use ( &$next_run_updates ) {
					if ( isset( $data['next_run'] ) ) {
						$next_run_updates[] = (int) $data['next_run'];
					}
					return true;
				}
			);
		$repo->expects( $this->never() )->method( 'update_last_success_run' );

		$result = $this->make_service( $repo, $template_repo, $generator )
			->process_single_schedule( 42, null, true );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertCount( 2, $next_run_updates );
		$this->assertGreaterThan( $original_next_run, $next_run_updates[0] );
		$this->assertSame( $original_next_run, $next_run_updates[1], 'Run Now failure must restore original next_run.' );
	}

	public function test_job_retry_of_claimed_failed_schedule_does_not_report_success() {
		$schedule            = $this->make_schedule_row( 'hourly', time() + 3600 );
		$schedule->run_state = wp_json_encode( array(
			'status'        => 'failed',
			'error_code'    => 'circuit_breaker_open',
			'error_message' => 'Breaker open',
		) );

		$repo = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$repo->method( 'get_due_schedule_by_id' )->with( 42 )->willReturn( null );
		$repo->method( 'get_by_id' )->with( 42 )->willReturn( $schedule );

		$record = $this->createMock( AIPS_Job_Record::class );
		$record->method( 'get_job_type' )->willReturn( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION );
		$record->method( 'get_payload' )->willReturn( array( 'schedule_id' => 42 ) );

		$context = $this->createMock( AIPS_Job_Context::class );
		$context->method( 'get_record' )->willReturn( $record );

		$slice_result = $this->make_service( $repo )->handle_job_slice( $context );

		$this->assertTrue( $slice_result->is_failed(), 'Retry of an already-claimed failed schedule must not close as success.' );
	}

	public function test_last_success_run_updates_only_on_success() {
		$repo     = $this->createMock( AIPS_Schedule_Repository_Interface::class );
		$history  = $this->createMock( AIPS_History_Service_Interface::class );
		$logger   = $this->createMock( AIPS_Logger_Interface::class );
		$handler  = new AIPS_Schedule_Result_Handler( $repo, $history, null, $logger );
		$schedule = $this->make_schedule_row( 'hourly' );

		$repo->expects( $this->exactly( 2 ) )->method( 'update_last_run' )->willReturn( true );
		$repo->expects( $this->once() )->method( 'update_last_success_run' )->willReturn( true );

		// Failure must update last_run but NOT last_success_run.
		$handler->handle_post_execution_cleanup( $schedule, new WP_Error( 'gen_fail', 'boom' ) );
		// Success must update both.
		$handler->handle_post_execution_cleanup( $schedule, array( 101 ) );
	}
}

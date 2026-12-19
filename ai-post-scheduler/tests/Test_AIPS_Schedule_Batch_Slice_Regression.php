<?php
/**
 * Regression tests for AIPS_Schedule_Generation_Service::do_process_batch_slice().
 *
 * These guard the C-02 defects that were silently dropped once already:
 *  - a failed `once` schedule must NOT be handed a success value to
 *    handle_post_execution_cleanup() (which would delete the schedule), and the
 *    run_state must be marked failed/partial rather than completed;
 *  - when "Prevent AI Generation" is enabled, a queued slice must terminate
 *    early and persist a resumable cursor instead of generating posts.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Schedule_Batch_Slice_Regression extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		delete_option( 'aips_generation_delay_seconds' );
		AIPS_Config::get_instance()->flush_option_cache();
	}

	public function tearDown(): void {
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		delete_option( 'aips_generation_delay_seconds' );
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	private function make_repo() {
		return $this->getMockBuilder( 'AIPS_Schedule_Repository' )
			->onlyMethods( array( 'get_by_id', 'update_run_state', 'update_batch_progress', 'clear_batch_progress' ) )
			->getMock();
	}

	private function make_result_handler() {
		return $this->getMockBuilder( 'AIPS_Schedule_Result_Handler' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_or_create_schedule_history', 'handle_post_execution_cleanup', 'handle_execution_terminated_by_setting' ) )
			->getMock();
	}

	private function make_generator() {
		return $this->getMockBuilder( 'AIPS_Generator' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'generate_post' ) )
			->getMock();
	}

	private function make_template_repo( $template ) {
		$repo = $this->getMockBuilder( 'AIPS_Template_Repository' )
			->onlyMethods( array( 'get_by_id' ) )
			->getMock();
		$repo->method( 'get_by_id' )->willReturn( $template );
		return $repo;
	}

	private function make_type_selector() {
		$sel = $this->getMockBuilder( 'AIPS_Template_Type_Selector' )
			->onlyMethods( array( 'select_structure' ) )
			->getMock();
		$sel->method( 'select_structure' )->willReturn( 0 );
		return $sel;
	}

	private function build_service( $repo, $template_repo, $generator, $result_handler ) {
		return new AIPS_Schedule_Generation_Service(
			$repo,
			$template_repo,
			$generator,
			null,
			$this->make_type_selector(),
			$this->createMock( AIPS_Logger_Interface::class ),
			null,
			$result_handler,
			null
		);
	}

	private function schedule_row( $frequency = 'once' ) {
		return (object) array(
			'id'          => 321,
			'template_id' => 654,
			'topic'       => 'Regression Topic',
			'frequency'   => $frequency,
			'is_active'   => 1,
			'run_state'   => wp_json_encode( array( 'status' => 'batch_queued' ) ),
		);
	}

	private function template_row() {
		return (object) array(
			'id'            => 654,
			'name'          => 'Regression Template',
			'post_quantity' => 3,
			'is_active'     => 1,
		);
	}

	/**
	 * A WP_Error from the generator must flow to handle_post_execution_cleanup()
	 * as a WP_Error (never a hardcoded success), so a failed `once` schedule is
	 * not deleted, and the run_state is marked failed rather than completed.
	 */
	public function test_generator_error_does_not_delete_a_once_schedule() {
		$repo           = $this->make_repo();
		$result_handler = $this->make_result_handler();
		$generator      = $this->make_generator();

		$repo->method( 'get_by_id' )->willReturn( $this->schedule_row( 'once' ) );

		$run_states = array();
		$repo->method( 'update_run_state' )->willReturnCallback(
			function ( $id, $state ) use ( &$run_states ) {
				$run_states[] = $state;
				return true;
			}
		);

		$result_handler->method( 'get_or_create_schedule_history' )->willReturn( null );

		$generator->expects( $this->once() )
			->method( 'generate_post' )
			->willReturn( new WP_Error( 'gen_fail', 'boom' ) );

		$cleanup_results = array();
		$result_handler->expects( $this->once() )
			->method( 'handle_post_execution_cleanup' )
			->willReturnCallback(
				function ( $schedule_obj, $result ) use ( &$cleanup_results ) {
					$cleanup_results[] = $result;
					return null;
				}
			);

		$result_handler->expects( $this->never() )->method( 'handle_execution_terminated_by_setting' );

		$this->build_service( $repo, $this->make_template_repo( $this->template_row() ), $generator, $result_handler )
			->process_batch_slice( 321, 0, 3, 3 );

		$this->assertCount( 1, $cleanup_results );
		$this->assertInstanceOf( 'WP_Error', $cleanup_results[0], 'Failed once-schedule must receive a WP_Error, not a success value.' );

		$last_state = end( $run_states );
		$this->assertSame( 'failed', $last_state['status'], 'run_state must be marked failed when the first post errors.' );
	}

	/**
	 * With "Prevent AI Generation" enabled, the slice must terminate early via
	 * handle_execution_terminated_by_setting() with a resumable cursor, and must
	 * not call the generator at all.
	 */
	public function test_prevent_ai_generation_terminates_with_resumable_cursor() {
		update_option( 'aips_prevent_scheduled_ai_generation', 1 );
		AIPS_Config::get_instance()->flush_option_cache();

		$repo           = $this->make_repo();
		$result_handler = $this->make_result_handler();
		$generator      = $this->make_generator();

		$repo->method( 'get_by_id' )->willReturn( $this->schedule_row( 'daily' ) );
		$repo->method( 'update_run_state' )->willReturn( true );
		$result_handler->method( 'get_or_create_schedule_history' )->willReturn( null );

		$generator->expects( $this->never() )->method( 'generate_post' );

		$captured = array();
		$result_handler->expects( $this->once() )
			->method( 'handle_execution_terminated_by_setting' )
			->willReturnCallback(
				function ( $schedule_obj, $history, $is_manual, $label, $options = array() ) use ( &$captured ) {
					$captured = $options;
					return null;
				}
			);

		$this->build_service( $repo, $this->make_template_repo( $this->template_row() ), $generator, $result_handler )
			->process_batch_slice( 321, 0, 3, 3 );

		$this->assertArrayHasKey( 'run_state', $captured );
		$this->assertTrue( ! empty( $captured['run_state']['resumable'] ), 'Terminated slice must be marked resumable.' );
		$this->assertSame( 0, (int) $captured['run_state']['resume_index'], 'Resume index must equal the slice start index.' );
	}

	/**
	 * Subsequent batch slices must merge prior slices' post_ids in both
	 * update_batch_progress() and aips_schedule_execution_completed ([M-03]).
	 */
	public function test_batch_slice_merges_prior_post_ids_across_slices_and_completion_hook() {
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		AIPS_Config::get_instance()->flush_option_cache();

		$repo           = $this->make_repo();
		$result_handler = $this->make_result_handler();
		$generator      = $this->make_generator();

		$row                 = $this->schedule_row( 'daily' );
		$row->batch_progress = wp_json_encode( array(
			'completed'  => 2,
			'total'      => 3,
			'last_index' => 1,
			'post_ids'   => array( 101, 102 ),
		) );

		$repo->method( 'get_by_id' )->willReturn( $row );
		$repo->method( 'update_run_state' )->willReturn( true );
		$repo->method( 'clear_batch_progress' )->willReturn( true );
		$result_handler->method( 'get_or_create_schedule_history' )->willReturn( null );
		$result_handler->method( 'handle_post_execution_cleanup' )->willReturn( null );

		$generator->expects( $this->once() )
			->method( 'generate_post' )
			->willReturn( 103 );

		$progress_post_ids = array();
		$repo->expects( $this->once() )
			->method( 'update_batch_progress' )
			->willReturnCallback(
				function ( $id, $completed, $total, $last_index, $post_ids ) use ( &$progress_post_ids ) {
					$progress_post_ids = $post_ids;
					return true;
				}
			);

		$completed_hook_ids = array();
		$listener           = function ( $schedule_id, $post_ids ) use ( &$completed_hook_ids ) {
			$completed_hook_ids = $post_ids;
		};
		add_action( 'aips_schedule_execution_completed', $listener, 10, 2 );

		try {
			$this->build_service( $repo, $this->make_template_repo( $this->template_row() ), $generator, $result_handler )
				->process_batch_slice( 321, 2, 1, 3 );
		} finally {
			remove_action( 'aips_schedule_execution_completed', $listener, 10 );
		}

		$this->assertSame( array( 101, 102, 103 ), $progress_post_ids );
		$this->assertSame( array( 101, 102, 103 ), $completed_hook_ids );
	}

	/**
	 * When a batch slice records generation errors, handle_job_slice() must
	 * return AIPS_Job_Slice_Result::failure() rather than success().
	 */
	public function test_handle_job_slice_reports_failure_when_batch_slice_errors() {
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		AIPS_Config::get_instance()->flush_option_cache();

		$repo           = $this->make_repo();
		$result_handler = $this->make_result_handler();
		$generator      = $this->make_generator();

		$repo->method( 'get_by_id' )->willReturn( $this->schedule_row( 'daily' ) );
		$repo->method( 'update_run_state' )->willReturn( true );
		$result_handler->method( 'get_or_create_schedule_history' )->willReturn( null );
		$result_handler->method( 'handle_post_execution_cleanup' )->willReturn( null );

		$generator->expects( $this->once() )
			->method( 'generate_post' )
			->willReturn( new WP_Error( 'rate_limit_exceeded', '429 Too Many Requests' ) );

		$record = $this->createMock( AIPS_Job_Record::class );
		$record->method( 'get_job_type' )->willReturn( 'schedule_batch_slice' );
		$record->method( 'get_payload' )->willReturn( array(
			'schedule_id'    => 321,
			'start_index'    => 0,
			'batch_size'     => 2,
			'total_quantity' => 4,
			'correlation_id' => 'test-corr-id',
		) );

		$context = $this->createMock( AIPS_Job_Context::class );
		$context->method( 'get_record' )->willReturn( $record );

		$slice_result = $this->build_service( $repo, $this->make_template_repo( $this->template_row() ), $generator, $result_handler )
			->handle_job_slice( $context );

		$this->assertTrue( $slice_result->is_failed(), 'Failed batch slice must return a failed job slice result.' );
	}

	public function test_large_batch_once_schedule_preserves_systemic_attempts_and_deactivates_at_max() {
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		AIPS_Config::get_instance()->flush_option_cache();

		$repo            = $this->getMockBuilder( 'AIPS_Schedule_Repository' )
			->onlyMethods( array( 'get_by_id', 'update', 'update_run_state', 'update_batch_progress', 'clear_batch_progress', 'delete', 'update_last_run', 'update_last_success_run' ) )
			->getMock();
		$history_service = $this->createMock( AIPS_History_Service_Interface::class );
		$logger          = $this->createMock( AIPS_Logger_Interface::class );
		$result_handler  = new AIPS_Schedule_Result_Handler( $repo, $history_service, null, $logger );
		$generator       = $this->make_generator();

		$row            = $this->schedule_row( 'once' );
		$row->run_state = wp_json_encode( array(
			'status'            => 'deferred',
			'systemic_attempts' => 4,
		) );

		// Simulate dispatch_large_batch() queueing a retry, then Slice 0 failing systemically on attempt 5.
		$persisted_states = array();
		$repo->method( 'update_run_state' )->willReturnCallback(
			function ( $id, $state ) use ( &$persisted_states, $row ) {
				$persisted_states[] = $state;
				$row->run_state     = wp_json_encode( $state );
				return true;
			}
		);
		$repo->method( 'get_by_id' )->willReturnCallback(
			function () use ( $row ) {
				return $row;
			}
		);

		$batch_service = $this->getMockBuilder( AIPS_Batch_Queue_Service::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'needs_batch_queue', 'dispatch', 'has_pending_slices' ) )
			->getMock();
		$batch_service->method( 'needs_batch_queue' )->willReturn( true );
		$batch_service->method( 'dispatch' )->willReturn( array( 'num_batches' => 2, 'window_seconds' => 60 ) );

		$service = $this->build_service( $repo, $this->make_template_repo( $this->template_row() ), $generator, $result_handler );
		$service->set_batch_queue_service( $batch_service );

		$dispatch_method = new ReflectionMethod( AIPS_Schedule_Generation_Service::class, 'dispatch_large_batch' );
		$dispatch_method->setAccessible( true );
		$dispatch_schedule              = clone $row;
		$dispatch_schedule->schedule_id = $row->id;
		$dispatch_schedule->name        = 'Regression Template';
		$dispatch_method->invoke( $service, $dispatch_schedule, $batch_service, 6, false, null );

		$this->assertSame( 'batch_queued', $persisted_states[0]['status'] );
		$this->assertSame( 4, $persisted_states[0]['systemic_attempts'], 'dispatch_large_batch() must preserve systemic_attempts.' );

		$generator->expects( $this->once() )
			->method( 'generate_post' )
			->willReturn( new WP_Error( 'circuit_breaker_open', 'Breaker open' ) );

		$deactivated = null;
		$repo->expects( $this->once() )
			->method( 'update' )
			->with( 321, $this->callback( function ( $data ) use ( &$deactivated ) {
				$deactivated = $data;
				return true;
			} ) )
			->willReturn( true );

		$slice_result = $service->process_batch_slice( 321, 0, 3, 6 );

		$this->assertInstanceOf( 'WP_Error', $slice_result );
		$this->assertSame( 4, $persisted_states[1]['systemic_attempts'], 'batch_processing run_state must preserve systemic_attempts.' );
		$this->assertSame( 4, $persisted_states[2]['systemic_attempts'], 'failed run_state must preserve systemic_attempts.' );
		$this->assertIsArray( $deactivated );
		$this->assertSame( 0, $deactivated['is_active'], 'once schedule must deactivate after reaching max systemic_attempts.' );
		$this->assertSame( 'failed', $deactivated['status'] );
	}

	public function test_deferred_batch_slice_is_skipped_and_reports_failure() {
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		AIPS_Config::get_instance()->flush_option_cache();

		$repo           = $this->make_repo();
		$result_handler = $this->make_result_handler();
		$generator      = $this->make_generator();

		$row            = $this->schedule_row( 'once' );
		$row->run_state = wp_json_encode( array(
			'status'            => 'deferred',
			'error_code'        => 'circuit_breaker_open',
			'error_message'     => 'Circuit breaker open',
			'systemic_attempts' => 1,
		) );

		$repo->method( 'get_by_id' )->willReturn( $row );
		$repo->expects( $this->never() )->method( 'update_run_state' );
		$generator->expects( $this->never() )->method( 'generate_post' );

		$record = $this->createMock( AIPS_Job_Record::class );
		$record->method( 'get_job_type' )->willReturn( 'schedule_batch_slice' );
		$record->method( 'get_payload' )->willReturn( array(
			'schedule_id'    => 321,
			'start_index'    => 3,
			'batch_size'     => 3,
			'total_quantity' => 6,
		) );

		$context = $this->createMock( AIPS_Job_Context::class );
		$context->method( 'get_record' )->willReturn( $record );

		$slice_result = $this->build_service( $repo, $this->make_template_repo( $this->template_row() ), $generator, $result_handler )
			->handle_job_slice( $context );

		$this->assertTrue( $slice_result->is_failed(), 'Queued slice of a deferred batch must skip without generating and report failure.' );
	}

	public function test_mid_slice_ai_calls_disabled_returns_terminated_job_slice_result() {
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		AIPS_Config::get_instance()->flush_option_cache();

		$repo           = $this->make_repo();
		$result_handler = $this->make_result_handler();
		$generator      = $this->make_generator();

		$repo->method( 'get_by_id' )->willReturn( $this->schedule_row( 'daily' ) );
		$repo->method( 'update_run_state' )->willReturn( true );
		$repo->method( 'update_batch_progress' )->willReturn( true );
		$result_handler->method( 'get_or_create_schedule_history' )->willReturn( null );

		// Post 0 succeeds, then global AI prevention turns on before Post 1.
		$generator->expects( $this->once() )
			->method( 'generate_post' )
			->willReturnCallback(
				function () {
					update_option( 'aips_prevent_scheduled_ai_generation', 1 );
					AIPS_Config::get_instance()->flush_option_cache();
					return 901;
				}
			);

		$result_handler->expects( $this->once() )
			->method( 'handle_execution_terminated_by_setting' )
			->willReturn( new WP_Error( 'ai_calls_disabled', 'Terminated' ) );

		$record = $this->createMock( AIPS_Job_Record::class );
		$record->method( 'get_job_type' )->willReturn( 'schedule_batch_slice' );
		$record->method( 'get_payload' )->willReturn( array(
			'schedule_id'    => 321,
			'start_index'    => 0,
			'batch_size'     => 3,
			'total_quantity' => 6,
		) );

		$context = $this->createMock( AIPS_Job_Context::class );
		$context->method( 'get_record' )->willReturn( $record );

		try {
			$slice_result = $this->build_service( $repo, $this->make_template_repo( $this->template_row() ), $generator, $result_handler )
				->handle_job_slice( $context );

			$this->assertFalse( $slice_result->is_failed(), 'Mid-slice termination must not be treated as failure.' );
			$this->assertSame( 1, $slice_result->get_processed_count(), 'Mid-slice termination must report actual completed post count.' );
			$data = $slice_result->get_result_data();
			$this->assertTrue( ! empty( $data['terminated'] ), 'Mid-slice termination must set terminated => true.' );
		} finally {
			delete_option( 'aips_prevent_scheduled_ai_generation' );
			AIPS_Config::get_instance()->flush_option_cache();
		}
	}

	public function test_handle_job_slice_reports_actual_count_on_partial_slice_and_zero_on_skipped_slice() {
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		AIPS_Config::get_instance()->flush_option_cache();

		$repo           = $this->make_repo();
		$result_handler = $this->make_result_handler();
		$generator      = $this->make_generator();

		$repo->method( 'get_by_id' )->willReturn( $this->schedule_row( 'daily' ) );
		$repo->method( 'update_run_state' )->willReturn( true );
		$repo->method( 'update_batch_progress' )->willReturn( true );
		$repo->method( 'clear_batch_progress' )->willReturn( true );
		$result_handler->method( 'get_or_create_schedule_history' )->willReturn( null );
		$result_handler->method( 'handle_post_execution_cleanup' )->willReturn( null );

		// Final partial slice: batch_size is 2, start_index is 2, total_quantity is 3 -> only 1 post generated.
		$generator->expects( $this->once() )->method( 'generate_post' )->willReturn( 777 );

		$record = $this->createMock( AIPS_Job_Record::class );
		$record->method( 'get_job_type' )->willReturn( 'schedule_batch_slice' );
		$record->method( 'get_payload' )->willReturn( array(
			'schedule_id'    => 321,
			'start_index'    => 2,
			'batch_size'     => 2,
			'total_quantity' => 3,
		) );

		$context = $this->createMock( AIPS_Job_Context::class );
		$context->method( 'get_record' )->willReturn( $record );

		$partial_result = $this->build_service( $repo, $this->make_template_repo( $this->template_row() ), $generator, $result_handler )
			->handle_job_slice( $context );

		$this->assertFalse( $partial_result->is_failed() );
		$this->assertSame( 1, $partial_result->get_processed_count(), 'Partial final slice must report actual generated count, not batch_size.' );

		// Now test skipped slice (inactive schedule returning null).
		$inactive_row            = $this->schedule_row( 'daily' );
		$inactive_row->is_active = 0;
		$repo_inactive           = $this->make_repo();
		$repo_inactive->method( 'get_by_id' )->willReturn( $inactive_row );

		$skipped_result = $this->build_service( $repo_inactive, $this->make_template_repo( $this->template_row() ), $this->make_generator(), $result_handler )
			->handle_job_slice( $context );

		$this->assertFalse( $skipped_result->is_failed() );
		$this->assertSame( 0, $skipped_result->get_processed_count(), 'Skipped inactive slice must report 0 processed.' );
		$this->assertTrue( ! empty( $skipped_result->get_result_data()['already_handled'] ) );
	}

	public function test_large_batch_slice_preserves_slot_time_and_sets_schedule_slot_meta() {
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		update_option( 'aips_generation_delay_seconds', 0 );
		AIPS_Config::get_instance()->flush_option_cache();
		AIPS_DB_Manager::install_tables();

		$slot_time = strtotime( '2026-12-06 16:00:00 UTC' );
		$generator = $this->make_generator();
		$missed    = new AIPS_Schedule_Missed_Runs_Repository();

		$row            = $this->schedule_row( 'hourly' );
		$row->run_state = wp_json_encode( array(
			'status'        => 'batch_queued',
			'slot_time'     => $slot_time,
			'dispatched_at' => $slot_time + 30,
		) );

		$persisted_states = array();
		$captured_slots   = array();
		$generator->expects( $this->exactly( 2 ) )
			->method( 'generate_post' )
			->willReturnCallback(
				function ( $context ) use ( &$captured_slots ) {
					$trigger = $context->get_trigger_context();
					$captured_slots[] = isset( $trigger['schedule_slot'] ) ? $trigger['schedule_slot'] : '';
					if ( count( $captured_slots ) === 1 ) {
						return 801;
					}
					return new WP_Error( 'gen_fail', 'post 4 failed' );
				}
			);

		$real_repo_mock = $this->getMockBuilder( 'AIPS_Schedule_Repository' )
			->onlyMethods( array( 'get_by_id', 'update', 'update_run_state', 'update_batch_progress', 'clear_batch_progress', 'update_last_run', 'update_last_success_run' ) )
			->getMock();
		$real_repo_mock->method( 'get_by_id' )->willReturn( $row );
		$real_repo_mock->method( 'update_batch_progress' )->willReturn( true );
		$real_repo_mock->method( 'update_run_state' )->willReturnCallback(
			function ( $id, $state ) use ( &$persisted_states ) {
				$persisted_states[] = $state;
				return true;
			}
		);
		$real_repo_mock->expects( $this->once() )->method( 'update_last_run' );

		$result_handler = new AIPS_Schedule_Result_Handler(
			$real_repo_mock,
			$this->createMock( AIPS_History_Service_Interface::class ),
			null,
			$this->createMock( AIPS_Logger_Interface::class )
		);

		$service = $this->build_service( $real_repo_mock, $this->make_template_repo( $this->template_row() ), $generator, $result_handler );
		$service->set_missed_runs_repository( $missed );

		$res = $service->process_batch_slice( 321, 2, 2, 5 );
		$this->assertWPError( $res );

		$this->assertSame(
			array(
				sprintf( '321:%d:2', $slot_time ),
				sprintf( '321:%d:3', $slot_time ),
			),
			$captured_slots,
			'Large batch slice must set indexed schedule_slot per post.'
		);

		foreach ( $persisted_states as $state ) {
			$this->assertSame( $slot_time, $state['slot_time'], 'Every run_state write in do_process_batch_slice must preserve slot_time.' );
		}

		$pending = $missed->get_pending_for_schedule( 321 );
		$this->assertCount( 1, $pending, 'Must record exactly one missed slot without duplicate failed_run row.' );
		$this->assertSame( 'failed_batch_slice', $pending[0]->reason );
		$this->assertSame( $slot_time, (int) $pending[0]->slot_time );
		$this->assertSame( 2, (int) $pending[0]->remaining_quantity );

		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}aips_schedule_missed_runs" );
		delete_option( 'aips_generation_delay_seconds' );
		AIPS_Config::get_instance()->flush_option_cache();
	}

	/**
	 * A large campaign_rotate run moves the schedule's template cursor on only
	 * when its last slice finishes, not when the run is dispatched.
	 */
	public function test_final_campaign_rotate_slice_advances_the_template_cursor() {
		$repo = $this->getMockBuilder( 'AIPS_Schedule_Repository' )
			->onlyMethods( array( 'get_by_id', 'update_run_state', 'update_batch_progress', 'clear_batch_progress', 'update' ) )
			->getMock();
		$result_handler = $this->make_result_handler();
		$generator      = $this->make_generator();

		$plan = array(
			'mode'         => 'campaign_rotate',
			'campaign_id'  => 77,
			'template_ids' => array( 654 ),
			'per_template' => 2,
			'total'        => 2,
			'next_cursor'  => 2,
		);

		$row            = $this->schedule_row( 'daily' );
		$row->run_state = wp_json_encode( array( 'status' => 'batch_queued', 'campaign_plan' => $plan ) );

		$repo->method( 'get_by_id' )->willReturn( $row );
		$repo->method( 'update_run_state' )->willReturn( true );
		$repo->method( 'update_batch_progress' )->willReturn( true );
		$repo->method( 'clear_batch_progress' )->willReturn( true );
		$result_handler->method( 'get_or_create_schedule_history' )->willReturn( null );
		$result_handler->method( 'handle_post_execution_cleanup' )->willReturn( null );
		$generator->method( 'generate_post' )->willReturnOnConsecutiveCalls( 201, 202 );

		$cursor_updates = array();
		$repo->method( 'update' )->willReturnCallback(
			function ( $id, $data ) use ( &$cursor_updates ) {
				if ( array_key_exists( 'campaign_template_cursor', $data ) ) {
					$cursor_updates[] = array( $id, $data['campaign_template_cursor'] );
				}
				return true;
			}
		);

		$campaigns = $this->getMockBuilder( 'AIPS_Campaigns_Repository' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_templates_by_campaign' ) )
			->getMock();
		$campaigns->method( 'get_templates_by_campaign' )->willReturn( array( $this->template_row() ) );

		$service = $this->build_service( $repo, $this->make_template_repo( $this->template_row() ), $generator, $result_handler );
		$service->set_campaign_plan( new AIPS_Campaign_Schedule_Plan( $campaigns ) );

		$first = $service->process_batch_slice( 321, 0, 1, 2 );
		$this->assertNotWPError( $first );
		$this->assertSame( array(), $cursor_updates, 'The cursor must not move before the last slice finishes.' );

		$last = $service->process_batch_slice( 321, 1, 1, 2 );
		$this->assertNotWPError( $last );
		$this->assertSame( array( array( 321, 2 ) ), $cursor_updates );
	}
}

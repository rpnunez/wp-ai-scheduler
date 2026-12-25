<?php
/**
 * Jobs whose worker or cron event was lost are restarted or failed, and
 * scheduled runs report what really happened.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Job_Recovery extends WP_UnitTestCase {

	/** @var AIPS_Job_Repository */
	private $jobs;

	/** @var AIPS_Job_Manager */
	private $manager;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		AIPS_Config::get_instance()->flush_option_cache();
		$this->jobs    = new AIPS_Job_Repository();
		$this->manager = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->jobs, new AIPS_Cron_Manager() );
	}

	private function add_job( array $fields ): string {
		$id = wp_generate_uuid4();
		$this->jobs->insert( array_merge( array(
			'job_id'      => $id,
			'job_type'    => AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS,
			'max_retries' => 3,
		), $fields ) );
		return $id;
	}

	private function next_tick( string $job_id ) {
		return wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
	}

	public function test_dead_worker_is_restarted_then_failed() {
		$old = time() - HOUR_IN_SECONDS;
		$id  = $this->add_job( array( 'status' => 'running', 'last_tick_at' => $old, 'updated_at' => $old ) );

		$this->assertSame( 1, $this->manager->recover_stalled_jobs() );
		$this->assertSame( 'pending', $this->manager->get_status( $id ) );
		$this->assertSame( 1, $this->manager->get_job( $id )->get_attempts() );
		$this->assertNotFalse( $this->next_tick( $id ) );

		$last = $this->add_job( array( 'status' => 'running', 'attempts' => 2, 'last_tick_at' => $old, 'updated_at' => $old ) );
		$this->manager->recover_stalled_jobs();
		$this->assertSame( 'failed', $this->manager->get_status( $last ) );
	}

	public function test_only_jobs_without_a_tick_are_touched() {
		$old    = time() - HOUR_IN_SECONDS;
		$lost   = $this->add_job( array( 'next_run_at' => $old ) );
		$late   = $this->add_job( array( 'next_run_at' => $old ) );
		$paused = $this->add_job( array( 'status' => 'paused', 'next_run_at' => $old ) );
		$alive  = $this->add_job( array( 'status' => 'running', 'last_tick_at' => time() ) );
		wp_schedule_single_event( $old, AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $late ) );

		$this->assertSame( 1, $this->manager->recover_stalled_jobs() );
		$this->assertNotFalse( $this->next_tick( $lost ) );
		$this->assertSame( 0, $this->manager->get_job( $lost )->get_attempts() );
		$this->assertSame( 'paused', $this->manager->get_status( $paused ) );
		$this->assertSame( 'running', $this->manager->get_status( $alive ) );
	}

	public function test_dispatch_reports_a_job_it_could_not_save() {
		$repository = $this->createMock( AIPS_Job_Repository::class );
		$repository->method( 'insert' )->willReturn( false );
		$manager = new AIPS_Job_Manager( new AIPS_Job_Registry(), $repository, new AIPS_Cron_Manager() );

		$this->expectException( RuntimeException::class );
		$manager->dispatch( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS );
	}

	public function test_provider_outage_is_systemic_for_schedules() {
		$handler = new AIPS_Schedule_Result_Handler(
			$this->createMock( AIPS_Schedule_Repository_Interface::class ),
			$this->createMock( AIPS_History_Service_Interface::class ),
			$this->createMock( AIPS_History_Repository_Interface::class ),
			$this->createMock( AIPS_Logger_Interface::class )
		);
		$method  = new ReflectionMethod( $handler, 'is_systemic_error' );
		$method->setAccessible( true );

		foreach ( array( 'overloaded_error', 'http_request_failed', 'aips_generation_reservation_busy' ) as $code ) {
			$this->assertTrue( $method->invoke( $handler, new WP_Error( $code, 'x' ) ), $code );
		}
		$this->assertTrue( $method->invoke( $handler, new WP_Error( 'generation_failed', 'HTTP 503 Service Unavailable' ) ) );
		$this->assertFalse( $method->invoke( $handler, new WP_Error( 'generation_failed', 'Title was empty' ) ) );
	}

	private function create_schedule( array $fields = array() ): int {
		$template_id = (int) ( new AIPS_Template_Repository() )->create( array(
			'name'            => 'Recovery template',
			'prompt_template' => 'Prompt',
			'post_quantity'   => 1,
			'post_status'     => 'draft',
			'is_active'       => 1,
		) );
		return (int) ( new AIPS_Schedule_Repository() )->create( array_merge( array(
			'template_id' => $template_id,
			'frequency'   => 'daily',
			'next_run'    => time() - 60,
			'is_active'   => 1,
		), $fields ) );
	}

	public function test_exception_in_a_scheduled_run_is_a_failure() {
		$id        = $this->create_schedule();
		$generator = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willThrowException( new RuntimeException( 'Boom' ) );
		$repository = new AIPS_Schedule_Repository();
		$service    = new AIPS_Schedule_Generation_Service( $repository );
		$service->set_generator( $generator );

		$context = new AIPS_Job_Context(
			new AIPS_Job_Record( array(
				'job_id'       => 'x',
				'job_type'     => AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION,
				'payload_json' => wp_json_encode( array( 'schedule_id' => $id ) ),
			) ),
			new AIPS_Logger()
		);

		$this->assertTrue( $service->handle_job_slice( $context )->is_failed() );
		$state = json_decode( $repository->get_by_id( $id )->run_state, true );
		$this->assertSame( 'failed', $state['status'] );
		$this->assertSame( 'Boom', $state['error_message'] );

		// The slot is claimed, so the same job run again must not claim success.
		$this->assertTrue( $service->handle_job_slice( $context )->is_failed() );
	}

	public function test_run_state_keeps_quotes_and_backslashes() {
		$repository = new AIPS_Schedule_Repository();
		$id         = $this->create_schedule();
		$message    = 'Provider said "no" in C:\\temp';
		$repository->update_run_state( $id, array( 'status' => 'failed', 'error_message' => $message ) );

		$state = json_decode( $repository->get_by_id( $id )->run_state, true );
		$this->assertSame( $message, $state['error_message'] );
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public function provide_reactivation_paths(): array {
		return array( 'one schedule' => array( false ), 'bulk' => array( true ) );
	}

	private function activate( int $id, bool $bulk ): object {
		$repository = new AIPS_Schedule_Repository();
		$bulk ? $repository->set_active_bulk( array( $id ), 1 ) : $repository->set_active( $id, 1 );
		return $repository->get_by_id( $id );
	}

	/**
	 * @dataProvider provide_reactivation_paths
	 */
	public function test_reactivated_schedule_keeps_its_weekday_and_time( bool $bulk ) {
		// Last due 10 days and 6 hours ago, so the next slot is 3 days and 18 hours away.
		$slot = time() - 10 * DAY_IN_SECONDS - 6 * HOUR_IN_SECONDS;
		$row  = $this->activate( $this->create_schedule( array( 'is_active' => 0, 'frequency' => 'weekly', 'next_run' => $slot ) ), $bulk );

		$this->assertSame( $slot + 2 * WEEK_IN_SECONDS, (int) $row->next_run );
	}

	/**
	 * @dataProvider provide_reactivation_paths
	 */
	public function test_reactivated_schedule_skips_blackout_dates( bool $bulk ) {
		$slot = time() - 10 * DAY_IN_SECONDS - 6 * HOUR_IN_SECONDS;
		$row  = $this->activate( $this->create_schedule( array(
			'is_active'      => 0,
			'frequency'      => 'weekly',
			'next_run'       => $slot,
			'blackout_dates' => wp_date( 'Y-m-d', $slot + 2 * WEEK_IN_SECONDS ),
		) ), $bulk );

		$this->assertSame( $slot + 3 * WEEK_IN_SECONDS, (int) $row->next_run );
	}

	/**
	 * @dataProvider provide_reactivation_paths
	 */
	public function test_reactivating_leaves_future_one_time_and_active_runs_alone( bool $bulk ) {
		$past   = time() - HOUR_IN_SECONDS;
		$future = time() + DAY_IN_SECONDS;
		$cases  = array(
			array( 'is_active' => 0, 'frequency' => 'weekly', 'next_run' => $future ),
			array( 'is_active' => 0, 'frequency' => 'once', 'next_run' => $past ),
			array( 'is_active' => 1, 'frequency' => 'weekly', 'next_run' => $past ),
		);
		foreach ( $cases as $case ) {
			$row = $this->activate( $this->create_schedule( $case ), $bulk );
			$this->assertSame( $case['next_run'], (int) $row->next_run );
		}
	}

	/**
	 * @dataProvider provide_reactivation_paths
	 */
	public function test_only_a_paused_schedule_loses_its_run_state( bool $bulk ) {
		$repository = new AIPS_Schedule_Repository();
		foreach ( array( 0, 1 ) as $was_active ) {
			$id = $this->create_schedule( array( 'is_active' => $was_active ) );
			$repository->update_run_state( $id, array( 'status' => 'batch_processing' ) );
			$this->assertSame( 0 === $was_active, empty( $this->activate( $id, $bulk )->run_state ) );
		}
	}

	public function test_reactivating_a_failed_schedule_clears_its_status() {
		$repository = new AIPS_Schedule_Repository();
		$first      = $this->create_schedule( array( 'is_active' => 0, 'status' => 'failed' ) );
		$second     = $this->create_schedule( array( 'is_active' => 0, 'status' => 'failed' ) );
		$repository->set_active( $first, 1 );
		$repository->set_active_bulk( array( $second ), 1 );

		$this->assertSame( 'active', $repository->get_by_id( $first )->status );
		$this->assertSame( 'active', $repository->get_by_id( $second )->status );
	}
}

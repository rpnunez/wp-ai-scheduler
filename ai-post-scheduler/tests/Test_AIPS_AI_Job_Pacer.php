<?php
/**
 * Tests for the delay between AI-backed background jobs.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_AI_Job_Pacer extends WP_UnitTestCase {

	/** @var AIPS_Job_Repository */
	private $repository;

	/** @var AIPS_Cron_Manager */
	private $cron_manager;

	/** @var AIPS_Job_Manager */
	private $manager;

	/** @var string[] Job IDs in the order their handler ran. */
	private $runs = array();

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		$this->reset_state();

		add_filter( 'aips_registered_jobs', array( $this, 'register_mock_jobs' ) );
		$this->repository   = new AIPS_Job_Repository();
		$this->cron_manager = new AIPS_Cron_Manager();
		$this->manager      = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->repository, $this->cron_manager );
	}

	public function tearDown(): void {
		remove_filter( 'aips_registered_jobs', array( $this, 'register_mock_jobs' ) );
		$this->reset_state();
		parent::tearDown();
	}

	private function reset_state() {
		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}aips_jobs" );
		wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
		wp_unschedule_hook( 'aips_process_pending_indexer_queue' );
		delete_option( AIPS_AI_Job_Pacer::LEASE_OPTION );
		delete_option( 'aips_pending_index_queue' );
		$this->set_delay( 0 );
	}

	private function set_delay( int $seconds ) {
		AIPS_Config::get_instance()->set_option( 'aips_ai_job_delay_seconds', $seconds );
	}

	private function set_lease( array $times ) {
		delete_option( AIPS_AI_Job_Pacer::LEASE_OPTION );
		( new AIPS_Lock_Repository() )->insert( AIPS_AI_Job_Pacer::LEASE_OPTION, array_merge( array( 'token' => 'other', 'started_at' => 0, 'ended_at' => 0 ), $times ) );
	}

	public function register_mock_jobs( $defs ) {
		$continue = function ( AIPS_Job_Context $context ) {
			$this->runs[] = $context->get_job_id();
			return AIPS_Job_Slice_Result::continue( 1, 1, 0 );
		};
		$defs['mock_ai']    = array( 'handler' => $continue, 'uses_ai' => true );
		$defs['mock_plain'] = array( 'handler' => $continue );
		$defs['mock_throw'] = array(
			'uses_ai' => true,
			'handler' => static function () {
				throw new RuntimeException( 'Provider down' );
			},
		);
		$defs['mock_missing'] = array( 'uses_ai' => true, 'handler' => 'AIPS_No_Such_Handler' );
		return $defs;
	}

	private function seconds_until_next_run( string $job_id ): int {
		return $this->manager->get_job( $job_id )->get_next_run_at() - time();
	}

	public function test_zero_delay_keeps_the_current_behavior() {
		$first  = $this->manager->dispatch( 'mock_ai' );
		$second = $this->manager->dispatch( 'mock_ai' );
		$this->manager->handle_tick( $first );
		$this->manager->handle_tick( $second );

		$this->assertSame( array( $first, $second ), $this->runs );
		$this->assertEqualsWithDelta( 5, $this->seconds_until_next_run( $first ), 2 );
		$this->assertNull( ( new AIPS_Lock_Repository() )->get( AIPS_AI_Job_Pacer::LEASE_OPTION ) );
	}

	public function test_second_ai_job_waits_without_using_a_retry() {
		$this->set_delay( 120 );
		$first  = $this->manager->dispatch( 'mock_ai' );
		$second = $this->manager->dispatch( 'mock_ai' );
		wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );

		$this->manager->handle_tick( $first );
		$this->manager->handle_tick( $second );

		$this->assertSame( array( $first ), $this->runs );
		$record = $this->manager->get_job( $second );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $record->get_status() );
		$this->assertSame( 0, $record->get_attempts() );
		$this->assertSame( 0, $record->get_started_at() );
		$this->assertEqualsWithDelta( 120, $this->seconds_until_next_run( $second ), 2 );
		$this->assertSame( $record->get_next_run_at(), $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $second ) ) );

		// The waiting job is due before the first job's own next slice, so it is not starved.
		$this->assertLessThan( $this->manager->get_job( $first )->get_next_run_at(), $record->get_next_run_at() );
	}

	public function test_the_delay_is_not_recorded_as_a_quota_wait() {
		$this->set_delay( 120 );
		$job = $this->manager->dispatch( 'mock_ai' );
		$this->manager->handle_tick( $job );

		$this->assertEqualsWithDelta( 121, $this->seconds_until_next_run( $job ), 2 );
		$this->assertSame( AIPS_Job_Activity_Recorder::EVENT_STARTED, ( new AIPS_Job_Activity_Recorder() )->get_last_event( $job ) );
	}

	public function test_job_runs_again_once_the_delay_has_passed() {
		$this->set_delay( 60 );
		$this->set_lease( array( 'started_at' => time() - 90, 'ended_at' => time() - 61 ) );
		$job = $this->manager->dispatch( 'mock_ai' );
		$this->manager->handle_tick( $job );

		$this->assertSame( array( $job ), $this->runs );
	}

	public function test_lowering_the_delay_applies_to_the_current_gap() {
		$this->set_lease( array( 'started_at' => time() - 40, 'ended_at' => time() - 30 ) );
		$this->set_delay( 3600 );
		$this->assertGreaterThan( 3000, ( new AIPS_AI_Job_Pacer() )->begin() );
		$this->set_delay( 10 );
		$this->assertSame( 0, ( new AIPS_AI_Job_Pacer() )->begin() );
	}

	public function test_jobs_without_ai_calls_are_not_paced() {
		$this->set_delay( 120 );
		$this->set_lease( array( 'started_at' => time(), 'ended_at' => time() ) );
		$job = $this->manager->dispatch( 'mock_plain' );
		$this->manager->handle_tick( $job );

		$this->assertSame( array( $job ), $this->runs );
		$this->assertEqualsWithDelta( 5, $this->seconds_until_next_run( $job ), 2 );
	}

	public function test_dispatch_sync_is_not_paced() {
		$this->set_delay( 120 );
		$this->set_lease( array( 'started_at' => time(), 'ended_at' => time() ) );
		$this->manager->dispatch_sync( 'mock_ai' );

		$this->assertCount( 1, $this->runs );
	}

	public function test_a_running_slice_blocks_others_until_it_looks_abandoned() {
		$this->set_delay( 60 );
		$this->set_lease( array( 'started_at' => time() ) );
		$this->assertSame( 60, ( new AIPS_AI_Job_Pacer() )->begin() );

		$this->set_lease( array( 'started_at' => time() - AIPS_AI_Job_Pacer::ABANDONED_SECONDS - 1 ) );
		$this->assertSame( 0, ( new AIPS_AI_Job_Pacer() )->begin() );
	}

	public function test_a_replaced_worker_does_not_overwrite_the_new_lease() {
		$this->set_delay( 60 );
		$old = new AIPS_AI_Job_Pacer();
		$this->assertSame( 0, $old->begin() );
		$this->set_lease( array( 'token' => 'new', 'started_at' => time() ) );
		$old->end();

		$lease = ( new AIPS_Lock_Repository() )->get( AIPS_AI_Job_Pacer::LEASE_OPTION );
		$this->assertSame( 'new', $lease['token'] );
		$this->assertSame( 0, $lease['ended_at'] );
	}

	/**
	 * @dataProvider failing_job_types
	 */
	public function test_a_failing_slice_still_ends_its_turn( string $job_type ) {
		$this->set_delay( 60 );
		$job = $this->manager->dispatch( $job_type );
		$this->manager->handle_tick( $job );

		$lease = ( new AIPS_Lock_Repository() )->get( AIPS_AI_Job_Pacer::LEASE_OPTION );
		$this->assertGreaterThan( 0, $lease['ended_at'] );
		$this->assertSame( 1, $this->manager->get_job( $job )->get_attempts() );
	}

	public function failing_job_types(): array {
		return array( 'handler throws' => array( 'mock_throw' ), 'handler missing' => array( 'mock_missing' ) );
	}

	public function test_content_indexer_queue_waits_its_turn() {
		$this->set_delay( 120 );
		$this->set_lease( array( 'started_at' => time(), 'ended_at' => time() ) );
		// Only a post the slice would really index takes a turn.
		$post = self::factory()->post->create( array( 'meta_input' => array( '_aips_generated_post' => 1 ) ) );
		update_option( 'aips_pending_index_queue', array( $post ), false );

		$embeddings = $this->createMock( AIPS_Embeddings_Service::class );
		$embeddings->method( 'is_enabled' )->willReturn( true );
		$embeddings->method( 'get_rate_limiter' )->willReturn( new AIPS_Embeddings_Rate_Limiter() );
		delete_option( AIPS_Content_Indexer_Service::QUEUE_PAUSED_OPTION );
		$indexer = new AIPS_Content_Indexer_Service( null, null, $embeddings );

		$this->assertSame( 'paced', $indexer->process_pending_indexer_queue()['status'] );
		$this->assertSame( array( $post ), get_option( 'aips_pending_index_queue' ) );
		$this->assertTrue( $indexer->is_queue_worker_scheduled() );
	}

	public function test_content_indexer_queue_paces_its_next_slice() {
		$config  = AIPS_Config::get_instance();
		$enabled = $config->get_option( 'aips_embeddings_enabled' );
		$batch   = $config->get_option( 'aips_indexer_batch_size' );
		$this->set_delay( 120 );
		$config->set_option( 'aips_embeddings_enabled', 1 );
		$config->set_option( 'aips_indexer_batch_size', 1 );
		delete_option( AIPS_Content_Indexer_Service::QUEUE_PAUSED_OPTION );
		$posts = self::factory()->post->create_many( 2, array( 'meta_input' => array( '_aips_generated_post' => 1 ) ) );
		update_option( 'aips_pending_index_queue', $posts, false );
		wp_unschedule_hook( 'aips_process_pending_indexer_queue' );

		$ai = $this->createMock( AIPS_AI_Service_Interface::class );
		$ai->method( 'generate_embedding' )->willReturn( array( 1.0, 0.0 ) );
		$indexer = new AIPS_Content_Indexer_Service( null, null, new AIPS_Embeddings_Service( $ai, new AIPS_Logger() ) );
		$result  = $indexer->process_pending_indexer_queue();
		$config->set_option( 'aips_embeddings_enabled', $enabled );
		$config->set_option( 'aips_indexer_batch_size', $batch );

		$this->assertSame( 'processed', $result['status'] );
		$this->assertSame( 1, $result['success'] );
		$this->assertSame( array( $posts[1] ), get_option( 'aips_pending_index_queue' ) );
		$this->assertEqualsWithDelta( 121, wp_next_scheduled( 'aips_process_pending_indexer_queue' ) - time(), 2 );
		$this->assertGreaterThan( 0, ( new AIPS_Lock_Repository() )->get( AIPS_AI_Job_Pacer::LEASE_OPTION )['ended_at'] );
	}

	public function test_content_indexer_slice_that_skips_every_post_takes_no_turn() {
		$this->set_delay( 120 );
		$this->set_lease( array( 'started_at' => time() - 600, 'ended_at' => time() - 600 ) );
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_option( 'aips_pending_index_queue', array( $draft ), false );
		delete_option( 'aips_pending_topic_index_queue' );

		$embeddings = $this->createMock( AIPS_Embeddings_Service::class );
		$embeddings->method( 'is_enabled' )->willReturn( true );
		$embeddings->method( 'get_rate_limiter' )->willReturn( new AIPS_Embeddings_Rate_Limiter() );
		delete_option( AIPS_Content_Indexer_Service::QUEUE_PAUSED_OPTION );
		$indexer = new AIPS_Content_Indexer_Service( null, null, $embeddings );

		$result = $indexer->process_pending_indexer_queue();
		$lease  = ( new AIPS_Lock_Repository() )->get( AIPS_AI_Job_Pacer::LEASE_OPTION );

		$this->assertSame( 'processed', $result['status'] );
		$this->assertSame( array(), get_option( 'aips_pending_index_queue' ) );
		// The old lease is untouched, so other AI jobs are not held back for nothing.
		$this->assertSame( 'other', $lease['token'] );
		$this->assertEqualsWithDelta( time() - 600, (int) $lease['ended_at'], 2 );
	}

	public function test_content_indexer_slice_that_skips_every_post_schedules_next_slice_in_5_seconds() {
		$config = AIPS_Config::get_instance();
		$batch  = $config->get_option( 'aips_indexer_batch_size' );
		$this->set_delay( 120 );
		$config->set_option( 'aips_indexer_batch_size', 1 );
		$drafts = self::factory()->post->create_many( 2, array( 'post_status' => 'draft' ) );
		update_option( 'aips_pending_index_queue', $drafts, false );
		delete_option( 'aips_pending_topic_index_queue' );
		wp_unschedule_hook( 'aips_process_pending_indexer_queue' );

		$embeddings = $this->createMock( AIPS_Embeddings_Service::class );
		$embeddings->method( 'is_enabled' )->willReturn( true );
		$embeddings->method( 'get_rate_limiter' )->willReturn( new AIPS_Embeddings_Rate_Limiter() );
		delete_option( AIPS_Content_Indexer_Service::QUEUE_PAUSED_OPTION );
		$indexer = new AIPS_Content_Indexer_Service( null, null, $embeddings );

		$result = $indexer->process_pending_indexer_queue();
		$config->set_option( 'aips_indexer_batch_size', $batch );

		$this->assertSame( 'processed', $result['status'] );
		$this->assertSame( array( $drafts[1] ), get_option( 'aips_pending_index_queue' ) );
		$this->assertEqualsWithDelta( 5, wp_next_scheduled( 'aips_process_pending_indexer_queue' ) - time(), 2 );
	}

	public function test_author_slices_are_spaced_at_least_the_delay_apart() {
		$this->set_delay( 300 );
		$fire_times = array();
		$dispatcher = $this->createMock( AIPS_Job_Dispatcher::class );
		$dispatcher->method( 'dispatch' )->willReturnCallback(
			function ( AIPS_Job_Definition $job ) use ( &$fire_times ) {
				$fire_times[] = $job->get_fire_at();
				return true;
			}
		);

		$scheduler = new class() extends AIPS_Author_Topics_Scheduler {
			public function dispatch_for_test( array $authors, AIPS_Job_Scheduler $job_scheduler ): void {
				$this->job_scheduler = $job_scheduler;
				$this->dispatch_author_slices( $authors );
			}
		};
		$scheduler->dispatch_for_test(
			array( (object) array( 'id' => 1 ), (object) array( 'id' => 2 ), (object) array( 'id' => 3 ) ),
			new AIPS_Job_Scheduler( null, $dispatcher )
		);

		$this->assertCount( 3, $fire_times );
		$this->assertSame( 300, $fire_times[1] - $fire_times[0] );
		$this->assertSame( 300, $fire_times[2] - $fire_times[1] );
	}

	public function test_author_slices_keep_their_own_stagger_when_it_is_longer() {
		$this->set_delay( 5 );
		$fire_times = array();
		$dispatcher = $this->createMock( AIPS_Job_Dispatcher::class );
		$dispatcher->method( 'dispatch' )->willReturnCallback(
			function ( AIPS_Job_Definition $job ) use ( &$fire_times ) {
				$fire_times[] = $job->get_fire_at();
				return true;
			}
		);

		$scheduler = new class() extends AIPS_Author_Topics_Scheduler {
			public function dispatch_for_test( array $authors, AIPS_Job_Scheduler $job_scheduler ): void {
				$this->job_scheduler = $job_scheduler;
				$this->dispatch_author_slices( $authors );
			}
		};
		$scheduler->dispatch_for_test( array( (object) array( 'id' => 1 ), (object) array( 'id' => 2 ) ), new AIPS_Job_Scheduler( null, $dispatcher ) );

		// The author topics scheduler's own default stagger is 10 seconds.
		$this->assertSame( 10, $fire_times[1] - $fire_times[0] );
	}

	public function test_registry_marks_only_ai_types() {
		remove_filter( 'aips_registered_jobs', array( $this, 'register_mock_jobs' ) );
		$registry = new AIPS_Job_Registry();
		$ai       = array_keys( array_filter( $registry->get_definitions(), static function ( $def ) {
			return ! empty( $def['uses_ai'] );
		} ) );

		$this->assertEqualsCanonicalizing(
			array(
				AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_SLICE,
				AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS,
				AIPS_Job_Registry::TYPE_BULK_BATCH_SLICE,
				AIPS_Job_Registry::TYPE_BULK_POST_GENERATION,
				AIPS_Job_Registry::TYPE_INTERNAL_LINKS_INDEXING,
				AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION,
				AIPS_Job_Registry::TYPE_SCHEDULE_BATCH_SLICE,
			),
			$ai
		);
	}

	public function test_setting_is_registered_off_by_default_and_clamped() {
		$settings = AIPS_Settings::get_registered_settings_args( new AIPS_Settings_UI() );
		$sanitize = $settings['aips_ai_job_delay_seconds']['sanitize_callback'];

		$this->assertSame( 0, AIPS_Config::get_instance()->get_default_options()['aips_ai_job_delay_seconds'] );
		$this->assertSame( 3600, $sanitize( 99999 ) );
		$this->assertSame( 0, $sanitize( -5 ) );
	}
}

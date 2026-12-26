<?php
/**
 * Tests for job origins, the history link, activity records and the timeline.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Job_History_Link extends WP_UnitTestCase {

	/** @var AIPS_Job_Repository */
	private $jobs;

	/** @var AIPS_Job_Manager */
	private $manager;

	/** @var AIPS_History_Repository */
	private $history;

	/** @var callable Slice handler of the test job types. */
	private $handler;

	/** @var int */
	private $user_id;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		$this->clear();

		add_filter( 'aips_registered_jobs', function ( $definitions ) {
			foreach ( array( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, AIPS_Job_Registry::TYPE_BULK_POST_GENERATION ) as $type ) {
				$definitions[ $type ]['handler'] = function ( $context ) {
					return call_user_func( $this->handler, $context );
				};
			}
			return $definitions;
		} );
		$registry = new AIPS_Job_Registry();

		$this->jobs    = new AIPS_Job_Repository();
		$this->manager = new AIPS_Job_Manager( $registry, $this->jobs, new AIPS_Cron_Manager() );
		$this->history = new AIPS_History_Repository();
		$this->user_id = self::factory()->user->create( array( 'role' => 'administrator', 'display_name' => 'Jane Doe' ) );
		wp_set_current_user( $this->user_id );
	}

	public function tearDown(): void {
		$this->clear();
		parent::tearDown();
	}

	private function clear(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_jobs" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_history WHERE job_id IS NOT NULL" );
		wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
	}

	private function statuses( string $job_id ): array {
		return wp_list_pluck( ( new AIPS_Job_Timeline_Service( $this->history ) )->get_timeline( $job_id )['items'], 'status' );
	}

	// Origin ---------------------------------------------------------------

	public function test_dispatch_stores_who_started_the_job() {
		$author_id = ( new AIPS_Authors_Repository() )->create( array( 'name' => 'Ada Writer', 'field_niche' => 'Tech' ) );
		$job_id    = $this->manager->dispatch(
			AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS,
			array( 'author_id' => $author_id ),
			array( 'origin' => array( 'source' => AIPS_Job_Origin::SOURCE_AUTHOR_TOPICS, 'author_id' => $author_id ) )
		);

		$job = $this->jobs->find( $job_id );
		$this->assertSame( $this->user_id, $job->get_origin()['user_id'] );

		$text = ( new AIPS_Job_Origin() )->describe( $job );
		$this->assertSame( 'Author: Ada Writer · Manual', $text['short'] );
		$this->assertSame( 'Author Topics · Author: Ada Writer · Manual, by Jane Doe', $text['full'] );
	}

	public function test_batch_origin_is_not_copied_into_the_payload() {
		$job_id = $this->manager->dispatch_batch(
			AIPS_Job_Registry::TYPE_BULK_POST_GENERATION,
			array( 'a', 'b' ),
			array( 'strategy' => 'planner_post', 'origin' => array( 'source' => AIPS_Job_Origin::SOURCE_PLANNER ) )
		);

		$job = $this->jobs->find( $job_id );
		$this->assertArrayNotHasKey( 'origin', $job->get_payload() );
		$this->assertSame( 'Planner · Manual', ( new AIPS_Job_Origin() )->describe( $job )['short'] );
	}

	public function test_origin_of_older_jobs_is_read_from_the_payload() {
		$bulk = new AIPS_Job_Record( array(
			'job_type' => AIPS_Job_Registry::TYPE_BULK_POST_GENERATION,
			'payload'  => array( 'strategy' => 'planner_post', 'history_meta' => array( 'template_id' => 999999 ) ),
		) );
		$this->assertSame( 'Planner · Template: #999999 · Manual', ( new AIPS_Job_Origin() )->describe( $bulk )['short'] );

		// How it was started is unknown, so nothing is claimed about it.
		$topics = new AIPS_Job_Record( array( 'job_type' => AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS ) );
		$this->assertSame( 'All authors', ( new AIPS_Job_Origin() )->describe( $topics )['short'] );

		$unknown = new AIPS_Job_Record( array( 'job_type' => AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE ) );
		$this->assertSame( '', ( new AIPS_Job_Origin() )->describe( $unknown )['short'] );
	}

	public function test_every_source_is_saved_and_shown() {
		foreach ( ( new ReflectionClass( AIPS_Job_Origin::class ) )->getConstants() as $name => $source ) {
			if ( 0 !== strpos( $name, 'SOURCE_' ) ) {
				continue;
			}
			$job_id = $this->manager->dispatch( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, array(), array( 'origin' => array( 'source' => $source ) ) );
			$job    = $this->jobs->find( $job_id );
			$this->assertSame( $source, $job->get_origin()['source'] ?? '', $name );
			$this->assertMatchesRegularExpression( '/^.+ · Manual$/', ( new AIPS_Job_Origin() )->describe( $job )['short'], $name );
		}
	}

	public function test_an_unknown_source_is_left_out_and_the_job_is_still_saved() {
		$job_id = $this->manager->dispatch(
			AIPS_Job_Registry::TYPE_BULK_POST_GENERATION,
			array( 'strategy' => 'planner_post' ),
			array( 'origin' => array( 'source' => 'plannr' ) )
		);

		$job = $this->jobs->find( $job_id );
		$this->assertArrayNotHasKey( 'source', $job->get_origin() );
		$this->assertSame( 'Planner · Manual', ( new AIPS_Job_Origin() )->describe( $job )['short'] );
	}

	public function test_a_job_inserted_without_an_origin_stores_how_it_was_started() {
		$job_id = wp_generate_uuid4();
		$this->jobs->insert( array( 'job_id' => $job_id, 'job_type' => AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE ) );

		$this->assertSame(
			array( 'method' => AIPS_Generation_Trigger::METHOD_MANUAL, 'user_id' => $this->user_id ),
			$this->jobs->find( $job_id )->get_origin()
		);
	}

	public function test_a_stored_unknown_method_does_not_hide_the_one_from_the_payload() {
		wp_set_current_user( 0 );
		$bulk  = $this->manager->dispatch( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, array( 'strategy' => 'planner_post' ) );
		$other = $this->manager->dispatch( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE );

		$bulk = $this->jobs->find( $bulk );
		$this->assertSame( AIPS_Generation_Trigger::METHOD_UNKNOWN, $bulk->get_origin()['method'] );
		$this->assertSame( AIPS_Generation_Trigger::METHOD_MANUAL, AIPS_Job_Origin::resolve( $bulk )['method'] );
		$this->assertSame( AIPS_Generation_Trigger::METHOD_UNKNOWN, AIPS_Job_Origin::resolve( $this->jobs->find( $other ) )['method'] );
	}

	/**
	 * @dataProvider provide_sort_ids
	 */
	public function test_activity_is_above_history_of_the_same_second( int $run_id, int $log_id ) {
		$history = $this->getMockBuilder( AIPS_History_Repository::class )
			->onlyMethods( array( 'get_runs_by_job', 'find_id_by_job', 'get_logs_by_history_id' ) )
			->getMock();
		$run     = array( 'id' => $run_id, 'post_id' => 0, 'effective_status' => 'completed', 'error_message' => '', 'created_at' => 1700000000 );
		$log     = array( 'timestamp' => 1700000000, 'details' => wp_json_encode( array( 'message' => 'Paused.' ) ) );
		$history->method( 'get_runs_by_job' )->willReturn( array( (object) $run, (object) array_merge( $run, array( 'id' => $run_id + 1 ) ) ) );
		$history->method( 'find_id_by_job' )->willReturn( 1 );
		$history->method( 'get_logs_by_history_id' )->willReturn( array( (object) array_merge( $log, array( 'id' => $log_id ) ), (object) array_merge( $log, array( 'id' => $log_id + 1 ) ) ) );

		$items = ( new AIPS_Job_Timeline_Service( $history ) )->get_timeline( 'job-1' )['items'];

		$this->assertSame( array( $log_id + 1, $log_id, $run_id + 1, $run_id ), wp_list_pluck( $items, 'sort_id' ) );
	}

	public static function provide_sort_ids(): array {
		return array(
			'history has the higher IDs'  => array( 900, 5 ),
			'activity has the higher IDs' => array( 5, 900 ),
		);
	}

	// History link ----------------------------------------------------------

	public function test_history_created_by_a_slice_is_linked_to_its_job() {
		$record_id     = 0;
		$this->handler = function () use ( &$record_id ) {
			$record_id = $this->history->create( array( 'creation_method' => 'manual', 'generated_title' => 'Linked post', 'template_id' => 1, 'status' => 'completed' ) );
			return AIPS_Job_Slice_Result::complete( 1 );
		};

		$job_id = $this->manager->dispatch( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, array(), array( 'total' => 1 ) );
		$this->manager->handle_tick( $job_id );
		$outside = $this->history->create( array( 'creation_method' => 'manual', 'template_id' => 1 ) );

		$runs = $this->history->get_runs_by_job( $job_id );
		$this->assertSame( array( $record_id ), array_map( 'intval', wp_list_pluck( $runs, 'id' ) ) );
		$this->assertNull( $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT job_id FROM {$GLOBALS['wpdb']->prefix}aips_history WHERE id = %d", $outside ) ) );
		$this->assertSame( '', AIPS_Job_Scope::get() );

		// Generation history is enough: no separate activity record.
		$this->assertSame( 0, $this->history->find_id_by_job( $job_id, AIPS_Job_Activity_Recorder::CREATION_METHOD ) );

		$items = ( new AIPS_Job_Timeline_Service( $this->history ) )->get_timeline( $job_id )['items'];
		$this->assertSame( 'Linked post', $items[0]['title'] );
		$this->assertSame( $record_id, $items[0]['history_id'] );
	}

	public function test_scope_is_restored_when_a_slice_throws() {
		$this->handler = static function () {
			throw new RuntimeException( 'Provider down.' );
		};
		$job_id = $this->manager->dispatch( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, array(), array( 'max_retries' => 2 ) );

		$this->manager->handle_tick( $job_id );
		$this->assertSame( '', AIPS_Job_Scope::get() );
		$this->assertSame( array( 'error', 'started' ), $this->statuses( $job_id ) );

		$this->manager->handle_tick( $job_id );
		$this->assertSame( array( 'failed', 'error', 'started' ), $this->statuses( $job_id ) );
	}

	public function test_timeline_is_newest_first() {
		$old = $this->history->create( array( 'job_id' => 'job-1', 'creation_method' => 'manual', 'template_id' => 1, 'created_at' => 1000 ) );
		$new = $this->history->create( array( 'job_id' => 'job-1', 'creation_method' => 'manual', 'template_id' => 1, 'created_at' => 2000 ) );

		$items = ( new AIPS_Job_Timeline_Service( $this->history ) )->get_timeline( 'job-1' )['items'];
		$this->assertSame( array( $new, $old ), wp_list_pluck( $items, 'history_id' ) );
	}

	// Activity --------------------------------------------------------------

	public function test_activity_follows_a_job_and_stays_out_of_the_history_list() {
		$results       = array(
			( new AIPS_Job_Slice_Result( 5, 0, 5, false ) )->with_retry_delay( 600 ),
			( new AIPS_Job_Slice_Result( 0, 0, 5, false ) )->with_retry_delay( 600 ),
			AIPS_Job_Slice_Result::complete( 5 ),
		);
		$this->handler = static function () use ( &$results ) {
			return array_shift( $results );
		};
		$job_id = $this->manager->dispatch( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, array(), array( 'total' => 10 ) );

		$this->manager->handle_tick( $job_id );
		$this->manager->handle_tick( $job_id );
		$this->manager->pause( $job_id );
		$this->manager->resume( $job_id );
		$this->manager->handle_tick( $job_id );

		// The second wait in a row is not recorded again.
		$this->assertSame( array( 'completed', 'resumed', 'paused', 'waiting', 'progress', 'started' ), $this->statuses( $job_id ) );

		$items = ( new AIPS_Job_Timeline_Service( $this->history ) )->get_timeline( $job_id )['items'];
		$this->assertSame( 'Paused by Jane Doe.', $items[2]['title'] );

		$record_id = $this->history->find_id_by_job( $job_id, AIPS_Job_Activity_Recorder::CREATION_METHOD );
		$listed    = $this->history->get_history( array( 'per_page' => 100 ) );
		$this->assertGreaterThan( 0, $record_id );
		$this->assertNotContains( $record_id, array_map( 'intval', wp_list_pluck( $listed['items'], 'id' ) ) );
	}

	public function test_a_new_wait_after_a_resume_or_a_failure_is_recorded() {
		$wait          = static function () {
			return ( new AIPS_Job_Slice_Result( 0, 0, 0, false ) )->with_retry_delay( 600 );
		};
		$this->handler = $wait;
		$job_id        = $this->manager->dispatch( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, array(), array( 'total' => 10, 'max_retries' => 5 ) );

		$this->manager->handle_tick( $job_id );
		$this->manager->pause( $job_id );
		$this->manager->resume( $job_id );
		$this->manager->handle_tick( $job_id );

		$this->handler = static function () {
			throw new RuntimeException( 'Provider down.' );
		};
		$this->manager->handle_tick( $job_id );
		$this->handler = $wait;
		$this->manager->handle_tick( $job_id );

		$this->assertSame( array( 'waiting', 'error', 'waiting', 'resumed', 'paused', 'waiting', 'started' ), $this->statuses( $job_id ) );
	}

	public function test_a_long_run_is_stalled_only_without_recent_log_entries() {
		$old  = time() - 5 * HOUR_IN_SECONDS;
		$data = array( 'job_id' => 'job-2', 'creation_method' => 'manual', 'record_kind' => 'generation', 'status' => 'processing', 'created_at' => $old );

		$this->history->create( $data );
		$working = $this->history->create( array_merge( $data, array( 'created_at' => $old + 1 ) ) );
		$this->history->add_log_entry( $working, array( 'message' => 'Still going.', 'timestamp' => time() ), AIPS_History_Type::ACTIVITY );

		$this->assertSame( array( 'processing', 'stalled' ), $this->statuses( 'job-2' ) );
	}

	public function test_a_long_prompt_is_cut_short_for_the_timeline() {
		$this->history->create( array( 'job_id' => 'job-3', 'creation_method' => 'manual', 'record_kind' => 'generation', 'prompt' => str_repeat( 'word ', 1000 ) ) );

		$this->assertSame( 200, strlen( $this->history->get_runs_by_job( 'job-3' )[0]->prompt ) );
	}

	public function test_activity_is_deleted_with_its_job() {
		$job_id = $this->manager->dispatch( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE );
		$this->manager->cancel( $job_id );
		$kept = $this->manager->dispatch( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE );
		$this->manager->pause( $kept );

		$this->manager->cleanup_finished_jobs( -10 );

		$this->assertNull( $this->jobs->find( $job_id ) );
		$this->assertSame( 0, $this->history->find_id_by_job( $job_id, AIPS_Job_Activity_Recorder::CREATION_METHOD ) );
		$this->assertGreaterThan( 0, $this->history->find_id_by_job( $kept, AIPS_Job_Activity_Recorder::CREATION_METHOD ) );
	}

	// Database failures ------------------------------------------------------

	/**
	 * Logger that keeps its messages.
	 */
	private function create_logger(): AIPS_Logger {
		return new class() extends AIPS_Logger {
			public $messages = array();

			public function log( $message, $level = 'info', $context = array() ) {
				if ( 'info' !== $level ) {
					$this->messages[] = $level . ': ' . $message;
				}
			}
		};
	}

	/**
	 * Run a callback while queries that match a pattern fail.
	 *
	 * @return mixed Result of the callback.
	 */
	private function with_failing_queries( string $pattern, callable $callback ) {
		global $wpdb;
		$break = static function ( $query ) use ( $pattern ) {
			return preg_match( $pattern, $query ) ? 'BROKEN' : $query;
		};
		add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors( true );
		try {
			return $callback();
		} finally {
			$wpdb->suppress_errors( $suppressed );
			remove_filter( 'query', $break );
		}
	}

	private function create_manager( AIPS_Logger_Interface $logger ): AIPS_Job_Manager {
		return new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->jobs, new AIPS_Cron_Manager(), $logger );
	}

	/**
	 * @dataProvider provide_failing_activity_writes
	 */
	public function test_failed_activity_writes_are_logged_and_the_job_completes( string $pattern, string $reason ) {
		$this->handler = static function () {
			return new AIPS_Job_Slice_Result( 1, 0, 0, true );
		};
		$logger  = $this->create_logger();
		$manager = $this->create_manager( $logger );
		$job_id  = $manager->dispatch( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, array(), array( 'total' => 1 ) );

		$this->with_failing_queries( $pattern, static function () use ( $manager, $job_id ) {
			$manager->handle_tick( $job_id );
		} );

		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $manager->get_status( $job_id ) );
		$this->assertCount( 2, $logger->messages );
		foreach ( array( AIPS_Job_Activity_Recorder::EVENT_STARTED, AIPS_Job_Activity_Recorder::EVENT_COMPLETED ) as $i => $event ) {
			$this->assertStringContainsString( "Could not record \"{$event}\" in the activity of job {$job_id}: {$reason}", $logger->messages[ $i ] );
			$this->assertStringContainsString( 'BROKEN', $logger->messages[ $i ], 'The database error is included.' );
		}
	}

	public static function provide_failing_activity_writes(): array {
		return array(
			'record' => array( '/^INSERT INTO `\w+aips_history`/', 'the record was not created.' ),
			'entry'  => array( '/^INSERT INTO `\w+aips_history_log`/', 'the entry was not saved.' ),
			'lookup' => array( '/^SELECT id FROM \w+aips_history WHERE job_id/', '' ),
		);
	}

	public function test_a_failed_read_of_the_last_event_adds_no_second_wait() {
		$this->handler = static function () {
			return ( new AIPS_Job_Slice_Result( 0, 0, 0, false ) )->with_retry_delay( AIPS_Job_Manager::WAIT_SECONDS );
		};
		$logger  = $this->create_logger();
		$manager = $this->create_manager( $logger );
		$job_id  = $manager->dispatch( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, array(), array( 'total' => 10 ) );
		$manager->handle_tick( $job_id );

		$this->with_failing_queries( '/^SELECT \* FROM \w+aips_history_log WHERE history_id/', static function () use ( $manager, $job_id ) {
			$manager->handle_tick( $job_id );
		} );

		$this->assertSame( array( 'waiting', 'started' ), $this->statuses( $job_id ) );
		$this->assertCount( 1, $logger->messages );
		$this->assertStringContainsString( "Could not read the last activity of job {$job_id}", $logger->messages[0] );
	}

	/**
	 * @dataProvider provide_failing_timeline_reads
	 */
	public function test_a_timeline_that_cannot_be_loaded_says_so( string $pattern, array $loaded ) {
		$job_id = $this->manager->dispatch( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE );
		$this->history->create( array( 'job_id' => $job_id, 'creation_method' => 'manual', 'record_kind' => 'generation', 'status' => 'completed', 'created_at' => time() - 60 ) );
		$this->manager->pause( $job_id );
		$logger  = $this->create_logger();
		$service = new AIPS_Job_Timeline_Service( $this->history, $logger );

		$timeline = $this->with_failing_queries( $pattern, static function () use ( $service, $job_id ) {
			return $service->get_timeline( $job_id );
		} );

		$this->assertTrue( $timeline['failed'] );
		$this->assertSame( $loaded, wp_list_pluck( $timeline['items'], 'status' ) );
		$this->assertCount( 1, $logger->messages );
		$this->assertStringContainsString( $job_id, $logger->messages[0] );

		$timeline = $service->get_timeline( $job_id );
		$this->assertFalse( $timeline['failed'] );
		$this->assertCount( 2, $timeline['items'] );
	}

	public static function provide_failing_timeline_reads(): array {
		return array(
			'history'         => array( '/LEFT\(h\.prompt/', array( 'paused' ) ),
			'activity record' => array( '/^SELECT id FROM \w+aips_history WHERE job_id/', array( 'completed' ) ),
			'activity'        => array( '/^SELECT \* FROM \w+aips_history_log WHERE history_id/', array( 'completed' ) ),
		);
	}

	/**
	 * @dataProvider provide_failing_cleanup
	 */
	public function test_failed_activity_cleanup_is_logged_and_deletes_nothing( string $pattern ) {
		$logger   = $this->create_logger();
		$recorder = new AIPS_Job_Activity_Recorder( $this->history, $logger );
		$recorder->record( 'job-gone', AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, AIPS_Job_Activity_Recorder::EVENT_STARTED, 'Started.' );

		$this->with_failing_queries( $pattern, static function () use ( $recorder ) {
			$recorder->prune( time() + 10 );
		} );
		$this->assertCount( 1, $logger->messages );
		$this->assertStringContainsString( 'Could not delete the activity of removed jobs', $logger->messages[0] );
		$this->assertGreaterThan( 0, $this->history->find_id_by_job( 'job-gone', AIPS_Job_Activity_Recorder::CREATION_METHOD ) );

		$recorder->prune( time() + 10 );
		$this->assertCount( 1, $logger->messages );
		$this->assertSame( 0, $this->history->find_id_by_job( 'job-gone', AIPS_Job_Activity_Recorder::CREATION_METHOD ) );
	}

	public static function provide_failing_cleanup(): array {
		return array(
			'lookup'  => array( '/^SELECT h\.id/' ),
			'entries' => array( '/^DELETE FROM \w+aips_history_log/' ),
			'records' => array( '/^DELETE FROM \w+aips_history WHERE/' ),
		);
	}

	public function test_similarity_check_logs_a_job_that_cannot_be_queued() {
		$logger = $this->create_logger();

		$jobs = $this->with_failing_queries( '/^INSERT INTO `\w+aips_jobs`/', function () use ( $logger ) {
			return $this->queue_embeddings( $logger );
		} );

		$this->assertCount( 0, $jobs );
		$this->assertCount( 1, $logger->messages );
		$this->assertStringContainsString( 'The Author Topic Embeddings job could not be queued', $logger->messages[0] );
	}

	// Pause bug -------------------------------------------------------------

	/**
	 * @dataProvider provide_open_statuses
	 */
	public function test_similarity_check_does_not_queue_embeddings_while_a_job_is_open( string $status ) {
		$this->jobs->insert( array( 'job_type' => AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS, 'status' => $status ) );
		$this->assertCount( 1, $this->queue_embeddings() );
	}

	public static function provide_open_statuses(): array {
		return array( 'paused' => array( 'paused' ), 'pending' => array( 'pending' ) );
	}

	public function test_similarity_check_queues_embeddings_with_an_automatic_origin() {
		$jobs = $this->queue_embeddings();

		$this->assertCount( 1, $jobs );
		$this->assertSame( 'All authors · Automatic', ( new AIPS_Job_Origin() )->describe( $jobs[0] )['short'] );
	}

	private function queue_embeddings( ?AIPS_Logger_Interface $logger = null ): array {
		$config = AIPS_Config::get_instance();
		$before = $config->get_option( 'aips_embeddings_enabled' );
		$config->set_option( 'aips_embeddings_enabled', 1 );
		$author_id = ( new AIPS_Authors_Repository() )->create( array( 'name' => 'Ada', 'field_niche' => 'Tech' ) );
		( new AIPS_Author_Topics_Repository() )->create( array( 'author_id' => $author_id, 'topic_title' => 'Unindexed topic', 'status' => 'approved' ) );

		try {
			$method = new ReflectionMethod( AIPS_Similarity_Evaluator::class, 'enqueue_missing_topic_embeddings' );
			$method->setAccessible( true );
			AIPS_Container::get_instance()->get_job_manager();
			$method->invoke( new AIPS_Similarity_Evaluator( logger: $logger ), 0 );
		} finally {
			$config->set_option( 'aips_embeddings_enabled', $before );
		}

		return $this->jobs->query( array( 'job_type' => AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS ) );
	}

	public function test_generation_jobs_record_what_people_did_and_why_they_failed() {
		$this->handler = static function () {
			return AIPS_Job_Slice_Result::failure( array( 'Provider down.' ) );
		};
		$job_id = $this->manager->dispatch( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, array(), array( 'total' => 2 ) );
		$this->manager->pause( $job_id );
		$this->manager->resume( $job_id );
		$this->manager->handle_tick( $job_id );
		$this->manager->retry( $job_id );
		$this->manager->cancel( $job_id );

		// No started or progress entries: the generation history shows those.
		$this->assertSame( array( 'cancelled', 'retried', 'failed', 'resumed', 'paused' ), $this->statuses( $job_id ) );
	}

	public function test_a_broken_translation_does_not_stop_a_resume() {
		$job_id = $this->manager->dispatch( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE );
		$this->manager->pause( $job_id );
		$break = static function ( $translation, $text ) {
			return 'Resumed by %s.' === $text ? '%1$s %2$s' : $translation;
		};
		add_filter( 'gettext', $break, 10, 2 );
		$resumed = $this->manager->resume( $job_id );
		remove_filter( 'gettext', $break, 10 );

		$this->assertTrue( $resumed );
		$this->assertSame( array( 'resumed', 'paused' ), $this->statuses( $job_id ) );
	}

	public function test_two_requests_write_to_the_same_activity_record() {
		// Another request creates the record between this one's lookup and create.
		$racing = new class() extends AIPS_History_Repository {
			public $first_id = 0;

			public function create( $data ) {
				if ( 0 === $this->first_id ) {
					$this->first_id = (int) parent::create( array_merge( $data, array( 'uuid' => AIPS_Utilities::generate_uuid() ) ) );
				}
				return parent::create( $data );
			}
		};
		$recorder = new AIPS_Job_Activity_Recorder( $racing );
		$recorder->record( 'job-race', AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, AIPS_Job_Activity_Recorder::EVENT_STARTED, 'Started.' );
		$recorder->record( 'job-race', AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, AIPS_Job_Activity_Recorder::EVENT_PAUSED, 'Paused.' );

		$this->assertGreaterThan( 0, $racing->first_id );
		$this->assertCount( 2, $this->history->get_logs_by_history_id( $racing->first_id ) );
		$this->assertSame( array( 'paused', 'started' ), $this->statuses( 'job-race' ) );
	}

	public function test_posts_of_a_timeline_are_loaded_together() {
		global $wpdb;
		$count = function ( string $job_id, int $posts ) use ( $wpdb ) {
			foreach ( self::factory()->post->create_many( $posts ) as $post_id ) {
				$this->history->create( array( 'job_id' => $job_id, 'creation_method' => 'manual', 'template_id' => 1, 'post_id' => $post_id, 'status' => 'completed' ) );
			}
			wp_cache_flush_group( 'posts' );
			$before = $wpdb->num_queries;
			$items  = ( new AIPS_Job_Timeline_Service( $this->history ) )->get_timeline( $job_id )['items'];
			$this->assertCount( $posts, array_filter( wp_list_pluck( $items, 'post_url' ) ) );
			return $wpdb->num_queries - $before;
		};

		$count( 'job-warm-up', 1 );
		$this->assertSame( $count( 'job-few', 1 ), $count( 'job-many', 6 ) );
	}

	public function test_every_event_has_a_label() {
		$label = new ReflectionMethod( AIPS_Job_Timeline_Service::class, 'get_event_label' );
		$label->setAccessible( true );
		$service = new AIPS_Job_Timeline_Service( $this->history );
		// An event without a label is shown untranslated, so mark what is translated.
		$mark = static function ( $translation ) {
			return 'translated:' . $translation;
		};

		$labels = array();
		add_filter( 'gettext', $mark );
		foreach ( ( new ReflectionClass( AIPS_Job_Activity_Recorder::class ) )->getConstants() as $name => $event ) {
			if ( 0 === strpos( $name, 'EVENT_' ) ) {
				$labels[ $name ] = $label->invoke( $service, $event );
			}
		}
		remove_filter( 'gettext', $mark );

		$this->assertNotEmpty( $labels );
		foreach ( $labels as $name => $text ) {
			$this->assertStringStartsWith( 'translated:', $text, $name );
		}
		$this->assertSame( $labels, array_unique( $labels ), 'Each event has its own label.' );
	}

	public function test_a_long_timeline_is_cut_to_the_newest_entries() {
		$create  = function ( int $created_at ): int {
			return (int) $this->history->create( array( 'job_id' => 'job-long', 'creation_method' => 'manual', 'template_id' => 1, 'status' => 'completed', 'created_at' => $created_at ) );
		};
		$service = new AIPS_Job_Timeline_Service( $this->history );
		$oldest  = $create( 1000 );
		for ( $i = 1; $i < AIPS_Job_Timeline_Service::MAX_ITEMS; $i++ ) {
			$create( 1000 + $i );
		}

		$timeline = $service->get_timeline( 'job-long' );
		$this->assertCount( AIPS_Job_Timeline_Service::MAX_ITEMS, $timeline['items'] );
		$this->assertFalse( $timeline['has_more'] );
		$this->assertContains( $oldest, wp_list_pluck( $timeline['items'], 'history_id' ) );

		$newest   = $create( 5000 );
		$timeline = $service->get_timeline( 'job-long' );
		$this->assertCount( AIPS_Job_Timeline_Service::MAX_ITEMS, $timeline['items'] );
		$this->assertTrue( $timeline['has_more'] );
		$this->assertSame( $newest, $timeline['items'][0]['history_id'] );
		$this->assertNotContains( $oldest, wp_list_pluck( $timeline['items'], 'history_id' ) );
	}

	public function test_a_job_completes_when_history_storage_throws() {
		$broken        = new class() extends AIPS_History_Repository {
			public $calls = 0;

			public function find_id_by_job( string $job_id, string $creation_method ): int {
				++$this->calls;
				throw new RuntimeException( 'Storage is down.' );
			}
		};
		$logger        = $this->create_logger();
		$manager       = new AIPS_Job_Manager( new AIPS_Job_Registry(), $this->jobs, new AIPS_Cron_Manager(), $logger, null, new AIPS_Job_Activity_Recorder( $broken, $logger ) );
		$this->handler = static function () {
			return AIPS_Job_Slice_Result::complete( 1 );
		};

		$job_id = $manager->dispatch( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, array(), array( 'total' => 1 ) );
		$manager->handle_tick( $job_id );

		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $manager->get_status( $job_id ) );
		$this->assertGreaterThan( 0, $broken->calls );
		$this->assertStringContainsString( 'Storage is down.', $logger->messages[0] );
	}

	public function test_restarting_a_stalled_job_is_recorded() {
		$job_id = wp_generate_uuid4();
		$old    = time() - DAY_IN_SECONDS;
		$this->jobs->insert( array(
			'job_id'       => $job_id,
			'job_type'     => AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE,
			'status'       => AIPS_Job_Record::STATUS_RUNNING,
			'started_at'   => $old,
			'last_tick_at' => $old,
			'created_at'   => $old,
			'updated_at'   => $old,
		) );

		$this->assertSame( 1, $this->manager->recover_stalled_jobs() );

		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $this->manager->get_status( $job_id ) );
		$items = ( new AIPS_Job_Timeline_Service( $this->history ) )->get_timeline( $job_id )['items'];
		$this->assertSame( array( AIPS_Job_Activity_Recorder::EVENT_RETRIED ), wp_list_pluck( $items, 'status' ) );
		$this->assertStringContainsString( 'Restarted', $items[0]['title'] );
	}

	public function test_cleanup_keeps_recent_activity_and_deletes_old_log_entries() {
		$recorder = new AIPS_Job_Activity_Recorder( $this->history );
		$recorder->record( 'job-removed', AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, AIPS_Job_Activity_Recorder::EVENT_STARTED, 'Started.' );
		$record_id = $this->history->find_id_by_job( 'job-removed', AIPS_Job_Activity_Recorder::CREATION_METHOD );

		// The job row is gone, but the record is newer than the cutoff.
		$recorder->prune( time() - HOUR_IN_SECONDS );
		$this->assertSame( $record_id, $this->history->find_id_by_job( 'job-removed', AIPS_Job_Activity_Recorder::CREATION_METHOD ) );
		$this->assertCount( 1, $this->history->get_logs_by_history_id( $record_id ) );

		$recorder->prune( time() + 10 );
		$this->assertSame( 0, $this->history->find_id_by_job( 'job-removed', AIPS_Job_Activity_Recorder::CREATION_METHOD ) );
		$this->assertCount( 0, $this->history->get_logs_by_history_id( $record_id ) );
	}
}

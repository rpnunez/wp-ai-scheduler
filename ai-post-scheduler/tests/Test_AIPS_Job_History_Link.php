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
		$this->assertNotSame( $record_id, $outside );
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
		// Paused long enough that the last tick is far in the past.
		$this->jobs->update( $job_id, array( 'last_tick_at' => time() - 3600 ) );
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

	private function queue_embeddings(): array {
		$config = AIPS_Config::get_instance();
		$before = $config->get_option( 'aips_embeddings_enabled' );
		$config->set_option( 'aips_embeddings_enabled', 1 );
		$author_id = ( new AIPS_Authors_Repository() )->create( array( 'name' => 'Ada', 'field_niche' => 'Tech' ) );
		( new AIPS_Author_Topics_Repository() )->create( array( 'author_id' => $author_id, 'topic_title' => 'Unindexed topic', 'status' => 'approved' ) );

		try {
			$method = new ReflectionMethod( AIPS_Similarity_Evaluator::class, 'enqueue_missing_topic_embeddings' );
			$method->setAccessible( true );
			AIPS_Container::get_instance()->get_job_manager();
			$method->invoke( new AIPS_Similarity_Evaluator(), 0 );
		} finally {
			$config->set_option( 'aips_embeddings_enabled', $before );
		}

		return $this->jobs->query( array( 'job_type' => AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS ) );
	}

	// Migration -------------------------------------------------------------

	public function test_migration_adds_missing_columns_and_can_run_twice() {
		global $wpdb;
		$history = $wpdb->prefix . 'aips_history';
		$jobs    = $wpdb->prefix . 'aips_jobs';
		$wpdb->query( "ALTER TABLE {$history} DROP COLUMN job_id" );
		$wpdb->query( "ALTER TABLE {$jobs} DROP COLUMN origin_json" );
		$this->assertNull( $wpdb->get_var( "SHOW COLUMNS FROM {$history} LIKE 'job_id'" ) );

		// Temporary test tables are not listed by SHOW TABLES, so answer for them.
		$method = new ReflectionMethod( AIPS_DB_Migrations::class, 'migrate_to_3_12_1' );
		$method->setAccessible( true );
		$filter = static function ( $sql ) use ( $history, $jobs ) {
			foreach ( array( $history, $jobs ) as $table ) {
				if ( str_starts_with( $sql, 'SHOW TABLES LIKE' ) && str_contains( str_replace( '\\', '', $sql ), "'{$table}'" ) ) {
					return "SELECT '{$table}'";
				}
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$migrations = ( new ReflectionClass( AIPS_DB_Migrations::class ) )->newInstanceWithoutConstructor();
		$first      = $method->invoke( $migrations );
		$second     = $method->invoke( $migrations );
		remove_filter( 'query', $filter );

		$this->assertTrue( $first );
		$this->assertTrue( $second );
		$this->assertSame( 'job_id', $wpdb->get_var( "SHOW COLUMNS FROM {$history} LIKE 'job_id'" ) );
		$this->assertNotNull( $wpdb->get_row( "SHOW INDEX FROM {$history} WHERE Key_name = 'job_id'" ) );
		$this->assertSame( 'origin_json', $wpdb->get_var( "SHOW COLUMNS FROM {$jobs} LIKE 'origin_json'" ) );
	}
}

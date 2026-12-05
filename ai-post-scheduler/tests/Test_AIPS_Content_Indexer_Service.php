<?php
/**
 * Tests for AIPS_Content_Indexer_Service.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Content_Indexer_Service extends WP_UnitTestCase {

	/** @var AIPS_Embeddings_Repository */
	private $embeddings_repo;

	/** @var AIPS_Relationships_Repository */
	private $relationships_repo;

	/** @var AIPS_Content_Indexer_Service */
	private $indexer_service;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		AIPS_DB_Manager::install_tables();
	}

	public function setUp(): void {
		parent::setUp();

		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'aips_jobs' );
		wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
		wp_unschedule_hook( 'aips_process_pending_indexer_queue' );
		delete_option( AIPS_Content_Indexer_Service::LEGACY_POST_QUEUE_OPTION );
		delete_option( AIPS_Content_Indexer_Service::LEGACY_TOPIC_QUEUE_OPTION );
		delete_option( AIPS_Content_Indexer_Service::QUEUE_PAUSED_OPTION );
		delete_option( AIPS_Content_Indexer_Service::CLEAR_EPOCH_POST_OPTION );
		delete_option( AIPS_Content_Indexer_Service::CLEAR_EPOCH_TOPIC_OPTION );
		$config = AIPS_Config::get_instance();
		$config->set_option( 'aips_embeddings_enabled', true );
		$config->set_option( 'aips_embeddings_scope', 'all' );

		$this->embeddings_repo    = new AIPS_Embeddings_Repository();
		$this->relationships_repo = new AIPS_Relationships_Repository();

		// Mock AI Service returning deterministic unit vectors
		$mock_ai_service = $this->createMock( AIPS_AI_Service_Interface::class );
		$mock_ai_service->method( 'generate_embedding' )->willReturnCallback( function( $text ) {
			if ( false !== strpos( strtolower( $text ), 'alpha' ) ) {
				return array( 1.0, 0.0 );
			} elseif ( false !== strpos( strtolower( $text ), 'beta' ) ) {
				return array( 0.0, 1.0 );
			}
			return array( 0.7071, 0.7071 );
		} );

		$embeddings_service = new AIPS_Embeddings_Service( $mock_ai_service, new AIPS_Logger(), $config );

		$this->indexer_service = new AIPS_Content_Indexer_Service(
			$this->embeddings_repo,
			$this->relationships_repo,
			$embeddings_service
		);
	}

	public function tearDown(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'aips_embeddings' );
		$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'aips_relationships' );
		$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'aips_author_topics' );
		$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'aips_jobs' );
		wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
		wp_unschedule_hook( 'aips_process_pending_indexer_queue' );
		delete_option( 'aips_indexer_paused_until' );
		delete_option( 'aips_indexer_pause_reason' );
		delete_option( 'aips_embeddings_enabled' );
		delete_option( 'aips_embeddings_scope' );
		delete_option( 'aips_indexer_batch_size' );
		delete_option( AIPS_Content_Indexer_Service::LEGACY_POST_QUEUE_OPTION );
		delete_option( AIPS_Content_Indexer_Service::LEGACY_TOPIC_QUEUE_OPTION );
		delete_option( AIPS_Content_Indexer_Service::QUEUE_PAUSED_OPTION );
		delete_option( AIPS_Content_Indexer_Service::CLEAR_EPOCH_POST_OPTION );
		delete_option( AIPS_Content_Indexer_Service::CLEAR_EPOCH_TOPIC_OPTION );
		parent::tearDown();
	}

	/**
	 * Test index_post creates embedding record in database.
	 */
	public function test_index_post() {
		$post_id = wp_insert_post( array(
			'post_title'   => 'Alpha Article',
			'post_content' => 'This is alpha content about WordPress AI scheduling.',
			'post_status'  => 'publish',
			'post_type'    => 'post',
		) );

		$res = $this->indexer_service->index_post( $post_id, true );
		$this->assertTrue( $res );

		$record = $this->embeddings_repo->get_by_post_id( $post_id );
		$this->assertNotNull( $record );
		$this->assertEquals( 'post', $record->object_type );
		$this->assertSame( array( 1.0, 0.0 ), $this->embeddings_repo->decode_embedding( $record->embedding, 'post', $post_id, $record->content_hash ) );
	}

	/**
	 * Test a failed embedding write cannot be reported as a successful indexing run.
	 */
	public function test_index_post_returns_error_when_embedding_persistence_fails() {
		$post_id = wp_insert_post( array(
			'post_title'   => 'Alpha Article',
			'post_content' => 'This is alpha content about WordPress AI scheduling.',
			'post_status'  => 'publish',
			'post_type'    => 'post',
		) );

		$embeddings_repo = $this->createMock( AIPS_Embeddings_Repository::class );
		$embeddings_repo->method( 'get_by_post_id' )->willReturn( null );
		$embeddings_repo->method( 'upsert' )->willReturn( false );

		$embeddings_service = $this->createMock( AIPS_Embeddings_Service::class );
		$embeddings_service->method( 'is_enabled' )->willReturn( true );
		$embeddings_service->method( 'generate_embedding' )->willReturn( array( 1.0, 0.0 ) );

		$history_container = new class {
			public $record_errors = array();
			public $failures = array();
			public $successes = array();

			public function record() {}

			public function record_error($message, $details = array(), $error = null) {
				$this->record_errors[] = compact('message', 'details', 'error');
			}

			public function complete_failure($message, $details = array()) {
				$this->failures[] = compact('message', 'details');
			}

			public function complete_success($details = array()) {
				$this->successes[] = $details;
			}
		};

		$history_service = $this->createMock( AIPS_History_Service_Interface::class );
		$history_service->method( 'create' )->willReturn( $history_container );

		$service = new AIPS_Content_Indexer_Service(
			$embeddings_repo,
			$this->relationships_repo,
			$embeddings_service,
			$history_service
		);

		$result = $service->index_post( $post_id, false );

		$this->assertWPError( $result );
		$this->assertSame( 'embedding_persistence_failed', $result->get_error_code() );
		$this->assertCount( 1, $history_container->failures );
		$this->assertCount( 0, $history_container->successes );
		$this->assertCount( 0, $history_container->record_errors );
	}

	/**
	 * Test an embedding API failure produces one History error entry.
	 */
	public function test_index_post_records_embedding_failure_once() {
		$post_id = wp_insert_post( array(
			'post_title'   => 'Alpha Article',
			'post_content' => 'This is alpha content about WordPress AI scheduling.',
			'post_status'  => 'publish',
			'post_type'    => 'post',
		) );

		$embeddings_repo = $this->createMock( AIPS_Embeddings_Repository::class );
		$embeddings_repo->method( 'get_by_post_id' )->willReturn( null );

		$embeddings_service = $this->createMock( AIPS_Embeddings_Service::class );
		$embeddings_service->method( 'is_enabled' )->willReturn( true );
		$embeddings_service->method( 'generate_embedding' )->willReturn(
			new WP_Error( 'embedding_failed', 'Embedding request failed.' )
		);

		$history_container = new class {
			public $record_errors = array();
			public $failures = array();

			public function record() {}

			public function record_error($message, $details = array(), $error = null) {
				$this->record_errors[] = compact('message', 'details', 'error');
			}

			public function complete_failure($message, $details = array()) {
				$this->failures[] = compact('message', 'details');
			}
		};

		$history_service = $this->createMock( AIPS_History_Service_Interface::class );
		$history_service->method( 'create' )->willReturn( $history_container );

		$service = new AIPS_Content_Indexer_Service(
			$embeddings_repo,
			$this->relationships_repo,
			$embeddings_service,
			$history_service
		);

		$result = $service->index_post( $post_id, false );

		$this->assertWPError( $result );
		$this->assertCount( 1, $history_container->failures );
		$this->assertCount( 0, $history_container->record_errors );
	}

	/**
	 * Test the final History entry does not claim relationships were recomputed when disabled.
	 */
	public function test_index_post_omits_relationship_metrics_when_computation_is_disabled() {
		$post_id = wp_insert_post( array(
			'post_title'   => 'Alpha Article',
			'post_content' => 'This is alpha content about WordPress AI scheduling.',
			'post_status'  => 'publish',
			'post_type'    => 'post',
		) );

		$embeddings_repo = $this->createMock( AIPS_Embeddings_Repository::class );
		$embeddings_repo->method( 'get_by_post_id' )->willReturn( null );
		$embeddings_repo->method( 'upsert' )->willReturn( 1 );

		$embeddings_service = $this->createMock( AIPS_Embeddings_Service::class );
		$embeddings_service->method( 'is_enabled' )->willReturn( true );
		$embeddings_service->method( 'generate_embedding' )->willReturn( array( 1.0, 0.0 ) );

		$history_container = new class {
			public $records = array();

			public function record($type, $message, $input = null, $output = null, $context = array()) {
				$this->records[] = compact('type', 'message', 'input', 'output', 'context');
			}

			public function complete_success() {}
		};

		$history_service = $this->createMock( AIPS_History_Service_Interface::class );
		$history_service->method( 'create' )->willReturn( $history_container );

		$service = new AIPS_Content_Indexer_Service(
			$embeddings_repo,
			$this->relationships_repo,
			$embeddings_service,
			$history_service
		);

		$result = $service->index_post( $post_id, false );
		$final_record = end( $history_container->records );

		$this->assertTrue( $result );
		$this->assertArrayNotHasKey( 'relationships_saved', $final_record['input'] );
		$this->assertStringNotContainsString( 'related', $final_record['message'] );
	}

	/**
	 * Test continuous sync on_post_save.
	 */
	public function test_on_post_save_indexes_and_removes_on_trash() {
		$post_id = wp_insert_post( array(
			'post_title'   => 'Beta Article',
			'post_content' => 'Beta testing content for automated indexing.',
			'post_status'  => 'publish',
			'post_type'    => 'post',
		) );

		$container   = AIPS_Container::get_instance();
		$prev_indexer  = $container->has( AIPS_Content_Indexer_Service::class ) ? $container->make( AIPS_Content_Indexer_Service::class ) : null;
		$container->singleton( AIPS_Content_Indexer_Service::class, function() {
			return $this->indexer_service;
		} );

		try {
			$post = get_post( $post_id );
			$this->indexer_service->on_post_save( $post_id, $post );
			$job_repo    = $container->get_job_repository();
			$job_manager = $container->get_job_manager();
			$open_jobs   = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
			$this->assertCount( 1, $open_jobs, 'Saving a post enqueues it for background indexing.' );
			$job_id = $open_jobs[0]->get_job_id();
			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
			$job_manager->handle_tick( $job_id );

			$this->assertNotNull( $this->embeddings_repo->get_by_post_id( $post_id ) );

			// Simulate post moving to trash.
			$post->post_status = 'trash';
			$this->indexer_service->on_post_save( $post_id, $post );

			$this->assertNull( $this->embeddings_repo->get_by_post_id( $post_id ) );
		} finally {
			if ( $prev_indexer ) {
				$container->singleton( AIPS_Content_Indexer_Service::class, static function() use ( $prev_indexer ) {
					return $prev_indexer;
				} );
			} else {
				$container->forget( AIPS_Content_Indexer_Service::class );
			}
		}
	}

	/**
	 * Test process_indexing_batch.
	 */
	public function test_process_indexing_batch() {
		wp_insert_post( array( 'post_title' => 'Alpha 1', 'post_status' => 'publish', 'post_type' => 'post' ) );
		wp_insert_post( array( 'post_title' => 'Beta 2', 'post_status' => 'publish', 'post_type' => 'post' ) );

		$batch_res = $this->indexer_service->process_indexing_batch( 10, 0 );
		$this->assertIsArray( $batch_res );
		$this->assertArrayHasKey( 'success', $batch_res );
		$this->assertArrayHasKey( 'total_indexed', $batch_res );
		$this->assertGreaterThanOrEqual( 2, $batch_res['success'] );
	}

	/**
	 * A paused rate limiter must tell the admin UI to show the cooldown banner.
	 */
	public function test_process_indexing_batch_includes_cooldown_when_paused() {
		$until = time() + 600;
		update_option( 'aips_indexer_paused_until', $until, false );
		update_option( 'aips_indexer_pause_reason', 'Provider quota', false );

		$batch_res = $this->indexer_service->process_indexing_batch( 10, 0 );

		$this->assertArrayHasKey( 'cooldown', $batch_res );
		$this->assertTrue( $batch_res['cooldown']['active'] );
		$this->assertSame( $until, $batch_res['cooldown']['until'] );
		$this->assertGreaterThan( 0, $batch_res['cooldown']['remaining_seconds'] );
		$this->assertLessThanOrEqual( 600, $batch_res['cooldown']['remaining_seconds'] );
		$this->assertSame( 'Provider quota', $batch_res['cooldown']['reason'] );
		$this->assertSame( 0, $batch_res['success'] );

		delete_option( 'aips_indexer_paused_until' );
		delete_option( 'aips_indexer_pause_reason' );

		$clear = $this->indexer_service->process_indexing_batch( 10, 0 );
		$this->assertArrayNotHasKey( 'cooldown', $clear );
	}

	/**
	 * Test get_indexing_status returns accurate progress counters.
	 */
	public function test_get_indexing_status() {
		wp_insert_post( array( 'post_title' => 'Post A', 'post_status' => 'publish', 'post_type' => 'post' ) );
		wp_insert_post( array( 'post_title' => 'Post B', 'post_status' => 'publish', 'post_type' => 'post' ) );

		$status = $this->indexer_service->get_indexing_status();
		$this->assertIsArray( $status );
		$this->assertArrayHasKey( 'total_posts', $status );
		$this->assertArrayHasKey( 'indexed', $status );
		$this->assertArrayHasKey( 'percent', $status );
		$this->assertGreaterThanOrEqual( 2, $status['total_posts'] );
	}

	/**
	 * Test enqueue_topic_for_indexing buffers and deduplicates topic IDs in the unified job payload.
	 */
	public function test_enqueue_topic_for_indexing() {
		$this->indexer_service->enqueue_topic_for_indexing( 101 );
		$this->indexer_service->enqueue_topic_for_indexing( 102 );
		$this->indexer_service->enqueue_topic_for_indexing( 101 ); // Duplicate

		$open_jobs = AIPS_Container::get_instance()->get_job_repository()->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$this->assertCount( 1, $open_jobs );
		$this->assertSame(
			array(
				array( 'type' => 'topic', 'id' => 101 ),
				array( 'type' => 'topic', 'id' => 102 ),
			),
			$open_jobs[0]->get_payload()['items']
		);
	}

	/**
	 * Test clear_index clears pending queues globally and selectively by object type.
	 */
	public function test_clear_index_clears_queues() {
		$this->indexer_service->enqueue_post_for_indexing( 201 );
		$this->indexer_service->enqueue_topic_for_indexing( 301 );

		$status = $this->indexer_service->get_queue_status();
		$this->assertSame( 2, $status['pending_count'] );

		$this->indexer_service->clear_index( 'post' );
		$after_post_clear = $this->indexer_service->get_queue_status();
		$this->assertSame( 1, $after_post_clear['pending_count'] );
		$this->assertSame( 0, $after_post_clear['pending_posts'] );
		$this->assertSame( 1, $after_post_clear['pending_topics'] );

		$this->indexer_service->clear_index();
		$after_full_clear = $this->indexer_service->get_queue_status();
		$this->assertSame( 0, $after_full_clear['pending_count'] );
		$this->assertFalse( $after_full_clear['is_running'] );
	}

	/**
	 * Test enqueue_post_for_indexing dispatches TYPE_CONTENT_INDEXER_QUEUE and schedules DEFAULT_TICK_HOOK.
	 */
	public function test_enqueue_post_dispatches_job_and_schedules_default_tick_hook() {
		$this->indexer_service->enqueue_post_for_indexing( 555 );

		$open_jobs = AIPS_Container::get_instance()->get_job_repository()->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$this->assertCount( 1, $open_jobs );
		$this->assertNotFalse( wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $open_jobs[0]->get_job_id() ) ) );
	}

	/**
	 * Test get_queue_status reports pending counts and worker state.
	 */
	public function test_get_queue_status() {
		$status = $this->indexer_service->get_queue_status();
		$this->assertSame( 0, $status['pending_count'] );
		$this->assertFalse( $status['is_running'] );

		$this->indexer_service->enqueue_posts_for_indexing( array( 1, 2, 3 ) );
		$this->indexer_service->enqueue_topics_for_indexing( array( 9 ) );

		$status = $this->indexer_service->get_queue_status();
		$this->assertSame( 4, $status['pending_count'] );
		$this->assertSame( 3, $status['pending_posts'] );
		$this->assertSame( 1, $status['pending_topics'] );
		$this->assertTrue( $status['is_running'] );
	}

	/**
	 * Test enqueue_topics_for_indexing buffers and deduplicates an array of topic IDs.
	 */
	public function test_enqueue_topics_for_indexing_batch() {
		$job_repo = AIPS_Container::get_instance()->get_job_repository();

		$this->indexer_service->enqueue_topics_for_indexing( array( 10, 20, 10, 30 ) );
		$jobs = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$this->assertCount( 1, $jobs );
		$this->assertSame( 3, $jobs[0]->get_total() );
		$this->assertSame(
			array(
				array( 'type' => 'topic', 'id' => 10 ),
				array( 'type' => 'topic', 'id' => 20 ),
				array( 'type' => 'topic', 'id' => 30 ),
			),
			$jobs[0]->get_payload()['items']
		);

		$this->indexer_service->enqueue_topics_for_indexing( array( 20, 40 ) );
		$jobs = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$this->assertCount( 1, $jobs );
		$this->assertSame( 4, $jobs[0]->get_total() );
		$this->assertSame(
			array(
				array( 'type' => 'topic', 'id' => 10 ),
				array( 'type' => 'topic', 'id' => 20 ),
				array( 'type' => 'topic', 'id' => 30 ),
				array( 'type' => 'topic', 'id' => 40 ),
			),
			$jobs[0]->get_payload()['items']
		);
	}

	/**
	 * Test enqueue_posts_for_indexing buffers and deduplicates an array of post IDs.
	 */
	public function test_enqueue_posts_for_indexing_batch() {
		$job_repo = AIPS_Container::get_instance()->get_job_repository();

		$this->indexer_service->enqueue_posts_for_indexing( array( 100, 200, 100, 300 ) );
		$jobs = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$this->assertCount( 1, $jobs );
		$this->assertSame( 3, $jobs[0]->get_total() );
		$this->assertSame(
			array(
				array( 'type' => 'post', 'id' => 100 ),
				array( 'type' => 'post', 'id' => 200 ),
				array( 'type' => 'post', 'id' => 300 ),
			),
			$jobs[0]->get_payload()['items']
		);

		$this->indexer_service->enqueue_posts_for_indexing( array( 200, 400 ) );
		$jobs = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$this->assertCount( 1, $jobs );
		$this->assertSame( 4, $jobs[0]->get_total() );
		$this->assertSame(
			array(
				array( 'type' => 'post', 'id' => 100 ),
				array( 'type' => 'post', 'id' => 200 ),
				array( 'type' => 'post', 'id' => 300 ),
				array( 'type' => 'post', 'id' => 400 ),
			),
			$jobs[0]->get_payload()['items']
		);
	}

	/**
	 * Test handle_job_slice preserves unattempted queue items when rate limit triggers early break.
	 */
	public function test_handle_job_slice_preserves_remainder_on_rate_limit() {
		update_option( 'aips_embeddings_scope', 'all' );

		$post1 = wp_insert_post( array(
			'post_title'   => 'Post 1',
			'post_content' => 'Alpha content 1',
			'post_status'  => 'publish',
			'post_type'    => 'post',
		) );
		$post2 = wp_insert_post( array(
			'post_title'   => 'Post 2',
			'post_content' => 'Alpha content 2',
			'post_status'  => 'publish',
			'post_type'    => 'post',
		) );
		$post3 = wp_insert_post( array(
			'post_title'   => 'Post 3',
			'post_content' => 'Alpha content 3',
			'post_status'  => 'publish',
			'post_type'    => 'post',
		) );

		// Create mock AI service that fails on the second call with rate_limit_exceeded
		$mock_ai_service = $this->createMock( AIPS_AI_Service_Interface::class );
		$calls = 0;
		$mock_ai_service->method( 'generate_embedding' )->willReturnCallback( function() use ( &$calls ) {
			$calls++;
			if ( $calls === 2 ) {
				return new WP_Error( 'rate_limit_exceeded', 'OpenAI rate limit reached' );
			}
			return array( 1.0, 0.0 );
		} );

		$container          = AIPS_Container::get_instance();
		$job_repo           = $container->get_job_repository();
		$job_manager        = $container->get_job_manager();
		$embeddings_service = new AIPS_Embeddings_Service( $mock_ai_service, new AIPS_Logger() );
		$indexer            = new AIPS_Content_Indexer_Service(
			$this->embeddings_repo,
			$this->relationships_repo,
			$embeddings_service,
			null,
			null,
			null,
			null,
			null,
			null,
			$job_repo,
			$job_manager
		);

		$prev_indexer = $container->has( AIPS_Content_Indexer_Service::class ) ? $container->make( AIPS_Content_Indexer_Service::class ) : null;
		$container->singleton( AIPS_Content_Indexer_Service::class, static function() use ( $indexer ) {
			return $indexer;
		} );

		try {
			$indexer->enqueue_posts_for_indexing( array( $post1, $post2, $post3 ) );
			$open_jobs = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
			$this->assertCount( 1, $open_jobs );
			$job_id = $open_jobs[0]->get_job_id();

			$before = AIPS_DateTime::now()->timestamp();
			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
			$job_manager->handle_tick( $job_id );

			$updated = $job_repo->find( $job_id );
			$this->assertNotNull( $updated );
			$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $updated->get_status() );
			$this->assertSame( 1, $updated->get_cursor_id() );
			$this->assertSame( 1, $updated->get_processed() );
			$this->assertGreaterThanOrEqual( $before + 60, $updated->get_next_run_at() );
			$this->assertNotNull( $this->embeddings_repo->get_by_post_id( $post1 ) );

			$status = $indexer->get_queue_status();
			$this->assertSame( 2, $status['pending_count'] );
			$this->assertSame( 2, $status['pending_posts'] );
		} finally {
			if ( $prev_indexer ) {
				$container->singleton( AIPS_Content_Indexer_Service::class, static function() use ( $prev_indexer ) {
					return $prev_indexer;
				} );
			} else {
				$container->forget( AIPS_Content_Indexer_Service::class );
			}
		}
	}

	/**
	 * Test pause/resume/clear lifecycle and concurrent enqueue while paused.
	 */
	public function test_concurrent_enqueue_and_pause_resume_cancel_lifecycle() {
		$container   = AIPS_Container::get_instance();
		$job_repo    = $container->get_job_repository();
		$job_manager = $container->get_job_manager();

		$this->indexer_service->enqueue_post_for_indexing( 101 );
		$open = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$this->assertCount( 1, $open );
		$job_id = $open[0]->get_job_id();

		$this->assertFalse( $this->indexer_service->is_queue_paused() );
		$this->indexer_service->set_queue_paused( true );
		$this->assertTrue( $this->indexer_service->is_queue_paused() );
		$this->assertFalse( wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );

		// Enqueuing while paused appends to the existing open job without unpausing it.
		$this->indexer_service->enqueue_topic_for_indexing( 202 );
		$this->assertTrue( $this->indexer_service->is_queue_paused() );
		$status = $this->indexer_service->get_queue_status();
		$this->assertSame( 2, $status['pending_count'] );
		$this->assertSame( 1, $status['pending_posts'] );
		$this->assertSame( 1, $status['pending_topics'] );
		$this->assertFalse( $status['is_running'] );

		// Handle tick is a no-op while paused.
		$job_manager->handle_tick( $job_id );
		$this->assertSame( 0, $job_repo->find( $job_id )->get_processed() );

		// Resume reschedules the job.
		$this->indexer_service->set_queue_paused( false );
		$this->assertFalse( $this->indexer_service->is_queue_paused() );
		$this->assertNotFalse( wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );

		// Clear cancels the job and unschedules its tick hook.
		$this->indexer_service->clear_queue();
		$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $job_repo->find( $job_id )->get_status() );
		$this->assertFalse( wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
		$this->assertSame( 0, $this->indexer_service->get_queue_status()['pending_count'] );
	}

	/**
	 * Challenge 1 regression: mid-slice clear_index('post') on a running job must tombstone
	 * matching tail entries without shifting indices so remaining topics are not skipped.
	 */
	public function test_clear_index_mid_slice_tombstones_running_job_and_indexes_remaining_topic() {
		update_option( 'aips_embeddings_scope', 'all' );
		update_option( 'aips_indexer_batch_size', 1 );

		$post1 = wp_insert_post( array(
			'post_title'   => 'Alpha Post 1',
			'post_content' => 'Alpha content 1',
			'post_status'  => 'publish',
			'post_type'    => 'post',
		) );
		$post2 = wp_insert_post( array(
			'post_title'   => 'Alpha Post 2',
			'post_content' => 'Alpha content 2',
			'post_status'  => 'publish',
			'post_type'    => 'post',
		) );

		$topics_repo = new AIPS_Author_Topics_Repository();
		$topic_id    = $topics_repo->create( array(
			'author_id'    => 1,
			'topic_title'  => 'Alpha Topic',
			'topic_prompt' => 'Alpha topic prompt',
			'status'       => 'approved',
		) );
		$this->assertGreaterThan( 0, $topic_id );

		$container = AIPS_Container::get_instance();
		$job_repo  = $container->get_job_repository();
		$job_mgr   = $container->get_job_manager();

		$indexer_ref     = null;
		$calls           = 0;
		$mock_ai_service = $this->createMock( AIPS_AI_Service_Interface::class );
		$mock_ai_service->method( 'generate_embedding' )->willReturnCallback( function() use ( &$calls, &$indexer_ref ) {
			$calls++;
			if ( 1 === $calls && $indexer_ref ) {
				// Simulate concurrent clear_index('post') while Tick 1 is actively running post1.
				$indexer_ref->clear_index( 'post' );
			}
			return array( 1.0, 0.0 );
		} );

		$embeddings_service = new AIPS_Embeddings_Service( $mock_ai_service, new AIPS_Logger() );
		$indexer            = new AIPS_Content_Indexer_Service(
			$this->embeddings_repo,
			$this->relationships_repo,
			$embeddings_service,
			null,
			null,
			null,
			$topics_repo,
			null,
			null,
			$job_repo,
			$job_mgr
		);
		$indexer_ref = $indexer;

		$prev_indexer = $container->has( AIPS_Content_Indexer_Service::class ) ? $container->make( AIPS_Content_Indexer_Service::class ) : null;
		$container->singleton( AIPS_Content_Indexer_Service::class, static function() use ( $indexer ) {
			return $indexer;
		} );

		try {
			$indexer->enqueue_posts_for_indexing( array( $post1, $post2 ) );
			$indexer->enqueue_topic_for_indexing( $topic_id );

			$open = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
			$this->assertCount( 1, $open );
			$job_id = $open[0]->get_job_id();

			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
			$job_mgr->handle_tick( $job_id );

			$after_tick1 = $job_repo->find( $job_id );
			$this->assertNotNull( $after_tick1 );
			$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $after_tick1->get_status() );
			$this->assertSame( 1, $after_tick1->get_cursor_id() );
			$this->assertSame( 1, $after_tick1->get_processed() );
			$this->assertSame(
				array(
					array( 'type' => 'cleared', 'id' => 0 ),
					array( 'type' => 'cleared', 'id' => 0 ),
					array( 'type' => 'topic', 'id' => $topic_id ),
				),
				$after_tick1->get_payload()['items']
			);

			$status = $indexer->get_queue_status();
			$this->assertSame( 1, $status['pending_count'] );
			$this->assertSame( 0, $status['pending_posts'] );
			$this->assertSame( 1, $status['pending_topics'] );

			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
			$job_mgr->handle_tick( $job_id );

			$after_tick2 = $job_repo->find( $job_id );
			$this->assertNotNull( $after_tick2 );
			$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $after_tick2->get_status() );
			$this->assertSame( 2, $after_tick2->get_processed() );
			$this->assertNotNull( $this->embeddings_repo->get_by_object( 'topic', $topic_id ), 'Topic behind cleared posts must still be indexed.' );
			$this->assertNull( $this->embeddings_repo->get_by_post_id( $post1 ), 'In-flight post1 must not be persisted after clear_index(post).' );
			$this->assertNull( $this->embeddings_repo->get_by_post_id( $post2 ), 'Cleared post2 must not be indexed.' );
			$this->assertSame( 0, $indexer->get_queue_status()['pending_count'] );
		} finally {
			if ( $prev_indexer ) {
				$container->singleton( AIPS_Content_Indexer_Service::class, static function() use ( $prev_indexer ) {
					return $prev_indexer;
				} );
			} else {
				$container->forget( AIPS_Content_Indexer_Service::class );
			}
		}
	}

	/**
	 * Test clear_index('post') cancels a running job when no non-cleared items of other types remain.
	 */
	public function test_clear_index_cancels_running_job_when_no_other_type_remains() {
		$container = AIPS_Container::get_instance();
		$job_repo  = $container->get_job_repository();

		$this->indexer_service->enqueue_posts_for_indexing( array( 101, 102 ) );
		$open   = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$job_id = $open[0]->get_job_id();

		$job_repo->update( $job_id, array( 'status' => AIPS_Job_Record::STATUS_RUNNING ) );

		$this->indexer_service->clear_index( 'post' );

		$updated = $job_repo->find( $job_id );
		$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $updated->get_status() );
		$this->assertSame( 0, $this->indexer_service->get_queue_status()['pending_count'] );
	}

	/**
	 * Test sequential clear_index('post') at cursor > 0 compacts tail items while preserving prefix.
	 */
	public function test_clear_index_sequential_at_cursor_gt_zero() {
		$container = AIPS_Container::get_instance();
		$job_repo  = $container->get_job_repository();

		$this->indexer_service->enqueue_posts_for_indexing( array( 1, 2 ) );
		$this->indexer_service->enqueue_topic_for_indexing( 10 );

		$open   = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$job_id = $open[0]->get_job_id();
		$job_repo->update( $job_id, array( 'cursor_id' => 1 ) );

		$this->indexer_service->clear_index( 'post' );

		$updated = $job_repo->find( $job_id );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $updated->get_status() );
		$this->assertSame( 2, $updated->get_total() );
		$this->assertSame(
			array(
				array( 'type' => 'post', 'id' => 1 ),
				array( 'type' => 'topic', 'id' => 10 ),
			),
			$updated->get_payload()['items']
		);

		$status = $this->indexer_service->get_queue_status();
		$this->assertSame( 1, $status['pending_count'] );
		$this->assertSame( 0, $status['pending_posts'] );
		$this->assertSame( 1, $status['pending_topics'] );
	}

	/**
	 * Test enqueue_typed_items re-enqueues items below cursor, deduplicates tail, and ignores cleared tombstones.
	 */
	public function test_enqueue_typed_items_reenqueues_below_cursor_and_ignores_cleared_tombstones() {
		$container = AIPS_Container::get_instance();
		$job_repo  = $container->get_job_repository();

		$this->indexer_service->enqueue_posts_for_indexing( array( 1, 2 ) );
		$open   = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$job_id = $open[0]->get_job_id();

		$payload          = $open[0]->get_payload();
		$payload['items'] = array(
			array( 'type' => 'post', 'id' => 1 ),
			array( 'type' => 'post', 'id' => 2 ),
			array( 'type' => 'cleared', 'id' => 0 ),
		);
		$job_repo->update( $job_id, array(
			'cursor_id' => 1,
			'payload'   => $payload,
			'total'     => 3,
		) );

		$this->indexer_service->enqueue_posts_for_indexing( array( 1, 2, 3 ) );

		$updated = $job_repo->find( $job_id );
		$this->assertSame( 5, $updated->get_total() );
		$this->assertSame(
			array(
				array( 'type' => 'post', 'id' => 1 ),
				array( 'type' => 'post', 'id' => 2 ),
				array( 'type' => 'cleared', 'id' => 0 ),
				array( 'type' => 'post', 'id' => 1 ),
				array( 'type' => 'post', 'id' => 3 ),
			),
			$updated->get_payload()['items']
		);
	}

	/**
	 * Test mid-slice concurrent enqueue is preserved when handle_job_slice completes a batch.
	 */
	public function test_handle_job_slice_preserves_mid_slice_concurrent_enqueue() {
		update_option( 'aips_embeddings_scope', 'all' );
		update_option( 'aips_indexer_batch_size', 1 );

		$post1 = wp_insert_post( array( 'post_title' => 'Alpha 1', 'post_content' => 'Alpha 1', 'post_status' => 'publish', 'post_type' => 'post' ) );
		$post2 = wp_insert_post( array( 'post_title' => 'Alpha 2', 'post_content' => 'Alpha 2', 'post_status' => 'publish', 'post_type' => 'post' ) );
		$post3 = wp_insert_post( array( 'post_title' => 'Alpha 3', 'post_content' => 'Alpha 3', 'post_status' => 'publish', 'post_type' => 'post' ) );

		$container   = AIPS_Container::get_instance();
		$job_repo    = $container->get_job_repository();
		$job_manager = $container->get_job_manager();

		$indexer_ref     = null;
		$calls           = 0;
		$mock_ai_service = $this->createMock( AIPS_AI_Service_Interface::class );
		$mock_ai_service->method( 'generate_embedding' )->willReturnCallback( function() use ( &$calls, &$indexer_ref, $post3 ) {
			$calls++;
			if ( 1 === $calls && $indexer_ref ) {
				$indexer_ref->enqueue_posts_for_indexing( array( $post3 ) );
			}
			return array( 1.0, 0.0 );
		} );

		$embeddings_service = new AIPS_Embeddings_Service( $mock_ai_service, new AIPS_Logger() );
		$indexer            = new AIPS_Content_Indexer_Service(
			$this->embeddings_repo,
			$this->relationships_repo,
			$embeddings_service,
			null,
			null,
			null,
			null,
			null,
			null,
			$job_repo,
			$job_manager
		);
		$indexer_ref = $indexer;

		$prev_indexer = $container->has( AIPS_Content_Indexer_Service::class ) ? $container->make( AIPS_Content_Indexer_Service::class ) : null;
		$container->singleton( AIPS_Content_Indexer_Service::class, static function() use ( $indexer ) {
			return $indexer;
		} );

		try {
			$indexer->enqueue_posts_for_indexing( array( $post1, $post2 ) );
			$open   = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
			$job_id = $open[0]->get_job_id();

			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
			$job_manager->handle_tick( $job_id );

			$updated = $job_repo->find( $job_id );
			$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $updated->get_status() );
			$this->assertSame( 1, $updated->get_cursor_id() );
			$this->assertSame( 3, $updated->get_total() );
			$this->assertSame( 2, $indexer->get_queue_status()['pending_count'] );
		} finally {
			if ( $prev_indexer ) {
				$container->singleton( AIPS_Content_Indexer_Service::class, static function() use ( $prev_indexer ) {
					return $prev_indexer;
				} );
			} else {
				$container->forget( AIPS_Content_Indexer_Service::class );
			}
		}
	}

	/**
	 * Test handle_job_slice re-reads payload before completing when the loaded job is exhausted.
	 */
	public function test_handle_job_slice_rereads_payload_before_complete() {
		update_option( 'aips_embeddings_scope', 'all' );
		update_option( 'aips_indexer_batch_size', 1 );

		$post1 = wp_insert_post( array( 'post_title' => 'Alpha 1', 'post_content' => 'Alpha 1', 'post_status' => 'publish', 'post_type' => 'post' ) );
		$post2 = wp_insert_post( array( 'post_title' => 'Alpha 2', 'post_content' => 'Alpha 2', 'post_status' => 'publish', 'post_type' => 'post' ) );
		$post3 = wp_insert_post( array( 'post_title' => 'Alpha 3', 'post_content' => 'Alpha 3', 'post_status' => 'publish', 'post_type' => 'post' ) );

		$container   = AIPS_Container::get_instance();
		$job_repo    = $container->get_job_repository();
		$job_manager = $container->get_job_manager();

		$mock_ai_service = $this->createMock( AIPS_AI_Service_Interface::class );
		$mock_ai_service->method( 'generate_embedding' )->willReturn( array( 1.0, 0.0 ) );

		$indexer = new AIPS_Content_Indexer_Service(
			$this->embeddings_repo,
			$this->relationships_repo,
			new AIPS_Embeddings_Service( $mock_ai_service, new AIPS_Logger() ),
			null,
			null,
			null,
			null,
			null,
			null,
			$job_repo,
			$job_manager
		);

		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'aips_jobs' );
		wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );

		$indexer->enqueue_posts_for_indexing( array( $post1 ) );
		$open   = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$job_id = $open[0]->get_job_id();
		$job_repo->update( $job_id, array( 'cursor_id' => 1 ) );

		$stale = $job_repo->find( $job_id );
		$this->assertSame( 1, $stale->get_cursor_id() );
		$this->assertCount( 1, $stale->get_payload()['items'] );

		$indexer->enqueue_posts_for_indexing( array( $post2, $post3 ) );

		$result = $indexer->handle_job_slice( new AIPS_Job_Context( $stale ) );

		$this->assertFalse( $result->is_complete() );
		$this->assertSame( 1, $result->get_processed_count() );
		$this->assertSame( 2, $result->get_next_cursor() );
	}

	public function test_handle_job_slice_retries_when_embeddings_are_disabled() {
		update_option( 'aips_embeddings_scope', 'all' );

		$post_id = wp_insert_post( array(
			'post_title'   => 'Alpha queued while disabled',
			'post_content' => 'Alpha content',
			'post_status'  => 'publish',
			'post_type'    => 'post',
		) );

		$container   = AIPS_Container::get_instance();
		$job_repo    = $container->get_job_repository();
		$job_manager = $container->get_job_manager();

		$mock_ai_service = $this->createMock( AIPS_AI_Service_Interface::class );
		$mock_ai_service->method( 'generate_embedding' )->willReturn( array( 1.0, 0.0 ) );

		$enabled_config = AIPS_Config::get_instance();
		$enabled_config->set_option( 'aips_embeddings_enabled', true );
		$indexer = new AIPS_Content_Indexer_Service(
			$this->embeddings_repo,
			$this->relationships_repo,
			new AIPS_Embeddings_Service( $mock_ai_service, new AIPS_Logger(), $enabled_config ),
			null,
			null,
			null,
			null,
			null,
			null,
			$job_repo,
			$job_manager
		);

		$prev_indexer = $container->has( AIPS_Content_Indexer_Service::class ) ? $container->make( AIPS_Content_Indexer_Service::class ) : null;
		$container->singleton( AIPS_Content_Indexer_Service::class, static function() use ( $indexer ) {
			return $indexer;
		} );

		try {
			$indexer->enqueue_posts_for_indexing( array( $post_id ) );
			$open   = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
			$this->assertCount( 1, $open );
			$job_id = $open[0]->get_job_id();

			$disabled_config = AIPS_Config::get_instance();
			$disabled_config->set_option( 'aips_embeddings_enabled', false );
			$disabled_indexer = new AIPS_Content_Indexer_Service(
				$this->embeddings_repo,
				$this->relationships_repo,
				new AIPS_Embeddings_Service( $mock_ai_service, new AIPS_Logger(), $disabled_config ),
				null,
				null,
				$disabled_config,
				null,
				null,
				null,
				$job_repo,
				$job_manager
			);

			$before = AIPS_DateTime::now()->timestamp();
			$result = $disabled_indexer->handle_job_slice( new AIPS_Job_Context( $job_repo->find( $job_id ) ) );

			$this->assertFalse( $result->is_failed() );
			$this->assertFalse( $result->is_complete() );
			$this->assertSame( 0, $result->get_processed_count() );
			$this->assertSame( 60, $result->get_retry_delay() );

			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
			$container->singleton( AIPS_Content_Indexer_Service::class, static function() use ( $disabled_indexer ) {
				return $disabled_indexer;
			} );
			$job_manager->handle_tick( $job_id );

			$waiting = $job_repo->find( $job_id );
			$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $waiting->get_status() );
			$this->assertGreaterThanOrEqual( $before + 60, $waiting->get_next_run_at() );
			$this->assertNull( $this->embeddings_repo->get_by_post_id( $post_id ) );
			$this->assertCount( 1, $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE ) );

			$enabled_config->set_option( 'aips_embeddings_enabled', true );
			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
			$container->singleton( AIPS_Content_Indexer_Service::class, static function() use ( $indexer ) {
				return $indexer;
			} );
			$job_manager->handle_tick( $job_id );

			$done = $job_repo->find( $job_id );
			$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $done->get_status() );
			$this->assertNotNull( $this->embeddings_repo->get_by_post_id( $post_id ) );
		} finally {
			AIPS_Config::get_instance()->set_option( 'aips_embeddings_enabled', true );
			if ( $prev_indexer ) {
				$container->singleton( AIPS_Content_Indexer_Service::class, static function() use ( $prev_indexer ) {
					return $prev_indexer;
				} );
			} else {
				$container->forget( AIPS_Content_Indexer_Service::class );
			}
		}
	}

	public function test_clear_index_mid_slice_with_large_batch_stops_subsequent_posts_and_skips_relationships() {
		update_option( 'aips_embeddings_scope', 'all' );
		update_option( 'aips_indexer_batch_size', 10 );

		$post1 = wp_insert_post( array( 'post_title' => 'Alpha Post 1', 'post_content' => 'Alpha content 1', 'post_status' => 'publish', 'post_type' => 'post' ) );
		$post2 = wp_insert_post( array( 'post_title' => 'Alpha Post 2', 'post_content' => 'Alpha content 2', 'post_status' => 'publish', 'post_type' => 'post' ) );

		$topics_repo = new AIPS_Author_Topics_Repository();
		$topic_id    = $topics_repo->create( array(
			'author_id'    => 1,
			'topic_title'  => 'Alpha Topic',
			'topic_prompt' => 'Alpha topic prompt',
			'status'       => 'approved',
		) );

		$container   = AIPS_Container::get_instance();
		$job_repo    = $container->get_job_repository();
		$job_mgr     = $container->get_job_manager();
		$indexer_ref = null;
		$calls       = 0;

		$mock_ai_service = $this->createMock( AIPS_AI_Service_Interface::class );
		$mock_ai_service->method( 'generate_embedding' )->willReturnCallback( function() use ( &$calls, &$indexer_ref ) {
			$calls++;
			if ( 1 === $calls && $indexer_ref ) {
				$indexer_ref->clear_index( 'post' );
			}
			return array( 1.0, 0.0 );
		} );

		$indexer = new AIPS_Content_Indexer_Service(
			$this->embeddings_repo,
			$this->relationships_repo,
			new AIPS_Embeddings_Service( $mock_ai_service, new AIPS_Logger() ),
			null,
			null,
			null,
			$topics_repo,
			null,
			null,
			$job_repo,
			$job_mgr
		);
		$indexer_ref = $indexer;

		$prev_indexer = $container->has( AIPS_Content_Indexer_Service::class ) ? $container->make( AIPS_Content_Indexer_Service::class ) : null;
		$container->singleton( AIPS_Content_Indexer_Service::class, static function() use ( $indexer ) {
			return $indexer;
		} );

		try {
			$indexer->enqueue_posts_for_indexing( array( $post1, $post2 ) );
			$indexer->enqueue_topic_for_indexing( $topic_id );
			$job_id = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE )[0]->get_job_id();

			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
			$job_mgr->handle_tick( $job_id );

			$done = $job_repo->find( $job_id );
			$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $done->get_status() );
			$this->assertSame( 2, $calls, 'post2 must be skipped via live tombstone refresh while topic still embeds.' );
			$this->assertNull( $this->embeddings_repo->get_by_post_id( $post1 ) );
			$this->assertNull( $this->embeddings_repo->get_by_post_id( $post2 ) );
			$this->assertNotNull( $this->embeddings_repo->get_by_object( 'topic', $topic_id ) );
		} finally {
			if ( $prev_indexer ) {
				$container->singleton( AIPS_Content_Indexer_Service::class, static function() use ( $prev_indexer ) {
					return $prev_indexer;
				} );
			} else {
				$container->forget( AIPS_Content_Indexer_Service::class );
			}
		}
	}

	public function test_legacy_queue_options_and_paused_flag_are_migrated_on_upgrade() {
		$container = AIPS_Container::get_instance();
		$job_repo  = $container->get_job_repository();

		update_option( AIPS_Content_Indexer_Service::LEGACY_POST_QUEUE_OPTION, array( 101, 102 ), false );
		update_option( AIPS_Content_Indexer_Service::LEGACY_TOPIC_QUEUE_OPTION, array( 301 ), false );
		update_option( AIPS_Content_Indexer_Service::QUEUE_PAUSED_OPTION, 1, false );
		wp_schedule_single_event( time() + 120, 'aips_process_pending_indexer_queue' );

		$status = $this->indexer_service->get_queue_status();
		$this->assertSame( 3, $status['pending_count'] );
		$this->assertSame( 2, $status['pending_posts'] );
		$this->assertSame( 1, $status['pending_topics'] );
		$this->assertFalse( $status['is_running'] );
		$this->assertTrue( $this->indexer_service->is_queue_paused() );

		$this->assertNull( get_option( AIPS_Content_Indexer_Service::LEGACY_POST_QUEUE_OPTION, null ) );
		$this->assertNull( get_option( AIPS_Content_Indexer_Service::LEGACY_TOPIC_QUEUE_OPTION, null ) );
		$this->assertNull( get_option( AIPS_Content_Indexer_Service::QUEUE_PAUSED_OPTION, null ) );
		$this->assertFalse( wp_next_scheduled( 'aips_process_pending_indexer_queue' ) );

		$open = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$this->assertCount( 1, $open );
		$this->assertSame( AIPS_Job_Record::STATUS_PAUSED, $open[0]->get_status() );
	}

	public function test_enqueue_reschedules_unscheduled_pending_queue_job() {
		$container = AIPS_Container::get_instance();
		$job_repo  = $container->get_job_repository();
		$registry  = $container->get_job_registry();

		$fail_first = true;
		$backend    = $this->createMock( AIPS_Cron_Backend_Interface::class );
		$backend->method( 'schedule_single' )->willReturnCallback( function( $ts, $hook, $args ) use ( &$fail_first ) {
			if ( $fail_first ) {
				$fail_first = false;
				return false;
			}
			return wp_schedule_single_event( $ts, $hook, $args );
		} );
		$backend->method( 'next_scheduled' )->willReturnCallback( function( $hook, $args ) {
			return wp_next_scheduled( $hook, $args );
		} );

		$manager = new AIPS_Job_Manager( $registry, $job_repo, null, null, $backend );
		$indexer = new AIPS_Content_Indexer_Service(
			$this->embeddings_repo,
			$this->relationships_repo,
			null,
			null,
			null,
			null,
			null,
			null,
			$backend,
			$job_repo,
			$manager
		);

		$indexer->enqueue_post_for_indexing( 501 );
		$open = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE );
		$this->assertCount( 1, $open );
		$job_id = $open[0]->get_job_id();
		$this->assertFalse( wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );

		// Subsequent enqueue must reschedule the stranded pending job.
		$indexer->enqueue_post_for_indexing( 502 );
		$this->assertNotFalse( wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
		$this->assertSame( 2, $job_repo->find( $job_id )->get_total() );
	}

	public function test_compare_and_swap_guards_concurrent_enqueue_and_selective_clear() {
		$container = AIPS_Container::get_instance();
		$job_repo  = $container->get_job_repository();

		$this->indexer_service->enqueue_post_for_indexing( 701 );
		$snapshot = $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE )[0];
		$job_id   = $snapshot->get_job_id();

		// Simulate a concurrent topic enqueue modifying payload_json after $snapshot was read.
		$this->indexer_service->enqueue_topic_for_indexing( 801 );

		// Stale compare_and_cancel from a racing clear_index('post') must match 0 rows instead of cancelling the topic.
		$cancelled = $job_repo->compare_and_cancel(
			$job_id,
			$snapshot->get_status(),
			$snapshot->get_cursor_id(),
			$snapshot->get_payload_json()
		);
		$this->assertSame( 0, $cancelled );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $job_repo->find( $job_id )->get_status() );

		// Running clear_index('post') now preserves the concurrently appended topic.
		$this->indexer_service->clear_index( 'post' );
		$after = $job_repo->find( $job_id );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $after->get_status() );
		$this->assertSame( array( array( 'type' => 'topic', 'id' => 801 ) ), $after->get_payload()['items'] );

		// Verify container->forget() removes a temporary singleton binding when none existed prior.
		$container->forget( 'test.temp_binding' );
		$this->assertFalse( $container->has( 'test.temp_binding' ) );
		$container->singleton( 'test.temp_binding', static function() {
			return new stdClass();
		} );
		$this->assertTrue( $container->has( 'test.temp_binding' ) );
		$container->forget( 'test.temp_binding' );
		$this->assertFalse( $container->has( 'test.temp_binding' ) );
	}
}

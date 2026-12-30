<?php
/**
 * Tests for AIPS_Background_Processes_Controller.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Background_Processes_Controller extends WP_UnitTestCase {

	/** @var AIPS_Background_Processes_Controller */
	private $controller;

	/** @var AIPS_Job_Manager */
	private $job_manager;

	/** @var AIPS_Job_Repository */
	private $job_repo;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();

		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'aips_jobs' );

		$container          = AIPS_Container::get_instance();
		$this->job_manager  = $container->get_job_manager();
		$this->job_repo     = $container->get_job_repository();
		$this->controller   = new AIPS_Background_Processes_Controller( $this->job_manager, $this->job_repo );
	}

	public function tearDown(): void {
		$this->controller->flush_summary();
		parent::tearDown();
	}

	public function test_snapshots_cover_all_nine_processes() {
		$snapshots = $this->controller->get_snapshots();

		$this->assertCount( 9, $snapshots );
		$keys = wp_list_pluck( $snapshots, 'key' );

		$this->assertContains( 'internal_links_indexing', $keys );
		$this->assertContains( 'content_indexer_queue', $keys );
		$this->assertContains( 'link_index_scan', $keys );
		$this->assertContains( 'relationships_recompute', $keys );
		$this->assertContains( 'author_topic_embeddings', $keys );
		$this->assertContains( 'bulk_generation', $keys );
		$this->assertContains( AIPS_Affiliate_Scan_Process::KEY, $keys );
		$this->assertContains( AIPS_Affiliate_Url_Replace_Process::KEY, $keys );
		$this->assertContains( AIPS_Deal_Expiration_Service::KEY, $keys );
	}

	public function test_affiliate_process_snapshots_cover_idle_running_paused_and_recent_runs() {
		$scan_key     = AIPS_Affiliate_Scan_Process::KEY;
		$replace_key  = AIPS_Affiliate_Url_Replace_Process::KEY;
		$scan_type    = AIPS_Job_Registry::TYPE_AFFILIATE_LINKS_SCAN;
		$replace_type = AIPS_Job_Registry::TYPE_AFFILIATE_URL_REPLACE;

		$idle_scan = $this->controller->get_snapshot( $scan_key );
		$this->assertSame( 'idle', $idle_scan['status'] );
		$this->assertFalse( $idle_scan['can_start'] );

		$scan_job_id = $this->job_manager->dispatch( $scan_type, array(), array( 'total' => 12 ) );
		$running     = $this->controller->get_snapshot( $scan_key );
		$this->assertSame( 'running', $running['status'] );
		$this->assertSame( 12, $running['total'] );
		$this->assertSame( $scan_job_id, $running['run_id'] );
		$this->assertFalse( $running['can_pause'] );
		$this->assertFalse( $running['can_cancel'] );

		$this->assertTrue( $this->job_manager->pause( $scan_job_id ) );
		$paused = $this->controller->get_snapshot( $scan_key );
		$this->assertSame( 'paused', $paused['status'] );

		$replace_record = $this->job_manager->dispatch_sync(
			$replace_type,
			array( 'old_url' => 'https://example.com/old', 'new_url' => 'https://example.com/new' ),
			array( 'total' => 4 )
		);
		$replace = $this->controller->get_snapshot( $replace_key );
		$this->assertSame( 'idle', $replace['status'] );
		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $replace['last_status'] );
		$this->assertSame( $replace_record->get_status(), $replace['last_status'] );
		$this->assertGreaterThan( 0, $replace['last_finished_at'] );
	}

	public function test_affiliate_snapshots_are_available_in_summary_and_heartbeat() {
		$summary = $this->controller->get_summary();
		$keys    = wp_list_pluck( $summary, 'key' );
		$this->assertContains( AIPS_Affiliate_Scan_Process::KEY, $keys );
		$this->assertContains( AIPS_Affiliate_Url_Replace_Process::KEY, $keys );

		$payload = $this->controller->get_heartbeat_payload();
		$keys    = wp_list_pluck( $payload['processes'], 'key' );
		$this->assertContains( AIPS_Affiliate_Scan_Process::KEY, $keys );
		$this->assertContains( AIPS_Affiliate_Url_Replace_Process::KEY, $keys );
	}

	public function test_filter_active_and_status_labels() {
		$labels = AIPS_Background_Processes_Controller::get_status_labels();
		$this->assertArrayHasKey( 'idle', $labels );
		$this->assertArrayHasKey( 'running', $labels );
		$this->assertArrayHasKey( 'paused', $labels );

		$this->assertTrue( AIPS_Background_Processes_Controller::is_active_status( 'running' ) );
		$this->assertTrue( AIPS_Background_Processes_Controller::is_active_status( 'cooldown' ) );
		$this->assertTrue( AIPS_Background_Processes_Controller::is_active_status( 'waiting_quota' ) );
		$this->assertFalse( AIPS_Background_Processes_Controller::is_active_status( 'idle' ) );
		$this->assertFalse( AIPS_Background_Processes_Controller::is_active_status( 'paused' ) );

		$filtered = AIPS_Background_Processes_Controller::filter_active( array(
			array( 'key' => 'a', 'is_active' => true ),
			array( 'key' => 'b', 'is_active' => false ),
		) );
		$this->assertCount( 1, $filtered );
		$this->assertSame( 'a', $filtered[0]['key'] );
	}

	public function test_process_directory_maps_processes_to_job_types() {
		$directory = $this->controller->get_process_directory();
		$snapshots = $this->controller->get_snapshots();

		// Same processes, same labels as the snapshot table.
		$this->assertSame( wp_list_pluck( $snapshots, 'label', 'key' ), wp_list_pluck( $directory, 'label' ) );

		$this->assertSame( array(), $directory['content_indexer_queue']['job_types'] );
		$this->assertContains( AIPS_Link_Index_Service::BACKFILL_JOB_TYPE, $directory['link_index_scan']['job_types'] );
		$this->assertSame( array( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS ), $directory['author_topic_embeddings']['job_types'] );
		$this->assertSame(
			AIPS_Background_Processes_Controller::get_bulk_generation_job_types(),
			$directory['bulk_generation']['job_types']
		);
		$this->assertSame( array( AIPS_Job_Registry::TYPE_AFFILIATE_LINKS_SCAN ), $directory[ AIPS_Affiliate_Scan_Process::KEY ]['job_types'] );
		$this->assertSame( array( AIPS_Job_Registry::TYPE_AFFILIATE_URL_REPLACE ), $directory[ AIPS_Affiliate_Url_Replace_Process::KEY ]['job_types'] );
		$this->assertSame( array( AIPS_Job_Registry::TYPE_OFFER_EXPIRATION ), $directory[ AIPS_Deal_Expiration_Service::KEY ]['job_types'] );
	}

	public function test_offer_expiration_is_listed_started_paused_resumed_and_stopped() {
		$key = AIPS_Deal_Expiration_Service::KEY;

		// Nothing is due yet, so the process is idle and cannot be started.
		$idle = $this->controller->get_snapshot( $key );
		$this->assertSame( 'idle', $idle['status'] );
		$this->assertFalse( $idle['can_start'] );
		$this->assertFalse( $idle['uses_ai'] );

		$nothing = $this->controller->control( $key, AIPS_Background_Processes_Controller::ACTION_START );
		$this->assertWPError( $nothing );
		$this->assertSame( 'aips_bg_nothing_to_do', $nothing->get_error_code() );

		// One published deal whose expiry has passed.
		$deal = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $deal, AIPS_Deal_Expiration_Service::META_EXPIRES, '2020-01-01 00:00:00' );

		$ready = $this->controller->get_snapshot( $key );
		$this->assertSame( 'idle', $ready['status'] );
		$this->assertTrue( $ready['can_start'] );
		$this->assertSame( 1, (int) $ready['total'] );

		$estimate = $this->controller->get_estimate( $key );
		$this->assertSame( 1, (int) $estimate['items'] );
		$this->assertSame( 0, (int) $estimate['ai_calls'] );

		// Start, then pause and resume like every other job.
		$running = $this->controller->control( $key, AIPS_Background_Processes_Controller::ACTION_START );
		$this->assertIsArray( $running );
		$this->assertSame( 'running', $running['status'] );
		$this->assertTrue( $running['can_pause'] );
		$this->assertTrue( $running['can_cancel'] );

		$again = $this->controller->control( $key, AIPS_Background_Processes_Controller::ACTION_START );
		$this->assertWPError( $again );
		$this->assertSame( 'aips_bg_already_open', $again->get_error_code() );

		$paused = $this->controller->control( $key, AIPS_Background_Processes_Controller::ACTION_PAUSE );
		$this->assertSame( 'paused', $paused['status'] );
		$this->assertTrue( $paused['can_resume'] );
		$this->assertFalse( $paused['can_pause'] );

		// The admin bar reads the same summary.
		$this->controller->flush_summary();
		$summary = wp_list_pluck( $this->controller->get_summary(), 'status', 'key' );
		$this->assertSame( 'paused', $summary[ $key ] );

		// A paused job also holds back the hourly run.
		$hourly = ( new AIPS_Deal_Expiration_Service() )->run_scheduled();
		$this->assertSame( 'already_open', $hourly['status'] );

		$resumed = $this->controller->control( $key, AIPS_Background_Processes_Controller::ACTION_RESUME );
		$this->assertSame( 'running', $resumed['status'] );

		$stopped = $this->controller->control( $key, AIPS_Background_Processes_Controller::ACTION_CANCEL );
		$this->assertSame( 'idle', $stopped['status'] );
		$this->assertSame( '', get_post_meta( $deal, AIPS_Deal_Expiration_Service::META_EXPIRED_AT, true ) );
	}

	public function test_bulk_generation_job_types_are_filterable_and_sanitized() {
		$filter = function ( $types ) {
			$types[] = 'Custom Bulk Type';
			$types[] = 'bulk_post_generation';
			return $types;
		};
		add_filter( 'aips_bulk_generation_job_types', $filter );

		$types = AIPS_Background_Processes_Controller::get_bulk_generation_job_types();

		remove_filter( 'aips_bulk_generation_job_types', $filter );

		$this->assertContains( 'custombulktype', $types );
		$this->assertSame( count( $types ), count( array_unique( $types ) ) );
	}

	public function test_heartbeat_payload_structure() {
		$payload = $this->controller->get_heartbeat_payload();

		$this->assertArrayHasKey( 'processes', $payload );
		$this->assertArrayHasKey( 'jobs', $payload );
		$this->assertArrayHasKey( 'active_count', $payload );
		$this->assertArrayHasKey( 'server_time', $payload );
	}

	public function test_control_pause_resume_cancel_flow() {
		$job_id = $this->job_manager->dispatch(
			AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE,
			array( 'mode' => 'missing' ),
			array( 'total' => 5 )
		);

		$snap = $this->controller->get_snapshot( 'relationships_recompute' );
		$this->assertSame( 'running', $snap['status'] );
		$this->assertTrue( $snap['can_pause'] );

		// Pause
		$paused_snap = $this->controller->control( 'relationships_recompute', AIPS_Background_Processes_Controller::ACTION_PAUSE );
		$this->assertIsArray( $paused_snap );
		$this->assertSame( 'paused', $paused_snap['status'] );
		$this->assertTrue( $paused_snap['can_resume'] );

		// Resume
		$resumed_snap = $this->controller->control( 'relationships_recompute', AIPS_Background_Processes_Controller::ACTION_RESUME );
		$this->assertIsArray( $resumed_snap );
		$this->assertSame( 'running', $resumed_snap['status'] );

		// Cancel
		$cancelled_snap = $this->controller->control( 'relationships_recompute', AIPS_Background_Processes_Controller::ACTION_CANCEL );
		$this->assertIsArray( $cancelled_snap );
		$this->assertSame( 'idle', $cancelled_snap['status'] );
	}

	public function test_bulk_generation_snapshot_and_controls() {
		$job_id = $this->job_manager->dispatch_batch(
			'bulk_post_generation',
			array( 1, 2, 3, 4 ),
			array( 'batch_size' => 2 )
		);

		$snap = $this->controller->get_snapshot( 'bulk_generation' );
		$this->assertSame( 'running', $snap['status'] );
		$this->assertSame( 4, $snap['total'] );
		$this->assertTrue( $snap['can_pause'] );

		$this->controller->control( 'bulk_generation', AIPS_Background_Processes_Controller::ACTION_PAUSE );
		$paused_snap = $this->controller->get_snapshot( 'bulk_generation' );
		$this->assertSame( 'paused', $paused_snap['status'] );

		$this->controller->control( 'bulk_generation', AIPS_Background_Processes_Controller::ACTION_CANCEL );
		$idle_snap = $this->controller->get_snapshot( 'bulk_generation' );
		$this->assertSame( 'idle', $idle_snap['status'] );
	}

	public function test_bulk_generation_remains_visible_and_controllable_beyond_100_newer_jobs() {
		$now         = time();
		$bulk_job_id = wp_generate_uuid4();
		$this->job_repo->insert( array(
			'job_id'     => $bulk_job_id,
			'job_type'   => 'bulk_post_generation',
			'group_name' => AIPS_Job_Registry::GROUP_BULK_BATCH,
			'status'     => AIPS_Job_Record::STATUS_RUNNING,
			'total'      => 10,
			'processed'  => 3,
			'created_at' => $now - 500,
			'updated_at' => $now - 500,
		) );

		// Insert 105 newer completed jobs to push the bulk job past a naive LIMIT 100 query.
		for ( $i = 0; $i < 105; $i++ ) {
			$this->job_repo->insert( array(
				'job_id'     => wp_generate_uuid4(),
				'job_type'   => AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION,
				'group_name' => AIPS_Job_Registry::GROUP_SCHEDULES,
				'status'     => AIPS_Job_Record::STATUS_COMPLETED,
				'total'      => 1,
				'processed'  => 1,
				'created_at' => $now - 400 + $i,
				'updated_at' => $now - 400 + $i,
			) );
		}

		$snap = $this->controller->get_snapshot( 'bulk_generation' );
		$this->assertSame( 'running', $snap['status'], 'Open bulk job must remain visible past 100 completed rows' );
		$this->assertSame( 10, $snap['total'] );

		$paused = $this->controller->control( 'bulk_generation', AIPS_Background_Processes_Controller::ACTION_PAUSE );
		$this->assertSame( 'paused', $paused['status'] );

		$resumed = $this->controller->control( 'bulk_generation', AIPS_Background_Processes_Controller::ACTION_RESUME );
		$this->assertSame( 'running', $resumed['status'] );

		$cancelled = $this->controller->control( 'bulk_generation', AIPS_Background_Processes_Controller::ACTION_CANCEL );
		$this->assertSame( 'idle', $cancelled['status'] );
	}

	public function test_heartbeat_active_count_not_double_counted_and_recompute_estimate_has_no_ai_calls() {
		$this->job_manager->dispatch(
			AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS,
			array( 'author_id' => 0 ),
			array( 'total' => 5 )
		);

		$payload = $this->controller->get_heartbeat_payload();
		$this->assertSame( 1, $payload['active_count'], 'Single active unified job must not be double-counted across snapshots and jobs' );

		$estimate = $this->controller->get_estimate( AIPS_Relationships_Recompute_Service::KEY, array( 'mode' => 'missing' ) );
		$this->assertSame( 0, $estimate['ai_calls'] );
		$this->assertArrayHasKey( 'message', $estimate );
	}

	public function test_relationships_recompute_slice_streams_vectors_once_per_batch() {
		$builder = $this->getMockBuilder( AIPS_Relationship_Builder::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_batch_size_for_budget', 'get_post_types', 'compute_for_posts' ) )
			->getMock();
		$builder->method( 'get_batch_size_for_budget' )->willReturn( 25 );
		$builder->method( 'get_post_types' )->willReturn( array( 'post' ) );
		$builder->expects( $this->once() )
			->method( 'compute_for_posts' )
			->with( array( 10, 20, 30 ) )
			->willReturn( array(
				10 => 5,
				20 => 0,
				30 => 2,
			) );

		$rel_repo = $this->getMockBuilder( AIPS_Relationships_Repository::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_source_post_ids' ) )
			->getMock();
		$rel_repo->method( 'get_source_post_ids' )->willReturn( array( 10, 20, 30 ) );

		$service = new AIPS_Relationships_Recompute_Service( $builder, $rel_repo );
		$record  = new AIPS_Job_Record( array(
			'job_id'    => 'rel-batch-1',
			'job_type'  => AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE,
			'cursor_id' => 0,
			'payload'   => array( 'mode' => 'all' ),
		) );
		$result  = $service->handle_job_slice( new AIPS_Job_Context( $record ) );

		$this->assertSame( 3, $result->get_processed_count() );
		$this->assertSame( 0, $result->get_failed_count() );
		$this->assertSame( 30, $result->get_next_cursor() );
		$this->assertTrue( $result->is_complete() );
	}

	public function test_start_process_guards_single_flight_and_non_startable_keys() {
		// Nothing to compute when no embeddings exist yet.
		$empty_res = $this->controller->control(
			AIPS_Relationships_Recompute_Service::KEY,
			AIPS_Background_Processes_Controller::ACTION_START,
			array( 'mode' => 'missing' )
		);
		$this->assertWPError( $empty_res );
		$this->assertSame( 'aips_bg_nothing_to_do', $empty_res->get_error_code() );

		// Single-flight guard blocks duplicate starts while an open job exists.
		$this->job_manager->dispatch(
			AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE,
			array( 'mode' => 'all' ),
			array( 'total' => 3 )
		);
		$open_res = $this->controller->control(
			AIPS_Relationships_Recompute_Service::KEY,
			AIPS_Background_Processes_Controller::ACTION_START,
			array( 'mode' => 'all' )
		);
		$this->assertWPError( $open_res );
		$this->assertSame( 'aips_bg_already_open', $open_res->get_error_code() );

		// Bulk generation and unknown keys return dedicated error codes.
		$bulk_res = $this->controller->control( 'bulk_generation', AIPS_Background_Processes_Controller::ACTION_START );
		$this->assertWPError( $bulk_res );
		$this->assertSame( 'aips_bg_start_elsewhere', $bulk_res->get_error_code() );

		$unknown_res = $this->controller->control( 'non_existent_key', AIPS_Background_Processes_Controller::ACTION_START );
		$this->assertWPError( $unknown_res );
		$this->assertSame( 'aips_bg_unknown_process', $unknown_res->get_error_code() );
	}

	public function test_ai_budget_passthrough_snapshot_exposure_and_clear_on_resume() {
		$config = AIPS_Config::get_instance();
		$config->set_option( 'aips_embeddings_enabled', true );

		$topic_id = ( new AIPS_Author_Topics_Repository() )->create( array(
			'author_id'   => 1,
			'topic_title' => 'Budgeted Topic',
			'status'      => 'approved',
		) );
		$this->assertGreaterThan( 0, $topic_id );

		$started = $this->controller->control(
			AIPS_Author_Embeddings_Service::KEY,
			AIPS_Background_Processes_Controller::ACTION_START,
			array( 'ai_budget' => 4 )
		);
		$this->assertIsArray( $started );
		$this->assertSame( 4, $started['ai_calls_budget'] );
		$run_id = $started['run_id'];

		// Simulate job pausing after hitting its AI budget of 4 calls.
		$this->job_repo->update( $run_id, array(
			'status'    => AIPS_Job_Record::STATUS_PAUSED,
			'processed' => 4,
		) );

		$paused_snap = $this->controller->get_snapshot( AIPS_Author_Embeddings_Service::KEY );
		$this->assertSame( 'paused', $paused_snap['status'] );
		$this->assertSame( 4, $paused_snap['ai_calls_budget'] );
		$this->assertStringContainsStringIgnoringCase( 'budget', $paused_snap['message'] );

		// Resuming clears the exhausted budget so the run can continue without immediately re-pausing.
		$resumed_snap = $this->controller->control(
			AIPS_Author_Embeddings_Service::KEY,
			AIPS_Background_Processes_Controller::ACTION_RESUME
		);
		$this->assertSame( 'running', $resumed_snap['status'] );
		$this->assertSame( 0, $resumed_snap['ai_calls_budget'] );
	}

	public function test_relationships_recompute_exposes_can_rebuild_all_when_none_missing() {
		$post_a = self::factory()->post->create( array( 'post_status' => 'publish', 'post_type' => 'post' ) );
		$post_b = self::factory()->post->create( array( 'post_status' => 'publish', 'post_type' => 'post' ) );

		$emb_repo = new AIPS_Embeddings_Repository();
		$emb_repo->upsert( 'post', $post_a, array( 1.0, 0.0 ), 'm', 2, 'ha', 'post' );
		$emb_repo->upsert( 'post', $post_b, array( 0.9, 0.1 ), 'm', 2, 'hb', 'post' );

		$rel_repo = new AIPS_Relationships_Repository();
		$rel_repo->sync_for_source( 'post', $post_a, array(
			array( 'target_type' => 'post', 'target_id' => $post_b, 'similarity' => 0.95 ),
		), AIPS_Relationship_Builder::RELATION_TYPE );
		$rel_repo->sync_for_source( 'post', $post_b, array(
			array( 'target_type' => 'post', 'target_id' => $post_a, 'similarity' => 0.95 ),
		), AIPS_Relationship_Builder::RELATION_TYPE );

		$snap = $this->controller->get_snapshot( AIPS_Relationships_Recompute_Service::KEY );
		$this->assertSame( 'idle', $snap['status'] );
		$this->assertFalse( $snap['can_start'], 'Fill missing should be disabled when 0 posts are missing relationships' );
		$this->assertTrue( $snap['can_rebuild_all'], 'Rebuild all must remain enabled when indexed posts exist' );
	}

	public function test_summary_is_cached_with_a_timestamp() {
		$this->controller->flush_summary();

		$summary = $this->controller->get_summary();
		$cached  = get_transient( AIPS_Background_Processes_Controller::SUMMARY_TRANSIENT );

		$this->assertIsArray( $cached );
		$this->assertArrayHasKey( 'at', $cached );
		$this->assertSame( $summary, $cached['data'] );
	}

	public function test_fresh_summary_is_served_without_rebuilding() {
		global $wpdb;
		$this->controller->get_summary();

		$before = $wpdb->num_queries;
		$this->controller->get_summary();

		$this->assertSame( $before, $wpdb->num_queries, 'A fresh cached summary must not query the database.' );
	}

	public function test_stale_summary_is_served_immediately_and_refresh_is_deferred_to_shutdown() {
		global $wpdb;
		$marker = array( array( 'key' => 'stale-marker', 'status' => 'idle' ) );
		set_transient(
			AIPS_Background_Processes_Controller::SUMMARY_TRANSIENT,
			array( 'at' => time() - AIPS_Background_Processes_Controller::SUMMARY_TTL - 5, 'data' => $marker ),
			AIPS_Background_Processes_Controller::SUMMARY_STALE_TTL
		);
		delete_transient( AIPS_Background_Processes_Controller::SUMMARY_LOCK );

		$before = $wpdb->num_queries;
		$served = $this->controller->get_summary();

		$this->assertSame( $marker, $served, 'The stale copy is returned so the page does not pay for the rebuild.' );
		$this->assertLessThanOrEqual( $before + 4, $wpdb->num_queries, 'Only the transient and lock bookkeeping may run inline.' );
		$this->assertNotFalse( get_transient( AIPS_Background_Processes_Controller::SUMMARY_LOCK ), 'A single refresher must hold the lock.' );
		$this->assertNotFalse( has_action( 'shutdown' ) );

		delete_transient( AIPS_Background_Processes_Controller::SUMMARY_LOCK );
	}

	public function test_a_held_lock_prevents_a_second_refresh_from_being_scheduled() {
		set_transient(
			AIPS_Background_Processes_Controller::SUMMARY_TRANSIENT,
			array( 'at' => time() - 1000, 'data' => array() ),
			AIPS_Background_Processes_Controller::SUMMARY_STALE_TTL
		);
		set_transient( AIPS_Background_Processes_Controller::SUMMARY_LOCK, 1, 30 );

		$count_before = isset( $GLOBALS['wp_filter']['shutdown'] ) ? count( $GLOBALS['wp_filter']['shutdown']->callbacks[ PHP_INT_MAX - 1 ] ?? array() ) : 0;
		$this->controller->get_summary();
		$count_after = isset( $GLOBALS['wp_filter']['shutdown'] ) ? count( $GLOBALS['wp_filter']['shutdown']->callbacks[ PHP_INT_MAX - 1 ] ?? array() ) : 0;

		$this->assertSame( $count_before, $count_after );
		delete_transient( AIPS_Background_Processes_Controller::SUMMARY_LOCK );
	}
}

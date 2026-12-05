<?php
/**
 * Tests for AIPS_Autolink_Run_Service on AIPS_Job_Manager.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Autolink_Run_Service extends WP_UnitTestCase {

	/** @var AIPS_Link_Index_Repository */
	private $index_repo;

	/** @var AIPS_Link_Index_Service */
	private $link_index;

	/** @var AIPS_Internal_Links_Repository */
	private $links_repo;

	/** @var AIPS_Job_Repository */
	private $job_repo;

	/** @var AIPS_Job_Manager */
	private $job_manager;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		AIPS_DB_Manager::install_tables();
	}

	public function setUp(): void {
		parent::setUp();
		$this->set_permalink_structure( '/%postname%/' );
		wp_cache_flush();

		$container         = AIPS_Container::get_instance();
		$this->index_repo  = new AIPS_Link_Index_Repository();
		$this->link_index  = new AIPS_Link_Index_Service( $this->index_repo );
		$this->links_repo  = new AIPS_Internal_Links_Repository();
		$this->job_repo    = $container->get_job_repository();
		$this->job_manager = $container->get_job_manager();

		$this->clear_state();
	}

	public function tearDown(): void {
		$this->clear_state();
		wp_set_current_user( 0 );
		remove_all_filters( 'aips_content_indexer_skip_post_save' );
		parent::tearDown();
	}

	private function clear_state(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_jobs" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_internal_links" );
		$this->index_repo->delete_all();
		wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );

		delete_option( AIPS_Autolink_Run_Service::CURRENT_OPTION );
		delete_option( AIPS_Autolink_Run_Service::HISTORY_OPTION );
		delete_option( 'aips_autolink_enabled' );
		delete_option( 'aips_link_index_batch_delay' );
	}

	private function create_built_orphan_posts( int $count ): array {
		$ids = self::factory()->post->create_many( $count, array( 'post_status' => 'publish' ) );
		foreach ( $ids as $id ) {
			$this->link_index->index_post( $id, true );
		}
		return $ids;
	}

	public function test_start_run_dispatches_job_and_schedules_default_tick_hook() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$targets = $this->create_built_orphan_posts( 3 );
		$inbound = $this->createMock( AIPS_Inbound_Links_Service::class );
		$service = new AIPS_Autolink_Run_Service( $inbound, $this->link_index, $this->links_repo, null, null, $this->job_repo, $this->job_manager );

		$result = $service->start_run( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true );

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'job_id', $result );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $result['status'] );
		$this->assertSame( count( $targets ), $result['total'] );
		$this->assertTrue( $result['dry_run'] );
		$this->assertFalse( $result['apply'] );

		$record = $this->job_repo->find( $result['job_id'] );
		$this->assertInstanceOf( AIPS_Job_Record::class, $record );
		$this->assertSame( AIPS_Job_Registry::TYPE_AUTOLINK_RUN, $record->get_job_type() );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $record->get_status() );
		$this->assertNotFalse( wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $result['job_id'] ) ) );

		$current_option = get_option( AIPS_Autolink_Run_Service::CURRENT_OPTION );
		$this->assertIsArray( $current_option );
		$this->assertSame( $result['job_id'], $current_option['job_id'] );

		$duplicate = $service->start_run( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true );
		$this->assertWPError( $duplicate );
		$this->assertSame( 'aips_autolink_run_in_progress', $duplicate->get_error_code() );
	}

	public function test_start_run_keeps_early_slice_progress_when_tick_runs_during_schedule() {
		$targets = $this->create_built_orphan_posts( 3 );
		$inbound = $this->createMock( AIPS_Inbound_Links_Service::class );
		$inbound->method( 'generate_for_target' )->willReturn(
			array( 'suggestions' => array(), 'phrases' => array(), 'semantic' => 0, 'keyword' => 0 )
		);

		$immediate_manager = new class extends AIPS_Job_Manager {
			public function schedule_tick( string $job_id ): bool {
				$ok = parent::schedule_tick( $job_id );
				if ( $ok ) {
					$this->handle_tick( $job_id );
				}
				return $ok;
			}
		};

		$service = new AIPS_Autolink_Run_Service( $inbound, $this->link_index, $this->links_repo, null, null, $this->job_repo, $immediate_manager );

		$container = AIPS_Container::get_instance();
		$prev_svc  = $container->has( AIPS_Autolink_Run_Service::class ) ? $container->make( AIPS_Autolink_Run_Service::class ) : null;
		$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $service ) {
			return $service;
		} );

		try {
			$result = $service->start_run( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true );

			$this->assertIsArray( $result );
			$this->assertSame( count( $targets ), $result['processed'] );
			$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $result['status'] );

			$stored = get_option( AIPS_Autolink_Run_Service::CURRENT_OPTION );
			$this->assertIsArray( $stored );
			$this->assertSame( $result['job_id'], $stored['job_id'] );
			$this->assertSame( count( $targets ), $stored['processed'] );
			$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $stored['status'] );
		} finally {
			if ( $prev_svc ) {
				$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $prev_svc ) {
					return $prev_svc;
				} );
			} else {
				$container->forget( AIPS_Autolink_Run_Service::class );
			}
		}
	}

	public function test_start_run_cancels_job_when_schedule_tick_fails() {
		$this->create_built_orphan_posts( 2 );
		$inbound = $this->createMock( AIPS_Inbound_Links_Service::class );
		$failing_manager = new class extends AIPS_Job_Manager {
			public function schedule_tick( string $job_id ): bool {
				return false;
			}
		};

		$service = new AIPS_Autolink_Run_Service( $inbound, $this->link_index, $this->links_repo, null, null, $this->job_repo, $failing_manager );
		$result  = $service->start_run( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true );

		$this->assertWPError( $result );
		$this->assertSame( 'aips_autolink_schedule_failed', $result->get_error_code() );
		$current = get_option( AIPS_Autolink_Run_Service::CURRENT_OPTION );
		$this->assertTrue( empty( $current ) || empty( $current['job_id'] ) );
		$this->assertCount( 0, $this->job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_AUTOLINK_RUN ) );
	}

	public function test_start_delegates_to_start_run() {
		$this->create_built_orphan_posts( 2 );
		$inbound = $this->createMock( AIPS_Inbound_Links_Service::class );
		$service = new AIPS_Autolink_Run_Service( $inbound, $this->link_index, $this->links_repo, null, null, $this->job_repo, $this->job_manager );

		$result = $service->start( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true );

		$this->assertIsArray( $result );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $result['status'] );
		$this->assertSame( 2, $result['total'] );

		$record = $this->job_repo->find( $result['job_id'] );
		$this->assertInstanceOf( AIPS_Job_Record::class, $record );
		$this->assertSame( AIPS_Job_Registry::TYPE_AUTOLINK_RUN, $record->get_job_type() );
	}

	public function test_handle_job_slice_processes_batches_and_preserves_user_and_filter() {
		$initiator_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other_id     = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_option( 'aips_autolink_enabled', 1 );
		update_option( 'aips_link_index_batch_delay', 35 );

		$this->create_built_orphan_posts( 7 );
		$source_post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->link_index->index_post( $source_post, true );

		$seen_user_during_apply = array();
		$inbound                = $this->createMock( AIPS_Inbound_Links_Service::class );
		$inbound->method( 'generate_for_target' )->willReturnCallback( function( $target_id ) use ( $source_post ) {
			return array(
				'suggestions' => array(
					array(
						'id'         => $target_id * 100,
						'source_id'  => $source_post,
						'status'     => 'pending',
						'confidence' => 95,
						'anchor'     => 'anchor phrase',
					),
				),
				'phrases'     => array( 'anchor phrase' ),
				'semantic'    => 1,
				'keyword'     => 0,
			);
		} );
		$inbound->method( 'apply' )->willReturnCallback( function( $suggestion_id ) use ( &$seen_user_during_apply ) {
			$seen_user_during_apply[] = get_current_user_id();
			$this->assertTrue( (bool) apply_filters( 'aips_content_indexer_skip_post_save', false, 1 ) );
			return array( 'id' => $suggestion_id, 'anchor' => 'anchor phrase' );
		} );

		$service = new AIPS_Autolink_Run_Service( $inbound, $this->link_index, $this->links_repo, null, null, $this->job_repo, $this->job_manager );

		wp_set_current_user( $initiator_id );
		$started = $service->start_run( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, false );
		$this->assertIsArray( $started );
		$job_id = $started['job_id'];

		// Simulate cron running as a different user before slice execution.
		wp_set_current_user( $other_id );

		$record_1 = $this->job_repo->find( $job_id );
		$slice_1  = $service->handle_job_slice( new AIPS_Job_Context( $record_1 ) );

		$this->assertFalse( $slice_1->is_complete() );
		$this->assertSame( 5, $slice_1->get_processed_count() );
		$this->assertSame( 5, $slice_1->get_next_cursor() );
		$this->assertSame( 35, $slice_1->get_retry_delay() );
		$this->assertSame( $other_id, get_current_user_id(), 'Current user must be restored after slice.' );
		$this->assertFalse( (bool) apply_filters( 'aips_content_indexer_skip_post_save', false, 1 ), 'skip_post_save filter must be removed after slice.' );
		$this->assertNotEmpty( $seen_user_during_apply );
		$this->assertSame( array_fill( 0, count( $seen_user_during_apply ), $initiator_id ), $seen_user_during_apply );
	}

	public function test_handle_tick_completes_job_and_archives_to_history() {
		$initiator_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_option( 'aips_autolink_enabled', 1 );

		$targets_2 = $this->create_built_orphan_posts( 7 );
		$source_2  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->link_index->index_post( $source_2, true );

		$inbound_2 = $this->createMock( AIPS_Inbound_Links_Service::class );
		$inbound_2->method( 'generate_for_target' )->willReturnCallback( function( $target_id ) use ( $source_2 ) {
			return array(
				'suggestions' => array(
					array(
						'id'         => $target_id * 100,
						'source_id'  => $source_2,
						'status'     => 'pending',
						'confidence' => 95,
						'anchor'     => 'anchor phrase',
					),
				),
				'phrases'     => array( 'anchor phrase' ),
				'semantic'    => 1,
				'keyword'     => 0,
			);
		} );
		$inbound_2->method( 'apply' )->willReturn( array( 'id' => 1, 'anchor' => 'anchor phrase' ) );

		$service_2 = new AIPS_Autolink_Run_Service( $inbound_2, $this->link_index, $this->links_repo, null, null, $this->job_repo, $this->job_manager );
		$container = AIPS_Container::get_instance();
		$prev_svc  = $container->has( AIPS_Autolink_Run_Service::class ) ? $container->make( AIPS_Autolink_Run_Service::class ) : null;
		$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $service_2 ) {
			return $service_2;
		} );

		try {
			wp_set_current_user( $initiator_id );
			$run = $service_2->start_run( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, false );
			$this->assertSame( count( $targets_2 ) + 1, $run['total'] );

			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $run['job_id'] ) );
			$this->job_manager->handle_tick( $run['job_id'] );

			$mid = $service_2->get_current();
			$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $mid['status'] );
			$this->assertSame( 5, $mid['processed'] );

			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $run['job_id'] ) );
			$this->job_manager->handle_tick( $run['job_id'] );

			$done = $service_2->get_current();
			$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $done['status'] );
			$this->assertSame( count( $targets_2 ) + 1, $done['processed'] );

			$history = $service_2->get_history();
			$this->assertCount( 1, $history );
			$this->assertSame( $run['job_id'], $history[0]['job_id'] );
			$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $history[0]['status'] );
		} finally {
			if ( $prev_svc ) {
				$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $prev_svc ) {
					return $prev_svc;
				} );
			} else {
				$container->forget( AIPS_Autolink_Run_Service::class );
			}
		}
	}

	public function test_pause_resume_cancel_delegate_to_job_manager() {
		$this->create_built_orphan_posts( 7 );
		$inbound = $this->createMock( AIPS_Inbound_Links_Service::class );
		$inbound->method( 'generate_for_target' )->willReturn( array( 'suggestions' => array(), 'phrases' => array(), 'semantic' => 0, 'keyword' => 0 ) );

		$service   = new AIPS_Autolink_Run_Service( $inbound, $this->link_index, $this->links_repo, null, null, $this->job_repo, $this->job_manager );
		$container = AIPS_Container::get_instance();
		$prev_svc  = $container->has( AIPS_Autolink_Run_Service::class ) ? $container->make( AIPS_Autolink_Run_Service::class ) : null;
		$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $service ) {
			return $service;
		} );

		try {
			$started = $service->start_run( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true );
			$job_id  = $started['job_id'];

			$this->assertTrue( $service->pause() );
			$this->assertSame( AIPS_Job_Record::STATUS_PAUSED, $service->get_current()['status'] );
			$this->assertFalse( wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );

			// handle_tick is a no-op while paused.
			$this->job_manager->handle_tick( $job_id );
			$this->assertSame( 0, $service->get_current()['processed'] );

			$this->assertTrue( $service->resume() );
			$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $service->get_current()['status'] );
			$this->assertNotFalse( wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );

			$this->assertTrue( $service->cancel() );
			$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $service->get_current()['status'] );
			$this->assertFalse( wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );

			$history = $service->get_history();
			$this->assertCount( 1, $history );
			$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $history[0]['status'] );
			$this->assertFalse( $service->resume() );
		} finally {
			if ( $prev_svc ) {
				$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $prev_svc ) {
					return $prev_svc;
				} );
			} else {
				$container->forget( AIPS_Autolink_Run_Service::class );
			}
		}
	}

	public function test_undo_run_blocks_pending_or_active_and_reverts_completed_run() {
		$targets = $this->create_built_orphan_posts( 2 );
		$source  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->link_index->index_post( $source, true );

		$links_repo = $this->createMock( AIPS_Internal_Links_Repository::class );
		$links_repo->method( 'get_ids_by_batch' )->willReturn( array( 55 ) );

		$inbound = $this->createMock( AIPS_Inbound_Links_Service::class );
		$inbound->method( 'generate_for_target' )->willReturn( array( 'suggestions' => array(), 'phrases' => array(), 'semantic' => 0, 'keyword' => 0 ) );
		$inbound->expects( $this->once() )->method( 'revert' )->with( 55 )->willReturn( true );

		$service = new AIPS_Autolink_Run_Service( $inbound, $this->link_index, $links_repo, null, null, $this->job_repo, $this->job_manager );
		$started = $service->start_run( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true );
		$job_id  = $started['job_id'];

		// Blocked while pending.
		$pending_undo = $service->undo_run( $job_id );
		$this->assertWPError( $pending_undo );
		$this->assertSame( 'aips_autolink_run_active', $pending_undo->get_error_code() );

		// Blocked while paused.
		$this->assertTrue( $service->pause() );
		$paused_undo = $service->undo_run( $job_id );
		$this->assertWPError( $paused_undo );
		$this->assertSame( 'aips_autolink_run_active', $paused_undo->get_error_code() );

		// Allowed once cancelled/completed.
		$this->assertTrue( $service->cancel() );
		$undone = $service->undo_run( $job_id );
		$this->assertSame( array( 'reverted' => 1, 'conflicts' => 0 ), $undone );
		$this->assertTrue( $service->get_current()['reverted'] );
		$this->assertTrue( $service->get_history()[0]['reverted'] );
	}

	public function test_handle_job_slice_restores_user_and_filter_on_exception() {
		$initiator_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other_id     = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_option( 'aips_autolink_enabled', 1 );

		$this->create_built_orphan_posts( 2 );

		$inbound = $this->createMock( AIPS_Inbound_Links_Service::class );
		$inbound->method( 'generate_for_target' )->willThrowException( new RuntimeException( 'Simulated slice failure' ) );

		$service   = new AIPS_Autolink_Run_Service( $inbound, $this->link_index, $this->links_repo, null, null, $this->job_repo, $this->job_manager );
		$container = AIPS_Container::get_instance();
		$prev_svc  = $container->has( AIPS_Autolink_Run_Service::class ) ? $container->make( AIPS_Autolink_Run_Service::class ) : null;
		$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $service ) {
			return $service;
		} );

		try {
			wp_set_current_user( $initiator_id );
			$started = $service->start_run( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true );
			$job_id  = $started['job_id'];

			wp_set_current_user( $other_id );
			$caught = null;
			try {
				$service->handle_job_slice( new AIPS_Job_Context( $this->job_repo->find( $job_id ) ) );
			} catch ( RuntimeException $e ) {
				$caught = $e;
			}

			$this->assertInstanceOf( RuntimeException::class, $caught );
			$this->assertSame( 'Simulated slice failure', $caught->getMessage() );
			$this->assertSame( $other_id, get_current_user_id(), 'Current user must be restored when slice throws.' );
			$this->assertFalse( (bool) apply_filters( 'aips_content_indexer_skip_post_save', false, 1 ), 'skip_post_save filter must be removed when slice throws.' );

			// Also verify terminal failure via handle_tick when max_retries = 1.
			$this->job_repo->update( $job_id, array( 'max_retries' => 1 ) );
			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
			$this->job_manager->handle_tick( $job_id );

			$failed_job = $this->job_repo->find( $job_id );
			$this->assertSame( AIPS_Job_Record::STATUS_FAILED, $failed_job->get_status() );
			$this->assertSame( AIPS_Job_Record::STATUS_FAILED, $service->get_current()['status'] );
			$this->assertSame( $other_id, get_current_user_id() );
			$this->assertFalse( (bool) apply_filters( 'aips_content_indexer_skip_post_save', false, 1 ) );
		} finally {
			if ( $prev_svc ) {
				$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $prev_svc ) {
					return $prev_svc;
				} );
			} else {
				$container->forget( AIPS_Autolink_Run_Service::class );
			}
		}
	}

	public function test_handle_job_slice_rebuilds_missing_current_option_fallback() {
		$initiator_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->create_built_orphan_posts( 2 );
		$seen_user_id = 0;
		$inbound      = $this->createMock( AIPS_Inbound_Links_Service::class );
		$inbound->method( 'generate_for_target' )->willReturnCallback( function() use ( &$seen_user_id ) {
			$seen_user_id = get_current_user_id();
			return array( 'suggestions' => array(), 'phrases' => array(), 'semantic' => 0, 'keyword' => 0 );
		} );

		$service   = new AIPS_Autolink_Run_Service( $inbound, $this->link_index, $this->links_repo, null, null, $this->job_repo, $this->job_manager );
		$container = AIPS_Container::get_instance();
		$prev_svc  = $container->has( AIPS_Autolink_Run_Service::class ) ? $container->make( AIPS_Autolink_Run_Service::class ) : null;
		$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $service ) {
			return $service;
		} );

		try {
			wp_set_current_user( $initiator_id );
			$started = $service->start_run( AIPS_Autolink_Run_Service::SCOPE_LOW, true );
			$job_id  = $started['job_id'];
			$this->assertSame( $initiator_id, (int) $this->job_repo->find( $job_id )->get_payload()['user_id'] );

			// Remove CURRENT_OPTION to force handle_job_slice() fallback rebuild from job payload.
			delete_option( AIPS_Autolink_Run_Service::CURRENT_OPTION );
			wp_set_current_user( 0 );
			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
			$this->job_manager->handle_tick( $job_id );

			$rebuilt = $service->get_current();
			$this->assertIsArray( $rebuilt );
			$this->assertSame( $job_id, $rebuilt['job_id'] );
			$this->assertSame( AIPS_Autolink_Run_Service::SCOPE_LOW, $rebuilt['scope'] );
			$this->assertTrue( $rebuilt['dry_run'] );
			$this->assertFalse( $rebuilt['apply'] );
			$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $rebuilt['status'] );
			$this->assertSame( 2, $rebuilt['processed'] );
			$this->assertSame( $initiator_id, $seen_user_id );

			$stored = get_option( AIPS_Autolink_Run_Service::CURRENT_OPTION );
			$this->assertIsArray( $stored );
			$this->assertSame( $initiator_id, (int) $stored['user_id'] );

			$history = $service->get_history();
			$this->assertCount( 1, $history );
			$this->assertSame( $job_id, $history[0]['job_id'] );
		} finally {
			if ( $prev_svc ) {
				$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $prev_svc ) {
					return $prev_svc;
				} );
			} else {
				$container->forget( AIPS_Autolink_Run_Service::class );
			}
		}
	}

	public function test_handle_job_slice_respects_mid_slice_pause_and_cancel() {
		$this->create_built_orphan_posts( 7 );

		$service_ref = null;
		$mode        = 'pause';
		$calls       = 0;

		$inbound = $this->createMock( AIPS_Inbound_Links_Service::class );
		$inbound->method( 'generate_for_target' )->willReturnCallback( function() use ( &$service_ref, &$mode, &$calls ) {
			$calls++;
			if ( 1 === $calls && $service_ref ) {
				if ( 'pause' === $mode ) {
					$service_ref->pause();
				} else {
					$service_ref->cancel();
				}
			}
			return array( 'suggestions' => array(), 'phrases' => array(), 'semantic' => 0, 'keyword' => 0 );
		} );

		$service     = new AIPS_Autolink_Run_Service( $inbound, $this->link_index, $this->links_repo, null, null, $this->job_repo, $this->job_manager );
		$service_ref = $service;

		$container = AIPS_Container::get_instance();
		$prev_svc  = $container->has( AIPS_Autolink_Run_Service::class ) ? $container->make( AIPS_Autolink_Run_Service::class ) : null;
		$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $service ) {
			return $service;
		} );

		try {
			// Mid-slice pause.
			$run_1    = $service->start_run( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true );
			$job_id_1 = $run_1['job_id'];
			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id_1 ) );
			$this->job_manager->handle_tick( $job_id_1 );

			$this->assertSame( 1, $calls, 'Pause should stop the slice before processing another target.' );
			$this->assertSame( AIPS_Job_Record::STATUS_PAUSED, $this->job_repo->find( $job_id_1 )->get_status() );
			$this->assertSame( AIPS_Job_Record::STATUS_PAUSED, $service->get_current()['status'] );
			$this->assertFalse( wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id_1 ) ) );
			$this->assertCount( 0, $service->get_history() );

			// Cancel first run cleanly before starting second run.
			$this->assertTrue( $service->cancel() );

			// Mid-slice cancel.
			$mode     = 'cancel';
			$calls    = 0;
			$run_2    = $service->start_run( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true );
			$job_id_2 = $run_2['job_id'];
			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id_2 ) );
			$this->job_manager->handle_tick( $job_id_2 );

			$this->assertSame( 1, $calls, 'Cancel should stop the slice before processing another target.' );
			$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $this->job_repo->find( $job_id_2 )->get_status() );
			$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $service->get_current()['status'] );
			$this->assertFalse( wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id_2 ) ) );
			$history = $service->get_history();
			$this->assertCount( 2, $history );
			$this->assertSame( $job_id_2, $history[0]['job_id'] );
			$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $history[0]['status'] );
		} finally {
			if ( $prev_svc ) {
				$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $prev_svc ) {
					return $prev_svc;
				} );
			} else {
				$container->forget( AIPS_Autolink_Run_Service::class );
			}
		}
	}

	public function test_job_slice_retires_autolink_state_for_a_migrated_bulk_job_row() {
		$job_id = wp_generate_uuid4();
		$this->job_repo->insert(
			array(
				'job_id'   => $job_id,
				'job_type' => AIPS_Job_Registry::TYPE_BULK_POST_GENERATION,
				'status'   => AIPS_Job_Record::STATUS_RUNNING,
				'total'    => 1,
				'payload'  => array( 'items' => array( 123 ) ),
			)
		);

		update_option(
			AIPS_Autolink_Run_Service::CURRENT_OPTION,
			array(
				'job_id'      => $job_id,
				'scope'       => AIPS_Autolink_Run_Service::SCOPE_ORPHANS,
				'apply'       => false,
				'dry_run'     => true,
				'user_id'     => 0,
				'started_at'  => time() - 60,
				'finished_at' => 0,
				'status'      => AIPS_Job_Record::STATUS_RUNNING,
				'processed'   => 0,
				'total'       => 1,
				'applied'     => 0,
				'review'      => 0,
				'skipped'     => 0,
				'errors'      => 0,
				'reverted'    => false,
				'source_new'  => array(),
			)
		);

		$service = new AIPS_Autolink_Run_Service( null, $this->link_index, $this->links_repo, null, null, $this->job_repo, $this->job_manager );
		$record  = $this->job_repo->find( $job_id );
		$result  = $service->handle_job_slice( new AIPS_Job_Context( $record ) );

		$this->assertTrue( $result->is_complete() );
		$this->assertSame( AIPS_Job_Record::STATUS_FAILED, $service->get_current()['status'] );
		$this->assertGreaterThan( 0, $service->get_current()['finished_at'] );
		$this->assertCount( 1, $service->get_history() );
		$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $this->job_repo->find( $job_id )->get_status(), 'Retiring the stale autolink run must not mutate the unrelated bulk job.' );
	}

	public function test_get_current_preserves_scheduled_retry_tick_when_job_transitions_to_pending() {
		$this->create_built_orphan_posts( 2 );

		$inbound = $this->createMock( AIPS_Inbound_Links_Service::class );
		$inbound->method( 'generate_for_target' )->willThrowException( new RuntimeException( 'Transient slice failure' ) );

		$service   = new AIPS_Autolink_Run_Service( $inbound, $this->link_index, $this->links_repo, null, null, $this->job_repo, $this->job_manager );
		$container = AIPS_Container::get_instance();
		$prev_svc  = $container->has( AIPS_Autolink_Run_Service::class ) ? $container->make( AIPS_Autolink_Run_Service::class ) : null;
		$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $service ) {
			return $service;
		} );

		try {
			$started = $service->start_run( AIPS_Autolink_Run_Service::SCOPE_ORPHANS, true );
			$job_id  = $started['job_id'];

			// Simulate CURRENT_OPTION left as 'running' before a slice throws and handle_tick_failure() resets DB row to 'pending' + schedules retry.
			$raw_state           = get_option( AIPS_Autolink_Run_Service::CURRENT_OPTION );
			$raw_state['status'] = AIPS_Job_Record::STATUS_RUNNING;
			update_option( AIPS_Autolink_Run_Service::CURRENT_OPTION, $raw_state, false );

			wp_clear_scheduled_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
			$this->job_manager->handle_tick( $job_id );

			$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $this->job_repo->find( $job_id )->get_status() );
			$retry_ts = wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) );
			$this->assertNotFalse( $retry_ts, 'handle_tick_failure() must schedule a backoff retry tick.' );

			$polled = $service->get_current();
			$this->assertIsArray( $polled );
			$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $polled['status'] );
			$this->assertSame(
				$retry_ts,
				wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ),
				'Polling get_current() must not clear the scheduled retry tick when syncing running -> pending.'
			);
		} finally {
			if ( $prev_svc ) {
				$container->singleton( AIPS_Autolink_Run_Service::class, static function() use ( $prev_svc ) {
					return $prev_svc;
				} );
			} else {
				$container->forget( AIPS_Autolink_Run_Service::class );
			}
		}
	}
}

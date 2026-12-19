<?php
/**
 * Tests for PR 7: catch-up and partial repair admin controllers and AJAX registry.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Catchup_And_Partials_Controllers extends WP_UnitTestCase {

	/** @var AIPS_Schedule_Missed_Runs_Repository */
	private $missed_repo;

	/** @var int */
	private $admin_id;

	public function setUp(): void {
		parent::setUp();
		( new AIPS_DB_Manager() )->install_tables();
		$this->missed_repo = new AIPS_Schedule_Missed_Runs_Repository();
		$this->admin_id    = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
		$_POST    = array();
		$_GET     = array();
		$_REQUEST = array();
	}

	public function tearDown(): void {
		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}aips_schedule_missed_runs" );
		$_POST    = array();
		$_GET     = array();
		$_REQUEST = array();
		delete_option( 'aips_catchup_mode' );
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	/**
	 * Capture JSON output emitted by an AJAX controller callback.
	 *
	 * @param callable $callback AJAX handler callback.
	 * @return array<string, mixed>|null
	 */
	private function capture_ajax_response( callable $callback ) {
		ob_start();
		try {
			$callback();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected.
		} catch ( WPAjaxDieStopException $e ) {
			// Expected.
		}
		return json_decode( (string) ob_get_clean(), true );
	}

	public function test_ajax_registry_contains_catchup_and_partial_repair_routes() {
		$this->assertSame( 'AIPS_Schedule_Controller', AIPS_Ajax_Registry::get_controller_for( 'aips_catchup_preview' ) );
		$this->assertSame( 'AIPS_Schedule_Controller', AIPS_Ajax_Registry::get_controller_for( 'aips_catchup_run' ) );
		$this->assertSame( 'AIPS_Schedule_Controller', AIPS_Ajax_Registry::get_controller_for( 'aips_catchup_skip' ) );
		$this->assertSame( 'AIPS_Generated_Posts_Controller', AIPS_Ajax_Registry::get_controller_for( 'aips_repair_partial_post' ) );
		$this->assertSame( 'AIPS_Generated_Posts_Controller', AIPS_Ajax_Registry::get_controller_for( 'aips_repair_partial_posts_bulk' ) );
	}

	public function test_preview_does_not_create_posts_and_skip_marks_skipped() {
		$slot_id = $this->missed_repo->record_missed_slot( 15, time() - 3600, 'failed_run', 2 );

		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->never() )->method( 'generate_post' );

		$service = new AIPS_Schedule_Catchup_Service( $this->missed_repo, null, null, $generator );
		$preview = $service->preview();

		$this->assertSame( 1, $preview['slots'] );
		$this->assertSame( 2, $preview['posts'] );
		$this->assertSame( 'pending', $this->missed_repo->get_by_id( $slot_id )->status );

		$skipped = $service->skip_slots();
		$this->assertSame( 1, $skipped );
		$this->assertSame( 'skipped', $this->missed_repo->get_by_id( $slot_id )->status );
	}

	public function test_reset_circuit_breaker_does_not_start_catchup() {
		$slot_id = $this->missed_repo->record_missed_slot( 15, time() - 3600, 'failed_run', 2 );
		$this->missed_repo->defer_slot( $slot_id, time() + 1800, false, 2, array() );

		$resilience = $this->createMock( AIPS_Resilience_Service::class );
		$resilience->expects( $this->once() )->method( 'reset_circuit_breaker' )->willReturn( true );

		$controller = new AIPS_System_Status_Controller( null, $resilience );

		$nonce              = wp_create_nonce( 'aips_reset_circuit_breaker' );
		$_POST['nonce']     = $nonce;
		$_REQUEST['nonce']  = $nonce;

		$response = $this->capture_ajax_response( array( $controller, 'ajax_reset_circuit_breaker' ) );

		$this->assertIsArray( $response );
		$this->assertTrue( $response['success'] );
		$this->assertTrue( $response['data']['reset'] );
		$this->assertSame( 1, $response['data']['catchup_pending'] );
		$this->assertSame( 2, $response['data']['catchup_posts'] );

		// Ledger row must remain pending (no silent backfill).
		$row = $this->missed_repo->get_by_id( $slot_id );
		$this->assertSame( 'pending', $row->status );
	}

	public function test_resetting_only_the_embedding_breaker_skips_the_catchup_preview() {
		$slot_id = $this->missed_repo->record_missed_slot( 16, time() - 3600, 'failed_run', 2 );
		$this->missed_repo->defer_slot( $slot_id, time() + 1800, false, 2, array() );

		$resilience = $this->createMock( AIPS_Resilience_Service::class );
		$resilience->expects( $this->once() )->method( 'reset_circuit_breaker' )->with( AIPS_Resilience_Service::CAPABILITY_EMBEDDING )->willReturn( true );

		$controller = new AIPS_System_Status_Controller( null, $resilience );

		$nonce               = wp_create_nonce( 'aips_reset_circuit_breaker' );
		$_POST['nonce']      = $nonce;
		$_REQUEST['nonce']   = $nonce;
		$_POST['capability'] = 'embedding';

		$response = $this->capture_ajax_response( array( $controller, 'ajax_reset_circuit_breaker' ) );
		unset( $_POST['capability'] );

		$this->assertTrue( $response['success'] );
		$this->assertSame( 0, $response['data']['catchup_pending'], 'Embeddings never gate scheduled posts, so no catch-up notice.' );
		$this->assertSame( 0, $response['data']['catchup_posts'] );
	}

	public function test_schedule_controller_catchup_ajax_preview_run_and_skip() {
		$slot_id = $this->missed_repo->record_missed_slot( 22, time() - 3600, 'failed_run', 3 );
		$this->missed_repo->defer_slot( $slot_id, time() + 900, false, 3, array() );

		$mock_scheduler = $this->getMockBuilder( 'AIPS_Scheduler' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'run_schedule_now', 'save_schedule', 'toggle_active' ) )
			->getMock();
		$controller     = new AIPS_Schedule_Controller( $mock_scheduler );

		$nonce             = wp_create_nonce( 'aips_ajax_nonce' );
		$_POST['nonce']    = $nonce;
		$_REQUEST['nonce'] = $nonce;

		$preview_resp = $this->capture_ajax_response( array( $controller, 'ajax_catchup_preview' ) );
		$this->assertTrue( $preview_resp['success'] );
		$this->assertSame( 1, $preview_resp['data']['slots'] );
		$this->assertSame( 3, $preview_resp['data']['posts'] );

		update_option( 'aips_catchup_mode', 'off' );
		AIPS_Config::get_instance()->flush_option_cache();
		$run_resp = $this->capture_ajax_response( array( $controller, 'ajax_catchup_run' ) );
		$this->assertTrue( $run_resp['success'] );
		$this->assertSame( 'skipped', $run_resp['data']['status'] );
		$this->assertSame( 'mode_off', $run_resp['data']['reason'] );

		$skip_resp = $this->capture_ajax_response( array( $controller, 'ajax_catchup_skip' ) );
		$this->assertTrue( $skip_resp['success'] );
		$this->assertSame( 1, $skip_resp['data']['skipped'] );
		$this->assertSame( 'skipped', $this->missed_repo->get_by_id( $slot_id )->status );
	}

	public function test_generated_posts_controller_repair_partial_endpoints_validate_and_sync_history() {
		$controller = new AIPS_Generated_Posts_Controller();

		// Invalid nonce is rejected.
		$_POST['nonce']    = 'invalid';
		$_REQUEST['nonce'] = 'invalid';
		$_POST['post_id']  = 1;
		$bad_nonce = $this->capture_ajax_response( array( $controller, 'ajax_repair_partial_post' ) );
		$this->assertFalse( $bad_nonce['success'] );

		// Non-admin user is denied.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$nonce             = wp_create_nonce( 'aips_ajax_nonce' );
		$_POST['nonce']    = $nonce;
		$_REQUEST['nonce'] = $nonce;
		$denied = $this->capture_ajax_response( array( $controller, 'ajax_repair_partial_post' ) );
		$this->assertFalse( $denied['success'] );
		$this->assertSame( 'permission_denied', $denied['data']['code'] );

		// Admin repairing a post whose components already pass validation transitions history to completed.
		wp_set_current_user( $this->admin_id );
		$nonce             = wp_create_nonce( 'aips_ajax_nonce' );
		$_POST['nonce']    = $nonce;
		$_REQUEST['nonce'] = $nonce;

		$post_id = $this->factory->post->create( array(
			'post_title'   => 'Valid Repaired Draft',
			'post_excerpt' => 'Valid excerpt text.',
			'post_content' => '<p>Valid body content.</p>',
			'post_status'  => 'draft',
		) );
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode( array(
			'post_title'     => true,
			'post_excerpt'   => true,
			'featured_image' => true,
			'post_content'   => true,
		) ) );
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
		update_post_meta( $post_id, AIPS_Post_Manager::META_ORIGINAL_POST_STATUS, 'draft' );

		$history_repo = new AIPS_History_Repository();
		$history_id   = $history_repo->create( array(
			'post_id'         => $post_id,
			'creation_method' => 'manual',
			'status'          => 'partial',
			'record_kind'     => 'generation',
		) );

		$_POST['post_id'] = $post_id;
		$repair_resp = $this->capture_ajax_response( array( $controller, 'ajax_repair_partial_post' ) );
		$this->assertTrue( $repair_resp['success'] );
		$this->assertSame( AIPS_Partial_Generation_Repair_Service::STATE_COMPLETE, $repair_resp['data']['status'] );
		$this->assertSame( 'false', get_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true ) );
		$this->assertSame( 'completed', $history_repo->get_by_id( $history_id )->status );

		// Bulk endpoint validates empty selection and repairs valid selection.
		unset( $_POST['post_id'], $_POST['post_ids'] );
		$empty_bulk = $this->capture_ajax_response( array( $controller, 'ajax_repair_partial_posts_bulk' ) );
		$this->assertFalse( $empty_bulk['success'] );

		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
		$_POST['post_ids'] = array( $post_id );
		$bulk_resp = $this->capture_ajax_response( array( $controller, 'ajax_repair_partial_posts_bulk' ) );
		$this->assertTrue( $bulk_resp['success'] );
		$this->assertSame( 1, $bulk_resp['data']['repaired'] );
		$this->assertSame( 0, $bulk_resp['data']['failed'] );
		$this->assertSame( array( $post_id ), $bulk_resp['data']['repaired_ids'] );
	}
}

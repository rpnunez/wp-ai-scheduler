<?php
/**
 * Tests for AIPS_Background_Jobs_Controller (issue #2455, slice 2).
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Background_Jobs_Controller extends WP_Ajax_UnitTestCase {

	/** @var AIPS_Background_Jobs_Controller */
	private $controller;

	/** @var AIPS_Job_Repository */
	private $repository;

	/** @var AIPS_Job_Manager */
	private $manager;

	/** @var AIPS_Cron_Manager */
	private $cron_manager;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();

		$registry           = new AIPS_Job_Registry();
		$this->repository   = new AIPS_Job_Repository();
		$this->cron_manager = new AIPS_Cron_Manager();
		$this->manager      = new AIPS_Job_Manager( $registry, $this->repository, $this->cron_manager );

		$this->clear_jobs();

		foreach ( array( 'aips_jobs_query', 'aips_jobs_get', 'aips_jobs_pause', 'aips_jobs_resume', 'aips_jobs_cancel', 'aips_jobs_retry' ) as $action ) {
			remove_all_actions( 'wp_ajax_' . $action );
		}

		$processes        = new AIPS_Background_Processes_Controller( $this->manager, $this->repository );
		$this->controller = new AIPS_Background_Jobs_Controller( $this->manager, $this->repository, $registry, $processes );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tearDown(): void {
		$this->clear_jobs();
		$_POST = array();
		parent::tearDown();
	}

	private function clear_jobs() {
		global $wpdb;
		// Not TRUNCATE: it commits, which would keep the history rows of each test.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_jobs" );
	}

	private function insert_job( string $type, string $status, array $extra = array() ): string {
		$job_id = wp_generate_uuid4();
		$this->repository->insert(
			array_merge(
				array(
					'job_id'     => $job_id,
					'job_type'   => $type,
					'group_name' => AIPS_Job_Registry::GROUP_SCHEDULES,
					'status'     => $status,
				),
				$extra
			)
		);

		return $job_id;
	}

	/**
	 * Make a job look like one created before 3.12.2, which stored no origin.
	 */
	private function remove_origin( string $job_id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'aips_jobs', array( 'origin_json' => null ), array( 'job_id' => $job_id ) );
	}

	/**
	 * Run an AJAX action and return the decoded JSON response.
	 *
	 * @param string $action Action without the wp_ajax_ prefix.
	 * @param array  $post   POST fields; a valid nonce is added unless 'nonce' is given.
	 * @return array
	 */
	private function call( string $action, array $post = array() ): array {
		$_POST = array_merge(
			array( 'nonce' => wp_create_nonce( AIPS_Background_Processes_Controller::NONCE_ACTION ) ),
			$post
		);

		try {
			$this->_handleAjax( $action );
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected: wp_send_json_* ends the request.
		} catch ( WPAjaxDieStopException $e ) {
			// Expected for some denied paths.
		}

		$response = json_decode( $this->_last_response, true );
		$this->_last_response = '';

		return is_array( $response ) ? $response : array();
	}

	// -------------------------------------------------------------------------
	// Routing and authorization
	// -------------------------------------------------------------------------

	public function test_actions_are_routed_through_registry() {
		foreach ( array( 'aips_jobs_query', 'aips_jobs_get', 'aips_jobs_pause', 'aips_jobs_resume', 'aips_jobs_cancel', 'aips_jobs_retry' ) as $action ) {
			$this->assertSame( 'AIPS_Background_Jobs_Controller', AIPS_Ajax_Registry::get_controller_for( $action ) );
		}
	}

	public function test_invalid_nonce_is_rejected() {
		$response = $this->call( 'aips_jobs_query', array( 'nonce' => 'bad-nonce' ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'invalid_nonce', $response['data']['code'] );
	}

	public function test_missing_nonce_is_rejected_for_actions() {
		$job_id = $this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, AIPS_Job_Record::STATUS_RUNNING );

		$response = $this->call( 'aips_jobs_cancel', array( 'nonce' => '', 'job_id' => $job_id ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $this->repository->find( $job_id )->get_status() );
	}

	public function test_non_admin_is_denied() {
		$job_id = $this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, AIPS_Job_Record::STATUS_FAILED );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );

		$query = $this->call( 'aips_jobs_query' );
		$this->assertFalse( $query['success'] );
		$this->assertSame( 'permission_denied', $query['data']['code'] );

		$retry = $this->call( 'aips_jobs_retry', array( 'job_id' => $job_id ) );
		$this->assertFalse( $retry['success'] );
		$this->assertSame( AIPS_Job_Record::STATUS_FAILED, $this->repository->find( $job_id )->get_status() );
	}

	// -------------------------------------------------------------------------
	// Filter parsing
	// -------------------------------------------------------------------------

	public function test_parse_filters_defaults() {
		$parsed = $this->controller->parse_filters( array() );

		$this->assertSame( 'all', $parsed['status'] );
		$this->assertSame( array(), $parsed['job_type'] );
		$this->assertSame( '', $parsed['group_name'] );
		$this->assertSame( '', $parsed['search'] );
		$this->assertSame( 1, $parsed['page'] );
		$this->assertSame( AIPS_Background_Jobs_Controller::PER_PAGE_DEFAULT, $parsed['per_page'] );
	}

	public function test_parse_filters_discards_unknown_values_and_clamps_paging() {
		$parsed = $this->controller->parse_filters(
			array(
				'status'     => 'processing',
				'job_type'   => array( 'not_a_type', AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, array( 'nested' ) ),
				'group_name' => 'made-up-group',
				'search'     => str_repeat( 'x', 500 ),
				'page'       => '-4',
				'per_page'   => '5000',
			)
		);

		$this->assertSame( 'all', $parsed['status'] );
		$this->assertSame( array( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION ), $parsed['job_type'] );
		$this->assertSame( '', $parsed['group_name'] );
		$this->assertSame( AIPS_Job_Repository::SEARCH_MAX_LENGTH, strlen( $parsed['search'] ) );
		$this->assertSame( 4, $parsed['page'] );
		$this->assertSame( AIPS_Background_Jobs_Controller::PER_PAGE_MAX, $parsed['per_page'] );
	}

	public function test_parse_filters_accepts_process_owned_unregistered_type_and_known_group() {
		$parsed = $this->controller->parse_filters(
			array(
				'status'     => 'open',
				'job_type'   => AIPS_Link_Index_Service::BACKFILL_JOB_TYPE,
				'group_name' => AIPS_Job_Registry::GROUP_INDEXER,
			)
		);

		$this->assertSame( 'open', $parsed['status'] );
		$this->assertSame( array( AIPS_Link_Index_Service::BACKFILL_JOB_TYPE ), $parsed['job_type'] );
		$this->assertSame( AIPS_Job_Registry::GROUP_INDEXER, $parsed['group_name'] );
	}

	// -------------------------------------------------------------------------
	// Query
	// -------------------------------------------------------------------------

	public function test_query_returns_rows_totals_and_status_counts() {
		$failed = $this->insert_job( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, AIPS_Job_Record::STATUS_FAILED, array( 'error_message' => 'Timeout', 'created_at' => time() - 10 ) );
		$this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, AIPS_Job_Record::STATUS_RUNNING, array( 'created_at' => time() - 20 ) );
		$this->insert_job( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, AIPS_Job_Record::STATUS_PAUSED, array( 'created_at' => time() - 30 ) );

		$response = $this->call( 'aips_jobs_query', array( 'status' => 'failed' ) );

		$this->assertTrue( $response['success'] );
		$data = $response['data'];
		$this->assertSame( 1, $data['total'] );
		$this->assertCount( 1, $data['jobs'] );
		$this->assertSame( $failed, $data['jobs'][0]['job_id'] );
		$this->assertTrue( $data['jobs'][0]['can_retry'] );
		$this->assertFalse( $data['jobs'][0]['can_cancel'] );
		$this->assertSame( 'Timeout', $data['jobs'][0]['error_message'] );

		// Counts ignore the status filter so every pill stays informative.
		$this->assertSame( 3, $data['status_counts']['all'] );
		$this->assertSame( 2, $data['status_counts']['open'] );
		$this->assertSame( 1, $data['status_counts']['failed'] );
		$this->assertSame( 1, $data['status_counts']['running'] );
		$this->assertSame( 0, $data['status_counts']['completed'] );
	}

	public function test_query_open_filter_and_type_filter() {
		$this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, AIPS_Job_Record::STATUS_COMPLETED );
		$running = $this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, AIPS_Job_Record::STATUS_RUNNING );
		$this->insert_job( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, AIPS_Job_Record::STATUS_PENDING );

		$result = $this->controller->query_jobs(
			$this->controller->parse_filters(
				array(
					'status'   => 'open',
					'job_type' => array( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION ),
				)
			)
		);

		$this->assertSame( 1, $result['total'] );
		$this->assertSame( $running, $result['jobs'][0]['job_id'] );
		$this->assertSame( 2, $result['status_counts']['all'] );
	}

	public function test_query_clamps_page_beyond_last() {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, AIPS_Job_Record::STATUS_COMPLETED, array( 'created_at' => time() - $i ) );
		}

		$result = $this->controller->query_jobs( $this->controller->parse_filters( array( 'page' => 9, 'per_page' => 2 ) ) );

		$this->assertSame( 2, $result['page'] );
		$this->assertSame( 2, $result['total_pages'] );
		$this->assertCount( 1, $result['jobs'] );
	}

	public function test_query_with_no_jobs() {
		$result = $this->controller->query_jobs( $this->controller->parse_filters( array() ) );

		$this->assertSame( 0, $result['total'] );
		$this->assertSame( array(), $result['jobs'] );
		$this->assertSame( 1, $result['page'] );
		$this->assertSame( 1, $result['total_pages'] );
	}

	// -------------------------------------------------------------------------
	// Formatting
	// -------------------------------------------------------------------------

	public function test_format_job_labels_and_process_ownership() {
		$job_id = $this->insert_job(
			AIPS_Job_Registry::TYPE_BULK_POST_GENERATION,
			AIPS_Job_Record::STATUS_RUNNING,
			array(
				'total'      => 10,
				'processed'  => 4,
				'created_at' => 1700000000,
			)
		);

		$row = $this->controller->format_job( $this->repository->find( $job_id ) );

		$this->assertSame( 'Bulk Post Generation', $row['type_label'] );
		$this->assertSame( 'bulk_generation', $row['process_key'] );
		$this->assertNotSame( '', $row['process_label'] );
		$this->assertSame( 40, $row['percent'] );
		$this->assertTrue( $row['is_managed'] );
		$this->assertTrue( $row['can_cancel'] );
		$this->assertFalse( $row['can_retry'] );
		$this->assertSame( 1700000000, $row['created_at'] );
		$this->assertNotSame( '', $row['created_at_display'] );
		$this->assertSame( '', $row['finished_at_display'] );
	}

	public function test_format_job_unregistered_type_is_read_only() {
		$job_id = $this->insert_job( AIPS_Link_Index_Service::BACKFILL_JOB_TYPE, AIPS_Job_Record::STATUS_FAILED );

		$row = $this->controller->format_job( $this->repository->find( $job_id ) );

		$this->assertFalse( $row['is_managed'] );
		$this->assertSame( 'Link index backfill', $row['type_label'] );
		$this->assertFalse( $row['can_cancel'] );
		$this->assertFalse( $row['can_retry'] );
		$this->assertSame( 'link_index_scan', $row['process_key'] );
		$this->assertStringContainsString( $row['process_label'], $row['read_only_reason'] );
	}

	public function test_format_job_truncates_long_error_in_list_but_not_in_details() {
		$long   = str_repeat( 'e', 1000 );
		$job_id = $this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, AIPS_Job_Record::STATUS_FAILED, array( 'error_message' => $long ) );
		$record = $this->repository->find( $job_id );

		$row = $this->controller->format_job( $record );
		$this->assertSame( AIPS_Background_Jobs_Controller::LIST_ERROR_MAX_CHARS, mb_strlen( $row['error_message'] ) );

		$details = $this->controller->format_job_details( $record );
		$this->assertSame( $long, $details['error_message'] );
	}

	// -------------------------------------------------------------------------
	// Details
	// -------------------------------------------------------------------------

	public function test_get_returns_origin_and_timeline_without_payload_or_result() {
		$job_id = $this->manager->dispatch(
			AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE,
			array( 'mode' => 'all' ),
			array( 'origin' => array( 'source' => AIPS_Job_Origin::SOURCE_PROCESSES ) )
		);
		$this->manager->pause( $job_id );

		$response = $this->call( 'aips_jobs_get', array( 'job_id' => $job_id ) );

		$this->assertTrue( $response['success'] );
		$job = $response['data']['job'];
		$this->assertArrayNotHasKey( 'payload_json', $job );
		$this->assertArrayNotHasKey( 'result_json', $job );
		$this->assertStringContainsString( 'Background Processes', $job['initiated_by'] );
		$this->assertStringContainsString( wp_get_current_user()->display_name, $job['initiated_by'] );
		$this->assertNotSame( '', $job['status_note'] );
		$this->assertTrue( $job['timeline_complete'] );
		$this->assertSame( array( 'paused' ), wp_list_pluck( $job['timeline'], 'status' ) );
	}

	/**
	 * @dataProvider provide_next_run_texts
	 */
	public function test_details_explain_the_next_run( string $status, string $expected ) {
		$next   = 1900000000;
		$job_id = $this->insert_job( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, $status, array( 'next_run_at' => $next ) );

		$details = $this->controller->get_job_details( $job_id );

		$this->assertSame( '' === $expected ? AIPS_DateTime::fromTimestamp( $next )->toDisplay() : $expected, $details['next_run_text'] );
		$this->assertSame( in_array( $status, array( 'pending', 'running' ), true ) ? $next : 0, $details['next_run_at'] );
	}

	public static function provide_next_run_texts(): array {
		return array(
			'pending'   => array( 'pending', '' ),
			'running'   => array( 'running', 'Running now' ),
			'paused'    => array( 'paused', 'None: job is paused' ),
			'completed' => array( 'completed', 'None: job is completed' ),
			'cancelled' => array( 'cancelled', 'None: job was stopped' ),
			'failed'    => array( 'failed', 'None: job failed' ),
		);
	}

	public function test_details_show_the_newest_activity() {
		$new    = $this->insert_job( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, 'pending', array( 'created_at' => 1700000000, 'updated_at' => 1700000000 ) );
		$worked = $this->insert_job( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, 'running', array( 'created_at' => 1700000000, 'updated_at' => 1700000000, 'started_at' => 1700000100, 'last_tick_at' => 1700005000 ) );
		$ended  = $this->insert_job( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, 'cancelled', array( 'created_at' => 1700000000, 'updated_at' => 1700009000 ) );

		$this->assertSame( 'None yet', $this->controller->get_job_details( $new )['last_activity'] );
		$this->assertSame( AIPS_DateTime::fromTimestamp( 1700005000 )->toDisplay(), $this->controller->get_job_details( $worked )['last_activity'] );
		$this->assertSame( AIPS_DateTime::fromTimestamp( 1700009000 )->toDisplay(), $this->controller->get_job_details( $ended )['last_activity'] );
	}

	public function test_get_flags_the_timeline_of_older_jobs() {
		$job_id = $this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, AIPS_Job_Record::STATUS_COMPLETED );
		$this->assertTrue( $this->controller->get_job_details( $job_id )['timeline_complete'] );

		$this->remove_origin( $job_id );
		$details = $this->controller->get_job_details( $job_id );

		$this->assertFalse( $details['timeline_complete'] );
		$this->assertSame( array(), $details['timeline'] );
	}

	public function test_get_unknown_job_returns_not_found() {
		$response = $this->call( 'aips_jobs_get', array( 'job_id' => wp_generate_uuid4() ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'aips_job_not_found', $response['data']['code'] );
	}

	public function test_get_rejects_malformed_job_id() {
		$response = $this->call( 'aips_jobs_get', array( 'job_id' => "x' OR 1=1 --" ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'invalid_request', $response['data']['code'] );
	}

	// -------------------------------------------------------------------------
	// Pause / Resume
	// -------------------------------------------------------------------------

	/**
	 * @dataProvider provide_actions_by_status
	 */
	public function test_row_actions_follow_the_status( string $status, array $expected ) {
		$job_id = $this->insert_job( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, $status );
		$row    = $this->controller->format_job( $this->repository->find( $job_id ) );

		$offered = array_values( array_filter( array( 'can_pause', 'can_resume', 'can_cancel', 'can_retry' ), static function ( $key ) use ( $row ) {
			return $row[ $key ];
		} ) );

		$this->assertSame( $expected, $offered );
	}

	public static function provide_actions_by_status(): array {
		return array(
			'running'   => array( 'running', array( 'can_pause', 'can_cancel' ) ),
			'pending'   => array( 'pending', array( 'can_pause', 'can_cancel' ) ),
			'paused'    => array( 'paused', array( 'can_resume', 'can_cancel' ) ),
			'failed'    => array( 'failed', array( 'can_retry' ) ),
			'completed' => array( 'completed', array() ),
			'cancelled' => array( 'cancelled', array() ),
		);
	}

	public function test_pause_and_resume_one_job() {
		$job_id = $this->manager->dispatch( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE );

		$paused = $this->call( 'aips_jobs_pause', array( 'job_id' => $job_id ) );
		$this->assertTrue( $paused['success'] );
		$this->assertTrue( $this->repository->find( $job_id )->is_paused() );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );

		$resumed = $this->call( 'aips_jobs_resume', array( 'job_id' => $job_id ) );
		$this->assertTrue( $resumed['success'] );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $resumed['data']['job']['status'] );
		$this->assertIsInt( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
	}

	public function test_pause_and_resume_need_permission_and_nonce() {
		$running = $this->insert_job( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, AIPS_Job_Record::STATUS_RUNNING );
		$paused  = $this->insert_job( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, AIPS_Job_Record::STATUS_PAUSED );

		$this->assertSame( 'invalid_nonce', $this->call( 'aips_jobs_pause', array( 'nonce' => 'bad', 'job_id' => $running ) )['data']['code'] );
		$this->assertSame( 'invalid_nonce', $this->call( 'aips_jobs_resume', array( 'nonce' => 'bad', 'job_id' => $paused ) )['data']['code'] );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'permission_denied', $this->call( 'aips_jobs_pause', array( 'job_id' => $running ) )['data']['code'] );
		$this->assertSame( 'permission_denied', $this->call( 'aips_jobs_resume', array( 'job_id' => $paused ) )['data']['code'] );

		$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $this->repository->find( $running )->get_status() );
		$this->assertTrue( $this->repository->find( $paused )->is_paused() );
	}

	public function test_pause_and_resume_refuse_the_wrong_status() {
		$done    = $this->insert_job( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, AIPS_Job_Record::STATUS_COMPLETED );
		$running = $this->insert_job( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, AIPS_Job_Record::STATUS_RUNNING );

		$this->assertSame( 'aips_job_cannot_pause', $this->call( 'aips_jobs_pause', array( 'job_id' => $done ) )['data']['code'] );
		$this->assertSame( 'aips_job_cannot_resume', $this->call( 'aips_jobs_resume', array( 'job_id' => $running ) )['data']['code'] );
	}

	public function test_resume_is_refused_while_another_single_run_job_is_active() {
		$paused = $this->insert_job( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS, AIPS_Job_Record::STATUS_PAUSED );
		$this->insert_job( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS, AIPS_Job_Record::STATUS_PENDING );

		$response = $this->call( 'aips_jobs_resume', array( 'job_id' => $paused ) );

		$this->assertSame( 'aips_job_type_active', $response['data']['code'] );
		$this->assertTrue( $this->repository->find( $paused )->is_paused() );
	}

	public function test_resume_lifts_a_used_up_ai_budget() {
		$paused = $this->insert_job(
			AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS,
			AIPS_Job_Record::STATUS_PAUSED,
			array( 'payload' => array( 'ai_budget' => 5 ), 'processed' => 5, 'total' => 20 )
		);

		$this->assertTrue( $this->call( 'aips_jobs_resume', array( 'job_id' => $paused ) )['success'] );
		$this->assertSame( 0, $this->repository->find( $paused )->get_payload()['ai_budget'] );
	}

	public function test_autolink_runs_point_to_the_link_report() {
		$job_id = $this->insert_job( AIPS_Autolink_Run_Service::JOB_TYPE, AIPS_Job_Record::STATUS_RUNNING );
		$row    = $this->controller->format_job( $this->repository->find( $job_id ) );

		$this->assertStringContainsString( 'Link Report', $row['read_only_reason'] );
		$this->assertFalse( $row['can_pause'] );
		$this->assertFalse( $row['can_cancel'] );
	}

	// -------------------------------------------------------------------------
	// Cancel / Retry
	// -------------------------------------------------------------------------

	public function test_cancel_open_job() {
		$job_id = $this->manager->dispatch( AIPS_Job_Registry::TYPE_LINK_INDEX_SCAN );

		$response = $this->call( 'aips_jobs_cancel', array( 'job_id' => $job_id ) );

		$this->assertTrue( $response['success'] );
		$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $response['data']['job']['status'] );
		$this->assertTrue( $this->repository->find( $job_id )->is_cancelled() );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
	}

	public function test_cancel_finished_job_is_refused() {
		$job_id = $this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, AIPS_Job_Record::STATUS_FAILED );

		$response = $this->call( 'aips_jobs_cancel', array( 'job_id' => $job_id ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'aips_job_cannot_cancel', $response['data']['code'] );
		$this->assertSame( AIPS_Job_Record::STATUS_FAILED, $this->repository->find( $job_id )->get_status() );
	}

	public function test_retry_failed_job() {
		$job_id = $this->insert_job(
			AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE,
			AIPS_Job_Record::STATUS_FAILED,
			array(
				'attempts'      => 2,
				'error_message' => 'Provider error',
			)
		);

		$response = $this->call( 'aips_jobs_retry', array( 'job_id' => $job_id ) );

		$this->assertTrue( $response['success'] );
		$record = $this->repository->find( $job_id );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $record->get_status() );
		$this->assertSame( 0, $record->get_attempts() );
		$this->assertIsInt( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
	}

	/**
	 * @dataProvider provide_statuses_that_block_a_retry
	 */
	public function test_retry_is_refused_while_another_single_run_job_is_open( string $status ) {
		$failed = $this->insert_job( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS, AIPS_Job_Record::STATUS_FAILED );
		$this->insert_job( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS, $status );

		$response = $this->call( 'aips_jobs_retry', array( 'job_id' => $failed ) );

		$this->assertSame( 'aips_job_type_open', $response['data']['code'] );
		$this->assertSame( AIPS_Job_Record::STATUS_FAILED, $this->repository->find( $failed )->get_status() );
	}

	public static function provide_statuses_that_block_a_retry(): array {
		return array( 'pending' => array( 'pending' ), 'running' => array( 'running' ), 'paused' => array( 'paused' ) );
	}

	public function test_retry_clears_the_old_finish_time() {
		$failed = $this->insert_job( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, AIPS_Job_Record::STATUS_FAILED, array( 'finished_at' => 1700000000 ) );

		$response = $this->call( 'aips_jobs_retry', array( 'job_id' => $failed ) );

		$this->assertTrue( $response['success'] );
		$this->assertSame( '', $response['data']['job']['finished_at_display'] );
	}

	public function test_failed_schedule_job_is_not_retryable() {
		$job_id = $this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, AIPS_Job_Record::STATUS_FAILED, array( 'error_message' => '2 of 3 posts generated before error' ) );

		$row = $this->controller->format_job( $this->repository->find( $job_id ) );
		$this->assertTrue( $row['is_managed'] );
		$this->assertFalse( $row['can_retry'] );
		$this->assertNotSame( '', $row['retry_note'] );

		$response = $this->call( 'aips_jobs_retry', array( 'job_id' => $job_id ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'aips_job_not_retryable', $response['data']['code'] );
		$this->assertSame( AIPS_Job_Record::STATUS_FAILED, $this->repository->find( $job_id )->get_status() );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ) );
	}

	public function test_non_retryable_types_are_filterable() {
		$filter = function () {
			return array();
		};
		add_filter( 'aips_jobs_non_retryable_types', $filter );

		$job_id = $this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, AIPS_Job_Record::STATUS_FAILED );
		$row    = $this->controller->format_job( $this->repository->find( $job_id ) );

		remove_filter( 'aips_jobs_non_retryable_types', $filter );

		$this->assertTrue( $row['can_retry'] );
		$this->assertSame( '', $row['retry_note'] );
	}

	public function test_retry_non_failed_job_is_refused() {
		$job_id = $this->insert_job( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, AIPS_Job_Record::STATUS_RUNNING );

		$response = $this->call( 'aips_jobs_retry', array( 'job_id' => $job_id ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'aips_job_cannot_retry', $response['data']['code'] );
		$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $this->repository->find( $job_id )->get_status() );
	}

	public function test_actions_on_link_index_backfill_are_refused() {
		$failed  = $this->insert_job( AIPS_Link_Index_Service::BACKFILL_JOB_TYPE, AIPS_Job_Record::STATUS_FAILED );
		$running = $this->insert_job( AIPS_Link_Index_Service::BACKFILL_JOB_TYPE, AIPS_Job_Record::STATUS_RUNNING );

		$retry = $this->call( 'aips_jobs_retry', array( 'job_id' => $failed ) );
		$this->assertFalse( $retry['success'] );
		$this->assertSame( 'aips_job_not_managed', $retry['data']['code'] );
		$this->assertSame( AIPS_Job_Record::STATUS_FAILED, $this->repository->find( $failed )->get_status() );
		$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $failed ) ) );

		$cancel = $this->call( 'aips_jobs_cancel', array( 'job_id' => $running ) );
		$this->assertFalse( $cancel['success'] );
		$this->assertSame( 'aips_job_not_managed', $cancel['data']['code'] );
		$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $this->repository->find( $running )->get_status() );
	}

	public function test_cancel_unknown_job_returns_not_found() {
		$response = $this->call( 'aips_jobs_cancel', array( 'job_id' => wp_generate_uuid4() ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'aips_job_not_found', $response['data']['code'] );
	}

	public function test_paused_schedule_job_says_that_it_holds_the_schedule() {
		$job_id = $this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, AIPS_Job_Record::STATUS_PAUSED );

		$this->assertStringContainsString( 'schedule makes no posts', $this->controller->get_job_details( $job_id )['status_note'] );
	}

	public function test_resume_fails_when_the_ai_budget_cannot_be_lifted() {
		$paused     = $this->insert_job(
			AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS,
			AIPS_Job_Record::STATUS_PAUSED,
			array( 'payload' => array( 'ai_budget' => 5 ), 'processed' => 5, 'total' => 20 )
		);
		$repository = new class() extends AIPS_Job_Repository {
			public function update( string $job_id, array $fields ): bool {
				return false;
			}
		};
		$processes  = new AIPS_Background_Processes_Controller( $this->manager, $repository );

		$this->assertFalse( $processes->resume_job( $this->repository->find( $paused ) ) );
		$this->assertTrue( $this->repository->find( $paused )->is_paused() );
	}

	/**
	 * @dataProvider provide_ways_to_open_a_job
	 */
	public function test_a_single_run_job_is_not_opened_while_another_request_opens_one( callable $open, string $status, string $code ) {
		$type   = AIPS_Job_Registry::TYPE_OFFER_EXPIRATION;
		$job_id = $this->insert_job( $type, $status );

		// The other request holds the lock on its own connection.
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', AIPS_Job_Type_Lock::get_key( $type ) ) ) );
		try {
			$processes = new AIPS_Background_Processes_Controller( $this->manager, $this->repository );
			$result    = $open( $this->controller, $processes, $job_id );
		} finally {
			$other->close();
		}

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $status, $this->repository->find( $job_id )->get_status() );
		$this->assertSame( 1, $this->repository->count() );
	}

	public static function provide_ways_to_open_a_job(): array {
		$process = static function ( string $action ): callable {
			return static function ( $jobs, $processes ) use ( $action ) {
				return $processes->control( AIPS_Deal_Expiration_Service::KEY, $action );
			};
		};

		return array(
			'resume job'     => array(
				static function ( $jobs, $processes, $job_id ) {
					return $jobs->resume_job( $job_id );
				},
				'paused',
				'aips_job_type_busy',
			),
			'retry job'      => array(
				static function ( $jobs, $processes, $job_id ) {
					return $jobs->retry_job( $job_id );
				},
				'failed',
				'aips_job_type_busy',
			),
			'start process'  => array( $process( AIPS_Background_Processes_Controller::ACTION_START ), 'failed', 'aips_job_type_busy' ),
			'resume process' => array( $process( AIPS_Background_Processes_Controller::ACTION_RESUME ), 'paused', 'aips_bg_cannot_resume' ),
		);
	}

	public function test_type_lock_is_released_after_an_exception() {
		$type = AIPS_Job_Registry::TYPE_OFFER_EXPIRATION;
		try {
			AIPS_Job_Type_Lock::run( $type, static function () {
				throw new RuntimeException( 'Stop.' );
			} );
			$this->fail( 'The exception must reach the caller.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Stop.', $e->getMessage() );
		}

		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$free  = $other->get_var( $other->prepare( 'SELECT IS_FREE_LOCK(%s)', AIPS_Job_Type_Lock::get_key( $type ) ) );
		$other->close();
		$this->assertSame( '1', $free );
	}

	public function test_a_failed_lookup_is_not_reported_as_a_missing_job() {
		global $wpdb;
		$job_id = $this->insert_job( AIPS_Job_Registry::TYPE_RELATIONSHIPS_RECOMPUTE, AIPS_Job_Record::STATUS_PENDING );
		$break  = static function ( $query ) use ( $job_id ) {
			return 0 === strpos( $query, 'SELECT' ) && false !== strpos( $query, $job_id ) ? 'SELECT broken FROM missing_table' : $query;
		};

		add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors( true );
		$result     = $this->controller->get_job_details( $job_id );
		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $break );

		$this->assertSame( 'aips_job_lookup_failed', $result->get_error_code() );
		$this->assertSame( 'aips_job_not_found', $this->controller->get_job_details( wp_generate_uuid4() )->get_error_code() );
	}

	public function test_names_in_the_list_are_loaded_together() {
		global $wpdb;
		$authors = new AIPS_Authors_Repository();
		$add     = function ( string $name ) use ( $authors ) {
			$author_id = $authors->create( array( 'name' => $name, 'field_niche' => 'Tech' ) );
			$this->insert_job( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS, AIPS_Job_Record::STATUS_COMPLETED, array( 'payload' => array( 'author_id' => $author_id ) ) );
		};
		$query   = function () use ( $wpdb ) {
			// A new controller, because names are kept for the request.
			$controller = new AIPS_Background_Jobs_Controller( $this->manager, $this->repository );
			$before     = $wpdb->num_queries;
			$jobs       = $controller->query_jobs( $controller->parse_filters( array() ) )['jobs'];
			return array( $wpdb->num_queries - $before, wp_list_pluck( $jobs, 'initiated_by' ) );
		};

		$add( 'Ada' );
		$query();
		list( $one ) = $query();
		$add( 'Ben' );
		$add( 'Cleo' );
		$this->insert_job( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS, AIPS_Job_Record::STATUS_COMPLETED, array( 'payload' => array( 'author_id' => 999999 ) ) );
		list( $four, $labels ) = $query();

		$this->assertSame( $one, $four );
		$this->assertEqualsCanonicalizing( array( 'Author: Ada · Manual', 'Author: Ben · Manual', 'Author: Cleo · Manual', 'Author: #999999 · Manual' ), $labels );
	}

	public function test_schedule_and_template_names_are_found() {
		$template_id = ( new AIPS_Template_Repository() )->create( array( 'name' => 'Weekly news', 'prompt_template' => 'Write.' ) );
		$schedule_id = ( new AIPS_Schedule_Repository() )->create( array( 'template_id' => $template_id, 'title' => 'Monday run', 'frequency' => 'daily', 'next_run' => time() + DAY_IN_SECONDS ) );
		$template    = $this->insert_job( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, 'completed', array( 'origin' => array( 'method' => AIPS_Generation_Trigger::METHOD_MANUAL, 'template_id' => $template_id ) ) );
		$schedule    = $this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, 'completed', array( 'origin' => array( 'method' => AIPS_Generation_Trigger::METHOD_AUTOMATIC, 'template_id' => $template_id, 'schedule_id' => $schedule_id ) ) );

		$labels = wp_list_pluck( $this->controller->query_jobs( $this->controller->parse_filters( array() ) )['jobs'], 'initiated_by', 'job_id' );
		$this->assertStringContainsString( 'Template: Weekly news', $labels[ $template ] );
		$this->assertStringContainsString( 'Schedule: Monday run', $labels[ $schedule ] );
	}

	/**
	 * @dataProvider provide_read_only_types
	 */
	public function test_pause_and_resume_are_refused_for_read_only_jobs( string $type, string $hook ) {
		$jobs = array(
			'aips_jobs_pause'  => AIPS_Job_Record::STATUS_RUNNING,
			'aips_jobs_resume' => AIPS_Job_Record::STATUS_PAUSED,
		);

		foreach ( $jobs as $action => $status ) {
			$job_id   = $this->insert_job( $type, $status );
			$response = $this->call( $action, array( 'job_id' => $job_id ) );

			$this->assertFalse( $response['success'], $action );
			$this->assertSame( 'aips_job_not_managed', $response['data']['code'], $action );
			$this->assertSame( $status, $this->repository->find( $job_id )->get_status(), $action );
			$this->assertFalse( $this->cron_manager->next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ), $action );
			$this->assertFalse( wp_next_scheduled( $hook, array( $job_id ) ), $action );
		}
	}

	public static function provide_read_only_types(): array {
		return array(
			'auto-link run'       => array( AIPS_Autolink_Run_Service::JOB_TYPE, AIPS_Autolink_Run_Service::TICK_HOOK ),
			'link index backfill' => array( AIPS_Link_Index_Service::BACKFILL_JOB_TYPE, AIPS_Job_Registry::DEFAULT_TICK_HOOK ),
		);
	}

	/**
	 * @dataProvider provide_status_notes
	 *
	 * @param string $type     Job type.
	 * @param string $status   Job status.
	 * @param int    $delay    Seconds until the next run.
	 * @param array  $extra    More column values.
	 * @param string $cooldown Reason of an active embeddings cooldown, or ''.
	 * @param string $expected Note; %s is the time of the next run.
	 */
	public function test_details_explain_why_a_job_waits( string $type, string $status, int $delay, array $extra, string $cooldown, string $expected ) {
		update_option( 'aips_indexer_paused_until', '' !== $cooldown ? time() + HOUR_IN_SECONDS : 0 );
		update_option( 'aips_indexer_pause_reason', $cooldown );
		$next   = time() + $delay;
		$job_id = $this->insert_job( $type, $status, array_merge( array( 'next_run_at' => $next ), $extra ) );

		$note = $this->controller->get_job_details( $job_id )['status_note'];

		$this->assertSame( sprintf( $expected, AIPS_DateTime::fromTimestamp( $next )->toDisplay() ), $note );
	}

	public function test_details_name_the_delay_between_ai_jobs() {
		update_option( 'aips_indexer_paused_until', 0 );
		AIPS_Config::get_instance()->set_option( 'aips_ai_job_delay_seconds', 120 );
		$type  = AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS;
		$paced = $this->insert_job( $type, AIPS_Job_Record::STATUS_PENDING, array( 'next_run_at' => time() + 100, 'started_at' => 1700000000 ) );
		$quota = $this->insert_job( $type, AIPS_Job_Record::STATUS_PENDING, array( 'next_run_at' => time() + 3600, 'started_at' => 1700000000 ) );

		$paced_note = $this->controller->get_job_details( $paced )['status_note'];
		$quota_note = $this->controller->get_job_details( $quota )['status_note'];
		AIPS_Config::get_instance()->set_option( 'aips_ai_job_delay_seconds', 0 );

		$this->assertStringStartsWith( 'Waiting for the delay between AI background jobs.', $paced_note );
		$this->assertStringStartsWith( 'Waiting for the embeddings quota.', $quota_note );
	}

	/**
	 * @dataProvider provide_paced_jobs
	 *
	 * @param string $type    Job type.
	 * @param array  $extra   More column values.
	 * @param int    $delay   Seconds until the next run.
	 * @param string $expects Start of the expected note.
	 */
	public function test_every_ai_job_type_names_the_delay( string $type, array $extra, int $delay, string $expects ) {
		update_option( 'aips_indexer_paused_until', 0 );
		AIPS_Config::get_instance()->set_option( 'aips_ai_job_delay_seconds', 120 );
		$job_id = $this->insert_job( $type, AIPS_Job_Record::STATUS_PENDING, array_merge( array( 'next_run_at' => time() + $delay ), $extra ) );

		$note = $this->controller->get_job_details( $job_id )['status_note'];
		AIPS_Config::get_instance()->set_option( 'aips_ai_job_delay_seconds', 0 );

		$this->assertStringStartsWith( $expects, $note );
	}

	public static function provide_paced_jobs(): array {
		$paced   = 'Waiting for the delay between AI background jobs.';
		$started = array( 'started_at' => 1700000000 );

		return array(
			'bulk generation'                => array( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, $started, 100, $paced ),
			'scheduled generation'           => array( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, array(), 100, $paced ),
			'embeddings deferred on 1st tick' => array( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS, array(), 100, $paced ),
			'no AI calls'                    => array( AIPS_Job_Registry::TYPE_BULK_POST_PUBLISH, $started, 100, 'Waiting to run at' ),
			'longer than the delay'          => array( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, $started, 3600, 'Waiting to run at' ),
		);
	}

	public static function provide_status_notes(): array {
		$bulk       = AIPS_Job_Registry::TYPE_BULK_POST_GENERATION;
		$embeddings = AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS;
		$indexing   = AIPS_Job_Registry::TYPE_INTERNAL_LINKS_INDEXING;
		$pending    = AIPS_Job_Record::STATUS_PENDING;
		$paused     = AIPS_Job_Record::STATUS_PAUSED;
		$started    = array( 'started_at' => 1700000000 );
		$waiting    = 'Waiting to run at %s.';
		$quota      = 'Waiting for the embeddings quota. Next try: %s.';

		return array(
			'AI limit reached'           => array( $embeddings, $paused, 0, array( 'payload' => array( 'ai_budget' => 5 ), 'processed' => 4, 'failed' => 1 ), '', 'Paused because it reached its AI call limit. Resuming it continues without that limit.' ),
			'paused below the AI limit'  => array( $embeddings, $paused, 0, array( 'payload' => array( 'ai_budget' => 5 ), 'processed' => 4 ), '', 'Paused. It does nothing until it is resumed.' ),
			'ordinary pause'             => array( $bulk, $paused, 0, array(), '', 'Paused. It does nothing until it is resumed.' ),
			'failed attempt'             => array( $bulk, $pending, 600, array( 'attempts' => 1 ), '', 'The last attempt failed. It tries again at %s.' ),
			'embeddings cooldown'        => array( $embeddings, $pending, 600, $started, 'Provider is busy.', 'Waiting: Provider is busy. Next try: %s.' ),
			'embeddings quota'           => array( $embeddings, $pending, 600, $started, '', $quota ),
			'indexing quota'             => array( $indexing, $pending, 600, $started, '', $quota ),
			'embeddings not started yet' => array( $embeddings, $pending, 600, array(), 'Provider is busy.', $waiting ),
			'ordinary wait'              => array( $bulk, $pending, 600, $started, 'Provider is busy.', $waiting ),
			// The clock may move on during the test, so stay clear of the exact limit.
			'just over the wait limit'   => array( $bulk, $pending, AIPS_Job_Manager::WAIT_SECONDS + 5, array(), '', $waiting ),
			'just under the wait limit'  => array( $bulk, $pending, AIPS_Job_Manager::WAIT_SECONDS - 1, array( 'attempts' => 1 ), '', '' ),
			'running'                    => array( $bulk, AIPS_Job_Record::STATUS_RUNNING, 600, array(), '', '' ),
			'completed'                  => array( $bulk, AIPS_Job_Record::STATUS_COMPLETED, 600, array(), '', '' ),
		);
	}

	public function test_other_types_may_resume_and_retry_while_one_is_active() {
		$type   = AIPS_Job_Registry::TYPE_BULK_POST_GENERATION;
		$paused = $this->insert_job( $type, AIPS_Job_Record::STATUS_PAUSED );
		$failed = $this->insert_job( $type, AIPS_Job_Record::STATUS_FAILED );
		$this->insert_job( $type, AIPS_Job_Record::STATUS_RUNNING );

		$this->assertTrue( $this->call( 'aips_jobs_resume', array( 'job_id' => $paused ) )['success'] );
		$this->assertTrue( $this->call( 'aips_jobs_retry', array( 'job_id' => $failed ) )['success'] );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $this->repository->find( $paused )->get_status() );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $this->repository->find( $failed )->get_status() );
	}
}

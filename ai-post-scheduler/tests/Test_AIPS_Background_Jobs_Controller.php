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

		foreach ( array( 'aips_jobs_query', 'aips_jobs_get', 'aips_jobs_cancel', 'aips_jobs_retry' ) as $action ) {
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
		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}aips_jobs" );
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
		foreach ( array( 'aips_jobs_query', 'aips_jobs_get', 'aips_jobs_cancel', 'aips_jobs_retry' ) as $action ) {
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

		$this->assertSame( substr( $job_id, 0, 8 ), $row['short_id'] );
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

	public function test_get_returns_payload_and_result_json() {
		$job_id = $this->insert_job(
			AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION,
			AIPS_Job_Record::STATUS_COMPLETED,
			array(
				'payload' => array( 'schedule_id' => 7 ),
				'result'  => array( 'post_id' => 42 ),
			)
		);

		$response = $this->call( 'aips_jobs_get', array( 'job_id' => $job_id ) );

		$this->assertTrue( $response['success'] );
		$job = $response['data']['job'];
		$this->assertSame( array( 'schedule_id' => 7 ), json_decode( $job['payload_json'], true ) );
		$this->assertSame( array( 'post_id' => 42 ), json_decode( $job['result_json'], true ) );
		$this->assertFalse( $job['payload_truncated'] );
	}

	public function test_get_returns_empty_string_for_empty_payload_and_result() {
		$job_id = $this->insert_job( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION, AIPS_Job_Record::STATUS_PENDING );

		$details = $this->controller->get_job_details( $job_id );

		$this->assertSame( '', $details['payload_json'] );
		$this->assertSame( '', $details['result_json'] );
	}

	public function test_get_truncates_huge_payload() {
		$job_id = $this->insert_job(
			AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION,
			AIPS_Job_Record::STATUS_COMPLETED,
			array( 'payload' => array( 'blob' => str_repeat( 'a', AIPS_Background_Jobs_Controller::DETAIL_JSON_MAX_BYTES + 100 ) ) )
		);

		$details = $this->controller->get_job_details( $job_id );

		$this->assertTrue( $details['payload_truncated'] );
		$this->assertSame( AIPS_Background_Jobs_Controller::DETAIL_JSON_MAX_BYTES, strlen( $details['payload_json'] ) );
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
}

<?php
/**
 * Tests for AIPS_Job_Repository and AIPS_Job_Record (issue #2376 Slice 1).
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Job_Repository extends WP_UnitTestCase {

	/** @var AIPS_Job_Repository */
	private $repository;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		$this->repository = new AIPS_Job_Repository();
		$this->clear_jobs_table();
	}

	public function tearDown(): void {
		$this->clear_jobs_table();
		parent::tearDown();
	}

	private function clear_jobs_table() {
		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}aips_jobs" );
	}

	public function test_insert_and_find_job_record() {
		$job_id  = wp_generate_uuid4();
		$payload = array( 'items' => array( 1, 2, 3 ), 'scope' => 'test' );

		$inserted = $this->repository->insert(
			array(
				'job_id'       => $job_id,
				'job_type'     => 'test_slice',
				'group_name'   => 'aips-test-group',
				'status'       => AIPS_Job_Record::STATUS_PENDING,
				'total'        => 3,
				'processed'    => 0,
				'payload_json' => wp_json_encode( $payload ),
			)
		);

		$this->assertTrue( $inserted );

		$record = $this->repository->find( $job_id );
		$this->assertInstanceOf( AIPS_Job_Record::class, $record );
		$this->assertSame( $job_id, $record->get_job_id() );
		$this->assertSame( 'test_slice', $record->get_job_type() );
		$this->assertSame( 'aips-test-group', $record->get_group_name() );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $record->get_status() );
		$this->assertTrue( $record->is_active() );
		$this->assertSame( 3, $record->get_total() );
		$this->assertSame( 0, $record->get_processed() );
		$this->assertSame( $payload, $record->get_payload() );
		$this->assertSame( 0.0, $record->get_progress_percentage() );
	}

	public function test_update_and_increment_progress() {
		$job_id = wp_generate_uuid4();
		$this->repository->insert(
			array(
				'job_id'   => $job_id,
				'job_type' => 'test_slice',
				'total'    => 10,
			)
		);

		// Increment progress
		$updated = $this->repository->increment_progress( $job_id, 4, 1, 100 );
		$this->assertTrue( $updated );

		$record = $this->repository->find( $job_id );
		$this->assertSame( 4, $record->get_processed() );
		$this->assertSame( 1, $record->get_failed() );
		$this->assertSame( 100, $record->get_cursor_id() );
		$this->assertSame( 50.0, $record->get_progress_percentage() );

		// Update status and result
		$result_data = array( 'completed_items' => 4 );
		$this->repository->update(
			$job_id,
			array(
				'status' => AIPS_Job_Record::STATUS_COMPLETED,
				'result' => $result_data,
			)
		);

		$record = $this->repository->find( $job_id );
		$this->assertTrue( $record->is_completed() );
		$this->assertSame( $result_data, $record->get_result() );
	}

	public function test_query_filtering_and_active_jobs() {
		$id1 = wp_generate_uuid4();
		$id2 = wp_generate_uuid4();
		$id3 = wp_generate_uuid4();

		$this->repository->insert(
			array(
				'job_id'     => $id1,
				'job_type'   => 'type_a',
				'status'     => AIPS_Job_Record::STATUS_PENDING,
				'group_name' => 'group_1',
			)
		);
		$this->repository->insert(
			array(
				'job_id'     => $id2,
				'job_type'   => 'type_a',
				'status'     => AIPS_Job_Record::STATUS_RUNNING,
				'group_name' => 'group_1',
			)
		);
		$this->repository->insert(
			array(
				'job_id'     => $id3,
				'job_type'   => 'type_b',
				'status'     => AIPS_Job_Record::STATUS_COMPLETED,
				'group_name' => 'group_2',
			)
		);

		// Count
		$this->assertSame( 3, $this->repository->count() );
		$this->assertSame( 2, $this->repository->count( array( 'job_type' => 'type_a' ) ) );
		$this->assertSame( 1, $this->repository->count( array( 'status' => AIPS_Job_Record::STATUS_COMPLETED ) ) );

		// Active jobs
		$active = $this->repository->get_active_jobs();
		$this->assertCount( 2, $active );

		$active_type_a = $this->repository->get_active_jobs( 'type_a' );
		$this->assertCount( 2, $active_type_a );

		$active_type_b = $this->repository->get_active_jobs( 'type_b' );
		$this->assertCount( 0, $active_type_b );

		// Query pagination
		$queried = $this->repository->query( array( 'group_name' => 'group_1' ), 10, 0 );
		$this->assertCount( 2, $queried );
	}

	/**
	 * Seed a fixed set of jobs for the filtering tests (issue #2455).
	 *
	 * @return array<string,string> Map of label => job_id.
	 */
	private function seed_filter_fixture(): array {
		$base = time() - 1000;
		$rows = array(
			'a_pending'   => array( 'type_a', 'group_1', AIPS_Job_Record::STATUS_PENDING, null ),
			'a_running'   => array( 'type_a', 'group_1', AIPS_Job_Record::STATUS_RUNNING, null ),
			'a_paused'    => array( 'type_a', 'group_2', AIPS_Job_Record::STATUS_PAUSED, null ),
			'b_failed'    => array( 'type_b', 'group_2', AIPS_Job_Record::STATUS_FAILED, 'Provider timeout after 30s' ),
			'b_completed' => array( 'type_b', 'group_2', AIPS_Job_Record::STATUS_COMPLETED, null ),
			'c_cancelled' => array( 'type_c', 'group_3', AIPS_Job_Record::STATUS_CANCELLED, 'Rate limit 100% used_up' ),
		);

		$ids = array();
		$i   = 0;
		foreach ( $rows as $label => $row ) {
			$ids[ $label ] = wp_generate_uuid4();
			$this->repository->insert(
				array(
					'job_id'        => $ids[ $label ],
					'job_type'      => $row[0],
					'group_name'    => $row[1],
					'status'        => $row[2],
					'error_message' => $row[3],
					'created_at'    => $base + ( $i++ * 10 ),
				)
			);
		}

		return $ids;
	}

	/**
	 * @param AIPS_Job_Record[] $records
	 * @return string[]
	 */
	private function ids_of( array $records ): array {
		return array_map(
			function ( $record ) {
				return $record->get_job_id();
			},
			$records
		);
	}

	public function test_query_accepts_status_array() {
		$ids = $this->seed_filter_fixture();

		$open = array( AIPS_Job_Record::STATUS_PENDING, AIPS_Job_Record::STATUS_RUNNING, AIPS_Job_Record::STATUS_PAUSED );

		$this->assertSame( 3, $this->repository->count( array( 'status' => $open ) ) );
		$this->assertEqualsCanonicalizing(
			array( $ids['a_pending'], $ids['a_running'], $ids['a_paused'] ),
			$this->ids_of( $this->repository->query( array( 'status' => $open ) ) )
		);
	}

	public function test_query_accepts_job_type_array() {
		$ids = $this->seed_filter_fixture();

		$filters = array( 'job_type' => array( 'type_b', 'type_c' ) );

		$this->assertSame( 3, $this->repository->count( $filters ) );
		$this->assertEqualsCanonicalizing(
			array( $ids['b_failed'], $ids['b_completed'], $ids['c_cancelled'] ),
			$this->ids_of( $this->repository->query( $filters ) )
		);
	}

	public function test_empty_filter_values_mean_no_filter() {
		$this->seed_filter_fixture();

		$this->assertSame( 6, $this->repository->count( array( 'status' => array() ) ) );
		$this->assertSame( 6, $this->repository->count( array( 'status' => array( '', '' ) ) ) );
		$this->assertSame( 6, $this->repository->count( array( 'job_type' => '', 'group_name' => '', 'search' => '   ' ) ) );
	}

	public function test_unknown_status_matches_nothing() {
		$this->seed_filter_fixture();

		// The repository never widens a non-empty filter: an unknown value matches no rows.
		$this->assertSame( 0, $this->repository->count( array( 'status' => 'processing' ) ) );
		$this->assertSame( array(), $this->repository->query( array( 'status' => array( 'bogus' ) ) ) );
	}

	public function test_combined_filters() {
		$ids = $this->seed_filter_fixture();

		$filters = array(
			'job_type'   => 'type_a',
			'group_name' => 'group_1',
			'status'     => array( AIPS_Job_Record::STATUS_RUNNING, AIPS_Job_Record::STATUS_PAUSED ),
		);

		$this->assertSame( 1, $this->repository->count( $filters ) );
		$this->assertSame( array( $ids['a_running'] ), $this->ids_of( $this->repository->query( $filters ) ) );
	}

	public function test_search_matches_job_id_prefix() {
		$ids    = $this->seed_filter_fixture();
		$prefix = substr( $ids['b_completed'], 0, 8 );

		$results = $this->ids_of( $this->repository->query( array( 'search' => $prefix ) ) );

		$this->assertContains( $ids['b_completed'], $results );
		$this->assertSame( count( $results ), $this->repository->count( array( 'search' => $prefix ) ) );
	}

	public function test_search_does_not_match_job_id_middle() {
		$ids    = $this->seed_filter_fixture();
		$middle = substr( $ids['b_completed'], 9, 4 );

		// Only a prefix of job_id counts; the middle must not match unless an error message contains it.
		$this->assertNotContains(
			$ids['b_completed'],
			$this->ids_of( $this->repository->query( array( 'search' => $middle ) ) )
		);
	}

	public function test_search_matches_error_message_substring_and_combines_with_filters() {
		$ids = $this->seed_filter_fixture();

		$this->assertSame(
			array( $ids['b_failed'] ),
			$this->ids_of( $this->repository->query( array( 'search' => 'timeout' ) ) )
		);
		$this->assertSame( 0, $this->repository->count( array( 'search' => 'timeout', 'status' => AIPS_Job_Record::STATUS_COMPLETED ) ) );
	}

	public function test_search_escapes_like_wildcards() {
		$ids = $this->seed_filter_fixture();

		// "100%" must match the literal text, and "%" alone must not match every row.
		$this->assertSame(
			array( $ids['c_cancelled'] ),
			$this->ids_of( $this->repository->query( array( 'search' => '100%' ) ) )
		);
		$this->assertSame( 1, $this->repository->count( array( 'search' => '%' ) ) );
		// Unescaped, "_" would match any single character (every row); escaped it is literal.
		$this->assertSame( 1, $this->repository->count( array( 'search' => '_' ) ) );
	}

	public function test_query_pagination_is_newest_first_and_matches_count() {
		$ids = $this->seed_filter_fixture();

		$page_1 = $this->ids_of( $this->repository->query( array(), 4, 0 ) );
		$page_2 = $this->ids_of( $this->repository->query( array(), 4, 4 ) );

		$this->assertSame( array( $ids['c_cancelled'], $ids['b_completed'], $ids['b_failed'], $ids['a_paused'] ), $page_1 );
		$this->assertSame( array( $ids['a_running'], $ids['a_pending'] ), $page_2 );
		$this->assertSame( 6, $this->repository->count() );
	}

	public function test_get_status_counts_returns_every_requested_status() {
		$this->seed_filter_fixture();

		$all = array( 'pending', 'running', 'paused', 'failed', 'completed', 'cancelled' );

		$this->assertSame(
			array( 'pending' => 1, 'running' => 1, 'paused' => 1, 'failed' => 1, 'completed' => 1, 'cancelled' => 1 ),
			$this->repository->get_status_counts( $all )
		);
	}

	public function test_get_status_counts_default_arguments_are_unchanged() {
		$this->seed_filter_fixture();

		$this->assertSame(
			array( 'pending' => 1, 'running' => 1, 'failed' => 1 ),
			$this->repository->get_status_counts()
		);
	}

	public function test_get_status_counts_applies_filters_but_ignores_status() {
		$this->seed_filter_fixture();

		$counts = $this->repository->get_status_counts(
			array( 'pending', 'running', 'paused', 'failed' ),
			array(
				'job_type' => 'type_a',
				'status'   => AIPS_Job_Record::STATUS_FAILED,
			)
		);

		$this->assertSame( array( 'pending' => 1, 'running' => 1, 'paused' => 1, 'failed' => 0 ), $counts );

		$by_search = $this->repository->get_status_counts( array( 'failed', 'cancelled' ), array( 'search' => 'timeout' ) );
		$this->assertSame( array( 'failed' => 1, 'cancelled' => 0 ), $by_search );
	}

	public function test_prune_finished_jobs() {
		$id_active    = wp_generate_uuid4();
		$id_finished1 = wp_generate_uuid4();
		$id_finished2 = wp_generate_uuid4();

		$old_time = time() - 1000;
		$now      = time();

		$this->repository->insert(
			array(
				'job_id'     => $id_active,
				'status'     => AIPS_Job_Record::STATUS_RUNNING,
				'updated_at' => $old_time,
			)
		);
		$this->repository->insert(
			array(
				'job_id'     => $id_finished1,
				'status'     => AIPS_Job_Record::STATUS_COMPLETED,
				'updated_at' => $old_time,
			)
		);
		$this->repository->insert(
			array(
				'job_id'     => $id_finished2,
				'status'     => AIPS_Job_Record::STATUS_FAILED,
				'updated_at' => $now,
			)
		);

		// Prune jobs older than time() - 500
		$deleted = $this->repository->prune_finished( time() - 500 );
		$this->assertSame( 1, $deleted );

		$this->assertNotNull( $this->repository->find( $id_active ) );
		$this->assertNull( $this->repository->find( $id_finished1 ) );
		$this->assertNotNull( $this->repository->find( $id_finished2 ) );
	}

	public function test_get_totals_on_empty_table_returns_zeroes() {
		$totals = $this->repository->get_totals();

		$this->assertSame( array( 'total' => 0, 'processed' => 0 ), $totals );
	}

	public function test_get_totals_without_types_counts_every_job() {
		$this->repository->insert( array( 'job_id' => wp_generate_uuid4(), 'job_type' => 'type_a', 'processed' => 3 ) );
		$this->repository->insert( array( 'job_id' => wp_generate_uuid4(), 'job_type' => 'type_b', 'processed' => 5 ) );
		$this->repository->insert( array( 'job_id' => wp_generate_uuid4(), 'job_type' => 'type_c', 'processed' => 0 ) );

		$totals = $this->repository->get_totals();

		$this->assertSame( 3, $totals['total'] );
		$this->assertSame( 8, $totals['processed'] );
	}

	public function test_update_if_status_writes_only_while_the_status_still_matches() {
		$job_id = wp_generate_uuid4();
		$this->repository->insert(
			array(
				'job_id'   => $job_id,
				'job_type' => 'test_slice',
				'status'   => AIPS_Job_Record::STATUS_RUNNING,
			)
		);

		// An admin stops the job while its slice runs, so the running guard matches no row.
		$this->repository->update( $job_id, array( 'status' => AIPS_Job_Record::STATUS_CANCELLED ) );
		$written = $this->repository->update_if_status(
			$job_id,
			AIPS_Job_Record::STATUS_RUNNING,
			array( 'status' => AIPS_Job_Record::STATUS_COMPLETED )
		);

		$this->assertSame( 0, $written );
		$this->assertTrue( $this->repository->find( $job_id )->is_cancelled() );

		// A job that is still running takes the guarded write.
		$running_id = wp_generate_uuid4();
		$this->repository->insert(
			array(
				'job_id'   => $running_id,
				'job_type' => 'test_slice',
				'status'   => AIPS_Job_Record::STATUS_RUNNING,
			)
		);

		$written = $this->repository->update_if_status(
			$running_id,
			AIPS_Job_Record::STATUS_RUNNING,
			array( 'status' => AIPS_Job_Record::STATUS_COMPLETED )
		);

		$this->assertSame( 1, $written );
		$this->assertTrue( $this->repository->find( $running_id )->is_completed() );
	}

	public function test_get_totals_scopes_to_requested_job_types() {
		$this->repository->insert( array( 'job_id' => wp_generate_uuid4(), 'job_type' => 'bulk_post_generation', 'processed' => 4 ) );
		$this->repository->insert( array( 'job_id' => wp_generate_uuid4(), 'job_type' => 'bulk_batch_slice', 'processed' => 6 ) );
		$this->repository->insert( array( 'job_id' => wp_generate_uuid4(), 'job_type' => 'link_index_scan', 'processed' => 100 ) );

		$totals = $this->repository->get_totals( array( 'bulk_post_generation', 'bulk_batch_slice' ) );

		$this->assertSame( 2, $totals['total'] );
		$this->assertSame( 10, $totals['processed'] );
	}

	public function test_get_totals_ignores_empty_type_entries() {
		$this->repository->insert( array( 'job_id' => wp_generate_uuid4(), 'job_type' => 'type_a', 'processed' => 2 ) );
		$this->repository->insert( array( 'job_id' => wp_generate_uuid4(), 'job_type' => 'type_b', 'processed' => 7 ) );

		// Blank entries are filtered out, so this behaves like "all jobs".
		$totals = $this->repository->get_totals( array( '', null ) );

		$this->assertSame( 2, $totals['total'] );
		$this->assertSame( 9, $totals['processed'] );
	}
}

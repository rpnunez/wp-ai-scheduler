<?php
/**
 * Tests for AIPS_Author_Topics_Repository — daily count aggregation.
 *
 * @package AI_Post_Scheduler
 */

class AIPS_Author_Topics_Repository_Test extends WP_UnitTestCase {

	/** @var AIPS_Author_Topics_Repository */
	private $repository;

	/** @var AIPS_Authors_Repository */
	private $authors_repository;

	/** @var int */
	private $author_id;

	public function setUp(): void {
		parent::setUp();

		$this->repository       = new AIPS_Author_Topics_Repository();
		$this->authors_repository = new AIPS_Authors_Repository();

		$this->author_id = $this->authors_repository->create( array(
			'name'        => 'Daily Count Test Author',
			'field_niche' => 'Testing',
			'is_active'   => 1,
		) );
	}

	public function tearDown(): void {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_author_topics WHERE author_id = " . (int) $this->author_id );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_authors WHERE id = " . (int) $this->author_id );

		parent::tearDown();
	}

	/**
	 * Test that get_daily_topic_counts returns correct per-day counts.
	 */
	public function test_get_daily_topic_counts_returns_per_day_counts() {
		global $wpdb;

		if ( property_exists( $wpdb, 'get_results_return_val' ) ) {
			$this->markTestSkipped( 'get_daily_topic_counts requires a real wpdb instance.' );
		}

		$table     = $wpdb->prefix . 'aips_author_topics';
		$today     = gmdate( 'Y-m-d' );
		$yesterday = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );
		$extra_ids = array();

		// Insert 3 topics for today and 2 for yesterday.
		foreach ( range( 1, 3 ) as $i ) {
			$wpdb->insert(
				$table,
				array(
					'author_id'   => $this->author_id,
					'topic_title' => 'Today topic ' . $i,
					'status'      => 'pending',
					'generated_at'=> strtotime( $today . ' 09:00:00' ),
				),
				array( '%d', '%s', '%s', '%d' )
			);
			$extra_ids[] = $wpdb->insert_id;
		}

		foreach ( range( 1, 2 ) as $i ) {
			$wpdb->insert(
				$table,
				array(
					'author_id'   => $this->author_id,
					'topic_title' => 'Yesterday topic ' . $i,
					'status'      => 'pending',
					'generated_at'=> strtotime( $yesterday . ' 09:00:00' ),
				),
				array( '%d', '%s', '%s', '%d' )
			);
			$extra_ids[] = $wpdb->insert_id;
		}

		$result = $this->repository->get_daily_topic_counts( 14 );

		// Today's bucket should have 3 topics.
		$this->assertArrayHasKey( $today, $result, 'Today should have a bucket in the result.' );
		$this->assertSame( 3, $result[$today], 'Expected 3 topics today.' );

		// Yesterday's bucket should have 2 topics.
		$this->assertArrayHasKey( $yesterday, $result, 'Yesterday should have a bucket in the result.' );
		$this->assertSame( 2, $result[$yesterday], 'Expected 2 topics yesterday.' );

		// A date outside the 14-day window must not appear.
		$out_of_range = gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS );
		$this->assertArrayNotHasKey( $out_of_range, $result, 'Out-of-range date should not appear.' );

		// Clean up extra rows.
		foreach ( $extra_ids as $id ) {
			$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
		}
	}

	/**
	 * Test that get_daily_topic_counts omits days with no records.
	 */
	public function test_get_daily_topic_counts_omits_empty_days() {
		global $wpdb;

		if ( property_exists( $wpdb, 'get_results_return_val' ) ) {
			$this->markTestSkipped( 'get_daily_topic_counts requires a real wpdb instance.' );
		}

		$result = $this->repository->get_daily_topic_counts( 1 );

		$this->assertIsArray( $result );

		// Every returned key must be a valid Y-m-d string.
		foreach ( array_keys( $result ) as $day ) {
			$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}$/', $day );
		}

		// Every value must be a positive integer.
		foreach ( $result as $count ) {
			$this->assertIsInt( $count );
			$this->assertGreaterThan( 0, $count );
		}
	}

	/**
	 * Test that get_daily_topic_counts respects the $days window.
	 */
	public function test_get_daily_topic_counts_respects_days_window() {
		global $wpdb;

		if ( property_exists( $wpdb, 'get_results_return_val' ) ) {
			$this->markTestSkipped( 'get_daily_topic_counts requires a real wpdb instance.' );
		}

		$table        = $wpdb->prefix . 'aips_author_topics';
		$far_past_day = gmdate( 'Y-m-d', time() - 60 * DAY_IN_SECONDS );

		// Insert a topic 60 days ago (outside the 14-day window).
		$wpdb->insert(
			$table,
			array(
				'author_id'   => $this->author_id,
				'topic_title' => 'Old topic outside window',
				'status'      => 'pending',
				'generated_at'=> strtotime( $far_past_day . ' 12:00:00' ),
			),
			array( '%d', '%s', '%s', '%d' )
		);
		$inserted_id = $wpdb->insert_id;

		$result = $this->repository->get_daily_topic_counts( 14 );

		$this->assertArrayNotHasKey( $far_past_day, $result, 'Topic 60 days ago should not appear in a 14-day window.' );

		$wpdb->delete( $table, array( 'id' => $inserted_id ), array( '%d' ) );
	}

	public function test_record_generation_failure_caps_attempts_and_sinks_failing_topics() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_author_topics';

		$wpdb->insert(
			$table,
			array(
				'author_id'   => $this->author_id,
				'topic_title' => 'Failing Older Topic',
				'status'      => 'approved',
			),
			array( '%d', '%s', '%s' )
		);
		$failing_id = (int) $wpdb->insert_id;

		$wpdb->insert(
			$table,
			array(
				'author_id'   => $this->author_id,
				'topic_title' => 'Healthy Newer Topic',
				'status'      => 'approved',
			),
			array( '%d', '%s', '%s' )
		);
		$healthy_id = (int) $wpdb->insert_id;

		// 1st failure: attempts becomes 1, still approved, sinks behind healthy topic (attempts=0).
		$attempts = $this->repository->record_generation_failure( $failing_id, 'Policy error', 3 );
		$this->assertSame( 1, $attempts );

		$next = $this->repository->get_approved_for_generation( $this->author_id, 1 );
		$this->assertCount( 1, $next );
		$this->assertSame( $healthy_id, (int) $next[0]->id, 'Lower-attempt newer topic must be picked before higher-attempt older topic.' );

		// 2nd and 3rd failures: transitions to needs_attention and is excluded from queue.
		$this->repository->record_generation_failure( $failing_id, 'Policy error 2', 3 );
		$attempts = $this->repository->record_generation_failure( $failing_id, 'Policy error 3', 3 );
		$this->assertSame( 3, $attempts );

		$row = $this->repository->get_by_id( $failing_id );
		$this->assertSame( 'needs_attention', $row->status );

		$remaining = $this->repository->get_approved_for_generation( $this->author_id, 10 );
		$remaining_ids = array_map( function ( $r ) { return (int) $r->id; }, $remaining );
		$this->assertNotContains( $failing_id, $remaining_ids, 'Exhausted topic must not be returned by get_approved_for_generation().' );

		$wpdb->delete( $table, array( 'id' => $failing_id ), array( '%d' ) );
		$wpdb->delete( $table, array( 'id' => $healthy_id ), array( '%d' ) );
	}

	public function test_update_status_to_approved_resets_attempts_last_error_and_claimed_at() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_author_topics';

		$wpdb->insert(
			$table,
			array(
				'author_id'   => $this->author_id,
				'topic_title' => 'Exhausted Single Topic',
				'status'      => 'needs_attention',
				'attempts'    => 3,
				'last_error'  => 'Deterministic error',
				'claimed_at'  => time(),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%d' )
		);
		$topic_id = (int) $wpdb->insert_id;

		$this->repository->update_status( $topic_id, 'approved', 1 );

		$row = $this->repository->get_by_id( $topic_id );
		$this->assertSame( 'approved', $row->status );
		$this->assertSame( 0, (int) $row->attempts );
		$this->assertNull( $row->last_error );
		$this->assertSame( 0, (int) $row->claimed_at );

		$eligible_ids = array_map(
			function ( $r ) { return (int) $r->id; },
			$this->repository->get_approved_for_generation( $this->author_id, 10 )
		);
		$this->assertContains( $topic_id, $eligible_ids );

		$wpdb->delete( $table, array( 'id' => $topic_id ), array( '%d' ) );
	}

	public function test_update_status_bulk_to_approved_resets_attempts_last_error_and_claimed_at() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_author_topics';

		$ids = array();
		for ( $i = 1; $i <= 2; $i++ ) {
			$wpdb->insert(
				$table,
				array(
					'author_id'   => $this->author_id,
					'topic_title' => 'Exhausted Bulk Topic ' . $i,
					'status'      => 'needs_attention',
					'attempts'    => 3,
					'last_error'  => 'Deterministic error ' . $i,
					'claimed_at'  => time(),
				),
				array( '%d', '%s', '%s', '%d', '%s', '%d' )
			);
			$ids[] = (int) $wpdb->insert_id;
		}

		$this->repository->update_status_bulk( $ids, 'approved', 1 );

		foreach ( $ids as $topic_id ) {
			$row = $this->repository->get_by_id( $topic_id );
			$this->assertSame( 'approved', $row->status );
			$this->assertSame( 0, (int) $row->attempts );
			$this->assertNull( $row->last_error );
			$this->assertSame( 0, (int) $row->claimed_at );
		}

		$eligible_ids = array_map(
			function ( $r ) { return (int) $r->id; },
			$this->repository->get_approved_for_generation( $this->author_id, 10 )
		);
		foreach ( $ids as $topic_id ) {
			$this->assertContains( $topic_id, $eligible_ids );
			$wpdb->delete( $table, array( 'id' => $topic_id ), array( '%d' ) );
		}
	}

	public function test_record_generation_failure_redacts_secrets_and_guards_invalid_topic_and_status() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_author_topics';

		$this->assertSame( 0, $this->repository->record_generation_failure( 0, 'Should ignore' ) );

		$wpdb->insert(
			$table,
			array(
				'author_id'   => $this->author_id,
				'topic_title' => 'Secret Error Topic',
				'status'      => 'approved',
			),
			array( '%d', '%s', '%s' )
		);
		$topic_id = (int) $wpdb->insert_id;

		$empty_filter = function () { return '!!!'; };
		add_filter( 'aips_author_topic_terminal_status', $empty_filter );

		try {
			$attempts = $this->repository->record_generation_failure(
				$topic_id,
				'Request failed using sk-proj-1234567890abcdef1234567890',
				1
			);
			$this->assertSame( 1, $attempts );

			$row = $this->repository->get_by_id( $topic_id );
			$this->assertSame( 'needs_attention', $row->status, 'Empty sanitized terminal status must fall back to needs_attention.' );
			$this->assertStringNotContainsString( 'sk-proj-1234567890abcdef1234567890', (string) $row->last_error );
			$this->assertStringContainsString( 'sk-***[REDACTED_API_KEY]***', (string) $row->last_error );
		} finally {
			remove_filter( 'aips_author_topic_terminal_status', $empty_filter );
			$wpdb->delete( $table, array( 'id' => $topic_id ), array( '%d' ) );
		}
	}

	public function test_get_approved_for_generation_keyset_pagination_with_mixed_attempts() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_author_topics';

		$wpdb->insert( $table, array( 'author_id' => $this->author_id, 'topic_title' => 'Retried Older', 'status' => 'approved', 'attempts' => 1 ), array( '%d', '%s', '%s', '%d' ) );
		$id1 = (int) $wpdb->insert_id;
		$wpdb->insert( $table, array( 'author_id' => $this->author_id, 'topic_title' => 'Fresh Middle', 'status' => 'approved', 'attempts' => 0 ), array( '%d', '%s', '%s', '%d' ) );
		$id2 = (int) $wpdb->insert_id;
		$wpdb->insert( $table, array( 'author_id' => $this->author_id, 'topic_title' => 'Fresh Newer', 'status' => 'approved', 'attempts' => 0 ), array( '%d', '%s', '%s', '%d' ) );
		$id3 = (int) $wpdb->insert_id;

		// Keyset pagination mode ($prioritize_fresh = false) must strictly order by ID across all batches.
		$batch1 = $this->repository->get_approved_for_generation( $this->author_id, 2, 0, false );
		$batch1_ids = array_map( function ( $r ) { return (int) $r->id; }, $batch1 );
		$this->assertSame( array( $id1, $id2 ), $batch1_ids );

		$batch2 = $this->repository->get_approved_for_generation( $this->author_id, 2, $id2, false );
		$batch2_ids = array_map( function ( $r ) { return (int) $r->id; }, $batch2 );
		$this->assertSame( array( $id3 ), $batch2_ids );

		// Generation queue mode ($prioritize_fresh = true) sinks retried topics when $after_id = 0.
		$queue_batch = $this->repository->get_approved_for_generation( $this->author_id, 2, 0, true );
		$queue_ids = array_map( function ( $r ) { return (int) $r->id; }, $queue_batch );
		$this->assertSame( array( $id2, $id3 ), $queue_ids );

		foreach ( array( $id1, $id2, $id3 ) as $id ) {
			$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
		}
	}

	public function test_needs_attention_bucket_and_status_counts() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_author_topics';

		$wpdb->insert( $table, array( 'author_id' => $this->author_id, 'topic_title' => 'Pending Topic', 'status' => 'pending' ), array( '%d', '%s', '%s' ) );
		$p_id = (int) $wpdb->insert_id;
		$wpdb->insert( $table, array( 'author_id' => $this->author_id, 'topic_title' => 'Attention Topic', 'status' => 'needs_attention', 'attempts' => 3 ), array( '%d', '%s', '%s', '%d' ) );
		$na_id = (int) $wpdb->insert_id;

		$counts = $this->repository->get_status_counts( $this->author_id );
		$this->assertArrayHasKey( 'needs_attention', $counts );
		$this->assertSame( 1, $counts['needs_attention'] );
		$this->assertSame( 1, $counts['pending'] );

		$bulk_counts = $this->repository->get_status_counts_bulk( array( $this->author_id ) );
		$this->assertSame( 1, $bulk_counts[ $this->author_id ]['needs_attention'] );

		$global_counts = $this->repository->get_global_status_counts();
		$this->assertArrayHasKey( 'needs_attention', $global_counts );
		$this->assertGreaterThanOrEqual( 1, $global_counts['needs_attention'] );

		$bucket_rows = $this->repository->get_by_author_bucket( $this->author_id, 'needs_attention' );
		$this->assertCount( 1, $bucket_rows );
		$this->assertSame( $na_id, (int) $bucket_rows[0]->id );

		$wpdb->delete( $table, array( 'id' => $p_id ), array( '%d' ) );
		$wpdb->delete( $table, array( 'id' => $na_id ), array( '%d' ) );
	}

	public function test_get_author_ids_returns_each_author_once() {
		$other_id = $this->authors_repository->create( array( 'name' => 'Other Author', 'field_niche' => 'Testing', 'is_active' => 1 ) );
		$add      = function ( int $author_id, string $title ): int {
			return (int) $this->repository->create( array( 'author_id' => $author_id, 'topic_title' => $title, 'status' => 'approved' ) );
		};
		$first    = $add( $this->author_id, 'First topic' );
		$second   = $add( $this->author_id, 'Second topic' );
		$third    = $add( $other_id, 'Third topic' );

		$this->assertSame( array( (int) $this->author_id ), $this->repository->get_author_ids( array( $first, $second, $first ) ) );
		$this->assertEqualsCanonicalizing( array( (int) $this->author_id, (int) $other_id ), $this->repository->get_author_ids( array( $first, $second, $third ) ) );
		$this->assertSame( array(), $this->repository->get_author_ids( array() ) );
		$this->assertSame( array(), $this->repository->get_author_ids( array( 0, '' ) ) );
	}
}

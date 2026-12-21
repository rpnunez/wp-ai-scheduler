<?php
/**
 * Tests for the dashboard "executed schedules" query, which now limits history rows
 * before joining schedules (the OR join was evaluated for the whole range first).
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Dashboard_Recent_Activity extends WP_UnitTestCase {

	/** @var AIPS_Dashboard_Repository */
	private $repo;

	public function setUp(): void {
		parent::setUp();
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_history" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_schedule" );
		$this->repo = new AIPS_Dashboard_Repository();
	}

	public function tearDown(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_history" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_schedule" );
		parent::tearDown();
	}

	private function insert_history( $method, $created_at, $template_id = 0 ) {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'aips_history',
			array(
				'uuid'            => wp_generate_uuid4(),
				'creation_method' => $method,
				'record_kind'     => 'generation',
				'status'          => 'completed',
				'template_id'     => $template_id ?: null,
				'created_at'      => $created_at,
				'completed_at'    => $created_at + 5,
			)
		);
		return (int) $wpdb->insert_id;
	}

	public function test_returns_newest_rows_first_and_respects_limit() {
		$base = time() - 5000;
		$ids  = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$ids[] = $this->insert_history( 'scheduled', $base + $i );
		}

		$rows = $this->repo->get_executed_schedules( $base - 10, $base + 100, 3 );

		$this->assertCount( 3, $rows );
		$this->assertSame( array( $ids[5], $ids[4], $ids[3] ), array_map( static function ( $r ) { return (int) $r->id; }, $rows ) );
	}

	public function test_only_schedule_driven_creation_methods_are_included() {
		$base = time() - 4000;
		$this->insert_history( 'manual', $base );
		$keep = $this->insert_history( 'author_post_gen', $base + 1 );

		$rows = $this->repo->get_executed_schedules( $base - 10, $base + 100, 10 );

		$this->assertSame( array( $keep ), array_map( static function ( $r ) { return (int) $r->id; }, $rows ) );
	}

	public function test_schedule_title_is_joined_by_template() {
		global $wpdb;
		$template_id = 4242;
		$wpdb->insert( $wpdb->prefix . 'aips_schedule', array(
			'template_id' => $template_id,
			'title'       => 'Morning run',
			'frequency'   => 'daily',
			'schedule_type' => 'template',
			'circuit_state' => 'closed',
		) );
		$base = time() - 3000;
		$id   = $this->insert_history( 'scheduled', $base, $template_id );

		$rows = $this->repo->get_executed_schedules( $base - 10, $base + 100, 10 );

		$this->assertSame( $id, (int) $rows[0]->id );
		$this->assertSame( 'Morning run', $rows[0]->schedule_title );
	}

	public function test_merges_all_schedule_methods_in_reverse_chronological_order() {
		$base = time() - 2000;
		$a    = $this->insert_history( 'scheduled', $base + 1 );
		$b    = $this->insert_history( 'author_topic_gen', $base + 5 );
		$c    = $this->insert_history( 'author_post_gen', $base + 3 );
		$d    = $this->insert_history( 'batch_job', $base + 10 );

		$rows = $this->repo->get_executed_schedules( $base - 10, $base + 100, 3 );

		$this->assertSame( array( $d, $b, $c ), array_map( static function ( $r ) { return (int) $r->id; }, $rows ) );
		$this->assertNotContains( $a, array_map( static function ( $r ) { return (int) $r->id; }, $rows ) );
	}
}

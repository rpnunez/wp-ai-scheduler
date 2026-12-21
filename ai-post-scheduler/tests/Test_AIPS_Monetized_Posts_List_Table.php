<?php
/**
 * Tests for the monetized posts list: matching now happens in one PHP pass instead of
 * one OR-of-LIKEs per affiliate offer (55 s per query at 30x data).
 *
 * @package AI_Post_Scheduler
 */

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Test_AIPS_Monetized_Posts_List_Table extends WP_UnitTestCase {

	private function table() {
		set_current_screen( 'dashboard' );
		return new AIPS_Monetized_Posts_List_Table();
	}

	private function matching_ids( $table, array $needles, $orderby = 'post_date', $dir = 'DESC' ) {
		$method = new ReflectionMethod( $table, 'get_matching_post_ids' );
		$method->setAccessible( true );
		return $method->invoke( $table, "p.post_type = 'post' AND p.post_status IN ('publish', 'draft', 'future')", array(), $needles, $orderby, $dir );
	}

	public function test_posts_linking_to_any_offer_are_matched_case_insensitively() {
		$hit_a = self::factory()->post->create( array( 'post_content' => '<a href="https://shop.example/AFF/one?x=1">One</a>', 'post_date' => '2026-01-02 00:00:00' ) );
		$hit_b = self::factory()->post->create( array( 'post_content' => 'see <a href="https://other.example/two">Two</a>', 'post_date' => '2026-01-03 00:00:00' ) );
		self::factory()->post->create( array( 'post_content' => 'no affiliate links here' ) );

		$ids = $this->matching_ids( $this->table(), array( 'https://shop.example/aff/one', 'https://other.example/two' ) );

		$this->assertSame( array( $hit_b, $hit_a ), $ids, 'Newest first, both offers matched, unrelated post excluded.' );
	}

	public function test_order_direction_and_title_sort_are_applied() {
		$b = self::factory()->post->create( array( 'post_title' => 'B post', 'post_content' => 'https://x.example/o' ) );
		$a = self::factory()->post->create( array( 'post_title' => 'A post', 'post_content' => 'https://x.example/o' ) );

		$this->assertSame( array( $a, $b ), $this->matching_ids( $this->table(), array( 'https://x.example/o' ), 'post_title', 'ASC' ) );
		$this->assertSame( array( $b, $a ), $this->matching_ids( $this->table(), array( 'https://x.example/o' ), 'post_title', 'DESC' ) );
	}

	public function test_no_needles_returns_no_posts_without_scanning() {
		global $wpdb;
		self::factory()->post->create( array( 'post_content' => 'anything' ) );

		$table  = $this->table();
		$before = $wpdb->num_queries;

		$this->assertSame( array(), $this->matching_ids( $table, array() ) );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_result_is_cached_until_posts_change() {
		global $wpdb;
		$first = self::factory()->post->create( array( 'post_content' => 'https://cache.example/offer' ) );
		$table = $this->table();

		$this->assertSame( array( $first ), $this->matching_ids( $table, array( 'https://cache.example/offer' ) ) );

		$before = $wpdb->num_queries;
		$this->assertSame( array( $first ), $this->matching_ids( $table, array( 'https://cache.example/offer' ) ) );
		$this->assertLessThanOrEqual( $before + 2, $wpdb->num_queries, 'A cached result must not rescan post content.' );

		$second = self::factory()->post->create( array( 'post_content' => 'https://cache.example/offer', 'post_date' => '2099-01-01 00:00:00' ) );
		$this->assertContains( $second, $this->matching_ids( $table, array( 'https://cache.example/offer' ) ), 'Creating a post must invalidate the cached list.' );
	}
}

<?php
/**
 * Tests for the Monetized Posts list: filters, order and post changes.
 *
 * @package AI_Post_Scheduler
 */

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Test_AIPS_Monetized_Posts_List_Table extends WP_UnitTestCase {

	const ONE = 'https://shop.example/aff/one';
	const TWO = 'https://other.example/two';

	/** @var int[] Offer IDs keyed by URL. */
	private $offers = array();

	public function setUp(): void {
		parent::setUp();
		delete_option( AIPS_Offer_Match_Index_Service::INDEX_OPTION );
		AIPS_Config::get_instance()->flush_option_cache(); // It outlives the database rollback.
		$repository = new AIPS_Affiliate_Links_Repository();
		foreach ( array( self::ONE, self::TWO ) as $i => $url ) {
			$this->offers[ $url ] = $repository->insert( array( 'tag' => 'offer' . $i, 'label' => 'Offer ' . $i, 'affiliate_url' => $url ) );
		}
	}

	public function tearDown(): void {
		$_GET     = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	/** Prepared table for a request. */
	private function table( array $request = array() ) {
		$_GET     = $request;
		$_REQUEST = $request;
		set_current_screen( 'dashboard' );
		$table = new AIPS_Monetized_Posts_List_Table();
		$table->prepare_items();
		return $table;
	}

	/** Listed post IDs for a request. */
	private function listed( array $request = array() ): array {
		return wp_list_pluck( $this->table( $request )->items, 'id' );
	}

	private function post( string $url, string $date, array $args = array() ): int {
		return self::factory()->post->create( $args + array( 'post_content' => '<a href="' . $url . '">Link</a>', 'post_date' => $date ) );
	}

	public function test_posts_linking_to_any_offer_are_listed_newest_first() {
		$a = $this->post( self::ONE . '?x=1', '2026-01-02 00:00:00' );
		$b = $this->post( self::TWO, '2026-01-03 00:00:00' );
		$this->post( 'https://unrelated.example/', '2026-01-04 00:00:00' );

		$table = $this->table();

		$this->assertSame( array( $b, $a ), wp_list_pluck( $table->items, 'id' ) );
		$this->assertSame( 2, $table->get_pagination_arg( 'total_items' ) );
		$this->assertArrayHasKey( $this->offers[ self::TWO ], $table->items[0]->detected_offers );
	}

	public function test_offer_status_and_search_filters() {
		$one   = $this->post( self::ONE, '2026-01-02 00:00:00', array( 'post_title' => 'Alpha' ) );
		$two   = $this->post( self::TWO, '2026-01-03 00:00:00', array( 'post_title' => 'Beta 100%' ) );
		$draft = $this->post( self::ONE, '2026-01-04 00:00:00', array( 'post_title' => 'Gamma', 'post_status' => 'draft' ) );
		$this->post( self::ONE, '2026-01-05 00:00:00', array( 'post_status' => 'private' ) );

		$this->assertSame( array( $draft, $two, $one ), $this->listed() );
		$this->assertSame( array( $draft, $one ), $this->listed( array( 'offer_id' => $this->offers[ self::ONE ] ) ) );
		$this->assertSame( array( $draft ), $this->listed( array( 'post_status' => 'draft' ) ) );
		$this->assertSame( array( $two, $one ), $this->listed( array( 'post_status' => 'publish' ) ) );
		$this->assertSame( array( $draft, $two, $one ), $this->listed( array( 'post_status' => 'private' ) ), 'An unsupported status is ignored.' );
		$this->assertSame( array( $two ), $this->listed( array( 's' => '100%' ) ) );
		$this->assertSame( array( $two ), $this->listed( array( 's' => 'other.example' ) ), 'Search covers the content.' );
	}

	public function test_title_sort_and_paging() {
		$b = $this->post( self::ONE, '2026-01-02 00:00:00', array( 'post_title' => 'B post' ) );
		$a = $this->post( self::ONE, '2026-01-01 00:00:00', array( 'post_title' => 'a post' ) );

		$this->assertSame( array( $a, $b ), $this->listed( array( 'orderby' => 'title', 'order' => 'asc' ) ) );
		$this->assertSame( array( $b, $a ), $this->listed( array( 'orderby' => 'title', 'order' => 'desc' ) ) );

		$one_per_page = static function () {
			return 1;
		};
		add_filter( AIPS_Monetized_Posts_List_Table::PER_PAGE_OPTION, $one_per_page );
		$table = $this->table( array( 'paged' => 2 ) );
		$this->assertSame( array( $a ), wp_list_pluck( $table->items, 'id' ) );
		$this->assertSame( 2, $table->get_pagination_arg( 'total_items' ) );
	}

	public function test_title_sort_and_search_are_cached_until_a_post_changes() {
		$a       = $this->post( self::ONE, '2026-01-01 00:00:00', array( 'post_title' => 'Alpha' ) );
		$b       = $this->post( self::ONE, '2026-01-02 00:00:00', array( 'post_title' => 'Beta' ) );
		$by_name = array( 'orderby' => 'title', 'order' => 'asc' );
		$this->assertSame( array( $a, $b ), $this->listed( $by_name ) );
		$this->assertSame( array( $b ), $this->listed( array( 's' => 'Beta' ) ) );

		$reads = 0;
		$count = static function ( $sql ) use ( &$reads ) {
			$reads += false !== strpos( $sql, 'SELECT p.ID, p.post_title FROM' ) ? 1 : 0;
			return $sql;
		};
		add_filter( 'query', $count );
		$this->assertSame( array( $a, $b ), $this->listed( $by_name ) );
		$this->assertSame( array( $b ), $this->listed( array( 's' => 'Beta' ) ) );
		$this->assertSame( 0, $reads );

		wp_update_post( array( 'ID' => $a, 'post_title' => 'Beta two' ) );
		$this->assertSame( array( $b, $a ), $this->listed( $by_name ) );
		$this->assertSame( array( $b, $a ), $this->listed( array( 's' => 'Beta' ) ) );
		remove_filter( 'query', $count );
	}

	public function test_deleted_trashed_and_unpublished_posts_disappear_and_can_return() {
		$deleted  = $this->post( self::ONE, '2026-01-01 00:00:00' );
		$trashed  = $this->post( self::ONE, '2026-01-02 00:00:00' );
		$pending  = $this->post( self::ONE, '2026-01-03 00:00:00' );
		$this->assertSame( array( $pending, $trashed, $deleted ), $this->listed() );

		wp_delete_post( $deleted, true );
		wp_trash_post( $trashed );
		wp_update_post( array( 'ID' => $pending, 'post_status' => 'pending' ) );
		$this->assertSame( array(), $this->listed() );

		wp_publish_post( $pending );
		wp_untrash_post( $trashed );
		$this->assertSame( array( $pending, $trashed ), $this->listed() );
	}

	public function test_a_pending_post_is_listed_once_published() {
		$id = $this->post( self::ONE, '2020-01-01 00:00:00', array( 'post_status' => 'pending' ) );
		$this->assertSame( array(), $this->listed() );

		wp_publish_post( $id );
		$this->assertSame( array( $id ), $this->listed() );
	}

	public function test_no_offers_means_no_posts() {
		$this->post( self::ONE, '2026-01-01 00:00:00' );
		foreach ( $this->offers as $id ) {
			( new AIPS_Affiliate_Links_Repository() )->delete( $id );
		}
		$this->assertSame( array(), $this->listed() );
	}

	public function test_links_with_several_query_parameters_are_listed_in_every_stored_form() {
		$url = 'https://multi.example/go?a=1&b=2';
		( new AIPS_Affiliate_Links_Repository() )->insert( array( 'tag' => 'multi', 'label' => 'Multi', 'affiliate_url' => $url ) );

		// The editor and kses store "&amp;", esc_url() writes "&#038;".
		kses_remove_filters(); // Store each form as written.
		$raw    = $this->post( $url, '2026-01-01 00:00:00' );
		$number = $this->post( esc_url( $url ), '2026-01-02 00:00:00' );
		$named  = $this->post( 'https://multi.example/go?a=1&amp;b=2', '2026-01-03 00:00:00' );

		$this->assertSame( array( $named, $number, $raw ), $this->listed() );

		kses_init_filters(); // What a save without the unfiltered_html capability stores.
		$filtered = $this->post( $url, '2026-01-04 00:00:00' );
		kses_remove_filters();
		$this->assertContains( $filtered, $this->listed() );
	}
}

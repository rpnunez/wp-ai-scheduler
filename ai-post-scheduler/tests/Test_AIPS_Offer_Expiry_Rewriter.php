<?php
/**
 * Unit tests for AIPS_Offer_Expiry_Rewriter.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Offer_Expiry_Rewriter extends WP_UnitTestCase {

	/** @var AIPS_Affiliate_Links_Repository */
	private $repo;

	/** @var object Logger stub. */
	private $logger;

	/** @var AIPS_Offer_Expiry_Rewriter */
	private $rewriter;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->repo   = new AIPS_Affiliate_Links_Repository();
		$this->logger = new class() {
			public $entries = array();
			public function log( $message, $level = 'info', $context = array() ) {
				$this->entries[] = array( $level, $message );
			}
		};
		$this->rewriter = new AIPS_Offer_Expiry_Rewriter( $this->repo, null, $this->logger );

		delete_option( AIPS_Deal_Expiration_Service::OPTION_UNPUBLISH );
		AIPS_Config::get_instance()->flush_option_cache();
	}

	public function tearDown(): void {
		delete_option( AIPS_Deal_Expiration_Service::OPTION_UNPUBLISH );
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	public function test_get_injected_ids_filters_and_deduplicates() {
		$post_id = self::factory()->post->create();

		$this->assertSame( array(), $this->rewriter->get_injected_ids( $post_id ) );

		update_post_meta( $post_id, AIPS_Affiliate_Link_Inserter_Service::INJECTED_META_KEY, 'not-an-array' );
		$this->assertSame( array(), $this->rewriter->get_injected_ids( $post_id ) );

		update_post_meta( $post_id, AIPS_Affiliate_Link_Inserter_Service::INJECTED_META_KEY, array( 5, '5', 0, -3, 12, 'abc' ) );
		$this->assertSame( array( 5, 3, 12 ), $this->rewriter->get_injected_ids( $post_id ) );
	}

	public function test_collect_old_urls_excludes_fallback_and_empty_values() {
		$retired = (object) array(
			'id'            => 10,
			'slug'          => 'old-deal',
			'affiliate_url' => 'https://example.com/old',
		);
		$fallback = (object) array(
			'id'            => 20,
			'slug'          => 'new-deal',
			'affiliate_url' => 'https://example.com/new',
		);

		$urls = $this->rewriter->collect_old_urls(
			array( $retired ),
			$fallback,
			array( 'https://example.com/extra', '', 'https://example.com/new', 'https://example.com/old' )
		);

		$this->assertContains( 'https://example.com/old', $urls );
		$this->assertContains( 'https://example.com/extra', $urls );
		$this->assertNotContains( 'https://example.com/new', $urls );
		$this->assertNotContains( AIPS_Affiliate_Link_Inserter_Service::public_url_for( $fallback ), $urls );
		$this->assertSame( array_values( array_unique( $urls ) ), $urls );
	}

	public function test_rewrite_post_links_replaces_only_matching_urls() {
		$fallback = (object) array(
			'id'            => 2,
			'slug'          => '',
			'affiliate_url' => 'https://example.com/fallback',
		);
		$post_id = self::factory()->post->create(
			array(
				'post_content' => '<p><a href="https://example.com/old">Old</a> <a href="https://example.com/keep">Keep</a></p>',
			)
		);
		$post = get_post( $post_id );

		$this->assertTrue( $this->rewriter->rewrite_post_links( $post, array( 'https://example.com/old' ), $fallback ) );

		$updated = get_post( $post_id )->post_content;
		$this->assertStringContainsString( 'https://example.com/fallback', $updated );
		$this->assertStringContainsString( 'https://example.com/keep', $updated );
		$this->assertStringNotContainsString( 'https://example.com/old', $updated );
	}

	public function test_validate_fallback_rejects_missing_and_self_ids() {
		$missing = $this->rewriter->validate_fallback( 0 );
		$this->assertWPError( $missing );
		$this->assertSame( 'aips_fallback_missing', $missing->get_error_code() );

		$self = $this->rewriter->validate_fallback( 7, array( 3, 7 ) );
		$this->assertWPError( $self );
		$this->assertSame( 'aips_fallback_self', $self->get_error_code() );
	}

	public function test_maybe_unpublish_post_respects_option_and_status() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$post    = get_post( $post_id );

		$this->assertSame( 'expired', $this->rewriter->maybe_unpublish_post( $post, 'fail msg' ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );

		update_option( AIPS_Deal_Expiration_Service::OPTION_UNPUBLISH, 1 );
		AIPS_Config::get_instance()->flush_option_cache();

		$this->assertSame( 'archived', $this->rewriter->maybe_unpublish_post( $post, 'fail msg' ) );
		$this->assertSame( 'draft', get_post_status( $post_id ) );

		$draft = get_post( $post_id );
		$this->assertSame( 'expired', $this->rewriter->maybe_unpublish_post( $draft, 'fail msg' ) );
	}
}

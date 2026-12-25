<?php
/**
 * Regression tests for the PR #2478 review findings: schema parity, generation
 * persistence, cloak redirects, click/impression tracking, block placement,
 * template/schedule ad-profile persistence, and CRUD parity.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

class Test_AIPS_Monetization_Review_Fixes extends WP_UnitTestCase {

	const UA = 'Mozilla/5.0 (X11; Linux x86_64) Gecko/20100101 Firefox/120.0';

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_redirects" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_affiliate_clicks" );
		AIPS_Config::get_instance()->set_option( 'aips_redirects_native_index', array(), true );
	}

	private function columns( $table ) {
		global $wpdb;
		return $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}{$table}", 0 );
	}

	private function make_ad_set( array $overrides = array() ) {
		$profile_id = ( new AIPS_Ad_Slot_Profile_Repository() )->create( array( 'name' => 'Profile ' . wp_generate_password( 4, false ), 'min_post_chars' => 0, 'is_active' => 1 ) );
		$repo       = new AIPS_Ad_Set_Repository();
		$id         = $repo->create( array_merge( array(
			'profile_id'   => $profile_id,
			'name'         => 'Banner',
			'ad_type'      => 'image',
			'image_url'    => 'https://example.com/banner.png',
			'target_url'   => 'https://advertiser.example.com/landing?ref=abc',
			'is_active'    => 1,
			'weight'       => 1,
		), $overrides ) );
		return array( $profile_id, $id );
	}

	// --- C-01 / C-03: schema parity on a fresh install ------------------------------

	public function test_install_tables_creates_every_monetization_column() {
		$this->assertContains( 'cloak_slug', $this->columns( 'aips_affiliate_links' ) );
		$this->assertContains( 'promo_code', $this->columns( 'aips_affiliate_links' ) );
		$this->assertContains( 'preferred_anchors', $this->columns( 'aips_affiliate_links' ) );
		$this->assertContains( 'injection_mode', $this->columns( 'aips_affiliate_links' ) );
		$this->assertContains( 'ad_slot_profile_id', $this->columns( 'aips_templates' ) );
		$this->assertContains( 'ad_slot_profile_id', $this->columns( 'aips_schedule' ) );
		foreach ( array( 'aips_ad_slot_profiles', 'aips_ad_sets', 'aips_monetization_blocks', 'aips_affiliate_clicks' ) as $table ) {
			$this->assertNotEmpty( $this->columns( $table ), $table );
		}
	}

	public function test_affiliate_offer_insert_works_on_fresh_schema_and_validates_injection_mode() {
		$repo = new AIPS_Affiliate_Links_Repository();
		$id   = $repo->insert( array(
			'tag'            => 'gear',
			'label'          => 'Gear',
			'affiliate_url'  => 'https://shop.example.com/p?aff=1',
			'injection_mode' => 'bogus',
			'cloak_slug'     => 'Best Gear',
		) );
		$this->assertNotFalse( $id );
		$row = $repo->get_by_id( $id );
		$this->assertSame( 'hybrid', $row->injection_mode );
		$this->assertSame( 'best-gear', $row->cloak_slug );

		$repo->update( $id, array( 'injection_mode' => 'AI_ONLY' ) );
		$this->assertSame( 'ai_only', $repo->get_by_id( $id )->injection_mode );
		$repo->update( $id, array( 'injection_mode' => 'nonsense' ) );
		$this->assertSame( 'hybrid', $repo->get_by_id( $id )->injection_mode );
	}

	// --- C-02: ads and blocks are persisted by execute_run -------------------------

	public function test_execute_run_persists_ad_and_monetization_block_content() {
		list( $profile_id ) = $this->make_ad_set( array( 'ad_type' => 'html', 'html_content' => '<ins>ad</ins>' ) );
		( new AIPS_Monetization_Block_Repository() )->create( array(
			'name'               => 'Top Picks',
			'block_type'         => 'lead_gen',
			'placement_position' => 'append',
			'config_json'        => '{}',
			'is_active'          => 1,
		) );

		$template = (object) array(
			'id' => 101, 'name' => 'T', 'prompt_template' => 'Write about {{topic}}.', 'title_prompt' => '',
			'slug_prompt' => '', 'generate_slug' => 0, 'post_status' => 'draft', 'post_type' => 'post',
			'post_category' => '', 'post_tags' => '', 'post_author' => 1, 'generate_featured_image' => 0,
			'featured_image_source' => 'ai_prompt', 'image_prompt' => '', 'include_sources' => 0,
			'affiliate_links_enabled' => 0, 'ad_slot_profile_id' => $profile_id,
		);
		$context = new AIPS_Template_Context( $template, null, 'Topic' );

		$history = new class() {
			public function with_session( $context ) { return $this; }
			public function get_id() { return 42; }
			public function record() {}
			public function complete_failure() {}
			public function complete_partial() {}
			public function complete_success() {}
		};
		$history_service = $this->createMock( AIPS_History_Service_Interface::class );
		$history_service->method( 'create' )->willReturn( $history );

		$generator = $this->getMockBuilder( AIPS_Generator::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'set_history_container', 'open_conversation_session', 'generate_subject_title', 'run_content_stage', 'run_metadata_stage', 'get_current_source_snapshots', 'close_conversation_session', 'get_active_conversation' ) )
			->getMock();
		$generator->method( 'generate_subject_title' )->willReturn( 'Generated Title' );
		$generator->method( 'run_content_stage' )->willReturn( '<p>One long paragraph.</p><p>Two long paragraph.</p><p>Three long paragraph.</p><p>Four long paragraph.</p>' );
		$generator->method( 'run_metadata_stage' )->willReturn( array(
			'title' => 'Title', 'slug' => 'title', 'excerpt' => 'Excerpt', 'resolved_image_prompt' => '',
			'resolved_content_image_prompts' => array(), 'title_success' => true, 'excerpt_success' => true, 'slug_success' => true,
		) );
		$generator->method( 'get_current_source_snapshots' )->willReturn( array() );
		$generator->method( 'get_active_conversation' )->willReturn( null );

		$captured     = null;
		$post_manager = $this->getMockBuilder( AIPS_Post_Manager::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'create_post', 'update_generation_status_meta' ) )
			->getMock();
		$post_manager->method( 'create_post' )->willReturnCallback( function ( $data ) use ( &$captured ) {
			$captured = $data;
			return 555;
		} );

		$strategy = new AIPS_Post_Generation_Strategy(
			new AIPS_Generation_Component_Registry(),
			$generator,
			$post_manager,
			$history_service,
			$this->createMock( AIPS_Logger_Interface::class )
		);
		$result = ( new AIPS_Generation_Pipeline( $strategy, new AIPS_Generation_Component_Registry() ) )->execute( $context );

		$this->assertTrue( $result->is_success() );
		$this->assertStringContainsString( 'aips-ad-slot', $captured['content'] );
		$this->assertStringContainsString( 'aips-monetization-block', $captured['content'] );
	}

	// --- H-01 / H-04: cloak redirects and tracking -----------------------------------

	public function test_offer_cloak_redirect_is_provisioned_updated_and_removed() {
		$cloak = new AIPS_Cloak_Redirect_Service();
		$repo  = new AIPS_Redirects_Repository();

		$this->assertTrue( $cloak->sync_offer( 7, 'best-gear', 'https://shop.example.com/p?aff=1' ) );
		$rows = $repo->get_by_origin( 'affiliate_cloak', 7 );
		$this->assertCount( 1, $rows );
		$this->assertSame( '/go/best-gear', $rows[0]->source_path );
		$this->assertSame( 'https://shop.example.com/p?aff=1', $rows[0]->target_url );
		$this->assertSame( AIPS_Redirect_Provider_Native::KEY, $rows[0]->provider );

		// Unchanged -> same row; changed target -> replaced; no duplicates.
		$cloak->sync_offer( 7, 'best-gear', 'https://shop.example.com/p?aff=1' );
		$this->assertSame( (int) $rows[0]->id, (int) $repo->get_by_origin( 'affiliate_cloak', 7 )[0]->id );
		$cloak->sync_offer( 7, 'best-gear', 'https://shop.example.com/p?aff=2' );
		$rows = $repo->get_by_origin( 'affiliate_cloak', 7 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'https://shop.example.com/p?aff=2', $rows[0]->target_url );

		$cloak->sync_offer( 7, '', 'https://shop.example.com/p?aff=2' );
		$this->assertCount( 0, $repo->get_by_origin( 'affiliate_cloak', 7 ) );
	}

	public function test_post_deletion_cleanup_never_removes_cloak_redirects_with_matching_ref() {
		( new AIPS_Cloak_Redirect_Service() )->sync_offer( 42, 'keep-me', 'https://shop.example.com/x' );
		( new AIPS_Redirects_Repository() )->delete_by_origin_ref( 42 );
		$this->assertCount( 1, ( new AIPS_Redirects_Repository() )->get_by_origin( 'affiliate_cloak', 42 ) );
	}

	public function test_cloaked_offer_fallback_uses_go_url() {
		$offer = (object) array( 'affiliate_url' => 'https://shop.example.com/p?aff=1', 'cloak_slug' => 'best-gear' );
		$this->assertSame( home_url( '/go/best-gear' ), ( new AIPS_Affiliate_Link_Inserter_Service() )->get_public_url( $offer ) );
		$offer->cloak_slug = '';
		$this->assertSame( 'https://shop.example.com/p?aff=1', ( new AIPS_Affiliate_Link_Inserter_Service() )->get_public_url( $offer ) );
	}

	public function test_redirect_clicks_are_attributed_and_bots_are_ignored() {
		$tracker = new AIPS_Monetization_Tracking_Service();
		$offer   = (object) array( 'origin' => 'affiliate_cloak', 'origin_ref' => 7 );
		$ad      = (object) array( 'origin' => 'ad_set', 'origin_ref' => 9 );

		$this->assertTrue( $tracker->record_redirect_click( $offer, 0, self::UA ) );
		$this->assertTrue( $tracker->record_redirect_click( $ad, 0, self::UA ) );
		$this->assertFalse( $tracker->record_redirect_click( $offer, 0, 'Googlebot/2.1' ) );
		$this->assertFalse( $tracker->record_redirect_click( $offer, 0, '' ) );
		$this->assertFalse( $tracker->record_redirect_click( (object) array( 'origin' => 'manual', 'origin_ref' => 3 ), 0, self::UA ) );

		$metrics = ( new AIPS_Attribution_Service() )->get_dashboard_metrics( 1 );
		$this->assertSame( 2, $metrics['total_clicks'] );
		$this->assertNull( $metrics['total_revenue'], 'Clicks never add revenue; with no conversions revenue is unavailable, not 0.' );
		$this->assertNull( $metrics['epc'], 'EPC is unavailable without recorded revenue.' );
		$this->assertNull( $metrics['ctr'], 'CTR is unavailable without ad impressions.' );
	}

	public function test_impressions_require_a_real_active_ad_in_a_published_post_and_dedupe() {
		list( , $ad_set_id ) = $this->make_ad_set();
		$post_id             = self::factory()->post->create( array(
			'post_status'  => 'publish',
			'post_content' => '<div class="aips-ad-slot" data-ad-set-id="' . $ad_set_id . '">x</div>',
		) );
		$other_post          = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => 'no ad here' ) );
		$tracker             = new AIPS_Monetization_Tracking_Service();

		$this->assertFalse( $tracker->record_impression( $ad_set_id, $other_post, self::UA ), 'Post does not contain the ad.' );
		$this->assertFalse( $tracker->record_impression( 999999, $post_id, self::UA ), 'Unknown ad set.' );
		$this->assertFalse( $tracker->record_impression( $ad_set_id, $post_id, 'curl/8.0' ), 'Bot.' );
		$this->assertTrue( $tracker->record_impression( $ad_set_id, $post_id, self::UA ) );
		$this->assertFalse( $tracker->record_impression( $ad_set_id, $post_id, self::UA ), 'Deduped for the same visitor.' );

		$stats = ( new AIPS_Attribution_Service() )->get_ad_set_stats( $ad_set_id, 1 );
		$this->assertSame( 1, $stats['impressions'] );
		$this->assertSame( 0, $stats['clicks'] );
	}

	public function test_ad_set_stats_compute_ctr_and_image_ads_use_tracked_link() {
		list( , $ad_set_id ) = $this->make_ad_set();
		$cloak               = new AIPS_Cloak_Redirect_Service();
		$this->assertTrue( $cloak->sync_ad_set( $ad_set_id, 'https://advertiser.example.com/landing?ref=abc', true ) );
		$this->assertSame( home_url( '/go/ad-' . $ad_set_id ), $cloak->get_ad_set_url( $ad_set_id ) );

		$html = ( new AIPS_Ad_Injection_Service() )->render_ad_set( ( new AIPS_Ad_Set_Repository() )->get_by_id( $ad_set_id ) );
		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/go/ad-' . $ad_set_id ) ) . '"', $html );

		$repo = new AIPS_Attribution_Repository();
		for ( $i = 0; $i < 4; $i++ ) {
			$repo->record_event( array( 'ad_set_id' => $ad_set_id, 'event_type' => 'impression' ) );
		}
		$repo->record_event( array( 'ad_set_id' => $ad_set_id, 'event_type' => 'click' ) );

		$analytics = ( new AIPS_Attribution_Service() )->get_analytics( 1 );
		$this->assertSame( 25.0, $analytics['ad_sets'][0]['ctr'] );
		$this->assertSame( 'Banner', $analytics['ad_sets'][0]['name'] );

		$cloak->sync_ad_set( $ad_set_id, 'https://advertiser.example.com/landing?ref=abc', false );
		$this->assertSame( '', $cloak->get_ad_set_url( $ad_set_id ) );
	}

	public function test_offer_stats_fall_back_to_tag_when_label_is_empty() {
		$offer_id = ( new AIPS_Affiliate_Links_Repository() )->insert( array(
			'tag'           => 'nolabel-gear',
			'label'         => '',
			'affiliate_url' => 'https://shop.example.com/p?aff=9',
		) );
		$this->assertNotFalse( $offer_id );
		( new AIPS_Attribution_Repository() )->record_event( array( 'offer_id' => $offer_id, 'event_type' => 'click' ) );

		$offers = ( new AIPS_Attribution_Service() )->get_analytics( 1 )['offers'];
		$row    = null;
		foreach ( $offers as $offer ) {
			if ( (int) $offer['offer_id'] === (int) $offer_id ) {
				$row = $offer;
			}
		}

		$this->assertNotNull( $row, 'The offer with a click should be listed.' );
		$this->assertSame( 'nolabel-gear', $row['label'] );
		$this->assertSame( 1, $row['clicks'] );
	}

	// --- H-02: query restoration is conservative -----------------------------------------

	public function test_query_restore_only_touches_matching_links_and_honors_enforce_flag() {
		$inserter = new AIPS_Affiliate_Link_Inserter_Service();
		$content  = '<p><a href="https://shop.example.com/p">stripped</a> <a href="https://shop.example.com/p?aff=2">other offer</a></p>';

		$out = $inserter->verify_and_restore_query_params( $content, 'https://shop.example.com/p?aff=1', false );
		$this->assertStringContainsString( 'href="https://shop.example.com/p?aff=1"', $out );
		$this->assertStringContainsString( 'href="https://shop.example.com/p?aff=2"', $out, 'A different offer on the same path is untouched.' );
		$this->assertStringNotContainsString( 'sponsored', $out, 'rel is left alone when enforcement is off.' );

		$out = $inserter->verify_and_restore_query_params( $content, 'https://shop.example.com/p?aff=1', true );
		$this->assertStringContainsString( 'rel="nofollow sponsored noopener"', $out );
	}

	// --- H-03: template and schedule persistence ----------------------------------------------

	public function test_ad_slot_profile_persists_on_templates_and_schedule_overrides_template() {
		$templates = new AIPS_Template_Repository();
		$tpl_id    = $templates->create( array(
			'name' => 'AdTpl', 'prompt_template' => 'Write', 'post_status' => 'draft', 'is_active' => 1, 'ad_slot_profile_id' => 11,
		) );
		$this->assertSame( 11, (int) $templates->get_by_id( $tpl_id )->ad_slot_profile_id );
		$templates->update( $tpl_id, array( 'ad_slot_profile_id' => 12 ) );
		$this->assertSame( 12, (int) ( new AIPS_Template_Repository() )->get_by_id( $tpl_id )->ad_slot_profile_id );

		$schedules = new AIPS_Schedule_Repository();
		$sched_id  = $schedules->create( array( 'template_id' => $tpl_id, 'frequency' => 'daily', 'next_run' => time() - 60, 'is_active' => 1 ) );
		$row       = $schedules->get_due_schedule_by_id( $sched_id );
		$this->assertSame( 12, (int) $row->ad_slot_profile_id, 'Schedule without override inherits the template profile.' );

		$schedules->update( $sched_id, array( 'ad_slot_profile_id' => 33 ) );
		$this->assertSame( 33, (int) $schedules->get_due_schedule_by_id( $sched_id )->ad_slot_profile_id );
	}

	// --- M-01: block categories and placement ------------------------------------------------

	public function test_block_category_matching_handles_every_category_shape() {
		$service = new AIPS_Monetization_Block_Service();
		$block   = (object) array( 'name' => 'Cat Block', 'block_type' => 'lead_gen', 'config_json' => '{}', 'category_ids' => '[3,5]', 'keywords' => '', 'placement_position' => 'append' );
		$content = '<p>One</p><p>Two</p>';

		foreach ( array( 3, '5', '[5]', '3,9', array( 3 ), '1, 5' ) as $category ) {
			$this->assertStringContainsString( 'aips-monetization-block', $service->apply_to_content( $content, $category, array( $block ) ), wp_json_encode( $category ) );
		}
		foreach ( array( 4, '', '[7]', array() ) as $category ) {
			$this->assertSame( $content, $service->apply_to_content( $content, $category, array( $block ) ), wp_json_encode( $category ) );
		}
	}

	public function test_block_placement_positions() {
		$service = new AIPS_Monetization_Block_Service();
		$base    = array( 'name' => 'B', 'block_type' => 'lead_gen', 'config_json' => '{}', 'category_ids' => '', 'keywords' => '' );
		$content = '<p>One</p><p>Two</p><p>Three</p><p>Four</p>';
		$place   = function ( $position ) use ( $service, $base, $content ) {
			return $service->apply_to_content( $content, 0, array( (object) array_merge( $base, array( 'placement_position' => $position ) ) ) );
		};

		$this->assertStringStartsWith( '<div class="aips-monetization-block', $place( 'prepend' ) );
		$this->assertStringEndsWith( '</div>', $place( 'append' ) );
		$this->assertLessThan( strpos( $place( 'after_intro' ), '<p>Two</p>' ), strpos( $place( 'after_intro' ), 'aips-monetization-block' ) );
		$this->assertGreaterThan( strpos( $place( 'mid_post' ), '<p>Two</p>' ), strpos( $place( 'mid_post' ), 'aips-monetization-block' ) );
		$this->assertLessThan( strpos( $place( 'mid_post' ), '<p>Three</p>' ), strpos( $place( 'mid_post' ), 'aips-monetization-block' ) );

		$paywall = $place( 'wrap_paywall' );
		$this->assertStringContainsString( '<div class="aips-paywall-locked"><p>Three</p><p>Four</p></div>', $paywall );
		$this->assertLessThan( strpos( $paywall, 'aips-paywall-locked' ), strpos( $paywall, 'aips-monetization-block' ) );
	}

	// --- M-02: update endpoints / cascade ------------------------------------------------------

	public function test_ad_set_and_block_repositories_update_in_place() {
		list( $profile_id, $ad_set_id ) = $this->make_ad_set();
		$sets = new AIPS_Ad_Set_Repository();
		$this->assertTrue( $sets->update( $ad_set_id, array( 'name' => 'Renamed', 'ad_type' => 'html', 'html_content' => '<b>x</b>', 'weight' => 5, 'is_active' => 0 ) ) );
		$row = $sets->get_by_id( $ad_set_id );
		$this->assertSame( 'Renamed', $row->name );
		$this->assertSame( 5, (int) $row->weight );
		$this->assertSame( $profile_id, (int) $row->profile_id, 'Profile is unchanged by an update.' );

		$blocks = new AIPS_Monetization_Block_Repository();
		$id     = $blocks->create( array( 'name' => 'Old', 'block_type' => 'lead_gen', 'is_active' => 1 ) );
		$this->assertTrue( $blocks->update( $id, array( 'name' => 'New', 'block_type' => 'paywall', 'placement_position' => 'wrap_paywall', 'is_active' => 0 ) ) );
		$this->assertSame( 'New', $blocks->get_by_id( $id )->name );
		$this->assertSame( 'wrap_paywall', $blocks->get_by_id( $id )->placement_position );
	}

	public function test_profile_delete_removes_child_ad_sets() {
		list( $profile_id, $ad_set_id ) = $this->make_ad_set();
		( new AIPS_Ad_Slot_Profile_Repository() )->delete( $profile_id );
		$this->assertNull( ( new AIPS_Ad_Set_Repository() )->get_by_id( $ad_set_id ) );
	}

	// --- Preflight: scheduled runs must keep monetization settings ------------------

	public function test_template_entry_keeps_monetization_settings() {
		$row = (object) array(
			'name'                       => 'T',
			'prompt_template'            => 'p',
			'affiliate_links_enabled'    => '1',
			'affiliate_link_override_id' => '7',
			'ad_slot_profile_id'         => '5',
		);

		$context = new AIPS_Template_Context( AIPS_Template_Entry::from_template_and_overrides( 1, $row, 1 ) );

		$this->assertTrue( $context->get_affiliate_links_enabled() );
		$this->assertSame( 7, $context->get_affiliate_link_override_id() );
		$this->assertSame( 5, $context->get_ad_slot_profile_id() );
	}

	public function test_schedule_merge_inherits_or_overrides_ad_profile() {
		$template = (object) array( 'id' => 1, 'ad_slot_profile_id' => '5' );

		$inherits  = AIPS_Template_Entry::merge_schedule( $template, (object) array( 'id' => 3, 'ad_slot_profile_id' => '0' ) );
		$overrides = AIPS_Template_Entry::merge_schedule( $template, (object) array( 'id' => 3, 'ad_slot_profile_id' => '9' ) );

		$this->assertSame( 5, $inherits->ad_slot_profile_id );
		$this->assertSame( 9, $overrides->ad_slot_profile_id );
	}

	public function test_offer_posts_endpoint_returns_json_instead_of_fataling() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST    = array( 'nonce' => wp_create_nonce( 'aips_ajax_nonce' ), 'offer_id' => 123 );
		$_REQUEST = $_POST;
		$controller = new AIPS_Affiliate_Links_Controller();

		ob_start();
		try {
			$controller->ajax_offer_posts();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected: wp_send_json() dies after printing.
		}
		$response = json_decode( ob_get_clean(), true );
		$_POST    = array();
		$_REQUEST = array();

		$this->assertTrue( $response['success'] );
		$this->assertSame( array(), $response['data']['posts'] );
	}

	// --- Associated Posts modal (#2499): bounded pagination for get_posts_by_offer_id ---

	private function make_offer_and_injected_posts( $offer_id, $count ) {
		$posts = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
			update_post_meta( $post_id, '_aips_affiliate_injected', array( $offer_id ) );
			$posts[] = $post_id;
		}
		return $posts;
	}

	public function test_get_posts_by_offer_id_paginated_matches_exact_offer_only() {
		// get_edit_post_link() is empty unless the current user can edit the
		// post; the modal's endpoint is admin-only, so test as an admin.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$repo      = new AIPS_Affiliate_Links_Repository();
		$offer_id  = $repo->insert( array( 'tag' => 'a', 'affiliate_url' => 'https://example.com/a' ) );
		// A second offer whose ID, serialized as "i:<other>;", must not collide
		// with a LIKE prefix/suffix match against $offer_id (e.g. 1 vs 12).
		$other_id  = $repo->insert( array( 'tag' => 'b', 'affiliate_url' => 'https://example.com/b' ) );

		$matching_posts = $this->make_offer_and_injected_posts( $offer_id, 3 );
		$other_post     = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $other_post, '_aips_affiliate_injected', array( $other_id ) );

		$result = $repo->get_posts_by_offer_id_paginated( $offer_id, 20, 1 );
		$this->assertCount( 3, $result );
		$ids = array_column( $result, 'ID' );
		foreach ( $matching_posts as $post_id ) {
			$this->assertContains( $post_id, $ids );
		}
		$this->assertNotContains( $other_post, $ids );
		$this->assertSame( 3, $repo->count_posts_by_offer_id( $offer_id ) );

		foreach ( $result as $row ) {
			$this->assertNotEmpty( $row['edit_link'], 'Each associated post must carry an edit link for the admin modal.' );
			$this->assertNotEmpty( $row['view_link'], 'Each associated post must carry a view link for the admin modal.' );
		}
	}

	public function test_get_posts_by_offer_id_paginated_pages_bounded_results() {
		$repo     = new AIPS_Affiliate_Links_Repository();
		$offer_id = $repo->insert( array( 'tag' => 'c', 'affiliate_url' => 'https://example.com/c' ) );
		$this->make_offer_and_injected_posts( $offer_id, 5 );

		$page1 = $repo->get_posts_by_offer_id_paginated( $offer_id, 2, 1 );
		$page2 = $repo->get_posts_by_offer_id_paginated( $offer_id, 2, 2 );
		$page3 = $repo->get_posts_by_offer_id_paginated( $offer_id, 2, 3 );

		$this->assertCount( 2, $page1 );
		$this->assertCount( 2, $page2 );
		$this->assertCount( 1, $page3 );
		$this->assertSame( 5, $repo->count_posts_by_offer_id( $offer_id ) );

		$all_ids = array_merge( array_column( $page1, 'ID' ), array_column( $page2, 'ID' ), array_column( $page3, 'ID' ) );
		$this->assertCount( 5, array_unique( $all_ids ), 'Pages must not overlap or skip rows.' );
	}

	public function test_get_posts_by_offer_id_paginated_empty_when_no_matches() {
		$repo     = new AIPS_Affiliate_Links_Repository();
		$offer_id = $repo->insert( array( 'tag' => 'd', 'affiliate_url' => 'https://example.com/d' ) );
		$this->assertSame( array(), $repo->get_posts_by_offer_id_paginated( $offer_id, 20, 1 ) );
		$this->assertSame( 0, $repo->count_posts_by_offer_id( $offer_id ) );
	}

	public function test_ajax_offer_posts_returns_pagination_metadata() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$repo      = new AIPS_Affiliate_Links_Repository();
		$offer_id  = $repo->insert( array( 'tag' => 'e', 'affiliate_url' => 'https://example.com/e' ) );
		$this->make_offer_and_injected_posts( $offer_id, 3 );

		$_POST = array(
			'nonce'    => wp_create_nonce( 'aips_ajax_nonce' ),
			'offer_id' => $offer_id,
			'page'     => 1,
			'per_page' => 2,
		);
		$_REQUEST   = $_POST;
		$controller = new AIPS_Affiliate_Links_Controller();

		ob_start();
		try {
			$controller->ajax_offer_posts();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected: wp_send_json() dies after printing.
		}
		$response = json_decode( ob_get_clean(), true );
		$_POST     = array();
		$_REQUEST  = array();

		$this->assertTrue( $response['success'] );
		$this->assertCount( 2, $response['data']['posts'] );
		$this->assertSame( 3, $response['data']['total'] );
		$this->assertSame( 2, $response['data']['total_pages'] );
		$this->assertSame( 1, $response['data']['page'] );
	}

	// --- Orphan scan/replace UI (#2499): find_orphaned_injected_posts() and ajax_replace_offer() ---

	public function test_find_orphaned_injected_posts_detects_missing_ids_and_ignores_valid_ones() {
		$repo        = new AIPS_Affiliate_Links_Repository();
		$valid_offer = $repo->insert( array( 'tag' => 'f', 'affiliate_url' => 'https://example.com/f' ) );
		$deleted_id  = 999999;

		$orphan_post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $orphan_post, '_aips_affiliate_injected', array( $valid_offer, $deleted_id ) );

		$clean_post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $clean_post, '_aips_affiliate_injected', array( $valid_offer ) );

		$orphans = $repo->find_orphaned_injected_posts();
		$ids     = array_column( $orphans, 'ID' );

		$this->assertContains( $orphan_post, $ids );
		$this->assertNotContains( $clean_post, $ids );

		$orphan_row = $orphans[ array_search( $orphan_post, $ids, true ) ];
		$this->assertSame( array( $deleted_id ), $orphan_row['missing_offer_ids'] );
	}

	public function test_ajax_orphans_scan_returns_orphans_json() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$deleted_id  = 888888;
		$orphan_post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $orphan_post, '_aips_affiliate_injected', array( $deleted_id ) );

		$_POST = array( 'nonce' => wp_create_nonce( 'aips_ajax_nonce' ) );
		$_REQUEST   = $_POST;
		$controller = new AIPS_Affiliate_Links_Controller();

		ob_start();
		try {
			$controller->ajax_orphans_scan();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected.
		}
		$response = json_decode( ob_get_clean(), true );
		$_POST    = array();
		$_REQUEST = array();

		$this->assertTrue( $response['success'] );
		$ids = array_column( $response['data']['orphans'], 'ID' );
		$this->assertContains( $orphan_post, $ids );
	}

	public function test_ajax_replace_offer_repoints_meta_across_all_matching_posts() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$repo       = new AIPS_Affiliate_Links_Repository();
		$target_id  = $repo->insert( array( 'tag' => 'g', 'affiliate_url' => 'https://example.com/g' ) );
		$missing_id = 777777;

		$posts = $this->make_offer_and_injected_posts( $missing_id, 3 );
		// An unrelated post referencing a different offer must be left untouched.
		$other_offer = $repo->insert( array( 'tag' => 'h', 'affiliate_url' => 'https://example.com/h' ) );
		$other_post  = $this->make_offer_and_injected_posts( $other_offer, 1 )[0];

		$_POST = array(
			'nonce'           => wp_create_nonce( 'aips_ajax_nonce' ),
			'source_offer_id' => $missing_id,
			'target_offer_id' => $target_id,
		);
		$_REQUEST   = $_POST;
		$controller = new AIPS_Affiliate_Links_Controller();

		ob_start();
		try {
			$controller->ajax_replace_offer();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected.
		}
		$response = json_decode( ob_get_clean(), true );
		$_POST    = array();
		$_REQUEST = array();

		$this->assertTrue( $response['success'] );
		$this->assertSame( 3, $response['data']['updated'] );

		foreach ( $posts as $post_id ) {
			$this->assertSame( array( $target_id ), get_post_meta( $post_id, '_aips_affiliate_injected', true ) );
		}
		$this->assertSame( array( $other_offer ), get_post_meta( $other_post, '_aips_affiliate_injected', true ) );
	}

	public function test_ajax_replace_offer_rejects_missing_or_equal_ids() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$repo      = new AIPS_Affiliate_Links_Repository();
		$offer_id  = $repo->insert( array( 'tag' => 'i', 'affiliate_url' => 'https://example.com/i' ) );

		foreach ( array(
			array( 'source_offer_id' => 0, 'target_offer_id' => $offer_id ),
			array( 'source_offer_id' => 123456, 'target_offer_id' => 0 ),
			array( 'source_offer_id' => $offer_id, 'target_offer_id' => $offer_id ),
			array( 'source_offer_id' => 123456, 'target_offer_id' => 999999 ),
		) as $payload ) {
			$_POST = array_merge( array( 'nonce' => wp_create_nonce( 'aips_ajax_nonce' ) ), $payload );
			$_REQUEST   = $_POST;
			$controller = new AIPS_Affiliate_Links_Controller();

			ob_start();
			try {
				$controller->ajax_replace_offer();
			} catch ( WPAjaxDieContinueException $e ) {
				// Expected.
			}
			$response = json_decode( ob_get_clean(), true );
			$_POST    = array();
			$_REQUEST = array();

			$this->assertFalse( $response['success'], 'Payload must be rejected: ' . wp_json_encode( $payload ) );
		}
	}
}

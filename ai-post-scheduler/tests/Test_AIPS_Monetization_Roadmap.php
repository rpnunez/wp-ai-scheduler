<?php
/**
 * Tests for Issue #2477 Monetization & Revenue Generation Roadmap.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

class Test_AIPS_Monetization_Roadmap extends WP_UnitTestCase {

	public function test_ad_injection_respects_min_chars_and_days_of_month() {
		$profile = (object) array(
			'id'                    => 1,
			'is_active'             => 1,
			'paragraph_interval'    => 1,
			'max_ads_per_post'      => 2,
			'min_post_chars'        => 20,
			'allowed_days_of_month' => '15',
			'placement_position'    => 'after_paragraphs',
		);
		$ad_sets = array(
			(object) array(
				'id'           => 10,
				'name'         => 'Banner',
				'ad_type'      => 'html',
				'html_content' => '<div class="ad">Ad</div>',
				'image_url'    => '',
				'target_url'   => '',
			),
		);

		$profile_repo = $this->createMock( AIPS_Ad_Slot_Profile_Repository::class );
		$profile_repo->method( 'get_by_id' )->willReturn( $profile );
		$ad_set_repo = $this->createMock( AIPS_Ad_Set_Repository::class );
		$ad_set_repo->method( 'get_by_profile' )->willReturn( $ad_sets );

		$service = new AIPS_Ad_Injection_Service( $profile_repo, $ad_set_repo );

		// Too short -> unchanged
		$this->assertSame( '<p>Short</p>', $service->inject_for_profile( '<p>Short</p>', 1, 15 ) );

		// Wrong day of month -> unchanged
		$long = '<p>This is a long enough paragraph.</p><p>Second paragraph here.</p>';
		$this->assertSame( $long, $service->inject_for_profile( $long, 1, 10 ) );

		// Matching day & length -> injected
		$injected = $service->inject_for_profile( $long, 1, 15 );
		$this->assertStringContainsString( 'data-ad-set-id="10"', $injected );
	}

	public function test_monetization_block_service_renders_all_types() {
		$service = new AIPS_Monetization_Block_Service();

		$comp = $service->render_block( (object) array(
			'name'        => 'Top Picks',
			'block_type'  => 'comparison_table',
			'config_json' => wp_json_encode( array( 'rows' => array( array( 'title' => 'Item A', 'price' => '$10', 'url' => 'https://example.com', 'cta' => 'Buy' ) ) ) ),
		) );
		$this->assertStringContainsString( 'aips-comparison-table', $comp );
		$this->assertStringContainsString( 'Item A', $comp );

		$wc = $service->render_block( (object) array(
			'name'        => 'Course',
			'block_type'  => 'woocommerce',
			'config_json' => wp_json_encode( array( 'fallback_title' => 'My Course', 'fallback_url' => 'https://example.com/course' ) ),
		) );
		$this->assertStringContainsString( 'aips-wc-cross-sell', $wc );

		$paywall = $service->render_block( (object) array(
			'name'        => 'VIP',
			'block_type'  => 'paywall',
			'config_json' => wp_json_encode( array( 'heading' => 'Members Only', 'cta_url' => 'https://example.com/join' ) ),
		) );
		$this->assertStringContainsString( 'aips-paywall-teaser', $paywall );
	}

	public function test_attribution_service_computes_epc_and_rpm() {
		$repo = $this->createMock( AIPS_Attribution_Repository::class );
		$repo->method( 'get_summary' )->willReturn( (object) array(
			'total_clicks'      => 100,
			'total_impressions' => 5000,
			'total_conversions' => 5,
			'total_revenue'     => 50.0,
		) );

		$service = new AIPS_Attribution_Service( $repo );
		$metrics = $service->get_dashboard_metrics( 30 );

		$this->assertSame( 0.5, $metrics['epc'] );
		$this->assertSame( 10.0, $metrics['rpm'] );
	}

	public function test_affiliate_links_service_formats_v2_prompt_instructions() {
		$service = new AIPS_Affiliate_Links_Service();
		$offer   = (object) array(
			'label'             => 'Cool Product',
			'tag'               => 'cool-product',
			'affiliate_url'     => 'http://domain.com/cool-product?code=RN3005',
			'prompt_guidance'   => 'Mention the summer deal.',
			'promo_code'        => 'RN3005',
			'preferred_anchors' => 'cool product, best tool',
			'cloak_slug'        => '',
		);

		$instructions = $service->format_prompt_instructions( array( $offer ) );
		$this->assertStringContainsString( 'http://domain.com/cool-product?code=RN3005', $instructions );
		$this->assertStringContainsString( 'Promo Code: RN3005', $instructions );
		$this->assertStringContainsString( 'Preferred Anchor Phrases: cool product, best tool', $instructions );
	}
}

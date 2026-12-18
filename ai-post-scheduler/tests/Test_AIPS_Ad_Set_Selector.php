<?php
/**
 * Tests for AIPS_Ad_Set_Selector and its use in AIPS_Ad_Injection_Service.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

class Test_AIPS_Ad_Set_Selector extends WP_UnitTestCase {

	private function sets( array $weights ) {
		$out = array();
		foreach ( $weights as $id => $weight ) {
			$out[] = (object) array(
				'id'           => $id,
				'name'         => 'Set ' . $id,
				'ad_type'      => 'html',
				'html_content' => '<b>ad' . $id . '</b>',
				'image_url'    => '',
				'target_url'   => '',
				'weight'       => $weight,
			);
		}
		return $out;
	}

	private function ids( AIPS_Ad_Set_Selector $selector, $n ) {
		$ids = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$set   = $selector->next();
			$ids[] = $set ? (int) $set->id : null;
		}
		return $ids;
	}

	private function service( array $profile_overrides, array $ad_sets ) {
		$profile = (object) array_merge(
			array(
				'id'                 => 1,
				'is_active'          => 1,
				'paragraph_interval' => 1,
				'max_ads_per_post'   => 10,
				'min_post_chars'     => 0,
				'placement_position' => 'after_paragraphs',
			),
			$profile_overrides
		);
		$profile_repo = $this->createMock( AIPS_Ad_Slot_Profile_Repository::class );
		$profile_repo->method( 'get_by_id' )->willReturn( $profile );
		$ad_set_repo = $this->createMock( AIPS_Ad_Set_Repository::class );
		$ad_set_repo->method( 'get_by_profile' )->willReturn( $ad_sets );
		return new AIPS_Ad_Injection_Service( $profile_repo, $ad_set_repo );
	}

	private function slot_ids( $html ) {
		preg_match_all( '/data-ad-set-id="(\d+)"/', $html, $m );
		return array_map( 'intval', $m[1] );
	}

	private function paragraphs( $n ) {
		$html = '';
		for ( $i = 1; $i <= $n; $i++ ) {
			$html .= '<p>Paragraph ' . $i . '</p>';
		}
		return $html;
	}

	public function test_default_rules_never_repeat_a_set() {
		$selector = new AIPS_Ad_Set_Selector( $this->sets( array( 1 => 1, 2 => 1, 3 => 1 ) ), 1, 1 );
		$ids      = $this->ids( $selector, 4 );
		$this->assertCount( 3, array_unique( array_slice( $ids, 0, 3 ) ) );
		$this->assertNull( $ids[3], 'Pool exhausted after every set used once.' );
	}

	public function test_single_set_with_defaults_yields_one_ad() {
		$selector = new AIPS_Ad_Set_Selector( $this->sets( array( 7 => 1 ) ), 1, 1 );
		$this->assertSame( array( 7, null ), $this->ids( $selector, 2 ) );
	}

	public function test_no_back_to_back_with_unlimited_per_set() {
		$selector = new AIPS_Ad_Set_Selector( $this->sets( array( 1 => 1, 2 => 1 ) ), 0, 1 );
		$ids      = $this->ids( $selector, 12 );
		for ( $i = 1; $i < count( $ids ); $i++ ) {
			$this->assertNotSame( $ids[ $i - 1 ], $ids[ $i ] );
		}
	}

	public function test_max_per_set_caps_placements() {
		$selector = new AIPS_Ad_Set_Selector( $this->sets( array( 1 => 1, 2 => 1 ) ), 2, 0 );
		$ids      = array_filter( $this->ids( $selector, 8 ) );
		$counts   = array_count_values( $ids );
		$this->assertCount( 4, $ids );
		$this->assertSame( 2, $counts[1] );
		$this->assertSame( 2, $counts[2] );
	}

	public function test_admin_can_allow_repeats() {
		$selector = new AIPS_Ad_Set_Selector( $this->sets( array( 5 => 1 ) ), 0, 0 );
		$this->assertSame( array( 5, 5, 5 ), $this->ids( $selector, 3 ) );
	}

	public function test_spacing_of_two_keeps_two_other_ads_between_repeats() {
		$selector = new AIPS_Ad_Set_Selector( $this->sets( array( 1 => 1, 2 => 1, 3 => 1 ) ), 0, 2 );
		$ids      = $this->ids( $selector, 9 );
		for ( $i = 2; $i < count( $ids ); $i++ ) {
			$this->assertNotSame( $ids[ $i - 2 ], $ids[ $i ] );
			$this->assertNotSame( $ids[ $i - 1 ], $ids[ $i ] );
		}
	}

	public function test_weights_apply_among_eligible_sets() {
		// Deterministic roll: always 1 -> first eligible set in order.
		$selector = new AIPS_Ad_Set_Selector( $this->sets( array( 1 => 1, 2 => 9 ) ), 0, 0, function () {
			return 1;
		} );
		$this->assertSame( array( 1, 1 ), $this->ids( $selector, 2 ) );

		// Roll of 10 hits the heavy set (weights 1 + 9).
		$selector = new AIPS_Ad_Set_Selector( $this->sets( array( 1 => 1, 2 => 9 ) ), 0, 0, function ( $min, $max ) {
			$this->assertSame( 10, $max );
			return 10;
		} );
		$this->assertSame( array( 2 ), $this->ids( $selector, 1 ) );
	}

	public function test_after_paragraphs_never_places_same_set_adjacent_and_stops_when_pool_empty() {
		$service = $this->service( array( 'min_paragraphs_before_first' => 0, 'avoid_post_end' => 0, 'avoid_adjacent_monetization' => 0 ), $this->sets( array( 1 => 1, 2 => 1 ) ) );
		$ids     = $this->slot_ids( $service->inject_for_profile( $this->paragraphs( 6 ), 1, 1 ) );
		$this->assertCount( 2, $ids, 'Two sets, max_per_set=1 -> two ads, not six.' );
		$this->assertNotSame( $ids[0], $ids[1] );
	}

	public function test_single_set_repeats_only_when_admin_allows() {
		$sets    = $this->sets( array( 1 => 1 ) );
		$base    = array( 'min_paragraphs_before_first' => 0, 'avoid_post_end' => 0, 'avoid_adjacent_monetization' => 0, 'max_ads_per_post' => 3 );
		$default = $this->service( $base, $sets );
		$this->assertCount( 1, $this->slot_ids( $default->inject_for_profile( $this->paragraphs( 6 ), 1, 1 ) ) );

		$allow = $this->service( array_merge( $base, array( 'max_per_set' => 0, 'repeat_spacing' => 0 ) ), $sets );
		$this->assertCount( 3, $this->slot_ids( $allow->inject_for_profile( $this->paragraphs( 6 ), 1, 1 ) ) );
	}

	public function test_avoid_post_end_skips_slot_after_last_paragraph() {
		$base    = array( 'min_paragraphs_before_first' => 0, 'avoid_adjacent_monetization' => 0, 'max_per_set' => 0, 'repeat_spacing' => 0 );
		$sets    = $this->sets( array( 1 => 1 ) );
		$on      = $this->service( array_merge( $base, array( 'avoid_post_end' => 1 ) ), $sets )->inject_for_profile( $this->paragraphs( 3 ), 1, 1 );
		$off     = $this->service( array_merge( $base, array( 'avoid_post_end' => 0 ) ), $sets )->inject_for_profile( $this->paragraphs( 3 ), 1, 1 );
		$this->assertCount( 2, $this->slot_ids( $on ) );
		$this->assertCount( 3, $this->slot_ids( $off ) );
		$this->assertStringEndsWith( '</p>', $on );
	}

	public function test_min_paragraphs_before_first_delays_first_ad() {
		$service = $this->service( array( 'min_paragraphs_before_first' => 3, 'avoid_post_end' => 0, 'avoid_adjacent_monetization' => 0, 'max_per_set' => 0, 'repeat_spacing' => 0, 'max_ads_per_post' => 1 ), $this->sets( array( 1 => 1 ) ) );
		$out     = $service->inject_for_profile( $this->paragraphs( 5 ), 1, 1 );
		$this->assertLessThan( strpos( $out, 'data-ad-set-id' ), strpos( $out, 'Paragraph 3' ) );
		$this->assertGreaterThan( strpos( $out, 'data-ad-set-id' ), strpos( $out, 'Paragraph 4' ) );
	}

	public function test_avoid_adjacent_monetization_skips_slots_next_to_blocks_and_sponsored_links() {
		$content = '<p>One</p><p>Two <a href="https://x.test" rel="sponsored">deal</a></p><p>Three</p><p>Four</p><p>Five</p>';
		$base    = array( 'min_paragraphs_before_first' => 0, 'avoid_post_end' => 1, 'max_per_set' => 0, 'repeat_spacing' => 0 );
		$sets    = $this->sets( array( 1 => 1 ) );
		$on      = $this->service( array_merge( $base, array( 'avoid_adjacent_monetization' => 1 ) ), $sets )->inject_for_profile( $content, 1, 1 );
		$off     = $this->service( array_merge( $base, array( 'avoid_adjacent_monetization' => 0 ) ), $sets )->inject_for_profile( $content, 1, 1 );
		// Slots after paragraphs 1 and 2 touch the sponsored paragraph; 3 and 4 are clear; 5 is the post end.
		$this->assertCount( 4, $this->slot_ids( $off ) );
		$this->assertCount( 2, $this->slot_ids( $on ) );
		$this->assertStringNotContainsString( 'deal</a></p>' . "\n" . '<div class="aips-ad-slot"', $on );
	}

	public function test_mid_post_and_end_of_post_use_selector() {
		$sets = $this->sets( array( 1 => 1 ) );
		$mid  = $this->service( array( 'placement_position' => 'mid_post', 'avoid_adjacent_monetization' => 0 ), $sets )->inject_for_profile( $this->paragraphs( 4 ), 1, 1 );
		$this->assertCount( 1, $this->slot_ids( $mid ) );
		$this->assertStringEndsWith( '</p>', $mid );

		$end = $this->service( array( 'placement_position' => 'end_of_post' ), $sets )->inject_for_profile( $this->paragraphs( 2 ), 1, 1 );
		$this->assertCount( 1, $this->slot_ids( $end ) );
		$this->assertStringEndsWith( '</div>', $end );
	}

	public function test_profile_columns_exist_after_install_tables() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}aips_ad_slot_profiles", 0 );
		foreach ( array( 'max_per_set', 'repeat_spacing', 'min_paragraphs_before_first', 'avoid_post_end', 'avoid_adjacent_monetization' ) as $col ) {
			$this->assertContains( $col, $cols );
		}
	}
}

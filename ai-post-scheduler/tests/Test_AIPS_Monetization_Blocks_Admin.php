<?php
/**
 * Tests for the Monetization Blocks administration endpoints (issue #2499):
 * save/update/delete round trips with type configs, the read-only preview,
 * type/placement validation, nonce/capability checks and the WooCommerce
 * product search when WooCommerce is missing.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

class Test_AIPS_Monetization_Blocks_Admin extends WP_UnitTestCase {

	/** @var AIPS_Monetization_Block_Repository */
	private $repo;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_monetization_blocks" );
		$this->repo = new AIPS_Monetization_Block_Repository();
	}

	public function tearDown(): void {
		$_POST    = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	private function login_admin() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Post $data with a valid nonce (unless one is given) to a controller
	 * method and return the decoded JSON response.
	 *
	 * @param string $method Controller method.
	 * @param array  $data   POST fields.
	 * @return array|null
	 */
	private function call( $method, array $data ) {
		if ( ! array_key_exists( 'nonce', $data ) ) {
			$data['nonce'] = wp_create_nonce( 'aips_ajax_nonce' );
		}
		$_POST    = $data;
		$_REQUEST = $data;

		$controller = new AIPS_Monetization_Blocks_Controller();

		ob_start();
		try {
			$controller->$method();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected: wp_send_json() dies after printing.
		} catch ( WPAjaxDieStopException $e ) {
			// Expected.
		}
		$response = json_decode( (string) ob_get_clean(), true );

		$_POST    = array();
		$_REQUEST = array();
		return $response;
	}

	private function comparison_payload( array $overrides = array() ) {
		return array_merge( array(
			'name'               => 'Best VPS',
			'block_type'         => 'comparison_table',
			'placement_position' => 'after_intro',
			'keywords'           => 'vps, hosting',
			'category_ids'       => array( '3', '7' ),
			'is_active'          => '1',
			'config_json'        => wp_json_encode( array(
				'rows' => array(
					array( 'title' => 'Alpha Host', 'price' => '$5/mo', 'cta' => 'Get Alpha', 'url' => 'https://alpha.example.com/?ref=1' ),
					array( 'title' => 'Beta Cloud', 'price' => '$7/mo', 'url' => 'https://beta.example.com/' ),
				),
			) ),
		), $overrides );
	}

	public function test_registry_routes_new_actions_to_blocks_controller() {
		$this->assertSame( 'AIPS_Monetization_Blocks_Controller', AIPS_Ajax_Registry::get_controller_for( 'aips_monetization_block_preview' ) );
		$this->assertSame( 'AIPS_Monetization_Blocks_Controller', AIPS_Ajax_Registry::get_controller_for( 'aips_monetization_wc_products' ) );
		$this->assertSame( 'AIPS_Monetization_Blocks_Controller', AIPS_Ajax_Registry::get_controller_for( 'aips_monetization_block_save' ) );
	}

	public function test_save_update_list_delete_round_trip_with_type_configs() {
		$this->login_admin();

		// Create a comparison table.
		$created = $this->call( 'ajax_save', $this->comparison_payload() );
		$this->assertTrue( $created['success'] );
		$id = (int) $created['data']['id'];
		$this->assertGreaterThan( 0, $id );

		$row = $this->repo->get_by_id( $id );
		$this->assertSame( 'Best VPS', $row->name );
		$this->assertSame( 'comparison_table', $row->block_type );
		$this->assertSame( 'after_intro', $row->placement_position );
		$this->assertSame( array( 3, 7 ), AIPS_Monetization_Block_Service::normalize_category_ids( $row->category_ids ) );
		$this->assertSame( 1, (int) $row->is_active );
		$config = json_decode( $row->config_json, true );
		$this->assertCount( 2, $config['rows'] );
		$this->assertSame( 'Alpha Host', $config['rows'][0]['title'] );
		$this->assertSame( 'https://beta.example.com/', $config['rows'][1]['url'] );

		// Update the same row into a disabled lead-capture block.
		$updated = $this->call( 'ajax_save', array(
			'id'                 => $id,
			'name'               => 'Newsletter',
			'block_type'         => 'lead_gen',
			'placement_position' => 'append',
			'keywords'           => '',
			'is_active'          => 'false',
			'config_json'        => wp_json_encode( array(
				'heading'  => 'Join the list',
				'body'     => 'Weekly <strong>deals</strong>.',
				'cta_text' => 'Sign up',
				'cta_url'  => 'https://example.com/signup',
			) ),
		) );
		$this->assertTrue( $updated['success'] );
		$this->assertSame( $id, (int) $updated['data']['id'] );

		$row = $this->repo->get_by_id( $id );
		$this->assertSame( 'lead_gen', $row->block_type );
		$this->assertSame( 0, (int) $row->is_active );
		$this->assertSame( array(), AIPS_Monetization_Block_Service::normalize_category_ids( $row->category_ids ) );
		$this->assertSame( 'Sign up', json_decode( $row->config_json, true )['cta_text'] );

		// WooCommerce and paywall configs persist too.
		$wc = $this->call( 'ajax_save', array(
			'name'               => 'Course',
			'block_type'         => 'woocommerce',
			'placement_position' => 'mid_post',
			'config_json'        => wp_json_encode( array( 'product_id' => 42, 'fallback_title' => 'Our Course', 'fallback_url' => 'https://example.com/course' ) ),
		) );
		$this->assertTrue( $wc['success'] );
		$this->assertSame( 42, json_decode( $this->repo->get_by_id( $wc['data']['id'] )->config_json, true )['product_id'] );

		$paywall = $this->call( 'ajax_save', array(
			'name'               => 'Members',
			'block_type'         => 'paywall',
			'placement_position' => 'wrap_paywall',
			'config_json'        => wp_json_encode( array( 'heading' => 'Members only', 'cta_text' => 'Join', 'cta_url' => 'https://example.com/join' ) ),
		) );
		$this->assertTrue( $paywall['success'] );
		$this->assertSame( 'wrap_paywall', $this->repo->get_by_id( $paywall['data']['id'] )->placement_position );

		// List returns all three.
		$list = $this->call( 'ajax_list', array() );
		$this->assertTrue( $list['success'] );
		$this->assertCount( 3, $list['data']['blocks'] );

		// Delete removes only the targeted row.
		$deleted = $this->call( 'ajax_delete', array( 'id' => $id ) );
		$this->assertTrue( $deleted['success'] );
		$this->assertNull( $this->repo->get_by_id( $id ) );
		$this->assertCount( 2, $this->repo->get_all() );
	}

	public function test_invalid_config_json_is_stored_as_empty_object() {
		$this->login_admin();
		$response = $this->call( 'ajax_save', array(
			'name'               => 'Broken',
			'block_type'         => 'lead_gen',
			'placement_position' => 'append',
			'config_json'        => '{not json',
		) );
		$this->assertTrue( $response['success'] );
		$this->assertSame( '{}', $this->repo->get_by_id( $response['data']['id'] )->config_json );
	}

	public function test_preview_renders_html_through_service_and_does_not_persist() {
		$this->login_admin();
		$before = count( $this->repo->get_all() );

		$response = $this->call( 'ajax_preview', $this->comparison_payload() );

		$this->assertTrue( $response['success'] );
		$this->assertFalse( $response['data']['empty'] );
		$html = $response['data']['html'];
		$this->assertStringContainsString( 'aips-comparison-table', $html );
		$this->assertStringContainsString( 'Alpha Host', $html );
		$this->assertStringContainsString( 'Get Alpha', $html );
		$this->assertStringContainsString( 'View Offer', $html, 'A row without a CTA label uses the service default.' );

		// Same markup the generator would insert.
		$service = new AIPS_Monetization_Block_Service();
		$expected = $service->render_block( (object) array(
			'name'        => 'Best VPS',
			'block_type'  => 'comparison_table',
			'config_json' => $this->comparison_payload()['config_json'],
		) );
		$this->assertSame( $expected, $html );

		$this->assertCount( $before, $this->repo->get_all() );
	}

	public function test_preview_with_an_id_never_updates_the_saved_block() {
		$this->login_admin();
		$id = $this->repo->create( array(
			'name'               => 'Saved',
			'block_type'         => 'lead_gen',
			'placement_position' => 'append',
			'config_json'        => wp_json_encode( array( 'heading' => 'Original' ) ),
			'is_active'          => 1,
		) );

		$response = $this->call( 'ajax_preview', array(
			'id'                 => $id,
			'name'               => 'Changed',
			'block_type'         => 'paywall',
			'placement_position' => 'wrap_paywall',
			'config_json'        => wp_json_encode( array( 'heading' => 'Members only' ) ),
		) );

		$this->assertTrue( $response['success'] );
		$this->assertStringContainsString( 'Members only', $response['data']['html'] );
		$row = $this->repo->get_by_id( $id );
		$this->assertSame( 'Saved', $row->name );
		$this->assertSame( 'lead_gen', $row->block_type );
		$this->assertCount( 1, $this->repo->get_all() );
	}

	public function test_preview_reports_empty_comparison_table() {
		$this->login_admin();
		$response = $this->call( 'ajax_preview', $this->comparison_payload( array( 'config_json' => wp_json_encode( array( 'rows' => array() ) ) ) ) );
		$this->assertTrue( $response['success'] );
		$this->assertTrue( $response['data']['empty'] );
		$this->assertSame( '', $response['data']['html'] );
	}

	public function test_preview_of_woocommerce_block_uses_fallback_without_woocommerce() {
		if ( class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is active in this environment.' );
		}
		$this->login_admin();
		$response = $this->call( 'ajax_preview', array(
			'name'               => 'Course',
			'block_type'         => 'woocommerce',
			'placement_position' => 'append',
			'config_json'        => wp_json_encode( array( 'product_id' => 99, 'fallback_title' => 'Our Course', 'fallback_url' => 'https://example.com/course' ) ),
		) );
		$this->assertTrue( $response['success'] );
		$this->assertStringContainsString( 'Our Course', $response['data']['html'] );
		$this->assertStringContainsString( 'https://example.com/course', $response['data']['html'] );
	}

	public function test_unknown_type_and_placement_are_rejected() {
		$this->login_admin();

		$bad_type = $this->call( 'ajax_save', $this->comparison_payload( array( 'block_type' => 'popup' ) ) );
		$this->assertFalse( $bad_type['success'] );
		$this->assertSame( 'invalid_block_type', $bad_type['data']['code'] );

		$bad_place = $this->call( 'ajax_save', $this->comparison_payload( array( 'placement_position' => 'sidebar' ) ) );
		$this->assertFalse( $bad_place['success'] );
		$this->assertSame( 'invalid_placement', $bad_place['data']['code'] );

		$bad_preview = $this->call( 'ajax_preview', $this->comparison_payload( array( 'block_type' => 'popup' ) ) );
		$this->assertFalse( $bad_preview['success'] );

		$this->assertCount( 0, $this->repo->get_all() );
	}

	public function test_missing_name_is_rejected() {
		$this->login_admin();
		$response = $this->call( 'ajax_save', $this->comparison_payload( array( 'name' => '   ' ) ) );
		$this->assertFalse( $response['success'] );
		$this->assertCount( 0, $this->repo->get_all() );
	}

	public function test_invalid_nonce_is_rejected_for_every_action() {
		$this->login_admin();
		$id = $this->repo->create( array( 'name' => 'Keep', 'block_type' => 'lead_gen', 'is_active' => 1 ) );

		foreach ( array( 'ajax_list', 'ajax_save', 'ajax_delete', 'ajax_preview', 'ajax_wc_products' ) as $method ) {
			$response = $this->call( $method, array_merge( $this->comparison_payload(), array( 'id' => $id, 'nonce' => 'invalid' ) ) );
			$this->assertFalse( $response['success'], $method );
			$this->assertSame( 'invalid_nonce', $response['data']['code'], $method );
		}

		$this->assertCount( 1, $this->repo->get_all() );
		$this->assertSame( 'Keep', $this->repo->get_by_id( $id )->name );
	}

	public function test_users_without_manage_options_are_rejected() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$id = $this->repo->create( array( 'name' => 'Keep', 'block_type' => 'lead_gen', 'is_active' => 1 ) );

		foreach ( array( 'ajax_list', 'ajax_save', 'ajax_delete', 'ajax_preview', 'ajax_wc_products' ) as $method ) {
			$response = $this->call( $method, array_merge( $this->comparison_payload(), array( 'id' => $id ) ) );
			$this->assertFalse( $response['success'], $method );
			$this->assertSame( 'permission_denied', $response['data']['code'], $method );
		}

		$this->assertCount( 1, $this->repo->get_all() );
		$this->assertSame( 'Keep', $this->repo->get_by_id( $id )->name );
	}

	public function test_product_search_reports_woocommerce_missing() {
		if ( class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is active in this environment.' );
		}
		$this->login_admin();

		$response = $this->call( 'ajax_wc_products', array( 'search' => 'course' ) );

		$this->assertTrue( $response['success'] );
		$this->assertFalse( $response['data']['available'] );
		$this->assertSame( array(), $response['data']['products'] );
		$this->assertNotEmpty( $response['data']['message'] );
	}
}

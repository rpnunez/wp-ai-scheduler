<?php
/**
 * Tests for the ad configuration admin (issue #2499): the AJAX endpoints the
 * Monetization "Ads" view uses, and the ad-slot profile selectors on the
 * template and schedule forms.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

class Test_AIPS_Ad_Config_Admin extends WP_UnitTestCase {

	/** @var int */
	private $admin_id;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_redirects" );
		AIPS_Config::get_instance()->set_option( 'aips_redirects_native_index', array(), true );

		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
	}

	public function tearDown(): void {
		$_POST    = array();
		$_REQUEST = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Run an AJAX handler with the given POST fields and decode its JSON.
	 *
	 * @param callable $handler Controller method.
	 * @param array    $post    POST fields (a valid nonce is added unless set).
	 * @return array|null
	 */
	private function call_ajax( callable $handler, array $post ) {
		$_POST    = array_merge( array( 'nonce' => wp_create_nonce( 'aips_ajax_nonce' ) ), $post );
		$_REQUEST = $_POST;

		ob_start();
		try {
			$handler();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected: wp_send_json() dies after printing.
		} catch ( WPAjaxDieStopException $e ) {
			// Expected for early exits.
		}
		$output = ob_get_clean();

		$_POST    = array();
		$_REQUEST = array();

		return json_decode( strtok( trim( $output ), "\r\n" ), true );
	}

	/**
	 * @return int Number of ad-slot profiles.
	 */
	private function count_profiles() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}aips_ad_slot_profiles" );
	}

	/**
	 * Read one column of a row straight from the database (bypasses caches).
	 *
	 * @param string $table  Table without prefix.
	 * @param string $column Column.
	 * @param int    $id     Row ID.
	 * @return string|null
	 */
	private function raw_value( $table, $column, $id ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM {$wpdb->prefix}{$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Full profile payload as the admin form sends it.
	 *
	 * @param array $overrides Field overrides.
	 * @return array
	 */
	private function profile_payload( array $overrides = array() ) {
		return array_merge( array(
			'name'                        => 'Long reads',
			'slug'                        => '',
			'is_active'                   => '1',
			'paragraph_interval'          => '4',
			'max_ads_per_post'            => '2',
			'min_post_chars'              => '1200',
			'allowed_days_of_month'       => '1,15,31',
			'placement_position'          => 'after_paragraphs',
			'max_per_set'                 => '0',
			'repeat_spacing'              => '0',
			'min_paragraphs_before_first' => '5',
			'avoid_post_end'              => '0',
			'avoid_adjacent_monetization' => '0',
		), $overrides );
	}

	// --- Ad-slot profiles ---------------------------------------------------------------

	public function test_profile_save_creates_profile_with_every_admin_field() {
		$controller = new AIPS_Ad_Config_Controller();
		$response   = $this->call_ajax( array( $controller, 'ajax_profile_save' ), $this->profile_payload() );

		$this->assertTrue( $response['success'] );
		$profile = ( new AIPS_Ad_Slot_Profile_Repository() )->get_by_id( (int) $response['data']['id'] );

		$this->assertSame( 'Long reads', $profile->name );
		$this->assertSame( 'long-reads', $profile->slug, 'A blank slug is made from the name.' );
		$this->assertSame( 1, (int) $profile->is_active );
		$this->assertSame( 4, (int) $profile->paragraph_interval );
		$this->assertSame( 2, (int) $profile->max_ads_per_post );
		$this->assertSame( 1200, (int) $profile->min_post_chars );
		$this->assertSame( '1,15,31', $profile->allowed_days_of_month );
		$this->assertSame( 'after_paragraphs', $profile->placement_position );
		$this->assertSame( 0, (int) $profile->max_per_set, '0 (no limit) must survive the save.' );
		$this->assertSame( 0, (int) $profile->repeat_spacing, '0 (back-to-back allowed) must survive the save.' );
		$this->assertSame( 5, (int) $profile->min_paragraphs_before_first );
		$this->assertSame( 0, (int) $profile->avoid_post_end );
		$this->assertSame( 0, (int) $profile->avoid_adjacent_monetization );
	}

	public function test_profile_save_update_path_changes_existing_profile() {
		$repo = new AIPS_Ad_Slot_Profile_Repository();
		$id   = $repo->create( array( 'name' => 'Original', 'is_active' => 1 ) );
		$this->assertSame( 1, (int) $repo->get_by_id( $id )->avoid_post_end, 'Defaults keep the end-of-post protection on.' );

		$controller = new AIPS_Ad_Config_Controller();
		$response   = $this->call_ajax(
			array( $controller, 'ajax_profile_save' ),
			$this->profile_payload( array(
				'id'                          => (string) $id,
				'name'                        => 'Renamed',
				'slug'                        => 'Custom Slug',
				'is_active'                   => 'false',
				'placement_position'          => 'mid_post',
				'max_per_set'                 => '3',
				'repeat_spacing'              => '2',
				'min_paragraphs_before_first' => '0',
				'avoid_post_end'              => 'false',
				'avoid_adjacent_monetization' => 'true',
				'allowed_days_of_month'       => '',
			) )
		);

		$this->assertTrue( $response['success'] );
		$this->assertSame( $id, (int) $response['data']['id'] );
		$this->assertSame( 1, $this->count_profiles(), 'Saving with an id must update, not insert.' );

		$profile = ( new AIPS_Ad_Slot_Profile_Repository() )->get_by_id( $id );
		$this->assertSame( 'Renamed', $profile->name );
		$this->assertSame( 'custom-slug', $profile->slug );
		$this->assertSame( 0, (int) $profile->is_active, 'jQuery sends "false" as a string; it must not count as true.' );
		$this->assertSame( 'mid_post', $profile->placement_position );
		$this->assertSame( 3, (int) $profile->max_per_set );
		$this->assertSame( 2, (int) $profile->repeat_spacing );
		$this->assertSame( 0, (int) $profile->min_paragraphs_before_first );
		$this->assertSame( 0, (int) $profile->avoid_post_end );
		$this->assertSame( 1, (int) $profile->avoid_adjacent_monetization );
		$this->assertSame( '', (string) $profile->allowed_days_of_month, 'Clearing every day removes the day restriction.' );
	}

	public function test_profile_save_requires_a_name() {
		$before     = $this->count_profiles();
		$controller = new AIPS_Ad_Config_Controller();
		$response   = $this->call_ajax( array( $controller, 'ajax_profile_save' ), $this->profile_payload( array( 'name' => '   ' ) ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( $before, $this->count_profiles() );
	}

	public function test_profile_save_rejects_an_invalid_nonce() {
		$before     = $this->count_profiles();
		$controller = new AIPS_Ad_Config_Controller();
		$response   = $this->call_ajax( array( $controller, 'ajax_profile_save' ), $this->profile_payload( array( 'nonce' => 'not-a-nonce' ) ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'invalid_nonce', $response['data']['code'] );
		$this->assertSame( $before, $this->count_profiles() );
	}

	public function test_profile_save_rejects_users_without_manage_options() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$before     = $this->count_profiles();
		$controller = new AIPS_Ad_Config_Controller();
		$response   = $this->call_ajax( array( $controller, 'ajax_profile_save' ), $this->profile_payload() );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'permission_denied', $response['data']['code'] );
		$this->assertSame( $before, $this->count_profiles() );
	}

	public function test_profiles_list_rejects_users_without_manage_options() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$controller = new AIPS_Ad_Config_Controller();
		$response   = $this->call_ajax( array( $controller, 'ajax_profiles_list' ), array() );

		$this->assertFalse( $response['success'] );
		$this->assertArrayNotHasKey( 'profiles', (array) $response['data'] );
	}

	public function test_profile_delete_removes_its_ad_sets_and_tracked_links() {
		$profile_id = ( new AIPS_Ad_Slot_Profile_Repository() )->create( array( 'name' => 'Doomed', 'is_active' => 1 ) );
		$controller = new AIPS_Ad_Config_Controller();
		$saved      = $this->call_ajax( array( $controller, 'ajax_ad_set_save' ), array(
			'profile_id' => $profile_id,
			'name'       => 'Banner',
			'ad_type'    => 'image',
			'image_url'  => 'https://example.com/banner.png',
			'target_url' => 'https://advertiser.example.com/landing',
			'is_active'  => '1',
			'weight'     => '1',
		) );
		$set_id = (int) $saved['data']['id'];
		$cloak  = new AIPS_Cloak_Redirect_Service();
		$this->assertNotSame( '', $cloak->get_ad_set_url( $set_id ) );

		global $wpdb;
		$attribution = new AIPS_Attribution_Repository();
		$attribution->record_event( array( 'ad_set_id' => $set_id, 'event_type' => 'impression' ) );
		$attribution->record_event( array( 'ad_set_id' => $set_id, 'event_type' => 'click' ) );
		$clicks_table = $wpdb->prefix . 'aips_affiliate_clicks';
		$count_rows   = function () use ( $wpdb, $clicks_table, $set_id ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$clicks_table} WHERE ad_set_id = %d", $set_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
		$this->assertSame( 2, $count_rows() );

		$response = $this->call_ajax( array( $controller, 'ajax_profile_delete' ), array( 'id' => $profile_id ) );

		$this->assertTrue( $response['success'] );
		$this->assertNull( ( new AIPS_Ad_Slot_Profile_Repository() )->get_by_id( $profile_id ) );
		$this->assertNull( ( new AIPS_Ad_Set_Repository() )->get_by_id( $set_id ) );
		$this->assertSame( '', ( new AIPS_Cloak_Redirect_Service() )->get_ad_set_url( $set_id ) );
		$this->assertSame( 0, $count_rows(), 'Deleting a profile should remove its ad sets\' attribution rows.' );
	}

	// --- Ad sets ------------------------------------------------------------------------

	public function test_ad_sets_list_returns_tracked_url_only_for_live_image_sets() {
		$profile_id = ( new AIPS_Ad_Slot_Profile_Repository() )->create( array( 'name' => 'Sets', 'is_active' => 1 ) );
		$controller = new AIPS_Ad_Config_Controller();

		$image = $this->call_ajax( array( $controller, 'ajax_ad_set_save' ), array(
			'profile_id' => $profile_id,
			'name'       => 'Image',
			'ad_type'    => 'image',
			'image_id'   => '0',
			'image_url'  => 'https://example.com/banner.png',
			'target_url' => 'https://advertiser.example.com/landing?ref=1',
			'is_active'  => '1',
			'weight'     => '3',
		) );
		$html = $this->call_ajax( array( $controller, 'ajax_ad_set_save' ), array(
			'profile_id'   => $profile_id,
			'name'         => 'Snippet',
			'ad_type'      => 'html',
			'html_content' => '<p>Ad <script>alert(1)</script></p>',
			'is_active'    => '1',
			'weight'       => '1',
		) );
		$this->assertTrue( $image['success'] );
		$this->assertTrue( $html['success'] );
		$this->assertArrayNotHasKey( 'warning', $image['data'] );

		$image_id = (int) $image['data']['id'];
		$html_id  = (int) $html['data']['id'];

		$list = $this->call_ajax( array( $controller, 'ajax_ad_sets_list' ), array( 'profile_id' => $profile_id ) );
		$this->assertTrue( $list['success'] );
		$by_id = array_column( $list['data']['ad_sets'], null, 'id' );

		$this->assertSame( home_url( '/go/ad-' . $image_id ), $by_id[ $image_id ]['tracked_url'] );
		$this->assertSame( 3, (int) $by_id[ $image_id ]['weight'] );
		$this->assertSame( '', $by_id[ $html_id ]['tracked_url'] );
		$this->assertStringNotContainsString( '<script', $by_id[ $html_id ]['html_content'], 'Ad HTML is saved through wp_kses_post.' );

		// Deactivating the image set (jQuery's "false") takes its tracked link down.
		$updated = $this->call_ajax( array( $controller, 'ajax_ad_set_save' ), array(
			'id'         => $image_id,
			'profile_id' => $profile_id,
			'name'       => 'Image',
			'ad_type'    => 'image',
			'image_url'  => 'https://example.com/banner.png',
			'target_url' => 'https://advertiser.example.com/landing?ref=1',
			'is_active'  => 'false',
			'weight'     => '3',
		) );
		$this->assertTrue( $updated['success'] );

		$list  = $this->call_ajax( array( $controller, 'ajax_ad_sets_list' ), array( 'profile_id' => $profile_id ) );
		$by_id = array_column( $list['data']['ad_sets'], null, 'id' );
		$this->assertSame( 0, (int) $by_id[ $image_id ]['is_active'] );
		$this->assertSame( '', $by_id[ $image_id ]['tracked_url'] );
	}

	public function test_ad_sets_list_requires_profile_id_and_a_valid_nonce() {
		$controller = new AIPS_Ad_Config_Controller();

		$missing = $this->call_ajax( array( $controller, 'ajax_ad_sets_list' ), array() );
		$this->assertFalse( $missing['success'] );

		$bad_nonce = $this->call_ajax( array( $controller, 'ajax_ad_sets_list' ), array( 'profile_id' => 1, 'nonce' => 'nope' ) );
		$this->assertFalse( $bad_nonce['success'] );
	}

	public function test_ad_set_delete_rejects_users_without_manage_options() {
		$profile_id = ( new AIPS_Ad_Slot_Profile_Repository() )->create( array( 'name' => 'Keep', 'is_active' => 1 ) );
		$set_id     = ( new AIPS_Ad_Set_Repository() )->create( array( 'profile_id' => $profile_id, 'name' => 'Keep me', 'ad_type' => 'html', 'html_content' => '<p>x</p>', 'is_active' => 1 ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$controller = new AIPS_Ad_Config_Controller();
		$response   = $this->call_ajax( array( $controller, 'ajax_ad_set_delete' ), array( 'id' => $set_id ) );

		$this->assertFalse( $response['success'] );
		$this->assertNotNull( ( new AIPS_Ad_Set_Repository() )->get_by_id( $set_id ) );
	}

	// --- Template and schedule selectors ------------------------------------------------

	public function test_template_save_round_trips_ad_slot_profile_id() {
		$controller = new AIPS_Templates_Controller();

		$created = $this->call_ajax( array( $controller, 'ajax_save_template' ), array(
			'name'               => 'Ad template',
			'prompt_template'    => 'Write about {{topic}}',
			'ad_slot_profile_id' => '7',
		) );
		$this->assertTrue( $created['success'] );
		$template_id = (int) $created['data']['template_id'];
		$this->assertSame( '7', (string) $this->raw_value( 'aips_templates', 'ad_slot_profile_id', $template_id ) );

		$fetched = $this->call_ajax( array( $controller, 'ajax_get_template' ), array( 'template_id' => $template_id ) );
		$this->assertSame( 7, (int) $fetched['data']['template']['ad_slot_profile_id'], 'The edit form pre-fills from aips_get_template.' );

		// A save that does not send the field keeps the saved profile.
		$this->call_ajax( array( $controller, 'ajax_save_template' ), array(
			'template_id'     => $template_id,
			'name'            => 'Ad template',
			'prompt_template' => 'Write about {{topic}}',
		) );
		$this->assertSame( '7', (string) $this->raw_value( 'aips_templates', 'ad_slot_profile_id', $template_id ) );

		// Choosing "None" (0) clears it.
		$this->call_ajax( array( $controller, 'ajax_save_template' ), array(
			'template_id'        => $template_id,
			'name'               => 'Ad template',
			'prompt_template'    => 'Write about {{topic}}',
			'ad_slot_profile_id' => '0',
		) );
		$this->assertSame( '0', (string) $this->raw_value( 'aips_templates', 'ad_slot_profile_id', $template_id ) );
	}

	public function test_schedule_save_round_trips_ad_slot_profile_override() {
		$template_id = ( new AIPS_Template_Repository() )->create( array(
			'name' => 'Sched tpl', 'prompt_template' => 'Write', 'post_status' => 'draft', 'is_active' => 1, 'ad_slot_profile_id' => 4,
		) );
		$controller  = new AIPS_Schedule_Controller();

		$created = $this->call_ajax( array( $controller, 'ajax_save_schedule' ), array(
			'template_id'        => $template_id,
			'frequency'          => 'daily',
			'is_active'          => '1',
			'ad_slot_profile_id' => '9',
		) );
		$this->assertTrue( $created['success'] );
		$schedule_id = (int) $created['data']['schedule_id'];
		$this->assertSame( '9', (string) $this->raw_value( 'aips_schedule', 'ad_slot_profile_id', $schedule_id ) );

		// Omitted leaves the override alone.
		$this->call_ajax( array( $controller, 'ajax_save_schedule' ), array(
			'schedule_id' => $schedule_id,
			'template_id' => $template_id,
			'frequency'   => 'daily',
			'is_active'   => '1',
		) );
		$this->assertSame( '9', (string) $this->raw_value( 'aips_schedule', 'ad_slot_profile_id', $schedule_id ) );

		// "Use template's profile" (0) clears the override, so the template's applies.
		$this->call_ajax( array( $controller, 'ajax_save_schedule' ), array(
			'schedule_id'        => $schedule_id,
			'template_id'        => $template_id,
			'frequency'          => 'daily',
			'is_active'          => '1',
			'ad_slot_profile_id' => '0',
		) );
		$this->assertSame( '0', (string) $this->raw_value( 'aips_schedule', 'ad_slot_profile_id', $schedule_id ) );
		$this->assertSame( 4, (int) ( new AIPS_Schedule_Repository() )->get_due_schedule_by_id( $schedule_id )->ad_slot_profile_id );
	}

	public function test_schedule_rows_expose_the_saved_override_for_the_edit_form() {
		$template_id = ( new AIPS_Template_Repository() )->create( array(
			'name' => 'Row tpl', 'prompt_template' => 'Write', 'post_status' => 'draft', 'is_active' => 1,
		) );
		$schedule_id = ( new AIPS_Schedule_Repository() )->create( array(
			'template_id' => $template_id, 'frequency' => 'daily', 'next_run' => time() + HOUR_IN_SECONDS, 'is_active' => 1, 'ad_slot_profile_id' => 6,
		) );

		$rows = ( new AIPS_Unified_Schedule_Service() )->get_all( AIPS_Unified_Schedule_Service::TYPE_TEMPLATE, false );
		$row  = null;
		foreach ( $rows as $candidate ) {
			if ( (int) $candidate['id'] === (int) $schedule_id ) {
				$row = $candidate;
			}
		}
		$this->assertNotNull( $row );
		$this->assertSame( 6, $row['ad_slot_profile_id'] );

		$table  = new AIPS_Schedules_List_Table();
		$method = new ReflectionMethod( $table, 'get_edit_data_attributes' );
		$method->setAccessible( true );
		$this->assertStringContainsString( 'data-ad-slot-profile-id="6"', $method->invoke( $table, $row ) );
	}
}

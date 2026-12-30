<?php
/**
 * Every Template Wizard and Schedule Wizard field reaches the database.
 *
 * Requests go through the real AJAX controllers, services and repositories.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Wizard_Field_Persistence extends WP_UnitTestCase {

	/** Text that HTML sanitizers used to rewrite. */
	private const PROMPT = "Q&A: a < b, 5 > 3 \"dq\" 'sq' back\\slash 50%20off <keyword> {{topic}}\nline 2";

	/** @var int */
	private $admin;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tearDown(): void {
		$_POST    = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	/** Post a form the way the browser does and return the decoded response. */
	private function post( callable $endpoint, array $fields ): array {
		$_POST    = wp_slash( array_merge( array( 'nonce' => wp_create_nonce( 'aips_ajax_nonce' ) ), $fields ) );
		$_REQUEST = $_POST;

		ob_start();
		try {
			$endpoint();
		} catch ( WPAjaxDieStopException $e ) {
			// Expected for wp_send_json_* in tests.
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected for wp_send_json_* in tests.
		}

		return (array) json_decode( strtok( trim( ob_get_clean() ), "\r\n" ), true );
	}

	private function save_template( array $fields ): int {
		$response = $this->post( array( new AIPS_Templates_Controller(), 'ajax_save_template' ), $fields );
		$this->assertTrue( $response['success'] ?? false, wp_json_encode( $response ) );
		return (int) $response['data']['template_id'];
	}

	private function save_schedule( array $fields ): int {
		$response = $this->post( array( new AIPS_Schedule_Controller(), 'ajax_save_schedule' ), $fields );
		$this->assertTrue( $response['success'] ?? false, wp_json_encode( $response ) );
		return (int) $response['data']['schedule_id'];
	}

	private function row( string $table, int $id ): array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . $table, $id ), ARRAY_A );
	}

	private function assert_row( array $expected, array $row ): void {
		foreach ( $expected as $column => $value ) {
			$this->assertSame( $value, $row[ $column ], $column );
		}
	}

	private function template_fields( array $overrides = array() ): array {
		return array_merge(
			array(
				'name'            => 'Wizard template',
				'prompt_template' => 'Write about {{topic}}',
				'post_status'     => 'draft',
				'post_author'     => (string) $this->admin,
				'is_active'       => '1',
			),
			$overrides
		);
	}

	public function test_every_template_field_is_saved_and_can_be_cleared() {
		$cats   = array( self::factory()->category->create(), self::factory()->category->create() );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		$id = $this->save_template( array(
			'template_id'                      => '',
			'name'                             => 'Q&A "wizard" \\ template',
			'description'                      => "Line 1\nLine 2",
			'post_type'                        => 'page',
			'title_prompt'                     => 'Q&A a < b 50%20off <keyword> {{subject}}',
			'subject_prompt'                   => 'S&P a < b <keyword>',
			'subject_policy'                   => array( 'enabled' => '1', 'window' => '33', 'attempts' => '4', 'threshold' => '77', 'fallback' => 'draft' ),
			'excerpt_prompt'                   => "Ask a < b & \"why\"\n{{title}} <keyword>",
			'generate_slug'                    => '1',
			'slug_prompt'                      => 'short & <keyword>',
			'prompt_template'                  => self::PROMPT,
			'voice_id'                         => '12',
			'post_quantity'                    => '3',
			'affiliate_links_enabled'          => '1',
			'affiliate_link_override_id'       => '13',
			'ad_slot_profile_id'               => '14',
			'generate_featured_image'          => '1',
			'featured_image_source'            => 'unsplash',
			'image_prompt'                     => self::PROMPT,
			'featured_image_unsplash_keywords' => 'sea & sky',
			'featured_image_media_ids'         => '5,6',
			'template_post_images'             => array(
				array( 'id' => '0', 'placement' => 'after_section_2', 'source' => 'media_library', 'image_prompt' => self::PROMPT, 'unsplash_keywords' => 'a & b', 'media_ids' => '7,8' ),
			),
			'post_status'                      => 'pending',
			'post_category'                    => array_map( 'strval', $cats ),
			'post_tags'                        => 'one, two',
			'post_author'                      => (string) $editor,
			'include_sources'                  => '0',
			'is_active'                        => '0',
		) );

		$this->assert_row(
			array(
				'name'                             => 'Q&A "wizard" \\ template',
				'description'                      => "Line 1\nLine 2",
				'post_type'                        => 'page',
				'title_prompt'                     => 'Q&A a < b 50%20off <keyword> {{subject}}',
				'subject_prompt'                   => 'S&P a < b <keyword>',
				'subject_policy'                   => '{"enabled":1,"window":33,"threshold":77,"attempts":4,"fallback":"draft"}',
				'excerpt_prompt'                   => "Ask a < b & \"why\"\n{{title}} <keyword>",
				'generate_slug'                    => '1',
				'slug_prompt'                      => 'short & <keyword>',
				'prompt_template'                  => self::PROMPT,
				'voice_id'                         => '12',
				'post_quantity'                    => '3',
				'affiliate_links_enabled'          => '1',
				'affiliate_link_override_id'       => '13',
				'ad_slot_profile_id'               => '14',
				'generate_featured_image'          => '1',
				'featured_image_source'            => 'unsplash',
				'image_prompt'                     => self::PROMPT,
				'featured_image_unsplash_keywords' => 'sea & sky',
				'featured_image_media_ids'         => '5,6',
				'post_status'                      => 'pending',
				'post_category'                    => wp_json_encode( $cats ),
				'post_tags'                        => 'one, two',
				'post_author'                      => (string) $editor,
				'is_active'                        => '0',
			),
			$this->row( 'aips_templates', $id )
		);

		$images = ( new AIPS_Post_Images_Repository() )->get_content_images_for_entity( 'template', $id );
		$this->assertCount( 1, $images );
		$this->assert_row(
			array( 'placement' => 'after_section_2', 'source' => 'media_library', 'image_prompt' => self::PROMPT, 'unsplash_keywords' => 'a & b', 'media_ids' => '7,8' ),
			(array) $images[0]
		);

		// Unchecked boxes post 0; jQuery leaves out empty lists and posts null as ''.
		$this->save_template( $this->template_fields( array(
			'template_id'                      => (string) $id,
			'description'                      => '',
			'title_prompt'                     => '',
			'subject_prompt'                   => '',
			'subject_policy'                   => array( 'enabled' => '', 'window' => '', 'attempts' => '', 'threshold' => '', 'fallback' => '' ),
			'excerpt_prompt'                   => '',
			'generate_slug'                    => '0',
			'slug_prompt'                      => '',
			'voice_id'                         => '0',
			'post_quantity'                    => '1',
			'affiliate_links_enabled'          => '0',
			'affiliate_link_override_id'       => '',
			'ad_slot_profile_id'               => '0',
			'generate_featured_image'          => '0',
			'featured_image_source'            => 'ai_prompt',
			'image_prompt'                     => '',
			'featured_image_unsplash_keywords' => '',
			'featured_image_media_ids'         => '',
			'post_tags'                        => '',
			'include_sources'                  => '0',
		) ) );

		$this->assert_row(
			array(
				'description'                      => '',
				'post_type'                        => 'page',
				'title_prompt'                     => '',
				'subject_prompt'                   => '',
				'subject_policy'                   => '[]',
				'excerpt_prompt'                   => '',
				'generate_slug'                    => '0',
				'slug_prompt'                      => '',
				'voice_id'                         => null,
				'post_quantity'                    => '1',
				'affiliate_links_enabled'          => '0',
				'affiliate_link_override_id'       => '0',
				'ad_slot_profile_id'               => '0',
				'generate_featured_image'          => '0',
				'featured_image_source'            => 'ai_prompt',
				'image_prompt'                     => '',
				'featured_image_unsplash_keywords' => '',
				'featured_image_media_ids'         => '',
				'post_status'                      => 'draft',
				'post_category'                    => null,
				'post_tags'                        => '',
				'post_author'                      => (string) $this->admin,
				'is_active'                        => '1',
			),
			$this->row( 'aips_templates', $id )
		);
		$this->assertCount( 0, ( new AIPS_Post_Images_Repository() )->get_content_images_for_entity( 'template', $id ) );
	}

	public function test_an_update_without_the_excerpt_prompt_keeps_the_saved_one() {
		$id = $this->save_template( $this->template_fields( array( 'template_id' => '', 'excerpt_prompt' => 'Ask a question.' ) ) );
		$this->save_template( $this->template_fields( array( 'template_id' => (string) $id ) ) );

		$this->assertSame( 'Ask a question.', $this->row( 'aips_templates', $id )['excerpt_prompt'] );
	}

	public function test_template_with_no_status_or_author_selected_gets_usable_values() {
		$id = $this->save_template( $this->template_fields( array( 'post_status' => '', 'post_author' => '' ) ) );

		$this->assert_row(
			array( 'post_status' => 'draft', 'post_author' => (string) $this->admin ),
			$this->row( 'aips_templates', $id )
		);
	}

	public function test_loading_a_template_returns_its_author_name() {
		$author = self::factory()->user->create( array( 'role' => 'contributor', 'display_name' => 'Casey Contributor' ) );
		$id     = $this->save_template( $this->template_fields( array( 'post_author' => (string) $author ) ) );

		$response = $this->post( array( new AIPS_Templates_Controller(), 'ajax_get_template' ), array( 'template_id' => (string) $id ) );

		$this->assertSame( 'Casey Contributor', $response['data']['template']['post_author_name'] );
	}

	public function test_every_schedule_field_is_saved_and_can_be_cleared() {
		$template_id = $this->save_template( $this->template_fields() );
		$other_id    = $this->save_template( $this->template_fields( array( 'name' => 'Other template' ) ) );
		$campaign_id = AIPS_Campaigns_Repository::instance()->create_campaign( array( 'name' => 'Wizard campaign' ) );
		$start       = gmdate( 'Y-m-d', time() + 5 * DAY_IN_SECONDS ) . 'T14:35';

		$id = $this->save_schedule( array(
			'schedule_id'             => '',
			'schedule_title'          => 'Q&A "schedule" \\',
			'template_id'             => (string) $template_id,
			'frequency'               => 'daily',
			'start_time'              => $start,
			'topic'                   => 'Q&A topic',
			'schedule_subject_policy' => array( 'enabled' => '0', 'window' => '44', 'attempts' => '5', 'threshold' => '66', 'fallback' => 'accept' ),
			'article_structure_id'    => '7',
			'rotation_pattern'        => 'sequential',
			'campaign_id'             => (string) $campaign_id,
			'ad_slot_profile_id'      => '14',
			'is_active'               => '1',
		) );

		$this->assert_row(
			array(
				'title'                   => 'Q&A "schedule" \\',
				'template_id'             => (string) $template_id,
				'frequency'               => 'daily',
				'next_run'                => (string) AIPS_DateTime::fromSiteLocal( $start )->toUtc()->timestamp(),
				'topic'                   => 'Q&A topic',
				'schedule_subject_policy' => '{"enabled":0,"window":44,"threshold":66,"attempts":5,"fallback":"accept"}',
				'article_structure_id'    => '7',
				'rotation_pattern'        => 'sequential',
				'campaign_id'             => (string) $campaign_id,
				'ad_slot_profile_id'      => '14',
				'is_active'               => '1',
			),
			$this->row( 'aips_schedule', $id )
		);

		$this->save_schedule( array(
			'schedule_id'             => (string) $id,
			'schedule_title'          => '',
			'template_id'             => (string) $other_id,
			'frequency'               => 'every_monday',
			'start_time'              => $start,
			'topic'                   => '',
			'schedule_subject_policy' => array( 'enabled' => '', 'window' => '', 'attempts' => '', 'threshold' => '', 'fallback' => '' ),
			'article_structure_id'    => '',
			'rotation_pattern'        => '',
			'campaign_id'             => '0',
			'ad_slot_profile_id'      => '0',
			'is_active'               => '0',
		) );

		$this->assert_row(
			array(
				'title'                   => '',
				'template_id'             => (string) $other_id,
				'frequency'               => 'every_monday',
				'topic'                   => '',
				'schedule_subject_policy' => '[]',
				'article_structure_id'    => null,
				'rotation_pattern'        => null,
				'campaign_id'             => null,
				'ad_slot_profile_id'      => '0',
				'is_active'               => '0',
			),
			$this->row( 'aips_schedule', $id )
		);
	}

	public function test_integration_field_mapping_is_saved_with_its_exact_prompt() {
		$template_id = $this->save_template( $this->template_fields() );
		$repo        = new AIPS_Integration_Mappings_Repository();

		$repo->sync_group_mappings( $template_id, 'native_meta', 'post', array(
			array( 'field_key' => 'my_key', 'field_label' => 'My key', 'field_type' => 'freeform_html', 'custom_prompt' => self::PROMPT, 'is_active' => false ),
		) );

		$rows = $repo->get_by_template( $template_id, false );
		$this->assertCount( 1, $rows );
		$this->assert_row(
			array( 'field_key' => 'my_key', 'field_type' => 'freeform_html', 'custom_prompt' => self::PROMPT, 'is_active' => '0' ),
			(array) $rows[0]
		);
	}

	public function test_sanitize_prompt_removes_only_invalid_characters() {
		$this->assertSame( "a\nb", AIPS_Utilities::sanitize_prompt( " a\r\nb\x00\x07 " ) );
		$this->assertSame( 'a b', AIPS_Utilities::sanitize_prompt( "a\r\n\tb", true ) );
		$this->assertSame( '', AIPS_Utilities::sanitize_prompt( array( 'a' ) ) );
	}

	/** @return array{0: callable, 1: string} Schedule endpoint and a date that has passed. */
	private function past_date(): array {
		return array( array( new AIPS_Schedule_Controller(), 'ajax_save_schedule' ), wp_date( 'Y-m-d\\TH:i', time() - 2 * DAY_IN_SECONDS ) );
	}

	public function test_a_new_one_time_schedule_cannot_start_in_the_past() {
		list( $endpoint, $past ) = $this->past_date();
		$fields = array( 'template_id' => (string) $this->save_template( $this->template_fields() ), 'start_time' => $past, 'is_active' => '1' );

		$this->assertFalse( $this->post( $endpoint, $fields + array( 'frequency' => 'once' ) )['success'] );
		// A recurring schedule moves on to its next slot instead.
		$this->assertTrue( $this->post( $endpoint, $fields + array( 'frequency' => 'daily' ) )['success'] );
	}

	public function test_a_one_time_schedule_cannot_be_moved_into_the_past() {
		list( $endpoint, $past ) = $this->past_date();
		$fields = array( 'template_id' => (string) $this->save_template( $this->template_fields() ), 'frequency' => 'once', 'is_active' => '0' );
		$id     = $this->save_schedule( $fields + array( 'start_time' => wp_date( 'Y-m-d\\TH:i', time() + DAY_IN_SECONDS ) ) );
		$fields['schedule_id'] = (string) $id;

		$this->assertFalse( $this->post( $endpoint, $fields + array( 'start_time' => $past ) )['success'] );

		// The date passed on its own: other fields can still be edited.
		( new AIPS_Schedule_Repository() )->update( $id, array( 'next_run' => AIPS_DateTime::fromSiteLocal( $past )->toUtc()->timestamp() ) );
		$this->assertTrue( $this->post( $endpoint, $fields + array( 'start_time' => $past, 'schedule_title' => 'Renamed' ) )['success'] );
		$this->assertSame( 'Renamed', $this->row( 'aips_schedule', $id )['title'] );
	}

	public function test_a_featured_image_source_needs_something_to_choose_from() {
		$endpoint = array( new AIPS_Templates_Controller(), 'ajax_save_template' );
		AIPS_Config::get_instance()->set_option( 'aips_unsplash_access_key', 'test' );

		foreach ( array( 'unsplash' => 'featured_image_unsplash_keywords', 'media_library' => 'featured_image_media_ids' ) as $source => $field ) {
			$fields = $this->template_fields( array( 'generate_featured_image' => '1', 'featured_image_source' => $source ) );
			$this->assertFalse( $this->post( $endpoint, $fields )['success'], $source );
			$this->assertTrue( $this->post( $endpoint, array_merge( $fields, array( 'is_active' => '0' ) ) )['success'], "$source draft" );
			$this->assertTrue( $this->post( $endpoint, $fields + array( $field => '5' ) )['success'], "$source filled" );
		}

		$this->save_template( $this->template_fields( array( 'generate_featured_image' => '1', 'featured_image_source' => 'ai_prompt', 'image_prompt' => '' ) ) );
	}
}

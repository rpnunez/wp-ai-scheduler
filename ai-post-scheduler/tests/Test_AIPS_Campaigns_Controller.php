<?php
/**
 * Tests for AIPS_Campaigns_Controller mutation error handling.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Campaigns_Controller extends WP_UnitTestCase {

	/**
	 * @var int
	 */
	private $admin_user_id;

	public function setUp(): void {
		parent::setUp();

		$this->admin_user_id = $this->factory->user->create(array('role' => 'administrator'));
		wp_set_current_user($this->admin_user_id);

		$_POST = array();
		$_GET = array();
		$_REQUEST = array();
	}

	public function tearDown(): void {
		$_POST = array();
		$_GET = array();
		$_REQUEST = array();

		parent::tearDown();
	}

	public function test_ajax_duplicate_campaign_forwards_wp_error_message_and_code() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('duplicate_campaign'))
			->getMock();
		$repository->method('duplicate_campaign')->willReturn(
			new WP_Error('campaign_duplicate_failed', 'Campaign could not be duplicated.')
		);

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 55,
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_duplicate_campaign'));

		$this->assertFalse($response['success']);
		$this->assertSame('campaign_duplicate_failed', $response['data']['code']);
		$this->assertSame('Campaign could not be duplicated.', $response['data']['message']);
	}

	public function test_ajax_toggle_campaign_forwards_wp_error_message_and_code() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('set_active'))
			->getMock();
		$repository->method('set_active')->willReturn(
			new WP_Error('campaign_update_failed', 'Campaign could not be updated.')
		);

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 41,
			'is_active' => 0,
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_toggle_campaign'));

		$this->assertFalse($response['success']);
		$this->assertSame('campaign_update_failed', $response['data']['code']);
		$this->assertSame('Campaign could not be updated.', $response['data']['message']);
	}

	public function test_ajax_delete_campaign_forwards_delete_blocked_error() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('can_delete_campaign', 'delete_campaign'))
			->getMock();
		$repository->method('can_delete_campaign')->willReturn(true);
		$repository->method('delete_campaign')->willReturn(
			new WP_Error('delete_blocked', 'This campaign has generated posts and can only be archived.')
		);

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 77,
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_delete_campaign'));

		$this->assertFalse($response['success']);
		$this->assertSame('delete_blocked', $response['data']['code']);
		$this->assertSame('This campaign has generated posts and can only be archived.', $response['data']['message']);
	}

	public function test_ajax_archive_campaign_forwards_wp_error_message_and_code() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('archive_campaign'))
			->getMock();
		$repository->method('archive_campaign')->willReturn(
			new WP_Error('campaign_update_failed', 'Campaign could not be archived.')
		);

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 82,
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_archive_campaign'));

		$this->assertFalse($response['success']);
		$this->assertSame('campaign_update_failed', $response['data']['code']);
		$this->assertSame('Campaign could not be archived.', $response['data']['message']);
	}

	public function test_ajax_restore_campaign_forwards_wp_error_message_and_code() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('restore_campaign'))
			->getMock();
		$repository->method('restore_campaign')->willReturn(
			new WP_Error('campaign_update_failed', 'Campaign could not be restored.')
		);

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 93,
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_restore_campaign'));

		$this->assertFalse($response['success']);
		$this->assertSame('campaign_update_failed', $response['data']['code']);
		$this->assertSame('Campaign could not be restored.', $response['data']['message']);
	}

	public function test_ajax_finalize_campaign_forwards_repository_wp_error_without_try_catch_contract() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('create_campaign_bundle'))
			->getMock();
		$repository->method('create_campaign_bundle')->willReturn(
			new WP_Error('campaign_create_failed', 'Campaign could not be saved.')
		);

		$template_repository = $this->getMockBuilder('AIPS_Template_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('get_all'))
			->getMock();
		$template_repository->method('get_all')->willReturn(array());

		$controller = new AIPS_Campaigns_Controller($repository, $template_repository);

		$_POST = array(
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
			'payload' => wp_json_encode(array(
				'campaign_name' => 'Campaign Alpha',
				'content_goal' => 'Goal',
				'campaign_mode' => 'template',
				'template_mode' => 'custom',
				'prompt_template' => 'Prompt body',
				'frequency' => 'daily',
				'start_time' => '2026-06-01T09:00',
			)),
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_finalize_campaign'));

		$this->assertFalse($response['success']);
		$this->assertSame('campaign_create_failed', $response['data']['code']);
		$this->assertSame('Campaign could not be saved.', $response['data']['message']);
	}

	public function test_render_detail_page_shows_inline_error_notice_when_mutation_returns_wp_error() {
		$campaign = $this->get_campaign_object();
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('get_campaign_by_id', 'update_campaign', 'get_templates_by_campaign', 'get_schedules_by_campaign', 'get_campaign_health', 'get_recent_activity', 'get_recent_generated_posts'))
			->getMock();
		$repository->method('get_campaign_by_id')->willReturn($campaign);
		$repository->method('update_campaign')->willReturn(new WP_Error('campaign_update_failed', 'Campaign could not be updated.'));
		$repository->method('get_templates_by_campaign')->willReturn(array());
		$repository->method('get_schedules_by_campaign')->willReturn(array());
		$repository->method('get_campaign_health')->willReturn($this->get_campaign_health());
		$repository->method('get_recent_activity')->willReturn(array());
		$repository->method('get_recent_generated_posts')->willReturn(array());

		$controller = new AIPS_Campaigns_Controller($repository);

		$_GET = array('campaign_id' => 14);
		$_POST = array(
			'aips_campaign_detail_nonce' => wp_create_nonce('aips_campaign_detail_save_14'),
			'detail_action' => 'save',
			'campaign_name' => 'Renamed Campaign',
			'content_goal' => 'Updated goal',
		);

		ob_start();
		$controller->render_detail_page();
		$output = ob_get_clean();

		$this->assertStringContainsString('Campaign could not be updated.', $output);
		$this->assertStringNotContainsString('Campaign updated.', $output);
	}

	public function test_render_detail_page_redirects_after_successful_save_to_prevent_post_resubmission() {
		$campaign = $this->get_campaign_object();
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('get_campaign_by_id', 'update_campaign'))
			->getMock();
		$repository->method('get_campaign_by_id')->willReturn($campaign);
		$repository->method('update_campaign')->willReturn(true);

		$controller = new AIPS_Campaigns_Controller($repository);

		$_GET = array('campaign_id' => 14);
		$_POST = array(
			'aips_campaign_detail_nonce' => wp_create_nonce('aips_campaign_detail_save_14'),
			'detail_action' => 'save',
			'campaign_name' => 'Renamed Campaign',
			'content_goal' => 'Updated goal',
			'current_tab'  => 'directives',
		);

		$redirect_location = '';
		$redirect_filter = static function($location) use (&$redirect_location) {
			$redirect_location = $location;
			return false;
		};
		add_filter('wp_redirect', $redirect_filter);

		ob_start();
		$controller->render_detail_page();
		ob_end_clean();

		remove_filter('wp_redirect', $redirect_filter);

		$this->assertStringContainsString('page=aips-campaign-detail', $redirect_location);
		$this->assertStringContainsString('campaign_id=14', $redirect_location);
		$this->assertStringContainsString('detail_notice=save', $redirect_location);
		$this->assertStringContainsString('tab=directives', $redirect_location);
	}

	public function test_ajax_quick_create_campaign_success() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('create_campaign'))
			->getMock();
		$repository->method('create_campaign')->willReturn(88);

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce'        => wp_create_nonce('aips_ajax_nonce'),
			'name'         => 'Quick Campaign',
			'content_goal' => 'Reach tech audience',
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_quick_create_campaign'));

		$this->assertTrue($response['success']);
		$this->assertSame(88, $response['data']['campaign_id']);
		$this->assertStringContainsString('campaign_id=88', $response['data']['redirect_url']);
		$this->assertStringContainsString('campaign_id=88', $response['data']['detail_url']);
	}

	public function test_ajax_update_campaign_template_overrides_maps_aliases_and_casts() {
		$captured_overrides = null;
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('update_template_overrides', 'get_template_overrides'))
			->getMock();
		$repository->method('get_template_overrides')->willReturn(array('post_type' => 'page'));
		$repository->method('update_template_overrides')
			->willReturnCallback(function($campaign_id, $template_id, $overrides) use (&$captured_overrides) {
				$captured_overrides = $overrides;
				return true;
			});

		$controller = new AIPS_Campaigns_Controller($repository);

		$author_id = $this->factory->user->create(array('role' => 'author'));
		$news_id   = $this->factory->category->create(array('name' => 'News'));
		$tech_id   = $this->factory->category->create(array('name' => 'Tech'));

		$_POST = array(
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 14,
			'template_id' => 5,
			'overrides'   => array(
				'author_id'            => (string) $author_id,
				'categories'           => 'News, Tech',
				'tags'                 => 'ai, auto',
				'article_structure_id' => '12',
				'voice_id'             => '3',
				'post_status'          => 'publish',
			),
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_update_campaign_template_overrides'));

		$this->assertTrue($response['success']);
		$this->assertSame($author_id, $captured_overrides['post_author']);
		$this->assertSame(array($news_id, $tech_id), $captured_overrides['post_category']);
		$this->assertSame('ai, auto', $captured_overrides['post_tags']);
		$this->assertSame(12, $captured_overrides['article_structure_id']);
		$this->assertSame(3, $captured_overrides['voice_id']);
		$this->assertSame('publish', $captured_overrides['post_status']);
		$this->assertSame('page', $captured_overrides['post_type'], 'The form does not show the post type, so the saved one is kept.');
	}

	public function test_ajax_link_campaign_template_success() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('link_template'))
			->getMock();
		$repository->method('link_template')->willReturn(true);

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 14,
			'template_id' => 5,
			'overrides'   => array('post_status' => 'draft'),
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_link_campaign_template'));

		$this->assertTrue($response['success']);
		$this->assertSame('Template linked to campaign.', $response['data']['message']);
	}

	public function test_ajax_unlink_campaign_template_success() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('unlink_template'))
			->getMock();
		$repository->method('unlink_template')->willReturn(true);

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 14,
			'template_id' => 5,
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_unlink_campaign_template'));

		$this->assertTrue($response['success']);
		$this->assertSame('Template unlinked from campaign.', $response['data']['message']);
	}

	public function test_ajax_update_campaign_template_overrides_success() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('update_template_overrides', 'get_template_overrides'))
			->getMock();
		$repository->method('get_template_overrides')->willReturn(array('post_type' => 'page'));
		$repository->method('update_template_overrides')->willReturn(true);

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 14,
			'template_id' => 5,
			'overrides'   => array('post_status' => 'publish', 'voice_id' => 3),
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_update_campaign_template_overrides'));

		$this->assertTrue($response['success']);
		$this->assertSame('Template overrides updated.', $response['data']['message']);
	}

	public function test_ajax_run_campaign_all_templates_without_templates_returns_error() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('get_campaign_by_id', 'get_templates_by_campaign'))
			->getMock();
		$repository->method('get_campaign_by_id')->willReturn((object) array(
			'id'          => 14,
			'is_active'   => 1,
			'is_archived' => 0,
		));
		$repository->method('get_templates_by_campaign')->willReturn(array());

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 14,
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_run_campaign_all_templates'));

		$this->assertFalse($response['success']);
		$this->assertSame('no_templates', $response['data']['code']);
	}

	public function test_ajax_run_campaign_all_templates_archived_campaign_returns_error() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('get_campaign_by_id'))
			->getMock();
		$repository->method('get_campaign_by_id')->willReturn((object) array(
			'id'          => 14,
			'is_active'   => 0,
			'is_archived' => 1,
		));

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 14,
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_run_campaign_all_templates'));

		$this->assertFalse($response['success']);
		$this->assertSame('campaign_not_runnable', $response['data']['code']);
	}

	public function test_ajax_run_campaign_all_templates_works_on_a_paused_campaign() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('get_campaign_by_id', 'get_templates_by_campaign'))
			->getMock();
		$repository->method('get_campaign_by_id')->willReturn((object) array(
			'id'          => 14,
			'is_active'   => 0,
			'is_archived' => 0,
		));
		$repository->method('get_templates_by_campaign')->willReturn(array(
			(object) array('id' => 101, 'name' => 'T1', 'is_active' => 1),
		));

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 14,
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_run_campaign_all_templates'));

		$this->assertTrue($response['success']);
		$this->assertSame(101, $response['data']['templates'][0]['id']);
	}

	public function test_ajax_run_campaign_all_templates_with_all_inactive_templates_returns_error() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('get_campaign_by_id', 'get_templates_by_campaign'))
			->getMock();
		$repository->method('get_campaign_by_id')->willReturn((object) array(
			'id'          => 14,
			'is_active'   => 1,
			'is_archived' => 0,
		));
		$repository->method('get_templates_by_campaign')->willReturn(array(
			(object) array('id' => 101, 'name' => 'Inactive T1', 'is_active' => 0),
			(object) array('id' => 102, 'name' => 'Inactive T2', 'is_active' => '0'),
		));

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 14,
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_run_campaign_all_templates'));

		$this->assertFalse($response['success']);
		$this->assertSame('no_active_templates', $response['data']['code']);
	}

	public function test_ajax_run_campaign_all_templates_without_template_id_returns_active_template_plan() {
		$repository = $this->get_runnable_campaign_repository();
		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 14,
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_run_campaign_all_templates'));

		$this->assertTrue($response['success']);
		$this->assertSame(14, $response['data']['campaign_id']);
		$this->assertSame(
			array(
				array('id' => 101, 'name' => 'Active T1'),
				array('id' => 103, 'name' => 'Active T3'),
			),
			$response['data']['templates']
		);
	}

	public function test_ajax_run_campaign_all_templates_rejects_template_outside_campaign() {
		$repository = $this->get_runnable_campaign_repository();
		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 14,
			'template_id' => 102,
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_run_campaign_all_templates'));

		$this->assertFalse($response['success']);
		$this->assertSame('template_not_in_campaign', $response['data']['code']);
	}

	public function test_ajax_run_campaign_all_templates_refuses_while_campaign_is_locked() {
		$repository = $this->get_runnable_campaign_repository();
		$controller = new AIPS_Campaigns_Controller($repository);

		$this->assertTrue(AIPS_Lock::acquire('aips_campaign_run_14', 60));

		$_POST = array(
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 14,
			'template_id' => 101,
		);
		$_REQUEST = $_POST;

		try {
			$response = $this->capture_ajax(array($controller, 'ajax_run_campaign_all_templates'));
		} finally {
			AIPS_Lock::release('aips_campaign_run_14');
		}

		$this->assertFalse($response['success']);
		$this->assertSame('campaign_run_locked', $response['data']['code']);
	}

	public function test_read_campaign_defaults_silo_enabled_string_false_deserializes_to_zero() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->getMock();
		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array('silo_enabled' => 'false');

		$method = new ReflectionMethod('AIPS_Campaigns_Controller', 'read_campaign_defaults_from_request');
		$method->setAccessible(true);
		$data = $method->invoke($controller, false);

		$this->assertSame(0, $data['silo_enabled']);
	}

	public function test_ajax_update_campaign_template_overrides_rejects_unknown_post_status() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('update_template_overrides'))
			->getMock();
		$repository->expects($this->never())->method('update_template_overrides');

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 14,
			'template_id' => 5,
			'overrides'   => array('post_status' => 'not-a-status'),
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_update_campaign_template_overrides'));

		$this->assertFalse($response['success']);
		$this->assertSame('invalid_overrides', $response['data']['code']);
	}

	public function test_ajax_update_campaign_template_overrides_rejects_unknown_author() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('update_template_overrides'))
			->getMock();
		$repository->expects($this->never())->method('update_template_overrides');

		$controller = new AIPS_Campaigns_Controller($repository);

		$_POST = array(
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
			'campaign_id' => 14,
			'template_id' => 5,
			'overrides'   => array('post_author' => 999999),
		);
		$_REQUEST = $_POST;

		$response = $this->capture_ajax(array($controller, 'ajax_update_campaign_template_overrides'));

		$this->assertFalse($response['success']);
		$this->assertSame('invalid_overrides', $response['data']['code']);
	}

	private function get_runnable_campaign_repository() {
		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('get_campaign_by_id', 'get_templates_by_campaign'))
			->getMock();
		$repository->method('get_campaign_by_id')->willReturn((object) array(
			'id'          => 14,
			'is_active'   => 1,
			'is_archived' => 0,
		));
		$repository->method('get_templates_by_campaign')->willReturn(array(
			(object) array('id' => 101, 'name' => 'Active T1', 'is_active' => 1),
			(object) array('id' => 102, 'name' => 'Inactive T2', 'is_active' => '0'),
			(object) array('id' => 103, 'name' => 'Active T3', 'is_active' => '1'),
		));

		return $repository;
	}

	private function capture_ajax(callable $callable) {
		ob_start();

		try {
			$callable();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		} catch (WPAjaxDieStopException $e) {
			// Expected.
		}

		return json_decode(ob_get_clean(), true);
	}

	private function get_campaign_object() {
		return (object) array(
			'id' => 14,
			'name' => 'Campaign Alpha',
			'content_goal' => 'Goal',
			'campaign_mode' => 'template',
			'is_active' => 1,
			'is_archived' => 0,
			'next_run' => 0,
			'last_run' => 0,
			'linked_schedule_count' => 0,
			'active_schedule_count' => 0,
			'generated_posts_count' => 0,
			'primary_schedule_id' => 0,
		);
	}

	private function get_campaign_health() {
		return array(
			'failed_generation_count' => 0,
			'pending_review_count' => 0,
			'inactive_schedule_count' => 0,
			'empty_template_prompt_count' => 0,
			'has_future_run' => 0,
			'failed_last_run' => 0,
		);
	}
}

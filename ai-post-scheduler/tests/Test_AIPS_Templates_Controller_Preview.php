<?php
/**
 * Test Template Preview Functionality
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Templates_Controller_Preview extends WP_Ajax_UnitTestCase {

	private $controller;
	private $admin_user;

	public function set_up(): void {
		parent::set_up();

		// Create admin user for permissions
		$this->admin_user = $this->factory->user->create(array('role' => 'administrator'));
		wp_set_current_user($this->admin_user);

		// Initialize controller
		$this->controller = new AIPS_Templates_Controller();
	}

	public function tear_down(): void {
		$_POST = array();
		$_REQUEST = array();
		wp_set_current_user(0);
		parent::tear_down();
	}

	private function capture_ajax_callable($callable) {
		$this->_last_response = '';

		$level = ob_get_level();
		ob_start();
		try {
			call_user_func($callable);
		} catch (WPAjaxDieContinueException $e) {
			// Expected for wp_send_json_* responses.
		} catch (WPAjaxDieStopException $e) {
			// Expected for wp_die()-style exits.
		} finally {
			// The WordPress AJAX die handler can already have consumed our buffer.
			$output = ob_get_level() > $level ? ob_get_clean() : '';
		}

		if ('' !== trim($output) && '' === $this->_last_response) {
			$this->_last_response = $output;
		}

		if ('' === $this->_last_response) {
			return null;
		}

		return json_decode(strtok(trim($this->_last_response), "\r\n"), true);
	}

	public function test_legacy_empty_group_preview_reports_warning_without_usage() {
		$_POST = array('nonce' => wp_create_nonce('aips_ajax_nonce'), 'prompt_template' => 'Write {{topic}}', 'include_sources' => '1');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$response = $this->capture_ajax_callable(array($this->controller, 'ajax_preview_template_prompts'));
		$this->assertTrue($response['success']);
		$this->assertSame('no_groups', $response['data']['metadata']['sources_selection']['diagnostics'][0]['reason']);
		$this->assertSame(array(), $response['data']['metadata']['sources_selection']['snapshots']);
	}

	public function test_template_save_rejects_sources_without_groups() {
		$_POST = array('nonce' => wp_create_nonce('aips_ajax_nonce'), 'name' => 'Fixture', 'prompt_template' => 'Write {{topic}}', 'include_sources' => '1');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$response = $this->capture_ajax_callable(array($this->controller, 'ajax_save_template'));
		$this->assertFalse($response['success']);
		$this->assertStringContainsString('source group', $response['data']['message']);
	}

	/**
	 * Test that preview endpoint requires valid nonce
	 */
	public function test_preview_requires_nonce() {
		$_POST['prompt_template'] = 'Test content prompt';
		$_POST['nonce'] = 'invalid_nonce';
		$_REQUEST['nonce'] = $_POST['nonce'];

		$response = $this->capture_ajax_callable(array($this->controller, 'ajax_preview_template_prompts'));

		$this->assertFalse($response['success']);
		$this->assertSame('error', $response['data']['code']);
	}

	/**
	 * Test that preview requires content prompt
	 */
	public function test_preview_requires_content_prompt() {
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['prompt_template'] = '';

		$response = $this->capture_ajax_callable(array($this->controller, 'ajax_preview_template_prompts'));
		$this->assertFalse($response['success']);
		$this->assertArrayHasKey('message', $response['data']);
	}

	/**
	 * Test successful preview generation
	 */
	public function test_preview_generates_prompts() {
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['prompt_template'] = 'Write a blog post about {{topic}}';
		$_POST['title_prompt'] = 'Create a catchy title';
		$_POST['voice_id'] = 0;
		$_POST['article_structure_id'] = 0;
		$_POST['image_prompt'] = '';
		$_POST['generate_featured_image'] = 0;

		$response = $this->capture_ajax_callable(array($this->controller, 'ajax_preview_template_prompts'));

		$this->assertTrue($response['success'], 'Preview should succeed');
		$this->assertArrayHasKey('prompts', $response['data']);
		$this->assertArrayHasKey('metadata', $response['data']);

		// Check prompts structure
		$prompts = $response['data']['prompts'];
		$this->assertArrayHasKey('content', $prompts);
		$this->assertArrayHasKey('title', $prompts);
		$this->assertArrayHasKey('excerpt', $prompts);
		$this->assertArrayHasKey('image', $prompts);

		// Content prompt should have processed the topic variable
		$this->assertStringContainsString('Write a blog post about Example generated headline', $prompts['content']);
	}

	/**
	 * Test preview with voice
	 */
	public function test_preview_with_voice() {
		// Create a test voice
		$voice_service = new AIPS_Voices();
		$voice_id = $voice_service->save(array(
			'name' => 'Test Voice',
			'title_prompt' => 'Use a professional tone',
			'content_instructions' => 'Write in a formal style',
		));

		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['prompt_template'] = 'Write about {{topic}}';
		$_POST['title_prompt'] = '';
		$_POST['voice_id'] = $voice_id;
		$_POST['article_structure_id'] = 0;
		$_POST['generate_featured_image'] = 0;

		$response = $this->capture_ajax_callable(array($this->controller, 'ajax_preview_template_prompts'));

		$this->assertTrue($response['success']);
		$this->assertEquals('Test Voice', $response['data']['metadata']['voice']);

		// Voice instructions should be included in content prompt
		$this->assertStringContainsString('formal style', $response['data']['prompts']['content']);

		// Clean up
		$voice_service->delete($voice_id);
	}

	/**
	 * Test preview with image prompt
	 */
	public function test_preview_with_image() {
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['prompt_template'] = 'Write about {{topic}}';
		$_POST['title_prompt'] = '';
		$_POST['voice_id'] = 0;
		$_POST['article_structure_id'] = 0;
		$_POST['generate_featured_image'] = 1;
		$_POST['featured_image_source'] = 'ai_prompt';
		$_POST['image_prompt'] = 'A beautiful landscape with {{topic}}';

		$response = $this->capture_ajax_callable(array($this->controller, 'ajax_preview_template_prompts'));

		$this->assertTrue($response['success']);
		$this->assertNotEmpty($response['data']['prompts']['image']);
		$this->assertStringContainsString('A beautiful landscape with Example generated headline', $response['data']['prompts']['image']);
	}

	/**
	 * Test preview permission check
	 */
	public function test_preview_permission_denied() {
		// Set current user to subscriber
		$subscriber = $this->factory->user->create(array('role' => 'subscriber'));
		wp_set_current_user($subscriber);

		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['prompt_template'] = 'Test content';

		$response = $this->capture_ajax_callable(array($this->controller, 'ajax_preview_template_prompts'));
		$this->assertFalse($response['success']);
		$this->assertStringContainsString('Permission denied', $response['data']['message']);
	}

	private function with_mock_ai_service(callable $callback) {
		$container = AIPS_Container::get_instance();
		$singletons_prop = new ReflectionProperty($container, 'singletons');
		$singletons_prop->setAccessible(true);
		$bindings_prop = new ReflectionProperty($container, 'singleton_bindings');
		$bindings_prop->setAccessible(true);

		$prev_singletons = $singletons_prop->getValue($container);
		$prev_bindings   = $bindings_prop->getValue($container);

		$mock_ai = $this->createMock(AIPS_AI_Service_Interface::class);
		$mock_ai->method('is_available')->willReturn(true);
		$mock_ai->method('supports_conversation')->willReturn(false);
		$mock_ai->method('generate_text')->willReturn('Generated Preview Text');

		$singletons = $prev_singletons;
		$bindings   = $prev_bindings;
		$singletons[AIPS_AI_Service_Interface::class] = $mock_ai;
		$bindings[AIPS_AI_Service_Interface::class]   = static function () use ($mock_ai) {
			return $mock_ai;
		};
		$singletons_prop->setValue($container, $singletons);
		$bindings_prop->setValue($container, $bindings);

		try {
			return $callback();
		} finally {
			$singletons_prop->setValue($container, $prev_singletons);
			$bindings_prop->setValue($container, $prev_bindings);
		}
	}

	public function test_ajax_test_template_passes_slug_and_empty_images_override() {
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['name'] = 'Test Template';
		$_POST['prompt_template'] = 'Write about {{topic}}';
		$_POST['generate_slug'] = 1;
		$_POST['slug_prompt'] = 'custom slug instruction';
		$_POST['template_post_images'] = '[]'; // Explicitly empty image configuration

		$response = $this->with_mock_ai_service(function () {
			return $this->capture_ajax_callable(array($this->controller, 'ajax_test_template'));
		});
		$this->assertTrue($response['success']);
		$this->assertArrayHasKey('result', $response['data']);
		// Slug was enabled in preview context, so it should be populated (either AI or title fallback)
		$this->assertNotEmpty($response['data']['result']['slug']);
		// Explicitly empty image collection means post_images preview array is empty
		$this->assertSame(array(), $response['data']['result']['post_images']);
	}

	public function test_ajax_test_template_omits_slug_when_disabled() {
		$_POST['nonce'] = wp_create_nonce('aips_ajax_nonce');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['name'] = 'Test Template No Slug';
		$_POST['prompt_template'] = 'Write about {{topic}}';
		$_POST['generate_slug'] = 0;

		$response = $this->with_mock_ai_service(function () {
			return $this->capture_ajax_callable(array($this->controller, 'ajax_test_template'));
		});
		$this->assertTrue($response['success']);
		$this->assertArrayHasKey('result', $response['data']);
		$this->assertEmpty($response['data']['result']['slug']);
	}

	public function test_ajax_test_template_rejects_sources_without_groups() {
		$_POST = array('nonce' => wp_create_nonce('aips_ajax_nonce'), 'name' => 'Fixture', 'prompt_template' => 'Write {{topic}}', 'include_sources' => '1');
		$_REQUEST['nonce'] = $_POST['nonce'];
		$response = $this->capture_ajax_callable(array($this->controller, 'ajax_test_template'));
		$this->assertFalse($response['success']);
		$this->assertStringContainsString('source group', $response['data']['message']);
	}

	public function test_ajax_test_template_injects_selected_sources() {
		$sources = new AIPS_Sources_Repository();
		$source_id = $sources->create(array('url' => 'https://test-generation.selection.example.com', 'is_active' => 1));
		$sources->set_source_terms($source_id, array(799));
		$data = new AIPS_Sources_Data_Repository();
		$data->insert_if_new($source_id, array('url' => 'https://test-generation.selection.example.com', 'extracted_text' => 'Test generation reference', 'fetch_status' => 'success'));

		$_POST = array(
			'nonce'            => wp_create_nonce('aips_ajax_nonce'),
			'name'             => 'Fixture',
			'prompt_template'  => 'Write about {{topic}}',
			'include_sources'  => '1',
			'source_group_ids' => array('799'),
		);
		$_REQUEST['nonce'] = $_POST['nonce'];

		$prompts = array();
		$container = AIPS_Container::get_instance();
		$singletons_prop = new ReflectionProperty($container, 'singletons');
		$singletons_prop->setAccessible(true);
		$bindings_prop = new ReflectionProperty($container, 'singleton_bindings');
		$bindings_prop->setAccessible(true);
		$prev_singletons = $singletons_prop->getValue($container);
		$prev_bindings   = $bindings_prop->getValue($container);

		$mock_ai = $this->createMock(AIPS_AI_Service_Interface::class);
		$mock_ai->method('is_available')->willReturn(true);
		$mock_ai->method('supports_conversation')->willReturn(false);
		$mock_ai->method('generate_text')->willReturnCallback(function ($prompt) use (&$prompts) {
			$prompts[] = $prompt;
			return 'Generated Preview Text';
		});
		$singletons = $prev_singletons;
		$bindings   = $prev_bindings;
		$singletons[AIPS_AI_Service_Interface::class] = $mock_ai;
		$bindings[AIPS_AI_Service_Interface::class]   = static function () use ($mock_ai) {
			return $mock_ai;
		};
		$singletons_prop->setValue($container, $singletons);
		$bindings_prop->setValue($container, $bindings);

		try {
			$response = $this->capture_ajax_callable(array($this->controller, 'ajax_test_template'));
		} finally {
			$singletons_prop->setValue($container, $prev_singletons);
			$bindings_prop->setValue($container, $prev_bindings);
			$sources->delete($source_id);
		}

		$this->assertTrue($response['success']);
		$this->assertStringContainsString('Test generation reference', implode("\n", $prompts));
	}
}

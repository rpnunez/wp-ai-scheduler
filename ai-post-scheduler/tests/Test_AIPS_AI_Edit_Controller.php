<?php
/**
 * Tests for AI Edit Controller
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_AI_Edit_Controller extends WP_UnitTestCase {
	
	private $controller;
	private $service;
	private $history_repository;
	private $template_repository;
	
	public function setUp(): void {
		parent::setUp();
		$this->history_repository = new AIPS_History_Repository();
		$this->template_repository = new AIPS_Template_Repository();
		$this->service = new AIPS_Component_Regeneration_Service();
		$this->controller = new AIPS_AI_Edit_Controller();
		
		// Set up admin user for permission checks
		wp_set_current_user($this->factory->user->create(array('role' => 'administrator')));
	}
	
	public function tearDown(): void {
		parent::tearDown();
	}

	private function sync_request_from_post() {
		$_REQUEST = $_POST;
	}
	
	/**
	 * Test that the controller can be instantiated
	 */
	public function test_controller_instantiation() {
		$this->assertInstanceOf('AIPS_AI_Edit_Controller', $this->controller);
	}
	
	/**
	 * Test that AJAX actions are registered
	 */
	public function test_ajax_actions_registered() {
		$this->assertTrue(has_action('wp_ajax_aips_get_post_components'));
		$this->assertTrue(has_action('wp_ajax_aips_regenerate_component'));
		$this->assertTrue(has_action('wp_ajax_aips_regenerate_all_components'));
		$this->assertTrue(has_action('wp_ajax_aips_save_post_components'));
		$this->assertTrue(has_action('wp_ajax_aips_reset_component_overrides'));
	}

	/**
	 * Test get_post_components requires proper nonce
	 */
	public function test_get_post_components_requires_nonce() {
		$_POST = array(
			'action' => 'aips_get_post_components',
			'post_id' => 1,
			'history_id' => 1,
		);
		
		// Should fail without nonce
		$exception_thrown = false;
		ob_start();
		try {
			$this->controller->ajax_get_post_components();
		} catch (WPAjaxDieStopException $e) {
			// Expected - nonce check failed with wp_die
			$exception_thrown = true;
		} catch (WPAjaxDieContinueException $e) {
			// Also acceptable - nonce check failed with wp_send_json_error
			$exception_thrown = true;
		}
		ob_end_clean();
		
		$this->assertTrue($exception_thrown, 'Nonce validation should have thrown an exception');
	}
	
	/**
	 * Test get_post_components requires valid post ID
	 */
	public function test_get_post_components_requires_valid_post() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Test Post',
			'post_content' => 'Test content',
			'post_excerpt' => 'Test excerpt',
		));

		$template = (object) array(
			'id' => 1,
			'name' => 'Injected Template',
			'prompt_template' => 'Test prompt template',
			'title_prompt' => 'Injected title prompt',
			'post_status' => 'draft',
			'post_type' => 'post',
			'post_category' => 0,
			'post_author' => get_current_user_id(),
		);

		$mock_service = $this->getMockBuilder( 'AIPS_Component_Regeneration_Service' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_generation_context' ) )
			->getMock();

		$mock_service->method( 'get_generation_context' )
			->willReturn(
				array(
					'history_id' => 101,
					'post_id' => $post_id,
					'context_type' => 'template',
					'context_name' => 'Injected Template',
					'generation_context' => new AIPS_Template_Context( $template, null, 'Injected Topic' ),
				)
			);

		$controller = new AIPS_AI_Edit_Controller( $mock_service );
		
		// Set up request with valid nonce
		$_POST = array(
			'action' => 'aips_get_post_components',
			'post_id' => $post_id,
			'history_id' => 101,
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();
		
		// This should succeed (just checking it doesn't throw an error)
		ob_start();
		try {
			$controller->ajax_get_post_components();
		} catch (WPAjaxDieContinueException $e) {
			// wp_send_json_success throws this
			$output = ob_get_clean();
			$response = json_decode($output, true);
			
			$this->assertTrue($response['success']);
			$this->assertArrayHasKey('components', $response['data']);
			$this->assertArrayHasKey('title', $response['data']['components']);
			$this->assertArrayHasKey('slug', $response['data']['components']);
			$this->assertArrayHasKey('excerpt', $response['data']['components']);
			$this->assertArrayHasKey('content', $response['data']['components']);
			$this->assertArrayHasKey('featured_image', $response['data']['components']);
			return;
		} catch (Exception $e) {
			ob_end_clean();
			$this->fail('Should not throw exception: ' . $e->getMessage());
		}
		ob_end_clean();
		$this->fail('Should have thrown WPAjaxDieContinueException');
	}

	/**
	 * Test get_post_components resolves history_id via repository when omitted in request.
	 */
	public function test_get_post_components_resolves_history_id_when_omitted() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Auto Resolved Post',
			'post_content' => 'Auto resolved content',
			'post_excerpt' => 'Auto resolved excerpt',
		));

		$template = (object) array(
			'id' => 2,
			'name' => 'Auto Template',
			'prompt_template' => 'Prompt template',
			'title_prompt' => 'Title prompt',
			'post_status' => 'draft',
			'post_type' => 'post',
			'post_category' => 0,
			'post_author' => get_current_user_id(),
		);

		$mock_service = $this->getMockBuilder('AIPS_Component_Regeneration_Service')
			->disableOriginalConstructor()
			->onlyMethods(array('get_generation_context'))
			->getMock();

		$mock_service->method('get_generation_context')
			->with(303)
			->willReturn(
				array(
					'history_id' => 303,
					'post_id' => $post_id,
					'context_type' => 'template',
					'context_name' => 'Auto Template',
					'generation_context' => new AIPS_Template_Context($template, null, 'Auto Topic'),
				)
			);

		$mock_repo = $this->createMock('AIPS_History_Repository_Interface');
		$mock_repo->method('get_by_post_id')
			->with($post_id)
			->willReturn((object) array('id' => 303, 'post_id' => $post_id));

		$controller = new AIPS_AI_Edit_Controller($mock_service, $mock_repo);

		$_POST = array(
			'action' => 'aips_get_post_components',
			'post_id' => $post_id,
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$controller->ajax_get_post_components();
		} catch (WPAjaxDieContinueException $e) {
			$output = ob_get_clean();
			$response = json_decode($output, true);

			$this->assertTrue($response['success']);
			$this->assertSame(303, $response['data']['history_id']);
			$this->assertSame($post_id, $response['data']['post_id']);
			return;
		} catch (Exception $e) {
			ob_end_clean();
			$this->fail('Should not throw exception: ' . $e->getMessage());
		}
		ob_end_clean();
		$this->fail('Should have thrown WPAjaxDieContinueException');
	}

	/**
	 * Run an AI Edit handler and return the decoded JSON response.
	 *
	 * @param AIPS_AI_Edit_Controller $controller Controller under test.
	 * @param string                  $method     Handler method name.
	 * @param array                   $post       Request fields; a valid nonce is added.
	 * @return array
	 */
	private function run_ai_edit_handler($controller, $method, array $post) {
		$_POST = array_merge($post, array('nonce' => wp_create_nonce('aips_ajax_nonce')));
		$this->sync_request_from_post();

		ob_start();
		try {
			$controller->$method();
		} catch (WPAjaxDieContinueException $e) {
			// Expected: wp_send_json_* ends the request.
		}

		return json_decode(ob_get_clean(), true);
	}

	/**
	 * A Contributor naming someone else's post is denied before the handler
	 * looks up or creates a history record for that post.
	 */
	public function test_post_scoped_handlers_deny_other_users_post_before_touching_history() {
		$owner_id = get_current_user_id();
		$post_id  = $this->factory->post->create(array('post_author' => $owner_id, 'post_status' => 'publish'));
		wp_set_current_user($this->factory->user->create(array('role' => 'contributor')));
		$this->assertTrue(current_user_can('edit_posts'));
		$this->assertFalse(current_user_can('edit_post', $post_id));

		$requests = array(
			'ajax_get_post_components'  => array('action' => 'aips_get_post_components', 'post_id' => $post_id),
			'ajax_regenerate_component' => array('action' => 'aips_regenerate_component', 'post_id' => $post_id, 'component' => 'title'),
		);

		foreach ($requests as $method => $request) {
			$mock_repo = $this->createMock('AIPS_History_Repository_Interface');
			$mock_repo->expects($this->never())->method($this->anything());

			$mock_service = $this->getMockBuilder('AIPS_Component_Regeneration_Service')
				->disableOriginalConstructor()
				->getMock();
			$mock_service->expects($this->never())->method('get_generation_context');

			$response = $this->run_ai_edit_handler(new AIPS_AI_Edit_Controller($mock_service, $mock_repo), $method, $request);

			$this->assertFalse($response['success'], $method);
			$this->assertStringContainsString('permission', $response['data']['message'], $method);
		}
	}

	/**
	 * A history record with no post_id belongs to no post, so it cannot be
	 * paired with the requested post_id.
	 */
	public function test_post_scoped_handlers_reject_history_context_without_post_id() {
		$post_id = $this->factory->post->create();

		$template = (object) array(
			'id'              => 9,
			'name'            => 'Someone Else Template',
			'prompt_template' => 'Prompt',
			'title_prompt'    => 'Title prompt',
			'post_status'     => 'draft',
			'post_type'       => 'post',
			'post_category'   => 0,
			'post_author'     => get_current_user_id(),
		);

		$requests = array(
			'ajax_get_post_components'      => array('action' => 'aips_get_post_components', 'post_id' => $post_id, 'history_id' => 404),
			'ajax_regenerate_component'     => array('action' => 'aips_regenerate_component', 'post_id' => $post_id, 'history_id' => 404, 'component' => 'title'),
			'ajax_regenerate_all_components' => array('action' => 'aips_regenerate_all_components', 'post_id' => $post_id, 'history_id' => 404),
		);

		foreach ($requests as $method => $request) {
			$mock_service = $this->getMockBuilder('AIPS_Component_Regeneration_Service')
				->disableOriginalConstructor()
				->getMock();
			$mock_service->method('get_generation_context')->willReturn(array(
				'history_id'         => 404,
				'post_id'            => null,
				'context_type'       => 'template',
				'context_name'       => 'Someone Else Template',
				'generation_context' => new AIPS_Template_Context($template, null, 'Topic'),
			));
			$mock_service->expects($this->never())->method('regenerate_title');

			$response = $this->run_ai_edit_handler(new AIPS_AI_Edit_Controller($mock_service), $method, $request);

			$this->assertFalse($response['success'], $method);
			$this->assertStringContainsString('Invalid history context', $response['data']['message'], $method);
		}
	}

	/**
	 * Test regenerate_component validates component type
	 */
	public function test_regenerate_component_validates_type() {
		$post_id = $this->factory->post->create();
		$history_id = $this->history_repository->create(array(
			'template_id' => 1,
			'post_id' => $post_id,
			'status' => 'completed',
		));
		
		$_POST = array(
			'action' => 'aips_regenerate_component',
			'post_id' => $post_id,
			'history_id' => $history_id,
			'component' => 'invalid_component',
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_regenerate_component();
		} catch (WPAjaxDieContinueException $e) {
			// Expected exception from wp_send_json_error
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);
		
		$this->assertFalse($response['success']);
		$this->assertStringContainsString('Invalid component', $response['data']['message']);
	}
	
	/**
	 * Test save_post_components requires edit permission
	 */
	public function test_save_post_components_requires_permission() {
		// Switch to a user without edit permission
		wp_set_current_user($this->factory->user->create(array('role' => 'subscriber')));
		
		$post_id = $this->factory->post->create();
		
		$_POST = array(
			'action' => 'aips_save_post_components',
			'post_id' => $post_id,
			'components' => array('title' => 'New Title'),
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_save_post_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected exception from wp_send_json_error
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);
		
		$this->assertFalse($response['success']);
		$this->assertStringContainsString('Permission denied', $response['data']['message']);
	}
	
	/**
	 * Test save_post_components updates post correctly
	 */
	public function test_save_post_components_updates_post() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Old Title',
			'post_excerpt' => 'Old excerpt',
			'post_content' => 'Old content',
		));

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'     => false,
			'post_excerpt'   => false,
			'featured_image' => true,
			'post_content'   => false,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, 'true');
		
		$_POST = array(
			'action' => 'aips_save_post_components',
			'post_id' => $post_id,
			'components' => array(
				'title' => 'Updated AI Edit Title',
				'excerpt' => 'New excerpt',
				'content' => 'New content',
				'slug' => 'brand-new-slug',
			),
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		$hook_components = array();
		$hook_callback = function($updated_post_id, $updated_components, $sanitized_components) use (&$hook_components, $post_id) {
			$this->assertSame($post_id, $updated_post_id);
			$this->assertContains('slug', $updated_components);
			$hook_components = $sanitized_components;
		};
		add_action('aips_post_components_updated', $hook_callback, 10, 3);
		
		ob_start();
		try {
			$this->controller->ajax_save_post_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected exception from wp_send_json_success
		}
		$output = ob_get_clean();
		remove_action('aips_post_components_updated', $hook_callback, 10);
		$response = json_decode($output, true);
		
		$this->assertTrue($response['success']);
		
		// Verify post was updated
		$updated_post = get_post($post_id);
		$this->assertEquals('Updated AI Edit Title', $updated_post->post_title);
		$this->assertEquals('New excerpt', $updated_post->post_excerpt);
		$this->assertEquals('New content', $updated_post->post_content);
		$this->assertEquals('brand-new-slug', $updated_post->post_name);
		$this->assertSame('brand-new-slug', $hook_components['slug']);
		$this->assertSame('false', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
		$this->assertSame('true', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, true));

		$statuses = json_decode((string) get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true), true);
		$this->assertIsArray($statuses);
		$this->assertTrue($statuses['post_title']);
		$this->assertTrue($statuses['post_excerpt']);
		$this->assertTrue($statuses['post_content']);
		$this->assertTrue($statuses['featured_image']);
		$this->assertTrue($statuses['post_slug']);
	}
	
	/**
	 * Test save_post_components sanitizes input
	 */
	public function test_save_post_components_sanitizes_input() {
		$post_id = $this->factory->post->create();
		
		$_POST = array(
			'action' => 'aips_save_post_components',
			'post_id' => $post_id,
			'components' => array(
				'title' => '<script>alert("xss")</script>Safe Title',
				'excerpt' => '<script>alert("xss")</script>Safe excerpt',
				'content' => '<p>Safe content</p><script>alert("xss")</script>',
				'slug' => '<script>alert("xss")</script>Safe Slug!',
			),
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();
		
		ob_start();
		try {
			$this->controller->ajax_save_post_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected exception from wp_send_json_success
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);
		
		$this->assertTrue($response['success']);
		
		// Verify malicious content was removed
		$updated_post = get_post($post_id);
		$this->assertStringNotContainsString('<script>', $updated_post->post_title);
		$this->assertStringNotContainsString('<script>', $updated_post->post_excerpt);
		
		// Content should allow safe HTML
		$this->assertStringContainsString('<p>Safe content</p>', $updated_post->post_content);
		$this->assertStringNotContainsString('<script>', $updated_post->post_content);
		$this->assertEquals('safe-slug', $updated_post->post_name);
	}

	/**
	 * Test save_post_components preserves backslashes in title, excerpt, and content
	 */
	public function test_save_post_components_preserves_backslashes() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Initial Title',
			'post_excerpt' => 'Initial excerpt',
			'post_content' => 'Initial content',
		));

		$backslash_title = 'Title with \\path\\to\\file and LaTeX \\alpha';
		$backslash_excerpt = 'Excerpt with C:\\Windows\\System32 and \\n newline symbol';
		$backslash_content = '<p>Formula $\\frac{a}{b}$ and directory C:\\xampp\\htdocs and \\\\escaped</p>';

		// In WordPress runtime, $_POST is magic-quoted (slashed) by wp_magic_quotes().
		// We simulate the real POST payload by passing wp_slash().
		$_POST = array(
			'action' => 'aips_save_post_components',
			'post_id' => $post_id,
			'components' => wp_slash(array(
				'title' => $backslash_title,
				'excerpt' => $backslash_excerpt,
				'content' => $backslash_content,
			)),
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		$hook_called = false;
		$captured_sanitized = array();
		add_action('aips_post_components_updated', function($id, $components, $sanitized) use (&$hook_called, &$captured_sanitized) {
			$hook_called = true;
			$captured_sanitized = $sanitized;
		}, 10, 3);

		ob_start();
		try {
			$this->controller->ajax_save_post_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected exception from wp_send_json_success
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);

		$updated_post = get_post($post_id);
		$this->assertEquals($backslash_title, $updated_post->post_title);
		$this->assertEquals($backslash_excerpt, $updated_post->post_excerpt);
		$this->assertEquals($backslash_content, $updated_post->post_content);

		$this->assertTrue($hook_called);
		$this->assertEquals($backslash_title, $captured_sanitized['title']);
		$this->assertEquals($backslash_excerpt, $captured_sanitized['excerpt']);
		$this->assertEquals($backslash_content, $captured_sanitized['content']);
	}

	/**
	 * Test save_post_components preserves backslashes across repeated saves
	 */
	public function test_save_post_components_preserves_backslashes_across_multiple_saves() {
		$post_id = $this->factory->post->create();

		$backslash_title = 'Regex \\d+\\.\\w+';
		$backslash_excerpt = 'Path C:\\Projects\\AI';
		$backslash_content = '<p>JSON snippet: {\\"key\\": \\"value\\"} and LaTeX: \\sum_{i=1}^n</p>';

		for ($i = 0; $i < 3; $i++) {
			$_POST = array(
				'action' => 'aips_save_post_components',
				'post_id' => $post_id,
				'components' => wp_slash(array(
					'title' => $backslash_title,
					'excerpt' => $backslash_excerpt,
					'content' => $backslash_content,
				)),
				'nonce' => wp_create_nonce('aips_ajax_nonce'),
			);
			$this->sync_request_from_post();

			ob_start();
			try {
				$this->controller->ajax_save_post_components();
			} catch (WPAjaxDieContinueException $e) {
				// Expected
			}
			$output = ob_get_clean();
			$response = json_decode($output, true);
			$this->assertTrue($response['success']);

			$saved = get_post($post_id);
			$this->assertEquals($backslash_title, $saved->post_title);
			$this->assertEquals($backslash_excerpt, $saved->post_excerpt);
			$this->assertEquals($backslash_content, $saved->post_content);
		}
	}

	/**
	 * Test restore_component_revision preserves backslashes
	 */
	public function test_restore_component_revision_preserves_backslashes() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Original Title',
			'post_content' => 'Original content',
		));

		$backslash_content = '<p>Math: $\\sqrt{x^2 + y^2}$ and path C:\\Windows</p>';

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status' => 'completed',
		));

		$revision_id = $this->history_repository->add_log_entry(
			$history_id,
			array(
				'log_subtype' => 'ai_response',
				'message' => 'Content Snapshot',
				'output' => array(
					'value' => $backslash_content,
				),
				'context' => array(
					'component' => 'content',
					'post_id' => $post_id,
				),
			),
			AIPS_History_Type::AI_RESPONSE
		);

		$_POST = array(
			'action' => 'aips_restore_component_revision',
			'post_id' => $post_id,
			'component' => 'content',
			'revision_id' => $revision_id,
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_restore_component_revision();
		} catch (WPAjaxDieContinueException $e) {
			// Expected exception from wp_send_json_success
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);

		$updated_post = get_post($post_id);
		$this->assertEquals($backslash_content, $updated_post->post_content);
	}

	/**
	 * Test get_component_revisions supports legacy component_type payload.
	 */
	public function test_get_component_revisions_accepts_component_type() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Revision Target',
		));

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status' => 'completed',
		));

		$this->history_repository->add_log_entry(
			$history_id,
			array(
				'log_subtype' => 'ai_response',
				'message' => 'Snapshot',
				'output' => array('value' => 'Previous Title'),
				'context' => array(
					'component' => 'title',
					'post_id' => $post_id,
				),
			),
			AIPS_History_Type::AI_RESPONSE
		);

		$_POST = array(
			'action' => 'aips_get_component_revisions',
			'post_id' => $post_id,
			'component_type' => 'title',
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_get_component_revisions();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertGreaterThanOrEqual(1, $response['data']['total']);
		$this->assertEquals('Previous Title', $response['data']['revisions'][0]['value']);
	}

	/**
	 * Test restore_component_revision supports legacy component_type payload.
	 */
	public function test_restore_component_revision_accepts_component_type() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Revision Restore Target',
		));

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status' => 'completed',
		));

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'     => false,
			'post_excerpt'   => true,
			'featured_image' => true,
			'post_content'   => true,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, 'true');

		$revision_id = $this->history_repository->add_log_entry(
			$history_id,
			array(
				'log_subtype' => 'ai_response',
				'message' => 'Title Snapshot',
				'output' => array(
					'value' => 'Restored Title',
				),
				'context' => array(
					'component' => 'title',
					'post_id' => $post_id,
				),
			),
			AIPS_History_Type::AI_RESPONSE
		);

		$_POST = array(
			'action' => 'aips_restore_component_revision',
			'post_id' => $post_id,
			'component_type' => 'title',
			'revision_id' => $revision_id,
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_restore_component_revision();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertEquals('title', $response['data']['component']);
		$this->assertEquals('Restored Title', $response['data']['value']);
		$this->assertEquals('Restored Title', get_post($post_id)->post_title);
		$this->assertSame('false', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
		$this->assertSame('true', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, true));

		$statuses = json_decode((string) get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true), true);
		$this->assertIsArray($statuses);
		$this->assertTrue($statuses['post_title']);
	}

	/**
	 * Invalid featured-image revision payloads should be rejected instead of
	 * silently falling back to a no-op restore.
	 */
	public function test_restore_component_revision_rejects_invalid_featured_image_payload() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Featured Image Restore Target',
		));

		$current_attachment_id = $this->factory->post->create(array(
			'post_type'      => 'attachment',
			'post_mime_type' => 'image/jpeg',
			'post_status'    => 'inherit',
		));
		update_post_meta($post_id, '_thumbnail_id', $current_attachment_id);

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status' => 'completed',
		));

		$revision_id = $this->history_repository->add_log_entry(
			$history_id,
			array(
				'log_subtype' => 'ai_response',
				'message' => 'Image Snapshot',
				'output' => array(
					'url' => 'https://example.com/broken.jpg',
				),
				'context' => array(
					'component' => 'featured_image',
					'post_id' => $post_id,
				),
			),
			AIPS_History_Type::AI_RESPONSE
		);

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'     => true,
			'post_excerpt'   => true,
			'featured_image' => false,
			'post_content'   => true,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, 'true');

		$_POST = array(
			'action' => 'aips_restore_component_revision',
			'post_id' => $post_id,
			'component' => 'featured_image',
			'revision_id' => $revision_id,
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_restore_component_revision();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertFalse($response['success']);
		$this->assertStringContainsString('Invalid featured image revision data', $response['data']['message']);
		$this->assertSame($current_attachment_id, get_post_thumbnail_id($post_id));
		$this->assertSame('true', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
	}

	/**
	 * Test restore_component_revision snapshots a manual draft before overwrite.
	 */
	public function test_restore_component_revision_captures_manual_snapshot() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Persisted Title',
		));

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status' => 'completed',
		));

		$revision_id = $this->history_repository->add_log_entry(
			$history_id,
			array(
				'log_subtype' => 'ai_response',
				'message' => 'Original AI Title',
				'output' => array('value' => 'Original AI Title'),
				'context' => array(
					'component' => 'title',
					'post_id' => $post_id,
				),
			),
			AIPS_History_Type::AI_RESPONSE
		);

		$_POST = array(
			'action' => 'aips_restore_component_revision',
			'post_id' => $post_id,
			'component' => 'title',
			'revision_id' => $revision_id,
			'current_value' => 'Manual Draft Title',
			'current_source' => 'manual_edit',
			'current_reason' => 'pre_restore_manual',
			'nonce' => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_restore_component_revision();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		ob_end_clean();

		$revisions = $this->history_repository->get_component_revisions($post_id, 'title', 10);

		$this->assertNotEmpty($revisions);
		$manual_snapshot = null;
		foreach ( $revisions as $revision ) {
			if ( 'manual_edit' === $revision['source'] && 'pre_restore_manual' === $revision['reason'] ) {
				$manual_snapshot = $revision;
				break;
			}
		}

		$this->assertNotNull( $manual_snapshot );
		$this->assertEquals( 'Manual Draft Title', $manual_snapshot['value'] );
	}

	// -----------------------------------------------------------------------
	// Delegation tests: constructor injection boundary
	// -----------------------------------------------------------------------

	/**
	 * Constructor accepts an injected AIPS_Component_Regeneration_Service so
	 * the real service is never instantiated in tests that mock it.
	 */
	public function test_constructor_accepts_injected_service() {
		$mock_service = $this->getMockBuilder( 'AIPS_Component_Regeneration_Service' )
			->disableOriginalConstructor()
			->getMock();

		$controller = new AIPS_AI_Edit_Controller( $mock_service );

		$this->assertInstanceOf( 'AIPS_AI_Edit_Controller', $controller );
	}

	/**
	 * Constructor accepts an injected AIPS_History_Repository so the real
	 * repository is never instantiated in tests that mock it.
	 */
	public function test_constructor_accepts_injected_history_repository() {
		$mock_history_repo = $this->getMockBuilder( 'AIPS_History_Repository' )
			->disableOriginalConstructor()
			->getMock();

		$controller = new AIPS_AI_Edit_Controller( null, $mock_history_repo );

		$this->assertInstanceOf( 'AIPS_AI_Edit_Controller', $controller );
	}

	/**
	 * Both dependencies can be injected simultaneously; controller remains
	 * functional after construction with fully mocked collaborators.
	 */
	public function test_constructor_accepts_both_injected_dependencies() {
		$mock_service = $this->getMockBuilder( 'AIPS_Component_Regeneration_Service' )
			->disableOriginalConstructor()
			->getMock();

		$mock_history_repo = $this->getMockBuilder( 'AIPS_History_Repository' )
			->disableOriginalConstructor()
			->getMock();

		$controller = new AIPS_AI_Edit_Controller( $mock_service, $mock_history_repo );

		$this->assertInstanceOf( 'AIPS_AI_Edit_Controller', $controller );
	}

	/**
	 * Test that a WP_Error from get_generation_context in ajax_get_post_components
	 * returns a generic message to the client, not the internal error details.
	 */
	public function test_get_post_components_wp_error_returns_generic_message() {
		$mock_service = $this->getMockBuilder( 'AIPS_Component_Regeneration_Service' )
			->disableOriginalConstructor()
			->getMock();

		$wp_error = new WP_Error( 'db_query_failed', 'Internal DB error details that must not leak' );
		$mock_service->method( 'get_generation_context' )
			->willReturn( $wp_error );

		$post_id = $this->factory->post->create();
		$nonce   = wp_create_nonce( 'aips_ajax_nonce' );

		$_POST    = array(
			'action'     => 'aips_get_post_components',
			'post_id'    => $post_id,
			'history_id' => 1,
			'nonce'      => $nonce,
		);
		$_REQUEST = $_POST;

		$controller = new AIPS_AI_Edit_Controller( $mock_service );

		ob_start();
		try {
			$controller->ajax_get_post_components();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode( $output, true );

		$this->assertFalse( $response['success'] );
		$this->assertStringNotContainsString( 'Internal DB error details', $response['data']['message'] );
		$this->assertStringContainsString( 'Failed to retrieve generation context', $response['data']['message'] );
	}

	/**
	 * Test that a WP_Error from get_generation_context in ajax_regenerate_component
	 * returns a generic message to the client, not the internal error details.
	 */
	public function test_regenerate_component_wp_error_returns_generic_message() {
		$mock_service = $this->getMockBuilder( 'AIPS_Component_Regeneration_Service' )
			->disableOriginalConstructor()
			->getMock();

		$wp_error = new WP_Error( 'db_query_failed', 'Internal DB error details that must not leak' );
		$mock_service->method( 'get_generation_context' )
			->willReturn( $wp_error );

		$post_id = $this->factory->post->create();
		$nonce   = wp_create_nonce( 'aips_ajax_nonce' );

		$_POST    = array(
			'action'     => 'aips_regenerate_component',
			'post_id'    => $post_id,
			'history_id' => 1,
			'component'  => 'title',
			'nonce'      => $nonce,
		);
		$_REQUEST = $_POST;

		$controller = new AIPS_AI_Edit_Controller( $mock_service );

		ob_start();
		try {
			$controller->ajax_regenerate_component();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode( $output, true );

		$this->assertFalse( $response['success'] );
		$this->assertStringNotContainsString( 'Internal DB error details', $response['data']['message'] );
		$this->assertStringContainsString( 'Failed to retrieve generation context', $response['data']['message'] );
	}

	/**
	 * Test that ajax_regenerate_component captures the original persisted post component
	 * as a revision snapshot before generating a new draft, even without manual_edit.
	 */
	public function test_regenerate_component_captures_persisted_snapshot_before_generation() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Original Post Title',
			'post_excerpt' => 'Storing JWTs in localStorage or relying on SameSite=None...',
			'post_content' => 'Original Content Body',
		));

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status'  => 'completed',
		));

		$mock_service = $this->getMockBuilder('AIPS_Component_Regeneration_Service')
			->disableOriginalConstructor()
			->onlyMethods(array('get_generation_context', 'regenerate_excerpt', 'capture_component_revision'))
			->getMock();

		$mock_service->method('get_generation_context')->willReturn(array(
			'post_id'            => $post_id,
			'history_id'         => $history_id,
			'generation_context' => $this->createMock('AIPS_Generation_Context'),
		));

		$mock_service->method('regenerate_excerpt')->willReturn('Decoupled single-page applications...');

		$captured_value = null;
		$captured_source = null;
		$mock_service->method('capture_component_revision')->willReturnCallback(function ($p_id, $h_id, $comp, $val, $source, $reason) use (&$captured_value, &$captured_source) {
			$captured_value = $val;
			$captured_source = $source;
			return true;
		});

		$controller = new AIPS_AI_Edit_Controller($mock_service, $this->history_repository);

		$_POST = array(
			'action'         => 'aips_regenerate_component',
			'post_id'        => $post_id,
			'history_id'     => $history_id,
			'component'      => 'excerpt',
			'current_value'  => 'Storing JWTs in localStorage or relying on SameSite=None...',
			'current_source' => 'persisted',
			'current_reason' => 'pre_regenerate_current',
			'nonce'          => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$controller->ajax_regenerate_component();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertEquals('Decoupled single-page applications...', $response['data']['new_value']);
		$this->assertEquals('Storing JWTs in localStorage or relying on SameSite=None...', $captured_value);
		$this->assertEquals('persisted', $captured_source);
	}

	/**
	 * Test that ajax_regenerate_component falls back to reading the post's current value
	 * from the database when current_value is not passed in the request.
	 */
	public function test_regenerate_component_falls_back_to_post_value_when_current_value_omitted() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Fallback Title Test',
			'post_excerpt' => 'Database Persisted Excerpt',
		));

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status'  => 'completed',
		));

		$mock_service = $this->getMockBuilder('AIPS_Component_Regeneration_Service')
			->disableOriginalConstructor()
			->onlyMethods(array('get_generation_context', 'regenerate_excerpt', 'capture_component_revision'))
			->getMock();

		$mock_service->method('get_generation_context')->willReturn(array(
			'post_id'            => $post_id,
			'history_id'         => $history_id,
			'generation_context' => $this->createMock('AIPS_Generation_Context'),
		));

		$mock_service->method('regenerate_excerpt')->willReturn('New AI Excerpt');

		$captured_value = null;
		$mock_service->method('capture_component_revision')->willReturnCallback(function ($p_id, $h_id, $comp, $val, $source, $reason) use (&$captured_value) {
			$captured_value = $val;
			return true;
		});

		$controller = new AIPS_AI_Edit_Controller($mock_service, $this->history_repository);

		$_POST = array(
			'action'     => 'aips_regenerate_component',
			'post_id'    => $post_id,
			'history_id' => $history_id,
			'component'  => 'excerpt',
			'nonce'      => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$controller->ajax_regenerate_component();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertEquals('Database Persisted Excerpt', $captured_value);
	}

	/**
	 * Test that ajax_regenerate_component skips capturing a snapshot if the identical
	 * value is already present in recent revisions (deduplication).
	 */
	public function test_regenerate_component_deduplicates_identical_snapshots() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Deduplication Test',
			'post_excerpt' => 'Existing Excerpt Value',
		));

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status'  => 'completed',
		));

		// Pre-populate revision with the same excerpt value
		$this->history_repository->add_log_entry(
			$history_id,
			array(
				'log_subtype' => 'ai_response',
				'message'     => 'Snapshot',
				'output'      => array('value' => 'Existing Excerpt Value'),
				'context'     => array(
					'component' => 'excerpt',
					'post_id'   => $post_id,
				),
			),
			AIPS_History_Type::AI_RESPONSE
		);

		$mock_service = $this->getMockBuilder('AIPS_Component_Regeneration_Service')
			->disableOriginalConstructor()
			->onlyMethods(array('get_generation_context', 'regenerate_excerpt', 'capture_component_revision'))
			->getMock();

		$mock_service->method('get_generation_context')->willReturn(array(
			'post_id'            => $post_id,
			'history_id'         => $history_id,
			'generation_context' => $this->createMock('AIPS_Generation_Context'),
		));

		$mock_service->method('regenerate_excerpt')->willReturn('Freshly Generated Excerpt');

		// capture_component_revision should NEVER be called because the value is already in revisions
		$mock_service->expects($this->never())->method('capture_component_revision');

		$controller = new AIPS_AI_Edit_Controller($mock_service, $this->history_repository);

		$_POST = array(
			'action'         => 'aips_regenerate_component',
			'post_id'        => $post_id,
			'history_id'     => $history_id,
			'component'      => 'excerpt',
			'current_value'  => 'Existing Excerpt Value',
			'current_source' => 'persisted',
			'nonce'          => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$controller->ajax_regenerate_component();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertEquals('Freshly Generated Excerpt', $response['data']['new_value']);
	}

	/**
	 * Test that ajax_regenerate_all_components captures persisted baseline values
	 * for all components before regeneration.
	 */
	public function test_regenerate_all_components_captures_persisted_snapshots() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'All Components Original Title',
			'post_excerpt' => 'All Components Original Excerpt',
			'post_content' => 'All Components Original Content',
		));

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status'  => 'completed',
		));

		$mock_service = $this->getMockBuilder('AIPS_Component_Regeneration_Service')
			->disableOriginalConstructor()
			->onlyMethods(array('get_generation_context', 'regenerate_all_components', 'capture_component_revision'))
			->getMock();

		$mock_service->method('get_generation_context')->willReturn(array(
			'post_id'            => $post_id,
			'history_id'         => $history_id,
			'generation_context' => $this->createMock('AIPS_Generation_Context'),
		));

		$captured_components = array();
		$mock_service->method('capture_component_revision')->willReturnCallback(function ($p_id, $h_id, $comp, $val, $source, $reason) use (&$captured_components) {
			$captured_components[$comp] = $val;
			return true;
		});

		$mock_service->method('regenerate_all_components')->willReturn(array(
			'regenerated' => array(
				'title'   => 'Regenerated Title',
				'excerpt' => 'Regenerated Excerpt',
				'content' => 'Regenerated Content',
			),
			'skipped'     => array(),
			'errors'      => array(),
		));

		$controller = new AIPS_AI_Edit_Controller($mock_service, $this->history_repository);

		$_POST = array(
			'action'     => 'aips_regenerate_all_components',
			'post_id'    => $post_id,
			'history_id' => $history_id,
			'nonce'      => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$controller->ajax_regenerate_all_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertArrayHasKey('title', $captured_components);
		$this->assertEquals('All Components Original Title', $captured_components['title']);
		$this->assertArrayHasKey('excerpt', $captured_components);
		$this->assertEquals('All Components Original Excerpt', $captured_components['excerpt']);
		$this->assertArrayHasKey('content', $captured_components);
		$this->assertEquals('All Components Original Content', $captured_components['content']);
	}

	/**
	 * Test ajax_save_post_components records timeline activity events in history container.
	 */
	public function test_ajax_save_post_components_records_timeline_activity_events() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Before Title',
			'post_excerpt' => 'Before Excerpt',
		));

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status'  => 'completed',
		));

		$_POST = array(
			'action'     => 'aips_save_post_components',
			'post_id'    => $post_id,
			'nonce'      => wp_create_nonce('aips_ajax_nonce'),
			'components' => array(
				'title'   => 'Regenerated Title Via AI Edit',
				'excerpt' => 'Regenerated Excerpt Via AI Edit',
			),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_save_post_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);

		// Verify timeline activity events are recorded in history log
		$logs = $this->history_repository->get_logs_by_history_id($history_id);
		$this->assertNotEmpty($logs);

		$timeline_messages = array();
		foreach ($logs as $log) {
			if ((int) $log->history_type_id === AIPS_History_Type::ACTIVITY) {
				$details = json_decode($log->details, true);
				if (isset($details['message'])) {
					$timeline_messages[] = $details['message'];
				}
			}
		}

		$this->assertContains('Post Title regenerated via AI Edit', $timeline_messages);
		$this->assertContains('Post Excerpt regenerated via AI Edit', $timeline_messages);
	}

	/**
	 * Saving an accepted post image updates that figure's row and records the timeline label.
	 */
	public function test_save_post_images_resyncs_targeted_figure_and_records_timeline() {
		$post_id = $this->factory->post->create(array(
			'post_content' => '<p>Original</p>',
		));
		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status'  => 'completed',
		));

		$old_attachment = $this->make_image_attachment($post_id, 'old.jpg');
		$kept_attachment = $this->make_image_attachment($post_id, 'kept.jpg');
		$new_attachment = $this->make_image_attachment($post_id, 'new.jpg');

		$repo = new AIPS_Post_Images_Generated_Repository();
		$first_id = $repo->create(array(
			'post_id'       => $post_id,
			'history_id'    => $history_id,
			'image_index'   => 1,
			'attachment_id' => $old_attachment,
			'image_url'     => 'http://example.com/old.jpg',
			'status'        => 'completed',
		));
		$second_id = $repo->create(array(
			'post_id'       => $post_id,
			'history_id'    => $history_id,
			'image_index'   => 2,
			'attachment_id' => $kept_attachment,
			'image_url'     => 'http://example.com/kept.jpg',
			'status'        => 'completed',
		));

		$content = sprintf(
			'<p>Keep</p><figure class="wp-block-image" data-aips-image-id="%1$d"><img src="http://example.com/new.jpg" alt="" class="wp-image-%2$d"/></figure><figure class="wp-block-image" data-aips-image-id="%3$d"><img src="http://example.com/kept.jpg" alt="" class="wp-image-%4$d"/></figure>',
			$first_id,
			$new_attachment,
			$second_id,
			$kept_attachment
		);

		$_POST = array(
			'action'     => 'aips_save_post_components',
			'post_id'    => $post_id,
			'nonce'      => wp_create_nonce('aips_ajax_nonce'),
			'components' => array(
				'content'                 => $content,
				'post_images_regenerated' => 'true',
			),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_save_post_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertContains('post_images', $response['data']['updated_components']);

		$first = $repo->get_by_id($first_id);
		$second = $repo->get_by_id($second_id);
		$this->assertSame($new_attachment, (int) $first->attachment_id);
		$this->assertSame($kept_attachment, (int) $second->attachment_id);

		$logs = $this->history_repository->get_logs_by_history_id($history_id);
		$timeline_messages = array();
		foreach ($logs as $log) {
			if ((int) $log->history_type_id === AIPS_History_Type::ACTIVITY) {
				$details = json_decode($log->details, true);
				if (isset($details['message'])) {
					$timeline_messages[] = $details['message'];
				}
			}
		}
		$this->assertContains('Post Images regenerated via AI Edit', $timeline_messages);
	}

	/**
	 * Restoring image 2 rewrites that figure and leaves image 1 in the returned content.
	 */
	public function test_restore_post_image_revision_targets_one_figure() {
		$post_id = $this->factory->post->create();
		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status'  => 'completed',
		));

		$first_attachment = $this->make_image_attachment($post_id, 'first.jpg');
		$second_attachment = $this->make_image_attachment($post_id, 'second.jpg');
		$restored_attachment = $this->make_image_attachment($post_id, 'restored.jpg');

		$repo = new AIPS_Post_Images_Generated_Repository();
		$first_id = $repo->create(array(
			'post_id'       => $post_id,
			'history_id'    => $history_id,
			'image_index'   => 1,
			'attachment_id' => $first_attachment,
			'status'        => 'completed',
		));
		$second_id = $repo->create(array(
			'post_id'       => $post_id,
			'history_id'    => $history_id,
			'image_index'   => 2,
			'attachment_id' => $second_attachment,
			'status'        => 'completed',
		));

		$original = sprintf(
			'<p>Body</p><figure class="wp-block-image" data-aips-image-id="%1$d"><img src="http://example.com/first.jpg" alt="" class="wp-image-%2$d"/></figure><figure class="wp-block-image" data-aips-image-id="%3$d"><img src="http://example.com/second.jpg" alt="" class="wp-image-%4$d"/></figure>',
			$first_id,
			$first_attachment,
			$second_id,
			$second_attachment
		);
		wp_update_post(array(
			'ID'           => $post_id,
			'post_content' => $original,
		));

		$revision_id = $this->history_repository->add_log_entry(
			$history_id,
			array(
				'log_subtype' => 'ai_response',
				'message'     => 'Post image revision',
				'output'      => array(
					'attachment_id' => $restored_attachment,
					'url'           => wp_get_attachment_url($restored_attachment),
				),
				'context'     => array(
					'component' => 'post_image_' . $second_id,
					'post_id'   => $post_id,
				),
			),
			AIPS_History_Type::AI_RESPONSE
		);

		$_POST = array(
			'action'          => 'aips_restore_component_revision',
			'post_id'         => $post_id,
			'history_id'      => $history_id,
			'component'       => 'post_image_' . $second_id,
			'revision_id'     => $revision_id,
			'current_content' => $original,
			'nonce'           => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_restore_component_revision();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertStringContainsString('wp-image-' . $first_attachment, $response['data']['value']['content']);
		$this->assertStringContainsString('wp-image-' . $restored_attachment, $response['data']['value']['content']);
		$this->assertStringNotContainsString('wp-image-' . $second_attachment, $response['data']['value']['content']);
		$this->assertStringContainsString('data-aips-image-id="' . $second_id . '"', $response['data']['value']['markup']);
		$this->assertSame($original, get_post_field('post_content', $post_id));

		$logs = $this->history_repository->get_logs_by_history_id($history_id);
		$found = false;
		foreach ($logs as $log) {
			if ((int) $log->history_type_id === AIPS_History_Type::ACTIVITY) {
				$details = json_decode($log->details, true);
				if (isset($details['message']) && 'Post Images regenerated via AI Edit' === $details['message']) {
					$found = true;
				}
			}
		}
		$this->assertTrue($found);
	}

	/**
	 * Create an image attachment the post-image sync and restore paths will accept.
	 *
	 * @param int    $post_id Parent post ID.
	 * @param string $file    Relative file name.
	 * @return int
	 */
	private function make_image_attachment($post_id, $file) {
		$attachment_id = wp_insert_attachment(array(
			'post_mime_type' => 'image/jpeg',
			'post_title'     => $file,
			'post_status'    => 'inherit',
			'post_parent'    => $post_id,
		), $file, $post_id);
		update_post_meta($attachment_id, '_wp_attached_file', $file);

		return (int) $attachment_id;
	}

	/**
	 * Test ajax_restore_component_revision records timeline activity event.
	 */
	public function test_ajax_restore_component_revision_records_timeline_activity_event() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Current Title',
		));

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status'  => 'completed',
		));

		$revision_id = $this->history_repository->add_log_entry(
			$history_id,
			array(
				'log_subtype' => 'ai_response',
				'message'     => 'Title Revision Snapshot',
				'output'      => array('value' => 'Restored Title Value'),
				'context'     => array('component' => 'title', 'post_id' => $post_id),
			),
			AIPS_History_Type::AI_RESPONSE
		);

		$_POST = array(
			'action'      => 'aips_restore_component_revision',
			'post_id'     => $post_id,
			'component'   => 'title',
			'revision_id' => $revision_id,
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_restore_component_revision();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);

		// Verify timeline activity log
		$logs = $this->history_repository->get_logs_by_history_id($history_id);
		$found = false;
		foreach ($logs as $log) {
			if ((int) $log->history_type_id === AIPS_History_Type::ACTIVITY) {
				$details = json_decode($log->details, true);
				if (isset($details['message']) && strpos($details['message'], 'Post Title regenerated via AI Edit') !== false) {
					$found = true;
					break;
				}
			}
		}
		$this->assertTrue($found, 'Timeline activity log for restored revision was not found.');
	}

	/**
	 * Test that ajax_regenerate_component handles directives and sticky model overrides.
	 */
	public function test_regenerate_component_handles_directives_and_sticky_model_overrides() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Original Test Title',
			'post_content' => 'Original test content',
		));

		$history_id = $this->history_repository->create(array(
			'post_id'         => $post_id,
			'title'           => 'Original Test Title',
			'creation_method' => 'manual',
		));

		$service_mock = $this->createMock(AIPS_Component_Regeneration_Service::class);
		$service_mock->method('get_generation_context')->willReturn(array(
			'context_type'       => 'template',
			'context_name'       => 'Test Template',
			'post_id'            => $post_id,
			'generation_context' => $this->createMock(AIPS_Generation_Context::class),
		));
		$service_mock->method('capture_component_revision')->willReturn(true);
		// Override persistence lives in the service; run the real implementation.
		$real_service = new AIPS_Component_Regeneration_Service();
		$service_mock->method('resolve_and_persist_component_overrides')
			->willReturnCallback(function (...$args) use ($real_service) {
				return $real_service->resolve_and_persist_component_overrides(...$args);
			});
		$service_mock->expects($this->once())
			->method('regenerate_component')
			->with('title', $this->callback(function ($context) {
				return isset($context['custom_directive'])
					&& $context['custom_directive'] === 'Make it punchier and shorter'
					&& isset($context['directive_preset'])
					&& $context['directive_preset'] === 'punchy'
					&& isset($context['model_override'])
					&& $context['model_override'] === 'gpt-4o'
					&& isset($context['temperature_override'])
					&& $context['temperature_override'] === 0.35
					&& !empty($context['downstream_cascaded']);
			}))
			->willReturn('Regenerated Punchy Title');

		$controller = new AIPS_AI_Edit_Controller($service_mock, $this->history_repository);

		$_POST = array(
			'action'               => 'aips_regenerate_component',
			'post_id'              => $post_id,
			'history_id'           => $history_id,
			'component'            => 'title',
			'current_value'        => 'Original Test Title',
			'custom_directive'     => 'Make it punchier and shorter',
			'directive_preset'     => 'punchy',
			'model_override'       => 'gpt-4o',
			'temperature_override' => '0.35',
			'downstream_cascaded'  => 'true',
			'nonce'                => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$controller->ajax_regenerate_component();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertSame('Regenerated Punchy Title', $response['data']['new_value']);
		$this->assertSame('gpt-4o', $response['data']['model']);
		$this->assertSame(0.35, $response['data']['temperature']);

		// Verify overrides stuck in post meta
		$overrides = get_post_meta($post_id, AIPS_Post_Manager::META_AI_EDIT_OVERRIDES, true);
		$this->assertIsArray($overrides);
		$this->assertArrayHasKey('title', $overrides);
		$this->assertSame('gpt-4o', $overrides['title']['model']);
		$this->assertSame(0.35, $overrides['title']['temperature']);
	}

	/**
	 * Test that ajax_reset_component_overrides resets post meta and returns defaults.
	 */
	public function test_ajax_reset_component_overrides() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Post With Overrides',
		));

		update_post_meta($post_id, AIPS_Post_Manager::META_AI_EDIT_OVERRIDES, array(
			'title' => array(
				'model'       => 'gpt-4o',
				'temperature' => 0.2,
			),
			'excerpt' => array(
				'model'       => 'claude-3-5-sonnet-20241022',
				'temperature' => 0.8,
			),
		));

		$_POST = array(
			'action'    => 'aips_reset_component_overrides',
			'post_id'   => $post_id,
			'component' => 'title',
			'nonce'     => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_reset_component_overrides();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertArrayHasKey('default_temperature', $response['data']);

		// Verify title override was removed but excerpt remains
		$overrides = get_post_meta($post_id, AIPS_Post_Manager::META_AI_EDIT_OVERRIDES, true);
		$this->assertIsArray($overrides);
		$this->assertArrayNotHasKey('title', $overrides);
		$this->assertArrayHasKey('excerpt', $overrides);
		$this->assertSame('claude-3-5-sonnet-20241022', $overrides['excerpt']['model']);

		// Reset excerpt as well; post meta should now be deleted completely
		$_POST['component'] = 'excerpt';
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_reset_component_overrides();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$overrides_after = get_post_meta($post_id, AIPS_Post_Manager::META_AI_EDIT_OVERRIDES, true);
		$this->assertEmpty($overrides_after);
	}

	/**
	 * A bare featured-image attachment ID from the editor is a valid pre-regeneration snapshot.
	 */
	public function test_regenerate_component_captures_featured_image_id_snapshot() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Image Snapshot Post',
		));
		$attachment_id = $this->factory->post->create(array(
			'post_type'      => 'attachment',
			'post_mime_type' => 'image/jpeg',
			'post_status'    => 'inherit',
		));
		set_post_thumbnail($post_id, $attachment_id);

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status'  => 'completed',
		));

		$mock_service = $this->getMockBuilder('AIPS_Component_Regeneration_Service')
			->disableOriginalConstructor()
			->onlyMethods(array('get_generation_context', 'regenerate_featured_image', 'capture_component_revision'))
			->getMock();

		$mock_service->method('get_generation_context')->willReturn(array(
			'post_id'            => $post_id,
			'history_id'         => $history_id,
			'generation_context' => $this->createMock('AIPS_Generation_Context'),
		));
		$mock_service->method('regenerate_featured_image')->willReturn(array(
			'attachment_id' => $attachment_id,
			'url'           => 'https://example.com/new.jpg',
		));

		$captured_value = null;
		$mock_service->expects($this->once())
			->method('capture_component_revision')
			->willReturnCallback(function ($p_id, $h_id, $comp, $val, $source, $reason) use (&$captured_value) {
				$captured_value = $val;
				return true;
			});

		$controller = new AIPS_AI_Edit_Controller($mock_service, $this->history_repository);

		$_POST = array(
			'action'        => 'aips_regenerate_component',
			'post_id'       => $post_id,
			'history_id'    => $history_id,
			'component'     => 'featured_image',
			'current_value' => (string) $attachment_id,
			'nonce'         => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$controller->ajax_regenerate_component();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertIsArray($captured_value);
		$this->assertSame($attachment_id, $captured_value['attachment_id']);
	}

	/**
	 * Cascaded excerpt regeneration uses the accepted upstream title and content.
	 */
	public function test_regenerate_component_applies_upstream_context_when_cascaded() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Persisted Title',
			'post_content' => 'Persisted body.',
		));

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status'  => 'completed',
		));

		$mock_service = $this->getMockBuilder('AIPS_Component_Regeneration_Service')
			->disableOriginalConstructor()
			->onlyMethods(array('get_generation_context', 'regenerate_excerpt', 'capture_component_revision'))
			->getMock();

		$mock_service->method('get_generation_context')->willReturn(array(
			'post_id'            => $post_id,
			'history_id'         => $history_id,
			'generation_context' => $this->createMock('AIPS_Generation_Context'),
		));
		$mock_service->method('capture_component_revision')->willReturn(true);
		$mock_service->expects($this->once())
			->method('regenerate_excerpt')
			->with($this->callback(function ($context) {
				return isset($context['current_title'], $context['current_content'])
					&& 'Accepted Title' === $context['current_title']
					&& 'Accepted body.' === $context['current_content']
					&& !empty($context['downstream_cascaded']);
			}))
			->willReturn('Aligned excerpt');

		$controller = new AIPS_AI_Edit_Controller($mock_service, $this->history_repository);

		$_POST = array(
			'action'              => 'aips_regenerate_component',
			'post_id'             => $post_id,
			'history_id'          => $history_id,
			'component'           => 'excerpt',
			'current_value'       => 'Old excerpt',
			'downstream_cascaded' => 'true',
			'upstream_title'      => 'Accepted Title',
			'upstream_content'    => 'Accepted body.',
			'nonce'               => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$controller->ajax_regenerate_component();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertSame('Aligned excerpt', $response['data']['new_value']);
		$this->assertSame('Persisted Title', get_post($post_id)->post_title);
	}

	/**
	 * Featured-image saves log the attachment payload on the timeline activity event.
	 */
	public function test_ajax_save_post_components_records_featured_image_timeline_output() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Image Timeline Post',
		));
		$attachment_id = $this->factory->post->create(array(
			'post_type'      => 'attachment',
			'post_mime_type' => 'image/jpeg',
			'post_status'    => 'inherit',
		));
		update_post_meta($attachment_id, '_wp_attached_file', '2026/11/test.jpg');
		update_post_meta($attachment_id, '_wp_attachment_metadata', array(
			'width'  => 10,
			'height' => 10,
			'file'   => '2026/11/test.jpg',
			'sizes'  => array(
				'thumbnail' => array(
					'file'      => 'test-150x150.jpg',
					'width'     => 150,
					'height'    => 150,
					'mime-type' => 'image/jpeg',
				),
			),
		));

		$history_id = $this->history_repository->create(array(
			'post_id' => $post_id,
			'status'  => 'completed',
		));

		$_POST = array(
			'action'     => 'aips_save_post_components',
			'post_id'    => $post_id,
			'nonce'      => wp_create_nonce('aips_ajax_nonce'),
			'components' => array(
				'featured_image_id' => (string) $attachment_id,
			),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_save_post_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertSame($attachment_id, (int) get_post_thumbnail_id($post_id));

		$logs = $this->history_repository->get_logs_by_history_id($history_id);
		$image_output = '';
		foreach ($logs as $log) {
			if ((int) $log->history_type_id !== AIPS_History_Type::ACTIVITY) {
				continue;
			}
			$details = json_decode($log->details, true);
			if (!is_array($details) || empty($details['message'])) {
				continue;
			}
			if (false === strpos($details['message'], 'Post Featured image regenerated via AI Edit')) {
				continue;
			}
			if (isset($details['output']['value'])) {
				$image_output = (string) $details['output']['value'];
			} elseif (isset($details['output'])) {
				$image_output = is_string($details['output']) ? $details['output'] : wp_json_encode($details['output']);
			}
		}

		$this->assertNotSame('', $image_output);
		$this->assertStringContainsString((string) $attachment_id, $image_output);
	}

	public function test_save_slug_sanitizes_and_logs_on_one_generation_container() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Needs a slug',
			'post_name'  => 'needs-a-slug',
		));

		$_POST = array(
			'action'     => 'aips_save_post_components',
			'post_id'    => $post_id,
			'nonce'      => wp_create_nonce('aips_ajax_nonce'),
			'components' => array(
				'slug' => 'Hello World Slug!',
			),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_save_post_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertSame('hello-world-slug', get_post($post_id)->post_name);
		$this->assertContains('slug', $response['data']['updated_components']);

		$record = $this->history_repository->get_by_post_id($post_id);
		$this->assertNotNull($record);
		$this->assertSame('ai_edit', $record->creation_method);
		$this->assertSame(AIPS_History_Record_Kind::GENERATION, $record->record_kind);

		$logs = $this->history_repository->get_logs_by_history_id($record->id);
		$found = false;
		foreach ($logs as $log) {
			$details = json_decode($log->details, true);
			if (is_array($details) && !empty($details['message']) && false !== strpos($details['message'], 'Post Slug regenerated via AI Edit')) {
				$found = true;
			}
		}
		$this->assertTrue($found);

		$_POST['components'] = array('slug' => 'second-slug');
		$this->sync_request_from_post();
		ob_start();
		try {
			$this->controller->ajax_save_post_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		ob_end_clean();

		$again = $this->history_repository->get_by_post_id($post_id);
		$this->assertSame((int) $record->id, (int) $again->id);
		$this->assertSame('second-slug', get_post($post_id)->post_name);
	}

	public function test_restore_component_revision_restores_slug() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Restore slug',
			'post_name'  => 'current-slug',
		));
		$history_id = $this->history_repository->create(array(
			'post_id'         => $post_id,
			'creation_method' => 'ai_edit',
			'record_kind'     => AIPS_History_Record_Kind::GENERATION,
			'status'          => 'completed',
		));
		$container = AIPS_History_Container::load_existing($this->history_repository, $history_id);
		$revision_id = $container->record(
			'ai_response',
			'Captured revision snapshot for slug before regeneration',
			null,
			'restored-slug',
			array(
				'component' => 'slug',
				'post_id'   => $post_id,
				'source'    => 'ai_generated',
			)
		);

		$_POST = array(
			'action'      => 'aips_restore_component_revision',
			'post_id'     => $post_id,
			'component'   => 'slug',
			'revision_id' => $revision_id,
			'nonce'       => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_restore_component_revision();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$output = ob_get_clean();
		$response = json_decode($output, true);

		$this->assertTrue($response['success']);
		$this->assertSame('restored-slug', get_post($post_id)->post_name);
		$this->assertSame('restored-slug', $response['data']['value']);
	}

	public function test_save_preserves_gutenberg_block_comments_and_strips_scripts() {
		$post_id = $this->factory->post->create();
		$content = "<!-- wp:paragraph -->\n<p>Hello</p>\n<!-- /wp:paragraph --><script>alert(1)</script>";

		$_POST = array(
			'action'     => 'aips_save_post_components',
			'post_id'    => $post_id,
			'nonce'      => wp_create_nonce('aips_ajax_nonce'),
			'components' => array(
				'content' => $content,
			),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_save_post_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		ob_end_clean();

		$saved = get_post($post_id)->post_content;
		$this->assertStringContainsString('<!-- wp:paragraph -->', $saved);
		$this->assertStringContainsString('<!-- /wp:paragraph -->', $saved);
		$this->assertStringContainsString('<p>Hello</p>', $saved);
		$this->assertStringNotContainsString('<script>', $saved);
	}

	public function test_save_rejects_non_array_components_and_non_image_thumbnail() {
		$post_id = $this->factory->post->create(array('post_title' => 'Guarded'));

		$_POST = array(
			'action'     => 'aips_save_post_components',
			'post_id'    => $post_id,
			'nonce'      => wp_create_nonce('aips_ajax_nonce'),
			'components' => 'not-an-array',
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_save_post_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$response = json_decode(ob_get_clean(), true);
		$this->assertFalse($response['success']);

		$page_id = $this->factory->post->create(array('post_type' => 'page', 'post_title' => 'Not an image'));
		$_POST['components'] = array('featured_image_id' => (string) $page_id);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_save_post_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$response = json_decode(ob_get_clean(), true);
		$this->assertFalse($response['success']);
		$this->assertSame(0, (int) get_post_thumbnail_id($post_id));
	}

	public function test_reset_component_overrides_rejects_unknown_component() {
		$post_id = $this->factory->post->create();
		$_POST = array(
			'action'    => 'aips_reset_component_overrides',
			'post_id'   => $post_id,
			'component' => 'not_a_component',
			'nonce'     => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_reset_component_overrides();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$response = json_decode(ob_get_clean(), true);
		$this->assertFalse($response['success']);
	}

	public function test_get_editable_components_requires_nonce() {
		$_POST = array(
			'action'       => 'aips_get_editable_components',
			'strategy_key' => 'posts',
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_get_editable_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$response = json_decode(ob_get_clean(), true);

		$this->assertFalse($response['success']);
		$this->assertSame('Invalid nonce.', $response['data']['message']);
	}

	public function test_get_editable_components_requires_manage_options() {
		wp_set_current_user($this->factory->user->create(array('role' => 'subscriber')));

		$_POST = array(
			'action'       => 'aips_get_editable_components',
			'strategy_key' => 'posts',
			'nonce'        => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_get_editable_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$response = json_decode(ob_get_clean(), true);

		$this->assertFalse($response['success']);
		$this->assertSame('permission_denied', $response['data']['code']);
	}

	public function test_get_editable_components_returns_registered_components() {
		$_POST = array(
			'action'       => 'aips_get_editable_components',
			'strategy_key' => 'author_topics',
			'nonce'        => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_get_editable_components();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$response = json_decode(ob_get_clean(), true);

		$this->assertTrue($response['success']);
		$this->assertIsArray($response['data']['components']);
		$keys = wp_list_pluck($response['data']['components'], 'key');
		$this->assertContains('topic_title', $keys);
	}

	public function test_universal_ai_edit_requires_nonce() {
		$_POST = array(
			'action'        => 'aips_universal_ai_edit',
			'strategy_key'  => 'posts',
			'component_key' => 'post_title',
			'target_id'     => 1,
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_universal_ai_edit();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$response = json_decode(ob_get_clean(), true);

		$this->assertFalse($response['success']);
		$this->assertSame('Invalid nonce.', $response['data']['message']);
	}

	public function test_universal_ai_edit_requires_manage_options() {
		wp_set_current_user($this->factory->user->create(array('role' => 'subscriber')));

		$_POST = array(
			'action'        => 'aips_universal_ai_edit',
			'strategy_key'  => 'posts',
			'component_key' => 'post_title',
			'target_id'     => 1,
			'nonce'         => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_universal_ai_edit();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$response = json_decode(ob_get_clean(), true);

		$this->assertFalse($response['success']);
		$this->assertSame('permission_denied', $response['data']['code']);
	}

	public function test_universal_ai_edit_validates_required_parameters() {
		$_POST = array(
			'action'        => 'aips_universal_ai_edit',
			'strategy_key'  => 'posts',
			'component_key' => '',
			'target_id'     => 0,
			'nonce'         => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_universal_ai_edit();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$response = json_decode(ob_get_clean(), true);

		$this->assertFalse($response['success']);
		$this->assertSame('invalid_request', $response['data']['code']);
	}

	public function test_universal_ai_edit_rejects_unsupported_component() {
		$post_id = $this->factory->post->create();

		$_POST = array(
			'action'        => 'aips_universal_ai_edit',
			'strategy_key'  => 'posts',
			'component_key' => 'nonexistent_component_key',
			'target_id'     => $post_id,
			'nonce'         => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_universal_ai_edit();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$response = json_decode(ob_get_clean(), true);

		$this->assertFalse($response['success']);
		$this->assertSame('unsupported_component', $response['data']['code']);
	}

	public function test_universal_ai_edit_enforces_edit_post_capability_on_apply() {
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Original Post Title',
		));

		$filter = function ($allcaps, $caps, $args) use ($post_id) {
			if (isset($args[0]) && $args[0] === 'edit_post' && isset($args[2]) && (int) $args[2] === $post_id) {
				$allcaps['edit_post'] = false;
				$allcaps['edit_posts'] = false;
				$allcaps['edit_others_posts'] = false;
				$allcaps['edit_published_posts'] = false;
			}
			return $allcaps;
		};
		add_filter('user_has_cap', $filter, 10, 3);

		$_POST = array(
			'action'        => 'aips_universal_ai_edit',
			'strategy_key'  => 'posts',
			'component_key' => 'post_title',
			'target_id'     => $post_id,
			'directive'     => 'Make it exciting',
			'apply'         => 'true',
			'nonce'         => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_universal_ai_edit();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$response = json_decode(ob_get_clean(), true);
		remove_filter('user_has_cap', $filter, 10);

		$this->assertFalse($response['success']);
		$this->assertSame('permission_denied', $response['data']['code']);
	}

	public function test_universal_ai_edit_executes_successfully() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Original Post Title',
			'post_content' => 'Post content here.',
		));
		$this->history_repository->create(array(
			'post_id' => $post_id,
			'status'  => 'completed',
		));

		$mock_component = $this->createMock(AIPS_Generation_Component_Interface::class);
		$mock_component->method('get_key')->willReturn('post_title');
		$mock_component->method('get_strategy_key')->willReturn('posts');
		$mock_component->method('supports_ai_edit')->willReturn(true);
		$mock_component->method('apply')->willReturn(true);

		$mock_coordinator = $this->getMockBuilder(AIPS_Component_Regeneration_Coordinator::class)
			->disableOriginalConstructor()
			->getMock();

		$registry = new AIPS_Generation_Component_Registry();
		$registry->register($mock_component);

		$mock_coordinator->method('get_registry')->willReturn($registry);
		$mock_coordinator->method('regenerate')->willReturn(
			AIPS_Generation_Result::from_data(
				'Updated Post Title',
				AIPS_Generation_Result::STATUS_COMPLETED,
				array('post_title' => true),
				array(),
				0,
				0.2
			)
		);

		$container = AIPS_Container::get_instance();
		$container->singleton(AIPS_Component_Regeneration_Coordinator::class, function() use ($mock_coordinator) {
			return $mock_coordinator;
		});

		$_POST = array(
			'action'        => 'aips_universal_ai_edit',
			'strategy_key'  => 'posts',
			'component_key' => 'post_title',
			'target_id'     => $post_id,
			'directive'     => 'Make it exciting',
			'apply'         => 'true',
			'nonce'         => wp_create_nonce('aips_ajax_nonce'),
		);
		$this->sync_request_from_post();

		ob_start();
		try {
			$this->controller->ajax_universal_ai_edit();
		} catch (WPAjaxDieContinueException $e) {
			// Expected.
		}
		$response = json_decode(ob_get_clean(), true);

		$this->assertTrue($response['success']);
		$this->assertSame('Updated Post Title', $response['data']['value']);
		$this->assertTrue($response['data']['applied']);
	}
}

<?php
/**
 * Tests for {{topic}} template variable resolution and runtime fail-fast checks.
 *
 * @package AI_Post_Scheduler
 */
class Test_AIPS_Topic_Variable_Resolution extends WP_UnitTestCase {

	private function make_context(array $overrides = array(), $topic = null, $voice = null) {
		$defaults = array(
			'id'                      => 101,
			'name'                    => 'Topic Variable Test Template',
			'prompt_template'         => 'Write a comprehensive guide about {{topic}}.',
			'title_prompt'            => '',
			'slug_prompt'             => '',
			'generate_slug'           => 0,
			'image_prompt'            => '',
			'generate_featured_image' => 0,
			'featured_image_source'   => 'ai_prompt',
			'post_status'             => 'draft',
			'include_sources'         => 0,
			'affiliate_links_enabled' => 0,
		);
		$template = (object) array_merge($defaults, $overrides);
		return new AIPS_Template_Context($template, $voice, $topic, 'scheduled');
	}

	private function make_history_spy() {
		return new class() {
			public $errors = array();
			public $failures = array();
			public function with_session($context) { return $this; }
			public function get_id() { return 77; }
			public function record() {}
			public function record_error($message, $details = array(), $wp_error = null) {
				$this->errors[] = array(
					'message'  => $message,
					'details'  => $details,
					'wp_error' => $wp_error,
				);
				return 1;
			}
			public function complete_failure($message, $data = array()) {
				$this->failures[] = array(
					'message' => $message,
					'data'    => $data,
				);
				return true;
			}
			public function complete_partial() {}
			public function complete_success() {}
		};
	}

	public function test_references_variable_detects_exact_and_spaced_forms() {
		$processor = new AIPS_Template_Processor();

		$this->assertTrue($processor->references_variable('Write about {{topic}}.', 'topic'));
		$this->assertTrue($processor->references_variable('Write about {{ topic }}.', 'topic'));
		$this->assertFalse($processor->references_variable('Write about {{Topic}}.', 'topic'));
		$this->assertFalse($processor->references_variable('Write about {{date}}.', 'topic'));
		$this->assertFalse($processor->references_variable('', 'topic'));
	}

	public function test_process_resolves_non_empty_topic_and_spaced_topic() {
		$processor = new AIPS_Template_Processor();

		$this->assertSame(
			'Write a guide about WordPress Caching.',
			$processor->process('Write a guide about {{topic}}.', 'WordPress Caching')
		);
		$this->assertSame(
			'Write a guide about WordPress Caching.',
			$processor->process('Write a guide about {{ topic }}.', 'WordPress Caching')
		);
	}

	/**
	 * @dataProvider provider_unresolved_topic_cases
	 */
	public function test_execute_run_fails_fast_when_topic_referenced_but_empty(array $template_overrides, $topic, string $expected_prompt_key) {
		$context = $this->make_context($template_overrides, $topic);
		$history = $this->make_history_spy();

		$history_service = $this->createMock(AIPS_History_Service_Interface::class);
		$history_service->method('create')->willReturn($history);

		$generator = $this->getMockBuilder(AIPS_Generator::class)
			->disableOriginalConstructor()
			->onlyMethods(array(
				'set_history_container',
				'open_conversation_session',
				'run_content_stage',
				'close_conversation_session',
			))
			->getMock();

		$generator->expects($this->never())->method('open_conversation_session');
		$generator->expects($this->never())->method('run_content_stage');

		$strategy = new AIPS_Post_Generation_Strategy(
			new AIPS_Generation_Component_Registry(),
			$generator,
			$this->createMock(AIPS_Post_Manager::class),
			$history_service,
			$this->createMock(AIPS_Logger_Interface::class)
		);

		$result = $strategy->execute_run($context);

		$this->assertTrue($result->is_failure());
		$this->assertSame(77, $result->history_id);
		$this->assertInstanceOf(WP_Error::class, $strategy->get_last_error());
		$this->assertSame('aips_unresolved_topic_variable', $strategy->get_last_error()->get_error_code());
		$this->assertStringContainsString('{{topic}}', $strategy->get_last_error()->get_error_message());

		$this->assertCount(1, $history->errors);
		$this->assertCount(1, $history->failures);
		$this->assertContains($expected_prompt_key, $history->errors[0]['details']['referenced_in']);
	}

	public function provider_unresolved_topic_cases() {
		return array(
			'content prompt with null topic' => array(
				array('prompt_template' => 'Write about {{topic}}.'),
				null,
				'content',
			),
			'content prompt with whitespace topic' => array(
				array('prompt_template' => 'Write about {{ topic }}.'),
				"   \t\n ",
				'content',
			),
			'title prompt with empty topic' => array(
				array(
					'prompt_template' => 'Write a general article.',
					'title_prompt'    => 'Title for {{topic}}',
				),
				'',
				'title',
			),
			'enabled slug prompt with null topic' => array(
				array(
					'prompt_template' => 'Write a general article.',
					'generate_slug'   => 1,
					'slug_prompt'     => 'slug-for-{{topic}}',
				),
				null,
				'slug',
			),
			'enabled featured image ai_prompt with null topic' => array(
				array(
					'prompt_template'         => 'Write a general article.',
					'generate_featured_image' => 1,
					'featured_image_source'   => 'ai_prompt',
					'image_prompt'            => 'Illustration of {{topic}}',
				),
				null,
				'image',
			),
			'enabled featured image unsplash keywords with null topic' => array(
				array(
					'prompt_template'                  => 'Write a general article.',
					'generate_featured_image'          => 1,
					'featured_image_source'            => 'unsplash',
					'featured_image_unsplash_keywords' => 'minimal,{{topic}}',
				),
				null,
				'image',
			),
			'content image prompt with null topic' => array(
				array(
					'prompt_template' => 'Write a general article.',
					'post_images'     => array(
						(object) array(
							'placeholder_index' => 1,
							'source'            => 'ai_prompt',
							'image_prompt'      => 'Diagram of {{topic}}',
						),
					),
				),
				null,
				'image',
			),
			'array-shaped content image prompt with null topic' => array(
				array(
					'prompt_template' => 'Write a general article.',
					'post_images'     => array(
						array(
							'placeholder_index' => 1,
							'source'            => 'ai_prompt',
							'image_prompt'      => 'Diagram of {{topic}}',
						),
					),
				),
				null,
				'image',
			),
		);
	}

	public function test_execute_run_fails_fast_when_voice_content_instructions_reference_topic() {
		$voice = (object) array(
			'id'                   => 55,
			'content_instructions' => 'Adopt an expert tone for {{topic}}.',
		);
		$context = $this->make_context(
			array(
				'prompt_template' => 'Write a general article.',
				'voice_id'        => 55,
			),
			null,
			$voice
		);
		$history = $this->make_history_spy();

		$history_service = $this->createMock(AIPS_History_Service_Interface::class);
		$history_service->method('create')->willReturn($history);

		$generator = $this->getMockBuilder(AIPS_Generator::class)
			->disableOriginalConstructor()
			->onlyMethods(array(
				'set_history_container',
				'open_conversation_session',
				'run_content_stage',
				'close_conversation_session',
			))
			->getMock();

		$generator->expects($this->never())->method('open_conversation_session');
		$generator->expects($this->never())->method('run_content_stage');

		$strategy = new AIPS_Post_Generation_Strategy(
			new AIPS_Generation_Component_Registry(),
			$generator,
			$this->createMock(AIPS_Post_Manager::class),
			$history_service,
			$this->createMock(AIPS_Logger_Interface::class)
		);

		$result = $strategy->execute_run($context);

		$this->assertTrue($result->is_failure());
		$this->assertSame('aips_unresolved_topic_variable', $strategy->get_last_error()->get_error_code());
		$this->assertContains('content', $history->errors[0]['details']['referenced_in']);
	}

	public function test_execute_run_fails_fast_when_campaign_directives_reference_topic() {
		$inner = $this->make_context(array('prompt_template' => 'Write a general article.'), null);
		$campaign = (object) array(
			'id'                 => 12,
			'name'               => 'Campaign With Topic Directive',
			'content_goal'       => 'Focus on {{topic}}',
			'content_directives' => '',
			'silo_enabled'       => 0,
		);
		$context = new AIPS_Campaign_Context($inner, $campaign);
		$history = $this->make_history_spy();

		$history_service = $this->createMock(AIPS_History_Service_Interface::class);
		$history_service->method('create')->willReturn($history);

		$generator = $this->getMockBuilder(AIPS_Generator::class)
			->disableOriginalConstructor()
			->onlyMethods(array(
				'set_history_container',
				'open_conversation_session',
				'run_content_stage',
				'close_conversation_session',
			))
			->getMock();

		$generator->expects($this->never())->method('open_conversation_session');
		$generator->expects($this->never())->method('run_content_stage');

		$strategy = new AIPS_Post_Generation_Strategy(
			new AIPS_Generation_Component_Registry(),
			$generator,
			$this->createMock(AIPS_Post_Manager::class),
			$history_service,
			$this->createMock(AIPS_Logger_Interface::class)
		);

		$result = $strategy->execute_run($context);

		$this->assertTrue($result->is_failure());
		$this->assertSame('aips_unresolved_topic_variable', $strategy->get_last_error()->get_error_code());
		$this->assertContains('content', $history->errors[0]['details']['referenced_in']);
	}

	public function test_execute_run_proceeds_when_topic_is_provided() {
		$context = $this->make_context(array('prompt_template' => 'Write about {{topic}}.'), 'PHP 8.3');
		$history = $this->make_history_spy();

		$history_service = $this->createMock(AIPS_History_Service_Interface::class);
		$history_service->method('create')->willReturn($history);

		$generator = $this->getMockBuilder(AIPS_Generator::class)
			->disableOriginalConstructor()
			->onlyMethods(array(
				'set_history_container',
				'open_conversation_session',
				'run_content_stage',
				'close_conversation_session',
			))
			->getMock();

		$generator->expects($this->once())->method('open_conversation_session');
		$generator->expects($this->once())->method('run_content_stage')->willReturn(new WP_Error('stop_after_validation', 'Reached AI stage'));
		$generator->expects($this->once())->method('close_conversation_session');

		$strategy = new AIPS_Post_Generation_Strategy(
			new AIPS_Generation_Component_Registry(),
			$generator,
			$this->createMock(AIPS_Post_Manager::class),
			$history_service,
			$this->createMock(AIPS_Logger_Interface::class)
		);

		$strategy->execute_run($context);

		$this->assertSame('stop_after_validation', $strategy->get_last_error()->get_error_code());
		$this->assertCount(0, $history->errors);
	}

	public function test_execute_run_proceeds_without_topic_when_disabled_prompts_reference_topic() {
		$context = $this->make_context(
			array(
				'prompt_template'         => 'Write a timeless evergreen article.',
				'generate_slug'           => 0,
				'slug_prompt'             => 'slug-{{topic}}',
				'generate_featured_image' => 0,
				'image_prompt'            => 'image-{{topic}}',
			),
			null
		);
		$history = $this->make_history_spy();

		$history_service = $this->createMock(AIPS_History_Service_Interface::class);
		$history_service->method('create')->willReturn($history);

		$generator = $this->getMockBuilder(AIPS_Generator::class)
			->disableOriginalConstructor()
			->onlyMethods(array(
				'set_history_container',
				'open_conversation_session',
				'run_content_stage',
				'close_conversation_session',
			))
			->getMock();

		$generator->expects($this->once())->method('open_conversation_session');
		$generator->expects($this->once())->method('run_content_stage')->willReturn(new WP_Error('stop_after_validation', 'Reached AI stage'));
		$generator->expects($this->once())->method('close_conversation_session');

		$strategy = new AIPS_Post_Generation_Strategy(
			new AIPS_Generation_Component_Registry(),
			$generator,
			$this->createMock(AIPS_Post_Manager::class),
			$history_service,
			$this->createMock(AIPS_Logger_Interface::class)
		);

		$strategy->execute_run($context);

		$this->assertSame('stop_after_validation', $strategy->get_last_error()->get_error_code());
	}
}

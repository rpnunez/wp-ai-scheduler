<?php
/**
 * Tests for {{topic}} template variable resolution and title-first generation.
 *
 * @package AI_Post_Scheduler
 */
class Test_AIPS_Topic_Variable_Resolution extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		$this->assertNotWPError(AIPS_DB_Manager::install_tables());
	}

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

	public function provide_sources() {
		return array(
			'manual template' => array(null, false),
			'Run Now on blank schedule' => array('  ', true),
			'configured schedule' => array('Git worktrees', true),
		);
	}

	/** @dataProvider provide_sources */
	public function test_strategy_binds_the_headline_before_content($topic, $scheduled) {
		$context = $this->make_context(array('title_prompt' => 'Headline about {{subject}}'), $topic);
		if ($scheduled) {
			$context->set_trigger_context(array('schedule_id' => 999999));
		}
		$history = $this->make_history_spy();
		$service = $this->createMock(AIPS_History_Service_Interface::class);
		$service->method('create')->willReturn($history);
		$generator = $this->getMockBuilder(AIPS_Generator::class)
			->onlyMethods(array('generate_content', 'run_content_stage', 'open_conversation_session', 'close_conversation_session'))
			->getMock();
		$calls = array();
		$generator->method('generate_content')->willReturnCallback(function ($prompt, $options, $stage) use (&$calls) {
			$calls[] = $stage;
			if ('subject' === $stage) {
				return 'Git worktrees';
			}
			$this->assertStringContainsString('Headline about Git worktrees', $prompt);
			return 'Parallel work with Git';
		});
		$generator->expects($this->once())->method('run_content_stage')->willReturnCallback(function ($context) {
			$prompt = (new AIPS_Template_Processor())->process($context->get_content_prompt(), $context->get_topic());
			$this->assertStringContainsString('Parallel work with Git', $prompt);
			return new WP_Error('stop_after_title', 'Reached content');
		});
		$strategy = new AIPS_Post_Generation_Strategy(new AIPS_Generation_Component_Registry(), $generator,
			$this->createMock(AIPS_Post_Manager::class), $service, $this->createMock(AIPS_Logger_Interface::class));
		$strategy->execute_run($context);
		$this->assertSame(trim((string) $topic) ? array('title') : array('subject', 'title'), $calls);
		$this->assertSame('stop_after_title', $strategy->get_last_error()->get_error_code());
		$this->assertNull(AIPS_Subject_Run::current());
	}

	public function test_circular_title_is_rejected_before_ai() {
		$context = $this->make_context(array('title_prompt' => 'Use {{ title }}'));
		$run = new AIPS_Subject_Run();
		$this->assertSame('aips_subject_cycle', $run->prepare($context, null)->get_error_code());
	}
}

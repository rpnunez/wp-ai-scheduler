<?php
/**
 * Tests for conversational generation in AIPS_Generator.
 *
 * Covers the three configurations that must behave differently:
 * - flag off                      -> today's self-contained prompts (regression guard)
 * - flag on, provider supports it -> follow-up prompts that omit the article
 * - flag on, provider does not    -> falls back to the self-contained prompts
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

class Test_AIPS_Generator_Conversational extends WP_UnitTestCase {

	const BODY = '<p>The generated article body about widgets.</p>';

	public function test_content_only_ai_variable_is_resolved_before_content_generation() {
		$service = $this->make_service(array('{"PHPFramework1":"Laravel"}', self::BODY, 'A Title', 'An excerpt.'));
		$context = $this->make_context();
		$context->get_template()->prompt_template = 'Compare {{PHPFramework1}}. Show `{{ $title }}` as code.';
		$this->run_generation_with_context($service, $context);
		$this->assertSame('post_ai_variables', $service->calls[0]['options']['request_type']);
		$this->assertStringContainsString('Compare Laravel', $service->calls[1]['prompt']);
		$this->assertStringContainsString('`{{ $title }}`', $service->calls[1]['prompt']);
		$this->assertStringNotContainsString('PHPFramework1', $service->calls[1]['prompt']);
	}

	public function test_shared_content_and_title_variable_is_resolved_once() {
		$service = $this->make_service(array('{"PHPFramework1":"Laravel"}', self::BODY, 'A Title', 'An excerpt.'));
		$context = $this->make_context();
		$context->get_template()->prompt_template = 'Compare {{PHPFramework1}}.';
		$context->get_template()->title_prompt = 'Title for {{PHPFramework1}}.';
		$this->run_generation_with_context($service, $context);
		$this->assertCount(4, $service->calls);
		$this->assertStringContainsString('Laravel', $service->calls[1]['prompt']);
		$this->assertStringContainsString('Laravel', $service->calls[2]['prompt']);
	}

	public function tearDown(): void {
		remove_all_filters('aips_conversational_metadata_turn');
		delete_option('aips_conversational_generation');
		delete_option('aips_conversational_metadata_turn');
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	public function test_conversational_generation_records_transcript_to_history() {
		update_option('aips_conversational_generation', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		$ai_service = $this->make_service(array(self::BODY));
		$ai_service->conversation_supported = true;
		$ai_service->json_responses = array(
			array('title' => 'A Title', 'excerpt' => 'An excerpt.'),
		);

		$history      = new AIPS_Test_Conversational_History_Service();
		$post_manager = new AIPS_Test_Conversational_Post_Manager();

		$generator = new AIPS_Generator(
			null,
			$ai_service,
			null,
			null,
			null,
			$post_manager,
			$history
		);

		$generator->generate_post($this->make_context());

		$transcript_records = array_filter($history->container->records, function($r) {
			return $r['type'] === 'conversation_transcript';
		});

		$this->assertNotEmpty($transcript_records, 'conversation_transcript should be recorded in history');
		$record = reset($transcript_records);
		$this->assertSame('conversation_transcript', $record['type']);
		$this->assertArrayHasKey('transcript', $record['response']);
		// 4 turns: user prompt 1, content model 1, user metadata prompt 2, metadata model 2.
		$this->assertCount(4, $record['response']['transcript']);
	}

	public function test_conversational_generation_implies_metadata_turn_by_default() {
		update_option('aips_conversational_generation', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		$ai_service = $this->make_service(array(self::BODY));
		$ai_service->conversation_supported = true;
		$ai_service->json_responses = array(
			array('title' => 'Implied Title', 'excerpt' => 'Implied excerpt.'),
		);

		$post_manager = $this->run_generation($ai_service);

		// One text call for body, one combined JSON call for metadata.
		$this->assertCount(1, $ai_service->calls);
		$this->assertCount(1, $ai_service->json_calls);
		$this->assertSame('content', $ai_service->calls[0]['options']['request_type']);
		$this->assertSame('post_metadata', $ai_service->json_calls[0]['options']['request_type']);
		$this->assertSame(1200, $ai_service->json_calls[0]['options']['max_tokens']);
		$this->assertSame('Implied Title', $post_manager->created_post_data['title']);
		$this->assertSame('Implied excerpt.', $post_manager->created_post_data['excerpt']);
	}

	public function test_conversational_metadata_turn_can_be_disabled_via_filter() {
		update_option('aips_conversational_generation', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		add_filter('aips_conversational_metadata_turn', '__return_false');

		$ai_service = $this->make_service(array(self::BODY, 'A Title', 'An excerpt.'));
		$ai_service->conversation_supported = true;

		$post_manager = $this->run_generation($ai_service);

		remove_filter('aips_conversational_metadata_turn', '__return_false');

		$this->assertCount(3, $ai_service->calls);
		$this->assertCount(0, $ai_service->json_calls);
		$this->assertSame('A Title', $post_manager->created_post_data['title']);
		$this->assertSame('An excerpt.', $post_manager->created_post_data['excerpt']);
	}

	public function test_metadata_turn_empty_excerpt_falls_back_to_standalone_excerpt_call() {
		update_option('aips_conversational_generation', 1);
		update_option('aips_conversational_metadata_turn', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		// Body for content call, then fallback excerpt call
		$ai_service = $this->make_service(array(self::BODY, 'A Standalone Fallback Excerpt.'));
		$ai_service->conversation_supported = true;
		$ai_service->json_responses = array(
			array('title' => 'A Combined Title', 'excerpt' => ''),
		);

		$post_manager = $this->run_generation($ai_service);

		// One JSON call attempted, then 1 fallback text call for excerpt (plus 1 content call = 2 text calls).
		$this->assertCount(2, $ai_service->calls);
		$this->assertCount(1, $ai_service->json_calls);
		$this->assertSame('A Combined Title', $post_manager->created_post_data['title']);
		$this->assertSame('A Standalone Fallback Excerpt.', $post_manager->created_post_data['excerpt']);
		$this->assertTrue($post_manager->created_post_data['component_statuses']['post_title']);
		$this->assertTrue($post_manager->created_post_data['component_statuses']['post_excerpt']);
	}

	public function test_preview_uses_metadata_turn_when_enabled() {
		update_option('aips_conversational_generation', 1);
		update_option('aips_conversational_metadata_turn', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		$ai_service = $this->make_service(array(self::BODY));
		$ai_service->conversation_supported = true;
		$ai_service->json_responses = array(
			array('title' => 'Preview Title', 'excerpt' => 'Preview excerpt.', 'slug' => 'preview-slug'),
		);

		$generator = new AIPS_Generator(
			null,
			$ai_service,
			null,
			null,
			null,
			new AIPS_Test_Conversational_Post_Manager(),
			new AIPS_Test_Conversational_History_Service()
		);

		$result = $generator->generate_preview($this->make_context('preview', true));

		$this->assertCount(1, $ai_service->calls);
		$this->assertCount(1, $ai_service->json_calls);
		$this->assertSame('content_preview', $ai_service->calls[0]['options']['request_type']);
		$this->assertSame('post_metadata', $ai_service->json_calls[0]['options']['request_type']);
		$this->assertSame('Preview Title', $result['title']);
		$this->assertSame('Preview excerpt.', $result['excerpt']);
		$this->assertSame('preview-slug', $result['slug']);
	}

	public function test_flag_off_keeps_article_body_in_the_title_prompt() {
		$ai_service = $this->make_service(array(self::BODY, 'A Title', 'An excerpt.'));
		$ai_service->conversation_supported = true;

		$this->run_generation($ai_service);

		$title_call = $ai_service->calls[1];

		// Regression guard on the untouched path: the body must still be pasted in.
		$this->assertStringContainsString(self::BODY, $title_call['prompt']);
		$this->assertArrayNotHasKey('conversation', $title_call['options']);
	}

	public function test_flag_on_omits_article_body_and_sends_the_transcript() {
		update_option('aips_conversational_generation', 1);
		AIPS_Config::get_instance()->flush_option_cache();
		add_filter('aips_conversational_metadata_turn', '__return_false');

		$ai_service = $this->make_service(array(self::BODY, 'A Title', 'An excerpt.'));
		$ai_service->conversation_supported = true;

		$this->run_generation($ai_service);
		remove_filter('aips_conversational_metadata_turn', '__return_false');

		$title_call = $ai_service->calls[1];

		$this->assertStringNotContainsString(self::BODY, $title_call['prompt']);
		$this->assertInstanceOf(AIPS_AI_Conversation::class, $title_call['options']['conversation']);

		// The content prompt and the body it produced are the two recorded turns.
		$turns = $title_call['options']['conversation']->to_array();
		$this->assertCount(2, $turns);
		$this->assertSame(self::BODY, $turns[1]['text']);

		// By the excerpt turn the title exchange has been appended too.
		$excerpt_call = $ai_service->calls[2];
		$this->assertStringNotContainsString(self::BODY, $excerpt_call['prompt']);
		$this->assertSame(4, count($excerpt_call['options']['conversation']->to_array()));
	}

	public function test_flag_on_falls_back_when_provider_cannot_replay_history() {
		update_option('aips_conversational_generation', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		$ai_service = $this->make_service(array(self::BODY, 'A Title', 'An excerpt.'));
		$ai_service->conversation_supported = false;

		$this->run_generation($ai_service);

		$title_call = $ai_service->calls[1];

		$this->assertStringContainsString(self::BODY, $title_call['prompt']);
		$this->assertArrayNotHasKey('conversation', $title_call['options']);
	}

	public function test_metadata_turn_collapses_title_and_excerpt_into_one_call() {
		update_option('aips_conversational_generation', 1);
		update_option('aips_conversational_metadata_turn', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		$ai_service = $this->make_service(array(self::BODY));
		$ai_service->conversation_supported = true;
		$ai_service->json_responses = array(
			array('title' => 'A Combined Title', 'excerpt' => 'A combined excerpt.'),
		);

		$post_manager = $this->run_generation($ai_service);

		// One text call for the body, one JSON call for everything else.
		$this->assertCount(1, $ai_service->calls);
		$this->assertCount(1, $ai_service->json_calls);
		$this->assertSame('A Combined Title', $post_manager->created_post_data['title']);
		$this->assertSame('A combined excerpt.', $post_manager->created_post_data['excerpt']);
		$this->assertTrue($post_manager->created_post_data['component_statuses']['post_title']);
		$this->assertTrue($post_manager->created_post_data['component_statuses']['post_excerpt']);
	}

	public function test_metadata_turn_failure_falls_back_to_separate_calls() {
		update_option('aips_conversational_generation', 1);
		update_option('aips_conversational_metadata_turn', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		$ai_service = $this->make_service(array(self::BODY, 'A Title', 'An excerpt.'));
		$ai_service->conversation_supported = true;
		$ai_service->json_responses = array(new WP_Error('json_parse_error', 'Malformed JSON.'));

		$post_manager = $this->run_generation($ai_service);

		// Body, then the per-component title and excerpt calls.
		$this->assertCount(3, $ai_service->calls);
		$this->assertSame('A Title', $post_manager->created_post_data['title']);
		$this->assertSame('An excerpt.', $post_manager->created_post_data['excerpt']);
		$this->assertTrue($post_manager->created_post_data['component_statuses']['post_title']);
	}

	public function test_metadata_turn_without_a_title_falls_back() {
		update_option('aips_conversational_generation', 1);
		update_option('aips_conversational_metadata_turn', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		$ai_service = $this->make_service(array(self::BODY, 'A Title', 'An excerpt.'));
		$ai_service->conversation_supported = true;
		$ai_service->json_responses = array(array('excerpt' => 'Only an excerpt.'));

		$post_manager = $this->run_generation($ai_service);

		$this->assertCount(3, $ai_service->calls);
		$this->assertSame('A Title', $post_manager->created_post_data['title']);
	}

	public function test_metadata_turn_includes_slug_when_enabled() {
		update_option('aips_conversational_generation', 1);
		update_option('aips_conversational_metadata_turn', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		$ai_service = $this->make_service(array(self::BODY));
		$ai_service->conversation_supported = true;
		$ai_service->json_responses = array(
			array('title' => 'A Combined Title', 'excerpt' => 'A combined excerpt.', 'slug' => 'widgets-slug-guide'),
		);

		$context = $this->make_context('scheduled', true);
		$post_manager = $this->run_generation_with_context($ai_service, $context);

		$this->assertSame('widgets-slug-guide', $post_manager->created_post_data['slug']);
		$this->assertTrue($post_manager->created_post_data['component_statuses']['post_slug']);
	}

	public function test_slug_generation_failure_marks_component_failed_and_preserves_post_status() {
		update_option('aips_conversational_generation', 0);
		AIPS_Config::get_instance()->flush_option_cache();

		// Body, Title, Excerpt, then Slug returns empty string (failure)
		$ai_service = $this->make_service(array(self::BODY, 'A Title', 'An excerpt.', ''));
		$ai_service->conversation_supported = false;

		$context = $this->make_context('scheduled', true, 'Custom SEO slug prompt', 'publish');
		$post_manager = $this->run_generation_with_context($ai_service, $context);

		$this->assertFalse($post_manager->created_post_data['component_statuses']['post_slug']);
		$this->assertSame('publish', $post_manager->created_post_data['post_status']);
		$this->assertSame(sanitize_title('A Title'), $post_manager->created_post_data['slug']);
	}

	public function test_slug_generation_wp_error_marks_component_failed_and_preserves_post_status() {
		update_option('aips_conversational_generation', 0);
		AIPS_Config::get_instance()->flush_option_cache();

		// Body, Title, Excerpt, then Slug returns WP_Error (provider failure)
		$ai_service = $this->make_service(array(self::BODY, 'A Title', 'An excerpt.', new WP_Error('provider_error', 'API error')));
		$ai_service->conversation_supported = false;

		$context = $this->make_context('scheduled', true, 'Custom SEO slug prompt', 'publish');
		$post_manager = $this->run_generation_with_context($ai_service, $context);

		$this->assertFalse($post_manager->created_post_data['component_statuses']['post_slug']);
		$this->assertSame('publish', $post_manager->created_post_data['post_status']);
		$this->assertSame(sanitize_title('A Title'), $post_manager->created_post_data['slug']);
	}

	public function test_set_conversation_is_ignored_when_the_feature_is_off() {
		$ai_service = $this->make_service(array('An excerpt.'));
		$ai_service->conversation_supported = true;

		$generator = new AIPS_Generator(null, $ai_service);

		$conversation = new AIPS_AI_Conversation();
		$conversation->add_exchange('Write the article.', self::BODY);

		// The setting is off, so seeding must be refused rather than silently
		// producing follow-up prompts the provider will never get history for.
		$generator->set_conversation($conversation);
		$generator->generate_excerpt('A Title', self::BODY);

		$this->assertStringContainsString(self::BODY, $ai_service->calls[0]['prompt']);
	}

	public function test_seeded_conversation_drives_excerpt_followup_prompt() {
		update_option('aips_conversational_generation', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		$ai_service = $this->make_service(array('An excerpt.'));
		$ai_service->conversation_supported = true;

		$generator = new AIPS_Generator(null, $ai_service);

		$conversation = new AIPS_AI_Conversation();
		$conversation->add_exchange('Write the article.', self::BODY);
		$conversation->add_exchange('Write the title.', 'A Title');

		$generator->set_conversation($conversation);
		$generator->generate_excerpt('A Title', self::BODY);

		$call = $ai_service->calls[0];

		$this->assertStringNotContainsString(self::BODY, $call['prompt']);
		$this->assertSame(4, count($call['options']['conversation']->to_array()));
	}

	/**
	 * Run a generation and return the post manager that captured the result.
	 *
	 * @param object $ai_service Recording AI service double.
	 * @return AIPS_Test_Conversational_Post_Manager
	 */
	private function run_generation($ai_service) {
		$post_manager = new AIPS_Test_Conversational_Post_Manager();

		$generator = new AIPS_Generator(
			null,
			$ai_service,
			null,
			null,
			null,
			$post_manager,
			new AIPS_Test_Conversational_History_Service()
		);

		$generator->generate_post($this->make_context());

		return $post_manager;
	}

	private function run_generation_with_context($ai_service, $context) {
		$post_manager = new AIPS_Test_Conversational_Post_Manager();

		$generator = new AIPS_Generator(
			null,
			$ai_service,
			null,
			null,
			null,
			$post_manager,
			new AIPS_Test_Conversational_History_Service()
		);

		$generator->generate_post($context);

		return $post_manager;
	}

	/**
	 * @param string[] $text_responses Ordered generate_text() responses.
	 * @return AIPS_Test_Conversational_AI_Service
	 */
	private function make_service(array $text_responses) {
		return new AIPS_Test_Conversational_AI_Service($text_responses);
	}

	public function test_run_container_is_tagged_a_generation_whatever_its_creation_method() {
		$history   = new AIPS_Test_Conversational_History_Service();
		$generator = new AIPS_Generator(
			null,
			$this->make_service(array(self::BODY, 'A Title', 'An excerpt.')),
			null,
			null,
			null,
			new AIPS_Test_Conversational_Post_Manager(),
			$history
		);

		$generator->generate_post($this->make_context('extension_run'));

		$this->assertSame('post_generation', $history->created[0]['type']);
		$this->assertSame('extension_run', $history->created[0]['metadata']['creation_method']);
		$this->assertSame(
			AIPS_History_Record_Kind::GENERATION,
			$history->created[0]['metadata']['record_kind'],
			'A run is a generation even under a creation_method the classifier does not know.'
		);
	}

	public function test_component_statuses_omits_post_images_when_context_has_no_content_images() {
		$ai_service = $this->make_service(array(self::BODY, 'A Title', 'An excerpt.'));
		$ai_service->conversation_supported = false;

		$post_manager = $this->run_generation($ai_service);

		$this->assertArrayNotHasKey('post_images', $post_manager->created_post_data['component_statuses']);
	}

	public function test_generate_preview_includes_slug_and_post_images() {
		$ai_service = $this->make_service(array(self::BODY, 'Preview Title', 'Preview excerpt.', 'preview-slug'));
		$generator = new AIPS_Generator(null, $ai_service);

		$template = (object) array(
			'id'                      => 400,
			'name'                    => 'Preview Template',
			'prompt_template'         => 'Write the post body.',
			'title_prompt'            => 'Write the post title.',
			'generate_slug'           => 1,
			'slug_prompt'             => 'Slug prompt',
			'post_images'             => array(
				(object) array('placeholder_index' => 1, 'source' => 'ai_prompt', 'placement' => 'auto', 'image_prompt' => 'Photo of {{topic}}'),
			),
			'post_status'             => 'draft',
			'post_type'               => 'post',
			'post_author'             => 1,
		);
		$context = new AIPS_Template_Context($template, null, 'Gadgets');

		$preview = $generator->generate_preview($context);

		$this->assertIsArray($preview);
		$this->assertArrayHasKey('slug', $preview);
		$this->assertArrayHasKey('post_images', $preview);
		$this->assertCount(1, $preview['post_images']);
		$this->assertSame(1, $preview['post_images'][0]['image_index']);
		$this->assertStringContainsString('aips-preview-image', $preview['content']);
	}

	public function test_metadata_turn_resolves_content_image_prompts() {
		update_option('aips_conversational_generation', 1);
		update_option('aips_conversational_metadata_turn', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		$ai_service = $this->make_service(array(self::BODY));
		$ai_service->conversation_supported = true;
		$ai_service->json_responses = array(
			array(
				'title'                 => 'A Combined Title',
				'excerpt'               => 'A combined excerpt.',
				'slug'                  => 'combined-slug',
				'content_image_prompts' => array('1' => 'High quality photo of widgets'),
			),
		);

		$template = (object) array(
			'id'                      => 500,
			'name'                    => 'Metadata Content Images Template',
			'prompt_template'         => 'Write the post body.',
			'title_prompt'            => 'Write the post title.',
			'generate_slug'           => 1,
			'post_images'             => array(
				(object) array('placeholder_index' => 1, 'source' => 'ai_prompt', 'placement' => 'auto', 'image_prompt' => 'Template prompt {{topic}}'),
			),
			'post_status'             => 'draft',
			'post_type'               => 'post',
			'post_author'             => 1,
		);
		$context = new AIPS_Template_Context($template, null, 'Widgets');

		$post_manager = $this->run_generation_with_context($ai_service, $context);

		$this->assertCount(1, $ai_service->json_calls);
		$schema = $ai_service->json_calls[0]['options']['json_schema'];
		$this->assertArrayHasKey('content_image_prompts', $schema['properties']);
		$this->assertTrue($post_manager->created_post_data['component_statuses']['post_slug']);
	}

	public function test_slug_fallback_success_when_no_custom_prompt_and_ai_empty() {
		update_option('aips_conversational_generation', 1);
		update_option('aips_conversational_metadata_turn', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		$ai_service = $this->make_service(array(self::BODY));
		$ai_service->conversation_supported = true;
		$ai_service->json_responses = array(
			array(
				'title'   => 'A Cool Post Title',
				'excerpt' => 'A cool excerpt.',
				'slug'    => '', // Empty slug from AI
			),
		);

		$template = (object) array(
			'id'              => 501,
			'name'            => 'Slug Fallback No Custom Prompt',
			'prompt_template' => 'Write the post body.',
			'title_prompt'    => 'Write the post title.',
			'generate_slug'   => 1,
			'slug_prompt'     => '', // No custom slug prompt
			'post_status'     => 'draft',
			'post_type'       => 'post',
			'post_author'     => 1,
		);
		$context = new AIPS_Template_Context($template, null, 'Widgets');

		$post_manager = $this->run_generation_with_context($ai_service, $context);

		$this->assertSame('a-cool-post-title', $post_manager->created_post_data['slug']);
		$this->assertTrue($post_manager->created_post_data['component_statuses']['post_slug']);
	}

	public function test_slug_fallback_failure_when_custom_prompt_and_ai_empty() {
		update_option('aips_conversational_generation', 1);
		update_option('aips_conversational_metadata_turn', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		$ai_service = $this->make_service(array(self::BODY));
		$ai_service->conversation_supported = true;
		$ai_service->json_responses = array(
			array(
				'title'   => 'A Cool Post Title',
				'excerpt' => 'A cool excerpt.',
				'slug'    => '', // Empty slug from AI
			),
		);

		$template = (object) array(
			'id'              => 502,
			'name'            => 'Slug Fallback With Custom Prompt',
			'prompt_template' => 'Write the post body.',
			'title_prompt'    => 'Write the post title.',
			'generate_slug'   => 1,
			'slug_prompt'     => 'SEO concise lowercase slug with keyword', // Explicit custom slug prompt
			'post_status'     => 'draft',
			'post_type'       => 'post',
			'post_author'     => 1,
		);
		$context = new AIPS_Template_Context($template, null, 'Widgets');

		$post_manager = $this->run_generation_with_context($ai_service, $context);

		// Post gets sanitized title slug so the URL is valid...
		$this->assertSame('a-cool-post-title', $post_manager->created_post_data['slug']);
		// ...but component status is marked false so Partial Generations alerts the admin!
		$this->assertFalse($post_manager->created_post_data['component_statuses']['post_slug']);
	}

	public function test_content_image_prompts_deficit_recovered_via_conversational_mini_turn() {
		update_option('aips_conversational_generation', 1);
		update_option('aips_conversational_metadata_turn', 1);
		AIPS_Config::get_instance()->flush_option_cache();

		$ai_service = $this->make_service(array(self::BODY));
		$ai_service->conversation_supported = true;
		$ai_service->json_responses = array(
			// Combined turn returns only index 1 (deficit: index 2 is missing)
			array(
				'title'                 => 'A Multi-Image Post',
				'excerpt'               => 'An excerpt.',
				'slug'                  => 'multi-image-post',
				'content_image_prompts' => array('1' => 'Prompt for image one'),
			),
			// Mini-turn recovers index 2
			array(
				'2' => 'Recovered prompt for image two',
			),
		);

		$template = (object) array(
			'id'              => 503,
			'name'            => 'Deficit Recovery Template',
			'prompt_template' => 'Write the post body.',
			'title_prompt'    => 'Write the post title.',
			'generate_slug'   => 1,
			'post_images'     => array(
				(object) array('placeholder_index' => 1, 'source' => 'ai_prompt', 'placement' => 'auto', 'image_prompt' => 'Image 1 prompt'),
				(object) array('placeholder_index' => 2, 'source' => 'ai_prompt', 'placement' => 'auto', 'image_prompt' => 'Image 2 prompt'),
			),
			'post_status'     => 'draft',
			'post_type'       => 'post',
			'post_author'     => 1,
		);
		$context = new AIPS_Template_Context($template, null, 'Robotics');

		$post_manager = $this->run_generation_with_context($ai_service, $context);

		// Verified 2 JSON calls: 1 for combined turn, 1 for mini-turn deficit recovery!
		$this->assertCount(2, $ai_service->json_calls);
		$this->assertSame('post_image_prompt_recovery', $ai_service->json_calls[1]['options']['request_type']);
		$this->assertSame(400, $ai_service->json_calls[1]['options']['max_tokens']);
		$mini_turn_prompt = $ai_service->json_calls[1]['prompt'];
		$this->assertStringContainsString('missing image descriptions for content image index(es): 2', $mini_turn_prompt);
	}

	private function make_context($creation_method = 'scheduled', $generate_slug = false, $slug_prompt = '', $post_status = 'draft') {
		$template = (object) array(
			'id'                      => 321,
			'name'                    => 'Conversational Test',
			'prompt_template'         => 'Write the post body.',
			'title_prompt'            => 'Write the post title.',
			'image_prompt'            => '',
			'generate_featured_image' => false,
			'generate_slug'           => $generate_slug ? 1 : 0,
			'slug_prompt'             => $slug_prompt,
			'post_status'             => $post_status,
			'post_type'               => 'post',
			'post_category'           => '',
			'post_tags'               => '',
			'post_author'             => 1,
			'article_structure_id'    => null,
		);

		return new AIPS_Template_Context($template, null, 'Widgets', $creation_method);
	}
}

/**
 * AI service double that records every prompt and the options it was called with.
 */
class AIPS_Test_Conversational_AI_Service implements AIPS_AI_Service_Interface {

	public $calls = array();
	public $json_calls = array();
	public $conversation_supported = true;
	public $json_responses = array();

	private $text_responses;

	public function __construct(array $text_responses) {
		$this->text_responses = $text_responses;
	}

	public function is_available() {
		return true;
	}

	public function generate_text($prompt, $options = array()) {
		// Snapshot the transcript as it stood for this call; the object is mutated
		// afterwards, so storing the reference alone would assert nothing.
		$snapshot = $options;

		if (isset($options['conversation']) && $options['conversation'] instanceof AIPS_AI_Conversation) {
			$snapshot['conversation'] = AIPS_AI_Conversation::from_array($options['conversation']->to_array());
		}

		$this->calls[] = array('prompt' => $prompt, 'options' => $snapshot);

		if (empty($this->text_responses)) {
			return new WP_Error('unexpected_ai_call', 'Unexpected AI text call.');
		}

		return array_shift($this->text_responses);
	}

	public function generate_json($prompt, $options = array()) {
		$this->json_calls[] = array('prompt' => $prompt, 'options' => $options);

		if (empty($this->json_responses)) {
			return new WP_Error('unexpected_json_call', 'Unexpected AI JSON call.');
		}

		return array_shift($this->json_responses);
	}

	public function generate_image($prompt, $options = array()) {
		return new WP_Error('image_not_expected', 'Image generation should not be called.');
	}

	public function generate_embedding($text, $options = array()) {
		return new WP_Error('embedding_not_expected', 'Embedding generation should not be called.');
	}

	public function supports_embeddings() {
		return false;
	}

	public function supports_conversation() {
		return $this->conversation_supported;
	}

	public function get_call_log() {
		return array();
	}
}

class AIPS_Test_Conversational_Post_Manager {

	public $created_post_data = array();

	public function create_post($data) {
		$this->created_post_data = $data;

		return 777;
	}

	public function set_featured_image($post_id, $attachment_id) {
		return true;
	}

	public function update_generation_status_meta($post_id, $component_statuses, $incomplete) {
		return true;
	}
}

class AIPS_Test_Conversational_History_Service implements AIPS_History_Service_Interface {

	public $container;

	/** @var array[] Every create() call: ['type', 'metadata']. */
	public $created = array();

	public function __construct() {
		$this->container = new AIPS_Test_Conversational_History_Container();
	}

	public function create($type, $metadata = array()) {
		$this->created[] = array('type' => $type, 'metadata' => $metadata);

		return $this->container;
	}

	public function get_activity_feed($limit = 50, $offset = 0, $filters = array()) {
		return array();
	}

	public function post_has_history_and_completed($post_id) {
		return false;
	}

	public function get_by_id($history_id) {
		return null;
	}

	public function update_history_record($history_id, $data) {
		return false;
	}

	public function find_incomplete($type, $metadata = array()) {
		return array();
	}
}

class AIPS_Test_Conversational_History_Container {

	public $records = array();
	public $partial_data = array();

	public function with_session($context) {
		return $this;
	}

	public function get_id() {
		return 1;
	}

	public function record($type, $message = '', $request = null, $response = null, $context = array()) {
		$this->records[] = array('type' => $type, 'message' => $message, 'request' => $request, 'response' => $response, 'context' => $context);

		return $this;
	}

	public function record_error($message, $context = array()) {
		return $this->record('error', $message, null, null, $context);
	}

	public function complete_success($data = array()) {
		return $this;
	}

	public function complete_partial($message = '', $data = array()) {
		$this->partial_data = $data;

		return $this;
	}

	public function complete_failure($message, $data = array()) {
		return $this;
	}
}

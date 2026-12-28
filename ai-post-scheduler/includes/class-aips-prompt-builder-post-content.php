<?php
/**
 * Post Content Prompt Builder
 *
 * Responsible for assembling AI prompts that are used exclusively for
 * post content generation. Extracted from AIPS_Prompt_Builder to keep
 * content prompt construction isolated as the prompt builder layer is
 * progressively split into focused classes.
 *
 * @package AI_Post_Scheduler
 * @since 1.7.3
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Prompt_Builder_Post_Content
 *
 * Builds the AI prompt for post content generation.
 */
class AIPS_Prompt_Builder_Post_Content {

	private $sources_selection = array();

	public function get_sources_selection() {
		return $this->sources_selection;
	}

	public function set_sources_selection(array $selection) {
		$this->sources_selection = $selection;
	}


	/**
	 * @var AIPS_Template_Processor Template processor for prompt variables.
	 */
	private $template_processor;

	/**
	 * @var AIPS_Prompt_Builder_Article_Structure_Section Builder for structured section prompts.
	 */
	private $article_structure_section_builder;

	/**
	 * @var AIPS_Prompt_Builder_Diversity_Injector Diversity block builder.
	 */
	private $diversity_injector;

	/**
	 * @var AIPS_Prompt_Builder_Content_Sections Content sections block builder.
	 */
	private $content_sections_builder;

	/**
	 * @param AIPS_Template_Processor|null                 $template_processor             Optional template processor.
	 * @param AIPS_Prompt_Builder_Article_Structure_Section|null $article_structure_section_builder Optional section prompt builder.
	 * @param AIPS_Prompt_Builder_Diversity_Injector|null  $diversity_injector            Optional diversity injector.
	 * @param AIPS_Prompt_Builder_Content_Sections|null    $content_sections_builder      Optional content sections block builder.
	 */
	public function __construct($template_processor = null, $article_structure_section_builder = null, $diversity_injector = null, $content_sections_builder = null) {
		$this->template_processor = $template_processor ?: new AIPS_Template_Processor();
		$this->article_structure_section_builder = $article_structure_section_builder ?: new AIPS_Prompt_Builder_Article_Structure_Section(null, null, $this->template_processor);
		$this->diversity_injector = $diversity_injector ?: new AIPS_Prompt_Builder_Diversity_Injector();
		$this->content_sections_builder = $content_sections_builder ?: new AIPS_Prompt_Builder_Content_Sections();
	}

	/**
	 * Build the complete content prompt based on context.
	 *
	 * Supports both legacy template-based and generation-context-based flows.
	 *
	 * @param object|AIPS_Generation_Context $template_or_context Template object (legacy) or Generation Context.
	 * @param string|null                    $topic The topic for the post in legacy flows.
	 * @param object|null                    $voice Optional voice object in legacy flows.
	 * @return string
	 */
	public function build($template_or_context, $topic = null, $voice = null) {
		$this->sources_selection = array();
		if ($template_or_context instanceof AIPS_Generation_Context) {
			return $this->build_from_context($template_or_context);
		}

		return $this->build_from_template($template_or_context, $topic, $voice);
	}

	/**
	 * Build content prompt from a generation context.
	 *
	 * @param AIPS_Generation_Context $context Generation context.
	 * @return string
	 */
	private function build_from_context($context) {
		do_action('aips_before_build_content_prompt', $context, null);

		$processed_prompt = $context->get_content_prompt();
		$article_structure_id = $context->get_article_structure_id();
		$topic = AIPS_Subject_Run::current()?->subject ?: $context->get_topic();
		$used_structured_prompt = false;

		if ($article_structure_id && $topic) {
			$structured_prompt = $this->article_structure_section_builder->build($article_structure_id, $topic);

			if (!is_wp_error($structured_prompt)) {
				// The structure adds to a template's own instructions, with or without a fixed
				// subject. An author topic has no template, so its structure is the whole prompt.
				$keeps_prompt     = 'template' === $context->get_type() || (AIPS_Subject_Run::current() && '' === trim((string) $context->get_topic()));
				$template_prompt  = $keeps_prompt ? trim($this->template_processor->process((string) $processed_prompt, $topic)) : '';
				$processed_prompt = '' !== $template_prompt ? $template_prompt . "\n\n" . $structured_prompt : $structured_prompt;
				$used_structured_prompt = true;
			}
		}

		if (!$used_structured_prompt) {
			// Always process template variables, even when topic is empty.
			// This prevents raw placeholders like {{topic}} from leaking into prompts.
			$processed_prompt = $this->template_processor->process($processed_prompt, $topic);
		}

		if ($context->get_type() === 'template' && $context->get_voice_id()) {
			$voice = $context->get_voice();
			if ($voice && !empty($voice->content_instructions)) {
				$voice_instructions = $this->template_processor->process($voice->content_instructions, $topic);
				$processed_prompt = $voice_instructions . "\n\n" . $processed_prompt;
			}
		}

		if ($context instanceof AIPS_Campaign_Context) {
			$campaign_block = $context->build_content_directives_block();
			if ($campaign_block !== '') {
				$processed_prompt = $campaign_block . "\n\n" . $processed_prompt;
			}
		}

		$diversity_block = $this->diversity_injector->build_avoid_titles_block($context);
		if (!empty($diversity_block)) {
			$processed_prompt .= "\n\n" . $diversity_block;
		}

		$content_format_block = $this->diversity_injector->build_content_format_block($context);
		if (!empty($content_format_block)) {
			$processed_prompt .= "\n\n" . $content_format_block;
		}

		$post_slice_block = $this->diversity_injector->build_post_slice_block($context);
		if (!empty($post_slice_block)) {
			$processed_prompt .= "\n\n" . $post_slice_block;
		}

		$uniqueness_seed_line_block = $this->diversity_injector->build_uniqueness_seed_line_block($context);
		if (!empty($uniqueness_seed_line_block)) {
			$processed_prompt .= "\n\n" . $uniqueness_seed_line_block;
		}

		$post_images_block = $this->build_post_images_block($context);
		if (!empty($post_images_block)) {
			$processed_prompt .= "\n\n" . $post_images_block;
		}

		// Optional FAQ / TOC / pros-cons sections and formatting rules (issue #2548).
		$content_sections_block = $this->content_sections_builder->build($context);
		if ($content_sections_block !== '') {
			$processed_prompt .= "\n\n" . $content_sections_block;
		}

		if ($run = AIPS_Subject_Run::current()) {
			$processed_prompt = $this->template_processor->process($processed_prompt, $run->subject);
			$processed_prompt = "Article subject: {$run->subject}\nFinal headline: {$run->title}\n" . $processed_prompt;
		}
		$processed_prompt = $this->inject_related_context($processed_prompt, $topic);
		$processed_prompt = $this->inject_affiliate_instructions($processed_prompt, $context, $topic);

		return apply_filters('aips_content_prompt', $processed_prompt, $context, $topic, $this);
	}

	/**
	 * Build content prompt from a legacy template object.
	 *
	 * @param object      $template Template object.
	 * @param string|null $topic Topic string.
	 * @param object|null $voice Voice object.
	 * @return string
	 */
	private function build_from_template($template, $topic = null, $voice = null) {
		do_action('aips_before_build_content_prompt', $template, $topic);
		$processed_prompt = $this->template_processor->process($template->prompt_template, $topic);

		if ($voice) {
			$voice_instructions = $this->template_processor->process($voice->content_instructions, $topic);
			$processed_prompt = $voice_instructions . "\n\n" . $processed_prompt;
		}

		$diversity_block = $this->diversity_injector->build_avoid_titles_block($template);
		if (!empty($diversity_block)) {
			$processed_prompt .= "\n\n" . $diversity_block;
		}

		$content_format_block = $this->diversity_injector->build_content_format_block($template);
		if (!empty($content_format_block)) {
			$processed_prompt .= "\n\n" . $content_format_block;
		}

		$post_slice_block = $this->diversity_injector->build_post_slice_block($template);
		if (!empty($post_slice_block)) {
			$processed_prompt .= "\n\n" . $post_slice_block;
		}

		$uniqueness_seed_line_block = $this->diversity_injector->build_uniqueness_seed_line_block($template);
		if (!empty($uniqueness_seed_line_block)) {
			$processed_prompt .= "\n\n" . $uniqueness_seed_line_block;
		}

		$post_images_block = $this->build_post_images_block($template);
		if (!empty($post_images_block)) {
			$processed_prompt .= "\n\n" . $post_images_block;
		}

		$content_sections_block = $this->content_sections_builder->build($template);
		if ($content_sections_block !== '') {
			$processed_prompt .= "\n\n" . $content_sections_block;
		}

		$processed_prompt = $this->inject_related_context($processed_prompt, $topic);

		return apply_filters('aips_content_prompt', $processed_prompt, $template, $topic, $this);
	}

	/**
	 * Inject semantically related published articles into prompt context when enabled.
	 *
	 * @param string      $prompt Current assembled prompt.
	 * @param string|null $topic  Target topic.
	 * @return string
	 */
	private function inject_related_context($prompt, $topic) {
		if (empty($topic) || !AIPS_Config::get_instance()->get_option('aips_generation_inject_related_context', true)) {
			return $prompt;
		}

		$container = AIPS_Container::get_instance();
		if (!$container->has(AIPS_Related_Posts_Service::class)) {
			return $prompt;
		}

		$related_service = $container->make(AIPS_Related_Posts_Service::class);
		$related = $related_service->get_related_posts_for_topic($topic, 3, 0.55);

		if (empty($related)) {
			return $prompt;
		}

		$rel_context = "Context & Related Published Articles (you may naturally reference or link to these where relevant):\n";
		foreach ($related as $rel_post) {
			$rel_context .= "- \"{$rel_post['title']}\" (URL: {$rel_post['url']})\n";
		}

		return $prompt . "\n\n" . $rel_context;
	}

	/**
	 * Inject affiliate linking requirements into prompt when enabled.
	 *
	 * @param string $prompt  Current assembled prompt.
	 * @param mixed  $context Generation context or template.
	 * @param string $topic   Target topic.
	 * @return string Modified prompt.
	 */
	private function inject_affiliate_instructions($prompt, $context, $topic) {
		$service = AIPS_Container::get_instance()->makeIfExists( AIPS_Affiliate_Links_Service::class, AIPS_Affiliate_Links_Service::class );
		$offers  = $service->resolve_offers_for_context($context, $topic);
		if (empty($offers)) {
			return $prompt;
		}

		$aff_block = $service->format_prompt_instructions($offers);
		if (!empty($aff_block)) {
			$prompt .= "\n\n" . $aff_block;
		}

		return $prompt;
	}

	/**
	 * Build post content images instructions block.
	 *
	 * @param object|AIPS_Generation_Context $template_or_context
	 * @return string
	 */
	private function build_post_images_block($template_or_context) {
		$images = array();
		if ($template_or_context instanceof AIPS_Generation_Context) {
			if ($template_or_context->has_content_images()) {
				$images = $template_or_context->get_content_images();
			}
		} elseif (is_object($template_or_context)) {
			if (!empty($template_or_context->post_images) && is_array($template_or_context->post_images)) {
				$images = $template_or_context->post_images;
			} elseif (!empty($template_or_context->id)) {
				$repo = new AIPS_Post_Images_Repository();
				$images = $repo->get_content_images_for_entity('template', (int) $template_or_context->id);
			}
		}

		$images = AIPS_Post_Images_Service::limited_content_images($images);

		if (empty($images)) {
			return '';
		}

		$lines = array(
			'Image Placement Instructions:',
			'You must include the following image placeholders on their own line between paragraphs or sections in the article body:'
		);

		foreach ($images as $img) {
			$img_order = (int) $img->placeholder_index;
			$placement = !empty($img->placement) ? $img->placement : 'auto';
			$desc = "Placeholder: [post_image index=\"{$img_order}\"]";
			if ($placement !== 'auto' && preg_match('/^after_section_(\d+)$/', $placement, $m)) {
				$desc .= " (place immediately after Section {$m[1]} / Heading {$m[1]})";
			} else {
				$desc .= " (place naturally where most relevant within the article)";
			}
			$lines[] = "- {$desc}";
		}

		$lines[] = 'Do not wrap these placeholders in code blocks, quotes, or markdown formatting. Place each on its own separate line.';

		return implode("\n", $lines);
	}
}

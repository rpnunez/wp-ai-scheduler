<?php
/**
 * Editor Directive Service
 *
 * Provides targeted AI rewriting directives (punchier, expand, simplify, tone)
 * and multi-variant candidate generation for the WordPress post editor.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Editor_Directive_Service {

	/**
	 * Preset directive keys.
	 */
	const PRESET_PUNCHY         = 'punchy';
	const PRESET_EXPAND         = 'expand';
	const PRESET_SIMPLIFY       = 'simplify';
	const PRESET_TONE_SHIFT     = 'tone_shift';
	const PRESET_SEO            = 'seo';
	const PRESET_CONVERSATIONAL = 'conversational';
	const PRESET_TECHNICAL      = 'technical';
	const PRESET_SUMMARY        = 'summary';

	/**
	 * @var AIPS_AI_Service_Interface
	 */
	private $ai_service;

	/**
	 * @var AIPS_Generation_Component_Registry
	 */
	private $component_registry;

	/**
	 * Constructor.
	 *
	 * @param AIPS_AI_Service_Interface|null          $ai_service         AI Service.
	 * @param AIPS_Generation_Component_Registry|null $component_registry Optional component registry.
	 */
	public function __construct(
		?AIPS_AI_Service_Interface $ai_service = null,
		?AIPS_Generation_Component_Registry $component_registry = null
	) {
		$container        = AIPS_Container::get_instance();
		$this->ai_service = $ai_service ?: ($container->has(AIPS_AI_Service_Interface::class) ? $container->make(AIPS_AI_Service_Interface::class) : new AIPS_AI_Service());

		$this->component_registry = $component_registry;
	}

	/**
	 * Resolve the component registry on first use so admin boot does not
	 * instantiate the full generation graph.
	 *
	 * @return AIPS_Generation_Component_Registry
	 */
	private function get_component_registry(): AIPS_Generation_Component_Registry {
		if ($this->component_registry instanceof AIPS_Generation_Component_Registry) {
			return $this->component_registry;
		}

		$container = AIPS_Container::get_instance();
		if ($container->has(AIPS_Generation_Component_Registry::class)) {
			$this->component_registry = $container->make(AIPS_Generation_Component_Registry::class);
		} else {
			$this->component_registry = (new AIPS_Generation_Component_Registry())->register_all_defaults();
		}

		return $this->component_registry;
	}

	/**
	 * Get the list of built-in standard presets.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function get_standard_presets(): array {
		return array(
			self::PRESET_PUNCHY     => array(
				'label'       => __('Make Punchier', 'ai-post-scheduler'),
				'description' => __('Crisp, dynamic phrasing with active verbs and zero fluff.', 'ai-post-scheduler'),
				'instruction' => 'Rewrite the following text to make it punchier, more dynamic, and highly engaging. Use strong active verbs, crisp phrasing, and eliminate fluff while preserving the core meaning.',
			),
			self::PRESET_EXPAND     => array(
				'label'       => __('Expand with Examples', 'ai-post-scheduler'),
				'description' => __('Elaborate with practical details, analogies, and depth.', 'ai-post-scheduler'),
				'instruction' => 'Expand the following text by providing practical depth, clear explanations, and relevant real-world examples while maintaining a natural reading flow.',
			),
			self::PRESET_SIMPLIFY   => array(
				'label'       => __('Simplify & Clarify', 'ai-post-scheduler'),
				'description' => __('Accessible vocabulary, short sentences, and direct clarity.', 'ai-post-scheduler'),
				'instruction' => 'Simplify the following text. Use clear, accessible language, shorter sentences, and direct explanations. Eliminate passive voice and technical jargon.',
			),
			self::PRESET_TONE_SHIFT     => array(
				'label'       => __('Tone Polish', 'ai-post-scheduler'),
				'description' => __('Authoritative, polished, and professional tone.', 'ai-post-scheduler'),
				'instruction' => 'Refine the tone of the following text to be authoritative, polished, and professional while retaining clarity and natural engagement.',
			),
			self::PRESET_SEO            => array(
				'label'       => __('SEO Focused', 'ai-post-scheduler'),
				'description' => __('Keyword-prominent, search intent focused phrasing.', 'ai-post-scheduler'),
				'instruction' => 'Rewrite the following text to optimize for search intent and organic discovery. Make key concepts prominent, clear, and compelling while keeping readability natural.',
			),
			self::PRESET_CONVERSATIONAL => array(
				'label'       => __('Conversational', 'ai-post-scheduler'),
				'description' => __('Warm, approachable, and direct reader-centric tone.', 'ai-post-scheduler'),
				'instruction' => 'Rewrite the following text in a warm, approachable, conversational style. Speak directly to the reader with clear, engaging cadence.',
			),
			self::PRESET_TECHNICAL      => array(
				'label'       => __('Technical & Precise', 'ai-post-scheduler'),
				'description' => __('Rigorous terminology, exact distinctions, and analytical depth.', 'ai-post-scheduler'),
				'instruction' => 'Rewrite the following text with technical rigor, precise domain terminology, and clear analytical distinctions. Avoid vague generalities.',
			),
			self::PRESET_SUMMARY        => array(
				'label'       => __('Concise Summary', 'ai-post-scheduler'),
				'description' => __('Distill key takeaways into crisp, high-signal highlights.', 'ai-post-scheduler'),
				'instruction' => 'Condense the core thesis and critical points into concise, high-signal phrasing without losing essential nuances.',
			),
		);
	}

	/**
	 * Apply a directive to content, generating 1 or multiple candidate variants.
	 *
	 * @param string $content           Content to rewrite.
	 * @param string $directive_preset  Optional preset key.
	 * @param string $custom_directive  Optional freeform directive.
	 * @param int    $variants_count    Number of variants requested (1 or 3).
	 * @param array  $context           Optional context (e.g., post_title, post_id).
	 * @return array<string>|WP_Error Array of candidate variation strings or WP_Error.
	 */
	public function apply_directive(string $content, string $directive_preset = '', string $custom_directive = '', int $variants_count = 1, array $context = array()) {
		if (!$this->ai_service || !$this->ai_service->is_available()) {
			return new WP_Error('ai_service_unavailable', __('AI service is currently unavailable. Please check your AI Engine configuration.', 'ai-post-scheduler'));
		}

		$content = trim($content);
		if ('' === $content) {
			return new WP_Error('empty_content', __('No content provided for rewriting.', 'ai-post-scheduler'));
		}

		$instruction = '';
		$presets     = $this->get_standard_presets();

		if ($directive_preset && isset($presets[$directive_preset])) {
			$instruction = $presets[$directive_preset]['instruction'];
		}

		if ($custom_directive) {
			$instruction = $instruction ? $instruction . ' Also follow this instruction: ' . $custom_directive : $custom_directive;
		}

		if (!$instruction) {
			$instruction = 'Rewrite and improve the following text for clarity, readability, and engagement.';
		}

		$variants_count = ($variants_count >= 3) ? 3 : 1;

		$comp = $this->get_component_registry()->get('post_content', 'posts');
		if (!($comp instanceof AIPS_Content_Post_Component)) {
			$comp = new AIPS_Content_Post_Component();
		}

		$options               = is_array($context) ? $context : array();
		$options['ai_service'] = $this->ai_service;

		return $comp->rewrite_with_directive($content, $instruction, $variants_count, $options);
	}

	/**
	 * Generate 3 creative candidates for a post title, slug, or excerpt.
	 *
	 * Delegates to the unified Post Components registered in
	 * AIPS_Generation_Component_Registry.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $component 'title', 'slug', or 'excerpt'.
	 * @return array<string>|WP_Error
	 */
	public function generate_component_variants(int $post_id, string $component = 'title') {
		if (!$this->ai_service || !$this->ai_service->is_available()) {
			return new WP_Error('ai_service_unavailable', __('AI service is currently unavailable.', 'ai-post-scheduler'));
		}

		$post = get_post($post_id);
		if (!$post) {
			return new WP_Error('post_not_found', __('Post not found.', 'ai-post-scheduler'));
		}

		$target_key = in_array($component, array('title', 'post_title', 'slug', 'post_slug'), true) ? $component : 'post_excerpt';
		$comp       = $this->get_component_registry()->get($target_key, 'posts');

		if (!$comp) {
			$comp = new AIPS_Excerpt_Post_Component();
		}

		$context = new AIPS_Template_Context(
			(object) array(
				'id'              => 0,
				'name'            => (string) $post->post_title,
				'prompt_template' => '',
				'post_status'     => (string) $post->post_status,
				'post_type'       => (string) $post->post_type,
			),
			null,
			(string) $post->post_title
		);

		return $comp->generate_variants($post_id, $context, 3, array(
			'ai_service' => $this->ai_service,
			'post'       => $post,
		));
	}
}

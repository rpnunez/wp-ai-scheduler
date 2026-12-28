<?php
/**
 * Campaign Generation Context
 *
 * Decorates an inner generation context (e.g. Template Context) with
 * campaign directives, strategy goals, and default attribute overrides.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.0
 */

if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Campaign_Context implements AIPS_Generation_Context {

	/**
	 * @var AIPS_Generation_Context
	 */
	private $inner_context;

	/**
	 * @var object
	 */
	private $campaign;

	/**
	 * @var array
	 */
	private $overrides;

	/**
	 * @var array<string,mixed>
	 */
	private $trigger_context = array();

	/**
	 * Constructor.
	 *
	 * @param AIPS_Generation_Context $inner_context Inner generation context.
	 * @param object                  $campaign      Campaign database record.
	 * @param array                   $overrides     Optional per-template overrides for this campaign.
	 */
	public function __construct(AIPS_Generation_Context $inner_context, $campaign, array $overrides = array()) {
		$this->inner_context = $inner_context;
		$this->campaign      = is_object($campaign) ? $campaign : (object) $campaign;
		$this->overrides     = $overrides;

		// Carry over trigger context from inner context if available
		if (method_exists($inner_context, 'get_trigger_context')) {
			$this->trigger_context = (array) $inner_context->get_trigger_context();
		}
		$this->trigger_context['campaign_id']   = (int) $this->campaign->id;
		$this->trigger_context['campaign_name'] = isset($this->campaign->name) ? (string) $this->campaign->name : '';
	}

	/**
	 * Get the inner decorated context.
	 *
	 * @return AIPS_Generation_Context
	 */
	public function get_inner_context(): AIPS_Generation_Context {
		return $this->inner_context;
	}

	/**
	 * Get the campaign object.
	 *
	 * @return object
	 */
	public function get_campaign() {
		return $this->campaign;
	}

	/**
	 * Get the campaign ID.
	 *
	 * @return int
	 */
	public function get_campaign_id(): int {
		return isset($this->campaign->id) ? (int) $this->campaign->id : 0;
	}

	/**
	 * Get the campaign name.
	 *
	 * @return string
	 */
	public function get_campaign_name(): string {
		return isset($this->campaign->name) ? (string) $this->campaign->name : '';
	}

	/**
	 * Get campaign content goal.
	 *
	 * @return string
	 */
	public function get_campaign_goal(): string {
		return isset($this->campaign->content_goal) ? (string) $this->campaign->content_goal : '';
	}

	/**
	 * Get campaign prompt directives.
	 *
	 * @return string
	 */
	public function get_campaign_directives(): string {
		return isset($this->campaign->prompt_directives) ? (string) $this->campaign->prompt_directives : '';
	}

	/**
	 * Check whether topic silo mode is enabled for this campaign.
	 *
	 * @return bool
	 */
	public function is_silo_enabled(): bool {
		return !empty($this->campaign->silo_enabled);
	}

	/**
	 * Get the designated pillar post ID.
	 *
	 * @return int|null
	 */
	public function get_pillar_post_id(): ?int {
		return !empty($this->campaign->pillar_post_id) ? (int) $this->campaign->pillar_post_id : null;
	}

	/**
	 * Get the designated pillar template ID.
	 *
	 * @return int|null
	 */
	public function get_pillar_template_id(): ?int {
		return !empty($this->campaign->pillar_template_id) ? (int) $this->campaign->pillar_template_id : null;
	}

	/**
	 * Get the pillar anchor keywords as an array of strings.
	 *
	 * @return array<string>
	 */
	public function get_pillar_anchor_keywords(): array {
		if (empty($this->campaign->pillar_anchor_keywords)) {
			return array();
		}

		$raw = (string) $this->campaign->pillar_anchor_keywords;
		$lines = preg_split('/[\r\n,]+/', $raw);
		$keywords = array();

		foreach ($lines as $line) {
			$clean = trim($line);
			if ($clean !== '') {
				$keywords[] = $clean;
			}
		}

		return array_values(array_unique($keywords));
	}

	/**
	 * Campaign goal and directives as title-prompt instruction lines.
	 *
	 * Shared by the title builder and the combined metadata turn so campaign
	 * titles follow the same directives in both modes.
	 *
	 * @return string Empty when the campaign has neither.
	 */
	public function build_title_directives(): string {
		$lines = array();
		if ($this->get_campaign_goal() !== '') {
			$lines[] = 'Campaign Goal: ' . $this->get_campaign_goal();
		}
		if ($this->get_campaign_directives() !== '') {
			$lines[] = 'Directives: ' . $this->get_campaign_directives();
		}
		return implode("\n", $lines);
	}

	/**
	 * Prepend campaign title directives to existing title instructions.
	 *
	 * @param mixed  $context            Any generation context.
	 * @param string $title_instructions Instructions resolved so far.
	 * @return string
	 */
	public static function prepend_title_directives($context, $title_instructions) {
		if (!$context instanceof self) {
			return $title_instructions;
		}
		$block = $context->build_title_directives();
		if ($block === '') {
			return $title_instructions;
		}
		return !empty($title_instructions) ? $block . "\n" . $title_instructions : $block;
	}

	/**
	 * Campaign strategy block for the post-content prompt.
	 *
	 * Includes the campaign name, goal, directives and, for silo campaigns
	 * with a published pillar, the topic-hub instruction.
	 *
	 * @return string Empty when there is nothing to add.
	 */
	public function build_content_directives_block(): string {
		$lines = array();
		if ($this->get_campaign_name() !== '') {
			$lines[] = 'Campaign: ' . $this->get_campaign_name();
		}
		if ($this->get_campaign_goal() !== '') {
			$lines[] = 'Content Goal: ' . $this->get_campaign_goal();
		}
		if ($this->get_campaign_directives() !== '') {
			$lines[] = 'Directives: ' . $this->get_campaign_directives();
		}

		$pillar_id = $this->is_silo_enabled() ? $this->get_pillar_post_id() : null;
		$pillar    = $pillar_id ? get_post($pillar_id) : null;
		if ($pillar && 'publish' === $pillar->post_status) {
			$pillar_title = get_the_title($pillar);
			$keywords     = $this->get_pillar_anchor_keywords();
			$lines[]      = sprintf(
				'SEO Topic Hub: This article is part of a topic cluster around the cornerstone pillar "%s" (%s). Contextually reference or transition to this pillar subject, naturally targeting phrases such as: %s.',
				$pillar_title,
				get_permalink($pillar),
				!empty($keywords) ? implode(', ', $keywords) : $pillar_title
			);
		}

		return empty($lines) ? '' : "[CAMPAIGN STRATEGY & DIRECTIVES]\n" . implode("\n", $lines);
	}

	/**
	 * Get the context type identifier.
	 *
	 * @return string
	 */
	public function get_type() {
		return $this->inner_context->get_type();
	}

	/**
	 * Get the context identifier.
	 *
	 * @return int|string|null
	 */
	public function get_id() {
		return $this->inner_context->get_id();
	}

	/**
	 * Get the context name.
	 *
	 * @return string
	 */
	public function get_name() {
		return $this->inner_context->get_name();
	}

	/**
	 * Get the content prompt.
	 *
	 * @return string
	 */
	public function get_content_prompt() {
		return $this->inner_context->get_content_prompt();
	}

	/**
	 * Get the title prompt.
	 *
	 * @return string
	 */
	public function get_title_prompt() {
		return $this->inner_context->get_title_prompt();
	}

	/**
	 * Get the image prompt.
	 *
	 * @return string|null
	 */
	public function get_image_prompt() {
		return $this->inner_context->get_image_prompt();
	}

	/**
	 * Check if featured image generation is enabled.
	 *
	 * @return bool
	 */
	public function should_generate_featured_image() {
		return $this->inner_context->should_generate_featured_image();
	}

	/**
	 * Get featured image source.
	 *
	 * @return string
	 */
	public function get_featured_image_source() {
		return $this->inner_context->get_featured_image_source();
	}

	/**
	 * Get Unsplash keywords.
	 *
	 * @return string
	 */
	public function get_unsplash_keywords() {
		return $this->inner_context->get_unsplash_keywords();
	}

	/**
	 * Get media library IDs.
	 *
	 * @return string
	 */
	public function get_media_library_ids() {
		return $this->inner_context->get_media_library_ids();
	}

	/**
	 * Get effective post status.
	 * Precedence: Per-template override > Campaign default > Inner context.
	 *
	 * @return string
	 */
	public function get_post_status() {
		if (!empty($this->overrides['post_status'])) {
			return sanitize_key($this->overrides['post_status']);
		}

		if (!empty($this->campaign->default_post_status)) {
			return sanitize_key($this->campaign->default_post_status);
		}

		return $this->inner_context->get_post_status();
	}

	/**
	 * Get post type.
	 *
	 * @return string
	 */
	public function get_post_type() {
		if (!empty($this->overrides['post_type'])) {
			$post_type = sanitize_key($this->overrides['post_type']);
			if ('' !== $post_type) {
				return post_type_exists($post_type) ? $post_type : 'post';
			}
		}

		return $this->inner_context->get_post_type();
	}

	/**
	 * Get effective post category.
	 * Precedence: Per-template override > Campaign default > Inner context.
	 *
	 * @return mixed
	 */
	public function get_post_category() {
		if (!empty($this->overrides['post_category'])) {
			return $this->overrides['post_category'];
		}

		if (!empty($this->campaign->default_categories)) {
			// The campaign form takes category names as well as IDs.
			$category_ids = AIPS_Template_Data::resolve_category_list($this->campaign->default_categories);
			if ($category_ids) {
				return $category_ids;
			}
		}

		return $this->inner_context->get_post_category();
	}

	/**
	 * Get effective post tags.
	 * Precedence: Per-template override > Campaign default > Inner context.
	 *
	 * @return string
	 */
	public function get_post_tags() {
		if (!empty($this->overrides['post_tags'])) {
			if (is_array($this->overrides['post_tags'])) {
				return implode(',', array_map('sanitize_text_field', $this->overrides['post_tags']));
			}
			return (string) $this->overrides['post_tags'];
		}

		if (!empty($this->campaign->default_tags)) {
			return (string) $this->campaign->default_tags;
		}

		return $this->inner_context->get_post_tags();
	}

	/**
	 * Get effective post author.
	 * Precedence: Per-template override > Campaign default > Inner context.
	 *
	 * @return int
	 */
	public function get_post_author() {
		if (isset($this->overrides['post_author']) && $this->overrides['post_author'] !== '') {
			return absint($this->overrides['post_author']);
		}

		if (isset($this->campaign->default_author_id) && $this->campaign->default_author_id !== '' && $this->campaign->default_author_id !== null) {
			return absint($this->campaign->default_author_id);
		}

		return $this->inner_context->get_post_author();
	}

	/**
	 * Get effective article structure ID.
	 * Precedence: Per-template override > Schedule's own structure > Campaign default structure > Inner context structure.
	 * AIPS_Generation_Context_Factory::wrap_in_campaign() passes the schedule's structure in as an override.
	 *
	 * @return int|null
	 */
	public function get_article_structure_id() {
		if (!empty($this->overrides['article_structure_id'])) {
			return absint($this->overrides['article_structure_id']);
		}

		if (!empty($this->campaign->default_article_structure_id)) {
			return absint($this->campaign->default_article_structure_id);
		}

		if (method_exists($this->inner_context, 'get_article_structure_id')) {
			$structure_id = $this->inner_context->get_article_structure_id();
			if (!empty($structure_id)) {
				return absint($structure_id);
			}
		}

		return null;
	}

	/**
	 * Get effective voice ID.
	 * Precedence: Per-template override > Campaign default > Inner context.
	 *
	 * @return int|null
	 */
	public function get_voice_id() {
		if (!empty($this->overrides['voice_id'])) {
			return absint($this->overrides['voice_id']);
		}

		if (!empty($this->campaign->default_voice_id)) {
			return absint($this->campaign->default_voice_id);
		}

		if (method_exists($this->inner_context, 'get_voice_id')) {
			return $this->inner_context->get_voice_id();
		}

		return null;
	}

	/**
	 * Get voice object.
	 *
	 * @return object|null
	 */
	public function get_voice() {
		$voice_id = $this->get_voice_id();
		if ($voice_id) {
			return AIPS_Voices_Repository::instance()->get_by_id($voice_id);
		}

		if (method_exists($this->inner_context, 'get_voice')) {
			return $this->inner_context->get_voice();
		}

		return null;
	}

	/**
	 * Check whether content images are enabled for this context.
	 *
	 * @return bool
	 */
	public function has_content_images() {
		if (method_exists($this->inner_context, 'has_content_images')) {
			return (bool) $this->inner_context->has_content_images();
		}
		return false;
	}

	/**
	 * Get content images configuration.
	 *
	 * @return array
	 */
	public function get_content_images() {
		if (method_exists($this->inner_context, 'get_content_images')) {
			return (array) $this->inner_context->get_content_images();
		}
		return array();
	}

	/**
	 * Check whether a custom post slug should be generated.
	 *
	 * @return bool
	 */
	public function should_generate_slug() {
		if (method_exists($this->inner_context, 'should_generate_slug')) {
			return (bool) $this->inner_context->should_generate_slug();
		}
		return false;
	}

	/**
	 * Get the prompt for post slug generation.
	 *
	 * @return string
	 */
	public function get_slug_prompt() {
		if (method_exists($this->inner_context, 'get_slug_prompt')) {
			return (string) $this->inner_context->get_slug_prompt();
		}
		return '';
	}

	/**
	 * Get topic.
	 *
	 * @return string|null
	 */
	public function get_topic() {
		if (method_exists($this->inner_context, 'get_topic')) {
			return $this->inner_context->get_topic();
		}

		return null;
	}

	/**
	 * Get creation method.
	 *
	 * @return string|null
	 */
	public function get_creation_method() {
		if (method_exists($this->inner_context, 'get_creation_method')) {
			return $this->inner_context->get_creation_method();
		}

		return null;
	}

	/**
	 * Check whether sources should be injected into the content prompt.
	 *
	 * @return bool
	 */
	public function get_include_sources() {
		return (bool) $this->inner_context->get_include_sources();
	}

	/**
	 * Get the source group term IDs whose sources should be injected.
	 *
	 * @return int[]
	 */
	public function get_source_group_ids() {
		$ids = $this->inner_context->get_source_group_ids();

		return is_array($ids) ? array_map('intval', $ids) : array();
	}

	/**
	 * Whether affiliate links should be injected into generated content.
	 *
	 * @return bool
	 */
	public function get_affiliate_links_enabled() {
		return (bool) $this->inner_context->get_affiliate_links_enabled();
	}

	/**
	 * Get the per-run affiliate link override ID from the inner context.
	 *
	 * @return int
	 */
	public function get_affiliate_link_override_id() {
		return (int) $this->inner_context->get_affiliate_link_override_id();
	}

	/**
	 * Get the Ad-Slot Profile ID when the inner context carries one.
	 *
	 * @return int
	 */
	public function get_ad_slot_profile_id() {
		return method_exists($this->inner_context, 'get_ad_slot_profile_id') ? absint($this->inner_context->get_ad_slot_profile_id()) : 0;
	}

	/**
	 * Get the content section settings when the inner context carries them.
	 *
	 * @return array
	 */
	public function get_content_sections() {
		return method_exists($this->inner_context, 'get_content_sections')
			? AIPS_Content_Sections::normalize($this->inner_context->get_content_sections())
			: AIPS_Content_Sections::defaults();
	}

	/**
	 * Get the template row when the inner context is template-based.
	 *
	 * Code that branches on get_type() === 'template' (for example
	 * AIPS_Generation_Session) calls get_template() on the context it holds,
	 * so the decorator must answer it too.
	 *
	 * @return object|null
	 */
	public function get_template() {
		return method_exists($this->inner_context, 'get_template') ? $this->inner_context->get_template() : null;
	}

	/**
	 * Return the context a campaign decorator wraps, or the context itself.
	 *
	 * Callers that need the concrete source context (instanceof
	 * AIPS_Template_Context / AIPS_Topic_Context checks) use this so campaign
	 * runs keep the same template/topic behaviour as plain runs.
	 *
	 * @param mixed $context Any generation context (or other subject).
	 * @return mixed
	 */
	public static function unwrap($context) {
		while ($context instanceof self) {
			$context = $context->get_inner_context();
		}
		return $context;
	}

	/**
	 * Get trigger context.
	 *
	 * @return array<string,mixed>
	 */
	public function get_trigger_context() {
		return $this->trigger_context;
	}

	/**
	 * Set trigger context.
	 *
	 * @param array<string,mixed> $context Trigger context.
	 * @return void
	 */
	public function set_trigger_context(array $context): void {
		$this->trigger_context = array_merge($this->trigger_context, $context);
		if (method_exists($this->inner_context, 'set_trigger_context')) {
			$this->inner_context->set_trigger_context($this->trigger_context);
		}
	}

	/**
	 * Convert context to array.
	 *
	 * @return array
	 */
	public function to_array() {
		$data = method_exists($this->inner_context, 'to_array') ? $this->inner_context->to_array() : array();
		$data['campaign_id']         = $this->get_campaign_id();
		$data['campaign_name']       = $this->get_campaign_name();
		$data['campaign_goal']       = $this->get_campaign_goal();
		$data['campaign_directives'] = $this->get_campaign_directives();
		$data['post_type']           = $this->get_post_type();
		$data['post_status']         = $this->get_post_status();
		$data['post_category']       = $this->get_post_category();
		$data['post_tags']           = $this->get_post_tags();
		$data['post_author']         = $this->get_post_author();
		$data['voice_id']            = $this->get_voice_id();
		$data['article_structure_id'] = $this->get_article_structure_id();
		$data['silo_enabled']           = $this->is_silo_enabled();
		$data['pillar_post_id']         = $this->get_pillar_post_id();
		$data['pillar_template_id']     = $this->get_pillar_template_id();
		$data['pillar_anchor_keywords'] = $this->get_pillar_anchor_keywords();

		return $data;
	}
}

<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Template_Context
 *
 * Wraps a Template object to provide it as a Generation Context.
 * This allows templates to work with the refactored Generator architecture.
 *
 * @package AI_Post_Scheduler
 * @since 1.9.0
 */
class AIPS_Template_Context implements AIPS_Generation_Context {

	/**
	 * @var object Template object.
	 */
	private $template;

	/**
	 * @var object|null Optional voice object.
	 */
	private $voice;

	/**
	 * @var bool Whether the template's own voice has been looked up.
	 */
	private $voice_resolved;

	/**
	 * @var string|null Optional topic string.
	 */
	private $topic;

	/**
	 * @var string|null Optional creation method (manual or scheduled).
	 */
	private $creation_method;

	/**
	 * @var array<string,mixed> Details about what triggered this generation.
	 */
	private $trigger_context = array();

	/**
	 * Constructor.
	 *
	 * @param object      $template Template object.
	 * @param object|null $voice    Optional voice object. When omitted, the voice
	 *                              saved on the template is used.
	 * @param string|null $topic    Optional topic string.
	 * @param string|null $creation_method Optional creation method.
	 */
	public function __construct($template, $voice = null, $topic = null, $creation_method = null) {
		$this->template = $template;
		$this->voice = $voice;
		$this->voice_resolved = (null !== $voice);
		$this->topic = $topic;
		$this->creation_method = $creation_method;
	}

	/**
	 * Get the context type identifier.
	 *
	 * @return string Context type 'template'.
	 */
	public function get_type() {
		return 'template';
	}

	/**
	 * Get the template ID.
	 *
	 * @return int Template ID.
	 */
	public function get_id() {
		return $this->template->id;
	}

	/**
	 * Get the template name.
	 *
	 * @return string Template name.
	 */
	public function get_name() {
		return $this->template->name;
	}

	/**
	 * Get the content prompt.
	 *
	 * @return string Content prompt from template.
	 */
	public function get_content_prompt() {
		return $this->template->prompt_template;
	}

	/**
	 * Get the title prompt.
	 *
	 * @return string Title prompt from voice or template.
	 */
	public function get_title_prompt() {
		$voice = $this->get_voice();
		if ($voice && !empty($voice->title_prompt)) {
			return $voice->title_prompt;
		}
		return isset($this->template->title_prompt) ? $this->template->title_prompt : '';
	}

	/**
	 * Get the template's own excerpt prompt.
	 *
	 * Ignores the voice: a campaign can replace the template's voice, so
	 * AIPS_Prompt_Builder_Post_Excerpt::build_instructions() applies the voice
	 * that is really used.
	 *
	 * @return string
	 */
	public function get_excerpt_prompt() {
		return isset($this->template->excerpt_prompt) ? $this->template->excerpt_prompt : '';
	}

	/**
	 * Get the slug prompt.
	 *
	 * @return string Slug prompt from voice or template.
	 */
	public function get_slug_prompt() {
		$voice = $this->get_voice();
		if ($voice && !empty($voice->slug_prompt)) {
			return $voice->slug_prompt;
		}
		return isset($this->template->slug_prompt) ? $this->template->slug_prompt : '';
	}

	/**
	 * Check if slug generation is enabled.
	 *
	 * @return bool True if enabled.
	 */
	public function should_generate_slug() {
		return !empty($this->template->generate_slug);
	}

	/**
	 * Get the image prompt.
	 *
	 * @return string|null Image prompt or null.
	 */
	public function get_image_prompt() {
		return isset($this->template->image_prompt) ? $this->template->image_prompt : null;
	}

	/**
	 * Check if featured image generation is enabled.
	 *
	 * @return bool True if enabled.
	 */
	public function should_generate_featured_image() {
		return !empty($this->template->generate_featured_image);
	}

	/**
	 * Get the featured image source.
	 *
	 * @return string Image source type.
	 */
	public function get_featured_image_source() {
		return isset($this->template->featured_image_source) ? $this->template->featured_image_source : 'ai_prompt';
	}

	/**
	 * Get Unsplash keywords.
	 *
	 * @return string Unsplash keywords.
	 */
	public function get_unsplash_keywords() {
		return isset($this->template->featured_image_unsplash_keywords) ? $this->template->featured_image_unsplash_keywords : '';
	}

	/**
	 * Get the Ad-Slot Profile ID assigned to this template.
	 *
	 * @return int
	 */
	public function get_ad_slot_profile_id() {
		return isset($this->template->ad_slot_profile_id) ? absint($this->template->ad_slot_profile_id) : 0;
	}

	/**
	 * Get media library image IDs.
	 *
	 * @return string Media library IDs.
	 */
	public function get_media_library_ids() {
		return isset($this->template->featured_image_media_ids) ? $this->template->featured_image_media_ids : '';
	}

	/**
	 * @var array|null Cached content images
	 */
	private $content_images = null;

	/**
	 * Check if post content images are configured.
	 *
	 * @return bool
	 */
	public function has_content_images() {
		$images = $this->get_content_images();
		return !empty($images);
	}

	/**
	 * Get post content images configurations.
	 *
	 * @return array
	 */
	public function get_content_images() {
		if (null !== $this->content_images) {
			return $this->content_images;
		}

		$images = array();
		$template_id = $this->get_id();

		if (isset($this->template->post_images) && is_array($this->template->post_images)) {
			$images = $this->template->post_images;
		} elseif ($template_id > 0) {
			$images = (new AIPS_Post_Images_Repository())->get_content_images_for_entity('template', $template_id);
		}

		$this->content_images = AIPS_Post_Images_Service::limited_content_images($images);
		return $this->content_images;
	}

	/**
	 * Get post status.
	 *
	 * @return string Post status.
	 */
	public function get_post_status() {
		return $this->template->post_status;
	}

	/**
	 * Get post type.
	 *
	 * Falls back to 'post' when the template has no type or its type is no
	 * longer registered, so callers see the type the post is created with.
	 *
	 * @return string Post type.
	 */
	public function get_post_type() {
		$post_type = isset($this->template->post_type) ? sanitize_key($this->template->post_type) : '';

		return post_type_exists($post_type) ? $post_type : 'post';
	}

	/**
	 * Get post category.
	 *
	 * @return int|string Post category ID(s).
	 */
	public function get_post_category() {
		return isset($this->template->post_category) ? $this->template->post_category : 0;
	}

	/**
	 * Get post tags.
	 *
	 * @return string Post tags.
	 */
	public function get_post_tags() {
		return isset($this->template->post_tags) ? $this->template->post_tags : '';
	}

	/**
	 * Get post author ID.
	 *
	 * @return int Post author ID.
	 */
	public function get_post_author() {
		return isset($this->template->post_author) ? $this->template->post_author : get_current_user_id();
	}

	/**
	 * Get article structure ID.
	 *
	 * @return int|null Article structure ID or null.
	 */
	public function get_article_structure_id() {
		return isset($this->template->article_structure_id) ? $this->template->article_structure_id : null;
	}

	/**
	 * Get voice ID.
	 *
	 * @return int|null Voice ID or null.
	 */
	public function get_voice_id() {
		$voice = $this->get_voice();
		return $voice ? $voice->id : null;
	}

	/**
	 * Get topic string.
	 *
	 * @return string|null Topic or null.
	 */
	public function get_topic() {
		return $this->topic;
	}

	/**
	 * Get the underlying template object for backward compatibility.
	 *
	 * @return object Template object.
	 */
	public function get_template() {
		return $this->template;
	}

	/**
	 * Get the voice object if available.
	 *
	 * Uses the voice passed to the constructor, or loads the one saved on the
	 * template, so every entry point generates with the template's voice.
	 *
	 * @return object|null Voice object or null.
	 */
	public function get_voice() {
		if (!$this->voice_resolved) {
			$this->voice_resolved = true;
			$voice_id             = isset($this->template->voice_id) ? absint($this->template->voice_id) : 0;

			if ($voice_id) {
				$voice       = AIPS_Voices_Repository::instance()->get_by_id($voice_id);
				$this->voice = $voice ? $voice : null;
			}
		}

		return $this->voice;
	}

	/**
	 * Get the creation method if set.
	 *
	 * @return string|null Creation method ('manual' or 'scheduled') or null.
	 */
	public function get_creation_method() {
		return $this->creation_method;
	}

	/**
	 * Attach details about what triggered this generation (e.g. schedule).
	 *
	 * @param array<string,mixed> $trigger_context Keys: schedule_id, schedule_name, frequency.
	 * @return $this
	 */
	public function set_trigger_context(array $trigger_context) {
		$this->trigger_context = $trigger_context;
		return $this;
	}

	/**
	 * Get details about what triggered this generation.
	 *
	 * @return array<string,mixed>
	 */
	public function get_trigger_context() {
		return $this->trigger_context;
	}

	/**
	 * Check whether sources should be injected into the content prompt.
	 *
	 * @return bool True if the template has include_sources enabled.
	 */
	public function get_include_sources() {
		return !empty($this->template->include_sources);
	}

	/**
	 * Get the source group term IDs configured for this template.
	 *
	 * @return int[] Array of term IDs.
	 */
	public function get_source_group_ids() {
		if (empty($this->template->source_group_ids)) {
			return array();
		}

		$decoded = json_decode($this->template->source_group_ids, true);

		return is_array($decoded) ? array_map('intval', $decoded) : array();
	}

	public function get_affiliate_links_enabled() {
		return !empty($this->template->affiliate_links_enabled);
	}

	public function get_affiliate_link_override_id() {
		return isset($this->template->affiliate_link_override_id) ? (int) $this->template->affiliate_link_override_id : 0;
	}

	/**
	 * Get all context data as an array.
	 *
	 * @return array Context data.
	 */
	public function to_array() {
		$data = array(
			'type' => $this->get_type(),
			'id' => $this->get_id(),
			'name' => $this->get_name(),
			'content_prompt' => $this->get_content_prompt(),
			'title_prompt' => $this->get_title_prompt(),
			'excerpt_prompt' => $this->get_excerpt_prompt(),
			'slug_prompt' => $this->get_slug_prompt(),
			'generate_slug' => $this->should_generate_slug(),
			'post_status' => $this->get_post_status(),
			'post_type' => $this->get_post_type(),
			'post_category' => $this->get_post_category(),
			'post_tags' => $this->get_post_tags(),
			'post_author' => $this->get_post_author(),
		);

		if ($this->get_topic()) {
			$data['topic'] = $this->get_topic();
		}

		if ($this->get_voice_id()) {
			$data['voice_id'] = $this->get_voice_id();
		}

		if ($this->get_article_structure_id()) {
			$data['article_structure_id'] = $this->get_article_structure_id();
		}

		return $data;
	}
}

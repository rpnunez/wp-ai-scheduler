<?php
/**
 * Template Entry DTO
 *
 * Immutable value object representing the generator-facing view of a template.
 * This is a projection of template DB fields combined with execution-specific
 * overrides (post_quantity, article_structure_id) that are determined at
 * dispatch time rather than stored directly in the template row.
 *
 * Usage:
 *   $entry = AIPS_Template_Entry::from_template_and_overrides(
 *       $schedule->template_id,
 *       $template_row,
 *       $post_quantity,
 *       $article_structure_id
 *   );
 *   $context = new AIPS_Template_Context( $entry, null, $topic, 'scheduled' );
 *
 * @package AI_Post_Scheduler
 * @since   2.5.0
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Template_Entry
 *
 * Immutable value object representing the generator-facing shape of a template.
 * All properties are public readonly.
 */
class AIPS_Template_Entry {

	// -----------------------------------------------------------------------
	// Properties
	// -----------------------------------------------------------------------

	/**
	 * Template primary key.
	 *
	 * @var int
	 */
	public readonly int $id;

	/**
	 * Human-readable template name.
	 *
	 * @var string
	 */
	public readonly string $name;

	/**
	 * AI prompt used to generate the post body.
	 *
	 * @var string
	 */
	public readonly string $prompt_template;

	/**
	 * Optional AI prompt used to generate the post title.
	 *
	 * @var string|null
	 */
	public readonly ?string $title_prompt;

	/**
	 * Optional AI prompt used to generate the featured image.
	 *
	 * @var string|null
	 */
	public readonly ?string $image_prompt;

	/**
	 * Whether a featured image should be generated for this post.
	 *
	 * @var bool
	 */
	public readonly bool $generate_featured_image;

	/**
	 * Source strategy for the featured image ('ai_prompt', 'unsplash', 'media_library').
	 *
	 * @var string
	 */
	public readonly string $featured_image_source;

	/**
	 * Comma-separated keywords for Unsplash image sourcing.
	 *
	 * @var string|null
	 */
	public readonly ?string $featured_image_unsplash_keywords;

	/**
	 * Comma-separated media-library attachment IDs.
	 *
	 * @var string|null
	 */
	public readonly ?string $featured_image_media_ids;

	/**
	 * WordPress post status for the generated post (e.g. 'draft', 'publish').
	 *
	 * @var string
	 */
	public readonly string $post_status;

	/**
	 * Post type slug stored on the template, or 'post' when it has none.
	 *
	 * May name a type that is no longer registered; read it through
	 * AIPS_Template_Context::get_post_type() to get a usable type.
	 *
	 * @var string
	 */
	public readonly string $post_type;

	/**
	 * Category IDs for generated posts (array of WP term IDs).
	 *
	 * An empty array means "no specific category" (WP default applies).
	 *
	 * @var array
	 */
	public readonly array $post_category;

	/**
	 * Comma-separated default tags for generated posts.
	 *
	 * @var string|null
	 */
	public readonly ?string $post_tags;

	/**
	 * Optional default author user ID for generated posts.
	 *
	 * @var int|null
	 */
	public readonly ?int $post_author;

	/**
	 * Optional owning campaign ID for attribution.
	 *
	 * @var int|null
	 */
	public readonly ?int $campaign_id;

	/**
	 * Number of posts to generate in this execution (runtime override).
	 *
	 * @var int
	 */
	public readonly int $post_quantity;

	/**
	 * Article structure FK to use for this execution, or null for no structure.
	 * This is a runtime override computed at dispatch time (e.g. via rotation).
	 *
	 * @var int|null
	 */
	public readonly ?int $article_structure_id;

	/**
	 * Whether source citations should be appended to generated posts.
	 *
	 * @var bool
	 */
	public readonly bool $include_sources;

	/**
	 * Serialised source group IDs used when include_sources is enabled.
	 *
	 * @var string|null
	 */
	public readonly ?string $source_group_ids;

	/**
	 * Whether affiliate links should be woven into generated posts.
	 *
	 * @var bool
	 */
	public readonly bool $affiliate_links_enabled;

	/**
	 * Pinned affiliate offer ID, or 0 to match offers automatically.
	 *
	 * @var int
	 */
	public readonly int $affiliate_link_override_id;

	/**
	 * Effective Ad-Slot Profile ID for this execution, or 0 for none.
	 *
	 * @var int
	 */
	public readonly int $ad_slot_profile_id;

	// -----------------------------------------------------------------------
	// Constructor (private — use factory methods)
	// -----------------------------------------------------------------------

	/**
	 * Constructor.
	 *
	 * @param int         $id                               Template primary key.
	 * @param string      $name                             Template name.
	 * @param string      $prompt_template                  AI body prompt.
	 * @param string|null $title_prompt                     Optional title prompt.
	 * @param string|null $image_prompt                     Optional image prompt.
	 * @param bool        $generate_featured_image          Whether to generate image.
	 * @param string      $featured_image_source            Image source strategy.
	 * @param string|null $featured_image_unsplash_keywords Unsplash keywords.
	 * @param string|null $featured_image_media_ids         Media library IDs.
	 * @param string      $post_status                      WP post status.
	 * @param string      $post_type                        WP post type slug.
	 * @param array         $post_category                    Default category IDs.
	 * @param string|null $post_tags                        Default tags.
	 * @param int|null    $post_author                      Default author ID.
	 * @param int|null    $campaign_id                      Owning campaign ID.
	 * @param int         $post_quantity                    Number of posts to generate.
	 * @param int|null    $article_structure_id             Runtime article structure FK.
	 * @param bool        $include_sources                  Append citations flag.
	 * @param string|null $source_group_ids                 Source group IDs.
	 */
	private function __construct(
		int $id,
		string $name,
		string $prompt_template,
		?string $title_prompt,
		?string $image_prompt,
		bool $generate_featured_image,
		string $featured_image_source,
		?string $featured_image_unsplash_keywords,
		?string $featured_image_media_ids,
		string $post_status,
		string $post_type,
		array $post_category,
		?string $post_tags,
		?int $post_author,
		?int $campaign_id,
		int $post_quantity,
		?int $article_structure_id,
		bool $include_sources,
		?string $source_group_ids,
		bool $affiliate_links_enabled,
		int $affiliate_link_override_id,
		int $ad_slot_profile_id
	) {
		$this->id                               = $id;
		$this->name                             = $name;
		$this->prompt_template                  = $prompt_template;
		$this->title_prompt                     = $title_prompt;
		$this->image_prompt                     = $image_prompt;
		$this->generate_featured_image          = $generate_featured_image;
		$this->featured_image_source            = $featured_image_source;
		$this->featured_image_unsplash_keywords = $featured_image_unsplash_keywords;
		$this->featured_image_media_ids         = $featured_image_media_ids;
		$this->post_status                      = $post_status;
		$this->post_type                        = $post_type;
		$this->post_category                    = $post_category;
		$this->post_tags                        = $post_tags;
		$this->post_author                      = $post_author;
		$this->campaign_id                      = $campaign_id;
		$this->post_quantity                    = $post_quantity;
		$this->article_structure_id             = $article_structure_id;
		$this->include_sources                  = $include_sources;
		$this->source_group_ids                 = $source_group_ids;
		$this->affiliate_links_enabled          = $affiliate_links_enabled;
		$this->affiliate_link_override_id       = $affiliate_link_override_id;
		$this->ad_slot_profile_id               = $ad_slot_profile_id;
	}

	// -----------------------------------------------------------------------
	// Factories
	// -----------------------------------------------------------------------

	/**
	 * Build an instance from a raw template source object and execution overrides.
	 *
	 * Accepts any object that carries template fields (e.g. a raw wpdb row
	 * from the templates table, or a merged schedule+template object).
	 * Handles the loose typing produced by wpdb (all values arrive as strings
	 * or null) and coerces them to the correct PHP types.
	 *
	 * @param int      $template_id          Template primary key. Provided
	 *                                       explicitly because the source object
	 *                                       may carry a different `id` field
	 *                                       (e.g. schedule->id in merged rows).
	 * @param object   $source               Object carrying template fields.
	 * @param int      $post_quantity        Number of posts for this execution.
	 * @param int|null $article_structure_id Article structure FK for this run.
	 * @return self
	 */
	public static function from_template_and_overrides(
		int $template_id,
		object $source,
		int $post_quantity,
		?int $article_structure_id = null
	): self {
		return new self(
			$template_id,
			(string) ($source->name ?? ''),
			(string) ($source->prompt_template ?? ''),
			isset($source->title_prompt) && $source->title_prompt !== '' ? (string) $source->title_prompt : null,
			isset($source->image_prompt) && $source->image_prompt !== '' ? (string) $source->image_prompt : null,
			1 === (int) ($source->generate_featured_image ?? 0),
			isset($source->featured_image_source) && $source->featured_image_source !== '' ? (string) $source->featured_image_source : 'ai_prompt',
			isset($source->featured_image_unsplash_keywords) && $source->featured_image_unsplash_keywords !== '' ? (string) $source->featured_image_unsplash_keywords : null,
			isset($source->featured_image_media_ids) && $source->featured_image_media_ids !== '' ? (string) $source->featured_image_media_ids : null,
			(string) ($source->post_status ?? 'draft'),
			sanitize_key( (string) ($source->post_type ?? '') ) ?: 'post',
			self::parse_post_categories( $source->post_category ?? null ),
			isset($source->post_tags) && $source->post_tags !== '' ? (string) $source->post_tags : null,
			isset($source->post_author) && null !== $source->post_author && '' !== $source->post_author ? (int) $source->post_author : null,
			isset($source->campaign_id) && null !== $source->campaign_id && '' !== $source->campaign_id ? (int) $source->campaign_id : null,
			$post_quantity,
			$article_structure_id,
			1 === (int) ($source->include_sources ?? 0),
			isset($source->source_group_ids) && $source->source_group_ids !== '' ? (string) $source->source_group_ids : null,
			1 === (int) ($source->affiliate_links_enabled ?? 0),
			(int) ($source->affiliate_link_override_id ?? 0),
			(int) ($source->ad_slot_profile_id ?? 0)
		);
	}

	/**
	 * Merge a schedule row over its template row.
	 *
	 * Schedule columns win where names overlap, except that a schedule without
	 * its own Ad-Slot Profile (0) inherits the template's.
	 *
	 * @param object $template Template row.
	 * @param object $schedule Schedule row.
	 * @return object
	 */
	public static function merge_schedule( object $template, object $schedule ): object {
		$merged = (object) array_merge( (array) $template, (array) $schedule );

		$merged->ad_slot_profile_id = (int) ($schedule->ad_slot_profile_id ?? 0)
			?: (int) ($template->ad_slot_profile_id ?? 0);

		return $merged;
	}

	/**
	 * Normalise a raw post_category value to an array of integer term IDs.
	 *
	 * Delegates to AIPS_Template_Data::parse_post_categories() as the canonical implementation.
	 *
	 * @param mixed $value Raw value (int, string, JSON array string, PHP array, or null).
	 * @return array<int>
	 */
	public static function parse_post_categories( $value ): array {
		return AIPS_Template_Data::parse_post_categories( $value );
	}
}

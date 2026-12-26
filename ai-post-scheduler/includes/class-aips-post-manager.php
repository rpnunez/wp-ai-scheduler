<?php
/**
 * Post Manager Service
 *
 * Handles the creation and configuration of WordPress posts from generated content.
 *
 * @package AI_Post_Scheduler
 * @since 1.7.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Post_Manager
 *
 * Encapsulates WordPress post lifecycle operations including taxonomy assignment,
 * featured image attachment, and generation metadata state updates.
 */
class AIPS_Post_Manager {
	public const META_GENERATED_POST                         = '_aips_generated_post';
	public const META_GENERATION_COMPONENT_STATUSES          = '_aips_post_generation_component_statuses';
	public const META_GENERATION_INCOMPLETE                  = '_aips_post_generation_incomplete';
	public const META_GENERATION_HAD_PARTIAL                 = '_aips_post_generation_had_partial';
	public const META_POST_GENERATION_TOTAL_TIME             = '_aips_post_generation_total_time';
	public const META_TRENDING_TOPIC_ID                      = '_aips_trending_topic_id';
	public const META_TRENDING_TOPIC_TEXT                    = '_aips_trending_topic_text';
	public const META_ORIGINAL_POST_STATUS                   = '_aips_original_post_status';
	public const META_AI_MODEL                               = '_aips_ai_model';
	public const META_PROMPT                                 = '_aips_prompt';
	public const META_GENERATION_TIME                        = '_aips_generation_time';
	public const META_TOKENS_USED                            = '_aips_tokens_used';
	public const META_AI_EDIT_OVERRIDES                     = '_aips_ai_edit_overrides';
	public const META_SCHEDULE_ID                            = '_aips_schedule_id';
	public const META_SCHEDULE_SLOT                          = '_aips_schedule_slot';
	public const META_PLACEHOLDER_COMPONENTS                 = '_aips_placeholder_components';
	public const META_GENERATION_RETRY                       = '_aips_generation_retry';
	public const META_GENERATION_STATE                       = '_aips_generation_state';
	public const CANONICAL_PLUGIN_POST_META_KEYS            = array(
		self::META_GENERATED_POST,
		self::META_GENERATION_COMPONENT_STATUSES,
		self::META_GENERATION_INCOMPLETE,
		self::META_GENERATION_HAD_PARTIAL,
		self::META_POST_GENERATION_TOTAL_TIME,
		self::META_TRENDING_TOPIC_ID,
		self::META_TRENDING_TOPIC_TEXT,
		self::META_ORIGINAL_POST_STATUS,
		self::META_AI_MODEL,
		self::META_PROMPT,
		self::META_GENERATION_TIME,
		self::META_TOKENS_USED,
		self::META_AI_EDIT_OVERRIDES,
		self::META_SCHEDULE_ID,
		self::META_SCHEDULE_SLOT,
		self::META_PLACEHOLDER_COMPONENTS,
		self::META_GENERATION_RETRY,
		self::META_GENERATION_STATE,
	);

    /**
     * Create a new post from generated content.
     *
     * @param array $data {
     *     Post data.
     *
     *     @type string $title    Post title.
     *     @type string $content  Post content.
     *     @type string $excerpt  Post excerpt.
     *     @type bool   $generation_incomplete Optional. Whether post generation is incomplete (e.g., featured image failed).
     *     @type array  $component_statuses Optional. Per-component generation status map.
     *                                   Supported keys: post_title, post_excerpt, featured_image, post_content (bool values).
     *     @type string $focus_keyword Optional. Primary SEO focus keyword/keyphrase.
     *     @type string $meta_description Optional. SEO meta description content.
     *     @type string $seo_title Optional. SEO title override for plugins.
     *     @type string $topic Optional. Topic used to infer focus keyword when none provided.
     *     @type object $template Optional. Template object containing settings (legacy).
     *     @type AIPS_Generation_Context $context Optional. Generation context (preferred).
     * }
     * @return int|WP_Error Post ID on success, WP_Error on failure.
     */
    public function create_post($data) {
        $title = isset($data['title']) ? $data['title'] : '';
        $content = isset($data['content']) ? $data['content'] : '';
        $excerpt = isset($data['excerpt']) ? $data['excerpt'] : '';

        $validator = new AIPS_Generation_Component_Validator();
        $placeholder_components = isset($data['placeholder_components']) && is_array($data['placeholder_components'])
            ? array_values(array_unique(array_map('strval', $data['placeholder_components'])))
            : array();

        $title_validation = $validator->validate_title($title, array('min_length' => 1));
        if (!$title_validation['valid']) {
            if (!in_array('post_title', $placeholder_components, true)) {
                $placeholder_components[] = 'post_title';
            }
            if (isset($data['component_statuses']) && is_array($data['component_statuses'])) {
                $data['component_statuses']['post_title'] = false;
                $data['generation_incomplete'] = true;
            }
        }

        // Support both legacy template and new context approaches
        $context = isset($data['context']) ? $data['context'] : null;
        $template = isset($data['template']) ? $data['template'] : null;

        // If we have a context, use it; otherwise fall back to template
        $post_type = 'post';

        if ($context instanceof AIPS_Generation_Context) {
            $post_status = $context->get_post_status();
            $post_type = sanitize_key((string) $context->get_post_type());
            $post_author = $context->get_post_author();
            $raw_category = $context->get_post_category();
            $post_tags = $context->get_post_tags();
        } elseif ($template) {
            $post_status = !empty($template->post_status) ? $template->post_status : AIPS_Config::get_instance()->get_option('aips_default_post_status');
            $post_type = !empty($template->post_type) ? sanitize_key($template->post_type) : 'post';
            $post_author = !empty($template->post_author) ? $template->post_author : get_current_user_id();
            $raw_category = !empty($template->post_category) ? $template->post_category : null;
            $post_tags = !empty($template->post_tags) ? $template->post_tags : '';
        } else {
            return new WP_Error(
                'missing_context',
                __('Either a template object or generation context is required for post creation.', 'ai-post-scheduler')
            );
        }

        $post_type = post_type_exists($post_type) ? $post_type : 'post';

        // Apply a final exact-title dedupe guard before insertion.
        $trigger = ($context instanceof AIPS_Generation_Context && method_exists($context, 'get_trigger_context'))
            ? (array) $context->get_trigger_context()
            : array();
        $title = $this->ensure_unique_post_title($title, $post_type, absint($trigger['replaces_post_id'] ?? 0));

        // Allow the caller (service layer) to explicitly override the resolved
        // Post Status — e.g. the generator forces 'draft' when required
        // components failed to generate, regardless of the template/context's
        // configured status. When not provided, behavior is unchanged.
        if (isset($data['post_status']) && is_string($data['post_status']) && $data['post_status'] !== '') {
            $post_status = $data['post_status'];
        }

        // Normalise post_category to an array of int IDs regardless of source format.
        $post_category = $this->normalise_post_categories( $raw_category );

        $post_data = array(
            'post_title' => $title,
            'post_content' => $content,
            'post_excerpt' => $excerpt,
            'post_status' => $post_status,
            'post_author' => $post_author,
            'post_type' => $post_type,
        );

        if (!empty($post_category)) {
            $post_data['post_category'] = $post_category;
        } elseif ($default_cat = AIPS_Config::get_instance()->get_option('aips_default_category')) {
            $post_data['post_category'] = array((int) $default_cat);
        }

        $slug = isset($data['slug']) ? $data['slug'] : (isset($data['post_name']) ? $data['post_name'] : '');
        if (is_string($slug) && trim($slug) !== '') {
            $sanitized_slug = sanitize_title(trim($slug));
            if ($sanitized_slug !== '') {
                $post_data['post_name'] = $sanitized_slug;
            }
        }

        // wp_insert_post() removes one level of slashes; without this, backslashes in code samples are lost.
        $post_id = wp_insert_post(wp_slash($post_data), true);

        if (is_wp_error($post_id)) {
            return $post_id;
        }

        update_post_meta($post_id, self::META_GENERATED_POST, '1');

        $schedule_id   = isset($data['schedule_id']) ? absint($data['schedule_id']) : 0;
        $schedule_slot = isset($data['schedule_slot']) ? sanitize_text_field((string) $data['schedule_slot']) : '';
        if ($context instanceof AIPS_Generation_Context && method_exists($context, 'get_trigger_context')) {
            $trigger_ctx = $context->get_trigger_context();
            if (is_array($trigger_ctx)) {
                if (!$schedule_id && !empty($trigger_ctx['schedule_id'])) {
                    $schedule_id = absint($trigger_ctx['schedule_id']);
                }
                if ('' === $schedule_slot && !empty($trigger_ctx['schedule_slot'])) {
                    $schedule_slot = sanitize_text_field((string) $trigger_ctx['schedule_slot']);
                }
            }
        }
        if ($schedule_id > 0) {
            update_post_meta($post_id, self::META_SCHEDULE_ID, $schedule_id);
            (new AIPS_Schedule_Repository())->advance_structure_rotation($schedule_id);
        }
        if ('' !== $schedule_slot) {
            update_post_meta($post_id, self::META_SCHEDULE_SLOT, $schedule_slot);
        }
        if (!empty($placeholder_components)) {
            update_post_meta($post_id, self::META_PLACEHOLDER_COMPONENTS, wp_json_encode($placeholder_components));
        }

        if (isset($data['generation_incomplete']) || isset($data['component_statuses'])) {
            $this->update_generation_status_meta(
                $post_id,
                isset($data['component_statuses']) && is_array($data['component_statuses']) ? $data['component_statuses'] : null,
                isset($data['generation_incomplete']) ? (bool) $data['generation_incomplete'] : null
            );
        }

        // Handle Tags
        if (!empty($post_tags)) {
            $tags = array_map('trim', explode(',', $post_tags));
            wp_set_post_tags($post_id, $tags);
        }

        $focus_keyword = $title;
        // Build initial meta description from provided meta_description or fallback to excerpt.
        $meta_description = '';
        if (isset($data['meta_description']) && $data['meta_description'] !== '') {
            $meta_description = $data['meta_description'];
        } elseif ($excerpt !== '') {
            $meta_description = $excerpt;
        } elseif ($content !== '') {
            $meta_description = $content;
        }

        $seo_data = array(
            'focus_keyword'    => isset($data['focus_keyword']) ? $data['focus_keyword'] : (isset($data['topic']) ? $data['topic'] : $title),
            'meta_description' => wp_strip_all_tags($meta_description),
            'seo_title'        => isset($data['seo_title']) ? $data['seo_title'] : $title,
        );

        /**
         * Filter hook: allow third-parties to modify SEO metadata before it is saved.
         *
         * The following parameters are passed to callbacks attached to the
         * {@see 'aips_post_seo_metadata'} filter.
         *
         * @param array  $seo_data  SEO metadata array passed to the filter callback.
         * @param int    $post_id   The post ID passed to the filter callback.
         * @param object $template  Template object passed to the filter callback.
         */
        $seo_data = apply_filters('aips_post_seo_metadata', $seo_data, $post_id, $template);

        $this->apply_seo_metadata($post_id, $seo_data);

        return $post_id;
    }

    /**
     * Ensure the post title is unique across existing posts.
     *
     * Uses an exact-title check and appends numeric suffixes when needed
     * (for example, "My Title (2)"). This acts as a final safety net in case
     * upstream generation returns a repeated title.
     *
     * @param string $title     Candidate post title.
     * @param string $post_type Post type to check against.
     * @param int    $replaces_post_id Post that the new one replaces, whose title may be reused.
     * @return string Unique title.
     */
    private function ensure_unique_post_title($title, $post_type = 'post', $replaces_post_id = 0) {
        $base_title = trim(sanitize_text_field((string) $title));

        if ($base_title === '') {
            $base_title = __('AI Generated Post', 'ai-post-scheduler');
        }

        $candidate = $base_title;
        $suffix = 2;

        while ($this->post_title_exists($candidate, $post_type, $replaces_post_id)) {
            $candidate = sprintf('%s (%d)', $base_title, $suffix);
            $suffix++;

            if ($suffix > 50) {
                $candidate = sprintf('%s (%s)', $base_title, AIPS_DateTime::now()->toDisplay('YmdHis'));
                break;
            }
        }

        return $candidate;
    }

    /**
     * Check whether an exact title already exists for a post type.
     *
     * @param string $title     Exact title to check.
     * @param string $post_type Post type.
     * @param int    $exclude_post_id Post to ignore.
     * @return bool True when a matching title exists.
     */
    private function post_title_exists($title, $post_type = 'post', $exclude_post_id = 0) {
        return $this->get_insights_repo()->post_title_exists((string) $title, (string) $post_type, (int) $exclude_post_id);
    }

    /**
     * Set the featured image for a post.
     *
     * @param int $post_id         Post ID.
     * @param int $attachment_id   Attachment ID of the image.
     * @return bool|WP_Error True on success, false or WP_Error on failure.
     */
    public function set_featured_image($post_id, $attachment_id) {
        if (empty($post_id) || empty($attachment_id)) {
            return false;
        }
        return set_post_thumbnail($post_id, $attachment_id);
    }

    /**
     * Force an existing post's status to a specific value, bypassing whatever
     * status the template/context originally specified. Used by the generator
     * to downgrade a post to 'draft' after the fact when the featured image
     * fails post-creation.
     *
     * @param int    $post_id     Post ID.
     * @param string $post_status New post status (e.g. 'draft').
     * @return int|WP_Error Post ID on success, WP_Error on failure.
     */
    public function force_post_status($post_id, $post_status) {
        $post_id = absint($post_id);
        if (!$post_id) {
            return new WP_Error('invalid_post_id', __('A valid post ID is required to update post status.', 'ai-post-scheduler'));
        }

        return wp_update_post(
            array(
                'ID'          => $post_id,
                'post_status' => $post_status,
            ),
            true
        );
    }

    /**
     * Apply SEO metadata (Yoast and RankMath) to the created post.
     *
     * @param int   $post_id  Post ID.
     * @param array $seo_data {
     *     SEO data used to populate plugin-specific meta fields.
     *
     *     @type string $focus_keyword    Primary keyword/keyphrase.
     *     @type string $meta_description Meta description text.
     *     @type string $seo_title        SEO title override.
     * }
     * @return void
     */
    private function apply_seo_metadata($post_id, $seo_data) {
        if (empty($post_id)) {
            return;
        }

        $yoast_active = $this->is_yoast_active();
        $rank_math_active = $this->is_rank_math_active();

        if (!$yoast_active && !$rank_math_active) {
            return;
        }

        $focus_keyword = isset($seo_data['focus_keyword']) ? sanitize_text_field($seo_data['focus_keyword']) : '';
        $seo_title = isset($seo_data['seo_title']) ? sanitize_text_field($seo_data['seo_title']) : '';
        $meta_description = isset($seo_data['meta_description']) ? $this->sanitize_meta_description($seo_data['meta_description']) : '';

        if (!empty($focus_keyword)) {
            // Yoast SEO focus keyword support (legacy and current keyphrase fields).
            if ($yoast_active) {
                update_post_meta($post_id, '_yoast_wpseo_focuskw', wp_slash($focus_keyword));
                update_post_meta($post_id, '_yoast_wpseo_focuskeyphrase', wp_slash($focus_keyword));
            }
            // RankMath focus keyword support.
            if ($rank_math_active) {
                update_post_meta($post_id, 'rank_math_focus_keyword', wp_slash($focus_keyword));
            }
        }

        if (!empty($meta_description)) {
            // Populate meta description for Yoast and RankMath for better SERP snippets.
            if ($yoast_active) {
                update_post_meta($post_id, '_yoast_wpseo_metadesc', wp_slash($meta_description));
            }
            if ($rank_math_active) {
                update_post_meta($post_id, 'rank_math_description', wp_slash($meta_description));
            }
        }

        if (!empty($seo_title)) {
            // Set SEO title overrides when available.
            if ($yoast_active) {
                update_post_meta($post_id, '_yoast_wpseo_title', wp_slash($seo_title));
            }
            if ($rank_math_active) {
                update_post_meta($post_id, 'rank_math_title', wp_slash($seo_title));
            }
        }
    }

    /**
     * Determine if Yoast SEO is active.
     *
     * @return bool True when Yoast SEO is installed and active.
     */
    private function is_yoast_active() {
        return defined('WPSEO_VERSION') || class_exists('WPSEO_Meta');
    }

    /**
     * Normalise a raw post_category value (from any source) to an array of
     * positive integer WP term IDs ready for wp_insert_post / wp_set_post_categories.
     *
     * Delegates to AIPS_Template_Data::parse_post_categories() as the canonical implementation.
     *
     * @param mixed $value Raw category value.
     * @return array<int>
     */
    private function normalise_post_categories( $value ): array {
        return AIPS_Template_Data::parse_post_categories( $value );
    }

    /**
     * Determine if Rank Math is active.
     *
     * @return bool True when Rank Math is installed and active.
     */
    private function is_rank_math_active() {
        return defined('RANK_MATH_VERSION') || class_exists('RankMath');
    }

    /**
     * Normalize and trim a meta description string for SEO plugins.
     *
     * @param string $description Raw description text.
     * @return string Sanitized description trimmed to 160 characters.
     */
    private function sanitize_meta_description($description) {
        $clean_description = sanitize_text_field($description);

        if (function_exists('mb_substr')) {
            return mb_substr($clean_description, 0, 160);
        }

        return substr($clean_description, 0, 160);
    }

    /**
     * Update per-component generation status metadata on a post.
     *
     * @param int   $post_id Post ID.
     * @param array|null $component_statuses Optional component status map.
     * @param bool|null  $generation_incomplete Optional explicit flag; when null, inferred from component statuses.
     * @return void
     */
    public function update_generation_status_meta($post_id, $component_statuses = null, $generation_incomplete = null) {
        if (empty($post_id)) {
            return;
        }

        $normalized_statuses = null;
        if (is_array($component_statuses)) {
            $normalized_statuses = array(
                'post_title'     => !empty($component_statuses['post_title']),
                'post_excerpt'   => !empty($component_statuses['post_excerpt']),
                'featured_image' => !empty($component_statuses['featured_image']),
                'post_content'   => !empty($component_statuses['post_content']),
            );
            if (array_key_exists('post_slug', $component_statuses)) {
                $normalized_statuses['post_slug'] = !empty($component_statuses['post_slug']);
            }

            // Only posts with content images track this component.
            if (array_key_exists('post_images', $component_statuses)) {
                $normalized_statuses['post_images'] = !empty($component_statuses['post_images']);
            }

            update_post_meta($post_id, self::META_GENERATION_COMPONENT_STATUSES, wp_json_encode($normalized_statuses));
        }

        if ($generation_incomplete === null && is_array($normalized_statuses)) {
            // Slug is optional: a missing slug falls back to WordPress's title slug
            // and must not mark an otherwise complete generation as incomplete.
            $required_statuses = $normalized_statuses;
            unset($required_statuses['post_slug']);
            $generation_incomplete = in_array(false, $required_statuses, true);
        }

        if ($generation_incomplete !== null) {
            update_post_meta($post_id, self::META_GENERATION_INCOMPLETE, $generation_incomplete ? 'true' : 'false');
        }

        $had_partial = ('true' === (string) $this->get_post_meta_value($post_id, self::META_GENERATION_HAD_PARTIAL));
        if (!$had_partial) {
            $existing_incomplete = ('true' === (string) $this->get_post_meta_value($post_id, self::META_GENERATION_INCOMPLETE));
            $had_partial = $existing_incomplete || (true === $generation_incomplete);
        }

        if ($had_partial) {
            update_post_meta($post_id, self::META_GENERATION_HAD_PARTIAL, 'true');
        }
    }

    /**
     * Reconcile generation status metadata using current persisted post values.
     *
     * @param int   $post_id   Post ID.
     * @param array $overrides Optional component status overrides keyed by post_title, post_excerpt,
     *                         post_content, featured_image, post_images, post_slug.
     * @return array|null Normalized component statuses or null when post not found.
     */
    public function reconcile_generation_status_meta_from_post($post_id, $overrides = array()) {
        $post_id = absint($post_id);
        if (!$post_id) {
            return null;
        }

        $post = get_post($post_id);
        if (!$post) {
            return null;
        }

        $existing_statuses = json_decode((string) $this->get_post_meta_value($post_id, self::META_GENERATION_COMPONENT_STATUSES), true);
        $has_thumbnail = !empty(get_post_thumbnail_id($post_id));

        $validator = new AIPS_Generation_Component_Validator();
        $placeholder_raw = $this->get_post_meta_value($post_id, self::META_PLACEHOLDER_COMPONENTS);
        $placeholder_components = is_string($placeholder_raw) && '' !== $placeholder_raw
            ? json_decode($placeholder_raw, true)
            : (is_array($placeholder_raw) ? $placeholder_raw : array());
        if (!is_array($placeholder_components)) {
            $placeholder_components = array();
        }

        $title_check = $validator->validate_title((string) $post->post_title, array('min_length' => 1));
        if ($title_check['valid']) {
            $placeholder_components = array_values(array_diff($placeholder_components, array('post_title', 'title')));
            if (empty($placeholder_components)) {
                delete_post_meta($post_id, self::META_PLACEHOLDER_COMPONENTS);
            } else {
                update_post_meta($post_id, self::META_PLACEHOLDER_COMPONENTS, wp_json_encode($placeholder_components));
            }
        } elseif (in_array($title_check['reason'], array('fallback_title', 'unresolved_placeholders'), true) && !in_array('post_title', $placeholder_components, true)) {
            $placeholder_components[] = 'post_title';
            update_post_meta($post_id, self::META_PLACEHOLDER_COMPONENTS, wp_json_encode($placeholder_components));
        }

        $excerpt_check = $validator->validate_excerpt((string) $post->post_excerpt, array(
            'title'      => (string) $post->post_title,
            'min_length' => 1,
        ));
        $content_check = $validator->validate_content((string) $post->post_content, array(
            'min_words'     => 1,
            'require_block' => false,
        ));
        $slug_check = $validator->validate_slug((string) $post->post_name);

        $component_statuses = array(
            'post_title' => $title_check['valid'],
            'post_excerpt' => $excerpt_check['valid'],
            'post_content' => $content_check['valid'],
            'featured_image' => $has_thumbnail,
            'post_slug' => $slug_check['valid'],
        );

        if (!$has_thumbnail && is_array($existing_statuses) && array_key_exists('featured_image', $existing_statuses)) {
            $component_statuses['featured_image'] = !empty($existing_statuses['featured_image']);
        }

        if (is_array($existing_statuses) && array_key_exists('post_images', $existing_statuses)) {
            $generated_images = (new AIPS_Post_Images_Generated_Repository())->get_by_post_id($post_id);
            // If the post was supposed to have content images but has no generated records in the database,
            // preserve the existing status to avoid falsely flagging legacy posts without content images as failed.
            if (empty($generated_images)) {
                $component_statuses['post_images'] = !empty($existing_statuses['post_images']);
            } else {
                $component_statuses['post_images'] = !in_array('failed', wp_list_pluck($generated_images, 'status'), true);
            }
        }

        $allowed_keys = array('post_title', 'post_excerpt', 'post_content', 'featured_image', 'post_images', 'post_slug');
        foreach ($allowed_keys as $key) {
            if (array_key_exists($key, $overrides)) {
                $component_statuses[$key] = (bool) $overrides[$key];
            }
        }

        $this->update_generation_status_meta($post_id, $component_statuses, null);

        return $component_statuses;
    }

    /**
     * Safely read a post meta value in both runtime and limited test environments.
     *
     * @param int    $post_id  Post ID.
     * @param string $meta_key Meta key.
     * @return mixed
     */
    private function get_post_meta_value($post_id, $meta_key) {
        if (function_exists('get_post_meta')) {
            return get_post_meta($post_id, $meta_key, true);
        }

        global $aips_test_meta;
        if (isset($aips_test_meta[$post_id]) && array_key_exists($meta_key, $aips_test_meta[$post_id])) {
            return $aips_test_meta[$post_id][$meta_key];
        }

        return '';
    }

    /**
     * Check whether a post already exists for a given schedule slot key.
     *
     * @param string $slot_key Slot key formatted as "<schedule_id>:<slot_time>:<index>".
     * @return bool
     */
    public function has_post_for_slot(string $slot_key): bool {
        return $this->get_post_id_for_slot($slot_key) > 0;
    }

    /**
     * Retrieve the post ID matching a given schedule slot key, or 0 if none exists.
     *
     * Queries `$wpdb->postmeta` joined with `$wpdb->posts` directly so custom
     * post types marked `exclude_from_search => true` and custom post statuses
     * are not skipped by `WP_Query('any')` or altered by `pre_get_posts` hooks.
     *
     * @param string $slot_key Slot key formatted as "<schedule_id>:<slot_time>:<index>".
     * @return int Post ID or 0.
     */
    public function get_post_id_for_slot(string $slot_key): int {
        if ('' === $slot_key) {
            return 0;
        }

        return $this->get_insights_repo()->get_post_id_by_meta_value(self::META_SCHEDULE_SLOT, $slot_key);
    }

    /**
     * Resolve the post insights repository lazily.
     *
     * @return AIPS_Post_Insights_Repository
     */
    private function get_insights_repo(): AIPS_Post_Insights_Repository {
        $container = AIPS_Container::get_instance();
        return $container->has(AIPS_Post_Insights_Repository::class)
            ? $container->make(AIPS_Post_Insights_Repository::class)
            : new AIPS_Post_Insights_Repository();
    }
}

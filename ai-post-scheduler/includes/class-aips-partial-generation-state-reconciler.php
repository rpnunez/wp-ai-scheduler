<?php
/**
 * Partial Generation State Reconciler
 *
 * Keeps partial-generation metadata in sync when posts are updated.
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
 * Class AIPS_Partial_Generation_State_Reconciler
 */
class AIPS_Partial_Generation_State_Reconciler {

	/**
	 * @var AIPS_Post_Manager
	 */
	private $post_manager;

	/**
	 * @var array<int, string> Last reconciled field signature per post in this request.
	 */
	private $reconciled_signatures = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->post_manager = new AIPS_Post_Manager();

		add_action('save_post', array($this, 'on_save_post'), 20, 3);
		add_action('wp_after_insert_post', array($this, 'on_after_insert_post'), 20, 4);
		add_action('aips_post_components_updated', array($this, 'on_post_components_updated'), 10, 3);
		add_action('aips_partial_generation_state_reconciled', array($this, 'sync_history_status'), 10, 2);
		add_action('admin_notices', array($this, 'render_placeholder_title_notice'));
	}

	/**
	 * Move the post's generation History row between completed and partial to
	 * match its reconciled component statuses.
	 *
	 * @param int   $post_id  Post ID.
	 * @param array $statuses Normalized component statuses.
	 * @return void
	 */
	public function sync_history_status($post_id, $statuses) {
		if (!is_array($statuses) || empty($statuses) || !class_exists('AIPS_History_Repository')) {
			return;
		}

		// A missing slug is optional. Drafts often have an empty post_name, and that
		// must not flip an otherwise complete generation run back to partial.
		$required_statuses = $statuses;
		unset($required_statuses['post_slug']);

		AIPS_History_Maintenance_Repository::instance()->sync_generation_status_for_post(
			absint($post_id),
			in_array(false, $required_statuses, true)
		);
	}

	/**
	 * Reconcile metadata after post updates.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @param bool    $update  Whether this is an existing post being updated.
	 * @return void
	 */
	public function on_save_post($post_id, $post, $update) {
		$this->reconcile_from_post_object($post_id, $post, $update, 'save_post');
	}

	/**
	 * Reconcile metadata after the post has been fully inserted/updated.
	 *
	 * This fires later than save_post and catches the plain Edit Post screen
	 * after WordPress has persisted the final post state.
	 *
	 * @param int     $post_id      Post ID.
	 * @param WP_Post $post         Post object.
	 * @param bool    $update       Whether this is an existing post being updated.
	 * @param WP_Post|null $post_before Previous post object when available.
	 * @return void
	 */
	public function on_after_insert_post($post_id, $post, $update, $post_before = null) {
		$this->reconcile_from_post_object($post_id, $post, $update, 'wp_after_insert_post');
	}

	/**
	 * Reconcile metadata after AI Edit component saves.
	 *
	 * @param int   $post_id            Post ID.
	 * @param array $updated_components Updated component names (title/excerpt/content/featured_image).
	 * @param array $components         Raw component payload from request.
	 * @return void
	 */
	public function on_post_components_updated($post_id, $updated_components, $components) {
		$post_id = absint($post_id);
		if (!$post_id) {
			return;
		}

		$updated_components = is_array($updated_components) ? $updated_components : array();
		$components = is_array($components) ? $components : array();

		$overrides = array();
		$validator = new AIPS_Generation_Component_Validator();

		if (in_array('title', $updated_components, true) && array_key_exists('title', $components)) {
			$title_check = $validator->validate_title((string) $components['title'], array('min_length' => 1));
			$overrides['post_title'] = $title_check['valid'];
		}

		if (in_array('excerpt', $updated_components, true) && array_key_exists('excerpt', $components)) {
			$excerpt_options = array('min_length' => 1);
			if (array_key_exists('title', $components)) {
				$excerpt_options['title'] = (string) $components['title'];
			} elseif (function_exists('get_post_field')) {
				$excerpt_options['title'] = (string) get_post_field('post_title', $post_id);
			}
			$excerpt_check = $validator->validate_excerpt((string) $components['excerpt'], $excerpt_options);
			$overrides['post_excerpt'] = $excerpt_check['valid'];
		}

		if (in_array('content', $updated_components, true) && array_key_exists('content', $components)) {
			$content_check = $validator->validate_content((string) $components['content'], array(
				'min_words'     => 1,
				'require_block' => false,
			));
			$overrides['post_content'] = $content_check['valid'];
		}

		if (array_key_exists('featured_image_id', $components)) {
			$overrides['featured_image'] = absint($components['featured_image_id']) > 0;
		}

		if (in_array('slug', $updated_components, true)) {
			// Reconcile post slug: if the caller supplied a new slug value in $components, verify that it is non-empty;
			// otherwise inspect the persisted WordPress post entity to confirm a non-empty post_name exists.
			if (array_key_exists('slug', $components)) {
				$overrides['post_slug'] = $validator->validate_slug((string) $components['slug'])['valid'];
			} else {
				$post = get_post($post_id);
				$overrides['post_slug'] = $post && $validator->validate_slug((string) $post->post_name)['valid'];
			}
		}

		$has_post_images_update = in_array('post_images', $updated_components, true);
		if (!$has_post_images_update && class_exists('AIPS_Component_Regeneration_Service')) {
			foreach ($updated_components as $comp) {
				if (AIPS_Component_Regeneration_Service::post_image_id_from_component($comp) > 0) {
					$has_post_images_update = true;
					break;
				}
			}
		}

		if ($has_post_images_update) {
			// Reconcile post content images: updates can originate from a full-post image regeneration ('post_images')
			// or an individual image regeneration ('post_image_{id}'). In either case, query all generated image records
			// for this post: if no image remains with 'failed' status, the component status is considered complete.
			$generated_images = (new AIPS_Post_Images_Generated_Repository())->get_by_post_id($post_id);
			if (!empty($generated_images)) {
				$overrides['post_images'] = !in_array('failed', wp_list_pluck($generated_images, 'status'), true);
			}
		}

		unset($this->reconciled_signatures[$post_id]);

		$statuses = $this->post_manager->reconcile_generation_status_meta_from_post($post_id, $overrides);
		if (is_array($statuses)) {
			do_action('aips_partial_generation_state_reconciled', $post_id, $statuses, 'aips_post_components_updated');
		}
	}

	/**
	 * Reconcile partial-generation metadata for a post object when it is eligible.
	 *
	 * @param int        $post_id  Post ID.
	 * @param WP_Post    $post     Post object.
	 * @param bool       $update   Whether this is an existing post being updated.
	 * @param string     $source   Action source used in the reconciliation hook.
	 * @return void
	 */
	private function reconcile_from_post_object($post_id, $post, $update, $source) {
		$post_id = absint($post_id);
		if (!$update || empty($post_id) || !$post) {
			return;
		}

		if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
			return;
		}

		$has_generation_meta_keys = metadata_exists('post', $post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES)
			|| metadata_exists('post', $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE)
			|| metadata_exists('post', $post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL);

		if (!$has_generation_meta_keys) {
			return;
		}

		// wp_update_post() fires save_post and then wp_after_insert_post for the same
		// post state. Reconciling is ~80 queries, so skip the second pass when the
		// fields it derives from (and the thumbnail) are unchanged since the first.
		$signature = md5(implode('|', array(
			(string) $post->post_title,
			(string) $post->post_content,
			(string) $post->post_excerpt,
			(string) $post->post_name,
			(string) $post->post_status,
			(string) get_post_thumbnail_id($post_id),
		)));
		if (isset($this->reconciled_signatures[$post_id]) && $this->reconciled_signatures[$post_id] === $signature) {
			return;
		}
		$this->reconciled_signatures[$post_id] = $signature;

		$statuses = $this->post_manager->reconcile_generation_status_meta_from_post($post_id);
		if (is_array($statuses)) {
			do_action('aips_partial_generation_state_reconciled', $post_id, $statuses, $source);
		}
	}

	/**
	 * Display an editor warning notice when the current post still has a
	 * placeholder title recorded in `_aips_placeholder_components`.
	 *
	 * @return void
	 */
	public function render_placeholder_title_notice() {
		if (!function_exists('get_current_screen')) {
			return;
		}
		$screen = get_current_screen();
		if (!$screen || 'post' !== $screen->base) {
			return;
		}
		$post_id = isset($_GET['post']) ? absint($_GET['post']) : 0;
		if (!$post_id || !current_user_can('edit_post', $post_id)) {
			return;
		}

		$raw = get_post_meta($post_id, AIPS_Post_Manager::META_PLACEHOLDER_COMPONENTS, true);
		$placeholders = is_string($raw) && '' !== $raw ? json_decode($raw, true) : (is_array($raw) ? $raw : array());
		if (!is_array($placeholders) || !in_array('post_title', $placeholders, true)) {
			return;
		}

		echo '<div class="notice notice-warning"><p>' . esc_html__('This post currently has a fallback placeholder title generated during a failed AI title turn. Please update or regenerate the title before publishing.', 'ai-post-scheduler') . '</p></div>';
	}
}

<?php
/**
 * Authors Controller
 *
 * Handles AJAX requests for author management.
 *
 * @package AI_Post_Scheduler
 * @since 1.8.0
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Authors_Controller
 *
 * Manages AJAX endpoints for author CRUD operations.
 */
class AIPS_Authors_Controller {

	/**
	 * @var self|null Singleton instance.
	 */
	private static $instance = null;

	/**
	 * Get the shared singleton instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * @var AIPS_Authors_Repository Repository for authors
	 */
	private $repository;
	
	/**
	 * @var AIPS_Author_Topics_Repository Repository for topics
	 */
	private $topics_repository;
	
	/**
	 * @var AIPS_Author_Topic_Logs_Repository Repository for logs
	 */
	private $logs_repository;
	
	/**
	 * @var AIPS_Feedback_Repository Repository for feedback
	 */
	private $feedback_repository;
	
	/**
	 * @var AIPS_Author_Topics_Scheduler Topics scheduler
	 */
	private $topics_scheduler;

	/**
	 * @var AIPS_Notifications Notifications service
	 */
	private $notifications;

	/**
	 * Initialize the controller.
	 */
	public function __construct() {
		$this->repository = new AIPS_Authors_Repository();
		$this->topics_repository = new AIPS_Author_Topics_Repository();
		$this->logs_repository = new AIPS_Author_Topic_Logs_Repository();
		$this->feedback_repository = new AIPS_Feedback_Repository();
		$this->topics_scheduler = new AIPS_Author_Topics_Scheduler();
		$this->notifications = new AIPS_Notifications();
		
		// Register AJAX endpoints
		add_action('wp_ajax_aips_save_author', array($this, 'ajax_save_author'));
		add_action('wp_ajax_aips_delete_author', array($this, 'ajax_delete_author'));
		add_action('wp_ajax_aips_get_author', array($this, 'ajax_get_author'));
		add_action('wp_ajax_aips_get_author_topics', array($this, 'ajax_get_author_topics'));
		add_action('wp_ajax_aips_get_author_posts', array($this, 'ajax_get_author_posts'));
		add_action('wp_ajax_aips_get_author_feedback', array($this, 'ajax_get_author_feedback'));
		add_action('wp_ajax_aips_generate_topics_now', array($this, 'ajax_generate_topics_now'));
		add_action('wp_ajax_aips_get_topic_posts', array($this, 'ajax_get_topic_posts'));
		add_action('wp_ajax_aips_suggest_authors', array($this, 'ajax_suggest_authors'));
	}
	
	/**
	 * AJAX handler for saving an author.
	 */
	public function ajax_save_author() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		// Sanitize and validate input
		$author_id = isset($_POST['author_id']) ? absint($_POST['author_id']) : 0;
		$name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
		$field_niche = isset($_POST['field_niche']) ? sanitize_text_field(wp_unslash($_POST['field_niche'])) : '';
		
		if (empty($name) || empty($field_niche)) {
			AIPS_Ajax_Response::error(__('Name and Field/Niche are required.', 'ai-post-scheduler'));
		}
		
		// Build author data
		$data = array(
			'name' => $name,
			'field_niche' => $field_niche,
			'description' => isset($_POST['description']) ? sanitize_textarea_field(wp_unslash($_POST['description'])) : '',
			'keywords' => isset($_POST['keywords']) ? sanitize_text_field(wp_unslash($_POST['keywords'])) : '',
			'details' => isset($_POST['details']) ? sanitize_textarea_field(wp_unslash($_POST['details'])) : '',
			'article_structure_id' => !empty($_POST['article_structure_id']) ? absint($_POST['article_structure_id']) : null,
			'topic_generation_prompt' => isset($_POST['topic_generation_prompt']) ? sanitize_textarea_field(wp_unslash($_POST['topic_generation_prompt'])) : '',
			'topic_generation_frequency' => isset($_POST['topic_generation_frequency']) ? sanitize_text_field(wp_unslash($_POST['topic_generation_frequency'])) : 'weekly',
			'topic_generation_quantity' => isset($_POST['topic_generation_quantity']) ? absint($_POST['topic_generation_quantity']) : 5,
			'post_generation_frequency' => isset($_POST['post_generation_frequency']) ? sanitize_text_field(wp_unslash($_POST['post_generation_frequency'])) : 'daily',
			'post_status' => isset($_POST['post_status']) ? sanitize_text_field(wp_unslash($_POST['post_status'])) : 'draft',
			'post_category' => isset($_POST['post_category']) ? absint($_POST['post_category']) : null,
			'post_tags' => isset($_POST['post_tags']) ? sanitize_text_field(wp_unslash($_POST['post_tags'])) : '',
			'post_author' => isset($_POST['post_author']) ? absint($_POST['post_author']) : get_current_user_id(),
			'image_prompt' => isset($_POST['image_prompt']) ? wp_kses_post(wp_unslash($_POST['image_prompt'])) : '',
			'generate_featured_image' => isset($_POST['generate_featured_image']) ? 1 : 0,
			'generate_slug' => isset($_POST['generate_slug']) ? 1 : 0,
			'slug_prompt' => isset($_POST['slug_prompt']) ? sanitize_textarea_field(wp_unslash($_POST['slug_prompt'])) : '',
			'featured_image_source' => (new AIPS_Post_Images_Service())->normalize_source(isset($_POST['featured_image_source']) ? wp_unslash($_POST['featured_image_source']) : 'ai_prompt'),
			'featured_image_unsplash_keywords' => isset($_POST['featured_image_unsplash_keywords']) ? sanitize_textarea_field(wp_unslash($_POST['featured_image_unsplash_keywords'])) : '',
			'featured_image_media_ids' => isset($_POST['featured_image_media_ids']) ? sanitize_text_field(wp_unslash($_POST['featured_image_media_ids'])) : '',
			'voice_tone' => isset($_POST['voice_tone']) ? sanitize_text_field(wp_unslash($_POST['voice_tone'])) : '',
			'writing_style' => isset($_POST['writing_style']) ? sanitize_text_field(wp_unslash($_POST['writing_style'])) : '',
			// New expanded author profile fields
			'target_audience' => isset($_POST['target_audience']) ? sanitize_text_field(wp_unslash($_POST['target_audience'])) : '',
			'expertise_level' => isset($_POST['expertise_level']) ? sanitize_text_field(wp_unslash($_POST['expertise_level'])) : '',
			'content_goals' => isset($_POST['content_goals']) ? sanitize_textarea_field(wp_unslash($_POST['content_goals'])) : '',
			'excluded_topics' => isset($_POST['excluded_topics']) ? sanitize_textarea_field(wp_unslash($_POST['excluded_topics'])) : '',
			'preferred_content_length' => isset($_POST['preferred_content_length']) ? sanitize_text_field(wp_unslash($_POST['preferred_content_length'])) : '',
			'language' => isset($_POST['language']) ? sanitize_text_field(wp_unslash($_POST['language'])) : 'en',
			'max_posts_per_topic' => isset($_POST['max_posts_per_topic']) ? max(1, absint($_POST['max_posts_per_topic'])) : 1,
			'manual_post_generation_quantity' => isset($_POST['manual_post_generation_quantity']) ? min(AIPS_Author_Post_Generator::MAX_POSTS_PER_RUN, max(1, absint($_POST['manual_post_generation_quantity']))) : 1,
			'scheduled_post_generation_quantity' => isset($_POST['scheduled_post_generation_quantity']) ? min(AIPS_Author_Post_Generator::MAX_POSTS_PER_RUN, max(1, absint($_POST['scheduled_post_generation_quantity']))) : 1,
			// Source group fields
			'include_sources' => isset($_POST['include_sources']) && filter_var(wp_unslash($_POST['include_sources']), FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
			'affiliate_links_enabled' => isset($_POST['affiliate_links_enabled']) && filter_var(wp_unslash($_POST['affiliate_links_enabled']), FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
			'affiliate_link_override_id' => isset($_POST['affiliate_link_override_id']) ? absint($_POST['affiliate_link_override_id']) : 0,
			'source_group_ids' => isset($_POST['source_group_ids']) && is_array($_POST['source_group_ids'])
				? wp_json_encode(array_map('absint', $_POST['source_group_ids']))
				: wp_json_encode(array()),
			// Topic auto-approval configuration
			'topic_auto_approval_mode' => isset($_POST['topic_auto_approval_mode']) && in_array($_POST['topic_auto_approval_mode'], array('inherit', 'manual', 'all', 'score', 'similarity'), true) ? sanitize_text_field(wp_unslash($_POST['topic_auto_approval_mode'])) : 'inherit',
			'topic_auto_approval_min_score' => isset($_POST['topic_auto_approval_min_score']) ? max(1, min(100, absint($_POST['topic_auto_approval_min_score']))) : 70,
			'topic_auto_approval_min_relevance' => isset($_POST['topic_auto_approval_min_relevance']) ? max(1, min(100, absint($_POST['topic_auto_approval_min_relevance']))) : 65,
			'topic_auto_approval_max_similarity' => isset($_POST['topic_auto_approval_max_similarity']) ? max(0.50, min(0.99, (float) wp_unslash($_POST['topic_auto_approval_max_similarity']))) : 0.85,
			'topic_auto_approval_fallback' => isset($_POST['topic_auto_approval_fallback']) && in_array($_POST['topic_auto_approval_fallback'], array('smart_split', 'pending', 'rejected'), true) ? sanitize_text_field(wp_unslash($_POST['topic_auto_approval_fallback'])) : 'smart_split',
			'is_active' => isset($_POST['is_active']) ? 1 : 0,
		);
		if (isset($_POST['feedback_enabled'])) {
			$data['feedback_enabled'] = AIPS_Post_Feedback_Settings::sanitize_enabled(sanitize_text_field(wp_unslash($_POST['feedback_enabled'])));
			$feedback_config = AIPS_Post_Feedback_Settings::sanitize_config(isset($_POST['feedback_config']) ? $_POST['feedback_config'] : array());
			$data['feedback_config'] = empty($feedback_config) ? null : wp_json_encode($feedback_config);
		}
		
		if ($data['include_sources'] && empty(array_filter(json_decode($data['source_group_ids'], true)))) {
			AIPS_Ajax_Response::error(__('Select at least one source group when sources are enabled.', 'ai-post-scheduler'));
		}

		// Set initial run times to now so first execution is not skipped
		if (!$author_id) {
			$now = AIPS_DateTime::now()->timestamp();
			$data['topic_generation_next_run'] = $now;
			$data['post_generation_next_run'] = $now;
		}
		
		// Save or update
		if ($author_id) {
			$result = $this->repository->update($author_id, $data);
			$id = $author_id;
		} else {
			$id = $this->repository->create($data);
			$result = $id !== false;
		}
		
		$this->record_author_event($author_id ? AIPS_History_Event_Type::AUTHOR_UPDATED : AIPS_History_Event_Type::AUTHOR_CREATED, (int) $id, $name, (bool) $result);
		if ($result) {
			$post_images_repo = new AIPS_Post_Images_Repository();
			$submitted_post_images = isset($_POST['author_post_images']) ? $_POST['author_post_images'] : (isset($_POST['post_images']) ? $_POST['post_images'] : array());
			$author_post_images = (new AIPS_Post_Images_Service())->normalize_submitted_rows($submitted_post_images);
			$post_images_repo->sync_for_entity('author', $id, $author_post_images, 'content');

			AIPS_Ajax_Response::success(array(
				'message' => __('Author saved successfully.', 'ai-post-scheduler'),
				'author_id' => $id
			));
		} else {
			AIPS_Ajax_Response::error(__('Failed to save author.', 'ai-post-scheduler'));
		}
	}
	
	/**
	 * Record an author create/update/delete in History.
	 *
	 * @param string $event_type  AIPS_History_Event_Type author constant.
	 * @param int    $author_id   Author ID.
	 * @param string $author_name Author name (may be empty).
	 * @param bool   $success     Whether the operation succeeded.
	 * @return void
	 */
	private function record_author_event($event_type, $author_id, $author_name, $success) {
		$verbs = array(
			AIPS_History_Event_Type::AUTHOR_CREATED => array(__('created', 'ai-post-scheduler'), __('create', 'ai-post-scheduler')),
			AIPS_History_Event_Type::AUTHOR_UPDATED => array(__('updated', 'ai-post-scheduler'), __('update', 'ai-post-scheduler')),
			AIPS_History_Event_Type::AUTHOR_DELETED => array(__('deleted', 'ai-post-scheduler'), __('delete', 'ai-post-scheduler')),
		);
		$verb = isset($verbs[$event_type]) ? $verbs[$event_type] : array($event_type, $event_type);

		AIPS_History_Event_Recorder::instance()->record_entity_change(
			$event_type,
			'author_lifecycle',
			AIPS_History_Subject::TYPE_AUTHOR,
			$author_id,
			$author_name,
			$success,
			__('Author', 'ai-post-scheduler'),
			$verb[0],
			$verb[1]
		);
	}

	/**
	 * AJAX handler for deleting an author.

	 */
	public function ajax_delete_author() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$author_id = isset($_POST['author_id']) ? absint($_POST['author_id']) : 0;
		
		if (!$author_id) {
			AIPS_Ajax_Response::error(__('Invalid author ID.', 'ai-post-scheduler'));
		}
		
		$author_for_history = $this->repository->get_by_id($author_id);

		// Delete child records first to avoid orphaned records

		// Get all topic IDs for this author via repository
		$topics    = $this->topics_repository->get_by_author($author_id);
		$topic_ids = array_map(function ($t) { return (int) $t->id; }, $topics);

		// Delete logs for these topics via repository
		if (!empty($topic_ids)) {
			$this->logs_repository->delete_by_topic_ids($topic_ids);
		}

		// Delete topics via repository
		$this->topics_repository->delete_by_author($author_id);
		
		// Delete image configuration via repository
		(new AIPS_Post_Images_Repository())->delete_for_entity('author', $author_id);

		// Delete author
		$result = $this->repository->delete($author_id);
		$this->record_author_event(AIPS_History_Event_Type::AUTHOR_DELETED, $author_id, ($author_for_history && !empty($author_for_history->name)) ? (string) $author_for_history->name : '', (bool) $result);
		
		if ($result) {
			AIPS_Ajax_Response::success(array(), __('Author deleted successfully.', 'ai-post-scheduler'));
		} else {
			AIPS_Ajax_Response::error(__('Failed to delete author.', 'ai-post-scheduler'));
		}
	}
	
	/**
	 * AJAX handler for getting an author.
	 */
	public function ajax_get_author() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$author_id = isset($_POST['author_id']) ? absint($_POST['author_id']) : 0;
		
		if (!$author_id) {
			AIPS_Ajax_Response::error(__('Invalid author ID.', 'ai-post-scheduler'));
		}
		
		$author = $this->repository->get_by_id($author_id);
		
		if ($author) {
			$post_images_repo = new AIPS_Post_Images_Repository();
			$author->post_images = $post_images_repo->get_content_images_for_entity('author', $author_id);
			AIPS_Ajax_Response::success(array('author' => $author));
		} else {
			AIPS_Ajax_Response::error(__('Author not found.', 'ai-post-scheduler'));
		}
	}
	
	/**
	 * AJAX handler for getting author topics.
	 */
	public function ajax_get_author_topics() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$author_id = isset($_POST['author_id']) ? absint($_POST['author_id']) : 0;
		$status = isset($_POST['status']) ? sanitize_text_field(wp_unslash($_POST['status'])) : null;
		
		if (!$author_id) {
			AIPS_Ajax_Response::error(__('Invalid author ID.', 'ai-post-scheduler'));
		}
		
		// Tabs use the same mutually exclusive buckets as the status counts.
		if (in_array($status, array('pending', 'approved', 'rejected', 'posts_generated', 'needs_attention'), true)) {
			$topics = $this->topics_repository->get_by_author_bucket($author_id, $status);
		} else {
			$topics = $this->topics_repository->get_by_author($author_id, $status);
		}
		$status_counts = $this->topics_repository->get_status_counts($author_id);
		$topic_ids = array();
		foreach ($topics as $topic) {
			$topic_ids[] = (int) $topic->id;
		}
		$latest_feedback_by_topic = $this->feedback_repository->get_latest_by_topics($topic_ids);
		
		// Add post count and latest feedback summary to each topic.
		foreach ($topics as &$topic) {
			$logs = $this->logs_repository->get_by_topic($topic->id);
			$post_count = 0;
			$topic->post_generated_at = null;
			foreach ($logs as $log) {
				if ($log->action === 'post_generated' && $log->post_id) {
					$post_count++;
					if (null === $topic->post_generated_at && isset($log->created_at)) {
						$topic->post_generated_at = absint($log->created_at);
					}
				}
			}
			$topic->post_count = $post_count;
			
			$topic->last_feedback = null;
			if (isset($latest_feedback_by_topic[(int) $topic->id])) {
				$feedback = $latest_feedback_by_topic[(int) $topic->id];
				$topic->last_feedback = array(
					'action' => $feedback->action,
					'reason_category' => $feedback->reason_category,
					'reason' => $feedback->reason,
					'created_at' => $feedback->created_at,
				);
			}
			
			$topic->potential_duplicate = false;
			$topic->duplicate_match = '';
			if (!empty($topic->metadata)) {
				$metadata = json_decode($topic->metadata, true);
				if (is_array($metadata) && !empty($metadata['potential_duplicate'])) {
					$topic->potential_duplicate = true;
					$topic->duplicate_match = isset($metadata['duplicate_match']) ? (string) $metadata['duplicate_match'] : '';
				}
			}
		}
		unset($topic);
		
		AIPS_Ajax_Response::success(array(
			'topics' => $topics,
			'status_counts' => $status_counts
		));
	}

	/**
	 * AJAX handler for getting author generated posts.
	 */
	public function ajax_get_author_posts() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$author_id = isset($_POST['author_id']) ? absint($_POST['author_id']) : 0;
		
		if (!$author_id) {
			AIPS_Ajax_Response::error(__('Invalid author ID.', 'ai-post-scheduler'));
		}
		
		$posts = $this->logs_repository->get_generated_posts_by_author($author_id);
		
		// Pre-fetch post caches to avoid N+1 queries
		$post_ids = array();
		foreach ($posts as $post) {
			if ($post->post_id) {
				$post_ids[] = (int) $post->post_id;
			}
		}
		if (!empty($post_ids) && function_exists('_prime_post_caches')) {
			_prime_post_caches(array_unique($post_ids), false, true);
		}

		// Enrich with WordPress post data
		$post_ids = array();
		foreach ($posts as $post) {
			if ($post->post_id) {
				$post_ids[] = (int) $post->post_id;
			}
		}

		if (!empty($post_ids) && function_exists('_prime_post_caches')) {
			_prime_post_caches(array_unique($post_ids), false, true);
		}

		foreach ($posts as &$post) {
			if ($post->post_id) {
				$wp_post = get_post($post->post_id);
				if ($wp_post) {
					$post->post_title = $wp_post->post_title;
					$post->post_status = $wp_post->post_status;
					$post->post_url = esc_url_raw(get_permalink($wp_post->ID));
					$post->edit_url = esc_url_raw(get_edit_post_link($wp_post->ID, 'raw'));
				}
			}
		}
		
		AIPS_Ajax_Response::success(array('posts' => $posts));
	}
	
	/**
	 * AJAX handler for manually generating topics now.
	 */
	public function ajax_generate_topics_now() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$author_id = isset($_POST['author_id']) ? absint($_POST['author_id']) : 0;
		
		if (!$author_id) {
			AIPS_Ajax_Response::error(__('Invalid author ID.', 'ai-post-scheduler'));
		}
		
		$apply_auto_approval = !isset($_POST['apply_auto_approval']) || filter_var(wp_unslash($_POST['apply_auto_approval']), FILTER_VALIDATE_BOOLEAN);
		$result = $this->topics_scheduler->generate_now($author_id, true, $apply_auto_approval);

		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error(array('message' => $result->get_error_message()));
		}

		// Create admin bar notification for manual topic generation
		$topics_count = is_array($result) ? count($result) : 0;
		$author       = $this->repository->get_by_id($author_id);
		if ($author && is_array($result)) {
			$this->notifications->author_topics_generated($author->name, $topics_count, $author_id);
		}

		/* translators: %d: number of generated topics */
		$message = sprintf(_n('%d topic generated', '%d topics generated', $topics_count, 'ai-post-scheduler'), $topics_count);

		AIPS_Ajax_Response::success(array(
			'message'           => $message,
			'topics_count'      => $topics_count,
			'author_id'         => $author_id,
			'author_topics_url' => AIPS_Admin_Menu_Helper::get_page_url('author_topics', array('author_id' => $author_id)),
			'topics'            => $result,
		));
	}
	
	/**
	 * AJAX handler for getting author feedback.
	 */
	public function ajax_get_author_feedback() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$author_id = isset($_POST['author_id']) ? absint($_POST['author_id']) : 0;
		
		if (!$author_id) {
			AIPS_Ajax_Response::error(__('Invalid author ID.', 'ai-post-scheduler'));
		}
		
		$feedback = $this->feedback_repository->get_by_author($author_id);
		
		// Get user display names
		foreach ($feedback as $item) {
			if ($item->user_id) {
				$user = get_userdata($item->user_id);
				$item->user_name = $user ? $user->display_name : __('Unknown', 'ai-post-scheduler');
			} else {
				$item->user_name = __('System', 'ai-post-scheduler');
			}
		}
		
		AIPS_Ajax_Response::success(array('feedback' => $feedback));
	}
	
	/**
	 * AJAX handler for getting posts associated with a specific topic.
	 */
	public function ajax_get_topic_posts() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$topic_id = isset($_POST['topic_id']) ? absint($_POST['topic_id']) : 0;
		
		if (!$topic_id) {
			AIPS_Ajax_Response::error(__('Invalid topic ID.', 'ai-post-scheduler'));
		}
		
		// Get the topic details
		$topic = $this->topics_repository->get_by_id($topic_id);
		
		if (!$topic) {
			AIPS_Ajax_Response::error(__('Topic not found.', 'ai-post-scheduler'));
		}
		
		// Get logs for this topic (UI display only — capped at 200 entries).
		$logs = $this->logs_repository->get_by_topic($topic_id, 200);
		
		// Pre-fetch post caches to avoid N+1 queries
		$post_ids = array();
		foreach ($logs as $log) {
			if ($log->action === 'post_generated' && $log->post_id) {
				$post_ids[] = (int) $log->post_id;
			}
		}
    
		if (!empty($post_ids) && function_exists('_prime_post_caches')) {
			_prime_post_caches(array_unique($post_ids), false, true);
		}

		$posts = array();
		foreach ($logs as $log) {
			// Only include post_generated logs with valid post IDs.
			if ($log->action === 'post_generated' && $log->post_id) {
				$wp_post = get_post($log->post_id);
				if ($wp_post) {
					$view_url = 'publish' === $wp_post->post_status
						? get_permalink($wp_post->ID)
						: get_preview_post_link($wp_post->ID);

					$posts[] = array(
						'post_id' => $log->post_id,
						'post_title' => $wp_post->post_title,
						'post_status' => $wp_post->post_status,
						'post_excerpt' => wp_strip_all_tags(get_the_excerpt($wp_post->ID)),
						'featured_image_url' => esc_url_raw((string) get_the_post_thumbnail_url($wp_post->ID, 'medium')),
						'date_generated' => $log->created_at,
						'date_published' => $wp_post->post_status === 'publish' ? $wp_post->post_date : null,
						'post_url' => $view_url ? esc_url_raw($view_url) : '',
						'edit_url' => esc_url_raw(get_edit_post_link($wp_post->ID, 'raw'))
					);
				}
			}
		}
		
		AIPS_Ajax_Response::success(array(
			'topic' => $topic,
			'posts' => $posts
		));
	}

	/**
	 * AJAX handler for generating AI-powered author profile suggestions.
	 *
	 * Accepts site context inputs and returns an array of suggested author
	 * profiles that the admin can review and import with one click.
	 */
	public function ajax_suggest_authors() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$site_niche      = isset($_POST['site_niche']) ? sanitize_text_field(wp_unslash($_POST['site_niche'])) : '';
		$target_audience = isset($_POST['target_audience']) ? sanitize_text_field(wp_unslash($_POST['target_audience'])) : '';
		$content_goals   = isset($_POST['content_goals']) ? sanitize_textarea_field(wp_unslash($_POST['content_goals'])) : '';
		$site_url        = isset($_POST['site_url']) ? esc_url_raw(wp_unslash($_POST['site_url'])) : '';
		$count           = isset($_POST['count']) ? absint($_POST['count']) : 3;

		if (empty($site_niche)) {
			AIPS_Ajax_Response::error(__('Site niche is required.', 'ai-post-scheduler'));
		}

		$service = new AIPS_Author_Suggestions_Service();
		$suggestions = $service->suggest_authors(array(
			'site_niche'      => $site_niche,
			'target_audience' => $target_audience,
			'content_goals'   => $content_goals,
			'site_url'        => $site_url,
		), $count);

		if (is_wp_error($suggestions)) {
			AIPS_Ajax_Response::error(array('message' => $suggestions->get_error_message()));
		}

		do_action('aips_author_suggestions_generated', array(
			'count'       => count($suggestions),
			'site_niche'  => $site_niche,
			'user_id'     => get_current_user_id(),
		));

		AIPS_Ajax_Response::success(array(
			'suggestions' => $suggestions,
			'message'     => sprintf(
				/* translators: %d: number of author suggestions generated */
				_n('%d author suggestion generated.', '%d author suggestions generated.', count($suggestions), 'ai-post-scheduler'),
				count($suggestions)
			),
		));
	}
}

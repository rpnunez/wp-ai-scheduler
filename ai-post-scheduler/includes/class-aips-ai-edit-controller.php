<?php
/**
 * AI Edit Controller
 *
 * Controller for the AI Edit feature that allows regeneration of individual
 * post components via modal interface.
 *
 * @package AI_Post_Scheduler
 * @since 2.0.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_AI_Edit_Controller
 *
 * Handles AJAX endpoints for fetching post components, regenerating them,
 * and saving changes back to WordPress posts.
 */
class AIPS_AI_Edit_Controller {
	
	/**
	 * @var AIPS_Component_Regeneration_Service Regeneration service
	 */
	private $service;

	/**
	 * @var AIPS_History_Repository_Interface
	 */
	private $history_repository;

	/**
	 * @var AIPS_Post_Manager
	 */
	private $post_manager;
	
	/**
	 * Constructor
	 *
	 * @param AIPS_Component_Regeneration_Service|null $service            Regeneration service.
	 * @param AIPS_History_Repository_Interface|null   $history_repository History repository.
	 */
	public function __construct($service = null, ?AIPS_History_Repository_Interface $history_repository = null) {
		$container = AIPS_Container::get_instance();
		$this->service            = $service ?: new AIPS_Component_Regeneration_Service();
		$this->history_repository = $history_repository ?: ($container->has(AIPS_History_Repository_Interface::class) ? $container->make(AIPS_History_Repository_Interface::class) : new AIPS_History_Repository());
		$this->post_manager       = new AIPS_Post_Manager();
		
		// Register AJAX endpoints
		add_action('wp_ajax_aips_get_post_components', array($this, 'ajax_get_post_components'));
		add_action('wp_ajax_aips_regenerate_component', array($this, 'ajax_regenerate_component'));
		add_action('wp_ajax_aips_regenerate_all_components', array($this, 'ajax_regenerate_all_components'));
		add_action('wp_ajax_aips_save_post_components', array($this, 'ajax_save_post_components'));
		add_action('wp_ajax_aips_get_component_revisions', array($this, 'ajax_get_component_revisions'));
		add_action('wp_ajax_aips_restore_component_revision', array($this, 'ajax_restore_component_revision'));
		add_action('wp_ajax_aips_reset_component_overrides', array($this, 'ajax_reset_component_overrides'));
		add_action('wp_ajax_aips_universal_ai_edit', array($this, 'ajax_universal_ai_edit'));
		add_action('wp_ajax_aips_get_editable_components', array($this, 'ajax_get_editable_components'));
	}
	
	/**
	 * AJAX handler: Get post components
	 *
	 * Fetches all components of a post along with its generation context.
	 */
	public function ajax_get_post_components() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('edit_posts')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
		$history_id = isset($_POST['history_id']) ? absint($_POST['history_id']) : 0;
		
		if (!$post_id) {
			AIPS_Ajax_Response::error(__('Invalid request.', 'ai-post-scheduler'));
		}

		// Check access before anything below can write a history row for this post.
		if (!current_user_can('edit_post', $post_id)) {
			AIPS_Ajax_Response::error(__('You do not have permission to edit this post.', 'ai-post-scheduler'));
		}

		if (!$history_id) {
			$history_record = $this->history_repository->get_by_post_id($post_id);
			if (is_object($history_record) && !empty($history_record->id)) {
				$history_id = absint($history_record->id);
			} else {
				$history_container = AIPS_History_Container::resolve_or_create($this->history_repository, $post_id, 0);
				if (!is_wp_error($history_container) && $history_container->get_id()) {
					$history_id = $history_container->get_id();
				} else {
					AIPS_Ajax_Response::error(__('Invalid request.', 'ai-post-scheduler'));
				}
			}
		}

		// Get the post
		$post = get_post($post_id);
		if (!$post) {
			AIPS_Ajax_Response::error(__('Post not found.', 'ai-post-scheduler'));
		}
		
		// Get generation context
		$context = $this->service->get_generation_context($history_id);
		if (is_wp_error($context)) {
			$this->log_wp_error($context, __METHOD__);
			AIPS_Ajax_Response::error(__('Failed to retrieve generation context.', 'ai-post-scheduler'));
		}

		// Ensure the history context belongs to the requested post
		if (!$this->history_context_matches_post($context, $post_id)) {
			AIPS_Ajax_Response::error(__('Invalid history context for this post.', 'ai-post-scheduler'));
		}
		
		// Get featured image
		$featured_image_id = get_post_thumbnail_id($post_id);
		$featured_image_url = $featured_image_id ? wp_get_attachment_url($featured_image_id) : '';
		
		// Build context display based on context type
		$context_display = array(
			'type' => $context['context_type'],
			'name' => $context['context_name'],
		);
		
		// Add specific details based on context type
		if ($context['context_type'] === 'template') {
			$generation_context = $context['generation_context'];
			$context_display['template_name'] = $generation_context->get_name();
			$context_display['author_name'] = __('N/A', 'ai-post-scheduler'); // Templates don't have authors
			$context_display['topic_title'] = $generation_context->get_topic() ? $generation_context->get_topic() : __('N/A', 'ai-post-scheduler');
		} elseif ($context['context_type'] === 'topic') {
			$generation_context = $context['generation_context'];
			$author = $generation_context->get_author();
			$topic = $generation_context->get_topic_object();
			$context_display['template_name'] = __('N/A', 'ai-post-scheduler'); // Topic contexts don't use templates
			$context_display['author_name'] = $author->name;
			$context_display['topic_title'] = $topic->topic_title;
		}
		
		// Build response
		$response = array(
			'post_id' => $post_id,
			'history_id' => $history_id,
			'context' => $context_display,
			'components' => array(
				'title' => array(
					'value' => $post->post_title,
				),
				'excerpt' => array(
					'value' => $post->post_excerpt,
				),
				'content' => array(
					'value' => $post->post_content,
				),
				'slug' => array(
					'value' => $post->post_name,
				),
				'featured_image' => array(
					'attachment_id' => $featured_image_id,
					'url' => $featured_image_url,
				),
				'post_images' => (function() use ($post_id, $history_id) {
					$repo = new AIPS_Post_Images_Generated_Repository();
					$rows = $repo->get_for_post_history($post_id, $history_id);
					$list = array();
					foreach ($rows as $position => $r) {
						$list[] = array(
							'id'            => (int) $r->id,
							'image_index'   => $position + 1,
							'stored_index'  => (int) $r->image_index,
							'attachment_id' => (int) $r->attachment_id,
							'url'           => !empty($r->image_url) ? $r->image_url : ($r->attachment_id ? wp_get_attachment_url($r->attachment_id) : ''),
							'source'        => $r->image_source,
							'image_prompt'  => $r->image_prompt,
							'placement'     => $r->placement,
							'status'        => $r->status,
							'error_message' => $r->error_message,
						);
					}
					return $list;
				})(),
			),
			'overrides' => get_post_meta($post_id, AIPS_Post_Manager::META_AI_EDIT_OVERRIDES, true) ?: array(),
		);
		
		AIPS_Ajax_Response::success($response);
	}
	
	/**
	 * AJAX handler: Regenerate component
	 *
	 * Regenerates a single component of a post using AI.
	 */
	public function ajax_regenerate_component() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('edit_posts')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
		$history_id = isset($_POST['history_id']) ? absint($_POST['history_id']) : 0;
		$component = isset($_POST['component']) ? sanitize_text_field(wp_unslash($_POST['component'])) : '';
		$current_value = isset($_POST['current_value']) ? wp_unslash($_POST['current_value']) : null;
		$current_source = isset($_POST['current_source']) ? sanitize_key(wp_unslash($_POST['current_source'])) : '';
		$current_reason = isset($_POST['current_reason']) ? sanitize_key(wp_unslash($_POST['current_reason'])) : '';
		$custom_directive     = isset($_POST['custom_directive']) ? sanitize_textarea_field(wp_unslash($_POST['custom_directive'])) : '';
		$directive_preset     = isset($_POST['directive_preset']) ? sanitize_key(wp_unslash($_POST['directive_preset'])) : '';
		$model_override       = isset($_POST['model_override']) ? sanitize_text_field(wp_unslash($_POST['model_override'])) : '';
		$temperature_override = isset($_POST['temperature_override']) && '' !== $_POST['temperature_override'] && is_numeric($_POST['temperature_override']) ? floatval($_POST['temperature_override']) : null;
		$downstream_cascaded  = !empty($_POST['downstream_cascaded']) && filter_var($_POST['downstream_cascaded'], FILTER_VALIDATE_BOOLEAN);
		
		if (!$post_id || !$component) {
			AIPS_Ajax_Response::error(__('Invalid request.', 'ai-post-scheduler'));
		}

		// Check access before anything below can write a history row for this post.
		if (!current_user_can('edit_post', $post_id)) {
			AIPS_Ajax_Response::error(__('You do not have permission to edit this post.', 'ai-post-scheduler'));
		}

		if (!$this->is_supported_ai_edit_component($component)) {
			AIPS_Ajax_Response::error(__('Invalid component type.', 'ai-post-scheduler'));
		}

		if (!$history_id && $post_id) {
			$history_record = $this->history_repository->get_by_post_id($post_id);
			if (is_object($history_record) && !empty($history_record->id)) {
				$history_id = absint($history_record->id);
			} else {
				$history_container = AIPS_History_Container::resolve_or_create($this->history_repository, $post_id, 0);
				if (!is_wp_error($history_container) && $history_container->get_id()) {
					$history_id = $history_container->get_id();
				}
			}
		}

		if (!$history_id) {
			AIPS_Ajax_Response::error(__('Invalid request.', 'ai-post-scheduler'));
		}

		// Get generation context
		$context = $this->service->get_generation_context($history_id);
		if (is_wp_error($context)) {
			$this->log_wp_error($context, __METHOD__);
			AIPS_Ajax_Response::error(__('Failed to retrieve generation context.', 'ai-post-scheduler'));
		}
		
		// Ensure the history context belongs to the requested post
		if (!$this->history_context_matches_post($context, $post_id)) {
			AIPS_Ajax_Response::error(__('Invalid history context for this post.', 'ai-post-scheduler'));
		}
		
		// Get current post data for context
		$post = get_post($post_id);
		if (!$post) {
			AIPS_Ajax_Response::error(__('Post not found.', 'ai-post-scheduler'));
		}
		
		// Add current post data to context
		$validator = new AIPS_Generation_Component_Validator();
		$title_valid = $validator->validate_title((string) $post->post_title, array('min_length' => 1))['valid'];

		$context['post_id'] = $post_id;
		$context['history_id'] = $history_id;
		$context['current_title'] = $title_valid ? $post->post_title : '';
		$context['current_excerpt'] = $post->post_excerpt;
		$context['current_content'] = $post->post_content;

		// Resolve the current component value to snapshot before regeneration
		$snapshot_value = null;
		if (null !== $current_value && '' !== $current_value) {
			$snapshot_value = $this->sanitize_component_revision_value($component, $current_value);
		} else {
			$raw_current = $this->get_post_component_value($post, $component);
			if (null !== $raw_current && '' !== $raw_current) {
				$snapshot_value = $this->sanitize_component_revision_value($component, $raw_current);
			}
		}

		if (null !== $snapshot_value && !$this->is_component_value_empty($component, $snapshot_value)) {
			if (!$this->is_component_value_in_revisions($post_id, $component, $snapshot_value)) {
				$source = !empty($current_source) ? $current_source : 'persisted';
				$reason = !empty($current_reason) ? $current_reason : ('manual_edit' === $source ? 'pre_regenerate_manual' : 'pre_regenerate_current');

				$snapshot_result = $this->service->capture_component_revision(
					$post_id,
					$history_id,
					$component,
					$snapshot_value,
					$source,
					$reason
				);

				if (is_wp_error($snapshot_result)) {
					$this->log_wp_error($snapshot_result, __METHOD__);
					AIPS_Ajax_Response::error(__('Failed to capture component revision.', 'ai-post-scheduler'));
				}
			}
		}

		// Resolve and persist sticky per-component model/temperature overrides.
		$resolved_overrides   = $this->service->resolve_and_persist_component_overrides(
			$post_id,
			$component,
			$model_override,
			$temperature_override,
			isset($_POST['model_override']),
			isset($_POST['temperature_override']) && '' !== $_POST['temperature_override']
		);
		$model_override       = array_key_exists('model', $resolved_overrides) ? $resolved_overrides['model'] : $model_override;
		$temperature_override = array_key_exists('temperature', $resolved_overrides) ? $resolved_overrides['temperature'] : $temperature_override;
		$existing_overrides   = isset($resolved_overrides['overrides']) && is_array($resolved_overrides['overrides']) ? $resolved_overrides['overrides'] : array();

		$context['custom_directive']     = $custom_directive;
		$context['directive_preset']     = $directive_preset;
		$context['model_override']       = $model_override;
		$context['temperature_override'] = $temperature_override;

		if ($downstream_cascaded) {
			$context['downstream_cascaded'] = true;
			$context['trigger_detail']      = __('Cascaded downstream alignment from upstream component acceptance', 'ai-post-scheduler');
			$this->apply_upstream_component_context($context);
		}

		$image_id = AIPS_Component_Regeneration_Service::post_image_id_from_component($component);
		if (('post_images' === $component || $image_id > 0) && isset($_POST['current_content'])) {
			$context['current_content'] = $this->sanitize_editor_html(wp_unslash($_POST['current_content']));
		}

		// Delegate single-component regeneration through the unified service/coordinator.
		$result = $this->service->regenerate_component($component, $context);

		if (is_wp_error($result)) {
			$this->log_wp_error($result, __METHOD__);
			AIPS_Ajax_Response::error(__('An error occurred during component regeneration.', 'ai-post-scheduler'));
		}

		AIPS_Ajax_Response::success(array(
			'new_value'   => $result,
			'model'       => $model_override,
			'temperature' => $temperature_override,
			'overrides'   => $existing_overrides,
		));
	}

	/**
	 * AJAX handler: Reset component overrides to template default.
	 */
	public function ajax_reset_component_overrides() {
		if (!check_ajax_referer('aips_ajax_nonce', 'nonce', false)) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('edit_posts')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$post_id   = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
		$component = isset($_POST['component']) ? sanitize_key(wp_unslash($_POST['component'])) : '';

		if (!$post_id || !$component) {
			AIPS_Ajax_Response::error(__('Invalid request.', 'ai-post-scheduler'));
		}

		if (!in_array($component, $this->supported_components(), true)) {
			AIPS_Ajax_Response::error(__('Invalid component type.', 'ai-post-scheduler'));
		}

		if (!current_user_can('edit_post', $post_id)) {
			AIPS_Ajax_Response::error(__('You do not have permission to edit this post.', 'ai-post-scheduler'));
		}

		$existing_overrides = get_post_meta($post_id, AIPS_Post_Manager::META_AI_EDIT_OVERRIDES, true);
		if (is_array($existing_overrides) && isset($existing_overrides[$component])) {
			unset($existing_overrides[$component]);
			if (empty($existing_overrides)) {
				delete_post_meta($post_id, AIPS_Post_Manager::META_AI_EDIT_OVERRIDES);
			} else {
				update_post_meta($post_id, AIPS_Post_Manager::META_AI_EDIT_OVERRIDES, $existing_overrides);
			}
		}

		$default_config = AIPS_Config::get_instance()->get_ai_config();
		AIPS_Ajax_Response::success(array(
			'message'             => __('Component overrides reset to template defaults.', 'ai-post-scheduler'),
			'default_model'       => isset($default_config['model']) ? $default_config['model'] : '',
			'default_temperature' => isset($default_config['temperature']) ? floatval($default_config['temperature']) : 0.7,
		));
	}

	/**
	 * AJAX handler: Regenerate all components.
	 *
	 * Regenerates title, slug, excerpt, and content. Featured image regeneration is
	 * conditional and only runs when a prior image exists or original generation
	 * logged a featured-image failure. Slug regeneration follows the template or
	 * author generate_slug setting inside the component service.
	 */
	public function ajax_regenerate_all_components() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('edit_posts')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
		$history_id = isset($_POST['history_id']) ? absint($_POST['history_id']) : 0;
		$manual_snapshots = isset($_POST['manual_snapshots']) && is_array($_POST['manual_snapshots'])
			? $_POST['manual_snapshots']
			: array();

		if (!$post_id || !$history_id) {
			AIPS_Ajax_Response::error(__('Invalid request.', 'ai-post-scheduler'));
		}

		if (!current_user_can('edit_post', $post_id)) {
			AIPS_Ajax_Response::error(__('You do not have permission to edit this post.', 'ai-post-scheduler'));
		}

		$context = $this->service->get_generation_context($history_id);
		if (is_wp_error($context)) {
			$this->log_wp_error($context, __METHOD__);
			AIPS_Ajax_Response::error(__('Failed to retrieve generation context.', 'ai-post-scheduler'));
		}

		if (!$this->history_context_matches_post($context, $post_id)) {
			AIPS_Ajax_Response::error(__('Invalid history context for this post.', 'ai-post-scheduler'));
		}

		$post = get_post($post_id);
		if (!$post) {
			AIPS_Ajax_Response::error(__('Post not found.', 'ai-post-scheduler'));
		}

		$validator = new AIPS_Generation_Component_Validator();
		$title_valid = $validator->validate_title((string) $post->post_title, array('min_length' => 1))['valid'];

		$context['post_id'] = $post_id;
		$context['history_id'] = $history_id;
		$context['current_title'] = $title_valid ? $post->post_title : '';
		$context['current_excerpt'] = $post->post_excerpt;
		$context['current_content'] = $post->post_content;
		if (isset($_POST['current_content'])) {
			$context['current_content'] = wp_kses_post(wp_unslash($_POST['current_content']));
		}

		$current_snapshots = array();
		if (isset($_POST['current_snapshots']) && is_array($_POST['current_snapshots'])) {
			$current_snapshots = $_POST['current_snapshots'];
		} elseif (isset($_POST['manual_snapshots']) && is_array($_POST['manual_snapshots'])) {
			$current_snapshots = $_POST['manual_snapshots'];
		}

		$valid_components = $this->supported_components();
		foreach ($valid_components as $component) {
			$snapshot_value = null;
			$source = 'persisted';

			if (isset($current_snapshots[$component]) && null !== $current_snapshots[$component] && '' !== $current_snapshots[$component]) {
				$snapshot_value = $this->sanitize_component_revision_value($component, wp_unslash($current_snapshots[$component]));
				if (isset($manual_snapshots[$component])) {
					$source = 'manual_edit';
				}
			} else {
				$raw_current = $this->get_post_component_value($post, $component);
				if (null !== $raw_current && '' !== $raw_current) {
					$snapshot_value = $this->sanitize_component_revision_value($component, $raw_current);
				}
			}

			if (null !== $snapshot_value && !$this->is_component_value_empty($component, $snapshot_value)) {
				if (!$this->is_component_value_in_revisions($post_id, $component, $snapshot_value)) {
					$reason = ('manual_edit' === $source) ? 'pre_regenerate_all_manual' : 'pre_regenerate_all_current';
					$snapshot_result = $this->service->capture_component_revision(
						$post_id,
						$history_id,
						$component,
						$snapshot_value,
						$source,
						$reason
					);

					if (is_wp_error($snapshot_result)) {
						$this->log_wp_error($snapshot_result, __METHOD__);
						AIPS_Ajax_Response::error(__('Failed to capture component revision.', 'ai-post-scheduler'));
					}
				}
			}
		}

		$result = $this->service->regenerate_all_components($context);
		if (is_wp_error($result)) {
			$this->log_wp_error($result, __METHOD__);
			AIPS_Ajax_Response::error(__('An error occurred while regenerating all components.', 'ai-post-scheduler'));
		}

		$regenerated_count = count($result['regenerated']);
		$error_count = count($result['errors']);

		if ($regenerated_count === 0) {
			AIPS_Ajax_Response::error(array(
				'message' => __('No components were regenerated.', 'ai-post-scheduler'),
				'regenerated' => $result['regenerated'],
				'skipped' => $result['skipped'],
				'errors' => $result['errors'],
			));
		}

		$message = __('Components regenerated successfully.', 'ai-post-scheduler');
		if ($error_count > 0) {
			$message = __('Some components were regenerated, but others failed.', 'ai-post-scheduler');
		}

		AIPS_Ajax_Response::success(array(
			'message' => $message,
			'regenerated' => $result['regenerated'],
			'skipped' => $result['skipped'],
			'errors' => $result['errors'],
		));
	}
	
	/**
	 * AJAX handler: Save post components
	 *
	 * Persists the changed components to the WordPress post.
	 */
	public function ajax_save_post_components() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('edit_posts')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
		$components = isset($_POST['components']) ? wp_unslash($_POST['components']) : array();

		if (!$post_id || !is_array($components) || empty($components)) {
			AIPS_Ajax_Response::error(__('Invalid request.', 'ai-post-scheduler'));
		}
		
		// Check if user can edit this post
		if (!current_user_can('edit_post', $post_id)) {
			AIPS_Ajax_Response::error(__('You do not have permission to edit this post.', 'ai-post-scheduler'));
		}
		
		// Build update array
		$post_data = array('ID' => $post_id);
		$updated_components = array();
		
		if (isset($components['title']) && is_scalar($components['title'])) {
			$post_data['post_title'] = sanitize_text_field((string) $components['title']);
			$updated_components[] = 'title';
		}
		if (isset($components['slug']) && is_scalar($components['slug'])) {
			$post_data['post_name'] = $this->sanitize_slug_component((string) $components['slug']);
			$updated_components[] = 'slug';
		}

		if (isset($components['excerpt']) && is_scalar($components['excerpt'])) {
			$post_data['post_excerpt'] = sanitize_textarea_field((string) $components['excerpt']);
			$updated_components[] = 'excerpt';
		}

		if (isset($components['content']) && is_scalar($components['content'])) {
			$post_data['post_content'] = $this->sanitize_editor_html((string) $components['content']);
			$updated_components[] = 'content';
		}

		if (array_key_exists('featured_image_id', $components)) {
			if (!is_scalar($components['featured_image_id'])) {
				AIPS_Ajax_Response::error(__('Invalid request.', 'ai-post-scheduler'));
			}
			$attachment_id = absint($components['featured_image_id']);
			if ($attachment_id > 0) {
				$image_check = $this->validate_featured_image_attachment($attachment_id);
				if (is_wp_error($image_check)) {
					AIPS_Ajax_Response::error(__('Invalid featured image.', 'ai-post-scheduler'));
				}
			}
		}
		
		// Update post (re-slash post data because wp_update_post expects slashed data)
		$result = wp_update_post(wp_slash($post_data), true);
		
		if (is_wp_error($result)) {
			$this->log_wp_error($result, __METHOD__);
			AIPS_Ajax_Response::error(__('An error occurred while saving post components.', 'ai-post-scheduler'));
		}
		
		// Update featured image
		if (isset($components['featured_image_id'])) {
			$attachment_id = absint($components['featured_image_id']);
			$updated_components[] = 'featured_image';
			if ($attachment_id > 0) {
				set_post_thumbnail($post_id, $attachment_id);
			} else {
				delete_post_thumbnail($post_id);
			}
		}

		$saved_post = get_post($post_id);

		// Security: Create a sanitized array of components for the action hook to prevent passing raw POST data
		$sanitized_components = array();
		if (isset($post_data['post_title'])) {
			$sanitized_components['title'] = $post_data['post_title'];
		}
		if (isset($post_data['post_name'])) {
			$sanitized_components['slug'] = $saved_post ? (string) $saved_post->post_name : $post_data['post_name'];
		}
		if (isset($post_data['post_excerpt'])) {
			$sanitized_components['excerpt'] = $post_data['post_excerpt'];
		}
		if (isset($post_data['post_content'])) {
			$sanitized_components['content'] = $post_data['post_content'];
		}
		if (isset($components['featured_image_id'])) {
			$sanitized_components['featured_image_id'] = absint($components['featured_image_id']);
		}

		if (isset($components['content'])) {
			$this->sync_post_images_with_content($post_id);
		}

		if (!empty($components['post_images_regenerated']) && filter_var($components['post_images_regenerated'], FILTER_VALIDATE_BOOLEAN)) {
			$updated_components[] = 'post_images';
		}

		// Ensure reconciler is listening for component updates in AJAX mode.
		if (class_exists('AIPS_Partial_Generation_State_Reconciler')) {
			new AIPS_Partial_Generation_State_Reconciler();
		}

		do_action('aips_post_components_updated', $post_id, $updated_components, $sanitized_components);

		// Record timeline activity events for each saved/regenerated component
		$history_container = AIPS_History_Container::resolve_or_create($this->history_repository, $post_id);
		if ($history_container && !is_wp_error($history_container)) {
			foreach ($updated_components as $comp) {
				$comp_label = $this->component_activity_label($comp);
				$history_container->record(
					'activity',
					sprintf(__('Post %s regenerated via AI Edit', 'ai-post-scheduler'), $comp_label),
					null,
					$this->activity_output_for_component($comp, $sanitized_components),
					array('component' => $comp, 'post_id' => $post_id, 'action' => 'save_component')
				);
			}
		}
		
		AIPS_Ajax_Response::success(array(
			'message' => __('Post updated successfully!', 'ai-post-scheduler'),
			'updated_components' => $updated_components,
			'post_id' => $post_id,
			'title' => isset($post_data['post_title']) ? $post_data['post_title'] : get_the_title($post_id),
			'slug' => $saved_post ? (string) $saved_post->post_name : '',
		));
	}
	
	/**
	 * AJAX handler: Get component revisions
	 *
	 * Fetches revision history for a specific post component.
	 */
	public function ajax_get_component_revisions() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('edit_posts')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
		$component = isset($_POST['component']) ? sanitize_text_field(wp_unslash($_POST['component'])) : '';
		if (empty($component) && isset($_POST['component_type'])) {
			$component = sanitize_text_field(wp_unslash($_POST['component_type']));
		}
		
		if (!$post_id || !$component) {
			AIPS_Ajax_Response::error(__('Invalid request.', 'ai-post-scheduler'));
		}
		
		if (!$this->is_supported_ai_edit_component($component)) {
			AIPS_Ajax_Response::error(__('Invalid component type.', 'ai-post-scheduler'));
		}
		
		// Check if user can edit this post
		if (!current_user_can('edit_post', $post_id)) {
			AIPS_Ajax_Response::error(__('You do not have permission to access this post.', 'ai-post-scheduler'));
		}
		
		// Get revisions
		$revisions = $this->history_repository->get_component_revisions($post_id, $component, 20);
		
		AIPS_Ajax_Response::success(array(
			'revisions' => $revisions,
			'total' => count($revisions),
		));
	}
	
	/**
	 * AJAX handler: Restore component revision
	 *
	 * Restores a specific revision value for a post component.
	 */
	public function ajax_restore_component_revision() {
		if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}
		
		if (!current_user_can('edit_posts')) {
			AIPS_Ajax_Response::permission_denied();
		}
		
		$post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
		$component = isset($_POST['component']) ? sanitize_text_field(wp_unslash($_POST['component'])) : '';
		if (empty($component) && isset($_POST['component_type'])) {
			$component = sanitize_text_field(wp_unslash($_POST['component_type']));
		}
		$revision_id = isset($_POST['revision_id']) ? absint($_POST['revision_id']) : 0;
		$current_value = isset($_POST['current_value']) ? wp_unslash($_POST['current_value']) : null;
		$current_source = isset($_POST['current_source']) ? sanitize_key(wp_unslash($_POST['current_source'])) : '';
		$current_reason = isset($_POST['current_reason']) ? sanitize_key(wp_unslash($_POST['current_reason'])) : '';
		
		if (!$post_id || !$component || !$revision_id) {
			AIPS_Ajax_Response::error(__('Invalid request.', 'ai-post-scheduler'));
		}
		
		if (!$this->is_supported_ai_edit_component($component)) {
			AIPS_Ajax_Response::error(__('Invalid component type.', 'ai-post-scheduler'));
		}
		
		// Check if user can edit this post
		if (!current_user_can('edit_post', $post_id)) {
			AIPS_Ajax_Response::error(__('You do not have permission to edit this post.', 'ai-post-scheduler'));
		}

		$history_record = $this->history_repository->get_by_post_id($post_id);
		if ('manual_edit' === $current_source && null !== $current_value && '' !== $current_value && $history_record) {
			$snapshot_result = $this->service->capture_component_revision(
				$post_id,
				absint($history_record->id),
				$component,
				$this->sanitize_component_revision_value($component, $current_value),
				'manual_edit',
				$current_reason ? $current_reason : 'pre_restore_manual'
			);

			if (is_wp_error($snapshot_result)) {
				$this->log_wp_error($snapshot_result, __METHOD__);
				AIPS_Ajax_Response::error(__('Failed to capture component revision.', 'ai-post-scheduler'));
			}
		}
		
		// Get the revision to restore
		$revisions = $this->history_repository->get_component_revisions($post_id, $component, 100);
		$revision_to_restore = null;
		foreach ($revisions as $rev) {
			if ($rev['id'] == $revision_id) {
				$revision_to_restore = $rev;
				break;
			}
		}
		
		if (!$revision_to_restore) {
			AIPS_Ajax_Response::error(__('Revision not found.', 'ai-post-scheduler'));
		}
		
		// Restore the value to the post. A single post image is staged into the
		// editor content and persisted on Save, matching regeneration.
		$post_data = array('ID' => $post_id);
		$restored_value = $revision_to_restore['value'];
		$post_image_id = AIPS_Component_Regeneration_Service::post_image_id_from_component($component);

		if ($post_image_id > 0) {
			$content = isset($_POST['current_content'])
				? $this->sanitize_editor_html(wp_unslash($_POST['current_content']))
				: (string) get_post_field('post_content', $post_id);
			$applied = $this->service->apply_restored_post_image(
				$post_id,
				$post_image_id,
				$restored_value,
				$content,
				isset($_POST['history_id']) ? absint($_POST['history_id']) : 0
			);
			if (is_wp_error($applied)) {
				$this->log_wp_error($applied, __METHOD__);
				AIPS_Ajax_Response::error(__('Failed to restore post image revision.', 'ai-post-scheduler'));
			}
			$restored_value = $applied;
			$sanitized_components = array(
				'content' => isset($applied['content']) ? $applied['content'] : '',
			);
		} else {
			switch ($component) {
				case 'title':
					$post_data['post_title'] = sanitize_text_field($restored_value);
					break;
				case 'slug':
					$post_data['post_name'] = $this->sanitize_slug_component((string) $restored_value);
					break;
				case 'excerpt':
					$post_data['post_excerpt'] = sanitize_textarea_field($restored_value);
					break;
				case 'content':
					$post_data['post_content'] = $this->sanitize_editor_html((string) $restored_value);
					break;
				case 'featured_image':
					$restored_featured_image = $this->normalize_featured_image_revision_value($restored_value);
					if (is_wp_error($restored_featured_image)) {
						AIPS_Ajax_Response::error(__('Invalid featured image revision data.', 'ai-post-scheduler'));
					}

					$attachment_id = $restored_featured_image['attachment_id'];
					if ($attachment_id > 0) {
						$image_check = $this->validate_featured_image_attachment($attachment_id);
						if (is_wp_error($image_check)) {
							AIPS_Ajax_Response::error(__('Invalid featured image revision data.', 'ai-post-scheduler'));
						}

						$thumbnail_result = set_post_thumbnail($post_id, $attachment_id);
						if (false === $thumbnail_result) {
							AIPS_Ajax_Response::error(__('Failed to restore featured image revision.', 'ai-post-scheduler'));
						}
					} else {
						delete_post_thumbnail($post_id);
					}

					$restored_value = $restored_featured_image;
					break;
			}

			if ('featured_image' !== $component) {
				$result = wp_update_post(wp_slash($post_data), true);
				if (is_wp_error($result)) {
					$this->log_wp_error($result, __METHOD__);
					AIPS_Ajax_Response::error(__('An error occurred while restoring component revision.', 'ai-post-scheduler'));
				}
			}

			$sanitized_components = array();
			switch ($component) {
				case 'title':
					$sanitized_components['title'] = sanitize_text_field((string) $restored_value);
					break;
				case 'slug':
					$sanitized_components['slug'] = $this->sanitize_slug_component((string) $restored_value);
					break;
				case 'excerpt':
					$sanitized_components['excerpt'] = sanitize_textarea_field((string) $restored_value);
					break;
				case 'content':
					$sanitized_components['content'] = $this->sanitize_editor_html((string) $restored_value);
					break;
				case 'featured_image':
					$sanitized_components['featured_image_id'] = is_array($restored_value) && isset($restored_value['attachment_id'])
						? absint($restored_value['attachment_id'])
						: 0;
					break;
			}

			if ('content' === $component) {
				$this->sync_post_images_with_content($post_id);
			}
		}

		// Ensure reconciler is listening for component updates in AJAX mode.
		if (class_exists('AIPS_Partial_Generation_State_Reconciler')) {
			new AIPS_Partial_Generation_State_Reconciler();
		}

		do_action('aips_post_components_updated', $post_id, array($component), $sanitized_components);

		$history_container = AIPS_History_Container::resolve_or_create($this->history_repository, $post_id);
		if ($history_container && !is_wp_error($history_container)) {
			$saved_val = is_array($restored_value) || is_object($restored_value) ? wp_json_encode($restored_value) : (string) $restored_value;
			$history_container->record(
				'activity',
				sprintf(__('Post %s regenerated via AI Edit', 'ai-post-scheduler'), $this->component_activity_label($component)),
				null,
				$saved_val,
				array('component' => $component, 'post_id' => $post_id, 'action' => 'restore_revision', 'revision_id' => $revision_id)
			);
		}

		
		AIPS_Ajax_Response::success(array(
			'message' => __('Revision restored successfully!', 'ai-post-scheduler'),
			'component' => $component,
			'value' => $restored_value,
		));
	}

	/**
	 * Component keys this controller accepts.
	 *
	 * @return string[]
	 */
	private function supported_components() {
		return array('title', 'slug', 'excerpt', 'content', 'featured_image');
	}

	/**
	 * Whether a generation context belongs to the requested post.
	 *
	 * A history record with no post_id belongs to no post, so it never matches.
	 * Otherwise a client could pair its own post_id with another record's
	 * history_id and read or reuse that record's generation context.
	 *
	 * @param array $context Generation context from the regeneration service.
	 * @param int   $post_id Post ID from the request.
	 * @return bool
	 */
	private function history_context_matches_post($context, $post_id) {
		return absint($context['post_id'] ?? 0) === absint($post_id) && absint($post_id) > 0;
	}

	/**
	 * Whether a component key is accepted by AI Edit.
	 *
	 * Static components come from this controller. Post image keys are dynamic
	 * and are recognized by the regeneration service.
	 *
	 * @param string $component Component key.
	 * @return bool
	 */
	private function is_supported_ai_edit_component($component) {
		return in_array($component, $this->supported_components(), true)
			|| AIPS_Component_Regeneration_Service::is_ai_edit_component($component);
	}

	/**
	 * Label used in "Post {label} regenerated via AI Edit" timeline events.
	 *
	 * @param string $component Component key.
	 * @return string
	 */
	private function component_activity_label($component) {
		if ('post_images' === $component || AIPS_Component_Regeneration_Service::post_image_id_from_component($component) > 0) {
			return __('Images', 'ai-post-scheduler');
		}

		return ucfirst(str_replace('_', ' ', $component));
	}

	/**
	 * Turn an editor slug into a WordPress post_name.
	 *
	 * Script and style blocks are removed first so their contents cannot survive
	 * inside the slug after tags are stripped.
	 *
	 * @param string $value Raw slug.
	 * @return string
	 */
	private function sanitize_slug_component($value) {
		$value = (string) $value;
		$value = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $value);
		$value = wp_strip_all_tags($value);

		return sanitize_title($value);
	}

	/**
	 * Sanitize post HTML while keeping Gutenberg block delimiter comments.
	 *
	 * wp_kses_post() strips HTML comments, which deletes <!-- wp:... --> markers
	 * and breaks the block editor on the next load. Scripts and other disallowed
	 * markup are still removed.
	 *
	 * @param string $content Raw editor HTML.
	 * @return string
	 */
	private function sanitize_editor_html($content) {
		$content = (string) $content;
		$tokens  = array();
		// The span must not cross a raw `<` or `>` so a crafted comment cannot hide
		// smuggled markup from wp_kses_post() and have it restored verbatim (a browser
		// closes a comment at `--!>` as well as `-->`). Genuine Gutenberg delimiters
		// never contain raw angle brackets.
		$content = preg_replace_callback(
			'/<!--\s*\/?wp:[^<>]*?-->/',
			function ($matches) use (&$tokens) {
				$token = 'AIPSBLOCK' . count($tokens) . 'PLACEHOLDER';
				$tokens[$token] = $matches[0];
				return $token;
			},
			$content
		);

		$content = wp_kses_post($content);
		if (!empty($tokens)) {
			$content = strtr($content, $tokens);
		}

		return $content;
	}

	/**
	 * Confirm a featured-image attachment is an image the current user can edit.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return true|WP_Error
	 */
	private function validate_featured_image_attachment($attachment_id) {
		$attachment_id = absint($attachment_id);
		$attachment    = get_post($attachment_id);
		if (!$attachment || 'attachment' !== $attachment->post_type || !wp_attachment_is_image($attachment)) {
			return new WP_Error('invalid_featured_image', __('Invalid featured image.', 'ai-post-scheduler'));
		}

		if (!current_user_can('edit_post', $attachment_id)) {
			return new WP_Error('invalid_featured_image', __('Invalid featured image.', 'ai-post-scheduler'));
		}

		return true;
	}

	/**
	 * Logs a WP_Error server-side without exposing internal details to the client.
	 *
	 * Use this instead of calling error_log() directly when handling WP_Error
	 * instances in AJAX handlers. It ensures a consistent log format that includes
	 * the calling method name and the WP_Error code, aiding debugging while keeping
	 * internal error details out of client-facing responses.
	 *
	 * @param WP_Error $error  The error to log.
	 * @param string   $method The calling method name; pass __METHOD__ from the caller.
	 * @return void
	 */
	private function log_wp_error( WP_Error $error, $method = '' ) {
		$context = $method ? '[' . $method . '] ' : '';
		AIPS_Logger::instance()->error( 'AIPS AI Edit Controller Error ' . $context . '(' . $error->get_error_code() . '): ' . $error->get_error_message() );
	}

	/**
	 * Overlay title and content the editor just accepted onto a cascaded regeneration.
	 *
	 * Downstream excerpt generation must follow the draft the user accepted, even
	 * when that draft has not yet been read back from the persisted post.
	 *
	 * @param array $context Generation context, passed by reference.
	 * @return void
	 */
	private function apply_upstream_component_context(array &$context) {
		if (isset($_POST['upstream_title'])) {
			$upstream_title = sanitize_text_field(wp_unslash($_POST['upstream_title']));
			if ('' !== $upstream_title) {
				$context['current_title'] = $upstream_title;
			}
		}

		if (isset($_POST['upstream_content'])) {
			$upstream_content = wp_kses_post(wp_unslash($_POST['upstream_content']));
			if ('' !== trim($upstream_content)) {
				$context['current_content'] = $upstream_content;
			}
		}
	}

	/**
	 * Build the timeline output payload for one saved component.
	 *
	 * Featured image saves are stored under featured_image_id, while the
	 * updated-component list uses featured_image.
	 *
	 * @param string $component            Component key from the update list.
	 * @param array  $sanitized_components Sanitized save payload.
	 * @return string
	 */
	private function activity_output_for_component($component, array $sanitized_components) {
		if ('featured_image' === $component) {
			$attachment_id = 0;
			if (isset($sanitized_components['featured_image_id'])) {
				$attachment_id = absint($sanitized_components['featured_image_id']);
			} elseif (isset($sanitized_components['featured_image'])) {
				$raw = $sanitized_components['featured_image'];
				if (is_array($raw) && isset($raw['attachment_id'])) {
					$attachment_id = absint($raw['attachment_id']);
				} else {
					$attachment_id = absint($raw);
				}
			}

			return wp_json_encode(array(
				'attachment_id' => $attachment_id,
				'url'           => $attachment_id ? (string) wp_get_attachment_url($attachment_id) : '',
			));
		}

		$saved_val = isset($sanitized_components[$component]) ? $sanitized_components[$component] : '';
		if (is_array($saved_val) || is_object($saved_val)) {
			return wp_json_encode($saved_val);
		}

		return (string) $saved_val;
	}

	/**
	 * Accept a featured-image revision as an array, attachment ID, or JSON object.
	 *
	 * Editor widgets send the current thumbnail as a bare attachment ID. Treating
	 * only arrays as valid snapshots drops that ID and skips pre-regeneration capture.
	 *
	 * @param mixed $value Raw featured image value.
	 * @return array|null Normalized array, or null when the shape is unusable.
	 */
	private function coerce_featured_image_revision_input($value) {
		if (is_array($value)) {
			return $value;
		}

		if (is_int($value) || is_float($value)) {
			return array(
				'attachment_id' => absint($value),
			);
		}

		if (!is_string($value)) {
			return null;
		}

		$trimmed = trim($value);
		if ('' !== $trimmed && ctype_digit($trimmed)) {
			return array(
				'attachment_id' => absint($trimmed),
			);
		}

		$decoded = json_decode($trimmed, true);
		if (is_array($decoded)) {
			return $decoded;
		}

		return null;
	}

	/**
	 * Sanitize a component value before storing it as a revision snapshot.
	 *
	 * @param string $component Component type.
	 * @param mixed  $value Raw revision value.
	 * @return mixed
	 */
	private function sanitize_component_revision_value($component, $value) {
		switch ($component) {
			case 'title':
				return sanitize_text_field((string) $value);

			case 'slug':
				return $this->sanitize_slug_component((string) $value);

			case 'excerpt':
				return sanitize_textarea_field((string) $value);

			case 'content':
				return $this->sanitize_editor_html((string) $value);

			case 'featured_image':
				$value = $this->coerce_featured_image_revision_input($value);
				if (!is_array($value)) {
					return array(
						'attachment_id' => 0,
						'url' => '',
					);
				}

				$attachment_id = 0;
				if (isset($value['attachment_id'])) {
					$attachment_id = absint($value['attachment_id']);
				} elseif (isset($value['id'])) {
					$attachment_id = absint($value['id']);
				}

				$url = '';
				if ($attachment_id > 0) {
					$resolved_url = wp_get_attachment_url($attachment_id);
					if ($resolved_url) {
						$url = esc_url_raw($resolved_url);
					}
				}
				if ('' === $url && isset($value['url'])) {
					$url = esc_url_raw($value['url']);
				}

				return array(
					'attachment_id' => $attachment_id,
					'url' => $url,
				);

			default:
				if (AIPS_Component_Regeneration_Service::post_image_id_from_component($component) > 0) {
					$image = $this->sanitize_image_revision_value($value);
					$image['id'] = AIPS_Component_Regeneration_Service::post_image_id_from_component($component);
					if (is_array($value) && isset($value['image_index'])) {
						$image['image_index'] = absint($value['image_index']);
					}
					return $image;
				}
				return '';
		}
	}

	/**
	 * Normalize an image revision payload to attachment id and URL.
	 *
	 * @param mixed $value Raw revision value.
	 * @return array
	 */
	private function sanitize_image_revision_value($value) {
		if (!is_array($value)) {
			return array(
				'attachment_id' => 0,
				'url' => '',
			);
		}

		return array(
			'attachment_id' => isset($value['attachment_id']) ? absint($value['attachment_id']) : 0,
			'url' => isset($value['url']) ? esc_url_raw($value['url']) : '',
		);
	}

	/**
	 * Validate and normalize a featured image revision payload before restore.
	 *
	 * Featured image revisions are stored as arrays with attachment_id/url. If
	 * that shape is missing, the restore should fail instead of silently
	 * pretending the component was restored.
	 *
	 * @param mixed $value Raw revision payload.
	 * @return array|WP_Error
	 */
	private function normalize_featured_image_revision_value($value) {
		if (!is_array($value) || !array_key_exists('attachment_id', $value)) {
			return new WP_Error('invalid_featured_image_revision', __('Invalid featured image revision data.', 'ai-post-scheduler'));
		}

		$attachment_id = absint($value['attachment_id']);
		if ($attachment_id > 0) {
			$attachment = get_post($attachment_id);
			if (!$attachment || 'attachment' !== $attachment->post_type) {
				return new WP_Error('invalid_featured_image_revision', __('Invalid featured image revision data.', 'ai-post-scheduler'));
			}
		}

		return array(
			'attachment_id' => $attachment_id,
			'url' => $attachment_id ? wp_get_attachment_url($attachment_id) : '',
		);
	}

	/**
	 * Reconcile partial-generation metadata against the post's current persisted state.
	 *
	 * This is used after AJAX save/restore requests because the AI Edit
	 * controller is booted in AJAX mode without the admin save_post reconciler.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function reconcile_partial_generation_state($post_id) {
		$this->post_manager->reconcile_generation_status_meta_from_post($post_id);
	}

	/**
	 * Bring generated image rows in line with the post's stored content.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function sync_post_images_with_content($post_id) {
		(new AIPS_Post_Images_Service())->sync_generated_rows_from_content(
			$post_id,
			(string) get_post_field('post_content', $post_id)
		);
	}

	/**
	 * Retrieve current component value from the post object.
	 *
	 * @param WP_Post $post Post object.
	 * @param string  $component Component name.
	 * @return mixed
	 */
	private function get_post_component_value($post, $component) {
		if (!$post instanceof WP_Post && !is_object($post)) {
			return '';
		}

		switch ($component) {
			case 'title':
				return isset($post->post_title) ? $post->post_title : '';
			case 'slug':
				return isset($post->post_name) ? $post->post_name : '';
			case 'excerpt':
				return isset($post->post_excerpt) ? $post->post_excerpt : '';
			case 'content':
				return isset($post->post_content) ? $post->post_content : '';
			case 'featured_image':
				$attachment_id = isset($post->ID) ? absint(get_post_thumbnail_id($post->ID)) : 0;
				return array(
					'attachment_id' => $attachment_id,
					'url'           => $attachment_id ? (string) wp_get_attachment_url($attachment_id) : '',
				);
			default:
				$image_id = AIPS_Component_Regeneration_Service::post_image_id_from_component($component);
				if ($image_id > 0 && isset($post->ID)) {
					return $this->get_generated_post_image_value((int) $post->ID, $image_id);
				}
				return '';
		}
	}

	/**
	 * Current generated post-image payload for revision snapshots.
	 *
	 * @param int $post_id  Post ID.
	 * @param int $image_id Generated image row ID.
	 * @return array
	 */
	private function get_generated_post_image_value($post_id, $image_id) {
		$row = (new AIPS_Post_Images_Generated_Repository())->get_by_id($image_id);
		if (!$row || (int) $row->post_id !== (int) $post_id) {
			return array(
				'id' => $image_id,
				'attachment_id' => 0,
				'url' => '',
			);
		}

		$attachment_id = (int) $row->attachment_id;
		$url = !empty($row->image_url) ? (string) $row->image_url : ($attachment_id ? (string) wp_get_attachment_url($attachment_id) : '');

		return array(
			'id' => (int) $row->id,
			'image_index' => (int) $row->image_index,
			'attachment_id' => $attachment_id,
			'url' => $url,
		);
	}

	/**
	 * Determine whether a component value is empty.
	 *
	 * @param string $component Component type.
	 * @param mixed  $value Value to check.
	 * @return bool
	 */
	private function is_component_value_empty($component, $value) {
		if ('featured_image' === $component || AIPS_Component_Regeneration_Service::post_image_id_from_component($component) > 0) {
			if (is_array($value)) {
				return empty($value['attachment_id']) && empty($value['url']);
			}
			return empty($value);
		}

		return '' === trim((string) $value);
	}

	/**
	 * Check if a component value is already captured in recent revisions.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $component Component type.
	 * @param mixed  $value Value to check.
	 * @return bool
	 */
	private function is_component_value_in_revisions($post_id, $component, $value) {
		$revisions = $this->history_repository->get_component_revisions($post_id, $component, 10);
		if (empty($revisions)) {
			return false;
		}

		$normalized_target = $this->normalize_revision_comparison_value($component, $value);

		foreach ($revisions as $revision) {
			$existing_value = isset($revision['value']) ? $revision['value'] : null;
			if ($normalized_target === $this->normalize_revision_comparison_value($component, $existing_value)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Normalize a component value for string comparison.
	 *
	 * @param string $component Component type.
	 * @param mixed  $value Value to normalize.
	 * @return string
	 */
	private function normalize_revision_comparison_value($component, $value) {
		if ('featured_image' === $component || AIPS_Component_Regeneration_Service::post_image_id_from_component($component) > 0) {
			if (is_array($value)) {
				return (string) (isset($value['attachment_id']) ? absint($value['attachment_id']) : 0);
			}
			return (string) absint($value);
		}

		return trim((string) $value);
	}

	/**
	 * AJAX handler: List AI-editable generation components across strategies.
	 *
	 * Enables Universal AI Edit discovery across Post, Author Topic, and
	 * Campaign entities via AIPS_Generation_Component_Registry.
	 *
	 * @return void
	 */
	public function ajax_get_editable_components() {
		if (!check_ajax_referer('aips_ajax_nonce', 'nonce', false)) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$strategy_key = isset($_POST['strategy_key']) ? sanitize_key(wp_unslash($_POST['strategy_key'])) : '';
		$container    = AIPS_Container::get_instance();
		$registry     = $container->has(AIPS_Generation_Component_Registry::class)
			? $container->make(AIPS_Generation_Component_Registry::class)
			: (new AIPS_Generation_Component_Registry())->register_all_defaults();

		$editable = $registry->get_ai_editable($strategy_key !== '' ? $strategy_key : null);
		$payload  = array();
		foreach ($editable as $component) {
			$payload[] = array(
				'key'          => $component->get_key(),
				'label'        => $component->get_label(),
				'strategy_key' => $component->get_strategy_key(),
				'required'     => $component->is_required(),
			);
		}

		AIPS_Ajax_Response::success(array(
			'strategy_key' => $strategy_key !== '' ? $strategy_key : 'all',
			'components'   => $payload,
		));
	}

	/**
	 * AJAX handler: Universal AI Edit across Post, Author Topic, and Campaign entities.
	 *
	 * Routes single-component AI revisions through AIPS_Component_Regeneration_Coordinator
	 * and optionally applies the sanitized value to the target entity.
	 *
	 * @return void
	 */
	public function ajax_universal_ai_edit() {
		if (!check_ajax_referer('aips_ajax_nonce', 'nonce', false)) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		$strategy_key  = isset($_POST['strategy_key']) ? sanitize_key(wp_unslash($_POST['strategy_key'])) : 'posts';
		$component_key = isset($_POST['component_key']) ? sanitize_key(wp_unslash($_POST['component_key'])) : '';
		$target_id     = isset($_POST['target_id']) ? absint($_POST['target_id']) : 0;
		$directive     = isset($_POST['directive']) ? sanitize_textarea_field(wp_unslash($_POST['directive'])) : '';
		$apply_changes = isset($_POST['apply']) ? filter_var(wp_unslash($_POST['apply']), FILTER_VALIDATE_BOOLEAN) : false;

		if ($component_key === '' || ($target_id <= 0 && $strategy_key !== 'campaigns')) {
			AIPS_Ajax_Response::invalid_request(__('Component key and target ID are required.', 'ai-post-scheduler'));
		}

		if ($strategy_key === 'posts') {
			if (!get_post($target_id)) {
				AIPS_Ajax_Response::not_found(__('Post', 'ai-post-scheduler'));
			}

			if (!current_user_can('edit_post', $target_id)) {
				AIPS_Ajax_Response::permission_denied();
			}
		}

		$context = $this->resolve_universal_ai_edit_context($strategy_key, $target_id);
		if (is_wp_error($context)) {
			AIPS_Ajax_Response::error($context->get_error_message(), $context->get_error_code());
		}

		$container   = AIPS_Container::get_instance();
		$coordinator = $container->has(AIPS_Component_Regeneration_Coordinator::class)
			? $container->make(AIPS_Component_Regeneration_Coordinator::class)
			: $this->service->get_coordinator();

		$component = $coordinator->get_registry()->get($component_key, $strategy_key);
		if (!$component || !$component->supports_ai_edit()) {
			AIPS_Ajax_Response::error(__('Component does not support Universal AI Edit.', 'ai-post-scheduler'), 'unsupported_component', 400);
		}

		$result = $coordinator->regenerate($strategy_key, $component_key, $target_id, $context, $directive);
		if ($result->is_failure()) {
			$errors = $result->get_errors();
			$logged = new WP_Error(
				'regeneration_failed',
				!empty($errors) ? (string) $errors[0] : __('Universal AI Edit regeneration failed.', 'ai-post-scheduler')
			);
			$this->log_wp_error($logged, __METHOD__);
			AIPS_Ajax_Response::error(__('An error occurred during component regeneration.', 'ai-post-scheduler'), 'regeneration_failed');
		}

		$value   = $result->get_data();
		$applied = false;
		if ($apply_changes) {
			if ($strategy_key === 'posts') {
				$snapshot = $this->capture_universal_post_revision($target_id, $component->get_key());
				if (is_wp_error($snapshot)) {
					$this->log_wp_error($snapshot, __METHOD__);
					AIPS_Ajax_Response::error(__('Failed to capture component revision.', 'ai-post-scheduler'));
				}
			}

			$applied = $component->apply($target_id, $value);

			// Collapse onto the classic post-save pipeline: once a post component has been
			// applied, run the same post-processing ajax_save_post_components() performs so
			// the two AI-Edit paths stay behaviourally identical (image-row sync, partial-state
			// reconciliation, and the aips_post_components_updated hook its listeners rely on).
			if ($applied && $strategy_key === 'posts') {
				$this->sync_post_images_with_content($target_id);

				if (class_exists('AIPS_Partial_Generation_State_Reconciler')) {
					new AIPS_Partial_Generation_State_Reconciler();
				}

				// Mirror ajax_save_post_components()'s hook contract: classic component
				// names and sanitized values (never raw AI output), so existing and
				// third-party listeners receive one consistent, safe payload.
				$applied_key  = $component->get_key();
				$hook_name_map = array(
					'post_title'     => 'title',
					'post_slug'      => 'slug',
					'post_excerpt'   => 'excerpt',
					'post_content'   => 'content',
					'featured_image' => 'featured_image_id',
				);
				$hook_key = isset($hook_name_map[$applied_key]) ? $hook_name_map[$applied_key] : $applied_key;

				if ('featured_image_id' === $hook_key) {
					$hook_value = absint((is_array($value) && isset($value['attachment_id'])) ? $value['attachment_id'] : $value);
				} elseif (method_exists($component, 'sanitize_value')) {
					$hook_value = $component->sanitize_value($value);
				} else {
					$hook_value = $value;
				}

				do_action(
					'aips_post_components_updated',
					$target_id,
					array($hook_key),
					array($hook_key => $hook_value)
				);
			}
		}

		AIPS_Ajax_Response::success(array(
			'strategy_key'  => $strategy_key,
			'component_key' => $component->get_key(),
			'target_id'     => $target_id,
			'value'         => $value,
			'applied'       => $applied,
		));
	}

	/**
	 * Snapshot a post component's current value before Universal AI Edit overwrites it.
	 *
	 * Mirrors the pre-regeneration snapshot taken by ajax_regenerate_component() so the
	 * previous value can be restored from the component revision list. Components without
	 * a revision type, and posts without a generation history, are skipped.
	 *
	 * @param int    $post_id       Post ID.
	 * @param string $component_key Universal component key (e.g. 'post_content').
	 * @return true|WP_Error
	 */
	private function capture_universal_post_revision(int $post_id, string $component_key) {
		$revision_map = array(
			'post_title'     => 'title',
			'post_slug'      => 'slug',
			'post_excerpt'   => 'excerpt',
			'post_content'   => 'content',
			'featured_image' => 'featured_image',
		);

		if (!isset($revision_map[$component_key])) {
			return true;
		}

		$component = $revision_map[$component_key];
		$post      = get_post($post_id);
		$history   = $this->history_repository->get_by_post_id($post_id);
		if (!$post || !is_object($history) || empty($history->id)) {
			return true;
		}

		$raw_current = $this->get_post_component_value($post, $component);
		if (null === $raw_current || '' === $raw_current) {
			return true;
		}

		$snapshot_value = $this->sanitize_component_revision_value($component, $raw_current);
		if ($this->is_component_value_empty($component, $snapshot_value)
			|| $this->is_component_value_in_revisions($post_id, $component, $snapshot_value)) {
			return true;
		}

		$result = $this->service->capture_component_revision(
			$post_id,
			(int) $history->id,
			$component,
			$snapshot_value,
			'persisted',
			'pre_regenerate_current'
		);

		return is_wp_error($result) ? $result : true;
	}

	/**
	 * Resolve a generation context for a Universal AI Edit request.
	 *
	 * @param string $strategy_key Strategy key ('posts', 'author_topics', 'campaigns').
	 * @param int    $target_id    Entity identifier.
	 * @return AIPS_Generation_Context|WP_Error
	 */
	private function resolve_universal_ai_edit_context(string $strategy_key, int $target_id) {
		if ($strategy_key === 'posts') {
			$history = $this->history_repository->get_by_post_id($target_id);
			if (is_object($history) && !empty($history->id)) {
				$ctx_data = $this->service->get_generation_context((int) $history->id);
				if (!is_wp_error($ctx_data) && isset($ctx_data['generation_context']) && $ctx_data['generation_context'] instanceof AIPS_Generation_Context) {
					return $ctx_data['generation_context'];
				}
			}

			$post = get_post($target_id);
			if (!$post) {
				return new WP_Error('post_not_found', __('Post not found.', 'ai-post-scheduler'));
			}

			return new AIPS_Template_Context(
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
		}

		if ($strategy_key === 'author_topics') {
			$topics_repo = new AIPS_Author_Topics_Repository();
			$topic       = $topics_repo->get_by_id($target_id);
			if (!$topic) {
				return new WP_Error('topic_not_found', __('Author topic not found.', 'ai-post-scheduler'));
			}

			$authors_repo = new AIPS_Authors_Repository();
			$author       = !empty($topic->author_id) ? $authors_repo->get_by_id((int) $topic->author_id) : null;

			return new AIPS_Author_Topic_Generation_Context($author ?: (object) array('id' => 0, 'name' => '', 'field_niche' => ''));
		}

		if ($strategy_key === 'campaigns') {
			$niche = isset($_POST['topic_niche']) ? sanitize_text_field(wp_unslash($_POST['topic_niche'])) : '';
			return new AIPS_Campaign_Generation_Context(array('topic_niche' => $niche));
		}

		return new WP_Error('invalid_strategy', __('Unsupported generation strategy for Universal AI Edit.', 'ai-post-scheduler'));
	}
}

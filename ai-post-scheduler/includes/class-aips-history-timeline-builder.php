<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Builds the History modal Timeline tab: post milestones (title, slug, image,
 * content, custom fields), errors and warnings, and the chronological events.
 */
class AIPS_History_Timeline_Builder {
	/** @var AIPS_Post_Images_Generated_Repository|null */
	private $images_repository;

	/**
	 * @param AIPS_Post_Images_Generated_Repository|null $images_repository Generated-images repository; created on first use when omitted.
	 */
	public function __construct($images_repository = null) {
		$this->images_repository = $images_repository;
	}

	/**
	 * Build rich milestone and chronological data for the History modal Timeline tab.
	 *
	 * @param array<string,mixed> $container Prepared container payload.
	 * @param object $history_item History container database object.
	 * @param array<int,array<string,mixed>> $display_logs Prepared display logs.
	 * @return array<string,mixed>
	 */
	public function build($container, $history_item, $display_logs) {
		$post_id = !empty($history_item->post_id) ? (int) $history_item->post_id : (!empty($container['post_id']) ? (int) $container['post_id'] : 0);
		$post = $post_id ? get_post($post_id) : null;

		// Only generation runs own the post's components; event rows (publish,
		// delete, lifecycle, ...) just link to the post.
		$creation_method = isset($history_item->creation_method) ? (string) $history_item->creation_method : '';
		$is_generation   = isset($history_item->record_kind) && AIPS_History_Record_Kind::is_valid($history_item->record_kind)
			? ($history_item->record_kind === AIPS_History_Record_Kind::GENERATION)
			: AIPS_History_Record_Kind::for_creation_method($creation_method) === AIPS_History_Record_Kind::GENERATION;
		$show_milestones = $post_id > 0 && $is_generation;

		$post_type = '';
		if ($post) {
			$post_type = $post->post_type;
		} elseif (!empty($history_item->post_type)) {
			$post_type = $history_item->post_type;
		} elseif (!empty($container['post_type'])) {
			$post_type = $container['post_type'];
		}
		$post_type_label = AIPS_History_Labels::humanize_post_type_label($post_type);

		// Title
		$generated_title = '';
		if ($post && !empty($post->post_title)) {
			$generated_title = $post->post_title;
		} elseif (!empty($history_item->generated_title)) {
			$generated_title = $history_item->generated_title;
		} elseif (!empty($container['generated_title'])) {
			$generated_title = $container['generated_title'];
		}

		// Slug
		$generated_slug = '';
		if ($post && !empty($post->post_name)) {
			$generated_slug = $post->post_name;
		} elseif (!empty($history_item->post_slug)) {
			$generated_slug = $history_item->post_slug;
		} elseif (!empty($container['post_slug'])) {
			$generated_slug = $container['post_slug'];
		}

		// Excerpt snippet (up to 30 chars)
		$excerpt_raw = '';
		if ($post && !empty($post->post_excerpt)) {
			$excerpt_raw = $post->post_excerpt;
		}
		if (empty($excerpt_raw) && $post && !empty($post->post_content)) {
			$excerpt_raw = wp_strip_all_tags($post->post_content);
		}
		$excerpt_clean = trim(preg_replace('/\s+/', ' ', (string) $excerpt_raw));
		$excerpt_30 = mb_substr($excerpt_clean, 0, 30);
		if (mb_strlen($excerpt_clean) > 30) {
			$excerpt_30 .= '…';
		}

		$post_images_count = 0;
		if ($post) {
			$image_history_id = !empty($history_item->id) ? (int) $history_item->id : 0;
			$post_images_count = count($this->images_repository()->get_for_post_history($post->ID, $image_history_id));
		}

		// Featured image
		$thumb_id = $post ? get_post_thumbnail_id($post->ID) : 0;
		$thumb_url = $thumb_id ? wp_get_attachment_image_url($thumb_id, 'thumbnail') : '';
		$thumb_edit_url = $thumb_id ? admin_url('post.php?post=' . $thumb_id . '&action=edit') : '';

		// Content
		$has_content = false;
		if ($post && !empty(trim($post->post_content))) {
			$has_content = true;
		}

		// Component statuses recorded by the generator (decoded from JSON post meta).
		$component_statuses = array();
		$incomplete_components = array();
		if ($show_milestones && $post) {
			$raw_statuses = get_post_meta($post->ID, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true);
			$decoded      = is_string($raw_statuses) ? json_decode($raw_statuses, true) : $raw_statuses;
			if (is_array($decoded)) {
				$component_statuses = $decoded;
			}

			$component_labels = array(
				'post_title'     => __('title', 'ai-post-scheduler'),
				'post_slug'      => __('slug', 'ai-post-scheduler'),
				'post_excerpt'   => __('excerpt', 'ai-post-scheduler'),
				'featured_image' => __('featured image', 'ai-post-scheduler'),
				'post_images'    => __('post images', 'ai-post-scheduler'),
				'post_content'   => __('content', 'ai-post-scheduler'),
			);
			foreach ($component_statuses as $component => $ok) {
				if ($ok === false) {
					$incomplete_components[] = isset($component_labels[$component]) ? $component_labels[$component] : (string) $component;
				}
			}
		}

		// Featured image: distinguish "failed" from "not generated / not requested".
		$image_status = 'none';
		if (!empty($thumb_url)) {
			$image_status = 'present';
		} elseif (array_key_exists('featured_image', $component_statuses) && $component_statuses['featured_image'] === false) {
			$image_status = 'failed';
		}

		// Custom fields: user-facing meta only. Underscore-prefixed meta (including
		// every _aips_* bookkeeping key) is internal and never shown here.
		$custom_fields = array();
		if ($show_milestones && $post) {
			$hidden_meta_keys = (array) apply_filters('aips_history_timeline_hidden_meta_keys', array('aips_source_snapshots_used'), $post->ID);
			$all_meta = get_post_meta($post->ID);
			if (is_array($all_meta)) {
				foreach ($all_meta as $meta_key => $meta_vals) {
					if (strpos($meta_key, '_') === 0 || in_array($meta_key, $hidden_meta_keys, true)) {
						continue;
					}
					$custom_fields[] = array(
						'name' => $meta_key,
						'label' => ucwords(str_replace(array('_', '-'), ' ', $meta_key)),
						'success' => !empty($meta_vals[0]),
					);
				}
			}
		}

		// Errors & Warnings
		$error_text = !empty($container['root_issue']) ? $container['root_issue'] : (!empty($history_item->error_message) ? $history_item->error_message : '');
		$warning_text = '';
		if (!empty($incomplete_components)) {
			/* translators: %s: comma-separated list of components that did not generate */
			$warning_text = sprintf(__('Generation incomplete: %s did not generate.', 'ai-post-scheduler'), implode(', ', $incomplete_components));
		}

		// Format chronological events
		$formatted_events = array();
		foreach ($display_logs as $log) {
			$raw_type = !empty($log['log_type']) ? $log['log_type'] : (!empty($log['type_label']) ? $log['type_label'] : '');
			$type_label = $this->event_label($raw_type);

			$ts = isset($log['timestamp']) ? $log['timestamp'] : null;
			$human_time = '';
			if ($ts) {
				if (is_numeric($ts)) {
					$human_time = wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $ts);
				} else {
					$parsed = strtotime((string) $ts);
					$human_time = $parsed ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $parsed) : (string) $ts;
				}
			}

			$message = '';
			if (!empty($log['sections'][0]['message_html'])) {
				$message = $log['sections'][0]['message_html'];
			} elseif (!empty($log['sections'][0]['label'])) {
				$message = $log['sections'][0]['label'];
			}

			if (preg_match('/Post\s+([A-Za-z\s]+)\s+regenerated/i', $message, $matches)) {
				$type_label = sprintf(__('Post %s regenerated', 'ai-post-scheduler'), trim($matches[1]));
			}

			$type_ids = array_map('strval', (array) ($log['type_ids'] ?? array()));
			if (empty($warning_text) && in_array((string) AIPS_History_Type::WARNING, $type_ids, true)) {
				$warning_text = wp_strip_all_tags($message);
			}

			$formatted_events[] = array(
				'title' => $type_label,
				'time' => $human_time,
				'message' => $message,
				'type_class' => isset($log['type_class']) ? $log['type_class'] : 'neutral',
			);
		}

		return array(
			'post_type_label' => $post_type_label,
			'attempt_text' => sprintf(__('Attempting to create a %s', 'ai-post-scheduler'), $post_type_label),
			'post_title' => $generated_title,
			'post_slug' => $generated_slug,
			'post_excerpt' => $excerpt_30,
			'show_milestones' => $show_milestones,
			'post_images_count' => $post_images_count,
			'has_image' => !empty($thumb_url),
			'image_status' => $image_status,
			'image_url' => $thumb_url,
			'image_edit_url' => $thumb_edit_url,
			'has_content' => $has_content,
			'custom_fields' => $custom_fields,
			'error_text' => $error_text,
			'warning_text' => $warning_text,
			'events' => $formatted_events,
		);
	}

	/**
	 * Map raw log type keys to user-facing Title Cased labels for the Timeline.
	 *
	 * @param string $raw_type Raw log type string.
	 * @return string
	 */
	private function event_label($raw_type) {
		$map = array(
			'metric_generation_result' => __('Generation Metric', 'ai-post-scheduler'),
			'log' => __('Activity Log', 'ai-post-scheduler'),
			'info' => __('Information', 'ai-post-scheduler'),
			'error' => __('Error', 'ai-post-scheduler'),
			'warning' => __('Warning', 'ai-post-scheduler'),
			'session_metadata' => __('Session Metadata', 'ai-post-scheduler'),
			'trigger_source' => __('Trigger Source', 'ai-post-scheduler'),
			'trigger_method' => __('Trigger Method', 'ai-post-scheduler'),
			'post_content' => __('Post Content', 'ai-post-scheduler'),
			'post_title' => __('Post Title', 'ai-post-scheduler'),
			'post_slug' => __('Post Slug', 'ai-post-scheduler'),
			'slug' => __('Post Slug', 'ai-post-scheduler'),
			'post_excerpt' => __('Post Excerpt', 'ai-post-scheduler'),
			'featured_image' => __('Featured Image', 'ai-post-scheduler'),
			'post_images' => __('Post Images', 'ai-post-scheduler'),
			'metadata' => __('Metadata', 'ai-post-scheduler'),
			'ai_request' => __('AI Request', 'ai-post-scheduler'),
			'ai_response' => __('AI Response', 'ai-post-scheduler'),
		);
		$key = strtolower(trim((string) $raw_type));
		if (isset($map[$key])) {
			return $map[$key];
		}
		return ucwords(str_replace(array('_', '-'), ' ', (string) $raw_type));
	}

	/**
	 * @return AIPS_Post_Images_Generated_Repository
	 */
	private function images_repository() {
		if (null === $this->images_repository) {
			$this->images_repository = new AIPS_Post_Images_Generated_Repository();
		}
		return $this->images_repository;
	}
}

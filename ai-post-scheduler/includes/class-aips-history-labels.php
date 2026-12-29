<?php
/**
 * History Labels
 *
 * Display labels for history rows: creation-method names, row titles and
 * post type names. Shared by the History page, its row and timeline
 * partials, the renderer, the modal builder and the CSV export.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_History_Labels
 */
class AIPS_History_Labels {

	/**
	 * Human-readable labels for known creation_method values.
	 *
	 * @return array<string,string>
	 */
	private static function creation_method_labels(): array {
		return array(
			'manual'                  => __( 'Manual', 'ai-post-scheduler' ),
			'scheduled'               => __( 'Scheduled', 'ai-post-scheduler' ),
			'template_schedule'       => __( 'Template Schedule', 'ai-post-scheduler' ),
			'author_topic_gen'        => __( 'Author Topics', 'ai-post-scheduler' ),
			'author_post_gen'         => __( 'Author Posts', 'ai-post-scheduler' ),
			'author_topic_generation' => __( 'Author Topics', 'ai-post-scheduler' ),
			'author_post_generation'  => __( 'Author Posts', 'ai-post-scheduler' ),
			'author_embeddings'       => __( 'Author Embeddings', 'ai-post-scheduler' ),
			'content_indexing'        => __( 'Content Indexing', 'ai-post-scheduler' ),
			'post_generation'         => __( 'Post Generation', 'ai-post-scheduler' ),
			'bulk_generate'           => __( 'Bulk Generation', 'ai-post-scheduler' ),
			'bulk_generate_now'       => __( 'Bulk Generation', 'ai-post-scheduler' ),
			'bulk_generation'         => __( 'Bulk Generation', 'ai-post-scheduler' ),
			'bulk_regenerate'         => __( 'Bulk Regeneration', 'ai-post-scheduler' ),
			'planner_post'            => __( 'Planner Bulk Generation', 'ai-post-scheduler' ),
			'trending_topic_post'     => __( 'Trending Topics Bulk Generation', 'ai-post-scheduler' ),
			'author_topic_post'       => __( 'Author Topics Bulk Generation', 'ai-post-scheduler' ),
			'retry'                   => __( 'Retry', 'ai-post-scheduler' ),
			'regenerate'              => __( 'Regeneration', 'ai-post-scheduler' ),
			'research_run'            => __( 'Research Run', 'ai-post-scheduler' ),
			'source_fetch'            => __( 'Source Fetch', 'ai-post-scheduler' ),
			'gsc_sync'                => __( 'Search Console Sync', 'ai-post-scheduler' ),
			'post_review_action'      => __( 'Post Review', 'ai-post-scheduler' ),
			'review_publish'          => __( 'Bulk Publish from Review', 'ai-post-scheduler' ),
			'topic_post_generation'   => __( 'Topic Post Generation', 'ai-post-scheduler' ),
			'manual_generation'       => __( 'Manual Generation', 'ai-post-scheduler' ),
			'manual_regeneration'     => __( 'Manual Regeneration', 'ai-post-scheduler' ),
			'bulk_delete'             => __( 'Bulk Delete', 'ai-post-scheduler' ),
			'bulk_delete_feedback'    => __( 'Bulk Delete Feedback', 'ai-post-scheduler' ),
			'bulk_schedule'           => __( 'Bulk Schedule', 'ai-post-scheduler' ),
			'taxonomy_generation'     => __( 'Taxonomy Generation', 'ai-post-scheduler' ),
			'stress_test'             => __( 'Stress Test', 'ai-post-scheduler' ),
			'settings_connection_test' => __( 'AI Connection Test', 'ai-post-scheduler' ),
			'notification_sent'       => __( 'Notification', 'ai-post-scheduler' ),
			'schedule_lifecycle'      => __( 'Schedule Change', 'ai-post-scheduler' ),
			'template_lifecycle'      => __( 'Template Change', 'ai-post-scheduler' ),
			'campaign_lifecycle'      => __( 'Campaign Change', 'ai-post-scheduler' ),
			'author_lifecycle'        => __( 'Author Change', 'ai-post-scheduler' ),
			'source_lifecycle'        => __( 'Source Change', 'ai-post-scheduler' ),
			'job_activity'            => __( 'Background Job Activity', 'ai-post-scheduler' ),
		);
	}

	/**
	 * Whether a creation method has an explicit human-readable label.
	 *
	 * @param string $method Raw creation_method value.
	 * @return bool
	 */
	public static function has_creation_method_label(string $method): bool {
		return $method !== '' && isset(self::creation_method_labels()[$method]);
	}

	/**
	 * Return a human-readable label for a creation_method value.
	 *
	 * Unknown values are turned into Title Case words.
	 *
	 * @param string $method Raw creation_method value from the DB.
	 * @return string
	 */
	public static function get_creation_method_label(string $method): string {
		$labels = self::creation_method_labels();
		return $labels[$method] ?? ucwords(str_replace('_', ' ', $method));
	}

	/**
	 * Return a display title for a history row, falling back to the template name,
	 * prompt excerpt, creation method label, or a generic placeholder.
	 *
	 * @param object $item History row object from wp_aips_history.
	 * @return string
	 */
	public static function get_display_title(object $item): string {
		if (!empty($item->generated_title)) {
			return $item->generated_title;
		}
		if (!empty($item->template_name)) {
			return sprintf(__('Template: %s', 'ai-post-scheduler'), $item->template_name);
		}
		if (!empty($item->prompt)) {
			$trimmed_prompt = wp_trim_words((string) $item->prompt, 7, '...');
			if (!empty($trimmed_prompt)) {
				return $trimmed_prompt;
			}
		}
		$labels = self::creation_method_labels();
		if (!empty($item->creation_method) && isset($labels[$item->creation_method])) {
			return $labels[$item->creation_method];
		}
		return __('Generation Event', 'ai-post-scheduler');
	}

	/**
	 * Humanize a technical post type slug into a user-friendly label.
	 *
	 * @param string $post_type Post type slug.
	 * @return string
	 */
	public static function humanize_post_type_label($post_type) {
		if (empty($post_type)) {
			return __('Post', 'ai-post-scheduler');
		}
		if ($post_type === 'aips_stress_cpt') {
			return __('Stress Test', 'ai-post-scheduler');
		}
		$obj = get_post_type_object($post_type);
		if ($obj && !empty($obj->labels->singular_name)) {
			return $obj->labels->singular_name;
		}
		return ucwords(str_replace(array('_', '-'), ' ', (string) $post_type));
	}
}

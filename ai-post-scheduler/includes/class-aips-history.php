<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handles history management for AI post generation runs.
 *
 * Registers history-related AJAX endpoints and coordinates history
 * retrieval, export, stats, and admin page rendering.
 */
class AIPS_History {

    /**
     * Maximum number of items shown in timeline sidebar.
     */
    private const TIMELINE_MAX_ITEMS = 30;

    /** Upper bound for the History per-page Screen Option. */
    private const MAX_PER_PAGE = 100;
    
    /**
     * @var AIPS_History_Repository Repository for database operations
     */
    private $repository;

    /**
     * Initialize history handler dependencies and AJAX hooks.
     *
     * @return void
     */
    public function __construct() {
        $this->repository = new AIPS_History_Repository();
        
        add_action('wp_ajax_aips_bulk_delete_history', array($this, 'ajax_bulk_delete_history'));
        add_action('wp_ajax_aips_clear_history', array($this, 'ajax_clear_history'));
        add_action('wp_ajax_aips_export_history', array($this, 'ajax_export_history'));
        add_action('wp_ajax_aips_get_history_details', array($this, 'ajax_get_history_details'));
        add_action('wp_ajax_aips_get_history_logs', array($this, 'ajax_get_history_logs'));
        add_action('wp_ajax_aips_get_history_modal_html', array($this, 'ajax_get_history_modal_html'));
        add_action('wp_ajax_aips_reload_history', array($this, 'ajax_reload_history'));
        add_action('wp_ajax_aips_retry_generation', array($this, 'ajax_retry_generation'));
    }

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
        );
    }

    /**
     * Whether a creation method has an explicit human-readable label.
     *
     * @param string $method Raw creation_method value.
     * @return bool
     */
    public static function has_creation_method_label( string $method ): bool {
        return $method !== '' && isset( self::creation_method_labels()[ $method ] );
    }

    /**
     * Whether a creation method produces a post through the generation pipeline.
     *
     * Event-only containers (review-queue actions, lifecycle changes, deletes,
     * notifications, tests, and the topic-generation wrapper) never own the
     * generated post's components, so the Timeline must not present the linked
     * post's title/image/content as if that row generated them.
     *
     * @param string $method Raw creation_method value.
     * @return bool
     */
    public static function is_generation_method( string $method ): bool {
        return AIPS_History_Record_Kind::for_creation_method( $method ) === AIPS_History_Record_Kind::GENERATION;
    }

    /**
     * Return a display title for a history row, falling back to the template name,
     * prompt excerpt, creation method label, or a generic placeholder.
     *
     * @param object $item History row object from wp_aips_history.
     * @return string
     */
    public static function get_display_title( object $item ): string {
        if ( ! empty( $item->generated_title ) ) {
            return $item->generated_title;
        }
        if ( ! empty( $item->template_name ) ) {
            return sprintf( __( 'Template: %s', 'ai-post-scheduler' ), $item->template_name );
        }
        if ( ! empty( $item->prompt ) ) {
            $trimmed_prompt = wp_trim_words( (string) $item->prompt, 7, '...' );
            if ( ! empty( $trimmed_prompt ) ) {
                return $trimmed_prompt;
            }
        }
        $labels = self::creation_method_labels();
        if ( ! empty( $item->creation_method ) && isset( $labels[ $item->creation_method ] ) ) {
            return $labels[ $item->creation_method ];
        }
        return __( 'Generation Event', 'ai-post-scheduler' );
    }

    /**
     * Return a human-readable label for a creation_method value.
     *
     * @param string $method Raw creation_method value from the DB.
     * @return string
     */
    public static function get_creation_method_label( string $method ): string {
        $labels = self::creation_method_labels();
        return $labels[ $method ] ?? ucwords( str_replace( '_', ' ', $method ) );
    }

    /**
     * AJAX handler to bulk delete selected history records.
     *
     * @return void
     */
    public function ajax_bulk_delete_history() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $ids = isset($_POST['ids']) && is_array($_POST['ids']) ? array_map('absint', $_POST['ids']) : array();

        if (empty($ids)) {
            AIPS_Ajax_Response::error(__('No items selected.', 'ai-post-scheduler'));
        }

        do_action('aips_history_before_delete', $ids);

        $result = $this->repository->delete_bulk($ids);

        if ($result === false) {
            AIPS_Ajax_Response::error(__('Failed to delete items.', 'ai-post-scheduler'));
        }

        do_action('aips_history_deleted', $ids);

        AIPS_Ajax_Response::success(array(), __('Selected items deleted successfully.', 'ai-post-scheduler'));
    }

    /**
     * AJAX handler to clear history records by status or filter. For status 'processing' it closes
     * runs shown as Stalled instead of deleting them.
     *
     * @return void
     */
    public function ajax_clear_history() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $status = isset($_POST['status']) ? sanitize_text_field(wp_unslash($_POST['status'])) : 'processing';
        $older_than_days = isset($_POST['older_than_days']) ? absint($_POST['older_than_days']) : 0;

        $clear_args = array(
            'status'          => $status,
            'older_than_days' => $older_than_days,
        );

        // "Clear in-progress" must not delete runs that are still working. Only rows
        // that are currently Stalled are closed (as terminated), and they are kept.
        if ($status === 'processing' && $older_than_days === 0) {
            $closed  = $this->repository->close_stalled_processing_rows(
                AIPS_History_Record_Kind::GENERATION
            );
            $message = sprintf(
                /* translators: %d: number of runs closed */
                _n('Closed %d stalled run.', 'Closed %d stalled runs.', $closed, 'ai-post-scheduler'),
                $closed
            );

            AIPS_Ajax_Response::success(array(
                'deleted' => $closed,
                'closed'  => $closed,
                'stats'   => $this->get_stats(),
            ), $message);
        }

        $result = $this->repository->clear_history($clear_args);

        if (empty($result['success'])) {
            AIPS_Ajax_Response::error(!empty($result['message']) ? $result['message'] : __('Failed to clear history.', 'ai-post-scheduler'));
        }

        $deleted_count = (int) ($result['deleted'] ?? 0);
        $message = sprintf(_n('Cleared %d history entry.', 'Cleared %d history entries.', $deleted_count, 'ai-post-scheduler'), $deleted_count);

        AIPS_Ajax_Response::success(array(
            'deleted' => $deleted_count,
            'stats'   => $this->get_stats(),
        ), $message);
    }

    /**
     * AJAX handler to export history records as CSV.
     *
     * @return void
     */
    public function ajax_export_history() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $status_filter = isset($_POST['status']) ? sanitize_text_field(wp_unslash($_POST['status'])) : '';
        $search_query = isset($_POST['search']) ? sanitize_text_field(wp_unslash($_POST['search'])) : '';
        $domain_filter = isset($_POST['domain']) ? sanitize_key(wp_unslash($_POST['domain'])) : '';
        $actor_filter = isset($_POST['actor']) ? sanitize_key(wp_unslash($_POST['actor'])) : '';
        $post_type_filter = isset($_POST['post_type']) ? sanitize_key(wp_unslash($_POST['post_type'])) : '';
        $correlation_id = isset($_POST['correlation_id']) ? sanitize_text_field(wp_unslash($_POST['correlation_id'])) : '';
        $date_from = isset($_POST['date_from']) ? sanitize_text_field(wp_unslash($_POST['date_from'])) : '';
        $date_to = isset($_POST['date_to']) ? sanitize_text_field(wp_unslash($_POST['date_to'])) : '';

        // Get max records limit from configuration
        $config = AIPS_Config::get_instance();
        $max_records = (int) $config->get_option('history_export_max_records', 10000);

        // Fetch all matching records
        $history = $this->get_history(array(
            'page' => 1,
            'per_page' => $max_records,
            'status' => $status_filter,
            'search' => $search_query,
            'domain' => $domain_filter,
            'actor' => $actor_filter,
            'post_type' => $post_type_filter,
            'correlation_id' => $correlation_id,
            'date_from' => $date_from,
            'date_to' => $date_to,
        ));

        $filename = 'aips-history-export-' . date('Y-m-d-H-i-s') . '.csv';
        $filename = sanitize_file_name($filename);

        $output = fopen('php://output', 'w');
        if ($output === false) {
            AIPS_Ajax_Response::error(__('Failed to open output stream for CSV export.', 'ai-post-scheduler'));
        }

        if (!headers_sent()) {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
        }

        // Add BOM for Excel compatibility
        fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

        // Headers
        fputcsv($output, array(
            'ID',
            'Date',
            'Title',
            'Status',
            'History Type',
            'Post ID',
            'Error Message'
        ));

        if (!empty($history['items'])) {
            foreach ($history['items'] as $item) {
                fputcsv($output, array(
                    $item->id,
                    $item->created_at,
                    $this->sanitize_csv_cell($item->generated_title),
                    isset($item->effective_status) ? $item->effective_status : $item->status,
                    $this->sanitize_csv_cell(self::get_creation_method_label((string) $item->creation_method)),
                    $item->post_id,
                    $this->sanitize_csv_cell($item->error_message)
                ));
            }
        }

        fclose($output);
        exit;
    }

    /**
     * AJAX handler to return details for a single history item.
     *
     * @return void
     */
    public function ajax_get_history_details() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }
        
        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }
        
        $history_id = isset($_POST['history_id']) ? absint($_POST['history_id']) : 0;
        
        if (!$history_id) {
            AIPS_Ajax_Response::error(__('Invalid history ID.', 'ai-post-scheduler'));
        }
        
        $history_item = $this->repository->get_by_id($history_id);
        
        if (!$history_item) {
            AIPS_Ajax_Response::error(__('History item not found.', 'ai-post-scheduler'));
        }
        
        $generation_log = array();
        if (!empty($history_item->generation_log)) {
            $generation_log = json_decode($history_item->generation_log, true);
        }
        
        $response = array(
            'id' => $history_item->id,
            'status' => $history_item->status,
            'created_at' => $history_item->created_at,
            'completed_at' => $history_item->completed_at,
            'generated_title' => $history_item->generated_title,
            'generated_content' => $history_item->generated_content,
            'prompt' => $history_item->prompt,
            'post_id' => $history_item->post_id,
            'error_message' => $history_item->error_message,
            'generation_log' => $generation_log,
        );
        
        AIPS_Ajax_Response::success($response);
    }

    /**
     * Build a normalized modal payload for a history container.
     *
     * Centralizes log normalization, AI request/response pairing, filter counts,
     * and JSON tree preparation so both modal entry points render the same data.
     *
     * @param object $history_item History container row with attached log rows.
     * @param bool   $format_dates Whether to format created/completed times for display.
     * @return array<string,mixed>
     */
    private function prepare_history_modal_view_data($history_item, $format_dates = false) {
        $logs = $this->normalize_history_logs(isset($history_item->log) ? $history_item->log : array());
        $container = $this->build_history_modal_container($history_item, $format_dates);
        $container['trigger_info'] = $this->extract_history_trigger_info($logs, $history_item, $container);
        $analysis = $this->analyze_history_modal_summary($container, $logs);
        $container_id = isset($container['id']) ? (int) $container['id'] : 0;
        $detail_id_prefix = 'aips-log-detail-' . $container_id . '-' . (int) (microtime(true) * 1000000) . '-' . mt_rand(1000, 9999);
        $display_logs = $this->build_history_display_logs($logs, $detail_id_prefix);
        $filter_counts = $this->build_history_filter_counts($display_logs);
        $container = $this->finalize_history_modal_container($container, $analysis, $logs, $display_logs);
        $timeline_data = $this->build_history_timeline_data($container, $history_item, $display_logs);

        return array(
            'container' => $container,
            'logs' => $logs,
            'display_logs' => $display_logs,
            'filter_counts' => $filter_counts,
            'timeline_data' => $timeline_data,
        );
    }

    /**
     * Build rich milestone and chronological data for the History modal Timeline tab.
     *
     * @param array<string,mixed> $container Prepared container payload.
     * @param object $history_item History container database object.
     * @param array<int,array<string,mixed>> $display_logs Prepared display logs.
     * @return array<string,mixed>
     */
    private function build_history_timeline_data($container, $history_item, $display_logs) {
        $post_id = !empty($history_item->post_id) ? (int) $history_item->post_id : (!empty($container['post_id']) ? (int) $container['post_id'] : 0);
        $post = $post_id ? get_post($post_id) : null;

        // Only generation runs own the post's components; event rows (publish,
        // delete, lifecycle, ...) just link to the post.
        $creation_method = isset($history_item->creation_method) ? (string) $history_item->creation_method : '';
        $is_generation   = isset($history_item->record_kind) && AIPS_History_Record_Kind::is_valid($history_item->record_kind)
            ? ($history_item->record_kind === AIPS_History_Record_Kind::GENERATION)
            : self::is_generation_method($creation_method);
        $show_milestones = $post_id > 0 && $is_generation;

        $post_type = '';
        if ($post) {
            $post_type = $post->post_type;
        } elseif (!empty($history_item->post_type)) {
            $post_type = $history_item->post_type;
        } elseif (!empty($container['post_type'])) {
            $post_type = $container['post_type'];
        }
        $post_type_label = self::humanize_post_type_label($post_type);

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
            $post_images_count = count((new AIPS_Post_Images_Generated_Repository())->get_for_post_history($post->ID, $image_history_id));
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
            $type_label = $this->humanize_timeline_event_label($raw_type);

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

            if (empty($warning_text) && in_array('warning', (array) ($log['type_ids'] ?? array()), true)) {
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
    private function humanize_timeline_event_label($raw_type) {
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

    /**
     * Get items per page for History from user meta Screen Options, falling back to 50.
     *
     * Capped at MAX_PER_PAGE: with collapsing, each entry can expand to a full group of
     * rows, so an unbounded page size would hydrate and render a very large page.
     *
     * @param int $default Default fallback.
     * @return int
     */
    public function get_per_page($default = 50) {
        $user_id = get_current_user_id();
        if ($user_id) {
            $user_option = get_user_meta($user_id, 'aips_history_per_page', true);
            if (!empty($user_option) && (int) $user_option > 0) {
                return min((int) $user_option, self::MAX_PER_PAGE);
            }
        }
        return $default;
    }

    /**
     * Convert the base container + derived analysis into the final modal payload.
     *
     * @param array<string,mixed>            $container    Base container metadata.
     * @param array<string,mixed>            $analysis     Derived summary analysis.
     * @param array<int,array<string,mixed>> $logs         Normalized raw logs.
     * @param array<int,array<string,mixed>> $display_logs Paired display logs.
     * @return array<string,mixed>
     */
    private function finalize_history_modal_container($container, $analysis, $logs = array(), $display_logs = array()) {
        $raw_status = isset($container['status']) ? (string) $container['status'] : '';
        $run_metrics = $this->build_history_run_metrics($logs, $display_logs);
        return array(
            'id' => isset($container['id']) ? (int) $container['id'] : 0,
            'header_title' => $this->build_history_modal_header_title($container),
            'status' => $raw_status,
            'status_label' => $raw_status !== '' ? ucfirst($raw_status) : '',
            'status_class' => isset($container['status_class']) ? (string) $container['status_class'] : '',
            'header_actions' => $this->build_history_modal_header_actions($container),
            'trigger_info' => isset($container['trigger_info']) ? $container['trigger_info'] : array(),
            'summary_lines' => $this->build_history_summary_lines($analysis),
            'summary_meta' => $this->build_history_summary_meta($container),
            'detail_cards' => $this->build_history_detail_cards($container),
            'run_metrics' => $run_metrics,
            'ai_request_count' => $run_metrics['ai_requests'],
            'root_issue' => !empty($container['error_message']) ? (string) $container['error_message'] : '',
            'suggested_action' => $this->build_history_suggested_action($container),
        );
    }

    /**
     * Compute run telemetry metrics from normalized logs.
     *
     * @param array<int,array<string,mixed>> $logs         Normalized raw logs.
     * @param array<int,array<string,mixed>> $display_logs Paired display logs.
     * @return array<string,int>
     */
    private function build_history_run_metrics($logs, $display_logs) {
        $ai_requests  = 0;
        $ai_responses = 0;
        $warnings     = 0;
        $errors       = 0;

        foreach ($logs as $log) {
            $type_id = isset($log['history_type_id']) ? (int) $log['history_type_id'] : 0;
            if ($type_id === AIPS_History_Type::AI_REQUEST) {
                $ai_requests++;
            } elseif ($type_id === AIPS_History_Type::AI_RESPONSE) {
                $ai_responses++;
            } elseif ($type_id === AIPS_History_Type::WARNING) {
                $warnings++;
            } elseif ($type_id === AIPS_History_Type::ERROR) {
                $errors++;
            }
        }

        return array(
            'ai_requests'  => $ai_requests,
            'ai_responses' => $ai_responses,
            'log_entries'  => count($display_logs),
            'warnings'     => $warnings,
            'errors'       => $errors,
        );
    }

    /**
     * Work out what triggered a run and how, for the Overview tab.
     *
     * Prefers the trigger entries written when the run started. Runs recorded
     * before those entries existed fall back to the container's own columns.
     *
     * @param array<int,array<string,mixed>> $logs         Normalized logs.
     * @param object                         $history_item History container row.
     * @param array<string,mixed>            $container    Base container metadata.
     * @return array{source_message:string,method_label:string,method:string,source:array}
     */
    private function extract_history_trigger_info($logs, $history_item, $container) {
        $source        = null;
        $method_label  = '';
        $method        = '';
        $source_msg    = '';

        foreach ($logs as $log) {
            $details = !empty($log['details']) && is_array($log['details']) ? $log['details'] : array();
            if ($log['log_type'] === 'trigger_source' && $source === null) {
                $source     = isset($details['input']) && is_array($details['input']) ? $details['input'] : array();
                $source_msg = AIPS_Generation_Trigger::format_source_message($source);
            } elseif ($log['log_type'] === 'trigger_method' && $method === '') {
                $input        = isset($details['input']) && is_array($details['input']) ? $details['input'] : array();
                $method       = isset($input['method']) ? (string) $input['method'] : '';
                $method_label = isset($input['method_label']) ? (string) $input['method_label'] : '';
            }
        }

        if ($method === '' || $method_label === '') {
            // Older runs: only trust a creation_method we can classify. An
            // unclassifiable one is left blank so the Overview hides the card
            // rather than claiming "Automatic" for, say, a user-driven action.
            $creation_method = isset($container['creation_method']) ? $container['creation_method'] : '';
            if (AIPS_Generation_Trigger::classify_creation_method($creation_method) !== AIPS_Generation_Trigger::METHOD_UNKNOWN) {
                $described    = AIPS_Generation_Trigger::describe_method($creation_method);
                $method       = $described['method'];
                $method_label = $described['label'];
            } else {
                $method       = '';
                $method_label = '';
            }
        }

        if ($source === null) {
            $source     = $this->build_legacy_history_trigger_source($history_item);
            $source_msg = AIPS_Generation_Trigger::format_source_message($source);
        }

        return array(
            'source_message' => $source_msg,
            'method_label'   => $method_label,
            'method'         => $method,
            'source'         => $source,
        );
    }

    /**
     * Best-effort trigger source for runs recorded before trigger entries existed.
     *
     * @param object $history_item History container row.
     * @return array<string,mixed>
     */
    private function build_legacy_history_trigger_source($history_item) {
        $source = array();

        try {
            if (!empty($history_item->template_id)) {
                $source['template_id'] = (int) $history_item->template_id;
                $template = AIPS_Template_Repository::instance()->get_by_id((int) $history_item->template_id);
                if ($template && !empty($template->name)) {
                    $source['template_name'] = (string) $template->name;
                }
            }

            if (!empty($history_item->campaign_id)) {
                $source['campaign_id'] = (int) $history_item->campaign_id;
                $campaign = AIPS_Campaigns_Repository::instance()->get_campaign_by_id((int) $history_item->campaign_id);
                if ($campaign && !empty($campaign->name)) {
                    $source['campaign_name'] = (string) $campaign->name;
                }
            }

            if (!empty($history_item->author_id)) {
                $source['author_id'] = (int) $history_item->author_id;
                $author = AIPS_Authors_Repository::instance()->get_by_id((int) $history_item->author_id);
                if ($author && !empty($author->name)) {
                    $source['author_name'] = (string) $author->name;
                }
            }
        } catch (\Throwable $e) {
            // Names are a nicety; IDs alone are still useful.
        }

        if (!empty($history_item->topic_id)) {
            $source['topic_id'] = (int) $history_item->topic_id;
        }

        return $source;
    }

    /**
     * Derive high-level summary insights from the container and its logs.
     *
     * @param array<string,mixed>               $container Prepared container payload.
     * @param array<int,array<string,mixed>>    $logs      Normalized logs.
     * @return array<string,string>
     */
    private function analyze_history_modal_summary($container, $logs) {
        $text = strtolower(((string) $container['creation_method']) . ' ' . ((string) $container['template_name']));
        if (strpos($text, 'content_index') !== false || strpos($text, 'content index') !== false) {
            $what_happened = __('Content indexing', 'ai-post-scheduler');
        } elseif (strpos($text, 'research') !== false) {
            $what_happened = __('Research run', 'ai-post-scheduler');
        } elseif (strpos($text, 'embedding') !== false) {
            $what_happened = __('Embeddings processing', 'ai-post-scheduler');
        } elseif (strpos($text, 'author') !== false && strpos($text, 'topic') !== false && strpos((string) $container['creation_method'], '_post') === false) {
            $what_happened = __('Author topic generation', 'ai-post-scheduler');
        } elseif (strpos($text, 'schedule') !== false) {
            $what_happened = __('Scheduled post generation', 'ai-post-scheduler');
        } else {
            $what_happened = $this->history_logs_include_ai_activity($logs)
                ? __('Post generation', 'ai-post-scheduler')
                : __('Automation task', 'ai-post-scheduler');
        }

        $outcome = in_array($container['status'], array('completed', 'indexed'), true)
            ? __('Success', 'ai-post-scheduler')
            : ($container['status'] === 'failed'
                ? __('Failed', 'ai-post-scheduler')
                : ($container['status'] === 'stalled'
                    ? __('Stalled', 'ai-post-scheduler')
                    : ($container['status'] === 'partial'
                        ? __('Partial', 'ai-post-scheduler')
                        : ($container['status'] === 'terminated'
                            ? __('Terminated', 'ai-post-scheduler')
                            : __('In progress', 'ai-post-scheduler')))));

        $saw_title_change = false;
        $saw_content_change = false;
        $saw_image_change = false;
        $saw_published_result = false;
        $saw_draft_result = false;
        $saw_embedding = false;
        $saw_relationships = false;
        $embedding_dims = 0;

        foreach ($logs as $log) {
            if (isset($log['log_type']) && in_array($log['log_type'], array('trigger_source', 'trigger_method'), true)) {
                continue;
            }
            $details = !empty($log['details']) && is_array($log['details']) ? $log['details'] : array();
            $dimensions_found = false;
            $dimensions = $this->find_history_detail_value($details, 'dimensions', $dimensions_found);
            if ($dimensions_found && (int) $dimensions > 0) {
                $saw_embedding = true;
                $embedding_dims = (int) $dimensions;
            }

            $relationships_found = false;
            $this->find_history_detail_value($details, 'relationships_saved', $relationships_found);
            if ($relationships_found) {
                $saw_relationships = true;
            }
            $this->scan_history_values_for_changes($details, $saw_title_change, $saw_content_change, $saw_image_change, $saw_published_result, $saw_draft_result);
        }

        $changes = array();
        if ($saw_embedding) {
            if ($embedding_dims > 0) {
                $changes[] = sprintf(__('Generated %d-dimension vector', 'ai-post-scheduler'), $embedding_dims);
            } else {
                $changes[] = __('Generated embedding vector', 'ai-post-scheduler');
            }
        }
        if ($saw_relationships) {
            $changes[] = __('Recomputed related posts', 'ai-post-scheduler');
        }
        if ($saw_title_change) {
            $changes[] = __('Title updated', 'ai-post-scheduler');
        }
        if ($saw_content_change) {
            $changes[] = __('Content updated', 'ai-post-scheduler');
        }
        if ($saw_image_change) {
            $changes[] = __('Image generated/updated', 'ai-post-scheduler');
        }
        if ($saw_published_result) {
            $changes[] = __('Published result', 'ai-post-scheduler');
        } elseif ($saw_draft_result) {
            $changes[] = __('Draft result', 'ai-post-scheduler');
        }
        if ($container['status'] === 'failed') {
            $changes[] = __('Run ended with an error', 'ai-post-scheduler');
        }

        return array(
            'what_happened' => $what_happened,
            'outcome_label' => $outcome,
            'what_changed' => !empty($changes) ? implode('; ', $changes) : __('No major content changes detected', 'ai-post-scheduler'),
        );
    }

    /**
     * Find a keyed value anywhere in nested History log details.
     *
     * AIPS_History_Container::record() nests caller data below input, output,
     * or context, so summary metrics cannot assume top-level keys.
     *
     * @param mixed  $value Current value to inspect.
     * @param string $key   Key to find.
     * @param bool   $found Whether the key was found.
     * @return mixed|null
     */
    private function find_history_detail_value($value, $key, &$found) {
        if (!is_array($value)) {
            return null;
        }

        if (array_key_exists($key, $value)) {
            $found = true;
            return $value[$key];
        }

        foreach ($value as $child) {
            $result = $this->find_history_detail_value($child, $key, $found);
            if ($found) {
                return $result;
            }
        }

        return null;
    }

    /**
     * Build the modal header title shown above the log content.
     *
     * @param array<string,mixed> $container Base container metadata.
     * @return string
     */
    private function build_history_modal_header_title($container) {
        $id = isset($container['id']) ? (int) $container['id'] : 0;
        $title = isset($container['generated_title']) ? trim((string) $container['generated_title']) : '';

        if ($title !== '') {
            return $title . ' #' . $id;
        }

        return __('History Details', 'ai-post-scheduler') . ($id > 0 ? ' #' . $id : '');
    }

    /**
     * Build top-of-modal action links.
     *
     * @param array<string,mixed> $container Base container metadata.
     * @return array<int,array<string,mixed>>
     */
    private function build_history_modal_header_actions($container) {
        $actions = array();

        if (!empty($container['post_url'])) {
            $actions[] = array(
                'label' => __('View Post', 'ai-post-scheduler'),
                'url'   => (string) $container['post_url'],
                'icon'  => 'dashicons-external',
            );
        }

        if (!empty($container['post_id'])) {
            $actions[] = array(
                'label'      => __('AI Edit', 'ai-post-scheduler'),
                'class'      => 'aips-ai-edit-btn aips-history-header-ai-edit',
                'icon'       => 'dashicons-update',
                'post_id'    => (int) $container['post_id'],
                'history_id' => !empty($container['history_id']) ? (int) $container['history_id'] : (!empty($container['id']) ? (int) $container['id'] : 0),
                'title'      => __('AI Edit — Regenerate post components (title, excerpt, content, image) with AI', 'ai-post-scheduler'),
            );
        }

        if (!empty($container['post_edit_url'])) {
            $actions[] = array(
                'label' => __('Edit', 'ai-post-scheduler'),
                'url'   => (string) $container['post_edit_url'],
                'icon'  => 'dashicons-edit',
            );
        }

        return $actions;
    }

    /**
     * Build the combined Summary section lines.
     *
     * @param array<string,mixed> $analysis Derived analysis payload.
     * @return array<int,array<string,string>>
     */
    private function build_history_summary_lines($analysis) {
        $lines = array();

        if (!empty($analysis['outcome_label'])) {
            $lines[] = array(
                'label' => __('Outcome', 'ai-post-scheduler'),
                'value' => (string) $analysis['outcome_label'],
            );
        }

        if (!empty($analysis['what_happened'])) {
            $lines[] = array(
                'label' => __('What happened', 'ai-post-scheduler'),
                'value' => (string) $analysis['what_happened'],
            );
        }

        if (!empty($analysis['what_changed'])) {
            $lines[] = array(
                'label' => __('What changed', 'ai-post-scheduler'),
                'value' => (string) $analysis['what_changed'],
            );
        }

        return $lines;
    }

    /**
     * Build stacked Summary metadata values.
     *
     * @param array<string,mixed> $container Final base container metadata.
     * @return array<int,array<string,string>>
     */
    private function build_history_summary_meta($container) {
        $items = array();

        if (!empty($container['created_at'])) {
            $items[] = array(
                'label' => __('Created', 'ai-post-scheduler'),
                'value' => (string) $container['created_at'],
            );
        }

        if (!empty($container['completed_at'])) {
            $items[] = array(
                'label' => __('Completed', 'ai-post-scheduler'),
                'value' => (string) $container['completed_at'],
            );
        }

        if (!empty($container['duration_label'])) {
            $items[] = array(
                'label' => __('Duration', 'ai-post-scheduler'),
                'value' => (string) $container['duration_label'],
            );
        }

        return $items;
    }

    /**
     * Build the remaining detail cards shown beneath Summary.
     *
     * @param array<string,mixed> $container Base container metadata.
     * @return array<int,array<string,string>>
     */
    private function build_history_detail_cards($container) {
        $cards = array();

        if (!empty($container['trigger_info']['source_message'])) {
            $cards[] = array(
                'label' => __('Triggered By', 'ai-post-scheduler'),
                'value' => (string) $container['trigger_info']['source_message'],
                'class' => 'aips-history-summary-item-wide',
            );
        }

        if (!empty($container['trigger_info']['method_label'])) {
            $cards[] = array(
                'label' => __('Trigger Type', 'ai-post-scheduler'),
                'value' => (string) $container['trigger_info']['method_label'],
                'class' => '',
            );
        }

        if (!empty($container['template_name'])) {
            $cards[] = array(
                'label' => __('Template', 'ai-post-scheduler'),
                'value' => (string) $container['template_name'],
                'class' => '',
            );
        }

        if (!empty($container['creation_method'])) {
            $cards[] = array(
                'label' => __('Method', 'ai-post-scheduler'),
                'value' => ucfirst(str_replace('_', ' ', (string) $container['creation_method'])),
                'class' => '',
            );
        }

        foreach (array(
            'actor_type' => __('Actor', 'ai-post-scheduler'),
            'topic_id' => __('Topic ID', 'ai-post-scheduler'),
            'id' => __('Container ID', 'ai-post-scheduler'),
            'correlation_id' => __('Correlation ID', 'ai-post-scheduler'),
        ) as $key => $label) {
            if (!empty($container[$key])) {
                $cards[] = array(
                    'label' => $label,
                    'value' => (string) $container[$key],
                    'class' => $key === 'correlation_id' ? 'aips-history-summary-item-mono' : '',
                );
            }
        }

        if (!empty($container['post_id']) && empty($container['post_url']) && empty($container['post_edit_url'])) {
            $cards[] = array(
                'label' => __('Post ID', 'ai-post-scheduler'),
                'value' => (string) $container['post_id'],
                'class' => '',
            );
        }

        if (!empty($container['error_message'])) {
            $cards[] = array(
                'label' => __('Error', 'ai-post-scheduler'),
                'value' => (string) $container['error_message'],
                'class' => 'aips-history-summary-item-error',
            );
        }

        return $cards;
    }

    private function build_history_suggested_action($container) {
        if ($container['status'] === 'failed') {
            return !empty($container['template_name'])
                ? __('Review the error and retry this run after correcting its template or AI configuration.', 'ai-post-scheduler')
                : __('Review the error and technical log before retrying the originating workflow.', 'ai-post-scheduler');
        }
        if ($container['status'] === 'stalled') {
            return __('No activity has been logged for a while. If it does not resume, use Clear In-Progress on the History page to close it, then retry the originating workflow.', 'ai-post-scheduler');
        }
        if ($container['status'] === 'processing') {
            return __('Allow the run to finish; reload History if it remains in progress unexpectedly.', 'ai-post-scheduler');
        }
        return '';
    }

    /**
     * Determine whether the log set contains AI activity.
     *
     * @param array<int,array<string,mixed>> $logs Normalized logs.
     * @return bool
     */
    private function history_logs_include_ai_activity($logs) {
        foreach ($logs as $log) {
            if ($this->is_ai_request_history_log($log) || $this->is_ai_response_history_log($log)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recursively scan log detail values for coarse content change indicators.
     *
     * @param mixed $value Current value to scan.
     * @param bool  $saw_title_change
     * @param bool  $saw_content_change
     * @param bool  $saw_image_change
     * @param bool  $saw_published_result
     * @param bool  $saw_draft_result
     * @return void
     */
    private function scan_history_values_for_changes($value, &$saw_title_change, &$saw_content_change, &$saw_image_change, &$saw_published_result, &$saw_draft_result) {
        if (is_string($value) && $value !== '') {
            $normalized = strtolower($value);
            if (strpos($normalized, 'title') !== false) {
                $saw_title_change = true;
            }
            if (strpos($normalized, 'content') !== false || strpos($normalized, 'body') !== false) {
                $saw_content_change = true;
            }
            if (strpos($normalized, 'featured image') !== false || strpos($normalized, 'image') !== false) {
                $saw_image_change = true;
            }
            if (strpos($normalized, 'publish') !== false) {
                $saw_published_result = true;
            }
            if (strpos($normalized, 'draft') !== false) {
                $saw_draft_result = true;
            }
            return;
        }

        if (!is_array($value)) {
            return;
        }

        foreach ($value as $child) {
            $this->scan_history_values_for_changes($child, $saw_title_change, $saw_content_change, $saw_image_change, $saw_published_result, $saw_draft_result);
        }
    }

    /**
     * Normalize raw DB log rows into a consistent array structure.
     *
     * @param array $raw_logs Raw aips_history_log rows.
     * @return array<int,array<string,mixed>>
     */
    private function normalize_history_logs($raw_logs) {
        $logs = array();

        foreach ($raw_logs as $log) {
            $details = array();
            if (!empty($log->details)) {
                $decoded = json_decode($log->details, true);
                if (is_array($decoded)) {
                    $details = $decoded;
                }
            }

            $log_type_label = isset($details['log_subtype']) ? (string) $details['log_subtype'] : '';

            $logs[] = array(
                'id' => (int) $log->id,
                'log_type' => $log_type_label,
                'history_type_id' => (int) $log->history_type_id,
                'type_label' => AIPS_History_Type::get_label((int) $log->history_type_id),
                'type_class' => $this->get_history_type_class((int) $log->history_type_id),
                'timestamp' => isset($log->timestamp) ? (string) $log->timestamp : '',
                'details' => $details,
            );
        }

        return $logs;
    }

    /**
     * Build container metadata for the logs modal.
     *
     * @param object $history_item  History container row.
     * @param bool   $format_dates  Whether to convert times to human-readable strings.
     * @return array<string,mixed>
     */
    private function build_history_modal_container($history_item, $format_dates = false) {
        $duration_seconds = $this->calculate_history_duration_seconds($history_item);
        $post_id = !empty($history_item->post_id) ? (int) $history_item->post_id : null;
        $post_urls = $this->build_history_post_urls($post_id);
        $created_at = isset($history_item->created_at) ? $history_item->created_at : '';
        if ($format_dates) {
            $created_at = !empty($created_at) ? AIPS_DateTime::formatRelativeOrAbsolute($created_at) : '';
        }
        $completed_at = isset($history_item->completed_at) ? $history_item->completed_at : '';
        if ($format_dates) {
            $completed_at = !empty($completed_at) ? AIPS_DateTime::formatRelativeOrAbsolute($completed_at) : '';
        }
        $creation_method = isset($history_item->creation_method) ? (string) $history_item->creation_method : '';
        // An idle in-progress run is shown as Stalled rather than Processing.
        $display_status = isset($history_item->effective_status)
            ? (string) $history_item->effective_status
            : (isset($history_item->status) ? (string) $history_item->status : '');
        $actor_type = isset($history_item->actor_type) ? (string) $history_item->actor_type : '';
        if ($actor_type === '') {
            $actor_type = strpos($creation_method, 'manual') !== false || strpos($creation_method, 'admin') !== false ? 'admin' : 'system';
        }

        return array(
            'id' => (int) $history_item->id,
            'status' => $display_status,
            'status_class' => $this->get_history_status_class($display_status),
            'generated_title' => isset($history_item->generated_title) ? $history_item->generated_title : '',
            'template_name' => isset($history_item->template_name) ? $history_item->template_name : '',
            'created_at' => $created_at,
            'error_message' => isset($history_item->error_message) ? $history_item->error_message : '',
            'post_id' => $post_id,
            'post_url' => $post_urls['post_url'],
            'post_edit_url' => $post_urls['post_edit_url'],
            'creation_method' => $creation_method,
            'actor_type' => $actor_type,
            'topic_id' => !empty($history_item->topic_id) ? (int) $history_item->topic_id : null,
            'correlation_id' => isset($history_item->correlation_id) ? (string) $history_item->correlation_id : '',
            'completed_at' => $completed_at,
            'duration_seconds' => $duration_seconds,
            'duration_label' => $this->format_history_duration_label($duration_seconds),
        );
    }

    /**
     * Calculate duration for a history container from its timestamps.
     *
     * @param object $history_item History container row.
     * @return int|null
     */
    private function calculate_history_duration_seconds($history_item) {
        $start = $this->normalize_history_timestamp_for_math(isset($history_item->created_at) ? $history_item->created_at : null);
        $end = $this->normalize_history_timestamp_for_math(isset($history_item->completed_at) ? $history_item->completed_at : null);

        if ($start === null || $end === null || $end < $start) {
            return null;
        }

        return $end - $start;
    }

    /**
     * Convert stored timestamps into a unix timestamp when possible.
     *
     * @param mixed $value Raw timestamp value.
     * @return int|null
     */
    private function normalize_history_timestamp_for_math($value) {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $int_value = (int) $value;
            if ($int_value > 100000000) {
                return $int_value;
            }
        }

        $parsed = strtotime((string) $value);
        return $parsed !== false ? $parsed : null;
    }

    /**
     * Build post and edit URLs for a linked post.
     *
     * @param int|null $post_id Linked post ID.
     * @return array<string,string|null>
     */
    private function build_history_post_urls($post_id) {
        $post_url = null;
        $post_edit_url = null;

        if (!empty($post_id)) {
            $raw_post_url = get_permalink((int) $post_id);
            if (!empty($raw_post_url)) {
                $sanitized_post_url = esc_url_raw($raw_post_url);
                $post_url = !empty($sanitized_post_url) ? $sanitized_post_url : null;
            }

            $raw_post_edit_url = get_edit_post_link((int) $post_id, 'raw');
            if (!empty($raw_post_edit_url)) {
                $sanitized_post_edit_url = esc_url_raw($raw_post_edit_url);
                $post_edit_url = !empty($sanitized_post_edit_url) ? $sanitized_post_edit_url : null;
            }
        }

        return array(
            'post_url' => $post_url,
            'post_edit_url' => $post_edit_url,
        );
    }

    /**
     * Format a stored log timestamp (unix or datetime string) for display.
     *
     * @param mixed $value Raw timestamp value.
     * @return string
     */
    private function format_history_log_timestamp($value) {
        $ts = $this->normalize_history_timestamp_for_math($value);
        if ($ts === null) {
            return (string) $value;
        }

        return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $ts);
    }

    /**
     * Pair AI request/response logs in a single pass and prepare display rows.
     *
     * @param array<int,array<string,mixed>> $logs             Normalized logs.
     * @param string                         $detail_id_prefix Unique prefix for detail panel IDs in this render.
     * @return array<int,array<string,mixed>>
     */
    private function build_history_display_logs($logs, $detail_id_prefix) {
        $display_logs = array();
        $pending_requests = array();
        $detail_sequence = 0;

        foreach ($logs as $log) {
            if ($this->is_ai_request_history_log($log)) {
                $phase_key = $this->derive_ai_phase_key($log);
                $display_logs[] = array(
                    'timestamp' => $log['timestamp'],
                'timestamp_display' => $this->format_history_log_timestamp($log['timestamp']),
                    'type_label' => __('AI Request / Response', 'ai-post-scheduler'),
                    'type_class' => $this->get_history_type_class(5),
                    'log_type' => $this->humanize_ai_phase_label($phase_key),
                    'type_ids' => array('5'),
                    'sections' => array(
                        $this->build_history_log_section($log, __('AI Request', 'ai-post-scheduler'), $detail_sequence, $detail_id_prefix),
                    ),
                );
                $display_index = count($display_logs) - 1;
                if (!isset($pending_requests[$phase_key])) {
                    $pending_requests[$phase_key] = array();
                }
                $pending_requests[$phase_key][] = $display_index;
                $detail_sequence++;
                continue;
            }

            if ($this->is_ai_response_history_log($log)) {
                $phase_key = $this->derive_ai_phase_key($log);
                if (!empty($pending_requests[$phase_key])) {
                    $display_index = array_shift($pending_requests[$phase_key]);
                    $display_logs[$display_index]['sections'][] = $this->build_history_log_section($log, __('AI Response', 'ai-post-scheduler'), $detail_sequence, $detail_id_prefix);
                    if (!in_array('6', $display_logs[$display_index]['type_ids'], true)) {
                        $display_logs[$display_index]['type_ids'][] = '6';
                    }
                } else {
                    $display_logs[] = array(
                        'timestamp' => $log['timestamp'],
                'timestamp_display' => $this->format_history_log_timestamp($log['timestamp']),
                        'type_label' => __('AI Response', 'ai-post-scheduler'),
                        'type_class' => $this->get_history_type_class(6),
                        'log_type' => $this->humanize_ai_phase_label($phase_key),
                        'type_ids' => array('6'),
                        'sections' => array(
                            $this->build_history_log_section($log, __('AI Response', 'ai-post-scheduler'), $detail_sequence, $detail_id_prefix),
                        ),
                    );
                }
                $detail_sequence++;
                continue;
            }

            $display_logs[] = array(
                'timestamp' => $log['timestamp'],
                'timestamp_display' => $this->format_history_log_timestamp($log['timestamp']),
                'type_label' => $log['type_label'],
                'type_class' => $log['type_class'],
                'log_type' => $log['log_type'],
                'type_ids' => array((string) $log['history_type_id']),
                'sections' => array(
                    $this->build_history_log_section($log, '', $detail_sequence, $detail_id_prefix),
                ),
            );
            $detail_sequence++;
        }

        return $display_logs;
    }

    /**
     * Prepare the detail-section payload for one rendered log section.
     *
     * @param array<string,mixed> $log             Normalized log entry.
     * @param string              $section_label   Label displayed above the section.
     * @param int                 $detail_sequence Unique detail panel sequence.
     * @param string              $detail_id_prefix Unique detail panel prefix for this render.
     * @return array<string,mixed>
     */
    private function build_history_log_section($log, $section_label, $detail_sequence, $detail_id_prefix) {
        $extra = $this->extract_history_log_extra_details($log);
        $raw_json = !empty($extra)
            ? wp_json_encode($extra, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : '';

        return array(
            'label' => $section_label,
            'show_header' => $section_label !== '',
            'timestamp' => isset($log['timestamp']) ? $log['timestamp'] : '',
            'timestamp_display' => $this->format_history_log_timestamp(isset($log['timestamp']) ? $log['timestamp'] : ''),
            'message_html' => !empty($log['details']['message'])
                ? $this->format_history_multiline_text($log['details']['message'])
                : '',
            'has_extra' => !empty($extra),
            'detail_id' => $detail_id_prefix . '-' . (int) $detail_sequence,
            'tree_html' => !empty($extra) ? $this->render_history_json_tree_html($extra) : '',
            'raw_json' => $raw_json ? $raw_json : '',
        );
    }

    /**
     * Build filter counts for rendered display rows.
     *
     * @param array<int,array<string,mixed>> $display_logs Prepared display rows.
     * @return array<string,int>
     */
    private function build_history_filter_counts($display_logs) {
        $counts = array(
            'all' => count($display_logs),
            'ai_request_response' => 0,
        );

        foreach ($display_logs as $display_log) {
            if (empty($display_log['type_ids']) || !is_array($display_log['type_ids'])) {
                continue;
            }

            $row_has_ai_pair_type = false;

            foreach ($display_log['type_ids'] as $type_id) {
                $type_key = (string) $type_id;
                $counts[$type_key] = isset($counts[$type_key]) ? $counts[$type_key] + 1 : 1;

                if ($type_key === '5' || $type_key === '6' || $type_key === '11') {
                    $row_has_ai_pair_type = true;
                }
            }

            if ($row_has_ai_pair_type) {
                $counts['ai_request_response']++;
            }
        }

        return $counts;
    }

    /**
     * Return the CSS class for a history type badge.
     *
     * @param int $type_id History type ID.
     * @return string
     */
    private function get_history_type_class($type_id) {
        $map = array(
            1 => 'aips-badge-neutral',
            2 => 'aips-badge-error',
            3 => 'aips-badge-warning',
            4 => 'aips-badge-info',
            5 => 'aips-badge-ai',
            6 => 'aips-badge-ai',
            7 => 'aips-badge-neutral',
            8 => 'aips-badge-success',
            9 => 'aips-badge-neutral',
            10 => 'aips-badge-neutral',
        );

        return isset($map[$type_id]) ? $map[$type_id] : 'aips-badge-neutral';
    }

    /**
     * Return the CSS class for a history container status badge.
     *
     * @param string $status Container status.
     * @return string
     */
    private function get_history_status_class($status) {
        if ($status === 'completed' || $status === 'indexed') {
            return 'aips-badge-success';
        }

        if ($status === 'failed') {
            return 'aips-badge-error';
        }

        if ($status === 'processing') {
            return 'aips-badge-info';
        }

        if ($status === 'stalled' || $status === 'partial') {
            return 'aips-badge-warning';
        }

        return 'aips-badge-neutral';
    }

    /**
     * Format a duration label for display.
     *
     * @param int|null $duration_seconds Duration in seconds.
     * @return string
     */
    private function format_history_duration_label($duration_seconds) {
        if ($duration_seconds === null) {
            return '';
        }

        if ($duration_seconds < 60) {
            return sprintf(__('%d seconds', 'ai-post-scheduler'), $duration_seconds);
        }

        return sprintf(
            __('%d min %d sec', 'ai-post-scheduler'),
            intdiv((int) $duration_seconds, 60),
            ((int) $duration_seconds) % 60
        );
    }

    public function format_duration_for_display($duration_seconds) {
        return $this->format_history_duration_label($duration_seconds);
    }

    /**
     * Determine whether a normalized log entry is an AI request.
     *
     * @param array<string,mixed> $log Normalized log entry.
     * @return bool
     */
    private function is_ai_request_history_log($log) {
        return (int) $log['history_type_id'] === AIPS_History_Type::AI_REQUEST;
    }

    /**
     * Determine whether a normalized log entry is an AI response.
     *
     * @param array<string,mixed> $log Normalized log entry.
     * @return bool
     */
    private function is_ai_response_history_log($log) {
        return (int) $log['history_type_id'] === AIPS_History_Type::AI_RESPONSE;
    }

    /**
     * Infer the AI phase key for a log entry.
     *
     * Uses nested component metadata first, then falls back to message heuristics.
     *
     * @param array<string,mixed> $log Normalized log entry.
     * @return string
     */
    private function derive_ai_phase_key($log) {
        $details = !empty($log['details']) && is_array($log['details']) ? $log['details'] : array();
        $context = isset($details['context']) && is_array($details['context']) ? $details['context'] : array();
        $input = isset($details['input']) && is_array($details['input']) ? $details['input'] : array();
        $input_context = isset($input['context']) && is_array($input['context']) ? $input['context'] : array();
        $output = isset($details['output']) && is_array($details['output']) ? $details['output'] : array();

        $candidates = array(
            isset($context['component']) ? $context['component'] : '',
            isset($input_context['component']) ? $input_context['component'] : '',
            isset($details['phase']) ? $details['phase'] : '',
            isset($details['component']) ? $details['component'] : '',
            isset($details['content_type']) ? $details['content_type'] : '',
            isset($details['request_type']) ? $details['request_type'] : '',
            isset($details['target']) ? $details['target'] : '',
            isset($details['section']) ? $details['section'] : '',
            isset($details['field']) ? $details['field'] : '',
            isset($details['item_type']) ? $details['item_type'] : '',
            isset($details['stage']) ? $details['stage'] : '',
            isset($output['component']) ? $output['component'] : '',
        );

        foreach ($candidates as $candidate) {
            $normalized = $this->normalize_ai_phase_key($candidate);
            if ($normalized !== '') {
                return $normalized;
            }
        }

        $message = isset($details['message']) ? strtolower((string) $details['message']) : '';
        if (preg_match('/for\s+(.+?)(?:[\.:]|$)/i', $message, $matches)) {
            $normalized = $this->normalize_ai_phase_key($matches[1]);
            if ($normalized !== '') {
                return $normalized;
            }
        }

        if (strpos($message, 'slug') !== false) {
            return 'post_slug';
        }
        if (strpos($message, 'title') !== false) {
            return 'post_title';
        }
        if (strpos($message, 'excerpt') !== false) {
            return 'post_excerpt';
        }
        if (strpos($message, 'featured image') !== false || strpos($message, 'image') !== false) {
            return 'featured_image';
        }
        if (strpos($message, 'content') !== false || strpos($message, 'article') !== false) {
            return 'post_content';
        }

        return 'general';
    }

    /**
     * Normalize a freeform phase string into a stable key.
     *
     * @param mixed $value Raw phase value.
     * @return string
     */
    private function normalize_ai_phase_key($value) {
        return trim((string) preg_replace('/_+/', '_', preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $value))), '_');
    }

    /**
     * Convert a normalized AI phase key into a user-friendly label.
     *
     * @param string $phase_key Normalized phase key.
     * @return string
     */
    private function humanize_ai_phase_label($phase_key) {
        $normalized = $this->normalize_ai_phase_key($phase_key ?: 'general');
        $map = array(
            'post_title' => __('Post Title', 'ai-post-scheduler'),
            'title' => __('Post Title', 'ai-post-scheduler'),
            'post_content' => __('Post Content', 'ai-post-scheduler'),
            'content' => __('Post Content', 'ai-post-scheduler'),
            'article' => __('Post Content', 'ai-post-scheduler'),
            'body' => __('Post Content', 'ai-post-scheduler'),
            'post_excerpt' => __('Post Excerpt', 'ai-post-scheduler'),
            'excerpt' => __('Post Excerpt', 'ai-post-scheduler'),
            'post_slug' => __('Post Slug', 'ai-post-scheduler'),
            'slug' => __('Post Slug', 'ai-post-scheduler'),
            'featured_image' => __('Featured Image', 'ai-post-scheduler'),
            'post_images' => __('Post Images', 'ai-post-scheduler'),
            'image' => __('Featured Image', 'ai-post-scheduler'),
            'topic' => __('Topic', 'ai-post-scheduler'),
            'research' => __('Research', 'ai-post-scheduler'),
            'general' => __('General', 'ai-post-scheduler'),
        );

        if (isset($map[$normalized])) {
            return $map[$normalized];
        }

        return ucwords(str_replace('_', ' ', $normalized));
    }

    /**
     * Extract non-message details from a log entry.
     *
     * @param array<string,mixed> $log Normalized log entry.
     * @return array<string,mixed>
     */
    private function extract_history_log_extra_details($log) {
        $details = !empty($log['details']) && is_array($log['details']) ? $log['details'] : array();
        unset($details['message'], $details['timestamp']);
        return $details;
    }

    /**
     * Format a multiline text value for HTML display.
     *
     * @param mixed $value Raw text value.
     * @return string
     */
    private function format_history_multiline_text($value) {
        return nl2br(esc_html((string) $value));
    }

    /**
     * Render a JSON tree block for the structured details viewer.
     *
     * @param mixed       $value JSON-compatible value.
     * @param string|null $label Optional key label.
     * @param int         $depth Current nesting depth.
     * @return string
     */
    private function render_history_json_tree_html($value, $label = null, $depth = 0) {
        $label_html = $label !== null
            ? '<span class="aips-json-key">' . esc_html((string) $label) . '</span>: '
            : '';

        if (!is_array($value)) {
            return '<div class="aips-json-leaf">' . $label_html . $this->render_history_json_scalar_html($value) . '</div>';
        }

        if (empty($value)) {
            $is_list = array_values($value) === $value;
            return '<div class="aips-json-leaf">' . $label_html . '<span class="aips-json-value aips-json-value-empty">' . ($is_list ? '[]' : '{}') . '</span></div>';
        }

        $is_list = array_values($value) === $value;
        $summary = '<span class="aips-json-summary-label">' . $label_html . '</span>'
            . '<span class="aips-json-meta">' . ($is_list ? 'Array[' . count($value) . ']' : 'Object{' . count($value) . '}') . '</span>';

        $html = '<details class="aips-json-node"' . ($depth <= 1 ? ' open' : '') . '>';
        $html .= '<summary class="aips-json-summary">' . $summary . '</summary>';
        $html .= '<div class="aips-json-children">';

        foreach ($value as $child_key => $child_value) {
            $html .= $this->render_history_json_tree_html($child_value, $child_key, $depth + 1);
        }

        $html .= '</div></details>';

        return $html;
    }

    /**
     * Render one scalar JSON value with semantic styling.
     *
     * @param mixed $value Scalar value.
     * @return string
     */
    private function render_history_json_scalar_html($value) {
        if ($value === null) {
            return '<span class="aips-json-value aips-json-value-null">null</span>';
        }

        if (is_string($value)) {
            return '<span class="aips-json-value aips-json-value-string">"' . $this->format_history_multiline_text($value) . '"</span>';
        }

        if (is_bool($value)) {
            return '<span class="aips-json-value aips-json-value-boolean">' . esc_html($value ? 'true' : 'false') . '</span>';
        }

        if (is_numeric($value)) {
            return '<span class="aips-json-value aips-json-value-number">' . esc_html((string) $value) . '</span>';
        }

        return '<span class="aips-json-value">' . esc_html((string) $value) . '</span>';
    }
    
    /**
     * AJAX handler to retrieve all log entries for a specific history container.
     *
     * Returns every row from aips_history_log for the given history_id, plus
     * summary data from the history record itself, so the modal can display
     * the complete picture of that generation run.
     *
     * @return void
     */
    public function ajax_get_history_logs() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $history_id = isset($_POST['history_id']) ? absint($_POST['history_id']) : 0;

        if (!$history_id) {
            AIPS_Ajax_Response::error(__('Invalid history ID.', 'ai-post-scheduler'));
        }

        $history_item = $this->repository->get_by_id($history_id);

        if (!$history_item) {
            AIPS_Ajax_Response::error(__('History container not found.', 'ai-post-scheduler'));
        }

        $modal_view = $this->prepare_history_modal_view_data($history_item, false);

        AIPS_Ajax_Response::success($modal_view);
    }

    /**
     * AJAX handler to retrieve and return the full modal HTML for a history container.
     *
     * This returns the pre-rendered modal with all content, allowing it to be opened
     * directly without navigating to the History page.
     *
     * @return void
     */
    public function ajax_get_history_modal_html() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $history_id = isset($_POST['history_id']) ? absint($_POST['history_id']) : 0;

        if (!$history_id) {
            AIPS_Ajax_Response::error(__('Invalid history ID.', 'ai-post-scheduler'));
        }

        $history_item = $this->repository->get_by_id($history_id);

        if (!$history_item) {
            AIPS_Ajax_Response::error(__('History container not found.', 'ai-post-scheduler'));
        }

        $modal_view = $this->prepare_history_modal_view_data($history_item, true);
        $container = $modal_view['container'];
        $display_logs = $modal_view['display_logs'];
        $filter_counts = $modal_view['filter_counts'];
        $timeline_data = isset($modal_view['timeline_data']) ? $modal_view['timeline_data'] : array();

        // Render the modal HTML
        ob_start();
        include AIPS_PLUGIN_DIR . 'templates/partials/history-modal-content.php';
        $modal_html = ob_get_clean();

        AIPS_Ajax_Response::success(array(
            'modal_html' => $modal_html,
            'container'  => $container,
        ));
    }

    /**
     * AJAX handler to reload the history table and updated stats.
     *
     * Returns the latest items HTML (table body only), pagination HTML, and stats
     * so the client can refresh the view without a full page reload.
     */
    public function ajax_reload_history() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $status_filter = isset($_POST['status']) ? sanitize_text_field(wp_unslash($_POST['status'])) : '';
        $search_query = isset($_POST['search']) ? sanitize_text_field(wp_unslash($_POST['search'])) : '';
        $domain_filter = isset($_POST['domain']) ? sanitize_key(wp_unslash($_POST['domain'])) : '';
        $actor_filter = isset($_POST['actor']) ? sanitize_key(wp_unslash($_POST['actor'])) : '';
        $post_type_filter = isset($_POST['post_type']) ? sanitize_key(wp_unslash($_POST['post_type'])) : '';
        $correlation_id = isset($_POST['correlation_id']) ? sanitize_text_field(wp_unslash($_POST['correlation_id'])) : '';
        $date_from = isset($_POST['date_from']) ? sanitize_text_field(wp_unslash($_POST['date_from'])) : '';
        $date_to = isset($_POST['date_to']) ? sanitize_text_field(wp_unslash($_POST['date_to'])) : '';
        $paged = isset($_POST['paged']) ? max(1, absint($_POST['paged'])) : 1;

        $history = $this->get_history(array(
            'page'   => $paged,
            'status' => $status_filter,
            'search' => $search_query,
            'domain' => $domain_filter,
            'actor' => $actor_filter,
            'post_type' => $post_type_filter,
            'correlation_id' => $correlation_id,
            'date_from' => $date_from,
            'date_to' => $date_to,
            'fields' => 'list',
            'per_page' => $this->get_per_page(),
            'collapse' => $this->should_collapse($status_filter),
        ));

        $this->prepare_items_for_display($history['items']);

        $items_html = !empty($history['items']) ? $this->render_table_rows_html($history['items'], $status_filter, isset($history['group_max_rows']) ? (int) $history['group_max_rows'] : 0) : '';

        ob_start();
        $this->render_pagination_html($history, $status_filter, $search_query);
        $pagination_html = ob_get_clean();

        AIPS_Ajax_Response::success(array(
            'items_html'      => $items_html,
            'pagination_html' => $pagination_html,
            'paged'           => $paged,
            'stats'           => $this->get_stats(),
        ));
    }

    /**
     * Create the partial-generation repair service instance.
     *
     * @return AIPS_Partial_Generation_Repair_Service
     */
    protected function make_repair_service() {
        return new AIPS_Partial_Generation_Repair_Service();
    }

    /**
     * Create the component regeneration service instance.
     *
     * @return AIPS_Component_Regeneration_Service
     */
    protected function make_regen_service() {
        return new AIPS_Component_Regeneration_Service();
    }

    /**
     * Create the post generator instance.
     *
     * @return AIPS_Generator
     */
    protected function make_generator() {
        return new AIPS_Generator();
    }

    /**
     * AJAX handler to retry generation for a history item template.
     *
     * @return void
     */
    public function ajax_retry_generation() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }
        
        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }
        
        $history_id = isset($_POST['history_id']) ? absint($_POST['history_id']) : 0;
        
        if (!$history_id) {
            AIPS_Ajax_Response::error(__('Invalid history ID.', 'ai-post-scheduler'));
        }
        
        $history_item = $this->repository->get_by_id($history_id);
        
        if (!$history_item) {
            AIPS_Ajax_Response::error(__('History item not found.', 'ai-post-scheduler'));
        }

        // If the history row points to an existing incomplete/partial post, repair it in place
        // instead of creating a duplicate post.
        if (!empty($history_item->post_id)) {
            $partial_post_id = absint($history_item->post_id);
            $is_incomplete   = ('true' === (string) get_post_meta($partial_post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
            if ($partial_post_id > 0 && get_post($partial_post_id) && ($is_incomplete || 'partial' === (string) $history_item->status)) {
                $repair_service = $this->make_repair_service();
                $repair_result  = $repair_service->repair($partial_post_id, true);
                if (is_wp_error($repair_result)) {
                    AIPS_Ajax_Response::error(array('message' => $repair_result->get_error_message()));
                    return;
                }

                if (!is_array($repair_result) || AIPS_Partial_Generation_Repair_Service::STATE_COMPLETE !== ($repair_result['status'] ?? '')) {
                    $error_list = isset($repair_result['errors']) && is_array($repair_result['errors']) ? array_values($repair_result['errors']) : array();
                    $message    = !empty($error_list) ? implode('; ', $error_list) : __('Partial post repair did not complete; some components remain invalid.', 'ai-post-scheduler');
                    AIPS_Ajax_Response::error(array(
                        'message'  => $message,
                        'status'   => isset($repair_result['status']) ? $repair_result['status'] : '',
                        'repaired' => isset($repair_result['repaired']) ? $repair_result['repaired'] : array(),
                        'errors'   => isset($repair_result['errors']) ? $repair_result['errors'] : array(),
                    ));
                    return;
                }

                AIPS_Ajax_Response::success(array(
                    'message'  => __('Partial post repaired successfully!', 'ai-post-scheduler'),
                    'post_id'  => $partial_post_id,
                    'repaired' => isset($repair_result['repaired']) ? $repair_result['repaired'] : array(),
                ));
                return;
            }
        }

        // Rebuild the real generation context (supports both template/schedule and author-topic rows).
        $regen_service = $this->make_regen_service();
        $rebuilt       = $regen_service->get_generation_context($history_id);
        $generator     = $this->make_generator();

        if (!is_wp_error($rebuilt) && !empty($rebuilt['generation_context']) && $rebuilt['generation_context'] instanceof AIPS_Generation_Context) {
            if (method_exists($rebuilt['generation_context'], 'set_trigger_context')) {
                $rebuilt['generation_context']->set_trigger_context(array(
                    'detail' => sprintf(__('Retry of History #%d', 'ai-post-scheduler'), (int) $history_item->id),
                ));
            }
            $result = $generator->generate_post($rebuilt['generation_context']);
        } elseif (!empty($history_item->template_id)) {
            $templates = new AIPS_Templates();
            $template  = $templates->get($history_item->template_id);
            if (!$template) {
                AIPS_Ajax_Response::error(__('Template no longer exists.', 'ai-post-scheduler'));
            }
            $result = $generator->generate_post($template, null, null, array(
                'creation_method' => 'retry',
                'trigger_context' => array('detail' => sprintf(__('Retry of History #%d', 'ai-post-scheduler'), (int) $history_item->id)),
            ));
        } else {
            AIPS_Ajax_Response::error(__('History item has no recoverable template or author topic context.', 'ai-post-scheduler'));
            return;
        }

        if (is_wp_error($result) && !is_int($result)) {
            AIPS_Ajax_Response::error(array('message' => $result->get_error_message()));
        }
        
        AIPS_Ajax_Response::success(array(
            'message' => __('Post regenerated successfully!', 'ai-post-scheduler'),
            'post_id' => $result
        ));
    }

    /**
     * Retrieve paginated history records.
     *
     * @param array $args Query arguments.
     * @return array
     */
    public function get_history($args = array()) {
        return $this->repository->get_history($args);
    }

    /**
     * Get aggregate history statistics.
     *
     * @return array
     */
    public function get_stats() {
        return $this->repository->get_stats();
    }

    /**
     * Get statistics for a specific template.
     *
     * @param int $template_id Template ID.
     * @return array
     */
    public function get_template_stats($template_id) {
        return $this->repository->get_template_stats($template_id);
    }

    /**
     * Get statistics for all templates.
     *
     * @return array
     */
    public function get_all_template_stats() {
        return $this->repository->get_all_template_stats();
    }

    /**
     * Render pagination HTML for history table (used by template and AJAX).
     *
     * @param array  $history       History result with total, pages, current_page.
     * @param string $status_filter Status filter value.
     * @param string $search_query  Search query.
     */
    public function render_pagination_html($history, $status_filter = '', $search_query = '') {
        include AIPS_PLUGIN_DIR . 'templates/partials/history-pagination.php';
    }
    
    /**
     * Sanitize a CSV cell value to prevent formula injection.
     * 
     * Prevents CSV injection by prefixing cells that start with special characters
     * that could be interpreted as formulas (=, +, -, @, tab, carriage return).
     * 
     * @param string $value The value to sanitize.
     * @return string The sanitized value.
     */
    private function sanitize_csv_cell($value) {
        if (empty($value)) {
            return $value;
        }
        
        // Convert to string if not already
        $value = (string) $value;
        
        // Check if value starts with dangerous characters
        $first_char = substr($value, 0, 1);
        if (in_array($first_char, array('=', '+', '-', '@', "\t", "\r"), true)) {
            // Prefix with a single quote to neutralize the formula
            return "'" . $value;
        }
        
        return $value;
    }

    /**
     * Render the history admin page.
     *
     * @return void
     */
    public function render_page() {
        $current_page = isset($_GET['paged']) ? absint($_GET['paged']) : 1;
        $status_filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : '';
        $search_query = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $domain_filter = isset($_GET['domain']) ? sanitize_key(wp_unslash($_GET['domain'])) : '';
        $actor_filter = isset($_GET['actor']) ? sanitize_key(wp_unslash($_GET['actor'])) : '';
        $post_type_filter = isset($_GET['post_type']) ? sanitize_key(wp_unslash($_GET['post_type'])) : '';
        $correlation_id = isset($_GET['correlation_id']) ? sanitize_text_field(wp_unslash($_GET['correlation_id'])) : '';
        $date_from = isset($_GET['date_from']) ? sanitize_text_field(wp_unslash($_GET['date_from'])) : '';
        $date_to = isset($_GET['date_to']) ? sanitize_text_field(wp_unslash($_GET['date_to'])) : '';

        $history = $this->get_history(array(
            'page'   => $current_page,
            'status' => $status_filter,
            'search' => $search_query,
            'domain' => $domain_filter,
            'actor' => $actor_filter,
            'post_type' => $post_type_filter,
            'correlation_id' => $correlation_id,
            'date_from' => $date_from,
            'date_to' => $date_to,
            'fields' => 'list',
            'per_page' => $this->get_per_page(),
            'collapse' => $this->should_collapse($status_filter),
        ));

        $this->prepare_items_for_display($history['items']);
        $stats = $this->get_stats();

        // Pass handler to template for helper methods
        $history_handler = $this;
        $selectable_post_types = AIPS_Utilities::get_selectable_post_types();

        include AIPS_PLUGIN_DIR . 'templates/admin/history.php';
    }

    /**
     * Build and render timeline HTML for the History page sidebar.
     *
     * @param array $items Prepared history items for the current view.
     * @return void
     */
    public function render_timeline_html(array $items) {
        $timeline_items = array_slice($items, 0, self::TIMELINE_MAX_ITEMS);
        $now_timestamp = current_time('timestamp', true);
        $history_handler = $this;

        include AIPS_PLUGIN_DIR . 'templates/partials/history-timeline.php';
    }

    /**
     * Get the grouped date label used in timeline cards.
     *
     * @param int $timestamp Unix timestamp.
     * @param int|null $now_timestamp Optional reference timestamp.
     * @return string
     */
    public function get_timeline_group_label($timestamp, $now_timestamp = null) {
        $timestamp = (int) $timestamp;
        if ($timestamp <= 0) {
            return __('Older', 'ai-post-scheduler');
        }

        if ($now_timestamp === null) {
            $now_timestamp = current_time('timestamp', true);
        }

        $site_timezone = wp_timezone();
        $today = wp_date('Y-m-d', $now_timestamp, $site_timezone);
        $yesterday = wp_date('Y-m-d', $now_timestamp - DAY_IN_SECONDS, $site_timezone);
        $item_date = wp_date('Y-m-d', $timestamp, $site_timezone);

        if ($item_date === $today) {
            return __('Today', 'ai-post-scheduler');
        }

        if ($item_date === $yesterday) {
            return __('Yesterday', 'ai-post-scheduler');
        }

        if ($timestamp >= ($now_timestamp - WEEK_IN_SECONDS)) {
            return __('In the last week', 'ai-post-scheduler');
        }

        if ($timestamp >= ($now_timestamp - (30 * DAY_IN_SECONDS))) {
            return __('In the last month', 'ai-post-scheduler');
        }

        return __('Older', 'ai-post-scheduler');
    }

    /**
     * Enrich a list of history items with display-ready fields.
     *
     * Calls get_option() once per request so per-row template code does not
     * repeat the call for every item in the list.
     *
     * @param array $items Array of history item objects (passed by reference).
     * @return void
     */
    private function prepare_items_for_display( array &$items ) {
        $date_format = get_option('date_format');
        $time_format = get_option('time_format');
        $format      = $date_format . ' ' . $time_format;

        foreach ($items as $item) {
            $created_at = isset( $item->created_at ) ? $item->created_at : 0;
            $date_time  = is_numeric( $created_at )
                ? AIPS_DateTime::fromTimestampOrNull( absint( $created_at ) )
                : AIPS_DateTime::fromMysqlOrNull( (string) $created_at );

            if ( ! ( $date_time instanceof AIPS_DateTime ) ) {
                $item->formatted_date = '';
                continue;
            }

            $item->formatted_date = $date_time->toDisplay( $format );
            $item->relative_date = AIPS_DateTime::formatRelativeOrAbsolute($created_at);
            $item->duration_label = isset($item->duration_seconds) && $item->duration_seconds !== null
                ? $this->format_history_duration_label((int) $item->duration_seconds)
                : '';
            $item->warning_count = isset($item->warning_count) ? (int) $item->warning_count : 0;
            $item->error_count = isset($item->error_count) ? (int) $item->error_count : 0;
            $item->ai_call_count = isset($item->ai_call_count) ? (int) $item->ai_call_count : 0;
            if (!empty($item->latest_message)) {
                $latest_details = json_decode((string) $item->latest_message, true);
                if (is_array($latest_details) && !empty($latest_details['message'])) {
                    $item->latest_message = sanitize_text_field((string) $latest_details['message']);
                } elseif (strpos(ltrim((string) $item->latest_message), '{') === 0) {
                    $item->latest_message = '';
                }
            }
        }
    }

    /**
     * Group contiguous history items sharing the same creation method.
     *
     * Clusters runs of 2 or more adjacent items of the same activity type into
     * a collapsed group structure for cleaner list presentation.
     *
     * @param array $items    List of prepared history item objects.
     * @param int   $max_rows Maximum rows per group (0 = repository default).
     * @return array Array of group descriptors and individual item wrappers.
     */
    public function group_contiguous_items( array $items, int $max_rows = 0 ): array {
        if ( empty( $items ) ) {
            return array();
        }

        // Runs longer than the cap are split into consecutive groups, matching the
        // entry plan the repository paginates with.
        $max_rows = $max_rows >= 2 ? $max_rows : AIPS_History_Repository::GROUP_MAX_ROWS;

        // Entry sizes come from the repository planner, so rendered groups always match
        // the entries that pagination counted.
        $keys = array();
        foreach ( $items as $item ) {
            $keys[] = AIPS_History_Repository::normalize_method_key( isset( $item->creation_method ) ? $item->creation_method : null );
        }
        $sizes = AIPS_History_Repository::plan_entry_sizes( $keys, $max_rows );

        $grouped     = array();
        $i           = 0;
        $group_index = 1;

        foreach ( $sizes as $run_length ) {
            $current_item   = $items[ $i ];
            $current_method = $keys[ $i ];
            $j              = $i + $run_length;

            if ( $run_length >= 2 ) {
                $slice      = array_slice( $items, $i, $run_length );
                $completed  = 0;
                $failed     = 0;
                $processing = 0;
                $stalled    = 0;
                $partial    = 0;
                $post_types = array();
                $ids        = array();

                foreach ( $slice as $item ) {
                    $ids[] = (int) $item->id;
                    if ( $item->status === 'completed' || $item->status === 'indexed' ) {
                        $completed++;
                    } elseif ( $item->status === 'failed' ) {
                        $failed++;
                    } elseif ( $item->status === 'partial' ) {
                        $partial++;
                    } elseif ( $item->status === 'processing' ) {
                        if ( isset( $item->effective_status ) && $item->effective_status === 'stalled' ) {
                            $stalled++;
                        } else {
                            $processing++;
                        }
                    }
                    if ( ! empty( $item->post_type ) && ! in_array( $item->post_type, $post_types, true ) ) {
                        $post_types[] = $item->post_type;
                    }
                }

                $first_item = $slice[0];
                $last_item  = $slice[ $run_length - 1 ];

                $first_date = ! empty( $first_item->relative_date ) ? (string) $first_item->relative_date : '';
                $last_date  = ! empty( $last_item->relative_date ) ? (string) $last_item->relative_date : '';

                $grouped[] = array(
                    'is_group'        => true,
                    'group_id'        => 'grp_' . $group_index . '_' . $first_item->id,
                    'method'          => $current_method,
                    'label'           => self::get_creation_method_label( $current_method ),
                    'count'           => $run_length,
                    'items'           => $slice,
                    'completed_count' => $completed,
                    'failed_count'    => $failed,
                    'processing_count'=> $processing,
                    'stalled_count'   => $stalled,
                    'partial_count'   => $partial,
                    'post_types'      => $post_types,
                    'ids'             => $ids,
                    'first_date'      => $first_date,
                    'last_date'       => $last_date,
                );

                $group_index++;
                $i = $j;
            } else {
                $grouped[] = array(
                    'is_group' => false,
                    'item'     => $current_item,
                );
                $i++;
            }
        }

        return $grouped;
    }

    /**
     * Whether the History list collapses adjacent same-type runs for a status filter.
     *
     * Processing/stalled/failed views stay flat so each event is individually visible.
     *
     * @param string $status_filter Active status filter.
     * @return bool
     */
    public function should_collapse( string $status_filter ): bool {
        return !in_array($status_filter, array('processing', 'stalled', 'failed'), true);
    }

    /**
     * Render the table rows HTML (with contiguous grouping) for a list of items.
     * When filtered by a specific status (e.g. processing or failed), grouping is bypassed
     * to provide a clear, flat, un-nested list of individual generation events.
     *
     * @param array  $items Prepared history item objects.
     * @param string $status_filter Optional active status filter.
     * @param int    $max_rows Maximum rows per group (0 = repository default).
     * @return string HTML of rows.
     */
    public function render_table_rows_html( array $items, string $status_filter = '', int $max_rows = 0 ): string {
        $should_group = $this->should_collapse( $status_filter );
        $grouped_entries = $should_group ? $this->group_contiguous_items( $items, $max_rows ) : array_map( function( $item ) {
            return array( 'is_group' => false, 'item' => $item );
        }, $items );

        ob_start();
        foreach ( $grouped_entries as $entry ) {
            if ( $entry['is_group'] ) {
                $group = $entry;
                include AIPS_PLUGIN_DIR . 'templates/partials/history-group-row.php';
                foreach ( $entry['items'] as $item ) {
                    $is_child_row = true;
                    $group_id     = $entry['group_id'];
                    include AIPS_PLUGIN_DIR . 'templates/partials/history-row.php';
                }
            } else {
                $is_child_row = false;
                $group_id     = '';
                $item         = $entry['item'];
                include AIPS_PLUGIN_DIR . 'templates/partials/history-row.php';
            }
        }
        return (string) ob_get_clean();
    }
}

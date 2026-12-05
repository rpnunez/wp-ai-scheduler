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
	/**
	 * @var AIPS_History_Modal_Builder|null
	 */
	private $modal_builder;

	/**
	 * @return AIPS_History_Modal_Builder
	 */
	private function modal_builder() {
		if (null === $this->modal_builder) {
			$this->modal_builder = new AIPS_History_Modal_Builder($this->history_repository);
		}
		return $this->modal_builder;
	}

	/**
	 * Prepare view-model data for the History details modal.
	 *
	 * @param object $history_item History container record.
	 * @param bool   $format_dates Whether to format timestamps for display.
	 * @return array
	 */
	private function prepare_history_modal_view_data($history_item, $format_dates = false) {
		return $this->modal_builder()->prepare_history_modal_view_data($history_item, $format_dates);
	}

	/**
	 * Humanize a post type slug into a display label.
	 *
	 * @param string $post_type Post type slug.
	 * @return string
	 */
	public static function humanize_post_type_label($post_type) {
		return AIPS_History_Modal_Builder::humanize_post_type_label($post_type);
	}

	/**
	 * Get the number of history items to display per page.
	 *
	 * @param int $default Default items per page.
	 * @return int
	 */
	public function get_per_page($default = 50) {
		return $this->modal_builder()->get_per_page($default);
	}

	/**
	 * Format a duration in seconds for display.
	 *
	 * @param int|float|null $duration_seconds Duration in seconds.
	 * @return string
	 */
	public function format_duration_for_display($duration_seconds) {
		return $this->modal_builder()->format_duration_for_display($duration_seconds);
	}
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
        
        if (!$history_item || !$history_item->template_id) {
            AIPS_Ajax_Response::error(__('History item not found or no template associated.', 'ai-post-scheduler'));
        }
        
        $templates = new AIPS_Templates();
        $template = $templates->get($history_item->template_id);
        
        if (!$template) {
            AIPS_Ajax_Response::error(__('Template no longer exists.', 'ai-post-scheduler'));
        }
        
        $generator = new AIPS_Generator();
        $result = $generator->generate_post($template, null, null, array(
            'creation_method' => 'retry',
            'trigger_context' => array('detail' => sprintf(__('Retry of History #%d', 'ai-post-scheduler'), (int) $history_item->id)),
        ));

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

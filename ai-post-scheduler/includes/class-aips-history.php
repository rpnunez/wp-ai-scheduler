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
     * @var AIPS_History_Repository Repository for database operations
     */
    private $repository;

    /**
     * @var AIPS_History_Analytics_Repository Stats queries
     */
    private $analytics;

    /**
     * @var AIPS_History_Maintenance_Repository Closes stalled runs on "Clear in-progress"
     */
    private $maintenance;

    /**
     * Initialize history handler dependencies and AJAX hooks.
     *
     * @return void
     */
    public function __construct() {
        $this->repository  = new AIPS_History_Repository();
        $this->analytics   = AIPS_History_Analytics_Repository::instance();
        $this->maintenance = AIPS_History_Maintenance_Repository::instance();
        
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
            $closed  = $this->maintenance->close_stalled_processing_rows(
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
        $campaign_id = isset($_POST['campaign_id']) ? absint($_POST['campaign_id']) : 0;

        // Get max records limit from configuration
        $config = AIPS_Config::get_instance();
        $max_records = (int) $config->get_option('history_export_max_records', 10000);

        // Fetch all matching records
        $query_args = array(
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
        );
        if ($campaign_id > 0) {
            $query_args['campaign_id'] = $campaign_id;
        }
        $history = $this->get_history($query_args);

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
	 * @var AIPS_History_Modal_Builder|null
	 */
	private $modal_builder;

	/**
	 * @return AIPS_History_Modal_Builder
	 */
	private function modal_builder() {
		if (null === $this->modal_builder) {
			$this->modal_builder = new AIPS_History_Modal_Builder($this->repository);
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
    /**
     * Ajax get history logs.
     * @return mixed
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
        $campaign_id = isset($_POST['campaign_id']) ? absint(wp_unslash($_POST['campaign_id'])) : 0;
        $paged = isset($_POST['paged']) ? max(1, absint($_POST['paged'])) : 1;

        $query_args = array(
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
        );

        if ($campaign_id > 0) {
            $query_args['campaign_id'] = $campaign_id;
        }

        $history = $this->get_history($query_args);

        $this->prepare_items_for_display($history['items']);

        $items_html = !empty($history['items']) ? $this->render_table_rows_html($history['items'], $status_filter, isset($history['group_max_rows']) ? (int) $history['group_max_rows'] : 0) : '';

        ob_start();
        $this->render_pagination_html($history, $status_filter, $search_query);
        $pagination_html = ob_get_clean();

        AIPS_Ajax_Response::success(array(
            'items_html'      => $items_html,
			'timeline_html'   => $this->render_timeline_html($history['items']),
            'pagination_html' => $pagination_html,
            'paged'           => $paged,
            'stats'           => $this->get_stats($campaign_id > 0 ? array('campaign_id' => $campaign_id) : array()),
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
     * @param array $filters Optional filter arguments.
     * @return array
     */
    public function get_stats($filters = array()) {
        return $this->analytics->get_stats($filters);
    }

    /**
     * Get statistics for a specific template.
     *
     * @param int $template_id Template ID.
     * @return array
     */
    public function get_template_stats($template_id) {
        return $this->analytics->get_template_stats($template_id);
    }

    /**
     * Get statistics for all templates.
     *
     * @return array
     */
    public function get_all_template_stats() {
        return $this->analytics->get_all_template_stats();
    }

	/**
	 * @var AIPS_History_Renderer|null
	 */
	private $renderer;

	/**
	 * @return AIPS_History_Renderer
	 */
	private function renderer() {
		if (null === $this->renderer) {
			$this->renderer = new AIPS_History_Renderer();
		}
		return $this->renderer;
	}

	/**
	 * Render pagination html.
	 *
	 * @param mixed $history Parameter.
	 * @param mixed $status_filter Parameter.
	 * @param mixed $search_query Parameter.
	 * @return mixed
	 */
	public function render_pagination_html($history, $status_filter = '', $search_query = '') {
		return $this->renderer()->render_pagination_html($history, $status_filter, $search_query);
	}
    /**
     * Sanitize csv cell.
     *
     * @param mixed $value Parameter.
     * @return mixed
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
     * @param array $extra_args Optional extra query arguments (e.g. campaign_id, is_embedded).
     * @return void
     */
    public function render_page($extra_args = array()) {
        $current_page = isset($_GET['paged']) ? absint($_GET['paged']) : 1;
        $status_filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : '';
        $search_query = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $domain_filter = isset($_GET['domain']) ? sanitize_key(wp_unslash($_GET['domain'])) : '';
        $actor_filter = isset($_GET['actor']) ? sanitize_key(wp_unslash($_GET['actor'])) : '';
        $post_type_filter = isset($_GET['post_type']) ? sanitize_key(wp_unslash($_GET['post_type'])) : '';
        $correlation_id = isset($_GET['correlation_id']) ? sanitize_text_field(wp_unslash($_GET['correlation_id'])) : '';
        $date_from = isset($_GET['date_from']) ? sanitize_text_field(wp_unslash($_GET['date_from'])) : '';
        $date_to = isset($_GET['date_to']) ? sanitize_text_field(wp_unslash($_GET['date_to'])) : '';
        $campaign_id = isset($extra_args['campaign_id']) ? absint($extra_args['campaign_id']) : (isset($_GET['campaign_id']) ? absint($_GET['campaign_id']) : 0);
        $is_embedded = !empty($extra_args['is_embedded']);

        $query_args = array(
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
        );

        if ($campaign_id > 0) {
            $query_args['campaign_id'] = $campaign_id;
        }

        $history = $this->get_history($query_args);

        $this->prepare_items_for_display($history['items']);
        $stats = $this->get_stats($campaign_id > 0 ? array('campaign_id' => $campaign_id) : array());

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
		return $this->renderer()->render_timeline_html($items);
	}

	/**
	 * Get timeline group label.
	 *
	 * @param mixed $timestamp Parameter.
	 * @param mixed $now_timestamp Parameter.
	 * @return mixed
	 */
	public function get_timeline_group_label($timestamp, $now_timestamp = null) {
		return $this->renderer()->get_timeline_group_label($timestamp, $now_timestamp);
	}

	/**
	 * Group contiguous items.
	 *
	 * @param mixed $items Parameter.
	 * @param mixed $max_rows Parameter.
	 * @return mixed
	 */
	public function group_contiguous_items(array $items, int $max_rows = 0): array {
		return $this->renderer()->group_contiguous_items($items, $max_rows);
	}

	/**
	 * Should collapse.
	 *
	 * @param mixed $status_filter Parameter.
	 * @return mixed
	 */
	public function should_collapse(string $status_filter): bool {
		return $this->renderer()->should_collapse($status_filter);
	}

	/**
	 * Render table rows html.
	 *
	 * @param mixed $items Parameter.
	 * @param mixed $status_filter Parameter.
	 * @param mixed $max_rows Parameter.
	 * @return mixed
	 */
	public function render_table_rows_html(array $items, string $status_filter = '', int $max_rows = 0): string {
		return $this->renderer()->render_table_rows_html($items, $status_filter, $max_rows);
	}
	/**
	 * Build history timeline data (delegated for backward compatibility).
	 *
	 * @param mixed $container    History container.
	 * @param mixed $history_item History item.
	 * @param mixed $display_logs Display logs.
	 * @return mixed
	 */
	private function build_history_timeline_data($container, $history_item, $display_logs) {
		return $this->modal_builder()->build_history_timeline_data($container, $history_item, $display_logs);
	}

	/**
	 * Analyze history modal summary (delegated for backward compatibility).
	 *
	 * @param mixed $container History container.
	 * @param mixed $logs      History logs.
	 * @return mixed
	 */
	private function analyze_history_modal_summary($container, $logs) {
		return $this->modal_builder()->analyze_history_modal_summary($container, $logs);
	}

	/**
	 * Prepare items for display (delegated for backward compatibility).
	 *
	 * @param array $items History items.
	 * @return mixed
	 */
	private function prepare_items_for_display(array &$items) {
		return $this->renderer()->prepare_items_for_display($items);
	}

	/**
	 * Extract trigger metadata for a history modal (delegated for backward compatibility).
	 *
	 * @param array  $logs         History logs.
	 * @param object $history_item History item.
	 * @param array  $container    Container data.
	 * @return array
	 */
	private function extract_history_trigger_info($logs, $history_item, $container) {
		return $this->modal_builder()->extract_history_trigger_info($logs, $history_item, $container);
	}
}

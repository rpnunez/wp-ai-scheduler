<?php
/**
 * History Controller
 *
 * AJAX endpoints for the History page: bulk delete, clear, CSV export, row
 * details, the details modal, list reload and retry. Each handler checks the
 * nonce and capability, reads its input and answers through
 * AIPS_Ajax_Response; the work itself is done by the history repositories,
 * the renderer, the modal builder, the CSV exporter and the retry service.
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
 * Class AIPS_History_Controller
 */
class AIPS_History_Controller {

	/** @var AIPS_History_Repository */
	private $repository;

	/** @var AIPS_History_Analytics_Repository */
	private $analytics;

	/** @var AIPS_History_Maintenance_Repository */
	private $maintenance;

	/** @var AIPS_History_Renderer */
	private $renderer;

	/** @var AIPS_History_Modal_Builder|null */
	private $modal_builder;

	/** @var AIPS_History_Retry_Service|null */
	private $retry_service;

	/** @var AIPS_History_Csv_Exporter|null */
	private $exporter;

	/**
	 * Register the History AJAX hooks.
	 *
	 * Collaborators are optional so tests can pass doubles; the modal builder,
	 * retry service and exporter are created on first use.
	 *
	 * @param AIPS_History_Repository|null             $repository    History rows.
	 * @param AIPS_History_Analytics_Repository|null   $analytics     History stats.
	 * @param AIPS_History_Maintenance_Repository|null $maintenance   Closes stalled runs.
	 * @param AIPS_History_Renderer|null               $renderer      Row, timeline and pagination renderer.
	 * @param AIPS_History_Modal_Builder|null          $modal_builder Details modal view model.
	 * @param AIPS_History_Retry_Service|null          $retry_service Retries a row's generation.
	 * @param AIPS_History_Csv_Exporter|null           $exporter      CSV export writer.
	 */
	public function __construct(
		$repository = null,
		$analytics = null,
		$maintenance = null,
		$renderer = null,
		$modal_builder = null,
		$retry_service = null,
		$exporter = null
	) {
		$this->repository    = $repository ?: AIPS_History_Repository::instance();
		$this->analytics     = $analytics ?: AIPS_History_Analytics_Repository::instance();
		$this->maintenance   = $maintenance ?: AIPS_History_Maintenance_Repository::instance();
		$this->renderer      = $renderer ?: new AIPS_History_Renderer();
		$this->modal_builder = $modal_builder;
		$this->retry_service = $retry_service;
		$this->exporter      = $exporter;

		add_action('wp_ajax_aips_bulk_delete_history', array($this, 'ajax_bulk_delete_history'));
		add_action('wp_ajax_aips_clear_history', array($this, 'ajax_clear_history'));
		add_action('wp_ajax_aips_export_history', array($this, 'ajax_export_history'));
		add_action('wp_ajax_aips_get_history_details', array($this, 'ajax_get_history_details'));
		add_action('wp_ajax_aips_get_history_logs', array($this, 'ajax_get_history_logs'));
		add_action('wp_ajax_aips_get_history_modal_html', array($this, 'ajax_get_history_modal_html'));
		add_action('wp_ajax_aips_load_history_group', array($this, 'ajax_load_history_group'));
		add_action('wp_ajax_aips_reload_history', array($this, 'ajax_reload_history'));
		add_action('wp_ajax_aips_retry_generation', array($this, 'ajax_retry_generation'));
	}

	/**
	 * AJAX handler to bulk delete selected history records.
	 *
	 * @return void
	 */
	public function ajax_bulk_delete_history() {
		$this->verify_request();

		// A page can represent more IDs than PHP's max_input_vars allows.
		$raw = $_POST['ids'] ?? array();
		if (isset($_POST['ids_csv']) && is_string($_POST['ids_csv'])) {
			$csv = wp_unslash($_POST['ids_csv']);
			$raw = preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/D', $csv) ? explode(',', $csv) : array();
		}
		$ids = is_array($raw) ? array_values(array_unique(array_filter(array_map('absint', array_filter($raw, 'is_scalar'))))) : array();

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
		$this->verify_request();

		$status          = isset($_POST['status']) ? sanitize_text_field(wp_unslash($_POST['status'])) : 'processing';
		$older_than_days = isset($_POST['older_than_days']) ? absint($_POST['older_than_days']) : 0;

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
				'stats'   => $this->analytics->get_stats(),
			), $message);
		}

		$result = $this->repository->clear_history(array(
			'status'          => $status,
			'older_than_days' => $older_than_days,
		));

		if (empty($result['success'])) {
			AIPS_Ajax_Response::error(!empty($result['message']) ? $result['message'] : __('Failed to clear history.', 'ai-post-scheduler'));
		}

		$deleted_count = (int) ($result['deleted'] ?? 0);
		$message       = sprintf(_n('Cleared %d history entry.', 'Cleared %d history entries.', $deleted_count, 'ai-post-scheduler'), $deleted_count);

		AIPS_Ajax_Response::success(array(
			'deleted' => $deleted_count,
			'stats'   => $this->analytics->get_stats(),
		), $message);
	}

	/**
	 * AJAX handler to export history records as CSV.
	 *
	 * @return void
	 */
	public function ajax_export_history() {
		$this->verify_request();

		$filters     = AIPS_History_Filters::from_request($_POST);
		$max_records = (int) AIPS_Config::get_instance()->get_option('history_export_max_records', 10000);

		$history = $this->repository->get_history($filters->to_query_args(array(
			'page'     => 1,
			'per_page' => $max_records,
		)));

		$output = fopen('php://output', 'w');
		if ($output === false) {
			AIPS_Ajax_Response::error(__('Failed to open output stream for CSV export.', 'ai-post-scheduler'));
		}

		$exporter = $this->exporter();

		if (!headers_sent()) {
			header('Content-Type: text/csv; charset=utf-8');
			header('Content-Disposition: attachment; filename="' . $exporter->get_filename() . '"');
		}

		$exporter->write($output, !empty($history['items']) ? $history['items'] : array());

		fclose($output);
		AIPS_Request_Terminator::terminate('ajax_export_history');
	}

	/**
	 * AJAX handler to return details for a single history item.
	 *
	 * @return void
	 */
	public function ajax_get_history_details() {
		$this->verify_request();

		$history_item = $this->require_history_item(__('History item not found.', 'ai-post-scheduler'));

		$generation_log = array();
		if (!empty($history_item->generation_log)) {
			$generation_log = json_decode($history_item->generation_log, true);
		}

		AIPS_Ajax_Response::success(array(
			'id'                => $history_item->id,
			'status'            => $history_item->status,
			'created_at'        => $history_item->created_at,
			'completed_at'      => $history_item->completed_at,
			'generated_title'   => $history_item->generated_title,
			'generated_content' => $history_item->generated_content,
			'prompt'            => $history_item->prompt,
			'post_id'           => $history_item->post_id,
			'error_message'     => $history_item->error_message,
			'generation_log'    => $generation_log,
		));
	}

	/**
	 * AJAX handler to return the details modal view model for a history container.
	 *
	 * @return void
	 */
	public function ajax_get_history_logs() {
		$this->verify_request();

		$history_item = $this->require_history_item(__('History container not found.', 'ai-post-scheduler'));

		AIPS_Ajax_Response::success($this->modal_builder()->prepare_history_modal_view_data($history_item, false));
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
		$this->verify_request();

		$history_item = $this->require_history_item(__('History container not found.', 'ai-post-scheduler'));

		$modal_view    = $this->modal_builder()->prepare_history_modal_view_data($history_item, true);
		$container     = $modal_view['container'];
		$display_logs  = $modal_view['display_logs'];
		$filter_counts = $modal_view['filter_counts'];
		$timeline_data = isset($modal_view['timeline_data']) ? $modal_view['timeline_data'] : array();

		ob_start();
		include AIPS_PLUGIN_DIR . 'templates/partials/history-modal-content.php';
		$modal_html = ob_get_clean();

		AIPS_Ajax_Response::success(array(
			'modal_html' => $modal_html,
			'container'  => $container,
		));
	}

	/** Expand one bounded set of IDs captured by the original filtered page. */
	public function ajax_load_history_group() {
		$this->verify_request();
		$group = isset($_POST['group_id']) && is_string($_POST['group_id']) ? wp_unslash($_POST['group_id']) : '';
		$raw = isset($_POST['ids']) && is_string($_POST['ids']) ? wp_unslash($_POST['ids']) : '';
		$ids = explode(',', $raw);
		if (!preg_match('/^grp_[1-9][0-9]*_([1-9][0-9]*)$/D', $group, $matches)
			|| $matches[1] !== $ids[0] || count($ids) < 2 || count($ids) > AIPS_History_Repository::GROUP_MAX_ROWS
			|| count(array_unique($ids)) !== count($ids)
			|| !array_reduce($ids, static function ($ok, $id) {
				return $ok && (int) $id > 0 && (string) (int) $id === $id;
			}, true)) {
			AIPS_Ajax_Response::error(__('Invalid history group.', 'ai-post-scheduler'));
			return;
		}

		$items = $this->repository->get_list_rows(array_map('intval', $ids));
		if (count($items) !== count($ids)) {
			AIPS_Ajax_Response::error(__('History changed. Reload the page to refresh this group.', 'ai-post-scheduler'));
			return;
		}
		$this->renderer->prepare_items_for_display($items);
		AIPS_Ajax_Response::success(array('items_html' => $this->renderer->render_group_children($items, $group)));
	}

	/**
	 * AJAX handler to reload the history table and updated stats.
	 *
	 * Returns the latest items HTML (table body only), timeline HTML, pagination
	 * HTML, and stats so the client can refresh the view without a full page reload.
	 *
	 * @return void
	 */
	public function ajax_reload_history() {
		$this->verify_request();

		$filters = AIPS_History_Filters::from_request($_POST);
		$lazy = filter_var($_POST['lazy_groups'] ?? false, FILTER_VALIDATE_BOOLEAN);

		$history = $this->repository->get_history($filters->to_query_args(array(
			'lazy_groups' => $lazy,
			'fields'   => 'list',
			'per_page' => AIPS_History_Filters::per_page(),
			'collapse' => $this->renderer->should_collapse($filters->status),
		)));

		$this->renderer->prepare_items_for_display($history['items']);

		$items_html = !empty($history['items'])
			? $this->renderer->render_table_rows_html($history['items'], $filters->status, isset($history['group_max_rows']) ? (int) $history['group_max_rows'] : 0, $lazy)
			: '';

		ob_start();
		$this->renderer->render_pagination_html($history, $filters->status, $filters->search);
		$pagination_html = ob_get_clean();

		AIPS_Ajax_Response::success(array(
			'items_html'      => $items_html,
			'timeline_html'   => $lazy ? '' : $this->renderer->render_timeline_html($history['items']),
			'pagination_html' => $pagination_html,
			'paged'           => (int) ($history['current_page'] ?? $filters->page), // May be clamped to the last page.
			'stats'           => $this->analytics->get_stats($filters->stats_filters()),
		));
	}

	/**
	 * AJAX handler to retry generation for a history row.
	 *
	 * A row that points at a partial post is repaired in place; any other row
	 * is generated again (see AIPS_History_Retry_Service).
	 *
	 * @return void
	 */
	public function ajax_retry_generation() {
		$this->verify_request();

		$history_item = $this->require_history_item(__('History item not found.', 'ai-post-scheduler'));

		$result = $this->retry_service()->retry($history_item);

		if (is_wp_error($result)) {
			$response = array('message' => $result->get_error_message());

			// An incomplete repair also reports which components were and were not repaired.
			$data = $result->get_error_data();
			if ('aips_repair_incomplete' === $result->get_error_code() && is_array($data)) {
				$response = array_merge($response, $data);
			}

			AIPS_Ajax_Response::error($response);
			return;
		}

		AIPS_Ajax_Response::success($result);
	}

	/**
	 * Check the AJAX nonce and the manage_options capability.
	 *
	 * Sends an error response (which ends the request) when either fails.
	 *
	 * @return void
	 */
	private function verify_request() {
		if (!check_ajax_referer('aips_ajax_nonce', 'nonce', false)) {
			AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
	}

	/**
	 * Load the history row named by $_POST['history_id'].
	 *
	 * Sends an error response (which ends the request) when the ID is missing
	 * or the row does not exist.
	 *
	 * @param string $not_found_message Error message for a missing row.
	 * @return object
	 */
	private function require_history_item(string $not_found_message) {
		$history_id = isset($_POST['history_id']) ? absint($_POST['history_id']) : 0;

		if (!$history_id) {
			AIPS_Ajax_Response::error(__('Invalid history ID.', 'ai-post-scheduler'));
		}

		$history_item = $this->repository->get_by_id($history_id);

		if (!$history_item) {
			AIPS_Ajax_Response::error($not_found_message);
		}

		return $history_item;
	}

	/**
	 * @return AIPS_History_Modal_Builder
	 */
	private function modal_builder() {
		if (null === $this->modal_builder) {
			$this->modal_builder = new AIPS_History_Modal_Builder();
		}
		return $this->modal_builder;
	}

	/**
	 * @return AIPS_History_Retry_Service
	 */
	private function retry_service() {
		if (null === $this->retry_service) {
			$this->retry_service = new AIPS_History_Retry_Service();
		}
		return $this->retry_service;
	}

	/**
	 * @return AIPS_History_Csv_Exporter
	 */
	private function exporter() {
		if (null === $this->exporter) {
			$this->exporter = new AIPS_History_Csv_Exporter();
		}
		return $this->exporter;
	}
}

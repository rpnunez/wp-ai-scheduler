<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Builds the run metadata shown in the History modal header and Overview tab:
 * status, links, summary lines, detail cards, metrics and suggested action.
 */
class AIPS_History_Modal_Overview_Builder {
	/**
	 * Build container metadata for the logs modal.
	 *
	 * @param object $history_item  History container row.
	 * @param bool   $format_dates  Whether to convert times to human-readable strings.
	 * @return array<string,mixed>
	 */
	public function build_base_container($history_item, $format_dates = false) {
		$duration_seconds = $this->duration_seconds($history_item);
		$post_id = !empty($history_item->post_id) ? (int) $history_item->post_id : null;
		$post_urls = $this->post_urls($post_id);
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
			$actor_type = ($creation_method === 'stress_test' || strpos($creation_method, 'manual') !== false || strpos($creation_method, 'admin') !== false) ? 'admin' : 'system';
		}

		return array(
			'id' => (int) $history_item->id,
			'status' => $display_status,
			'status_class' => AIPS_History_Display_Format::status_class($display_status),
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
			'duration_label' => AIPS_History_Display_Format::duration_label($duration_seconds),
		);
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
	public function finalize($container, $analysis, $logs = array(), $display_logs = array()) {
		$raw_status  = isset($container['status']) ? (string) $container['status'] : '';
		$run_metrics = $this->run_metrics($logs, $display_logs);
		return array(
			'id' => isset($container['id']) ? (int) $container['id'] : 0,
			'header_title' => $this->header_title($container),
			'status' => $raw_status,
			'status_label' => $raw_status !== '' ? ucfirst($raw_status) : '',
			'status_class' => isset($container['status_class']) ? (string) $container['status_class'] : '',
			'header_actions' => $this->header_actions($container),
			'trigger_info' => isset($container['trigger_info']) ? $container['trigger_info'] : array(),
			'summary_lines' => $this->summary_lines($analysis),
			'summary_meta' => $this->summary_meta($container),
			'detail_cards' => $this->detail_cards($container),
			'run_metrics' => $run_metrics,
			'ai_request_count' => $run_metrics['ai_requests'],
			'root_issue' => !empty($container['error_message']) ? (string) $container['error_message'] : '',
			'suggested_action' => $this->suggested_action($container),
		);
	}

	/**
	 * Compute run telemetry metrics from normalized logs.
	 *
	 * @param array<int,array<string,mixed>> $logs         Normalized raw logs.
	 * @param array<int,array<string,mixed>> $display_logs Paired display logs.
	 * @return array<string,int>
	 */
	private function run_metrics($logs, $display_logs) {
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
	 * Build the modal header title shown above the log content.
	 *
	 * @param array<string,mixed> $container Base container metadata.
	 * @return string
	 */
	private function header_title($container) {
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
	 * @return array<int,array<string,string>>
	 */
	private function header_actions($container) {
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
	private function summary_lines($analysis) {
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
	private function summary_meta($container) {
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
	private function detail_cards($container) {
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

	/**
	 * Build history suggested action.
	 *
	 * @param mixed $container Parameter.
	 * @return mixed
	 */
	private function suggested_action($container) {
		$status = isset($container['status']) ? $container['status'] : '';
		if ($status === 'failed') {
			return !empty($container['template_name'])
				? __('Review the error and retry this run after correcting its template or AI configuration.', 'ai-post-scheduler')
				: __('Review the error and technical log before retrying the originating workflow.', 'ai-post-scheduler');
		}
		if ($status === 'stalled') {
			return __('No activity has been logged for a while. If it does not resume, use Clear In-Progress on the History page to close it, then retry the originating workflow.', 'ai-post-scheduler');
		}
		if ($status === 'processing') {
			return __('Allow the run to finish; reload History if it remains in progress unexpectedly.', 'ai-post-scheduler');
		}
		return '';
	}

	/**
	 * Calculate duration for a history container from its timestamps.
	 *
	 * @param object $history_item History container row.
	 * @return int|null
	 */
	private function duration_seconds($history_item) {
		$start = AIPS_History_Display_Format::to_unix_timestamp(isset($history_item->created_at) ? $history_item->created_at : null);
		$end = AIPS_History_Display_Format::to_unix_timestamp(isset($history_item->completed_at) ? $history_item->completed_at : null);

		if ($start === null || $end === null || $end < $start) {
			return null;
		}

		return $end - $start;
	}

	/**
	 * Build post and edit URLs for a linked post.
	 *
	 * @param int|null $post_id Linked post ID.
	 * @return array<string,string|null>
	 */
	private function post_urls($post_id) {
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
}

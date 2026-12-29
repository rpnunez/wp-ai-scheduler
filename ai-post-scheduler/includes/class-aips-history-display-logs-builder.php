<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Turns raw History log rows into the rows shown in the modal: normalizes them,
 * pairs AI requests with their responses, and counts rows per filter.
 */
class AIPS_History_Display_Logs_Builder {
	/** @var AIPS_History_Json_Tree_Renderer */
	private $json_tree;

	/**
	 * @param AIPS_History_Json_Tree_Renderer|null $json_tree Renderer for structured log details.
	 */
	public function __construct($json_tree = null) {
		$this->json_tree = $json_tree ?: new AIPS_History_Json_Tree_Renderer();
	}

	/**
	 * Normalize raw DB log rows into a consistent array structure.
	 *
	 * @param array $raw_logs Raw aips_history_log rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function normalize($raw_logs) {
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
				'type_class' => AIPS_History_Display_Format::type_class((int) $log->history_type_id),
				'timestamp' => isset($log->timestamp) ? (string) $log->timestamp : '',
				'details' => $details,
			);
		}

		return $logs;
	}

	/**
	 * Pair AI request/response logs in a single pass and prepare display rows.
	 *
	 * @param array<int,array<string,mixed>> $logs             Normalized logs.
	 * @param string                         $detail_id_prefix Unique prefix for detail panel IDs in this render.
	 * @return array<int,array<string,mixed>>
	 */
	public function build($logs, $detail_id_prefix) {
		$display_logs = array();
		$pending_requests = array();
		$detail_sequence = 0;

		foreach ($logs as $log) {
			if (AIPS_History_Ai_Phase::is_request($log)) {
				$phase_key = AIPS_History_Ai_Phase::derive_key($log);
				$display_logs[] = array(
					'timestamp' => $log['timestamp'],
					'timestamp_display' => AIPS_History_Display_Format::log_timestamp($log['timestamp']),
					'type_label' => __('AI Request / Response', 'ai-post-scheduler'),
					'type_class' => AIPS_History_Display_Format::type_class(5),
					'log_type' => AIPS_History_Ai_Phase::label($phase_key),
					'type_ids' => array('5'),
					'sections' => array(
						$this->build_section($log, __('AI Request', 'ai-post-scheduler'), $detail_sequence, $detail_id_prefix),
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

			if (AIPS_History_Ai_Phase::is_response($log)) {
				$phase_key = AIPS_History_Ai_Phase::derive_key($log);
				if (!empty($pending_requests[$phase_key])) {
					$display_index = array_shift($pending_requests[$phase_key]);
					$display_logs[$display_index]['sections'][] = $this->build_section($log, __('AI Response', 'ai-post-scheduler'), $detail_sequence, $detail_id_prefix);
					if (!in_array('6', $display_logs[$display_index]['type_ids'], true)) {
						$display_logs[$display_index]['type_ids'][] = '6';
					}
				} else {
					$display_logs[] = array(
						'timestamp' => $log['timestamp'],
						'timestamp_display' => AIPS_History_Display_Format::log_timestamp($log['timestamp']),
						'type_label' => __('AI Response', 'ai-post-scheduler'),
						'type_class' => AIPS_History_Display_Format::type_class(6),
						'log_type' => AIPS_History_Ai_Phase::label($phase_key),
						'type_ids' => array('6'),
						'sections' => array(
							$this->build_section($log, __('AI Response', 'ai-post-scheduler'), $detail_sequence, $detail_id_prefix),
						),
					);
				}
				$detail_sequence++;
				continue;
			}

			$display_logs[] = array(
				'timestamp' => $log['timestamp'],
				'timestamp_display' => AIPS_History_Display_Format::log_timestamp($log['timestamp']),
				'type_label' => $log['type_label'],
				'type_class' => $log['type_class'],
				'log_type' => $log['log_type'],
				'type_ids' => array((string) $log['history_type_id']),
				'sections' => array(
					$this->build_section($log, '', $detail_sequence, $detail_id_prefix),
				),
			);
			$detail_sequence++;
		}

		return $display_logs;
	}

	/**
	 * Build filter counts for rendered display rows.
	 *
	 * @param array<int,array<string,mixed>> $display_logs Prepared display rows.
	 * @return array<string,int>
	 */
	public function filter_counts($display_logs) {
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
	 * Prepare the detail-section payload for one rendered log section.
	 *
	 * @param array<string,mixed> $log             Normalized log entry.
	 * @param string              $section_label   Label displayed above the section.
	 * @param int                 $detail_sequence Unique detail panel sequence.
	 * @param string              $detail_id_prefix Unique detail panel prefix for this render.
	 * @return array<string,mixed>
	 */
	private function build_section($log, $section_label, $detail_sequence, $detail_id_prefix) {
		$extra = $this->extra_details($log);
		$raw_json = !empty($extra)
			? wp_json_encode($extra, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
			: '';

		return array(
			'label' => $section_label,
			'show_header' => $section_label !== '',
			'timestamp' => isset($log['timestamp']) ? $log['timestamp'] : '',
			'timestamp_display' => AIPS_History_Display_Format::log_timestamp(isset($log['timestamp']) ? $log['timestamp'] : ''),
			'message_html' => !empty($log['details']['message'])
				? AIPS_History_Display_Format::multiline_text($log['details']['message'])
				: '',
			'has_extra' => !empty($extra),
			'detail_id' => $detail_id_prefix . '-' . (int) $detail_sequence,
			'tree_html' => !empty($extra) ? $this->json_tree->render($extra) : '',
			'raw_json' => $raw_json ? $raw_json : '',
		);
	}

	/**
	 * Extract non-message details from a log entry.
	 *
	 * @param array<string,mixed> $log Normalized log entry.
	 * @return array<string,mixed>
	 */
	private function extra_details($log) {
		$details = !empty($log['details']) && is_array($log['details']) ? $log['details'] : array();
		unset($details['message'], $details['timestamp']);
		return $details;
	}
}

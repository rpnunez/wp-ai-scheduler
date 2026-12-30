<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Derives the Overview summary of a History run: what happened, its outcome,
 * and what changed.
 */
class AIPS_History_Run_Summary_Analyzer {
	/**
	 * Derive high-level summary insights from the container and its logs.
	 *
	 * @param array<string,mixed>               $container Prepared container payload.
	 * @param array<int,array<string,mixed>>    $logs      Normalized logs.
	 * @return array<string,string>
	 */
	public function analyze($container, $logs) {
		$creation_method = isset($container['creation_method']) ? (string) $container['creation_method'] : '';
		$template_name   = isset($container['template_name']) ? (string) $container['template_name'] : '';
		$status          = isset($container['status']) ? $container['status'] : '';

		$text = strtolower($creation_method . ' ' . $template_name);
		if ($creation_method === 'stress_test') {
			$what_happened = __('Stress test run', 'ai-post-scheduler');
		} elseif (strpos($text, 'content_index') !== false || strpos($text, 'content index') !== false) {
			$what_happened = __('Content indexing', 'ai-post-scheduler');
		} elseif (strpos($text, 'research') !== false) {
			$what_happened = __('Research run', 'ai-post-scheduler');
		} elseif (strpos($text, 'embedding') !== false) {
			$what_happened = __('Embeddings processing', 'ai-post-scheduler');
		} elseif (strpos($text, 'author') !== false && strpos($text, 'topic') !== false && strpos($creation_method, '_post') === false) {
			$what_happened = __('Author topic generation', 'ai-post-scheduler');
		} elseif (strpos($text, 'schedule') !== false) {
			$what_happened = __('Scheduled post generation', 'ai-post-scheduler');
		} else {
			$what_happened = AIPS_History_Ai_Phase::has_ai_activity($logs)
				? __('Post generation', 'ai-post-scheduler')
				: __('Automation task', 'ai-post-scheduler');
		}

		$outcome = in_array($status, array('completed', 'indexed'), true)
			? __('Success', 'ai-post-scheduler')
			: ($status === 'failed'
				? __('Failed', 'ai-post-scheduler')
				: ($status === 'stalled'
					? __('Stalled', 'ai-post-scheduler')
					: ($status === 'partial'
						? __('Partial', 'ai-post-scheduler')
						: ($status === 'terminated'
							? __('Terminated', 'ai-post-scheduler')
							: __('In progress', 'ai-post-scheduler')))));

		if ($creation_method === 'stress_test') {
			return array(
				'what_happened' => $what_happened,
				'outcome_label' => $outcome,
				'what_changed'  => $this->summarize_stress_test_logs($logs, $status),
			);
		}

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
			$dimensions = $this->find_detail_value($details, 'dimensions', $dimensions_found);
			if ($dimensions_found && (int) $dimensions > 0) {
				$saw_embedding = true;
				$embedding_dims = (int) $dimensions;
			}

			$relationships_found = false;
			$this->find_detail_value($details, 'relationships_saved', $relationships_found);
			if ($relationships_found) {
				$saw_relationships = true;
			}
			$this->scan_for_changes($details, $saw_title_change, $saw_content_change, $saw_image_change, $saw_published_result, $saw_draft_result);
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
		if ($status === 'failed') {
			$changes[] = __('Run ended with an error', 'ai-post-scheduler');
		}

		return array(
			'what_happened' => $what_happened,
			'outcome_label' => $outcome,
			'what_changed' => !empty($changes) ? implode('; ', $changes) : __('No major content changes detected', 'ai-post-scheduler'),
		);
	}

	/**
	 * Summarize test-case outcomes for a stress_test container.
	 *
	 * @param array<int,array<string,mixed>> $logs   Normalized logs.
	 * @param string                         $status Container status.
	 * @return string
	 */
	private function summarize_stress_test_logs($logs, $status) {
		$totals       = null;
		$passed_cases = 0;
		$failed_cases = 0;

		foreach ($logs as $log) {
			$details = !empty($log['details']) && is_array($log['details']) ? $log['details'] : array();
			if (isset($log['history_type_id']) && (int) $log['history_type_id'] === AIPS_History_Type::SESSION_METADATA) {
				$payload = isset($details['output']) && is_array($details['output'])
					? $details['output']
					: (isset($details['context']) && is_array($details['context']) ? $details['context'] : array());
				if (isset($payload['totals']) && is_array($payload['totals'])) {
					$totals = $payload['totals'];
				}
			}

			$context = isset($details['context']) && is_array($details['context']) ? $details['context'] : array();
			if (!empty($context['case']) && !empty($context['case_outcome'])) {
				if ($context['case_outcome'] === 'passed') {
					$passed_cases++;
				} elseif ($context['case_outcome'] === 'failed') {
					$failed_cases++;
				}
			}
		}

		if (is_array($totals) && !empty($totals['cases'])) {
			$total  = (int) $totals['cases'];
			$passed = isset($totals['passed']) ? (int) $totals['passed'] : 0;
		} else {
			$total  = $passed_cases + $failed_cases;
			$passed = $passed_cases;
		}

		if ($total > 0) {
			$failed = max(0, $total - $passed);
			if ($failed > 0) {
				/* translators: 1: passed count, 2: total count, 3: failed count */
				return sprintf(__('%1$d/%2$d test cases passed; %3$d failed', 'ai-post-scheduler'), $passed, $total, $failed);
			}
			/* translators: 1: passed count, 2: total count */
			return sprintf(__('%1$d/%2$d test cases passed', 'ai-post-scheduler'), $passed, $total);
		}

		if ($status === 'terminated') {
			return __('Stress test run stopped before completing any test cases', 'ai-post-scheduler');
		}

		return __('Stress test execution recorded', 'ai-post-scheduler');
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
	private function find_detail_value($value, $key, &$found) {
		if (!is_array($value)) {
			return null;
		}

		if (array_key_exists($key, $value)) {
			$found = true;
			return $value[$key];
		}

		foreach ($value as $child) {
			$result = $this->find_detail_value($child, $key, $found);
			if ($found) {
				return $result;
			}
		}

		return null;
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
	private function scan_for_changes($value, &$saw_title_change, &$saw_content_change, &$saw_image_change, &$saw_published_result, &$saw_draft_result) {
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
			$this->scan_for_changes($child, $saw_title_change, $saw_content_change, $saw_image_change, $saw_published_result, $saw_draft_result);
		}
	}
}

<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Works out what triggered a History run and how, for the modal Overview tab.
 */
class AIPS_History_Trigger_Resolver {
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
	public function resolve($logs, $history_item, $container) {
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
			$source     = $this->legacy_source($history_item);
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
	private function legacy_source($history_item) {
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
}

<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Assembles the History details modal payload from focused collaborators:
 * display logs, trigger info, run summary, Overview metadata and Timeline.
 */
class AIPS_History_Modal_Builder {

	/** @var AIPS_History_Display_Logs_Builder */
	private $display_logs_builder;

	/** @var AIPS_History_Trigger_Resolver */
	private $trigger_resolver;

	/** @var AIPS_History_Run_Summary_Analyzer */
	private $summary_analyzer;

	/** @var AIPS_History_Modal_Overview_Builder */
	private $overview_builder;

	/** @var AIPS_History_Timeline_Builder */
	private $timeline_builder;

	/**
	 * @param AIPS_History_Display_Logs_Builder|null   $display_logs_builder Builds normalized and paired log rows.
	 * @param AIPS_History_Trigger_Resolver|null       $trigger_resolver     Resolves what triggered the run.
	 * @param AIPS_History_Run_Summary_Analyzer|null   $summary_analyzer     Derives the run summary.
	 * @param AIPS_History_Modal_Overview_Builder|null $overview_builder     Builds Overview metadata.
	 * @param AIPS_History_Timeline_Builder|null       $timeline_builder     Builds the Timeline tab.
	 */
	public function __construct(
		?AIPS_History_Display_Logs_Builder $display_logs_builder = null,
		?AIPS_History_Trigger_Resolver $trigger_resolver = null,
		?AIPS_History_Run_Summary_Analyzer $summary_analyzer = null,
		?AIPS_History_Modal_Overview_Builder $overview_builder = null,
		?AIPS_History_Timeline_Builder $timeline_builder = null
	) {
		$this->display_logs_builder = $display_logs_builder ?: new AIPS_History_Display_Logs_Builder();
		$this->trigger_resolver     = $trigger_resolver ?: new AIPS_History_Trigger_Resolver();
		$this->summary_analyzer     = $summary_analyzer ?: new AIPS_History_Run_Summary_Analyzer();
		$this->overview_builder     = $overview_builder ?: new AIPS_History_Modal_Overview_Builder();
		$this->timeline_builder     = $timeline_builder ?: new AIPS_History_Timeline_Builder();
	}

	/**
	 * Build the full view model for the History details modal.
	 *
	 * @param object $history_item History container row, with its log rows in ->log.
	 * @param bool   $format_dates Whether to convert times to human-readable strings.
	 * @return array{container:array,logs:array,display_logs:array,filter_counts:array,timeline_data:array}
	 */
	public function prepare_history_modal_view_data($history_item, $format_dates = false) {
		$logs = $this->display_logs_builder->normalize(isset($history_item->log) ? $history_item->log : array());
		$container = $this->overview_builder->build_base_container($history_item, $format_dates);
		$container['trigger_info'] = $this->trigger_resolver->resolve($logs, $history_item, $container);
		$analysis = $this->summary_analyzer->analyze($container, $logs);
		$container_id = isset($container['id']) ? (int) $container['id'] : 0;
		$detail_id_prefix = 'aips-log-detail-' . $container_id . '-' . (int) (microtime(true) * 1000000) . '-' . mt_rand(1000, 9999);
		$display_logs = $this->display_logs_builder->build($logs, $detail_id_prefix);
		$filter_counts = $this->display_logs_builder->filter_counts($display_logs);
		$container = $this->overview_builder->finalize($container, $analysis, $logs, $display_logs);
		$timeline_data = $this->timeline_builder->build($container, $history_item, $display_logs);

		return array(
			'container' => $container,
			'logs' => $logs,
			'display_logs' => $display_logs,
			'filter_counts' => $filter_counts,
			'timeline_data' => $timeline_data,
		);
	}
}

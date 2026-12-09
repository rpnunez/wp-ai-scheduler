<?php
/** Dispatches a finite Bench bulk workload through AIPS_Bulk_Generator_Service. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Bulk_Dispatcher {
	public function dispatch(string $run_id): void {
		$store = new AIPS_Bench_Run_Store();
		$state = $store->read($run_id);
		if ($store->active_id() !== $run_id || $state['stop_requested'] || 'cleaned' === $state['phase']) {
			return;
		}
		$fixtures = (new AIPS_Bench_Fixture_Manager())->owned($run_id);
		$template_id = (int) ($fixtures['templates'][0] ?? 0);
		$template = $template_id ? (new AIPS_Template_Repository())->get_by_id($template_id) : null;
		if (!$template) {
			throw new RuntimeException('Bench bulk dispatch requires an owned template.');
		}
		$workload = $state['scenario']['workload'];
		$count = max(1, (int) $workload['schedules'] * (int) $workload['posts_per_schedule']);
		$items = array();
		for ($i = 0; $i < $count; $i++) {
			$items[] = 'AIPS Bench bulk topic ' . ($i + 1);
		}
		$generator = new AIPS_Generator();
		$service = new AIPS_Bulk_Generator_Service();
		$service->run($items, function ($topic) use ($generator, $template, $run_id, &$items) {
			$index = array_search($topic, $items, true);
			$slot = 'bulk:0:item:' . (false === $index ? 0 : (int) $index);
			return $generator->generate_post($template, null, $topic, array(
				'creation_method' => 'bulk_generate',
				'trigger_context' => array('bench_run_id' => $run_id, 'schedule_slot' => $slot, 'detail' => 'AIPS Bench bulk generation'),
			));
		}, array(
			'queue_job_type' => '',
			'history_type' => 'aips_bench_bulk_generation',
			'trigger_name' => 'aips_bench_bulk_dispatch',
			'user_action' => 'aips_bench_bulk_dispatch',
			'history_meta' => array('bench_run_id' => $run_id),
			'error_formatter' => static function ($topic, $message) { return sprintf('%s: %s', (string) $topic, $message); },
		));
	}
}

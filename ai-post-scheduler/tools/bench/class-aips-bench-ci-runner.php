<?php
/** Controlled CI scheduling: actual handlers and persistence, explicit accelerated tick boundaries. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_CI_Runner {
	public function execute(string $run_id, AIPS_Bench_Scenario $scenario): array {
		if (!defined('WP_TESTS_DIR')) {
			throw new RuntimeException('CI runner requires the WordPress test harness.');
		}
		// Match the existing PHPUnit state-reset listener: retain bindings but
		// discard request-cached services so another scenario's provider cannot leak.
		$container = AIPS_Container::get_instance();
		$property = new ReflectionProperty($container, 'singletons');
		$property->setAccessible(true);
		$previous = $property->getValue($container);
		$property->setValue($container, array());
		// The scheduler owns repository objects with memoized cache drivers. The
		// PHPUnit factory reset does not refresh those objects on its static instance.
		$scheduler_property = new ReflectionProperty(AIPS_Scheduler::class, 'instance');
		$scheduler_property->setAccessible(true);
		$previous_scheduler = $scheduler_property->getValue();
		$scheduler_property->setValue(null, null);
		$hook = AIPS_Batch_Queue_Service::HOOK;
		$definition = (new AIPS_Cron_Registry())->get_dispatch_handlers('cron')[$hook];
		$registered = false === has_action($hook);
		if ($registered) {
			add_action($hook, $definition['callback'], 10, $definition['accepted_args']);
		}
		try {
			return $this->execute_workload($run_id, $scenario);
		} finally {
			if ($registered) {
				remove_action($hook, $definition['callback'], 10);
			}
			$property->setValue($container, $previous);
			$scheduler_property->setValue(null, $previous_scheduler);
		}
	}

	private function execute_workload(string $run_id, AIPS_Bench_Scenario $scenario): array {
		$d = $scenario->to_array();
		if ('template_schedule' !== $d['workload']['path'] || 1 !== $d['workload']['arrival']['bursts']) {
			throw new RuntimeException('This CI adapter currently supports one template-schedule burst.');
		}
		global $wpdb;
		$started = microtime(true);
		$queries_before = $wpdb->num_queries;
		$store = new AIPS_Bench_Run_Store();
		$fixtures = (new AIPS_Bench_Fixture_Manager())->owned($run_id);
		$repository = new AIPS_Schedule_Repository();
		$due = AIPS_DateTime::now()->timestamp() - 1;
		$identities = array();
		$logical = array();
		foreach ($fixtures['schedules'] as $index => $id) {
			$repository->update($id, array('is_active' => 1, 'next_run' => $due));
			for ($i = 0; $i < $d['workload']['posts_per_schedule']; $i++) {
				$identities[] = $run_id . ':' . $id . ':' . $due . ':' . $i;
				$logical[end($identities)] = 'schedule:' . $index . ':burst:0:item:' . $i;
			}
		}
		$store->mutate($run_id, static function ($state) use ($identities, $logical) {
			$state['expected_identities'] = $identities;
			$state['logical_identities'] = $logical;
			$state['load_started_at'] = microtime(true);
			return $state;
		});
		$store->transition($run_id, 'load');
		$scheduler = AIPS_Scheduler::instance();
		$scheduler->process();
		$jobs = AIPS_Container::get_instance()->get_job_repository();
		$manager = AIPS_Container::get_instance()->get_job_manager();
		$ticks = 0;
		$max_ticks = max(100, $scenario->total_posts() * 10);
		while ($ticks < $max_ticks) {
			$owned_jobs = array_filter($jobs->get_open_jobs(), static function ($job) use ($fixtures) {
				return in_array((int) ($job->get_payload()['schedule_id'] ?? 0), $fixtures['schedules'], true);
			});
			$legacy_slices = $this->pending_slices($fixtures['schedules']);
			if (!$owned_jobs && !$legacy_slices) {
				break;
			}
			foreach ($owned_jobs as $job) {
				if ($ticks++ >= $max_ticks) {
					break;
				}
				// Advance only the runner's event boundary. Job handlers, locks,
				// retry decisions and database writes remain production code.
				AIPS_Cache::reset_request_cache();
				$manager->handle_tick($job->get_job_id());
			}
			foreach ($legacy_slices as $slice) {
				if ($ticks++ >= $max_ticks) {
					break;
				}
				// WP-Cron removes a single event before invoking its registered callback.
				AIPS_Cache::reset_request_cache();
				wp_unschedule_event($slice['timestamp'], AIPS_Batch_Queue_Service::HOOK, $slice['args']);
				do_action_ref_array(AIPS_Batch_Queue_Service::HOOK, $slice['args']);
			}
		}
		return array(
			'run_id' => $run_id, 'evidence_class' => 'controlled_ci',
			'correctness' => (new AIPS_Bench_Verifier())->verify($run_id),
			'metrics' => array('queries' => $wpdb->num_queries - $queries_before, 'duration_seconds' => microtime(true) - $started, 'peak_memory_bytes' => memory_get_peak_usage(true), 'ticks' => $ticks),
			'website_capacity' => array('verdict' => 'unsupported', 'reason' => 'Controlled CI ticks do not measure web-runtime capacity.'),
		);
	}

	private function pending_slices(array $schedule_ids): array {
		$slices = array();
		foreach (_get_cron_array() ?: array() as $timestamp => $hooks) {
			foreach ($hooks[AIPS_Batch_Queue_Service::HOOK] ?? array() as $event) {
				if (in_array((int) ($event['args'][0] ?? 0), $schedule_ids, true)) {
					$slices[] = array('timestamp' => (int) $timestamp, 'args' => $event['args']);
				}
			}
		}
		return $slices;
	}
}

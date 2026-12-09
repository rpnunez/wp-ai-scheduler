<?php
/** Repository-backed fixtures with write-ahead names for interrupted creation recovery. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Fixture_Manager {
	private AIPS_Bench_Run_Store $store;

	public function __construct() {
		$this->store = new AIPS_Bench_Run_Store();
	}

	private function intent(string $id, string $kind, string $name, array $data): void {
		$this->store->mutate($id, static function ($state) use ($kind, $name, $data) {
			if (isset($state['intents'][$name])) {
				throw new RuntimeException('Fixture seeding already attempted; reconcile before retrying.');
			}
			$state['intents'][$name] = array('kind' => $kind, 'name' => $name, 'data' => $data, 'id' => null);
			return $state;
		});
	}

	private function created(string $id, string $name, $entity_id): int {
		if (!$entity_id) {
			throw new RuntimeException('Fixture persistence failed: ' . $name);
		}
		$this->store->mutate($id, static function ($state) use ($name, $entity_id) {
			$state['intents'][$name]['id'] = (int) $entity_id;
			return $state;
		});
		return (int) $entity_id;
	}

	public function seed(string $run_id, AIPS_Bench_Scenario $scenario): array {
		$this->store->read($run_id);
		if ($this->store->active_id() !== $run_id) {
			throw new RuntimeException('Run does not own this site.');
		}
		$templates = new AIPS_Template_Repository();
		$schedules = new AIPS_Schedule_Repository();
		$w = $scenario->to_array()['workload'];
		$owned = array('templates' => array(), 'schedules' => array());
		for ($i = 0; $i < $w['templates']; $i++) {
			$name = 'aips-bench:' . $run_id . ':template:' . $i;
			$data = array('name' => $name, 'prompt_template' => 'Write a practical article about {{topic}}.', 'post_status' => $w['post_status'], 'post_quantity' => $w['posts_per_schedule'], 'is_active' => 1, 'generate_featured_image' => 0, 'generate_slug' => 0);
			$this->intent($run_id, 'template', $name, $data);
			$owned['templates'][] = $this->created($run_id, $name, $templates->create($data));
		}
		for ($i = 0; $i < $w['schedules']; $i++) {
			$name = 'aips-bench:' . $run_id . ':schedule:' . $i;
			$data = array('title' => $name, 'template_id' => $owned['templates'][$i % count($owned['templates'])], 'frequency' => 'once', 'next_run' => AIPS_DateTime::now()->timestamp() + DAY_IN_SECONDS, 'is_active' => 0, 'topic' => $name);
			$this->intent($run_id, 'schedule', $name, $data);
			$owned['schedules'][] = $this->created($run_id, $name, $schedules->create($data));
		}
		$this->store->transition($run_id, 'seeded');
		return $owned;
	}

	/** Resolve exact journaled names if a process died before recording the inserted ID. */
	public function owned(string $run_id): array {
		$owned = array('templates' => array(), 'schedules' => array());
		$templates = new AIPS_Template_Repository();
		$schedules = new AIPS_Schedule_Repository();
		foreach ($this->store->read($run_id)['intents'] as $intent) {
			$is_template = 'template' === $intent['kind'];
			$repo = $is_template ? $templates : $schedules;
			$rows = $intent['id'] ? array($repo->get_by_id($intent['id'])) : $repo->get_all();
			foreach ($rows as $row) {
				if (!$row) {
					continue;
				}
				$name = $is_template ? $row->name : $row->title;
				if ($name === $intent['name']) {
					$owned[$is_template ? 'templates' : 'schedules'][] = (int) $row->id;
				}
			}
		}
		return $owned;
	}

	public function cleanup(string $run_id, bool $dry_run = false): array {
		$owned = $this->owned($run_id);
		$owned['posts'] = (new AIPS_Bench_Repository())->posts($run_id);
		if ($dry_run) {
			return $owned;
		}
		$state = $this->store->read($run_id);
		if (!empty($state['workers'])) {
			throw new RuntimeException('Owned inline workers have not quiesced; refusing fixture deletion.');
		}
		// A long-lived CLI controller must not reuse an option snapshot from
		// before independent cron requests changed WordPress's event queue.
		wp_cache_delete('cron', 'options');
		wp_cache_delete('alloptions', 'options');
		foreach ($state['owned_events'] ?? array() as $event) {
			if (in_array($run_id, $event['args'], true)) {
				(new AIPS_Cron_Manager())->clear_hook($event['hook'], $event['args']);
			}
		}
		$schedule_ids = array();
		foreach ($state['intents'] as $intent) {
			if ('schedule' === $intent['kind'] && $intent['id']) {
				$schedule_ids[] = (int) $intent['id'];
			}
		}
		foreach ($schedule_ids as $schedule_id) {
			(new AIPS_Batch_Queue_Service())->clear_pending_slices($schedule_id);
		}
		$jobs = AIPS_Container::get_instance()->get_job_repository();
		$manager = AIPS_Container::get_instance()->get_job_manager();
		foreach ($jobs->query(array(), 10000) as $job) {
			if (!in_array((int) ($job->get_payload()['schedule_id'] ?? 0), $schedule_ids, true)) {
				continue;
			}
			if ('running' === $job->get_status()) {
				throw new RuntimeException('Owned worker is running; cleanup must wait for quiescence.');
			}
			$manager->cancel($job->get_job_id());
			$jobs->delete($job->get_job_id());
		}
		foreach ((new AIPS_Bench_Repository())->posts($run_id) as $post_id) {
			(new AIPS_History_Repository())->delete_by_post_id($post_id);
			wp_delete_post($post_id, true);
		}
		$schedules = new AIPS_Schedule_Repository();
		$templates = new AIPS_Template_Repository();
		foreach ($owned['schedules'] as $id) {
			$schedules->delete($id);
		}
		foreach ($owned['templates'] as $id) {
			$templates->delete($id);
		}
		$owned['setting_conflicts'] = $this->store->restore_options($run_id);
		$this->store->transition($run_id, 'cleaned');
		$this->store->release($run_id);
		return $owned;
	}
}

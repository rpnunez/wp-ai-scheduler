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
		$owned = array('templates' => array(), 'schedules' => array(), 'authors' => array(), 'topics' => array());
		if (in_array($w['path'], array('author_posts', 'mixed'), true)) {
			$authors = new AIPS_Authors_Repository();
			$topics = new AIPS_Author_Topics_Repository();
			for ($i = 0; $i < $w['authors']; $i++) {
				$name = 'aips-bench:' . $run_id . ':author:' . $i;
				$data = array('name' => $name, 'field_niche' => 'AIPS Bench', 'description' => 'Owned deterministic Bench author.', 'topic_generation_is_active' => 0, 'post_generation_is_active' => 1, 'post_status' => $w['post_status'], 'max_posts_per_topic' => 1, 'scheduled_post_generation_quantity' => 1, 'is_active' => 1);
				$this->intent($run_id, 'author', $name, $data);
				$owned['authors'][] = $this->created($run_id, $name, $authors->create($data));
				for ($j = 0; $j < $w['topics_per_author']; $j++) {
					$topic_name = 'aips-bench:' . $run_id . ':topic:' . $i . ':' . $j;
					$topic_data = array('author_id' => $owned['authors'][$i], 'topic_title' => $topic_name, 'topic_prompt' => 'Write a practical Bench article.', 'status' => 'approved', 'score' => 100);
					$this->intent($run_id, 'topic', $topic_name, $topic_data);
					$owned['topics'][] = $this->created($run_id, $topic_name, $topics->create($topic_data));
				}
			}
			if ('author_posts' === $w['path']) {
				$this->store->transition($run_id, 'seeded');
				return $owned;
			}
		}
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
		$owned = array('templates' => array(), 'schedules' => array(), 'authors' => array(), 'topics' => array());
		$templates = new AIPS_Template_Repository();
		$schedules = new AIPS_Schedule_Repository();
		$authors = new AIPS_Authors_Repository();
		$topics = new AIPS_Author_Topics_Repository();
		foreach ($this->store->read($run_id)['intents'] as $intent) {
			$is_template = 'template' === $intent['kind'];
			$is_schedule = 'schedule' === $intent['kind'];
			$is_author = 'author' === $intent['kind'];
			$repo = $is_template ? $templates : ($is_schedule ? $schedules : ($is_author ? $authors : $topics));
			$rows = $intent['id'] ? array($repo->get_by_id($intent['id'])) : $repo->get_all();
			foreach ($rows as $row) {
				if (!$row) {
					continue;
				}
				$name = $is_template ? $row->name : ($is_schedule ? $row->title : ($is_author ? $row->name : $row->topic_title));
				if ($name === $intent['name']) {
					$key = $is_template ? 'templates' : ($is_schedule ? 'schedules' : ($is_author ? 'authors' : 'topics'));
					$owned[$key][] = (int) $row->id;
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
		$topic_ids = $owned['topics'];
		if ($topic_ids) {
			(new AIPS_Author_Topic_Logs_Repository())->delete_by_topic_ids($topic_ids);
			$topic_repo = new AIPS_Author_Topics_Repository();
			foreach ($topic_ids as $topic_id) { $topic_repo->delete($topic_id); }
		}
		$author_ids = array_map('intval', $owned['authors']);
		$jobs = AIPS_Container::get_instance()->get_job_repository();
		$manager = AIPS_Container::get_instance()->get_job_manager();
		foreach ($jobs->query(array(), 10000) as $job) {
			$payload = $job->get_payload();
			$is_author_job = 'author_topic_embeddings' === $job->get_job_type()
				&& in_array((int) ($payload['author_id'] ?? 0), $author_ids, true);
			if (!$is_author_job) {
				continue;
			}
			if ('running' === $job->get_status()) {
				throw new RuntimeException('Owned author worker is running; cleanup must wait for quiescence.');
			}
			$manager->cancel($job->get_job_id());
			$jobs->delete($job->get_job_id());
		}
		$author_repo = new AIPS_Authors_Repository();
		foreach ($owned['authors'] as $author_id) { $author_repo->delete($author_id); }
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

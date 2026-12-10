<?php
/** Run ownership and crash-surviving intent journal, stored without autoloading. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Run_Store {
	private const LEASE = 'aips_bench_active_lease';
	private AIPS_Bench_Repository $repository;

	public function __construct() {
		$this->repository = new AIPS_Bench_Repository();
	}

	private function key(string $run_id): string {
		if (!preg_match('/^[a-f0-9-]{36}$/D', $run_id)) {
			throw new InvalidArgumentException('Invalid Bench run ID.');
		}
		return 'aips_bench_run_' . $run_id;
	}

	public function create(AIPS_Bench_Scenario $scenario): string {
		$id = wp_generate_uuid4();
		$now = AIPS_DateTime::now()->timestamp();
		$lease = array('run_id' => $id, 'blog_id' => get_current_blog_id(), 'created_at' => $now);
		if (!$this->repository->insert(self::LEASE, $lease)) {
			$existing = $this->repository->read(self::LEASE);
			if (!$this->reclaim_expired_lease($existing, $now) || !$this->repository->insert(self::LEASE, $lease)) {
				throw new RuntimeException('Another Bench run owns this site. Inspect/clean it before starting another run.');
			}
		}
		$state = array(
			'run_id' => $id, 'phase' => 'created', 'revision' => 0, 'created_at' => $now,
			'heartbeat_at' => $now, 'expires_at' => $now + $scenario->to_array()['limits']['max_total_seconds'],
			'blog_id' => get_current_blog_id(), 'site' => hash('sha256', home_url()),
			'scenario' => $scenario->to_array(), 'scenario_hash' => $scenario->hash(),
			'intents' => array(), 'settings' => array(), 'events' => array(), 'stop_requested' => false,
		);
		if (!$this->repository->insert($this->key($id), $state)) {
			$this->release($id);
			throw new RuntimeException('Could not persist Bench run.');
		}
		return $id;
	}

	/** Reclaim only a definitely expired, quiescent lease owned by its recorded run. */
	private function reclaim_expired_lease($lease, int $now): bool {
		if (!is_array($lease) || empty($lease['run_id']) || !preg_match('/^[a-f0-9-]{36}$/D', (string) $lease['run_id'])) {
			return false;
		}
		$state = $this->repository->read($this->key((string) $lease['run_id']));
		if (!is_array($state) || (int) ($state['expires_at'] ?? 0) > $now || !empty($state['workers'])) {
			return false;
		}
		return $this->repository->compare_swap(self::LEASE, $lease, null);
	}

	public function read(string $run_id): array {
		$state = $this->repository->read($this->key($run_id));
		if (null === $state) {
			throw new RuntimeException('Bench run not found.');
		}
		return $state;
	}

	/** Optimistic concurrency prevents parallel workers overwriting each other's journal. */
	public function mutate(string $run_id, callable $change): array {
		for ($attempt = 0; $attempt < 10; $attempt++) {
			$before = $this->read($run_id);
			$after = $change($before);
			$after['revision'] = $before['revision'] + 1;
			if ($this->repository->compare_swap($this->key($run_id), $before, $after)) {
				return $after;
			}
		}
		throw new RuntimeException('Bench state contention; refusing to lose evidence.');
	}

	public function transition(string $run_id, string $phase): void {
		$this->mutate($run_id, static function ($state) use ($phase) {
			$state['phase'] = $phase;
			$state['heartbeat_at'] = AIPS_DateTime::now()->timestamp();
			return $state;
		});
	}

	public function active_id(): ?string {
		$lease = $this->repository->read(self::LEASE);
		return $lease['run_id'] ?? null;
	}

	public function release(string $run_id): bool {
		$lease = $this->repository->read(self::LEASE);
		return null !== $lease && $lease['run_id'] === $run_id && $this->repository->compare_swap(self::LEASE, $lease, null);
	}

	public function override_option(string $run_id, string $name, $value): void {
		$missing = new stdClass();
		$before = get_option($name, $missing);
		$this->mutate($run_id, static function ($state) use ($name, $value, $before, $missing) {
			if (isset($state['settings'][$name])) {
				throw new RuntimeException('Option already overridden by this run.');
			}
			$state['settings'][$name] = array('existed' => $before !== $missing, 'before' => $before === $missing ? null : $before, 'written' => $value);
			return $state;
		});
		update_option($name, $value, false);
	}

	public function restore_options(string $run_id): array {
		$conflicts = array();
		foreach ($this->read($run_id)['settings'] as $name => $setting) {
			if (get_option($name) !== $setting['written']) {
				$conflicts[] = $name;
				continue;
			}
			if ($setting['existed']) {
				update_option($name, $setting['before']);
			} else {
				delete_option($name);
			}
		}
		return $conflicts;
	}
}

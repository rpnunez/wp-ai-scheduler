<?php
if (!defined('ABSPATH')) {
	exit;
}
require_once __DIR__ . '/interface-aips-bench-workload-path.php';

abstract class AIPS_Bench_Callback_Path implements AIPS_Bench_Workload_Path_Interface {
	protected $seed_callback;
	protected $schedule_callback;
	protected $reconcile_callback;

	public function __construct(callable $seed_callback, callable $schedule_callback, callable $reconcile_callback) {
		$this->seed_callback = $seed_callback;
		$this->schedule_callback = $schedule_callback;
		$this->reconcile_callback = $reconcile_callback;
	}

	public function seed(string $run_id, array $workload): array {
		$result = call_user_func($this->seed_callback, $run_id, $workload, $this->kind());
		if (!is_array($result)) {
			throw new RuntimeException('Bench workload seed callback must return an array.');
		}
		return $result;
	}

	public function schedule(string $run_id, array $identities): void {
		call_user_func($this->schedule_callback, $run_id, $identities, $this->kind());
	}

	public function reconcile(string $run_id): array {
		$result = call_user_func($this->reconcile_callback, $run_id, $this->kind());
		if (!is_array($result)) {
			throw new RuntimeException('Bench workload reconcile callback must return an array.');
		}
		return $result;
	}

	abstract protected function kind(): string;
}

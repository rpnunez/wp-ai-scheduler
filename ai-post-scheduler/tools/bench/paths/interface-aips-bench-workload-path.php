<?php
if (!defined('ABSPATH')) {
	exit;
}

interface AIPS_Bench_Workload_Path_Interface {
	public function seed(string $run_id, array $workload): array;
	public function schedule(string $run_id, array $identities): void;
	public function reconcile(string $run_id): array;
}

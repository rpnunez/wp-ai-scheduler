<?php
/** Common lifecycle. Real local execution is provided by the local runner adapter. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Runner {
	public function run(AIPS_Bench_Scenario $scenario): array {
		if ('local' === $scenario->to_array()['runner']) {
			return (new AIPS_Bench_Local_Runner())->run($scenario);
		}
		$store = new AIPS_Bench_Run_Store();
		$run_id = $store->create($scenario);
		$fixtures = new AIPS_Bench_Fixture_Manager();
		$runtime = new AIPS_Bench_Runtime();
		try {
			$fixtures->seed($run_id, $scenario);
			$runtime->activate($run_id);
			$result = (new AIPS_Bench_CI_Runner())->execute($run_id, $scenario);
			$store->transition($run_id, 'verified');
			return $result;
		} finally {
			$runtime->deactivate();
			// Test fixture cleanup must run even when an assertion/handler throws.
			if ('ci' === $scenario->to_array()['runner']) {
				$fixtures->cleanup($run_id);
			}
		}
	}
}

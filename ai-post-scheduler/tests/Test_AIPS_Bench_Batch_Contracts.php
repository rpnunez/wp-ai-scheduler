<?php
/** Verify the actual persisted dispatch contract before modeling batch execution. */
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Batch_Contracts extends WP_UnitTestCase {
	public function test_batch_dispatch_persists_slot_before_first_slice() {
		$scenario = AIPS_Bench_Scenario::from_array(array('workload' => array('templates' => 1, 'schedules' => 1, 'posts_per_schedule' => 5)));
		$store = new AIPS_Bench_Run_Store();
		$id = $store->create($scenario);
		$fixtures = new AIPS_Bench_Fixture_Manager();
		try {
			$owned = $fixtures->seed($id, $scenario);
			$repository = new AIPS_Schedule_Repository();
			$due = AIPS_DateTime::now()->timestamp() - 1;
			$repository->update($owned['schedules'][0], array('next_run' => $due, 'is_active' => 1));
			(new AIPS_Scheduler())->process();
			$rows = $repository->get_schedules_with_run_state();
			$owned_rows = array_values(array_filter($rows, static fn($row) => (int) $row->id === $owned['schedules'][0]));
			$this->assertCount(1, $owned_rows, 'Dispatch must persist run_state; queued cron events alone are insufficient.');
			$raw_state = json_decode($owned_rows[0]->run_state, true);
			$this->assertSame('batch_queued', $raw_state['status']);
			$this->assertSame($due, $raw_state['slot_time']);
			$this->assertSame($owned_rows[0]->run_state, $repository->get_by_id($owned['schedules'][0])->run_state, 'Cached and raw repository reads must agree after dispatch.');
		} finally {
			$fixtures->cleanup($id);
		}
	}
}

<?php
/** Persisted output, not callback success, determines correctness. */
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Accounting extends WP_UnitTestCase {
	public function test_duplicate_work_identity_is_a_failure() {
		$store = new AIPS_Bench_Run_Store();
		$id = $store->create(AIPS_Bench_Scenario::from_array(array('workload' => array('schedules' => 1, 'posts_per_schedule' => 1))));
		try {
			foreach (array(1, 2) as $ignored) {
				self::factory()->post->create(array('post_status' => 'private', 'meta_input' => array('_aips_bench_run' => $id, '_aips_bench_identity' => 'same-item')));
			}
			$result = (new AIPS_Bench_Verifier())->verify($id);
			$this->assertSame('fail', $result['verdict']);
			$this->assertSame(1, $result['duplicates']);
		} finally {
			(new AIPS_Bench_Fixture_Manager())->cleanup($id);
		}
	}

	public function test_no_output_cannot_pass() {
		$store = new AIPS_Bench_Run_Store();
		$id = $store->create(AIPS_Bench_Scenario::from_array(array()));
		try {
			$result = (new AIPS_Bench_Verifier())->verify($id);
			$this->assertSame('fail', $result['verdict']);
			$this->assertSame(20, $result['unaccounted']);
		} finally {
			$store->release($id);
		}
	}

	public function test_partial_systemic_failure_remains_unaccounted_and_fails() {
		$store = new AIPS_Bench_Run_Store();
		$id = $store->create(AIPS_Bench_Scenario::from_array(array('workload' => array('schedules' => 1, 'posts_per_schedule' => 2))));
		$store->mutate($id, static function ($state) {
			$state['expected_identities'] = array('item:0', 'item:1');
			$state['logical_identities'] = array('item:0' => 'item:0', 'item:1' => 'item:1');
			return $state;
		});
		try {
			self::factory()->post->create(array('post_status' => 'private', 'meta_input' => array('_aips_bench_run' => $id, '_aips_bench_identity' => $id . ':item:0')));
			$result = (new AIPS_Bench_Verifier())->verify($id);
			$this->assertSame('fail', $result['verdict']);
			$this->assertSame(1, $result['unaccounted']);
			$this->assertSame(1, $result['persisted']);
		} finally {
			(new AIPS_Bench_Fixture_Manager())->cleanup($id);
		}
	}
}

<?php
/** Real scheduler/provider/database stress, with controlled event time only. */
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Scheduling extends WP_UnitTestCase {
	/** @dataProvider quantities */
	public function test_real_schedule_to_persisted_output(int $quantity) {
		$scenario = AIPS_Bench_Scenario::from_array(array(
			'workload' => array('schedules' => 2, 'templates' => 2, 'posts_per_schedule' => $quantity),
			'ai' => array('failures' => array('transient_probability' => 0, 'permanent_probability' => 0)),
		));
		$result = (new AIPS_Bench_Runner())->run($scenario);
		$this->assertSame('pass', $result['correctness']['verdict'], wp_json_encode($result));
		$this->assertSame(2 * $quantity, $result['correctness']['succeeded']);
		$this->assertSame(0, $result['correctness']['duplicates']);
		$this->assertSame('controlled_ci', $result['evidence_class']);
		$this->assertNull((new AIPS_Bench_Run_Store())->active_id());
	}

	public function quantities() {
		return array('below batch threshold' => array(4), 'at batch threshold' => array(5), 'above batch threshold' => array(6));
	}
}

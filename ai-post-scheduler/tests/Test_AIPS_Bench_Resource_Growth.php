<?php
/** Resource measurements use real writes; repeated scenarios must remain isolated. */
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Resource_Growth extends WP_UnitTestCase {
	public function test_repeated_scenarios_remain_isolated_and_query_growth_is_bounded() {
		$results = array();
		foreach (array(10, 20) as $count) {
			$scenario = AIPS_Bench_Scenario::from_array(array(
				'workload' => array('schedules' => $count, 'posts_per_schedule' => 1),
				'ai' => array('failures' => array('transient_probability' => 0, 'permanent_probability' => 0)),
			));
			$result = (new AIPS_Bench_Runner())->run($scenario);
			$this->assertSame('pass', $result['correctness']['verdict'], wp_json_encode($result));
			$this->assertGreaterThan(0, $result['metrics']['queries']);
			$results[] = $result;
		}
		$this->assertLessThan($results[0]['metrics']['queries'] * 3 + 100, $results[1]['metrics']['queries']);
		$this->assertLessThan(32 * 1024 * 1024, abs($results[1]['metrics']['peak_memory_bytes'] - $results[0]['metrics']['peak_memory_bytes']));
	}
}

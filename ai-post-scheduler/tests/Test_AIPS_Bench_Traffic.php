<?php
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Traffic extends WP_UnitTestCase {
	public function test_driver_records_open_arrivals_and_expected_statuses() {
		$events = array();
		$driver = new AIPS_Bench_Traffic_Driver(static function ($url, $timeout) use (&$events) {
			$events[] = array($url, $timeout);
			return array('status' => 200, 'duration_ms' => 4);
		});
		$result = $driver->run(array('requests_per_second' => 20, 'max_in_flight' => 2, 'timeout_seconds' => 3), 'run', 1);
		$this->assertGreaterThan(0, $result['sent']);
		$this->assertSame($result['sent'], count($events));
		$this->assertEquals(1.0, $result['delivery_fraction']);
	}
}

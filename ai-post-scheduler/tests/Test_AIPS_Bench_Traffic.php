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

	public function test_driver_counts_http_failures_even_when_transport_delivers() {
		$dir = wp_upload_dir()['basedir'] . '/aips-bench-traffic-' . wp_generate_uuid4();
		$observer = new AIPS_Bench_Observer($dir);
		$driver = new AIPS_Bench_Traffic_Driver(static function ($url, $timeout) {
			return array('status' => 503, 'duration_ms' => 12, 'error' => 'service_unavailable');
		}, $observer);
		$result = $driver->run(array('requests_per_second' => 10, 'max_in_flight' => 1, 'timeout_seconds' => 2), 'failure-run', 1);
		$this->assertGreaterThan(0, $result['sent']);
		$this->assertSame($result['sent'], $result['completed']);
		$this->assertSame($result['sent'], $result['errors']);
		$this->assertEquals(1.0, $result['delivery_fraction']);
		$artifact = $observer->sample('failure-run')['artifact'];
		wp_delete_file($artifact);
		rmdir($dir);
	}
}

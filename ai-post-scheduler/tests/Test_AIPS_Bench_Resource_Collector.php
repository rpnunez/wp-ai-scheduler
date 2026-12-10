<?php
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Resource_Collector extends WP_UnitTestCase {
	public function test_records_php_memory_and_optional_platform_metrics() {
		$collector = new AIPS_Bench_Resource_Collector();
		$sample = $collector->sample('load');
		$this->assertSame('load', $sample['phase']);
		$this->assertGreaterThan(0, $sample['php_memory_bytes']);
		$this->assertSame(1, $collector->summary()['samples']);
	}
}

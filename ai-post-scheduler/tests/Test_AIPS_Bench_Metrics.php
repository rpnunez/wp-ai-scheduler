<?php
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Metrics extends WP_UnitTestCase {
	public function test_observer_bounds_and_dimensions_events() {
		$dir = wp_upload_dir()['basedir'] . '/aips-bench-observer-' . wp_generate_uuid4();
		$observer = new AIPS_Bench_Observer($dir, 10000);
		$observer->record(array('kind' => 'http', 'route' => 'frontend', 'status' => 200, 'duration_ms' => 3));
		$sample = $observer->sample('run');
		$this->assertSame(1, $sample['events']);
		$this->assertSame(1, $sample['by_dimension']['http:frontend']);
		$this->assertSame('inconclusive', $sample['quantiles']['http:frontend']['verdict']);
		$this->assertNull($sample['quantiles']['http:frontend']['p95_ms']);
		$this->assertFileExists($sample['artifact']);
		wp_delete_file($sample['artifact']);
		rmdir($dir);
	}
}

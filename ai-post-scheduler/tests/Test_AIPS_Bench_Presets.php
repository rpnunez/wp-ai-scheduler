<?php
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Presets extends WP_UnitTestCase {
	public function test_bundled_catalog_is_complete_and_finite(): void {
		$directory = dirname(__DIR__) . '/tools/bench/presets';
		$actual = array_map(static function ($path) { return basename($path, '.json'); }, glob($directory . '/*.json'));
		$expected = array('burst-100-15m', 'ci-smoke', 'daily-500', 'heavy-components', 'incident-recovery', 'local-20-post', 'local-canary', 'local-phase-canary', 'local-traffic-canary', 'many-schedules');
		sort($actual);
		sort($expected);
		$this->assertSame($expected, $actual);
		foreach ($actual as $name) {
			$data = json_decode(file_get_contents($directory . '/' . $name . '.json'), true, 64, JSON_THROW_ON_ERROR);
			$scenario = AIPS_Bench_Scenario::resolve($data, array(), array());
			$this->assertGreaterThan(0, $scenario->total_posts(), $name);
			$this->assertLessThanOrEqual($scenario->to_array()['limits']['max_posts'], $scenario->total_posts(), $name);
		}
	}
}

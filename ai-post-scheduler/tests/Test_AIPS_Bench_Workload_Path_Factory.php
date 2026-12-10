<?php
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Workload_Path_Factory extends WP_UnitTestCase {
	public function test_factory_covers_all_declared_paths() {
		foreach (array('template_schedule', 'author_posts', 'bulk', 'mixed') as $path) {
			$adapter = AIPS_Bench_Workload_Path_Factory::make($path, static function () { return array(); }, static function () {}, static function () { return array(); });
			$this->assertInstanceOf(AIPS_Bench_Workload_Path_Interface::class, $adapter);
		}
	}
}

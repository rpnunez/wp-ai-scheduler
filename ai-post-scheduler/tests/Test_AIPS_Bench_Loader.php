<?php
/** Cross-request loader installation never overwrites or removes a foreign file. */
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Loader extends WP_UnitTestCase {
	public function test_owned_loader_is_removed_without_touching_foreign_files() {
		$store = new AIPS_Bench_Run_Store();
		$id = $store->create(AIPS_Bench_Scenario::from_array(array()));
		$directory = sys_get_temp_dir() . '/aips-bench-loader-' . $id;
		wp_mkdir_p($directory);
		$sentinel = $directory . '/foreign.php';
		file_put_contents($sentinel, '<?php // foreign sentinel');
		try {
			$loader = new AIPS_Bench_Loader();
			$installed = $loader->ensure($id, $directory);
			$this->assertFileExists($installed['path']);
			$this->assertStringContainsString('ABSPATH', file_get_contents($installed['path']));
			$loader->remove($id);
			$this->assertFileDoesNotExist($installed['path']);
			$this->assertFileExists($sentinel);
		} finally {
			foreach (array($sentinel, $directory . '/aips-bench-development.php') as $path) {
				if (is_file($path)) { unlink($path); }
			}
			rmdir($directory);
			$store->release($id);
		}
	}

	public function test_foreign_loader_collision_is_rejected_without_mutation() {
		$store = new AIPS_Bench_Run_Store();
		$id = $store->create(AIPS_Bench_Scenario::from_array(array()));
		$directory = sys_get_temp_dir() . '/aips-bench-loader-' . $id;
		wp_mkdir_p($directory);
		$path = $directory . '/aips-bench-development.php';
		file_put_contents($path, '<?php // existing foreign loader');
		try {
			$this->expectException(RuntimeException::class);
			(new AIPS_Bench_Loader())->ensure($id, $directory);
		} finally {
			$this->assertSame('<?php // existing foreign loader', file_get_contents($path));
			unlink($path);
			rmdir($directory);
			$store->release($id);
		}
	}
}

<?php
class Test_AIPS_Bench_HTTP_Router extends WP_UnitTestCase {
	public function test_router_is_standalone_and_bounds_configuration(): void {
		$path = dirname(__DIR__) . '/tools/bench/http/router.php';
		$this->assertFileExists($path);
		$source = file_get_contents($path);
		$this->assertStringContainsString("declare(strict_types=1);", $source);
		$this->assertStringContainsString("getenv('AIPS_BENCH_HTTP_CONFIG')", $source);
		$this->assertStringContainsString('min(30000', $source);
		$this->assertStringNotContainsString("require_once", $source);
	}
}

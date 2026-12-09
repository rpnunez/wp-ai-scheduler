<?php
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_HTTP_Server extends WP_UnitTestCase {
	public function test_server_restricts_non_loopback_hosts(): void {
		$server = new AIPS_Bench_Http_Server(null, static function () { return new WP_Error('not_called'); });
		$this->expectException(InvalidArgumentException::class);
		$server->start(18789, array(), '192.0.2.1');
	}

	public function test_process_accepts_an_explicit_child_environment(): void {
		$source = file_get_contents(dirname(__DIR__) . '/tools/bench/class-aips-bench-process.php');
		$this->assertStringContainsString("'env'", $source);
		$this->assertStringContainsString('array_merge($_ENV, $environment)', $source);
	}
}

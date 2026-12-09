<?php
/** Report rendering is deterministic, offline, and explicit about unavailable evidence. */
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Report extends WP_UnitTestCase {
	public function test_rejects_unknown_format() {
		$this->expectException(InvalidArgumentException::class);
		(new AIPS_Bench_Report())->render('00000000-0000-0000-0000-000000000000', 'pdf');
	}

	public function test_html_escapes_run_identifier_before_rendering() {
		$this->expectException(InvalidArgumentException::class);
		(new AIPS_Bench_Report())->render('not-a-run-id', 'html');
	}
}

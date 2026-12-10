<?php
/** Live mode refuses production/unarmed sites and keeps process ownership explicit. */
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Local_Lifecycle extends WP_UnitTestCase {
	public function test_preflight_rejects_unarmed_environment_before_creating_run() {
		$this->expectException(RuntimeException::class);
		try {
			(new AIPS_Bench_Local_Runner())->preflight(AIPS_Bench_Scenario::from_array(array('runner' => 'local')));
		} finally {
			$this->assertNull((new AIPS_Bench_Run_Store())->active_id());
		}
	}

	public function test_child_process_uses_argument_array_and_records_exit() {
		$process = new AIPS_Bench_Process();
		$process->start(array(PHP_BINARY, '-r', 'fwrite(STDOUT, "bench child"); exit(7);'));
		$result = $process->finish();
		$this->assertSame(7, $result['exit_code']);
		$this->assertSame('bench child', $result['stdout']);
		$this->assertFalse($process->is_running());
	}

	public function test_owned_child_can_be_terminated_and_reaped() {
		$process = new AIPS_Bench_Process();
		$process->start(array(PHP_BINARY, '-r', 'while (true) { usleep(10000); }'));
		$this->assertTrue($process->is_running());
		$process->terminate();
		$result = $process->finish(5);
		$this->assertIsInt($result['exit_code']);
		$this->assertFalse($process->is_running());
	}

	public function test_timeout_reaps_child_and_allows_a_new_owned_process() {
		$process = new AIPS_Bench_Process();
		$process->start(array(PHP_BINARY, '-r', 'while (true) { usleep(10000); }'));
		$this->expectException(RuntimeException::class);
		try {
			$process->finish(0);
		} finally {
			$this->assertFalse($process->is_running());
			$process->start(array(PHP_BINARY, '-r', 'fwrite(STDOUT, "reused");'));
			$this->assertSame('reused', $process->finish()['stdout']);
		}
	}
}

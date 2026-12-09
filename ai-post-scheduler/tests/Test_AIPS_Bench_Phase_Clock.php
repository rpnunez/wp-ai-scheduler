<?php
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Phase_Clock extends WP_UnitTestCase {
	public function test_phase_boundaries_are_monotonic_and_explicit() {
		$clock = new AIPS_Bench_Phase_Clock(array('warmup_seconds' => 2, 'baseline_seconds' => 3, 'cooldown_seconds' => 4), 100.0);
		$this->assertSame('warmup', $clock->phase(101.9));
		$this->assertSame('baseline', $clock->phase(102.1));
		$this->assertSame('load', $clock->phase(105.0));
		$this->assertSame('drain', $clock->phase(105.0, true));
		$this->assertSame(array('warmup' => 2, 'baseline' => 3, 'load' => 0, 'drain' => 0, 'cooldown' => 4), $clock->durations());
	}
}

<?php
/** Retry timing remains real by default and controllable in tests. */
require_once dirname(__DIR__) . '/includes/class-aips-resilience-clock.php';
class Test_AIPS_Bench_Timing extends WP_UnitTestCase {
	public function test_retry_wait_advances_injected_clock_without_sleeping() {
		$clock = new class extends AIPS_Resilience_Clock {
			public int $elapsed = 0;
			public function now(): int { return 1700000000 + $this->elapsed; }
			public function sleep(int $seconds): void { $this->elapsed += $seconds; }
		};
		$config = new class {
			public function get_retry_config() { return array('enabled' => true, 'max_attempts' => 3, 'initial_delay' => 2, 'exponential' => true, 'jitter' => false); }
		};
		$service = new AIPS_Resilience_Service(null, $config, $clock);
		$calls = 0;
		$result = $service->execute_with_retry(static function () use (&$calls) {
			$calls++;
			return $calls < 3 ? new WP_Error('server_error', 'temporary') : 'ok';
		}, 'text', '', array());
		$this->assertSame('ok', $result);
		$this->assertSame(3, $calls);
		$this->assertGreaterThanOrEqual(4, $clock->elapsed);
	}
}

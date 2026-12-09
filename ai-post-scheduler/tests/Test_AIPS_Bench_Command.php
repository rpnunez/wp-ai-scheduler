<?php
/** CLI resolution must validate without creating a lease or fixtures. */
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Command extends WP_UnitTestCase {
	public function test_resolves_preset_and_cli_overrides_without_mutation() {
		$scenario = AIPS_Bench_Command::resolve_scenario(array('preset' => 'ci-smoke', 'seed' => '123', 'posts-per-schedule' => '2'));
		$this->assertSame(123, $scenario->to_array()['seed']);
		$this->assertSame(8, $scenario->total_posts());
		$this->assertNull((new AIPS_Bench_Run_Store())->active_id());
	}

	public function test_rejects_unknown_cli_override() {
		$this->expectException(InvalidArgumentException::class);
		AIPS_Bench_Command::resolve_scenario(array('typo' => '20'));
	}

	public function test_rejects_preset_path_traversal() {
		$this->expectException(InvalidArgumentException::class);
		AIPS_Bench_Command::resolve_scenario(array('preset' => '../bootstrap'));
	}
}

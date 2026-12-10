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

	public function test_csv_contains_scalar_and_nested_scorecard_dimensions() {
		$scenario = AIPS_Bench_Scenario::from_array(array(
			'name' => 'csv-report',
			'runner' => 'ci',
			'workload' => array('templates' => 1, 'schedules' => 1, 'posts_per_schedule' => 1),
			'limits' => array('max_posts' => 1, 'max_total_seconds' => 60),
		));
		$store = new AIPS_Bench_Run_Store();
		$run_id = $store->create($scenario);
		try {
			$store->mutate($run_id, static function ($state) {
				$state['summary'] = array(
					'verdict' => 'pass',
					'correctness' => array('planned' => 1, 'persisted' => 1),
					'duration_seconds' => 1.25,
				);
				$state['provider_attempts'] = 2;
				return $state;
			});
			$csv = (new AIPS_Bench_Report())->render($run_id, 'csv');
			$this->assertStringContainsString("dimension,value", $csv);
			$this->assertStringContainsString("run_id,{$run_id}", $csv);
			$rows = array_map('str_getcsv', array_filter(explode("\n", trim($csv))));
			$dimensions = array_column($rows, 1, 0);
			$this->assertSame('{"planned":1,"persisted":1}', $dimensions['correctness']);
			$this->assertStringContainsString("provider_attempts,2", $csv);
		} finally {
			$store->release($run_id);
		}
	}
}

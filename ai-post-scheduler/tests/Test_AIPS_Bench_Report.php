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

	public function test_compare_rejects_incompatible_scenarios_and_compares_matching_runs() {
		$base = array(
			'runner' => 'ci',
			'workload' => array('templates' => 1, 'schedules' => 1, 'posts_per_schedule' => 1),
			'limits' => array('max_posts' => 1, 'max_total_seconds' => 60),
		);
		$store = new AIPS_Bench_Run_Store();
		$first = $store->create(AIPS_Bench_Scenario::from_array($base + array('name' => 'same')));
		$store->release($first);
		$second = $store->create(AIPS_Bench_Scenario::from_array($base + array('name' => 'other')));
		try {
			$store->mutate($first, static function ($state) {
				$state['summary'] = array('duration_seconds' => 2.0);
				$state['provider_attempts'] = 3;
				return $state;
			});
			$store->mutate($second, static function ($state) {
				$state['summary'] = array('duration_seconds' => 1.5);
				$state['provider_attempts'] = 4;
				return $state;
			});
			$report = new AIPS_Bench_Report();
			$incompatible = $report->compare($first, $second);
			$this->assertSame('inconclusive', $incompatible['verdict']);

			$store->release($second);
			$matching = $store->create(AIPS_Bench_Scenario::from_array($base + array('name' => 'same')));
			try {
				$store->mutate($matching, static function ($state) {
					$state['summary'] = array('duration_seconds' => 1.5);
					$state['provider_attempts'] = 4;
					return $state;
				});
				$comparison = $report->compare($first, $matching);
				$this->assertSame('comparable', $comparison['verdict']);
				$this->assertSame(-0.5, $comparison['duration_delta_seconds']);
				$this->assertSame(1, $comparison['provider_attempt_delta']);
			} finally {
				$store->release($matching);
			}
		} finally {
			$store->release($second);
		}
	}

	public function test_html_report_is_self_contained_and_contains_scorecard_data() {
		$scenario = AIPS_Bench_Scenario::from_array(array(
			'name' => 'offline-html',
			'runner' => 'ci',
			'workload' => array('templates' => 1, 'schedules' => 1, 'posts_per_schedule' => 1),
			'limits' => array('max_posts' => 1, 'max_total_seconds' => 60),
		));
		$store = new AIPS_Bench_Run_Store();
		$run_id = $store->create($scenario);
		try {
			$store->mutate($run_id, static function ($state) {
				$state['summary'] = array('verdict' => 'inconclusive', 'correctness' => array('reason' => 'insufficient samples'));
				return $state;
			});
			$html = (new AIPS_Bench_Report())->render($run_id, 'html');
			$this->assertStringStartsWith('<!doctype html>', $html);
			$this->assertStringContainsString(esc_html($run_id), $html);
			$this->assertStringContainsString('insufficient samples', $html);
			$this->assertStringNotContainsString('<script', strtolower($html));
			$this->assertStringNotContainsString('http://', strtolower($html));
			$this->assertStringNotContainsString('https://', strtolower($html));
		} finally {
			$store->release($run_id);
		}
	}
}

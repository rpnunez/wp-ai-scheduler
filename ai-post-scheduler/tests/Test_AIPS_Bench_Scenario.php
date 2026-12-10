<?php
/** Scenario validation and exact workload accounting. */
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Scenario extends WP_UnitTestCase {

	public function test_defaults_are_finite_and_round_trip_stable() {
		$scenario = AIPS_Bench_Scenario::from_array(array());
		$this->assertSame(20, $scenario->total_posts());
		$this->assertSame($scenario->hash(), AIPS_Bench_Scenario::from_array($scenario->to_array())->hash());
	}

	public function test_four_bursts_have_exactly_four_hundred_identities() {
		$scenario = AIPS_Bench_Scenario::from_array(array(
			'workload' => array('schedules' => 10, 'posts_per_schedule' => 10, 'arrival' => array('bursts' => 4, 'every_seconds' => 900)),
			'limits' => array('max_posts' => 400, 'arrival_seconds' => 3600),
		));
		$this->assertSame(400, $scenario->total_posts());
		$this->assertSame(array(0, 900, 1800, 2700), $scenario->arrival_offsets());
	}

	/** @dataProvider invalid_inputs */
	public function test_rejects_invalid_configuration(array $input) {
		$this->expectException(InvalidArgumentException::class);
		AIPS_Bench_Scenario::from_array($input);
	}

	public function invalid_inputs() {
		return array(
			'unknown field' => array(array('typo' => true)),
			'invalid name type' => array(array('name' => array())),
			'unsupported traffic routes' => array(array('traffic' => array('routes' => 'misspelled_mix'))),
			'invalid incident' => array(array('ai' => array('incidents' => array(array('start_seconds' => -1, 'duration_seconds' => 10, 'error' => 'server_error'))))),
			'nested unknown' => array(array('ai' => array('typo' => true))),
			'negative count' => array(array('workload' => array('schedules' => -1))),
			'noninteger count' => array(array('workload' => array('schedules' => 1.5))),
			'unbounded duration' => array(array('limits' => array('max_total_seconds' => 0))),
			'invalid probability' => array(array('ai' => array('failures' => array('transient_probability' => 1.1)))),
			'overlapping probabilities' => array(array('ai' => array('failures' => array('transient_probability' => .8, 'permanent_probability' => .8)))),
			'overflow' => array(array('workload' => array('schedules' => PHP_INT_MAX))),
			'work exceeds cap' => array(array('limits' => array('max_posts' => 1))),
			'arrival outside window' => array(array('workload' => array('arrival' => array('bursts' => 2, 'every_seconds' => 1000)))),
		);
	}

	public function test_precedence_is_defaults_preset_file_then_cli() {
		$scenario = AIPS_Bench_Scenario::resolve(array('seed' => 1), array('seed' => 2), array('seed' => 3));
		$this->assertSame(3, $scenario->to_array()['seed']);
	}

	public function test_http_transport_requires_loopback_endpoint(): void {
		$scenario = AIPS_Bench_Scenario::from_array(array('ai' => array('transport' => 'http', 'http' => array('url' => 'http://127.0.0.1:18787'))));
		$this->assertSame('http', $scenario->to_array()['ai']['transport']);
		$this->expectException(InvalidArgumentException::class);
		AIPS_Bench_Scenario::from_array(array('ai' => array('transport' => 'http', 'http' => array('url' => 'https://example.test:443'))));
	}
}

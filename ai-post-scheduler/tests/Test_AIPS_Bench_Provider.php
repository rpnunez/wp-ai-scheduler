<?php
/** Typed deterministic provider fixtures through the real AI service. */
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Provider extends WP_UnitTestCase {
	private function scenario(array $ai = array()): AIPS_Bench_Scenario {
		return AIPS_Bench_Scenario::from_array(array('ai' => array_replace_recursive(array('failures' => array('transient_probability' => 0, 'permanent_probability' => 0)), $ai)));
	}

	public function test_component_metadata_survives_options_builder() {
		$params = (new AIPS_AI_Request_Options_Builder())->prepare_options(array('request_type' => 'title'));
		$this->assertSame('title', $params['request_type']);
	}

	public function test_typed_responses_are_deterministic_without_prompt_matching() {
		$provider = new AIPS_Bench_Provider($this->scenario(), static function ($ms) {});
		$provider->set_identity('schedule:1:slot:2:item:0');
		$title = $provider->generate_text('An arbitrary prompt', array('request_type' => 'title'));
		$this->assertStringStartsWith('AIPS Bench ', $title);
		$this->assertStringContainsString('<p>', $provider->generate_text('Same arbitrary prompt', array('request_type' => 'content')));
		$this->assertArrayHasKey('title', $provider->generate_json('', array('request_type' => 'post_metadata')));
		$this->assertCount(256, $provider->generate_embedding('text', array()));
		$this->assertSame($provider->decision('identity', 'title', 1), $provider->decision('identity', 'title', 1));
	}

	public function test_permanent_failure_stays_permanent_across_attempts() {
		$provider = new AIPS_Bench_Provider($this->scenario(array('failures' => array('permanent_probability' => 1))), static function ($ms) {});
		$this->assertSame('invalid_request_error', $provider->decision('item', 'content', 1)['error']);
		$this->assertSame('invalid_request_error', $provider->decision('item', 'content', 9)['error']);
	}

	public function test_actual_ai_service_uses_mock_and_logs_real_attempt() {
		$provider = new AIPS_Bench_Provider($this->scenario(), static function ($ms) {});
		$provider->set_identity('item:1');
		$result = (new AIPS_AI_Service(null, null, null, $provider))->generate_text('Arbitrary prompt', array('request_type' => 'title'));
		$this->assertIsString($result);
		$this->assertCount(1, $provider->attempts());
	}

	public function test_replay_uses_logical_identity_independent_of_run_database_ids() {
		$scenario = $this->scenario();
		$first = new AIPS_Bench_Provider($scenario, static function ($ms) {});
		$second = new AIPS_Bench_Provider($scenario, static function ($ms) {});
		$first->set_identity('run-one:schedule-101:slot-1:item-0', 'schedule:0:burst:0:item:0');
		$second->set_identity('run-two:schedule-209:slot-9:item-0', 'schedule:0:burst:0:item:0');
		$first->generate_text('', array('request_type' => 'title'));
		$second->generate_text('', array('request_type' => 'title'));
		$this->assertSame($first->attempts()[0]['latency_ms'], $second->attempts()[0]['latency_ms']);
	}

	public function test_incidents_use_shared_run_elapsed_time_not_request_start_time() {
		$scenario = $this->scenario(array('incidents' => array(array('start_seconds' => 0, 'duration_seconds' => 10, 'error' => 'server_error'))));
		$provider = new AIPS_Bench_Provider($scenario, static function ($ms) {}, null, static fn() => 11.0);
		$provider->set_identity('item-after-outage');
		$this->assertStringStartsWith('AIPS Bench ', $provider->generate_text('', array('request_type' => 'title')));
	}

	public function test_failure_probabilities_are_statistically_bounded_and_replayable() {
		$provider = new AIPS_Bench_Provider($this->scenario(array('failures' => array(
			'transient_probability' => 0.05,
			'permanent_probability' => 0.01,
		))), static function ($ms) {});
		$permanent = 0;
		$transient = 0;
		for ($i = 0; $i < 10000; $i++) {
			$decision = $provider->decision('sample-' . $i, 'content', 1);
			if ('invalid_request_error' === $decision['error']) {
				$permanent++;
			} elseif ('server_error' === $decision['error']) {
				$transient++;
			}
		}
		$this->assertGreaterThan(50, $permanent);
		$this->assertLessThan(150, $permanent);
		$this->assertGreaterThan(350, $transient);
		$this->assertLessThan(650, $transient);
		$this->assertSame(
			$provider->decision('sample-42', 'content', 1),
			$provider->decision('sample-42', 'content', 1)
		);
	}
}

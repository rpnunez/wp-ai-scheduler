<?php
/** Cross-request provider overrides fail closed when ownership expires. */
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Runtime extends WP_UnitTestCase {
	public function test_invalid_provider_override_is_rejected() {
		$filter = static fn() => new stdClass();
		add_filter('aips_ai_provider_override', $filter);
		try {
			$this->expectException(UnexpectedValueException::class);
			AIPS_AI_Provider_Factory::create();
		} finally {
			remove_filter('aips_ai_provider_override', $filter);
		}
	}

	public function test_expired_context_returns_unavailable_provider_instead_of_real_one() {
		$store = new AIPS_Bench_Run_Store();
		$id = $store->create(AIPS_Bench_Scenario::from_array(array()));
		$runtime = new AIPS_Bench_Runtime();
		try {
			$store->mutate($id, static function ($state) { $state['expires_at'] = 1; return $state; });
			$runtime->activate($id);
			$provider = AIPS_AI_Provider_Factory::create();
			$this->assertFalse($provider->is_available());
			$this->assertSame('bench_blocked', $provider->get_id());
		} finally {
			$runtime->deactivate();
			$store->release($id);
		}
	}

	public function test_cached_provider_rechecks_stop_before_another_call() {
		$store = new AIPS_Bench_Run_Store();
		$id = $store->create(AIPS_Bench_Scenario::from_array(array('ai' => array('failures' => array('transient_probability' => 0, 'permanent_probability' => 0)))));
		$runtime = new AIPS_Bench_Runtime();
		try {
			$runtime->activate($id);
			$provider = AIPS_AI_Provider_Factory::create();
			$this->assertInstanceOf(AIPS_Bench_Provider::class, $provider);
			$provider->set_identity('owned-item');
			$store->mutate($id, static function ($state) { $state['stop_requested'] = true; return $state; });
			$this->expectException(RuntimeException::class);
			$provider->generate_text('', array('request_type' => 'title'));
		} finally {
			$runtime->deactivate();
			$store->release($id);
		}
	}

	public function test_outbound_guard_blocks_remote_but_allows_site_loopback() {
		$store = new AIPS_Bench_Run_Store();
		$id = $store->create(AIPS_Bench_Scenario::from_array(array()));
		$runtime = new AIPS_Bench_Runtime();
		try {
			$runtime->activate($id);
			$blocked = apply_filters('pre_http_request', false, array(), 'https://api.example.test/generate');
			$this->assertWPError($blocked);
			$this->assertSame('aips_bench_external_http_blocked', $blocked->get_error_code());
			$this->assertFalse(apply_filters('pre_http_request', false, array(), home_url('/wp-cron.php')));
		} finally {
			$runtime->deactivate();
			$store->release($id);
		}
	}

	public function test_development_loader_without_lease_blocks_provider_fallback() {
		$runtime = AIPS_Bench_Runtime::boot_development_site();
		try {
			$this->assertInstanceOf(AIPS_Bench_Runtime::class, $runtime);
			$this->assertSame('bench_blocked', AIPS_AI_Provider_Factory::create()->get_id());
		} finally {
			if ($runtime) { $runtime->deactivate(); }
		}
	}

	public function test_inline_worker_is_registered_until_context_finishes() {
		$scenario = AIPS_Bench_Scenario::from_array(array('workload' => array('templates' => 1, 'schedules' => 1, 'posts_per_schedule' => 1)));
		$store = new AIPS_Bench_Run_Store();
		$id = $store->create($scenario);
		$fixtures = new AIPS_Bench_Fixture_Manager();
		$runtime = new AIPS_Bench_Runtime();
		try {
			$owned = $fixtures->seed($id, $scenario);
			$runtime->activate($id);
			$context = new AIPS_Template_Context((new AIPS_Template_Repository())->get_by_id($owned['templates'][0]));
			$context->set_trigger_context(array('schedule_id' => $owned['schedules'][0], 'schedule_slot' => $owned['schedules'][0] . ':123:0'));
			$runtime->begin_context($context);
			$this->assertCount(1, $store->read($id)['workers']);
			$runtime->finish_context();
			$this->assertEmpty($store->read($id)['workers']);
		} finally {
			$runtime->deactivate();
			$fixtures->cleanup($id);
		}
	}
}

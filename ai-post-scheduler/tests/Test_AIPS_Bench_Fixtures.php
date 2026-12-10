<?php
/** Ownership, leases and fixture cleanup against the real test database. */
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Fixtures extends WP_UnitTestCase {

	private $run_ids = array();

	public function tearDown(): void {
		foreach ($this->run_ids as $run_id) {
			(new AIPS_Bench_Fixture_Manager())->cleanup($run_id);
			(new AIPS_Bench_Run_Store())->release($run_id);
		}
		parent::tearDown();
	}

	private function create_run(): string {
		$id = (new AIPS_Bench_Run_Store())->create(AIPS_Bench_Scenario::from_array(array()));
		$this->run_ids[] = $id;
		return $id;
	}

	public function test_exclusive_lease_prevents_second_run() {
		$this->create_run();
		$this->expectException(RuntimeException::class);
		$this->create_run();
	}

	public function test_expired_quiescent_lease_is_reclaimed_by_owner_token() {
		$expired = $this->create_run();
		$store = new AIPS_Bench_Run_Store();
		$store->mutate($expired, static function ($state) {
			$state['expires_at'] = 0;
			$state['workers'] = array();
			return $state;
		});
		$replacement = $this->create_run();
		$this->assertNotSame($expired, $replacement);
		$this->assertSame($replacement, $store->active_id());
	}

	public function test_seed_and_idempotent_cleanup_preserve_foreign_data() {
		$sentinel = self::factory()->post->create();
		$id = $this->create_run();
		$fixtures = new AIPS_Bench_Fixture_Manager();
		$owned = $fixtures->seed($id, AIPS_Bench_Scenario::from_array(array()));
		$this->assertCount(2, $owned['templates']);
		$this->assertCount(4, $owned['schedules']);
		$this->assertNotEmpty((new AIPS_Template_Repository())->get_by_id($owned['templates'][0]));
		$preview = $fixtures->cleanup($id, true);
		$this->assertCount(4, $preview['schedules']);
		$this->assertNotEmpty((new AIPS_Schedule_Repository())->get_by_id($owned['schedules'][0]));
		$fixtures->cleanup($id);
		$fixtures->cleanup($id);
		$this->assertEmpty((new AIPS_Template_Repository())->get_by_id($owned['templates'][0]));
		$this->assertNotNull(get_post($sentinel));
	}

	public function test_wrong_owner_cannot_release_lease() {
		$id = $this->create_run();
		$store = new AIPS_Bench_Run_Store();
		$this->assertFalse($store->release(wp_generate_uuid4()));
		$this->assertSame($id, $store->active_id());
	}

	public function test_option_restore_preserves_concurrent_change() {
		$id = $this->create_run();
		$store = new AIPS_Bench_Run_Store();
		update_option('aips_bench_test_setting', 'before');
		$store->override_option($id, 'aips_bench_test_setting', 'bench');
		update_option('aips_bench_test_setting', 'foreign');
		$this->assertSame(array('aips_bench_test_setting'), $store->restore_options($id));
		$this->assertSame('foreign', get_option('aips_bench_test_setting'));
		delete_option('aips_bench_test_setting');
	}

	public function test_crash_before_id_journal_commit_recovers_only_exact_intent() {
		$id = $this->create_run();
		$fixtures = new AIPS_Bench_Fixture_Manager();
		$fixtures->seed($id, AIPS_Bench_Scenario::from_array(array()));
		$store = new AIPS_Bench_Run_Store();
		$store->mutate($id, static function ($state) {
			foreach ($state['intents'] as &$intent) {
				$intent['id'] = null;
			}
			return $state;
		});
		$foreign = (new AIPS_Template_Repository())->create(array('name' => 'aips-bench:' . $id . ':template:foreign', 'prompt_template' => 'Keep me', 'post_status' => 'draft'));
		$this->assertCount(2, $fixtures->owned($id)['templates']);
		$fixtures->cleanup($id);
		$this->assertNotEmpty((new AIPS_Template_Repository())->get_by_id($foreign));
		(new AIPS_Template_Repository())->delete($foreign);
	}

	public function test_cleanup_refuses_unfinished_inline_worker() {
		$id = $this->create_run();
		$store = new AIPS_Bench_Run_Store();
		$fixtures = new AIPS_Bench_Fixture_Manager();
		$owned = $fixtures->seed($id, AIPS_Bench_Scenario::from_array(array()));
		$store->mutate($id, static function ($state) { $state['workers'] = array('owned-request' => array('started_at' => time())); return $state; });
		$refused = false;
		try {
			$fixtures->cleanup($id);
		} catch (RuntimeException $error) {
			$refused = true;
		} finally {
			$store->mutate($id, static function ($state) { $state['workers'] = array(); return $state; });
		}
		$this->assertTrue($refused, 'Cleanup must refuse a worker that has not quiesced.');
		$this->assertNotEmpty((new AIPS_Template_Repository())->get_by_id($owned['templates'][0]));
	}

	public function test_author_path_seeds_and_cleans_repository_owned_topics(): void {
		$id = $this->create_run();
		$scenario = AIPS_Bench_Scenario::from_array(array('workload' => array('path' => 'author_posts', 'authors' => 1, 'topics_per_author' => 2, 'schedules' => 1, 'posts_per_schedule' => 1, 'templates' => 1, 'arrival' => array('bursts' => 1, 'every_seconds' => 900))));
		$fixtures = new AIPS_Bench_Fixture_Manager();
		$owned = $fixtures->seed($id, $scenario);
		$this->assertCount(1, $owned['authors']);
		$this->assertCount(2, $owned['topics']);
		$this->assertSame('approved', (new AIPS_Author_Topics_Repository())->get_by_id($owned['topics'][0])->status);
		$fixtures->cleanup($id);
		$this->assertNull((new AIPS_Authors_Repository())->get_by_id($owned['authors'][0]));
		$this->assertNull((new AIPS_Author_Topics_Repository())->get_by_id($owned['topics'][0]));
	}
}

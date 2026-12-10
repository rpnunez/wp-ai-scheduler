<?php
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Author_Post_Dispatcher extends WP_UnitTestCase {
	private array $run_ids = array();

	public function tearDown(): void {
		foreach ($this->run_ids as $run_id) {
			(new AIPS_Bench_Fixture_Manager())->cleanup($run_id);
		}
		parent::tearDown();
	}

	public function test_dispatches_only_journaled_topics_through_injected_service(): void {
		$scenario = AIPS_Bench_Scenario::from_array(array('workload' => array('path' => 'author_posts', 'authors' => 1, 'topics_per_author' => 2, 'schedules' => 1, 'posts_per_schedule' => 1, 'templates' => 1, 'arrival' => array('bursts' => 1, 'every_seconds' => 900))));
		$run_id = (new AIPS_Bench_Run_Store())->create($scenario);
		$this->run_ids[] = $run_id;
		$owned = (new AIPS_Bench_Fixture_Manager())->seed($run_id, $scenario);
		$called = array();
		$dispatcher = new AIPS_Bench_Author_Post_Dispatcher(null, static function ($topic_id, $id) use (&$called) { $called[] = array($topic_id, $id); return array('post_id' => 42); });
		$outcomes = $dispatcher->dispatch($run_id, array($owned['topics'][0], 999999));
		$this->assertSame(array(array($owned['topics'][0], $run_id)), $called);
		$this->assertSame('succeeded', $outcomes[0]['status']);
		$this->assertSame('rejected', $outcomes[1]['status']);
	}
}

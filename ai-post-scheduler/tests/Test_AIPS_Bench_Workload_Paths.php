<?php
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_Workload_Paths extends WP_UnitTestCase {
	public function test_path_delegates_real_entrypoint_callbacks_and_labels_kind() {
	$seen = array();
		$path = new AIPS_Bench_Author_Posts_Path(
			static function ($run, $workload, $kind) use (&$seen) { $seen[] = array('seed', $run, $kind); return array('owned' => array(1)); },
			static function ($run, $identities, $kind) use (&$seen) { $seen[] = array('schedule', $run, $kind, $identities); },
			static function ($run, $kind) use (&$seen) { $seen[] = array('reconcile', $run, $kind); return array('persisted' => 1); }
		);
		$this->assertSame(array('owned' => array(1)), $path->seed('run', array('authors' => 2)));
		$path->schedule('run', array('author:1:item:1'));
		$this->assertSame(array('persisted' => 1), $path->reconcile('run'));
		$this->assertSame('author_posts', $seen[0][2]);
		$this->assertCount(3, $seen);
	}
}

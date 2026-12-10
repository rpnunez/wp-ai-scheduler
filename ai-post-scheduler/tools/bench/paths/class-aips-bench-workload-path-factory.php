<?php
if (!defined('ABSPATH')) {
	exit;
}
require_once __DIR__ . '/interface-aips-bench-workload-path.php';
require_once __DIR__ . '/class-aips-bench-callback-path.php';
require_once __DIR__ . '/class-aips-bench-template-schedule-path.php';
require_once __DIR__ . '/class-aips-bench-author-posts-path.php';
require_once __DIR__ . '/class-aips-bench-bulk-path.php';
require_once __DIR__ . '/class-aips-bench-mixed-path.php';

class AIPS_Bench_Workload_Path_Factory {
	public static function make(string $path, callable $seed, callable $schedule, callable $reconcile): AIPS_Bench_Workload_Path_Interface {
		$map = array(
			'template_schedule' => 'AIPS_Bench_Template_Schedule_Path',
			'author_posts' => 'AIPS_Bench_Author_Posts_Path',
			'bulk' => 'AIPS_Bench_Bulk_Path',
			'mixed' => 'AIPS_Bench_Mixed_Path',
		);
		if (!isset($map[$path])) {
			throw new InvalidArgumentException('Unsupported Bench workload path.');
		}
		$class = $map[$path];
		return new $class($seed, $schedule, $reconcile);
	}
}

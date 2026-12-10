<?php
if (!defined('ABSPATH')) {
	exit;
}
require_once __DIR__ . '/class-aips-bench-callback-path.php';

class AIPS_Bench_Bulk_Path extends AIPS_Bench_Callback_Path {
	protected function kind(): string { return 'bulk'; }
}

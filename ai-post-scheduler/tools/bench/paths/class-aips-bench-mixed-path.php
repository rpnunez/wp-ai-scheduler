<?php
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Mixed_Path extends AIPS_Bench_Callback_Path {
	protected function kind(): string { return 'mixed'; }
}

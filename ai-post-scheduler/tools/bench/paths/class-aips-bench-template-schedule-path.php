<?php
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Template_Schedule_Path extends AIPS_Bench_Callback_Path {
	protected function kind(): string { return 'template_schedule'; }
}

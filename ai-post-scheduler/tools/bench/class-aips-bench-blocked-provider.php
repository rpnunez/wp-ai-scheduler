<?php
/** Fail-closed provider for abandoned, invalid or expired benchmark context. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Blocked_Provider extends AIPS_Null_AI_Provider {
	public function get_id(): string { return 'bench_blocked'; }
	public function get_label(): string { return 'AIPS Bench blocked'; }
	public function get_unavailable_reason(): string { return 'Bench ownership expired or context is invalid; inspect or clean up the run.'; }
}

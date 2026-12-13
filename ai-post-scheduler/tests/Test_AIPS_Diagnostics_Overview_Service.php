<?php
if (!defined('ABSPATH')) {
	exit;
}

class Test_AIPS_Diagnostics_Overview_Service extends WP_UnitTestCase {

	public function test_snapshot_reports_inactive_cron_as_error() {
		wp_unschedule_hook('aips_generate_scheduled_posts');
		$service  = new AIPS_Diagnostics_Overview_Service();
		$snapshot = $service->get_snapshot();
		$cron     = array();
		foreach ($snapshot['cards'] as $card) {
			if ('cron' === $card['key']) {
				$cron = $card;
				break;
			}
		}
		$this->assertSame('error', $cron['type']);
		$this->assertSame('error', $snapshot['overall']['type']);
		$this->assertArrayHasKey('recommended', $snapshot);
	}

	public function test_support_bundle_includes_system_report_heading() {
		$md = (new AIPS_Diagnostics_Overview_Service())->get_support_bundle_markdown();
		$this->assertStringContainsString('#', $md);
		$this->assertStringContainsString('Overview snapshot', $md);
		$this->assertNotEmpty(trim($md));
	}
}

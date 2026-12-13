<?php
if (!defined('ABSPATH')) {
	exit;
}

class Test_AIPS_Diagnostics_Controller extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		$_GET = array();
	}

	public function test_default_tab_is_overview() {
		$controller = new AIPS_Diagnostics_Controller();
		$_GET       = array();
		$this->assertSame('overview', AIPS_Diagnostics_Controller::get_active_tab_key());
		$tabs = $controller->get_tabs();
		$this->assertArrayHasKey('overview', $tabs);
		$this->assertSame('overview', $tabs['overview']['group']);
		$this->assertSame('observe', $tabs['operations']['group']);
		$this->assertSame('repair', $tabs['health']['group']);
		$this->assertSame('lab', $tabs['background-processes']['group']);
		$this->assertArrayNotHasKey('telemetry', $tabs);
		$this->assertArrayNotHasKey('cache-monitor', $tabs);
	}

	public function test_legacy_status_tab_remaps_to_overview() {
		$_GET['tab'] = 'status';
		$this->assertSame('overview', AIPS_Diagnostics_Controller::get_active_tab_key());
	}

	public function test_system_status_helper_url_points_at_overview() {
		$url = AIPS_Admin_Menu_Helper::get_page_url('system_status');
		$this->assertStringContainsString('page=aips-diagnostics', $url);
		$this->assertStringContainsString('tab=overview', $url);
	}
}

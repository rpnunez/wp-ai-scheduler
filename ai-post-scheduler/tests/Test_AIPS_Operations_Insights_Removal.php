<?php
/**
 * Operations Insights was removed as unused Diagnostics UI.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Operations_Insights_Removal extends WP_UnitTestCase {

	public function test_controller_and_template_files_are_gone() {
		$this->assertFileDoesNotExist(AIPS_PLUGIN_DIR . 'includes/class-aips-operations-insights-controller.php');
		$this->assertFileDoesNotExist(AIPS_PLUGIN_DIR . 'templates/admin/operations-insights.php');
		$this->assertFalse(class_exists('AIPS_Operations_Insights_Controller', false));
	}

	public function test_diagnostics_does_not_register_insights_tab() {
		$controller = new AIPS_Diagnostics_Controller();
		$tabs       = $controller->get_tabs();

		$this->assertArrayNotHasKey('insights', $tabs);
		$this->assertArrayNotHasKey('operations-insights', $tabs);
		$this->assertFalse(AIPS_Diagnostics_Controller::is_tab_available('insights'));
		$this->assertFalse(AIPS_Diagnostics_Controller::is_tab_available('operations-insights'));
	}

	public function test_retired_insights_tab_query_falls_back_to_system_info() {
		$_GET['tab'] = 'insights';
		$this->assertSame('system-info', AIPS_Diagnostics_Controller::get_active_tab_key());

		$_GET['tab'] = 'operations-insights';
		$this->assertSame('system-info', AIPS_Diagnostics_Controller::get_active_tab_key());

		unset($_GET['tab']);
	}

	public function test_export_admin_post_action_is_not_registered() {
		$this->assertFalse(has_action('admin_post_aips_operations_insights_export'));
		new AIPS_Diagnostics_Controller();
		$this->assertFalse(has_action('admin_post_aips_operations_insights_export'));
	}

	public function test_history_trend_queries_remain() {
		$repository = new AIPS_History_Repository();
		$this->assertTrue(method_exists($repository, 'get_daily_success_failure_trend'));
		$this->assertTrue(method_exists($repository, 'get_average_duration_by_flow'));
		$this->assertTrue(method_exists($repository, 'get_top_failure_reasons'));
		$this->assertTrue(method_exists($repository, 'get_retry_counts_by_service'));
	}
}

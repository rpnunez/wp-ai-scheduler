<?php
/**
 * Tests embedded diagnostics template rendering.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Diagnostics_Embedded_Templates extends WP_UnitTestCase {

	private function render_template($template, array $vars = array()) {
		ob_start();
		extract($vars, EXTR_SKIP);
		include AIPS_PLUGIN_DIR . 'templates/admin/' . $template;
		return ob_get_clean();
	}

	public function test_system_status_template_renders_as_partial() {
		$output = $this->render_template(
			'system-status.php',
			array(
				'system_info'    => array(
					'wordpress' => array(
						'version' => array(
							'label'  => 'Version',
							'value'  => '6.9',
							'status' => 'ok',
						),
					),
				),
			)
		);

		$this->assertStringNotContainsString('class="wrap aips-wrap"', $output);
		$this->assertStringNotContainsString('class="aips-page-header"', $output);
		$this->assertStringContainsString('class="aips-status-page"', $output);
	}

	public function test_dev_tools_template_includes_seeder_form() {
		$output = $this->render_template(
			'dev-tools.php',
			array()
		);

		$this->assertStringContainsString('id="aips-seeder-form"', $output);
		$this->assertStringContainsString('id="aips-seeder-log"', $output);
	}

	public function test_operations_insights_template_is_removed() {
		$this->assertFileDoesNotExist(AIPS_PLUGIN_DIR . 'templates/admin/operations-insights.php');
	}

	public function test_telemetry_template_renders_as_partial() {
		$output = $this->render_template(
			'telemetry.php',
			array(
				'start_date'     => '2026-01-01',
				'end_date'       => '2026-01-31',
				'per_page'       => 25,
				'filter_options' => array(
					'types'            => array(),
					'event_categories' => array(),
					'request_methods'  => array(),
				),
			)
		);

		$this->assertStringNotContainsString('class="wrap aips-wrap"', $output);
		$this->assertStringNotContainsString('class="aips-page-header"', $output);
		$this->assertStringContainsString('id="aips-telemetry-panel"', $output);
	}

	public function test_dev_tools_template_renders_as_partial() {
		$output = $this->render_template(
			'dev-tools.php',
			array()
		);

		$this->assertStringNotContainsString('class="wrap aips-wrap"', $output);
		$this->assertStringNotContainsString('class="aips-page-header"', $output);
		$this->assertStringContainsString('id="aips-dev-scaffold-form"', $output);
	}
}

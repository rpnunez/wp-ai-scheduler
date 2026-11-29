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

	public function test_legacy_system_status_template_is_removed() {
		$this->assertFileDoesNotExist(AIPS_PLUGIN_DIR . 'templates/admin/system-status.php');
	}

	public function test_overview_template_renders_cards_and_bundle() {
		$output = $this->render_template(
			'diagnostics-overview.php',
			array(
				'snapshot' => array(
					'overall'     => array('label' => 'Operational', 'type' => 'success'),
					'cards'       => array(
						array('key' => 'cron', 'label' => 'Cron', 'value' => 'Active', 'type' => 'success', 'href' => ''),
					),
					'recommended' => array('label' => 'View insights', 'href' => '#'),
				),
				'support_bundle' => "# report\n",
			)
		);
		$this->assertStringContainsString('aips-diagnostics-overview', $output);
		$this->assertStringContainsString('Copy Support Bundle', $output);
		$this->assertStringContainsString('Cron', $output);
	}

	public function test_repair_template_leaves_destructive_tasks_unchecked() {
		$output = $this->render_template(
			'system-health.php',
			array(
				'refresh_task_groups' => array(
					array(
						'label' => 'System Maintenance',
						'tasks' => array(
							array(
								'step'        => 'rebuild_caches',
								'label'       => 'Warm System Caches',
								'destructive' => false,
							),
							array(
								'step'        => 'prune_history_logs',
								'label'       => 'Prune History Logs',
								'destructive' => true,
							),
						),
					),
				),
				'tables_status' => array(),
			)
		);
		$this->assertStringContainsString('aips-refresh-task-destructive', $output);
		$this->assertStringContainsString('aips-advanced-maintenance', $output);
		$this->assertStringNotContainsString('Cron Status', $output);
		$this->assertMatchesRegularExpression('/value="rebuild_caches"[^>]*checked/', $output);
		$this->assertDoesNotMatchRegularExpression('/value="prune_history_logs"[^>]*checked/', $output);
	}

	public function test_dev_tools_template_includes_seeder_form() {
		$output = $this->render_template(
			'dev-tools.php',
			array()
		);

		$this->assertStringContainsString('id="aips-seeder-form"', $output);
		$this->assertStringContainsString('id="aips-seeder-log"', $output);
	}

	public function test_operations_insights_template_renders_as_partial() {
		$output = $this->render_template(
			'operations-insights.php',
			array(
				'days'                => 14,
				'history_trend'       => array(),
				'duration_by_flow'    => array(),
				'retry_counts'        => array(),
				'failure_reasons'     => array(),
				'recommended_actions' => array(),
			)
		);

		$this->assertStringNotContainsString('class="wrap aips-admin-wrap"', $output);
		$this->assertStringNotContainsString('<h1>Operations Insights</h1>', $output);
		$this->assertStringContainsString('Export JSON', $output);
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

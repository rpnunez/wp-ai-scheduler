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

	public function test_background_processes_template_renders_jobs_panel() {
		$output = $this->render_template(
			'background-processes.php',
			array(
				'bg_processes'           => array(
					array(
						'key'          => 'bulk_generation',
						'label'        => 'Bulk Post Generation',
						'description'  => 'Bulk runs',
						'uses_ai'      => true,
						'status'       => 'idle',
						'status_label' => 'Idle',
						'is_active'    => false,
						'can_start'    => false,
						'can_pause'    => false,
						'can_resume'   => false,
						'can_cancel'   => false,
						'processed'    => 0,
						'total'        => 0,
						'percent'      => 0,
						'ai_calls_used' => 0,
						'message'      => '',
					),
					array(
						'key'          => 'content_indexer_queue',
						'label'        => 'Content Indexer Queue',
						'description'  => 'Queue',
						'uses_ai'      => true,
						'status'       => 'idle',
						'status_label' => 'Idle',
						'is_active'    => false,
						'can_start'    => false,
						'can_pause'    => false,
						'can_resume'   => false,
						'can_cancel'   => false,
						'processed'    => 0,
						'total'        => 0,
						'percent'      => 0,
						'ai_calls_used' => 0,
						'message'      => '',
					),
				),
				'jobs_status_filters'    => AIPS_Background_Jobs_Controller::get_status_filter_labels(),
				'jobs_type_options'      => array( 'bulk_post_generation' => 'Bulk Post Generation <b>' ),
				'jobs_group_options'     => array( 'aips-bulk-batch' ),
				'jobs_process_directory' => array(
					'bulk_generation'       => array( 'label' => 'Bulk Post Generation', 'job_types' => array( 'bulk_post_generation' ) ),
					'content_indexer_queue' => array( 'label' => 'Content Indexer Queue', 'job_types' => array() ),
				),
			)
		);

		$this->assertStringContainsString( 'id="aips-jobs-panel"', $output );
		$this->assertStringContainsString( 'id="aips-tmpl-job-row"', $output );
		$this->assertStringContainsString( 'id="aips-job-detail-modal"', $output );
		$this->assertStringContainsString( 'data-aips-jobs-status="open"', $output );
		$this->assertStringContainsString( 'data-aips-jobs-status="failed"', $output );

		// Only job-backed processes get a "View jobs" link.
		$this->assertStringContainsString( 'data-aips-jobs-process="bulk_generation"', $output );
		$this->assertStringNotContainsString( 'data-aips-jobs-process="content_indexer_queue"', $output );

		// Option labels are escaped.
		$this->assertStringContainsString( 'Bulk Post Generation &lt;b&gt;', $output );

		// The two old static job tables are gone.
		$this->assertStringNotContainsString( 'Recent runs', $output );
		$this->assertStringNotContainsString( 'Unified Infrastructure', $output );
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

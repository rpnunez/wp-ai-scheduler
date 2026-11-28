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
				'telemetry_enabled'   => true,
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

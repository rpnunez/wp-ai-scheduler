<?php
/**
 * Tests for the upgrade, import, notice and Run Now entry points.
 *
 * @package AI_Post_Scheduler
 */

/**
 * Covers the places where subject-first generation is started or reported.
 */
class Test_AIPS_Subject_Entry_Points extends WP_UnitTestCase {

	/**
	 * AI service to put back after a test replaced it.
	 *
	 * @var AIPS_AI_Service_Interface|null
	 */
	private $original_ai;

	/**
	 * Mark the upgrade as complete and prepare an administrator AJAX request.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		update_option('aips_db_version', AIPS_VERSION);
		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));
		$_POST = array('nonce' => wp_create_nonce('aips_ajax_nonce'));
	}

	/**
	 * Put back the AI service and clear the request.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		if ($this->original_ai) {
			$this->bind_ai($this->original_ai);
			$this->original_ai = null;
		}

		$_POST = $_REQUEST = array();
		parent::tearDown();
	}

	/**
	 * Make the container return this AI service.
	 *
	 * @param AIPS_AI_Service_Interface $service AI service.
	 * @return void
	 */
	private function bind_ai($service): void {
		AIPS_Container::get_instance()->singleton(AIPS_AI_Service_Interface::class, function () use ($service) { return $service; });
	}

	/**
	 * Create a template that skips a repeated subject.
	 *
	 * @param array $fields Values that replace the defaults.
	 * @return object Stored template.
	 */
	private function template(array $fields = array()): object {
		$repository = new AIPS_Template_Repository();

		return $repository->get_by_id($repository->create(array_merge(array(
			'name'            => 'Tooling',
			'post_status'     => 'draft',
			'is_active'       => 1,
			'prompt_template' => 'Cover {{topic}}',
			'title_prompt'    => 'Write about {{subject}}',
			'subject_policy'  => array('enabled' => 1, 'attempts' => 1, 'fallback' => 'skip'),
		), $fields)));
	}

	/**
	 * Run an AJAX handler and return its decoded response.
	 *
	 * @param callable $handler Controller method.
	 * @param array    $post    Request values.
	 * @return array
	 */
	private function ajax(callable $handler, array $post): array {
		$_POST    = array_merge($_POST, $post);
		$_REQUEST = $_POST;
		ob_start();

		try {
			$handler();
		} catch (WPAjaxDieContinueException | WPAjaxDieStopException $e) {
			// Expected after wp_send_json_*().
		} finally {
			$output = ob_get_clean();
		}

		$response = json_decode($output, true);

		$this->assertIsArray($response, 'The handler must send one JSON response.');

		return $response;
	}

	/**
	 * Create a controller whose scheduler returns fixed results.
	 *
	 * @param array $results One result per expected run.
	 * @return AIPS_Schedule_Controller
	 */
	private function controller(array $results): AIPS_Schedule_Controller {
		$scheduler = $this->getMockBuilder(AIPS_Scheduler::class)->onlyMethods(array('run_schedule_now'))->getMock();
		$scheduler->expects($this->exactly(count($results)))->method('run_schedule_now')->willReturnOnConsecutiveCalls(...$results);

		return new AIPS_Schedule_Controller($scheduler);
	}

	/**
	 * Create the error that a skipped run returns.
	 *
	 * @return WP_Error
	 */
	private function skip(): WP_Error {
		return new WP_Error('aips_duplicate_subject', 'All posts skipped.');
	}

	// ------------------------------------------------------------------
	// Upgrade trigger
	// ------------------------------------------------------------------

	/**
	 * Requests that must or must not run the upgrade.
	 *
	 * @return array
	 */
	public function upgrade_requests() {
		return array(
			'WP-CLI with an old schema'       => array(true, '3.11.1', 'upgraded'),
			'WP-CLI with the current schema'  => array(true, AIPS_VERSION, 'idle'),
			'front end request, old schema'   => array(false, '3.11.1', 'idle'),
		);
	}

	/**
	 * A pending upgrade runs under WP-CLI, but not on a front end request.
	 *
	 * WP_CLI is a constant, so each case loads the plugin file in its own PHP process.
	 *
	 * @dataProvider upgrade_requests
	 *
	 * @param bool   $cli      Whether WP_CLI is defined.
	 * @param string $version  Stored database version.
	 * @param string $expected 'upgraded' or 'idle'.
	 * @return void
	 */
	public function test_wp_cli_runs_a_pending_upgrade($cli, $version, $expected) {
		// Replace WordPress with the few functions the plugin file needs.
		$script = '<?php
			define("ABSPATH", __DIR__ . "/");
			' . ($cli ? 'define("WP_CLI", true);' : '') . '
			function plugin_dir_path($f) { return dirname($f) . "/"; }
			function plugin_dir_url($f) { return "http://example.test/"; }
			function plugin_basename($f) { return basename($f); }
			function add_action() {}
			function add_filter() {}
			function register_activation_hook() {}
			function register_deactivation_hook() {}
			function is_admin() { return false; }
			function wp_doing_cron() { return false; }
			function get_option($name, $default = false) { return ' . var_export($version, true) . '; }
			class AIPS_DB_Migrations { public static $ran = "idle"; public static function check_and_run() { self::$ran = "upgraded"; } }
			require ' . var_export(AIPS_PLUGIN_DIR . 'ai-post-scheduler.php', true) . ';
			(new ReflectionClass("AI_Post_Scheduler"))->newInstanceWithoutConstructor()->check_upgrades();
			echo AIPS_DB_Migrations::$ran;';
		$file = tempnam(sys_get_temp_dir(), 'aips-cli-');
		file_put_contents($file, $script);
		$output = array();
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $output, $status);
		unlink($file);

		$this->assertSame(0, $status, implode("\n", $output));
		$this->assertSame($expected, implode("\n", $output));
	}

	// ------------------------------------------------------------------
	// MySQL import
	// ------------------------------------------------------------------

	/**
	 * Importing an old dump restores missing columns and converts its title prompts.
	 *
	 * The WordPress test library turns CREATE and DROP into temporary-table
	 * statements, so the old table only shadows the real one until it is dropped.
	 *
	 * @return void
	 */
	public function test_mysql_import_repairs_an_old_table_and_its_prompts() {
		global $wpdb;

		$table   = $wpdb->prefix . 'aips_templates';
		$current = $wpdb->get_row("SHOW CREATE TABLE $table", ARRAY_N)[1];

		// Remove the 3.12.0 columns from the current table definition.
		$old     = preg_replace('/^\s*`subject_(?:prompt|policy)`.*\R/m', '', $current);

		$this->assertStringNotContainsString('subject_prompt', $old);

		$file = tempnam(sys_get_temp_dir(), 'aips-sql-');
		file_put_contents($file, "-- AI Post Scheduler Data Export\n"
			. "DROP TABLE IF EXISTS `$table`;\n$old;\n"
			. "INSERT INTO `$table` (`id`, `name`, `prompt_template`, `title_prompt`) VALUES ('991', 'Old', 'Body {{topic}}', 'Title for {{topic}}');\n");

		// Records of an earlier upgrade must not block the imported row.
		update_option('aips_312_subject_migration', array('aips_templates' => array(991 => array('migrated' => true))));
		update_option('aips_312_original_aips_templates_991', 'Another {{topic}}');

		try {
			$result  = (new AIPS_Data_Management_Import_MySQL())->import($file);
			$columns = $wpdb->get_col("SHOW COLUMNS FROM $table");
			$row     = $wpdb->get_row("SELECT title_prompt, prompt_template FROM $table WHERE id = 991");
		} finally {
			unlink($file);
			$wpdb->query("DROP TEMPORARY TABLE IF EXISTS $table");

			// ALTER TABLE commits, so the test transaction cannot undo these.
			delete_option('aips_312_subject_migration');
			delete_option('aips_312_original_aips_templates_991');
			wp_cache_flush();
		}

		$this->assertTrue($result);
		$this->assertContains('subject_prompt', $columns);
		$this->assertContains('subject_policy', $columns);
		$this->assertSame('Title for {{subject}}', $row->title_prompt);
		$this->assertSame('Body {{topic}}', $row->prompt_template);
	}

	// ------------------------------------------------------------------
	// Templates page notice
	// ------------------------------------------------------------------

	/**
	 * Render the Templates page without cached templates.
	 *
	 * @return string HTML.
	 */
	private function templates_page(): string {
		wp_cache_flush();
		AIPS_Cache::reset_request_cache();
		ob_start();

		try {
			(new AIPS_Templates())->render_page();
		} finally {
			$html = ob_get_clean();
		}

		return $html;
	}

	/**
	 * The notice names a blocked template until its title prompt is corrected.
	 *
	 * @return void
	 */
	public function test_templates_page_names_only_prompts_that_still_need_attention() {
		global $wpdb;

		$notice = 'These templates cannot generate posts until you replace';
		$bad    = (int) $this->template(array('name' => 'Blocked & Old'))->id;
		$fixed  = (int) $this->template(array('name' => 'Already Corrected'))->id;
		$wpdb->update($wpdb->prefix . 'aips_templates', array('title_prompt' => 'On {{topic}}'), array('id' => $bad));

		$this->assertStringNotContainsString($notice, $this->templates_page());

		update_option(AIPS_Subject_Repository::FAILED_PROMPTS_OPTION, array('aips_templates' => array($bad, $fixed)));

		$this->assertMatchesRegularExpression('/' . $notice . '[^<]*title prompt: Blocked &amp; Old</', $this->templates_page());

		(new AIPS_Template_Repository())->update($bad, array('title_prompt' => 'On {{subject}}'));

		$this->assertStringNotContainsString($notice, $this->templates_page());
	}

	// ------------------------------------------------------------------
	// Run Now responses
	// ------------------------------------------------------------------

	/**
	 * Run Now reports a skipped post as a success without posts.
	 *
	 * @return void
	 */
	public function test_run_now_reports_a_skip_as_success() {
		$response = $this->ajax(array($this->controller(array($this->skip())), 'ajax_run_now'), array('schedule_id' => 5));

		$this->assertTrue($response['success']);
		$this->assertSame('All posts skipped.', $response['data']['message']);
		$this->assertSame(array(), $response['data']['post_ids']);
	}

	/**
	 * A bulk run lists real errors, but not skips.
	 *
	 * @return void
	 */
	public function test_bulk_run_now_does_not_count_skips_as_failures() {
		$response = $this->ajax(
			array($this->controller(array($this->skip(), 456, new WP_Error('broken', 'Broken'))), 'ajax_bulk_run_now_schedules'),
			array('ids' => array(5, 6, 7))
		);

		$this->assertTrue($response['success']);
		$this->assertSame(array(456), $response['data']['post_ids']);
		$this->assertCount(1, $response['data']['errors']);
		$this->assertStringContainsString('Broken', $response['data']['errors'][0]);
	}

	/**
	 * A bulk run in which everything is skipped is a success.
	 *
	 * @return void
	 */
	public function test_bulk_run_now_with_only_skips_is_not_an_error() {
		$response = $this->ajax(
			array($this->controller(array($this->skip(), $this->skip())), 'ajax_bulk_run_now_schedules'),
			array('ids' => array(5, 6))
		);

		$this->assertTrue($response['success']);
		$this->assertSame(array(), $response['data']['errors']);
	}

	/**
	 * Resuming an unfinished batch reports a skip as a success.
	 *
	 * @return void
	 */
	public function test_resume_reports_a_skip_as_success() {
		$id = (new AIPS_Schedule_Repository())->create(array(
			'template_id'    => $this->template()->id,
			'frequency'      => 'daily',
			'next_run'       => time() + HOUR_IN_SECONDS,
			'batch_progress' => wp_json_encode(array('completed' => 1, 'total' => 3, 'last_index' => 0, 'post_ids' => array())),
		));

		$response = $this->ajax(
			array($this->controller(array($this->skip())), 'ajax_resume_schedule_batch'),
			array('id' => $id, 'type' => AIPS_Unified_Schedule_Service::TYPE_TEMPLATE)
		);

		$this->assertTrue($response['success']);
		$this->assertSame('All posts skipped.', $response['data']['message']);
	}

	/**
	 * The unified handlers report a skip as a success.
	 *
	 * They build their own scheduler, so this drives a real skipped run.
	 *
	 * @return void
	 */
	public function test_unified_run_now_handlers_report_a_skip_as_success() {
		$template          = $this->template();

		// The subject is already used, so the only suggestion is a duplicate.
		$existing          = new AIPS_Subject_Run();
		$existing->history_id  = 881001;
		$existing->template_id = (int) $template->id;
		$existing->subject     = 'Git Worktrees';

		$this->assertTrue(AIPS_Subject_Repository::save($existing, 991001));

		$id = (new AIPS_Schedule_Repository())->create(array(
			'template_id' => $template->id, 'frequency' => 'daily', 'topic' => '', 'next_run' => time() + HOUR_IN_SECONDS,
		));

		$this->original_ai = AIPS_Container::get_instance()->make(AIPS_AI_Service_Interface::class);
		$ai = $this->createMock(AIPS_AI_Service_Interface::class);
		$ai->method('is_available')->willReturn(true);
		$ai->expects($this->exactly(2))->method('generate_text')->willReturn('Git Worktrees');
		$this->bind_ai($ai);

		$type     = AIPS_Unified_Schedule_Service::TYPE_TEMPLATE;
		$response = $this->ajax(array(new AIPS_Schedule_Controller(), 'ajax_unified_run_now'), array('id' => $id, 'type' => $type));

		$this->assertTrue($response['success']);
		$this->assertSame(array(), $response['data']['post_ids']);
		$this->assertStringContainsString('skipped', $response['data']['message']);

		$response = $this->ajax(array(new AIPS_Schedule_Controller(), 'ajax_unified_bulk_run_now'), array('items' => array(array('id' => $id, 'type' => $type))));

		$this->assertTrue($response['success']);
		$this->assertSame(array(), $response['data']['errors']);
	}
}

<?php
/**
 * Regression tests for subject skips, upgrades, imports and locks.
 *
 * @package AI_Post_Scheduler
 */

/**
 * Covers how subject-first generation behaves when something is skipped, fails or is old.
 */
class Test_AIPS_Subject_Reliability extends WP_UnitTestCase {

	/**
	 * Install the schema and mark the subject upgrade as complete.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		update_option('aips_db_version', AIPS_VERSION);
	}

	/**
	 * Create a template.
	 *
	 * @param array $fields Values that replace the defaults.
	 * @return object Stored template.
	 */
	private function template(array $fields = array()): object {
		$id = (new AIPS_Template_Repository())->create(array_merge(array(
			'name'            => 'Tooling',
			'post_status'     => 'draft',
			'is_active'       => 1,
			'prompt_template' => 'Cover {{topic}}',
			'title_prompt'    => 'Write about {{subject}}',
			'subject_policy'  => array('enabled' => 0),
		), $fields));

		return (new AIPS_Template_Repository())->get_by_id($id);
	}

	/**
	 * Store a prompt the way versions before 3.12 did.
	 *
	 * @param string $table  Table name without prefix.
	 * @param int    $id     Row ID.
	 * @param string $prompt Title prompt.
	 * @return void
	 */
	private function store_old_title(string $table, int $id, string $prompt): void {
		global $wpdb;

		$wpdb->update($wpdb->prefix . $table, array('title_prompt' => $prompt), array('id' => $id));
	}

	/**
	 * Read a title prompt directly from the database.
	 *
	 * @param string $table Table name without prefix.
	 * @param int    $id    Row ID.
	 * @return string
	 */
	private function stored_title(string $table, int $id): string {
		global $wpdb;

		return (string) $wpdb->get_var($wpdb->prepare("SELECT title_prompt FROM {$wpdb->prefix}$table WHERE id = %d", $id));
	}

	/**
	 * Save a subject as used by an existing post.
	 *
	 * @param int    $template_id Template ID.
	 * @param string $subject     Subject.
	 * @param int    $history_id  History record ID.
	 * @return void
	 */
	private function reserve(int $template_id, string $subject, int $history_id = 880001): void {
		$run              = new AIPS_Subject_Run();
		$run->history_id  = $history_id;
		$run->template_id = $template_id;
		$run->subject     = $subject;

		$this->assertTrue(AIPS_Subject_Repository::save($run, 990001));
	}

	/**
	 * Create an AI service that answers with a callback.
	 *
	 * @param callable $text Receives the prompt and options, returns the text.
	 * @return AIPS_AI_Service_Interface
	 */
	private function ai(callable $text) {
		$ai = $this->createMock(AIPS_AI_Service_Interface::class);
		$ai->method('is_available')->willReturn(true);
		$ai->method('generate_text')->willReturnCallback($text);

		return $ai;
	}

	/**
	 * Create a minimal history container.
	 *
	 * @param int $id History record ID.
	 * @return object
	 */
	private function history(int $id = 880100) {
		return new class($id) {
			private $id;
			public function __construct($id) { $this->id = $id; }
			public function get_id() { return $this->id; }
			public function record() {}
		};
	}

	/**
	 * A skipped post returns its own code and sends no failure notification.
	 *
	 * @return void
	 */
	public function test_generate_post_returns_the_skip_code_without_a_failure_notification() {
		$template = $this->template(array('subject_policy' => array('enabled' => 1, 'attempts' => 1, 'fallback' => 'skip')));
		$this->reserve((int) $template->id, 'Git Worktrees');
		$failures = 0;
		$listener = function () use (&$failures) { ++$failures; };
		add_action('aips_generation_failed', $listener);
		$result = (new AIPS_Generator(null, $this->ai(function () { return 'Git Worktrees'; })))
			->generate_post($template, null, '', array('creation_method' => 'manual'));
		remove_action('aips_generation_failed', $listener);

		$this->assertWPError($result);
		$this->assertSame('aips_duplicate_subject', $result->get_error_code());
		$this->assertSame(0, $failures);
	}

	/**
	 * A run in which every post is skipped is logged as skipped, not failed.
	 *
	 * @return void
	 */
	public function test_all_skipped_schedule_run_is_neutral_and_closes_its_slot() {
		$template    = $this->template(array('subject_policy' => array('enabled' => 1, 'attempts' => 1, 'fallback' => 'skip')));
		$schedules   = new AIPS_Schedule_Repository();
		$schedule_id = $schedules->create(array('template_id' => $template->id, 'frequency' => 'daily', 'topic' => '', 'next_run' => time() + HOUR_IN_SECONDS));
		$this->reserve((int) $template->id, 'Git Worktrees');
		$failures = 0;
		$listener = function () use (&$failures) { ++$failures; };

		foreach (array('aips_scheduler_error', 'aips_schedule_execution_failed', 'aips_generation_failed') as $hook) {
			add_action($hook, $listener);
		}

		$scheduler = new AIPS_Scheduler();
		$scheduler->set_generator(new AIPS_Generator(null, $this->ai(function () { return 'Git Worktrees'; })));
		$result = $scheduler->run_schedule_now($schedule_id, 1, false);

		foreach (array('aips_scheduler_error', 'aips_schedule_execution_failed', 'aips_generation_failed') as $hook) {
			remove_action($hook, $listener);
		}

		$this->assertTrue(AIPS_Schedule_Result_Handler::is_duplicate_skip($result));
		$this->assertSame(0, $failures);

		global $wpdb;

		// The activity log must show the neutral event.
		$types = $wpdb->get_col("SELECT details FROM {$wpdb->prefix}aips_history_log ORDER BY id DESC LIMIT 5");

		$this->assertStringContainsString('schedule_skipped', implode('', $types));
		$this->assertStringNotContainsString('manual_schedule_failed', implode('', $types));
	}

	/**
	 * A skip closes its slot, whether or not the slot was already pending.
	 *
	 * @return void
	 */
	public function test_skipped_slot_is_closed_in_the_ledger() {
		$ledger  = new AIPS_Schedule_Missed_Runs_Repository();
		$handler = new AIPS_Schedule_Result_Handler(
			$this->createMock(AIPS_Schedule_Repository_Interface::class),
			$this->createMock(AIPS_History_Service_Interface::class),
			$this->createMock(AIPS_History_Repository_Interface::class),
			$this->createMock(AIPS_Logger_Interface::class)
		);

		$slot = time() - HOUR_IN_SECONDS;
		$ledger->record_missed_slot(77002, $slot);

		foreach (array(77001, 77002) as $id) {
			$handler->handle_post_execution_cleanup(
				(object) array('schedule_id' => $id, 'frequency' => 'daily', 'slot_time' => $slot),
				new WP_Error('aips_duplicate_subject', 'skipped')
			);

			$this->assertSame('skipped', $ledger->get_by_schedule_and_slot($id, $slot)->status);
			$this->assertSame(array(), $ledger->get_pending_for_schedule($id));
		}
	}

	/**
	 * Temporary subject errors are retried; a duplicate skip is not an error.
	 *
	 * @return void
	 */
	public function test_transient_subject_errors_are_systemic() {
		$handler = new AIPS_Schedule_Result_Handler(
			$this->createMock(AIPS_Schedule_Repository_Interface::class),
			$this->createMock(AIPS_History_Service_Interface::class),
			$this->createMock(AIPS_History_Repository_Interface::class),
			$this->createMock(AIPS_Logger_Interface::class)
		);

		foreach (array('aips_subject_upgrade_pending', 'aips_subject_busy', 'aips_subject_history_unavailable') as $code) {
			$this->assertTrue($handler->is_systemic_error(new WP_Error($code, 'retry')));
			$this->assertTrue(AIPS_AI_Error_Classifier::is_systemic_generation_error(new WP_Error($code, 'retry')));
		}

		$this->assertFalse($handler->is_systemic_error(new WP_Error('aips_duplicate_subject', 'skip')));
	}

	/**
	 * Catch-up runs with posts that already exist.
	 *
	 * @return array
	 */
	public function catchup_quantities() {
		return array(
			// Template quantity, posts already recorded, remaining, indexes that generate.
			'skips before the failure'       => array(5, array(701), 2, array(3, 4)),
			'recorded with a larger quantity' => array(1, array(701, 702), 2, array(2, 3)),
			'known post at the start index'  => array(1, array(702), 2, array(2, 3)),
		);
	}

	/**
	 * Catch-up generates exactly the missing posts of a slot.
	 *
	 * @dataProvider catchup_quantities
	 *
	 * @param int   $quantity  Post quantity of the template.
	 * @param int[] $post_ids  Posts already recorded for the slot.
	 * @param int   $remaining Posts still missing.
	 * @param int[] $expected  Post indexes that must be generated.
	 * @return void
	 */
	public function test_catchup_uses_the_template_quantity($quantity, $post_ids, $remaining, $expected) {
		$ledger = new AIPS_Schedule_Missed_Runs_Repository();
		$slot   = time() - HOUR_IN_SECONDS;
		$row    = $ledger->get_by_id($ledger->record_missed_slot(77100 + $quantity, $slot, 'failed_run', $remaining, $post_ids));
		$posts  = $this->createMock(AIPS_Post_Manager::class);

		// The first two posts of the slot already exist.
		$posts->method('get_post_id_for_slot')->willReturnCallback(function ($key) {
			return str_ends_with($key, ':0') ? 701 : (str_ends_with($key, ':1') ? 702 : 0);
		});

		$indexes   = array();
		$generator = $this->createMock(AIPS_Generator::class);
		$generator->method('generate_post')->willReturnCallback(function ($context) use (&$indexes) {
			$indexes[] = (int) substr(strrchr($context->get_trigger_context()['schedule_slot'], ':'), 1);

			return 800 + count($indexes);
		});

		$service  = new AIPS_Schedule_Catchup_Service($ledger, $this->createMock(AIPS_Schedule_Repository_Interface::class), null, $generator, null, $posts);
		$schedule = (object) array('id' => 77100 + $quantity, 'template_id' => 5, 'frequency' => 'daily', 'topic' => 'T', 'is_active' => 1, 'article_structure_id' => 0, 'run_state' => null);
		$template = (object) array('id' => 5, 'name' => 'T', 'is_active' => 1, 'post_quantity' => $quantity, 'article_structure_id' => 0, 'post_status' => 'draft', 'post_type' => 'post', 'post_author' => 1, 'post_category' => 0, 'prompt_template' => 'P');
		$result   = $service->run_catchup_slot($row, $schedule, $template, 5);

		$this->assertSame($remaining, $result['created']);
		$this->assertSame($expected, $indexes);
		$this->assertSame('done', $ledger->get_by_id((int) $row->id)->status);
	}

	/**
	 * A failed read of recent subjects is returned as an error.
	 *
	 * @return void
	 */
	public function test_history_read_error_is_returned() {
		global $wpdb;

		// Point the subject query at a column that does not exist.
		$break = function ($query) {
			return str_starts_with($query, 'SELECT subject FROM') ? 'SELECT missing_column FROM ' . $GLOBALS['wpdb']->options : $query;
		};

		$template   = $this->template(array('subject_policy' => array('enabled' => 1)));
		$suppressed = $wpdb->suppress_errors(true);
		add_filter('query', $break);
		$result = (new AIPS_Subject_Run())->prepare(new AIPS_Template_Context($template), $this->createMock(AIPS_Generator::class), $this->history());
		remove_filter('query', $break);
		$wpdb->suppress_errors($suppressed);

		$this->assertWPError($result);
		$this->assertSame('aips_subject_history_unavailable', $result->get_error_code());
	}

	/**
	 * Templates and voices convert old title variables when they are saved.
	 *
	 * @return void
	 */
	public function test_repositories_store_current_title_variables() {
		$template = $this->template(array('title_prompt' => 'About {{ topic }}'));

		$this->assertSame('About {{subject}}', $this->stored_title('aips_templates', (int) $template->id));

		(new AIPS_Template_Repository())->update($template->id, array('title_prompt' => 'On {{title}}'));

		$this->assertSame('On {{subject}}', $this->stored_title('aips_templates', (int) $template->id));

		$voices = new AIPS_Voices_Repository();
		$id     = (int) $voices->create(array('name' => 'V', 'title_prompt' => 'Bold {{topic}}', 'content_instructions' => 'Be bold'));

		$this->assertSame('Bold {{subject}}', $this->stored_title('aips_voices', $id));
	}

	/**
	 * Imported prompts are upgraded even if a row with the same ID was upgraded before.
	 *
	 * @return void
	 */
	public function test_import_upgrades_old_prompts_despite_an_earlier_report() {
		$id = (int) $this->template()->id;
		$this->store_old_title('aips_templates', $id, 'Restored {{topic}}');
		update_option('aips_312_subject_migration', array('aips_templates' => array($id => array('migrated' => true))));
		update_option('aips_312_original_aips_templates_' . $id, 'Different {{topic}}');

		// Skip the real table writes; only the upgrade after the import matters here.
		$repository = new class {
			public function disable_foreign_key_checks() {}
			public function enable_foreign_key_checks() {}
			public function truncate_table($table) {}
			public function insert_row($table, $row) { return true; }
		};

		$importer = new AIPS_Data_Management_Import_JSON($repository);
		$file     = tempnam(sys_get_temp_dir(), 'aips-import-');
		file_put_contents($file, wp_json_encode(array('tables' => array('aips_templates' => array(array('id' => $id))))));
		$result = $importer->import($file);
		unlink($file);

		$this->assertTrue($result);
		$this->assertSame('Restored {{subject}}', $this->stored_title('aips_templates', $id));
	}

	/**
	 * A prompt that cannot be upgraded is recorded, and the others still are upgraded.
	 *
	 * @return void
	 */
	public function test_one_failed_prompt_does_not_stop_the_upgrade() {
		$bad  = (int) $this->template()->id;
		$good = (int) $this->template()->id;
		$this->store_old_title('aips_templates', $bad, 'Bad {{topic}}');
		$this->store_old_title('aips_templates', $good, 'Good {{topic}}');

		// A backup with other text blocks this row.
		update_option('aips_312_original_aips_templates_' . $bad, 'Conflicting original');

		$this->assertTrue(AIPS_Subject_Repository::migrate_prompts());
		$this->assertSame('Bad {{topic}}', $this->stored_title('aips_templates', $bad));
		$this->assertSame('Good {{subject}}', $this->stored_title('aips_templates', $good));
		$this->assertContains($bad, get_option(AIPS_Subject_Repository::FAILED_PROMPTS_OPTION)['aips_templates']);
	}

	/**
	 * The option lock is used only when connection locks are not supported.
	 *
	 * @return void
	 */
	public function test_connection_lock_falls_back_only_when_unsupported() {
		$storage = $this->getMockBuilder(AIPS_Lock_Repository::class)->onlyMethods(array('take_connection_lock'))->getMock();

		// false means busy; null means unsupported.
		$storage->method('take_connection_lock')->willReturnOnConsecutiveCalls(false, null, null);

		$this->assertFalse(AIPS_Lock::acquire_connection('aips-fallback', 0, 60, $storage), 'A busy lock must not fall back.');
		$this->assertTrue(AIPS_Lock::acquire_connection('aips-fallback', 0, 60, $storage));
		$this->assertFalse(AIPS_Lock::acquire_connection('aips-fallback', 0, 60, $storage));
		$this->assertTrue(AIPS_Lock::release_connection('aips-fallback'));

		$this->assertTrue(AIPS_Subject_Repository::lock(42));
		$this->assertTrue(AIPS_Subject_Repository::lock(42, true));
	}

	/**
	 * The meaning check requests embeddings for the 25 newest subjects and the candidate.
	 *
	 * @return void
	 */
	public function test_semantic_check_limits_embedding_requests() {
		$container = AIPS_Container::get_instance();
		$original  = $container->make(AIPS_Embeddings_Service::class);
		$requests  = 0;
		$service   = $this->createMock(AIPS_Embeddings_Service::class);
		$service->method('is_embeddings_supported')->willReturn(true);
		$service->method('generate_embedding')->willReturnCallback(function () use (&$requests) {
			++$requests;

			return array(1.0, (float) $requests);
		});

		$container->singleton(AIPS_Embeddings_Service::class, function () use ($service) { return $service; });

		try {
			$recent = array();

			for ($i = 0; $i < 60; ++$i) {
				$recent[] = "word$i";
			}

			// score() is private and fills its last two arguments by reference.
			$score   = new ReflectionMethod(AIPS_Subject_Run::class, 'score');
			$score->setAccessible(true);
			$vectors = array();
			$method  = '';
			$args    = array('candidate', $recent, &$vectors, &$method);
			$score->invokeArgs(new AIPS_Subject_Run(), $args);

			$this->assertSame('checked', $method);
			$this->assertSame(26, $requests);
		} finally {
			$container->singleton(AIPS_Embeddings_Service::class, function () use ($original) { return $original; });
		}
	}

	/**
	 * Regenerating a held duplicate keeps it a draft.
	 *
	 * @return void
	 */
	public function test_regeneration_keeps_the_duplicate_draft_hold() {
		$template = $this->template();
		$context  = new AIPS_Template_Context($template, null, 'Git Worktrees', 'regenerate');
		$context->set_trigger_context(array('hold_draft' => true));
		$generator = $this->createMock(AIPS_Generator::class);
		$generator->method('generate_subject_title')->willReturn('Parallel work with Git');
		$run = new AIPS_Subject_Run();

		$this->assertTrue($run->prepare($context, $generator, $this->history()));
		$this->assertTrue($run->draft);

		// Post review reads the hold from the saved snapshot.
		$hold = new ReflectionMethod(AIPS_Post_Review::class, 'review_hold_draft');
		$hold->setAccessible(true);

		$this->assertTrue($hold->invoke(AIPS_Post_Review::instance(), 880100, 0));
		$this->assertFalse($hold->invoke(AIPS_Post_Review::instance(), 880199, 0));
	}

	/**
	 * Unsplash searches for the short subject, not the headline.
	 *
	 * @return void
	 */
	public function test_unsplash_search_uses_the_subject() {
		$images = $this->createMock(AIPS_Image_Service::class);
		$images->method('has_unsplash_access_key')->willReturn(true);
		$images->expects($this->once())->method('fetch_and_upload_unsplash_image')->with('Git Worktrees code')->willReturn(55);
		$generator    = new AIPS_Generator(null, $this->ai(function () { return ''; }), null, $images);
		$run          = new AIPS_Subject_Run();
		$run->subject = 'Git Worktrees';
		$run->title   = 'Ten Ways to Work in Parallel with Git';
		$run->enter();

		try {
			$generator->resolve_post_image((object) array('source' => 'unsplash', 'unsplash_keywords' => '{{topic}} code'), $run->title, $run->subject);
		} finally {
			$run->leave();
		}
	}

	/**
	 * An offer that matches the subject is added after generation, even if the headline differs.
	 *
	 * @return void
	 */
	public function test_affiliate_offer_after_generation_matches_the_subject() {
		(new AIPS_Affiliate_Links_Repository())->insert(array(
			'tag' => 'offer', 'label' => 'Worktree Tool', 'affiliate_url' => 'https://example.com/worktree-offer',
			'keywords' => 'worktrees', 'injection_mode' => 'fallback_only', 'cta_html' => '<p><a href="https://example.com/worktree-offer">Tool</a></p>',
		));

		$template = $this->template(array('affiliate_links_enabled' => 1));
		$ai       = $this->ai(function ($prompt, $options) {
			$type = $options['request_type'] ?? '';

			if ('subject' === $type) {
				return 'Git worktrees';
			}

			return 'title' === $type ? 'Parallel Branches Explained' : str_repeat('Separate directories help you keep several branches open. ', 15);
		});

		$post_id = (new AIPS_Generator(null, $ai))->generate_post($template, null, '', array('creation_method' => 'manual'));

		$this->assertNotWPError($post_id);
		$this->assertStringContainsString('worktree-offer', get_post_field('post_content', $post_id));
	}
}

<?php
/**
 * Covers AIPS_Subject_Run, AIPS_Subject_Repository and AIPS_Subject_Prompt_Builder.
 */
class Test_AIPS_Subject_Run extends WP_UnitTestCase {
	/**
	 * Each schedule setting overrides the template on its own.
	 *
	 * @return void
	 */
	public function test_schedule_settings_inherit_independently() {
		$policy = AIPS_Subject_Run::policy(
			array('window' => 60, 'fallback' => 'draft'),
			array('attempts' => 5, 'enabled' => 0, 'fallback' => 'skip')
		);

		$this->assertSame(60, $policy['window']);
		$this->assertSame(5, $policy['attempts']);
		$this->assertSame(0, $policy['enabled']);
		$this->assertSame('skip', $policy['fallback']);
	}

	/**
	 * Converting a title prompt twice gives the same result, and other variables stay.
	 *
	 * @return void
	 */
	public function test_title_migration_is_idempotent() {
		$expected = 'About {{subject}} / {{subject}} / {{other}}';

		$this->assertSame($expected, AIPS_Subject_Run::migrate_title('About {{ topic }} / {{title}} / {{other}}'));
		$this->assertSame($expected, AIPS_Subject_Run::migrate_title($expected));
	}

	/**
	 * Variables resolve to the current post and are cleared after it.
	 *
	 * @return void
	 */
	public function test_manual_template_and_schedule_have_literal_title_and_no_cross_post_leak() {
		$processor = new AIPS_Template_Processor();

		foreach (array('manual', 'scheduled') as $method) {
			$run = new AIPS_Subject_Run();
			$run->subject = 'Worktrees';
			$run->title = 'Parallel work with Git';
			$run->enter();

			try {
				$this->assertSame('Worktrees / Parallel work with Git / Parallel work with Git', $processor->process('{{subject}} / {{ topic }} / {{title}}'));
				$this->assertSame(array('audience'), $processor->extract_ai_variables('{{subject}} {{audience}}'));
			} finally {
				$run->leave();
			}

			$this->assertNull(AIPS_Subject_Run::current());
		}
	}

	/**
	 * Store a title prompt the way versions before 3.12 did.
	 *
	 * Repositories convert old variables, so write the value directly.
	 *
	 * @param int    $id     Template ID.
	 * @param string $prompt Title prompt.
	 * @return void
	 */
	private function store_old_title($id, $prompt) {
		global $wpdb;

		$wpdb->update($wpdb->prefix . 'aips_templates', array('title_prompt' => $prompt), array('id' => $id));
		wp_cache_flush();
		AIPS_Cache::reset_request_cache();
	}

	/**
	 * The upgrade converts titles once, keeps a backup and never overwrites later edits.
	 *
	 * @return void
	 */
	public function test_storage_upgrade_and_retry_snapshot() {
		$this->assertNotWPError(AIPS_DB_Manager::install_tables());

		$repo = new AIPS_Template_Repository();
		$id = $repo->create(array(
			'name' => 'Migration fixture', 'post_status' => 'draft', 'prompt_template' => 'Body {{topic}}',
			'title_prompt' => 'Write about {{ topic }}', 'subject_prompt' => 'Choose a PHP tool',
			'subject_policy' => array('enabled' => 0, 'attempts' => 4),
		));

		$this->assertGreaterThan(0, $id);

		$this->store_old_title($id, 'Write about {{ topic }}');

		// Run twice: the second pass must change nothing.
		$this->assertTrue(AIPS_Subject_Repository::migrate_prompts());
		$this->assertTrue(AIPS_Subject_Repository::migrate_prompts());

		wp_cache_flush();
		AIPS_Cache::reset_request_cache();
		$row = $repo->get_by_id($id);

		$this->assertSame('Write about {{subject}}', $row->title_prompt);
		$this->assertSame('Body {{topic}}', $row->prompt_template);
		$this->assertSame('Choose a PHP tool', $row->subject_prompt);
		$this->assertSame(0, AIPS_Subject_Run::policy($row->subject_policy)['enabled']);
		$this->assertSame('Write about {{ topic }}', get_option('aips_312_original_aips_templates_' . $id));

		// A saved snapshot can be loaded, and its subject counts as recent.
		$run = new AIPS_Subject_Run();
		$run->template_id = $id;
		$run->history_id = 42;
		$run->subject = 'PHPStan';
		$run->variables = array('audience' => 'Developers');

		$this->assertTrue(AIPS_Subject_Repository::save($run, 24));
		$this->assertSame($run->variables, AIPS_Subject_Repository::load(42)['variables']);
		$this->assertContains('PHPStan', AIPS_Subject_Repository::recent($id, 30));

		// Restoring works until the prompt is edited.
		$this->assertTrue(AIPS_Subject_Repository::restore_prompt('aips_templates', $id));
		$this->assertSame('Write about {{ topic }}', $repo->get_by_id($id)->title_prompt);
		$this->assertTrue(AIPS_Subject_Repository::migrate_prompts());

		$repo->update($id, array('title_prompt' => 'Write About {{subject}}'));

		$this->assertFalse(AIPS_Subject_Repository::restore_prompt('aips_templates', $id));
		$this->assertSame('Write About {{subject}}', $repo->get_by_id($id)->title_prompt);
	}

	/**
	 * Word similarity, setting limits and circular prompts.
	 *
	 * @return void
	 */
	public function test_local_similarity_and_limits() {
		$this->assertSame(1.0, AIPS_Subject_Run::similarity('Git Worktrees!', 'git worktrees'));
		$this->assertSame(0.0, AIPS_Subject_Run::similarity('Git Worktrees', 'Docker Compose'));
		$this->assertSame(10, AIPS_Subject_Run::clean(array('attempts' => 99))['attempts']);
		$this->assertTrue(AIPS_Subject_Run::circular('Choose {{subject}}', ''));
		$this->assertFalse(AIPS_Subject_Run::circular('', 'Write about {{subject}}'));
	}

	/**
	 * Manual and scheduled runs, with and without a subject prompt.
	 *
	 * @return array<string, bool[]> Whether to use a schedule, and a pre-3.12 template.
	 */
	public function sources() {
		return array(
			'template' => array(false, false),
			'schedule' => array(true, false),
			'legacy template without subject prompt' => array(false, true),
			'legacy schedule without subject prompt' => array(true, true),
		);
	}

	/**
	 * Run Now without a topic generates the subject, headline and body in order.
	 *
	 * @dataProvider sources
	 *
	 * @param bool $schedule Whether to run through a schedule.
	 * @param bool $legacy   Whether the template predates subject prompts.
	 * @return void
	 */
	public function test_run_now_persists_generated_headline_with_blank_input($schedule, $legacy) {
		$templates = new AIPS_Template_Repository();
		$id = $templates->create(array(
			'name' => 'Developer Tooling', 'post_status' => 'draft', 'is_active' => 1,
			'prompt_template' => 'Guide to {{topic}} for {{audience}}. Headline: {{title}}. Subject: {{subject}}',
			'subject_prompt' => $legacy ? '' : 'Choose a Git feature',
			'title_prompt' => $legacy ? 'Write about {{ topic }} for {{audience}}' : 'Write about {{subject}} for {{audience}}',
			'subject_policy' => $legacy ? array() : array('enabled' => 0),
		));

		$this->assertGreaterThan(0, $id);

		if ($schedule) {
			$schedules = new AIPS_Schedule_Repository();
			$schedule_id = $schedules->create(array('template_id' => $id, 'frequency' => 'daily', 'topic' => '', 'next_run' => AIPS_DateTime::now()->timestamp()));

			$this->assertGreaterThan(0, $schedule_id);
		}

		if ($legacy) {
			$this->store_old_title($id, 'Write about {{ topic }} for {{audience}}');

			$this->assertTrue(AIPS_Subject_Repository::migrate_prompts());

			$template = $templates->get_by_id($id);

			$this->assertSame('Write about {{subject}} for {{audience}}', $template->title_prompt);
			$this->assertStringContainsString('{{topic}}', $template->prompt_template);

			if ($schedule) {
				$this->assertSame('', (string) $schedules->get_by_id($schedule_id)->topic);
			}
		}

		// Answer by request type, and check that each prompt has its values filled in.
		$ai = $this->createMock(AIPS_AI_Service_Interface::class);
		$ai->method('is_available')->willReturn(true);
		$requests = array();
		$ai->method('generate_text')->willReturnCallback(function ($prompt, $options) use (&$requests, $legacy) {
			$type = $options['request_type'];
			$requests[] = $type;

			if ('subject' === $type) {
				$this->assertStringContainsString($legacy ? 'Developer Tooling' : 'Choose a Git feature', $prompt);
				$this->assertStringNotContainsString('{{', $prompt);

				return 'Git Worktrees';
			}

			if ('post_ai_variables' === $type) {
				return '{"audience":"PHP developers"}';
			}

			if ('title' === $type) {
				$this->assertStringContainsString('Write about Git Worktrees for PHP developers', $prompt);

				return 'Working in Parallel with Git';
			}

			if ('content' === $type) {
				$this->assertStringContainsString('Guide to Working in Parallel with Git for PHP developers', $prompt);
				$this->assertStringNotContainsString('{{topic}}', $prompt);
				$this->assertStringContainsString('Headline: Working in Parallel with Git. Subject: Git Worktrees', $prompt);

				return str_repeat('A worktree lets you keep separate directories for different Git branches. ', 15);
			}

			return 'An introduction to parallel work with Git worktrees.';
		});

		$generator = new AIPS_Generator(null, $ai);

		if ($schedule) {
			$scheduler = new AIPS_Scheduler();
			$scheduler->set_generator($generator);
			$result = $scheduler->run_schedule_now($schedule_id, 1, false);
		} else {
			$result = $generator->generate_post($templates->get_by_id($id), null, '', array('creation_method' => 'manual'));
		}

		$this->assertNotWPError($result);

		$post_id = is_array($result) ? reset($result) : $result;

		$this->assertGreaterThan(0, $post_id);
		$this->assertSame('Working in Parallel with Git', get_post_field('post_title', $post_id));

		// The headline and the variables are requested only once.
		$this->assertSame(1, count(array_keys($requests, 'title')));
		$this->assertSame(1, count(array_keys($requests, 'post_ai_variables')));
		$this->assertSame('Git Worktrees', AIPS_Subject_Repository::load(0, $post_id)['subject']);
	}

	/**
	 * A batch sees all its own posts, but not reservations that were abandoned.
	 *
	 * @return void
	 */
	public function test_batch_includes_older_posts_but_expires_abandoned_reservations() {
		global $wpdb;

		$run = new AIPS_Subject_Run();
		$run->template_id = 87711;
		$run->batch_key = hash('sha256', 'same-slot');

		foreach (array('Earlier', 'Latest', 'Abandoned') as $index => $text) {
			$run->subject = $text;
			$run->history_id = 87720 + $index;

			$this->assertTrue(AIPS_Subject_Repository::save($run, 2 === $index ? 0 : 87730 + $index));
		}

		// Make every row old, so only rows with a post still count.
		$wpdb->update($wpdb->prefix . 'aips_subject_runs', array('created_at' => 1), array('batch_key' => $run->batch_key));

		$this->assertSame(array('Latest'), AIPS_Subject_Repository::recent(87711, 1));
		$this->assertSame(array('Latest', 'Earlier'), AIPS_Subject_Repository::recent(87711, 1, $run->batch_key));
		$this->assertSame('Abandoned', AIPS_Subject_Repository::load(87722)['subject']);
	}

	/**
	 * Every fallback setting.
	 *
	 * @return array[]
	 */
	public function duplicate_actions() {
		return array(array('skip'), array('draft'), array('accept'));
	}

	/**
	 * The fallback setting applies once all attempts repeat a subject.
	 *
	 * @dataProvider duplicate_actions
	 *
	 * @param string $action Fallback setting.
	 * @return void
	 */
	public function test_duplicate_exhaustion($action) {
		$existing = new AIPS_Subject_Run();
		$existing->history_id = 99221;
		$existing->template_id = 99222;
		$existing->subject = 'Git Worktrees';

		$this->assertTrue(AIPS_Subject_Repository::save($existing, 9223));

		$template = (object) array(
			'id' => 99222, 'name' => 'Tooling', 'prompt_template' => 'Cover {{topic}}',
			'title_prompt' => 'Write about {{subject}}',
			'subject_policy' => array('attempts' => 2, 'enabled' => 1, 'fallback' => $action),
		);

		$history = new class {
			public function get_id() { return 99224; }
			public function record() {}
		};

		$generator = $this->createMock(AIPS_Generator::class);
		$generator->expects($this->exactly(2))->method('generate_content')->willReturn('Git Worktrees');
		$generator->expects('skip' === $action ? $this->never() : $this->once())->method('generate_subject_title')->willReturn('Parallel work with Git');
		$run = new AIPS_Subject_Run();
		$result = $run->prepare(new AIPS_Template_Context($template), $generator, $history);

		if ('skip' === $action) {
			$this->assertSame('aips_duplicate_subject', $result->get_error_code());
		} else {
			$this->assertTrue($result);
			$this->assertSame('draft' === $action, $run->draft);
		}
	}

	/**
	 * Duplicates are also detected in a run without a history record.
	 *
	 * @return void
	 */
	public function test_null_history_still_runs_duplicate_check() {
		$existing = new AIPS_Subject_Run();
		$existing->history_id = 99321;
		$existing->template_id = 99322;
		$existing->subject = 'Git Worktrees';

		$this->assertTrue(AIPS_Subject_Repository::save($existing, 9323));

		$template = (object) array(
			'id' => 99322, 'name' => 'Tooling', 'prompt_template' => 'Cover {{topic}}',
			'title_prompt' => 'Write about {{subject}}',
			'subject_policy' => array('attempts' => 1, 'enabled' => 1, 'fallback' => 'skip'),
		);

		$generator = $this->createMock(AIPS_Generator::class);
		$generator->expects($this->once())->method('generate_content')->willReturn('Git Worktrees');
		$generator->expects($this->never())->method('generate_subject_title');
		$run = new AIPS_Subject_Run();
		$result = $run->prepare(new AIPS_Template_Context($template), $generator, null);

		$this->assertWPError($result);
		$this->assertSame('aips_duplicate_subject', $result->get_error_code());
	}

	/**
	 * The body and headline prompts are only included when the subject is inferred.
	 *
	 * @return void
	 */
	public function test_subject_prompt_builder_omits_body_when_prompt_provided() {
		$template = (object) array(
			'id' => 99401, 'name' => 'Tooling', 'prompt_template' => 'Body {{topic}}',
			'title_prompt' => 'Headline {{subject}}',
		);

		$context = new AIPS_Template_Context($template);
		$inferred = AIPS_Subject_Prompt_Builder::build($context, '');

		$this->assertStringContainsString('"body":"Body [variable]"', $inferred);
		$this->assertStringContainsString('"headline":"Headline [variable]"', $inferred);

		$custom = AIPS_Subject_Prompt_Builder::build($context, 'Pick a tool');

		$this->assertStringNotContainsString('"body":', $custom);
		$this->assertStringNotContainsString('"headline":', $custom);
		$this->assertStringContainsString('Pick a tool', $custom);
	}

	/**
	 * A later save without a post ID keeps the post link and creation time.
	 *
	 * @return void
	 */
	public function test_save_preserves_existing_post_id_and_created_at() {
		global $wpdb;

		$run = new AIPS_Subject_Run();
		$run->history_id = 99501;
		$run->template_id = 99502;
		$run->subject = 'Initial Subject';

		$this->assertTrue(AIPS_Subject_Repository::save($run, 555));

		$table = $wpdb->prefix . 'aips_subject_runs';
		$first = $wpdb->get_row($wpdb->prepare("SELECT post_id, created_at FROM $table WHERE history_id = %d", 99501));
		$run->title = 'Updated Title';

		$this->assertTrue(AIPS_Subject_Repository::save($run, 0));

		$second = $wpdb->get_row($wpdb->prepare("SELECT post_id, created_at FROM $table WHERE history_id = %d", 99501));

		$this->assertSame('555', (string) $second->post_id);
		$this->assertSame((string) $first->created_at, (string) $second->created_at);
	}

	/**
	 * Generation is ready only from database version 3.12.0.
	 *
	 * @return void
	 */
	public function test_is_ready_reflects_db_version() {
		$previous = get_option('aips_db_version');
		update_option('aips_db_version', '3.11.0');

		$this->assertFalse(AIPS_Subject_Repository::is_ready());

		update_option('aips_db_version', '3.12.0');

		$this->assertTrue(AIPS_Subject_Repository::is_ready());

		if (false !== $previous) {
			update_option('aips_db_version', $previous);
		}
	}
}

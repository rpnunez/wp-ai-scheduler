<?php
class Test_AIPS_Subject_Run extends WP_UnitTestCase {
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

	public function test_title_migration_is_idempotent() {
		$expected = 'About {{subject}} / {{subject}} / {{other}}';
		$this->assertSame($expected, AIPS_Subject_Run::migrate_title('About {{ topic }} / {{title}} / {{other}}'));
		$this->assertSame($expected, AIPS_Subject_Run::migrate_title($expected));
	}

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

	public function test_storage_upgrade_and_retry_snapshot() {
		$this->assertNotWPError(AIPS_DB_Manager::install_tables());
		$repo = new AIPS_Template_Repository();
		$id = $repo->create(array(
			'name' => 'Migration fixture', 'prompt_template' => 'Body {{topic}}',
			'title_prompt' => 'Write about {{ topic }}', 'subject_prompt' => 'Choose a PHP tool',
			'subject_policy' => array('enabled' => 0, 'attempts' => 4),
		));
		$this->assertGreaterThan(0, $id);
		$this->assertTrue(AIPS_Subject_Repository::migrate_prompts());
		$this->assertTrue(AIPS_Subject_Repository::migrate_prompts());
		$row = $repo->get_by_id($id);
		$this->assertSame('Write about {{subject}}', $row->title_prompt);
		$this->assertSame('Body {{topic}}', $row->prompt_template);
		$this->assertSame('Choose a PHP tool', $row->subject_prompt);
		$this->assertSame(0, AIPS_Subject_Run::policy($row->subject_policy)['enabled']);
		$this->assertSame('Write about {{ topic }}', get_option('aips_312_original_aips_templates_' . $id));
		$run = new AIPS_Subject_Run();
		$run->template_id = $id;
		$run->history_id = 42;
		$run->subject = 'PHPStan';
		$run->variables = array('audience' => 'Developers');
		$this->assertTrue(AIPS_Subject_Repository::save($run, 24));
		$this->assertSame($run->variables, AIPS_Subject_Repository::load(42)['variables']);
		$this->assertContains('PHPStan', AIPS_Subject_Repository::recent($id, 30));
	}

	public function test_local_similarity_and_limits() {
		$this->assertSame(1.0, AIPS_Subject_Run::similarity('Git Worktrees!', 'git worktrees'));
		$this->assertSame(0.0, AIPS_Subject_Run::similarity('Git Worktrees', 'Docker Compose'));
		$this->assertSame(10, AIPS_Subject_Run::clean(array('attempts' => 99))['attempts']);
		$this->assertTrue(AIPS_Subject_Run::circular('Choose {{subject}}', ''));
		$this->assertFalse(AIPS_Subject_Run::circular('', 'Write about {{subject}}'));
	}
}

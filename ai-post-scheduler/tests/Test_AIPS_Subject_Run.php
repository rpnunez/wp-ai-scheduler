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
}

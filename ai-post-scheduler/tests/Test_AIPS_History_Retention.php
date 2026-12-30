<?php
/**
 * Tests for opt-in history run retention (audit finding F-24).
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_History_Retention extends WP_UnitTestCase {

	/** @var int[] */
	private $ids = array();

	public function tearDown(): void {
		global $wpdb;
		foreach ($this->ids as $id) {
			$wpdb->delete($wpdb->prefix . 'aips_history', array('id' => $id), array('%d'));
		}
		$this->ids = array();
		delete_option('aips_history_retention_enabled');
		delete_option('aips_auto_prune_enabled');
		parent::tearDown();
	}

	private function insert_row(array $overrides = array()): int {
		global $wpdb;
		$wpdb->insert($wpdb->prefix . 'aips_history', array_merge(array(
			'uuid'            => wp_generate_uuid4(),
			'status'          => 'completed',
			'record_kind'     => 'generation',
			'creation_method' => 'manual',
			'template_id'     => 1,
			'created_at'      => time() - 400 * DAY_IN_SECONDS,
		), $overrides));
		$id          = (int) $wpdb->insert_id;
		$this->ids[] = $id;

		return $id;
	}

	private function exists(int $id): bool {
		global $wpdb;
		return (bool) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}aips_history WHERE id = %d", $id));
	}

	public function test_retention_is_off_by_default_with_one_year_window() {
		$config = AIPS_Config::get_instance();

		$this->assertFalse((bool) $config->get_option('aips_history_retention_enabled'));
		$this->assertSame(365, (int) $config->get_option('aips_history_retention_value'));
		$this->assertSame('days', (string) $config->get_option('aips_history_retention_unit'));
	}

	public function test_prune_removes_old_terminal_rows_without_a_post() {
		$old_done   = $this->insert_row();
		$old_failed = $this->insert_row(array('status' => 'failed'));

		$result = (new AIPS_DB_Prune_Service())->prune_history_rows(time() - 365 * DAY_IN_SECONDS);

		$this->assertGreaterThanOrEqual(2, $result['deleted']);
		$this->assertFalse($this->exists($old_done));
		$this->assertFalse($this->exists($old_failed));
	}

	public function test_prune_keeps_recent_in_flight_and_post_linked_rows() {
		$recent     = $this->insert_row(array('created_at' => time() - DAY_IN_SECONDS));
		$processing = $this->insert_row(array('status' => 'processing'));
		$post_id    = self::factory()->post->create();
		$linked     = $this->insert_row(array('post_id' => $post_id));
		$orphaned   = $this->insert_row(array('post_id' => 99999999));

		(new AIPS_DB_Prune_Service())->prune_history_rows(time() - 365 * DAY_IN_SECONDS);

		$this->assertTrue($this->exists($recent));
		$this->assertTrue($this->exists($processing));
		$this->assertTrue($this->exists($linked), 'A row whose post still exists is kept.');
		$this->assertFalse($this->exists($orphaned), 'A row whose post was deleted is eligible.');
	}

	public function test_automated_prune_only_runs_history_rows_task_when_enabled() {
		update_option('aips_auto_prune_enabled', 1);

		$off = (new AIPS_DB_Prune_Service())->run_automated_prune();
		$this->assertArrayNotHasKey('history_rows', $off);

		update_option('aips_history_retention_enabled', 1);
		$on = (new AIPS_DB_Prune_Service())->run_automated_prune();
		$this->assertArrayHasKey('history_rows', $on);
	}
}

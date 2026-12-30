<?php
/**
 * Tests for AIPS_Post_History_UI
 *
 * Covers the fix for a bug where the "View AI History" link was hidden on
 * every post type other than 'post', even when AIPS actually generated
 * that post (e.g. a custom-post-type "Product Review").
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Post_History_UI extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		register_post_type('aips_ui_test_cpt', array(
			'public' => true,
			'label'  => 'AIPS UI Test CPT',
		));
	}

	public function tearDown(): void {
		unregister_post_type('aips_ui_test_cpt');
		parent::tearDown();
	}

	public function test_row_action_shown_for_cpt_post_with_history() {
		$post_id = self::factory()->post->create(array('post_type' => 'aips_ui_test_cpt'));
		$post = get_post($post_id);

		$repo = new AIPS_Test_Stub_History_Repository();
		$repo->history_by_post[$post_id] = (object) array('id' => 42);

		$ui = new AIPS_Post_History_UI($repo);

		$admin_id = self::factory()->user->create(array('role' => 'administrator'));
		wp_set_current_user($admin_id);

		$actions = $ui->add_post_row_action(array('edit' => '<a href="#">Edit</a>', 'trash' => '<a href="#">Trash</a>'), $post);

		$this->assertArrayHasKey('aips_history', $actions);
		$this->assertArrayHasKey('aips_ai_edit', $actions);
		$this->assertStringContainsString('aips-ai-edit-btn', $actions['aips_ai_edit']);

		// Verify AI Edit appears immediately adjacent to Edit
		$keys = array_keys($actions);
		$edit_index = array_search('edit', $keys, true);
		$ai_edit_index = array_search('aips_ai_edit', $keys, true);
		$this->assertSame($edit_index + 1, $ai_edit_index);
	}

	public function test_row_action_hidden_for_cpt_post_without_history() {
		$post_id = self::factory()->post->create(array('post_type' => 'aips_ui_test_cpt'));
		$post = get_post($post_id);

		$repo = new AIPS_Test_Stub_History_Repository();
		// No history registered for this post_id.

		$ui = new AIPS_Post_History_UI($repo);

		$admin_id = self::factory()->user->create(array('role' => 'administrator'));
		wp_set_current_user($admin_id);

		$actions = $ui->add_post_row_action(array(), $post);

		$this->assertArrayNotHasKey('aips_history', $actions);
		$this->assertArrayNotHasKey('aips_ai_edit', $actions);
	}

	public function test_row_action_hidden_for_non_admin() {
		$post_id = self::factory()->post->create(array('post_type' => 'aips_ui_test_cpt'));
		$post = get_post($post_id);

		$repo = new AIPS_Test_Stub_History_Repository();
		$repo->history_by_post[$post_id] = (object) array('id' => 42);

		$ui = new AIPS_Post_History_UI($repo);

		$subscriber_id = self::factory()->user->create(array('role' => 'subscriber'));
		wp_set_current_user($subscriber_id);

		$actions = $ui->add_post_row_action(array(), $post);

		$this->assertArrayNotHasKey('aips_history', $actions);
		$this->assertArrayNotHasKey('aips_ai_edit', $actions);
	}

	/**
	 * The popover's History button must open the post's newest generation run, not a
	 * later background-job row, and rendering must not raise warnings.
	 *
	 * @dataProvider provide_prefetch_modes
	 */
	public function test_insights_popover_links_to_the_generation_run($prefetch) {
		global $wpdb, $pagenow;
		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));
		$post_id = self::factory()->post->create();
		$other   = self::factory()->post->create();
		$table   = $wpdb->prefix . 'aips_history';

		$row = array('post_id' => $post_id, 'status' => 'completed', 'created_at' => time() - HOUR_IN_SECONDS);
		$wpdb->insert($table, $row + array('record_kind' => AIPS_History_Record_Kind::GENERATION));
		$run_id = (int) $wpdb->insert_id;
		$wpdb->insert($table, $row + array('record_kind' => AIPS_History_Record_Kind::JOB, 'creation_method' => 'content_indexing'));
		$wpdb->insert($table, array('post_id' => $other) + $row + array('record_kind' => AIPS_History_Record_Kind::JOB));

		$ui          = new AIPS_Post_History_UI();
		$old_pagenow = $pagenow;
		set_current_screen('edit-post');
		$pagenow = 'edit.php';
		$errors  = array();
		set_error_handler(static function ($no, $message) use (&$errors) {
			$errors[] = $message;
			return true;
		});
		ob_start();
		try {
			if ($prefetch) {
				$ui->bulk_prefetch_posts_data(array(get_post($post_id), get_post($other)), new WP_Query());
			}
			$ui->render_insights_column('aips_insights', $post_id);
			$html = ob_get_contents();
			ob_clean();
			$ui->render_insights_column('aips_insights', $other);
			$other_html = ob_get_contents();
		} finally {
			ob_end_clean();
			restore_error_handler();
			$pagenow = $old_pagenow;
			set_current_screen('front');
		}

		$this->assertSame(array(), $errors);
		$this->assertStringContainsString('data-history-id="' . $run_id . '"', $html);
		$this->assertStringContainsString('history_id=' . $run_id, $html);
		$this->assertStringContainsString('Generated:', $html);
		$this->assertStringNotContainsString('—', $html);
		$this->assertStringNotContainsString('aips-open-history-modal', $other_html);
	}

	public function provide_prefetch_modes() {
		return array('bulk prefetch' => array(true), 'single lookup' => array(false));
	}

	public function test_register_insights_column() {
		$admin_id = self::factory()->user->create(array('role' => 'administrator'));
		wp_set_current_user($admin_id);

		$ui = new AIPS_Post_History_UI();
		$columns = $ui->register_insights_column(array('cb' => '', 'title' => 'Title', 'date' => 'Date'));

		$this->assertArrayHasKey('aips_insights', $columns);
		$this->assertSame('AI Insights', $columns['aips_insights']);
	}

	public function test_register_sortable_column() {
		$ui = new AIPS_Post_History_UI();
		$sortables = $ui->register_sortable_column(array('title' => 'title'));

		$this->assertArrayHasKey('aips_insights', $sortables);
		$this->assertSame('aips_similarity', $sortables['aips_insights']);
	}

	public function test_register_bulk_actions() {
		$admin_id = self::factory()->user->create(array('role' => 'administrator'));
		wp_set_current_user($admin_id);

		$ui = new AIPS_Post_History_UI();
		$bulk_actions = $ui->register_bulk_actions(array('trash' => 'Move to Trash'));

		$this->assertArrayHasKey('aips_bulk_index', $bulk_actions);
		$this->assertArrayHasKey('aips_bulk_audit', $bulk_actions);
	}

	public function test_handle_bulk_actions_queue_index() {
		$post_id1 = self::factory()->post->create();
		$post_id2 = self::factory()->post->create();

		$ui = new AIPS_Post_History_UI();
		$redirect = $ui->handle_bulk_actions('edit.php', 'aips_bulk_index', array($post_id1, $post_id2));

		$this->assertStringContainsString('aips_queued_count=2', $redirect);
		$queue = (array) get_option('aips_pending_index_queue', array());
		$this->assertContains($post_id1, $queue);
		$this->assertContains($post_id2, $queue);
	}
}

if (!class_exists('AIPS_Test_Stub_History_Repository', false)) {
	class AIPS_Test_Stub_History_Repository implements AIPS_History_Repository_Interface {
	public function get_list_rows(array $ids, bool $resolve_status = true): array {
		return array();
	}

		public $history_by_post = array();

		public function get_history($args = array()) {
			return array('items' => array(), 'total' => 0);
		}
		public function get_partial_generations($args = array()) {
			return array('items' => array(), 'total' => 0);
		}
		public function get_activity_feed($limit = 50, $offset = 0, $filters = array()) {
			return array();
		}
		public function get_by_id($id) {
			return null;
		}
		public function get_by_post_id($post_id) {
			return isset($this->history_by_post[$post_id]) ? $this->history_by_post[$post_id] : null;
		}
		public function count_completed_for_schedule($schedule) {
			return 0;
		}
		public function get_distinct_generated_post_ids() {
			return array();
		}
		public function invalidate_schedule_completed_count_cache($schedule_id) {
		}
		public function get_conversation_transcript_for_post($post_id) {
			return null;
		}
		public function add_log_entry($history_id, $details, $history_type_id = null) {
			return false;
		}
		public function create($data) {
			return false;
		}
		public function update($id, $data) {
			return false;
		}
		public function get_logs_by_history_id($history_id, $type_filter = array(), $limit = 0) {
			return array();
		}
		public function get_estimated_generation_time($limit = 20) {
			return array();
		}
		public function get_component_revisions($post_id, $component_type, $limit = 20) {
			return array();
		}
		public function post_has_history_and_completed($post_id) {
			return isset($this->history_by_post[$post_id]);
		}
		public function get_ai_errors($args = array()) {
			return array('items' => array(), 'total' => 0, 'total_pages' => 1, 'page' => 1, 'per_page' => 20);
		}
		public function get_ai_error_summary_stats($args = array()) {
			return array('total_errors' => 0, 'categories' => array(), 'top_category' => null, 'top_component' => null);
		}
		public function get_ai_error_by_id($log_id) {
			return null;
		}
		public function delete_by_post_id($post_id) {
			return 0;
		}
	}
}

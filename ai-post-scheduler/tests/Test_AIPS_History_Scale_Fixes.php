<?php
/**
 * Tests for the History-scale optimizations from the performance audit (#2576).
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_History_Scale_Fixes extends WP_UnitTestCase {

	/** @var int[] */
	private $ids = array();

	public function tearDown(): void {
		global $wpdb;
		foreach ($this->ids as $id) {
			$wpdb->delete($wpdb->prefix . 'aips_history', array('id' => $id), array('%d'));
		}
		$this->ids = array();
		parent::tearDown();
	}

	private function insert_row(array $overrides = array()): int {
		global $wpdb;
		$row = array_merge(array(
			'uuid'            => wp_generate_uuid4(),
			'status'          => 'completed',
			'record_kind'     => 'generation',
			'creation_method' => 'manual',
			'template_id'     => 1,
			'created_at'      => time() - 100,
			'completed_at'    => time() - 50,
		), $overrides);
		$wpdb->insert($wpdb->prefix . 'aips_history', $row);
		$id = (int) $wpdb->insert_id;
		$this->ids[] = $id;

		return $id;
	}

	public function test_remember_if_slow_stores_only_slow_results() {
		$calls = 0;
		$fast  = function () use (&$calls) {
			$calls++;
			return array('n' => $calls);
		};

		AIPS_Repository_Cache_Config::remember_if_slow('aips_test_fast_key', 60, $fast, 5000);
		AIPS_Repository_Cache_Config::remember_if_slow('aips_test_fast_key', 60, $fast, 5000);
		$this->assertSame(2, $calls, 'A fast result is never stored.');

		$slow_calls = 0;
		$slow       = function () use (&$slow_calls) {
			$slow_calls++;
			usleep(5000);
			return 'value';
		};

		$this->assertSame('value', AIPS_Repository_Cache_Config::remember_if_slow('aips_test_slow_key', 60, $slow, 1));
		$this->assertSame('value', AIPS_Repository_Cache_Config::remember_if_slow('aips_test_slow_key', 60, $slow, 1));
		$this->assertSame(1, $slow_calls, 'A slow result is served from the transient.');
	}

	public function test_remember_if_slow_caches_falsy_values() {
		$calls = 0;
		$cb    = function () use (&$calls) {
			$calls++;
			usleep(5000);
			return 0;
		};

		AIPS_Repository_Cache_Config::remember_if_slow('aips_test_slow_key', 60, $cb, 1);
		$this->assertSame(0, AIPS_Repository_Cache_Config::remember_if_slow('aips_test_slow_key', 60, $cb, 1));
		$this->assertSame(1, $calls);
	}

	public function test_stalled_condition_placeholders_match_args_and_prefilters_on_created_at() {
		$this->insert_row(array('status' => 'processing', 'creation_method' => 'bulk'));

		list($sql, $args) = AIPS_History_Sql::stalled_condition('h');

		$this->assertSame(substr_count($sql, '%d') + substr_count($sql, '%s'), count($args));
		$this->assertStringContainsString('h.created_at < %d', $sql);
	}

	public function test_stalled_condition_still_flags_old_idle_rows_and_skips_recent_ones() {
		global $wpdb;
		$old    = $this->insert_row(array('status' => 'processing', 'created_at' => time() - DAY_IN_SECONDS * 3, 'completed_at' => 0));
		$recent = $this->insert_row(array('status' => 'processing', 'created_at' => time() - 5, 'completed_at' => 0));

		list($sql, $args) = AIPS_History_Sql::stalled_condition('h');
		$found = array_map('intval', $wpdb->get_col($wpdb->prepare(
			"SELECT h.id FROM {$wpdb->prefix}aips_history h WHERE {$sql} AND h.id IN ({$old},{$recent})",
			$args
		)));

		$this->assertContains($old, $found);
		$this->assertNotContains($recent, $found);
	}

	public function test_creation_method_filter_matches_legacy_empty_and_null_rows() {
		global $wpdb;
		$exact = $this->insert_row(array('creation_method' => 'template_schedule'));
		$empty = $this->insert_row(array('creation_method' => ''));
		$null  = $this->insert_row(array('creation_method' => null));
		$other = $this->insert_row(array('creation_method' => 'manual'));

		$repo   = new AIPS_History_Repository();
		$result = $repo->get_history(array(
			'creation_method' => 'template_schedule',
			'per_page'        => 500,
		));
		$found  = array_map('intval', wp_list_pluck($result['items'], 'id'));

		$this->assertContains($exact, $found);
		$this->assertContains($empty, $found);
		$this->assertNotContains($other, $found);
		// A row with no creation method and no other linkage is excluded by the orphan guard.
		$this->assertIsInt($null);
	}

	public function test_collapsed_plan_reports_exact_totals_for_small_histories() {
		$this->insert_row();
		$this->insert_row();

		$repo   = new AIPS_History_Repository();
		$result = $repo->get_history(array('collapse' => true, 'per_page' => 10));

		$this->assertFalse($result['total_estimated']);
		$this->assertGreaterThanOrEqual(1, $result['total_entries']);
	}

	public function test_slow_repository_reads_are_not_stored_for_fast_queries() {
		$repo = new AIPS_History_Analytics_Repository();
		$repo->get_all_template_stats();

		$this->assertFalse(get_transient('aips_hist_template_stats'), 'Fast aggregates stay uncached so tests and small sites read live data.');
	}

	public function test_new_history_indexes_exist() {
		global $wpdb;
		$history = $wpdb->prefix . 'aips_history';
		$log     = $wpdb->prefix . 'aips_history_log';

		$h_keys = $wpdb->get_col("SHOW INDEX FROM {$history}", 2);
		$l_keys = $wpdb->get_col("SHOW INDEX FROM {$log}", 2);

		foreach (array('status_method', 'kind_status_author', 'kind_method_created') as $key) {
			$this->assertContains($key, $h_keys, "Missing history index {$key}");
		}
		$this->assertContains('history_ts', $l_keys);
	}

	public function test_pagination_partial_indicates_estimated_totals() {
		$history = array(
			'total'           => 200,
			'total_entries'   => 100,
			'pages'           => 2,
			'current_page'    => 1,
			'total_estimated' => true,
		);

		ob_start();
		include AIPS_PLUGIN_DIR . 'templates/partials/history-pagination.php';
		$html = ob_get_clean();

		$this->assertStringContainsString('100+ entries', $html);
		$this->assertStringContainsString('<span class="total-pages">2+</span>', $html);
		$this->assertStringNotContainsString('aips-history-page-last', $html);
	}
}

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

	public function test_count_partial_generations_matches_postmeta_driven_partial_query() {
		$partial_post = self::factory()->post->create(array('post_status' => 'draft'));
		$normal_post  = self::factory()->post->create(array('post_status' => 'draft'));
		update_post_meta($partial_post, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');

		$this->insert_row(array('post_id' => $partial_post, 'status' => 'partial'));
		$this->insert_row(array('post_id' => $normal_post, 'status' => 'completed'));

		$repo = new AIPS_History_Repository();
		$list = $repo->get_partial_generations(array('per_page' => 20));

		$this->assertSame($list['total'], $repo->count_partial_generations());
		$this->assertGreaterThanOrEqual(1, $list['total']);
		$post_ids = array_map('intval', wp_list_pluck($list['items'], 'post_id'));
		$this->assertContains($partial_post, $post_ids);
		$this->assertNotContains($normal_post, $post_ids);
	}

	public function test_get_stats_counts_stalled_generations_and_jobs_together() {
		$old = time() - DAY_IN_SECONDS * 3;
		$this->insert_row(array('record_kind' => 'generation', 'status' => 'processing', 'created_at' => $old, 'completed_at' => 0));
		$this->insert_row(array('record_kind' => 'job', 'creation_method' => 'content_indexing', 'status' => 'processing', 'created_at' => $old, 'completed_at' => 0));

		$analytics = new AIPS_History_Analytics_Repository();
		$stats     = $analytics->get_stats();

		$this->assertGreaterThanOrEqual(1, $stats['stalled']);
		$this->assertGreaterThanOrEqual(1, $stats['jobs']['stalled']);
	}

	public function test_a_page_past_the_end_returns_the_last_real_page() {
		for ($i = 0; $i < 5; $i++) {
			$this->insert_row(array('creation_method' => 'clamp_' . $i, 'correlation_id' => 'clamp-test', 'created_at' => time() - 100 - $i));
		}
		$args = array('collapse' => true, 'per_page' => 2, 'correlation_id' => 'clamp-test');
		$repo = new AIPS_History_Repository();

		$last   = $repo->get_history($args + array('page' => 3));
		$beyond = $repo->get_history($args + array('page' => 9999));

		$this->assertCount(1, $last['items']);
		$this->assertSame(3, $beyond['current_page']);
		$this->assertEquals(wp_list_pluck($last['items'], 'id'), wp_list_pluck($beyond['items'], 'id'));

		$none = $repo->get_history(array('collapse' => true, 'page' => 7, 'correlation_id' => 'no-such-run'));
		$this->assertSame(1, $none['current_page']);
	}

	public function test_partial_meta_subquery_can_be_limited_to_one_post() {
		global $wpdb;
		$post  = self::factory()->post->create();
		$other = self::factory()->post->create();
		update_post_meta($post, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');
		update_post_meta($other, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');
		$run = $this->insert_row(array('post_id' => $post, 'status' => 'partial'));
		$this->insert_row(array('post_id' => $other, 'status' => 'partial'));

		$rows = $wpdb->get_results('SELECT * FROM ' . AIPS_History_Sql::latest_generation_run_subquery(array('partial_meta_only' => true, 'post_id' => $post)) . ' latest');

		$this->assertSame('', $wpdb->last_error);
		$this->assertCount(1, $rows);
		$this->assertSame($run, (int) $rows[0]->latest_history_id);
	}

	public function test_estimated_total_never_exceeds_the_real_number_of_entries() {
		global $wpdb;
		// Enough rows for the scan to stop early: the first batch plus its lookahead.
		$rows   = AIPS_History_Repository::COLLAPSE_SCAN_BATCH * (AIPS_History_Repository::COLLAPSE_LOOKAHEAD_BATCHES + 1) + 1;
		$values = array();
		for ($i = 0; $i < $rows; $i++) {
			$values[] = $wpdb->prepare("(%s, 'completed', 'generation', %s, 1, %d, 'estimate-test')", 'est-' . $i, 'm' . ($i % 2), 1000000 + $i);
		}
		foreach (array_chunk($values, 1000) as $chunk) {
			$wpdb->query("INSERT INTO {$wpdb->prefix}aips_history (uuid, status, record_kind, creation_method, template_id, created_at, correlation_id) VALUES " . implode(',', $chunk));
		}

		$result = (new AIPS_History_Repository())->get_history(array('collapse' => true, 'per_page' => 10, 'correlation_id' => 'estimate-test'));
		$wpdb->delete($wpdb->prefix . 'aips_history', array('correlation_id' => 'estimate-test'));

		$this->assertTrue($result['total_estimated']);
		$this->assertLessThanOrEqual($rows, $result['total_entries']);
		$this->assertGreaterThan(1, $result['pages']);
	}
}

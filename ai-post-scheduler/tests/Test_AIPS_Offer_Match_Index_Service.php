<?php
/**
 * Tests for the incremental index of posts that contain affiliate offer URLs.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Offer_Match_Index_Service extends WP_UnitTestCase {

	const URL = 'https://shop.example/aff/one';

	/** @var object Repository that records the IDs of every checked post. */
	private $repository;

	public function setUp(): void {
		parent::setUp();
		delete_option(AIPS_Offer_Match_Index_Service::INDEX_OPTION);
		delete_option(AIPS_Offer_Posts_Repository::CHANGE_LOG_OPTION);
		AIPS_Config::get_instance()->flush_option_cache(); // It outlives the database rollback.

		$this->repository = new class extends AIPS_Offer_Posts_Repository {
			public $checked = array();
			public $calls   = 0;

			public function get_scan_batch(int $after_id, int $limit): array {
				return $this->record(parent::get_scan_batch($after_id, $limit));
			}

			public function get_posts_by_ids(array $ids): array {
				return $this->record(parent::get_posts_by_ids($ids));
			}

			private function record(array $rows): array {
				$this->calls++;
				$this->checked = array_merge($this->checked, array_map('intval', wp_list_pluck($rows, 'ID')));
				return $rows;
			}
		};
	}

	/** Matching IDs in ascending order; also resets the recorder. */
	private function ids(array $wanted = array(self::URL), ?array $all = null): array {
		$this->repository->checked = array();
		$this->repository->calls   = 0;

		$ids = (new AIPS_Offer_Match_Index_Service($this->repository))->get_post_ids($all ?? $wanted, $wanted);
		sort($ids);
		return $ids;
	}

	/** A backdated post, so its modified date is old too. */
	private function old_post(string $content, array $args = array()): int {
		return self::factory()->post->create($args + array('post_content' => $content, 'post_date' => '2020-01-01 00:00:00'));
	}

	/** Change a row the way a direct database edit does: no hooks. */
	private function edit_row(int $id, array $data): void {
		global $wpdb;
		$wpdb->update($wpdb->posts, $data, array('ID' => $id));
	}

	/** Move the stored scan time into the past. */
	private function age_index(int $seconds): void {
		$index                  = get_option(AIPS_Offer_Match_Index_Service::INDEX_OPTION);
		$index['full_scan_at'] -= $seconds;
		update_option(AIPS_Offer_Match_Index_Service::INDEX_OPTION, $index, false);
	}

	public function test_no_urls_means_no_scan() {
		$this->old_post('anything');
		$this->assertSame(array(), $this->ids(array('')));
		$this->assertSame(0, $this->repository->calls);
	}

	public function test_nothing_is_checked_while_no_post_changes() {
		$id = $this->old_post('x ' . self::URL);

		$this->assertSame(array($id), $this->ids());
		$this->assertContains($id, $this->repository->checked);

		$this->assertSame(array($id), $this->ids());
		$this->assertSame(0, $this->repository->calls);
	}

	public function test_an_edit_checks_only_the_edited_post() {
		$kept    = $this->old_post(self::URL);
		$removed = $this->old_post(self::URL);
		$added   = $this->old_post('no link');
		$this->assertSame(array($kept, $removed), $this->ids());

		wp_update_post(array('ID' => $removed, 'post_content' => 'link removed'));
		wp_update_post(array('ID' => $added, 'post_content' => 'now ' . self::URL));

		$this->assertSame(array($kept, $added), $this->ids());
		$this->assertSame(array($removed, $added), $this->repository->checked);
	}

	public function test_a_new_backdated_post_is_found() {
		$this->old_post('no link');
		$this->assertSame(array(), $this->ids());

		$new = $this->old_post(self::URL);

		$this->assertSame(array($new), $this->ids());
		$this->assertSame(array($new), $this->repository->checked);
	}

	public function test_an_edit_that_keeps_the_old_modified_date_is_found() {
		$this->old_post('no link');
		$id = $this->old_post('no link');
		$this->ids();

		$keep_date = static function ($data) {
			$data['post_modified']     = '2020-01-01 00:00:00';
			$data['post_modified_gmt'] = '2020-01-01 00:00:00';
			return $data;
		};
		add_filter('wp_insert_post_data', $keep_date);
		wp_update_post(array('ID' => $id, 'post_content' => self::URL));
		remove_filter('wp_insert_post_data', $keep_date);

		$this->assertSame(array($id), $this->ids());
		$this->assertSame(array($id), $this->repository->checked);
	}

	public function test_an_import_that_suspends_cache_cleaning_is_found() {
		$this->ids();

		wp_suspend_cache_invalidation(true);
		$id = $this->old_post(self::URL);
		wp_suspend_cache_invalidation(false);

		$this->assertSame(array($id), $this->ids());
	}

	public function test_a_deleted_post_is_removed() {
		$id = $this->old_post(self::URL);
		$this->ids();
		wp_delete_post($id, true);
		$this->assertSame(array(), $this->ids());
		$this->assertSame(1, $this->repository->calls);
	}

	public function test_changes_to_pages_and_revisions_are_not_recorded() {
		$this->ids();
		$repository = new AIPS_Offer_Posts_Repository();
		$log        = $repository->get_change_log();

		self::factory()->post->create(array('post_type' => 'page'));
		clean_post_cache(self::factory()->post->create(array('post_type' => 'page')));

		$this->assertSame($log, $repository->get_change_log());
	}

	public function test_nothing_is_recorded_before_the_first_scan() {
		$this->old_post('x');
		$this->assertSame('', (new AIPS_Offer_Posts_Repository())->get_change_log());
	}

	public function test_too_many_changes_lead_to_one_full_scan() {
		$other = $this->old_post('no link');
		$this->ids();

		$repository = new AIPS_Offer_Posts_Repository();
		$id         = $this->old_post(self::URL);
		for ($i = 0; $i <= AIPS_Offer_Posts_Repository::MAX_CHANGE_LOG_BYTES / 19; $i++) {
			$repository->record_change((int) str_repeat('9', 18));
		}
		$this->assertLessThan(AIPS_Offer_Posts_Repository::MAX_CHANGE_LOG_BYTES, strlen($repository->get_change_log()));

		$this->assertSame(array($id), $this->ids());
		$this->assertContains($other, $this->repository->checked);
		$this->assertSame(array($id), $this->ids());
		$this->assertSame(0, $this->repository->calls);
	}

	public function test_an_older_index_saved_late_still_sees_every_change() {
		$first = $this->old_post('no link');
		$this->ids();
		$older = get_option(AIPS_Offer_Match_Index_Service::INDEX_OPTION);

		wp_update_post(array('ID' => $first, 'post_content' => self::URL));
		$this->assertSame(array($first), $this->ids());

		// A slower request that started before the edit stores its result last.
		update_option(AIPS_Offer_Match_Index_Service::INDEX_OPTION, $older, false);
		$this->assertSame(array($first), $this->ids());
	}

	public function test_direct_database_edits_are_found_by_the_periodic_full_scan() {
		$id = $this->old_post('no link');
		$this->ids();
		$this->edit_row($id, array('post_content' => self::URL));

		$this->age_index(AIPS_Offer_Match_Index_Service::FULL_SCAN_INTERVAL - 60);
		$this->assertSame(array(), $this->ids());

		$this->age_index(120);
		$this->assertSame(array($id), $this->ids());
	}

	public function test_incremental_scans_do_not_postpone_the_full_scan() {
		$id = $this->old_post('no link');
		$this->ids();
		$this->edit_row($id, array('post_content' => self::URL));

		$this->age_index(AIPS_Offer_Match_Index_Service::FULL_SCAN_INTERVAL - 60);
		$this->old_post('another');
		$this->assertSame(array(), $this->ids());

		$this->age_index(120);
		$this->assertSame(array($id), $this->ids());
	}

	public function test_a_new_or_changed_offer_url_forces_a_full_scan_and_a_removed_one_does_not() {
		$other_url = 'https://other.example/two';
		$one       = $this->old_post(self::URL);
		$two       = $this->old_post($other_url);

		$this->assertSame(array($one), $this->ids(array(self::URL)));
		$this->assertSame(array($one, $two), $this->ids(array(self::URL, $other_url)), 'Offer added.');

		$this->assertSame(array($two), $this->ids(array($other_url)), 'Offer removed.');
		$this->assertSame(0, $this->repository->calls);
	}

	public function test_one_offer_can_be_selected_without_another_scan() {
		$other_url = 'https://other.example/two';
		$all       = array(self::URL, $other_url);
		$one       = $this->old_post(self::URL);
		$two       = $this->old_post($other_url);
		$both      = $this->old_post(self::URL . ' ' . $other_url);

		$this->assertSame(array($one, $two, $both), $this->ids($all, $all));
		$this->assertSame(array($two, $both), $this->ids(array($other_url), $all));
		$this->assertSame(0, $this->repository->calls);
	}

	public function test_urls_that_overlap_are_all_matched() {
		$short  = 'https://x.example/a';
		$long   = 'https://x.example/ab?to=https://y.example/z';
		$nested = 'https://y.example/z';
		$all    = array($short, $long, $nested);
		$id     = $this->old_post(strtoupper($long));

		foreach ($all as $url) {
			$this->assertSame(array($id), $this->ids(array($url), $all), $url);
		}
	}

	public function test_hundreds_of_offers_do_not_exceed_the_regex_size_limit() {
		$urls = array();
		for ($i = 0; $i < 600; $i++) {
			$urls[] = 'https://partner.example/track/' . $i . '/campaign-spring-sale/' . md5((string) $i) . md5('x' . $i);
		}
		$first = $this->old_post('x ' . $urls[0]);
		$last  = $this->old_post('x ' . strtoupper($urls[599]));
		$this->old_post('https://partner.example/track/none');

		$this->assertSame(array($first, $last), $this->ids($urls));
		$this->assertSame(array($last), $this->ids(array($urls[599]), $urls));
	}

	public function test_a_scan_longer_than_one_batch_checks_every_post() {
		$ids = array();
		for ($i = 0; $i < AIPS_Offer_Match_Index_Service::BATCH_SIZE + 1; $i++) {
			$ids[] = $this->old_post(self::URL);
		}
		$this->assertSame($ids, $this->ids());
		$this->assertSame(2, $this->repository->calls);
	}

	public function test_a_failed_scan_is_not_stored() {
		global $wpdb;
		$id    = $this->old_post(self::URL);
		$break = static function ($sql) {
			return false !== strpos($sql, 'p.post_content FROM') ? 'SELECT broken FROM no_such_table' : $sql;
		};

		$suppress = $wpdb->suppress_errors(true);
		add_filter('query', $break);
		$this->assertSame(array(), $this->ids());
		remove_filter('query', $break);
		$wpdb->suppress_errors($suppress);

		$this->assertFalse(get_option(AIPS_Offer_Match_Index_Service::INDEX_OPTION));
		$this->assertSame(array($id), $this->ids());
	}

	public function test_a_post_saved_during_a_scan_is_checked_next_time() {
		$first = $this->old_post('no link');
		$saved = false;
		for ($i = 0; $i < AIPS_Offer_Match_Index_Service::BATCH_SIZE - 1; $i++) {
			$last = $this->old_post('no link');
		}
		// The second batch starts after the last post of the first one.
		$save_on_second_batch = static function ($sql) use (&$saved, $first, $last) {
			if (!$saved && false !== strpos($sql, 'p.ID > ' . $last . ' ')) {
				$saved = true;
				wp_update_post(array('ID' => $first, 'post_content' => self::URL));
			}
			return $sql;
		};

		add_filter('query', $save_on_second_batch);
		$this->assertSame(array(), $this->ids());
		remove_filter('query', $save_on_second_batch);

		$this->assertTrue($saved);
		$this->assertSame(array($first), $this->ids());
	}

	public function test_a_full_change_log_stops_growing_until_the_next_scan() {
		$this->ids();
		$repository = new AIPS_Offer_Posts_Repository();
		for ($i = 0; $i <= AIPS_Offer_Posts_Repository::MAX_CHANGE_LOG_BYTES / 19 + 1; $i++) {
			$repository->record_change((int) str_repeat('9', 18));
		}
		$full = $repository->get_change_log();

		$repository->record_change(5);
		$this->assertSame($full, $repository->get_change_log());

		$this->ids();
		$repository->record_change(5);
		$this->assertStringEndsWith(':5,', $repository->get_change_log());
	}

	public function test_edits_made_while_the_plugin_was_inactive_are_found() {
		$id = $this->old_post('no link');
		$this->ids();

		AI_Post_Scheduler::get_instance()->deactivate();
		$this->edit_row($id, array('post_content' => self::URL)); // No plugin hook runs.

		$this->assertSame(array($id), $this->ids());
	}

	public function test_a_regex_failure_falls_back_to_a_plain_search() {
		$method = new ReflectionMethod(AIPS_Offer_Match_Index_Service::class, 'find_urls');
		$method->setAccessible(true);
		$broken = array(array('pattern' => '/(/', 'urls' => array(self::URL, 'https://other.example/two')));

		$this->assertSame(array(self::URL), $method->invoke(null, 'x ' . strtoupper(self::URL), $broken, array()));
	}
}

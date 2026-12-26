<?php
/**
 * Tests for the cache-system improvements from the performance audit (#2576):
 * the 'auto' driver, global slow-result epoch, shared object-cache generations,
 * group deletion, expired-row pruning and the History has_context condition.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Cache_Improvements extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		AIPS_Cache_Factory::reset();
		AIPS_Repository_Cache_Config::reset_driver_name_cache();
		wp_cache_flush();
	}

	public function tearDown(): void {
		delete_option('aips_cache_driver');
		delete_option('aips_history_has_context');
		delete_option(AIPS_Repository_Cache_Config::SLOW_EPOCH_OPTION);
		AIPS_Cache_Factory::reset();
		AIPS_Repository_Cache_Config::reset_driver_name_cache();
		parent::tearDown();
	}

	public function test_auto_resolves_to_array_without_a_persistent_object_cache() {
		if (wp_using_ext_object_cache()) {
			$this->markTestSkipped('A persistent object cache is installed.');
		}

		$this->assertSame('array', AIPS_Cache_Factory::resolve_driver_name('auto'));
		$this->assertSame('array', AIPS_Cache_Factory::resolve_driver_name(''));
		$this->assertInstanceOf('AIPS_Cache_Array_Driver', AIPS_Cache_Factory::make_driver('auto'));
	}

	public function test_explicit_driver_names_are_not_rewritten_by_auto() {
		$this->assertSame('db', AIPS_Cache_Factory::resolve_driver_name('db'));
		$this->assertSame('wp_object_cache', AIPS_Cache_Factory::resolve_driver_name('wp_object_cache'));
		$this->assertSame('array', AIPS_Cache_Factory::resolve_driver_name('array'));
	}

	public function test_auto_choice_is_not_migrated_with_an_unsupported_driver_notice() {
		update_option('aips_cache_driver', 'auto');
		AIPS_Cache_Factory::make_driver();

		$this->assertSame('auto', get_option('aips_cache_driver'));
	}

	public function test_default_driver_setting_is_auto() {
		$this->assertSame('auto', AIPS_Config::get_instance()->get_option('aips_cache_driver'));
	}

	public function test_bumping_the_epoch_retires_slow_results() {
		$calls = 0;
		$slow  = function () use (&$calls) {
			$calls++;
			usleep(3000);
			return 'v' . $calls;
		};

		$this->assertSame('v1', AIPS_Repository_Cache_Config::remember_if_slow('aips_epoch_test', 60, $slow, 1));
		$this->assertSame('v1', AIPS_Repository_Cache_Config::remember_if_slow('aips_epoch_test', 60, $slow, 1));

		update_option(AIPS_Repository_Cache_Config::SLOW_EPOCH_OPTION, (string) microtime(true));

		$this->assertSame('v2', AIPS_Repository_Cache_Config::remember_if_slow('aips_epoch_test', 60, $slow, 1));
	}

	public function test_epoch_bumps_are_throttled_to_one_write_per_second() {
		AIPS_Repository_Cache_Config::bump_slow_epoch();
		$first = get_option(AIPS_Repository_Cache_Config::SLOW_EPOCH_OPTION);
		AIPS_Repository_Cache_Config::bump_slow_epoch();

		$this->assertSame($first, get_option(AIPS_Repository_Cache_Config::SLOW_EPOCH_OPTION));
	}

	public function test_object_cache_instances_share_a_flush_generation() {
		$a = new AIPS_Cache_Wp_Object_Cache_Driver('aips_shared');
		$b = new AIPS_Cache_Wp_Object_Cache_Driver('aips_shared');

		$a->set('k', 'one', 0, 'g');
		$b->set('k2', 'two', 0, 'g');
		$this->assertSame('one', $b->get('k', 'g'));

		$a->flush();

		$this->assertNull($b->get('k', 'g'), 'A flush through one instance is visible to its sibling.');
		$this->assertNull($b->get('k2', 'g'));
	}

	public function test_object_cache_delete_group_only_clears_that_group() {
		$driver = new AIPS_Cache_Wp_Object_Cache_Driver('aips_groups');
		$driver->set('a', 1, 0, 'alpha');
		$driver->set('b', 2, 0, 'beta');
		$driver->set('d', 3, 0, 'default');

		$this->assertTrue($driver->delete_group('alpha'));

		$this->assertNull($driver->get('a', 'alpha'));
		$this->assertSame(2, $driver->get('b', 'beta'));
		$this->assertSame(3, $driver->get('d', 'default'));

		$this->assertTrue($driver->delete_group(''));
		$this->assertNull($driver->get('d', 'default'));
		$this->assertSame(2, $driver->get('b', 'beta'));
	}

	public function test_object_cache_sibling_instances_observe_delete_group_without_stale_reads() {
		$writer = new AIPS_Cache_Wp_Object_Cache_Driver('aips_persist');
		$reader = new AIPS_Cache_Wp_Object_Cache_Driver('aips_persist');

		$writer->set('row_1', 'old', 0, 'repos');
		$this->assertSame('old', $reader->get('row_1', 'repos'));

		$writer->delete_group('repos');
		$this->assertNull($reader->get('row_1', 'repos'), 'Sibling instance must not serve stale group entries after delete_group().');

		$writer->set('row_1', 'fresh', 0, 'repos');
		$this->assertSame('fresh', $reader->get('row_1', 'repos'));
	}

	public function test_same_second_read_write_read_bypasses_throttle_and_invalidates_slow_result() {
		// Prime an initial bump so the 1-second throttle window is active.
		AIPS_Repository_Cache_Config::bump_slow_epoch();

		$calls = 0;
		$slow  = function () use (&$calls) {
			$calls++;
			usleep(3000);
			return 'val_' . $calls;
		};

		$this->assertSame('val_1', AIPS_Repository_Cache_Config::remember_if_slow('aips_rwr_test', 60, $slow, 1));
		$this->assertSame('val_1', AIPS_Repository_Cache_Config::remember_if_slow('aips_rwr_test', 60, $slow, 1));

		// A mutation immediately after reading must retire the cached slow value even within 1 second.
		AIPS_Repository_Cache_Config::bump_slow_epoch();
		$this->assertSame('val_2', AIPS_Repository_Cache_Config::remember_if_slow('aips_rwr_test', 60, $slow, 1));
	}

	public function test_prune_expired_cache_removes_only_expired_rows() {
		$driver = new AIPS_Cache_Db_Driver('prune_test');
		$driver->set('fresh', 'x', 3600, 'prune');
		$driver->set('forever', 'y', 0, 'prune');
		$driver->set('stale', 'z', 1, 'prune');

		global $wpdb;
		$wpdb->update($wpdb->prefix . 'aips_cache', array('expires_at' => time() - 10), array('cache_key' => 'prune_test:stale'));

		$result = (new AIPS_DB_Prune_Service())->prune_expired_cache();

		$this->assertGreaterThanOrEqual(1, $result['deleted']);
		$this->assertSame('x', $driver->get('fresh', 'prune'));
		$this->assertSame('y', $driver->get('forever', 'prune'));
		$this->assertNull($driver->get('stale', 'prune'));
	}

	public function test_automated_prune_includes_the_expired_cache_task() {
		update_option('aips_auto_prune_enabled', 1);
		$result = (new AIPS_DB_Prune_Service())->run_automated_prune();
		delete_option('aips_auto_prune_enabled');

		$this->assertArrayHasKey('expired_cache', $result);
	}

	public function test_has_context_condition_uses_the_column_only_when_the_migration_ran() {
		update_option('aips_history_has_context', '0');
		$this->assertStringContainsString('IS NULL', AIPS_History_Sql::has_context_condition('h'));

		update_option('aips_history_has_context', '1');
		$this->assertSame('h.has_context = 1', AIPS_History_Sql::has_context_condition('h'));
		$this->assertSame('has_context = 1', AIPS_History_Sql::has_context_condition());
	}

	public function test_has_context_fallback_matches_the_original_orphan_guard() {
		update_option('aips_history_has_context', '0');

		$this->assertSame(
			'NOT (h.creation_method IS NULL AND h.template_id IS NULL AND h.topic_id IS NULL AND h.post_id IS NULL AND h.author_id IS NULL)',
			AIPS_History_Sql::has_context_condition('h')
		);
	}

	public function test_throttled_epoch_bump_is_written_on_shutdown() {
		AIPS_Repository_Cache_Config::flush_pending_epoch_bump();
		AIPS_Repository_Cache_Config::bump_slow_epoch();
		$first = get_option(AIPS_Repository_Cache_Config::SLOW_EPOCH_OPTION);
		AIPS_Repository_Cache_Config::bump_slow_epoch();
		$this->assertNotFalse(has_action('shutdown', array('AIPS_Repository_Cache_Config', 'flush_pending_epoch_bump')));

		AIPS_Repository_Cache_Config::flush_pending_epoch_bump();
		$second = get_option(AIPS_Repository_Cache_Config::SLOW_EPOCH_OPTION);
		$this->assertNotSame($first, $second, 'The last write of a burst must retire slow results.');

		AIPS_Repository_Cache_Config::flush_pending_epoch_bump();
		$this->assertSame($second, get_option(AIPS_Repository_Cache_Config::SLOW_EPOCH_OPTION), 'Nothing pending, nothing written.');
	}

	public function test_generations_returned_as_strings_are_honoured() {
		$driver = new AIPS_Cache_Wp_Object_Cache_Driver('aips_strings');
		$driver->set('k', 'old', 0, 'g');
		$driver->delete_group('g');

		// Redis drop-ins may return a stored integer as a string in the next request.
		wp_cache_set('aips_strings:g', '1', 'aips__flush_meta');
		AIPS_Cache_Wp_Object_Cache_Driver::reset_generation_cache();
		$next = new AIPS_Cache_Wp_Object_Cache_Driver('aips_strings');
		$this->assertNull($next->get('k', 'g'), 'A deleted group must stay deleted.');

		$next->set('k', 'new', 0, 'g');
		$next->flush();
		wp_cache_set('aips_strings', '1', 'aips__flush_meta');
		AIPS_Cache_Wp_Object_Cache_Driver::reset_generation_cache();
		$this->assertNull((new AIPS_Cache_Wp_Object_Cache_Driver('aips_strings'))->get('k', 'g'), 'A flush must persist.');
	}

	public function test_relationship_and_link_index_writes_retire_slow_results() {
		$relationships = new AIPS_Relationships_Repository();
		$link_index    = new AIPS_Link_Index_Repository();
		$writes        = array(
			'relationship upsert'     => function () use ($relationships) { $relationships->upsert('post', 901, 'post', 902, 0.9); },
			'relationship sync'       => function () use ($relationships) { $relationships->sync_for_source('post', 901, array(array('target_type' => 'post', 'target_id' => 903, 'similarity' => 0.8))); },
			'relationship delete'     => function () use ($relationships) { $relationships->delete_for_object('post', 901); },
			'relationship clear'      => function () use ($relationships) { $relationships->clear_all('related_post'); },
			'link index sync'         => function () use ($link_index) { $link_index->sync_for_source(901, array()); },
			'link index clear target' => function () use ($link_index) { $link_index->clear_target(901); },
			'link index delete all'   => function () use ($link_index) { $link_index->delete_all(); },
		);

		foreach ($writes as $name => $write) {
			// Reading a slow result lifts the one-second throttle for the next bump.
			AIPS_Repository_Cache_Config::remember_if_slow('aips_write_test', 60, function () { usleep(3000); return 1; }, 1);
			$before = get_option(AIPS_Repository_Cache_Config::SLOW_EPOCH_OPTION);
			$write();
			$this->assertNotSame($before, get_option(AIPS_Repository_Cache_Config::SLOW_EPOCH_OPTION), $name);
		}
	}

	public function test_posts_version_changes_with_posts_but_not_with_revisions() {
		$id     = self::factory()->post->create();
		$before = AIPS_Repository_Cache_Config::posts_version();

		AIPS_Repository_Cache_Config::on_clean_post_cache(1, new WP_Post((object) array('ID' => 1, 'post_type' => 'revision', 'post_status' => 'inherit')));
		$this->assertSame($before, AIPS_Repository_Cache_Config::posts_version());

		wp_update_post(array('ID' => $id, 'post_content' => 'changed'));
		$updated = AIPS_Repository_Cache_Config::posts_version();
		$this->assertNotSame($before, $updated);

		wp_delete_post($id, true);
		$this->assertNotSame($updated, AIPS_Repository_Cache_Config::posts_version());
	}

	public function test_slow_result_key_does_not_change_with_the_epoch() {
		update_option('aips_cache_driver', 'array');
		AIPS_Repository_Cache_Config::reset_driver_name_cache();
		$keys = array();
		add_action('set_transient', static function ($key) use (&$keys) {
			if (0 === strpos($key, 'aips_rc_')) {
				$keys[] = $key;
			}
		});
		$read = static function ($value) {
			$repository = new class {
				use AIPS_Cacheable_Repository;
				protected function repository_cache_group(): string { return 'aips_slow_key_test'; }
				protected function repository_cache_policies(): array { return array('slow' => array('tier' => 'medium', 'ttl' => 60)); }
				public function read($value) {
					return $this->cache_read('slow', array(1), static function () use ($value) { usleep(160000); return $value; });
				}
			};
			return $repository->read($value);
		};

		$this->assertSame('first', $read('first'));
		AIPS_Repository_Cache_Config::bump_slow_epoch();
		AIPS_Cache_Factory::reset(); // As in a new request.
		$this->assertSame('second', $read('second'));
		$this->assertCount(2, $keys);
		$this->assertCount(1, array_unique($keys));
	}

	public function test_slow_result_of_a_failed_query_is_not_stored() {
		global $wpdb;
		$sql  = 'SELECT COUNT(*) FROM aips_missing_table';
		$read = static function () use (&$sql, $wpdb) {
			return AIPS_Repository_Cache_Config::remember_if_slow('aips_test_failed_query', 60, static function () use (&$sql, $wpdb) {
				$value = (int) $wpdb->get_var($sql);
				$wpdb->get_var('SELECT 1'); // A later success must not hide the failure.
				return $value;
			}, 0);
		};

		$suppress = $wpdb->suppress_errors(true);
		$failed   = $read();
		$wpdb->suppress_errors($suppress);
		$sql = 'SELECT 7';

		$this->assertSame(0, $failed);
		$this->assertSame(7, $read(), 'The failed result must not be reused.');
		$sql = 'SELECT 8';
		$this->assertSame(7, $read(), 'A successful result is stored.');
	}

	public function test_failed_cache_purge_is_reported_as_an_error() {
		global $wpdb;
		$break = static function ($sql) {
			return 0 === strpos($sql, "DELETE FROM `{$GLOBALS['wpdb']->prefix}aips_cache`") ? 'DELETE FROM aips_missing_table' : $sql;
		};
		add_filter('query', $break);
		$suppress = $wpdb->suppress_errors(true);
		$result   = (new AIPS_DB_Prune_Service())->prune_expired_cache();
		$wpdb->suppress_errors($suppress);
		remove_filter('query', $break);

		$this->assertSame(0, $result['deleted']);
		$this->assertNotEmpty($result['error']);
	}
}

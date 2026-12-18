<?php
/**
 * Tests for AIPS_Campaigns_Repository.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Campaigns_Repository extends WP_UnitTestCase {

	/**
	 * @var object
	 */
	private $original_wpdb;

	/**
	 * @var AIPS_Test_Campaigns_Repository_WPDB_Stub
	 */
	private $wpdb_stub;

	/**
	 * @var PHPUnit\Framework\MockObject\MockObject
	 */
	private $template_repository;

	/**
	 * @var PHPUnit\Framework\MockObject\MockObject
	 */
	private $schedule_repository;

	public function setUp(): void {
		parent::setUp();

		$this->reset_singleton(AIPS_Campaigns_Repository::class);
		$this->reset_singleton(AIPS_Template_Repository::class);
		$this->reset_singleton(AIPS_Schedule_Repository::class);
		$this->reset_singleton(AIPS_History_Repository::class);

		global $wpdb;
		$this->original_wpdb = $wpdb;
		$this->wpdb_stub = new AIPS_Test_Campaigns_Repository_WPDB_Stub();
		$wpdb = $this->wpdb_stub;

		$this->template_repository = $this->getMockBuilder('AIPS_Template_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('create', 'delete', 'get_by_id'))
			->getMock();
		$this->schedule_repository = $this->getMockBuilder('AIPS_Schedule_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('delete', 'set_active'))
			->getMock();

		$this->template_repository->method('create')->willReturn(201);
		$this->template_repository->method('delete')->willReturn(true);
		$this->template_repository->method('get_by_id')->willReturn(null);
		$this->schedule_repository->method('delete')->willReturn(true);
		$this->schedule_repository->method('set_active')->willReturn(true);

		$this->define_test_dependency_classes();
	}

	public function tearDown(): void {
		global $wpdb;
		$wpdb = $this->original_wpdb;

		$this->reset_singleton(AIPS_Campaigns_Repository::class);
		$this->reset_singleton(AIPS_Template_Repository::class);
		$this->reset_singleton(AIPS_Schedule_Repository::class);
		$this->reset_singleton(AIPS_History_Repository::class);

		parent::tearDown();
	}

	public function test_get_campaigns_applies_archived_and_id_filters_and_uses_generated_posts_for_delete_guard() {
		$this->wpdb_stub->results_to_return = array(
			(object) array(
				'id' => 42,
				'generated_posts_count' => '0',
				'total_history_count' => '2',
				'linked_template_count' => '1',
				'linked_schedule_count' => '1',
				'active_schedule_count' => '1',
			),
		);

		$repository = $this->new_repository();
		$campaigns = $repository->get_campaigns(true, 42);

		$this->assertCount(1, $campaigns);
		$this->assertSame(2, $campaigns[0]->total_history_count);
		$this->assertTrue($campaigns[0]->can_delete);
		$this->assertStringContainsString('WHERE c.is_archived = 1 AND c.id = 42', $this->wpdb_stub->last_get_results_query);
	}

	public function test_get_campaign_by_id_uses_filtered_campaign_query() {
		$this->wpdb_stub->results_to_return = array(
			(object) array(
				'id' => 24,
				'generated_posts_count' => '1',
				'total_history_count' => '1',
				'linked_template_count' => '2',
				'linked_schedule_count' => '3',
				'active_schedule_count' => '1',
			),
		);

		$repository = $this->new_repository();
		$campaign = $repository->get_campaign_by_id(24);

		$this->assertSame(24, (int) $campaign->id);
		$this->assertStringContainsString('WHERE c.id = 24', $this->wpdb_stub->last_get_results_query);
		$this->assertStringNotContainsString('ORDER BY c.is_archived ASC, c.created_at DESC', $this->wpdb_stub->last_get_results_query);
	}

	public function test_can_delete_campaign_checks_only_generated_posts() {
		$this->wpdb_stub->var_to_return = '3';

		$repository = $this->new_repository();

		$this->assertFalse($repository->can_delete_campaign(55));
		$this->assertStringContainsString('WHERE campaign_id = 55', $this->wpdb_stub->last_get_var_query);
		$this->assertStringContainsString("status IN ('completed', 'partial')", $this->wpdb_stub->last_get_var_query);
		$this->assertStringContainsString('post_id IS NOT NULL', $this->wpdb_stub->last_get_var_query);
	}

	public function test_create_campaign_bundle_returns_wp_error_when_campaign_insert_fails() {
		$this->wpdb_stub->insert_return_values[] = false;

		$repository = $this->new_repository();
		$result = $repository->create_campaign_bundle($this->get_campaign_payload());

		$this->assertInstanceOf('WP_Error', $result);
		$this->assertSame('campaign_create_failed', $result->get_error_code());
		$this->assertContains('START TRANSACTION', $this->wpdb_stub->queries);
		$this->assertContains('ROLLBACK', $this->wpdb_stub->queries);
		$this->assertNotContains('COMMIT', $this->wpdb_stub->queries);
	}

	public function test_create_campaign_bundle_with_missing_existing_template_rolls_back_without_copying() {
		$this->template_repository->expects($this->never())->method('create');

		$payload                  = $this->get_campaign_payload();
		$payload['template_mode'] = 'existing';
		$payload['template_id']   = 404;

		$repository = $this->new_repository();
		$result     = $repository->create_campaign_bundle($payload);

		$this->assertInstanceOf('WP_Error', $result);
		$this->assertSame('campaign_template_not_found', $result->get_error_code());
		$this->assertContains('ROLLBACK', $this->wpdb_stub->queries);
		$this->assertNotContains('COMMIT', $this->wpdb_stub->queries);
	}

	public function test_delete_campaign_returns_delete_blocked_wp_error_when_history_exists() {
		$this->wpdb_stub->var_to_return = '2';

		$repository = $this->new_repository();
		$result = $repository->delete_campaign(55);

		$this->assertInstanceOf('WP_Error', $result);
		$this->assertSame('delete_blocked', $result->get_error_code());
	}

	public function test_delete_campaign_returns_specific_error_when_schedule_delete_fails() {
		$schedule_repository = $this->getMockBuilder('AIPS_Schedule_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('delete'))
			->getMock();
		$schedule_repository->method('delete')->willReturn(false);

		$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
			->setConstructorArgs(array($this->template_repository, $schedule_repository))
			->onlyMethods(array('can_delete_campaign', 'get_schedules_by_campaign', 'get_templates_by_campaign'))
			->getMock();

		$repository->method('can_delete_campaign')->willReturn(true);
		$repository->method('get_schedules_by_campaign')->willReturn(array((object) array('id' => 9)));
		$repository->method('get_templates_by_campaign')->willReturn(array());

		$result = $repository->delete_campaign(88);

		$this->assertInstanceOf('WP_Error', $result);
		$this->assertSame('campaign_schedule_delete_failed', $result->get_error_code());
		$this->assertContains('ROLLBACK', $this->wpdb_stub->queries);
	}

	public function test_update_campaign_returns_true_when_no_fields_change() {
		$repository = $this->new_repository();

		$this->assertTrue($repository->update_campaign(13, array()));
		$this->assertNull($this->wpdb_stub->last_update_call);
	}

	public function test_create_campaign_persists_silo_fields() {
		$repository = $this->new_repository();
		$this->wpdb_stub->insert_id = 99;

		$id = $repository->create_campaign(array(
			'name'                   => 'Silo Campaign',
			'content_goal'           => 'Rank for Solar',
			'silo_enabled'           => 1,
			'pillar_post_id'         => 301,
			'pillar_template_id'     => 15,
			'pillar_anchor_keywords' => 'best solar, residential solar',
		));

		$this->assertSame(99, $id);
		$this->assertNotNull($this->wpdb_stub->last_insert_call);
		$data = $this->wpdb_stub->last_insert_call['data'];
		$this->assertSame(1, $data['silo_enabled']);
		$this->assertSame(301, $data['pillar_post_id']);
		$this->assertSame(15, $data['pillar_template_id']);
		$this->assertSame('best solar, residential solar', $data['pillar_anchor_keywords']);
	}

	public function test_update_campaign_persists_silo_fields() {
		$repository = $this->new_repository();

		$result = $repository->update_campaign(42, array(
			'silo_enabled'           => 1,
			'pillar_post_id'         => 505,
			'pillar_template_id'     => 22,
			'pillar_anchor_keywords' => 'keyword one, keyword two',
		));

		$this->assertTrue($result);
		$this->assertNotNull($this->wpdb_stub->last_update_call);
		$data = $this->wpdb_stub->last_update_call['data'];
		$this->assertSame(1, $data['silo_enabled']);
		$this->assertSame(505, $data['pillar_post_id']);
		$this->assertSame(22, $data['pillar_template_id']);
		$this->assertSame('keyword one, keyword two', $data['pillar_anchor_keywords']);
	}

	public function test_get_campaign_health_returns_expected_metrics_and_query_shapes() {
		$this->wpdb_stub->rows_to_return = array(
			(object) array(
				'failed_generation_count' => '2',
				'pending_review_count' => '4',
			),
			(object) array(
				'inactive_schedule_count' => '1',
				'future_run_count' => '3',
			),
		);
		$this->wpdb_stub->vars_to_return = array('5', 'failed');

		$repository = $this->new_repository();
		$health = $repository->get_campaign_health(42);

		$this->assertSame(2, $health['failed_generation_count']);
		$this->assertSame(4, $health['pending_review_count']);
		$this->assertSame(1, $health['inactive_schedule_count']);
		$this->assertSame(5, $health['empty_template_prompt_count']);
		$this->assertTrue($health['has_future_run']);
		$this->assertTrue($health['failed_last_run']);
		$this->assertStringContainsString('FROM wp_aips_history h LEFT JOIN wp_posts p ON h.post_id = p.ID', $this->wpdb_stub->get_row_queries[0]);
		$this->assertStringContainsString('FROM wp_aips_schedule', $this->wpdb_stub->get_row_queries[1]);
		$this->assertStringContainsString("TRIM(COALESCE(t.prompt_template, '')) = ''", $this->wpdb_stub->get_var_queries[0]);
		$this->assertStringContainsString('ORDER BY id DESC LIMIT 1', $this->wpdb_stub->get_var_queries[1]);
	}

	public function test_get_recent_activity_uses_expected_union_order_and_limit() {
		$expected_results = array((object) array('activity_id' => 999));
		$this->wpdb_stub->results_to_return = $expected_results;

		$repository = $this->new_repository();
		$results = $repository->get_recent_activity(42, 100);

		$this->assertSame($expected_results, $results);
		$this->assertStringContainsString('UNION ALL', $this->wpdb_stub->last_get_results_query);
		$this->assertStringContainsString('WHERE h.campaign_id = 42', $this->wpdb_stub->last_get_results_query);
		$this->assertStringContainsString('INNER JOIN wp_aips_history h ON l.history_id = h.id', $this->wpdb_stub->last_get_results_query);
		$this->assertStringContainsString('ORDER BY activity_timestamp DESC, activity_id DESC', $this->wpdb_stub->last_get_results_query);
		$this->assertStringContainsString('LIMIT 50', $this->wpdb_stub->last_get_results_query);
	}

	public function test_get_recent_generated_posts_uses_latest_completed_entry_per_post() {
		$expected_results = array((object) array('history_id' => 21));
		$this->wpdb_stub->results_to_return = $expected_results;

		$repository = $this->new_repository();
		$results = $repository->get_recent_generated_posts(42, 0);

		$this->assertSame($expected_results, $results);
		$this->assertStringContainsString('MAX(r.id) AS latest_history_id', $this->wpdb_stub->last_get_results_query);
		$this->assertStringContainsString("r.status IN ('completed', 'partial')", $this->wpdb_stub->last_get_results_query);
		$this->assertStringContainsString('r.campaign_id = 42', $this->wpdb_stub->last_get_results_query);
		$this->assertStringContainsString("r.record_kind = 'generation'", $this->wpdb_stub->last_get_results_query);
		$this->assertStringNotContainsString('topic_post_generation', $this->wpdb_stub->last_get_results_query);
		$this->assertStringContainsString('GROUP BY r.post_id', $this->wpdb_stub->last_get_results_query);
		$this->assertStringContainsString('INNER JOIN wp_posts p ON h.post_id = p.ID', $this->wpdb_stub->last_get_results_query);
		$this->assertStringContainsString('LIMIT 1', $this->wpdb_stub->last_get_results_query);
	}

	public function test_flush_campaign_cache_invalidates_cache_without_error() {
		$repository = $this->new_repository();

		// Should succeed for specific campaign ID and for 0 (all campaigns) without throwing error.
		$repository->flush_campaign_cache(42);
		$repository->flush_campaign_cache(0);

		$this->assertTrue(true);
	}

	private function get_campaign_payload() {
		return array(
			'campaign_name'         => 'Campaign Alpha',
			'content_goal'          => 'Goal',
			'campaign_mode'         => 'template',
			'is_active'             => 1,
			'frequency'             => 'daily',
			'start_time'            => '2026-06-01T09:00',
			'article_structure_id'  => 0,
			'rotation_pattern'      => '',
			'author_id'             => 0,
			'post_type_rules'       => '',
			'blackout_dates'        => '',
			'time_window_start'     => '',
			'time_window_end'       => '',
			'day_preferences'       => '',
			'season_end_date'       => 0,
			'template_mode'         => 'new',
			'template_id'           => 0,
			'title_prompt'          => '',
			'voice_id'              => 0,
			'post_status'           => 'draft',
			'post_type'             => 'post',
			'post_category'         => 0,
			'post_tags'             => '',
			'post_author'           => 1,
			'prompt_template'       => 'Prompt body',
		);
	}

	public function test_link_template_inserts_pivot_record() {
		$this->wpdb_stub->var_to_return = '0';

		$repository = $this->new_repository();
		$result = $repository->link_template(10, 25, array('post_status' => 'draft'));

		$this->assertTrue($result);
		$this->assertNotNull($this->wpdb_stub->last_insert_call);
		$this->assertSame('wp_aips_campaign_templates', $this->wpdb_stub->last_insert_call['table']);
		$this->assertSame('{"post_status":"draft"}', $this->wpdb_stub->last_insert_call['data']['overrides']);
	}

	public function test_link_template_refuses_existing_link_instead_of_wiping_overrides() {
		$this->wpdb_stub->var_to_return = '1';

		$repository = $this->new_repository();
		$result = $repository->link_template(10, 25, array());

		$this->assertInstanceOf('WP_Error', $result);
		$this->assertSame('already_linked', $result->get_error_code());
		$this->assertNull($this->wpdb_stub->last_insert_call);
	}

	public function test_update_template_overrides_errors_when_template_is_not_linked() {
		$this->wpdb_stub->update_return_value = 0;
		$this->wpdb_stub->var_to_return = '0';

		$repository = $this->new_repository();
		$result = $repository->update_template_overrides(10, 25, array('voice_id' => 3));

		$this->assertInstanceOf('WP_Error', $result);
		$this->assertSame('template_not_linked', $result->get_error_code());
	}

	public function test_update_template_overrides_succeeds_when_values_are_unchanged() {
		$this->wpdb_stub->update_return_value = 0;
		$this->wpdb_stub->var_to_return = '1';

		$repository = $this->new_repository();

		$this->assertTrue($repository->update_template_overrides(10, 25, array('voice_id' => 3)));
	}

	public function test_delete_campaign_keeps_history_rows() {
		$this->wpdb_stub->var_to_return = '0';

		$repository = $this->new_repository();

		$this->assertTrue($repository->delete_campaign(88));
		$this->assertNotContains('wp_aips_history', $this->wpdb_stub->deleted_tables);
		$this->assertContains('wp_aips_campaign_templates', $this->wpdb_stub->deleted_tables);
		$this->assertContains('wp_aips_campaigns', $this->wpdb_stub->deleted_tables);
	}

	public function test_delete_campaign_rolls_back_when_template_unlink_fails() {
		$this->wpdb_stub->var_to_return = '0';
		$this->wpdb_stub->delete_return_value = false;

		$repository = $this->new_repository();
		$result = $repository->delete_campaign(88);

		$this->assertInstanceOf('WP_Error', $result);
		$this->assertSame('campaign_template_unlink_failed', $result->get_error_code());
		$this->assertContains('ROLLBACK', $this->wpdb_stub->queries);
	}

	public function test_unlink_template_deletes_pivot_record() {
		$repository = $this->new_repository();
		$result = $repository->unlink_template(10, 25);
		$this->assertTrue($result);
	}

	public function test_update_template_overrides_updates_record() {
		$repository = $this->new_repository();
		$result = $repository->update_template_overrides(10, 25, array('voice_id' => 3));
		$this->assertTrue($result);
		$this->assertNotNull($this->wpdb_stub->last_update_call);
		$this->assertSame('wp_aips_campaign_templates', $this->wpdb_stub->last_update_call['table']);
	}

	public function test_get_templates_by_campaign_queries_pivot_table() {
		$this->wpdb_stub->results_to_return = array(
			(object) array('id' => 25, 'name' => 'Tech Article', 'overrides' => null),
		);
		$repository = $this->new_repository();
		$templates = $repository->get_templates_by_campaign(10);
		$this->assertCount(1, $templates);
		$this->assertSame('Tech Article', $templates[0]->name);
		$this->assertStringContainsString('aips_campaign_templates', $this->wpdb_stub->last_get_results_query);
	}

	public function test_claim_pillar_post_if_unset_updates_only_while_pillar_is_empty() {
		$repository = $this->new_repository();

		$this->assertFalse($repository->claim_pillar_post_if_unset(0, 900));
		$this->assertFalse($repository->claim_pillar_post_if_unset(42, 0));
		$this->assertSame(array(), $this->wpdb_stub->queries);

		$this->assertTrue($repository->claim_pillar_post_if_unset(42, 900));
		$claim_sql = '';
		foreach ($this->wpdb_stub->queries as $query) {
			if (false !== strpos($query, 'SET pillar_post_id = 900')) {
				$claim_sql = $query;
			}
		}
		$this->assertNotSame('', $claim_sql);
		$this->assertStringContainsString('UPDATE wp_aips_campaigns', $claim_sql);
		$this->assertStringContainsString('WHERE id = 42 AND ( pillar_post_id IS NULL OR pillar_post_id = 0', $claim_sql);
		$this->assertNull($this->wpdb_stub->last_update_call);

		$this->wpdb_stub->query_return_value = 0;
		$this->assertFalse($repository->claim_pillar_post_if_unset(42, 901));
	}

	public function test_get_campaign_ids_by_template_returns_array_of_ids() {
		$this->wpdb_stub->cols_to_return = array('10', '12');
		$repository = $this->new_repository();
		$campaign_ids = $repository->get_campaign_ids_by_template(25);
		$this->assertSame(array(10, 12), $campaign_ids);
		$this->assertStringContainsString('WHERE template_id = 25', $this->wpdb_stub->get_col_queries[0]);
	}

	public function test_get_template_counts_by_campaign_ids_returns_map_of_counts() {
		$this->wpdb_stub->results_to_return = array(
			(object) array('campaign_id' => '10', 'count' => '3'),
			(object) array('campaign_id' => '12', 'count' => '1'),
		);
		$repository = $this->new_repository();
		$counts = $repository->get_template_counts_by_campaign_ids(array(10, 12));
		$this->assertSame(array(10 => 3, 12 => 1), $counts);
		$this->assertStringContainsString('IN (10,12)', $this->wpdb_stub->last_get_results_query);
	}

	public function test_get_template_campaign_mappings_returns_grouped_array() {
		$this->wpdb_stub->results_to_return = array(
			(object) array('campaign_id' => '10', 'template_id' => '25'),
			(object) array('campaign_id' => '12', 'template_id' => '25'),
		);
		$repository = $this->new_repository();
		$mappings = $repository->get_template_campaign_mappings();
		$this->assertSame(array(25 => array(10, 12)), $mappings);
	}

	public function test_duplicate_campaign_resets_pillar_post_id_to_null() {
		$this->wpdb_stub->results_queue = array(
			array(
				(object) array(
					'id'                           => 10,
					'name'                         => 'Original Campaign',
					'content_goal'                 => 'Goal',
					'prompt_directives'            => 'Directives',
					'default_article_structure_id' => 1,
					'default_post_status'          => 'draft',
					'default_voice_id'             => 2,
					'default_author_id'            => 3,
					'default_categories'           => 'tech',
					'default_tags'                 => 'tag1',
					'campaign_mode'                => 'template',
					'silo_enabled'                 => 1,
					'pillar_post_id'               => 777,
					'pillar_template_id'           => 20,
					'pillar_anchor_keywords'       => 'keywords',
					'is_active'                    => 1,
					'is_archived'                  => 0,
					'generated_posts_count'        => 0,
					'total_history_count'          => 0,
					'linked_template_count'        => 0,
					'linked_schedule_count'        => 0,
					'active_schedule_count'        => 0,
				),
			),
			array(),
			array(),
		);
		$this->wpdb_stub->insert_id = 99;

		$repository = $this->new_repository();
		$new_id = $repository->duplicate_campaign(10);

		$this->assertSame(99, $new_id);
		$this->assertNotNull($this->wpdb_stub->last_insert_call);
		$this->assertNull($this->wpdb_stub->last_insert_call['data']['pillar_post_id']);
		$this->assertSame(1, $this->wpdb_stub->last_insert_call['data']['silo_enabled']);
	}

	private function define_test_dependency_classes() {
		if (!class_exists('AIPS_Scheduler', false)) {
			eval('class AIPS_Scheduler { public function save_schedule($data) { return 101; } }');
		}
	}

	public function test_duplicate_campaign_clones_template_mappings_and_images() {
		$this->wpdb_stub->results_queue = array(
			array(
				(object) array(
					'id'            => 10,
					'name'          => 'Original Campaign',
					'content_goal'  => 'Goal',
					'campaign_mode' => 'template',
					'is_active'     => 1,
					'is_archived'   => 0,
				),
			),
			array(
				(object) array(
					'id'                 => 20,
					'name'               => 'Linked Template',
					'prompt_template'    => 'Prompt',
					'is_active'          => 1,
					'campaign_overrides' => '{"post_status":"publish"}',
					'sort_order'         => 2,
				),
			),
			array(),
		);
		$this->wpdb_stub->insert_id = 99;
		$this->wpdb_stub->var_to_return = '0';

		$mappings_repository = $this->getMockBuilder('AIPS_Integration_Mappings_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('clone_template_mappings'))
			->getMock();
		$mappings_repository->expects($this->once())
			->method('clone_template_mappings')
			->with(20, 201)
			->willReturn(true);

		$images_repository = $this->getMockBuilder('AIPS_Post_Images_Repository')
			->disableOriginalConstructor()
			->onlyMethods(array('clone_for_entity'))
			->getMock();
		$images_repository->expects($this->once())
			->method('clone_for_entity')
			->with('template', 20, 'template', 201)
			->willReturn(0);

		$repository = $this->new_repository(array(
			'get_integration_mappings_repository' => $mappings_repository,
			'get_post_images_repository'          => $images_repository,
		));

		$this->assertSame(99, $repository->duplicate_campaign(10));
	}

	/**
	 * @param array<string, object> $stubbed_methods Protected factory methods to stub, mapped to their return values.
	 */
	private function new_repository($stubbed_methods = array()) {
		if (empty($stubbed_methods)) {
			$repository = new AIPS_Campaigns_Repository($this->template_repository, $this->schedule_repository);
		} else {
			$repository = $this->getMockBuilder('AIPS_Campaigns_Repository')
				->setConstructorArgs(array($this->template_repository, $this->schedule_repository))
				->onlyMethods(array_keys($stubbed_methods))
				->getMock();
			foreach ($stubbed_methods as $method => $value) {
				$repository->method($method)->willReturn($value);
			}
		}
		$reflection = new ReflectionClass('AIPS_Campaigns_Repository');

		if ($reflection->hasProperty('cache_initialized')) {
			$cache_initialized = $reflection->getProperty('cache_initialized');
			$cache_initialized->setAccessible(true);
			$cache_initialized->setValue($repository, true);
		}

		if ($reflection->hasProperty('cache')) {
			$cache = $reflection->getProperty('cache');
			$cache->setAccessible(true);
			$cache->setValue($repository, null);
		}

		return $repository;
	}

	/**
	 * @param string $class_name Class name.
	 * @return void
	 */
	private function reset_singleton($class_name) {
		$reflection = new ReflectionClass($class_name);

		if (!$reflection->hasProperty('instance')) {
			return;
		}

		$instance = $reflection->getProperty('instance');
		$instance->setAccessible(true);
		$instance->setValue(null);
	}
}

class AIPS_Test_Campaigns_Repository_WPDB_Stub {

	public $prefix = 'wp_';

	public $posts = 'wp_posts';

	public $options = 'wp_options';

	public $results_to_return = array();

	public $results_queue = array();

	public $rows_to_return = array();

	public $var_to_return = null;

	public $vars_to_return = array();

	public $last_get_results_query = '';

	public $last_get_var_query = '';

	public $get_row_queries = array();

	public $get_var_queries = array();

	public $last_update_call = null;

	public $last_insert_call = null;

	public $insert_return_values = array();

	public $queries = array();

	public $insert_id = 321;

	public $delete_return_value = 1;

	/**
	 * @var int|false
	 */
	public $update_return_value = 1;

	/**
	 * @var array
	 */
	public $cols_to_return = array();

	/**
	 * @var string[]
	 */
	public $get_col_queries = array();

	/**
	 * @var string[]
	 */
	public $deleted_tables = array();

	public $query_return_value = true;

	public $last_error = '';

	public function prepare($query, ...$args) {
		if (count($args) === 1 && is_array($args[0])) {
			$args = $args[0];
		}

		foreach ($args as $arg) {
			$replacement = is_numeric($arg) ? (string) $arg : "'" . $arg . "'";
			$query = preg_replace('/%[ds]/', $replacement, $query, 1);
		}

		return $query;
	}

	public function get_results($query, $output = OBJECT) {
		// WP core's option loading (wp_load_alloptions) also runs through
		// $wpdb->get_results(); it must not be answered with campaign fixture rows.
		if (false !== strpos($query, $this->options)) {
			return array();
		}

		$this->last_get_results_query = preg_replace('/\s+/', ' ', trim($query));

		if (!empty($this->results_queue)) {
			return array_shift($this->results_queue);
		}

		return $this->results_to_return;
	}

	public function get_row($query, $output = OBJECT, $y = 0) {
		$normalized_query = preg_replace('/\s+/', ' ', trim($query));
		$this->last_get_results_query = $normalized_query;
		$this->get_row_queries[] = $normalized_query;

		if (false !== strpos($query, $this->options)) {
			return null;
		}

		if (!empty($this->rows_to_return)) {
			return array_shift($this->rows_to_return);
		}

		return null;
	}

	public function get_col($query, $x = 0) {
		$this->get_col_queries[] = preg_replace('/\s+/', ' ', trim($query));
		return $this->cols_to_return;
	}

	public function replace($table, $data, $format = null) {
		return 1;
	}

	public function get_var($query, $x = 0, $y = 0) {
		$normalized_query = preg_replace('/\s+/', ' ', trim($query));
		$this->last_get_var_query = $normalized_query;
		$this->get_var_queries[] = $normalized_query;

		if (!empty($this->vars_to_return)) {
			return array_shift($this->vars_to_return);
		}

		return $this->var_to_return;
	}

	public function query($query) {
		$this->queries[] = preg_replace('/\s+/', ' ', trim($query));
		return $this->query_return_value;
	}

	public function suppress_errors($suppress = true) {
		return false;
	}

	public function _escape($data) {
		return $data;
	}

	public function insert($table, $data, $format = null) {
		$this->last_insert_call = array(
			'table' => $table,
			'data' => $data,
			'format' => $format,
		);
		if (!empty($this->insert_return_values)) {
			return array_shift($this->insert_return_values);
		}

		return 1;
	}

	public function update($table, $data, $where, $format = null, $where_format = null) {
		$this->last_update_call = array(
			'table' => $table,
			'data' => $data,
			'where' => $where,
		);

		return $this->update_return_value;
	}

	public function delete($table, $where, $where_format = null) {
		$this->deleted_tables[] = $table;
		return $this->delete_return_value;
	}
}

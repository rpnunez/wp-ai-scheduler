<?php
/**
 * Tests for the post cluster, orphan, pillar and content gap methods of
 * AIPS_Similarity_Evaluator (consolidated from AIPS_Post_Clusters_Service).
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Similarity_Evaluator_Clusters extends WP_UnitTestCase {

	/** @var int[] */
	private $post_ids = array();

	/** @var AIPS_Embeddings_Repository|\PHPUnit\Framework\MockObject\MockObject */
	private $embeddings_repo;

	/** @var AIPS_Relationships_Repository|\PHPUnit\Framework\MockObject\MockObject */
	private $relationships_repo;

	/** @var AIPS_AI_Service_Interface|\PHPUnit\Framework\MockObject\MockObject */
	private $ai_service;

	/** @var AIPS_Similarity_Evaluator */
	private $evaluator;

	public function setUp(): void {
		parent::setUp();

		delete_option('aips_post_clusters');
		delete_post_meta_by_key(AIPS_Link_Index_Service::HASH_META_KEY);

		// Posts A and B are near-identical, C is unrelated.
		$vectors = array(
			array(1.0, 0.0, 0.0),
			array(0.99, 0.01, 0.0),
			array(0.0, 0.0, 1.0),
		);

		$rows = array();
		foreach ($vectors as $i => $vec) {
			$post_id          = $this->factory->post->create(array('post_title' => 'Cluster Post ' . $i));
			$this->post_ids[] = $post_id;
			$rows[]           = (object) array(
				'object_id' => $post_id,
				'post_type' => 'post',
				'embedding' => $vec,
			);
		}

		$this->embeddings_repo = $this->getMockBuilder(AIPS_Embeddings_Repository::class)
			->disableOriginalConstructor()
			->onlyMethods(array('get_all_for_similarity', 'decode_embedding'))
			->getMock();
		$this->embeddings_repo->method('get_all_for_similarity')->willReturn($rows);
		$this->embeddings_repo->method('decode_embedding')->willReturnCallback(function ($raw) {
			return $raw;
		});

		$this->relationships_repo = $this->getMockBuilder(AIPS_Relationships_Repository::class)
			->disableOriginalConstructor()
			->onlyMethods(array('sync_for_source', 'count_incoming_internal_links'))
			->getMock();

		$this->ai_service = $this->createMock(AIPS_AI_Service_Interface::class);

		$this->evaluator = new AIPS_Similarity_Evaluator(
			AIPS_Config::get_instance(),
			$this->embeddings_repo,
			null,
			$this->relationships_repo,
			$this->ai_service
		);
	}

	public function tearDown(): void {
		delete_option('aips_post_clusters');
		parent::tearDown();
	}

	public function test_detect_post_clusters_groups_similar_posts_and_persists() {
		$this->relationships_repo->expects($this->once())
			->method('sync_for_source')
			->with('post', $this->anything(), $this->countOf(1), 'pillar_spoke');

		$clusters = $this->evaluator->detect_post_clusters(0.9);

		$this->assertCount(1, $clusters);
		$cluster = $clusters['cluster_1'];
		$this->assertSame(2, $cluster['post_count']);
		$this->assertEqualsCanonicalizing(array($this->post_ids[0], $this->post_ids[1]), $cluster['member_ids']);
		$this->assertContains($cluster['pillar_id'], $cluster['member_ids']);
		$this->assertNotContains($this->post_ids[2], $cluster['member_ids']);

		$saved = get_option('aips_post_clusters');
		$this->assertArrayHasKey('cluster_1', $saved);
	}

	public function test_get_orphan_posts_semantic_flags_island() {
		$this->relationships_repo->method('count_incoming_internal_links')->willReturn(3);

		$orphans = $this->evaluator->get_orphan_posts(0.9, 'semantic');
		$ids     = wp_list_pluck($orphans, 'id');

		// Every post has at most one neighbour, so all three are semantic islands.
		$this->assertEqualsCanonicalizing($this->post_ids, $ids);
		$this->assertSame('semantic_island', $orphans[0]['orphan_type']);
	}

	public function test_detect_post_clusters_respects_min_size_and_adds_post_date() {
		$this->assertCount(0, $this->evaluator->detect_post_clusters(0.9, 3));

		$clusters = $this->evaluator->detect_post_clusters(0.9, 2);
		$this->assertNotEmpty($clusters['cluster_1']['posts'][0]['post_date']);
	}

	public function test_get_orphan_posts_uses_cluster_membership_and_reports_closest() {
		$this->relationships_repo->method('count_incoming_internal_links')->willReturn(3);
		$this->evaluator->detect_post_clusters(0.9);

		$orphans = $this->evaluator->get_orphan_posts(0.9, 'semantic', array($this->post_ids[0], $this->post_ids[1]));

		// Only the unrelated post is outside every cluster.
		$this->assertCount(1, $orphans);
		$this->assertSame($this->post_ids[2], $orphans[0]['id']);
		$this->assertNotEmpty($orphans[0]['post_date']);
		$this->assertArrayHasKey('closest_cluster_name', $orphans[0]);
		$this->assertSame(0.0, $orphans[0]['closest_cluster_similarity']);
	}

	private function evaluator_for_angles(array $degrees) {
		$rows = array();
		foreach ($degrees as $i => $deg) {
			$rad     = deg2rad($deg);
			$post_id = $this->factory->post->create(array('post_title' => 'Angle Post ' . $i));
			$rows[]  = (object) array('object_id' => $post_id, 'post_type' => 'post', 'embedding' => array(cos($rad), sin($rad)));
		}

		$repo = $this->getMockBuilder(AIPS_Embeddings_Repository::class)
			->disableOriginalConstructor()
			->onlyMethods(array('get_all_for_similarity', 'decode_embedding'))
			->getMock();
		$repo->method('get_all_for_similarity')->willReturn($rows);
		$repo->method('decode_embedding')->willReturnCallback(function ($raw) {
			return $raw;
		});

		return new AIPS_Similarity_Evaluator(AIPS_Config::get_instance(), $repo, null, $this->relationships_repo, $this->ai_service);
	}

	public function test_cluster_tightness_stops_chains_from_fusing_unrelated_posts() {
		$config = AIPS_Config::get_instance();

		// 0, 40 and 80 degrees: neighbours are ~0.77 similar, the ends only ~0.17.
		$config->set_option('aips_cluster_tightness', 'loose');
		$loose = $this->evaluator_for_angles(array(0, 40, 80))->detect_post_clusters(0.7, 2);
		$this->assertSame(3, $loose['cluster_1']['post_count']);

		$config->set_option('aips_cluster_tightness', 'strict');
		$strict = $this->evaluator_for_angles(array(0, 40, 80))->detect_post_clusters(0.7, 2);
		$this->assertSame(2, $strict['cluster_1']['post_count']);

		$config->set_option('aips_cluster_tightness', 'balanced');
	}

	public function test_cluster_max_posts_setting_caps_the_scan() {
		$config = AIPS_Config::get_instance();
		$config->set_option('aips_cluster_detection_max_posts', 50);

		$degrees = array_fill(0, 60, 1); // 60 identical posts.
		$clusters = $this->evaluator_for_angles($degrees)->detect_post_clusters(0.9, 2);

		$this->assertSame(50, $clusters['cluster_1']['post_count']);

		$config->set_option('aips_cluster_detection_max_posts', 250);
	}

	public function test_get_orphan_posts_links_flags_unlinked_only() {
		delete_post_meta_by_key(AIPS_Link_Index_Service::HASH_META_KEY);
		$unlinked = $this->post_ids[2];
		$this->relationships_repo->method('count_incoming_internal_links')->willReturnCallback(function ($post_id) use ($unlinked) {
			return ((int) $post_id === $unlinked) ? 0 : 2;
		});

		$orphans = $this->evaluator->get_orphan_posts(0.9, 'links');

		$this->assertCount(1, $orphans);
		$this->assertSame($unlinked, $orphans[0]['id']);
		$this->assertSame('unlinked_post', $orphans[0]['orphan_type']);
	}

	public function test_saved_name_and_pillar_follow_the_members_not_the_cluster_number() {
		AIPS_Config::get_instance()->set_option('aips_post_clusters', array(
			'cluster_7' => array(
				'name'             => 'My Custom Hub',
				'pillar_id'        => $this->post_ids[1],
				'pillar_confirmed' => true,
				'member_ids'       => array($this->post_ids[0], $this->post_ids[1]),
			),
		));

		$clusters = $this->evaluator->detect_post_clusters(0.9);

		$this->assertSame('My Custom Hub', $clusters['cluster_1']['name']);
		$this->assertSame($this->post_ids[1], $clusters['cluster_1']['pillar_id']);
		$this->assertTrue($clusters['cluster_1']['pillar_confirmed']);
	}

	public function test_generated_cluster_names_are_rebuilt_not_carried_over() {
		AIPS_Config::get_instance()->set_option('aips_post_clusters', array(
			'cluster_9' => array(
				'name'       => 'Post Cluster #9: Stale Title',
				'member_ids' => array($this->post_ids[0], $this->post_ids[1]),
			),
		));

		$clusters = $this->evaluator->detect_post_clusters(0.9);

		$this->assertStringStartsWith('Post Cluster #1: ', $clusters['cluster_1']['name']);
	}

	public function test_saved_cluster_with_little_overlap_is_not_matched() {
		AIPS_Config::get_instance()->set_option('aips_post_clusters', array(
			'cluster_1' => array(
				'name'       => 'Unrelated Hub',
				'member_ids' => array($this->post_ids[2], 999991, 999992, 999993),
			),
		));

		$clusters = $this->evaluator->detect_post_clusters(0.9);

		$this->assertNotSame('Unrelated Hub', $clusters['cluster_1']['name']);
	}

	public function test_set_pillar_post_and_rename_update_saved_cluster() {
		$this->evaluator->detect_post_clusters(0.9);

		$this->assertTrue($this->evaluator->set_pillar_post('cluster_1', $this->post_ids[1]));
		$this->assertTrue($this->evaluator->rename_post_cluster('cluster_1', 'Renamed Cluster'));

		$saved = get_option('aips_post_clusters');
		$this->assertSame($this->post_ids[1], $saved['cluster_1']['pillar_id']);
		$this->assertSame('Renamed Cluster', $saved['cluster_1']['name']);
	}

	public function test_set_pillar_and_rename_return_false_for_unknown_cluster() {
		$this->assertFalse($this->evaluator->set_pillar_post('cluster_missing', $this->post_ids[0]));
		$this->assertFalse($this->evaluator->rename_post_cluster('cluster_missing', 'Nope'));
	}

	public function test_generate_gap_suggestions_parses_ai_json() {
		$this->ai_service->expects($this->once())
			->method('generate_text')
			->willReturn("```json\n[{\"title\":\"Gap A\",\"rationale\":\"R\",\"brief\":\"B\"}]\n```");

		$suggestions = $this->evaluator->generate_gap_suggestions($this->post_ids[0]);

		$this->assertIsArray($suggestions);
		$this->assertSame('Gap A', $suggestions[0]['title']);
	}

	public function test_generate_gap_suggestions_propagates_ai_error() {
		$this->ai_service->method('generate_text')->willReturn(new WP_Error('ai_unavailable', 'down'));

		$result = $this->evaluator->generate_gap_suggestions($this->post_ids[0]);

		$this->assertWPError($result);
	}

	public function test_generate_gap_suggestions_missing_post_returns_error() {
		$this->assertWPError($this->evaluator->generate_gap_suggestions(999999));
	}

	public function test_partial_link_index_is_not_used_to_flag_unlinked_posts() {
		AIPS_Similarity_Evaluator::reset_fallback_budget();
		delete_post_meta_by_key(AIPS_Link_Index_Service::HASH_META_KEY);
		update_post_meta($this->post_ids[0], AIPS_Link_Index_Service::HASH_META_KEY, 'scanned');
		$this->relationships_repo->method('count_incoming_internal_links')->willReturn(2);

		$this->assertSame(array(), $this->evaluator->get_orphan_posts(0.9, 'links'));
	}

	public function test_inbound_counts_are_reused_in_the_next_request() {
		AIPS_Similarity_Evaluator::reset_fallback_budget();
		delete_post_meta_by_key(AIPS_Link_Index_Service::HASH_META_KEY);
		$this->relationships_repo->expects($this->exactly(3))
			->method('count_incoming_internal_links')
			->willReturn(2);

		$this->evaluator->get_orphan_posts(0.9, 'links');
		wp_cache_delete('last_changed', 'posts');
		AIPS_Similarity_Evaluator::reset_fallback_budget();
		$this->evaluator->get_orphan_posts(0.9, 'links');
	}

	public function test_posts_beyond_the_scan_budget_are_reported_as_unmeasured() {
		delete_post_meta_by_key(AIPS_Link_Index_Service::HASH_META_KEY);
		$this->relationships_repo->method('count_incoming_internal_links')->willReturn(0);
		$scans = new ReflectionProperty(AIPS_Similarity_Evaluator::class, 'fallback_scans');
		$scans->setAccessible(true);
		$scans->setValue(null, AIPS_Similarity_Evaluator::FALLBACK_SCAN_BUDGET - 1);

		$orphans    = $this->evaluator->get_orphan_posts(0.9, 'links');
		$unmeasured = $this->evaluator->get_last_unmeasured_link_count();
		AIPS_Similarity_Evaluator::reset_fallback_budget();

		$this->assertCount(1, $orphans, 'Only the scanned post is flagged.');
		$this->assertSame(2, $unmeasured);
	}
}

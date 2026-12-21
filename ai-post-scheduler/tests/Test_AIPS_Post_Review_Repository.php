<?php
/**
 * Tests for Post Review Repository
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Post_Review_Repository extends WP_UnitTestCase {
	
	private $repository;
	private $history_repository;
	private $test_post_ids = array();
	private $test_history_ids = array();
	
	public function setUp(): void {
		parent::setUp();
		$this->repository = new AIPS_Post_Review_Repository();
		$this->history_repository = new AIPS_History_Repository();
	}
	
	public function tearDown(): void {
		// Clean up test posts
		foreach ($this->test_post_ids as $post_id) {
			wp_delete_post($post_id, true);
		}
		
		// Clean up test history
		global $wpdb;
		$history_table = $wpdb->prefix . 'aips_history';
		foreach ($this->test_history_ids as $history_id) {
			$wpdb->delete($history_table, array('id' => $history_id), array('%d'));
		}
		
		parent::tearDown();
	}
	
	/**
	 * Helper method to create a test post with history.
	 */
	private function create_test_post_with_history($post_status = 'draft', $template_id = 1, $post_type = 'post') {
		// Create a draft post
		$post_id = wp_insert_post(array(
			'post_title' => 'Test Draft Post ' . uniqid(),
			'post_content' => 'Test content',
			'post_status' => $post_status,
			'post_type' => $post_type,
		));
		
		$this->test_post_ids[] = $post_id;
		
		// Create history record
		global $wpdb;
		$history_table = $wpdb->prefix . 'aips_history';
		$wpdb->insert($history_table, array(
			'post_id' => $post_id,
			'template_id' => $template_id,
			'status' => 'completed',
			'record_kind' => 'generation',
			'generated_title' => 'Test Generated Title',
			'generated_content' => 'Test generated content',
			'created_at' => current_time('mysql'),
			'completed_at' => current_time('mysql'),
		));
		
		$history_id = $wpdb->insert_id;
		$this->test_history_ids[] = $history_id;
		
		return array('post_id' => $post_id, 'history_id' => $history_id);
	}
	
	/**
	 * Test getting draft posts.
	 */
	public function test_get_draft_posts() {
		// Create draft posts
		$this->create_test_post_with_history('draft', 1);
		$this->create_test_post_with_history('draft', 1);
		
		// Create a published post (should not be included)
		$this->create_test_post_with_history('publish', 1);
		
		$result = $this->repository->get_draft_posts();
		
		$this->assertIsArray($result);
		$this->assertArrayHasKey('items', $result);
		$this->assertArrayHasKey('total', $result);
		$this->assertGreaterThanOrEqual(2, $result['total']);
		$this->assertGreaterThanOrEqual(2, count($result['items']));

		$first_item = $result['items'][0];
		$this->assertTrue(property_exists($first_item, 'snippet'));
		$this->assertTrue(property_exists($first_item, 'featured_image'));
		$this->assertTrue(property_exists($first_item, 'created_at_formatted'));
		$this->assertTrue(property_exists($first_item, 'post_type_label'));
		$this->assertTrue(property_exists($first_item, 'edit_url'));
		$this->assertSame('Test content', $first_item->snippet);
	}
	
	/**
	 * Test draft count.
	 */
	public function test_get_draft_count() {
		// Create draft posts
		$this->create_test_post_with_history('draft', 1);
		$this->create_test_post_with_history('draft', 1);
		
		// Create a published post (should not be counted)
		$this->create_test_post_with_history('publish', 1);
		
		$count = $this->repository->get_draft_count();
		
		$this->assertIsInt($count);
		$this->assertGreaterThanOrEqual(2, $count);
	}
	
	/**
	 * Test pagination.
	 */
	public function test_draft_posts_pagination() {
		// Create multiple draft posts
		for ($i = 0; $i < 5; $i++) {
			$this->create_test_post_with_history('draft', 1);
		}
		
		$result = $this->repository->get_draft_posts(array(
			'per_page' => 2,
			'page' => 1,
		));
		
		$this->assertEquals(2, count($result['items']));
		$this->assertGreaterThanOrEqual(5, $result['total']);
	}
	
	/**
	 * Test search functionality.
	 */
	public function test_draft_posts_search() {
		// Create post with specific title
		$test_data = $this->create_test_post_with_history('draft', 1);
		wp_update_post(array(
			'ID' => $test_data['post_id'],
			'post_title' => 'Unique Test Title XYZ123',
		));
		
		$result = $this->repository->get_draft_posts(array(
			'search' => 'XYZ123',
		));
		
		$this->assertGreaterThanOrEqual(1, $result['total']);
		$found = false;
		foreach ($result['items'] as $item) {
			if ((int) $item->post_id === (int) $test_data['post_id']) {
				$found = true;
				break;
			}
		}
		$this->assertTrue($found, 'Search did not find the test post');
	}
	
	/**
	 * Test template filter.
	 */
	public function test_draft_posts_template_filter() {
		// Create posts with different templates
		$this->create_test_post_with_history('draft', 1);
		$this->create_test_post_with_history('draft', 2);
		
		$result = $this->repository->get_draft_posts(array(
			'template_id' => 1,
		));
		
		$this->assertGreaterThanOrEqual(1, $result['total']);
		foreach ($result['items'] as $item) {
			$this->assertEquals(1, $item->template_id);
		}
	}

	/**
	 * Test filtering draft posts by post_type.
	 */
	public function test_draft_posts_post_type_filter() {
		register_post_type('aips_review_test_cpt', array('public' => true, 'label' => 'AIPS Review Test CPT'));

		$this->create_test_post_with_history('draft', 1, 'post');
		$this->create_test_post_with_history('draft', 1, 'aips_review_test_cpt');

		$result = $this->repository->get_draft_posts(array(
			'post_type' => 'aips_review_test_cpt',
		));

		$this->assertGreaterThanOrEqual(1, $result['total']);
		foreach ($result['items'] as $item) {
			$this->assertEquals('draft', $item->post_status);
			$this->assertEquals(get_post_type($item->post_id), 'aips_review_test_cpt');
		}

		unregister_post_type('aips_review_test_cpt');
	}

	/**
	 * Test retrieval of active and historical partial generations.
	 */
	public function test_get_partial_generations() {
		$active_partial = $this->create_test_post_with_history('draft', 1);
		$resolved_partial = $this->create_test_post_with_history('draft', 2);
		$never_partial = $this->create_test_post_with_history('draft', 3);
		$controller = new AIPS_Generated_Posts_Controller();

		update_post_meta($active_partial['post_id'], AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');
		update_post_meta($active_partial['post_id'], AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title' => true,
			'post_excerpt' => false,
			'featured_image' => true,
			'post_content' => true,
		)));

		update_post_meta($resolved_partial['post_id'], AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'false');
		update_post_meta($resolved_partial['post_id'], AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, 'true');
		update_post_meta($resolved_partial['post_id'], AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title' => true,
			'post_excerpt' => true,
			'featured_image' => true,
			'post_content' => true,
		)));

		update_post_meta($never_partial['post_id'], AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'false');
		update_post_meta($never_partial['post_id'], AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title' => true,
			'post_excerpt' => true,
			'featured_image' => true,
			'post_content' => true,
		)));

		$result = $this->history_repository->get_partial_generations();

		$this->assertIsArray($result);
		$this->assertArrayHasKey('items', $result);
		$this->assertGreaterThanOrEqual(2, $result['total']);

		$found_active_partial = false;
		$found_resolved_partial = false;
		foreach ($result['items'] as $item) {
			if ((int) $item->post_id === (int) $active_partial['post_id']) {
				$found_active_partial = true;
				$this->assertSame('true', get_post_meta($item->post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
			}
			if ((int) $item->post_id === (int) $resolved_partial['post_id']) {
				$found_resolved_partial = true;
				$this->assertSame('false', get_post_meta($item->post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
				$this->assertSame('true', get_post_meta($item->post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, true));
				$this->assertSame(array(), $controller->get_missing_components($item->component_statuses));
			}
			$this->assertNotEquals($never_partial['post_id'], $item->post_id);
		}

		$this->assertTrue($found_active_partial, 'Expected active partial generation post to be returned.');
		$this->assertTrue($found_resolved_partial, 'Expected resolved historical partial post to be returned.');
	}

	public function test_get_draft_count_is_cached_between_calls() {
		global $wpdb;
		AIPS_Post_Review_Repository::flush_draft_count_cache();

		$first  = $this->repository->get_draft_count();
		$before = $wpdb->num_queries;
		$second = $this->repository->get_draft_count();

		$this->assertSame( $first, $second );
		$this->assertSame( $before, $wpdb->num_queries, 'The cached draft count must not hit the database.' );
	}

	public function test_post_status_transition_flushes_the_draft_count_cache() {
		AIPS_Post_Review_Repository::flush_draft_count_cache();
		$before = $this->repository->get_draft_count();

		$this->create_test_post_with_history( 'draft', 1 );

		$this->assertSame( $before + 1, $this->repository->get_draft_count(), 'Creating a draft must invalidate the cached count.' );
	}
}

<?php
/**
 * Tests for AIPS_Trending_Topics_Repository
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

class Test_Trending_Topics_Repository extends WP_UnitTestCase {
    
    private $repository;
    
    public function setUp(): void {
        parent::setUp();
        if (!class_exists('WP_Error')) {
            $this->markTestSkipped('Database tests cannot run in limited mode without WP Test Lib.');
        }
        global $wpdb;
        if (property_exists($wpdb, 'get_col_return_val')) {
            $this->markTestSkipped('Database tests cannot run with mocked wpdb.');
        }

        $this->repository = new AIPS_Trending_Topics_Repository();
        
        // Ensure table exists
        global $wpdb;
        $table_name = $wpdb->prefix . 'aips_trending_topics';
        
        // Create table if it doesn't exist (for testing)
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE IF NOT EXISTS {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            niche varchar(255) NOT NULL,
            topic varchar(500) NOT NULL,
            score int(11) NOT NULL DEFAULT 50,
            reason text DEFAULT NULL,
            keywords text DEFAULT NULL,
            status varchar(20) NOT NULL DEFAULT 'new',
            researched_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY niche_idx (niche),
            KEY score_idx (score),
            KEY status_idx (status),
            KEY researched_at_idx (researched_at)
        ) {$charset_collate};";
        
        if (!function_exists('dbDelta')) {
            if (file_exists(ABSPATH . 'wp-admin/includes/upgrade.php')) {
                require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
            } else {
                // Mock dbDelta if file doesn't exist (test environment)
                function dbDelta($queries, $execute = true) {
                    return array();
                }
            }
        }
        dbDelta($sql);
    }
    
    public function tearDown(): void {
        // Clean up test data
        global $wpdb;
        $table_name = $wpdb->prefix . 'aips_trending_topics';
        $wpdb->query("TRUNCATE TABLE {$table_name}");
        
        parent::tearDown();
    }
    
    /**
     * Test repository instantiation.
     */
    public function test_repository_instantiation() {
        $this->assertInstanceOf(AIPS_Trending_Topics_Repository::class, $this->repository);
    }
    
    /**
     * Test creating a topic.
     */
    public function test_create_topic() {
        $data = array(
            'niche' => 'Digital Marketing',
            'topic' => 'Test Topic',
            'score' => 90,
            'reason' => 'Test reason',
            'keywords' => array('test', 'keyword'),
            'researched_at' => current_time('mysql'),
        );
        
        $topic_id = $this->repository->create($data);
        
        $this->assertIsInt($topic_id);
        $this->assertGreaterThan(0, $topic_id);
    }
    
    /**
     * Test opportunity_score is persisted and defaulted/clamped on create().
     */
    public function test_create_topic_opportunity_score() {
        $topic_id = $this->repository->create(array(
            'niche' => 'Digital Marketing',
            'topic' => 'Explicit Opportunity Score',
            'score' => 80,
            'opportunity_score' => 85,
            'researched_at' => current_time('mysql'),
        ));
        $this->assertIsInt($topic_id);

        $default_id = $this->repository->create(array(
            'niche' => 'Digital Marketing',
            'topic' => 'Default Opportunity Score',
            'score' => 80,
            'researched_at' => current_time('mysql'),
        ));
        $this->assertIsInt($default_id);

        $topics = $this->repository->get_all(array('niche' => 'Digital Marketing', 'limit' => 10));
        $by_topic = array();
        foreach ($topics as $row) {
            $by_topic[$row['topic']] = $row;
        }

        $this->assertSame(85, (int) $by_topic['Explicit Opportunity Score']['opportunity_score']);
        $this->assertSame(50, (int) $by_topic['Default Opportunity Score']['opportunity_score']);
    }

    /**
     * Test creating topic with missing required fields.
     */
    public function test_create_topic_missing_fields() {
        $data = array(
            'niche' => 'Test Niche',
            // Missing 'topic' field
        );
        
        $result = $this->repository->create($data);
        
        $this->assertFalse($result);
    }
    
    /**
     * Test getting topic by ID.
     */
    public function test_get_by_id() {
        $topic_id = $this->repository->create(array(
            'niche' => 'Technology',
            'topic' => 'AI Trends',
            'score' => 85,
            'keywords' => array('AI', 'trends'),
        ));
        
        $topic = $this->repository->get_by_id($topic_id);
        
        $this->assertIsArray($topic);
        $this->assertEquals('AI Trends', $topic['topic']);
        $this->assertEquals(85, $topic['score']);
    }
    
    /**
     * Test getting all topics.
     */
    public function test_get_all() {
        // Create multiple topics
        $this->repository->create(array(
            'niche' => 'Marketing',
            'topic' => 'Topic 1',
            'score' => 90,
        ));
        
        $this->repository->create(array(
            'niche' => 'Marketing',
            'topic' => 'Topic 2',
            'score' => 85,
        ));
        
        $topics = $this->repository->get_all();
        
        $this->assertIsArray($topics);
        $this->assertGreaterThanOrEqual(2, count($topics));
    }
    
    /**
     * Test getting topics with filters.
     */
    public function test_get_all_with_filters() {
        $this->repository->create(array(
            'niche' => 'Marketing',
            'topic' => 'High Score Topic',
            'score' => 95,
        ));
        
        $this->repository->create(array(
            'niche' => 'Marketing',
            'topic' => 'Low Score Topic',
            'score' => 60,
        ));
        
        $topics = $this->repository->get_all(array(
            'niche' => 'Marketing',
            'min_score' => 80,
        ));
        
        $this->assertIsArray($topics);
        $this->assertCount(1, $topics);
        $this->assertEquals('High Score Topic', $topics[0]['topic']);
    }
    
    /**
     * Test getting topics by niche.
     */
    public function test_get_by_niche() {
        $this->repository->create(array(
            'niche' => 'Technology',
            'topic' => 'Tech Topic',
            'score' => 88,
        ));
        
        $this->repository->create(array(
            'niche' => 'Marketing',
            'topic' => 'Marketing Topic',
            'score' => 92,
        ));
        
        $topics = $this->repository->get_by_niche('Technology', 10, 30);
        
        $this->assertIsArray($topics);
        $this->assertCount(1, $topics);
        $this->assertEquals('Tech Topic', $topics[0]['topic']);
    }
    
    /**
     * Test getting top topics.
     */
    public function test_get_top_topics() {
        $this->repository->create(array(
            'niche' => 'Test',
            'topic' => 'High Score',
            'score' => 98,
        ));
        
        $this->repository->create(array(
            'niche' => 'Test',
            'topic' => 'Medium Score',
            'score' => 85,
        ));
        
        $this->repository->create(array(
            'niche' => 'Test',
            'topic' => 'Low Score',
            'score' => 70,
        ));
        
        $top_topics = $this->repository->get_top_topics(2, 7);
        
        $this->assertIsArray($top_topics);
        $this->assertCount(2, $top_topics);
        $this->assertEquals('High Score', $top_topics[0]['topic']);
        $this->assertEquals('Medium Score', $top_topics[1]['topic']);
    }
    
    /**
     * Test searching topics.
     */
    public function test_search_topics() {
        $this->repository->create(array(
            'niche' => 'Technology',
            'topic' => 'Artificial Intelligence in Healthcare',
            'score' => 90,
        ));
        
        $this->repository->create(array(
            'niche' => 'Marketing',
            'topic' => 'SEO Best Practices',
            'score' => 85,
        ));
        
        $results = $this->repository->search('intelligence', 10);
        
        $this->assertIsArray($results);
        $this->assertCount(1, $results);
        $this->assertStringContainsString('Intelligence', $results[0]['topic']);
    }
    
    /**
     * Test updating a topic.
     */
    public function test_update_topic() {
        $topic_id = $this->repository->create(array(
            'niche' => 'Test',
            'topic' => 'Original Topic',
            'score' => 80,
        ));
        
        $result = $this->repository->update($topic_id, array(
            'topic' => 'Updated Topic',
            'score' => 95,
        ));
        
        $this->assertTrue($result);
        
        $topic = $this->repository->get_by_id($topic_id);
        $this->assertEquals('Updated Topic', $topic['topic']);
        $this->assertEquals(95, $topic['score']);
    }
    
    /**
     * Test deleting a topic.
     */
    public function test_delete_topic() {
        $topic_id = $this->repository->create(array(
            'niche' => 'Test',
            'topic' => 'To Delete',
            'score' => 70,
        ));
        
        $result = $this->repository->delete($topic_id);
        
        $this->assertTrue($result);
        
        $topic = $this->repository->get_by_id($topic_id);
        $this->assertNull($topic);
    }
    
    /**
     * Test deleting topics by niche.
     */
    public function test_delete_by_niche() {
        $this->repository->create(array(
            'niche' => 'ToDelete',
            'topic' => 'Topic 1',
            'score' => 80,
        ));
        
        $this->repository->create(array(
            'niche' => 'ToDelete',
            'topic' => 'Topic 2',
            'score' => 85,
        ));
        
        $this->repository->create(array(
            'niche' => 'ToKeep',
            'topic' => 'Topic 3',
            'score' => 90,
        ));
        
        $deleted = $this->repository->delete_by_niche('ToDelete');
        
        $this->assertEquals(2, $deleted);
        
        $remaining = $this->repository->get_by_niche('ToDelete');
        $this->assertEmpty($remaining);
    }
    
    /**
     * Test save research batch.
     */
    public function test_save_research_batch() {
        $topics = array(
            array(
                'topic' => 'Batch Topic 1',
                'score' => 90,
                'reason' => 'Test',
                'keywords' => array('batch', 'test'),
            ),
            array(
                'topic' => 'Batch Topic 2',
                'score' => 85,
                'reason' => 'Test',
                'keywords' => array('batch', 'test2'),
            ),
        );
        
        $saved_count = $this->repository->save_research_batch($topics, 'Batch Test');
        
        $this->assertEquals(2, $saved_count);
        
        $saved_topics = $this->repository->get_by_niche('Batch Test');
        $this->assertCount(2, $saved_topics);
    }
    
    /**
     * Test get statistics.
     */
    public function test_get_stats() {
        $this->repository->create(array(
            'niche' => 'Niche1',
            'topic' => 'Topic 1',
            'score' => 90,
        ));
        
        $this->repository->create(array(
            'niche' => 'Niche2',
            'topic' => 'Topic 2',
            'score' => 80,
        ));
        
        $stats = $this->repository->get_stats();
        
        $this->assertIsArray($stats);
        $this->assertArrayHasKey('total_topics', $stats);
        $this->assertArrayHasKey('niches_count', $stats);
        $this->assertArrayHasKey('avg_score', $stats);
        $this->assertGreaterThanOrEqual(2, $stats['total_topics']);
        $this->assertGreaterThanOrEqual(2, $stats['niches_count']);
    }
    
    /**
     * Test get niche stats.
     */
    public function test_get_niche_stats() {
        $this->repository->create(array(
            'niche' => 'SpecificNiche',
            'topic' => 'Topic 1',
            'score' => 95,
        ));
        
        $this->repository->create(array(
            'niche' => 'SpecificNiche',
            'topic' => 'Topic 2',
            'score' => 85,
        ));
        
        $stats = $this->repository->get_niche_stats('SpecificNiche');
        
        $this->assertIsArray($stats);
        $this->assertEquals(2, $stats['topic_count']);
        $this->assertEquals(90, $stats['avg_score']);
        $this->assertEquals(95, $stats['highest_score']);
    }
    
    /**
     * Test topic exists check.
     */
    public function test_topic_exists() {
        $this->repository->create(array(
            'niche' => 'Test',
            'topic' => 'Existing Topic',
            'score' => 80,
        ));
        
        $exists = $this->repository->topic_exists('Existing Topic', 'Test', 7);
        $this->assertTrue($exists);
        
        $not_exists = $this->repository->topic_exists('Non-existing Topic', 'Test', 7);
        $this->assertFalse($not_exists);
    }
    
    /**
     * Test get niche list.
     */
    public function test_get_niche_list() {
        $this->repository->create(array('niche' => 'Niche A', 'topic' => 'Topic 1', 'score' => 80));
        $this->repository->create(array('niche' => 'Niche A', 'topic' => 'Topic 2', 'score' => 85));
        $this->repository->create(array('niche' => 'Niche B', 'topic' => 'Topic 3', 'score' => 90));
        
        $niches = $this->repository->get_niche_list();
        
        $this->assertIsArray($niches);
        $this->assertGreaterThanOrEqual(2, count($niches));
        
        // Verify structure
        $this->assertArrayHasKey('niche', $niches[0]);
        $this->assertArrayHasKey('count', $niches[0]);
    }
    
    /**
     * Test save_research_batch skips existing topics within 7 days.
     */
    public function test_save_research_batch_skips_existing_topics() {
        // Create an existing topic
        $this->repository->create(array(
            'niche' => 'TestNiche',
            'topic' => 'Existing Topic',
            'score' => 85,
            'researched_at' => current_time('mysql'),
        ));
        
        // Try to save a batch that includes the existing topic
        $topics = array(
            array(
                'topic' => 'Existing Topic',  // This should be skipped
                'score' => 90,
                'reason' => 'Test',
                'keywords' => array('test'),
            ),
            array(
                'topic' => 'New Topic',  // This should be saved
                'score' => 88,
                'reason' => 'Test',
                'keywords' => array('test'),
            ),
        );
        
        $saved_count = $this->repository->save_research_batch($topics, 'TestNiche');
        
        // Only the new topic should be saved
        $this->assertEquals(1, $saved_count);
        
        // Verify only one new topic was added (total should be 2)
        // Using 7 days to match the deduplication window in save_research_batch
        $all_topics = $this->repository->get_by_niche('TestNiche', 20, 7);
        $this->assertCount(2, $all_topics);
    }
    
    /**
     * Test save_research_batch skips duplicates within the same batch.
     */
    public function test_save_research_batch_skips_batch_duplicates() {
        $topics = array(
            array(
                'topic' => 'Duplicate Topic',
                'score' => 90,
                'reason' => 'Test',
                'keywords' => array('test'),
            ),
            array(
                'topic' => 'Duplicate Topic',  // Same as above, should be skipped
                'score' => 85,
                'reason' => 'Test',
                'keywords' => array('test'),
            ),
            array(
                'topic' => 'Unique Topic',
                'score' => 88,
                'reason' => 'Test',
                'keywords' => array('test'),
            ),
        );
        
        $saved_count = $this->repository->save_research_batch($topics, 'DuplicateTest');
        
        // Only 2 unique topics should be saved
        $this->assertEquals(2, $saved_count);
        
        $all_topics = $this->repository->get_by_niche('DuplicateTest');
        $this->assertCount(2, $all_topics);
    }
    
    /**
     * Test save_research_batch returns 0 for empty batch.
     */
    public function test_save_research_batch_empty_batch() {
        $saved_count = $this->repository->save_research_batch(array(), 'EmptyTest');
        $this->assertEquals(0, $saved_count);
    }
    
    /**
     * Test create_bulk inserts multiple topics successfully.
     */
    public function test_create_bulk_success() {
        $topics = array(
            array(
                'niche' => 'BulkTest',
                'topic' => 'Bulk Topic 1',
                'score' => 90,
                'reason' => 'Test reason 1',
                'keywords' => array('bulk', 'test'),
                'researched_at' => current_time('mysql'),
            ),
            array(
                'niche' => 'BulkTest',
                'topic' => 'Bulk Topic 2',
                'score' => 85,
                'opportunity_score' => 77,
                'reason' => 'Test reason 2',
                'keywords' => array('bulk', 'test2'),
                'researched_at' => current_time('mysql'),
            ),
        );

        $result = $this->repository->create_bulk($topics);

        $this->assertTrue($result);

        $saved_topics = $this->repository->get_by_niche('BulkTest');
        $this->assertCount(2, $saved_topics);

        $by_topic = array();
        foreach ($saved_topics as $row) {
            $row              = (array) $row;
            $by_topic[$row['topic']] = $row;
        }
        // No opportunity_score given for Bulk Topic 1 -> defaults to 50.
        $this->assertSame(50, (int) $by_topic['Bulk Topic 1']['opportunity_score']);
        $this->assertSame(77, (int) $by_topic['Bulk Topic 2']['opportunity_score']);
    }
    
    /**
     * Test create_bulk skips entries with missing required fields.
     */
    public function test_create_bulk_skips_invalid_entries() {
        $topics = array(
            array(
                'niche' => 'ValidTest',
                'topic' => 'Valid Topic',
                'score' => 90,
            ),
            array(
                'niche' => 'ValidTest',
                // Missing 'topic' field - should be skipped
                'score' => 85,
            ),
            array(
                // Missing 'niche' field - should be skipped
                'topic' => 'Invalid Topic',
                'score' => 80,
            ),
        );
        
        $result = $this->repository->create_bulk($topics);
        
        $this->assertTrue($result);
        
        $saved_topics = $this->repository->get_by_niche('ValidTest');
        $this->assertCount(1, $saved_topics);
        $this->assertEquals('Valid Topic', $saved_topics[0]['topic']);
    }
    
    /**
     * Test create_bulk returns false for empty array.
     */
    public function test_create_bulk_empty_array() {
        $result = $this->repository->create_bulk(array());
        $this->assertFalse($result);
    }
    
    /**
     * Test delete_bulk deletes multiple topics by ID.
     */
    public function test_delete_bulk_deletes_multiple() {
        $id1 = $this->repository->create(array(
            'niche' => 'DeleteTest',
            'topic' => 'To Delete 1',
            'score' => 80,
        ));
        
        $id2 = $this->repository->create(array(
            'niche' => 'DeleteTest',
            'topic' => 'To Delete 2',
            'score' => 85,
        ));
        
        $id3 = $this->repository->create(array(
            'niche' => 'DeleteTest',
            'topic' => 'To Keep',
            'score' => 90,
        ));
        
        $result = $this->repository->delete_bulk(array($id1, $id2));
        
        $this->assertEquals(2, $result);
        
        // Explicitly pass days parameter for test clarity
        $remaining = $this->repository->get_by_niche('DeleteTest', 20, 1);
        $this->assertCount(1, $remaining);
        $this->assertEquals('To Keep', $remaining[0]['topic']);
    }
    
    /**
     * Test delete_bulk handles invalid/0 IDs by filtering them out.
     */
    public function test_delete_bulk_filters_invalid_ids() {
        $id1 = $this->repository->create(array(
            'niche' => 'FilterTest',
            'topic' => 'To Delete',
            'score' => 80,
        ));
        
        // Pass mix of valid and invalid IDs
        $result = $this->repository->delete_bulk(array($id1, 0, -5, 'invalid'));
        
        $this->assertEquals(1, $result);
        
        $topic = $this->repository->get_by_id($id1);
        $this->assertNull($topic);
    }
    
    /**
     * Test delete_bulk returns 0 for empty array.
     */
    public function test_delete_bulk_empty_array() {
        $result = $this->repository->delete_bulk(array());
        $this->assertEquals(0, $result);
    }
    
    /**
     * Test delete_bulk returns 0 when all IDs are invalid.
     */
    public function test_delete_bulk_all_invalid_ids() {
        $result = $this->repository->delete_bulk(array(0, -1, 'invalid'));
        $this->assertEquals(0, $result);
    }

    /**
     * Test create stores the status field correctly.
     */
    public function test_create_stores_status() {
        $topic_id = $this->repository->create(array(
            'niche'   => 'StatusTest',
            'topic'   => 'Status Topic',
            'score'   => 80,
            'status'  => 'used',
        ));

        $topic = $this->repository->get_by_id($topic_id);
        $this->assertEquals('used', $topic['status']);
    }

    /**
     * Test create defaults status to 'new'.
     */
    public function test_create_defaults_status_to_new() {
        $topic_id = $this->repository->create(array(
            'niche'  => 'StatusTest',
            'topic'  => 'Default Status Topic',
            'score'  => 80,
        ));

        $topic = $this->repository->get_by_id($topic_id);
        $this->assertEquals('new', $topic['status']);
    }

    /**
     * Test update can change the status field.
     */
    public function test_update_status_field() {
        $topic_id = $this->repository->create(array(
            'niche'  => 'StatusTest',
            'topic'  => 'Update Status Topic',
            'score'  => 80,
        ));

        $this->repository->update($topic_id, array('status' => 'scheduled'));

        $topic = $this->repository->get_by_id($topic_id);
        $this->assertEquals('scheduled', $topic['status']);
    }

    /**
     * Test update_status_bulk updates status for multiple topics.
     */
    public function test_update_status_bulk_updates_multiple_topics() {
        $id1 = $this->repository->create(array(
            'niche'  => 'StatusBulk',
            'topic'  => 'Bulk Topic 1',
            'score'  => 80,
            'status' => 'new',
        ));
        $id2 = $this->repository->create(array(
            'niche'  => 'StatusBulk',
            'topic'  => 'Bulk Topic 2',
            'score'  => 85,
            'status' => 'new',
        ));

        $updated = $this->repository->update_status_bulk(array($id1, $id2), 'generated');

        $this->assertEquals(2, $updated);
        $topic1 = $this->repository->get_by_id($id1);
        $topic2 = $this->repository->get_by_id($id2);
        $this->assertEquals('generated', $topic1['status']);
        $this->assertEquals('generated', $topic2['status']);
    }

    /**
     * Test update_status_bulk returns false for invalid status values.
     */
    public function test_update_status_bulk_rejects_invalid_status() {
        $id = $this->repository->create(array(
            'niche'  => 'StatusBulkInvalid',
            'topic'  => 'Bulk Invalid Topic',
            'score'  => 80,
            'status' => 'new',
        ));

        $updated = $this->repository->update_status_bulk(array($id), '');

        $this->assertFalse($updated);

        $topic = $this->repository->get_by_id($id);
        $this->assertEquals('new', $topic['status']);
    }

    /**
     * Test get_all filters by status.
     */
    public function test_get_all_filters_by_status() {
        $this->repository->create(array(
            'niche'  => 'StatusFilter',
            'topic'  => 'New Topic',
            'score'  => 80,
            'status' => 'new',
        ));
        $this->repository->create(array(
            'niche'  => 'StatusFilter',
            'topic'  => 'Used Topic',
            'score'  => 85,
            'status' => 'used',
        ));

        $new_topics = $this->repository->get_all(array('niche' => 'StatusFilter', 'status' => 'new'));
        $this->assertCount(1, $new_topics);
        $this->assertEquals('new', $new_topics[0]['status']);

        $used_topics = $this->repository->get_all(array('niche' => 'StatusFilter', 'status' => 'used'));
        $this->assertCount(1, $used_topics);
        $this->assertEquals('used', $used_topics[0]['status']);
    }

    /**
     * Test save_research_batch deduplication skips pre-existing topics via prefetch.
     */
    public function test_save_research_batch_dedup_via_prefetch() {
        // Pre-insert a topic that should be skipped.
        $this->repository->create(array(
            'niche'         => 'DedupeNiche',
            'topic'         => 'Pre-existing Topic',
            'score'         => 80,
            'researched_at' => current_time('mysql'),
        ));

        $topics = array(
            array('topic' => 'Pre-existing Topic', 'score' => 90, 'reason' => 'dup'),
            array('topic' => 'Brand New Topic',    'score' => 85, 'reason' => 'new'),
        );

        $saved = $this->repository->save_research_batch($topics, 'DedupeNiche');

        // Only the truly new topic should be inserted.
        $this->assertEquals(1, $saved);
        $all = $this->repository->get_by_niche('DedupeNiche', 20, 30);
        $titles = array_column($all, 'topic');
        $this->assertContains('Brand New Topic', $titles);
        $this->assertCount(2, $all); // 1 pre-existing + 1 new
    }

    /**
     * Test generated post counts are grouped by trending topic ID.
     */
    public function test_get_generated_post_counts_returns_grouped_counts() {
        $topic_id_one = $this->repository->create(array(
            'niche' => 'CountNiche',
            'topic' => 'Count Topic 1',
            'score' => 80,
        ));
        $topic_id_two = $this->repository->create(array(
            'niche' => 'CountNiche',
            'topic' => 'Count Topic 2',
            'score' => 85,
        ));

        $post_id_one = self::factory()->post->create(array('post_status' => 'draft'));
        $post_id_two = self::factory()->post->create(array('post_status' => 'publish'));

        add_post_meta($post_id_one, '_aips_trending_topic_id', $topic_id_one);
        add_post_meta($post_id_two, '_aips_trending_topic_id', $topic_id_one);

        $counts = $this->repository->get_generated_post_counts(array($topic_id_one, $topic_id_two));

        $this->assertArrayHasKey($topic_id_one, $counts);
        $this->assertEquals(2, $counts[$topic_id_one]);
        $this->assertArrayNotHasKey($topic_id_two, $counts);
    }

    /**
     * Test generated posts lookup returns linked posts for a topic.
     */
    public function test_get_generated_posts_by_topic_id_returns_linked_posts() {
        $topic_id = $this->repository->create(array(
            'niche' => 'PostListNiche',
            'topic' => 'Post List Topic',
            'score' => 80,
        ));

        $post_id = self::factory()->post->create(array(
            'post_title' => 'Linked Trending Topic Post',
            'post_status' => 'draft',
        ));

        add_post_meta($post_id, '_aips_trending_topic_id', $topic_id);

        $posts = $this->repository->get_generated_posts_by_topic_id($topic_id);

        $this->assertNotEmpty($posts);
        $this->assertEquals($post_id, (int) $posts[0]['post_id']);
        $this->assertEquals('Linked Trending Topic Post', $posts[0]['post_title']);
    }
}

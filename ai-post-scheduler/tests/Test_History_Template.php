<?php
/**
 * Test case for History Template Variable Handling
 *
 * Tests that the history.php template correctly handles the variables
 * AIPS_History_Page passes, and the History renderer, modal builder and
 * controller behavior the page relies on.
 */

class Test_History_Template extends WP_UnitTestCase {

    /** @var AIPS_History_Renderer */
    private $renderer;

    /** @var AIPS_History_Modal_Builder */
    private $modal_builder;

    public function setUp(): void {
        parent::setUp();
        $this->renderer      = new AIPS_History_Renderer();
        $this->modal_builder = new AIPS_History_Modal_Builder();
    }

    public function tearDown(): void {
        $_POST = array();
        $_GET = array();
        $_REQUEST = array();
        wp_set_current_user(0);

        parent::tearDown();
    }

    private function capture_ajax_response(callable $callable) {
        ob_start();

        try {
            $callable();
        } catch (WPAjaxDieContinueException $e) {
            // Expected.
        } catch (WPAjaxDieStopException $e) {
            // Expected.
        }

        $output = trim((string) ob_get_clean());
        if ($output === '') {
            return null;
        }

        return json_decode(strtok($output, "\r\n"), true);
    }

    /**
     * Test that the template works when only $history_renderer is passed
     */
    public function test_history_template_renders_with_only_renderer() {
        // Setup: Pass only $history_renderer; $history and $stats fall back to defaults
        $history_renderer = $this->renderer;
        
        // Capture output
        ob_start();
        
        // Include the template - should work with just $history_renderer
        try {
            include AIPS_PLUGIN_DIR . 'templates/admin/history.php';
            $output = ob_get_clean();
            
            // If we got here without an exception, the fix works
            $this->assertIsString($output);
            
            // Check that the output contains expected elements
            $this->assertStringContainsString('aips-content-panel', $output);
            
        } catch (Throwable $e) {
            ob_end_clean();
            $this->fail('Template threw an error with only $history_renderer: ' . $e->getMessage());
        }
    }

    /**
     * Test that the template works normally when variables are correct
     */
    public function test_history_template_with_correct_variables() {
        // Setup: Use correct variable types (as passed by AIPS_History_Page::render())
        $history_renderer = $this->renderer;
        $history = array(
            'items' => array(),
            'total' => 0,
            'pages' => 1,
            'current_page' => 1
        );
        $stats = array(
            'total' => 0,
            'completed' => 0,
            'failed' => 0,
            'success_rate' => 0
        );
        
        // Capture output
        ob_start();
        
        try {
            include AIPS_PLUGIN_DIR . 'templates/admin/history.php';
            $output = ob_get_clean();
            
            // Check that the output is generated
            $this->assertIsString($output);
            $this->assertStringContainsString('aips-content-panel', $output);
            
        } catch (Throwable $e) {
            ob_end_clean();
            $this->fail('Template threw an error with correct variables: ' . $e->getMessage());
        }
    }

    /**
     * Test that the template can handle $history as an object that provides get_history()
     */
    public function test_history_template_handles_history_as_object() {
        // Setup: Pass $history_renderer and $history as an object with get_history()
        $history_renderer = $this->renderer;
        $history = new AIPS_History_Repository();
        
        // Capture output
        ob_start();
        
        try {
            include AIPS_PLUGIN_DIR . 'templates/admin/history.php';
            $output = ob_get_clean();
            
            // If we got here without an exception, it works
            $this->assertIsString($output);
            $this->assertStringContainsString('aips-content-panel', $output);
            
        } catch (Throwable $e) {
            ob_end_clean();
            $this->fail('Template threw an error when $history is an object: ' . $e->getMessage());
        }
    }

    /**
     * Test that Unix timestamps are formatted directly (not via strtotime string parsing).
     */
    public function test_prepare_items_for_display_formats_unix_timestamp_created_at() {
        $timestamp = current_time('timestamp', true) - HOUR_IN_SECONDS;
        $item = (object) array(
            'created_at' => (string) $timestamp,
        );
        $items = array($item);

        $this->renderer->prepare_items_for_display($items);

        $format = get_option('date_format') . ' ' . get_option('time_format');
        $expected = AIPS_DateTime::fromTimestamp($timestamp)->toDisplay($format);

        $this->assertSame($expected, $items[0]->formatted_date);
    }

    public function test_content_indexing_summary_reads_nested_log_metrics() {
        $container = array(
            'creation_method' => 'content_indexing',
            'template_name'   => '',
            'status'          => 'completed',
        );
        $logs = array(
            array(
                'details' => array(
                    'input' => array(
                        'dimensions'          => 1536,
                        'relationships_saved' => 0,
                    ),
                ),
            ),
        );

        $summary = (new AIPS_History_Run_Summary_Analyzer())->analyze($container, $logs);

        $this->assertSame(
            'Generated 1536-dimension vector; Recomputed related posts',
            $summary['what_changed']
        );
    }

    public function test_ajax_reload_history_response_includes_timeline_html() {
        $admin_user_id = $this->factory->user->create(array('role' => 'administrator'));
        wp_set_current_user($admin_user_id);

        $repository = new class extends AIPS_History_Repository {
            public function get_history($args = array()) {
                return array(
                    'items' => array(),
                    'total' => 0,
                    'pages' => 1,
                    'current_page' => isset($args['page']) ? (int) $args['page'] : 1,
                );
            }
        };

        $analytics = new class extends AIPS_History_Analytics_Repository {
            public function get_stats($filters = array()) {
                return array(
                    'total' => 0,
                    'completed' => 0,
                    'failed' => 0,
                    'success_rate' => 0,
                );
            }
        };

        $history = new AIPS_History_Controller($repository, $analytics);

        $_POST = array(
            'nonce' => wp_create_nonce('aips_ajax_nonce'),
            'paged' => 1,
        );
        $_REQUEST = $_POST;

        $response = $this->capture_ajax_response(array($history, 'ajax_reload_history'));

        $this->assertIsArray($response);
        $this->assertTrue($response['success']);
        $this->assertArrayHasKey('timeline_html', $response['data']);
        $this->assertIsString($response['data']['timeline_html']);
    }

    public function test_get_timeline_group_label_uses_site_timezone_day_boundaries() {
        $original_timezone = get_option('timezone_string');
        update_option('timezone_string', 'America/New_York');

        try {
            $now_timestamp = strtotime('2026-06-06 02:00:00 UTC');
            $item_timestamp = strtotime('2026-06-05 23:30:00 UTC');

            $this->assertSame(
                'Today',
                $this->renderer->get_timeline_group_label($item_timestamp, $now_timestamp)
            );
        } finally {
            update_option('timezone_string', $original_timezone);
        }
    }

    public function test_get_timeline_group_label_returns_expected_ranges() {
        $original_timezone = get_option('timezone_string');
        update_option('timezone_string', 'UTC');

        try {
            $now_timestamp = strtotime('2026-06-20 12:00:00 UTC');

            $this->assertSame(
                'Yesterday',
                $this->renderer->get_timeline_group_label(strtotime('2026-06-19 08:00:00 UTC'), $now_timestamp)
            );
            $this->assertSame(
                'In the last week',
                $this->renderer->get_timeline_group_label(strtotime('2026-06-17 12:00:00 UTC'), $now_timestamp)
            );
            $this->assertSame(
                'In the last month',
                $this->renderer->get_timeline_group_label(strtotime('2026-06-01 12:00:00 UTC'), $now_timestamp)
            );
            $this->assertSame(
                'Older',
                $this->renderer->get_timeline_group_label(strtotime('2026-04-01 12:00:00 UTC'), $now_timestamp)
            );
        } finally {
            update_option('timezone_string', $original_timezone);
        }
    }

    public function test_history_modal_header_actions_and_status_label_format() {
        $admin_user_id = $this->factory->user->create(array('role' => 'administrator'));
        wp_set_current_user($admin_user_id);

        $post_id = $this->factory->post->create(array(
            'post_title'  => 'Test Modal Post',
            'post_status' => 'publish',
        ));

        $history_item = (object) array(
            'id'              => 5983,
            'post_id'         => $post_id,
            'status'          => 'completed',
            'generated_title' => 'Test Modal Post',
            'creation_method' => 'scheduled',
            'actor_type'      => 'system',
            'created_at'      => '2026-11-24 11:11:00',
            'completed_at'    => '2026-11-24 11:12:37',
            'correlation_id'  => '5cea4672-f547-459f-b3dd-10ed6f91a6a7',
            'log'             => array(
                (object) array(
                    'id'              => 1,
                    'history_type_id' => 8,
                    'timestamp'       => '2026-11-24 11:11:00',
                    'details'         => wp_json_encode(array(
                        'log_subtype' => 'trigger_method',
                        'message'     => 'Triggered automatically by a scheduled run',
                    )),
                ),
                (object) array(
                    'id'              => 2,
                    'history_type_id' => AIPS_History_Type::AI_REQUEST,
                    'timestamp'       => '2026-11-24 11:11:10',
                    'details'         => wp_json_encode(array(
                        'log_subtype' => 'ai_request',
                        'message'     => 'Requesting AI generation for content',
                        'context'     => array('component' => 'post_content'),
                    )),
                ),
                (object) array(
                    'id'              => 3,
                    'history_type_id' => AIPS_History_Type::AI_RESPONSE,
                    'timestamp'       => '2026-11-24 11:12:00',
                    'details'         => wp_json_encode(array(
                        'log_subtype' => 'ai_response',
                        'message'     => 'Post title generated successfully',
                        'context'     => array('component' => 'post_title'),
                    )),
                ),
            ),
        );

        $modal_view = $this->modal_builder->prepare_history_modal_view_data($history_item, true);

        $container = $modal_view['container'];
        $this->assertSame('completed', $container['status']);
        $this->assertSame('Completed', $container['status_label']);
        $this->assertArrayNotHasKey('diagnostic_text', $container);
        $this->assertSame(1, $container['ai_request_count']);
        $this->assertSame(1, $container['run_metrics']['ai_requests']);
        $this->assertSame(1, $container['run_metrics']['ai_responses']);

        // Header actions must be ordered: View Post (no post ID suffix), AI Edit, Edit, each with a dashicon.
        $actions = $container['header_actions'];
        $this->assertCount(3, $actions);
        $this->assertSame('View Post', $actions[0]['label']);
        $this->assertSame('dashicons-external', $actions[0]['icon']);
        $this->assertSame('AI Edit', $actions[1]['label']);
        $this->assertSame('dashicons-update', $actions[1]['icon']);
        $this->assertSame('Edit', $actions[2]['label']);
        $this->assertSame('dashicons-edit', $actions[2]['icon']);

        // Completed timestamp should be grouped into summary_meta alongside Created and Duration.
        $meta_labels = array_column($container['summary_meta'], 'label');
        $this->assertContains('Created', $meta_labels);
        $this->assertContains('Completed', $meta_labels);
        $this->assertContains('Duration', $meta_labels);

        $card_labels = array_column($container['detail_cards'], 'label');
        $this->assertNotContains('Completed', $card_labels);

        // Render modal content partial and verify Technical tab badge, AI Calls badge/collapsed cards, & table headers.
        $display_logs  = $modal_view['display_logs'];
        $filter_counts = $modal_view['filter_counts'];
        $timeline_data = $modal_view['timeline_data'];

        ob_start();
        include AIPS_PLUGIN_DIR . 'templates/partials/history-modal-content.php';
        $html = (string) ob_get_clean();

        // AI Calls tab shows 1 actual AI Request sent, and Technical tab shows 3 display logs.
        $this->assertStringContainsString('<span class="aips-history-tab-badge">1</span>', $html);
        $this->assertStringContainsString('<span class="aips-history-tab-badge">3</span>', $html);
        $this->assertStringContainsString('1 AI Request Sent', $html);
        $this->assertStringContainsString('aips-history-overview-metrics', $html);
        $this->assertStringContainsString('aips-overview-milestones', $html);
        $this->assertStringContainsString('aips-history-log-type-cell', $html);
        $this->assertStringNotContainsString('<details open>', $html);
        $this->assertStringContainsString('<th class="aips-history-col-timestamp">Date &amp; Time</th>', $html);
        $this->assertStringNotContainsString('aips-history-advanced-details-heading', $html);
        $this->assertStringNotContainsString('aips-history-col-logtype', $html);
        $this->assertStringNotContainsString('aips-history-log-type-code', $html);
    }

    public function test_history_timeline_warning_matches_numeric_type_ids() {
        $history_item = (object) array(
            'id'              => 7001,
            'post_id'         => 0,
            'status'          => 'completed',
            'generated_title' => 'Warning run',
            'creation_method' => 'scheduled',
            'created_at'      => '2026-11-24 11:11:00',
            'completed_at'    => '2026-11-24 11:12:00',
            'log'             => array(
                (object) array(
                    'id'              => 1,
                    'history_type_id' => AIPS_History_Type::WARNING,
                    'timestamp'       => '2026-11-24 11:11:30',
                    'details'         => wp_json_encode(array(
                        'message' => 'Model returned a truncated excerpt',
                    )),
                ),
            ),
        );

        $modal_view = $this->modal_builder->prepare_history_modal_view_data($history_item, true);

        $this->assertSame('Model returned a truncated excerpt', $modal_view['timeline_data']['warning_text']);
        $this->assertContains((string) AIPS_History_Type::WARNING, $modal_view['display_logs'][0]['type_ids']);
    }

	public function test_lazy_history_only_hydrates_visible_rows_and_expands_in_order() {
		global $wpdb;
		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));
		$ids = array();
		foreach (array('scheduled', 'scheduled', 'manual_ui') as $index => $method) {
			$wpdb->insert($wpdb->prefix . 'aips_history', array(
				'uuid' => wp_generate_uuid4(), 'post_type' => 'lazy_history', 'record_kind' => 'generation',
				'creation_method' => $method, 'template_id' => 1, 'status' => 'completed',
				'created_at' => 300 - $index, 'generated_title' => 'Lazy title ' . $index,
			));
			$ids[] = (int) $wpdb->insert_id;
		}
		$repo = new AIPS_History_Repository();
		$args = array('fields' => 'list', 'post_type' => 'lazy_history', 'collapse' => true, 'lazy_groups' => true);
		$queries = array();
		$track = static function ($sql) use (&$queries) {
			if (str_contains($sql, 'GROUP_CONCAT(details')) {
				$queries[] = $sql;
			}
			return $sql;
		};
		add_filter('query', $track);
		try {
			$first = $repo->get_history($args + array('per_page' => 1));
			$this->assertSame(2, $first['total_entries']);
			$this->assertSame(array(), $queries);
			$page = $repo->get_history($args);
			$this->assertCount(1, $queries);
			$this->assertStringContainsString('history_id IN (' . $ids[2] . ')', $queries[0]);
		} finally {
			remove_filter('query', $track);
		}
		$this->assertFalse(isset($page['items'][0]->generated_title));
		$this->renderer->prepare_items_for_display($page['items']);
		$html = $this->renderer->render_table_rows_html($page['items'], '', 0, true);
		$this->assertStringContainsString('data-ids="' . $ids[0] . ',' . $ids[1] . '"', $html);
		$this->assertStringNotContainsString('aips-history-group-child', $html);
		$this->assertStringContainsString('Lazy title 2', $html);
		$this->assertStringNotContainsString('Lazy title 0', $html);

		$controller = new AIPS_History_Controller($repo);
		$_REQUEST = $_POST = array('nonce' => wp_create_nonce('aips_ajax_nonce'), 'post_type' => 'lazy_history', 'lazy_groups' => 'true');
		$reload = $this->capture_ajax_response(array($controller, 'ajax_reload_history'));
		$this->assertTrue($reload['success']);
		$this->assertSame('', $reload['data']['timeline_html']);
		$this->assertStringContainsString('aips-history-group-header', $reload['data']['items_html']);
		$this->assertStringNotContainsString('aips-history-group-child', $reload['data']['items_html']);
		$_REQUEST['lazy_groups'] = $_POST['lazy_groups'] = 'false';
		$legacy = $this->capture_ajax_response(array($controller, 'ajax_reload_history'));
		$this->assertStringContainsString('aips-history-group-child', $legacy['data']['items_html']);
		$_REQUEST = $_POST = array('nonce' => wp_create_nonce('aips_ajax_nonce'),
			'group_id' => 'grp_1_' . $ids[1], 'ids' => $ids[1] . ',' . $ids[0]);
		$response = $this->capture_ajax_response(array($controller, 'ajax_load_history_group'));
		$this->assertTrue($response['success']);
		$children = $response['data']['items_html'];
		$this->assertSame(2, substr_count($children, 'aips-history-group-child'));
		$this->assertStringContainsString('Lazy title 1', $children);
		$this->assertStringContainsString('Lazy title 0', $children);
		$this->assertLessThan(strpos($children, 'Lazy title 0'), strpos($children, 'Lazy title 1'));
		$this->assertStringNotContainsString('Lazy title 2', $children);

		$_REQUEST = $_POST = array('nonce' => wp_create_nonce('aips_ajax_nonce'), 'ids_csv' => implode(',', $ids));
		$this->assertTrue($this->capture_ajax_response(array($controller, 'ajax_bulk_delete_history'))['success']);
		$this->assertSame(array(), $repo->get_list_rows($ids));
	}

	public function test_history_group_rejects_invalid_stale_and_unauthorized_requests() {
		$controller = new AIPS_History_Controller();
		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));
		foreach (array(array(), '1', '1,1', '1,-2', '2,1', '1,999999999', implode(',', range(1, 51))) as $ids) {
			$_REQUEST = $_POST = array('nonce' => wp_create_nonce('aips_ajax_nonce'), 'group_id' => 'grp_1_1', 'ids' => $ids);
			$this->assertFalse($this->capture_ajax_response(array($controller, 'ajax_load_history_group'))['success']);
		}
		foreach (array('administrator', 'subscriber') as $role) {
			wp_set_current_user(self::factory()->user->create(array('role' => $role)));
			$_REQUEST = $_POST = array('nonce' => $role === 'subscriber' ? wp_create_nonce('aips_ajax_nonce') : 'invalid',
				'group_id' => 'grp_1_1', 'ids' => '1,2');
			$this->assertFalse($this->capture_ajax_response(array($controller, 'ajax_load_history_group'))['success']);
		}
	}

	public function test_history_provider_error_falls_back_to_empty_list() {
		$history_renderer = $this->renderer;
		$history = new class {
			public function get_history( array $args ) {
				return new WP_Error( 'history_unavailable' );
			}
		};

		ob_start();
		try {
			include AIPS_PLUGIN_DIR . 'templates/admin/history.php';
			$this->assertSame( array(), $items );
			$this->assertSame( 0, $total_items );
		} finally {
			ob_end_clean();
		}
	}

	public function test_history_post_batch_boundary_with_missing_posts() {
		global $wpdb;
		$items = array();
		$base = $this->history_row_defaults();
		foreach ( range( 1, 501 ) as $id ) {
			$items[] = (object) array_merge( $base, array( 'id' => $id, 'post_id' => 900000000 + $id ) );
		}

		$count = 0;
		$track = static function ( $sql ) use ( &$count, $wpdb ) {
			if ( str_contains( $sql, "FROM {$wpdb->posts} " ) ) {
				$count++;
			}
			return $sql;
		};
		add_filter( 'query', $track );
		try {
			foreach ( array( 499 => 1, 500 => 1, 501 => 2 ) as $size => $expected ) {
				$count = 0;
				$html = $this->renderer->render_table_rows_html( array_slice( $items, 0, $size ) );
				$this->assertSame( $expected, $count );
				$this->assertStringNotContainsString( 'action=edit', $html );
			}
		} finally {
			remove_filter( 'query', $track );
		}
	}

	public function test_history_batches_edit_links_and_skips_missing_posts() {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$ids = self::factory()->post->create_many( 12 );
		$items = array();
		foreach ( array_merge( $ids, array( $ids[0], 999999999, 999999999 ) ) as $index => $id ) {
			wp_cache_delete( $id, 'posts' );
			$items[] = (object) array_merge( $this->history_row_defaults(), array( 'id' => $index + 1, 'post_id' => $id ) );
		}

		$queries = array();
		$track = static function ( $sql ) use ( &$queries, $wpdb ) {
			if ( str_contains( $sql, "FROM {$wpdb->posts} " ) ) {
				$queries[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $track );
		try {
			$html = ( new AIPS_History_Renderer() )->render_table_rows_html( $items );
		} finally {
			remove_filter( 'query', $track );
		}
		$this->assertCount( 1, $queries );
		$this->assertSame( 26, substr_count( $html, 'action=edit' ) );
		wp_set_current_user( 0 );
		$this->assertStringNotContainsString( 'action=edit', ( new AIPS_History_Renderer() )->render_table_rows_html( $items, 'failed' ) );
	}

	private function history_row_defaults() {
        $now = AIPS_DateTime::now()->timestamp();
        return array(
            'id'               => 10,
            'post_id'          => 0,
            'post_type'        => 'post',
            'template_id'      => 0,
            'template_name'    => '',
            'author_id'        => 0,
            'topic_id'         => 0,
            'status'           => 'failed',
            'effective_status' => 'failed',
            'generated_title'  => 'Test Item',
            'prompt'           => '',
            'creation_method'  => 'manual',
            'created_at'       => $now,
            'last_activity_at' => $now,
            'error_count'      => 0,
            'warning_count'    => 0,
            'ai_call_count'    => 0,
            'duration_label'   => '',
            'latest_message'   => '',
            'relative_date'    => 'now',
            'formatted_date'   => 'now',
        );
	}

    public function test_history_row_shows_retry_button_for_partial_and_author_topic_rows() {
        $base = $this->history_row_defaults();
        $render = static function ( $item ) {
            ob_start();
            include AIPS_PLUGIN_DIR . 'templates/partials/history-row.php';
            return (string) ob_get_clean();
        };

        // 1. Failed author-topic row (template_id = 0, author_id + topic_id set) -> Retry visible.
        $author_failed = $render( (object) array_merge( $base, array( 'author_id' => 3, 'topic_id' => 7 ) ) );
        $this->assertStringContainsString( 'aips-retry-generation', $author_failed );

        // 2. Partial row with post_id -> Retry visible.
        $partial_with_post = $render( (object) array_merge( $base, array( 'status' => 'partial', 'effective_status' => 'partial', 'post_id' => 55 ) ) );
        $this->assertStringContainsString( 'aips-retry-generation', $partial_with_post );

        // 3. Failed row with neither template_id nor author+topic -> Retry hidden.
        $unrecoverable_failed = $render( (object) $base );
        $this->assertStringNotContainsString( 'aips-retry-generation', $unrecoverable_failed );
    }

    public function test_ajax_retry_generation_returns_error_on_incomplete_repair_and_sets_trigger_context() {
        $admin_user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin_user_id );

        $post_id = $this->factory->post->create( array(
            'post_title'  => 'Partial Post',
            'post_status' => 'draft',
        ) );

        $history_repo = new AIPS_History_Repository();
        $partial_history_id = $history_repo->create( array(
            'post_id'         => $post_id,
            'creation_method' => 'manual',
            'status'          => 'partial',
            'record_kind'     => 'generation',
        ) );

        $mock_repair = $this->createMock( AIPS_Partial_Generation_Repair_Service::class );
        $mock_repair->expects( $this->once() )
            ->method( 'repair' )
            ->with( $post_id, true )
            ->willReturn( array(
                'status'   => AIPS_Partial_Generation_Repair_Service::STATE_PARTIAL_RETRYABLE,
                'repaired' => array(),
                'errors'   => array( 'post_title' => 'Title regeneration failed' ),
            ) );

        $history = new AIPS_History_Controller( null, null, null, null, null, new AIPS_History_Retry_Service( $mock_repair ) );

        $_POST = array(
            'nonce'      => wp_create_nonce( 'aips_ajax_nonce' ),
            'history_id' => $partial_history_id,
        );
        $_REQUEST = $_POST;

        // Even with META_GENERATION_INCOMPLETE unset, status === 'partial' triggers repair(), and non-complete status returns error.
        $resp = $this->capture_ajax_response( array( $history, 'ajax_retry_generation' ) );
        $this->assertIsArray( $resp );
        $this->assertFalse( $resp['success'] );
        $this->assertSame( 'Title regeneration failed', $resp['data']['message'] );
        $this->assertSame( AIPS_Partial_Generation_Repair_Service::STATE_PARTIAL_RETRYABLE, $resp['data']['status'] );

        // Now test rebuilt context retry sets trigger_context on AIPS_Topic_Context.
        $failed_history_id = $history_repo->create( array(
            'author_id'       => 2,
            'topic_id'        => 9,
            'creation_method' => 'author_post_gen',
            'status'          => 'failed',
            'record_kind'     => 'generation',
        ) );

        $topic_ctx = new AIPS_Topic_Context(
            (object) array( 'id' => 2, 'name' => 'Author', 'field_niche' => 'Tech' ),
            (object) array( 'id' => 9, 'topic_title' => 'Testing Trigger Context' )
        );

        $mock_regen = $this->createMock( AIPS_Component_Regeneration_Service::class );
        $mock_regen->method( 'get_generation_context' )->with( $failed_history_id )->willReturn( array(
            'generation_context' => $topic_ctx,
        ) );

        $mock_gen = $this->createMock( AIPS_Generator::class );
        $mock_gen->expects( $this->once() )
            ->method( 'generate_post' )
            ->with( $this->callback( function ( $ctx ) use ( $failed_history_id ) {
                $tc = $ctx->get_trigger_context();
                return isset( $tc['detail'] ) && false !== strpos( $tc['detail'], '#' . $failed_history_id );
            } ) )
            ->willReturn( 777 );

        $retry_history = new AIPS_History_Controller( null, null, null, null, null, new AIPS_History_Retry_Service( null, $mock_regen, $mock_gen ) );

        $_POST = array(
            'nonce'      => wp_create_nonce( 'aips_ajax_nonce' ),
            'history_id' => $failed_history_id,
        );
        $_REQUEST = $_POST;

        $retry_resp = $this->capture_ajax_response( array( $retry_history, 'ajax_retry_generation' ) );
        $this->assertTrue( $retry_resp['success'] );
        $this->assertSame( 777, $retry_resp['data']['post_id'] );
    }
}

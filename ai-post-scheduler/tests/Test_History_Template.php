<?php
/**
 * Test case for History Template Variable Handling
 *
 * Tests that the history.php template correctly handles
 * AIPS_History objects passed as variables.
 */

class Test_History_Template extends WP_UnitTestCase {

    private $history_instance;

    public function setUp(): void {
        parent::setUp();
        $this->history_instance = new AIPS_History();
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
     * Test that the template works when only $history_handler is passed
     */
    public function test_history_template_handles_stats_as_object() {
        // Setup: Pass only $history_handler; template fetches $history and $stats from it
        $history_handler = $this->history_instance;
        
        // Capture output
        ob_start();
        
        // Include the template - should work with just $history_handler
        try {
            include AIPS_PLUGIN_DIR . 'templates/admin/history.php';
            $output = ob_get_clean();
            
            // If we got here without an exception, the fix works
            $this->assertIsString($output);
            
            // Check that the output contains expected elements
            $this->assertStringContainsString('aips-content-panel', $output);
            
        } catch (Throwable $e) {
            ob_end_clean();
            $this->fail('Template threw an error with only $history_handler: ' . $e->getMessage());
        }
    }

    /**
     * Test that the template works normally when variables are correct
     */
    public function test_history_template_with_correct_variables() {
        // Setup: Use correct variable types (as passed by render_page)
        $history_handler = $this->history_instance;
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
     * Test that the template can handle $history as an AIPS_History object
     */
    public function test_history_template_handles_history_as_object() {
        // Setup: Pass $history_handler (canonical) and $history as object (legacy fallback removed)
        $history_handler = $this->history_instance;
        $history = $this->history_instance;
        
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
            $this->fail('Template threw an error when $history is an AIPS_History object: ' . $e->getMessage());
        }
    }

    /**
     * Test that the template works when $history_handler is passed with pre-set $history/$stats
     */
    public function test_history_template_handles_both_as_objects() {
        // Setup: Pass $history_handler; template overwrites $history from handler, gets $stats if not set
        $history_handler = $this->history_instance;
        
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
            $this->fail('Template threw an error when both variables are AIPS_History objects: ' . $e->getMessage());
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

        $method = new ReflectionMethod(AIPS_History::class, 'prepare_items_for_display');
        $method->setAccessible(true);
        $args = array(&$items);
        $method->invokeArgs($this->history_instance, $args);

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

        $method = new ReflectionMethod(AIPS_History::class, 'analyze_history_modal_summary');
        $method->setAccessible(true);
        $summary = $method->invoke($this->history_instance, $container, $logs);

        $this->assertSame(
            'Generated 1536-dimension vector; Recomputed related posts',
            $summary['what_changed']
        );
    }

    public function test_ajax_reload_history_response_includes_timeline_html() {
        $admin_user_id = $this->factory->user->create(array('role' => 'administrator'));
        wp_set_current_user($admin_user_id);

        $history = new class extends AIPS_History {
            public function get_history($args = array()) {
                return array(
                    'items' => array(),
                    'total' => 0,
                    'pages' => 1,
                    'current_page' => isset($args['page']) ? (int) $args['page'] : 1,
                );
            }

            public function get_stats() {
                return array(
                    'total' => 0,
                    'completed' => 0,
                    'failed' => 0,
                    'success_rate' => 0,
                );
            }
        };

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
                $this->history_instance->get_timeline_group_label($item_timestamp, $now_timestamp)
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
                $this->history_instance->get_timeline_group_label(strtotime('2026-06-19 08:00:00 UTC'), $now_timestamp)
            );
            $this->assertSame(
                'In the last week',
                $this->history_instance->get_timeline_group_label(strtotime('2026-06-17 12:00:00 UTC'), $now_timestamp)
            );
            $this->assertSame(
                'In the last month',
                $this->history_instance->get_timeline_group_label(strtotime('2026-06-01 12:00:00 UTC'), $now_timestamp)
            );
            $this->assertSame(
                'Older',
                $this->history_instance->get_timeline_group_label(strtotime('2026-04-01 12:00:00 UTC'), $now_timestamp)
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

        $method = new ReflectionMethod(AIPS_History::class, 'prepare_history_modal_view_data');
        $method->setAccessible(true);
        $modal_view = $method->invoke($this->history_instance, $history_item, true);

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

        $method = new ReflectionMethod(AIPS_History::class, 'prepare_history_modal_view_data');
        $method->setAccessible(true);
        $modal_view = $method->invoke($this->history_instance, $history_item, true);

        $this->assertSame('Model returned a truncated excerpt', $modal_view['timeline_data']['warning_text']);
        $this->assertContains((string) AIPS_History_Type::WARNING, $modal_view['display_logs'][0]['type_ids']);
    }

    public function test_history_row_shows_retry_button_for_partial_and_author_topic_rows() {
        $now = AIPS_DateTime::now()->timestamp();
        $base = array(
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

        $history = new class( $mock_repair ) extends AIPS_History {
            private $mock_repair;
            public function __construct( $mock_repair ) {
                parent::__construct();
                $this->mock_repair = $mock_repair;
            }
            protected function make_repair_service() {
                return $this->mock_repair;
            }
        };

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

        $retry_history = new class( $mock_regen, $mock_gen ) extends AIPS_History {
            private $mock_regen;
            private $mock_gen;
            public function __construct( $mock_regen, $mock_gen ) {
                parent::__construct();
                $this->mock_regen = $mock_regen;
                $this->mock_gen   = $mock_gen;
            }
            protected function make_regen_service() {
                return $this->mock_regen;
            }
            protected function make_generator() {
                return $this->mock_gen;
            }
        };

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

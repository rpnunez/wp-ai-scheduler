<?php
/**
 * Tests for Stress Test request hardening.
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

class AIPS_Test_Stress_Logger implements AIPS_Logger_Interface {
    public function log($message, $level = 'info', $context = array()) {}
    public function addSeparator($text) {}
}

class AIPS_Test_Stress_AI_Service implements AIPS_AI_Service_Interface {
    public $json_options = array();

    public function is_available() {
        return true;
    }

    public function generate_text($prompt, $options = array()) {
        return 'Generated text value for stress test.';
    }

    public function generate_image($prompt, $options = array()) {
        return new WP_Error('image_unsupported', 'Image generation is not stubbed.');
    }

    public function generate_embedding($text, $options = array()) {
        return array_fill(0, 768, 0.05);
    }

    public function supports_embeddings() {
        return true;
    }

    public function supports_conversation() {
        return false;
    }

    public function clear_call_log() {}

    public function generate_json($prompt, $options = array()) {
        $this->json_options = $options;

        return array('topics' => array('One', 'Two', 'Three'));
    }

    public function get_call_log() {
        return array(
            array(
                'type'      => 'json',
                'timestamp' => '2026-08-07T00:00:00+00:00',
                'request'   => array('prompt' => 'prompt', 'options' => $this->json_options),
                'response'  => array('success' => true, 'content' => '{"topics":["One","Two","Three"]}'),
            ),
        );
    }
}

/**
 * AI service stub whose generate_json returns a value for every integration
 * field key the meta cases use, so the write-back path can be exercised.
 */
class AIPS_Test_Stress_Meta_AI_Service implements AIPS_AI_Service_Interface {
    public function is_available() {
        return true;
    }

    public function generate_image($prompt, $options = array()) {
        return new WP_Error('image_unsupported', 'Image generation is not stubbed.');
    }

    public function supports_embeddings() {
        return true;
    }

    public function supports_conversation() {
        return false;
    }

    public function clear_call_log() {}

    public function generate_json($prompt, $options = array()) {
        return array(
            'topics'                     => array(
                array('topic' => 'AI in Healthcare', 'category' => 'Tech', 'angle' => 'Practical Guide'),
                array('topic' => 'Quantum Computing', 'category' => 'Science', 'angle' => 'Deep Dive'),
            ),
            'categories'                 => array('Technology', 'Innovation'),
            'tags'                       => array('AI', 'Automation', 'WordPress'),
            'aips_stress_summary'        => 'A concise generated summary.',
            'aips_stress_headline'       => 'A Generated Headline',
            'aips_stress_cta'            => 'Read more today',
            'aips_stress_keywords'       => 'alpha, beta, gamma',
            'aips_stress_page_subtitle'  => 'A Generated Page Subtitle',
            'aips_stress_page_overview'  => 'A detailed overview of the page.',
            'aips_stress_page_details'   => 'Key details about the page content.',
            'aips_stress_page_cta'       => 'Get started now',
            'aips_stress_score'          => '9.2',
            'aips_stress_deep_summary'   => 'A comprehensive two-paragraph summary.',
            'aips_stress_specs_table'    => '<table><tr><td>Spec</td><td>Value</td></tr></table>',
        );
    }

    public function generate_text($prompt, $options = array()) {
        return 'Generated text value for stress test.';
    }

    public function generate_embedding($text, $params = array()) {
        return array_fill(0, 768, 0.05);
    }

    public function get_call_log() {
        return array(
            array(
                'type'      => 'json',
                'timestamp' => '2026-08-07T00:00:00+00:00',
                'request'   => array('prompt' => 'prompt', 'options' => array()),
                'response'  => array('success' => true, 'content' => '{"aips_stress_summary":"..."}'),
            ),
        );
    }
}

/**
 * AI service stub that successfully returns an image data URI for stress test image cases.
 */
class AIPS_Test_Stress_Image_Success_AI_Service extends AIPS_Test_Stress_Meta_AI_Service {
    public function generate_image($prompt, $options = array()) {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    }
}

class AIPS_Test_Stress_Base_Config {
    public function get_circuit_breaker_config() {
        return array('enabled' => false, 'failure_threshold' => 5, 'timeout' => 300);
    }

    public function get_rate_limit_config() {
        return array('enabled' => false, 'requests' => 10, 'period' => 60);
    }
}

class Test_AIPS_Stress_Test_Service extends WP_UnitTestCase {

    public function test_json_case_reserves_budget_for_reasoning_models() {
        $ai_service = new AIPS_Test_Stress_AI_Service();
        $service    = new AIPS_Stress_Test_Service($ai_service, new AIPS_Test_Stress_Logger());

        $result = $service->run('generate_json');

        $this->assertSame('passed', $result['status']);
        $this->assertSame(1200, $ai_service->json_options['max_tokens']);
        $this->assertSame(0.1, $ai_service->json_options['temperature']);
    }

    public function test_get_cases_includes_native_meta_and_page_cases() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_AI_Service(), new AIPS_Test_Stress_Logger());
        $ids     = wp_list_pluck($service->get_cases(), 'id');

        $this->assertContains('save_page', $ids);
        $this->assertContains('generate_slug', $ids);
        $this->assertContains('post_images_1', $ids);
        $this->assertContains('post_images_2', $ids);
        $this->assertContains('post_images_3', $ids);
        $this->assertContains('meta_fields_single', $ids);
        $this->assertContains('meta_fields_multi', $ids);
        $this->assertContains('meta_fields_post_3', $ids);
        $this->assertContains('meta_fields_page_4', $ids);
        $this->assertContains('meta_fields_cpt', $ids);
        $this->assertContains('regen_components', $ids);
        $this->assertContains('regen_content', $ids);
        $this->assertContains('generate_embedding', $ids);
        $this->assertContains('post_with_taxonomies', $ids);
        $this->assertContains('author_post', $ids);
        $this->assertContains('author_topics', $ids);
        $this->assertContains('cpt_complex_meta', $ids);
    }

    public function test_get_cases_excludes_acf_case_when_acf_unavailable() {
        // Test_AIPS_Integration_ACF.php defines stub acf_* functions, so in the
        // full suite ACF looks installed. Take the ACF adapter out of the
        // registry to model a site without ACF.
        $without_acf = static function ($map) {
            unset($map['acf']);
            return $map;
        };
        add_filter('aips_integrations_registry', $without_acf);

        try {
            $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_AI_Service(), new AIPS_Test_Stress_Logger());
            $ids     = wp_list_pluck($service->get_cases(), 'id');
        } finally {
            remove_filter('aips_integrations_registry', $without_acf);
        }

        $this->assertNotContains('meta_fields_acf', $ids);
    }

    public function test_author_topics_case() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());
        $result  = $service->run('author_topics');

        $this->assertSame('passed', $result['status']);
        $this->assertGreaterThan(0, $result['plugin_value']['topic_count']);
    }

    public function test_generate_slug_case() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());
        $result  = $service->run('generate_slug');

        $this->assertSame('passed', $result['status']);
        $this->assertSame('generated-text-value-for-stress-test', $result['plugin_value']);
    }

    public function test_generate_embedding_case() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());
        $result  = $service->run('generate_embedding');

        $this->assertSame('passed', $result['status']);
        $this->assertSame(768, $result['plugin_value']['dimensions']);
    }

    public function test_post_images_cases_report_requested_quantities() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());

        foreach (array(1 => 'post_images_1', 2 => 'post_images_2', 3 => 'post_images_3') as $qty => $case_id) {
            $result = $service->run($case_id);
            $this->assertSame($case_id, $result['case']);
            $this->assertSame($qty, $result['plugin_value']['requested']);
            $this->assertNotEmpty($result['artifacts']['post_ids']);
        }
    }

    public function test_post_images_cases_success_path_generates_and_injects_figures() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Image_Success_AI_Service(), new AIPS_Test_Stress_Logger());

        $result = $service->run('post_images_2');
        $this->assertSame('passed', $result['status'], isset($result['error']) ? (string) $result['error'] : '');
        $this->assertSame('post_images_2', $result['case']);
        $this->assertSame(2, $result['plugin_value']['requested']);
        $this->assertSame(2, $result['plugin_value']['generated']);
        $this->assertCount(2, $result['artifacts']['attachment_ids']);
        $this->assertGreaterThanOrEqual(2, $result['plugin_value']['figure_count']);
    }

    public function test_cpt_complex_meta_generates_and_writes_3_shapes() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());
        $result  = $service->run('cpt_complex_meta');

        $this->assertSame('passed', $result['status'], isset($result['error']) ? (string) $result['error'] : '');
        $post_id = $result['plugin_value']['post_id'];

        $this->assertSame('private', get_post_status($post_id));
        $this->assertNotSame('publish', get_post_status($post_id));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_score', true));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_deep_summary', true));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_specs_table', true));
    }

    public function test_post_with_taxonomies_case() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());
        $result  = $service->run('post_with_taxonomies');

        $this->assertSame('passed', $result['status']);
        $this->assertSame('private', get_post_status($result['plugin_value']['post_id']));
        $this->assertNotSame('publish', get_post_status($result['plugin_value']['post_id']));
        $this->assertNotEmpty($result['plugin_value']['categories']);
        $this->assertNotEmpty($result['plugin_value']['tags']);
    }

    public function test_fixed_mappings_repository_returns_given_rows() {
        $rows = array((object) array('field_key' => 'x'));
        $repo = new AIPS_Stress_Test_Fixed_Mappings_Repository($rows);

        $this->assertSame($rows, $repo->get_by_template(123));
        $this->assertSame($rows, $repo->get_by_template(0, false));
    }

    public function test_meta_fields_multi_generates_and_writes_every_field() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());

        $result = $service->run('meta_fields_multi');

        $this->assertSame('passed', $result['status'], isset($result['error']) ? (string) $result['error'] : '');

        $this->assertNotEmpty($result['artifacts']['post_ids']);
        $post_id = $result['artifacts']['post_ids'][0];

        $this->assertSame('post', get_post_type($post_id));
        $this->assertSame('private', get_post_status($post_id));
        $this->assertNotSame('publish', get_post_status($post_id));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_headline', true));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_summary', true));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_cta', true));
    }

    public function test_meta_fields_post_3_generates_post_and_writes_3_fields() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());

        $result = $service->run('meta_fields_post_3');

        $this->assertSame('passed', $result['status'], isset($result['error']) ? (string) $result['error'] : '');

        $this->assertNotEmpty($result['artifacts']['post_ids']);
        $post_id = $result['artifacts']['post_ids'][0];

        $this->assertSame('post', get_post_type($post_id));
        $this->assertSame('private', get_post_status($post_id));
        $this->assertNotSame('publish', get_post_status($post_id));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_headline', true));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_summary', true));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_cta', true));
    }

    public function test_meta_fields_page_4_generates_page_and_writes_4_fields() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());

        $result = $service->run('meta_fields_page_4');

        $this->assertSame('passed', $result['status'], isset($result['error']) ? (string) $result['error'] : '');

        $this->assertNotEmpty($result['artifacts']['post_ids']);
        $post_id = $result['artifacts']['post_ids'][0];

        $this->assertSame('page', get_post_type($post_id));
        $this->assertSame('private', get_post_status($post_id));
        $this->assertNotSame('publish', get_post_status($post_id));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_page_subtitle', true));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_page_overview', true));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_page_details', true));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_page_cta', true));
    }

    public function test_meta_fields_single_generates_private_stub_post() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());

        $result = $service->run('meta_fields_single');

        $this->assertSame('passed', $result['status'], isset($result['error']) ? (string) $result['error'] : '');
        $this->assertNotEmpty($result['artifacts']['post_ids']);
        $post_id = $result['artifacts']['post_ids'][0];

        $this->assertSame('post', get_post_type($post_id));
        $this->assertSame('private', get_post_status($post_id));
        $this->assertNotSame('publish', get_post_status($post_id));
        $this->assertNotSame('', get_post_meta($post_id, 'aips_stress_summary', true));
    }

    public function test_stress_test_cases_create_private_data_and_never_publish() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());

        $save_post_result = $service->run('save_post');
        $this->assertSame('passed', $save_post_result['status']);
        $post_id = $save_post_result['plugin_value']['post_id'];
        $this->assertSame('private', get_post_status($post_id));
        $this->assertNotSame('publish', get_post_status($post_id));

        $save_page_result = $service->run('save_page');
        $this->assertSame('passed', $save_page_result['status']);
        $page_id = $save_page_result['plugin_value']['post_id'];
        $this->assertSame('private', get_post_status($page_id));
        $this->assertNotSame('publish', get_post_status($page_id));

        $author_result = $service->run('author_post');
        $this->assertSame('passed', $author_result['status']);
        $author_post_id = $author_result['plugin_value']['post_id'];
        $this->assertSame('private', get_post_status($author_post_id));
        $this->assertNotSame('publish', get_post_status($author_post_id));

        // Verify filter cannot override post_status to publish.
        $override_callback = function ($tpl) {
            $tpl->post_status = 'publish';
            return $tpl;
        };
        add_filter('aips_stress_test_template', $override_callback);

        $filter_result = $service->run('save_post');
        remove_filter('aips_stress_test_template', $override_callback);

        $this->assertSame('passed', $filter_result['status']);
        $filter_post_id = $filter_result['plugin_value']['post_id'];
        $this->assertSame('private', get_post_status($filter_post_id));
        $this->assertNotSame('publish', get_post_status($filter_post_id));

        // Verify cleanup properly deletes the private fixtures.
        $cleanup_result = $service->cleanup_test_data();
        $this->assertGreaterThanOrEqual(4, $cleanup_result['posts']);
    }

    public function test_save_run_to_history_and_diff() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());

        $run_data_1 = array(
            'environment' => array('provider' => 'OpenAI', 'model' => 'gpt-4o'),
            'totals'      => array('cases' => 2, 'passed' => 2, 'failed' => 0, 'duration_ms' => 1500),
            'results'     => array(
                array('case' => 'generate_title', 'label' => 'Generate a Title', 'status' => 'passed', 'duration_ms' => 700, 'summary' => 'OK', 'ai_value' => 'T1', 'plugin_value' => 'T1'),
                array('case' => 'generate_json', 'label' => 'Generate JSON', 'status' => 'passed', 'duration_ms' => 800, 'summary' => 'OK', 'ai_value' => 'J1', 'plugin_value' => 'J1'),
            ),
        );

        $run_data_2 = array(
            'environment' => array('provider' => 'Google Gemini', 'model' => 'gemini-1.5-pro'),
            'totals'      => array('cases' => 2, 'passed' => 1, 'failed' => 1, 'duration_ms' => 1100),
            'results'     => array(
                array('case' => 'generate_title', 'label' => 'Generate a Title', 'status' => 'passed', 'duration_ms' => 500, 'summary' => 'OK', 'ai_value' => 'T2', 'plugin_value' => 'T2'),
                array('case' => 'generate_json', 'label' => 'Generate JSON', 'status' => 'failed', 'duration_ms' => 600, 'summary' => 'Error', 'ai_value' => 'Err', 'plugin_value' => 'Err'),
            ),
        );

        $id1 = $service->save_run_to_history($run_data_1);
        $id2 = $service->save_run_to_history($run_data_2);

        $this->assertIsInt($id1);
        $this->assertIsInt($id2);

        $history = $service->get_run_history(10);
        $this->assertNotEmpty($history);

        $diff = $service->diff_runs($id1, $id2);
        $this->assertIsArray($diff);
        $this->assertArrayHasKey('case_diffs', $diff);
        $this->assertArrayHasKey('totals_diff', $diff);
        $this->assertSame(-1, $diff['totals_diff']['passed_diff']);
        $this->assertSame(-400, $diff['totals_diff']['duration_diff']);
    }

    public function test_stress_resilience_config_uses_one_short_retry() {
        // Loading the service also declares its request-scoped config adapter.
        class_exists('AIPS_Stress_Test_Service');

        $config = new AIPS_Stress_Test_Resilience_Config(new AIPS_Test_Stress_Base_Config());
        $retry  = $config->get_retry_config();

        $this->assertTrue($retry['enabled']);
        $this->assertSame(2, $retry['max_attempts']);
        $this->assertSame(1, $retry['initial_delay']);
        $this->assertFalse($config->get_circuit_breaker_config()['enabled']);
        $this->assertFalse($config->get_rate_limit_config()['enabled']);
    }

    public function test_run_lifecycle_creates_container_and_records_per_case_logs() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());
        $repo    = new AIPS_History_Repository();

        $started = $service->start_run(array('generate_title', 'generate_json'));
        $this->assertIsArray($started);
        $this->assertGreaterThan(0, $started['history_id']);
        $this->assertNotEmpty($started['uuid']);
        $this->assertNotEmpty($started['correlation_id']);

        $history_id = (int) $started['history_id'];
        $record     = $repo->get_by_id($history_id);
        $this->assertNotNull($record);
        $this->assertSame('stress_test', $record->creation_method);
        $this->assertSame('processing', $record->status);
        $this->assertSame('Stress Test Run (2 cases)', $record->generated_title);

        $res1 = $service->run('generate_title', $history_id);
        $res2 = $service->run('generate_json', $history_id);

        $this->assertSame('passed', $res1['status']);
        $this->assertSame('passed', $res2['status']);

        $completed_id = $service->complete_run($history_id, array(
            'environment' => array('provider' => 'OpenAI', 'model' => 'gpt-4o'),
            'totals'      => array('cases' => 2, 'passed' => 2, 'failed' => 0, 'duration_ms' => 250),
            'results'     => array($res1, $res2),
        ), false);

        $this->assertSame($history_id, $completed_id);

        $final_record = $repo->get_by_id($history_id);
        $this->assertSame('completed', $final_record->status);
        $this->assertNotEmpty($final_record->log);

        $type_counts = array();
        foreach ($final_record->log as $entry) {
            $tid = (int) $entry->history_type_id;
            $type_counts[$tid] = isset($type_counts[$tid]) ? $type_counts[$tid] + 1 : 1;
        }

        // Expect initial + closing activity, AI requests/responses, per-case info logs, and exactly 1 session_metadata.
        $this->assertGreaterThanOrEqual(2, $type_counts[AIPS_History_Type::ACTIVITY] ?? 0);
        $this->assertGreaterThanOrEqual(2, $type_counts[AIPS_History_Type::AI_REQUEST] ?? 0);
        $this->assertGreaterThanOrEqual(2, $type_counts[AIPS_History_Type::AI_RESPONSE] ?? 0);
        $this->assertGreaterThanOrEqual(2, $type_counts[AIPS_History_Type::INFO] ?? 0);
        $this->assertSame(1, $type_counts[AIPS_History_Type::SESSION_METADATA] ?? 0);

        // Ensure get_run_history() returns exactly 1 row for this container.
        $runs = $service->get_run_history(20);
        $matching = array_values(array_filter($runs, function ($r) use ($history_id) {
            return (int) $r['id'] === $history_id;
        }));
        $this->assertCount(1, $matching);
    }

    public function test_aborted_run_closes_container_as_terminated() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());
        $repo    = new AIPS_History_Repository();

        $started    = $service->start_run(array('generate_title', 'generate_json'));
        $history_id = (int) $started['history_id'];

        $res1 = $service->run('generate_title', $history_id);
        $service->complete_run($history_id, array(
            'environment' => array('provider' => 'OpenAI', 'model' => 'gpt-4o'),
            'totals'      => array('cases' => 1, 'passed' => 1, 'failed' => 0, 'duration_ms' => 100),
            'results'     => array($res1),
        ), true);

        $record = $repo->get_by_id($history_id);
        $this->assertSame('terminated', $record->status);
    }

    public function test_complete_run_twice_does_not_append_a_second_summary() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());
        $repo    = new AIPS_History_Repository();

        $started    = $service->start_run(array('generate_title'));
        $history_id = (int) $started['history_id'];
        $res1       = $service->run('generate_title', $history_id);
        $run_data   = array(
            'environment' => array('provider' => 'OpenAI', 'model' => 'gpt-4o'),
            'totals'      => array('cases' => 1, 'passed' => 1, 'failed' => 0, 'duration_ms' => 100),
            'results'     => array($res1),
        );

        $this->assertSame($history_id, $service->complete_run($history_id, $run_data, false));
        // A second save (e.g. Stop after completion) must not re-finalize the container.
        $this->assertSame($history_id, $service->complete_run($history_id, $run_data, true));

        $record = $repo->get_by_id($history_id);
        $this->assertSame('completed', $record->status);

        $metadata_entries = array_filter($record->log, function ($entry) {
            return (int) $entry->history_type_id === AIPS_History_Type::SESSION_METADATA;
        });
        $this->assertCount(1, $metadata_entries);
    }

    public function test_complete_run_ignores_container_without_stress_test_creation_method() {
        $service = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());
        $repo    = new AIPS_History_Repository();

        $other_id = (int) $repo->create(array('status' => 'processing'));
        $this->assertGreaterThan(0, $other_id);
        $this->assertEmpty($repo->get_by_id($other_id)->creation_method);

        $result_id = $service->complete_run($other_id, array(
            'totals'  => array('cases' => 0, 'passed' => 0, 'failed' => 0, 'duration_ms' => 0),
            'results' => array(),
        ), true);

        // The run is saved to a new stress_test container instead of the unrelated record.
        $this->assertNotSame($other_id, $result_id);
        $this->assertSame('processing', $repo->get_by_id($other_id)->status);
        $this->assertSame('stress_test', $repo->get_by_id($result_id)->creation_method);
    }

    public function test_failed_stress_test_case_surfaces_in_ai_errors_page() {
        $failing_ai = new class implements AIPS_AI_Service_Interface {
            public function is_available() { return true; }
            public function supports_embeddings() { return false; }
            public function supports_conversation() { return false; }
            public function clear_call_log() {}
            public function generate_text($prompt, $options = array()) {
                return new WP_Error('rate_limit', 'HTTP 429 Too Many Requests: Rate limit exceeded');
            }
            public function generate_json($prompt, $options = array()) {
                return new WP_Error('rate_limit', 'HTTP 429 Too Many Requests: Rate limit exceeded');
            }
            public function generate_image($prompt, $options = array()) {
                return new WP_Error('rate_limit', 'HTTP 429 Too Many Requests: Rate limit exceeded');
            }
            public function generate_embedding($text, $options = array()) {
                return new WP_Error('rate_limit', 'HTTP 429 Too Many Requests: Rate limit exceeded');
            }
            public function get_call_log() {
                return array(
                    array(
                        'type'      => 'text',
                        'timestamp' => '2026-12-20T00:00:00+00:00',
                        'request'   => array(
                            'prompt'  => 'Write a clear title for balcony herbs.',
                            'options' => array('api_key' => 'sk-secret-key-should-be-scrubbed', 'temperature' => 0.7),
                        ),
                        'response'  => array(
                            'success' => false,
                            'content' => null,
                            'error'   => 'HTTP 429 Too Many Requests: Rate limit exceeded',
                        ),
                    ),
                );
            }
        };

        $service    = new AIPS_Stress_Test_Service($failing_ai, new AIPS_Test_Stress_Logger());
        $repo       = new AIPS_History_Repository();
        $started    = $service->start_run(array('generate_title'));
        $history_id = (int) $started['history_id'];

        $result = $service->run('generate_title', $history_id);
        $this->assertSame('failed', $result['status']);

        $service->complete_run($history_id, array(
            'environment' => array('provider' => 'OpenAI', 'model' => 'gpt-4o'),
            'totals'      => array('cases' => 1, 'passed' => 0, 'failed' => 1, 'duration_ms' => 50),
            'results'     => array($result),
        ), false);

        $ai_errors = AIPS_History_Error_Repository::instance()->get_ai_errors(array(
            'error_scope' => 'ai_only',
            'component'   => 'title',
            'per_page'    => 50,
        ));

        $matching = array_values(array_filter($ai_errors['items'], function ($item) use ($history_id) {
            return (int) $item['history_id'] === $history_id;
        }));

        $this->assertCount(1, $matching);
        $this->assertSame('rate_limit', $matching[0]['category']);
        $this->assertSame('title', $matching[0]['component']);
        $this->assertStringContainsString('429', $matching[0]['error_message']);

        $full = AIPS_History_Error_Repository::instance()->get_ai_error_by_id($matching[0]['id']);
        $this->assertNotNull($full);
        $this->assertSame('Write a clear title for balcony herbs.', $full['prompt']);
        $this->assertArrayNotHasKey('api_key', $full['options']);
    }

    public function test_pipeline_case_does_not_double_count_ai_errors() {
        $failing_ai = new class implements AIPS_AI_Service_Interface {
            public function is_available() { return true; }
            public function supports_embeddings() { return false; }
            public function supports_conversation() { return false; }
            public function clear_call_log() {}
            public function generate_text($prompt, $options = array()) {
                return new WP_Error('provider_down', 'HTTP 503 Service Unavailable');
            }
            public function generate_json($prompt, $options = array()) {
                return new WP_Error('provider_down', 'HTTP 503 Service Unavailable');
            }
            public function generate_image($prompt, $options = array()) {
                return new WP_Error('provider_down', 'HTTP 503 Service Unavailable');
            }
            public function generate_embedding($text, $options = array()) {
                return new WP_Error('provider_down', 'HTTP 503 Service Unavailable');
            }
            public function get_call_log() {
                return array(
                    array(
                        'type'      => 'text',
                        'timestamp' => '2026-12-20T00:00:00+00:00',
                        'request'   => array('prompt' => 'Generate content', 'options' => array()),
                        'response'  => array('success' => false, 'content' => null, 'error' => 'HTTP 503 Service Unavailable'),
                    ),
                );
            }
        };

        $service    = new AIPS_Stress_Test_Service($failing_ai, new AIPS_Test_Stress_Logger());
        $repo       = new AIPS_History_Repository();
        $started    = $service->start_run(array('save_post'));
        $history_id = (int) $started['history_id'];

        $before = AIPS_History_Error_Repository::instance()->get_ai_errors(array('error_scope' => 'ai_only', 'per_page' => 100));
        $before_total = (int) $before['total'];

        $result = $service->run('save_post', $history_id);
        $this->assertSame('failed', $result['status']);

        $after = AIPS_History_Error_Repository::instance()->get_ai_errors(array('error_scope' => 'ai_only', 'per_page' => 100));
        // Only the child post_generation container logged the AI error (delta == 1, not 2).
        $this->assertSame($before_total + 1, (int) $after['total']);

        // Stress test container itself should still have the warning & AI request logs.
        $stress_record = $repo->get_by_id($history_id);
        $has_warning   = false;
        foreach ($stress_record->log as $entry) {
            if ((int) $entry->history_type_id === AIPS_History_Type::WARNING) {
                $has_warning = true;
                break;
            }
        }
        $this->assertTrue($has_warning);
    }

    public function test_history_modal_renders_stress_test_container_without_post_id() {
        $service    = new AIPS_Stress_Test_Service(new AIPS_Test_Stress_Meta_AI_Service(), new AIPS_Test_Stress_Logger());
        $repo       = new AIPS_History_Repository();
        $started    = $service->start_run(array('generate_title', 'generate_json'));
        $history_id = (int) $started['history_id'];

        $res1 = $service->run('generate_title', $history_id);
        $res2 = $service->run('generate_json', $history_id);

        $service->complete_run($history_id, array(
            'environment' => array('provider' => 'OpenAI', 'model' => 'gpt-4o'),
            'totals'      => array('cases' => 2, 'passed' => 2, 'failed' => 0, 'duration_ms' => 300),
            'results'     => array($res1, $res2),
        ), false);

        $history_item = $repo->get_by_id($history_id);
        $modal_builder = new AIPS_History_Modal_Builder();

        $modal_view = $modal_builder->prepare_history_modal_view_data($history_item, true);

        $this->assertFalse($modal_view['timeline_data']['show_milestones']);
        $this->assertNotEmpty($modal_view['display_logs']);
        $this->assertNotEmpty($modal_view['timeline_data']['events']);

        $summary_map = array();
        foreach ($modal_view['container']['summary_lines'] as $line) {
            $summary_map[$line['label']] = $line['value'];
        }
        $this->assertSame('Stress test run', $summary_map['What happened']);
        $this->assertStringContainsString('2/2 test cases passed', $summary_map['What changed']);

        $container     = $modal_view['container'];
        $display_logs  = $modal_view['display_logs'];
        $filter_counts = $modal_view['filter_counts'];
        $timeline_data = $modal_view['timeline_data'];

        ob_start();
        include AIPS_PLUGIN_DIR . 'templates/partials/history-modal-content.php';
        $html = ob_get_clean();

        $this->assertStringContainsString('Stress test run', $html);
        $this->assertStringContainsString('Generate a Title', $html);
        $this->assertStringContainsString('Generate JSON', $html);
    }
}

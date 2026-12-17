<?php
/**
 * Tests for the focused classes the History modal builder is composed of:
 * display formatting, AI phase detection, the JSON tree renderer, display-log
 * pairing, the Overview builder, and the orchestrating modal builder.
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

class Test_AIPS_History_Modal_Collaborators extends WP_UnitTestCase {

	private function raw_log($id, $type_id, array $details, $timestamp = '2026-12-01 10:00:00') {
		return (object) array(
			'id'              => $id,
			'history_type_id' => $type_id,
			'timestamp'       => $timestamp,
			'details'         => wp_json_encode($details),
		);
	}

	// -- Display format -----------------------------------------------------------

	public function test_display_format_status_and_type_classes() {
		$this->assertSame('aips-badge-success', AIPS_History_Display_Format::status_class('completed'));
		$this->assertSame('aips-badge-success', AIPS_History_Display_Format::status_class('indexed'));
		$this->assertSame('aips-badge-error', AIPS_History_Display_Format::status_class('failed'));
		$this->assertSame('aips-badge-info', AIPS_History_Display_Format::status_class('processing'));
		$this->assertSame('aips-badge-warning', AIPS_History_Display_Format::status_class('stalled'));
		$this->assertSame('aips-badge-neutral', AIPS_History_Display_Format::status_class('something_else'));

		$this->assertSame('aips-badge-ai', AIPS_History_Display_Format::type_class(AIPS_History_Type::AI_REQUEST));
		$this->assertSame('aips-badge-error', AIPS_History_Display_Format::type_class(AIPS_History_Type::ERROR));
		$this->assertSame('aips-badge-neutral', AIPS_History_Display_Format::type_class(999));
	}

	public function test_display_format_duration_and_timestamps() {
		$this->assertSame('', AIPS_History_Display_Format::duration_label(null));
		$this->assertSame('45 seconds', AIPS_History_Display_Format::duration_label(45));
		$this->assertSame('2 min 5 sec', AIPS_History_Display_Format::duration_label(125));

		$this->assertNull(AIPS_History_Display_Format::to_unix_timestamp(''));
		$this->assertNull(AIPS_History_Display_Format::to_unix_timestamp(null));
		$this->assertSame(1767225600, AIPS_History_Display_Format::to_unix_timestamp('1767225600'));
		$this->assertSame(strtotime('2026-12-01 10:00:00'), AIPS_History_Display_Format::to_unix_timestamp('2026-12-01 10:00:00'));
		$this->assertSame('not a date', AIPS_History_Display_Format::log_timestamp('not a date'));

		$this->assertSame('a &lt;b&gt;<br />' . "\n" . 'c', AIPS_History_Display_Format::multiline_text("a <b>\nc"));
	}

	// -- AI phase -----------------------------------------------------------------

	public function test_ai_phase_prefers_component_metadata_then_message() {
		$from_context = array('history_type_id' => AIPS_History_Type::AI_REQUEST, 'details' => array('context' => array('component' => 'Post Title')));
		$from_message = array('history_type_id' => AIPS_History_Type::AI_REQUEST, 'details' => array('message' => 'Generating the featured image now'));
		$unknown      = array('history_type_id' => AIPS_History_Type::AI_REQUEST, 'details' => array());

		$this->assertSame('post_title', AIPS_History_Ai_Phase::derive_key($from_context));
		$this->assertSame('featured_image', AIPS_History_Ai_Phase::derive_key($from_message));
		$this->assertSame('general', AIPS_History_Ai_Phase::derive_key($unknown));

		$this->assertSame('Post Content', AIPS_History_Ai_Phase::label('article'));
		$this->assertSame('Custom Step', AIPS_History_Ai_Phase::label('custom-step'));
	}

	public function test_ai_phase_detects_ai_activity() {
		$request  = array('history_type_id' => AIPS_History_Type::AI_REQUEST);
		$response = array('history_type_id' => AIPS_History_Type::AI_RESPONSE);
		$activity = array('history_type_id' => AIPS_History_Type::ACTIVITY);

		$this->assertTrue(AIPS_History_Ai_Phase::is_request($request));
		$this->assertTrue(AIPS_History_Ai_Phase::is_response($response));
		$this->assertFalse(AIPS_History_Ai_Phase::has_ai_activity(array($activity)));
		$this->assertTrue(AIPS_History_Ai_Phase::has_ai_activity(array($activity, $response)));
	}

	// -- JSON tree ----------------------------------------------------------------

	public function test_json_tree_escapes_keys_and_values() {
		$html = (new AIPS_History_Json_Tree_Renderer())->render(array(
			'<key>' => '<script>alert(1)</script>',
			'flag'  => true,
			'none'  => null,
			'list'  => array(),
		));

		$this->assertStringNotContainsString('<script>', $html);
		$this->assertStringContainsString('&lt;key&gt;', $html);
		$this->assertStringContainsString('aips-json-value-boolean">true<', $html);
		$this->assertStringContainsString('aips-json-value-null">null<', $html);
		$this->assertStringContainsString('aips-json-value-empty">[]<', $html);
		$this->assertStringContainsString('Object{4}', $html);
	}

	// -- Display logs -------------------------------------------------------------

	public function test_display_logs_pair_requests_with_responses_by_phase() {
		$builder = new AIPS_History_Display_Logs_Builder();
		$logs    = $builder->normalize(array(
			$this->raw_log(1, AIPS_History_Type::AI_REQUEST, array('message' => 'Request', 'context' => array('component' => 'post_title'))),
			$this->raw_log(2, AIPS_History_Type::AI_REQUEST, array('message' => 'Request', 'context' => array('component' => 'post_content'))),
			$this->raw_log(3, AIPS_History_Type::AI_RESPONSE, array('message' => 'Response', 'context' => array('component' => 'post_content'))),
			$this->raw_log(4, AIPS_History_Type::AI_RESPONSE, array('message' => 'Orphan', 'context' => array('component' => 'post_slug'))),
			$this->raw_log(5, AIPS_History_Type::WARNING, array('message' => 'Careful', 'log_subtype' => 'warning')),
		));

		$this->assertSame('warning', $logs[4]['log_type']);

		$rows = $builder->build($logs, 'prefix');
		$this->assertCount(4, $rows);

		$this->assertSame('Post Title', $rows[0]['log_type']);
		$this->assertCount(1, $rows[0]['sections']);

		$this->assertSame('Post Content', $rows[1]['log_type']);
		$this->assertSame(array('5', '6'), $rows[1]['type_ids']);
		$this->assertCount(2, $rows[1]['sections']);
		$this->assertSame('AI Response', $rows[1]['sections'][1]['label']);

		$this->assertSame(array('6'), $rows[2]['type_ids'], 'A response without a pending request gets its own row.');
		$this->assertSame(array((string) AIPS_History_Type::WARNING), $rows[3]['type_ids']);

		$detail_ids = array();
		foreach ($rows as $row) {
			foreach ($row['sections'] as $section) {
				$detail_ids[] = $section['detail_id'];
			}
		}
		$this->assertSame(count($detail_ids), count(array_unique($detail_ids)), 'Each detail panel needs its own id.');

		$counts = $builder->filter_counts($rows);
		$this->assertSame(4, $counts['all']);
		$this->assertSame(3, $counts['ai_request_response']);
		$this->assertSame(1, $counts[(string) AIPS_History_Type::WARNING]);
	}

	public function test_display_log_sections_hide_message_from_extra_details() {
		$builder = new AIPS_History_Display_Logs_Builder();
		$logs    = $builder->normalize(array(
			$this->raw_log(1, AIPS_History_Type::ACTIVITY, array('message' => 'Only a message')),
			$this->raw_log(2, AIPS_History_Type::ACTIVITY, array('message' => 'With input', 'input' => array('a' => 1))),
		));
		$rows = $builder->build($logs, 'p');

		$this->assertFalse($rows[0]['sections'][0]['has_extra']);
		$this->assertSame('', $rows[0]['sections'][0]['raw_json']);
		$this->assertTrue($rows[1]['sections'][0]['has_extra']);
		$this->assertStringNotContainsString('With input', $rows[1]['sections'][0]['raw_json']);
	}

	// -- Overview -----------------------------------------------------------------

	public function test_overview_builds_header_and_suggested_action() {
		$overview = new AIPS_History_Modal_Overview_Builder();
		$item     = (object) array(
			'id'              => 42,
			'status'          => 'failed',
			'generated_title' => 'My Post',
			'template_name'   => 'Weekly',
			'creation_method' => 'manual',
			'created_at'      => '2026-12-01 10:00:00',
			'completed_at'    => '2026-12-01 10:01:05',
			'error_message'   => 'Quota exceeded',
		);

		$base = $overview->build_base_container($item);
		$this->assertSame('aips-badge-error', $base['status_class']);
		$this->assertSame(65, $base['duration_seconds']);
		$this->assertSame('1 min 5 sec', $base['duration_label']);
		$this->assertSame('admin', $base['actor_type']);

		$final = $overview->finalize($base + array('trigger_info' => array()), array('outcome_label' => 'Failed'), array(), array());
		$this->assertSame('My Post #42', $final['header_title']);
		$this->assertSame('Failed', $final['status_label']);
		$this->assertSame('Quota exceeded', $final['root_issue']);
		$this->assertStringContainsString('template', $final['suggested_action']);
		$this->assertSame(0, $final['ai_request_count']);
	}

	// -- Orchestrator -------------------------------------------------------------

	public function test_modal_builder_returns_full_payload_shape() {
		$item = (object) array(
			'id'              => 7,
			'status'          => 'completed',
			'creation_method' => 'manual',
			'created_at'      => '2026-12-01 10:00:00',
			'completed_at'    => '2026-12-01 10:00:10',
			'log'             => array(
				$this->raw_log(1, AIPS_History_Type::AI_REQUEST, array('message' => 'Request', 'context' => array('component' => 'post_title'))),
				$this->raw_log(2, AIPS_History_Type::AI_RESPONSE, array('message' => 'Response', 'context' => array('component' => 'post_title'))),
			),
		);

		$view = (new AIPS_History_Modal_Builder())->prepare_history_modal_view_data($item);

		$this->assertSame(array('container', 'logs', 'display_logs', 'filter_counts', 'timeline_data'), array_keys($view));
		$this->assertSame(7, $view['container']['id']);
		$this->assertSame(1, $view['container']['ai_request_count']);
		$this->assertArrayHasKey('trigger_info', $view['container']);
		$this->assertCount(2, $view['logs']);
		$this->assertCount(1, $view['display_logs']);
		$this->assertSame(1, $view['filter_counts']['ai_request_response']);
		$this->assertArrayHasKey('events', $view['timeline_data']);
		$this->assertStringStartsWith('aips-log-detail-7-', $view['display_logs'][0]['sections'][0]['detail_id']);
	}

	public function test_summary_analyzer_accepts_partial_container() {
		$summary = (new AIPS_History_Run_Summary_Analyzer())->analyze(array(), array());

		$this->assertSame('Automation task', $summary['what_happened']);
		$this->assertSame('In progress', $summary['outcome_label']);
		$this->assertSame('No major content changes detected', $summary['what_changed']);
	}
}

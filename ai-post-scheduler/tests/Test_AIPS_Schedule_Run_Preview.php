<?php
/**
 * Tests for AIPS_Schedule_Run_Preview, read through
 * AIPS_Unified_Schedule_Service::get_details() as the Run Now modal does.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Schedule_Run_Preview extends WP_UnitTestCase {

	/** @var int */
	private $admin_id;

	public function setUp(): void {
		parent::setUp();
		$this->admin_id = self::factory()->user->create(array('role' => 'administrator', 'display_name' => 'Preview Admin'));
		wp_set_current_user($this->admin_id);
	}

	private function create_template(array $data = array()) {
		return (int) (new AIPS_Template_Repository())->create(array_merge(array(
			'name'            => 'Backend Deep Dive',
			'prompt_template' => 'Write about APIs',
			'post_quantity'   => 2,
			'post_status'     => 'draft',
			'is_active'       => 1,
		), $data));
	}

	private function create_schedule($template_id, array $data = array()) {
		return (int) (new AIPS_Schedule_Repository())->create(array_merge(array(
			'template_id' => $template_id,
			'title'       => 'Core Tuesday',
			'frequency'   => 'weekly',
			'next_run'    => time() + DAY_IN_SECONDS,
			'is_active'   => 1,
		), $data));
	}

	private function create_author(array $data = array()) {
		return (int) (new AIPS_Authors_Repository())->create(array_merge(array(
			'name'                            => 'Backend Persona',
			'field_niche'                     => 'APIs',
			'is_active'                       => 1,
			'topic_generation_frequency'      => 'weekly',
			'topic_generation_quantity'       => 7,
			'topic_generation_next_run'       => time() + DAY_IN_SECONDS,
			'topic_generation_is_active'      => 1,
			'post_generation_frequency'       => 'daily',
			'post_generation_next_run'        => time() + HOUR_IN_SECONDS,
			'post_generation_is_active'       => 1,
			'manual_post_generation_quantity' => 3,
			'post_status'                     => 'pending',
		), $data));
	}

	/** Campaign with templates "First" and "Second", in that order. */
	private function create_campaign_schedule($pattern, array $campaign = array(), array $first_overrides = array()) {
		$campaigns   = AIPS_Campaigns_Repository::instance();
		$campaign_id = (int) $campaigns->create_campaign(array_merge(array('name' => 'Preview campaign'), $campaign));
		$first       = $this->create_template(array('name' => 'First'));
		$second      = $this->create_template(array('name' => 'Second'));
		$this->assertTrue($campaigns->link_template($campaign_id, $first, $first_overrides, 1));
		$this->assertTrue($campaigns->link_template($campaign_id, $second, array(), 2));

		return $this->create_schedule($first, array('campaign_id' => $campaign_id, 'rotation_pattern' => $pattern));
	}

	private function preview($id, $type = AIPS_Unified_Schedule_Service::TYPE_TEMPLATE) {
		$details = (new AIPS_Unified_Schedule_Service())->get_details($id, $type);
		$this->assertIsArray($details);
		return $details['run'];
	}

	private function fields(array $source) {
		return wp_list_pluck($source['fields'], 'value', 'label');
	}

	private function display($timestamp) {
		$format = wp_date('Y', $timestamp) === wp_date('Y') ? 'M j' : 'M j, Y';
		return wp_date($format . ', ' . get_option('time_format'), $timestamp);
	}

	public function test_template_schedule_lists_output_and_publishing_details() {
		$category = self::factory()->category->create(array('name' => 'R&D'));
		$template = $this->create_template(array(
			'post_category'           => $category,
			'post_tags'               => 'php, apis',
			'post_author'             => $this->admin_id,
			'generate_featured_image' => 1,
			'featured_image_source'   => 'unsplash',
		));

		$run = $this->preview($this->create_schedule($template));

		$this->assertSame('Template', $run['source_label']);
		$this->assertCount(1, $run['sources']);
		$this->assertSame('Backend Deep Dive', $run['sources'][0]['name']);
		$this->assertStringContainsString('template_id=' . $template, $run['sources'][0]['edit_url']);
		$this->assertSame(array(), $run['notices']);

		$fields = $this->fields($run['sources'][0]);
		$this->assertSame('2 posts', $fields['Output']);
		$this->assertSame('Post', $fields['Post type']);
		$this->assertSame('Draft', $fields['Saved as']);
		$this->assertSame('R&D', $fields['Category']);
		$this->assertSame('Preview Admin', $fields['Author']);
		$this->assertSame('php, apis', $fields['Tags']);
		$this->assertSame('Unsplash', $fields['Featured image']);
	}

	public function test_template_schedule_modes_name_the_dates_a_run_leaves_behind() {
		$next_run = time() + DAY_IN_SECONDS;
		$run      = $this->preview($this->create_schedule($this->create_template(), array('next_run' => $next_run)));
		$expected = (new AIPS_Interval_Calculator())->calculate_next_timestamp('weekly', $next_run);

		$this->assertStringContainsString($this->display($next_run), $run['modes']['advance']);
		$this->assertStringContainsString($this->display($expected), $run['modes']['advance']);
		$this->assertStringContainsString($this->display($next_run), $run['modes']['independent']);
		$this->assertStringNotContainsString($this->display($expected), $run['modes']['independent']);
	}

	public function test_overdue_schedule_advances_past_now() {
		$next_run = time() - (10 * DAY_IN_SECONDS);
		$run      = $this->preview($this->create_schedule($this->create_template(), array('next_run' => $next_run)));

		$this->assertStringContainsString($this->display($next_run + (2 * WEEK_IN_SECONDS)), $run['modes']['advance']);
		$this->assertStringNotContainsString('instead of', $run['modes']['advance']);
	}

	public function test_one_time_schedule_says_it_will_be_turned_off() {
		$run = $this->preview($this->create_schedule($this->create_template(), array('frequency' => 'once')));

		$this->assertSame('Once', $run['frequency']);
		$this->assertStringContainsString('completed and turns it off', $run['modes']['advance']);
	}

	public function test_paused_schedule_warns_and_stays_paused() {
		$run = $this->preview($this->create_schedule($this->create_template(), array('is_active' => 0)));

		$this->assertSame('Paused', $run['next_run']);
		$this->assertStringContainsString('paused', $run['notices'][0]);
		$this->assertStringContainsString('stays paused', $run['modes']['advance']);
	}

	public function test_open_circuit_and_unfinished_batch_are_reported() {
		$schedule_id = $this->create_schedule($this->create_template());
		(new AIPS_Schedule_Repository())->update($schedule_id, array(
			'circuit_state'  => 'open',
			'batch_progress' => wp_json_encode(array('completed' => 3, 'total' => 10)),
		));

		$notices = implode("\n", $this->preview($schedule_id)['notices']);

		$this->assertStringContainsString('circuit breaker is open', $notices);
		$this->assertStringContainsString('3 of 10', $notices);
	}

	public function test_missing_template_is_reported_without_sources() {
		$run = $this->preview($this->create_schedule(999999));

		$this->assertSame(array(), $run['sources']);
		$this->assertStringContainsString('no longer exists', implode("\n", $run['notices']));
	}

	public function test_campaign_all_schedule_lists_every_template_with_effective_settings() {
		$run = $this->preview($this->create_campaign_schedule(
			AIPS_Campaign_Schedule_Plan::ALL,
			array('default_post_status' => 'pending'),
			array('post_status' => 'publish')
		));

		$this->assertSame(array('First', 'Second'), wp_list_pluck($run['sources'], 'name'));
		$this->assertSame('Campaign Templates: 2 (total posts: 4)', $run['source_label']);
		$this->assertSame('Published', $this->fields($run['sources'][0])['Saved as'], 'Template override wins');
		$this->assertSame('Pending', $this->fields($run['sources'][1])['Saved as'], 'Campaign default applies');
	}

	public function test_campaign_rotation_shows_the_template_whose_turn_it_is() {
		$schedule_id = $this->create_campaign_schedule(AIPS_Campaign_Schedule_Plan::ROTATE);
		(new AIPS_Schedule_Repository())->update($schedule_id, array('campaign_template_cursor' => 1));

		$run = $this->preview($schedule_id);

		$this->assertSame(array('Second'), wp_list_pluck($run['sources'], 'name'));
		$this->assertSame('First, Second', $this->fields($run['sources'][0])['Rotation order']);
	}

	public function test_campaign_without_active_templates_is_reported() {
		$campaign_id = (int) AIPS_Campaigns_Repository::instance()->create_campaign(array('name' => 'Empty campaign'));
		$run         = $this->preview($this->create_schedule($this->create_template(), array(
			'campaign_id'      => $campaign_id,
			'rotation_pattern' => AIPS_Campaign_Schedule_Plan::ALL,
		)));

		$this->assertSame(array(), $run['sources']);
		$this->assertStringContainsString('no active templates', implode("\n", $run['notices']));
	}

	public function test_blueprint_describes_both_stages() {
		$author_id = $this->create_author();
		$run       = $this->preview($author_id, AIPS_Unified_Schedule_Service::TYPE_BLUEPRINT);
		$fields    = $this->fields($run['sources'][0]);

		$this->assertSame('Persona', $run['source_label']);
		$this->assertSame('Backend Persona', $run['sources'][0]['name']);
		$this->assertStringContainsString('author_id=' . $author_id, $run['sources'][0]['edit_url']);
		$this->assertSame('Up to 7 topics', $fields['Stage 1: Topics']);
		$this->assertSame('Up to 3 posts from approved topics', $fields['Stage 2: Posts']);
		$this->assertSame('Pending', $fields['Saved as']);
		$this->assertStringContainsString('both stages', $run['modes']['advance']);
	}

	public function test_topic_schedule_omits_post_settings() {
		$run    = $this->preview($this->create_author(), AIPS_Unified_Schedule_Service::TYPE_AUTHOR_TOPIC);
		$fields = $this->fields($run['sources'][0]);

		$this->assertSame(array('Output' => 'Up to 7 topics'), $fields);
	}

	/**
	 * Slot offsets from now, and the next run a daily post stage has afterwards.
	 *
	 * @return array
	 */
	public function persona_slots() {
		return array(
			'future slot moves one interval' => array(HOUR_IN_SECONDS, HOUR_IN_SECONDS + DAY_IN_SECONDS),
			'overdue slot catches up'        => array(-DAY_IN_SECONDS - HOUR_IN_SECONDS, DAY_IN_SECONDS - HOUR_IN_SECONDS),
		);
	}

	/**
	 * @dataProvider persona_slots
	 */
	public function test_persona_advance_text_matches_what_the_scheduler_stores($slot_offset, $expected_offset) {
		$now       = time();
		$author_id = $this->create_author(array('post_generation_next_run' => $now + $slot_offset));
		(new AIPS_Author_Topics_Repository())->create(array(
			'author_id'   => $author_id,
			'topic_title' => 'Approved topic',
			'status'      => 'approved',
		));
		$run       = $this->preview($author_id, AIPS_Unified_Schedule_Service::TYPE_AUTHOR_POST);
		$blueprint = $this->preview($author_id, AIPS_Unified_Schedule_Service::TYPE_BLUEPRINT);

		$generator = new AIPS_Author_Post_Generator();
		$property  = new ReflectionProperty($generator, 'generator');
		$property->setAccessible(true);
		$property->setValue($generator, new class {
			public function generate_post($context) { return 123; }
		});
		$author = (new AIPS_Authors_Repository())->get_by_id($author_id);
		$this->assertSame(array(123), $generator->generate_posts_for_author($author, null, 'manual', true));

		$stored = (int) (new AIPS_Authors_Repository())->get_by_id($author_id)->post_generation_next_run;
		$this->assertSame($now + $expected_offset, $stored);
		$this->assertStringContainsString($this->display($stored), $run['modes']['advance']);
		$this->assertStringContainsString($this->display($stored), $blueprint['modes']['advance']);
	}

	public function test_blueprint_with_one_paused_stage_shows_notice() {
		$author_id = $this->create_author(array(
			'topic_generation_is_active' => 1,
			'post_generation_is_active'  => 0,
		));
		$run = $this->preview($author_id, AIPS_Unified_Schedule_Service::TYPE_BLUEPRINT);

		$this->assertContains(
			'The posts stage is paused, but Run Now will still run it without turning it back on.',
			$run['notices']
		);
	}

	public function test_notices_cover_half_open_and_error_states() {
		$author_id = $this->create_author();
		$preview   = new AIPS_Schedule_Run_Preview();
		$row       = array(
			'id'            => $author_id,
			'author_id'     => $author_id,
			'type'          => AIPS_Unified_Schedule_Service::TYPE_AUTHOR_POST,
			'is_active'     => 1,
			'frequency'     => 'daily',
			'next_run'      => time() + HOUR_IN_SECONDS,
			'last_run'      => 0,
			'circuit_state' => 'half_open',
		);

		$half_open = $preview->build($row, array());
		$this->assertContains('This schedule is recovering from recent failures.', $half_open['notices']);

		$row['circuit_state'] = 'closed';
		$error_with_msg       = $preview->build($row, array('state' => 'error', 'last_error' => array('message' => 'Timeout')));
		$this->assertContains('The last run failed: Timeout', $error_with_msg['notices']);

		$error_no_msg = $preview->build($row, array('state' => 'error'));
		$this->assertContains('The last run failed.', $error_no_msg['notices']);
	}

	public function test_preview_names_the_date_run_now_sets_under_timing_rules() {
		$next_run = time() + DAY_IN_SECONDS;
		$blocked  = wp_date('Y-m-d', $next_run + DAY_IN_SECONDS);
		$id       = $this->create_schedule($this->create_template(), array(
			'frequency'      => 'daily',
			'next_run'       => $next_run,
			'blackout_dates' => $blocked,
		));
		$advance  = $this->preview($id)['modes']['advance'];

		$generator = $this->createMock(AIPS_Generator::class);
		$generator->method('generate_post')->willReturnCallback(function() {
			return self::factory()->post->create();
		});
		$service = new AIPS_Schedule_Generation_Service(new AIPS_Schedule_Repository());
		$service->set_generator($generator);
		$service->process_single_schedule($id);
		$moved = (int) (new AIPS_Schedule_Repository())->get_by_id($id)->next_run;

		$this->assertGreaterThan($blocked, wp_date('Y-m-d', $moved));
		$this->assertStringContainsString('moves to ' . $this->display($moved), $advance);
	}

	public function test_post_type_rules_are_listed_separately() {
		$id = $this->create_campaign_schedule('');
		(new AIPS_Schedule_Repository())->update($id, array('post_type_rules' => wp_json_encode(array(
			array('post_type' => 'post', 'quantity' => 2),
			array('post_type' => 'page', 'quantity' => 1),
		))));

		$fields = array_map(array($this, 'fields'), $this->preview($id)['sources']);

		$this->assertSame(array('2 posts', '1 post'), wp_list_pluck($fields, 'Output'));
		$this->assertSame(array('Post', 'Page'), wp_list_pluck($fields, 'Post type'));
	}

	public function test_campaign_schedule_without_its_own_template_still_lists_what_runs() {
		$id = $this->create_campaign_schedule(AIPS_Campaign_Schedule_Plan::ALL);
		(new AIPS_Schedule_Repository())->update($id, array('template_id' => 999999));

		$run = $this->preview($id);

		$this->assertSame(array(), $run['notices']);
		$this->assertSame(array('First', 'Second'), wp_list_pluck($run['sources'], 'name'));
	}
}

<?php
/**
 * Tests for AIPS_History_Filters.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_History_Filters extends WP_UnitTestCase {

	public function tearDown(): void {
		wp_set_current_user(0);
		parent::tearDown();
	}

	public function test_from_request_reads_and_sanitizes_every_filter() {
		$filters = AIPS_History_Filters::from_request(array(
			'status'         => ' failed <b>',
			'search'         => "Weekly \\'roundup\\'",
			'domain'         => 'Generation_Runs',
			'actor'          => 'System!',
			'post_type'      => 'Post',
			'correlation_id' => 'abc-123',
			'date_from'      => '2026-12-01',
			'date_to'        => '2026-12-17',
			'paged'          => '3',
		));

		$this->assertSame('failed', $filters->status);
		$this->assertSame("Weekly 'roundup'", $filters->search);
		$this->assertSame('generation_runs', $filters->domain);
		$this->assertSame('system', $filters->actor);
		$this->assertSame('post', $filters->post_type);
		$this->assertSame('abc-123', $filters->correlation_id);
		$this->assertSame('2026-12-01', $filters->date_from);
		$this->assertSame('2026-12-17', $filters->date_to);
		$this->assertSame(3, $filters->page);
	}

	public function test_from_request_defaults_when_empty() {
		$filters = AIPS_History_Filters::from_request(array());

		$this->assertSame('', $filters->status);
		$this->assertSame('', $filters->search);
		$this->assertSame(1, $filters->page);
	}

	public function test_page_is_at_least_one() {
		$this->assertSame(1, AIPS_History_Filters::from_request(array('paged' => '0'))->page);
		$this->assertSame(1, AIPS_History_Filters::from_request(array('paged' => '-4'))->page);
	}

	public function test_search_key_can_be_s_for_the_admin_page() {
		$filters = AIPS_History_Filters::from_request(array('s' => 'needle', 'search' => 'ignored'), 's');

		$this->assertSame('needle', $filters->search);
	}

	public function test_to_query_args_includes_filters_and_extra_args() {
		$filters = AIPS_History_Filters::from_request(array('status' => 'completed', 'paged' => '2'));

		$args = $filters->to_query_args(array('per_page' => 25, 'fields' => 'list'));

		$this->assertSame(2, $args['page']);
		$this->assertSame('completed', $args['status']);
		$this->assertSame('', $args['search']);
		$this->assertSame(25, $args['per_page']);
		$this->assertSame('list', $args['fields']);
		$this->assertArrayHasKey('correlation_id', $args);
		$this->assertArrayHasKey('date_from', $args);
		$this->assertArrayHasKey('date_to', $args);
	}

	public function test_extra_args_override_filter_page() {
		$filters = AIPS_History_Filters::from_request(array('paged' => '5'));

		$this->assertSame(1, $filters->to_query_args(array('page' => 1))['page']);
	}

	public function test_campaign_id_is_read_and_added_only_when_set() {
		$filters = AIPS_History_Filters::from_request(array('campaign_id' => '12'));

		$this->assertSame(12, $filters->campaign_id);
		$this->assertSame(12, $filters->to_query_args()['campaign_id']);
		$this->assertSame(array('campaign_id' => 12), $filters->stats_filters());
	}

	public function test_no_campaign_means_no_campaign_scope() {
		$filters = AIPS_History_Filters::from_request(array('campaign_id' => '0'));

		$this->assertSame(0, $filters->campaign_id);
		$this->assertArrayNotHasKey('campaign_id', $filters->to_query_args());
		$this->assertSame(array(), $filters->stats_filters());
		$this->assertSame(0, AIPS_History_Filters::from_request(array('campaign_id' => array('5')))->campaign_id);
	}

	public function test_per_page_uses_user_option_and_caps_it() {
		$user_id = self::factory()->user->create(array('role' => 'administrator'));
		wp_set_current_user($user_id);

		$this->assertSame(AIPS_History_Filters::DEFAULT_PER_PAGE, AIPS_History_Filters::per_page());

		update_user_meta($user_id, 'aips_history_per_page', 20);
		$this->assertSame(20, AIPS_History_Filters::per_page());

		update_user_meta($user_id, 'aips_history_per_page', 5000);
		$this->assertSame(AIPS_History_Filters::MAX_PER_PAGE, AIPS_History_Filters::per_page());
	}

	public function test_per_page_falls_back_without_a_user() {
		wp_set_current_user(0);

		$this->assertSame(30, AIPS_History_Filters::per_page(30));
	}
}

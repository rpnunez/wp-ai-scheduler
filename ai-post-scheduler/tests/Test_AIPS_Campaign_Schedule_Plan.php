<?php
/**
 * Tests for AIPS_Campaign_Schedule_Plan.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Campaign_Schedule_Plan extends WP_UnitTestCase {

	/**
	 * Plan backed by a campaigns repository stub.
	 *
	 * @param object[] $rows Template rows returned for any campaign.
	 * @return AIPS_Campaign_Schedule_Plan
	 */
	private function plan_with_rows( array $rows ) {
		$campaigns = $this->getMockBuilder( 'AIPS_Campaigns_Repository' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_templates_by_campaign' ) )
			->getMock();
		$campaigns->method( 'get_templates_by_campaign' )->willReturn( $rows );

		return new AIPS_Campaign_Schedule_Plan( $campaigns );
	}

	/**
	 * @return object[]
	 */
	private function three_templates_one_paused() {
		return array(
			(object) array( 'id' => 11, 'name' => 'First', 'is_active' => 1 ),
			(object) array( 'id' => 12, 'name' => 'Paused', 'is_active' => 0 ),
			(object) array( 'id' => 13, 'name' => 'Third', 'is_active' => 1 ),
		);
	}

	public function test_is_campaign_pattern() {
		$this->assertTrue( AIPS_Campaign_Schedule_Plan::is_campaign_pattern( 'campaign_rotate' ) );
		$this->assertTrue( AIPS_Campaign_Schedule_Plan::is_campaign_pattern( 'campaign_all' ) );
		$this->assertFalse( AIPS_Campaign_Schedule_Plan::is_campaign_pattern( 'sequential' ) );
		$this->assertFalse( AIPS_Campaign_Schedule_Plan::is_campaign_pattern( null ) );
	}

	public function test_build_returns_null_for_non_campaign_schedules() {
		$plan = $this->plan_with_rows( $this->three_templates_one_paused() );

		$this->assertNull( $plan->build( (object) array( 'rotation_pattern' => 'sequential', 'campaign_id' => 5 ), 2 ) );
		$this->assertNull( $plan->build( (object) array( 'rotation_pattern' => 'campaign_all', 'campaign_id' => 0 ), 2 ) );
	}

	public function test_build_errors_when_campaign_has_no_active_templates() {
		$plan = $this->plan_with_rows(
			array( (object) array( 'id' => 12, 'name' => 'Paused', 'is_active' => 0 ) )
		);

		$result = $plan->build( (object) array( 'rotation_pattern' => 'campaign_all', 'campaign_id' => 5 ), 1 );

		$this->assertWPError( $result );
		$this->assertSame( 'no_campaign_templates', $result->get_error_code() );
	}

	public function test_build_all_uses_every_active_template() {
		$plan = $this->plan_with_rows( $this->three_templates_one_paused() );

		$result = $plan->build( (object) array( 'rotation_pattern' => 'campaign_all', 'campaign_id' => 5 ), 2 );

		$this->assertSame( 'campaign_all', $result['mode'] );
		$this->assertSame( 5, $result['campaign_id'] );
		$this->assertSame( array( 11, 13 ), $result['template_ids'] );
		$this->assertSame( 2, $result['per_template'] );
		$this->assertSame( 4, $result['total'] );
		$this->assertNull( $result['next_cursor'] );
	}

	public function test_build_rotate_uses_cursor_and_wraps() {
		$plan = $this->plan_with_rows( $this->three_templates_one_paused() );

		$first = $plan->build(
			(object) array( 'rotation_pattern' => 'campaign_rotate', 'campaign_id' => 5, 'campaign_template_cursor' => 0 ),
			3
		);
		$this->assertSame( array( 11 ), $first['template_ids'] );
		$this->assertSame( 3, $first['total'] );
		$this->assertSame( 1, $first['next_cursor'] );

		$second = $plan->build(
			(object) array( 'rotation_pattern' => 'campaign_rotate', 'campaign_id' => 5, 'campaign_template_cursor' => 1 ),
			3
		);
		$this->assertSame( array( 13 ), $second['template_ids'] );
		$this->assertSame( 0, $second['next_cursor'] );

		// A cursor past the end (a template was unlinked) wraps instead of failing.
		$wrapped = $plan->build(
			(object) array( 'rotation_pattern' => 'campaign_rotate', 'campaign_id' => 5, 'campaign_template_cursor' => 5 ),
			1
		);
		$this->assertSame( array( 13 ), $wrapped['template_ids'] );
	}

	public function test_build_treats_zero_quantity_as_one() {
		$plan = $this->plan_with_rows( $this->three_templates_one_paused() );

		$result = $plan->build( (object) array( 'rotation_pattern' => 'campaign_all', 'campaign_id' => 5 ), 0 );

		$this->assertSame( 1, $result['per_template'] );
		$this->assertSame( 2, $result['total'] );
	}

	public function test_template_id_for_index_groups_posts_by_template() {
		$plan = array(
			'template_ids' => array( 11, 13 ),
			'per_template' => 2,
		);

		$this->assertSame( 11, AIPS_Campaign_Schedule_Plan::template_id_for_index( $plan, 0 ) );
		$this->assertSame( 11, AIPS_Campaign_Schedule_Plan::template_id_for_index( $plan, 1 ) );
		$this->assertSame( 13, AIPS_Campaign_Schedule_Plan::template_id_for_index( $plan, 2 ) );
		$this->assertSame( 13, AIPS_Campaign_Schedule_Plan::template_id_for_index( $plan, 3 ) );
		// Past the end stays on the last template.
		$this->assertSame( 13, AIPS_Campaign_Schedule_Plan::template_id_for_index( $plan, 9 ) );
	}

	public function test_from_run_state_validates_the_stored_plan() {
		$this->assertNull( AIPS_Campaign_Schedule_Plan::from_run_state( null ) );
		$this->assertNull( AIPS_Campaign_Schedule_Plan::from_run_state( array( 'template_ids' => array(), 'campaign_id' => 5 ) ) );
		$this->assertNull( AIPS_Campaign_Schedule_Plan::from_run_state( array( 'template_ids' => array( 11 ) ) ) );
		$this->assertNull( AIPS_Campaign_Schedule_Plan::from_run_state( array( 'template_ids' => array( 0, 'x' ), 'campaign_id' => 5 ) ) );

		$plan = AIPS_Campaign_Schedule_Plan::from_run_state(
			array(
				'template_ids' => array( '11', 13 ),
				'campaign_id'  => '5',
				'per_template' => 0,
			)
		);

		$this->assertSame( array( 11, 13 ), $plan['template_ids'] );
		$this->assertSame( 5, $plan['campaign_id'] );
		$this->assertSame( 1, $plan['per_template'] );
	}

	public function test_load_template_rows_skips_templates_paused_or_unlinked_since_the_plan() {
		$plan = $this->plan_with_rows( $this->three_templates_one_paused() );

		$rows = $plan->load_template_rows(
			array(
				'campaign_id'  => 5,
				'template_ids' => array( 11, 12, 99 ),
			)
		);

		$this->assertSame( array( 11 ), array_keys( $rows ) );
		$this->assertSame( 'First', $rows[11]->name );
	}
}

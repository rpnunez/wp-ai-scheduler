<?php
/**
 * Tests for AIPS_Generation_Context_Factory with campaign-generated posts.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Generation_Context_Factory_Campaign extends WP_UnitTestCase {

	public function test_regeneration_context_keeps_campaign_template_overrides() {
		$template_id = ( new AIPS_Template_Repository() )->create(
			array(
				'name'            => 'Factory campaign template',
				'prompt_template' => 'Write about {{topic}}',
				'post_status'     => 'draft',
			)
		);
		$this->assertNotEmpty( $template_id );

		$campaigns   = AIPS_Campaigns_Repository::instance();
		$campaign_id = $campaigns->create_campaign( array( 'name' => 'Factory campaign' ) );
		$this->assertNotEmpty( $campaign_id );

		$linked = $campaigns->link_template( $campaign_id, $template_id, array( 'post_status' => 'pending' ) );
		$this->assertNotInstanceOf( 'WP_Error', $linked );

		$history_id = ( new AIPS_History_Repository() )->create(
			array(
				'template_id' => $template_id,
				'campaign_id' => $campaign_id,
				'status'      => 'completed',
			)
		);
		$this->assertNotEmpty( $history_id );

		$context = ( new AIPS_Generation_Context_Factory() )->create_from_history_id( $history_id );

		$this->assertIsArray( $context );
		$this->assertInstanceOf( 'AIPS_Campaign_Context', $context['generation_context'] );
		$this->assertSame( 'pending', $context['generation_context']->get_post_status() );
	}
}

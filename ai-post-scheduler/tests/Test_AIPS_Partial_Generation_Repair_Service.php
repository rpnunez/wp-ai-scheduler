<?php
/**
 * Tests for PR 5: AIPS_Partial_Generation_Repair_Service and coordinator placeholder guard.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Partial_Generation_Repair_Service extends WP_UnitTestCase {

	public function test_repair_regenerates_only_invalid_components_and_never_replays_placeholder() {
		$post_id = $this->factory->post->create( array(
			'post_title'   => 'AIPS Generated Post: Security Topic - 2026-12-06',
			'post_excerpt' => 'A valid excerpt that summarizes the security topic.',
			'post_content' => '<p>A valid post body with plenty of detail.</p>',
			'post_status'  => 'draft',
		) );

		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode( array(
			'post_title'     => false,
			'post_excerpt'   => true,
			'featured_image' => true,
			'post_content'   => true,
		) ) );
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
		update_post_meta( $post_id, AIPS_Post_Manager::META_PLACEHOLDER_COMPONENTS, wp_json_encode( array( 'post_title' ) ) );
		update_post_meta( $post_id, AIPS_Post_Manager::META_ORIGINAL_POST_STATUS, 'publish' );

		$regen_service = $this->createMock( AIPS_Component_Regeneration_Service::class );
		$regen_service->method( 'get_generation_context' )->willReturn( array(
			'generation_context' => null,
		) );
		$regen_service->expects( $this->never() )->method( 'regenerate_content' );
		$regen_service->expects( $this->never() )->method( 'regenerate_excerpt' );
		$regen_service->expects( $this->never() )->method( 'regenerate_featured_image' );
		$regen_service->expects( $this->once() )
			->method( 'regenerate_title' )
			->with( $this->callback( function ( $ctx ) {
				return '' === $ctx['current_title'] && '' === $ctx['title_override'];
			} ) )
			->willReturn( 'Hardening WordPress Cron Against Outages' );

		$history_repo = $this->createMock( AIPS_History_Repository_Interface::class );
		$history_repo->method( 'get_history' )->willReturn( array(
			'items' => array( (object) array( 'id' => 99 ) ),
		) );

		$service = new AIPS_Partial_Generation_Repair_Service(
			$regen_service,
			new AIPS_Generation_Component_Validator(),
			new AIPS_Post_Manager(),
			$history_repo
		);

		$result = $service->repair( $post_id, false );

		$this->assertSame( AIPS_Partial_Generation_Repair_Service::STATE_COMPLETE, $result['status'] );
		$this->assertSame( array( 'post_title' ), $result['repaired'] );
		$this->assertSame( 'false', get_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( 'Hardening WordPress Cron Against Outages', get_the_title( $post_id ) );
	}

	public function test_three_non_systemic_failures_set_partial_exhausted_and_stop() {
		$post_id = $this->factory->post->create( array(
			'post_title'   => 'AIPS Generated Post: Failing Topic - 2026-12-06',
			'post_excerpt' => 'Valid excerpt for failing topic.',
			'post_content' => '<p>Valid body content.</p>',
			'post_status'  => 'draft',
		) );

		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode( array(
			'post_title'     => false,
			'post_excerpt'   => true,
			'featured_image' => true,
			'post_content'   => true,
		) ) );
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_RETRY, array(
			'count'         => 2,
			'last_error'    => 'prev error',
			'next_retry_at' => time() - 60,
			'per_component' => array( 'post_title' ),
		) );

		$regen_service = $this->createMock( AIPS_Component_Regeneration_Service::class );
		$regen_service->method( 'get_generation_context' )->willReturn( array(
			'generation_context' => null,
		) );
		$regen_service->expects( $this->once() )
			->method( 'regenerate_title' )
			->willReturn( new WP_Error( 'generation_failed', 'Model returned empty title' ) );

		$history_repo = $this->createMock( AIPS_History_Repository_Interface::class );
		$history_repo->method( 'get_history' )->willReturn( array(
			'items' => array( (object) array( 'id' => 100 ) ),
		) );

		$service = new AIPS_Partial_Generation_Repair_Service(
			$regen_service,
			new AIPS_Generation_Component_Validator(),
			new AIPS_Post_Manager(),
			$history_repo
		);

		$res = $service->repair( $post_id, false );
		$this->assertSame( AIPS_Partial_Generation_Repair_Service::STATE_PARTIAL_EXHAUSTED, $res['status'] );
		$this->assertSame( 'draft', get_post_status( $post_id ) );

		// Subsequent non-forced repair must stop immediately without calling regen_service.
		$blocked = $service->repair( $post_id, false );
		$this->assertInstanceOf( 'WP_Error', $blocked );
		$this->assertSame( 'partial_exhausted', $blocked->get_error_code() );
	}

	public function test_systemic_error_defers_without_incrementing_retry_count() {
		$post_id = $this->factory->post->create( array(
			'post_title'   => 'AIPS Generated Post: Outage - 2026-12-06',
			'post_excerpt' => 'Valid excerpt.',
			'post_content' => '<p>Valid body.</p>',
			'post_status'  => 'draft',
		) );

		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode( array(
			'post_title'     => false,
			'post_excerpt'   => true,
			'featured_image' => true,
			'post_content'   => true,
		) ) );
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_RETRY, array(
			'count'         => 1,
			'last_error'    => '',
			'next_retry_at' => 0,
			'per_component' => array( 'post_title' ),
		) );

		$regen_service = $this->createMock( AIPS_Component_Regeneration_Service::class );
		$regen_service->method( 'get_generation_context' )->willReturn( array(
			'generation_context' => null,
		) );
		$regen_service->expects( $this->once() )
			->method( 'regenerate_title' )
			->willReturn( new WP_Error( 'circuit_breaker_open', 'Breaker open' ) );

		$history_repo = $this->createMock( AIPS_History_Repository_Interface::class );
		$history_repo->method( 'get_history' )->willReturn( array(
			'items' => array( (object) array( 'id' => 101 ) ),
		) );

		$service = new AIPS_Partial_Generation_Repair_Service(
			$regen_service,
			new AIPS_Generation_Component_Validator(),
			new AIPS_Post_Manager(),
			$history_repo
		);

		$res = $service->repair( $post_id, false );
		$this->assertInstanceOf( 'WP_Error', $res );
		$this->assertSame( 'circuit_breaker_open', $res->get_error_code() );

		$retry_meta = get_post_meta( $post_id, AIPS_Partial_Generation_Repair_Service::META_GENERATION_RETRY, true );
		$this->assertSame( 1, (int) $retry_meta['count'], 'Systemic error must not increment repair retry count.' );
		$this->assertGreaterThan( time(), (int) $retry_meta['next_retry_at'] );
	}
}

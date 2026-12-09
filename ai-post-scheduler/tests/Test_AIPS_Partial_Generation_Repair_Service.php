<?php
/**
 * Tests for PR 5: AIPS_Partial_Generation_Repair_Service and coordinator placeholder guard.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Partial_Generation_Repair_Service extends WP_UnitTestCase {

	/** @dataProvider repair_throwables */
	public function test_repair_converts_throwables_and_releases_lock( $throwable ) {
		$post_id = $this->factory->post->create();
		$manager = $this->createMock( AIPS_Post_Manager::class );
		$manager->method( 'reconcile_generation_status_meta_from_post' )->willThrowException( $throwable );
		$service = new AIPS_Partial_Generation_Repair_Service( null, null, $manager );
		$result = $service->repair( $post_id, true );
		$this->assertWPError( $result );
		$this->assertSame( 'repair_failed', $result->get_error_code() );
		$this->assertSame( $throwable->getMessage(), $result->get_error_message() );
		$this->assertSame( $throwable, $result->get_error_data()['exception'] );
		$this->assertFalse( get_option( 'aips_lock_partial_repair_' . $post_id ) );
		$this->assertTrue( AIPS_Lock::acquire( 'partial_repair_' . $post_id ) );
		AIPS_Lock::release( 'partial_repair_' . $post_id );
	}

	public static function repair_throwables(): array {
		return array( array( new Exception( 'Repair exception' ) ), array( new Error( 'Repair error' ) ) );
	}

	public function test_force_does_not_bypass_active_repair_lock() {
		$post_id = $this->factory->post->create();
		$key = 'partial_repair_' . $post_id;
		$manager = $this->createMock( AIPS_Post_Manager::class );
		$manager->expects( $this->never() )->method( 'reconcile_generation_status_meta_from_post' );
		$service = new AIPS_Partial_Generation_Repair_Service( null, null, $manager );
		$this->assertTrue( AIPS_Lock::acquire( $key ) );
		try {
			$result = $service->repair( $post_id, true );
			$this->assertSame( 'repair_in_progress', $result->get_error_code() );
			$this->assertTrue( AIPS_Lock::is_locked( $key ) );
		} finally {
			AIPS_Lock::release( $key );
		}
	}

	public function test_expired_repair_lock_is_reclaimed_and_error_return_releases_it() {
		$post_id = $this->factory->post->create();
		$key = 'aips_lock_partial_repair_' . $post_id;
		add_option( $key, array( 'token' => 'dead-worker', 'expires_at' => time() - 1 ), '', false );
		$manager = $this->createMock( AIPS_Post_Manager::class );
		$manager->expects( $this->once() )->method( 'reconcile_generation_status_meta_from_post' )->willReturn( null );
		$service = new AIPS_Partial_Generation_Repair_Service( null, null, $manager );
		$result = $service->repair( $post_id );
		$this->assertSame( 'reconcile_failed', $result->get_error_code() );
		$this->assertFalse( get_option( $key ) );
	}

	public function test_scheduled_repairs_skip_locked_candidate_without_consuming_budget() {
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		$locked = $this->factory->post->create( array( 'post_status' => 'draft' ) );
		$available = $this->factory->post->create( array( 'post_status' => 'draft' ) );
		foreach ( array( $locked, $available ) as $post_id ) {
			update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
		}
		$manager = $this->createMock( AIPS_Post_Manager::class );
		$manager->expects( $this->once() )->method( 'reconcile_generation_status_meta_from_post' )->with( $available )->willReturn( null );
		$service = new AIPS_Partial_Generation_Repair_Service( null, null, $manager );
		$this->assertTrue( AIPS_Lock::acquire( 'partial_repair_' . $locked ) );
		try {
			$summary = $service->process_scheduled_repairs( 1 );
			$this->assertSame( 1, $summary['attempted'] );
		} finally {
			AIPS_Lock::release( 'partial_repair_' . $locked );
		}
	}

	public function tearDown(): void {
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		parent::tearDown();
	}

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
				return '' === $ctx['current_title'] && ! array_key_exists( 'title_override', $ctx );
			} ) )
			->willReturn( 'Hardening WordPress Cron Against Outages' );

		$history_repo = $this->createMock( AIPS_History_Repository_Interface::class );
		$history_repo->expects( $this->once() )
			->method( 'get_by_post_id' )
			->with( $post_id )
			->willReturn( (object) array( 'id' => 99 ) );
		$history_repo->expects( $this->never() )->method( 'get_history' );

		$service = new AIPS_Partial_Generation_Repair_Service(
			$regen_service,
			new AIPS_Generation_Component_Validator(),
			new AIPS_Post_Manager(),
			$history_repo
		);

		$result = $service->repair( $post_id, false );

		$this->assertSame( AIPS_Partial_Generation_Repair_Service::STATE_COMPLETE, $result['status'] );
		$this->assertSame( array( 'post_title' ), $result['repaired'] );
		$this->assertFalse( get_option( 'aips_lock_partial_repair_' . $post_id ) );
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
		update_post_meta( $post_id, AIPS_Partial_Generation_Repair_Service::META_GENERATION_RETRY, array(
			'count'         => 2,
			'last_error'    => 'prev error',
			'next_retry_at' => time() - 60,
			'per_component' => array( 'post_title' ),
		) );

		$regen_service = $this->createMock( AIPS_Component_Regeneration_Service::class );
		$regen_service->method( 'get_generation_context' )->willReturn( array(
			'generation_context' => null,
		) );
		$regen_service->expects( $this->exactly( 2 ) )
			->method( 'regenerate_title' )
			->willReturn( new WP_Error( 'generation_failed', 'Model returned empty title' ) );

		$history_repo = $this->createMock( AIPS_History_Repository_Interface::class );
		$history_repo->method( 'get_by_post_id' )->willReturn( (object) array( 'id' => 100 ) );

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

		// Forced retry that also fails must increment retry count monotonically (3 -> 4), not reset to 1.
		$forced = $service->repair( $post_id, true );
		$this->assertSame( AIPS_Partial_Generation_Repair_Service::STATE_PARTIAL_EXHAUSTED, $forced['status'] );
		$retry_meta = get_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_RETRY, true );
		$this->assertSame( 4, (int) $retry_meta['count'] );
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
		update_post_meta( $post_id, AIPS_Partial_Generation_Repair_Service::META_GENERATION_RETRY, array(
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
		$history_repo->method( 'get_by_post_id' )->willReturn( (object) array( 'id' => 101 ) );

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

	public function test_repair_accepts_short_two_char_title_and_preserves_backslashes() {
		$post_id = $this->factory->post->create( array(
			'post_title'   => 'AIPS Generated Post: Short Title - 2026-12-06',
			'post_excerpt' => 'Valid excerpt for backslash test.',
			'post_content' => '',
			'post_status'  => 'draft',
		) );

		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode( array(
			'post_title'     => false,
			'post_excerpt'   => true,
			'featured_image' => true,
			'post_content'   => false,
		) ) );
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
		update_post_meta( $post_id, AIPS_Post_Manager::META_ORIGINAL_POST_STATUS, 'draft' );

		$content_with_backslashes = '<p>Use C:\\wp-content\\plugins and \\alpha + \\beta.</p>';

		$regen_service = $this->createMock( AIPS_Component_Regeneration_Service::class );
		$regen_service->method( 'get_generation_context' )->willReturn( array(
			'generation_context' => null,
		) );
		$regen_service->expects( $this->once() )
			->method( 'regenerate_content' )
			->willReturn( $content_with_backslashes );
		$regen_service->expects( $this->once() )
			->method( 'regenerate_title' )
			->willReturn( 'AI' );

		$history_repo = $this->createMock( AIPS_History_Repository_Interface::class );
		$history_repo->method( 'get_by_post_id' )->willReturn( (object) array( 'id' => 102 ) );

		$service = new AIPS_Partial_Generation_Repair_Service(
			$regen_service,
			new AIPS_Generation_Component_Validator(),
			new AIPS_Post_Manager(),
			$history_repo
		);

		$res = $service->repair( $post_id, false );
		$this->assertSame( AIPS_Partial_Generation_Repair_Service::STATE_COMPLETE, $res['status'] );
		$this->assertSame( 'AI', get_the_title( $post_id ) );
		$this->assertSame( $content_with_backslashes, get_post_field( 'post_content', $post_id ) );
	}

	public function test_repair_attaches_featured_image_and_rejects_invalid_attachment() {
		$post_id = $this->factory->post->create( array(
			'post_title'   => 'Featured Image Repair Post',
			'post_excerpt' => 'Valid excerpt for featured image repair.',
			'post_content' => '<p>Valid body content.</p>',
			'post_status'  => 'draft',
		) );
		$attachment_id = $this->factory->attachment->create_object(
			'featured.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			)
		);
		update_post_meta( $attachment_id, '_wp_attachment_metadata', array(
			'width'  => 100,
			'height' => 100,
			'file'   => 'featured.jpg',
		) );

		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode( array(
			'post_title'     => true,
			'post_excerpt'   => true,
			'featured_image' => false,
			'post_content'   => true,
		) ) );
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
		update_post_meta( $post_id, AIPS_Post_Manager::META_ORIGINAL_POST_STATUS, 'publish' );

		$regen_service = $this->createMock( AIPS_Component_Regeneration_Service::class );
		$regen_service->method( 'get_generation_context' )->willReturn( array(
			'generation_context' => null,
		) );
		$regen_service->expects( $this->once() )
			->method( 'regenerate_featured_image' )
			->willReturn( array(
				'attachment_id' => $attachment_id,
				'url'           => 'https://example.com/image.jpg',
			) );

		$history_repo = $this->createMock( AIPS_History_Repository_Interface::class );
		$history_repo->method( 'get_by_post_id' )->willReturn( (object) array( 'id' => 103 ) );

		$service = new AIPS_Partial_Generation_Repair_Service(
			$regen_service,
			new AIPS_Generation_Component_Validator(),
			new AIPS_Post_Manager(),
			$history_repo
		);

		$res = $service->repair( $post_id, false );
		$this->assertSame( AIPS_Partial_Generation_Repair_Service::STATE_COMPLETE, $res['status'] );
		$this->assertSame( array( 'featured_image' ), $res['repaired'] );
		$this->assertSame( $attachment_id, (int) get_post_thumbnail_id( $post_id ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
	}

	public function test_repair_rejects_missing_or_non_image_featured_attachment() {
		$post_id = $this->factory->post->create( array(
			'post_title'   => 'Bad Featured Attachment Post',
			'post_excerpt' => 'Valid excerpt.',
			'post_content' => '<p>Valid body.</p>',
			'post_status'  => 'draft',
		) );

		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode( array(
			'post_title'     => true,
			'post_excerpt'   => true,
			'featured_image' => false,
			'post_content'   => true,
		) ) );
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
		update_post_meta( $post_id, AIPS_Post_Manager::META_ORIGINAL_POST_STATUS, 'publish' );

		$regen_service = $this->createMock( AIPS_Component_Regeneration_Service::class );
		$regen_service->method( 'get_generation_context' )->willReturn( array(
			'generation_context' => null,
		) );
		$regen_service->expects( $this->once() )
			->method( 'regenerate_featured_image' )
			->willReturn( array(
				'attachment_id' => 0,
				'url'           => '',
			) );

		$history_repo = $this->createMock( AIPS_History_Repository_Interface::class );
		$history_repo->method( 'get_by_post_id' )->willReturn( (object) array( 'id' => 104 ) );

		$service = new AIPS_Partial_Generation_Repair_Service(
			$regen_service,
			new AIPS_Generation_Component_Validator(),
			new AIPS_Post_Manager(),
			$history_repo
		);

		$res = $service->repair( $post_id, false );
		$this->assertSame( AIPS_Partial_Generation_Repair_Service::STATE_PARTIAL_RETRYABLE, $res['status'] );
		$this->assertArrayHasKey( 'featured_image', $res['errors'] );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $post_id ) );
	}

	public function test_repair_detects_and_repairs_invalid_post_images() {
		$post_id = $this->factory->post->create( array(
			'post_title'   => 'Content Images Repair Post',
			'post_excerpt' => 'Valid excerpt for content images.',
			'post_content' => '<p>Intro</p><!-- aips-image-placeholder id="1" --><p>Outro</p>',
			'post_status'  => 'draft',
		) );
		$attachment_id = $this->factory->attachment->create_object(
			'img.png',
			0,
			array(
				'post_mime_type' => 'image/png',
				'post_status'    => 'inherit',
			)
		);
		update_post_meta( $attachment_id, '_wp_attachment_metadata', array(
			'width'  => 100,
			'height' => 100,
			'file'   => 'img.png',
		) );

		$generated_repo = new AIPS_Post_Images_Generated_Repository();
		$row_id = $generated_repo->create( array(
			'post_id'       => $post_id,
			'image_index'   => 1,
			'attachment_id' => 0,
			'status'        => 'failed',
			'error_message' => 'Timeout',
		) );

		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode( array(
			'post_title'     => true,
			'post_excerpt'   => true,
			'featured_image' => true,
			'post_content'   => true,
			'post_images'    => false,
		) ) );
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
		update_post_meta( $post_id, AIPS_Post_Manager::META_ORIGINAL_POST_STATUS, 'publish' );

		$updated_html = '<p>Intro</p><figure data-aips-image-id="' . $row_id . '" class="wp-block-image"><img class="wp-image-' . $attachment_id . '" src="https://example.com/img.png" alt="" /></figure><p>Outro</p>';

		$regen_service = $this->createMock( AIPS_Component_Regeneration_Service::class );
		$regen_service->method( 'get_generation_context' )->willReturn( array(
			'generation_context' => null,
		) );
		$regen_service->expects( $this->once() )
			->method( 'regenerate_post_images' )
			->with( $this->anything(), $row_id )
			->willReturn( array(
				'post_images' => array(
					array(
						'id'            => $row_id,
						'status'        => 'completed',
						'attachment_id' => $attachment_id,
					),
				),
				'content'     => $updated_html,
			) );

		$history_repo = $this->createMock( AIPS_History_Repository_Interface::class );
		$history_repo->method( 'get_by_post_id' )->willReturn( (object) array( 'id' => 105 ) );

		$service = new AIPS_Partial_Generation_Repair_Service(
			$regen_service,
			new AIPS_Generation_Component_Validator(),
			new AIPS_Post_Manager(),
			$history_repo
		);

		$res = $service->repair( $post_id, false );
		$this->assertSame( AIPS_Partial_Generation_Repair_Service::STATE_COMPLETE, $res['status'] );
		$this->assertContains( 'post_images', $res['repaired'] );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( 'completed', $generated_repo->get_by_id( $row_id )->status );
		$this->assertSame( $attachment_id, (int) $generated_repo->get_by_id( $row_id )->attachment_id );
	}

	public function test_repair_attempts_optional_post_slug_and_records_error_without_blocking_completion() {
		global $wpdb;

		$post_id = $this->factory->post->create( array(
			'post_title'   => 'Optional Slug Repair Post',
			'post_excerpt' => '',
			'post_content' => '<p>Valid body content.</p>',
			'post_status'  => 'draft',
		) );
		$wpdb->update( $wpdb->posts, array( 'post_name' => '' ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );

		// Create a real history row so finalize_complete_post() -> sync_generation_status_for_post() updates it.
		$real_history_repo = new AIPS_History_Repository();
		$history_id = $real_history_repo->create( array(
			'post_id'         => $post_id,
			'creation_method' => 'manual',
			'status'          => 'partial',
			'record_kind'     => 'generation',
		) );

		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode( array(
			'post_title'     => true,
			'post_excerpt'   => false,
			'featured_image' => true,
			'post_content'   => true,
			'post_slug'      => false,
		) ) );
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
		update_post_meta( $post_id, AIPS_Post_Manager::META_ORIGINAL_POST_STATUS, 'draft' );

		$gen_ctx = $this->createMock( AIPS_Generation_Context::class );
		$gen_ctx->method( 'should_generate_slug' )->willReturn( true );
		$gen_ctx->method( 'get_post_status' )->willReturn( 'draft' );

		$regen_service = $this->createMock( AIPS_Component_Regeneration_Service::class );
		$regen_service->method( 'get_generation_context' )->willReturn( array(
			'generation_context' => $gen_ctx,
		) );
		$regen_service->expects( $this->once() )
			->method( 'regenerate_excerpt' )
			->willReturn( 'Valid repaired excerpt for optional slug test.' );
		// Invalid slug returned (unresolved placeholder) -> error recorded, yet post still completes.
		$regen_service->expects( $this->once() )
			->method( 'regenerate_slug' )
			->willReturn( '{{bad_slug}}' );

		$service = new AIPS_Partial_Generation_Repair_Service(
			$regen_service,
			new AIPS_Generation_Component_Validator(),
			new AIPS_Post_Manager(),
			$real_history_repo
		);

		$res = $service->repair( $post_id, false );
		$this->assertSame( AIPS_Partial_Generation_Repair_Service::STATE_COMPLETE, $res['status'] );
		$this->assertContains( 'post_excerpt', $res['repaired'] );
		$this->assertArrayHasKey( 'post_slug', $res['errors'] );
		$this->assertSame( 'completed', $real_history_repo->get_by_id( $history_id )->status );
	}

	public function test_repair_zero_post_id_and_permanent_context_error_backoff() {
		$service = new AIPS_Partial_Generation_Repair_Service();
		$zero_res = $service->repair( 0, false );
		$this->assertInstanceOf( 'WP_Error', $zero_res );
		$this->assertSame( 'post_not_found', $zero_res->get_error_code() );

		$post_id = $this->factory->post->create( array(
			'post_title'   => 'AIPS Generated Post: Orphaned - 2026-12-06',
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

		$history_repo = $this->createMock( AIPS_History_Repository_Interface::class );
		$history_repo->method( 'get_by_post_id' )->willReturn( null );

		$orphan_service = new AIPS_Partial_Generation_Repair_Service(
			$this->createMock( AIPS_Component_Regeneration_Service::class ),
			new AIPS_Generation_Component_Validator(),
			new AIPS_Post_Manager(),
			$history_repo
		);

		$err = $orphan_service->repair( $post_id, false );
		$this->assertInstanceOf( 'WP_Error', $err );
		$this->assertSame( 'no_history', $err->get_error_code() );

		$retry_meta = get_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_RETRY, true );
		$this->assertSame( 1, (int) $retry_meta['count'] );
		$this->assertGreaterThan( time(), (int) $retry_meta['next_retry_at'] );
		$this->assertSame( AIPS_Partial_Generation_Repair_Service::STATE_PARTIAL_RETRYABLE, get_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_STATE, true ) );
	}

	public function test_process_scheduled_repairs_kill_switch_cap_zero_and_no_limit_starvation() {
		// 1. Kill switch blocks scheduled repairs.
		update_option( 'aips_prevent_scheduled_ai_generation', 1 );
		$service = new AIPS_Partial_Generation_Repair_Service();
		$killed  = $service->process_scheduled_repairs( 3 );
		$this->assertSame( array( 'attempted' => 0, 'repaired' => 0, 'exhausted' => 0 ), $killed );
		delete_option( 'aips_prevent_scheduled_ai_generation' );

		// 2. Cap <= 0 returns early without querying.
		$zero_cap = $service->process_scheduled_repairs( 0 );
		$this->assertSame( array( 'attempted' => 0, 'repaired' => 0, 'exhausted' => 0 ), $zero_cap );

		// 3. Three newer drafts in backoff must not starve one older due draft.
		$due_post_id = $this->factory->post->create( array(
			'post_title'   => 'AIPS Generated Post: Due Draft',
			'post_excerpt' => 'Valid excerpt.',
			'post_content' => '<p>Valid body.</p>',
			'post_status'  => 'draft',
		) );
		update_post_meta( $due_post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode( array(
			'post_title'     => false,
			'post_excerpt'   => true,
			'featured_image' => true,
			'post_content'   => true,
		) ) );
		update_post_meta( $due_post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
		update_post_meta( $due_post_id, AIPS_Post_Manager::META_GENERATION_RETRY, array(
			'count'         => 0,
			'next_retry_at' => time() - 60,
		) );

		for ( $i = 0; $i < 3; $i++ ) {
			$deferred_id = $this->factory->post->create( array(
				'post_title'   => 'AIPS Generated Post: Deferred Draft ' . $i,
				'post_excerpt' => 'Valid excerpt.',
				'post_content' => '<p>Valid body.</p>',
				'post_status'  => 'draft',
			) );
			update_post_meta( $deferred_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode( array(
				'post_title'     => false,
				'post_excerpt'   => true,
				'featured_image' => true,
				'post_content'   => true,
			) ) );
			update_post_meta( $deferred_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
			update_post_meta( $deferred_id, AIPS_Post_Manager::META_GENERATION_RETRY, array(
				'count'         => 1,
				'next_retry_at' => time() + 3600,
			) );
		}

		$regen_service = $this->createMock( AIPS_Component_Regeneration_Service::class );
		$regen_service->method( 'get_generation_context' )->willReturn( array(
			'generation_context' => null,
		) );
		$regen_service->expects( $this->once() )
			->method( 'regenerate_title' )
			->willReturn( 'Recovered Due Post Title' );

		$history_repo = $this->createMock( AIPS_History_Repository_Interface::class );
		$history_repo->method( 'get_by_post_id' )->willReturn( (object) array( 'id' => 200 ) );

		$batch_service = new AIPS_Partial_Generation_Repair_Service(
			$regen_service,
			new AIPS_Generation_Component_Validator(),
			new AIPS_Post_Manager(),
			$history_repo
		);

		$summary = $batch_service->process_scheduled_repairs( 3 );
		$this->assertSame( 1, $summary['attempted'] );
		$this->assertSame( 1, $summary['repaired'] );
		$this->assertSame( 'Recovered Due Post Title', get_the_title( $due_post_id ) );
	}

	public function test_component_regeneration_and_coordinator_suppress_empty_and_placeholder_titles() {
		$post_id = $this->factory->post->create( array(
			'post_title'   => 'AIPS Generated Post: Placeholder Title',
			'post_content' => '<p>Real post body content.</p>',
			'post_status'  => 'draft',
		) );
		update_post_meta( $post_id, AIPS_Post_Manager::META_PLACEHOLDER_COMPONENTS, wp_json_encode( array( 'post_title' ) ) );

		$gen_ctx = $this->createMock( AIPS_Generation_Context::class );
		$gen_ctx->method( 'get_type' )->willReturn( 'template' );
		$gen_ctx->method( 'get_voice' )->willReturn( null );
		$gen_ctx->method( 'get_topic' )->willReturn( 'Security Topic' );
		$gen_ctx->method( 'should_generate_slug' )->willReturn( true );

		// 1. Excerpt component must not reload placeholder title when current_title = ''.
		$excerpt_gen = $this->createMock( AIPS_Generator::class );
		$excerpt_gen->expects( $this->once() )
			->method( 'generate_excerpt_text' )
			->with(
				'',
				'<p>Real post body content.</p>',
				null,
				'Security Topic',
				$this->anything(),
				$gen_ctx
			)
			->willReturn( 'Clean summary excerpt.' );
		$excerpt_comp = new AIPS_Excerpt_Post_Component( $excerpt_gen );
		$this->assertSame( 'Clean summary excerpt.', $excerpt_comp->regenerate( $post_id, $gen_ctx, null, '', array( 'current_title' => '' ) ) );

		// 2. Slug component must not reload placeholder title when current_title = ''.
		$slug_gen = $this->createMock( AIPS_Generator::class );
		$slug_gen->expects( $this->once() )
			->method( 'generate_slug_from_context' )
			->with(
				$gen_ctx,
				'<p>Real post body content.</p>',
				'',
				$this->anything(),
				$this->anything()
			)
			->willReturn( 'clean-security-slug' );
		$slug_comp = new AIPS_Slug_Post_Component( $slug_gen );
		$this->assertSame( 'clean-security-slug', $slug_comp->regenerate( $post_id, $gen_ctx, null, '', array( 'current_title' => '' ) ) );

		// 3. Featured image component must not reload placeholder title when current_title = ''.
		$img_gen = $this->createMock( AIPS_Generator::class );
		$img_gen->expects( $this->once() )
			->method( 'process_featured_image_prompt' )
			->with( $gen_ctx, '<p>Real post body content.</p>', '' )
			->willReturn( 'Abstract security illustration' );
		$img_service = $this->createMock( AIPS_Image_Service::class );
		$img_service->expects( $this->once() )
			->method( 'generate_and_upload_featured_image' )
			->with( 'Abstract security illustration', '' )
			->willReturn( 555 );
		$img_comp = new AIPS_Featured_Image_Post_Component( $img_gen, $img_service );
		$img_res  = $img_comp->regenerate( $post_id, $gen_ctx, null, '', array( 'current_title' => '' ) );
		$this->assertSame( 555, $img_res['attachment_id'] );

		// 4. Coordinator build_conversation() must reject META_PLACEHOLDER_COMPONENTS titles when title_override is null,
		// and preserve explicit '' override in regenerate_raw() for both post_slug and post_excerpt.
		$coord_gen = $this->createMock( AIPS_Generator::class );
		$coord_gen->method( 'supports_conversation' )->willReturn( true );
		$history_repo = $this->createMock( AIPS_History_Repository_Interface::class );
		$history_repo->method( 'get_conversation_transcript_for_post' )->willReturn( array() );

		$content_builder = $this->createMock( AIPS_Prompt_Builder_Post_Content::class );
		$content_builder->method( 'build' )->willReturn( 'Write body' );
		$title_builder = $this->createMock( AIPS_Prompt_Builder_Post_Title::class );
		$title_builder->method( 'build_followup' )->willReturn( 'Now generate title' );

		$coordinator = new AIPS_Component_Regeneration_Coordinator( null, $coord_gen, $history_repo, $content_builder, $title_builder );

		// Update post_title to something plausible-looking while still flagged in META_PLACEHOLDER_COMPONENTS.
		wp_update_post( array(
			'ID'         => $post_id,
			'post_title' => 'Plausible Placeholder Title',
		) );

		$conv = $coordinator->build_conversation( $gen_ctx, $post_id, true, null, null );
		$this->assertInstanceOf( AIPS_AI_Conversation::class, $conv );
		$this->assertCount( 2, $conv->get_turns(), 'Placeholder-flagged DB title must not be replayed into conversation.' );

		// With explicit valid title_override, title exchange IS appended.
		$conv_with_override = $coordinator->build_conversation( $gen_ctx, $post_id, true, null, 'Fresh Valid Title' );
		$this->assertCount( 4, $conv_with_override->get_turns() );

		// Coordinator regenerate_raw() for post_slug and post_excerpt with current_title = '' must suppress title replay.
		$captured_sessions = array();
		$registry = new AIPS_Generation_Component_Registry();
		$registry->register( new class( $captured_sessions ) extends AIPS_Slug_Post_Component {
			private $captured;
			public function __construct( &$captured ) {
				$this->captured = &$captured;
			}
			public function regenerate( $target_id, AIPS_Generation_Context $context, ?AIPS_AI_Conversation $session = null, string $directive = '', array $options = array() ) {
				$this->captured['post_slug'] = $session;
				return 'clean-slug';
			}
		} );
		$registry->register( new class( $captured_sessions ) extends AIPS_Excerpt_Post_Component {
			private $captured;
			public function __construct( &$captured ) {
				$this->captured = &$captured;
			}
			public function regenerate( $target_id, AIPS_Generation_Context $context, ?AIPS_AI_Conversation $session = null, string $directive = '', array $options = array() ) {
				$this->captured['post_excerpt'] = $session;
				return 'Clean excerpt.';
			}
		} );

		$raw_coordinator = new AIPS_Component_Regeneration_Coordinator( $registry, $coord_gen, $history_repo, $content_builder, $title_builder );
		$raw_coordinator->regenerate_raw( 'posts', 'post_slug', $post_id, $gen_ctx, '', array( 'current_title' => '' ) );
		$raw_coordinator->regenerate_raw( 'posts', 'post_excerpt', $post_id, $gen_ctx, '', array( 'current_title' => '' ) );

		$this->assertInstanceOf( AIPS_AI_Conversation::class, $captured_sessions['post_slug'] );
		$this->assertCount( 2, $captured_sessions['post_slug']->get_turns() );
		$this->assertInstanceOf( AIPS_AI_Conversation::class, $captured_sessions['post_excerpt'] );
		$this->assertCount( 2, $captured_sessions['post_excerpt']->get_turns() );
	}

	public function test_canonical_plugin_post_meta_keys_include_retry_and_state() {
		$this->assertContains( AIPS_Post_Manager::META_GENERATION_RETRY, AIPS_Post_Manager::CANONICAL_PLUGIN_POST_META_KEYS );
		$this->assertContains( AIPS_Post_Manager::META_GENERATION_STATE, AIPS_Post_Manager::CANONICAL_PLUGIN_POST_META_KEYS );
		$this->assertSame( AIPS_Post_Manager::META_GENERATION_RETRY, AIPS_Partial_Generation_Repair_Service::META_GENERATION_RETRY );
		$this->assertSame( AIPS_Post_Manager::META_GENERATION_STATE, AIPS_Partial_Generation_Repair_Service::META_GENERATION_STATE );
	}
}

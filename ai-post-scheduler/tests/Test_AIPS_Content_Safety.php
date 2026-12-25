<?php
/**
 * Generated content is not lost, and generated posts are counted.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Content_Safety extends WP_UnitTestCase {

	public function tearDown(): void {
		remove_all_filters( 'pre_delete_post' );
		if ( post_type_exists( 'aips_book' ) ) {
			unregister_post_type( 'aips_book' );
		}
		parent::tearDown();
	}

	private function create_template(): int {
		return (int) ( new AIPS_Template_Repository() )->create( array(
			'name'            => 'Safety template',
			'prompt_template' => 'Prompt',
			'post_status'     => 'draft',
			'is_active'       => 1,
		) );
	}

	private function create_post( array $data, array $template = array(), array $trigger = array() ): int {
		$context = new AIPS_Template_Context( (object) array_merge( array(
			'id'            => 0,
			'name'          => 'Safety',
			'post_status'   => 'draft',
			'post_type'     => 'post',
			'post_author'   => 1,
			'post_category' => '',
			'post_tags'     => '',
		), $template ) );
		$context->set_trigger_context( $trigger );
		$id = ( new AIPS_Post_Manager() )->create_post( array_merge( array(
			'title'   => 'Title',
			'content' => 'Body',
			'context' => $context,
		), $data ) );
		$this->assertIsInt( $id );
		return $id;
	}

	/** @return array{0:int,1:object,2:object} Draft ID, history row and template of a reviewed post. */
	private function review_item(): array {
		$template_id = $this->create_template();
		$post_id     = self::factory()->post->create( array( 'post_status' => 'draft', 'post_title' => 'Reviewed' ) );
		$history     = new AIPS_History_Repository();
		$history_id  = $history->create( array(
			'post_id'     => $post_id,
			'template_id' => $template_id,
			'status'      => 'completed',
			'record_kind' => AIPS_History_Record_Kind::GENERATION,
		) );
		return array( $post_id, $history->get_by_id( $history_id ), ( new AIPS_Template_Repository() )->get_by_id( $template_id ) );
	}

	public function test_failed_regeneration_keeps_the_draft() {
		list( $post_id, $item, $template ) = $this->review_item();
		$generator = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willReturn( new WP_Error( 'timeout', 'Provider timed out' ) );

		$result = AIPS_Post_Review::instance()->regenerate_history_post( $item->id, $item, $template, 'Test', $generator );

		$this->assertSame( 'timeout', $result->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$row = ( new AIPS_History_Repository() )->get_by_id( $item->id );
		$this->assertSame( 'completed', $row->status );
		$this->assertSame( $post_id, (int) $row->post_id );
	}

	public function test_successful_regeneration_replaces_the_draft() {
		list( $post_id, $item, $template ) = $this->review_item();
		$context   = null;
		$generator = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willReturnCallback( function ( $given ) use ( &$context, $post_id ) {
			$context = $given;
			$this->assertNotNull( get_post( $post_id ), 'The old draft exists while the new one is generated.' );
			return self::factory()->post->create( array( 'post_status' => 'draft' ) );
		} );

		$result = AIPS_Post_Review::instance()->regenerate_history_post( $item->id, $item, $template, 'Test', $generator );

		$this->assertIsInt( $result );
		$this->assertNull( get_post( $post_id ) );
		$this->assertSame( 'regenerate', $context->get_creation_method() );
		$this->assertSame( $post_id, $context->get_trigger_context()['replaces_post_id'] );
	}

	public function test_replacement_may_reuse_the_title_of_the_old_draft() {
		$old = self::factory()->post->create( array( 'post_status' => 'draft', 'post_title' => 'Same title' ) );

		$new = $this->create_post( array( 'title' => 'Same title' ), array(), array( 'replaces_post_id' => $old ) );
		$this->assertSame( 'Same title', get_post( $new )->post_title );

		$other = $this->create_post( array( 'title' => 'Same title' ) );
		$this->assertSame( 'Same title (2)', get_post( $other )->post_title );
	}

	public function test_backslashes_in_generated_content_are_kept() {
		$content = '<pre><code>C:\\temp\\new and \\d+ and "quotes"</code></pre>';
		$id      = $this->create_post( array( 'content' => $content ) );
		$this->assertSame( $content, get_post( $id )->post_content );
	}

	public function test_titles_are_unique_within_the_posts_own_type() {
		register_post_type( 'aips_book', array( 'public' => true ) );
		self::factory()->post->create( array( 'post_title' => 'Shared' ) );

		$first  = $this->create_post( array( 'title' => 'Shared' ), array( 'post_type' => 'aips_book' ) );
		$second = $this->create_post( array( 'title' => 'Shared' ), array( 'post_type' => 'aips_book' ) );

		$this->assertSame( 'Shared', get_post( $first )->post_title );
		$this->assertSame( 'Shared (2)', get_post( $second )->post_title );
	}

	public function test_generated_drafts_count_toward_the_limit() {
		$limiter = new AIPS_Post_Generation_Limiter();
		$limiter->clear_cache();
		$before = $limiter->get_count_for_period( 'hourly' );

		$id = $this->create_post( array() );
		$this->assertSame( '0000-00-00 00:00:00', get_post( $id )->post_date_gmt );

		$limiter->clear_cache();
		$this->assertSame( $before + 1, $limiter->get_count_for_period( 'hourly' ) );
	}

	public function test_partial_state_is_reconciled_for_custom_post_types() {
		register_post_type( 'aips_book', array( 'public' => true, 'supports' => array( 'title', 'editor', 'excerpt' ) ) );
		$id = self::factory()->post->create( array( 'post_type' => 'aips_book', 'post_status' => 'draft', 'post_excerpt' => '' ) );
		update_post_meta( $id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );
		update_post_meta( $id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode( array( 'post_excerpt' => false ) ) );

		new AIPS_Partial_Generation_State_Reconciler();
		wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'A short summary written by the editor.' ) );

		$statuses = json_decode( get_post_meta( $id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true ), true );
		$this->assertTrue( $statuses['post_excerpt'] );
	}

	public function test_retrying_an_author_topic_marks_it_as_generated() {
		$author_id = (int) ( new AIPS_Authors_Repository() )->create( array( 'name' => 'Author', 'field_niche' => 'Tech' ) );
		$topics    = new AIPS_Author_Topics_Repository();
		$topic_id  = (int) $topics->create( array( 'author_id' => $author_id, 'topic_title' => 'Topic', 'status' => 'approved' ) );
		$item      = (object) array( 'id' => 5, 'post_id' => 0, 'status' => 'failed', 'template_id' => 0, 'author_id' => $author_id, 'topic_id' => $topic_id );

		$context = new AIPS_Topic_Context( (object) array( 'id' => $author_id, 'name' => 'Author', 'field_niche' => 'Tech' ), $topics->get_by_id( $topic_id ) );
		$regen   = $this->createMock( AIPS_Component_Regeneration_Service::class );
		$regen->method( 'get_generation_context' )->willReturn( array( 'generation_context' => $context ) );
		$generator = $this->createMock( AIPS_Generator::class );
		$generator->expects( $this->exactly( 2 ) )->method( 'generate_post' )->willReturnOnConsecutiveCalls(
			new WP_Error( 'timeout', 'Provider timed out' ),
			self::factory()->post->create()
		);
		$service = new AIPS_History_Retry_Service( null, $regen, $generator );

		$this->assertSame( 'timeout', $service->retry( $item )->get_error_code() );
		$this->assertIsArray( $service->retry( $item ), 'A failed retry releases the topic.' );
		$this->assertSame( array(), $topics->get_approved_for_generation( $author_id, 5 ) );
		$this->assertSame( 'topic_already_claimed', $service->retry( $item )->get_error_code() );
	}
}

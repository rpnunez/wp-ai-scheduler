<?php
/**
 * Retrying a scheduled post from History, and which article structure a schedule uses.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_History_Retry_Slots extends WP_UnitTestCase {

	/** @var AIPS_Schedule_Missed_Runs_Repository */
	private $missed;

	/** @var array[] Trigger context of each generated post. */
	private $triggers = array();

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		update_option( 'aips_generation_delay_seconds', 0 );
		AIPS_Config::get_instance()->flush_option_cache();
		$this->missed   = new AIPS_Schedule_Missed_Runs_Repository();
		$this->triggers = array();
	}

	public function tearDown(): void {
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	private function create_template( int $quantity = 1 ): int {
		return (int) ( new AIPS_Template_Repository() )->create( array(
			'name'            => 'Retry template',
			'prompt_template' => 'Prompt',
			'post_quantity'   => $quantity,
			'post_status'     => 'draft',
			'is_active'       => 1,
		) );
	}

	private function create_schedule( int $template_id, array $fields = array() ): int {
		return (int) ( new AIPS_Schedule_Repository() )->create( array_merge( array(
			'template_id' => $template_id,
			'frequency'   => 'daily',
			'next_run'    => time() + HOUR_IN_SECONDS,
			'is_active'   => 1,
		), $fields ) );
	}

	/** History row of a scheduled post that failed, logged the way the pipeline logs it. */
	private function failed_history( int $template_id, string $slot_key ): object {
		$context = new AIPS_Template_Context( (object) array( 'id' => $template_id, 'name' => 'T' ), null, null, 'scheduled' );
		$context->set_trigger_context( array( 'schedule_id' => (int) $slot_key, 'schedule_slot' => $slot_key ) );
		$history = ( new AIPS_History_Service() )->create( 'post_generation', array( 'template_id' => $template_id, 'creation_method' => 'scheduled' ) );
		AIPS_Generation_Trigger::record( $history, AIPS_Generation_Trigger::describe( $context )['source'], 'scheduled' );
		$history->complete_failure( 'timeout' );
		return ( new AIPS_History_Repository() )->get_by_id( $history->get_id() );
	}

	/** Generator that tags its posts with the slot, as AIPS_Post_Manager does. */
	private function generator( $error = null ) {
		$generator = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willReturnCallback( function ( $context ) use ( $error ) {
			$this->triggers[] = $context->get_trigger_context();
			if ( $error ) {
				return $error;
			}
			$id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
			update_post_meta( $id, AIPS_Post_Manager::META_SCHEDULE_SLOT, end( $this->triggers )['schedule_slot'] ?? '' );
			return $id;
		} );
		return $generator;
	}

	private function retry( object $item, $error = null ) {
		return ( new AIPS_History_Retry_Service( null, null, $this->generator( $error ) ) )->retry( $item );
	}

	public function test_retry_closes_the_missed_run() {
		$template_id = $this->create_template();
		$schedule_id = $this->create_schedule( $template_id );
		$slot        = time() - HOUR_IN_SECONDS;
		$row_id      = $this->missed->record_missed_slot( $schedule_id, $slot );
		$item        = $this->failed_history( $template_id, "$schedule_id:$slot:0" );

		$result = $this->retry( $item );

		$this->assertIsArray( $result );
		$this->assertSame( "$schedule_id:$slot:0", $this->triggers[0]['schedule_slot'] );
		$row = $this->missed->get_by_id( $row_id );
		$this->assertSame( 'done', $row->status );
		$this->assertSame( array( $result['post_id'] ), json_decode( $row->post_ids, true ) );
		$this->assertSame( 'schedule_slot_in_use', $this->retry( $item )->get_error_code() );
	}

	public function test_retry_leaves_the_other_missing_posts_to_catch_up() {
		$template_id = $this->create_template( 3 );
		$schedule_id = $this->create_schedule( $template_id );
		$slot        = time() - HOUR_IN_SECONDS;
		$row_id      = $this->missed->record_missed_slot( $schedule_id, $slot, 'failed_run', 3 );

		$this->retry( $this->failed_history( $template_id, "$schedule_id:$slot:0" ) );

		$row = $this->missed->get_by_id( $row_id );
		$this->assertSame( array( 'pending', 2 ), array( $row->status, (int) $row->remaining_quantity ) );

		$budget = $this->createMock( AIPS_Recovery_Budget::class );
		$budget->method( 'calculate' )->willReturn( array( 'budget' => 5 ) );
		( new AIPS_Schedule_Catchup_Service( $this->missed, new AIPS_Schedule_Repository(), null, $this->generator(), null, null, null, $budget ) )->run_tick();

		$this->assertSame(
			array( "$schedule_id:$slot:0", "$schedule_id:$slot:1", "$schedule_id:$slot:2" ),
			array_column( $this->triggers, 'schedule_slot' )
		);
	}

	public function test_failed_or_competing_retry_keeps_the_missed_run() {
		$template_id = $this->create_template();
		$schedule_id = $this->create_schedule( $template_id );
		$slot        = time() - HOUR_IN_SECONDS;
		$row_id      = $this->missed->record_missed_slot( $schedule_id, $slot );
		$item        = $this->failed_history( $template_id, "$schedule_id:$slot:0" );

		$this->assertSame( 'timeout', $this->retry( $item, new WP_Error( 'timeout', 'Timeout' ) )->get_error_code() );
		$this->assertSame( 'pending', $this->missed->get_by_id( $row_id )->status );

		$this->assertTrue( $this->missed->claim_slot( $row_id ) );
		$this->assertSame( 'schedule_slot_in_use', $this->retry( $item )->get_error_code() );
		$this->assertCount( 1, $this->triggers );
	}

	public function test_postponed_run_does_not_repeat_a_retried_post() {
		$template_id = $this->create_template( 2 );
		$slot        = time() - 60;
		$schedule_id = $this->create_schedule( $template_id, array( 'next_run' => $slot ) );
		$retried     = $this->retry( $this->failed_history( $template_id, "$schedule_id:$slot:0" ) );

		$repository = new AIPS_Schedule_Repository();
		$service    = new AIPS_Schedule_Generation_Service( $repository );
		$service->set_generator( $this->generator() );
		$result = $service->execute_schedule_with_lock( $repository->get_due_schedule_by_id( $schedule_id ) );

		$this->assertSame( array( "$schedule_id:$slot:0", "$schedule_id:$slot:1" ), array_column( $this->triggers, 'schedule_slot' ) );
		$this->assertContains( $retried['post_id'], $result );
	}

	public function test_new_schedule_starts_its_own_rotation_count() {
		global $wpdb;
		$template_id = $this->create_template();
		$history     = new AIPS_History_Repository();
		$old         = $history->create( array( 'template_id' => $template_id, 'status' => 'completed', 'record_kind' => AIPS_History_Record_Kind::GENERATION ) );
		$wpdb->update( $wpdb->prefix . 'aips_history', array( 'created_at' => time() - DAY_IN_SECONDS ), array( 'id' => $old ) );

		$schedule_id = $this->create_schedule( $template_id );
		$this->assertSame( 0, $history->count_completed_for_schedule( $schedule_id ) );

		$history->create( array( 'template_id' => $template_id, 'status' => 'completed', 'record_kind' => AIPS_History_Record_Kind::GENERATION ) );
		$history->invalidate_schedule_completed_count_cache( $schedule_id );
		$this->assertSame( 1, $history->count_completed_for_schedule( $schedule_id ) );

		$repository = new AIPS_Schedule_Repository();
		$repository->create_bulk( array( array( 'template_id' => $template_id, 'frequency' => 'once', 'next_run' => time() ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}aips_schedule WHERE created_at = 0" ) );
	}

	public function test_schedule_structure_wins_over_the_campaign_default() {
		$template_id = $this->create_template();
		$campaign_id = (int) AIPS_Campaigns_Repository::instance()->create_campaign( array(
			'name'                         => 'Campaign',
			'is_active'                    => 1,
			'default_article_structure_id' => 901,
		) );
		$structure = function ( int $schedule_structure, array $overrides = array() ) use ( $template_id, $campaign_id ) {
			return AIPS_Generation_Context_Factory::wrap_in_campaign(
				new AIPS_Template_Context( (object) array( 'id' => $template_id, 'name' => 'T' ) ),
				$campaign_id,
				$template_id,
				(object) array( 'campaign_overrides' => wp_json_encode( $overrides ) ),
				$schedule_structure
			)->get_article_structure_id();
		};

		$this->assertSame( 901, $structure( 0 ) );
		$this->assertSame( 902, $structure( 902 ) );
		$this->assertSame( 903, $structure( 902, array( 'article_structure_id' => 903 ) ) );
	}

	public function test_retry_uses_the_post_type_rule_and_structure_of_the_schedule() {
		$template_id = $this->create_template();
		$campaigns   = AIPS_Campaigns_Repository::instance();
		$campaign_id = (int) $campaigns->create_campaign( array( 'name' => 'Campaign', 'is_active' => 1 ) );
		$campaigns->link_template( $campaign_id, $template_id );
		$structure_id = (int) ( new AIPS_Article_Structure_Repository() )->create( array(
			'name'           => 'Schedule structure',
			'structure_data' => wp_json_encode( array( 'sections' => array(), 'prompt_template' => 'P' ) ),
			'is_active'      => 1,
		) );
		$schedule_id  = $this->create_schedule( $template_id, array(
			'campaign_id'          => $campaign_id,
			'article_structure_id' => $structure_id,
			'topic'                => 'Own topic',
			'post_type_rules'      => wp_json_encode( array(
				array( 'post_type' => 'post', 'quantity' => 1 ),
				array( 'post_type' => 'page', 'quantity' => 1, 'prompt_override' => 'Page prompt' ),
			) ),
		) );
		$slot         = time() - HOUR_IN_SECONDS;
		$row_id       = $this->missed->record_missed_slot( $schedule_id, $slot, 'failed_run', 1 );
		$seen         = null;
		$generator    = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willReturnCallback( function ( $context ) use ( &$seen ) {
			$seen = $context;
			return self::factory()->post->create();
		} );

		( new AIPS_History_Retry_Service( null, null, $generator ) )->retry( $this->failed_history( $template_id, "$schedule_id:$slot:1" ) );

		$this->assertSame(
			array( 'page', 'Page prompt', $structure_id, 'Own topic', "$schedule_id:$slot:1" ),
			array( $seen->get_post_type(), $seen->get_content_prompt(), (int) $seen->get_article_structure_id(), $seen->get_topic(), $seen->get_trigger_context()['schedule_slot'] )
		);
		$this->assertSame( 'done', $this->missed->get_by_id( $row_id )->status );
	}

	public function test_retry_keeps_the_template_a_rotating_run_used() {
		$templates   = array( $this->create_template(), $this->create_template() );
		$campaigns   = AIPS_Campaigns_Repository::instance();
		$campaign_id = (int) $campaigns->create_campaign( array( 'name' => 'Campaign', 'is_active' => 1 ) );
		foreach ( $templates as $order => $template_id ) {
			$campaigns->link_template( $campaign_id, $template_id, array(), $order );
		}
		// The rotation has moved on to the first template again.
		$schedule_id = $this->create_schedule( $templates[0], array( 'campaign_id' => $campaign_id, 'rotation_pattern' => AIPS_Campaign_Schedule_Plan::ROTATE ) );
		$slot        = time() - HOUR_IN_SECONDS;
		$seen        = null;
		$generator   = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willReturnCallback( function ( $context ) use ( &$seen ) {
			$seen = $context;
			return self::factory()->post->create();
		} );

		( new AIPS_History_Retry_Service( null, null, $generator ) )->retry( $this->failed_history( $templates[1], "$schedule_id:$slot:0" ) );

		$this->assertSame( $templates[1], (int) AIPS_Campaign_Context::unwrap( $seen )->get_id() );
	}
}

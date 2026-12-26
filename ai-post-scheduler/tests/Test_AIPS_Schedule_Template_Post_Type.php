<?php
/**
 * Schedules create the post type chosen on their template.
 *
 * Runs use real template, schedule and campaign rows. Only the AI generator is
 * stubbed: it hands the context it receives to the real AIPS_Post_Manager, so
 * the assertions cover the post that is actually created.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Schedule_Template_Post_Type extends WP_UnitTestCase {

	/** @var AIPS_Scheduler */
	private $scheduler;

	/** @var int[] Post IDs created by the stub generator. */
	private $created = array();

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		delete_option( 'aips_generation_delay_seconds' );
		AIPS_Config::get_instance()->flush_option_cache();

		$this->created   = array();
		$this->scheduler = new AIPS_Scheduler();
		$this->scheduler->set_generator( $this->make_generator() );
	}

	public function tearDown(): void {
		if ( post_type_exists( 'aips_temp_type' ) ) {
			unregister_post_type( 'aips_temp_type' );
		}
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	private function make_generator() {
		$generator = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willReturnCallback(
			function ( $context ) {
				$post_id         = ( new AIPS_Post_Manager() )->create_post( array(
					'title'   => 'Generated ' . wp_generate_uuid4(),
					'content' => 'Body',
					'context' => $context,
				) );
				$this->created[] = $post_id;
				return $post_id;
			}
		);

		return $generator;
	}

	private function create_template( string $post_type, int $quantity = 1 ): int {
		return (int) ( new AIPS_Template_Repository() )->create( array(
			'name'            => 'Typed template',
			'prompt_template' => 'Write about {{topic}}',
			'post_status'     => 'draft',
			'post_type'       => $post_type,
			'post_quantity'   => $quantity,
			'is_active'       => 1,
		) );
	}

	private function create_schedule( int $template_id, array $overrides = array() ): int {
		return (int) ( new AIPS_Schedule_Repository() )->create( array_merge(
			array(
				'template_id' => $template_id,
				'frequency'   => 'daily',
				'next_run'    => time() - 60,
				'is_active'   => 1,
				'topic'       => 'Typed topic',
			),
			$overrides
		) );
	}

	private function create_campaign_link( int $template_id, array $overrides ): int {
		$campaigns   = AIPS_Campaigns_Repository::instance();
		$campaign_id = (int) $campaigns->create_campaign( array( 'name' => 'Typed campaign' ) );
		$this->assertTrue( $campaigns->link_template( $campaign_id, $template_id, $overrides ) );

		return $campaign_id;
	}

	private function assert_created_types( array $expected ): void {
		$this->assertSame( $expected, array_map( 'get_post_type', $this->created ) );
	}

	public function test_manual_run_creates_a_page_from_a_page_template() {
		$schedule_id = $this->create_schedule( $this->create_template( 'page' ) );

		$this->assertNotWPError( $this->scheduler->run_schedule_now( $schedule_id ) );

		$this->assert_created_types( array( 'page' ) );
	}

	public function test_due_run_creates_a_page_from_a_page_template() {
		$schedule_id = $this->create_schedule( $this->create_template( 'page' ) );

		$this->scheduler->process_queued_due_schedule( $schedule_id );

		$this->assert_created_types( array( 'page' ) );
	}

	public function test_batch_slice_creates_pages_from_a_page_template() {
		$schedule_id = $this->create_schedule( $this->create_template( 'page', 2 ) );

		$this->scheduler->process_batch( $schedule_id, 0, 2, 2 );

		$this->assert_created_types( array( 'page', 'page' ) );
	}

	public function test_catchup_creates_a_page_from_a_page_template() {
		$template_id = $this->create_template( 'page' );
		$schedule_id = $this->create_schedule( $template_id );
		$missed_repo = new AIPS_Schedule_Missed_Runs_Repository();
		$slot_id     = $missed_repo->record_missed_slot( $schedule_id, time() - HOUR_IN_SECONDS, 'failed_run', 1 );

		$service = new AIPS_Schedule_Catchup_Service( $missed_repo, null, null, $this->make_generator() );
		$service->run_catchup_slot(
			$missed_repo->get_by_id( $slot_id ),
			( new AIPS_Schedule_Repository() )->get_by_id( $schedule_id ),
			( new AIPS_Template_Repository() )->get_by_id( $template_id ),
			1
		);

		$this->assert_created_types( array( 'page' ) );
	}

	public function test_catchup_follows_the_campaign_post_type_override() {
		$template_id = $this->create_template( 'post' );
		$campaign_id = $this->create_campaign_link( $template_id, array( 'post_type' => 'page' ) );
		$schedule_id = $this->create_schedule( $template_id, array( 'campaign_id' => $campaign_id ) );
		$missed_repo = new AIPS_Schedule_Missed_Runs_Repository();
		$slot_id     = $missed_repo->record_missed_slot( $schedule_id, time() - HOUR_IN_SECONDS, 'failed_run', 1 );

		$service = new AIPS_Schedule_Catchup_Service( $missed_repo, null, null, $this->make_generator() );
		$service->run_catchup_slot(
			$missed_repo->get_by_id( $slot_id ),
			( new AIPS_Schedule_Repository() )->get_by_id( $schedule_id ),
			( new AIPS_Template_Repository() )->get_by_id( $template_id ),
			1
		);

		$this->assert_created_types( array( 'page' ) );
	}

	public function test_campaign_override_wins_over_the_template_type() {
		$template_id = $this->create_template( 'page' );
		$campaign_id = $this->create_campaign_link( $template_id, array( 'post_type' => 'post' ) );
		$schedule_id = $this->create_schedule( $template_id, array( 'campaign_id' => $campaign_id ) );

		$this->scheduler->run_schedule_now( $schedule_id );
		$this->scheduler->process_batch( $schedule_id, 0, 1, 1 );

		$this->assert_created_types( array( 'post', 'post' ) );
	}

	public function test_campaign_without_an_override_uses_the_template_type() {
		$template_id = $this->create_template( 'page' );
		$campaign_id = $this->create_campaign_link( $template_id, array() );
		$schedule_id = $this->create_schedule( $template_id, array( 'campaign_id' => $campaign_id ) );

		$this->scheduler->run_schedule_now( $schedule_id );

		$this->assert_created_types( array( 'page' ) );
	}

	public function test_unregistered_type_falls_back_to_post() {
		register_post_type( 'aips_temp_type', array( 'public' => true ) );
		$template_id = $this->create_template( 'aips_temp_type' );
		$schedule_id = $this->create_schedule( $template_id );
		$this->assertSame( 'aips_temp_type', ( new AIPS_Template_Repository() )->get_by_id( $template_id )->post_type );
		unregister_post_type( 'aips_temp_type' );

		$this->scheduler->run_schedule_now( $schedule_id );

		$this->assert_created_types( array( 'post' ) );
	}

	public function test_context_reports_post_for_empty_and_unregistered_types() {
		foreach ( array( '', null, 'aips_missing_type' ) as $post_type ) {
			$row     = (object) array( 'id' => 1, 'name' => 'T', 'prompt_template' => 'P', 'post_type' => $post_type );
			$context = new AIPS_Template_Context( AIPS_Template_Entry::from_template_and_overrides( 1, $row, 1 ) );

			$this->assertSame( 'post', $context->get_post_type() );
			$this->assertSame( 'post', ( new AIPS_Template_Context( $row ) )->get_post_type() );
		}
	}
}

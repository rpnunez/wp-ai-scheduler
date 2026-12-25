<?php
/**
 * Missed runs of campaign schedules, and templates that schedules depend on.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Catchup_Campaigns extends WP_UnitTestCase {

	/** @var AIPS_Schedule_Repository */
	private $schedules;

	/** @var AIPS_Schedule_Missed_Runs_Repository */
	private $missed;

	/** @var int[] Template ID of each generated post. */
	private $generated = array();

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		update_option( 'aips_generation_delay_seconds', 0 );
		AIPS_Config::get_instance()->flush_option_cache();
		$this->schedules = new AIPS_Schedule_Repository();
		$this->missed    = new AIPS_Schedule_Missed_Runs_Repository();
		$this->generated = array();
	}

	public function tearDown(): void {
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	private function create_template( string $name ): int {
		return (int) ( new AIPS_Template_Repository() )->create( array(
			'name'            => $name,
			'prompt_template' => 'Prompt',
			'post_quantity'   => 1,
			'post_status'     => 'draft',
			'is_active'       => 1,
		) );
	}

	/** @return array{0:int,1:int[]} Schedule ID and the campaign's template IDs. */
	private function campaign_schedule( string $pattern ): array {
		$campaigns   = AIPS_Campaigns_Repository::instance();
		$campaign_id = (int) $campaigns->create_campaign( array( 'name' => 'Campaign', 'is_active' => 1 ) );
		$templates   = array( $this->create_template( 'One' ), $this->create_template( 'Two' ) );
		foreach ( $templates as $order => $template_id ) {
			$this->assertTrue( $campaigns->link_template( $campaign_id, $template_id, array(), $order ) );
		}
		$id = $this->create_schedule( $templates[0], array( 'campaign_id' => $campaign_id, 'rotation_pattern' => $pattern ) );
		return array( $id, $templates );
	}

	private function create_schedule( int $template_id, array $fields = array() ): int {
		return (int) $this->schedules->create( array_merge( array(
			'template_id' => $template_id,
			'frequency'   => 'daily',
			'next_run'    => time() + HOUR_IN_SECONDS,
			'is_active'   => 1,
		), $fields ) );
	}

	private function generator() {
		$generator = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willReturnCallback( function ( $context ) {
			$this->generated[] = (int) $context->get_trigger_context()['template_id'];
			return self::factory()->post->create();
		} );
		return $generator;
	}

	private function catch_up(): array {
		$budget = $this->createMock( AIPS_Recovery_Budget::class );
		$budget->method( 'calculate' )->willReturn( array( 'budget' => 5 ) );
		$service = new AIPS_Schedule_Catchup_Service( $this->missed, $this->schedules, null, $this->generator(), null, null, null, $budget );
		return $service->run_tick();
	}

	public function test_slot_of_a_dead_worker_is_picked_up_again() {
		global $wpdb;
		$id   = $this->create_schedule( $this->create_template( 'Own' ) );
		$slot = $this->missed->record_missed_slot( $id, time() - HOUR_IN_SECONDS );
		$this->assertTrue( $this->missed->claim_slot( $slot ) );
		$this->assertSame( array(), $this->missed->get_pending() );

		$wpdb->update( $wpdb->prefix . 'aips_schedule_missed_runs', array( 'claimed_at' => time() - HOUR_IN_SECONDS ), array( 'id' => $slot ) );
		$this->catch_up();

		$this->assertCount( 1, $this->generated );
		$this->assertSame( 'done', $this->missed->get_by_id( $slot )->status );
	}

	public function test_catch_up_uses_every_campaign_template() {
		list( $id, $templates ) = $this->campaign_schedule( AIPS_Campaign_Schedule_Plan::ALL );
		$this->missed->record_missed_slot( $id, time() - HOUR_IN_SECONDS, 'failed_run', 2 );

		$this->catch_up();

		$this->assertSame( $templates, $this->generated );
	}

	public function test_catch_up_rotates_campaign_templates() {
		list( $id, $templates ) = $this->campaign_schedule( AIPS_Campaign_Schedule_Plan::ROTATE );
		$this->missed->record_missed_slot( $id, time() - 2 * HOUR_IN_SECONDS );
		$this->missed->record_missed_slot( $id, time() - HOUR_IN_SECONDS );

		$this->catch_up();
		$this->catch_up();

		$this->assertSame( $templates, $this->generated );
	}

	public function test_dead_batch_does_not_block_catch_up() {
		$id = $this->create_schedule( $this->create_template( 'Own' ) );
		$this->schedules->update_run_state( $id, array( 'status' => 'batch_processing', 'dispatched_at' => time() - DAY_IN_SECONDS ) );
		$this->missed->record_missed_slot( $id, time() - HOUR_IN_SECONDS );

		$this->catch_up();

		$this->assertCount( 1, $this->generated );
	}

	public function test_sweep_ignores_run_now_and_a_moved_schedule() {
		$id   = $this->create_schedule( $this->create_template( 'Own' ), array( 'frequency' => 'hourly' ) );
		$last = time() - 5 * HOUR_IN_SECONDS;
		$this->schedules->update( $id, array( 'last_success_run' => $last ) );

		$service = new AIPS_Schedule_Generation_Service( $this->schedules );
		$service->set_generator( $this->generator() );
		$service->process_single_schedule( $id );
		$this->assertSame( $last, (int) $this->schedules->get_by_id( $id )->last_success_run );

		$this->schedules->set_active( $id, 0 );
		$this->schedules->set_active( $id, 1 );
		$service->run_missed_runs_sweep();
		$this->assertSame( array(), $this->missed->get_pending_for_schedule( $id ) );
	}

	public function test_deleting_a_template_pauses_only_the_schedules_that_need_it() {
		list( $campaign_schedule, $templates ) = $this->campaign_schedule( AIPS_Campaign_Schedule_Plan::ALL );
		$own = $this->create_schedule( $templates[0] );
		$this->schedules->update( $campaign_schedule, array( 'next_run' => time() - 60 ) );

		( new AIPS_Templates() )->delete( $templates[0] );

		$repository = new AIPS_Schedule_Repository();
		$this->assertSame( 0, (int) $repository->get_by_id( $own )->is_active );
		$this->assertNotNull( $repository->get_due_schedule_by_id( $campaign_schedule ) );

		$service = new AIPS_Schedule_Generation_Service( $repository );
		$service->set_generator( $this->generator() );
		$service->process_single_schedule( $campaign_schedule );
		$this->assertSame( array( $templates[1] ), $this->generated );
	}

	public function test_campaign_schedules_cannot_be_deleted_from_the_schedules_page() {
		list( $id ) = $this->campaign_schedule( AIPS_Campaign_Schedule_Plan::ALL );
		$result     = ( new AIPS_Unified_Schedule_Service() )->delete( $id, AIPS_Unified_Schedule_Service::TYPE_TEMPLATE );

		$this->assertSame( 'campaign_owned', $result->get_error_code() );
		$this->assertNotNull( $this->schedules->get_by_id( $id ) );
	}

	public function test_campaign_default_categories_accept_names() {
		$term_id = self::factory()->category->create( array( 'name' => 'Reviews' ) );
		$this->assertSame( array( $term_id, 7 ), AIPS_Template_Data::resolve_category_list( 'Reviews, 7, No such category' ) );

		$inner   = new AIPS_Template_Context( (object) array( 'id' => 1, 'name' => 'T', 'post_category' => 3 ) );
		$context = new AIPS_Campaign_Context( $inner, (object) array( 'id' => 1, 'default_categories' => 'Reviews' ), array() );
		$this->assertSame( array( $term_id ), $context->get_post_category() );
	}

	public function test_failed_template_update_is_not_reported_as_saved() {
		global $wpdb;
		$id   = $this->create_template( 'Before' );
		$data = array( 'id' => $id, 'name' => 'After', 'prompt_template' => 'Prompt', 'post_status' => 'draft' );
		$fail = function ( $query ) {
			return preg_match( '/^\s*UPDATE.*aips_templates/s', $query ) ? 'UPDATE no_such_table SET a = 1' : $query;
		};

		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', $fail );
		$result = ( new AIPS_Templates() )->save( $data );
		remove_filter( 'query', $fail );
		$wpdb->suppress_errors( $suppress );

		$this->assertFalse( $result );
		$this->assertSame( $id, ( new AIPS_Templates() )->save( $data ) );
	}
}

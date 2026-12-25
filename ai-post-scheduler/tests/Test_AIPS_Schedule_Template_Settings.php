<?php
/**
 * Schedule runs use the voice, slug and campaign settings saved on a template.
 *
 * Runs use real template, voice, schedule and campaign rows. Only the AI
 * generator is stubbed, so the assertions cover the context it receives.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Schedule_Template_Settings extends WP_UnitTestCase {

	/** @var AIPS_Scheduler */
	private $scheduler;

	/** @var AIPS_Generation_Context[] Contexts handed to the stub generator. */
	private $contexts = array();

	/** @var int */
	private $voice_id;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();
		delete_option( 'aips_prevent_scheduled_ai_generation' );
		delete_option( 'aips_generation_delay_seconds' );
		AIPS_Config::get_instance()->flush_option_cache();

		$this->contexts  = array();
		$this->voice_id  = $this->create_voice( 'Template voice' );
		$this->scheduler = new AIPS_Scheduler();
		$this->scheduler->set_generator( $this->make_generator() );
	}

	public function tearDown(): void {
		AIPS_Config::get_instance()->flush_option_cache();
		parent::tearDown();
	}

	private function make_generator() {
		$generator = $this->createMock( AIPS_Generator::class );
		$generator->method( 'generate_post' )->willReturnCallback(
			function ( $context ) {
				$this->contexts[] = $context;
				return self::factory()->post->create( array( 'post_status' => 'draft' ) );
			}
		);

		return $generator;
	}

	private function create_voice( string $name ): int {
		return (int) ( new AIPS_Voices_Repository() )->create( array(
			'name'                 => $name,
			'title_prompt'         => $name . ' title',
			'content_instructions' => $name . ' content',
			'is_active'            => 1,
		) );
	}

	private function create_template( array $overrides = array() ): int {
		return (int) ( new AIPS_Template_Repository() )->create( array_merge(
			array(
				'name'            => 'Voiced template',
				'prompt_template' => 'Write about {{topic}}',
				'title_prompt'    => 'Template title',
				'voice_id'        => $this->voice_id,
				'generate_slug'   => 1,
				'slug_prompt'     => 'Short slug',
				'post_status'     => 'publish',
				'post_quantity'   => 1,
				'is_active'       => 1,
			),
			$overrides
		) );
	}

	private function create_schedule( int $template_id, array $overrides = array() ): int {
		return (int) ( new AIPS_Schedule_Repository() )->create( array_merge(
			array(
				'template_id' => $template_id,
				'frequency'   => 'daily',
				'next_run'    => time() - 60,
				'is_active'   => 1,
				'topic'       => 'A topic',
			),
			$overrides
		) );
	}

	private function run_catchup( int $schedule_id, int $template_id ): void {
		$missed_repo = new AIPS_Schedule_Missed_Runs_Repository();
		$slot_id     = $missed_repo->record_missed_slot( $schedule_id, time() - HOUR_IN_SECONDS, 'failed_run', 1 );

		( new AIPS_Schedule_Catchup_Service( $missed_repo, null, null, $this->make_generator() ) )->run_catchup_slot(
			$missed_repo->get_by_id( $slot_id ),
			( new AIPS_Schedule_Repository() )->get_by_id( $schedule_id ),
			( new AIPS_Template_Repository() )->get_by_id( $template_id ),
			1
		);
	}

	private function assert_template_settings_used(): void {
		$this->assertCount( 1, $this->contexts );
		$context = $this->contexts[0];

		$this->assertSame( $this->voice_id, (int) $context->get_voice_id() );
		$this->assertSame( 'Template voice title', $context->get_title_prompt() );
		$this->assertTrue( $context->should_generate_slug() );
		$this->assertSame( 'Short slug', $context->get_slug_prompt() );
	}

	public function test_manual_run_uses_template_voice_and_slug() {
		$this->scheduler->run_schedule_now( $this->create_schedule( $this->create_template() ) );

		$this->assert_template_settings_used();
	}

	public function test_due_run_uses_template_voice_and_slug() {
		$this->scheduler->process_queued_due_schedule( $this->create_schedule( $this->create_template() ) );

		$this->assert_template_settings_used();
	}

	public function test_batch_slice_uses_template_voice_and_slug() {
		$this->scheduler->process_batch( $this->create_schedule( $this->create_template() ), 0, 1, 1 );

		$this->assert_template_settings_used();
	}

	public function test_catchup_uses_template_voice_and_slug() {
		$template_id = $this->create_template();
		$this->run_catchup( $this->create_schedule( $template_id ), $template_id );

		$this->assert_template_settings_used();
	}

	public function test_catchup_applies_the_campaign() {
		$template_id = $this->create_template();
		$campaigns   = AIPS_Campaigns_Repository::instance();
		$campaign_id = (int) $campaigns->create_campaign( array( 'name' => 'Held campaign' ) );
		$this->assertTrue( $campaigns->link_template( $campaign_id, $template_id, array( 'post_status' => 'draft' ) ) );

		$this->run_catchup( $this->create_schedule( $template_id, array( 'campaign_id' => $campaign_id ) ), $template_id );

		$context = $this->contexts[0];
		$this->assertInstanceOf( AIPS_Campaign_Context::class, $context );
		$this->assertSame( $campaign_id, $context->get_campaign_id() );
		$this->assertSame( 'draft', $context->get_post_status() );
		$this->assertSame( 'catchup', $context->get_creation_method() );
		$this->assertSame( $campaign_id, $context->get_trigger_context()['campaign_id'] );
		$this->assertSame( $this->voice_id, (int) $context->get_voice_id() );
	}

	public function test_campaign_voice_override_wins_over_the_template_voice() {
		$override    = $this->create_voice( 'Campaign voice' );
		$template_id = $this->create_template();
		$campaigns   = AIPS_Campaigns_Repository::instance();
		$campaign_id = (int) $campaigns->create_campaign( array( 'name' => 'Voiced campaign' ) );
		$this->assertTrue( $campaigns->link_template( $campaign_id, $template_id, array( 'voice_id' => $override ) ) );

		$this->scheduler->run_schedule_now( $this->create_schedule( $template_id, array( 'campaign_id' => $campaign_id ) ) );

		$this->assertSame( $override, (int) $this->contexts[0]->get_voice_id() );
		$this->assertSame( 'Campaign voice', $this->contexts[0]->get_voice()->name );
	}

	public function test_context_voice_resolution() {
		$row = ( new AIPS_Template_Repository() )->get_by_id( $this->create_template() );

		$this->assertSame( $this->voice_id, (int) ( new AIPS_Template_Context( $row ) )->get_voice_id() );

		$passed = (object) array( 'id' => 999, 'title_prompt' => 'Passed voice' );
		$this->assertSame( 999, ( new AIPS_Template_Context( $row, $passed ) )->get_voice_id() );

		$row->voice_id = 987654;
		$missing       = new AIPS_Template_Context( $row );
		$this->assertNull( $missing->get_voice_id() );
		$this->assertSame( $row->title_prompt, $missing->get_title_prompt() );
	}

	/**
	 * A new template column must be carried by the entry or listed here with the
	 * reason it is not, so scheduled runs cannot silently ignore a setting.
	 */
	public function test_entry_carries_every_template_setting() {
		global $wpdb;

		$not_carried = array(
			'description'    => 'Admin note; never used in generation.',
			'subject_prompt' => 'AIPS_Subject_Run loads the stored template.',
			'subject_policy' => 'AIPS_Subject_Run loads the stored template.',
			'post_type'      => 'Handled by a separate change.',
			'is_active'      => 'Checked before the entry is built.',
			'created_at'     => 'Bookkeeping.',
			'updated_at'     => 'Bookkeeping.',
		);

		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}aips_templates" );
		$this->assertNotEmpty( $columns );

		$missing = array_filter( $columns, function ( $column ) use ( $not_carried ) {
			return ! isset( $not_carried[ $column ] ) && ! property_exists( AIPS_Template_Entry::class, $column );
		} );

		$this->assertSame( array(), array_values( $missing ) );
	}
}

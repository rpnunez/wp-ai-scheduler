<?php
/**
 * Tests for the 3.11.0 campaign container migration.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Campaigns_Migration extends WP_UnitTestCase {

	/** @var array<string, int> Plugin row ids before the test. */
	private $row_id_snapshot = array();

	public function setUp(): void {
		parent::setUp();
		$this->row_id_snapshot = _aips_snapshot_plugin_row_ids();
	}

	public function tearDown(): void {
		parent::tearDown();
		// Migrations commit the test transaction; remove the rows they left.
		_aips_delete_rows_added_since($this->row_id_snapshot);
		_aips_restore_db_version();
	}

	/**
	 * Drop a column when it exists.
	 *
	 * @param string $table  Table name.
	 * @param string $column Column name.
	 */
	private function drop_column_if_exists( $table, $column ) {
		global $wpdb;
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column ) ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$column}`" );
		}
	}

	/**
	 * @return ReflectionMethod
	 */
	private function migration_method() {
		$method = new ReflectionMethod( AIPS_DB_Migrations::class, 'migrate_to_3_11_0' );
		$method->setAccessible( true );
		return $method;
	}

	public function test_migrate_to_3_11_0_moves_template_campaigns_to_the_pivot_and_adds_columns() {
		global $wpdb;

		$campaigns_table          = $wpdb->prefix . 'aips_campaigns';
		$campaign_templates_table = $wpdb->prefix . 'aips_campaign_templates';
		$templates_table          = $wpdb->prefix . 'aips_templates';
		$schedule_table           = $wpdb->prefix . 'aips_schedule';

		$campaign_id = AIPS_Campaigns_Repository::instance()->create_campaign( array( 'name' => 'Migration campaign' ) );
		$template_id = ( new AIPS_Template_Repository() )->create(
			array(
				'name'            => 'Migration template',
				'prompt_template' => 'Write about {{topic}}',
				'post_status'     => 'draft',
			)
		);
		$this->assertNotEmpty( $campaign_id );
		$this->assertNotEmpty( $template_id );

		// Simulate a 3.10.0 install: campaign on the template row, no silo or cursor columns.
		$wpdb->delete( $campaign_templates_table, array( 'template_id' => $template_id ) );
		$this->drop_column_if_exists( $campaigns_table, 'silo_enabled' );
		$this->drop_column_if_exists( $campaigns_table, 'pillar_post_id' );
		$this->drop_column_if_exists( $campaigns_table, 'pillar_template_id' );
		$this->drop_column_if_exists( $campaigns_table, 'pillar_anchor_keywords' );
		$this->drop_column_if_exists( $schedule_table, 'campaign_template_cursor' );
		if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$templates_table}` LIKE %s", 'campaign_id' ) ) ) {
			$wpdb->query( "ALTER TABLE `{$templates_table}` ADD COLUMN `campaign_id` bigint(20) DEFAULT NULL, ADD KEY `campaign_id` (`campaign_id`)" );
		}
		$wpdb->update( $templates_table, array( 'campaign_id' => $campaign_id ), array( 'id' => $template_id ) );

		$method     = $this->migration_method();
		$migrations = new AIPS_DB_Migrations();

		$this->assertTrue( $method->invoke( $migrations ) );

		$linked = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$campaign_templates_table}` WHERE campaign_id = %d AND template_id = %d",
				$campaign_id,
				$template_id
			)
		);
		$this->assertSame( 1, $linked );

		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$templates_table}` LIKE %s", 'campaign_id' ) ) );

		$campaign_columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$campaigns_table}`" );
		foreach ( array( 'silo_enabled', 'pillar_post_id', 'pillar_template_id', 'pillar_anchor_keywords', 'prompt_directives', 'default_post_status' ) as $column ) {
			$this->assertContains( $column, $campaign_columns );
		}
		$this->assertContains( 'campaign_template_cursor', $wpdb->get_col( "SHOW COLUMNS FROM `{$schedule_table}`" ) );

		// A second run is a no-op that still succeeds.
		$this->assertTrue( $method->invoke( $migrations ) );

		// DDL commits the test transaction, so remove the rows by hand.
		$wpdb->delete( $campaign_templates_table, array( 'template_id' => $template_id ) );
		$wpdb->delete( $templates_table, array( 'id' => $template_id ) );
		$wpdb->delete( $campaigns_table, array( 'id' => $campaign_id ) );
		AIPS_Campaigns_Repository::instance()->flush_campaign_cache();
	}

	public function test_migrate_to_3_11_0_ignores_template_campaigns_that_no_longer_exist() {
		global $wpdb;

		$campaign_templates_table = $wpdb->prefix . 'aips_campaign_templates';
		$templates_table          = $wpdb->prefix . 'aips_templates';

		$template_id = ( new AIPS_Template_Repository() )->create(
			array(
				'name'            => 'Orphan template',
				'prompt_template' => 'Write about {{topic}}',
				'post_status'     => 'draft',
			)
		);

		if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$templates_table}` LIKE %s", 'campaign_id' ) ) ) {
			$wpdb->query( "ALTER TABLE `{$templates_table}` ADD COLUMN `campaign_id` bigint(20) DEFAULT NULL, ADD KEY `campaign_id` (`campaign_id`)" );
		}
		$wpdb->update( $templates_table, array( 'campaign_id' => 987654 ), array( 'id' => $template_id ) );

		$this->assertTrue( $this->migration_method()->invoke( new AIPS_DB_Migrations() ) );

		$this->assertSame(
			0,
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$campaign_templates_table}` WHERE template_id = %d", $template_id ) )
		);
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$templates_table}` LIKE %s", 'campaign_id' ) ) );

		$wpdb->delete( $templates_table, array( 'id' => $template_id ) );
	}

	public function test_check_and_run_from_3_10_0_stamps_current_version() {
		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.10.0' );
		AIPS_DB_Migrations::check_and_run();

		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );
	}
}

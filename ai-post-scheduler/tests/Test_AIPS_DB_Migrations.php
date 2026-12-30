<?php
/**
 * Tests for database migration version tracking.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_DB_Migrations extends WP_UnitTestCase {

	/** @var array<string, int> Plugin row ids before the test. */
	private $row_id_snapshot = array();

	public function setUp(): void {
		parent::setUp();
		$this->row_id_snapshot = _aips_snapshot_plugin_row_ids();

		if (!defined('ABSPATH') || !file_exists(ABSPATH . 'wp-admin/includes/upgrade.php')) {
			$this->markTestSkipped('Database migration tests require the full WordPress test library.');
		}

		AIPS_Config::get_instance()->set_option('aips_db_version', null);
		delete_option('aips_db_version');

		// ALTER TABLE commits the test transaction, so the lock and attempt rows can
		// outlive a test while their deletion is rolled back.
		delete_option(AIPS_DB_Migrations::HAS_CONTEXT_LOCK_OPTION);
		delete_option(AIPS_DB_Migrations::HAS_CONTEXT_ATTEMPTS_OPTION);
	}

	public function tearDown(): void {
		parent::tearDown();
		// Migrations commit the test transaction; remove the rows they left.
		_aips_delete_rows_added_since($this->row_id_snapshot);
		_aips_restore_db_version();
	}

	/**
	 * Sites already on 3.12.0, 3.12.1 (paused campaigns) or 3.12.2 (job history link)
	 * must still receive the performance audit schema.
	 *
	 * @dataProvider provide_versions_before_index_cleanup
	 */
	public function test_upgrade_schedules_history_context_migration( $from_version ) {
		wp_clear_scheduled_hook('aips_migrate_history_has_context');
		AIPS_Config::get_instance()->set_option('aips_db_version', $from_version);
		AIPS_DB_Migrations::check_and_run();
		$this->assertSame(AIPS_VERSION, get_option('aips_db_version'));
		$this->assertNotFalse(wp_next_scheduled('aips_migrate_history_has_context'));
	}

	public function test_schema_repair_cannot_complete_pending_subject_upgrade() {
		AIPS_Config::get_instance()->set_option('aips_db_version', '3.11.1');
		$this->assertTrue(AIPS_DB_Manager::install_tables());
		$this->assertSame('3.11.1', get_option('aips_db_version'));
		AIPS_DB_Migrations::check_and_run();
		$this->assertSame(AIPS_VERSION, get_option('aips_db_version'));
		$this->assertFalse(get_option('aips_subject_upgrade_failed'));
	}

	/**
	 * install_tables() must persist aips_db_version so the schema level is
	 * always recorded, regardless of the call site.
	 */
	public function test_install_tables_saves_db_version() {
		AIPS_DB_Manager::install_tables();

		$saved = get_option('aips_db_version');
		$this->assertSame(AIPS_VERSION, $saved, 'aips_db_version should equal AIPS_VERSION after install_tables()');
	}

	/**
	 * install_tables() must create the unified job store (aips_jobs) so that the
	 * schema actually ships the table (it was previously added without a version
	 * bump). See #2419.
	 */
	public function test_install_tables_creates_jobs_table() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();

		$jobs_table = $wpdb->prefix . 'aips_jobs';
		$this->assertSame(
			$jobs_table,
			$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $jobs_table ) ),
			'install_tables() must create the aips_jobs unified job store'
		);
	}

	/**
	 * critical_tables_exist() now guards the unified job store too, so a site
	 * that received the schema without a version bump still triggers a reinstall
	 * when aips_jobs is absent. With every critical table present it must report
	 * true. See #2419.
	 */
	public function test_critical_tables_exist_true_when_jobs_table_present() {
		AIPS_DB_Manager::install_tables();

		$this->assertTrue(
			AIPS_DB_Migrations::critical_tables_exist(),
			'critical_tables_exist() must be true once aips_embeddings and aips_jobs exist'
		);
	}

	/**
	 * The critical-table check is cached so ordinary requests run no SHOW TABLES.
	 */
	public function test_critical_tables_verified_caches_positive_result() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		delete_option( AIPS_DB_Migrations::TABLES_VERIFIED_OPTION );

		$this->assertTrue( AIPS_DB_Migrations::critical_tables_verified() );
		$this->assertStringStartsWith( AIPS_VERSION . '|', (string) get_option( AIPS_DB_Migrations::TABLES_VERIFIED_OPTION ) );

		$before = $wpdb->num_queries;
		$this->assertTrue( AIPS_DB_Migrations::critical_tables_verified() );
		$this->assertSame( $before, $wpdb->num_queries, 'A cached verification must not query the database.' );
	}

	/**
	 * A stale or other-version marker forces a real check again (self-heal).
	 */
	public function test_critical_tables_verified_rechecks_when_marker_is_stale_or_other_version() {
		AIPS_DB_Manager::install_tables();

		update_option( AIPS_DB_Migrations::TABLES_VERIFIED_OPTION, AIPS_VERSION . '|' . ( time() - DAY_IN_SECONDS - 5 ), true );
		$this->assertTrue( AIPS_DB_Migrations::critical_tables_verified() );
		list( , $stamp ) = explode( '|', (string) get_option( AIPS_DB_Migrations::TABLES_VERIFIED_OPTION ) );
		$this->assertGreaterThan( time() - 60, (int) $stamp, 'A stale marker must be refreshed.' );

		update_option( AIPS_DB_Migrations::TABLES_VERIFIED_OPTION, '0.0.1|' . time(), true );
		$this->assertTrue( AIPS_DB_Migrations::critical_tables_verified() );
		$this->assertStringStartsWith( AIPS_VERSION . '|', (string) get_option( AIPS_DB_Migrations::TABLES_VERIFIED_OPTION ) );
	}

	/**
	 * install_tables() must create the composite indexes on aips_notifications
	 * so that get_unread() and was_recently_sent() can use covering scans.
	 */
	public function test_install_tables_creates_notifications_composite_indexes() {
		AIPS_DB_Manager::install_tables();

		global $wpdb;
		$table = $wpdb->prefix . 'aips_notifications';

		$index_names = $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 );

		$this->assertContains(
			'is_read_created_at',
			$index_names,
			'Composite index is_read_created_at must exist on aips_notifications'
		);
		$this->assertContains(
			'dedupe_key_created_at',
			$index_names,
			'Composite index dedupe_key_created_at must exist on aips_notifications'
		);
	}

	/**
	 * check_and_run() with a pre-2.3.1 version must add the composite indexes
	 * to aips_notifications via the versioned migrate_to_2_3_1() migration.
	 */
	public function test_migrate_to_2_3_1_adds_composite_indexes() {
		// Simulate an existing install at a pre-2.3.1 version that has the
		// notifications table but lacks the composite indexes.
		AIPS_DB_Manager::install_tables();

		global $wpdb;
		$table = $wpdb->prefix . 'aips_notifications';

		// Drop the composite indexes to simulate the pre-2.3.1 state.
		$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX IF EXISTS is_read_created_at" );
		$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX IF EXISTS dedupe_key_created_at" );

		// Confirm the indexes are gone before the migration runs.
		$index_names_before = $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 );
		$this->assertNotContains( 'is_read_created_at', $index_names_before, 'Pre-condition: index should be absent before migration' );
		$this->assertNotContains( 'dedupe_key_created_at', $index_names_before, 'Pre-condition: index should be absent before migration' );

		// Trigger upgrade from a version older than 2.3.1.
		AIPS_Config::get_instance()->set_option( 'aips_db_version', '2.3.0' );
		AIPS_DB_Migrations::check_and_run();

		$index_names_after = $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 );
		$this->assertContains(
			'is_read_created_at',
			$index_names_after,
			'migrate_to_2_3_1 must add is_read_created_at index'
		);
		$this->assertContains(
			'dedupe_key_created_at',
			$index_names_after,
			'migrate_to_2_3_1 must add dedupe_key_created_at index'
		);
	}

	/**
	 * check_and_run() must trigger an upgrade and save the new version when the
	 * stored version is older than the current plugin version.
	 */
	public function test_check_and_run_saves_version_after_upgrade() {
		AIPS_Config::get_instance()->set_option( 'aips_db_version', '0.0.1' );

		AIPS_DB_Migrations::check_and_run();

		$saved = get_option('aips_db_version');
		$this->assertSame(AIPS_VERSION, $saved, 'aips_db_version should equal AIPS_VERSION after check_and_run() upgrade');
	}

	/**
	 * check_and_run() must not change the stored version when it already matches
	 * the current plugin version.
	 */
	public function test_check_and_run_skips_when_version_matches() {
		AIPS_Config::get_instance()->set_option( 'aips_db_version', AIPS_VERSION );

		AIPS_DB_Migrations::check_and_run();

		$saved = get_option('aips_db_version');
		$this->assertSame(AIPS_VERSION, $saved, 'aips_db_version should remain unchanged when versions match');
	}

	/**
	 * Legacy partial-generation keys should be renamed and the generated-post
	 * marker should be backfilled without duplicating rows on re-run.
	 */
	public function test_migrate_to_3_0_1_normalizes_partial_generation_meta() {
		AIPS_DB_Manager::install_tables();

		$post_id = self::factory()->post->create( array(
			'post_title' => 'Legacy Partial Generation Post',
		) );

		add_post_meta( $post_id, 'aips_post_generation_component_statuses', wp_json_encode( array( 'post_title' => true ) ) );
		add_post_meta( $post_id, 'aips_post_generation_incomplete', 'true' );
		add_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode( array( 'post_title' => false ) ) );

		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.0.0' );
		AIPS_DB_Migrations::check_and_run();
		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.0.0' );
		AIPS_DB_Migrations::check_and_run();

		$this->assertFalse( metadata_exists( 'post', $post_id, 'aips_post_generation_component_statuses' ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, 'aips_post_generation_incomplete' ) );
		$this->assertSame(
			wp_json_encode( array( 'post_title' => false ) ),
			get_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true )
		);
		$this->assertSame( 'true', get_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true ) );
		$this->assertSame( '1', get_post_meta( $post_id, AIPS_Post_Manager::META_GENERATED_POST, true ) );

		global $wpdb;
		$generated_marker_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				FROM {$wpdb->postmeta}
				WHERE post_id = %d
				AND meta_key = %s",
				$post_id,
				AIPS_Post_Manager::META_GENERATED_POST
			)
		);
		$this->assertSame( 1, $generated_marker_count );
	}

	/**
	 * The generated-post marker should also backfill for posts referenced only
	 * by generation history.
	 */
	public function test_migrate_to_3_0_1_backfills_generated_post_marker_from_history() {
		AIPS_DB_Manager::install_tables();

		$post_id = self::factory()->post->create( array(
			'post_title' => 'History Only Generated Post',
		) );

		$history_repository = new AIPS_History_Repository();
		$history_id         = $history_repository->create( array(
			'post_id' => $post_id,
			'status'  => 'completed',
		) );

		$this->assertNotFalse( $history_id );
		$this->assertFalse( metadata_exists( 'post', $post_id, AIPS_Post_Manager::META_GENERATED_POST ) );

		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.0.0' );
		AIPS_DB_Migrations::check_and_run();
		clean_post_cache( $post_id );

		$this->assertSame( '1', get_post_meta( $post_id, AIPS_Post_Manager::META_GENERATED_POST, true ) );
	}

	/**
	 * migrate_to_3_4_0() must backfill aips_history.post_type from the linked
	 * post's actual post type for rows created before the column existed.
	 */
	public function test_migrate_to_3_4_0_backfills_post_type_from_linked_post() {
		AIPS_DB_Manager::install_tables();

		$post_id = self::factory()->post->create( array(
			'post_title' => 'Legacy History Row Post',
			'post_type'  => 'page',
		) );

		$history_repository = new AIPS_History_Repository();
		$history_id         = $history_repository->create( array(
			'post_id' => $post_id,
			'status'  => 'completed',
			// post_type intentionally omitted, simulating a pre-3.4.0 row.
		) );

		$before = $history_repository->get_by_id( $history_id );
		$this->assertNull( $before->post_type );

		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.3.0' );
		AIPS_DB_Migrations::check_and_run();

		$after = $history_repository->get_by_id( $history_id );
		$this->assertSame( 'page', $after->post_type );
	}

	/**
	 * migrate_to_3_4_0() must not overwrite a post_type that's already set
	 * (e.g. by the write path on a more recent row), and must be a safe
	 * no-op to run twice.
	 */
	public function test_migrate_to_3_4_0_does_not_overwrite_existing_post_type() {
		AIPS_DB_Manager::install_tables();

		$post_id = self::factory()->post->create( array(
			'post_title' => 'Already Backfilled Post',
			'post_type'  => 'page',
		) );

		$history_repository = new AIPS_History_Repository();
		$history_id         = $history_repository->create( array(
			'post_id'   => $post_id,
			'status'    => 'completed',
			'post_type' => 'post', // Deliberately mismatched from the post's real type.
		) );

		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.3.0' );
		AIPS_DB_Migrations::check_and_run();
		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.3.0' );
		AIPS_DB_Migrations::check_and_run();

		$after = $history_repository->get_by_id( $history_id );
		$this->assertSame( 'post', $after->post_type, 'Migration must only backfill NULL post_type values, never overwrite an existing one.' );
	}

	public function test_sources_nullable_migration_failure_preserves_version_and_retries() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$table = $wpdb->prefix . 'aips_sources';
		$wpdb->query( "UPDATE `$table` SET next_fetch_at = 0 WHERE next_fetch_at IS NULL" );
		$wpdb->query( "ALTER TABLE `$table` MODIFY COLUMN next_fetch_at bigint(20) unsigned NOT NULL DEFAULT 0" );
		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.7.18' );
		$fail_alter = static function( $query ) use ( $table ) {
			return str_starts_with( $query, "ALTER TABLE `$table` MODIFY COLUMN `next_fetch_at`" ) ? 'INVALID nullable migration fixture' : $query;
		};
		$previous = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail_alter );
		try {
			AIPS_DB_Migrations::check_and_run();
			$this->assertSame( '3.7.18', get_option( 'aips_db_version' ) );
			$this->assertSame( '3.7.18', AIPS_Config::get_instance()->get_option( 'aips_db_version' ) );
		} finally {
			remove_filter( 'query', $fail_alter );
			$wpdb->suppress_errors( $previous );
			// Recover schema even if the assertions above fail.
			AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.7.18' );
			AIPS_DB_Migrations::check_and_run();
		}
		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );
		$this->assertSame( 'YES', $wpdb->get_row( "SHOW COLUMNS FROM `$table` LIKE 'next_fetch_at'" )->Null );
	}

	public function test_sources_attempt_migration_is_idempotent_and_preserves_legacy_due_time() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$table = $wpdb->prefix . 'aips_sources';
		$wpdb->query( "UPDATE `$table` SET next_fetch_at = 0 WHERE next_fetch_at IS NULL" );
		$wpdb->query( "ALTER TABLE `$table` MODIFY COLUMN next_fetch_at bigint(20) unsigned NOT NULL DEFAULT 0" );
		foreach ( array( 'last_fetch_attempt_at', 'last_fetch_status', 'last_fetch_error' ) as $column ) {
			$wpdb->query( "ALTER TABLE `$table` DROP COLUMN `$column`" );
		}
		$wpdb->insert( $table, array( 'url' => 'https://example.com/migration', 'fetch_interval' => 'hourly', 'next_fetch_at' => 123456 ) );
		$id = (int) $wpdb->insert_id;
		$migration = new ReflectionMethod( AIPS_DB_Migrations::class, 'migrate_to_3_7_19' );
		$migration->setAccessible( true );
		$instance = new AIPS_DB_Migrations();
		$this->assertTrue( $migration->invoke( $instance ) );
		$this->assertTrue( $migration->invoke( $instance ) );
		$this->assertSame( '', $wpdb->last_error );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE id = %d", $id ) );
		$this->assertSame( 123456, (int) $row->next_fetch_at );
		$this->assertNull( $row->last_fetch_attempt_at );
		$this->assertNull( $row->last_fetch_status );
		$this->assertNull( $row->last_fetch_error );
		$this->assertNotFalse( $wpdb->update( $table, array( 'next_fetch_at' => null ), array( 'id' => $id ) ) );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT next_fetch_at FROM `$table` WHERE id = %d", $id ) ) );
	}


	/**
	 * migrate_to_3_7_14() must ensure post_generation_lock exists on aips_authors
	 * and claimed_at exists on aips_author_topics.
	 */
	public function test_migrate_to_3_7_14_adds_lock_and_claim_columns() {
		AIPS_DB_Manager::install_tables();

		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.7.13' );
		AIPS_DB_Migrations::check_and_run();

		global $wpdb;
		$authors_table = $wpdb->prefix . 'aips_authors';
		$topics_table  = $wpdb->prefix . 'aips_author_topics';

		$authors_cols = $wpdb->get_col( "SHOW COLUMNS FROM `{$authors_table}`" );
		$topics_cols  = $wpdb->get_col( "SHOW COLUMNS FROM `{$topics_table}`" );

		$this->assertContains( 'post_generation_lock', $authors_cols );
		$this->assertContains( 'claimed_at', $topics_cols );
	}

	/**
	 * migrate_to_3_7_15() must fill a NULL post_type on generation-run rows from the
	 * post, leave event rows alone and never overwrite an existing value.
	 */
	public function test_migrate_to_3_7_15_backfills_post_type_on_run_rows_only() {
		AIPS_DB_Manager::install_tables();

		$post_id = self::factory()->post->create( array( 'post_type' => 'page' ) );

		$history_repository = new AIPS_History_Repository();
		$run_id             = $history_repository->create( array(
			'post_id'         => $post_id,
			'status'          => 'completed',
			'creation_method' => 'scheduled',
		) );
		$event_id           = $history_repository->create( array(
			'post_id'         => $post_id,
			'status'          => 'completed',
			'creation_method' => 'topic_post_generation',
		) );
		$set_id             = $history_repository->create( array(
			'post_id'         => $post_id,
			'status'          => 'completed',
			'creation_method' => 'manual',
			'post_type'       => 'post',
		) );

		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.7.14' );
		AIPS_DB_Migrations::check_and_run();

		$this->assertSame( 'page', $history_repository->get_by_id( $run_id )->post_type );
		$this->assertNull( $history_repository->get_by_id( $event_id )->post_type );
		$this->assertSame( 'post', $history_repository->get_by_id( $set_id )->post_type );
	}

	/**
	 * migrate_to_3_7_16() must move a status the old sync wrote to a post's
	 * content_indexing row back onto its generation run.
	 */
	public function test_migrate_to_3_7_16_repairs_statuses_written_to_the_wrong_row() {
		AIPS_DB_Manager::install_tables();

		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );

		$history_repository = new AIPS_History_Repository();
		$run_id             = $history_repository->create( array(
			'post_id'         => $post_id,
			'status'          => 'completed',
			'creation_method' => 'scheduled',
		) );
		$indexing_id        = $history_repository->create( array(
			'post_id'         => $post_id,
			'status'          => 'partial',
			'creation_method' => 'content_indexing',
		) );

		try {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.7.15' );
			AIPS_DB_Migrations::check_and_run();

			$this->assertSame( 'partial', $history_repository->get_by_id( $run_id )->status );
			$this->assertSame( 'completed', $history_repository->get_by_id( $indexing_id )->status );
		} finally {
			// install_tables() runs DDL, which commits, so the test case's rollback will not
			// remove these rows.
			global $wpdb;
			$wpdb->delete( $wpdb->prefix . 'aips_history', array( 'id' => $run_id ), array( '%d' ) );
			$wpdb->delete( $wpdb->prefix . 'aips_history', array( 'id' => $indexing_id ), array( '%d' ) );
			wp_delete_post( $post_id, true );
		}
	}

	/**
	 * migrate_to_3_7_17() must classify existing rows, then re-run the post_type backfill
	 * and the status repair, which both select rows by record_kind.
	 */
	public function test_migrate_to_3_7_17_classifies_rows_and_reruns_the_kind_based_repairs() {
		global $wpdb;

		AIPS_DB_Manager::install_tables();

		$post_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true' );

		$table = $wpdb->prefix . 'aips_history';
		$ids   = array();
		foreach ( array(
			'run'      => array( 'scheduled', 'completed' ),
			'indexing' => array( 'content_indexing', 'partial' ),
			'wrapper'  => array( 'topic_post_generation', 'completed' ),
		) as $key => $row ) {
			// Rows as an older install has them: record_kind left at the column default.
			$wpdb->insert( $table, array(
				'post_id'         => $post_id,
				'creation_method' => $row[0],
				'status'          => $row[1],
				'created_at'      => time(),
				'completed_at'    => time(),
			) );
			$ids[ $key ] = (int) $wpdb->insert_id;
		}

		try {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.7.16' );
			AIPS_DB_Migrations::check_and_run();

			$history = new AIPS_History_Repository();
			$this->assertSame( 'generation', $history->get_by_id( $ids['run'] )->record_kind );
			$this->assertSame( 'job', $history->get_by_id( $ids['indexing'] )->record_kind );
			$this->assertSame( 'event', $history->get_by_id( $ids['wrapper'] )->record_kind );

			// The repairs that select rows by kind ran after the classification.
			$this->assertSame( 'page', $history->get_by_id( $ids['run'] )->post_type );
			$this->assertSame( 'partial', $history->get_by_id( $ids['run'] )->status );
			$this->assertSame( 'completed', $history->get_by_id( $ids['indexing'] )->status );
		} finally {
			// install_tables() runs DDL, which commits, so the test case's rollback will not
			// remove these rows.
			foreach ( $ids as $id ) {
				$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
			}
			wp_delete_post( $post_id, true );
		}
	}

	/**
	 * Migration 3.7.18 backfills min_relevance for similarity authors, switches
	 * manual authors to inherit, leaves explicit modes alone, renames the stored
	 * `reject` fallback and deletes the hidden option family.
	 */
	public function test_migration_3_7_18_consolidates_author_auto_approval() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$table = $wpdb->prefix . 'aips_authors';

		$base = array('name' => 'M', 'field_niche' => 'n', 'topic_generation_frequency' => 'weekly', 'post_generation_frequency' => 'daily');
		$ids  = array();
		foreach (array(
			'manual'     => array('topic_auto_approval_mode' => 'manual', 'topic_auto_approval_min_score' => 70),
			'similarity' => array('topic_auto_approval_mode' => 'similarity', 'topic_auto_approval_min_score' => 55),
			'score'      => array('topic_auto_approval_mode' => 'score', 'topic_auto_approval_min_score' => 88),
			'all'        => array('topic_auto_approval_mode' => 'all'),
		) as $key => $cols) {
			$wpdb->insert($table, array_merge($base, $cols, array('created_at' => 1, 'updated_at' => 1)));
			$ids[$key] = (int) $wpdb->insert_id;
		}

		update_option('aips_author_topic_auto_approval_fallback', 'reject');
		update_option('aips_author_topic_auto_approval_enabled', true);
		update_option('aips_author_topic_approval_mode', 'embeddings');

		$method = new ReflectionMethod('AIPS_DB_Migrations', 'migrate_to_3_7_18');
		$method->setAccessible(true);
		$method->invoke(new AIPS_DB_Migrations());

		$row = function ($key) use ($wpdb, $table, $ids) {
			return $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$table}` WHERE id = %d", $ids[$key]));
		};

		$this->assertSame('inherit', $row('manual')->topic_auto_approval_mode);
		$this->assertSame('similarity', $row('similarity')->topic_auto_approval_mode);
		$this->assertSame(55, (int) $row('similarity')->topic_auto_approval_min_relevance);
		$this->assertSame('score', $row('score')->topic_auto_approval_mode);
		$this->assertSame(88, (int) $row('score')->topic_auto_approval_min_score);
		$this->assertSame(65, (int) $row('score')->topic_auto_approval_min_relevance);
		$this->assertSame('all', $row('all')->topic_auto_approval_mode);

		$this->assertSame('rejected', get_option('aips_author_topic_auto_approval_fallback'));
		$this->assertFalse(get_option('aips_author_topic_auto_approval_enabled', false));
		$this->assertFalse(get_option('aips_author_topic_approval_mode', false));

		$wpdb->query("DELETE FROM `{$table}` WHERE id IN (" . implode(',', $ids) . ')');
		delete_option('aips_author_topic_auto_approval_fallback');
	}

	/**
	 * Invoke the private migrate_to_3_7_22() on a fresh instance.
	 *
	 * @return bool
	 */
	private function run_migrate_3_7_22() {
		$migrations = new AIPS_DB_Migrations();
		$method     = new ReflectionMethod( $migrations, 'migrate_to_3_7_22' );
		$method->setAccessible( true );
		return (bool) $method->invoke( $migrations );
	}

	/**
	 * migrate_to_3_7_22() must drop the redundant single-column indexes that are
	 * left-prefixes of a composite and add the author_id_status_score covering
	 * index, so the per-author topic claim no longer filesorts.
	 */
	public function test_migrate_to_3_7_22_consolidates_indexes() {
		AIPS_DB_Manager::install_tables();

		global $wpdb;
		$history = $wpdb->prefix . 'aips_history';
		$topics  = $wpdb->prefix . 'aips_author_topics';

		// Recreate the pre-3.7.22 index layout.
		$wpdb->query( "ALTER TABLE `{$history}` ADD KEY status (status)" );
		$wpdb->query( "ALTER TABLE `{$history}` ADD KEY template_id (template_id)" );
		$wpdb->query( "ALTER TABLE `{$history}` ADD KEY post_id (post_id)" );
		$wpdb->query( "ALTER TABLE `{$topics}` DROP INDEX IF EXISTS author_id_status_score" );
		$wpdb->query( "ALTER TABLE `{$topics}` ADD KEY author_id (author_id)" );
		$wpdb->query( "ALTER TABLE `{$topics}` ADD KEY status (status)" );
		$wpdb->query( "ALTER TABLE `{$topics}` ADD KEY author_id_status (author_id, status)" );

		$this->assertTrue( $this->run_migrate_3_7_22() );

		$history_indexes = $wpdb->get_col( "SHOW INDEX FROM `{$history}`", 2 );
		$this->assertNotContains( 'status', $history_indexes, 'Redundant aips_history.status index should be dropped' );
		$this->assertNotContains( 'template_id', $history_indexes, 'Redundant aips_history.template_id index should be dropped' );
		$this->assertNotContains( 'post_id', $history_indexes, 'Redundant aips_history.post_id index should be dropped' );
		$this->assertContains( 'status_created', $history_indexes, 'Covering composite status_created must remain' );
		$this->assertContains( 'post_status', $history_indexes, 'Covering composite post_status must remain' );

		$topic_indexes = $wpdb->get_col( "SHOW INDEX FROM `{$topics}`", 2 );
		$this->assertContains( 'author_id_status_score', $topic_indexes, 'author_id_status_score covering index must be added' );
		$this->assertNotContains( 'author_id', $topic_indexes, 'Redundant author_id index should be dropped' );
		$this->assertNotContains( 'author_id_status', $topic_indexes, 'Redundant author_id_status index should be dropped' );
		$this->assertNotContains( 'status', $topic_indexes, 'Redundant status index should be dropped' );
		$this->assertContains( 'status_score_reviewed', $topic_indexes, 'status_score_reviewed must remain' );
	}

	/**
	 * migrate_to_3_7_22() must delete history_log rows whose parent history row
	 * no longer exists, and leave rows with a live parent untouched.
	 */
	public function test_migrate_to_3_7_22_deletes_orphaned_history_log() {
		AIPS_DB_Manager::install_tables();

		global $wpdb;
		$history = $wpdb->prefix . 'aips_history';
		$log     = $wpdb->prefix . 'aips_history_log';

		$wpdb->insert(
			$history,
			array( 'status' => 'completed', 'record_kind' => 'event', 'created_at' => 1700000000 ),
			array( '%s', '%s', '%d' )
		);
		$parent_id = (int) $wpdb->insert_id;

		$wpdb->insert(
			$log,
			array( 'history_id' => $parent_id, 'timestamp' => 1700000000 ),
			array( '%d', '%d' )
		);
		$live_log_id = (int) $wpdb->insert_id;

		$wpdb->insert(
			$log,
			array( 'history_id' => 999999999, 'timestamp' => 1700000000 ),
			array( '%d', '%d' )
		);
		$orphan_log_id = (int) $wpdb->insert_id;

		$this->assertTrue( $this->run_migrate_3_7_22() );

		$this->assertNull(
			$wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$log}` WHERE id = %d", $orphan_log_id ) ),
			'Orphaned history_log row should be deleted'
		);
		$this->assertSame(
			(string) $live_log_id,
			$wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$log}` WHERE id = %d", $live_log_id ) ),
			'history_log row with a live parent must be kept'
		);

		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$log}` WHERE id = %d", $live_log_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$history}` WHERE id = %d", $parent_id ) );
	}

	/**
	 * migrate_to_3_7_22() must strip the cached embedding vector from existing
	 * author_topics metadata while preserving every other metadata field.
	 */
	public function test_migrate_to_3_7_22_strips_metadata_embeddings() {
		AIPS_DB_Manager::install_tables();

		global $wpdb;
		$table = $wpdb->prefix . 'aips_author_topics';

		$wpdb->insert(
			$table,
			array(
				'author_id'    => 1,
				'topic_title'  => 'Bloated topic',
				'status'       => 'approved',
				'score'        => 90,
				'metadata'     => wp_json_encode( array(
					'embedding'           => array_fill( 0, 1536, 0.1234 ),
					'potential_duplicate' => false,
					'auto_approval_rule'  => 'similarity',
				) ),
				'generated_at' => 1700000000,
			),
			array( '%d', '%s', '%s', '%d', '%s', '%d' )
		);
		$topic_id = (int) $wpdb->insert_id;

		$this->assertTrue( $this->run_migrate_3_7_22() );

		$meta = json_decode(
			(string) $wpdb->get_var( $wpdb->prepare( "SELECT metadata FROM `{$table}` WHERE id = %d", $topic_id ) ),
			true
		);
		$this->assertArrayNotHasKey( 'embedding', $meta, 'embedding must be stripped from metadata' );
		$this->assertArrayHasKey( 'potential_duplicate', $meta, 'other metadata fields must be preserved' );
		$this->assertSame( 'similarity', $meta['auto_approval_rule'], 'other metadata values must be preserved' );

		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE id = %d", $topic_id ) );
	}

	/**
	 * migrate_to_3_7_22() must clear the aips_embeddings cache group from
	 * aips_cache while leaving other cache groups intact.
	 */
	public function test_migrate_to_3_7_22_clears_embeddings_cache() {
		AIPS_DB_Manager::install_tables();

		global $wpdb;
		$cache = $wpdb->prefix . 'aips_cache';

		$wpdb->insert(
			$cache,
			array( 'cache_key' => 'vec_post_1', 'cache_group' => 'aips_embeddings', 'value' => '[0.1,0.2]', 'expires_at' => 0, 'updated_at' => 1700000000 ),
			array( '%s', '%s', '%s', '%d', '%d' )
		);
		$wpdb->insert(
			$cache,
			array( 'cache_key' => 'keepme', 'cache_group' => 'aips_schedules', 'value' => 'x', 'expires_at' => 0, 'updated_at' => 1700000000 ),
			array( '%s', '%s', '%s', '%d', '%d' )
		);

		$this->assertTrue( $this->run_migrate_3_7_22() );

		$this->assertSame(
			'0',
			$wpdb->get_var( "SELECT COUNT(*) FROM `{$cache}` WHERE cache_group = 'aips_embeddings'" ),
			'embeddings cache group should be cleared'
		);
		$this->assertSame(
			'1',
			$wpdb->get_var( "SELECT COUNT(*) FROM `{$cache}` WHERE cache_group = 'aips_schedules'" ),
			'other cache groups must be left intact'
		);

		$wpdb->query( "DELETE FROM `{$cache}` WHERE cache_key IN ('vec_post_1','keepme')" );
	}

	/**
	 * migrate_to_3_7_22() must return true and be a safe, idempotent no-op on a
	 * second run (indexes already consolidated, no embeddings left to strip).
	 */
	public function test_migrate_to_3_7_22_is_idempotent() {
		AIPS_DB_Manager::install_tables();

		$this->assertTrue( $this->run_migrate_3_7_22() );
		$this->assertTrue( $this->run_migrate_3_7_22() );

		global $wpdb;
		$topics        = $wpdb->prefix . 'aips_author_topics';
		$topic_indexes = $wpdb->get_col( "SHOW INDEX FROM `{$topics}`", 2 );
		$this->assertContains( 'author_id_status_score', $topic_indexes );
	}

	/**
	 * Upgrading from 3.7.21 — the version owned by the author featured-image
	 * migration — must still run migrate_to_3_7_22().
	 *
	 * A shared 3.7.21 gate would treat that stamp as already applied and skip
	 * the index, metadata, cache, and orphan cleanup. The stored version is
	 * then stamped to AIPS_VERSION, so later migrations are not skipped.
	 */
	public function test_migrate_to_3_7_22_runs_on_upgrade_from_3_7_21() {
		AIPS_DB_Manager::install_tables();

		global $wpdb;
		$log = $wpdb->prefix . 'aips_history_log';

		$wpdb->insert(
			$log,
			array( 'history_id' => 999999991, 'timestamp' => 1700000000 ),
			array( '%d', '%d' )
		);
		$orphan_log_id = (int) $wpdb->insert_id;
		$this->assertGreaterThan( 0, $orphan_log_id );

		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.7.21' );
		AIPS_DB_Migrations::check_and_run();

		$this->assertNull(
			$wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$log}` WHERE id = %d", $orphan_log_id ) ),
			'Upgrade from 3.7.21 must run migrate_to_3_7_22() and delete orphaned history_log rows'
		);
		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );
		$this->assertSame( AIPS_VERSION, AIPS_Config::get_instance()->get_option( 'aips_db_version' ) );
	}

	/**
	 * Invoke the private migrate_to_3_7_23() on a fresh instance.
	 *
	 * @return bool
	 */
	private function run_migrate_3_7_23() {
		$migrations = new AIPS_DB_Migrations();
		$method     = new ReflectionMethod( $migrations, 'migrate_to_3_7_23' );
		$method->setAccessible( true );
		return (bool) $method->invoke( $migrations );
	}

	/**
	 * Invoke the private migrate_to_3_7_24() on a fresh instance.
	 *
	 * @return bool
	 */
	private function run_migrate_3_7_24() {
		$migrations = new AIPS_DB_Migrations();
		$method     = new ReflectionMethod( $migrations, 'migrate_to_3_7_24' );
		$method->setAccessible( true );
		return (bool) $method->invoke( $migrations );
	}

	/**
	 * migrate_to_3_7_23() must add generate_slug and slug_prompt when a site
	 * already stamped 3.7.22 is missing them. 3.7.20 is the history index
	 * migration, so the slug columns cannot share that gate. The upgrade then
	 * continues through 3.7.24 and stamps the current plugin version.
	 */
	public function test_migrate_to_3_7_23_adds_slug_columns_after_3_7_22() {
		AIPS_DB_Manager::install_tables();

		global $wpdb;
		$templates = $wpdb->prefix . 'aips_templates';
		$authors   = $wpdb->prefix . 'aips_authors';

		$drop_slug_columns = function () use ( $wpdb, $templates, $authors ) {
			$wpdb->query( "ALTER TABLE `{$templates}` DROP COLUMN generate_slug" );
			$wpdb->query( "ALTER TABLE `{$templates}` DROP COLUMN slug_prompt" );
			$wpdb->query( "ALTER TABLE `{$authors}` DROP COLUMN generate_slug" );
			$wpdb->query( "ALTER TABLE `{$authors}` DROP COLUMN slug_prompt" );
		};

		$assert_slug_columns = function ( $message ) use ( $wpdb, $templates, $authors ) {
			foreach ( array( $templates, $authors ) as $table ) {
				$columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
				$this->assertContains( 'generate_slug', $columns, $table . ' ' . $message );
				$this->assertContains( 'slug_prompt', $columns, $table . ' ' . $message );
			}
		};

		$drop_slug_columns();
		$this->assertTrue( $this->run_migrate_3_7_23() );
		$assert_slug_columns( 'must gain slug columns from migrate_to_3_7_23()' );

		$drop_slug_columns();
		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.7.22' );
		AIPS_DB_Migrations::check_and_run();
		$assert_slug_columns( 'must gain slug columns on upgrade from 3.7.22' );
		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );
		$this->assertSame( AIPS_VERSION, AIPS_Config::get_instance()->get_option( 'aips_db_version' ) );
	}

	/**
	 * migrate_to_3_7_24() adds the author featured-image columns that a site
	 * stamped 3.7.23 (the slug release) would otherwise skip, and it confirms
	 * the post-image tables. A second run is a no-op. Missing tables fail the
	 * migration and leave the stored version unchanged.
	 */
	public function test_migrate_to_3_7_24_adds_author_image_columns_after_3_7_23() {
		AIPS_DB_Manager::install_tables();

		global $wpdb;
		$authors   = $wpdb->prefix . 'aips_authors';
		$images    = $wpdb->prefix . 'aips_post_images';
		$generated = $wpdb->prefix . 'aips_post_images_generated';

		$drop_image_columns = function () use ( $wpdb, $authors ) {
			foreach ( array( 'image_prompt', 'featured_image_unsplash_keywords', 'featured_image_media_ids' ) as $column ) {
				$wpdb->query( "ALTER TABLE `{$authors}` DROP COLUMN {$column}" );
			}
		};

		$assert_image_columns = function ( $message ) use ( $wpdb, $authors, $images, $generated ) {
			$columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$authors}`", 0 );
			$this->assertContains( 'image_prompt', $columns, $message );
			$this->assertContains( 'featured_image_unsplash_keywords', $columns, $message );
			$this->assertContains( 'featured_image_media_ids', $columns, $message );
			$this->assertSame( $images, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $images ) ), $message );
			$this->assertSame( $generated, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $generated ) ), $message );
		};

		$drop_image_columns();
		$this->assertTrue( $this->run_migrate_3_7_24() );
		$assert_image_columns( 'must gain author image columns from migrate_to_3_7_24()' );
		$this->assertTrue( $this->run_migrate_3_7_24(), 'second run must be idempotent' );

		$drop_image_columns();
		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.7.23' );
		AIPS_DB_Migrations::check_and_run();
		$assert_image_columns( 'must gain author image columns on upgrade from 3.7.23' );
		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );

		// The test suite rewrites DROP TABLE to DROP TEMPORARY TABLE, which
		// cannot remove the permanent tables this assertion has to hide.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		$wpdb->query( "DROP TABLE `{$images}`" );
		$wpdb->query( "DROP TABLE `{$generated}`" );
		try {
			AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.7.23' );
			$this->assertFalse( $this->run_migrate_3_7_24(), 'missing post-image tables must fail the migration' );
			$this->assertSame( '3.7.23', get_option( 'aips_db_version' ), 'a failed migration must not stamp the version' );
		} finally {
			AIPS_DB_Manager::install_tables();
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		}
	}

	/**
	 * Invoke the private migrate_to_3_7_26() on a fresh instance.
	 *
	 * @return bool
	 */
	private function run_migrate_3_7_26() {
		$migrations = new AIPS_DB_Migrations();
		$method     = new ReflectionMethod( $migrations, 'migrate_to_3_7_26' );
		$method->setAccessible( true );
		return (bool) $method->invoke( $migrations );
	}

	/**
	 * WordPress PHPUnit rewrites CREATE/DROP TABLE to TEMPORARY variants.
	 * SHOW TABLES does not list those, and DROP TEMPORARY cannot remove a
	 * real table. 3.7.26 assertions need the unfiltered statements.
	 *
	 * @return void
	 */
	private function disable_wp_table_rewrites() {
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
	}

	/**
	 * Restore the suite's CREATE/DROP TABLE rewrites.
	 *
	 * @return void
	 */
	private function enable_wp_table_rewrites() {
		add_filter( 'query', array( $this, '_create_temporary_tables' ) );
		add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * migrate_to_3_7_26() must drop the retired Telemetry / Cache Monitor tables,
	 * copy the prune-interval option, and delete orphaned settings. A second run
	 * is a no-op.
	 */
	public function test_migrate_to_3_7_26_drops_retired_tables_and_options() {
		global $wpdb;

		$tables = array(
			$wpdb->prefix . 'aips_telemetry',
			$wpdb->prefix . 'aips_cache_index',
			$wpdb->prefix . 'aips_cache_events',
		);

		$this->disable_wp_table_rewrites();
		try {
			foreach ( $tables as $table ) {
				$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$table}` (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, PRIMARY KEY (id))" );
				$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), $table . ' must exist before the migration' );
			}

			update_option( 'aips_telemetry_prune_interval', 'weekly' );
			delete_option( 'aips_db_prune_interval' );
			update_option( 'aips_enable_telemetry', '1' );
			update_option( 'aips_cache_monitor_enabled', '1' );
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'aips_cache_monitor_maintenance' );

			$this->assertTrue( $this->run_migrate_3_7_26() );

			foreach ( $tables as $table ) {
				$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), $table . ' must be dropped' );
			}

			$this->assertSame( 'weekly', get_option( 'aips_db_prune_interval' ) );
			$this->assertFalse( get_option( 'aips_telemetry_prune_interval', false ) );
			$this->assertFalse( get_option( 'aips_enable_telemetry', false ) );
			$this->assertFalse( get_option( 'aips_cache_monitor_enabled', false ) );
			$this->assertFalse( wp_next_scheduled( 'aips_cache_monitor_maintenance' ) );

			$this->assertTrue( $this->run_migrate_3_7_26() );
			$this->assertSame( 'weekly', get_option( 'aips_db_prune_interval' ), 'second run must leave the migrated interval in place' );
		} finally {
			foreach ( $tables as $table ) {
				$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
			}
			$this->enable_wp_table_rewrites();
		}

		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.7.24' );
		AIPS_DB_Migrations::check_and_run();
		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );

		$table = $wpdb->prefix . 'aips_telemetry';
		$this->disable_wp_table_rewrites();
		try {
			$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$table}` (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, PRIMARY KEY (id))" );
			AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.8.0' );
			AIPS_DB_Migrations::check_and_run();
			$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ), 'sites already on 3.8.0 must still stamp 3.8.1' );
			$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), '3.8.0 installs must still drop retired telemetry tables' );
		} finally {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
			$this->enable_wp_table_rewrites();
		}
	}

	/**
	 * When aips_db_prune_interval is already stored, the legacy telemetry
	 * interval must not overwrite it.
	 */
	public function test_migrate_to_3_7_26_keeps_existing_db_prune_interval() {
		update_option( 'aips_db_prune_interval', 'daily' );
		update_option( 'aips_telemetry_prune_interval', 'weekly' );

		$this->assertTrue( $this->run_migrate_3_7_26() );
		$this->assertSame( 'daily', get_option( 'aips_db_prune_interval' ) );
		$this->assertFalse( get_option( 'aips_telemetry_prune_interval', false ) );
	}

	/**
	 * An invalid legacy prune interval must be stored as daily, not as raw junk.
	 */
	public function test_migrate_to_3_7_26_clamps_invalid_legacy_prune_interval() {
		delete_option( 'aips_db_prune_interval' );
		update_option( 'aips_telemetry_prune_interval', 'not-a-schedule' );

		$this->assertTrue( $this->run_migrate_3_7_26() );
		$this->assertSame( 'daily', get_option( 'aips_db_prune_interval' ) );
		$this->assertFalse( get_option( 'aips_telemetry_prune_interval', false ) );
	}

	/**
	 * A failed DROP TABLE must not stamp aips_db_version, so the next request retries.
	 */
	public function test_migrate_to_3_7_26_failed_drop_leaves_version_unstamped() {
		global $wpdb;

		$table = $wpdb->prefix . 'aips_telemetry';
		$this->disable_wp_table_rewrites();
		try {
			$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$table}` (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, PRIMARY KEY (id))" );
			$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
		} finally {
			$this->enable_wp_table_rewrites();
		}

		$block_drop = static function ( $query ) {
			if ( is_string( $query ) && false !== stripos( $query, 'DROP TABLE' ) && false !== stripos( $query, 'aips_telemetry' ) ) {
				return 'SELECT 1 WHERE 0';
			}
			return $query;
		};
		add_filter( 'query', $block_drop );

		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.7.24' );
		AIPS_DB_Migrations::check_and_run();

		remove_filter( 'query', $block_drop );

		$this->assertSame( '3.7.24', get_option( 'aips_db_version' ), 'failed DROP must leave the stored version unchanged' );
		$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), 'blocked DROP must leave the table in place' );

		$this->disable_wp_table_rewrites();
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		$this->enable_wp_table_rewrites();
	}

	/**
	 * New installs must not recreate the retired Telemetry / Cache Monitor tables.
	 */
	public function test_install_tables_does_not_create_retired_telemetry_or_cache_monitor_tables() {
		global $wpdb;

		AIPS_DB_Manager::install_tables();

		foreach ( array( 'aips_telemetry', 'aips_cache_index', 'aips_cache_events' ) as $table ) {
			$full_table = $wpdb->prefix . $table;
			$this->assertNull(
				$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $full_table ) ),
				$full_table . ' must not be created on install'
			);
		}
	}

	/**
	 * Invoke a private migration step.
	 *
	 * @param string $method Migration method name.
	 * @return bool
	 */
	private function run_migration_step( string $method ): bool {
		$reflection = new ReflectionMethod( AIPS_DB_Migrations::class, $method );
		$reflection->setAccessible( true );
		return (bool) $reflection->invoke( new AIPS_DB_Migrations() );
	}

	/**
	 * migrate_to_3_8_0() must copy an in-flight legacy auto-link run as an
	 * autolink_run job that keeps its ID, not as bulk post generation.
	 */
	public function test_migrate_to_3_8_0_keeps_legacy_autolink_runs_as_autolink_jobs() {
		global $wpdb;

		AIPS_DB_Manager::install_tables();
		$bulk_table = $wpdb->prefix . 'aips_bulk_batch_jobs';
		$jobs_table = $wpdb->prefix . 'aips_jobs';
		$job_id     = wp_generate_uuid4();

		$wpdb->query( "DELETE FROM `{$jobs_table}`" );
		$wpdb->query( "DELETE FROM `{$bulk_table}`" );

		try {
			$wpdb->insert(
				$bulk_table,
				array(
					'job_id'       => $job_id,
					'job_type'     => AIPS_Autolink_Run_Service::JOB_TYPE,
					'items_json'   => wp_json_encode( array( 5, 6, 7, 8 ) ),
					'options_json' => wp_json_encode( array( 'scope' => 'low' ) ),
					'status'       => 'processing',
					'total'        => 4,
					'processed'    => 2,
					'created_at'   => time() - 600,
					'updated_at'   => time() - 60,
				)
			);

			$this->assertTrue( $this->run_migration_step( 'migrate_to_3_8_0' ) );

			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$jobs_table}` WHERE job_id = %s", $job_id ) );
			$this->assertNotNull( $row, 'The run keeps its job ID so its state option still points at it.' );
			$this->assertSame( AIPS_Autolink_Run_Service::JOB_TYPE, $row->job_type );
			$this->assertSame( AIPS_Job_Registry::GROUP_INDEXER, $row->group_name );
			$this->assertSame( AIPS_Job_Record::STATUS_RUNNING, $row->status );
			$this->assertSame( 2, (int) $row->processed );
			$this->assertSame( array( 'items' => array( 5, 6, 7, 8 ), 'scope' => 'low' ), json_decode( $row->payload_json, true ) );
			$this->assertFalse(
				wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $job_id ) ),
				'Auto-link runs tick on their own hook, never aips_job_tick.'
			);
		} finally {
			$wpdb->query( "DELETE FROM `{$jobs_table}`" );
			$wpdb->query( "DELETE FROM `{$bulk_table}`" );
			wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
		}
	}

	/**
	 * migrate_to_3_8_2() must give auto-link runs that 3.8.0 copied as bulk
	 * generation jobs their type back: the tracked run paused at its own
	 * progress, other copies cancelled, real bulk jobs untouched.
	 */
	public function test_migrate_to_3_8_2_repairs_autolink_runs_copied_as_bulk_jobs() {
		global $wpdb;

		AIPS_DB_Manager::install_tables();
		$jobs_table = $wpdb->prefix . 'aips_jobs';
		$repo       = new AIPS_Job_Repository();
		$current_id = wp_generate_uuid4();
		$old_id     = wp_generate_uuid4();
		$bulk_id    = wp_generate_uuid4();

		$wpdb->query( "DELETE FROM `{$jobs_table}`" );

		$hijacked = function ( string $job_id, string $status ) use ( $repo ) {
			$repo->insert(
				array(
					'job_id'     => $job_id,
					'job_type'   => AIPS_Job_Registry::TYPE_BULK_POST_GENERATION,
					'group_name' => AIPS_Job_Registry::GROUP_BULK_BATCH,
					'status'     => $status,
					'total'      => 5,
					'processed'  => 4,
					'failed'     => 3,
					'cursor_id'  => 4,
					'payload'    => array(
						'scope'          => 'orphans',
						'items'          => array( 1, 2, 3, 4, 5 ),
						'strategy'       => 'autolink_run',
						'queue_job_type' => 'autolink_run',
					),
				)
			);
		};

		try {
			$hijacked( $current_id, AIPS_Job_Record::STATUS_PENDING );
			$hijacked( $old_id, AIPS_Job_Record::STATUS_COMPLETED );
			$repo->insert(
				array(
					'job_id'     => $bulk_id,
					'job_type'   => AIPS_Job_Registry::TYPE_BULK_POST_GENERATION,
					'group_name' => AIPS_Job_Registry::GROUP_BULK_BATCH,
					'status'     => AIPS_Job_Record::STATUS_PENDING,
					'total'      => 1,
					'payload'    => array( 'items' => array( 9 ), 'strategy' => 'author_topic_post' ),
				)
			);
			wp_schedule_single_event( time() + 60, AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $current_id ) );
			update_option(
				AIPS_Autolink_Run_Service::CURRENT_OPTION,
				array( 'job_id' => $current_id, 'status' => 'processing', 'processed' => 2 ),
				false
			);

			$this->assertTrue( $this->run_migration_step( 'migrate_to_3_8_2' ) );

			$current = $repo->find( $current_id );
			$this->assertSame( AIPS_Autolink_Run_Service::JOB_TYPE, $current->get_job_type() );
			$this->assertSame( AIPS_Job_Registry::GROUP_INDEXER, $current->get_group_name() );
			$this->assertSame( AIPS_Job_Record::STATUS_PAUSED, $current->get_status() );
			$this->assertSame( 2, $current->get_processed(), 'Progress comes from the run state, not the bulk handler.' );
			$this->assertSame( 0, $current->get_failed() );
			$this->assertSame( array( 'items' => array( 1, 2, 3, 4, 5 ), 'scope' => 'orphans' ), $current->get_payload() );
			$this->assertFalse( wp_next_scheduled( AIPS_Job_Registry::DEFAULT_TICK_HOOK, array( $current_id ) ) );

			$old = $repo->find( $old_id );
			$this->assertSame( AIPS_Autolink_Run_Service::JOB_TYPE, $old->get_job_type() );
			$this->assertSame( AIPS_Job_Record::STATUS_CANCELLED, $old->get_status() );

			$bulk = $repo->find( $bulk_id );
			$this->assertSame( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, $bulk->get_job_type() );
			$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $bulk->get_status() );

			// Idempotent: a second pass finds nothing left to repair.
			$this->assertTrue( $this->run_migration_step( 'migrate_to_3_8_2' ) );
			$this->assertSame( AIPS_Job_Record::STATUS_PAUSED, $repo->find( $current_id )->get_status() );
		} finally {
			$wpdb->query( "DELETE FROM `{$jobs_table}`" );
			delete_option( AIPS_Autolink_Run_Service::CURRENT_OPTION );
			wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
		}
	}

	public function test_migrate_to_3_8_4_adds_last_success_run_and_is_idempotent() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();

		$table = $wpdb->prefix . 'aips_schedule';
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'last_success_run' ) ) ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `last_success_run`" );
		}
		$this->assertNull(
			$wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'last_success_run' ) ) ),
			'Pre-condition: last_success_run column should be absent before 3.8.4 migration.'
		);

		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.8.3' );
		AIPS_DB_Migrations::check_and_run();

		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );
		$this->assertNotNull(
			$wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'last_success_run' ) ) ),
			'migrate_to_3_8_4 must add last_success_run column to aips_schedule.'
		);

		// Idempotent re-run must succeed with no DB errors.
		$migration = new ReflectionMethod( AIPS_DB_Migrations::class, 'migrate_to_3_8_4' );
		$migration->setAccessible( true );
		$this->assertTrue( $migration->invoke( new AIPS_DB_Migrations() ) );
		$this->assertSame( '', $wpdb->last_error );
	}

	public function test_migrate_to_3_8_4_failure_preserves_version_and_retries() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();

		$table = $wpdb->prefix . 'aips_schedule';
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'last_success_run' ) ) ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `last_success_run`" );
		}

		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.8.3' );
		$fail_alter = static function( $query ) use ( $table ) {
			// Fail migrate_to_3_8_4()'s backticked ALTER TABLE, and let dbDelta's
			// ALTER TABLE no-op cleanly so run_upgrade() reaches migrate_to_3_8_4()
			// with the column still absent.
			if ( str_starts_with( $query, "ALTER TABLE `{$table}` ADD COLUMN `last_success_run`" ) ) {
				return 'INVALID 3.8.4 migration fixture';
			}
			if ( false !== stripos( $query, 'ALTER TABLE' ) && false !== strpos( $query, $table ) && false !== strpos( $query, 'last_success_run' ) ) {
				return 'SELECT 1';
			}
			return $query;
		};
		$previous = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail_alter );
		try {
			AIPS_DB_Migrations::check_and_run();
			$this->assertSame( '3.8.3', get_option( 'aips_db_version' ), 'Failed 3.8.4 migration must preserve prior db version for retry.' );
			$this->assertSame( '3.8.3', AIPS_Config::get_instance()->get_option( 'aips_db_version' ) );
		} finally {
			remove_filter( 'query', $fail_alter );
			$wpdb->suppress_errors( $previous );
			// Recover schema even if assertions above fail.
			AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.8.3' );
			AIPS_DB_Migrations::check_and_run();
		}

		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );
		$this->assertNotNull(
			$wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'last_success_run' ) ) ),
			'Retry after transient SQL failure must add last_success_run column.'
		);

		// Missing schedule table must also cause migrate_to_3_8_4() to return false.
		$missing_table = static function( $query ) {
			if ( false !== stripos( $query, 'SHOW TABLES LIKE' ) && false !== strpos( $query, 'schedule' ) ) {
				return 'SELECT NULL';
			}
			return $query;
		};
		$migration = new ReflectionMethod( AIPS_DB_Migrations::class, 'migrate_to_3_8_4' );
		$migration->setAccessible( true );
		add_filter( 'query', $missing_table );
		try {
			$this->assertFalse( $migration->invoke( new AIPS_DB_Migrations() ), 'migrate_to_3_8_4 must return false when aips_schedule table is missing.' );
		} finally {
			remove_filter( 'query', $missing_table );
		}
	}

	public function test_migrate_to_3_8_6_installs_missed_runs_table_and_schedules_sweep_cron() {
		global $wpdb;
		$missed_table = $wpdb->prefix . 'aips_schedule_missed_runs';

		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS `{$missed_table}`" );
		$this->disable_wp_table_rewrites();
		try {
			$wpdb->query( "DROP TABLE IF EXISTS `{$missed_table}`" );
			wp_clear_scheduled_hook( 'aips_missed_runs_sweep' );

			$this->assertNull(
				$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $missed_table ) ) ),
				'Pre-condition: missed runs table should be absent before 3.8.6 migration.'
			);
			$this->assertFalse( wp_next_scheduled( 'aips_missed_runs_sweep' ) );

			AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.8.5' );
			AIPS_DB_Migrations::check_and_run();

			$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );
			$this->assertSame(
				$missed_table,
				$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $missed_table ) ) ),
				'migrate_to_3_8_6 must install aips_schedule_missed_runs table.'
			);
			$this->assertNotFalse(
				wp_next_scheduled( 'aips_missed_runs_sweep' ),
				'migrate_to_3_8_6 must schedule aips_missed_runs_sweep on upgrades.'
			);
		} finally {
			AIPS_DB_Manager::install_tables();
			$this->enable_wp_table_rewrites();
			wp_clear_scheduled_hook( 'aips_missed_runs_sweep' );
		}
	}

	/**
	 * migrate_to_3_8_5() must add attempts, last_error, and status_attempts_id,
	 * remain idempotent, and return false when the target table is missing.
	 */
	public function test_migrate_to_3_8_5_adds_columns_is_idempotent_and_fails_when_table_missing() {
		global $wpdb;

		AIPS_DB_Manager::install_tables();
		$table        = $wpdb->prefix . 'aips_author_topics';
		$backup_table = $wpdb->prefix . 'aips_author_topics_bak_385';

		if ( $wpdb->get_row( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'status_attempts_id'" ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `status_attempts_id`" );
		}
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'last_error' ) ) ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `last_error`" );
		}
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'attempts' ) ) ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `attempts`" );
		}

		$this->assertNull(
			$wpdb->get_row( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'status_attempts_id'" ),
			'Pre-condition: status_attempts_id index should be absent before 3.8.5 migration.'
		);
		$this->assertNull(
			$wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'last_error' ) ) ),
			'Pre-condition: last_error column should be absent before 3.8.5 migration.'
		);
		$this->assertNull(
			$wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'attempts' ) ) ),
			'Pre-condition: attempts column should be absent before 3.8.5 migration.'
		);

		$this->assertTrue( $this->run_migration_step( 'migrate_to_3_8_5' ) );
		$this->assertNotEmpty( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'attempts' ) ) );
		$this->assertNotEmpty( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'last_error' ) ) );
		$this->assertNotEmpty( $wpdb->get_row( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'status_attempts_id'" ) );

		// Idempotent re-run.
		$this->assertTrue( $this->run_migration_step( 'migrate_to_3_8_5' ) );

		// Missing table must return false so run_upgrade() preserves the old DB version and retries.
		$wpdb->query( "DROP TABLE IF EXISTS `{$backup_table}`" );
		$wpdb->query( "RENAME TABLE `{$table}` TO `{$backup_table}`" );
		try {
			$this->assertFalse( $this->run_migration_step( 'migrate_to_3_8_5' ) );
		} finally {
			$wpdb->query( "RENAME TABLE `{$backup_table}` TO `{$table}`" );
		}
	}

	/**
	 * A failed 3.8.5 ALTER must preserve aips_db_version at 3.8.4 so the next
	 * request retries and completes the author-topics attempt-tracking schema.
	 */
	public function test_migrate_to_3_8_5_failure_preserves_version_and_retries() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();

		$table = $wpdb->prefix . 'aips_author_topics';
		if ( $wpdb->get_row( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'status_attempts_id'" ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `status_attempts_id`" );
		}
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'last_error' ) ) ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `last_error`" );
		}
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'attempts' ) ) ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `attempts`" );
		}

		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.8.4' );
		$fail_alter = static function( $query ) use ( $table ) {
			// Fail migrate_to_3_8_5()'s backticked ALTER TABLE, and let dbDelta's
			// ALTER TABLE no-op cleanly so run_upgrade() reaches migrate_to_3_8_5()
			// with the columns and index still absent.
			if ( str_starts_with( $query, "ALTER TABLE `{$table}` ADD COLUMN `attempts`" ) ) {
				return 'INVALID 3.8.5 migration fixture';
			}
			if (
				false !== stripos( $query, 'ALTER TABLE' )
				&& false !== strpos( $query, $table )
				&& (
					false !== strpos( $query, 'attempts' )
					|| false !== strpos( $query, 'last_error' )
					|| false !== strpos( $query, 'status_attempts_id' )
				)
			) {
				return 'SELECT 1';
			}
			return $query;
		};
		$previous = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail_alter );
		try {
			AIPS_DB_Migrations::check_and_run();
			$this->assertSame( '3.8.4', get_option( 'aips_db_version' ), 'Failed 3.8.5 migration must preserve prior db version for retry.' );
			$this->assertSame( '3.8.4', AIPS_Config::get_instance()->get_option( 'aips_db_version' ) );
		} finally {
			remove_filter( 'query', $fail_alter );
			$wpdb->suppress_errors( $previous );
			// Recover schema even if assertions above fail.
			AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.8.4' );
			AIPS_DB_Migrations::check_and_run();
		}

		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );
		$this->assertSame( AIPS_VERSION, AIPS_Config::get_instance()->get_option( 'aips_db_version' ) );
		$this->assertNotEmpty(
			$wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'attempts' ) ) ),
			'Retry after transient SQL failure must add attempts column.'
		);
		$this->assertNotEmpty(
			$wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( 'last_error' ) ) ),
			'Retry after transient SQL failure must add last_error column.'
		);
		$this->assertNotEmpty(
			$wpdb->get_row( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'status_attempts_id'" ),
			'Retry after transient SQL failure must add status_attempts_id index.'
		);
	}

	// --- 3.9.0: Monetization roadmap (Affiliate Links v2 columns, Ad Configuration,
	// Unified Monetization Blocks, Attribution). See AIPS Monetization test plan F02/F03. ---

	/**
	 * migrate_to_3_9_0() must add the new Affiliate Links v2 columns to an
	 * existing aips_affiliate_links table, and be safe to run twice.
	 */
	public function test_migrate_to_3_9_0_adds_affiliate_v2_columns_and_is_idempotent() {
		global $wpdb;

		AIPS_DB_Manager::install_tables();
		$table = $wpdb->prefix . 'aips_affiliate_links';

		foreach ( array( 'promo_code', 'preferred_anchors', 'injection_mode', 'cloak_slug' ) as $column ) {
			if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( $column ) ) ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$column}`" );
			}
		}

		foreach ( array( 'promo_code', 'preferred_anchors', 'injection_mode', 'cloak_slug' ) as $column ) {
			$this->assertNull(
				$wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( $column ) ) ),
				"Pre-condition: {$column} should be absent before the 3.9.0 migration."
			);
		}

		$this->assertTrue( $this->run_migration_step( 'migrate_to_3_9_0' ) );

		foreach ( array( 'promo_code', 'preferred_anchors', 'injection_mode', 'cloak_slug' ) as $column ) {
			$this->assertNotEmpty(
				$wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $wpdb->esc_like( $column ) ) ),
				"3.9.0 migration must add the {$column} column."
			);
		}

		$default = $wpdb->get_row( "SHOW COLUMNS FROM `{$table}` LIKE 'injection_mode'" );
		$this->assertSame( 'hybrid', $default->Default, 'injection_mode must default existing rows to hybrid.' );

		// Idempotent re-run: no fatal, columns remain intact.
		$this->assertTrue( $this->run_migration_step( 'migrate_to_3_9_0' ) );
		$this->assertNotEmpty( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'cloak_slug' ) ) );
	}

	/**
	 * migrate_to_3_9_0() must add ad_slot_profile_id to both aips_templates
	 * and aips_schedule, defaulting existing rows to 0 (no profile), and be
	 * safe to run twice.
	 */
	public function test_migrate_to_3_9_0_adds_ad_slot_profile_id_to_templates_and_schedule() {
		global $wpdb;

		AIPS_DB_Manager::install_tables();

		foreach ( array( 'aips_templates', 'aips_schedule' ) as $table_slug ) {
			$table = $wpdb->prefix . $table_slug;
			if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'ad_slot_profile_id' ) ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `ad_slot_profile_id`" );
			}
			$this->assertNull(
				$wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'ad_slot_profile_id' ) ),
				"Pre-condition: ad_slot_profile_id should be absent from {$table_slug} before the 3.9.0 migration."
			);
		}

		$this->assertTrue( $this->run_migration_step( 'migrate_to_3_9_0' ) );

		foreach ( array( 'aips_templates', 'aips_schedule' ) as $table_slug ) {
			$table  = $wpdb->prefix . $table_slug;
			$column = $wpdb->get_row( "SHOW COLUMNS FROM `{$table}` LIKE 'ad_slot_profile_id'" );
			$this->assertNotEmpty( $column, "3.9.0 migration must add ad_slot_profile_id to {$table_slug}." );
			$this->assertSame( '0', $column->Default, "ad_slot_profile_id on {$table_slug} must default existing rows to no profile." );
		}

		// Idempotent re-run.
		$this->assertTrue( $this->run_migration_step( 'migrate_to_3_9_0' ) );
	}

	/**
	 * An upgrade from a pre-3.9.0 stored version must run migrate_to_3_9_0()
	 * for the column adds and reach AIPS_VERSION, and install_tables()'s
	 * dbDelta pass (run after structural migrations, per run_upgrade()'s call
	 * order) must create the new monetization tables that 3.9.0 introduced
	 * (aips_ad_slot_profiles, aips_ad_sets, aips_monetization_blocks,
	 * aips_affiliate_clicks), not just alter existing ones.
	 */
	public function test_check_and_run_from_pre_3_9_0_creates_new_monetization_tables_and_columns() {
		global $wpdb;

		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.8.6' );

		AIPS_DB_Migrations::check_and_run();

		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );

		foreach ( array( 'aips_ad_slot_profiles', 'aips_ad_sets', 'aips_monetization_blocks', 'aips_affiliate_clicks' ) as $table_slug ) {
			$table = $wpdb->prefix . $table_slug;
			$this->assertSame(
				$table,
				$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ),
				"Upgrading from 3.8.6 must create the {$table_slug} table."
			);
		}

		foreach ( array( 'promo_code', 'preferred_anchors', 'injection_mode', 'cloak_slug' ) as $column ) {
			$this->assertNotEmpty(
				$wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$wpdb->prefix}aips_affiliate_links` LIKE %s", $wpdb->esc_like( $column ) ) ),
				"Upgrading from 3.8.6 must add the {$column} column to aips_affiliate_links."
			);
		}

		foreach ( array( 'aips_templates', 'aips_schedule' ) as $table_slug ) {
			$this->assertNotEmpty(
				$wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$wpdb->prefix}{$table_slug}` LIKE %s", 'ad_slot_profile_id' ) ),
				"Upgrading from 3.8.6 must add ad_slot_profile_id to {$table_slug}."
			);
		}

		// Re-running check_and_run() at the current version must be a safe no-op
		// (covers interrupted-then-resumed upgrades landing exactly on AIPS_VERSION).
		AIPS_DB_Migrations::check_and_run();
		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );
	}

	/**
	 * A fresh install (no stored aips_db_version at all) must receive the
	 * monetization schema directly from get_schema() / install_tables(),
	 * without depending on migrate_to_3_9_0() ever running.
	 */
	public function test_fresh_install_receives_monetization_schema_without_migration() {
		global $wpdb;

		// No aips_db_version option at all: simulates a brand-new site.
		delete_option( 'aips_db_version' );
		AIPS_Config::get_instance()->set_option( 'aips_db_version', null );

		AIPS_DB_Migrations::check_and_run();

		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );

		foreach ( array( 'aips_ad_slot_profiles', 'aips_ad_sets', 'aips_monetization_blocks', 'aips_affiliate_clicks' ) as $table_slug ) {
			$table = $wpdb->prefix . $table_slug;
			$this->assertSame(
				$table,
				$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ),
				"Fresh install must create the {$table_slug} table."
			);
		}

		foreach ( array( 'promo_code', 'preferred_anchors', 'injection_mode', 'cloak_slug' ) as $column ) {
			$this->assertNotEmpty(
				$wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$wpdb->prefix}aips_affiliate_links` LIKE %s", $wpdb->esc_like( $column ) ) ),
				"Fresh install must include the {$column} column on aips_affiliate_links."
			);
		}
	}

	/**
	 * Indexes added from the performance audit (#2576) must exist after install_tables().
	 */
	public function test_install_tables_creates_performance_audit_indexes() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();

		$expected = array(
			'aips_history'    => array(
				'kind_created_status'  => array( 'record_kind', 'created_at', 'status' ),
				'kind_method_created'  => array( 'record_kind', 'creation_method', 'created_at' ),
				'kind_status_template' => array( 'record_kind', 'status', 'template_id' ),
				'method_created'       => array( 'creation_method', 'created_at' ),
				'campaign_cover'       => array( 'campaign_id', 'record_kind', 'status', 'post_id' ),
				'post_status'          => array( 'post_id', 'status', 'record_kind' ),
			),
			'aips_link_index' => array(
				'link_summary' => array( 'link_type', 'source_post_id', 'target_post_id' ),
			),
		);

		foreach ( $expected as $table => $indexes ) {
			$full = $wpdb->prefix . $table;
			foreach ( $indexes as $name => $columns ) {
				$actual = $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM `{$full}` WHERE Key_name = %s", $name ), 4 );
				$this->assertSame( $columns, $actual, "{$table}.{$name} must index " . implode( ', ', $columns ) );
			}
		}
	}

	/**
	 * migrate_performance_audit_indexes() batches all missing aips_history audit
	 * indexes into a single ALTER TABLE statement so large sites avoid 8 scans.
	 */
	public function test_migrate_performance_audit_indexes_batches_into_single_alter() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$table = $wpdb->prefix . 'aips_history';

		$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `status_method`, DROP INDEX `kind_method_created`" );

		$alters = array();
		$spy    = static function ( $query ) use ( $table, &$alters ) {
			if ( false !== stripos( $query, 'ALTER TABLE' ) && false !== strpos( $query, $table ) ) {
				$alters[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $spy );
		try {
			$ok = ( new AIPS_DB_Migrations() )->migrate_performance_audit_indexes();
		} finally {
			remove_filter( 'query', $spy );
		}

		$this->assertTrue( $ok );
		$this->assertCount( 1, $alters, 'Missing audit indexes must be added in a single batched ALTER TABLE.' );
		$this->assertStringContainsString( 'status_method', $alters[0] );
		$this->assertStringContainsString( 'kind_method_created', $alters[0] );

		$keys = $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 );
		$this->assertContains( 'status_method', $keys );
		$this->assertContains( 'kind_method_created', $keys );
	}

	/**
	 * Upgrading widens post_status and drops the two indexes that wider ones cover,
	 * from every version since 3.12.0.
	 *
	 * @dataProvider provide_versions_before_index_cleanup
	 */
	public function test_upgrade_widens_post_status_and_drops_redundant_indexes( $from_version ) {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$history = $wpdb->prefix . 'aips_history';
		$links   = $wpdb->prefix . 'aips_link_index';

		$wpdb->query( "ALTER TABLE `{$history}` DROP INDEX `post_status`, ADD KEY `post_status` (`post_id`, `status`), ADD KEY `campaign_id` (`campaign_id`)" );
		$wpdb->query( "ALTER TABLE `{$links}` DROP INDEX `link_summary`, ADD KEY `link_type` (`link_type`)" );

		AIPS_Config::get_instance()->set_option( 'aips_db_version', $from_version );
		AIPS_DB_Migrations::check_and_run();

		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );
		$this->assertSame( array( 'post_id', 'status', 'record_kind' ), $wpdb->get_col( "SHOW INDEX FROM `{$history}` WHERE Key_name = 'post_status'", 4 ) );

		$history_keys = $wpdb->get_col( "SHOW INDEX FROM `{$history}`", 2 );
		$this->assertContains( 'campaign_cover', $history_keys );
		$this->assertNotContains( 'campaign_id', $history_keys );

		$link_keys = $wpdb->get_col( "SHOW INDEX FROM `{$links}`", 2 );
		$this->assertContains( 'link_summary', $link_keys );
		$this->assertNotContains( 'link_type', $link_keys );
	}

	public function provide_versions_before_index_cleanup() {
		return array( array( '3.12.0' ), array( '3.12.1' ), array( '3.12.2' ) );
	}

	/**
	 * A history table older than record_kind gets the wide post_status from dbDelta,
	 * which cannot change an index that is still there.
	 */
	public function test_post_status_is_widened_when_record_kind_is_missing() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$table = $wpdb->prefix . 'aips_history';

		$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `post_status`, DROP INDEX `record_kind_status_post`, DROP INDEX `kind_created_status`, DROP INDEX `kind_status_template`, DROP INDEX `campaign_cover`, DROP INDEX `kind_status_author`, DROP INDEX `kind_method_created`, ADD KEY `post_status` (`post_id`, `status`)" );
		if ( $wpdb->get_row( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'kind_context_created'" ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `kind_context_created`" );
		}
		$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `record_kind`" );
		$this->assertNull( $wpdb->get_row( "SHOW COLUMNS FROM `{$table}` LIKE 'record_kind'" ) );

		$this->assertTrue( ( new AIPS_DB_Migrations() )->migrate_performance_audit_indexes() );
		AIPS_DB_Manager::install_tables();

		$this->assertSame( array( 'post_id', 'status', 'record_kind' ), $wpdb->get_col( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'post_status'", 4 ) );
	}

	/**
	 * migrate_to_3_11_3() creates a STORED (not VIRTUAL) has_context column and
	 * kind_context_created index, and sets aips_history_has_context to '1'.
	 */
	public function test_migrate_to_3_11_3_creates_stored_has_context_column_and_index() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$table = $wpdb->prefix . 'aips_history';

		$ok = ( new AIPS_DB_Migrations() )->migrate_to_3_11_3();
		$this->assertTrue( $ok );

		$col = $wpdb->get_row( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'has_context' ) );
		$this->assertNotEmpty( $col );
		$this->assertStringNotContainsStringIgnoringCase( 'VIRTUAL', (string) $col->Extra, 'has_context must be STORED/PERSISTENT to avoid MariaDB 10.6 VIRTUAL range+filesort bug.' );

		$keys = $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 );
		$this->assertContains( 'kind_context_created', $keys );
		$this->assertSame( '1', (string) get_option( AIPS_DB_Migrations::HISTORY_CONTEXT_OPTION ) );
	}

	/**
	 * A recreated history table has no has_context column, so the "ready" record must go.
	 */
	public function test_recreated_history_table_resets_has_context_and_reschedules() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$table = $wpdb->prefix . 'aips_history';
		$this->assertTrue( ( new AIPS_DB_Migrations() )->migrate_to_3_11_3() );

		AIPS_DB_Manager::install_tables();
		$this->assertSame( '1', (string) get_option( AIPS_DB_Migrations::HISTORY_CONTEXT_OPTION ), 'An intact column keeps the record.' );

		$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `kind_context_created`" );
		$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `has_context`" );
		wp_clear_scheduled_hook( 'aips_migrate_history_has_context' );
		update_option( AIPS_DB_Migrations::HAS_CONTEXT_ATTEMPTS_OPTION, 3 );
		AIPS_DB_Manager::install_tables();

		$this->assertSame( '0', (string) get_option( AIPS_DB_Migrations::HISTORY_CONTEXT_OPTION, '0' ) );
		$this->assertStringContainsString( 'IS NULL', AIPS_History_Sql::has_context_condition( 'h' ) );
		$this->assertNotFalse( wp_next_scheduled( 'aips_migrate_history_has_context' ) );
		$this->assertTrue( ( new AIPS_DB_Migrations() )->migrate_to_3_11_3() );
	}

	/**
	 * The lock covers the index build, and failed index builds use up the attempts.
	 */
	public function test_has_context_index_failures_are_locked_and_capped() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$table = $wpdb->prefix . 'aips_history';
		$this->assertTrue( ( new AIPS_DB_Migrations() )->migrate_to_3_11_3() );
		$this->assertFalse( get_option( AIPS_DB_Migrations::HAS_CONTEXT_ATTEMPTS_OPTION ), 'Success clears the attempts.' );
		$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `kind_context_created`" );

		$locked = array();
		$break  = static function ( $sql ) use ( &$locked ) {
			if ( false === strpos( $sql, 'ADD KEY `kind_context_created`' ) ) {
				return $sql;
			}
			$locked[] = false !== get_option( AIPS_DB_Migrations::HAS_CONTEXT_LOCK_OPTION );
			return 'ALTER TABLE broken';
		};
		add_filter( 'query', $break );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertFalse( ( new AIPS_DB_Migrations() )->migrate_to_3_11_3() );
		}
		remove_filter( 'query', $break );

		$this->assertSame( array( true, true, true ), $locked );
		$this->assertFalse( get_option( AIPS_DB_Migrations::HAS_CONTEXT_LOCK_OPTION ), 'The lock is released.' );

		delete_option( AIPS_DB_Migrations::HAS_CONTEXT_ATTEMPTS_OPTION );
		add_option( AIPS_DB_Migrations::HAS_CONTEXT_LOCK_OPTION, (string) ( time() + 60 ), '', false );
		$this->assertFalse( ( new AIPS_DB_Migrations() )->migrate_to_3_11_3(), 'A held lock blocks a second run.' );
		$this->assertFalse( get_option( AIPS_DB_Migrations::HAS_CONTEXT_ATTEMPTS_OPTION ), 'A blocked run is not an attempt.' );
		delete_option( AIPS_DB_Migrations::HAS_CONTEXT_LOCK_OPTION );
		$this->assertTrue( ( new AIPS_DB_Migrations() )->migrate_to_3_11_3() );
	}

	/**
	 * Generated columns stay out of backups and are ignored on insert.
	 */
	public function test_history_rows_survive_backup_and_restore_with_the_generated_column() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$table = $wpdb->prefix . 'aips_history';
		$this->assertTrue( ( new AIPS_DB_Migrations() )->migrate_to_3_11_3() );

		$wpdb->insert( $table, array( 'uuid' => 'backup-roundtrip', 'status' => 'completed', 'creation_method' => 'manual', 'created_at' => 1700000000 ) );
		$manager = new AIPS_DB_Manager();
		$rows    = array_values( array_filter( $manager->backup_data()['aips_history'], static function ( $row ) {
			return 'backup-roundtrip' === $row['uuid'];
		} ) );
		$this->assertCount( 1, $rows );
		$this->assertArrayNotHasKey( 'has_context', $rows[0] );

		$wpdb->delete( $table, array( 'uuid' => 'backup-roundtrip' ) );
		$rows[0]['has_context'] = '1'; // As in an export made before the fix.
		$this->assertSame( 0, $manager->restore_data( array( 'aips_history' => $rows ) ) );
		$this->assertSame( '1', (string) $wpdb->get_var( "SELECT has_context FROM `{$table}` WHERE uuid = 'backup-roundtrip'" ) );
		$wpdb->delete( $table, array( 'uuid' => 'backup-roundtrip' ) );
	}

	public function test_failed_history_index_change_is_retried_a_limited_number_of_times() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$table = $wpdb->prefix . 'aips_history';
		$hook  = AIPS_DB_Migrations::HISTORY_INDEX_RETRY_HOOK;
		delete_option( AIPS_DB_Migrations::HISTORY_INDEX_ATTEMPTS_OPTION );
		wp_clear_scheduled_hook( $hook );
		$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `status_method`" );

		$break = static function ( $sql ) use ( $table ) {
			return 0 === strpos( $sql, "ALTER TABLE `{$table}`" ) ? 'ALTER TABLE aips_missing_table ADD KEY x (y)' : $sql;
		};
		add_filter( 'query', $break );
		$this->assertFalse( ( new AIPS_DB_Migrations() )->migrate_performance_audit_indexes() );
		$this->assertNotFalse( wp_next_scheduled( $hook ) );
		$this->assertNotFalse( has_action( $hook ), 'The retry event needs a listener.' );

		update_option( AIPS_DB_Migrations::HISTORY_INDEX_ATTEMPTS_OPTION, AIPS_DB_Migrations::HISTORY_INDEX_MAX_ATTEMPTS - 1 );
		wp_clear_scheduled_hook( $hook );
		( new AIPS_DB_Migrations() )->migrate_performance_audit_indexes();
		$this->assertFalse( wp_next_scheduled( $hook ), 'The last attempt schedules no further retry.' );
		remove_filter( 'query', $break );

		$this->assertTrue( ( new AIPS_DB_Migrations() )->migrate_performance_audit_indexes() );
		$this->assertFalse( get_option( AIPS_DB_Migrations::HISTORY_INDEX_ATTEMPTS_OPTION ) );
		$this->assertContains( 'status_method', $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 ) );
	}

	public function test_replacing_data_forces_a_new_critical_table_check() {
		update_option( AIPS_DB_Migrations::TABLES_VERIFIED_OPTION, AIPS_VERSION . '|' . time(), true );
		AIPS_DB_Manager::notify_data_replaced();
		$this->assertFalse( get_option( AIPS_DB_Migrations::TABLES_VERIFIED_OPTION ) );
	}

	/**
	 * While the 3.12.2 upgrade keeps failing, history and jobs are saved without
	 * the new columns, and the upgrade is retried until it works.
	 */
	public function test_failed_job_link_migration_retries_and_does_not_block_history_or_jobs() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$history    = $wpdb->prefix . 'aips_history';
		$jobs       = $wpdb->prefix . 'aips_jobs';
		$migrate    = new ReflectionMethod( AIPS_DB_Migrations::class, 'migrate_to_3_12_2' );
		$migrate->setAccessible( true );
		$fail_alter = static function ( $query ) {
			return preg_match( '/^ALTER TABLE .*(job_id|origin_json|slice_until)/s', $query ) ? 'INVALID job link fixture' : $query;
		};
		$repository = new AIPS_History_Repository();
		$old_id     = $repository->create( array( 'creation_method' => 'manual' ) );
		$row_ids    = array( $old_id );
		$job_ids    = array();
		$previous   = $wpdb->suppress_errors( true );

		try {
			$wpdb->query( "ALTER TABLE {$history} DROP COLUMN job_id" );
			$wpdb->query( "ALTER TABLE {$jobs} DROP COLUMN origin_json, DROP COLUMN slice_until" );
			AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.12.1' );
			add_filter( 'query', $fail_alter );

			$logger     = new class() extends AIPS_Logger {
				public $messages = array();

				public function log( $message, $level = 'info', $context = array() ) {
					$this->messages[] = $message;
				}
			};
			$migrations = new AIPS_DB_Migrations();
			$property   = new ReflectionProperty( AIPS_DB_Migrations::class, 'logger' );
			$property->setAccessible( true );
			$property->setValue( $migrations, $logger );
			$this->assertFalse( $migrate->invoke( $migrations ) );
			$this->assertCount( 1, $logger->messages );
			$this->assertStringContainsString( "could not add column {$history}.job_id: ", $logger->messages[0] );
			$this->assertStringContainsString( 'INVALID job link fixture', $logger->messages[0] );

			// A failed SHOW must not look like a missing table, column or index.
			foreach ( array( 'TABLES' => "find table {$history}", 'COLUMNS' => "look for column {$history}.job_id" ) as $show => $step ) {
				$fail_show = static function ( $query ) use ( $show ) {
					return 0 === strpos( $query, 'SHOW ' . $show ) ? 'INVALID show fixture' : $query;
				};
				add_filter( 'query', $fail_show );
				$logger->messages = array();
				$migrated         = $migrate->invoke( $migrations );
				remove_filter( 'query', $fail_show );
				$this->assertFalse( $migrated );
				$this->assertStringContainsString( "could not {$step}: ", implode( $logger->messages ) );
			}

			AIPS_DB_Migrations::check_and_run();
			$this->assertSame( '3.12.1', get_option( 'aips_db_version' ) );

			$job_id    = ( new AIPS_Job_Manager() )->dispatch( AIPS_Job_Registry::TYPE_BULK_POST_GENERATION, array(), array( 'origin' => array( 'source' => AIPS_Job_Origin::SOURCE_PLANNER ) ) );
			$job_ids[] = $job_id;
			$record_id = AIPS_Job_Scope::run( $job_id, static function () use ( $repository ) {
				return $repository->create( array( 'creation_method' => 'manual' ) );
			} );
			$row_ids[] = $record_id;
			$this->assertGreaterThan( 0, $record_id );
			$this->assertTrue( ( new AIPS_Job_Slice_Marker( new AIPS_Job_Repository(), $job_id, 60 ) )->take(), 'A slice runs without the column.' );
			$this->assertTrue( ( new AIPS_Job_Manager() )->pause( $job_id ) );
			$this->assertSame( array(), ( new AIPS_Job_Timeline_Service() )->get_timeline( $job_id )['items'] );
		} finally {
			remove_filter( 'query', $fail_alter );
			// Recover the schema even if an assertion above fails.
			AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.12.1' );
			$recovered = $migrate->invoke( new AIPS_DB_Migrations() );
			AIPS_DB_Migrations::check_and_run();
			$wpdb->suppress_errors( $previous );
			// ALTER TABLE commits, so these rows are not rolled back.
			foreach ( array_filter( $row_ids ) as $id ) {
				$wpdb->delete( $history, array( 'id' => $id ) );
			}
			foreach ( $job_ids as $id ) {
				$wpdb->delete( $jobs, array( 'job_id' => $id ) );
			}
			wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
		}

		$this->assertTrue( $recovered );
		$this->assertTrue( $migrate->invoke( new AIPS_DB_Migrations() ), 'The migration can run twice.' );
		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );
		$this->assertSame( 'job_id', $wpdb->get_var( "SHOW COLUMNS FROM {$history} LIKE 'job_id'" ) );
		$this->assertNotNull( $wpdb->get_row( "SHOW INDEX FROM {$history} WHERE Key_name = 'job_id'" ) );
		$this->assertSame( 'origin_json', $wpdb->get_var( "SHOW COLUMNS FROM {$jobs} LIKE 'origin_json'" ) );
		$this->assertSame( 'slice_until', $wpdb->get_var( "SHOW COLUMNS FROM {$jobs} LIKE 'slice_until'" ) );
	}

	public function test_job_link_migration_adds_a_missing_index_to_an_existing_column() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$history   = $wpdb->prefix . 'aips_history';
		$has_index = static function () use ( $wpdb, $history ) {
			return null !== $wpdb->get_row( "SHOW INDEX FROM {$history} WHERE Key_name = 'job_id'" );
		};
		$migrate   = new ReflectionMethod( AIPS_DB_Migrations::class, 'migrate_to_3_12_2' );
		$migrate->setAccessible( true );

		$wpdb->query( "ALTER TABLE {$history} DROP INDEX job_id" );
		$dropped  = ! $has_index();
		$migrated = $migrate->invoke( new AIPS_DB_Migrations() );

		$this->assertTrue( $dropped );
		$this->assertTrue( $migrated );
		$this->assertTrue( $has_index() );
		$this->assertSame( 'job_id', $wpdb->get_var( "SHOW COLUMNS FROM {$history} LIKE 'job_id'" ) );
	}

	/**
	 * Upgrading from 3.12.3 adds aips_templates.excerpt_prompt and leaves
	 * existing templates without one. The migration can run again.
	 */
	public function test_migrate_to_3_12_4_adds_template_excerpt_prompt() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();
		$table   = $wpdb->prefix . 'aips_templates';
		$migrate = new ReflectionMethod( AIPS_DB_Migrations::class, 'migrate_to_3_12_4' );
		$migrate->setAccessible( true );

		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN excerpt_prompt" );
		$wpdb->insert( $table, array( 'name' => 'Before upgrade', 'prompt_template' => 'Write.' ) );
		$id = (int) $wpdb->insert_id;
		$this->assertNotContains( 'excerpt_prompt', $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 ) );

		$this->assertTrue( $migrate->invoke( new AIPS_DB_Migrations() ) );
		$this->assertTrue( $migrate->invoke( new AIPS_DB_Migrations() ) );
		$this->assertContains( 'excerpt_prompt', $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 ) );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT excerpt_prompt FROM {$table} WHERE id = %d", $id ) ) );

		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN excerpt_prompt" );
		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.12.3' );
		AIPS_DB_Migrations::check_and_run();
		$this->assertContains( 'excerpt_prompt', $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 ) );
		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );
	}

	/**
	 * A failed column lookup must not be read as a missing column, which would
	 * run the ALTER and log its error instead of the real one.
	 */
	public function test_migrate_to_3_12_4_stops_when_the_column_lookup_fails() {
		global $wpdb;
		$migrate = new ReflectionMethod( AIPS_DB_Migrations::class, 'migrate_to_3_12_4' );
		$migrate->setAccessible( true );

		$altered = false;
		$break   = static function ( $sql ) use ( &$altered ) {
			if ( false !== strpos( $sql, 'ADD COLUMN excerpt_prompt' ) ) {
				$altered = true;
			}
			return false !== strpos( $sql, "LIKE 'excerpt" ) ? 'SHOW COLUMNS FROM aips_no_such_table' : $sql;
		};

		add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors( true );
		try {
			$result = $migrate->invoke( new AIPS_DB_Migrations() );
		} finally {
			$wpdb->suppress_errors( $suppressed );
			remove_filter( 'query', $break );
		}

		$this->assertFalse( $result );
		$this->assertFalse( $altered );
	}
}

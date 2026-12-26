<?php
/**
 * Tests for Database Schema
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_DB_Schema extends WP_UnitTestCase {
	
	public function setUp(): void {
		parent::setUp();

		if (!defined('ABSPATH') || !file_exists(ABSPATH . 'wp-admin/includes/upgrade.php')) {
			$this->markTestSkipped('DB schema tests require the full WordPress test library.');
		}
		
		// Install tables to ensure they exist
		AIPS_DB_Manager::install_tables();
	}
	
	/**
	 * Test that aips_schedule table has the composite index is_active_next_run.
	 */
	public function test_schedule_table_has_composite_index() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_schedule';
		
		// Get indexes for the table
		$indexes = $wpdb->get_results("SHOW INDEX FROM {$table_name}");
		
		$this->assertNotEmpty($indexes, 'Table should have indexes');
		
		// Look for the composite index
		$composite_index_found = false;
		$index_columns = array();
		
		foreach ($indexes as $index) {
			if ($index->Key_name === 'is_active_next_run') {
				$composite_index_found = true;
				$index_columns[$index->Seq_in_index] = $index->Column_name;
			}
		}
		
		$this->assertTrue($composite_index_found, 'Composite index is_active_next_run should exist');
		
		// Verify the index contains the correct columns in the correct order
		$this->assertArrayHasKey(1, $index_columns, 'First column should exist in index');
		$this->assertArrayHasKey(2, $index_columns, 'Second column should exist in index');
		$this->assertEquals('is_active', $index_columns[1], 'First column should be is_active');
		$this->assertEquals('next_run', $index_columns[2], 'Second column should be next_run');
	}
	
	/**
	 * Test that all expected indexes exist on aips_schedule table.
	 */
	public function test_schedule_table_has_all_indexes() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_schedule';
		
		// Get all indexes for the table
		$indexes = $wpdb->get_results("SHOW INDEX FROM {$table_name}");
		
		// Extract unique index names
		$index_names = array_unique(array_map(function($index) {
			return $index->Key_name;
		}, $indexes));
		
		// Expected indexes
		$expected_indexes = array(
			'PRIMARY',
			'template_id',
			'article_structure_id',
			'next_run',
			'is_active_next_run',
		);
		
		foreach ($expected_indexes as $expected_index) {
			$this->assertContains(
				$expected_index,
				$index_names,
				"Index '{$expected_index}' should exist on aips_schedule table"
			);
		}
	}
	
	/**
	 * Test that the aips_schedule table structure is correct.
	 */
	public function test_schedule_table_structure() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_schedule';
		
		// Check table exists
		$table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$table_name}'");
		$this->assertEquals($table_name, $table_exists, 'aips_schedule table should exist');
		
		// Get columns
		$columns = $wpdb->get_results("SHOW COLUMNS FROM {$table_name}");
		$column_names = array_map(function($col) {
			return $col->Field;
		}, $columns);
		
		// Expected columns
		$expected_columns = array(
			'id',
			'template_id',
			'article_structure_id',
			'rotation_pattern',
			'frequency',
			'topic',
			'next_run',
			'last_run',
			'last_success_run',
			'is_active',
			'created_at',
		);
		
		foreach ($expected_columns as $expected_column) {
			$this->assertContains(
				$expected_column,
				$column_names,
				"Column '{$expected_column}' should exist in aips_schedule table"
			);
		}
	}
	
	/**
	 * Test that the composite index improves query performance (conceptual).
	 * This test verifies the index can be used in queries.
	 */
	public function test_composite_index_query_usage() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_schedule';
		
		// Insert test data
		$wpdb->insert($table_name, array(
			'template_id' => 1,
			'frequency' => 'daily',
			'next_run' => current_time('mysql'),
			'is_active' => 1,
		));
		
		$wpdb->insert($table_name, array(
			'template_id' => 2,
			'frequency' => 'weekly',
			'next_run' => current_time('mysql'),
			'is_active' => 0,
		));
		
		// Query that should use the composite index
		$query = $wpdb->prepare(
			"SELECT * FROM {$table_name} WHERE is_active = %d AND next_run <= %s",
			1,
			current_time('mysql')
		);
		
		$results = $wpdb->get_results($query);
		
		// Verify we can query using the indexed columns
		$this->assertIsArray($results);
		$this->assertCount(1, $results);
		$this->assertEquals(1, $results[0]->is_active);
		
		// Clean up
		$wpdb->query("DELETE FROM {$table_name}");
	}
	
	/**
	 * Test dbDelta can update existing tables with new index.
	 */
	public function test_dbdelta_adds_new_index() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_schedule';
		
		// Re-run install_tables (this uses dbDelta)
		AIPS_DB_Manager::install_tables();
		
		// Verify the composite index still exists after dbDelta
		$indexes = $wpdb->get_results("SHOW INDEX FROM {$table_name} WHERE Key_name = 'is_active_next_run'");
		
		$this->assertNotEmpty($indexes, 'Composite index should exist after dbDelta');
		$this->assertCount(2, $indexes, 'Composite index should have 2 columns');
	}

	/**
	 * Test that aips_templates table has description column.
	 */
	public function test_templates_table_has_description_column() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_templates';
		
		// Get columns
		$columns = $wpdb->get_results("SHOW COLUMNS FROM {$table_name}");
		$column_names = array_map(function($col) {
			return $col->Field;
		}, $columns);
		
		// Verify description column exists
		$this->assertContains(
			'description',
			$column_names,
			"Column 'description' should exist in aips_templates table"
		);
		
		// Get specific column details
		$description_column = null;
		foreach ($columns as $col) {
			if ($col->Field === 'description') {
				$description_column = $col;
				break;
			}
		}
		
		// Verify column properties
		$this->assertNotNull($description_column, 'Description column should be found');
		$this->assertEquals('YES', $description_column->Null, 'Description column should be nullable');
		$this->assertStringContainsString('text', strtolower($description_column->Type), 'Description column should be TEXT type');
	}

	/**
	 * Test that the canonical campaigns table exists.
	 */
	public function test_campaigns_table_exists() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_campaigns';

		$table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$table_name}'");
		$this->assertEquals($table_name, $table_exists, 'aips_campaigns table should exist');
	}

	/**
	 * Test that campaign ownership columns exist on core child tables and pivot table.
	 */
	public function test_campaign_id_columns_exist_on_core_tables() {
		global $wpdb;

		$tables_with_campaign = array(
			$wpdb->prefix . 'aips_schedule',
			$wpdb->prefix . 'aips_history',
		);

		foreach ($tables_with_campaign as $table_name) {
			$columns = $wpdb->get_results("SHOW COLUMNS FROM {$table_name}");
			$column_names = array_map(function($col) {
				return $col->Field;
			}, $columns);

			$this->assertContains('campaign_id', $column_names, "Column 'campaign_id' should exist in {$table_name}");
		}

		// Templates table dropped campaign_id in 3.8.0 in favor of aips_campaign_templates pivot table.
		$templates_table = $wpdb->prefix . 'aips_templates';
		$template_columns = $wpdb->get_results("SHOW COLUMNS FROM {$templates_table}");
		$template_column_names = array_map(function($col) {
			return $col->Field;
		}, $template_columns);
		$this->assertNotContains('campaign_id', $template_column_names, "Column 'campaign_id' should have been dropped from {$templates_table} in 3.8.0");

		// Pivot table must exist and contain campaign_id and template_id.
		$pivot_table = $wpdb->prefix . 'aips_campaign_templates';
		$pivot_columns = $wpdb->get_results("SHOW COLUMNS FROM {$pivot_table}");
		$pivot_column_names = array_map(function($col) {
			return $col->Field;
		}, $pivot_columns);
		$this->assertContains('campaign_id', $pivot_column_names, "Column 'campaign_id' should exist in {$pivot_table}");
		$this->assertContains('template_id', $pivot_column_names, "Column 'template_id' should exist in {$pivot_table}");
	}

	/**
	 * Test that templates can be saved with description field.
	 */
	public function test_templates_can_save_description() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_templates';
		
		// Insert a template with description
		$result = $wpdb->insert($table_name, array(
			'name' => 'Test Template',
			'description' => 'This is a test template description',
			'prompt_template' => 'Write a blog post about testing',
			'post_status' => 'draft',
			'is_active' => 1,
		));
		
		$this->assertNotFalse($result, 'Template should be inserted successfully');
		
		// Retrieve the template
		$template = $wpdb->get_row($wpdb->prepare(
			"SELECT * FROM {$table_name} WHERE name = %s",
			'Test Template'
		));
		
		$this->assertNotNull($template, 'Template should be retrieved');
		$this->assertEquals('This is a test template description', $template->description, 'Description should match');
		
		// Clean up
		$wpdb->query($wpdb->prepare("DELETE FROM {$table_name} WHERE id = %d", $template->id));
	}

	/**
	 * Test that templates can be saved without description (NULL).
	 */
	public function test_templates_can_save_without_description() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_templates';
		
		// Insert a template without description
		$result = $wpdb->insert($table_name, array(
			'name' => 'Test Template No Description',
			'prompt_template' => 'Write a blog post about testing',
			'post_status' => 'draft',
			'is_active' => 1,
		));
		
		$this->assertNotFalse($result, 'Template should be inserted successfully without description');
		
		// Retrieve the template
		$template = $wpdb->get_row($wpdb->prepare(
			"SELECT * FROM {$table_name} WHERE name = %s",
			'Test Template No Description'
		));
		
		$this->assertNotNull($template, 'Template should be retrieved');
		$this->assertNull($template->description, 'Description should be NULL when not provided');
		
		// Clean up
		$wpdb->query($wpdb->prepare("DELETE FROM {$table_name} WHERE id = %d", $template->id));
	}

	/**
	 * Test that aips_schedule table has the new health & progress columns.
	 */
	public function test_schedule_table_has_health_and_progress_columns() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_schedule';

		$columns = $wpdb->get_results( "SHOW COLUMNS FROM {$table_name}" );
		$column_names = array_map( function ( $col ) {
			return $col->Field;
		}, $columns );

		$expected = array( 'schedule_type', 'circuit_state', 'run_state', 'batch_progress' );

		foreach ( $expected as $col ) {
			$this->assertContains( $col, $column_names, "Column '{$col}' should exist in aips_schedule table" );
		}
	}

	/**
	 * Test default values for new schedule columns.
	 */
	public function test_schedule_health_columns_default_values() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_schedule';

		// Need a template to satisfy the FK-like NOT NULL constraint.
		$wpdb->insert(
			$wpdb->prefix . 'aips_templates',
			array(
				'name'            => 'Schema Default Test Template',
				'prompt_template' => 'Write about defaults',
				'is_active'       => 1,
			)
		);
		$template_id = (int) $wpdb->insert_id;

		$wpdb->insert(
			$table_name,
			array(
				'template_id' => $template_id,
				'frequency'   => 'daily',
				'next_run'    => '2030-01-01 00:00:00',
				'is_active'   => 1,
			)
		);
		$schedule_id = (int) $wpdb->insert_id;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT schedule_type, circuit_state, run_state, batch_progress FROM {$table_name} WHERE id = %d",
			$schedule_id
		) );

		$this->assertNotNull( $row, 'Inserted schedule should be retrievable' );
		$this->assertEquals( 'post_generation', $row->schedule_type, 'schedule_type should default to post_generation' );
		$this->assertEquals( 'closed', $row->circuit_state, 'circuit_state should default to closed' );
		$this->assertNull( $row->run_state, 'run_state should default to NULL' );
		$this->assertNull( $row->batch_progress, 'batch_progress should default to NULL' );

		// Clean up
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table_name} WHERE id = %d", $schedule_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}aips_templates WHERE id = %d", $template_id ) );
	}

	/**
	 * Test that batch_progress and run_state can be stored and retrieved.
	 */
	public function test_schedule_batch_progress_and_run_state_persist() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_schedule';

		$wpdb->insert(
			$wpdb->prefix . 'aips_templates',
			array(
				'name'            => 'Batch Progress Test Template',
				'prompt_template' => 'Write about batch',
				'is_active'       => 1,
			)
		);
		$template_id = (int) $wpdb->insert_id;

		$wpdb->insert(
			$table_name,
			array(
				'template_id' => $template_id,
				'frequency'   => 'daily',
				'next_run'    => '2030-01-01 00:00:00',
				'is_active'   => 1,
			)
		);
		$schedule_id = (int) $wpdb->insert_id;

		$progress  = wp_json_encode( array( 'completed' => 3, 'total' => 10, 'last_index' => 2, 'post_ids' => array( 101, 102, 103 ) ) );
		$run_state = wp_json_encode( array(
			'status'        => 'partial',
			'error_code'    => 'ai_timeout',
			'error_message' => 'AI service timeout',
			'completed'     => 3,
			'total'         => 10,
			'timestamp'     => '2030-01-01T00:00:00+00:00',
		) );

		$wpdb->update(
			$table_name,
			array(
				'batch_progress' => $progress,
				'run_state'      => $run_state,
			),
			array( 'id' => $schedule_id )
		);

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT batch_progress, run_state FROM {$table_name} WHERE id = %d",
			$schedule_id
		) );

		$this->assertNotNull( $row );

		$decoded_progress = json_decode( $row->batch_progress, true );
		$this->assertIsArray( $decoded_progress, 'batch_progress should be valid JSON' );
		$this->assertEquals( 3, $decoded_progress['completed'] );
		$this->assertEquals( 10, $decoded_progress['total'] );
		$this->assertEquals( 2, $decoded_progress['last_index'] );
		$this->assertArrayHasKey( 'post_ids', $decoded_progress, 'batch_progress should contain post_ids' );
		$this->assertEquals( array( 101, 102, 103 ), $decoded_progress['post_ids'], 'batch_progress.post_ids should round-trip correctly' );

		$decoded_state = json_decode( $row->run_state, true );
		$this->assertIsArray( $decoded_state, 'run_state should be valid JSON' );
		$this->assertEquals( 'partial', $decoded_state['status'], 'run_state.status should be stored' );
		$this->assertEquals( 'ai_timeout', $decoded_state['error_code'], 'run_state.error_code should be stored' );
		$this->assertEquals( 'AI service timeout', $decoded_state['error_message'], 'run_state.error_message should be stored' );
		$this->assertEquals( 3, $decoded_state['completed'], 'run_state.completed should be stored' );
		$this->assertEquals( 10, $decoded_state['total'], 'run_state.total should be stored' );

		// Clean up
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table_name} WHERE id = %d", $schedule_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}aips_templates WHERE id = %d", $template_id ) );
	}

	/**
	 * aips_jobs exists with the columns and indexes the unified job repository relies on.
	 */
	public function test_jobs_table_columns_and_indexes() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_jobs';

		$this->assertContains( 'aips_jobs', AIPS_DB_Manager::get_table_names() );
		// Legacy tables are intentionally retained in 3.8.0 until a follow-up drop migration.
		$this->assertContains( 'aips_background_processes', AIPS_DB_Manager::get_table_names() );
		$this->assertContains( 'aips_bulk_batch_jobs', AIPS_DB_Manager::get_table_names() );

		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table_name}" );
		foreach ( array( 'job_id', 'job_type', 'group_name', 'status', 'total', 'processed', 'failed', 'cursor_id', 'payload_json', 'result_json', 'origin_json', 'error_message', 'attempts', 'max_retries', 'next_run_at', 'last_tick_at', 'slice_until', 'started_at', 'finished_at', 'created_at', 'updated_at' ) as $column ) {
			$this->assertContains( $column, $columns, "Column {$column} should exist" );
		}

		$index_names = array_unique( wp_list_pluck( $wpdb->get_results( "SHOW INDEX FROM {$table_name}" ), 'Key_name' ) );
		foreach ( array( 'PRIMARY', 'type_status', 'group_status', 'status_next_run', 'updated_at' ) as $index ) {
			$this->assertContains( $index, $index_names, "Index {$index} should exist" );
		}
	}

	/**
	 * Test that aips_link_index exists with the columns and indexes the Link Index repository relies on.
	 */
	public function test_link_index_table_columns_and_indexes() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_link_index';

		$this->assertContains( 'aips_link_index', AIPS_DB_Manager::get_table_names() );

		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table_name}" );
		foreach ( array( 'source_post_id', 'target_post_id', 'target_url', 'url_hash', 'anchor_text', 'link_type', 'rel', 'is_nofollow', 'inserted_by_aips', 'position', 'created_at' ) as $column ) {
			$this->assertContains( $column, $columns, "Column {$column} should exist" );
		}

		$index_names = array_unique( wp_list_pluck( $wpdb->get_results( "SHOW INDEX FROM {$table_name}" ), 'Key_name' ) );
		foreach ( array( 'source_post_id', 'target_link', 'url_hash', 'link_summary' ) as $index ) {
			$this->assertContains( $index, $index_names, "Index {$index} should exist" );
		}
	}

	/**
	 * Test that aips_authors table contains post_generation_lock column and index.
	 */
	public function test_authors_table_has_post_generation_lock() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_authors';

		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table_name}" );
		$this->assertContains( 'post_generation_lock', $columns, 'Column post_generation_lock should exist on aips_authors' );

		$index_names = array_unique( wp_list_pluck( $wpdb->get_results( "SHOW INDEX FROM {$table_name}" ), 'Key_name' ) );
		$this->assertContains( 'post_generation_lock', $index_names, 'Index post_generation_lock should exist on aips_authors' );
	}

	/**
	 * Test that aips_author_topics table contains claimed_at column and index.
	 */
	public function test_author_topics_table_has_claimed_at() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_author_topics';

		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table_name}" );
		$this->assertContains( 'claimed_at', $columns, 'Column claimed_at should exist on aips_author_topics' );

		$index_names = array_unique( wp_list_pluck( $wpdb->get_results( "SHOW INDEX FROM {$table_name}" ), 'Key_name' ) );
		$this->assertContains( 'claimed_at', $index_names, 'Index claimed_at should exist on aips_author_topics' );
	}

	/**
	 * Test that aips_author_topics table contains attempt tracking columns and composite index.
	 */
	public function test_author_topics_table_has_attempt_tracking_columns_and_index() {
		global $wpdb;
		AIPS_DB_Manager::install_tables();

		$table_name = $wpdb->prefix . 'aips_author_topics';

		$columns      = $wpdb->get_results( "SHOW COLUMNS FROM `{$table_name}`" );
		$column_names = array_map( function( $col ) {
			return $col->Field;
		}, $columns );

		$this->assertContains( 'attempts', $column_names, 'Column attempts should exist on aips_author_topics' );
		$this->assertContains( 'last_error', $column_names, 'Column last_error should exist on aips_author_topics' );

		$attempts_col   = null;
		$last_error_col = null;
		foreach ( $columns as $col ) {
			if ( 'attempts' === $col->Field ) {
				$attempts_col = $col;
			} elseif ( 'last_error' === $col->Field ) {
				$last_error_col = $col;
			}
		}

		$this->assertNotNull( $attempts_col );
		$this->assertSame( 'NO', $attempts_col->Null, 'attempts column should be NOT NULL' );
		$this->assertSame( '0', (string) $attempts_col->Default, 'attempts column should default to 0' );

		$this->assertNotNull( $last_error_col );
		$this->assertSame( 'YES', $last_error_col->Null, 'last_error column should be nullable' );
		$this->assertStringContainsString( 'text', strtolower( $last_error_col->Type ), 'last_error column should be TEXT type' );

		$indexes       = $wpdb->get_results( "SHOW INDEX FROM `{$table_name}`" );
		$index_columns = array();
		foreach ( $indexes as $index ) {
			if ( 'status_attempts_id' === $index->Key_name ) {
				$index_columns[ (int) $index->Seq_in_index ] = $index->Column_name;
			}
		}

		$this->assertNotEmpty( $index_columns, 'Composite index status_attempts_id should exist on aips_author_topics' );
		$this->assertSame(
			array(
				1 => 'status',
				2 => 'attempts',
				3 => 'id',
			),
			$index_columns,
			'status_attempts_id index should cover (status, attempts, id) in order'
		);
	}

	/**
	 * migrate_to_3_8_0() must still migrate wp_aips_background_processes when
	 * wp_aips_bulk_batch_jobs is absent, assign canonical group names, and remain
	 * idempotent across retries ([H-01]).
	 */
	public function test_migrate_to_3_8_0_migrates_background_processes_without_bulk_table_and_is_idempotent() {
		global $wpdb;

		$bulk_table = $wpdb->prefix . 'aips_bulk_batch_jobs';
		$bg_table   = $wpdb->prefix . 'aips_background_processes';
		$jobs_table = $wpdb->prefix . 'aips_jobs';

		$wpdb->query( "DELETE FROM `{$jobs_table}`" );
		$wpdb->query( "DELETE FROM `{$bg_table}`" );
		$wpdb->query( "DROP TABLE IF EXISTS `{$bulk_table}`" );

		try {
			$wpdb->insert(
				$bg_table,
				array(
					'process_key'  => 'author_topic_embeddings',
					'status'       => 'running',
					'total'        => 12,
					'processed'    => 4,
					'failed'       => 1,
					'cursor_id'    => 40,
					'options_json' => wp_json_encode( array( 'author_id' => 7 ) ),
					'started_at'   => time() - 60,
					'updated_at'   => time() - 10,
				)
			);

			$migrations = new AIPS_DB_Migrations();
			$method     = new ReflectionMethod( AIPS_DB_Migrations::class, 'migrate_to_3_8_0' );
			$method->setAccessible( true );

			$this->assertTrue( $method->invoke( $migrations ), 'migrate_to_3_8_0 should succeed when bulk table is absent' );

			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM `{$jobs_table}` WHERE job_type = %s", 'author_topic_embeddings' )
			);
			$this->assertCount( 1, $rows, 'Background process row should be migrated even without wp_aips_bulk_batch_jobs' );
			$this->assertSame( AIPS_Job_Registry::GROUP_EMBEDDINGS, $rows[0]->group_name );
			$this->assertSame( 'pending', $rows[0]->status );
			$this->assertSame( 12, (int) $rows[0]->total );
			$this->assertSame( 4, (int) $rows[0]->processed );
			$this->assertSame( 40, (int) $rows[0]->cursor_id );

			// Second invocation (simulating retry) must not insert duplicate open jobs.
			$this->assertTrue( $method->invoke( $migrations ) );
			$rows_after_retry = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM `{$jobs_table}` WHERE job_type = %s", 'author_topic_embeddings' )
			);
			$this->assertCount( 1, $rows_after_retry, 'Re-running migrate_to_3_8_0 must not duplicate open background jobs' );
		} finally {
			$wpdb->query( "DELETE FROM `{$jobs_table}`" );
			$wpdb->query( "DELETE FROM `{$bg_table}`" );
			wp_unschedule_hook( AIPS_Job_Registry::DEFAULT_TICK_HOOK );
			AIPS_DB_Manager::install_tables();
		}
	}

	public function test_missed_runs_table_and_datetime_column_map() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'aips_schedule_missed_runs';

		$this->assertContains( 'aips_schedule_missed_runs', AIPS_DB_Manager::get_table_names() );
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$table_name}`" );
		foreach ( array( 'id', 'schedule_id', 'slot_time', 'reason', 'remaining_quantity', 'status', 'attempts', 'next_attempt_at', 'claimed_at', 'post_ids', 'created_at' ) as $col ) {
			$this->assertContains( $col, $columns );
		}

		$map = AIPS_DB_Manager::get_datetime_column_map();
		$this->assertArrayHasKey( 'aips_schedule_missed_runs', $map );
		$mapped_cols = array_column( $map['aips_schedule_missed_runs'], 0 );
		$this->assertSame( array( 'slot_time', 'next_attempt_at', 'claimed_at', 'created_at' ), $mapped_cols );
		$this->assertNotContains( 'updated_at', $mapped_cols );
	}
}

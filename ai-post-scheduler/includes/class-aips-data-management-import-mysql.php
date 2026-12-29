<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * MySQL dump import implementation
 * 
 * SECURITY CONSIDERATIONS:
 * This class executes raw SQL from uploaded files, which inherently carries security risks.
 * The design accepts these risks for the following reasons:
 * 
 * 1. RESTRICTED ACCESS: Only users with 'manage_options' capability (typically administrators) can access this
 * 2. INTENDED USE: This is specifically for restoring plugin backups, similar to phpMyAdmin or other DB tools
 * 3. VALIDATION LAYERS:
 *    - File extension validation (.sql only)
 *    - File size limit (50MB max)
 *    - Export header validation (must be AI Post Scheduler export)
 *    - Table name validation (must reference plugin tables)
 *    - User confirmation dialog with warnings
 * 4. ACCEPTABLE TRADE-OFF: The convenience of backup/restore for administrators outweighs the risk
 *    given the access restrictions
 * 
 * For higher security environments, consider:
 * - Using JSON import/export instead (uses parameterized queries)
 * - Implementing a custom SQL parser for stricter validation
 * - Creating database backups through hosting control panel instead
 */
class AIPS_Data_Management_Import_MySQL extends AIPS_Data_Management_Import {
	
	/**
	 * Get the import format name
	 * 
	 * @return string
	 */
	public function get_format_name() {
		return 'MySQL Dump';
	}
	
	/**
	 * Get the file extension for this format
	 * 
	 * @return string
	 */
	public function get_file_extension() {
		return 'sql';
	}
	
	/**
	 * Validate the uploaded file
	 * 
	 * @param array $file The uploaded file data from $_FILES
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function validate_file($file) {
		// Check for upload errors
		if ($file['error'] !== UPLOAD_ERR_OK) {
			return new WP_Error('upload_error', __('File upload failed.', 'ai-post-scheduler'));
		}
		
		// Check file extension
		if (!$this->check_file_extension($file['name'])) {
			return new WP_Error('invalid_extension', __('Invalid file extension. Expected .sql file.', 'ai-post-scheduler'));
		}
		
		// Check file size (limit to 50MB)
		$max_size = 50 * 1024 * 1024; // 50MB
		if ($file['size'] > $max_size) {
			return new WP_Error('file_too_large', __('File is too large. Maximum size is 50MB.', 'ai-post-scheduler'));
		}
		
		// Check if file is readable
		if (!is_readable($file['tmp_name'])) {
			return new WP_Error('file_not_readable', __('Cannot read uploaded file.', 'ai-post-scheduler'));
		}
		
		return true;
	}
	
	/**
	 * Import the data from SQL file
	 * 
	 * SECURITY NOTE: This method executes raw SQL from uploaded files. This is intended
	 * for restoring backups and is only available to users with 'manage_options' capability.
	 * The risk is acceptable given:
	 * 1. Only administrators can access this
	 * 2. User is warned about irreversibility
	 * 3. This is a standard backup/restore operation
	 * 
	 * @param string $file_path Path to the uploaded file
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function import($file_path) {
		global $wpdb;
		
		// Read the SQL file
		$sql_content = file_get_contents($file_path);
		
		if ($sql_content === false) {
			return new WP_Error('read_error', __('Could not read the SQL file.', 'ai-post-scheduler'));
		}
		
		// Validate that the SQL file appears to be from this plugin
		if (strpos($sql_content, 'AI Post Scheduler Data Export') === false) {
			return new WP_Error(
				'invalid_file',
				__('This does not appear to be a valid AI Post Scheduler export file.', 'ai-post-scheduler')
			);
		}
		
		// Split the SQL file into individual queries
		$queries = $this->split_sql_file($sql_content);
		
		if (empty($queries)) {
			return new WP_Error('no_queries', __('No valid SQL queries found in file.', 'ai-post-scheduler'));
		}
		
		// Validate queries only affect plugin tables
		$plugin_tables = AIPS_DB_Manager::get_full_table_names();
		$plugin_table_names = array_values($plugin_tables);
		
		foreach ($queries as $query) {
			$query = trim($query);
			$query_upper = strtoupper($query);
			
			// Skip if query is empty
			if (empty($query_upper)) {
				continue;
			}
			
			// Whitelist allowed commands
			$allowed_commands = array('INSERT', 'DROP', 'CREATE', 'SET', 'LOCK', 'UNLOCK', 'TRUNCATE');
			$is_allowed = false;
			foreach ($allowed_commands as $cmd) {
				if (strpos($query_upper, $cmd) === 0) {
					$is_allowed = true;
					break;
				}
			}
			
			if (!$is_allowed) {
				return new WP_Error(
					'invalid_query',
					__('SQL file contains disallowed query type.', 'ai-post-scheduler')
				);
			}

			// For commands that target tables (not SET/UNLOCK), verify table name
			if (strpos($query_upper, 'SET') !== 0 && strpos($query_upper, 'UNLOCK') !== 0) {
				// Escape table names for regex (used for INSERT/DROP/CREATE)
				$escaped_table_names = array_map(function( $t ) { return preg_quote( $t, '/' ); }, $plugin_table_names);
				$table_pattern = implode( '|', $escaped_table_names );

				// Special handling for LOCK TABLES, which can specify multiple tables with different lock types.
				if (strpos( $query_upper, 'LOCK' ) === 0) {
					// Extract the part after "LOCK TABLES"
					$tables_part = preg_replace( '/^LOCK\s+TABLES\s+/i', '', $query );

					if ( $tables_part === $query ) {
						// Pattern did not match as expected
						return new WP_Error(
							'invalid_table',
							__( 'SQL file contains queries for non-plugin tables or invalid format.', 'ai-post-scheduler' )
						);
					}

					// Split on commas to handle multiple table locks: table1 WRITE, table2 READ, ...
					$table_specs = explode( ',', $tables_part );

					foreach ( $table_specs as $spec ) {
						$spec = trim( $spec );

						if ( $spec === '' ) {
							return new WP_Error(
								'invalid_table',
								__( 'SQL file contains queries for non-plugin tables or invalid format.', 'ai-post-scheduler' )
							);
						}

						// Extract the table name at the beginning of the spec (with optional backticks or quotes).
						if ( ! preg_match( '/^\s*[`\'"]?([A-Za-z0-9_]+)[`\'"]?/i', $spec, $matches ) ) {
							return new WP_Error(
								'invalid_table',
								__( 'SQL file contains queries for non-plugin tables or invalid format.', 'ai-post-scheduler' )
							);
						}

						$table_name = $matches[1];

						// Ensure the table is one of the plugin tables.
						if ( ! in_array( $table_name, $plugin_table_names, true ) ) {
							return new WP_Error(
								'invalid_table',
								__( 'SQL file contains queries for non-plugin tables or invalid format.', 'ai-post-scheduler' )
							);
						}
					}
				} else {
					// Strict validation: Ensure the command TARGETS a plugin table
					// Matches: INSERT INTO `table`, DROP TABLE `table`, CREATE TABLE `table`
					// Allows optional quotes and IF EXISTS
					$regex = '/^(?:INSERT(?:\s+INTO)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|CREATE\s+TABLE)\s+[`\'"]?(' . $table_pattern . ')[`\'"]?/i';

					if ( ! preg_match( $regex, $query ) ) {
						return new WP_Error(
							'invalid_table',
							__( 'SQL file contains queries for non-plugin tables or invalid format.', 'ai-post-scheduler' )
						);
					}
				}
			}

			// Validate UNLOCK TABLES format explicitly
			if (strpos( $query_upper, 'UNLOCK' ) === 0) {
				if ( ! preg_match( '/^UNLOCK\s+TABLES\s*$/i', $query_upper ) ) {
					return new WP_Error(
						'invalid_table',
						__( 'SQL file contains queries for non-plugin tables or invalid format.', 'ai-post-scheduler' )
					);
				}
			}
		}
		
		// Execute each query
		$wpdb->query('SET FOREIGN_KEY_CHECKS = 0');
		
		$success_count = 0;
		$error_count = 0;
		$last_error = '';
		
		foreach ($queries as $query) {
			$query = trim($query);
			
			// Skip empty queries
			if (empty($query)) {
				continue;
			}
			
			// Execute the query
			$result = $wpdb->query($query);
			
			if ($result === false) {
				$error_count++;
				$last_error = $wpdb->last_error;
			} else {
				$success_count++;
			}
		}
		
		$wpdb->query('SET FOREIGN_KEY_CHECKS = 1');

		// The dump drops and recreates tables, possibly from an older schema.
		AIPS_DB_Migrations::sync_history_context_state();
		$imported = array();
		foreach ($queries as $query) {
			if (preg_match('/^(?:INSERT(?:\s+INTO)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|CREATE\s+TABLE)\s+[`\'"]?([A-Za-z0-9_]+)/i', trim($query), $matches)) {
				$imported[] = (string) array_search($matches[1], $plugin_tables, true);
			}
		}
		$upgraded = $this->upgrade_imported_data($imported);
		AIPS_DB_Manager::notify_data_replaced();
		
		if ($error_count > 0) {
			return new WP_Error(
				'import_errors',
				sprintf(
					__('Import completed with %d successful queries and %d errors. Last error: %s', 'ai-post-scheduler'),
					$success_count,
					$error_count,
					$last_error
				)
			);
		}
		
		return $upgraded;
	}
	
	/**
	 * Split SQL file into individual queries
	 * 
	 * @param string $sql_content
	 * @return array
	 */
	private function split_sql_file($sql_content) {
		// Remove comments
		$sql_content = preg_replace('/--[^\n]*\n/', "\n", $sql_content);
		$sql_content = preg_replace('/\/\*.*?\*\//s', '', $sql_content);
		
		// Split by semicolon
		$queries = explode(';', $sql_content);
		
		// Filter out empty queries
		$queries = array_filter($queries, function($query) {
			return !empty(trim($query));
		});
		
		return $queries;
	}
}

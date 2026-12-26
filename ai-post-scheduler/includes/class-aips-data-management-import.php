<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Base class for data import functionality
 */
abstract class AIPS_Data_Management_Import {
	
	/**
	 * Get the import format name
	 * 
	 * @return string
	 */
	abstract public function get_format_name();
	
	/**
	 * Get the file extension for this format
	 * 
	 * @return string
	 */
	abstract public function get_file_extension();
	
	/**
	 * Validate the uploaded file
	 * 
	 * @param array $file The uploaded file data from $_FILES
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	abstract public function validate_file($file);
	
	/**
	 * Import the data from file
	 * 
	 * @param string $file_path Path to the uploaded file
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	abstract public function import($file_path);
	
	/**
	 * Bring imported tables up to the current schema and prompt syntax.
	 *
	 * A backup from an older version can remove new columns and restore old
	 * title variables, and the version check would not run the upgrade again.
	 *
	 * @param string[] $keys Imported plugin table keys.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	protected function upgrade_imported_data(array $keys) {
		if (!array_intersect(array('aips_templates', 'aips_voices', 'aips_schedule', 'aips_subject_runs'), $keys)) {
			return true;
		}
		$installed = AIPS_DB_Manager::install_tables(false);
		if (is_wp_error($installed)) {
			return $installed;
		}
		if (!AIPS_Subject_Repository::migrate_imported_prompts($keys)) {
			return new WP_Error('import_upgrade_failed', __('The data was imported, but its title prompts could not be upgraded.', 'ai-post-scheduler'));
		}
		return true;
	}

	/**
	 * Get all plugin table names
	 * 
	 * @return array
	 */
	protected function get_tables() {
		return AIPS_DB_Manager::get_full_table_names();
	}
	
	/**
	 * Check if file extension is valid
	 * 
	 * @param string $filename
	 * @return bool
	 */
	protected function check_file_extension($filename) {
		$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
		return $extension === $this->get_file_extension();
	}
}

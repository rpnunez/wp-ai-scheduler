<?php
/**
 * PHPUnit bootstrap for the canonical full WordPress test suite.
 *
 * @package AI_Post_Scheduler
 */

if (PHP_SESSION_NONE === session_status()) {
	session_start();
}

if (!defined('WP_TESTS_DIR')) {
	define('WP_TESTS_DIR', getenv('WP_TESTS_DIR') ? getenv('WP_TESTS_DIR') : '/tmp/wordpress-tests-lib');
}

if (!defined('WP_CORE_DIR')) {
	define('WP_CORE_DIR', getenv('WP_CORE_DIR') ? getenv('WP_CORE_DIR') : '/tmp/wordpress');
}

if (!file_exists(WP_TESTS_DIR . '/includes/functions.php')) {
	fwrite(STDERR, "WordPress test library not found at " . WP_TESTS_DIR . "\n");
	fwrite(STDERR, "Set WP_TESTS_DIR and WP_CORE_DIR or run bash scripts/run-wp-tests-docker.sh.\n");
	exit(1);
}

require_once dirname(__DIR__) . '/vendor/autoload.php';

if (file_exists(dirname(__DIR__) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php')) {
	require_once dirname(__DIR__) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
}

require_once WP_TESTS_DIR . '/includes/functions.php';

function _aips_full_wp_ajax_die_handler($message = '') {
	$buffer = ob_get_contents();

	if (false !== $buffer && '' !== $buffer) {
		throw new WPAjaxDieContinueException(is_scalar($message) ? (string) $message : '');
	}

	if (is_scalar($message)) {
		throw new WPAjaxDieStopException((string) $message);
	}

	throw new WPAjaxDieStopException('0');
}

function _aips_use_full_wp_ajax_die_handler() {
	return '_aips_full_wp_ajax_die_handler';
}

function _manually_load_plugin() {
	if (!defined('ABSPATH')) {
		define('ABSPATH', rtrim(WP_CORE_DIR, '/\\') . '/');
	}

	require dirname(__DIR__) . '/ai-post-scheduler.php';
}

/**
 * Restore the schema version after a test that changed it.
 *
 * Schema changes commit the test transaction, so an old version survives the
 * rollback and blocks generation in every later test. Call this after
 * parent::tearDown(). The rollback does not touch the object cache, and
 * update_option() skips the write when the cached value already matches.
 */
function _aips_restore_db_version() {
	wp_cache_flush();
	AIPS_Config::get_instance()->set_option('aips_db_version', AIPS_VERSION);
}

/**
 * Record the highest row id of every plugin table.
 *
 * Schema changes (ALTER/CREATE/DROP) commit the open test transaction, so rows
 * a migration test writes before or during a migration survive the rollback.
 * Take this snapshot in setUp() and pass it to _aips_delete_rows_added_since()
 * after parent::tearDown() in tests that run migrations.
 *
 * @return array<string, int> Table name => highest id.
 */
function _aips_snapshot_plugin_row_ids() {
	global $wpdb;

	$snapshot = array();
	$like     = $wpdb->esc_like($wpdb->prefix . 'aips_') . '%';
	$tables   = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like));

	foreach ((array) $tables as $table) {
		$has_id = $wpdb->get_var("SHOW COLUMNS FROM `{$table}` LIKE 'id'");
		if ($has_id) {
			$snapshot[$table] = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM `{$table}`");
		}
	}

	return $snapshot;
}

/**
 * Delete plugin rows added after a snapshot from _aips_snapshot_plugin_row_ids().
 *
 * Call after parent::tearDown(), outside the rolled-back transaction.
 *
 * @param array<string, int> $snapshot Table name => highest id.
 * @return void
 */
function _aips_delete_rows_added_since(array $snapshot) {
	global $wpdb;

	$suppress = $wpdb->suppress_errors(true);
	foreach ($snapshot as $table => $max_id) {
		$wpdb->query($wpdb->prepare("DELETE FROM `{$table}` WHERE id > %d", $max_id));
	}
	$wpdb->suppress_errors($suppress);
	wp_cache_flush();
}

tests_add_filter('muplugins_loaded', '_manually_load_plugin');

require WP_TESTS_DIR . '/includes/bootstrap.php';

// Install once before WP_UnitTestCase converts CREATE TABLE to temporary tables.
// SHOW TABLES and migrations need to see the same schema as normal requests.
$schema_result = AIPS_DB_Manager::install_tables();
if (is_wp_error($schema_result)) {
	throw new RuntimeException($schema_result->get_error_message());
}

add_filter('wp_doing_ajax', '__return_true');
add_filter('wp_die_ajax_handler', '_aips_use_full_wp_ajax_die_handler', 0);

/**
 * Keep plugin SQL inside the test transaction.
 *
 * WP_UnitTestCase wraps each test in a transaction and rolls it back. MySQL
 * ends that transaction early in two ways the plugin uses:
 *
 * - TRUNCATE commits implicitly (clear_all() and reset helpers).
 * - START TRANSACTION / COMMIT / ROLLBACK in repositories (sources group sync,
 *   campaigns, DB prune) commit or discard everything the test wrote so far.
 *
 * Either way, rows written earlier in a test survived the rollback and leaked
 * into later tests (source counts, cron events, options). While tests run,
 * plain single-table TRUNCATE becomes DELETE, and the plugin's own
 * transaction statements become a savepoint inside the test transaction.
 * Statements that WP_UnitTestCase itself issues (found from the call stack)
 * pass through unchanged, and so does everything before the first test
 * transaction starts.
 *
 * @param string $query SQL query.
 * @return string
 */
function _aips_test_keep_queries_in_transaction($query) {
	static $depth = 0;

	$trimmed = trim($query);

	if (preg_match('/^TRUNCATE\s+(?:TABLE\s+)?(`?[A-Za-z0-9_$]+`?)\s*;?$/i', $trimmed, $matches)) {
		return 'DELETE FROM ' . $matches[1];
	}

	static $test_transactions = false;

	$statement = rtrim(strtoupper($trimmed), "; \t\n\r");
	if (!in_array($statement, array('START TRANSACTION', 'BEGIN', 'COMMIT', 'ROLLBACK'), true)) {
		return $query;
	}

	if (_aips_test_query_is_from_test_case()) {
		// WP_UnitTestCase's own start, commit or tear-down rollback. Its
		// start_transaction() also turns autocommit off for the connection, so
		// from then on a savepoint always has an open transaction to live in,
		// even after DDL has committed the test transaction implicitly.
		if ('START TRANSACTION' === $statement) {
			$test_transactions = true;
		}
		$depth = 0;
		return $query;
	}

	if (!$test_transactions) {
		// No test transaction yet (autocommit may still be on): run as written.
		return $query;
	}

	if ('START TRANSACTION' === $statement || 'BEGIN' === $statement) {
		$depth++;
		return 'SAVEPOINT aips_test_tx_' . $depth;
	}

	if ($depth > 0 && 'COMMIT' === $statement) {
		return 'RELEASE SAVEPOINT aips_test_tx_' . $depth--;
	}

	if ($depth > 0 && 'ROLLBACK' === $statement) {
		return 'ROLLBACK TO SAVEPOINT aips_test_tx_' . $depth--;
	}

	return $query;
}

/**
 * Whether the current query comes from WP_UnitTestCase itself.
 *
 * @return bool
 */
function _aips_test_query_is_from_test_case() {
	foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
		if (isset($frame['class']) && 'WP_UnitTestCase_Base' === $frame['class']) {
			return true;
		}
	}

	return false;
}
add_filter('query', '_aips_test_keep_queries_in_transaction');

// Code that ends the request after a download, export or redirect throws
// AIPS_Request_Terminated_Exception instead of calling exit, so the suite
// keeps running and those paths can be tested.
add_filter('aips_terminate_request', '__return_false');

<?php
/**
 * Tests for the query rewrites in tests/bootstrap.php that keep plugin SQL
 * inside WP_UnitTestCase's per-test transaction.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Test_Isolation extends WP_UnitTestCase {

	const OPTION = 'aips_test_isolation_probe';

	public function tearDown(): void {
		parent::tearDown();
		// The DDL test commits on purpose; remove what it left.
		delete_option(self::OPTION);
	}

	public function test_truncate_is_rewritten_to_delete() {
		$this->assertSame('DELETE FROM `wp_x`', _aips_test_keep_queries_in_transaction('TRUNCATE TABLE `wp_x`'));
		$this->assertSame('DELETE FROM wp_x', _aips_test_keep_queries_in_transaction('truncate wp_x;'));
		$this->assertSame('SELECT 1', _aips_test_keep_queries_in_transaction('SELECT 1'));
	}

	public function test_plugin_transaction_becomes_a_savepoint_and_rolls_back() {
		global $wpdb;

		$this->assertNotFalse($wpdb->query('START TRANSACTION'));
		add_option(self::OPTION, 'inside');
		$this->assertNotFalse($wpdb->query('ROLLBACK'));
		$this->assertSame('', $wpdb->last_error);

		// Read the table directly; the options cache still holds the value.
		$this->assertNull($wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", self::OPTION)));
	}

	public function test_plugin_transaction_still_works_after_ddl_commits_the_test_transaction() {
		global $wpdb;

		// ALTER commits the test transaction implicitly. autocommit stays off,
		// so the next statement opens a new transaction for the savepoint.
		$wpdb->query("ALTER TABLE {$wpdb->prefix}aips_sources COMMENT = ''");

		$this->assertNotFalse($wpdb->query('START TRANSACTION'));
		add_option(self::OPTION, 'after-ddl');
		$this->assertNotFalse($wpdb->query('COMMIT'));
		$this->assertSame('', $wpdb->last_error, 'RELEASE SAVEPOINT must find its savepoint');
		$this->assertSame('after-ddl', get_option(self::OPTION));
	}
}

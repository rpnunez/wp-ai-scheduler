<?php
/** Ownership and concurrency regression tests for execution locks. */
class Test_AIPS_Lock extends WP_UnitTestCase {

	public function tearDown(): void {
		AIPS_Lock::release( 'ownership_test' );
		delete_option( 'aips_lock_ownership_test' );
		delete_transient( 'aips_lock_ownership_test' );
		parent::tearDown();
	}

	public function test_acquisition_is_non_autoloaded_and_failed_nested_acquire_preserves_owner() {
		global $wpdb;
		$this->assertTrue( AIPS_Lock::acquire( 'ownership_test' ) );
		$this->assertContains( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'aips_lock_ownership_test' ) ), array( 'no', 'off' ) );
		$this->assertTrue( AIPS_Lock::is_locked( 'ownership_test' ) );
		$this->assertFalse( AIPS_Lock::acquire( 'ownership_test' ) );
		$this->assertTrue( AIPS_Lock::release( 'ownership_test' ) );
		$this->assertFalse( AIPS_Lock::is_locked( 'ownership_test' ) );
	}

	public function test_expired_lock_is_reclaimed() {
		add_option( 'aips_lock_ownership_test', array( 'token' => 'dead-worker', 'expires_at' => time() - 1 ), '', false );
		$this->assertFalse( AIPS_Lock::is_locked( 'ownership_test' ) );
		$this->assertTrue( AIPS_Lock::acquire( 'ownership_test' ) );
		$this->assertTrue( AIPS_Lock::release( 'ownership_test' ) );
	}

	public function test_active_other_worker_blocks_acquisition_and_release() {
		$lease = array( 'token' => 'other-worker', 'expires_at' => time() + 300 );
		add_option( 'aips_lock_ownership_test', $lease, '', false );
		$this->assertTrue( AIPS_Lock::is_locked( 'ownership_test' ) );
		$this->assertFalse( AIPS_Lock::acquire( 'ownership_test' ) );
		$this->assertFalse( AIPS_Lock::release( 'ownership_test' ) );
		$this->assertSame( $lease, get_option( 'aips_lock_ownership_test' ) );
	}

	public function test_acquisition_uses_database_despite_stale_option_caches() {
		$key = 'aips_lock_ownership_test';
		$repository = new AIPS_Lock_Repository();
		$lease = array( 'token' => 'other-worker', 'expires_at' => time() + 300 );
		$this->assertTrue( $repository->insert( $key, $lease ) );
		wp_cache_set( $key, false, 'options' );
		wp_cache_set( 'notoptions', array( $key => true ), 'options' );
		$this->assertFalse( AIPS_Lock::acquire( 'ownership_test' ) );
		$this->assertSame( $lease, $repository->get( $key ) );

		$this->assertTrue( $repository->delete_if_matches( $key, $lease ) );
		wp_cache_set( $key, $lease, 'options' );
		$this->assertTrue( AIPS_Lock::acquire( 'ownership_test' ) );
		$this->assertNotSame( $lease['token'], get_option( $key )['token'] );
		$this->assertTrue( AIPS_Lock::release( 'ownership_test' ) );
		$this->assertFalse( get_option( $key ) );
	}

	public function test_ownership_is_scoped_to_each_blog() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Requires a multisite test installation.' );
		}
		$blog_id = self::factory()->blog->create();
		$this->assertTrue( AIPS_Lock::acquire( 'ownership_test' ) );
		switch_to_blog( $blog_id );
		try {
			$this->assertFalse( AIPS_Lock::release( 'ownership_test' ) );
			$this->assertTrue( AIPS_Lock::acquire( 'ownership_test' ) );
			$this->assertTrue( AIPS_Lock::release( 'ownership_test' ) );
		} finally {
			AIPS_Lock::release( 'ownership_test' );
			restore_current_blog();
		}
		$this->assertTrue( AIPS_Lock::is_locked( 'ownership_test' ) );
		$this->assertTrue( AIPS_Lock::release( 'ownership_test' ) );
	}

	public function test_with_lock_returns_callback_value_and_skips_contended_callback() {
		$this->assertSame( 'done', AIPS_Lock::with_lock( 'ownership_test', function () { return 'done'; } ) );
		$this->assertFalse( get_option( 'aips_lock_ownership_test' ) );
		$this->assertTrue( AIPS_Lock::acquire( 'ownership_test' ) );
		$result = AIPS_Lock::with_lock( 'ownership_test', function () { $this->fail( 'Contended callback must not run.' ); } );
		$this->assertWPError( $result );
		$this->assertSame( 'resource_locked', $result->get_error_code() );
		$this->assertTrue( AIPS_Lock::release( 'ownership_test' ) );
	}

	public function test_old_owner_cannot_release_replacement_lock() {
		$this->assertTrue( AIPS_Lock::acquire( 'ownership_test' ) );
		// Simulate another worker replacing this owner's expired lease.
		$replacement = array( 'token' => 'new-worker', 'expires_at' => time() + 300 );
		update_option( 'aips_lock_ownership_test', $replacement, false );
		$this->assertFalse( AIPS_Lock::release( 'ownership_test' ) );
		$this->assertSame( $replacement, get_option( 'aips_lock_ownership_test' ) );
	}

	public function test_stale_observer_cannot_delete_replacement_or_overwrite_it() {
		$repository = new AIPS_Lock_Repository();
		$key = 'aips_lock_ownership_test';
		$stale = array( 'token' => 'stale', 'expires_at' => time() - 1 );
		$replacement = array( 'token' => 'replacement', 'expires_at' => time() + 300 );
		$this->assertTrue( $repository->insert( $key, $stale ) );
		$observed = $repository->get( $key );
		$this->assertTrue( $repository->delete_if_matches( $key, $stale ) );
		$this->assertTrue( $repository->insert( $key, $replacement ) );
		$this->assertFalse( $repository->delete_if_matches( $key, $observed ) );
		$this->assertFalse( $repository->insert( $key, $stale ) );
		$this->assertSame( $replacement, $repository->get( $key ) );
	}

	public function test_legacy_transient_blocks_acquisition_without_being_deleted() {
		set_transient( 'aips_lock_ownership_test', time(), 300 );
		$this->assertFalse( AIPS_Lock::acquire( 'ownership_test' ) );
		$this->assertFalse( AIPS_Lock::release( 'ownership_test' ) );
		$this->assertTrue( AIPS_Lock::is_locked( 'ownership_test' ) );
	}

	public function test_with_lock_releases_on_throwable_and_preserves_exception() {
		$error = new Error( 'callback failed' );
		try {
			AIPS_Lock::with_lock( 'ownership_test', function () use ( $error ) { throw $error; } );
			$this->fail( 'Expected the callback error.' );
		} catch ( Error $caught ) {
			$this->assertSame( $error, $caught );
		}
		$this->assertFalse( AIPS_Lock::is_locked( 'ownership_test' ) );
	}
}

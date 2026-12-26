<?php
/**
 * Offer-level expiry (issue #2480, 3.10.0): `expires_at` / `fallback_offer_id`
 * columns on aips_affiliate_links, the 3.10.0 migration, save validation,
 * timezone conversion, exclusion of expired offers from selection, and the
 * expiration cron's offer pass (fallback chains, no-fallback policy,
 * idempotency, batching).
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Offer_Expiry extends WP_UnitTestCase {

	/** Fixed "now" for cron tests (2027-01-15 08:00:00 UTC). */
	const NOW = 1800000000;

	/** An expiry well before NOW (and before the real current time). */
	const PAST = '2001-01-01 00:00:00';

	/** An expiry well after NOW (and after the real current time). */
	const FUTURE = '2099-01-01 00:00:00';

	/** @var AIPS_Affiliate_Links_Repository */
	private $repo;

	/** @var object Logger stub that records entries instead of writing files. */
	private $logger;

	/** @var array<string, int> Plugin row ids before the test. */
	private $row_id_snapshot = array();

	public function setUp(): void {
		parent::setUp();
		$this->row_id_snapshot = _aips_snapshot_plugin_row_ids();
		AIPS_DB_Manager::install_tables();

		// Admins keep unfiltered_html, so kses does not rewrite test content.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->repo   = new AIPS_Affiliate_Links_Repository();
		$this->logger = new class() {
			public $entries = array();
			public function log( $message, $level = 'info', $context = array() ) {
				$this->entries[] = array( $level, $message );
			}
		};

		delete_option( AIPS_Deal_Expiration_Service::OPTION_UNPUBLISH );
		AIPS_Config::get_instance()->flush_option_cache();

		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}aips_jobs WHERE job_type = %s", AIPS_Job_Registry::TYPE_OFFER_EXPIRATION ) );
	}

	public function tearDown(): void {
		remove_all_filters( 'aips_offer_expiration_batch_size' );
		delete_option( AIPS_Deal_Expiration_Service::OPTION_UNPUBLISH );
		AIPS_Config::get_instance()->flush_option_cache();
		$_POST    = array();
		$_REQUEST = array();
		parent::tearDown();
		// Migrations commit the test transaction; remove the rows they left.
		_aips_delete_rows_added_since($this->row_id_snapshot);
		_aips_restore_db_version();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function service() {
		return new AIPS_Deal_Expiration_Service( $this->repo, $this->logger );
	}

	/**
	 * Start an offer_expiration job through the hourly entry point and drive
	 * it through AIPS_Job_Manager until it stops.
	 *
	 * @param int $now       Run time (UTC).
	 * @param int $max_ticks Tick limit.
	 * @return array The run summary plus `status` (the job status, or the
	 *               run_scheduled() status when no job was started) and `job_id`.
	 */
	private function run_expiry( $now, $max_ticks = 50 ) {
		$started = $this->service()->run_scheduled( $now );
		if ( 'dispatched' !== $started['status'] ) {
			return $started;
		}

		$manager = AIPS_Container::get_instance()->get_job_manager();
		$jobs    = AIPS_Container::get_instance()->get_job_repository();
		for ( $i = 0; $i < $max_ticks; $i++ ) {
			$record = $jobs->find( $started['job_id'] );
			if ( ! $record || ! in_array( $record->get_status(), array( AIPS_Job_Record::STATUS_PENDING, AIPS_Job_Record::STATUS_RUNNING ), true ) ) {
				break;
			}
			$manager->handle_tick( $started['job_id'] );
		}

		$record = $jobs->find( $started['job_id'] );
		return array_merge(
			$record->get_result(),
			array(
				'status' => $record->get_status(),
				'job_id' => $started['job_id'],
			)
		);
	}

	private function links_service() {
		return new AIPS_Affiliate_Links_Service( $this->repo, $this->logger );
	}

	/**
	 * @param string      $url         Affiliate URL.
	 * @param string|null $expires_at  UTC 'Y-m-d H:i:s' or null.
	 * @param int|null    $fallback_id Fallback offer ID.
	 * @param array       $extra       Extra columns.
	 * @return int Offer ID.
	 */
	private function make_offer( $url, $expires_at = null, $fallback_id = null, array $extra = array() ) {
		return (int) $this->repo->insert( array_merge( array(
			'tag'               => 'tag-' . wp_generate_password( 6, false ),
			'label'             => 'Offer',
			'affiliate_url'     => $url,
			'enabled'           => true,
			'expires_at'        => $expires_at,
			'fallback_offer_id' => $fallback_id,
		), $extra ) );
	}

	private function make_post_with_offer( array $offer_ids, $content, $status = 'publish' ) {
		$post_id = self::factory()->post->create( array(
			'post_status'  => $status,
			'post_content' => wp_slash( $content ),
		) );
		update_post_meta( $post_id, '_aips_affiliate_injected', $offer_ids );
		return $post_id;
	}

	/**
	 * Run an affiliate links controller AJAX handler and return the decoded JSON.
	 *
	 * @param string $method Handler method.
	 * @param array  $post   Request fields (nonce is added).
	 * @return array
	 */
	private function call_ajax( $method, array $post ) {
		$_POST      = array_merge( array( 'nonce' => wp_create_nonce( 'aips_ajax_nonce' ) ), $post );
		$_REQUEST   = $_POST;
		$controller = new AIPS_Affiliate_Links_Controller();

		ob_start();
		try {
			$controller->$method();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected: wp_send_json() dies after printing.
		}
		$response = json_decode( ob_get_clean(), true );

		$_POST    = array();
		$_REQUEST = array();

		$this->assertIsArray( $response, "{$method} must print a JSON response" );
		return $response;
	}

	// -------------------------------------------------------------------------
	// Schema and migration
	// -------------------------------------------------------------------------

	public function test_schema_has_nullable_expiry_columns_and_index() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_affiliate_links';

		$expires = $wpdb->get_row( "SHOW COLUMNS FROM `{$table}` WHERE Field = 'expires_at'" );
		$this->assertNotNull( $expires );
		$this->assertStringStartsWith( 'datetime', strtolower( $expires->Type ) );
		$this->assertSame( 'YES', $expires->Null );

		$fallback = $wpdb->get_row( "SHOW COLUMNS FROM `{$table}` WHERE Field = 'fallback_offer_id'" );
		$this->assertNotNull( $fallback );
		$this->assertStringStartsWith( 'bigint', strtolower( $fallback->Type ) );
		$this->assertStringContainsString( 'unsigned', strtolower( $fallback->Type ) );
		$this->assertSame( 'YES', $fallback->Null );

		$this->assertContains( 'expires_at', $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 ) );
		$expected = AIPS_DB_Manager::get_expected_columns();
		$this->assertArrayHasKey( 'aips_affiliate_links', $expected );
		$this->assertContains( 'expires_at', $expected['aips_affiliate_links'] );
		$this->assertContains( 'fallback_offer_id', $expected['aips_affiliate_links'] );
		$this->assertContains( 'expiry_swept_sig', $expected['aips_affiliate_links'] );
	}

	public function test_plugin_version_is_bumped_for_the_schema_change() {
		$this->assertTrue( version_compare( AIPS_VERSION, '3.10.0', '>=' ) );
	}

	public function test_migrate_to_3_10_0_restores_schema_schedules_cron_and_is_idempotent() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_affiliate_links';

		// Simulate a 3.9.1 table: no expiry index or columns, cron never scheduled.
		$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX IF EXISTS expires_at" );
		$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN IF EXISTS expiry_swept_sig" );
		$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN IF EXISTS fallback_offer_id" );
		$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN IF EXISTS expires_at" );
		wp_clear_scheduled_hook( AIPS_Deal_Expiration_Service::CRON_HOOK );

		$columns_before = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
		$this->assertNotContains( 'expires_at', $columns_before );
		$this->assertNotContains( 'fallback_offer_id', $columns_before );

		// Pre-release builds kept the sweep's progress in options.
		update_option( 'aips_offer_expiration_cursor', 12, false );
		update_option( 'aips_offer_expiry_state', array( 1 => array( 'done' => true ) ), false );

		$method = new ReflectionMethod( AIPS_DB_Migrations::class, 'migrate_to_3_10_0' );
		$method->setAccessible( true );
		$migrations = new AIPS_DB_Migrations();

		$this->assertTrue( $method->invoke( $migrations ) );

		$columns_after = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
		$this->assertContains( 'expires_at', $columns_after );
		$this->assertContains( 'fallback_offer_id', $columns_after );
		$this->assertContains( 'expiry_swept_sig', $columns_after );
		$this->assertContains( 'expires_at', $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 ) );
		$this->assertFalse( get_option( 'aips_offer_expiration_cursor' ) );
		$this->assertFalse( get_option( 'aips_offer_expiry_state' ) );
		$this->assertNotFalse( wp_next_scheduled( AIPS_Deal_Expiration_Service::CRON_HOOK ) );

		// Second run is a no-op that still succeeds.
		$this->assertTrue( $method->invoke( $migrations ) );
		$this->assertSame( 1, count( array_keys( $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" ), 'expires_at', true ) ) );

		wp_clear_scheduled_hook( AIPS_Deal_Expiration_Service::CRON_HOOK );
	}

	public function test_check_and_run_from_3_9_1_stamps_current_version() {
		AIPS_Config::get_instance()->set_option( 'aips_db_version', '3.9.1' );
		AIPS_DB_Migrations::check_and_run();

		$this->assertSame( AIPS_VERSION, get_option( 'aips_db_version' ) );
		wp_clear_scheduled_hook( AIPS_Deal_Expiration_Service::CRON_HOOK );
	}

	// -------------------------------------------------------------------------
	// Repository persistence
	// -------------------------------------------------------------------------

	public function test_repository_writes_reads_and_clears_expiry_fields() {
		$fallback = $this->make_offer( 'https://fallback.example.com/' );
		$id       = $this->make_offer( 'https://a.example.com/', '2099-12-31 15:00:00', $fallback );

		$row = $this->repo->get_by_id( $id );
		$this->assertSame( '2099-12-31 15:00:00', $row->expires_at );
		$this->assertSame( $fallback, (int) $row->fallback_offer_id );

		// Fields omitted from an update are left alone.
		$this->repo->update( $id, array( 'label' => 'Renamed' ) );
		$row = $this->repo->get_by_id( $id );
		$this->assertSame( '2099-12-31 15:00:00', $row->expires_at );
		$this->assertSame( $fallback, (int) $row->fallback_offer_id );

		// An unparseable stored value is ignored rather than clearing the expiry.
		$this->repo->update( $id, array( 'expires_at' => 'not a date' ) );
		$this->assertSame( '2099-12-31 15:00:00', $this->repo->get_by_id( $id )->expires_at );

		// null / '' clear both columns.
		$this->repo->update( $id, array( 'expires_at' => '', 'fallback_offer_id' => null ) );
		$row = $this->repo->get_by_id( $id );
		$this->assertNull( $row->expires_at );
		$this->assertNull( $row->fallback_offer_id );

		// A new offer without the fields stores NULL.
		$plain = $this->repo->get_by_id( (int) $this->repo->insert( array( 'tag' => 'p', 'affiliate_url' => 'https://p.example.com/' ) ) );
		$this->assertNull( $plain->expires_at );
		$this->assertNull( $plain->fallback_offer_id );

		// The repository never stores an offer as its own fallback.
		$this->repo->update( $id, array( 'fallback_offer_id' => $id ) );
		$this->assertNull( $this->repo->get_by_id( $id )->fallback_offer_id );
	}

	// -------------------------------------------------------------------------
	// Input normalization (timezone conversion)
	// -------------------------------------------------------------------------

	public function test_normalize_expiry_input_converts_site_time_to_utc() {
		update_option( 'timezone_string', 'America/New_York' );

		// EST (UTC-5) in winter, EDT (UTC-4) in summer.
		$this->assertSame( '2026-12-31 15:00:00', AIPS_Affiliate_Links_Service::normalize_expiry_input( '2026-12-31 10:00' ) );
		$this->assertSame( '2026-07-01 14:00:00', AIPS_Affiliate_Links_Service::normalize_expiry_input( '2026-07-01 10:00' ) );
		$this->assertSame( '2026-12-31 15:00:30', AIPS_Affiliate_Links_Service::normalize_expiry_input( '2026-12-31 10:00:30' ) );
		$this->assertSame( '2026-12-31 15:00:00', AIPS_Affiliate_Links_Service::normalize_expiry_input( '2026-12-31T10:00' ) );
		// Date only: valid through the end of that day, site time.
		$this->assertSame( '2027-01-01 04:59:59', AIPS_Affiliate_Links_Service::normalize_expiry_input( '2026-12-31' ) );
		// Empty clears.
		$this->assertNull( AIPS_Affiliate_Links_Service::normalize_expiry_input( '' ) );
		$this->assertNull( AIPS_Affiliate_Links_Service::normalize_expiry_input( '   ' ) );
		$this->assertNull( AIPS_Affiliate_Links_Service::normalize_expiry_input( null ) );

		foreach ( array( '2026-02-30', '2026-02-30 10:00', '2026-12-31 25:00', '12/31/2026', 'tomorrow', '2026-12-31 10', '1700000000', '2026-12-31T10:00:00Z' ) as $invalid ) {
			$result = AIPS_Affiliate_Links_Service::normalize_expiry_input( $invalid );
			$this->assertWPError( $result, "'{$invalid}' must be rejected" );
			$this->assertSame( 'aips_invalid_expires_at', $result->get_error_code() );
		}
	}

	public function test_prepare_offer_for_response_adds_site_time_fields() {
		update_option( 'timezone_string', 'America/New_York' );

		$id    = $this->make_offer( 'https://a.example.com/', '2099-12-31 15:00:00' );
		$item  = AIPS_Affiliate_Links_Service::prepare_offer_for_response( $this->repo->get_by_id( $id ) );
		$plain = AIPS_Affiliate_Links_Service::prepare_offer_for_response( $this->repo->get_by_id( $this->make_offer( 'https://b.example.com/' ) ) );
		$past  = AIPS_Affiliate_Links_Service::prepare_offer_for_response( $this->repo->get_by_id( $this->make_offer( 'https://c.example.com/', self::PAST ) ) );

		$this->assertSame( '2099-12-31 15:00:00', $item->expires_at );
		$this->assertSame( '2099-12-31 10:00', $item->expires_at_site );
		$this->assertNotSame( '', $item->expires_at_display );
		$this->assertFalse( $item->is_expired );
		$this->assertSame( 0, $item->fallback_offer_id );

		$this->assertNull( $plain->expires_at );
		$this->assertSame( '', $plain->expires_at_site );
		$this->assertSame( '', $plain->expires_at_display );
		$this->assertFalse( $plain->is_expired );

		$this->assertTrue( $past->is_expired );
	}

	// -------------------------------------------------------------------------
	// Fallback validation
	// -------------------------------------------------------------------------

	public function test_validate_fallback_offer_rules() {
		$service  = $this->links_service();
		$a        = $this->make_offer( 'https://a.example.com/' );
		$b        = $this->make_offer( 'https://b.example.com/' );
		$disabled = $this->make_offer( 'https://d.example.com/', null, null, array( 'enabled' => false ) );
		$expired  = $this->make_offer( 'https://e.example.com/', self::PAST );

		$this->assertTrue( $service->validate_fallback_offer( $a, 0 ) );
		$this->assertTrue( $service->validate_fallback_offer( $a, $b ) );
		$this->assertTrue( $service->validate_fallback_offer( 0, $b ), 'A new offer can use any active fallback.' );
		// An expired fallback is allowed: its own chain is followed at run time.
		$this->assertTrue( $service->validate_fallback_offer( $a, $expired ) );

		$this->assertSame( 'aips_fallback_self', $service->validate_fallback_offer( $a, $a )->get_error_code() );
		$this->assertSame( 'aips_fallback_missing', $service->validate_fallback_offer( $a, 999999 )->get_error_code() );
		$this->assertSame( 'aips_fallback_inactive', $service->validate_fallback_offer( $a, $disabled )->get_error_code() );

		// A -> B already; saving B with fallback A would close the loop.
		$this->repo->update( $a, array( 'fallback_offer_id' => $b ) );
		$this->assertSame( 'aips_fallback_cycle', $service->validate_fallback_offer( $b, $a )->get_error_code() );

		// Longer loop: C -> A -> B, saving B with fallback C.
		$c = $this->make_offer( 'https://c.example.com/', null, $a );
		$this->assertSame( 'aips_fallback_cycle', $service->validate_fallback_offer( $b, $c )->get_error_code() );
	}

	public function test_validate_fallback_offer_rejects_chains_longer_than_the_limit() {
		$service = $this->links_service();

		// Build a chain of MAX_FALLBACK_DEPTH offers: o1 -> o2 -> ... -> o10.
		$next = null;
		$ids  = array();
		for ( $i = 0; $i < AIPS_Affiliate_Links_Service::MAX_FALLBACK_DEPTH; $i++ ) {
			$next  = $this->make_offer( 'https://chain' . $i . '.example.com/', null, $next );
			$ids[] = $next;
		}
		$head  = end( $ids );
		$owner = $this->make_offer( 'https://owner.example.com/' );

		// Exactly 10 offers after the owner: allowed.
		$this->assertTrue( $service->validate_fallback_offer( $owner, $head ) );

		// One more in front makes 11.
		$longer = $this->make_offer( 'https://chain-extra.example.com/', null, $head );
		$this->assertSame( 'aips_fallback_chain_too_long', $service->validate_fallback_offer( $owner, $longer )->get_error_code() );
	}

	public function test_resolve_active_offer_from_follows_chain_and_stops_on_loops() {
		$service = $this->links_service();

		$live     = $this->make_offer( 'https://live.example.com/' );
		$expired  = $this->make_offer( 'https://expired.example.com/', self::PAST, $live );
		$disabled = $this->make_offer( 'https://disabled.example.com/', null, $expired, array( 'enabled' => false ) );

		$this->assertSame( $live, (int) $service->resolve_active_offer_from( $disabled )->id );
		$this->assertSame( $live, (int) $service->resolve_active_offer_from( $live )->id );
		$this->assertNull( $service->resolve_active_offer_from( $disabled, null, array( $live ) ) );
		$this->assertNull( $service->resolve_active_offer_from( 0 ) );
		$this->assertNull( $service->resolve_active_offer_from( 999999 ) );

		// A loop of expired offers (only possible via direct DB edits) ends with null.
		$x = $this->make_offer( 'https://x.example.com/', self::PAST );
		$y = $this->make_offer( 'https://y.example.com/', self::PAST, $x );
		$this->repo->update( $x, array( 'fallback_offer_id' => $y ) );
		$this->assertNull( $service->resolve_active_offer_from( $x ) );
	}

	// -------------------------------------------------------------------------
	// Save endpoint
	// -------------------------------------------------------------------------

	public function test_save_endpoint_converts_timezone_and_returns_display_fields() {
		update_option( 'timezone_string', 'America/New_York' );
		$fallback = $this->make_offer( 'https://fallback.example.com/' );

		$created = $this->call_ajax( 'ajax_create', array(
			'tag'               => 'tz-test',
			'affiliate_url'     => 'https://tz.example.com/',
			'expires_at'        => '2099-12-31 10:00',
			'fallback_offer_id' => (string) $fallback,
		) );

		$this->assertTrue( $created['success'] );
		$id  = (int) $created['data']['id'];
		$row = $this->repo->get_by_id( $id );
		$this->assertSame( '2099-12-31 15:00:00', $row->expires_at );
		$this->assertSame( $fallback, (int) $row->fallback_offer_id );
		$this->assertSame( '2099-12-31 15:00:00', $created['data']['item']['expires_at'] );
		$this->assertSame( '2099-12-31 10:00', $created['data']['item']['expires_at_site'] );
		$this->assertFalse( $created['data']['item']['is_expired'] );
		$this->assertSame( $fallback, $created['data']['item']['fallback_offer_id'] );

		$got = $this->call_ajax( 'ajax_get', array( 'id' => $id ) );
		$this->assertSame( '2099-12-31 10:00', $got['data']['item']['expires_at_site'] );
		$this->assertArrayHasKey( 'expires_at_display', $got['data']['item'] );

		$list  = $this->call_ajax( 'ajax_list', array( 'search' => 'tz-test' ) );
		$found = wp_list_filter( $list['data']['items'], array( 'id' => (string) $id ) );
		$found = empty( $found ) ? wp_list_filter( $list['data']['items'], array( 'id' => $id ) ) : $found;
		$this->assertCount( 1, $found );
		$this->assertSame( '2099-12-31 10:00', reset( $found )['expires_at_site'] );

		// Omitting both fields on update keeps them.
		$this->call_ajax( 'ajax_update', array( 'id' => $id, 'tag' => 'tz-test', 'affiliate_url' => 'https://tz.example.com/' ) );
		$row = $this->repo->get_by_id( $id );
		$this->assertSame( '2099-12-31 15:00:00', $row->expires_at );
		$this->assertSame( $fallback, (int) $row->fallback_offer_id );

		// Empty values clear them.
		$cleared = $this->call_ajax( 'ajax_update', array(
			'id'                => $id,
			'tag'               => 'tz-test',
			'affiliate_url'     => 'https://tz.example.com/',
			'expires_at'        => '',
			'fallback_offer_id' => '',
		) );
		$this->assertTrue( $cleared['success'] );
		$row = $this->repo->get_by_id( $id );
		$this->assertNull( $row->expires_at );
		$this->assertNull( $row->fallback_offer_id );
		$this->assertNull( $cleared['data']['item']['expires_at'] );
	}

	public function test_save_endpoint_rejects_invalid_date_and_bad_fallbacks() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_affiliate_links';

		$count_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
		$invalid      = $this->call_ajax( 'ajax_create', array(
			'tag'           => 'bad-date',
			'affiliate_url' => 'https://bad.example.com/',
			'expires_at'    => '2026-02-30',
		) );
		$this->assertFalse( $invalid['success'] );
		$this->assertSame( 'aips_invalid_expires_at', $invalid['data']['code'] );
		$this->assertSame( $count_before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ), 'An invalid date must not create the offer.' );

		$a        = $this->make_offer( 'https://a.example.com/' );
		$b        = $this->make_offer( 'https://b.example.com/', null, $a ); // B -> A
		$disabled = $this->make_offer( 'https://d.example.com/', null, null, array( 'enabled' => false ) );
		$base     = array( 'id' => $a, 'tag' => 'a', 'affiliate_url' => 'https://a.example.com/' );

		$self = $this->call_ajax( 'ajax_update', array_merge( $base, array( 'fallback_offer_id' => (string) $a ) ) );
		$this->assertFalse( $self['success'] );
		$this->assertSame( 'aips_fallback_self', $self['data']['code'] );

		$inactive = $this->call_ajax( 'ajax_update', array_merge( $base, array( 'fallback_offer_id' => (string) $disabled ) ) );
		$this->assertFalse( $inactive['success'] );
		$this->assertSame( 'aips_fallback_inactive', $inactive['data']['code'] );

		$cycle = $this->call_ajax( 'ajax_update', array_merge( $base, array( 'fallback_offer_id' => (string) $b ) ) );
		$this->assertFalse( $cycle['success'] );
		$this->assertSame( 'aips_fallback_cycle', $cycle['data']['code'] );

		$garbage = $this->call_ajax( 'ajax_update', array_merge( $base, array( 'fallback_offer_id' => 'abc' ) ) );
		$this->assertFalse( $garbage['success'] );
		$this->assertSame( 'aips_fallback_invalid', $garbage['data']['code'] );

		$bad_date = $this->call_ajax( 'ajax_update', array_merge( $base, array( 'expires_at' => 'next week' ) ) );
		$this->assertFalse( $bad_date['success'] );

		// None of the rejected saves changed the offer.
		$row = $this->repo->get_by_id( $a );
		$this->assertNull( $row->fallback_offer_id );
		$this->assertNull( $row->expires_at );
	}

	// -------------------------------------------------------------------------
	// Selection excludes expired offers
	// -------------------------------------------------------------------------

	public function test_expired_offers_are_excluded_from_selection() {
		$tag     = 'expiry-gear-' . wp_generate_password( 4, false );
		$live    = $this->make_offer( 'https://live.example.com/', null, null, array( 'tag' => $tag, 'keywords' => 'trailrunner' ) );
		$future  = $this->make_offer( 'https://future.example.com/', self::FUTURE, null, array( 'tag' => $tag, 'keywords' => 'trailrunner' ) );
		$expired = $this->make_offer( 'https://expired.example.com/', self::PAST, null, array( 'tag' => $tag, 'keywords' => 'trailrunner', 'is_global_fallback' => true ) );

		$by_tag = array_map( 'intval', wp_list_pluck( $this->repo->get_enabled_by_tags( array( $tag ) ), 'id' ) );
		$this->assertContains( $live, $by_tag );
		$this->assertContains( $future, $by_tag );
		$this->assertNotContains( $expired, $by_tag );

		$matched = array_map( 'intval', wp_list_pluck( $this->repo->find_matching_offers( 'Best trailrunner shoes' ), 'id' ) );
		$this->assertContains( $live, $matched );
		$this->assertNotContains( $expired, $matched );

		$this->assertNotContains( $expired, array_map( 'intval', wp_list_pluck( $this->repo->get_enabled_fallbacks(), 'id' ) ) );
		$this->assertNotContains( $expired, array_map( 'intval', wp_list_pluck( $this->repo->get_all_active(), 'id' ) ) );

		// The same "future" offer is excluded once its expiry is reached.
		$after_future = strtotime( '2099-01-01 00:00:00 UTC' );
		$this->assertNotContains( $future, array_map( 'intval', wp_list_pluck( $this->repo->get_enabled_by_tags( array( $tag ), $after_future ), 'id' ) ) );
	}

	public function test_expired_offer_is_not_injected_after_post_save() {
		$tag = 'expired-only-' . wp_generate_password( 4, false );
		$this->make_offer( 'https://expired.example.com/?aff=1', self::PAST, null, array(
			'tag'          => $tag,
			'cta_html'     => '<p class="aips-cta"><a href="{{affiliate_url}}">Buy</a></p>',
			'cta_position' => 'append',
		) );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => '<p>Body</p>', 'tags_input' => array( $tag ) ) );
		$this->links_service()->inject_for_post( $post_id );

		$this->assertSame( '<p>Body</p>', get_post( $post_id )->post_content );
		$this->assertSame( '', get_post_meta( $post_id, '_aips_affiliate_injected', true ) );
	}

	public function test_expired_pinned_override_resolves_to_its_fallback_chain() {
		$live    = $this->make_offer( 'https://live.example.com/' );
		$pinned  = $this->make_offer( 'https://pinned.example.com/', self::PAST, $live );
		$orphan  = $this->make_offer( 'https://orphan.example.com/', self::PAST );
		$service = $this->links_service();

		$context = $this->createMock( AIPS_Generation_Context::class );
		$context->method( 'get_affiliate_links_enabled' )->willReturn( true );
		$context->method( 'get_affiliate_link_override_id' )->willReturn( $pinned );

		$offers = $service->resolve_offers_for_context( $context, 'unrelated topic zzqx' );
		$this->assertCount( 1, $offers );
		$this->assertSame( $live, (int) $offers[0]->id );

		// No usable fallback: the expired pin is never returned.
		$orphan_context = $this->createMock( AIPS_Generation_Context::class );
		$orphan_context->method( 'get_affiliate_links_enabled' )->willReturn( true );
		$orphan_context->method( 'get_affiliate_link_override_id' )->willReturn( $orphan );

		$ids = array_map( 'intval', wp_list_pluck( $service->resolve_offers_for_context( $orphan_context, 'unrelated topic zzqx' ), 'id' ) );
		$this->assertNotContains( $orphan, $ids );
	}

	public function test_replace_offer_refuses_an_expired_target() {
		$source  = $this->make_offer( 'https://s.example.com/' );
		$expired = $this->make_offer( 'https://t.example.com/', self::PAST );

		$this->assertSame( 'aips_target_expired', $this->links_service()->replace_offer( $source, $expired )->get_error_code() );
	}

	public function test_suggestion_for_expired_offer_is_not_applied() {
		$expired    = $this->make_offer( 'https://expired.example.com/', self::PAST );
		$post_id    = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => '<p>Body</p>' ) );
		$suggestion = ( new AIPS_Affiliate_Link_Suggestions_Repository() )->insert( array(
			'post_id'           => $post_id,
			'affiliate_link_id' => $expired,
			'anchor_text'       => 'Buy',
			'status'            => 'pending',
			'before_snippet'    => '',
			'after_snippet'     => '<p><a href="https://expired.example.com/">Buy</a></p>',
		) );
		$this->assertNotEmpty( $suggestion );

		$response = $this->call_ajax( 'ajax_suggestions_apply', array( 'id' => (int) $suggestion ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( '<p>Body</p>', get_post( $post_id )->post_content );
	}

	// -------------------------------------------------------------------------
	// Cron: offer pass
	// -------------------------------------------------------------------------

	public function test_cron_swaps_expired_offer_to_first_usable_offer_on_chain() {
		$live     = $this->make_offer( 'https://live.example.com/deal?aff=4', null, null, array( 'cloak_slug' => 'live-deal-' . wp_generate_password( 4, false, false ) ) );
		$mid      = $this->make_offer( 'https://mid.example.com/', self::PAST, $live );
		$disabled = $this->make_offer( 'https://disabled.example.com/', null, $mid, array( 'enabled' => false ) );
		$retired  = $this->make_offer( 'https://old.example.com/deal?aff=1', self::PAST, $disabled );
		$other    = $this->make_offer( 'https://other.example.com/?aff=2' );

		$content = '<p><a href="https://old.example.com/deal?aff=1" rel="nofollow sponsored">Old</a> '
			. '<a href="https://old.example.com/deal?aff=1&amp;utm=x">Variant</a> '
			. '<a href="https://other.example.com/?aff=2">Other offer</a></p>';
		$post_id = $this->make_post_with_offer( array( $retired, $other ), $content );

		$summary = $this->run_expiry( self::NOW );

		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $summary['status'] );
		$this->assertGreaterThanOrEqual( 1, $summary['offer_swapped'] );

		$live_url = AIPS_Affiliate_Link_Inserter_Service::public_url_for( $this->repo->get_by_id( $live ) );
		$updated  = get_post( $post_id )->post_content;
		$this->assertStringContainsString( 'href="' . esc_url( $live_url ) . '"', $updated );
		$this->assertStringContainsString( 'rel="nofollow sponsored"', $updated );
		$this->assertStringNotContainsString( 'href="https://old.example.com/deal?aff=1"', $updated );
		// Non-exact variants and other offers' links are untouched.
		$this->assertStringContainsString( 'https://old.example.com/deal?aff=1&amp;utm=x', $updated );
		$this->assertStringContainsString( 'https://other.example.com/?aff=2', $updated );

		$this->assertSame( array( $live, $other ), get_post_meta( $post_id, '_aips_affiliate_injected', true ) );
		$markers = get_post_meta( $post_id, AIPS_Deal_Expiration_Service::META_EXPIRED_OFFERS, true );
		$this->assertSame( 'swapped', $markers[ $retired ]['action'] );
		$this->assertSame( $live, $markers[ $retired ]['fallback'] );
		$this->assertSame( 'publish', get_post_status( $post_id ) );

		// The offers themselves are kept.
		$this->assertNotNull( $this->repo->get_by_id( $retired ) );
		$this->assertNotNull( $this->repo->get_by_id( $mid ) );
	}

	public function test_cron_rerun_is_idempotent() {
		$live    = $this->make_offer( 'https://live.example.com/' );
		$retired = $this->make_offer( 'https://old.example.com/', self::PAST, $live );
		$post_id = $this->make_post_with_offer( array( $retired ), '<p><a href="https://old.example.com/">Old</a></p>' );

		$this->run_expiry( self::NOW );
		$content_after_first = get_post( $post_id )->post_content;
		$markers_after_first = get_post_meta( $post_id, AIPS_Deal_Expiration_Service::META_EXPIRED_OFFERS, true );
		$this->assertSame( 32, strlen( (string) $this->repo->get_by_id( $retired )->expiry_swept_sig ) );

		// The finished sweep is recorded on the offer, so the next hour starts no job.
		$second = $this->run_expiry( self::NOW + HOUR_IN_SECONDS );

		$this->assertSame( 'nothing_to_do', $second['status'] );
		$this->assertSame( $content_after_first, get_post( $post_id )->post_content );
		$this->assertSame( $markers_after_first, get_post_meta( $post_id, AIPS_Deal_Expiration_Service::META_EXPIRED_OFFERS, true ) );
		$this->assertSame( array( $live ), get_post_meta( $post_id, '_aips_affiliate_injected', true ) );
	}

	public function test_cron_without_fallback_leaves_content_and_status_and_marks_once() {
		$retired = $this->make_offer( 'https://old.example.com/', self::PAST );
		$content = '<p><a href="https://old.example.com/">Old</a></p>';
		$post_id = $this->make_post_with_offer( array( $retired ), $content );

		$first = $this->run_expiry( self::NOW );

		$this->assertGreaterThanOrEqual( 1, $first['offer_expired'] );
		$this->assertSame( $content, get_post( $post_id )->post_content );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( array( $retired ), get_post_meta( $post_id, '_aips_affiliate_injected', true ) );
		$markers = get_post_meta( $post_id, AIPS_Deal_Expiration_Service::META_EXPIRED_OFFERS, true );
		$this->assertSame( 'expired', $markers[ $retired ]['action'] );
		$this->assertSame( 0, $markers[ $retired ]['fallback'] );
		$this->assertSame( self::NOW, $markers[ $retired ]['at'] );

		// The post is handled once, even when the offer's finished sweep is forgotten.
		$this->repo->mark_offer_expiry_swept( $retired, '' );
		$again = $this->run_expiry( self::NOW + HOUR_IN_SECONDS );
		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $again['status'] );
		$this->assertSame( 0, $again['offer_expired'] );
		$markers = get_post_meta( $post_id, AIPS_Deal_Expiration_Service::META_EXPIRED_OFFERS, true );
		$this->assertSame( self::NOW, $markers[ $retired ]['at'] );
		$this->assertSame( $content, get_post( $post_id )->post_content );
	}

	public function test_cron_unpublish_setting_drafts_post_without_fallback() {
		update_option( AIPS_Deal_Expiration_Service::OPTION_UNPUBLISH, 1 );
		AIPS_Config::get_instance()->flush_option_cache();

		$retired = $this->make_offer( 'https://old.example.com/', self::PAST );
		$content = '<p><a href="https://old.example.com/">Old</a></p>';
		$post_id = $this->make_post_with_offer( array( $retired ), $content );

		$summary = $this->run_expiry( self::NOW );

		$this->assertGreaterThanOrEqual( 1, $summary['offer_archived'] );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assertSame( $content, get_post( $post_id )->post_content );
		$markers = get_post_meta( $post_id, AIPS_Deal_Expiration_Service::META_EXPIRED_OFFERS, true );
		$this->assertSame( 'archived', $markers[ $retired ]['action'] );
	}

	public function test_cron_swaps_once_a_usable_fallback_is_added_later() {
		$retired = $this->make_offer( 'https://old.example.com/', self::PAST );
		$post_id = $this->make_post_with_offer( array( $retired ), '<p><a href="https://old.example.com/">Old</a></p>' );

		$this->run_expiry( self::NOW );
		$this->assertSame( array( $retired ), get_post_meta( $post_id, '_aips_affiliate_injected', true ) );

		$live = $this->make_offer( 'https://live.example.com/' );
		$this->repo->update( $retired, array( 'fallback_offer_id' => $live ) );

		// A new fallback changes the sweep signature, so the offer is walked again.
		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $this->run_expiry( self::NOW + HOUR_IN_SECONDS )['status'] );

		$this->assertSame( array( $live ), get_post_meta( $post_id, '_aips_affiliate_injected', true ) );
		$this->assertStringContainsString( 'https://live.example.com/', get_post( $post_id )->post_content );
		$markers = get_post_meta( $post_id, AIPS_Deal_Expiration_Service::META_EXPIRED_OFFERS, true );
		$this->assertSame( 'swapped', $markers[ $retired ]['action'] );
	}

	public function test_cron_offer_pass_is_bounded_and_resumes() {
		add_filter( 'aips_offer_expiration_batch_size', static function () {
			return 2;
		} );

		$live    = $this->make_offer( 'https://live.example.com/' );
		$retired = $this->make_offer( 'https://old.example.com/', self::PAST, $live );
		$posts   = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$posts[] = $this->make_post_with_offer( array( $retired ), '<p><a href="https://old.example.com/">Old</a></p>' );
		}

		$swapped = function () use ( $posts, $live ) {
			$count = 0;
			foreach ( $posts as $post_id ) {
				if ( array( $live ) === get_post_meta( $post_id, '_aips_affiliate_injected', true ) ) {
					$count++;
				}
			}
			return $count;
		};

		$started = $this->service()->run_scheduled( self::NOW );
		$this->assertSame( 'dispatched', $started['status'] );
		$this->assertSame( 3, $started['total'] );

		$manager = AIPS_Container::get_instance()->get_job_manager();
		$manager->handle_tick( $started['job_id'] );
		$this->assertSame( 2, $swapped() );

		$record = AIPS_Container::get_instance()->get_job_repository()->find( $started['job_id'] );
		$this->assertSame( AIPS_Job_Record::STATUS_PENDING, $record->get_status() );
		$this->assertSame( AIPS_Deal_Expiration_Service::PHASE_OFFERS, $record->get_payload()['phase'] );

		$manager->handle_tick( $started['job_id'] );
		$this->assertSame( 3, $swapped() );

		$record = AIPS_Container::get_instance()->get_job_repository()->find( $started['job_id'] );
		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $record->get_status() );
		$this->assertSame( 3, $record->get_processed() );
	}

	public function test_offer_pass_does_not_stop_at_a_row_that_only_looks_like_the_offer() {
		add_filter( 'aips_offer_expiration_batch_size', static function () {
			return 1;
		} );

		$live    = $this->make_offer( 'https://live.example.com/' );
		$retired = $this->make_offer( 'https://old.example.com/', self::PAST, $live );

		// The LIKE matches this post (the offer ID is an array key), the PHP check drops it.
		$decoy = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $decoy, '_aips_affiliate_injected', array( $retired => 0 ) );
		$post_id = $this->make_post_with_offer( array( $retired ), '<p><a href="https://old.example.com/">Old</a></p>' );

		$page = $this->repo->get_post_page_by_offer_after( $retired, 0, 1 );
		$this->assertSame( array(), $page['ids'] );
		$this->assertSame( 1, $page['rows'] );
		$this->assertSame( $decoy, $page['last_id'] );

		$summary = $this->run_expiry( self::NOW );

		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $summary['status'] );
		$this->assertSame( array( $live ), get_post_meta( $post_id, '_aips_affiliate_injected', true ) );
		$this->assertSame( array( $retired => 0 ), get_post_meta( $decoy, '_aips_affiliate_injected', true ) );
	}

	public function test_open_or_paused_job_blocks_a_second_run_until_resumed() {
		$live    = $this->make_offer( 'https://live.example.com/' );
		$retired = $this->make_offer( 'https://old.example.com/', self::PAST, $live );
		$post_id = $this->make_post_with_offer( array( $retired ), '<p><a href="https://old.example.com/">Old</a></p>' );

		$started = $this->service()->run_scheduled( self::NOW );
		$this->assertSame( 'dispatched', $started['status'] );
		$this->assertSame( 'already_open', $this->service()->run_scheduled( self::NOW )['status'] );

		$manager = AIPS_Container::get_instance()->get_job_manager();
		$this->assertTrue( $manager->pause( $started['job_id'] ) );
		$this->assertSame( 'already_open', $this->service()->run_scheduled( self::NOW + HOUR_IN_SECONDS )['status'] );

		// A paused job does nothing on a tick.
		$manager->handle_tick( $started['job_id'] );
		$this->assertSame( array( $retired ), get_post_meta( $post_id, '_aips_affiliate_injected', true ) );

		$this->assertTrue( $manager->resume( $started['job_id'] ) );
		$manager->handle_tick( $started['job_id'] );
		$this->assertSame( array( $live ), get_post_meta( $post_id, '_aips_affiliate_injected', true ) );

		$record = AIPS_Container::get_instance()->get_job_repository()->find( $started['job_id'] );
		$this->assertSame( AIPS_Job_Record::STATUS_COMPLETED, $record->get_status() );
		$this->assertSame( 1, $record->get_result()['offer_swapped'] );
	}

	public function test_not_yet_expired_offer_is_left_alone() {
		$live    = $this->make_offer( 'https://live.example.com/' );
		$future  = $this->make_offer( 'https://future.example.com/', self::FUTURE, $live );
		$content = '<p><a href="https://future.example.com/">Future</a></p>';
		$post_id = $this->make_post_with_offer( array( $future ), $content );

		$this->assertSame( 'nothing_to_do', $this->run_expiry( self::NOW )['status'] );

		$this->assertSame( $content, get_post( $post_id )->post_content );
		$this->assertSame( array( $future ), get_post_meta( $post_id, '_aips_affiliate_injected', true ) );
		$this->assertSame( '', get_post_meta( $post_id, AIPS_Deal_Expiration_Service::META_EXPIRED_OFFERS, true ) );
	}

	// -------------------------------------------------------------------------
	// Deal-post path with an expired fallback offer
	// -------------------------------------------------------------------------

	public function test_deal_post_uses_chain_when_its_fallback_offer_has_expired() {
		$old      = $this->make_offer( 'https://old.example.com/' );
		$live     = $this->make_offer( 'https://live.example.com/' );
		$fallback = $this->make_offer( 'https://expired-fallback.example.com/', self::PAST, $live );

		$deal = self::factory()->post->create( array(
			'post_status'  => 'publish',
			'post_content' => '<p><a href="https://old.example.com/">Old</a></p>',
		) );
		update_post_meta( $deal, 'offer_expires_at', (string) ( self::NOW - 60 ) );
		update_post_meta( $deal, '_aips_affiliate_injected', array( $old ) );
		update_post_meta( $deal, 'fallback_offer_id', $fallback );

		$this->assertSame( 'swapped', $this->service()->process_post_expiration( $deal, self::NOW ) );
		$this->assertSame( array( $live ), get_post_meta( $deal, '_aips_affiliate_injected', true ) );
		$this->assertStringContainsString( 'https://live.example.com/', get_post( $deal )->post_content );
	}

	public function test_deal_fallback_validation_rejects_expired_offer() {
		$expired = $this->make_offer( 'https://expired.example.com/', self::PAST );

		$result = $this->service()->validate_fallback( $expired, array(), self::NOW );
		$this->assertWPError( $result );
		$this->assertSame( 'aips_fallback_expired', $result->get_error_code() );
	}

	// --- Offer form fields (#2480 follow-up on #2526) ---

	public function test_offer_form_renders_expiry_and_fallback_fields() {
		ob_start();
		include AIPS_PLUGIN_DIR . 'templates/admin/affiliate-links.php';
		$html = ob_get_clean();

		$this->assertMatchesRegularExpression( '/<input type="datetime-local" id="aips-afl-expires-at"/', $html );
		$this->assertStringContainsString( 'id="aips-afl-fallback-offer"', $html );
		$this->assertStringContainsString( esc_html( wp_timezone_string() ), $html, 'The expiry help text names the site timezone the date is entered in.' );

		// The modal script reads the API's site-time value and sends both fields back.
		$this->assertStringContainsString( 'item.expires_at_site', $html );
		$this->assertStringContainsString( 'data.expires_at = expiresAt', $html );
		$this->assertStringContainsString( 'data.fallback_offer_id = fallbackId', $html );
	}
}

<?php
/**
 * Tests for Monetization Analytics (issue #2507): metric availability,
 * ad/affiliate separation, UTC range boundaries, offer stats, and the CSV
 * export (escaping, streaming and authorization).
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

class Test_AIPS_Monetization_Analytics extends WP_Ajax_UnitTestCase {

	/** @var AIPS_Attribution_Repository */
	private $repo;

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_affiliate_clicks" );

		$this->repo = new AIPS_Attribution_Repository();

		foreach ( array( 'metrics', 'record_event', 'ad_set_stats', 'offer_stats', 'analytics', 'export_csv' ) as $suffix ) {
			remove_all_actions( 'wp_ajax_aips_attribution_' . $suffix );
		}
		new AIPS_Attribution_Controller();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tearDown(): void {
		$_POST = array();
		$_GET  = array();
		parent::tearDown();
	}

	/**
	 * Run an AJAX action and return the decoded JSON response.
	 *
	 * @param string $action Action without the wp_ajax_ prefix.
	 * @param array  $post   POST fields; a valid nonce is added unless 'nonce' is given.
	 * @return array
	 */
	private function call( $action, array $post = array() ) {
		$_POST = array_merge( array( 'nonce' => wp_create_nonce( 'aips_ajax_nonce' ) ), $post );

		try {
			$this->_handleAjax( $action );
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected: wp_send_json_* ends the request.
		} catch ( WPAjaxDieStopException $e ) {
			// Expected for some denied paths.
		}

		$response             = json_decode( $this->_last_response, true );
		$this->_last_response = '';

		return is_array( $response ) ? $response : array();
	}

	/**
	 * Insert an event with an explicit timestamp.
	 */
	private function insert_event( array $data, $created_at ) {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'aips_affiliate_clicks',
			array(
				'offer_id'         => $data['offer_id'] ?? 0,
				'post_id'          => 0,
				'ad_set_id'        => $data['ad_set_id'] ?? 0,
				'event_type'       => $data['event_type'],
				'revenue_estimate' => $data['revenue_estimate'] ?? 0,
				'created_at'       => $created_at,
			),
			array( '%d', '%d', '%d', '%s', '%f', '%d' )
		);
	}

	private function make_ad_set( $name ) {
		$profile_id = ( new AIPS_Ad_Slot_Profile_Repository() )->create( array( 'name' => 'Profile ' . wp_generate_password( 4, false ), 'min_post_chars' => 0, 'is_active' => 1 ) );
		return ( new AIPS_Ad_Set_Repository() )->create( array(
			'profile_id'   => $profile_id,
			'name'         => $name,
			'ad_type'      => 'html',
			'html_content' => '<div>Ad</div>',
			'is_active'    => 1,
			'weight'       => 1,
		) );
	}

	// --- Metric availability ---------------------------------------------------------

	public function test_ratio_helpers_return_null_on_zero_denominator_or_unknown_revenue() {
		$this->assertNull( AIPS_Attribution_Service::compute_ctr( 5, 0 ) );
		$this->assertNull( AIPS_Attribution_Service::compute_epc( 10.0, 0 ) );
		$this->assertNull( AIPS_Attribution_Service::compute_epc( null, 10 ) );
		$this->assertNull( AIPS_Attribution_Service::compute_rpm( 5.0, 0 ) );
		$this->assertNull( AIPS_Attribution_Service::compute_rpm( null, 1000 ) );

		$this->assertSame( 25.0, AIPS_Attribution_Service::compute_ctr( 1, 4 ) );
		$this->assertSame( 0.0, AIPS_Attribution_Service::compute_ctr( 0, 4 ), 'Zero clicks over real impressions is a real 0%.' );
		$this->assertSame( 0.5, AIPS_Attribution_Service::compute_epc( 5.0, 10 ) );
		$this->assertSame( 2.5, AIPS_Attribution_Service::compute_rpm( 5.0, 2000 ) );
	}

	public function test_dashboard_metrics_are_null_when_nothing_was_recorded() {
		$repo = $this->createMock( AIPS_Attribution_Repository::class );
		$repo->method( 'get_totals_between' )->willReturn( null );

		$metrics = ( new AIPS_Attribution_Service( $repo ) )->get_dashboard_metrics( 30 );

		$this->assertSame( 0, $metrics['total_clicks'] );
		$this->assertSame( 0, $metrics['total_impressions'] );
		$this->assertNull( $metrics['total_revenue'] );
		$this->assertNull( $metrics['ctr'] );
		$this->assertNull( $metrics['epc'] );
		$this->assertNull( $metrics['rpm'] );
	}

	public function test_ctr_uses_ad_clicks_only_and_rpm_uses_ad_revenue_only() {
		$now = time();
		for ( $i = 0; $i < 10; $i++ ) {
			$this->insert_event( array( 'ad_set_id' => 3, 'event_type' => 'impression' ), $now );
		}
		$this->insert_event( array( 'ad_set_id' => 3, 'event_type' => 'click' ), $now );
		// Affiliate clicks and revenue must not leak into CTR or ad RPM.
		$this->insert_event( array( 'offer_id' => 8, 'event_type' => 'click' ), $now );
		$this->insert_event( array( 'offer_id' => 8, 'event_type' => 'click' ), $now );
		$this->insert_event( array( 'offer_id' => 8, 'event_type' => 'conversion', 'revenue_estimate' => 4.0 ), $now );

		$metrics = ( new AIPS_Attribution_Service() )->get_dashboard_metrics( 1 );

		$this->assertSame( 3, $metrics['total_clicks'] );
		$this->assertSame( 1, $metrics['ad_clicks'] );
		$this->assertSame( 2, $metrics['offer_clicks'] );
		$this->assertSame( 10.0, $metrics['ctr'], '1 ad click / 10 ad impressions.' );
		$this->assertSame( 4.0, $metrics['total_revenue'] );
		$this->assertSame( 2.0, $metrics['epc'], '4.00 offer revenue / 2 offer clicks.' );
		$this->assertNull( $metrics['ad_revenue'] );
		$this->assertNull( $metrics['rpm'], 'No ad-set conversions, so ad RPM is unavailable.' );

		$this->insert_event( array( 'ad_set_id' => 3, 'event_type' => 'conversion', 'revenue_estimate' => 0.5 ), $now );
		$metrics = ( new AIPS_Attribution_Service() )->get_dashboard_metrics( 1 );
		$this->assertSame( 50.0, $metrics['rpm'], '0.50 ad revenue / 10 ad impressions x 1000.' );
		$this->assertSame( 2.0, $metrics['epc'], 'Ad revenue does not change EPC.' );
	}

	// --- Range boundaries -------------------------------------------------------------

	public function test_preset_range_starts_at_utc_midnight_and_counts_today() {
		$now   = gmmktime( 15, 30, 0, 3, 10, 2026 );
		$range = AIPS_Attribution_Service::resolve_range( 7, '', '', $now );

		$this->assertSame( gmmktime( 0, 0, 0, 3, 4, 2026 ), $range['start'] );
		$this->assertSame( $now, $range['end'] );
		$this->assertSame( 7, $range['days'] );
		$this->assertSame( '2026-03-04', $range['start_date'] );
		$this->assertSame( '2026-03-10', $range['end_date'] );
		$this->assertSame( 'UTC', $range['timezone'] );

		$this->assertSame( gmmktime( 0, 0, 0, 3, 10, 2026 ), AIPS_Attribution_Service::resolve_range( 1, '', '', $now )['start'] );
		$this->assertSame( 1, AIPS_Attribution_Service::resolve_range( 0, '', '', $now )['days'] );
		$this->assertSame( AIPS_Attribution_Service::MAX_RANGE_DAYS, AIPS_Attribution_Service::resolve_range( 5000, '', '', $now )['days'] );
	}

	public function test_custom_range_is_inclusive_and_validated() {
		$range = AIPS_Attribution_Service::resolve_range( 30, '2026-03-01', '2026-03-31' );
		$this->assertSame( gmmktime( 0, 0, 0, 3, 1, 2026 ), $range['start'] );
		$this->assertSame( gmmktime( 23, 59, 59, 3, 31, 2026 ), $range['end'] );
		$this->assertSame( 31, $range['days'] );
		$this->assertTrue( $range['custom'] );

		$this->assertNull( AIPS_Attribution_Service::resolve_range( 30, '2026-03-31', '2026-03-01' ), 'Start after end.' );
		$this->assertNull( AIPS_Attribution_Service::resolve_range( 30, '2026-02-30', '2026-03-01' ), 'Not a real date.' );
		$this->assertNull( AIPS_Attribution_Service::resolve_range( 30, '03/01/2026', '2026-03-31' ), 'Wrong format.' );
		$this->assertNull( AIPS_Attribution_Service::resolve_range( 30, '2026-03-01', '' ), 'Missing end.' );
		$this->assertNull( AIPS_Attribution_Service::resolve_range( 30, '2024-01-01', '2026-01-01' ), 'Longer than the maximum.' );
	}

	public function test_events_on_range_boundaries_are_counted_once() {
		$range = AIPS_Attribution_Service::resolve_range( 30, '2026-03-01', '2026-03-02' );

		$this->insert_event( array( 'ad_set_id' => 1, 'event_type' => 'impression' ), $range['start'] - 1 ); // Feb 28 23:59:59, outside.
		$this->insert_event( array( 'ad_set_id' => 1, 'event_type' => 'impression' ), $range['start'] );     // Mar 1 00:00:00, inside.
		$this->insert_event( array( 'ad_set_id' => 1, 'event_type' => 'impression' ), $range['end'] );       // Mar 2 23:59:59, inside.
		$this->insert_event( array( 'ad_set_id' => 1, 'event_type' => 'impression' ), $range['end'] + 1 );   // Mar 3 00:00:00, outside.

		$analytics = ( new AIPS_Attribution_Service() )->get_analytics( $range );

		$this->assertSame( 2, $analytics['totals']['total_impressions'] );
		$this->assertSame( 2, $analytics['ad_sets'][0]['impressions'] );
		$this->assertCount( 2, $analytics['daily'], 'One entry per UTC day in the range.' );
		$this->assertSame( array( '2026-03-01', '2026-03-02' ), wp_list_pluck( $analytics['daily'], 'date' ) );
		$this->assertSame( array( 1, 1 ), wp_list_pluck( $analytics['daily'], 'impressions' ) );
		$this->assertSame( '2026-03-01', $analytics['range']['start_date'] );
		$this->assertSame( 'UTC', $analytics['range']['timezone'] );
	}

	public function test_invalid_custom_range_is_rejected_by_the_endpoint() {
		$response = $this->call( 'aips_attribution_analytics', array( 'start_date' => '2026-02-30', 'end_date' => '2026-03-01' ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'invalid_request', $response['data']['code'] );
	}

	// --- Offer stats --------------------------------------------------------------------

	public function test_offer_stats_endpoint_returns_offer_metrics_and_daily_trend() {
		$this->assertSame( 'AIPS_Attribution_Controller', AIPS_Ajax_Registry::get_controller_for( 'aips_attribution_offer_stats' ) );

		$now = time();
		$this->insert_event( array( 'offer_id' => 12, 'event_type' => 'click' ), $now );
		$this->insert_event( array( 'offer_id' => 12, 'event_type' => 'click' ), $now );
		$this->insert_event( array( 'offer_id' => 12, 'event_type' => 'conversion', 'revenue_estimate' => 3.0 ), $now );
		$this->insert_event( array( 'offer_id' => 99, 'event_type' => 'click' ), $now );

		$response = $this->call( 'aips_attribution_offer_stats', array( 'offer_id' => 12, 'days' => 7 ) );

		$this->assertTrue( $response['success'] );
		$stats = $response['data']['stats'];
		$this->assertSame( 12, $stats['offer_id'] );
		$this->assertSame( 2, $stats['clicks'] );
		$this->assertSame( 1, $stats['conversions'] );
		$this->assertEquals( 3.0, $stats['revenue'] );
		$this->assertEquals( 1.5, $stats['epc'] );
		$this->assertCount( 7, $stats['daily'] );
		$today = end( $stats['daily'] );
		$this->assertSame( gmdate( 'Y-m-d', $now ), $today['date'] );
		$this->assertSame( 2, $today['clicks'] );
		$this->assertSame( 1, $today['conversions'] );
	}

	public function test_offer_stats_without_events_reports_unavailable_metrics() {
		$stats = ( new AIPS_Attribution_Service() )->get_offer_stats( 555, 30 );

		$this->assertSame( 0, $stats['clicks'] );
		$this->assertNull( $stats['revenue'] );
		$this->assertNull( $stats['epc'] );
	}

	public function test_offer_stats_requires_an_offer_id() {
		$response = $this->call( 'aips_attribution_offer_stats', array( 'offer_id' => 0 ) );
		$this->assertFalse( $response['success'] );
	}

	// --- CSV export ---------------------------------------------------------------------

	public function test_csv_cell_escaping_neutralises_formulas() {
		$this->assertSame( "'=SUM(A1:A2)", AIPS_Attribution_Controller::escape_csv_cell( '=SUM(A1:A2)' ) );
		$this->assertSame( "'+1", AIPS_Attribution_Controller::escape_csv_cell( '+1' ) );
		$this->assertSame( "'-2+3", AIPS_Attribution_Controller::escape_csv_cell( '-2+3' ) );
		$this->assertSame( "'@cmd", AIPS_Attribution_Controller::escape_csv_cell( '@cmd' ) );
		$this->assertSame( "'\tx", AIPS_Attribution_Controller::escape_csv_cell( "\tx" ) );
		$this->assertSame( "'\rx", AIPS_Attribution_Controller::escape_csv_cell( "\rx" ) );
		$this->assertSame( 'Spring Sale', AIPS_Attribution_Controller::escape_csv_cell( 'Spring Sale' ) );
		$this->assertSame( 'a=b', AIPS_Attribution_Controller::escape_csv_cell( 'a=b' ), 'Only a leading trigger matters.' );
		$this->assertSame( '', AIPS_Attribution_Controller::escape_csv_cell( null ), 'Unavailable values are empty cells.' );
		$this->assertSame( '', AIPS_Attribution_Controller::escape_csv_cell( '' ) );
		$this->assertSame( '-1.5', AIPS_Attribution_Controller::escape_csv_cell( -1.5 ), 'Computed numbers stay numeric.' );
		$this->assertSame( '42', AIPS_Attribution_Controller::escape_csv_cell( 42 ) );
	}

	public function test_csv_writer_streams_documented_columns_with_escaped_names() {
		$ad_set_id = $this->make_ad_set( '=HYPERLINK("http://evil.example","x")' );
		$now       = time();
		for ( $i = 0; $i < 4; $i++ ) {
			$this->insert_event( array( 'ad_set_id' => $ad_set_id, 'event_type' => 'impression' ), $now );
		}
		$this->insert_event( array( 'ad_set_id' => $ad_set_id, 'event_type' => 'click' ), $now );
		$this->insert_event( array( 'offer_id' => 4242, 'event_type' => 'click' ), $now );

		$range  = AIPS_Attribution_Service::resolve_range( 7 );
		$handle = fopen( 'php://memory', 'w+' );
		$count  = ( new AIPS_Attribution_Controller() )->write_csv( $handle, $range );
		rewind( $handle );
		$lines = array();
		while ( false !== ( $line = fgetcsv( $handle, 0, ',', '"', '' ) ) ) {
			$lines[] = $line;
		}
		fclose( $handle );

		$this->assertSame( 2, $count );
		$this->assertSame( AIPS_Attribution_Service::get_export_columns(), $lines[0] );
		$this->assertSame(
			array( 'type', 'id', 'name', 'impressions', 'clicks', 'ctr', 'conversions', 'revenue', 'epc', 'range_start', 'range_end', 'generated_at_utc' ),
			$lines[0]
		);

		$ad_row = array_combine( $lines[0], $lines[1] );
		$this->assertSame( 'ad_set', $ad_row['type'] );
		$this->assertSame( (string) $ad_set_id, $ad_row['id'] );
		$this->assertSame( "'=HYPERLINK(\"http://evil.example\",\"x\")", $ad_row['name'] );
		$this->assertSame( '4', $ad_row['impressions'] );
		$this->assertSame( '25', $ad_row['ctr'] );
		$this->assertSame( '', $ad_row['revenue'], 'No conversions: revenue is unavailable, not 0.' );
		$this->assertSame( '', $ad_row['epc'] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', $range['start'] ), $ad_row['range_start'] );

		$offer_row = array_combine( $lines[0], $lines[2] );
		$this->assertSame( 'offer', $offer_row['type'] );
		$this->assertSame( '4242', $offer_row['id'] );
		$this->assertSame( '', $offer_row['impressions'], 'Offers have no impressions.' );
		$this->assertSame( '1', $offer_row['clicks'] );
		$this->assertSame( '', $offer_row['epc'] );
	}

	public function test_export_rows_pages_through_every_row() {
		$now = time();
		for ( $id = 1; $id <= 5; $id++ ) {
			$this->insert_event( array( 'offer_id' => $id, 'event_type' => 'click' ), $now );
		}

		$seen  = array();
		$count = ( new AIPS_Attribution_Service() )->export_rows(
			AIPS_Attribution_Service::resolve_range( 7 ),
			function ( $row ) use ( &$seen ) {
				$seen[] = $row[1];
			},
			2
		);

		$this->assertSame( 5, $count );
		sort( $seen );
		$this->assertSame( array( 1, 2, 3, 4, 5 ), $seen, 'Every offer exactly once across pages.' );
	}

	public function test_export_rejects_bad_nonce() {
		$this->assertSame( 'AIPS_Attribution_Controller', AIPS_Ajax_Registry::get_controller_for( 'aips_attribution_export_csv' ) );

		$response = $this->call( 'aips_attribution_export_csv', array( 'nonce' => 'bad-nonce' ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'invalid_nonce', $response['data']['code'] );
	}

	public function test_export_rejects_non_admin() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$response = $this->call( 'aips_attribution_export_csv' );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'permission_denied', $response['data']['code'] );
	}
}

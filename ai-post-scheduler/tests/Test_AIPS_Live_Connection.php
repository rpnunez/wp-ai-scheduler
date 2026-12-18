<?php
/**
 * Tests for Live Connection: webhooks, daily summary, REST API.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Live_Connection extends WP_UnitTestCase {

	/** @var int HTTP status returned by the mocked endpoint. */
	private $http_status = 200;

	/** @var int Number of outgoing requests. */
	private $http_calls = 0;

	public function setUp(): void {
		parent::setUp();
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_webhook_endpoints" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_webhook_deliveries" );
		wp_clear_scheduled_hook( AIPS_Webhook_Sender::CRON_HOOK );
		wp_clear_scheduled_hook( AIPS_Daily_Summary_Service::CRON_HOOK );
		add_filter( 'pre_http_request', array( $this, 'mock_http' ) );
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'mock_http' ) );
		parent::tearDown();
	}

	public function mock_http() {
		$this->http_calls++;
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array( 'code' => $this->http_status, 'message' => 'Mock' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function create_endpoint( array $overrides = array() ) {
		$ids = AIPS_Webhooks_Repository::instance()->sync_endpoints(
			array( array_merge( array( 'url' => 'https://example.com/hook', 'is_active' => true ), $overrides ) )
		);
		return $ids[0];
	}

	public function test_fallback_autoloader_finds_controllers_and_repositories() {
		foreach ( array( 'AIPS_Webhooks_Repository', 'AIPS_Rest_Controller' ) as $class ) {
			$found = false;
			foreach ( array( 'includes/controllers/', 'includes/repositories/' ) as $dir ) {
				$found = $found || file_exists( AIPS_PLUGIN_DIR . $dir . AIPS_Autoloader::convert_class_name_to_filename( $class ) );
			}
			$this->assertTrue( $found );
		}
	}

	public function test_failed_delivery_schedules_its_retry() {
		$this->create_endpoint();
		$this->http_status = 500;
		$sender = new AIPS_Webhook_Sender();
		$sender->enqueue_event( 'generation_failed' );
		wp_clear_scheduled_hook( AIPS_Webhook_Sender::CRON_HOOK );

		$this->assertSame( 1, $sender->process_queue() );

		$next = wp_next_scheduled( AIPS_Webhook_Sender::CRON_HOOK );
		$this->assertGreaterThanOrEqual( time() + 55, $next );
		$this->assertLessThanOrEqual( time() + 65, $next );
	}

	public function test_claim_does_not_send_a_retry_before_its_next_attempt_time() {
		global $wpdb;
		$endpoint_id = $this->create_endpoint();
		$repo        = AIPS_Webhook_Deliveries_Repository::instance();
		$delivery_id = $repo->enqueue( $endpoint_id, 'generation_failed', '{}' );
		$table       = $wpdb->prefix . 'aips_webhook_deliveries';

		$this->assertNotEmpty( $repo->get_due_deliveries() );
		$wpdb->update(
			$table,
			array( 'status' => 'retrying', 'next_attempt_at' => AIPS_DateTime::now()->timestamp() + 300 ),
			array( 'id' => $delivery_id )
		);

		$this->assertFalse( $repo->claim( $delivery_id ) );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_claimed_delivery_is_not_sent_again() {
		$id   = $this->create_endpoint();
		$repo = AIPS_Webhook_Deliveries_Repository::instance();
		$repo->enqueue( $id, 'webhook_test', '{}', true );

		$this->assertSame( 0, ( new AIPS_Webhook_Sender() )->process_queue() );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_inactive_endpoint_is_not_delivered_to() {
		$id = $this->create_endpoint( array( 'is_active' => false ) );
		AIPS_Webhook_Deliveries_Repository::instance()->enqueue( $id, 'generation_failed', '{}' );

		( new AIPS_Webhook_Sender() )->process_queue();

		$this->assertSame( 0, $this->http_calls );
	}

	public function test_test_send_returns_error_when_payload_cannot_be_encoded() {
		$endpoint_id = $this->create_endpoint();
		$sender      = new class() extends AIPS_Webhook_Sender {
			public function build_payload( $event, array $data = array() ) {
				$payload            = parent::build_payload( $event, $data );
				$recursive          = array();
				$recursive['self']  = &$recursive;
				$payload['data']['invalid'] = $recursive;

				return $payload;
			}
		};

		$result = $sender->send_test( $endpoint_id );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 0, $result['response_code'] );
		$this->assertNotEmpty( $result['error'] );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_endpoint_sync_rolls_back_when_a_write_fails() {
		global $wpdb;
		$repo       = AIPS_Webhooks_Repository::instance();
		$endpoint_id = $this->create_endpoint( array( 'name' => 'Original' ) );
		$table      = $wpdb->prefix . 'aips_webhook_endpoints';
		$fail_insert = static function ( $query ) use ( $table ) {
			if ( 0 === strpos( $query, "INSERT INTO {$table}" ) ) {
				return 'INVALID SQL';
			}
			return $query;
		};

		add_filter( 'query', $fail_insert );
		try {
			$result = $repo->sync_endpoints(
				array(
					array( 'id' => $endpoint_id, 'name' => 'Changed' ),
					array( 'url' => 'https://example.com/second' ),
				)
			);
		} finally {
			remove_filter( 'query', $fail_insert );
		}

		$this->assertWPError( $result );
		$this->assertSame( 'Original', $repo->get_by_id( $endpoint_id )->name );
		$this->assertCount( 1, $repo->get_all() );
	}

	public function test_partial_update_keeps_secret_and_url() {
		$id     = $this->create_endpoint( array( 'secret' => 'keep-me' ) );
		$repo   = AIPS_Webhooks_Repository::instance();
		$repo->sync_endpoints( array( array( 'id' => $id, 'url' => '', 'secret' => '' ) ) );

		$endpoint = $repo->get_by_id( $id );
		$this->assertSame( 'keep-me', $endpoint->secret );
		$this->assertSame( 'https://example.com/hook', $endpoint->url );
		$this->assertTrue( $endpoint->is_active );
	}

	public function test_daily_summary_counts_runs_on_the_site_date() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_history" );
		$history = AIPS_History_Repository::instance();
		$history->create( array( 'status' => 'failed', 'creation_method' => 'manual', 'template_id' => 1 ) );
		$today = AIPS_DateTime::now()->toSiteTimezone()->format( 'Y-m-d' );

		$summary = ( new AIPS_Daily_Summary_Service() )->get_summary( $today );

		$this->assertSame( 1, $summary['totals']['failed'] );
		$this->assertCount( 1, $summary['recent_failures'] );
		$this->assertSame( 0, ( new AIPS_Daily_Summary_Service() )->get_summary( '2001-01-01' )['totals']['failed'] );
	}

	public function test_daily_summary_is_scheduled_at_configured_site_time() {
		update_option( 'timezone_string', 'America/New_York' );
		AIPS_Config::get_instance()->set_option( 'aips_daily_summary_time', '06:30' );

		AIPS_Daily_Summary_Service::ensure_schedule();

		$next = wp_next_scheduled( AIPS_Daily_Summary_Service::CRON_HOOK );
		$this->assertGreaterThan( time(), $next );
		$this->assertSame( '06:30', wp_date( 'H:i', $next ) );
		AIPS_Config::get_instance()->set_option( 'aips_daily_summary_time', '08:00' );
	}

	public function test_rest_actions_reject_unknown_ids() {
		$controller = new AIPS_Rest_Controller();
		foreach ( array( 'run_schedule', 'pause_schedule', 'resume_schedule', 'retry_history_item' ) as $method ) {
			$request = new WP_REST_Request( 'POST' );
			$request->set_param( 'id', 999999 );
			$result = $controller->$method( $request );
			$this->assertWPError( $result, $method );
			$this->assertSame( 404, $result->get_error_data()['status'], $method );
		}
	}

	/** Run the save action and return the decoded AJAX response. */
	private function save_webhooks( array $endpoints ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST    = array(
			'nonce'     => wp_create_nonce( 'aips_ajax_nonce' ),
			'endpoints' => wp_slash( wp_json_encode( $endpoints ) ),
		);
		$_REQUEST = $_POST;

		$die = static function () {
			return static function () {
				throw new WPAjaxDieContinueException();
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die );

		ob_start();
		try {
			( new AIPS_Webhooks_Controller() )->save_webhooks();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected.
		}
		$output = ob_get_clean();

		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $die );
		$_POST    = array();
		$_REQUEST = array();

		return json_decode( $output, true );
	}

	public function test_save_rejects_urls_wordpress_will_not_send_to() {
		$id = $this->create_endpoint();

		foreach ( array( 'http://10.0.0.5/topic', 'http://93.184.216.34:8099/hook' ) as $url ) {
			$response = $this->save_webhooks( array( array( 'url' => $url ) ) );
			$this->assertFalse( $response['success'], $url );
			$this->assertStringContainsString( $url, $response['data']['message'] );
		}

		$this->assertSame( array( $id ), wp_list_pluck( AIPS_Webhooks_Repository::instance()->get_all(), 'id' ) );
		$this->assertTrue( $this->save_webhooks( array( array( 'url' => 'http://93.184.216.34/hook' ) ) )['success'] );
	}
}

<?php
/**
 * Tests for ads.txt management (issue #2499): parsing and validation per the
 * IAB ads.txt 1.1 format, storage, serving /ads.txt, and the AJAX endpoints.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

class Test_AIPS_Ads_Txt extends WP_UnitTestCase {

	/** @var int */
	private $admin_id;

	/** @var string */
	private $original_home;

	/** @var array */
	private $original_server;

	/** @var string[] Temp files to remove. */
	private $temp_files = array();

	public function setUp(): void {
		parent::setUp();
		delete_option( AIPS_Ads_Txt_Service::BODY_OPTION );
		delete_option( AIPS_Ads_Txt_Service::ENABLED_OPTION );
		AIPS_Config::get_instance()->flush_option_cache();

		$this->original_home   = get_option( 'home' );
		$this->original_server = $_SERVER;

		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
	}

	public function tearDown(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_SERVER  = $this->original_server;
		update_option( 'home', $this->original_home );
		foreach ( $this->temp_files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		AIPS_Config::get_instance()->flush_option_cache();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Run an AJAX handler with the given POST fields and decode its JSON.
	 *
	 * @param callable $handler Controller method.
	 * @param array    $post    POST fields (a valid nonce is added unless set).
	 * @return array|null
	 */
	private function call_ajax( callable $handler, array $post ) {
		$_POST    = array_merge( array( 'nonce' => wp_create_nonce( 'aips_ajax_nonce' ) ), $post );
		$_REQUEST = $_POST;

		ob_start();
		try {
			$handler();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected: wp_send_json() dies after printing.
		} catch ( WPAjaxDieStopException $e ) {
			// Expected for early exits.
		}
		$output = ob_get_clean();

		$_POST    = array();
		$_REQUEST = array();

		return json_decode( strtok( trim( $output ), "\r\n" ), true );
	}

	/**
	 * Codes of a list of issues.
	 *
	 * @param array[] $issues Errors or warnings.
	 * @return string[]
	 */
	private function codes( array $issues ) {
		return array_column( $issues, 'code' );
	}

	/**
	 * First issue with the given code.
	 *
	 * @param array[] $issues Errors or warnings.
	 * @param string  $code   Code.
	 * @return array|null
	 */
	private function find_issue( array $issues, $code ) {
		foreach ( $issues as $issue ) {
			if ( $issue['code'] === $code ) {
				return $issue;
			}
		}
		return null;
	}

	/**
	 * A body that passes validation.
	 *
	 * @return string
	 */
	private function valid_body() {
		return "# ads.txt for example.org\n"
			. "google.com, pub-1234567890, DIRECT, f08c47fec0942fa0\n"
			. "\n"
			. "appnexus.com, 1234, RESELLER # partner network\n"
			. "openx.com, 5678, DIRECT; extension-data\n"
			. "contact=ads@example.org\n"
			. "OWNERDOMAIN=example.org\n";
	}

	/**
	 * Service whose physical-file candidates are set by the test.
	 *
	 * @param string[] $paths Candidate paths.
	 * @return AIPS_Ads_Txt_Service
	 */
	private function service_with_candidates( array $paths ) {
		$service        = new class() extends AIPS_Ads_Txt_Service {
			/** @var string[] */
			public $paths = array();

			protected function get_physical_file_candidates(): array {
				return $this->paths;
			}
		};
		$service->paths = $paths;
		return $service;
	}

	// --- Parsing -------------------------------------------------------------------------

	public function test_parse_reads_records_comments_and_variables() {
		$parsed = ( new AIPS_Ads_Txt_Service() )->parse( $this->valid_body() );

		$this->assertCount( 7, $parsed );
		$this->assertSame( array( 'comment', 'record', 'blank', 'record', 'record', 'variable', 'variable' ), array_column( $parsed, 'type' ) );
		$this->assertSame( range( 1, 7 ), array_column( $parsed, 'line' ) );

		$this->assertSame( 'google.com', $parsed[1]['domain'] );
		$this->assertSame( 'pub-1234567890', $parsed[1]['publisher_id'] );
		$this->assertSame( 'DIRECT', $parsed[1]['relationship'] );
		$this->assertSame( 'f08c47fec0942fa0', $parsed[1]['cert_authority_id'] );

		$this->assertSame( 'RESELLER', $parsed[3]['relationship'], 'An inline comment is not part of the record.' );
		$this->assertSame( '', $parsed[3]['cert_authority_id'] );

		$this->assertSame( 'DIRECT', $parsed[4]['relationship'], 'Extension data after ";" is not part of the fields.' );
		$this->assertSame( 'extension-data', $parsed[4]['extension'] );

		$this->assertSame( 'CONTACT', $parsed[5]['name'], 'Variable names are case-insensitive.' );
		$this->assertSame( 'ads@example.org', $parsed[5]['value'] );
		$this->assertSame( 'OWNERDOMAIN', $parsed[6]['name'] );
	}

	public function test_valid_body_has_no_errors_and_counts_lines() {
		$result = ( new AIPS_Ads_Txt_Service() )->validate( $this->valid_body() );

		$this->assertTrue( $result['valid'] );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( array(), $result['warnings'] );
		$this->assertSame( 3, $result['stats']['records'] );
		$this->assertSame( 2, $result['stats']['direct'] );
		$this->assertSame( 1, $result['stats']['reseller'] );
		$this->assertSame( 2, $result['stats']['variables'] );
		$this->assertSame( 1, $result['stats']['comments'] );
	}

	public function test_relationship_is_case_insensitive() {
		$result = ( new AIPS_Ads_Txt_Service() )->validate( "google.com, pub-1, direct\nappnexus.com, 2, Reseller\n" );

		$this->assertTrue( $result['valid'] );
		$this->assertSame( 1, $result['stats']['direct'] );
		$this->assertSame( 1, $result['stats']['reseller'] );
	}

	public function test_invalid_relationship_is_an_error_on_its_line() {
		$result = ( new AIPS_Ads_Txt_Service() )->validate( "google.com, pub-1, DIRECT\nappnexus.com, 1234, PARTNER\n" );

		$this->assertFalse( $result['valid'] );
		$error = $this->find_issue( $result['errors'], 'invalid_relationship' );
		$this->assertNotNull( $error );
		$this->assertSame( 2, $error['line'] );
		$this->assertSame( 'appnexus.com, 1234, PARTNER', $error['content'] );
		$this->assertSame( 1, $result['stats']['records'], 'The bad line is not counted as a record.' );
	}

	public function test_missing_fields_are_an_error() {
		$service = new AIPS_Ads_Txt_Service();

		$two_fields = $service->validate( "google.com, pub-1\n" );
		$this->assertFalse( $two_fields['valid'] );
		$this->assertSame( array( 'missing_fields' ), $this->codes( $two_fields['errors'] ) );
		$this->assertSame( 1, $two_fields['errors'][0]['line'] );

		$empty_id = $service->validate( "# header\ngoogle.com, , DIRECT\n" );
		$this->assertSame( array( 'missing_fields' ), $this->codes( $empty_id['errors'] ) );
		$this->assertSame( 2, $empty_id['errors'][0]['line'] );
	}

	public function test_bad_domain_is_an_error() {
		$service = new AIPS_Ads_Txt_Service();

		foreach ( array( 'https://google.com', 'google.com/ads', 'google', '192.168.0.1', '-bad.com', 'bad_host.com' ) as $domain ) {
			$result = $service->validate( $domain . ", pub-1, DIRECT\n" );
			$this->assertSame( array( 'invalid_domain' ), $this->codes( $result['errors'] ), "{$domain} must be rejected." );
		}

		$this->assertTrue( $service->is_valid_domain( 'Google.COM' ) );
		$this->assertTrue( $service->is_valid_domain( 'ads.sub-domain.example.co.uk' ) );
	}

	public function test_variables_are_checked() {
		$service = new AIPS_Ads_Txt_Service();

		$unknown = $service->validate( "google.com, pub-1, DIRECT\nfoo=bar\n" );
		$this->assertTrue( $unknown['valid'], 'An unknown variable is only a warning.' );
		$this->assertSame( array( 'unknown_variable' ), $this->codes( $unknown['warnings'] ) );
		$this->assertSame( 2, $unknown['warnings'][0]['line'] );

		$empty = $service->validate( "google.com, pub-1, DIRECT\ncontact=\n" );
		$this->assertSame( array( 'empty_variable' ), $this->codes( $empty['errors'] ) );

		$bad_domain = $service->validate( "google.com, pub-1, DIRECT\nsubdomain=http://shop.example.org\n" );
		$this->assertSame( array( 'invalid_domain' ), $this->codes( $bad_domain['errors'] ) );

		$manager = $service->validate( "google.com, pub-1, DIRECT\nMANAGERDOMAIN=manager.example,US\nINVENTORYPARTNERDOMAIN=partner.example\n" );
		$this->assertTrue( $manager['valid'], 'MANAGERDOMAIN may carry a country code.' );
		$this->assertSame( array(), $manager['warnings'] );
	}

	public function test_duplicates_and_extra_fields_are_warnings() {
		$result = ( new AIPS_Ads_Txt_Service() )->validate(
			"google.com, pub-1, DIRECT\nGOOGLE.com, pub-1, direct\nappnexus.com, 2, RESELLER, abc123, extra\n"
		);

		$this->assertTrue( $result['valid'] );
		$duplicate = $this->find_issue( $result['warnings'], 'duplicate_record' );
		$this->assertSame( 2, $duplicate['line'] );
		$extra = $this->find_issue( $result['warnings'], 'extra_fields' );
		$this->assertSame( 3, $extra['line'] );
	}

	public function test_body_without_records_warns() {
		$service = new AIPS_Ads_Txt_Service();

		$only_comments = $service->validate( "# nothing yet\ncontact=ads@example.org\n" );
		$this->assertTrue( $only_comments['valid'] );
		$this->assertSame( array( 'no_records' ), $this->codes( $only_comments['warnings'] ) );
		$this->assertSame( 0, $only_comments['warnings'][0]['line'] );

		$empty = $service->validate( '' );
		$this->assertTrue( $empty['valid'] );
		$this->assertSame( array( 'empty' ), $this->codes( $empty['warnings'] ) );
	}

	public function test_crlf_bom_and_trailing_space_are_normalized() {
		$service    = new AIPS_Ads_Txt_Service();
		$normalized = $service->normalize( "\xEF\xBB\xBFgoogle.com, pub-1, DIRECT  \r\n\r\nappnexus.com, 2, RESELLER\rcontact=x@example.org\r\n\r\n" );

		$this->assertSame( "google.com, pub-1, DIRECT\n\nappnexus.com, 2, RESELLER\ncontact=x@example.org\n", $normalized );

		// Line numbers follow the normalized lines, whatever the original endings.
		$result = $service->validate( "google.com, pub-1, DIRECT\r\nbad.com, 1, NOPE\r\n" );
		$this->assertSame( 2, $result['errors'][0]['line'] );
		$this->assertSame( 'bad.com, 1, NOPE', $result['errors'][0]['content'], 'No stray carriage return in the reported line.' );

		$this->assertSame( '', $service->normalize( "\r\n  \r\n" ) );
	}

	public function test_size_cap_is_enforced() {
		$service = new AIPS_Ads_Txt_Service();
		$line    = "google.com, pub-1234567890, DIRECT\n";
		$body    = str_repeat( $line, (int) ceil( ( AIPS_Ads_Txt_Service::MAX_BYTES + 1 ) / strlen( $line ) ) );

		$result = $service->validate( $body );
		$this->assertFalse( $result['valid'] );
		$this->assertSame( array( 'too_large' ), $this->codes( $result['errors'] ) );
		$this->assertSame( 0, $result['errors'][0]['line'] );

		$saved = $service->save( $body, true );
		$this->assertFalse( $saved['saved'] );
		$this->assertSame( '', $service->get_body() );
		$this->assertFalse( $service->is_enabled() );

		$fits = str_repeat( $line, (int) floor( AIPS_Ads_Txt_Service::MAX_BYTES / strlen( $line ) ) );
		$this->assertTrue( $service->validate( $fits )['valid'], 'A body at the cap is accepted.' );
	}

	// --- Storage -------------------------------------------------------------------------

	public function test_save_and_get_round_trip_without_autoload() {
		$service = new AIPS_Ads_Txt_Service();
		$saved   = $service->save( "google.com, pub-1, DIRECT\r\nappnexus.com, 2, RESELLER", true );

		$this->assertTrue( $saved['saved'] );
		AIPS_Config::get_instance()->flush_option_cache();

		$fresh = new AIPS_Ads_Txt_Service();
		$this->assertSame( "google.com, pub-1, DIRECT\nappnexus.com, 2, RESELLER\n", $fresh->get_body() );
		$this->assertTrue( $fresh->is_enabled() );

		$alloptions = wp_load_alloptions();
		$this->assertArrayNotHasKey( AIPS_Ads_Txt_Service::BODY_OPTION, $alloptions, 'The body must not be autoloaded.' );
		$this->assertArrayNotHasKey( AIPS_Ads_Txt_Service::ENABLED_OPTION, $alloptions, 'The switch must not be autoloaded.' );

		$this->assertTrue( $fresh->save( "google.com, pub-1, DIRECT\nappnexus.com, 2, RESELLER\n", false )['saved'], 'Saving an unchanged body succeeds.' );
		$this->assertFalse( $fresh->is_enabled() );
	}

	public function test_save_refuses_hard_errors_and_keeps_the_previous_body() {
		$service = new AIPS_Ads_Txt_Service();
		$service->save( "google.com, pub-1, DIRECT\n", true );

		$result = $service->save( "google.com, pub-1, DIRECT\nappnexus.com, 2, MAYBE\n", false );

		$this->assertFalse( $result['saved'] );
		$this->assertSame( array( 'invalid_relationship' ), $this->codes( $result['validation']['errors'] ) );
		$this->assertSame( "google.com, pub-1, DIRECT\n", $service->get_body() );
		$this->assertTrue( $service->is_enabled(), 'A refused save leaves the switch alone.' );
	}

	public function test_save_stores_a_body_with_warnings() {
		$service = new AIPS_Ads_Txt_Service();
		$result  = $service->save( "google.com, pub-1, DIRECT\nfoo=bar\n", true );

		$this->assertTrue( $result['saved'] );
		$this->assertSame( array( 'unknown_variable' ), $this->codes( $result['validation']['warnings'] ) );
		$this->assertSame( "google.com, pub-1, DIRECT\nfoo=bar\n", $service->get_body() );
	}

	// --- Serving -------------------------------------------------------------------------

	public function test_nothing_is_served_by_default() {
		$service = new AIPS_Ads_Txt_Service();

		$this->assertFalse( $service->is_enabled(), 'Serving is off until the admin turns it on.' );
		$this->assertNull( $service->build_response() );

		$service->save( "google.com, pub-1, DIRECT\n", false );
		$this->assertNull( $service->build_response(), 'A saved body is not served while the switch is off.' );
	}

	public function test_enabled_serves_the_exact_body_as_plain_text() {
		$service = new AIPS_Ads_Txt_Service();
		$service->save( $this->valid_body(), true );

		$response = $service->build_response();

		$this->assertIsArray( $response );
		$this->assertSame( 200, $response['status'] );
		$this->assertSame( 'text/plain; charset=utf-8', $response['headers']['Content-Type'] );
		$this->assertSame( 'public, max-age=300', $response['headers']['Cache-Control'] );
		$this->assertSame( 'nosniff', $response['headers']['X-Content-Type-Options'] );
		$this->assertSame( $this->valid_body(), $response['body'] );
		$this->assertSame( (string) strlen( $this->valid_body() ), $response['headers']['Content-Length'] );
	}

	public function test_enabled_with_an_empty_body_serves_nothing() {
		$service = new AIPS_Ads_Txt_Service();
		$service->save( '', true );

		$this->assertTrue( $service->is_enabled() );
		$this->assertNull( $service->build_response(), 'An empty 200 would mean "no authorized sellers"; let WordPress 404 instead.' );
		$this->assertFalse( $service->get_state()['is_serving'] );
	}

	public function test_request_matching_is_exact() {
		$service = new AIPS_Ads_Txt_Service();

		$this->assertTrue( $service->is_ads_txt_request( '/ads.txt', 'GET' ) );
		$this->assertTrue( $service->is_ads_txt_request( '/ads.txt?ver=2', 'GET' ) );
		$this->assertTrue( $service->is_ads_txt_request( '/ads.txt', 'HEAD' ) );
		$this->assertFalse( $service->is_ads_txt_request( '/ads.txt', 'POST' ) );
		$this->assertFalse( $service->is_ads_txt_request( '/ads.txt/', 'GET' ) );
		$this->assertFalse( $service->is_ads_txt_request( '/ADS.TXT', 'GET' ) );
		$this->assertFalse( $service->is_ads_txt_request( '/app-ads.txt', 'GET' ) );
		$this->assertFalse( $service->is_ads_txt_request( '/blog/ads.txt', 'GET' ) );
		$this->assertFalse( $service->is_ads_txt_request( '/', 'GET' ) );
	}

	public function test_maybe_serve_outputs_the_body_only_for_ads_txt() {
		$service = new class() extends AIPS_Ads_Txt_Service {
			/** @var int */
			public $finished = 0;

			protected function finish_request(): void {
				$this->finished++;
			}
		};
		$service->save( "google.com, pub-1, DIRECT\n", true );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/some-post/';
		ob_start();
		$service->maybe_serve();
		$this->assertSame( '', ob_get_clean() );
		$this->assertSame( 0, $service->finished );

		$_SERVER['REQUEST_URI'] = '/ads.txt';
		ob_start();
		$service->maybe_serve();
		$this->assertSame( "google.com, pub-1, DIRECT\n", ob_get_clean() );
		$this->assertSame( 1, $service->finished );

		$_SERVER['REQUEST_METHOD'] = 'HEAD';
		ob_start();
		$service->maybe_serve();
		$this->assertSame( '', ob_get_clean(), 'HEAD gets headers only.' );
		$this->assertSame( 2, $service->finished );
	}

	public function test_register_frontend_hooks_parse_request_early() {
		$service = new AIPS_Ads_Txt_Service();
		$service->register_frontend();

		$this->assertSame( 1, has_action( 'parse_request', array( $service, 'maybe_serve' ) ) );
		remove_action( 'parse_request', array( $service, 'maybe_serve' ), 1 );
	}

	public function test_subdirectory_install_is_flagged_and_not_served() {
		$service = new AIPS_Ads_Txt_Service();
		$service->save( "google.com, pub-1, DIRECT\n", true );

		$this->assertTrue( $service->is_served_at_root() );
		$this->assertSame( 'http://example.org/ads.txt', $service->get_public_url() );

		update_option( 'home', 'http://example.org/blog' );

		$this->assertFalse( $service->is_served_at_root() );
		$this->assertNull( $service->build_response() );
		$this->assertSame( 'http://example.org/ads.txt', $service->get_public_url(), 'Crawlers fetch the domain root, not the subdirectory.' );

		$state = $service->get_state();
		$this->assertFalse( $state['served_at_root'] );
		$this->assertFalse( $state['is_serving'] );
	}

	public function test_physical_file_is_detected() {
		$file               = tempnam( sys_get_temp_dir(), 'aips-ads-txt' );
		$this->temp_files[] = $file;
		file_put_contents( $file, "google.com, pub-9, DIRECT\n" );

		$missing = $this->service_with_candidates( array( $file . '-missing' ) );
		$this->assertFalse( $missing->physical_file_exists() );

		$present = $this->service_with_candidates( array( $file . '-missing', $file ) );
		$present->save( "google.com, pub-1, DIRECT\n", true );
		$this->assertTrue( $present->physical_file_exists() );

		$state = $present->get_state();
		$this->assertTrue( $state['physical_file_exists'] );
		$this->assertFalse( $state['is_serving'], 'The web server answers before WordPress when a real file exists.' );
	}

	// --- AJAX ----------------------------------------------------------------------------

	public function test_ajax_get_returns_state() {
		( new AIPS_Ads_Txt_Service() )->save( "google.com, pub-1, DIRECT\n", true );

		$controller = new AIPS_Ads_Txt_Controller( $this->service_with_candidates( array() ) );
		$response   = $this->call_ajax( array( $controller, 'ajax_get' ), array() );

		$this->assertTrue( $response['success'] );
		$data = $response['data'];
		$this->assertSame( "google.com, pub-1, DIRECT\n", $data['body'] );
		$this->assertTrue( $data['enabled'] );
		$this->assertTrue( $data['validation']['valid'] );
		$this->assertSame( 'http://example.org/ads.txt', $data['public_url'] );
		$this->assertFalse( $data['physical_file_exists'] );
		$this->assertTrue( $data['served_at_root'] );
		$this->assertTrue( $data['is_serving'] );
		$this->assertSame( AIPS_Ads_Txt_Service::MAX_BYTES, $data['max_bytes'] );
	}

	public function test_ajax_save_stores_body_and_switch() {
		$controller = new AIPS_Ads_Txt_Controller();
		$response   = $this->call_ajax( array( $controller, 'ajax_save' ), array(
			'body'    => "google.com, pub-1, DIRECT\r\nfoo=bar",
			'enabled' => 'true',
		) );

		$this->assertTrue( $response['success'] );
		$this->assertSame( "google.com, pub-1, DIRECT\nfoo=bar\n", $response['data']['body'] );
		$this->assertTrue( $response['data']['enabled'] );
		$this->assertSame( array( 'unknown_variable' ), $this->codes( $response['data']['validation']['warnings'] ) );

		AIPS_Config::get_instance()->flush_option_cache();
		$service = new AIPS_Ads_Txt_Service();
		$this->assertSame( "google.com, pub-1, DIRECT\nfoo=bar\n", $service->get_body() );
		$this->assertTrue( $service->is_enabled() );
	}

	public function test_ajax_save_parses_false_string_as_off() {
		( new AIPS_Ads_Txt_Service() )->save( "google.com, pub-1, DIRECT\n", true );

		$controller = new AIPS_Ads_Txt_Controller();
		$response   = $this->call_ajax( array( $controller, 'ajax_save' ), array(
			'body'    => "google.com, pub-1, DIRECT\n",
			'enabled' => 'false',
		) );

		$this->assertTrue( $response['success'] );
		$this->assertFalse( $response['data']['enabled'] );
		AIPS_Config::get_instance()->flush_option_cache();
		$this->assertFalse( ( new AIPS_Ads_Txt_Service() )->is_enabled() );
	}

	public function test_ajax_save_refuses_hard_errors_with_line_details() {
		$controller = new AIPS_Ads_Txt_Controller();
		$response   = $this->call_ajax( array( $controller, 'ajax_save' ), array(
			'body'    => "google.com, pub-1, DIRECT\ngoogle.com pub-2 DIRECT\n",
			'enabled' => '1',
		) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'invalid_ads_txt', $response['data']['code'] );
		$this->assertSame( 'missing_fields', $response['data']['validation']['errors'][0]['code'] );
		$this->assertSame( 2, $response['data']['validation']['errors'][0]['line'] );

		$service = new AIPS_Ads_Txt_Service();
		$this->assertSame( '', $service->get_body() );
		$this->assertFalse( $service->is_enabled() );
	}

	public function test_ajax_save_requires_a_body() {
		$controller = new AIPS_Ads_Txt_Controller();
		$response   = $this->call_ajax( array( $controller, 'ajax_save' ), array( 'enabled' => '1' ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'invalid_request', $response['data']['code'] );
		$this->assertFalse( ( new AIPS_Ads_Txt_Service() )->is_enabled() );
	}

	public function test_ajax_validate_does_not_store() {
		$controller = new AIPS_Ads_Txt_Controller();
		$response   = $this->call_ajax( array( $controller, 'ajax_validate' ), array(
			'body' => "google.com, pub-1, DIRECT\nappnexus.com, 2, PARTNER\n",
		) );

		$this->assertTrue( $response['success'] );
		$this->assertFalse( $response['data']['validation']['valid'] );
		$this->assertSame( 2, $response['data']['validation']['errors'][0]['line'] );
		$this->assertSame( '', ( new AIPS_Ads_Txt_Service() )->get_body() );
	}

	public function test_ajax_save_rejects_an_invalid_nonce() {
		$controller = new AIPS_Ads_Txt_Controller();
		$response   = $this->call_ajax( array( $controller, 'ajax_save' ), array(
			'nonce'   => 'not-a-nonce',
			'body'    => "google.com, pub-1, DIRECT\n",
			'enabled' => '1',
		) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'invalid_nonce', $response['data']['code'] );
		$this->assertSame( '', ( new AIPS_Ads_Txt_Service() )->get_body() );
		$this->assertFalse( ( new AIPS_Ads_Txt_Service() )->is_enabled() );
	}

	public function test_ajax_endpoints_reject_users_without_manage_options() {
		( new AIPS_Ads_Txt_Service() )->save( "google.com, pub-1, DIRECT\n", false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$controller = new AIPS_Ads_Txt_Controller();

		$get = $this->call_ajax( array( $controller, 'ajax_get' ), array() );
		$this->assertFalse( $get['success'] );
		$this->assertSame( 'permission_denied', $get['data']['code'] );
		$this->assertArrayNotHasKey( 'body', (array) $get['data'] );

		$save = $this->call_ajax( array( $controller, 'ajax_save' ), array(
			'body'    => "evil.com, 1, DIRECT\n",
			'enabled' => '1',
		) );
		$this->assertFalse( $save['success'] );
		$this->assertSame( 'permission_denied', $save['data']['code'] );

		$validate = $this->call_ajax( array( $controller, 'ajax_validate' ), array( 'body' => "google.com, pub-1, DIRECT\n" ) );
		$this->assertFalse( $validate['success'] );
		$this->assertSame( 'permission_denied', $validate['data']['code'] );

		AIPS_Config::get_instance()->flush_option_cache();
		$service = new AIPS_Ads_Txt_Service();
		$this->assertSame( "google.com, pub-1, DIRECT\n", $service->get_body() );
		$this->assertFalse( $service->is_enabled() );
	}

	public function test_ajax_actions_are_registered() {
		foreach ( array( 'aips_ads_txt_get', 'aips_ads_txt_save', 'aips_ads_txt_validate' ) as $action ) {
			$this->assertSame( 'AIPS_Ads_Txt_Controller', AIPS_Ajax_Registry::get_controller_for( $action ) );
		}
	}
}

<?php
require_once dirname(__DIR__) . '/tools/bench/bootstrap.php';

class Test_AIPS_Bench_HTTP_Transport extends WP_UnitTestCase {
	public function test_normalizes_successful_json_response() {
		$transport = new AIPS_Bench_Http_Transport(static function () { return array('response' => array('code' => 200), 'body' => '{"text":"ok"}'); });
		$result = $transport->request('http://127.0.0.1:1/mock', array('prompt' => 'fixture'), 2);
		$this->assertTrue($result['ok']);
		$this->assertSame('ok', $result['data']['text']);
	}

	public function test_classifies_malformed_and_server_responses() {
		$malformed = new AIPS_Bench_Http_Transport(static function () { return array('response' => array('code' => 200), 'body' => 'nope'); });
		$this->assertSame('empty_response', $malformed->request('http://127.0.0.1:1/mock', array(), 2)['error_code']);
		$server = new AIPS_Bench_Http_Transport(static function () { return array('response' => array('code' => 503), 'body' => '{}'); });
		$this->assertSame('server_error', $server->request('http://127.0.0.1:1/mock', array(), 2)['error_code']);
	}

	public function test_normalizes_timeout_transport_errors() {
		$transport = new AIPS_Bench_Http_Transport(static function () { return new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 2000 milliseconds'); });
		$this->assertSame('timeout', $transport->request('http://127.0.0.1:1/mock', array(), 2)['error_code']);
	}
}

<?php
/**
 * Tests for AIPS_Request_Terminator.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Request_Terminator extends WP_UnitTestCase {

	public function test_terminate_throws_with_context_when_termination_is_turned_off() {
		// tests/bootstrap.php turns termination off for the whole suite.
		$this->assertFalse(apply_filters('aips_terminate_request', true, 'probe'));

		try {
			AIPS_Request_Terminator::terminate('export_csv');
			$this->fail('Expected AIPS_Request_Terminated_Exception.');
		} catch (AIPS_Request_Terminated_Exception $e) {
			$this->assertSame('export_csv', $e->get_context());
			$this->assertSame('Request terminated: export_csv.', $e->getMessage());
		}
	}

	public function test_exception_without_context_has_a_plain_message() {
		$e = new AIPS_Request_Terminated_Exception();

		$this->assertSame('', $e->get_context());
		$this->assertSame('Request terminated.', $e->getMessage());
	}

	public function test_filter_receives_the_context() {
		$seen = null;
		$spy  = static function ($terminate, $context) use (&$seen) {
			$seen = $context;
			return false;
		};
		add_filter('aips_terminate_request', $spy, 20, 2);

		try {
			AIPS_Request_Terminator::terminate('redirect_to_hub');
		} catch (AIPS_Request_Terminated_Exception $e) {
			// Expected.
		} finally {
			remove_filter('aips_terminate_request', $spy, 20);
		}

		$this->assertSame('redirect_to_hub', $seen);
	}
}

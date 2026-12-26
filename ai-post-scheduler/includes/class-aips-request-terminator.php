<?php
/**
 * Request Terminator
 *
 * Ends the PHP request after a file download, export or redirect has sent
 * its output. Calling exit directly would also end the PHPUnit process, so
 * these code paths could never be tested. Tests turn termination off with
 * the `aips_terminate_request` filter and receive an
 * AIPS_Request_Terminated_Exception instead.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Request_Terminator
 */
final class AIPS_Request_Terminator {

	/**
	 * End the request.
	 *
	 * @param string $context Short label for what is ending the request
	 *                        (for example 'export_csv' or 'redirect').
	 * @return void
	 * @throws AIPS_Request_Terminated_Exception When termination is turned off.
	 */
	public static function terminate(string $context = ''): void {
		/**
		 * Whether to end the request with exit.
		 *
		 * The test suite returns false so the code after an export or
		 * redirect can be tested. Production code should not change this.
		 *
		 * @param bool   $terminate Default true.
		 * @param string $context   What is ending the request.
		 */
		if (!apply_filters('aips_terminate_request', true, $context)) {
			throw new AIPS_Request_Terminated_Exception($context);
		}

		exit; // @codeCoverageIgnore
	}
}

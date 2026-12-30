<?php
/**
 * Request Terminated Exception
 *
 * Thrown by AIPS_Request_Terminator::terminate() in place of exit when the
 * `aips_terminate_request` filter turns termination off (the test suite).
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
 * Class AIPS_Request_Terminated_Exception
 */
class AIPS_Request_Terminated_Exception extends RuntimeException {

	/**
	 * What ended the request.
	 *
	 * @var string
	 */
	private $context;

	/**
	 * @param string $context What ended the request.
	 */
	public function __construct(string $context = '') {
		$this->context = $context;
		parent::__construct('Request terminated' . ('' !== $context ? ': ' . $context : '') . '.');
	}

	/**
	 * What ended the request.
	 *
	 * @return string
	 */
	public function get_context(): string {
		return $this->context;
	}
}

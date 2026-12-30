<?php
/**
 * AIPS Job Type Lock — lets one request at a time open a job of a type.
 *
 * Some job types may have only one open job, because two would do the same
 * items twice. Starting, resuming or retrying one first looks for open jobs and
 * then writes. This lock covers both steps, so two requests that arrive at the
 * same moment cannot both find none.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.2
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Job_Type_Lock {

	/** Seconds to wait for another request before giving up. */
	const WAIT_SECONDS = 3;

	/** Expiry in seconds where the database has no connection locks. */
	const TTL = 60;

	/**
	 * Check for open jobs and write while holding the lock.
	 *
	 * The callback must return instead of ending the request, and must not call
	 * run() for the same type.
	 *
	 * @param string   $job_type Job type slug.
	 * @param callable $callback Work to run.
	 * @return mixed What the callback returns, or a WP_Error when another request holds the lock.
	 */
	public static function run( string $job_type, callable $callback ) {
		$key = self::get_key( $job_type );
		if ( ! AIPS_Lock::acquire_connection( $key, self::WAIT_SECONDS, self::TTL ) ) {
			return new WP_Error( 'aips_job_type_busy', __( 'Another request is starting or resuming a job of this type. Try again in a moment.', 'ai-post-scheduler' ) );
		}

		try {
			return $callback();
		} finally {
			AIPS_Lock::release_connection( $key );
		}
	}

	/**
	 * @param string $job_type Job type slug.
	 * @return string Lock name. Locks are server-wide, so it differs per site.
	 */
	public static function get_key( string $job_type ): string {
		return 'aips-job-type-' . md5( DB_NAME . ':' . ( new AIPS_Job_Repository() )->get_table_name() . ':' . $job_type );
	}
}

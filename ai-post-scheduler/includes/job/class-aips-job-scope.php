<?php
/**
 * AIPS Job Scope — the background job whose slice is running in this request.
 *
 * AIPS_Job_Manager sets it around every slice, and so do the two services whose
 * batches run on their own cron hook: AIPS_Schedule_Generation_Service and
 * AIPS_Autolink_Run_Service. AIPS_History_Repository reads it when a history
 * record is created. That links everything a slice generates to its job,
 * without passing the job ID through every generator.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.2
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Job_Scope {

	/** @var string Current job ID, or '' outside a job. */
	private static $job_id = '';

	/**
	 * @return string Current job ID, or '' outside a job.
	 */
	public static function get(): string {
		return self::$job_id;
	}

	/**
	 * Run a callable with a job as the current one, then restore the previous one.
	 *
	 * @param string   $job_id   Job ID; '' runs the callable outside any job.
	 * @param callable $callback Work to run.
	 * @return mixed Whatever the callable returns.
	 */
	public static function run( string $job_id, callable $callback ) {
		$previous     = self::$job_id;
		self::$job_id = $job_id;

		try {
			return $callback();
		} finally {
			self::$job_id = $previous;
		}
	}
}

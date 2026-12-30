<?php
/**
 * AIPS AI Job Pacer — keeps a minimum gap between background jobs that call the AI provider.
 *
 * All AI-backed background work shares one lease. A worker takes it before a slice
 * and, when the slice ends, leaves it behind stamped with the end time. The next AI
 * slice, from any job, may only take it once the configured delay has passed.
 *
 * @package AI_Post_Scheduler
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_AI_Job_Pacer {

	/** Option holding the shared lease. */
	const LEASE_OPTION = 'aips_ai_job_pacing_lease';

	/** Seconds after which a slice that never finished stops blocking other jobs. */
	const ABANDONED_SECONDS = 300;

	/** Shortest wait before checking again on a slice that is still running. */
	const MIN_RECHECK_SECONDS = 15;

	/** @var AIPS_Lock_Repository */
	private $repository;

	/** @var array|null Lease held by this instance. */
	private $lease = null;

	/**
	 * @param AIPS_Lock_Repository|null $repository Lease storage.
	 */
	public function __construct( ?AIPS_Lock_Repository $repository = null ) {
		$this->repository = $repository ?: new AIPS_Lock_Repository();
	}

	/**
	 * Try to start an AI slice.
	 *
	 * @return int 0 when the slice may run now, otherwise the seconds to wait.
	 */
	public function begin(): int {
		$delay = AIPS_Config::get_instance()->get_ai_job_delay_seconds();
		if ( $delay <= 0 ) {
			return 0;
		}

		$now      = AIPS_DateTime::now()->timestamp();
		$existing = $this->repository->get( self::LEASE_OPTION );
		$wait     = null === $existing ? 0 : $this->seconds_until_free( $existing, $delay, $now );
		if ( $wait > 0 ) {
			return $wait;
		}

		$lease = array(
			'token'      => wp_generate_uuid4(),
			'started_at' => $now,
			'ended_at'   => 0,
		);
		$taken = null === $existing
			? $this->repository->insert( self::LEASE_OPTION, $lease )
			: $this->repository->replace_if_matches( self::LEASE_OPTION, $existing, $lease );
		if ( ! $taken ) {
			// Another worker took the lease first.
			return max( $delay, self::MIN_RECHECK_SECONDS );
		}

		$this->lease = $lease;
		return 0;
	}

	/**
	 * Mark the slice started by begin() as finished; the delay counts from now.
	 *
	 * Does nothing when begin() took no lease, or when another worker has since
	 * replaced a lease that looked abandoned.
	 *
	 * @return void
	 */
	public function end(): void {
		if ( null === $this->lease ) {
			return;
		}

		$finished             = $this->lease;
		$finished['ended_at'] = AIPS_DateTime::now()->timestamp();
		$this->repository->replace_if_matches( self::LEASE_OPTION, $this->lease, $finished );
		$this->lease = null;
	}

	/**
	 * Delay before a job's own next slice.
	 *
	 * One second longer than the gap itself, so jobs that were already waiting for
	 * the gap to end run first and a long job cannot starve the others.
	 *
	 * @param int $planned Delay the job would use without pacing.
	 * @return int
	 */
	public function next_slice_delay( int $planned ): int {
		$delay = AIPS_Config::get_instance()->get_ai_job_delay_seconds();
		return $delay > 0 ? max( $planned, $delay + 1 ) : $planned;
	}

	/**
	 * Seconds until a stored lease allows the next slice.
	 *
	 * Only event times are stored, so a changed setting applies at once.
	 *
	 * @param array $lease Stored lease.
	 * @param int   $delay Configured gap in seconds.
	 * @param int   $now   Current timestamp.
	 * @return int 0 when free.
	 */
	private function seconds_until_free( array $lease, int $delay, int $now ): int {
		$ended_at = isset( $lease['ended_at'] ) ? (int) $lease['ended_at'] : 0;
		if ( $ended_at > 0 ) {
			return min( $delay, max( 0, $ended_at + $delay - $now ) );
		}

		$started_at = isset( $lease['started_at'] ) ? (int) $lease['started_at'] : 0;
		$remaining  = $started_at + max( self::ABANDONED_SECONDS, $delay ) - $now;
		return $remaining > 0 ? min( $remaining, max( $delay, self::MIN_RECHECK_SECONDS ) ) : 0;
	}
}

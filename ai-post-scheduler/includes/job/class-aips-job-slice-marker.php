<?php
/**
 * AIPS Job Slice Marker — says in the job's own row that a slice is running.
 *
 * The slice lock belongs to the database connection, so it is lost when that
 * connection drops during a long AI call. This marker stays, and a resumed job
 * waits for it. A slice that was killed cannot clear its marker, so it expires.
 *
 * The stored value is the expiry time, and it also identifies the owner: every
 * change requires the value this slice wrote last. A slice whose marker was
 * taken over must stop, because another one is working on the same items.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Job_Slice_Marker {

	/** @var AIPS_Job_Repository */
	private $repository;

	/** @var string */
	private $job_id;

	/** @var int Seconds without a refresh after which the marker expires. */
	private $ttl;

	/** @var int Value this slice wrote last; 0 when it holds no marker. */
	private $until = 0;

	/** @var bool */
	private $lost = false;

	/**
	 * @param AIPS_Job_Repository $repository Job repository.
	 * @param string              $job_id     Job ID.
	 * @param int                 $ttl        Must be longer than the slowest single item.
	 */
	public function __construct( AIPS_Job_Repository $repository, string $job_id, int $ttl ) {
		$this->repository = $repository;
		$this->job_id     = $job_id;
		$this->ttl        = max( 1, $ttl );
	}

	/**
	 * Mark the job as being worked on.
	 *
	 * Without the column (the upgrade has not finished) or after a database
	 * error the slice still runs, protected by the connection lock alone.
	 *
	 * @return bool False when another slice's marker has not expired.
	 */
	public function take(): bool {
		if ( ! AIPS_Job_Repository::has_link_columns() ) {
			return true;
		}

		$now   = AIPS_DateTime::now()->timestamp();
		$until = $now + $this->ttl;
		$taken = $this->repository->take_slice_marker( $this->job_id, $until, $now );
		if ( false === $taken ) {
			( new AIPS_Logger() )->log( sprintf( 'Could not mark the running slice of job %s; only the connection lock protects it.', $this->job_id ), 'warning' );
			return true;
		}

		$this->until = $taken > 0 ? $until : 0;

		return $taken > 0;
	}

	/**
	 * Postpone the expiry. Call it between items.
	 *
	 * @return bool False when another slice has taken over.
	 */
	public function refresh(): bool {
		$until = AIPS_DateTime::now()->timestamp() + $this->ttl;
		if ( $this->lost || 0 === $this->until || $until <= $this->until ) {
			return ! $this->lost;
		}

		$moved = $this->repository->move_slice_marker( $this->job_id, $this->until, $until );
		if ( 0 === $moved ) {
			$this->lost = true;
			( new AIPS_Logger() )->log( sprintf( 'Another slice of job %s has taken over; this one stops.', $this->job_id ), 'warning' );
		} elseif ( $moved > 0 ) {
			$this->until = $until;
		}

		return ! $this->lost;
	}

	/**
	 * Whether another slice has taken over.
	 *
	 * @return bool
	 */
	public function is_lost(): bool {
		return $this->lost;
	}

	/**
	 * Clear the marker, unless it belongs to another slice by now.
	 *
	 * @return void
	 */
	public function release(): void {
		if ( $this->until > 0 && ! $this->lost ) {
			$this->repository->move_slice_marker( $this->job_id, $this->until, 0 );
		}
		$this->until = 0;
	}
}

<?php
/**
 * Due-queue and claim-first lock collaborator for AIPS_Schedule_Generation_Service.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Schedule_Due_Queue_Service {

	/** @var AIPS_Schedule_Repository_Interface */
	private $repository;

	/** @var AIPS_Interval_Calculator */
	private $interval_calculator;

	/** @var AIPS_Logger_Interface */
	private $logger;

	/** @var AIPS_Generation_Execution_Runner */
	private $runner;

	/** @var AIPS_Schedule_Run_Executor */
	private $run_executor;

	/** @var AIPS_Schedule_Batch_Slice_Service */
	private $batch_slice;


	public function __construct(
		$repository,
		$interval_calculator,
		$logger,
		$runner,
		AIPS_Schedule_Run_Executor $run_executor,
		AIPS_Schedule_Batch_Slice_Service $batch_slice
	) {
		$this->repository          = $repository;
		$this->interval_calculator = $interval_calculator;
		$this->logger              = $logger;
		$this->runner              = $runner;
		$this->run_executor        = $run_executor;
		$this->batch_slice         = $batch_slice;
	}

	public function set_repository( $repository ) {
		$this->repository = $repository;
	}

	public function set_runner( $runner ) {
		$this->runner = $runner;
	}

	/**
	 * Process scheduled posts that are due.
	 *
	 * @return void
	 */
	public function process_due_schedules(): void {
		$this->logger->log( 'Starting scheduled post generation', 'info' );

		// The fetch limit must not be tied to the large-batch threshold (5), or a backlog of
		// due schedules would drain only a handful per tick and starve slower frequencies.
		$due_limit = max( 1, (int) apply_filters( 'aips_due_schedule_fetch_limit', 25 ) );
		$due_schedules = $this->repository->get_due_schedules( AIPS_DateTime::now()->timestamp(), $due_limit );

		if ( empty( $due_schedules ) ) {
			$this->logger->log( 'No scheduled posts due', 'info' );
			return;
		}

		// Skip schedules that already have an open generation job queued before picking
		// the inline schedule, preventing inline/async overlap across cron ticks.
		$open_ids = array();
		try {
			foreach ( AIPS_Container::get_instance()->get_job_repository()->get_open_jobs( AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION ) as $open_job ) {
				$p = $open_job->get_payload();
				if ( ! empty( $p['schedule_id'] ) ) {
					$open_ids[ (int) $p['schedule_id'] ] = true;
				}
			}
		} catch ( Throwable $e ) {
			$this->logger->log( 'Failed to query open schedule jobs: ' . $e->getMessage(), 'warning' );
		}

		$due_schedules = array_values( array_filter( $due_schedules, function ( $sched ) use ( $open_ids ) {
			return empty( $open_ids[ (int) $sched->schedule_id ] );
		} ) );

		if ( empty( $due_schedules ) ) {
			return;
		}

		$first_schedule  = array_shift( $due_schedules );
		$stagger_seconds = max( 0, (int) apply_filters( 'aips_due_schedule_stagger_seconds', 30 ) );

		if ( ! empty( $due_schedules ) ) {
			try {
				$job_manager = AIPS_Container::get_instance()->get_job_manager();
				$due_items   = array();
				foreach ( $due_schedules as $sched ) {
					$due_items[] = array(
						'schedule_id' => (int) $sched->schedule_id,
					);
				}

				if ( ! empty( $due_items ) ) {
					$job_manager->dispatch_staggered(
						AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION,
						$due_items,
						array(
							'interval_seconds' => $stagger_seconds,
							'start_delay'      => $stagger_seconds,
						)
					);
				}
			} catch ( Throwable $e ) {
				$this->logger->log( 'Failed to dispatch staggered schedules: ' . $e->getMessage(), 'error' );
			}
		}

		if ( $first_schedule ) {
			$this->execute_schedule_with_lock( $first_schedule );
		}
	}
	/**
	 * Run one schedule queued by process_due_schedules() or by a yielded batch.
	 *
	 * @param int $schedule_id Schedule ID.
	 * @return void
	 */
	public function process_queued_due_schedule( $schedule_id ): void {
		$schedule = $this->repository->get_due_schedule_by_id( (int) $schedule_id );

		if ( ! $schedule ) {
			$this->logger->log(
				sprintf( 'Queued schedule %d is no longer due (already claimed, rescheduled, or inactive); skipping.', (int) $schedule_id ),
				'info'
			);
			return;
		}

		$this->execute_schedule_with_lock( $schedule );
	}
	/**
	 * Execute a schedule with claim-first locking.
	 *
	 * @param object $schedule Schedule object.
	 * @return mixed
	 */
	public function execute_schedule_with_lock( $schedule ) {
		$execution_result = null;

		$this->runner->run(
			function() use ( $schedule, &$execution_result ) {
				$original_next_run = $schedule->next_run;
				$run_state         = $this->batch_slice->get_decoded_run_state( $schedule );

				if (
					isset( $run_state['status'], $run_state['resume_next_run'] )
					&& AIPS_Schedule_Generation_Service::RUN_STATE_YIELDED === $run_state['status']
					&& (int) $run_state['resume_next_run'] > (int) $original_next_run
				) {
					$new_next_run = (int) $run_state['resume_next_run'];
				} elseif ( 'once' === $schedule->frequency ) {
					$new_next_run = AIPS_DateTime::now()->addSeconds( HOUR_IN_SECONDS )->timestamp();
				} else {
					$new_next_run = $this->interval_calculator->calculate_next_run(
						$schedule->frequency,
						$original_next_run
					);
				}

				$lock_result = $this->repository->claim_due_schedule(
					(int) $schedule->schedule_id,
					(int) $original_next_run,
					(int) $new_next_run
				);

				if ( false === $lock_result ) {
					$this->logger->log(
						'Schedule ' . $schedule->schedule_id . ' was already claimed by another worker; skipping duplicate execution.',
						'info',
						array(
							'expected_next_run'  => (int) $original_next_run,
							'attempted_next_run' => (int) $new_next_run,
						)
					);
					return;
				}

				$this->logger->log(
					'Claimed schedule ' . $schedule->schedule_id . ' for execution.',
					'info',
					array(
						'expected_next_run' => (int) $original_next_run,
						'new_next_run'      => (int) $new_next_run,
						'frequency'         => $schedule->frequency,
					)
				);

				$schedule->claimed_next_run = (int) $new_next_run;
				$execution_result = $this->run_executor->execute_schedule_logic( $schedule, false, null, true, null );
			},
			'schedule_execution',
			array( 'schedule_id' => $schedule->schedule_id ),
			function( \Throwable $e, $correlation_id ) use ( $schedule ) {
				do_action( 'aips_system_error', array(
					'title'          => __( 'Schedule processing exception', 'ai-post-scheduler' ),
					'message'        => sprintf(
						/* translators: 1: schedule ID, 2: error message */
						__( 'Schedule %1$d encountered an unexpected error: %2$s', 'ai-post-scheduler' ),
						$schedule->schedule_id,
						$e->getMessage()
					),
					'source'         => 'schedule_processor',
					'correlation_id' => $correlation_id,
					'error_code'     => 'schedule_exception',
					'error_data'     => array(
						'schedule_id' => $schedule->schedule_id,
						'file'        => $e->getFile(),
						'line'        => $e->getLine(),
					),
				) );
			}
		);

		return $execution_result;
	}

}

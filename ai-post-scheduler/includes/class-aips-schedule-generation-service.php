<?php
/**
 * Schedule Generation Service
 *
 * Owns the execution of scheduled post generations, claim-first locking,
 * budget-aware resumable batch processing, and integration with AIPS_Job_Manager.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Schedule_Generation_Service {

	/**
	 * @var AIPS_Schedule_Repository_Interface
	 */
	private $repository;

	/**
	 * @var AIPS_Template_Repository
	 */
	private $template_repository;

	/**
	 * @var AIPS_Generator
	 */
	private $generator;

	/**
	 * @var AIPS_History_Service_Interface
	 */
	private $history_service;

	/**
	 * @var AIPS_History_Repository_Interface
	 */
	private $history_repository;

	/**
	 * @var AIPS_Interval_Calculator
	 */
	private $interval_calculator;

	/**
	 * @var AIPS_Template_Type_Selector
	 */
	private $template_type_selector;

	/**
	 * @var AIPS_Logger_Interface
	 */
	private $logger;

	/**
	 * @var AIPS_Generation_Execution_Runner
	 */
	private $runner;

	/**
	 * @var AIPS_Schedule_Result_Handler
	 */
	private $result_handler;

	/**
	 * @var AIPS_Cron_Manager
	 */
	private $cron_manager;

	/**
	 * @var AIPS_Batch_Queue_Service|null Lazy-loaded batch queue service.
	 */
	private $batch_queue_service;

	/**
	 * @var AIPS_Resilience_Service|null Lazy-loaded resilience service.
	 */
	private $resilience_service;

	/**
	 * @var AIPS_Post_Generation_Limiter|null Lazy-loaded post generation limiter.
	 */
	private $post_generation_limiter;

	/**
	 * @var AIPS_Schedule_Missed_Runs_Repository|null Lazy-loaded missed-runs repository.
	 */
	private $missed_runs_repository;

	/**
	 * @var AIPS_Campaign_Schedule_Plan|null Lazy-loaded campaign schedule planner.
	 */
	private $campaign_plan;

	/**
	 * Legacy single cron event hook (for backward compatibility).
	 */
	const QUEUED_DUE_SCHEDULE_HOOK = 'aips_process_single_due_schedule';

	/**
	 * run_state status for an automated batch that stopped early to avoid a
	 * script timeout and is waiting for its resume cooldown.
	 */
	const RUN_STATE_YIELDED = 'yielded';

	/**
	 * Minimum seconds that must remain before another post is started.
	 */
	const MIN_TIME_BUDGET_MARGIN = 15;

	/**
	 * Constructor.
	 *
	 * @param AIPS_Schedule_Repository_Interface|null $repository
	 * @param AIPS_Template_Repository|null         $template_repository
	 * @param AIPS_Generator|null                   $generator
	 * @param AIPS_History_Service_Interface|null   $history_service
	 * @param AIPS_Template_Type_Selector|null      $template_type_selector
	 * @param AIPS_Logger_Interface|null            $logger
	 * @param AIPS_Generation_Execution_Runner|null $runner
	 * @param AIPS_Schedule_Result_Handler|null     $result_handler
	 * @param AIPS_Cron_Manager|null                $cron_manager
	 */
	public function __construct(
		?AIPS_Schedule_Repository_Interface $repository = null,
		$template_repository = null,
		$generator = null,
		?AIPS_History_Service_Interface $history_service = null,
		$template_type_selector = null,
		?AIPS_Logger_Interface $logger = null,
		$runner = null,
		$result_handler = null,
		?AIPS_Cron_Manager $cron_manager = null
	) {
		$container                 = AIPS_Container::get_instance();
		$this->repository          = $repository ?: ( $container->has( AIPS_Schedule_Repository_Interface::class ) ? $container->make( AIPS_Schedule_Repository_Interface::class ) : new AIPS_Schedule_Repository() );
		$this->template_repository = $template_repository ?: new AIPS_Template_Repository();
		$this->generator           = $generator ?: new AIPS_Generator();
		$this->history_repository  = $container->has( AIPS_History_Repository_Interface::class ) ? $container->make( AIPS_History_Repository_Interface::class ) : new AIPS_History_Repository();
		$this->history_service     = $history_service ?: ( $container->has( AIPS_History_Service_Interface::class ) ? $container->make( AIPS_History_Service_Interface::class ) : new AIPS_History_Service( $this->history_repository ) );
		$this->interval_calculator = new AIPS_Interval_Calculator();
		$this->template_type_selector = $template_type_selector ?: new AIPS_Template_Type_Selector();
		$this->logger              = $logger ?: ( $container->has( AIPS_Logger_Interface::class ) ? $container->make( AIPS_Logger_Interface::class ) : new AIPS_Logger() );
		$this->runner              = $runner ?: new AIPS_Generation_Execution_Runner( $this->history_service, $this->logger );
		$this->result_handler      = $result_handler ?: new AIPS_Schedule_Result_Handler( $this->repository, $this->history_service, $this->history_repository, $this->logger );
		$this->cron_manager        = $cron_manager ?: ( $container->has( AIPS_Cron_Manager::class ) ? $container->make( AIPS_Cron_Manager::class ) : new AIPS_Cron_Manager() );
	}

	/**
	 * Set generator (useful for testing or late injection).
	 *
	 * @param AIPS_Generator $generator
	 */
	public function set_generator( $generator ) {
		$this->generator = $generator;
	}

	/**
	 * Set schedule repository.
	 *
	 * @param AIPS_Schedule_Repository_Interface $repository
	 */
	public function set_repository( AIPS_Schedule_Repository_Interface $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Set template repository.
	 *
	 * @param AIPS_Template_Repository $repository
	 */
	public function set_template_repository( $repository ) {
		$this->template_repository = $repository;
	}

	/**
	 * Set execution runner.
	 *
	 * @param AIPS_Generation_Execution_Runner $runner
	 */
	public function set_runner( $runner ) {
		$this->runner = $runner;
	}

	/**
	 * Set batch queue service.
	 *
	 * @param AIPS_Batch_Queue_Service $service
	 */
	public function set_batch_queue_service( AIPS_Batch_Queue_Service $service ) {
		$this->batch_queue_service = $service;
	}

	/**
	 * Set resilience service (useful for testing or late injection).
	 *
	 * @param AIPS_Resilience_Service $service
	 */
	public function set_resilience_service( AIPS_Resilience_Service $service ) {
		$this->resilience_service = $service;
	}

	/**
	 * Get resilience service.
	 *
	 * @return AIPS_Resilience_Service
	 */
	private function get_resilience_service(): AIPS_Resilience_Service {
		if ( null === $this->resilience_service ) {
			$container = AIPS_Container::get_instance();
			$this->resilience_service = $container->has( AIPS_Resilience_Service::class )
				? $container->make( AIPS_Resilience_Service::class )
				: new AIPS_Resilience_Service( $this->logger );
		}

		return $this->resilience_service;
	}

	/**
	 * Set post generation limiter (useful for testing or late injection).
	 *
	 * @param AIPS_Post_Generation_Limiter $limiter
	 */
	public function set_post_generation_limiter( AIPS_Post_Generation_Limiter $limiter ) {
		$this->post_generation_limiter = $limiter;
	}

	/**
	 * Set missed-runs repository (useful for testing or late injection).
	 *
	 * @param AIPS_Schedule_Missed_Runs_Repository $repository
	 */
	public function set_missed_runs_repository( AIPS_Schedule_Missed_Runs_Repository $repository ) {
		$this->missed_runs_repository = $repository;
	}

	/**
	 * Get missed-runs repository.
	 *
	 * @return AIPS_Schedule_Missed_Runs_Repository
	 */
	private function get_missed_runs_repository(): AIPS_Schedule_Missed_Runs_Repository {
		if ( null === $this->missed_runs_repository ) {
			$this->missed_runs_repository = new AIPS_Schedule_Missed_Runs_Repository();
		}

		return $this->missed_runs_repository;
	}

	/**
	 * Get post generation limiter.
	 *
	 * @return AIPS_Post_Generation_Limiter
	 */
	private function get_post_generation_limiter(): AIPS_Post_Generation_Limiter {
		if ( null === $this->post_generation_limiter ) {
			$container = AIPS_Container::get_instance();
			$this->post_generation_limiter = $container->has( AIPS_Post_Generation_Limiter::class )
				? $container->make( AIPS_Post_Generation_Limiter::class )
				: new AIPS_Post_Generation_Limiter();
		}

		return $this->post_generation_limiter;
	}

	/**
	 * Check whether the post generation safety limiter is already at capacity.
	 *
	 * Uses the non-reserving get_usage() check so due schedules are not claimed
	 * when headroom is exhausted. Respects post-type exemptions and per-post-type
	 * overrides when a target post type is supplied.
	 *
	 * @param string|null $post_type Optional target post type slug.
	 * @return bool True if any applicable configured limit is reached.
	 */
	private function is_limiter_at_cap( ?string $post_type = null ): bool {
		$limiter = $this->get_post_generation_limiter();
		if ( ! $limiter->is_enabled() ) {
			return false;
		}

		if ( null !== $post_type && '' !== $post_type ) {
			$counted_types = $limiter->get_counted_post_types();
			if ( ! empty( $counted_types ) && ! in_array( $post_type, $counted_types, true ) ) {
				return false;
			}
		}

		foreach ( $limiter->get_usage() as $period_usage ) {
			if ( ! empty( $period_usage['reached'] ) ) {
				return true;
			}
		}

		if ( null !== $post_type && '' !== $post_type ) {
			foreach ( $limiter->get_usage( $post_type ) as $period_usage ) {
				if ( ! empty( $period_usage['reached'] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Set the campaign schedule planner (useful for testing).
	 *
	 * @param AIPS_Campaign_Schedule_Plan $campaign_plan
	 */
	public function set_campaign_plan( AIPS_Campaign_Schedule_Plan $campaign_plan ) {
		$this->campaign_plan = $campaign_plan;
	}

	/**
	 * Lazy-load the campaign schedule planner.
	 *
	 * @return AIPS_Campaign_Schedule_Plan
	 */
	private function get_campaign_plan(): AIPS_Campaign_Schedule_Plan {
		if ( null === $this->campaign_plan ) {
			$this->campaign_plan = new AIPS_Campaign_Schedule_Plan();
		}
		return $this->campaign_plan;
	}

	/**
	 * Lazy-load batch queue service.
	 *
	 * @return AIPS_Batch_Queue_Service
	 */
	private function get_batch_queue_service(): AIPS_Batch_Queue_Service {
		if ( null === $this->batch_queue_service ) {
			$this->batch_queue_service = new AIPS_Batch_Queue_Service();
		}
		return $this->batch_queue_service;
	}

	/**
	 * Handle a background job slice for schedule execution or batch slices.
	 *
	 * @param AIPS_Job_Context $context
	 * @return AIPS_Job_Slice_Result
	 */
	public function handle_job_slice( AIPS_Job_Context $context ): AIPS_Job_Slice_Result {
		$record   = $context->get_record();
		$job_type = $record->get_job_type();
		$payload  = $record->get_payload();

		if ( 'schedule_batch_slice' === $job_type ) {
			$schedule_id    = isset( $payload['schedule_id'] ) ? (int) $payload['schedule_id'] : 0;
			$start_index    = isset( $payload['start_index'] ) ? (int) $payload['start_index'] : 0;
			$batch_size     = isset( $payload['batch_size'] ) ? (int) $payload['batch_size'] : 1;
			$total_quantity = isset( $payload['total_quantity'] ) ? (int) $payload['total_quantity'] : 1;
			$correlation_id = isset( $payload['correlation_id'] ) ? (string) $payload['correlation_id'] : '';

			$slice_result = $this->process_batch_slice( $schedule_id, $start_index, $batch_size, $total_quantity, $correlation_id );
			if ( is_wp_error( $slice_result ) ) {
				if ( 'ai_calls_disabled' === $slice_result->get_error_code() ) {
					$data = (array) $slice_result->get_error_data();
					return AIPS_Job_Slice_Result::success( isset( $data['completed'] ) ? (int) $data['completed'] : 0, array( 'terminated' => true ) );
				}
				return AIPS_Job_Slice_Result::failure( array( $slice_result->get_error_message() ) );
			}
			if ( null === $slice_result ) {
				return AIPS_Job_Slice_Result::complete( 0, 0, array( 'already_handled' => true ) );
			}
			return AIPS_Job_Slice_Result::success( (int) $slice_result );
		}

		$schedule_id       = isset( $payload['schedule_id'] ) ? (int) $payload['schedule_id'] : 0;
		$quantity_override = isset( $payload['quantity_override'] ) ? (int) $payload['quantity_override'] : null;
		$advance_schedule  = isset( $payload['advance_schedule'] ) ? (bool) $payload['advance_schedule'] : true;
		$is_manual         = isset( $payload['is_manual'] ) ? (bool) $payload['is_manual'] : false;

		if ( $schedule_id <= 0 ) {
			return AIPS_Job_Slice_Result::failure( array( 'Invalid schedule ID' ) );
		}

		if ( $is_manual ) {
			$result = $this->process_single_schedule( $schedule_id, $quantity_override, $advance_schedule );
		} else {
			$schedule = $this->repository->get_due_schedule_by_id( $schedule_id );
			if ( ! $schedule ) {
				$existing = $this->repository->get_by_id( $schedule_id );
				if ( $existing && ! $this->is_campaign_on_hold( $existing ) ) {
					$run_state = $this->get_decoded_run_state( $existing );
					$status    = isset( $run_state['status'] ) ? (string) $run_state['status'] : '';
					if ( in_array( $status, array( 'failed', 'partial', 'deferred' ), true ) ) {
						$msg = ! empty( $run_state['error_message'] )
							? (string) $run_state['error_message']
							: __( 'Schedule execution already failed on a previous attempt.', 'ai-post-scheduler' );
						return AIPS_Job_Slice_Result::failure( array( $msg ) );
					}
				}
				return AIPS_Job_Slice_Result::complete( 0, 0, array( 'already_handled' => true ) );
			}
			$result = $this->execute_schedule_with_lock( $schedule );
		}

		if ( is_wp_error( $result ) ) {
			// A yielded (timeout) or cleanly-terminated (AI generation disabled, campaign paused) run is not a
			// failure: mark the slice successful so the job is not flagged failed in wp_aips_jobs.
			$error_code = $result->get_error_code();
			if ( AIPS_Schedule_Result_Handler::is_duplicate_skip( $result ) ) {
				return AIPS_Job_Slice_Result::success( 0, array( 'skipped' => true ) );
			}
			if ( in_array( $error_code, array( 'batch_interrupted_timeout', 'ai_calls_disabled', 'campaign_on_hold' ), true ) ) {
				$data = (array) $result->get_error_data();
				$flag = ( 'batch_interrupted_timeout' === $error_code ) ? 'yielded' : 'terminated';
				return AIPS_Job_Slice_Result::success( isset( $data['completed'] ) ? (int) $data['completed'] : 0, array( $flag => true ) );
			}
			return AIPS_Job_Slice_Result::failure( array( $result->get_error_message() ) );
		}

		if ( null === $result ) {
			// Nothing ran inline: another worker claimed the run, its timing rules
			// postponed it, or its posts were handed to background batches.
			return AIPS_Job_Slice_Result::complete( 0, 0, array( 'already_handled' => true ) );
		}
		if ( is_array( $result ) && isset( $result['num_batches'] ) ) {
			return AIPS_Job_Slice_Result::complete( 0, 0, array( 'queued' => true ) );
		}

		$count = is_array( $result ) ? count( $result ) : 1;
		return AIPS_Job_Slice_Result::success( $count );
	}

	/**
	 * Process a specific slice of posts for a scheduled batch job.
	 *
	 * @param int    $schedule_id    Schedule ID.
	 * @param int    $start_index    Zero-based index of the first post in this slice.
	 * @param int    $batch_size     Number of posts to generate in this slice.
	 * @param int    $total_quantity Total posts the schedule should generate overall.
	 * @param string $correlation_id Correlation ID for tracing.
	 * @return int|WP_Error|null Completed post count on success, WP_Error on failure/termination, null if skipped.
	 */
	public function process_batch_slice(
		int $schedule_id,
		int $start_index,
		int $batch_size,
		int $total_quantity,
		string $correlation_id = ''
	) {
		if ( '' !== $correlation_id ) {
			AIPS_Correlation_ID::set( $correlation_id );
		} else {
			AIPS_Correlation_ID::generate();
		}

		try {
			return AIPS_Job_Scope::run(
				$this->get_batch_job_id( $schedule_id ),
				function () use ( $schedule_id, $start_index, $batch_size, $total_quantity, $correlation_id ) {
					return $this->do_process_batch_slice( $schedule_id, $start_index, $batch_size, $total_quantity, $correlation_id );
				}
			);
		} finally {
			AIPS_Correlation_ID::reset();
		}
	}

	/**
	 * The background job a batch slice belongs to.
	 *
	 * Slices of a large run fire on their own cron hook, after the job that
	 * queued them has finished, so the run state remembers that job.
	 *
	 * @param int $schedule_id Schedule ID.
	 * @return string '' when the run was not started by a job.
	 */
	private function get_batch_job_id( int $schedule_id ): string {
		if ( '' !== AIPS_Job_Scope::get() ) {
			return AIPS_Job_Scope::get();
		}

		$schedule  = $this->repository->get_by_id( $schedule_id );
		$run_state = $schedule ? $this->get_decoded_run_state( $schedule ) : array();

		return isset( $run_state['job_id'] ) ? (string) $run_state['job_id'] : '';
	}

	/**
	 * Internal implementation of process_batch_slice.
	 *
	 * @param int $schedule_id
	 * @param int $start_index
	 * @param int $batch_size
	 * @param int $total_quantity
	 * @param string $run_id Correlation ID of the run that queued the slice.
	 * @return int|WP_Error|null
	 */
	private function do_process_batch_slice(
		int $schedule_id,
		int $start_index,
		int $batch_size,
		int $total_quantity,
		string $run_id = ''
	) {
		$this->logger->log(
			sprintf(
				'Batch slice: schedule %d, posts %d-%d of %d',
				$schedule_id,
				$start_index + 1,
				min( $start_index + $batch_size, $total_quantity ),
				$total_quantity
			),
			'info'
		);

		$schedule = $this->repository->get_by_id( $schedule_id );

		if ( ! $schedule ) {
			$this->logger->log( 'Batch slice: schedule ' . $schedule_id . ' not found — skipping.', 'error' );
			return new WP_Error( 'schedule_not_found', __( 'Schedule not found.', 'ai-post-scheduler' ) );
		}

		$current_run_state = $this->get_decoded_run_state( $schedule );
		$is_manual_batch   = ! empty( $current_run_state['is_manual'] );
		if ( '' !== $run_id && ! empty( $current_run_state['correlation_id'] ) && $run_id !== (string) $current_run_state['correlation_id'] ) {
			$this->logger->log( 'Batch slice: schedule ' . $schedule_id . ' has started another run since this slice was queued — skipping.', 'info' );
			return null;
		}

		// Run Now also works while the campaign is paused.
		if ( ! $is_manual_batch && $this->is_campaign_on_hold( $schedule ) ) {
			$this->stop_batch_on_hold( $schedule );
			return null;
		}

		if ( $this->should_skip_batch_slice( $schedule_id, $current_run_state ) ) {
			$status = isset( $current_run_state['status'] ) ? (string) $current_run_state['status'] : '';
			if ( in_array( $status, array( 'failed', 'partial', 'deferred' ), true ) ) {
				$msg = ! empty( $current_run_state['error_message'] )
					? (string) $current_run_state['error_message']
					: __( 'Batch slice skipped because an earlier slice failed.', 'ai-post-scheduler' );
				return new WP_Error( 'batch_slice_skipped_after_failure', $msg );
			}
			return null;
		}

		// Run Now also works on a paused schedule.
		if ( ! $is_manual_batch && isset( $schedule->is_active ) && ! (bool) $schedule->is_active ) {
			$this->logger->log( 'Batch slice: schedule ' . $schedule_id . ' is inactive — skipping.', 'info' );
			return null;
		}

		// A campaign-driven run stored its template plan in run_state at dispatch, so
		// every slice of the run generates from the same campaign templates.
		$campaign_plan = AIPS_Campaign_Schedule_Plan::from_run_state( isset( $current_run_state['campaign_plan'] ) ? $current_run_state['campaign_plan'] : null );
		$campaign_rows = $campaign_plan ? $this->get_campaign_plan()->load_template_rows( $campaign_plan ) : array();

		if ( $campaign_plan ) {
			$first_template_id     = AIPS_Campaign_Schedule_Plan::template_id_for_index( $campaign_plan, $start_index );
			$actual_template_model = isset( $campaign_rows[ $first_template_id ] ) ? $campaign_rows[ $first_template_id ] : null;
			if ( ! $actual_template_model ) {
				$actual_template_model = AIPS_Campaign_Schedule_Plan::placeholder_template( $schedule );
			}
		} else {
			$actual_template_model = $this->template_repository->get_by_id( $schedule->template_id );
		}

		if ( ! $actual_template_model ) {
			$this->logger->log( 'Batch slice: template not found for schedule ' . $schedule_id . ' — skipping.', 'error' );
			$this->repository->update_run_state(
				$schedule_id,
				array_merge(
					$current_run_state,
					array(
						'status'        => 'failed',
						'error_code'    => 'template_not_found',
						'error_message' => __( 'Template not found.', 'ai-post-scheduler' ),
						'timestamp'     => AIPS_DateTime::now()->toIso8601(),
					)
				)
			);
			return new WP_Error( 'template_not_found', __( 'Template not found.', 'ai-post-scheduler' ) );
		}

		$schedule_obj = AIPS_Template_Entry::merge_schedule( $actual_template_model, $schedule );
		$schedule_obj->schedule_id = $schedule->id;
		$schedule_obj->name        = $actual_template_model->name;

		$dispatched_at   = isset( $current_run_state['dispatched_at'] ) ? (int) $current_run_state['dispatched_at'] : AIPS_DateTime::now()->timestamp();
		$corr_id         = isset( $current_run_state['correlation_id'] ) && '' !== $current_run_state['correlation_id']
			? (string) $current_run_state['correlation_id']
			: (string) AIPS_Correlation_ID::get();
		$slot_time       = isset( $current_run_state['slot_time'] ) && (int) $current_run_state['slot_time'] > 0
			? (int) $current_run_state['slot_time']
			: ( $is_manual_batch ? 0 : ( isset( $current_run_state['dispatched_at'] ) && (int) $current_run_state['dispatched_at'] > 0 ? (int) $current_run_state['dispatched_at'] : 0 ) );

		$schedule_obj->slot_time = $slot_time;

		$batch_meta = array();
		if ( $slot_time > 0 ) {
			$batch_meta['slot_time'] = $slot_time;
		}
		if ( $is_manual_batch ) {
			$batch_meta['is_manual'] = true;
		}
		foreach ( array( 'job_id', 'keep_schedule', 'restore_next_run', 'advanced_next_run' ) as $key ) {
			if ( ! empty( $current_run_state[ $key ] ) ) {
				$batch_meta[ $key ] = $current_run_state[ $key ];
			}
		}
		if ( $campaign_plan ) {
			$batch_meta['campaign_plan'] = $campaign_plan;
		}

		// Slices can run out of order, overlap or get lost, so the run counts the
		// post indexes that are finished instead of assuming all earlier ones are.
		$done               = $this->get_done_indexes( $current_run_state, $start_index, $total_quantity );
		$batch_meta['done'] = $done;
		$resume_index       = $this->first_missing_index( $done, $total_quantity );

		// Contexts are built once per template; a campaign_all run switches template
		// as the post index crosses each template's block of posts. A structure
		// rotation needs a new context for every post.
		$slice_contexts = array();
		$creation_method = $is_manual_batch ? 'manual' : 'scheduled';
		$context_for     = function ( $post_index ) use ( &$slice_contexts, $campaign_plan, $campaign_rows, $actual_template_model, $schedule, $total_quantity, $slot_time, $creation_method ) {
			if ( $campaign_plan ) {
				$template_id = AIPS_Campaign_Schedule_Plan::template_id_for_index( $campaign_plan, $post_index );
				$row         = isset( $campaign_rows[ $template_id ] ) ? AIPS_Campaign_Schedule_Plan::row_for_index( $campaign_plan, $campaign_rows[ $template_id ], $post_index ) : null;
				$key         = AIPS_Campaign_Schedule_Plan::context_key_for_index( $campaign_plan, $post_index );
			} else {
				$template_id = (int) $schedule->template_id;
				$row         = $actual_template_model;
				$key         = $template_id;
			}

			if ( ! $row ) {
				return null;
			}

			if ( ! isset( $slice_contexts[ $key ] ) || $this->template_type_selector->rotates_structures( $schedule ) ) {
				$slice_contexts[ $key ] = $this->build_slice_context( $row, $schedule, $template_id, $total_quantity, $slot_time, $creation_method );
			}

			return $slice_contexts[ $key ];
		};

		$config        = AIPS_Config::get_instance();
		$history       = $this->result_handler->get_or_create_schedule_history( $schedule_id );
		$delay_seconds = $config->get_generation_delay_seconds();

		// Prevent AI Generation turned on before this slice ran: terminate and mark resumable.
		if ( $config->is_scheduled_ai_generation_prevented() ) {
			$setting_label = $config->get_scheduled_ai_generation_prevention_label();
			$this->result_handler->handle_execution_terminated_by_setting(
				$schedule_obj,
				$history,
				false,
				$setting_label,
				array(
					'message_override' => sprintf(
						/* translators: 1: starting post index, 2: total posts, 3: setting label */
						__( 'Batch slice starting at post %1$d of %2$d was terminated early due to %3$s being enabled.', 'ai-post-scheduler' ),
						$start_index + 1,
						$total_quantity,
						$setting_label
					),
					'event_type' => AIPS_History_Event_Type::BATCH_SLICE_TERMINATED,
					'total'      => $total_quantity,
					'completed'  => count( $done ),
					'run_state'  => $this->with_preserved_systemic_attempts( array_merge( array(
						'completed'      => count( $done ),
						'total'          => $total_quantity,
						'dispatched_at'  => $dispatched_at,
						'correlation_id' => $corr_id,
						'resumable'      => true,
						'resume_index'   => $resume_index,
					), $batch_meta ), $current_run_state ),
				)
			);
			return new WP_Error(
				'ai_calls_disabled',
				__( 'Batch slice terminated due to AI generation prevention.', 'ai-post-scheduler' ),
				array( 'completed' => count( $done ) )
			);
		}

		$this->repository->update_run_state( $schedule_id, $this->with_preserved_systemic_attempts( array_merge( array(
			'status'         => 'batch_processing',
			'completed'      => count( $done ),
			'total'          => $total_quantity,
			'dispatched_at'  => $dispatched_at,
			'correlation_id' => $corr_id,
			'timestamp'      => AIPS_DateTime::now()->toIso8601(),
		), $batch_meta ), $current_run_state ) );

		$successful_post_ids = array();
		$stopped_elsewhere   = false;

		// Post IDs saved so far, including those of slices running at the same time.
		$all_run_post_ids = function () use ( $schedule_id, &$successful_post_ids ) {
			$saved = $this->repository->get_batch_progress( $schedule_id );
			$saved = is_array( $saved ) && ! empty( $saved['post_ids'] ) && is_array( $saved['post_ids'] ) ? array_map( 'absint', $saved['post_ids'] ) : array();
			return array_values( array_unique( array_merge( $saved, $successful_post_ids ) ) );
		};
		$subject_skips = 0;
		$errors              = array();
		$post_manager        = new AIPS_Post_Manager();

		for ( $i = 0; $i < $batch_size; $i++ ) {
			$post_index = $start_index + $i;

			if ( $post_index >= $total_quantity ) {
				break;
			}
			if ( in_array( $post_index, $done, true ) ) {
				continue;
			}

			if ( $i > 0 && ! $is_manual_batch && $this->is_campaign_on_hold( $schedule ) ) {
				$this->stop_batch_on_hold( $schedule );
				return count( $successful_post_ids );
			}

			// Prevent AI Generation turned on mid-slice: stop and persist a resumable cursor.
			if ( $i > 0 && $config->is_scheduled_ai_generation_prevented() ) {
				$setting_label = $config->get_scheduled_ai_generation_prevention_label();
				$resume_index  = $this->first_missing_index( $done, $total_quantity );
				$this->result_handler->handle_execution_terminated_by_setting(
					$schedule_obj,
					$history,
					false,
					$setting_label,
					array(
						'message_override' => sprintf(
							/* translators: 1: post index, 2: total posts, 3: setting label */
							__( 'Batch slice terminated at post %1$d of %2$d due to %3$s being enabled.', 'ai-post-scheduler' ),
							$resume_index + 1,
							$total_quantity,
							$setting_label
						),
						'event_type' => AIPS_History_Event_Type::BATCH_SLICE_TERMINATED,
						'total'      => $total_quantity,
						'completed'  => count( $done ),
						'run_state'  => $this->with_preserved_systemic_attempts( array_merge( array(
							'completed'      => count( $done ),
							'total'          => $total_quantity,
							'dispatched_at'  => $dispatched_at,
							'correlation_id' => $corr_id,
							'resumable'      => true,
							'resume_index'   => $resume_index,
						), $batch_meta ), $current_run_state ),
					)
				);
				return new WP_Error(
					'ai_calls_disabled',
					__( 'Batch slice terminated due to AI generation prevention.', 'ai-post-scheduler' ),
					array( 'completed' => count( $successful_post_ids ) )
				);
			}

			if ( $i > 0 ) {
				AIPS_Cache::reset_request_cache();
				if ( $delay_seconds > 0 && ! $this->is_time_exhausted( $delay_seconds + self::MIN_TIME_BUDGET_MARGIN ) ) {
					sleep( $delay_seconds );
				}
			}

			$context = $context_for( $post_index );
			if ( ! $context ) {
				$errors[] = new WP_Error( 'template_not_found', __( 'A campaign template planned for this run is no longer linked or active.', 'ai-post-scheduler' ) );
				break;
			}

			$slot_key     = $slot_time > 0 ? sprintf( '%d:%d:%d', $schedule_id, $slot_time, $post_index ) : '';
			$slot_post_id = '' !== $slot_key ? $post_manager->get_post_id_for_slot( $slot_key ) : 0;

			if ( '' !== $slot_key && method_exists( $context, 'set_trigger_context' ) ) {
				$trigger_ctx                  = method_exists( $context, 'get_trigger_context' ) ? (array) $context->get_trigger_context() : array();
				$trigger_ctx['slot_time']     = $slot_time;
				$trigger_ctx['schedule_slot'] = $slot_key;
				$context->set_trigger_context( $trigger_ctx );
			}

			$post_id = $slot_post_id > 0 ? $slot_post_id : $this->generator->generate_post( $context );

			if ( $slot_post_id > 0 ) {
				// Catch-up or a retry from History wrote it while the batch was stopped.
				$successful_post_ids[] = $slot_post_id;
			} elseif ( is_wp_error( $post_id ) && 'aips_duplicate_subject' === $post_id->get_error_code() ) {
				++$subject_skips;
			} elseif ( is_wp_error( $post_id ) ) {
				$errors[] = $post_id;
				$this->logger->log(
					sprintf(
						'Batch slice: post %d of %d failed for schedule %d: %s',
						$post_index + 1,
						$total_quantity,
						$schedule_id,
						$post_id->get_error_message()
					),
					'error'
				);
				break;
			} else {
				$successful_post_ids[] = $post_id;
				$this->logger->log(
					sprintf(
						'Batch slice: post %d of %d generated (post ID %d) for schedule %d',
						$post_index + 1,
						$total_quantity,
						$post_id,
						$schedule_id
					),
					'info'
				);
			}

			$latest_row   = $this->repository->get_by_id( $schedule_id );
			$latest_state = $latest_row ? $this->get_decoded_run_state( $latest_row ) : array();
			$done[]       = $post_index;
			if ( isset( $latest_state['done'] ) && is_array( $latest_state['done'] ) ) {
				$done = array_merge( $done, array_map( 'intval', $latest_state['done'] ) );
			}
			$done               = array_values( array_unique( $done ) );
			$batch_meta['done'] = $done;
			$completed_so_far   = count( $done );
			$this->repository->update_batch_progress( $schedule_id, $completed_so_far, $total_quantity, $this->first_missing_index( $done, $total_quantity ) - 1, $all_run_post_ids() );

			// Another slice of this run failed or was stopped: keep its outcome.
			$latest_status = isset( $latest_state['status'] ) ? (string) $latest_state['status'] : '';
			if ( in_array( $latest_status, array( 'partial', 'failed', 'deferred', 'cancelled', AIPS_History_Event_Status::TERMINATED ), true ) ) {
				$latest_state['done']      = $done;
				$latest_state['completed'] = $completed_so_far;
				if ( isset( $latest_state['resume_index'] ) ) {
					$latest_state['resume_index'] = $this->first_missing_index( $done, $total_quantity );
				}
				$this->repository->update_run_state( $schedule_id, $latest_state );
				$stopped_elsewhere = true;
				break;
			}

			$is_slice_complete = ( $completed_so_far >= $total_quantity );
			$progress_state    = array_merge( array(
				'status'         => $is_slice_complete ? 'success' : 'batch_processing',
				'completed'      => $completed_so_far,
				'total'          => $total_quantity,
				'dispatched_at'  => $dispatched_at,
				'correlation_id' => $corr_id,
				'timestamp'      => AIPS_DateTime::now()->toIso8601(),
			), $batch_meta );
			if ( ! $is_slice_complete ) {
				$progress_state = $this->with_preserved_systemic_attempts( $progress_state, $current_run_state );
			}
			$this->repository->update_run_state( $schedule_id, $progress_state );
		}

		if ( $stopped_elsewhere ) {
			return count( $successful_post_ids );
		}

		$total_completed = count( $done );

		if ( ! empty( $errors ) ) {
			$failed_state = $this->with_preserved_systemic_attempts( array_merge( array(
				'status'         => $total_completed > 0 ? 'partial' : 'failed',
				'error_code'     => $errors[0]->get_error_code(),
				'error_message'  => $errors[0]->get_error_message(),
				'completed'      => $total_completed,
				'total'          => $total_quantity,
				'dispatched_at'  => $dispatched_at,
				'correlation_id' => $corr_id,
				'timestamp'      => AIPS_DateTime::now()->toIso8601(),
			), $batch_meta ), $current_run_state );
			$this->repository->update_run_state( $schedule_id, $failed_state );
			$all_post_ids = $all_run_post_ids();

			// A manual run gives back the occurrence it replaced, as it does for small
			// batches, unless the schedule was moved while the batch was running.
			if ( $is_manual_batch ) {
				$row = $this->repository->get_by_id( $schedule_id );
				if (
					$row
					&& ! empty( $batch_meta['restore_next_run'] )
					&& ! empty( $batch_meta['advanced_next_run'] )
					&& (int) $row->next_run === (int) $batch_meta['advanced_next_run']
				) {
					$this->repository->update( $schedule_id, array( 'next_run' => (int) $batch_meta['restore_next_run'] ) );
				}
				$this->result_handler->handle_execution_failure( $schedule_obj, $errors[0], $history, true );
				return $errors[0];
			}

			if ( ! $is_manual_batch && 'once' !== $schedule_obj->frequency && $slot_time > 0 ) {
				$remaining_qty = max( 1, $total_quantity - $total_completed );
				$this->get_missed_runs_repository()->record_missed_slot(
					$schedule_id,
					$slot_time,
					'failed_batch_slice',
					$remaining_qty,
					$all_post_ids
				);
			}
			$schedule_obj->missed_run_recorded = true;
			$schedule_obj->run_state           = wp_json_encode( $failed_state );
			$this->result_handler->handle_post_execution_cleanup( $schedule_obj, $errors[0] );
			return $errors[0];
		}

		if ( $total_completed >= $total_quantity ) {
			$this->logger->log(
				sprintf( 'Batch queue finished all %d posts for schedule %d', $total_quantity, $schedule_id ),
				'info'
			);

			$all_post_ids = $all_run_post_ids();
			$this->repository->clear_batch_progress( $schedule_id );

			// A campaign_rotate run moves to its next template only once every
			// slice has finished, so a failed or deferred run retries the same one.
			$this->advance_campaign_cursor( $schedule_id, $campaign_plan );

			$this->repository->update_run_state( $schedule_id, array_merge( array(
				'status'         => 'success',
				'completed'      => $total_quantity,
				'total'          => $total_quantity,
				'dispatched_at'  => $dispatched_at,
				'correlation_id' => $corr_id,
				'timestamp'      => AIPS_DateTime::now()->toIso8601(),
			), $batch_meta ) );

			$cleanup_result = ! empty( $all_post_ids )
				? $all_post_ids
				: new WP_Error( 'aips_duplicate_subject', __( 'All posts skipped due to repeated subjects.', 'ai-post-scheduler' ) );

			if ( is_wp_error( $cleanup_result ) ) {
				$this->result_handler->handle_execution_skipped( $schedule_obj, $cleanup_result, $history, $is_manual_batch );
			} elseif ( $history ) {
				$history->record(
					'activity',
					sprintf(
						/* translators: 1: schedule name, 2: post quantity */
						__( 'Batch queue finished generating %2$d posts for schedule "%1$s"', 'ai-post-scheduler' ),
						$actual_template_model->name,
						$total_quantity
					),
					array(
						'event_type'   => 'batch_queue_finished',
						'event_status' => 'success',
					),
					null,
					array(
						'schedule_id'    => $schedule_id,
						'total_quantity' => $total_quantity,
					)
				);
			}

			if ( ! $is_manual_batch ) {
				$this->result_handler->handle_post_execution_cleanup( $schedule_obj, $cleanup_result );
			} else {
				$this->template_type_selector->invalidate_count_cache( $schedule_id );
				if ( empty( $current_run_state['keep_schedule'] ) && ! is_wp_error( $cleanup_result ) ) {
					$this->mark_manual_run_done( $schedule_id, (string) $schedule_obj->frequency );
				}
				if ( ! is_wp_error( $cleanup_result ) ) {
					$this->result_handler->handle_execution_success( $schedule_obj, $cleanup_result, $history, true );
				}
			}
			if ( ! is_wp_error( $cleanup_result ) ) {
				do_action( 'aips_schedule_execution_completed', $schedule_id, $all_post_ids, $schedule_obj );
			}
		}
		return count( $successful_post_ids );
	}

	/**
	 * Whether a paused or archived campaign holds back a schedule's own runs.
	 *
	 * @param object $schedule Schedule row.
	 * @return bool
	 */
	private function is_campaign_on_hold( object $schedule ): bool {
		return AIPS_Campaigns_Repository::instance()->is_on_hold( $schedule->campaign_id ?? 0 );
	}

	/**
	 * Stop a scheduled batch run whose campaign was paused or archived.
	 *
	 * A recurring run is given up, so its other slices skip themselves and its
	 * missing posts are not handed to catch-up. A one-time run keeps its state and
	 * goes on from there if the campaign resumes before the schedule is due again.
	 *
	 * @param object $schedule Schedule row.
	 * @return void
	 */
	private function stop_batch_on_hold( object $schedule ): void {
		$schedule_id = (int) $schedule->id;
		$this->logger->log( 'Batch slice: the campaign of schedule ' . $schedule_id . ' is paused or archived — skipping.', 'info' );

		$latest = 'once' === $schedule->frequency ? null : $this->repository->get_by_id( $schedule_id );
		$state  = $latest ? $this->get_decoded_run_state( $latest ) : array();
		if ( in_array( $state['status'] ?? '', array( 'batch_queued', 'batch_processing' ), true ) ) {
			$this->repository->update_run_state( $schedule_id, array_merge( $state, array(
				'status'    => 'cancelled',
				'timestamp' => AIPS_DateTime::now()->toIso8601(),
			) ) );
		}
	}

	/**
	 * Post indexes a batch run has finished.
	 *
	 * @param array $run_state   Decoded run_state.
	 * @param int   $start_index Slice start; everything before it counts as done when the run predates the list.
	 * @param int   $total       Posts in the run.
	 * @return int[]
	 */
	private function get_done_indexes( array $run_state, int $start_index, int $total ): array {
		if ( isset( $run_state['done'] ) && is_array( $run_state['done'] ) ) {
			$done = array_map( 'intval', $run_state['done'] );
		} else {
			$done = $start_index > 0 ? range( 0, $start_index - 1 ) : array();
		}

		return array_values( array_filter( array_unique( $done ), function ( $index ) use ( $total ) {
			return $index >= 0 && $index < $total;
		} ) );
	}

	/**
	 * Lowest post index a batch run still has to generate.
	 *
	 * @param int[] $done  Finished indexes.
	 * @param int   $total Posts in the run.
	 * @return int Equals $total when nothing is missing.
	 */
	private function first_missing_index( array $done, int $total ): int {
		$done  = array_flip( $done );
		$index = 0;
		while ( $index < $total && isset( $done[ $index ] ) ) {
			++$index;
		}
		return $index;
	}

	/**
	 * Record on the schedule that a manual run consumed its occurrence.
	 *
	 * last_success_run stays as it is: the missed-run sweep counts scheduled slots
	 * from it, and the time of a manual run is not a slot.
	 *
	 * @param int    $schedule_id Schedule ID.
	 * @param string $frequency   Schedule frequency.
	 * @return void
	 */
	private function mark_manual_run_done( int $schedule_id, string $frequency ): void {
		$this->repository->update_last_run( $schedule_id, AIPS_DateTime::now()->timestamp() );
		if ( 'once' === $frequency ) {
			$this->repository->update( $schedule_id, array(
				'is_active' => 0,
				'status'    => 'completed',
			) );
		}
	}

	/**
	 * Continue an unfinished batch from its first missing post.
	 *
	 * The remaining posts run in the background and keep the original run's slot
	 * and campaign templates. The schedule's next run does not change.
	 *
	 * @param int $schedule_id Schedule ID.
	 * @return array|WP_Error Dispatch summary with a `remaining` count.
	 */
	public function resume_batch( int $schedule_id ) {
		$schedule = $this->repository->get_by_id( $schedule_id );
		$progress = $schedule ? $this->repository->get_batch_progress( $schedule_id ) : null;
		if ( ! is_array( $progress ) || empty( $progress['total'] ) || (int) $progress['completed'] >= (int) $progress['total'] ) {
			return new WP_Error( 'nothing_to_resume', __( 'No incomplete batch found for this schedule.', 'ai-post-scheduler' ) );
		}

		$config = AIPS_Config::get_instance();
		if ( $config->is_scheduled_ai_generation_prevented() ) {
			return new WP_Error(
				'ai_calls_disabled',
				/* translators: %s: name of the setting that blocks generation */
				sprintf( __( 'Turn off %s to resume this batch.', 'ai-post-scheduler' ), $config->get_scheduled_ai_generation_prevention_label() )
			);
		}

		$batch_service = $this->get_batch_queue_service();
		if ( $this->should_skip_batch_redispatch( $schedule, $batch_service ) ) {
			return $this->batch_running_error();
		}

		$total     = (int) $progress['total'];
		$prior     = $this->get_decoded_run_state( $schedule );
		$same_run  = isset( $prior['total'] ) && (int) $prior['total'] === $total;
		$prior     = $same_run ? $prior : array();
		$done      = $this->get_done_indexes( $prior, isset( $progress['last_index'] ) ? (int) $progress['last_index'] + 1 : (int) $progress['completed'], $total );
		$start     = $this->first_missing_index( $done, $total );
		$template  = $this->template_repository->get_by_id( $schedule->template_id );
		$run_state = array_intersect_key( $prior, array_flip( array( 'slot_time', 'campaign_plan', 'systemic_attempts', 'job_id', 'keep_schedule', 'restore_next_run', 'advanced_next_run' ) ) );

		if ( $start >= $total ) {
			$this->repository->clear_batch_progress( $schedule_id );
			return new WP_Error( 'nothing_to_resume', __( 'Batch is already complete.', 'ai-post-scheduler' ) );
		}

		if ( empty( $run_state['campaign_plan'] ) ) {
			$merged = $template ? AIPS_Template_Entry::merge_schedule( $template, $schedule ) : $schedule;
			$plan   = $this->get_campaign_plan()->build( $merged, $this->resolve_post_quantity( $merged ) );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			if ( $plan ) {
				$run_state['campaign_plan'] = $plan;
			}
		}

		$correlation_id = (string) AIPS_Correlation_ID::generate();
		try {
			$batch_service->clear_pending_slices( $schedule_id );
			$this->repository->update_run_state( $schedule_id, array_merge( $run_state, array(
				'status'         => 'batch_queued',
				'completed'      => count( $done ),
				'total'          => $total,
				'done'           => $done,
				'is_manual'      => true,
				'dispatched_at'  => AIPS_DateTime::now()->timestamp(),
				'correlation_id' => $correlation_id,
				'timestamp'      => AIPS_DateTime::now()->toIso8601(),
			) ) );
			$summary = $batch_service->dispatch(
				$schedule_id,
				$total - $start,
				AIPS_DateTime::now()->timestamp(),
				$correlation_id,
				array(
					'index_offset'   => $start,
					'total_override' => $total,
				)
			);
		} finally {
			AIPS_Correlation_ID::reset();
		}

		if ( is_wp_error( $summary ) ) {
			$this->repository->update_run_state( $schedule_id, $this->get_decoded_run_state( $schedule ) );
			return $summary;
		}

		$summary['remaining'] = $total - count( $done );
		return $summary;
	}

	/**
	 * Error for a run asked for while an earlier batch is still going.
	 *
	 * @return WP_Error
	 */
	private function batch_running_error(): WP_Error {
		return new WP_Error( 'batch_already_running', __( 'A batch for this schedule is already running in the background.', 'ai-post-scheduler' ) );
	}

	/**
	 * Decide whether to skip re-dispatching a large batch.
	 *
	 * @param object                   $schedule
	 * @param AIPS_Batch_Queue_Service $batch_service
	 * @return bool
	 */
	private function should_skip_batch_redispatch( object $schedule, AIPS_Batch_Queue_Service $batch_service ): bool {
		$run_state = $this->get_decoded_run_state( $schedule );
		$status    = isset( $run_state['status'] ) ? (string) $run_state['status'] : '';

		$schedule_id = isset( $schedule->schedule_id ) ? (int) $schedule->schedule_id : (int) $schedule->id;
		if ( ! $batch_service->is_run_active( $schedule_id, $run_state ) ) {
			return false;
		}

		$this->logger->log(
			sprintf(
				'Schedule %d already has an active batch queue (status: %s); skipping duplicate dispatch.',
				$schedule_id,
				$status
			),
			'info'
		);
		return true;
	}

	/**
	 * Decode run_state JSON column safely.
	 *
	 * @param object $schedule
	 * @return array
	 */
	private function get_decoded_run_state( object $schedule ): array {
		if ( empty( $schedule->run_state ) ) {
			return array();
		}
		if ( is_array( $schedule->run_state ) ) {
			return $schedule->run_state;
		}
		$decoded = json_decode( (string) $schedule->run_state, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Preserve `systemic_attempts` from a prior run_state payload when writing
	 * an intermediate or failure run_state so retries do not reset the counter.
	 * A `postponed` run is kept too: a manual run in between must not lose the
	 * schedule's regular date.
	 *
	 * @param array $state           New run_state fields to persist.
	 * @param array $prior_run_state Previously decoded run_state payload.
	 * @return array
	 */
	private function with_preserved_systemic_attempts( array $state, array $prior_run_state ): array {
		if ( isset( $prior_run_state['systemic_attempts'] ) ) {
			$state['systemic_attempts'] = (int) $prior_run_state['systemic_attempts'];
		}
		if ( isset( $prior_run_state['postponed'] ) ) {
			$state['postponed'] = $prior_run_state['postponed'];
		}
		return $state;
	}

	/**
	 * Check if a batch slice should be skipped.
	 *
	 * @param int   $schedule_id
	 * @param array $run_state
	 * @return bool
	 */
	private function should_skip_batch_slice( int $schedule_id, array $run_state ): bool {
		$status = isset( $run_state['status'] ) ? (string) $run_state['status'] : '';
		if ( in_array( $status, array( 'partial', 'failed', 'deferred', 'success', 'completed', 'cancelled', AIPS_History_Event_Status::TERMINATED ), true ) ) {
			$this->logger->log(
				sprintf(
					'Batch slice: schedule %d is marked as %s — skipping slice.',
					$schedule_id,
					$status
				),
				'info'
			);
			return true;
		}
		return false;
	}

	/**
	 * Process scheduled posts that are due.
	 *
	 * @return void
	 */
	public function process_due_schedules(): void {
		$this->logger->log( 'Starting scheduled post generation', 'info' );

		$resilience = $this->get_resilience_service();
		if ( $resilience->is_blocking() ) {
			$this->logger->log( 'Circuit breaker is open; deferring due schedule claims.', 'warning' );
			do_action( 'aips_scheduler_deferred', array(
				'reason'        => 'circuit_breaker_open',
				'dedupe_key'    => 'scheduler_deferred_circuit_breaker',
				'dedupe_window' => 1800,
			) );
			return;
		}

		if ( $this->is_limiter_at_cap() ) {
			$this->logger->log( 'Post generation safety limiter reached; deferring due schedule claims.', 'warning' );
			do_action( 'aips_scheduler_deferred', array(
				'reason'        => 'post_generation_limit_reached',
				'dedupe_key'    => 'scheduler_deferred_limiter',
				'dedupe_window' => 1800,
			) );
			return;
		}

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
					$open_ids[ (int) $p['schedule_id'] ] = $open_job->is_paused() ? $open_job->get_job_id() : '';
				}
			}
		} catch ( Throwable $e ) {
			$this->logger->log( 'Failed to query open schedule jobs: ' . $e->getMessage(), 'warning' );
		}

		$due_schedules = array_values( array_filter( $due_schedules, function ( $sched ) use ( $open_ids ) {
			$schedule_id = (int) $sched->schedule_id;
			if ( ! isset( $open_ids[ $schedule_id ] ) ) {
				return true;
			}
			if ( '' !== $open_ids[ $schedule_id ] ) {
				$this->logger->log( sprintf( 'Schedule %d is due but skipped: its generation job %s is paused.', $schedule_id, $open_ids[ $schedule_id ] ), 'warning' );
			}
			return false;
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
							'origin'           => array(
								'source' => AIPS_Job_Origin::SOURCE_SCHEDULE,
								'method' => AIPS_Generation_Trigger::METHOD_AUTOMATIC,
							),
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
	 * Check if execution time is close to exhaustion.
	 *
	 * @param int $safety_margin_seconds
	 * @return bool
	 */
	private function is_time_exhausted( int $safety_margin_seconds = self::MIN_TIME_BUDGET_MARGIN ): bool {
		$max_execution_time = (int) ini_get( 'max_execution_time' );
		if ( $max_execution_time <= 0 ) {
			return false;
		}

		$start_time = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0;
		if ( $start_time <= 0 ) {
			return false;
		}

		$elapsed   = microtime( true ) - $start_time;
		$remaining = $max_execution_time - $elapsed;

		return $remaining < $safety_margin_seconds;
	}

	/**
	 * Run a specific schedule immediately.
	 *
	 * @note Catch-up (PR 4) must NOT call this method; use a dedicated
	 *       run_catchup_slot() instead so regular schedule next_run is never shifted.
	 *
	 * @param int      $schedule_id
	 * @param int|null $quantity_override
	 * @param bool     $advance_schedule
	 * @return int|int[]|WP_Error
	 */
	public function process_single_schedule( $schedule_id, $quantity_override = null, $advance_schedule = true ) {
		$schedule = $this->repository->get_by_id( $schedule_id );

		if ( ! $schedule ) {
			return new WP_Error( 'schedule_not_found', __( 'Schedule not found.', 'ai-post-scheduler' ) );
		}

		$template_data = $this->template_repository->get_by_id( $schedule->template_id );

		if ( ! $template_data && AIPS_Campaign_Schedule_Plan::runs_campaign_templates( $schedule ) ) {
			// The campaign supplies the templates, so the schedule's own one may be gone.
			$template_data = AIPS_Campaign_Schedule_Plan::placeholder_template( $schedule );
		}

		if ( ! $template_data ) {
			return new WP_Error( 'template_not_found', __( 'Template not found.', 'ai-post-scheduler' ) );
		}

		$schedule_with_template = AIPS_Template_Entry::merge_schedule( $template_data, $schedule );
		$schedule_with_template->schedule_id = $schedule->id;
		$schedule_with_template->name        = $template_data->name;
		$original_next_run = isset( $schedule->next_run ) ? (int) $schedule->next_run : null;

		if ( $advance_schedule && 'once' !== $schedule->frequency ) {
			$next_run = AIPS_Schedule_Rules::next_run_after_manual_run( $schedule );
			$this->repository->update( $schedule->id, array( 'next_run' => $next_run ) );
			$schedule_with_template->advanced_next_run = $next_run;
		}

		AIPS_Correlation_ID::generate();

		try {
			$schedule_with_template->restore_next_run = $original_next_run;
			$result = $this->execute_schedule_logic( $schedule_with_template, true, $quantity_override, $advance_schedule, $original_next_run );
		} finally {
			AIPS_Correlation_ID::reset();
		}

		if (
			is_wp_error( $result )
			&& 'ai_calls_disabled' !== $result->get_error_code()
			&& $advance_schedule
			&& 'once' !== $schedule->frequency
			&& null !== $original_next_run
		) {
			$this->repository->update( $schedule->id, array( 'next_run' => $original_next_run ) );
		}

		return $result;
	}

	/**
	 * Resolve the effective post type for pre-claim limiter checks.
	 *
	 * Mirrors AIPS_Template_Context / AIPS_Campaign_Context fallback rules:
	 * campaign_all schedules return null (global limit check), single-template
	 * and campaign_rotate schedules apply campaign post_type overrides, and any
	 * empty or unregistered post type falls back to 'post'.
	 *
	 * @param object $schedule Schedule row.
	 * @return string|null Effective post type slug or null for multi-type campaign runs.
	 */
	private function resolve_pre_claim_post_type( $schedule ) {
		$rotation_pattern = isset( $schedule->rotation_pattern ) ? (string) $schedule->rotation_pattern : '';
		if ( ! empty( $schedule->campaign_id ) && 'campaign_all' === $rotation_pattern ) {
			return null;
		}

		$raw_post_type = ! empty( $schedule->post_type ) ? (string) $schedule->post_type : '';
		$campaign_id   = ! empty( $schedule->campaign_id ) ? absint( $schedule->campaign_id ) : 0;
		if ( $campaign_id > 0 && class_exists( 'AIPS_Campaigns_Repository' ) ) {
			$campaigns   = AIPS_Campaigns_Repository::instance();
			$template_id = ! empty( $schedule->template_id ) ? (int) $schedule->template_id : 0;
			if ( $template_id > 0 ) {
				$overrides = (array) $campaigns->get_template_overrides( $campaign_id, $template_id );
				if ( ! empty( $overrides['post_type'] ) ) {
					$raw_post_type = (string) $overrides['post_type'];
				}
			} elseif ( 'campaign_rotate' === $rotation_pattern ) {
				return null;
			}
		}

		$post_type = sanitize_key( $raw_post_type );
		if ( '' === $post_type ) {
			return 'post';
		}

		return post_type_exists( $post_type ) ? $post_type : 'post';
	}

	/**
	 * Execute a schedule with claim-first locking.
	 *
	 * @param object $schedule Schedule object.
	 * @return mixed
	 */
	public function execute_schedule_with_lock( $schedule ) {
		$execution_result = null;

		$run_result = $this->runner->run(
			function() use ( $schedule, &$execution_result ) {
				$resilience = $this->get_resilience_service();
				if ( $resilience->is_blocking() ) {
					$this->logger->log( 'Circuit breaker is open; skipping claim for schedule ' . $schedule->schedule_id . '.', 'warning' );
					$execution_result = new WP_Error( 'circuit_breaker_open', __( 'Circuit breaker is open; schedule execution deferred.', 'ai-post-scheduler' ) );
					return;
				}

				$post_type = $this->resolve_pre_claim_post_type( $schedule );
				if ( $this->is_limiter_at_cap( $post_type ) ) {
					$this->logger->log( 'Post generation safety limiter reached; skipping claim for schedule ' . $schedule->schedule_id . '.', 'warning' );
					$execution_result = new WP_Error( 'aips_generation_rate_limit_exceeded', __( 'Post generation safety limiter reached; schedule execution deferred.', 'ai-post-scheduler' ) );
					return;
				}

				$original_next_run = $schedule->next_run;
				$run_state         = $this->get_decoded_run_state( $schedule );
				$postponed         = AIPS_Schedule_Rules::postponed_run( $schedule );

				// A run that already started may finish outside its timing rules.
				if (
					( ! isset( $run_state['status'] ) || self::RUN_STATE_YIELDED !== $run_state['status'] )
					&& $this->defer_for_timing_rules( $schedule )
				) {
					return;
				}

				if (
					isset( $run_state['status'], $run_state['resume_next_run'] )
					&& self::RUN_STATE_YIELDED === $run_state['status']
					&& (int) $run_state['resume_next_run'] > (int) $original_next_run
				) {
					$new_next_run = (int) $run_state['resume_next_run'];
				} elseif ( 'once' === $schedule->frequency ) {
					$new_next_run = AIPS_DateTime::now()->addSeconds( HOUR_IN_SECONDS )->timestamp();
				} else {
					$new_next_run = $this->interval_calculator->calculate_next_run(
						$schedule->frequency,
						$postponed ? $postponed['resume_next_run'] : $original_next_run
					);
					$new_next_run = AIPS_Schedule_Rules::next_allowed( $schedule, (int) $new_next_run );
				}

				$lock_result = $this->repository->claim_due_schedule(
					(int) $schedule->schedule_id,
					(int) $original_next_run,
					(int) $new_next_run
				);

				if ( false === $lock_result ) {
					$this->logger->log(
						'Schedule ' . $schedule->schedule_id . ' was claimed by another worker, or it or its campaign was paused; skipping execution.',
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

				$is_yielded_resume          = isset( $run_state['status'] ) && self::RUN_STATE_YIELDED === $run_state['status'];
				$schedule->claimed_next_run = (int) $new_next_run;
				$schedule->slot_time        = ( $is_yielded_resume && ! empty( $run_state['slot_time'] ) && (int) $run_state['slot_time'] > 0 )
					? (int) $run_state['slot_time']
					: ( $postponed ? $postponed['slot_time'] : (int) $original_next_run );

				$execution_result = $this->execute_schedule_logic( $schedule, false, null, true, (int) $original_next_run, $is_yielded_resume );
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

		// The runner turns an exception into a WP_Error. The slot is already claimed,
		// so record the failure or it would be lost without a trace.
		if ( null === $execution_result && is_wp_error( $run_result ) ) {
			$execution_result = $run_result;
			if ( isset( $schedule->claimed_next_run ) ) {
				$this->repository->update_run_state( (int) $schedule->schedule_id, $this->with_preserved_systemic_attempts( array(
					'status'        => 'failed',
					'error_code'    => $run_result->get_error_code(),
					'error_message' => $run_result->get_error_message(),
					'timestamp'     => AIPS_DateTime::now()->toIso8601(),
				), $this->get_decoded_run_state( $schedule ) ) );
				$this->result_handler->handle_execution_failure(
					$schedule,
					$run_result,
					$this->result_handler->get_or_create_schedule_history( (int) $schedule->schedule_id ),
					false
				);
				$this->result_handler->handle_post_execution_cleanup( $schedule, $run_result );
			}
		}

		return $execution_result;
	}

	/**
	 * Hold back a due schedule whose timing rules forbid generating right now.
	 *
	 * @param object $schedule Due schedule merged with its template.
	 * @return bool True when the run was postponed or the schedule's season is over.
	 */
	private function defer_for_timing_rules( $schedule ): bool {
		$now = AIPS_DateTime::now()->timestamp();
		if ( AIPS_Schedule_Rules::is_allowed( $schedule, $now ) ) {
			return false;
		}

		$schedule_id = (int) $schedule->schedule_id;

		if ( AIPS_Schedule_Rules::has_ended( $schedule, $now ) ) {
			$this->repository->update( $schedule_id, array(
				'is_active' => 0,
				'status'    => 'completed',
			) );

			$campaign_id = ! empty( $schedule->campaign_id ) ? (int) $schedule->campaign_id : 0;
			if ( $campaign_id ) {
				$campaigns = AIPS_Campaigns_Repository::instance();
				$running   = array_filter(
					$campaigns->get_schedules_by_campaign( $campaign_id ),
					function ( $row ) use ( $schedule_id ) {
						return ! empty( $row->is_active ) && (int) $row->id !== $schedule_id;
					}
				);
				if ( ! $running ) {
					$campaigns->update_campaign( $campaign_id, array( 'is_active' => 0 ) );
				}
			}

			$message = __( 'Season end date passed; schedule deactivated.', 'ai-post-scheduler' );
			$history = $this->result_handler->get_or_create_schedule_history( $schedule_id );
			if ( $history ) {
				$history->record(
					'activity',
					$message,
					array(
						'event_type'   => 'schedule_season_ended',
						'event_status' => 'info',
					),
					null,
					array( 'schedule_id' => $schedule_id )
				);
			}
			$this->logger->log( 'Schedule ' . $schedule_id . ': ' . $message, 'info' );
			return true;
		}

		$next_run     = AIPS_Schedule_Rules::next_allowed( $schedule, $now );
		$run_state    = $this->get_decoded_run_state( $schedule );
		$postponed    = AIPS_Schedule_Rules::postponed_run( $schedule );
		$slot_time    = $postponed ? $postponed['slot_time'] : (int) $schedule->next_run;
		$is_postponed = false;
		if ( 'once' !== $schedule->frequency && $this->interval_calculator->get_interval_duration( $schedule->frequency ) >= DAY_IN_SECONDS ) {
			// Step from the planned time, not from now, so late cron does not shift the weekday or time of day.
			$regular = AIPS_Schedule_Rules::next_allowed(
				$schedule,
				(int) $this->interval_calculator->calculate_next_occurrence_after( $schedule->frequency, $slot_time, $now )
			);
			if ( ! AIPS_Schedule_Rules::is_date_allowed( $schedule, $now ) ) {
				$next_run = $regular;
			} elseif ( AIPS_Schedule_Rules::is_allowed( $schedule, $slot_time ) ) {
				// Only the clock ran past the window: make the posts when it opens again, then
				// go on from the regular date. A batch still at work needs the run state for
				// itself, so its schedule waits for that date and the slot goes to catch-up.
				$is_busy      = ! empty( $run_state['resumable'] ) || in_array( $run_state['status'] ?? '', array( 'batch_queued', 'batch_processing' ), true );
				$is_postponed = ! $is_busy && $next_run < $regular;
				if ( ! $is_postponed ) {
					$next_run = $regular;
				}
			}
		}

		if ( ! $this->repository->claim_due_schedule( $schedule_id, (int) $schedule->next_run, $next_run ) ) {
			return true;
		}
		if ( $is_postponed ) {
			$run_state['postponed'] = array(
				'next_run'        => $next_run,
				'slot_time'       => $slot_time,
				'resume_next_run' => $regular,
			);
			$this->repository->update_run_state( $schedule_id, $run_state );
		} elseif ( isset( $regular ) && AIPS_Schedule_Rules::is_allowed( $schedule, $slot_time ) ) {
			$this->get_missed_runs_repository()->record_missed_slot( $schedule_id, $slot_time, 'cron_gap', $this->resolve_run_quantity( $schedule ) );
		}
		$this->logger->log(
			sprintf( 'Schedule %d is outside its allowed days or hours; moved to %s UTC.', $schedule_id, gmdate( 'Y-m-d H:i', $next_run ) ),
			'info'
		);
		return true;
	}

	/**
	 * Run a campaign-driven schedule inline, one post at a time across the plan.
	 *
	 * Each campaign template generates from its own row merged with the raw
	 * schedule, so the schedule's own template never leaks into the posts.
	 *
	 * @param object $schedule  Schedule merged with its own template.
	 * @param array  $plan      Campaign plan from AIPS_Campaign_Schedule_Plan::build().
	 * @param bool   $is_manual Whether the run was started by hand.
	 * @return array{0: int|int[]|WP_Error, 1: bool}
	 */
	private function execute_campaign_run( $schedule, array $plan, bool $is_manual ): array {
		$raw_schedule = $this->repository->get_by_id( (int) $schedule->schedule_id );
		if ( ! $raw_schedule ) {
			return array( new WP_Error( 'schedule_not_found', __( 'Schedule not found.', 'ai-post-scheduler' ) ), false );
		}

		$rows     = $this->get_campaign_plan()->load_template_rows( $plan );
		$contexts = array();

		$context_for_index = function ( $index ) use ( $plan, $rows, $raw_schedule, $schedule, $is_manual, &$contexts ) {
			$template_id = AIPS_Campaign_Schedule_Plan::template_id_for_index( $plan, $index );
			if ( ! isset( $rows[ $template_id ] ) ) {
				return null;
			}

			$key = AIPS_Campaign_Schedule_Plan::context_key_for_index( $plan, $index );
			if ( ! isset( $contexts[ $key ] ) || $this->template_type_selector->rotates_structures( $raw_schedule ) ) {
				$row                 = AIPS_Campaign_Schedule_Plan::row_for_index( $plan, $rows[ $template_id ], $index );
				$merged              = AIPS_Template_Entry::merge_schedule( $row, $raw_schedule );
				$merged->schedule_id = (int) $schedule->schedule_id;
				$merged->template_id = $template_id;
				$merged->name        = $row->name;
				if ( isset( $schedule->slot_time ) ) {
					$merged->slot_time = $schedule->slot_time;
				}

				$contexts[ $key ] = $this->build_run_context(
					$merged,
					(int) $plan['per_template'],
					$this->template_type_selector->select_structure( $merged ),
					$is_manual,
					$row
				);
			}

			return $contexts[ $key ];
		};

		return $this->execute_batch_progress( $schedule, null, (int) $plan['total'], $is_manual, $context_for_index );
	}

	/**
	 * Build the generation context a batch slice uses for one template.
	 *
	 * Batch slices read template fields from the template row; only the Ad-Slot
	 * Profile can be overridden by the schedule.
	 *
	 * @param object $template_row   Template row (a campaign template row carries `campaign_overrides`).
	 * @param object $schedule       Raw schedule row.
	 * @param int    $template_id    Template ID the context generates from.
	 * @param int    $total_quantity Total posts in the run.
	 * @param int    $slot_time      Scheduled slot timestamp, or 0.
	 * @return AIPS_Generation_Context
	 */
	private function build_slice_context( $template_row, $schedule, int $template_id, int $total_quantity, int $slot_time = 0, string $creation_method = 'scheduled' ) {
		$merged              = AIPS_Template_Entry::merge_schedule( $template_row, $schedule );
		$merged->schedule_id = (int) $schedule->id;
		$merged->template_id = $template_id;
		$merged->name        = $template_row->name;
		$merged->slot_time   = $slot_time;

		$article_structure_id = $this->template_type_selector->select_structure( $merged );

		$entry_source                     = clone $template_row;
		$entry_source->ad_slot_profile_id = $merged->ad_slot_profile_id;

		$template = AIPS_Template_Entry::from_template_and_overrides(
			$template_id,
			$entry_source,
			$total_quantity,
			$article_structure_id
		);

		$topic   = isset( $schedule->topic ) && '' !== $schedule->topic ? (string) $schedule->topic : null;
		$context = new AIPS_Template_Context( $template, null, $topic, $creation_method );
		$context->set_trigger_context( $this->build_schedule_trigger_context( $merged ) );

		return AIPS_Generation_Context_Factory::wrap_in_campaign( $context, absint( $schedule->campaign_id ?? 0 ), $template_id, $template_row, $this->get_schedule_structure( $schedule, $article_structure_id ) );
	}

	/**
	 * Article structure that wins over the campaign's default one.
	 *
	 * @param object   $schedule           Schedule row.
	 * @param int|null $selected_structure Structure selected for the post.
	 * @return int The rotated or chosen structure, or 0 when the schedule asks for neither.
	 */
	private function get_schedule_structure( $schedule, $selected_structure ): int {
		return $this->template_type_selector->rotates_structures( $schedule )
			? (int) $selected_structure
			: $this->template_type_selector->get_own_structure( $schedule );
	}

	/**
	 * Build the generation context an inline run uses for one template.
	 *
	 * @param object   $schedule             Schedule merged with the template it generates from.
	 * @param int      $post_quantity        Posts this template generates in the run.
	 * @param int|null $article_structure_id Article structure for the run.
	 * @param bool     $is_manual            Whether the run was started by hand.
	 * @param object   $template_row         Template row (a campaign template row carries `campaign_overrides`).
	 * @return AIPS_Generation_Context
	 */
	private function build_run_context( $schedule, int $post_quantity, $article_structure_id, bool $is_manual, $template_row ) {
		$template = AIPS_Template_Entry::from_template_and_overrides(
			(int) $schedule->template_id,
			$schedule,
			$post_quantity,
			$article_structure_id
		);

		$topic           = isset( $schedule->topic ) ? $schedule->topic : null;
		$creation_method = $is_manual ? 'manual' : 'scheduled';

		$context = new AIPS_Template_Context( $template, null, $topic, $creation_method );
		$context->set_trigger_context( $this->build_schedule_trigger_context( $schedule ) );

		return AIPS_Generation_Context_Factory::wrap_in_campaign( $context, absint( $schedule->campaign_id ?? 0 ), (int) $schedule->template_id, $template_row, $this->get_schedule_structure( $schedule, $article_structure_id ) );
	}

	/**
	 * Move a campaign_rotate schedule on to its next campaign template.
	 *
	 * @param int        $schedule_id Schedule ID.
	 * @param array|null $plan        Campaign plan for the run.
	 * @return void
	 */
	private function advance_campaign_cursor( int $schedule_id, $plan ): void {
		if ( ! is_array( $plan ) || ! isset( $plan['mode'], $plan['next_cursor'] ) || AIPS_Campaign_Schedule_Plan::ROTATE !== $plan['mode'] ) {
			return;
		}

		$this->repository->update( $schedule_id, array( 'campaign_template_cursor' => (int) $plan['next_cursor'] ) );
	}

	/**
	 * Build trigger context for the schedule execution.
	 *
	 * @param object $schedule
	 * @return array
	 */
	private function build_schedule_trigger_context( $schedule ): array {
		$schedule_id = isset( $schedule->schedule_id ) ? (int) $schedule->schedule_id : null;
		$slot_time   = isset( $schedule->slot_time ) ? (int) $schedule->slot_time : 0;

		return array(
			'source'         => 'schedule',
			'schedule_id'    => $schedule_id,
			'slot_time'      => $slot_time,
			'schedule_slot'  => ( $schedule_id && $slot_time > 0 ) ? sprintf( '%d:%d:0', $schedule_id, $slot_time ) : '',
			'template_id'    => isset( $schedule->template_id ) ? (int) $schedule->template_id : null,
			'trigger_name'   => 'cron_scheduler',
			'correlation_id' => (string) AIPS_Correlation_ID::get(),
			'strategy'       => 'template',
		);
	}

	/**
	 * Main schedule execution logic.
	 *
	 * @param object   $schedule
	 * @param bool     $is_manual
	 * @param int|null $quantity_override
	 * @param bool     $advance_schedule
	 * @param int|null $restore_next_run
	 * @param bool     $is_yielded_resume
	 * @return mixed
	 */
	private function execute_schedule_logic( $schedule, $is_manual = false, $quantity_override = null, $advance_schedule = true, $restore_next_run = null, $is_yielded_resume = false ) {
		$config = AIPS_Config::get_instance();

		if ( $config->is_scheduled_ai_generation_prevented() ) {
			return $this->terminate_run_by_setting(
				$schedule,
				$is_manual,
				$this->resolve_run_quantity( $schedule, $quantity_override ),
				$restore_next_run,
				$config
			);
		}

		if (
			! $is_manual
			&& ! $is_yielded_resume
			&& ! empty( $schedule->frequency )
			&& 'once' !== $schedule->frequency
			&& isset( $schedule->slot_time, $schedule->claimed_next_run )
			&& (int) $schedule->slot_time > 0
		) {
			$slot_base     = (int) $schedule->slot_time;
			$claimed_next  = (int) $schedule->claimed_next_run;
			$expected_next = (int) $this->interval_calculator->calculate_next_timestamp( $schedule->frequency, $slot_base );
			if ( $expected_next > $slot_base && $claimed_next > $expected_next ) {
				$this->record_cron_gap_slots( $schedule, $expected_next, $claimed_next );
			}
		}

		if ( ! $is_manual ) {
			do_action( 'aips_schedule_execution_started', $schedule->schedule_id );

			$this->logger->log( 'Processing schedule: ' . $schedule->schedule_id, 'info', array(
				'template_id'   => $schedule->template_id,
				'template_name' => $schedule->name,
				'topic'         => isset( $schedule->topic ) ? $schedule->topic : '',
			) );
		}

		$post_quantity        = $this->resolve_post_quantity( $schedule, $quantity_override );
		$article_structure_id = $this->template_type_selector->select_structure( $schedule );

		// campaign_rotate and campaign_all schedules generate from their campaign's
		// templates instead of the schedule's own template.
		$campaign_plan = $this->get_campaign_plan()->build( $schedule, $post_quantity, $quantity_override );

		$event_type       = $is_manual ? 'manual_schedule_started' : 'schedule_executed';
		$log_activity_msg = $is_manual
			? sprintf( __( 'Manual execution of schedule "%s" started', 'ai-post-scheduler' ), $schedule->name )
			: sprintf( __( 'Schedule "%s" started execution', 'ai-post-scheduler' ), $schedule->name );

		$history = $this->result_handler->get_or_create_schedule_history( $schedule->schedule_id );

		if ( $history ) {
			$history->record(
				'activity',
				$log_activity_msg,
				array(
					'event_type'   => $event_type,
					'event_status' => 'success',
				),
				null,
				array(
					'schedule_id'          => $schedule->schedule_id,
					'template_id'          => $schedule->template_id,
					'frequency'            => $schedule->frequency,
					'topic'                => isset( $schedule->topic ) ? $schedule->topic : '',
					'article_structure_id' => $article_structure_id,
					'campaign_id'          => is_array( $campaign_plan ) ? $campaign_plan['campaign_id'] : null,
					'campaign_mode'        => is_array( $campaign_plan ) ? $campaign_plan['mode'] : null,
					// For campaign_rotate this is the one template this run uses.
					'campaign_templates'   => is_array( $campaign_plan ) ? $campaign_plan['template_ids'] : null,
				)
			);
		}

		if ( is_wp_error( $campaign_plan ) ) {
			$this->logger->log(
				sprintf( 'Schedule %d: %s', $schedule->schedule_id, $campaign_plan->get_error_message() ),
				'warning'
			);
			$overall_result = $campaign_plan;
		} else {
			$run_quantity  = is_array( $campaign_plan ) ? (int) $campaign_plan['total'] : $post_quantity;
			// A failed run without its own count goes to catch-up with this many posts.
			$schedule->run_quantity = $run_quantity;
			$batch_service = $this->get_batch_queue_service();
			if ( $batch_service->needs_batch_queue( $run_quantity ) ) {
				return $this->dispatch_large_batch( $schedule, $batch_service, $run_quantity, $is_manual, $history, is_array( $campaign_plan ) ? $campaign_plan : null, $advance_schedule );
			}

			if ( is_array( $campaign_plan ) ) {
				list( $overall_result, $batch_finished ) = $this->execute_campaign_run( $schedule, $campaign_plan, $is_manual );
			} else {
				$context           = $this->build_run_context( $schedule, $post_quantity, $article_structure_id, $is_manual, null );
				$context_for_index = $this->template_type_selector->rotates_structures( $schedule )
					? function () use ( $schedule, $post_quantity, $is_manual ) {
						// Each post takes the next structure, so posts of one run differ too.
						return $this->build_run_context( $schedule, $post_quantity, $this->template_type_selector->select_structure( $schedule ), $is_manual, null );
					}
					: null;
				list( $overall_result, $batch_finished ) = $this->execute_batch_progress( $schedule, $context, $post_quantity, $is_manual, $context_for_index );
			}

			if ( ! $is_manual && is_wp_error( $overall_result ) && 'batch_interrupted_timeout' === $overall_result->get_error_code() ) {
				$this->defer_yielded_batch( $schedule, $overall_result, $history );
				return $overall_result;
			}

			if ( ! $is_manual && is_wp_error( $overall_result ) && 'campaign_on_hold' === $overall_result->get_error_code() ) {
				$schedule_id = (int) $schedule->schedule_id;
				if ( 'once' !== $schedule->frequency ) {
					// Otherwise the next regular run would only make the posts missing here.
					$this->repository->clear_batch_progress( $schedule_id );
				}
				$this->repository->update_run_state( $schedule_id, array_merge( (array) $overall_result->get_error_data(), array(
					'status'    => 'cancelled',
					'timestamp' => AIPS_DateTime::now()->toIso8601(),
				) ) );
				$this->logger->log( 'Schedule ' . $schedule_id . ' stopped: ' . $overall_result->get_error_message(), 'info' );
				return $overall_result;
			}

			// A skipped run is finished too; otherwise campaign_rotate would stay on this template.
			if ( is_array( $campaign_plan ) && ( ! is_wp_error( $overall_result ) || AIPS_Schedule_Result_Handler::is_duplicate_skip( $overall_result ) ) ) {
				$this->advance_campaign_cursor( (int) $schedule->schedule_id, $campaign_plan );
			}
		}

		if ( ! $is_manual ) {
			$this->result_handler->handle_post_execution_cleanup( $schedule, $overall_result );
			if (
				! empty( $schedule->frequency )
				&& 'once' !== $schedule->frequency
				&& null !== $restore_next_run
				&& is_wp_error( $overall_result )
				&& $this->result_handler->is_systemic_error( $overall_result )
			) {
				$this->repository->update( $schedule->schedule_id, array( 'next_run' => (int) $restore_next_run ) );
			}
		} else {
			$this->template_type_selector->invalidate_count_cache( $schedule->schedule_id );

			if ( $advance_schedule && ! is_wp_error( $overall_result ) ) {
				$this->mark_manual_run_done( (int) $schedule->schedule_id, (string) $schedule->frequency );
			}
		}

		if ( AIPS_Schedule_Result_Handler::is_duplicate_skip( $overall_result ) ) {
			$this->result_handler->handle_execution_skipped( $schedule, $overall_result, $history, $is_manual );
		} elseif ( is_wp_error( $overall_result ) ) {
			$this->result_handler->handle_execution_failure( $schedule, $overall_result, $history, $is_manual );
		} else {
			$this->result_handler->handle_execution_success( $schedule, $overall_result, $history, $is_manual );
		}

		return $overall_result;
	}

	/**
	 * Defer a yielded batch.
	 *
	 * @param object   $schedule
	 * @param WP_Error $result
	 * @param mixed    $history
	 */
	private function defer_yielded_batch( $schedule, $result, $history ): void {
		$schedule_id = (int) $schedule->schedule_id;
		$data        = (array) $result->get_error_data();
		$now         = AIPS_DateTime::now()->timestamp();
		$resume_at   = $now + AIPS_Config::get_instance()->get_batch_resume_cooldown_seconds();
		$claimed     = isset( $schedule->claimed_next_run ) ? (int) $schedule->claimed_next_run : 0;

		if ( $claimed <= $now ) {
			$claimed = ! empty( $schedule->frequency ) && 'once' !== $schedule->frequency
				? $this->interval_calculator->calculate_next_run( $schedule->frequency, $now )
				: $resume_at + HOUR_IN_SECONDS;
		}

		$prior_run_state = $this->get_decoded_run_state( $schedule );
		$slot_time       = isset( $schedule->slot_time ) && (int) $schedule->slot_time > 0
			? (int) $schedule->slot_time
			: ( isset( $prior_run_state['slot_time'] ) && (int) $prior_run_state['slot_time'] > 0
				? (int) $prior_run_state['slot_time']
				: 0 );
		$run_state_data  = array(
			'status'    => self::RUN_STATE_YIELDED,
			'completed' => isset( $data['completed'] ) ? (int) $data['completed'] : 0,
			'total'     => isset( $data['total'] ) ? (int) $data['total'] : 0,
			'timestamp' => AIPS_DateTime::now()->toIso8601(),
		);
		if ( $slot_time > 0 ) {
			$run_state_data['slot_time'] = $slot_time;
		}
		$run_state       = $this->with_preserved_systemic_attempts( $run_state_data, $prior_run_state );

		if ( $claimed > $resume_at ) {
			$run_state['resume_next_run'] = $claimed;
			$run_state['resume_at']       = $resume_at;
			$this->repository->update_run_state( $schedule_id, $run_state );
			$this->repository->update( $schedule_id, array( 'next_run' => $resume_at ) );

			try {
				$job_manager = AIPS_Container::get_instance()->get_job_manager();
				$job_manager->dispatch(
					AIPS_Job_Registry::TYPE_SCHEDULE_POST_GENERATION,
					array( 'schedule_id' => $schedule_id ),
					array(
						'delay'  => max( 0, $resume_at - $now ),
						'origin' => array(
							'source' => AIPS_Job_Origin::SOURCE_SCHEDULE,
							'method' => AIPS_Generation_Trigger::METHOD_AUTOMATIC,
						),
					)
				);
			} catch ( Throwable $e ) {
				$this->logger->log( 'Failed to queue yielded schedule job: ' . $e->getMessage(), 'error' );
			}
		} else {
			$resume_at = $claimed;
			$this->repository->update_run_state( $schedule_id, $run_state );
		}

		$this->logger->log(
			sprintf(
				'Schedule %d yielded after %d of %d posts to avoid a script timeout; resuming at %d.',
				$schedule_id,
				$run_state['completed'],
				$run_state['total'],
				$resume_at
			),
			'info'
		);

		if ( $history ) {
			$history->record(
				'activity',
				sprintf(
					/* translators: 1: schedule name, 2: completed count, 3: total requested */
					__( 'Schedule "%1$s" yielded after %2$d of %3$d posts to avoid a script timeout; scheduled to resume.', 'ai-post-scheduler' ),
					$schedule->name,
					$run_state['completed'],
					$run_state['total']
				),
				array(
					'event_type'   => 'batch_yielded',
					'event_status' => 'info',
				),
				null,
				array(
					'schedule_id' => $schedule_id,
					'completed'   => $run_state['completed'],
					'total'       => $run_state['total'],
					'resume_at'   => $resume_at,
				)
			);
		}
	}

	/**
	 * Resolve effective post quantity.
	 *
	 * @param object   $schedule
	 * @param int|null $quantity_override
	 * @return int
	 */
	private function resolve_post_quantity( $schedule, $quantity_override = null ): int {
		if ( null !== $quantity_override && (int) $quantity_override > 0 ) {
			return (int) $quantity_override;
		}

		if ( isset( $schedule->post_quantity ) && (int) $schedule->post_quantity > 0 ) {
			return (int) $schedule->post_quantity;
		}

		if ( isset( $schedule->template_id ) ) {
			$template = $this->template_repository->get_by_id( $schedule->template_id );
			if ( $template && isset( $template->post_quantity ) && (int) $template->post_quantity > 0 ) {
				return (int) $template->post_quantity;
			}
		}

		return 1;
	}

	/**
	 * Number of posts one full run creates, across all campaign templates or post type rules.
	 *
	 * @param object   $schedule          Schedule row.
	 * @param int|null $quantity_override Optional manual override.
	 * @return int
	 */
	private function resolve_run_quantity( $schedule, $quantity_override = null ): int {
		$quantity = $this->resolve_post_quantity( $schedule, $quantity_override );
		$plan     = $this->get_campaign_plan()->build( $schedule, $quantity, $quantity_override );

		return is_array( $plan ) ? (int) $plan['total'] : $quantity;
	}

	/**
	 * Terminate run when global AI generation setting is off.
	 *
	 * @param object      $schedule
	 * @param bool        $is_manual
	 * @param int         $post_quantity
	 * @param int|null    $restore_next_run
	 * @param AIPS_Config $config
	 * @return WP_Error
	 */
	private function terminate_run_by_setting( $schedule, $is_manual, $post_quantity, $restore_next_run, $config ) {
		$termination_options = array(
			'total'     => $post_quantity,
			'completed' => 0,
			'run_state' => $this->with_preserved_systemic_attempts( array(), $this->get_decoded_run_state( $schedule ) ),
		);

		if ( null !== $restore_next_run ) {
			$termination_options['restore_next_run'] = (int) $restore_next_run;
		}

		return $this->result_handler->handle_execution_terminated_by_setting(
			$schedule,
			$this->result_handler->get_or_create_schedule_history( $schedule->schedule_id ),
			$is_manual,
			$config->get_scheduled_ai_generation_prevention_label(),
			$termination_options
		);
	}

	/**
	 * Dispatch large batch.
	 *
	 * @param object                   $schedule
	 * @param AIPS_Batch_Queue_Service $batch_service
	 * @param int                      $post_quantity
	 * @param bool                     $is_manual
	 * @param mixed                    $history
	 * @param array|null               $campaign_plan
	 * @param bool                     $advance_schedule Whether a manual run consumes the schedule's occurrence.
	 * @return mixed
	 */
	private function dispatch_large_batch( $schedule, $batch_service, $post_quantity, $is_manual, $history, $campaign_plan = null, $advance_schedule = true ) {
		if ( $this->should_skip_batch_redispatch( $schedule, $batch_service ) ) {
			return $is_manual ? $this->batch_running_error() : null;
		}

		$now             = AIPS_DateTime::now()->timestamp();
		$correlation_id  = (string) AIPS_Correlation_ID::get();
		$prior_run_state = $this->get_decoded_run_state( $schedule );
		$slot_time       = ( ! $is_manual && isset( $schedule->slot_time ) && (int) $schedule->slot_time > 0 )
			? (int) $schedule->slot_time
			: ( $is_manual ? 0 : $now );
		$schedule_id     = (int) $schedule->schedule_id;
		$start_index     = 0;
		$batch_meta      = array( 'done' => array() );
		if ( '' !== AIPS_Job_Scope::get() ) {
			$batch_meta['job_id'] = AIPS_Job_Scope::get();
		}
		if ( $slot_time > 0 ) {
			$batch_meta['slot_time'] = $slot_time;
		}
		if ( $is_manual ) {
			$batch_meta['is_manual'] = true;
			if ( ! $advance_schedule ) {
				$batch_meta['keep_schedule'] = true;
			} elseif ( ! empty( $schedule->restore_next_run ) && ! empty( $schedule->advanced_next_run ) ) {
				$batch_meta['restore_next_run']  = (int) $schedule->restore_next_run;
				$batch_meta['advanced_next_run'] = (int) $schedule->advanced_next_run;
			}
		}
		if ( is_array( $campaign_plan ) ) {
			$batch_meta['campaign_plan'] = $campaign_plan;
		}

		$prior_done = isset( $prior_run_state['done'], $prior_run_state['total'] ) && empty( $prior_run_state['is_manual'] )
			? $this->get_done_indexes( $prior_run_state, 0, (int) $prior_run_state['total'] )
			: null;
		$continues  = false;
		if (
			! $is_manual
			&& 'once' === $schedule->frequency
			&& $prior_done
			&& (int) $prior_run_state['total'] === (int) $post_quantity
			&& count( $prior_done ) < $post_quantity
			&& in_array( $prior_run_state['status'] ?? '', array( 'deferred', 'batch_queued', 'batch_processing' ), true )
		) {
			// A one-time run that was interrupted carries on where it stopped.
			$continues   = true;
			$start_index = $this->first_missing_index( $prior_done, $post_quantity );
			$batch_meta  = array_merge( $batch_meta, array_intersect_key( $prior_run_state, array_flip( array( 'slot_time', 'campaign_plan' ) ) ) );
			$batch_meta['done'] = $prior_done;
		} elseif (
			null !== $prior_done
			&& 'once' !== $schedule->frequency
			&& ! empty( $prior_run_state['slot_time'] )
			&& count( $prior_done ) < (int) $prior_run_state['total']
			&& in_array( $prior_run_state['status'] ?? '', array( 'batch_queued', 'batch_processing' ), true )
		) {
			// The previous batch lost some of its slices: hand the missing posts to catch-up.
			$progress = $this->repository->get_batch_progress( $schedule_id );
			$this->get_missed_runs_repository()->record_missed_slot(
				$schedule_id,
				(int) $prior_run_state['slot_time'],
				'failed_batch_slice',
				(int) $prior_run_state['total'] - count( $prior_done ),
				is_array( $progress ) && ! empty( $progress['post_ids'] ) && is_array( $progress['post_ids'] ) ? $progress['post_ids'] : array()
			);
		}

		$batch_service->clear_pending_slices( $schedule_id );
		if ( ! $continues ) {
			$this->repository->clear_batch_progress( $schedule_id );
		}

		// Saved before dispatch: the first slice is due at once and reads this state.
		$this->repository->update_run_state( $schedule_id, $this->with_preserved_systemic_attempts( array_merge( array(
			'status'         => 'batch_queued',
			'completed'      => count( $batch_meta['done'] ),
			'total'          => $post_quantity,
			'dispatched_at'  => $now,
			'correlation_id' => $correlation_id,
			'timestamp'      => AIPS_DateTime::now()->toIso8601(),
		), $batch_meta ), $prior_run_state ) );

		$dispatch_summary = $batch_service->dispatch(
			$schedule_id,
			$post_quantity - $start_index,
			$now,
			$correlation_id,
			$start_index > 0 ? array(
				'index_offset'   => $start_index,
				'total_override' => $post_quantity,
			) : array()
		);

		if ( is_wp_error( $dispatch_summary ) ) {
			$this->repository->update_run_state( $schedule->schedule_id, $this->with_preserved_systemic_attempts( array_merge( array(
				'status'         => 'failed',
				'error_code'     => $dispatch_summary->get_error_code(),
				'error_message'  => $dispatch_summary->get_error_message(),
				'completed'      => count( $batch_meta['done'] ),
				'total'          => $post_quantity,
				'correlation_id' => $correlation_id,
				'timestamp'      => AIPS_DateTime::now()->toIso8601(),
			), $batch_meta ), $prior_run_state ) );

			$this->logger->log(
				'Batch queue dispatch failed for schedule ' . $schedule->schedule_id . ': ' . $dispatch_summary->get_error_message(),
				'error'
			);

			if ( $history ) {
				$history->record(
					'warning',
					$dispatch_summary->get_error_message(),
					array(
						'event_type'   => 'batch_queue_dispatch_failed',
						'event_status' => 'failed',
					),
					null,
					array(
						'schedule_id'   => $schedule->schedule_id,
						'post_quantity' => $post_quantity,
						'error_code'    => $dispatch_summary->get_error_code(),
					)
				);
			}

			if ( ! $is_manual ) {
				$this->result_handler->handle_post_execution_cleanup( $schedule, $dispatch_summary );
			}
			return $dispatch_summary;
		}

		$this->logger->log(
			sprintf(
				'Large-batch queue dispatched for schedule %d: %d posts in %d batches over %d seconds.',
				$schedule->schedule_id,
				$post_quantity,
				isset( $dispatch_summary['num_batches'] ) ? $dispatch_summary['num_batches'] : 0,
				isset( $dispatch_summary['window_seconds'] ) ? $dispatch_summary['window_seconds'] : 0
			),
			'info'
		);

		if ( $history ) {
			$history->record(
				'activity',
				sprintf(
					/* translators: 1: schedule name, 2: total post count, 3: number of batches */
					__( 'Dispatched %2$d posts for schedule "%1$s" across %3$d background batches to avoid timeout.', 'ai-post-scheduler' ),
					$schedule->name,
					$post_quantity,
					isset( $dispatch_summary['num_batches'] ) ? $dispatch_summary['num_batches'] : 0
				),
				array(
					'event_type'   => 'batch_queue_dispatched',
					'event_status' => 'info',
				),
				null,
				array_merge(
					array(
						'schedule_id'   => $schedule->schedule_id,
						'post_quantity' => $post_quantity,
					),
					$dispatch_summary
				)
			);
		}

		if ( $is_manual ) {
			return $dispatch_summary;
		}
		return null;
	}

	/**
	 * Execute resumable batch progress loop.
	 *
	 * @param object                $schedule
	 * @param AIPS_Template_Context $context
	 * @param int                   $post_quantity
	 * @param bool                  $is_manual
	 * @param callable|null         $context_for_index Optional. Returns the context for a zero-based
	 *                                                 post index (null when its template is gone);
	 *                                                 used instead of $context when given.
	 * @return array{0: int|int[]|WP_Error, 1: bool}
	 */
	public function execute_batch_progress( $schedule, $context, $post_quantity, $is_manual, ?callable $context_for_index = null ): array {
		$config                 = AIPS_Config::get_instance();
		$delay_seconds          = $config->get_generation_delay_seconds();
		$interrupted_by_timeout = false;
		$overall_result         = null;
		$batch_finished         = false;
		$generated_ids          = array();
		$subject_skips          = 0;
		$errors                 = array();

		$schedule_id     = isset( $schedule->schedule_id ) ? (int) $schedule->schedule_id : (int) $schedule->id;
		$prior_run_state = $this->get_decoded_run_state( $schedule );
		$start_index     = 0;
		$previous_posts = 0;
		$previous_ids   = array();

		if ( $is_manual ) {
			// A manual run always starts fresh; never inherit a stale scheduled cursor.
			$this->repository->clear_batch_progress( $schedule_id );
		} else {
			$current_progress = $this->repository->get_batch_progress( $schedule_id );
			if ( $current_progress && isset( $current_progress['last_index'], $current_progress['total'] ) && (int) $current_progress['total'] === $post_quantity ) {
				$last_index = (int) $current_progress['last_index'];
				if ( $last_index >= 0 && $last_index < ( $post_quantity - 1 ) ) {
					$previous_ids   = isset( $current_progress['post_ids'] ) && is_array( $current_progress['post_ids'] )
						? array_map( 'absint', $current_progress['post_ids'] )
						: array();
					$start_index    = $last_index + 1;
					$previous_posts = isset( $current_progress['completed'] )
						? max( count( $previous_ids ), (int) $current_progress['completed'] )
						: $start_index;
				}
			} elseif ( $current_progress ) {
				// Quantity changed since the cursor was written: discard the stale progress.
				$this->repository->clear_batch_progress( $schedule_id );
			}
		}

		$all_post_ids    = $previous_ids;
		$delay           = $is_manual ? 0 : $delay_seconds;
		$loop_started_at = microtime( true );
		$post_manager    = new AIPS_Post_Manager();

		for ( $i = $start_index; $i < $post_quantity; $i++ ) {
			if ( $i > $start_index ) {
				AIPS_Cache::reset_request_cache();
				if ( ! $is_manual && $this->is_campaign_on_hold( $schedule ) ) {
					$completed = $previous_posts + $subject_skips + count( $generated_ids );
					return array(
						new WP_Error(
							'campaign_on_hold',
							__( 'The campaign was paused or archived during the run.', 'ai-post-scheduler' ),
							array(
								'completed' => $completed,
								'total'     => $post_quantity,
							)
						),
						false,
					);
				}
				$done_this_run  = $i - $start_index;
				$avg_seconds    = ( microtime( true ) - $loop_started_at ) / max( 1, $done_this_run );
				$needed_seconds = max( self::MIN_TIME_BUDGET_MARGIN, (int) ceil( $avg_seconds * 1.5 ) + $delay );
				if ( $this->is_time_exhausted( $needed_seconds ) ) {
					$interrupted_by_timeout = true;
					$overall_result         = new WP_Error(
						'batch_interrupted_timeout',
						sprintf(
							__( 'Execution interrupted to prevent script timeout. Completed %1$d of %2$d posts.', 'ai-post-scheduler' ),
							$previous_posts + $subject_skips + count( $generated_ids ),
							$post_quantity
						),
						array(
							'completed' => $previous_posts + $subject_skips + count( $generated_ids ),
							'total'     => $post_quantity,
						)
					);
					break;
				}
				if ( $delay > 0 ) {
					sleep( $delay );
				}
			}

			$item_context = $context_for_index ? $context_for_index( $i ) : $context;
			if ( ! $item_context ) {
				$errors[] = new WP_Error( 'template_not_found', __( 'A campaign template planned for this run is no longer linked or active.', 'ai-post-scheduler' ) );
				break;
			}

			if ( ! $is_manual && isset( $schedule->slot_time ) && (int) $schedule->slot_time > 0 && method_exists( $item_context, 'set_trigger_context' ) ) {
				$trigger_ctx                  = method_exists( $item_context, 'get_trigger_context' ) ? (array) $item_context->get_trigger_context() : array();
				$trigger_ctx['schedule_slot'] = sprintf( '%d:%d:%d', $schedule_id, (int) $schedule->slot_time, $i );
				$item_context->set_trigger_context( $trigger_ctx );

				// Already written, for example by a retry from History while the run was postponed.
				$slot_post_id = $post_manager->get_post_id_for_slot( $trigger_ctx['schedule_slot'] );
				if ( $slot_post_id > 0 ) {
					$generated_ids[] = $slot_post_id;
					$all_post_ids[]  = $slot_post_id;
					$this->repository->update_batch_progress(
						$schedule_id,
						$previous_posts + $subject_skips + count( $generated_ids ),
						$post_quantity,
						$i,
						$all_post_ids
					);
					continue;
				}
			}

			$result = $this->generator->generate_post( $item_context );
			if (is_wp_error($result) && 'aips_duplicate_subject' === $result->get_error_code()) {
				++$subject_skips;
				if (!$is_manual) {
					$this->repository->update_batch_progress($schedule_id, $previous_posts + $subject_skips + count($generated_ids), $post_quantity, $i, $all_post_ids);
				}
				continue;
			}

			if ( is_wp_error( $result ) ) {
				$errors[] = $result;
				if ( ! $is_manual ) {
					$completed_so_far = $previous_posts + $subject_skips + count( $generated_ids );
					$failure_state    = array(
						'status'        => $completed_so_far > 0 ? 'partial' : 'failed',
						'error_code'    => $result->get_error_code(),
						'error_message' => $result->get_error_message(),
						'completed'     => $completed_so_far,
						'total'         => $post_quantity,
						'timestamp'     => AIPS_DateTime::now()->toIso8601(),
					);
					if ( isset( $schedule->slot_time ) && (int) $schedule->slot_time > 0 ) {
						$failure_state['slot_time'] = (int) $schedule->slot_time;
					}
					$this->repository->update_run_state( $schedule_id, $this->with_preserved_systemic_attempts( $failure_state, $prior_run_state ) );
				}
				break;
			}

			$generated_ids[] = $result;
			$all_post_ids[]  = $result;

			if ( ! $is_manual ) {
				$this->repository->update_batch_progress(
					$schedule_id,
					$previous_posts + $subject_skips + count( $generated_ids ),
					$post_quantity,
					$i,
					$all_post_ids
				);
			}
		}

		if ( empty( $errors ) && ! $interrupted_by_timeout ) {
			$batch_finished = true;
			if ( ! $is_manual ) {
				$this->repository->clear_batch_progress( $schedule_id );
				$this->repository->update_run_state( $schedule_id, array(
					'status'    => 'success',
					'completed' => $previous_posts + $subject_skips + count( $generated_ids ),
					'total'     => $post_quantity,
					'timestamp' => AIPS_DateTime::now()->toIso8601(),
				) );
			}
			$overall_result = count( $all_post_ids ) > 1 ? $all_post_ids : ( $all_post_ids[0] ?? null );
			if ($subject_skips && !$all_post_ids) {
				$overall_result = new WP_Error('aips_duplicate_subject', __('All posts skipped due to repeated subjects.', 'ai-post-scheduler'));
			}
		} elseif ( ! empty( $errors ) ) {
			$completed_count    = $previous_posts + $subject_skips + count( $generated_ids );
			$remaining_quantity = max( 1, $post_quantity - $completed_count );
			$first_error        = $errors[0];
			$error_data         = array(
				'remaining_quantity' => $remaining_quantity,
				'post_ids'           => $all_post_ids,
				'completed'          => $completed_count,
				'total'              => $post_quantity,
				'cause_code'         => $first_error->get_error_code(),
			);
			$first_data         = $first_error->get_error_data();
			if ( is_array( $first_data ) && ! empty( $first_data['cause_code'] ) ) {
				$error_data['cause_code'] = (string) $first_data['cause_code'];
			}

			$overall_result = ! empty( $all_post_ids )
				? new WP_Error(
					'batch_partially_failed',
					sprintf(
						/* translators: 1: completed count, 2: total, 3: error message */
						__( '%1$d of %2$d posts generated before error: %3$s', 'ai-post-scheduler' ),
						$completed_count,
						$post_quantity,
						$first_error->get_error_message()
					),
					$error_data
				)
				: $first_error;
		}

		return array( $overall_result, $batch_finished );
	}

	/**
	 * Record intermediate schedule slots skipped during a cron gap.
	 *
	 * @param object $schedule      Schedule object.
	 * @param int    $from_slot     First skipped occurrence timestamp.
	 * @param int    $to_next_run   Exclusive upper bound (new claimed next_run).
	 * @return int Number of slots recorded.
	 */
	private function record_cron_gap_slots( $schedule, int $from_slot, int $to_next_run ): int {
		$cap          = max( 1, (int) apply_filters( 'aips_missed_runs_gap_cap', 100 ) );
		$missed_slots = $this->interval_calculator->get_missed_occurrences(
			(string) $schedule->frequency,
			$from_slot,
			$to_next_run,
			$cap
		);

		if ( empty( $missed_slots ) ) {
			return 0;
		}

		$schedule_id = (int) $schedule->schedule_id;
		$quantity    = $this->resolve_run_quantity( $schedule );
		$missed_repo = $this->get_missed_runs_repository();
		$recorded    = 0;

		foreach ( $missed_slots as $slot_time ) {
			if ( ! AIPS_Schedule_Rules::is_allowed( $schedule, (int) $slot_time ) ) {
				continue;
			}
			if ( $missed_repo->record_missed_slot( $schedule_id, (int) $slot_time, 'cron_gap', $quantity ) ) {
				$recorded++;
			}
		}

		return $recorded;
	}

	/**
	 * Hourly safety sweep: compare expected occurrences since last_success_run
	 * against existing ledger rows and generated posts, queuing missing slots
	 * without generating any posts.
	 *
	 * @return int Number of missed slots queued.
	 */
	public function run_missed_runs_sweep(): int {
		$active_schedules = $this->repository->get_all( true );
		if ( empty( $active_schedules ) ) {
			return 0;
		}

		$now           = AIPS_DateTime::now()->timestamp();
		$cap           = max( 1, (int) apply_filters( 'aips_missed_runs_sweep_cap', 50 ) );
		$missed_repo   = $this->get_missed_runs_repository();
		$post_manager  = new AIPS_Post_Manager();
		$batch_service = $this->get_batch_queue_service();
		$on_hold       = array_flip( AIPS_Campaigns_Repository::instance()->get_on_hold_ids() );
		$queued        = 0;

		foreach ( $active_schedules as $schedule ) {
			if ( empty( $schedule->frequency ) || 'once' === $schedule->frequency ) {
				continue;
			}

			// Slots that pass while the campaign is paused are not missed.
			if ( isset( $on_hold[ (int) ( $schedule->campaign_id ?? 0 ) ] ) ) {
				continue;
			}

			if ( ! AIPS_Campaign_Schedule_Plan::runs_campaign_templates( $schedule ) ) {
				$template = isset( $schedule->template_id ) ? $this->template_repository->get_by_id( $schedule->template_id ) : null;
				if ( ! $template || ( isset( $template->is_active ) && ! $template->is_active ) ) {
					continue;
				}
			}

			$last_success = isset( $schedule->last_success_run ) ? (int) $schedule->last_success_run : 0;
			$next_run     = isset( $schedule->next_run ) ? (int) $schedule->next_run : 0;
			if ( $last_success <= 0 ) {
				continue;
			}

			$from_slot = (int) $this->interval_calculator->calculate_next_timestamp( (string) $schedule->frequency, $last_success );
			$to_bound  = $next_run > 0 ? min( $now, $next_run ) : $now;
			if ( $from_slot <= 0 || $from_slot >= $to_bound ) {
				continue;
			}

			$run_state      = $this->get_decoded_run_state( $schedule );
			$status         = isset( $run_state['status'] ) ? (string) $run_state['status'] : '';
			$postponed      = AIPS_Schedule_Rules::postponed_run( $schedule );
			$in_flight_slot = 0;
			if ( ! empty( $run_state['slot_time'] ) && (int) $run_state['slot_time'] > 0 ) {
				$is_active_batch   = ( 'batch_queued' === $status || 'batch_processing' === $status )
					&& $this->should_skip_batch_redispatch( $schedule, $batch_service );
				$is_yielded        = ( self::RUN_STATE_YIELDED === $status );
				$is_resumable_term = ( AIPS_History_Event_Status::TERMINATED === $status && ! empty( $run_state['resumable'] ) );

				if ( $is_active_batch || $is_yielded || $is_resumable_term ) {
					$in_flight_slot = (int) $run_state['slot_time'];
				}
			}

			$expected_slots = $this->interval_calculator->get_missed_occurrences(
				(string) $schedule->frequency,
				$from_slot,
				$to_bound,
				$cap
			);

			$schedule_id = isset( $schedule->schedule_id ) ? (int) $schedule->schedule_id : (int) $schedule->id;
			$quantity    = $this->resolve_run_quantity( $schedule );

			foreach ( $expected_slots as $slot_time ) {
				if ( ! AIPS_Schedule_Rules::is_allowed( $schedule, (int) $slot_time ) ) {
					continue;
				}
				if ( $in_flight_slot > 0 && $in_flight_slot === (int) $slot_time ) {
					continue;
				}
				if ( $postponed && $postponed['slot_time'] === (int) $slot_time ) {
					continue;
				}
				if ( $missed_repo->has_slot( $schedule_id, (int) $slot_time ) ) {
					continue;
				}
				if ( $post_manager->has_post_for_slot( sprintf( '%d:%d:0', $schedule_id, (int) $slot_time ) ) ) {
					continue;
				}
				if ( $missed_repo->record_missed_slot( $schedule_id, (int) $slot_time, 'safety_sweep', $quantity ) ) {
					$queued++;
				}
			}
		}

		return $queued;
	}
}

<?php
/**
 * Schedule Generation Service
 *
 * Facade for scheduled post generation: job-slice routing, claim-first locking,
 * budget-aware resumable batch processing, and integration with AIPS_Job_Manager.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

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
	 * @var AIPS_Schedule_Batch_Slice_Service
	 */
	private $batch_slice;

	/**
	 * @var AIPS_Schedule_Run_Executor
	 */
	private $run_executor;

	/**
	 * @var AIPS_Schedule_Due_Queue_Service
	 */
	private $due_queue;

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

		$this->batch_slice = new AIPS_Schedule_Batch_Slice_Service(
			$this->repository,
			$this->template_repository,
			$this->generator,
			$this->history_service,
			$this->history_repository,
			$this->interval_calculator,
			$this->template_type_selector,
			$this->logger,
			$this->runner,
			$this->result_handler,
			$this->cron_manager
		);
		$this->run_executor = new AIPS_Schedule_Run_Executor(
			$this->repository,
			$this->template_repository,
			$this->history_service,
			$this->interval_calculator,
			$this->template_type_selector,
			$this->logger,
			$this->result_handler,
			$this->batch_slice
		);
		$this->due_queue = new AIPS_Schedule_Due_Queue_Service(
			$this->repository,
			$this->interval_calculator,
			$this->logger,
			$this->runner,
			$this->run_executor,
			$this->batch_slice
		);
	}

	/**
	 * Set generator (useful for testing or late injection).
	 *
	 * @param AIPS_Generator $generator
	 */
	public function set_generator( $generator ) {
		$this->generator = $generator;
		$this->batch_slice->set_generator( $generator );
	}

	/**
	 * Set schedule repository.
	 *
	 * @param AIPS_Schedule_Repository_Interface $repository
	 */
	public function set_repository( AIPS_Schedule_Repository_Interface $repository ) {
		$this->repository = $repository;
		$this->batch_slice->set_repository( $repository );
		$this->run_executor->set_repository( $repository );
		$this->due_queue->set_repository( $repository );
	}

	/**
	 * Set template repository.
	 *
	 * @param AIPS_Template_Repository $repository
	 */
	public function set_template_repository( $repository ) {
		$this->template_repository = $repository;
		$this->batch_slice->set_template_repository( $repository );
		$this->run_executor->set_template_repository( $repository );
	}

	/**
	 * Set execution runner.
	 *
	 * @param AIPS_Generation_Execution_Runner $runner
	 */
	public function set_runner( $runner ) {
		$this->runner = $runner;
		$this->batch_slice->set_runner( $runner );
		$this->due_queue->set_runner( $runner );
	}

	/**
	 * Set batch queue service.
	 *
	 * @param AIPS_Batch_Queue_Service $service
	 */
	public function set_batch_queue_service( AIPS_Batch_Queue_Service $service ) {
		$this->batch_queue_service = $service;
		$this->batch_slice->set_batch_queue_service( $service );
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

			$this->process_batch_slice( $schedule_id, $start_index, $batch_size, $total_quantity, $correlation_id );
			return AIPS_Job_Slice_Result::success( $batch_size );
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
				return AIPS_Job_Slice_Result::success( 1 );
			}
			$result = $this->execute_schedule_with_lock( $schedule );
		}

		if ( is_wp_error( $result ) ) {
			// A yielded (timeout) or cleanly-terminated (AI generation disabled) run is not a
			// failure: mark the slice successful so the job is not flagged failed in wp_aips_jobs.
			$error_code = $result->get_error_code();
			if ( in_array( $error_code, array( 'batch_interrupted_timeout', 'ai_calls_disabled' ), true ) ) {
				$data = (array) $result->get_error_data();
				$flag = ( 'batch_interrupted_timeout' === $error_code ) ? 'yielded' : 'terminated';
				return AIPS_Job_Slice_Result::success( isset( $data['completed'] ) ? (int) $data['completed'] : 0, array( $flag => true ) );
			}
			return AIPS_Job_Slice_Result::failure( array( $result->get_error_message() ) );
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
	 * @return void
	 */
	public function process_batch_slice(
		int $schedule_id,
		int $start_index,
		int $batch_size,
		int $total_quantity,
		string $correlation_id = ''
	): void {
		$this->batch_slice->process_batch_slice( $schedule_id, $start_index, $batch_size, $total_quantity, $correlation_id );
	}

	/**
	 * Process scheduled posts that are due.
	 *
	 * @return void
	 */
	public function process_due_schedules(): void {
		$this->due_queue->process_due_schedules();
	}

	/**
	 * Run one schedule queued by process_due_schedules() or by a yielded batch.
	 *
	 * @param int $schedule_id Schedule ID.
	 * @return void
	 */
	public function process_queued_due_schedule( $schedule_id ): void {
		$this->due_queue->process_queued_due_schedule( $schedule_id );
	}

	/**
	 * Run a specific schedule immediately.
	 *
	 * @param int      $schedule_id
	 * @param int|null $quantity_override
	 * @param bool     $advance_schedule
	 * @return int|int[]|WP_Error
	 */
	public function process_single_schedule( $schedule_id, $quantity_override = null, $advance_schedule = true ) {
		return $this->run_executor->process_single_schedule( $schedule_id, $quantity_override, $advance_schedule );
	}

	/**
	 * Execute a schedule with claim-first locking.
	 *
	 * @param object $schedule Schedule object.
	 * @return mixed
	 */
	public function execute_schedule_with_lock( $schedule ) {
		return $this->due_queue->execute_schedule_with_lock( $schedule );
	}

	/**
	 * Execute resumable batch progress loop.
	 *
	 * @param object                $schedule
	 * @param AIPS_Template_Context $context
	 * @param int                   $post_quantity
	 * @param bool                  $is_manual
	 * @return array{0: int|int[]|WP_Error, 1: bool}
	 */
	public function execute_batch_progress( $schedule, $context, $post_quantity, $is_manual ): array {
		return $this->batch_slice->execute_batch_progress( $schedule, $context, $post_quantity, $is_manual );
	}

	/**
	 * Defer a yielded batch.
	 *
	 * Kept as a private wrapper so existing ReflectionMethod tests continue to target this class.
	 *
	 * @param object   $schedule
	 * @param WP_Error $result
	 * @param mixed    $history
	 */
	private function defer_yielded_batch( $schedule, $result, $history ): void {
		$this->batch_slice->defer_yielded_batch( $schedule, $result, $history );
	}
}

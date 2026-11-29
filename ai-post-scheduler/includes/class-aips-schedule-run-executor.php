<?php
/**
 * Single-run schedule executor collaborator for AIPS_Schedule_Generation_Service.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Schedule_Run_Executor {

	/** @var AIPS_Schedule_Repository_Interface */
	private $repository;

	/** @var AIPS_Template_Repository */
	private $template_repository;

	/** @var AIPS_History_Service_Interface */
	private $history_service;

	/** @var AIPS_Interval_Calculator */
	private $interval_calculator;

	/** @var AIPS_Template_Type_Selector */
	private $template_type_selector;

	/** @var AIPS_Logger_Interface */
	private $logger;

	/** @var AIPS_Schedule_Result_Handler */
	private $result_handler;

	/** @var AIPS_Schedule_Batch_Slice_Service */
	private $batch_slice;


	public function __construct(
		$repository,
		$template_repository,
		$history_service,
		$interval_calculator,
		$template_type_selector,
		$logger,
		$result_handler,
		AIPS_Schedule_Batch_Slice_Service $batch_slice
	) {
		$this->repository             = $repository;
		$this->template_repository    = $template_repository;
		$this->history_service        = $history_service;
		$this->interval_calculator    = $interval_calculator;
		$this->template_type_selector = $template_type_selector;
		$this->logger                 = $logger;
		$this->result_handler         = $result_handler;
		$this->batch_slice            = $batch_slice;
	}

	public function set_repository( $repository ) {
		$this->repository = $repository;
	}

	public function set_template_repository( $repository ) {
		$this->template_repository = $repository;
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
		$schedule = $this->repository->get_by_id( $schedule_id );

		if ( ! $schedule ) {
			return new WP_Error( 'schedule_not_found', __( 'Schedule not found.', 'ai-post-scheduler' ) );
		}

		$template_data = $this->template_repository->get_by_id( $schedule->template_id );

		if ( ! $template_data ) {
			return new WP_Error( 'template_not_found', __( 'Template not found.', 'ai-post-scheduler' ) );
		}

		$schedule_with_template = (object) array_merge( (array) $template_data, (array) $schedule );
		$schedule_with_template->schedule_id = $schedule->id;
		$schedule_with_template->name        = $template_data->name;
		$original_next_run = isset( $schedule->next_run ) ? (int) $schedule->next_run : null;

		if ( $advance_schedule && 'once' !== $schedule->frequency ) {
			$base_run = ! empty( $schedule->next_run ) ? (int) $schedule->next_run : AIPS_DateTime::now()->timestamp();
			// Always advance strictly past "now" (and past the base), so running a healthy
			// future schedule does not leave next_run unchanged.
			$next_run = $this->interval_calculator->calculate_next_occurrence_after(
				$schedule->frequency,
				$base_run,
				max( AIPS_DateTime::now()->timestamp(), $base_run ) + 1
			);
			$this->repository->update( $schedule->id, array( 'next_run' => $next_run ) );
		}

		AIPS_Correlation_ID::generate();

		try {
			$result = $this->execute_schedule_logic( $schedule_with_template, true, $quantity_override, $advance_schedule, $original_next_run );
		} finally {
			AIPS_Correlation_ID::reset();
		}
		return $result;
	}
	/**
	 * Main schedule execution logic.
	 *
	 * @param object   $schedule
	 * @param bool     $is_manual
	 * @param int|null $quantity_override
	 * @param bool     $advance_schedule
	 * @param int|null $restore_next_run
	 * @return mixed
	 */
	public function execute_schedule_logic( $schedule, $is_manual = false, $quantity_override = null, $advance_schedule = true, $restore_next_run = null ) {
		$config = AIPS_Config::get_instance();

		if ( $config->is_scheduled_ai_generation_prevented() ) {
			return $this->terminate_run_by_setting(
				$schedule,
				$is_manual,
				$this->resolve_post_quantity( $schedule, $quantity_override ),
				$restore_next_run,
				$config
			);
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
				)
			);
		}

		$batch_service = $this->batch_slice->get_batch_queue_service();
		if ( $batch_service->needs_batch_queue( $post_quantity ) ) {
			return $this->batch_slice->dispatch_large_batch( $schedule, $batch_service, $post_quantity, $is_manual, $history );
		}

		$template = AIPS_Template_Entry::from_template_and_overrides(
			(int) $schedule->template_id,
			$schedule,
			$post_quantity,
			$article_structure_id
		);

		$topic           = isset( $schedule->topic ) ? $schedule->topic : null;
		$creation_method = $is_manual ? 'manual' : 'scheduled';

		$context = new AIPS_Template_Context( $template, null, $topic, $creation_method );
		$context->set_trigger_context( $this->batch_slice->build_schedule_trigger_context( $schedule ) );

		list( $overall_result, $batch_finished ) = $this->batch_slice->execute_batch_progress( $schedule, $context, $post_quantity, $is_manual );

		if ( ! $is_manual && is_wp_error( $overall_result ) && 'batch_interrupted_timeout' === $overall_result->get_error_code() ) {
			$this->batch_slice->defer_yielded_batch( $schedule, $overall_result, $history );
			return $overall_result;
		}

		if ( ! $is_manual ) {
			$this->result_handler->handle_post_execution_cleanup( $schedule, $overall_result );
		} else {
			$this->template_type_selector->invalidate_count_cache( $schedule->schedule_id );

			if ( $advance_schedule && ! is_wp_error( $overall_result ) ) {
				$this->repository->update_last_run( $schedule->schedule_id, AIPS_DateTime::now()->timestamp() );
				if ( 'once' === $schedule->frequency ) {
					$this->repository->update( $schedule->schedule_id, array(
						'is_active' => 0,
						'status'    => 'completed',
					) );
				}
			}
		}

		if ( is_wp_error( $overall_result ) ) {
			$this->result_handler->handle_execution_failure( $schedule, $overall_result, $history, $is_manual );
		} else {
			$this->result_handler->handle_execution_success( $schedule, $overall_result, $history, $is_manual );
		}

		return $overall_result;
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
		);

		if ( null !== $restore_next_run ) {
			$termination_options['restore_next_run'] = (int) $restore_next_run;
		}

		if ( ! $is_manual && isset( $schedule->frequency ) && 'once' !== $schedule->frequency ) {
			$termination_options['update_last_run'] = true;
		}

		return $this->result_handler->handle_execution_terminated_by_setting(
			$schedule,
			$this->result_handler->get_or_create_schedule_history( $schedule->schedule_id ),
			$is_manual,
			$config->get_scheduled_ai_generation_prevention_label(),
			$termination_options
		);
	}

}

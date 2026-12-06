<?php
/**
 * Schedule Catch-Up Service
 *
 * Executes missed-run ledger slots within safety budgets without flooding
 * the site or duplicating already-created posts. Off by default (`off`).
 *
 * @package AI_Post_Scheduler
 * @since 3.8.5
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AIPS_Schedule_Catchup_Service
 */
class AIPS_Schedule_Catchup_Service {

	/** @var AIPS_Schedule_Missed_Runs_Repository */
	private $missed_repo;

	/** @var AIPS_Schedule_Repository_Interface */
	private $schedule_repo;

	/** @var AIPS_Template_Repository */
	private $template_repo;

	/** @var AIPS_Generator */
	private $generator;

	/** @var AIPS_Resilience_Service */
	private $resilience;

	/** @var AIPS_Post_Manager */
	private $post_manager;

	/** @var AIPS_Interval_Calculator */
	private $interval_calculator;

	/** @var AIPS_Recovery_Budget */
	private $budget;

	/** @var AIPS_Logger_Interface */
	private $logger;

	/**
	 * Constructor.
	 */
	public function __construct(
		?AIPS_Schedule_Missed_Runs_Repository $missed_repo = null,
		?AIPS_Schedule_Repository_Interface $schedule_repo = null,
		$template_repo = null,
		$generator = null,
		?AIPS_Resilience_Service $resilience = null,
		?AIPS_Post_Manager $post_manager = null,
		?AIPS_Interval_Calculator $interval_calculator = null,
		?AIPS_Recovery_Budget $budget = null,
		?AIPS_Logger_Interface $logger = null
	) {
		$container                 = AIPS_Container::get_instance();
		$this->missed_repo         = $missed_repo ?: new AIPS_Schedule_Missed_Runs_Repository();
		$this->schedule_repo       = $schedule_repo ?: ( $container->has( AIPS_Schedule_Repository_Interface::class ) ? $container->make( AIPS_Schedule_Repository_Interface::class ) : new AIPS_Schedule_Repository() );
		$this->template_repo       = $template_repo ?: new AIPS_Template_Repository();
		$this->generator           = $generator ?: new AIPS_Generator();
		$this->resilience          = $resilience ?: ( $container->has( AIPS_Resilience_Service::class ) ? $container->make( AIPS_Resilience_Service::class ) : new AIPS_Resilience_Service() );
		$this->post_manager        = $post_manager ?: new AIPS_Post_Manager();
		$this->interval_calculator = $interval_calculator ?: new AIPS_Interval_Calculator();
		$this->budget              = $budget ?: new AIPS_Recovery_Budget( $this->resilience );
		$this->logger              = $logger ?: ( $container->has( AIPS_Logger_Interface::class ) ? $container->make( AIPS_Logger_Interface::class ) : new AIPS_Logger() );
	}

	/**
	 * Cron entry point (runs every 15 minutes or 60s after breaker close).
	 *
	 * Only executes when `aips_catchup_mode` is `'auto'`.
	 *
	 * @return array Summary of tick execution.
	 */
	public function process_scheduled_tick(): array {
		$mode = (string) AIPS_Config::get_instance()->get_option( 'aips_catchup_mode', 'off' );
		if ( 'auto' !== $mode ) {
			return array( 'status' => 'skipped', 'reason' => 'mode_' . $mode, 'posts_created' => 0 );
		}

		return $this->run_tick();
	}

	/**
	 * Manual admin trigger (callable in `'manual'` or `'auto'` mode).
	 *
	 * @param int|null $schedule_id Optional schedule ID to restrict catch-up to.
	 * @return array Summary of tick execution.
	 */
	public function run_manual_catchup( ?int $schedule_id = null ): array {
		$mode = (string) AIPS_Config::get_instance()->get_option( 'aips_catchup_mode', 'off' );
		if ( 'off' === $mode ) {
			return array( 'status' => 'skipped', 'reason' => 'mode_off', 'posts_created' => 0 );
		}

		return $this->run_tick( $schedule_id );
	}

	/**
	 * Dry-run preview of pending catch-up slots (creates zero posts).
	 *
	 * @param int|null $schedule_id Optional schedule ID filter.
	 * @return array
	 */
	public function preview( ?int $schedule_id = null ): array {
		$pending = $schedule_id
			? $this->missed_repo->get_pending_for_schedule( $schedule_id )
			: $this->missed_repo->get_pending( 100 );

		$total_posts = 0;
		foreach ( $pending as $row ) {
			$total_posts += max( 1, (int) $row->remaining_quantity );
		}

		$max_per_tick = max( 1, (int) AIPS_Config::get_instance()->get_option( 'aips_catchup_max_posts_per_tick', 3 ) );
		$budget_info  = $this->budget->calculate( $max_per_tick );
		$calls_per    = max( 1, (int) apply_filters( 'aips_recovery_ai_calls_per_post', 6 ) );

		return array(
			'slots'               => count( $pending ),
			'posts'               => $total_posts,
			'estimated_ai_calls'  => $total_posts * $calls_per,
			'breaker_blocking'    => $budget_info['breaker_blocking'],
			'limiter_headroom'    => $budget_info['limiter_headroom'],
			'rate_limit_headroom' => $budget_info['rate_limit_headroom'],
			'tick_budget'         => $budget_info['budget'],
		);
	}

	/**
	 * Skip pending ledger slots (optionally filtered to one schedule).
	 *
	 * @param int|null $schedule_id Optional schedule ID.
	 * @return int Number of slots marked skipped.
	 */
	public function skip_slots( ?int $schedule_id = null ): int {
		$pending = $schedule_id
			? $this->missed_repo->get_pending_for_schedule( $schedule_id )
			: $this->missed_repo->get_pending( 200 );

		$skipped = 0;
		foreach ( $pending as $row ) {
			if ( $this->missed_repo->update_status( (int) $row->id, 'skipped' ) ) {
				$skipped++;
			}
		}

		return $skipped;
	}

	/**
	 * Execute one catch-up tick under lock.
	 *
	 * @param int|null $schedule_id Optional schedule ID filter.
	 * @return array
	 */
	public function run_tick( ?int $schedule_id = null ): array {
		$lock_result = AIPS_Lock::with_lock( 'aips_catchup', function () use ( $schedule_id ) {
			return $this->do_run_tick( $schedule_id );
		}, 300 );

		if ( is_wp_error( $lock_result ) ) {
			return array( 'status' => 'locked', 'posts_created' => 0 );
		}

		return $lock_result;
	}

	/**
	 * Internal tick execution.
	 *
	 * @param int|null $schedule_id Optional schedule ID filter.
	 * @return array
	 */
	private function do_run_tick( ?int $schedule_id = null ): array {
		$now = AIPS_DateTime::now()->timestamp();

		// Regular due schedules have priority over catch-up.
		$due_regular = $this->schedule_repo->get_due_schedules( $now, 1 );
		if ( ! empty( $due_regular ) ) {
			$this->logger->log( 'Regular due schedules pending; deferring catch-up tick.', 'info' );
			return array( 'status' => 'deferred_for_regular', 'posts_created' => 0 );
		}

		$config         = AIPS_Config::get_instance();
		$max_per_tick   = max( 1, (int) $config->get_option( 'aips_catchup_max_posts_per_tick', 3 ) );
		$max_age_hours  = max( 1, (int) $config->get_option( 'aips_catchup_max_age_hours', 168 ) );
		$max_attempts   = max( 1, (int) $config->get_option( 'aips_catchup_max_attempts', 3 ) );
		$include_paused = (bool) $config->get_option( 'aips_catchup_include_paused', false );

		$budget_info = $this->budget->calculate( $max_per_tick );
		$remaining   = (int) $budget_info['budget'];

		if ( $remaining <= 0 ) {
			return array( 'status' => 'zero_budget', 'posts_created' => 0 );
		}

		$pending = $schedule_id
			? $this->missed_repo->get_pending_for_schedule( $schedule_id )
			: $this->missed_repo->get_pending( 50, $now );

		if ( empty( $pending ) ) {
			return array( 'status' => 'empty', 'posts_created' => 0 );
		}

		$posts_created      = 0;
		$expired_count      = 0;
		$handled_schedules  = array();
		$delay_seconds      = (int) $config->get_generation_delay_seconds();

		foreach ( $pending as $slot ) {
			if ( $remaining <= 0 ) {
				break;
			}

			$sid = (int) $slot->schedule_id;

			// At most one slot per schedule per tick.
			if ( isset( $handled_schedules[ $sid ] ) ) {
				continue;
			}

			$schedule = $this->schedule_repo->get_by_id( $sid );
			if ( ! $schedule ) {
				$this->missed_repo->update_status( (int) $slot->id, 'skipped' );
				continue;
			}

			if ( ! $include_paused && empty( $schedule->is_active ) ) {
				continue;
			}

			if ( $this->is_batch_active( $schedule ) ) {
				continue;
			}

			$template = $this->template_repo->get_by_id( $schedule->template_id );
			if ( ! $template || ( isset( $template->is_active ) && ! $template->is_active ) ) {
				continue;
			}

			// Check expiry: min(2 * interval, max_age_hours), filterable per template.
			$slot_max_hours = $this->resolve_slot_max_age_hours( $schedule, $template, $max_age_hours );
			if ( ( $now - (int) $slot->slot_time ) > ( $slot_max_hours * HOUR_IN_SECONDS ) ) {
				$this->missed_repo->update_status( (int) $slot->id, 'expired' );
				$expired_count++;
				continue;
			}

			$handled_schedules[ $sid ] = true;
			$slot_result               = $this->run_catchup_slot( $slot, $schedule, $template, $remaining, $max_attempts, $delay_seconds );
			$posts_created            += $slot_result['created'];
			$remaining                -= $slot_result['created'];

			if ( ! empty( $slot_result['systemic_stop'] ) ) {
				break;
			}
		}

		if ( $expired_count > 0 ) {
			do_action( 'aips_catchup_expired', array(
				'expired_count' => $expired_count,
				'dedupe_key'    => 'catchup_expired',
				'dedupe_window' => 3600,
			) );
		}

		if ( $posts_created > 0 ) {
			do_action( 'aips_catchup_summary', array(
				'posts_created' => $posts_created,
				'dedupe_key'    => 'catchup_summary_' . gmdate( 'YmdH' ),
				'dedupe_window' => 900,
			) );
		}

		return array(
			'status'        => 'completed',
			'posts_created' => $posts_created,
			'expired'       => $expired_count,
		);
	}

	/**
	 * Execute a single missed-run ledger slot.
	 *
	 * Never calls `process_single_schedule()`. Checks `_aips_schedule_slot` before
	 * generating each post index for crash-after-insert idempotency.
	 *
	 * @param object $slot          Ledger row.
	 * @param object $schedule      Schedule row.
	 * @param object $template      Template row.
	 * @param int    $max_to_create Budget remaining for this tick.
	 * @param int    $max_attempts  Max non-systemic attempts.
	 * @param int    $delay_seconds Delay between posts.
	 * @return array{created: int, systemic_stop: bool}
	 */
	public function run_catchup_slot(
		object $slot,
		object $schedule,
		object $template,
		int $max_to_create,
		int $max_attempts = 3,
		int $delay_seconds = 0
	): array {
		$slot_id     = (int) $slot->id;
		$schedule_id = (int) $schedule->id;
		$slot_time   = (int) $slot->slot_time;

		if ( ! $this->missed_repo->claim_slot( $slot_id, 900 ) ) {
			return array( 'created' => 0, 'systemic_stop' => false );
		}

		$existing_post_ids = ! empty( $slot->post_ids ) ? json_decode( (string) $slot->post_ids, true ) : array();
		if ( ! is_array( $existing_post_ids ) ) {
			$existing_post_ids = array();
		}

		$remaining_qty = max( 1, (int) $slot->remaining_quantity );
		$total_qty     = count( $existing_post_ids ) + $remaining_qty;
		$start_index   = count( $existing_post_ids );

		$schedule_obj              = (object) array_merge( (array) $template, (array) $schedule );
		$schedule_obj->schedule_id = $schedule_id;
		$schedule_obj->name        = $template->name;

		$template_entry = AIPS_Template_Entry::from_template_and_overrides(
			(int) $schedule->template_id,
			$schedule_obj,
			$total_qty,
			isset( $schedule->article_structure_id ) ? (int) $schedule->article_structure_id : 0
		);

		$topic   = isset( $schedule->topic ) && '' !== $schedule->topic ? (string) $schedule->topic : null;
		$context = new AIPS_Template_Context( $template_entry, null, $topic, 'catchup' );

		$created_this_tick = 0;
		$now               = AIPS_DateTime::now()->timestamp();

		for ( $i = $start_index; $i < $total_qty; $i++ ) {
			if ( $created_this_tick >= $max_to_create ) {
				break;
			}

			$slot_key = sprintf( '%d:%d:%d', $schedule_id, $slot_time, $i );
			if ( $this->post_manager->has_post_for_slot( $slot_key ) ) {
				$remaining_qty = max( 0, $remaining_qty - 1 );
				continue;
			}

			if ( $created_this_tick > 0 && $delay_seconds > 0 ) {
				sleep( $delay_seconds );
			}

			$context->set_trigger_context( array(
				'source'             => 'catchup',
				'schedule_id'        => $schedule_id,
				'slot_time'          => $slot_time,
				'schedule_slot'      => $slot_key,
				'template_id'        => (int) $schedule->template_id,
				'trigger_name'       => 'catchup_worker',
				'correlation_id'     => (string) AIPS_Correlation_ID::get(),
				'strategy'           => 'template',
				'original_slot_time' => $slot_time,
			) );

			$result = $this->generator->generate_post( $context );

			if ( is_wp_error( $result ) ) {
				$is_systemic = $this->is_systemic_error( $result );
				if ( $is_systemic ) {
					$backoff = $this->calculate_backoff_seconds( max( 1, (int) $slot->attempts + 1 ) );
					$this->missed_repo->defer_slot( $slot_id, $now + $backoff, false, $remaining_qty, $existing_post_ids );
					return array( 'created' => $created_this_tick, 'systemic_stop' => true );
				}

				$new_attempts = (int) $slot->attempts + 1;
				if ( $new_attempts >= $max_attempts ) {
					$this->missed_repo->update_status( $slot_id, 'failed' );
					do_action( 'aips_catchup_failed', array(
						'schedule_id'   => $schedule_id,
						'slot_time'     => $slot_time,
						'error_message' => $result->get_error_message(),
						'dedupe_key'    => 'catchup_failed_' . $schedule_id . '_' . $slot_time,
						'dedupe_window' => 3600,
					) );
				} else {
					$backoff = $this->calculate_backoff_seconds( $new_attempts );
					$this->missed_repo->defer_slot( $slot_id, $now + $backoff, true, $remaining_qty, $existing_post_ids );
				}
				return array( 'created' => $created_this_tick, 'systemic_stop' => false );
			}

			$existing_post_ids[] = (int) $result;
			$created_this_tick++;
			$remaining_qty = max( 0, $remaining_qty - 1 );
		}

		if ( $remaining_qty <= 0 ) {
			$this->missed_repo->mark_done( $slot_id, $existing_post_ids );
			$this->schedule_repo->update_last_success_run( $schedule_id, $now );
			if ( isset( $schedule->frequency ) && 'once' === $schedule->frequency ) {
				$this->schedule_repo->delete( $schedule_id );
			}
		} else {
			$this->missed_repo->defer_slot( $slot_id, $now, false, $remaining_qty, $existing_post_ids );
		}

		return array( 'created' => $created_this_tick, 'systemic_stop' => false );
	}

	/**
	 * Check whether a schedule currently has an active large-batch queue running.
	 *
	 * @param object $schedule Schedule row.
	 * @return bool
	 */
	private function is_batch_active( object $schedule ): bool {
		if ( empty( $schedule->run_state ) ) {
			return false;
		}
		$run_state = is_string( $schedule->run_state ) ? json_decode( $schedule->run_state, true ) : (array) $schedule->run_state;
		if ( ! is_array( $run_state ) || empty( $run_state['status'] ) ) {
			return false;
		}
		return in_array( $run_state['status'], array( 'batch_queued', 'batch_processing' ), true );
	}

	/**
	 * Resolve max catch-up age in hours for a schedule/template.
	 *
	 * @param object $schedule      Schedule row.
	 * @param object $template      Template row.
	 * @param int    $max_age_hours Global cap in hours.
	 * @return int
	 */
	private function resolve_slot_max_age_hours( object $schedule, object $template, int $max_age_hours ): int {
		$interval_seconds = $this->interval_calculator->get_interval_duration( (string) $schedule->frequency );
		$interval_hours   = $interval_seconds > 0 ? (int) ceil( $interval_seconds / HOUR_IN_SECONDS ) : 24;
		$default_hours    = min( 2 * $interval_hours, $max_age_hours );

		return max( 1, (int) apply_filters( 'aips_catchup_template_max_age_hours', $default_hours, $template, $schedule ) );
	}

	/**
	 * Determine if an error is systemic (breaker, rate limit, quota, limiter, no connector).
	 *
	 * @param WP_Error $error Error instance.
	 * @return bool
	 */
	private function is_systemic_error( WP_Error $error ): bool {
		if ( class_exists( 'AIPS_AI_Error_Classifier' ) && method_exists( 'AIPS_AI_Error_Classifier', 'is_systemic_generation_error' ) ) {
			return AIPS_AI_Error_Classifier::is_systemic_generation_error( $error );
		}

		$codes = array(
			'circuit_breaker_open',
			'rate_limit_exceeded',
			'insufficient_quota',
			'ai_unavailable',
			'no_connector',
			'aips_generation_rate_limit_exceeded',
		);

		$code = (string) $error->get_error_code();
		if ( in_array( $code, $codes, true ) ) {
			return true;
		}

		$data = $error->get_error_data();
		return is_array( $data ) && ! empty( $data['cause_code'] ) && in_array( (string) $data['cause_code'], $codes, true );
	}

	/**
	 * Exponential backoff between 15m and 6h.
	 *
	 * @param int $attempt Attempt number (1-based).
	 * @return int Seconds.
	 */
	private function calculate_backoff_seconds( int $attempt ): int {
		return min( 6 * HOUR_IN_SECONDS, 900 * (int) pow( 2, max( 0, $attempt - 1 ) ) );
	}
}

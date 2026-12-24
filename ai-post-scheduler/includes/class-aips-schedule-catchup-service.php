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

	/** @var AIPS_Template_Type_Selector */
	private $template_type_selector;

	/**
	 * Constructor.
	 *
	 * @param AIPS_Schedule_Missed_Runs_Repository|null $missed_repo            Missed-runs repository.
	 * @param AIPS_Schedule_Repository_Interface|null   $schedule_repo          Schedule repository.
	 * @param AIPS_Template_Repository|null             $template_repo          Template repository.
	 * @param AIPS_Generator|null                       $generator              Post generator.
	 * @param AIPS_Resilience_Service|null              $resilience             Resilience service.
	 * @param AIPS_Post_Manager|null                    $post_manager           Post manager.
	 * @param AIPS_Interval_Calculator|null             $interval_calculator    Interval calculator.
	 * @param AIPS_Recovery_Budget|null                 $budget                 Recovery budget.
	 * @param AIPS_Logger_Interface|null                $logger                 Logger.
	 * @param AIPS_Template_Type_Selector|null          $template_type_selector Template type selector.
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
		?AIPS_Logger_Interface $logger = null,
		?AIPS_Template_Type_Selector $template_type_selector = null
	) {
		$container                    = AIPS_Container::get_instance();
		$this->missed_repo            = $missed_repo ?: new AIPS_Schedule_Missed_Runs_Repository();
		$this->schedule_repo          = $schedule_repo ?: ( $container->has( AIPS_Schedule_Repository_Interface::class ) ? $container->make( AIPS_Schedule_Repository_Interface::class ) : new AIPS_Schedule_Repository() );
		$this->template_repo          = $template_repo ?: new AIPS_Template_Repository();
		$this->generator              = $generator ?: new AIPS_Generator();
		$this->resilience             = $resilience ?: ( $container->has( AIPS_Resilience_Service::class ) ? $container->make( AIPS_Resilience_Service::class ) : new AIPS_Resilience_Service() );
		$this->post_manager           = $post_manager ?: new AIPS_Post_Manager();
		$this->interval_calculator    = $interval_calculator ?: new AIPS_Interval_Calculator();
		$this->budget                 = $budget ?: new AIPS_Recovery_Budget( $this->resilience );
		$this->logger                 = $logger ?: ( $container->has( AIPS_Logger_Interface::class ) ? $container->make( AIPS_Logger_Interface::class ) : new AIPS_Logger() );
		$this->template_type_selector = $template_type_selector ?: new AIPS_Template_Type_Selector();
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
		$mode = sanitize_key( (string) AIPS_Config::get_instance()->get_option( 'aips_catchup_mode', 'off' ) );
		if ( ! in_array( $mode, array( 'manual', 'auto' ), true ) ) {
			return array( 'status' => 'skipped', 'reason' => 'mode_' . ( '' !== $mode ? $mode : 'off' ), 'posts_created' => 0 );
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
		// A preview describes all pending work, including slots waiting for backoff.
		$pending = $schedule_id
			? $this->missed_repo->get_pending_for_schedule( $schedule_id )
			: $this->missed_repo->get_pending( 100, PHP_INT_MAX );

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
			: $this->missed_repo->get_pending( 200, PHP_INT_MAX );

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
			$previous_corr = AIPS_Correlation_ID::get();
			AIPS_Correlation_ID::generate();
			try {
				return $this->do_run_tick( $schedule_id );
			} finally {
				AIPS_Correlation_ID::reset();
				if ( null !== $previous_corr ) {
					AIPS_Correlation_ID::set( $previous_corr );
				}
			}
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
		$config = AIPS_Config::get_instance();

		if ( $config->is_scheduled_ai_generation_prevented() ) {
			$this->logger->log( 'AI generation is prevented by global setting; skipping catch-up tick.', 'info' );
			return array( 'status' => 'ai_calls_disabled', 'posts_created' => 0 );
		}

		$now = AIPS_DateTime::now()->timestamp();

		// Regular due schedules have priority over catch-up.
		$due_regular = $this->schedule_repo->get_due_schedules( $now, 1 );
		if ( ! empty( $due_regular ) ) {
			$this->logger->log( 'Regular due schedules pending; deferring catch-up tick.', 'info' );
			return array( 'status' => 'deferred_for_regular', 'posts_created' => 0 );
		}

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
			if ( $remaining <= 0 || $this->budget->is_time_exhausted() ) {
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
			if ( AIPS_Campaign_Schedule_Plan::runs_campaign_templates( $schedule ) ) {
				$template = $template ?: AIPS_Campaign_Schedule_Plan::placeholder_template( $schedule );
			} elseif ( ! $template ) {
				$this->missed_repo->update_status( (int) $slot->id, 'skipped' );
				continue;
			} elseif ( isset( $template->is_active ) && ! $template->is_active ) {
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
			$delay_before_first        = $posts_created > 0;
			$slot_result               = $this->run_catchup_slot( $slot, $schedule, $template, $remaining, $max_attempts, $delay_seconds, $delay_before_first );
			$posts_created            += $slot_result['created'];
			$remaining                -= $slot_result['created'];

			if ( ! empty( $slot_result['systemic_stop'] ) || ! empty( $slot_result['time_exhausted'] ) ) {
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
	 * @param object $slot               Ledger row.
	 * @param object $schedule           Schedule row.
	 * @param object $template           Template row.
	 * @param int    $max_to_create      Budget remaining for this tick.
	 * @param int    $max_attempts       Max non-systemic attempts.
	 * @param int    $delay_seconds      Delay between posts.
	 * @param bool   $delay_before_first Whether an earlier post in this tick requires delay before the first generated post.
	 * @return array{created: int, systemic_stop: bool, time_exhausted: bool}
	 */
	public function run_catchup_slot(
		object $slot,
		object $schedule,
		object $template,
		int $max_to_create,
		int $max_attempts = 3,
		int $delay_seconds = 0,
		bool $delay_before_first = false
	): array {
		$slot_id     = (int) $slot->id;
		$schedule_id = (int) $schedule->id;
		$slot_time   = (int) $slot->slot_time;

		// The same plan a regular run uses: campaign templates in turn, or post type rules.
		$campaign_plan = new AIPS_Campaign_Schedule_Plan();
		$plan          = $campaign_plan->build( $schedule, max( 1, (int) ( $template->post_quantity ?? 1 ) ) );
		if ( is_wp_error( $plan ) ) {
			$this->logger->log( sprintf( 'Catch-up for schedule %d: %s', $schedule_id, $plan->get_error_message() ), 'warning' );
			return array( 'created' => 0, 'systemic_stop' => false, 'time_exhausted' => false );
		}

		if ( ! $this->missed_repo->claim_slot( $slot_id ) ) {
			return array( 'created' => 0, 'systemic_stop' => false, 'time_exhausted' => false );
		}

		$existing_post_ids = ! empty( $slot->post_ids ) ? json_decode( (string) $slot->post_ids, true ) : array();
		if ( ! is_array( $existing_post_ids ) ) {
			$existing_post_ids = array();
		} else {
			$existing_post_ids = array_values( array_filter( array_map( 'absint', $existing_post_ids ) ) );
		}

		$remaining_qty = max( 1, (int) $slot->remaining_quantity );
		// Quantity lives on the template; schedule rows have no such column.
		$run_qty       = $plan ? (int) $plan['total'] : (int) ( $template->post_quantity ?? 1 );
		$total_qty     = max( $run_qty, count( $existing_post_ids ) + $remaining_qty );
		$start_index   = max( count( $existing_post_ids ), $total_qty - $remaining_qty );

		$rows        = $plan ? $campaign_plan->load_template_rows( $plan ) : array();
		$contexts    = array();
		$context_for = function ( int $index ) use ( $plan, $rows, $template, $schedule, $total_qty, &$contexts ) {
			$template_id = $plan ? AIPS_Campaign_Schedule_Plan::template_id_for_index( $plan, $index ) : (int) $schedule->template_id;
			$row         = $plan ? ( $rows[ $template_id ] ?? null ) : $template;
			if ( ! $row ) {
				return null;
			}

			$key = $plan ? AIPS_Campaign_Schedule_Plan::context_key_for_index( $plan, $index ) : $template_id;
			if ( ! isset( $contexts[ $key ] ) ) {
				$row = $plan ? AIPS_Campaign_Schedule_Plan::row_for_index( $plan, $row, $index ) : $row;
				$contexts[ $key ] = $this->build_context( $schedule, $row, $template_id, $plan ? (int) $plan['per_template'] : $total_qty );
			}
			return $contexts[ $key ];
		};

		$config            = AIPS_Config::get_instance();
		$created_this_tick = 0;
		$time_exhausted    = false;
		$now               = AIPS_DateTime::now()->timestamp();

		// The slot may have been recorded with a larger quantity than the template has
		// now, so an index whose post is already counted never uses up the remainder.
		for ( $i = $start_index; $remaining_qty > 0; $i++ ) {
			if ( $created_this_tick >= $max_to_create ) {
				break;
			}

			if ( $this->budget->is_time_exhausted() ) {
				$time_exhausted = true;
				$this->logger->log( 'PHP execution time nearly exhausted during catch-up; deferring remaining slot posts.', 'info' );
				break;
			}

			$slot_key      = sprintf( '%d:%d:%d', $schedule_id, $slot_time, $i );
			$found_post_id = $this->post_manager->get_post_id_for_slot( $slot_key );
			if ( $found_post_id > 0 ) {
				if ( ! in_array( $found_post_id, $existing_post_ids, true ) ) {
					$existing_post_ids[] = $found_post_id;
					$remaining_qty       = max( 0, $remaining_qty - 1 );
				}
				continue;
			}

			$context = $context_for( $i );
			if ( ! $context ) {
				// The campaign template planned for this post was unlinked or paused.
				$remaining_qty--;
				continue;
			}

			if ( $config->is_scheduled_ai_generation_prevented() ) {
				$this->logger->log( 'AI generation prevented by global setting during catch-up slot; deferring remaining posts.', 'info' );
				$this->missed_repo->defer_slot( $slot_id, $now, false, $remaining_qty, $existing_post_ids );
				if ( $created_this_tick > 0 ) {
					$this->template_type_selector->invalidate_count_cache( $schedule_id );
				}
				return array( 'created' => $created_this_tick, 'systemic_stop' => true, 'time_exhausted' => false );
			}

			if ( $created_this_tick > 0 || $delay_before_first ) {
				AIPS_Cache::reset_request_cache();
				if ( $delay_seconds > 0 && ! $this->budget->is_time_exhausted( $delay_seconds + 15 ) ) {
					sleep( $delay_seconds );
				}
				$delay_before_first = false;
			}

			$context->set_trigger_context( array(
				'source'             => 'catchup',
				'schedule_id'        => $schedule_id,
				'slot_time'          => $slot_time,
				'schedule_slot'      => $slot_key,
				'template_id'        => $plan ? AIPS_Campaign_Schedule_Plan::template_id_for_index( $plan, $i ) : (int) $schedule->template_id,
				'trigger_name'       => 'catchup_worker',
				'correlation_id'     => (string) AIPS_Correlation_ID::get(),
				'strategy'           => 'template',
				'original_slot_time' => $slot_time,
			) );

			$result = $this->generator->generate_post( $context );
			if (is_wp_error($result) && 'aips_duplicate_subject' === $result->get_error_code()) {
				$remaining_qty = max(0, $remaining_qty - 1);
				continue;
			}

			if ( is_wp_error( $result ) ) {
				$is_systemic = $this->is_systemic_error( $result );
				if ( $is_systemic ) {
					$backoff = $this->calculate_backoff_seconds( max( 1, (int) $slot->attempts + 1 ) );
					$this->missed_repo->defer_slot( $slot_id, $now + $backoff, false, $remaining_qty, $existing_post_ids );
					if ( $created_this_tick > 0 ) {
						$this->template_type_selector->invalidate_count_cache( $schedule_id );
					}
					return array( 'created' => $created_this_tick, 'systemic_stop' => true, 'time_exhausted' => false );
				}

				$new_attempts = (int) $slot->attempts + 1;
				if ( $new_attempts >= $max_attempts ) {
					$this->missed_repo->defer_slot( $slot_id, $now, true, $remaining_qty, $existing_post_ids );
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
				if ( $created_this_tick > 0 ) {
					$this->template_type_selector->invalidate_count_cache( $schedule_id );
				}
				return array( 'created' => $created_this_tick, 'systemic_stop' => false, 'time_exhausted' => false );
			}

			$existing_post_ids[] = (int) $result;
			$created_this_tick++;
			$remaining_qty = max( 0, $remaining_qty - 1 );
		}

		if ( $created_this_tick > 0 ) {
			$this->template_type_selector->invalidate_count_cache( $schedule_id );
		}

		if ( $remaining_qty <= 0 ) {
			$this->missed_repo->mark_done( $slot_id, $existing_post_ids );
			// Keep this on a scheduled slot: the missed-run sweep counts on from it.
			if ( ! empty( $existing_post_ids ) && $slot_time > (int) ( $schedule->last_success_run ?? 0 ) ) {
				$this->schedule_repo->update_last_success_run( $schedule_id, $slot_time );
			}
			if ( $plan && isset( $plan['next_cursor'] ) ) {
				$this->schedule_repo->update( $schedule_id, array( 'campaign_template_cursor' => (int) $plan['next_cursor'] ) );
			}
			if ( isset( $schedule->frequency ) && 'once' === $schedule->frequency ) {
				$this->schedule_repo->delete( $schedule_id );
			}
		} else {
			$this->missed_repo->defer_slot( $slot_id, $now, false, $remaining_qty, $existing_post_ids );
		}

		return array( 'created' => $created_this_tick, 'systemic_stop' => false, 'time_exhausted' => $time_exhausted );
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
		return is_array( $run_state ) && ( new AIPS_Batch_Queue_Service() )->is_run_active( (int) $schedule->id, $run_state );
	}

	/**
	 * Build the generation context for the posts one template contributes to a slot.
	 *
	 * @param object $schedule    Schedule row.
	 * @param object $row         Template row (a campaign template row carries `campaign_overrides`).
	 * @param int    $template_id Template ID.
	 * @param int    $quantity    Posts this template generates.
	 * @return AIPS_Generation_Context
	 */
	private function build_context( object $schedule, object $row, int $template_id, int $quantity ) {
		$merged              = AIPS_Template_Entry::merge_schedule( $row, $schedule );
		$merged->schedule_id = (int) $schedule->id;
		$merged->template_id = $template_id;
		$merged->name        = $row->name;

		$structure_id = $this->template_type_selector->select_structure( $merged );
		$entry        = AIPS_Template_Entry::from_template_and_overrides( $template_id, $merged, $quantity, $structure_id ? (int) $structure_id : null );
		$topic        = isset( $schedule->topic ) && '' !== $schedule->topic ? (string) $schedule->topic : null;

		return AIPS_Generation_Context_Factory::wrap_in_campaign(
			new AIPS_Template_Context( $entry, null, $topic, 'catchup' ),
			absint( $schedule->campaign_id ?? 0 ),
			$template_id,
			$row,
			$this->template_type_selector->get_own_structure( $schedule )
		);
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
			// Another worker's reservation must not consume this slot's retry budget.
			return AIPS_AI_Error_Classifier::is_systemic_generation_error( $error, array( 'aips_generation_reservation_busy' ) );
		}

		$codes = array(
			'circuit_breaker_open',
			'rate_limit_exceeded',
			'insufficient_quota',
			'ai_unavailable',
			'no_connector',
			'aips_generation_rate_limit_exceeded',
			'aips_generation_reservation_busy',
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

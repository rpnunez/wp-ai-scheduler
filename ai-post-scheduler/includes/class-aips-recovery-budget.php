<?php
/**
 * Recovery Budget Calculator
 *
 * Computes how many posts a catch-up or partial-repair tick may safely
 * generate without breaching post-generation limits, AI rate limits, the
 * circuit breaker, or PHP execution time budgets.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.5
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Recovery_Budget
 */
class AIPS_Recovery_Budget {

	/** @var AIPS_Resilience_Service */
	private $resilience;

	/** @var AIPS_Post_Generation_Limiter */
	private $limiter;

	/**
	 * Constructor.
	 *
	 * @param AIPS_Resilience_Service|null      $resilience Resilience service.
	 * @param AIPS_Post_Generation_Limiter|null $limiter    Post generation limiter.
	 */
	public function __construct(
		?AIPS_Resilience_Service $resilience = null,
		?AIPS_Post_Generation_Limiter $limiter = null
	) {
		$container        = AIPS_Container::get_instance();
		$this->resilience = $resilience ?: ( $container->has( AIPS_Resilience_Service::class ) ? $container->make( AIPS_Resilience_Service::class ) : new AIPS_Resilience_Service() );
		$this->limiter    = $limiter ?: ( $container->has( AIPS_Post_Generation_Limiter::class ) ? $container->make( AIPS_Post_Generation_Limiter::class ) : new AIPS_Post_Generation_Limiter() );
	}

	/**
	 * Calculate the available recovery post budget for the current tick.
	 *
	 * @param int $max_posts_per_tick Configured per-tick cap.
	 * @return array{budget: int, limiter_headroom: int, rate_limit_headroom: int, breaker_blocking: bool}
	 */
	public function calculate( int $max_posts_per_tick = 3 ): array {
		$max_posts_per_tick = max( 0, $max_posts_per_tick );

		if ( $this->resilience->is_blocking() ) {
			return array(
				'budget'              => 0,
				'limiter_headroom'    => 0,
				'rate_limit_headroom' => 0,
				'breaker_blocking'    => true,
			);
		}

		if ( $this->is_time_exhausted() ) {
			return array(
				'budget'              => 0,
				'limiter_headroom'    => 0,
				'rate_limit_headroom' => 0,
				'breaker_blocking'    => false,
			);
		}

		$limiter_headroom = $max_posts_per_tick;
		if ( $this->limiter->is_enabled() ) {
			$usage = $this->limiter->get_usage();
			foreach ( $usage as $period_usage ) {
				$limit = isset( $period_usage['limit'] ) ? (int) $period_usage['limit'] : 0;
				$count = isset( $period_usage['count'] ) ? (int) $period_usage['count'] : 0;
				if ( $limit <= 0 ) {
					continue;
				}
				if ( ! empty( $period_usage['reached'] ) || $count >= $limit ) {
					$limiter_headroom = 0;
					break;
				}
				// Reserve 20% headroom for regular schedules.
				$safe_remaining   = max( 0, (int) floor( ( $limit - $count ) - ( 0.2 * $limit ) ) );
				$limiter_headroom = min( $limiter_headroom, $safe_remaining );
			}
		}

		$rate_limit_headroom = $max_posts_per_tick;
		$rl_status           = $this->resilience->get_rate_limiter_status();
		if ( ! empty( $rl_status['enabled'] ) ) {
			$remaining_calls     = isset( $rl_status['remaining'] ) ? (int) $rl_status['remaining'] : 0;
			$calls_per_post      = max( 1, (int) apply_filters( 'aips_recovery_ai_calls_per_post', 6 ) );
			$rate_limit_headroom = (int) floor( $remaining_calls / $calls_per_post );
		}

		$budget = max( 0, min( $max_posts_per_tick, $limiter_headroom, $rate_limit_headroom ) );

		return array(
			'budget'              => $budget,
			'limiter_headroom'    => $limiter_headroom,
			'rate_limit_headroom' => $rate_limit_headroom,
			'breaker_blocking'    => false,
		);
	}

	/**
	 * Check whether PHP script execution time is nearly exhausted.
	 *
	 * @param int $safety_margin_seconds Minimum remaining seconds required.
	 * @return bool
	 */
	public function is_time_exhausted( int $safety_margin_seconds = 15 ): bool {
		$max_execution_time = (int) ini_get( 'max_execution_time' );
		if ( $max_execution_time <= 0 ) {
			return false;
		}

		$start_time = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0;
		if ( $start_time <= 0 ) {
			return false;
		}

		$remaining = $max_execution_time - ( microtime( true ) - $start_time );
		return $remaining < $safety_margin_seconds;
	}
}

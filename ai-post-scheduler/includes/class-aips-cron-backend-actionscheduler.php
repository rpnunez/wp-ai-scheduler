<?php
/**
 * AIPS Cron Backend ActionScheduler — adapter delegating scheduling to ActionScheduler.
 *
 * @package AI_Post_Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Cron_Backend_ActionScheduler implements AIPS_Cron_Backend_Interface {

	/**
	 * Default ActionScheduler group if none specified.
	 *
	 * @var string
	 */
	const DEFAULT_GROUP = 'aips-default';

	/**
	 * Normalize arguments for ActionScheduler.
	 *
	 * If arguments are associative, wrap them so that ActionScheduler's
	 * `array_values` spreading passes the payload intact to handlers expecting
	 * a single array argument.
	 *
	 * @param array $args Arguments.
	 * @return array Normalized arguments.
	 */
	private function normalize_args( array $args ) {
		if ( empty( $args ) ) {
			return array();
		}

		if ( array_keys( $args ) !== range( 0, count( $args ) - 1 ) ) {
			return array( $args );
		}

		return $args;
	}

	/**
	 * Resolve group.
	 *
	 * @param string $group Group.
	 * @return string Non-empty group.
	 */
	private function resolve_group( $group ) {
		return ! empty( $group ) ? $group : self::DEFAULT_GROUP;
	}

	/**
	 * @inheritDoc
	 */
	public function schedule_single( $timestamp, $hook, array $args = array(), $group = '', $unique = true ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return false;
		}

		$normalized_args = $this->normalize_args( $args );
		$resolved_group  = $this->resolve_group( $group );

		if ( $unique && $this->has_scheduled( $hook, $args, $resolved_group ) ) {
			return true;
		}

		$action_id = as_schedule_single_action( $timestamp, $hook, $normalized_args, $resolved_group );
		return (bool) $action_id;
	}

	/**
	 * @inheritDoc
	 */
	public function schedule_recurring( $timestamp, $interval, $hook, array $args = array(), $group = '' ) {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return false;
		}

		$normalized_args = $this->normalize_args( $args );
		$resolved_group  = $this->resolve_group( $group );
		$seconds         = is_numeric( $interval ) ? (int) $interval : $this->recurrence_to_interval( (string) $interval );
		$wanted          = (string) $seconds;

		if ( $this->has_scheduled( $hook, $args, $resolved_group ) ) {
			$actions = $this->get_scheduled_actions( $hook, $resolved_group );
			foreach ( $actions as $action ) {
				$action_args = isset( $action['args'] ) && is_array( $action['args'] ) ? $action['args'] : array();
				if ( $action_args !== $normalized_args && $action_args !== $args ) {
					continue;
				}
				if ( isset( $action['schedule'] ) && (string) $action['schedule'] === $wanted ) {
					return true;
				}
			}
			if ( function_exists( 'as_unschedule_action' ) ) {
				do {
					$removed = as_unschedule_action( $hook, $normalized_args, $resolved_group );
				} while ( ! empty( $removed ) );
			}
		}

		$action_id = as_schedule_recurring_action( $timestamp, $seconds, $hook, $normalized_args, $resolved_group );
		return (bool) $action_id;
	}

	/**
	 * @inheritDoc
	 */
	public function next_scheduled( $hook, array $args = array() ) {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return false;
		}

		$normalized_args = $this->normalize_args( $args );
		$timestamp       = as_next_scheduled_action( $hook, $normalized_args );
		if ( true === $timestamp ) {
			return time();
		}
		return false !== $timestamp ? (int) $timestamp : false;
	}

	/**
	 * @inheritDoc
	 */
	public function has_scheduled( $hook, array $args = array(), $group = '' ) {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return false;
		}

		$normalized_args = $this->normalize_args( $args );
		$resolved_group  = ! empty( $group ) ? $group : null;

		return (bool) as_has_scheduled_action( $hook, $normalized_args, $resolved_group );
	}

	/**
	 * @inheritDoc
	 */
	public function unschedule( $hook, array $args = array() ) {
		if ( ! function_exists( 'as_unschedule_action' ) ) {
			return false;
		}

		$normalized_args = $this->normalize_args( $args );
		do {
			$removed = as_unschedule_action( $hook, $normalized_args );
		} while ( ! empty( $removed ) );
		return true;
	}

	/**
	 * @inheritDoc
	 */
	public function unschedule_all( $hook, $group = '' ) {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return false;
		}

		$resolved_group = ! empty( $group ) ? $group : '';
		as_unschedule_all_actions( $hook, null, $resolved_group );
		return true;
	}

	/**
	 * @inheritDoc
	 */
	public function unschedule_occurrence( $timestamp, $hook, array $args = array() ) {
		$normalized_args = $this->normalize_args( $args );
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler' ) ) {
			return true;
		}

		$offset = 0;
		do {
			$raw_actions = as_get_scheduled_actions(
				array(
					'hook'     => $hook,
					'status'   => 'pending',
					'per_page' => 100,
					'offset'   => $offset,
				)
			);
			if ( ! is_array( $raw_actions ) || empty( $raw_actions ) ) {
				break;
			}
			foreach ( $raw_actions as $action_id => $action ) {
				if ( ! is_object( $action ) || ! method_exists( $action, 'get_schedule' ) ) {
					continue;
				}
				$schedule_obj = $action->get_schedule();
				$action_time  = ( $schedule_obj && method_exists( $schedule_obj, 'get_date' ) && $schedule_obj->get_date() )
					? (int) $schedule_obj->get_date()->getTimestamp()
					: 0;
				if ( $action_time !== (int) $timestamp ) {
					continue;
				}
				$action_args = method_exists( $action, 'get_args' ) ? $action->get_args() : array();
				if ( $action_args !== $normalized_args && $action_args !== $args ) {
					continue;
				}
				if ( ! is_numeric( $action_id ) ) {
					return false;
				}
				ActionScheduler::store()->cancel_action( (int) $action_id );
				return true;
			}
			$fetched = count( $raw_actions );
			$offset += $fetched;
		} while ( 100 === $fetched );

		return true;
	}

	/**
	 * @inheritDoc
	 */
	public function get_scheduled_actions( $hook = '', $group = '' ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return array();
		}

		$actions = array();
		$offset  = 0;
		$page    = 100;

		do {
			$query_args = array(
				'status'   => 'pending',
				'per_page' => $page,
				'offset'   => $offset,
			);
			if ( ! empty( $hook ) ) {
				$query_args['hook'] = $hook;
			}
			if ( ! empty( $group ) ) {
				$query_args['group'] = $group;
			}

			$raw_actions = as_get_scheduled_actions( $query_args );
			if ( ! is_array( $raw_actions ) || empty( $raw_actions ) ) {
				break;
			}

			foreach ( $raw_actions as $action ) {
				if ( ! is_object( $action ) ) {
					continue;
				}
				$schedule_obj = method_exists( $action, 'get_schedule' ) ? $action->get_schedule() : null;
				$timestamp    = ( $schedule_obj && method_exists( $schedule_obj, 'get_date' ) && $schedule_obj->get_date() )
					? $schedule_obj->get_date()->getTimestamp()
					: 0;
				$schedule_key = '';
				if ( $schedule_obj && method_exists( $schedule_obj, 'get_recurrence' ) ) {
					$schedule_key = (string) $schedule_obj->get_recurrence();
				} elseif ( $schedule_obj && method_exists( $schedule_obj, 'interval_in_seconds' ) ) {
					$schedule_key = (string) $schedule_obj->interval_in_seconds();
				}

				$actions[] = array(
					'hook'      => method_exists( $action, 'get_hook' ) ? $action->get_hook() : '',
					'timestamp' => $timestamp,
					'args'      => method_exists( $action, 'get_args' ) ? $action->get_args() : array(),
					'group'     => method_exists( $action, 'get_group' ) ? $action->get_group() : '',
					'backend'   => 'action_scheduler',
					'schedule'  => $schedule_key,
				);
			}

			$fetched = count( $raw_actions );
			$offset += $fetched;
		} while ( $fetched === $page );

		return $actions;
	}

	/**
	 * @inheritDoc
	 */
	public function get_backend_name() {
		return 'action_scheduler';
	}

	/**
	 * Convert schedule slug to seconds.
	 *
	 * @param string $recurrence Schedule slug.
	 * @return int Seconds.
	 */
	private function recurrence_to_interval( $recurrence ) {
		$schedules = wp_get_schedules();
		if ( isset( $schedules[ $recurrence ]['interval'] ) ) {
			return (int) $schedules[ $recurrence ]['interval'];
		}

		switch ( $recurrence ) {
			case 'hourly':
				return 3600;
			case 'twicedaily':
				return 43200;
			case 'daily':
				return 86400;
			case 'weekly':
				return 604800;
			default:
				return 3600;
		}
	}
}

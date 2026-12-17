<?php
/**
 * AIPS Cron Backend WP-Cron — adapter that talks to wp_* only.
 *
 * Must not call AIPS_Cron_Manager. The manager is a policy facade on top of
 * this adapter (or the Action Scheduler adapter).
 *
 * @package AI_Post_Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Cron_Backend_WP_Cron implements AIPS_Cron_Backend_Interface {

	/**
	 * @inheritDoc
	 */
	public function schedule_single( $timestamp, $hook, array $args = array(), $group = '', $unique = true ) {
		if ( $unique && $this->has_scheduled( $hook, $args, $group ) ) {
			return true;
		}

		return (bool) wp_schedule_single_event( (int) $timestamp, $hook, $args );
	}

	/**
	 * @inheritDoc
	 */
	public function schedule_recurring( $timestamp, $interval, $hook, array $args = array(), $group = '' ) {
		$recurrence = is_numeric( $interval ) ? $this->interval_to_recurrence( (int) $interval ) : (string) $interval;
		$existing   = wp_get_scheduled_event( $hook, $args );

		if ( $existing && isset( $existing->schedule ) && $existing->schedule === $recurrence ) {
			return true;
		}

		if ( $existing ) {
			wp_clear_scheduled_hook( $hook, $args );
		}

		return wp_schedule_event( (int) $timestamp, $recurrence, $hook, $args ) !== false;
	}

	/**
	 * @inheritDoc
	 */
	public function next_scheduled( $hook, array $args = array() ) {
		$timestamp = wp_next_scheduled( $hook, $args );
		return false !== $timestamp ? (int) $timestamp : false;
	}

	/**
	 * @inheritDoc
	 */
	public function has_scheduled( $hook, array $args = array(), $group = '' ) {
		return false !== $this->next_scheduled( $hook, $args );
	}

	/**
	 * @inheritDoc
	 */
	public function unschedule( $hook, array $args = array() ) {
		wp_clear_scheduled_hook( $hook, $args );
		return true;
	}

	/**
	 * @inheritDoc
	 */
	public function unschedule_all( $hook, $group = '' ) {
		if ( '' === $hook ) {
			return true;
		}

		wp_unschedule_hook( $hook );
		return true;
	}

	/**
	 * @inheritDoc
	 */
	public function get_scheduled_actions( $hook = '', $group = '' ) {
		$crons   = _get_cron_array();
		$actions = array();

		if ( ! is_array( $crons ) ) {
			return $actions;
		}

		foreach ( $crons as $timestamp => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( $hooks as $event_hook => $occurrences ) {
				if ( '' !== $hook && $event_hook !== $hook ) {
					continue;
				}
				if ( ! is_array( $occurrences ) ) {
					continue;
				}
				foreach ( $occurrences as $sig => $data ) {
					$event_group = isset( $data['group'] ) ? (string) $data['group'] : '';
					if ( '' !== $group && $event_group !== $group ) {
						continue;
					}
					$actions[] = array(
						'hook'      => $event_hook,
						'timestamp' => (int) $timestamp,
						'args'      => isset( $data['args'] ) && is_array( $data['args'] ) ? $data['args'] : array(),
						'group'     => $event_group,
						'backend'   => 'wp_cron',
						'schedule'  => isset( $data['schedule'] ) ? (string) $data['schedule'] : '',
					);
				}
			}
		}

		return $actions;
	}

	/**
	 * @inheritDoc
	 */
	public function unschedule_occurrence( $timestamp, $hook, array $args = array() ) {
		return (bool) wp_unschedule_event( (int) $timestamp, $hook, $args );
	}

	/**
	 * @inheritDoc
	 */
	public function get_backend_name() {
		return 'wp_cron';
	}

	/**
	 * Convert numeric interval in seconds to a WP recurrence slug.
	 *
	 * @param int $interval Seconds.
	 * @return string Recurrence slug.
	 */
	private function interval_to_recurrence( $interval ) {
		$schedules = wp_get_schedules();
		foreach ( $schedules as $slug => $schedule ) {
			if ( isset( $schedule['interval'] ) && (int) $schedule['interval'] === $interval ) {
				return $slug;
			}
		}

		switch ( $interval ) {
			case 604800:
				return 'weekly';
			case 86400:
				return 'daily';
			case 43200:
				return 'twicedaily';
			case 3600:
				return 'hourly';
			default:
				return 'hourly';
		}
	}
}

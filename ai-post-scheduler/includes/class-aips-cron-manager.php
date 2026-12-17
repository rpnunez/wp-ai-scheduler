<?php
/**
 * AIPS Cron Manager — policy layer over AIPS_Cron_Backend_Interface.
 *
 * Domain code schedules, inspects, and clears work here (or on the job
 * manager's cron backend). wp_* and as_* live only in the two adapters.
 *
 * @package AI_Post_Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Cron_Manager {

	/**
	 * Declarative registry of plugin cron hooks.
	 *
	 * @var AIPS_Cron_Registry
	 */
	private $registry;

	/**
	 * Active scheduling backend.
	 *
	 * @var AIPS_Cron_Backend_Interface|null
	 */
	private $backend;

	/**
	 * @param AIPS_Cron_Registry|null           $registry Optional registry.
	 * @param AIPS_Cron_Backend_Interface|null  $backend  Optional backend (defaults to resolver).
	 */
	public function __construct( AIPS_Cron_Registry $registry = null, AIPS_Cron_Backend_Interface $backend = null ) {
		$this->registry = $registry instanceof AIPS_Cron_Registry ? $registry : AIPS_Cron_Registry::instance();
		$this->backend  = $backend;
	}

	/**
	 * Access the backing registry.
	 *
	 * @return AIPS_Cron_Registry
	 */
	public function registry() {
		return $this->registry;
	}

	/**
	 * Active cron backend (Action Scheduler or WP-Cron).
	 *
	 * @return AIPS_Cron_Backend_Interface
	 */
	public function get_backend() {
		if ( ! $this->backend instanceof AIPS_Cron_Backend_Interface ) {
			$this->backend = AIPS_Cron_Backend_Resolver::resolve();
		}

		return $this->backend;
	}

	/**
	 * Schedule a recurring event, skipping the call if one is already scheduled
	 * for the same hook + args with the same recurrence.
	 *
	 * @param string   $hook       Cron hook name.
	 * @param string   $recurrence Schedule slug (e.g. 'hourly').
	 * @param int|null $timestamp  First-run timestamp (defaults to now).
	 * @param array    $args       Arguments passed to the hook.
	 * @return bool True when an event is (or already was) scheduled; false on failure.
	 */
	public function schedule_recurring( $hook, $recurrence, $timestamp = null, array $args = array() ) {
		$timestamp = ( null === $timestamp ) ? time() : (int) $timestamp;

		return (bool) $this->get_backend()->schedule_recurring( $timestamp, $recurrence, $hook, $args );
	}

	/**
	 * Schedule a one-off event.
	 *
	 * @param string $hook      Cron hook name.
	 * @param int    $timestamp Run timestamp.
	 * @param array  $args      Arguments passed to the hook.
	 * @param bool   $dedupe    When true, skip if an identical event is already scheduled.
	 * @return bool True when the event is (or already was) scheduled; false on failure.
	 */
	public function schedule_single( $hook, $timestamp, array $args = array(), $dedupe = true ) {
		return (bool) $this->get_backend()->schedule_single( (int) $timestamp, $hook, $args, '', (bool) $dedupe );
	}

	/**
	 * Next scheduled timestamp for a hook + args.
	 *
	 * @param string $hook Cron hook name.
	 * @param array  $args Arguments the event was scheduled with.
	 * @return int|false Timestamp, or false when nothing is scheduled.
	 */
	public function next_scheduled( $hook, array $args = array() ) {
		return $this->get_backend()->next_scheduled( $hook, $args );
	}

	/**
	 * Remove a single scheduled occurrence (one timestamp) of a hook.
	 *
	 * @param int    $timestamp Scheduled timestamp.
	 * @param string $hook      Cron hook name.
	 * @param array  $args      Arguments the event was scheduled with.
	 * @return bool
	 */
	public function unschedule_occurrence( $timestamp, $hook, array $args = array() ) {
		return (bool) $this->get_backend()->unschedule_occurrence( (int) $timestamp, $hook, $args );
	}

	/**
	 * Clear every occurrence matching a hook + specific args.
	 *
	 * @param string $hook Cron hook name.
	 * @param array  $args Arguments to match.
	 * @return int|false 1 when the backend accepted the clear, false when it failed. Not a row count.
	 */
	public function clear_hook( $hook, array $args = array() ) {
		return $this->get_backend()->unschedule( $hook, $args ) ? 1 : false;
	}

	/**
	 * Remove every occurrence of a hook regardless of the arguments it was
	 * scheduled with.
	 *
	 * @param string $hook Cron hook name.
	 * @return int|false Number cleared, or false on failure.
	 */
	public function unschedule_all_for_hook( $hook ) {
		return $this->get_backend()->unschedule_all( $hook ) ? 1 : false;
	}

	/**
	 * Reconcile every manager-owned recurring event against its current enabled
	 * state and recurrence.
	 *
	 * @return void
	 */
	public function sync_recurring_schedules() {
		$backend = $this->get_backend();

		foreach ( $this->registry->get_recurring_events() as $hook => $definition ) {
			$enabled = $this->registry->is_event_enabled( $definition );

			if ( ! $enabled ) {
				$backend->unschedule_all( $hook );
				continue;
			}

			$recurrence = $this->registry->resolve_recurrence( $definition );
			$backend->schedule_recurring( time(), $recurrence, $hook );
		}
	}

	/**
	 * Unschedule every plugin cron hook and Action Scheduler group.
	 *
	 * @return void
	 */
	public function unschedule_all_plugin_crons() {
		$backends = array(
			new AIPS_Cron_Backend_WP_Cron(),
			new AIPS_Cron_Backend_ActionScheduler(),
		);

		foreach ( $backends as $backend ) {
			foreach ( $this->registry->get_all_hooks() as $hook ) {
				$backend->unschedule_all( $hook );
			}
			foreach ( $this->registry->get_action_scheduler_groups() as $group ) {
				$backend->unschedule_all( '', $group );
			}
		}
	}

	/**
	 * Lightweight drift-safety reconciliation for admin page loads.
	 *
	 * @return void
	 */
	public function reconcile_admin_schedules() {
		$config = AIPS_Config::get_instance();

		$dup_schedule = (string) $config->get_option( 'aips_duplicate_scan_schedule', 'off' );
		$dup_wanted   = in_array( $dup_schedule, array( 'daily', 'weekly' ), true );

		if ( $dup_wanted || $this->next_scheduled( AIPS_Duplicate_Group_Service::CRON_HOOK ) !== false ) {
			( new AIPS_Duplicate_Group_Service() )->ensure_schedule();
		}

		$gsc_has_credentials = (string) $config->get_option( AIPS_GSC_Client::CREDENTIALS_OPTION, '' ) !== '';

		if ( $gsc_has_credentials || $this->next_scheduled( AIPS_GSC_Keywords_Service::CRON_HOOK ) !== false ) {
			AIPS_Container::get_instance()->make( AIPS_GSC_Keywords_Service::class )->ensure_schedule();
		}
	}

	/**
	 * Register the registry's lazy dispatch closures for a boot context.
	 *
	 * @param string $context Either 'common' or 'cron'.
	 * @return void
	 */
	public function register_dispatch_handlers( $context ) {
		foreach ( $this->registry->get_dispatch_handlers( $context ) as $hook => $handler ) {
			$accepted_args = isset( $handler['accepted_args'] ) ? (int) $handler['accepted_args'] : 1;
			add_action( $hook, $handler['callback'], 10, $accepted_args );
		}
	}
}

<?php
/**
 * In-process Action Scheduler double for cron matrix tests.
 *
 * Loaded only when the real as_* functions are absent. Defines those
 * functions on include, so callers must require it after the rest of the
 * suite has finished any "Action Scheduler is not installed" cases.
 *
 * @package AI_Post_Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal pending-action store used by the as_* shims below.
 */
class AIPS_Fake_Action_Scheduler_Store {

	/**
	 * @var array<int,array<string,mixed>>
	 */
	private static $actions = array();

	/**
	 * @var int
	 */
	private static $next_id = 1;

	/**
	 * When true or false, as_next_scheduled_action() returns that boolean.
	 *
	 * @var bool|null
	 */
	public static $next_override = null;

	/**
	 * @return void
	 */
	public static function reset() {
		self::$actions      = array();
		self::$next_id      = 1;
		self::$next_override = null;
	}

	/**
	 * @return self
	 */
	public static function instance() {
		return new self();
	}

	/**
	 * @param int $action_id Action id.
	 * @return void
	 */
	public function cancel_action( $action_id ) {
		unset( self::$actions[ (int) $action_id ] );
	}

	/**
	 * @param int         $timestamp Unix timestamp.
	 * @param string      $hook      Hook name.
	 * @param array       $args      Arguments.
	 * @param string      $group     Group.
	 * @param int|null    $interval  Recurrence seconds, or null for a single action.
	 * @return int
	 */
	public static function add( $timestamp, $hook, array $args, $group, $interval ) {
		$id                   = self::$next_id++;
		self::$actions[ $id ] = array(
			'id'        => $id,
			'timestamp' => (int) $timestamp,
			'hook'      => (string) $hook,
			'args'      => $args,
			'group'     => (string) $group,
			'interval'  => $interval,
			'status'    => 'pending',
		);
		return $id;
	}

	/**
	 * @param string     $hook  Hook name.
	 * @param array      $args  Arguments.
	 * @param string|null $group Group filter. Null or '' matches any group.
	 * @return bool
	 */
	public static function has( $hook, array $args, $group ) {
		return false !== self::next_timestamp( $hook, $args, $group );
	}

	/**
	 * @param string      $hook  Hook name.
	 * @param array       $args  Arguments.
	 * @param string|null $group Group filter.
	 * @return int|false
	 */
	public static function next_timestamp( $hook, array $args, $group ) {
		$best = false;
		foreach ( self::$actions as $row ) {
			if ( 'pending' !== $row['status'] || $row['hook'] !== $hook || $row['args'] !== $args ) {
				continue;
			}
			if ( null !== $group && '' !== (string) $group && $row['group'] !== (string) $group ) {
				continue;
			}
			if ( false === $best || $row['timestamp'] < $best ) {
				$best = $row['timestamp'];
			}
		}
		return $best;
	}

	/**
	 * Cancel the earliest pending match. An empty group matches every group.
	 *
	 * @param string $hook  Hook name.
	 * @param array  $args  Arguments.
	 * @param string $group Group. Empty matches any group.
	 * @return int Action id, or 0 when nothing matched.
	 */
	public static function unschedule_one( $hook, array $args, $group ) {
		$best_id = null;
		$best_ts = null;
		foreach ( self::$actions as $id => $row ) {
			if ( 'pending' !== $row['status'] || $row['hook'] !== (string) $hook || $row['args'] !== $args ) {
				continue;
			}
			if ( '' !== (string) $group && $row['group'] !== (string) $group ) {
				continue;
			}
			if ( null === $best_ts || $row['timestamp'] < $best_ts ) {
				$best_ts = $row['timestamp'];
				$best_id = $id;
			}
		}
		if ( null === $best_id ) {
			return 0;
		}
		unset( self::$actions[ $best_id ] );
		return (int) $best_id;
	}

	/**
	 * @param string     $hook  Hook name. Empty matches every hook.
	 * @param array|null $args  Arguments. Null matches every argument list.
	 * @param string     $group Group. Empty matches every group.
	 * @return void
	 */
	public static function unschedule_all( $hook, $args, $group ) {
		foreach ( self::$actions as $id => $row ) {
			if ( '' !== (string) $hook && $row['hook'] !== (string) $hook ) {
				continue;
			}
			if ( null !== $args && $row['args'] !== $args ) {
				continue;
			}
			if ( '' !== (string) $group && $row['group'] !== (string) $group ) {
				continue;
			}
			unset( self::$actions[ $id ] );
		}
	}

	/**
	 * @param array<string,mixed> $query as_get_scheduled_actions() query.
	 * @return array<int,AIPS_Fake_Scheduled_Action>
	 */
	public static function query( array $query ) {
		$hook     = isset( $query['hook'] ) ? (string) $query['hook'] : '';
		$group    = isset( $query['group'] ) ? (string) $query['group'] : '';
		$status   = isset( $query['status'] ) ? (string) $query['status'] : '';
		$offset   = isset( $query['offset'] ) ? (int) $query['offset'] : 0;
		$per_page = isset( $query['per_page'] ) ? (int) $query['per_page'] : 5;
		$matched  = array();

		foreach ( self::$actions as $id => $row ) {
			if ( '' !== $status && $row['status'] !== $status ) {
				continue;
			}
			if ( '' !== $hook && $row['hook'] !== $hook ) {
				continue;
			}
			if ( '' !== $group && $row['group'] !== $group ) {
				continue;
			}
			$matched[ $id ] = $row;
		}

		uasort(
			$matched,
			static function ( $left, $right ) {
				return $left['timestamp'] <=> $right['timestamp'];
			}
		);

		$page = array_slice( $matched, $offset, $per_page, true );
		$out  = array();
		foreach ( $page as $id => $row ) {
			$out[ $id ] = new AIPS_Fake_Scheduled_Action( $row );
		}
		return $out;
	}
}

/**
 * Scheduled action object returned by the fake as_get_scheduled_actions().
 */
class AIPS_Fake_Scheduled_Action {

	/**
	 * @var array<string,mixed>
	 */
	private $row;

	/**
	 * @param array<string,mixed> $row Stored row.
	 */
	public function __construct( array $row ) {
		$this->row = $row;
	}

	/**
	 * @return string
	 */
	public function get_hook() {
		return $this->row['hook'];
	}

	/**
	 * @return array
	 */
	public function get_args() {
		return $this->row['args'];
	}

	/**
	 * @return string
	 */
	public function get_group() {
		return $this->row['group'];
	}

	/**
	 * @return AIPS_Fake_Action_Schedule
	 */
	public function get_schedule() {
		return new AIPS_Fake_Action_Schedule( $this->row );
	}
}

/**
 * Schedule object whose get_recurrence() returns seconds, matching Action Scheduler 3.9.3.
 */
class AIPS_Fake_Action_Schedule {

	/**
	 * @var array<string,mixed>
	 */
	private $row;

	/**
	 * @param array<string,mixed> $row Stored row.
	 */
	public function __construct( array $row ) {
		$this->row = $row;
	}

	/**
	 * @return DateTimeImmutable
	 */
	public function get_date() {
		return new DateTimeImmutable( '@' . (int) $this->row['timestamp'] );
	}

	/**
	 * @return int|string Seconds for a recurring action, or '' for a single action.
	 */
	public function get_recurrence() {
		return null === $this->row['interval'] ? '' : (int) $this->row['interval'];
	}
}

if ( ! class_exists( 'ActionScheduler' ) ) {
	/**
	 * Store handle used by unschedule_occurrence().
	 */
	class ActionScheduler {

		/**
		 * @return AIPS_Fake_Action_Scheduler_Store
		 */
		public static function store() {
			return AIPS_Fake_Action_Scheduler_Store::instance();
		}
	}
}

if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
	/**
	 * @param int    $timestamp Timestamp.
	 * @param int    $interval  Seconds.
	 * @param string $hook      Hook.
	 * @param array  $args      Arguments.
	 * @param string $group     Group.
	 * @return int
	 */
	function as_schedule_recurring_action( $timestamp, $interval, $hook, $args = array(), $group = '' ) {
		return AIPS_Fake_Action_Scheduler_Store::add( $timestamp, $hook, $args, $group, (int) $interval );
	}
}

if ( ! function_exists( 'as_schedule_single_action' ) ) {
	/**
	 * @param int    $timestamp Timestamp.
	 * @param string $hook      Hook.
	 * @param array  $args      Arguments.
	 * @param string $group     Group.
	 * @return int
	 */
	function as_schedule_single_action( $timestamp, $hook, $args = array(), $group = '' ) {
		return AIPS_Fake_Action_Scheduler_Store::add( $timestamp, $hook, $args, $group, null );
	}
}

if ( ! function_exists( 'as_next_scheduled_action' ) ) {
	/**
	 * @param string $hook Hook.
	 * @param array  $args Arguments.
	 * @return int|bool
	 */
	function as_next_scheduled_action( $hook, $args = array() ) {
		if ( null !== AIPS_Fake_Action_Scheduler_Store::$next_override ) {
			return AIPS_Fake_Action_Scheduler_Store::$next_override;
		}
		return AIPS_Fake_Action_Scheduler_Store::next_timestamp( $hook, $args, null );
	}
}

if ( ! function_exists( 'as_has_scheduled_action' ) ) {
	/**
	 * @param string      $hook  Hook.
	 * @param array       $args  Arguments.
	 * @param string|null $group Group.
	 * @return bool
	 */
	function as_has_scheduled_action( $hook, $args = array(), $group = null ) {
		return AIPS_Fake_Action_Scheduler_Store::has( $hook, $args, $group );
	}
}

if ( ! function_exists( 'as_unschedule_action' ) ) {
	/**
	 * @param string $hook  Hook.
	 * @param array  $args  Arguments.
	 * @param string $group Group.
	 * @return int
	 */
	function as_unschedule_action( $hook, $args = array(), $group = '' ) {
		return AIPS_Fake_Action_Scheduler_Store::unschedule_one( $hook, $args, $group );
	}
}

if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
	/**
	 * @param string     $hook  Hook.
	 * @param array|null $args  Arguments.
	 * @param string     $group Group.
	 * @return void
	 */
	function as_unschedule_all_actions( $hook = '', $args = array(), $group = '' ) {
		AIPS_Fake_Action_Scheduler_Store::unschedule_all( $hook, $args, $group );
	}
}

if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
	/**
	 * @param array<string,mixed> $query Query.
	 * @return array<int,AIPS_Fake_Scheduled_Action>
	 */
	function as_get_scheduled_actions( $query = array() ) {
		return AIPS_Fake_Action_Scheduler_Store::query( $query );
	}
}

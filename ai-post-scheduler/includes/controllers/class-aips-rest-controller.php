<?php
/**
 * REST API Controller
 *
 * Registers the `aips/v1` REST namespace for live agent/external monitoring
 * and safe operational actions, authenticated via WordPress Application Passwords
 * and gated by `manage_options`.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AIPS_Rest_Controller
 */
class AIPS_Rest_Controller {

	/**
	 * REST namespace.
	 */
	const REST_NAMESPACE = 'aips/v1';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Permission callback: require `manage_options`.
	 *
	 * @return bool
	 */
	public function check_permissions() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Register all `aips/v1` routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_health' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/events',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_events' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/history',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_history' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/history/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_history_item' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/history/(?P<id>\d+)/retry',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'retry_history_item' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/schedules',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_schedules' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/summary',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_summary' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/schedules/(?P<id>\d+)/run',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'run_schedule' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/schedules/(?P<id>\d+)/pause',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'pause_schedule' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/schedules/(?P<id>\d+)/resume',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'resume_schedule' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);
	}

	/**
	 * GET /aips/v1/health
	 *
	 * @return WP_REST_Response
	 */
	public function get_health() {
		$deliveries_repo = AIPS_Webhook_Deliveries_Repository::instance();

		return rest_ensure_response(
			array(
				'version'             => defined( 'AIPS_VERSION' ) ? AIPS_VERSION : 'unknown',
				'ai_engine_available' => class_exists( 'Meow_MWAI_Core' ) || function_exists( 'mwai' ),
				'cron_disabled'       => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'webhook_queue_depth' => $deliveries_repo->count_pending(),
				'timestamp'           => gmdate( 'c' ),
			)
		);
	}

	/**
	 * GET /aips/v1/events
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_events( WP_REST_Request $request ) {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_history';
		$since = sanitize_text_field( (string) $request->get_param( 'since' ) );
		$type  = sanitize_key( (string) $request->get_param( 'type' ) );

		$where  = array( '1=1' );
		$params = array();

		if ( '' !== $since ) {
			$where[]  = 'created_at >= %s';
			$params[] = $since;
		}
		if ( '' !== $type ) {
			$where[]  = 'status = %s';
			$params[] = $type;
		}

		$sql = "SELECT id, template_id, post_id, status, error_message, created_at FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT 50';
		if ( ! empty( $params ) ) {
			$sql = $wpdb->prepare( $sql, $params );
		}

		$rows = $wpdb->get_results( $sql, ARRAY_A );

		return rest_ensure_response(
			array(
				'events' => is_array( $rows ) ? $rows : array(),
			)
		);
	}

	/**
	 * GET /aips/v1/history
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_history( WP_REST_Request $request ) {
		global $wpdb;
		$table  = $wpdb->prefix . 'aips_history';
		$status = sanitize_key( (string) $request->get_param( 'status' ) );
		$limit  = max( 1, min( 100, absint( $request->get_param( 'limit' ) ?: 25 ) ) );

		if ( '' !== $status ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d",
					$status,
					$limit
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} ORDER BY id DESC LIMIT %d",
					$limit
				),
				ARRAY_A
			);
		}

		return rest_ensure_response(
			array(
				'items' => is_array( $rows ) ? $rows : array(),
			)
		);
	}

	/**
	 * GET /aips/v1/history/{id}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_history_item( WP_REST_Request $request ) {
		global $wpdb;
		$id    = absint( $request['id'] );
		$table = $wpdb->prefix . 'aips_history';
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );

		if ( ! $row ) {
			return new WP_Error( 'aips_not_found', __( 'History record not found.', 'ai-post-scheduler' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response( $row );
	}

	/**
	 * POST /aips/v1/history/{id}/retry
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function retry_history_item( WP_REST_Request $request ) {
		$id = absint( $request['id'] );
		global $wpdb;
		$table = $wpdb->prefix . 'aips_history';
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );

		if ( ! $row ) {
			return new WP_Error( 'aips_not_found', __( 'History record not found.', 'ai-post-scheduler' ), array( 'status' => 404 ) );
		}

		do_action( 'aips_retry_history_generation', $id, $row );

		return rest_ensure_response(
			array(
				'retried'    => true,
				'history_id' => $id,
			)
		);
	}

	/**
	 * GET /aips/v1/schedules
	 *
	 * @return WP_REST_Response
	 */
	public function get_schedules() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_schedule';
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC", ARRAY_A );

		return rest_ensure_response(
			array(
				'schedules' => is_array( $rows ) ? $rows : array(),
			)
		);
	}

	/**
	 * GET /aips/v1/summary
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_summary( WP_REST_Request $request ) {
		$date    = sanitize_text_field( (string) $request->get_param( 'date' ) );
		$service = new AIPS_Daily_Summary_Service();

		return rest_ensure_response( $service->get_summary( $date ) );
	}

	/**
	 * POST /aips/v1/schedules/{id}/run
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function run_schedule( WP_REST_Request $request ) {
		$id = absint( $request['id'] );
		if ( $id <= 0 ) {
			return new WP_Error( 'aips_invalid_id', __( 'Invalid schedule ID.', 'ai-post-scheduler' ), array( 'status' => 400 ) );
		}

		do_action( 'aips_run_schedule_now', $id );

		return rest_ensure_response(
			array(
				'triggered'   => true,
				'schedule_id' => $id,
			)
		);
	}

	/**
	 * POST /aips/v1/schedules/{id}/pause
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function pause_schedule( WP_REST_Request $request ) {
		global $wpdb;
		$id    = absint( $request['id'] );
		$table = $wpdb->prefix . 'aips_schedule';
		$wpdb->update( $table, array( 'is_active' => 0 ), array( 'id' => $id ) );

		return rest_ensure_response(
			array(
				'paused'      => true,
				'schedule_id' => $id,
			)
		);
	}

	/**
	 * POST /aips/v1/schedules/{id}/resume
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function resume_schedule( WP_REST_Request $request ) {
		global $wpdb;
		$id    = absint( $request['id'] );
		$table = $wpdb->prefix . 'aips_schedule';
		$wpdb->update( $table, array( 'is_active' => 1 ), array( 'id' => $id ) );

		return rest_ensure_response(
			array(
				'resumed'     => true,
				'schedule_id' => $id,
			)
		);
	}
}

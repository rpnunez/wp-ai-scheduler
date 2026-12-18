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
	 * @var AIPS_History_Repository
	 */
	private $history_repo;

	/**
	 * @var AIPS_Schedule_Repository
	 */
	private $schedule_repo;

	/**
	 * @var AIPS_Webhook_Deliveries_Repository
	 */
	private $deliveries_repo;

	/**
	 * @var AIPS_History_Retry_Service|null
	 */
	private $retry_service;

	/**
	 * @var AIPS_Scheduler|null
	 */
	private $scheduler;

	/**
	 * Constructor. Registers no hooks, so abilities can reuse the handlers.
	 *
	 * @param AIPS_History_Repository|null            $history_repo    History repository.
	 * @param AIPS_Schedule_Repository|null           $schedule_repo   Schedule repository.
	 * @param AIPS_Webhook_Deliveries_Repository|null $deliveries_repo Deliveries repository.
	 */
	public function __construct(
		?AIPS_History_Repository $history_repo = null,
		?AIPS_Schedule_Repository $schedule_repo = null,
		?AIPS_Webhook_Deliveries_Repository $deliveries_repo = null,
		?AIPS_History_Retry_Service $retry_service = null,
		?AIPS_Scheduler $scheduler = null
	) {
		$this->history_repo    = $history_repo ?: AIPS_History_Repository::instance();
		$this->schedule_repo   = $schedule_repo ?: AIPS_Schedule_Repository::instance();
		$this->deliveries_repo = $deliveries_repo ?: AIPS_Webhook_Deliveries_Repository::instance();
		$this->retry_service   = $retry_service;
		$this->scheduler       = $scheduler;
	}

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public function register() {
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
		return rest_ensure_response(
			array(
				'version'             => defined( 'AIPS_VERSION' ) ? AIPS_VERSION : 'unknown',
				'ai_engine_available' => class_exists( 'AIPS_AI_Provider_Factory' )
					? AIPS_AI_Provider_Factory::has_available_provider()
					: ( class_exists( 'Meow_MWAI_Core' ) || function_exists( 'mwai' ) ),
				'cron_disabled'       => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'webhook_queue_depth' => $this->deliveries_repo->count_pending(),
				'timestamp'           => AIPS_DateTime::now()->toIso8601(),
			)
		);
	}

	/**
	 * GET /aips/v1/events
	 *
	 * @param WP_REST_Request $request Request. `since` is a Unix timestamp or a date string.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_events( WP_REST_Request $request ) {
		$since = trim( sanitize_text_field( (string) $request->get_param( 'since' ) ) );
		$type  = sanitize_key( (string) $request->get_param( 'type' ) );

		$args = array(
			'per_page' => 50,
			'page'     => 1,
		);
		if ( '' !== $type ) {
			$args['status'] = $type;
		}
		if ( '' !== $since ) {
			$timestamp = ctype_digit( $since ) ? (int) $since : strtotime( $since );
			if ( false === $timestamp ) {
				return new WP_Error( 'aips_invalid_since', __( 'Invalid "since" value.', 'ai-post-scheduler' ), array( 'status' => 400 ) );
			}
			$args['created_from'] = $timestamp;
		}

		$result = $this->history_repo->get_history( $args );
		$items  = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();
		$events = array();

		foreach ( $items as $item ) {
			$created_at = isset( $item->created_at ) ? (string) $item->created_at : '';
			$events[] = array(
				'id'            => (int) $item->id,
				'template_id'   => isset( $item->template_id ) ? (int) $item->template_id : 0,
				'post_id'       => isset( $item->post_id ) ? (int) $item->post_id : 0,
				'status'        => isset( $item->status ) ? (string) $item->status : '',
				'error_message' => isset( $item->error_message ) ? (string) $item->error_message : '',
				'created_at'    => $created_at,
			);
		}

		return rest_ensure_response( array( 'events' => $events ) );
	}

	/**
	 * GET /aips/v1/history
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_history( WP_REST_Request $request ) {
		$status = sanitize_key( (string) $request->get_param( 'status' ) );
		$limit  = max( 1, min( 100, absint( $request->get_param( 'limit' ) ?: 25 ) ) );

		$args = array(
			'per_page' => $limit,
			'page'     => 1,
		);
		if ( '' !== $status ) {
			$args['status'] = $status;
		}

		$result = $this->history_repo->get_history( $args );
		$items  = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();

		return rest_ensure_response( array( 'items' => $items ) );
	}

	/**
	 * GET /aips/v1/history/{id}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_history_item( WP_REST_Request $request ) {
		$id  = absint( $request['id'] );
		$row = $this->history_repo->get_by_id( $id );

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
		$id  = absint( $request['id'] );
		$row = $this->history_repo->get_by_id( $id );

		if ( ! $row ) {
			return new WP_Error( 'aips_not_found', __( 'History record not found.', 'ai-post-scheduler' ), array( 'status' => 404 ) );
		}

		if ( ! in_array( (string) $row->status, array( 'failed', 'partial' ), true ) ) {
			return new WP_Error( 'aips_not_retryable', __( 'Only failed or partial records can be retried.', 'ai-post-scheduler' ), array( 'status' => 409 ) );
		}

		$service = $this->retry_service ?: new AIPS_History_Retry_Service();
		$result  = $service->retry( $row );

		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$data = is_array( $data ) ? $data : array();
			if ( isset( $data['status'] ) && ! is_int( $data['status'] ) ) {
				$data['repair_status'] = $data['status'];
			}
			$result->add_data( array_merge( $data, array( 'status' => 422 ) ) );
			return $result;
		}

		return rest_ensure_response(
			array(
				'retried'    => true,
				'history_id' => $id,
				'post_id'    => (int) $result['post_id'],
				'message'    => $result['message'],
			)
		);
	}

	/**
	 * GET /aips/v1/schedules
	 *
	 * @return WP_REST_Response
	 */
	public function get_schedules() {
		$rows = $this->schedule_repo->get_all( false );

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
		$service = new AIPS_Daily_Summary_Service( $this->history_repo, $this->schedule_repo );

		return rest_ensure_response( $service->get_summary( $date ) );
	}

	/**
	 * POST /aips/v1/schedules/{id}/run
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function run_schedule( WP_REST_Request $request ) {
		$schedule = $this->find_schedule( $request );
		if ( is_wp_error( $schedule ) ) {
			return $schedule;
		}

		$id        = absint( $schedule->id );
		$scheduler = $this->scheduler ?: new AIPS_Scheduler();
		$result    = $scheduler->run_schedule_now( $id );

		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$data = is_array( $data ) ? $data : array();
			$result->add_data( array_merge( $data, array( 'status' => 422 ) ) );
			return $result;
		}

		$response = array(
			'triggered'   => true,
			'schedule_id' => $id,
		);
		if ( is_array( $result ) && isset( $result['num_batches'] ) ) {
			$response['batch_queued']  = true;
			$response['batch_summary'] = $result;
		} else {
			$response['post_ids'] = array_values( array_map( 'intval', (array) $result ) );
		}

		return rest_ensure_response( $response );
	}

	/**
	 * POST /aips/v1/schedules/{id}/pause
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function pause_schedule( WP_REST_Request $request ) {
		return $this->set_schedule_active( $request, 0, 'paused' );
	}

	/**
	 * POST /aips/v1/schedules/{id}/resume
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function resume_schedule( WP_REST_Request $request ) {
		return $this->set_schedule_active( $request, 1, 'resumed' );
	}

	/**
	 * Resolve the schedule named by the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return object|WP_Error
	 */
	private function find_schedule( WP_REST_Request $request ) {
		$id       = absint( $request['id'] );
		$schedule = $id > 0 ? $this->schedule_repo->get_by_id( $id ) : null;

		if ( ! $schedule ) {
			return new WP_Error( 'aips_not_found', __( 'Schedule not found.', 'ai-post-scheduler' ), array( 'status' => 404 ) );
		}

		return $schedule;
	}

	/**
	 * Toggle a schedule's active flag.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $active  1 to resume, 0 to pause.
	 * @param string          $flag    Response key.
	 * @return WP_REST_Response|WP_Error
	 */
	private function set_schedule_active( WP_REST_Request $request, $active, $flag ) {
		$schedule = $this->find_schedule( $request );
		if ( is_wp_error( $schedule ) ) {
			return $schedule;
		}

		$scheduler = $this->scheduler ?: new AIPS_Scheduler();
		$scheduler->set_repository( $this->schedule_repo );
		if ( false === $scheduler->toggle_active( $schedule->id, $active ) ) {
			return new WP_Error( 'aips_update_failed', __( 'The schedule could not be updated.', 'ai-post-scheduler' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response(
			array(
				$flag         => true,
				'schedule_id' => (int) $schedule->id,
			)
		);
	}
}

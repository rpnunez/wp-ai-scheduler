<?php
/**
 * WordPress Abilities API Integration
 *
 * Registers AIPS abilities (`aips/*`) on `wp_abilities_api_init` for
 * exposure via the WordPress MCP Adapter. Degrades gracefully when the
 * Abilities API is not available.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AIPS_Abilities
 */
class AIPS_Abilities {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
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
	 * Register the category every `aips/*` ability belongs to.
	 *
	 * @return void
	 */
	public function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			'aips',
			array(
				'label'       => __( 'AI Post Scheduler', 'ai-post-scheduler' ),
				'description' => __( 'Monitor and operate AI Post Scheduler.', 'ai-post-scheduler' ),
			)
		);
	}

	/**
	 * Register one ability with the shared category, permission and MCP exposure.
	 *
	 * @param string $name     Ability name.
	 * @param bool   $readonly Whether the ability only reads.
	 * @param array  $args     Ability arguments.
	 * @return void
	 */
	private function add_ability( $name, $readonly, array $args ) {
		$args['category']            = 'aips';
		$args['permission_callback'] = array( $this, 'check_permissions' );
		$args['meta']                = array(
			'show_in_rest' => true,
			'mcp'          => array( 'public' => true ),
			'annotations'  => array(
				'readonly'    => $readonly,
				'destructive' => false,
			),
		);

		wp_register_ability( $name, $args );
	}

	/**
	 * Register all `aips/*` abilities when `wp_register_ability()` is available.
	 *
	 * @return void
	 */
	public function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$rest = new AIPS_Rest_Controller();

		$this->add_ability(
			'aips/get-health',
			true,
			array(
				'label'               => __( 'Get AIPS Health', 'ai-post-scheduler' ),
				'description'         => __( 'Returns plugin version, AI Engine availability, cron status, and webhook queue depth.', 'ai-post-scheduler' ),
				'execute_callback'    => function () use ( $rest ) {
					return $rest->get_health()->get_data();
				},
			)
		);

		$this->add_ability(
			'aips/get-daily-summary',
			true,
			array(
				'label'               => __( 'Get AIPS Daily Summary', 'ai-post-scheduler' ),
				'description'         => __( 'Returns the daily operational summary for a given date (YYYY-MM-DD).', 'ai-post-scheduler' ),
				'input_schema'        => array(
					'type'       => 'object',
					'default'    => array(),
					'properties' => array(
						'date' => array(
							'type'        => 'string',
							'description' => 'Optional date in YYYY-MM-DD format.',
						),
					),
				),
				'execute_callback'    => function ( $input = array() ) {
					$date    = isset( $input['date'] ) ? sanitize_text_field( (string) $input['date'] ) : '';
					$service = new AIPS_Daily_Summary_Service();
					return $service->get_summary( $date );
				},
			)
		);

		$this->add_ability(
			'aips/list-failures',
			true,
			array(
				'label'               => __( 'List AIPS Failures', 'ai-post-scheduler' ),
				'description'         => __( 'Lists recent failed generation runs.', 'ai-post-scheduler' ),
				'input_schema'        => array(
					'type'       => 'object',
					'default'    => array(),
					'properties' => array(
						'limit' => array(
							'type'        => 'integer',
							'description' => 'Maximum number of failures to return.',
						),
					),
				),
				'execute_callback'    => function ( $input = array() ) use ( $rest ) {
					$req = new WP_REST_Request( 'GET', '/aips/v1/history' );
					$req->set_param( 'status', 'failed' );
					if ( isset( $input['limit'] ) ) {
						$req->set_param( 'limit', absint( $input['limit'] ) );
					}
					return $rest->get_history( $req )->get_data();
				},
			)
		);

		$this->add_ability(
			'aips/get-history',
			true,
			array(
				'label'               => __( 'Get AIPS History Item', 'ai-post-scheduler' ),
				'description'         => __( 'Inspects a single generation history record by ID.', 'ai-post-scheduler' ),
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => 'History record ID.',
						),
					),
				),
				'execute_callback'    => function ( $input = array() ) use ( $rest ) {
					$req = new WP_REST_Request( 'GET', '/aips/v1/history/' . absint( $input['id'] ?? 0 ) );
					$req->set_param( 'id', absint( $input['id'] ?? 0 ) );
					$res = $rest->get_history_item( $req );
					return is_wp_error( $res ) ? $res : $res->get_data();
				},
			)
		);

		$this->add_ability(
			'aips/retry-generation',
			false,
			array(
				'label'               => __( 'Retry AIPS Generation', 'ai-post-scheduler' ),
				'description'         => __( 'Retries a failed or partial generation history record by ID.', 'ai-post-scheduler' ),
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => 'History record ID.',
						),
					),
				),
				'execute_callback'    => function ( $input = array() ) use ( $rest ) {
					$req = new WP_REST_Request( 'POST', '/aips/v1/history/' . absint( $input['id'] ?? 0 ) . '/retry' );
					$req->set_param( 'id', absint( $input['id'] ?? 0 ) );
					$res = $rest->retry_history_item( $req );
					return is_wp_error( $res ) ? $res : $res->get_data();
				},
			)
		);

		$this->add_ability(
			'aips/run-schedule',
			false,
			array(
				'label'               => __( 'Run AIPS Schedule Now', 'ai-post-scheduler' ),
				'description'         => __( 'Triggers an immediate run of a schedule by ID.', 'ai-post-scheduler' ),
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => 'Schedule ID.',
						),
					),
				),
				'execute_callback'    => function ( $input = array() ) use ( $rest ) {
					$req = new WP_REST_Request( 'POST', '/aips/v1/schedules/' . absint( $input['id'] ?? 0 ) . '/run' );
					$req->set_param( 'id', absint( $input['id'] ?? 0 ) );
					$res = $rest->run_schedule( $req );
					return is_wp_error( $res ) ? $res : $res->get_data();
				},
			)
		);

		$this->add_ability(
			'aips/pause-schedule',
			false,
			array(
				'label'               => __( 'Pause AIPS Schedule', 'ai-post-scheduler' ),
				'description'         => __( 'Pauses an active schedule by ID.', 'ai-post-scheduler' ),
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => 'Schedule ID.',
						),
					),
				),
				'execute_callback'    => function ( $input = array() ) use ( $rest ) {
					$req = new WP_REST_Request( 'POST', '/aips/v1/schedules/' . absint( $input['id'] ?? 0 ) . '/pause' );
					$req->set_param( 'id', absint( $input['id'] ?? 0 ) );
					$res = $rest->pause_schedule( $req );
					return is_wp_error( $res ) ? $res : $res->get_data();
				},
			)
		);

		$this->add_ability(
			'aips/resume-schedule',
			false,
			array(
				'label'               => __( 'Resume AIPS Schedule', 'ai-post-scheduler' ),
				'description'         => __( 'Resumes a paused schedule by ID.', 'ai-post-scheduler' ),
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => 'Schedule ID.',
						),
					),
				),
				'execute_callback'    => function ( $input = array() ) use ( $rest ) {
					$req = new WP_REST_Request( 'POST', '/aips/v1/schedules/' . absint( $input['id'] ?? 0 ) . '/resume' );
					$req->set_param( 'id', absint( $input['id'] ?? 0 ) );
					$res = $rest->resume_schedule( $req );
					return is_wp_error( $res ) ? $res : $res->get_data();
				},
			)
		);
	}
}

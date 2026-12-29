<?php
/**
 * AI Assistance Controller
 *
 * Handles AJAX requests for AI field suggestion features.
 *
 * @package AI_Post_Scheduler
 * @since 2.5.1
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_AI_Assistance_Controller
 *
 * AJAX controller for AI field assistance actions.
 * Registered via AIPS_Ajax_Registry; instantiated only for AJAX requests.
 */
class AIPS_AI_Assistance_Controller {

	/**
	 * @var AIPS_AI_Assistance_Service Service instance.
	 */
	private $service;

	/**
	 * @var AIPS_AI_Assistance_Repository Repository instance.
	 */
	private $repository;

	/**
	 * Constructor — wires up service/repository and registers AJAX hooks.
	 *
	 * @param AIPS_AI_Assistance_Service|null    $service    Optional service override (for testing).
	 * @param AIPS_AI_Assistance_Repository|null $repository Optional repository override (for testing).
	 */
	public function __construct( ?AIPS_AI_Assistance_Service $service = null, ?AIPS_AI_Assistance_Repository $repository = null ) {
		$this->repository = $repository ?: new AIPS_AI_Assistance_Repository();

		if ( $service ) {
			$this->service = $service;
		} else {
			$container  = AIPS_Container::get_instance();
			$ai_service = $container->has( AIPS_AI_Service_Interface::class )
				? $container->make( AIPS_AI_Service_Interface::class )
				: new AIPS_AI_Service();
			$this->service = new AIPS_AI_Assistance_Service( $ai_service, $this->repository );
		}

		add_action( 'wp_ajax_aips_ai_field_assist',          array( $this, 'ajax_field_assist' ) );
		add_action( 'wp_ajax_aips_get_field_assist_history', array( $this, 'ajax_get_field_assist_history' ) );
		add_action( 'wp_ajax_aips_delete_field_assist_history', array( $this, 'ajax_delete_field_assist_history' ) );
		add_action( 'wp_ajax_aips_clear_field_assist_history', array( $this, 'ajax_clear_field_assist_history' ) );
	}

	/**
	 * Handle the aips_ai_field_assist AJAX action.
	 *
	 * Validates the request, delegates to the service, and returns the suggestion.
	 *
	 * @return void Outputs JSON and exits.
	 */
	public function ajax_field_assist() {
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) ) {
			AIPS_Ajax_Response::error( __( 'Security check failed.', 'ai-post-scheduler' ), 'security_check_failed', 403 );
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
			return;
		}

		$raw_context = wp_unslash( $_POST['context'] ?? array() );
		$context     = array();

		if ( is_array( $raw_context ) ) {
			foreach ( $raw_context as $context_key => $context_value ) {
				$context_key = sanitize_key( $context_key );
				if ( '' === $context_key || ! is_scalar( $context_value ) ) {
					continue;
				}
				$context[ $context_key ] = sanitize_textarea_field( (string) $context_value );
			}
		}

		$field_config = array(
			'field_name'        => sanitize_text_field( wp_unslash( $_POST['field_name'] ?? '' ) ),
			'form_field_id'     => sanitize_text_field( wp_unslash( $_POST['field_key'] ?? '' ) ),
			'form_context'      => sanitize_text_field( wp_unslash( $_POST['form_context'] ?? '' ) ),
			'description'       => sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) ),
			'influence'         => sanitize_textarea_field( wp_unslash( $_POST['influence'] ?? '' ) ),
			'expected_response' => sanitize_text_field( wp_unslash( $_POST['expected_response'] ?? '' ) ),
			'current_value'     => sanitize_textarea_field( wp_unslash( $_POST['current_value'] ?? '' ) ),
			'context'           => $context,
		);

		$session_id = sanitize_text_field( wp_unslash( $_POST['session_id'] ?? '' ) );
		$user_id    = get_current_user_id();

		if ( empty( $field_config['form_field_id'] ) || empty( $field_config['form_context'] ) || empty( $field_config['field_name'] ) || empty( $session_id ) ) {
			AIPS_Ajax_Response::invalid_request( __( 'Required field parameters are missing.', 'ai-post-scheduler' ) );
			return;
		}
		if ( ! AIPS_Settings::is_ai_assistance_enabled_for( $field_config['form_context'] ) ) {
			AIPS_Ajax_Response::error(
				__( 'AI Assistance is disabled for this workflow. Enable it in Settings > AI Assistance.', 'ai-post-scheduler' ),
				'ai_assistance_disabled',
				403
			);
			return;
		}

		$result = $this->service->get_field_suggestion( $field_config, $session_id, $user_id );

		if ( is_wp_error( $result ) ) {
			AIPS_Ajax_Response::error( $result->get_error_message() );
			return;
		}

		AIPS_Ajax_Response::success( array(
			'response'  => $result['response'],
			'record_id' => $result['record_id'],
		) );
	}

	/**
	 * Handle the aips_get_field_assist_history AJAX action.
	 *
	 * Returns session-scoped and all-time suggestion history for a field.
	 *
	 * @return void Outputs JSON and exits.
	 */
	public function ajax_get_field_assist_history() {
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) ) {
			AIPS_Ajax_Response::error( __( 'Security check failed.', 'ai-post-scheduler' ), 'security_check_failed', 403 );
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
			return;
		}

		$form_context = sanitize_text_field( wp_unslash( $_POST['form_context'] ?? '' ) );
		$field_key    = sanitize_text_field( wp_unslash( $_POST['field_key'] ?? '' ) );
		$session_id   = sanitize_text_field( wp_unslash( $_POST['session_id'] ?? '' ) );

		if ( empty( $form_context ) || empty( $field_key ) || empty( $session_id ) ) {
			AIPS_Ajax_Response::invalid_request( __( 'Required parameters are missing.', 'ai-post-scheduler' ) );
			return;
		}
		if ( ! AIPS_Settings::is_ai_assistance_enabled_for( $form_context ) ) {
			AIPS_Ajax_Response::error(
				__( 'AI Assistance history is disabled for this workflow.', 'ai-post-scheduler' ),
				'ai_assistance_disabled',
				403
			);
			return;
		}

		$session_records = $this->repository->get_by_session_and_field( $session_id, $form_context, $field_key );
		$alltime_records = $this->repository->get_by_field( $form_context, $field_key, 15 );

		$format_record = function( $record ) {
			$request = json_decode( $record->request_object ?? '', true );
			$record->context = is_array( $request ) ? array(
				'workflow' => $request['form_context'] ?? '',
				'sibling_fields' => $request['context'] ?? array(),
			) : array();
			unset( $record->request_object );
			if ( ! empty( $record->created_at ) ) {
				$dt = AIPS_DateTime::fromTimestampOrNull( (int) $record->created_at );
				$record->created_at = $dt ? $dt->toDisplay() : '';
			}
			return $record;
		};

		$session_records = array_map( $format_record, $session_records );
		$alltime_records = array_map( $format_record, $alltime_records );

		AIPS_Ajax_Response::success( array(
			'session' => $session_records,
			'alltime' => $alltime_records,
		) );
	}

	public function ajax_delete_field_assist_history() {
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) || ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
			return;
		}

		$id = absint( $_POST['record_id'] ?? 0 );
		if ( ! $id || ! $this->repository->delete( $id ) ) {
			AIPS_Ajax_Response::invalid_request( __( 'History entry could not be deleted.', 'ai-post-scheduler' ) );
			return;
		}

		AIPS_Ajax_Response::success();
	}

	public function ajax_clear_field_assist_history() {
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) || ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
			return;
		}
		$this->repository->clear_all();
		AIPS_Ajax_Response::success();
	}
}

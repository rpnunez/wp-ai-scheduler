<?php
/**
 * AJAX Controller for Unified Monetization Blocks.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Monetization_Blocks_Controller {

	/** @var AIPS_Monetization_Block_Repository */
	private $repo;

	public function __construct( $repo = null ) {
		$this->repo = $repo ? $repo : new AIPS_Monetization_Block_Repository();

		add_action( 'wp_ajax_aips_monetization_blocks_list', array( $this, 'ajax_list' ) );
		add_action( 'wp_ajax_aips_monetization_block_save', array( $this, 'ajax_save' ) );
		add_action( 'wp_ajax_aips_monetization_block_delete', array( $this, 'ajax_delete' ) );
	}

	private function verify_request() {
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Security check failed.', 'ai-post-scheduler' ) ), 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
		}
	}

	public function ajax_list() {
		$this->verify_request();
		AIPS_Ajax_Response::success( array( 'blocks' => $this->repo->get_all() ) );
	}

	public function ajax_save() {
		$this->verify_request();

		$raw_config     = isset( $_POST['config_json'] ) ? wp_unslash( $_POST['config_json'] ) : '{}';
		$decoded_config = json_decode( $raw_config, true );
		$safe_config    = is_array( $decoded_config ) ? wp_json_encode( $decoded_config ) : '{}';

		$data = array(
			'name'               => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'block_type'         => isset( $_POST['block_type'] ) ? sanitize_key( wp_unslash( $_POST['block_type'] ) ) : 'lead_gen',
			'keywords'           => isset( $_POST['keywords'] ) ? sanitize_text_field( wp_unslash( $_POST['keywords'] ) ) : '',
			'category_ids'       => isset( $_POST['category_ids'] ) && is_array( $_POST['category_ids'] ) ? array_map( 'absint', wp_unslash( $_POST['category_ids'] ) ) : array(),
			'placement_position' => isset( $_POST['placement_position'] ) ? sanitize_key( wp_unslash( $_POST['placement_position'] ) ) : 'append',
			'config_json'        => $safe_config,
			'is_active'          => isset( $_POST['is_active'] ) ? filter_var( wp_unslash( $_POST['is_active'] ), FILTER_VALIDATE_BOOLEAN ) : true,
		);

		if ( empty( $data['name'] ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Block name is required.', 'ai-post-scheduler' ) ) );
		}

		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( $id > 0 ) {
			if ( ! $this->repo->get_by_id( $id ) ) {
				AIPS_Ajax_Response::error( array( 'message' => __( 'Monetization block not found.', 'ai-post-scheduler' ) ) );
			}
			if ( ! $this->repo->update( $id, $data ) ) {
				AIPS_Ajax_Response::error( array( 'message' => __( 'Failed to update monetization block.', 'ai-post-scheduler' ) ) );
			}
			AIPS_Ajax_Response::success( array( 'id' => $id, 'message' => __( 'Monetization block updated.', 'ai-post-scheduler' ) ) );
		}

		$new_id = $this->repo->create( $data );
		if ( ! $new_id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Failed to create monetization block.', 'ai-post-scheduler' ) ) );
		}

		AIPS_Ajax_Response::success( array( 'id' => $new_id, 'message' => __( 'Monetization block created.', 'ai-post-scheduler' ) ) );
	}

	public function ajax_delete() {
		$this->verify_request();
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( ! $id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Invalid block ID.', 'ai-post-scheduler' ) ) );
		}
		$this->repo->delete( $id );
		AIPS_Ajax_Response::success( array( 'message' => __( 'Monetization block deleted.', 'ai-post-scheduler' ) ) );
	}
}

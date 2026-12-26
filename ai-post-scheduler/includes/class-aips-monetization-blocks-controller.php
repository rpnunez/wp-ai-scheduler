<?php
/**
 * AJAX Controller for Unified Monetization Blocks.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Monetization_Blocks_Controller {

	/** Block types the service can render. */
	const BLOCK_TYPES = array( 'comparison_table', 'lead_gen', 'woocommerce', 'paywall' );

	/** Maximum products returned by the WooCommerce product search. */
	const WC_PRODUCT_LIMIT = 20;

	/** @var AIPS_Monetization_Block_Repository */
	private $repo;

	/** @var AIPS_Monetization_Block_Service */
	private $service;

	/**
	 * @param AIPS_Monetization_Block_Repository|null $repo    Block repository.
	 * @param AIPS_Monetization_Block_Service|null    $service Block renderer.
	 */
	public function __construct( $repo = null, $service = null ) {
		$this->repo    = $repo ? $repo : new AIPS_Monetization_Block_Repository();
		$this->service = $service ? $service : new AIPS_Monetization_Block_Service( $this->repo );

		add_action( 'wp_ajax_aips_monetization_blocks_list', array( $this, 'ajax_list' ) );
		add_action( 'wp_ajax_aips_monetization_block_save', array( $this, 'ajax_save' ) );
		add_action( 'wp_ajax_aips_monetization_block_delete', array( $this, 'ajax_delete' ) );
		add_action( 'wp_ajax_aips_monetization_block_preview', array( $this, 'ajax_preview' ) );
		add_action( 'wp_ajax_aips_monetization_wc_products', array( $this, 'ajax_wc_products' ) );
	}

	private function verify_request() {
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) ) {
			AIPS_Ajax_Response::error( __( 'Security check failed.', 'ai-post-scheduler' ), 'invalid_nonce', 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
		}
	}

	public function ajax_list() {
		$this->verify_request();
		AIPS_Ajax_Response::success( array( 'blocks' => $this->repo->get_all() ) );
	}

	/**
	 * Read and sanitize the block fields posted by the admin form.
	 *
	 * Shared by save and preview so both see the same data.
	 *
	 * @return array
	 */
	private function get_block_data_from_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verify_request() runs first.
		$raw_config     = isset( $_POST['config_json'] ) ? wp_unslash( $_POST['config_json'] ) : '{}';
		$decoded_config = is_string( $raw_config ) ? json_decode( $raw_config, true ) : null;
		$safe_config    = is_array( $decoded_config ) ? wp_json_encode( $decoded_config ) : '{}';

		$data = array(
			'name'               => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'block_type'         => isset( $_POST['block_type'] ) ? sanitize_key( wp_unslash( $_POST['block_type'] ) ) : 'lead_gen',
			'keywords'           => isset( $_POST['keywords'] ) ? sanitize_text_field( wp_unslash( $_POST['keywords'] ) ) : '',
			'category_ids'       => isset( $_POST['category_ids'] ) && is_array( $_POST['category_ids'] ) ? array_values( array_filter( array_map( 'absint', wp_unslash( $_POST['category_ids'] ) ) ) ) : array(),
			'placement_position' => isset( $_POST['placement_position'] ) ? sanitize_key( wp_unslash( $_POST['placement_position'] ) ) : 'append',
			'config_json'        => $safe_config,
			'is_active'          => isset( $_POST['is_active'] ) ? filter_var( wp_unslash( $_POST['is_active'] ), FILTER_VALIDATE_BOOLEAN ) : true,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $data;
	}

	/**
	 * Reject block types and placements the service cannot handle.
	 *
	 * The renderer silently falls back to lead_gen / append for unknown
	 * values, so a typo would otherwise save a different block than intended.
	 *
	 * @param array $data Block fields from get_block_data_from_request().
	 * @return void Sends an error response and exits when invalid.
	 */
	private function validate_block_data( array $data ) {
		if ( ! in_array( $data['block_type'], self::BLOCK_TYPES, true ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Unknown monetization block type.', 'ai-post-scheduler' ), 'code' => 'invalid_block_type' ) );
		}
		if ( ! in_array( $data['placement_position'], AIPS_Monetization_Block_Service::POSITIONS, true ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Unknown block placement.', 'ai-post-scheduler' ), 'code' => 'invalid_placement' ) );
		}
	}

	public function ajax_save() {
		$this->verify_request();

		$data = $this->get_block_data_from_request();

		if ( '' === $data['name'] ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Block name is required.', 'ai-post-scheduler' ) ) );
		}
		$this->validate_block_data( $data );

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

	/**
	 * Render the posted (unsaved) block through the service renderer.
	 *
	 * Read-only: nothing is written to the database.
	 *
	 * @return void
	 */
	public function ajax_preview() {
		$this->verify_request();

		$data = $this->get_block_data_from_request();
		$this->validate_block_data( $data );

		$block = (object) array(
			'id'                 => 0,
			'name'               => '' !== $data['name'] ? $data['name'] : __( 'Untitled block', 'ai-post-scheduler' ),
			'block_type'         => $data['block_type'],
			'keywords'           => $data['keywords'],
			'category_ids'       => wp_json_encode( $data['category_ids'] ),
			'placement_position' => $data['placement_position'],
			'config_json'        => $data['config_json'],
			'is_active'          => $data['is_active'] ? 1 : 0,
		);

		$html = $this->service->render_block( $block );

		AIPS_Ajax_Response::success( array(
			'html'  => $html,
			'empty' => '' === trim( $html ),
		) );
	}

	/**
	 * Search WooCommerce products for the cross-sell block (read-only).
	 *
	 * Accepts `search` (text) and/or `include` (array of product IDs). When
	 * WooCommerce is not active it succeeds with `available` false so the UI
	 * can fall back to the manual fields.
	 *
	 * @return void
	 */
	public function ajax_wc_products() {
		$this->verify_request();

		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_products' ) ) {
			AIPS_Ajax_Response::success( array(
				'available' => false,
				'products'  => array(),
				'message'   => __( 'WooCommerce is not active. The block will use its fallback title and URL.', 'ai-post-scheduler' ),
			) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verify_request() runs first.
		$search  = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
		$include = isset( $_POST['include'] ) && is_array( $_POST['include'] ) ? array_values( array_filter( array_map( 'absint', wp_unslash( $_POST['include'] ) ) ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$args = array(
			'status'  => 'publish',
			'limit'   => self::WC_PRODUCT_LIMIT,
			'orderby' => 'title',
			'order'   => 'ASC',
		);
		if ( ! empty( $include ) ) {
			$args['include'] = array_slice( $include, 0, self::WC_PRODUCT_LIMIT );
		} elseif ( '' !== $search ) {
			$args['s'] = $search;
		}

		$products = array();
		foreach ( (array) wc_get_products( $args ) as $product ) {
			if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
				continue;
			}
			$products[] = array(
				'id'    => (int) $product->get_id(),
				'name'  => (string) $product->get_name(),
				'price' => html_entity_decode( wp_strip_all_tags( (string) $product->get_price_html() ), ENT_QUOTES, 'UTF-8' ),
			);
		}

		AIPS_Ajax_Response::success( array(
			'available' => true,
			'products'  => $products,
		) );
	}
}

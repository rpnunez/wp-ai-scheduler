<?php
/**
 * AJAX Controller for Ad Configuration System (Ad-Slot Profiles & Ad Sets).
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Ad_Config_Controller {

	/** @var AIPS_Ad_Slot_Profile_Repository */
	private $profile_repo;

	/** @var AIPS_Ad_Set_Repository */
	private $ad_set_repo;

	/** @var AIPS_Cloak_Redirect_Service */
	private $cloak;

	public function __construct( $profile_repo = null, $ad_set_repo = null, $cloak = null ) {
		$this->profile_repo = $profile_repo ? $profile_repo : new AIPS_Ad_Slot_Profile_Repository();
		$this->ad_set_repo  = $ad_set_repo ? $ad_set_repo : new AIPS_Ad_Set_Repository();
		$this->cloak        = $cloak ? $cloak : new AIPS_Cloak_Redirect_Service();

		add_action( 'wp_ajax_aips_ad_profiles_list', array( $this, 'ajax_profiles_list' ) );
		add_action( 'wp_ajax_aips_ad_profile_save', array( $this, 'ajax_profile_save' ) );
		add_action( 'wp_ajax_aips_ad_profile_delete', array( $this, 'ajax_profile_delete' ) );
		add_action( 'wp_ajax_aips_ad_sets_list', array( $this, 'ajax_ad_sets_list' ) );
		add_action( 'wp_ajax_aips_ad_set_save', array( $this, 'ajax_ad_set_save' ) );
		add_action( 'wp_ajax_aips_ad_set_delete', array( $this, 'ajax_ad_set_delete' ) );
	}

	private function verify_request() {
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) ) {
			AIPS_Ajax_Response::error( __( 'Security check failed.', 'ai-post-scheduler' ), 'invalid_nonce', 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
		}
	}

	public function ajax_profiles_list() {
		$this->verify_request();
		AIPS_Ajax_Response::success( array( 'profiles' => $this->profile_repo->get_all() ) );
	}

	public function ajax_profile_save() {
		$this->verify_request();

		$id   = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$data = array(
			'name'                  => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'slug'                  => isset( $_POST['slug'] ) ? sanitize_title( wp_unslash( $_POST['slug'] ) ) : '',
			'is_active'             => isset( $_POST['is_active'] ) ? filter_var( wp_unslash( $_POST['is_active'] ), FILTER_VALIDATE_BOOLEAN ) : true,
			'paragraph_interval'    => isset( $_POST['paragraph_interval'] ) ? absint( wp_unslash( $_POST['paragraph_interval'] ) ) : 3,
			'max_ads_per_post'      => isset( $_POST['max_ads_per_post'] ) ? absint( wp_unslash( $_POST['max_ads_per_post'] ) ) : 3,
			'min_post_chars'        => isset( $_POST['min_post_chars'] ) ? absint( wp_unslash( $_POST['min_post_chars'] ) ) : 500,
			'allowed_days_of_month' => isset( $_POST['allowed_days_of_month'] ) ? sanitize_text_field( wp_unslash( $_POST['allowed_days_of_month'] ) ) : '',
			'placement_position'    => isset( $_POST['placement_position'] ) ? sanitize_key( wp_unslash( $_POST['placement_position'] ) ) : 'after_paragraphs',
			'max_per_set'                 => isset( $_POST['max_per_set'] ) ? absint( wp_unslash( $_POST['max_per_set'] ) ) : 1,
			'repeat_spacing'              => isset( $_POST['repeat_spacing'] ) ? absint( wp_unslash( $_POST['repeat_spacing'] ) ) : 1,
			'min_paragraphs_before_first' => isset( $_POST['min_paragraphs_before_first'] ) ? absint( wp_unslash( $_POST['min_paragraphs_before_first'] ) ) : 2,
			'avoid_post_end'              => isset( $_POST['avoid_post_end'] ) ? filter_var( wp_unslash( $_POST['avoid_post_end'] ), FILTER_VALIDATE_BOOLEAN ) : true,
			'avoid_adjacent_monetization' => isset( $_POST['avoid_adjacent_monetization'] ) ? filter_var( wp_unslash( $_POST['avoid_adjacent_monetization'] ), FILTER_VALIDATE_BOOLEAN ) : true,
		);

		if ( empty( $data['name'] ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Profile name is required.', 'ai-post-scheduler' ) ) );
		}

		if ( $id > 0 ) {
			$ok = $this->profile_repo->update( $id, $data );
			if ( ! $ok ) {
				AIPS_Ajax_Response::error( array( 'message' => __( 'Failed to update ad-slot profile.', 'ai-post-scheduler' ) ) );
			}
			AIPS_Ajax_Response::success( array( 'id' => $id, 'message' => __( 'Ad-slot profile updated.', 'ai-post-scheduler' ) ) );
		} else {
			$new_id = $this->profile_repo->create( $data );
			if ( ! $new_id ) {
				AIPS_Ajax_Response::error( array( 'message' => __( 'Failed to create ad-slot profile.', 'ai-post-scheduler' ) ) );
			}
			AIPS_Ajax_Response::success( array( 'id' => $new_id, 'message' => __( 'Ad-slot profile created.', 'ai-post-scheduler' ) ) );
		}
	}

	public function ajax_profile_delete() {
		$this->verify_request();
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( ! $id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Invalid profile ID.', 'ai-post-scheduler' ) ) );
		}
		// Clean up each child ad set the same way ajax_ad_set_delete() does, so
		// deleting a profile leaves no redirects or attribution rows behind.
		$attribution = new AIPS_Attribution_Repository();
		foreach ( $this->ad_set_repo->get_by_profile( $id ) as $child ) {
			$this->cloak->remove_ad_set( (int) $child->id );
			$attribution->delete_for_ad_set( (int) $child->id );
		}
		$this->profile_repo->delete( $id );
		AIPS_Ajax_Response::success( array( 'message' => __( 'Ad-slot profile deleted.', 'ai-post-scheduler' ) ) );
	}

	public function ajax_ad_sets_list() {
		$this->verify_request();
		$profile_id = isset( $_POST['profile_id'] ) ? absint( wp_unslash( $_POST['profile_id'] ) ) : 0;
		if ( ! $profile_id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Profile ID is required.', 'ai-post-scheduler' ) ) );
		}
		$ad_sets = (array) $this->ad_set_repo->get_by_profile( $profile_id );
		foreach ( $ad_sets as $ad_set ) {
			// The live /go/ad-<id> link, or '' when none is provisioned (HTML ads,
			// inactive sets, image ads without a destination, or a failed sync).
			$ad_set->tracked_url = 'image' === $ad_set->ad_type ? $this->cloak->get_ad_set_url( (int) $ad_set->id ) : '';
		}
		AIPS_Ajax_Response::success( array( 'ad_sets' => $ad_sets ) );
	}

	public function ajax_ad_set_save() {
		$this->verify_request();
		$id   = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$data = array(
			'profile_id'   => isset( $_POST['profile_id'] ) ? absint( wp_unslash( $_POST['profile_id'] ) ) : 0,
			'name'         => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'ad_type'      => isset( $_POST['ad_type'] ) ? sanitize_key( wp_unslash( $_POST['ad_type'] ) ) : 'html',
			'html_content' => isset( $_POST['html_content'] ) ? wp_kses_post( wp_unslash( $_POST['html_content'] ) ) : '',
			'image_id'     => isset( $_POST['image_id'] ) ? absint( wp_unslash( $_POST['image_id'] ) ) : 0,
			'image_url'    => isset( $_POST['image_url'] ) ? esc_url_raw( wp_unslash( $_POST['image_url'] ) ) : '',
			'target_url'   => isset( $_POST['target_url'] ) ? esc_url_raw( wp_unslash( $_POST['target_url'] ) ) : '',
			'is_active'    => isset( $_POST['is_active'] ) ? filter_var( wp_unslash( $_POST['is_active'] ), FILTER_VALIDATE_BOOLEAN ) : true,
			'weight'       => isset( $_POST['weight'] ) ? absint( wp_unslash( $_POST['weight'] ) ) : 1,
		);

		if ( empty( $data['name'] ) || ( ! $id && empty( $data['profile_id'] ) ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Profile ID and Ad Set name are required.', 'ai-post-scheduler' ) ) );
		}

		if ( $id > 0 ) {
			if ( ! $this->ad_set_repo->get_by_id( $id ) ) {
				AIPS_Ajax_Response::error( array( 'message' => __( 'Ad set not found.', 'ai-post-scheduler' ) ) );
			}
			if ( ! $this->ad_set_repo->update( $id, $data ) ) {
				AIPS_Ajax_Response::error( array( 'message' => __( 'Failed to update ad set.', 'ai-post-scheduler' ) ) );
			}
			$message = __( 'Ad set updated.', 'ai-post-scheduler' );
		} else {
			$id = $this->ad_set_repo->create( $data );
			if ( ! $id ) {
				AIPS_Ajax_Response::error( array( 'message' => __( 'Failed to create ad set.', 'ai-post-scheduler' ) ) );
			}
			$message = __( 'Ad set created.', 'ai-post-scheduler' );
		}

		// Image ads link through /go/ad-<id> so clicks are attributed to the ad set.
		$tracked  = 'image' === $data['ad_type'] ? $data['target_url'] : '';
		$sync     = $this->cloak->sync_ad_set( $id, $tracked, (bool) $data['is_active'] );
		$response = array( 'id' => $id, 'message' => $message );
		if ( is_wp_error( $sync ) ) {
			$response['warning'] = $sync->get_error_message();
		}
		AIPS_Ajax_Response::success( $response );
	}

	public function ajax_ad_set_delete() {
		$this->verify_request();
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( ! $id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Invalid ad set ID.', 'ai-post-scheduler' ) ) );
		}
		$this->cloak->remove_ad_set( $id );
		( new AIPS_Attribution_Repository() )->delete_for_ad_set( $id );
		$this->ad_set_repo->delete( $id );
		AIPS_Ajax_Response::success( array( 'message' => __( 'Ad set deleted.', 'ai-post-scheduler' ) ) );
	}
}

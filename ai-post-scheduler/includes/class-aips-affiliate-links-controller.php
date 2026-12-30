<?php
/**
 * Affiliate Links Controller
 *
 * Admin page rendering and AJAX endpoints for the Affiliate Links feature.
 *
 * @package AI_Post_Scheduler
 * @since 3.1.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Affiliate_Links_Controller {

	/**
	 * @var AIPS_Affiliate_Links_Repository
	 */
	private $repo;

	/**
	 * @var AIPS_Affiliate_Links_Service
	 */
	private $service;

	/**
	 * @var AIPS_Logger
	 */
	private $logger;

	/**
	 * @var AIPS_Affiliate_Link_Suggestions_Repository
	 */
	private $suggestions_repo;

	/**
	 * @var AIPS_Cloak_Redirect_Service
	 */
	private $cloak;

	public function __construct( $repo = null, $service = null, $logger = null, $suggestions_repo = null, $cloak = null ) {
		$this->cloak            = $cloak            ?: new AIPS_Cloak_Redirect_Service();
		$this->repo             = $repo             ?: new AIPS_Affiliate_Links_Repository();
		$this->service          = $service          ?: new AIPS_Affiliate_Links_Service( $this->repo );
		$this->logger           = $logger           ?: new AIPS_Logger();
		$this->suggestions_repo = $suggestions_repo ?: new AIPS_Affiliate_Link_Suggestions_Repository();

		add_action( 'wp_ajax_aips_affiliate_links_list',                 array( $this, 'ajax_list' ) );
		add_action( 'wp_ajax_aips_affiliate_links_get',                  array( $this, 'ajax_get' ) );
		add_action( 'wp_ajax_aips_affiliate_links_create',               array( $this, 'ajax_create' ) );
		add_action( 'wp_ajax_aips_affiliate_links_update',               array( $this, 'ajax_update' ) );
		add_action( 'wp_ajax_aips_affiliate_links_delete',               array( $this, 'ajax_delete' ) );
		add_action( 'wp_ajax_aips_affiliate_links_toggle',               array( $this, 'ajax_toggle' ) );
		add_action( 'wp_ajax_aips_affiliate_links_inject_post',          array( $this, 'ajax_inject_post' ) );
		add_action( 'wp_ajax_aips_affiliate_links_count_affected_posts',array( $this, 'ajax_count_affected_posts' ) );
		add_action( 'wp_ajax_aips_affiliate_suggestions_list',          array( $this, 'ajax_suggestions_list' ) );
		add_action( 'wp_ajax_aips_affiliate_suggestions_apply',         array( $this, 'ajax_suggestions_apply' ) );
		add_action( 'wp_ajax_aips_affiliate_suggestions_reject',        array( $this, 'ajax_suggestions_reject' ) );
		add_action( 'wp_ajax_aips_affiliate_suggestions_bulk',          array( $this, 'ajax_suggestions_bulk' ) );
		add_action( 'wp_ajax_aips_affiliate_scan_start',                array( $this, 'ajax_scan_start' ) );
		add_action( 'wp_ajax_aips_affiliate_url_replace_start',         array( $this, 'ajax_url_replace_start' ) );
		add_action( 'wp_ajax_aips_affiliate_offer_posts',               array( $this, 'ajax_offer_posts' ) );
		add_action( 'wp_ajax_aips_affiliate_orphans_scan',              array( $this, 'ajax_orphans_scan' ) );
		add_action( 'wp_ajax_aips_affiliate_replace_offer',             array( $this, 'ajax_replace_offer' ) );
	}

	/**
	 * Render the Affiliate Links admin page.
	 *
	 * @return void
	 */
	public function render_page() {
		include AIPS_PLUGIN_DIR . 'templates/admin/affiliate-links.php';
	}

	// -------------------------------------------------------------------------
	// AJAX Handlers
	// -------------------------------------------------------------------------

	/**
	 * AJAX: List mappings (paginated).
	 */
	public function ajax_list() {
		$this->verify_request();

		$page     = max( 1, absint( isset( $_POST['page'] ) ? wp_unslash( $_POST['page'] ) : 1 ) );
		$per_page = max( 1, min( 100, absint( isset( $_POST['per_page'] ) ? wp_unslash( $_POST['per_page'] ) : 20 ) ) );
		$search   = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';

		$items = array_map(
			array( 'AIPS_Affiliate_Links_Service', 'prepare_offer_for_response' ),
			(array) $this->repo->get_paginated( $per_page, $page, $search )
		);
		$total = $this->repo->get_paginated_count( $search );

		AIPS_Ajax_Response::success( array(
			'items'       => $items,
			'total'       => $total,
			'total_pages' => (int) ceil( $total / $per_page ),
			'page'        => $page,
		) );
	}

	/**
	 * AJAX: Get a single mapping by ID.
	 */
	public function ajax_get() {
		$this->verify_request();

		$id   = absint( isset( $_POST['id'] ) ? wp_unslash( $_POST['id'] ) : 0 );
		$item = $id ? $this->repo->get_by_id( $id ) : null;

		if ( ! $item ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Mapping not found.', 'ai-post-scheduler' ) ) );
		}

		AIPS_Ajax_Response::success( array( 'item' => AIPS_Affiliate_Links_Service::prepare_offer_for_response( $item ) ) );
	}

	/**
	 * AJAX: Create a new mapping.
	 */
	public function ajax_create() {
		$this->verify_request();

		$data = $this->extract_mapping_data();

		if ( empty( $data['tag'] ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Tag is required.', 'ai-post-scheduler' ) ) );
		}

		if ( empty( $data['affiliate_url'] ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Affiliate URL is required.', 'ai-post-scheduler' ) ) );
		}

		$expiry = $this->extract_expiry_data( 0 );
		if ( is_wp_error( $expiry ) ) {
			AIPS_Ajax_Response::error( array(
				'message' => $expiry->get_error_message(),
				'code'    => $expiry->get_error_code(),
			) );
		}
		$data = array_merge( $data, $expiry );

		$id = $this->repo->insert( $data );

		if ( ! $id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Failed to create mapping.', 'ai-post-scheduler' ) ) );
		}

		$response = array(
			'id'      => $id,
			'item'    => AIPS_Affiliate_Links_Service::prepare_offer_for_response( $this->repo->get_by_id( $id ) ),
			'message' => __( 'Affiliate link mapping created.', 'ai-post-scheduler' ),
		);
		$sync = $this->cloak->sync_offer( $id, $data['cloak_slug'] ?? '', $data['affiliate_url'] );
		if ( is_wp_error( $sync ) ) {
			$response['warning'] = $sync->get_error_message();
		}
		AIPS_Ajax_Response::success( $response );
	}

	/**
	 * AJAX: Update an existing mapping.
	 */
	public function ajax_update() {
		$this->verify_request();

		$id = absint( isset( $_POST['id'] ) ? wp_unslash( $_POST['id'] ) : 0 );

		if ( ! $id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Invalid ID.', 'ai-post-scheduler' ) ) );
		}

		$data   = $this->extract_mapping_data();

		if ( empty( $data['tag'] ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Tag is required.', 'ai-post-scheduler' ) ) );
		}

		if ( empty( $data['affiliate_url'] ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Affiliate URL is required.', 'ai-post-scheduler' ) ) );
		}

		$expiry = $this->extract_expiry_data( $id );
		if ( is_wp_error( $expiry ) ) {
			AIPS_Ajax_Response::error( array(
				'message' => $expiry->get_error_message(),
				'code'    => $expiry->get_error_code(),
			) );
		}
		$data = array_merge( $data, $expiry );

		$result = $this->repo->update( $id, $data );

		if ( false === $result ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Failed to update mapping.', 'ai-post-scheduler' ) ) );
		}

		// The request may omit cloak_slug (preserved), so sync from the saved offer.
		$offer    = $this->repo->get_by_id( $id );
		$response = array(
			'item'    => AIPS_Affiliate_Links_Service::prepare_offer_for_response( $offer ),
			'message' => __( 'Affiliate link mapping updated.', 'ai-post-scheduler' ),
		);
		$sync     = $this->cloak->sync_offer( $id, $offer->cloak_slug ?? '', $data['affiliate_url'] );
		if ( is_wp_error( $sync ) ) {
			$response['warning'] = $sync->get_error_message();
		}
		AIPS_Ajax_Response::success( $response );
	}

	/**
	 * AJAX: Delete a mapping.
	 */
	public function ajax_delete() {
		$this->verify_request();

		$id = absint( isset( $_POST['id'] ) ? wp_unslash( $_POST['id'] ) : 0 );

		if ( ! $id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Invalid ID.', 'ai-post-scheduler' ) ) );
		}

		$result = $this->repo->delete( $id );

		if ( false === $result ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Failed to delete mapping.', 'ai-post-scheduler' ) ) );
		}

		$this->cloak->remove_offer( $id );

		AIPS_Ajax_Response::success( array( 'message' => __( 'Mapping deleted.', 'ai-post-scheduler' ) ) );
	}

	/**
	 * AJAX: Toggle enabled state of a mapping.
	 */
	public function ajax_toggle() {
		$this->verify_request();

		$id      = absint( isset( $_POST['id'] ) ? wp_unslash( $_POST['id'] ) : 0 );
		$enabled = isset( $_POST['enabled'] ) ? filter_var( wp_unslash( $_POST['enabled'] ), FILTER_VALIDATE_BOOLEAN ) : false;

		if ( ! $id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Invalid ID.', 'ai-post-scheduler' ) ) );
		}

		$result = $this->repo->set_enabled( $id, $enabled );

		if ( false === $result ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Failed to update mapping.', 'ai-post-scheduler' ) ) );
		}

		AIPS_Ajax_Response::success( array( 'message' => __( 'Mapping updated.', 'ai-post-scheduler' ) ) );
	}

	/**
	 * AJAX: Manually inject affiliate links into a specific post.
	 */
	public function ajax_inject_post() {
		$this->verify_request();

		$post_id = absint( isset( $_POST['post_id'] ) ? wp_unslash( $_POST['post_id'] ) : 0 );

		if ( ! $post_id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Invalid post ID.', 'ai-post-scheduler' ) ) );
		}

		if ( ! get_post( $post_id ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Post not found.', 'ai-post-scheduler' ) ) );
		}

		$this->service->inject_for_post( $post_id );

		AIPS_Ajax_Response::success( array( 'message' => __( 'Affiliate links injected.', 'ai-post-scheduler' ) ) );
	}

	/**
	 * AJAX: Count posts affected by an affiliate URL.
	 */
	public function ajax_count_affected_posts() {
		$this->verify_request();

		$url   = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
		$count = $this->repo->count_posts_with_url( $url );

		AIPS_Ajax_Response::success( array(
			'count' => $count,
			'url'   => $url,
		) );
	}

	/**
	 * AJAX: List retroactive suggestions (paginated).
	 */
	public function ajax_suggestions_list() {
		$this->verify_request();

		$page     = max( 1, absint( isset( $_POST['page'] ) ? wp_unslash( $_POST['page'] ) : 1 ) );
		$per_page = max( 1, min( 100, absint( isset( $_POST['per_page'] ) ? wp_unslash( $_POST['per_page'] ) : 20 ) ) );
		$status   = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : 'pending';
		$offer_id = absint( isset( $_POST['offer_id'] ) ? wp_unslash( $_POST['offer_id'] ) : 0 );

		$items = $this->suggestions_repo->get_paginated( $per_page, $page, $status, $offer_id );
		$total = $this->suggestions_repo->count( $status, $offer_id );

		AIPS_Ajax_Response::success( array(
			'items'       => $items,
			'total'       => $total,
			'total_pages' => (int) ceil( $total / $per_page ),
			'page'        => $page,
		) );
	}

	/**
	 * AJAX: Apply a single suggestion.
	 */
	public function ajax_suggestions_apply() {
		$this->verify_request();

		$id         = absint( isset( $_POST['id'] ) ? wp_unslash( $_POST['id'] ) : ( isset( $_POST['suggestion_id'] ) ? wp_unslash( $_POST['suggestion_id'] ) : 0 ) );
		$suggestion = $id ? $this->suggestions_repo->get_by_id( $id ) : null;

		if ( ! $suggestion ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Suggestion not found.', 'ai-post-scheduler' ) ) );
		}

		if ( 'pending' !== $suggestion->status ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Only pending suggestions can be applied.', 'ai-post-scheduler' ) ) );
		}

		if ( $this->is_suggestion_offer_expired( $suggestion ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'This suggestion\'s offer has expired, so it cannot be applied.', 'ai-post-scheduler' ) ) );
		}

		$post = get_post( $suggestion->post_id );
		if ( ! $post ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Post not found.', 'ai-post-scheduler' ) ) );
		}

		if ( empty( $suggestion->after_snippet ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Suggestion has no replacement snippet.', 'ai-post-scheduler' ) ) );
		}

		$content = $post->post_content;
		if ( ! empty( $suggestion->before_snippet ) && strpos( $content, $suggestion->before_snippet ) !== false ) {
			$content = str_replace( $suggestion->before_snippet, $suggestion->after_snippet, $content );
		} else {
			// Strip prepended before_snippet if wp_kses_post altered entity matching, preventing paragraph duplication.
			$cta_only = ( ! empty( $suggestion->before_snippet ) && 0 === strpos( $suggestion->after_snippet, $suggestion->before_snippet ) )
				? ltrim( substr( $suggestion->after_snippet, strlen( $suggestion->before_snippet ) ) )
				: $suggestion->after_snippet;
			$content .= "\n" . $cta_only;
		}

		$updated = wp_update_post( array(
			'ID'           => $post->ID,
			'post_content' => wp_slash( $content ),
		), true );

		if ( is_wp_error( $updated ) || ! $updated ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Failed to update post.', 'ai-post-scheduler' ) ) );
		}

		AIPS_Container::get_instance()->make( AIPS_Link_Index_Service::class )->index_post( (int) $post->ID, true );
		$this->suggestions_repo->update_status( $id, 'applied' );

		AIPS_Ajax_Response::success( array( 'message' => __( 'Affiliate link applied to post.', 'ai-post-scheduler' ) ) );
	}

	/**
	 * AJAX: Reject a single suggestion.
	 */
	public function ajax_suggestions_reject() {
		$this->verify_request();

		$id = absint( isset( $_POST['id'] ) ? wp_unslash( $_POST['id'] ) : ( isset( $_POST['suggestion_id'] ) ? wp_unslash( $_POST['suggestion_id'] ) : 0 ) );
		if ( ! $id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Invalid ID.', 'ai-post-scheduler' ) ) );
		}

		$this->suggestions_repo->update_status( $id, 'rejected' );
		AIPS_Ajax_Response::success( array( 'message' => __( 'Suggestion rejected.', 'ai-post-scheduler' ) ) );
	}

	/**
	 * AJAX: Bulk accept or reject suggestions.
	 */
	public function ajax_suggestions_bulk() {
		$this->verify_request();

		$action  = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		$raw_ids = isset( $_POST['ids'] ) ? $_POST['ids'] : ( isset( $_POST['suggestion_ids'] ) ? $_POST['suggestion_ids'] : array() );
		$ids     = array_map( 'absint', (array) wp_unslash( $raw_ids ) );

		if ( empty( $ids ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'No suggestions selected.', 'ai-post-scheduler' ) ) );
		}

		$processed          = 0;
		$link_index_service = AIPS_Container::get_instance()->make( AIPS_Link_Index_Service::class );
		foreach ( $ids as $id ) {
			if ( 'apply' === $action || 'accept' === $action ) {
				$suggestion = $this->suggestions_repo->get_by_id( $id );
				if ( $suggestion && 'pending' === $suggestion->status && ! $this->is_suggestion_offer_expired( $suggestion ) ) {
					$post = get_post( $suggestion->post_id );
					if ( $post && ! empty( $suggestion->after_snippet ) ) {
						$content = $post->post_content;
						if ( ! empty( $suggestion->before_snippet ) && strpos( $content, $suggestion->before_snippet ) !== false ) {
							$content = str_replace( $suggestion->before_snippet, $suggestion->after_snippet, $content );
						} else {
							$cta_only = ( ! empty( $suggestion->before_snippet ) && 0 === strpos( $suggestion->after_snippet, $suggestion->before_snippet ) )
								? ltrim( substr( $suggestion->after_snippet, strlen( $suggestion->before_snippet ) ) )
								: $suggestion->after_snippet;
							$content .= "\n" . $cta_only;
						}
						$updated = wp_update_post( array(
							'ID'           => $post->ID,
							'post_content' => wp_slash( $content ),
						), true );
						if ( ! is_wp_error( $updated ) && $updated ) {
							$link_index_service->index_post( (int) $post->ID, true );
							$this->suggestions_repo->update_status( $id, 'applied' );
							$processed++;
						}
					}
				}
			} elseif ( 'reject' === $action ) {
				$this->suggestions_repo->update_status( $id, 'rejected' );
				$processed++;
			}
		}

		AIPS_Ajax_Response::success( array(
			'message'   => sprintf( __( 'Processed %d suggestions.', 'ai-post-scheduler' ), $processed ),
			'processed' => $processed,
		) );
	}

	/**
	 * AJAX: Start background retroactive affiliate scan.
	 */
	public function ajax_scan_start() {
		$this->verify_request();

		$container   = AIPS_Container::get_instance();
		$job_repo    = $container->get_job_repository();
		$job_manager = $container->get_job_manager();

		$started = AIPS_Job_Type_Lock::run(
			AIPS_Job_Registry::TYPE_AFFILIATE_LINKS_SCAN,
			static function () use ( $job_repo, $job_manager ) {
				if ( ! empty( $job_repo->get_open_jobs( AIPS_Job_Registry::TYPE_AFFILIATE_LINKS_SCAN ) ) ) {
					return new WP_Error( 'aips_affiliate_scan_open', __( 'A retroactive affiliate scan is already in progress or paused.', 'ai-post-scheduler' ) );
				}

				$total = ( new AIPS_Affiliate_Scan_Process() )->count_remaining();

				try {
					$job_id = $job_manager->dispatch(
						AIPS_Job_Registry::TYPE_AFFILIATE_LINKS_SCAN,
						array(),
						array(
							'total'  => $total,
							'origin' => array( 'source' => AIPS_Job_Origin::SOURCE_AFFILIATE_LINKS ),
						)
					);
				} catch ( Throwable $e ) {
					return new WP_Error( 'aips_affiliate_scan_not_started', $e->getMessage() );
				}

				return array(
					'job_id'  => $job_id,
					'total'   => $total,
					'message' => __( 'Retroactive affiliate scan started in the background.', 'ai-post-scheduler' ),
				);
			}
		);

		if ( is_wp_error( $started ) ) {
			AIPS_Ajax_Response::error( array( 'message' => $started->get_error_message() ) );
		}

		AIPS_Ajax_Response::success( $started );
	}

	/**
	 * AJAX: Start background affiliate URL replacement.
	 */
	public function ajax_url_replace_start() {
		$this->verify_request();

		$old_url = isset( $_POST['old_url'] ) ? esc_url_raw( wp_unslash( $_POST['old_url'] ) ) : '';
		$new_url = isset( $_POST['new_url'] ) ? esc_url_raw( wp_unslash( $_POST['new_url'] ) ) : '';

		if ( empty( $old_url ) || empty( $new_url ) ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Both Old URL and New URL are required.', 'ai-post-scheduler' ) ) );
		}

		$job_manager = AIPS_Container::get_instance()->get_job_manager();
		$total       = ( new AIPS_Affiliate_Url_Replace_Process() )->count_remaining( $old_url );

		try {
			$job_id = $job_manager->dispatch(
				AIPS_Job_Registry::TYPE_AFFILIATE_URL_REPLACE,
				array(
					'old_url' => $old_url,
					'new_url' => $new_url,
				),
				array(
					'total'  => $total,
					'origin' => array( 'source' => AIPS_Job_Origin::SOURCE_AFFILIATE_LINKS ),
				)
			);
		} catch ( Throwable $e ) {
			AIPS_Ajax_Response::error( array( 'message' => $e->getMessage() ) );
		}

		AIPS_Ajax_Response::success( array(
			'job_id'  => $job_id,
			'total'   => $total,
			'message' => __( 'Affiliate URL mass-update job started in the background.', 'ai-post-scheduler' ),
		) );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Verify nonce and capability. Dies on failure.
	 */
	private function verify_request() {
		if ( ! check_ajax_referer( 'aips_ajax_nonce', 'nonce', false ) ) {
			AIPS_Ajax_Response::error( __( 'Invalid nonce.', 'ai-post-scheduler' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			AIPS_Ajax_Response::permission_denied();
		}
	}

	/**
	 * AJAX: Get a bounded, paginated page of posts associated with a given offer ID,
	 * for the admin "Associated Posts" modal.
	 */
	public function ajax_offer_posts() {
		$this->verify_request();
		$offer_id = isset( $_POST['offer_id'] ) ? absint( wp_unslash( $_POST['offer_id'] ) ) : 0;
		if ( ! $offer_id ) {
			AIPS_Ajax_Response::error( array( 'message' => __( 'Invalid offer ID.', 'ai-post-scheduler' ) ) );
		}

		$page     = max( 1, absint( isset( $_POST['page'] ) ? wp_unslash( $_POST['page'] ) : 1 ) );
		$per_page = max( 1, min( 100, absint( isset( $_POST['per_page'] ) ? wp_unslash( $_POST['per_page'] ) : 20 ) ) );
		$total    = $this->repo->count_posts_by_offer_id( $offer_id );

		AIPS_Ajax_Response::success( array(
			'posts'       => $this->repo->get_posts_by_offer_id_paginated( $offer_id, $per_page, $page ),
			'total'       => $total,
			'total_pages' => (int) ceil( $total / $per_page ),
			'page'        => $page,
		) );
	}

	/**
	 * AJAX: Scan for posts with non-existing/deleted injected offers.
	 */
	public function ajax_orphans_scan() {
		$this->verify_request();
		AIPS_Ajax_Response::success( array( 'orphans' => $this->repo->find_orphaned_injected_posts() ) );
	}

	/**
	 * AJAX: Replace an existing-injected offer ID with a target offer ID across posts.
	 *
	 * Optional request params:
	 * - `rewrite_content` (bool, default true): also start background jobs that
	 *   rewrite links to the source offer in post content.
	 * - `dry_run` (bool, default false): only return the affected counts.
	 */
	public function ajax_replace_offer() {
		$this->verify_request();
		$source_id       = isset( $_POST['source_offer_id'] ) ? absint( wp_unslash( $_POST['source_offer_id'] ) ) : 0;
		$target_id       = isset( $_POST['target_offer_id'] ) ? absint( wp_unslash( $_POST['target_offer_id'] ) ) : 0;
		$rewrite_content = isset( $_POST['rewrite_content'] ) ? filter_var( wp_unslash( $_POST['rewrite_content'] ), FILTER_VALIDATE_BOOLEAN ) : true;
		$dry_run         = isset( $_POST['dry_run'] ) ? filter_var( wp_unslash( $_POST['dry_run'] ), FILTER_VALIDATE_BOOLEAN ) : false;

		$result = $this->service->replace_offer( $source_id, $target_id, $rewrite_content, $dry_run );
		if ( is_wp_error( $result ) ) {
			AIPS_Ajax_Response::error( array( 'message' => $result->get_error_message() ) );
		}

		$result['message'] = $dry_run
			? sprintf( __( '%d posts reference this offer.', 'ai-post-scheduler' ), $result['meta_posts'] )
			: sprintf( __( 'Updated %d posts.', 'ai-post-scheduler' ), $result['updated'] );

		AIPS_Ajax_Response::success( $result );
	}

	/**
	 * Whether a staged suggestion's offer has expired (issue #2480). Expired
	 * offers are never newly injected, including through stale suggestions.
	 *
	 * @param object $suggestion Suggestion row.
	 * @return bool
	 */
	private function is_suggestion_offer_expired( $suggestion ) {
		$offer_id = isset( $suggestion->affiliate_link_id ) ? absint( $suggestion->affiliate_link_id ) : 0;
		$offer    = $offer_id ? $this->repo->get_by_id( $offer_id ) : null;
		return $offer ? AIPS_Affiliate_Links_Service::is_offer_expired( $offer ) : false;
	}

	/**
	 * Read and validate the offer expiry fields (issue #2480) from $_POST.
	 *
	 * Each field is only returned when submitted, so a form that does not send
	 * it leaves the saved value untouched on update.
	 *
	 * - `expires_at`: 'Y-m-d' (valid through that day) or 'Y-m-d H:i' in the
	 *   site timezone; '' clears it. Stored in UTC.
	 * - `fallback_offer_id`: an existing, enabled offer other than this one
	 *   whose fallback chain does not lead back here; '' or 0 clears it.
	 *
	 * @param int $offer_id Offer being saved (0 when creating).
	 * @return array|WP_Error Data to merge into the save, or the first validation error.
	 */
	private function extract_expiry_data( $offer_id ) {
		$data = array();

		if ( isset( $_POST['expires_at'] ) ) {
			$raw        = sanitize_text_field( wp_unslash( $_POST['expires_at'] ) );
			$expires_at = AIPS_Affiliate_Links_Service::normalize_expiry_input( $raw );
			if ( is_wp_error( $expires_at ) ) {
				return $expires_at;
			}
			$data['expires_at'] = $expires_at;
		}

		if ( isset( $_POST['fallback_offer_id'] ) ) {
			$raw = trim( sanitize_text_field( wp_unslash( $_POST['fallback_offer_id'] ) ) );
			if ( '' !== $raw && ! ctype_digit( $raw ) ) {
				return new WP_Error( 'aips_fallback_invalid', __( 'The fallback offer ID is not valid.', 'ai-post-scheduler' ) );
			}

			$fallback_id = absint( $raw );
			$validation  = $this->service->validate_fallback_offer( $offer_id, $fallback_id );
			if ( is_wp_error( $validation ) ) {
				return $validation;
			}
			$data['fallback_offer_id'] = $fallback_id > 0 ? $fallback_id : null;
		}

		return $data;
	}

	/**
	 * Extract and sanitize mapping data from $_POST.
	 *
	 * @return array
	 */
	private function extract_mapping_data() {
		$raw_categories = isset( $_POST['category_ids'] ) ? wp_unslash( $_POST['category_ids'] ) : array();
		if ( is_string( $raw_categories ) ) {
			$raw_categories = array_filter( array_map( 'trim', explode( ',', $raw_categories ) ) );
		}
		$category_ids = is_array( $raw_categories ) ? array_map( 'absint', $raw_categories ) : array();

		$data = array(
			'tag'                => isset( $_POST['tag'] )                ? sanitize_text_field( wp_unslash( $_POST['tag'] ) )                : '',
			'label'              => isset( $_POST['label'] )              ? sanitize_text_field( wp_unslash( $_POST['label'] ) )              : '',
			'affiliate_url'      => isset( $_POST['affiliate_url'] )      ? esc_url_raw( wp_unslash( $_POST['affiliate_url'] ) )              : '',
			'enabled'            => isset( $_POST['enabled'] )            ? filter_var( wp_unslash( $_POST['enabled'] ), FILTER_VALIDATE_BOOLEAN ) : true,
			'cta_html'           => isset( $_POST['cta_html'] )           ? wp_kses_post( wp_unslash( $_POST['cta_html'] ) )                  : '',
			'cta_position'       => isset( $_POST['cta_position'] )       ? sanitize_text_field( wp_unslash( $_POST['cta_position'] ) )       : 'append',
			'cta_heading'        => isset( $_POST['cta_heading'] )        ? sanitize_text_field( wp_unslash( $_POST['cta_heading'] ) )        : '',
			'cta_match_text'     => isset( $_POST['cta_match_text'] )     ? sanitize_text_field( wp_unslash( $_POST['cta_match_text'] ) )     : '',
			'cta_max_insertions' => isset( $_POST['cta_max_insertions'] ) ? max( 1, min( 20, absint( wp_unslash( $_POST['cta_max_insertions'] ) ) ) ) : 1,
			'use_ai_injection'   => isset( $_POST['use_ai_injection'] )   ? filter_var( wp_unslash( $_POST['use_ai_injection'] ), FILTER_VALIDATE_BOOLEAN ) : false,
			'keywords'           => isset( $_POST['keywords'] )           ? sanitize_text_field( wp_unslash( $_POST['keywords'] ) )           : '',
			'category_ids'       => $category_ids,
			'prompt_guidance'    => isset( $_POST['prompt_guidance'] )    ? sanitize_textarea_field( wp_unslash( $_POST['prompt_guidance'] ) ): '',
			'is_global_fallback' => isset( $_POST['is_global_fallback'] ) ? filter_var( wp_unslash( $_POST['is_global_fallback'] ), FILTER_VALIDATE_BOOLEAN ) : false,
		);

		// Only pass these through when submitted, so a form that does not know
		// about them cannot blank saved values on update.
		foreach ( array( 'promo_code', 'preferred_anchors', 'injection_mode', 'cloak_slug' ) as $field ) {
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}
			$value = wp_unslash( $_POST[ $field ] );
			if ( 'cloak_slug' === $field ) {
				$data[ $field ] = sanitize_title( $value );
			} elseif ( 'injection_mode' === $field ) {
				$data[ $field ] = sanitize_key( $value );
			} else {
				$data[ $field ] = sanitize_text_field( $value );
			}
		}

		return $data;
	}
}

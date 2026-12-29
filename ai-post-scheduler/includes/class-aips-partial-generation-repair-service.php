<?php
/**
 * Partial Generation Repair Service
 *
 * Automatically or manually repairs only invalid components of partial posts
 * without replaying placeholder titles, with an attempt cap and terminal
 * `partial_exhausted` state.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.5
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Partial_Generation_Repair_Service
 */
class AIPS_Partial_Generation_Repair_Service {

	public const META_GENERATION_RETRY = AIPS_Post_Manager::META_GENERATION_RETRY;
	public const META_GENERATION_STATE = AIPS_Post_Manager::META_GENERATION_STATE;

	public const STATE_COMPLETE          = 'complete';
	public const STATE_PARTIAL_RETRYABLE = 'partial_retryable';
	public const STATE_PARTIAL_EXHAUSTED = 'partial_exhausted';

	/** @var AIPS_Component_Regeneration_Service */
	private $regen_service;

	/** @var AIPS_Generation_Component_Validator */
	private $validator;

	/** @var AIPS_Post_Manager */
	private $post_manager;

	/** @var AIPS_History_Repository_Interface */
	private $history_repo;

	/** @var AIPS_Logger_Interface */
	private $logger;

	/** @var AIPS_History_Maintenance_Repository */
	private $history_maintenance;

	/**
	 * Constructor.
	 */
	public function __construct(
		?AIPS_Component_Regeneration_Service $regen_service = null,
		?AIPS_Generation_Component_Validator $validator = null,
		?AIPS_Post_Manager $post_manager = null,
		?AIPS_History_Repository_Interface $history_repo = null,
		?AIPS_Logger_Interface $logger = null,
		?AIPS_History_Maintenance_Repository $history_maintenance = null
	) {
		$container           = AIPS_Container::get_instance();
		$this->regen_service = $regen_service ?: new AIPS_Component_Regeneration_Service();
		$this->validator     = $validator ?: new AIPS_Generation_Component_Validator();
		$this->post_manager  = $post_manager ?: new AIPS_Post_Manager();
		$this->history_repo  = $history_repo ?: ( $container->has( AIPS_History_Repository_Interface::class ) ? $container->make( AIPS_History_Repository_Interface::class ) : new AIPS_History_Repository() );
		$this->logger        = $logger ?: ( $container->has( AIPS_Logger_Interface::class ) ? $container->make( AIPS_Logger_Interface::class ) : new AIPS_Logger() );
		$this->history_maintenance = $history_maintenance ?: ( $container->has( AIPS_History_Maintenance_Repository::class ) ? $container->make( AIPS_History_Maintenance_Repository::class ) : AIPS_History_Maintenance_Repository::instance() );
	}

	/**
	 * Repair invalid components of a partial post.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $force   Whether to bypass `partial_exhausted` and `next_retry_at` guards (admin retry).
	 * @return array|WP_Error Result summary or WP_Error.
	 */
	public function repair( int $post_id, bool $force = false ) {
		if ( $post_id <= 0 ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'ai-post-scheduler' ) );
		}
		$lock_key = 'partial_repair_' . $post_id;
		if ( ! AIPS_Lock::acquire( $lock_key, 5 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'repair_in_progress', __( 'Partial repair is already running for this post.', 'ai-post-scheduler' ) );
		}

		try {
			return $this->repair_unlocked( $post_id, $force );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'repair_failed', $e->getMessage(), array( 'exception' => $e ) );
		} finally {
			AIPS_Lock::release( $lock_key );
		}
	}

	/**
	 * Perform repair while the caller holds the per-post lease.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $force Whether to bypass retry guards.
	 * @return array|WP_Error Repair result.
	 */
	private function repair_unlocked( int $post_id, bool $force = false ) {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'ai-post-scheduler' ) );
		}

		$current_state = (string) get_post_meta( $post_id, self::META_GENERATION_STATE, true );
		if ( ! $force && self::STATE_PARTIAL_EXHAUSTED === $current_state ) {
			return new WP_Error( 'partial_exhausted', __( 'Maximum partial repair attempts reached; manual retry required.', 'ai-post-scheduler' ) );
		}

		$retry_meta = $this->get_retry_meta( $post_id );
		$now        = time();
		if ( ! $force && ! empty( $retry_meta['next_retry_at'] ) && (int) $retry_meta['next_retry_at'] > $now ) {
			return new WP_Error( 'repair_deferred', __( 'Partial repair is waiting for retry backoff.', 'ai-post-scheduler' ) );
		}

		$statuses = $this->post_manager->reconcile_generation_status_meta_from_post( $post_id );
		if ( ! is_array( $statuses ) ) {
			return new WP_Error( 'reconcile_failed', __( 'Could not inspect component statuses.', 'ai-post-scheduler' ) );
		}

		$invalid = $this->get_invalid_components( $post, $statuses );
		if ( empty( $invalid ) ) {
			$this->finalize_complete_post( $post_id, null );
			return array(
				'status'   => self::STATE_COMPLETE,
				'repaired' => array(),
				'errors'   => array(),
			);
		}

		$history_id = $this->resolve_history_id_for_post( $post_id );
		$context    = $history_id ? $this->regen_service->get_generation_context( $history_id ) : new WP_Error( 'no_history', __( 'No generation history found for post.', 'ai-post-scheduler' ) );

		if ( is_wp_error( $context ) ) {
			$this->record_non_systemic_failure( $post_id, $retry_meta, $now, $context->get_error_message(), array_keys( $invalid ) );
			return $context;
		}

		$title_valid                = empty( $invalid['post_title'] );
		$context['post_id']         = $post_id;
		$context['history_id']      = $history_id;
		$context['current_title']   = $title_valid ? (string) $post->post_title : '';
		$context['current_excerpt'] = empty( $invalid['post_excerpt'] ) ? (string) $post->post_excerpt : '';
		$context['current_content'] = empty( $invalid['post_content'] ) ? (string) $post->post_content : '';
		if ( ! empty( $invalid['post_images'] ) ) {
			$context['preserve_placeholders'] = true;
		}

		$repaired      = array();
		$errors        = array();
		$systemic_err  = null;
		$post_updates  = array( 'ID' => $post_id );
		$status_overrides = array();

		// 1. Content
		if ( ! empty( $invalid['post_content'] ) ) {
			$res = $this->regen_service->regenerate_content( $context );
			if ( is_wp_error( $res ) ) {
				if ( $this->is_systemic_error( $res ) ) {
					$systemic_err = $res;
				} else {
					$errors['post_content'] = $res->get_error_message();
				}
			} else {
				$check = $this->validator->validate_content( (string) $res, array( 'min_words' => 1, 'require_block' => false ) );
				if ( $check['valid'] ) {
					$post_updates['post_content']    = $res;
					$context['current_content']      = $res;
					$repaired[]                      = 'post_content';
					$status_overrides['post_content'] = true;
				} else {
					$errors['post_content'] = sprintf( __( 'Regenerated content failed validation (%s).', 'ai-post-scheduler' ), $check['reason'] );
				}
			}
		}

		// 2. Title
		if ( null === $systemic_err && ! empty( $invalid['post_title'] ) ) {
			$res = $this->regen_service->regenerate_title( $context );
			if ( is_wp_error( $res ) ) {
				if ( $this->is_systemic_error( $res ) ) {
					$systemic_err = $res;
				} else {
					$errors['post_title'] = $res->get_error_message();
				}
			} else {
				$check = $this->validator->validate_title( (string) $res, array( 'min_length' => 1 ) );
				if ( $check['valid'] ) {
					$post_updates['post_title']     = $res;
					$context['current_title']       = $res;
					$repaired[]                     = 'post_title';
					$status_overrides['post_title'] = true;
				} else {
					$errors['post_title'] = sprintf( __( 'Regenerated title failed validation (%s).', 'ai-post-scheduler' ), $check['reason'] );
				}
			}
		}

		// 3. Excerpt
		if ( null === $systemic_err && ! empty( $invalid['post_excerpt'] ) ) {
			$res = $this->regen_service->regenerate_excerpt( $context );
			if ( is_wp_error( $res ) ) {
				if ( $this->is_systemic_error( $res ) ) {
					$systemic_err = $res;
				} else {
					$errors['post_excerpt'] = $res->get_error_message();
				}
			} else {
				$check = $this->validator->validate_excerpt( (string) $res, array(
					'title'      => isset( $context['current_title'] ) ? (string) $context['current_title'] : '',
					'min_length' => 1,
				) );
				if ( $check['valid'] ) {
					$post_updates['post_excerpt']     = $res;
					$context['current_excerpt']       = $res;
					$repaired[]                       = 'post_excerpt';
					$status_overrides['post_excerpt'] = true;
				} else {
					$errors['post_excerpt'] = sprintf( __( 'Regenerated excerpt failed validation (%s).', 'ai-post-scheduler' ), $check['reason'] );
				}
			}
		}

		// 4. Slug (if enabled and invalid)
		$gen_ctx = isset( $context['generation_context'] ) && $context['generation_context'] instanceof AIPS_Generation_Context
			? $context['generation_context']
			: null;
		if ( null === $systemic_err && $gen_ctx && $gen_ctx->should_generate_slug() && array_key_exists( 'post_slug', $statuses ) && ! $statuses['post_slug'] ) {
			$res = $this->regen_service->regenerate_slug( $context );
			if ( is_wp_error( $res ) ) {
				if ( $this->is_systemic_error( $res ) ) {
					$systemic_err = $res;
				} else {
					$errors['post_slug'] = $res->get_error_message();
				}
			} else {
				$check = $this->validator->validate_slug( (string) $res );
				if ( $check['valid'] ) {
					$post_updates['post_name']     = sanitize_title( (string) $res );
					$repaired[]                    = 'post_slug';
					$status_overrides['post_slug'] = true;
				} else {
					$errors['post_slug'] = sprintf( __( 'Regenerated slug failed validation (%s).', 'ai-post-scheduler' ), $check['reason'] );
				}
			}
		}

		// 5. Featured image (only if marked invalid)
		if ( null === $systemic_err && ! empty( $invalid['featured_image'] ) ) {
			$res = $this->regen_service->regenerate_featured_image( $context );
			if ( is_wp_error( $res ) ) {
				if ( $this->is_systemic_error( $res ) ) {
					$systemic_err = $res;
				} else {
					$errors['featured_image'] = $res->get_error_message();
				}
			} else {
				$attachment_id = is_array( $res ) && ! empty( $res['attachment_id'] ) ? absint( $res['attachment_id'] ) : 0;
				if ( $attachment_id > 0 && 'attachment' === get_post_type( $attachment_id ) && 0 === strpos( (string) get_post_mime_type( $attachment_id ), 'image/' ) ) {
					if ( $this->post_manager->set_featured_image( $post_id, $attachment_id ) ) {
						$repaired[]                         = 'featured_image';
						$status_overrides['featured_image'] = true;
					} else {
						$errors['featured_image'] = __( 'Failed to attach regenerated featured image to post.', 'ai-post-scheduler' );
					}
				} else {
					$errors['featured_image'] = __( 'Regenerated featured image returned an invalid attachment.', 'ai-post-scheduler' );
				}
			}
		}

		// 6. Content images (only if marked invalid)
		$post_images_updated = false;
		$post_images_failed  = false;
		if ( null === $systemic_err && ! empty( $invalid['post_images'] ) ) {
			$generated_repo = new AIPS_Post_Images_Generated_Repository();
			$failed_rows    = array_values( array_filter(
				(array) $generated_repo->get_by_post_id( $post_id ),
				static function( $row ) {
					return is_object( $row ) && isset( $row->status ) && 'failed' === $row->status;
				}
			) );

			$target_image_ids = ! empty( $failed_rows )
				? array_map( static function( $row ) {
					return (int) $row->id;
				}, $failed_rows )
				: array( 'all' );

			foreach ( $target_image_ids as $target_image_id ) {
				$res = $this->regen_service->regenerate_post_images( $context, $target_image_id );
				if ( is_wp_error( $res ) ) {
					if ( $this->is_systemic_error( $res ) ) {
						$systemic_err = $res;
						break;
					}
					$errors['post_images'] = $res->get_error_message();
					$post_images_failed    = true;
					continue;
				}

				if ( is_array( $res ) && isset( $res['content'] ) && is_string( $res['content'] ) && '' !== $res['content'] ) {
					$context['current_content']   = $res['content'];
					$post_updates['post_content'] = $res['content'];
					$post_images_updated          = true;
				}

				if ( is_array( $res ) && ! empty( $res['post_images'] ) && is_array( $res['post_images'] ) ) {
					foreach ( $res['post_images'] as $image_res ) {
						if ( is_array( $image_res ) && isset( $image_res['status'] ) && 'failed' === $image_res['status'] ) {
							$post_images_failed    = true;
							$errors['post_images'] = ! empty( $image_res['error_message'] )
								? (string) $image_res['error_message']
								: __( 'One or more content images failed to regenerate.', 'ai-post-scheduler' );
						}
					}
				}
			}

			if ( ! empty( $context['preserve_placeholders'] ) && isset( $post_updates['post_content'] ) ) {
				$post_updates['post_content'] = AIPS_Post_Images_Service::strip_unresolved_placeholders( $post_updates['post_content'] );
			}
		}

		if ( count( $post_updates ) > 1 ) {
			$update_result = wp_update_post( wp_slash( $post_updates ), true );
			if ( is_wp_error( $update_result ) ) {
				$errors['post_update'] = $update_result->get_error_message();
				$post_images_updated   = false;
				unset(
					$status_overrides['post_content'],
					$status_overrides['post_title'],
					$status_overrides['post_excerpt'],
					$status_overrides['post_slug']
				);
			}
		}

		if ( $post_images_updated ) {
			( new AIPS_Post_Images_Service() )->sync_generated_rows_from_content(
				$post_id,
				(string) get_post_field( 'post_content', $post_id )
			);
		}

		if ( ! empty( $invalid['post_images'] ) && null === $systemic_err && ! $post_images_failed && ! isset( $errors['post_update'] ) && ! isset( $errors['post_images'] ) ) {
			$remaining_images = ( new AIPS_Post_Images_Generated_Repository() )->get_by_post_id( $post_id );
			$has_failed_row   = ! empty( $remaining_images ) && in_array( 'failed', wp_list_pluck( $remaining_images, 'status' ), true );
			if ( ! $has_failed_row ) {
				$repaired[]                      = 'post_images';
				$status_overrides['post_images'] = true;
			}
		}

		$updated_statuses = $this->post_manager->reconcile_generation_status_meta_from_post( $post_id, $status_overrides );
		$still_invalid    = $this->get_invalid_components( get_post( $post_id ), is_array( $updated_statuses ) ? $updated_statuses : array() );

		if ( null !== $systemic_err ) {
			$backoff = $this->backoff_for_attempt( max( 1, (int) $retry_meta['count'] + 1 ) );
			$retry_meta['last_error']    = $systemic_err->get_error_message();
			$retry_meta['next_retry_at'] = $now + $backoff;
			update_post_meta( $post_id, self::META_GENERATION_RETRY, $retry_meta );
			update_post_meta( $post_id, self::META_GENERATION_STATE, self::STATE_PARTIAL_RETRYABLE );

			return $systemic_err;
		}

		if ( empty( $still_invalid ) ) {
			$this->finalize_complete_post( $post_id, $gen_ctx );
			return array(
				'status'   => self::STATE_COMPLETE,
				'repaired' => $repaired,
				'errors'   => $errors,
			);
		}

		$error_message = ! empty( $errors ) ? implode( '; ', $errors ) : __( 'Component validation still failing.', 'ai-post-scheduler' );
		$final_state   = $this->record_non_systemic_failure( $post_id, $retry_meta, $now, $error_message, array_keys( $still_invalid ) );

		return array(
			'status'   => $final_state,
			'repaired' => $repaired,
			'errors'   => $errors,
		);
	}

	/**
	 * Process due partial repairs in a background tick.
	 *
	 * @param int $cap Maximum posts to attempt per tick.
	 * @return array{attempted: int, repaired: int, exhausted: int}
	 */
	public function process_scheduled_repairs( int $cap = 3 ): array {
		if ( AIPS_Config::get_instance()->is_scheduled_ai_generation_prevented() ) {
			return array( 'attempted' => 0, 'repaired' => 0, 'exhausted' => 0 );
		}

		if ( class_exists( 'AIPS_Recovery_Budget' ) ) {
			$budget_info = ( new AIPS_Recovery_Budget() )->calculate( $cap );
			$cap         = (int) $budget_info['budget'];
			if ( $cap <= 0 ) {
				return array( 'attempted' => 0, 'repaired' => 0, 'exhausted' => 0 );
			}
		} elseif ( $cap <= 0 ) {
			return array( 'attempted' => 0, 'repaired' => 0, 'exhausted' => 0 );
		}

		$candidate_limit = max( 25, $cap * 10 );
		$query = new WP_Query( array(
			'post_type'              => 'any',
			'post_status'            => 'draft',
			'posts_per_page'         => $candidate_limit,
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'meta_query'             => array(
				'relation' => 'AND',
				array(
					'key'   => AIPS_Post_Manager::META_GENERATION_INCOMPLETE,
					'value' => 'true',
				),
				array(
					'relation' => 'OR',
					array(
						'key'     => self::META_GENERATION_STATE,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => self::META_GENERATION_STATE,
						'value'   => self::STATE_PARTIAL_EXHAUSTED,
						'compare' => '!=',
					),
				),
			),
		) );

		$attempted = 0;
		$repaired  = 0;
		$exhausted = 0;

		foreach ( (array) $query->posts as $post_id ) {
			$post_id = (int) $post_id;
			$res     = $this->repair( $post_id, false );
			if ( is_wp_error( $res ) ) {
				if ( $this->is_systemic_error( $res ) ) {
					break;
				}
				if ( in_array( (string) $res->get_error_code(), array( 'repair_deferred', 'repair_in_progress', 'partial_exhausted', 'post_not_found' ), true ) ) {
					continue;
				}
				$attempted++;
				if ( self::STATE_PARTIAL_EXHAUSTED === (string) get_post_meta( $post_id, self::META_GENERATION_STATE, true ) ) {
					$exhausted++;
				}
				if ( $attempted >= $cap ) {
					break;
				}
				continue;
			}
			$attempted++;
			if ( isset( $res['status'] ) && self::STATE_COMPLETE === $res['status'] ) {
				$repaired++;
			} elseif ( isset( $res['status'] ) && self::STATE_PARTIAL_EXHAUSTED === $res['status'] ) {
				$exhausted++;
			}
			if ( $attempted >= $cap ) {
				break;
			}
		}

		return array(
			'attempted' => $attempted,
			'repaired'  => $repaired,
			'exhausted' => $exhausted,
		);
	}

	/**
	 * Determine which required components are invalid.
	 *
	 * @param WP_Post $post     Post object.
	 * @param array   $statuses Component status map.
	 * @return array<string, bool> Map of invalid required components.
	 */
	private function get_invalid_components( $post, array $statuses ): array {
		$invalid = array();

		if ( empty( $statuses['post_content'] ) ) {
			$invalid['post_content'] = true;
		}
		if ( empty( $statuses['post_title'] ) ) {
			$invalid['post_title'] = true;
		}
		if ( empty( $statuses['post_excerpt'] ) ) {
			$invalid['post_excerpt'] = true;
		}
		if ( array_key_exists( 'featured_image', $statuses ) && ! $statuses['featured_image'] ) {
			$invalid['featured_image'] = true;
		}
		if ( array_key_exists( 'post_images', $statuses ) && ! $statuses['post_images'] ) {
			$invalid['post_images'] = true;
		}

		return $invalid;
	}

	/**
	 * Record a non-systemic repair failure, advancing retry count/backoff and
	 * transitioning to partial_exhausted once the max-retry limit is reached.
	 *
	 * @param int    $post_id       Post ID.
	 * @param array  $retry_meta    Current retry metadata.
	 * @param int    $now           Current Unix timestamp.
	 * @param string $error_message Failure summary message.
	 * @param array  $per_component Remaining invalid component keys.
	 * @return string Resulting generation state (`STATE_PARTIAL_RETRYABLE` or `STATE_PARTIAL_EXHAUSTED`).
	 */
	private function record_non_systemic_failure( int $post_id, array $retry_meta, int $now, string $error_message, array $per_component ): string {
		$max_retries = max( 1, (int) apply_filters( 'aips_partial_max_retries', AIPS_Config::get_instance()->get_option( 'aips_partial_max_retries', 3 ) ) );
		$new_count   = (int) $retry_meta['count'] + 1;

		$retry_meta['count']         = $new_count;
		$retry_meta['last_error']    = $error_message;
		$retry_meta['per_component'] = $per_component;

		if ( $new_count >= $max_retries ) {
			$retry_meta['next_retry_at'] = 0;
			update_post_meta( $post_id, self::META_GENERATION_RETRY, $retry_meta );
			update_post_meta( $post_id, self::META_GENERATION_STATE, self::STATE_PARTIAL_EXHAUSTED );

			do_action( 'aips_partial_generation_exhausted', array(
				'post_id'       => $post_id,
				'attempts'      => $new_count,
				'last_error'    => $retry_meta['last_error'],
				'dedupe_key'    => 'partial_exhausted_' . $post_id,
				'dedupe_window' => 3600,
			) );

			return self::STATE_PARTIAL_EXHAUSTED;
		}

		$retry_meta['next_retry_at'] = $now + $this->backoff_for_attempt( $new_count );
		update_post_meta( $post_id, self::META_GENERATION_RETRY, $retry_meta );
		update_post_meta( $post_id, self::META_GENERATION_STATE, self::STATE_PARTIAL_RETRYABLE );

		return self::STATE_PARTIAL_RETRYABLE;
	}

	/**
	 * Mark a repaired post complete and restore intended post status.
	 *
	 * @param int                          $post_id Post ID.
	 * @param AIPS_Generation_Context|null $gen_ctx Generation context.
	 */
	private function finalize_complete_post( int $post_id, ?AIPS_Generation_Context $gen_ctx ): void {
		update_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'false' );
		update_post_meta( $post_id, self::META_GENERATION_STATE, self::STATE_COMPLETE );
		delete_post_meta( $post_id, AIPS_Post_Manager::META_PLACEHOLDER_COMPONENTS );

		$intended_status = (string) get_post_meta( $post_id, AIPS_Post_Manager::META_ORIGINAL_POST_STATUS, true );
		if ( '' === $intended_status && $gen_ctx ) {
			$intended_status = (string) $gen_ctx->get_post_status();
		}

		if ( '' !== $intended_status && 'draft' !== $intended_status && get_post_status( $post_id ) === 'draft' ) {
			wp_update_post( array(
				'ID'          => $post_id,
				'post_status' => $intended_status,
			) );
		}

		$this->history_maintenance->sync_generation_status_for_post( $post_id, false );
	}

	/**
	 * Resolve generation history ID for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	private function resolve_history_id_for_post( int $post_id ): int {
		$row = $this->history_repo->get_by_post_id( $post_id );
		if ( $row && ! empty( $row->id ) ) {
			return (int) $row->id;
		}

		return 0;
	}

	/**
	 * Load normalized retry metadata.
	 *
	 * @param int $post_id Post ID.
	 * @return array{count: int, last_error: string, next_retry_at: int, per_component: array}
	 */
	private function get_retry_meta( int $post_id ): array {
		$raw = get_post_meta( $post_id, self::META_GENERATION_RETRY, true );
		if ( ! is_array( $raw ) ) {
			$raw = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : array();
		}
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		return array(
			'count'         => isset( $raw['count'] ) ? (int) $raw['count'] : 0,
			'last_error'    => isset( $raw['last_error'] ) ? (string) $raw['last_error'] : '',
			'next_retry_at' => isset( $raw['next_retry_at'] ) ? (int) $raw['next_retry_at'] : 0,
			'per_component' => isset( $raw['per_component'] ) && is_array( $raw['per_component'] ) ? $raw['per_component'] : array(),
		);
	}

	/**
	 * Backoff schedule: 15m, 1h, 6h.
	 *
	 * @param int $attempt Attempt number (1-based).
	 * @return int Seconds.
	 */
	private function backoff_for_attempt( int $attempt ): int {
		$schedule = array(
			1 => 900,
			2 => HOUR_IN_SECONDS,
			3 => 6 * HOUR_IN_SECONDS,
		);
		return isset( $schedule[ $attempt ] ) ? $schedule[ $attempt ] : 6 * HOUR_IN_SECONDS;
	}

	/**
	 * Determine whether a WP_Error is systemic.
	 *
	 * @param WP_Error $error Error instance.
	 * @return bool
	 */
	private function is_systemic_error( WP_Error $error ): bool {
		if ( class_exists( 'AIPS_AI_Error_Classifier' ) && method_exists( 'AIPS_AI_Error_Classifier', 'is_systemic_generation_error' ) ) {
			return AIPS_AI_Error_Classifier::is_systemic_generation_error( $error );
		}

		$codes = array(
			'circuit_breaker_open',
			'rate_limit_exceeded',
			'insufficient_quota',
			'ai_unavailable',
			'no_connector',
			'aips_generation_rate_limit_exceeded',
		);
		$code = (string) $error->get_error_code();
		if ( in_array( $code, $codes, true ) ) {
			return true;
		}
		$data = $error->get_error_data();
		return is_array( $data ) && ! empty( $data['cause_code'] ) && in_array( (string) $data['cause_code'], $codes, true );
	}
}

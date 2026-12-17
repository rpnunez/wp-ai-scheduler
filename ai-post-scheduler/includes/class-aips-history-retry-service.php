<?php
/**
 * History Retry Service
 *
 * Retries a generation history record. Shared by the History screen (AJAX),
 * the `aips/v1` REST API and the `aips/retry-generation` ability.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AIPS_History_Retry_Service
 */
class AIPS_History_Retry_Service {

	/** @var callable */
	private $repair_factory;

	/** @var callable */
	private $regen_factory;

	/** @var callable */
	private $generator_factory;

	/**
	 * Constructor.
	 *
	 * @param callable|null $repair_factory    Returns the partial-generation repair service.
	 * @param callable|null $regen_factory     Returns the component regeneration service.
	 * @param callable|null $generator_factory Returns the post generator.
	 */
	public function __construct( ?callable $repair_factory = null, ?callable $regen_factory = null, ?callable $generator_factory = null ) {
		$this->repair_factory    = $repair_factory ?: static function () {
			return new AIPS_Partial_Generation_Repair_Service();
		};
		$this->regen_factory     = $regen_factory ?: static function () {
			return new AIPS_Component_Regeneration_Service();
		};
		$this->generator_factory = $generator_factory ?: static function () {
			return new AIPS_Generator();
		};
	}

	/**
	 * Retry a history record.
	 *
	 * An existing incomplete post is repaired in place; otherwise a new
	 * generation runs from the record's original context.
	 *
	 * @param object $history_item History row.
	 * @return array<string, mixed>|WP_Error Result payload, or the failure reason.
	 */
	public function retry( $history_item ) {
		$trigger_detail = sprintf(
			/* translators: %d: history record ID */
			__( 'Retry of History #%d', 'ai-post-scheduler' ),
			(int) $history_item->id
		);

		if ( ! empty( $history_item->post_id ) ) {
			$post_id       = absint( $history_item->post_id );
			$is_incomplete = ( 'true' === (string) get_post_meta( $post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true ) );

			if ( $post_id > 0 && get_post( $post_id ) && ( $is_incomplete || 'partial' === (string) $history_item->status ) ) {
				return $this->repair( $post_id );
			}
		}

		// Rebuild the real generation context (template/schedule and author-topic rows).
		$rebuilt   = call_user_func( $this->regen_factory )->get_generation_context( (int) $history_item->id );
		$generator = call_user_func( $this->generator_factory );

		if ( ! is_wp_error( $rebuilt ) && ! empty( $rebuilt['generation_context'] ) && $rebuilt['generation_context'] instanceof AIPS_Generation_Context ) {
			if ( method_exists( $rebuilt['generation_context'], 'set_trigger_context' ) ) {
				$rebuilt['generation_context']->set_trigger_context( array( 'detail' => $trigger_detail ) );
			}
			$result = $generator->generate_post( $rebuilt['generation_context'] );
		} elseif ( ! empty( $history_item->template_id ) ) {
			$template = ( new AIPS_Templates() )->get( $history_item->template_id );
			if ( ! $template ) {
				return new WP_Error( 'aips_template_missing', __( 'Template no longer exists.', 'ai-post-scheduler' ) );
			}
			$result = $generator->generate_post(
				$template,
				null,
				null,
				array(
					'creation_method' => 'retry',
					'trigger_context' => array( 'detail' => $trigger_detail ),
				)
			);
		} else {
			return new WP_Error( 'aips_not_retryable', __( 'History item has no recoverable template or author topic context.', 'ai-post-scheduler' ) );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'message' => __( 'Post regenerated successfully!', 'ai-post-scheduler' ),
			'post_id' => $result,
		);
	}

	/**
	 * Repair an incomplete post instead of creating a duplicate.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed>|WP_Error
	 */
	private function repair( $post_id ) {
		$repair = call_user_func( $this->repair_factory )->repair( $post_id, true );

		if ( is_wp_error( $repair ) ) {
			return $repair;
		}

		if ( ! is_array( $repair ) || AIPS_Partial_Generation_Repair_Service::STATE_COMPLETE !== ( $repair['status'] ?? '' ) ) {
			$errors  = isset( $repair['errors'] ) && is_array( $repair['errors'] ) ? array_values( $repair['errors'] ) : array();
			$message = ! empty( $errors ) ? implode( '; ', $errors ) : __( 'Partial post repair did not complete; some components remain invalid.', 'ai-post-scheduler' );

			return new WP_Error(
				'aips_repair_incomplete',
				$message,
				array(
					'status'   => $repair['status'] ?? '',
					'repaired' => $repair['repaired'] ?? array(),
					'errors'   => $repair['errors'] ?? array(),
				)
			);
		}

		return array(
			'message'  => __( 'Partial post repaired successfully!', 'ai-post-scheduler' ),
			'post_id'  => $post_id,
			'repaired' => $repair['repaired'] ?? array(),
		);
	}
}

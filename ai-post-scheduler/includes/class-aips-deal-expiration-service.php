<?php
/**
 * Service for Dynamic Meta-Driven Deal & Coupon Expiration Engine.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Deal_Expiration_Service {

	/**
	 * Process a single deal/coupon post: if `offer_expires_at` is in the past,
	 * swap `_aips_affiliate_injected` to `fallback_offer_id` or archive the post to `draft`.
	 *
	 * @param int      $post_id Post ID.
	 * @param int|null $now     Optional Unix timestamp for testing.
	 * @return string Action taken: 'none' | 'swapped' | 'archived'.
	 */
	public function process_post_expiration( $post_id, $now = null ) {
		$post_id    = absint( $post_id );
		$expires_at = get_post_meta( $post_id, 'offer_expires_at', true );
		if ( '' === $expires_at ) {
			return 'none';
		}

		$expiry_ts = is_numeric( $expires_at ) ? (int) $expires_at : strtotime( (string) $expires_at );
		$now_ts    = null !== $now ? (int) $now : time();

		if ( ! $expiry_ts || $expiry_ts > $now_ts ) {
			return 'none';
		}

		$fallback_id = absint( get_post_meta( $post_id, 'fallback_offer_id', true ) );
		if ( $fallback_id > 0 ) {
			update_post_meta( $post_id, '_aips_affiliate_injected', array( $fallback_id ) );
			delete_post_meta( $post_id, 'offer_expires_at' );
			return 'swapped';
		}

		wp_update_post( array(
			'ID'          => $post_id,
			'post_status' => 'draft',
		) );

		return 'archived';
	}
}

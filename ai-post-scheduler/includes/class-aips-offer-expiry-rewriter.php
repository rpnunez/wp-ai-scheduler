<?php
/**
 * Link Rewriter, Fallback Validator, and Unpublish Helper for Deal/Offer Expiration.
 *
 * Extracted from AIPS_Deal_Expiration_Service to isolate URL rewriting,
 * fallback offer validation, and the opt-in unpublish-to-draft transition
 * behind a single testable collaborator.
 *
 * @package AI_Post_Scheduler
 * @since   3.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AIPS_Offer_Expiry_Rewriter
 */
class AIPS_Offer_Expiry_Rewriter {

	/**
	 * @var AIPS_Affiliate_Links_Repository
	 */
	private $repo;

	/**
	 * @var AIPS_Affiliate_Url_Replace_Process
	 */
	private $url_replacer;

	/**
	 * @var AIPS_Logger|object
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param AIPS_Affiliate_Links_Repository|null    $repo         Offer repository.
	 * @param AIPS_Affiliate_Url_Replace_Process|null $url_replacer Content URL replacer.
	 * @param AIPS_Logger|object|null                 $logger       Logger with a log( $message, $level, $context ) method.
	 */
	public function __construct( $repo = null, $url_replacer = null, $logger = null ) {
		$this->repo         = $repo ?: new AIPS_Affiliate_Links_Repository();
		$this->url_replacer = $url_replacer ?: new AIPS_Affiliate_Url_Replace_Process( $this->repo );
		$this->logger       = $logger ?: new AIPS_Logger();
	}

	/**
	 * Validate a fallback affiliate offer for a deal post.
	 *
	 * The fallback must exist, be enabled, have a destination URL and must not
	 * be one of the offers being retired (self-replacement).
	 *
	 * Since 3.10.0 an expired offer is rejected too; process_post_expiration()
	 * first follows an expired fallback's own chain to a usable offer.
	 *
	 * @param int      $fallback_id Affiliate offer ID.
	 * @param int[]    $retired_ids Offer IDs being retired from the deal post.
	 * @param int|null $now_ts      Optional Unix timestamp (UTC).
	 * @return true|WP_Error
	 */
	public function validate_fallback( $fallback_id, array $retired_ids = array(), $now_ts = null ) {
		$fallback_id = absint( $fallback_id );
		if ( ! $fallback_id ) {
			return new WP_Error( 'aips_fallback_missing', __( 'No fallback offer is set.', 'ai-post-scheduler' ) );
		}

		if ( in_array( $fallback_id, array_map( 'absint', $retired_ids ), true ) ) {
			return new WP_Error( 'aips_fallback_self', __( 'The fallback offer is one of the offers being retired.', 'ai-post-scheduler' ) );
		}

		$offer = $this->repo->get_by_id( $fallback_id );
		if ( ! $offer ) {
			return new WP_Error( 'aips_fallback_missing', __( 'The fallback offer does not exist.', 'ai-post-scheduler' ) );
		}

		if ( empty( $offer->enabled ) ) {
			return new WP_Error( 'aips_fallback_inactive', __( 'The fallback offer is disabled.', 'ai-post-scheduler' ) );
		}

		if ( AIPS_Affiliate_Links_Service::is_offer_expired( $offer, $now_ts ) ) {
			return new WP_Error( 'aips_fallback_expired', __( 'The fallback offer has expired.', 'ai-post-scheduler' ) );
		}

		if ( '' === AIPS_Affiliate_Link_Inserter_Service::public_url_for( $offer ) ) {
			return new WP_Error( 'aips_fallback_no_url', __( 'The fallback offer has no destination URL.', 'ai-post-scheduler' ) );
		}

		return true;
	}

	/**
	 * Offer IDs recorded as injected into a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	public function get_injected_ids( $post_id ) {
		$ids = get_post_meta( $post_id, AIPS_Affiliate_Link_Inserter_Service::INJECTED_META_KEY, true );
		if ( ! is_array( $ids ) ) {
			return array();
		}
		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	/**
	 * URLs to rewrite when retiring offers: each retired offer's public (/go/)
	 * and raw URL plus any extra URLs, minus the fallback's own URLs.
	 *
	 * @param object[] $retired_offers Offer rows being retired.
	 * @param object   $fallback       Fallback offer row.
	 * @param string[] $extra          Additional URLs (e.g. a deal post's affiliate_url).
	 * @return string[]
	 */
	public function collect_old_urls( array $retired_offers, $fallback, array $extra = array() ) {
		$old_urls = array();
		foreach ( $retired_offers as $retired ) {
			$old_urls[] = AIPS_Affiliate_Link_Inserter_Service::public_url_for( $retired );
			$old_urls[] = isset( $retired->affiliate_url ) ? (string) $retired->affiliate_url : '';
		}
		$old_urls = array_merge( $old_urls, $extra );

		$keep = array(
			AIPS_Affiliate_Link_Inserter_Service::public_url_for( $fallback ),
			(string) $fallback->affiliate_url,
		);

		return array_values(
			array_unique(
				array_filter(
					$old_urls,
					static function ( $url ) use ( $keep ) {
						return '' !== $url && ! in_array( $url, $keep, true );
					}
				)
			)
		);
	}

	/**
	 * Rewrite exact links to $old_urls in a post's content to the fallback's
	 * public URL, using the shared URL replacer. Unrelated links are kept.
	 *
	 * @param WP_Post  $post     Post.
	 * @param string[] $old_urls URLs to replace.
	 * @param object   $fallback Fallback offer row.
	 * @return bool False when the post could not be updated.
	 */
	public function rewrite_post_links( $post, array $old_urls, $fallback ) {
		$new_url = AIPS_Affiliate_Link_Inserter_Service::public_url_for( $fallback );
		$content = (string) $post->post_content;
		$updated = $content;

		foreach ( $old_urls as $old_url ) {
			$updated = $this->url_replacer->replace_url_in_content( $updated, $old_url, $new_url );
		}

		if ( $updated === $content ) {
			return true;
		}

		$result = wp_update_post(
			array(
				'ID'           => (int) $post->ID,
				'post_content' => wp_slash( $updated ),
			),
			true
		);

		return ! is_wp_error( $result ) && (bool) $result;
	}

	/**
	 * Apply the opt-in `aips_offer_expiry_unpublish` setting to a published post.
	 *
	 * Moves the post to `draft` only when the setting is enabled and the post
	 * is currently published.
	 *
	 * @param WP_Post $post          Post being expired.
	 * @param string  $error_message Error log message if wp_update_post fails.
	 * @return string 'expired', 'archived', or 'failed'.
	 */
	public function maybe_unpublish_post( $post, $error_message ) {
		$unpublish = (bool) AIPS_Config::get_instance()->get_option( AIPS_Deal_Expiration_Service::OPTION_UNPUBLISH );
		if ( ! $unpublish || 'publish' !== $post->post_status ) {
			return 'expired';
		}

		$result = wp_update_post(
			array(
				'ID'          => (int) $post->ID,
				'post_status' => 'draft',
			),
			true
		);

		if ( is_wp_error( $result ) || ! $result ) {
			$this->logger->log( $error_message, 'error' );
			return 'failed';
		}

		return 'archived';
	}
}

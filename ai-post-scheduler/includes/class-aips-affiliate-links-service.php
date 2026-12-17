<?php
/**
 * Affiliate Links Service
 *
 * Resolves which affiliate link mappings apply to a given post based on its
 * tags, and delegates content injection to AIPS_Affiliate_Link_Inserter_Service.
 *
 * @package AI_Post_Scheduler
 * @since 3.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Affiliate_Links_Service {

	/**
	 * @var AIPS_Affiliate_Links_Repository
	 */
	private $repo;

	/**
	 * @var AIPS_Logger
	 */
	private $logger;

	public function __construct( $repo = null, $logger = null ) {
		$this->repo   = $repo   ?: new AIPS_Affiliate_Links_Repository();
		$this->logger = $logger ?: new AIPS_Logger();
	}

	/**
	 * Return enabled affiliate link mappings whose tag matches any tag on the post.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return object[] Array of mapping rows from AIPS_Affiliate_Links_Repository.
	 */
	public function get_applicable_mappings( $post_id ) {
		$terms = get_the_tags( absint( $post_id ) );

		if ( ! $terms || is_wp_error( $terms ) ) {
			return array();
		}

		$tag_names = wp_list_pluck( $terms, 'name' );

		return $this->repo->get_enabled_by_tags( $tag_names );
	}

	/**
	 * Inject affiliate links into a post based on its tags.
	 *
	 * Delegates to AIPS_Affiliate_Link_Inserter_Service. This is the post-save
	 * path triggered by the aips_post_generated hook.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return void
	 */
	public function inject_for_post( $post_id ) {
		// Expired deal posts (issue #2480) receive no new affiliate offers.
		if ( AIPS_Deal_Expiration_Service::is_expired( $post_id ) ) {
			return;
		}

		$mappings = $this->get_applicable_mappings( $post_id );

		if ( empty( $mappings ) ) {
			return;
		}

		$inserter = new AIPS_Affiliate_Link_Inserter_Service();
		$inserter->inject( $post_id, $mappings );
	}

	/**
	 * Inject affiliate links into a content string (generation-time path).
	 *
	 * Called from AIPS_Generator when affiliate_links_enabled is true on the
	 * context. Returns the modified content string.
	 *
	 * @param string   $content  Post content.
	 * @param string[] $tag_names Array of tag name strings derived from the generation context.
	 * @return string Modified content.
	 */
	public function inject_into_content( $content, array $tag_names ) {
		if ( empty( $tag_names ) ) {
			return $content;
		}

		$mappings = $this->repo->get_enabled_by_tags( $tag_names );

		if ( empty( $mappings ) ) {
			return $content;
		}

		$inserter = new AIPS_Affiliate_Link_Inserter_Service();
		return $inserter->inject_into_content( $content, $mappings );
	}

	/**
	 * Resolve applicable affiliate offers for a given generation context.
	 *
	 * Checks pinned author/template overrides first, then multi-factor matching
	 * (topic keywords, categories, tags), and finally global fallback offers.
	 *
	 * @param object|AIPS_Generation_Context $context Generation context.
	 * @param string|null                    $topic   Optional topic string.
	 * @return object[] Applicable mapping rows.
	 */
	public function resolve_offers_for_context( $context, $topic = null ) {
		if ( ! ( $context instanceof AIPS_Generation_Context ) ) {
			return array();
		}

		if ( ! $context->get_affiliate_links_enabled() ) {
			return array();
		}

		$max_links = max( 1, (int) AIPS_Config::get_instance()->get_option( 'aips_affiliate_max_links_per_post', 1 ) );

		// 1. Check for pinned override on Author or Template.
		$pinned_id = absint( $context->get_affiliate_link_override_id() );

		if ( $pinned_id > 0 ) {
			$pinned = $this->repo->get_by_id( $pinned_id );
			if ( $pinned && ! empty( $pinned->enabled ) ) {
				return array( $pinned );
			}
		}

		// 2. Multi-factor matching: Topic / Keywords / Category / Tags.
		$eval_topic = ! empty( $topic ) ? $topic : (string) $context->get_topic();
		$raw_tags   = (string) $context->get_post_tags();
		$tags       = ! empty( $raw_tags ) ? array_filter( array_map( 'trim', explode( ',', $raw_tags ) ) ) : array();
		$category   = $context->get_post_category();

		$matched = $this->repo->find_matching_offers( $eval_topic, $category, $tags );

		if ( ! empty( $matched ) ) {
			return array_slice( $matched, 0, $max_links );
		}

		// 3. Fallback to global fallback offers if configured.
		$fallbacks = $this->repo->get_enabled_fallbacks();
		if ( ! empty( $fallbacks ) ) {
			return array_slice( $fallbacks, 0, $max_links );
		}

		return array();
	}

	/**
	 * Replace one affiliate offer with another across posts (issue #2480).
	 *
	 * Rewrites `_aips_affiliate_injected` on every post that recorded the
	 * source offer and, when `$rewrite_content` is true, dispatches the existing
	 * AIPS_Affiliate_Url_Replace_Process background job once per distinct
	 * source URL (its /go/ cloak and its raw affiliate URL) so links in post
	 * content point at the target offer's public URL. The job replaces exact
	 * URL matches only, so unrelated links and query parameters elsewhere are
	 * preserved. Cloak redirects of both offers are left untouched.
	 *
	 * A deleted (orphaned) source offer has no known URL, so only its meta
	 * references are rewritten.
	 *
	 * @param int  $source_id       Offer to replace.
	 * @param int  $target_id       Replacement offer (must exist and be enabled).
	 * @param bool $rewrite_content Whether to rewrite links in post content.
	 * @param bool $dry_run         When true, only report the affected counts.
	 * @return array|WP_Error {
	 *     @type bool   $dry_run         Whether nothing was changed.
	 *     @type int    $meta_posts      Posts recording the source offer.
	 *     @type int    $updated         Posts whose meta was rewritten.
	 *     @type array  $content_matches Map of source URL => posts containing it.
	 *     @type string $new_url         Target offer public URL.
	 *     @type array  $jobs            Dispatched URL-replace job IDs keyed by source URL.
	 * }
	 */
	public function replace_offer( $source_id, $target_id, $rewrite_content = true, $dry_run = false ) {
		$source_id = absint( $source_id );
		$target_id = absint( $target_id );

		if ( ! $source_id || ! $target_id || $source_id === $target_id ) {
			return new WP_Error( 'aips_invalid_offers', __( 'Valid distinct source and target offer IDs are required.', 'ai-post-scheduler' ) );
		}

		$target = $this->repo->get_by_id( $target_id );
		if ( ! $target ) {
			return new WP_Error( 'aips_target_missing', __( 'Target offer not found.', 'ai-post-scheduler' ) );
		}
		if ( empty( $target->enabled ) ) {
			return new WP_Error( 'aips_target_inactive', __( 'Target offer is disabled.', 'ai-post-scheduler' ) );
		}

		$new_url = AIPS_Affiliate_Link_Inserter_Service::public_url_for( $target );
		$source  = $this->repo->get_by_id( $source_id );

		$old_urls = array();
		if ( $source ) {
			$keep     = array( $new_url, (string) $target->affiliate_url );
			$old_urls = array_values( array_unique( array_filter(
				array( AIPS_Affiliate_Link_Inserter_Service::public_url_for( $source ), (string) $source->affiliate_url ),
				static function ( $url ) use ( $keep ) {
					return '' !== $url && ! in_array( $url, $keep, true );
				}
			) ) );
		}

		$content_matches = array();
		foreach ( $old_urls as $old_url ) {
			$content_matches[ $old_url ] = (int) $this->repo->count_posts_with_url( $old_url );
		}

		$posts  = $this->repo->get_posts_by_offer_id( $source_id );
		$result = array(
			'dry_run'         => (bool) $dry_run,
			'meta_posts'      => count( $posts ),
			'updated'         => 0,
			'content_matches' => $content_matches,
			'new_url'         => $new_url,
			'jobs'            => array(),
		);

		if ( $dry_run ) {
			return $result;
		}

		foreach ( $posts as $p ) {
			$ids = get_post_meta( $p['ID'], AIPS_Affiliate_Link_Inserter_Service::INJECTED_META_KEY, true );
			if ( is_array( $ids ) ) {
				$new_ids = array_values( array_unique( array_map( static function ( $id ) use ( $source_id, $target_id ) {
					return absint( $id ) === $source_id ? $target_id : absint( $id );
				}, $ids ) ) );
				update_post_meta( $p['ID'], AIPS_Affiliate_Link_Inserter_Service::INJECTED_META_KEY, $new_ids );
				$result['updated']++;
			}
		}

		if ( $rewrite_content && '' !== $new_url ) {
			$job_manager = AIPS_Container::get_instance()->get_job_manager();
			// Dispatch even when the LIKE count is 0: the count only sees the raw
			// URL, while the job also matches its entity-encoded (&#038;) forms.
			foreach ( $content_matches as $old_url => $count ) {
				try {
					$result['jobs'][ $old_url ] = $job_manager->dispatch(
						AIPS_Job_Registry::TYPE_AFFILIATE_URL_REPLACE,
						array(
							'old_url' => $old_url,
							'new_url' => $new_url,
						),
						array( 'total' => $count )
					);
				} catch ( Throwable $e ) {
					$this->logger->log( sprintf( 'Offer replacement %d -> %d: could not start the URL replacement job for %s: %s', $source_id, $target_id, $old_url, $e->getMessage() ), 'error' );
				}
			}
		}

		$this->logger->log(
			sprintf(
				'Offer replacement %d -> %d: rewrote offer references on %d post(s); %d content URL replacement job(s) started.',
				$source_id,
				$target_id,
				$result['updated'],
				count( $result['jobs'] )
			),
			'info'
		);

		return $result;
	}

	/**
	 * Format prompt instructions for generation-time affiliate linking.
	 *
	 * @param object[] $offers Applicable affiliate offer rows.
	 * @return string Prompt block text or empty string.
	 */
	public function format_prompt_instructions( array $offers ) {
		if ( empty( $offers ) ) {
			return '';
		}

		$lines = array(
			'Affiliate Linking Requirement:',
			'You MUST naturally reference and hyperlink the following recommendation within the post content at least once where it is organically relevant and helpful to the reader:',
		);

		foreach ( $offers as $offer ) {
			if ( isset( $offer->injection_mode ) && 'fallback_only' === $offer->injection_mode ) {
				continue;
			}
			$label    = ! empty( $offer->label ) ? $offer->label : $offer->tag;
			$url      = $offer->affiliate_url;
			$guidance = ! empty( $offer->prompt_guidance ) ? $offer->prompt_guidance : "Provide a natural endorsement for {$label}.";

			$target_url = ! empty( $offer->cloak_slug ) ? home_url( '/go/' . sanitize_title( $offer->cloak_slug ) ) : esc_url_raw( $url );
			$lines[] = sprintf( '- Recommended Resource: %s', esc_html( $label ) );
			$lines[] = sprintf( '- Target URL: %s', $target_url );
			$lines[] = sprintf( '- Guidance: %s', esc_html( $guidance ) );
			if ( ! empty( $offer->preferred_anchors ) ) {
				$lines[] = sprintf( '- Preferred Anchor Phrases: %s (weave the link into one of these relevant words or phrases)', esc_html( $offer->preferred_anchors ) );
			}
			if ( ! empty( $offer->promo_code ) ) {
				$lines[] = sprintf( '- Promo Code: %s (mention this code naturally when referencing the offer)', esc_html( $offer->promo_code ) );
			}
			$lines[] = sprintf(
				'- Format Requirement: Embed using natural contextual anchor text (e.g. brand name or descriptive action phrase, NEVER generic "click here"). Output as HTML: <a href="%s" rel="nofollow sponsored noopener" target="_blank">{Contextual Anchor}</a> (keep all query parameters exact).',
				$target_url
			);
		}

		return implode( "\n", $lines );
	}
}

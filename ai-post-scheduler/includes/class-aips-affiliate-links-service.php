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

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Affiliate_Links_Service {

	/** Maximum number of hops followed along an offer's fallback chain (issue #2480). */
	const MAX_FALLBACK_DEPTH = 10;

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

		// 1. Check for pinned override on Author or Template. An expired pinned
		// offer is replaced by the first usable offer on its fallback chain; with
		// none, selection continues with matching (issue #2480).
		$pinned_id = absint( $context->get_affiliate_link_override_id() );

		if ( $pinned_id > 0 ) {
			$pinned = $this->repo->get_by_id( $pinned_id );
			if ( $pinned && self::is_offer_expired( $pinned ) ) {
				$pinned = $this->resolve_active_offer_from( $pinned->fallback_offer_id ?? 0, null, array( (int) $pinned->id ) );
			}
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
		if ( self::is_offer_expired( $target ) ) {
			return new WP_Error( 'aips_target_expired', __( 'Target offer has expired.', 'ai-post-scheduler' ) );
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
						array(
							'total'  => $count,
							'origin' => array( 'source' => AIPS_Job_Origin::SOURCE_AFFILIATE_LINKS ),
						)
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

	// -------------------------------------------------------------------------
	// Offer-level expiry and fallback chains (issue #2480)
	// -------------------------------------------------------------------------

	/**
	 * Unix timestamp (UTC) of an offer's `expires_at`, or null when it has none.
	 *
	 * @param object $offer Offer row.
	 * @return int|null
	 */
	public static function get_offer_expiry_timestamp( $offer ) {
		if ( ! is_object( $offer ) || empty( $offer->expires_at ) ) {
			return null;
		}

		$date = AIPS_DateTime::fromMysqlOrNull( (string) $offer->expires_at );
		return $date ? $date->timestamp() : null;
	}

	/**
	 * Whether an offer is expired: its `expires_at` (UTC) is at or before now.
	 * Offers without an expiry never expire.
	 *
	 * @param object   $offer  Offer row.
	 * @param int|null $now_ts Optional Unix timestamp (UTC).
	 * @return bool
	 */
	public static function is_offer_expired( $offer, $now_ts = null ) {
		$expiry = self::get_offer_expiry_timestamp( $offer );
		if ( null === $expiry ) {
			return false;
		}

		$now_ts = null !== $now_ts ? (int) $now_ts : AIPS_DateTime::now()->timestamp();
		return $expiry <= $now_ts;
	}

	/**
	 * Whether an offer can be injected now: enabled, not expired and with a
	 * destination URL.
	 *
	 * @param object|null $offer  Offer row.
	 * @param int|null    $now_ts Optional Unix timestamp (UTC).
	 * @return bool
	 */
	public static function is_offer_usable( $offer, $now_ts = null ) {
		return is_object( $offer )
			&& ! empty( $offer->enabled )
			&& ! self::is_offer_expired( $offer, $now_ts )
			&& '' !== AIPS_Affiliate_Link_Inserter_Service::public_url_for( $offer );
	}

	/**
	 * Convert an admin-entered expiry into the UTC value stored in
	 * `aips_affiliate_links.expires_at`.
	 *
	 * Accepted input, always read in the WordPress site timezone:
	 * - '' (or null): no expiry; returns null so the column is cleared.
	 * - 'Y-m-d': valid through that day, i.e. expires at 23:59:59 site time
	 *   (the same rule as a deal post's `offer_expires_at`).
	 * - 'Y-m-d H:i' or 'Y-m-d H:i:s' (a 'T' separator, as sent by a
	 *   datetime-local input, is also accepted).
	 *
	 * Impossible dates (e.g. 2026-02-30) and any other format are rejected.
	 *
	 * @param mixed $raw Raw request value.
	 * @return string|null|WP_Error UTC 'Y-m-d H:i:s', null to clear, or an error.
	 */
	public static function normalize_expiry_input( $raw ) {
		if ( null === $raw ) {
			return null;
		}

		if ( ! is_scalar( $raw ) ) {
			return new WP_Error( 'aips_invalid_expires_at', __( 'The expiry date is not valid.', 'ai-post-scheduler' ) );
		}

		$value = trim( (string) $raw );
		if ( '' === $value ) {
			return null;
		}

		$tz = wp_timezone();

		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $tz );
			if ( false === $date || $date->format( 'Y-m-d' ) !== $value ) {
				return new WP_Error( 'aips_invalid_expires_at', __( 'The expiry date is not a valid date.', 'ai-post-scheduler' ) );
			}
			$date = $date->setTime( 23, 59, 59 );
		} elseif ( preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(:\d{2})?$/', $value, $m ) ) {
			$normalized = $m[1] . ' ' . $m[2] . ( isset( $m[3] ) && '' !== $m[3] ? $m[3] : ':00' );
			$date       = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $normalized, $tz );
			if ( false === $date || $date->format( 'Y-m-d H:i:s' ) !== $normalized ) {
				return new WP_Error( 'aips_invalid_expires_at', __( 'The expiry date is not a valid date and time.', 'ai-post-scheduler' ) );
			}
		} else {
			return new WP_Error( 'aips_invalid_expires_at', __( 'Use YYYY-MM-DD or YYYY-MM-DD HH:MM for the expiry date.', 'ai-post-scheduler' ) );
		}

		return AIPS_DateTime::fromTimestamp( $date->getTimestamp() )->toMysql();
	}

	/**
	 * Validate a fallback offer for an offer being saved.
	 *
	 * The fallback must exist, be enabled and not be the offer itself, and
	 * following the fallback chain from it must not lead back to the offer
	 * (A -> B -> A) or run longer than MAX_FALLBACK_DEPTH hops. A fallback that
	 * is itself expired is allowed: at run time its own chain is followed.
	 *
	 * @param int $offer_id    Offer being saved (0 for a new offer).
	 * @param int $fallback_id Proposed fallback offer ID (0 = none).
	 * @return true|WP_Error
	 */
	public function validate_fallback_offer( $offer_id, $fallback_id ) {
		$offer_id    = absint( $offer_id );
		$fallback_id = absint( $fallback_id );

		if ( ! $fallback_id ) {
			return true;
		}

		if ( $offer_id && $fallback_id === $offer_id ) {
			return new WP_Error( 'aips_fallback_self', __( 'An offer cannot be its own fallback.', 'ai-post-scheduler' ) );
		}

		$fallback = $this->repo->get_by_id( $fallback_id );
		if ( ! $fallback ) {
			return new WP_Error( 'aips_fallback_missing', __( 'The fallback offer does not exist.', 'ai-post-scheduler' ) );
		}

		if ( empty( $fallback->enabled ) ) {
			return new WP_Error( 'aips_fallback_inactive', __( 'The fallback offer is disabled.', 'ai-post-scheduler' ) );
		}

		$visited = array( $fallback_id => true );
		$current = $fallback;
		$depth   = 1;

		while ( $current ) {
			$next_id = isset( $current->fallback_offer_id ) ? absint( $current->fallback_offer_id ) : 0;
			if ( ! $next_id ) {
				break;
			}

			if ( $offer_id && $next_id === $offer_id ) {
				return new WP_Error( 'aips_fallback_cycle', __( 'This fallback would create a loop: its fallback chain leads back to this offer.', 'ai-post-scheduler' ) );
			}

			if ( isset( $visited[ $next_id ] ) ) {
				// A loop that does not pass through this offer (only possible
				// through direct database edits). Runtime resolution stops on it.
				break;
			}

			$depth++;
			if ( $depth > self::MAX_FALLBACK_DEPTH ) {
				return new WP_Error(
					'aips_fallback_chain_too_long',
					sprintf(
						/* translators: %d: maximum number of fallback offers in a chain. */
						__( 'The fallback chain is longer than %d offers.', 'ai-post-scheduler' ),
						self::MAX_FALLBACK_DEPTH
					)
				);
			}

			$visited[ $next_id ] = true;
			$current             = $this->repo->get_by_id( $next_id );
		}

		return true;
	}

	/**
	 * Follow a fallback chain starting at (and including) $start_id and return
	 * the first usable offer: enabled, not expired, with a URL and not in
	 * $exclude_ids. Disabled or expired offers are passed through to their own
	 * fallback. Stops on a missing offer, a loop, or after MAX_FALLBACK_DEPTH
	 * offers.
	 *
	 * @param int      $start_id    First offer to consider.
	 * @param int|null $now_ts      Optional Unix timestamp (UTC).
	 * @param int[]    $exclude_ids Offer IDs that may not be returned (e.g. the expiring offer).
	 * @return object|null Usable offer row, or null.
	 */
	public function resolve_active_offer_from( $start_id, $now_ts = null, array $exclude_ids = array() ) {
		$exclude = array_flip( array_map( 'absint', $exclude_ids ) );
		$next_id = absint( $start_id );
		$visited = array();
		$depth   = 0;

		while ( $next_id && ! isset( $visited[ $next_id ] ) && $depth < self::MAX_FALLBACK_DEPTH ) {
			$visited[ $next_id ] = true;
			$depth++;

			$offer = $this->repo->get_by_id( $next_id );
			if ( ! $offer ) {
				return null;
			}

			if ( ! isset( $exclude[ (int) $offer->id ] ) && self::is_offer_usable( $offer, $now_ts ) ) {
				return $offer;
			}

			$next_id = isset( $offer->fallback_offer_id ) ? absint( $offer->fallback_offer_id ) : 0;
		}

		return null;
	}

	/**
	 * Add the expiry fields an admin UI needs to an offer row for AJAX
	 * responses. `expires_at` stays the stored UTC value.
	 *
	 * Added keys:
	 * - `expires_at_site`    'Y-m-d H:i' in the site timezone ('' when none),
	 *                        suitable for a date/time input and accepted back.
	 * - `expires_at_display` localized site-time string ('' when none).
	 * - `is_expired`         bool.
	 * - `fallback_offer_id`  int, 0 when none.
	 *
	 * @param object   $offer  Offer row.
	 * @param int|null $now_ts Optional Unix timestamp (UTC).
	 * @return object
	 */
	public static function prepare_offer_for_response( $offer, $now_ts = null ) {
		if ( ! is_object( $offer ) ) {
			return $offer;
		}

		$offer      = clone $offer;
		$expiry_utc = isset( $offer->expires_at ) && '' !== (string) $offer->expires_at
			? AIPS_DateTime::fromMysqlOrNull( (string) $offer->expires_at )
			: null;

		$offer->expires_at         = $expiry_utc ? $expiry_utc->toMysql() : null;
		$offer->expires_at_site    = $expiry_utc ? $expiry_utc->setTimezone( wp_timezone() )->format( 'Y-m-d H:i' ) : '';
		$offer->expires_at_display = $expiry_utc ? $expiry_utc->toDisplay() : '';
		$offer->is_expired         = self::is_offer_expired( $offer, $now_ts );
		$offer->fallback_offer_id  = isset( $offer->fallback_offer_id ) ? absint( $offer->fallback_offer_id ) : 0;

		return $offer;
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

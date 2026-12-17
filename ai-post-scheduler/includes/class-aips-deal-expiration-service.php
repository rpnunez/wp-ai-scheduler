<?php
/**
 * Service for Dynamic Meta-Driven Deal & Coupon Expiration Engine.
 *
 * Data model (as introduced in #2478 and wired in #2480):
 *
 * - A "deal post" is any post (post, page or CPT) carrying an
 *   `offer_expires_at` custom field.
 * - `fallback_offer_id` (optional) on the deal post is the ID of an affiliate
 *   offer (a row of `aips_affiliate_links`) that replaces the offers recorded
 *   in the post's `_aips_affiliate_injected` meta once the deal expires.
 *
 * Expiry parsing ({@see self::parse_expiry()}):
 *
 * - A purely numeric value is a Unix timestamp (UTC by definition).
 * - A date-only `YYYY-MM-DD` value means "valid through that day": it expires
 *   at 23:59:59 in the WordPress site timezone.
 * - An ISO 8601 style date-time (`YYYY-MM-DD HH:MM[:SS]` or with a `T`) is
 *   read in the site timezone unless it carries its own offset (`Z`,
 *   `+02:00`, ...), which then wins.
 * - Anything else (relative phrases, locale formats, impossible dates such as
 *   2026-02-30) is treated as invalid and never expires the post.
 *
 * Policy when a deal expires:
 *
 * - Valid fallback offer: links to the retired offers in the deal post's own
 *   content are rewritten to the fallback offer's public URL (its /go/ cloak
 *   when it has one) and `_aips_affiliate_injected` becomes the fallback.
 * - No (valid) fallback: the post is marked expired and left published with
 *   its content untouched. It is only moved to draft when the
 *   `aips_offer_expiry_unpublish` setting is explicitly enabled.
 *
 * Either way the post is marked with `_aips_offer_expired_at` so the cron run
 * is idempotent, expired deal posts are skipped by post-save/retroactive
 * affiliate injection, and their Product JSON-LD omits the stale Offer.
 * Nothing is ever deleted, and `offer_expires_at` itself is kept.
 *
 * Offer-level expiry (3.10.0):
 *
 * - Offers (rows of `aips_affiliate_links`) carry their own `expires_at`
 *   (UTC) and optional `fallback_offer_id`. Expired offers are excluded from
 *   new injection and selection by the repository.
 * - The same cron run then walks expired offers in bounded batches. Every
 *   post whose `_aips_affiliate_injected` still records an expired offer has
 *   that offer's links swapped to the first usable offer on its fallback
 *   chain ({@see AIPS_Affiliate_Links_Service::resolve_active_offer_from()}).
 *   With no usable fallback the post's content is left untouched and the post
 *   is only marked in `_aips_expired_offers` (moved to draft only when
 *   `aips_offer_expiry_unpublish` is on, as for deal posts).
 * - Progress per expired offer is kept in the `aips_offer_expiry_state`
 *   option, keyed by a signature of its expiry and resolved fallback, so a
 *   finished offer is not rescanned until one of those changes.
 * - Offers are never deleted, and click attribution rows are not touched.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Deal_Expiration_Service {

	/** Recurring cron hook that processes expired deals in bounded batches. */
	const CRON_HOOK = 'aips_process_offer_expirations';

	/** Deal expiry custom field. */
	const META_EXPIRES = 'offer_expires_at';

	/** Fallback affiliate offer ID custom field. */
	const META_FALLBACK = 'fallback_offer_id';

	/** Marker meta: UTC timestamp at which the expiry was processed. */
	const META_EXPIRED_AT = '_aips_offer_expired_at';

	/** Marker meta: action taken (`swapped`, `expired` or `archived`). */
	const META_EXPIRY_ACTION = '_aips_offer_expiry_action';

	/** Marker meta: affiliate offer ID applied as the fallback. */
	const META_FALLBACK_APPLIED = '_aips_offer_fallback_applied';

	/** Opt-in setting: move expired deal posts without a valid fallback to draft. */
	const OPTION_UNPUBLISH = 'aips_offer_expiry_unpublish';

	/** Rolling scan cursor (post ID) persisted between runs. */
	const OPTION_CURSOR = 'aips_offer_expiration_cursor';

	/** AIPS_Lock key guarding concurrent runs. */
	const LOCK_KEY = 'offer_expiration';

	/** Lock lease, in seconds. */
	const LOCK_TTL = 300;

	/** Default number of deals acted on per run. */
	const DEFAULT_BATCH_SIZE = 50;

	/** Maximum candidate pages scanned per run (each page is one batch size). */
	const MAX_SCAN_PAGES = 10;

	/** Per-offer progress of the offer-level expiry pass (offer ID => state). */
	const OPTION_OFFER_STATE = 'aips_offer_expiry_state';

	/** Post marker: map of expired offer ID => array( action, at, fallback ). */
	const META_EXPIRED_OFFERS = '_aips_expired_offers';

	/** Expired offers read per page in the offer-level pass. */
	const OFFER_PAGE_SIZE = 100;

	/**
	 * @var AIPS_Affiliate_Links_Repository
	 */
	private $repo;

	/**
	 * @var AIPS_Logger|object
	 */
	private $logger;

	/**
	 * @var AIPS_Affiliate_Url_Replace_Process
	 */
	private $url_replacer;

	/**
	 * @var AIPS_Affiliate_Links_Service
	 */
	private $links_service;

	/**
	 * @param AIPS_Affiliate_Links_Repository|null    $repo          Offer repository.
	 * @param AIPS_Logger|object|null                 $logger        Logger with a log( $message, $level, $context ) method.
	 * @param AIPS_Affiliate_Url_Replace_Process|null $url_replacer  Content URL replacer.
	 * @param AIPS_Affiliate_Links_Service|null       $links_service Offer service (fallback chains).
	 */
	public function __construct( $repo = null, $logger = null, $url_replacer = null, $links_service = null ) {
		$this->repo          = $repo ?: new AIPS_Affiliate_Links_Repository();
		$this->logger        = $logger ?: new AIPS_Logger();
		$this->url_replacer  = $url_replacer ?: new AIPS_Affiliate_Url_Replace_Process( $this->repo );
		$this->links_service = $links_service ?: new AIPS_Affiliate_Links_Service( $this->repo, $this->logger );
	}

	// -------------------------------------------------------------------------
	// Cron entry point
	// -------------------------------------------------------------------------

	/**
	 * Process due deal expirations in a bounded batch (cron callback).
	 *
	 * Guarded by an AIPS_Lock lease so overlapping cron runs cannot process the
	 * same posts twice. A rolling cursor lets a run that hit its budget resume
	 * where it stopped; when the end of the candidate list is reached the scan
	 * wraps to the start once, so posts skipped earlier (failed updates,
	 * not-yet-due date strings) are revisited.
	 *
	 * After the deal posts, expired offers are processed under the same lock
	 * ({@see self::process_expired_offers()}); the `offer_*` keys report that
	 * pass. Each pass acts on at most one batch of posts per run.
	 *
	 * @param int|null $now Optional Unix timestamp (UTC) for testing.
	 * @return array{status:string,scanned:int,swapped:int,expired:int,archived:int,failed:int,invalid_date:int,not_due:int,offers_scanned:int,offer_swapped:int,offer_expired:int,offer_archived:int,offer_failed:int}
	 */
	public function run_scheduled( $now = null ) {
		$now_ts  = null !== $now ? (int) $now : AIPS_DateTime::now()->timestamp();
		$summary = array(
			'status'         => 'done',
			'scanned'        => 0,
			'swapped'        => 0,
			'expired'        => 0,
			'archived'       => 0,
			'failed'         => 0,
			'invalid_date'   => 0,
			'not_due'        => 0,
			'offers_scanned' => 0,
			'offer_swapped'  => 0,
			'offer_expired'  => 0,
			'offer_archived' => 0,
			'offer_failed'   => 0,
		);

		if ( ! AIPS_Lock::acquire( self::LOCK_KEY, self::LOCK_TTL ) ) {
			$summary['status'] = 'locked';
			$this->logger->log( 'Deal expiration run skipped: another run holds the lock.', 'info' );
			return $summary;
		}

		try {
			$batch_size   = $this->get_batch_size();
			$start_cursor = absint( get_option( self::OPTION_CURSOR, 0 ) );
			$cursor       = $start_cursor;
			$acted        = 0;
			$pages        = 0;
			$reached_end  = false;
			$wrapped      = false;

			while ( $acted < $batch_size && $pages < self::MAX_SCAN_PAGES ) {
				$rows = $this->repo->get_offer_expiry_candidates( $cursor, $batch_size, $now_ts, self::META_EXPIRES, self::META_EXPIRED_AT );
				$pages++;

				foreach ( $rows as $row ) {
					if ( $acted >= $batch_size ) {
						break;
					}

					$cursor = (int) $row['post_id'];
					$summary['scanned']++;

					$expiry = self::parse_expiry( $row['expires_at'] );
					if ( null === $expiry ) {
						$summary['invalid_date']++;
						continue;
					}
					if ( $expiry > $now_ts ) {
						$summary['not_due']++;
						continue;
					}

					$action = $this->process_post_expiration( (int) $row['post_id'], $now_ts );
					if ( isset( $summary[ $action ] ) ) {
						$summary[ $action ]++;
					}
					if ( 'none' !== $action ) {
						$acted++;
					}
				}

				if ( $acted >= $batch_size ) {
					break;
				}

				if ( count( $rows ) < $batch_size ) {
					// End of the candidate list. Wrap once per run so posts
					// before the saved cursor are not starved.
					if ( $start_cursor > 0 && ! $wrapped ) {
						$wrapped = true;
						$cursor  = 0;
						continue;
					}
					$reached_end = true;
					break;
				}
			}

			update_option( self::OPTION_CURSOR, $reached_end ? 0 : $cursor, false );

			$this->process_expired_offers( $now_ts, $batch_size, $summary );
		} finally {
			AIPS_Lock::release( self::LOCK_KEY );
		}

		if ( $summary['offer_swapped'] + $summary['offer_expired'] + $summary['offer_archived'] + $summary['offer_failed'] > 0 ) {
			$this->logger->log(
				sprintf(
					'Offer expiration run: %d expired offer(s) processed; posts swapped to a fallback %d, marked expired %d, archived %d, failed %d.',
					$summary['offers_scanned'],
					$summary['offer_swapped'],
					$summary['offer_expired'],
					$summary['offer_archived'],
					$summary['offer_failed']
				),
				$summary['offer_failed'] > 0 ? 'warning' : 'info',
				$summary
			);
		}

		// Invalid dates alone are not logged, so one bad value cannot log every hour.
		if ( $summary['swapped'] + $summary['expired'] + $summary['archived'] + $summary['failed'] > 0 ) {
			$this->logger->log(
				sprintf(
					'Deal expiration run: scanned %d, swapped %d, expired %d, archived %d, failed %d, invalid dates %d.',
					$summary['scanned'],
					$summary['swapped'],
					$summary['expired'],
					$summary['archived'],
					$summary['failed'],
					$summary['invalid_date']
				),
				$summary['failed'] > 0 ? 'warning' : 'info',
				$summary
			);
		}

		return $summary;
	}

	/**
	 * Number of deals acted on per run, filterable and clamped to 1-500.
	 *
	 * @return int
	 */
	private function get_batch_size() {
		/**
		 * Filter the number of expired deals processed per cron run.
		 *
		 * @param int $batch_size Default 50.
		 */
		$size = (int) apply_filters( 'aips_offer_expiration_batch_size', self::DEFAULT_BATCH_SIZE );
		return max( 1, min( 500, $size ) );
	}

	// -------------------------------------------------------------------------
	// Single post
	// -------------------------------------------------------------------------

	/**
	 * Process a single deal/coupon post whose `offer_expires_at` has passed.
	 *
	 * Idempotent: a post already marked expired returns 'none'.
	 *
	 * @param int      $post_id Post ID.
	 * @param int|null $now     Optional Unix timestamp (UTC) for testing.
	 * @return string Action taken: 'none' | 'swapped' | 'expired' | 'archived' | 'failed'.
	 */
	public function process_post_expiration( $post_id, $now = null ) {
		$post_id = absint( $post_id );
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post ) {
			return 'none';
		}

		if ( '' !== (string) get_post_meta( $post_id, self::META_EXPIRED_AT, true ) ) {
			return 'none';
		}

		$expiry_ts = self::parse_expiry( get_post_meta( $post_id, self::META_EXPIRES, true ) );
		$now_ts    = null !== $now ? (int) $now : AIPS_DateTime::now()->timestamp();

		if ( null === $expiry_ts || $expiry_ts > $now_ts ) {
			return 'none';
		}

		$retired_ids = $this->get_injected_ids( $post_id );
		$fallback_id = absint( get_post_meta( $post_id, self::META_FALLBACK, true ) );

		// A fallback offer that has itself expired is replaced by the first
		// usable offer on its own fallback chain (offer-level expiry, 3.10.0).
		if ( $fallback_id > 0 ) {
			$fallback_offer = $this->repo->get_by_id( $fallback_id );
			if ( $fallback_offer && AIPS_Affiliate_Links_Service::is_offer_expired( $fallback_offer, $now_ts ) ) {
				$resolved    = $this->links_service->resolve_active_offer_from( $fallback_offer->fallback_offer_id ?? 0, $now_ts, $retired_ids );
				$fallback_id = $resolved ? (int) $resolved->id : $fallback_id;
			}
		}

		if ( $fallback_id > 0 ) {
			$validation = $this->validate_fallback( $fallback_id, $retired_ids, $now_ts );
			if ( true === $validation ) {
				return $this->apply_fallback( $post, $this->repo->get_by_id( $fallback_id ), $retired_ids, $now_ts );
			}

			$this->logger->log(
				sprintf(
					'Deal post %d expired with an unusable fallback offer %d (%s); applying the no-fallback policy.',
					$post_id,
					$fallback_id,
					$validation->get_error_code()
				),
				'warning'
			);
		}

		return $this->apply_no_fallback_policy( $post, $now_ts );
	}

	/**
	 * Validate a fallback affiliate offer for a deal post.
	 *
	 * The fallback must exist, be enabled, have a destination URL and must not
	 * be one of the offers being retired (self-replacement). Because the deal
	 * post is marked processed after one swap and offers carry no expiry of
	 * their own, a fallback can never trigger another expiry pass, so
	 * replacement chains and cycles cannot form.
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
	 * Swap a deal post's retired offers for a validated fallback offer.
	 *
	 * Only the deal post's own content is rewritten, and only links whose URL
	 * is exactly a retired offer's public (/go/) or raw URL, or the post's
	 * `affiliate_url` custom field. Unrelated links and the retired offers'
	 * cloaks (still used by other posts) are left alone.
	 *
	 * @param WP_Post $post        Deal post.
	 * @param object  $fallback    Fallback offer row.
	 * @param int[]   $retired_ids Offer IDs being retired.
	 * @param int     $now_ts      Current timestamp.
	 * @return string 'swapped' or 'failed'.
	 */
	private function apply_fallback( $post, $fallback, array $retired_ids, $now_ts ) {
		$post_id     = (int) $post->ID;
		$fallback_id = (int) $fallback->id;

		$retired_offers = array();
		foreach ( $retired_ids as $retired_id ) {
			$retired = $this->repo->get_by_id( $retired_id );
			if ( $retired ) {
				$retired_offers[] = $retired;
			}
		}
		$old_urls = $this->collect_old_urls( $retired_offers, $fallback, array( (string) get_post_meta( $post_id, 'affiliate_url', true ) ) );

		if ( ! $this->rewrite_post_links( $post, $old_urls, $fallback ) ) {
			$this->logger->log(
				sprintf( 'Deal post %d expired but its content could not be updated with fallback offer %d; it will be retried.', $post_id, $fallback_id ),
				'error'
			);
			return 'failed';
		}

		update_post_meta( $post_id, AIPS_Affiliate_Link_Inserter_Service::INJECTED_META_KEY, array( $fallback_id ) );
		$this->mark_processed( $post_id, 'swapped', $now_ts, $fallback_id );

		$this->logger->log(
			sprintf(
				'Deal post %d expired: replaced offer(s) %s with fallback offer %d (%d link URL(s) checked).',
				$post_id,
				empty( $retired_ids ) ? 'none' : implode( ', ', $retired_ids ),
				$fallback_id,
				count( $old_urls )
			),
			'info'
		);

		/**
		 * Fires after a deal post's expiry has been processed.
		 *
		 * @param int    $post_id     Deal post ID.
		 * @param string $action      'swapped', 'expired' or 'archived'.
		 * @param int    $fallback_id Applied fallback offer ID (0 when none).
		 */
		do_action( 'aips_offer_expired', $post_id, 'swapped', $fallback_id );

		return 'swapped';
	}

	/**
	 * Expire a deal post that has no valid fallback.
	 *
	 * Default: mark it expired and leave it published and unchanged. Only when
	 * the `aips_offer_expiry_unpublish` setting is enabled is a published post
	 * moved to draft.
	 *
	 * @param WP_Post $post   Deal post.
	 * @param int     $now_ts Current timestamp.
	 * @return string 'expired', 'archived' or 'failed'.
	 */
	private function apply_no_fallback_policy( $post, $now_ts ) {
		$post_id   = (int) $post->ID;
		$unpublish = (bool) AIPS_Config::get_instance()->get_option( self::OPTION_UNPUBLISH );
		$action    = 'expired';

		if ( $unpublish && 'publish' === $post->post_status ) {
			$result = wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'draft',
				),
				true
			);

			if ( is_wp_error( $result ) || ! $result ) {
				$this->logger->log( sprintf( 'Deal post %d expired but could not be moved to draft; it will be retried.', $post_id ), 'error' );
				return 'failed';
			}

			$action = 'archived';
		}

		$this->mark_processed( $post_id, $action, $now_ts, 0 );

		$this->logger->log(
			'archived' === $action
				? sprintf( 'Deal post %d expired without a valid fallback offer and was moved to draft (unpublish setting enabled).', $post_id )
				: sprintf( 'Deal post %d expired without a valid fallback offer; marked expired and left published.', $post_id ),
			'info'
		);

		/** This action is documented in apply_fallback(). */
		do_action( 'aips_offer_expired', $post_id, $action, 0 );

		return $action;
	}

	/**
	 * Record that a deal post's expiry has been processed.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $action      Action taken.
	 * @param int    $now_ts      Timestamp.
	 * @param int    $fallback_id Applied fallback offer ID.
	 * @return void
	 */
	private function mark_processed( $post_id, $action, $now_ts, $fallback_id ) {
		update_post_meta( $post_id, self::META_EXPIRED_AT, (int) $now_ts );
		update_post_meta( $post_id, self::META_EXPIRY_ACTION, (string) $action );
		if ( $fallback_id > 0 ) {
			update_post_meta( $post_id, self::META_FALLBACK_APPLIED, (int) $fallback_id );
		}
	}

	/**
	 * Offer IDs recorded as injected into a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	private function get_injected_ids( $post_id ) {
		$ids = get_post_meta( $post_id, AIPS_Affiliate_Link_Inserter_Service::INJECTED_META_KEY, true );
		if ( ! is_array( $ids ) ) {
			return array();
		}
		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	// -------------------------------------------------------------------------
	// Offer-level expiry (3.10.0)
	// -------------------------------------------------------------------------

	/**
	 * Process posts that still reference expired offers, in a bounded batch.
	 *
	 * Called by run_scheduled() while it holds the lock. For every offer whose
	 * `expires_at` has passed, posts recording it in `_aips_affiliate_injected`
	 * are walked by post ID. Per-offer progress (cursor and a `done` flag) is
	 * stored in OPTION_OFFER_STATE under a signature of the offer's expiry and
	 * resolved fallback, so a finished offer is skipped on later runs until
	 * either changes (e.g. its expiry is moved, or a usable fallback appears).
	 *
	 * @param int   $now_ts   Current Unix timestamp (UTC).
	 * @param int   $budget   Maximum posts acted on in this run.
	 * @param array $summary  Run summary, updated in place (offer_* keys).
	 * @return void
	 */
	public function process_expired_offers( $now_ts, $budget, array &$summary ) {
		$now_ts     = (int) $now_ts;
		$budget     = max( 1, (int) $budget );
		$state      = get_option( self::OPTION_OFFER_STATE, array() );
		$state      = is_array( $state ) ? $state : array();
		$seen       = array();
		$acted      = 0;
		$post_pages = 0;
		$after_id   = 0;
		$full_pass  = true;

		foreach ( array( 'offers_scanned', 'offer_swapped', 'offer_expired', 'offer_archived', 'offer_failed' ) as $key ) {
			$summary[ $key ] = isset( $summary[ $key ] ) ? (int) $summary[ $key ] : 0;
		}

		do {
			$offers = $this->repo->get_expired_offers( $after_id, self::OFFER_PAGE_SIZE, $now_ts );

			foreach ( $offers as $offer ) {
				$offer_id          = (int) $offer->id;
				$after_id          = $offer_id;
				$seen[ $offer_id ] = true;

				$fallback  = $this->links_service->resolve_active_offer_from( $offer->fallback_offer_id ?? 0, $now_ts, array( $offer_id ) );
				$signature = md5( (string) $offer->expires_at . '|' . ( $fallback ? (int) $fallback->id : 0 ) );
				$entry     = isset( $state[ $offer_id ] ) && is_array( $state[ $offer_id ] ) ? $state[ $offer_id ] : array();

				if ( ! isset( $entry['sig'] ) || $entry['sig'] !== $signature ) {
					$entry = array(
						'sig'    => $signature,
						'cursor' => 0,
						'done'   => false,
						'retry'  => false,
					);
				}

				if ( ! empty( $entry['done'] ) ) {
					$state[ $offer_id ] = $entry;
					continue;
				}

				$summary['offers_scanned']++;

				while ( $acted < $budget && $post_pages < self::MAX_SCAN_PAGES ) {
					$post_ids = $this->repo->get_post_ids_by_offer_after( $offer_id, (int) $entry['cursor'], $budget );
					$post_pages++;

					foreach ( $post_ids as $post_id ) {
						if ( $acted >= $budget ) {
							break;
						}

						$entry['cursor'] = (int) $post_id;
						$action          = $this->process_post_offer_expiration( (int) $post_id, $offer, $fallback, $now_ts );
						if ( isset( $summary[ 'offer_' . $action ] ) ) {
							$summary[ 'offer_' . $action ]++;
						}
						if ( 'failed' === $action ) {
							$entry['retry'] = true;
						}
						if ( 'none' !== $action ) {
							$acted++;
						}
					}

					if ( count( $post_ids ) < $budget && $acted < $budget ) {
						// Every post recording this offer has been visited. A
						// failure during the pass keeps the offer open, so the
						// next run starts over and retries the failed posts.
						$entry['done']   = empty( $entry['retry'] );
						$entry['retry']  = false;
						$entry['cursor'] = 0;
						break;
					}

					if ( $acted >= $budget ) {
						break;
					}
				}

				$state[ $offer_id ] = $entry;

				if ( $acted >= $budget || $post_pages >= self::MAX_SCAN_PAGES ) {
					$full_pass = false;
					break 2;
				}
			}
		} while ( count( $offers ) >= self::OFFER_PAGE_SIZE );

		// After a complete pass, forget offers that are no longer expired or no
		// longer exist, so the option cannot grow without bound.
		if ( $full_pass ) {
			$state = array_intersect_key( $state, $seen );
		}

		update_option( self::OPTION_OFFER_STATE, $state, false );
	}

	/**
	 * Handle one post that records an expired offer.
	 *
	 * Idempotent: returns 'none' when the post no longer records the offer
	 * (already swapped) or, without a fallback, when it was already marked.
	 *
	 * @param int         $post_id  Post ID.
	 * @param object      $offer    Expired offer row.
	 * @param object|null $fallback Usable fallback offer, or null.
	 * @param int         $now_ts   Current Unix timestamp (UTC).
	 * @return string 'none' | 'swapped' | 'expired' | 'archived' | 'failed'.
	 */
	public function process_post_offer_expiration( $post_id, $offer, $fallback, $now_ts ) {
		$post_id  = absint( $post_id );
		$post     = $post_id ? get_post( $post_id ) : null;
		$offer_id = (int) $offer->id;

		if ( ! $post || ! in_array( $offer_id, $this->get_injected_ids( $post_id ), true ) ) {
			return 'none';
		}

		$markers = get_post_meta( $post_id, self::META_EXPIRED_OFFERS, true );
		$markers = is_array( $markers ) ? $markers : array();

		if ( $fallback ) {
			$fallback_id = (int) $fallback->id;
			$old_urls    = $this->collect_old_urls( array( $offer ), $fallback );

			if ( ! $this->rewrite_post_links( $post, $old_urls, $fallback ) ) {
				$this->logger->log(
					sprintf( 'Post %d: expired offer %d could not be swapped to fallback offer %d; it will be retried.', $post_id, $offer_id, $fallback_id ),
					'error'
				);
				return 'failed';
			}

			$injected = array_map(
				static function ( $id ) use ( $offer_id, $fallback_id ) {
					return $id === $offer_id ? $fallback_id : $id;
				},
				$this->get_injected_ids( $post_id )
			);
			update_post_meta( $post_id, AIPS_Affiliate_Link_Inserter_Service::INJECTED_META_KEY, array_values( array_unique( $injected ) ) );

			$markers[ $offer_id ] = array(
				'action'   => 'swapped',
				'at'       => (int) $now_ts,
				'fallback' => $fallback_id,
			);
			update_post_meta( $post_id, self::META_EXPIRED_OFFERS, $markers );

			$this->logger->log(
				sprintf( 'Post %d: expired offer %d swapped to fallback offer %d (%d link URL(s) checked).', $post_id, $offer_id, $fallback_id, count( $old_urls ) ),
				'info'
			);

			/**
			 * Fires after a post's links to an expired affiliate offer were
			 * handled by the offer expiration run.
			 *
			 * @param int    $post_id     Post ID.
			 * @param int    $offer_id    Expired offer ID.
			 * @param string $action      'swapped', 'expired' or 'archived'.
			 * @param int    $fallback_id Applied fallback offer ID (0 when none).
			 */
			do_action( 'aips_affiliate_offer_expired_in_post', $post_id, $offer_id, 'swapped', $fallback_id );

			return 'swapped';
		}

		if ( isset( $markers[ $offer_id ] ) && empty( $markers[ $offer_id ]['fallback'] ) ) {
			return 'none';
		}

		$action    = 'expired';
		$unpublish = (bool) AIPS_Config::get_instance()->get_option( self::OPTION_UNPUBLISH );

		if ( $unpublish && 'publish' === $post->post_status ) {
			$result = wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'draft',
				),
				true
			);

			if ( is_wp_error( $result ) || ! $result ) {
				$this->logger->log( sprintf( 'Post %d: offer %d expired without a usable fallback and the post could not be moved to draft; it will be retried.', $post_id, $offer_id ), 'error' );
				return 'failed';
			}

			$action = 'archived';
		}

		$markers[ $offer_id ] = array(
			'action'   => $action,
			'at'       => (int) $now_ts,
			'fallback' => 0,
		);
		update_post_meta( $post_id, self::META_EXPIRED_OFFERS, $markers );

		$this->logger->log(
			'archived' === $action
				? sprintf( 'Post %d: offer %d expired without a usable fallback; post moved to draft (unpublish setting enabled).', $post_id, $offer_id )
				: sprintf( 'Post %d: offer %d expired without a usable fallback; content left unchanged.', $post_id, $offer_id ),
			'info'
		);

		/** This action is documented in process_post_offer_expiration(). */
		do_action( 'aips_affiliate_offer_expired_in_post', $post_id, $offer_id, $action, 0 );

		return $action;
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
	private function collect_old_urls( array $retired_offers, $fallback, array $extra = array() ) {
		$old_urls = array();
		foreach ( $retired_offers as $retired ) {
			$old_urls[] = AIPS_Affiliate_Link_Inserter_Service::public_url_for( $retired );
			$old_urls[] = isset( $retired->affiliate_url ) ? (string) $retired->affiliate_url : '';
		}
		$old_urls = array_merge( $old_urls, $extra );

		$keep = array( AIPS_Affiliate_Link_Inserter_Service::public_url_for( $fallback ), (string) $fallback->affiliate_url );

		return array_values( array_unique( array_filter( $old_urls, static function ( $url ) use ( $keep ) {
			return '' !== $url && ! in_array( $url, $keep, true );
		} ) ) );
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
	private function rewrite_post_links( $post, array $old_urls, $fallback ) {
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

	// -------------------------------------------------------------------------
	// Shared helpers
	// -------------------------------------------------------------------------

	/**
	 * Whether a deal post is expired: already processed by the expiration run,
	 * or carrying an `offer_expires_at` that has passed.
	 *
	 * Posts without an expiry are never expired.
	 *
	 * @param int      $post_id Post ID.
	 * @param int|null $now     Optional Unix timestamp (UTC).
	 * @return bool
	 */
	public static function is_expired( $post_id, $now = null ) {
		$post_id = absint( $post_id );
		if ( ! $post_id ) {
			return false;
		}

		if ( '' !== (string) get_post_meta( $post_id, self::META_EXPIRED_AT, true ) ) {
			return true;
		}

		$expiry = self::parse_expiry( get_post_meta( $post_id, self::META_EXPIRES, true ) );
		if ( null === $expiry ) {
			return false;
		}

		$now_ts = null !== $now ? (int) $now : AIPS_DateTime::now()->timestamp();
		return $expiry <= $now_ts;
	}

	/**
	 * Parse an `offer_expires_at` value into a Unix timestamp (UTC).
	 *
	 * See the class docblock for the accepted formats and timezone rules.
	 *
	 * @param mixed $raw Raw meta value.
	 * @return int|null Timestamp, or null when empty or invalid.
	 */
	public static function parse_expiry( $raw ) {
		if ( is_int( $raw ) ) {
			return $raw > 0 ? $raw : null;
		}

		if ( ! is_string( $raw ) ) {
			return null;
		}

		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}

		if ( preg_match( '/^\d+$/', $raw ) ) {
			$ts = (int) $raw;
			return $ts > 0 ? $ts : null;
		}

		$tz = wp_timezone();

		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
			$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $raw, $tz );
			if ( false === $date || $date->format( 'Y-m-d' ) !== $raw ) {
				return null;
			}
			return $date->setTime( 23, 59, 59 )->getTimestamp();
		}

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/i', $raw ) ) {
			return null;
		}

		try {
			$date = new DateTimeImmutable( $raw, $tz );
		} catch ( Exception $e ) {
			return null;
		}

		$errors = DateTimeImmutable::getLastErrors();
		if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
			return null;
		}

		return $date->getTimestamp();
	}
}

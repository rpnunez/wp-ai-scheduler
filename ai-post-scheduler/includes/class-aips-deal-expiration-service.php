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
 * Either way the post is marked with `_aips_offer_expired_at` so the run
 * is idempotent, expired deal posts are skipped by post-save/retroactive
 * affiliate injection, and their Product JSON-LD omits the stale Offer.
 * Nothing is ever deleted, and `offer_expires_at` itself is kept.
 *
 * Offer-level expiry (3.10.0):
 *
 * - Offers (rows of `aips_affiliate_links`) carry their own `expires_at`
 *   (UTC) and optional `fallback_offer_id`. Expired offers are excluded from
 *   new injection and selection by the repository.
 * - The same run then walks expired offers in bounded batches. Every
 *   post whose `_aips_affiliate_injected` still records an expired offer has
 *   that offer's links swapped to the first usable offer on its fallback
 *   chain ({@see AIPS_Affiliate_Links_Service::resolve_active_offer_from()}).
 *   With no usable fallback the post's content is left untouched and the post
 *   is only marked in `_aips_expired_offers` (moved to draft only when
 *   `aips_offer_expiry_unpublish` is on, as for deal posts).
 * - A finished sweep is recorded on the offer row (`expiry_swept_sig`, a
 *   signature of its expiry and resolved fallback), so a finished offer is
 *   not rescanned until one of those changes.
 * - Offers are never deleted, and click attribution rows are not touched.
 *
 * Runs (3.10.0): the work is an `offer_expiration` background job
 * ({@see self::handle_job_slice()}), listed on the Background Processes page
 * and in the admin bar, where it can be started, paused, resumed and
 * stopped. The hourly `aips_process_offer_expirations` cron only starts a
 * job when none is open and there is work ({@see self::run_scheduled()}).
 * Progress lives in the job payload; no options or locks are used.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Deal_Expiration_Service {

	/** Recurring cron hook that starts an offer_expiration job when there is work. */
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

	/** Background process key and offer_expiration job type. */
	const KEY = 'offer_expiration';

	/** Default number of rows read per job slice. */
	const DEFAULT_BATCH_SIZE = 50;

	/** Job phase: deal posts whose `offer_expires_at` has passed. */
	const PHASE_DEALS = 'deals';

	/** Job phase: posts that record an expired offer. */
	const PHASE_OFFERS = 'offers';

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
	 * @var AIPS_Job_Manager|null
	 */
	private $job_manager;

	/**
	 * @var AIPS_Job_Repository|null
	 */
	private $job_repo;

	/**
	 * @param AIPS_Affiliate_Links_Repository|null    $repo          Offer repository.
	 * @param AIPS_Logger|object|null                 $logger        Logger with a log( $message, $level, $context ) method.
	 * @param AIPS_Affiliate_Url_Replace_Process|null $url_replacer  Content URL replacer.
	 * @param AIPS_Affiliate_Links_Service|null       $links_service Offer service (fallback chains).
	 * @param AIPS_Job_Manager|null                   $job_manager   Job manager (defaults to the container's).
	 * @param AIPS_Job_Repository|null                $job_repo      Job repository (defaults to the container's).
	 */
	public function __construct( $repo = null, $logger = null, $url_replacer = null, $links_service = null, $job_manager = null, $job_repo = null ) {
		$this->repo          = $repo ?: new AIPS_Affiliate_Links_Repository();
		$this->logger        = $logger ?: new AIPS_Logger();
		$this->url_replacer  = $url_replacer ?: new AIPS_Affiliate_Url_Replace_Process( $this->repo );
		$this->links_service = $links_service ?: new AIPS_Affiliate_Links_Service( $this->repo, $this->logger );
		$this->job_manager   = $job_manager;
		$this->job_repo      = $job_repo;
	}

	// -------------------------------------------------------------------------
	// Background job (offer_expiration)
	// -------------------------------------------------------------------------

	/**
	 * Process key shown on the Background Processes page.
	 *
	 * @return string
	 */
	public function get_key(): string {
		return self::KEY;
	}

	/**
	 * @return string
	 */
	public function get_label(): string {
		return __( 'Offer Expiration', 'ai-post-scheduler' );
	}

	/**
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Swaps links in posts whose deal or affiliate offer has expired to the fallback offer, or marks the post expired. Starts every hour when there is work. No AI calls.', 'ai-post-scheduler' );
	}

	/**
	 * @return bool
	 */
	public function uses_ai(): bool {
		return false;
	}

	/**
	 * Posts a run would act on now: due deal posts plus posts that still
	 * record an expired offer whose sweep is not finished.
	 *
	 * The offer part counts the rows the run reads, which can include a few
	 * posts that only look like they record the offer; it sizes the progress
	 * bar, nothing else.
	 *
	 * @param int|null $now Optional Unix timestamp (UTC).
	 * @return int
	 */
	public function count_remaining( $now = null ): int {
		$now_ts = $this->resolve_now( $now );
		return $this->count_due_deals( $now_ts ) + $this->count_unswept_offer_posts( $now_ts );
	}

	/**
	 * Payload for a new offer_expiration job. The run judges every post
	 * against the time it was started.
	 *
	 * @param int|null $now Optional Unix timestamp (UTC).
	 * @return array
	 */
	public function build_payload( $now = null ): array {
		return array( 'now' => $this->resolve_now( $now ) );
	}

	/**
	 * Hourly cron callback: start an offer_expiration job when there is work.
	 *
	 * Single flight: nothing is started while a job of this type is pending,
	 * running or paused, so a paused run stays paused until it is resumed or
	 * stopped from the Background Processes page.
	 *
	 * @param int|null $now Optional Unix timestamp (UTC) for testing.
	 * @return array{status:string,job_id:string,total:int} `status` is
	 *         `dispatched`, `already_open` or `nothing_to_do`.
	 */
	public function run_scheduled( $now = null ) {
		$now_ts = $this->resolve_now( $now );
		$result = AIPS_Job_Type_Lock::run(
			AIPS_Job_Registry::TYPE_OFFER_EXPIRATION,
			function () use ( $now_ts ) {
				return $this->start_if_needed( $now_ts );
			}
		);

		// Another request is starting or resuming a run right now.
		return is_wp_error( $result ) ? array( 'status' => 'already_open', 'job_id' => '', 'total' => 0 ) : $result;
	}

	/**
	 * Start a run when none is open and something has expired.
	 *
	 * @param int $now_ts Unix timestamp (UTC).
	 * @return array{status:string,job_id:string,total:int} See run_scheduled().
	 */
	private function start_if_needed( int $now_ts ): array {
		$result = array(
			'status' => 'already_open',
			'job_id' => '',
			'total'  => 0,
		);

		if ( ! empty( $this->get_job_repository()->get_open_jobs( AIPS_Job_Registry::TYPE_OFFER_EXPIRATION ) ) ) {
			return $result;
		}

		$total = $this->count_remaining( $now_ts );
		if ( $total <= 0 ) {
			$result['status'] = 'nothing_to_do';
			return $result;
		}

		$result['total'] = $total;
		try {
			$result['job_id'] = $this->get_job_manager()->dispatch(
				AIPS_Job_Registry::TYPE_OFFER_EXPIRATION,
				$this->build_payload( $now_ts ),
				array(
					'total'  => $total,
					'origin' => array(
						'source' => AIPS_Job_Origin::SOURCE_OFFER_CHECK,
						'method' => AIPS_Generation_Trigger::METHOD_AUTOMATIC,
					),
				)
			);
			$result['status'] = 'dispatched';
		} catch ( RuntimeException $e ) {
			// The next hourly check tries again.
			$result['status'] = 'failed';
		}

		return $result;
	}

	/**
	 * Run one slice of an offer_expiration job.
	 *
	 * The run has two phases. `deals` walks published posts whose
	 * `offer_expires_at` has passed ({@see self::process_post_expiration()}).
	 * `offers` then walks every expired offer whose sweep is not finished and
	 * handles each post that still records it
	 * ({@see self::process_post_offer_expiration()}). An offer's sweep is
	 * finished when all of its posts were visited without a failure; the
	 * offer row then stores a signature of its expiry and resolved fallback
	 * in `expiry_swept_sig`, so later runs skip it until one of those changes.
	 *
	 * Progress (phase, post cursor, current offer and the run summary) lives
	 * in the job payload, so a slice that yields, a pause, a resume or a retry
	 * carries on where the last slice stopped. Each slice reads at most one
	 * batch of rows (`aips_offer_expiration_batch_size`).
	 *
	 * @param AIPS_Job_Context $context Job context.
	 * @return AIPS_Job_Slice_Result
	 */
	public function handle_job_slice( AIPS_Job_Context $context ): AIPS_Job_Slice_Result {
		$payload   = $context->get_payload();
		$state     = $this->normalize_state( $payload );
		$now_ts    = $state['now'];
		$budget    = $this->get_batch_size( $context->get_batch_size() );
		$processed = 0;
		$failed    = 0;
		$complete  = false;

		while ( $budget > 0 ) {
			if ( self::PHASE_DEALS === $state['phase'] ) {
				$limit   = $budget;
				$rows    = $this->repo->get_offer_expiry_candidates( $state['cursor'], $limit, $now_ts, self::META_EXPIRES, self::META_EXPIRED_AT );
				// An empty page ends the phase, so it costs nothing.
				$budget -= count( $rows );

				foreach ( $rows as $row ) {
					$state['cursor'] = (int) $row['post_id'];
					$state['summary']['scanned']++;

					$expiry = self::parse_expiry( $row['expires_at'] );
					if ( null === $expiry ) {
						$state['summary']['invalid_date']++;
						continue;
					}
					if ( $expiry > $now_ts ) {
						$state['summary']['not_due']++;
						continue;
					}

					$action = $this->process_post_expiration( (int) $row['post_id'], $now_ts );
					if ( isset( $state['summary'][ $action ] ) ) {
						$state['summary'][ $action ]++;
					}
					if ( 'failed' === $action ) {
						$failed++;
					} else {
						$processed++;
					}
				}

				if ( count( $rows ) < $limit ) {
					$state['phase']  = self::PHASE_OFFERS;
					$state['cursor'] = 0;
				}
			} else {
				$offer = null;

				if ( $state['offer_id'] ) {
					$offer = $this->repo->get_by_id( $state['offer_id'] );
					if ( ! $offer || ! AIPS_Affiliate_Links_Service::is_offer_expired( $offer, $now_ts ) ) {
						// Deleted, or its expiry was moved: nothing left to sweep.
						$this->finish_offer( $state, false );
						$offer = null;
					}
				}

				if ( ! $offer ) {
					$offer = $this->next_unswept_offer( $state, $now_ts );
					if ( ! $offer ) {
						$complete = true;
						break;
					}
					$state['offer_id']  = (int) $offer->id;
					$state['cursor']    = 0;
					$state['retry']     = false;
					$state['offer_sig'] = '';
					$state['summary']['offers_scanned']++;
				}

				$fallback  = $this->resolve_offer_fallback( $offer, $now_ts );
				$signature = $this->offer_sweep_signature( $offer, $fallback );
				if ( '' !== $state['offer_sig'] && $state['offer_sig'] !== $signature ) {
					// The expiry or fallback changed mid-sweep: walk this
					// offer's posts again so earlier ones get the new outcome.
					$state['cursor'] = 0;
					$state['retry']  = false;
				}
				$state['offer_sig'] = $signature;

				$limit   = $budget;
				$page    = $this->repo->get_post_page_by_offer_after( $state['offer_id'], $state['cursor'], $limit );
				// An offer with no posts still costs one row, so a long list of
				// such offers is spread over several slices.
				$budget -= max( 1, $page['rows'] );
				$errors  = 0;

				foreach ( $page['ids'] as $post_id ) {
					$action = $this->process_post_offer_expiration( (int) $post_id, $offer, $fallback, $now_ts );
					if ( isset( $state['summary'][ 'offer_' . $action ] ) ) {
						$state['summary'][ 'offer_' . $action ]++;
					}
					if ( 'failed' === $action ) {
						$state['retry'] = true;
						$errors++;
					}
				}

				$failed         += $errors;
				$processed      += max( 0, $page['rows'] - $errors );
				$state['cursor'] = (int) $page['last_id'];

				if ( $page['rows'] < $limit ) {
					// Every post recording this offer was visited. A failure
					// leaves the sweep unfinished, so the next run retries it.
					$this->finish_offer( $state, ! $state['retry'], $signature );
				}
			}

			if ( $context->should_yield() ) {
				break;
			}
		}

		$this->get_job_repository()->update( $context->get_job_id(), array( 'payload' => array_merge( $payload, $state ) ) );

		if ( $complete ) {
			$this->log_run_summary( $state['summary'] );
			return new AIPS_Job_Slice_Result( $processed, $failed, 0, true, $state['summary'] );
		}

		return new AIPS_Job_Slice_Result( $processed, $failed, (int) $state['cursor'], false );
	}

	/**
	 * Rows read per slice, filterable and clamped to 1-500.
	 *
	 * @param int $default Registered batch size for the job type.
	 * @return int
	 */
	private function get_batch_size( $default = self::DEFAULT_BATCH_SIZE ) {
		/**
		 * Filter the number of rows the offer_expiration job reads per slice.
		 *
		 * @param int $batch_size Default 50.
		 */
		$size = (int) apply_filters( 'aips_offer_expiration_batch_size', (int) $default );
		return max( 1, min( 500, $size ) );
	}

	/**
	 * Fill in the run state kept in the job payload.
	 *
	 * @param array $payload Job payload.
	 * @return array
	 */
	private function normalize_state( array $payload ) {
		$summary = isset( $payload['summary'] ) && is_array( $payload['summary'] ) ? $payload['summary'] : array();
		$keys    = array( 'scanned', 'swapped', 'expired', 'archived', 'failed', 'invalid_date', 'not_due', 'offers_scanned', 'offer_swapped', 'offer_expired', 'offer_archived', 'offer_failed' );
		foreach ( $keys as $key ) {
			$summary[ $key ] = isset( $summary[ $key ] ) ? (int) $summary[ $key ] : 0;
		}

		return array(
			'now'         => ! empty( $payload['now'] ) ? (int) $payload['now'] : AIPS_DateTime::now()->timestamp(),
			'phase'       => ( isset( $payload['phase'] ) && self::PHASE_OFFERS === $payload['phase'] ) ? self::PHASE_OFFERS : self::PHASE_DEALS,
			'cursor'      => isset( $payload['cursor'] ) ? absint( $payload['cursor'] ) : 0,
			'offer_id'    => isset( $payload['offer_id'] ) ? absint( $payload['offer_id'] ) : 0,
			'offer_after' => isset( $payload['offer_after'] ) ? absint( $payload['offer_after'] ) : 0,
			'offer_sig'   => isset( $payload['offer_sig'] ) ? (string) $payload['offer_sig'] : '',
			'retry'       => ! empty( $payload['retry'] ),
			'summary'     => $summary,
		);
	}

	/**
	 * Close the current offer in the run state and, when its sweep finished
	 * without a failure, record it on the offer row.
	 *
	 * @param array  $state     Run state, updated in place.
	 * @param bool   $mark      Whether to record the sweep as finished.
	 * @param string $signature Sweep signature to record.
	 * @return void
	 */
	private function finish_offer( array &$state, $mark, $signature = '' ) {
		if ( $mark && $state['offer_id'] && '' !== $signature ) {
			$this->repo->mark_offer_expiry_swept( $state['offer_id'], $signature );
		}

		$state['offer_after'] = max( $state['offer_after'], $state['offer_id'] );
		$state['offer_id']    = 0;
		$state['cursor']      = 0;
		$state['retry']       = false;
		$state['offer_sig']   = '';
	}

	/**
	 * Next expired offer (by ID, after `offer_after`) whose sweep is not
	 * finished. Offers already swept with the same signature are skipped and
	 * `offer_after` moves past them.
	 *
	 * @param array $state  Run state, updated in place.
	 * @param int   $now_ts Run time (UTC).
	 * @return object|null
	 */
	private function next_unswept_offer( array &$state, $now_ts ) {
		do {
			$offers = $this->repo->get_expired_offers( $state['offer_after'], self::OFFER_PAGE_SIZE, $now_ts );

			foreach ( $offers as $offer ) {
				if ( ! $this->is_offer_swept( $offer, $now_ts ) ) {
					return $offer;
				}
				$state['offer_after'] = (int) $offer->id;
			}
		} while ( count( $offers ) >= self::OFFER_PAGE_SIZE );

		return null;
	}

	/**
	 * Whether the offer's sweep finished with its current expiry and fallback.
	 *
	 * @param object $offer  Expired offer row.
	 * @param int    $now_ts Run time (UTC).
	 * @return bool
	 */
	private function is_offer_swept( $offer, $now_ts ) {
		$stored = isset( $offer->expiry_swept_sig ) ? (string) $offer->expiry_swept_sig : '';
		if ( '' === $stored ) {
			return false;
		}

		return hash_equals( $stored, $this->offer_sweep_signature( $offer, $this->resolve_offer_fallback( $offer, $now_ts ) ) );
	}

	/**
	 * First usable offer on an expired offer's fallback chain.
	 *
	 * @param object $offer  Expired offer row.
	 * @param int    $now_ts Run time (UTC).
	 * @return object|null
	 */
	private function resolve_offer_fallback( $offer, $now_ts ) {
		return $this->links_service->resolve_active_offer_from( $offer->fallback_offer_id ?? 0, $now_ts, array( (int) $offer->id ) );
	}

	/**
	 * Signature of an offer's sweep: its expiry and resolved fallback.
	 *
	 * @param object      $offer    Expired offer row.
	 * @param object|null $fallback Usable fallback offer, or null.
	 * @return string md5 hex.
	 */
	private function offer_sweep_signature( $offer, $fallback ) {
		return md5( (string) $offer->expires_at . '|' . ( $fallback ? (int) $fallback->id : 0 ) );
	}

	/**
	 * Due deal posts not yet processed. Date strings are parsed in PHP, as
	 * in the run, so posts whose expiry has not come are not counted.
	 *
	 * @param int $now_ts Unix timestamp (UTC).
	 * @return int
	 */
	private function count_due_deals( $now_ts ) {
		$count  = 0;
		$cursor = 0;

		do {
			$rows = $this->repo->get_offer_expiry_candidates( $cursor, 500, $now_ts, self::META_EXPIRES, self::META_EXPIRED_AT );
			foreach ( $rows as $row ) {
				$cursor = (int) $row['post_id'];
				$expiry = self::parse_expiry( $row['expires_at'] );
				if ( null !== $expiry && $expiry <= $now_ts ) {
					$count++;
				}
			}
		} while ( count( $rows ) >= 500 );

		return $count;
	}

	/**
	 * Rows a run would read for expired offers whose sweep is not finished.
	 *
	 * @param int $now_ts Unix timestamp (UTC).
	 * @return int
	 */
	private function count_unswept_offer_posts( $now_ts ) {
		$count    = 0;
		$after_id = 0;

		do {
			$offers = $this->repo->get_expired_offers( $after_id, self::OFFER_PAGE_SIZE, $now_ts );
			foreach ( $offers as $offer ) {
				$after_id = (int) $offer->id;
				if ( ! $this->is_offer_swept( $offer, $now_ts ) ) {
					$count += $this->repo->count_posts_by_offer( $after_id );
				}
			}
		} while ( count( $offers ) >= self::OFFER_PAGE_SIZE );

		return $count;
	}

	/**
	 * Log what a finished run did. Invalid dates alone are not logged, so one
	 * bad value cannot log every hour.
	 *
	 * @param array $summary Run summary.
	 * @return void
	 */
	private function log_run_summary( array $summary ) {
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
	}

	/**
	 * @param int|null $now Unix timestamp (UTC) or null for the current time.
	 * @return int
	 */
	private function resolve_now( $now ) {
		return null !== $now ? (int) $now : AIPS_DateTime::now()->timestamp();
	}

	/**
	 * @return AIPS_Job_Manager
	 */
	private function get_job_manager() {
		if ( ! $this->job_manager ) {
			$this->job_manager = AIPS_Container::get_instance()->get_job_manager();
		}
		return $this->job_manager;
	}

	/**
	 * @return AIPS_Job_Repository
	 */
	private function get_job_repository() {
		if ( ! $this->job_repo ) {
			$this->job_repo = AIPS_Container::get_instance()->get_job_repository();
		}
		return $this->job_repo;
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

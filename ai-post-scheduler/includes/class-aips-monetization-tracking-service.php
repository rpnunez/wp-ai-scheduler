<?php
/**
 * Frontend tracking for monetization: ad impressions and outbound clicks.
 *
 * Complements the /go/ redirects provisioned by AIPS_Cloak_Redirect_Service:
 * cloaked offers and image ads are counted as clicks when AIPS serves their
 * redirect, and ad slots report an impression (via a small beacon) when they
 * scroll into view. Both land in aips_affiliate_clicks tied to the same ad set
 * or offer, so click-through rates can be computed per ad set.
 *
 * No IP address, cookie, or user agent is stored. A hashed IP is used only as a
 * short-lived rate-limit key.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Monetization_Tracking_Service {

	const REST_NAMESPACE = 'aips/v1';
	const REST_ROUTE     = '/monetization/impression';

	/** Max events per visitor per window. */
	const RATE_LIMIT  = 60;
	const RATE_WINDOW = 60;

	/** One impression per visitor + ad set + post inside this window (seconds). */
	const DEDUPE_WINDOW = 1800;

	/** @var AIPS_Attribution_Repository */
	private $repo;

	/** @var AIPS_Ad_Set_Repository */
	private $ad_sets;

	public function __construct( $repo = null, $ad_sets = null ) {
		$this->repo    = $repo ? $repo : new AIPS_Attribution_Repository();
		$this->ad_sets = $ad_sets ? $ad_sets : new AIPS_Ad_Set_Repository();
	}

	/**
	 * Register the frontend hooks (called from boot_frontend()).
	 *
	 * @return void
	 */
	public function register_frontend() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'aips_redirect_served', array( $this, 'on_redirect_served' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_tracker' ) );
	}

	/**
	 * Register POST aips/v1/monetization/impression (public; fully validated).
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route( self::REST_NAMESPACE, self::REST_ROUTE, array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'handle_impression' ),
			'permission_callback' => '__return_true',
			'args'                => array(
				'ad_set_id' => array(
					'type'              => 'integer',
					'required'          => true,
					'sanitize_callback' => 'absint',
				),
				'post_id'   => array(
					'type'              => 'integer',
					'required'          => true,
					'sanitize_callback' => 'absint',
				),
			),
		) );
	}

	/**
	 * Load the impression beacon on single posts that contain an ad slot.
	 *
	 * @return void
	 */
	public function enqueue_tracker() {
		if ( ! is_singular() ) {
			return;
		}
		$post_id = (int) get_queried_object_id();
		if ( $post_id <= 0 || false === strpos( (string) get_post_field( 'post_content', $post_id ), 'aips-ad-slot' ) ) {
			return;
		}

		wp_enqueue_script(
			'aips-ad-impressions',
			AIPS_PLUGIN_URL . 'assets/js/ad-impression-tracker.js',
			array(),
			AIPS_VERSION,
			array( 'in_footer' => true, 'strategy' => 'defer' )
		);
		wp_localize_script( 'aips-ad-impressions', 'aipsAdImpressions', array(
			'endpoint' => esc_url_raw( rest_url( self::REST_NAMESPACE . self::REST_ROUTE ) ),
			'postId'   => $post_id,
		) );
	}

	/**
	 * REST handler: always answers 204 so it does not reveal what was counted.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_impression( $request ) {
		$this->record_impression( (int) $request->get_param( 'ad_set_id' ), (int) $request->get_param( 'post_id' ), (string) $request->get_header( 'user_agent' ) );
		return new WP_REST_Response( null, 204 );
	}

	/**
	 * Validate and count one ad impression.
	 *
	 * @param int    $ad_set_id  Ad set ID.
	 * @param int    $post_id    Post the ad was shown in.
	 * @param string $user_agent Visitor user agent.
	 * @return bool Whether it was counted.
	 */
	public function record_impression( $ad_set_id, $post_id, $user_agent = '' ) {
		if ( $ad_set_id <= 0 || $post_id <= 0 || $this->is_bot( $user_agent ) ) {
			return false;
		}

		$ad_set = $this->ad_sets->get_by_id( $ad_set_id );
		if ( ! $ad_set || empty( $ad_set->is_active ) ) {
			return false;
		}

		// Only count ads the post really contains.
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || false === strpos( (string) $post->post_content, 'data-ad-set-id="' . $ad_set_id . '"' ) ) {
			return false;
		}

		if ( ! $this->within_rate_limit() || $this->seen_recently( 'imp', $ad_set_id . ':' . $post_id ) ) {
			return false;
		}

		return (bool) $this->repo->record_event( array(
			'ad_set_id'  => $ad_set_id,
			'post_id'    => $post_id,
			'event_type' => 'impression',
		) );
	}

	/**
	 * aips_redirect_served: count a click for cloaked offers and ad-set links.
	 *
	 * @param object $row Redirect row.
	 * @return void
	 */
	public function on_redirect_served( $row ) {
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$referer    = wp_get_raw_referer();
		$post_id    = $referer ? (int) url_to_postid( $referer ) : 0;
		$this->record_redirect_click( $row, $post_id, $user_agent );
	}

	/**
	 * Count a click for a served redirect.
	 *
	 * @param object $row        Redirect row (origin, origin_ref).
	 * @param int    $post_id    Referring post ID, 0 if unknown.
	 * @param string $user_agent Visitor user agent.
	 * @return bool Whether it was counted.
	 */
	public function record_redirect_click( $row, $post_id = 0, $user_agent = '' ) {
		if ( ! is_object( $row ) || empty( $row->origin ) || empty( $row->origin_ref ) ) {
			return false;
		}

		$ref  = absint( $row->origin_ref );
		$data = array( 'event_type' => 'click', 'post_id' => absint( $post_id ) );
		if ( AIPS_Redirects_Service::ORIGIN_AFFILIATE === $row->origin ) {
			$data['offer_id'] = $ref;
		} elseif ( AIPS_Redirects_Service::ORIGIN_AD_SET === $row->origin ) {
			$data['ad_set_id'] = $ref;
		} else {
			return false;
		}

		if ( $this->is_bot( $user_agent ) || ! $this->within_rate_limit() ) {
			return false;
		}

		return (bool) $this->repo->record_event( $data );
	}

	/**
	 * @param string $user_agent User agent.
	 * @return bool
	 */
	private function is_bot( $user_agent ) {
		$is_bot = '' === $user_agent || (bool) preg_match( '/bot|crawl|spider|slurp|preview|headless|lighthouse|facebookexternalhit|curl|wget|python|java\//i', $user_agent );

		/**
		 * Filters whether a visitor looks like a bot and should not be counted.
		 *
		 * @param bool   $is_bot     Whether the user agent looks like a bot.
		 * @param string $user_agent The user agent.
		 */
		return (bool) apply_filters( 'aips_monetization_is_bot', $is_bot, $user_agent );
	}

	/**
	 * Hashed-IP key; the address itself is never stored.
	 *
	 * @return string
	 */
	private function visitor_key() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 32 );
	}

	/**
	 * @return bool False when this visitor sent too many events recently.
	 */
	private function within_rate_limit() {
		$key   = 'aips_mon_rl_' . $this->visitor_key();
		$count = (int) get_transient( $key );
		if ( $count >= self::RATE_LIMIT ) {
			return false;
		}
		set_transient( $key, $count + 1, self::RATE_WINDOW );
		return true;
	}

	/**
	 * Remember a (kind, subject) pair for this visitor; true if already seen.
	 *
	 * @param string $kind    Event kind.
	 * @param string $subject Subject key.
	 * @return bool
	 */
	private function seen_recently( $kind, $subject ) {
		$key = 'aips_mon_' . $kind . '_' . md5( $this->visitor_key() . '|' . $subject );
		if ( get_transient( $key ) ) {
			return true;
		}
		set_transient( $key, 1, self::DEDUPE_WINDOW );
		return false;
	}
}

<?php
/**
 * Provisions the /go/<slug> redirects behind cloaked affiliate offers and
 * tracked ad-set links, so the URLs the generator emits actually resolve and
 * every hit can be attributed (see AIPS_Monetization_Tracking_Service).
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Cloak_Redirect_Service {

	const PATH_PREFIX = '/go/';

	/** @var AIPS_Redirects_Service */
	private $redirects;

	/** @var AIPS_Redirects_Repository */
	private $repository;

	public function __construct( $redirects = null, $repository = null ) {
		$this->redirects  = $redirects ? $redirects : new AIPS_Redirects_Service();
		$this->repository = $repository ? $repository : $this->redirects->get_repository();
	}

	/**
	 * Create, update, or remove the /go/<slug> redirect for an affiliate offer.
	 *
	 * @param int    $offer_id      Offer ID.
	 * @param string $cloak_slug    Cloak slug ('' removes the redirect).
	 * @param string $affiliate_url Destination URL.
	 * @return true|WP_Error
	 */
	public function sync_offer( $offer_id, $cloak_slug, $affiliate_url ) {
		return $this->sync( AIPS_Redirects_Service::ORIGIN_AFFILIATE, absint( $offer_id ), sanitize_title( (string) $cloak_slug ), (string) $affiliate_url );
	}

	/**
	 * Remove an offer's redirect.
	 *
	 * @param int $offer_id Offer ID.
	 * @return void
	 */
	public function remove_offer( $offer_id ) {
		$this->sync( AIPS_Redirects_Service::ORIGIN_AFFILIATE, absint( $offer_id ), '', '' );
	}

	/**
	 * Create, update, or remove the /go/ad-<id> redirect for an ad set. Only
	 * active image ads with a target URL are tracked as clicks.
	 *
	 * @param int    $ad_set_id  Ad set ID.
	 * @param string $target_url Destination URL.
	 * @param bool   $active     Whether the ad set is active.
	 * @return true|WP_Error
	 */
	public function sync_ad_set( $ad_set_id, $target_url, $active = true ) {
		$ad_set_id = absint( $ad_set_id );
		$slug      = ( $active && '' !== (string) $target_url ) ? self::ad_set_slug( $ad_set_id ) : '';
		return $this->sync( AIPS_Redirects_Service::ORIGIN_AD_SET, $ad_set_id, $slug, (string) $target_url );
	}

	/**
	 * Remove an ad set's redirect.
	 *
	 * @param int $ad_set_id Ad set ID.
	 * @return void
	 */
	public function remove_ad_set( $ad_set_id ) {
		$this->sync( AIPS_Redirects_Service::ORIGIN_AD_SET, absint( $ad_set_id ), '', '' );
	}

	/**
	 * Public tracked URL for an ad set, or '' when none is provisioned.
	 *
	 * @param int $ad_set_id Ad set ID.
	 * @return string
	 */
	public function get_ad_set_url( $ad_set_id ) {
		$rows = $this->repository->get_by_origin( AIPS_Redirects_Service::ORIGIN_AD_SET, absint( $ad_set_id ) );
		foreach ( $rows as $row ) {
			if ( (int) $row->enabled && AIPS_Redirect_Provider_Native::KEY === $row->provider ) {
				return home_url( $row->source_path );
			}
		}
		return '';
	}

	/**
	 * @param int $ad_set_id Ad set ID.
	 * @return string
	 */
	public static function ad_set_slug( $ad_set_id ) {
		return 'ad-' . absint( $ad_set_id );
	}

	/**
	 * Make the origin's redirect match the desired slug and target.
	 *
	 * @param string $origin Redirect origin.
	 * @param int    $ref    Origin reference (offer or ad set ID).
	 * @param string $slug   Desired slug; '' removes redirects.
	 * @param string $target Desired target URL.
	 * @return true|WP_Error
	 */
	private function sync( $origin, $ref, $slug, $target ) {
		if ( $ref <= 0 ) {
			return true;
		}

		$existing = $this->repository->get_by_origin( $origin, $ref );

		if ( '' === $slug || '' === $target ) {
			foreach ( $existing as $row ) {
				$this->redirects->delete( (int) $row->id );
			}
			return true;
		}

		$source = $this->redirects->normalize_source( self::PATH_PREFIX . $slug );
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$target_url = esc_url_raw( $target, array( 'http', 'https' ) );
		foreach ( $existing as $row ) {
			if ( $row->source_path === $source && $row->target_url === $target_url && (int) $row->enabled && AIPS_Redirect_Provider_Native::KEY === $row->provider ) {
				return true; // Already up to date.
			}
		}

		foreach ( $existing as $row ) {
			$this->redirects->delete( (int) $row->id );
		}

		$created = $this->redirects->create( array(
			'source'      => $source,
			'target'      => $target_url,
			'status_code' => 302,
			'origin'      => $origin,
			'origin_ref'  => $ref,
			'provider'    => AIPS_Redirect_Provider_Native::KEY,
		) );

		return is_wp_error( $created ) ? $created : true;
	}
}

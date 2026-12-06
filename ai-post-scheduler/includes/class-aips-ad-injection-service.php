<?php
/**
 * Service for Ad Configuration System injection.
 *
 * Evaluates Ad-Slot Profile conditions (min_post_chars, allowed_days_of_month,
 * paragraph_interval, max_ads_per_post, placement_position) and injects
 * associated Ad Sets (raw HTML or image + target link) into post content.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIPS_Ad_Injection_Service {

	/** @var AIPS_Ad_Slot_Profile_Repository */
	private $profile_repo;

	/** @var AIPS_Ad_Set_Repository */
	private $ad_set_repo;

	public function __construct( $profile_repo = null, $ad_set_repo = null ) {
		$this->profile_repo = $profile_repo ? $profile_repo : new AIPS_Ad_Slot_Profile_Repository();
		$this->ad_set_repo  = $ad_set_repo ? $ad_set_repo : new AIPS_Ad_Set_Repository();
	}

	/**
	 * Inject ads into post content using the given Ad-Slot Profile ID.
	 *
	 * @param string   $content    Post HTML content.
	 * @param int      $profile_id Ad-Slot Profile ID.
	 * @param int|null $day        Optional day of month (1-31) for testing/override.
	 * @return string Modified content.
	 */
	public function inject_for_profile( $content, $profile_id, $day = null ) {
		$profile_id = absint( $profile_id );
		if ( ! $profile_id || '' === trim( (string) $content ) ) {
			return $content;
		}

		$profile = $this->profile_repo->get_by_id( $profile_id );
		if ( ! $profile || empty( $profile->is_active ) ) {
			return $content;
		}

		// Condition 1: Minimum post character count.
		$plain_len = function_exists( 'mb_strlen' ) ? mb_strlen( wp_strip_all_tags( $content ), 'UTF-8' ) : strlen( wp_strip_all_tags( $content ) );
		if ( $plain_len < (int) $profile->min_post_chars ) {
			return $content;
		}

		// Condition 2: Allowed days of month (WordPress site timezone).
		if ( ! empty( $profile->allowed_days_of_month ) ) {
			$current_day = null !== $day ? (int) $day : (int) wp_date( 'j' );
			$allowed     = array_filter( array_map( 'absint', explode( ',', $profile->allowed_days_of_month ) ) );
			if ( ! empty( $allowed ) && ! in_array( $current_day, $allowed, true ) ) {
				return $content;
			}
		}

		$ad_sets = $this->ad_set_repo->get_by_profile( $profile_id, true );
		if ( empty( $ad_sets ) ) {
			return $content;
		}

		$max_ads  = max( 1, (int) $profile->max_ads_per_post );
		$interval = max( 1, (int) $profile->paragraph_interval );
		$position = (string) $profile->placement_position;

		if ( 'end_of_post' === $position ) {
			return $content . "\n" . $this->render_ad_set( $this->pick_weighted_ad_set( $ad_sets ) );
		}

		if ( 'mid_post' === $position ) {
			$parts   = preg_split( '/(<\/p>)/i', $content, -1, PREG_SPLIT_DELIM_CAPTURE );
			$total_p = (int) floor( count( $parts ) / 2 );
			$chosen  = $this->pick_weighted_ad_set( $ad_sets );
			if ( $total_p < 2 ) {
				return $content . "\n" . $this->render_ad_set( $chosen );
			}
			$mid_index = (int) floor( $total_p / 2 ) * 2;
			array_splice( $parts, $mid_index, 0, array( "\n" . $this->render_ad_set( $chosen ) ) );
			return implode( '', $parts );
		}

		// Default: after_paragraphs (every N paragraphs, up to max_ads).
		$parts    = preg_split( '/(<\/p>)/i', $content, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out      = '';
		$p_count  = 0;
		$injected = 0;
		$set_cnt  = count( $ad_sets );

		foreach ( $parts as $part ) {
			$out .= $part;
			if ( '</p>' === strtolower( $part ) ) {
				$p_count++;
				if ( $injected < $max_ads && 0 === ( $p_count % $interval ) ) {
					$ad_set = $ad_sets[ $injected % $set_cnt ];
					$out   .= "\n" . $this->render_ad_set( $ad_set );
					$injected++;
				}
			}
		}

		return $out;
	}

	/**
	 * Pick an Ad Set using configured weights.
	 *
	 * @param array $ad_sets Non-empty array of Ad Set objects.
	 * @return object
	 */
	private function pick_weighted_ad_set( array $ad_sets ) {
		if ( 1 === count( $ad_sets ) ) {
			return $ad_sets[0];
		}
		$total_weight = 0;
		foreach ( $ad_sets as $set ) {
			$total_weight += max( 1, (int) ( $set->weight ?? 1 ) );
		}
		$roll = wp_rand( 1, $total_weight );
		$acc  = 0;
		foreach ( $ad_sets as $set ) {
			$acc += max( 1, (int) ( $set->weight ?? 1 ) );
			if ( $roll <= $acc ) {
				return $set;
			}
		}
		return $ad_sets[0];
	}

	/**
	 * Render an Ad Set into safe HTML.
	 *
	 * @param object $ad_set Ad Set row.
	 * @return string
	 */
	public function render_ad_set( $ad_set ) {
		if ( 'image' === $ad_set->ad_type && ! empty( $ad_set->image_url ) ) {
			$img = '<img src="' . esc_url( $ad_set->image_url ) . '" alt="' . esc_attr( $ad_set->name ) . '" class="aips-ad-image" />';
			if ( ! empty( $ad_set->target_url ) ) {
				$inner = '<a href="' . esc_url( $ad_set->target_url ) . '" rel="sponsored noopener" target="_blank">' . $img . '</a>';
			} else {
				$inner = $img;
			}
			return '<div class="aips-ad-slot" data-ad-set-id="' . absint( $ad_set->id ) . '">' . $inner . '</div>';
		}

		return '<div class="aips-ad-slot" data-ad-set-id="' . absint( $ad_set->id ) . '">' . wp_kses_post( (string) $ad_set->html_content ) . '</div>';
	}
}

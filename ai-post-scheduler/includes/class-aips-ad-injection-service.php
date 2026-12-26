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

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Ad_Injection_Service {

	/** @var AIPS_Ad_Slot_Profile_Repository */
	private $profile_repo;

	/** @var AIPS_Ad_Set_Repository */
	private $ad_set_repo;

	/** @var AIPS_Cloak_Redirect_Service|null Lazily created; supplies tracked /go/ad-<id> links. */
	private $cloak;

	public function __construct( $profile_repo = null, $ad_set_repo = null, $cloak = null ) {
		$this->profile_repo = $profile_repo ? $profile_repo : new AIPS_Ad_Slot_Profile_Repository();
		$this->ad_set_repo  = $ad_set_repo ? $ad_set_repo : new AIPS_Ad_Set_Repository();
		$this->cloak        = $cloak;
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

		$min_before_first = isset( $profile->min_paragraphs_before_first ) ? max( 0, (int) $profile->min_paragraphs_before_first ) : 2;
		$avoid_post_end   = ! isset( $profile->avoid_post_end ) || ! empty( $profile->avoid_post_end );
		$avoid_adjacent   = ! isset( $profile->avoid_adjacent_monetization ) || ! empty( $profile->avoid_adjacent_monetization );

		// One selector per post: it remembers what was already placed in memory.
		$selector = new AIPS_Ad_Set_Selector(
			$ad_sets,
			isset( $profile->max_per_set ) ? (int) $profile->max_per_set : 1,
			isset( $profile->repeat_spacing ) ? (int) $profile->repeat_spacing : 1
		);

		if ( 'end_of_post' === $position ) {
			$chosen = $selector->next();
			return $chosen ? $content . "\n" . $this->render_ad_set( $chosen ) : $content;
		}

		$parts   = preg_split( '/(<\/p>)/i', $content, -1, PREG_SPLIT_DELIM_CAPTURE );
		$total_p = (int) floor( count( $parts ) / 2 );

		if ( 'mid_post' === $position ) {
			if ( $total_p < 2 ) {
				if ( $avoid_post_end ) {
					return $content;
				}
				$chosen = $selector->next();
				return $chosen ? $content . "\n" . $this->render_ad_set( $chosen ) : $content;
			}
			$slot = $this->find_mid_slot( $parts, $total_p, $avoid_post_end, $avoid_adjacent );
			if ( null === $slot ) {
				return $content;
			}
			$chosen = $selector->next();
			if ( ! $chosen ) {
				return $content;
			}
			array_splice( $parts, $slot * 2, 0, array( "\n" . $this->render_ad_set( $chosen ) ) );
			return implode( '', $parts );
		}

		// Default: after_paragraphs (every N paragraphs, up to max_ads).
		$out      = '';
		$p_count  = 0;
		$injected = 0;

		foreach ( $parts as $i => $part ) {
			$out .= $part;
			if ( '</p>' !== strtolower( $part ) ) {
				continue;
			}
			$p_count++;
			if ( $injected >= $max_ads || 0 !== ( $p_count % $interval ) || $p_count < $min_before_first ) {
				continue;
			}
			if ( $avoid_post_end && $p_count >= $total_p ) {
				continue;
			}
			if ( $avoid_adjacent && $this->is_slot_adjacent_to_monetization( $parts, $i ) ) {
				continue;
			}
			$ad_set = $selector->next();
			if ( ! $ad_set ) {
				break; // No Ad Set may be placed without breaking the profile rules.
			}
			$out .= "\n" . $this->render_ad_set( $ad_set );
			$injected++;
		}

		return $out;
	}

	/**
	 * Choose the paragraph (1-based) after which a mid_post ad goes: the middle
	 * paragraph, or the nearest one that satisfies the profile protections.
	 *
	 * @param string[] $parts          preg_split() parts (text, </p>, text, ...).
	 * @param int      $total_p        Paragraph count.
	 * @param bool     $avoid_post_end Never place after the last paragraph.
	 * @param bool     $avoid_adjacent Skip slots next to affiliate/monetization/ad markup.
	 * @return int|null
	 */
	private function find_mid_slot( array $parts, $total_p, $avoid_post_end, $avoid_adjacent ) {
		$mid   = (int) floor( $total_p / 2 );
		$limit = $avoid_post_end ? $total_p - 1 : $total_p;
		for ( $offset = 0; $offset < $total_p; $offset++ ) {
			foreach ( array( $mid + $offset, $mid - $offset ) as $k ) {
				if ( $k < 1 || $k > $limit ) {
					continue;
				}
				if ( $avoid_adjacent && $this->is_slot_adjacent_to_monetization( $parts, ( $k * 2 ) - 1 ) ) {
					continue;
				}
				return $k;
			}
		}
		return null;
	}

	/**
	 * Whether the paragraph before or after the </p> at $delimiter_index holds
	 * an affiliate link/CTA, monetization block, or another ad.
	 *
	 * @param string[] $parts           preg_split() parts.
	 * @param int      $delimiter_index Index of the </p> part.
	 * @return bool
	 */
	private function is_slot_adjacent_to_monetization( array $parts, $delimiter_index ) {
		$neighbours = array(
			$parts[ $delimiter_index - 1 ] ?? '',
			$parts[ $delimiter_index + 1 ] ?? '',
		);
		foreach ( $neighbours as $chunk ) {
			if ( preg_match( '/aips-(?:affiliate|monetization-block|ad-slot)|rel=["\'][^"\']*sponsored/i', $chunk ) ) {
				return true;
			}
		}
		return false;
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
				// Prefer the tracked /go/ad-<id> link so clicks are counted for this ad set.
				$href  = $this->get_cloak_service()->get_ad_set_url( (int) $ad_set->id );
				$inner = '<a href="' . esc_url( '' !== $href ? $href : $ad_set->target_url ) . '" rel="sponsored noopener" target="_blank">' . $img . '</a>';
			} else {
				$inner = $img;
			}
			return '<div class="aips-ad-slot" data-ad-set-id="' . absint( $ad_set->id ) . '">' . $inner . '</div>';
		}

		return '<div class="aips-ad-slot" data-ad-set-id="' . absint( $ad_set->id ) . '">' . wp_kses_post( (string) $ad_set->html_content ) . '</div>';
	}

	/**
	 * @return AIPS_Cloak_Redirect_Service
	 */
	private function get_cloak_service() {
		if ( null === $this->cloak ) {
			$this->cloak = new AIPS_Cloak_Redirect_Service();
		}
		return $this->cloak;
	}
}

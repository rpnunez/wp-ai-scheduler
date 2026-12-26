<?php
/**
 * In-memory Ad Set selector used while a single post is being processed.
 *
 * Tracks which Ad Sets have already been placed in the post so the same banner
 * is not shown more than N times, nor repeated back-to-back, unless the admin
 * explicitly allows it on the Ad-Slot Profile (max_per_set / repeat_spacing).
 * Holds no database access; create one instance per post.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Ad_Set_Selector {

	/** @var object[] Candidate Ad Set rows. */
	private $ad_sets;

	/** @var int Max placements per Ad Set in one post (0 = unlimited). */
	private $max_per_set;

	/** @var int Minimum number of other ads between two placements of the same Ad Set (0 = back-to-back allowed). */
	private $repeat_spacing;

	/** @var callable Returns a random int in [min, max]. */
	private $rand;

	/** @var int[] Placement counts keyed by Ad Set ID. */
	private $counts = array();

	/** @var int[] Ad Set IDs in the order they were placed. */
	private $history = array();

	/**
	 * @param object[]      $ad_sets        Active Ad Set rows (id, weight).
	 * @param int           $max_per_set    Max placements per Ad Set (0 = unlimited).
	 * @param int           $repeat_spacing Other ads required between repeats (0 = none).
	 * @param callable|null $rand           Optional random source for tests: fn( $min, $max ): int.
	 */
	public function __construct( array $ad_sets, $max_per_set = 1, $repeat_spacing = 1, $rand = null ) {
		$this->ad_sets        = array_values( $ad_sets );
		$this->max_per_set    = max( 0, (int) $max_per_set );
		$this->repeat_spacing = max( 0, (int) $repeat_spacing );
		$this->rand           = is_callable( $rand ) ? $rand : 'wp_rand';
	}

	/**
	 * Pick the next Ad Set to place, or null when no Ad Set is eligible.
	 *
	 * @return object|null
	 */
	public function next() {
		$eligible = $this->eligible_sets();
		if ( empty( $eligible ) ) {
			return null;
		}

		$total = 0;
		foreach ( $eligible as $set ) {
			$total += $this->weight_of( $set );
		}

		$roll = (int) call_user_func( $this->rand, 1, $total );
		$acc  = 0;
		$pick = $eligible[0];
		foreach ( $eligible as $set ) {
			$acc += $this->weight_of( $set );
			if ( $roll <= $acc ) {
				$pick = $set;
				break;
			}
		}

		$id                  = (int) $pick->id;
		$this->counts[ $id ] = ( $this->counts[ $id ] ?? 0 ) + 1;
		$this->history[]     = $id;

		return $pick;
	}

	/**
	 * Ad Sets that may be placed next under the current rules.
	 *
	 * @return object[]
	 */
	private function eligible_sets() {
		$recent = $this->repeat_spacing > 0 ? array_slice( $this->history, -$this->repeat_spacing ) : array();
		$out    = array();
		foreach ( $this->ad_sets as $set ) {
			$id = (int) $set->id;
			if ( $this->max_per_set > 0 && ( $this->counts[ $id ] ?? 0 ) >= $this->max_per_set ) {
				continue;
			}
			if ( in_array( $id, $recent, true ) ) {
				continue;
			}
			$out[] = $set;
		}
		return $out;
	}

	/**
	 * @param object $set Ad Set row.
	 * @return int
	 */
	private function weight_of( $set ) {
		return max( 1, (int) ( $set->weight ?? 1 ) );
	}
}

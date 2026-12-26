<?php
/**
 * Repository for Ad-Slot Profiles.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Ad_Slot_Profile_Repository {

	/** @var wpdb */
	private $wpdb;

	/** @var string */
	private $table;

	public function __construct( $wpdb = null ) {
		global $wpdb;
		$this->wpdb  = $wpdb ? $wpdb : $GLOBALS['wpdb'];
		$this->table = $this->wpdb->prefix . 'aips_ad_slot_profiles';
	}

	/**
	 * Get all ad-slot profiles.
	 *
	 * @param bool $active_only Whether to return only active profiles.
	 * @return array
	 */
	public function get_all( $active_only = false ) {
		if ( $active_only ) {
			return $this->wpdb->get_results(
				"SELECT * FROM {$this->table} WHERE is_active = 1 ORDER BY name ASC" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
		}
		return $this->wpdb->get_results(
			"SELECT * FROM {$this->table} ORDER BY name ASC" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Get an ad-slot profile by ID.
	 *
	 * @param int $id Profile ID.
	 * @return object|null
	 */
	public function get_by_id( $id ) {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d", absint( $id ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Create a new ad-slot profile.
	 *
	 * @param array $data Profile fields.
	 * @return int|false Inserted ID or false on failure.
	 */
	public function create( array $data ) {
		$now  = AIPS_DateTime::now()->timestamp();
		$name = sanitize_text_field( $data['name'] ?? '' );
		$slug = ! empty( $data['slug'] ) ? sanitize_title( $data['slug'] ) : sanitize_title( $name );

		$inserted = $this->wpdb->insert(
			$this->table,
			array(
				'name'                  => $name,
				'slug'                  => $slug,
				'is_active'             => ! empty( $data['is_active'] ) ? 1 : 0,
				'paragraph_interval'    => max( 1, absint( $data['paragraph_interval'] ?? 3 ) ),
				'max_ads_per_post'      => max( 1, absint( $data['max_ads_per_post'] ?? 3 ) ),
				'min_post_chars'        => absint( $data['min_post_chars'] ?? 500 ),
				'allowed_days_of_month' => sanitize_text_field( $data['allowed_days_of_month'] ?? '' ),
				'placement_position'    => sanitize_key( $data['placement_position'] ?? 'after_paragraphs' ),
				'max_per_set'                 => absint( $data['max_per_set'] ?? 1 ),
				'repeat_spacing'              => absint( $data['repeat_spacing'] ?? 1 ),
				'min_paragraphs_before_first' => absint( $data['min_paragraphs_before_first'] ?? 2 ),
				'avoid_post_end'              => ! isset( $data['avoid_post_end'] ) || ! empty( $data['avoid_post_end'] ) ? 1 : 0,
				'avoid_adjacent_monetization' => ! isset( $data['avoid_adjacent_monetization'] ) || ! empty( $data['avoid_adjacent_monetization'] ) ? 1 : 0,
				'created_at'            => $now,
				'updated_at'            => $now,
			),
			array( '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%d' )
		);

		return $inserted ? (int) $this->wpdb->insert_id : false;
	}

	/**
	 * Update an existing ad-slot profile.
	 *
	 * @param int   $id   Profile ID.
	 * @param array $data Profile fields.
	 * @return bool
	 */
	public function update( $id, array $data ) {
		$name = sanitize_text_field( $data['name'] ?? '' );
		$slug = ! empty( $data['slug'] ) ? sanitize_title( $data['slug'] ) : sanitize_title( $name );

		$result = $this->wpdb->update(
			$this->table,
			array(
				'name'                  => $name,
				'slug'                  => $slug,
				'is_active'             => ! empty( $data['is_active'] ) ? 1 : 0,
				'paragraph_interval'    => max( 1, absint( $data['paragraph_interval'] ?? 3 ) ),
				'max_ads_per_post'      => max( 1, absint( $data['max_ads_per_post'] ?? 3 ) ),
				'min_post_chars'        => absint( $data['min_post_chars'] ?? 500 ),
				'allowed_days_of_month' => sanitize_text_field( $data['allowed_days_of_month'] ?? '' ),
				'placement_position'    => sanitize_key( $data['placement_position'] ?? 'after_paragraphs' ),
				'max_per_set'                 => absint( $data['max_per_set'] ?? 1 ),
				'repeat_spacing'              => absint( $data['repeat_spacing'] ?? 1 ),
				'min_paragraphs_before_first' => absint( $data['min_paragraphs_before_first'] ?? 2 ),
				'avoid_post_end'              => ! isset( $data['avoid_post_end'] ) || ! empty( $data['avoid_post_end'] ) ? 1 : 0,
				'avoid_adjacent_monetization' => ! isset( $data['avoid_adjacent_monetization'] ) || ! empty( $data['avoid_adjacent_monetization'] ) ? 1 : 0,
				'updated_at'            => AIPS_DateTime::now()->timestamp(),
			),
			array( 'id' => absint( $id ) ),
			array( '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Delete an ad-slot profile.
	 *
	 * @param int $id Profile ID.
	 * @return bool
	 */
	public function delete( $id ) {
		$ad_sets_table = $this->wpdb->prefix . 'aips_ad_sets';
		$this->wpdb->delete( $ad_sets_table, array( 'profile_id' => absint( $id ) ), array( '%d' ) );
		$result = $this->wpdb->delete( $this->table, array( 'id' => absint( $id ) ), array( '%d' ) );
		return false !== $result;
	}
}

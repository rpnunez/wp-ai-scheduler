<?php
/**
 * Repository for Ad Sets (1-to-many with Ad-Slot Profiles).
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Ad_Set_Repository {

	/** @var wpdb */
	private $wpdb;

	/** @var string */
	private $table;

	public function __construct( $wpdb = null ) {
		global $wpdb;
		$this->wpdb  = $wpdb ? $wpdb : $GLOBALS['wpdb'];
		$this->table = $this->wpdb->prefix . 'aips_ad_sets';
	}

	/**
	 * Get all ad sets for a profile.
	 *
	 * @param int  $profile_id  Profile ID.
	 * @param bool $active_only Whether to return only active ad sets.
	 * @return array
	 */
	public function get_by_profile( $profile_id, $active_only = false ) {
		if ( $active_only ) {
			return $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT * FROM {$this->table} WHERE profile_id = %d AND is_active = 1 ORDER BY weight DESC, id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					absint( $profile_id )
				)
			);
		}
		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE profile_id = %d ORDER BY weight DESC, id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				absint( $profile_id )
			)
		);
	}

	/**
	 * Create a new ad set.
	 *
	 * @param array $data Ad set fields.
	 * @return int|false
	 */
	public function create( array $data ) {
		$now      = AIPS_DateTime::now()->timestamp();
		$inserted = $this->wpdb->insert(
			$this->table,
			array(
				'profile_id'   => absint( $data['profile_id'] ?? 0 ),
				'name'         => sanitize_text_field( $data['name'] ?? '' ),
				'ad_type'      => sanitize_key( $data['ad_type'] ?? 'html' ),
				'html_content' => isset( $data['html_content'] ) ? wp_kses_post( $data['html_content'] ) : '',
				'image_id'     => absint( $data['image_id'] ?? 0 ),
				'image_url'    => esc_url_raw( $data['image_url'] ?? '' ),
				'target_url'   => esc_url_raw( $data['target_url'] ?? '' ),
				'is_active'    => ! empty( $data['is_active'] ) ? 1 : 0,
				'weight'       => max( 1, absint( $data['weight'] ?? 1 ) ),
				'created_at'   => $now,
				'updated_at'   => $now,
			),
			array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%d', '%d' )
		);

		return $inserted ? (int) $this->wpdb->insert_id : false;
	}

	/**
	 * Get one ad set.
	 *
	 * @param int $id Ad set ID.
	 * @return object|null
	 */
	public function get_by_id( $id ) {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d", absint( $id ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Update an ad set. The owning profile is not changed.
	 *
	 * @param int   $id   Ad set ID.
	 * @param array $data Ad set fields.
	 * @return bool
	 */
	public function update( $id, array $data ) {
		$result = $this->wpdb->update(
			$this->table,
			array(
				'name'         => sanitize_text_field( $data['name'] ?? '' ),
				'ad_type'      => sanitize_key( $data['ad_type'] ?? 'html' ),
				'html_content' => isset( $data['html_content'] ) ? wp_kses_post( $data['html_content'] ) : '',
				'image_id'     => absint( $data['image_id'] ?? 0 ),
				'image_url'    => esc_url_raw( $data['image_url'] ?? '' ),
				'target_url'   => esc_url_raw( $data['target_url'] ?? '' ),
				'is_active'    => ! empty( $data['is_active'] ) ? 1 : 0,
				'weight'       => max( 1, absint( $data['weight'] ?? 1 ) ),
				'updated_at'   => AIPS_DateTime::now()->timestamp(),
			),
			array( 'id' => absint( $id ) ),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%d' ),
			array( '%d' )
		);
		return false !== $result;
	}

	/**
	 * Delete an ad set.
	 *
	 * @param int $id Ad set ID.
	 * @return bool
	 */
	public function delete( $id ) {
		$result = $this->wpdb->delete( $this->table, array( 'id' => absint( $id ) ), array( '%d' ) );
		return false !== $result;
	}
}

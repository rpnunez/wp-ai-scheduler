<?php
/**
 * Repository for Unified Monetization Blocks.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Monetization_Block_Repository {

	/** @var wpdb */
	private $wpdb;

	/** @var string */
	private $table;

	public function __construct( $wpdb = null ) {
		global $wpdb;
		$this->wpdb  = $wpdb ? $wpdb : $GLOBALS['wpdb'];
		$this->table = $this->wpdb->prefix . 'aips_monetization_blocks';
	}

	/**
	 * Get all monetization blocks.
	 *
	 * @param bool $active_only Whether to return only active blocks.
	 * @return array
	 */
	public function get_all( $active_only = false ) {
		if ( $active_only ) {
			return $this->wpdb->get_results(
				"SELECT * FROM {$this->table} WHERE is_active = 1 ORDER BY id DESC" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
		}
		return $this->wpdb->get_results(
			"SELECT * FROM {$this->table} ORDER BY id DESC" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Create a new monetization block.
	 *
	 * @param array $data Block fields.
	 * @return int|false
	 */
	public function create( array $data ) {
		$now      = AIPS_DateTime::now()->timestamp();
		$inserted = $this->wpdb->insert(
			$this->table,
			array(
				'name'               => sanitize_text_field( $data['name'] ?? '' ),
				'block_type'         => sanitize_key( $data['block_type'] ?? 'lead_gen' ),
				'keywords'           => sanitize_text_field( $data['keywords'] ?? '' ),
				'category_ids'       => isset( $data['category_ids'] ) && is_array( $data['category_ids'] ) ? wp_json_encode( array_map( 'absint', $data['category_ids'] ) ) : sanitize_text_field( $data['category_ids'] ?? '' ),
				'placement_position' => sanitize_key( $data['placement_position'] ?? 'append' ),
				'config_json'        => isset( $data['config_json'] ) ? ( is_string( $data['config_json'] ) ? $data['config_json'] : wp_json_encode( $data['config_json'] ) ) : '{}',
				'is_active'          => ! empty( $data['is_active'] ) ? 1 : 0,
				'created_at'         => $now,
				'updated_at'         => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d' )
		);

		return $inserted ? (int) $this->wpdb->insert_id : false;
	}

	/**
	 * Get one monetization block.
	 *
	 * @param int $id Block ID.
	 * @return object|null
	 */
	public function get_by_id( $id ) {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d", absint( $id ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Update a monetization block.
	 *
	 * @param int   $id   Block ID.
	 * @param array $data Block fields.
	 * @return bool
	 */
	public function update( $id, array $data ) {
		$result = $this->wpdb->update(
			$this->table,
			array(
				'name'               => sanitize_text_field( $data['name'] ?? '' ),
				'block_type'         => sanitize_key( $data['block_type'] ?? 'lead_gen' ),
				'keywords'           => sanitize_text_field( $data['keywords'] ?? '' ),
				'category_ids'       => isset( $data['category_ids'] ) && is_array( $data['category_ids'] ) ? wp_json_encode( array_map( 'absint', $data['category_ids'] ) ) : sanitize_text_field( $data['category_ids'] ?? '' ),
				'placement_position' => sanitize_key( $data['placement_position'] ?? 'append' ),
				'config_json'        => isset( $data['config_json'] ) ? ( is_string( $data['config_json'] ) ? $data['config_json'] : wp_json_encode( $data['config_json'] ) ) : '{}',
				'is_active'          => ! empty( $data['is_active'] ) ? 1 : 0,
				'updated_at'         => AIPS_DateTime::now()->timestamp(),
			),
			array( 'id' => absint( $id ) ),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d' ),
			array( '%d' )
		);
		return false !== $result;
	}

	/**
	 * Delete a monetization block.
	 *
	 * @param int $id Block ID.
	 * @return bool
	 */
	public function delete( $id ) {
		$result = $this->wpdb->delete( $this->table, array( 'id' => absint( $id ) ), array( '%d' ) );
		return false !== $result;
	}
}

<?php
/**
 * Affiliate Links Repository
 *
 * Handles persistence for affiliate link mappings.
 *
 * @package AI_Post_Scheduler
 * @since 3.1.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Affiliate_Links_Repository {

	/**
	 * @var wpdb
	 */
	private $wpdb;

	/**
	 * @var string
	 */
	private $table;

	/**
	 * Valid CTA position values.
	 *
	 * @var string[]
	 */
	const VALID_POSITIONS = array( 'append', 'prepend', 'after_heading', 'after_text' );

	public function __construct() {
		global $wpdb;
		$this->wpdb  = $wpdb;
		$this->table = $wpdb->prefix . 'aips_affiliate_links';
	}

	/**
	 * Get a single mapping by ID.
	 *
	 * @param int $id Row ID.
	 * @return object|null Row object or null if not found.
	 */
	public function get_by_id( $id ) {
		return $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE id = %d",
				absint( $id )
			)
		);
	}

	/**
	 * Get all mappings, ordered by tag.
	 *
	 * @param bool $enabled_only Whether to return only enabled mappings.
	 * @return object[]
	 */
	public function get_all( $enabled_only = false ) {
		$where = $enabled_only ? 'WHERE enabled = 1' : '';
		return $this->wpdb->get_results(
			"SELECT * FROM {$this->table} {$where} ORDER BY tag ASC" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Get enabled mappings that are not expired, ordered by tag.
	 *
	 * An offer is expired once its `expires_at` (UTC) is at or before now;
	 * offers without an expiry never expire (issue #2480).
	 *
	 * @param int|null $now_ts Optional Unix timestamp (UTC) used as "now".
	 * @return object[]
	 */
	public function get_all_active( $now_ts = null ) {
		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE enabled = 1 AND ( expires_at IS NULL OR expires_at > %s ) ORDER BY tag ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$this->now_mysql( $now_ts )
			)
		);
	}

	/**
	 * Get enabled, non-expired mappings whose tag matches any of the given post tags.
	 *
	 * Matching is case-insensitive. Expired offers are excluded so they are
	 * never injected into new content (issue #2480).
	 *
	 * @param string[] $tags   Array of post tag names.
	 * @param int|null $now_ts Optional Unix timestamp (UTC) used as "now".
	 * @return object[] Matching mapping rows.
	 */
	public function get_enabled_by_tags( array $tags, $now_ts = null ) {
		if ( empty( $tags ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $tags ), '%s' ) );
		$lower_tags   = array_map( 'strtolower', $tags );
		$args         = array_merge( array( $this->now_mysql( $now_ts ) ), $lower_tags );

		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE enabled = 1 AND ( expires_at IS NULL OR expires_at > %s ) AND LOWER(tag) IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$args
			)
		);
	}

	/**
	 * Get paginated mappings for the admin list view.
	 *
	 * @param int    $per_page Number of results per page.
	 * @param int    $page     1-based page number.
	 * @param string $search   Optional. Filter by tag or label.
	 * @return object[]
	 */
	public function get_paginated( $per_page = 20, $page = 1, $search = '' ) {
		$per_page = max( 1, absint( $per_page ) );
		$offset   = ( $page - 1 ) * $per_page;

		if ( ! empty( $search ) ) {
			$like = '%' . $this->wpdb->esc_like( $search ) . '%';
			return $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT * FROM {$this->table} WHERE (tag LIKE %s OR label LIKE %s) ORDER BY tag ASC LIMIT %d OFFSET %d",
					$like,
					$like,
					$per_page,
					$offset
				)
			);
		}

		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} ORDER BY tag ASC LIMIT %d OFFSET %d",
				$per_page,
				$offset
			)
		);
	}

	/**
	 * Total count for paginated queries.
	 *
	 * @param string $search Optional. Filter by tag or label.
	 * @return int
	 */
	public function get_paginated_count( $search = '' ) {
		if ( ! empty( $search ) ) {
			$like = '%' . $this->wpdb->esc_like( $search ) . '%';
			return (int) $this->wpdb->get_var(
				$this->wpdb->prepare(
					"SELECT COUNT(*) FROM {$this->table} WHERE (tag LIKE %s OR label LIKE %s)",
					$like,
					$like
				)
			);
		}

		return (int) $this->wpdb->get_var( "SELECT COUNT(*) FROM {$this->table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Insert a new affiliate link mapping.
	 *
	 * @param array $data Mapping data. Keys: tag, label, affiliate_url, enabled,
	 *                    cta_html, cta_position, cta_heading, cta_match_text,
	 *                    cta_max_insertions, use_ai_injection, ..., expires_at
	 *                    (UTC 'Y-m-d H:i:s' or null), fallback_offer_id (int or
	 *                    null). Validate expiry/fallback with
	 *                    AIPS_Affiliate_Links_Service first; this layer only
	 *                    normalizes storage.
	 * @return int|false Inserted row ID or false on failure.
	 */
	public function insert( array $data ) {
		$now    = AIPS_DateTime::now()->timestamp();
		$result = $this->wpdb->insert(
			$this->table,
			array(
				'tag'                  => sanitize_text_field( $data['tag'] ?? '' ),
				'label'                => sanitize_text_field( $data['label'] ?? '' ),
				'affiliate_url'        => esc_url_raw( $data['affiliate_url'] ?? '' ),
				'enabled'              => isset( $data['enabled'] ) ? (int) (bool) $data['enabled'] : 1,
				'cta_html'             => wp_kses_post( $data['cta_html'] ?? '' ),
				'cta_position'         => $this->sanitize_position( $data['cta_position'] ?? 'append' ),
				'cta_heading'          => sanitize_text_field( $data['cta_heading'] ?? '' ),
				'cta_match_text'       => sanitize_text_field( $data['cta_match_text'] ?? '' ),
				'cta_max_insertions'   => max( 1, absint( $data['cta_max_insertions'] ?? 1 ) ),
				'use_ai_injection'     => isset( $data['use_ai_injection'] ) ? (int) (bool) $data['use_ai_injection'] : 0,
				'keywords'             => sanitize_text_field( $data['keywords'] ?? '' ),
				'category_ids'         => is_array( $data['category_ids'] ?? null ) ? (string) wp_json_encode( array_map( 'absint', $data['category_ids'] ) ) : sanitize_text_field( $data['category_ids'] ?? '' ),
				'prompt_guidance'      => sanitize_textarea_field( $data['prompt_guidance'] ?? '' ),
				'is_global_fallback'   => isset( $data['is_global_fallback'] ) ? (int) (bool) $data['is_global_fallback'] : 0,
				'promo_code'           => sanitize_text_field( $data['promo_code'] ?? '' ),
				'preferred_anchors'    => sanitize_text_field( $data['preferred_anchors'] ?? '' ),
				'injection_mode'       => $this->sanitize_injection_mode( $data['injection_mode'] ?? 'hybrid' ),
				'cloak_slug'           => sanitize_title( $data['cloak_slug'] ?? '' ),
				'expires_at'           => $this->sanitize_expires_at( $data['expires_at'] ?? null ),
				'fallback_offer_id'    => $this->sanitize_fallback_offer_id( $data['fallback_offer_id'] ?? null ),
				'created_at'           => $now,
				'updated_at'           => $now,
			),
			// wpdb writes NULL for null values regardless of the format given.
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d' )
		);

		return $result ? $this->wpdb->insert_id : false;
	}

	/**
	 * Normalize an injection mode to ai_only, fallback_only, or hybrid (default).
	 *
	 * @param mixed $mode Raw mode.
	 * @return string
	 */
	private function sanitize_injection_mode( $mode ) {
		$mode = sanitize_key( (string) $mode );
		return in_array( $mode, array( 'ai_only', 'fallback_only', 'hybrid' ), true ) ? $mode : 'hybrid';
	}

	/**
	 * Update an existing affiliate link mapping.
	 *
	 * @param int   $id   Row ID.
	 * @param array $data Fields to update (same keys as insert).
	 * @return int|false Rows updated or false on failure.
	 */
	public function update( $id, array $data ) {
		$update = array( 'updated_at' => AIPS_DateTime::now()->timestamp() );
		$format = array( '%d' );

		$map = array(
			'tag'                => array( 'sanitize_text_field', '%s' ),
			'label'              => array( 'sanitize_text_field', '%s' ),
			'affiliate_url'      => array( 'esc_url_raw', '%s' ),
			'cta_html'           => array( 'wp_kses_post', '%s' ),
			'cta_heading'        => array( 'sanitize_text_field', '%s' ),
			'cta_match_text'     => array( 'sanitize_text_field', '%s' ),
			'keywords'           => array( 'sanitize_text_field', '%s' ),
			'prompt_guidance'    => array( 'sanitize_textarea_field', '%s' ),
		);

		if ( array_key_exists( 'category_ids', $data ) ) {
			$update['category_ids'] = is_array( $data['category_ids'] ) ? (string) wp_json_encode( array_map( 'absint', $data['category_ids'] ) ) : sanitize_text_field( $data['category_ids'] );
			$format[]               = '%s';
		}

		foreach ( $map as $key => $def ) {
			if ( array_key_exists( $key, $data ) ) {
				$update[ $key ] = call_user_func( $def[0], $data[ $key ] );
				$format[]       = $def[1];
			}
		}

		if ( array_key_exists( 'enabled', $data ) ) {
			$update['enabled'] = (int) (bool) $data['enabled'];
			$format[]          = '%d';
		}

		if ( array_key_exists( 'is_global_fallback', $data ) ) {
			$update['is_global_fallback'] = (int) (bool) $data['is_global_fallback'];
			$format[]                     = '%d';
		}

		foreach ( array( 'promo_code', 'preferred_anchors', 'injection_mode', 'cloak_slug' ) as $v2_field ) {
			if ( array_key_exists( $v2_field, $data ) ) {
				if ( 'cloak_slug' === $v2_field ) {
					$update[ $v2_field ] = sanitize_title( $data[ $v2_field ] );
				} elseif ( 'injection_mode' === $v2_field ) {
					$update[ $v2_field ] = $this->sanitize_injection_mode( $data[ $v2_field ] );
				} else {
					$update[ $v2_field ] = sanitize_text_field( $data[ $v2_field ] );
				}
				$format[] = '%s';
			}
		}

		if ( array_key_exists( 'cta_position', $data ) ) {
			$update['cta_position'] = $this->sanitize_position( $data['cta_position'] );
			$format[]               = '%s';
		}

		// Offer expiry (issue #2480). Null or '' clears; an unparseable value is
		// ignored rather than silently clearing a saved expiry.
		if ( array_key_exists( 'expires_at', $data ) ) {
			$expires_at = $this->sanitize_expires_at( $data['expires_at'] );
			if ( null !== $expires_at || null === $data['expires_at'] || '' === $data['expires_at'] ) {
				$update['expires_at'] = $expires_at;
				$format[]             = '%s';
			}
		}

		if ( array_key_exists( 'fallback_offer_id', $data ) ) {
			$fallback_id = $this->sanitize_fallback_offer_id( $data['fallback_offer_id'] );
			if ( null !== $fallback_id && absint( $id ) === $fallback_id ) {
				$fallback_id = null; // An offer can never be its own fallback.
			}
			$update['fallback_offer_id'] = $fallback_id;
			$format[]                    = '%d';
		}

		if ( array_key_exists( 'cta_max_insertions', $data ) ) {
			$update['cta_max_insertions'] = max( 1, absint( $data['cta_max_insertions'] ) );
			$format[]                     = '%d';
		}

		if ( array_key_exists( 'use_ai_injection', $data ) ) {
			$update['use_ai_injection'] = (int) (bool) $data['use_ai_injection'];
			$format[]                   = '%d';
		}

		return $this->wpdb->update(
			$this->table,
			$update,
			array( 'id' => absint( $id ) ),
			$format,
			array( '%d' )
		);
	}

	/**
	 * Toggle the enabled state of a mapping.
	 *
	 * @param int  $id      Row ID.
	 * @param bool $enabled New state.
	 * @return int|false
	 */
	public function set_enabled( $id, $enabled ) {
		return $this->wpdb->update(
			$this->table,
			array(
				'enabled'    => (int) (bool) $enabled,
				'updated_at' => AIPS_DateTime::now()->timestamp(),
			),
			array( 'id' => absint( $id ) ),
			array( '%d', '%d' ),
			array( '%d' )
		);
	}

	/**
	 * Delete a mapping by ID.
	 *
	 * @param int $id Row ID.
	 * @return int|false
	 */
	public function delete( $id ) {
		return $this->wpdb->delete(
			$this->table,
			array( 'id' => absint( $id ) ),
			array( '%d' )
		);
	}

	/**
	 * Delete all mappings.
	 *
	 * @return int|false
	 */
	public function delete_all() {
		return $this->wpdb->query( "DELETE FROM {$this->table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Get all enabled, non-expired global fallback mappings.
	 *
	 * @param int|null $now_ts Optional Unix timestamp (UTC) used as "now".
	 * @return object[]
	 */
	public function get_enabled_fallbacks( $now_ts = null ) {
		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE enabled = 1 AND is_global_fallback = 1 AND ( expires_at IS NULL OR expires_at > %s ) ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$this->now_mysql( $now_ts )
			)
		);
	}

	/**
	 * Find enabled, non-expired affiliate offers matching topic keywords,
	 * category, or tags.
	 *
	 * @param string          $topic        Post topic or title string.
	 * @param int|string|null $category_id  Category ID or comma-separated category IDs.
	 * @param array           $tags         Array of tag names or comma-separated tags.
	 * @param int|null        $now_ts       Optional Unix timestamp (UTC) used as "now".
	 * @return object[] Array of matched affiliate offer rows.
	 */
	public function find_matching_offers( $topic = '', $category_id = null, array $tags = array(), $now_ts = null ) {
		$all_enabled = $this->get_all_active( $now_ts );
		if ( empty( $all_enabled ) ) {
			return array();
		}

		if ( is_array( $topic ) ) {
			$tags  = array_merge( $tags, $topic );
			$topic = '';
		}

		$normalized_tags = array_map( 'strtolower', array_filter( array_map( 'trim', $tags ) ) );
		$topic_lower     = strtolower( (string) $topic );
		$cat_list        = array();

		if ( ! empty( $category_id ) ) {
			if ( is_array( $category_id ) ) {
				$cat_list = array_filter( array_map( 'strval', array_map( 'absint', $category_id ) ) );
			} else {
				$decoded_input = json_decode( (string) $category_id, true );
				if ( is_array( $decoded_input ) ) {
					$cat_list = array_filter( array_map( 'strval', array_map( 'absint', $decoded_input ) ) );
				} else {
					$cat_list = array_filter( array_map( 'trim', explode( ',', (string) $category_id ) ) );
				}
			}
		}

		$matches = array();

		foreach ( $all_enabled as $mapping ) {
			$score = 0;

			// 1. Tag matching.
			if ( ! empty( $mapping->tag ) && ! empty( $normalized_tags ) ) {
				if ( in_array( strtolower( trim( $mapping->tag ) ), $normalized_tags, true ) ) {
					$score += 10;
				}
			}

			// 2. Keyword matching against topic / title.
			if ( ! empty( $mapping->keywords ) && ! empty( $topic_lower ) ) {
				$keywords = array_filter( array_map( 'trim', explode( ',', strtolower( $mapping->keywords ) ) ) );
				foreach ( $keywords as $kw ) {
					if ( '' !== $kw && preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $kw, '/' ) . '(?![\p{L}\p{N}])/u', $topic_lower ) ) {
						$score += 5;
						break;
					}
				}
			}

			// 3. Category matching.
			if ( ! empty( $mapping->category_ids ) && ! empty( $cat_list ) ) {
				$decoded = json_decode( (string) $mapping->category_ids, true );
				if ( is_array( $decoded ) ) {
					$mapping_cats = array_map( 'strval', $decoded );
				} else {
					$mapping_cats = array_filter( array_map( 'trim', explode( ',', (string) $mapping->category_ids ) ) );
				}
				$string_cat_list = array_map( 'strval', $cat_list );
				if ( ! empty( array_intersect( $mapping_cats, $string_cat_list ) ) ) {
					$score += 3;
				}
			}

			if ( $score > 0 ) {
				$mapping->_match_score = $score;
				$matches[] = $mapping;
			}
		}

		usort( $matches, static function ( $a, $b ) {
			return ( $b->_match_score ?? 0 ) <=> ( $a->_match_score ?? 0 );
		} );

		return $matches;
	}

	/**
	 * Count posts that contain a specific URL.
	 *
	 * Checks both aips_link_index (if populated) and post_content.
	 *
	 * @param string $url Target affiliate URL.
	 * @return int Number of matching posts.
	 */
	public function count_posts_with_url( $url ) {
		$url = trim( (string) $url );
		if ( empty( $url ) ) {
			return 0;
		}

		$link_index_table = $this->wpdb->prefix . 'aips_link_index';
		$count            = 0;

		$like = '%' . $this->wpdb->esc_like( $url ) . '%';
		if ( $this->wpdb->get_var( $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $link_index_table ) ) === $link_index_table ) {
			return (int) $this->wpdb->get_var(
				$this->wpdb->prepare(
					"SELECT COUNT(DISTINCT p.ID) FROM {$this->wpdb->posts} p
					 LEFT JOIN {$link_index_table} li ON p.ID = li.source_post_id AND li.url_hash = %s AND li.target_url = %s
					 WHERE p.post_status IN ('publish', 'draft', 'future') AND (li.id IS NOT NULL OR p.post_content LIKE %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					md5( $url ),
					$url,
					$like
				)
			);
		}

		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(ID) FROM {$this->wpdb->posts} WHERE post_status IN ('publish', 'draft', 'future') AND post_content LIKE %s",
				$like
			)
		);
	}

	/**
	 * Get posts that contain a specific URL.
	 *
	 * @param string $url   Target affiliate URL.
	 * @param int    $limit Maximum posts to return.
	 * @param int    $offset Pagination offset.
	 * @return object[] Array of post objects with ID, post_title, post_status, post_date.
	 */
	public function get_posts_with_url( $url, $limit = 50, $offset = 0 ) {
		$url = trim( (string) $url );
		if ( empty( $url ) ) {
			return array();
		}

		$link_index_table = $this->wpdb->prefix . 'aips_link_index';

		if ( $this->wpdb->get_var( $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $link_index_table ) ) === $link_index_table ) {
			$posts = $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT p.ID, p.post_title, p.post_status, p.post_date
					 FROM {$this->wpdb->posts} p
					 INNER JOIN {$link_index_table} li ON p.ID = li.source_post_id
					 WHERE li.target_url = %s
					 GROUP BY p.ID
					 ORDER BY p.post_date DESC
					 LIMIT %d OFFSET %d",
					$url,
					absint( $limit ),
					absint( $offset )
				)
			);

			if ( ! empty( $posts ) ) {
				return $posts;
			}
		}

		$like = '%' . $this->wpdb->esc_like( $url ) . '%';
		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT ID, post_title, post_status, post_date
				 FROM {$this->wpdb->posts}
				 WHERE post_status IN ('publish', 'draft', 'future') AND post_content LIKE %s
				 ORDER BY post_date DESC
				 LIMIT %d OFFSET %d",
				$like,
				absint( $limit ),
				absint( $offset )
			)
		);
	}

	/**
	 * Get all posts that have a given offer ID recorded in `_aips_affiliate_injected`.
	 *
	 * @param int $offer_id Offer ID.
	 * @return array
	 */
	public function get_posts_by_offer_id( $offer_id ) {
		$offer_id = absint( $offer_id );
		if ( ! $offer_id ) {
			return array();
		}

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_status, p.post_date, pm.meta_value
				 FROM {$this->wpdb->posts} p
				 INNER JOIN {$this->wpdb->postmeta} pm ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s
				   AND p.post_status IN ('publish', 'draft', 'future')
				 ORDER BY p.post_date DESC",
				'_aips_affiliate_injected'
			)
		);

		$matched = array();
		foreach ( $rows as $row ) {
			$ids = maybe_unserialize( $row->meta_value );
			if ( is_array( $ids ) && in_array( $offer_id, array_map( 'absint', $ids ), true ) ) {
				$matched[] = array(
					'ID'          => (int) $row->ID,
					'post_title'  => $row->post_title,
					'post_status' => $row->post_status,
					'post_date'   => $row->post_date,
				);
			}
		}

		return $matched;
	}

	/**
	 * Get a bounded, paginated page of posts that have a given offer ID
	 * recorded in `_aips_affiliate_injected`, for the admin "Associated
	 * Posts" modal. Unlike get_posts_by_offer_id(), which intentionally
	 * returns every match so offer-replacement operations stay complete,
	 * this narrows the SQL scan with an exact serialized-int LIKE match
	 * before paging, so the admin UI never loads every injected post on
	 * the site to show one offer's associations.
	 *
	 * @param int $offer_id Offer ID.
	 * @param int $per_page Results per page.
	 * @param int $page     1-based page number.
	 * @return array{ID:int,post_title:string,post_status:string,post_date:string}[]
	 */
	public function get_posts_by_offer_id_paginated( $offer_id, $per_page = 20, $page = 1 ) {
		$offer_id = absint( $offer_id );
		if ( ! $offer_id ) {
			return array();
		}

		$per_page = max( 1, min( 100, absint( $per_page ) ) );
		$page     = max( 1, absint( $page ) );
		$offset   = ( $page - 1 ) * $per_page;

		// A serialized PHP array stores each int element as "i:<value>;", so this
		// exact fragment cannot false-match a different offer ID (e.g. offer 12
		// cannot match "i:123;": the character after "12" is "3", not ";").
		$like = '%i:' . $offer_id . ';%';

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_status, p.post_date
				 FROM {$this->wpdb->posts} p
				 INNER JOIN {$this->wpdb->postmeta} pm ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s
				   AND p.post_status IN ('publish', 'draft', 'future')
				   AND pm.meta_value LIKE %s
				 ORDER BY p.post_date DESC
				 LIMIT %d OFFSET %d",
				'_aips_affiliate_injected',
				$like,
				$per_page,
				$offset
			)
		);

		$matched = array();
		foreach ( $rows as $row ) {
			$matched[] = array(
				'ID'          => (int) $row->ID,
				'post_title'  => $row->post_title,
				'post_status' => $row->post_status,
				'post_date'   => $row->post_date,
				'edit_link'   => (string) get_edit_post_link( (int) $row->ID, 'raw' ),
				'view_link'   => (string) get_permalink( (int) $row->ID ),
			);
		}

		return $matched;
	}

	/**
	 * Count of posts matching get_posts_by_offer_id_paginated()'s filter, for
	 * the admin "Associated Posts" modal's pagination controls.
	 *
	 * @param int $offer_id Offer ID.
	 * @return int
	 */
	public function count_posts_by_offer_id( $offer_id ) {
		$offer_id = absint( $offer_id );
		if ( ! $offer_id ) {
			return 0;
		}

		$like = '%i:' . $offer_id . ';%';

		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*)
				 FROM {$this->wpdb->posts} p
				 INNER JOIN {$this->wpdb->postmeta} pm ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s
				   AND p.post_status IN ('publish', 'draft', 'future')
				   AND pm.meta_value LIKE %s",
				'_aips_affiliate_injected',
				$like
			)
		);
	}

	/**
	 * Find posts whose `_aips_affiliate_injected` meta references non-existent/deleted offer IDs.
	 *
	 * @return array
	 */
	public function find_orphaned_injected_posts() {
		$existing_ids = array_map( 'absint', (array) $this->wpdb->get_col( "SELECT id FROM {$this->table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing_map = array_flip( $existing_ids );

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_status, pm.meta_value
				 FROM {$this->wpdb->posts} p
				 INNER JOIN {$this->wpdb->postmeta} pm ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s
				   AND p.post_status IN ('publish', 'draft', 'future')",
				'_aips_affiliate_injected'
			)
		);

		$orphans = array();
		foreach ( $rows as $row ) {
			$ids         = maybe_unserialize( $row->meta_value );
			$missing_ids = array();
			if ( is_array( $ids ) ) {
				foreach ( $ids as $oid ) {
					$oid = absint( $oid );
					if ( $oid > 0 && ! isset( $existing_map[ $oid ] ) ) {
						$missing_ids[] = $oid;
					}
				}
			}
			if ( ! empty( $missing_ids ) ) {
				$orphans[] = array(
					'ID'                => (int) $row->ID,
					'post_title'        => $row->post_title,
					'post_status'       => $row->post_status,
					'missing_offer_ids' => $missing_ids,
				);
			}
		}

		return $orphans;
	}

	/**
	 * Get a bounded page of published posts carrying an `offer_expires_at`
	 * deal expiry that has not been processed yet, for the deal expiration
	 * cron (issue #2480).
	 *
	 * Posts already marked with `$processed_meta_key` are skipped, so repeat
	 * runs are idempotent. Purely numeric expiries (Unix timestamps) that are
	 * still in the future are filtered out in SQL; any other value (a date
	 * string) is returned so the caller can parse it in PHP, because its
	 * timezone handling cannot be expressed reliably in SQL.
	 *
	 * @param int    $after_id           Return posts with an ID greater than this (cursor).
	 * @param int    $limit              Maximum rows to return (1-500).
	 * @param int    $now_ts             Current Unix timestamp (UTC).
	 * @param string $expires_meta_key   Meta key holding the expiry.
	 * @param string $processed_meta_key Meta key marking a processed post.
	 * @return array<int,array{post_id:int,expires_at:string}> Rows ordered by post ID.
	 */
	public function get_offer_expiry_candidates( $after_id, $limit, $now_ts, $expires_meta_key = 'offer_expires_at', $processed_meta_key = '_aips_offer_expired_at' ) {
		$limit = max( 1, min( 500, absint( $limit ) ) );

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT p.ID AS post_id, pm.meta_value AS expires_at
				 FROM {$this->wpdb->posts} p
				 INNER JOIN {$this->wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
				 LEFT JOIN {$this->wpdb->postmeta} done ON p.ID = done.post_id AND done.meta_key = %s
				 WHERE p.ID > %d
				   AND p.post_status = 'publish'
				   AND done.meta_id IS NULL
				   AND pm.meta_value <> ''
				   AND ( pm.meta_value NOT REGEXP '^[0-9]+$' OR CAST( pm.meta_value AS UNSIGNED ) <= %d )
				 ORDER BY p.ID ASC
				 LIMIT %d",
				(string) $expires_meta_key,
				(string) $processed_meta_key,
				absint( $after_id ),
				(int) $now_ts,
				$limit
			)
		);

		$candidates = array();
		foreach ( (array) $rows as $row ) {
			$candidates[] = array(
				'post_id'    => (int) $row->post_id,
				'expires_at' => (string) $row->expires_at,
			);
		}

		return $candidates;
	}

	/**
	 * Get a bounded page of offers whose `expires_at` is at or before now, for
	 * the offer expiration cron (issue #2480). Disabled offers are included:
	 * links to them may still sit in published content.
	 *
	 * @param int $after_id Return offers with an ID greater than this (cursor).
	 * @param int $limit    Maximum rows to return (1-500).
	 * @param int $now_ts   Current Unix timestamp (UTC).
	 * @return object[] Offer rows ordered by ID.
	 */
	public function get_expired_offers( $after_id, $limit, $now_ts ) {
		$limit = max( 1, min( 500, absint( $limit ) ) );

		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table}
				 WHERE id > %d
				   AND expires_at IS NOT NULL
				   AND expires_at <= %s
				 ORDER BY id ASC
				 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				absint( $after_id ),
				$this->now_mysql( $now_ts ),
				$limit
			)
		);
	}

	/**
	 * Get a bounded page of posts (published, draft or scheduled) whose
	 * `_aips_affiliate_injected` meta records the given offer, ordered by post
	 * ID for cursor-based batching by the offer expiration job.
	 *
	 * Uses the same exact serialized-int LIKE fragment as
	 * get_posts_by_offer_id_paginated(), then confirms the match in PHP. The
	 * page also reports how many rows the LIKE matched and the last post ID it
	 * read: the caller advances its cursor and decides whether more rows follow
	 * from those, because a row the PHP check drops (for example an array key
	 * that looks like the offer ID) must not end the walk early.
	 *
	 * @param int $offer_id Offer ID.
	 * @param int $after_id Return posts with an ID greater than this (cursor).
	 * @param int $limit    Maximum rows to read (1-500).
	 * @return array{ids:int[],last_id:int,rows:int} Confirmed post IDs, the last
	 *                                               post ID read, rows read.
	 */
	public function get_post_page_by_offer_after( $offer_id, $after_id, $limit ) {
		$page     = array(
			'ids'     => array(),
			'last_id' => absint( $after_id ),
			'rows'    => 0,
		);
		$offer_id = absint( $offer_id );
		if ( ! $offer_id ) {
			return $page;
		}

		$limit = max( 1, min( 500, absint( $limit ) ) );
		$like  = '%i:' . $offer_id . ';%';

		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT p.ID, pm.meta_value
				 FROM {$this->wpdb->posts} p
				 INNER JOIN {$this->wpdb->postmeta} pm ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s
				   AND p.ID > %d
				   AND p.post_status IN ('publish', 'draft', 'future')
				   AND pm.meta_value LIKE %s
				 ORDER BY p.ID ASC
				 LIMIT %d",
				'_aips_affiliate_injected',
				absint( $after_id ),
				$like,
				$limit
			)
		);

		foreach ( $rows as $row ) {
			$page['last_id'] = max( $page['last_id'], (int) $row->ID );
			$injected        = maybe_unserialize( $row->meta_value );
			if ( is_array( $injected ) && in_array( $offer_id, array_map( 'absint', $injected ), true ) ) {
				$page['ids'][] = (int) $row->ID;
			}
		}

		$page['rows'] = count( $rows );
		$page['ids']  = array_values( array_unique( $page['ids'] ) );

		return $page;
	}

	/**
	 * Count the posts (published, draft or scheduled) whose
	 * `_aips_affiliate_injected` meta matches the offer's serialized-int LIKE
	 * fragment. This is the number of rows get_post_page_by_offer_after() reads
	 * for the offer, used to size the offer expiration job.
	 *
	 * @param int $offer_id Offer ID.
	 * @return int
	 */
	public function count_posts_by_offer( $offer_id ) {
		$offer_id = absint( $offer_id );
		if ( ! $offer_id ) {
			return 0;
		}

		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*)
				 FROM {$this->wpdb->posts} p
				 INNER JOIN {$this->wpdb->postmeta} pm ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s
				   AND p.post_status IN ('publish', 'draft', 'future')
				   AND pm.meta_value LIKE %s",
				'_aips_affiliate_injected',
				'%i:' . $offer_id . ';%'
			)
		);
	}

	/**
	 * Record that the offer expiration job finished walking an expired offer's
	 * posts. The signature covers the offer's expiry and resolved fallback, so
	 * the offer is walked again only when one of those changes.
	 *
	 * @param int    $offer_id  Offer ID.
	 * @param string $signature Sweep signature (md5 hex), or '' to clear it.
	 * @return bool
	 */
	public function mark_offer_expiry_swept( $offer_id, $signature ) {
		$signature = preg_replace( '/[^a-f0-9]/', '', strtolower( (string) $signature ) );

		$result = $this->wpdb->update(
			$this->table,
			array( 'expiry_swept_sig' => '' === $signature ? null : substr( $signature, 0, 32 ) ),
			array( 'id' => absint( $offer_id ) ),
			array( '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * UTC MySQL datetime string for "now" (or the given timestamp).
	 *
	 * Comparisons use a PHP-computed UTC value rather than SQL NOW(), whose
	 * result depends on the MySQL session time zone.
	 *
	 * @param int|null $now_ts Unix timestamp (UTC) or null for the current time.
	 * @return string 'Y-m-d H:i:s'
	 */
	private function now_mysql( $now_ts = null ) {
		$ts = null === $now_ts ? AIPS_DateTime::now()->timestamp() : (int) $now_ts;
		return AIPS_DateTime::fromTimestamp( $ts )->toMysql();
	}

	/**
	 * Normalize a stored offer expiry: a valid UTC 'Y-m-d H:i:s' string, or
	 * null for empty/invalid input. Timezone conversion and user-facing
	 * validation happen in AIPS_Affiliate_Links_Service::normalize_expiry_input().
	 *
	 * @param mixed $value Raw value.
	 * @return string|null
	 */
	private function sanitize_expires_at( $value ) {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}

		$date = AIPS_DateTime::fromMysqlOrNull( $value );
		return ( $date && $date->toMysql() === $value ) ? $value : null;
	}

	/**
	 * Normalize a fallback offer ID: a positive int, or null.
	 *
	 * @param mixed $value Raw value.
	 * @return int|null
	 */
	private function sanitize_fallback_offer_id( $value ) {
		$id = is_scalar( $value ) ? absint( $value ) : 0;
		return $id > 0 ? $id : null;
	}

	/**
	 * Sanitize CTA position, falling back to 'append'.
	 *
	 * @param string $position Raw position value.
	 * @return string
	 */
	private function sanitize_position( $position ) {
		return in_array( $position, self::VALID_POSITIONS, true ) ? $position : 'append';
	}
}

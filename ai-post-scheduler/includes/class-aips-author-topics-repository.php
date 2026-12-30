<?php
/**
 * Author Topics Repository
 *
 * Database abstraction layer for author topic operations.
 * Provides a clean interface for CRUD operations on the author_topics table.
 *
 * @package AI_Post_Scheduler
 * @since 1.8.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

if (!trait_exists('AIPS_Cacheable_Repository')) {
	require_once __DIR__ . '/trait-aips-cacheable-repository.php';
}

/**
 * Class AIPS_Author_Topics_Repository
 *
 * Repository pattern implementation for author topic data access.
 * Encapsulates all database operations related to author topics.
 */
class AIPS_Author_Topics_Repository {
	use AIPS_Cacheable_Repository;
	
	/**
	 * @var string The author_topics table name (with prefix)
	 */
	private $table_name;
	
	/**
	 * @var wpdb WordPress database abstraction object
	 */
	private $wpdb;
	
	/**
	 * Initialize the repository.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;
		$this->table_name = $wpdb->prefix . 'aips_author_topics';
	}
	
	/**
	 * Get all topics for an author.
	 *
	 * @param int $author_id Author ID.
	 * @param string $status Optional. Filter by status (pending, approved, rejected). Default null (all).
	 * @return array Array of topic objects.
	 */
	public function get_by_author($author_id, $status = null) {
		return $this->cache_read(
			'author_topics.get_by_author',
			array(
				'author_id' => absint( $author_id ),
				'status'    => null !== $status ? (string) $status : '',
			),
			function() use ( $author_id, $status ) {
				if ($status) {
					return $this->wpdb->get_results($this->wpdb->prepare(
						"SELECT * FROM {$this->table_name} WHERE author_id = %d AND status = %s ORDER BY generated_at DESC",
						$author_id,
						$status
					));
				}
				return $this->wpdb->get_results($this->wpdb->prepare(
					"SELECT * FROM {$this->table_name} WHERE author_id = %d ORDER BY generated_at DESC",
					$author_id
				));
			}
		);
	}
	
	/**
	 * SQL predicate: topic alias `t` has at least one generated post.
	 *
	 * Single definition of "has a generated post" shared by the bucket list
	 * and the bucket counts so tabs and counts cannot drift apart.
	 *
	 * @return string
	 */
	private function generated_post_exists_sql() {
		$logs_table = $this->wpdb->prefix . 'aips_author_topic_logs';

		return "EXISTS (SELECT 1 FROM {$logs_table} l WHERE l.author_topic_id = t.id AND l.action = 'post_generated' AND l.post_id IS NOT NULL)";
	}

	/**
	 * Invalidate cached topic reads after a change made outside this repository
	 * (e.g. a post_generated log row, which moves a topic between buckets).
	 *
	 * @param int $topic_id  Topic ID.
	 * @param int $author_id Owning author ID.
	 * @return void
	 */
	public function invalidate_topic_cache($topic_id, $author_id) {
		$this->invalidate_author_topic_cache_by_id( $topic_id, 'author_topic_post_generated', $author_id );
	}

	/**
	 * Get an author's topics for one mutually exclusive status bucket.
	 *
	 * Buckets match get_status_counts(): approved topics that already have a
	 * generated post belong to 'posts_generated', not 'approved'.
	 *
	 * @param int    $author_id Author ID.
	 * @param string $bucket    One of pending, approved, rejected, posts_generated, needs_attention.
	 * @return array Array of topic objects, newest first.
	 */
	public function get_by_author_bucket($author_id, $bucket) {
		$bucket = (string) $bucket;
		if (!in_array($bucket, array('pending', 'approved', 'rejected', 'posts_generated', 'needs_attention'), true)) {
			return array();
		}

		return $this->cache_read(
			'author_topics.get_by_author_bucket',
			array(
				'author_id' => absint( $author_id ),
				'bucket'    => $bucket,
			),
			function() use ( $author_id, $bucket ) {
				$has_post = $this->generated_post_exists_sql();

				if ('posts_generated' === $bucket) {
					$condition = "t.status = 'approved' AND {$has_post}";
				} elseif ('approved' === $bucket) {
					$condition = "t.status = 'approved' AND NOT {$has_post}";
				} else {
					$condition = $this->wpdb->prepare('t.status = %s', $bucket);
				}

				return $this->wpdb->get_results($this->wpdb->prepare(
					"SELECT t.* FROM {$this->table_name} t WHERE t.author_id = %d AND {$condition} ORDER BY t.generated_at DESC",
					$author_id
				));
			}
		);
	}

	/**
	 * Get a single topic by ID.
	 *
	 * @param int      $id        Topic ID.
	 * @param int|null $author_id Optional. When the caller already knows the owning author ID,
	 *                            supply it here so the per-author cache tag is included in the
	 *                            key, enabling targeted invalidation without a global flush.
	 * @return object|null Topic object or null if not found.
	 */
	public function get_by_id($id, $author_id = null) {
		$id        = absint( $id );
		$author_id = ($author_id !== null && absint( $author_id ) > 0) ? absint( $author_id ) : null;
		$args      = array( 'topic_id' => $id );
		if ($author_id !== null) {
			$args['author_id'] = $author_id;
		}

		return $this->cache_read(
			'author_topics.get_by_id',
			$args,
			function() use ( $id ) {
				return $this->wpdb->get_row($this->wpdb->prepare(
					"SELECT * FROM {$this->table_name} WHERE id = %d",
					$id
				));
			}
		);
	}
	
	/**
	 * Create a new topic.
	 *
	 * @param array $data Topic data.
	 * @return int|false The ID of the created topic or false on failure.
	 */
	public function create($data) {
		if (!isset($data['generated_at'])) {
			$data['generated_at'] = AIPS_DateTime::now()->timestamp();
		}

		$result = $this->wpdb->insert($this->table_name, $data);
		// Read insert_id before cache invalidation: invalidation can write
		// to other tables (cache, cache index), which overwrites it.
		$insert_id = $result ? (int) $this->wpdb->insert_id : 0;
		if ( $result ) {
			$this->invalidate_cache_domain(
				'author_topic',
				array(
					'author_id' => isset( $data['author_id'] ) ? absint( $data['author_id'] ) : 0,
					'topic_id'  => $insert_id,
				),
				'author_topic_created'
			);
		}
		return $result ? $insert_id : false;
	}
	
	/**
	 * Create multiple topics at once.
	 *
	 * @param array $topics Array of topic data arrays.
	 * @return bool True on success, false on failure.
	 */
	public function create_bulk($topics) {
		if (empty($topics)) {
			return false;
		}

		$values = array();
		$placeholders = array();

		foreach ($topics as $topic) {
			// Validate required fields before including in bulk insert.
			if (
				!isset($topic['author_id']) ||
				!isset($topic['topic_title']) ||
				!$topic['author_id'] ||
				$topic['author_id'] <= 0 ||
				'' === trim((string) $topic['topic_title'])
			) {
				// Skip topics that are missing required fields.
				continue;
			}

			array_push(
				$values,
				(int) $topic['author_id'],
				$topic['topic_title'],
				isset($topic['topic_prompt']) ? $topic['topic_prompt'] : '',
				isset($topic['status']) ? $topic['status'] : 'pending',
				isset($topic['score']) ? (int) $topic['score'] : 50,
				isset($topic['metadata']) ? $topic['metadata'] : '',
				isset($topic['generated_at']) ? absint($topic['generated_at']) : AIPS_DateTime::now()->timestamp()
			);
			$placeholders[] = "(%d, %s, %s, %s, %d, %s, %d)";
		}

		// If no valid topics remain after validation, do not attempt the insert.
		if (empty($placeholders)) {
			return false;
		}
		$sql = "INSERT INTO {$this->table_name} (author_id, topic_title, topic_prompt, status, score, metadata, generated_at) VALUES ";
		$sql .= implode(', ', $placeholders);

		$query = $this->wpdb->prepare($sql, $values);

		$result = $this->wpdb->query($query) !== false;
		if ( $result ) {
			$author_ids = array();
			foreach ( $topics as $topic ) {
				if (isset( $topic['author_id'] ) && absint( $topic['author_id'] ) > 0) {
					$author_ids[] = absint( $topic['author_id'] );
				}
			}

			foreach ( array_unique( $author_ids ) as $author_id ) {
				$this->invalidate_cache_domain(
					'author_topic',
					array(
						'author_id' => $author_id,
					),
					'author_topic_bulk_created'
				);
			}
		}

		return $result;
	}

	/**
	 * Get latest topics for an author.
	 *
	 * This method can optionally be constrained to topics generated after a
	 * specific timestamp or to a specific set of topic titles. This allows
	 * callers (e.g. bulk insert operations) to reliably retrieve only the
	 * topics created in a particular batch, even in concurrent environments.
	 *
	 * @param int        $author_id        Author ID.
	 * @param int        $limit            Number of topics to retrieve.
	 * @param int|null   $generated_after  Optional. Timestamp used as a lower bound
	 *                                     for generated_at. Default null.
	 * @param array|null $titles           Optional. Array of topic_title strings
	 *                                     to limit results to. If provided and not
	 *                                     empty, this takes precedence over
	 *                                     $generated_after. Default null.
	 * @return array Array of topic objects.
	 */
	public function get_latest_by_author( $author_id, $limit, $generated_after = null, $titles = null ) {
		$query   = "SELECT * FROM {$this->table_name} WHERE author_id = %d";
		$params  = array( $author_id );

		// If specific titles are provided, restrict results to those titles.
		if ( is_array( $titles ) && ! empty( $titles ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $titles ), '%s' ) );
			$query       .= " AND topic_title IN ($placeholders)";
			$params       = array_merge( $params, $titles );
		} elseif ( null !== $generated_after ) {
			// Otherwise, if a lower-bound timestamp is provided, use it.
			$query   .= " AND generated_at >= %d";
			$params[] = absint($generated_after);
		}

		$query   .= " ORDER BY id DESC LIMIT %d";
		$params[] = (int) $limit;

		return $this->wpdb->get_results( $this->wpdb->prepare( $query, $params ) );
	}
	
	/**
	 * Get an author's oldest pending topics, for re-running auto-approval.
	 *
	 * Uncached on purpose: the caller changes these rows straight away.
	 *
	 * @param int $author_id Author ID.
	 * @param int $limit Maximum rows to return.
	 * @return array Array of topic objects (oldest first).
	 */
	public function get_pending_for_approval_recheck($author_id, $limit) {
		return (array) $this->wpdb->get_results($this->wpdb->prepare(
			"SELECT id, author_id, topic_title, topic_prompt, status, score, metadata
			 FROM {$this->table_name}
			 WHERE author_id = %d
			   AND status = 'pending'
			   AND (
				metadata IS NULL
				OR metadata = ''
				OR JSON_VALID(metadata) = 0
				OR LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(metadata) THEN metadata ELSE '{}' END, '$.auto_approval_rule')), '')) IN ('', 'null', 'false', '0')
				OR JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(metadata) THEN metadata ELSE '{}' END, '$.auto_approval_reason')) = 'relevance_unavailable'
			   )
			 ORDER BY id ASC
			 LIMIT %d",
			absint($author_id),
			max(1, (int) $limit)
		));
	}

	/**
	 * Update a topic only while it is still pending.
	 *
	 * Used by automated decisions so a human review made in the meantime is
	 * never overwritten.
	 *
	 * @param int      $id        Topic ID.
	 * @param array    $data      Columns to update.
	 * @param int|null $author_id Optional known author ID; skips a lookup during cache invalidation.
	 * @return int|false Rows updated (0 when the topic is no longer pending), or false on error.
	 */
	public function update_if_pending($id, $data, $author_id = null) {
		$result = $this->wpdb->update(
			$this->table_name,
			$data,
			array('id' => absint($id), 'status' => 'pending'),
			null,
			array('%d', '%s')
		);

		if ($result) {
			$this->invalidate_author_topic_cache_by_id($id, 'author_topic_updated', $author_id);
		}

		return $result;
	}

	/**
	 * Update a topic.
	 *
	 * @param int $id Topic ID.
	 * @param array $data Topic data to update.
	 * @return int|false The number of rows updated, or false on error.
	 */
	public function update($id, $data) {
		$result = $this->wpdb->update(
			$this->table_name,
			$data,
			array('id' => $id),
			null,
			array('%d')
		);
		if ( false !== $result ) {
			$author_id_hint = isset( $data['author_id'] ) && absint( $data['author_id'] ) > 0 ? absint( $data['author_id'] ) : null;
			$this->invalidate_author_topic_cache_by_id( $id, 'author_topic_updated', $author_id_hint );
		}

		return $result;
	}
	
	/**
	 * Update status for multiple topics at once using a single query.
	 *
	 * Batches the UPDATE operation into a single SQL statement with `WHERE id IN (...)`
	 * to eliminate N+1 database queries during bulk approval or rejection.
	 *
	 * @param array       $ids     List of topic IDs to update.
	 * @param string      $status  New status value (e.g. 'approved', 'rejected').
	 * @param int|null    $user_id User ID performing the action, if applicable.
	 * @return int|false  Number of updated rows on success, or false on query failure.
	 */
	public function update_status_bulk($ids, $status, $user_id = null) {
		$sanitized_ids = array_values(array_unique(array_filter(array_map('absint', (array) $ids))));
		if (empty($sanitized_ids)) {
			return 0;
		}

		// Retrieve author IDs and topic IDs for targeted cache invalidation prior to UPDATE
		$placeholders = implode(',', array_fill(0, count($sanitized_ids), '%d'));
		$sql_authors = $this->wpdb->prepare(
			"SELECT id, author_id FROM {$this->table_name} WHERE id IN ($placeholders)",
			$sanitized_ids
		);
		$rows = $this->wpdb->get_results($sql_authors);

		$now = AIPS_DateTime::now()->timestamp();
		$bind_values = array($status, $now);

		$reset_clause = ('approved' === $status) ? ', attempts = 0, last_error = NULL, claimed_at = 0' : '';
		if ($user_id) {
			$update_sql = "UPDATE {$this->table_name} SET status = %s, reviewed_at = %d, reviewed_by = %d{$reset_clause} WHERE id IN ($placeholders)";
			$bind_values[] = (int) $user_id;
		} else {
			$update_sql = "UPDATE {$this->table_name} SET status = %s, reviewed_at = %d{$reset_clause} WHERE id IN ($placeholders)";
		}

		$bind_values = array_merge($bind_values, $sanitized_ids);
		$query = $this->wpdb->prepare($update_sql, $bind_values);

		$result = $this->wpdb->query($query);

		if (false !== $result && !empty($rows)) {
			foreach ($rows as $row) {
				$this->invalidate_author_topic_cache_by_id(
					(int) $row->id,
					'author_topic_bulk_status_updated',
					(int) $row->author_id
				);
			}
		}

		return $result;
	}

	/**
	 * Authors of the given topics.
	 *
	 * @param array $topic_ids Topic IDs.
	 * @return int[] Distinct author IDs.
	 */
	public function get_author_ids($topic_ids) {
		$ids = array_values(array_unique(array_filter(array_map('absint', (array) $topic_ids))));
		if (empty($ids)) {
			return array();
		}

		$placeholders = implode(',', array_fill(0, count($ids), '%d'));
		$found = $this->wpdb->get_col($this->wpdb->prepare(
			"SELECT DISTINCT author_id FROM {$this->table_name} WHERE id IN ($placeholders)",
			$ids
		));

		return array_map('intval', (array) $found);
	}

	/**
	 * Return the subset of the given topic IDs that exist, using one query.
	 *
	 * @param array $ids Topic IDs.
	 * @return int[] Existing topic IDs.
	 */
	public function get_existing_ids($ids) {
		$ids = array_values(array_unique(array_filter(array_map('absint', (array) $ids))));
		if (empty($ids)) {
			return array();
		}

		$placeholders = implode(',', array_fill(0, count($ids), '%d'));
		$found = $this->wpdb->get_col($this->wpdb->prepare(
			"SELECT id FROM {$this->table_name} WHERE id IN ($placeholders)",
			$ids
		));

		return array_map('intval', (array) $found);
	}

	/**
	 * Update topic status.
	 *
	 * @param int $id Topic ID.
	 * @param string $status New status.
	 * @param int $user_id User ID performing the action.
	 * @return int|false The number of rows updated, or false on error.
	 */
	public function update_status($id, $status, $user_id = null) {
		$data = array(
			'status' => $status,
			'reviewed_at' => AIPS_DateTime::now()->timestamp()
		);
		
		if ($user_id) {
			$data['reviewed_by'] = $user_id;
		}

		if ('approved' === $status) {
			$data['attempts']   = 0;
			$data['last_error'] = null;
			$data['claimed_at'] = 0;
		}
		
		return $this->update($id, $data);
	}
	
	/**
	 * Delete a topic.
	 *
	 * @param int $id Topic ID.
	 * @return int|false The number of rows deleted, or false on error.
	 */
	public function delete($id) {
		$context = $this->author_topic_context_by_id( $id );
		$result = $this->wpdb->delete(
			$this->table_name,
			array('id' => $id),
			array('%d')
		);
		if ( false !== $result ) {
			$this->invalidate_cache_domain(
				'author_topic',
				$context,
				'author_topic_deleted'
			);
		}

		return $result;
	}
	
	/**
	 * Delete all topics belonging to an author.
	 *
	 * @param int $author_id Author ID.
	 * @return int|false Number of rows deleted (0 if none matched), or false on failure.
	 */
	public function delete_by_author($author_id) {
		$result = $this->wpdb->delete(
			$this->table_name,
			array('author_id' => absint($author_id)),
			array('%d')
		);
		if ( false !== $result ) {
			$this->invalidate_cache_domain(
				'author_topic',
				array(
					'author_id' => absint( $author_id ),
				),
				'author_topic_deleted_by_author'
			);
		}

		return $result;
	}

	/**
	 * Atomically claim an approved topic for post generation.
	 *
	 * Prevents concurrent workers from generating posts for the same topic.
	 * Uses an atomic UPDATE with compare-and-swap semantics, ensuring that only
	 * one worker wins the claim.
	 *
	 * @param int  $topic_id         Topic ID.
	 * @param int  $claim_timeout    Claim timeout in seconds. Default 900 (15 minutes).
	 * @param bool $allow_regenerate Whether to allow claiming a topic that already generated a post (for regeneration). Default false.
	 * @return bool True if topic was claimed by this worker, false if already claimed or already generated.
	 */
	public function claim_topic_for_generation( int $topic_id, int $claim_timeout = 900, bool $allow_regenerate = false ): bool {
		$logs_table = $this->wpdb->prefix . 'aips_author_topic_logs';
		$now        = AIPS_DateTime::now()->timestamp();
		$cutoff     = $now - max( 60, $claim_timeout );

		if ( $allow_regenerate ) {
			$result = $this->wpdb->query(
				$this->wpdb->prepare(
					"UPDATE {$this->table_name}
					SET claimed_at = %d
					WHERE id = %d
					AND status = 'approved'
					AND (claimed_at = 0 OR claimed_at < %d)",
					$now,
					$topic_id,
					$cutoff
				)
			);
		} else {
			$result = $this->wpdb->query(
				$this->wpdb->prepare(
					"UPDATE {$this->table_name}
					SET claimed_at = %d
					WHERE id = %d
					AND status = 'approved'
					AND (claimed_at = 0 OR claimed_at < %d)
					AND NOT EXISTS (
						SELECT 1 FROM {$logs_table}
						WHERE author_topic_id = %d
						AND action = 'post_generated'
						AND post_id IS NOT NULL
					)",
					$now,
					$topic_id,
					$cutoff,
					$topic_id
				)
			);
		}

		if ( false !== $result && $result > 0 ) {
			$this->invalidate_cache_domain(
				'author_topic',
				$this->author_topic_context_by_id( $topic_id ),
				'author_topic_claimed'
			);
			return true;
		}

		return false;
	}

	/**
	 * Release the claim on a topic so it can be retried.
	 *
	 * Called when post generation fails or an exception is thrown.
	 *
	 * @param int $topic_id Topic ID.
	 * @return bool True on success, false on failure.
	 */
	public function release_topic_claim( int $topic_id ): bool {
		$result = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table_name}
				SET claimed_at = 0
				WHERE id = %d",
				$topic_id
			)
		);

		if ( false !== $result ) {
			$this->invalidate_cache_domain(
				'author_topic',
				$this->author_topic_context_by_id( $topic_id ),
				'author_topic_claim_released'
			);
			return true;
		}

		return false;
	}

	/**
	 * Record a non-systemic generation failure on an author topic.
	 *
	 * Increments `attempts`, records `last_error`, releases `claimed_at`, and
	 * transitions `status` to $terminal_status once `attempts >= $max_attempts`.
	 *
	 * @param int    $topic_id        Topic ID.
	 * @param string $error_message   Failure message.
	 * @param int    $max_attempts    Maximum attempts before marking terminal. Default 3.
	 * @param string $terminal_status Terminal status ('needs_attention' or 'failed').
	 * @return int New attempt count.
	 */
	public function record_generation_failure( int $topic_id, string $error_message, int $max_attempts = 3, string $terminal_status = 'needs_attention' ): int {
		$topic_id = absint( $topic_id );
		if ( $topic_id <= 0 ) {
			return 0;
		}

		$max_attempts              = max( 1, $max_attempts );
		$error_message             = AIPS_AI_Error_Classifier::redact_secrets( $error_message );
		$sanitized_terminal_status = sanitize_key( (string) apply_filters( 'aips_author_topic_terminal_status', $terminal_status, $topic_id ) );
		if ( '' === $sanitized_terminal_status ) {
			$sanitized_terminal_status = 'needs_attention';
		}

		$this->wpdb->query( $this->wpdb->prepare(
			"UPDATE {$this->table_name}
			SET attempts = attempts + 1,
				last_error = %s,
				claimed_at = 0
			WHERE id = %d",
			$error_message,
			$topic_id
		) );

		$attempts = (int) $this->wpdb->get_var( $this->wpdb->prepare(
			"SELECT attempts FROM {$this->table_name} WHERE id = %d",
			$topic_id
		) );

		if ( $attempts >= $max_attempts ) {
			$this->wpdb->update(
				$this->table_name,
				array( 'status' => $sanitized_terminal_status ),
				array( 'id' => $topic_id ),
				array( '%s' ),
				array( '%d' )
			);
		}

		$this->invalidate_cache_domain(
			'author_topic',
			$this->author_topic_context_by_id( $topic_id ),
			'author_topic_generation_failed'
		);

		return $attempts;
	}

	/**
	 * Get approved topics for an author (for post generation).
	 *
	 * @param int  $author_id        Author ID.
	 * @param int  $limit            Optional. Maximum number of topics to return. Default 1.
	 * @param int  $after_id         Optional. Return topics with ID greater than this value. Default 0.
	 * @param bool $prioritize_fresh Optional. Order lower-attempt topics first when $after_id is 0. Default true.
	 * @return array Array of approved topic objects.
	 */
	public function get_approved_for_generation($author_id, $limit = 1, $after_id = 0, $prioritize_fresh = true) {
		$logs_table    = $this->wpdb->prefix . 'aips_author_topic_logs';
		$claim_timeout = (int) apply_filters( 'aips_topic_claim_timeout_seconds', 900, null );
		$max_attempts  = max( 1, (int) apply_filters( 'aips_author_topic_max_attempts', 3 ) );
		$now           = AIPS_DateTime::now()->timestamp();
		$cutoff        = $now - max( 60, $claim_timeout );

		return $this->cache_read(
			'author_topics.get_approved_for_generation',
			array(
				'author_id'        => absint( $author_id ),
				'limit'            => (int) $limit,
				'after_id'         => (int) $after_id,
				'prioritize_fresh' => (bool) $prioritize_fresh,
			),
			function() use ( $author_id, $limit, $after_id, $prioritize_fresh, $logs_table, $cutoff, $max_attempts ) {
				if ($after_id > 0) {
					return $this->wpdb->get_results($this->wpdb->prepare(
						"SELECT t.* FROM {$this->table_name} t
						LEFT JOIN {$logs_table} l
							ON l.author_topic_id = t.id
							AND l.action = 'post_generated'
							AND l.post_id IS NOT NULL
						WHERE t.author_id = %d
						AND t.status = 'approved'
						AND t.attempts < %d
						AND l.id IS NULL
						AND (t.claimed_at = 0 OR t.claimed_at < %d)
						AND t.id > %d
						ORDER BY t.id ASC
						LIMIT %d",
						$author_id,
						$max_attempts,
						$cutoff,
						$after_id,
						$limit
					));
				}

				if ( ! $prioritize_fresh ) {
					return $this->wpdb->get_results($this->wpdb->prepare(
						"SELECT t.* FROM {$this->table_name} t
						LEFT JOIN {$logs_table} l
							ON l.author_topic_id = t.id
							AND l.action = 'post_generated'
							AND l.post_id IS NOT NULL
						WHERE t.author_id = %d
						AND t.status = 'approved'
						AND t.attempts < %d
						AND l.id IS NULL
						AND (t.claimed_at = 0 OR t.claimed_at < %d)
						ORDER BY t.id ASC
						LIMIT %d",
						$author_id,
						$max_attempts,
						$cutoff,
						$limit
					));
				}

				return $this->wpdb->get_results($this->wpdb->prepare(
					"SELECT t.* FROM {$this->table_name} t
					LEFT JOIN {$logs_table} l
						ON l.author_topic_id = t.id
						AND l.action = 'post_generated'
						AND l.post_id IS NOT NULL
					WHERE t.author_id = %d
					AND t.status = 'approved'
					AND t.attempts < %d
					AND l.id IS NULL
					AND (t.claimed_at = 0 OR t.claimed_at < %d)
					ORDER BY t.attempts ASC, t.id ASC
					LIMIT %d",
					$author_id,
					$max_attempts,
					$cutoff,
					$limit
				));
			},
			array(
				'queue_sensitive' => true,
			)
		);
	}
	
	/**
	 * Get summary of approved topics for context (for feedback loop).
	 *
	 * @param int $author_id Author ID.
	 * @param int $limit Optional. Maximum number of topics to include. Default 20.
	 * @return array Array of approved topic titles.
	 */
	public function get_approved_summary($author_id, $limit = 20) {
		return $this->cache_read(
			'author_topics.get_approved_summary',
			array(
				'author_id' => absint( $author_id ),
				'limit'     => (int) $limit,
			),
			function() use ( $author_id, $limit ) {
				$results = $this->wpdb->get_col($this->wpdb->prepare(
					"SELECT topic_title FROM {$this->table_name}
					WHERE author_id = %d
					AND status = 'approved'
					ORDER BY reviewed_at DESC
					LIMIT %d",
					$author_id,
					$limit
				));
				return $results ? $results : array();
			}
		);
	}
	
	/**
	 * Get summary of rejected topics for context (for feedback loop).
	 *
	 * @param int $author_id Author ID.
	 * @param int $limit Optional. Maximum number of topics to include. Default 20.
	 * @return array Array of rejected topic titles.
	 */
	public function get_rejected_summary($author_id, $limit = 20) {
		return $this->cache_read(
			'author_topics.get_rejected_summary',
			array(
				'author_id' => absint( $author_id ),
				'limit'     => (int) $limit,
			),
			function() use ( $author_id, $limit ) {
				$results = $this->wpdb->get_col($this->wpdb->prepare(
					"SELECT topic_title FROM {$this->table_name}
					WHERE author_id = %d
					AND status = 'rejected'
					ORDER BY reviewed_at DESC
					LIMIT %d",
					$author_id,
					$limit
				));
				return $results ? $results : array();
			}
		);
	}
	
	/**
	 * Get topic counts by status grouped by author for a list of author IDs.
	 *
	 * Batches the status count queries for multiple authors into a single SQL statement
	 * with `WHERE t.author_id IN (...)` to avoid N+1 queries in list views.
	 *
	 * @param array $author_ids Array of author IDs.
	 * @return array<int, array{pending: int, approved: int, rejected: int, posts_generated: int, needs_attention: int}>
	 *         Map of author_id => array of bucket counts.
	 */
	public function get_status_counts_bulk( array $author_ids ) {
		$sanitized_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $author_ids ) ) ) );
		if ( empty( $sanitized_ids ) ) {
			return array();
		}

		return $this->cache_read(
			'author_topics.get_status_counts_bulk',
			array(
				'author_ids' => implode( ',', $sanitized_ids ),
			),
			function() use ( $sanitized_ids ) {
				$has_post     = $this->generated_post_exists_sql();
				$placeholders = implode( ',', array_fill( 0, count( $sanitized_ids ), '%d' ) );

				$results = $this->wpdb->get_results(
					$this->wpdb->prepare(
						"SELECT
							t.author_id,
							CASE
								WHEN t.status = 'approved' AND {$has_post} THEN 'posts_generated'
								ELSE t.status
							END AS bucket,
							COUNT(*) AS count
						FROM {$this->table_name} t
						WHERE t.author_id IN ({$placeholders})
						GROUP BY t.author_id, bucket",
						$sanitized_ids
					),
					ARRAY_A
				);

				$counts = array();
				foreach ( $sanitized_ids as $author_id ) {
					$counts[ $author_id ] = array(
						'pending'         => 0,
						'approved'        => 0,
						'rejected'        => 0,
						'posts_generated' => 0,
						'needs_attention' => 0,
					);
				}

				foreach ( $results as $row ) {
					$aid    = (int) $row['author_id'];
					$bucket = $row['bucket'];
					if ( isset( $counts[ $aid ] ) && array_key_exists( $bucket, $counts[ $aid ] ) ) {
						$counts[ $aid ][ $bucket ] = (int) $row['count'];
					}
				}

				return $counts;
			}
		);
	}

	/**
	 * Returns counts for each status bucket:
	 * - pending:         topics awaiting review
	 * - approved:        approved topics that have not yet produced a post
	 * - rejected:        rejected topics
	 * - posts_generated: approved topics that have at least one generated post
	 * - needs_attention: topics that reached max failed generation attempts
	 *
	 * The five buckets are mutually exclusive and exhaustive, so
	 * pending + approved + rejected + posts_generated + needs_attention == total topics for
	 * the author.
	 *
	 * @param int $author_id Author ID.
	 * @return array Associative array of bucket => count.
	 */
	public function get_status_counts($author_id) {
		return $this->cache_read(
			'author_topics.get_status_counts',
			array(
				'author_id' => absint( $author_id ),
			),
			function() use ( $author_id ) {
				$has_post = $this->generated_post_exists_sql();
				$results  = $this->wpdb->get_results(
					$this->wpdb->prepare(
						"SELECT
							CASE
								WHEN t.status = 'approved' AND {$has_post} THEN 'posts_generated'
								ELSE t.status
							END AS bucket,
							COUNT(*) AS count
						FROM {$this->table_name} t
						WHERE t.author_id = %d
						GROUP BY bucket",
						$author_id
					),
					ARRAY_A
				);

				$counts = array(
					'pending'         => 0,
					'approved'        => 0,
					'rejected'        => 0,
					'posts_generated' => 0,
					'needs_attention' => 0,
				);

				foreach ($results as $row) {
					if (array_key_exists($row['bucket'], $counts)) {
						$counts[$row['bucket']] = (int) $row['count'];
					}
				}

				return $counts;
			}
		);
	}

	/**
	 * Get global topic counts by status across all authors.
	 *
	 * @return array Associative array of status => count.
	 */
	public function get_global_status_counts() {
		return $this->cache_read(
			'author_topics.get_global_status_counts',
			array(),
			function() {
				$results = $this->wpdb->get_results(
					"SELECT status, COUNT(*) as count
					FROM {$this->table_name}
					GROUP BY status",
					ARRAY_A
				);

				$counts = array(
					'pending'         => 0,
					'approved'        => 0,
					'rejected'        => 0,
					'needs_attention' => 0,
				);

				foreach ($results as $row) {
					$counts[$row['status']] = (int) $row['count'];
				}

				return $counts;
			}
		);
	}
	
	/**
	 * Get all approved topics across all authors for the generation queue.
	 *
	 * @return array Array of approved topic objects with author info.
	 */
	public function get_all_approved_for_queue() {
		$authors_table = $this->wpdb->prefix . 'aips_authors';
		
		return $this->cache_read(
			'author_topics.get_all_approved_for_queue',
			array(),
			function() use ( $authors_table ) {
				return $this->wpdb->get_results(
					$this->wpdb->prepare(
						"SELECT t.*, a.name as author_name, a.field_niche
						FROM {$this->table_name} t
						INNER JOIN {$authors_table} a ON t.author_id = a.id
						WHERE t.status = %s
						ORDER BY t.score DESC, t.reviewed_at ASC",
						'approved'
					)
				);
			},
			array(
				'queue_sensitive' => true,
			)
		);
	}

	/**
	 * Get total topic counts keyed by author ID.
	 *
	 * Returns an associative array of author_id => count for all authors that have
	 * at least one topic row, used by schedule listing to show per-author stats
	 * without running individual COUNT queries in a loop.
	 *
	 * @return array<int, int> Map of author_id => topic count.
	 */
	public function get_counts_grouped_by_author() {
		return $this->cache_read(
			'author_topics.get_counts_grouped_by_author',
			array(),
			function() {
				$results = AIPS_Repository_Cache_Config::remember_if_slow(
					'aips_at_cnt',
					5 * MINUTE_IN_SECONDS,
					function () {
						return $this->wpdb->get_results(
							"SELECT author_id, COUNT(*) AS cnt FROM {$this->table_name} GROUP BY author_id"
						);
					},
					100
				);

				$counts = array();
				foreach ( $results as $row ) {
					$counts[ (int) $row->author_id ] = (int) $row->cnt;
				}

				return $counts;
			}
		);
	}

	/**
	 * Returns an associative array of author_id => MAX(generated_at) for all authors.
	 *
	 * @return array<int, int> Map of author_id => latest generated_at timestamp.
	 */
	public function get_latest_generation_timestamps_grouped_by_author() {
		return $this->cache_read(
			'author_topics.get_latest_generation_timestamps_grouped_by_author',
			array(),
			function() {
				$results = AIPS_Repository_Cache_Config::remember_if_slow(
					'aips_at_latest',
					5 * MINUTE_IN_SECONDS,
					function () {
						return $this->wpdb->get_results(
							"SELECT author_id, MAX(generated_at) AS latest_ts FROM {$this->table_name} GROUP BY author_id"
						);
					},
					100
				);

				$timestamps = array();
				foreach ( $results as $row ) {
					$timestamps[ (int) $row->author_id ] = (int) $row->latest_ts;
				}

				return $timestamps;
			}
		);
	}

	/**
	 * Get per-day topic-creation counts for the last N days.
	 *
	 * Returns an array keyed by ISO date string (Y-m-d) with an integer count.
	 * Days with no records are omitted; callers should fill gaps as needed.
	 *
	 * @param int $days Number of calendar days to look back (inclusive today). Default 14.
	 * @return array<string, int>
	 */
	public function get_daily_topic_counts( $days = 14 ) {
		$days      = max( 1, absint( $days ) );
		$start_day = AIPS_DateTime::now()->advance( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' );
		$start     = AIPS_DateTime::fromDate( $start_day )->timestamp();

		return $this->cache_read(
			'author_topics.get_daily_topic_counts',
			array(
				'days'  => $days,
				'start' => (int) $start,
			),
			function() use ( $start ) {
				$results = $this->wpdb->get_results(
					$this->wpdb->prepare(
						"SELECT DATE(FROM_UNIXTIME(generated_at)) AS day, COUNT(*) AS total
						 FROM {$this->table_name}
						 WHERE generated_at >= %d
						 GROUP BY DATE(FROM_UNIXTIME(generated_at))
						 ORDER BY day ASC",
						$start
					)
				);

				$data = array();
				foreach ( $results as $row ) {
					$data[ $row->day ] = (int) $row->total;
				}

				return $data;
			}
		);
	}

	/**
	 * Return the repository cache group for author-topic reads.
	 *
	 * @return string
	 */
	protected function repository_cache_group(): string {
		return 'aips_author_topics';
	}

	/**
	 * Return the explicit repository cache policies for author-topic reads.
	 *
	 * @return array
	 */
	protected function repository_cache_policies(): array {
		return array(
			'author_topics.get_by_author'             => array(
				'tier'        => 'medium',
				'description' => 'Cache author-topic lists for admin review views.',
			),
			'author_topics.get_by_author_bucket'      => array(
				'tier'        => 'medium',
				'description' => 'Cache author-topic lists for a status bucket (pending, approved, rejected, posts_generated, needs_attention).',
			),
			'author_topics.get_by_id'                 => array(
				'tier'        => 'medium',
				'cache_null'  => false,
				'description' => 'Cache single author-topic reads by ID.',
			),
			'author_topics.get_approved_summary'      => array(
				'tier'        => 'medium',
				'description' => 'Cache approved-topic summaries for prompt feedback.',
			),
			'author_topics.get_rejected_summary'      => array(
				'tier'        => 'medium',
				'description' => 'Cache rejected-topic summaries for prompt feedback.',
			),
			'author_topics.get_status_counts'         => array(
				'tier'        => 'medium',
				'description' => 'Cache per-author topic status counts.',
			),
			'author_topics.get_status_counts_bulk'    => array(
				'tier'        => 'medium',
				'description' => 'Cache bulk per-author topic status counts.',
			),
			'author_topics.get_global_status_counts'  => array(
				'tier'        => 'medium',
				'description' => 'Cache global topic status counts.',
			),
			'author_topics.get_counts_grouped_by_author' => array(
				'tier'        => 'medium',
				'description' => 'Cache author-topic counts grouped by author.',
			),
			'author_topics.get_daily_topic_counts'    => array(
				'tier'        => 'medium',
				'description' => 'Cache daily author-topic count aggregates.',
			),
			'author_topics.get_approved_for_generation' => array(
				'tier'        => 'none',
				'bypass_cron' => true,
				'description' => 'Leave generation-sensitive approved-topic reads uncached.',
			),
			'author_topics.get_all_approved_for_queue' => array(
				'tier'        => 'none',
				'bypass_cron' => true,
				'description' => 'Leave queue-sensitive approved-topic reads uncached.',
			),
		);
	}

	/**
	 * Invalidate author-topic caches using topic context when available.
	 *
	 * @param int      $topic_id  Topic ID.
	 * @param string   $reason    Invalidation reason.
	 * @param int|null $author_id Optional known author ID; avoids a DB lookup when supplied.
	 * @return void
	 */
	private function invalidate_author_topic_cache_by_id( $topic_id, $reason, $author_id = null ) {
		if ($author_id !== null && absint( $author_id ) > 0) {
			$context = array(
				'topic_id'  => absint( $topic_id ),
				'author_id' => absint( $author_id ),
			);
		} else {
			$context = $this->author_topic_context_by_id( $topic_id );
		}

		$this->invalidate_cache_domain(
			'author_topic',
			$context,
			(string) $reason
		);
	}

	/**
	 * Resolve minimal author-topic invalidation context by topic ID.
	 *
	 * Issues one DB query to retrieve author_id. Only called when author_id is
	 * not available from caller context.
	 *
	 * @param int $topic_id Topic ID.
	 * @return array
	 */
	private function author_topic_context_by_id( $topic_id ) {
		$topic = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT id, author_id FROM {$this->table_name} WHERE id = %d",
				$topic_id
			)
		);

		return array(
			'topic_id'  => absint( $topic_id ),
			'author_id' => $topic && isset( $topic->author_id ) ? absint( $topic->author_id ) : 0,
		);
	}
}

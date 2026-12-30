<?php
/**
 * Author Topic Logs Repository
 *
 * Database abstraction layer for author topic log operations.
 * Provides a clean interface for CRUD operations on the author_topic_logs table.
 *
 * @package AI_Post_Scheduler
 * @since 1.8.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Author_Topic_Logs_Repository
 *
 * Repository pattern implementation for author topic log data access.
 * Encapsulates all database operations related to author topic logs.
 */
class AIPS_Author_Topic_Logs_Repository {
	
	/**
	 * @var string The author_topic_logs table name (with prefix)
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
		$this->table_name = $wpdb->prefix . 'aips_author_topic_logs';
	}
	
	/**
	 * Get logs for a topic.
	 *
	 * @param int $author_topic_id Author topic ID.
	 * @param int $limit           Maximum number of logs to return. 0 returns all. Default 0.
	 * @return array Array of log objects.
	 */
	public function get_by_topic($author_topic_id, $limit = 0) {
		$limit = absint($limit);
		if ($limit > 0) {
			return $this->wpdb->get_results($this->wpdb->prepare(
				"SELECT * FROM {$this->table_name} WHERE author_topic_id = %d ORDER BY created_at DESC LIMIT %d",
				$author_topic_id,
				$limit
			));
		}
		return $this->wpdb->get_results($this->wpdb->prepare(
			"SELECT * FROM {$this->table_name} WHERE author_topic_id = %d ORDER BY created_at DESC",
			$author_topic_id
		));
	}
	
	/**
	 * Get a single log by ID.
	 *
	 * @param int $id Log ID.
	 * @return object|null Log object or null if not found.
	 */
	public function get_by_id($id) {
		return $this->wpdb->get_row($this->wpdb->prepare(
			"SELECT * FROM {$this->table_name} WHERE id = %d",
			$id
		));
	}
	
	/**
	 * Create a new log entry.
	 *
	 * @param array $data Log data.
	 * @return int|false The ID of the created log or false on failure.
	 */
	public function create($data) {
		if (!isset($data['created_at'])) {
			$data['created_at'] = AIPS_DateTime::now()->timestamp();
		}

		$result = $this->wpdb->insert($this->table_name, $data);
		return $result ? $this->wpdb->insert_id : false;
	}
	
	/**
	 * Log an approval action.
	 *
	 * @param int $author_topic_id Author topic ID.
	 * @param int $user_id User ID performing the action.
	 * @param string $notes Optional notes.
	 * @return int|false The ID of the created log or false on failure.
	 */
	public function log_approval($author_topic_id, $user_id, $notes = '') {
		return $this->create(array(
			'author_topic_id' => $author_topic_id,
			'action' => 'approved',
			'user_id' => $user_id,
			'notes' => $notes
		));
	}
	
	/**
	 * Log a rejection action.
	 *
	 * @param int $author_topic_id Author topic ID.
	 * @param int $user_id User ID performing the action.
	 * @param string $notes Optional notes.
	 * @return int|false The ID of the created log or false on failure.
	 */
	public function log_rejection($author_topic_id, $user_id, $notes = '') {
		return $this->create(array(
			'author_topic_id' => $author_topic_id,
			'action' => 'rejected',
			'user_id' => $user_id,
			'notes' => $notes
		));
	}
	
	/**
	 * Log a post generation action.
	 *
	 * @param int $author_topic_id Author topic ID.
	 * @param int $post_id WordPress post ID.
	 * @param string $metadata Optional metadata as JSON.
	 * @return int|false The ID of the created log or false on failure.
	 */
	public function log_post_generation($author_topic_id, $post_id, $metadata = '') {
		return $this->create(array(
			'author_topic_id' => $author_topic_id,
			'post_id' => $post_id,
			'action' => 'post_generated',
			'metadata' => $metadata
		));
	}

	/**
	 * Disassociate post ID from topic logs when the post is deleted.
	 *
	 * Sets post_id to NULL while keeping the generation log row intact for auditing.
	 *
	 * @param int $post_id Post ID to disassociate.
	 * @return int Number of affected rows.
	 */
	public function disassociate_post_id($post_id) {
		$post_id = absint($post_id);
		if (!$post_id) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$result = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table_name} SET post_id = NULL WHERE post_id = %d",
				$post_id
			)
		);

		return false === $result ? 0 : (int) $result;
	}
	
	/**
	 * Log an edit action.
	 *
	 * @param int $author_topic_id Author topic ID.
	 * @param int $user_id User ID performing the action.
	 * @param string $notes Optional notes (e.g., old title).
	 * @return int|false The ID of the created log or false on failure.
	 */
	public function log_edit($author_topic_id, $user_id, $notes = '') {
		return $this->create(array(
			'author_topic_id' => $author_topic_id,
			'action' => 'edited',
			'user_id' => $user_id,
			'notes' => $notes
		));
	}
	
	/**
	 * Delete all logs for the given topic IDs.
	 *
	 * @param int[] $topic_ids Array of author_topic IDs whose logs should be deleted.
	 * @return int|false Number of rows deleted, or false on failure. Returns 0 for an empty array.
	 */
	public function delete_by_topic_ids(array $topic_ids) {
		if (empty($topic_ids)) {
			return 0;
		}

		$topic_ids    = array_map('absint', $topic_ids);
		$topic_ids    = array_filter($topic_ids);

		if (empty($topic_ids)) {
			return 0;
		}

		$placeholders = implode(',', array_fill(0, count($topic_ids), '%d'));

		return $this->wpdb->query(
			$this->wpdb->prepare(
				"DELETE FROM {$this->table_name} WHERE author_topic_id IN ({$placeholders})",
				...$topic_ids
			)
		);
	}

	/**
	 * Count the number of generated posts for a specific author.
	 *
	 * More efficient than get_generated_posts_by_author() when only the count is needed,
	 * as it issues a COUNT(*) query instead of fetching all rows.
	 *
	 * @param int $author_id Author ID.
	 * @return int Number of generated posts.
	 */
	/**
	 * Get generated-post counts for a list of author IDs.
	 *
	 * Returns an associative array of author_id => count for the specified author IDs.
	 * Batches the query using `WHERE at.author_id IN (...)` to prevent N+1 queries.
	 *
	 * @param array $author_ids Array of author IDs.
	 * @return array<int, int> Map of author_id => post count.
	 */
	public function get_post_generation_counts_bulk( array $author_ids ) {
		$sanitized_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $author_ids ) ) ) );
		if ( empty( $sanitized_ids ) ) {
			return array();
		}

		$topics_table = $this->wpdb->prefix . 'aips_author_topics';
		$placeholders = implode( ',', array_fill( 0, count( $sanitized_ids ), '%d' ) );

		$results = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT at.author_id, COUNT(*) AS cnt
				 FROM {$this->table_name} atl
				 INNER JOIN {$topics_table} at ON atl.author_topic_id = at.id
				 WHERE atl.action = 'post_generated'
				 AND atl.post_id IS NOT NULL
				 AND at.author_id IN ({$placeholders})
				 GROUP BY at.author_id",
				$sanitized_ids
			)
		);

		$counts = array_fill_keys( $sanitized_ids, 0 );
		foreach ( $results as $row ) {
			$counts[ (int) $row->author_id ] = (int) $row->cnt;
		}

		return $counts;
	}

	/**
	 * Get the most recent posts generated for an author, newest first.
	 *
	 * Only rows that still reference a post are returned (deleted posts are
	 * disassociated by disassociate_post_id()).
	 *
	 * @param int $author_id Author ID.
	 * @param int $limit     Maximum rows to return.
	 * @return array<int, object> Rows with post_id, created_at and topic_title.
	 */
	public function get_recent_generated_posts_by_author($author_id, $limit = 10) {
		$author_id = absint($author_id);
		$limit     = absint($limit);
		if (!$author_id || $limit < 1) {
			return array();
		}

		$topics_table = $this->wpdb->prefix . 'aips_author_topics';

		return $this->wpdb->get_results($this->wpdb->prepare(
			"SELECT l.post_id, l.created_at, t.topic_title
			FROM {$this->table_name} l
			INNER JOIN {$topics_table} t ON l.author_topic_id = t.id
			WHERE t.author_id = %d
			AND l.action = 'post_generated'
			AND l.post_id IS NOT NULL
			ORDER BY l.created_at DESC, l.id DESC
			LIMIT %d",
			$author_id,
			$limit
		));
	}

	public function count_generated_posts_by_author($author_id) {
		$topics_table = $this->wpdb->prefix . 'aips_author_topics';

		$count = $this->wpdb->get_var($this->wpdb->prepare(
			"SELECT COUNT(*) 
			FROM {$this->table_name} l
			INNER JOIN {$topics_table} t ON l.author_topic_id = t.id
			WHERE t.author_id = %d
			AND l.action = 'post_generated'
			AND l.post_id IS NOT NULL",
			$author_id
		));

		return (int) $count;
	}

	/**
	 * Get generated-post counts keyed by author ID.
	 *
	 * Returns an associative array of author_id => count for all authors that
	 * have at least one 'post_generated' log entry.  Used by schedule listing to
	 * show per-author stats without issuing a separate query per author.
	 *
	 * @return array<int, int> Map of author_id => post count.
	 */
	public function get_post_generation_counts_grouped_by_author() {
		$topics_table = $this->wpdb->prefix . 'aips_author_topics';

		$results = $this->wpdb->get_results(
			"SELECT at.author_id, COUNT(*) AS cnt
			 FROM {$this->table_name} atl
			 INNER JOIN {$topics_table} at ON atl.author_topic_id = at.id
			 WHERE atl.action = 'post_generated'
			 GROUP BY at.author_id"
		);

		$counts = array();
		foreach ( $results as $row ) {
			$counts[ (int) $row->author_id ] = (int) $row->cnt;
		}

		return $counts;
	}

	/**
	 * Returns an associative array of author_id => MAX(created_at) for all authors
	 * that have at least one post_generated log row.
	 *
	 * @return array<int, int> Map of author_id => latest created_at timestamp.
	 */
	public function get_latest_post_generation_timestamps_grouped_by_author() {
		$topics_table = $this->wpdb->prefix . 'aips_author_topics';

		$results = $this->wpdb->get_results(
			"SELECT at.author_id, MAX(atl.created_at) AS latest_ts
			 FROM {$this->table_name} atl
			 INNER JOIN {$topics_table} at ON atl.author_topic_id = at.id
			 WHERE atl.action = 'post_generated'
			 GROUP BY at.author_id"
		);

		$timestamps = array();
		foreach ( $results as $row ) {
			$timestamps[ (int) $row->author_id ] = (int) $row->latest_ts;
		}

		return $timestamps;
	}
}


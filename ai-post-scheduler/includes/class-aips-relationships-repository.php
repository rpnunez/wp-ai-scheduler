<?php
/**
 * Relationships Repository
 *
 * Handles persistence for precomputed semantic relationships between posts,
 * topics, and other content entities.
 *
 * @package AI_Post_Scheduler
 * @since 3.0.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Relationships_Repository
 *
 * Manages CRUD operations for the aips_relationships table.
 */
class AIPS_Relationships_Repository {

	/**
	 * @var wpdb WordPress database object.
	 */
	private $wpdb;

	/**
	 * @var string Table name with prefix.
	 */
	private $table;

	/**
	 * Initialize repository.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb  = $wpdb;
		$this->table = $wpdb->prefix . 'aips_relationships';
	}

	/**
	 * Check if the relationships table exists in the database.
	 *
	 * @return bool
	 */
	public function table_exists(): bool {
		// Keyed by table name (the static is shared by every instance) and only a
		// positive result is memoized, so a table created later in this request
		// by a migration is still picked up.
		static $known = array();
		if (!empty($known[$this->table])) {
			return true;
		}
		$found = $this->wpdb->get_var($this->wpdb->prepare('SHOW TABLES LIKE %s', $this->table));
		if ($found === $this->table) {
			$known[$this->table] = true;
			return true;
		}
		return false;
	}

	/**
	 * Upsert a relationship record.
	 *
	 * @param string $source_type   Source entity type ('post', 'topic').
	 * @param int    $source_id     Source entity ID.
	 * @param string $target_type   Target entity type ('post', 'topic').
	 * @param int    $target_id     Target entity ID.
	 * @param float  $similarity    Cosine similarity score (0.0000 - 1.0000).
	 * @param string $relation_type Relation classification ('related_post', 'duplicate_candidate').
	 * @return int|false
	 */
	public function upsert($source_type, $source_id, $target_type, $target_id, $similarity, $relation_type = 'related_post') {
		if (!$this->table_exists()) {
			return false;
		}

		$source_type   = sanitize_key($source_type);
		$source_id     = absint($source_id);
		$target_type   = sanitize_key($target_type);
		$target_id     = absint($target_id);
		$similarity    = max(0.0, min(1.0, (float) $similarity));
		$relation_type = sanitize_key($relation_type);
		$now           = AIPS_DateTime::now()->timestamp();

		$existing = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT id FROM {$this->table}
				WHERE source_type = %s AND source_id = %d AND target_type = %s AND target_id = %d AND relation_type = %s
				LIMIT 1",
				$source_type,
				$source_id,
				$target_type,
				$target_id,
				$relation_type
			)
		);

		if ($existing) {
			$result = $this->wpdb->update(
				$this->table,
				array(
					'similarity' => $similarity,
					'updated_at' => $now,
				),
				array('id' => (int) $existing->id),
				array('%f', '%d'),
				array('%d')
			);
			AIPS_Repository_Cache_Config::bump_slow_epoch();

			return $result;
		}

		$result = $this->wpdb->insert(
			$this->table,
			array(
				'source_type'   => $source_type,
				'source_id'     => $source_id,
				'target_type'   => $target_type,
				'target_id'     => $target_id,
				'similarity'    => $similarity,
				'relation_type' => $relation_type,
				'updated_at'    => $now,
			),
			array('%s', '%d', '%s', '%d', '%f', '%s', '%d')
		);
		AIPS_Repository_Cache_Config::bump_slow_epoch();

		return $result;
	}

	/**
	 * Sync (replace) all precomputed relationships for a source item atomically.
	 *
	 * @param string $source_type   Source entity type.
	 * @param int    $source_id     Source ID.
	 * @param array  $targets       Array of ['target_type' => string, 'target_id' => int, 'similarity' => float].
	 * @param string $relation_type Relation type.
	 * @return void
	 */
	public function sync_for_source($source_type, $source_id, array $targets, $relation_type = 'related_post') {
		if (!$this->table_exists()) {
			return;
		}

		$source_type   = sanitize_key($source_type);
		$source_id     = absint($source_id);
		$relation_type = sanitize_key($relation_type);

		// Delete existing relationships for this source and relation_type
		$this->delete_for_source($source_type, $source_id, $relation_type);

		if (empty($targets)) {
			return;
		}

		$now = AIPS_DateTime::now()->timestamp();
		foreach ($targets as $target) {
			$t_type = isset($target['target_type']) ? sanitize_key($target['target_type']) : 'post';
			$t_id   = isset($target['target_id']) ? absint($target['target_id']) : 0;
			$sim    = isset($target['similarity']) ? max(0.0, min(1.0, (float) $target['similarity'])) : 0.0;

			if ($t_id <= 0 || ($source_type === $t_type && $source_id === $t_id)) {
				continue;
			}

			$this->wpdb->insert(
				$this->table,
				array(
					'source_type'   => $source_type,
					'source_id'     => $source_id,
					'target_type'   => $t_type,
					'target_id'     => $t_id,
					'similarity'    => $sim,
					'relation_type' => $relation_type,
					'updated_at'    => $now,
				),
				array('%s', '%d', '%s', '%d', '%f', '%s', '%d')
			);
		}
		AIPS_Repository_Cache_Config::bump_slow_epoch();
	}

	/**
	 * Get top related items for a source entity.
	 *
	 * @param string $source_type    Source type.
	 * @param int    $source_id      Source ID.
	 * @param int    $limit          Max results to return.
	 * @param float  $min_similarity Minimum similarity score threshold.
	 * @param string $relation_type  Relation filter.
	 * @return object[] Array of relationship rows.
	 */
	public function get_related($source_type, $source_id, $limit = 5, $min_similarity = 0.60, $relation_type = 'related_post') {
		if (!$this->table_exists()) {
			return array();
		}

		$source_type    = sanitize_key($source_type);
		$source_id      = absint($source_id);
		$limit          = absint($limit);
		$min_similarity = (float) $min_similarity;
		$relation_type  = sanitize_key($relation_type);
		$topics_table   = $this->wpdb->prefix . 'aips_author_topics';

		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT r.*, 
					COALESCE(p.post_title, t.topic_title) as post_title,
					p.post_status, 
					COALESCE(p.post_type, 'topic') as post_type
				FROM {$this->table} r
				LEFT JOIN {$this->wpdb->posts} p ON r.target_id = p.ID AND r.target_type = 'post'
				LEFT JOIN {$topics_table} t ON r.target_id = t.id AND r.target_type = 'topic'
				WHERE r.source_type = %s
				AND r.source_id = %d
				AND (r.relation_type = %s OR r.relation_type = 'similar')
				AND r.similarity >= %f
				AND (r.target_type != 'post' OR (p.ID IS NOT NULL AND p.post_status = 'publish'))
				ORDER BY r.similarity DESC
				LIMIT %d",
				$source_type,
				$source_id,
				$relation_type,
				$min_similarity,
				$limit
			)
		);
	}

	/**
	 * Fetch full graph network data around an entity for visualization.
	 *
	 * @param string $source_type    Central entity type.
	 * @param int    $source_id      Central entity ID.
	 * @param int    $limit          Max 1st-degree neighbors.
	 * @param float  $min_similarity Minimum similarity threshold.
	 * @return array{nodes: array, edges: array} Graph payload.
	 */
	public function get_graph_data($source_type, $source_id, $limit = 15, $min_similarity = 0.50) {
		if (!$this->table_exists()) {
			return array('nodes' => array(), 'edges' => array());
		}

		$source_type    = sanitize_key($source_type);
		$source_id      = absint($source_id);
		$limit          = absint($limit);
		$min_similarity = (float) $min_similarity;

		$neighbors = (array) $this->get_related($source_type, $source_id, $limit, $min_similarity, 'related_post');

		$nodes = array();
		$edges = array();

		// Central source node
		$central_title = "Item #{$source_id}";
		$central_type  = $source_type;
		if ('post' === $source_type) {
			$post = get_post($source_id);
			if ($post) {
				$central_title = $post->post_title;
				$central_type  = $post->post_type;
			}
		} elseif ('topic' === $source_type) {
			$topics_table = $this->wpdb->prefix . 'aips_author_topics';
			$top = $this->wpdb->get_row($this->wpdb->prepare("SELECT topic_title FROM {$topics_table} WHERE id = %d", $source_id));
			if ($top && !empty($top->topic_title)) {
				$central_title = $top->topic_title;
				$central_type  = 'topic';
			}
		}

		$nodes[] = array(
			'id'          => "{$source_type}_{$source_id}",
			'label'       => $central_title,
			'type'        => $central_type,
			'entity_type' => $source_type,
			'is_center'   => true,
			'raw_id'      => $source_id,
			'url'         => 'post' === $source_type ? get_edit_post_link($source_id, '') : admin_url('admin.php?page=aips-authors'),
		);

		$neighbor_ids = array();
		foreach ($neighbors as $n) {
			if (!is_object($n) || !isset($n->target_id)) {
				continue;
			}

			$n_id   = (int) $n->target_id;
			$n_type = $n->target_type;
			$n_key  = "{$n_type}_{$n_id}";

			$neighbor_ids[] = $n_id;

			$nodes[] = array(
				'id'          => $n_key,
				'label'       => !empty($n->post_title) ? $n->post_title : "{$n_type} #{$n_id}",
				'type'        => !empty($n->post_type) ? $n->post_type : $n_type,
				'entity_type' => $n_type,
				'is_center'   => false,
				'raw_id'      => $n_id,
				'similarity'  => (float) $n->similarity,
				'url'         => 'post' === $n_type ? get_edit_post_link($n_id, '') : admin_url('admin.php?page=aips-authors'),
				'view_url'    => 'post' === $n_type ? get_permalink($n_id) : '',
			);

			$edges[] = array(
				'source' => "{$source_type}_{$source_id}",
				'target' => $n_key,
				'weight' => (float) $n->similarity,
				'label'  => round(((float) $n->similarity) * 100, 1) . '%',
			);
		}

		// Also fetch secondary interconnections between neighbors to form a rich cluster graph
		if (count($neighbor_ids) > 1) {
			$placeholders = implode(',', array_fill(0, count($neighbor_ids), '%d'));
			$inter_rows   = (array) $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT source_id, target_id, similarity
					FROM {$this->table}
					WHERE source_type = 'post'
					AND target_type = 'post'
					AND source_id IN ($placeholders)
					AND target_id IN ($placeholders)
					AND similarity >= %f",
					...array_values(array_merge($neighbor_ids, $neighbor_ids, array($min_similarity)))
				)
			);

			$seen_edges = array();
			foreach ($edges as $e) {
				$seen_edges[$e['source'] . '->' . $e['target']] = true;
			}

			foreach ($inter_rows as $row) {
				if (!is_object($row) || !isset($row->source_id) || !isset($row->target_id)) {
					continue;
				}
				$src = "post_{$row->source_id}";
				$tgt = "post_{$row->target_id}";
				if ($src !== $tgt && !isset($seen_edges["{$src}->{$tgt}"]) && !isset($seen_edges["{$tgt}->{$src}"])) {
					$edges[] = array(
						'source' => $src,
						'target' => $tgt,
						'weight' => (float) $row->similarity,
						'label'  => round(((float) $row->similarity) * 100, 1) . '%',
					);
					$seen_edges["{$src}->{$tgt}"] = true;
				}
			}
		}

		return array(
			'nodes' => $nodes,
			'edges' => $edges,
		);
	}

	/**
	 * Get duplicate/cannibalization clusters across the site.
	 *
	 * @param float  $min_similarity High similarity threshold (e.g. 0.85).
	 * @param int    $limit          Max pairs to return.
	 * @param string $entity_type    Entity filter ('all', 'posts', 'topics'). Default 'all'.
	 * @return array Cluster pairings.
	 */
	public function get_top_duplicate_pairs($min_similarity = 0.85, $limit = 50, $entity_type = 'all') {
		if (!$this->table_exists()) {
			return array();
		}

		$min_similarity = (float) $min_similarity;
		$limit          = absint($limit);
		$entity_type    = sanitize_key($entity_type);
		$topics_table   = $this->wpdb->prefix . 'aips_author_topics';

		if ($entity_type === 'all') {
			$post_rows  = $this->get_top_duplicate_pairs($min_similarity, $limit, 'posts');
			$topic_rows = $this->get_top_duplicate_pairs($min_similarity, $limit, 'topics');
			$combined   = array_merge($post_rows, $topic_rows);
			usort($combined, function($a, $b) {
				$sim_a = (float) $a->similarity;
				$sim_b = (float) $b->similarity;
				return ($sim_b <=> $sim_a);
			});
			return array_slice($combined, 0, $limit);
		}

		if ($entity_type === 'topics') {
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT r.source_id, r.target_id, r.similarity,
						t.topic_title as source_title, 'topic' as source_post_type, t.generated_at as source_date,
						COALESCE(p.post_title, t2.topic_title) as target_title,
						COALESCE(p.post_type, 'topic') as target_post_type,
						COALESCE(p.post_date, t2.generated_at) as target_date,
						CASE WHEN r.target_type = 'post' THEN 'cannibalization' ELSE 'topic_duplicate' END as audit_type
					FROM {$this->table} r
					INNER JOIN {$topics_table} t ON r.source_id = t.id AND r.source_type = 'topic'
					LEFT JOIN {$this->wpdb->posts} p ON r.target_id = p.ID AND r.target_type = 'post'
					LEFT JOIN {$topics_table} t2 ON r.target_id = t2.id AND r.target_type = 'topic'
					WHERE r.similarity >= %f
					  AND (r.relation_type = 'similar' OR r.relation_type = 'related_post')
					ORDER BY r.similarity DESC
					LIMIT %d",
					$min_similarity,
					$limit
				)
			);
			return (array) $rows;
		}

		// Neighbours are stored per source, from whichever post was indexed or recomputed last:
		// a new post B that duplicates an older post A is stored as B -> A. Normalise each row
		// to (lower ID, higher ID) and keep the best similarity per pair, so a pair is found
		// whichever direction it was stored in.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT pr.source_id, pr.target_id, pr.similarity,
					p1.post_title as source_title, p1.post_type as source_post_type, p1.post_date as source_date,
					p2.post_title as target_title, p2.post_type as target_post_type, p2.post_date as target_date,
					'post_duplicate' as audit_type
				FROM (
					SELECT LEAST(r.source_id, r.target_id) AS source_id,
						GREATEST(r.source_id, r.target_id) AS target_id,
						MAX(r.similarity) AS similarity
					FROM {$this->table} r
					WHERE r.source_type = 'post'
					AND r.target_type = 'post'
					AND r.source_id <> r.target_id
					AND r.similarity >= %f
					AND (r.relation_type = 'similar' OR r.relation_type = 'related_post')
					GROUP BY LEAST(r.source_id, r.target_id), GREATEST(r.source_id, r.target_id)
				) pr
				INNER JOIN {$this->wpdb->posts} p1 ON pr.source_id = p1.ID
				INNER JOIN {$this->wpdb->posts} p2 ON pr.target_id = p2.ID
				WHERE p1.post_status = 'publish'
				AND p2.post_status = 'publish'
				ORDER BY pr.similarity DESC
				LIMIT %d",
				$min_similarity,
				$limit
			)
		);

		return (array) $rows;
	}

	/**
	 * Delete all relationships for a source item.
	 *
	 * @param string $source_type   Source type.
	 * @param int    $source_id     Source ID.
	 * @param string $relation_type Optional relation type filter.
	 * @return int|false
	 */
	public function delete_for_source($source_type, $source_id, $relation_type = '') {
		if (!$this->table_exists()) {
			return false;
		}

		$where = array(
			'source_type' => sanitize_key($source_type),
			'source_id'   => absint($source_id),
		);
		$formats = array('%s', '%d');

		if (!empty($relation_type)) {
			$where['relation_type'] = sanitize_key($relation_type);
			$formats[]              = '%s';
		}

		$result = $this->wpdb->delete($this->table, $where, $formats);
		AIPS_Repository_Cache_Config::bump_slow_epoch();

		return $result;
	}


	/**
	 * Delete all relationships referencing an object (as either source or target).
	 *
	 * @param string $type Entity type.
	 * @param int    $id   Entity ID.
	 * @return int|false
	 */
	public function delete_for_object($type, $id) {
		if (!$this->table_exists()) {
			return false;
		}

		$type = sanitize_key($type);
		$id   = absint($id);

		$result = $this->wpdb->query(
			$this->wpdb->prepare(
				"DELETE FROM {$this->table}
				WHERE (source_type = %s AND source_id = %d)
				   OR (target_type = %s AND target_id = %d)",
				$type,
				$id,
				$type,
				$id
			)
		);
		AIPS_Repository_Cache_Config::bump_slow_epoch();

		return $result;
	}

	/**
	 * Clear all relationships.
	 *
	 * @param string $relation_type Optional relation type filter.
	 * @return int|false
	 */
	public function clear_all($relation_type = '') {
		if (!$this->table_exists()) {
			return false;
		}

		if (!empty($relation_type)) {
			$result = $this->wpdb->delete(
				$this->table,
				array('relation_type' => sanitize_key($relation_type)),
				array('%s')
			);
		} else {
			$result = $this->wpdb->query("TRUNCATE TABLE {$this->table}");
		}
		AIPS_Repository_Cache_Config::bump_slow_epoch();

		return $result;
	}

	/**
	 * Count total relationship records.
	 *
	 * @param string $relation_type Optional filter.
	 * @return int
	 */
	public function count($relation_type = '') {
		if (!$this->table_exists()) {
			return 0;
		}

		if (!empty($relation_type)) {
			return (int) $this->wpdb->get_var(
				$this->wpdb->prepare(
					"SELECT COUNT(*) FROM {$this->table} WHERE relation_type = %s",
					sanitize_key($relation_type)
				)
			);
		}

		return (int) $this->wpdb->get_var("SELECT COUNT(*) FROM {$this->table}");
	}

	/**
	 * Post IDs that have an embedding and are due for a relationship recompute.
	 *
	 * @param string[]|string $post_types   Post types to include.
	 * @param string          $post_status  Post status filter.
	 * @param int             $after_id     Cursor: return IDs greater than this.
	 * @param int             $limit        Maximum IDs.
	 * @param bool            $only_missing True to skip posts that already have related-post rows.
	 * @return int[]
	 */
	public function get_source_post_ids($post_types = array('post'), $post_status = 'publish', $after_id = 0, $limit = 20, $only_missing = true) {
		list($from_sql, $params) = $this->build_source_query($post_types, $post_status, $after_id, $only_missing);

		$sql = $this->wpdb->prepare(
			"SELECT e.object_id {$from_sql} ORDER BY e.object_id ASC LIMIT %d",
			...array_merge($params, array(max(1, absint($limit))))
		);

		return array_map('intval', (array) $this->wpdb->get_col($sql));
	}

	/**
	 * Count post IDs that get_source_post_ids() would return from the start.
	 *
	 * @param string[]|string $post_types   Post types to include.
	 * @param string          $post_status  Post status filter.
	 * @param bool            $only_missing True to skip posts that already have related-post rows.
	 * @return int
	 */
	public function count_source_post_ids($post_types = array('post'), $post_status = 'publish', $only_missing = true) {
		list($from_sql, $params) = $this->build_source_query($post_types, $post_status, 0, $only_missing);

		$sql = $this->wpdb->prepare("SELECT COUNT(*) {$from_sql}", ...$params);

		return (int) AIPS_Repository_Cache_Config::remember_if_slow(
			'aips_rel_src_' . md5($sql),
			5 * MINUTE_IN_SECONDS,
			function () use ($sql) {
				return (int) $this->wpdb->get_var($sql);
			},
			100
		);
	}

	/**
	 * Shared FROM/WHERE for the source post queries.
	 *
	 * @param string[]|string $post_types   Post types.
	 * @param string          $post_status  Post status.
	 * @param int             $after_id     Cursor.
	 * @param bool            $only_missing Skip posts that already have related-post rows.
	 * @return array{0:string, 1:array} SQL fragment and its parameters.
	 */
	private function build_source_query($post_types, $post_status, $after_id, $only_missing) {
		$post_types = array_values(array_filter(array_map('sanitize_key', (array) $post_types)));
		if (empty($post_types)) {
			$post_types = array('post');
		}

		$embeddings   = $this->wpdb->prefix . 'aips_embeddings';
		$placeholders = implode(',', array_fill(0, count($post_types), '%s'));

		$join  = '';
		$where = '';
		if ($only_missing) {
			$join  = "LEFT JOIN {$this->table} r ON r.source_type = 'post' AND r.source_id = e.object_id AND r.relation_type = 'related_post'";
			$where = 'AND r.id IS NULL';
		}

		$sql = "FROM {$embeddings} e
			INNER JOIN {$this->wpdb->posts} p ON e.object_id = p.ID
			{$join}
			WHERE e.object_type = 'post'
			AND p.post_type IN ({$placeholders})
			AND p.post_status = %s
			AND e.object_id > %d
			{$where}";

		return array($sql, array_merge($post_types, array(sanitize_key($post_status), absint($after_id))));
	}

	/**
	 * Count incoming internal links to a post across published content.
	 *
	 * @param int    $post_id     Target post ID.
	 * @param string $search_term Search string (permalink path or URL).
	 * @return int Number of referencing published posts.
	 */
	public function count_incoming_internal_links($post_id, $search_term) {
		$post_id = absint($post_id);
		if (empty($search_term)) {
			return 0;
		}

		$count = $this->wpdb->get_var($this->wpdb->prepare(
			"SELECT COUNT(ID) FROM {$this->wpdb->posts}
			WHERE post_status = 'publish'
			AND ID != %d
			AND post_content LIKE %s",
			$post_id,
			'%' . $this->wpdb->esc_like($search_term) . '%'
		));

		return (int) $count;
	}
}

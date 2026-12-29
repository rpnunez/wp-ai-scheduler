<?php
/**
 * Post Insights Repository
 *
 * Encapsulates all database interactions for post insights, vector embedding statuses,
 * semantic duplicate relationships, and generation context details.
 *
 * @package AI_Post_Scheduler
 * @since 3.6.7
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Post_Insights_Repository
 *
 * Repository layer for post AI insights and Posts list table prefetching.
 */
class AIPS_Post_Insights_Repository {

	/**
	 * @var wpdb WordPress database object.
	 */
	private $wpdb;

	/**
	 * @var string Table names with prefixes.
	 */
	private $embeddings_table;
	private $relationships_table;
	private $history_table;
	private $authors_table;
	private $templates_table;
	private $topics_table;

	/**
	 * @var AIPS_Config Config instance.
	 */
	private $config;

	/**
	 * Initialize repository.
	 *
	 * @param wpdb|null        $wpdb   WordPress database object.
	 * @param AIPS_Config|null $config Config instance.
	 */
	public function __construct($wpdb = null, ?AIPS_Config $config = null) {
		$this->wpdb                = ($wpdb instanceof wpdb) ? $wpdb : $GLOBALS['wpdb'];
		$prefix                    = isset($this->wpdb->prefix) ? $this->wpdb->prefix : 'wp_';
		$this->embeddings_table    = $prefix . 'aips_embeddings';
		$this->relationships_table = $prefix . 'aips_relationships';
		$this->history_table       = $prefix . 'aips_history';
		$this->authors_table       = $prefix . 'aips_authors';
		$this->templates_table     = $prefix . 'aips_templates';
		$this->topics_table        = $prefix . 'aips_author_topics';

		$container    = AIPS_Container::get_instance();
		$this->config = $config ?: ($container->has(AIPS_Config::class) ? $container->make(AIPS_Config::class) : AIPS_Config::get_instance());
	}

	/**
	 * Get vector embedding status for a single post.
	 *
	 * @param int $post_id Post ID.
	 * @return object|null Embedding status row or null if not indexed.
	 */
	public function get_post_embedding_status(int $post_id): ?object {
		$row = $this->wpdb->get_row($this->wpdb->prepare(
			"SELECT id, dimensions, model, indexed_at 
			 FROM {$this->embeddings_table} 
			 WHERE object_type = 'post' AND object_id = %d 
			 LIMIT 1",
			$post_id
		));

		return $row ?: null;
	}

	/**
	 * Bulk fetch embedding status for multiple post IDs.
	 *
	 * @param int[] $post_ids Array of post IDs.
	 * @return array Keyed by post_id => object.
	 */
	public function get_bulk_embeddings_status(array $post_ids): array {
		if (empty($post_ids)) {
			return array();
		}

		$post_ids = array_unique(array_map('absint', $post_ids));
		$placeholders = implode(',', array_fill(0, count($post_ids), '%d'));

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $this->wpdb->get_results($this->wpdb->prepare(
			"SELECT object_id AS post_id, dimensions, model, indexed_at 
			 FROM {$this->embeddings_table} 
			 WHERE object_type = 'post' AND object_id IN ({$placeholders})",
			...$post_ids
		));

		$map = array();
		if (!empty($rows)) {
			foreach ($rows as $row) {
				$map[(int) $row->post_id] = $row;
			}
		}

		return $map;
	}

	/**
	 * Get top semantic duplicate candidates for a single post.
	 *
	 * @param int $post_id Post ID.
	 * @param int $limit   Maximum results to return. Default 5.
	 * @return array List of matched objects containing matched_id and similarity.
	 */
	public function get_top_duplicates(int $post_id, int $limit = 5): array {
		$limit = max(1, min(50, absint($limit)));

		return $this->wpdb->get_results($this->wpdb->prepare(
			"SELECT 
				CASE WHEN source_id = %d THEN target_id ELSE source_id END AS matched_id,
				similarity
			 FROM {$this->relationships_table}
			 WHERE (source_id = %d OR target_id = %d)
			   AND relation_type = 'similar'
			 ORDER BY similarity DESC
			 LIMIT %d",
			$post_id,
			$post_id,
			$post_id,
			$limit
		)) ?: array();
	}

	/**
	 * Bulk fetch the top duplicate relationship for each post in a list.
	 *
	 * @param int[] $post_ids Array of post IDs.
	 * @return array Keyed by post_id => array('matched_id' => int, 'similarity' => float).
	 */
	public function get_bulk_top_duplicates(array $post_ids): array {
		if (empty($post_ids)) {
			return array();
		}

		$post_ids = array_unique(array_map('absint', $post_ids));
		$placeholders = implode(',', array_fill(0, count($post_ids), '%d'));
		$all_ids = array_merge($post_ids, $post_ids);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $this->wpdb->get_results($this->wpdb->prepare(
			"SELECT source_id, target_id, similarity 
			 FROM {$this->relationships_table} 
			 WHERE relation_type = 'similar' 
			   AND (source_id IN ({$placeholders}) OR target_id IN ({$placeholders}))
			 ORDER BY similarity DESC",
			...$all_ids
		));

		$map = array();
		if (!empty($rows)) {
			foreach ($rows as $r) {
				$s_id = (int) $r->source_id;
				$t_id = (int) $r->target_id;
				$sim  = (float) $r->similarity;

				if (in_array($s_id, $post_ids, true) && !isset($map[$s_id])) {
					$map[$s_id] = array('matched_id' => $t_id, 'similarity' => $sim);
				}
				if (in_array($t_id, $post_ids, true) && !isset($map[$t_id])) {
					$map[$t_id] = array('matched_id' => $s_id, 'similarity' => $sim);
				}
			}
		}

		return $map;
	}

	/**
	 * Get generation history and resolved metadata (author, template, topic) for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null Array of generation data or null if not generated by AIPS.
	 */
	public function get_post_generation_details(int $post_id): ?array {
		$row = $this->wpdb->get_row($this->wpdb->prepare(
			"SELECT h.*, 
					a.name AS author_name, 
					t.name AS template_title, 
					top.topic_title AS topic_title
			 FROM {$this->history_table} h
			 LEFT JOIN {$this->authors_table} a ON h.author_id = a.id
			 LEFT JOIN {$this->templates_table} t ON h.template_id = t.id
			 LEFT JOIN {$this->topics_table} top ON h.topic_id = top.id
			 WHERE h.post_id = %d AND " . AIPS_History_Sql::generation_run_condition('h') . "
			 ORDER BY h.id DESC
			 LIMIT 1",
			$post_id
		));

		return $row ? (array) $row : null;
	}

	/**
	 * Bulk fetch generation history and resolved metadata for multiple posts.
	 *
	 * @param int[] $post_ids Array of post IDs.
	 * @return array Keyed by post_id => array of generation data.
	 */
	public function get_bulk_generation_details(array $post_ids): array {
		if (empty($post_ids)) {
			return array();
		}

		$post_ids = array_unique(array_map('absint', $post_ids));
		$placeholders = implode(',', array_fill(0, count($post_ids), '%d'));

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $this->wpdb->get_results($this->wpdb->prepare(
			"SELECT h.*, 
					a.name AS author_name, 
					t.name AS template_title, 
					top.topic_title AS topic_title
			 FROM {$this->history_table} h
			 LEFT JOIN {$this->authors_table} a ON h.author_id = a.id
			 LEFT JOIN {$this->templates_table} t ON h.template_id = t.id
			 LEFT JOIN {$this->topics_table} top ON h.topic_id = top.id
			 WHERE h.post_id IN ({$placeholders}) AND " . AIPS_History_Sql::generation_run_condition('h') . "
			 ORDER BY h.id DESC",
			...$post_ids
		));

		$map = array();
		if (!empty($rows)) {
			foreach ($rows as $row) {
				$pid = (int) $row->post_id;
				if (!isset($map[$pid])) {
					$map[$pid] = (array) $row;
				}
			}
		}

		return $map;
	}

	/**
	 * Get pillar post relationship for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return object|null
	 */
	public function get_pillar_relationship(int $post_id): ?object {
		return $this->wpdb->get_row($this->wpdb->prepare(
			"SELECT * FROM {$this->relationships_table} 
			 WHERE relation_type = 'pillar_spoke' 
			   AND (source_id = %d OR target_id = %d) 
			 LIMIT 1",
			$post_id,
			$post_id
		));
	}

	/**
	 * Set or remove pillar post relationship in relationships table.
	 *
	 * @param int  $post_id    Post ID.
	 * @param int  $cluster_id Cluster ID / representative post ID.
	 * @param bool $is_pillar  True to designate as pillar, false to remove.
	 * @return bool
	 */
	public function set_pillar_relationship(int $post_id, int $cluster_id, bool $is_pillar): bool {
		if ($is_pillar) {
			return (bool) $this->wpdb->replace(
				$this->relationships_table,
				array(
					'source_type'   => 'post',
					'source_id'     => $post_id,
					'target_type'   => 'post',
					'target_id'     => $cluster_id,
					'similarity'    => 1.0000,
					'relation_type' => 'pillar_spoke',
					'updated_at'    => AIPS_DateTime::now()->timestamp(),
				),
				array('%s', '%d', '%s', '%d', '%f', '%s', '%d')
			);
		}

		return (bool) $this->wpdb->delete(
			$this->relationships_table,
			array(
				'source_id'     => $post_id,
				'relation_type' => 'pillar_spoke',
			),
			array('%d', '%s')
		);
	}

	/**
	 * Check whether an exact title already exists for a post type.
	 *
	 * @param string $title     Exact title to check.
	 * @param string $post_type Post type.
	 * @param int    $exclude_post_id Post to ignore, such as a draft being replaced.
	 * @return bool True when a matching title exists.
	 */
	public function post_title_exists(string $title, string $post_type = 'post', int $exclude_post_id = 0): bool {
		$existing_id = $this->wpdb->get_var($this->wpdb->prepare(
			"SELECT ID FROM {$this->wpdb->posts}
			WHERE post_type = %s
			AND post_title = %s
			AND post_status NOT IN ('trash', 'auto-draft', 'inherit')
			AND ID <> %d
			LIMIT 1",
			$post_type,
			$title,
			$exclude_post_id
		));

		return !empty($existing_id);
	}

	/**
	 * Retrieve the post ID matching a given postmeta key/value, or 0 if none exists.
	 *
	 * @param string $meta_key   Postmeta key.
	 * @param string $meta_value Postmeta value.
	 * @return int Post ID or 0.
	 */
	public function get_post_id_by_meta_value(string $meta_key, string $meta_value): int {
		$existing_id = $this->wpdb->get_var($this->wpdb->prepare(
			"SELECT p.ID
			FROM {$this->wpdb->postmeta} pm
			INNER JOIN {$this->wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key = %s
			AND pm.meta_value = %s
			AND p.post_status NOT IN ('trash', 'auto-draft', 'inherit')
			LIMIT 1",
			$meta_key,
			$meta_value
		));

		return !empty($existing_id) ? (int) $existing_id : 0;
  }
  
  /*
	 * Get distinct post IDs that have a 'similar' relationship within a similarity range.
	 *
	 * @param float      $min_similarity Inclusive lower bound.
	 * @param float|null $max_similarity Optional exclusive upper bound.
	 * @return int[]
	 */
	public function get_post_ids_by_similarity_range(float $min_similarity, ?float $max_similarity = null): array {
		if ($max_similarity !== null) {
			$sql = $this->wpdb->prepare(
				"SELECT DISTINCT source_id FROM {$this->relationships_table}
				 WHERE source_type = 'post' AND relation_type = 'similar' AND similarity >= %f AND similarity < %f
				 UNION
				 SELECT DISTINCT target_id FROM {$this->relationships_table}
				 WHERE target_type = 'post' AND relation_type = 'similar' AND similarity >= %f AND similarity < %f",
				$min_similarity,
				$max_similarity,
				$min_similarity,
				$max_similarity
			);
		} else {
			$sql = $this->wpdb->prepare(
				"SELECT DISTINCT source_id FROM {$this->relationships_table}
				 WHERE source_type = 'post' AND relation_type = 'similar' AND similarity >= %f
				 UNION
				 SELECT DISTINCT target_id FROM {$this->relationships_table}
				 WHERE target_type = 'post' AND relation_type = 'similar' AND similarity >= %f",
				$min_similarity,
				$min_similarity
			);
		}

		$ids = $this->wpdb->get_col($sql);
		return !empty($ids) ? array_map('intval', $ids) : array();
	}

	/**
	 * Get distinct post IDs that currently have an embedding record.
	 *
	 * @return int[]
	 */
	public function get_indexed_post_ids(): array {
		$ids = $this->wpdb->get_col(
			"SELECT DISTINCT object_id FROM {$this->embeddings_table} WHERE object_type = 'post' AND object_id > 0"
		);
		return !empty($ids) ? array_map('intval', $ids) : array();
	}

	/**
	 * Apply SQL join and orderby clauses to sort posts by maximum similarity score.
	 *
	 * @param array  $clauses WP_Query posts_clauses array.
	 * @param string $order   Sort direction ('ASC' or 'DESC').
	 * @return array
	 */
	public function apply_similarity_order_clauses(array $clauses, string $order): array {
		$direction = strtoupper($order) === 'ASC' ? 'ASC' : 'DESC';
		$clauses['join'] .= " LEFT JOIN (
			SELECT source_id AS rel_post_id, MAX(similarity) AS max_sim
			FROM {$this->relationships_table}
			WHERE source_type = 'post' AND relation_type = 'similar'
			GROUP BY source_id
		) AS aips_sim ON aips_sim.rel_post_id = {$this->wpdb->posts}.ID";
		$clauses['orderby'] = "COALESCE(aips_sim.max_sim, 0) {$direction}, {$this->wpdb->posts}.post_date DESC";
		return $clauses;
	}
}

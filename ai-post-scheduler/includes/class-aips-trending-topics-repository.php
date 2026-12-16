<?php
/**
 * Trending Topics Repository
 *
 * Handles database operations for trending topics research data.
 * Stores, retrieves, and manages researched trending topics.
 *
 * @package AI_Post_Scheduler
 * @since 1.6.0
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Class AIPS_Trending_Topics_Repository
 *
 * Database access layer for trending topics research.
 * Provides CRUD operations and querying capabilities.
 */
class AIPS_Trending_Topics_Repository {
    
    /**
     * @var wpdb WordPress database instance
     */
    private $wpdb;
    
    /**
     * @var string Trending topics table name
     */
    private $table_name;
    
    /**
     * Initialize the repository.
     */
    public function __construct() {
        global $wpdb;
        $this->wpdb = $wpdb;
        $this->table_name = $wpdb->prefix . 'aips_trending_topics';
    }
    
    /**
     * Get all trending topics with optional filtering.
     *
     * @param array $args {
     *     Optional query arguments.
     *
     *     @type string $niche         Filter by niche.
     *     @type int    $min_score     Minimum relevance score.
     *     @type string $order_by      Order by column (default 'score').
     *     @type string $order         Order direction (default 'DESC').
     *     @type int    $limit         Number of results (default 50).
     *     @type int    $offset        Results offset (default 0).
     *     @type string $date_from     Start date for filtering.
     *     @type bool   $fresh_only    Only return fresh topics (default false).
     * }
     * @return array Array of trending topic records.
     */
    public function get_all($args = array()) {
        $defaults = array(
            'niche' => '',
            'min_score' => 0,
            'order_by' => 'score',
            'order' => 'DESC',
            'limit' => 50,
            'offset' => 0,
            'date_from' => '',
            'fresh_only' => false,
            'status' => '',
        );
        
        $args = wp_parse_args($args, $defaults);
        
        $where = array('1=1');
        $prepare_values = array();
        
        // Filter by niche
        if (!empty($args['niche'])) {
            $where[] = 'niche = %s';
            $prepare_values[] = $args['niche'];
        }
        
        // Filter by minimum score
        if ($args['min_score'] > 0) {
            $where[] = 'score >= %d';
            $prepare_values[] = $args['min_score'];
        }
        
        // Filter by date
        if (!empty($args['date_from'])) {
            $where[] = 'researched_at >= %s';
            $prepare_values[] = $args['date_from'];
        }
        
        // Filter fresh topics only (researched within last 7 days)
        if ($args['fresh_only']) {
            $where[] = 'researched_at >= %d';
            $prepare_values[] = AIPS_DateTime::now()->timestamp() - (7 * DAY_IN_SECONDS);
        }
        
        // Filter by status
        if (!empty($args['status'])) {
            $sanitized_status = sanitize_key($args['status']);
            if ($sanitized_status !== '') {
                $where[] = 'status = %s';
                $prepare_values[] = $sanitized_status;
            }
        }
        
        $where_clause = implode(' AND ', $where);
        
        // Validate order_by column
        $allowed_order_by = array('score', 'opportunity_score', 'researched_at', 'topic', 'niche');
        $order_by = in_array($args['order_by'], $allowed_order_by) ? $args['order_by'] : 'score';
        
        // Validate order direction
        $order = strtoupper($args['order']) === 'ASC' ? 'ASC' : 'DESC';
        
        $query = "SELECT * FROM {$this->table_name} WHERE {$where_clause} ORDER BY {$order_by} {$order} LIMIT %d OFFSET %d";
        $prepare_values[] = absint($args['limit']);
        $prepare_values[] = absint($args['offset']);
        
        if (!empty($prepare_values)) {
            $query = $this->wpdb->prepare($query, $prepare_values);
        }
        
        return $this->wpdb->get_results($query, ARRAY_A);
    }
    
    /**
     * Get a single trending topic by ID.
     *
     * @param int $id Topic ID.
     * @return array|null Topic data or null if not found.
     */
    public function get_by_id($id) {
        $query = $this->wpdb->prepare(
            "SELECT * FROM {$this->table_name} WHERE id = %d",
            $id
        );
        
        return $this->wpdb->get_row($query, ARRAY_A);
    }

    /**
     * Get generated post counts keyed by trending topic ID.
     *
     * Counts posts linked through `_aips_trending_topic_id` post meta.
     *
     * @param array $topic_ids Topic IDs.
     * @return array Map of topic_id => count.
     */
    public function get_generated_post_counts($topic_ids) {
        if (empty($topic_ids) || !is_array($topic_ids)) {
            return array();
        }

        $topic_ids = array_map('absint', $topic_ids);
        $topic_ids = array_values(array_filter($topic_ids, function($id) {
            return $id > 0;
        }));

        if (empty($topic_ids)) {
            return array();
        }

        $post_table = $this->wpdb->posts;
        $postmeta_table = $this->wpdb->postmeta;
        $placeholders = implode(',', array_fill(0, count($topic_ids), '%d'));

        $query = "SELECT CAST(pm.meta_value AS UNSIGNED) AS topic_id, COUNT(DISTINCT p.ID) AS post_count
            FROM {$postmeta_table} pm
            INNER JOIN {$post_table} p ON p.ID = pm.post_id
            WHERE pm.meta_key = %s
            AND CAST(pm.meta_value AS UNSIGNED) IN ({$placeholders})
            AND p.post_type = %s
            AND p.post_status NOT IN ('auto-draft', 'trash')
            GROUP BY topic_id";

        $prepare_values = array_merge(array(AIPS_Post_Manager::META_TRENDING_TOPIC_ID), $topic_ids, array('post'));
        $rows = $this->wpdb->get_results($this->wpdb->prepare($query, $prepare_values), ARRAY_A);

        $counts = array();
        foreach ($rows as $row) {
            $counts[(int) $row['topic_id']] = (int) $row['post_count'];
        }

        return $counts;
    }

    /**
     * Get generated posts linked to a specific trending topic.
     *
     * @param int $topic_id Trending topic ID.
     * @return array List of generated posts.
     */
    public function get_generated_posts_by_topic_id($topic_id) {
        $topic_id = absint($topic_id);

        if ($topic_id <= 0) {
            return array();
        }

        $post_table = $this->wpdb->posts;
        $postmeta_table = $this->wpdb->postmeta;

        $query = $this->wpdb->prepare(
            "SELECT DISTINCT p.ID AS post_id, p.post_title, p.post_status, p.post_date
            FROM {$postmeta_table} pm
            INNER JOIN {$post_table} p ON p.ID = pm.post_id
            WHERE pm.meta_key = %s
            AND CAST(pm.meta_value AS UNSIGNED) = %d
            AND p.post_type = %s
            AND p.post_status NOT IN ('auto-draft', 'trash')
            ORDER BY p.post_date DESC",
            AIPS_Post_Manager::META_TRENDING_TOPIC_ID,
            $topic_id,
            'post'
        );

        return $this->wpdb->get_results($query, ARRAY_A);
    }
    
    /**
     * Get trending topics for a specific niche.
     *
     * @param string $niche  Niche name.
     * @param int    $limit  Number of topics to return.
     * @param int    $days   Only include topics researched within N days.
     * @return array Array of topic records.
     */
    public function get_by_niche($niche, $limit = 20, $days = 30) {
        $cutoff = AIPS_DateTime::now()->timestamp() - (absint($days) * DAY_IN_SECONDS);

        $query = $this->wpdb->prepare(
            "SELECT * FROM {$this->table_name} 
            WHERE niche = %s 
            AND researched_at >= %d
            ORDER BY score DESC, researched_at DESC 
            LIMIT %d",
            $niche,
            $cutoff,
            $limit
        );
        
        return $this->wpdb->get_results($query, ARRAY_A);
    }
    
    /**
     * Get top trending topics across all niches.
     *
     * @param int $count Number of top topics to return.
     * @param int $days  Only consider topics from last N days.
     * @return array Array of top topic records.
     */
    public function get_top_topics($count = 10, $days = 7) {
        $cutoff = AIPS_DateTime::now()->timestamp() - (absint($days) * DAY_IN_SECONDS);

        $query = $this->wpdb->prepare(
            "SELECT * FROM {$this->table_name} 
            WHERE researched_at >= %d
            ORDER BY score DESC, researched_at DESC 
            LIMIT %d",
            $cutoff,
            $count
        );
        
        return $this->wpdb->get_results($query, ARRAY_A);
    }
    
    /**
     * Search topics by keyword.
     *
     * @param string $keyword Search term.
     * @param int    $limit   Number of results.
     * @return array Array of matching topics.
     */
    public function search($keyword, $limit = 20) {
        $search_term = '%' . $this->wpdb->esc_like($keyword) . '%';
        
        $query = $this->wpdb->prepare(
            "SELECT * FROM {$this->table_name} 
            WHERE topic LIKE %s OR keywords LIKE %s OR niche LIKE %s
            ORDER BY score DESC 
            LIMIT %d",
            $search_term,
            $search_term,
            $search_term,
            $limit
        );
        
        return $this->wpdb->get_results($query, ARRAY_A);
    }
    
    /**
     * Save researched topics to database.
     *
     * Prefetches existing topic titles in a single query to avoid N+1 DB calls.
     * Within-batch duplicates are filtered via an in-memory map.
     *
     * @param array  $topics Array of topic data to save.
     * @param string $niche  Niche these topics belong to.
     * @return int|false Number of topics inserted (may be less than input count if some are skipped
     *                   due to validation or duplicates), or false on database error or empty input.
     */
    public function save_research_batch($topics, $niche) {
        if (empty($topics) || !is_array($topics)) {
            return false;
        }

        // Collect candidate titles, filtering obviously invalid entries up-front.
        $candidate_titles = array();
        foreach ($topics as $topic) {
            if (!empty($topic['topic'])) {
                $candidate_titles[] = $topic['topic'];
            }
        }

        if (empty($candidate_titles)) {
            return 0;
        }

        // Prefetch all existing topics for this niche within the dedup window in one query.
        $placeholders = implode(',', array_fill(0, count($candidate_titles), '%s'));
        $existing_rows = $this->wpdb->get_col(
            $this->wpdb->prepare(
                "SELECT topic FROM {$this->table_name}
                WHERE niche = %s
                AND researched_at >= %d
                AND topic IN ({$placeholders})",
                array_merge(array($niche, AIPS_DateTime::now()->timestamp() - (7 * DAY_IN_SECONDS)), $candidate_titles)
            )
        );
        $existing_lower = $existing_rows
            ? array_flip(array_map('strtolower', $existing_rows))
            : array();

        $batch_data = array();
        // Track titles added in this batch to prevent within-batch duplicates.
        $seen_in_batch = array();

        foreach ($topics as $topic) {
            if (empty($topic['topic'])) {
                continue;
            }

            $topic_lower = strtolower($topic['topic']);

            // Skip within-batch duplicates.
            if (isset($seen_in_batch[$topic_lower])) {
                continue;
            }

            // Skip topics that already exist in the database for this niche.
            if (isset($existing_lower[$topic_lower])) {
                continue;
            }

            $seen_in_batch[$topic_lower] = true;

            $batch_data[] = array(
                'niche' => $niche,
                'topic' => $topic['topic'],
                'score' => $topic['score'],
                'opportunity_score' => isset($topic['opportunity_score']) ? $topic['opportunity_score'] : 50,
                'reason' => isset($topic['reason']) ? $topic['reason'] : '',
                'keywords' => isset($topic['keywords']) ? $topic['keywords'] : array(),
                'status' => isset($topic['status']) ? $topic['status'] : 'new',
                'researched_at' => isset($topic['researched_at']) ? absint($topic['researched_at']) : AIPS_DateTime::now()->timestamp(),
            );
        }

        if (empty($batch_data)) {
            return 0;
        }

        $result = $this->create_bulk($batch_data);

        return $result ? count($batch_data) : false;
    }

    /**
     * Create multiple trending topic records in a single query.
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
        $query = "INSERT INTO {$this->table_name} (niche, topic, score, opportunity_score, reason, keywords, status, researched_at) VALUES ";

        foreach ($topics as $data) {
            // Validate required fields.
            $niche = isset($data['niche']) ? sanitize_text_field($data['niche']) : '';
            $topic = isset($data['topic']) ? sanitize_text_field($data['topic']) : '';

            if ($niche === '' || $topic === '') {
                // Skip entries without a valid niche or topic.
                continue;
            }

            $score = isset($data['score']) ? absint($data['score']) : 0;
            $opportunity_score = isset($data['opportunity_score']) && is_numeric($data['opportunity_score'])
                ? min(100, max(1, (int) $data['opportunity_score']))
                : 50;
            $reason = isset($data['reason']) ? sanitize_text_field($data['reason']) : '';

            if (isset($data['keywords'])) {
                $keywords_value = $data['keywords'];
                $keywords_json = is_array($keywords_value)
                    ? wp_json_encode($keywords_value)
                    : $keywords_value;
            } else {
                $keywords_json = '[]';
            }

            $status = 'new';
            if (isset($data['status'])) {
                $sanitized_status = sanitize_key($data['status']);
                if ($sanitized_status !== '') {
                    $status = $sanitized_status;
                }
            }
            $researched_at = isset($data['researched_at']) ? absint($data['researched_at']) : AIPS_DateTime::now()->timestamp();

            array_push(
                $values,
                $niche,
                $topic,
                $score,
                $opportunity_score,
                $reason,
                $keywords_json,
                $status,
                $researched_at
            );
            $placeholders[] = "(%s, %s, %d, %d, %s, %s, %s, %d)";
        }

        if (empty($placeholders)) {
            // No valid rows to insert.
            return false;
        }
        $query .= implode(', ', $placeholders);

        $result = $this->wpdb->query($this->wpdb->prepare($query, $values));

        return $result !== false;
    }
    
    /**
     * Create a new trending topic record.
     *
     * @param array $data {
     *     Topic data.
     *
     *     @type string $niche             Niche/industry.
     *     @type string $topic             Topic title.
     *     @type int    $score             Relevance score (1-100).
     *     @type int    $opportunity_score Estimated competitiveness/opportunity score (1-100).
     *     @type string $reason        Why it's trending.
     *     @type array  $keywords      Related keywords.
     *     @type string $researched_at Research timestamp.
     * }
     * @return int|false Insert ID on success, false on failure.
     */
    public function create($data) {
        $defaults = array(
            'niche' => '',
            'topic' => '',
            'score' => 50,
            'opportunity_score' => 50,
            'reason' => '',
            'keywords' => array(),
            'status' => 'new',
            'researched_at' => AIPS_DateTime::now()->timestamp(),
        );
        
        $data = wp_parse_args($data, $defaults);
        
        // Validate required fields
        if (empty($data['topic']) || empty($data['niche'])) {
            return false;
        }
        
        // Prepare keywords as JSON
        $keywords_json = is_array($data['keywords']) 
            ? wp_json_encode($data['keywords']) 
            : '[]';

        // Normalize status: fall back to 'new' when sanitize_key yields an empty string.
        $status_value = sanitize_key($data['status']);
        if ($status_value === '') {
            $status_value = 'new';
        }
        
        $result = $this->wpdb->insert(
            $this->table_name,
            array(
                'niche' => sanitize_text_field($data['niche']),
                'topic' => sanitize_text_field($data['topic']),
                'score' => absint($data['score']),
                'opportunity_score' => is_numeric($data['opportunity_score'])
                    ? min(100, max(1, (int) $data['opportunity_score']))
                    : 50,
                'reason' => sanitize_text_field($data['reason']),
                'keywords' => $keywords_json,
                'status' => $status_value,
                'researched_at' => absint($data['researched_at']),
            ),
            array('%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d')
        );
        
        if ($result === false) {
            return false;
        }
        
        return $this->wpdb->insert_id;
    }
    
    /**
     * Update an existing trending topic record.
     *
     * @param int   $id   Topic ID.
     * @param array $data Updated data fields.
     * @return bool True on success, false on failure.
     */
    public function update($id, $data) {
        $allowed_fields = array('topic', 'score', 'opportunity_score', 'reason', 'keywords', 'niche', 'status');
        $update_data = array();
        $format = array();

        foreach ($allowed_fields as $field) {
            if (isset($data[$field])) {
                if ($field === 'keywords') {
                    $update_data[$field] = is_array($data[$field])
                        ? wp_json_encode($data[$field])
                        : $data[$field];
                    $format[] = '%s';
                } elseif ($field === 'score') {
                    $update_data[$field] = absint($data[$field]);
                    $format[] = '%d';
                } elseif ($field === 'opportunity_score') {
                    if (!is_numeric($data[$field])) {
                        continue;
                    }
                    $update_data[$field] = min(100, max(1, (int) $data[$field]));
                    $format[] = '%d';
                } elseif ($field === 'status') {
                    $sanitized_status = sanitize_key($data[$field]);
                    if ($sanitized_status === '') {
                        // Skip empty/invalid status values; do not overwrite existing status.
                        continue;
                    }
                    $update_data[$field] = $sanitized_status;
                    $format[] = '%s';
                } else {
                    $update_data[$field] = sanitize_text_field($data[$field]);
                    $format[] = '%s';
                }
            }
        }
        
        if (empty($update_data)) {
            return false;
        }
        
        $result = $this->wpdb->update(
            $this->table_name,
            $update_data,
            array('id' => $id),
            $format,
            array('%d')
        );
        
        return $result !== false;
    }

    /**
     * Update status for multiple trending topics.
     *
     * @param array  $ids    Topic IDs.
     * @param string $status New status value.
     * @return int|false Number of updated rows, 0 for no valid IDs, or false on error.
     */
    public function update_status_bulk($ids, $status) {
        if (empty($ids) || !is_array($ids)) {
            return 0;
        }

        $ids = array_map('absint', $ids);
        $ids = array_values(array_filter($ids, function($id) {
            return $id > 0;
        }));

        if (empty($ids)) {
            return 0;
        }

        $sanitized_status = sanitize_key($status);
        if ($sanitized_status === '') {
            return false;
        }

        $id_placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $query = "UPDATE {$this->table_name} SET status = %s WHERE id IN ({$id_placeholders})";
        $prepare_values = array_merge(array($sanitized_status), $ids);

        $prepared_query = $this->wpdb->prepare($query, $prepare_values);

        return $this->wpdb->query($prepared_query);
    }
    
    /**
     * Delete a trending topic record.
     *
     * @param int $id Topic ID.
     * @return bool True on success, false on failure.
     */
    public function delete($id) {
        $result = $this->wpdb->delete(
            $this->table_name,
            array('id' => $id),
            array('%d')
        );
        
        return $result !== false;
    }
    
    /**
     * Delete all topics for a specific niche.
     *
     * @param string $niche Niche name.
     * @return int|false Number of deleted records, or false on failure.
     */
    public function delete_by_niche($niche) {
        $result = $this->wpdb->delete(
            $this->table_name,
            array('niche' => $niche),
            array('%s')
        );
        
        return $result;
    }
    
    /**
     * Delete multiple trending topics by ID.
     *
     * @param array $ids Array of topic IDs.
     * @return int|false Number of deleted records, or false on failure.
     */
    public function delete_bulk($ids) {
        if (empty($ids)) {
            return 0;
        }

        // Sanitize IDs and remove any invalid (zero) values
        $ids = array_map('absint', $ids);
        $ids = array_filter($ids, function ($id) {
            return $id > 0;
        });

        if (empty($ids)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        $query = $this->wpdb->prepare(
            "DELETE FROM {$this->table_name} WHERE id IN ($placeholders)",
            $ids
        );

        return $this->wpdb->query($query);
    }
    
    /**
     * Get statistics about researched topics.
     *
     * @return array Statistics data.
     */
    public function get_stats() {
        $stats = array(
            'total_topics' => 0,
            'niches_count' => 0,
            'avg_score' => 0,
            'recent_research_count' => 0,
        );
        
        // Total topics
        $total = $this->wpdb->get_var("SELECT COUNT(*) FROM {$this->table_name}");
        $stats['total_topics'] = absint($total);
        
        // Unique niches
        $niches = $this->wpdb->get_var("SELECT COUNT(DISTINCT niche) FROM {$this->table_name}");
        $stats['niches_count'] = absint($niches);
        
        // Average score
        $avg = $this->wpdb->get_var("SELECT AVG(score) FROM {$this->table_name}");
        $stats['avg_score'] = round(floatval($avg), 2);
        
        // Recent research (last 7 days)
        $recent_cutoff = AIPS_DateTime::now()->timestamp() - (7 * DAY_IN_SECONDS);
        $recent = $this->wpdb->get_var(
            $this->wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table_name} 
                WHERE researched_at >= %d",
                $recent_cutoff
            )
        );
        $stats['recent_research_count'] = absint($recent);
        
        return $stats;
    }
    
    /**
     * Get statistics for a specific niche.
     *
     * @param string $niche Niche name.
            FROM {$this->table_name}
            WHERE niche = %s",
            $niche
        );
        
        $result = $this->wpdb->get_row($query, ARRAY_A);
        
        if ($result) {
            $stats['topic_count'] = absint($result['topic_count']);
            $stats['avg_score'] = round(floatval($result['avg_score']), 2);
            $stats['highest_score'] = absint($result['highest_score']);
            $stats['latest_research'] = $result['latest_research'];
        }
        
        return $stats;
    }
    
    /**
     * Check if a topic already exists.
     *
     * Prevents duplicate research entries.
     *
     * @param string $topic Topic title.
     * @param string $niche Niche name.
     * @param int    $days  Consider duplicates within N days.
     * @return bool True if exists, false otherwise.
     */
    public function topic_exists($topic, $niche, $days = 7) {
        $cutoff = AIPS_DateTime::now()->timestamp() - (absint($days) * DAY_IN_SECONDS);

        $query = $this->wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table_name} 
            WHERE topic = %s 
            AND niche = %s
            AND researched_at >= %d",
            $topic,
            $niche,
            $cutoff
        );
        
        $count = $this->wpdb->get_var($query);
        
        return absint($count) > 0;
    }
    
    /**
     * Get list of all niches with topic counts.
     *
     * @return array Array of niches with counts.
     */
    public function get_niche_list() {
        $query = "SELECT niche, COUNT(*) as count 
                  FROM {$this->table_name} 
                  GROUP BY niche 
                  ORDER BY count DESC";
        
        return $this->wpdb->get_results($query, ARRAY_A);
    }
}

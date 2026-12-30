<?php
/**
 * History Repository
 *
 * Database abstraction layer for history operations.
 * Provides a clean interface for CRUD operations on the history table.
 *
 * @package AI_Post_Scheduler
 * @since 1.5.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

if (!trait_exists('AIPS_History_Cacheable_Repository')) {
    require_once __DIR__ . '/trait-aips-history-cacheable-repository.php';
}

/**
 * Class AIPS_History_Repository
 *
 * Repository pattern implementation for history data access.
 * Encapsulates all database operations related to generation history.
 */
class AIPS_History_Repository implements AIPS_History_Repository_Interface {
    use AIPS_History_Cacheable_Repository;

    /**
     * Default maximum rows collapsed into a single History group.
     */
    const GROUP_MAX_ROWS = 50;

    /**
     * How many (id, method, sort value) rows to scan per query when planning a collapsed page.
     */
    const COLLAPSE_SCAN_BATCH = 2000;

    /** Extra batches scanned past the requested page to size the pager before giving up on an exact total. */
    const COLLAPSE_LOOKAHEAD_BATCHES = 2;

    /**
     * Get the shared singleton instance.
     *
     * @return self
     */
    public static function instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * @var string The history table name (with prefix)
     */
    private $table_name;
    private $table_name_log;
	private $schedule_table;
    
    /**
     * @var wpdb WordPress database abstraction object
     */
    private $wpdb;

    /**
     * @var self|null Singleton instance.
     */
    private static $instance = null;
    
    /**
     * Initialize the repository.
     */
    public function __construct() {
        global $wpdb;
        $this->wpdb = $wpdb;
        $this->table_name = $wpdb->prefix . 'aips_history';
        $this->table_name_log = $wpdb->prefix . 'aips_history_log';
        $this->schedule_table = $wpdb->prefix . 'aips_schedule';
    }

    /**
     * Count completed generations for a schedule.
     *
     * @param int|object $schedule Schedule ID or schedule object.
     * @return int
     */
    public function count_completed_for_schedule($schedule) {
        if (is_numeric($schedule)) {
            $schedule_id = absint($schedule);
            if (!$schedule_id) {
                return 0;
            }

            $schedule = $this->wpdb->get_row($this->wpdb->prepare(
                "SELECT id, template_id FROM {$this->schedule_table} WHERE id = %d",
                $schedule_id
            ));
        } else {
            if (!is_object($schedule) || empty($schedule->id)) {
                return 0;
            }

            $schedule_id = absint($schedule->id);

            if (empty($schedule->template_id)) {
                $schedule = $this->wpdb->get_row($this->wpdb->prepare(
                    "SELECT id, template_id FROM {$this->schedule_table} WHERE id = %d",
                    $schedule_id
                ));
            }
        }

        if (!$schedule || empty($schedule->template_id)) {
            return 0;
        }

        return $this->cache_read(
            'history.get_schedule_completed_count',
            array( 'schedule_id' => $schedule_id ),
            function() use ( $schedule, $schedule_id ) {
                $generation_cond = AIPS_History_Sql::generation_run_condition();
                $count = $this->wpdb->get_var($this->wpdb->prepare(
                    "SELECT COALESCE(COUNT(*), 0) FROM {$this->table_name}
                    WHERE template_id = %d
                    AND status = %s
                    AND {$generation_cond}
                    AND created_at >= (
                        SELECT created_at FROM {$this->schedule_table} WHERE id = %d
                    )",
                    (int) $schedule->template_id,
                    'completed',
                    $schedule_id
                ));

                return max(0, (int) $count);
            }
        );
    }

    /**
     * Invalidate the cached completed-count for a schedule.
     *
     * @param int $schedule_id Schedule ID.
     * @return void
     */
    public function invalidate_schedule_completed_count_cache($schedule_id) {
        $this->invalidate_cache_domain( 'history', array( 'schedule_id' => absint( $schedule_id ) ), 'schedule_count_invalidated' );
    }

    /**
     * Get auxiliary creation methods.
     * @return mixed
     */
    private function get_auxiliary_creation_methods() {
        return array_merge(
            AIPS_History_Event_Recorder::lifecycle_creation_methods(),
            array('notification_sent')
        );
    }

    /**
     * Creation-method LIKE patterns that define each non-default history domain.
     *
     * @return array<string,string> Domain key => SQL LIKE pattern.
     */
    private function get_domain_patterns() {
        return array(
            'content_indexing' => '%content_index%',
            'author_topics' => 'author_topic%',
            'research' => '%research%',
            'sources' => '%source%',
            'embeddings' => '%embedding%',
            'internal_links' => '%internal_link%',
            'batch_jobs' => '%batch%',
            'post_review' => 'post_review_action',
        );
    }

    /**
     * Attach last_activity_at and effective_status to rows.
     *
     * Only processing rows need a lookup, so this stays cheap on a paginated page.
     *
     * @param array $rows History rows (modified in place).
     * @return void
     */
    private function attach_effective_status(array $rows) {
        $processing_ids = array();
        foreach ($rows as $row) {
            $row->effective_status = isset($row->status) ? (string) $row->status : '';
            if ($row->effective_status === 'processing') {
                $processing_ids[] = (int) $row->id;
            }
        }

        if (empty($processing_ids)) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($processing_ids), '%d'));
        $activity     = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT history_id, MAX(timestamp) AS last_log FROM {$this->table_name_log} WHERE history_id IN ({$placeholders}) GROUP BY history_id",
            $processing_ids
        ), OBJECT_K);

        $now = AIPS_DateTime::now()->timestamp();
        foreach ($rows as $row) {
            if ($row->effective_status !== 'processing') {
                continue;
            }
            $last_log              = isset($activity[(int) $row->id]) ? (int) $activity[(int) $row->id]->last_log : 0;
            $row->last_activity_at = max((int) $row->created_at, $last_log);
            $row->effective_status = AIPS_History_Stalled_Policy::resolve_effective_status('processing', isset($row->creation_method) ? $row->creation_method : '', $row->last_activity_at, $now);
        }
    }

    /**
     * Build the shared WHERE clause for history listing queries.
     *
     * @param array $args            Normalised get_history() arguments.
     * @param array $domain_patterns Domain key => LIKE pattern map.
     * @return array{0:string,1:array} Tuple of [where_sql, where_args].
     */
    private function build_history_where($args, $domain_patterns) {
        // Build where clauses
        $where_clauses = array("1=1");
        $where_args = array();

        if (!empty($args['record_kind'])) {
            $where_clauses[] = AIPS_History_Sql::kind_condition($args['record_kind'], 'h');
        } elseif (!empty($args['domain']) && sanitize_key($args['domain']) === 'post_review') {
            // Explicit post review event domain requested.
        } elseif (!empty($args['creation_method']) && in_array($args['creation_method'], AIPS_History_Record_Kind::event_creation_methods(), true)) {
            // Explicit event creation method filter requested.
        } else {
            // Default list hides all event rows (lifecycle containers, notifications, review actions, wrappers).
            $where_clauses[] = AIPS_History_Sql::kind_condition(array(AIPS_History_Record_Kind::GENERATION, AIPS_History_Record_Kind::JOB), 'h');
        }
        // Keep excluding legacy orphaned containers that have no contextual linkage.
        $where_clauses[] = AIPS_History_Sql::has_context_condition('h');

        if (!empty($args['status'])) {
            if ($args['status'] === 'completed') {
                $where_clauses[] = "(h.status = %s OR h.status = 'indexed')";
                $where_args[] = 'completed';
            } elseif ($args['status'] === 'in_progress') {
                // Raw processing rows, stalled or not (used to resume an open container).
                $where_clauses[] = "h.status = 'processing'";
            } elseif ($args['status'] === 'generated') {
                // Runs that produced output: completed, partial, or indexed.
                // Restrict to generation rows so completed jobs with a post_id
                // do not appear on Generated Posts.
                $where_clauses[] = "h.status IN ('completed', 'partial', 'indexed')";
                $where_clauses[] = AIPS_History_Sql::generation_run_condition('h');
            } elseif ($args['status'] === 'stalled') {
                list($stalled_sql, $stalled_args) = AIPS_History_Sql::stalled_condition('h');
                $where_clauses[] = $stalled_sql;
                $where_args      = array_merge($where_args, $stalled_args);
            } elseif ($args['status'] === 'processing') {
                // A run that has gone idle is Stalled, not Processing.
                list($stalled_sql, $stalled_args) = AIPS_History_Sql::stalled_condition('h');
                $where_clauses[] = "(h.status = 'processing' AND NOT {$stalled_sql})";
                $where_args      = array_merge($where_args, $stalled_args);
            } else {
                $where_clauses[] = "h.status = %s";
                $where_args[] = $args['status'];
            }
        }

        if (!empty($args['creation_method'])) {
            // Legacy rows may have an empty creation_method; they still match any type.
            // Same rows as COALESCE(h.creation_method, '') = '', written so the
            // (record_kind, creation_method, created_at) index can serve the filter.
            $where_clauses[] = "(h.creation_method = %s OR h.creation_method = '' OR h.creation_method IS NULL)";
            $where_args[] = (string) $args['creation_method'];
        }

        if (!empty($args['template_id'])) {
            $where_clauses[] = "h.template_id = %d";
            $where_args[] = $args['template_id'];
        }

        if (!empty($args['campaign_id'])) {
            $where_clauses[] = "h.campaign_id = %d";
            $where_args[] = $args['campaign_id'];
        }

        if (!empty($args['author_id'])) {
            $where_clauses[] = "h.author_id = %d";
            $where_args[] = $args['author_id'];
        }

        if (!empty($args['post_type'])) {
            $where_clauses[] = "h.post_type = %s";
            $where_args[] = sanitize_key($args['post_type']);
        }

        if (!empty($args['correlation_id'])) {
            $where_clauses[] = "h.correlation_id = %s";
            $where_args[] = sanitize_text_field((string) $args['correlation_id']);
        }

        if (!empty($args['domain'])) {
            $domain = sanitize_key($args['domain']);

            if (isset($domain_patterns[$domain])) {
                $where_clauses[] = "COALESCE(h.creation_method, '') LIKE %s";
                $where_args[] = $domain_patterns[$domain];
            } elseif ($domain === 'generation_runs') {
                // Exactly the rows the run statistics count.
                $where_clauses[] = AIPS_History_Sql::generation_run_condition('h');
            } elseif ($domain === 'background_jobs') {
                $where_clauses[] = AIPS_History_Sql::background_job_condition('h');
            } elseif ($domain === 'post_generation') {
                $post_generation_clauses = array();
                foreach ($domain_patterns as $pattern) {
                    $post_generation_clauses[] = "COALESCE(h.creation_method, '') LIKE %s";
                    $where_args[] = $pattern;
                }
                $where_clauses[] = 'NOT (' . implode(' OR ', $post_generation_clauses) . ')';
            }
        }

        if (!empty($args['actor'])) {
            $actor = sanitize_key($args['actor']);

            if ($actor === 'admin') {
                $where_clauses[] = "(COALESCE(h.creation_method, '') LIKE %s OR COALESCE(h.creation_method, '') LIKE %s)";
                $where_args[] = '%manual%';
                $where_args[] = '%admin%';
            } elseif ($actor === 'system') {
                $where_clauses[] = "(COALESCE(h.creation_method, '') NOT LIKE %s AND COALESCE(h.creation_method, '') NOT LIKE %s)";
                $where_args[] = '%manual%';
                $where_args[] = '%admin%';
            }
        }

        if (!empty($args['date_from'])) {
            $date_from = sanitize_text_field($args['date_from']);
            $date_from_ts = strtotime($date_from . ' 00:00:00');

            if ($date_from_ts !== false) {
                $where_clauses[] = "h.created_at >= %d";
                $where_args[] = $date_from_ts;
            }
        }

        if (!empty($args['date_to'])) {
            $date_to = sanitize_text_field($args['date_to']);
            $date_to_ts = strtotime($date_to . ' 23:59:59');

            if ($date_to_ts !== false) {
                $where_clauses[] = "h.created_at <= %d";
                $where_args[] = $date_to_ts;
            }
        }

        if (!empty($args['search'])) {
            $where_clauses[] = "h.generated_title LIKE %s";
            $where_args[] = '%' . $this->wpdb->esc_like($args['search']) . '%';
        }

        $where_sql = implode(' AND ', $where_clauses);

        return array($where_sql, $where_args);
    }

    /**
     * Get paginated history with optional filtering.
     *
     * @param array $args {
     *     Optional. Query arguments.
     *
     *     @type int    $per_page    Number of items per page. Default 20.
     *     @type int    $page        Current page number. Default 1.
     *     @type string $status      Filter by status. Default empty.
     *     @type string $search      Search term for title. Default empty.
     *     @type int    $template_id Filter by template ID. Default 0.
     *     @type string $orderby     Column to order by. Default 'created_at'.
     *     @type string $order       Order direction (ASC/DESC). Default 'DESC'.
     *     @type bool   $collapse    Paginate by display entries instead of rows: adjacent rows with the
     *                               same creation method form one entry (a group), so a page holds
     *                               `per_page` entries. Default false (row-based LIMIT/OFFSET).
     *     @type bool   $lazy_groups Fetch summaries for grouped list entries. Default false.
     *     @type int    $group_max_rows Maximum rows per collapsed group (min 2). Default GROUP_MAX_ROWS.
     * }
     * @return array {
     *     @type array $items         Array of history items (every row on the page).
     *     @type int   $total         Total number of rows matching the filters.
     *     @type int   $pages         Total number of pages (entry-based when collapsing).
     *     @type int   $current_page  Current page number.
     *     @type int   $total_entries Total display entries. Only present when collapsing.
     *     @type int   $group_max_rows Normalised group cap used. Only present when collapsing.
     * }
     */
    public function get_history($args = array()) {
        $defaults = array(
            'per_page' => 50,
            'page' => 1,
            'status' => '',
            'search' => '',
            'template_id' => 0,
            'campaign_id' => 0,
            'author_id' => 0,
            'creation_method' => '',
            'domain' => '',
            'record_kind' => '',
            'actor' => '',
            'post_type' => '',
            'correlation_id' => '',
            'date_from' => '',
            'date_to' => '',
            'orderby' => 'created_at',
            'order' => 'DESC',
            'fields' => 'all',
            'collapse' => false,
            'lazy_groups' => false,
            'group_max_rows' => self::GROUP_MAX_ROWS,
        );

        $args = wp_parse_args($args, $defaults);
        $args['per_page'] = max(1, (int) $args['per_page']);
        $args['page'] = max(1, (int) $args['page']);
        $args['group_max_rows'] = max(2, (int) $args['group_max_rows']);

        $offset = ($args['page'] - 1) * $args['per_page'];

        $domain_patterns = $this->get_domain_patterns();

		$fields_sql = $this->history_fields($args['fields'], $domain_patterns);
        list($where_sql, $where_args) = $this->build_history_where($args, $domain_patterns);

        // Validate orderby and order
        $orderby = in_array($args['orderby'], array('created_at', 'completed_at', 'status')) ? $args['orderby'] : 'created_at';
        $order = strtoupper($args['order']) === 'ASC' ? 'ASC' : 'DESC';

        $templates_table = $this->wpdb->prefix . 'aips_templates';

        // Query for items
		$lazy = !empty($args['collapse']) && !empty($args['lazy_groups']) && $args['fields'] === 'list';
        $collapse_plan = null;
        if (!empty($args['collapse'])) {
            // Entry-based pagination: a page is `per_page` display entries (collapsed groups or single rows),
            // so the rows to hydrate are picked by the planner rather than by LIMIT/OFFSET.
            $collapse_plan = $this->plan_collapsed_page($where_sql, $where_args, $orderby, $order, $args);
            // The scan reached the end, so the total is exact: show the last real page
            // when the requested one is past it.
            $last_page = max(1, (int) ceil($collapse_plan['total_entries'] / $args['per_page']));
            if (empty($collapse_plan['estimated']) && $args['page'] > $last_page) {
                $args['page']  = $last_page;
                $collapse_plan = $this->plan_collapsed_page($where_sql, $where_args, $orderby, $order, $args);
            }
            $page_ids = $collapse_plan['ids'];
			if ($lazy) {
				$results = $this->get_page_summaries($page_ids, $args['group_max_rows']);
			} elseif (empty($page_ids)) {
                $results = array();
            } else {
                $ids_in = implode(',', array_fill(0, count($page_ids), '%d'));
                $results = $this->wpdb->get_results($this->wpdb->prepare("
                    SELECT $fields_sql
                    FROM {$this->table_name} h
                    LEFT JOIN {$templates_table} t ON h.template_id = t.id
                    WHERE h.id IN ({$ids_in})
                    ORDER BY h.$orderby $order, h.id $order
                ", $page_ids));
            }
        } else {
            $query_args = $where_args;
            $query_args[] = $args['per_page'];
            $query_args[] = $offset;

            $results = $this->wpdb->get_results($this->wpdb->prepare("
                SELECT $fields_sql
                FROM {$this->table_name} h
                LEFT JOIN {$templates_table} t ON h.template_id = t.id
                WHERE $where_sql
                ORDER BY h.$orderby $order, h.id $order
                LIMIT %d OFFSET %d
            ", $query_args));
        }

        // If 'list' fields were requested, attach aggregated log statistics for the paginated slice only.
        // This replaces the full-table log aggregation subquery that previously caused severe performance degradation.
		if (!empty($results) && $args['fields'] === 'list' && !$lazy) {
			$this->attach_log_stats($results);
		}

        if (!empty($results)) {
            $this->attach_effective_status($results);
        }

        if ($collapse_plan !== null) {
            $pages = (int) ceil($collapse_plan['total_entries'] / $args['per_page']);
            if (!empty($collapse_plan['estimated'])) {
                // The entries counted so far are a minimum: keep offering "next" until
                // the scan reaches the end.
                $pages = max($pages, $args['page'] + 1);
            }

            return array(
                'items' => $results,
                'total' => $collapse_plan['total_rows'],
                'total_entries' => $collapse_plan['total_entries'],
                'pages' => $pages,
                'current_page' => $args['page'],
                'group_max_rows' => (int) $args['group_max_rows'],
                'total_estimated' => !empty($collapse_plan['estimated']),
            );
        }

        // Query for total count
        if (!empty($where_args)) {
            $total = $this->wpdb->get_var($this->wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table_name} h WHERE $where_sql",
                $where_args
            ));
        } else {
            $total = $this->wpdb->get_var("SELECT COUNT(*) FROM {$this->table_name} h WHERE $where_sql");
        }

        return array(
            'items' => $results,
            'total' => (int) $total,
            'pages' => ceil($total / $args['per_page']),
            'current_page' => $args['page'],
        );
    }

	/** Build the same field projection for page and expansion queries. */
	private function history_fields($fields, array $domain_patterns): string {
        $event_domain_case_parts = array('CASE');
        foreach ($domain_patterns as $domain_key => $domain_pattern) {
            $event_domain_case_parts[] = sprintf(
                "WHEN COALESCE(h.creation_method, '') LIKE '%s' THEN '%s'",
                esc_sql($domain_pattern),
                esc_sql($domain_key)
            );
        }
        $event_domain_case_parts[] = "ELSE 'post_generation'";
        $event_domain_case_parts[] = 'END';
        $event_domain_case_sql = str_replace('%', '%%', implode("\n", $event_domain_case_parts));
        $event_label_case_sql = "CASE
                WHEN h.generated_title IS NOT NULL AND h.generated_title <> '' THEN h.generated_title
                WHEN h.topic_id IS NOT NULL THEN CONCAT('Topic #', h.topic_id)
                WHEN h.post_id IS NOT NULL THEN CONCAT('Post #', h.post_id)
                WHEN COALESCE(h.creation_method, '') LIKE '%content_index%' THEN 'Content Indexing'
                ELSE 'Generation Event'
            END";
        $actor_type_case_sql = "CASE
                WHEN COALESCE(h.creation_method, '') LIKE '%manual%' OR COALESCE(h.creation_method, '') LIKE '%admin%' THEN 'admin'
                ELSE 'system'
            END";

        // Build select fields
        if ($fields === 'list') {
            $fields_sql = "h.id, h.uuid, h.correlation_id, h.post_id, h.post_type, h.template_id, h.campaign_id, h.author_id, h.topic_id, h.status, h.generated_title, h.created_at, h.error_message, h.completed_at, h.creation_method,
                {$event_domain_case_sql} AS event_domain,
                {$event_label_case_sql} AS event_label,
                {$actor_type_case_sql} AS actor_type,
                t.name as template_name,
                CASE WHEN h.completed_at > 0 AND h.completed_at >= h.created_at THEN h.completed_at - h.created_at ELSE NULL END AS duration_seconds";
        } elseif ($fields === 'all') {
            // Include longtext fields only when 'all' is explicitly requested or defaulted to, to prevent breaking changes
            $fields_sql = "h.id, h.uuid, h.correlation_id, h.post_id, h.post_type, h.template_id, h.campaign_id, h.status, h.generated_title, h.error_message, h.created_at, h.completed_at, h.author_id, h.topic_id, h.creation_method, h.prompt, h.generated_content, h.generation_log,
                {$event_domain_case_sql} AS event_domain,
                {$event_label_case_sql} AS event_label,
                {$actor_type_case_sql} AS actor_type,
                t.name as template_name";
        } else {
            // For specifically 'performance' or any other restricted fields
            $fields_sql = "h.id, h.uuid, h.correlation_id, h.post_id, h.post_type, h.template_id, h.campaign_id, h.status, h.generated_title, h.error_message, h.created_at, h.completed_at, h.author_id, h.topic_id, h.creation_method, h.prompt, t.name as template_name";
        }

		return $fields_sql;
	}

	/** Attach log details only for rows being rendered. */
	private function attach_log_stats(array $results): void {
        $history_ids = array_map('intval', wp_list_pluck($results, 'id'));
        if (!empty($history_ids)) {
            $history_ids_in = implode(',', array_fill(0, count($history_ids), '%d'));
            $log_stats = $this->wpdb->get_results($this->wpdb->prepare("
                SELECT history_id,
                    SUM(CASE WHEN history_type_id = 3 THEN 1 ELSE 0 END) AS warning_count,
                    SUM(CASE WHEN history_type_id = 2 THEN 1 ELSE 0 END) AS error_count,
                    SUM(CASE WHEN history_type_id = 5 THEN 1 ELSE 0 END) AS ai_call_count,
                    LEFT(SUBSTRING_INDEX(GROUP_CONCAT(details ORDER BY timestamp DESC SEPARATOR '||'), '||', 1), 180) AS latest_message
                FROM {$this->table_name_log}
                WHERE history_id IN ({$history_ids_in})
                GROUP BY history_id
            ", $history_ids), OBJECT_K);

            foreach ($results as $item) {
                $hid = (int) $item->id;
                if (isset($log_stats[$hid])) {
                    $item->warning_count  = (int) $log_stats[$hid]->warning_count;
                    $item->error_count    = (int) $log_stats[$hid]->error_count;
                    $item->ai_call_count  = (int) $log_stats[$hid]->ai_call_count;
                    $item->latest_message = $log_stats[$hid]->latest_message;
                } else {
                    $item->warning_count  = 0;
                    $item->error_count    = 0;
                    $item->ai_call_count  = 0;
                    $item->latest_message = null;
                }
            }
        }
	}

	/** Hydrate specific list rows in the order captured by the page. */
	public function get_list_rows(array $ids, bool $resolve_status = true): array {
		if (!$ids) {
			return array();
		}
		$fields = $this->history_fields('list', $this->get_domain_patterns());
		$in = implode(',', array_fill(0, count($ids), '%d'));
		$rows = $this->wpdb->get_results($this->wpdb->prepare("
			SELECT $fields FROM {$this->table_name} h
			LEFT JOIN {$this->wpdb->prefix}aips_templates t ON h.template_id = t.id
			WHERE h.id IN ($in)", $ids), OBJECT_K);
		$items = array();
		foreach ($ids as $id) {
			if (isset($rows[$id])) {
				$items[] = $rows[$id];
			}
		}
		$this->attach_log_stats($items);
		if ($resolve_status && $items) {
			$this->attach_effective_status($items);
		}
		return $items;
	}

	/** Fetch group metadata, then hydrate only the singles on this page. */
	private function get_page_summaries(array $ids, int $cap): array {
		if (!$ids) {
			return array();
		}
		$in = implode(',', array_fill(0, count($ids), '%d'));
		$rows = $this->wpdb->get_results($this->wpdb->prepare("
			SELECT id, creation_method, post_type, status, created_at
			FROM {$this->table_name} WHERE id IN ($in)", $ids), OBJECT_K);
		$ordered = array();
		$keys = array();
		foreach ($ids as $id) {
			if (isset($rows[$id])) {
				$ordered[] = $rows[$id];
				$keys[] = self::normalize_method_key($rows[$id]->creation_method);
			}
		}

		$singles = array();
		$offset = 0;
		foreach (self::plan_entry_sizes($keys, $cap) as $size) {
			if ($size === 1) {
				$singles[$ordered[$offset]->id] = $offset;
			}
			$offset += $size;
		}
		$details = $this->get_list_rows(array_keys($singles), false);
		if (count($details) !== count($singles)) {
			// A concurrent deletion can change group boundaries. Rehydrate surviving rows.
			return $this->get_list_rows($ids, false);
		}
		foreach ($details as $row) {
			$ordered[$singles[$row->id]] = $row;
		}
		return $ordered;
	}

    /**
     * Normalise a creation method to the key used for grouping.
     *
     * Mirrors the SQL expression COALESCE(NULLIF(creation_method, ''), 'post_generation').
     *
     * @param mixed $method Raw creation_method value.
     * @return string
     */
    public static function normalize_method_key($method) {
        $method = (string) $method;
        return $method === '' ? 'post_generation' : $method;
    }

    /**
     * Split an ordered list of creation-method keys into collapsed-entry sizes.
     *
     * Adjacent rows sharing a key form a run. Runs are chunked into groups of at
     * most $max_rows; a chunk of 1 is a single (ungrouped) entry. This is the one
     * definition of "what is an entry" shared by pagination and rendering.
     *
     * @param string[] $keys     Normalised creation-method keys in display order.
     * @param int      $max_rows Maximum rows per collapsed group (min 2).
     * @return int[] Row count of each entry, in display order.
     */
    public static function plan_entry_sizes(array $keys, $max_rows = self::GROUP_MAX_ROWS) {
        $max_rows = max(2, (int) $max_rows);
        $sizes    = array();
        $run      = 0;
        $prev     = null;

        foreach ($keys as $key) {
            if ($prev !== null && $key !== $prev) {
                self::push_run_sizes($sizes, $run, $max_rows);
                $run = 0;
            }
            $run++;
            $prev = $key;
        }
        if ($run > 0) {
            self::push_run_sizes($sizes, $run, $max_rows);
        }

        return $sizes;
    }

    /**
     * Append the chunk sizes for one run of identical rows.
     *
     * @param int[] $sizes    Sizes accumulator (by reference).
     * @param int   $run      Run length.
     * @param int   $max_rows Chunk cap.
     * @return void
     */
    private static function push_run_sizes(array &$sizes, $run, $max_rows) {
        while ($run > 0) {
            $chunk   = min($run, $max_rows);
            $sizes[] = $chunk;
            $run    -= $chunk;
        }
    }

    /**
     * Work out which history rows belong on a collapsed page.
     *
     * Scans only (id, normalised creation method, sort value) for the filtered set, builds the
     * entry plan, and returns the ids of the rows covered by the requested page of
     * `per_page` entries.
     *
     * @param string $where_sql  Shared WHERE clause.
     * @param array  $where_args Placeholder values for the WHERE clause.
     * @param string $orderby    Validated order column.
     * @param string $order      Validated direction.
     * @param array  $args       Normalised get_history() arguments.
     * @return array{ids:int[],total_rows:int,total_entries:int}
     */
    private function plan_collapsed_page($where_sql, array $where_args, $orderby, $order, array $args) {
        $max_rows     = max(2, (int) $args['group_max_rows']);
        $per_page     = (int) $args['per_page'];
        $first_entry  = ((int) $args['page'] - 1) * $per_page;
        $last_entry   = $first_entry + $per_page;
        $batch        = self::COLLAPSE_SCAN_BATCH;

        $page_ids       = array();
        $total_rows     = 0;
        $total_entries  = 0;
        $run            = 0;
        $prev           = null;
        $run_ids        = array();
		$cursor = '';
		$cursor_args = array();
		$comparison = $order === 'ASC' ? '>' : '<';
		$value_format = $orderby === 'status' ? '%s' : '%d';

		// Exact entry totals require the entire filtered sequence. Seek past the
		// last tuple instead of repeatedly skipping an increasing OFFSET.
		$truncated        = false;
		$lookahead_left   = self::COLLAPSE_LOOKAHEAD_BATCHES;
		do {
			$select = "SELECT h.id, COALESCE(NULLIF(h.creation_method, ''), 'post_generation') AS method_key, h.{$orderby}
				FROM {$this->table_name} h
				WHERE ({$where_sql}) {$cursor}
				ORDER BY h.{$orderby} {$order}, h.id {$order}
				LIMIT %d";
			$prepare_args = array_merge($where_args, $cursor_args, array($batch));
            $rows         = $this->wpdb->get_results($this->wpdb->prepare($select, $prepare_args), ARRAY_N);
            $rows         = is_array($rows) ? $rows : array();
            $row_count    = count($rows);

            foreach ($rows as $row) {
                $id  = (int) $row[0];
                $key = (string) $row[1];
                $total_rows++;

                if ($prev !== null && $key !== $prev) {
                    $this->collect_collapsed_chunks($page_ids, $run_ids, $run, $total_entries, $max_rows, $first_entry, $last_entry);
                }

                $run++;
                $run_ids[] = $id;
                $prev      = $key;

                if ($run === $max_rows) {
                    $this->collect_collapsed_chunks($page_ids, $run_ids, $run, $total_entries, $max_rows, $first_entry, $last_entry);
                }
            }

			// Once the requested page is filled, scan only a bounded lookahead. On a
			// large history an exact total would read every row on every page load.
			if ($row_count === $batch && $total_entries >= $last_entry) {
				if ($lookahead_left <= 0) {
					$truncated = true;
					break;
				}
				$lookahead_left--;
			}

			if ($row_count === $batch) {
				$last = $rows[$row_count - 1];
				$cursor = "AND (h.{$orderby} {$comparison} {$value_format}
					OR (h.{$orderby} = {$value_format} AND h.id {$comparison} %d))";
				$cursor_args = array($last[2], $last[2], (int) $last[0]);
			}
        } while ($row_count === $batch);

        $this->collect_collapsed_chunks($page_ids, $run_ids, $run, $total_entries, $max_rows, $first_entry, $last_entry);

        return array(
            'ids'           => $page_ids,
            'total_rows'    => $total_rows,
            'total_entries' => $total_entries,
            'estimated'     => $truncated,
        );
    }

    /**
     * Turn the current identical-method run into collapsed entries and keep page ids.
     *
     * @param int[] $page_ids     Ids belonging to the requested page (by reference).
     * @param int[] $run_ids      Ids in the open run (by reference; consumed).
     * @param int   $run          Open run length (by reference; reset to 0).
     * @param int   $total_entries Entry count so far (by reference).
     * @param int   $max_rows     Maximum rows per collapsed group.
     * @param int   $first_entry  First entry index on the requested page.
     * @param int   $last_entry   Exclusive last entry index on the requested page.
     * @return void
     */
    private function collect_collapsed_chunks(array &$page_ids, array &$run_ids, &$run, &$total_entries, $max_rows, $first_entry, $last_entry) {
        while ($run > 0) {
            $chunk = min($run, $max_rows);
            if ($total_entries >= $first_entry && $total_entries < $last_entry) {
                foreach (array_slice($run_ids, 0, $chunk) as $id) {
                    $page_ids[] = (int) $id;
                }
            }
            $run_ids        = array_slice($run_ids, $chunk);
            $run           -= $chunk;
            $total_entries++;
        }
    }


    /**
     * Get paginated posts whose latest completed generation is incomplete.
     *
     * @param array $args {
     *     Optional. Query arguments.
     *
     *     @type int    $per_page    Number of items per page. Default 20.
     *     @type int    $page        Current page number. Default 1.
     *     @type string $search      Search term for title. Default empty.
     *     @type int    $template_id Filter by template ID. Default 0.
     *     @type int    $author_id   Filter by author ID. Default 0.
     *     @type string $orderby     Column to order by. Default 'created_at'.
     *     @type string $order       Order direction (ASC/DESC). Default 'DESC'.
     * }
     * @return array {
     *     @type array $items        Array of partial generation items.
     *     @type int   $total        Total number of items.
     *     @type int   $pages        Total number of pages.
     *     @type int   $current_page Current page number.
     * }
     */
    public function get_partial_generations($args = array()) {
        $defaults = array(
            'per_page' => 20,
            'page' => 1,
            'search' => '',
            'template_id' => 0,
            'campaign_id' => 0,
            'author_id' => 0,
            'post_type' => '',
            'orderby' => 'created_at',
            'order' => 'DESC',
        );

        $args = wp_parse_args($args, $defaults);
        $args['page'] = max(1, (int) $args['page']);
        $args['per_page'] = (int) $args['per_page'];

        $use_limit = $args['per_page'] > 0;
        $offset = $use_limit ? (($args['page'] - 1) * $args['per_page']) : 0;

        $where_clauses = array(
            "h.status IN ('completed', 'partial')",
            "h.post_id IS NOT NULL",
            "(pm_incomplete.meta_value = 'true' OR pm_had_partial.meta_value = 'true')",
        );
        $where_args = array();

        if (!empty($args['template_id'])) {
            $where_clauses[] = 'h.template_id = %d';
            $where_args[] = $args['template_id'];
        }

        if (!empty($args['campaign_id'])) {
            $where_clauses[] = 'h.campaign_id = %d';
            $where_args[] = $args['campaign_id'];
        }

        if (!empty($args['author_id'])) {
            $where_clauses[] = 'h.author_id = %d';
            $where_args[] = $args['author_id'];
        }

        if (!empty($args['post_type'])) {
            // The post is authoritative: history rows written before the column existed have NULL.
            $where_clauses[] = 'p.post_type = %s';
            $where_args[] = sanitize_key($args['post_type']);
        }

        if (!empty($args['search'])) {
            $where_clauses[] = '(h.generated_title LIKE %s OR p.post_title LIKE %s)';
            $search_term = '%' . $this->wpdb->esc_like($args['search']) . '%';
            $where_args[] = $search_term;
            $where_args[] = $search_term;
        }

        $where_sql = implode(' AND ', $where_clauses);
        $orderby = in_array($args['orderby'], array('created_at', 'completed_at', 'post_title', 'post_modified', 'post_status'), true) ? $args['orderby'] : 'created_at';
        $order = strtoupper($args['order']) === 'ASC' ? 'ASC' : 'DESC';

        if ($orderby === 'post_title') {
            $orderby_sql = "p.post_title $order";
        } elseif ($orderby === 'post_modified' || $orderby === 'post_status') {
            $orderby_sql = "p.$orderby $order";
        } else {
            $orderby_sql = "h.$orderby $order";
        }

        $templates_table = $this->wpdb->prefix . 'aips_templates';
        $posts_table = $this->wpdb->posts;
        $postmeta_table = $this->wpdb->postmeta;
        // Newest generation run per partial-flagged post: drives from wp_postmeta
        // instead of grouping the entire history table.
        $latest_run = AIPS_History_Sql::latest_generation_run_subquery(array('partial_meta_only' => true));

        $query = "SELECT
                h.*,
                t.name as template_name,
                p.post_title,
                p.post_status,
                p.post_modified,
                p.post_date,
                pm_incomplete.meta_value as is_currently_incomplete,
                pm_status.meta_value as component_statuses
            FROM {$this->table_name} h
            INNER JOIN {$latest_run} latest ON latest.latest_history_id = h.id
            INNER JOIN {$posts_table} p ON h.post_id = p.ID
            LEFT JOIN {$postmeta_table} pm_incomplete ON pm_incomplete.post_id = p.ID AND pm_incomplete.meta_key = '" . AIPS_Post_Manager::META_GENERATION_INCOMPLETE . "'
            LEFT JOIN {$postmeta_table} pm_had_partial ON pm_had_partial.post_id = p.ID AND pm_had_partial.meta_key = '" . AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL . "'
            LEFT JOIN {$postmeta_table} pm_status ON pm_status.post_id = p.ID AND pm_status.meta_key = '" . AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES . "'
            LEFT JOIN {$templates_table} t ON h.template_id = t.id
            WHERE $where_sql
                ORDER BY $orderby_sql";

        $query_args = $where_args;

        if ($use_limit) {
            $query .= ' LIMIT %d OFFSET %d';
            $query_args[] = $args['per_page'];
            $query_args[] = $offset;
        }

        if (!empty($query_args)) {
            $results = $this->wpdb->get_results($this->wpdb->prepare($query, $query_args));
        } else {
            $results = $this->wpdb->get_results($query);
        }

        if (!empty($where_args)) {
            $total = $this->wpdb->get_var($this->wpdb->prepare(
                "SELECT COUNT(*)
                FROM {$this->table_name} h
                INNER JOIN {$latest_run} latest ON latest.latest_history_id = h.id
                INNER JOIN {$posts_table} p ON h.post_id = p.ID
                LEFT JOIN {$postmeta_table} pm_incomplete ON pm_incomplete.post_id = p.ID AND pm_incomplete.meta_key = '" . AIPS_Post_Manager::META_GENERATION_INCOMPLETE . "'
                LEFT JOIN {$postmeta_table} pm_had_partial ON pm_had_partial.post_id = p.ID AND pm_had_partial.meta_key = '" . AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL . "'
                WHERE $where_sql",
                $where_args
            ));
        } else {
            $total = $this->wpdb->get_var(
                "SELECT COUNT(*)
                FROM {$this->table_name} h
                INNER JOIN {$latest_run} latest ON latest.latest_history_id = h.id
                INNER JOIN {$posts_table} p ON h.post_id = p.ID
                LEFT JOIN {$postmeta_table} pm_incomplete ON pm_incomplete.post_id = p.ID AND pm_incomplete.meta_key = '" . AIPS_Post_Manager::META_GENERATION_INCOMPLETE . "'
                LEFT JOIN {$postmeta_table} pm_had_partial ON pm_had_partial.post_id = p.ID AND pm_had_partial.meta_key = '" . AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL . "'
                WHERE $where_sql"
            );
        }

        return array(
            'items' => $results,
            'total' => (int) $total,
            'pages' => $use_limit ? (int) ceil($total / $args['per_page']) : ($total > 0 ? 1 : 0),
            'current_page' => $args['page'],
        );
    }

    /**
     * Count posts that have active or historical partial-generation state without
     * hydrating history rows.
     *
     * @return int
     */
    public function count_partial_generations() {
        return (int) AIPS_Repository_Cache_Config::remember_if_slow(
            'aips_hist_partial_count',
            30,
            function () {
                $posts_table = $this->wpdb->posts;
                $latest_run  = AIPS_History_Sql::latest_generation_run_subquery(array('partial_meta_only' => true));

                return (int) $this->wpdb->get_var(
                    "SELECT COUNT(*)
                    FROM {$this->table_name} h
                    INNER JOIN {$latest_run} latest ON latest.latest_history_id = h.id
                    INNER JOIN {$posts_table} p ON h.post_id = p.ID
                    WHERE h.status IN ('completed', 'partial')
                      AND h.post_id IS NOT NULL"
                );
            }
        );
    }

  
    /**
     * Get a single history item by ID.
     *
     * @param int $id History item ID.
     * @return object|null History item or null if not found.
     */
    public function get_by_id($id) {
        $history = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT * FROM {$this->table_name} WHERE id = %d",
            $id
        ));

        if ($history) {
            $history->log = $this->wpdb->get_results($this->wpdb->prepare(
                "SELECT * FROM {$this->table_name_log} WHERE history_id = %d ORDER BY timestamp ASC, id ASC",
                $id
            ));

            $last_log = !empty($history->log) ? (int) end($history->log)->timestamp : 0;
            $history->last_activity_at = max((int) $history->created_at, $last_log);
            $history->effective_status = AIPS_History_Stalled_Policy::resolve_effective_status($history->status, isset($history->creation_method) ? $history->creation_method : '', $history->last_activity_at);
        }

        return $history;
    }
    
    /**
     * Check if a post has a completed history entry.
     *
     * @param int $post_id The post ID to check.
     * @return bool True if the post has a completed history entry, false otherwise.
     */
    public function post_has_history_and_completed($post_id) {
        $post_id = absint($post_id);
        if (!$post_id) {
            return false;
        }

        $count = $this->wpdb->get_var($this->wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table_name}
             WHERE post_id = %d AND status IN ('completed', 'partial')
               AND " . AIPS_History_Sql::generation_run_condition(),
            $post_id
        ));
        
        return (bool) $count;
    }
    
    /**
     * Get history record by post ID.
     *
     * Selects only metadata columns (excludes the `generated_content` and
     * `generation_log` longtext columns) since callers only need the record ID
     * and lightweight metadata fields. Use get_by_id() when full content is required.
     *
     * @param int $post_id The post ID to find.
     * @return object|null History record or null if not found.
     */
    public function get_by_post_id($post_id) {
        $post_id = absint($post_id);
        if (!$post_id) {
            return null;
        }

        return $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT id, uuid, correlation_id, post_id, template_id, campaign_id, author_id, topic_id,
                    creation_method, status, generated_title, error_message,
                    created_at, completed_at, record_kind
             FROM {$this->table_name}
             WHERE post_id = %d AND " . AIPS_History_Sql::generation_run_condition() . "
             ORDER BY created_at DESC, id DESC LIMIT 1",
            $post_id
        ));
    }

    /**
     * Retrieve the persisted conversation transcript for a given post.
     *
     * @param int $post_id Post ID.
     * @return array|null Array of turns or null if not found.
     */
    public function get_conversation_transcript_for_post($post_id) {
        $post_id = absint($post_id);
        if (!$post_id) {
            return null;
        }

        $history = $this->get_by_post_id($post_id);
        if (!$history || empty($history->id)) {
            return null;
        }

        $row = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT details FROM {$this->table_name_log}
             WHERE history_id = %d AND history_type_id = %d
             ORDER BY timestamp DESC, id DESC LIMIT 1",
            $history->id,
            AIPS_History_Type::AI_CONVERSATION
        ));

        if (!$row || empty($row->details)) {
            return null;
        }

        $details = json_decode($row->details, true);
        if (!is_array($details) || empty($details['output']) || !is_array($details['output'])) {
            return null;
        }

        $output = $details['output'];
        return (!empty($output['transcript']) && is_array($output['transcript'])) ? $output['transcript'] : null;
    }
    
    /**
     * Add a log entry to a history item.
     *
     * @param int          $history_id      The ID of the history item.
     * @param array|string $details         The details of the log entry (include 'log_subtype' for semantic label).
     * @param int|null     $history_type_id Optional. History type constant from AIPS_History_Type. Default AIPS_History_Type::LOG.
     * @return int|false The inserted ID on success, false on failure.
     */
    public function add_log_entry($history_id, $details, $history_type_id = null) {
        if ($history_type_id === null) {
            $history_type_id = AIPS_History_Type::LOG;
        }

        $insert_data = array(
            'history_id'      => $history_id,
            'history_type_id' => $history_type_id,
            'details'         => wp_json_encode($details),
            'timestamp'       => AIPS_DateTime::now()->timestamp(),
        );

        $format = array('%d', '%d', '%s', '%d');

        // Mirror the event identity into indexed columns so consumers can filter
        // on event_type / event_status without LIKE-scanning the serialized
        // details blob. The canonical source of truth remains details.input;
        // these columns are a best-effort denormalized projection of it. Guard
        // on column existence so a database that has not yet applied the 3.5.0
        // schema (e.g. a failed/retrying upgrade) still records the log entry —
        // the backfill migration populates the columns once the schema catches up.
        if ($this->history_log_has_event_columns()) {
            list($event_type, $event_status) = $this->extract_event_identity($details);
            $insert_data['event_type']   = $event_type;
            $insert_data['event_status'] = $event_status;
            $format[] = '%s';
            $format[] = '%s';
        }

        $result = $this->wpdb->insert($this->table_name_log, $insert_data, $format);

        return $result ? $this->wpdb->insert_id : false;
    }

    /**
     * Whether the history-log table carries the indexed event_type / event_status
     * columns introduced in 3.5.0.
     *
     * Resolved once per request and memoized: a lightweight guard so log writes
     * never fail against a database that has not yet applied the 3.5.0 schema.
     *
     * @var bool|null
     */
    private $history_log_has_event_columns = null;

    /**
     * Determine (and memoize) whether the indexed event columns exist.
     *
     * @return bool
     */
    private function history_log_has_event_columns() {
        if ($this->history_log_has_event_columns !== null) {
            return $this->history_log_has_event_columns;
        }

        $this->history_log_has_event_columns = AIPS_History_Sql::log_has_event_columns();

        return $this->history_log_has_event_columns;
    }

    /**
     * Extract the event_type / event_status identity from a log details array.
     *
     * The identity is written by producers into the `input` block (canonically
     * via AIPS_History_Event). Returns raw stored values (not canonicalized) so
     * the indexed columns faithfully mirror the serialized payload; alias
     * resolution happens on read.
     *
     * @param array|string $details Log details.
     * @return array{0: string|null, 1: string|null} [event_type, event_status]
     */
    private function extract_event_identity($details) {
        if (!is_array($details) || !isset($details['input']) || !is_array($details['input'])) {
            return array(null, null);
        }

        $input = $details['input'];

        $event_type = isset($input['event_type']) && $input['event_type'] !== ''
            ? substr(sanitize_text_field((string) $input['event_type']), 0, 64)
            : null;
        $event_status = isset($input['event_status']) && $input['event_status'] !== ''
            ? substr(sanitize_text_field((string) $input['event_status']), 0, 32)
            : null;

        return array($event_type, $event_status);
    }

    /**
     * Get logs by history id.
     *
     * @param mixed $history_id Parameter.
     * @param mixed $type_filter Parameter.
     * @return mixed
     */
    public function get_logs_by_history_id($history_id, $type_filter = array(), $limit = 0) {
        $limit = absint($limit);
        $limit_sql = $limit > 0 ? ' LIMIT ' . $limit : '';

        if (!empty($type_filter)) {
            $placeholders = implode(', ', array_fill(0, count($type_filter), '%d'));
            $args = array_merge(array($history_id), $type_filter);
            return $this->wpdb->get_results(
                $this->wpdb->prepare(
                    "SELECT * FROM {$this->table_name_log}
                     WHERE history_id = %d AND history_type_id IN ($placeholders)
                     ORDER BY timestamp DESC, id DESC" . $limit_sql,
                    $args
                )
            );
        }

        return $this->wpdb->get_results(
            $this->wpdb->prepare(
                "SELECT * FROM {$this->table_name_log} WHERE history_id = %d ORDER BY timestamp DESC, id DESC" . $limit_sql,
                $history_id
            )
        );
    }

    /**
     * Create a new history entry.
     *
     * @param array $data {
     *     History data.
     *
     *     @type int    $template_id        Template ID.
     *     @type int    $author_id          Author ID (for topic-based generation).
     *     @type int    $topic_id           Topic ID (for topic-based generation).
     *     @type string $creation_method    Creation method (manual or scheduled).
     *     @type string $status             Status (pending, processing, completed, failed).
     *     @type string $prompt             AI prompt used.
     *     @type string $generated_title    Generated post title.
     *     @type string $generated_content  Generated post content.
     *     @type string $generation_log     JSON-encoded generation log.
     *     @type string $error_message      Error message if failed.
     *     @type int    $post_id            WordPress post ID if created.
     *     @type string $job_id             Background job; defaults to the job running now.
     * }
     * @return int|false The inserted ID on success, false on failure.
     */
    public function create($data) {
        if (!isset($data['created_at'])) {
            $data['created_at'] = AIPS_DateTime::now()->timestamp();
        }

        $insert_data = array(
            'uuid' => isset($data['uuid']) ? $data['uuid'] : null,
            'correlation_id' => !empty($data['correlation_id']) ? sanitize_text_field($data['correlation_id']) : null,
            'template_id' => isset($data['template_id']) ? absint($data['template_id']) : null,
            'campaign_id' => isset($data['campaign_id']) ? absint($data['campaign_id']) : null,
            'author_id' => isset($data['author_id']) ? absint($data['author_id']) : null,
            'topic_id' => isset($data['topic_id']) ? absint($data['topic_id']) : null,
            'creation_method' => isset($data['creation_method']) ? sanitize_text_field($data['creation_method']) : null,
            'status' => isset($data['status']) ? sanitize_text_field($data['status']) : 'pending',
            'prompt' => isset($data['prompt']) ? wp_kses_post($data['prompt']) : '',
            'generated_title' => isset($data['generated_title']) ? sanitize_text_field($data['generated_title']) : '',
            'generated_content' => isset($data['generated_content']) ? wp_kses_post($data['generated_content']) : '',
            'error_message' => isset($data['error_message']) ? sanitize_text_field($data['error_message']) : '',
            'post_id' => isset($data['post_id']) ? absint($data['post_id']) : null,
            'post_type' => isset($data['post_type']) ? sanitize_key($data['post_type']) : null,
            'created_at' => absint($data['created_at']),
            'record_kind' => AIPS_History_Record_Kind::resolve($data),
        );

        $format = array('%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s');

        $job_id = $this->resolve_job_id($data);
        if ($job_id !== null && AIPS_Job_Repository::has_link_columns()) {
            $insert_data['job_id'] = $job_id;
            $format[]              = '%s';
        }

        $result = $this->wpdb->insert($this->table_name, $insert_data, $format);
        $insert_id = $result ? (int) $this->wpdb->insert_id : false;
        
        if ($result) {
            $this->invalidate_cache_domain( 'history', array(), 'history_mutated' );
        }

        return $insert_id;
    }
    
    /**
     * The background job a new record belongs to.
     *
     * @param array $data Insert data.
     * @return string|null Null outside a job, or when the ID does not fit the column.
     */
    private function resolve_job_id(array $data): ?string {
        $job_id = !empty($data['job_id']) && is_scalar($data['job_id'])
            ? sanitize_text_field((string) $data['job_id'])
            : AIPS_Job_Scope::get();

        return ($job_id !== '' && strlen($job_id) <= 36) ? $job_id : null;
    }

    /**
     * Why the last query failed. The reads return the same for a failed query
     * as for no rows, so ask right after calling them.
     *
     * @return string '' when it did not fail.
     */
    public function get_last_error(): string {
        return (string) $this->wpdb->last_error;
    }

    /**
     * Generation and batch records created by a background job, newest first.
     *
     * Each row also has effective_status, which is 'stalled' for a run that went
     * quiet. The prompt is cut short: it only serves as a fallback title.
     *
     * @param string $job_id Job ID.
     * @param int    $limit  Maximum rows.
     * @return object[]
     */
    public function get_runs_by_job(string $job_id, int $limit = 100): array {
        if (!AIPS_Job_Repository::has_link_columns()) {
            return array();
        }

        $kinds     = AIPS_History_Sql::kind_condition(array(AIPS_History_Record_Kind::GENERATION, AIPS_History_Record_Kind::JOB), 'h');
        $templates = $this->wpdb->prefix . 'aips_templates';

        $rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT h.id, h.status, h.post_id, h.creation_method, h.generated_title, LEFT(h.prompt, 200) AS prompt, h.error_message, h.created_at, t.name AS template_name
             FROM {$this->table_name} h
             LEFT JOIN {$templates} t ON t.id = h.template_id
             WHERE h.job_id = %s AND {$kinds}
             ORDER BY h.created_at DESC, h.id DESC
             LIMIT %d",
            $job_id,
            max(1, $limit)
        ));
        if (!is_array($rows)) {
            return array();
        }

        $this->attach_effective_status($rows);

        return $rows;
    }

    /**
     * ID of a job's record with the given creation method.
     *
     * @param string $job_id          Job ID.
     * @param string $creation_method Creation method.
     * @return int 0 when there is none.
     */
    public function find_id_by_job(string $job_id, string $creation_method): int {
        if (!AIPS_Job_Repository::has_link_columns()) {
            return 0;
        }

        return (int) $this->wpdb->get_var($this->wpdb->prepare(
            "SELECT id FROM {$this->table_name} WHERE job_id = %s AND creation_method = %s ORDER BY id ASC LIMIT 1",
            $job_id,
            $creation_method
        ));
    }

    /**
     * IDs of records whose background job no longer exists.
     *
     * @param string $creation_method Creation method of the records.
     * @param int    $cutoff          Only records created before this Unix timestamp.
     * @param int    $limit           Maximum IDs.
     * @return int[]
     */
    public function get_orphaned_job_record_ids(string $creation_method, int $cutoff, int $limit = 500): array {
        if (!AIPS_Job_Repository::has_link_columns()) {
            return array();
        }

        $jobs = $this->wpdb->prefix . 'aips_jobs';
        $ids  = $this->wpdb->get_col($this->wpdb->prepare(
            "SELECT h.id
             FROM {$this->table_name} h
             LEFT JOIN {$jobs} j ON j.job_id = h.job_id
             WHERE h.creation_method = %s AND h.job_id IS NOT NULL AND h.created_at < %d AND j.job_id IS NULL
             LIMIT %d",
            $creation_method,
            $cutoff,
            max(1, $limit)
        ));

        return array_map('intval', (array) $ids);
    }

    /**
     * Update an existing history entry.
     *
     * @param int   $id   History item ID.
     * @param array $data Data to update (same structure as create).
     * @return bool True on success, false on failure.
     */
    public function update($id, $data) {
        $update_data = array();
        $format = array();
        
        if (isset($data['status'])) {
            $update_data['status'] = sanitize_text_field($data['status']);
            $format[] = '%s';
        }
        
        // array_key_exists so an explicit null clears the association. isset()
        // treats null as missing and would leave the previous post_id in place.
        if (array_key_exists('post_id', $data)) {
            $update_data['post_id'] = !empty($data['post_id']) ? absint($data['post_id']) : null;
            $format[] = '%d';
        }

        if (isset($data['post_type'])) {
            $update_data['post_type'] = sanitize_key($data['post_type']);
            $format[] = '%s';
        }

        if (isset($data['record_kind']) && AIPS_History_Record_Kind::is_valid($data['record_kind'])) {
            $update_data['record_kind'] = $data['record_kind'];
            $format[] = '%s';
        }

        if (isset($data['generated_title'])) {
            $update_data['generated_title'] = sanitize_text_field($data['generated_title']);
            $format[] = '%s';
        }
        
        if (isset($data['generated_content'])) {
            $update_data['generated_content'] = wp_kses_post($data['generated_content']);
            $format[] = '%s';
        }
        
        if (array_key_exists('error_message', $data)) {
            $update_data['error_message'] = is_null($data['error_message']) ? null : sanitize_text_field($data['error_message']);
            $format[] = '%s';
        }
        
        if (isset($data['author_id'])) {
            $update_data['author_id'] = absint($data['author_id']);
            $format[] = '%d';
        }
        
        if (isset($data['topic_id'])) {
            $update_data['topic_id'] = absint($data['topic_id']);
            $format[] = '%d';
        }

        if (array_key_exists('campaign_id', $data)) {
            $update_data['campaign_id'] = !empty($data['campaign_id']) ? absint($data['campaign_id']) : null;
            $format[] = '%d';
        }
        
        if (isset($data['creation_method'])) {
            $update_data['creation_method'] = sanitize_text_field($data['creation_method']);
            $format[] = '%s';
        }
        
        if (isset($data['completed_at'])) {
            $update_data['completed_at'] = absint($data['completed_at']);
            $format[] = '%d';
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

        if ($result !== false) {
            $this->invalidate_cache_domain( 'history', array(), 'history_mutated' );
        }

        return $result !== false;
    }
    
    /**
     * Delete history entries.
     *
     * @param string $status Optional. Delete only entries with this status. Default empty (all).
     * @return int|false Number of rows affected or false on failure.
     */
    public function delete_by_status($status = '') {
        delete_transient('aips_history_stats');

        if (empty($status)) {
            return false;
        }

        if ($status === 'all') {
            $this->wpdb->query("DELETE FROM {$this->table_name_log}");
            $result = $this->wpdb->query("DELETE FROM {$this->table_name}");
        } else {
            $result = $this->wpdb->delete($this->table_name, array('status' => $status), array('%s'));
            $this->purge_orphaned_logs();
        }

        if ($result !== false) {
            $this->invalidate_cache_domain('history', array(), 'history_mutated');
        }

        return $result;
    }

    /**
     * Delete every aips_history_log row whose parent aips_history row is gone.
     *
     * aips_history_log has no FK cascade, so each history-deletion path calls this
     * (or deletes the child rows directly) to stop orphaned log rows accumulating.
     *
     * @return int|false Rows deleted, or false on failure.
     */
    private function purge_orphaned_logs() {
        return $this->wpdb->query(
            "DELETE l FROM {$this->table_name_log} l
             LEFT JOIN {$this->table_name} h ON h.id = l.history_id
             WHERE h.id IS NULL"
        );
    }
    
    /**
     * Delete a single history entry by ID.
     *
     * @param int $id History item ID.
     * @return bool True on success, false on failure.
     */
    public function delete($id) {
        $id = absint($id);
        // Remove child log rows first so they never outlive their parent.
        $this->wpdb->delete($this->table_name_log, array('history_id' => $id), array('%d'));
        $result = $this->wpdb->delete($this->table_name, array('id' => $id), array('%d'));

        if ($result !== false) {
            $this->invalidate_cache_domain( 'history', array(), 'history_mutated' );
        }

        return $result !== false;
    }

    /**
     * Delete multiple history entries by ID.
     *
     * @param array $ids Array of history item IDs.
     * @return int|false Number of rows affected or false on failure.
     */
    public function delete_bulk($ids) {
        if (empty($ids)) {
            return 0;
        }

        // Sanitize IDs
        $ids = array_map('absint', $ids);
        $ids = array_filter($ids);

        if (empty($ids)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        // Remove child log rows first so they never outlive their parent.
        $logs_deleted = $this->wpdb->query($this->wpdb->prepare(
            "DELETE FROM {$this->table_name_log} WHERE history_id IN ($placeholders)",
            $ids
        ));
        if ($logs_deleted === false) {
            return false;
        }

        $query = $this->wpdb->prepare(
            "DELETE FROM {$this->table_name} WHERE id IN ($placeholders)",
            $ids
        );

        $result = $this->wpdb->query($query);

        if ($result !== false) {
            $this->invalidate_cache_domain( 'history', array(), 'history_mutated' );
        }

        return $result;
    }

    /**
     * Delete history records and associated event logs for a given post ID.
     *
     * Child event logs are deleted first. If that query fails, parent containers
     * are left in place and the failure is returned so callers do not report a
     * successful purge that would orphan the logs.
     *
     * @param int $post_id Post ID.
     * @return int|false Number of history container records deleted, or false on failure.
     */
    public function delete_by_post_id($post_id) {
        $post_id = absint($post_id);
        if (!$post_id) {
            return 0;
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $history_ids = $this->wpdb->get_col(
            $this->wpdb->prepare(
                "SELECT id FROM {$this->table_name} WHERE post_id = %d",
                $post_id
            )
        );

        if (empty($history_ids)) {
            return 0;
        }

        $history_ids  = array_map('absint', $history_ids);
        $placeholders = implode(',', array_fill(0, count($history_ids), '%d'));

        // Delete detailed event logs first. Stop before removing parents when this fails.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $log_result = $this->wpdb->query(
            $this->wpdb->prepare(
                "DELETE FROM {$this->table_name_log} WHERE history_id IN ($placeholders)",
                $history_ids
            )
        );

        if (false === $log_result) {
            return false;
        }

        // Delete the history container records.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $result = $this->wpdb->query(
            $this->wpdb->prepare(
                "DELETE FROM {$this->table_name} WHERE id IN ($placeholders)",
                $history_ids
            )
        );

        if (false === $result) {
            return false;
        }

        if ($result > 0) {
            $this->invalidate_cache_domain('history', array(), 'history_mutated');
        }

        return (int) $result;
    }

    /**
     * Clear history entries based on filters.
     * 
     * This method provides a centralized way to delete history records
     * with optional filtering by status and age.
     *
     * @param array $args {
     *     Optional. Filter arguments.
     *     @type string $status         Status to filter by ('all', 'completed', 'failed', 'processing'). Default 'all'.
     *     @type int    $older_than_days Only delete records older than this many days. Default 0 (no age filter).
     * }
     * @return array {
     *     @type bool   $success Whether the operation succeeded.
     *     @type int    $deleted Number of records deleted.
     *     @type string $message Human-readable message.
     * }
     */
    public function clear_history($args = array()) {
        $defaults = array(
            'status' => 'all',
            'older_than_days' => 0,
        );
        
        $args = wp_parse_args($args, $defaults);
        
        $where = array();
        $query_args = array();
        
        // Add age filter if specified
        if ($args['older_than_days'] > 0) {
			$date = AIPS_DateTime::now()->timestamp() - (absint($args['older_than_days']) * DAY_IN_SECONDS);
			$where[] = "created_at < %d";
            $query_args[] = $date;
        }
        
        // Add status filter if not 'all'
        if ($args['status'] !== 'all') {
            $where[] = "status = %s";
            $query_args[] = $args['status'];
        }
        
        // Build WHERE clause
        $where_clause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
        
        // Count records that will be deleted
        if (!empty($query_args)) {
            $count = $this->wpdb->get_var($this->wpdb->prepare("SELECT COUNT(*) FROM {$this->table_name} $where_clause", $query_args));
            $deleted = $this->wpdb->query($this->wpdb->prepare("DELETE FROM {$this->table_name} $where_clause", $query_args));
        } elseif (($args['status'] ?? '') === 'all' && empty($where)) {
            $count = $this->wpdb->get_var("SELECT COUNT(*) FROM {$this->table_name}");
            $deleted = $this->wpdb->query("DELETE FROM {$this->table_name}");
        } else {
            return array(
                'success' => false,
                'deleted' => 0,
                'message' => "Invalid filter arguments for history deletion"
            );
        }
        
        // Cascade: drop log rows left without a parent by the deletion above.
        if ($deleted !== false && $deleted > 0) {
            $this->purge_orphaned_logs();
            $this->invalidate_cache_domain( 'history', array(), 'history_mutated' );
        }
        
        return array(
            'success' => $deleted !== false,
            'deleted' => $deleted !== false ? (int) $deleted : 0,
            'message' => $deleted !== false ? "Deleted {$deleted} history records" : "Failed to delete history records"
        );
    }

    /**
     * Determine whether featured image generation failed for a history run.
     *
     * @param int $history_id History ID.
     * @return bool True when featured image generation was attempted and failed.
     */
    public function did_featured_image_generation_fail($history_id) {
        $history_id = absint($history_id);

        if (!$history_id) {
            return false;
        }

        $count = $this->wpdb->get_var($this->wpdb->prepare(
            "SELECT COUNT(*)
            FROM {$this->table_name_log}
            WHERE history_id = %d
            AND history_type_id = %d
            AND details LIKE %s
            AND details LIKE %s",
            $history_id,
            AIPS_History_Type::METRIC,
            '%"image_attempted":true%',
            '%"image_success":false%'
        ));

        return ((int) $count) > 0;
    }

    /**
     * Get all revisions for a specific post component
     *
     * Retrieves all AI_RESPONSE logs for a given post and component type,
     * ordered by timestamp (newest first). Queries based on component in context.
     *
     * @param int $post_id Post ID
     * @param string $component_type Component type (title, excerpt, content, featured_image)
     * @param int $limit Maximum number of revisions to retrieve (default: 20)
     * @return array Array of revision objects with id, timestamp, value, history_id
     */
    public function get_component_revisions($post_id, $component_type, $limit = 20) {
        $history_log_table = $this->wpdb->prefix . 'aips_history_log';
        $history_table = $this->wpdb->prefix . 'aips_history';

        // Query for AI_RESPONSE logs with matching component in context
        // The context field contains JSON like {"component":"title","post_id":123}
        $sql = $this->wpdb->prepare("
			SELECT
				hl.id,
				hl.timestamp,
				hl.details,
				h.id as history_id,
				h.uuid,
				h.post_id
			FROM {$history_log_table} hl
			INNER JOIN {$history_table} h ON hl.history_id = h.id
			WHERE hl.history_type_id = %d
			AND hl.details LIKE %s
			AND (
				h.post_id = %d
				OR hl.details LIKE %s
			)
			ORDER BY hl.timestamp DESC
			LIMIT %d
		",
            AIPS_History_Type::AI_RESPONSE,
            '%"component":"' . $this->wpdb->esc_like($component_type) . '"%',
            $post_id,
            '%"post_id":' . absint($post_id) . '%',
            $limit
        );

        $results = $this->wpdb->get_results($sql);

        if (empty($results)) {
            return array();
        }

        // Parse and format the results
        $revisions = array();
        foreach ($results as $row) {
            $details = json_decode($row->details, true);
            if (!$details) {
                continue;
            }

            // Extract the output value (the regenerated content)
            $value = '';
            if (isset($details['output'])) {
                if (isset($details['output_encoded']) && $details['output_encoded']) {
                    $value = base64_decode($details['output']);
                } else if (is_array($details['output']) && isset($details['output']['value'])) {
                    $value = $details['output']['value'];
                } else if (is_string($details['output'])) {
                    $value = $details['output'];
                } else {
                    // For complex outputs like featured_image with attachment_id and url
                    $value = $details['output'];
                }
            }

            $revisions[] = array(
                'id' => $row->id,
                'history_id' => $row->history_id,
                'uuid' => $row->uuid,
                'timestamp' => $row->timestamp,
                'component_type' => $component_type,
                'value' => $value,
                'source' => isset($details['context']['source']) ? $details['context']['source'] : 'ai_generated',
                'reason' => isset($details['context']['reason']) ? $details['context']['reason'] : '',
                'context' => isset($details['context']) ? $details['context'] : array(),
            );
        }

        return $revisions;
    }

    /**
     * Get distinct non-zero post IDs recorded in history.
     *
     * @return int[]
     */
    public function get_distinct_generated_post_ids() {
        $ids = $this->wpdb->get_col(
            "SELECT DISTINCT post_id FROM {$this->table_name} WHERE post_id IS NOT NULL AND post_id > 0"
        );
        return !empty($ids) ? array_map('intval', $ids) : array();
    }
}

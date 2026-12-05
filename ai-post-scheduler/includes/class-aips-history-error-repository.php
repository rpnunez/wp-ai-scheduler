<?php
if (!defined('ABSPATH')) {
	exit;
}

/**
 * Repository for querying and summarizing AI error logs from the history log table.
 */
class AIPS_History_Error_Repository {

	const AI_ERROR_LIST_MAX_PER_PAGE = 100;
	const AI_ERROR_EXPORT_MAX_ROWS   = 2000;

	/** @var wpdb */
	private $wpdb;

	/** @var string */
	private $table_name;

	/** @var string */
	private $table_name_log;

	/**
	 * @param wpdb   $wpdb           WordPress database instance.
	 * @param string $table_name     History table name.
	 * @param string $table_name_log History log table name.
	 */
	public function __construct($wpdb, $table_name, $table_name_log) {
		$this->wpdb           = $wpdb;
		$this->table_name     = $table_name;
		$this->table_name_log = $table_name_log;
	}

	/**
	 * Retrieve paginated AI error logs.
	 *
	 * @param array $args Filter and pagination arguments.
	 * @return array{items:array,total:int,total_pages:int,page:int,per_page:int}
	 */	public function get_ai_errors($args = array()) {
		$defaults = array(
			'date_from'   => 0,
			'date_to'     => 0,
			'component'   => '',
			'category'    => '',
			'error_scope' => 'ai_only', // 'ai_only' or 'all'
			'search'      => '',
			'page'        => 1,
			'per_page'    => 20,
			'for_export'  => false,
		);
		$args = wp_parse_args($args, $defaults);

		$page         = max(1, (int) $args['page']);
		$per_page_cap = !empty($args['for_export']) ? self::AI_ERROR_EXPORT_MAX_ROWS : self::AI_ERROR_LIST_MAX_PER_PAGE;
		$per_page     = min($per_page_cap, max(1, (int) $args['per_page']));
		$offset       = ($page - 1) * $per_page;

		list($where_sql, $where_args, $join) = $this->build_ai_error_filter_sql($args);

		$category = $this->normalize_ai_error_category(isset($args['category']) ? $args['category'] : '');
		if ('' !== $category) {
			return $this->get_ai_errors_for_category($where_sql, $where_args, $join, $category, $page, $per_page, $offset);
		}

		// Count query avoids joining the parent table unless search targets container title.
		$count_sql = "SELECT COUNT(*) FROM {$this->table_name_log} hl {$join} WHERE {$where_sql}";
		$total     = (int) $this->wpdb->get_var($this->wpdb->prepare($count_sql, $where_args));

		$total_pages = $total > 0 ? (int) ceil($total / $per_page) : 1;

		if ($total === 0) {
			return array(
				'items'       => array(),
				'total'       => 0,
				'total_pages' => 1,
				'page'        => $page,
				'per_page'    => $per_page,
			);
		}

		// Phase 1 (Deferred Join): Retrieve only the IDs of the paginated rows.
		// This avoids dragging large `details` longtext blobs into the sort buffer / temp tables.
		$id_select_sql = "SELECT hl.id
			FROM {$this->table_name_log} hl
			{$join}
			WHERE {$where_sql}
			ORDER BY hl.timestamp DESC, hl.id DESC
			LIMIT %d OFFSET %d";

		$query_args  = array_merge($where_args, array($per_page, $offset));
		$matched_ids = $this->wpdb->get_col($this->wpdb->prepare($id_select_sql, $query_args));

		if (empty($matched_ids)) {
			return array(
				'items'       => array(),
				'total'       => $total,
				'total_pages' => $total_pages,
				'page'        => $page,
				'per_page'    => $per_page,
			);
		}

		return array(
			'items'       => $this->fetch_ai_error_items_by_ids($matched_ids),
			'total'       => $total,
			'total_pages' => $total_pages,
			'page'        => $page,
			'per_page'    => $per_page,
		);
	}

	/**
	 * Retrieve a single AI error record with full details by history log ID.
	 *
	 * @param int $log_id History log row ID.
	 * @return array|null
	 */
	public function get_ai_error_by_id($log_id) {
		$sql = "SELECT
				hl.id,
				hl.history_id,
				hl.history_type_id,
				hl.event_type,
				hl.event_status,
				hl.timestamp,
				hl.details,
				h.uuid as container_uuid,
				h.post_id,
				h.post_type,
				h.creation_method,
				h.status as container_status,
				h.generated_title,
				h.template_id,
				h.author_id,
				h.topic_id,
				h.created_at as container_created_at
			FROM {$this->table_name_log} hl
			INNER JOIN {$this->table_name} h ON hl.history_id = h.id
			WHERE hl.id = %d";

		$row = $this->wpdb->get_row($this->wpdb->prepare($sql, (int) $log_id));
		if (!$row) {
			return null;
		}

		return $this->format_ai_error_row($row, true);
	}

	/**
	 * Format an AI error log row into a structured array.
	 *
	 * @param object $row Database row object.
	 * @param bool   $include_full_details Whether to include full prompt/raw payload.
	 * @return array
	 */
	private function format_ai_error_row($row, $include_full_details = false) {
		$details   = $this->decode_ai_error_details(isset($row->details) ? $row->details : '');
		$component = $this->extract_ai_error_component($details);

		$raw_error = '';
		if (isset($details['context']['error']) && is_string($details['context']['error'])) {
			$raw_error = $details['context']['error'];
		} elseif (isset($details['message']) && is_string($details['message'])) {
			$raw_error = preg_replace('/^AI generation failed for [^:]+:\s*/i', '', $details['message']);
		}

		$message = isset($details['message']) && is_string($details['message'])
			? $details['message']
			: $raw_error;

		$formatted_date = '';
		$relative_date  = '';
		if (!empty($row->timestamp)) {
			$dt             = AIPS_DateTime::fromTimestamp((int) $row->timestamp);
			$formatted_date = $dt->format('M j, Y H:i:s');
			$relative_date  = AIPS_DateTime::formatRelativeOrAbsolute((int) $row->timestamp, 'M j, Y H:i:s');
		}

		$post_title = !empty($row->generated_title)
			? $row->generated_title
			: (!empty($row->creation_method) ? ucfirst(str_replace('_', ' ', $row->creation_method)) : sprintf(__('Run #%d', 'ai-post-scheduler'), (int) $row->history_id));

		$classification = AIPS_AI_Error_Classifier::classify($details);

		$formatted = array(
			'id'               => (int) $row->id,
			'history_id'       => (int) $row->history_id,
			'history_type_id'  => (int) $row->history_type_id,
			'timestamp'        => (int) $row->timestamp,
			'formatted_date'   => $formatted_date,
			'relative_date'    => $relative_date,
			'component'        => $component,
			'component_label'  => $component ? ucfirst(str_replace('_', ' ', $component)) : __('General', 'ai-post-scheduler'),
			'error_message'    => $raw_error ?: $message,
			'message'          => $message,
			'post_id'          => !empty($row->post_id) ? (int) $row->post_id : 0,
			'post_title'       => $post_title,
			'creation_method'  => !empty($row->creation_method) ? $row->creation_method : '',
			'container_status' => !empty($row->container_status) ? $row->container_status : '',
			'category'         => $classification['category'],
			'category_label'   => $classification['label'],
			'category_short'   => $classification['short_label'],
			'category_badge'   => $classification['badge_class'],
			'category_icon'    => $classification['icon'],
			'category_severity'=> $classification['severity'],
			'classification'   => $classification,
		);

		if ($include_full_details) {
			$prompt = '';
			if (isset($details['input']['prompt']) && is_string($details['input']['prompt'])) {
				$prompt = $details['input']['prompt'];
			} elseif (isset($details['input']['value']) && is_string($details['input']['value'])) {
				$prompt = $details['input']['value'];
			}

			$options = isset($details['input']['options']) && is_array($details['input']['options'])
				? $details['input']['options']
				: array();

			$formatted['prompt']            = $prompt;
			$formatted['options']           = $options;
			$formatted['context']           = isset($details['context']) ? $details['context'] : array();
			$formatted['raw_details']       = $details;
			$formatted['container_uuid']    = !empty($row->container_uuid) ? $row->container_uuid : '';
			$formatted['container_created'] = !empty($row->container_created_at) ? (int) $row->container_created_at : 0;
			$formatted['post_edit_url']     = !empty($row->post_id) ? get_edit_post_link((int) $row->post_id) : '';
			$formatted['support_report']    = AIPS_AI_Error_Classifier::generate_support_report($formatted);
		}

		return $formatted;
	}

	/**
	 * Retrieve aggregate statistics and category breakdown for AI errors.
	 *
	 * Each row is classified once with AIPS_AI_Error_Classifier, so a message
	 * that matches two signatures is counted in the winning category only and
	 * general is the classifier fallback rather than a remainder of overlapping sums.
	 *
	 * @param array $args Filter arguments (date_from, date_to, error_scope, search).
	 * @return array
	 */
	public function get_ai_error_summary_stats($args = array()) {
		$defaults = array(
			'date_from'   => 0,
			'date_to'     => 0,
			'error_scope' => 'ai_only',
			'search'      => '',
		);
		$args = wp_parse_args($args, $defaults);

		list($where_sql, $where_args, $join) = $this->build_ai_error_filter_sql($args);

		$cat_meta = AIPS_AI_Error_Classifier::get_categories();
		$counts   = array();
		foreach ($cat_meta as $slug => $meta) {
			$counts[$slug] = 0;
		}

		$components = array(
			'content'        => 0,
			'title'          => 0,
			'excerpt'        => 0,
			'featured_image' => 0,
			'topics'         => 0,
			'research'       => 0,
			'taxonomy'       => 0,
		);

		$total   = 0;
		$last_id = 0;
		$batch   = 500;
		do {
			$sql = "SELECT hl.id, hl.details
				FROM {$this->table_name_log} hl
				{$join}
				WHERE {$where_sql} AND hl.id > %d
				ORDER BY hl.id ASC
				LIMIT %d";
			$query_args = array_merge($where_args, array($last_id, $batch));
			$rows       = $this->wpdb->get_results($this->wpdb->prepare($sql, $query_args));
			if (!is_array($rows) || empty($rows)) {
				break;
			}

			foreach ($rows as $row) {
				$last_id = (int) $row->id;
				$total++;

				$details        = $this->decode_ai_error_details($row->details);
				$classification = AIPS_AI_Error_Classifier::classify($details);
				$slug           = isset($counts[$classification['category']])
					? $classification['category']
					: AIPS_AI_Error_Classifier::CATEGORY_GENERAL;
				$counts[$slug]++;

				$component_key = strtolower($this->extract_ai_error_component($details));
				if (isset($components[$component_key])) {
					$components[$component_key]++;
				}
			}
		} while (count($rows) === $batch);

		$ordered_slugs = array(
			AIPS_AI_Error_Classifier::CATEGORY_RATE_LIMIT,
			AIPS_AI_Error_Classifier::CATEGORY_AUTH,
			AIPS_AI_Error_Classifier::CATEGORY_CONTEXT_LENGTH,
			AIPS_AI_Error_Classifier::CATEGORY_TIMEOUT,
			AIPS_AI_Error_Classifier::CATEGORY_PROVIDER_DOWN,
			AIPS_AI_Error_Classifier::CATEGORY_CONTENT_POLICY,
			AIPS_AI_Error_Classifier::CATEGORY_JSON_PARSING,
			AIPS_AI_Error_Classifier::CATEGORY_GENERAL,
		);
		foreach (array_keys($counts) as $slug) {
			if (!in_array($slug, $ordered_slugs, true)) {
				$ordered_slugs[] = $slug;
			}
		}

		$categories = array();
		foreach ($ordered_slugs as $slug) {
			if (!isset($counts[$slug]) || !isset($cat_meta[$slug])) {
				continue;
			}
			$cnt = $counts[$slug];
			$categories[$slug] = array(
				'slug'        => $slug,
				'label'       => $cat_meta[$slug]['label'],
				'short_label' => $cat_meta[$slug]['short_label'],
				'badge_class' => $cat_meta[$slug]['badge_class'],
				'icon'        => $cat_meta[$slug]['icon'],
				'count'       => $cnt,
				'percentage'  => $total > 0 ? round(($cnt / $total) * 100, 1) : 0,
			);
		}

		$top_category = null;
		$highest_cnt  = 0;
		foreach ($categories as $cat) {
			if ($cat['count'] > $highest_cnt) {
				$highest_cnt  = $cat['count'];
				$top_category = $cat;
			}
		}

		$top_component    = null;
		$highest_comp_cnt = 0;
		foreach ($components as $comp_key => $comp_cnt) {
			if ($comp_cnt > $highest_comp_cnt) {
				$highest_comp_cnt = $comp_cnt;
				$top_component    = array(
					'key'        => $comp_key,
					'label'      => ucfirst(str_replace('_', ' ', $comp_key)),
					'count'      => $comp_cnt,
					'percentage' => $total > 0 ? round(($comp_cnt / $total) * 100, 1) : 0,
				);
			}
		}

		return array(
			'total_errors'  => $total,
			'categories'    => $categories,
			'top_category'  => $top_category,
			'top_component' => $top_component,
		);
	}

	/**
	 * Build the shared date, scope, component, and search filter for AI error queries.
	 *
	 * Category is intentionally omitted. Callers classify rows with
	 * AIPS_AI_Error_Classifier so one error cannot land in two categories.
	 *
	 * @param array $args Filter arguments.
	 * @return array{0:string,1:array,2:string} WHERE SQL, prepare arguments, and optional history join.
	 */
	private function build_ai_error_filter_sql(array $args) {
		$where_clauses = array('1=1');
		$where_args    = array();

		if (isset($args['error_scope']) && 'all' === $args['error_scope']) {
			$where_clauses[] = 'hl.history_type_id = %d';
			$where_args[]    = AIPS_History_Type::ERROR;
		} else {
			$where_clauses[] = 'hl.history_type_id = %d';
			$where_args[]    = AIPS_History_Type::ERROR;
			$where_clauses[] = 'hl.details LIKE %s';
			$where_args[]    = '%AI generation failed%';
		}

		if (!empty($args['date_from'])) {
			$where_clauses[] = 'hl.timestamp >= %d';
			$where_args[]    = (int) $args['date_from'];
		}
		if (!empty($args['date_to'])) {
			$where_clauses[] = 'hl.timestamp <= %d';
			$where_args[]    = (int) $args['date_to'];
		}

		if (!empty($args['component'])) {
			$where_clauses[] = 'hl.details LIKE %s';
			$where_args[]    = '%"component":"' . $this->wpdb->esc_like(sanitize_key($args['component'])) . '"%';
		}

		$join = '';
		if (!empty($args['search'])) {
			$search_like     = '%' . $this->wpdb->esc_like(sanitize_text_field($args['search'])) . '%';
			$where_clauses[] = '(hl.details LIKE %s OR h.generated_title LIKE %s)';
			$where_args[]    = $search_like;
			$where_args[]    = $search_like;
			$join            = "INNER JOIN {$this->table_name} h ON hl.history_id = h.id";
		}

		return array(implode(' AND ', $where_clauses), $where_args, $join);
	}

	/**
	 * Normalize a requested category slug to a known classifier category.
	 *
	 * @param mixed $category Raw category argument.
	 * @return string Empty when the list should not be category-filtered.
	 */
	private function normalize_ai_error_category($category) {
		$slug = sanitize_key((string) $category);
		if ('' === $slug || 'all' === $slug) {
			return '';
		}

		$known = AIPS_AI_Error_Classifier::get_categories();
		return isset($known[$slug]) ? $slug : '';
	}

	/**
	 * Page AI errors whose classifier category matches $category.
	 *
	 * @param string $where_sql  Prepared WHERE clause without category predicates.
	 * @param array  $where_args Prepare arguments for $where_sql.
	 * @param string $join       Optional history join SQL.
	 * @param string $category   Classifier category slug.
	 * @param int    $page       Requested page.
	 * @param int    $per_page   Page size.
	 * @param int    $offset     Row offset.
	 * @return array{items:array,total:int,total_pages:int,page:int,per_page:int}
	 */
	private function get_ai_errors_for_category($where_sql, $where_args, $join, $category, $page, $per_page, $offset) {
		$matched_ids = array();
		$batch       = 500;
		$scan_offset = 0;
		$count       = 0;

		do {
			$sql = "SELECT hl.id, hl.details
				FROM {$this->table_name_log} hl
				{$join}
				WHERE {$where_sql}
				ORDER BY hl.timestamp DESC, hl.id DESC
				LIMIT %d OFFSET %d";
			$query_args = array_merge($where_args, array($batch, $scan_offset));
			$rows       = $this->wpdb->get_results($this->wpdb->prepare($sql, $query_args));
			if (!is_array($rows) || empty($rows)) {
				break;
			}

			$count = count($rows);
			$scan_offset += $count;
			foreach ($rows as $row) {
				$details        = $this->decode_ai_error_details($row->details);
				$classification = AIPS_AI_Error_Classifier::classify($details);
				if ($classification['category'] === $category) {
					$matched_ids[] = (int) $row->id;
				}
			}
		} while ($count === $batch);

		$total       = count($matched_ids);
		$total_pages = $total > 0 ? (int) ceil($total / $per_page) : 1;
		if (0 === $total) {
			return array(
				'items'       => array(),
				'total'       => 0,
				'total_pages' => 1,
				'page'        => $page,
				'per_page'    => $per_page,
			);
		}

		$page_ids = array_slice($matched_ids, $offset, $per_page);
		return array(
			'items'       => $this->fetch_ai_error_items_by_ids($page_ids),
			'total'       => $total,
			'total_pages' => $total_pages,
			'page'        => $page,
			'per_page'    => $per_page,
		);
	}

	/**
	 * Load formatted AI error rows for an ordered list of history-log IDs.
	 *
	 * @param array $ids History log IDs.
	 * @return array
	 */
	private function fetch_ai_error_items_by_ids(array $ids) {
		$ids = array_values(array_filter(array_map('intval', $ids)));
		if (empty($ids)) {
			return array();
		}

		$placeholders = implode(', ', array_fill(0, count($ids), '%d'));
		$fetch_sql    = "SELECT
				hl.id,
				hl.history_id,
				hl.history_type_id,
				hl.event_type,
				hl.event_status,
				hl.timestamp,
				hl.details,
				h.uuid as container_uuid,
				h.post_id,
				h.post_type,
				h.creation_method,
				h.status as container_status,
				h.generated_title,
				h.template_id,
				h.author_id,
				h.topic_id,
				h.created_at as container_created_at
			FROM {$this->table_name_log} hl
			LEFT JOIN {$this->table_name} h ON hl.history_id = h.id
			WHERE hl.id IN ({$placeholders})
			ORDER BY hl.timestamp DESC, hl.id DESC";

		$rows  = $this->wpdb->get_results($this->wpdb->prepare($fetch_sql, $ids));
		$items = array();
		if (!empty($rows)) {
			foreach ($rows as $row) {
				$items[] = $this->format_ai_error_row($row, false);
			}
		}

		return $items;
	}

	/**
	 * Decode a history-log details payload into an array.
	 *
	 * @param mixed $details Raw details value.
	 * @return array
	 */
	private function decode_ai_error_details($details) {
		if (is_array($details)) {
			return $details;
		}
		if (!is_string($details) || '' === $details) {
			return array();
		}

		$decoded = json_decode($details, true);
		return is_array($decoded) ? $decoded : array();
	}

	/**
	 * Resolve the generation component recorded on an AI error payload.
	 *
	 * @param array $details Decoded log details.
	 * @return string
	 */
	private function extract_ai_error_component(array $details) {
		if (isset($details['context']['component']) && is_string($details['context']['component'])) {
			return $details['context']['component'];
		}
		if (isset($details['input']['component']) && is_string($details['input']['component'])) {
			return $details['input']['component'];
		}
		if (isset($details['message']) && is_string($details['message']) && preg_match('/AI generation failed for ([^:]+):/i', $details['message'], $m)) {
			return trim($m[1]);
		}

		return '';
	}

    /**
     * Return the repository cache group for history reads.
     *
     * @return string
     */
}


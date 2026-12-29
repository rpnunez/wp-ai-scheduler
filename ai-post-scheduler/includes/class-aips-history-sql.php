<?php
/**
 * History SQL
 *
 * SQL fragments shared by the history repositories (main, analytics and
 * maintenance) and by the other repositories that report on generation runs.
 * Each fragment is defined once here so the queries that use it cannot drift
 * apart.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.2
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_History_Sql
 */
class AIPS_History_Sql {

	/**
	 * Comma-separated, escaped SQL string literals for a list of values.
	 *
	 * @param string[] $values Values to quote.
	 * @return string e.g. "'a', 'b'"
	 */
	public static function quoted_list(array $values) {
		return implode(', ', array_map(function ($value) {
			return "'" . esc_sql($value) . "'";
		}, $values));
	}

	/**
	 * SQL condition matching one or more record kinds.
	 *
	 * @param string|string[] $kinds Single kind or array of kinds ('generation', 'job', 'event').
	 * @param string          $alias Optional table alias (without the dot).
	 * @return string SQL snippet e.g. "record_kind = 'generation'" or "h.record_kind IN ('generation', 'job')".
	 */
	public static function kind_condition($kinds, $alias = '') {
		$kinds  = array_values(array_intersect((array) $kinds, AIPS_History_Record_Kind::all()));
		$prefix = ($alias !== '') ? $alias . '.' : '';

		if (empty($kinds)) {
			return '1=0';
		}

		if (count($kinds) === 1) {
			return $prefix . "record_kind = '" . esc_sql($kinds[0]) . "'";
		}

		$in_sql = implode("', '", array_map('esc_sql', $kinds));
		return $prefix . "record_kind IN ('" . $in_sql . "')";
	}

	/**
	 * SQL condition matching generation runs: rows whose stored record_kind is
	 * 'generation'.
	 *
	 * The kind is written with the row (see AIPS_History_Record_Kind), so no query has
	 * to guess from creation_method names which rows are real post generations.
	 *
	 * @param string $alias Optional table alias (without the dot).
	 * @return string
	 */
	public static function generation_run_condition($alias = '') {
		return self::kind_condition(AIPS_History_Record_Kind::GENERATION, $alias);
	}

	/**
	 * SQL condition matching background-job rows: content indexing, embeddings, bulk
	 * slices, source fetches and the like.
	 *
	 * Reported separately from the run figures (see AIPS_History_Analytics_Repository::get_stats()['jobs']).
	 *
	 * @param string $alias Optional table alias (without the dot).
	 * @return string
	 */
	public static function background_job_condition($alias = '') {
		return self::kind_condition(AIPS_History_Record_Kind::JOB, $alias);
	}

	/**
	 * SQL condition for rows that carry any linkage (method, template, topic, post or
	 * author). The default History list excludes legacy orphaned containers without it.
	 *
	 * Uses the indexed virtual `has_context` column when the 3.12.3 migration created
	 * it, otherwise the equivalent five-column expression.
	 *
	 * @param string $alias Optional table alias (without the dot).
	 * @return string
	 */
	public static function has_context_condition($alias = '') {
		global $wpdb;
		$prefix = ($alias !== '') ? $alias . '.' : '';

		if ($wpdb instanceof wpdb && '1' === (string) get_option('aips_history_has_context', '0')) {
			return "{$prefix}has_context = 1";
		}

		return "NOT ({$prefix}creation_method IS NULL AND {$prefix}template_id IS NULL AND {$prefix}topic_id IS NULL AND {$prefix}post_id IS NULL AND {$prefix}author_id IS NULL)";
	}

	/**
	 * Derived table holding the newest completed/partial generation run per post.
	 *
	 * Join on `latest_history_id = h.id`. Event rows are always newer than the run
	 * they describe, so a bare MAX(id) per post would pick them instead.
	 *
	 * @param array $filters {
	 *     Optional filters.
	 *
	 *     @type string $post_status Restrict to posts with this wp_posts.post_status. The
	 *                               newest run per post is unchanged by it; it only keeps
	 *                               the aggregate from scanning posts the caller will
	 *                               discard anyway.
	 *     @type int    $campaign_id Restrict to this campaign. Unlike post_status this
	 *                               changes which run is newest: only that campaign's runs
	 *                               are considered.
	 *     @type int    $post_id     Restrict to this post (an indexed lookup, for
	 *                               single-post updates).
	 * }
	 * @return string Parenthesised sub-select exposing post_id and latest_history_id.
	 */
	public static function latest_generation_run_subquery(array $filters = array()) {
		global $wpdb;

		$table             = $wpdb->prefix . 'aips_history';
		$join              = '';
		$post_status       = isset($filters['post_status']) ? (string) $filters['post_status'] : '';
		$campaign_id       = isset($filters['campaign_id']) ? absint($filters['campaign_id']) : 0;
		$post_id           = isset($filters['post_id']) ? absint($filters['post_id']) : 0;
		$partial_meta_only = !empty($filters['partial_meta_only']);
		if ($post_status !== '') {
			$join = "INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id AND p.post_status = '" . esc_sql($post_status) . "'";
		}
		$campaign_sql = $campaign_id ? "AND r.campaign_id = {$campaign_id}" : '';
		$post_sql     = $post_id ? "AND r.post_id = {$post_id}" : '';

		if ($partial_meta_only) {
			// Drive from the tiny set of posts carrying partial-generation meta instead
			// of aggregating every generation run across the entire history table.
			$incomplete_key  = esc_sql(AIPS_Post_Manager::META_GENERATION_INCOMPLETE);
			$had_partial_key = esc_sql(AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL);
			$pm_post_where   = $post_id ? "AND post_id = {$post_id}" : '';

			return "(SELECT pm.post_id,
					(SELECT MAX(r.id)
					 FROM {$table} r
					 WHERE r.post_id = pm.post_id
					   AND r.status IN ('completed', 'partial')
					   {$campaign_sql}
					   AND " . self::generation_run_condition('r') . ") AS latest_history_id
				FROM (SELECT DISTINCT post_id
					  FROM {$wpdb->postmeta}
					  WHERE meta_key IN ('{$incomplete_key}', '{$had_partial_key}')
					    AND meta_value = 'true'
					    {$pm_post_where}) pm)";
		}

		if ($post_status !== '') {
			// Drive from the (few) posts in this status and probe the newest run for
			// each through the (post_id, status) index, instead of aggregating every
			// generation run in the history table and discarding most of it.
			$post_where = $post_id ? "AND p.ID = {$post_id}" : '';

			return "(SELECT p.ID AS post_id,
					(SELECT MAX(r.id)
					 FROM {$table} r
					 WHERE r.post_id = p.ID
					   AND r.status IN ('completed', 'partial')
					   {$campaign_sql}
					   AND " . self::generation_run_condition('r') . ") AS latest_history_id
				FROM {$wpdb->posts} p
				WHERE p.post_status = '" . esc_sql($post_status) . "'
				  {$post_where})";
		}

		return "(SELECT r.post_id, MAX(r.id) AS latest_history_id
				FROM {$table} r
				{$join}
				WHERE r.status IN ('completed', 'partial')
				  AND r.post_id IS NOT NULL
				  {$campaign_sql}
				  {$post_sql}
				  AND " . self::generation_run_condition('r') . "
				GROUP BY r.post_id)";
	}

	/**
	 * SQL condition that is true for a processing run that has gone idle.
	 *
	 * Idle means no log entry (falling back to created_at) within the run's
	 * threshold. The threshold comes from AIPS_History_Stalled_Policy for each
	 * creation method currently in progress, so the SQL (filter, stats, queue
	 * health) and the per-row badge share one definition, including any
	 * aips_history_stalled_after_seconds override. Placeholders and args are
	 * returned together so callers can splice the condition into any clause.
	 *
	 * @param string $alias History table alias, without the dot. Empty for none.
	 * @return array{0:string,1:array} Tuple of [sql, args].
	 */
	public static function stalled_condition($alias = 'h') {
		global $wpdb;

		$history_table = $wpdb->prefix . 'aips_history';
		$log_table     = $wpdb->prefix . 'aips_history_log';
		$prefix        = ($alias !== '') ? $alias . '.' : '';
		$now           = AIPS_DateTime::now()->timestamp();
		$last_activity = "GREATEST({$prefix}created_at, COALESCE((SELECT MAX(sl.timestamp) FROM {$log_table} sl WHERE sl.history_id = {$prefix}id), 0))";

		$methods = $wpdb->get_col("SELECT DISTINCT COALESCE(creation_method, '') FROM {$history_table} WHERE status = 'processing'");

		$cases   = '';
		$args    = array();
		$loosest = $now - AIPS_History_Stalled_Policy::threshold_seconds('');
		foreach ((array) $methods as $method) {
			if ($method === '') {
				continue;
			}
			$cases .= ' WHEN %s THEN %d';
			$args[] = (string) $method;
			$cutoff = $now - AIPS_History_Stalled_Policy::threshold_seconds($method);
			$args[] = $cutoff;
			$loosest = max($loosest, $cutoff);
		}
		$args[] = $now - AIPS_History_Stalled_Policy::threshold_seconds('');

		// With no in-progress method to special-case, a CASE without any WHEN is a SQL
		// syntax error, so fall back to the default threshold alone.
		$threshold = $cases === ''
			? '%d'
			: "CASE COALESCE({$prefix}creation_method, ''){$cases} ELSE %d END";

		// Last activity is never earlier than created_at, so a row created after the
		// loosest cutoff cannot be stalled. This lets the status_created index skip
		// the per-row log lookup for recent rows.
		array_unshift($args, $loosest);

		return array("({$prefix}status = 'processing' AND {$prefix}created_at < %d AND {$last_activity} < {$threshold})", $args);
	}

	/**
	 * Whether the history-log table carries the indexed event_type / event_status
	 * columns introduced in 3.5.0.
	 *
	 * Not memoized here: each repository memoizes the answer for its own lifetime.
	 *
	 * @return bool
	 */
	public static function log_has_event_columns() {
		global $wpdb;

		$log_table = $wpdb->prefix . 'aips_history_log';
		$column    = $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$log_table}` LIKE %s", 'event_type'));

		return $column === 'event_type';
	}
}

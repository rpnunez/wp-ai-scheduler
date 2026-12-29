<?php
/**
 * History Maintenance Repository
 *
 * One-off backfills and repairs of stored History rows: record-kind and
 * post-type backfills, status repairs, closing orphaned or stalled runs, and
 * keeping a post's latest generation run in step with its components. These
 * run from migrations, diagnostics and the generation reconcilers, never from
 * page reads.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.2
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
 * Class AIPS_History_Maintenance_Repository
 */
class AIPS_History_Maintenance_Repository {
	use AIPS_History_Cacheable_Repository;

	/**
	 * @var self|null Singleton instance.
	 */
	private static $instance = null;

	/**
	 * @var wpdb WordPress database abstraction object.
	 */
	private $wpdb;

	/**
	 * @var string History table name (with prefix).
	 */
	private $table_name;

	/**
	 * @var string History log table name (with prefix).
	 */
	private $table_name_log;

	/**
	 * @var bool|null Memoized AIPS_History_Sql::log_has_event_columns() result.
	 */
	private $log_has_event_columns = null;

	/**
	 * Get the shared singleton instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if (self::$instance === null) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Initialize the repository.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb           = $wpdb;
		$this->table_name     = $wpdb->prefix . 'aips_history';
		$this->table_name_log = $wpdb->prefix . 'aips_history_log';
	}

	/**
	 * Backfill missing campaign attribution on history rows.
	 *
	 * Two sources are used, in order:
	 * 1. The `_aips_campaign_id` meta stamped on posts a campaign generated.
	 * 2. The campaign-template pivot, but only for templates that belong to exactly
	 *    one campaign. A template shared by several campaigns cannot tell which
	 *    campaign ran it, so its rows are left unattributed.
	 *
	 * @param int $campaign_id Optional campaign ID scope.
	 * @return int Number of history rows repaired.
	 */
	public function repair_missing_campaign_ids($campaign_id = 0) {
		$pivot_table = $this->wpdb->prefix . 'aips_campaign_templates';
		$campaign_id = absint($campaign_id);
		$meta_scope  = $campaign_id > 0 ? $this->wpdb->prepare('AND pm.meta_value = %s', (string) $campaign_id) : "AND pm.meta_value > 0";
		$pivot_scope = $campaign_id > 0 ? $this->wpdb->prepare('AND single_ct.single_campaign_id = %d', $campaign_id) : '';

		$from_meta = $this->wpdb->query(
			"UPDATE {$this->table_name} h
			INNER JOIN {$this->wpdb->postmeta} pm ON h.post_id = pm.post_id AND pm.meta_key = '_aips_campaign_id'
			SET h.campaign_id = CAST(pm.meta_value AS UNSIGNED)
			WHERE h.campaign_id IS NULL
			{$meta_scope}"
		);

		$from_pivot = $this->wpdb->query(
			"UPDATE {$this->table_name} h
			INNER JOIN (
				SELECT template_id, MAX(campaign_id) AS single_campaign_id
				FROM {$pivot_table}
				GROUP BY template_id
				HAVING COUNT(DISTINCT campaign_id) = 1
			) single_ct ON h.template_id = single_ct.template_id
			SET h.campaign_id = single_ct.single_campaign_id
			WHERE h.campaign_id IS NULL
			{$pivot_scope}"
		);

		$repaired = (int) $from_meta + (int) $from_pivot;
		if ($repaired > 0) {
			$this->invalidate_cache_domain('history', array(), 'history_mutated');
		}

		return $repaired;
	}

	/**
	 * Keep a post's latest generation run in step with its component state.
	 *
	 * A generation that finished with missing components is 'partial'; once the
	 * components are fixed it becomes 'completed' again (and vice versa). The row that
	 * moves is the post's newest completed/partial generation run, the same row the
	 * Pending Review and Partial Generations tabs show. Indexing, other background jobs
	 * and event containers carry the post_id too and are always newer than the run, so
	 * they are never the target; failed and in-progress rows are left alone.
	 *
	 * @param int  $post_id    Post ID.
	 * @param bool $incomplete Whether any component is still missing.
	 * @return bool True when a row changed.
	 */
	public function sync_generation_status_for_post($post_id, $incomplete) {
		$post_id = absint($post_id);
		if (!$post_id) {
			return false;
		}

		// One conditional UPDATE: no read is needed to find out the row is already correct.
		$target     = $incomplete ? 'partial' : 'completed';
		$latest_run = AIPS_History_Sql::latest_generation_run_subquery(array('post_id' => $post_id));

		$updated = $this->wpdb->query($this->wpdb->prepare(
			"UPDATE {$this->table_name} h
			 INNER JOIN {$latest_run} latest ON latest.latest_history_id = h.id
			 SET h.status = %s
			 WHERE h.status <> %s",
			$target,
			$target
		));

		return $this->finish_bulk_status_update($updated) > 0;
	}

	/**
	 * Classify existing rows as generation runs or background jobs.
	 *
	 * The schema upgrade adds record_kind with the default 'event', so every existing
	 * row starts as an event. This promotes the rows that are generation runs or jobs
	 * from their creation_method, in batches. Only rows still marked 'event' are
	 * touched, so a kind written by newer code is never overwritten and a second run
	 * changes nothing.
	 *
	 * 'bulk_generate' is both the Planner's per-post run and the bulk summary container:
	 * a completed row without a post is the summary and becomes a job; with a post, or
	 * failed, pending or in progress, it is a run. New rows are tagged when written;
	 * this is the best available rule for historic ones.
	 *
	 * Rows that carry a post but match no known method are left as events; they are
	 * returned in `unclassified` (method => count) so the caller can report them.
	 *
	 * @param int $batch_size Rows updated per statement.
	 * @return array{generation:int, job:int, errors:int, unclassified:array<string,int>}
	 */
	public function backfill_record_kind($batch_size = 1000) {
		$batch_size = max(1, absint($batch_size));

		$runs   = AIPS_History_Sql::quoted_list(AIPS_History_Record_Kind::generation_run_creation_methods());
		$events = AIPS_History_Sql::quoted_list(AIPS_History_Record_Kind::event_creation_methods());
		$jobs   = AIPS_History_Sql::quoted_list(AIPS_History_Record_Kind::job_creation_methods());
		$chain  = array();
		foreach (AIPS_History_Record_Kind::chain_method_patterns() as $pattern) {
			$chain[] = "creation_method LIKE '{$pattern}'";
		}

		// Only a finished row can be told apart: a Planner run that is still pending or
		// in progress has no post yet either, and must stay a generation.
		$bulk_summary = "(creation_method = 'bulk_generate' AND post_id IS NULL AND status = 'completed')";

		$conditions = array(
			AIPS_History_Record_Kind::GENERATION => "((creation_method IN ({$runs}) AND NOT {$bulk_summary})"
				. " OR ((creation_method IS NULL OR creation_method = '')"
				. ' AND (template_id IS NOT NULL OR topic_id IS NOT NULL OR post_id IS NOT NULL OR author_id IS NOT NULL)))',
			AIPS_History_Record_Kind::JOB        => '(((creation_method IN (' . $jobs . ') OR ' . implode(' OR ', $chain) . ')'
				. " AND creation_method NOT IN ({$runs}) AND creation_method NOT IN ({$events}))"
				. " OR {$bulk_summary})",
		);

		$counts = array(AIPS_History_Record_Kind::GENERATION => 0, AIPS_History_Record_Kind::JOB => 0);
		$errors = 0;

		// The SQL contains LIKE wildcards, so it is not passed through prepare(); every
		// interpolated value is a code constant or an integer.
		foreach ($conditions as $kind => $condition) {
			$total = 0;
			do {
				$changed = $this->wpdb->query(
					"UPDATE {$this->table_name} SET record_kind = '{$kind}' WHERE record_kind = 'event' AND {$condition} LIMIT {$batch_size}"
				);
				if ($changed === false) {
					$errors++;
					break;
				}
				$total += (int) $changed;
			} while ((int) $changed === $batch_size);

			$counts[$kind] = $this->finish_bulk_status_update($total);
		}

		return array(
			'generation'   => $counts[AIPS_History_Record_Kind::GENERATION],
			'job'          => $counts[AIPS_History_Record_Kind::JOB],
			'errors'       => $errors,
			'unclassified' => $this->unclassified_methods_with_posts(),
		);
	}

	/**
	 * Creation methods of rows that carry a post but are still marked 'event' without
	 * being a known event type: the rows a name-based backfill may have misjudged.
	 *
	 * @param int $limit Maximum number of methods to return.
	 * @return array<string,int> creation_method => row count, most frequent first.
	 */
	private function unclassified_methods_with_posts($limit = 10) {
		$events = AIPS_History_Sql::quoted_list(AIPS_History_Record_Kind::event_creation_methods());
		$rows   = $this->wpdb->get_results(
			"SELECT creation_method AS method, COUNT(*) AS n
			 FROM {$this->table_name}
			 WHERE record_kind = 'event'
			   AND post_id IS NOT NULL
			   AND creation_method NOT IN ({$events})
			 GROUP BY creation_method
			 ORDER BY n DESC
			 LIMIT " . absint($limit)
		);

		$methods = array();
		foreach ((array) $rows as $row) {
			$methods[(string) $row->method] = (int) $row->n;
		}

		return $methods;
	}

	/**
	 * Fill aips_history.post_type from the linked post for generation runs that lack it.
	 *
	 * Rows written after the column was introduced (3.4.0) but before the write path
	 * populated it have a NULL post_type. Only generation-run rows whose post still
	 * exists are touched, an existing value is never overwritten, and event rows are
	 * left alone. Batched and idempotent.
	 *
	 * @param int $batch_size Rows updated per statement.
	 * @return int Number of rows changed.
	 */
	public function backfill_post_type($batch_size = 500) {
		$batch_size    = max(1, absint($batch_size));
		$posts_table   = $this->wpdb->posts;
		$run_condition = AIPS_History_Sql::generation_run_condition('h');
		$total         = 0;

		do {
			$ids = $this->wpdb->get_col($this->wpdb->prepare(
				"SELECT h.id
				 FROM {$this->table_name} h
				 INNER JOIN {$posts_table} p ON p.ID = h.post_id
				 WHERE h.post_id IS NOT NULL
				   AND (h.post_type IS NULL OR h.post_type = '')
				   AND p.post_type <> ''
				   AND {$run_condition}
				 LIMIT %d",
				$batch_size
			));
			if (empty($ids)) {
				break;
			}

			$ids          = array_map('intval', $ids);
			$placeholders = implode(', ', array_fill(0, count($ids), '%d'));
			$updated      = $this->wpdb->query($this->wpdb->prepare(
				"UPDATE {$this->table_name} h
				 INNER JOIN {$posts_table} p ON p.ID = h.post_id
				 SET h.post_type = p.post_type
				 WHERE h.id IN ({$placeholders})",
				$ids
			));
			if ($updated === false) {
				return $this->finish_bulk_status_update(false);
			}
			if ($updated < 1) {
				break;
			}
			$total += (int) $updated;
		} while (count($ids) === $batch_size);

		return $this->finish_bulk_status_update($total);
	}

	/**
	 * Mark existing generation runs as partial when their post is flagged incomplete.
	 *
	 * One-time backfill for rows written before generations could be 'partial'.
	 * Only the newest generation run of each post is touched.
	 *
	 * @return int Number of rows changed.
	 */
	public function backfill_partial_generation_status() {
		return $this->finish_bulk_status_update(
			$this->set_run_status_by_incomplete_flag('true', 'completed', 'partial')
		);
	}

	/**
	 * Move each post's newest generation run between statuses according to its post's
	 * incomplete flag.
	 *
	 * @param string $flag   Value the post's incomplete meta must have ('true' or 'false').
	 * @param string $from   Current run status to change.
	 * @param string $to     New run status.
	 * @return int|false Rows changed, or false when the query failed.
	 */
	private function set_run_status_by_incomplete_flag($flag, $from, $to) {
		$latest_run = AIPS_History_Sql::latest_generation_run_subquery();

		return $this->wpdb->query($this->wpdb->prepare(
			"UPDATE {$this->table_name} h
			 INNER JOIN {$latest_run} latest ON latest.latest_history_id = h.id
			 INNER JOIN {$this->wpdb->postmeta} pm ON pm.post_id = h.post_id AND pm.meta_key = %s AND pm.meta_value = %s
			 SET h.status = %s
			 WHERE h.status = %s",
			AIPS_Post_Manager::META_GENERATION_INCOMPLETE,
			$flag,
			$to,
			$from
		));
	}

	/**
	 * Repair statuses written by the sync before it targeted the generation run.
	 *
	 * The sync and the 3.7.13 backfill picked each post's newest non-event row, which
	 * for an indexed post is the content_indexing row. That row was marked 'partial'
	 * (indexing never ends partial) while the real run kept its old status. This:
	 *
	 * 1. resets content_indexing rows that carry a post_id from 'partial' to 'completed'
	 *    (only that creation_method: it is the only background job the old sync reached
	 *    in practice, and any other 'partial' row may be a real run the allowlist does
	 *    not name);
	 * 2. marks each post's newest run 'partial' when its post is flagged incomplete;
	 * 3. marks it 'completed' again when the post's incomplete flag is 'false'.
	 *
	 * Idempotent: a second run changes nothing.
	 *
	 * @return array{jobs_reset:int, marked_partial:int, marked_completed:int, errors:int}
	 *         `errors` counts the statements that failed; callers should not treat the
	 *         repair as done when it is above zero.
	 */
	public function repair_generation_statuses() {
		$jobs_reset = $this->wpdb->query(
			"UPDATE {$this->table_name}
			 SET status = 'completed'
			 WHERE post_id IS NOT NULL
			   AND status = 'partial'
			   AND creation_method = 'content_indexing'"
		);
		$marked_partial   = $this->set_run_status_by_incomplete_flag('true', 'completed', 'partial');
		$marked_completed = $this->set_run_status_by_incomplete_flag('false', 'partial', 'completed');

		$errors = count(array_filter(array($jobs_reset, $marked_partial, $marked_completed), function ($result) {
			return $result === false;
		}));

		return array(
			'jobs_reset'       => $this->finish_bulk_status_update($jobs_reset),
			'marked_partial'   => $this->finish_bulk_status_update($marked_partial),
			'marked_completed' => $this->finish_bulk_status_update($marked_completed),
			'errors'           => $errors,
		);
	}

	/**
	 * Close event-only containers that were left in 'processing'.
	 *
	 * One-shot event containers (review-queue actions, topic-generation wrappers,
	 * notifications) used to be created without ever being closed. A container is
	 * closed as 'failed' when any of its log entries carries a failed event status,
	 * and as 'completed' otherwise. completed_at is set to its last log activity.
	 *
	 * @param string[] $creation_methods creation_method values to repair.
	 * @return int Number of rows closed.
	 */
	public function close_orphaned_event_rows(array $creation_methods) {
		$creation_methods = array_values(array_filter(array_map('strval', $creation_methods)));

		// Without the indexed event_status column a failed run cannot be told
		// apart from a successful one, so leave the rows untouched.
		if (empty($creation_methods) || !$this->log_has_event_columns()) {
			return 0;
		}

		$placeholders = implode(', ', array_fill(0, count($creation_methods), '%s'));

		$updated = $this->wpdb->query($this->wpdb->prepare(
			"UPDATE {$this->table_name} h
			 SET h.status = CASE
					 WHEN EXISTS (
						 SELECT 1 FROM {$this->table_name_log} l
						 WHERE l.history_id = h.id AND l.event_status = 'failed'
					 ) THEN 'failed'
					 ELSE 'completed'
				 END,
				 h.completed_at = GREATEST(
					 h.created_at,
					 COALESCE((SELECT MAX(l2.timestamp) FROM {$this->table_name_log} l2 WHERE l2.history_id = h.id), 0)
				 )
			 WHERE h.status = 'processing'
			   AND h.creation_method IN ({$placeholders})",
			$creation_methods
		));

		return $this->finish_bulk_status_update($updated);
	}

	/**
	 * Close 'processing' containers that have shown no activity for a while.
	 *
	 * Last activity is the newest log entry, falling back to created_at. Matching
	 * rows are closed as 'terminated' (never deleted) with an explanatory message,
	 * so a genuinely running job keeps its row and a dead one stops showing as
	 * in progress.
	 *
	 * @param int      $stale_seconds   Inactivity, in seconds, after which a row is stale.
	 * @param string[] $exclude_methods creation_method values that must never be closed
	 *                                  (persistent lifecycle containers).
	 * @return int Number of rows closed.
	 */
	public function close_stale_processing_rows($stale_seconds, array $exclude_methods = array()) {
		$stale_seconds = max(60, (int) $stale_seconds);
		$cutoff        = AIPS_DateTime::now()->timestamp() - $stale_seconds;
		$last_activity = "GREATEST(h.created_at, COALESCE((SELECT MAX(l.timestamp) FROM {$this->table_name_log} l WHERE l.history_id = h.id), 0))";

		// Placeholders appear in SQL order: message, excluded methods, cutoff.
		$args            = array(__('Closed automatically: no activity was recorded and the run did not finish.', 'ai-post-scheduler'));
		$where_exclude   = '';
		$exclude_methods = array_values(array_filter(array_map('strval', $exclude_methods)));
		if (!empty($exclude_methods)) {
			$where_exclude = " AND COALESCE(h.creation_method, '') NOT IN (" . implode(', ', array_fill(0, count($exclude_methods), '%s')) . ')';
			$args          = array_merge($args, $exclude_methods);
		}
		$args[] = $cutoff;

		$updated = $this->wpdb->query($this->wpdb->prepare(
			"UPDATE {$this->table_name} h
			 SET h.completed_at = {$last_activity},
				 h.error_message = CASE WHEN h.error_message IS NULL OR h.error_message = '' THEN %s ELSE h.error_message END,
				 h.status = 'terminated'
			 WHERE h.status = 'processing'{$where_exclude}
			   AND {$last_activity} < %d",
			$args
		));

		return $this->finish_bulk_status_update($updated);
	}

	/**
	 * Close runs that are currently shown as Stalled.
	 *
	 * Uses the same idle thresholds as the Stalled status (15 minutes for
	 * generation runs, longer for chained jobs), so a run that History still shows
	 * as Processing is never closed. Rows are marked 'terminated', not deleted.
	 * Scoped by default to generation runs, matching the Clear In-Progress button in the
	 * Generation runs overview card. Event rows are never closed.
	 *
	 * @param string|string[] $kinds           Record kinds to close. Default 'generation'.
	 * @param string[]        $exclude_methods Optional creation_method values that must never be closed.
	 * @return int Number of rows closed.
	 */
	public function close_stalled_processing_rows($kinds = AIPS_History_Record_Kind::GENERATION, array $exclude_methods = array()) {
		// If an array of exclude_methods was passed into first parameter (legacy callers), adapt gracefully.
		if (is_array($kinds) && !empty($kinds) && !AIPS_History_Record_Kind::is_valid(reset($kinds))) {
			$exclude_methods = $kinds;
			$kinds           = AIPS_History_Record_Kind::GENERATION;
		}

		list($stalled_sql, $stalled_args) = AIPS_History_Sql::stalled_condition('h');
		$kind_sql                          = AIPS_History_Sql::kind_condition($kinds, 'h');

		$args            = array(__('Closed automatically: no activity was recorded and the run did not finish.', 'ai-post-scheduler'));
		$args            = array_merge($args, $stalled_args);
		$where_exclude   = '';
		$exclude_methods = array_values(array_filter(array_map('strval', $exclude_methods)));
		if (!empty($exclude_methods)) {
			$where_exclude = " AND COALESCE(h.creation_method, '') NOT IN (" . implode(', ', array_fill(0, count($exclude_methods), '%s')) . ')';
			$args          = array_merge($args, $exclude_methods);
		}

		$updated = $this->wpdb->query($this->wpdb->prepare(
			"UPDATE {$this->table_name} h
			 SET h.completed_at = GREATEST(h.created_at, COALESCE((SELECT MAX(sl.timestamp) FROM {$this->table_name_log} sl WHERE sl.history_id = h.id), 0)),
				 h.error_message = CASE WHEN h.error_message IS NULL OR h.error_message = '' THEN %s ELSE h.error_message END,
				 h.status = 'terminated'
			 WHERE {$stalled_sql}
			   AND {$kind_sql}{$where_exclude}",
			$args
		));

		return $this->finish_bulk_status_update($updated);
	}

	/**
	 * Normalise a bulk UPDATE result and invalidate History caches when rows changed.
	 *
	 * @param int|false $updated Result of $wpdb->query().
	 * @return int Rows affected.
	 */
	private function finish_bulk_status_update($updated) {
		if ($updated === false) {
			return false;
		}
		if ($updated < 1) {
			return 0;
		}

		$this->invalidate_cache_domain('history', array(), 'history_mutated');

		return (int) $updated;
	}

	/**
	 * Whether the history-log table has the indexed event columns (memoized).
	 *
	 * @return bool
	 */
	private function log_has_event_columns() {
		if ($this->log_has_event_columns === null) {
			$this->log_has_event_columns = AIPS_History_Sql::log_has_event_columns();
		}
		return $this->log_has_event_columns;
	}
}

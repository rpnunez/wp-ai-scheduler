<?php
if (!defined('ABSPATH')) {
	exit;
}

/**
 * Repository for History analytics, statistics, trends, and activity feed queries.
 */
class AIPS_History_Analytics_Repository {
	use AIPS_Cacheable_Repository;

	/** @var wpdb */
	private $wpdb;

	/** @var string */
	private $table_name;

	/** @var string */
	private $table_name_log;

	/** @var AIPS_History_Repository */
	private $history_repository;

	/**
	 * @param wpdb                    $wpdb               WordPress database instance.
	 * @param string                  $table_name         History table name.
	 * @param string                  $table_name_log     History log table name.
	 * @param AIPS_History_Repository $history_repository Parent history repository.
	 */
	public function __construct($wpdb, $table_name, $table_name_log, $history_repository) {
		$this->wpdb               = $wpdb;
		$this->table_name         = $table_name;
		$this->table_name_log     = $table_name_log;
		$this->history_repository = $history_repository;
	}

	/**
	 * Build a SQL condition matching stalled processing rows.
	 *
	 * Mirrors AIPS_History_Repository::stalled_condition(): last activity is the
	 * newest log timestamp (or created_at), compared against each in-progress
	 * creation method's threshold.
	 *
	 * @param string $alias Table alias.
	 * @return array{0:string,1:array} Tuple of [sql, args].
	 */
	private function stalled_condition($alias = 'h') {
		$prefix        = $alias ? "{$alias}." : '';
		$now           = AIPS_DateTime::now()->timestamp();
		$last_activity = "GREATEST({$prefix}created_at, COALESCE((SELECT MAX(sl.timestamp) FROM {$this->table_name_log} sl WHERE sl.history_id = {$prefix}id), 0))";

		$methods = $this->wpdb->get_col("SELECT DISTINCT COALESCE(creation_method, '') FROM {$this->table_name} WHERE status = 'processing'");

		$cases = '';
		$args  = array();
		foreach ((array) $methods as $method) {
			if ($method === '') {
				continue;
			}
			$cases .= ' WHEN %s THEN %d';
			$args[] = (string) $method;
			$args[] = $now - AIPS_History_Repository::stalled_threshold_seconds($method);
		}
		$args[] = $now - AIPS_History_Repository::stalled_threshold_seconds('');

		// A CASE without any WHEN is a SQL syntax error.
		$threshold = $cases === ''
			? '%d'
			: "CASE COALESCE({$prefix}creation_method, ''){$cases} ELSE %d END";

		return array("({$prefix}status = 'processing' AND {$last_activity} < {$threshold})", $args);
	}

    /**
     * Get daily success failure trend.
     *
     * @param mixed $days Parameter.
     * @return mixed
     */
    public function get_daily_success_failure_trend($days = 14) {
        $days = max(1, absint($days));
        $generation_cond = AIPS_History_Repository::generation_run_condition();

        return $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT DATE(FROM_UNIXTIME(created_at)) AS metric_date, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS success_count, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failure_count FROM {$this->table_name} WHERE {$generation_cond} AND created_at >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL %d DAY)) GROUP BY metric_date ORDER BY metric_date ASC",
            $days
        ), ARRAY_A);
    }

    /**
     * Get average duration by flow.
     *
     * @param mixed $days Parameter.
     * @return mixed
     */
    public function get_average_duration_by_flow($days = 14) {
        $days = max(1, absint($days));
        $generation_cond = AIPS_History_Repository::generation_run_condition();

        // completed_at / created_at are UNSIGNED BIGINT timestamps defaulting to 0.
        // Incomplete rows keep completed_at = 0, and `completed_at IS NOT NULL` never
        // filters them because the column is NOT NULL. A bare `completed_at - created_at`
        // then underflows the unsigned type (MySQL error 1690). Guard on
        // completed_at >= created_at so only genuinely finished rows are averaged.
        return $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT COALESCE(NULLIF(creation_method, ''), 'unknown') AS flow_type, AVG(completed_at - created_at) AS avg_duration_seconds, COUNT(*) AS sample_count FROM {$this->table_name} WHERE {$generation_cond} AND completed_at >= created_at AND created_at >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL %d DAY)) GROUP BY flow_type ORDER BY avg_duration_seconds DESC",
            $days
        ), ARRAY_A);
    }

    /**
     * Get retry counts by service.
     *
     * @param mixed $days Parameter.
     * @return mixed
     */
    public function get_retry_counts_by_service($days = 14) {
        $days = max(1, absint($days));

        return $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(details, '$.context')), ''), 'unknown') AS service_key, COUNT(*) AS retry_count FROM {$this->table_name_log} WHERE history_type_id = %d AND JSON_UNQUOTE(JSON_EXTRACT(details, '$.log_subtype')) = %s AND timestamp >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL %d DAY)) GROUP BY service_key ORDER BY retry_count DESC",
            AIPS_History_Type::LOG,
            'retry',
            $days
        ), ARRAY_A);
    }

    /**
     * Get top failure reasons.
     *
     * @param mixed $days Parameter.
     * @param mixed $limit Parameter.
     * @return mixed
     */
    public function get_top_failure_reasons($days = 14, $limit = 8) {
        $days = max(1, absint($days));
        $limit = max(1, absint($limit));
        $generation_cond = AIPS_History_Repository::generation_run_condition();

        return $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT COALESCE(NULLIF(TRIM(error_message), ''), 'Unknown failure') AS reason, COUNT(*) AS failure_count FROM {$this->table_name} WHERE {$generation_cond} AND status = 'failed' AND created_at >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL %d DAY)) GROUP BY reason ORDER BY failure_count DESC LIMIT %d",
            $days,
            $limit
        ), ARRAY_A);
    }

    /**
     * Fetch recent stress-test runs from history.
     *
     * @param int $limit Maximum rows to return.
     * @return array<int, array<string, mixed>>
     */
    public function get_stress_test_runs($limit = 20) {
        $limit = max(1, absint($limit));

        $records = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT h.id, h.uuid, h.status, h.created_at, hl.details
             FROM {$this->table_name} h
             LEFT JOIN {$this->table_name_log} hl ON h.id = hl.history_id AND hl.history_type_id = %d
             WHERE h.creation_method = %s
             ORDER BY h.created_at DESC
             LIMIT %d",
            AIPS_History_Type::SESSION_METADATA,
            'stress_test',
            $limit
        ));

        if (!is_array($records)) {
            return array();
        }

        $runs = array();
        foreach ($records as $row) {
            $details = !empty($row->details) ? json_decode($row->details, true) : array();
            $payload = isset($details['output']) && is_array($details['output'])
                ? $details['output']
                : (isset($details['context']) && is_array($details['context']) ? $details['context'] : $details);
            $totals  = isset($payload['totals']) ? $payload['totals'] : array();
            $env     = isset($payload['environment']) ? $payload['environment'] : array();

            $formatted_date = '';
            if (!empty($row->created_at)) {
                if (is_numeric($row->created_at)) {
                    $formatted_date = AIPS_DateTime::fromTimestamp((int) $row->created_at)->format('M j, Y H:i:s');
                } else {
                    $dt = AIPS_DateTime::fromMysqlOrNull((string) $row->created_at);
                    $formatted_date = $dt ? $dt->format('M j, Y H:i:s') : (string) $row->created_at;
                }
            }

            $runs[] = array(
                'id'                 => (int) $row->id,
                'uuid'               => $row->uuid,
                'status'             => ucfirst((string) $row->status),
                'raw_status'         => (string) $row->status,
                'created_at'         => $row->created_at,
                'formatted_date'     => $formatted_date,
                'provider'           => isset($env['provider']) ? $env['provider'] : 'Unknown',
                'model'              => isset($env['model']) ? $env['model'] : '',
                'total_cases'        => isset($totals['cases']) ? (int) $totals['cases'] : 0,
                'passed'             => isset($totals['passed']) ? (int) $totals['passed'] : 0,
                'failed'             => isset($totals['failed']) ? (int) $totals['failed'] : 0,
                'duration_ms'        => isset($totals['duration_ms']) ? (int) $totals['duration_ms'] : 0,
                'duration_formatted' => isset($totals['duration_ms']) ? AIPS_Stress_Test_Service::format_duration_ms($totals['duration_ms']) : '0 ms',
            );
        }

        return $runs;
    }

    /**
     * Fetch one stress-test run by ID.
     *
     * @param int $history_id History row ID.
     * @return array<string, mixed>|null
     */
    public function get_stress_test_run_by_id($history_id) {
        $row = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT h.id, h.uuid, h.status, h.created_at, hl.details
             FROM {$this->table_name} h
             LEFT JOIN {$this->table_name_log} hl ON h.id = hl.history_id AND hl.history_type_id = %d
             WHERE h.id = %d AND h.creation_method = %s",
            AIPS_History_Type::SESSION_METADATA,
            absint($history_id),
            'stress_test'
        ));

        if (!$row) {
            return null;
        }

        $details = !empty($row->details) ? json_decode($row->details, true) : array();
        $payload = isset($details['output']) && is_array($details['output'])
            ? $details['output']
            : (isset($details['context']) && is_array($details['context']) ? $details['context'] : $details);

        $formatted_date = '';
        if (!empty($row->created_at)) {
            if (is_numeric($row->created_at)) {
                $formatted_date = AIPS_DateTime::fromTimestamp((int) $row->created_at)->format('M j, Y H:i:s');
            } else {
                $dt = AIPS_DateTime::fromMysqlOrNull((string) $row->created_at);
                $formatted_date = $dt ? $dt->format('M j, Y H:i:s') : (string) $row->created_at;
            }
        }

        $totals = isset($payload['totals']) ? $payload['totals'] : array();
        if (isset($totals['duration_ms'])) {
            $totals['duration_formatted'] = AIPS_Stress_Test_Service::format_duration_ms($totals['duration_ms']);
        }

        $results = isset($payload['results']) ? $payload['results'] : array();
        foreach ($results as &$r) {
            if (isset($r['status'])) {
                $r['raw_status'] = (string) $r['status'];
                $r['status']     = ucfirst((string) $r['status']);
            }
            if (isset($r['duration_ms'])) {
                $r['duration_formatted'] = AIPS_Stress_Test_Service::format_duration_ms($r['duration_ms']);
            }
        }
        unset($r);

        return array(
            'id'             => (int) $row->id,
            'uuid'           => $row->uuid,
            'status'         => ucfirst((string) $row->status),
            'raw_status'     => (string) $row->status,
            'created_at'     => $row->created_at,
            'formatted_date' => $formatted_date,
            'environment'    => isset($payload['environment']) ? $payload['environment'] : array(),
            'totals'         => $totals,
            'results'        => $results,
        );
    }

    /**
     * Get estimated generation time.
     *
     * @param mixed $limit Parameter.
     * @return mixed
     */
    public function get_estimated_generation_time($limit = 20) {
        $default_seconds = 30;
        $limit           = absint($limit);

        // Retrieve the most recent recorded generation times.
        $times = $this->wpdb->get_col(
            $this->wpdb->prepare(
                "SELECT meta_value FROM {$this->wpdb->postmeta}
                 WHERE meta_key = %s
                 ORDER BY meta_id DESC
                 LIMIT %d",
                AIPS_Post_Manager::META_POST_GENERATION_TOTAL_TIME,
                $limit
            )
        );

        if (!empty($times)) {
            $numeric_times = array_filter(array_map('floatval', $times), function($v) {
                return $v > 0;
            });

            if (!empty($numeric_times)) {
                $avg              = array_sum($numeric_times) / count($numeric_times);
                $per_post_seconds = (int) ceil($avg);
            } else {
                $per_post_seconds = $default_seconds;
            }

            $sample_size = count($numeric_times);
        } else {
            $per_post_seconds = $default_seconds;
            $sample_size      = 0;
        }

        return array(
            'per_post_seconds' => $per_post_seconds,
            'sample_size'      => $sample_size,
        );
    }

    /**
     * Get stats.
     * @return mixed
     */
    public function get_stats() {
        $stats = $this->cache_read(
            'history.get_stats',
            array(),
            function() {
                // Generation runs only: event containers, indexing and other background
                // jobs would otherwise inflate the totals and the success rate.
                $run_condition = AIPS_History_Repository::generation_run_condition();
                $results = $this->wpdb->get_row(
                    "SELECT
                        COUNT(*) as total,
                        SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
                        SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed,
                        SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) as processing,
                        SUM(CASE WHEN status = 'partial' THEN 1 ELSE 0 END) as partial
                     FROM {$this->table_name}
                     WHERE {$run_condition}"
                );

                // Background jobs (indexing, bulk slices, source fetches...) are not generation
                // runs, so they are reported next to the run figures instead of inside them.
                $job_results = $this->wpdb->get_row(
                    "SELECT
                        COUNT(*) as total,
                        SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed,
                        SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) as processing
                     FROM {$this->table_name}
                     WHERE " . AIPS_History_Repository::background_job_condition()
                );

                $stats = array(
                    'total'      => isset($results->total)      ? (int) $results->total      : 0,
                    'completed'  => isset($results->completed)  ? (int) $results->completed  : 0,
                    'failed'     => isset($results->failed)     ? (int) $results->failed     : 0,
                    'processing' => isset($results->processing) ? (int) $results->processing : 0,
                    'partial'    => isset($results->partial)    ? (int) $results->partial    : 0,
                    'stalled'    => 0,
                    'jobs'       => array(
                        'total'      => isset($job_results->total)      ? (int) $job_results->total      : 0,
                        'failed'     => isset($job_results->failed)     ? (int) $job_results->failed     : 0,
                        'processing' => isset($job_results->processing) ? (int) $job_results->processing : 0,
                        'stalled'    => 0,
                    ),
                );

                // Only terminal outcomes count toward the rate; `processing`
                // rows are still in flight and would deflate it.
                $stats['resolved']     = AIPS_Outcome_Rate::resolved($stats['completed'], $stats['failed'], $stats['partial']);
                $stats['success_rate'] = AIPS_Outcome_Rate::success_rate($stats['completed'], $stats['failed'], $stats['partial']);

                $durations = $this->wpdb->get_col(
                    "SELECT completed_at - created_at
                     FROM {$this->table_name}
                     WHERE completed_at > 0
                       AND completed_at >= created_at
                       AND {$run_condition}
                     ORDER BY completed_at - created_at ASC"
                );
                $duration_count = count($durations);
                $stats['median_duration'] = null;
                if ($duration_count > 0) {
                    $middle = intdiv($duration_count, 2);
                    $stats['median_duration'] = $duration_count % 2
                        ? (int) $durations[$middle]
                        : (int) round(((int) $durations[$middle - 1] + (int) $durations[$middle]) / 2);
                }

                // Activity: runs started in the last 24h versus the 24h before that.
                $activity = $this->wpdb->get_row(
                    "SELECT
                        SUM(CASE WHEN created_at >= UNIX_TIMESTAMP() - 86400 THEN 1 ELSE 0 END) as last_24h,
                        SUM(CASE WHEN created_at < UNIX_TIMESTAMP() - 86400 AND created_at >= UNIX_TIMESTAMP() - 172800 THEN 1 ELSE 0 END) as prev_24h
                     FROM {$this->table_name}
                     WHERE created_at >= UNIX_TIMESTAMP() - 172800
                       AND {$run_condition}"
                );
                $stats['runs_24h']      = isset($activity->last_24h) ? (int) $activity->last_24h : 0;
                $stats['runs_prev_24h'] = isset($activity->prev_24h) ? (int) $activity->prev_24h : 0;

                // Most common failure reason across generation runs in the last 7 days.
                $top_failure = $this->wpdb->get_row(
                    "SELECT COALESCE(NULLIF(TRIM(error_message), ''), 'Unknown failure') AS reason, COUNT(*) AS failure_count
                     FROM {$this->table_name}
                     WHERE status = 'failed'
                       AND created_at >= UNIX_TIMESTAMP() - 604800
                       AND {$run_condition}
                     GROUP BY reason
                     ORDER BY failure_count DESC
                     LIMIT 1"
                );
                $stats['top_failure'] = $top_failure
                    ? array('reason' => (string) $top_failure->reason, 'count' => (int) $top_failure->failure_count)
                    : null;

                return $stats;
            }
        );

        // Whether an in-progress run is Stalled depends on the current time and no write
        // marks the moment it goes idle, so the split is computed live, outside the cache.
        if ($stats['processing'] > 0) {
            $stalled = $this->count_stalled_rows(AIPS_History_Repository::generation_run_condition('h'));

            $stats['stalled']     = min($stalled, $stats['processing']);
            $stats['processing'] -= $stats['stalled'];
        }

        if ($stats['jobs']['processing'] > 0) {
            $job_stalled = $this->count_stalled_rows(AIPS_History_Repository::background_job_condition('h'));

            $stats['jobs']['stalled']     = min($job_stalled, $stats['jobs']['processing']);
            $stats['jobs']['processing'] -= $stats['jobs']['stalled'];
        }

        return $stats;
    }

    /**
     * Count in-progress rows matching a condition that have gone idle past their threshold.
     *
     * @param string $row_condition SQL condition on the `h` alias.
     * @return int
     */
    private function count_stalled_rows($row_condition) {
        list($stalled_sql, $stalled_args) = $this->stalled_condition('h');

        return (int) $this->wpdb->get_var(
            $this->wpdb->prepare(
                "SELECT COUNT(*)
                 FROM {$this->table_name} h
                 WHERE {$stalled_sql}
                   AND {$row_condition}",
                $stalled_args
            )
        );
    }

    /**
     * Get per-day generation counts for the last N days.
     *
     * Returns an array keyed by ISO date string (Y-m-d) where each value is an
     * associative array with 'completed', 'failed', and 'total' counts.
     * Days with no records are omitted; callers should fill gaps as needed.
     *
     * Applies the same row filter as get_stats(): generation runs only, so event
     * containers, background jobs and empty-shell records are not counted.
     *
     * @param int $days Number of calendar days to look back (inclusive today). Default 14.
     * @return array<string, array{completed: int, failed: int, total: int}>
     */
    public function get_daily_generation_counts( $days = 14 ) {
        $days      = max( 1, absint( $days ) );
        $start_day = AIPS_DateTime::now()->advance( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' );
        $start     = AIPS_DateTime::fromDate( $start_day )->timestamp();

        $run_condition = AIPS_History_Repository::generation_run_condition();
        $results = $this->wpdb->get_results(
            $this->wpdb->prepare(
                "SELECT
                    DATE(FROM_UNIXTIME(created_at)) AS day,
                    SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed,
                    SUM(CASE WHEN status = 'failed'    THEN 1 ELSE 0 END) AS failed,
                    COUNT(*) AS total
                 FROM {$this->table_name}
                 WHERE created_at >= %d
                   AND {$run_condition}
                 GROUP BY DATE(FROM_UNIXTIME(created_at))
                 ORDER BY day ASC",
                $start
            )
        );

        $data = array();
        foreach ( $results as $row ) {
            $data[ $row->day ] = array(
                'completed' => (int) $row->completed,
                'failed'    => (int) $row->failed,
                'total'     => (int) $row->total,
            );
        }

        return $data;
    }

    /**
     * Get statistics for a specific template.
     *
     * @param int $template_id Template ID.
     * @return int Number of completed posts for this template.
     */
    public function get_template_stats($template_id) {
        $generation_cond = AIPS_History_Repository::generation_run_condition();

        return (int) $this->wpdb->get_var($this->wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table_name} WHERE template_id = %d AND status IN ('completed', 'partial') AND {$generation_cond}",
            $template_id
        ));
    }

    /**
     * Get statistics for all templates.
     *
     * @return array Associative array of template ID => count.
     */
    public function get_all_template_stats() {
        $generation_cond = AIPS_History_Repository::generation_run_condition();
        $results = $this->wpdb->get_results("
            SELECT template_id, COUNT(*) as count
            FROM {$this->table_name}
            WHERE status IN ('completed', 'partial')
              AND {$generation_cond}
            GROUP BY template_id
        ");

        $stats = array();
        foreach ($results as $row) {
            $stats[$row->template_id] = (int) $row->count;
        }

        return $stats;
    }

    /**
     * Get generated-post counts for schedule history containers.
     *
     * Counts activity/error logs that represent a generated post event.
     * The key is history_id (schedule_history_id on schedules table).
     *
     * @param array $history_ids History container IDs.
     * @return array Associative array of history_id => generated count.
     */
    public function get_schedule_generated_post_counts($history_ids) {
        $history_ids = array_map('absint', (array) $history_ids);
        $history_ids = array_filter($history_ids);

        if (empty($history_ids)) {
            return array();
        }

        $id_placeholders = implode(',', array_fill(0, count($history_ids), '%d'));

        // Events that represent a generated post for a schedule container.
        $event_types = AIPS_History_Event_Type::expand(array(
            AIPS_History_Event_Type::POST_PUBLISHED,
            AIPS_History_Event_Type::POST_DRAFT,
            AIPS_History_Event_Type::MANUAL_SCHEDULE_COMPLETED,
        ));
        $event_placeholders = implode(', ', array_fill(0, count($event_types), '%s'));

        $sql = "
            SELECT history_id, COUNT(*) AS count
            FROM {$this->table_name_log}
            WHERE history_id IN ({$id_placeholders})
                AND history_type_id IN (%d, %d)
                AND event_type IN ({$event_placeholders})
            GROUP BY history_id
        ";

        $args = $history_ids;
        $args[] = AIPS_History_Type::ACTIVITY;
        $args[] = AIPS_History_Type::ERROR;
        $args = array_merge($args, $event_types);

        $results = $this->wpdb->get_results($this->wpdb->prepare($sql, $args));

        $counts = array();
        foreach ($results as $row) {
            $counts[(int) $row->history_id] = (int) $row->count;
        }

        return $counts;
    }

    /**
     * Get the most recent post-producing log rows for a schedule history container.
     *
     * Uses the same event filter as get_schedule_generated_post_counts(), so the
     * rows returned here are the ones that make up a schedule's "posts generated"
     * count. Each row's details JSON carries the post ID(s) under context/output.
     *
     * @param int $history_id Schedule history container ID.
     * @param int $limit      Maximum rows to return.
     * @return array Raw log rows, newest first.
     */
    public function get_recent_schedule_post_logs($history_id, $limit = 10) {
        $history_id = absint($history_id);
        $limit      = absint($limit);

        if (!$history_id || $limit < 1) {
            return array();
        }

        $event_types = AIPS_History_Event_Type::expand(array(
            AIPS_History_Event_Type::POST_PUBLISHED,
            AIPS_History_Event_Type::POST_DRAFT,
            AIPS_History_Event_Type::MANUAL_SCHEDULE_COMPLETED,
        ));
        $event_placeholders = implode(', ', array_fill(0, count($event_types), '%s'));

        $sql = "
            SELECT *
            FROM {$this->table_name_log}
            WHERE history_id = %d
                AND history_type_id IN (%d, %d)
                AND event_type IN ({$event_placeholders})
            ORDER BY timestamp DESC, id DESC
            LIMIT %d
        ";

        $args   = array($history_id, AIPS_History_Type::ACTIVITY, AIPS_History_Type::ERROR);
        $args   = array_merge($args, $event_types);
        $args[] = $limit;

        return $this->wpdb->get_results($this->wpdb->prepare($sql, $args));
    }

    /**
     * Get author schedule logs filtered by event types.
     *
     * @param int   $author_id Author ID.
     * @param array $event_types Event types to include.
     * @param int   $limit Max rows to return.
     * @return array Raw log rows from aips_history_log.
     */
    public function get_author_schedule_logs_by_event_types($author_id, $event_types = array(), $limit = 100) {
        $author_id = absint($author_id);
        $limit = absint($limit);
        $event_types = array_filter(array_map('sanitize_key', (array) $event_types));

        if (!$author_id || $limit < 1 || empty($event_types)) {
            return array();
        }

        // Expand each requested event type to its canonical name plus every
        // registered legacy alias, then match the indexed event_type column so
        // both new canonical rows and historical rows surface.
        $match_types = AIPS_History_Event_Type::expand($event_types);
        $event_placeholders = implode(', ', array_fill(0, count($match_types), '%s'));

        $args = array(
            $author_id,
            AIPS_History_Type::ACTIVITY,
            AIPS_History_Type::ERROR,
        );
        $args = array_merge($args, $match_types);
        $args[] = $limit;

        $sql = "
            SELECT hl.*
            FROM {$this->table_name_log} hl
            INNER JOIN {$this->table_name} h ON hl.history_id = h.id
            WHERE h.author_id = %d
                AND hl.history_type_id IN (%d, %d)
                AND hl.event_type IN ({$event_placeholders})
            ORDER BY hl.timestamp DESC
            LIMIT %d
        ";

        return $this->wpdb->get_results($this->wpdb->prepare($sql, $args));
    }
    
    /**
     * Get activity feed (high-level events)
     *
     * Returns only ACTIVITY type entries for display in activity feed.
     *
     * @param int $limit Number of items to return
     * @param int $offset Offset for pagination
     * @param array $filters Optional filters (event_type, event_status, search)
     * @return array Activity entries
     */
    public function get_activity_feed($limit = 50, $offset = 0, $filters = array()) {
        $where_clauses = array("hl.history_type_id = %d");
        $where_args = array(AIPS_History_Type::ACTIVITY);

        // Event type filter — match the requested canonical name plus every
        // registered legacy alias, using the indexed event_type column.
        if (!empty($filters['event_type'])) {
            $type_names = AIPS_History_Event_Type::expand(array($filters['event_type']));
            $placeholders = implode(', ', array_fill(0, count($type_names), '%s'));
            $where_clauses[] = "hl.event_type IN ({$placeholders})";
            $where_args = array_merge($where_args, $type_names);
        }

        // Event status filter — match every stored synonym of the canonical
        // status, using the indexed event_status column.
        if (!empty($filters['event_status'])) {
            $status_values = AIPS_History_Event_Status::synonyms_for($filters['event_status']);
            if (empty($status_values)) {
                $status_values = array((string) $filters['event_status']);
            }
            $placeholders = implode(', ', array_fill(0, count($status_values), '%s'));
            $where_clauses[] = "hl.event_status IN ({$placeholders})";
            $where_args = array_merge($where_args, $status_values);
        }

        // Search filter
        if (!empty($filters['search'])) {
            $search_term = '%' . $this->wpdb->esc_like($filters['search']) . '%';
            $where_clauses[] = "hl.details LIKE %s";
            $where_args[] = $search_term;
        }

        $where_sql = implode(' AND ', $where_clauses);
        $where_args[] = $limit;
        $where_args[] = $offset;

        $sql = "SELECT hl.*, h.post_id, h.template_id
                FROM {$this->table_name_log} hl
                LEFT JOIN {$this->table_name} h ON hl.history_id = h.id
                WHERE $where_sql
                ORDER BY hl.timestamp DESC
                LIMIT %d OFFSET %d";

        if (empty($where_args)) {
            return $this->wpdb->get_results($sql);
        }

        return $this->wpdb->get_results($this->wpdb->prepare($sql, $where_args));
    }

	/**
	 * Repository cache group.
	 *
	 * @return string
	 */
	protected function repository_cache_group(): string {
		return 'aips_history';
	}

	/**
	 * Repository cache policies.
	 *
	 * @return array
	 */
	protected function repository_cache_policies(): array {
		return array(
			'history.get_stats' => array(
				'tier'        => 'medium',
				'tags'        => array( 'history' ),
				'description' => 'Cache history aggregate stats (total, completed, failed, etc.).',
			),
		);
	}
}

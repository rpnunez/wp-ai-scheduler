<?php
/**
 * AIPS Job Repository — database repository for wp_aips_jobs.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.0
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Job_Repository {

	/** @var wpdb */
	private $wpdb;

	/** @var string */
	private $table_name;

	public function __construct( $wpdb = null ) {
		global $wpdb;
		$this->wpdb       = $wpdb ?: $GLOBALS['wpdb'];
		$this->table_name = $this->wpdb->prefix . 'aips_jobs';
	}

	public function get_table_name(): string {
		return $this->table_name;
	}

	/**
	 * Find a job record by UUID.
	 *
	 * @param string $job_id
	 * @return AIPS_Job_Record|null
	 */
	public function find( string $job_id ): ?AIPS_Job_Record {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table_name} WHERE job_id = %s LIMIT 1",
				$job_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return new AIPS_Job_Record( $row );
	}

	/**
	 * Why the last query failed. find() and the lists return the same for a
	 * failed query as for no rows, so ask right after calling them.
	 *
	 * @return string '' when it did not fail.
	 */
	public function get_last_error(): string {
		return (string) $this->wpdb->last_error;
	}

	/**
	 * Insert a new job record.
	 *
	 * @param array $data Column values; `payload`, `result` and `origin` as arrays.
	 *                    `origin` is what started the job (see AIPS_Job_Origin).
	 * @return bool
	 */
	public function insert( array $data ): bool {
		$now = AIPS_DateTime::now()->timestamp();

		$record = array(
			'job_id'        => isset( $data['job_id'] ) ? (string) $data['job_id'] : wp_generate_uuid4(),
			'job_type'      => isset( $data['job_type'] ) ? (string) $data['job_type'] : '',
			'group_name'    => isset( $data['group_name'] ) ? (string) $data['group_name'] : 'aips-default',
			'status'        => isset( $data['status'] ) ? (string) $data['status'] : AIPS_Job_Record::STATUS_PENDING,
			'total'         => isset( $data['total'] ) ? (int) $data['total'] : 0,
			'processed'     => isset( $data['processed'] ) ? (int) $data['processed'] : 0,
			'failed'        => isset( $data['failed'] ) ? (int) $data['failed'] : 0,
			'cursor_id'     => isset( $data['cursor_id'] ) ? (int) $data['cursor_id'] : 0,
			'payload_json'  => isset( $data['payload_json'] ) ? (string) $data['payload_json'] : ( isset( $data['payload'] ) ? wp_json_encode( $data['payload'] ) : '{}' ),
			'result_json'   => isset( $data['result_json'] ) ? (string) $data['result_json'] : ( isset( $data['result'] ) ? wp_json_encode( $data['result'] ) : '{}' ),
			'origin_json'   => wp_json_encode( AIPS_Job_Origin::normalize( isset( $data['origin'] ) ? (array) $data['origin'] : array() ) ),
			'error_message' => isset( $data['error_message'] ) ? (string) $data['error_message'] : null,
			'attempts'      => isset( $data['attempts'] ) ? (int) $data['attempts'] : 0,
			'max_retries'   => isset( $data['max_retries'] ) ? (int) $data['max_retries'] : 3,
			'next_run_at'   => isset( $data['next_run_at'] ) ? (int) $data['next_run_at'] : 0,
			'last_tick_at'  => isset( $data['last_tick_at'] ) ? (int) $data['last_tick_at'] : 0,
			'started_at'    => isset( $data['started_at'] ) ? (int) $data['started_at'] : 0,
			'finished_at'   => isset( $data['finished_at'] ) ? (int) $data['finished_at'] : 0,
			'created_at'    => isset( $data['created_at'] ) ? (int) $data['created_at'] : $now,
			'updated_at'    => isset( $data['updated_at'] ) ? (int) $data['updated_at'] : $now,
		);

		if ( ! self::has_link_columns() ) {
			unset( $record['origin_json'] );
		}

		$result = $this->wpdb->insert( $this->table_name, $record );
		return false !== $result;
	}

	/**
	 * Whether the 3.12.2 upgrade has added aips_history.job_id, and origin_json
	 * and slice_until on aips_jobs.
	 *
	 * Jobs work without them, so an upgrade that is still waiting or keeps
	 * failing must not stop jobs or history from being saved.
	 *
	 * @return bool
	 */
	public static function has_link_columns(): bool {
		return version_compare( (string) get_option( 'aips_db_version', '0.0.0' ), '3.12.2', '>=' );
	}

	/**
	 * Update an existing job record.
	 *
	 * @param string $job_id
	 * @param array  $fields
	 * @return bool
	 */
	public function update( string $job_id, array $fields ): bool {
		if ( empty( $fields ) ) {
			return true;
		}

		$result = $this->write_fields( $job_id, $fields, array( 'job_id' => $job_id ) );

		return false !== $result;
	}

	/**
	 * Update a job only while it still has the expected status.
	 *
	 * The status in the WHERE clause is the guard. If another request changed the
	 * job after it was read (an admin Stop or Pause, say), no row matches and nothing
	 * is written. Use it for writes that must not overwrite a newer decision.
	 *
	 * @param string $job_id          Job ID.
	 * @param string $expected_status Status the row must still have.
	 * @param array  $fields          Columns to set.
	 * @return int|false Rows updated. 0 means the status guard matched no row;
	 *                   false means a database error.
	 */
	public function update_if_status( string $job_id, string $expected_status, array $fields ): int|false {
		if ( empty( $fields ) ) {
			return 0;
		}

		return $this->write_fields(
			$job_id,
			$fields,
			array(
				'job_id' => $job_id,
				'status' => $expected_status,
			)
		);
	}

	/**
	 * Normalize the fields and run the UPDATE with the given WHERE columns.
	 *
	 * @param string $job_id Job ID.
	 * @param array  $fields Columns to set.
	 * @param array  $where  Column => value pairs to match.
	 * @return int|false Rows matched, or false on a database error.
	 */
	private function write_fields( string $job_id, array $fields, array $where ) {
		if ( ! isset( $fields['updated_at'] ) ) {
			$fields['updated_at'] = AIPS_DateTime::now()->timestamp();
		}

		if ( isset( $fields['payload'] ) && ! isset( $fields['payload_json'] ) ) {
			$fields['payload_json'] = wp_json_encode( $fields['payload'] );
			unset( $fields['payload'] );
		}

		if ( isset( $fields['result'] ) && ! isset( $fields['result_json'] ) ) {
			$fields['result_json'] = wp_json_encode( $fields['result'] );
			unset( $fields['result'] );
		}

		return $this->wpdb->update( $this->table_name, $fields, $where );
	}

	/**
	 * Atomically increment progress counters.
	 *
	 * @param string $job_id
	 * @param int    $processed_inc
	 * @param int    $failed_inc
	 * @param int    $cursor_id
	 * @return bool
	 */
	public function increment_progress( string $job_id, int $processed_inc, int $failed_inc = 0, ?int $cursor_id = null ): bool {
		$now    = AIPS_DateTime::now()->timestamp();
		$sets   = array(
			'processed = processed + %d',
			'failed = failed + %d',
			'last_tick_at = %d',
			'updated_at = %d',
		);
		$params = array( $processed_inc, $failed_inc, $now, $now );

		if ( null !== $cursor_id ) {
			$sets[]   = 'cursor_id = %d';
			$params[] = $cursor_id;
		}

		$params[] = $job_id;
		$sql      = "UPDATE {$this->table_name} SET " . implode( ', ', $sets ) . ' WHERE job_id = %s';

		$result = $this->wpdb->query( $this->wpdb->prepare( $sql, $params ) );

		return false !== $result;
	}

	/**
	 * Claim a pending job, or a running job whose last tick is older than $stale_seconds.
	 *
	 * The UPDATE is the lock: a second runner sees status running with a fresh
	 * last_tick_at and updates zero rows.
	 *
	 * @param string $job_id
	 * @param int    $stale_seconds How long a running tick may stay silent before it can be reclaimed.
	 * @return bool True when this caller owns the tick.
	 */
	public function claim( string $job_id, int $stale_seconds ): bool {
		$now          = AIPS_DateTime::now()->timestamp();
		$stale_before = $now - max( 1, $stale_seconds );
		$sql          = "UPDATE {$this->table_name}
			SET status = %s,
				last_tick_at = %d,
				started_at = IF(started_at = 0, %d, started_at),
				updated_at = %d
			WHERE job_id = %s
				AND (
					status = %s
					OR (status = %s AND last_tick_at > 0 AND last_tick_at < %d)
				)";

		$result = $this->wpdb->query(
			$this->wpdb->prepare(
				$sql,
				AIPS_Job_Record::STATUS_RUNNING,
				$now,
				$now,
				$now,
				$job_id,
				AIPS_Job_Record::STATUS_PENDING,
				AIPS_Job_Record::STATUS_RUNNING,
				$stale_before
			)
		);

		return is_int( $result ) && $result > 0;
	}

	/**
	 * Mark a job as being worked on, unless another slice's marker is still valid.
	 *
	 * @param string $job_id Job ID.
	 * @param int    $until  When the marker expires.
	 * @param int    $now    Current timestamp.
	 * @return int|false 1 when taken, 0 when another slice holds it, false on a database error.
	 */
	public function take_slice_marker( string $job_id, int $until, int $now ): int|false {
		$result = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table_name} SET slice_until = %d WHERE job_id = %s AND slice_until <= %d",
				$until,
				$job_id,
				$now
			)
		);

		return false === $result ? false : (int) $result;
	}

	/**
	 * Change a slice's marker, only if it still has the value that slice wrote.
	 *
	 * A new expiry also counts as a sign of life, so a long slice is not taken
	 * for a stalled one. Clearing the marker does not.
	 *
	 * @param string $job_id Job ID.
	 * @param int    $from   Value the marker must still have.
	 * @param int    $to     New expiry, or 0 to clear the marker.
	 * @return int|false 1 when changed, 0 when another slice holds it, false on a database error.
	 */
	public function move_slice_marker( string $job_id, int $from, int $to ): int|false {
		$result = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table_name} SET slice_until = %d, last_tick_at = IF(%d > 0, %d, last_tick_at) WHERE job_id = %s AND slice_until = %d",
				$to,
				$to,
				AIPS_DateTime::now()->timestamp(),
				$job_id,
				$from
			)
		);

		return false === $result ? false : (int) $result;
	}

	/**
	 * Jobs that should have ticked before a cutoff but did not.
	 *
	 * @param int $cutoff UTC Unix timestamp.
	 * @return AIPS_Job_Record[]
	 */
	public function get_stalled_jobs( int $cutoff ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table_name}
				WHERE (status = %s AND next_run_at < %d)
					OR (status = %s AND GREATEST(last_tick_at, started_at, updated_at) < %d)
				ORDER BY created_at ASC
				LIMIT 100",
				AIPS_Job_Record::STATUS_PENDING,
				$cutoff,
				AIPS_Job_Record::STATUS_RUNNING,
				$cutoff
			),
			ARRAY_A
		);

		return array_map(
			static function ( $row ) {
				return new AIPS_Job_Record( $row );
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Delete a job record.
	 *
	 * @param string $job_id
	 * @return bool
	 */
	public function delete( string $job_id ): bool {
		$result = $this->wpdb->delete(
			$this->table_name,
			array( 'job_id' => $job_id )
		);

		return false !== $result;
	}

	/**
	 * Maximum length of a search term, in characters.
	 */
	const SEARCH_MAX_LENGTH = 100;

	/**
	 * Build the WHERE clause shared by query(), count() and get_status_counts().
	 *
	 * Supported filters:
	 * - `job_type`   string|string[] Exact job type slug(s).
	 * - `status`     string|string[] Exact status value(s).
	 * - `group_name` string          Exact group name.
	 * - `search`     string          Matches a job_id prefix or any part of error_message.
	 *
	 * Values are not validated against the registry or the status constants here;
	 * callers that take user input validate first. An empty string or an array
	 * with no non-empty values means "no filter" for that key.
	 *
	 * @param array $filters Filters.
	 * @return array{0:string,1:array} SQL fragment (without WHERE) and its prepare() params.
	 */
	private function build_where( array $filters ): array {
		$where  = array( '1=1' );
		$params = array();

		foreach ( array( 'job_type', 'status' ) as $column ) {
			$values = isset( $filters[ $column ] ) ? $this->normalize_filter_values( $filters[ $column ] ) : array();
			if ( empty( $values ) ) {
				continue;
			}

			if ( 1 === count( $values ) ) {
				$where[]  = "{$column} = %s";
				$params[] = $values[0];
			} else {
				$where[] = "{$column} IN (" . implode( ',', array_fill( 0, count( $values ), '%s' ) ) . ')';
				$params  = array_merge( $params, $values );
			}
		}

		if ( isset( $filters['group_name'] ) && is_scalar( $filters['group_name'] ) && '' !== (string) $filters['group_name'] ) {
			$where[]  = 'group_name = %s';
			$params[] = (string) $filters['group_name'];
		}

		$search = isset( $filters['search'] ) && is_scalar( $filters['search'] ) ? trim( (string) $filters['search'] ) : '';
		if ( '' !== $search ) {
			$search   = function_exists( 'mb_substr' ) ? mb_substr( $search, 0, self::SEARCH_MAX_LENGTH ) : substr( $search, 0, self::SEARCH_MAX_LENGTH );
			$escaped  = $this->wpdb->esc_like( $search );
			$where[]  = '(job_id LIKE %s OR error_message LIKE %s)';
			$params[] = $escaped . '%';
			$params[] = '%' . $escaped . '%';
		}

		return array( implode( ' AND ', $where ), $params );
	}

	/**
	 * Normalize a string-or-array filter value into a list of unique non-empty strings.
	 *
	 * @param mixed $value Raw filter value.
	 * @return string[]
	 */
	private function normalize_filter_values( $value ): array {
		$values = is_array( $value ) ? $value : array( $value );
		$clean  = array();

		foreach ( $values as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$item = (string) $item;
			if ( '' !== $item ) {
				$clean[ $item ] = $item;
			}
		}

		return array_values( $clean );
	}

	/**
	 * Query job records with filtering and pagination, newest first.
	 *
	 * @param array $filters See build_where() for the supported keys.
	 * @param int   $limit
	 * @param int   $offset
	 * @return AIPS_Job_Record[]
	 */
	public function query( array $filters = array(), int $limit = 50, int $offset = 0 ): array {
		list( $where_clause, $params ) = $this->build_where( $filters );

		$query    = "SELECT * FROM {$this->table_name} WHERE {$where_clause} ORDER BY created_at DESC LIMIT %d OFFSET %d";
		$params[] = max( 0, $limit );
		$params[] = max( 0, $offset );

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( $query, $params ),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$records = array();
		foreach ( $rows as $row ) {
			$records[] = new AIPS_Job_Record( $row );
		}

		return $records;
	}

	/**
	 * Jobs that still occupy a process slot, including paused ones.
	 *
	 * @param string|null $job_type Optional job type filter.
	 * @return AIPS_Job_Record[]
	 */
	public function get_open_jobs( ?string $job_type = null ): array {
		return $this->get_jobs_by_statuses( array( 'pending', 'running', 'paused' ), $job_type );
	}

	public function get_active_jobs( ?string $job_type = null ): array {
		return $this->get_jobs_by_statuses( array( 'pending', 'running' ), $job_type );
	}

	/**
	 * @param string[]    $statuses
	 * @param string|null $job_type
	 * @return AIPS_Job_Record[]
	 */
	private function get_jobs_by_statuses( array $statuses, ?string $job_type = null ): array {
		if ( empty( $statuses ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$sql          = "SELECT * FROM {$this->table_name} WHERE status IN ($placeholders)";
		$params       = $statuses;

		if ( null !== $job_type && '' !== $job_type ) {
			$sql     .= ' AND job_type = %s';
			$params[] = $job_type;
		}

		$sql .= ' ORDER BY created_at ASC';

		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $params ), ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$records = array();
		foreach ( $rows as $row ) {
			$records[] = new AIPS_Job_Record( $row );
		}

		return $records;
	}

	/**
	 * Count jobs matching filters.
	 *
	 * @param array $filters See build_where() for the supported keys.
	 * @return int
	 */
	public function count( array $filters = array() ): int {
		list( $where_clause, $params ) = $this->build_where( $filters );

		$query = "SELECT COUNT(*) FROM {$this->table_name} WHERE {$where_clause}";

		if ( ! empty( $params ) ) {
			$query = $this->wpdb->prepare( $query, $params );
		}

		return (int) $this->wpdb->get_var( $query );
	}

	/**
	 * Delete finished jobs (completed, failed, cancelled) older than a cutoff timestamp.
	 *
	 * @param int $cutoff_timestamp
	 * @return int Number of rows deleted.
	 */
	public function prune_finished( int $cutoff_timestamp ): int {
		$sql = "DELETE FROM {$this->table_name}
			WHERE status IN ('completed', 'failed', 'cancelled')
			AND updated_at < %d";

		$deleted = $this->wpdb->query(
			$this->wpdb->prepare( $sql, $cutoff_timestamp )
		);

		return false !== $deleted ? (int) $deleted : 0;
	}

	/**
	 * Return count of jobs grouped by status for given statuses.
	 *
	 * Any `status` key in $filters is ignored so the counts can power status
	 * filter pills that respect the other active filters (type, group, search).
	 *
	 * @param string[] $statuses Statuses to count; each is returned, zero when absent.
	 * @param array    $filters  Optional filters, see build_where().
	 * @return array<string,int>
	 */
	public function get_status_counts( array $statuses = array( 'pending', 'running', 'failed' ), array $filters = array() ): array {
		$statuses = $this->normalize_filter_values( $statuses );
		$counts   = array_fill_keys( $statuses, 0 );
		if ( empty( $statuses ) ) {
			return $counts;
		}

		unset( $filters['status'] );
		list( $where_clause, $params ) = $this->build_where( $filters );

		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$sql          = "SELECT status, COUNT(*) as cnt FROM {$this->table_name} WHERE {$where_clause} AND status IN ($placeholders) GROUP BY status";
		$rows         = $this->wpdb->get_results( $this->wpdb->prepare( $sql, array_merge( $params, $statuses ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$counts[ $row['status'] ] = (int) $row['cnt'];
			}
		}

		return $counts;
	}

	/**
	 * Aggregate job count and items processed, optionally scoped to job types.
	 *
	 * Replaces the raw aggregate queries that previously lived in
	 * AIPS_System_Totals_Repository, keeping all wp_aips_jobs SQL in this
	 * repository.
	 *
	 * @param string[] $job_types Job types to include. Empty = every job type.
	 * @return array{total:int, processed:int}
	 */
	public function get_totals( array $job_types = array() ): array {
		$job_types = array_values( array_filter( array_map( 'strval', $job_types ), 'strlen' ) );

		$where  = '';
		$params = array();

		if ( ! empty( $job_types ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $job_types ), '%s' ) );
			$where        = " WHERE job_type IN ($placeholders)";
			$params       = $job_types;
		}

		$sql = "SELECT COUNT(*) AS total, COALESCE(SUM(processed), 0) AS processed FROM {$this->table_name}{$where}";

		if ( ! empty( $params ) ) {
			$sql = $this->wpdb->prepare( $sql, $params ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$row = $this->wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'total'     => isset( $row['total'] ) ? (int) $row['total'] : 0,
			'processed' => isset( $row['processed'] ) ? (int) $row['processed'] : 0,
		);
	}
}

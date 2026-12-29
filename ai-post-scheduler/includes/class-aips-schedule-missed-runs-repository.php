<?php
/**
 * Schedule Missed Runs Repository
 *
 * Manages durable, idempotent ledger entries for missed or failed schedule
 * slots in the `aips_schedule_missed_runs` table.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.5
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Schedule_Missed_Runs_Repository
 */
class AIPS_Schedule_Missed_Runs_Repository {

	/** Seconds after which a running row's worker is considered dead. */
	const LEASE_SECONDS = 900;

	/** @var wpdb */
	private $wpdb;

	/** @var string */
	private $table_name;

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb       = $wpdb;
		$this->table_name = $wpdb->prefix . 'aips_schedule_missed_runs';
	}

	/**
	 * Record a missed or failed schedule slot idempotently.
	 *
	 * Uses INSERT IGNORE against the unique (schedule_id, slot_time) key so
	 * repeated failures or sweeps never create duplicate ledger rows.
	 *
	 * @param int    $schedule_id        Schedule ID.
	 * @param int    $slot_time          UTC Unix timestamp of the missed slot.
	 * @param string $reason             Reason code (failed_run|failed_batch_slice|cron_gap|safety_sweep).
	 * @param int    $remaining_quantity Remaining posts to generate for this slot.
	 * @param array  $post_ids           Already-created post IDs for partial batch slices.
	 * @return int|false Row ID on insert or existing row ID, false on invalid input.
	 */
	public function record_missed_slot(
		int $schedule_id,
		int $slot_time,
		string $reason = 'failed_run',
		int $remaining_quantity = 1,
		array $post_ids = array()
	) {
		if ( $schedule_id <= 0 || $slot_time <= 0 ) {
			return false;
		}

		$now                = AIPS_DateTime::now()->timestamp();
		$remaining_quantity = max( 1, $remaining_quantity );
		$encoded_posts      = ! empty( $post_ids ) ? wp_json_encode( array_values( array_map( 'absint', $post_ids ) ) ) : '';

		$this->wpdb->query( $this->wpdb->prepare(
			"INSERT IGNORE INTO {$this->table_name}
			(schedule_id, slot_time, reason, remaining_quantity, status, attempts, next_attempt_at, claimed_at, post_ids, created_at)
			VALUES (%d, %d, %s, %d, 'pending', 0, 0, 0, NULLIF(%s, ''), %d)",
			$schedule_id,
			$slot_time,
			sanitize_key( $reason ),
			$remaining_quantity,
			$encoded_posts,
			$now
		) );

		if ( $this->wpdb->insert_id > 0 ) {
			return (int) $this->wpdb->insert_id;
		}

		$existing = $this->get_by_schedule_and_slot( $schedule_id, $slot_time );
		return $existing ? (int) $existing->id : false;
	}

	/**
	 * Record a slot that was handled but deliberately produced no posts.
	 *
	 * Written as `skipped` in one statement so no catch-up worker can claim it.
	 * A pending row for the same slot is closed; any other status is kept.
	 *
	 * @param int $schedule_id Schedule ID.
	 * @param int $slot_time   UTC Unix timestamp of the slot.
	 * @return bool
	 */
	public function record_skipped_slot( int $schedule_id, int $slot_time ): bool {
		if ( $schedule_id <= 0 || $slot_time <= 0 ) {
			return false;
		}

		return false !== $this->wpdb->query( $this->wpdb->prepare(
			"INSERT INTO {$this->table_name}
			(schedule_id, slot_time, reason, remaining_quantity, status, attempts, next_attempt_at, claimed_at, created_at)
			VALUES (%d, %d, 'duplicate_subject', 0, 'skipped', 0, 0, 0, %d)
			ON DUPLICATE KEY UPDATE status = IF(status = 'pending', 'skipped', status)",
			$schedule_id,
			$slot_time,
			AIPS_DateTime::now()->timestamp()
		) );
	}

	/**
	 * Fetch a ledger row by ID.
	 *
	 * @param int $id Ledger row ID.
	 * @return object|null
	 */
	public function get_by_id( int $id ) {
		return $this->wpdb->get_row( $this->wpdb->prepare(
			"SELECT * FROM {$this->table_name} WHERE id = %d",
			$id
		) );
	}

	/**
	 * Fetch a ledger row by (schedule_id, slot_time).
	 *
	 * @param int $schedule_id Schedule ID.
	 * @param int $slot_time   Slot timestamp.
	 * @return object|null
	 */
	public function get_by_schedule_and_slot( int $schedule_id, int $slot_time ) {
		return $this->wpdb->get_row( $this->wpdb->prepare(
			"SELECT * FROM {$this->table_name} WHERE schedule_id = %d AND slot_time = %d",
			$schedule_id,
			$slot_time
		) );
	}

	/**
	 * Check whether a ledger row already exists for (schedule_id, slot_time).
	 *
	 * @param int $schedule_id Schedule ID.
	 * @param int $slot_time   Slot timestamp.
	 * @return bool
	 */
	public function has_slot( int $schedule_id, int $slot_time ): bool {
		return null !== $this->get_by_schedule_and_slot( $schedule_id, $slot_time );
	}

	/**
	 * SQL condition for rows a worker can claim: pending, or left running by a worker that died.
	 *
	 * @param int $lease_seconds Lease duration in seconds.
	 * @return string
	 */
	private function claimable_sql( int $lease_seconds = self::LEASE_SECONDS ): string {
		return $this->wpdb->prepare(
			"(status = 'pending' OR (status = 'running' AND claimed_at < %d))",
			AIPS_DateTime::now()->timestamp() - max( 60, $lease_seconds )
		);
	}

	/**
	 * Get due pending ledger rows ready for catch-up execution.
	 *
	 * @param int      $limit Maximum rows to return.
	 * @param int|null $now   Optional UTC Unix timestamp.
	 * @return array
	 */
	public function get_pending( int $limit = 20, ?int $now = null ): array {
		$now   = $now ?? AIPS_DateTime::now()->timestamp();
		$limit = max( 1, $limit );

		return $this->wpdb->get_results( $this->wpdb->prepare(
			"SELECT * FROM {$this->table_name}
			WHERE {$this->claimable_sql()}
			AND next_attempt_at <= %d
			ORDER BY slot_time ASC, id ASC
			LIMIT %d",
			$now,
			$limit
		) );
	}

	/**
	 * Get pending ledger rows for a specific schedule.
	 *
	 * @param int $schedule_id Schedule ID.
	 * @return array
	 */
	public function get_pending_for_schedule( int $schedule_id ): array {
		return $this->wpdb->get_results( $this->wpdb->prepare(
			"SELECT * FROM {$this->table_name}
			WHERE schedule_id = %d AND {$this->claimable_sql()}
			ORDER BY slot_time ASC, id ASC",
			$schedule_id
		) );
	}

	/**
	 * Count pending missed-run rows and remaining posts grouped by schedule_id.
	 *
	 * @return array<int, array{slots: int, posts: int}>
	 */
	public function count_pending_by_schedule(): array {
		$rows = $this->wpdb->get_results(
			"SELECT schedule_id, COUNT(*) AS slots, COALESCE(SUM(remaining_quantity), 0) AS posts
			FROM {$this->table_name}
			WHERE {$this->claimable_sql()}
			GROUP BY schedule_id"
		);

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->schedule_id ] = array(
				'slots' => (int) $row->slots,
				'posts' => (int) $row->posts,
			);
		}
		return $counts;
	}

	/**
	 * Atomically claim a pending (or expired-lease running) ledger row.
	 *
	 * @param int $id            Ledger row ID.
	 * @param int $lease_seconds Lease duration in seconds.
	 * @return bool True if claimed by this worker.
	 */
	public function claim_slot( int $id, int $lease_seconds = self::LEASE_SECONDS ): bool {
		$now = AIPS_DateTime::now()->timestamp();

		$affected = $this->wpdb->query( $this->wpdb->prepare(
			"UPDATE {$this->table_name}
			SET status = 'running', claimed_at = %d
			WHERE id = %d
			AND {$this->claimable_sql( $lease_seconds )}",
			$now,
			$id
		) );

		return (int) $affected > 0;
	}

	/**
	 * Mark a ledger row as done.
	 *
	 * @param int   $id       Ledger row ID.
	 * @param array $post_ids Post IDs created.
	 * @return bool
	 */
	public function mark_done( int $id, array $post_ids = array() ): bool {
		$data   = array(
			'status'             => 'done',
			'remaining_quantity' => 0,
			'claimed_at'         => 0,
		);
		$format = array( '%s', '%d', '%d' );

		if ( ! empty( $post_ids ) ) {
			$data['post_ids'] = wp_json_encode( array_values( array_unique( array_map( 'absint', $post_ids ) ) ) );
			$format[]         = '%s';
		}

		return false !== $this->wpdb->update( $this->table_name, $data, array( 'id' => $id ), $format, array( '%d' ) );
	}

	/**
	 * Count a post that was created outside catch-up toward a ledger row.
	 *
	 * The row is closed once no posts remain. Otherwise it goes back to the
	 * status it had, so catch-up makes only the posts still missing.
	 *
	 * @param object $row     Ledger row as it was before the post was created.
	 * @param int    $post_id Created post ID.
	 * @return bool True when the row was closed.
	 */
	public function add_post( object $row, int $post_id ): bool {
		$id         = (int) $row->id;
		$post_ids   = ! empty( $row->post_ids ) ? json_decode( (string) $row->post_ids, true ) : array();
		$post_ids   = is_array( $post_ids ) ? $post_ids : array();
		$post_ids[] = $post_id;
		$remaining  = max( 0, (int) $row->remaining_quantity - 1 );

		if ( 0 === $remaining ) {
			return $this->mark_done( $id, $post_ids );
		}

		$this->defer_slot( $id, (int) $row->next_attempt_at, false, $remaining, $post_ids );
		if ( ! in_array( $row->status, array( 'pending', 'running' ), true ) ) {
			$this->update_status( $id, (string) $row->status );
		}
		return false;
	}

	/**
	 * Update status of a ledger row (skipped, expired, failed).
	 *
	 * @param int    $id     Ledger row ID.
	 * @param string $status Target status.
	 * @return bool
	 */
	public function update_status( int $id, string $status ): bool {
		return false !== $this->wpdb->update(
			$this->table_name,
			array(
				'status'     => sanitize_key( $status ),
				'claimed_at' => 0,
			),
			array( 'id' => $id ),
			array( '%s', '%d' ),
			array( '%d' )
		);
	}

	/**
	 * Defer a ledger row back to pending with optional attempt increment and progress update.
	 *
	 * @param int        $id                 Ledger row ID.
	 * @param int        $next_attempt_at    UTC Unix timestamp for next attempt.
	 * @param bool       $increment_attempts Whether to increment attempts.
	 * @param int|null   $remaining_quantity Updated remaining quantity, if changed.
	 * @param array|null $post_ids           Updated post IDs, if changed.
	 * @return bool
	 */
	public function defer_slot(
		int $id,
		int $next_attempt_at,
		bool $increment_attempts = false,
		?int $remaining_quantity = null,
		?array $post_ids = null
	): bool {
		$sets   = array(
			"status = 'pending'",
			'claimed_at = 0',
			$this->wpdb->prepare( 'next_attempt_at = %d', $next_attempt_at ),
		);

		if ( $increment_attempts ) {
			$sets[] = 'attempts = attempts + 1';
		}
		if ( null !== $remaining_quantity ) {
			$sets[] = $this->wpdb->prepare( 'remaining_quantity = %d', max( 0, $remaining_quantity ) );
		}
		if ( null !== $post_ids ) {
			$encoded_posts = ! empty( $post_ids )
				? wp_json_encode( array_values( array_unique( array_map( 'absint', $post_ids ) ) ) )
				: '';
			$sets[]        = $this->wpdb->prepare( "post_ids = NULLIF(%s, '')", $encoded_posts );
		}

		$sql = "UPDATE {$this->table_name} SET " . implode( ', ', $sets ) . $this->wpdb->prepare( ' WHERE id = %d', $id );
		return false !== $this->wpdb->query( $sql );
	}
}

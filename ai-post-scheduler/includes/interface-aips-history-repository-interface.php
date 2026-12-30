<?php
/**
 * History Repository Interface
 *
 * Defines the contract for history persistence and retrieval.
 *
 * @package AI_Post_Scheduler
 * @since 2.3.1
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

interface AIPS_History_Repository_Interface {

	/**
	 * Fetch paginated history rows.
	 *
	 * @param array $args Query arguments.
	 * @return array
	 */
	public function get_history($args = array());

	/**
	 * Hydrate specific list rows in the order of the supplied IDs.
	 *
	 * @param int[] $ids            History row IDs.
	 * @param bool  $resolve_status Whether to resolve effective processing/stalled status.
	 * @return array
	 */
	public function get_list_rows(array $ids, bool $resolve_status = true): array;

	/**
	 * Get paginated posts whose latest completed generation is incomplete.
	 *
	 * @param array $args Query arguments.
	 * @return array
	 */
	public function get_partial_generations($args = array());

	/**
	 * Fetch one history record by ID.
	 *
	 * @param int $id History row ID.
	 * @return object|null
	 */
	public function get_by_id($id);

	/**
	 * Fetch the latest history record linked to a post.
	 *
	 * @param int $post_id Post ID.
	 * @return object|null
	 */
	public function get_by_post_id($post_id);

	/**
	 * Count completed history rows for a schedule.
	 *
	 * @param int|object $schedule Schedule ID or object.
	 * @return int
	 */
	public function count_completed_for_schedule($schedule);

	/**
	 * Invalidate the cached completed-count for a schedule.
	 *
	 * @param int $schedule_id Schedule ID.
	 * @return void
	 */
	public function invalidate_schedule_completed_count_cache($schedule_id);

	/**
	 * Insert a history log entry row.
	 *
	 * @param int          $history_id History record ID.
	 * @param array|string $details Event details (include 'log_subtype' key for semantic label).
	 * @param int|null     $history_type_id Optional history type ID.
	 * @return int|false
	 */
	public function add_log_entry($history_id, $details, $history_type_id = null);

	/**
	 * Create a history row.
	 *
	 * @param array $data Insert payload.
	 * @return int|false
	 */
	public function create($data);

	/**
	 * Update a history row.
	 *
	 * @param int   $id History row ID.
	 * @param array $data Update payload.
	 * @return bool
	 */
	public function update($id, $data);

	/**
	 * Fetch logs for a history record.
	 *
	 * @param int   $history_id History ID.
	 * @param array $type_filter Optional type filter.
	 * @param int   $limit Optional limit.
	 * @return array
	 */
	public function get_logs_by_history_id($history_id, $type_filter = array(), $limit = 0);

	/**
	 * Return component revisions for AI edit history.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $component_type Component key.
	 * @param int    $limit Number of revisions.
	 * @return array
	 */
	public function get_component_revisions($post_id, $component_type, $limit = 20);

	/**
	 * Check whether a post has a completed history record.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function post_has_history_and_completed($post_id);

	/**
	 * Retrieve the persisted conversation transcript for a given post.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null Array of turns or null if not found.
	 */
	public function get_conversation_transcript_for_post($post_id);

	/**
	 * Delete history records and associated logs for a given post ID.
	 *
	 * Child logs are removed first. A failed child delete leaves the parent
	 * containers in place.
	 *
	 * @param int $post_id Post ID.
	 * @return int|false Number of history container records deleted, or false on failure.
	 */
	public function delete_by_post_id($post_id);

	/**
	 * Get distinct non-zero post IDs recorded in history.
	 *
	 * @return int[]
	 */
	public function get_distinct_generated_post_ids();
}

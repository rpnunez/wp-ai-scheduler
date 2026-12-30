<?php
/**
 * Offer Posts Repository
 *
 * Reads the posts that can contain affiliate offer URLs and records which posts changed.
 *
 * @package AI_Post_Scheduler
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Offer_Posts_Repository {

	/**
	 * Non-autoloaded option: "<log ID>:" followed by "<post ID>," for every post change.
	 *
	 * Not accessed through AIPS_Config: appending must be one atomic statement, or
	 * simultaneous saves would overwrite each other, and reads must not be cached.
	 */
	const CHANGE_LOG_OPTION = 'aips_offer_match_changes';

	/** Replaces a log that got too long. Nothing is added to it, and the next reader scans every post. */
	const FULL_LOG = 'full:';

	/** Longest change log to keep. */
	const MAX_CHANGE_LOG_BYTES = 20000;

	/** Post statuses that can be listed. */
	const STATUSES = array('publish', 'draft', 'future');

	/** IDs per query: small enough for MySQL to look them up by primary key. */
	const ID_CHUNK = 300;

	/**
	 * @var wpdb
	 */
	private $wpdb;

	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;
	}

	/**
	 * Start a new, empty change log. Indexes that follow another log become unusable.
	 *
	 * @return string The log, for comparison with get_change_log().
	 */
	public function start_change_log(): string {
		$log = uniqid('', true) . ':';
		$this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT INTO {$this->wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::CHANGE_LOG_OPTION,
				$log
			)
		);

		return $log;
	}

	/**
	 * The current change log. Read from the database, because it is written without the options cache.
	 *
	 * @return string Empty when no log was started.
	 */
	public function get_change_log(): string {
		return (string) $this->wpdb->get_var(
			$this->wpdb->prepare("SELECT option_value FROM {$this->wpdb->options} WHERE option_name = %s", self::CHANGE_LOG_OPTION) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Add a post to the change log, in one statement so that simultaneous saves are all kept.
	 * Does nothing until a log is started, so sites that never open the list store nothing.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function record_change(int $post_id): void {
		$this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->wpdb->options} SET option_value = IF(LENGTH(option_value) > %d, %s, CONCAT(option_value, %s)) WHERE option_name = %s AND option_value <> %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::MAX_CHANGE_LOG_BYTES,
				self::FULL_LOG,
				$post_id . ',',
				self::CHANGE_LOG_OPTION,
				self::FULL_LOG
			)
		);
	}

	/**
	 * Remove the change log: the next reader scans every post, and nothing is recorded until then.
	 *
	 * @return void
	 */
	public function delete_change_log(): void {
		$this->wpdb->delete($this->wpdb->options, array('option_name' => self::CHANGE_LOG_OPTION), array('%s'));
	}

	/**
	 * One batch of all listable posts, in ID order.
	 *
	 * @param int $after_id Return posts with a higher ID.
	 * @param int $limit    Batch size.
	 * @return object[] Rows with ID and post_content.
	 */
	public function get_scan_batch(int $after_id, int $limit): array {
		$statuses = "'" . implode("', '", self::STATUSES) . "'";
		$rows     = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT p.ID, p.post_content FROM {$this->wpdb->posts} p WHERE p.post_type = 'post' AND p.post_status IN ({$statuses}) AND p.ID > %d ORDER BY p.ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$after_id,
				$limit
			)
		);

		return is_array($rows) ? $rows : array();
	}

	/**
	 * The listable posts among the given IDs.
	 *
	 * @param int[] $ids At most ID_CHUNK post IDs.
	 * @return object[] Rows with ID and post_content.
	 */
	public function get_posts_by_ids(array $ids): array {
		$id_list = implode(',', array_map('intval', $ids));
		if ('' === $id_list) {
			return array();
		}

		$statuses = "'" . implode("', '", self::STATUSES) . "'";
		$rows     = $this->wpdb->get_results(
			"SELECT p.ID, p.post_content FROM {$this->wpdb->posts} p WHERE p.ID IN ({$id_list}) AND p.post_type = 'post' AND p.post_status IN ({$statuses})" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return is_array($rows) ? $rows : array();
	}

	/**
	 * Keep the IDs that pass the current list filters, in display order.
	 *
	 * @param int[]    $ids      Candidate post IDs.
	 * @param string[] $statuses Allowed post statuses.
	 * @param string   $search   Text to find in the title or content, or ''.
	 * @param string   $orderby  post_title|post_date.
	 * @param string   $order    ASC|DESC.
	 * @return int[]
	 */
	public function filter_ids(array $ids, array $statuses, string $search, string $orderby, string $order): array {
		$ids = array_filter(array_map('intval', $ids));
		if (empty($ids) || empty($statuses)) {
			return array();
		}

		// Status and date come from an index (type_status_date), without reading the posts.
		$order   = 'ASC' === $order ? 'ASC' : 'DESC';
		$id_list = implode(',', $ids);
		$marks   = implode(',', array_fill(0, count($statuses), '%s'));
		$ids     = array_map('intval', $this->wpdb->get_col(
			$this->wpdb->prepare(
				"SELECT p.ID FROM {$this->wpdb->posts} p WHERE p.ID IN ({$id_list}) AND p.post_type = 'post' AND p.post_status IN ({$marks}) ORDER BY p.post_date {$order}, p.ID {$order}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...array_values($statuses)
			)
		));

		$by_title = 'post_title' === $orderby;
		if (!$by_title && '' === $search) {
			return $ids;
		}

		$titles = $this->get_titles($ids, $search);
		if (!$by_title) {
			return array_values(array_filter($ids, static function ($id) use ($titles) {
				return isset($titles[$id]);
			}));
		}

		$ids = array_keys($titles);
		usort($ids, static function ($a, $b) use ($titles, $order) {
			$compared = strcasecmp($titles[$a], $titles[$b]) ?: $a <=> $b;
			return 'ASC' === $order ? $compared : -$compared;
		});

		return $ids;
	}

	/**
	 * Titles of the posts that contain the search text.
	 *
	 * In one query over thousands of IDs, MySQL reads every post on the site instead.
	 *
	 * @param int[]  $ids    Post IDs.
	 * @param string $search Text to find in the title or content, or '' for all.
	 * @return array<int, string> Titles keyed by post ID.
	 */
	private function get_titles(array $ids, string $search): array {
		sort($ids);
		$titles = array();

		foreach (array_chunk($ids, self::ID_CHUNK) as $chunk) {
			$sql = "SELECT p.ID, p.post_title FROM {$this->wpdb->posts} p WHERE p.ID IN (" . implode(',', $chunk) . ')';
			if ('' !== $search) {
				$like = '%' . $this->wpdb->esc_like($search) . '%';
				$sql .= $this->wpdb->prepare(' AND (p.post_title LIKE %s OR p.post_content LIKE %s)', $like, $like);
			}
			foreach ((array) $this->wpdb->get_results($sql) as $row) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$titles[(int) $row->ID] = (string) $row->post_title;
			}
		}

		return $titles;
	}
}

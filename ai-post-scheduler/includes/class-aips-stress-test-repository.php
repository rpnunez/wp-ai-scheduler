<?php
/**
 * Stress Test Repository
 *
 * Counts the posts and attachments that stress test runs leave behind.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.1
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Stress_Test_Repository
 */
class AIPS_Stress_Test_Repository {

	/**
	 * @var wpdb
	 */
	private $wpdb;

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;
	}

	/**
	 * Count live posts of any type (except attachments) that carry a meta key.
	 *
	 * @param string $meta_key Marker meta key.
	 * @return int
	 */
	public function count_posts_with_meta(string $meta_key): int {
		return (int) $this->wpdb->get_var($this->wpdb->prepare(
			"SELECT COUNT(DISTINCT p.ID)
			FROM {$this->wpdb->posts} p
			INNER JOIN {$this->wpdb->postmeta} pm ON pm.post_id = p.ID
			WHERE pm.meta_key = %s
			AND p.post_type NOT IN ('revision', 'attachment')
			AND p.post_status NOT IN ('trash', 'auto-draft')",
			$meta_key
		));
	}

	/**
	 * Count attachments outside the trash that carry a meta key.
	 *
	 * @param string $meta_key Marker meta key.
	 * @return int
	 */
	public function count_attachments_with_meta(string $meta_key): int {
		return (int) $this->wpdb->get_var($this->wpdb->prepare(
			"SELECT COUNT(DISTINCT p.ID)
			FROM {$this->wpdb->posts} p
			INNER JOIN {$this->wpdb->postmeta} pm ON pm.post_id = p.ID
			WHERE p.post_type = 'attachment'
			AND p.post_status != 'trash'
			AND pm.meta_key = %s",
			$meta_key
		));
	}
}

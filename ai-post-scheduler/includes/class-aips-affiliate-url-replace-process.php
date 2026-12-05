<?php
/**
 * Affiliate URL Replace Background Process
 *
 * Mass-replaces old or expired affiliate URLs in existing published posts
 * with updated destination URLs in background slices.
 *
 * @package AI_Post_Scheduler
 * @since 3.7.20
 */

if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Affiliate_Url_Replace_Process {

	const KEY = 'affiliate_url_replace';

	/**
	 * @var AIPS_Affiliate_Links_Repository
	 */
	private $repo;

	/**
	 * @var wpdb
	 */
	private $wpdb;

	public function __construct(
		?AIPS_Affiliate_Links_Repository $repo = null
	) {
		global $wpdb;
		$this->repo = $repo ?: new AIPS_Affiliate_Links_Repository();
		$this->wpdb = $wpdb;
	}

	public function get_key(): string {
		return self::KEY;
	}

	public function get_label(): string {
		return __('Affiliate URL Replacement', 'ai-post-scheduler');
	}

	public function get_description(): string {
		return __('Mass-updates posts containing expired or modified affiliate URLs to the new destination URL.', 'ai-post-scheduler');
	}

	public function uses_ai(): bool {
		return false;
	}

	public function count_remaining(string $old_url = ''): int {
		$old_url = esc_url_raw($old_url);

		if (empty($old_url)) {
			return 0;
		}

		return $this->repo->count_posts_with_url($old_url);
	}

	public function handle_job_slice(AIPS_Job_Context $context): AIPS_Job_Slice_Result {
		$payload = $context->get_record()->get_payload();
		$old_url = isset($payload['old_url']) ? esc_url_raw($payload['old_url']) : '';
		$new_url = isset($payload['new_url']) ? esc_url_raw($payload['new_url']) : '';
		$cursor  = (int) $context->get_record()->get_cursor();
		$limit   = max(1, $context->get_batch_size());

		if (empty($old_url) || empty($new_url)) {
			return AIPS_Job_Slice_Result::failure(
				array(__('Missing old or new URL in process parameters.', 'ai-post-scheduler')),
				$cursor
			);
		}

		// Query batch of posts with ID > cursor containing old_url
		$old_esc  = esc_url($old_url);
		$old_amp  = htmlspecialchars($old_url, ENT_QUOTES, 'UTF-8');
		$like_raw = '%' . $this->wpdb->esc_like($old_url) . '%';
		$like_esc = '%' . $this->wpdb->esc_like($old_esc) . '%';
		$like_amp = '%' . $this->wpdb->esc_like($old_amp) . '%';
		$posts = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT ID, post_content FROM {$this->wpdb->posts}
				 WHERE ID > %d
				   AND post_status IN ('publish', 'draft', 'future')
				   AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s)
				 ORDER BY ID ASC
				 LIMIT %d",
				$cursor,
				$like_raw,
				$like_esc,
				$like_amp,
				$limit
			)
		);

		if (empty($posts)) {
			return AIPS_Job_Slice_Result::complete(
				0,
				0,
				array('message' => __('All matching posts have been updated.', 'ai-post-scheduler'))
			);
		}

		$processed = 0;
		$failed    = 0;
		$new_cursor = $cursor;
		$old_variants = array_unique(array($old_url, $old_esc, $old_amp));
		$old_pattern  = implode('|', array_map(static function($u) {
			return preg_quote($u, '/');
		}, $old_variants));
		$link_index_table = $this->wpdb->prefix . 'aips_link_index';
		$has_link_index   = ($this->wpdb->get_var($this->wpdb->prepare('SHOW TABLES LIKE %s', $link_index_table)) === $link_index_table);

		foreach ($posts as $post) {
			$post_id    = (int) $post->ID;
			$new_cursor = $post_id;
			$content    = (string) $post->post_content;

			// Replace <a ... href="old_url" ...> with new_url while keeping other attributes
			$updated_content = preg_replace_callback(
				'/<a\s+([^>]*?)href=(["\'])(' . $old_pattern . ')\2([^>]*?)>/i',
				function($m) use ($new_url) {
					$before = $m[1];
					$quote  = $m[2];
					$after  = $m[4];
					$attrs  = trim($before . ' ' . $after);
					$prefix = '' !== $attrs ? ' ' . $attrs : '';
					return '<a' . $prefix . ' href=' . $quote . esc_url($new_url) . $quote . '>';
				},
				$content
			);

			// Replace markdown links [anchor](old_url) and standalone raw URLs without re-matching inside new_url
			$updated_content = preg_replace_callback(
				'/(?<![A-Za-z0-9\-._~:?#\[\]@!$&\'()*+,;=%])(' . $old_pattern . ')(?![A-Za-z0-9\-._~:?#\[\]@!$&\'()*+,;=%])/i',
				function() use ($new_url) {
					return $new_url;
				},
				$updated_content
			);

			if ($updated_content !== $content) {
				$res = wp_update_post(array(
					'ID'           => $post_id,
					'post_content' => $updated_content,
				));

				if (is_wp_error($res) || ! $res) {
					$failed++;
					continue;
				}

				// Synchronize aips_link_index if table exists
				if ($has_link_index) {
					$this->wpdb->update(
						$link_index_table,
						array(
							'target_url' => $new_url,
							'url_hash'   => md5($new_url),
						),
						array(
							'source_post_id' => $post_id,
							'target_url'     => $old_url,
						),
						array('%s', '%s'),
						array('%d', '%s')
					);
				}

				$processed++;
			}
		}

		$done   = count($posts) < $limit;
		$result = new AIPS_Job_Slice_Result(
			$processed,
			$failed,
			$new_cursor,
			$done,
			array(
				'message' => sprintf(
					__('Updated %d posts in this batch (%s → %s).', 'ai-post-scheduler'),
					$processed,
					$old_url,
					$new_url
				),
			)
		);

		return $done ? $result : $result->with_retry_delay(3);
	}
}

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

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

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

		$processed  = 0;
		$failed     = 0;
		$new_cursor = $cursor;
		$link_index_table = $this->wpdb->prefix . 'aips_link_index';
		$has_link_index   = ($this->wpdb->get_var($this->wpdb->prepare('SHOW TABLES LIKE %s', $link_index_table)) === $link_index_table);

		foreach ($posts as $post) {
			$post_id    = (int) $post->ID;
			$new_cursor = $post_id;
			$content    = (string) $post->post_content;

			$updated_content = $this->replace_url_in_content($content, $old_url, $new_url);

			if ($updated_content !== $content) {
				// wp_update_post() unslashes its input, so slash the content to
				// keep backslashes (e.g. \u0026 in Gutenberg block attributes) intact.
				$res = wp_update_post(array(
					'ID'           => $post_id,
					'post_content' => wp_slash($updated_content),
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

	/**
	 * Replace every exact occurrence of an affiliate URL in a content string.
	 *
	 * Rewrites the href of `<a>` tags whose href is exactly the old URL (raw,
	 * esc_url()-encoded or HTML-entity-encoded), keeping every other attribute,
	 * and standalone/markdown occurrences of the old URL. A URL that merely
	 * starts with the old URL (e.g. extra query parameters or path segments)
	 * is not touched, so unrelated links are preserved.
	 *
	 * @param string $content Content to rewrite.
	 * @param string $old_url URL to replace.
	 * @param string $new_url Replacement URL.
	 * @return string Rewritten content (unchanged when nothing matched).
	 */
	public function replace_url_in_content(string $content, string $old_url, string $new_url): string {
		$old_url = esc_url_raw($old_url);
		$new_url = esc_url_raw($new_url);

		if ('' === $old_url || '' === $new_url || $old_url === $new_url || '' === $content) {
			return $content;
		}

		$old_variants = array_unique(array($old_url, esc_url($old_url), htmlspecialchars($old_url, ENT_QUOTES, 'UTF-8')));
		$old_pattern  = implode('|', array_map(static function($u) {
			return preg_quote($u, '/');
		}, $old_variants));

		// Replace <a ... href="old_url" ...> with new_url while keeping other attributes
		$updated = preg_replace_callback(
			'/<a\s+([^>]*?)href=(["\'])(' . $old_pattern . ')\2([^>]*?)>/i',
			static function($m) use ($new_url) {
				$before = $m[1];
				$quote  = $m[2];
				$after  = $m[4];
				$attrs  = trim(rtrim($before) . ' ' . ltrim($after));
				$prefix = '' !== $attrs ? ' ' . $attrs : '';
				return '<a' . $prefix . ' href=' . $quote . esc_url($new_url) . $quote . '>';
			},
			$content
		);

		if (null === $updated) {
			return $content;
		}

		// Replace markdown links [anchor](old_url) and standalone raw URLs without re-matching inside new_url
		$updated = preg_replace_callback(
			'/(?<![A-Za-z0-9\-._~:?#\[\]@!$&\'()*+,;=%])(' . $old_pattern . ')(?![A-Za-z0-9\-._~:?#\[\]@!$&\'()*+,;=%])/i',
			static function() use ($new_url) {
				return $new_url;
			},
			$updated
		);

		return null === $updated ? $content : $updated;
	}
}

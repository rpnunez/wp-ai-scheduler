<?php
/**
 * Offer Match Index Service
 *
 * Remembers which posts contain which affiliate offer URLs, so that a post change
 * only means checking the changed posts again instead of every post on the site.
 *
 * @package AI_Post_Scheduler
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Offer_Match_Index_Service {

	/** Non-autoloaded option holding the index. */
	const INDEX_OPTION = 'aips_offer_match_index';

	/** Check every post again after this long, to catch edits that bypass WordPress. */
	const FULL_SCAN_INTERVAL = HOUR_IN_SECONDS;

	const BATCH_SIZE = 300;

	/** Offer URL bytes per regex, well below PCRE's 64 KB compiled limit (about 2 bytes per character). */
	const MAX_PATTERN_BYTES = 10000;

	/**
	 * @var AIPS_Offer_Posts_Repository
	 */
	private $repository;

	/**
	 * @var AIPS_Config
	 */
	private $config;

	/** @var string Position in the change log of the matches read last. */
	private $log = '';

	public function __construct(?AIPS_Offer_Posts_Repository $repository = null, ?AIPS_Config $config = null) {
		$this->repository = $repository ?: new AIPS_Offer_Posts_Repository();
		$this->config     = $config ?: AIPS_Config::get_instance();
	}

	/**
	 * Keep track of changed posts.
	 *
	 * Core cleans a post's cache on every insert, update, status change and delete.
	 * Importers suspend that, so saves are recorded too.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action('clean_post_cache', array(__CLASS__, 'on_post_changed'), 10, 2);
		add_action('save_post_post', array(__CLASS__, 'on_post_changed'), 10, 2);
	}

	/**
	 * Remember that a post has to be checked again.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Post object.
	 * @return void
	 */
	public static function on_post_changed($post_id, $post = null): void {
		if ($post instanceof WP_Post && ('post' !== $post->post_type || 'auto-draft' === $post->post_status)) {
			return;
		}

		(new AIPS_Offer_Posts_Repository())->record_change((int) $post_id);
	}

	/**
	 * The forms in which post content can hold an offer URL.
	 *
	 * An "&" is stored as is, as "&#038;" (esc_url) or as "&amp;" (kses, the editor and the HTML API).
	 *
	 * @param string $url Offer URL.
	 * @return string[]
	 */
	public static function get_url_variants(string $url): array {
		return array_values(array_unique(array($url, esc_url($url), htmlspecialchars($url, ENT_QUOTES, 'UTF-8'))));
	}

	/**
	 * IDs of the posts whose content contains any of the wanted URLs (unordered, any status).
	 *
	 * @param string[] $all_urls    URLs of every offer; the index covers all of them.
	 * @param string[] $wanted_urls URLs to return posts for.
	 * @return int[]
	 */
	public function get_post_ids(array $all_urls, array $wanted_urls): array {
		$wanted = self::normalize($wanted_urls);
		if (empty($wanted)) {
			return array();
		}

		$matches = $this->get_matches(self::normalize(array_merge($all_urls, $wanted_urls)));
		$ids     = array();
		foreach ($wanted as $url) {
			$ids += array_flip(self::decode_ids($matches[$url] ?? ''));
		}

		return array_keys($ids);
	}

	/**
	 * IDs of the listed posts that contain any of the wanted URLs, in display order.
	 *
	 * @param string[] $all_urls    URLs of every offer.
	 * @param string[] $wanted_urls URLs to return posts for.
	 * @param string[] $statuses    Allowed post statuses.
	 * @param string   $search      Text to find in the title or content, or ''.
	 * @param string   $orderby     post_title|post_date.
	 * @param string   $order       ASC|DESC.
	 * @return int[]
	 */
	public function get_listed_post_ids(array $all_urls, array $wanted_urls, array $statuses, string $search, string $orderby, string $order): array {
		$errors = AIPS_Repository_Cache_Config::query_error_count();
		$ids    = $this->get_post_ids($all_urls, $wanted_urls);
		if (empty($ids) || ('' === $search && 'post_title' !== $orderby)) {
			return $this->repository->filter_ids($ids, $statuses, $search, $orderby, $order);
		}

		// Titles and search text are read from the posts themselves, which is slow: keep the result until a post changes.
		$key    = 'aips_offer_posts_' . md5(wp_json_encode(array(self::normalize($wanted_urls), $statuses, $search, $orderby, $order)));
		$cached = get_transient($key);
		if (is_array($cached) && isset($cached['log'], $cached['ids']) && $cached['log'] === md5($this->log)) {
			return $cached['ids'];
		}

		$ids = $this->repository->filter_ids($ids, $statuses, $search, $orderby, $order);
		if (AIPS_Repository_Cache_Config::query_error_count() === $errors) {
			set_transient($key, array('log' => md5($this->log), 'ids' => $ids), 10 * MINUTE_IN_SECONDS);
		}

		return $ids;
	}

	/**
	 * Up-to-date matches: comma-separated post IDs, keyed by lowercase URL.
	 *
	 * @param string[] $urls Normalized URLs.
	 * @return array<string, string>
	 */
	private function get_matches(array $urls): array {
		$now   = time();
		$index = $this->config->get_option(self::INDEX_OPTION);
		$log   = $this->repository->get_change_log();

		// The index follows a change log up to the position where it last read it.
		$usable = is_array($index)
			&& isset($index['log'], $index['full_scan_at'], $index['urls'], $index['matches'])
			&& 0 === strpos($log, $index['log'])
			&& $index['full_scan_at'] <= $now
			&& $now - $index['full_scan_at'] < self::FULL_SCAN_INTERVAL
			&& empty(array_diff($urls, $index['urls'])); // A removed offer needs no scan.

		$this->log = $log;
		if ($usable && $index['log'] === $log) {
			return $index['matches'];
		}

		// The log is read or started before the posts, so a post saved meanwhile is checked again next time.
		$errors = AIPS_Repository_Cache_Config::query_error_count();
		if ($usable) {
			$changed          = array_unique(self::decode_ids(rtrim(substr($log, strlen($index['log'])), ',')));
			$found            = $this->scan_posts($changed, $index['urls']);
			$index['matches'] = self::merge($index['matches'], $changed, $found);
		} else {
			$log   = $this->repository->start_change_log();
			$index = array(
				'full_scan_at' => $now,
				'urls'         => $urls,
				'matches'      => self::merge(array(), array(), $this->scan_all($urls)),
			);
		}
		$index['log'] = $log;
		$this->log    = $log;

		// After a failed query, show what was found, but scan again next time.
		if (AIPS_Repository_Cache_Config::query_error_count() === $errors) {
			$this->config->set_option(self::INDEX_OPTION, $index, false);
		}

		return $index['matches'];
	}

	/**
	 * Check every listable post.
	 *
	 * @param string[] $urls Normalized URLs.
	 * @return array<string, int[]> Post IDs keyed by URL.
	 */
	private function scan_all(array $urls): array {
		$matchers = self::build_matchers($urls);
		$prefixes = self::find_prefixes($urls);
		$found    = array();
		$last_id  = 0;

		do {
			$rows = $this->repository->get_scan_batch($last_id, self::BATCH_SIZE);
			self::match_rows($rows, $matchers, $prefixes, $found);
			$last_id = $rows ? (int) end($rows)->ID : $last_id;
		} while (count($rows) === self::BATCH_SIZE);

		return $found;
	}

	/**
	 * Check the given posts.
	 *
	 * @param int[]    $ids  Post IDs.
	 * @param string[] $urls Normalized URLs.
	 * @return array<string, int[]> Post IDs keyed by URL.
	 */
	private function scan_posts(array $ids, array $urls): array {
		$matchers = self::build_matchers($urls);
		$prefixes = self::find_prefixes($urls);
		$found    = array();

		foreach (array_chunk($ids, AIPS_Offer_Posts_Repository::ID_CHUNK) as $chunk) {
			self::match_rows($this->repository->get_posts_by_ids($chunk), $matchers, $prefixes, $found);
		}

		return $found;
	}

	/**
	 * Add the matches of some posts.
	 *
	 * @param object[]             $rows     Rows with ID and post_content.
	 * @param array                $matchers From build_matchers().
	 * @param array                $prefixes From find_prefixes().
	 * @param array<string, int[]> $found    Post IDs keyed by URL, extended in place.
	 * @return void
	 */
	private static function match_rows(array $rows, array $matchers, array $prefixes, array &$found): void {
		foreach ($rows as $row) {
			foreach (self::find_urls((string) $row->post_content, $matchers, $prefixes) as $url) {
				$found[$url][] = (int) $row->ID;
			}
		}
	}

	/**
	 * Replace the matches of the checked posts.
	 *
	 * @param array<string, string> $matches Stored matches.
	 * @param int[]                 $checked IDs of the checked posts, deleted ones included.
	 * @param array<string, int[]>  $found   IDs of the posts that match now, keyed by URL.
	 * @return array<string, string>
	 */
	private static function merge(array $matches, array $checked, array $found): array {
		$checked = array_flip($checked);
		$merged  = array();
		foreach (array_keys($matches + $found) as $url) {
			$ids = array_flip(self::decode_ids($matches[$url] ?? ''));
			$ids = array_diff_key($ids, $checked) + array_flip($found[$url] ?? array());
			if ($ids) {
				$merged[$url] = implode(',', array_keys($ids));
			}
		}

		return $merged;
	}

	/**
	 * @param string $ids Comma-separated post IDs.
	 * @return int[]
	 */
	private static function decode_ids(string $ids): array {
		return '' === $ids ? array() : array_map('intval', explode(',', $ids));
	}

	/**
	 * Unique lowercase URLs: matching ignores case.
	 *
	 * @param string[] $urls URLs.
	 * @return string[]
	 */
	private static function normalize(array $urls): array {
		return array_values(array_unique(array_filter(array_map('strtolower', array_map('strval', $urls)), 'strlen')));
	}

	/**
	 * Build regexes that capture the longest URL starting at each position.
	 *
	 * They are split because one regex over a few hundred offer URLs is "too large".
	 *
	 * @param string[] $urls Normalized URLs.
	 * @return array<int, array{pattern: string, urls: string[]}>
	 */
	private static function build_matchers(array $urls): array {
		usort($urls, static function ($a, $b) {
			return strlen($b) <=> strlen($a);
		});

		$groups = array();
		$group  = array();
		$length = 0;
		foreach ($urls as $url) {
			if ($group && $length + strlen($url) > self::MAX_PATTERN_BYTES) {
				$groups[] = $group;
				$group    = array();
				$length   = 0;
			}
			$group[] = $url;
			$length += strlen($url);
		}
		if ($group) {
			$groups[] = $group;
		}

		return array_map(static function ($group) {
			$quoted = array_map(static function ($url) {
				return preg_quote($url, '/');
			}, $group);

			return array(
				// The lookahead also finds a URL inside another one, such as a redirect target.
				'pattern' => '/(?=(' . implode('|', $quoted) . '))/i',
				'urls'    => $group,
			);
		}, $groups);
	}

	/**
	 * For each URL, the other URLs it starts with. Where it matches, they match too.
	 *
	 * @param string[] $urls Normalized URLs.
	 * @return array<string, string[]>
	 */
	private static function find_prefixes(array $urls): array {
		$known    = array_flip($urls);
		$lengths  = array_unique(array_map('strlen', $urls));
		$prefixes = array();

		foreach ($urls as $url) {
			foreach ($lengths as $length) {
				$prefix = substr($url, 0, $length);
				if ($length < strlen($url) && isset($known[$prefix])) {
					$prefixes[$url][] = $prefix;
				}
			}
		}

		return $prefixes;
	}

	/**
	 * All URLs that occur in the content.
	 *
	 * @param string $content  Post content.
	 * @param array  $matchers From build_matchers().
	 * @param array  $prefixes From find_prefixes().
	 * @return string[]
	 */
	private static function find_urls(string $content, array $matchers, array $prefixes): array {
		$found = array();

		foreach ($matchers as $matcher) {
			$result = @preg_match_all($matcher['pattern'], $content, $hits); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if (false === $result) {
				// A regex error is not "no match": check the URLs one by one.
				foreach ($matcher['urls'] as $url) {
					if (false !== stripos($content, $url)) {
						$found[$url] = true;
					}
				}
				continue;
			}

			foreach (array_unique($hits[1]) as $hit) {
				$url         = strtolower($hit);
				$found[$url] = true;
				foreach ($prefixes[$url] ?? array() as $prefix) {
					$found[$prefix] = true;
				}
			}
		}

		return array_map('strval', array_keys($found));
	}
}

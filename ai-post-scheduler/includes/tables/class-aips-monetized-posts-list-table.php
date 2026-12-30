<?php
/**
 * Monetized Posts List Table
 *
 * Renders the Content → Monetized Posts tab as a native WP_List_Table subclass
 * so it gains WordPress Screen Options, filter by Affiliate Offer, and search.
 *
 * @package AI_Post_Scheduler
 * @since 3.7.20
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Monetized_Posts_List_Table extends AIPS_List_Table {

	const PER_PAGE_OPTION = 'aips_monetized_posts_per_page';
	const PER_PAGE_DEFAULT = 20;

	/** Offer URL bytes per regex, well below PCRE's 64 KB compiled limit (about 2 bytes per character). */
	const MAX_PATTERN_BYTES = 10000;

	/**
	 * @var wpdb
	 */
	protected $wpdb;

	/**
	 * @var AIPS_Affiliate_Links_Repository
	 */
	protected $affiliate_repo;

	/**
	 * Total items matching filters.
	 *
	 * @var int
	 */
	protected $total_items = 0;

	/**
	 * Date/time format.
	 *
	 * @var string
	 */
	protected $datetime_format = '';

	public function __construct($args = array()) {
		global $wpdb;
		$this->wpdb            = $wpdb;
		$this->affiliate_repo  = new AIPS_Affiliate_Links_Repository();
		$this->datetime_format = get_option('date_format') . ' ' . get_option('time_format');

		parent::__construct(wp_parse_args($args, array(
			'singular'  => 'monetized_post',
			'plural'    => 'monetized_posts',
			'page_slug' => 'aips-generated-posts',
			'tab_slug'  => 'aips-monetized-posts',
			'ajax'      => false,
		)));
	}

	public function get_columns() {
		return array(
			'cb'      => '<input type="checkbox" />',
			'title'   => esc_html__('Post', 'ai-post-scheduler'),
			'offers'  => esc_html__('Affiliate Offers', 'ai-post-scheduler'),
			'links'   => esc_html__('Injected Links & Anchors', 'ai-post-scheduler'),
			'clicks'  => esc_html__('Clicks', 'ai-post-scheduler'),
			'date'    => esc_html__('Date', 'ai-post-scheduler'),
			'actions' => esc_html__('Actions', 'ai-post-scheduler'),
		);
	}

	protected function get_sortable_columns() {
		return array(
			'title' => array('post_title', false),
			'date'  => array('post_date', true),
		);
	}

	public function get_bulk_actions() {
		return array();
	}

	public function column_cb($item) {
		return sprintf(
			'<input type="checkbox" name="post_ids[]" value="%d" />',
			(int) $item->ID
		);
	}

	public function column_title($item) {
		$edit_url  = get_edit_post_link($item->ID);
		$view_url  = get_permalink($item->ID);
		$title_txt = !empty($item->post_title) ? $item->post_title : sprintf(__('Post #%d', 'ai-post-scheduler'), $item->ID);

		$status_label = '';
		if ('draft' === $item->post_status) {
			$status_label = ' <span class="aips-badge aips-badge-warning">' . esc_html__('Draft', 'ai-post-scheduler') . '</span>';
		} elseif ('future' === $item->post_status) {
			$status_label = ' <span class="aips-badge aips-badge-info">' . esc_html__('Scheduled', 'ai-post-scheduler') . '</span>';
		}

		$out = '<strong><a class="row-title" href="' . esc_url($edit_url) . '">' . esc_html($title_txt) . '</a></strong>' . $status_label;

		$actions = array();
		if ($edit_url) {
			$actions['edit'] = '<a href="' . esc_url($edit_url) . '">' . esc_html__('Edit', 'ai-post-scheduler') . '</a>';
		}
		if ($view_url && 'publish' === $item->post_status) {
			$actions['view'] = '<a href="' . esc_url($view_url) . '" target="_blank">' . esc_html__('View', 'ai-post-scheduler') . '</a>';
		}

		return $out . $this->row_actions($actions);
	}

	public function column_offers($item) {
		if (empty($item->detected_offers)) {
			return '<span class="aips-text-muted">—</span>';
		}

		$badges = array();
		foreach ($item->detected_offers as $offer) {
			$label = !empty($offer->label) ? $offer->label : $offer->tag;
			$badges[] = '<span class="aips-badge aips-badge-accent">' . esc_html($label) . '</span>';
		}

		return implode(' ', $badges);
	}

	public function column_links($item) {
		if (empty($item->detected_links)) {
			return '<span class="aips-text-muted">—</span>';
		}

		$lines = array();
		foreach ($item->detected_links as $l) {
			$anchor = !empty($l['anchor']) ? $l['anchor'] : __('Link', 'ai-post-scheduler');
			$short  = strlen($l['url']) > 35 ? substr($l['url'], 0, 32) . '…' : $l['url'];
			$lines[] = '<div><strong>' . esc_html($anchor) . '</strong><br><a href="' . esc_url($l['url']) . '" target="_blank" rel="noopener" class="aips-link-muted" style="font-size:11px;">' . esc_html($short) . '</a></div>';
		}

		return implode('<div style="margin-top:6px;"></div>', $lines);
	}

	public function column_clicks($item) {
		$clicks = isset($item->total_clicks) ? (int) $item->total_clicks : 0;
		return '<span class="aips-badge ' . ($clicks > 0 ? 'aips-badge-success' : 'aips-badge-neutral') . '">' . esc_html(number_format_i18n($clicks)) . '</span>';
	}

	public function column_date($item) {
		$t = strtotime($item->post_date);
		return $t ? esc_html(wp_date($this->datetime_format, $t)) : esc_html($item->post_date);
	}

	public function column_actions($item) {
		$edit_url = get_edit_post_link($item->ID);
		return sprintf(
			'<a href="%s" class="aips-btn aips-btn-sm aips-btn-secondary">%s</a>',
			esc_url($edit_url),
			esc_html__('Edit Post', 'ai-post-scheduler')
		);
	}

	protected function extra_tablenav($which) {
		if ('top' !== $which) {
			return;
		}

		$offers         = $this->affiliate_repo->get_all();
		$selected_offer = isset($_GET['offer_id']) ? absint($_GET['offer_id']) : 0;
		$status         = isset($_GET['post_status']) ? sanitize_key($_GET['post_status']) : '';
		?>
		<div class="alignleft actions">
			<label for="filter-by-offer" class="screen-reader-text"><?php esc_html_e('Filter by Affiliate Offer', 'ai-post-scheduler'); ?></label>
			<select name="offer_id" id="filter-by-offer">
				<option value="0"><?php esc_html_e('All Affiliate Offers', 'ai-post-scheduler'); ?></option>
				<?php foreach ($offers as $off) : ?>
					<option value="<?php echo esc_attr((string) $off->id); ?>" <?php selected($selected_offer, (int) $off->id); ?>>
						<?php echo esc_html($off->label ?: $off->tag); ?> (<?php echo esc_html($off->tag); ?>)
					</option>
				<?php endforeach; ?>
			</select>

			<select name="post_status" id="filter-by-status">
				<option value=""><?php esc_html_e('All Post Statuses', 'ai-post-scheduler'); ?></option>
				<option value="publish" <?php selected($status, 'publish'); ?>><?php esc_html_e('Published', 'ai-post-scheduler'); ?></option>
				<option value="draft" <?php selected($status, 'draft'); ?>><?php esc_html_e('Draft', 'ai-post-scheduler'); ?></option>
			</select>

			<input type="submit" name="filter_action" id="post-query-submit" class="button" value="<?php esc_attr_e('Filter', 'ai-post-scheduler'); ?>">
		</div>
		<?php
	}

	public function prepare_items() {
		$per_page     = $this->get_items_per_page(self::PER_PAGE_OPTION, self::PER_PAGE_DEFAULT);
		$current_page = $this->get_pagenum();
		$offset       = ($current_page - 1) * $per_page;

		$selected_offer_id = isset($_GET['offer_id']) ? absint($_GET['offer_id']) : 0;
		$status_filter     = isset($_GET['post_status']) ? sanitize_key($_GET['post_status']) : '';
		$search            = isset($_REQUEST['s']) ? trim(sanitize_text_field(wp_unslash($_REQUEST['s']))) : '';

		$allowed_statuses = array('publish', 'draft', 'future');
		$where = array("p.post_type = 'post'", "p.post_status IN ('publish', 'draft', 'future')");
		$args  = array();

		if (!empty($status_filter) && in_array($status_filter, $allowed_statuses, true)) {
			$where[1] = "p.post_status = %s";
			$args[]   = $status_filter;
		}

		if (!empty($search)) {
			$where[] = "(p.post_title LIKE %s OR p.post_content LIKE %s)";
			$like    = '%' . $this->wpdb->esc_like($search) . '%';
			$args[]  = $like;
			$args[]  = $like;
		}

		$base_args  = $args;
		$needles    = array();
		$all_offers = $this->affiliate_repo->get_all();
		$offer_map  = array();
		$url_conditions = array();

		if ($selected_offer_id > 0) {
			$target_offer = $this->affiliate_repo->get_by_id($selected_offer_id);
			if ($target_offer && !empty($target_offer->affiliate_url)) {
				$offer_map[$target_offer->affiliate_url] = $target_offer;
				$url_conditions[] = true;
				$needles[]        = $target_offer->affiliate_url;
				$needles[]        = esc_url($target_offer->affiliate_url);
			}
		} else {
			foreach ($all_offers as $off) {
				if (!empty($off->affiliate_url)) {
					$offer_map[$off->affiliate_url] = $off;
					$url_conditions[] = true;
					$needles[]        = $off->affiliate_url;
					$needles[]        = esc_url($off->affiliate_url);
				}
			}
		}

		if (empty($url_conditions)) {
			$this->items       = array();
			$this->total_items = 0;
			$this->set_pagination_args(array(
				'total_items' => 0,
				'per_page'    => $per_page,
				'total_pages' => 0,
			));
			return;
		}

		$where_sql = implode(' AND ', $where);

		$allowed_orderby = array(
			'title' => 'post_title',
			'date'  => 'post_date',
		);
		$orderby_key = isset($_GET['orderby']) ? sanitize_key($_GET['orderby']) : 'date';
		$orderby_col = isset($allowed_orderby[$orderby_key]) ? $allowed_orderby[$orderby_key] : 'post_date';
		$order_dir   = (isset($_GET['order']) && 'asc' === strtolower(sanitize_key($_GET['order']))) ? 'ASC' : 'DESC';

		// One OR of two LIKE '%url%' terms per offer forced a full scan of post_content per offer
		// (55 s per query at ~30k posts and 600 offers). Scan once in keyset batches and match in PHP,
		// then cache the ordered ID list until any post changes.
		$matching_ids      = $this->get_matching_post_ids($where_sql, $base_args, array_values(array_unique($needles)), $orderby_col, $order_dir);
		$this->total_items = count($matching_ids);
		$page_ids          = array_slice($matching_ids, $offset, $per_page);

		$posts = array();
		if (!empty($page_ids)) {
			$placeholders = implode(',', array_fill(0, count($page_ids), '%d'));
			$rows         = $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT p.ID, p.post_title, p.post_status, p.post_date, p.post_content FROM {$this->wpdb->posts} p WHERE p.ID IN ({$placeholders})",
					...$page_ids
				)
			);
			$by_id = array();
			foreach ((array) $rows as $row) {
				$by_id[(int) $row->ID] = $row;
			}
			foreach ($page_ids as $page_id) {
				if (isset($by_id[$page_id])) {
					$posts[] = $by_id[$page_id];
				}
			}
		}

		foreach ($posts as $p) {
			$p->id              = (int) $p->ID;
			$p->detected_offers = array();
			$p->detected_links  = array();
			$p->total_clicks    = 0; // Outbound affiliate click table not yet implemented; avoid misattributing internal clicks.

			// Extract <a> tags
			if (preg_match_all('/<a\s+[^>]*?href=(["\'])(https?:\/\/[^"\']+)\1[^>]*?>(.*?)<\/a>/is', $p->post_content, $matches, PREG_SET_ORDER)) {
				foreach ($matches as $m) {
					$href   = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
					$anchor = wp_strip_all_tags($m[3]);

					foreach ($offer_map as $aff_url => $offer_obj) {
						if ($href === $aff_url || strpos($href, $aff_url) === 0) {
							if (!isset($p->detected_offers[$offer_obj->id])) {
								$p->detected_offers[$offer_obj->id] = $offer_obj;
							}
							$p->detected_links[] = array(
								'url'    => $href,
								'anchor' => $anchor,
							);
						}
					}
				}
			}
		}

		$this->items = $posts;

		$this->set_pagination_args(array(
			'total_items' => $this->total_items,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil($this->total_items / $per_page),
		));
	}

	/**
	 * IDs of posts whose content links to any offer URL, ordered for display.
	 *
	 * @param string   $where_sql    Base WHERE (aliased `p`), without URL conditions.
	 * @param array    $base_args    Arguments for $where_sql.
	 * @param string[] $needles      Offer URLs (raw and escaped variants).
	 * @param string   $orderby_col  post_title|post_date.
	 * @param string   $order_dir    ASC|DESC.
	 * @return int[]
	 */
	private function get_matching_post_ids(string $where_sql, array $base_args, array $needles, string $orderby_col, string $order_dir): array {
		$needles = array_values(array_filter($needles, 'strlen'));
		if (empty($needles)) {
			return array();
		}

		// The version is read before the scan, so a post saved meanwhile retires the result.
		$version   = AIPS_Repository_Cache_Config::posts_version();
		$cache_key = 'aips_monetized_' . md5(wp_json_encode(array($where_sql, $base_args, $needles, $orderby_col, $order_dir)));
		$cached    = get_transient($cache_key);
		if (is_array($cached) && isset($cached['version'], $cached['ids']) && $version === $cached['version']) {
			return array_map('intval', $cached['ids']);
		}

		$matchers = $this->build_needle_matchers($needles);

		$matches = array();
		$last_id = 0;
		$batch   = 300;
		$errors  = AIPS_Repository_Cache_Config::query_error_count();

		do {
			$sql  = "SELECT p.ID, p.post_title, p.post_date, p.post_content FROM {$this->wpdb->posts} p WHERE {$where_sql} AND p.ID > %d ORDER BY p.ID ASC LIMIT %d";
			$rows = $this->wpdb->get_results($this->wpdb->prepare($sql, ...array_merge($base_args, array($last_id, $batch))));
			$rows = is_array($rows) ? $rows : array();

			foreach ($rows as $row) {
				$last_id = (int) $row->ID;
				if ($this->content_has_needle((string) $row->post_content, $matchers)) {
					$matches[] = array(
						'id'    => (int) $row->ID,
						'title' => (string) $row->post_title,
						'date'  => (string) $row->post_date,
					);
				}
			}
		} while (count($rows) === $batch);

		$key = 'post_title' === $orderby_col ? 'title' : 'date';
		usort($matches, static function ($a, $b) use ($key, $order_dir) {
			$cmp = strcasecmp($a[$key], $b[$key]);
			if (0 === $cmp) {
				$cmp = $a['id'] <=> $b['id'];
			}
			return 'ASC' === $order_dir ? $cmp : -$cmp;
		});

		$ids = array_column($matches, 'id');
		// A failed batch ends the loop early: show what was found, but scan again next time.
		if (AIPS_Repository_Cache_Config::query_error_count() === $errors) {
			set_transient($cache_key, array('version' => $version, 'ids' => $ids), 10 * MINUTE_IN_SECONDS);
		}

		return $ids;
	}

	/**
	 * Split the needles into regexes that stay below PCRE's compiled-size limit.
	 *
	 * One regex over a few hundred offer URLs is "too large" and matches nothing.
	 *
	 * @param string[] $needles Offer URLs.
	 * @return array<int, array{pattern:string, needles:string[]}>
	 */
	private function build_needle_matchers(array $needles): array {
		$groups = array();
		$group  = array();
		$length = 0;

		foreach ($needles as $needle) {
			if ($group && $length + strlen($needle) > self::MAX_PATTERN_BYTES) {
				$groups[] = $group;
				$group    = array();
				$length   = 0;
			}
			$group[] = $needle;
			$length += strlen($needle);
		}
		if ($group) {
			$groups[] = $group;
		}

		return array_map(static function ($group) {
			$quoted = array_map(static function ($needle) {
				return preg_quote($needle, '/');
			}, $group);

			return array(
				'pattern' => '/' . implode('|', $quoted) . '/i', // Case-insensitive, like the LIKE it replaces.
				'needles' => $group,
			);
		}, $groups);
	}

	/**
	 * Whether the content contains any needle.
	 *
	 * @param string $content  Post content.
	 * @param array  $matchers From build_needle_matchers().
	 * @return bool
	 */
	private function content_has_needle(string $content, array $matchers): bool {
		foreach ($matchers as $matcher) {
			$result = @preg_match($matcher['pattern'], $content); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if (1 === $result) {
				return true;
			}
			if (false === $result) {
				// A regex error is not "no match": check the URLs one by one.
				foreach ($matcher['needles'] as $needle) {
					if (false !== stripos($content, $needle)) {
						return true;
					}
				}
			}
		}

		return false;
	}
}

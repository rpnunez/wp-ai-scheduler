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

		$statuses = AIPS_Offer_Posts_Repository::STATUSES;
		if (in_array($status_filter, $statuses, true)) {
			$statuses = array($status_filter);
		}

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

		$allowed_orderby = array(
			'title' => 'post_title',
			'date'  => 'post_date',
		);
		$orderby_key = isset($_GET['orderby']) ? sanitize_key($_GET['orderby']) : 'date';
		$orderby_col = isset($allowed_orderby[$orderby_key]) ? $allowed_orderby[$orderby_key] : 'post_date';
		$order_dir   = (isset($_GET['order']) && 'asc' === strtolower(sanitize_key($_GET['order']))) ? 'ASC' : 'DESC';

		// The index knows which posts contain which offer URL and only re-checks changed posts.
		$all_urls = array();
		foreach ($all_offers as $off) {
			$all_urls[] = (string) $off->affiliate_url;
			$all_urls[] = esc_url((string) $off->affiliate_url);
		}
		$matching_ids      = (new AIPS_Offer_Match_Index_Service())->get_listed_post_ids($all_urls, $needles, $statuses, $search, $orderby_col, $order_dir);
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
}

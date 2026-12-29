<?php
/**
 * Authors List Table Class
 *
 * Implements WordPress WP_List_Table for the Authors hub.
 *
 * @package AI_Post_Scheduler
 * @since   3.7.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Authors_List_Table
 */
class AIPS_Authors_List_Table extends AIPS_List_Table {

	/**
	 * Authors repository instance.
	 *
	 * @var AIPS_Authors_Repository
	 */
	protected $authors_repository;

	/**
	 * Topics repository instance.
	 *
	 * @var AIPS_Author_Topics_Repository
	 */
	protected $topics_repository;

	/**
	 * Logs repository instance.
	 *
	 * @var AIPS_Author_Topic_Logs_Repository
	 */
	protected $logs_repository;

	/**
	 * Bulk feedback statistics.
	 *
	 * @var array<int, array{total:int, approved:int, rejected:int}>
	 */
	protected $all_feedback_stats = array();

	/**
	 * Bulk author topic status counts.
	 *
	 * @var array<int, array{pending:int, approved:int, rejected:int, posts_generated:int, needs_attention:int}>
	 */
	protected $all_topic_status_counts = array();

	/**
	 * Bulk author generated post counts.
	 *
	 * @var array<int, int>
	 */
	protected $all_post_generation_counts = array();

	/**
	 * Total items count across statuses.
	 *
	 * @var array{all:int, active:int, inactive:int}
	 */
	protected $counts = array(
		'all'      => 0,
		'active'   => 0,
		'inactive' => 0,
	);

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $args Configuration arguments.
	 */
	public function __construct($args = array()) {
		parent::__construct(wp_parse_args($args, array(
			'singular'  => 'author',
			'plural'    => 'authors',
			'page_slug' => 'aips-automations',
			'tab_slug'  => 'authors',
		)));

		$this->authors_repository = new AIPS_Authors_Repository();
		$this->topics_repository  = new AIPS_Author_Topics_Repository();
		$this->logs_repository    = new AIPS_Author_Topic_Logs_Repository();
	}

	/**
	 * Define columns for the Authors table.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'cb'      => '<input type="checkbox" id="aips-authors-select-all" />',
			'name'    => esc_html__('Author Name', 'ai-post-scheduler'),
			'status'  => esc_html__('Status', 'ai-post-scheduler'),
			'content' => esc_html__('Topics & Posts', 'ai-post-scheduler'),
			'actions' => esc_html__('Actions', 'ai-post-scheduler'),
		);
	}

	/**
	 * Define sortable columns.
	 *
	 * @return array<string, array{string, bool}>
	 */
	protected function get_sortable_columns() {
		return array(
			'name'   => array('name', false),
			'status' => array('status', false),
		);
	}

	/**
	 * Define bulk actions.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		return array(
			'generate_topics' => __('Generate Topics', 'ai-post-scheduler'),
			'delete'          => __('Delete', 'ai-post-scheduler'),
		);
	}

	/**
	 * Define status filter views.
	 *
	 * @return array<string, string>
	 */
	protected function get_views() {
		$current_view = isset($_GET['author_status']) ? sanitize_key(wp_unslash($_GET['author_status'])) : 'all';
		$base_url     = add_query_arg(array('page' => $this->page_slug, 'tab' => $this->tab_slug), admin_url('admin.php'));

		$views = array();

		// All view
		$all_class = ('all' === $current_view) ? 'current' : '';
		$views['all'] = sprintf(
			'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
			esc_url(remove_query_arg('author_status', $base_url)),
			$all_class,
			esc_html__('All', 'ai-post-scheduler'),
			$this->counts['all']
		);

		// Active view
		$active_class = ('active' === $current_view) ? 'current' : '';
		$views['active'] = sprintf(
			'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
			esc_url(add_query_arg('author_status', 'active', $base_url)),
			$active_class,
			esc_html__('Active', 'ai-post-scheduler'),
			$this->counts['active']
		);

		// Inactive view
		$inactive_class = ('inactive' === $current_view) ? 'current' : '';
		$views['inactive'] = sprintf(
			'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
			esc_url(add_query_arg('author_status', 'inactive', $base_url)),
			$inactive_class,
			esc_html__('Inactive', 'ai-post-scheduler'),
			$this->counts['inactive']
		);

		return $views;
	}

	/**
	 * Get default primary column.
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'name';
	}

	/**
	 * Prepare authors data items.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$this->_column_headers = $this->get_column_info();

		$all_authors = $this->authors_repository->get_all();

		// Count statuses
		$this->counts['all'] = count($all_authors);
		$active_count = 0;
		$inactive_count = 0;
		foreach ($all_authors as $author) {
			$is_active = !empty($author->is_active) || (isset($author->status) && 'active' === $author->status);
			if ($is_active) {
				$active_count++;
			} else {
				$inactive_count++;
			}
		}
		$this->counts['active']   = $active_count;
		$this->counts['inactive'] = $inactive_count;


		// Filter by status if requested
		$status_filter = isset($_GET['author_status']) ? sanitize_key(wp_unslash($_GET['author_status'])) : 'all';
		$filtered_authors = array();
		foreach ($all_authors as $author) {
			$is_active = !empty($author->is_active) || (isset($author->status) && 'active' === $author->status);
			if ('active' === $status_filter && !$is_active) {
				continue;
			}
			if ('inactive' === $status_filter && $is_active) {
				continue;
			}

			// Filter by search query if present
			$search = isset($_REQUEST['s']) ? sanitize_text_field(wp_unslash($_REQUEST['s'])) : '';
			if (!empty($search)) {
				$term = strtolower($search);
				$author_name = strtolower($author->name ?? '');
				$author_desc = strtolower($author->description ?? '');
				if (strpos($author_name, $term) === false && strpos($author_desc, $term) === false) {
					continue;
				}
			}

			$filtered_authors[] = $author;
		}

		// Sorting
		$orderby = isset($_GET['orderby']) ? sanitize_key(wp_unslash($_GET['orderby'])) : 'name';
		$order   = isset($_GET['order']) && 'desc' === strtolower(sanitize_key(wp_unslash($_GET['order']))) ? 'desc' : 'asc';

		usort($filtered_authors, function($a, $b) use ($orderby, $order) {
			if ('status' === $orderby) {
				$a_status = (!empty($a->is_active) || (isset($a->status) && 'active' === $a->status)) ? 'active' : 'inactive';
				$b_status = (!empty($b->is_active) || (isset($b->status) && 'active' === $b->status)) ? 'active' : 'inactive';
				$res = strcmp($a_status, $b_status);
			} else {
				$res = strcasecmp($a->name ?? '', $b->name ?? '');
			}
			return ('desc' === $order) ? -$res : $res;
		});

		// Dynamic Pagination via Screen Options
		$per_page     = $this->get_per_page(20);
		$current_page = $this->get_pagenum();
		$total_items  = count($filtered_authors);

		$this->items = array_slice($filtered_authors, ($current_page - 1) * $per_page, $per_page);

		$this->set_pagination_args(array(
			'total_items' => $total_items,
			'per_page'    => $per_page,
			'total_pages' => ceil($total_items / $per_page),
		));

		// Bulk prefetch feedback statistics, topic status counts, and post generation counts for page items to avoid N+1 queries
		if (!empty($this->items)) {
			$page_author_ids                  = array_map(function($a) { return (int) $a->id; }, $this->items);
			$feedback_repository              = new AIPS_Feedback_Repository();
			$this->all_feedback_stats         = $feedback_repository->get_statistics_bulk($page_author_ids);
			$this->all_topic_status_counts    = $this->topics_repository->get_status_counts_bulk($page_author_ids);
			$this->all_post_generation_counts = $this->logs_repository->get_post_generation_counts_bulk($page_author_ids);
		}
	}

	/**
	 * Checkbox column rendering.
	 *
	 * @param object $item Author row object.
	 * @return string
	 */
	protected function column_cb($item) {
		return sprintf(
			'<input type="checkbox" name="author_ids[]" value="%d" class="aips-author-checkbox" aria-label="%s" />',
			absint($item->id),
			esc_attr(sprintf(__('Select %s', 'ai-post-scheduler'), $item->name))
		);
	}

	/**
	 * Author name column rendering with quality indicator and row actions.
	 *
	 * @param object $item Author row object.
	 * @return string
	 */
	protected function column_name($item) {
		$author_id = (int) $item->id;
		$topics_url = add_query_arg(array(
			'page'      => 'aips-automations',
			'tab'       => 'author-topics',
			'author_id' => $author_id,
		), admin_url('admin.php'));

		// Calculate quality indicator
		$author_details     = !empty($item->details) ? json_decode($item->details, true) : array();
		$policy_flags       = (is_array($author_details) && isset($author_details['policy_flags']) && is_array($author_details['policy_flags'])) ? $author_details['policy_flags'] : array();
		$policy_flags_count = count($policy_flags);

		$feedback_stats    = isset($this->all_feedback_stats[$item->id]) ? $this->all_feedback_stats[$item->id] : array('total' => 0, 'approved' => 0, 'rejected' => 0);
		$feedback_total    = (int) $feedback_stats['total'];
		$feedback_approved = (int) $feedback_stats['approved'];
		$approval_rate     = $feedback_total > 0 ? round(($feedback_approved / $feedback_total) * 100) : null;
		$approval_comp     = $approval_rate !== null ? (int) $approval_rate : 50;
		$policy_penalty    = min(60, $policy_flags_count * 20);
		$quality_score     = max(0, min(100, $approval_comp - $policy_penalty));

		if ($policy_flags_count >= 3 || ($approval_rate !== null && $approval_rate < 50)) {
			$quality_state = 'critical';
			$quality_label = __('Critical Quality Issue', 'ai-post-scheduler');
		} elseif ($policy_flags_count >= 1 || ($approval_rate !== null && $approval_rate < 75)) {
			$quality_state = 'warning';
			$quality_label = __('Quality Attention Needed', 'ai-post-scheduler');
		} else {
			$quality_state = 'healthy';
			$quality_label = __('Healthy Author', 'ai-post-scheduler');
		}

		$html  = '<div class="cell-primary aips-author-title-cell">';
		$html .= '<div class="aips-author-header">';
		$html .= '<button type="button" class="aips-btn-icon aips-row-expand-toggle" aria-expanded="false" aria-controls="aips-details-' . $author_id . '" aria-label="' . esc_attr__('Toggle author details', 'ai-post-scheduler') . '" title="' . esc_attr__('Expand details', 'ai-post-scheduler') . '"><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></button>';
		$html .= '<span class="aips-health-dot aips-health-' . esc_attr($quality_state) . ' aips-quality-indicator aips-quality-' . esc_attr($quality_state) . '" title="' . esc_attr($quality_label) . '" aria-label="' . esc_attr($quality_label) . '"></span>';
		$html .= '<strong class="aips-author-name"><a href="' . esc_url($topics_url) . '">' . esc_html($item->name) . '</a></strong>';
		$html .= '</div>';

		if (!empty($item->description)) {
			$html .= '<div class="cell-meta aips-muted">' . esc_html($item->description) . '</div>';
		}

		if (!empty($item->include_sources) && empty(array_filter((array) json_decode($item->source_group_ids ?? '[]', true)))) {
			$html .= '<p class="description">' . esc_html__('Sources enabled without a group. Edit this author and select at least one source group.', 'ai-post-scheduler') . '</p>';
		}

		// WordPress native row actions (revealed on hover)
		$actions = array(
			'topics'          => sprintf('<a href="%s">%s</a>', esc_url($topics_url), esc_html__('Manage Topics', 'ai-post-scheduler')),
			'generate_topics' => sprintf('<a href="#" class="aips-generate-topics-now" data-id="%d" data-author-id="%d" data-author-name="%s">%s</a>', $author_id, $author_id, esc_attr($item->name), esc_html__('Generate Topics', 'ai-post-scheduler')),
			'generate_posts'  => sprintf('<a href="#" class="aips-generate-author-posts-now" data-id="%d" data-author-id="%d" data-author-name="%s">%s</a>', $author_id, $author_id, esc_attr($item->name), esc_html__('Generate Posts', 'ai-post-scheduler')),
			'edit'            => sprintf('<a href="#" class="aips-edit-author" data-id="%d" data-author-id="%d">%s</a>', $author_id, $author_id, esc_html__('Edit', 'ai-post-scheduler')),
			'delete'          => sprintf('<a href="#" class="aips-delete-author aips-link-danger" data-id="%d" data-author-id="%d" data-author-name="%s">%s</a>', $author_id, $author_id, esc_attr($item->name), esc_html__('Delete', 'ai-post-scheduler')),
		);

		$html .= $this->row_actions($actions);
		$html .= '</div>';

		return $html;
	}

	/**
	 * Status column rendering.
	 *
	 * @param object $item Author row object.
	 * @return string
	 */
	protected function column_status($item) {
		$is_active = !empty($item->is_active) || (isset($item->status) && 'active' === $item->status);
		if ($is_active) {
			return $this->render_status_badge(__('Active', 'ai-post-scheduler'), 'success', 'dashicons-yes');
		}
		return $this->render_status_badge(__('Inactive', 'ai-post-scheduler'), 'neutral', 'dashicons-minus');
	}

	/**
	 * Topics and posts combined metrics column rendering.
	 *
	 * @param object $item Author row object.
	 * @return string
	 */
	protected function column_content($item) {
		$author_id       = (int) $item->id;
		$status_counts   = isset($this->all_topic_status_counts[$author_id]) ? $this->all_topic_status_counts[$author_id] : $this->topics_repository->get_status_counts($author_id);
		$needs_attention = isset($status_counts['needs_attention']) ? (int) $status_counts['needs_attention'] : 0;
		$total_topics    = $status_counts['pending'] + $status_counts['approved'] + $status_counts['rejected'] + $needs_attention;
		$posts_count     = isset($this->all_post_generation_counts[$author_id]) ? $this->all_post_generation_counts[$author_id] : $this->logs_repository->count_generated_posts_by_author($author_id);

		$topics_url = add_query_arg(array(
			'page'      => 'aips-automations',
			'tab'       => 'author-topics',
			'author_id' => $author_id,
		), admin_url('admin.php'));

		$html  = '<div class="aips-author-stats-wrap">';
		$html .= '<div class="aips-stats-badges-row">';
		$html .= '<a href="' . esc_url($topics_url) . '" class="aips-badge aips-badge-secondary" title="' . esc_attr__('View all topics', 'ai-post-scheduler') . '">';
		$html .= '<span class="dashicons dashicons-visibility" aria-hidden="true"></span> ' . sprintf(esc_html__('%d Topics', 'ai-post-scheduler'), $total_topics);
		$html .= '</a>';
		$html .= '<span class="aips-badge aips-badge-neutral" title="' . esc_attr__('Generated Posts', 'ai-post-scheduler') . '">';
		$html .= '<span class="dashicons dashicons-admin-post" aria-hidden="true"></span> ' . sprintf(esc_html__('%d Posts', 'ai-post-scheduler'), $posts_count);
		$html .= '</span>';
		$html .= '</div>';
		$html .= '<div class="cell-meta aips-topic-status-counts">';
		$html .= '<span class="aips-topic-count-pending">' . sprintf(esc_html__('%d pending', 'ai-post-scheduler'), $status_counts['pending']) . '</span> | ';
		$html .= '<span class="aips-topic-count-approved">' . sprintf(esc_html__('%d approved', 'ai-post-scheduler'), $status_counts['approved']) . '</span> | ';
		$html .= '<span class="aips-topic-count-rejected">' . sprintf(esc_html__('%d rejected', 'ai-post-scheduler'), $status_counts['rejected']) . '</span>';
		if ($needs_attention > 0) {
			$html .= ' | <span class="aips-topic-count-needs-attention">' . sprintf(esc_html__('%d needs attention', 'ai-post-scheduler'), $needs_attention) . '</span>';
		}
		$html .= '</div>';
		$html .= '</div>';

		return $html;
	}

	/**
	 * Action buttons column rendering.
	 *
	 * @param object $item Author row object.
	 * @return string
	 */
	protected function column_actions($item) {
		$author_id   = (int) $item->id;
		$author_name = esc_attr($item->name ?? '');
		$topics_url  = add_query_arg(array(
			'page'      => 'aips-automations',
			'tab'       => 'author-topics',
			'author_id' => $author_id,
		), admin_url('admin.php'));

		$html  = '<div class="cell-actions">';
		$html .= '<div class="aips-btn-group aips-btn-group-inline">';
		$html .= '<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-edit-author" data-id="' . $author_id . '" data-author-id="' . $author_id . '" title="' . esc_attr__('Edit Author', 'ai-post-scheduler') . '"><span class="dashicons dashicons-edit" aria-hidden="true"></span> ' . esc_html__('Edit', 'ai-post-scheduler') . '</button>';
		$html .= '<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-generate-topics-now" data-id="' . $author_id . '" data-author-id="' . $author_id . '" data-author-name="' . $author_name . '" title="' . esc_attr__('Generate Topics Now', 'ai-post-scheduler') . '"><span class="dashicons dashicons-update" aria-hidden="true"></span> ' . esc_html__('Generate Topics', 'ai-post-scheduler') . '</button>';
		$html .= '</div>';

		$html .= '<div class="aips-row-action-group">';
		$html .= '<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-row-action-overflow-toggle" aria-haspopup="true" aria-expanded="false" aria-controls="aips-author-actions-' . $author_id . '" title="' . esc_attr__('More actions', 'ai-post-scheduler') . '"><span class="dashicons dashicons-ellipsis"></span><span class="screen-reader-text">' . esc_html__('More actions', 'ai-post-scheduler') . '</span></button>';
		$html .= '<div id="aips-author-actions-' . $author_id . '" class="aips-row-action-menu" hidden>';
		$html .= '<a class="aips-row-action-item" href="' . esc_url($topics_url) . '"><span class="dashicons dashicons-list-view"></span> ' . esc_html__('Manage Topics', 'ai-post-scheduler') . '</a>';
		$html .= '<button type="button" class="aips-row-action-item aips-generate-author-posts-now" data-id="' . $author_id . '" data-author-id="' . $author_id . '" data-author-name="' . $author_name . '"><span class="dashicons dashicons-admin-post"></span> ' . esc_html__('Generate Posts', 'ai-post-scheduler') . '</button>';
		$html .= '<button type="button" class="aips-row-action-item aips-delete-author aips-text-danger" data-id="' . $author_id . '" data-author-id="' . $author_id . '" data-author-name="' . $author_name . '"><span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete Author', 'ai-post-scheduler') . '</button>';
		$html .= '</div>';
		$html .= '</div>';
		$html .= '</div>';

		return $html;
	}

	/**
	 * Render progressive disclosure drawer details for an Author row.
	 *
	 * @param object $item Author row object.
	 * @return string HTML drawer content.
	 */
	public function single_row_details($item) {
		$author_id       = (int) $item->id;
		$author_details  = !empty($item->details) ? json_decode($item->details, true) : array();
		$feedback_stats  = isset($this->all_feedback_stats[$item->id]) ? $this->all_feedback_stats[$item->id] : array('total' => 0, 'approved' => 0, 'rejected' => 0);
		$policy_flags    = (is_array($author_details) && isset($author_details['policy_flags']) && is_array($author_details['policy_flags'])) ? $author_details['policy_flags'] : array();

		$html  = '<div class="aips-drawer-grid" style="display:grid;grid-template-columns:repeat(auto-fit, minmax(220px, 1fr));gap:16px;padding:12px 16px;">';

		// Persona Overview
		$html .= '<div class="aips-drawer-col">';
		$html .= '<div class="aips-drawer-label" style="font-weight:600;font-size:11px;color:var(--aips-gray-500);text-transform:uppercase;letter-spacing:0.5px;margin-bottom:6px;">' . esc_html__('Persona Strategy', 'ai-post-scheduler') . '</div>';
		if (!empty($item->description)) {
			$html .= '<p style="margin:0 0 6px;font-size:13px;color:var(--aips-gray-700);">' . esc_html($item->description) . '</p>';
		}
		if (is_array($author_details) && !empty($author_details['expertise'])) {
			$html .= '<div style="font-size:12px;color:var(--aips-gray-600);"><strong style="color:var(--aips-gray-700);">' . esc_html__('Expertise:', 'ai-post-scheduler') . '</strong> ' . esc_html(is_array($author_details['expertise']) ? implode(', ', $author_details['expertise']) : $author_details['expertise']) . '</div>';
		}
		if (is_array($author_details) && !empty($author_details['tone'])) {
			$html .= '<div style="font-size:12px;color:var(--aips-gray-600);"><strong style="color:var(--aips-gray-700);">' . esc_html__('Tone:', 'ai-post-scheduler') . '</strong> ' . esc_html($author_details['tone']) . '</div>';
		}
		$html .= '</div>';

		// Performance & Quality Stats
		$html .= '<div class="aips-drawer-col">';
		$html .= '<div class="aips-drawer-label" style="font-weight:600;font-size:11px;color:var(--aips-gray-500);text-transform:uppercase;letter-spacing:0.5px;margin-bottom:6px;">' . esc_html__('Quality & Feedback', 'ai-post-scheduler') . '</div>';
		$html .= '<div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:6px;">';
		$html .= '<span class="aips-badge aips-badge-neutral">' . sprintf(esc_html__('%d Approved', 'ai-post-scheduler'), $feedback_stats['approved']) . '</span>';
		$html .= '<span class="aips-badge aips-badge-neutral">' . sprintf(esc_html__('%d Rejected', 'ai-post-scheduler'), $feedback_stats['rejected']) . '</span>';
		if (!empty($policy_flags)) {
			$html .= '<span class="aips-badge aips-badge-warning">' . sprintf(esc_html__('%d Policy Warnings', 'ai-post-scheduler'), count($policy_flags)) . '</span>';
		}
		$html .= '</div>';
		$html .= '</div>';

		$html .= '</div>';

		return $html;
	}

	/**
	 * Default column fallback.
	 *
	 * @param object $item        Author row object.
	 * @param string $column_name Column key.
	 * @return string
	 */
	protected function column_default($item, $column_name) {
		return isset($item->$column_name) ? esc_html($item->$column_name) : '—';
	}
}

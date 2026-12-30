<?php
/**
 * Author Topics List Table Class
 *
 * Implements WordPress WP_List_Table for an Author's Topics management view.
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
 * Class AIPS_Author_Topics_List_Table
 */
class AIPS_Author_Topics_List_Table extends AIPS_List_Table {

	/**
	 * Author ID.
	 *
	 * @var int
	 */
	protected $author_id = 0;

	/**
	 * Author object.
	 *
	 * @var object|null
	 */
	protected $author = null;

	/**
	 * Topics repository instance.
	 *
	 * @var AIPS_Author_Topics_Repository
	 */
	protected $topics_repository;

	/**
	 * Structure repository instance.
	 *
	 * @var AIPS_Article_Structure_Repository
	 */
	protected $structures_repository;

	/**
	 * Article structures mapped by ID.
	 *
	 * @var array<int, string>
	 */
	protected $structure_names = array();

	/**
	 * Status counts.
	 *
	 * @var array<string, int>
	 */
	protected $status_counts = array(
		'pending'         => 0,
		'approved'        => 0,
		'rejected'        => 0,
		'posts_generated' => 0,
		'needs_attention' => 0,
		'all'             => 0,
	);

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $args Configuration arguments.
	 */
	public function __construct($args = array()) {
		$this->author_id = isset($args['author_id']) ? absint($args['author_id']) : (isset($_GET['author_id']) ? absint($_GET['author_id']) : 0);

		parent::__construct(wp_parse_args($args, array(
			'singular'  => 'topic',
			'plural'    => 'topics',
			'page_slug' => 'aips-automations',
			'tab_slug'  => 'author-topics',
		)));

		$this->topics_repository     = new AIPS_Author_Topics_Repository();
		$this->structures_repository = new AIPS_Article_Structure_Repository();

		if ($this->author_id > 0) {
			$authors_repo = new AIPS_Authors_Repository();
			$this->author = $authors_repo->get_by_id($this->author_id);
			$counts       = $this->topics_repository->get_status_counts($this->author_id);
			$this->status_counts['pending']         = isset($counts['pending']) ? (int) $counts['pending'] : 0;
			$this->status_counts['approved']        = isset($counts['approved']) ? (int) $counts['approved'] : 0;
			$this->status_counts['rejected']        = isset($counts['rejected']) ? (int) $counts['rejected'] : 0;
			$this->status_counts['posts_generated'] = isset($counts['posts_generated']) ? (int) $counts['posts_generated'] : 0;
			$this->status_counts['needs_attention'] = isset($counts['needs_attention']) ? (int) $counts['needs_attention'] : 0;
			$this->status_counts['all']             = $this->status_counts['pending'] + $this->status_counts['approved'] + $this->status_counts['rejected'] + $this->status_counts['posts_generated'] + $this->status_counts['needs_attention'];
		}

		// Cache structure names
		$structures = $this->structures_repository->get_all();
		foreach ($structures as $st) {
			$this->structure_names[(int) $st->id] = $st->name;
		}
	}

	/**
	 * Define columns for the Author Topics table.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		$columns = $this->get_all_columns();

		// Status is implied by the tab everywhere except the mixed "All" view.
		if ('all' !== $this->get_current_view()) {
			unset($columns['status']);
		}

		return $columns;
	}

	/**
	 * Every column the table can show (used for Screen Options toggles).
	 *
	 * @return array<string, string>
	 */
	public function get_all_columns() {
		return array(
			'cb'         => '<input type="checkbox" id="aips-topics-select-all" class="aips-select-all-topics" />',
			'topic'      => esc_html__('Topic Title', 'ai-post-scheduler'),
			'status'     => esc_html__('Status', 'ai-post-scheduler'),
			'created_at' => esc_html__('Date Added', 'ai-post-scheduler'),
			'actions'    => esc_html__('Actions', 'ai-post-scheduler'),
		);
	}

	/**
	 * Get the active status tab.
	 *
	 * @return string pending|approved|rejected|posts_generated|needs_attention|all
	 */
	protected function get_current_view() {
		return isset($_GET['topic_status']) ? sanitize_key(wp_unslash($_GET['topic_status'])) : 'pending';
	}

	/**
	 * Define sortable columns.
	 *
	 * @return array<string, array{string, bool}>
	 */
	protected function get_sortable_columns() {
		$sortable = array(
			'topic'      => array('topic', false),
			'created_at' => array('created_at', false),
		);

		if ('all' === $this->get_current_view()) {
			$sortable['status'] = array('status', false);
		}

		return $sortable;
	}

	/**
	 * Define bulk actions.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		$current_view = isset($_GET['topic_status']) ? sanitize_key(wp_unslash($_GET['topic_status'])) : 'pending';

		if ('approved' === $current_view) {
			return array(
				'generate_posts'  => __('Generate Posts', 'ai-post-scheduler'),
				'reject'          => __('Reject Topics', 'ai-post-scheduler'),
				'reject_feedback' => __('Reject with Feedback', 'ai-post-scheduler'),
				'delete'          => __('Delete', 'ai-post-scheduler'),
			);
		}

		if ('rejected' === $current_view) {
			return array(
				'approve'          => __('Approve Topics', 'ai-post-scheduler'),
				'approve_feedback' => __('Approve with Feedback', 'ai-post-scheduler'),
				'delete'           => __('Delete', 'ai-post-scheduler'),
			);
		}

		if ('posts_generated' === $current_view) {
			return array(
				'delete' => __('Delete', 'ai-post-scheduler'),
			);
		}

		if ('needs_attention' === $current_view) {
			return array(
				'approve'          => __('Approve Topics', 'ai-post-scheduler'),
				'approve_feedback' => __('Approve with Feedback', 'ai-post-scheduler'),
				'reject'           => __('Reject Topics', 'ai-post-scheduler'),
				'reject_feedback'  => __('Reject with Feedback', 'ai-post-scheduler'),
				'delete'           => __('Delete', 'ai-post-scheduler'),
			);
		}

		// 'pending' (default) and 'all' views
		return array(
			'approve'          => __('Approve Topics', 'ai-post-scheduler'),
			'approve_feedback' => __('Approve with Feedback', 'ai-post-scheduler'),
			'reject'           => __('Reject Topics', 'ai-post-scheduler'),
			'reject_feedback'  => __('Reject with Feedback', 'ai-post-scheduler'),
			'generate_posts'   => __('Generate Posts', 'ai-post-scheduler'),
			'delete'           => __('Delete', 'ai-post-scheduler'),
		);
	}

	/**
	 * Define status filter views.
	 *
	 * @return array<string, string>
	 */
	protected function get_views() {
		$current_view = isset($_GET['topic_status']) ? sanitize_key(wp_unslash($_GET['topic_status'])) : 'pending';
		$base_url     = add_query_arg(array(
			'page'      => $this->page_slug,
			'tab'       => $this->tab_slug,
			'author_id' => $this->author_id,
		), admin_url('admin.php'));

		$views = array();

		// Pending Review view (default)
		$views['pending'] = sprintf(
			'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
			esc_url(add_query_arg('topic_status', 'pending', $base_url)),
			('pending' === $current_view) ? 'current' : '',
			esc_html__('Pending Review', 'ai-post-scheduler'),
			$this->status_counts['pending']
		);

		// Approved view
		$views['approved'] = sprintf(
			'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
			esc_url(add_query_arg('topic_status', 'approved', $base_url)),
			('approved' === $current_view) ? 'current' : '',
			esc_html__('Approved', 'ai-post-scheduler'),
			$this->status_counts['approved']
		);

		// Rejected view
		$views['rejected'] = sprintf(
			'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
			esc_url(add_query_arg('topic_status', 'rejected', $base_url)),
			('rejected' === $current_view) ? 'current' : '',
			esc_html__('Rejected', 'ai-post-scheduler'),
			$this->status_counts['rejected']
		);

		// Posts Generated view
		$views['posts_generated'] = sprintf(
			'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
			esc_url(add_query_arg('topic_status', 'posts_generated', $base_url)),
			('posts_generated' === $current_view) ? 'current' : '',
			esc_html__('Posts Generated', 'ai-post-scheduler'),
			$this->status_counts['posts_generated']
		);

		// Needs Attention view
		$views['needs_attention'] = sprintf(
			'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
			esc_url(add_query_arg('topic_status', 'needs_attention', $base_url)),
			('needs_attention' === $current_view) ? 'current' : '',
			esc_html__('Needs Attention', 'ai-post-scheduler'),
			$this->status_counts['needs_attention']
		);

		// All view
		$views['all'] = sprintf(
			'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
			esc_url(add_query_arg('topic_status', 'all', $base_url)),
			('all' === $current_view) ? 'current' : '',
			esc_html__('All', 'ai-post-scheduler'),
			$this->status_counts['all']
		);

		return $views;
	}

	/**
	 * Get default primary column.
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'topic';
	}

	/**
	 * Prepare topics data items.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$this->_column_headers = $this->get_column_info();

		if ($this->author_id <= 0) {
			$this->items = array();
			return;
		}

		$status_filter = isset($_GET['topic_status']) ? sanitize_key(wp_unslash($_GET['topic_status'])) : 'pending';

		if ('all' === $status_filter) {
			$topics = $this->topics_repository->get_by_author($this->author_id);
		} else {
			$topics = $this->topics_repository->get_by_author_bucket($this->author_id, $status_filter);
		}

		// Filter by search query if present
		$search = isset($_REQUEST['s']) ? sanitize_text_field(wp_unslash($_REQUEST['s'])) : '';
		if (!empty($search)) {
			$term = strtolower($search);
			$filtered = array();
			foreach ($topics as $topic) {
				$title = strtolower($topic->topic_title ?? '');
				$prompt = strtolower($topic->topic_prompt ?? '');
				if (strpos($title, $term) !== false || strpos($prompt, $term) !== false) {
					$filtered[] = $topic;
				}
			}
			$topics = $filtered;
		}

		// Sorting
		$orderby = isset($_GET['orderby']) ? sanitize_key(wp_unslash($_GET['orderby'])) : 'created_at';
		$order   = isset($_GET['order']) && 'asc' === strtolower(sanitize_key(wp_unslash($_GET['order']))) ? 'asc' : 'desc';

		usort($topics, function($a, $b) use ($orderby, $order) {
			if ('topic' === $orderby) {
				$res = strcasecmp($a->topic_title ?? '', $b->topic_title ?? '');
			} elseif ('status' === $orderby) {
				$res = strcmp($a->status ?? '', $b->status ?? '');
			} else {
				$res = (int) ($a->generated_at ?? 0) <=> (int) ($b->generated_at ?? 0);
			}
			return ('desc' === $order) ? -$res : $res;
		});

		// Dynamic Pagination via Screen Options
		$per_page     = $this->get_per_page(20);
		$current_page = $this->get_pagenum();
		$total_items  = count($topics);

		$this->items = array_slice($topics, ($current_page - 1) * $per_page, $per_page);

		$this->set_pagination_args(array(
			'total_items' => $total_items,
			'per_page'    => $per_page,
			'total_pages' => ceil($total_items / $per_page),
		));
	}

	/**
	 * Checkbox column rendering.
	 *
	 * @param object $item Topic row object.
	 * @return string
	 */
	protected function column_cb($item) {
		return sprintf(
			'<input type="checkbox" name="topic_ids[]" value="%d" class="aips-topic-checkbox" aria-label="%s" />',
			absint($item->id),
			esc_attr(sprintf(__('Select %s', 'ai-post-scheduler'), $item->topic_title))
		);
	}

	/**
	 * Topic title column with expandable prompt detail and row actions.
	 *
	 * @param object $item Topic row object.
	 * @return string
	 */
	protected function column_topic($item) {
		$topic_id = (int) $item->id;
		$title    = esc_html($item->topic_title ?? '');
		$prompt   = !empty($item->topic_prompt) ? esc_html($item->topic_prompt) : '';

		$html  = '<div class="topic-title-cell" data-topic-id="' . $topic_id . '">';
		$html .= '<div class="cell-primary" style="display:flex;align-items:center;gap:6px;">';
		$html .= '<button type="button" class="aips-btn-icon aips-row-expand-toggle" aria-expanded="false" aria-controls="aips-details-' . $topic_id . '" aria-label="' . esc_attr__('Toggle topic details', 'ai-post-scheduler') . '" title="' . esc_attr__('Expand details', 'ai-post-scheduler') . '"><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></button>';
		$html .= '<strong class="aips-topic-text">' . $title . '</strong>';
		$html .= '</div>';

		// Editable container (hidden by default, revealed when editing)
		$html .= '<div class="aips-topic-edit-form" id="topic-edit-' . $topic_id . '">';
		$html .= '<input type="text" class="aips-form-input aips-topic-edit-input" value="' . esc_attr($item->topic_title ?? '') . '" />';
		$html .= '<button type="button" class="aips-btn aips-btn-sm aips-btn-primary aips-save-topic" data-topic-id="' . $topic_id . '">' . esc_html__('Save', 'ai-post-scheduler') . '</button> ';
		$html .= '<button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-cancel-edit-topic" data-topic-id="' . $topic_id . '">' . esc_html__('Cancel', 'ai-post-scheduler') . '</button>';
		$html .= '</div>';

		// WordPress native row actions
		$status  = $item->status ?? 'pending';
		$actions = array();

		// Pending topics already expose Approve/Reject as buttons; rejected and
		// needs_attention topics get an Approve link, and approved / needs_attention
		// topics get a Reject link.
		if ('rejected' === $status || 'needs_attention' === $status) {
			$actions['approve'] = sprintf('<a href="#" class="aips-approve-topic" data-topic-id="%d">%s</a>', $topic_id, esc_html__('Approve', 'ai-post-scheduler'));
		}
		if ('rejected' !== $status && 'pending' !== $status && 'posts_generated' !== $status) {
			$actions['reject'] = sprintf('<a href="#" class="aips-reject-topic" data-topic-id="%d">%s</a>', $topic_id, esc_html__('Reject', 'ai-post-scheduler'));
		}

		// Generation only works from approved topics.
		if ('approved' === $status) {
			$actions['generate_post'] = sprintf('<a href="#" class="aips-generate-post-now" data-topic-id="%d">%s</a>', $topic_id, esc_html__('Generate Post', 'ai-post-scheduler'));
		}
		$actions['edit']          = sprintf('<a href="#" class="aips-edit-topic" data-topic-id="%d">%s</a>', $topic_id, esc_html__('Quick Edit', 'ai-post-scheduler'));
		$actions['delete']        = sprintf('<a href="#" class="aips-delete-topic aips-link-danger" data-topic-id="%d">%s</a>', $topic_id, esc_html__('Delete', 'ai-post-scheduler'));

		$html .= $this->row_actions($actions);
		$html .= '</div>';

		return $html;
	}

	/**
	 * Add a scoped class so author-topic layout CSS doesn't affect other tables.
	 *
	 * @return string[]
	 */
	protected function get_table_classes() {
		$classes   = parent::get_table_classes();
		$classes[] = 'aips-author-topics-table';
		return $classes;
	}

	/**
	 * Status column rendering.
	 *
	 * @param object $item Topic row object.
	 * @return string
	 */
	protected function column_status($item) {
		$status = $item->status ?? 'pending';
		switch ($status) {
			case 'approved':
				return $this->render_status_badge(__('Approved', 'ai-post-scheduler'), 'success', 'dashicons-yes');
			case 'rejected':
				return $this->render_status_badge(__('Rejected', 'ai-post-scheduler'), 'neutral', 'dashicons-dismiss');
			case 'posts_generated':
				return $this->render_status_badge(__('Post Generated', 'ai-post-scheduler'), 'info', 'dashicons-admin-post');
			case 'needs_attention':
				return $this->render_status_badge(__('Needs Attention', 'ai-post-scheduler'), 'error', 'dashicons-warning');
			case 'pending':
			default:
				return $this->render_status_badge(__('Pending Review', 'ai-post-scheduler'), 'warning', 'dashicons-clock');
		}
	}

	/**
	 * Date created column rendering.
	 *
	 * @param object $item Topic row object.
	 * @return string
	 */
	protected function column_created_at($item) {
		if (!empty($item->generated_at)) {
			$date = date_i18n(get_option('date_format'), (int) $item->generated_at);
			return '<span class="cell-meta">' . esc_html($date) . '</span>';
		}
		return '<span class="cell-meta">—</span>';
	}

	/**
	 * Action buttons column rendering.
	 *
	 * @param object $item Topic row object.
	 * @return string
	 */
	protected function column_actions($item) {
		$topic_id = (int) $item->id;
		$status   = $item->status ?? 'pending';

		$html = '<div class="cell-actions">';

		if ('approved' !== $status && 'posts_generated' !== $status) {
			$html .= '<button type="button" class="aips-btn aips-btn-sm aips-btn-success aips-approve-topic" data-topic-id="' . $topic_id . '" title="' . esc_attr__('Approve Topic', 'ai-post-scheduler') . '"><span class="dashicons dashicons-yes" aria-hidden="true"></span> ' . esc_html__('Approve', 'ai-post-scheduler') . '</button>';
		}

		if ('rejected' !== $status && 'posts_generated' !== $status) {
			$html .= '<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-reject-topic" data-topic-id="' . $topic_id . '" title="' . esc_attr__('Reject Topic', 'ai-post-scheduler') . '"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span> ' . esc_html__('Reject', 'ai-post-scheduler') . '</button>';
		}

		if ('approved' === $status) {
			$html .= '<button type="button" class="aips-btn aips-btn-sm aips-btn-primary aips-generate-post-now" data-topic-id="' . $topic_id . '" title="' . esc_attr__('Generate Post From Topic', 'ai-post-scheduler') . '"><span class="dashicons dashicons-admin-post" aria-hidden="true"></span> ' . esc_html__('Generate Post', 'ai-post-scheduler') . '</button>';
		}

		$html .= '<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-edit-topic" data-topic-id="' . $topic_id . '" title="' . esc_attr__('Edit Topic Title', 'ai-post-scheduler') . '"><span class="dashicons dashicons-edit" aria-hidden="true"></span></button>';
		$html .= '<button type="button" class="aips-btn aips-btn-sm aips-btn-danger aips-delete-topic" data-topic-id="' . $topic_id . '" title="' . esc_attr__('Delete Topic', 'ai-post-scheduler') . '"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>';
		$html .= '</div>';

		return $html;
	}

	/**
	 * Render progressive disclosure drawer details for a Topic row.
	 *
	 * @param object $item Topic row object.
	 * @return string HTML drawer content.
	 */
	public function single_row_details($item) {
		$structure_id = (int) ($item->article_structure_id ?? 0);
		$prompt       = !empty($item->topic_prompt) ? $item->topic_prompt : '';

		$html  = '<div class="aips-drawer-grid" style="display:grid;grid-template-columns:repeat(auto-fit, minmax(240px, 1fr));gap:16px;padding:12px 16px;">';

		// Prompt Details
		$html .= '<div class="aips-drawer-col" style="grid-column:1 / -1;">';
		$html .= '<div class="aips-drawer-label" style="font-weight:600;font-size:11px;color:var(--aips-gray-500);text-transform:uppercase;letter-spacing:0.5px;margin-bottom:6px;">' . esc_html__('Generation Prompt & Directive', 'ai-post-scheduler') . '</div>';
		if (!empty($prompt)) {
			$html .= '<div style="background:var(--aips-gray-50);border:1px solid var(--aips-gray-200);border-radius:4px;padding:10px 12px;font-size:12px;color:var(--aips-gray-800);line-height:1.5;white-space:pre-wrap;">' . esc_html($prompt) . '</div>';
		} else {
			$html .= '<span class="aips-muted" style="font-size:12px;">' . esc_html__('No custom generation prompt specified.', 'ai-post-scheduler') . '</span>';
		}
		$html .= '</div>';

		// Metadata Breakdown
		$html .= '<div class="aips-drawer-col">';
		$html .= '<div class="aips-drawer-label" style="font-weight:600;font-size:11px;color:var(--aips-gray-500);text-transform:uppercase;letter-spacing:0.5px;margin-bottom:6px;">' . esc_html__('Topic Details', 'ai-post-scheduler') . '</div>';
		if ($structure_id > 0 && isset($this->structure_names[$structure_id])) {
			$html .= '<div style="font-size:12px;color:var(--aips-gray-600);margin-bottom:4px;"><strong style="color:var(--aips-gray-700);">' . esc_html__('Structure:', 'ai-post-scheduler') . '</strong> ' . esc_html($this->structure_names[$structure_id]) . '</div>';
		}
		if (!empty($item->generated_at)) {
			$html .= '<div style="font-size:12px;color:var(--aips-gray-600);margin-bottom:4px;"><strong style="color:var(--aips-gray-700);">' . esc_html__('Created:', 'ai-post-scheduler') . '</strong> ' . esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), (int) $item->generated_at)) . '</div>';
		}
		if (!empty($item->attempts)) {
			$html .= '<div style="font-size:12px;color:var(--aips-gray-600);margin-bottom:4px;"><strong style="color:var(--aips-gray-700);">' . esc_html__('Failed Attempts:', 'ai-post-scheduler') . '</strong> ' . esc_html((string) (int) $item->attempts) . '</div>';
		}
		if (!empty($item->last_error)) {
			$html .= '<div style="font-size:12px;color:var(--aips-error);margin-bottom:4px;"><strong>' . esc_html__('Last Error:', 'ai-post-scheduler') . '</strong> ' . esc_html($item->last_error) . '</div>';
		}
		$html .= '</div>';

		$html .= '</div>';

		return $html;
	}

	/**
	 * Default column fallback.
	 *
	 * @param object $item        Topic row object.
	 * @param string $column_name Column key.
	 * @return string
	 */
	protected function column_default($item, $column_name) {
		return isset($item->$column_name) ? esc_html($item->$column_name) : '—';
	}
}

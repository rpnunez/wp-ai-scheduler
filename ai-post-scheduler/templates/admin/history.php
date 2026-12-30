<?php
if (!defined('ABSPATH')) {
    exit;
}

// This template is included by AIPS_History_Page::render() which passes
// $history_renderer, $history, $stats and the active filters. Ensure default variables are set.
$current_page  = isset($current_page) ? absint($current_page) : (isset($_GET['paged']) ? absint($_GET['paged']) : 1);
$status_filter = isset($status_filter) ? $status_filter : (isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : '');
$search_query  = isset($search_query) ? $search_query : (isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '');
$domain_filter = isset($domain_filter) ? $domain_filter : (isset($_GET['domain']) ? sanitize_key(wp_unslash($_GET['domain'])) : '');
$actor_filter = isset($actor_filter) ? $actor_filter : (isset($_GET['actor']) ? sanitize_key(wp_unslash($_GET['actor'])) : '');
$post_type_filter = isset($post_type_filter) ? $post_type_filter : (isset($_GET['post_type']) ? sanitize_key(wp_unslash($_GET['post_type'])) : '');
$selectable_post_types = isset($selectable_post_types) ? $selectable_post_types : AIPS_Utilities::get_selectable_post_types();
$correlation_filter = isset($correlation_id) ? $correlation_id : (isset($_GET['correlation_id']) ? sanitize_text_field(wp_unslash($_GET['correlation_id'])) : '');
$date_from = isset($date_from) ? $date_from : (isset($_GET['date_from']) ? sanitize_text_field(wp_unslash($_GET['date_from'])) : '');
$date_to = isset($date_to) ? $date_to : (isset($_GET['date_to']) ? sanitize_text_field(wp_unslash($_GET['date_to'])) : '');

$items       = array();
$total_items = 0;

$history = isset($history) ? $history : array();

if (is_object($history)) {
    if ($history instanceof ArrayAccess) {
        $items       = isset($history['items']) ? $history['items'] : array();
        $total_items = isset($history['total']) ? (int) $history['total'] : 0;
    } elseif (method_exists($history, 'get_history')) {
        $history     = $history->get_history(array('fields' => 'list'));
        $history     = is_array($history) ? $history : array();
        if (isset($history_renderer) && !empty($history['items'])) {
            $history_renderer->prepare_items_for_display($history['items']);
        }
        $items       = isset($history['items']) ? $history['items'] : array();
        $total_items = isset($history['total']) ? (int) $history['total'] : 0;
    } else {
        $history = array();
    }
} elseif (is_array($history)) {
    $items       = isset($history['items']) ? $history['items'] : array();
    $total_items = isset($history['total']) ? (int) $history['total'] : 0;
} else {
    $history = array();
}

$summary_items = array();
$total_estimated = is_array($history) && !empty($history['total_estimated']);
if ($total_items > 0) {
	$summary_items[] = array('label' => __('Logged Sessions', 'ai-post-scheduler'), 'value' => $total_estimated ? $total_items . '+' : $total_items, 'type' => 'neutral', 'icon' => 'dashicons-backup');
}

$is_embedded = !empty($is_embedded) || !empty($is_campaign_detail);
$page_context = AIPS_Admin_Page_Context::resolve(
	'aips-history',
	null,
	null,
	array('summary_items' => $summary_items)
);
?>
<?php if ($is_embedded) : ?>
<div class="aips-history-page aips-history-embedded"><div class="aips-page-container">
<?php else : ?>
<?php AIPS_Admin_UI_Primitives::render_wrap_open('aips-history-page'); ?>
<?php endif; ?>
    <?php if (!empty($campaign_id)) : ?>
        <input type="hidden" id="aips-history-campaign-id" value="<?php echo esc_attr((int) $campaign_id); ?>">
    <?php endif; ?>
        <?php if (!$is_embedded): ?>
        <!-- Page Header -->
        <?php AIPS_Admin_UI_Primitives::render_page_header($page_context); ?>
        <?php endif; ?>

        <?php
        $has_active_filter = !empty($status_filter) || !empty($search_query) || !empty($domain_filter) || !empty($actor_filter) || !empty($post_type_filter) || !empty($correlation_filter) || !empty($date_from) || !empty($date_to);
        $show_panel        = $total_items > 0 || $has_active_filter;
        ?>
        <?php if ($show_panel): ?>
        <div class="aips-content-panel">
            <div class="aips-history-overview" aria-label="<?php esc_attr_e('History overview', 'ai-post-scheduler'); ?>">
                <button type="button" class="aips-history-metric aips-history-metric-filter" data-domain="generation_runs" title="<?php esc_attr_e('Post generation runs. Background work is counted separately.', 'ai-post-scheduler'); ?>">
                    <span class="aips-history-metric-value" id="aips-stat-total"><?php echo esc_html((int) ($stats['total'] ?? 0)); ?></span>
                    <span class="aips-history-metric-label">
                        <?php esc_html_e('Generation runs', 'ai-post-scheduler'); ?>
                        <span class="aips-history-metric-sub">
                            <span id="aips-stat-failed"><?php echo esc_html((int) ($stats['failed'] ?? 0)); ?></span> <?php esc_html_e('failed', 'ai-post-scheduler'); ?>
                            &middot;
                            <span id="aips-stat-processing"><?php echo esc_html((int) ($stats['processing'] ?? 0)); ?></span> <?php esc_html_e('in progress', 'ai-post-scheduler'); ?>
                            &middot;
                            <span id="aips-stat-stalled"><?php echo esc_html((int) ($stats['stalled'] ?? 0)); ?></span> <?php esc_html_e('stalled', 'ai-post-scheduler'); ?>
                        </span>
                    </span>
                </button>
                <?php
                $runs_24h      = (int) ($stats['runs_24h'] ?? 0);
                $runs_prev_24h = (int) ($stats['runs_prev_24h'] ?? 0);
                $runs_delta    = $runs_24h - $runs_prev_24h;
                $top_failure   = isset($stats['top_failure']) && is_array($stats['top_failure']) ? $stats['top_failure'] : null;
                ?>
                <div class="aips-history-metric">
                    <span class="aips-history-metric-value" id="aips-stat-runs-24h"><?php echo esc_html($runs_24h); ?></span>
                    <span class="aips-history-metric-label">
                        <?php esc_html_e('Runs, last 24h', 'ai-post-scheduler'); ?>
                        <span class="aips-history-metric-sub" id="aips-stat-runs-24h-trend"><?php
                            /* translators: %d: number of runs in the previous 24 hours */
                            echo esc_html(sprintf(__('%1$s vs %2$d previous 24h', 'ai-post-scheduler'), ($runs_delta > 0 ? '+' : '') . $runs_delta, $runs_prev_24h));
                        ?></span>
                    </span>
                </div>
                <button type="button" class="aips-history-metric aips-history-metric-filter" data-status="failed" data-domain="generation_runs" title="<?php esc_attr_e('Most common failure reason across generation runs in the last 7 days. Click to list failed runs.', 'ai-post-scheduler'); ?>">
                    <span class="aips-history-metric-value" id="aips-stat-top-failure-count"><?php echo esc_html($top_failure ? (int) $top_failure['count'] : 0); ?></span>
                    <span class="aips-history-metric-label">
                        <?php esc_html_e('Top failure, 7 days', 'ai-post-scheduler'); ?>
                        <span class="aips-history-metric-sub aips-history-metric-reason" id="aips-stat-top-failure-reason"><?php echo esc_html($top_failure ? $top_failure['reason'] : __('No failures', 'ai-post-scheduler')); ?></span>
                    </span>
                </button>
                <div class="aips-history-metric">
                    <span class="aips-history-metric-value" id="aips-stat-success-rate"><?php echo esc_html(number_format_i18n((float) ($stats['success_rate'] ?? 0), 1)); ?>%</span>
                    <span class="aips-history-metric-label"><?php esc_html_e('Run success rate', 'ai-post-scheduler'); ?></span>
                </div>
                <button type="button" class="aips-history-metric aips-history-metric-filter" data-domain="background_jobs" title="<?php esc_attr_e('Content indexing, embeddings, bulk slices, source fetches and other background work. Not included in the run figures.', 'ai-post-scheduler'); ?>">
                    <span class="aips-history-metric-value" id="aips-stat-jobs"><?php echo esc_html((int) ($stats['jobs']['total'] ?? 0)); ?></span>
                    <span class="aips-history-metric-label">
                        <?php esc_html_e('Background jobs', 'ai-post-scheduler'); ?>
                        <span class="aips-history-metric-sub">
                            <span id="aips-stat-jobs-failed"><?php echo esc_html((int) ($stats['jobs']['failed'] ?? 0)); ?></span> <?php esc_html_e('failed', 'ai-post-scheduler'); ?>
                            &middot;
                            <span id="aips-stat-jobs-stalled"><?php echo esc_html((int) ($stats['jobs']['stalled'] ?? 0)); ?></span> <?php esc_html_e('stalled', 'ai-post-scheduler'); ?>
                        </span>
                    </span>
                </button>
            </div>
            <!-- Filter Bar -->
            <div class="aips-filter-bar aips-history-filter-bar">
                <div class="aips-history-filter-row">
                    <div class="aips-history-filter-selects">
                    <select id="aips-filter-status" class="aips-form-select" aria-label="<?php esc_attr_e('Status', 'ai-post-scheduler'); ?>">
                        <option value=""><?php esc_html_e('All Statuses', 'ai-post-scheduler'); ?></option>
                        <option value="completed" <?php selected($status_filter, 'completed'); ?>><?php esc_html_e('Completed', 'ai-post-scheduler'); ?></option>
                        <option value="failed" <?php selected($status_filter, 'failed'); ?>><?php esc_html_e('Failed', 'ai-post-scheduler'); ?></option>
                        <option value="processing" <?php selected($status_filter, 'processing'); ?>><?php esc_html_e('Processing', 'ai-post-scheduler'); ?></option>
                        <option value="stalled" <?php selected($status_filter, 'stalled'); ?>><?php esc_html_e('Stalled', 'ai-post-scheduler'); ?></option>
                        <option value="partial" <?php selected($status_filter, 'partial'); ?>><?php esc_html_e('Partial', 'ai-post-scheduler'); ?></option>
                        <option value="terminated" <?php selected($status_filter, 'terminated'); ?>><?php esc_html_e('Terminated', 'ai-post-scheduler'); ?></option>
                    </select>
                    <select id="aips-filter-domain" class="aips-form-select" aria-label="<?php esc_attr_e('Domain', 'ai-post-scheduler'); ?>">
                        <option value=""><?php esc_html_e('All Domains', 'ai-post-scheduler'); ?></option>
                        <option value="generation_runs" <?php selected($domain_filter, 'generation_runs'); ?>><?php esc_html_e('Generation runs', 'ai-post-scheduler'); ?></option>
                        <option value="background_jobs" <?php selected($domain_filter, 'background_jobs'); ?>><?php esc_html_e('Background jobs', 'ai-post-scheduler'); ?></option>
                        <option value="post_generation" <?php selected($domain_filter, 'post_generation'); ?>>Post Generation</option>
                        <option value="content_indexing" <?php selected($domain_filter, 'content_indexing'); ?>>Content Indexing</option>
                        <option value="author_topics" <?php selected($domain_filter, 'author_topics'); ?>>Author Topics</option>
                        <option value="research" <?php selected($domain_filter, 'research'); ?>>Research</option>
                        <option value="sources" <?php selected($domain_filter, 'sources'); ?>>Sources</option>
                        <option value="embeddings" <?php selected($domain_filter, 'embeddings'); ?>>Embeddings</option>
                        <option value="internal_links" <?php selected($domain_filter, 'internal_links'); ?>>Internal Links</option>
                        <option value="batch_jobs" <?php selected($domain_filter, 'batch_jobs'); ?>>Batch Jobs</option>
                        <option value="post_review" <?php selected($domain_filter, 'post_review'); ?>><?php esc_html_e('Post Review', 'ai-post-scheduler'); ?></option>
                    </select>
                    <select id="aips-filter-actor" class="aips-form-select" aria-label="<?php esc_attr_e('Actor', 'ai-post-scheduler'); ?>">
                        <option value=""><?php esc_html_e('All Actors', 'ai-post-scheduler'); ?></option>
                        <option value="system" <?php selected($actor_filter, 'system'); ?>>System</option>
                        <option value="admin" <?php selected($actor_filter, 'admin'); ?>>Admin</option>
                    </select>
                    <select id="aips-filter-post-type" class="aips-form-select" aria-label="<?php esc_attr_e('Post type', 'ai-post-scheduler'); ?>">
                        <option value=""><?php esc_html_e('All Post Types', 'ai-post-scheduler'); ?></option>
                        <?php foreach ($selectable_post_types as $post_type_key => $post_type_info): ?>
                        <option value="<?php echo esc_attr($post_type_key); ?>" <?php selected($post_type_filter, $post_type_key); ?>>
                            <?php echo esc_html($post_type_info['label']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    </div>
                    <div class="aips-history-filter-search">
                    <label class="screen-reader-text" for="aips-history-search-input"><?php esc_html_e('Search History:', 'ai-post-scheduler'); ?></label>
                    <input type="search" id="aips-history-search-input" class="aips-form-input" placeholder="<?php esc_attr_e('Search history...', 'ai-post-scheduler'); ?>" value="<?php echo esc_attr($search_query); ?>">
                    <input type="text" id="aips-filter-correlation" class="aips-form-input" placeholder="<?php esc_attr_e('Correlation ID', 'ai-post-scheduler'); ?>" aria-label="<?php esc_attr_e('Correlation ID', 'ai-post-scheduler'); ?>" value="<?php echo esc_attr($correlation_filter); ?>">
                    </div>
                </div>
                <div class="aips-history-filter-row aips-history-filter-row-dates">
                    <div class="aips-date-range-group">
                        <label class="screen-reader-text" for="aips-filter-date-from"><?php esc_html_e('Logged after', 'ai-post-scheduler'); ?></label>
                        <input type="date" id="aips-filter-date-from" class="aips-form-input" aria-label="<?php esc_attr_e('Logged after', 'ai-post-scheduler'); ?>" value="<?php echo esc_attr($date_from); ?>">
                        <span class="aips-date-range-sep" aria-hidden="true">&ndash;</span>
                        <label class="screen-reader-text" for="aips-filter-date-to"><?php esc_html_e('Logged before', 'ai-post-scheduler'); ?></label>
                        <input type="date" id="aips-filter-date-to" class="aips-form-input" aria-label="<?php esc_attr_e('Logged before', 'ai-post-scheduler'); ?>" value="<?php echo esc_attr($date_to); ?>">
                    </div>
                    <div class="aips-history-quick-dates" role="group" aria-label="<?php esc_attr_e('Date range', 'ai-post-scheduler'); ?>">
                        <button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-history-quick-date" data-days="0"><?php esc_html_e('Today', 'ai-post-scheduler'); ?></button>
                        <button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-history-quick-date" data-days="7"><?php esc_html_e('7 days', 'ai-post-scheduler'); ?></button>
                        <button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-history-quick-date" data-days="30"><?php esc_html_e('30 days', 'ai-post-scheduler'); ?></button>
                    </div>
                    <button class="aips-btn aips-btn-sm aips-btn-primary aips-history-filter-apply" id="aips-filter-btn"><span class="dashicons dashicons-filter" aria-hidden="true"></span><?php esc_html_e('Filter', 'ai-post-scheduler'); ?></button>
                </div>
                <div id="aips-history-filter-chips" class="aips-history-filter-chips" aria-live="polite"></div>
            </div>

            <!-- Toolbar (bulk actions) -->
            <div class="aips-panel-toolbar">
                <div class="aips-toolbar-left aips-btn-group aips-btn-group-inline">
                    <button class="aips-btn aips-btn-sm aips-btn-danger aips-btn-danger-solid" id="aips-delete-selected-btn" disabled>
                        <span class="dashicons dashicons-trash" aria-hidden="true"></span>
                        <?php esc_html_e('Delete', 'ai-post-scheduler'); ?>
                    </button>
                    <button class="aips-btn aips-btn-sm aips-btn-secondary" id="aips-reload-history-btn">
                        <span class="dashicons dashicons-update" aria-hidden="true"></span>
                        <?php esc_html_e('Reload', 'ai-post-scheduler'); ?>
                    </button>
                    <button class="aips-btn aips-btn-sm aips-btn-secondary" id="aips-export-history-btn">
                        <span class="dashicons dashicons-download" aria-hidden="true"></span>
                        <?php esc_html_e('Export CSV', 'ai-post-scheduler'); ?>
                    </button>
                    <button class="aips-btn aips-btn-sm aips-btn-warning-outline" id="aips-clear-processing-btn" style="<?php echo empty($stats['processing']) && empty($stats['stalled']) ? 'display: none;' : ''; ?>" title="<?php esc_attr_e('Close in-progress runs that are shown as Stalled', 'ai-post-scheduler'); ?>">
                        <span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
                        <?php esc_html_e('Clear In-Progress', 'ai-post-scheduler'); ?>
                    </button>
                </div>
                <div class="aips-toolbar-right aips-history-pagination-cell">
                    <div id="aips-history-pagination-wrap">
                        <?php if (isset($history_renderer)): ?>
                            <?php $history_renderer->render_pagination_html($history, $status_filter, $search_query); ?>
                        <?php elseif ($total_items > 0): ?>
                            <span class="aips-history-pagination-info"><?php printf($total_estimated ? esc_html__('%d+ items', 'ai-post-scheduler') : esc_html__('%d items', 'ai-post-scheduler'), $total_items); ?></span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="aips-history-main-column">
                    <!-- History Containers Table -->
                    <div class="aips-panel-body no-padding">
                        <table class="aips-table aips-history-table">
                            <thead>
                                <tr>
                                    <td id="cb" class="manage-column column-cb check-column">
                                        <label class="screen-reader-text" for="aips-cb-select-all"><?php esc_html_e('Select All', 'ai-post-scheduler'); ?></label>
                                        <input id="aips-cb-select-all" type="checkbox">
                                    </td>
                                    <th class="column-title"><?php esc_html_e('Run', 'ai-post-scheduler'); ?></th>
                                    <th class="column-post-type"><?php esc_html_e('Type', 'ai-post-scheduler'); ?></th>
                                    <th class="column-status"><?php esc_html_e('Result', 'ai-post-scheduler'); ?></th>
                                    <th class="column-type"><?php esc_html_e('Activity', 'ai-post-scheduler'); ?></th>
                                    <th class="column-date"><?php esc_html_e('Logged', 'ai-post-scheduler'); ?></th>
                                </tr>
                            </thead>
                            <tbody id="aips-history-tbody">
                                <?php if (!empty($items)): ?>
                                    <?php echo isset($history_renderer) ? $history_renderer->render_table_rows_html($items, $status_filter, isset($history['group_max_rows']) ? (int) $history['group_max_rows'] : 0, true) : ''; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" style="text-align:center;padding:40px;">
                                            <span class="dashicons dashicons-search" style="font-size:32px;color:#ccc;vertical-align:middle;margin-right:8px;" aria-hidden="true"></span>
                                            <?php esc_html_e('No history containers match your current filters.', 'ai-post-scheduler'); ?>
                                            <?php if ($has_active_filter): ?>
                                                <br><br>
                                                <button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-clear-history-search-btn">
                                                    <span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
                                                    <?php esc_html_e('Clear Filters', 'ai-post-scheduler'); ?>
                                                </button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>

                        </table>

                        <!-- No Search Results State (client-side live filter) -->
                        <div id="aips-history-search-no-results" class="aips-empty-state" style="display: none; padding: 60px 20px;">
                            <div class="dashicons dashicons-search aips-empty-state-icon" aria-hidden="true"></div>
                            <h3 class="aips-empty-state-title"><?php esc_html_e('No History Found', 'ai-post-scheduler'); ?></h3>
                            <p class="aips-empty-state-description"><?php esc_html_e('No history containers match your search criteria. Try a different search term or filter.', 'ai-post-scheduler'); ?></p>
                            <div class="aips-empty-state-actions">
                                <button type="button" class="aips-btn aips-btn-primary aips-clear-history-search-btn">
                                    <span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
                                    <?php esc_html_e('Clear Search', 'ai-post-scheduler'); ?>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
        </div><!-- .aips-content-panel -->

        <?php else: ?>
        <div class="aips-content-panel">
            <div class="aips-panel-body">
                <div class="aips-empty-state">
                    <div class="dashicons dashicons-backup aips-empty-state-icon" aria-hidden="true"></div>
                    <h3 class="aips-empty-state-title"><?php esc_html_e('No History Yet', 'ai-post-scheduler'); ?></h3>
                    <p class="aips-empty-state-description"><?php esc_html_e('Generation history containers will appear here once you start creating AI-powered content.', 'ai-post-scheduler'); ?></p>
                </div>
            </div>
        </div>
        <?php endif; ?>

    <?php if ($is_embedded) : ?>
    </div></div>
    <?php else : ?>
    <?php AIPS_Admin_UI_Primitives::render_wrap_close(); ?>
    <?php endif; ?>

<!-- History Logs Modal -->
<div id="aips-history-logs-modal" class="aips-modal aips-history-drawer" style="display: none;">
    <div class="aips-modal-content aips-history-drawer-panel" role="dialog" aria-modal="true" aria-labelledby="aips-history-logs-modal-title">
        <div class="aips-modal-header">
            <div class="aips-history-modal-header-main">
                <h3 class="aips-modal-title" id="aips-history-logs-modal-title"><?php esc_html_e('History Details', 'ai-post-scheduler'); ?></h3>
                <div id="aips-history-logs-modal-actions" class="aips-history-modal-header-links"></div>
            </div>
            <div class="aips-history-modal-header-side">
                <div class="aips-history-modal-header-tools">
                    <div id="aips-history-logs-modal-status"></div>
                    <button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e('Close modal', 'ai-post-scheduler'); ?>">&times;</button>
                </div>
            </div>
        </div>
        <div class="aips-modal-body aips-modal-content-body" style="white-space: normal;">
            <p><?php esc_html_e('Preparing plain-language summary and technical logs...', 'ai-post-scheduler'); ?></p>
        </div>
    </div>
</div>

<?php include AIPS_PLUGIN_DIR . 'templates/partials/view-session-modal.php'; ?>

<!-- =====================================================================
     AIPS.Templates HTML blocks for admin-history.js
     These <script type="text/html"> elements are read by AIPS.Templates.render()
     and AIPS.Templates.renderRaw(). They are never executed as JavaScript.
     ===================================================================== -->

<!-- Template: generic loading message inside the logs modal -->
<script type="text/html" id="aips-tmpl-history-loading-msg">
	<p>{{text}}</p>
</script>

<!-- Template: error notice shown when the AJAX request fails -->
<script type="text/html" id="aips-tmpl-history-error-msg">
	<p class="notice notice-error">{{message}}</p>
</script>

<!-- Template: tbody loading placeholder row (shown while reloading the table) -->
<script type="text/html" id="aips-tmpl-history-tbody-loading">
	<tr><td colspan="5" style="text-align:center;padding:20px;">{{text}}</td></tr>
</script>

<!-- Template: tbody empty-state row (no containers match current filters) -->
<script type="text/html" id="aips-tmpl-history-tbody-empty">
	<tr>
		<td colspan="5" style="text-align:center;padding:40px;">
			<span class="dashicons dashicons-search" style="font-size:32px;color:#ccc;vertical-align:middle;margin-right:8px;" aria-hidden="true"></span>
			{{message}}
		</td>
	</tr>
</script>

<!-- Template: container summary section wrapper; {{rows}} is injected raw -->
<script type="text/html" id="aips-tmpl-history-modal-summary">
	<div class="aips-history-modal-summary">
		<table class="aips-table" style="width:100%;margin-bottom:20px;"><tbody>{{rows}}</tbody></table>
	</div>
</script>

<!-- Template: a plain label/value summary row (values are auto-escaped by render()) -->
<script type="text/html" id="aips-tmpl-history-summary-row">
	<tr><th>{{label}}</th><td>{{value}}</td></tr>
</script>

<!-- Template: summary row that shows the status badge; use renderRaw() with pre-escaped values -->
<script type="text/html" id="aips-tmpl-history-summary-status-row">
	<tr><th>{{label}}</th><td><span class="aips-badge {{statusClass}}">{{status}}</span></td></tr>
</script>

<!-- Template: summary row for an error message with error colouring -->
<script type="text/html" id="aips-tmpl-history-summary-error-row">
	<tr><th>{{label}}</th><td style="color:#d63638;">{{message}}</td></tr>
</script>

<!-- Template: log-entries section heading with item count badge; use renderRaw() -->
<script type="text/html" id="aips-tmpl-history-logs-heading">
	<h3>{{heading}} <span class="aips-badge aips-badge-neutral">{{count}}</span></h3>
</script>

<!-- Template: "no log entries" paragraph shown when the container has no logs -->
<script type="text/html" id="aips-tmpl-history-no-logs">
	<p>{{message}}</p>
</script>

<!-- Template: logs table shell; {{colTimestamp}} etc. are pre-escaped, {{rows}} is raw HTML -->
<script type="text/html" id="aips-tmpl-history-logs-table">
	<table class="aips-table aips-history-logs-table" style="width:100%;">
		<thead>
			<tr>
				<th style="width:180px;">{{colTimestamp}}</th>
				<th style="width:140px;">{{colType}}</th>
				<th>{{colDetails}}</th>
			</tr>
		</thead>
		<tbody>{{rows}}</tbody>
	</table>
</script>

<!-- Template: a single log table row; {{detailsHtml}} is raw, all others are pre-escaped -->
<script type="text/html" id="aips-tmpl-history-log-row">
	<tr data-type-ids="{{typeIds}}">
		<td class="aips-history-log-timestamp" style="white-space:nowrap;font-size:12px;vertical-align:middle;">{{timestamp}}</td>
		<td class="aips-history-log-type-cell" style="vertical-align:middle;"><span class="aips-badge {{typeClass}}">{{typeLabel}}</span></td>
		<td>{{detailsHtml}}</td>
	</tr>
</script>

<!-- Template: the main message paragraph inside a log-row details cell -->
<script type="text/html" id="aips-tmpl-history-log-message">
	<p style="margin:0 0 6px;">{{message}}</p>
</script>

<!-- Template: collapsible extra-details block inside a log row; use render() for auto-escaping -->
<script type="text/html" id="aips-tmpl-history-log-detail-block">
	<button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-log-toggle" data-target="#{{rowId}}" style="font-size:11px;">{{showLabel}}</button>
	<button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-log-copy" data-target="#{{rowId}}" style="font-size:11px;margin-left:4px;">{{copyLabel}}</button>
	<div id="{{rowId}}" style="display:none;margin-top:8px;">
		<pre style="max-height:200px;overflow:auto;white-space:pre-wrap;font-size:11px;background:#f6f7f7;padding:8px;border-radius:4px;">{{details}}</pre>
	</div>
</script>

<!-- Template: log type filter toolbar shown above the log entries table -->
<script type="text/html" id="aips-tmpl-history-log-type-filter">
	<div class="aips-log-type-filter" style="margin-bottom:12px;display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
		<span style="font-size:12px;color:#666;margin-right:4px;">{{filterLabel}}</span>
		{{buttons}}
	</div>
</script>

<!-- Template: a single log type filter button; use renderRaw() -->
<script type="text/html" id="aips-tmpl-history-log-type-btn">
	<button type="button" class="aips-btn aips-btn-sm {{activeClass}} aips-log-type-filter-btn" data-type-id="{{typeId}}" style="font-size:11px;">{{label}} <span class="aips-badge aips-badge-neutral" style="font-size:10px;margin-left:3px;">{{count}}</span></button>
</script>

<!-- Template: summary row showing the post link; use renderRaw() with pre-escaped values -->
<script type="text/html" id="aips-tmpl-history-summary-post-row">
	<tr><th>{{label}}</th><td><a href="{{url}}" target="_blank" rel="noopener noreferrer">{{postId}}</a> &mdash; <a href="{{editUrl}}" target="_blank" rel="noopener noreferrer">{{editLabel}}</a></td></tr>
</script>

<!-- Template: summary row for duration display -->
<script type="text/html" id="aips-tmpl-history-summary-duration-row">
	<tr><th>{{label}}</th><td>{{value}}</td></tr>
</script>

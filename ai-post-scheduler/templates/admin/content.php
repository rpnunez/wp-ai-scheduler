<?php
/**
 * Content Admin Template
 *
 * Container for the Content admin page with four tab panels:
 *
 * Tab 1: Generated Posts     - @see templates/admin/tab-generated-posts.php
 * Tab 2: Partial Generations - @see templates/admin/tab-partial-generations.php
 * Tab 3: Pending Review      - @see templates/admin/tab-pending-review.php
 * Tab 4: Content Indexer     - @see templates/admin/content-indexer.php
 * Tab 5: Link Report         - @see templates/admin/link-report.php
 * Tab 6: Broken Links        - @see templates/admin/broken-links.php
 * Tab 7: Link Rules          - @see templates/admin/link-rules.php
 * Tab 8: Redirects           - @see templates/admin/redirects.php
 *
 * @package AI_Post_Scheduler
 * @since 2.0.0
 */

if (!defined('ABSPATH')) {
	exit;
}

/** @var AIPS_Generated_Posts_Controller $controller */

$active_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'aips-generated-posts';
$valid_tabs = array(
	'aips-generated-posts',
	'aips-partial-generations',
	'aips-pending-review',
	'aips-content-indexer',
	'aips-link-report',
	'aips-broken-links',
	'aips-link-rules',
	'aips-redirects',
	'aips-silos',
	'aips-content-clusters',
	'aips-content-cannibalization',
	'aips-monetized-posts',
);

if ('content-indexer' === $active_tab || 'indexer' === $active_tab || 'embeddings' === $active_tab) {
	$active_tab = 'aips-content-indexer';
} elseif ('link-report' === $active_tab || 'links' === $active_tab) {
	$active_tab = 'aips-link-report';
} elseif ('broken-links' === $active_tab || 'broken' === $active_tab) {
	$active_tab = 'aips-broken-links';
} elseif ('link-rules' === $active_tab || 'rules' === $active_tab) {
	$active_tab = 'aips-link-rules';
} elseif ('redirects' === $active_tab) {
	$active_tab = 'aips-redirects';
} elseif ('silos' === $active_tab || 'silo' === $active_tab) {
	$active_tab = 'aips-silos';
} elseif ('partial-generations' === $active_tab || 'partial' === $active_tab) {
	$active_tab = 'aips-partial-generations';
} elseif ('pending-review' === $active_tab || 'pending' === $active_tab) {
	$active_tab = 'aips-pending-review';
} elseif ('clusters' === $active_tab || 'post-clusters' === $active_tab || 'content-clusters' === $active_tab) {
	$active_tab = 'aips-content-clusters';
} elseif ('cannibalization' === $active_tab || 'content-cannibalization' === $active_tab) {
	$active_tab = 'aips-content-cannibalization';
} elseif ('monetized-posts' === $active_tab || 'monetized' === $active_tab) {
	$active_tab = 'aips-monetized-posts';
} elseif (!in_array($active_tab, $valid_tabs, true)) {
	$active_tab = 'aips-generated-posts';
}

$rail_items = array(
	array(
		'key'         => 'aips-generated-posts',
		'label'       => __('Generated Posts', 'ai-post-scheduler'),
		'icon'        => 'dashicons-admin-post',
		'description' => __('Published & drafted articles', 'ai-post-scheduler'),
		'url'         => admin_url('admin.php?page=aips-generated-posts&tab=aips-generated-posts'),
		'active'      => ($active_tab === 'aips-generated-posts'),
	),
	array(
		'key'         => 'aips-partial-generations',
		'label'       => __('Partial Generations', 'ai-post-scheduler'),
		'icon'        => 'dashicons-warning',
		'description' => __('Incomplete runs & recovery', 'ai-post-scheduler'),
		'url'         => admin_url('admin.php?page=aips-generated-posts&tab=aips-partial-generations'),
		'active'      => ($active_tab === 'aips-partial-generations'),
	),
	array(
		'key'         => 'aips-pending-review',
		'label'       => __('Pending Review', 'ai-post-scheduler'),
		'icon'        => 'dashicons-visibility',
		'description' => __('Drafts awaiting human review', 'ai-post-scheduler'),
		'url'         => admin_url('admin.php?page=aips-generated-posts&tab=aips-pending-review'),
		'active'      => ($active_tab === 'aips-pending-review'),
	),
	array(
		'key'         => 'aips-content-indexer',
		'label'       => __('Content Indexer', 'ai-post-scheduler'),
		'icon'        => 'dashicons-database',
		'description' => __('Vectors & semantic embeddings', 'ai-post-scheduler'),
		'url'         => admin_url('admin.php?page=aips-generated-posts&tab=aips-content-indexer'),
		'active'      => ($active_tab === 'aips-content-indexer'),
	),
	array(
		'key'         => 'aips-link-report',
		'label'       => __('Link Report', 'ai-post-scheduler'),
		'icon'        => 'dashicons-admin-links',
		'description' => __('Internal links, orphans & broken links', 'ai-post-scheduler'),
		'url'         => admin_url('admin.php?page=aips-generated-posts&tab=aips-link-report'),
		'active'      => ($active_tab === 'aips-link-report'),
	),
	array(
		'key'         => 'aips-broken-links',
		'label'       => __('Broken Links', 'ai-post-scheduler'),
		'icon'        => 'dashicons-editor-unlink',
		'description' => __('Internal links to pages that no longer exist', 'ai-post-scheduler'),
		'url'         => admin_url('admin.php?page=aips-generated-posts&tab=aips-broken-links'),
		'active'      => ($active_tab === 'aips-broken-links'),
	),
	array(
		'key'         => 'aips-link-rules',
		'label'       => __('Link Rules', 'ai-post-scheduler'),
		'icon'        => 'dashicons-tag',
		'description' => __('Always link a keyword to a post', 'ai-post-scheduler'),
		'url'         => admin_url('admin.php?page=aips-generated-posts&tab=aips-link-rules'),
		'active'      => ($active_tab === 'aips-link-rules'),
	),
	array(
		'key'         => 'aips-redirects',
		'label'       => __('Redirects', 'ai-post-scheduler'),
		'icon'        => 'dashicons-randomize',
		'description' => __('Redirects created by AI Post Scheduler', 'ai-post-scheduler'),
		'url'         => admin_url('admin.php?page=aips-generated-posts&tab=aips-redirects'),
		'active'      => ($active_tab === 'aips-redirects'),
	),
	array(
		'key'         => 'aips-silos',
		'label'       => __('Silos', 'ai-post-scheduler'),
		'icon'        => 'dashicons-index-card',
		'description' => __('Pillars & their articles', 'ai-post-scheduler'),
		'active'      => ($active_tab === 'aips-silos'),
	),
	array(
		'key'         => 'aips-content-clusters',
		'label'       => __('Topic Clusters', 'ai-post-scheduler'),
		'icon'        => 'dashicons-networking',
		'description' => __('Topic clusters & gap ideas', 'ai-post-scheduler'),
		'url'         => admin_url('admin.php?page=aips-generated-posts&tab=aips-content-clusters'),
		'active'      => ($active_tab === 'aips-content-clusters'),
	),
	array(
		'key'         => 'aips-content-cannibalization',
		'label'       => __('Cannibalization Shield', 'ai-post-scheduler'),
		'icon'        => 'dashicons-shield',
		'description' => __('Semantic duplicate & overlap audit', 'ai-post-scheduler'),
		'url'         => admin_url('admin.php?page=aips-generated-posts&tab=aips-content-cannibalization'),
		'active'      => ($active_tab === 'aips-content-cannibalization'),
	),
	array(
		'key'         => 'aips-monetized-posts',
		'label'       => __('Monetized Posts', 'ai-post-scheduler'),
		'icon'        => 'dashicons-money-alt',
		'description' => __('Posts with active affiliate links', 'ai-post-scheduler'),
		'url'         => admin_url('admin.php?page=aips-generated-posts&tab=aips-monetized-posts'),
		'active'      => ($active_tab === 'aips-monetized-posts'),
	),
);

$summary_items = array();
if ('aips-generated-posts' === $active_tab && isset($history['total'])) {
	$summary_items[] = array('label' => __('Generated Posts', 'ai-post-scheduler'), 'value' => (int) $history['total'], 'type' => 'neutral', 'icon' => 'dashicons-admin-post');
} elseif ('aips-partial-generations' === $active_tab && isset($partial_generations['total'])) {
	$p_cnt = (int) $partial_generations['total'];
	$summary_items[] = array('label' => __('Incomplete Runs', 'ai-post-scheduler'), 'value' => $p_cnt, 'type' => $p_cnt > 0 ? 'warning' : 'success', 'icon' => 'dashicons-warning');
} elseif ('aips-pending-review' === $active_tab && isset($review_table) && $review_table instanceof AIPS_Pending_Review_List_Table) {
	$d_cnt = (int) $review_table->get_total_items();
	$summary_items[] = array('label' => __('Pending Approval', 'ai-post-scheduler'), 'value' => $d_cnt, 'type' => $d_cnt > 0 ? 'warning' : 'neutral', 'icon' => 'dashicons-visibility');
}

$page_context = AIPS_Admin_Page_Context::resolve(
	'aips-generated-posts',
	$active_tab,
	null,
	array('summary_items' => $summary_items)
);
?>

<?php AIPS_Admin_UI_Primitives::render_wrap_open('aips-content-wrap'); ?>
		<!-- Page Header -->
		<?php AIPS_Admin_UI_Primitives::render_page_header($page_context); ?>

		<!-- Vertical Sidebar Rail Layout -->
		<div class="aips-rail-layout">
			<?php
			AIPS_Admin_UI_Primitives::render_rail(array(
				'aria_label' => __('Content Navigation', 'ai-post-scheduler'),
				'items'      => $rail_items,
			));
			?>

			<main class="aips-rail-main">
				<!-- Tab 1: Generated Posts -->
				<div id="aips-generated-posts-tab" class="aips-tab-content<?php echo $active_tab === 'aips-generated-posts' ? ' active' : ''; ?>" role="tabpanel" aria-hidden="<?php echo $active_tab === 'aips-generated-posts' ? 'false' : 'true'; ?>" <?php echo $active_tab === 'aips-generated-posts' ? '' : 'hidden'; ?>>
					<div class="aips-content-panel">
						<?php include AIPS_PLUGIN_DIR . 'templates/admin/tab-generated-posts.php'; ?>
					</div>
				</div>

				<!-- Tab 2: Partial Generations -->
				<div id="aips-partial-generations-tab" class="aips-tab-content<?php echo $active_tab === 'aips-partial-generations' ? ' active' : ''; ?>" role="tabpanel" aria-hidden="<?php echo $active_tab === 'aips-partial-generations' ? 'false' : 'true'; ?>" <?php echo $active_tab === 'aips-partial-generations' ? '' : 'hidden'; ?>>
					<div class="aips-content-panel">
						<?php include AIPS_PLUGIN_DIR . 'templates/admin/tab-partial-generations.php'; ?>
					</div>
				</div>

				<!-- Tab 3: Pending Review -->
				<div id="aips-pending-review-tab" class="aips-tab-content<?php echo $active_tab === 'aips-pending-review' ? ' active' : ''; ?>" role="tabpanel" aria-hidden="<?php echo $active_tab === 'aips-pending-review' ? 'false' : 'true'; ?>" <?php echo $active_tab === 'aips-pending-review' ? '' : 'hidden'; ?>>
					<div class="aips-content-panel">
						<?php include AIPS_PLUGIN_DIR . 'templates/admin/tab-pending-review.php'; ?>
					</div>
				</div>

				<!-- Tab 4: Content Indexer -->
				<div id="aips-content-indexer-tab" class="aips-tab-content<?php echo $active_tab === 'aips-content-indexer' ? ' active' : ''; ?>" role="tabpanel" aria-hidden="<?php echo $active_tab === 'aips-content-indexer' ? 'false' : 'true'; ?>" <?php echo $active_tab === 'aips-content-indexer' ? '' : 'hidden'; ?>>
					<?php
					AIPS_Admin_Menu_Helper::safe_render(function() {
						$indexer_controller = new AIPS_Content_Indexer_Controller();
						extract($indexer_controller->get_intelligence_hub_view_data());
						include AIPS_PLUGIN_DIR . 'templates/admin/content-intelligence.php';
					}, __('Content Indexer', 'ai-post-scheduler'), true);
					?>
				</div>

				<!-- Tab: Link Report -->
				<div id="aips-link-report-tab" class="aips-tab-content<?php echo $active_tab === 'aips-link-report' ? ' active' : ''; ?>" role="tabpanel" aria-hidden="<?php echo $active_tab === 'aips-link-report' ? 'false' : 'true'; ?>" <?php echo $active_tab === 'aips-link-report' ? '' : 'hidden'; ?>>
					<?php
					AIPS_Admin_Menu_Helper::safe_render(function() {
						$link_report_controller = new AIPS_Link_Report_Controller();
						extract($link_report_controller->get_view_data());
						include AIPS_PLUGIN_DIR . 'templates/admin/link-report.php';
					}, __('Link Report', 'ai-post-scheduler'), true);
					?>
				</div>

				<!-- Tab: Broken Links -->
				<div id="aips-broken-links-tab" class="aips-tab-content<?php echo $active_tab === 'aips-broken-links' ? ' active' : ''; ?>" role="tabpanel" aria-hidden="<?php echo $active_tab === 'aips-broken-links' ? 'false' : 'true'; ?>" <?php echo $active_tab === 'aips-broken-links' ? '' : 'hidden'; ?>>
					<?php
					AIPS_Admin_Menu_Helper::safe_render(function() {
						$broken_links_controller = new AIPS_Broken_Links_Controller();
						extract($broken_links_controller->get_view_data());
						include AIPS_PLUGIN_DIR . 'templates/admin/broken-links.php';
					}, __('Broken Links', 'ai-post-scheduler'), true);
					?>
				</div>

				<!-- Tab: Link Rules -->
				<div id="aips-link-rules-tab" class="aips-tab-content<?php echo $active_tab === 'aips-link-rules' ? ' active' : ''; ?>" role="tabpanel" aria-hidden="<?php echo $active_tab === 'aips-link-rules' ? 'false' : 'true'; ?>" <?php echo $active_tab === 'aips-link-rules' ? '' : 'hidden'; ?>>
					<?php
					AIPS_Admin_Menu_Helper::safe_render(function() {
						$link_rules_controller = new AIPS_Link_Rules_Controller();
						extract($link_rules_controller->get_view_data());
						include AIPS_PLUGIN_DIR . 'templates/admin/link-rules.php';
					}, __('Link Rules', 'ai-post-scheduler'), true);
					?>
				</div>

				<!-- Tab: Redirects -->
				<div id="aips-redirects-tab" class="aips-tab-content<?php echo $active_tab === 'aips-redirects' ? ' active' : ''; ?>" role="tabpanel" aria-hidden="<?php echo $active_tab === 'aips-redirects' ? 'false' : 'true'; ?>" <?php echo $active_tab === 'aips-redirects' ? '' : 'hidden'; ?>>
					<?php
					AIPS_Admin_Menu_Helper::safe_render(function() {
						$redirects_controller = new AIPS_Redirects_Controller();
						extract($redirects_controller->get_view_data());
						include AIPS_PLUGIN_DIR . 'templates/admin/redirects.php';
					}, __('Redirects', 'ai-post-scheduler'), true);
					?>
				</div>

				<!-- Tab: Silos -->
				<div id="aips-silos-tab" class="aips-tab-content<?php echo $active_tab === 'aips-silos' ? ' active' : ''; ?>" role="tabpanel" aria-hidden="<?php echo $active_tab === 'aips-silos' ? 'false' : 'true'; ?>" <?php echo $active_tab === 'aips-silos' ? '' : 'hidden'; ?>>
					<?php
					AIPS_Admin_Menu_Helper::safe_render(function() {
						$silos_controller = new AIPS_Silos_Controller();
						extract($silos_controller->get_view_data());
						include AIPS_PLUGIN_DIR . 'templates/admin/silos.php';
					}, __('Silos', 'ai-post-scheduler'), true);
					?>
				</div>

				<!-- Tab 5: Topic Clusters -->
				<div id="aips-content-clusters-tab" class="aips-tab-content<?php echo $active_tab === 'aips-content-clusters' ? ' active' : ''; ?>" role="tabpanel" aria-hidden="<?php echo $active_tab === 'aips-content-clusters' ? 'false' : 'true'; ?>" <?php echo $active_tab === 'aips-content-clusters' ? '' : 'hidden'; ?>>
					<?php
					AIPS_Admin_Menu_Helper::safe_render(function() {
						$indexer_controller = new AIPS_Content_Indexer_Controller();
						extract($indexer_controller->get_clusters_view_data());
						include AIPS_PLUGIN_DIR . 'templates/admin/content-intelligence-clusters.php';
					}, __('Topic Clusters', 'ai-post-scheduler'), true);
					?>
				</div>

				<!-- Tab 6: Cannibalization Shield -->
				<div id="aips-content-cannibalization-tab" class="aips-tab-content<?php echo $active_tab === 'aips-content-cannibalization' ? ' active' : ''; ?>" role="tabpanel" aria-hidden="<?php echo $active_tab === 'aips-content-cannibalization' ? 'false' : 'true'; ?>" <?php echo $active_tab === 'aips-content-cannibalization' ? '' : 'hidden'; ?>>
					<?php
					AIPS_Admin_Menu_Helper::safe_render(function() {
						$indexer_controller = new AIPS_Content_Indexer_Controller();
						extract($indexer_controller->get_cannibalization_view_data());
						$consolidation_controller = new AIPS_Consolidation_Controller();
						extract($consolidation_controller->get_view_data());
						include AIPS_PLUGIN_DIR . 'templates/admin/content-intelligence-cannibalization.php';
					}, __('Cannibalization Shield', 'ai-post-scheduler'), true);
					?>
				</div>

				<!-- Tab: Monetized Posts -->
				<div id="aips-monetized-posts-tab" class="aips-tab-content<?php echo $active_tab === 'aips-monetized-posts' ? ' active' : ''; ?>" role="tabpanel" aria-hidden="<?php echo $active_tab === 'aips-monetized-posts' ? 'false' : 'true'; ?>" <?php echo $active_tab === 'aips-monetized-posts' ? '' : 'hidden'; ?>>
					<div class="aips-content-panel">
						<?php include AIPS_PLUGIN_DIR . 'templates/admin/tab-monetized-posts.php'; ?>
					</div>
				</div>
			</main>
		</div><!-- /.aips-rail-layout -->
	</div>
<?php AIPS_Admin_UI_Primitives::render_wrap_close(); ?>

<?php
// Include the Post Preview modal partial
include AIPS_PLUGIN_DIR . 'templates/partials/post-preview-modal.php';

// Include the View Session modal partial
include AIPS_PLUGIN_DIR . 'templates/partials/view-session-modal.php';

// Include the AI Edit modal partial
include AIPS_PLUGIN_DIR . 'templates/partials/ai-edit-modal.php';
?>

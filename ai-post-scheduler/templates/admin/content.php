<?php
/**
 * Content Admin Template
 *
 * Page header plus the active tab. Section links load the page again, so the
 * other tabs are not rendered.
 *
 * @see AIPS_Generated_Posts_Controller::render_tab_content()
 *
 * @package AI_Post_Scheduler
 * @since 2.0.0
 */

if (!defined('ABSPATH')) {
	exit;
}

/** @var AIPS_Generated_Posts_Controller $controller */
/** @var string $active_tab */
/** @var array<string, mixed> $tab_data */

$summary_items = array();
if ('aips-generated-posts' === $active_tab && isset($tab_data['history']['total'])) {
	$summary_items[] = array('label' => __('Generated Posts', 'ai-post-scheduler'), 'value' => (int) $tab_data['history']['total'], 'type' => 'neutral', 'icon' => 'dashicons-admin-post');
} elseif ('aips-partial-generations' === $active_tab && isset($tab_data['partial_generations']['total'])) {
	$p_cnt = (int) $tab_data['partial_generations']['total'];
	$summary_items[] = array('label' => __('Incomplete Runs', 'ai-post-scheduler'), 'value' => $p_cnt, 'type' => $p_cnt > 0 ? 'warning' : 'success', 'icon' => 'dashicons-warning');
} elseif ('aips-pending-review' === $active_tab && isset($tab_data['review_table']) && $tab_data['review_table'] instanceof AIPS_Pending_Review_List_Table) {
	$d_cnt = (int) $tab_data['review_table']->get_total_items();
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

			<main class="aips-hub-main">
				<div id="<?php echo esc_attr($active_tab); ?>-tab" class="aips-tab-content active" role="tabpanel" aria-hidden="false">
					<?php $controller->render_tab_content($active_tab, $tab_data); ?>
				</div>
			</main>
<?php AIPS_Admin_UI_Primitives::render_wrap_close(); ?>

<?php
// Include the Post Preview modal partial
include AIPS_PLUGIN_DIR . 'templates/partials/post-preview-modal.php';

// Include the View Session modal partial
include AIPS_PLUGIN_DIR . 'templates/partials/view-session-modal.php';

// Include the AI Edit modal partial
include AIPS_PLUGIN_DIR . 'templates/partials/ai-edit-modal.php';
?>

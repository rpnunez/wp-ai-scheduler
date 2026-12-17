<?php
/**
 * Automations Admin Template (Vertical Sidebar Rail Layout)
 *
 * @package AI_Post_Scheduler
 * @since 3.7.0
 */

if (!defined('ABSPATH')) {
	exit;
}

/** @var AIPS_Automations_Controller $automations_controller */
/** @var string $active_tab */
/** @var array<string, array{label:string, icon:string, description?:string, special?:bool}> $tabs */
/** @var array<int, array<string, mixed>> $tab_actions */

$rail_items = array();
foreach ($tabs as $tab_key => $tab) {
	$rail_items[] = array(
		'key'         => $tab_key,
		'label'       => $tab['label'],
		'icon'        => $tab['icon'],
		'description' => isset($tab['description']) ? $tab['description'] : '',
		'url'         => $automations_controller->get_tab_url($tab_key),
		'active'      => ($active_tab === $tab_key),
		'special'     => !empty($tab['special']),
		'is_child'    => !empty($tab['is_child']),
	);
}
?>
<?php AIPS_Admin_UI_Primitives::render_wrap_open('aips-automations-wrap'); ?>

		<!-- Page Header -->
		<?php
		if (isset($page_context) && $page_context instanceof AIPS_Admin_Page_Context) {
			AIPS_Admin_UI_Primitives::render_page_header($page_context);
		} else {
			AIPS_Admin_UI_Primitives::render_page_header(array(
				'title'       => __('Automations', 'ai-post-scheduler'),
				'icon'        => 'dashicons-rest-api',
				'description' => __('Orchestrate generation schedules, goal-based campaigns, authors, data sources, monetization, and SEO linking.', 'ai-post-scheduler'),
				'actions'     => !empty($tab_actions) ? $tab_actions : array(),
			));
		}
		?>

		<!-- Vertical Sidebar Rail Layout -->
		<div class="aips-rail-layout">
			<?php
			AIPS_Admin_UI_Primitives::render_rail(array(
				'aria_label' => __('Automations Navigation', 'ai-post-scheduler'),
				'items'      => $rail_items,
			));
			?>

			<main class="aips-rail-main">
				<div class="aips-automations-stage">
					<?php $automations_controller->render_tab_content($active_tab); ?>
				</div>
			</main>
		</div>
	</div>
<?php AIPS_Admin_UI_Primitives::render_wrap_close(); ?>

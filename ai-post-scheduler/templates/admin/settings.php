<?php
/**
 * Settings Admin Template (Vertical Sidebar Rail Layout)
 *
 * @package AI_Post_Scheduler
 * @since   3.7.0
 */

if (!defined('ABSPATH')) {
	exit;
}

$active_settings_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'settings-general';
$tab_aliases         = array(
	'general'          => 'settings-general',
	'engine'                => 'settings-ai',
	'settings-engine'       => 'settings-ai',
	'ai'                    => 'settings-ai',
	'ai-models'             => 'settings-ai-models',
	'models'                => 'settings-ai-models',
	'embeddings'            => 'settings-embeddings',
	'indexing'         => 'settings-embeddings',
	'ai-assistance'    => 'settings-ai-assistance',
	'assistance'       => 'settings-ai-assistance',
	'linking'          => 'settings-linking',
	'internal-linking' => 'settings-linking',
	'monetization'     => 'settings-monetization',
	'affiliate'        => 'settings-monetization',
	'feedback'         => 'settings-feedback',
	'topics'           => 'settings-feedback',
	'deduplication'    => 'settings-feedback',
	'notifications'    => 'settings-notifications',
	'resilience'       => 'settings-resilience',
	'limits'           => 'settings-resilience',
	'content-strategy' => 'settings-content-strategy',
	'strategy'         => 'settings-content-strategy',
	'cache'            => 'settings-cache',
	'performance'      => 'settings-cache',
	'api-keys'         => 'settings-api-keys',
	'api'              => 'settings-api-keys',
	'keys'             => 'settings-api-keys',
	'integrations'          => 'settings-api-keys',
	'aips_api_keys_section' => 'settings-api-keys',
	'developers'       => 'settings-developers',
	'dev'              => 'settings-developers',
	'debug'            => 'settings-developers',
);
if (isset($tab_aliases[$active_settings_tab])) {
	$active_settings_tab = $tab_aliases[$active_settings_tab];
}

$registry            = AIPS_Settings_Registry::instance();
$all_tabs            = $registry->get_tabs();
if (!isset($all_tabs[$active_settings_tab])) {
	$active_settings_tab = 'settings-general';
}

$settings_rail_items = array();
foreach ($all_tabs as $tab_key => $tab_data) {
	$settings_rail_items[] = array(
		'key'         => $tab_key,
		'label'       => $tab_data['label'],
		'icon'        => $tab_data['icon'],
		'description' => $tab_data['description'],
		'url'         => admin_url('admin.php?page=aips-settings&tab=' . $tab_key),
		'active'      => ($active_settings_tab === $tab_key),
	);
}

$page_context = AIPS_Admin_Page_Context::resolve(
	'aips-settings',
	$active_settings_tab
);
?>
<?php AIPS_Admin_UI_Primitives::render_wrap_open('aips-settings-wrap'); ?>
		<?php AIPS_Admin_UI_Primitives::render_page_header($page_context); ?>

		<!-- Vertical Sidebar Rail Layout -->
		<div class="aips-rail-layout">
			<?php
			AIPS_Admin_UI_Primitives::render_rail(array(
				'id'         => 'aips-settings-tab-nav',
				'aria_label' => __('Settings Navigation', 'ai-post-scheduler'),
				'items'      => $settings_rail_items,
			));
			?>

			<!-- Main Stage Area -->
			<main class="aips-rail-main">
				<!-- Cross-Tab Settings Search Bar -->
				<div class="aips-settings-search-bar" role="search">
					<span class="dashicons dashicons-search aips-settings-search-icon" aria-hidden="true"></span>
					<input
						type="search"
						id="aips-settings-search-input"
						class="aips-settings-search-input"
						role="combobox"
						aria-expanded="false"
						aria-controls="aips-settings-search-results"
						aria-autocomplete="list"
						placeholder="<?php esc_attr_e('Search all settings… (e.g. retry, tokens, GSC, timeout, cache)', 'ai-post-scheduler'); ?>"
						aria-label="<?php esc_attr_e('Search settings across all tabs', 'ai-post-scheduler'); ?>"
						autocomplete="off"
					>
					<button type="button" id="aips-settings-search-clear" class="aips-settings-search-clear aips-hidden" aria-label="<?php esc_attr_e('Clear search', 'ai-post-scheduler'); ?>">
						<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
					</button>
					<div id="aips-settings-search-results" class="aips-settings-search-results aips-hidden" role="listbox" aria-label="<?php esc_attr_e('Matching settings', 'ai-post-scheduler'); ?>"></div>
				</div>

				<div class="aips-content-panel">
					<div class="aips-panel-body aips-settings-panel-body">
						<form method="post" action="options.php" id="aips-settings-form" data-aips-async="true">
							<input type="hidden" name="active_tab" id="aips_active_tab" value="<?php echo esc_attr($active_settings_tab); ?>">
							<?php settings_fields('aips_settings'); ?>

							<?php
							foreach ($all_tabs as $tab_key => $tab_data) :
								$is_active = ($active_settings_tab === $tab_key);
								$sections  = $registry->get_sections_by_tab($tab_key);
							?>
								<!-- <?php echo esc_html($tab_data['label']); ?> Tab -->
								<div id="<?php echo esc_attr($tab_key); ?>-tab" class="aips-tab-content<?php echo $is_active ? ' active' : ''; ?>" data-tab-key="<?php echo esc_attr($tab_key); ?>" data-tab-label="<?php echo esc_attr($tab_data['label']); ?>" role="tabpanel" aria-hidden="<?php echo $is_active ? 'false' : 'true'; ?>" <?php echo $is_active ? '' : 'hidden'; ?>>
									<?php if (!empty($tab_data['description'])) : ?>
										<p class="description aips-settings-tab-intro"><?php echo esc_html($tab_data['description']); ?></p>
									<?php endif; ?>

									<?php
									foreach ($sections as $section_id => $section_data) :
										$table_attr = '';
										if ('aips_cache_section' === $section_id) {
											$table_attr = ' id="aips-cache-settings-table"';
										} elseif ('aips_database_retention_section' === $section_id) {
											$table_attr = ' id="aips-database-retention-settings-table"';
										}
									?>
										<div class="aips-settings-section-card" id="<?php echo esc_attr($section_id); ?>_card" data-section-title="<?php echo esc_attr($section_data['title']); ?>">
											<h3 class="aips-settings-card-title"><?php echo esc_html($section_data['title']); ?></h3>
											<?php if (!empty($section_data['description'])) : ?>
												<p class="aips-settings-section-desc"><?php echo esc_html($section_data['description']); ?></p>
											<?php endif; ?>
											<table class="form-table" role="presentation"<?php echo $table_attr; ?>>
												<?php do_settings_fields('aips-settings', $section_id); ?>
											</table>
										</div>
									<?php endforeach; ?>
								</div>
							<?php endforeach; ?>

							<!-- Sticky Save Action Bar -->
							<div class="aips-settings-sticky-bar" id="aips-settings-sticky-bar">
								<div class="aips-settings-sticky-left">
									<span class="aips-settings-dirty-indicator" id="aips-settings-dirty-status" aria-live="polite">
										<span class="aips-status-dot" aria-hidden="true"></span>
										<span class="aips-status-text"><?php esc_html_e('All changes saved', 'ai-post-scheduler'); ?></span>
									</span>
									<button type="button" id="aips-reset-tab-btn" class="button aips-btn aips-btn-ghost aips-btn-sm">
										<span class="dashicons dashicons-image-rotate" aria-hidden="true"></span>
										<?php esc_html_e('Reset Tab to Defaults', 'ai-post-scheduler'); ?>
									</button>
								</div>
								<div class="aips-settings-sticky-right">
									<span class="aips-shortcut-hint" aria-hidden="true"><?php esc_html_e('Ctrl/⌘ + S', 'ai-post-scheduler'); ?></span>
									<button type="submit" id="aips-save-settings-btn" class="button button-primary aips-btn aips-btn-primary">
										<?php esc_html_e('Save Settings', 'ai-post-scheduler'); ?>
									</button>
								</div>
							</div>
						</form>
					</div>
				</div>
			</main>
		</div>

<?php AIPS_Admin_UI_Primitives::render_wrap_close(); ?>

<?php include AIPS_PLUGIN_DIR . 'templates/partials/ai-assistance.php'; ?>

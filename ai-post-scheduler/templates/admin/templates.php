<?php
/**
 * Templates partial template for Studio.
 *
 * @package AI_Post_Scheduler
 */

if (!defined('ABSPATH')) {
    exit;
}
?>
<?php if (get_option('aips_subject_upgrade_failed')) : ?>
	<div class="notice notice-error inline"><p><?php esc_html_e('The subject upgrade could not finish. Check the database upgrade log. WordPress will retry the upgrade.', 'ai-post-scheduler'); ?></p></div>
<?php endif; ?>
<?php
$failed_prompts = (array) get_option(AIPS_Subject_Repository::FAILED_PROMPTS_OPTION, array());
$blocked_names  = array();
foreach ((array) $templates as $failed_candidate) {
	// The notice clears itself once the title prompt has been corrected.
	if (in_array((int) $failed_candidate->id, $failed_prompts['aips_templates'] ?? array(), true)
		&& AIPS_Subject_Run::circular('', (string) $failed_candidate->title_prompt)) {
		$blocked_names[] = $failed_candidate->name;
	}
}
?>
<?php if ($blocked_names) : ?>
	<div class="notice notice-error inline"><p><?php
		/* translators: 1: list of template names, 2: old variable, 3: new variable */
		echo esc_html(sprintf(__('These templates cannot generate posts until you replace %2$s with %3$s in their title prompt: %1$s', 'ai-post-scheduler'), implode(', ', $blocked_names), '{{topic}}', '{{subject}}'));
	?></p></div>
<?php endif; ?>
        <?php if (!empty($templates)):
            $templates_class = new AIPS_Templates();
            $campaigns_repo = AIPS_Campaigns_Repository::instance();
            $campaign_options = $campaigns_repo->get_campaign_filter_options();
            $campaign_map = array();
            foreach ($campaign_options as $campaign_option) {
                $campaign_map[(int) $campaign_option->id] = $campaign_option;
            }
            $template_campaign_map = $campaigns_repo->get_template_campaign_mappings();
            $category_name_map = array();
            if (!empty($categories) && is_array($categories)) {
                foreach ($categories as $category) {
                    $category_name_map[(int) $category->term_id] = $category->name;
                }
            }

            // Pre-fetch stats to avoid N+1 queries
            $all_generated_counts = AIPS_History_Analytics_Repository::instance()->get_all_template_stats();
            $all_pending_stats = $templates_class->get_all_pending_stats();
        ?>
        <!-- Content Panel with Filter Bar -->
        <div class="aips-content-panel">
            <!-- Filter Bar -->
            <div class="aips-filter-bar">
                <div class="aips-filter-left">
                    <?php if (!empty($campaign_options)): ?>
                    <label class="screen-reader-text" for="aips-template-filter-campaign"><?php esc_html_e('Filter by Campaign:', 'ai-post-scheduler'); ?></label>
                    <select id="aips-template-filter-campaign" class="aips-form-select">
                        <option value=""><?php esc_html_e('All Campaigns', 'ai-post-scheduler'); ?></option>
                        <?php foreach ($campaign_options as $co): ?>
                        <option value="<?php echo esc_attr($co->id); ?>"><?php echo esc_html($co->name); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php endif; ?>
                    <?php if (!empty($categories)): ?>
                    <label class="screen-reader-text" for="aips-template-filter-category"><?php esc_html_e('Filter by Category:', 'ai-post-scheduler'); ?></label>
                    <select id="aips-template-filter-category" class="aips-form-select">
                        <option value=""><?php esc_html_e('All Categories', 'ai-post-scheduler'); ?></option>
                        <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo esc_attr($cat->term_id); ?>"><?php echo esc_html($cat->name); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php endif; ?>
                    <label class="screen-reader-text" for="aips-template-filter-status"><?php esc_html_e('Filter by Status:', 'ai-post-scheduler'); ?></label>
                    <select id="aips-template-filter-status" class="aips-form-select">
                        <option value=""><?php esc_html_e('All Statuses', 'ai-post-scheduler'); ?></option>
                        <option value="active"><?php esc_html_e('Active', 'ai-post-scheduler'); ?></option>
                        <option value="inactive"><?php esc_html_e('Inactive', 'ai-post-scheduler'); ?></option>
                    </select>
                </div>
                <div class="aips-filter-right">
                    <label class="screen-reader-text" for="aips-template-search"><?php esc_html_e('Search Templates:', 'ai-post-scheduler'); ?></label>
                    <input type="search" id="aips-template-search" class="aips-form-input" placeholder="<?php esc_attr_e('Search templates...', 'ai-post-scheduler'); ?>">
                    <button type="button" id="aips-template-search-clear" class="aips-btn aips-btn-sm aips-btn-ghost" title="<?php esc_attr_e('Clear', 'ai-post-scheduler'); ?>" aria-label="<?php esc_attr_e('Clear', 'ai-post-scheduler'); ?>" style="display: none;"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span></button>
                </div>
            </div>

            <!-- Toolbar (Bulk Actions) -->
            <div class="aips-panel-toolbar">
                <div class="aips-toolbar-left aips-btn-group aips-btn-group-inline">
                    <select id="aips-template-bulk-action" class="aips-form-select">
                        <option value=""><?php esc_html_e('Bulk actions', 'ai-post-scheduler'); ?></option>
                        <option value="activate"><?php esc_html_e('Activate', 'ai-post-scheduler'); ?></option>
                        <option value="deactivate"><?php esc_html_e('Deactivate', 'ai-post-scheduler'); ?></option>
                        <option value="delete"><?php esc_html_e('Delete', 'ai-post-scheduler'); ?></option>
                    </select>
                    <button type="button" class="aips-btn aips-btn-sm aips-btn-secondary" id="aips-template-bulk-apply"><?php esc_html_e('Apply', 'ai-post-scheduler'); ?></button>
                </div>
            </div>
            
            <!-- Templates Table -->
            <div class="aips-panel-body no-padding aips-templates-list">
                <table class="aips-table">
                    <thead>
                        <tr>
                            <th scope="col" class="manage-column column-cb check-column"><input type="checkbox" id="aips-templates-cb-all"></th>
                            <th class="column-name"><?php esc_html_e('Template Name', 'ai-post-scheduler'); ?></th>
                            <th class="column-category"><?php esc_html_e('Category', 'ai-post-scheduler'); ?></th>
                            <th class="column-stats"><?php esc_html_e('Statistics', 'ai-post-scheduler'); ?></th>
                            <th class="column-status"><?php esc_html_e('Status', 'ai-post-scheduler'); ?></th>
                            <th class="column-actions"><?php esc_html_e('Actions', 'ai-post-scheduler'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        foreach ($templates as $template):
                            $generated_count = isset($all_generated_counts[$template->id]) ? $all_generated_counts[$template->id] : 0;
                            $pending_stats = isset($all_pending_stats[$template->id]) ? $all_pending_stats[$template->id] : array('today' => 0, 'week' => 0, 'month' => 0);
                        ?>
                        <tr data-template-id="<?php echo esc_attr($template->id); ?>">
                            <th scope="row" class="check-column"><input type="checkbox" class="aips-template-cb" value="<?php echo esc_attr($template->id); ?>"></th>
                            <td class="column-name">
                                <div class="cell-primary"><?php echo esc_html($template->name); ?></div>
								<?php if (AIPS_Subject_Run::circular($template->subject_prompt ?? '', $template->title_prompt ?? '')) : ?>
									<strong class="notice-error"><?php esc_html_e('Review circular subject or title references before running.', 'ai-post-scheduler'); ?></strong>
								<?php endif; ?>
                                <?php if (!empty($template->include_sources) && empty(array_filter((array) json_decode($template->source_group_ids ?? '[]', true)))): ?>
                                    <p class="description"><?php esc_html_e('Sources enabled without a group. Edit this template and select at least one source group.', 'ai-post-scheduler'); ?></p>
                                <?php endif; ?>
                                <?php
                                $linked_cids = isset($template_campaign_map[(int) $template->id]) ? $template_campaign_map[(int) $template->id] : array();
                                if (!empty($linked_cids)) :
                                    foreach ($linked_cids as $cid) :
                                        if (isset($campaign_map[$cid])) :
                                            $campaign = $campaign_map[$cid];
                                            ?>
                                            <div class="cell-meta aips-mt-xs">
                                                <a class="aips-badge aips-badge-info" href="<?php echo esc_url(add_query_arg(array('page' => AIPS_Campaigns_Controller::DETAIL_PAGE_SLUG, 'campaign_id' => absint($campaign->id)), admin_url('admin.php'))); ?>">
                                                    <?php echo esc_html($campaign->name); ?>
                                                </a>
                                            </div>
                                            <?php
                                        endif;
                                    endforeach;
                                endif;
                                ?>
                            </td>
                            <td class="column-category">
                                <?php 
                                $cats = AIPS_Template_Data::parse_post_categories($template->post_category ?? null);
                                if (!empty($cats)) {
                                    $cat_names = array();
                                    foreach ($cats as $cat_id) {
                                        if (isset($category_name_map[(int) $cat_id])) {
                                            $cat_names[] = esc_html($category_name_map[(int) $cat_id]);
                                        }
                                    }
                                    if (!empty($cat_names)) {
                                        echo implode(', ', $cat_names);
                                    } else {
                                        echo '<span class="cell-meta">—</span>';
                                    }
                                } else {
                                    echo '<span class="cell-meta">—</span>';
                                }
                                ?>
                            </td>
                            <td class="column-stats">
                                <div class="aips-flex aips-flex-column aips-gap-xs">
                                    <div>
                                        <strong class="aips-text-base"><?php echo esc_html($generated_count); ?></strong>
                                        <span class="cell-meta"><?php esc_html_e('generated', 'ai-post-scheduler'); ?></span>
                                        <a href="<?php echo esc_url( add_query_arg( array( 'page' => 'aips-generated-posts', 'template_id' => absint( $template->id ) ), admin_url( 'admin.php' ) ) ); ?>" class="aips-text-sm aips-ml-xs">
                                            <?php esc_html_e('(view)', 'ai-post-scheduler'); ?>
                                        </a>
                                    </div>
                                    <div class="cell-meta aips-text-xs">
                                        <?php esc_html_e('Pending:', 'ai-post-scheduler'); ?>
                                        <?php esc_html_e('Today:', 'ai-post-scheduler'); ?> <?php echo esc_html($pending_stats['today']); ?> |
                                        <?php esc_html_e('Week:', 'ai-post-scheduler'); ?> <?php echo esc_html($pending_stats['week']); ?> |
                                        <?php esc_html_e('Month:', 'ai-post-scheduler'); ?> <?php echo esc_html($pending_stats['month']); ?>
                                    </div>
                                </div>
                            </td>
                            <td class="column-status">
                                <div class="aips-status-group">
                                    <span class="aips-badge aips-badge-neutral" title="<?php esc_attr_e('Target Post Status', 'ai-post-scheduler'); ?>">
                                        <?php echo esc_html(ucfirst($template->post_status)); ?>
                                    </span>
                                    <?php if ($template->is_active): ?>
                                    <span class="aips-badge aips-badge-success" title="<?php esc_attr_e('Template is active', 'ai-post-scheduler'); ?>">
                                        <span class="dashicons dashicons-yes-alt"></span>
                                        <?php esc_html_e('Active', 'ai-post-scheduler'); ?>
                                    </span>
                                    <?php else: ?>
                                    <span class="aips-badge aips-badge-neutral" title="<?php esc_attr_e('Template is inactive', 'ai-post-scheduler'); ?>">
                                        <span class="dashicons dashicons-minus"></span>
                                        <?php esc_html_e('Inactive', 'ai-post-scheduler'); ?>
                                    </span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="column-actions">
                                <div class="cell-actions">
                                    <div class="aips-btn-group aips-btn-group-inline">
                                        <button class="aips-btn aips-btn-sm aips-btn-secondary aips-edit-template" data-id="<?php echo esc_attr($template->id); ?>" title="<?php esc_attr_e('Edit', 'ai-post-scheduler'); ?>">
                                            <span class="dashicons dashicons-edit"></span>
                                            <?php esc_html_e('Edit', 'ai-post-scheduler'); ?>
                                        </button>
                                        <button class="aips-btn aips-btn-sm aips-btn-secondary aips-run-now" data-id="<?php echo esc_attr($template->id); ?>" title="<?php esc_attr_e('Run Now', 'ai-post-scheduler'); ?>">
                                            <span class="dashicons dashicons-controls-play"></span>
                                            <?php esc_html_e('Run Now', 'ai-post-scheduler'); ?>
                                        </button>
                                    </div>
                                    <div class="aips-row-action-group">
                                        <button type="button"
                                                class="aips-btn aips-btn-sm aips-btn-secondary aips-row-action-overflow-toggle"
                                                aria-haspopup="true"
                                                aria-expanded="false"
                                                aria-controls="aips-template-row-actions-<?php echo esc_attr($template->id); ?>"
                                                title="<?php esc_attr_e('More actions', 'ai-post-scheduler'); ?>">
                                            <span class="dashicons dashicons-ellipsis"></span>
                                            <span class="screen-reader-text"><?php esc_html_e('More actions', 'ai-post-scheduler'); ?></span>
                                        </button>
                                        <div id="aips-template-row-actions-<?php echo esc_attr($template->id); ?>"
                                             class="aips-row-action-menu"
                                             hidden>
                                            <a class="aips-row-action-item" href="<?php echo esc_url(AIPS_Admin_Menu_Helper::get_page_url('schedule', array('schedule_template' => $template->id))); ?>">
                                                <span class="dashicons dashicons-calendar-alt"></span>
                                                <?php esc_html_e('Schedule', 'ai-post-scheduler'); ?>
                                            </a>
                                            <button type="button"
                                                    class="aips-row-action-item aips-clone-template"
                                                    data-id="<?php echo esc_attr($template->id); ?>">
                                                <span class="dashicons dashicons-admin-page"></span>
                                                <?php esc_html_e('Clone', 'ai-post-scheduler'); ?>
                                            </button>
                                            <button type="button"
                                                    class="aips-row-action-item aips-delete-template aips-text-danger"
                                                    data-id="<?php echo esc_attr($template->id); ?>"
                                                    title="<?php esc_attr_e('Delete', 'ai-post-scheduler'); ?>">
                                                <span class="dashicons dashicons-trash"></span>
                                                <?php esc_html_e('Delete', 'ai-post-scheduler'); ?>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                
                <!-- No Search Results State -->
                <div id="aips-template-search-no-results" class="aips-empty-state" style="display: none; padding: 60px 20px;">
                    <div class="dashicons dashicons-search aips-empty-state-icon" aria-hidden="true"></div>
                    <h3 class="aips-empty-state-title"><?php esc_html_e('No Templates Found', 'ai-post-scheduler'); ?></h3>
                    <p class="aips-empty-state-description"><?php esc_html_e('No templates match your search criteria. Try a different search term.', 'ai-post-scheduler'); ?></p>
                    <div class="aips-empty-state-actions">
                        <button type="button" class="aips-btn aips-btn-ghost aips-clear-search-btn" title="<?php esc_attr_e('Clear', 'ai-post-scheduler'); ?>" aria-label="<?php esc_attr_e('Clear', 'ai-post-scheduler'); ?>"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span></button>
                    </div>
                </div>
            </div>
            <!-- Table footer -->
            <div class="tablenav">
                <span class="aips-table-footer-count">
                    <?php
                    $template_count = count( $templates );
                    printf(
                        esc_html(
                            _n(
                                '%s template',
                                '%s templates',
                                $template_count,
                                'ai-post-scheduler'
                            )
                        ),
                        number_format_i18n( $template_count )
                    );
                    ?>
                </span>
            </div>
        </div>
        <?php else: ?>
        <!-- Empty State -->
        <div class="aips-content-panel">
            <div class="aips-panel-body">
                <div class="aips-empty-state">
                    <div class="dashicons dashicons-media-document aips-empty-state-icon" aria-hidden="true"></div>
                    <h3 class="aips-empty-state-title"><?php esc_html_e('No Templates Yet', 'ai-post-scheduler'); ?></h3>
                    <p class="aips-empty-state-description"><?php esc_html_e('Templates define how your AI-generated posts are structured. Create your first template to start generating content automatically.', 'ai-post-scheduler'); ?></p>
                    <div class="aips-empty-state-actions">
                        <button class="aips-btn aips-btn-primary aips-add-template-btn">
                            <span class="dashicons dashicons-plus-alt"></span>
                            <?php esc_html_e('Create Template', 'ai-post-scheduler'); ?>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

<!-- Keep the original modal markup below (not redesigned yet) -->
    <div id="aips-template-modal" class="aips-modal aips-wizard-modal" role="dialog" aria-modal="true" aria-labelledby="aips-template-modal-title" style="display: none;" data-wizard-steps="4">
        <div class="aips-modal-content aips-modal-large">
            <div class="aips-modal-header">
                <h2 id="aips-template-modal-title" class="aips-modal-title"><?php esc_html_e('Add New Template', 'ai-post-scheduler'); ?></h2>
                <button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e('Close modal', 'ai-post-scheduler'); ?>">&times;</button>
            </div>
            
            <!-- Wizard Progress Indicator -->
            <div class="aips-wizard-progress">
                <div class="aips-wizard-step" data-step="1">
                    <div class="aips-step-number">1</div>
                    <div class="aips-step-label"><?php esc_html_e('Basic Info & Title', 'ai-post-scheduler'); ?></div>
                </div>
                <div class="aips-wizard-step" data-step="2">
                    <div class="aips-step-number">2</div>
                    <div class="aips-step-label"><?php esc_html_e('Content', 'ai-post-scheduler'); ?></div>
                </div>
                <div class="aips-wizard-step" data-step="3">
                    <div class="aips-step-number">3</div>
                    <div class="aips-step-label"><?php esc_html_e('Featured Image', 'ai-post-scheduler'); ?></div>
                </div>
                <div class="aips-wizard-step" data-step="4">
                    <div class="aips-step-number">4</div>
                    <div class="aips-step-label"><?php esc_html_e('Summary', 'ai-post-scheduler'); ?></div>
                </div>
            </div>
            
            <div class="aips-modal-body">
                <form id="aips-template-form" data-aips-async="true">
                    <input type="hidden" name="template_id" id="template_id" value="">
                    
                    <!-- Step 1: Basic Info & Title -->
                    <div class="aips-wizard-step-content" data-step="1">
                        <h3>
                            <?php esc_html_e('Basic Information', 'ai-post-scheduler'); ?>
                            <span class="aips-help-tooltip dashicons dashicons-editor-help" data-tooltip="<?php esc_attr_e('Give your template a unique name and optional description to help organize your templates.', 'ai-post-scheduler'); ?>"></span>
                        </h3>
                        <p class="description"><?php esc_html_e('Give your template a name and brief description to help you identify it later.', 'ai-post-scheduler'); ?></p>
                        
                        <div class="aips-form-row">
                            <label for="template_name">
                                <?php esc_html_e('Template Name', 'ai-post-scheduler'); ?> <span class="required">*</span>
                                <span class="aips-help-tooltip dashicons dashicons-editor-help" data-tooltip="<?php esc_attr_e('Enter a unique, descriptive name for this template. This helps you identify it when creating schedules.', 'ai-post-scheduler'); ?>"></span>
                            </label>
                            <input type="text" id="template_name" name="name" required class="regular-text" placeholder="<?php esc_attr_e('e.g., Tech News Blog Post', 'ai-post-scheduler'); ?>">
                            <p class="description"><?php esc_html_e('A descriptive name for your template', 'ai-post-scheduler'); ?></p>
                        </div>
                        
                        <div class="aips-form-row">
                            <label for="template_description">
                                <?php esc_html_e('Template Description', 'ai-post-scheduler'); ?>
                                <span class="aips-help-tooltip dashicons dashicons-editor-help" data-tooltip="<?php esc_attr_e('Optional notes about what this template is used for, target audience, or any special instructions.', 'ai-post-scheduler'); ?>"></span>
                            </label>
                            <textarea id="template_description" name="description" rows="4" class="large-text" placeholder="<?php esc_attr_e('Optional: Describe what this template is used for...', 'ai-post-scheduler'); ?>"></textarea>
                            <p class="description"><?php esc_html_e('Optional. Helps you remember the purpose of this template.', 'ai-post-scheduler'); ?></p>
                        </div>

                        <div class="aips-form-row">
                            <label for="template_post_type">
                                <?php esc_html_e('Post Type', 'ai-post-scheduler'); ?>
                                <span class="aips-help-tooltip dashicons dashicons-editor-help" data-tooltip="<?php esc_attr_e('Which WordPress post type this template generates. Includes custom post types registered by other plugins (e.g. ACF). This cannot be changed after the template is saved.', 'ai-post-scheduler'); ?>"></span>
                            </label>
                            <select id="template_post_type" name="post_type">
                                <?php foreach ($selectable_post_types as $post_type_key => $post_type_info): ?>
                                <option value="<?php echo esc_attr($post_type_key); ?>" <?php selected($post_type_key, 'post'); ?>>
                                    <?php echo esc_html($post_type_info['label']); ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description" id="template_post_type_locked_notice" style="display: none;">
                                <?php esc_html_e("Post type can't be changed after a template is created.", 'ai-post-scheduler'); ?>
                            </p>
                        </div>

                        <hr style="margin: 20px 0;">

                        <h3>
                            <?php esc_html_e('Title & Excerpt Settings', 'ai-post-scheduler'); ?>
                            <span class="aips-help-tooltip dashicons dashicons-editor-help" data-tooltip="<?php esc_attr_e('Configure how AI generates titles and excerpts for your posts. The headline is generated before the article.', 'ai-post-scheduler'); ?>"></span>
                        </h3>
                        <p class="description"><?php esc_html_e('Configure how the AI generates titles and excerpts for your posts.', 'ai-post-scheduler'); ?></p>

						<div class="aips-pipeline-flow" role="note" aria-label="<?php esc_attr_e('Generation pipeline order', 'ai-post-scheduler'); ?>">
							<div class="aips-pipeline-stage is-active">
								<span class="aips-pipeline-num">1</span>
								<span><?php esc_html_e('Subject', 'ai-post-scheduler'); ?></span>
							</div>
							<span class="aips-pipeline-arrow" aria-hidden="true">&rarr;</span>
							<div class="aips-pipeline-stage is-active">
								<span class="aips-pipeline-num">2</span>
								<span><?php esc_html_e('Headline', 'ai-post-scheduler'); ?></span>
							</div>
							<span class="aips-pipeline-arrow" aria-hidden="true">&rarr;</span>
							<div class="aips-pipeline-stage">
								<span class="aips-pipeline-num">3</span>
								<span><?php esc_html_e('Content', 'ai-post-scheduler'); ?></span>
							</div>
						</div>

						<?php
						// Context variables offered as chips under several prompt fields.
						$aips_context_vars = array(
							'{{date}}'             => __('Current date', 'ai-post-scheduler'),
							'{{year}}'             => __('Current year', 'ai-post-scheduler'),
							'{{month}}'            => __('Current month', 'ai-post-scheduler'),
							'{{day}}'              => __('Current day', 'ai-post-scheduler'),
							'{{time}}'             => __('Current time', 'ai-post-scheduler'),
							'{{site_name}}'        => __('Site title', 'ai-post-scheduler'),
							'{{site_description}}' => __('Site tagline', 'ai-post-scheduler'),
							'{{random_number}}'    => __('Random number', 'ai-post-scheduler'),
						);
						?>
                        <div class="aips-form-row">
                            <label for="title_prompt">
                                <?php esc_html_e('Title Prompt', 'ai-post-scheduler'); ?>
                                <span class="aips-help-tooltip dashicons dashicons-editor-help" data-tooltip="<?php esc_attr_e('Optional. Instruct the AI how to generate titles. Leave empty to generate from the subject. Supports AI variables like {{Framework1}}.', 'ai-post-scheduler'); ?>"></span>
                            </label>
                            <input type="text" id="title_prompt" name="title_prompt" class="regular-text aips-ai-var-input" placeholder="<?php esc_attr_e('Leave empty to auto-generate from the subject', 'ai-post-scheduler'); ?>">
							<div class="aips-var-chips-bar" data-target="#title_prompt" aria-label="<?php esc_attr_e('Insert variable into Title Prompt', 'ai-post-scheduler'); ?>">
								<div class="aips-var-group">
									<span class="aips-var-group-label"><?php esc_html_e('Post', 'ai-post-scheduler'); ?></span>
									<button type="button" class="aips-var-chip aips-var-chip-primary" data-var="{{subject}}" title="<?php esc_attr_e('The chosen or supplied article subject', 'ai-post-scheduler'); ?>">{{subject}}</button>
								</div>
								<div class="aips-var-group">
									<span class="aips-var-group-label"><?php esc_html_e('Context', 'ai-post-scheduler'); ?></span>
									<?php foreach ($aips_context_vars as $var_token => $var_tip) : ?>
										<button type="button" class="aips-var-chip" data-var="<?php echo esc_attr($var_token); ?>" title="<?php echo esc_attr($var_tip); ?>"><?php echo esc_html($var_token); ?></button>
									<?php endforeach; ?>
								</div>
							</div>
                            <p class="description">
                                <?php esc_html_e('Supports AI Variables: Use custom variables like {{PHPFramework1Name}} that AI will dynamically resolve based on your content. Example: "PHP Framework Comparison: {{Framework1}} vs. {{Framework2}}"', 'ai-post-scheduler'); ?>
                            </p>
                            <p class="description"><?php esc_html_e('Not used when the selected voice has its own title prompt.', 'ai-post-scheduler'); ?></p>
                        </div>

                        <!-- AI Variables Panel -->
                        <div class="aips-form-row aips-ai-variables-panel" style="display: none;">
                            <div class="aips-ai-variables-header">
                                <span class="dashicons dashicons-admin-generic"></span>
                                <strong><?php esc_html_e('AI Variables Detected', 'ai-post-scheduler'); ?></strong>
                                <span class="aips-ai-variables-hint"><?php esc_html_e('(Click to copy)', 'ai-post-scheduler'); ?></span>
                            </div>
                            <div class="aips-ai-variables-list" id="aips-ai-variables-list">
                                <!-- AI Variables will be rendered here by JavaScript -->
                            </div>
                            <div class="aips-ai-variables-info">
                                <p class="description">
                                    <span class="dashicons dashicons-info"></span>
                                    <?php esc_html_e('These variables will be dynamically resolved by AI based on your generated content. Each post generation may produce different values.', 'ai-post-scheduler'); ?>
                                </p>
                            </div>
                        </div>

                        <div class="aips-form-row aips-ai-variables-instructions">
                            <details class="aips-collapsible">
                                <summary>
                                    <span class="dashicons dashicons-editor-help"></span>
                                    <?php esc_html_e('How to use AI Variables', 'ai-post-scheduler'); ?>
                                </summary>
                                <div class="aips-collapsible-content">
                                    <p><?php esc_html_e('AI Variables allow you to create dynamic, context-aware titles. The AI will automatically fill in values based on the content it generates.', 'ai-post-scheduler'); ?></p>
                                    <h4><?php esc_html_e('Examples:', 'ai-post-scheduler'); ?></h4>
                                    <ul>
                                        <li><code>{{Framework1}} vs {{Framework2}}</code> → <em>"Laravel vs Symfony"</em></li>
                                        <li><code>Top {{Number}} {{Keyword}} Tips</code> → <em>"Top 10 SEO Tips"</em></li>
                                        <li><code>{{ProductName}} Review: Is it worth it?</code> → <em>"iPhone 15 Pro Review: Is it worth it?"</em></li>
                                    </ul>
                                    <h4><?php esc_html_e('Tips:', 'ai-post-scheduler'); ?></h4>
                                    <ul>
                                        <li><?php esc_html_e('Use descriptive variable names (e.g., {{PHPFramework}} instead of {{X}})', 'ai-post-scheduler'); ?></li>
                                        <li><?php esc_html_e('AI Variables work best with comparison or list-based content prompts', 'ai-post-scheduler'); ?></li>
                                        <li><?php esc_html_e('System variables like {{date}}, {{site_name}} are NOT AI Variables', 'ai-post-scheduler'); ?></li>
                                    </ul>
                                </div>
                            </details>
                        </div>

						<div class="aips-form-row">
							<label for="subject_prompt"><?php esc_html_e('Subject Prompt (Optional)', 'ai-post-scheduler'); ?></label>
							<textarea id="subject_prompt" name="subject_prompt" rows="3" class="large-text"></textarea>
							<div class="aips-var-chips-bar" data-target="#subject_prompt" aria-label="<?php esc_attr_e('Insert variable into Subject Prompt', 'ai-post-scheduler'); ?>">
								<div class="aips-var-group">
									<span class="aips-var-group-label"><?php esc_html_e('Context', 'ai-post-scheduler'); ?></span>
									<?php foreach ($aips_context_vars as $var_token => $var_tip) : ?>
										<button type="button" class="aips-var-chip" data-var="<?php echo esc_attr($var_token); ?>" title="<?php echo esc_attr($var_tip); ?>"><?php echo esc_html($var_token); ?></button>
									<?php endforeach; ?>
								</div>
							</div>
							<p class="description"><?php esc_html_e('Used only when no subject is supplied. Leave blank to infer a subject from the template. Use {{subject}} in the title prompt.', 'ai-post-scheduler'); ?></p>
						</div>
						<?php $policy_id = 'template_subject_policy'; include __DIR__ . '/subject-policy.php'; ?>

                        <hr style="margin: 20px 0;">

                        <h3>
                            <?php esc_html_e('Slug Settings', 'ai-post-scheduler'); ?>
                            <span class="aips-help-tooltip dashicons dashicons-editor-help" data-tooltip="<?php esc_attr_e('Configure whether AI generates an SEO-friendly post slug or lets WordPress auto-generate it from the title.', 'ai-post-scheduler'); ?>"></span>
                        </h3>

                        <div class="aips-form-row">
                            <label class="aips-checkbox-label">
                                <input type="checkbox" id="generate_slug" name="generate_slug" value="1">
                                <?php esc_html_e('Generate Post Slug?', 'ai-post-scheduler'); ?>
                            </label>
                            <p class="description"><?php esc_html_e('If checked, AI will generate a concise, SEO-friendly URL slug (3–6 words, no stop words). If unchecked, WordPress will generate the slug from the post title.', 'ai-post-scheduler'); ?></p>
                        </div>

                        <div class="aips-slug-settings" style="display: none;">
                            <div class="aips-form-row">
                                <label for="slug_prompt">
                                    <?php esc_html_e('Slug Prompt', 'ai-post-scheduler'); ?>
                                    <span class="aips-help-tooltip dashicons dashicons-editor-help" data-tooltip="<?php esc_attr_e('Optional. Instruct the AI how to generate the URL slug. Leave empty to use standard SEO-optimized guidelines.', 'ai-post-scheduler'); ?>"></span>
                                </label>
                                <input type="text" id="slug_prompt" name="slug_prompt" class="regular-text aips-ai-var-input" placeholder="<?php esc_attr_e('Leave empty for standard SEO-optimized slug', 'ai-post-scheduler'); ?>">
                                <p class="description">
                                    <?php esc_html_e('Optional custom instructions for slug generation. Supports AI variables.', 'ai-post-scheduler'); ?>
                                </p>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Step 2: Content -->
                    <div class="aips-wizard-step-content" data-step="2" style="display: none;">
                        <h3>
                            <?php esc_html_e('Content Settings', 'ai-post-scheduler'); ?>
                            <span class="aips-help-tooltip dashicons dashicons-editor-help" data-tooltip="<?php esc_attr_e('Define the main content prompt that guides AI to generate your blog post content.', 'ai-post-scheduler'); ?>"></span>
                        </h3>
                        <p class="description"><?php esc_html_e('Define the content prompt that guides AI to generate your post content.', 'ai-post-scheduler'); ?></p>

						<div class="aips-pipeline-flow" role="note" aria-label="<?php esc_attr_e('Generation pipeline order', 'ai-post-scheduler'); ?>">
							<div class="aips-pipeline-stage is-done">
								<span class="aips-pipeline-num">1</span>
								<span><?php esc_html_e('Subject', 'ai-post-scheduler'); ?></span>
							</div>
							<span class="aips-pipeline-arrow" aria-hidden="true">&rarr;</span>
							<div class="aips-pipeline-stage is-done">
								<span class="aips-pipeline-num">2</span>
								<span><?php esc_html_e('Headline', 'ai-post-scheduler'); ?></span>
							</div>
							<span class="aips-pipeline-arrow" aria-hidden="true">&rarr;</span>
							<div class="aips-pipeline-stage is-active">
								<span class="aips-pipeline-num">3</span>
								<span><?php esc_html_e('Content', 'ai-post-scheduler'); ?></span>
							</div>
						</div>

                        <div class="aips-form-row">
                            <label for="prompt_template">
                                <?php esc_html_e('Content Prompt', 'ai-post-scheduler'); ?> <span class="required">*</span>
                                <span class="aips-help-tooltip dashicons dashicons-editor-help" data-tooltip="<?php esc_attr_e('Required. Detailed instructions for the AI about what content to generate. Be specific about topic, style, length, and target audience.', 'ai-post-scheduler'); ?>"></span>
                            </label>
                            <textarea id="prompt_template" name="prompt_template" rows="8" required class="large-text" placeholder="<?php esc_attr_e('Write a detailed blog post about...', 'ai-post-scheduler'); ?>"></textarea>
							<div class="aips-var-chips-bar" data-target="#prompt_template" aria-label="<?php esc_attr_e('Insert variable into Content Prompt', 'ai-post-scheduler'); ?>">
								<div class="aips-var-group">
									<span class="aips-var-group-label"><?php esc_html_e('Post Variables', 'ai-post-scheduler'); ?></span>
									<button type="button" class="aips-var-chip aips-var-chip-primary" data-var="{{subject}}" title="<?php esc_attr_e('Article subject (supplied or auto-generated before the headline)', 'ai-post-scheduler'); ?>">{{subject}}</button>
									<button type="button" class="aips-var-chip aips-var-chip-primary" data-var="{{title}}" title="<?php esc_attr_e('Final generated headline for this post', 'ai-post-scheduler'); ?>">{{title}}</button>
								</div>
								<div class="aips-var-group">
									<span class="aips-var-group-label"><?php esc_html_e('Alias', 'ai-post-scheduler'); ?></span>
									<button type="button" class="aips-var-chip aips-var-chip-alias" data-var="{{topic}}" title="<?php esc_attr_e('Alias for {{title}} — resolves to the final generated headline', 'ai-post-scheduler'); ?>">{{topic}} <span class="aips-var-alias-note"><?php esc_html_e('alias', 'ai-post-scheduler'); ?></span></button>
								</div>
								<div class="aips-var-group">
									<span class="aips-var-group-label"><?php esc_html_e('Context', 'ai-post-scheduler'); ?></span>
									<?php foreach ($aips_context_vars as $var_token => $var_tip) : ?>
										<button type="button" class="aips-var-chip" data-var="<?php echo esc_attr($var_token); ?>" title="<?php echo esc_attr($var_tip); ?>"><?php echo esc_html($var_token); ?></button>
									<?php endforeach; ?>
								</div>
							</div>
                        </div>
                        
                        <div class="aips-form-row">
                            <label for="voice_id"><?php esc_html_e('Voice', 'ai-post-scheduler'); ?></label>
                            <div class="aips-voice-selector">
                                <label class="screen-reader-text" for="voice_search"><?php esc_html_e('Search Voices:', 'ai-post-scheduler'); ?></label>
                                <input type="text" id="voice_search" class="regular-text" placeholder="<?php esc_attr_e('Search voices...', 'ai-post-scheduler'); ?>" style="margin-bottom: 8px;">
                                <select id="voice_id" name="voice_id" class="regular-text">
                                    <option value="0"><?php esc_html_e('No Voice (Use Default)', 'ai-post-scheduler'); ?></option>
                                </select>
                                <p class="description"><?php esc_html_e("Optional. A voice adds its content instructions to the Content Prompt. If it has a title prompt, that replaces this template's Title Prompt.", 'ai-post-scheduler'); ?></p>
                            </div>
                        </div>
                        
                        <div class="aips-form-row">
                            <label for="post_quantity"><?php esc_html_e('Number of Posts to Generate', 'ai-post-scheduler'); ?></label>
                            <input type="number" id="post_quantity" name="post_quantity" min="1" value="1" class="small-text">
                            <p class="description"><?php esc_html_e('Generate one or more posts when running this template. Useful for batch generation.', 'ai-post-scheduler'); ?></p>
                        </div>

                        <?php
                        $template_source_groups = get_terms(array(
                            'taxonomy'   => 'aips_source_group',
                            'hide_empty' => false,
                        ));
                        if (is_wp_error($template_source_groups)) {
                            $template_source_groups = array();
                        }
                        ?>
                        <div class="aips-form-row">
                            <label class="aips-checkbox-label">
                                <input type="checkbox" id="include_sources" name="include_sources" value="1">
                                <?php esc_html_e('Include Sources?', 'ai-post-scheduler'); ?>
                            </label>
                            <p class="description"><?php esc_html_e('When enabled, active sources from the selected Source Groups will be injected into the content generation prompt. Select at least one group. Only successful snapshots matching each source URL are eligible. References do not guarantee that the AI will use or cite them.', 'ai-post-scheduler'); ?></p>
                        </div>

                        <div id="template-source-groups-selector" style="display:none; margin-top:8px;">
                            <div class="aips-form-row">
                                <label><?php esc_html_e('Source Groups', 'ai-post-scheduler'); ?></label>
                                <?php if (!empty($template_source_groups)): ?>
                                    <div class="aips-checkbox-group">
                                        <?php foreach ($template_source_groups as $sg): ?>
                                            <label class="aips-checkbox-label" style="display:block; margin-bottom:4px;">
                                                <input type="checkbox"
                                                    name="source_group_ids[]"
                                                    class="aips-template-source-group-cb"
                                                    value="<?php echo esc_attr($sg->term_id); ?>">
                                                <?php echo esc_html($sg->name); ?>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                    <p class="description"><?php esc_html_e('Select one or more Source Groups whose active sources will be included in the prompt.', 'ai-post-scheduler'); ?></p>
                                <?php else: ?>
                                    <p class="description">
                                        <?php esc_html_e('No Source Groups found. Create groups on the', 'ai-post-scheduler'); ?>
                                        <a href="<?php echo esc_url(AIPS_Admin_Menu_Helper::get_page_url('aips-sources')); ?>" target="_blank"><?php esc_html_e('Trusted Sources page', 'ai-post-scheduler'); ?></a>.
                                    </p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="aips-form-row">
                            <label class="aips-checkbox-label">
                                <input type="checkbox" id="affiliate_links_enabled" name="affiliate_links_enabled" value="1">
                                <?php esc_html_e('Inject Affiliate Links?', 'ai-post-scheduler'); ?>
                            </label>
                            <p class="description">
                                <?php echo wp_kses(
                                    sprintf(
                                        /* translators: %s: link to the Affiliate Links page */
                                        __( 'When enabled, adds affiliate offers that match the post\'s tags, keywords or categories. If none match, global fallback offers are used. Manage offers on the %s page.', 'ai-post-scheduler' ),
                                        '<a href="' . esc_url( AIPS_Admin_Menu_Helper::get_page_url( 'affiliate_links' ) ) . '" target="_blank">' . esc_html__( 'Affiliate Links', 'ai-post-scheduler' ) . '</a>'
                                    ),
                                    array(
                                        'a' => array(
                                            'href'   => array(),
                                            'target' => array(),
                                        ),
                                    )
                                ); ?>
                            </p>
                        </div>

                        <?php
                        $aips_affiliate_repo = AIPS_Container::get_instance()->make( AIPS_Affiliate_Links_Repository::class );
                        $aips_affiliate_offers = array();
                        $aips_disabled_offers  = array();
                        foreach ( $aips_affiliate_repo->get_all( false ) as $offer ) {
                            if ( empty( $offer->enabled ) ) {
                                $aips_disabled_offers[ (int) $offer->id ] = ! empty( $offer->label ) ? $offer->label : $offer->tag;
                            } else {
                                $aips_affiliate_offers[] = $offer;
                            }
                        }
                        ?>
                        <div class="aips-form-row" id="template_affiliate_link_override_row" style="margin-top: 10px;">
                            <label for="template_affiliate_link_override_id"><strong><?php esc_html_e('Pinned Affiliate Offer (Optional):', 'ai-post-scheduler'); ?></strong></label>
                            <select id="template_affiliate_link_override_id" name="affiliate_link_override_id" class="aips-form-select" data-unavailable="<?php echo esc_attr( wp_json_encode( (object) $aips_disabled_offers ) ); ?>" style="max-width: 100%;">
                                <option value=""><?php esc_html_e('— None (Auto-match via tags/keywords/categories) —', 'ai-post-scheduler'); ?></option>
                                <?php foreach ($aips_affiliate_offers as $offer): ?>
                                    <option value="<?php echo esc_attr($offer->id); ?>">
                                        <?php echo esc_html((!empty($offer->label) ? $offer->label : $offer->tag) . ' (' . $offer->affiliate_url . ')'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description"><?php esc_html_e('Pin a specific offer to always be prioritized for posts generated by this template. Only enabled offers are listed; an offer you disable later is ignored.', 'ai-post-scheduler'); ?></p>
                        </div>

                        <?php
                        $aips_ad_slot_profiles = ( new AIPS_Ad_Slot_Profile_Repository() )->get_all( false );
                        ?>
                        <div class="aips-form-row" id="template_ad_slot_profile_row" style="margin-top: 10px;">
                            <label for="template_ad_slot_profile_id"><strong><?php esc_html_e('Ad-slot profile', 'ai-post-scheduler'); ?></strong></label>
                            <select id="template_ad_slot_profile_id" name="ad_slot_profile_id" class="aips-form-select" style="max-width: 100%;">
                                <option value="0"><?php esc_html_e('None / inherit', 'ai-post-scheduler'); ?></option>
                                <?php foreach ($aips_ad_slot_profiles as $aips_ad_slot_profile): ?>
                                    <option value="<?php echo esc_attr($aips_ad_slot_profile->id); ?>">
                                        <?php
                                        echo esc_html(
                                            empty($aips_ad_slot_profile->is_active)
                                                /* translators: %s: ad-slot profile name */
                                                ? sprintf(__('%s (inactive)', 'ai-post-scheduler'), $aips_ad_slot_profile->name)
                                                : $aips_ad_slot_profile->name
                                        );
                                        ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description"><?php esc_html_e('Places ads from this profile in posts generated by this template. A schedule that sets its own ad-slot profile overrides this one. Manage profiles under Automations > Monetization > Ads.', 'ai-post-scheduler'); ?></p>
                        </div>

                        <?php $aips_cs_defaults = AIPS_Content_Sections::defaults(); ?>
                        <fieldset class="aips-form-row aips-content-sections" id="template_content_sections">
                            <legend><strong><?php esc_html_e('Content sections', 'ai-post-scheduler'); ?></strong></legend>
                            <p class="description"><?php esc_html_e('Optional sections and formatting rules for posts generated by this template. All are off until you turn them on. Edit what each section asks for on the Prompt Sections page (FAQ, Pros and Cons, Who Should Buy).', 'ai-post-scheduler'); ?></p>

                            <label class="aips-checkbox-label" style="display:block;">
                                <input type="checkbox" id="content_sections_faq" data-aips-content-section="faq" value="1">
                                <?php esc_html_e('FAQ section', 'ai-post-scheduler'); ?>
                            </label>
                            <div class="aips-content-sections-sub" data-aips-content-sections-for="faq" style="margin: 4px 0 8px 24px;">
                                <label for="content_sections_faq_count"><?php esc_html_e('Questions', 'ai-post-scheduler'); ?></label>
                                <input type="number" id="content_sections_faq_count" data-aips-content-section="faq_count" class="small-text" min="<?php echo esc_attr(AIPS_Content_Sections::FAQ_COUNT_MIN); ?>" max="<?php echo esc_attr(AIPS_Content_Sections::FAQ_COUNT_MAX); ?>" value="<?php echo esc_attr($aips_cs_defaults['faq_count']); ?>">
                                <label class="aips-checkbox-label" style="display:block; margin-top:4px;">
                                    <input type="checkbox" id="content_sections_faq_schema" data-aips-content-section="faq_schema" value="1">
                                    <?php esc_html_e('Add FAQ structured data (FAQPage JSON-LD)', 'ai-post-scheduler'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Skipped automatically when an SEO plugin already prints FAQ markup for the post.', 'ai-post-scheduler'); ?></p>
                            </div>

                            <label class="aips-checkbox-label" style="display:block;">
                                <input type="checkbox" id="content_sections_toc" data-aips-content-section="toc" value="1">
                                <?php esc_html_e('Table of contents (built from the H2 and H3 headings)', 'ai-post-scheduler'); ?>
                            </label>

                            <label class="aips-checkbox-label" style="display:block;">
                                <input type="checkbox" id="content_sections_pros_cons" data-aips-content-section="pros_cons" value="1">
                                <?php esc_html_e('Pros and cons', 'ai-post-scheduler'); ?>
                            </label>

                            <label class="aips-checkbox-label" style="display:block;">
                                <input type="checkbox" id="content_sections_who_should_buy" data-aips-content-section="who_should_buy" value="1">
                                <?php esc_html_e('Who should buy', 'ai-post-scheduler'); ?>
                            </label>

                            <label class="aips-checkbox-label" style="display:block;">
                                <input type="checkbox" id="content_sections_short_paragraphs" data-aips-content-section="short_paragraphs" value="1">
                                <?php esc_html_e('Short paragraphs', 'ai-post-scheduler'); ?>
                            </label>
                            <div class="aips-content-sections-sub" data-aips-content-sections-for="short_paragraphs" style="margin: 4px 0 8px 24px;">
                                <label for="content_sections_max_sentences"><?php esc_html_e('Most sentences per paragraph', 'ai-post-scheduler'); ?></label>
                                <input type="number" id="content_sections_max_sentences" data-aips-content-section="max_sentences" class="small-text" min="<?php echo esc_attr(AIPS_Content_Sections::MAX_SENTENCES_MIN); ?>" max="<?php echo esc_attr(AIPS_Content_Sections::MAX_SENTENCES_MAX); ?>" value="<?php echo esc_attr($aips_cs_defaults['max_sentences']); ?>">
                            </div>

                            <label class="aips-checkbox-label" style="display:block;">
                                <input type="checkbox" id="content_sections_subheadings" data-aips-content-section="subheadings" value="1">
                                <?php esc_html_e('Regular subheadings', 'ai-post-scheduler'); ?>
                            </label>
                            <div class="aips-content-sections-sub" data-aips-content-sections-for="subheadings" style="margin: 4px 0 8px 24px;">
                                <label for="content_sections_subheading_words"><?php esc_html_e('A subheading at least every (words)', 'ai-post-scheduler'); ?></label>
                                <input type="number" id="content_sections_subheading_words" data-aips-content-section="subheading_words" class="small-text" min="<?php echo esc_attr(AIPS_Content_Sections::SUBHEADING_WORDS_MIN); ?>" max="<?php echo esc_attr(AIPS_Content_Sections::SUBHEADING_WORDS_MAX); ?>" step="50" value="<?php echo esc_attr($aips_cs_defaults['subheading_words']); ?>">
                            </div>
                            <p class="description"><?php esc_html_e('Paragraph and subheading rules are added to the prompt and checked after generation; posts that break them still save, with a warning in the run history.', 'ai-post-scheduler'); ?></p>
                        </fieldset>
                    </div>

                    <!-- Step 3: Featured & Post Images -->
                    <div class="aips-wizard-step-content" data-step="3" style="display: none;">
                        <h3><?php esc_html_e('Featured Image Options', 'ai-post-scheduler'); ?></h3>
                        <p class="description"><?php esc_html_e('Configure whether and how to generate featured images for your posts.', 'ai-post-scheduler'); ?></p>
                        
                        <div class="aips-form-row">
                            <label class="aips-checkbox-label">
                                <input type="checkbox" id="generate_featured_image" name="generate_featured_image" value="1">
                                <?php esc_html_e('Generate Featured Image?', 'ai-post-scheduler'); ?>
                            </label>
                            <p class="description"><?php esc_html_e('If checked, a featured image will be attached to the generated post.', 'ai-post-scheduler'); ?></p>
                        </div>

                        <div class="aips-featured-image-settings" style="display: none;">
                            <?php
                            $image_field_name_prefix = 'featured_image';
                            $image_field_id_prefix   = 'featured_image';
                            $image_prompt_field_id   = 'image_prompt';
                            $image_values            = array();
                            $is_post_image           = false;
                            include AIPS_PLUGIN_DIR . 'templates/admin/partials/image-settings-field.php';
                            ?>
                        </div>

                        <div class="aips-post-images-section-container">
                            <div class="aips-post-images-header-row">
                                <div>
                                    <h3 style="margin: 0;"><?php esc_html_e('Post Content Images', 'ai-post-scheduler'); ?></h3>
                                    <p class="description"><?php esc_html_e('Configure images to be generated and distributed throughout your post content.', 'ai-post-scheduler'); ?></p>
                                </div>
                                <button type="button" class="aips-btn aips-btn-secondary aips-btn-sm aips-add-post-image-btn" id="aips-template-add-post-image-btn" data-container="#aips-template-post-images-list" data-prefix="template_post_images" data-max-limit="<?php echo esc_attr(AIPS_Config::get_instance()->get_max_post_images_limit()); ?>">
                                    <span class="dashicons dashicons-plus-alt2" style="vertical-align: text-top;"></span>
                                    <?php esc_html_e('Add Post Image', 'ai-post-scheduler'); ?>
                                </button>
                            </div>
                            <div class="aips-post-images-list" id="aips-template-post-images-list" data-context="template">
                                <div class="aips-post-images-empty-state">
                                    <span class="dashicons dashicons-format-image" style="font-size: 32px; width: 32px; height: 32px; color: var(--aips-gray-400); margin-bottom: 8px;"></span>
                                    <p><?php esc_html_e('No post content images configured. Click "Add Post Image" to generate images within article sections.', 'ai-post-scheduler'); ?></p>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Step 4: Summary & Post Settings -->
                    <div class="aips-wizard-step-content" data-step="4" style="display: none;">
                        <h3><?php esc_html_e('Review & Post Settings', 'ai-post-scheduler'); ?></h3>
                        <p class="description"><?php esc_html_e('Review your template configuration and set post publishing options.', 'ai-post-scheduler'); ?></p>
                        
                        <!-- Summary Display -->
                        <div class="aips-template-summary">
                            <h4><?php esc_html_e('Template Summary', 'ai-post-scheduler'); ?></h4>
                            <div class="aips-summary-grid">
                                <div class="aips-summary-item">
                                    <strong><?php esc_html_e('Template Name:', 'ai-post-scheduler'); ?></strong>
                                    <span id="summary_name">-</span>
                                </div>
                                <div class="aips-summary-item">
                                    <strong><?php esc_html_e('Description:', 'ai-post-scheduler'); ?></strong>
                                    <span id="summary_description">-</span>
                                </div>
                                <div class="aips-summary-item">
                                    <strong><?php esc_html_e('Title Prompt:', 'ai-post-scheduler'); ?></strong>
                                    <span id="summary_title_prompt"><?php esc_html_e('Auto-generate from the subject', 'ai-post-scheduler'); ?></span>
                                </div>
                                <div class="aips-summary-item">
                                    <strong><?php esc_html_e('Content Prompt:', 'ai-post-scheduler'); ?></strong>
                                    <span id="summary_content_prompt">-</span>
                                </div>
                                <div class="aips-summary-item">
                                    <strong><?php esc_html_e('Voice:', 'ai-post-scheduler'); ?></strong>
                                    <span id="summary_voice"><?php esc_html_e('None', 'ai-post-scheduler'); ?></span>
                                </div>
                                <div class="aips-summary-item">
                                    <strong><?php esc_html_e('Post Quantity:', 'ai-post-scheduler'); ?></strong>
                                    <span id="summary_quantity">1</span>
                                </div>
                                <div class="aips-summary-item">
                                    <strong><?php esc_html_e('Generate Post Slug:', 'ai-post-scheduler'); ?></strong>
                                    <span id="summary_generate_slug"><?php esc_html_e('No', 'ai-post-scheduler'); ?></span>
                                </div>
                                <div class="aips-summary-item">
                                    <strong><?php esc_html_e('Featured Image:', 'ai-post-scheduler'); ?></strong>
                                    <span id="summary_featured_image"><?php esc_html_e('No', 'ai-post-scheduler'); ?></span>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Post Settings -->
                        <h4 style="margin-top: 20px;"><?php esc_html_e('Post Settings', 'ai-post-scheduler'); ?></h4>
                        
                        <div class="aips-form-columns">
                            <div class="aips-form-row">
                                <label for="post_status"><?php esc_html_e('Post Status', 'ai-post-scheduler'); ?></label>
                                <select id="post_status" name="post_status">
                                    <option value="draft"><?php esc_html_e('Draft', 'ai-post-scheduler'); ?></option>
                                    <option value="pending"><?php esc_html_e('Pending Review', 'ai-post-scheduler'); ?></option>
                                    <option value="publish"><?php esc_html_e('Published', 'ai-post-scheduler'); ?></option>
                                </select>
                            </div>
                            
                            <div class="aips-form-row" id="post_category_row">
                                <label for="post_category"><?php esc_html_e('Categories', 'ai-post-scheduler'); ?></label>
                                <select id="post_category" name="post_category[]" multiple size="5" style="min-height:100px;">
                                    <?php foreach ($categories as $cat): ?>
                                    <option value="<?php echo esc_attr($cat->term_id); ?>"><?php echo esc_html($cat->name); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description"><?php esc_html_e('Hold Ctrl / Cmd to select multiple categories.', 'ai-post-scheduler'); ?></p>
                            </div>
                            <p class="description" id="post_category_unavailable" style="display: none;"><?php esc_html_e('This post type has no categories, so none are set, including those of a campaign.', 'ai-post-scheduler'); ?></p>
                        </div>
                        
                        <div class="aips-form-row" id="post_tags_row">
                            <label for="post_tags"><?php esc_html_e('Tags', 'ai-post-scheduler'); ?></label>
                            <input type="text" id="post_tags" name="post_tags" class="regular-text" placeholder="<?php esc_attr_e('tag1, tag2, tag3', 'ai-post-scheduler'); ?>">
                            <p class="description"><?php esc_html_e('Comma-separated list of tags', 'ai-post-scheduler'); ?></p>
                        </div>
                        <p class="description" id="post_tags_unavailable" style="display: none;"><?php esc_html_e('This post type has no tags.', 'ai-post-scheduler'); ?></p>
                        
                        <div class="aips-form-row">
                            <label for="post_author"><?php esc_html_e('Author', 'ai-post-scheduler'); ?></label>
                            <select id="post_author" name="post_author">
                                <?php foreach ($users as $user): ?>
                                <option value="<?php echo esc_attr($user->ID); ?>" <?php selected($user->ID, get_current_user_id()); ?>>
                                    <?php echo esc_html($user->display_name); ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="aips-form-row">
                            <label class="aips-checkbox-label">
                                <input type="checkbox" id="is_active" name="is_active" value="1" checked>
                                <?php esc_html_e('Template is active', 'ai-post-scheduler'); ?>
                            </label>
                        </div>

                        <!-- Third-Party Plugin Integrations (bridge) -->
                        <div class="aips-form-row aips-integrations-panel">
                            <details class="aips-collapsible">
                                <summary>
                                    <span class="dashicons dashicons-admin-plugins"></span>
                                    <?php esc_html_e('Third-Party Plugin Integrations (optional)', 'ai-post-scheduler'); ?>
                                    <span class="aips-help-tooltip dashicons dashicons-editor-help" data-tooltip="<?php esc_attr_e('Generate content directly into fields owned by another plugin on this site, such as an Advanced Custom Fields (ACF) field group.', 'ai-post-scheduler'); ?>"></span>
                                </summary>
                                <div class="aips-collapsible-content" id="aips-integrations-panel-body">
                                    <p class="description aips-integrations-unsaved-notice" style="display: none;">
                                        <?php esc_html_e('Save this template first to configure plugin integrations for it.', 'ai-post-scheduler'); ?>
                                    </p>
                                    <div class="aips-integrations-config">
                                        <div class="aips-form-columns">
                                            <div class="aips-form-row">
                                                <label for="aips-integration-select"><?php esc_html_e('Integration', 'ai-post-scheduler'); ?></label>
                                                <select id="aips-integration-select">
                                                    <option value=""><?php esc_html_e('Loading…', 'ai-post-scheduler'); ?></option>
                                                </select>
                                            </div>
                                            <div class="aips-form-row">
                                                <label for="aips-integration-group-select"><?php esc_html_e('Field Group', 'ai-post-scheduler'); ?></label>
                                                <select id="aips-integration-group-select" disabled>
                                                    <option value=""><?php esc_html_e('Select an integration first', 'ai-post-scheduler'); ?></option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="aips-form-row aips-integration-field-visibility-toggle" id="aips-integration-field-visibility-toggle" style="display: none;">
                                            <span class="aips-help-tooltip dashicons dashicons-editor-help" data-tooltip="<?php esc_attr_e('Protected/internal meta keys (starting with an underscore) are hidden by default since most of them are used internally by WordPress, themes, or other plugins. Only show them if you specifically need to generate into one.', 'ai-post-scheduler'); ?>"></span>
                                            <label class="aips-radio-label">
                                                <input type="radio" name="aips-integration-field-visibility" value="standard" checked>
                                                <?php esc_html_e('Standard Fields', 'ai-post-scheduler'); ?>
                                            </label>
                                            <label class="aips-radio-label">
                                                <input type="radio" name="aips-integration-field-visibility" value="advanced">
                                                <?php esc_html_e('Show Advanced Custom Meta Fields', 'ai-post-scheduler'); ?>
                                            </label>
                                        </div>
                                        <table class="aips-table aips-integration-fields-table" id="aips-integration-fields-table">
                                            <thead>
                                                <tr>
                                                    <th><?php esc_html_e('Field', 'ai-post-scheduler'); ?></th>
                                                    <th><?php esc_html_e('Type', 'ai-post-scheduler'); ?></th>
                                                    <th><?php esc_html_e('Generate?', 'ai-post-scheduler'); ?></th>
                                                    <th><?php esc_html_e('Generation Instructions', 'ai-post-scheduler'); ?></th>
                                                </tr>
                                            </thead>
                                            <tbody id="aips-integration-fields-tbody">
                                            </tbody>
                                        </table>
                                        <button type="button" class="aips-btn aips-btn-secondary aips-btn-sm" id="aips-add-custom-field-row" style="display: none;">
                                            <span class="dashicons dashicons-plus-alt2"></span>
                                            <?php esc_html_e('Add Another Field', 'ai-post-scheduler'); ?>
                                        </button>
                                        <button type="button" class="aips-btn aips-btn-secondary aips-btn-sm" id="aips-save-integration-mappings">
                                            <?php esc_html_e('Save Field Mappings', 'ai-post-scheduler'); ?>
                                        </button>
                                    </div>
                                </div>
                            </details>
                        </div>
                    </div>

                    <!-- Step 5: Post-Save Next Steps (shown after successful save) -->
                    <div class="aips-wizard-step-content aips-post-save-step" data-step="5" style="display: none;">
                        <div class="aips-text-center aips-p-lg">
                            <span class="dashicons dashicons-yes-alt aips-icon-xl aips-text-success"></span>
                            <h3 class="aips-heading-lg aips-mt-md" id="aips-save-success-title"><?php esc_html_e('Template Saved Successfully!', 'ai-post-scheduler'); ?></h3>
                            <p class="description aips-text-base aips-mb-lg"><?php esc_html_e('Your template is ready. What would you like to do next?', 'ai-post-scheduler'); ?></p>
                            
                            <div class="aips-next-steps-grid aips-flex aips-gap-md aips-justify-center aips-flex-wrap">
                                <a href="#" id="aips-quick-schedule-btn" class="aips-btn aips-btn-primary aips-inline-flex aips-items-center aips-gap-xs">
                                    <span class="dashicons dashicons-calendar-alt"></span>
                                    <?php esc_html_e('Schedule This Template', 'ai-post-scheduler'); ?>
                                </a>
                                <button type="button" id="aips-quick-run-now-btn" class="aips-btn aips-btn-secondary aips-inline-flex aips-items-center aips-gap-xs">
                                    <span class="dashicons dashicons-controls-play"></span>
                                    <?php esc_html_e('Run Now', 'ai-post-scheduler'); ?>
                                </button>
                                <button type="button" id="aips-post-save-done-btn" class="aips-btn aips-btn-ghost aips-inline-flex aips-items-center aips-gap-xs">
                                    <span class="dashicons dashicons-dismiss"></span>
                                    <?php esc_html_e('Done', 'ai-post-scheduler'); ?>
                                </button>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
            <div class="aips-modal-footer aips-wizard-footer">
                <div class="aips-footer-left">
                    <button type="button" class="aips-btn aips-btn-secondary aips-wizard-back" style="display: none;">
                        <span class="dashicons dashicons-arrow-left-alt2"></span>
                        <?php esc_html_e('Back', 'ai-post-scheduler'); ?>
                    </button>
                </div>
                <div class="aips-footer-center">
                    <button type="button" class="aips-btn aips-btn-secondary aips-save-draft-template" title="<?php esc_attr_e('Save current progress as inactive template', 'ai-post-scheduler'); ?>">
                        <span class="dashicons dashicons-cloud-saved"></span>
                        <?php esc_html_e('Save Draft', 'ai-post-scheduler'); ?>
                    </button>
                    <button type="button" class="aips-btn aips-btn-secondary aips-test-template" title="<?php esc_attr_e('Generate a sample post using current settings', 'ai-post-scheduler'); ?>">
                        <span class="dashicons dashicons-controls-play"></span>
                        <?php esc_html_e('Test Generation', 'ai-post-scheduler'); ?>
                    </button>
                    <button type="button" class="aips-btn aips-btn-secondary aips-preview-prompts" title="<?php esc_attr_e('Preview the prompts that will be sent to AI', 'ai-post-scheduler'); ?>">
                        <span class="dashicons dashicons-visibility"></span>
                        <?php esc_html_e('Preview Prompts', 'ai-post-scheduler'); ?>
                    </button>
                </div>
                <div class="aips-footer-right">
                    <button type="button" class="aips-btn aips-btn-secondary aips-modal-close">
                        <?php esc_html_e('Cancel', 'ai-post-scheduler'); ?>
                    </button>
                    <button type="button" class="aips-btn aips-btn-primary aips-wizard-next">
                        <?php esc_html_e('Next', 'ai-post-scheduler'); ?>
                        <span class="dashicons dashicons-arrow-right-alt2"></span>
                    </button>
                    <button type="button" class="aips-btn aips-btn-secondary aips-save-template aips-wizard-save-btn">
                        <?php esc_html_e('Save Template', 'ai-post-scheduler'); ?>
                    </button>
                </div>
            </div>
            
            <!-- Preview Drawer -->
            <div class="aips-preview-drawer" id="aips-preview-drawer">
                <div class="aips-preview-drawer-toggle">
                    <button type="button" class="aips-preview-drawer-handle" aria-label="<?php esc_attr_e('Toggle preview drawer', 'ai-post-scheduler'); ?>">
                        <span class="dashicons dashicons-arrow-down-alt2"></span>
                        <span class="aips-preview-drawer-label"><?php esc_html_e('Prompt Preview', 'ai-post-scheduler'); ?></span>
                    </button>
                </div>
                <div class="aips-preview-drawer-content" style="display: none;">
                    <div class="aips-preview-loading" style="display: none;">
                        <span class="spinner is-active"></span>
                        <span><?php esc_html_e('Generating preview...', 'ai-post-scheduler'); ?></span>
                    </div>
                    <div class="aips-preview-error" style="display: none;"></div>
                    <div class="aips-preview-sections" style="display: none;">
                        <div class="aips-preview-metadata">
                            <div class="aips-preview-meta-item" id="aips-preview-voice" style="display: none;">
                                <strong><?php esc_html_e('Voice:', 'ai-post-scheduler'); ?></strong>
                                <span class="aips-preview-voice-name"></span>
                            </div>
                            <div class="aips-preview-meta-item" id="aips-preview-structure" style="display: none;">
                                <strong><?php esc_html_e('Article Structure:', 'ai-post-scheduler'); ?></strong>
                                <span class="aips-preview-structure-name"></span>
                            </div>
                            <div class="aips-preview-meta-item">
                                <strong><?php esc_html_e('Sample Topic:', 'ai-post-scheduler'); ?></strong>
                                <span class="aips-preview-sample-topic"></span>
                            </div>
                        </div>
                        
                        <div class="aips-preview-section">
                            <h4><?php esc_html_e('Content Prompt', 'ai-post-scheduler'); ?></h4>
                            <div class="aips-preview-prompt-text" id="aips-preview-content-prompt"></div>
                        </div>
                        
                        <div class="aips-preview-section">
                            <h4><?php esc_html_e('Title Prompt', 'ai-post-scheduler'); ?></h4>
                            <div class="aips-preview-prompt-text" id="aips-preview-title-prompt"></div>
                        </div>
                        
                        <div class="aips-preview-section">
                            <h4><?php esc_html_e('Excerpt Prompt', 'ai-post-scheduler'); ?></h4>
                            <div class="aips-preview-prompt-text" id="aips-preview-excerpt-prompt"></div>
                        </div>
                        
                        <div class="aips-preview-section" id="aips-preview-image-section" style="display: none;">
                            <h4><?php esc_html_e('Image Prompt', 'ai-post-scheduler'); ?></h4>
                            <div class="aips-preview-prompt-text" id="aips-preview-image-prompt"></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <div id="aips-test-result-modal" class="aips-modal" style="display: none;">
        <div class="aips-modal-content aips-modal-large">
            <div class="aips-modal-header">
                <h2 class="aips-modal-title"><?php esc_html_e('Test Generation Result', 'ai-post-scheduler'); ?></h2>
                <button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e('Close modal', 'ai-post-scheduler'); ?>">&times;</button>
            </div>
            <div class="aips-modal-body">
                <div id="aips-test-result-container">
                    <div class="aips-form-row">
                        <label><strong><?php esc_html_e('Generated Title:', 'ai-post-scheduler'); ?></strong></label>
                        <div id="aips-test-title" class="aips-preview-box" style="background: #f0f0f1; padding: 10px; border: 1px solid #c3c4c7;"></div>
                    </div>

                    <div class="aips-form-row" id="aips-test-slug-row" style="display: none;">
                        <label><strong><?php esc_html_e('Generated Slug:', 'ai-post-scheduler'); ?></strong></label>
                        <div id="aips-test-slug" class="aips-preview-box" style="background: #f0f0f1; padding: 10px; border: 1px solid #c3c4c7;"></div>
                    </div>

                    <div class="aips-form-row">
                        <label><strong><?php esc_html_e('Generated Excerpt:', 'ai-post-scheduler'); ?></strong></label>
                        <div id="aips-test-excerpt" class="aips-preview-box" style="background: #f0f0f1; padding: 10px; border: 1px solid #c3c4c7;"></div>
                    </div>

                    <div class="aips-form-row" id="aips-test-image-row" style="display: none;">
                        <label><strong><?php esc_html_e('Image Preview (Prompt/Keywords):', 'ai-post-scheduler'); ?></strong></label>
                        <div id="aips-test-image" class="aips-preview-box" style="background: #f0f0f1; padding: 10px; border: 1px solid #c3c4c7;"></div>
                    </div>

                    <div class="aips-form-row">
                        <label><strong><?php esc_html_e('Generated Content:', 'ai-post-scheduler'); ?></strong></label>
                        <div class="aips-preview-box aips-modal-content-body" style="background: #f0f0f1; padding: 10px; border: 1px solid #c3c4c7; max-height: 400px; overflow-y: auto; white-space: pre-wrap;"></div>
                    </div>
                </div>
            </div>
            <div class="aips-modal-footer">
                <button type="button" class="aips-btn aips-btn-secondary aips-modal-close" aria-label="<?php esc_attr_e('Close modal', 'ai-post-scheduler'); ?>"><?php esc_html_e('Close', 'ai-post-scheduler'); ?></button>
            </div>
        </div>
    </div>

    <div id="aips-post-success-modal" class="aips-modal" style="display: none;">
        <div class="aips-modal-content aips-modal-large">
            <div class="aips-modal-header">
                <h2 class="aips-modal-title"
                    data-singular-title="<?php echo esc_attr__('Post Successfully Generated', 'ai-post-scheduler'); ?>"
                    data-plural-title="<?php echo esc_attr__('Posts Successfully Generated', 'ai-post-scheduler'); ?>"
                ><?php esc_html_e('Post Successfully Generated', 'ai-post-scheduler'); ?></h2>
                <button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e('Close modal', 'ai-post-scheduler'); ?>">&times;</button>
            </div>
            <div class="aips-modal-body">
                <div class="aips-post-success-summary">
                    <span class="dashicons dashicons-yes-alt aips-post-success-icon"></span>
                    <p class="aips-post-success-message" id="aips-success-message"><?php esc_html_e('1 post has been generated.', 'ai-post-scheduler'); ?></p>
                    <p id="aips-success-note" class="description aips-post-success-note" style="display: none;"></p>
                </div>
                <div id="aips-post-results-container" class="aips-post-results-container"></div>
            </div>
            <div class="aips-modal-footer">
                <button type="button" class="aips-btn aips-btn-secondary aips-modal-close"><?php esc_html_e('Close', 'ai-post-scheduler'); ?></button>
            </div>
        </div>
    </div>

    <script type="text/html" id="aips-tmpl-generated-posts-table">
        <table class="aips-table aips-generated-posts-modal-table">
            <thead>
                <tr>
                    <th class="column-title"><?php esc_html_e('Title', 'ai-post-scheduler'); ?></th>
                    <th class="column-excerpt"><?php esc_html_e('Excerpt', 'ai-post-scheduler'); ?></th>
                    <th class="column-actions"><?php esc_html_e('Actions', 'ai-post-scheduler'); ?></th>
                </tr>
            </thead>
            <tbody>{{rows}}</tbody>
        </table>
    </script>

    <script type="text/html" id="aips-tmpl-generated-post-row">
        <tr class="aips-generated-post-result-row">
            <td class="column-title"><div class="cell-primary"><strong>{{title}}</strong></div></td>
            <td class="column-excerpt">{{excerpt}}</td>
            <td class="column-actions">
                <div class="cell-actions">
                    <a class="aips-btn aips-btn-sm aips-btn-secondary" href="{{edit_url}}" target="_blank" rel="noopener noreferrer">
                        <?php esc_html_e('Edit Post', 'ai-post-scheduler'); ?>
                    </a>
                    <a class="aips-btn aips-btn-sm aips-btn-secondary" href="{{view_url}}" target="_blank" rel="noopener noreferrer">
                        <?php esc_html_e('View Post', 'ai-post-scheduler'); ?>
                    </a>
                    <button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-quick-preview-post" data-post-id="{{post_id}}">
                        <?php esc_html_e('Quick Preview', 'ai-post-scheduler'); ?>
                    </button>
                </div>
            </td>
        </tr>
        <tr class="aips-generated-post-result-snippet-row">
            <td colspan="3">
                <div class="cell-meta"><strong><?php esc_html_e('Content Snippet', 'ai-post-scheduler'); ?></strong></div>
                <div>{{content_snippet}}</div>
            </td>
        </tr>
    </script>

    <div id="aips-post-quick-preview-modal" class="aips-modal" style="display: none;">
        <div class="aips-modal-content aips-modal-large">
            <div class="aips-modal-header">
                <h2 class="aips-modal-title"><?php esc_html_e('Post Quick Preview', 'ai-post-scheduler'); ?></h2>
                <button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e('Close modal', 'ai-post-scheduler'); ?>">&times;</button>
            </div>
            <div class="aips-modal-body">
                <div class="aips-preview-content">
                    <h3 id="aips-post-preview-title"></h3>
                    <p id="aips-post-preview-excerpt" class="description"></p>
                    <div id="aips-post-preview-content" class="aips-post-preview-content-body"></div>
                </div>
            </div>
            <div class="aips-modal-footer">
                <button type="button" class="aips-btn aips-btn-secondary aips-modal-close"><?php esc_html_e('Close', 'ai-post-scheduler'); ?></button>
            </div>
        </div>
    </div>

    <script type="text/html" id="aips-tmpl-integration-field-row">
        <tr class="aips-integration-field-row {{unsupported_class}}" data-field-key="{{field_key}}" data-native-type="{{native_type}}">
            <td>{{label}}</td>
            <td>{{native_type}}</td>
            <td>
                <input type="checkbox" class="aips-integration-field-enabled" {{checked_attr}} {{disabled_attr}}>
            </td>
            <td>
                <textarea class="aips-integration-field-prompt regular-text" rows="2" {{disabled_attr}} placeholder="{{prompt_placeholder}}">{{prompt_value}}</textarea>
                <p class="description" style="{{unsupported_note_style}}">{{unsupported_note_text}}</p>
            </td>
        </tr>
    </script>

    <!-- Growable "field slot" row for integrations where supports_custom_field_keys
         is true (e.g. native WordPress custom fields): each row independently
         picks its own field via a dropdown (populated in JS), with a "Custom
         meta key…" escape hatch for a field that isn't in the discovered list. -->
    <script type="text/html" id="aips-tmpl-integration-custom-field-row">
        <tr class="aips-integration-custom-field-row">
            <td class="aips-integration-field-key-cell">
                <select class="aips-integration-field-key-select"></select>
                <input type="text" class="aips-integration-custom-field-key-input regular-text" placeholder="{{customKeyPlaceholder}}" style="display:none;">
            </td>
            <td>
                <select class="aips-integration-custom-field-shape-select" style="display:none;">
                    <option value="freeform_short_text">{{shapeShortText}}</option>
                    <option value="freeform_long_text">{{shapeLongText}}</option>
                    <option value="freeform_html">{{shapeHtml}}</option>
                </select>
                <span class="aips-integration-field-native-type-display"></span>
            </td>
            <td>
                <input type="checkbox" class="aips-integration-field-enabled" checked>
            </td>
            <td>
                <textarea class="aips-integration-field-prompt regular-text" rows="2" placeholder="{{prompt_placeholder}}"></textarea>
                <button type="button" class="aips-btn aips-btn-sm aips-btn-ghost aips-remove-custom-field-row">{{removeLabel}}</button>
            </td>
        </tr>
    </script>

    <?php include AIPS_PLUGIN_DIR . 'templates/admin/partials/post-image-card-template.php'; ?>
    <?php include AIPS_PLUGIN_DIR . 'templates/partials/ai-assistance.php'; ?>

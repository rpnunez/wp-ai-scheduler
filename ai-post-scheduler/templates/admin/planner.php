<?php
$default_planner_frequency = 'daily';
?>
<div class="aips-planner-container">
    <!-- Topic Brainstorming Card -->
    <div class="aips-content-panel">
        <div class="aips-panel-header">
            <div class="aips-panel-header-content">
                <span class="dashicons dashicons-lightbulb dashicons-icon-lg" aria-hidden="true"></span>
                <div>
                    <h3 class="aips-panel-title"><?php echo esc_html__('Topic Brainstorming', 'ai-post-scheduler'); ?></h3>
                    <p class="aips-panel-description"><?php echo esc_html__('Generate article ideas based on a niche, or paste your own list of topics.', 'ai-post-scheduler'); ?></p>
                </div>
            </div>
        </div>
        <div class="aips-panel-body">
            <div class="aips-form-grid aips-form-grid aips-planner-form-grid-2-1">
                <div class="aips-form-field">
                    <label for="planner-niche" class="aips-form-label"><?php echo esc_html__('Niche / Topic', 'ai-post-scheduler'); ?></label>
                    <input type="text" id="planner-niche" class="aips-form-input" placeholder="<?php echo esc_attr__('e.g. React.js Tutorials, Healthy Keto Recipes...', 'ai-post-scheduler'); ?>">
                </div>

                <div class="aips-form-field">
                    <label for="planner-count" class="aips-form-label"><?php echo esc_html__('Number of Topics', 'ai-post-scheduler'); ?></label>
                    <input type="number" id="planner-count" class="aips-form-input" value="10" min="1" max="50" class="aips-planner-count-input">
                </div>
            </div>

            <div class="aips-planner-form-actions">
                <button type="button" id="btn-generate-topics" class="aips-btn aips-btn-primary">
                    <span class="dashicons dashicons-update" aria-hidden="true"></span>
                    <?php echo esc_html__('Generate Topics', 'ai-post-scheduler'); ?>
                </button>
                <span class="spinner"></span>
            </div>

            <hr class="aips-planner-divider">

            <div class="aips-form-field">
                <label for="planner-manual-topics" class="aips-form-label"><?php echo esc_html__('Or Paste Topics (One per line)', 'ai-post-scheduler'); ?></label>
                <textarea id="planner-manual-topics" class="aips-form-input" rows="5" placeholder="<?php echo esc_attr__('Topic 1&#10;Topic 2&#10;Topic 3', 'ai-post-scheduler'); ?>"></textarea>
                <button type="button" id="btn-parse-manual" class="aips-btn aips-btn-secondary" >
                    <?php echo esc_html__('Add to List', 'ai-post-scheduler'); ?>
                </button>
            </div>
        </div>
    </div>

    <!-- Review & Schedule Container -->
    <div id="planner-results" class="aips-planner-results aips-planner-layout">
        <!-- Review Section (75%) -->
        <div class="aips-content-panel">
            <div class="aips-panel-header">
                <div class="aips-panel-header-content">
                    <span class="dashicons dashicons-yes-alt dashicons-icon-lg" aria-hidden="true"></span>
                    <div>
                        <h3 class="aips-panel-title"><?php echo esc_html__('Review Topics', 'ai-post-scheduler'); ?></h3>
                    </div>
                </div>
            </div>
            <div class="aips-panel-body">
                <div class="aips-toolbar aips-planner-toolbar">
                    <div class="aips-toolbar-left">
                        <label class="aips-planner-select-all">
                            <input type="checkbox" id="check-all-topics" >
                            <?php echo esc_html__('Select All', 'ai-post-scheduler'); ?>
                        </label>
                        <span class="selection-count aips-planner-selection-count"></span>
                    </div>
                    <div class="aips-toolbar-right aips-planner-toolbar-right">
                        <label class="screen-reader-text" for="planner-topic-search"><?php esc_html_e('Filter topics:', 'ai-post-scheduler'); ?></label>
                        <input type="search" id="planner-topic-search" class="aips-form-input aips-planner-topic-search" placeholder="<?php esc_attr_e('Filter topics...', 'ai-post-scheduler'); ?>">
                        <button type="button" id="planner-topic-search-clear" class="aips-btn aips-btn-sm aips-btn-ghost" title="<?php esc_attr_e('Clear', 'ai-post-scheduler'); ?>" aria-label="<?php esc_attr_e('Clear', 'ai-post-scheduler'); ?>" style="display: none;"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span></button>
                        <button type="button" id="btn-copy-topics" class="aips-btn aips-btn-sm aips-btn-secondary"><?php echo esc_html__('Copy Selected', 'ai-post-scheduler'); ?></button>
                        <button type="button" id="btn-clear-topics" class="aips-btn aips-btn-sm aips-btn-ghost"><?php echo esc_html__('Clear List', 'ai-post-scheduler'); ?></button>
                    </div>
                </div>

                <div id="topics-list" class="aips-topics-grid">
                    <!-- Topics inserted via JS -->
                </div>
            </div>
        </div>

        <!-- Schedule Section Sidebar (25%) -->
        <div class="aips-content-panel aips-planner-sidebar">
            <div class="aips-panel-header">
                <div class="aips-panel-header-content">
                    <span class="dashicons dashicons-calendar-alt dashicons-icon-lg" aria-hidden="true"></span>
                    <div>
                        <h3 class="aips-panel-title"><?php echo esc_html__('Schedule', 'ai-post-scheduler'); ?></h3>
                    </div>
                </div>
            </div>
            <div class="aips-panel-body">
                <div class="aips-schedule-settings aips-planner-schedule-settings">
                    <div class="aips-form-field">
                        <label for="bulk-template" class="aips-form-label"><?php echo esc_html__('Use Template', 'ai-post-scheduler'); ?></label>
                        <select id="bulk-template" class="aips-form-input">
                            <option value=""><?php echo esc_html__('Select a Template...', 'ai-post-scheduler'); ?></option>
                            <?php foreach ($templates as $template): ?>
                                <option value="<?php echo esc_attr($template->id); ?>"><?php echo esc_html($template->name); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="aips-field-description"><?php echo esc_html__('The {{topic}} variable in the template will be replaced by the topic title.', 'ai-post-scheduler'); ?></p>
                    </div>

                    <div class="aips-form-field">
                        <label for="bulk-start-date" class="aips-form-label"><?php echo esc_html__('Start Date', 'ai-post-scheduler'); ?></label>
                        <input type="datetime-local" id="bulk-start-date" class="aips-form-input" value="<?php echo esc_attr( AIPS_DateTime::now()->toDisplay('Y-m-d\\TH:i') ); ?>">
                    </div>

                    <div class="aips-form-field">
                        <label for="bulk-frequency" class="aips-form-label"><?php echo esc_html__('Frequency', 'ai-post-scheduler'); ?></label>
                        <?php AIPS_Template_Helper::render_frequency_dropdown( 'bulk-frequency', 'bulk-frequency', $default_planner_frequency, __( 'Frequency', 'ai-post-scheduler' ) ); ?>
                    </div>

                    <div class="aips-planner-actions">
                        <button type="button" id="btn-bulk-schedule" class="aips-btn aips-btn-primary aips-btn-lg">
                            <span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>
                            <?php echo esc_html__('Schedule Selected', 'ai-post-scheduler'); ?>
                        </button>
                        <button type="button" id="btn-bulk-generate-now" class="aips-btn aips-btn-secondary aips-btn-lg">
                            <span class="dashicons dashicons-media-text" aria-hidden="true"></span>
                            <?php echo esc_html__('Generate Now', 'ai-post-scheduler'); ?>
                        </button>
                        <span class="spinner"></span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script type="text/html" id="aips-tmpl-planner-topic-item">
<# _.each( data.topics, function( topic ) { #>
<div class="topic-item">
    <input type="checkbox" class="topic-checkbox" aria-label="<?php esc_attr_e('Select topic', 'ai-post-scheduler'); ?>" checked>
    <input type="text" class="topic-text-input" value="{{ topic }}" aria-label="<?php esc_attr_e('Edit topic title', 'ai-post-scheduler'); ?>">
    <button type="button" class="aips-remove-topic-btn" aria-label="<?php esc_attr_e('Remove Topic', 'ai-post-scheduler'); ?>" title="<?php esc_attr_e('Remove Topic', 'ai-post-scheduler'); ?>"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span></button>
</div>
<# } ); #>
</script>

<script type="text/html" id="aips-tmpl-planner-search-empty">
<div class="topics-empty-state aips-empty-state">
    <div class="dashicons dashicons-search aips-empty-state-icon" aria-hidden="true"></div>
    <h3 class="aips-empty-state-title"><?php esc_html_e('No Topics Found', 'ai-post-scheduler'); ?></h3>
    <p class="aips-empty-state-description"><?php esc_html_e('No topics match your search criteria. Try a different search term.', 'ai-post-scheduler'); ?></p>
    <div class="aips-empty-state-actions">
        <button type="button" class="aips-btn aips-btn-primary aips-clear-topic-search-btn">
            <span class="dashicons dashicons-dismiss" aria-hidden="true"></span> <?php esc_html_e('Clear Search', 'ai-post-scheduler'); ?>
        </button>
    </div>
</div>
</script>

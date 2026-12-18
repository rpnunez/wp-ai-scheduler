<?php
/**
 * Authors Admin Partial Template
 *
 * @package AI_Post_Scheduler
 */

if (!defined('ABSPATH')) {
    exit;
}

// Load article structures for the dropdown
$structures_repository = new AIPS_Article_Structure_Repository();
$article_structures = $structures_repository->get_all(true); // Get active structures only

// Site-wide content settings used to pre-fill the Author Suggestions modal
$site_ctx = AIPS_Site_Context::get();
?>

        <!-- Unified Panel with Sub-Tabs -->
        <div class="aips-content-panel aips-panel-with-tabs">
            <!-- Add tabs for Authors List and Generation Queue -->
            <div class="aips-tab-nav aips-panel-tab-nav" data-aips-tab-group="authors">
                <a href="#authors-list" class="aips-tab-link active" data-tab="authors-list" data-route-tab="authors"><?php esc_html_e('Authors List', 'ai-post-scheduler'); ?></a>
                <a href="#generation-queue" class="aips-tab-link" data-tab="generation-queue" data-route-tab="authors"><?php esc_html_e('Generation Queue', 'ai-post-scheduler'); ?></a>
            </div>

            <!-- Authors List Tab Content -->
            <div id="authors-list-tab" class="aips-tab-content active" role="tabpanel" aria-hidden="false">
                <?php
                $authors_list_table = new AIPS_Authors_List_Table();
                $authors_list_table->prepare_items();
                $authors_list_table->display_page();
                ?>
            </div>

            <!-- Generation Queue Tab Content -->
            <div id="generation-queue-tab" class="aips-tab-content" style="display: none;" role="tabpanel" aria-hidden="true">
                <div class="aips-filter-bar">
                    <div class="aips-filter-left">
                        <select id="aips-queue-author-filter" class="aips-form-select">
                            <option value=""><?php esc_html_e('All Authors', 'ai-post-scheduler'); ?></option>
                        </select>
                        <select id="aips-queue-field-filter" class="aips-form-select">
                            <option value=""><?php esc_html_e('All Fields/Niches', 'ai-post-scheduler'); ?></option>
                        </select>
                        <button type="button" id="aips-queue-filter-submit" class="aips-btn aips-btn-sm aips-btn-secondary">
                            <span class="dashicons dashicons-filter"></span>
                            <?php esc_html_e('Filter', 'ai-post-scheduler'); ?>
                        </button>
                    </div>
                    <div class="aips-filter-right">
                        <label class="screen-reader-text" for="aips-queue-search"><?php esc_html_e('Search Queue Topics:', 'ai-post-scheduler'); ?></label>
                        <input type="search" id="aips-queue-search" class="aips-form-input" placeholder="<?php esc_attr_e('Search queue topics...', 'ai-post-scheduler'); ?>">
                        <button type="button" id="aips-queue-search-clear" class="aips-btn aips-btn-sm aips-btn-ghost" title="<?php esc_attr_e('Clear', 'ai-post-scheduler'); ?>" aria-label="<?php esc_attr_e('Clear', 'ai-post-scheduler'); ?>" style="display: none;"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span></button>
                    </div>
                </div>

                <div class="aips-panel-toolbar">
                    <div class="aips-toolbar-left aips-btn-group aips-btn-group-inline">
                        <select id="aips-queue-bulk-action-select" class="aips-form-select aips-queue-bulk-action-select" style="width: auto;">
                            <option value=""><?php esc_html_e('Bulk Actions', 'ai-post-scheduler'); ?></option>
                            <option value="generate_now"><?php esc_html_e('Generate Now', 'ai-post-scheduler'); ?></option>
                        </select>
                        <button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-queue-bulk-action-execute">
                            <?php esc_html_e('Apply', 'ai-post-scheduler'); ?>
                        </button>
                    </div>
                    <div class="aips-toolbar-right">
                        <button type="button" id="aips-queue-reload-btn" class="aips-btn aips-btn-sm aips-btn-secondary">
                            <span class="dashicons dashicons-update"></span>
                            <?php esc_html_e('Reload', 'ai-post-scheduler'); ?>
                        </button>
                    </div>
                </div>

                <div class="aips-panel-body no-padding">
                    <div id="aips-queue-topics-list">
                        <div class="aips-panel-body">
                            <p class="description" style="margin-bottom: 0;">
                                <?php esc_html_e('This queue shows all approved topics across all authors, ready for post generation. Topics are prioritized by score (highest first), then by approval date.', 'ai-post-scheduler'); ?>
                            </p>
                        </div>
                    </div>
                </div>

                <div class="tablenav" id="aips-queue-tablenav" style="display: none;">
                    <span class="aips-table-footer-count" id="aips-queue-table-footer-count"></span>
                    <div class="aips-history-pagination-links" id="aips-queue-pagination-links"></div>
                </div>
            </div>
        </div>

<!-- Topic Logs Modal -->
<div id="aips-topic-logs-modal" class="aips-modal" style="display: none;">
    <div class="aips-modal-content aips-modal-large">
        <div class="aips-modal-header">
            <h2 class="aips-modal-title"><?php esc_html_e('Topic History Log', 'ai-post-scheduler'); ?></h2>
            <button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e('Close modal', 'ai-post-scheduler'); ?>">&times;</button>
        </div>
        <div class="aips-modal-body aips-modal-content-body">
            <p><?php esc_html_e('Loading logs...', 'ai-post-scheduler'); ?></p>
        </div>
    </div>
</div>

<!-- Author Edit/Create Modal -->
<div id="aips-author-modal" class="aips-modal" style="display: none;">
    <div class="aips-modal-content">
        <div class="aips-modal-header">
            <h2 class="aips-modal-title"><?php esc_html_e('Add New Author', 'ai-post-scheduler'); ?></h2>
            <button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e('Close modal', 'ai-post-scheduler'); ?>">&times;</button>
        </div>
        <div class="aips-modal-body">

        <div id="aips-author-modal-loader" style="display: none; text-align: center; padding: 20px;">
            <span class="spinner is-active" style="float: none; margin: 0 auto;"></span>
            <p><?php esc_html_e('Loading author data...', 'ai-post-scheduler'); ?></p>
        </div>

        <form id="aips-author-form" data-aips-async="true">
            <input type="hidden" id="author_id" name="author_id" value="">

            <div class="form-group">
                <label for="author_name"><?php esc_html_e('Name', 'ai-post-scheduler'); ?> *</label>
                <input type="text" id="author_name" name="name" required>
            </div>

            <div class="form-group">
                <label for="author_field_niche"><?php esc_html_e('Field/Niche', 'ai-post-scheduler'); ?> *</label>
                <input type="text" id="author_field_niche" name="field_niche" placeholder="<?php esc_attr_e('e.g., PHP Programming', 'ai-post-scheduler'); ?>" required>
                <p class="description"><?php esc_html_e('The main topic or field this author covers', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="author_keywords"><?php esc_html_e('Keywords', 'ai-post-scheduler'); ?></label>
                <input type="text" id="author_keywords" name="keywords" placeholder="<?php esc_attr_e('e.g., Laravel, Symfony, Composer, PSR', 'ai-post-scheduler'); ?>">
                <p class="description"><?php esc_html_e('Comma-separated keywords to focus on when generating topics', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="author_details"><?php esc_html_e('Details', 'ai-post-scheduler'); ?></label>
                <textarea id="author_details" name="details" rows="4" placeholder="<?php esc_attr_e('Additional context or instructions for topic generation...', 'ai-post-scheduler'); ?>"></textarea>
                <p class="description"><?php esc_html_e('Additional context that will be included when generating topics', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="author_description"><?php esc_html_e('Description', 'ai-post-scheduler'); ?></label>
                <textarea id="author_description" name="description" rows="3"></textarea>
            </div>

            <div class="form-group">
                <label for="article_structure_id"><?php esc_html_e('Article Structure', 'ai-post-scheduler'); ?></label>
                <select id="article_structure_id" name="article_structure_id">
                    <option value=""><?php esc_html_e('None (use default)', 'ai-post-scheduler'); ?></option>
                    <?php foreach ($article_structures as $structure): ?>
                        <option value="<?php echo esc_attr($structure->id); ?>">
                            <?php echo esc_html($structure->name); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="description"><?php esc_html_e('Optional: Select a specific article structure for posts generated from this author', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="voice_tone"><?php esc_html_e('Tone', 'ai-post-scheduler'); ?></label>
                <input type="text" id="voice_tone" name="voice_tone" placeholder="<?php esc_attr_e('e.g., Professional, Witty, Academic', 'ai-post-scheduler'); ?>">
                <p class="description"><?php esc_html_e('Specify the tone of voice for the generated content', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="writing_style"><?php esc_html_e('Writing Style', 'ai-post-scheduler'); ?></label>
                <input type="text" id="writing_style" name="writing_style" placeholder="<?php esc_attr_e('e.g., Tutorial, Opinion Piece, Case Study', 'ai-post-scheduler'); ?>">
                <p class="description"><?php esc_html_e('Specify the writing style for the generated content', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="author_target_audience"><?php esc_html_e('Target Audience', 'ai-post-scheduler'); ?></label>
                <input type="text" id="author_target_audience" name="target_audience" placeholder="<?php esc_attr_e('e.g., Beginner developers, Small business owners', 'ai-post-scheduler'); ?>">
                <p class="description"><?php esc_html_e('Who this author writes for. Helps the AI tailor topic ideas and content depth.', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="author_expertise_level"><?php esc_html_e('Expertise Level', 'ai-post-scheduler'); ?></label>
                <select id="author_expertise_level" name="expertise_level">
                    <option value=""><?php esc_html_e('— Not specified —', 'ai-post-scheduler'); ?></option>
                    <option value="beginner"><?php esc_html_e('Beginner', 'ai-post-scheduler'); ?></option>
                    <option value="intermediate"><?php esc_html_e('Intermediate', 'ai-post-scheduler'); ?></option>
                    <option value="expert"><?php esc_html_e('Expert', 'ai-post-scheduler'); ?></option>
                    <option value="thought_leader"><?php esc_html_e('Thought Leader', 'ai-post-scheduler'); ?></option>
                </select>
                <p class="description"><?php esc_html_e("The author's level of expertise. Influences the depth and complexity of generated content.", 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="author_content_goals"><?php esc_html_e('Content Goals', 'ai-post-scheduler'); ?></label>
                <textarea id="author_content_goals" name="content_goals" rows="2" placeholder="<?php esc_attr_e('e.g., Educate readers, Drive conversions, Build community', 'ai-post-scheduler'); ?>"></textarea>
                <p class="description"><?php esc_html_e('What the content from this author should achieve. Used to steer topic generation.', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="author_excluded_topics"><?php esc_html_e('Excluded Topics', 'ai-post-scheduler'); ?></label>
                <textarea id="author_excluded_topics" name="excluded_topics" rows="2" placeholder="<?php esc_attr_e('e.g., competitor products, controversial politics', 'ai-post-scheduler'); ?>"></textarea>
                <p class="description"><?php esc_html_e('Topics this author should never write about. Combined with site-wide exclusions.', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="author_preferred_content_length"><?php esc_html_e('Preferred Content Length', 'ai-post-scheduler'); ?></label>
                <select id="author_preferred_content_length" name="preferred_content_length">
                    <option value=""><?php esc_html_e('— Not specified —', 'ai-post-scheduler'); ?></option>
                    <option value="short"><?php esc_html_e('Short (under 800 words)', 'ai-post-scheduler'); ?></option>
                    <option value="medium"><?php esc_html_e('Medium (800–1,500 words)', 'ai-post-scheduler'); ?></option>
                    <option value="long"><?php esc_html_e('Long (1,500+ words)', 'ai-post-scheduler'); ?></option>
                </select>
                <p class="description"><?php esc_html_e('Guides the AI on how long each generated post should be.', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="author_language"><?php esc_html_e('Content Language', 'ai-post-scheduler'); ?></label>
                <select id="author_language" name="language">
                    <option value="en"><?php esc_html_e('English (default)', 'ai-post-scheduler'); ?></option>
                    <option value="es"><?php esc_html_e('Spanish', 'ai-post-scheduler'); ?></option>
                    <option value="fr"><?php esc_html_e('French', 'ai-post-scheduler'); ?></option>
                    <option value="de"><?php esc_html_e('German', 'ai-post-scheduler'); ?></option>
                    <option value="it"><?php esc_html_e('Italian', 'ai-post-scheduler'); ?></option>
                    <option value="pt"><?php esc_html_e('Portuguese', 'ai-post-scheduler'); ?></option>
                    <option value="nl"><?php esc_html_e('Dutch', 'ai-post-scheduler'); ?></option>
                    <option value="pl"><?php esc_html_e('Polish', 'ai-post-scheduler'); ?></option>
                    <option value="ru"><?php esc_html_e('Russian', 'ai-post-scheduler'); ?></option>
                    <option value="ja"><?php esc_html_e('Japanese', 'ai-post-scheduler'); ?></option>
                    <option value="ko"><?php esc_html_e('Korean', 'ai-post-scheduler'); ?></option>
                    <option value="zh"><?php esc_html_e('Chinese (Simplified)', 'ai-post-scheduler'); ?></option>
                    <option value="ar"><?php esc_html_e('Arabic', 'ai-post-scheduler'); ?></option>
                    <option value="hi"><?php esc_html_e('Hindi', 'ai-post-scheduler'); ?></option>
                    <option value="tr"><?php esc_html_e('Turkish', 'ai-post-scheduler'); ?></option>
                    <option value="sv"><?php esc_html_e('Swedish', 'ai-post-scheduler'); ?></option>
                </select>
                <p class="description"><?php esc_html_e('Language for content generated by this author. Overrides the site-wide language setting.', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="author_max_posts_per_topic"><?php esc_html_e('Max Posts per Topic', 'ai-post-scheduler'); ?></label>
                <input type="number" id="author_max_posts_per_topic" name="max_posts_per_topic" value="1" min="1" max="10">
                <p class="description"><?php esc_html_e('Maximum number of posts that can be generated from a single approved topic.', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="author_manual_post_generation_quantity"><?php esc_html_e('Manual Posts per Run', 'ai-post-scheduler'); ?></label>
                <input type="number" id="author_manual_post_generation_quantity" name="manual_post_generation_quantity" value="1" min="1" max="10">
                <p class="description"><?php esc_html_e('How many posts to generate when you manually run Generate Posts for this author.', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="author_scheduled_post_generation_quantity"><?php esc_html_e('Scheduled Posts per Run', 'ai-post-scheduler'); ?></label>
                <input type="number" id="author_scheduled_post_generation_quantity" name="scheduled_post_generation_quantity" value="1" min="1" max="10">
                <p class="description"><?php esc_html_e('How many posts to generate each time this author runs via schedule or cron.', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="topic_generation_quantity"><?php esc_html_e('Number of Topics to Generate', 'ai-post-scheduler'); ?></label>
                <input type="number" id="topic_generation_quantity" name="topic_generation_quantity" value="5" min="1" max="20">
            </div>

            <div class="form-group">
                <label for="topic_generation_frequency"><?php esc_html_e('Topic Generation Frequency', 'ai-post-scheduler'); ?></label>
                <select id="topic_generation_frequency" name="topic_generation_frequency">
                    <option value="daily"><?php esc_html_e('Daily', 'ai-post-scheduler'); ?></option>
                    <option value="weekly" selected><?php esc_html_e('Weekly', 'ai-post-scheduler'); ?></option>
                    <option value="biweekly"><?php esc_html_e('Bi-weekly', 'ai-post-scheduler'); ?></option>
                    <option value="monthly"><?php esc_html_e('Monthly', 'ai-post-scheduler'); ?></option>
                </select>
            </div>

            <!-- Topic Auto-Approval Settings -->
            <div class="form-group">
                <label for="topic_auto_approval_mode"><?php esc_html_e('Topic Auto-Approval Policy', 'ai-post-scheduler'); ?></label>
                <select id="topic_auto_approval_mode" name="topic_auto_approval_mode">
                    <option value="inherit" selected><?php esc_html_e('Use Global Settings (Settings > Authors)', 'ai-post-scheduler'); ?></option>
                    <option value="similarity"><?php esc_html_e('Custom Semantic Gate (Relevance + Duplicate Guard)', 'ai-post-scheduler'); ?></option>
                    <option value="score"><?php esc_html_e('Quality Score Threshold', 'ai-post-scheduler'); ?></option>
                    <option value="all"><?php esc_html_e('Auto-Approve All Topics', 'ai-post-scheduler'); ?></option>
                    <option value="manual"><?php esc_html_e('Manual Review (Disabled)', 'ai-post-scheduler'); ?></option>
                </select>
                <p class="description"><?php esc_html_e('Configure how generated topics for this author are evaluated for approval or rejection.', 'ai-post-scheduler'); ?></p>
                <p class="description" id="aips-auto-approval-effective-policy" style="display: none;">
                    <strong><?php esc_html_e('Effective policy:', 'ai-post-scheduler'); ?></strong>
                    <?php echo esc_html(AIPS_Author_Topic_Approval_Policy::describe_global()); ?>
                    (<a href="<?php echo esc_url(admin_url('admin.php?page=aips-settings')); ?>"><?php esc_html_e('Settings > Authors', 'ai-post-scheduler'); ?></a>)
                </p>
            </div>

            <div class="form-group" id="aips-auto-approval-score-group" style="display: none;">
                <label for="topic_auto_approval_min_score"><?php esc_html_e('Minimum Quality Score for Approval', 'ai-post-scheduler'); ?></label>
                <input type="number" id="topic_auto_approval_min_score" name="topic_auto_approval_min_score" value="70" min="1" max="100">
                <p class="description"><?php esc_html_e('Topics with an AI quality score equal to or higher than this value will be auto-approved (1–100).', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group" id="aips-auto-approval-similarity-group" style="display: none;">
                <label for="topic_auto_approval_min_relevance"><?php esc_html_e('Minimum Niche Relevance (%)', 'ai-post-scheduler'); ?></label>
                <input type="number" id="topic_auto_approval_min_relevance" name="topic_auto_approval_min_relevance" value="65" min="1" max="100">
                <p class="description"><?php esc_html_e('Topic must have at least this semantic relevance percentage to this author persona, bio, and published articles (1–100%).', 'ai-post-scheduler'); ?></p>

                <label for="topic_auto_approval_max_similarity" style="margin-top: 12px; display: block;"><?php esc_html_e('Maximum Duplicate Similarity Threshold', 'ai-post-scheduler'); ?></label>
                <input type="number" id="topic_auto_approval_max_similarity" name="topic_auto_approval_max_similarity" value="0.85" min="0.50" max="0.99" step="0.01">
                <p class="description"><?php esc_html_e('Topic duplicate similarity against existing published articles and topics must remain below this threshold (e.g. 0.85 = 85%). Topics meeting or exceeding this are auto-rejected.', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group" id="aips-auto-approval-fallback-group" style="display: none;">
                <label for="topic_auto_approval_fallback"><?php esc_html_e('Fallback for Non-Qualifying Topics', 'ai-post-scheduler'); ?></label>
                <select id="topic_auto_approval_fallback" name="topic_auto_approval_fallback">
                    <option value="smart_split" selected><?php esc_html_e('Smart Split: Auto-Reject Duplicates, Hold Low Relevance in Pending', 'ai-post-scheduler'); ?></option>
                    <option value="pending"><?php esc_html_e('Leave All in Pending (Queue for Review)', 'ai-post-scheduler'); ?></option>
                    <option value="rejected"><?php esc_html_e('Auto-Reject All Non-Qualifying', 'ai-post-scheduler'); ?></option>
                </select>
                <p class="description"><?php esc_html_e('Choose how non-qualifying topics should be handled when evaluation thresholds are not satisfied.', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label for="post_generation_frequency"><?php esc_html_e('Post Generation Frequency', 'ai-post-scheduler'); ?></label>
                <select id="post_generation_frequency" name="post_generation_frequency">
                    <option value="hourly"><?php esc_html_e('Hourly', 'ai-post-scheduler'); ?></option>
                    <option value="daily" selected><?php esc_html_e('Daily', 'ai-post-scheduler'); ?></option>
                    <option value="weekly"><?php esc_html_e('Weekly', 'ai-post-scheduler'); ?></option>
                </select>
            </div>

            <div class="form-group">
                <label>
                    <input type="checkbox" id="is_active" name="is_active" checked>
                    <?php esc_html_e('Active', 'ai-post-scheduler'); ?>
                </label>
            </div>
			<?php $feedback_scope_prefix = 'author'; include AIPS_PLUGIN_DIR . 'templates/partials/post-feedback-scope-settings.php'; ?>

            <?php
            $author_source_groups = get_terms(array(
                'taxonomy'   => 'aips_source_group',
                'hide_empty' => false,
            ));
            if (is_wp_error($author_source_groups)) {
                $author_source_groups = array();
            }
            ?>
            <div class="form-group">
                <label>
                    <input type="checkbox" id="author_include_sources" name="include_sources" value="1">
                    <?php esc_html_e('Include Sources?', 'ai-post-scheduler'); ?>
                </label>
                <p class="description"><?php esc_html_e('When enabled, active sources from the selected Source Groups will be injected into the topic generation prompt for this author. Select at least one group. Only successful snapshots matching each source URL are eligible. References do not guarantee that the AI will use or cite them.', 'ai-post-scheduler'); ?></p>
            </div>

            <div id="author-source-groups-selector" style="display:none;">
                <div class="form-group">
                    <label><?php esc_html_e('Source Groups', 'ai-post-scheduler'); ?></label>
                    <?php if (!empty($author_source_groups)): ?>
                        <div class="aips-checkbox-group">
                            <?php foreach ($author_source_groups as $asg): ?>
                                <label style="display:block; margin-bottom:4px;">
                                    <input type="checkbox"
                                        name="source_group_ids[]"
                                        class="aips-author-source-group-cb"
                                        value="<?php echo esc_attr($asg->term_id); ?>">
                                    <?php echo esc_html($asg->name); ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="description"><?php esc_html_e('Select one or more Source Groups whose active sources will be included in the topic generation prompt.', 'ai-post-scheduler'); ?></p>
                    <?php else: ?>
                        <p class="description">
                            <?php esc_html_e('No Source Groups found. Create groups on the', 'ai-post-scheduler'); ?>
                            <a href="<?php echo esc_url(AIPS_Admin_Menu_Helper::get_page_url('aips-sources')); ?>" target="_blank"><?php esc_html_e('Trusted Sources page', 'ai-post-scheduler'); ?></a>.
                        </p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="form-group">
                <label>
                    <input type="checkbox" id="author_affiliate_links_enabled" name="affiliate_links_enabled" value="1">
                    <?php esc_html_e('Inject Affiliate Links?', 'ai-post-scheduler'); ?>
                </label>
                <p class="description">
                    <?php
                    echo wp_kses(
                        sprintf(
                            /* translators: %s: link to Affiliate Links page */
                            __( 'When enabled, affiliate link mappings matching post tags will be injected into posts generated for this author. Manage mappings on the %s page.', 'ai-post-scheduler' ),
                            '<a href="' . esc_url( AIPS_Admin_Menu_Helper::get_page_url( 'affiliate_links' ) ) . '" target="_blank">' . esc_html__( 'Affiliate Links', 'ai-post-scheduler' ) . '</a>'
                        ),
                        array(
                            'a' => array(
                                'href'   => array(),
                                'target' => array(),
                            ),
                        )
                    );
                    ?>
                </p>
            </div>

            <?php
            $aips_affiliate_repo = AIPS_Container::get_instance()->make( AIPS_Affiliate_Links_Repository::class );
            $aips_affiliate_offers = $aips_affiliate_repo->get_all( false );
            ?>
            <div class="form-group" id="author_affiliate_link_override_row" style="margin-top: 10px;">
                <label for="author_affiliate_link_override_id"><strong><?php esc_html_e('Pinned Affiliate Offer (Optional):', 'ai-post-scheduler'); ?></strong></label>
                <select id="author_affiliate_link_override_id" name="affiliate_link_override_id" class="aips-form-select" style="max-width: 100%;">
                    <option value=""><?php esc_html_e('— None (Auto-match via tags/keywords/categories) —', 'ai-post-scheduler'); ?></option>
                    <?php foreach ($aips_affiliate_offers as $offer): ?>
                        <option value="<?php echo esc_attr($offer->id); ?>">
                            <?php echo esc_html((!empty($offer->label) ? $offer->label : $offer->tag) . ' (' . $offer->affiliate_url . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="description"><?php esc_html_e('Pin a specific offer to always be prioritized for posts generated for this author persona.', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group">
                <label>
                    <input type="checkbox" id="author_generate_slug" name="generate_slug" value="1">
                    <?php esc_html_e('Generate Post Slug?', 'ai-post-scheduler'); ?>
                </label>
                <p class="description"><?php esc_html_e('When enabled, an SEO-friendly URL slug will be generated for posts written by this author.', 'ai-post-scheduler'); ?></p>
            </div>

            <div class="form-group" id="author-slug-prompt-group" style="display: none;">
                <label for="author_slug_prompt"><?php esc_html_e('Slug Prompt', 'ai-post-scheduler'); ?></label>
                <textarea id="author_slug_prompt" name="slug_prompt" rows="3" placeholder="<?php esc_attr_e('Leave empty for standard SEO-optimized slug', 'ai-post-scheduler'); ?>"></textarea>
                <p class="description"><?php esc_html_e('Optional custom instructions for post slug generation.', 'ai-post-scheduler'); ?></p>
            </div>

            <!-- Images Configuration Section (Featured Image & Post Content Images) -->
            <div class="aips-form-section" style="margin-top: 20px; padding-top: 16px; border-top: 1px solid var(--aips-gray-200);">
                <h4><?php esc_html_e('Featured Image Options', 'ai-post-scheduler'); ?></h4>
                <div class="form-group">
                    <label class="aips-checkbox-label">
                        <input type="checkbox" id="author_generate_featured_image" name="generate_featured_image" value="1">
                        <?php esc_html_e('Generate Featured Image?', 'ai-post-scheduler'); ?>
                    </label>
                    <p class="description"><?php esc_html_e('If checked, a featured image will be attached to posts generated for this author.', 'ai-post-scheduler'); ?></p>
                </div>

                <div class="aips-featured-image-settings aips-author-featured-image-settings" style="display: none;">
                    <?php
                    $image_field_name_prefix = 'featured_image';
                    $image_field_id_prefix   = 'author_featured_image';
                    $image_values            = array();
                    $is_post_image           = false;
                    include AIPS_PLUGIN_DIR . 'templates/admin/partials/image-settings-field.php';
                    ?>
                </div>

                <div class="aips-post-images-section-container">
                    <div class="aips-post-images-header-row">
                        <div>
                            <h4 style="margin: 0;"><?php esc_html_e('Post Content Images', 'ai-post-scheduler'); ?></h4>
                            <p class="description"><?php esc_html_e('Configure images to be generated and distributed throughout your post content for this author.', 'ai-post-scheduler'); ?></p>
                        </div>
                        <button type="button" class="aips-btn aips-btn-secondary aips-btn-sm aips-add-post-image-btn" id="aips-author-add-post-image-btn" data-container="#aips-author-post-images-list" data-prefix="author_post_images" data-max-limit="<?php echo esc_attr(AIPS_Config::get_instance()->get_max_post_images_limit()); ?>">
                            <span class="dashicons dashicons-plus-alt2" style="vertical-align: text-top;"></span>
                            <?php esc_html_e('Add Post Image', 'ai-post-scheduler'); ?>
                        </button>
                    </div>
                    <div class="aips-post-images-list" id="aips-author-post-images-list" data-context="author">
                        <div class="aips-post-images-empty-state">
                            <span class="dashicons dashicons-format-image" style="font-size: 32px; width: 32px; height: 32px; color: var(--aips-gray-400); margin-bottom: 8px;"></span>
                            <p><?php esc_html_e('No post content images configured. Click "Add Post Image" to generate images within article sections.', 'ai-post-scheduler'); ?></p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="aips-modal-footer">
                <button type="button" class="aips-btn aips-btn-secondary aips-modal-close"><?php esc_html_e('Cancel', 'ai-post-scheduler'); ?></button>
                <button type="submit" class="aips-btn aips-btn-primary"><?php esc_html_e('Save Author', 'ai-post-scheduler'); ?></button>
            </div>
        </form>
        </div>
    </div>
</div>

<!-- Author Suggestions Modal -->
<div id="aips-suggest-authors-modal" class="aips-modal" style="display: none;" role="dialog" aria-modal="true">
    <div class="aips-modal-content aips-modal-large">
        <div class="aips-modal-header">
            <h2 class="aips-modal-title"><?php esc_html_e('Suggest Authors with AI', 'ai-post-scheduler'); ?></h2>
            <button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e('Close modal', 'ai-post-scheduler'); ?>">&times;</button>
            <p class="description">
                <?php esc_html_e('Describe your site and goals. The AI will suggest author profiles tailored to your content strategy.', 'ai-post-scheduler'); ?>
                <?php if (!empty($site_ctx['niche'])) : ?>
                    <?php esc_html_e('Fields below are pre-filled from your Site Content Strategy settings.', 'ai-post-scheduler'); ?>
                    <a href="<?php echo esc_url(AIPS_Admin_Menu_Helper::get_page_url('aips-settings', array('tab' => 'settings-content-strategy'))); ?>"><?php esc_html_e('Edit settings', 'ai-post-scheduler'); ?></a>
                <?php endif; ?>
            </p>
        </div>
        <div class="aips-modal-body">
            <form id="aips-suggest-authors-form" data-aips-async="true">
                <div class="form-group">
                    <label for="aips-suggest-site-niche"><?php esc_html_e('Site Niche / Primary Topic', 'ai-post-scheduler'); ?> *</label>
                    <input type="text" id="aips-suggest-site-niche" name="site_niche" required
                        value="<?php echo esc_attr($site_ctx['niche']); ?>"
                        placeholder="<?php esc_attr_e('e.g., WordPress development, personal finance, fitness', 'ai-post-scheduler'); ?>">
                    <p class="description"><?php esc_html_e('The main topic or industry your site covers.', 'ai-post-scheduler'); ?></p>
                </div>
                <div class="form-group">
                    <label for="aips-suggest-target-audience"><?php esc_html_e('Target Audience', 'ai-post-scheduler'); ?></label>
                    <input type="text" id="aips-suggest-target-audience" name="target_audience"
                        value="<?php echo esc_attr($site_ctx['target_audience']); ?>"
                        placeholder="<?php esc_attr_e('e.g., beginner developers, busy professionals, parents', 'ai-post-scheduler'); ?>">
                    <p class="description"><?php esc_html_e('Who are you writing for?', 'ai-post-scheduler'); ?></p>
                </div>
                <div class="form-group">
                    <label for="aips-suggest-content-goals"><?php esc_html_e('Content Goals', 'ai-post-scheduler'); ?></label>
                    <textarea id="aips-suggest-content-goals" name="content_goals" rows="3"
                        placeholder="<?php esc_attr_e('e.g., educate readers, drive product sign-ups, build a community', 'ai-post-scheduler'); ?>"><?php echo esc_textarea($site_ctx['content_goals']); ?></textarea>
                    <p class="description"><?php esc_html_e('What do you want your content to achieve?', 'ai-post-scheduler'); ?></p>
                </div>
                <div class="form-group">
                    <label for="aips-suggest-count"><?php esc_html_e('Number of Suggestions', 'ai-post-scheduler'); ?></label>
                    <select id="aips-suggest-count" name="count">
                        <option value="1">1</option>
                        <option value="2">2</option>
                        <option value="3" selected>3</option>
                        <option value="4">4</option>
                        <option value="5">5</option>
                    </select>
                </div>
                <div class="aips-modal-footer">
                    <button type="button" class="aips-btn aips-btn-secondary aips-modal-close"><?php esc_html_e('Cancel', 'ai-post-scheduler'); ?></button>
                    <button type="submit" id="aips-suggest-authors-submit" class="aips-btn aips-btn-primary">
                        <span class="dashicons dashicons-lightbulb"></span>
                        <?php esc_html_e('Generate Suggestions', 'ai-post-scheduler'); ?>
                    </button>
                </div>
            </form>

            <div id="aips-suggest-authors-results" style="display: none; margin-top: 24px;">
                <hr>
                <h3><?php esc_html_e('Suggested Authors', 'ai-post-scheduler'); ?></h3>
                <p class="description"><?php esc_html_e('Review the suggestions below. Click "Import Author" to add a suggestion as a new author profile.', 'ai-post-scheduler'); ?></p>
                <div id="aips-suggest-authors-cards"></div>
            </div>
        </div>
    </div>
</div>


<?php /* ------------------------------------------------------------------ */
/* HTML templates used by AIPS.Templates.render() in authors.js             */
/* ------------------------------------------------------------------ */ ?>

<!-- Topics List Templates -->
<script type="text/html" id="aips-tmpl-topics-table">
<table class="aips-table aips-topics-table">
    <thead>
        <tr>
            <th class="check-column"><input type="checkbox" class="aips-select-all-topics" aria-label="<?php esc_attr_e('Select all topics', 'ai-post-scheduler'); ?>"></th>
            <th class="column-topic">{{topicDetails}}</th>
            <th class="column-generated">{{generatedAtLabel}}</th>
            <th class="column-actions">{{actionsLabel}}</th>
        </tr>
    </thead>
    <tbody>
        {{rows}}
    </tbody>
</table>
</script>

<script type="text/html" id="aips-tmpl-topic-row">
<tr data-topic-id="{{id}}">
    <th class="check-column"><input type="checkbox" class="aips-topic-checkbox" value="{{id}}" aria-label="<?php esc_attr_e('Select topic', 'ai-post-scheduler'); ?>"></th>
    <td class="topic-title-cell column-topic">
        <div class="aips-topic-row">
            {{expandBtn}}
            <span class="topic-title">{{topicTitle}}</span>
            <span class="aips-topic-similarity-slot" data-topic-id="{{id}}"></span>
            {{postCountBadge}}
            {{duplicateBadge}}
            {{feedbackBadge}}
            <input type="text" class="topic-title-edit" style="display:none;" value="{{topicTitle}}">
        </div>
        {{detailContent}}
    </td>
    <td class="column-generated">{{generatedAt}}</td>
    <td class="topic-actions column-actions">
        {{actions}}
    </td>
</tr>
</script>

<script type="text/html" id="aips-tmpl-topic-detail-section">
<div class="aips-topic-detail-content" id="aips-topic-details-{{id}}" style="display:none;">
    {{content}}
</div>
</script>

<script type="text/html" id="aips-tmpl-topic-detail-item">
<div class="aips-detail-section"><strong>{{label}}:</strong> {{value}}</div>
</script>

<script type="text/html" id="aips-tmpl-topic-detail-feedback">
<div class="aips-detail-section aips-detail-feedback">
    <strong>{{label}}:</strong> <span class="aips-feedback-badge aips-feedback-badge-{{action}}">{{actionLabel}}</span>
    {{categoryBadge}} {{reason}} {{date}}
</div>
</script>

<script type="text/html" id="aips-tmpl-topic-detail-duplicate">
<div class="aips-detail-section aips-detail-duplicate">
    <strong>{{label}}:</strong> <em>{{match}}</em>
</div>
</script>

<script type="text/html" id="aips-tmpl-topic-actions-pending">
<div class="cell-actions">
    <button class="aips-btn aips-btn-sm aips-btn-secondary aips-edit-topic" data-id="{{id}}">{{editLabel}}</button>
</div>
<div class="cell-actions" style="margin-top: 6px;">
    <button class="aips-btn aips-btn-sm aips-btn-secondary aips-approve-topic" data-id="{{id}}">{{approveLabel}}</button>
    <button class="aips-btn aips-btn-sm aips-btn-secondary aips-reject-topic" data-id="{{id}}">{{rejectLabel}}</button>
</div>
</script>

<script type="text/html" id="aips-tmpl-topic-actions-approved">
<div class="cell-actions">
    <button class="aips-btn aips-btn-sm aips-btn-secondary aips-generate-post-now" data-id="{{id}}">{{generateLabel}}</button>
    <button class="aips-btn aips-btn-sm aips-btn-ghost aips-edit-topic" data-id="{{id}}">{{editLabel}}</button>
</div>
</script>

<script type="text/html" id="aips-tmpl-topic-actions-rejected">
<div class="cell-actions">
    <button class="aips-btn aips-btn-sm aips-btn-ghost aips-edit-topic" data-id="{{id}}">{{editLabel}}</button>
</div>
</script>

<script type="text/html" id="aips-tmpl-topic-actions-needs-attention">
<div class="cell-actions">
    <button class="aips-btn aips-btn-sm aips-btn-secondary aips-edit-topic" data-id="{{id}}">{{editLabel}}</button>
</div>
<div class="cell-actions" style="margin-top: 6px;">
    <button class="aips-btn aips-btn-sm aips-btn-secondary aips-approve-topic" data-id="{{id}}">{{approveLabel}}</button>
    <button class="aips-btn aips-btn-sm aips-btn-secondary aips-reject-topic" data-id="{{id}}">{{rejectLabel}}</button>
</div>
</script>

<!-- Feedback Tab Templates -->
<script type="text/html" id="aips-tmpl-feedback-table">
<table class="aips-table aips-feedback-table">
    <thead>
        <tr>
            <th class="check-column"><input type="checkbox" class="aips-select-all-feedback" aria-label="<?php esc_attr_e('Select all feedback', 'ai-post-scheduler'); ?>"></th>
            <th class="column-topic">{{topicLabel}}</th>
            <th class="column-action">{{actionLabel}}</th>
            <th class="column-reason">{{reasonLabel}}</th>
            <th class="column-user">{{userLabel}}</th>
            <th class="column-date">{{dateLabel}}</th>
        </tr>
    </thead>
    <tbody>
        {{rows}}
    </tbody>
</table>
</script>

<script type="text/html" id="aips-tmpl-feedback-row">
<tr>
    <th class="check-column"><input type="checkbox" class="aips-feedback-checkbox" value="{{id}}" aria-label="<?php esc_attr_e('Select feedback', 'ai-post-scheduler'); ?>"></th>
    <td>{{topicTitle}}</td>
    <td><span class="aips-status aips-status-{{action}}">{{action}}</span></td>
    <td>{{reason}}</td>
    <td>{{userName}}</td>
    <td>{{date}}</td>
</tr>
</script>

<!-- Topic Logs Modal Templates -->
<script type="text/html" id="aips-tmpl-topic-logs-table">
<table class="wp-list-table widefat fixed striped">
    <thead>
        <tr>
            <th>{{actionLabel}}</th>
            <th>{{userLabel}}</th>
            <th>{{dateLabel}}</th>
            <th>{{detailsLabel}}</th>
        </tr>
    </thead>
    <tbody>
        {{rows}}
    </tbody>
</table>
</script>

<script type="text/html" id="aips-tmpl-topic-log-row">
<tr>
    <td><span class="aips-status aips-status-{{action}}">{{action}}</span></td>
    <td>{{userName}}</td>
    <td>{{date}}</td>
    <td>{{notes}}</td>
</tr>
</script>

<!-- Topic Posts Modal Templates -->
<script type="text/html" id="aips-tmpl-topic-posts-table">
<table class="wp-list-table widefat fixed striped">
    <thead>
        <tr>
            <th>{{idLabel}}</th>
            <th>{{titleLabel}}</th>
            <th>{{generatedLabel}}</th>
            <th>{{publishedLabel}}</th>
            <th>{{actionsLabel}}</th>
        </tr>
    </thead>
    <tbody>
        {{rows}}
    </tbody>
</table>
</script>

<script type="text/html" id="aips-tmpl-topic-post-row">
<tr>
    <td>{{postId}}</td>
    <td>{{postTitle}}</td>
    <td>{{dateGenerated}}</td>
    <td>{{datePublished}}</td>
    <td>{{actions}}</td>
</tr>
</script>

<!-- Generation Queue Tab Templates -->
<script type="text/html" id="aips-tmpl-queue-table">
<table class="aips-table aips-queue-table">
    <thead>
        <tr>
            <th scope="col" style="width: 30px;"><input type="checkbox" class="aips-queue-select-all" aria-label="<?php esc_attr_e('Select all queued topics', 'ai-post-scheduler'); ?>"></th>
            <th scope="col">{{titleLabel}}</th>
            <th scope="col">{{authorLabel}}</th>
            <th scope="col">{{fieldLabel}}</th>
            <th scope="col">{{dateLabel}}</th>
        </tr>
    </thead>
    <tbody>
        {{rows}}
    </tbody>
</table>
</script>

<script type="text/html" id="aips-tmpl-queue-row">
<tr>
    <td><input type="checkbox" class="aips-queue-topic-checkbox" value="{{id}}" aria-label="<?php esc_attr_e('Select queued topic', 'ai-post-scheduler'); ?>"></td>
    <td><span class="cell-primary">{{title}}</span></td>
    <td>{{author}}</td>
    <td>{{field}}</td>
    <td><div class="cell-meta">{{date}}</div></td>
</tr>
</script>

<!-- Pagination Template -->
<script type="text/html" id="aips-tmpl-queue-pagination">
<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-queue-page-link" data-page="{{prevPage}}" {{prevDisabled}} aria-label="<?php echo esc_attr__( 'Previous page', 'ai-post-scheduler' ); ?>"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span></button>
<span class="aips-history-page-numbers">
    {{pages}}
</span>
<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-queue-page-link" data-page="{{nextPage}}" {{nextDisabled}} aria-label="<?php echo esc_attr__( 'Next page', 'ai-post-scheduler' ); ?>"><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></button>
</script>
<?php /* ------------------------------------------------------------------ */
/* HTML template used by AIPS.Templates.renderRaw() in authors.js          */
/* The {{token}} placeholders are replaced at run-time with data from the   */
/* AI-generated suggestion object; values are escaped by the template       */
/* engine so keep the markup as-is.                                         */
/* ------------------------------------------------------------------ */ ?>
<script type="text/html" id="aips-tmpl-suggestion-card">
<div class="aips-suggestion-card">
    <div class="aips-suggestion-card-header">
        <div class="aips-suggestion-card-identity">
            <h4 class="aips-suggestion-card-name">{{name}}</h4>
            <span class="aips-badge aips-badge-neutral">{{field_niche}}</span>
        </div>
        <button type="button"
                class="aips-btn aips-btn-sm aips-btn-primary aips-import-suggested-author"
                data-index="{{index}}"
                aria-label="{{importAriaLabel}}">
            <span class="dashicons dashicons-download" aria-hidden="true"></span>
            {{importLabel}}
        </button>
    </div>
    <p class="aips-suggestion-card-description">{{description}}</p>
    <div class="aips-suggestion-card-meta">{{meta}}</div>
</div>
</script>

<?php /* Template for a single meta row inside the suggestion card */ ?>
<script type="text/html" id="aips-tmpl-suggestion-meta-row">
<span class="aips-suggestion-meta-row"><strong>{{label}}:</strong> {{value}}</span>
</script>

	<?php include AIPS_PLUGIN_DIR . 'templates/admin/partials/post-image-card-template.php'; ?>
	<?php include AIPS_PLUGIN_DIR . 'templates/partials/ai-assistance.php'; ?>

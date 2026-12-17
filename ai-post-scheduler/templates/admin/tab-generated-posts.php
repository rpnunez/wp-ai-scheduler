<?php
/**
 * Generated Posts Tab Template
 *
 * Tab 1 panel for the Content admin page.
 * Displays published/completed AI-generated posts.
 *
 * @var AIPS_Generated_Posts_Controller $controller
 * @var array $authors
 * @var array $templates
 * @var int $author_id
 * @var int $template_id
 * @var int $campaign_id
 * @var string $search_query
 * @var array $posts_data
 * @var array $history
 * @var int $current_page
 * @var array $selectable_post_types
 * @var string $post_type_filter
 *
 * @package AI_Post_Scheduler
 * @since 2.0.0
 */

if (!defined('ABSPATH')) {
	exit;
}
?>
			<!-- Filter Bar -->
				<div class="aips-filter-bar">
					<form method="get" class="search-form aips-filter-form">
						<input type="hidden" name="page" value="aips-generated-posts">
						<input type="hidden" name="tab" value="aips-generated-posts">
						<div class="aips-filter-left">
							<?php if (!empty($authors)): ?>
							<label class="screen-reader-text" for="aips-filter-author"><?php esc_html_e('Filter by Author:', 'ai-post-scheduler'); ?></label>
							<select name="author_id" id="aips-filter-author" class="aips-form-select">
								<option value=""><?php esc_html_e('All Authors', 'ai-post-scheduler'); ?></option>
								<?php foreach ($authors as $a): ?>
								<option value="<?php echo esc_attr($a->id); ?>" <?php selected($author_id, $a->id); ?>>
									<?php echo esc_html($a->name); ?>
								</option>
								<?php endforeach; ?>
							</select>
							<?php endif; ?>
							<?php if (!empty($templates)): ?>
							<label class="screen-reader-text" for="aips-filter-template-generated"><?php esc_html_e('Filter by Template:', 'ai-post-scheduler'); ?></label>
							<select name="template_id" id="aips-filter-template-generated" class="aips-form-select">
								<option value=""><?php esc_html_e('All Templates', 'ai-post-scheduler'); ?></option>
								<?php foreach ($templates as $template): ?>
								<option value="<?php echo esc_attr($template->id); ?>" <?php selected($template_id, $template->id); ?>>
									<?php echo esc_html($template->name); ?>
								</option>
								<?php endforeach; ?>
							</select>
							<?php endif; ?>
							<?php if (!empty($campaigns)): ?>
							<label class="screen-reader-text" for="aips-filter-campaign-generated"><?php esc_html_e('Filter by Campaign:', 'ai-post-scheduler'); ?></label>
							<select name="campaign_id" id="aips-filter-campaign-generated" class="aips-form-select">
								<option value=""><?php esc_html_e('All Campaigns', 'ai-post-scheduler'); ?></option>
								<?php foreach ($campaigns as $campaign): ?>
								<option value="<?php echo esc_attr($campaign->id); ?>" <?php selected($campaign_id, $campaign->id); ?>>
									<?php echo esc_html($campaign->name); ?><?php echo !empty($campaign->is_archived) ? esc_html__(' (Archived)', 'ai-post-scheduler') : ''; ?>
								</option>
								<?php endforeach; ?>
							</select>
							<?php endif; ?>
							<?php if (!empty($post_feedback_enabled)): ?>
							<label class="screen-reader-text" for="aips-filter-feedback"><?php esc_html_e('Filter by feedback', 'ai-post-scheduler'); ?></label>
							<select name="feedback" id="aips-filter-feedback" class="aips-form-select">
								<option value=""><?php esc_html_e('All Feedback', 'ai-post-scheduler'); ?></option>
								<option value="liked" <?php selected($feedback_filter, 'liked'); ?>><?php esc_html_e('Liked', 'ai-post-scheduler'); ?></option>
								<option value="disliked" <?php selected($feedback_filter, 'disliked'); ?>><?php esc_html_e('Disliked', 'ai-post-scheduler'); ?></option>
								<option value="unrated" <?php selected($feedback_filter, 'unrated'); ?>><?php esc_html_e('No Feedback', 'ai-post-scheduler'); ?></option>
							</select>
							<?php endif; ?>
							<?php if (!empty($selectable_post_types)): ?>
							<label class="screen-reader-text" for="aips-filter-post-type-generated"><?php esc_html_e('Filter by Post Type:', 'ai-post-scheduler'); ?></label>
							<select name="post_type" id="aips-filter-post-type-generated" class="aips-form-select">
								<option value=""><?php esc_html_e('All Post Types', 'ai-post-scheduler'); ?></option>
								<?php foreach ($selectable_post_types as $post_type_key => $post_type_info): ?>
								<option value="<?php echo esc_attr($post_type_key); ?>" <?php selected($post_type_filter, $post_type_key); ?>>
									<?php echo esc_html($post_type_info['label']); ?>
								</option>
								<?php endforeach; ?>
							</select>
							<?php endif; ?>
							<button type="submit" id="aips-filter-submit" class="aips-btn aips-btn-sm aips-btn-secondary">
								<span class="dashicons dashicons-filter" aria-hidden="true"></span>
								<?php esc_html_e('Filter', 'ai-post-scheduler'); ?>
							</button>
							<?php if (!empty($author_id) || !empty($template_id) || !empty($campaign_id) || !empty($feedback_filter) || !empty($post_type_filter)): ?>
							<a href="<?php echo esc_url(remove_query_arg(array('author_id', 'template_id', 'campaign_id', 'feedback', 'post_type', 'generated_paged'))); ?>" class="aips-btn aips-btn-sm aips-btn-ghost" title="<?php esc_attr_e('Clear filters', 'ai-post-scheduler'); ?>" aria-label="<?php esc_attr_e('Clear filters', 'ai-post-scheduler'); ?>"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span></a>
							<?php endif; ?>
						</div>
						<div class="aips-filter-right">
							<label class="screen-reader-text" for="post-search-input"><?php esc_html_e('Search Posts:', 'ai-post-scheduler'); ?></label>
							<input type="search" id="post-search-input" name="s" value="<?php echo esc_attr($search_query); ?>" class="aips-form-input" placeholder="<?php esc_attr_e('Search posts...', 'ai-post-scheduler'); ?>">
							<button type="submit" class="aips-btn aips-btn-sm aips-btn-secondary">
								<span class="dashicons dashicons-search" aria-hidden="true"></span>
								<?php esc_html_e('Search', 'ai-post-scheduler'); ?>
							</button>
							<?php if (!empty($search_query)): ?>
							<a href="<?php echo esc_url(remove_query_arg(array('s', 'generated_paged'))); ?>" class="aips-btn aips-btn-sm aips-btn-ghost" title="<?php esc_attr_e('Clear search', 'ai-post-scheduler'); ?>" aria-label="<?php esc_attr_e('Clear search', 'ai-post-scheduler'); ?>"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span></a>
							<?php endif; ?>
						</div>
					</form>
				</div>

				<?php if (!empty($posts_data)): ?>
				<!-- Bulk Actions Toolbar -->
				<div class="aips-panel-toolbar">
					<div class="aips-toolbar-left aips-btn-group aips-btn-group-inline">
						<select id="aips-generated-bulk-action" class="aips-form-select">
							<option value=""><?php esc_html_e('Bulk actions', 'ai-post-scheduler'); ?></option>
							<option value="trash"><?php esc_html_e('Move to Trash', 'ai-post-scheduler'); ?></option>
						</select>
						<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary" id="aips-generated-bulk-apply"><?php esc_html_e('Apply', 'ai-post-scheduler'); ?></button>
					</div>
				</div>
				<?php endif; ?>

				<!-- Generated posts table -->
				<div class="aips-panel-body no-padding">
					<?php if (!empty($post_feedback_enabled) && !empty($posts_data)): ?>
					<div class="tablenav top aips-post-feedback-bulk">
						<select id="aips-post-feedback-bulk-action"><option value=""><?php esc_html_e('Feedback bulk action', 'ai-post-scheduler'); ?></option><option value="liked"><?php esc_html_e('Like', 'ai-post-scheduler'); ?></option><option value="disliked"><?php esc_html_e('Dislike', 'ai-post-scheduler'); ?></option><option value="cleared"><?php esc_html_e('Clear Feedback', 'ai-post-scheduler'); ?></option></select>
						<span class="aips-post-feedback-bulk-details" hidden>
							<label class="screen-reader-text" for="aips-post-feedback-bulk-reason"><?php esc_html_e('Feedback reason', 'ai-post-scheduler'); ?></label>
							<select id="aips-post-feedback-bulk-reason"><option value=""><?php esc_html_e('No reason', 'ai-post-scheduler'); ?></option></select>
							<label class="screen-reader-text" for="aips-post-feedback-bulk-comment"><?php esc_html_e('Feedback comment', 'ai-post-scheduler'); ?></label>
							<input type="text" id="aips-post-feedback-bulk-comment" maxlength="2000" placeholder="<?php esc_attr_e('Optional comment', 'ai-post-scheduler'); ?>">
						</span>
						<button type="button" id="aips-post-feedback-bulk-apply" class="button"><?php esc_html_e('Apply', 'ai-post-scheduler'); ?></button>
					</div>
					<?php endif; ?>
					<?php if (!empty($posts_data)): ?>
					<table class="aips-table">
						<thead>
							<tr>
								<th scope="col" class="manage-column column-cb check-column"><input type="checkbox" id="aips-generated-cb-all"></th>
								<th scope="col"><?php esc_html_e('Title', 'ai-post-scheduler'); ?></th>
								<th scope="col"><?php esc_html_e('Type', 'ai-post-scheduler'); ?></th>
								<th scope="col"><?php esc_html_e('Scheduled', 'ai-post-scheduler'); ?></th>
								<th scope="col"><?php esc_html_e('Published', 'ai-post-scheduler'); ?></th>
								<th scope="col"><?php esc_html_e('Generated', 'ai-post-scheduler'); ?></th>
								<th scope="col"><?php esc_html_e('Actions', 'ai-post-scheduler'); ?></th>
								<?php if (!empty($post_feedback_enabled)): ?><th scope="col"><?php esc_html_e('Feedback', 'ai-post-scheduler'); ?></th><?php endif; ?>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($posts_data as $post_data): ?>
							<tr>
								<th scope="row" class="check-column"><input type="checkbox" class="aips-generated-cb aips-generated-post-checkbox" value="<?php echo esc_attr(!empty($post_data['post_id']) ? $post_data['post_id'] : (!empty($post_data['id']) ? $post_data['id'] : '')); ?>"></th>
								<td>
									<a href="<?php echo esc_url($post_data['edit_link']); ?>" class="cell-primary">
										<?php echo esc_html($post_data['title']); ?>
									</a>
									<span class="aips-cell-source"><?php echo esc_html($post_data['source']); ?></span>
								</td>
								<td>
									<?php $post_type_obj = get_post_type_object($post_data['post_type']); ?>
									<span class="aips-badge aips-badge-neutral">
										<?php echo esc_html($post_type_obj ? $post_type_obj->labels->singular_name : $post_data['post_type']); ?>
									</span>
								</td>
								<td>
									<div class="cell-meta">
										<?php echo esc_html($post_data['date_scheduled']); ?>
									</div>
								</td>
								<td>
									<div class="cell-meta">
										<?php echo esc_html($post_data['date_published']); ?>
									</div>
								</td>
								<td>
									<div class="cell-meta">
										<?php echo esc_html($post_data['date_generated']); ?>
									</div>
								</td>
								<td>
									<div class="cell-actions">
										<div class="aips-row-action-group">
											<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-edit-post"
												data-edit-url="<?php echo esc_url($post_data['edit_link']); ?>"
												title="<?php esc_attr_e('Edit this post', 'ai-post-scheduler'); ?>">
												<span class="dashicons dashicons-edit" aria-hidden="true"></span>
												<?php esc_html_e('Edit', 'ai-post-scheduler'); ?>
											</button>
											<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-ai-edit-btn"
												data-post-id="<?php echo esc_attr($post_data['post_id']); ?>"
												data-history-id="<?php echo esc_attr($post_data['history_id']); ?>"
												title="<?php esc_attr_e('AI Edit — Regenerate post components (title, excerpt, content, image) with AI', 'ai-post-scheduler'); ?>">
												<span class="dashicons dashicons-update" aria-hidden="true"></span>
												<?php esc_html_e('AI Edit', 'ai-post-scheduler'); ?>
											</button>
											<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-row-action-overflow-toggle"
												aria-haspopup="true"
												aria-expanded="false"
												aria-controls="aips-generated-row-actions-<?php echo esc_attr($post_data['post_id']); ?>"
												title="<?php esc_attr_e('More actions', 'ai-post-scheduler'); ?>">
												<span class="screen-reader-text"><?php esc_html_e('More actions', 'ai-post-scheduler'); ?></span>
											</button>
										</div>
										<div id="aips-generated-row-actions-<?php echo esc_attr($post_data['post_id']); ?>" class="aips-row-action-menu" hidden>
											<button type="button" class="aips-row-action-item aips-preview-post"
												data-post-id="<?php echo esc_attr($post_data['post_id']); ?>"
												title="<?php esc_attr_e('Preview this post', 'ai-post-scheduler'); ?>">
												<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
												<span><?php esc_html_e('Preview', 'ai-post-scheduler'); ?></span>
											</button>
											<?php
												$history_url = AIPS_Admin_Menu_Helper::get_page_url('history', array_filter(array(
													'history_id' => !empty($post_data['history_id']) ? absint($post_data['history_id']) : 0,
													'post_id'    => !empty($post_data['post_id']) ? absint($post_data['post_id']) : 0,
												)));
											?>
											<a class="aips-row-action-item aips-open-history-modal"
												href="<?php echo esc_url($history_url); ?>"
												data-history-id="<?php echo esc_attr($post_data['history_id']); ?>"
												data-post-id="<?php echo esc_attr($post_data['post_id']); ?>"
												title="<?php esc_attr_e('View history for this post', 'ai-post-scheduler'); ?>">
												<span class="dashicons dashicons-backup" aria-hidden="true"></span>
												<span><?php esc_html_e('History', 'ai-post-scheduler'); ?></span>
											</a>
											<button type="button" class="aips-row-action-item aips-view-session"
												data-history-id="<?php echo esc_attr($post_data['history_id']); ?>"
												title="<?php esc_attr_e('View Session', 'ai-post-scheduler'); ?>">
												<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
												<span><?php esc_html_e('View Session', 'ai-post-scheduler'); ?></span>
											</button>
										</div>
									</div>
								</td>
								<?php if (!empty($post_feedback_enabled)): ?><td><?php $post_id = $post_data['post_id']; $feedback = $post_data['feedback']; include AIPS_PLUGIN_DIR . 'templates/partials/post-feedback-controls.php'; ?></td><?php endif; ?>
							</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<?php else: ?>
						<?php if (!empty($search_query)): ?>
						<div class="aips-empty-state">
							<div class="dashicons dashicons-search aips-empty-state-icon" aria-hidden="true"></div>
							<h3 class="aips-empty-state-title"><?php esc_html_e('No Posts Found', 'ai-post-scheduler'); ?></h3>
							<p class="aips-empty-state-description"><?php esc_html_e('No generated posts match your search criteria. Try a different search term.', 'ai-post-scheduler'); ?></p>
							<div class="aips-empty-state-actions">
								<a href="<?php echo esc_url(remove_query_arg(array('s', 'generated_paged'))); ?>" class="aips-btn aips-btn-primary">
									<span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
									<?php esc_html_e('Clear Search', 'ai-post-scheduler'); ?>
								</a>
							</div>
						</div>
						<?php else: ?>
						<div class="aips-empty-state">
							<div class="dashicons dashicons-admin-post aips-empty-state-icon" aria-hidden="true"></div>
							<h3 class="aips-empty-state-title"><?php esc_html_e('No Generated Posts', 'ai-post-scheduler'); ?></h3>
							<p class="aips-empty-state-description"><?php esc_html_e('No generated posts found. Start creating content by setting up templates and schedules.', 'ai-post-scheduler'); ?></p>
							<div class="aips-empty-state-actions">
								<a href="<?php echo esc_url(AIPS_Admin_Menu_Helper::get_page_url('templates')); ?>" class="aips-btn aips-btn-primary">
									<span class="dashicons dashicons-plus-alt" aria-hidden="true"></span>
									<?php esc_html_e('Create Template', 'ai-post-scheduler'); ?>
								</a>
								<a href="<?php echo esc_url(AIPS_Admin_Menu_Helper::get_page_url('schedule')); ?>" class="aips-btn aips-btn-secondary">
									<span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>
									<?php esc_html_e('Manage Schedules', 'ai-post-scheduler'); ?>
								</a>
							</div>
						</div>
						<?php endif; ?>
					<?php endif; ?>
				</div>

				<!-- Table footer -->
				<div class="tablenav">
					<span class="aips-table-footer-count">
						<?php printf( esc_html( _n( '%s post', '%s posts', $history['total'], 'ai-post-scheduler' ) ), number_format_i18n( $history['total'] ) ); ?>
					</span>
					<?php if ($history['pages'] > 1): ?>
					<?php
					$current = (int) $current_page;
					$pages = (int) $history['pages'];
					$start = max(1, $current - 3);
					$end = min($pages, $current + 3);
					$base_url = AIPS_Admin_Menu_Helper::get_page_url('generated_posts');
					$build_generated_posts_page_url = static function($page_number) use ($base_url, $author_id, $template_id, $campaign_id, $feedback_filter, $post_type_filter, $search_query) {
						return add_query_arg(array_filter(array(
							'generated_paged' => absint($page_number),
							'author_id' => $author_id ? $author_id : false,
							'template_id' => $template_id ? $template_id : false,
							'campaign_id' => $campaign_id ? $campaign_id : false,
							'feedback' => $feedback_filter ? $feedback_filter : false,
							'post_type' => $post_type_filter ? $post_type_filter : false,
							's' => $search_query ? $search_query : false,
						)), $base_url);
					};
					?>
					<div class="aips-history-pagination-links">
						<?php if ($current > 1): ?>
							<a class="aips-btn aips-btn-sm aips-btn-secondary aips-history-page-prev" href="<?php echo esc_url($build_generated_posts_page_url($current - 1)); ?>" aria-label="<?php esc_attr_e('Previous page', 'ai-post-scheduler'); ?>">
								<span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
							</a>
						<?php else: ?>
							<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-history-page-prev" disabled aria-label="<?php esc_attr_e('Previous page', 'ai-post-scheduler'); ?>">
								<span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
							</button>
						<?php endif; ?>

						<span class="aips-history-page-numbers">
							<?php if ($start > 1): ?>
								<a class="aips-btn aips-btn-sm aips-btn-secondary aips-history-page-link" href="<?php echo esc_url($build_generated_posts_page_url(1)); ?>">1</a>
								<?php if ($start > 2): ?><span class="aips-history-page-ellipsis">…</span><?php endif; ?>
							<?php endif; ?>

							<?php for ($p = $start; $p <= $end; $p++): ?>
								<?php if ($p === $current): ?>
									<span class="aips-btn aips-btn-sm aips-btn-primary" aria-current="page"><?php echo esc_html($p); ?></span>
								<?php else: ?>
									<a class="aips-btn aips-btn-sm aips-btn-secondary aips-history-page-link" href="<?php echo esc_url($build_generated_posts_page_url($p)); ?>"><?php echo esc_html($p); ?></a>
								<?php endif; ?>
							<?php endfor; ?>

							<?php if ($end < $pages): ?>
								<?php if ($end < $pages - 1): ?><span class="aips-history-page-ellipsis">…</span><?php endif; ?>
								<a class="aips-btn aips-btn-sm aips-btn-secondary aips-history-page-link" href="<?php echo esc_url($build_generated_posts_page_url($pages)); ?>"><?php echo esc_html($pages); ?></a>
							<?php endif; ?>
						</span>

						<?php if ($current < $pages): ?>
							<a class="aips-btn aips-btn-sm aips-btn-secondary aips-history-page-next" href="<?php echo esc_url($build_generated_posts_page_url($current + 1)); ?>" aria-label="<?php esc_attr_e('Next page', 'ai-post-scheduler'); ?>">
								<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
							</a>
						<?php else: ?>
							<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-history-page-next" disabled aria-label="<?php esc_attr_e('Next page', 'ai-post-scheduler'); ?>">
								<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
							</button>
						<?php endif; ?>
					</div>
					<?php endif; ?>
				</div>

<?php
/**
 * Partial Generations Tab Template
 *
 * Tab 2 panel for the Content admin page.
 * Displays posts with one or more missing generated components.
 *
 * @var AIPS_Generated_Posts_Controller $controller
 * @var array $authors
 * @var array $templates
 * @var int $author_id
 * @var int $template_id
 * @var string $search_query
 * @var array $partial_posts_data
 * @var array $partial_generations
 * @var int $partial_current_page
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
						<input type="hidden" name="tab" value="aips-partial-generations">
						<div class="aips-filter-left">
							<?php if (!empty($authors)): ?>
							<label class="screen-reader-text" for="aips-filter-author-partial"><?php esc_html_e('Filter by Author:', 'ai-post-scheduler'); ?></label>
							<select name="author_id" id="aips-filter-author-partial" class="aips-form-select">
								<option value=""><?php esc_html_e('All Authors', 'ai-post-scheduler'); ?></option>
								<?php foreach ($authors as $a): ?>
								<option value="<?php echo esc_attr($a->id); ?>" <?php selected($author_id, $a->id); ?>>
									<?php echo esc_html($a->name); ?>
								</option>
								<?php endforeach; ?>
							</select>
							<?php endif; ?>
							<?php if (!empty($templates)): ?>
							<label class="screen-reader-text" for="aips-filter-template-partial"><?php esc_html_e('Filter by Template:', 'ai-post-scheduler'); ?></label>
							<select name="template_id" id="aips-filter-template-partial" class="aips-form-select">
								<option value=""><?php esc_html_e('All Templates', 'ai-post-scheduler'); ?></option>
								<?php foreach ($templates as $template): ?>
								<option value="<?php echo esc_attr($template->id); ?>" <?php selected($template_id, $template->id); ?>>
									<?php echo esc_html($template->name); ?>
								</option>
								<?php endforeach; ?>
							</select>
							<?php endif; ?>
							<?php if (!empty($selectable_post_types)): ?>
							<label class="screen-reader-text" for="aips-filter-post-type-partial"><?php esc_html_e('Filter by Post Type:', 'ai-post-scheduler'); ?></label>
							<select name="post_type" id="aips-filter-post-type-partial" class="aips-form-select">
								<option value=""><?php esc_html_e('All Post Types', 'ai-post-scheduler'); ?></option>
								<?php foreach ($selectable_post_types as $post_type_key => $post_type_info): ?>
								<option value="<?php echo esc_attr($post_type_key); ?>" <?php selected($post_type_filter, $post_type_key); ?>>
									<?php echo esc_html($post_type_info['label']); ?>
								</option>
								<?php endforeach; ?>
							</select>
							<?php endif; ?>
							<button type="submit" class="aips-btn aips-btn-sm aips-btn-secondary">
								<span class="dashicons dashicons-filter"></span>
								<?php esc_html_e('Filter', 'ai-post-scheduler'); ?>
							</button>
							<?php if (!empty($author_id) || !empty($template_id) || !empty($post_type_filter)): ?>
							<a href="<?php echo esc_url(remove_query_arg(array('author_id', 'template_id', 'post_type', 'partial_paged'))); ?>" class="aips-btn aips-btn-sm aips-btn-ghost" title="<?php esc_attr_e('Clear filters', 'ai-post-scheduler'); ?>" aria-label="<?php esc_attr_e('Clear filters', 'ai-post-scheduler'); ?>"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span></a>
							<?php endif; ?>
						</div>
						<div class="aips-filter-right">
							<label class="screen-reader-text" for="aips-partial-search-input"><?php esc_html_e('Search Posts:', 'ai-post-scheduler'); ?></label>
							<input type="search" id="aips-partial-search-input" name="s" value="<?php echo esc_attr($search_query); ?>" class="aips-form-input" placeholder="<?php esc_attr_e('Search posts...', 'ai-post-scheduler'); ?>">
							<button type="submit" class="aips-btn aips-btn-sm aips-btn-secondary">
								<span class="dashicons dashicons-search"></span>
								<?php esc_html_e('Search', 'ai-post-scheduler'); ?>
							</button>
							<?php if (!empty($search_query)): ?>
							<a href="<?php echo esc_url(remove_query_arg(array('s', 'partial_paged'))); ?>" class="aips-btn aips-btn-sm aips-btn-ghost" title="<?php esc_attr_e('Clear search', 'ai-post-scheduler'); ?>" aria-label="<?php esc_attr_e('Clear search', 'ai-post-scheduler'); ?>"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span></a>
							<?php endif; ?>
						</div>
					</form>
				</div>

				<?php if (!empty($partial_posts_data)): ?>
				<!-- Bulk Actions Toolbar -->
				<div class="aips-panel-toolbar">
					<div class="aips-toolbar-left aips-btn-group aips-btn-group-inline">
						<select id="aips-partial-bulk-action" class="aips-form-select">
							<option value=""><?php esc_html_e('Bulk actions', 'ai-post-scheduler'); ?></option>
							<option value="regenerate_missing"><?php esc_html_e('Regenerate Missing', 'ai-post-scheduler'); ?></option>
							<option value="mark_complete"><?php esc_html_e('Mark as Complete', 'ai-post-scheduler'); ?></option>
							<option value="delete"><?php esc_html_e('Delete', 'ai-post-scheduler'); ?></option>
						</select>
						<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary" id="aips-partial-bulk-apply"><?php esc_html_e('Apply', 'ai-post-scheduler'); ?></button>
					</div>
				</div>
				<?php endif; ?>

				<!-- Partial Generations table -->
				<div class="aips-panel-body no-padding">
					<?php if (!empty($partial_posts_data)): ?>
					<table class="aips-table">
						<thead>
							<tr>
								<th scope="col" class="manage-column column-cb check-column"><input type="checkbox" id="aips-partial-cb-all"></th>
								<th scope="col"><?php esc_html_e('Title', 'ai-post-scheduler'); ?></th>
								<th scope="col"><?php esc_html_e('Type', 'ai-post-scheduler'); ?></th>
								<th scope="col"><?php esc_html_e('Missing Components', 'ai-post-scheduler'); ?></th>
								<th scope="col"><?php esc_html_e('State', 'ai-post-scheduler'); ?></th>

								<th scope="col"><?php esc_html_e('Status', 'ai-post-scheduler'); ?></th>
								<th scope="col"><?php esc_html_e('Updated', 'ai-post-scheduler'); ?></th>
								<th scope="col"><?php esc_html_e('Generated', 'ai-post-scheduler'); ?></th>
								<th scope="col"><?php esc_html_e('Actions', 'ai-post-scheduler'); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($partial_posts_data as $post_data): ?>
							<tr data-post-id="<?php echo esc_attr($post_data['post_id']); ?>">
								<th scope="row" class="check-column"><input type="checkbox" class="aips-partial-cb" value="<?php echo esc_attr(!empty($post_data['post_id']) ? $post_data['post_id'] : (!empty($post_data['id']) ? $post_data['id'] : '')); ?>"></th>
								<td>
									<a href="<?php echo esc_url($post_data['edit_link']); ?>" class="cell-primary">
										<?php echo esc_html($post_data['title']); ?>
									</a>
									<span class="aips-cell-source"><?php echo esc_html($post_data['source']); ?></span>
								</td>
								<td>
									<?php $post_type_obj = !empty($post_data['post_type']) ? get_post_type_object($post_data['post_type']) : null; ?>
									<span class="aips-badge aips-badge-neutral">
										<?php echo esc_html($post_type_obj ? $post_type_obj->labels->singular_name : ($post_data['post_type'] ?: '—')); ?>
									</span>
								</td>
								<td class="aips-partial-missing-cell">
									<?php if (!empty($post_data['missing_components'])): ?>
										<?php foreach ($post_data['missing_components'] as $component_label): ?>
										<span class="aips-badge aips-badge-warning"><?php echo esc_html($component_label); ?></span>
										<?php endforeach; ?>
									<?php else: ?>
										<span class="aips-badge aips-badge-success"><?php esc_html_e('Resolved', 'ai-post-scheduler'); ?></span>
									<?php endif; ?>
									<?php if (!empty($post_data['placeholder_components'])): ?>
										<div class="aips-partial-placeholders" style="margin-top: 4px;">
											<span class="aips-badge aips-badge-info" title="<?php esc_attr_e('Fallback placeholder used for component(s)', 'ai-post-scheduler'); ?>">
												<?php
												echo esc_html(sprintf(
													/* translators: %s: comma-separated component keys */
													__('Placeholder: %s', 'ai-post-scheduler'),
													implode(', ', $post_data['placeholder_components'])
												));
												?>
											</span>
										</div>
									<?php endif; ?>
								</td>
								<td class="aips-partial-state-cell">
									<?php
									$gen_state = !empty($post_data['generation_state']) ? (string) $post_data['generation_state'] : 'partial_retryable';
									if ('complete' === $gen_state && empty($post_data['is_currently_incomplete'])) :
									?>
										<span class="aips-badge aips-badge-success"><?php esc_html_e('Complete', 'ai-post-scheduler'); ?></span>
									<?php elseif ('partial_exhausted' === $gen_state) : ?>
										<span class="aips-badge aips-badge-error"><?php esc_html_e('Exhausted', 'ai-post-scheduler'); ?></span>
									<?php else : ?>
										<span class="aips-badge aips-badge-warning"><?php esc_html_e('Retryable', 'ai-post-scheduler'); ?></span>
									<?php endif; ?>
									<?php if (!empty($post_data['retry_count']) || (!empty($post_data['next_retry_at']) && (int) $post_data['next_retry_at'] > time())) : ?>
										<div class="cell-meta aips-partial-retry-meta" style="margin-top: 4px;">
											<?php if (!empty($post_data['retry_count'])) : ?>
												<span>
													<?php
													echo esc_html(sprintf(
														/* translators: %d: retry attempt count */
														__('Retries: %d', 'ai-post-scheduler'),
														(int) $post_data['retry_count']
													));
													?>
												</span>
											<?php endif; ?>
											<?php if (!empty($post_data['next_retry_at']) && (int) $post_data['next_retry_at'] > time()) : ?>
												<?php if (!empty($post_data['retry_count'])) : ?><br><?php endif; ?>
												<span title="<?php echo esc_attr(AIPS_DateTime::fromTimestamp((int) $post_data['next_retry_at'])->toDisplay()); ?>">
													<?php
													echo esc_html(sprintf(
														/* translators: %s: formatted next retry time */
														__('Next retry: %s', 'ai-post-scheduler'),
														AIPS_DateTime::formatRelativeOrAbsolute((int) $post_data['next_retry_at'])
													));
													?>
												</span>
											<?php endif; ?>
										</div>
									<?php endif; ?>
									<?php if (!empty($post_data['last_error'])) : ?>
										<div class="cell-meta aips-partial-last-error" style="color: #b32d2e; margin-top: 2px;" title="<?php echo esc_attr($post_data['last_error']); ?>">
											<?php echo esc_html(wp_html_excerpt($post_data['last_error'], 80, '…')); ?>
										</div>
									<?php endif; ?>
								</td>
								<td>
									<div class="cell-meta"><?php echo esc_html($controller->format_post_status($post_data['post_status'])); ?></div>
								</td>
								<td>
									<div class="cell-meta"><?php echo esc_html($post_data['date_updated']); ?></div>
								</td>
								<td>
									<div class="cell-meta"><?php echo esc_html($post_data['date_generated']); ?></div>
								</td>
								<td>
									<div class="cell-actions">
										<div class="aips-row-action-group">
											<?php if (!empty($post_data['is_currently_incomplete'])): ?>
											<button type="button" class="aips-btn aips-btn-sm aips-btn-primary aips-repair-partial-post"
												data-post-id="<?php echo esc_attr($post_data['post_id']); ?>"
												title="<?php esc_attr_e('Regenerate missing components for this post', 'ai-post-scheduler'); ?>">
												<span class="dashicons dashicons-admin-tools" aria-hidden="true"></span>
												<?php esc_html_e('Repair Missing', 'ai-post-scheduler'); ?>
											</button>
											<?php endif; ?>
											<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-edit-post"
												data-edit-url="<?php echo esc_url($post_data['edit_link']); ?>"
												title="<?php esc_attr_e('Edit this post', 'ai-post-scheduler'); ?>">
												<span class="dashicons dashicons-edit"></span>
												<?php esc_html_e('Edit', 'ai-post-scheduler'); ?>
											</button>
											<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-row-action-overflow-toggle"
												aria-haspopup="true"
												aria-expanded="false"
												aria-controls="aips-partial-row-actions-<?php echo esc_attr($post_data['post_id']); ?>"
												title="<?php esc_attr_e('More actions', 'ai-post-scheduler'); ?>">
												<span class="screen-reader-text"><?php esc_html_e('More actions', 'ai-post-scheduler'); ?></span>
											</button>
										</div>
										<div id="aips-partial-row-actions-<?php echo esc_attr($post_data['post_id']); ?>" class="aips-row-action-menu" hidden>
											<button type="button" class="aips-row-action-item aips-preview-post"
												data-post-id="<?php echo esc_attr($post_data['post_id']); ?>"
												title="<?php esc_attr_e('Preview this post', 'ai-post-scheduler'); ?>">
												<span class="dashicons dashicons-visibility"></span>
												<span><?php esc_html_e('Preview', 'ai-post-scheduler'); ?></span>
											</button>
											<button type="button" class="aips-row-action-item aips-ai-edit-btn"
												data-post-id="<?php echo esc_attr($post_data['post_id']); ?>"
												data-history-id="<?php echo esc_attr($post_data['history_id']); ?>"
												title="<?php esc_attr_e('AI Edit — Regenerate post components (title, excerpt, content, image) with AI', 'ai-post-scheduler'); ?>">
												<span class="dashicons dashicons-update"></span>
												<span><?php esc_html_e('AI Edit', 'ai-post-scheduler'); ?></span>
											</button>
											<button type="button" class="aips-row-action-item aips-view-session"
												data-history-id="<?php echo esc_attr($post_data['history_id']); ?>"
												title="<?php esc_attr_e('View Session', 'ai-post-scheduler'); ?>">
												<span class="dashicons dashicons-visibility"></span>
												<span><?php esc_html_e('View Session', 'ai-post-scheduler'); ?></span>
											</button>
										</div>
									</div>
								</td>
							</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<?php else: ?>
						<?php if (!empty($search_query)): ?>
						<div class="aips-empty-state">
							<div class="dashicons dashicons-search aips-empty-state-icon" aria-hidden="true"></div>
							<h3 class="aips-empty-state-title"><?php esc_html_e('No Posts Found', 'ai-post-scheduler'); ?></h3>
							<p class="aips-empty-state-description"><?php esc_html_e('No partial generations match your search criteria. Try a different search term.', 'ai-post-scheduler'); ?></p>
							<div class="aips-empty-state-actions">
								<a href="<?php echo esc_url(remove_query_arg(array('s', 'partial_paged'))); ?>" class="aips-btn aips-btn-primary">
									<span class="dashicons dashicons-dismiss"></span>
									<?php esc_html_e('Clear Search', 'ai-post-scheduler'); ?>
								</a>
							</div>
						</div>
						<?php else: ?>
						<div class="aips-empty-state">
							<div class="dashicons dashicons-saved aips-empty-state-icon" aria-hidden="true"></div>
							<h3 class="aips-empty-state-title"><?php esc_html_e('No Partial Generations', 'ai-post-scheduler'); ?></h3>
							<p class="aips-empty-state-description"><?php esc_html_e('Posts with missing generated components will appear here so you can review and repair them.', 'ai-post-scheduler'); ?></p>
						</div>
						<?php endif; ?>
					<?php endif; ?>
				</div>

				<!-- Table footer -->
				<div class="tablenav">
					<span class="aips-table-footer-count">
						<?php printf( esc_html( _n( '%s post', '%s posts', $partial_generations['total'], 'ai-post-scheduler' ) ), number_format_i18n( $partial_generations['total'] ) ); ?>
					</span>
					<?php if ($partial_generations['pages'] > 1): ?>
					<div class="tablenav-pages">
						<?php
						$page_links = paginate_links(array(
							'base' => add_query_arg('partial_paged', '%#%'),
							'format' => '',
							'prev_text' => '&laquo;',
							'next_text' => '&raquo;',
							'total' => $partial_generations['pages'],
							'current' => $partial_current_page,
							'add_fragment' => '#aips-partial-generations',
							'add_args' => array_filter(array(
								'author_id' => $author_id ? $author_id : false,
								'template_id' => $template_id ? $template_id : false,
								'post_type' => $post_type_filter ? $post_type_filter : false,
								's' => $search_query ? $search_query : false,
							)),
						));
						if ($page_links) {
							echo wp_kses_post($page_links);
						}
						?>
					</div>
					<?php endif; ?>
				</div>

				<script type="text/html" id="aips-tmpl-partial-badge">
					<span class="aips-badge {{badge_class}}">{{label}}</span>
				</script>
				<script type="text/html" id="aips-tmpl-partial-error">
					<div class="cell-meta aips-partial-last-error" style="color: #b32d2e; margin-top: 2px;" title="{{full_error}}">{{short_error}}</div>
				</script>


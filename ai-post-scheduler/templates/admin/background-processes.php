<?php
/**
 * Diagnostics tab: Background Processes
 *
 * Two levels of the same work:
 * - Processes: every background process, whether running or not, with live
 *   progress (kept current by background-processes.js through the Heartbeat
 *   API) and start / pause / resume / stop controls.
 * - Jobs: every row in wp_aips_jobs, filterable and paginated, with per-job
 *   details, Cancel and Retry (background-jobs.js, AIPS_Background_Jobs_Controller).
 *
 * Variables from AIPS_Diagnostics_Controller::render_background_processes_tab():
 *
 * @var array[]               $bg_processes          Process snapshots.
 * @var array<string,string>  $jobs_status_filters   Status pill key => label.
 * @var array<string,string>  $jobs_type_options     Job type => label.
 * @var string[]              $jobs_group_options    Group names.
 * @var array<string,array>   $jobs_process_directory Process key => {label, job_types}.
 *
 * @package AI_Post_Scheduler
 * @since 3.7.11
 */

if (!defined('ABSPATH')) {
	exit;
}

?>
<div class="aips-status-page aips-background-processes-page">

	<div class="aips-system-health-panel">
		<div class="aips-system-health-header">
			<h2><span class="dashicons dashicons-update"></span> <?php esc_html_e('Background Processes', 'ai-post-scheduler'); ?></h2>
			<p><?php esc_html_e('Long-running jobs that work through your content in small slices. Pause or stop any of them at any time; AI-backed jobs also follow the embeddings rate limits, the cooldown and the delay between AI background jobs from Settings.', 'ai-post-scheduler'); ?></p>
		</div>
	</div>

	<div class="aips-content-panel">
		<div class="aips-panel-header">
			<h2><?php esc_html_e('Processes', 'ai-post-scheduler'); ?></h2>
			<button type="button" class="aips-btn aips-btn-secondary aips-btn-sm" data-aips-bg-pause-all>
				<span class="dashicons dashicons-controls-pause"></span>
				<?php esc_html_e('Pause all', 'ai-post-scheduler'); ?>
			</button>
		</div>
		<div class="aips-panel-body no-padding">
			<table class="aips-table aips-bg-table">
				<thead>
					<tr>
						<th><?php esc_html_e('Process', 'ai-post-scheduler'); ?></th>
						<th><?php esc_html_e('Status', 'ai-post-scheduler'); ?></th>
						<th><?php esc_html_e('Progress', 'ai-post-scheduler'); ?></th>
						<th><?php esc_html_e('AI calls', 'ai-post-scheduler'); ?></th>
						<th><?php esc_html_e('Actions', 'ai-post-scheduler'); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ($bg_processes as $snapshot) : ?>
						<tr data-aips-bg-key="<?php echo esc_attr($snapshot['key']); ?>" data-aips-bg-status="<?php echo esc_attr($snapshot['status']); ?>" class="<?php echo !empty($snapshot['is_active']) ? 'aips-bg-active' : ''; ?>">
							<td data-label="<?php esc_attr_e('Process', 'ai-post-scheduler'); ?>">
								<strong><?php echo esc_html($snapshot['label']); ?></strong>
								<?php if (!empty($snapshot['uses_ai'])) : ?>
									<span class="aips-badge aips-badge-info"><?php esc_html_e('Uses AI', 'ai-post-scheduler'); ?></span>
								<?php endif; ?>
								<span class="aips-bg-message"><?php echo esc_html($snapshot['description']); ?></span>
								<?php if (!empty($jobs_process_directory[$snapshot['key']]['job_types'])) : ?>
									<a href="#aips-jobs-panel" class="aips-jobs-view-link" data-aips-jobs-process="<?php echo esc_attr($snapshot['key']); ?>">
										<?php esc_html_e('View jobs', 'ai-post-scheduler'); ?>
									</a>
								<?php endif; ?>
							</td>
							<td data-label="<?php esc_attr_e('Status', 'ai-post-scheduler'); ?>">
								<span class="aips-bg-chip" data-aips-bg-field="status_label"><?php echo esc_html($snapshot['status_label']); ?></span>
								<span class="aips-bg-message" data-aips-bg-field="next_run"></span>
								<span class="aips-bg-message" data-aips-bg-field="message"><?php echo esc_html($snapshot['message']); ?></span>
							</td>
							<td class="aips-bg-progress" data-label="<?php esc_attr_e('Progress', 'ai-post-scheduler'); ?>">
								<span data-aips-bg-field="processed"><?php echo esc_html(number_format_i18n($snapshot['processed'])); ?></span>
								/
								<span data-aips-bg-field="total"><?php echo esc_html(number_format_i18n($snapshot['total'])); ?></span>
								(<span data-aips-bg-field="percent"><?php echo esc_html((string) $snapshot['percent']); ?>%</span>)
								<div class="aips-bg-progress-bar"><span data-aips-bg-bar style="width:<?php echo esc_attr((string) $snapshot['percent']); ?>%"></span></div>
							</td>
							<td data-label="<?php esc_attr_e('AI calls', 'ai-post-scheduler'); ?>">
								<?php if (!empty($snapshot['uses_ai'])) : ?>
									<span data-aips-bg-field="ai_calls_used"><?php echo esc_html(number_format_i18n($snapshot['ai_calls_used'])); ?></span>
								<?php else : ?>
									&mdash;
								<?php endif; ?>
							</td>
							<td data-label="<?php esc_attr_e('Actions', 'ai-post-scheduler'); ?>">
								<div class="aips-bg-actions">
									<?php $is_recompute = AIPS_Relationships_Recompute_Service::KEY === $snapshot['key']; ?>
									<button type="button" class="aips-btn aips-btn-primary aips-btn-sm" data-aips-bg-action="start" <?php echo empty($snapshot['can_start']) ? 'hidden' : ''; ?>>
										<?php echo $is_recompute ? esc_html__('Fill missing', 'ai-post-scheduler') : esc_html__('Start', 'ai-post-scheduler'); ?>
									</button>
									<?php if ($is_recompute) : ?>
										<button type="button" class="aips-btn aips-btn-secondary aips-btn-sm" data-aips-bg-action="start" data-aips-bg-mode="all" title="<?php esc_attr_e('Recompute the related posts of every indexed post, replacing the existing lists.', 'ai-post-scheduler'); ?>" <?php echo empty($snapshot['can_rebuild_all']) ? 'hidden' : ''; ?>>
											<?php esc_html_e('Rebuild all', 'ai-post-scheduler'); ?>
										</button>
									<?php endif; ?>
									<button type="button" class="aips-btn aips-btn-secondary aips-btn-sm" data-aips-bg-action="pause" <?php echo empty($snapshot['can_pause']) ? 'hidden' : ''; ?>>
										<?php esc_html_e('Pause', 'ai-post-scheduler'); ?>
									</button>
									<button type="button" class="aips-btn aips-btn-primary aips-btn-sm" data-aips-bg-action="resume" <?php echo empty($snapshot['can_resume']) ? 'hidden' : ''; ?>>
										<?php esc_html_e('Resume', 'ai-post-scheduler'); ?>
									</button>
									<button type="button" class="aips-btn aips-btn-ghost aips-btn-danger aips-btn-sm" data-aips-bg-action="cancel" <?php echo empty($snapshot['can_cancel']) ? 'hidden' : ''; ?>>
										<?php esc_html_e('Stop', 'ai-post-scheduler'); ?>
									</button>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</div>

	<div class="aips-content-panel aips-jobs-panel" id="aips-jobs-panel" data-aips-jobs>
		<div class="aips-panel-header">
			<div class="aips-jobs-heading">
				<h2><?php esc_html_e('Jobs', 'ai-post-scheduler'); ?></h2>
				<p class="aips-jobs-subtitle"><?php esc_html_e('Each process runs as one or more jobs. This list shows every job, newest first. Finished jobs are kept for 7 days.', 'ai-post-scheduler'); ?></p>
			</div>
			<button type="button" class="aips-btn aips-btn-secondary aips-btn-sm" data-aips-jobs-refresh>
				<span class="dashicons dashicons-update" aria-hidden="true"></span>
				<?php esc_html_e('Refresh', 'ai-post-scheduler'); ?>
			</button>
		</div>

		<div class="aips-jobs-toolbar">
			<div class="aips-jobs-pills" role="group" aria-label="<?php esc_attr_e('Filter jobs by status', 'ai-post-scheduler'); ?>">
				<?php foreach ($jobs_status_filters as $status_key => $status_label) : ?>
					<button type="button" class="aips-jobs-pill" data-aips-jobs-status="<?php echo esc_attr($status_key); ?>" aria-pressed="<?php echo 'all' === $status_key ? 'true' : 'false'; ?>">
						<?php echo esc_html($status_label); ?>
						<span class="aips-jobs-pill-count" data-aips-jobs-count="<?php echo esc_attr($status_key); ?>"></span>
					</button>
				<?php endforeach; ?>
			</div>

			<div class="aips-jobs-filters">
				<label class="screen-reader-text" for="aips-jobs-type"><?php esc_html_e('Job type', 'ai-post-scheduler'); ?></label>
				<select id="aips-jobs-type" data-aips-jobs-filter="job_type">
					<option value=""><?php esc_html_e('All job types', 'ai-post-scheduler'); ?></option>
					<?php foreach ($jobs_type_options as $type_slug => $type_label) : ?>
						<option value="<?php echo esc_attr($type_slug); ?>"><?php echo esc_html($type_label); ?></option>
					<?php endforeach; ?>
				</select>

				<label class="screen-reader-text" for="aips-jobs-group"><?php esc_html_e('Group', 'ai-post-scheduler'); ?></label>
				<select id="aips-jobs-group" data-aips-jobs-filter="group_name">
					<option value=""><?php esc_html_e('All groups', 'ai-post-scheduler'); ?></option>
					<?php foreach ($jobs_group_options as $group_name) : ?>
						<option value="<?php echo esc_attr($group_name); ?>"><?php echo esc_html($group_name); ?></option>
					<?php endforeach; ?>
				</select>

				<label class="screen-reader-text" for="aips-jobs-search"><?php esc_html_e('Search jobs', 'ai-post-scheduler'); ?></label>
				<input type="search" id="aips-jobs-search" class="aips-jobs-search" data-aips-jobs-filter="search" maxlength="<?php echo esc_attr((string) AIPS_Job_Repository::SEARCH_MAX_LENGTH); ?>" placeholder="<?php esc_attr_e('Job ID or error text', 'ai-post-scheduler'); ?>">
			</div>

			<div class="aips-jobs-process-filter" data-aips-jobs-process-banner hidden>
				<span data-aips-jobs-process-label></span>
				<button type="button" class="aips-btn aips-btn-ghost aips-btn-sm" data-aips-jobs-clear-process>
					<?php esc_html_e('Show all jobs', 'ai-post-scheduler'); ?>
				</button>
			</div>
		</div>

		<div class="aips-panel-body no-padding">
			<table class="aips-table aips-jobs-table">
				<thead>
					<tr>
						<th><?php esc_html_e('Job', 'ai-post-scheduler'); ?></th>
						<th><?php esc_html_e('Status', 'ai-post-scheduler'); ?></th>
						<th><?php esc_html_e('Progress', 'ai-post-scheduler'); ?></th>
						<th><?php esc_html_e('Attempts', 'ai-post-scheduler'); ?></th>
						<th><?php esc_html_e('Timing', 'ai-post-scheduler'); ?></th>
						<th><?php esc_html_e('Actions', 'ai-post-scheduler'); ?></th>
					</tr>
				</thead>
				<tbody data-aips-jobs-body aria-live="polite">
					<tr class="aips-jobs-empty"><td colspan="6"><?php esc_html_e('Loading jobs…', 'ai-post-scheduler'); ?></td></tr>
				</tbody>
			</table>
		</div>

		<div class="aips-jobs-pagination">
			<span class="aips-jobs-range" data-aips-jobs-range></span>
			<div class="aips-jobs-pager">
				<button type="button" class="aips-btn aips-btn-secondary aips-btn-sm" data-aips-jobs-page="prev" disabled>
					<?php esc_html_e('Previous', 'ai-post-scheduler'); ?>
				</button>
				<button type="button" class="aips-btn aips-btn-secondary aips-btn-sm" data-aips-jobs-page="next" disabled>
					<?php esc_html_e('Next', 'ai-post-scheduler'); ?>
				</button>
			</div>
		</div>
	</div>

	<div id="aips-job-detail-modal" class="aips-modal" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="aips-job-detail-title">
		<div class="aips-modal-content aips-modal-large">
			<div class="aips-modal-header">
				<h2 id="aips-job-detail-title" class="aips-modal-title"><?php esc_html_e('Job details', 'ai-post-scheduler'); ?></h2>
				<button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e('Close', 'ai-post-scheduler'); ?>">&times;</button>
			</div>
			<div class="aips-modal-body" data-aips-job-detail-body></div>
			<div class="aips-modal-footer">
				<button type="button" class="aips-btn aips-btn-secondary aips-modal-close"><?php esc_html_e('Close', 'ai-post-scheduler'); ?></button>
			</div>
		</div>
	</div>
</div>

<?php /* Client-side templates rendered by AIPS.Templates.render() (values are HTML-escaped). */ ?>
<script type="text/html" id="aips-tmpl-job-row">
	<tr data-aips-job-id="{{job_id}}" data-aips-job-status="{{status}}" class="{{row_class}}">
		<td class="aips-jobs-col-job" data-label="<?php esc_attr_e('Job', 'ai-post-scheduler'); ?>">
			<strong>{{type_label}}</strong>
			<span class="aips-jobs-sub" {{part_of_hidden}}>{{part_of}}</span>
			<span class="aips-jobs-id">
				<code title="{{job_id}}">{{short_id}}</code>
				<button type="button" class="aips-jobs-icon-btn" data-aips-jobs-copy="{{job_id}}" aria-label="<?php esc_attr_e('Copy job ID', 'ai-post-scheduler'); ?>" title="<?php esc_attr_e('Copy job ID', 'ai-post-scheduler'); ?>">
					<span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
				</button>
			</span>
		</td>
		<td data-label="<?php esc_attr_e('Status', 'ai-post-scheduler'); ?>">
			<span class="aips-bg-chip aips-jobs-chip" data-aips-job-field="status_label">{{status_label}}</span>
			<span class="aips-jobs-sub aips-jobs-error" title="{{error_message}}" {{error_hidden}}>{{error_message}}</span>
		</td>
		<td class="aips-bg-progress" data-label="<?php esc_attr_e('Progress', 'ai-post-scheduler'); ?>">
			<span data-aips-job-field="progress_text">{{progress_text}}</span>
			<span class="aips-jobs-sub aips-jobs-failed" data-aips-job-field="failed_text" {{failed_hidden}}>{{failed_text}}</span>
			<div class="aips-bg-progress-bar"><span data-aips-job-bar style="width:{{percent}}%"></span></div>
		</td>
		<td data-aips-job-field="attempts_text" data-label="<?php esc_attr_e('Attempts', 'ai-post-scheduler'); ?>">{{attempts_text}}</td>
		<td class="aips-jobs-times" data-label="<?php esc_attr_e('Timing', 'ai-post-scheduler'); ?>">
			<span>{{created_text}}</span>
			<span class="aips-jobs-sub" data-aips-job-field="timing_text" {{timing_hidden}}>{{timing_text}}</span>
		</td>
		<td data-label="<?php esc_attr_e('Actions', 'ai-post-scheduler'); ?>">
			<div class="aips-bg-actions">
				<button type="button" class="aips-btn aips-btn-ghost aips-btn-sm" data-aips-job-action="details"><?php esc_html_e('Details', 'ai-post-scheduler'); ?></button>
				<button type="button" class="aips-btn aips-btn-primary aips-btn-sm" data-aips-job-action="retry" {{retry_hidden}}><?php esc_html_e('Retry', 'ai-post-scheduler'); ?></button>
				<button type="button" class="aips-btn aips-btn-ghost aips-btn-danger aips-btn-sm" data-aips-job-action="cancel" {{cancel_hidden}}><?php esc_html_e('Stop', 'ai-post-scheduler'); ?></button>
				<span class="aips-jobs-readonly" title="{{read_only_reason}}" {{readonly_hidden}}><?php esc_html_e('Read-only', 'ai-post-scheduler'); ?></span>
			</div>
		</td>
	</tr>
</script>

<script type="text/html" id="aips-tmpl-jobs-message-row">
	<tr class="aips-jobs-empty"><td colspan="6">{{message}}</td></tr>
</script>

<script type="text/html" id="aips-tmpl-job-detail">
	<dl class="aips-jobs-detail-grid">
		<dt><?php esc_html_e('Job ID', 'ai-post-scheduler'); ?></dt><dd><code>{{job_id}}</code></dd>
		<dt><?php esc_html_e('Type', 'ai-post-scheduler'); ?></dt><dd>{{type_label}} <code>{{job_type}}</code></dd>
		<dt><?php esc_html_e('Process', 'ai-post-scheduler'); ?></dt><dd>{{process_text}}</dd>
		<dt><?php esc_html_e('Group', 'ai-post-scheduler'); ?></dt><dd><code>{{group_name}}</code></dd>
		<dt><?php esc_html_e('Status', 'ai-post-scheduler'); ?></dt><dd>{{status_label}}</dd>
		<dt><?php esc_html_e('Progress', 'ai-post-scheduler'); ?></dt><dd>{{progress_text}} {{failed_text}}</dd>
		<dt><?php esc_html_e('Attempts', 'ai-post-scheduler'); ?></dt><dd>{{attempts_text}}</dd>
		<dt><?php esc_html_e('Cursor', 'ai-post-scheduler'); ?></dt><dd>{{cursor_id}}</dd>
		<dt><?php esc_html_e('Created', 'ai-post-scheduler'); ?></dt><dd>{{created_at_display}}</dd>
		<dt><?php esc_html_e('Started', 'ai-post-scheduler'); ?></dt><dd>{{started_at_display}}</dd>
		<dt><?php esc_html_e('Last activity', 'ai-post-scheduler'); ?></dt><dd>{{last_tick_display}}</dd>
		<dt><?php esc_html_e('Next run', 'ai-post-scheduler'); ?></dt><dd>{{next_run_at_display}}</dd>
		<dt><?php esc_html_e('Finished', 'ai-post-scheduler'); ?></dt><dd>{{finished_at_display}}</dd>
	</dl>
	<p class="aips-jobs-readonly-note" {{readonly_hidden}}>{{read_only_reason}}</p>
	<p class="aips-jobs-readonly-note" {{retry_note_hidden}}>{{retry_note}}</p>
	<div class="aips-jobs-detail-section" {{error_hidden}}>
		<h3><?php esc_html_e('Error', 'ai-post-scheduler'); ?></h3>
		<pre class="aips-jobs-pre">{{error_message}}</pre>
	</div>
	<div class="aips-jobs-detail-section">
		<h3><?php esc_html_e('Payload', 'ai-post-scheduler'); ?></h3>
		<pre class="aips-jobs-pre">{{payload_json}}</pre>
		<p class="aips-jobs-sub" {{payload_truncated_hidden}}><?php esc_html_e('Truncated: the payload is too large to show in full.', 'ai-post-scheduler'); ?></p>
	</div>
	<div class="aips-jobs-detail-section">
		<h3><?php esc_html_e('Result', 'ai-post-scheduler'); ?></h3>
		<pre class="aips-jobs-pre">{{result_json}}</pre>
		<p class="aips-jobs-sub" {{result_truncated_hidden}}><?php esc_html_e('Truncated: the result is too large to show in full.', 'ai-post-scheduler'); ?></p>
	</div>
</script>

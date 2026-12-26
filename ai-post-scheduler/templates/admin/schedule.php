<?php
if (!defined('ABSPATH')) {
	exit;
}

// Fetch template-schedule data needed for the "Add Schedule" modal
$templates_handler      = new AIPS_Templates();
$templates              = $templates_handler->get_all(true);
$structure_manager      = new AIPS_Article_Structure_Manager();
$article_structures     = $structure_manager->get_active_structures();
// Names of saved choices that are switched off, so editing a schedule that uses one keeps it.
$inactive_templates     = array_diff_key(wp_list_pluck($templates_handler->get_all(false), 'name', 'id'), wp_list_pluck($templates, 'name', 'id'));
$inactive_structures    = array_diff_key(wp_list_pluck(AIPS_Article_Structure_Repository::instance()->get_all(false), 'name', 'id'), wp_list_pluck($article_structures, 'name', 'id'));
$template_type_selector = new AIPS_Template_Type_Selector();
$rotation_patterns      = $template_type_selector->get_rotation_patterns();
$campaign_options       = class_exists('AIPS_Campaigns_Repository') ? AIPS_Campaigns_Repository::instance()->get_campaign_filter_options() : array();
$ad_slot_profiles       = ( new AIPS_Ad_Slot_Profile_Repository() )->get_all( false );

$preselect_template_id  = isset($_GET['schedule_template']) ? absint($_GET['schedule_template']) : 0;
$preselect_campaign_id  = isset($_GET['campaign_id']) ? absint($_GET['campaign_id']) : 0;
$preselect_structure_id = isset($_GET['schedule_structure']) ? absint($_GET['schedule_structure']) : 0;
$aips_voice_names       = array();
if (class_exists('AIPS_Voices')) {
	foreach ((new AIPS_Voices())->get_all() as $aips_voice_row) {
		$aips_voice_names[(int) $aips_voice_row->id] = (string) $aips_voice_row->name;
	}
}
$aips_templates_page_url = class_exists('AIPS_Admin_Menu_Helper')
	? AIPS_Admin_Menu_Helper::get_page_url('templates')
	: admin_url('admin.php?page=aips-templates');
?>
		<div id="aips-schedule-status-strip" class="aips-content-panel aips-schedule-status-strip">
			<div class="aips-panel-body">
				<div id="aips-schedule-status-summary" class="aips-schedule-status-summary-cards"><?php esc_html_e('Loading schedule status…', 'ai-post-scheduler'); ?></div>
				<div id="aips-schedule-status-warnings" class="aips-schedule-status-warnings"></div>
			</div>
		</div>

		<?php
		$catchup_preview = class_exists('AIPS_Schedule_Catchup_Service')
			? (new AIPS_Schedule_Catchup_Service())->preview()
			: array('slots' => 0, 'posts' => 0, 'estimated_ai_calls' => 0);
		$catchup_mode = sanitize_key((string) AIPS_Config::get_instance()->get_option('aips_catchup_mode', 'off'));
		$catchup_off  = ('off' === $catchup_mode);
		if (!empty($catchup_preview['slots'])) :
		?>
		<div id="aips-catchup-banner" class="notice notice-info aips-catchup-banner" data-catchup-mode="<?php echo esc_attr($catchup_mode); ?>" style="padding: 12px 16px; margin: 12px 0;">
			<div style="display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;">
				<div>
					<strong><?php esc_html_e('Missed Schedule Runs Detected:', 'ai-post-scheduler'); ?></strong>
					<span class="aips-catchup-summary">
						<?php
						echo esc_html(sprintf(
							/* translators: 1: missed slot count, 2: missed post count, 3: estimated AI calls */
							_n('%1$d missed slot (%2$d post, ~%3$d AI calls)', '%1$d missed slots (%2$d posts, ~%3$d AI calls)', (int) $catchup_preview['slots'], 'ai-post-scheduler'),
							(int) $catchup_preview['slots'],
							(int) $catchup_preview['posts'],
							(int) $catchup_preview['estimated_ai_calls']
						));
						?>
					</span>
					<?php if ($catchup_off) : ?>
						<span class="aips-catchup-mode-note" style="margin-left: 8px; color: #646970;">
							<?php esc_html_e('(Catch-Up Mode is Off — Preview only; enable Manual or Automatic in Settings -> Resilience to run catch-up.)', 'ai-post-scheduler'); ?>
						</span>
					<?php endif; ?>
				</div>
				<div class="aips-catchup-actions" style="display: flex; gap: 8px;">
					<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-catchup-preview-btn"><?php esc_html_e('Preview Catch-Up', 'ai-post-scheduler'); ?></button>
					<button type="button" class="aips-btn aips-btn-sm aips-btn-primary aips-catchup-run-btn"<?php echo $catchup_off ? ' disabled aria-disabled="true" title="' . esc_attr__('Catch-Up Mode is currently Off (Preview only).', 'ai-post-scheduler') . '"' : ''; ?>><?php esc_html_e('Run Catch-Up', 'ai-post-scheduler'); ?></button>
					<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-catchup-skip-btn"><?php esc_html_e('Skip All', 'ai-post-scheduler'); ?></button>
				</div>
			</div>
			<div class="aips-catchup-preview-details" style="margin-top: 8px;" hidden></div>
		</div>
		<?php endif; ?>

		<script type="text/html" id="aips-tmpl-catchup-preview">
			<div class="aips-catchup-preview-box" style="padding: 8px 12px; background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 4px; display: flex; flex-wrap: wrap; gap: 16px; font-size: 12px;">
				<span><strong><?php esc_html_e('Pending slots:', 'ai-post-scheduler'); ?></strong> {{slots}}</span>
				<span><strong><?php esc_html_e('Pending posts:', 'ai-post-scheduler'); ?></strong> {{posts}}</span>
				<span><strong><?php esc_html_e('Estimated AI calls:', 'ai-post-scheduler'); ?></strong> ~{{estimated_ai_calls}}</span>
				<span><strong><?php esc_html_e('Tick budget:', 'ai-post-scheduler'); ?></strong> {{tick_budget}}</span>
				<span><strong><?php esc_html_e('Circuit breaker:', 'ai-post-scheduler'); ?></strong> {{breaker_status}}</span>
			</div>
		</script>

		<!-- Schedules List Table (renders its own card; no outer panel) -->
		<?php
		$schedules_list_table = new AIPS_Schedules_List_Table();
		$schedules_list_table->prepare_items();
		$schedules_list_table->display_page();
		?>

<!-- ============================================================ -->
<!-- Schedule details row templates (AIPS.SchedulesTable)         -->
<!-- ============================================================ -->
<script type="text/html" id="aips-tmpl-sched-details">
	<div class="aips-sched-details-grid">
		<section class="aips-sched-panel aips-sched-panel-recent">
			<h4 class="aips-sched-panel-title">{{recent_title}}</h4>
			{{recent}}
		</section>
		<div class="aips-sched-details-right">
			{{template_card}}
			<section class="aips-sched-panel aips-sched-panel-health">
				<h4 class="aips-sched-panel-title"><?php esc_html_e('Health', 'ai-post-scheduler'); ?></h4>
				{{health}}
			</section>
			<section class="aips-sched-panel aips-sched-panel-activity">
				<h4 class="aips-sched-panel-title"><?php esc_html_e('Activity', 'ai-post-scheduler'); ?></h4>
				<div class="aips-sched-stats">{{stats}}</div>
				{{stages}}
			</section>
		</div>
	</div>
</script>
<script type="text/html" id="aips-tmpl-sched-template">
	<section class="aips-sched-panel aips-sched-panel-template">
		<h4 class="aips-sched-panel-title"><?php esc_html_e('Template', 'ai-post-scheduler'); ?></h4>
		<div class="aips-sched-template-card">
			<span class="aips-sched-template-name">{{name}}</span>
		</div>
	</section>
</script>
<script type="text/html" id="aips-tmpl-sched-stat">
	<div class="aips-sched-stat"><span class="aips-sched-stat-value">{{value}}</span><span class="aips-sched-stat-label">{{label}}</span></div>
</script>
<script type="text/html" id="aips-tmpl-sched-stages">
	<table class="aips-sched-stages">
		<thead><tr><th scope="col"><?php esc_html_e('Stage', 'ai-post-scheduler'); ?></th><th scope="col"><?php esc_html_e('Runs', 'ai-post-scheduler'); ?></th><th scope="col"><?php esc_html_e('Output', 'ai-post-scheduler'); ?></th><th scope="col"><?php esc_html_e('Last run', 'ai-post-scheduler'); ?></th></tr></thead>
		<tbody>{{rows}}</tbody>
	</table>
</script>
<script type="text/html" id="aips-tmpl-sched-stage-row">
	<tr class="{{row_class}}"><td>{{label}} {{paused}}</td><td>{{frequency}}</td><td>{{output}}</td><td>{{last_run}}</td></tr>
</script>
<script type="text/html" id="aips-tmpl-sched-stage-paused">
	<span class="aips-sched-chip aips-sched-chip--paused"><?php esc_html_e('Paused', 'ai-post-scheduler'); ?></span>
</script>
<script type="text/html" id="aips-tmpl-sched-health">
	<div class="aips-sched-health aips-sched-health--{{state}}">
		<span class="aips-sched-health-badge"><span class="dashicons {{icon}}" aria-hidden="true"></span>{{label}}</span>
		<p class="aips-sched-health-message">{{message}}</p>
	</div>
</script>
<script type="text/html" id="aips-tmpl-sched-health-error">
	<div class="aips-sched-last-error">
		<div class="aips-sched-last-error-head"><?php esc_html_e('Last error', 'ai-post-scheduler'); ?> <time datetime="{{time_iso}}">{{time_display}}</time></div>
		<p>{{message}}</p>
	</div>
</script>
<script type="text/html" id="aips-tmpl-sched-health-actions">
	<div class="aips-sched-health-actions">{{buttons}}</div>
</script>
<script type="text/html" id="aips-tmpl-sched-health-action">
	<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary {{class_name}}" data-id="{{id}}" data-type="{{type}}"><span class="dashicons {{icon}}" aria-hidden="true"></span> {{label}}</button>
</script>
<script type="text/html" id="aips-tmpl-sched-recent-list">
	<ol class="aips-sched-recent">{{items}}</ol>
</script>
<script type="text/html" id="aips-tmpl-sched-recent-item">
	<li class="aips-sched-recent-item">
		<span class="dashicons {{icon}}" aria-hidden="true" title="{{kind_label}}"></span>
		<a class="aips-sched-recent-title" href="{{url}}">{{title}}</a>
		<span class="aips-sched-chip aips-sched-chip--{{status}}">{{status_label}}</span>
		<time class="aips-sched-recent-time" datetime="{{time_iso}}" title="{{time_full}}">{{time_display}}</time>
	</li>
</script>
<script type="text/html" id="aips-tmpl-sched-recent-item-nolink">
	<li class="aips-sched-recent-item">
		<span class="dashicons {{icon}}" aria-hidden="true" title="{{kind_label}}"></span>
		<span class="aips-sched-recent-title">{{title}}</span>
		<span class="aips-sched-chip aips-sched-chip--{{status}}">{{status_label}}</span>
		<time class="aips-sched-recent-time" datetime="{{time_iso}}" title="{{time_full}}">{{time_display}}</time>
	</li>
</script>
<script type="text/html" id="aips-tmpl-sched-recent-empty">
	<p class="aips-sched-empty"><?php esc_html_e('Nothing generated yet. Output appears here after the first run.', 'ai-post-scheduler'); ?></p>
</script>
<script type="text/html" id="aips-tmpl-sched-details-error">
	<div class="aips-sched-details-error">
		<span class="dashicons dashicons-warning" aria-hidden="true"></span>
		<span>{{message}}</span>
		<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-sched-details-retry"><?php esc_html_e('Retry', 'ai-post-scheduler'); ?></button>
	</div>
</script>

<!-- ============================================================ -->
<!-- Add / Edit Template Schedule Modal (4-Step Wizard)           -->
<!-- ============================================================ -->
<div id="aips-schedule-modal" class="aips-modal aips-wizard-modal" role="dialog" aria-modal="true" aria-labelledby="aips-schedule-modal-title" style="display:none;"
	data-wizard-steps="4"
	data-preselect-template="<?php echo esc_attr($preselect_template_id); ?>"
	data-preselect-structure="<?php echo esc_attr($preselect_structure_id); ?>">
	<div class="aips-modal-content aips-modal-large">
		<div class="aips-modal-header">
			<h2 id="aips-schedule-modal-title" class="aips-modal-title"><?php esc_html_e('Add New Schedule', 'ai-post-scheduler'); ?></h2>
			<button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e('Close modal', 'ai-post-scheduler'); ?>">&times;</button>
		</div>

		<!-- Wizard Progress Indicator -->
		<div class="aips-wizard-progress">
			<div class="aips-wizard-step active" data-step="1">
				<div class="aips-step-number">1</div>
				<div class="aips-step-label"><?php esc_html_e('Basics & Template', 'ai-post-scheduler'); ?></div>
			</div>
			<div class="aips-wizard-step" data-step="2">
				<div class="aips-step-number">2</div>
				<div class="aips-step-label"><?php esc_html_e('Cadence', 'ai-post-scheduler'); ?></div>
			</div>
			<div class="aips-wizard-step" data-step="3">
				<div class="aips-step-number">3</div>
				<div class="aips-step-label"><?php esc_html_e('Subject & Content', 'ai-post-scheduler'); ?></div>
			</div>
			<div class="aips-wizard-step" data-step="4">
				<div class="aips-step-number">4</div>
				<div class="aips-step-label"><?php esc_html_e('Summary & Activate', 'ai-post-scheduler'); ?></div>
			</div>
		</div>

		<div class="aips-modal-body">
			<form id="aips-schedule-form" data-aips-async="true">
				<input type="hidden" name="schedule_id" id="schedule_id" value="">

				<!-- Step 1: Basics & Template -->
				<div class="aips-wizard-step-content" data-step="1">
					<h3><?php esc_html_e('Basics & Template', 'ai-post-scheduler'); ?></h3>
					<p class="description"><?php esc_html_e('Name your schedule, optionally link it to a campaign, and select the template it will run.', 'ai-post-scheduler'); ?></p>

					<div class="aips-form-row">
						<label for="schedule_title"><?php esc_html_e('Title (Optional)', 'ai-post-scheduler'); ?></label>
						<input type="text" id="schedule_title" name="schedule_title" class="regular-text">
						<p class="description"><?php esc_html_e('A friendly name for this schedule to help identify it in the list.', 'ai-post-scheduler'); ?></p>
					</div>
					<div class="aips-form-row">
						<label for="schedule_campaign"><?php esc_html_e('Campaign (Optional)', 'ai-post-scheduler'); ?></label>
						<select id="schedule_campaign" name="campaign_id">
							<option value=""><?php esc_html_e('None (Standalone Schedule)', 'ai-post-scheduler'); ?></option>
							<?php foreach ($campaign_options as $co): ?>
							<?php
							$co_label  = $co->name;
							$co_notice = '';
							if (!empty($co->is_archived)) {
								/* translators: %s: campaign name */
								$co_label  = sprintf(__('%s (archived)', 'ai-post-scheduler'), $co->name);
								$co_notice = __('This campaign is archived, but this schedule will still publish while it is active. To stop it, turn off "Schedule is active".', 'ai-post-scheduler');
							} elseif (empty($co->is_active)) {
								/* translators: %s: campaign name */
								$co_label  = sprintf(__('%s (paused)', 'ai-post-scheduler'), $co->name);
								$co_notice = __('This campaign is paused, but this schedule will still publish while it is active. To stop it, turn off "Schedule is active".', 'ai-post-scheduler');
							}
							?>
							<option value="<?php echo esc_attr($co->id); ?>" data-notice="<?php echo esc_attr($co_notice); ?>" <?php selected($preselect_campaign_id, $co->id); ?>><?php echo esc_html($co_label); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e("Groups the schedule under the campaign and applies the campaign to every post: its content directives are added to the prompts, and any status, author, voice, categories, tags or article structure set on the campaign, or on this template within it, replace the template's own.", 'ai-post-scheduler'); ?></p>
						<div class="aips-subject-summary-strip is-fixed" id="schedule_campaign_notice" role="status" style="display: none;"></div>
					</div>
					<div class="aips-form-row">
						<label for="schedule_template"><?php esc_html_e('Template', 'ai-post-scheduler'); ?> <span class="required">*</span></label>
						<select id="schedule_template" name="template_id" data-unavailable="<?php echo esc_attr(wp_json_encode((object) $inactive_templates)); ?>" required>
							<option value=""><?php esc_html_e('Select Template', 'ai-post-scheduler'); ?></option>
							<?php foreach ($templates as $template): ?>
							<?php
							$tpl_has_subject_prompt = trim((string) ($template->subject_prompt ?? '')) !== '';
							$tpl_post_qty           = max(1, (int) ($template->post_quantity ?? 1));
							$tpl_voice_id           = (int) ($template->voice_id ?? 0);
							$tpl_voice_name         = ($tpl_voice_id > 0 && isset($aips_voice_names[$tpl_voice_id]))
								? $aips_voice_names[$tpl_voice_id]
								: __('Default (No Voice)', 'ai-post-scheduler');
							$tpl_warnings           = array();
							if (AIPS_Subject_Run::circular($template->subject_prompt ?? '', $template->title_prompt ?? '')) {
								$tpl_warnings[] = __('Circular subject or title references detected — review this template before running.', 'ai-post-scheduler');
							}
							if (!empty($template->include_sources) && empty(array_filter((array) json_decode($template->source_group_ids ?? '[]', true)))) {
								$tpl_warnings[] = __('Sources are enabled without a selected source group.', 'ai-post-scheduler');
							}
							?>
							<option
								data-subject-policy="<?php echo esc_attr(wp_json_encode(AIPS_Subject_Run::clean($template->subject_policy ?? array()))); ?>"
								data-has-subject-prompt="<?php echo $tpl_has_subject_prompt ? '1' : '0'; ?>"
								data-post-quantity="<?php echo esc_attr($tpl_post_qty); ?>"
								data-voice-name="<?php echo esc_attr($tpl_voice_name); ?>"
								data-warnings="<?php echo esc_attr(wp_json_encode($tpl_warnings)); ?>"
								data-edit-url="<?php echo esc_url(add_query_arg(array('action' => 'edit', 'template_id' => absint($template->id)), $aips_templates_page_url)); ?>"
								value="<?php echo esc_attr($template->id); ?>"><?php echo esc_html($template->name); ?></option>
							<?php endforeach; ?>
						</select>
					</div>

					<!-- Selected Template Snapshot Card -->
					<div class="aips-template-snapshot-card" id="aips-schedule-template-snapshot" style="display: none;">
						<div class="aips-template-snapshot-header">
							<strong id="aips-tpl-snap-name"></strong>
							<a href="<?php echo esc_url($aips_templates_page_url); ?>" target="_blank" rel="noopener" id="aips-tpl-snap-edit" class="aips-btn aips-btn-sm aips-btn-secondary">
								<?php esc_html_e('Edit Template', 'ai-post-scheduler'); ?>
								<span class="dashicons dashicons-external" aria-hidden="true"></span>
							</a>
						</div>
						<div class="aips-template-snapshot-grid">
							<div class="aips-tpl-snap-item">
								<span class="aips-tpl-snap-label"><?php esc_html_e('Subject Mode', 'ai-post-scheduler'); ?></span>
								<span class="aips-tpl-snap-value" id="aips-tpl-snap-subject-mode"></span>
							</div>
							<div class="aips-tpl-snap-item">
								<span class="aips-tpl-snap-label"><?php esc_html_e('Posts per Run', 'ai-post-scheduler'); ?></span>
								<span class="aips-tpl-snap-value" id="aips-tpl-snap-qty"></span>
							</div>
							<div class="aips-tpl-snap-item">
								<span class="aips-tpl-snap-label"><?php esc_html_e('Voice', 'ai-post-scheduler'); ?></span>
								<span class="aips-tpl-snap-value" id="aips-tpl-snap-voice"></span>
							</div>
							<div class="aips-tpl-snap-item">
								<span class="aips-tpl-snap-label"><?php esc_html_e('Duplicate Checks', 'ai-post-scheduler'); ?></span>
								<span class="aips-tpl-snap-value" id="aips-tpl-snap-policy"></span>
							</div>
						</div>
						<ul class="aips-template-snapshot-warnings" id="aips-tpl-snap-warnings" style="display: none;"></ul>
					</div>
				</div>

				<!-- Step 2: Cadence -->
				<div class="aips-wizard-step-content" data-step="2" style="display: none;">
					<h3><?php esc_html_e('Schedule Cadence', 'ai-post-scheduler'); ?></h3>
					<p class="description"><?php esc_html_e('Choose how often and when this schedule should run.', 'ai-post-scheduler'); ?></p>

					<!-- Unified Schedule & Cadence Builder -->
					<div class="aips-form-row aips-schedule-builder-wrap">
						<!-- Hidden inputs submitted with form -->
						<input type="hidden" id="schedule_frequency" name="frequency" value="weekly">
						<input type="hidden" id="schedule_repeat_day" name="repeat_day" value="monday">
						<input type="hidden" id="schedule_start_time" name="start_time" value="">

						<!-- Cadence Segmented Tabs -->
						<div class="aips-cadence-tabs" role="tablist" aria-label="<?php esc_attr_e('Schedule Cadence', 'ai-post-scheduler'); ?>">
							<button type="button" class="aips-cadence-tab" data-cadence="once" role="tab" aria-selected="false"><?php esc_html_e('One-Time', 'ai-post-scheduler'); ?></button>
							<button type="button" class="aips-cadence-tab" data-cadence="hourly" role="tab" aria-selected="false"><?php esc_html_e('Hourly', 'ai-post-scheduler'); ?></button>
							<button type="button" class="aips-cadence-tab" data-cadence="daily" role="tab" aria-selected="false"><?php esc_html_e('Daily', 'ai-post-scheduler'); ?></button>
							<button type="button" class="aips-cadence-tab active" data-cadence="weekly" role="tab" aria-selected="true"><?php esc_html_e('Weekly', 'ai-post-scheduler'); ?></button>
							<button type="button" class="aips-cadence-tab" data-cadence="monthly" role="tab" aria-selected="false"><?php esc_html_e('Monthly', 'ai-post-scheduler'); ?></button>
							<button type="button" class="aips-cadence-tab" data-cadence="advanced" role="tab" aria-selected="false"><?php esc_html_e('Advanced', 'ai-post-scheduler'); ?></button>
						</div>

						<!-- Contextual Cadence Panes -->
						<div class="aips-cadence-panes">
							<!-- WEEKLY PANE (Default) -->
							<div class="aips-cadence-pane active" id="aips-pane-weekly">
								<div class="aips-pane-field-label"><?php esc_html_e('Repeat On', 'ai-post-scheduler'); ?></div>
								<div class="aips-btn-group aips-weekday-btn-group" role="group" aria-label="<?php esc_attr_e('Day of week', 'ai-post-scheduler'); ?>">
									<?php
									$day_picker_labels = array(
										'monday'    => __('Mon', 'ai-post-scheduler'),
										'tuesday'   => __('Tue', 'ai-post-scheduler'),
										'wednesday' => __('Wed', 'ai-post-scheduler'),
										'thursday'  => __('Thu', 'ai-post-scheduler'),
										'friday'    => __('Fri', 'ai-post-scheduler'),
										'saturday'  => __('Sat', 'ai-post-scheduler'),
										'sunday'    => __('Sun', 'ai-post-scheduler'),
									);
									foreach ($day_picker_labels as $day_key => $day_label): ?>
									<button type="button" class="aips-btn aips-btn-sm aips-schedule-day-btn<?php echo ('monday' === $day_key) ? ' active' : ''; ?>" data-day="<?php echo esc_attr($day_key); ?>"><?php echo esc_html($day_label); ?></button>
									<?php endforeach; ?>
								</div>
							</div>

							<!-- HOURLY PANE -->
							<div class="aips-cadence-pane" id="aips-pane-hourly">
								<div class="aips-pane-field-label"><?php esc_html_e('Interval', 'ai-post-scheduler'); ?></div>
								<div class="aips-btn-group aips-hourly-step-group" role="group">
									<button type="button" class="aips-btn aips-btn-sm aips-hourly-step-btn active" data-freq="hourly"><?php esc_html_e('Every Hour', 'ai-post-scheduler'); ?></button>
									<button type="button" class="aips-btn aips-btn-sm aips-hourly-step-btn" data-freq="every_2_hours"><?php esc_html_e('Every 2h', 'ai-post-scheduler'); ?></button>
									<button type="button" class="aips-btn aips-btn-sm aips-hourly-step-btn" data-freq="every_4_hours"><?php esc_html_e('Every 4h', 'ai-post-scheduler'); ?></button>
									<button type="button" class="aips-btn aips-btn-sm aips-hourly-step-btn" data-freq="every_6_hours"><?php esc_html_e('Every 6h', 'ai-post-scheduler'); ?></button>
									<button type="button" class="aips-btn aips-btn-sm aips-hourly-step-btn" data-freq="every_12_hours"><?php esc_html_e('Every 12h', 'ai-post-scheduler'); ?></button>
								</div>
							</div>

							<!-- DAILY PANE -->
							<div class="aips-cadence-pane" id="aips-pane-daily">
								<p class="description aips-cadence-pane-desc"><?php esc_html_e('Runs once each day at the designated time below.', 'ai-post-scheduler'); ?></p>
							</div>

							<!-- MONTHLY PANE -->
							<div class="aips-cadence-pane" id="aips-pane-monthly">
								<div class="aips-pane-field-label"><?php esc_html_e('Day of Month', 'ai-post-scheduler'); ?></div>
								<div class="aips-btn-group aips-monthly-step-group" role="group">
									<button type="button" class="aips-btn aips-btn-sm aips-monthly-day-btn active" data-month-day="1"><?php esc_html_e('1st of Month', 'ai-post-scheduler'); ?></button>
									<button type="button" class="aips-btn aips-btn-sm aips-monthly-day-btn" data-month-day="15"><?php esc_html_e('15th of Month', 'ai-post-scheduler'); ?></button>
									<button type="button" class="aips-btn aips-btn-sm aips-monthly-day-btn" data-month-day="last"><?php esc_html_e('Last Day', 'ai-post-scheduler'); ?></button>
								</div>
							</div>

							<!-- ONE-TIME PANE -->
							<div class="aips-cadence-pane" id="aips-pane-once">
								<div class="aips-pane-field-label"><?php esc_html_e('Target Execution Date', 'ai-post-scheduler'); ?></div>
								<input type="date" id="schedule_builder_date" class="regular-text aips-cadence-date-input">
							</div>

							<!-- ADVANCED PANE -->
							<div class="aips-cadence-pane" id="aips-pane-advanced">
								<div class="aips-pane-field-label"><?php esc_html_e('Custom Recurrence', 'ai-post-scheduler'); ?></div>
								<select id="schedule_builder_advanced_frequency">
									<?php foreach ((new AIPS_Interval_Calculator())->get_all_interval_displays(array('fifteen_minutes', 'every_8_hours', 'bi_weekly')) as $advanced_key => $advanced_label): ?>
									<option value="<?php echo esc_attr($advanced_key); ?>" <?php selected('bi_weekly', $advanced_key); ?>><?php echo esc_html($advanced_label); ?></option>
									<?php endforeach; ?>
								</select>
								<label class="aips-pane-field-label" for="schedule_builder_start_date"><?php esc_html_e('Start Date', 'ai-post-scheduler'); ?></label>
								<input type="date" id="schedule_builder_start_date" class="regular-text aips-cadence-date-input">
								<p class="description"><?php esc_html_e('The first run. Later runs are counted from this date and time.', 'ai-post-scheduler'); ?></p>
							</div>
						</div>

						<!-- TIME PICKER & PRESET CHIPS -->
						<div class="aips-builder-time-row" id="aips-builder-time-row">
							<div class="aips-builder-time-header">
								<span class="aips-pane-field-label aips-builder-time-label"><?php esc_html_e('Time of Day', 'ai-post-scheduler'); ?></span>
								<span class="aips-tz-badge" id="aips-builder-tz-badge"><?php echo esc_html(wp_timezone_string()); ?></span>
							</div>
							<div class="aips-builder-time-controls">
								<input type="time" id="schedule_builder_time" value="09:00">
								<div class="aips-time-chips" role="group" aria-label="<?php esc_attr_e('Time presets', 'ai-post-scheduler'); ?>">
									<button type="button" class="aips-time-chip active" data-time="09:00">09:00 AM</button>
									<button type="button" class="aips-time-chip" data-time="14:00">02:00 PM</button>
									<button type="button" class="aips-time-chip" data-time="18:00">06:00 PM</button>
									<button type="button" class="aips-time-chip" data-time="22:00">10:00 PM</button>
								</div>
							</div>
							<p class="description aips-builder-time-hint" id="aips-builder-time-hint"></p>
						</div>

						<!-- DYNAMIC LIVE SUMMARY CARD -->
						<div class="aips-schedule-summary-card" id="aips-schedule-summary-card">
							<div class="aips-summary-card-icon">
								<span class="dashicons dashicons-calendar-alt"></span>
							</div>
							<div class="aips-summary-card-body">
								<div class="aips-summary-card-title" id="aips-summary-card-title"><?php esc_html_e('Every Monday at 9:00 AM', 'ai-post-scheduler'); ?></div>
								<div class="aips-summary-card-subtitle" id="aips-summary-card-subtitle">...</div>
							</div>
						</div>
					</div>
				</div>

				<!-- Step 3: Subject & Content -->
				<div class="aips-wizard-step-content" data-step="3" style="display: none;">
					<h3><?php esc_html_e('Subject & Content', 'ai-post-scheduler'); ?></h3>
					<p class="description"><?php esc_html_e('Control how subjects are chosen, whether duplicate checks run, and optional content overrides.', 'ai-post-scheduler'); ?></p>

					<div class="aips-form-row">
						<label for="schedule_topic"><?php esc_html_e('Subject (Optional)', 'ai-post-scheduler'); ?></label>
						<input type="text" id="schedule_topic" name="topic" class="regular-text" placeholder="<?php esc_attr_e('Leave blank to choose automatically for each post', 'ai-post-scheduler'); ?>">
						<div class="aips-subject-summary-strip" id="aips-schedule-subject-summary" role="status" aria-live="polite"></div>
						<p class="description"><?php esc_html_e('Leave blank to choose a subject for each post. {{topic}} and {{title}} use the generated headline.', 'ai-post-scheduler'); ?></p>
					</div>

					<div class="aips-form-row">
						<details class="aips-collapsible">
							<summary>
								<span class="dashicons dashicons-editor-help"></span>
								<?php esc_html_e('How Subject & Duplicate Prevention work', 'ai-post-scheduler'); ?>
							</summary>
							<div class="aips-collapsible-content">
								<ul>
									<li><strong><?php esc_html_e('Subject → Headline → Content:', 'ai-post-scheduler'); ?></strong> <?php esc_html_e('Each run first picks a subject, then generates the final headline using {{subject}}, and finally writes the article where both {{title}} and {{topic}} resolve to that headline.', 'ai-post-scheduler'); ?></li>
									<li><strong><?php esc_html_e('Blank Subject (Recommended for recurring runs):', 'ai-post-scheduler'); ?></strong> <?php esc_html_e("Uses the template's Subject Prompt (or infers a subject from the template) and checks recent subjects to prevent repetition.", 'ai-post-scheduler'); ?></li>
									<li><strong><?php esc_html_e('Supplied Subject:', 'ai-post-scheduler'); ?></strong> <?php esc_html_e('Always uses the exact subject you enter here and bypasses automatic duplicate checks.', 'ai-post-scheduler'); ?></li>
									<li><strong><?php esc_html_e('Inheritance:', 'ai-post-scheduler'); ?></strong> <?php esc_html_e('Duplicate prevention settings inherit independently from Global → Template → Schedule. Leave any field blank to inherit.', 'ai-post-scheduler'); ?></li>
								</ul>
							</div>
						</details>
					</div>

					<?php $policy_id = 'schedule_subject_policy'; include __DIR__ . '/subject-policy.php'; ?>

					<div class="aips-form-row">
						<label for="article_structure_id"><?php esc_html_e('Article Structure (Optional)', 'ai-post-scheduler'); ?></label>
						<select id="article_structure_id" name="article_structure_id" data-unavailable="<?php echo esc_attr(wp_json_encode((object) $inactive_structures)); ?>">
							<option value=""><?php esc_html_e('Use Default', 'ai-post-scheduler'); ?></option>
							<?php foreach ($article_structures as $structure): ?>
							<option value="<?php echo esc_attr($structure->id); ?>"><?php echo esc_html($structure->name); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e("Uses one structure for every post, in addition to the template's Content Prompt. Choosing one turns off Article Structure Rotation.", 'ai-post-scheduler'); ?></p>
					</div>
					<div class="aips-form-row">
						<label for="rotation_pattern"><?php esc_html_e('Rotation Pattern (Optional)', 'ai-post-scheduler'); ?></label>
						<select id="rotation_pattern" name="rotation_pattern">
							<option value=""><?php esc_html_e('No Rotation', 'ai-post-scheduler'); ?></option>
							<optgroup id="aips-campaign-rotation-group" label="<?php esc_attr_e('Campaign Execution Modes', 'ai-post-scheduler'); ?>">
								<option value="campaign_all"><?php esc_html_e('Run All Campaign Templates (Batch)', 'ai-post-scheduler'); ?></option>
								<option value="campaign_rotate"><?php esc_html_e('Rotate Through Campaign Templates', 'ai-post-scheduler'); ?></option>
							</optgroup>
							<optgroup label="<?php esc_attr_e('Article Structure Rotation', 'ai-post-scheduler'); ?>">
							<?php foreach ($rotation_patterns as $key => $label): ?>
							<option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option>
							<?php endforeach; ?>
							</optgroup>
						</select>
						<p class="description" id="aips-rotation-campaign-note" style="display: none;"><?php esc_html_e('Select a Campaign on Step 1 to enable Campaign Execution Modes.', 'ai-post-scheduler'); ?></p>
						<p class="description"><?php esc_html_e("Article Structure Rotation gives each post the next structure, instead of the one above or the campaign's default. A structure set for this template within the campaign still applies.", 'ai-post-scheduler'); ?></p>
						<p class="description"><?php esc_html_e('For "Run All Campaign Templates", the template post quantity is generated for each active linked template.', 'ai-post-scheduler'); ?></p>
					</div>
					<div class="aips-form-row">
						<label for="schedule_ad_slot_profile_id"><?php esc_html_e('Ad-slot profile', 'ai-post-scheduler'); ?></label>
						<select id="schedule_ad_slot_profile_id" name="ad_slot_profile_id">
							<option value="0"><?php esc_html_e("Use template's profile", 'ai-post-scheduler'); ?></option>
							<?php foreach ($ad_slot_profiles as $ad_slot_profile): ?>
							<option value="<?php echo esc_attr($ad_slot_profile->id); ?>">
								<?php
								echo esc_html(
									empty($ad_slot_profile->is_active)
										/* translators: %s: ad-slot profile name */
										? sprintf(__('%s (inactive)', 'ai-post-scheduler'), $ad_slot_profile->name)
										: $ad_slot_profile->name
								);
								?>
							</option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e("A profile chosen here overrides the template's ad-slot profile for posts from this schedule; leave it on \"Use template's profile\" to keep the template's.", 'ai-post-scheduler'); ?></p>
					</div>
				</div>

				<!-- Step 4: Summary & Activate -->
				<div class="aips-wizard-step-content" data-step="4" style="display: none;">
					<h3><?php esc_html_e('Summary & Activate', 'ai-post-scheduler'); ?></h3>
					<p class="description"><?php esc_html_e('Review your schedule settings before saving.', 'ai-post-scheduler'); ?></p>

					<div class="aips-summary-grid" id="aips-schedule-wizard-summary">
						<div class="aips-summary-item">
							<strong><?php esc_html_e('Title:', 'ai-post-scheduler'); ?></strong>
							<span id="summary_sched_title">—</span>
						</div>
						<div class="aips-summary-item">
							<strong><?php esc_html_e('Campaign:', 'ai-post-scheduler'); ?></strong>
							<span id="summary_sched_campaign">—</span>
						</div>
						<div class="aips-summary-item">
							<strong><?php esc_html_e('Template:', 'ai-post-scheduler'); ?></strong>
							<span id="summary_sched_template">—</span>
						</div>
						<div class="aips-summary-item">
							<strong><?php esc_html_e('Cadence:', 'ai-post-scheduler'); ?></strong>
							<span id="summary_sched_cadence">—</span>
						</div>
						<div class="aips-summary-item">
							<strong><?php esc_html_e('Subject Mode:', 'ai-post-scheduler'); ?></strong>
							<span id="summary_sched_subject">—</span>
						</div>
						<div class="aips-summary-item">
							<strong><?php esc_html_e('Duplicate Prevention:', 'ai-post-scheduler'); ?></strong>
							<span id="summary_sched_policy">—</span>
						</div>
						<div class="aips-summary-item">
							<strong><?php esc_html_e('Structure / Rotation:', 'ai-post-scheduler'); ?></strong>
							<span id="summary_sched_structure">—</span>
						</div>
						<div class="aips-summary-item">
							<strong><?php esc_html_e('Ad-slot Profile:', 'ai-post-scheduler'); ?></strong>
							<span id="summary_sched_ad_slot">—</span>
						</div>
					</div>

					<div class="aips-schedule-next-runs" id="aips-schedule-next-runs">
						<strong><?php esc_html_e('Next Scheduled Runs', 'ai-post-scheduler'); ?></strong>
						<ul id="aips-schedule-next-runs-list"></ul>
					</div>

					<div class="aips-form-row">
						<label class="aips-checkbox-label">
							<input type="checkbox" id="schedule_is_active" name="is_active" value="1" checked>
							<?php esc_html_e('Schedule is active', 'ai-post-scheduler'); ?>
						</label>
						<div class="aips-subject-summary-strip is-fixed" id="schedule_active_campaign_notice" role="status" style="display: none;"></div>
					</div>
					<div class="aips-form-row">
						<label class="aips-checkbox-label">
							<input type="checkbox" id="schedule_run_now_after_save" value="1">
							<?php esc_html_e('Run Now after saving', 'ai-post-scheduler'); ?>
						</label>
						<p class="description"><?php esc_html_e('Runs the schedule as soon as it is saved. This replaces its next scheduled run: a one-time schedule is then completed, and a recurring one skips to the run after that. To run it as an extra, use Run Now in the schedule list.', 'ai-post-scheduler'); ?></p>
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
			<div class="aips-footer-right">
				<button type="button" class="aips-btn aips-btn-secondary aips-modal-close"><?php esc_html_e('Cancel', 'ai-post-scheduler'); ?></button>
				<button type="button" class="aips-btn aips-btn-primary aips-wizard-next">
					<?php esc_html_e('Next', 'ai-post-scheduler'); ?>
					<span class="dashicons dashicons-arrow-right-alt2"></span>
				</button>
				<button type="button" class="aips-btn aips-btn-secondary aips-save-schedule aips-wizard-save-btn"><?php esc_html_e('Save Schedule', 'ai-post-scheduler'); ?></button>
			</div>
		</div>
	</div>
</div>
<!-- ============================================================ -->
<!-- Schedule History Modal                                       -->
<!-- ============================================================ -->
<div id="aips-schedule-history-modal" class="aips-modal" style="display:none;"
	role="dialog" aria-modal="true">
	<div class="aips-modal-content aips-modal-large">
		<div class="aips-modal-header">
			<h2 class="aips-modal-title" id="aips-schedule-history-modal-title"><?php esc_html_e('Recent History', 'ai-post-scheduler'); ?></h2>
			<button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e('Close modal', 'ai-post-scheduler'); ?>">&times;</button>
		</div>
		<div class="aips-modal-body">
			<div id="aips-schedule-history-loading" class="aips-schedule-history-loading">
				<span class="dashicons dashicons-update aips-spin" aria-hidden="true"></span>
				<span class="screen-reader-text"><?php esc_html_e('Loading history…', 'ai-post-scheduler'); ?></span>
			</div>
			<div id="aips-schedule-history-empty" class="aips-empty-state aips-schedule-history-empty">
				<div class="dashicons dashicons-backup aips-empty-state-icon" aria-hidden="true"></div>
				<h3 class="aips-empty-state-title"><?php esc_html_e('No History Yet', 'ai-post-scheduler'); ?></h3>
				<p class="aips-empty-state-description"><?php esc_html_e('No history events have been recorded for this schedule yet.', 'ai-post-scheduler'); ?></p>
			</div>
			<ul id="aips-schedule-history-list" class="aips-history-timeline aips-schedule-history-list"></ul>
		</div>
	</div>
</div>

<!-- ============================================================ -->
<!-- Run Now Modal (AIPS.ScheduleRunNow)                          -->
<!-- ============================================================ -->
<div id="aips-run-now-modal" class="aips-modal aips-run-now-modal" style="display:none;"
	role="dialog" aria-modal="true" aria-labelledby="aips-run-now-title aips-run-now-name">
	<div class="aips-modal-content">
		<div class="aips-modal-header">
			<h2 class="aips-modal-title" id="aips-run-now-title"><?php esc_html_e('Run Schedule Now', 'ai-post-scheduler'); ?></h2>
			<button type="button" class="aips-modal-close" aria-label="<?php esc_attr_e('Close modal', 'ai-post-scheduler'); ?>">&times;</button>
		</div>
		<div class="aips-modal-body">
			<div class="aips-run-now-heading">
				<h3 id="aips-run-now-name" class="aips-run-now-name"></h3>
				<span id="aips-run-now-type"></span>
			</div>
			<div id="aips-run-now-summary"></div>
			<div id="aips-run-now-sources" class="aips-run-now-section" aria-live="polite"></div>
			<form id="aips-run-now-form" class="aips-run-now-section">
				<fieldset class="aips-run-now-modes">
					<legend><?php esc_html_e('How should this run affect the schedule?', 'ai-post-scheduler'); ?></legend>
					<label class="aips-run-now-mode">
						<input type="radio" name="aips_run_now_mode" value="advance" checked>
						<span>
							<strong><?php esc_html_e('Use the next scheduled run', 'ai-post-scheduler'); ?></strong>
							<span class="aips-run-now-mode-text" data-mode="advance" data-default="<?php esc_attr_e('Runs now and counts as the next scheduled run.', 'ai-post-scheduler'); ?>"></span>
						</span>
					</label>
					<label class="aips-run-now-mode">
						<input type="radio" name="aips_run_now_mode" value="independent">
						<span>
							<strong><?php esc_html_e('Run as an extra', 'ai-post-scheduler'); ?></strong>
							<span class="aips-run-now-mode-text" data-mode="independent" data-default="<?php esc_attr_e('Runs now without changing the schedule.', 'ai-post-scheduler'); ?>"></span>
						</span>
					</label>
				</fieldset>
			</form>
		</div>
		<div class="aips-modal-footer">
			<button type="button" class="aips-btn aips-btn-secondary aips-modal-close"><?php esc_html_e('Cancel', 'ai-post-scheduler'); ?></button>
			<button type="submit" form="aips-run-now-form" class="aips-btn aips-btn-primary"><span class="dashicons dashicons-controls-play" aria-hidden="true"></span> <?php esc_html_e('Run Now', 'ai-post-scheduler'); ?></button>
		</div>
	</div>
</div>
<script type="text/html" id="aips-tmpl-run-now-loading">
	<p class="aips-run-now-status"><span class="dashicons dashicons-update aips-spin" aria-hidden="true"></span> <?php esc_html_e('Loading details…', 'ai-post-scheduler'); ?></p>
</script>
<script type="text/html" id="aips-tmpl-run-now-error">
	<p class="aips-run-now-status"><span class="dashicons dashicons-warning" aria-hidden="true"></span> <?php esc_html_e('Could not load schedule details. You can still run this schedule.', 'ai-post-scheduler'); ?></p>
</script>
<script type="text/html" id="aips-tmpl-run-now-summary">
	<ul class="aips-run-now-timing">
		<li><span class="dashicons dashicons-update" aria-hidden="true"></span> {{ data.frequency }}</li>
		<li><?php esc_html_e('Next:', 'ai-post-scheduler'); ?> {{ data.next_run }}</li>
		<li><?php esc_html_e('Last:', 'ai-post-scheduler'); ?> {{ data.last_run }}</li>
	</ul>
	<# _.each( data.notices, function( notice ) { #>
		<p class="aips-run-now-notice"><span class="dashicons dashicons-warning" aria-hidden="true"></span><span>{{ notice }}</span></p>
	<# } ); #>
</script>
<script type="text/html" id="aips-tmpl-run-now-sources">
	<# if ( data.sources.length ) { #>
		<h4 class="aips-run-now-label">{{ data.source_label }}</h4>
	<# } #>
	<# _.each( data.sources, function( source ) { #>
		<div class="aips-run-now-source">
			<div class="aips-run-now-source-head">
				<strong>{{ source.name }}</strong>
				<a href="{{ source.edit_url }}" target="_blank" rel="noopener noreferrer">{{ source.edit_label }}<span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'ai-post-scheduler'); ?></span></a>
			</div>
			<dl class="aips-run-now-fields">
				<# _.each( source.fields, function( field ) { #>
					<div><dt>{{ field.label }}</dt><dd>{{ field.value }}</dd></div>
				<# } ); #>
			</dl>
		</div>
	<# } ); #>
</script>

<?php
/**
 * Duplicate prevention fields, shared by the template and schedule forms.
 *
 * A blank field inherits its value. JavaScript shows the effective value and
 * where it comes from.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.0
 *
 * @var string $policy_id Element ID, set by the including template.
 */
if (!defined('ABSPATH')) {
	exit;
}

// Field labels by setting key.
$subject_labels = array(
	'enabled' => __('Duplicate prevention', 'ai-post-scheduler'),
	'window' => __('Recent subjects (1–500)', 'ai-post-scheduler'),
	'attempts' => __('Total attempts (1–10)', 'ai-post-scheduler'),
	'threshold' => __('Similarity threshold (%)', 'ai-post-scheduler'),
	'fallback' => __('When all subjects repeat', 'ai-post-scheduler'),
);

// Help tooltips explaining what each control does.
$subject_tooltips = array(
	'enabled' => __('Check auto-generated subjects against recent and same-batch subjects to avoid repetition. Supplied subjects always bypass these checks.', 'ai-post-scheduler'),
	'window' => __('How many recent subjects to compare each new candidate against.', 'ai-post-scheduler'),
	'attempts' => __('Maximum candidate subject generations allowed before applying the fallback rule.', 'ai-post-scheduler'),
	'threshold' => __('Higher percentages require closer wording to count as a duplicate; lower percentages are stricter.', 'ai-post-scheduler'),
	'fallback' => __('What to do if every attempt still repeats a recent subject: skip the post, save it as a draft, or use the least similar candidate.', 'ai-post-scheduler'),
);

// Settings shown as a list. All others are number fields.
$subject_choices = array(
	'enabled' => array(1 => __('Enabled', 'ai-post-scheduler'), 0 => __('Disabled', 'ai-post-scheduler')),
	'fallback' => array(
		'skip' => __('Skip post', 'ai-post-scheduler'),
		'draft' => __('Save as draft', 'ai-post-scheduler'),
		'accept' => __('Use least similar', 'ai-post-scheduler'),
	),
);
?>
<details class="aips-form-row aips-collapsible aips-subject-policy" id="<?php echo esc_attr($policy_id); ?>"
	data-global-label="<?php esc_attr_e('Global', 'ai-post-scheduler'); ?>"
	data-template-label="<?php esc_attr_e('Template', 'ai-post-scheduler'); ?>"
	data-schedule-label="<?php esc_attr_e('Schedule', 'ai-post-scheduler'); ?>"
	data-enabled-label="<?php esc_attr_e('Enabled', 'ai-post-scheduler'); ?>"
	data-disabled-label="<?php esc_attr_e('Disabled', 'ai-post-scheduler'); ?>"
	data-bypassed-label="<?php esc_attr_e('Bypassed — Subject is set', 'ai-post-scheduler'); ?>"
	data-defaults="<?php echo esc_attr(wp_json_encode(AIPS_Subject_Run::policy())); ?>">
	<summary>
		<span class="aips-policy-summary-title"><?php esc_html_e('Automatic subject duplicate prevention', 'ai-post-scheduler'); ?></span>
		<span class="aips-policy-summary-badge" aria-live="polite"></span>
	</summary>
	<div class="aips-collapsible-content">
		<p class="description"><?php esc_html_e('Leave blank to inherit. Schedules inherit from the selected template, then global settings. Supplied subjects bypass these checks.', 'ai-post-scheduler'); ?></p>
		<?php foreach ($subject_labels as $key => $label) : ?>
			<label><?php echo esc_html($label); ?>
				<span class="aips-help-tooltip dashicons dashicons-editor-help" data-tooltip="<?php echo esc_attr($subject_tooltips[$key]); ?>"></span>
				<?php if (isset($subject_choices[$key])) : ?>
					<select data-policy="<?php echo esc_attr($key); ?>">
						<option value=""><?php esc_html_e('Inherit', 'ai-post-scheduler'); ?></option>
						<?php foreach ($subject_choices[$key] as $value => $text) : ?>
							<option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($text); ?></option>
						<?php endforeach; ?>
					</select>
				<?php else : ?>
					<input type="number" min="1" max="<?php echo esc_attr(array('window' => 500, 'attempts' => 10, 'threshold' => 100)[$key]); ?>" data-policy="<?php echo esc_attr($key); ?>" placeholder="<?php esc_attr_e('Inherit', 'ai-post-scheduler'); ?>">
				<?php endif; ?>
				<small class="description" aria-live="polite"></small>
			</label>
		<?php endforeach; ?>
	</div>
</details>

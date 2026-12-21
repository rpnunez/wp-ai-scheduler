<?php
/**
 * Author topic JS templates
 *
 * AIPS.Templates blocks for the author topics table, topic rows, row actions,
 * feedback and logs, rendered by assets/js/authors.js on both the Authors tab
 * and the Author Topics tab.
 * Keep one definition per template ID: include this partial instead of
 * copying the blocks into a page template (copies drift apart).
 *
 * @package AI_Post_Scheduler
 */

if (!defined('ABSPATH')) {
	exit;
}
?>
<script type="text/html" id="aips-tmpl-topics-table">
<table class="aips-table aips-topics-table">
	<thead>
		<tr>
			<th class="check-column"><input type="checkbox" class="aips-select-all-topics" aria-label="<?php esc_attr_e('Select all topics', 'ai-post-scheduler'); ?>"></th>
			<th class="column-topic">{{topicDetails}}</th>
			<th class="column-date">{{generatedAtLabel}}</th>
			{{secondaryDateHeader}}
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
	<td class="column-date"><div class="cell-meta">{{generatedAt}}</div></td>
	{{secondaryDateCell}}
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
	<div class="aips-row-action-group">
		<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-edit-topic" data-id="{{id}}" title="{{editTitle}}">{{editLabel}}</button>
		<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-row-action-overflow-toggle" aria-haspopup="true" aria-expanded="false" aria-controls="aips-author-topic-row-actions-{{id}}" title="{{moreActionsTitle}}">
			<span class="screen-reader-text">{{moreActionsLabel}}</span>
		</button>
	</div>
	<div id="aips-author-topic-row-actions-{{id}}" class="aips-row-action-menu" hidden>
		<button type="button" class="aips-row-action-item aips-approve-topic" data-id="{{id}}">
			<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
			<span>{{approveLabel}}</span>
		</button>
		<button type="button" class="aips-row-action-item aips-reject-topic" data-id="{{id}}">
			<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
			<span>{{rejectLabel}}</span>
		</button>
	</div>
</div>
</script>

<script type="text/html" id="aips-tmpl-topic-actions-approved">
<div class="cell-actions">
	<div class="aips-row-action-group">
		<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-generate-post-now" data-id="{{id}}">{{generateLabel}}</button>
		<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-row-action-overflow-toggle" aria-haspopup="true" aria-expanded="false" aria-controls="aips-author-topic-row-actions-{{id}}" title="{{moreActionsTitle}}">
			<span class="screen-reader-text">{{moreActionsLabel}}</span>
		</button>
	</div>
	<div id="aips-author-topic-row-actions-{{id}}" class="aips-row-action-menu" hidden>
		<button type="button" class="aips-row-action-item aips-edit-topic" data-id="{{id}}">
			<span class="dashicons dashicons-edit" aria-hidden="true"></span>
			<span>{{editLabel}}</span>
		</button>
	</div>
</div>
</script>

<script type="text/html" id="aips-tmpl-topic-actions-rejected">
<div class="cell-actions">
	<div class="aips-row-action-group">
		<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-edit-topic" data-id="{{id}}">{{editLabel}}</button>
	</div>
</div>
</script>

<script type="text/html" id="aips-tmpl-topic-actions-needs-attention">
<div class="cell-actions">
	<div class="aips-row-action-group">
		<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-edit-topic" data-id="{{id}}" title="{{editTitle}}">{{editLabel}}</button>
		<button type="button" class="aips-btn aips-btn-sm aips-btn-secondary aips-row-action-overflow-toggle" aria-haspopup="true" aria-expanded="false" aria-controls="aips-author-topic-row-actions-{{id}}" title="{{moreActionsTitle}}">
			<span class="screen-reader-text">{{moreActionsLabel}}</span>
		</button>
	</div>
	<div id="aips-author-topic-row-actions-{{id}}" class="aips-row-action-menu" hidden>
		<button type="button" class="aips-row-action-item aips-approve-topic" data-id="{{id}}">
			<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
			<span>{{approveLabel}}</span>
		</button>
		<button type="button" class="aips-row-action-item aips-reject-topic" data-id="{{id}}">
			<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
			<span>{{rejectLabel}}</span>
		</button>
	</div>
</div>
</script>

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

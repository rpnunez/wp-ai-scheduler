<?php
/**
 * Stress test run JS templates
 *
 * AIPS.Templates blocks for the stress test run modals (spinner, notice, run
 * comparison and single run), rendered by assets/js/admin-stress-test.js on
 * the Stress Test tab and its History view.
 * Keep one definition per template ID: include this partial instead of
 * copying the blocks into a page template (copies drift apart).
 *
 * @package AI_Post_Scheduler
 */

if (!defined('ABSPATH')) {
	exit;
}
?>
<script type="text/html" id="aips-tmpl-stress-spinner">
	<div class="aips-spinner-wrap aips-stress-spinner-wrap aips-text-center aips-p-lg">
		<span class="dashicons dashicons-update aips-spin aips-stress-spinner-icon aips-text-xl"></span>
	</div>
</script>

<script type="text/html" id="aips-tmpl-stress-notice">
	<div class="aips-stress-notice aips-stress-notice-{{type}}">
		<p>{{message}}</p>
	</div>
</script>

<script type="text/html" id="aips-tmpl-stress-diff-modal">
	<div class="aips-stress-diff-meta-grid">
		<div class="aips-stress-diff-card">
			<h4>Base Run (#{{runAId}}) <span class="aips-badge {{runABadgeClass}}">{{runAStatus}}</span></h4>
			<div class="aips-stress-diff-meta-list">
				<div><strong>Date:</strong> {{runADate}}</div>
				<div><strong>Provider:</strong> {{runAProvider}} ({{runAModel}})</div>
				<div><strong>Passed:</strong> {{runAPassed}} / {{runATotal}} cases</div>
				<div><strong>Total Duration:</strong> {{runADuration}}</div>
			</div>
		</div>
		<div class="aips-stress-diff-card">
			<h4>Target / Comparison Run (#{{runBId}}) <span class="aips-badge {{runBBadgeClass}}">{{runBStatus}}</span></h4>
			<div class="aips-stress-diff-meta-list">
				<div><strong>Date:</strong> {{runBDate}}</div>
				<div><strong>Provider:</strong> {{runBProvider}} ({{runBModel}})</div>
				<div><strong>Passed:</strong> {{runBPassed}} / {{runBTotal}} cases</div>
				<div><strong>Total Duration:</strong> {{runBDuration}} <span class="{{durBadgeClass}}">{{durBadgeLabel}}</span></div>
			</div>
		</div>
	</div>
	<table class="aips-stress-diff-table">
		<thead>
			<tr>
				<th>Test Case</th>
				<th>Base Run Status</th>
				<th>Target Run Status</th>
				<th>Duration Diff</th>
				<th>Outcome Delta</th>
			</tr>
		</thead>
		<tbody>
			{{rowsHtml}}
		</tbody>
	</table>
</script>

<script type="text/html" id="aips-tmpl-stress-diff-row">
	<tr class="{{changeClass}}">
		<td><strong>{{label}}</strong><div class="aips-stress-row-summary">{{summary}}</div></td>
		<td><span class="aips-badge {{statusABadgeClass}}">{{statusA}}</span> ({{durationA}})</td>
		<td><span class="aips-badge {{statusBBadgeClass}}">{{statusB}}</span> ({{durationB}})</td>
		<td><span class="{{deltaClass}}">{{durationDiff}}</span></td>
		<td><span class="aips-badge {{changeBadgeClass}}">{{changeLabel}}</span></td>
	</tr>
</script>

<script type="text/html" id="aips-tmpl-stress-single-run">
	<div class="aips-stress-diff-card aips-stress-single-run-card">
		<h4>Stress Test Run #{{id}} <span class="aips-badge {{badgeClass}}">{{status}}</span></h4>
		<div class="aips-stress-diff-meta-list">
			<div><strong>Timestamp:</strong> {{date}}</div>
			<div><strong>Provider:</strong> {{provider}} | <strong>Model:</strong> {{model}}</div>
			<div><strong>Results:</strong> {{passed}} passed, {{failed}} failed across {{total}} cases</div>
			<div><strong>Total Execution Time:</strong> {{duration}}</div>
		</div>
	</div>
	<table class="aips-table aips-table-full-width">
		<thead>
			<tr>
				<th>Case</th>
				<th>Status</th>
				<th>Duration</th>
				<th>Summary</th>
			</tr>
		</thead>
		<tbody>
			{{rowsHtml}}
		</tbody>
	</table>
</script>

<script type="text/html" id="aips-tmpl-stress-single-run-row">
	<tr>
		<td><strong>{{label}}</strong></td>
		<td><span class="aips-badge {{badgeClass}}">{{status}}</span></td>
		<td>{{duration}}</td>
		<td>{{summary}}</td>
	</tr>
</script>

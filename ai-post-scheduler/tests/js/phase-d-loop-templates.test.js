/**
 * Regression tests for the templates that moved a JS render loop into a native
 * `<# _.each() #>` block, per https://github.com/rpnunez/wp-ai-scheduler/issues/2284.
 *
 * Each template is read from its real PHP file and rendered through the same
 * AIPS.Templates.render() entry point the admin scripts use. Every test checks
 * the per-item count, that item values are escaped, and the states the
 * template now decides itself (hidden classes, disabled buttons, badges).
 */
const assert = require('node:assert/strict');
const test = require('node:test');
const { loadTemplates, extractTemplate, SKIP_NO_UNDERSCORE } = require('./helpers/templates-harness');

const needsUnderscore = { skip: SKIP_NO_UNDERSCORE };
const XSS = '<img src=x onerror=alert(1)>';
const XSS_ESCAPED = /&lt;img src=x onerror=alert\(1\)&gt;/;
const XSS_RAW = /<img src=x onerror=alert\(1\)>/;

function count(html, pattern) {
	return (html.match(pattern) || []).length;
}

function render(file, id, data) {
	const { Templates, document, logs } = loadTemplates();
	document.defineTemplate(id, extractTemplate(file, id));
	const html = Templates.render(id, data);
	return { html, logs };
}

test('aips-tmpl-broken-row renders one escaped row per broken link', needsUnderscore, () => {
	const { html } = render('templates/admin/broken-links.php', 'aips-tmpl-broken-row', {
		rows: [
			{ source_title: XSS, source_edit: '/a', anchor: 'one', url: 'https://x.test/1', occurrences: 3, occurrences_label: '3 times' },
			{ source_title: 'B', source_edit: '/b', anchor: 'two', url: 'https://x.test/2', occurrences: 1, occurrences_label: '1 times' },
			{ source_title: 'C', source_edit: '/c', anchor: 'three', url: 'https://x.test/3', occurrences_label: 'no count' },
		],
	});

	assert.equal(count(html, /<tr\b/g), 3);
	assert.match(html, /<span class="aips-text-muted aips-hidden">no count<\/span>/, 'a missing count hides the badge, as the old JS did');
	assert.match(html, XSS_ESCAPED);
	assert.doesNotMatch(html, XSS_RAW);
	assert.match(html, /<span class="aips-text-muted">3 times<\/span>/);
	assert.match(html, /<span class="aips-text-muted aips-hidden">1 times<\/span>/);
});

test('aips-tmpl-broken-pick-result and aips-tmpl-broken-fix loop over their lists', needsUnderscore, () => {
	const picks = render('templates/admin/broken-links.php', 'aips-tmpl-broken-pick-result', {
		posts: [{ id: 1, title: XSS, url: '/1' }, { id: 2, title: 'Two', url: '/2' }, { id: 3, title: 'Three', url: '/3' }],
	});
	assert.doesNotMatch(picks.html, XSS_RAW);
	assert.match(picks.html, XSS_ESCAPED);
	assert.equal(count(picks.html, /class="aips-btn aips-btn-sm aips-btn-ghost aips-broken-pick"/g), 3);
	assert.match(picks.html, /data-id="3" data-title="Three">Three</);

	const fixes = render('templates/admin/broken-links.php', 'aips-tmpl-broken-fix', { fixes: [] });
	assert.equal(fixes.html.trim(), '', 'an empty list renders only whitespace, so the JS checks length for the empty state');
});

test('aips-tmpl-link-report-row decides badges and the Suggest button per row', needsUnderscore, () => {
	const { html } = render('templates/admin/link-report.php', 'aips-tmpl-link-report-row', {
		rows: [
			{ id: 1, title: XSS, post_type: 'post', inbound: 0, outbound: 1, external: 0, broken: 0, clicks: 0, edit_url: '/e1', view_url: '/v1', is_orphan: true, suggestions: 2, suggestions_label: '2 pending', can_suggest: true },
			{ id: 2, title: 'Linked', post_type: 'page', inbound: 4, outbound: 1, external: 0, broken: 0, clicks: 5, edit_url: '/e2', view_url: '/v2', is_orphan: false, suggestions: 0, suggestions_label: '0 pending', can_suggest: false },
		],
	});

	assert.equal(count(html, /<tr data-post-id=/g), 2);
	assert.match(html, XSS_ESCAPED);
	assert.doesNotMatch(html, XSS_RAW);
	assert.match(html, /data-title="&lt;img src=x onerror=alert\(1\)&gt;"/);
	assert.equal(count(html, /aips-badge-warning aips-hidden/g), 1, 'only the non-orphan row hides the Orphan badge');
	assert.equal(count(html, /aips-badge-info aips-hidden/g), 1, 'only the row with no suggestions hides the count');
	assert.match(html, /aips-btn-primary aips-link-report-suggest" data-post-id="1"/);
	assert.match(html, /aips-btn-secondary aips-hidden aips-link-report-suggest" data-post-id="2"/);
});

test('aips-tmpl-link-suggestion-row toggles actions by status and disables Insert without an anchor', needsUnderscore, () => {
	const { html } = render('templates/admin/link-report.php', 'aips-tmpl-link-suggestion-row', {
		suggestions: [
			{ id: 10, status: 'pending', source_title: XSS, source_edit: '/s', anchor: '', anchor_label: '(no anchor)', anchor_source: 'gsc', context: 'ctx', confidence: 90 },
			{ id: 11, status: 'inserted', source_title: 'Done', source_edit: '/d', anchor: 'go', anchor_label: 'go', anchor_source: 'ai', context: 'ctx', confidence: 72 },
			{ id: 12, status: 'pending', source_title: 'Low', source_edit: '/l', anchor: 'x', anchor_label: 'x', anchor_source: 'ai', context: 'ctx', confidence: 50 },
		],
	});

	assert.equal(count(html, /data-suggestion-id=/g), 3);
	assert.doesNotMatch(html, XSS_RAW);
	assert.match(html, /aips-link-suggestion-apply" data-id="10" disabled>/);
	assert.match(html, /aips-link-suggestion-apply aips-hidden" data-id="11">/);
	assert.match(html, /aips-link-suggestion-apply" data-id="12">/);
	assert.match(html, /aips-link-suggestion-revert" data-id="11"/);
	assert.match(html, /aips-link-suggestion-revert aips-hidden" data-id="10"/);
	assert.match(html, /aips-badge-success">90%/);
	assert.match(html, /aips-badge-info">72%/);
	assert.match(html, /aips-badge-secondary">50%/);
	assert.equal(count(html, /aips-badge-info aips-hidden" title=/g), 2, 'only the Search Console suggestion shows the search-query badge');
});

test('aips-tmpl-autolink-run-row shows Undo only for runs that can be undone', needsUnderscore, () => {
	const { html } = render('templates/admin/link-report.php', 'aips-tmpl-autolink-run-row', {
		runs: [
			{ job_id: 'a', started: 'now', scope_label: XSS, processed: 1, total: 2, applied: 1, review: 0, status_label: 'Done', status_class: 'aips-badge-success', can_undo: true },
			{ job_id: 'b', started: 'then', scope_label: 'Orphans', processed: 2, total: 2, applied: 0, review: 1, status_label: 'Done', status_class: 'aips-badge-success', can_undo: false },
		],
	});

	assert.equal(count(html, /<tr>/g), 2);
	assert.doesNotMatch(html, XSS_RAW);
	assert.match(html, /aips-autolink-undo" data-job-id="a"/);
	assert.match(html, /aips-autolink-undo aips-hidden" data-job-id="b"/);
});

test('link panel source and suggestion templates loop and escape', needsUnderscore, () => {
	const file = 'templates/admin/internal-links-metabox.php';
	const sources = render(file, 'aips-tmpl-link-panel-source', {
		sources: [{ edit: '/1', title: XSS, anchor: 'a' }, { edit: '/2', title: 'Two', anchor: 'b' }],
	});
	assert.equal(count(sources.html, /<li>/g), 2);
	assert.doesNotMatch(sources.html, XSS_RAW);

	const suggestions = render(file, 'aips-tmpl-link-panel-suggestion', {
		labels: { insert: 'Insert', dismiss: 'Dismiss', undo: 'Undo', inserted: 'Inserted' },
		suggestions: [
			{ id: 1, status: 'pending', source_title: XSS, source_edit: '/1', confidence: 80, context_label: 'c', anchor: '' },
			{ id: 2, status: 'inserted', source_title: 'Two', source_edit: '/2', confidence: 90, context_label: 'c', anchor: 'go' },
		],
	});
	assert.equal(count(suggestions.html, /aips-link-panel-suggestion aips-link-suggestion-/g), 2);
	assert.doesNotMatch(suggestions.html, XSS_RAW);
	assert.match(suggestions.html, /aips-link-panel-apply" data-id="1" disabled>Insert</);
	assert.match(suggestions.html, /aips-link-panel-apply hidden" data-id="2">Insert</);
	assert.match(suggestions.html, /aips-link-panel-inserted">Inserted</);
});

test('aips-tmpl-il-location-card numbers each location and only prints a reason when there is one', needsUnderscore, () => {
	const { html } = render('templates/admin/internal-links.php', 'aips-tmpl-il-location-card', {
		suggestionId: 7,
		labels: { option: 'Option', reason: 'Why', withLink: 'With link', apply: 'Apply' },
		locations: [
			{ reason: XSS, match: 'a "quoted" match', replace: 'r', preview_html: 'safe <mark>anchor</mark>' },
			{ reason: '', match: 'm2', replace: 'r2', preview_html: 'two' },
		],
	});

	assert.equal(count(html, /aips-insert-location-card"/g), 2);
	assert.match(html, /Option 1</);
	assert.match(html, /Option 2</);
	assert.equal(count(html, /aips-insert-location-reason/g), 1);
	assert.doesNotMatch(html, XSS_RAW);
	assert.match(html, /data-match="a &quot;quoted&quot; match"/);
	assert.match(html, /safe <mark>anchor<\/mark>/, 'the pre-escaped preview keeps its highlight');
});

test('aips-tmpl-suggestion-card renders one card per author with only the meta fields present', needsUnderscore, () => {
	const { html } = render('templates/admin/authors.php', 'aips-tmpl-suggestion-card', {
		importLabel: 'Import Author',
		metaFields: [{ key: 'keywords', label: 'Keywords' }, { key: 'voice_tone', label: 'Voice' }],
		suggestions: [
			{ name: XSS, field_niche: 'Tech', description: 'd', keywords: 'k1' },
			{ name: 'Second', field_niche: 'Food', description: 'd2', keywords: 'k2', voice_tone: 'warm' },
		],
	});

	assert.equal(count(html, /class="aips-suggestion-card"/g), 2);
	assert.equal(count(html, /aips-suggestion-meta-row/g), 3);
	assert.match(html, /data-index="0"/);
	assert.match(html, /data-index="1"/);
	assert.match(html, /aria-label="Import Author: Second"/);
	assert.doesNotMatch(html, XSS_RAW);
});

test('aips-tmpl-indexer-audit-groups renders groups, tiers and rows, with real badge markup', needsUnderscore, () => {
	const { html } = render('templates/admin/content-intelligence-cannibalization.php', 'aips-tmpl-indexer-audit-groups', {
		labels: { editSource: 'Edit Source', editTarget: 'Edit Target' },
		groups: [{
			groupId: 'aips-sg-1', title: XSS, postType: 'post', sourceId: 5, riskClass: 'aips-risk-high', riskLabel: 'High', maxSimilarityPct: '91.0', auditType: 'post_duplicate',
			badge: { type: 'post', label: 'Post' },
			tiers: [
				{ riskGroupId: 'aips-sg-1-risk-high', iconClass: 'dashicons-arrow-down-alt2', riskClass: 'aips-risk-high', riskLabel: 'High', count: 1, candidateLabel: 'candidate', expanded: true,
					rows: [{ title: 'T1', postType: 'post', targetId: 6, sourceId: 5, date: 'd', similarityPct: 91, auditType: 'post_duplicate', badge: { type: 'post', label: 'Post' }, sourceEditUrl: '/s', targetEditUrl: '/t', canConsolidate: true }] },
				{ riskGroupId: 'aips-sg-1-risk-low', iconClass: 'dashicons-arrow-right-alt2', riskClass: 'aips-risk-low', riskLabel: 'Low', count: 2, candidateLabel: 'candidates', expanded: false,
					rows: [
						{ title: 'T2', postType: 'post', targetId: 7, sourceId: 5, date: 'd', similarityPct: 75, auditType: 'cannibalization', badge: { type: 'cannibalization', label: 'Risk' }, sourceEditUrl: '', targetEditUrl: '/t2', canConsolidate: false },
						{ title: 'T3', postType: 'post', targetId: 8, sourceId: 5, date: 'd', similarityPct: 74, auditType: 'post_duplicate', badge: { type: 'topic', label: 'Topic' }, sourceEditUrl: '', targetEditUrl: '', canConsolidate: false },
					] },
			],
		}],
	});

	assert.equal(count(html, /class="aips-audit-group-header"/g), 1);
	assert.equal(count(html, /class="aips-audit-risk-header /g), 2);
	assert.equal(count(html, /class="aips-audit-row /g), 3);
	assert.equal(count(html, /is-collapsed/g), 2, 'only the first tier starts expanded');
	assert.doesNotMatch(html, XSS_RAW);
	assert.match(html, /<span class="aips-entity-badge aips-entity-badge-post">Post<\/span>/, 'the group badge is markup, not escaped text');
	assert.doesNotMatch(html, /&lt;span class="aips-entity-badge/);
	assert.equal(count(html, /aips-consolidate-open/g), 1);
	assert.match(html, /data-a="5" data-b="6"/);
	assert.equal(count(html, /aips-audit-action-btn/g), 3);
});

/**
 * Tests for the dashboard row templates (templates/admin/dashboard.php) that
 * AIPS.Dashboard.updateDashboardData() renders after a date-range change.
 *
 * The controller sends text fields already HTML-escaped, so the templates
 * print them as-is ({{{ }}}) and must not escape them a second time. Links
 * and row actions are chosen by wp.template conditionals in the template.
 */
const assert = require('node:assert/strict');
const test = require('node:test');
const { loadTemplates, extractTemplate, SKIP_NO_UNDERSCORE } = require('./helpers/templates-harness');

const needsUnderscore = { skip: SKIP_NO_UNDERSCORE };
const FILE = 'templates/admin/dashboard.php';

function load(id) {
	const env = loadTemplates();
	env.document.defineTemplate(id, extractTemplate(FILE, id));
	return env;
}

const post = {
	id: 7,
	post_id: 42,
	generated_title: 'Tips &amp; tricks &lt;2026&gt;',
	template_name: 'How-To',
	creation_method: 'Scheduled',
	status: 'draft',
	status_badge: 'neutral',
	created_at_formatted: '2 hours ago',
	edit_url: 'https://example.com/wp-admin/post.php?post=42&#038;action=edit',
};

test('posts row links the title when there is an edit URL, without double-escaping', needsUnderscore, () => {
	const { Templates, logs } = load('aips-tmpl-dashboard-posts-row');
	const html = Templates.render('aips-tmpl-dashboard-posts-row', post);

	assert.match(html, /<a href="https:\/\/example\.com\/wp-admin\/post\.php\?post=42&#038;action=edit" class="cell-primary">Tips &amp; tricks &lt;2026&gt;<\/a>/);
	assert.doesNotMatch(html, /&amp;amp;|&amp;lt;/);
	assert.equal(logs.length, 0);
});

test('posts row shows plain text when there is no edit URL', needsUnderscore, () => {
	const { Templates } = load('aips-tmpl-dashboard-posts-row');
	const html = Templates.render('aips-tmpl-dashboard-posts-row', Object.assign({}, post, { edit_url: '' }));

	assert.match(html, /<div class="cell-primary">Tips &amp; tricks &lt;2026&gt;<\/div>/);
	assert.doesNotMatch(html, /<a [^>]*class="cell-primary"/);
});

test('posts row offers Publish Now only for draft and pending posts', needsUnderscore, () => {
	const { Templates } = load('aips-tmpl-dashboard-posts-row');
	const render = (status) => Templates.render('aips-tmpl-dashboard-posts-row', Object.assign({}, post, { status }));

	assert.match(render('draft'), /class="aips-dashboard-publish-post" data-id="42"/);
	assert.match(render('pending'), /aips-dashboard-publish-post/);
	assert.doesNotMatch(render('completed'), /aips-dashboard-publish-post/);
});

test('topics row offers Approve and Reject only for pending topics', needsUnderscore, () => {
	const { Templates } = load('aips-tmpl-dashboard-topics-row');
	const topic = { id: 9, topic_title: 'A &amp; B', author_name: 'Sam', score: '80', status: 'pending', status_badge: 'warning', generated_at_formatted: 'today' };

	const pending = Templates.render('aips-tmpl-dashboard-topics-row', topic);
	assert.match(pending, /<tr data-id="9">/);
	assert.match(pending, /aips-dashboard-approve-topic" data-id="9"/);
	assert.match(pending, /aips-dashboard-reject-topic"[^>]*data-id="9"/);
	assert.match(pending, /A &amp; B/);

	const approved = Templates.render('aips-tmpl-dashboard-topics-row', Object.assign({}, topic, { status: 'approved' }));
	assert.doesNotMatch(approved, /aips-dashboard-approve-topic|aips-dashboard-reject-topic/);
});

test('topic posts row links the title when there is an edit URL', needsUnderscore, () => {
	const { Templates } = load('aips-tmpl-dashboard-topic-posts-row');
	const row = { post_id: 42, generated_title: 'Title', topic_title: 'Topic', author_name: 'Sam', completed_at_formatted: 'today', edit_url: 'https://example.com/edit' };

	assert.match(Templates.render('aips-tmpl-dashboard-topic-posts-row', row), /<a href="https:\/\/example\.com\/edit" class="cell-primary">Title<\/a>/);
	assert.match(Templates.render('aips-tmpl-dashboard-topic-posts-row', Object.assign({}, row, { edit_url: '' })), /<div class="cell-primary">Title<\/div>/);
});

test('schedules row always offers Run Now and escapes the ID', needsUnderscore, () => {
	const { Templates } = load('aips-tmpl-dashboard-schedules-row');
	const html = Templates.render('aips-tmpl-dashboard-schedules-row', {
		id: '3"><b>',
		display_title: 'Weekly',
		method_label: 'Template Automation',
		status: 'completed',
		status_badge: 'success',
		created_at_formatted: 'today',
	});

	assert.match(html, /aips-dashboard-run-schedule" data-id="3&quot;&gt;&lt;b&gt;"/);
	assert.doesNotMatch(html, /"><b>/);
});

/**
 * Regression tests for the templates that moved a JS loop (one render() call
 * per item, joined as strings) into a native `<# _.each() #>` block, per
 * https://github.com/rpnunez/wp-ai-scheduler/issues/2273.
 *
 * Each template is read from its real PHP partial and rendered through the
 * same AIPS.Templates.render() entry point the admin scripts use.
 */
const assert = require('node:assert/strict');
const test = require('node:test');
const { loadTemplates, extractTemplate, SKIP_NO_UNDERSCORE } = require('./helpers/templates-harness');

const needsUnderscore = { skip: SKIP_NO_UNDERSCORE };

function count(html, pattern) {
	return (html.match(pattern) || []).length;
}

test('aips-tmpl-planner-topic-item renders one escaped row per topic', needsUnderscore, () => {
	const { Templates, document } = loadTemplates();
	const id = 'aips-tmpl-planner-topic-item';
	document.defineTemplate(id, extractTemplate('templates/admin/planner.php', id));

	const html = Templates.render(id, { topics: ['<script>alert(1)</script>', 'Topic B'] });

	assert.equal(count(html, /class="topic-item"/g), 2);
	assert.match(html, /&lt;script&gt;alert\(1\)&lt;\/script&gt;/);
	assert.match(html, /value="Topic B"/);
	assert.doesNotMatch(html, /<script>alert\(1\)<\/script>/);
});

test('aips-tmpl-ai-assist-history-item renders one row per history item', needsUnderscore, () => {
	const { Templates, document } = loadTemplates();
	const id = 'aips-tmpl-ai-assist-history-item';
	document.defineTemplate(id, extractTemplate('templates/partials/ai-assistance.php', id));

	const html = Templates.render(id, {
		items: [
			{ id: 1, response: 'Hello <b>', created_at: 'today', fieldId: 'f1', context: 'ctx' },
			{ id: 2, response: 'World', created_at: 'yesterday', fieldId: 'f1', context: 'ctx2' },
		],
	});

	assert.equal(count(html, /aips-ai-assist-history-item/g), 2);
	assert.match(html, /Hello &lt;b&gt;/);
	assert.match(html, /data-record-id="1"/);
	assert.match(html, /data-record-id="2"/);
});

test('aips-tmpl-il-page-btn renders one button per pagination descriptor', needsUnderscore, () => {
	const { Templates, document } = loadTemplates();
	const id = 'aips-tmpl-il-page-btn';
	document.defineTemplate(id, extractTemplate('templates/admin/internal-links.php', id));

	const html = Templates.render(id, {
		buttons: [
			{ page: 1, classes: 'aips-btn-secondary', label: '«' },
			{ page: 2, classes: 'aips-btn-primary', label: 2 },
			{ page: 3, classes: 'aips-btn-secondary', label: 3 },
		],
	});

	assert.equal(count(html, /data-page="/g), 3);
	assert.match(html, /data-page="2"/);
	assert.match(html, /aips-btn-primary/);
});

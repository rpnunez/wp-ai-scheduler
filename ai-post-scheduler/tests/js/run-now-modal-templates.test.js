/**
 * Tests for the Run Now modal templates (templates/admin/schedule.php)
 * rendered by AIPS.ScheduleRunNow.
 */
const assert = require('node:assert/strict');
const test = require('node:test');
const { loadTemplates, extractTemplate, SKIP_NO_UNDERSCORE } = require('./helpers/templates-harness');

const needsUnderscore = { skip: SKIP_NO_UNDERSCORE };
const FILE = 'templates/admin/schedule.php';

function render(id, data) {
	const env = loadTemplates();
	env.document.defineTemplate(id, extractTemplate(FILE, id));
	const html = env.Templates.render(id, data);
	assert.equal(env.logs.length, 0);
	return html;
}

test('summary shows timing and escapes notices', needsUnderscore, () => {
	const html = render('aips-tmpl-run-now-summary', {
		frequency: 'Once Weekly',
		next_run: 'Dec 29, 9:05 am',
		last_run: 'Never',
		notices: ['The last run failed: <b>boom</b>'],
	});

	assert.match(html, /Once Weekly/);
	assert.match(html, /Dec 29, 9:05 am/);
	assert.match(html, /&lt;b&gt;boom&lt;\/b&gt;/);
	assert.doesNotMatch(html, /<b>boom/);
});

test('sources lists every template with its fields', needsUnderscore, () => {
	const html = render('aips-tmpl-run-now-sources', {
		source_label: 'Campaign Templates',
		sources: ['First', 'R&D'].map((name) => ({
			name,
			edit_url: 'https://example.com/?a=1&b=2',
			edit_label: 'Edit Template',
			fields: [{ label: 'Output', value: '1 post' }],
		})),
	});

	assert.match(html, /<strong>First<\/strong>/);
	assert.match(html, /<strong>R&amp;D<\/strong>/);
	assert.equal(html.match(/<dt>Output<\/dt><dd>1 post<\/dd>/g).length, 2);
});

test('sources renders nothing visible when there is no template', needsUnderscore, () => {
	const html = render('aips-tmpl-run-now-sources', { source_label: 'Template', sources: [] });
	assert.equal(html.trim(), '');
});

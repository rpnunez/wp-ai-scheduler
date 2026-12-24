/**
 * The stress-test diff and single-run modals render with renderRaw() so the
 * pre-rendered rows can be inserted. AIPS.StressTest.escapeTemplateData()
 * must escape every other value (case labels, provider error summaries,
 * statuses, dates, provider and model names) before that.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const pluginRoot = path.resolve(__dirname, '../..');
const source = fs.readFileSync(path.join(pluginRoot, 'assets/js/admin-stress-test.js'), 'utf8').replace(/\r\n/g, '\n');
const templatesSource = fs.readFileSync(path.join(pluginRoot, 'assets/js/templates.js'), 'utf8');

function loadEscapeTemplateData() {
	const marker = 'escapeTemplateData: ';
	const start = source.indexOf(marker);
	const end = source.indexOf('\n\t\t},\n', start);
	assert.ok(start >= 0 && end > start, 'escapeTemplateData exists in admin-stress-test.js');
	const fnSource = source.slice(start + marker.length, end + '\n\t\t}'.length);

	const sandbox = { document: { getElementById: () => null }, jQuery: function () {}, console };
	sandbox.window = sandbox;
	vm.createContext(sandbox);
	vm.runInContext(templatesSource, sandbox);
	vm.runInContext('var AIPS = window.AIPS; var escapeTemplateData = ' + fnSource + ';', sandbox);
	return sandbox.escapeTemplateData;
}

test('escapeTemplateData escapes every value except the raw keys', () => {
	const escapeTemplateData = loadEscapeTemplateData();
	const out = escapeTemplateData({
		summary: 'Provider said <script>alert(1)</script>',
		provider: 'A&B "quoted"',
		passed: 3,
		missing: null,
		rowsHtml: '<tr><td>row</td></tr>',
	}, ['rowsHtml']);

	assert.equal(out.summary, 'Provider said &lt;script&gt;alert(1)&lt;/script&gt;');
	assert.equal(out.provider, 'A&amp;B &quot;quoted&quot;');
	assert.equal(out.passed, '3');
	assert.equal(out.missing, '');
	assert.equal(out.rowsHtml, '<tr><td>row</td></tr>');
});

test('the diff and single-run modals pass their data through escapeTemplateData', () => {
	assert.match(source, /renderRaw\('aips-tmpl-stress-diff-modal', this\.escapeTemplateData\(/);
	assert.match(source, /renderRaw\('aips-tmpl-stress-single-run', this\.escapeTemplateData\(/);
	assert.match(source, /Templates\.render\('aips-tmpl-stress-diff-row'/);
	assert.doesNotMatch(source, /renderRaw\('aips-tmpl-stress-diff-row'/);
});

test('the onboarding notice is rendered through an escaped template', () => {
	const onboarding = fs.readFileSync(path.join(pluginRoot, 'assets/js/onboarding.js'), 'utf8');
	const template = fs.readFileSync(path.join(pluginRoot, 'templates/admin/onboarding.php'), 'utf8');

	assert.match(onboarding, /AIPS\.Templates\.render\('aips-tmpl-onboarding-notice'/);
	assert.doesNotMatch(onboarding, /'<p>' \+ message/);
	assert.match(template, /<script type="text\/html" id="aips-tmpl-onboarding-notice">/);
});

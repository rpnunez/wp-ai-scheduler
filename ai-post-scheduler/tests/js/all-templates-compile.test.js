/**
 * Every `<script type="text/html">` template block under templates/ and
 * includes/ must compile under the wp.template-based AIPS.Templates engine.
 *
 * A stray `<#`, or a `{{ ... }}` that is not a valid JavaScript expression,
 * would make a template render as an empty string in wp-admin; this test
 * catches that for all templates at once. PHP tags are stripped first.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const { loadTemplates, SKIP_NO_UNDERSCORE } = require('./helpers/templates-harness');

const PLUGIN_ROOT = path.resolve(__dirname, '../..');
// Matches type and id in any order, with single or double quotes.
const BLOCK = /<script\b(?=[^>]*\btype=["']text\/html["'])[^>]*\bid=["']([^"']+)["'][^>]*>([\s\S]*?)<\/script>/gi;

function phpFiles(dir) {
	return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
		const full = path.join(dir, entry.name);
		if (entry.isDirectory()) {
			return phpFiles(full);
		}
		return entry.name.endsWith('.php') ? [full] : [];
	});
}

function collectTemplates() {
	const found = [];
	for (const dir of ['templates', 'includes']) {
		for (const file of phpFiles(path.join(PLUGIN_ROOT, dir))) {
			const source = fs.readFileSync(file, 'utf8');
			for (const match of source.matchAll(BLOCK)) {
				found.push({
					id: match[1],
					file: path.relative(PLUGIN_ROOT, file),
					html: match[2].replace(/<\?php[\s\S]*?\?>/g, ''),
				});
			}
		}
	}
	return found;
}

test('every template block compiles with wp.template settings', { skip: SKIP_NO_UNDERSCORE }, () => {
	const templates = collectTemplates();
	assert.ok(templates.length > 100, `expected the plugin's template blocks, found ${templates.length}`);

	const failures = [];
	for (const tpl of templates) {
		for (const raw of [false, true]) {
			const { Templates, document, logs } = loadTemplates();
			document.defineTemplate(tpl.id, tpl.html);
			if (raw) {
				Templates.renderRaw(tpl.id, {});
			} else {
				Templates.render(tpl.id, {});
			}
			if (logs.some((entry) => /could not compile/.test(String(entry[1])))) {
				failures.push(`${tpl.file}: #${tpl.id} (${raw ? 'renderRaw' : 'render'})`);
			}
		}
	}

	assert.deepEqual(failures, []);
});

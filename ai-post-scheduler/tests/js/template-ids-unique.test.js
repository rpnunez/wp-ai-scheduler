/**
 * Each `<script type="text/html">` template ID must be defined in exactly one
 * file under templates/ or includes/. Copies of the same template in two page
 * files drift apart, and a page that includes both gets a duplicate DOM ID
 * where the first copy silently wins. Shared templates belong in a partial
 * (templates/partials/js-templates/) included with include_once.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const pluginRoot = path.resolve(__dirname, '../..');
// Matches type and id in any order, with single or double quotes.
const BLOCK = /<script\b(?=[^>]*\btype=["']text\/html["'])[^>]*\bid=["']([^"']+)["'][^>]*>/gi;

function phpFiles(dir) {
	return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
		const full = path.join(dir, entry.name);
		if (entry.isDirectory()) {
			return phpFiles(full);
		}
		return entry.name.endsWith('.php') ? [full] : [];
	});
}

test('every template ID is defined in exactly one place', () => {
	const seen = new Map();

	for (const dir of ['templates', 'includes']) {
		for (const file of phpFiles(path.join(pluginRoot, dir))) {
			const source = fs.readFileSync(file, 'utf8');
			for (const match of source.matchAll(BLOCK)) {
				const where = path.relative(pluginRoot, file);
				seen.set(match[1], (seen.get(match[1]) || []).concat(where));
			}
		}
	}

	assert.ok(seen.size > 100, `expected the plugin's template blocks, found ${seen.size}`);

	const duplicates = [...seen].filter(([, files]) => files.length > 1).map(([id, files]) => `${id}: ${files.join(', ')}`);
	assert.deepEqual(duplicates, []);
});

test('shared template partials are included with include_once', () => {
	const pages = {
		'templates/partials/js-templates/author-topics.php': ['templates/admin/authors.php', 'templates/admin/author-topics.php'],
		'templates/partials/js-templates/stress-test-runs.php': ['templates/admin/stress-test.php', 'templates/admin/tab-stress-test-history.php'],
	};

	for (const [partial, includers] of Object.entries(pages)) {
		for (const page of includers) {
			const source = fs.readFileSync(path.join(pluginRoot, page), 'utf8');
			assert.ok(source.includes(`include_once AIPS_PLUGIN_DIR . '${partial}'`), `${page} includes ${partial} once`);
		}
	}
});

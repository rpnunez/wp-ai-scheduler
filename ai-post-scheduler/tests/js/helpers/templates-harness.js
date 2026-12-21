/**
 * Test harness for assets/js/templates.js (AIPS.Templates), for Node's
 * built-in test runner (`node --test`). No npm packages are needed.
 *
 * templates.js only touches `document.getElementById()` and the
 * `<script type="text/html">` element's `innerHTML`, so a tiny fake document
 * stands in for a browser DOM.
 *
 * Rendering goes through WordPress core's own Underscore build (the copy the
 * `wp-util` script handle loads in wp-admin). It is looked up, in order, at:
 *   1. $AIPS_UNDERSCORE_PATH (a path to underscore.min.js or underscore.js)
 *   2. $WP_CORE_DIR/wp-includes/js/underscore.min.js
 *   3. .docker/wp-html/wp-includes/js/underscore.min.js (`make sync-wp-core`)
 *   4. /var/www/html/wp-includes/js/underscore.min.js (inside the web container)
 *   5. $TMPDIR/wordpress/wp-includes/js/underscore.min.js (install-wp-tests.sh)
 *   6. require('underscore'), if a copy happens to be installed
 * When none is found, tests that need it are skipped with a message, and the
 * legacy-engine fallback is still tested.
 */
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const vm = require('node:vm');

const PLUGIN_ROOT = path.resolve(__dirname, '../../..');
const REPO_ROOT = path.resolve(PLUGIN_ROOT, '..');
const TEMPLATES_SOURCE = fs.readFileSync(path.join(PLUGIN_ROOT, 'assets/js/templates.js'), 'utf8');

/**
 * Find WordPress core's Underscore source.
 *
 * @return {{source: string, from: string}|null}
 */
function findUnderscore() {
	const coreFile = 'wp-includes/js/underscore.min.js';
	const candidates = [
		process.env.AIPS_UNDERSCORE_PATH,
		process.env.WP_CORE_DIR && path.join(process.env.WP_CORE_DIR, coreFile),
		path.join(REPO_ROOT, '.docker/wp-html', coreFile),
		path.join('/var/www/html', coreFile),
		path.join(process.env.TMPDIR || os.tmpdir(), 'wordpress', coreFile),
	].filter(Boolean);

	for (const file of candidates) {
		if (fs.existsSync(file)) {
			return { source: fs.readFileSync(file, 'utf8'), from: file };
		}
	}

	try {
		const file = require.resolve('underscore/underscore-umd-min.js');
		return { source: fs.readFileSync(file, 'utf8'), from: file };
	} catch (e) {
		return null;
	}
}

const UNDERSCORE = findUnderscore();

/**
 * Message used when a test is skipped because Underscore was not found.
 *
 * @type {string|false}
 */
const SKIP_NO_UNDERSCORE = UNDERSCORE
	? false
	: 'WordPress Underscore not found: set AIPS_UNDERSCORE_PATH or WP_CORE_DIR, or run `make sync-wp-core`';

/**
 * Minimal stand-in for the parts of `document` templates.js uses.
 *
 * @return {object}
 */
function createDocument() {
	const elements = new Map();

	return {
		getElementById(id) {
			return elements.get(id) || null;
		},
		defineTemplate(id, html) {
			elements.set(id, { id, type: 'text/html', innerHTML: html });
		},
		removeTemplate(id) {
			elements.delete(id);
		},
	};
}

/**
 * Load a fresh AIPS.Templates (empty caches and registry) in an isolated
 * context, as on a fresh page load.
 *
 * @param {object}  [options]
 * @param {boolean} [options.underscore=true] - Load Underscore (as wp-util does).
 * @param {object}  [options.wp]               - A `window.wp` object to expose.
 * @return {{Templates: object, document: object, logs: Array, window: object}}
 */
function loadTemplates(options = {}) {
	const document = createDocument();
	const logs = [];
	const console = {
		error: (...args) => logs.push(['error', ...args]),
		warn: (...args) => logs.push(['warn', ...args]),
		log: () => {},
	};
	const sandbox = { document, console, jQuery: function () {} };
	sandbox.window = sandbox;
	sandbox.self = sandbox;

	if (options.wp) {
		sandbox.wp = options.wp;
	}

	const context = vm.createContext(sandbox);

	if (options.underscore !== false) {
		if (!UNDERSCORE) {
			throw new Error(SKIP_NO_UNDERSCORE);
		}
		vm.runInContext(UNDERSCORE.source, context, { filename: 'underscore.js' });
	}

	vm.runInContext(TEMPLATES_SOURCE, context, { filename: 'templates.js' });

	return { Templates: sandbox.AIPS.Templates, document, logs, window: sandbox };
}

/**
 * Read a `<script type="text/html">` block from a real PHP template file and
 * strip its PHP tags. PHP inside the blocks only prints translated static
 * text, which is not what these tests check.
 *
 * @param {string} relativePath - Path under ai-post-scheduler/.
 * @param {string} id           - The template's element ID.
 * @return {string}
 */
function extractTemplate(relativePath, id) {
	const source = fs.readFileSync(path.join(PLUGIN_ROOT, relativePath), 'utf8');
	const match = source.match(new RegExp(`<script type="text/html" id="${id}">([\\s\\S]*?)<\\/script>`));

	if (!match) {
		throw new Error(`Template #${id} not found in ${relativePath}`);
	}

	return match[1].replace(/<\?php[\s\S]*?\?>/g, '');
}

module.exports = { loadTemplates, extractTemplate, SKIP_NO_UNDERSCORE, UNDERSCORE_FROM: UNDERSCORE && UNDERSCORE.from };

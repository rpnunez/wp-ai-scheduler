const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const pluginRoot = path.resolve(__dirname, '../..');
const adminSource = fs.readFileSync(path.join(pluginRoot, 'assets/js/admin.js'), 'utf8');
const marker = 'handleInitialTabFromHash: ';
const start = adminSource.indexOf(marker);
const end = adminSource.indexOf('\n        },\n\n        /**', start);
assert.ok(start >= 0 && end > start, 'shared initial tab handler exists');
const handlerSource = adminSource.slice(start + marker.length, end + '\n        }'.length);

function runInitialTab(url, settingsTabs, elements) {
	const location = new URL(url);
	let replaced = '';
	const window = {
		location: {
			href: location.href,
			search: location.search,
			hash: location.hash,
			replace(next) { replaced = next; }
		}
	};
	const document = {
		getElementById(id) { return elements[id] || null; }
	};
	function $(target) {
		if (target === window) {
			return { on() {} };
		}
		if (target === '#aips-settings-tab-nav [data-tab]') {
			return {
				filter(callback) {
					return { length: settingsTabs.filter(tab => callback.call({ tab })).length };
				}
			};
		}
		if (target && target.tab) {
			return { attr(name) { return name === 'data-tab' ? target.tab : ''; } };
		}
		if (target && target.panel) {
			return { closest() { return { attr() { return target.panel; } }; } };
		}
		return { length: 0 };
	}
	const AIPS = { findTabLink() { return { length: 0 }; } };
	const aipsAdminL10n = { sectionLabels: { 'aips-generated-posts': 'Generated Posts', 'aips-partial-generations': 'Partial Generations' } };
	const handler = vm.runInNewContext('(' + handlerSource + ')', { $, AIPS, window, document, URL, URLSearchParams, aipsAdminL10n });
	handler.call({});
	return replaced;
}

test('legacy Settings AI hash becomes a canonical server tab', function() {
	const result = runInitialTab('https://example.test/wp-admin/admin.php?page=aips-settings#settings-ai', ['settings-general', 'settings-ai'], {});
	assert.equal(new URL(result).searchParams.get('tab'), 'settings-ai');
	assert.equal(new URL(result).hash, '#settings-ai');
});

test('legacy API key section hash selects the containing tab and real anchor', function() {
	const result = runInitialTab('https://example.test/wp-admin/admin.php?page=aips-settings#aips_api_keys_section', ['settings-general', 'settings-api-keys'], {
		aips_api_keys_section_card: { id: 'aips_api_keys_section_card', panel: 'settings-api-keys-tab' }
	});
	assert.equal(new URL(result).searchParams.get('tab'), 'settings-api-keys');
	assert.equal(new URL(result).hash, '#aips_api_keys_section_card');
});

test('legacy content strategy hash selects the Settings strategy tab', function() {
	const result = runInitialTab('https://example.test/wp-admin/admin.php?page=aips-settings#content-strategy', ['settings-general', 'settings-content-strategy'], {});
	assert.equal(new URL(result).searchParams.get('tab'), 'settings-content-strategy');
});

test('legacy partial generation hash selects the Content server tab, although its panel is not in the page', function() {
	const result = runInitialTab('https://example.test/wp-admin/admin.php?page=aips-generated-posts#aips-partial-generations', [], {});
	assert.equal(new URL(result).searchParams.get('tab'), 'aips-partial-generations');
});

test('a Content hash that names no tab does not redirect', function() {
	assert.equal(runInitialTab('https://example.test/wp-admin/admin.php?page=aips-generated-posts#constructor', [], {}), '');
	assert.equal(runInitialTab('https://example.test/wp-admin/admin.php?page=aips-generated-posts#some-section', [], {}), '');
});

test('canonical route and unrelated schedule modal hash do not redirect', function() {
	assert.equal(runInitialTab('https://example.test/wp-admin/admin.php?page=aips-settings&tab=settings-ai#settings-ai', ['settings-ai'], {}), '');
	assert.equal(runInitialTab('https://example.test/wp-admin/admin.php?page=aips-automations&tab=schedules#open_schedule_modal', [], {}), '');
});

test('Monetized Posts offer filter participates in saved-filter restore', function() {
	assert.match(adminSource, /filterParamKeys = \[[^\]]*'offer_id'/);
	const monetizedTable = fs.readFileSync(path.join(pluginRoot, 'includes/tables/class-aips-monetized-posts-list-table.php'), 'utf8');
	assert.match(monetizedTable, /<select name="offer_id"/);
});

function runFilterInit(url, initialSaved) {
	const functionMarker = 'initListTables: ';
	const functionStart = adminSource.indexOf(functionMarker);
	const functionEnd = adminSource.indexOf('\n        }\n    });', functionStart);
	assert.ok(functionStart >= 0 && functionEnd > functionStart);
	const functionSource = adminSource.slice(functionStart + functionMarker.length, functionEnd + '\n        }'.length);
	const storage = new Map();
	if (initialSaved) {
		storage.set('aips_table_filters_monetized', JSON.stringify(initialSaved));
	}
	const handlers = {};
	const buttons = [];
	const form = { on() {}, find() { return { val() { return ''; }, each() {} }; } };
	const wrapElement = {};
	const wrap = {
		data(name) { return name === 'table-id' ? 'monetized' : true; },
		find() { return form; },
		prepend(button) { buttons.push(button); },
		on(event, selector, handler) { handlers[selector] = handler; }
	};
	function $(target) {
		if (target === '.aips-list-table-wrap') {
			return { each(callback) { callback.call(wrapElement); } };
		}
		if (target === wrapElement) {
			return wrap;
		}
		return { attr() { return ''; }, val() { return ''; } };
	}
	const window = { location: { href: url, search: new URL(url).search } };
	const localStorage = {
		getItem(key) { return storage.get(key) || null; },
		setItem(key, value) { storage.set(key, value); },
		removeItem(key) { storage.delete(key); }
	};
	const document = { createElement() { return {}; } };
	const aipsAdminL10n = { persistTableFilters: true, restoreTableFilters: 'Restore saved filters' };
	const init = vm.runInNewContext('(' + functionSource + ')', { $, window, document, localStorage, aipsAdminL10n, URL, URLSearchParams });
	init();
	return { buttons, handlers, storage, window };
}

test('offer-only saved filter has an explicit restore action that preserves the route', function() {
	const state = runFilterInit('https://example.test/wp-admin/admin.php?page=aips-generated-posts&tab=aips-monetized-posts', { offer_id: '42' });
	assert.equal(state.buttons.length, 1);
	assert.equal(state.window.location.href, 'https://example.test/wp-admin/admin.php?page=aips-generated-posts&tab=aips-monetized-posts');
	state.handlers['.aips-restore-table-filters']();
	const restored = new URL(state.window.location.href);
	assert.equal(restored.searchParams.get('page'), 'aips-generated-posts');
	assert.equal(restored.searchParams.get('tab'), 'aips-monetized-posts');
	assert.equal(restored.searchParams.get('offer_id'), '42');
});

test('explicit offer filter refreshes the saved value', function() {
	const state = runFilterInit('https://example.test/wp-admin/admin.php?page=aips-generated-posts&tab=aips-monetized-posts&offer_id=17', { offer_id: '42' });
	assert.equal(JSON.parse(state.storage.get('aips_table_filters_monetized')).offer_id, '17');
});

test('syncDocumentTitleFromRail updates document.title while preserving WordPress site suffix', function() {
	const fnMarker = 'syncDocumentTitleFromRail: ';
	const fnStart = adminSource.indexOf(fnMarker);
	const fnEnd = adminSource.indexOf('\n        },', fnStart);
	assert.ok(fnStart >= 0 && fnEnd > fnStart, 'syncDocumentTitleFromRail exists');
	const fnSource = adminSource.slice(fnStart + fnMarker.length, fnEnd + '\n        }'.length);

	const document = { title: 'Settings \u2039 AI Post Scheduler \u2039 DevStackTips \u2014 WordPress' };
	const aipsAdminL10n = {
		pluginTitle: 'AI Post Scheduler',
		hubTitle: 'Settings',
		defaultTab: 'settings-general'
	};
	const syncTitle = vm.runInNewContext('(' + fnSource + ')', { document, aipsAdminL10n });

	const makeLink = (label) => ({
		find() { return { first() { return { text() { return label; } }; } }; }
	});

	syncTitle(makeLink('Engine'), 'settings-ai');
	assert.equal(document.title, 'Engine \u2039 Settings \u2039 AI Post Scheduler \u2039 DevStackTips \u2014 WordPress');

	syncTitle(makeLink('General'), 'settings-general');
	assert.equal(document.title, 'Settings \u2039 AI Post Scheduler \u2039 DevStackTips \u2014 WordPress');
});

test('syncDocumentTitleFromRail prefers localized section labels and route tabs retitle the page', function() {
	const fnMarker = 'syncDocumentTitleFromRail: ';
	const fnStart = adminSource.indexOf(fnMarker);
	const fnEnd = adminSource.indexOf('\n        },', fnStart);
	const fnSource = adminSource.slice(fnStart + fnMarker.length, fnEnd + '\n        }'.length);

	const document = { title: 'Article Structures \u2039 Studio \u2039 AI Post Scheduler \u2039 DevStackTips \u2014 WordPress' };
	const aipsAdminL10n = {
		pluginTitle: 'AI Post Scheduler',
		hubTitle: 'Studio',
		defaultTab: 'templates',
		sectionLabels: { structures: 'Article Structures', 'structure-sections': 'Structure Sections' }
	};
	const syncTitle = vm.runInNewContext('(' + fnSource + ')', { document, aipsAdminL10n });
	const plainLink = {
		find() { return { first() { return { text() { return ''; } }; } }; },
		text() { return 'Link text'; }
	};

	syncTitle(plainLink, 'structure-sections');
	assert.equal(document.title, 'Structure Sections \u2039 Studio \u2039 AI Post Scheduler \u2039 DevStackTips \u2014 WordPress');

	const switchStart = adminSource.indexOf('switchAipsTab: function');
	const switchEnd = adminSource.indexOf('\n        },', switchStart);
	const switchSource = adminSource.slice(switchStart, switchEnd);
	assert.match(
		switchSource,
		/if \(routeTab && !\$tabLink\.closest\('\.aips-modal'\)\.length\) \{\s*AIPS\.syncDocumentTitleFromRail\(\$tabLink, routeTab\);/,
		'non-rail route tabs keep document.title in sync'
	);
});

test('script-built Pending Review rows link to the History page, like the server-built rows', function() {
	const source = fs.readFileSync(path.join(pluginRoot, 'assets/js/admin-post-review.js'), 'utf8');
	const links = Array.from(source.matchAll(/var historyUrl\s*= ([^;]+);/g), match => vm.runInNewContext(match[1], { postId: 7, historyId: 42 }));
	assert.equal(links.length, 2);
	links.forEach(link => assert.equal(link, 'admin.php?page=aips-history&history_id=42&post_id=7'));
});

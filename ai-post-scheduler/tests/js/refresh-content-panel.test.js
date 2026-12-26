const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/admin.js'), 'utf8').replace(/\r\n/g, '\n');
const marker = 'refreshContentPanel: ';
const start = source.indexOf(marker);
const end = source.indexOf('\n        },', start);
const code = source.slice(start + marker.length, end + '\n        }'.length);

// A page is described by the panel each selector finds in it.
function refresh(oldPage, newPage, fails) {
	const log = { replaced: null, toasts: [], callbacks: 0 };
	const set = (name) => ({
		length: name ? 1 : 0,
		closest() { return this; },
		has() { return this; },
		first() { return this; },
		replaceWith(next) { log.replaced = [name, next.name]; },
		name
	});
	const root = (page) => ({ find: (selector) => set(page[selector]) });
	const document = {};
	const $ = (target) => (target === document ? root(oldPage) : { append: () => root(newPage) });
	$.parseHTML = () => [];
	$.get = (url, done) => {
		if (!fails) {
			done('');
		}
		return { fail(handler) { if (fails) { handler(); } } };
	};
	const context = {
		$, document,
		location: { href: '/', reload() { throw new Error('page reloaded'); } },
		aipsAdminL10n: { listRefreshFailed: 'refresh failed' },
		AIPS: { Utilities: { showToast: (message) => log.toasts.push(message) } }
	};
	vm.runInNewContext('(' + code + ')', context)('.list', '#none', () => { log.callbacks++; });
	return log;
}

test('replaces the list panel', () => {
	const log = refresh({ '.list': 'old list' }, { '.list': 'new list' });
	assert.deepEqual(log.replaced, ['old list', 'new list']);
	assert.equal(log.callbacks, 1);
});

test('swaps the empty state for the list when the first item is added, and back', () => {
	assert.deepEqual(refresh({ '.aips-content-panel': 'empty' }, { '.list': 'list' }).replaced, ['empty', 'list']);
	assert.deepEqual(refresh({ '.list': 'list' }, { '.aips-content-panel': 'empty' }).replaced, ['list', 'empty']);
});

test('says so instead of reloading when the list cannot be refreshed', () => {
	[refresh({}, {}), refresh({ '.list': 'list' }, {}, true)].forEach((log) => {
		assert.equal(log.replaced, null);
		assert.deepEqual(log.toasts, ['refresh failed']);
	});
});

test('the schedules list is refreshed by the class its table really has', () => {
	const table = fs.readFileSync(path.join(__dirname, '../../includes/tables/class-aips-schedules-list-table.php'), 'utf8');
	assert.match(table, /'aips-schedules-table'/);
	assert.match(table, /class="aips-list-table-wrap/);
	assert.match(code, /\.aips-list-table-wrap/);
	assert.equal(source.split("refreshContentPanel('.aips-schedules-table'").length - 1, 2);
	assert.ok(!source.includes("refreshContentPanel('.aips-schedule-table'"));
});

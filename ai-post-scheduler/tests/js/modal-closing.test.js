/**
 * Tests for closing dialogs in admin.js, used on every admin page of the plugin:
 * Escape hides the frontmost dialog, a click outside hides the clicked one.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin.js'), 'utf8');

function extract(name) {
	const marker = name + ': function';
	const start = source.indexOf(marker);
	const end = source.indexOf('\n        },', start);
	assert.ok(start >= 0 && end > start, name + ' exists');
	return '(' + source.slice(start + name.length + 2, end) + '\n})';
}

/**
 * @param {Array<Object>} modals Dialogs in document order: { id, zIndex, visible }.
 */
function load(modals) {
	const handlers = {};
	const document = {};

	function $(target) {
		if (target === document) {
			return {
				on(event, selector, handler) {
					if (typeof selector === 'string') {
						handlers[event + ' ' + selector] = handler;
					} else {
						handlers[event] = handlers[event] || selector;
					}
				},
			};
		}
		if (target === '.aips-modal:visible') {
			const open = modals.filter((modal) => modal.visible);
			return { each(callback) { open.forEach((modal) => callback.call(modal)); } };
		}
		assert.equal(typeof target, 'object', 'Unexpected selector: ' + target);
		return {
			css(property) {
				assert.equal(property, 'z-index');
				return target.zIndex;
			},
			hasClass: (name) => name === 'aips-modal' && modals.includes(target),
			hide() { target.visible = false; },
		};
	}

	const AIPS = { closeAllRowActionMenus() {} };
	const context = { $, AIPS, document };
	AIPS.closeTopModal = vm.runInNewContext(extract('closeTopModal'), context);
	vm.runInNewContext(extract('bindCoreEvents'), context).call({});

	return {
		press: (key) => handlers.keydown({ key }),
		click: (target) => handlers['click .aips-modal']({ target }),
		open: () => modals.filter((modal) => modal.visible).map((modal) => modal.id),
	};
}

const modal = (id, zIndex, visible = true) => ({ id, zIndex, visible });

test('Escape closes the dialog with the highest z-index first', () => {
	const page = load([modal('front', '100001'), modal('back', '100000')]);

	page.press('Escape');
	assert.deepEqual(page.open(), ['back']);
	page.press('Escape');
	assert.deepEqual(page.open(), []);
});

test('at the same z-index the later dialog is in front', () => {
	const page = load([modal('first', '100000'), modal('second', '100000')]);

	page.press('Escape');
	assert.deepEqual(page.open(), ['first']);
});

test('a z-index of auto counts as 0', () => {
	const page = load([modal('numbered', '1'), modal('auto', 'auto')]);

	page.press('Escape');
	assert.deepEqual(page.open(), ['auto']);

	const below = load([modal('auto', 'auto'), modal('negative', '-1')]);
	below.press('Escape');
	assert.deepEqual(below.open(), ['negative']);
});

test('hidden dialogs are ignored and nothing happens without an open one', () => {
	const hidden = modal('hidden', '999999', false);
	const page = load([modal('shown', '100000'), hidden]);

	page.press('Escape');
	assert.deepEqual(page.open(), []);
	page.press('Escape');
	assert.deepEqual(page.open(), []);
});

test('other keys close nothing', () => {
	const page = load([modal('shown', '100000')]);

	page.press('Enter');
	assert.deepEqual(page.open(), ['shown']);
});

test('a click outside hides only the clicked dialog, a click inside hides none', () => {
	const back = modal('back', '100000');
	const page = load([back, modal('front', '100001')]);

	page.click({ id: 'content of a dialog' });
	assert.deepEqual(page.open(), ['back', 'front']);
	page.click(back);
	assert.deepEqual(page.open(), ['front']);
});

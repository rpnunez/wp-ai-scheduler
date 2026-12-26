const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const read = (file) => fs.readFileSync(path.join(__dirname, '../../assets/js', file), 'utf8').replace(/\r\n/g, '\n');
const admin = read('admin.js');
const integrations = read('admin-integrations.js');

function method(source, indent, name) {
	const start = source.search(new RegExp('\\n' + indent + name + ': function ?\\('));
	assert.notEqual(start, -1, name + ' exists');
	return source.slice(start, source.indexOf('\n' + indent + '},', start));
}

test('editing keeps saved choices the dropdowns no longer offer', function () {
	const edit = method(admin, '        ', 'editTemplate');
	assert.match(edit, /setSavedSelectValue\('#post_author', t\.post_author, t\.post_author_name\)/);
	assert.match(edit, /setSavedSelectValue\('#post_status'/);

	const schedule = method(admin, '        ', 'editSchedule');
	assert.match(schedule, /setSavedSelectValue\('#schedule_template', templateId\)/);
	assert.match(schedule, /setSavedSelectValue\('#article_structure_id', articleStructureId\)/);
});

test('new forms do not offer choices kept for an earlier edit', function () {
	['openTemplateModal', 'openScheduleModal'].forEach(function (name) {
		assert.match(method(admin, '        ', name), /\.aips-unavailable-option'\)\.remove\(\)/, name);
	});
});

test('the integrations panel listens for toggle while capturing', function () {
	// "toggle" does not bubble, so $(document).on('toggle', selector) never runs.
	assert.doesNotMatch(integrations, /\.on\('toggle'/);
	assert.match(method(integrations, '\t\t', 'bindEvents'), /document\.addEventListener\('toggle',[\s\S]*?\}, true\);/);
});

test('the integrations panel is reset whenever a template form opens', function () {
	['openTemplateModal', 'editTemplate'].forEach(function (name) {
		assert.match(method(admin, '        ', name), /AIPS\.resetIntegrationsPanel\(\)/, name);
	});
	assert.match(method(integrations, '\t\t', 'resetPanel'), /_savedMappings = \{\}/);
});

test('a paused campaign warns, and warns again only while the schedule is active', function () {
	const start = admin.indexOf('\tfunction updateScheduleCampaignNotice() {');
	assert.notEqual(start, -1);
	const body = admin.slice(start, admin.indexOf('\n\t}\n', start) + 3);
	const shown = function (notice, active) {
		const seen = {};
		const $ = (selector) => ({
			attr: () => notice,
			is: () => active,
			text(value) { seen[selector] = { text: value }; return this; },
			toggle(on) { seen[selector].on = on; }
		});
		new Function('$', body + '\nupdateScheduleCampaignNotice();')($);
		return [seen['#schedule_campaign_notice'].on, seen['#schedule_active_campaign_notice'].on];
	};
	assert.deepEqual(shown('Paused', true), [true, true]);
	assert.deepEqual(shown('Paused', false), [true, false]);
	assert.deepEqual(shown(undefined, true), [false, false]);
});

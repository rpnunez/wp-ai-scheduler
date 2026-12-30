const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.join(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'assets/js/admin.js'), 'utf8');
const template = fs.readFileSync(path.join(root, 'templates/admin/templates.php'), 'utf8');

function method(name) {
	const start = source.indexOf('        ' + name + ': function(');
	assert.notEqual(start, -1, name + ' exists');
	return source.slice(source.indexOf('function(', start), source.indexOf('\n        },', start) + 10);
}

// Run wizardGoToStep on a 4-step modal and return the Save button's classes.
function saveButtonClasses(steps) {
	const classes = new Set(['aips-btn', 'aips-btn-secondary', 'aips-wizard-save-btn']);
	const other = {};
	['show', 'hide', 'removeClass', 'addClass', 'each'].forEach(function (m) { other[m] = function () { return other; }; });
	const save = {
		addClass(c) { classes.add(c); return save; },
		removeClass(c) { classes.delete(c); return save; }
	};
	const modal = {
		length: 1,
		data(key) { return key === 'wizard-steps' ? 4 : undefined; },
		find(selector) { return selector === '.aips-wizard-save-btn' ? save : other; }
	};
	const AIPS = { updateWizardSummary() {} };
	const goToStep = new Function('AIPS', '$', 'return ' + method('wizardGoToStep'))(AIPS, function () { return other; });
	steps.forEach(function (step) { goToStep(step, modal); });
	return classes;
}

test('Save is the primary button on the last wizard step only', function () {
	const last = saveButtonClasses([1, 4]);
	assert.ok(last.has('aips-btn-primary'));
	assert.ok(!last.has('aips-btn-secondary'));

	const back = saveButtonClasses([4, 3]);
	assert.ok(back.has('aips-btn-secondary'));
	assert.ok(!back.has('aips-btn-primary'));
});

// Run the add, edit and save handlers against a minimal form, answering AJAX by hand.
function templateForm() {
	const values = {};
	const requests = [];
	const page = { title: '', postSave: null, toasts: [], refreshed: 0 };
	const $ = function (selector) {
		const node = {
			0: { reset() { values['#template_id'] = ''; }, checkValidity() { return true; } },
			length: 1,
			val(v) { if (v === undefined) { return values[selector] || ''; } values[selector] = v; return node; },
			data() { return 7; },
			is() { return false; },
			find(child) { return $(selector + ' ' + child); },
			text(v) { if (selector === '#aips-template-modal .aips-modal-title') { page.title = v; } return node; }
		};
		['prop', 'hide', 'show', 'toggle', 'remove', 'trigger', 'focus', 'each', 'append', 'empty', 'attr', 'closest'].forEach(function (m) {
			node[m] = function () { return node; };
		});
		return node;
	};
	$.ajax = function (request) { requests.push(request); return request; };

	const AIPS = new Proxy({
		templateFormSession: 0,
		getFirstInvalidStep() { return null; },
		showPostSaveActions(id) { page.postSave = id; },
		refreshContentPanel() { page.refreshed++; },
		Utilities: { withLock() {}, showToast(message) { page.toasts.push(message); } }
	}, { get(target, key) { return key in target ? target[key] : (key === 'PostImages' ? undefined : function () {}); } });

	const strings = { addNewTemplate: 'Add New Template', editTemplate: 'Edit Template', draftSaved: 'Draft saved' };
	const event = { preventDefault() {} };
	const run = function (name) {
		new Function('AIPS', '$', 'aipsTemplatesL10n', 'aipsAdminL10n', 'aipsAjax', 'subjectPolicy', 'WIZARD_REQUIRED_FIELDS', 'return ' + method(name))(
			AIPS, $, strings, {}, {}, function () {}, []
		).call({}, event);
		return requests[requests.length - 1];
	};
	return {
		page: page,
		id() { return values['#template_id']; },
		add() { run('openTemplateModal'); },
		edit(id) { run('editTemplate').success({ success: true, data: { template: { id: id, name: 'T' + id } } }); },
		saveDraft() { return run('saveDraftTemplate'); },
		save() { return run('saveTemplate'); }
	};
}

const saved = { success: true, data: { template_id: 42, message: 'Template saved' } };

test('the template modal header follows add, edit and draft mode', function () {
	const form = templateForm();
	form.add();
	assert.equal(form.page.title, 'Add New Template');
	form.saveDraft().success(saved);
	assert.equal(form.page.title, 'Edit Template');
	assert.equal(form.id(), 42);
	form.add();
	assert.equal(form.page.title, 'Add New Template');
	form.edit(5);
	assert.equal(form.page.title, 'Edit Template');
});

test('a slow draft save does not take over a template opened meanwhile', function () {
	const form = templateForm();
	form.add();
	const draft = form.saveDraft();
	form.edit(5);
	draft.success(saved);
	assert.equal(form.id(), 5);

	const second = form.saveDraft();
	form.add();
	second.success(saved);
	assert.equal(form.id(), '');
	assert.equal(form.page.title, 'Add New Template');
	assert.deepEqual(form.page.toasts, ['Draft saved', 'Draft saved']);
});

test('a slow save shows the next steps only when its form is still open', function () {
	const form = templateForm();
	form.add();
	form.save().success(saved);
	assert.equal(form.page.postSave, 42);

	form.page.postSave = null;
	form.add();
	const request = form.save();
	form.edit(5);
	request.success(saved);
	assert.equal(form.page.postSave, null);
	assert.equal(form.page.refreshed, 1);
	assert.deepEqual(form.page.toasts, ['Template saved']);
});

test('a slow schedule save closes the modal only when its form is still open', function () {
	let hidden = 0;
	let request;
	const node = { length: 1, val() { return ''; }, is() { return false; }, hide() { hidden++; } };
	const $ = function () { return node; };
	$.ajax = function (options) { request = options; return options; };
	const AIPS = {
		scheduleFormSession: 1,
		getFirstInvalidStep() { return null; },
		refreshContentPanel() {},
		Utilities: { withLock() {}, showToast() {} }
	};
	const save = new Function('AIPS', '$', 'aipsAjax', 'aipsAdminL10n', 'aipsScheduleL10n', 'subjectPolicy', 'return ' + method('saveSchedule'))(
		AIPS, $, {}, {}, {}, function () {}
	);
	const response = { success: true, data: { schedule_id: 3, message: 'Saved' } };

	save.call({}, { preventDefault() {} });
	request.success(response);
	assert.equal(hidden, 1);

	save.call({}, { preventDefault() {} });
	AIPS.scheduleFormSession++;
	request.success(response);
	assert.equal(hidden, 1);

	['openScheduleModal', 'editSchedule', 'cloneSchedule'].forEach(function (name) {
		assert.ok(method(name).includes('AIPS.scheduleFormSession++;'), name + ' starts a new form session');
	});
});

test('both wizards are dialogs labelled by their header', function () {
	const schedule = fs.readFileSync(path.join(root, 'templates/admin/schedule.php'), 'utf8');
	[[template, 'aips-template-modal'], [schedule, 'aips-schedule-modal']].forEach(function (pair) {
		assert.match(pair[0], new RegExp('id="' + pair[1] + '"[^>]*role="dialog"[^>]*aria-labelledby="' + pair[1] + '-title"'));
		assert.match(pair[0], new RegExp('<h2 id="' + pair[1] + '-title" class="aips-modal-title"'));
	});
});

test('the optional subject fields come after the title prompt and its variables help', function () {
	const order = [
		'$aips_context_vars = array(',
		'id="title_prompt"',
		'aips-ai-variables-instructions',
		'id="subject_prompt"',
		"'template_subject_policy'",
		'id="excerpt_prompt"',
		'id="generate_slug"'
	].map(function (needle) {
		const at = template.indexOf(needle);
		assert.notEqual(at, -1, needle + ' exists');
		return at;
	});
	assert.deepEqual(order, order.slice().sort(function (a, b) { return a - b; }));
});

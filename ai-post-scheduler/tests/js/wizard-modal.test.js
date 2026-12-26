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

test('the template modal header follows add, edit and draft mode', function () {
	const setTitle = "$('#aips-template-modal').find('.aips-modal-title').text(aipsTemplatesL10n.";
	assert.ok(method('openTemplateModal').includes(setTitle + 'addNewTemplate)'));
	assert.ok(method('editTemplate').includes(setTitle + 'editTemplate)'));
	assert.ok(method('saveDraftTemplate').includes(setTitle + 'editTemplate)'));

	const modal = template.slice(template.indexOf('id="aips-template-modal"'));
	assert.match(modal.slice(0, modal.indexOf('aips-wizard-progress')), /class="aips-modal-title"/);
});

test('the optional subject fields come after the title prompt and its variables help', function () {
	const order = [
		'$aips_context_vars = array(',
		'id="title_prompt"',
		'aips-ai-variables-instructions',
		'id="subject_prompt"',
		"'template_subject_policy'",
		'id="generate_slug"'
	].map(function (needle) {
		const at = template.indexOf(needle);
		assert.notEqual(at, -1, needle + ' exists');
		return at;
	});
	assert.deepEqual(order, order.slice().sort(function (a, b) { return a - b; }));
});

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/admin.js'), 'utf8');

function method(name) {
	const match = source.match(new RegExp(name + ':\\s*function\\([^)]*\\)\\s*\\{([\\s\\S]*?)\\n\\s{8}\\},'));
	assert.ok(match, name + ' is defined');
	return match[1];
}

test('template source group selectors are scoped to the template modal', function () {
	assert.doesNotMatch(source, /input\[name="source_group_ids\[\]"\]/, 'no unscoped selector can match the Authors source group checkboxes');
	assert.match(method('isTemplateSourcesInvalid'), /#aips-template-modal \.aips-template-source-group-cb/);
});

test('leaving Step 2 backwards reports the sources problem, not other required fields', function () {
	['wizardBack', 'wizardStepClick'].forEach(function (name) {
		const body = method(name);
		assert.match(body, /AIPS\.reportTemplateSourcesInvalid\(/, name + ' reports the sources message');
		assert.doesNotMatch(body, /validateWizardStep\(2,/, name + ' does not run full Step 2 required-field validation');
	});
	assert.match(method('validateWizardStep'), /AIPS\.reportTemplateSourcesInvalid\(L10n\)/);
});

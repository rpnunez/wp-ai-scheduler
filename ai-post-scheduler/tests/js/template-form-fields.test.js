const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/admin.js'), 'utf8');

function method(name) {
	const start = source.indexOf('        ' + name + ': function(');
	assert.notEqual(start, -1, name + ' exists');
	const end = source.indexOf('\n        },', start);
	return source.slice(start, end);
}

['saveTemplate', 'saveDraftTemplate', 'testTemplate', 'previewPrompts', 'editTemplate'].forEach(function (name) {
	test(name + ' handles the excerpt prompt', function () {
		assert.match(method(name), /\$\('#excerpt_prompt'\)\.val\(/);
	});
});

['saveTemplate', 'saveDraftTemplate', 'testTemplate'].forEach(function (name) {
	test(name + ' sends the slug and source settings', function () {
		const body = method(name);
		['generate_slug', 'slug_prompt', 'include_sources', 'source_group_ids'].forEach(function (field) {
			assert.match(body, new RegExp('\\b' + field + ':'), name + ' sends ' + field);
		});
	});
});

test('the summary treats a whitespace-only excerpt prompt as the standard excerpt', function () {
	function summary(value) {
		const texts = {};
		const element = function (selector) {
			return {
				val: function () { return selector === '#excerpt_prompt' ? value : ''; },
				is: function () { return false; },
				text: function (text) {
					if (text === undefined) {
						return '';
					}
					texts[selector] = text;
				}
			};
		};
		const update = new Function('$', 'AIPS', 'aipsTemplatesL10n', 'aipsAdminL10n',
			'return {' + method('updateTemplateWizardSummary') + '\n}}.updateTemplateWizardSummary;'
		)(element, {}, { excerptStandard: 'Standard' }, {});
		update({ find: element });
		return texts['#summary_excerpt_prompt'];
	}

	assert.equal(summary(' \n '), 'Standard');
	assert.equal(summary(' Ask a question. '), 'Ask a question.');
});

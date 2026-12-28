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

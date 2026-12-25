const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/admin.js'), 'utf8');

function method(name) {
	const start = source.indexOf('        ' + name + ': function(');
	assert.notEqual(start, -1, name + ' exists');
	return source.slice(source.indexOf('function(', start), source.indexOf('\n        },', start) + 10);
}

// Just enough jQuery for the builder: values by selector, one active cadence tab.
function builder() {
	const values = { '#schedule_builder_time': '09:00' };
	let cadence = 'weekly';
	const $ = function (selector) {
		const node = {
			val(v) { if (v === undefined) { return values[selector]; } values[selector] = v; return node; },
			data(key) { return key === 'cadence' ? cadence : undefined; },
			addClass() {
				const tab = /cadence-tab\[data-cadence="(\w+)"\]/.exec(selector);
				if (tab) { cadence = tab[1]; }
				return node;
			},
			text(v) { return v === undefined ? '' : node; }
		};
		['removeClass', 'attr', 'hide', 'show', 'toggle', 'find'].forEach(function (m) { node[m] = function () { return node; }; });
		return node;
	};
	const AIPS = {};
	['initScheduleBuilder', 'updateScheduleBuilderSummary', 'onScheduleCadenceChanged'].forEach(function (name) {
		AIPS[name] = new Function('$', 'AIPS', 'return ' + method(name) + ';')($, AIPS);
	});
	return {
		AIPS,
		values,
		saved: () => ({ frequency: values['#schedule_frequency'], start: values['#schedule_start_time'] })
	};
}

['bi_weekly', 'every_8_hours', 'fifteen_minutes', 'hourly', 'monthly', 'monthly_last', 'every_tuesday', 'daily'].forEach(function (frequency) {
	test('editing keeps a stored ' + frequency + ' schedule unchanged', function () {
		const b = builder();
		b.AIPS.initScheduleBuilder(frequency, 1900000000, '2030-03-17T13:46');
		assert.deepEqual(b.saved(), { frequency, start: '2030-03-17T13:46' });
	});
});

test('monthly keeps the picked day', function () {
	[[15, 'monthly', /-15T/], ['last', 'monthly_last', /-(28|29|30|31)T/], [30, 'monthly_30', /-(28|29|30)T/]].forEach(function (c) {
		const b = builder();
		b.AIPS.initScheduleBuilder('monthly', null);
		b.AIPS.scheduleBuilderMonthDay = c[0];
		b.AIPS.onScheduleCadenceChanged();
		assert.equal(b.saved().frequency, c[1]);
		assert.match(b.saved().start, c[2]);
	});
});

test('changing the time of a monthly schedule keeps its day of month', function () {
	const b = builder();
	b.AIPS.initScheduleBuilder('monthly', 1900000000, '2030-03-10T13:46');
	b.values['#schedule_builder_time'] = '18:00';
	b.AIPS.onScheduleCadenceChanged();
	assert.match(b.saved().start, /-10T18:00$/);
});

test('advanced sends the selected frequency', function () {
	const b = builder();
	b.AIPS.initScheduleBuilder('bi_weekly', null);
	b.values['#schedule_builder_advanced_frequency'] = 'every_8_hours';
	b.AIPS.onScheduleCadenceChanged();
	assert.equal(b.saved().frequency, 'every_8_hours');
});

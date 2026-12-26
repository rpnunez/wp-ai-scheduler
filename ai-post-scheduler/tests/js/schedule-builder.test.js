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
	['initScheduleBuilder', 'updateScheduleBuilderSummary', 'onScheduleCadenceChanged', 'onScheduleBuilderInputChange', 'getSiteNow', 'formatLocalDateTime', 'getNextFreeDate', 'getScheduleStartError'].forEach(function (name) {
		AIPS[name] = new Function('$', 'AIPS', 'aipsScheduleL10n', 'return ' + method(name) + ';')($, AIPS, { startDateInPast: 'past' });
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

// A day relative to today, as YYYY-MM-DD in site time.
function day(b, offset) {
	const now = b.AIPS.getSiteNow();
	return b.AIPS.formatLocalDateTime(new Date(now.getFullYear(), now.getMonth(), now.getDate() + offset)).slice(0, 10);
}

function change(b, id, value) {
	b.values['#' + id] = value;
	b.AIPS.onScheduleBuilderInputChange({ target: { id } });
}

test('changing the time of a two-week schedule keeps its date', function () {
	const b = builder();
	const date = day(b, 11);
	b.AIPS.initScheduleBuilder('bi_weekly', 1900000000, date + 'T09:00');
	change(b, 'schedule_builder_time', '14:00');
	assert.deepEqual(b.saved(), { frequency: 'bi_weekly', start: date + 'T14:00' });
});

test('an overdue two-week schedule moves by two weeks', function () {
	const b = builder();
	b.AIPS.initScheduleBuilder('bi_weekly', 1700000000, day(b, -3) + 'T09:00');
	change(b, 'schedule_builder_time', '14:00');
	assert.equal(b.saved().start, day(b, 11) + 'T14:00');
});

test('the start date of an advanced schedule can be chosen', function () {
	const b = builder();
	b.AIPS.initScheduleBuilder('bi_weekly', null);
	change(b, 'schedule_builder_start_date', day(b, 5));
	assert.equal(b.saved().start, day(b, 5) + 'T09:00');
	assert.equal(b.AIPS.getScheduleStartError(), null);

	change(b, 'schedule_builder_start_date', day(b, -1));
	assert.equal(b.AIPS.getScheduleStartError().selector, '#schedule_builder_start_date');
});

test('a one-time schedule needs a date that has not passed', function () {
	const b = builder();
	b.AIPS.initScheduleBuilder('once', null);
	assert.equal(b.AIPS.getScheduleStartError(), null, 'the suggested date is in the future');

	change(b, 'schedule_builder_date', day(b, -1));
	assert.deepEqual(b.AIPS.getScheduleStartError(), { step: 2, selector: '#schedule_builder_date', message: 'past' });
});

test('an unchanged past date of a saved one-time schedule is accepted', function () {
	const b = builder();
	b.AIPS.initScheduleBuilder('once', 1700000000, day(b, -3) + 'T09:00');
	assert.equal(b.AIPS.getScheduleStartError(), null);
	change(b, 'schedule_builder_time', '10:00');
	assert.equal(b.AIPS.getScheduleStartError().step, 2);
});

// The wizard's "Next Scheduled Runs" preview, with dates kept as YYYY-MM-DD HH:MM.
function nextRuns(frequency, start) {
	const from = source.indexOf('	function computeNextScheduleRuns(');
	assert.notEqual(from, -1, 'computeNextScheduleRuns exists');
	const body = source.slice(from, source.indexOf('\n	}\n', from) + 3);
	const values = { '#schedule_start_time': start, '#schedule_frequency': frequency };
	const pad = (n) => String(n).padStart(2, '0');
	class LocalDate extends Date {
		toLocaleString() {
			return this.getFullYear() + '-' + pad(this.getMonth() + 1) + '-' + pad(this.getDate()) + ' ' + pad(this.getHours()) + ':' + pad(this.getMinutes());
		}
	}
	const $ = (selector) => ({ val: () => values[selector] });
	return new Function('$', 'Date', body + '\nreturn computeNextScheduleRuns;')($, LocalDate)(3);
}

[
	['weekly', '2030-01-07T09:00', ['2030-01-07 09:00', '2030-01-14 09:00', '2030-01-21 09:00']],
	['bi_weekly', '2030-01-07T09:00', ['2030-01-07 09:00', '2030-01-21 09:00', '2030-02-04 09:00']],
	['every_8_hours', '2030-01-07T09:00', ['2030-01-07 09:00', '2030-01-07 17:00', '2030-01-08 01:00']],
	['fifteen_minutes', '2030-01-07T09:00', ['2030-01-07 09:00', '2030-01-07 09:15', '2030-01-07 09:30']],
	['monthly', '2030-01-15T09:00', ['2030-01-15 09:00', '2030-02-15 09:00', '2030-03-15 09:00']],
	['monthly_30', '2030-02-28T09:00', ['2030-02-28 09:00', '2030-03-30 09:00', '2030-04-30 09:00']],
	['monthly_last', '2030-02-28T09:00', ['2030-02-28 09:00', '2030-03-31 09:00', '2030-04-30 09:00']]
].forEach(function (c) {
	test('next runs preview follows the ' + c[0] + ' cadence', function () {
		assert.deepEqual(nextRuns(c[0], c[1]), c[2]);
	});
});

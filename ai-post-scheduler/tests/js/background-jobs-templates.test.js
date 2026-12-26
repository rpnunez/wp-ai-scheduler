/**
 * Tests for the Jobs table row and Job details templates
 * (templates/admin/background-processes.php) rendered by AIPS.BackgroundJobs.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const { loadTemplates, extractTemplate, SKIP_NO_UNDERSCORE } = require('./helpers/templates-harness');

const needsUnderscore = { skip: SKIP_NO_UNDERSCORE };
const FILE = 'templates/admin/background-processes.php';

function render(id, data) {
	const env = loadTemplates();
	env.document.defineTemplate(id, extractTemplate(FILE, id));
	const html = env.Templates.render(id, data);
	assert.equal(env.logs.length, 0);
	return html;
}

const actions = (html) => [...html.matchAll(/data-aips-job-action="(\w+)"/g)].map((m) => m[1]);

test('a row shows only the buttons its status allows', needsUnderscore, () => {
	const paused = render('aips-tmpl-job-row', { job_id: 'a', can_resume: true, can_cancel: true, cancel_text: 'Cancel' });
	assert.deepEqual(actions(paused), ['details', 'resume', 'cancel']);
	assert.match(paused, />Cancel<\/button>/);

	const done = render('aips-tmpl-job-row', { job_id: 'a' });
	assert.deepEqual(actions(done), ['details']);
	assert.doesNotMatch(done, /Read-only|Copy job ID/);
});

test('the read-only reason is a tooltip on the job name', needsUnderscore, () => {
	const html = render('aips-tmpl-job-row', { type_label: 'Auto-link run', read_only_reason: 'Use "Link Report"' });
	assert.match(html, /title="Use &quot;Link Report&quot;">Auto-link run<\/strong>/);
});

test('details list metadata, status and timeline in that order', needsUnderscore, () => {
	const html = render('aips-tmpl-job-detail', {
		initiated_text: 'Author: <b>Jane</b> · Manual',
		status_label: 'Running',
		timeline_complete: true,
		timeline: [
			{ status: 'completed', status_label: 'Completed', title: 'R&D post', history_id: 7, post_url: 'https://example.com/?a=1&b=2' },
			{ status: 'started', status_label: 'Started', title: 'Started.', history_id: 0 },
		],
	});

	const order = ['aips-jobs-detail-grid', 'aips-jobs-detail-status', 'aips-jobs-timeline'].map((text) => html.indexOf(text));
	assert.ok(order[0] > -1 && order[0] < order[1] && order[1] < order[2], String(order));
	assert.match(html, /Author: &lt;b&gt;Jane/);
	assert.match(html, /R&amp;D post/);
	assert.equal(html.match(/data-history-id="7"/g).length, 1);
	assert.doesNotMatch(html, /data-history-id="0"/);
});

function loadDetailText() {
	// The harness drops PHP, so put the translatable texts back first.
	const source = fs.readFileSync(path.resolve(__dirname, '../..', FILE), 'utf8');
	const template = source
		.match(/<script type="text\/html" id="aips-tmpl-job-detail">([\s\S]*?)<\/script>/)[1]
		.replace(/<\?php esc_html_e\('([^']*)', 'ai-post-scheduler'\); \?>/g, '$1')
		.replace(/<\?php[\s\S]*?\?>/g, '');
	const env = loadTemplates();
	env.document.defineTemplate('aips-tmpl-job-detail', template);
	return (data) => env.Templates.render('aips-tmpl-job-detail', Object.assign({ timeline: [], timeline_complete: true }, data));
}

test('an empty timeline claims that nothing happened only before the job starts', needsUnderscore, () => {
	const text = loadDetailText();

	assert.match(text({ status: 'pending', started_at: 0 }), /Nothing has happened yet\./);
	['paused', 'failed', 'cancelled', 'completed'].forEach((status) => {
		assert.match(text({ status, started_at: 0 }), /No history has been recorded for this job\./);
	});
	assert.doesNotMatch(text({ status: 'pending', started_at: 5 }), /Nothing has happened yet/);
});

test('a timeline that could not be loaded is not shown as empty', needsUnderscore, () => {
	const text = loadDetailText();
	const failed = /history could not be loaded because of a database error/;
	const empty = /No history has been recorded|Nothing has happened yet/;

	['pending', 'completed'].forEach((status) => {
		const html = text({ status, timeline_failed: true });
		assert.match(html, failed);
		assert.doesNotMatch(html, empty);
	});

	const partial = text({ timeline_failed: true, timeline: [{ status: 'paused', status_label: 'Paused', title: 'Paused by Jane.' }] });
	assert.match(partial, failed);
	assert.match(partial, /Paused by Jane\./);

	assert.doesNotMatch(text({ status: 'completed' }), failed);
});

test('the list is loaded once after an action, whether it worked or not', () => {
	const source = fs.readFileSync(path.resolve(__dirname, '../../assets/js/background-jobs.js'), 'utf8');
	const window = {};
	vm.runInNewContext(source, { window, document: {}, jQuery: () => ({ ready() {} }) });

	[
		['done', { success: true, data: { message: 'Paused.' } }, 'success'],
		['done', { success: false, data: { message: 'Busy.' } }, 'error'],
		['fail', { status: 500, responseJSON: { data: { message: 'Server error.' } } }, 'error'],
	].forEach(([outcome, response, type]) => {
		const log = { requests: [], fetches: 0, toasts: [] };
		const panel = Object.assign(Object.create(window.AIPS.BackgroundJobs), {
			post(action, data) {
				log.requests.push([action, data.job_id]);
				const request = {};
				['done', 'fail'].forEach((name) => {
					request[name] = (handler) => {
						if (name === outcome) {
							handler(response);
						}
						return request;
					};
				});
				return request;
			},
			fetch() { log.fetches++; },
			toast(message, kind) { log.toasts.push(kind); },
			lock() {},
		});

		panel.runAction('aips_jobs_pause', 'job-1');

		assert.deepEqual(log, { requests: [['aips_jobs_pause', 'job-1']], fetches: 1, toasts: [type] });
	});
});

/**
 * AI Post Scheduler – Background Jobs panel
 *
 * Filterable, paginated list of every row in wp_aips_jobs on
 * Diagnostics → Background Processes, with per-job details, Cancel and Retry.
 *
 * Data comes from the aips_jobs_* AJAX actions (AIPS_Background_Jobs_Controller).
 * Live updates ride on the Heartbeat payload that background-processes.js
 * already requests (data.aips_bg.jobs = the open jobs): visible rows are
 * patched in place, and the page is re-fetched only when the set of open jobs
 * changes. There is no separate polling.
 *
 * Filters are mirrored into the URL (jobs_status, jobs_type, jobs_group,
 * jobs_search, jobs_process, jobs_page) so reloads and links keep them.
 */
(function ($) {
	'use strict';

	window.AIPS = window.AIPS || {};
	var AIPS = window.AIPS;

	var L10n = window.aipsJobsL10n || {};

	AIPS.BackgroundJobs = {

		/** @type {Object} Current filters. */
		filters: {
			status: 'all',
			job_type: '',
			group_name: '',
			search: '',
			process: '',
			page: 1
		},

		/** @type {Object<string,Object>} Rows on screen, keyed by job_id. */
		rows: {},

		/** @type {number} Sequence number of the latest list request. */
		requestSeq: 0,

		/** @type {?string} Sorted open-job IDs seen in the last Heartbeat tick. */
		lastOpenKey: null,

		/** @type {boolean} Refresh requested while a list query was in flight. */
		refreshPending: false,

		/** @type {?number} Debounce timer for the search box. */
		searchTimer: null,

		/** @type {number} Milliseconds to wait after typing before searching. */
		SEARCH_DELAY: 300,

		/** @type {Object} Last list response (paging info). */
		pageInfo: { page: 1, total_pages: 1, total: 0, per_page: 25 },

		init: function () {
			this.$panel = $('[data-aips-jobs]');
			if (!this.$panel.length) {
				return;
			}

			this.$body = this.$panel.find('[data-aips-jobs-body]');
			this.$modal = $('#aips-job-detail-modal');

			this.readUrl();
			this.syncControls();
			this.bindEvents();
			this.fetch();
		},

		bindEvents: function () {
			var self = this;

			this.$panel.on('click', '[data-aips-jobs-status]', function (e) {
				e.preventDefault();
				self.setFilter('status', $(this).attr('data-aips-jobs-status'));
			});

			this.$panel.on('change', 'select[data-aips-jobs-filter]', function () {
				var key = $(this).attr('data-aips-jobs-filter');
				if (key === 'job_type' && $(this).val()) {
					self.filters.process = '';
				}
				self.setFilter(key, $(this).val());
			});

			this.$panel.on('input', '[data-aips-jobs-filter="search"]', function () {
				var value = $(this).val();
				clearTimeout(self.searchTimer);
				self.searchTimer = setTimeout(function () {
					self.setFilter('search', $.trim(value));
				}, self.SEARCH_DELAY);
			});

			this.$panel.on('click', '[data-aips-jobs-page]', function (e) {
				e.preventDefault();
				var delta = $(this).attr('data-aips-jobs-page') === 'next' ? 1 : -1;
				self.filters.page = Math.max(1, self.pageInfo.page + delta);
				self.update();
			});

			this.$panel.on('click', '[data-aips-jobs-refresh]', function (e) {
				e.preventDefault();
				self.fetch($(this));
			});

			this.$panel.on('click', '[data-aips-jobs-clear-process]', function (e) {
				e.preventDefault();
				self.setFilter('process', '');
			});

			this.$panel.on('click', '[data-aips-jobs-copy]', function (e) {
				e.preventDefault();
				self.copy($(this).attr('data-aips-jobs-copy'));
			});

			this.$panel.on('click', '[data-aips-job-action]', this.onRowAction.bind(this));

			// "View jobs" links on the Processes table.
			$(document).on('click', '[data-aips-jobs-process]', function (e) {
				e.preventDefault();
				self.filters.job_type = '';
				self.filters.status = 'all';
				self.setFilter('process', $(this).attr('data-aips-jobs-process'));
				self.scrollToPanel();
			});

			$(document).on('heartbeat-tick', function (e, data) {
				if (data && data.aips_bg && Array.isArray(data.aips_bg.jobs)) {
					self.onHeartbeat(data.aips_bg.jobs);
				}
			});
		},

		// ---------------------------------------------------------------------
		// Filters and URL
		// ---------------------------------------------------------------------

		/**
		 * Change one filter, go back to page 1, and reload.
		 *
		 * @param {string} key   Filter key.
		 * @param {string} value New value.
		 */
		setFilter: function (key, value) {
			this.filters[key] = value || (key === 'status' ? 'all' : '');
			this.filters.page = 1;
			this.update();
		},

		update: function () {
			this.syncControls();
			this.writeUrl();
			this.fetch();
		},

		/** @return {string[]} Job types sent to the server for the current filters. */
		getJobTypes: function () {
			var processes = L10n.processes || {};

			if (this.filters.process && processes[this.filters.process]) {
				return processes[this.filters.process].job_types || [];
			}

			return this.filters.job_type ? [this.filters.job_type] : [];
		},

		readUrl: function () {
			var params;
			try {
				params = new URLSearchParams(window.location.search);
			} catch (err) {
				return;
			}

			var processes = L10n.processes || {};
			var statuses  = L10n.statusFilters || {};

			var status = params.get('jobs_status');
			if (status && Object.prototype.hasOwnProperty.call(statuses, status)) {
				this.filters.status = status;
			}

			var process = params.get('jobs_process');
			if (process && processes[process]) {
				this.filters.process = process;
			} else {
				this.filters.job_type = params.get('jobs_type') || '';
			}

			this.filters.group_name = params.get('jobs_group') || '';
			this.filters.search     = params.get('jobs_search') || '';
			this.filters.page       = Math.max(1, parseInt(params.get('jobs_page'), 10) || 1);
		},

		writeUrl: function () {
			if (!window.history || !window.history.replaceState) {
				return;
			}

			var url;
			try {
				url = new URL(window.location.href);
			} catch (err) {
				return;
			}

			var map = {
				jobs_status: this.filters.status !== 'all' ? this.filters.status : '',
				jobs_type: this.filters.process ? '' : this.filters.job_type,
				jobs_group: this.filters.group_name,
				jobs_search: this.filters.search,
				jobs_process: this.filters.process,
				jobs_page: this.filters.page > 1 ? String(this.filters.page) : ''
			};

			$.each(map, function (name, value) {
				if (value) {
					url.searchParams.set(name, value);
				} else {
					url.searchParams.delete(name);
				}
			});

			window.history.replaceState(window.history.state, '', url.toString());
		},

		/** Reflect the filters in the pills, selects, search box and process banner. */
		syncControls: function () {
			var self = this;

			this.$panel.find('[data-aips-jobs-status]').each(function () {
				var active = $(this).attr('data-aips-jobs-status') === self.filters.status;
				$(this).toggleClass('is-active', active).attr('aria-pressed', active ? 'true' : 'false');
			});

			var $type = this.$panel.find('select[data-aips-jobs-filter="job_type"]');
			$type.val(this.filters.process ? '' : this.filters.job_type);
			if ($type.val() === null) {
				// Unknown value from the URL: fall back to all types.
				this.filters.job_type = '';
				$type.val('');
			}

			var $group = this.$panel.find('select[data-aips-jobs-filter="group_name"]');
			$group.val(this.filters.group_name);
			if ($group.val() === null) {
				this.filters.group_name = '';
				$group.val('');
			}

			var $search = this.$panel.find('[data-aips-jobs-filter="search"]');
			// Compare trimmed text, so the box keeps a typed trailing space ("rate ").
			if ($.trim($search.val()) !== this.filters.search) {
				$search.val(this.filters.search);
			}

			var process = (L10n.processes || {})[this.filters.process];
			this.$panel.find('[data-aips-jobs-process-banner]').prop('hidden', !process);
			this.$panel.find('[data-aips-jobs-process-label]').text(
				process ? this.format(L10n.showingProcess || 'Showing jobs for %s', process.label) : ''
			);
		},

		scrollToPanel: function () {
			var top = this.$panel.offset().top - 40;
			$('html, body').animate({ scrollTop: Math.max(0, top) }, 200);
		},

		// ---------------------------------------------------------------------
		// Loading and rendering
		// ---------------------------------------------------------------------

		/**
		 * @param {string} action AJAX action.
		 * @param {Object} data   Request data.
		 * @return {jqXHR}
		 */
		post: function (action, data) {
			return $.post(L10n.ajaxUrl, $.extend({ action: action, nonce: L10n.nonce }, data || {}));
		},

		/**
		 * Load the current page. Responses to older requests are ignored.
		 *
		 * @param {jQuery} [$btn] Button to disable while loading.
		 */
		fetch: function ($btn) {
			var self = this;
			var seq  = ++this.requestSeq;

			var process = (L10n.processes || {})[this.filters.process];
			if (process && !(process.job_types || []).length) {
				// A process with no job rows must show an empty list, never every job.
				// The bumped seq makes any in-flight request skip its own cleanup, so
				// clear its loading state here and replace its counts and paging.
				var zero = {};
				$.each(L10n.statusFilters || {}, function (key) {
					zero[key] = 0;
				});

				this.$panel.removeClass('is-loading');
				this.refreshPending = false;
				this.render({ jobs: [], total: 0, page: 1, total_pages: 1, per_page: this.pageInfo.per_page, status_counts: zero });
				this.renderMessage(L10n.noProcessJobs || 'This process has no jobs to list.');
				return $.Deferred().resolve().promise();
			}

			this.$panel.addClass('is-loading');

			var request = this.post('aips_jobs_query', {
				status: this.filters.status,
				job_type: this.getJobTypes(),
				group_name: this.filters.group_name,
				search: this.filters.search,
				page: this.filters.page
			}).done(function (response) {
				if (seq !== self.requestSeq) {
					return;
				}
				if (response && response.success) {
					self.render(response.data);
				} else {
					self.renderMessage((response && response.data && response.data.message) || L10n.loadFailed);
				}
			}).fail(function (xhr) {
				if (seq === self.requestSeq) {
					self.renderMessage(self.errorMessage(xhr, L10n.loadFailed));
				}
			}).always(function () {
				if (seq === self.requestSeq) {
					self.$panel.removeClass('is-loading');

					if (self.refreshPending) {
						self.refreshPending = false;
						self.fetch();
					}
				}
			});

			if ($btn && $btn.length) {
				$btn.prop('disabled', true);
				request.always(function () {
					$btn.prop('disabled', false);
				});
			}

			return request;
		},

		/**
		 * @param {Object} data aips_jobs_query response data.
		 */
		render: function (data) {
			var self = this;
			var jobs = data.jobs || [];

			this.pageInfo = {
				page: data.page || 1,
				total_pages: data.total_pages || 1,
				total: data.total || 0,
				per_page: data.per_page || 25
			};

			// The server clamps out-of-range pages; keep the URL in step.
			if (this.filters.page !== this.pageInfo.page) {
				this.filters.page = this.pageInfo.page;
				this.writeUrl();
			}

			this.rows = {};

			if (!jobs.length) {
				this.renderMessage(this.hasFilters() ? L10n.noMatches : L10n.noJobs);
			} else {
				var html = $.map(jobs, function (job) {
					self.rows[job.job_id] = job;
					return AIPS.Templates.render('aips-tmpl-job-row', self.rowView(job));
				}).join('');
				this.$body.html(html);
			}

			this.renderCounts(data.status_counts || {});
			this.renderPagination();
		},

		/**
		 * @param {string} message Text for a single full-width row.
		 */
		renderMessage: function (message) {
			this.$body.html(AIPS.Templates.render('aips-tmpl-jobs-message-row', { message: message || '' }));
			if (!$.isEmptyObject(this.rows)) {
				this.rows = {};
			}
			this.renderPagination();
		},

		/**
		 * @param {Object<string,number>} counts Status pill key => count.
		 */
		renderCounts: function (counts) {
			this.$panel.find('[data-aips-jobs-count]').each(function () {
				var key = $(this).attr('data-aips-jobs-count');
				$(this).text(counts[key] !== undefined ? Number(counts[key]).toLocaleString() : '');
			});
		},

		renderPagination: function () {
			var info  = this.pageInfo;
			var empty = !info.total;
			var first = empty ? 0 : (info.page - 1) * info.per_page + 1;
			var last  = empty ? 0 : Math.min(info.total, info.page * info.per_page);

			this.$panel.find('[data-aips-jobs-range]').text(
				empty ? '' : this.format(L10n.range || '%1$s–%2$s of %3$s', first.toLocaleString(), last.toLocaleString(), Number(info.total).toLocaleString())
			);
			this.$panel.find('[data-aips-jobs-page="prev"]').prop('disabled', empty || info.page <= 1);
			this.$panel.find('[data-aips-jobs-page="next"]').prop('disabled', empty || info.page >= info.total_pages);
		},

		/** @return {boolean} Whether any filter narrows the list. */
		hasFilters: function () {
			var f = this.filters;
			return f.status !== 'all' || !!f.job_type || !!f.group_name || !!f.search || !!f.process;
		},

		/**
		 * Template values for one job row. Every value is escaped by AIPS.Templates.render().
		 *
		 * @param {Object} job Formatted job from the server.
		 * @return {Object}
		 */
		rowView: function (job) {
			var hidden = function (condition) { return condition ? 'hidden' : ''; };
			var timing = this.timingText(job);

			return $.extend({}, job, {
				row_class: job.status === 'running' ? 'aips-bg-active' : '',
				part_of: job.process_label ? this.format(L10n.partOf || 'Part of: %s', job.process_label) : '',
				part_of_hidden: hidden(!job.process_label),
				error_hidden: hidden(!job.has_error),
				progress_text: this.progressText(job),
				failed_text: this.failedText(job),
				failed_hidden: hidden(!job.failed),
				attempts_text: Number(job.attempts).toLocaleString() + ' / ' + Number(job.max_retries).toLocaleString(),
				created_text: job.created_at_display ? this.format(L10n.created || 'Created %s', job.created_at_display) : '',
				timing_text: timing,
				timing_hidden: hidden(!timing),
				retry_hidden: hidden(!job.can_retry),
				retry_note_hidden: hidden(!job.retry_note),
				cancel_hidden: hidden(!job.can_cancel),
				readonly_hidden: hidden(job.is_managed)
			});
		},

		/**
		 * Items handled so far (processed + failed), matching how the server computes the percent.
		 *
		 * @param {Object} job Job.
		 * @return {string} "4 / 10 (40%)", or just the handled count when the total is unknown.
		 */
		progressText: function (job) {
			var handled = (Number(job.processed || 0) + Number(job.failed || 0)).toLocaleString();
			if (!job.total) {
				return handled;
			}
			return handled + ' / ' + Number(job.total).toLocaleString() + ' (' + job.percent + '%)';
		},

		/**
		 * @param {Object} job Job.
		 * @return {string}
		 */
		failedText: function (job) {
			return job.failed ? this.format(L10n.failedCount || '%s failed', Number(job.failed).toLocaleString()) : '';
		},

		/**
		 * Second timing line: when an open job runs next, else when it finished or started.
		 *
		 * @param {Object} job Job.
		 * @return {string}
		 */
		timingText: function (job) {
			if (job.is_open && job.next_run_at_display) {
				return this.format(L10n.nextRun || 'Next run %s', job.next_run_at_display);
			}
			if (job.finished_at_display) {
				return this.format(L10n.finished || 'Finished %s', job.finished_at_display);
			}
			if (job.started_at_display) {
				return this.format(L10n.started || 'Started %s', job.started_at_display);
			}
			return '';
		},

		// ---------------------------------------------------------------------
		// Heartbeat
		// ---------------------------------------------------------------------

		/**
		 * Patch visible rows from the Heartbeat's open jobs, and re-fetch when
		 * the set of open jobs changed (a job started, finished, failed, was
		 * paused or stopped).
		 *
		 * The key is job IDs only: a working job flips between pending and
		 * running on every slice, and those flips are patched in place rather
		 * than re-rendering the page (which would also drop keyboard focus).
		 *
		 * @param {Array} openJobs Raw job records (AIPS_Job_Record::to_array()).
		 */
		onHeartbeat: function (openJobs) {
			var self = this;
			var ids  = [];

			$.each(openJobs, function (i, raw) {
				if (!raw || !raw.job_id) {
					return;
				}
				ids.push(String(raw.job_id));
				self.patchRow(raw);
			});

			var key = ids.sort().join('|');
			// First tick is also a change: lastOpenKey starts null, so a job that
			// finished before Heartbeat arrived would otherwise stay stale until
			// the open set changed again.
			var changed = this.lastOpenKey !== key;
			this.lastOpenKey = key;

			if (changed) {
				if (this.$panel.hasClass('is-loading')) {
					this.refreshPending = true;
				} else {
					this.fetch();
				}
			}
		},

		/**
		 * Update the status and progress cells of a visible row in place.
		 *
		 * Only open statuses arrive here (pending / running), and both allow the
		 * same actions, so the action buttons do not change.
		 *
		 * @param {Object} raw Raw job record.
		 */
		patchRow: function (raw) {
			var row = this.rows[raw.job_id];
			if (!row) {
				return;
			}

			var total   = Number(raw.total || 0);
			var handled = Number(raw.processed || 0) + Number(raw.failed || 0);
			var percent = total > 0 ? Math.min(100, Math.round(handled / total * 100)) : 0;
			var labels  = L10n.statusLabels || {};
			var status  = raw.status ? String(raw.status) : row.status;

			$.extend(row, {
				status: status,
				status_label: labels[status] || status,
				processed: Number(raw.processed || 0),
				total: total,
				failed: Number(raw.failed || 0),
				percent: percent,
				attempts: Number(raw.attempts || 0)
			});

			var $tr = this.$body.find('tr').filter(function () {
				return $(this).attr('data-aips-job-id') === raw.job_id;
			});
			if (!$tr.length) {
				return;
			}

			var view = this.rowView(row);
			$tr.attr('data-aips-job-status', row.status).toggleClass('aips-bg-active', row.status === 'running');
			$tr.find('[data-aips-job-field="status_label"]').text(row.status_label);
			$tr.find('[data-aips-job-field="progress_text"]').text(view.progress_text);
			$tr.find('[data-aips-job-field="failed_text"]').text(view.failed_text).prop('hidden', !row.failed);
			$tr.find('[data-aips-job-field="attempts_text"]').text(view.attempts_text);
			$tr.find('[data-aips-job-bar]').css('width', percent + '%');
		},

		// ---------------------------------------------------------------------
		// Row actions
		// ---------------------------------------------------------------------

		/**
		 * @param {Event} e Click on a [data-aips-job-action] button.
		 */
		onRowAction: function (e) {
			e.preventDefault();

			var $btn   = $(e.currentTarget);
			var action = $btn.attr('data-aips-job-action');
			var jobId  = $btn.closest('[data-aips-job-id]').attr('data-aips-job-id');

			if (!jobId) {
				return;
			}

			if (action === 'details') {
				this.showDetails(jobId, $btn);
			} else if (action === 'retry') {
				this.runAction('aips_jobs_retry', jobId, $btn);
			} else if (action === 'cancel') {
				this.confirmCancel(jobId, $btn);
			}
		},

		/**
		 * @param {string} jobId Job ID.
		 * @param {jQuery} $btn  Button.
		 */
		confirmCancel: function (jobId, $btn) {
			var self = this;

			if (!AIPS.Utilities || !AIPS.Utilities.confirm) {
				return;
			}

			AIPS.Utilities.confirm(
				L10n.confirmCancel || 'Stop this job? Work already done is kept, but the job will not continue.',
				L10n.cancelHeading || 'Stop job',
				[
					{ label: L10n.keepJob || 'Keep running', className: 'aips-btn aips-btn-secondary' },
					{
						label: L10n.cancelJob || 'Stop job',
						className: 'aips-btn aips-btn-danger-solid',
						action: function () {
							self.runAction('aips_jobs_cancel', jobId, $btn);
						}
					}
				]
			);
		},

		/**
		 * Send Cancel / Retry, then reload the list and nudge the Heartbeat so the
		 * Processes table follows.
		 *
		 * @param {string} action AJAX action.
		 * @param {string} jobId  Job ID.
		 * @param {jQuery} $btn   Button.
		 */
		runAction: function (action, jobId, $btn) {
			var self = this;

			var request = this.post(action, { job_id: jobId }).done(function (response) {
				if (response && response.success) {
					self.toast(response.data.message || '', 'success');
					if (window.wp && window.wp.heartbeat) {
						window.wp.heartbeat.connectNow();
					}
				} else {
					self.toast((response && response.data && response.data.message) || L10n.requestFailed, 'error');
				}
				self.fetch();
			}).fail(function (xhr) {
				self.toast(self.errorMessage(xhr, L10n.requestFailed), 'error');
			});

			this.lock($btn, request);
		},

		/**
		 * @param {string} jobId Job ID.
		 * @param {jQuery} $btn  Button.
		 */
		showDetails: function (jobId, $btn) {
			var self = this;

			var request = this.post('aips_jobs_get', { job_id: jobId }).done(function (response) {
				if (!response || !response.success) {
					self.toast((response && response.data && response.data.message) || L10n.requestFailed, 'error');
					if (response && response.data && response.data.code === 'aips_job_not_found') {
						self.fetch();
					}
					return;
				}

				var job  = response.data.job;
				var view = self.rowView(job);
				var dash = '—';

				$.each(['created_at_display', 'started_at_display', 'last_tick_display', 'next_run_at_display', 'finished_at_display'], function (i, field) {
					view[field] = job[field] || dash;
				});

				view.process_text = job.process_label || dash;
				view.payload_json = job.payload_json || dash;
				view.result_json  = job.result_json || dash;
				view.payload_truncated_hidden = job.payload_truncated ? '' : 'hidden';
				view.result_truncated_hidden  = job.result_truncated ? '' : 'hidden';

				self.$modal.find('[data-aips-job-detail-body]').html(AIPS.Templates.render('aips-tmpl-job-detail', view));
				self.$modal.show();
				self.watchModalClose($btn);
				self.$modal.find('.aips-modal-close').first().trigger('focus');
			}).fail(function (xhr) {
				self.toast(self.errorMessage(xhr, L10n.requestFailed), 'error');
			});

			this.lock($btn, request);
		},

		/**
		 * Return focus to the button that opened the detail modal once the shared
		 * modal handlers (close button, overlay click, Escape) hide it.
		 *
		 * @param {jQuery} $trigger Button that opened the modal.
		 */
		watchModalClose: function ($trigger) {
			var self = this;
			var ns   = '.aipsJobDetail';

			$(document).off(ns).on('click' + ns + ' keydown' + ns, function () {
				// The shared handlers run in the same event; check once they are done.
				setTimeout(function () {
					if (self.$modal.is(':visible')) {
						return;
					}
					$(document).off(ns);

					var jobId = $trigger.closest('[data-aips-job-id]').attr('data-aips-job-id');
					var $target = $trigger.closest('body').length ? $trigger : self.$body.find('tr').filter(function () {
						return $(this).attr('data-aips-job-id') === jobId;
					}).find('[data-aips-job-action="details"]');

					$target.first().trigger('focus');
				}, 0);
			});
		},

		/**
		 * @param {string} text Text to copy.
		 */
		copy: function (text) {
			var self   = this;
			var report = function (ok) {
				self.toast(
					ok ? (L10n.copied || 'Job ID copied.') : (L10n.copyFailed || 'Could not copy. Select the ID and copy it manually.'),
					ok ? 'success' : 'error'
				);
			};

			if (navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext) {
				navigator.clipboard.writeText(text).then(function () {
					report(true);
				}, function () {
					report(self.copyWithSelection(text));
				});
				return;
			}

			// Plain-HTTP admin sites have no Clipboard API: copy through a temporary selection.
			report(this.copyWithSelection(text));
		},

		/**
		 * Legacy copy through a temporary, off-screen textarea.
		 *
		 * @param {string} text Text to copy.
		 * @return {boolean} Whether the browser reported success.
		 */
		copyWithSelection: function (text) {
			var $area = $('<textarea readonly aria-hidden="true"></textarea>')
				.val(text)
				.css({ position: 'fixed', top: '-1000px', left: '-1000px', opacity: 0 });
			var ok = false;

			$('body').append($area);
			$area.trigger('select');

			try {
				ok = document.execCommand('copy');
			} catch (err) {
				ok = false;
			}

			$area.remove();
			return !!ok;
		},

		// ---------------------------------------------------------------------
		// Helpers
		// ---------------------------------------------------------------------

		/**
		 * Replace %s / %1$s placeholders, in order.
		 *
		 * @param {string} pattern Translated pattern.
		 * @return {string}
		 */
		format: function (pattern) {
			var args  = Array.prototype.slice.call(arguments, 1);
			var index = 0;

			return String(pattern).replace(/%(?:(\d+)\$)?s/g, function (match, position) {
				var value = position ? args[parseInt(position, 10) - 1] : args[index++];
				return value === undefined ? '' : String(value);
			});
		},

		/**
		 * Message for a failed request. Error responses with an HTTP error status
		 * (expired nonce 403, invalid request 400) still carry a JSON message.
		 *
		 * @param {jqXHR}  xhr      Failed request.
		 * @param {string} fallback Message when the body has none.
		 * @return {string}
		 */
		errorMessage: function (xhr, fallback) {
			var data = xhr && xhr.responseJSON && xhr.responseJSON.data;

			if (data && data.code === 'invalid_nonce') {
				return L10n.sessionExpired || 'Your session has expired. Reload the page and try again.';
			}

			return (data && data.message) || fallback || '';
		},

		/**
		 * @param {jQuery} $btn    Button.
		 * @param {jqXHR}  request Request.
		 */
		lock: function ($btn, request) {
			if (!$btn || !$btn.length) {
				return;
			}
			$btn.prop('disabled', true);
			request.always(function () {
				$btn.prop('disabled', false);
			});
		},

		/**
		 * @param {string} message Text.
		 * @param {string} type    success, error or info.
		 */
		toast: function (message, type) {
			if (message && AIPS.Utilities && AIPS.Utilities.showToast) {
				AIPS.Utilities.showToast(message, type);
			}
		}
	};

	$(document).ready(function () {
		AIPS.BackgroundJobs.init();
	});
})(jQuery);

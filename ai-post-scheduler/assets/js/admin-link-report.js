/**
 * Link Report (Content hub)
 *
 * Loads the per-post link counts over AJAX, handles search / filters /
 * sorting / paging, the per-post drill-down modal, and the link index
 * rebuild with progress polling. Broken-link fixing lives in
 * admin-broken-links.js.
 *
 * @package AI_Post_Scheduler
 * @since 3.7.4
 */
(function($) {
	'use strict';

	window.AIPS = window.AIPS || {};
	var AIPS = window.AIPS;

	AIPS.LinkReport = {
		/**
		 * @type {Object} Current report filters, paging, sorting, and load state.
		 * @property {number} paged Current result page.
		 * @property {number} totalPages Number of available result pages.
		 * @property {string} orderby Active result sort field.
		 * @property {string} order Active result sort direction.
		 * @property {string} search Current search phrase.
		 * @property {string} postType Current post-type filter.
		 * @property {boolean} orphansOnly Whether only orphaned posts are shown.
		 * @property {boolean} loaded Whether the report has requested data.
		 */
		state: {
			paged: 1,
			totalPages: 1,
			orderby: 'inbound',
			order: 'asc',
			search: '',
			postType: '',
			orphansOnly: false,
			loaded: false
		},
		/**
		 * @type {number|null} Debounce timer for report search.
		 */
		searchTimer: null,
		/**
		 * @type {number|null} Timer for link-index backfill polling.
		 */
		pollTimer: null,
		/**
		 * @type {number} Post ID whose affiliate suggestions are open.
		 */
		suggestTarget: 0,
		/**
		 * @type {number|null} Timer for automatic-link status polling.
		 */
		autolinkTimer: null,

		/**
		 * Initialize the Link Report when its root element and localized strings are present.
		 *
		 * @return {void}
		 */
		init: function() {
			this.$root = $('#aips-link-report');
			if (!this.$root.length || typeof aipsLinkReportL10n === 'undefined') {
				return;
			}

			this.bindEvents();
			this.updateSortIndicators();

			// Hidden server-routed tabs load on activation instead of page startup.
			if (this.$root.closest('.aips-tab-content').is(':visible')) {
				this.load();
			}

			this.pollAutolink();

			if (String(this.$root.data('backfill-running')) === '1') {
				this.startPolling();
			} else if (String(this.$root.data('backfill-paused')) === '1') {
				$('#aips-link-report-rebuild').prop('disabled', true);
			}
		},

		/**
		 * Register delegated handlers for report filters, actions, modals, and controls.
		 *
		 * @return {void}
		 */
		bindEvents: function() {
			// Delegation keeps handlers working as AJAX replaces report rows.
			$(document).on('input', '#aips-link-report-search', this.onSearch.bind(this));
			$(document).on('change', '#aips-link-report-post-type, #aips-link-report-view', this.onFilterChange.bind(this));
			$(document).on('click', '#aips-link-report-table .aips-sort-link', this.onSort.bind(this));
			$(document).on('click', '#aips-link-report-prev', this.onPrev.bind(this));
			$(document).on('click', '#aips-link-report-next', this.onNext.bind(this));
			$(document).on('click', '.aips-link-report-details', this.onDetails.bind(this));
			$(document).on('click', '#aips-link-report-rebuild', this.onRebuild.bind(this));
			$(document).on('click', '#aips-link-scan-start', this.startRebuild.bind(this));
			$(document).on('focus click', '#aips-link-scan-days', function() {
				$('input[name="aips_link_scan_mode"][value="recent"]').prop('checked', true);
			});
			$(document).on('click', '#aips-link-backfill-pause', this.onScanControl.bind(this, 'aips_link_report_pause_backfill'));
			$(document).on('click', '#aips-link-backfill-resume', this.onScanControl.bind(this, 'aips_link_report_resume_backfill'));
			$(document).on('click', '#aips-link-backfill-cancel', this.onCancel.bind(this));
			$(document).on('click', '#aips-autolink-start-btn', function() { $('#aips-autolink-modal').show(); });
			$(document).on('click', '#aips-autolink-confirm', this.startAutolink.bind(this));
			$(document).on('click', '#aips-autolink-pause', this.autolinkControl.bind(this, 'aips_autolink_pause'));
			$(document).on('click', '#aips-autolink-resume', this.autolinkControl.bind(this, 'aips_autolink_resume'));
			$(document).on('click', '#aips-autolink-cancel', this.onAutolinkCancel.bind(this));
			$(document).on('click', '.aips-autolink-undo', this.onUndoRun.bind(this));
			$(document).on('click', '.aips-link-report-suggest', this.onSuggest.bind(this));
			$(document).on('click', '#aips-link-suggestions-regenerate', this.onRegenerate.bind(this));
			$(document).on('click', '#aips-link-suggestions-close', this.onCloseSuggestions.bind(this));
			$(document).on('click', '.aips-link-suggestion-apply', this.onSuggestionAction.bind(this, 'aips_link_report_apply_suggestion'));
			$(document).on('click', '.aips-link-suggestion-revert', this.onSuggestionAction.bind(this, 'aips_link_report_revert_suggestion'));
			$(document).on('click', '.aips-link-suggestion-dismiss', this.onSuggestionAction.bind(this, 'aips_link_report_dismiss_suggestion'));
		},

		/**
		 * Debounce search input before reloading the report.
		 *
		 * @param {Event} e
		 *
		 * @return {void}
		 */
		onSearch: function(e) {
			var self = this;
			// Restart the debounce so rapid keystrokes produce one request.
			clearTimeout(this.searchTimer);
			this.searchTimer = setTimeout(function() {
				self.state.search = $(e.currentTarget).val();
				self.state.paged = 1;
				self.load();
			}, 300);
		},

		/**
		 * Apply the selected post-type and orphan filters.
		 *
		 * @return {void}
		 */
		onFilterChange: function() {
			this.state.postType = $('#aips-link-report-post-type').val() || '';
			this.state.orphansOnly = $('#aips-link-report-view').val() === 'orphans';
			this.state.paged = 1;
			this.load();
		},

		/**
		 * Update the sort field or direction and reload the first page.
		 *
		 * @param {Event} e
		 *
		 * @return {void}
		 */
		onSort: function(e) {
			var orderby = $(e.currentTarget).data('orderby');

			if (this.state.orderby === orderby) {
				this.state.order = this.state.order === 'asc' ? 'desc' : 'asc';
			} else {
				this.state.orderby = orderby;
				this.state.order = orderby === 'title' ? 'asc' : 'desc';
			}

			this.state.paged = 1;
			this.updateSortIndicators();
			this.load();
		},

		/**
		 * Load the preceding report page when one is available.
		 *
		 * @return {void}
		 */
		onPrev: function() {
			if (this.state.paged > 1) {
				this.state.paged--;
				this.load();
			}
		},

		/**
		 * Load the following report page when one is available.
		 *
		 * @return {void}
		 */
		onNext: function() {
			if (this.state.paged < this.state.totalPages) {
				this.state.paged++;
				this.load();
			}
		},

		/**
		 * Reflect the current sort field and direction in the table headers.
		 *
		 * @return {void}
		 */
		updateSortIndicators: function() {
			var state = this.state;
			$('#aips-link-report-table .aips-sort-link').each(function() {
				var $btn = $(this);
				if ($btn.data('orderby') === state.orderby) {
					$btn.attr('aria-sort', state.order === 'asc' ? 'ascending' : 'descending');
				} else {
					$btn.removeAttr('aria-sort');
				}
			});
		},

		/**
		 * Fetch the current report page and render its rows and summary.
		 *
		 * @return {void}
		 */
		load: function() {
			var self = this;
			var l10n = aipsLinkReportL10n;

			this.state.loaded = true;
			// Show one shared loading state while the current filter set is fetched.
			$('#aips-link-report-loading').removeClass('aips-hidden');

			$.post(ajaxurl, {
				action: 'aips_link_report_get',
				nonce: l10n.nonce,
				paged: this.state.paged,
				orderby: this.state.orderby,
				order: this.state.order,
				search: this.state.search,
				post_type: this.state.postType,
				orphans_only: this.state.orphansOnly ? 1 : 0
			}).done(function(response) {
				if (!response || !response.success) {
					AIPS.Utilities.showToast((response && response.data && response.data.message) || l10n.loadError, 'error');
					return;
				}
				self.renderRows(response.data);
				self.renderSummary(response.data.summary);
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.loadError, 'error');
			}).always(function() {
				$('#aips-link-report-loading').addClass('aips-hidden');
			});
		},

		/**
		 * Render report rows and synchronize paging controls with the response.
		 *
		 * @param {Object} data
		 *
		 * @return {void}
		 */
		renderRows: function(data) {
			var html = '';

			// Templates escape row values before inserting server-provided data.
			$.each(data.rows, function(i, row) {
				html += AIPS.Templates.render('aips-tmpl-link-report-row', {
					id: row.id,
					title: row.title,
					post_type: row.post_type,
					inbound: row.inbound,
					outbound: row.outbound,
					external: row.external,
					broken: row.broken,
					clicks: row.clicks,
					edit_url: row.edit_url,
					view_url: row.view_url,
					orphan_class: row.is_orphan ? '' : 'aips-hidden',
					suggestions_class: row.suggestions > 0 ? '' : 'aips-hidden',
					suggestions_label: aipsLinkReportL10n.suggestionsPending.replace('%d', row.suggestions),
					suggest_class: (row.is_orphan ? 'aips-btn-primary' : 'aips-btn-secondary') + (row.can_suggest ? '' : ' aips-hidden')
				});
			});

			$('#aips-link-report-tbody').html(html);
			$('#aips-link-report-table').toggleClass('aips-hidden', data.rows.length === 0);
			$('#aips-link-report-empty-wrap').toggleClass('aips-hidden', data.rows.length !== 0);

			this.state.totalPages = data.total_pages;
			this.state.paged = data.page;

			$('#aips-link-report-page-info').text(
				aipsLinkReportL10n.pageInfo
					.replace('%1$d', data.page)
					.replace('%2$d', data.total_pages)
					.replace('%3$d', data.total)
			);
			$('#aips-link-report-prev').prop('disabled', data.page <= 1);
			$('#aips-link-report-next').prop('disabled', data.page >= data.total_pages);
		},

		/**
		 * Render aggregate link counts returned with the report.
		 *
		 * @param {Object} summary
		 *
		 * @return {void}
		 */
		renderSummary: function(summary) {
			if (!summary) {
				return;
			}
			$('#aips-link-stat-internal').text(summary.internal);
			$('#aips-link-stat-external').text(summary.external);
			$('#aips-link-stat-broken').text(summary.broken);

			if (summary.built && typeof summary.orphans !== 'undefined') {
				$('#aips-link-stat-orphans').text(summary.orphans + ' / ' + summary.posts).addClass('aips-text-warning');
				$('#aips-link-stat-posts').closest('.aips-stat-total').remove();
			}
		},

		/**
		 * Load and show the link details modal for a post.
		 *
		 * @param {Event} e
		 *
		 * @return {void}
		 */
		onDetails: function(e) {
			var l10n = aipsLinkReportL10n;
			var postId = $(e.currentTarget).data('post-id');
			var $modal = $('#aips-link-report-modal');

			$('#aips-link-report-modal-title').text(l10n.loading);
			$('#aips-link-report-inbound, #aips-link-report-outbound').empty();
			$('#aips-link-report-inbound-count, #aips-link-report-outbound-count').text('');
			$modal.show();

			$.post(ajaxurl, {
				action: 'aips_link_report_get_post_links',
				nonce: l10n.nonce,
				post_id: postId
			}).done(function(response) {
				if (!response || !response.success) {
					$modal.hide();
					AIPS.Utilities.showToast((response && response.data && response.data.message) || l10n.loadError, 'error');
					return;
				}
				AIPS.LinkReport.renderDetails(response.data);
			}).fail(function() {
				$modal.hide();
				AIPS.Utilities.showToast(l10n.loadError, 'error');
			});
		},

		/**
		 * Render inbound and outbound links in the details modal.
		 *
		 * @param {Object} data
		 *
		 * @return {void}
		 */
		renderDetails: function(data) {
			var l10n = aipsLinkReportL10n;
			var inbound = '';
			var outbound = '';

			$('#aips-link-report-modal-title').text(data.title);

			$.each(data.inbound, function(i, link) {
				inbound += AIPS.Templates.render('aips-tmpl-link-report-inbound-row', link);
			});

			$.each(data.outbound, function(i, link) {
				// Keep broken and external link labels distinct from internal links.
				var typeLabel = l10n.internal;
				var typeClass = 'aips-badge-success';

				if (link.is_broken) {
					typeLabel = l10n.broken;
					typeClass = 'aips-badge-danger';
				} else if (link.type === 'external') {
					typeLabel = link.is_nofollow ? l10n.externalNofollow : l10n.external;
					typeClass = 'aips-badge-info';
				}

				outbound += AIPS.Templates.render('aips-tmpl-link-report-outbound-row', {
					anchor: link.anchor,
					url: link.url,
					destination: link.target_title || link.url,
					type_label: typeLabel,
					type_class: typeClass,
					clicks: link.type === 'internal' && !link.is_broken ? link.clicks : '—'
				});
			});

			$('#aips-link-report-inbound').html(inbound || AIPS.Templates.render('aips-tmpl-link-report-empty-row', { colspan: 3, message: l10n.noInbound }));
			$('#aips-link-report-outbound').html(outbound || AIPS.Templates.render('aips-tmpl-link-report-empty-row', { colspan: 4, message: l10n.noOutbound }));
			$('#aips-link-report-inbound-count').text(data.inbound.length);
			$('#aips-link-report-outbound-count').text(data.outbound.length);
		},

		/**
		 * Open the link-index rebuild options modal.
		 *
		 * @return {void}
		 */
		onRebuild: function() {
			$('#aips-link-scan-modal').show();
		},

		/**
		 * Start a link-index backfill using the selected options.
		 *
		 * @return {void}
		 */
		startRebuild: function() {
			var self = this;
			var l10n = aipsLinkReportL10n;
			var $btn = $('#aips-link-scan-start').prop('disabled', true);

			// The server owns scope validation; send only the selected mode and range.
			$.post(ajaxurl, {
				action: 'aips_link_report_start_backfill',
				nonce: l10n.nonce,
				mode: $('input[name="aips_link_scan_mode"]:checked').val() || 'missing',
				days: parseInt($('#aips-link-scan-days').val(), 10) || 30
			}).done(function(response) {
				if (!response || !response.success) {
					AIPS.Utilities.showToast((response && response.data && response.data.message) || l10n.rebuildError, 'error');
					return;
				}
				$('#aips-link-scan-modal').hide();
				AIPS.Utilities.showToast(response.data.message, 'success');
				self.renderBackfill(response.data.backfill);
				self.startPolling();
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.rebuildError, 'error');
			}).always(function() {
				$btn.prop('disabled', false);
			});
		},

		/**
		 * Pause or resume the active link-index backfill.
		 *
		 * @param {string} action
		 *
		 * @return {void}
		 */
		onScanControl: function(action) {
			var self = this;
			var l10n = aipsLinkReportL10n;

			$.post(ajaxurl, { action: action, nonce: l10n.nonce }).done(function(response) {
				if (!response || !response.success) {
					AIPS.Utilities.showToast((response && response.data && response.data.message) || l10n.rebuildError, 'error');
					return;
				}
				AIPS.Utilities.showToast(response.data.message, 'success');
				self.renderBackfill(response.data.backfill);
				if (response.data.backfill && self.isRunningStatus(response.data.backfill.status)) {
					self.startPolling();
				} else {
					self.pollingBackfill = false;
					clearInterval(self.pollTimer);
				}
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.rebuildError, 'error');
			});
		},

		/**
		 * Confirm and cancel the active link-index backfill.
		 *
		 * @return {void}
		 */
		onCancel: function() {
			var self = this;
			var l10n = aipsLinkReportL10n;

			AIPS.Utilities.confirm(l10n.confirmCancel, l10n.confirmCancelTitle, [
				{ label: l10n.keepScanning, className: 'aips-btn aips-btn-secondary' },
				{
					label: l10n.cancelScan,
					className: 'aips-btn aips-btn-danger-solid',
					action: function() {
						$.post(ajaxurl, { action: 'aips_link_report_cancel_backfill', nonce: l10n.nonce }).done(function(response) {
							if (!response || !response.success) {
								AIPS.Utilities.showToast((response && response.data && response.data.message) || l10n.rebuildError, 'error');
								return;
							}
							self.pollingBackfill = false;
							clearInterval(self.pollTimer);
							AIPS.Utilities.showToast(response.data.message, 'success');
							self.renderBackfill(response.data.backfill);
							self.renderSummary(response.data.summary);
							self.load();
						});
					}
				}
			]);
		},

		/**
		 * Begin polling for link-index backfill progress via WordPress Heartbeat.
		 *
		 * @return {void}
		 */
		startPolling: function() {
			var self = this;
			clearInterval(this.pollTimer);
			this.pollingBackfill = true;
			$('#aips-link-report-rebuild').prop('disabled', true);
			this.ensureHeartbeatBound();
		},

		/**
		 * Bind WordPress Heartbeat send/tick handlers once for link-report polling.
		 *
		 * @return {void}
		 */
		ensureHeartbeatBound: function() {
			var self = this;
			if (this.heartbeatBound) {
				return;
			}
			this.heartbeatBound = true;
			$(document).on('heartbeat-send.aipsLinkReport', function(e, data) {
				if (self.pollingBackfill) {
					data.aips_link_report = 1;
				}
			});
			$(document).on('heartbeat-tick.aipsLinkReport', function(e, data) {
				if (self.pollingBackfill && data && data.aips_link_report) {
					var backfill = data.aips_link_report.backfill || null;
					self.renderBackfill(backfill);
					if (!backfill || !self.isRunningStatus(backfill.status)) {
						self.pollingBackfill = false;
						clearInterval(self.pollTimer);
						if (backfill && backfill.status === 'completed') {
							AIPS.Utilities.showToast(aipsLinkReportL10n.rebuildDone, 'success');
						}
						self.load();
					}
				}
				if (self.pollingAutolink) {
					self.pollAutolink();
				}
			});
		},

		/**
		 * Fetch the latest link-index backfill status.
		 *
		 * @return {void}
		 */
		poll: function() {
			var self = this;
			var l10n = aipsLinkReportL10n;

			$.post(ajaxurl, {
				action: 'aips_link_report_backfill_status',
				nonce: l10n.nonce
			}).done(function(response) {
				if (!response || !response.success) {
					return;
				}
				var backfill = response.data.backfill;

				self.renderSummary(response.data.summary);
				self.renderBackfill(backfill);

				if (!backfill || !self.isRunningStatus(backfill.status)) {
					self.pollingBackfill = false;
					clearInterval(self.pollTimer);
					if (backfill && backfill.status === 'completed') {
						AIPS.Utilities.showToast(l10n.rebuildDone, 'success');
					}
					self.load();
				}
			});
		},

		/**
		 * Open affiliate suggestions for the selected post.
		 *
		 * @param {Event} e
		 *
		 * @return {void}
		 */
		onSuggest: function(e) {
			var $btn = $(e.currentTarget);
			this.suggestTarget = parseInt($btn.data('post-id'), 10);
			$('#aips-link-suggestions-title').text($btn.data('title'));
			$('#aips-link-suggestions-wrap').removeClass('aips-hidden');
			this.requestSuggestions('aips_link_report_suggest');

			var el = document.getElementById('aips-link-suggestions-wrap');
			if (el && el.scrollIntoView) {
				el.scrollIntoView({ behavior: 'smooth', block: 'start' });
			}
		},

		/**
		 * Regenerate affiliate suggestions for the current report scope.
		 *
		 * @return {void}
		 */
		onRegenerate: function() {
			if (this.suggestTarget) {
				this.requestSuggestions('aips_link_report_suggest');
			}
		},

		/**
		 * Close the affiliate suggestions panel.
		 *
		 * @return {void}
		 */
		onCloseSuggestions: function() {
			this.suggestTarget = 0;
			$('#aips-link-suggestions-wrap').addClass('aips-hidden');
			this.load();
		},

		/**
		 * Request affiliate suggestions for the current target.
		 *
		 * @param {string} action
		 *
		 * @return {void}
		 */
		requestSuggestions: function(action) {
			var self = this;
			var l10n = aipsLinkReportL10n;

			$('#aips-link-suggestions-loading').removeClass('aips-hidden');
			$('#aips-link-suggestions-tbody').empty();

			$.post(ajaxurl, {
				action: action,
				nonce: l10n.nonce,
				post_id: this.suggestTarget
			}).done(function(response) {
				if (!response || !response.success) {
					AIPS.Utilities.showToast((response && response.data && response.data.message) || l10n.suggestError, 'error');
					return;
				}
				self.renderSuggestions(response.data.suggestions);
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.suggestError, 'error');
			}).always(function() {
				$('#aips-link-suggestions-loading').addClass('aips-hidden');
			});
		},

		/**
		 * Apply, revert, or dismiss one affiliate suggestion.
		 *
		 * @param {string} action
		 *
		 * @param {Event} e
		 *
		 * @return {void}
		 */
		onSuggestionAction: function(action, e) {
			var self = this;
			var l10n = aipsLinkReportL10n;
			var $btn = $(e.currentTarget).prop('disabled', true);

			$.post(ajaxurl, {
				action: action,
				nonce: l10n.nonce,
				post_id: this.suggestTarget,
				suggestion_id: $btn.data('id')
			}).done(function(response) {
				if (!response || !response.success) {
					$btn.prop('disabled', false);
					AIPS.Utilities.showToast((response && response.data && response.data.message) || l10n.suggestError, 'error');
					return;
				}
				AIPS.Utilities.showToast(response.data.message, 'success');
				self.renderSuggestions(response.data.suggestions);
				self.renderSummary(response.data.summary);
			}).fail(function() {
				$btn.prop('disabled', false);
				AIPS.Utilities.showToast(l10n.suggestError, 'error');
			});
		},

		/**
		 * Render pending affiliate suggestions in the review panel.
		 *
		 * @param {Object[]} suggestions
		 *
		 * @return {void}
		 */
		renderSuggestions: function(suggestions) {
			var l10n = aipsLinkReportL10n;
			var html = '';

			$.each(suggestions || [], function(i, item) {
				var inserted = item.status === 'inserted';
				var confidenceClass = item.confidence >= 85 ? 'aips-badge-success' : (item.confidence >= 70 ? 'aips-badge-info' : 'aips-badge-secondary');

				html += AIPS.Templates.render('aips-tmpl-link-suggestion-row', {
					id: item.id,
					status: item.status,
					source_title: item.source_title,
					source_edit: item.source_edit,
					anchor_label: item.anchor || l10n.noAnchor,
					gsc_class: item.anchor_source === 'gsc' ? '' : 'aips-hidden',
					context: item.context,
					confidence: item.confidence,
					confidence_class: confidenceClass,
					pending_class: inserted ? 'aips-hidden' : '',
					inserted_class: inserted ? '' : 'aips-hidden',
					apply_disabled: item.anchor ? '' : 'disabled'
				});
			});

			$('#aips-link-suggestions-tbody').html(html || AIPS.Templates.render('aips-tmpl-link-report-empty-row', { colspan: 4, message: l10n.noSuggestions }));
		},

		/**
		 * Start an automatic link-insertion job with the selected settings.
		 *
		 * @return {void}
		 */
		startAutolink: function() {
			var self = this;
			var l10n = aipsLinkReportL10n;
			var $btn = $('#aips-autolink-confirm').prop('disabled', true);

			$.post(ajaxurl, {
				action: 'aips_autolink_start',
				nonce: l10n.nonce,
				scope: $('input[name="aips_autolink_scope"]:checked').val() || 'orphans',
				dry_run: $('#aips-autolink-dry-run').is(':checked') ? 1 : 0
			}).done(function(response) {
				if (!response || !response.success) {
					AIPS.Utilities.showToast((response && response.data && response.data.message) || l10n.autolinkError, 'error');
					return;
				}
				$('#aips-autolink-modal').hide();
				AIPS.Utilities.showToast(response.data.message, 'success');
				self.renderAutolink(response.data.autolink);
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.autolinkError, 'error');
			}).always(function() {
				$btn.prop('disabled', false);
			});
		},

		/**
		 * Send a pause, resume, or cancel action for automatic link insertion.
		 *
		 * @param {string} action
		 *
		 * @return {void}
		 */
		autolinkControl: function(action) {
			var self = this;
			var l10n = aipsLinkReportL10n;

			$.post(ajaxurl, { action: action, nonce: l10n.nonce }).done(function(response) {
				if (!response || !response.success) {
					AIPS.Utilities.showToast((response && response.data && response.data.message) || l10n.autolinkError, 'error');
					if (response && response.data && response.data.autolink) {
						self.renderAutolink(response.data.autolink);
					}
					return;
				}
				AIPS.Utilities.showToast(response.data.message, 'success');
				self.renderAutolink(response.data.autolink);
			});
		},

		/**
		 * Confirm cancellation of the current automatic link-insertion run.
		 *
		 * @return {void}
		 */
		onAutolinkCancel: function() {
			var self = this;
			var l10n = aipsLinkReportL10n;

			AIPS.Utilities.confirm(l10n.confirmRunCancel, l10n.confirmRunCancelTitle, [
				{ label: l10n.keepRunning, className: 'aips-btn aips-btn-secondary' },
				{ label: l10n.cancelRun, className: 'aips-btn aips-btn-danger-solid', action: function() { self.autolinkControl('aips_autolink_cancel'); } }
			]);
		},

		/**
		 * Confirm and reverse a completed automatic link-insertion run.
		 *
		 * @param {Event} e
		 *
		 * @return {void}
		 */
		onUndoRun: function(e) {
			var self = this;
			var l10n = aipsLinkReportL10n;
			var jobId = $(e.currentTarget).data('job-id');

			AIPS.Utilities.confirm(l10n.confirmUndoRun, l10n.confirmUndoRunTitle, [
				{ label: l10n.cancel, className: 'aips-btn aips-btn-secondary' },
				{
					label: l10n.undoRun,
					className: 'aips-btn aips-btn-danger-solid',
					action: function() {
						$.post(ajaxurl, { action: 'aips_autolink_undo_run', nonce: l10n.nonce, job_id: jobId }).done(function(response) {
							if (!response || !response.success) {
								AIPS.Utilities.showToast((response && response.data && response.data.message) || l10n.autolinkError, 'error');
								return;
							}
							AIPS.Utilities.showToast(response.data.message, 'success');
							self.renderAutolink(response.data.autolink);
							self.renderSummary(response.data.summary);
							self.load();
						});
					}
				}
			]);
		},

		/**
		 * Fetch the latest automatic link-insertion status and history.
		 *
		 * @return {void}
		 */
		pollAutolink: function() {
			var self = this;

			$.post(ajaxurl, { action: 'aips_autolink_status', nonce: aipsLinkReportL10n.nonce }).done(function(response) {
				if (response && response.success) {
					self.renderAutolink(response.data.autolink);
					self.renderSummary(response.data.summary);
				}
			});
		},

		/**
		 * Render the current automatic link-insertion state and run history.
		 *
		 * @param {*} autolink
		 *
		 * @return {void}
		 */
		renderAutolink: function(autolink) {
			var self = this;
			var l10n = aipsLinkReportL10n;
			var current = autolink ? autolink.current : null;
			var status = current ? current.status : '';
			var running = this.isRunningStatus(status);
			var paused = status === 'paused';
			var runs = (autolink && autolink.history) ? autolink.history.slice() : [];
			var html = '';

			$('#aips-autolink-banner').toggleClass('aips-hidden', !running && !paused);
			$('#aips-autolink-spinner').toggleClass('aips-hidden', !running);
			$('#aips-autolink-pause').toggleClass('aips-hidden', !running);
			$('#aips-autolink-resume').toggleClass('aips-hidden', !paused);
			$('#aips-autolink-start-btn').prop('disabled', running || paused);
			$('#aips-autolink-title').text(paused ? l10n.runPaused : (current && !current.apply ? l10n.runRunningDry : l10n.runRunning));

			if (running || paused) {
				$('#aips-autolink-progress').text(
					l10n.runProgress
						.replace('%1$d', current.processed)
						.replace('%2$d', current.total)
						.replace('%3$d', current.applied)
						.replace('%4$d', current.review)
				);
				runs.unshift(current);
			}

			if (autolink) {
				$('#aips-autolink-review-link').contents().filter(function() { return this.nodeType === 3; }).last()
					.replaceWith(' ' + l10n.reviewSuggestions.replace('%d', autolink.pending_review));
			}

			$.each(runs, function(i, run) {
				var labels = { running: l10n.statusRunning, processing: l10n.statusRunning, paused: l10n.statusPaused, completed: l10n.statusCompleted, cancelled: l10n.statusCancelled, failed: l10n.statusFailed };
				var classes = { running: 'aips-badge-info', processing: 'aips-badge-info', paused: 'aips-badge-warning', completed: 'aips-badge-success', cancelled: 'aips-badge-secondary', failed: 'aips-badge-danger' };
				var active = self.isRunningStatus(run.status) || run.status === 'paused';
				var statusLabel = run.reverted ? l10n.statusUndone : (labels[run.status] || run.status);

				html += AIPS.Templates.render('aips-tmpl-autolink-run-row', {
					job_id: run.job_id,
					started: new Date(run.started_at * 1000).toLocaleString(),
					scope_label: (run.scope === 'publish' ? l10n.scopePublish.replace('%s', run.post_title || '') : (run.scope === 'silo' ? l10n.scopeSilo.replace('%s', run.post_title || '') : (run.scope === 'low' ? l10n.scopeLow : l10n.scopeOrphans))) + (run.apply ? '' : ' · ' + l10n.dryRun),
					processed: run.processed,
					total: run.total,
					applied: run.applied,
					review: run.review,
					status_label: statusLabel,
					status_class: run.reverted ? 'aips-badge-secondary' : (classes[run.status] || 'aips-badge-secondary'),
					undo_class: (run.applied > 0 && !run.reverted && !active) ? '' : 'aips-hidden'
				});
			});

			$('#aips-autolink-history-tbody').html(html || AIPS.Templates.render('aips-tmpl-link-report-empty-row', { colspan: 6, message: l10n.noRuns }));

			clearTimeout(this.autolinkTimer);
			this.pollingAutolink = !!running;
			if (running) {
				this.ensureHeartbeatBound();
			}
		},

		/**
		 * Whether a job status means "working now". Jobs say 'running' since
		 * the aips_jobs move; 'processing' is the legacy name.
		 *
		 * @param {string} status
		 * @return {boolean}
		 */
		isRunningStatus: function(status) {
			return status === 'running' || status === 'processing';
		},

		/**
		 * Render link-index backfill status, controls, and progress.
		 *
		 * @param {Object|null} backfill
		 *
		 * @return {void}
		 */
		renderBackfill: function(backfill) {
			var l10n = aipsLinkReportL10n;
			var status = backfill ? backfill.status : '';
			var running = this.isRunningStatus(status) || status === 'pending';
			var paused = status === 'paused';

			$('#aips-link-backfill-banner').toggleClass('aips-hidden', !running && !paused);
			$('#aips-link-backfill-spinner').toggleClass('aips-hidden', !running);
			$('#aips-link-backfill-pause').toggleClass('aips-hidden', !running);
			$('#aips-link-backfill-resume').toggleClass('aips-hidden', !paused);
			$('#aips-link-backfill-title').text(paused ? l10n.scanPaused : l10n.scanRunning);
			$('#aips-link-report-rebuild').prop('disabled', running || paused);

			if (running || paused) {
				$('#aips-link-backfill-progress').text(
					l10n.progress
						.replace('%1$d', backfill.processed)
						.replace('%2$d', backfill.total)
				);
			}
		}
	};

	$(document).ready(function() {
		AIPS.LinkReport.init();
	});
})(jQuery);

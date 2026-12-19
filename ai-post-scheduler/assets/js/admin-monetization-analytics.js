/**
 * Monetization > Analytics view and reusable statistics modal.
 *
 * AIPS.MonetizationAnalytics owns both:
 * - The Analytics view: KPI cards, daily trend chart, sortable ad-set and
 *   offer tables and CSV export. Loads on the first `aips:monetization:view`
 *   event for the "analytics" view.
 * - The statistics modal for one ad set or offer:
 *   openAdSetStats(id, name) / openOfferStats(id, name), also opened by any
 *   `.aips-ad-set-stats-btn[data-ad-set-id][data-ad-set-name]` and
 *   `.aips-afl-offer-stats-btn[data-offer-id][data-offer-name]` on the page.
 *
 * Every request sends the same range (days, or start_date + end_date), so
 * cards, tables, modals and exports agree. Dates are UTC. A null metric is
 * "unavailable" and shown as an em dash, never as 0.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */
(function($) {
	'use strict';

	window.AIPS = window.AIPS || {};
	var AIPS = window.AIPS;

	AIPS.MonetizationAnalytics = {

		/** Localized strings, AJAX URL and nonce from wp_localize_script. */
		l10n: {},

		/** Shown for an unavailable (null) metric. */
		DASH: '\u2014',

		/** Whether the Analytics view has loaded at least once. */
		loaded: false,

		/** Increments per view request so stale responses are ignored. */
		requestSeq: 0,

		/** Last analytics payload rendered in the view. */
		data: null,

		/** Chart.js instances keyed by canvas ID. */
		charts: {},

		/** Active range shared by the view, the modal and the export. */
		range: { days: 30, start_date: '', end_date: '' },

		/** Sort state per table. */
		sort: {
			ad_sets: { key: 'impressions', dir: 'desc' },
			offers: { key: 'clicks', dir: 'desc' }
		},

		/** Increments per modal request so stale responses are ignored. */
		statsRequestSeq: 0,

		/** Entity shown in the modal: { kind, id, name }, or null when closed. */
		statsCurrent: null,

		/** Button that opened the modal, to return focus on close. */
		$statsTrigger: null,

		/**
		 * Bootstrap the module.
		 *
		 * @return {void}
		 */
		init: function() {
			this.l10n = window.aipsMonetizationAnalyticsL10n || {};
			this.bindEvents();
		},

		/**
		 * Register delegated listeners for the view and the statistics modal.
		 *
		 * @return {void}
		 */
		bindEvents: function() {
			$(document).on('aips:monetization:view', this.onViewChange.bind(this));
			$(document).on('change', '#aips-mon-range', this.onRangeChange.bind(this));
			$(document).on('click', '#aips-mon-apply-range', this.onApplyCustomRange.bind(this));
			$(document).on('click', '#aips-mon-refresh, #aips-mon-retry', this.onRefresh.bind(this));
			$(document).on('click', '#aips-mon-export', this.onExport.bind(this));
			$(document).on('click', '.aips-mon-sort', this.onSort.bind(this));

			$(document).on('click', '.aips-ad-set-stats-btn[data-ad-set-id]', this.onAdSetStatsClick.bind(this));
			$(document).on('click', '.aips-afl-offer-stats-btn[data-offer-id]', this.onOfferStatsClick.bind(this));
			$(document).on('click', '#aips-mon-stats-modal .aips-mon-stats-close, #aips-mon-stats-modal .aips-modal-overlay', this.onStatsClose.bind(this));
			$(document).on('click', '#aips-mon-stats-retry', this.onStatsRetry.bind(this));
			$(document).on('keydown', this.onStatsKeydown.bind(this));
		},

		// --------------------------------------------------------------------
		// Formatting and request helpers
		// --------------------------------------------------------------------

		/**
		 * Minimal sprintf for %s, %d and numbered %1$s placeholders.
		 *
		 * @param {string} format Format string; further arguments fill it.
		 * @return {string}
		 */
		sprintf: function(format) {
			var args = Array.prototype.slice.call(arguments, 1);
			var next = 0;
			return String(format || '').replace(/%(\d+\$)?[sd]/g, function(match, position) {
				var index = position ? parseInt(position, 10) - 1 : next++;
				return args[index] !== undefined ? String(args[index]) : '';
			});
		},

		/**
		 * Whether a metric value is a usable number.
		 *
		 * @param {*} value Metric.
		 * @return {boolean}
		 */
		isAvailable: function(value) {
			return value !== null && value !== undefined && value !== '' && !isNaN(Number(value));
		},

		/**
		 * Format a count.
		 *
		 * @param {?number} value Count.
		 * @return {string}
		 */
		formatInt: function(value) {
			return Number(value || 0).toLocaleString();
		},

		/**
		 * Format a nullable decimal metric; null becomes an em dash.
		 *
		 * @param {?number} value     Metric.
		 * @param {number}  minDigits Minimum fraction digits.
		 * @param {number}  maxDigits Maximum fraction digits.
		 * @param {string}  [suffix]  Appended unit.
		 * @return {string}
		 */
		formatMetric: function(value, minDigits, maxDigits, suffix) {
			if (!this.isAvailable(value)) {
				return this.DASH;
			}
			return Number(value).toLocaleString(undefined, {
				minimumFractionDigits: minDigits,
				maximumFractionDigits: maxDigits
			}) + (suffix || '');
		},

		/**
		 * Format a click-through rate.
		 *
		 * @param {?number} value CTR percentage.
		 * @return {string}
		 */
		formatCtr: function(value) {
			return this.formatMetric(value, 2, 2, '%');
		},

		/**
		 * Format a money amount.
		 *
		 * @param {?number} value Amount.
		 * @return {string}
		 */
		formatMoney: function(value) {
			return this.formatMetric(value, 2, 2);
		},

		/**
		 * Format earnings per click.
		 *
		 * @param {?number} value EPC.
		 * @return {string}
		 */
		formatEpc: function(value) {
			return this.formatMetric(value, 2, 4);
		},

		/**
		 * Tooltip explaining why a metric is unavailable.
		 *
		 * @param {?number} value  Metric.
		 * @param {string}  reason Specific reason, if any.
		 * @return {string} '' when the metric is available.
		 */
		unavailableTitle: function(value, reason) {
			return this.isAvailable(value) ? '' : (reason || this.l10n.unavailable || '');
		},

		/**
		 * Display name for an ad set or offer, falling back to its ID.
		 *
		 * @param {string} name Name from the API.
		 * @param {number} id   Entity ID.
		 * @return {string}
		 */
		displayName: function(name, id) {
			return name ? name : this.sprintf(this.l10n.unnamed || '#%d', id);
		},

		/**
		 * Human-readable label for a resolved range.
		 *
		 * @param {Object} range { start_date, end_date } from the API.
		 * @return {string}
		 */
		rangeText: function(range) {
			if (!range || !range.start_date) {
				return '';
			}
			return this.sprintf(this.l10n.rangeLabel || '%1$s to %2$s (UTC)', range.start_date, range.end_date);
		},

		/**
		 * POST an admin-ajax action and resolve with response.data.
		 *
		 * @param {string} action AJAX action.
		 * @param {Object} data   Extra fields.
		 * @return {jQuery.Promise} Rejects with the server's message, or ''.
		 */
		request: function(action, data) {
			var deferred = $.Deferred();
			$.ajax({
				url: this.l10n.ajaxUrl || window.ajaxurl,
				type: 'POST',
				dataType: 'json',
				data: $.extend({ action: action, nonce: this.l10n.nonce }, data)
			}).done(function(res) {
				if (res && res.success) {
					deferred.resolve(res.data || {});
				} else {
					deferred.reject(res && res.data && res.data.message ? res.data.message : '');
				}
			}).fail(function(xhr) {
				var message = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
				deferred.reject(message || '');
			});
			return deferred.promise();
		},

		/**
		 * Create (or replace) a line chart with impressions on the left axis and
		 * click-like counts on the right axis.
		 *
		 * @param {string}   canvasId Canvas element ID.
		 * @param {Object[]} daily    Daily rows from the API.
		 * @param {Object[]} series   [{ key, label, color, axis }].
		 * @return {void}
		 */
		drawChart: function(canvasId, daily, series) {
			var $canvas = $('#' + canvasId);
			if (!$canvas.length) {
				return;
			}
			if (this.charts[canvasId]) {
				this.charts[canvasId].destroy();
				delete this.charts[canvasId];
			}
			$canvas.siblings('.aips-mon-chart-unavailable').remove();

			if (typeof window.Chart === 'undefined') {
				$canvas.hide().after($('<p class="aips-text-muted aips-mon-chart-unavailable"></p>').text(this.l10n.chartUnavailable || ''));
				return;
			}
			$canvas.show();

			var hasRightAxis = series.some(function(s) { return s.axis === 'y1'; });
			var scales = {
				x: { grid: { display: false }, ticks: { font: { size: 11 } } },
				y: { beginAtZero: true, position: 'left', ticks: { precision: 0, font: { size: 11 } }, grid: { color: 'rgba(0,0,0,0.05)' } }
			};
			if (hasRightAxis) {
				scales.y1 = { beginAtZero: true, position: 'right', ticks: { precision: 0, font: { size: 11 } }, grid: { drawOnChartArea: false } };
			}

			this.charts[canvasId] = new window.Chart($canvas[0].getContext('2d'), {
				type: 'line',
				data: {
					labels: (daily || []).map(function(d) { return d.date; }),
					datasets: series.map(function(s) {
						return {
							label: s.label,
							data: (daily || []).map(function(d) { return Number(d[s.key] || 0); }),
							borderColor: s.color,
							backgroundColor: s.color,
							yAxisID: s.axis || 'y',
							tension: 0.25,
							pointRadius: 2,
							borderWidth: 2,
							fill: false
						};
					})
				},
				options: {
					responsive: true,
					maintainAspectRatio: false,
					interaction: { mode: 'index', intersect: false },
					plugins: {
						legend: { display: true, position: 'bottom', labels: { boxWidth: 12, font: { size: 11 } } },
						tooltip: { mode: 'index', intersect: false }
					},
					scales: scales
				}
			});
		},

		/**
		 * Compare two rows for sorting; unavailable (null) values always sort last.
		 *
		 * @param {Object} a   Row.
		 * @param {Object} b   Row.
		 * @param {string} key Column key.
		 * @param {string} dir 'asc' or 'desc'.
		 * @return {number}
		 */
		compareRows: function(a, b, key, dir) {
			var av = a[key];
			var bv = b[key];
			var aMissing = av === null || av === undefined;
			var bMissing = bv === null || bv === undefined;
			if (aMissing || bMissing) {
				return aMissing === bMissing ? 0 : (aMissing ? 1 : -1);
			}
			var result;
			if (typeof av === 'string' || typeof bv === 'string') {
				result = String(av).localeCompare(String(bv), undefined, { sensitivity: 'base', numeric: true });
			} else {
				result = av - bv;
			}
			return dir === 'asc' ? result : -result;
		},

		// --------------------------------------------------------------------
		// Analytics view
		// --------------------------------------------------------------------

		/**
		 * Load the view the first time the Analytics view is shown.
		 *
		 * @param {Event}  e    Custom view event.
		 * @param {string} view View now shown.
		 * @return {void}
		 */
		onViewChange: function(e, view) {
			if (view === 'analytics' && !this.loaded) {
				this.load();
			}
		},

		/**
		 * Reload the view from the Refresh or Retry button.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onRefresh: function(e) {
			e.preventDefault();
			this.load();
		},

		/**
		 * Range params shared by the view, the statistics modal and the export.
		 *
		 * @return {Object}
		 */
		getRangeParams: function() {
			if (this.range.start_date && this.range.end_date) {
				return { start_date: this.range.start_date, end_date: this.range.end_date };
			}
			return { days: this.range.days };
		},

		/**
		 * Apply a preset range, or show the custom date fields.
		 *
		 * @param {Event} e Change event.
		 * @return {void}
		 */
		onRangeChange: function(e) {
			var value = $(e.currentTarget).val();
			var isCustom = value === 'custom';
			$('#aips-mon-custom-range').toggleClass('aips-is-hidden', !isCustom);
			if (isCustom) {
				if (this.data && this.data.range) {
					$('#aips-mon-start-date').val($('#aips-mon-start-date').val() || this.data.range.start_date);
					$('#aips-mon-end-date').val($('#aips-mon-end-date').val() || this.data.range.end_date);
				}
				$('#aips-mon-start-date').trigger('focus');
				return;
			}
			this.range = { days: parseInt(value, 10) || 30, start_date: '', end_date: '' };
			this.load();
		},

		/**
		 * Apply the custom start and end dates.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onApplyCustomRange: function(e) {
			e.preventDefault();
			var start = $('#aips-mon-start-date').val();
			var end = $('#aips-mon-end-date').val();
			if (!start || !end || start > end) {
				AIPS.Utilities.showToast(this.l10n.invalidRange || '', 'error');
				return;
			}
			this.range = { days: 0, start_date: start, end_date: end };
			this.load();
		},

		/**
		 * Show one of the view's states: loading, error, empty or ready.
		 *
		 * @param {string} state   State name.
		 * @param {string} message Error message for the error state.
		 * @return {void}
		 */
		setState: function(state, message) {
			$('#aips-mon-loading').toggleClass('aips-is-hidden', state !== 'loading');
			$('#aips-mon-error').toggleClass('aips-is-hidden', state !== 'error');
			$('#aips-mon-empty').toggleClass('aips-is-hidden', state !== 'empty');
			$('#aips-mon-content').toggleClass('aips-is-hidden', state !== 'ready');
			$('#aips-mon-export').prop('disabled', state === 'loading');
			if (state === 'error') {
				$('#aips-mon-error-text').text(message || this.l10n.loadFailed || '');
			}
			$('#aips-mon-analytics-view').attr('aria-busy', state === 'loading' ? 'true' : 'false');
		},

		/**
		 * Fetch analytics for the active range and render them.
		 *
		 * @return {void}
		 */
		load: function() {
			var self = this;
			var seq = ++this.requestSeq;
			this.loaded = true;
			this.setState('loading');

			this.request('aips_attribution_analytics', this.getRangeParams())
				.done(function(data) {
					if (seq !== self.requestSeq) {
						return;
					}
					self.render(data.analytics || {});
				})
				.fail(function(message) {
					if (seq !== self.requestSeq) {
						return;
					}
					self.setState('error', message);
				});
		},

		/**
		 * Render the KPI cards, tables and trend chart.
		 *
		 * @param {Object} analytics Payload from aips_attribution_analytics.
		 * @return {void}
		 */
		render: function(analytics) {
			this.data = analytics;
			var totals = analytics.totals || {};
			$('#aips-mon-range-text').text(this.rangeText(analytics.range));

			var hasEvents = Number(totals.total_impressions || 0) > 0
				|| Number(totals.total_clicks || 0) > 0
				|| Number(totals.total_conversions || 0) > 0;
			if (!hasEvents) {
				this.setState('empty');
				return;
			}

			this.setState('ready');
			this.renderKpis(totals);
			this.renderTable('ad_sets');
			this.renderTable('offers');
			this.drawChart('aips-mon-trend-chart', analytics.daily, [
				{ key: 'impressions', label: this.l10n.chartImpressions, color: '#2271b1', axis: 'y' },
				{ key: 'ad_clicks', label: this.l10n.chartAdClicks, color: '#d63638', axis: 'y1' },
				{ key: 'offer_clicks', label: this.l10n.chartOfferClicks, color: '#00a32a', axis: 'y1' }
			]);
		},

		/**
		 * Fill the KPI cards.
		 *
		 * @param {Object} totals Totals from the analytics payload.
		 * @return {void}
		 */
		renderKpis: function(totals) {
			var l10n = this.l10n;
			var cards = {
				impressions: { value: this.formatInt(totals.total_impressions) },
				clicks: {
					value: this.formatInt(totals.total_clicks),
					help: this.sprintf(l10n.clicksBreakdown || '%1$s / %2$s', this.formatInt(totals.ad_clicks), this.formatInt(totals.offer_clicks))
				},
				ctr: { value: this.formatCtr(totals.ctr), title: this.unavailableTitle(totals.ctr, l10n.unavailableCtr) },
				conversions: { value: this.formatInt(totals.total_conversions) },
				revenue: { value: this.formatMoney(totals.total_revenue), title: this.unavailableTitle(totals.total_revenue, l10n.unavailableRevenue) },
				epc: { value: this.formatEpc(totals.epc), title: this.unavailableTitle(totals.epc, l10n.unavailableEpc) },
				rpm: { value: this.formatMoney(totals.rpm), title: this.unavailableTitle(totals.rpm, l10n.unavailableRpm) }
			};

			$.each(cards, function(key, card) {
				var $card = $('#aips-mon-kpis .aips-mon-kpi[data-kpi="' + key + '"]');
				var $value = $card.find('.aips-stat-value');
				$value.text(card.value);
				if (card.title) {
					$value.attr('title', card.title).attr('aria-label', (l10n.unavailable || '') + ': ' + card.title);
				} else {
					$value.removeAttr('title').removeAttr('aria-label');
				}
				if (card.help !== undefined) {
					$card.find('.aips-mon-kpi-help').text(card.help);
				}
			});
		},

		/**
		 * Render one sortable table.
		 *
		 * @param {string} table 'ad_sets' or 'offers'.
		 * @return {void}
		 */
		renderTable: function(table) {
			var self = this;
			var l10n = this.l10n;
			var isAdSets = table === 'ad_sets';
			var rows = ((this.data && this.data[table]) || []).slice();
			var sort = this.sort[table];
			var $tbody = $(isAdSets ? '#aips-mon-ad-sets-tbody' : '#aips-mon-offers-tbody');

			rows.forEach(function(row) {
				if (isAdSets) {
					row.name = self.displayName(row.name, row.ad_set_id);
				} else {
					row.label = self.displayName(row.label, row.offer_id);
				}
			});
			rows.sort(function(a, b) { return self.compareRows(a, b, sort.key, sort.dir); });

			if (!rows.length) {
				$tbody.html(AIPS.Templates.render('aips-tmpl-mon-table-empty', {
					colspan: isAdSets ? 8 : 6,
					message: isAdSets ? l10n.noAdSets : l10n.noOffers
				}));
			} else {
				$tbody.html(rows.map(function(row) {
					if (isAdSets) {
						return AIPS.Templates.render('aips-tmpl-mon-ad-set-row', {
							id: row.ad_set_id,
							name: row.name,
							impressions: self.formatInt(row.impressions),
							clicks: self.formatInt(row.clicks),
							ctr: self.formatCtr(row.ctr),
							ctrTitle: self.unavailableTitle(row.ctr, l10n.unavailableCtr),
							conversions: self.formatInt(row.conversions),
							revenue: self.formatMoney(row.revenue),
							revenueTitle: self.unavailableTitle(row.revenue, l10n.unavailableRevenue),
							rpm: self.formatMoney(row.rpm),
							rpmTitle: self.unavailableTitle(row.rpm, l10n.unavailableRpm)
						});
					}
					return AIPS.Templates.render('aips-tmpl-mon-offer-row', {
						id: row.offer_id,
						label: row.label,
						clicks: self.formatInt(row.clicks),
						conversions: self.formatInt(row.conversions),
						revenue: self.formatMoney(row.revenue),
						revenueTitle: self.unavailableTitle(row.revenue, l10n.unavailableRevenue),
						epc: self.formatEpc(row.epc),
						epcTitle: self.unavailableTitle(row.epc, l10n.unavailableEpc)
					});
				}).join(''));
			}

			var $table = $(isAdSets ? '#aips-mon-ad-sets-table' : '#aips-mon-offers-table');
			$table.find('th[data-key]').each(function() {
				var $th = $(this);
				if ($th.data('key') === sort.key) {
					$th.attr('aria-sort', sort.dir === 'asc' ? 'ascending' : 'descending');
				} else {
					$th.removeAttr('aria-sort');
				}
			});
		},

		/**
		 * Sort a table by the clicked column, toggling direction on repeat.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onSort: function(e) {
			var $btn = $(e.currentTarget);
			var table = $btn.data('table');
			var key = $btn.data('key');
			var current = this.sort[table];
			if (!current) {
				return;
			}
			if (current.key === key) {
				current.dir = current.dir === 'asc' ? 'desc' : 'asc';
			} else {
				current.key = key;
				current.dir = (key === 'name' || key === 'label') ? 'asc' : 'desc';
			}
			this.renderTable(table);
		},

		/**
		 * Download the CSV for the active range. The server streams it; the
		 * browser saves the response so a JSON error can be shown as a toast.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onExport: function(e) {
			e.preventDefault();
			var l10n = this.l10n;
			var $btn = $(e.currentTarget);
			if ($btn.prop('disabled')) {
				return;
			}
			if (!window.fetch || !window.URLSearchParams || !window.URL || !window.URL.createObjectURL) {
				AIPS.Utilities.showToast(l10n.exportFailed || '', 'error');
				return;
			}

			$btn.prop('disabled', true).attr('aria-busy', 'true');
			var body = new URLSearchParams($.extend({ action: 'aips_attribution_export_csv', nonce: l10n.nonce }, this.getRangeParams()));

			window.fetch(l10n.ajaxUrl || window.ajaxurl, { method: 'POST', body: body, credentials: 'same-origin' })
				.then(function(response) {
					var type = response.headers.get('Content-Type') || '';
					if (!response.ok || type.indexOf('text/csv') === -1) {
						return response.json().catch(function() { return {}; }).then(function(json) {
							throw new Error(json && json.data && json.data.message ? json.data.message : '');
						});
					}
					var disposition = response.headers.get('Content-Disposition') || '';
					var match = /filename="([^"]+)"/.exec(disposition);
					var filename = match ? match[1] : 'aips-monetization-analytics.csv';
					return response.blob().then(function(blob) {
						var url = window.URL.createObjectURL(blob);
						var link = document.createElement('a');
						link.href = url;
						link.download = filename;
						document.body.appendChild(link);
						link.click();
						link.parentNode.removeChild(link);
						window.setTimeout(function() { window.URL.revokeObjectURL(url); }, 1000);
						AIPS.Utilities.showToast(l10n.exportStarted || '', 'success');
					});
				})
				.catch(function(error) {
					AIPS.Utilities.showToast((error && error.message) || l10n.exportFailed || '', 'error');
				})
				.then(function() {
					$btn.prop('disabled', false).removeAttr('aria-busy');
				});
		},

		// --------------------------------------------------------------------
		// Statistics modal
		// --------------------------------------------------------------------

		/**
		 * Open the modal from an ad set's Stats button.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onAdSetStatsClick: function(e) {
			e.preventDefault();
			var $btn = $(e.currentTarget);
			this.$statsTrigger = $btn;
			this.openAdSetStats($btn.attr('data-ad-set-id'), $btn.attr('data-ad-set-name'));
		},

		/**
		 * Open the modal from an offer's Stats button.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onOfferStatsClick: function(e) {
			e.preventDefault();
			var $btn = $(e.currentTarget);
			this.$statsTrigger = $btn;
			this.openOfferStats($btn.attr('data-offer-id'), $btn.attr('data-offer-name'));
		},

		/**
		 * Close the modal from its close button or overlay.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onStatsClose: function(e) {
			e.preventDefault();
			this.closeStats();
		},

		/**
		 * Retry the modal's request after an error.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onStatsRetry: function(e) {
			e.preventDefault();
			if (this.statsCurrent) {
				this.loadStats();
			}
		},

		/**
		 * Close the modal on Escape.
		 *
		 * @param {Event} e Keydown event.
		 * @return {void}
		 */
		onStatsKeydown: function(e) {
			if (e.key === 'Escape' && this.isStatsOpen()) {
				this.closeStats();
			}
		},

		/**
		 * Open the statistics modal for an ad set.
		 *
		 * @param {number|string} id   Ad set ID.
		 * @param {string}        name Ad set name (display only).
		 * @return {void}
		 */
		openAdSetStats: function(id, name) {
			this.openStats('ad_set', id, name);
		},

		/**
		 * Open the statistics modal for an affiliate offer.
		 *
		 * @param {number|string} id   Offer ID.
		 * @param {string}        name Offer name (display only).
		 * @return {void}
		 */
		openOfferStats: function(id, name) {
			this.openStats('offer', id, name);
		},

		/**
		 * Show the modal for one entity and load its statistics.
		 *
		 * @param {string}        kind 'ad_set' or 'offer'.
		 * @param {number|string} id   Entity ID.
		 * @param {string}        name Display name.
		 * @return {void}
		 */
		openStats: function(kind, id, name) {
			id = parseInt(id, 10);
			if (!id || !$('#aips-mon-stats-modal').length) {
				return;
			}
			this.statsCurrent = { kind: kind, id: id, name: this.displayName(name, id) };
			$('#aips-mon-stats-title').text(this.sprintf(kind === 'offer' ? this.l10n.offerStatsTitle : this.l10n.adSetStatsTitle, this.statsCurrent.name));
			$('#aips-mon-stats-modal').removeClass('aips-is-hidden').show();
			$('#aips-mon-stats-modal .aips-modal-header .aips-mon-stats-close').trigger('focus');
			this.loadStats();
		},

		/**
		 * Whether the statistics modal is open.
		 *
		 * @return {boolean}
		 */
		isStatsOpen: function() {
			return this.statsCurrent !== null;
		},

		/**
		 * Close the modal, drop any pending response and restore focus.
		 *
		 * @return {void}
		 */
		closeStats: function() {
			this.statsRequestSeq++;
			this.statsCurrent = null;
			$('#aips-mon-stats-modal').addClass('aips-is-hidden').hide();
			if (this.$statsTrigger && this.$statsTrigger.length && document.contains(this.$statsTrigger[0])) {
				this.$statsTrigger.trigger('focus');
			}
			this.$statsTrigger = null;
		},

		/**
		 * Show one of the modal's states: loading, error or ready.
		 *
		 * @param {string} state   State name.
		 * @param {string} message Error message for the error state.
		 * @return {void}
		 */
		setStatsState: function(state, message) {
			$('#aips-mon-stats-loading').toggleClass('aips-is-hidden', state !== 'loading');
			$('#aips-mon-stats-error').toggleClass('aips-is-hidden', state !== 'error');
			$('#aips-mon-stats-content').toggleClass('aips-is-hidden', state !== 'ready');
			if (state === 'error') {
				$('#aips-mon-stats-error-text').text(message || this.l10n.statsLoadFailed || '');
			}
		},

		/**
		 * Fetch statistics for the entity in the modal, using the view's range.
		 *
		 * @return {void}
		 */
		loadStats: function() {
			var self = this;
			var current = this.statsCurrent;
			var seq = ++this.statsRequestSeq;
			var isOffer = current.kind === 'offer';
			var params = this.getRangeParams();

			params[isOffer ? 'offer_id' : 'ad_set_id'] = current.id;
			$('#aips-mon-stats-range').text('');
			this.setStatsState('loading');

			this.request(isOffer ? 'aips_attribution_offer_stats' : 'aips_attribution_ad_set_stats', params)
				.done(function(data) {
					if (seq !== self.statsRequestSeq) {
						return;
					}
					self.renderStats(current.kind, data.stats || {});
				})
				.fail(function(message) {
					if (seq !== self.statsRequestSeq) {
						return;
					}
					self.setStatsState('error', message);
				});
		},

		/**
		 * Render the modal's KPI cards and chart.
		 *
		 * @param {string} kind  'ad_set' or 'offer'.
		 * @param {Object} stats Payload from the stats endpoint.
		 * @return {void}
		 */
		renderStats: function(kind, stats) {
			var l10n = this.l10n;
			var isOffer = kind === 'offer';
			var cards;

			$('#aips-mon-stats-range').text(this.rangeText(stats.range));

			if (isOffer) {
				cards = [
					{ label: l10n.labelClicks, value: this.formatInt(stats.clicks) },
					{ label: l10n.labelConversions, value: this.formatInt(stats.conversions) },
					{ label: l10n.labelRevenue, value: this.formatMoney(stats.revenue), title: this.unavailableTitle(stats.revenue, l10n.unavailableRevenue) },
					{ label: l10n.labelEpc, value: this.formatEpc(stats.epc), title: this.unavailableTitle(stats.epc, l10n.unavailableEpc) }
				];
			} else {
				cards = [
					{ label: l10n.labelImpressions, value: this.formatInt(stats.impressions) },
					{ label: l10n.labelClicks, value: this.formatInt(stats.clicks) },
					{ label: l10n.labelCtr, value: this.formatCtr(stats.ctr), title: this.unavailableTitle(stats.ctr, l10n.unavailableCtr) }
				];
			}

			$('#aips-mon-stats-kpis').html(cards.map(function(card) {
				return AIPS.Templates.render('aips-tmpl-mon-stat', {
					label: card.label,
					value: card.value,
					title: card.title || '',
					srText: card.title ? (l10n.unavailable || '') : ''
				});
			}).join(''));

			var empty = isOffer
				? !Number(stats.clicks) && !Number(stats.conversions)
				: !Number(stats.impressions) && !Number(stats.clicks);
			$('#aips-mon-stats-empty').text(isOffer ? l10n.noOfferEvents : l10n.noAdSetEvents).toggleClass('aips-is-hidden', !empty);

			this.setStatsState('ready');
			this.drawChart('aips-mon-stats-chart', stats.daily, isOffer
				? [
					{ key: 'clicks', label: l10n.chartClicks, color: '#2271b1', axis: 'y' },
					{ key: 'conversions', label: l10n.chartConversions, color: '#00a32a', axis: 'y1' }
				]
				: [
					{ key: 'impressions', label: l10n.chartImpressions, color: '#2271b1', axis: 'y' },
					{ key: 'clicks', label: l10n.chartAdClicks, color: '#d63638', axis: 'y1' }
				]);
		}
	};

	$(document).ready(function() {
		AIPS.MonetizationAnalytics.init();
	});
})(jQuery);

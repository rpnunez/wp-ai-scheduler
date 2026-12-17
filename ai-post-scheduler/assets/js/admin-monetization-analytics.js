/**
 * Monetization > Analytics view and reusable statistics modals.
 *
 * - AIPS.MonetizationAnalytics: KPI cards, daily trend chart, sortable ad-set
 *   and offer tables and CSV export. Loads on the first
 *   `aips:monetization:view` event for the "analytics" view.
 * - AIPS.MonetizationStats: statistics modal for one ad set or offer.
 *   openAdSet(id, name) / openOffer(id, name), also bound to any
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
	var L10n = window.aipsMonetizationAnalyticsL10n || {};
	var DASH = '\u2014';

	/**
	 * Minimal sprintf for %s, %d and numbered %1$s placeholders.
	 *
	 * @param {string} format Format string.
	 * @return {string}
	 */
	function sprintf(format) {
		var args = Array.prototype.slice.call(arguments, 1);
		var next = 0;
		return String(format || '').replace(/%(\d+\$)?[sd]/g, function(match, position) {
			var index = position ? parseInt(position, 10) - 1 : next++;
			return args[index] !== undefined ? String(args[index]) : '';
		});
	}

	function isAvailable(value) {
		return value !== null && value !== undefined && value !== '' && !isNaN(Number(value));
	}

	function formatInt(value) {
		return Number(value || 0).toLocaleString();
	}

	/**
	 * Format a nullable decimal metric; null becomes an em dash.
	 *
	 * @param {?number} value       Metric.
	 * @param {number}  minDigits   Minimum fraction digits.
	 * @param {number}  maxDigits   Maximum fraction digits.
	 * @param {string}  [suffix]    Appended unit.
	 * @return {string}
	 */
	function formatMetric(value, minDigits, maxDigits, suffix) {
		if (!isAvailable(value)) {
			return DASH;
		}
		return Number(value).toLocaleString(undefined, {
			minimumFractionDigits: minDigits,
			maximumFractionDigits: maxDigits
		}) + (suffix || '');
	}

	function formatCtr(value) {
		return formatMetric(value, 2, 2, '%');
	}

	function formatMoney(value) {
		return formatMetric(value, 2, 2);
	}

	function formatEpc(value) {
		return formatMetric(value, 2, 4);
	}

	/** Tooltip explaining why a metric is unavailable, or '' when it is available. */
	function unavailableTitle(value, reason) {
		return isAvailable(value) ? '' : (reason || L10n.unavailable || '');
	}

	/**
	 * POST an admin-ajax action and resolve with response.data.
	 *
	 * @param {string} action AJAX action.
	 * @param {Object} data   Extra fields.
	 * @return {jQuery.Promise}
	 */
	function request(action, data) {
		var deferred = $.Deferred();
		$.ajax({
			url: L10n.ajaxUrl || window.ajaxurl,
			type: 'POST',
			dataType: 'json',
			data: $.extend({ action: action, nonce: L10n.nonce }, data)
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
	}

	function rangeText(range) {
		if (!range || !range.start_date) {
			return '';
		}
		return sprintf(L10n.rangeLabel || '%1$s to %2$s (UTC)', range.start_date, range.end_date);
	}

	/**
	 * Create (or replace) a line chart with impressions on the left axis and
	 * click-like counts on the right axis.
	 *
	 * @param {Object}   store    Map of canvas id to Chart instance.
	 * @param {string}   canvasId Canvas element id.
	 * @param {Object[]} daily    Daily rows from the API.
	 * @param {Object[]} series   [{ key, label, color, axis }].
	 * @return {void}
	 */
	function drawChart(store, canvasId, daily, series) {
		var $canvas = $('#' + canvasId);
		if (!$canvas.length) {
			return;
		}
		if (store[canvasId]) {
			store[canvasId].destroy();
			delete store[canvasId];
		}
		$canvas.siblings('.aips-mon-chart-unavailable').remove();

		if (typeof window.Chart === 'undefined') {
			$canvas.hide().after($('<p class="aips-text-muted aips-mon-chart-unavailable"></p>').text(L10n.chartUnavailable || ''));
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

		store[canvasId] = new window.Chart($canvas[0].getContext('2d'), {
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
	}

	/**
	 * Compare two rows for sorting; unavailable (null) values always sort last.
	 */
	function compareRows(a, b, key, dir) {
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
	}

	function displayName(name, id) {
		return name ? name : sprintf(L10n.unnamed || '#%d', id);
	}

	// ------------------------------------------------------------------------
	// Analytics view
	// ------------------------------------------------------------------------

	AIPS.MonetizationAnalytics = {

		loaded: false,
		requestSeq: 0,
		data: null,
		charts: {},
		range: { days: 30, start_date: '', end_date: '' },
		sort: {
			ad_sets: { key: 'impressions', dir: 'desc' },
			offers: { key: 'clicks', dir: 'desc' }
		},

		init: function() {
			this.bindEvents();
		},

		bindEvents: function() {
			$(document).on('aips:monetization:view', this.onViewChange.bind(this));
			$(document).on('change', '#aips-mon-range', this.onRangeChange.bind(this));
			$(document).on('click', '#aips-mon-apply-range', this.onApplyCustomRange.bind(this));
			$(document).on('click', '#aips-mon-refresh, #aips-mon-retry', this.load.bind(this));
			$(document).on('click', '#aips-mon-export', this.onExport.bind(this));
			$(document).on('click', '.aips-mon-sort', this.onSort.bind(this));
		},

		onViewChange: function(e, view) {
			if (view === 'analytics' && !this.loaded) {
				this.load();
			}
		},

		/**
		 * Range params shared by the view, the statistics modals and the export.
		 *
		 * @return {Object}
		 */
		getRangeParams: function() {
			if (this.range.start_date && this.range.end_date) {
				return { start_date: this.range.start_date, end_date: this.range.end_date };
			}
			return { days: this.range.days };
		},

		onRangeChange: function() {
			var value = $('#aips-mon-range').val();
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

		onApplyCustomRange: function() {
			var start = $('#aips-mon-start-date').val();
			var end = $('#aips-mon-end-date').val();
			if (!start || !end || start > end) {
				AIPS.Utilities.showToast(L10n.invalidRange || '', 'error');
				return;
			}
			this.range = { days: 0, start_date: start, end_date: end };
			this.load();
		},

		setState: function(state, message) {
			$('#aips-mon-loading').toggleClass('aips-is-hidden', state !== 'loading');
			$('#aips-mon-error').toggleClass('aips-is-hidden', state !== 'error');
			$('#aips-mon-empty').toggleClass('aips-is-hidden', state !== 'empty');
			$('#aips-mon-content').toggleClass('aips-is-hidden', state !== 'ready');
			$('#aips-mon-export').prop('disabled', state === 'loading');
			if (state === 'error') {
				$('#aips-mon-error-text').text(message || L10n.loadFailed || '');
			}
			$('#aips-mon-analytics-view').attr('aria-busy', state === 'loading' ? 'true' : 'false');
		},

		load: function() {
			var self = this;
			var seq = ++this.requestSeq;
			this.loaded = true;
			this.setState('loading');

			request('aips_attribution_analytics', this.getRangeParams())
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

		render: function(analytics) {
			this.data = analytics;
			var totals = analytics.totals || {};
			$('#aips-mon-range-text').text(rangeText(analytics.range));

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
			drawChart(this.charts, 'aips-mon-trend-chart', analytics.daily, [
				{ key: 'impressions', label: L10n.chartImpressions, color: '#2271b1', axis: 'y' },
				{ key: 'ad_clicks', label: L10n.chartAdClicks, color: '#d63638', axis: 'y1' },
				{ key: 'offer_clicks', label: L10n.chartOfferClicks, color: '#00a32a', axis: 'y1' }
			]);
		},

		renderKpis: function(totals) {
			var cards = {
				impressions: { value: formatInt(totals.total_impressions) },
				clicks: {
					value: formatInt(totals.total_clicks),
					help: sprintf(L10n.clicksBreakdown || '%1$s / %2$s', formatInt(totals.ad_clicks), formatInt(totals.offer_clicks))
				},
				ctr: { value: formatCtr(totals.ctr), title: unavailableTitle(totals.ctr, L10n.unavailableCtr) },
				conversions: { value: formatInt(totals.total_conversions) },
				revenue: { value: formatMoney(totals.total_revenue), title: unavailableTitle(totals.total_revenue, L10n.unavailableRevenue) },
				epc: { value: formatEpc(totals.epc), title: unavailableTitle(totals.epc, L10n.unavailableEpc) },
				rpm: { value: formatMoney(totals.rpm), title: unavailableTitle(totals.rpm, L10n.unavailableRpm) }
			};

			$.each(cards, function(key, card) {
				var $card = $('#aips-mon-kpis .aips-mon-kpi[data-kpi="' + key + '"]');
				var $value = $card.find('.aips-stat-value');
				$value.text(card.value);
				if (card.title) {
					$value.attr('title', card.title).attr('aria-label', (L10n.unavailable || '') + ': ' + card.title);
				} else {
					$value.removeAttr('title').removeAttr('aria-label');
				}
				if (card.help !== undefined) {
					$card.find('.aips-mon-kpi-help').text(card.help);
				}
			});
		},

		renderTable: function(table) {
			var isAdSets = table === 'ad_sets';
			var rows = ((this.data && this.data[table]) || []).slice();
			var sort = this.sort[table];
			var $tbody = $(isAdSets ? '#aips-mon-ad-sets-tbody' : '#aips-mon-offers-tbody');

			rows.forEach(function(row) {
				if (isAdSets) {
					row.name = displayName(row.name, row.ad_set_id);
				} else {
					row.label = displayName(row.label, row.offer_id);
				}
			});
			rows.sort(function(a, b) { return compareRows(a, b, sort.key, sort.dir); });

			if (!rows.length) {
				$tbody.html(AIPS.Templates.render('aips-tmpl-mon-table-empty', {
					colspan: isAdSets ? 8 : 6,
					message: isAdSets ? L10n.noAdSets : L10n.noOffers
				}));
			} else {
				$tbody.html(rows.map(function(row) {
					if (isAdSets) {
						return AIPS.Templates.render('aips-tmpl-mon-ad-set-row', {
							id: row.ad_set_id,
							name: row.name,
							impressions: formatInt(row.impressions),
							clicks: formatInt(row.clicks),
							ctr: formatCtr(row.ctr),
							ctrTitle: unavailableTitle(row.ctr, L10n.unavailableCtr),
							conversions: formatInt(row.conversions),
							revenue: formatMoney(row.revenue),
							revenueTitle: unavailableTitle(row.revenue, L10n.unavailableRevenue),
							rpm: formatMoney(row.rpm),
							rpmTitle: unavailableTitle(row.rpm, L10n.unavailableRpm)
						});
					}
					return AIPS.Templates.render('aips-tmpl-mon-offer-row', {
						id: row.offer_id,
						label: row.label,
						clicks: formatInt(row.clicks),
						conversions: formatInt(row.conversions),
						revenue: formatMoney(row.revenue),
						revenueTitle: unavailableTitle(row.revenue, L10n.unavailableRevenue),
						epc: formatEpc(row.epc),
						epcTitle: unavailableTitle(row.epc, L10n.unavailableEpc)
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
		 */
		onExport: function() {
			var $btn = $('#aips-mon-export');
			if ($btn.prop('disabled')) {
				return;
			}
			if (!window.fetch || !window.URLSearchParams || !window.URL || !window.URL.createObjectURL) {
				AIPS.Utilities.showToast(L10n.exportFailed || '', 'error');
				return;
			}

			$btn.prop('disabled', true).attr('aria-busy', 'true');
			var body = new URLSearchParams($.extend({ action: 'aips_attribution_export_csv', nonce: L10n.nonce }, this.getRangeParams()));

			window.fetch(L10n.ajaxUrl || window.ajaxurl, { method: 'POST', body: body, credentials: 'same-origin' })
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
						AIPS.Utilities.showToast(L10n.exportStarted || '', 'success');
					});
				})
				.catch(function(error) {
					AIPS.Utilities.showToast((error && error.message) || L10n.exportFailed || '', 'error');
				})
				.then(function() {
					$btn.prop('disabled', false).removeAttr('aria-busy');
				});
		}
	};

	// ------------------------------------------------------------------------
	// Statistics modal
	// ------------------------------------------------------------------------

	AIPS.MonetizationStats = {

		requestSeq: 0,
		charts: {},
		current: null,
		$trigger: null,

		init: function() {
			this.bindEvents();
		},

		bindEvents: function() {
			var self = this;
			$(document).on('click', '.aips-ad-set-stats-btn[data-ad-set-id]', function(e) {
				e.preventDefault();
				self.$trigger = $(this);
				self.openAdSet($(this).attr('data-ad-set-id'), $(this).attr('data-ad-set-name'));
			});
			$(document).on('click', '.aips-afl-offer-stats-btn[data-offer-id]', function(e) {
				e.preventDefault();
				self.$trigger = $(this);
				self.openOffer($(this).attr('data-offer-id'), $(this).attr('data-offer-name'));
			});
			$(document).on('click', '#aips-mon-stats-modal .aips-mon-stats-close, #aips-mon-stats-modal .aips-modal-overlay', function(e) {
				e.preventDefault();
				self.close();
			});
			$(document).on('click', '#aips-mon-stats-retry', function() {
				if (self.current) {
					self.load();
				}
			});
			$(document).on('keydown', function(e) {
				if (e.key === 'Escape' && self.isOpen()) {
					self.close();
				}
			});
		},

		/**
		 * Open the statistics modal for an ad set.
		 *
		 * @param {number|string} id   Ad set ID.
		 * @param {string}        name Ad set name (display only).
		 */
		openAdSet: function(id, name) {
			this.open('ad_set', id, name);
		},

		/**
		 * Open the statistics modal for an affiliate offer.
		 *
		 * @param {number|string} id   Offer ID.
		 * @param {string}        name Offer name (display only).
		 */
		openOffer: function(id, name) {
			this.open('offer', id, name);
		},

		open: function(kind, id, name) {
			id = parseInt(id, 10);
			if (!id || !$('#aips-mon-stats-modal').length) {
				return;
			}
			this.current = { kind: kind, id: id, name: displayName(name, id) };
			$('#aips-mon-stats-title').text(sprintf(kind === 'offer' ? L10n.offerStatsTitle : L10n.adSetStatsTitle, this.current.name));
			$('#aips-mon-stats-modal').removeClass('aips-is-hidden').show();
			$('#aips-mon-stats-modal .aips-modal-header .aips-mon-stats-close').trigger('focus');
			this.load();
		},

		isOpen: function() {
			return this.current !== null;
		},

		close: function() {
			this.requestSeq++;
			this.current = null;
			$('#aips-mon-stats-modal').addClass('aips-is-hidden').hide();
			if (this.$trigger && this.$trigger.length && document.contains(this.$trigger[0])) {
				this.$trigger.trigger('focus');
			}
			this.$trigger = null;
		},

		setState: function(state, message) {
			$('#aips-mon-stats-loading').toggleClass('aips-is-hidden', state !== 'loading');
			$('#aips-mon-stats-error').toggleClass('aips-is-hidden', state !== 'error');
			$('#aips-mon-stats-content').toggleClass('aips-is-hidden', state !== 'ready');
			if (state === 'error') {
				$('#aips-mon-stats-error-text').text(message || L10n.statsLoadFailed || '');
			}
		},

		load: function() {
			var self = this;
			var current = this.current;
			var seq = ++this.requestSeq;
			var isOffer = current.kind === 'offer';
			var params = AIPS.MonetizationAnalytics.getRangeParams();

			params[isOffer ? 'offer_id' : 'ad_set_id'] = current.id;
			$('#aips-mon-stats-range').text('');
			this.setState('loading');

			request(isOffer ? 'aips_attribution_offer_stats' : 'aips_attribution_ad_set_stats', params)
				.done(function(data) {
					if (seq !== self.requestSeq) {
						return;
					}
					self.render(current.kind, data.stats || {});
				})
				.fail(function(message) {
					if (seq !== self.requestSeq) {
						return;
					}
					self.setState('error', message);
				});
		},

		render: function(kind, stats) {
			var isOffer = kind === 'offer';
			var cards;

			$('#aips-mon-stats-range').text(rangeText(stats.range));

			if (isOffer) {
				cards = [
					{ label: L10n.labelClicks, value: formatInt(stats.clicks) },
					{ label: L10n.labelConversions, value: formatInt(stats.conversions) },
					{ label: L10n.labelRevenue, value: formatMoney(stats.revenue), title: unavailableTitle(stats.revenue, L10n.unavailableRevenue) },
					{ label: L10n.labelEpc, value: formatEpc(stats.epc), title: unavailableTitle(stats.epc, L10n.unavailableEpc) }
				];
			} else {
				cards = [
					{ label: L10n.labelImpressions, value: formatInt(stats.impressions) },
					{ label: L10n.labelClicks, value: formatInt(stats.clicks) },
					{ label: L10n.labelCtr, value: formatCtr(stats.ctr), title: unavailableTitle(stats.ctr, L10n.unavailableCtr) }
				];
			}

			$('#aips-mon-stats-kpis').html(cards.map(function(card) {
				return AIPS.Templates.render('aips-tmpl-mon-stat', {
					label: card.label,
					value: card.value,
					title: card.title || '',
					srText: card.title ? (L10n.unavailable || '') : ''
				});
			}).join(''));

			var empty = isOffer
				? !Number(stats.clicks) && !Number(stats.conversions)
				: !Number(stats.impressions) && !Number(stats.clicks);
			$('#aips-mon-stats-empty').text(isOffer ? L10n.noOfferEvents : L10n.noAdSetEvents).toggleClass('aips-is-hidden', !empty);

			this.setState('ready');
			drawChart(this.charts, 'aips-mon-stats-chart', stats.daily, isOffer
				? [
					{ key: 'clicks', label: L10n.chartClicks, color: '#2271b1', axis: 'y' },
					{ key: 'conversions', label: L10n.chartConversions, color: '#00a32a', axis: 'y1' }
				]
				: [
					{ key: 'impressions', label: L10n.chartImpressions, color: '#2271b1', axis: 'y' },
					{ key: 'clicks', label: L10n.chartAdClicks, color: '#d63638', axis: 'y1' }
				]);
		}
	};

	$(document).ready(function() {
		AIPS.MonetizationAnalytics.init();
		AIPS.MonetizationStats.init();
	});
})(jQuery);

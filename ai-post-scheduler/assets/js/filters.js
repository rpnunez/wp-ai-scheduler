/**
 * Shared filter component behaviour.
 *
 * Progressively enhances every `.aips-filter-bar` / `.aips-filters` container:
 *  - adds the `.aips-filters` component class,
 *  - marks the secondary controls (selects, dates, presets) with
 *    `.aips-filter-advanced`,
 *  - inserts a "Filters" toggle with an active-filter count badge. The toggle
 *    and the collapsed state only apply on small screens (see components.css),
 *    so desktop layouts are unchanged.
 *
 * Existing element IDs, classes and page scripts are left untouched.
 *
 * It also provides AIPS.BulkBar: on small screens, a bulk-actions toolbar sticks
 * to the bottom of the screen while at least one row is selected.
 */
(function ($) {
	'use strict';

	window.AIPS = window.AIPS || {};
	var AIPS = window.AIPS;

	AIPS.Filters = {
		counter: 0,

		init: function () {
			this.enhanceAll(document);
		},

		/**
		 * Enhance every filter container under `root`.
		 *
		 * @param {Element|Document} root
		 */
		enhanceAll: function (root) {
			var self = this;
			$(root).find('.aips-filter-bar, .aips-filters').each(function () {
				self.enhance(this);
			});
		},

		/**
		 * Enhance a single filter container.
		 *
		 * @param {Element} bar
		 */
		enhance: function (bar) {
			var $bar = $(bar);

			if ($bar.data('aipsFiltersReady')) {
				return;
			}
			$bar.data('aipsFiltersReady', true);
			$bar.addClass('aips-filters');

			var advanced = [];
			this.collectAdvanced(bar, bar, advanced);

			// Nothing to collapse (for example a title-only bar): leave it alone.
			if (!advanced.length) {
				return;
			}

			this.counter += 1;
			var l10n = window.aipsFiltersL10n || {};
			var barId = bar.id || ('aips-filters-' + this.counter);
			bar.id = barId;

			$(advanced).addClass('aips-filter-advanced');

			var $toggle = $('<button>', {
				type: 'button',
				'class': 'aips-btn aips-btn-secondary aips-filters__toggle',
				'aria-expanded': 'false',
				'aria-controls': barId
			}).append(
				$('<span>', { 'class': 'aips-filters__toggle-label' }).append(
					$('<span>', { 'class': 'dashicons dashicons-filter', 'aria-hidden': 'true' }),
					$('<span>', { 'class': 'aips-filters__toggle-text', text: l10n.filters || 'Filters' }),
					$('<span>', { 'class': 'aips-filters__count', hidden: 'hidden' })
				),
				$('<span>', { 'class': 'dashicons dashicons-arrow-down-alt2 aips-filters__chevron', 'aria-hidden': 'true' })
			);
			$bar.prepend($toggle);

			var self = this;
			$toggle.on('click', function () {
				var open = !$bar.hasClass('is-open');
				$bar.toggleClass('is-open', open);
				$toggle.attr('aria-expanded', open ? 'true' : 'false');
				self.remember(barId, open);
			});

			$bar.on('input change', 'select, input', function () {
				self.updateCount($bar, $toggle);
			});
			$bar.on('click', 'button, .aips-btn', function () {
				// Presets and Reset change control values programmatically (no change event).
				if ($(this).is($toggle)) {
					return;
				}
				window.setTimeout(function () {
					self.updateCount($bar, $toggle);
				}, 0);
			});

			if (this.recall(barId) || this.countActive($bar) > 0) {
				$bar.addClass('is-open');
				$toggle.attr('aria-expanded', 'true');
			}

			this.updateCount($bar, $toggle);
		},

		/**
		 * Walk the tree and collect the top-most elements that contain only
		 * secondary controls, so empty wrappers do not leave stray gaps.
		 *
		 * @param {Element} node
		 * @param {Element} bar
		 * @param {Array} out
		 */
		collectAdvanced: function (node, bar, out) {
			var children = node.children;
			for (var i = 0; i < children.length; i++) {
				var child = children[i];
				if (child.classList.contains('aips-filters__toggle')) {
					continue;
				}
				if (this.isAdvanced(child)) {
					out.push(child);
				} else {
					this.collectAdvanced(child, bar, out);
				}
			}
		},

		/**
		 * An element is "advanced" when it is a select, a date input, a date
		 * preset group, a label for one of those, or a wrapper whose element
		 * children are all advanced.
		 *
		 * @param {Element} el
		 * @return {boolean}
		 */
		isAdvanced: function (el) {
			var tag = el.tagName;

			if ('SELECT' === tag) {
				return true;
			}
			if ('INPUT' === tag) {
				return 'date' === el.type;
			}
			if ('LABEL' === tag) {
				var target = el.htmlFor ? document.getElementById(el.htmlFor) : el.querySelector('select, input');
				return !!target && ('SELECT' === target.tagName || 'date' === target.type);
			}
			if (el.classList.contains('aips-date-preset-group') || el.classList.contains('aips-filter-presets')) {
				return true;
			}
			if (!el.children.length) {
				return false;
			}
			for (var i = 0; i < el.children.length; i++) {
				if (!this.isAdvanced(el.children[i])) {
					return false;
				}
			}
			return true;
		},

		/**
		 * Number of advanced controls that currently narrow the results.
		 *
		 * @param {jQuery} $bar
		 * @return {number}
		 */
		countActive: function ($bar) {
			var count = 0;
			$bar.find('select, input[type="date"]').each(function () {
				if ('SELECT' === this.tagName) {
					// The first option is the "no filter" choice (All ..., Any ...).
					var neutral = this.options.length ? this.options[0].value : '';
					if (this.value !== neutral) {
						count += 1;
					}
				} else if (this.value) {
					count += 1;
				}
			});
			return count;
		},

		updateCount: function ($bar, $toggle) {
			var count = this.countActive($bar);
			var $count = $toggle.find('.aips-filters__count');
			if (count > 0) {
				$count.text(count).removeAttr('hidden');
			} else {
				$count.text('').attr('hidden', 'hidden');
			}
		},

		storageKey: function (barId) {
			return 'aips-filters:' + window.location.pathname + window.location.search.replace(/[&?](paged|_wpnonce)=[^&]*/g, '') + ':' + barId;
		},

		remember: function (barId, open) {
			try {
				window.sessionStorage.setItem(this.storageKey(barId), open ? '1' : '0');
			} catch (e) {
				// Storage can be unavailable (private mode); the toggle still works.
			}
		},

		recall: function (barId) {
			try {
				return '1' === window.sessionStorage.getItem(this.storageKey(barId));
			} catch (e) {
				return false;
			}
		}
	};

	AIPS.BulkBar = {
		selector: '.aips-panel-toolbar, .aips-pending-toolbar, .aips-bulk-bar',
		query: '(max-width: 782px)',
		timer: null,

		init: function () {
			// Pages with their own floating bulk bar (Pending Review) keep it.
			if ($('#aips-floating-bulk-bar').length) {
				return;
			}

			var self = this;
			var schedule = function () {
				window.clearTimeout(self.timer);
				self.timer = window.setTimeout(function () {
					self.refresh();
				}, 50);
			};

			$(document).on('change', 'input[type="checkbox"]', schedule);
			$(document).on('ajaxComplete', schedule);
			$(window).on('resize', schedule);
			this.refresh();
		},

		refresh: function () {
			var self = this;
			$(this.selector).each(function () {
				self.update($(this));
			});
		},

		isBulkToolbar: function ($toolbar) {
			return $toolbar.hasClass('aips-bulk-bar') ||
				$toolbar.find('select[id*="bulk"], select[name*="bulk"], button[id*="bulk"], .aips-bulk-actions').length > 0;
		},

		// Only real row checkboxes count: option checkboxes (for example "Active" in a
		// modal, or per-row enable toggles) must not summon the bulk bar.
		rowCheckbox: 'tbody .check-column input[type="checkbox"], input.aips-il-select, input.aips-sug-cb, input.topic-checkbox, input.aips-row-checkbox',

		selectedCount: function ($toolbar) {
			var $scope = $toolbar.closest('.aips-tab-pane, .aips-page-container, .wrap');
			if (!$scope.length) {
				$scope = $(document);
			}
			return $scope.find(this.rowCheckbox)
				.filter(':checked')
				.not('.aips-modal input')
				.length;
		},

		update: function ($toolbar) {
			if (!this.isBulkToolbar($toolbar)) {
				return;
			}

			var sticky = window.matchMedia(this.query).matches && this.selectedCount($toolbar) > 0;
			var isSticky = $toolbar.hasClass('is-sticky');

			if (sticky && !isSticky) {
				// Keep the page from jumping when the toolbar leaves the flow.
				$toolbar.before($('<div>', { 'class': 'aips-bulk-bar-spacer', 'aria-hidden': 'true' }).height($toolbar.outerHeight()));
				$toolbar.addClass('is-sticky');
			} else if (!sticky && isSticky) {
				$toolbar.removeClass('is-sticky').prev('.aips-bulk-bar-spacer').remove();
			}

			this.syncBodyPadding();
		},

		// Reserve room at the bottom of the page so the fixed bar never hides the last rows or pagination.
		syncBodyPadding: function () {
			var $sticky = $(this.selector).filter('.is-sticky').first();
			var root = document.documentElement;

			if ($sticky.length) {
				root.style.setProperty('--aips-bulk-bar-height', $sticky.outerHeight() + 'px');
				document.body.classList.add('aips-has-sticky-bulk-bar');
			} else {
				root.style.removeProperty('--aips-bulk-bar-height');
				document.body.classList.remove('aips-has-sticky-bulk-bar');
			}
		}
	};

	/**
	 * AIPS.TableScroll
	 *
	 * Wraps data tables in a horizontal scroller (.aips-table-scroll) so wide
	 * tables scroll sideways on phones instead of being clipped. Server-rendered
	 * tables that already have a scroller, tables inside one, and core list tables
	 * that use WordPress's own responsive "primary column" layout are left alone.
	 */
	AIPS.TableScroll = {
		tableSelector: 'table.aips-table, table.wp-list-table',
		rootSelector: '.aips-wrap, .aips-page-container, .wrap',

		init: function () {
			this.wrapAll(document);
			this.observe();
		},

		wrapAll: function (root) {
			var self = this;
			$(root).find(this.tableSelector).each(function () {
				self.wrap(this);
			});
		},

		wrap: function (table) {
			var $table = $(table);

			if (!$table.closest(this.rootSelector).length) {
				return;
			}
			if ($table.closest('.aips-table-scroll').length || $table.data('aipsNoScroll') !== undefined) {
				return;
			}
			if ($table.hasClass('wp-list-table') && $table.find('.column-primary').length) {
				return;
			}

			var $holder;
			var overflowX = $table.parent().css('overflow-x');
			if (overflowX === 'auto' || overflowX === 'scroll') {
				// Parent already scrolls (for example a legacy table wrapper): just tag it.
				$holder = $table.parent().addClass('aips-table-scroll aips-table-scroll--auto');
			} else {
				$table.wrap('<div class="aips-table-scroll aips-table-scroll--auto"></div>');
				$holder = $table.parent();
			}

			// Narrow tables (three columns or fewer) fit a phone; only wide ones need a minimum width.
			var $row = $table.find('thead tr, tr').first();
			if ($row.children('th, td').length <= 3) {
				$holder.addClass('aips-table-scroll--compact');
			}
		},

		observe: function () {
			if (!window.MutationObserver || !document.body) {
				return;
			}
			var self = this;
			var pending = [];
			var queued = false;

			new MutationObserver(function (records) {
				records.forEach(function (record) {
					Array.prototype.forEach.call(record.addedNodes, function (node) {
						// Only elements that can contain a table; text nodes and our own wrappers are skipped.
						if (node.nodeType === 1 && !(node.classList && node.classList.contains('aips-table-scroll'))) {
							pending.push(node);
						}
					});
				});

				if (queued || !pending.length) {
					return;
				}
				queued = true;
				window.requestAnimationFrame(function () {
					var nodes = pending;
					pending = [];
					queued = false;
					nodes.forEach(function (node) {
						if (!document.body.contains(node)) {
							return;
						}
						if ($(node).is(self.tableSelector)) {
							self.wrap(node);
						}
						self.wrapAll(node);
					});
				});
			}).observe(document.body, { childList: true, subtree: true });
		}
	};

	/**
	 * AIPS.HubNav
	 *
	 * On phones the hub section nav is a horizontal strip; scroll the current
	 * section into view so users do not have to hunt for where they are.
	 */
	AIPS.HubNav = {
		selector: '.aips-admin-hub-nav, .aips-rail-sidebar, .aips-afl-subnav-bar > .aips-btn-group',

		init: function () {
			var self = this;
			Array.prototype.forEach.call(document.querySelectorAll(this.selector), function (nav) {
				self.enhance(nav);
			});
		},

		enhance: function (nav) {
			// Safe to call again (for example after the nav is injected late): bind once per element.
			if (nav.getAttribute('data-aips-scroll-hint')) {
				return;
			}
			nav.setAttribute('data-aips-scroll-hint', '1');

			var update = function () {
				var max = nav.scrollWidth - nav.clientWidth;
				nav.classList.toggle('has-more-left', nav.scrollLeft > 4);
				nav.classList.toggle('has-more-right', max > 4 && nav.scrollLeft < max - 4);
			};
			var active = nav.querySelector('.is-active, .active, .aips-btn-primary');

			if (active && nav.scrollWidth > nav.clientWidth) {
				// Measure against the nav itself; offsetLeft is relative to the nearest positioned ancestor.
				var offset = active.getBoundingClientRect().left - nav.getBoundingClientRect().left + nav.scrollLeft;
				nav.scrollLeft = Math.max(0, offset - (nav.clientWidth - active.offsetWidth) / 2);
			}

			nav.addEventListener('scroll', update, { passive: true });
			window.addEventListener('resize', update);
			update();
		}
	};

	$(document).ready(function () {
		AIPS.Filters.init();
		AIPS.BulkBar.init();
		AIPS.TableScroll.init();
		AIPS.HubNav.init();
	});
})(jQuery);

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

			var $toggle = $(
				'<button type="button" class="aips-btn aips-btn-secondary aips-filters__toggle" aria-expanded="false">' +
					'<span class="aips-filters__toggle-label">' +
						'<span class="dashicons dashicons-filter" aria-hidden="true"></span>' +
						'<span class="aips-filters__toggle-text"></span>' +
						'<span class="aips-filters__count" hidden></span>' +
					'</span>' +
					'<span class="dashicons dashicons-arrow-down-alt2 aips-filters__chevron" aria-hidden="true"></span>' +
				'</button>'
			);
			$toggle.attr('aria-controls', barId);
			$toggle.find('.aips-filters__toggle-text').text(l10n.filters || 'Filters');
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

	$(document).ready(function () {
		AIPS.Filters.init();
	});
})(jQuery);

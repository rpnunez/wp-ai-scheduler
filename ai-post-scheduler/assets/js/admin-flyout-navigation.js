/**
 * Shared AI Post Scheduler admin flyout navigation.
 *
 * @package AI_Post_Scheduler
 */
(function($) {
	'use strict';

	window.AIPS = window.AIPS || {};
	var AIPS = window.AIPS;
	var config = window.aipsAdminFlyouts || {};
	var PANEL_ID = 'aips-admin-flyout-panel';

	AIPS.AdminFlyoutNavigation = {
		/**
		 * @type {jQuery} Rendered shared flyout panel.
		 */
		$panel: $(),
		/**
		 * @type {jQuery} WordPress submenu link that opened the panel.
		 */
		$trigger: $(),
		/**
		 * @type {jQuery} WordPress menu item held open for panel interaction.
		 */
		$heldMenu: $(),
		/**
		 * @type {number|null} Pending hover-intent open timer.
		 */
		openTimer: null,
		/**
		 * @type {number|null} Pending pointer or focus close timer.
		 */
		closeTimer: null,
		/**
		 * @type {Object|null} Hub currently rendered in the panel.
		 */
		currentHub: null,
		/**
		 * @type {boolean} Whether trigger focus is being restored after dismissal.
		 */
		ignoreTriggerFocus: false,

		/**
		 * Initialize responsive flyout navigation when its templates and hub data are available.
		 *
		 * @return {void}
		 */
		init: function() {
			if (!AIPS.Templates || !Array.isArray(config.hubs) || !config.hubs.length) {
				return;
			}
			this.bindViewportWatcher();
			this.syncMode();
		},

		/**
		 * Whether this viewport or input device should use the compact section navigation.
		 *
		 * @return {boolean}
		 */
		isDisabled: function() {
			var breakpoint = parseInt(config.breakpoint || 782, 10);
			return !!(window.matchMedia && (
				window.matchMedia('(max-width: ' + breakpoint + 'px)').matches ||
				window.matchMedia('(hover: none) and (pointer: coarse)').matches
			));
		},

		/**
		 * Whether the current admin document uses right-to-left direction.
		 *
		 * @return {boolean}
		 */
		isRtl: function() {
			return $('body').hasClass('rtl');
		},

		/**
		 * Whether the shared flyout panel is currently visible.
		 *
		 * @return {boolean}
		 */
		isOpen: function() {
			return !!(this.$panel.length && !this.$panel.prop('hidden'));
		},

		/**
		 * Build the accessible pending-review count label.
		 *
		 * @param {number} count
		 *
		 * @return {string}
		 */
		formatPendingReviewLabel: function(count) {
			var label = count === 1
				? (config.pendingReviewSingularLabel || 'pending review')
				: (config.pendingReviewLabel || 'pending reviews');
			return String(count) + ' ' + label;
		},

		/**
		 * Build the media query used to detect compact or touch navigation.
		 *
		 * @return {string}
		 */
		getDisableQuery: function() {
			var breakpoint = parseInt(config.breakpoint || 782, 10);
			return '(max-width: ' + breakpoint + 'px), (hover: none) and (pointer: coarse)';
		},

		/**
		 * Switch navigation modes when viewport or pointer capabilities change.
		 *
		 * @return {void}
		 */
		bindViewportWatcher: function() {
			var self = this;
			if (!window.matchMedia) {
				return;
			}
			var media = window.matchMedia(this.getDisableQuery());
			var onChange = function() {
				self.syncMode();
			};
			if (media.addEventListener) {
				media.addEventListener('change', onChange);
			} else if (media.addListener) {
				media.addListener(onChange);
			}
		},

		/**
		 * Remove old bindings and activate the navigation mode for the current device.
		 *
		 * @return {void}
		 */
		syncMode: function() {
			this.unbindFlyout();
			// The in-page section nav is shown on every device, so section links never
			// depend on hovering the admin menu.
			this.ensureFallbackNav();
			if (this.isDisabled()) {
				return;
			}
			this.bindFlyoutTriggers();
			this.bindEvents();
		},

		/**
		 * Add flyout accessibility attributes to top-level hub links.
		 *
		 * @return {void}
		 */
		bindFlyoutTriggers: function() {
			var self = this;
			$('#toplevel_page_ai-post-scheduler .wp-submenu a').each(function() {
				if (self.getHubForLink(this)) {
					$(this).attr({ 'aria-haspopup': 'menu', 'aria-expanded': 'false', 'aria-controls': PANEL_ID });
				}
			});
		},

		/**
		 * Register delegated flyout, keyboard, focus, and viewport event handlers.
		 *
		 * @return {void}
		 */
		bindEvents: function() {
			var self = this;
			var selector = '#toplevel_page_ai-post-scheduler .wp-submenu a';

			// Bind each delegated listener separately to match the admin JS convention.
			$(document).on('mouseenter.aipsFlyout', selector, function() {
				var hub = self.getHubForLink(this);
				if (hub) {
					self.scheduleOpen($(this), hub);
				}
			});

			$(document).on('mouseleave.aipsFlyout', selector, function() {
				self.scheduleClose();
			});

			$(document).on('focusin.aipsFlyout', selector, function() {
				var hub = self.getHubForLink(this);
				if (hub && !self.ignoreTriggerFocus) {
					self.open($(this), hub);
				}
			});

			$(document).on('keydown.aipsFlyout', selector, function(event) {
				// Only the arrow pointing toward the panel opens it.
				if (event.key === (self.isRtl() ? 'ArrowLeft' : 'ArrowRight')) {
					var hub = self.getHubForLink(this);
					if (hub) {
						event.preventDefault();
						self.open($(this), hub);
						self.$panel.find('[role="menuitem"]').first().focus();
					}
				}
			});

			$(document).on('focusin.aipsFlyout mouseenter.aipsFlyout', '.aips-admin-flyout', function() {
				self.cancelClose();
				self.holdMenu();
			});

			$(document).on('focusout.aipsFlyout mouseleave.aipsFlyout', '.aips-admin-flyout', function() {
				self.scheduleClose();
			});

			$(document).on('keydown.aipsFlyout', '.aips-admin-flyout [role="menuitem"]', function(event) {
				self.handleItemKeydown(event, $(this));
			});

			$(document).on('focusin.aipsFlyout', function(event) {
				if (self.isOpen() && !self.$panel.is(event.target) && !self.$panel.has(event.target).length && !self.$trigger.is(event.target)) {
					self.close(false);
				}
			});

			$(document).on('keydown.aipsFlyout', function(event) {
				if (event.key === 'Escape' && self.isOpen()) {
					event.preventDefault();
					self.close(true);
				}
			});

			$(window).on('resize.aipsFlyout scroll.aipsFlyout', function() {
				if (self.isOpen() && self.$trigger.length) {
					self.position();
				}
			});
		},

		/**
		 * Close the panel and remove flyout-specific handlers and ARIA attributes.
		 *
		 * @return {void}
		 */
		unbindFlyout: function() {
			this.close(false);
			$(document).off('.aipsFlyout');
			$(window).off('.aipsFlyout');
			$('#toplevel_page_ai-post-scheduler .wp-submenu a').removeAttr('aria-haspopup aria-expanded aria-controls');
		},

		/**
		 * Resolve the configured hub represented by a WordPress submenu link.
		 *
		 * @param {HTMLAnchorElement} link
		 *
		 * @return {Object|null}
		 */
		getHubForLink: function(link) {
			var page = '';
			try {
				page = new URL(link.href, window.location.href).searchParams.get('page') || '';
			} catch (error) {
				return null;
			}
			return config.hubs.find(function(hub) {
				return hub.slug === page;
			}) || null;
		},

		/**
		 * Return the configured hub for the page currently being viewed.
		 *
		 * @return {Object|null}
		 */
		getCurrentHub: function() {
			if (config.currentHub) {
				return config.hubs.find(function(hub) {
					return hub.key === config.currentHub;
				}) || null;
			}
			return null;
		},

		/**
		 * Render compact in-page section links when flyouts are unavailable.
		 *
		 * @return {void}
		 */
		ensureFallbackNav: function() {
			if ($('.aips-admin-hub-nav').length) {
				return;
			}
			var hub = this.getCurrentHub();
			if (!hub) {
				return;
			}
			var $host = $('.aips-page-header').first();
			if (!$host.length) {
				$host = $('.aips-page-container').first();
			}
			if (!$host.length) {
				return;
			}
			var groupsHtml = '';
			// Build each compact section group from the same canonical hub payload.
			(hub.groups || []).forEach(function(group) {
				var itemsHtml = '';
				(group.items || []).forEach(function(item) {
					var hasBadge = Number.isInteger(item.badge) && item.badge > 0;
					itemsHtml += AIPS.Templates.render('aips-tmpl-admin-hub-nav-item', {
						activeClass: item.active ? 'is-active' : '',
						url: item.url,
						current: item.active ? 'page' : 'false',
						icon: item.icon,
						label: item.label,
						badgeClass: hasBadge ? '' : 'aips-is-hidden',
						badgeLabel: hasBadge ? AIPS.AdminFlyoutNavigation.formatPendingReviewLabel(item.badge) : '',
						badgeCount: hasBadge ? item.badge : ''
					});
				});
				groupsHtml += AIPS.Templates.renderRaw('aips-tmpl-admin-hub-nav-group', {
					label: AIPS.Templates.escape(group.label),
					items: itemsHtml
				});
			});
			var navHtml = AIPS.Templates.renderRaw('aips-tmpl-admin-hub-nav', {
				label: AIPS.Templates.escape(hub.label + ' ' + (config.sectionsLabel || 'sections')),
				groups: groupsHtml
			});
			if ($host.hasClass('aips-page-header')) {
				$host.after(navHtml);
			} else {
				$host.prepend(navHtml);
			}
			// filters.js may already have run; give the injected nav its scroll hint too.
			if (AIPS.HubNav && typeof AIPS.HubNav.init === 'function') {
				AIPS.HubNav.init();
			}
		},

		/**
		 * Open a hub flyout after the configured hover-intent delay.
		 *
		 * @param {jQuery} $trigger
		 *
		 * @param {Object} hub
		 *
		 * @return {void}
		 */
		scheduleOpen: function($trigger, hub) {
			var self = this;
			this.cancelClose();
			window.clearTimeout(this.openTimer);
			this.openTimer = window.setTimeout(function() {
				self.open($trigger, hub);
			}, parseInt(config.openDelay || 120, 10));
		},

		/**
		 * Close the flyout after focus and pointer activity leave it.
		 *
		 * @return {void}
		 */
		scheduleClose: function() {
			var self = this;
			window.clearTimeout(this.openTimer);
			this.cancelClose();
			this.closeTimer = window.setTimeout(function() {
				var active = document.activeElement;
				// Keep the panel open while either pointer or keyboard focus remains inside.
				if (!self.$panel.is(':hover') && !self.$trigger.is(':hover') && !self.$panel.has(active).length) {
					self.close(false);
				}
			}, parseInt(config.closeDelay || 200, 10));
		},

		/**
		 * Cancel a pending flyout close timer.
		 *
		 * @return {void}
		 */
		cancelClose: function() {
			window.clearTimeout(this.closeTimer);
			this.closeTimer = null;
		},

		/**
		 * Render and show the selected hub flyout beside its trigger.
		 *
		 * @param {jQuery} $trigger
		 *
		 * @param {Object} hub
		 *
		 * @return {void}
		 */
		open: function($trigger, hub) {
			window.clearTimeout(this.openTimer);
			this.cancelClose();
			if (this.$trigger.length && !this.$trigger.is($trigger)) {
				this.$trigger.attr('aria-expanded', 'false');
			}
			this.$trigger = $trigger;
			if (!this.$panel.length || !this.currentHub || this.currentHub.slug !== hub.slug) {
				this.render(hub);
			}
			this.currentHub = hub;
			this.$panel.prop('hidden', false);
			$trigger.attr('aria-expanded', 'true');
			this.position();
		},

		/**
		 * Render all configured groups and links into the shared flyout panel.
		 *
		 * @param {Object} hub
		 *
		 * @return {void}
		 */
		render: function(hub) {
			var columnGroups = { 1: '', 2: '' };
			// Preserve configured column placement while composing the shared templates.
			(hub.groups || []).forEach(function(group) {
				var column = parseInt(group.column, 10) === 2 ? 2 : 1;
				var itemsHtml = '';
				(group.items || []).forEach(function(item) {
					var hasBadge = Number.isInteger(item.badge) && item.badge > 0;
					itemsHtml += AIPS.Templates.render('aips-tmpl-admin-flyout-item', {
						activeClass: item.active ? 'is-active' : '',
						url: item.url,
						current: item.active ? 'page' : 'false',
						icon: item.icon,
						label: item.label,
						description: item.description,
						badgeClass: hasBadge ? '' : 'aips-is-hidden',
						badgeLabel: hasBadge ? AIPS.AdminFlyoutNavigation.formatPendingReviewLabel(item.badge) : '',
						badgeCount: hasBadge ? item.badge : ''
					});
				});
				columnGroups[column] += AIPS.Templates.renderRaw('aips-tmpl-admin-flyout-group', {
					label: AIPS.Templates.escape(group.label),
					items: itemsHtml
				});
			});

			var columnsHtml = '';
			[1, 2].forEach(function(column) {
				if (columnGroups[column]) {
					columnsHtml += AIPS.Templates.renderRaw('aips-tmpl-admin-flyout-column', {
						column: column,
						groups: columnGroups[column]
					});
				}
			});

			this.$panel.remove();
			$('body').append(AIPS.Templates.renderRaw('aips-tmpl-admin-flyout', {
				id: PANEL_ID,
				label: AIPS.Templates.escape(hub.label + ' ' + (config.navigationLabel || 'navigation')),
				hub: AIPS.Templates.escape(hub.slug),
				columns: columnsHtml
			}));
			this.$panel = $('.aips-admin-flyout').last();
		},

		/**
		 * Place the visible flyout within the viewport beside its trigger.
		 *
		 * @return {void}
		 */
		position: function() {
			if (!this.$panel.length || !this.$trigger.length) {
				return;
			}
			var rect = this.$trigger[0].getBoundingClientRect();
			var panelWidth = this.$panel.outerWidth();
			var panelHeight = this.$panel.outerHeight();
			var rtl = this.isRtl();
			var left = rtl ? rect.left - panelWidth : rect.right;
			var top = rect.top - 8;
			var edge = 8;

			left = Math.max(edge, Math.min(left, window.innerWidth - panelWidth - edge));
			top = Math.max(edge, Math.min(top, window.innerHeight - panelHeight - edge));
			this.$panel.css({ left: left, top: top });
		},

		/**
		 * Move keyboard focus through flyout items and columns.
		 *
		 * @param {KeyboardEvent} event
		 *
		 * @param {jQuery} $item
		 *
		 * @return {void}
		 */
		handleItemKeydown: function(event, $item) {
			var $items = this.$panel.find('[role="menuitem"]');
			var $columnItems = $item.closest('.aips-admin-flyout-column').find('[role="menuitem"]');
			var index = $columnItems.index($item);
			var forwardKey = this.isRtl() ? 'ArrowLeft' : 'ArrowRight';
			var backKey = this.isRtl() ? 'ArrowRight' : 'ArrowLeft';
			var $columns = this.$panel.find('.aips-admin-flyout-column');
			var columnIndex = $columns.index($item.closest('.aips-admin-flyout-column'));

			if (event.key === forwardKey || event.key === backKey) {
				event.preventDefault();
				// Horizontal arrows move between columns; the first column returns to its trigger.
				var step = event.key === forwardKey ? 1 : -1;
				if (step < 0 && columnIndex <= 0) {
					// Backing out of the first column returns to the WordPress menu.
					this.close(true);
					return;
				}
				$columns.eq(columnIndex + step).find('[role="menuitem"]').first().focus();
				return;
			}

			if (event.key === 'ArrowDown') {
				$columnItems.eq((index + 1) % $columnItems.length).focus();
			} else if (event.key === 'ArrowUp') {
				$columnItems.eq((index - 1 + $columnItems.length) % $columnItems.length).focus();
			} else if (event.key === 'Home') {
				$items.first().focus();
			} else if (event.key === 'End') {
				$items.last().focus();
			} else {
				return;
			}
			event.preventDefault();
		},

		/**
		 * Keep a hover-flyout WordPress submenu (folded menu, or a non-current
		 * menu) visible while the pointer or focus is inside our panel, which
		 * lives outside #adminmenu and would otherwise let WordPress close it.
		 *
		 * @return {void}
		 */
		holdMenu: function() {
			if (!this.$trigger.length) {
				return;
			}
			var $menu = this.$trigger.closest('li.menu-top');
			if ($menu.length && $menu.children('.wp-submenu').css('position') === 'absolute') {
				$menu.addClass('opensub');
				this.$heldMenu = $menu;
			}
		},

		/**
		 * Release the held WordPress submenu after flyout interaction ends.
		 *
		 * @return {void}
		 */
		releaseMenu: function() {
			if (this.$heldMenu.length && !this.$heldMenu.is(':hover')) {
				this.$heldMenu.removeClass('opensub');
			}
			this.$heldMenu = $();
		},

		/**
		 * Hide the flyout, release its submenu, and optionally restore trigger focus.
		 *
		 * @param {boolean} restoreFocus
		 *
		 * @return {void}
		 */
		close: function(restoreFocus) {
			window.clearTimeout(this.openTimer);
			this.cancelClose();
			if (this.$panel.length) {
				this.$panel.prop('hidden', true);
			}
			this.releaseMenu();
			this.$trigger.attr('aria-expanded', 'false');
			if (restoreFocus && this.$trigger.length) {
				var self = this;
				// Suppress the trigger's focusin opener during the focus restoration.
				this.ignoreTriggerFocus = true;
				this.$trigger.focus();
				window.setTimeout(function() {
					self.ignoreTriggerFocus = false;
				}, 0);
			}
		},

		/**
		 * Remove the flyout panel and all navigation event bindings.
		 *
		 * @return {void}
		 */
		destroy: function() {
			this.unbindFlyout();
			this.$panel.remove();
			this.$panel = $();
			this.$trigger = $();
			this.currentHub = null;
		}
	};

	$(function() {
		AIPS.AdminFlyoutNavigation.init();
	});
})(jQuery);

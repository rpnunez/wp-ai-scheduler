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
		$panel: $(),
		$trigger: $(),
		$heldMenu: $(),
		openTimer: null,
		closeTimer: null,
		currentHub: null,
		ignoreTriggerFocus: false,

		init: function() {
			if (!AIPS.Templates || !Array.isArray(config.hubs) || !config.hubs.length) {
				return;
			}
			this.bindViewportWatcher();
			this.syncMode();
		},

		isDisabled: function() {
			var breakpoint = parseInt(config.breakpoint || 782, 10);
			return !!(window.matchMedia && (
				window.matchMedia('(max-width: ' + breakpoint + 'px)').matches ||
				window.matchMedia('(hover: none) and (pointer: coarse)').matches
			));
		},

		isRtl: function() {
			return $('body').hasClass('rtl');
		},

		isOpen: function() {
			return !!(this.$panel.length && !this.$panel.prop('hidden'));
		},

		formatPendingReviewLabel: function(count) {
			var label = count === 1
				? (config.pendingReviewSingularLabel || 'pending review')
				: (config.pendingReviewLabel || 'pending reviews');
			return String(count) + ' ' + label;
		},

		getDisableQuery: function() {
			var breakpoint = parseInt(config.breakpoint || 782, 10);
			return '(max-width: ' + breakpoint + 'px), (hover: none) and (pointer: coarse)';
		},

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

		syncMode: function() {
			this.unbindFlyout();
			if (this.isDisabled()) {
				this.ensureFallbackNav();
				return;
			}
			this.bindFlyoutTriggers();
			this.bindEvents();
		},

		bindFlyoutTriggers: function() {
			var self = this;
			$('#toplevel_page_ai-post-scheduler .wp-submenu a').each(function() {
				if (self.getHubForLink(this)) {
					$(this).attr({ 'aria-haspopup': 'menu', 'aria-expanded': 'false', 'aria-controls': PANEL_ID });
				}
			});
		},

		bindEvents: function() {
			var self = this;
			var selector = '#toplevel_page_ai-post-scheduler .wp-submenu a';

			$(document)
				.on('mouseenter.aipsFlyout', selector, function() {
					var hub = self.getHubForLink(this);
					if (hub) {
						self.scheduleOpen($(this), hub);
					}
				})
				.on('mouseleave.aipsFlyout', selector, function() {
					self.scheduleClose();
				})
				.on('focusin.aipsFlyout', selector, function() {
					var hub = self.getHubForLink(this);
					if (hub && !self.ignoreTriggerFocus) {
						self.open($(this), hub);
					}
				})
				.on('keydown.aipsFlyout', selector, function(event) {
					// Only the arrow pointing toward the panel opens it.
					if (event.key === (self.isRtl() ? 'ArrowLeft' : 'ArrowRight')) {
						var hub = self.getHubForLink(this);
						if (hub) {
							event.preventDefault();
							self.open($(this), hub);
							self.$panel.find('[role="menuitem"]').first().focus();
						}
					}
				})
				.on('focusin.aipsFlyout mouseenter.aipsFlyout', '.aips-admin-flyout', function() {
					self.cancelClose();
					self.holdMenu();
				})
				.on('focusout.aipsFlyout mouseleave.aipsFlyout', '.aips-admin-flyout', function() {
					self.scheduleClose();
				})
				.on('keydown.aipsFlyout', '.aips-admin-flyout [role="menuitem"]', function(event) {
					self.handleItemKeydown(event, $(this));
				})
				.on('focusin.aipsFlyout', function(event) {
					if (self.isOpen() && !self.$panel.is(event.target) && !self.$panel.has(event.target).length && !self.$trigger.is(event.target)) {
						self.close(false);
					}
				})
				.on('keydown.aipsFlyout', function(event) {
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

		unbindFlyout: function() {
			this.close(false);
			$(document).off('.aipsFlyout');
			$(window).off('.aipsFlyout');
			$('#toplevel_page_ai-post-scheduler .wp-submenu a').removeAttr('aria-haspopup aria-expanded aria-controls');
		},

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

		getCurrentHub: function() {
			if (config.currentHub) {
				return config.hubs.find(function(hub) {
					return hub.key === config.currentHub;
				}) || null;
			}
			return null;
		},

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
		},

		scheduleOpen: function($trigger, hub) {
			var self = this;
			this.cancelClose();
			window.clearTimeout(this.openTimer);
			this.openTimer = window.setTimeout(function() {
				self.open($trigger, hub);
			}, parseInt(config.openDelay || 120, 10));
		},

		scheduleClose: function() {
			var self = this;
			window.clearTimeout(this.openTimer);
			this.cancelClose();
			this.closeTimer = window.setTimeout(function() {
				var active = document.activeElement;
				if (!self.$panel.is(':hover') && !self.$trigger.is(':hover') && !self.$panel.has(active).length) {
					self.close(false);
				}
			}, parseInt(config.closeDelay || 200, 10));
		},

		cancelClose: function() {
			window.clearTimeout(this.closeTimer);
			this.closeTimer = null;
		},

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

		render: function(hub) {
			var columnGroups = { 1: '', 2: '' };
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

		handleItemKeydown: function(event, $item) {
			var $items = this.$panel.find('[role="menuitem"]');
			var index = $items.index($item);
			var next = index;
			var forwardKey = this.isRtl() ? 'ArrowLeft' : 'ArrowRight';
			var backKey = this.isRtl() ? 'ArrowRight' : 'ArrowLeft';
			var $columns = this.$panel.find('.aips-admin-flyout-column');
			var columnIndex = $columns.index($item.closest('.aips-admin-flyout-column'));

			if (event.key === forwardKey || event.key === backKey) {
				event.preventDefault();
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
				next = (index + 1) % $items.length;
			} else if (event.key === 'ArrowUp') {
				next = (index - 1 + $items.length) % $items.length;
			} else if (event.key === 'Home') {
				next = 0;
			} else if (event.key === 'End') {
				next = $items.length - 1;
			} else {
				return;
			}
			event.preventDefault();
			$items.eq(next).focus();
		},

		/**
		 * Keep a hover-flyout WordPress submenu (folded menu, or a non-current
		 * menu) visible while the pointer or focus is inside our panel, which
		 * lives outside #adminmenu and would otherwise let WordPress close it.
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

		releaseMenu: function() {
			if (this.$heldMenu.length && !this.$heldMenu.is(':hover')) {
				this.$heldMenu.removeClass('opensub');
			}
			this.$heldMenu = $();
		},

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
				this.ignoreTriggerFocus = true;
				this.$trigger.focus();
				window.setTimeout(function() {
					self.ignoreTriggerFocus = false;
				}, 0);
			}
		},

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

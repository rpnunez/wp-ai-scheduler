/**
 * Settings page AJAX save and UI behavior.
 *
 * Encapsulated under window.AIPS.Settings.
 * Handles tab navigation, AJAX saving of active settings tabs,
 * form control synchronization, and Meow AI Engine environment discovery.
 *
 * @package AI_Post_Scheduler
 */
(function($) {
	'use strict';

	window.AIPS = window.AIPS || {};
	var AIPS = window.AIPS;
	var l10n = window.aipsSettingsL10n || {};

	AIPS.Settings = {
		saving: false,
		isDirty: false,
		suppressScrollTop: false,
		eventsBound: false,
		searchIndex: [],

		/**
		 * Initialize settings page behavior.
		 *
		 * @return {void}
		 */
		init: function() {
			this.redirectLegacyHashRoute();
			this.bindEvents();
			this.initConditionalFields();
			this.buildSearchIndex();
		},

		/**
		 * Return localized settings UI strings.
		 *
		 * @return {Object}
		 */
		getL10n: function() {
			return window.aipsSettingsL10n || l10n || {};
		},

		/**
		 * Normalize legacy/short tab aliases to canonical tab keys.
		 *
		 * @param {string} tabId Raw tab identifier.
		 * @return {string}
		 */
		normalizeTabId: function(tabId) {
			var aliases = {
				'general': 'settings-general',
				'engine': 'settings-ai',
				'settings-engine': 'settings-ai',
				'ai': 'settings-ai',
				'ai-models': 'settings-ai-models',
				'models': 'settings-ai-models',
				'embeddings': 'settings-embeddings',
				'indexing': 'settings-embeddings',
				'ai-assistance': 'settings-ai-assistance',
				'assistance': 'settings-ai-assistance',
				'linking': 'settings-linking',
				'internal-linking': 'settings-linking',
				'monetization': 'settings-monetization',
				'affiliate': 'settings-monetization',
				'feedback': 'settings-feedback',
				'topics': 'settings-feedback',
				'deduplication': 'settings-feedback',
				'notifications': 'settings-notifications',
				'resilience': 'settings-resilience',
				'limits': 'settings-resilience',
				'content-strategy': 'settings-content-strategy',
				'strategy': 'settings-content-strategy',
				'cache': 'settings-cache',
				'performance': 'settings-cache',
				'api-keys': 'settings-api-keys',
				'api': 'settings-api-keys',
				'keys': 'settings-api-keys',
				'integrations': 'settings-api-keys',
				'aips_api_keys_section': 'settings-api-keys',
				'developers': 'settings-developers',
				'dev': 'settings-developers',
				'debug': 'settings-developers'
			};
			return aliases[tabId] || tabId;
		},

		/**
		 * Redirect legacy `#<hash>` deep-links to canonical `?tab=` URLs
		 * when no `tab` query parameter is present.
		 *
		 * @return {void}
		 */
		redirectLegacyHashRoute: function() {
			if (!window.location.hash) {
				return;
			}
			var url = new URL(window.location.href);
			if (url.searchParams.get('tab')) {
				return;
			}
			var hash = window.location.hash.replace(/^#/, '');
			var legacyMap = {
				'aips_api_keys_section': 'settings-api-keys',
				'content-strategy': 'settings-content-strategy'
			};
			var targetTab = legacyMap[hash] || (hash.indexOf('settings-') === 0 ? hash : '');
			if (!targetTab) {
				return;
			}
			if (!$('#aips-settings-tab-nav .aips-rail-item[data-tab="' + targetTab + '"]').length) {
				return;
			}
			url.searchParams.set('tab', targetTab);
			url.hash = '';
			window.location.replace(url.toString());
		},

		/**
		 * Bind settings-page specific event handlers.
		 *
		 * @return {void}
		 */
		bindEvents: function() {
			if (this.eventsBound) {
				return;
			}
			this.eventsBound = true;

			// --- 1. Form Submission, Dirty Tracking & Navigation ---
			$('#aips-settings-form').on('submit.aipsSettings', this.onFormSubmit.bind(this));
			$('#aips-settings-form').on('input.aipsDirty change.aipsDirty', ':input[name]:not([type="file"]):not([type="button"]):not([type="submit"])', this.onFieldModified.bind(this));
			$('#aips-settings-tab-nav').on(
				'click.aipsSettingsTab',
				'.aips-rail-item, .aips-tab-link',
				this.onRailTabClick.bind(this)
			);
			$(window).on('beforeunload.aipsSettings', this.onBeforeUnload.bind(this));
			$(document).on('keydown.aipsSettingsSave', this.onKeyDown.bind(this));

			// --- 2. Sticky Bar Actions, Export/Import & Cross-Tab Search ---
			$(document).on('click.aipsResetTab', '#aips-reset-tab-btn', this.onResetTab.bind(this));
			$(document).on('click.aipsExportSettings', '#aips-export-settings-btn', this.onExportSettings.bind(this));
			$(document).on('change.aipsImportSettings', '#aips-import-settings-file', this.onImportSettings.bind(this));
			$(document).on('input.aipsSettingsSearch', '#aips-settings-search-input', this.onSearchInput.bind(this));
			$(document).on('keydown.aipsSettingsSearchKey', '#aips-settings-search-input, #aips-settings-search-results', this.onSearchKeyDown.bind(this));
			$(document).on('click.aipsSettingsSearchClear', '#aips-settings-search-clear', this.clearSearch.bind(this));
			$(document).on('click.aipsSettingsSearchItem', '.aips-settings-search-item', this.onSearchResultClick.bind(this));
			$(document).on('click.aipsSettingsSearchOutside', this.onDocumentClickForSearch.bind(this));

			// --- 3. Interactive Form Controls & Generic Dependencies ---
			$(document).on('click.aipsSecretToggle', '.aips-secret-toggle', this.onSecretToggle.bind(this));
			$(document).on('change.aipsSwitch', '.aips-switch input[role="switch"]', this.onSwitchChange.bind(this));
			$(document).on('input.aipsSlider', '.aips-slider-input', this.onSliderInput.bind(this));
			$(document).on('click.aipsCopyShortcode', '#aips-copy-shortcode-btn', this.onCopyShortcode.bind(this));
			$('#aips-settings-form').on('change.aipsDeps', 'input, select', this.evaluateDependencies.bind(this));

			// --- 4. Meow AI Engine & Embeddings Controls ---
			$(document).on('click.aipsFetchMeowEnvs', '#aips-fetch-meow-envs-btn', this.onFetchMeowEnvironments.bind(this));
			$(document).on('change.aipsMeowEnvSelect', '#aips-meow-envs-select', this.onMeowEnvSelect.bind(this));
			$(document).on('change.aipsAuthorApproval', '#aips_author_topic_auto_approval_mode, #aips_embeddings_enabled', this.updateAuthorApprovalFields.bind(this));

			// --- 5. Connectors & Digest Controls ---
			$(document).on('click.aipsConnectorMove', '[data-aips-connector-move]', this.onConnectorMove.bind(this));
			$(document).on('click.aipsFlushDigest', '#aips-flush-digest-btn', this.onFlushNotificationDigest.bind(this));
			$(document).on('change.aipsModelSelect', '.aips-model-select', this.onModelSelectChange.bind(this));
			$(document).on('click.aipsRefreshModels', '#aips-refresh-ai-models', this.onRefreshAiModels.bind(this));
		},

		/**
		 * Initialize visibility states for conditional setting fields.
		 *
		 * @return {void}
		 */
		initConditionalFields: function() {
			this.evaluateDependencies();
			this.updateAuthorApprovalFields();
		},

		/**
		 * Evaluate declarative [data-aips-depends-on] field dependencies across the form.
		 *
		 * Supports single values, comma-separated multi-values, and chained dependencies.
		 *
		 * @return {void}
		 */
		evaluateDependencies: function() {
			var self = this;
			var $wrappers = $('#aips-settings-form [data-aips-depends-on]');
			if (!$wrappers.length) {
				return;
			}

			var getFieldValue = function(fieldKey) {
				var $el = $('#aips-settings-form').find('#' + fieldKey + ', [name="' + fieldKey + '"]').not('input[type="hidden"]');
				if (!$el.length) {
					return '';
				}
				if ($el.is(':checkbox')) {
					return $el.is(':checked') ? '1' : '0';
				}
				if ($el.is(':radio')) {
					var $checked = $el.filter(':checked');
					return $checked.length ? String($checked.val()) : '';
				}
				var val = String($el.val() || '');
				if (fieldKey === 'aips_ai_provider' && val === '' && window.aipsSettingsL10n && aipsSettingsL10n.activeAutoProvider) {
					return String(aipsSettingsL10n.activeAutoProvider);
				}
				return val;
			};

			// Two passes handle chained dependencies (e.g. cache_system -> cache_driver -> cache_db_prefix).
			for (var pass = 0; pass < 2; pass++) {
				$wrappers.each(function() {
					var $wrap = $(this);
					var parentKey = $wrap.attr('data-aips-depends-on');
					var expectedRaw = $wrap.attr('data-aips-depends-value');
					if (!parentKey) {
						return;
					}

					var $parentRow = $('#aips-settings-form').find('#' + parentKey + ', [name="' + parentKey + '"]').not('input[type="hidden"]').first().closest('tr');
					var parentVisible = !$parentRow.length || !$parentRow.hasClass('aips-dep-hidden');
					var currentVal = getFieldValue(parentKey);
					var expectedList = typeof expectedRaw === 'string' ? expectedRaw.split(',') : ['1'];
					var matched = parentVisible && expectedList.indexOf(currentVal) !== -1;

					$wrap.closest('tr').toggleClass('aips-dep-hidden', !matched).toggle(matched);
				});
			}
		},

		/**
		 * Update dirty-state indicator when any setting input is modified.
		 *
		 * @return {void}
		 */
		onFieldModified: function() {
			this.setDirty(true);
		},

		/**
		 * Set or clear the unsaved-changes state for the active tab.
		 *
		 * @param {boolean} dirty Whether the active tab has unsaved changes.
		 * @return {void}
		 */
		setDirty: function(dirty) {
			var strings = this.getL10n();
			this.isDirty = !!dirty;
			var $bar = $('#aips-settings-sticky-bar');
			var $text = $('#aips-settings-dirty-status .aips-status-text');
			$bar.toggleClass('is-dirty', this.isDirty);
			if ($text.length) {
				$text.text(this.isDirty
					? (strings.unsavedChanges || 'Unsaved changes in this tab')
					: (strings.allSaved || 'All changes saved')
				);
			}
		},

		/**
		 * Guard browser unload when unsaved changes exist.
		 *
		 * @param {Event} e BeforeUnload event.
		 * @return {string|undefined}
		 */
		onBeforeUnload: function(e) {
			if (!this.isDirty) {
				return undefined;
			}
			var strings = this.getL10n();
			var msg = strings.unsavedPrompt || 'You have unsaved settings changes. Leave without saving?';
			e.preventDefault();
			e.returnValue = msg;
			return msg;
		},

		/**
		 * Handle Ctrl+S / Cmd+S shortcut to save the active tab.
		 *
		 * @param {Event} e Keydown event.
		 * @return {void}
		 */
		onKeyDown: function(e) {
			if ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S')) {
				if ($('#aips-settings-form').length) {
					e.preventDefault();
					$('#aips-settings-form').trigger('submit');
				}
			}
		},

		/**
		 * Switch the visible settings tab panel and sync navigation, header, and URL state.
		 *
		 * @param {string} tabId Target tab key or alias.
		 * @return {boolean} True if switched (or already active), false if cancelled or missing.
		 */
		switchToTab: function(tabId) {
			var strings = this.getL10n();
			var normalizedTabId = this.normalizeTabId(String(tabId || ''));
			if (!normalizedTabId) {
				return false;
			}

			var $nav = $('#aips-settings-tab-nav');
			var $link = $nav.find('.aips-rail-item, .aips-tab-link').filter(function() {
				return $(this).attr('data-tab') === normalizedTabId || $(this).data('tab') === normalizedTabId;
			}).first();

			var $panels = $('#aips-settings-form .aips-tab-content');
			if (!$panels.length) {
				$panels = $('.aips-tab-content');
			}
			var $targetPanel = $panels.filter('#' + normalizedTabId + '-tab, #' + normalizedTabId).first();
			if (!$targetPanel.length) {
				return false;
			}

			var $currentTab = $panels.filter('.active').first();
			if (!$currentTab.length) {
				$currentTab = $panels.filter(':visible').first();
			}
			var currentTabId = String($('#aips_active_tab').val() || $currentTab.attr('data-tab-key') || '');
			if (currentTabId === normalizedTabId && $targetPanel.hasClass('active')) {
				return true;
			}

			if (this.isDirty) {
				var ok = window.confirm(strings.unsavedTabSwitch || 'You have unsaved changes in this tab. Switch tabs and discard them?');
				if (!ok) {
					return false;
				}
				this.resetTabInputs($currentTab);
				this.setDirty(false);
			}

			$nav.find('.aips-rail-item, .aips-tab-link')
				.removeClass('active')
				.attr('aria-selected', 'false')
				.removeAttr('aria-current');

			if ($link.length) {
				$link
					.addClass('active')
					.attr('aria-selected', 'true')
					.attr('aria-current', 'page');
			}

			$panels.not($targetPanel)
				.removeClass('active')
				.attr('aria-hidden', 'true')
				.attr('hidden', 'hidden')
				.hide();

			$targetPanel
				.addClass('active')
				.attr('aria-hidden', 'false')
				.removeAttr('hidden')
				.show();

			$('#aips_active_tab').val(normalizedTabId);

			if ($link.length) {
				if (typeof AIPS.syncPageHeaderFromRail === 'function') {
					AIPS.syncPageHeaderFromRail($link);
				}
				if (typeof AIPS.syncDocumentTitleFromRail === 'function') {
					AIPS.syncDocumentTitleFromRail($link, normalizedTabId);
				}
			}

			try {
				if (window.history && typeof window.history.replaceState === 'function') {
					var currentUrl = new URL(window.location.href);
					currentUrl.searchParams.set('tab', normalizedTabId);
					currentUrl.hash = '';
					window.history.replaceState(null, '', currentUrl.toString());
				}
			} catch (err) {}

			this.evaluateDependencies();
			this.updateAuthorApprovalFields();

			return true;
		},

		/**
		 * Guard tab switches when unsaved changes exist, then scroll to top.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onRailTabClick: function(e) {
			var strings = this.getL10n();
			var $clicked = $(e.currentTarget);
			if (this.isDirty && !$clicked.hasClass('active')) {
				var ok = window.confirm(strings.unsavedTabSwitch || 'You have unsaved changes in this tab. Switch tabs and discard them?');
				if (!ok) {
					e.preventDefault();
					e.stopPropagation();
					e.stopImmediatePropagation();
					return false;
				}
				var $currentTab = $('#aips-settings-form .aips-tab-content.active').first();
				if (!$currentTab.length) {
					$currentTab = $('#aips-settings-form .aips-tab-content:visible').first();
				}
				this.resetTabInputs($currentTab);
				this.setDirty(false);
			}
			if (!this.suppressScrollTop) {
				this.scrollToTop();
			}
		},

		/**
		 * Save the active settings tab via AJAX.
		 *
		 * @param {Event} e Form submit event.
		 * @return {void}
		 */
		onFormSubmit: function(e) {
			e.preventDefault();

			if (this.saving) {
				return;
			}

			var self = this;
			var $form = $(e.currentTarget);
			var $activeTab = $form.find('.aips-tab-content:visible').first();
			var $submit = $activeTab.find('input[type="submit"], button[type="submit"]');
			if (!$submit.length) {
				$submit = $form.find('input[type="submit"], button[type="submit"]');
			}
			$submit = $submit.first();
			var strings = this.getL10n();
			var savingLabel = strings.saving || 'Saving...';
			var settings = this.collectSettingsPayload($activeTab);

			if ($.isEmptyObject(settings)) {
				AIPS.Utilities.showToast(strings.payloadError || 'No settings were found to save.', 'warning');
				return;
			}

			this.saving = true;

			var req = $.ajax({
				url: aipsAjax.ajaxUrl,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'aips_save_settings',
					nonce: aipsAjax.nonce,
					settings: settings
				}
			}).done(function(response) {
				if (response && response.success) {
					var $currentTab = $form.find('.aips-tab-content:visible').first();
					if ($currentTab.get(0) === $activeTab.get(0) &&
						JSON.stringify(self.collectSettingsPayload($activeTab)) === JSON.stringify(settings)) {
						self.commitTabDefaults($activeTab);
						self.setDirty(false);
					}
					var successMsg = (response.data && response.data.message) ? response.data.message : (strings.saveSuccess || 'Settings saved successfully.');
					AIPS.Utilities.showToast(successMsg, 'success');
					return;
				}

				var errorMsg = (response && response.data && response.data.message) ? response.data.message : (strings.saveError || 'Failed to save settings.');
				AIPS.Utilities.showToast(errorMsg, 'error');
			}).fail(function(xhr) {
				var message = (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message)
					? xhr.responseJSON.data.message
					: (strings.saveError || 'Failed to save settings.');
				AIPS.Utilities.showToast(message, 'error');
			}).always(function() {
				self.saving = false;
			});

			AIPS.Utilities.withLock($submit, req, { loadingText: savingLabel });
		},

		/**
		 * Restore inputs in a tab panel to their last-saved default values.
		 *
		 * @param {jQuery} $tab Tab panel element.
		 * @return {void}
		 */
		resetTabInputs: function($tab) {
			if (!$tab || !$tab.length) {
				return;
			}
			$tab.find(':input[name]').each(function() {
				var el = this;
				if (el.type === 'checkbox' || el.type === 'radio') {
					el.checked = el.defaultChecked;
				} else if (el.tagName === 'SELECT') {
					for (var i = 0; i < el.options.length; i++) {
						el.options[i].selected = el.options[i].defaultSelected;
					}
				} else {
					el.value = el.defaultValue;
				}
			});

			$tab.find('.aips-model-custom-input').each(function() {
				var $input = $(this);
				var targetId = $input.attr('id');
				if (!targetId) {
					return;
				}
				var restoredVal = String($input.val() || '');
				var $select = $tab.find('.aips-model-select[data-aips-model-target="' + targetId + '"]');
				if ($select.length) {
					var hasOption = false;
					$select.find('option').each(function() {
						if (String($(this).val() || '') === restoredVal && restoredVal !== '__custom__') {
							hasOption = true;
							return false;
						}
					});
					if (hasOption) {
						$select.val(restoredVal);
						$input.hide();
					} else if (restoredVal !== '') {
						$select.val('__custom__');
						$input.show();
					} else {
						$select.val('');
						$input.hide();
					}
				}
			});

			$tab.find('.aips-switch input[role="switch"]').each(function() {
				$(this).attr('aria-checked', this.checked ? 'true' : 'false');
			});

			$tab.find('.aips-slider-input').each(function() {
				$(this).siblings('.aips-slider-value').text(this.value);
			});

			this.evaluateDependencies();
			this.updateAuthorApprovalFields();
		},

		/**
		 * Update default values in a tab panel to match the currently saved inputs.
		 *
		 * @param {jQuery} $tab Tab panel element.
		 * @return {void}
		 */
		commitTabDefaults: function($tab) {
			if (!$tab || !$tab.length) {
				return;
			}
			$tab.find(':input[name]').each(function() {
				var el = this;
				if (el.type === 'checkbox' || el.type === 'radio') {
					el.defaultChecked = el.checked;
				} else if (el.tagName === 'SELECT') {
					for (var i = 0; i < el.options.length; i++) {
						el.options[i].defaultSelected = el.options[i].selected;
					}
				} else {
					el.defaultValue = el.value;
				}
			});
		},

		/**
		 * Collect setting fields from the currently active tab.
		 *
		 * @param {jQuery} $scope Active settings tab panel.
		 * @return {Object}
		 */
		collectSettingsPayload: function($scope) {
			var self = this;
			var payload = {};

			// First, ensure non-array checkboxes in the active tab default to 0 if unchecked
			$scope.find('input[type="checkbox"][name]').each(function() {
				var name = $(this).attr('name');
				if (name && !/\[\]$/.test(name) && !$(this).is(':checked')) {
					self.assignNestedSetting(payload, name, 0);
				}
			});

			$scope.find(':input[name]').serializeArray().forEach(function(field) {
				if (!field.name || field.name === 'action' || field.name === 'option_page' || field.name === '_wpnonce' || field.name === '_wp_http_referer') {
					return;
				}

				self.assignNestedSetting(payload, field.name, field.value);
			});

			return payload;
		},

		/**
		 * Assign a serialized form field into a nested settings object.
		 *
		 * Supports names like `aips_notification_preferences[email]`.
		 *
		 * @param {Object} payload Settings payload being built.
		 * @param {string} name    Serialized field name.
		 * @param {string} value   Serialized field value.
		 * @return {void}
		 */
		assignNestedSetting: function(payload, name, value) {
			if (/\[\]$/.test(name)) {
				var arrayKey = name.slice(0, -2);
				if (!Array.isArray(payload[arrayKey])) {
					payload[arrayKey] = [];
				}
				payload[arrayKey].push(value);
				return;
			}

			var keys = name.match(/([^[\]]+)/g);
			var cursor = payload;

			if (!keys || !keys.length) {
				return;
			}

			keys.forEach(function(key, index) {
				var isLast = index === keys.length - 1;

				if (isLast) {
					cursor[key] = value;
					return;
				}

				if (!cursor[key] || typeof cursor[key] !== 'object') {
					cursor[key] = {};
				}

				cursor = cursor[key];
			});
		},

		/**
		 * Scroll the page to the top when navigating between settings tabs.
		 *
		 * @param {boolean} [smooth=true] Whether to use smooth scrolling.
		 * @return {void}
		 */
		scrollToTop: function(smooth) {
			if (this.suppressScrollTop) {
				return;
			}
			if (typeof smooth === 'undefined') {
				smooth = true;
			}
			var prefersReducedMotion = false;
			try {
				prefersReducedMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
			} catch (e) {}

			var behavior = (smooth && !prefersReducedMotion) ? 'smooth' : 'auto';

			if (typeof window.scrollTo === 'function') {
				try {
					window.scrollTo({
						top: 0,
						left: 0,
						behavior: behavior
					});
				} catch (err) {
					window.scrollTo(0, 0);
				}
			} else {
				window.scrollTo(0, 0);
			}

			if (!smooth || prefersReducedMotion) {
				document.documentElement.scrollTop = 0;
				document.body.scrollTop = 0;
			}
		},

		/**
		 * Toggle password visibility for secret fields.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onSecretToggle: function(e) {
			e.preventDefault();
			var $btn = $(e.currentTarget);
			var targetId = $btn.data('target');
			var $input = $('#' + targetId);
			if (!$input.length) {
				return;
			}
			var isPass = $input.attr('type') === 'password';
			$input.attr('type', isPass ? 'text' : 'password');
			$btn.find('.dashicons')
				.toggleClass('dashicons-visibility', !isPass)
				.toggleClass('dashicons-hidden', isPass);
		},

		/**
		 * Synchronize ARIA state for role="switch" checkboxes.
		 *
		 * @param {Event} e Change event.
		 * @return {void}
		 */
		onSwitchChange: function(e) {
			var input = e.currentTarget;
			$(input).attr('aria-checked', input.checked ? 'true' : 'false');
		},

		/**
		 * Synchronize live value label next to range sliders.
		 *
		 * @param {Event} e Input event.
		 * @return {void}
		 */
		onSliderInput: function(e) {
			var input = e.currentTarget;
			$(input).siblings('.aips-slider-value').text(input.value);
		},

		/**
		 * Copy shortcode text to clipboard with visual feedback.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onCopyShortcode: function(e) {
			e.preventDefault();
			var self = this;
			var strings = this.getL10n();
			var $btn = $(e.currentTarget);
			var textToCopy = $btn.attr('data-clipboard-text') || $('#aips-related-posts-shortcode').text().trim() || '[aips_related_posts]';

			var doFeedback = function() {
				var $text = $btn.find('.aips-copy-text');
				var origText = $text.text();
				$btn.addClass('copied');
				$text.text(strings.copied || 'Copied!');
				AIPS.Utilities.showToast(
					(strings.shortcodeCopied || 'Shortcode copied to clipboard: %s').replace('%s', textToCopy),
					'success'
				);
				setTimeout(function() {
					$btn.removeClass('copied');
					$text.text(origText);
				}, 2000);
			};

			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(textToCopy).then(doFeedback).catch(function() {
					self.fallbackCopyText(textToCopy, doFeedback);
				});
			} else {
				this.fallbackCopyText(textToCopy, doFeedback);
			}
		},

		/**
		 * Fallback copy helper using textarea and execCommand.
		 *
		 * @param {string}   text     Text to copy.
		 * @param {Function} callback Callback on success.
		 * @return {void}
		 */
		fallbackCopyText: function(text, callback) {
			var $temp = $('<textarea>');
			$('body').append($temp);
			$temp.val(text).select();
			try {
				document.execCommand('copy');
				if (typeof callback === 'function') {
					callback();
				}
			} catch (err) {
				// Fallback failed
			}
			$temp.remove();
		},

		/**
		 * Fetch configured embedding environments from Meow AI Engine.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onFetchMeowEnvironments: function(e) {
			e.preventDefault();
			var strings = this.getL10n();
			var $btn = $(e.currentTarget);
			var originalHtml = $btn.html();
			$btn.prop('disabled', true)
				.empty()
				.append($('<span>', { 'class': 'spinner is-active', style: 'float:none;margin:0 4px 0 0;' }))
				.append(' ' + (strings.discovering || 'Discovering...'));

			$.ajax({
				url: aipsAjax.ajaxUrl,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'aips_indexer_fetch_meow_environments',
					nonce: aipsAjax.nonce
				},
				success: function(response) {
					$btn.prop('disabled', false).html(originalHtml);
					if (response.success && response.data && response.data.environments) {
						var envs = response.data.environments;
						var $select = $('#aips-meow-envs-select');
						$select.empty();
						$select.append($('<option>', {
							value: '',
							text: (strings.envsFound || '— Select a discovered environment (%d found) —').replace('%d', String(envs.length))
						}));

						envs.forEach(function(env) {
							var label = env.name || env.id;
							if (env.type) {
								label += ' (' + env.type + ')';
							}
							var $opt = $('<option>', {
								value: env.id,
								text: label
							});
							if (env.model) {
								$opt.attr('data-model', env.model);
							}
							if (env.dimensions) {
								$opt.attr('data-dimensions', env.dimensions);
							}
							$select.append($opt);
						});

						$('#aips-meow-envs-dropdown-container').removeClass('aips-hidden').show();
						if (envs.length === 0) {
							AIPS.Utilities.showToast(strings.noMeowEnvs || 'No custom embedding environments detected in Meow AI Engine.', 'info');
						}
					} else {
						var errMsg = (response && response.data && response.data.message) ? response.data.message : (strings.fetchEnvsFail || 'Could not fetch Meow environments.');
						AIPS.Utilities.showToast(errMsg, 'error');
					}
				},
				error: function() {
					$btn.prop('disabled', false).html(originalHtml);
					AIPS.Utilities.showToast(strings.fetchEnvsFail || 'Could not fetch Meow environments.', 'error');
				}
			});
		},

		/**
		 * Handle selection of a discovered Meow environment.
		 *
		 * @param {Event} e Change event.
		 * @return {void}
		 */
		onMeowEnvSelect: function(e) {
			var selected = $(e.currentTarget).find(':selected');
			if (!selected.val()) {
				return;
			}
			$('#aips_embeddings_env_id').val(selected.val());
			if (selected.data('model')) {
				$('#aips_embeddings_model').val(selected.data('model'));
			}
			if (selected.data('dimensions')) {
				$('#aips_embeddings_dimensions').val(selected.data('dimensions'));
			}
			this.setDirty(true);
		},

		/**
		 * Toggle visibility of the embeddings-disabled warning for author topic auto-approval.
		 *
		 * @return {void}
		 */
		updateAuthorApprovalFields: function() {
			var mode = $('#aips_author_topic_auto_approval_mode').val();
			var isSimilarity = mode === 'similarity';
			var $emb = $('#aips_embeddings_enabled');
			var embeddingsDisabled = $emb.length ? !$emb.is(':checked') : false;
			var showWarning = isSimilarity && embeddingsDisabled;
			$('#aips-auto-approval-embeddings-warning')
				.toggleClass('aips-hidden', !showWarning)
				.toggle(showWarning);
		},

		/**
		 * Move selected connector options up or down in failover priority.
		 *
		 * @param {Event} e Button click event.
		 * @return {void}
		 */
		onConnectorMove: function(e) {
			e.preventDefault();
			var field = document.getElementById('aips_wp_ai_connector_ids');
			if (!field) {
				return;
			}

			var direction = $(e.currentTarget).attr('data-aips-connector-move');
			var options = Array.prototype.slice.call(field.options);
			var moved = false;
			if (direction === 'up') {
				options.forEach(function(option) {
					if (option.selected && option.previousElementSibling && !option.previousElementSibling.selected) {
						field.insertBefore(option, option.previousElementSibling);
						moved = true;
					}
				});
				if (moved) {
					this.setDirty(true);
				}
				return;
			}

			options.reverse().forEach(function(option) {
				if (option.selected && option.nextElementSibling && !option.nextElementSibling.selected) {
					field.insertBefore(option.nextElementSibling, option);
					moved = true;
				}
			});
			if (moved) {
				this.setDirty(true);
			}
		},

		/**
		 * Flush and send pending notification digest immediately.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onFlushNotificationDigest: function(e) {
			e.preventDefault();
			var strings = this.getL10n();
			var $btn = $(e.currentTarget);
			var originalHtml = $btn.html();
			$btn.prop('disabled', true)
				.empty()
				.append($('<span>', { 'class': 'spinner is-active', style: 'float:none;margin:0 4px 0 0;' }))
				.append(' ' + (strings.sending || 'Sending...'));

			$.ajax({
				url: aipsAjax.ajaxUrl,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'aips_flush_notification_digest',
					nonce: aipsAjax.nonce
				},
				success: function(response) {
					$btn.prop('disabled', false).html(originalHtml);
					if (response && response.success) {
						var msg = (response.data && response.data.message) ? response.data.message : (strings.digestSent || 'Digest sent successfully.');
						AIPS.Utilities.showToast(msg, 'success');
						if (response.data && typeof response.data.queue_count !== 'undefined') {
							$('#aips-digest-queue-count').text(response.data.queue_count);
						}
					} else {
						var errMsg = (response && response.data && response.data.message) ? response.data.message : (strings.flushDigestFail || 'Failed to send digest.');
						AIPS.Utilities.showToast(errMsg, 'error');
					}
				},
				error: function() {
					$btn.prop('disabled', false).html(originalHtml);
					AIPS.Utilities.showToast(strings.flushDigestFail || 'Failed to send digest.', 'error');
				}
			});
		},

		/**
		 * Reset all persisted, non-secret settings on the active tab to defaults.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onResetTab: function(e) {
			e.preventDefault();
			var self = this;
			var strings = this.getL10n();
			var $activeTab = $('#aips-settings-form .aips-tab-content:visible').first();
			if (!$activeTab.length) {
				$activeTab = $('#aips-settings-form .aips-tab-content.active').first();
			}
			var tabKey = $activeTab.attr('data-tab-key') || $('#aips_active_tab').val() || 'settings-general';
			var tabLabel = $activeTab.attr('data-tab-label') || tabKey;

			var confirmMsg = (strings.resetTabConfirm || 'Reset all settings in "%s" back to their default values? Secret keys are never reset.').replace('%s', tabLabel);
			if (!window.confirm(confirmMsg)) {
				return;
			}

			var $btn = $(e.currentTarget);
			$btn.prop('disabled', true);

			$.ajax({
				url: aipsAjax.ajaxUrl,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'aips_reset_settings_tab',
					nonce: aipsAjax.nonce,
					tab: tabKey
				}
			}).done(function(response) {
				if (response && response.success) {
					self.setDirty(false);
					var msg = (response.data && response.data.message) ? response.data.message : (strings.resetTabDefaultSuccess || 'Tab settings reset to defaults.');
					AIPS.Utilities.showToast(msg, 'success');
					setTimeout(function() {
						window.location.reload();
					}, 600);
					return;
				}
				var errMsg = (response && response.data && response.data.message) ? response.data.message : (strings.resetTabFail || 'Failed to reset settings.');
				AIPS.Utilities.showToast(errMsg, 'error');
			}).fail(function(xhr) {
				var message = (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message)
					? xhr.responseJSON.data.message
					: (strings.resetTabNetworkError || 'Network error while resetting settings.');
				AIPS.Utilities.showToast(message, 'error');
			}).always(function() {
				$btn.prop('disabled', false);
			});
		},

		/**
		 * Export all non-secret AIPS settings as a downloadable JSON file.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onExportSettings: function(e) {
			e.preventDefault();
			var strings = this.getL10n();
			var $btn = $(e.currentTarget);
			$btn.prop('disabled', true);

			$.ajax({
				url: aipsAjax.ajaxUrl,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'aips_export_settings',
					nonce: aipsAjax.nonce
				}
			}).done(function(response) {
				if (response && response.success && response.data && response.data.payload) {
					var jsonStr = JSON.stringify(response.data.payload, null, 2);
					var blob = new Blob([jsonStr], { type: 'application/json' });
					var url = URL.createObjectURL(blob);
					var a = document.createElement('a');
					a.href = url;
					a.download = response.data.filename || 'aips-settings.json';
					document.body.appendChild(a);
					a.click();
					document.body.removeChild(a);
					URL.revokeObjectURL(url);
					AIPS.Utilities.showToast(strings.exportSuccess || 'Settings exported successfully (secrets excluded).', 'success');
					return;
				}
				AIPS.Utilities.showToast(strings.exportFail || 'Failed to export settings.', 'error');
			}).fail(function(xhr) {
				var message = (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message)
					? xhr.responseJSON.data.message
					: (strings.exportNetworkError || 'Network error while exporting settings.');
				AIPS.Utilities.showToast(message, 'error');
			}).always(function() {
				$btn.prop('disabled', false);
			});
		},

		/**
		 * Import AIPS settings from a user-selected JSON file.
		 *
		 * @param {Event} e File input change event.
		 * @return {void}
		 */
		onImportSettings: function(e) {
			var self = this;
			var strings = this.getL10n();
			var input = e.currentTarget;
			if (!input.files || !input.files.length) {
				return;
			}
			var file = input.files[0];
			var reader = new FileReader();
			reader.onload = function(evt) {
				var text = evt.target && evt.target.result ? String(evt.target.result) : '';
				try {
					var parsed = JSON.parse(text);
					if (!parsed || typeof parsed !== 'object' || !parsed.settings) {
						throw new Error('Missing settings object');
					}
				} catch (err) {
					AIPS.Utilities.showToast(strings.importInvalidJson || 'Invalid JSON file. Please select a valid AIPS settings export.', 'error');
					input.value = '';
					return;
				}

				var importConfirmMsg = (strings.importConfirm || 'Import settings from "%s"? Existing non-secret settings will be overwritten.').replace('%s', file.name);
				if (!window.confirm(importConfirmMsg)) {
					input.value = '';
					return;
				}

				$.ajax({
					url: aipsAjax.ajaxUrl,
					type: 'POST',
					dataType: 'json',
					data: {
						action: 'aips_import_settings',
						nonce: aipsAjax.nonce,
						payload: text
					}
				}).done(function(response) {
					if (response && response.success) {
						self.setDirty(false);
						var msg = (response.data && response.data.message) ? response.data.message : (strings.importSuccess || 'Settings imported successfully.');
						AIPS.Utilities.showToast(msg, 'success');
						setTimeout(function() {
							window.location.reload();
						}, 700);
						return;
					}
					var errMsg = (response && response.data && response.data.message) ? response.data.message : (strings.importFail || 'Failed to import settings.');
					AIPS.Utilities.showToast(errMsg, 'error');
				}).fail(function(xhr) {
					var message = (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message)
						? xhr.responseJSON.data.message
						: (strings.importNetworkError || 'Network error while importing settings.');
					AIPS.Utilities.showToast(message, 'error');
				}).always(function() {
					input.value = '';
				});
			};
			reader.readAsText(file);
		},

		/**
		 * Build an in-memory search index of every setting row across all tabs.
		 *
		 * @return {void}
		 */
		buildSearchIndex: function() {
			var index = [];
			$('#aips-settings-form .aips-tab-content').each(function() {
				var $tab = $(this);
				var tabKey = $tab.attr('data-tab-key') || '';
				var tabLabel = $tab.attr('data-tab-label') || tabKey;

				$tab.find('.aips-settings-section-card').each(function() {
					var $card = $(this);
					var sectionTitle = $card.attr('data-section-title') || $card.find('.aips-settings-card-title').text().trim();

					$card.find('table.form-table > tbody > tr').each(function() {
						var $row = $(this);
						var label = $row.find('th').text().trim();
						var desc = $row.find('td .description').first().text().trim();
						var key = $row.find('th label').attr('for') || $row.find('td :input[id]').first().attr('id') || '';
						if (!label) {
							return;
						}
						index.push({
							tabKey: tabKey,
							tabLabel: tabLabel,
							sectionTitle: sectionTitle,
							label: label,
							description: desc,
							key: key,
							haystack: (label + ' ' + desc + ' ' + sectionTitle + ' ' + tabLabel + ' ' + key).toLowerCase(),
							$row: $row
						});
					});
				});
			});
			this.searchIndex = index;
		},

		/**
		 * Filter settings across all tabs as the user types in the search bar.
		 *
		 * @param {Event} e Input event.
		 * @return {void}
		 */
		onSearchInput: function(e) {
			var query = $(e.currentTarget).val().trim().toLowerCase();
			var $clear = $('#aips-settings-search-clear');
			var $results = $('#aips-settings-search-results');

			$clear.toggleClass('aips-hidden', !query);
			if (!query) {
				$results.addClass('aips-hidden').empty();
				return;
			}

			var terms = query.split(/\s+/).filter(Boolean);
			var matches = this.searchIndex.filter(function(item) {
				return terms.every(function(term) {
					return item.haystack.indexOf(term) !== -1;
				});
			}).slice(0, 15);

			var strings = this.getL10n();
			$results.empty();
			if (!matches.length) {
				$results.append($('<div>', {
					'class': 'aips-settings-search-empty',
					text: strings.noMatchingSettings || 'No matching settings found.'
				}));
			} else {
				matches.forEach(function(item, idx) {
					var $btn = $('<button>', {
						type: 'button',
						'class': 'aips-settings-search-item',
						role: 'option',
						'data-search-idx': idx
					}).data('searchItem', item);

					$btn.append($('<div>', { 'class': 'aips-settings-search-item-title', text: item.label }));
					$btn.append($('<div>', { 'class': 'aips-settings-search-item-meta', text: item.tabLabel + ' → ' + item.sectionTitle }));
					if (item.description) {
						$btn.append($('<div>', { 'class': 'aips-settings-search-item-desc', text: item.description }));
					}
					$results.append($btn);
				});
			}

			$results.removeClass('aips-hidden');
			$('#aips-settings-search-input').attr('aria-expanded', 'true');
		},

		/**
		 * Support ArrowDown/ArrowUp/Enter/Escape keyboard navigation in search results.
		 *
		 * @param {Event} e Keydown event.
		 * @return {void}
		 */
		onSearchKeyDown: function(e) {
			var $results = $('#aips-settings-search-results');
			if ($results.hasClass('aips-hidden')) {
				return;
			}
			var $items = $results.find('.aips-settings-search-item');
			if (e.key === 'Escape') {
				e.preventDefault();
				this.clearSearch();
				$('#aips-settings-search-input').focus();
				return;
			}
			if (!$items.length) {
				return;
			}
			var $focused = $items.filter(':focus');
			var idx = $focused.length ? $items.index($focused) : -1;
			if (e.key === 'ArrowDown') {
				e.preventDefault();
				$items.eq((idx + 1) % $items.length).focus();
			} else if (e.key === 'ArrowUp') {
				e.preventDefault();
				$items.eq(idx <= 0 ? $items.length - 1 : idx - 1).focus();
			} else if (e.key === 'Enter' && idx === -1) {
				e.preventDefault();
				$items.first().trigger('click');
			}
		},

		/**
		 * Jump to the selected setting row from the cross-tab search dropdown.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onSearchResultClick: function(e) {
			e.preventDefault();
			var item = $(e.currentTarget).data('searchItem');
			if (!item) {
				return;
			}

			var targetTab = this.normalizeTabId(item.tabKey || '');
			var activeTab = String($('#aips_active_tab').val() || $('#aips-settings-form .aips-tab-content.active').first().attr('data-tab-key') || '');
			var $targetPanel = $('#aips-settings-form').find('#' + targetTab + '-tab, #' + targetTab).filter('.aips-tab-content').first();
			if (targetTab && (targetTab !== activeTab || ($targetPanel.length && !$targetPanel.hasClass('active')))) {
				if (!this.switchToTab(targetTab)) {
					return;
				}
			}

			this.clearSearch();

			if (item.$row && item.$row.length) {
				if (!item.$row.hasClass('aips-dep-hidden') && item.$row.is(':hidden')) {
					item.$row.show();
				}
				setTimeout(function() {
					var el = item.$row.get(0);
					if (el && typeof el.scrollIntoView === 'function') {
						el.scrollIntoView({ behavior: 'smooth', block: 'center' });
					}
					item.$row.removeClass('aips-setting-highlight');
					if (el) {
						void el.offsetWidth;
					}
					item.$row.addClass('aips-setting-highlight');
				}, 80);
			}
		},

		/**
		 * Clear the settings search input and hide the results dropdown.
		 *
		 * @return {void}
		 */
		clearSearch: function() {
			$('#aips-settings-search-input').val('').attr('aria-expanded', 'false');
			$('#aips-settings-search-clear').addClass('aips-hidden');
			$('#aips-settings-search-results').addClass('aips-hidden').empty();
		},

		/**
		 * Hide search results when clicking outside the search bar.
		 *
		 * @param {Event} e Document click event.
		 * @return {void}
		 */
		onDocumentClickForSearch: function(e) {
			if (!$(e.target).closest('.aips-settings-search-bar').length) {
				$('#aips-settings-search-results').addClass('aips-hidden');
				$('#aips-settings-search-input').attr('aria-expanded', 'false');
			}
		},

		/**
		 * Sync a model selector dropdown with its companion custom text input.
		 *
		 * @param {Event} e Change event.
		 * @return {void}
		 */
		onModelSelectChange: function(e) {
			var $select = $(e.currentTarget);
			var targetId = $select.attr('data-aips-model-target');
			if (!targetId) {
				return;
			}
			var $input = $('#' + targetId);
			var val = String($select.val() || '');
			if (val === '__custom__') {
				$input.show().focus();
				this.setDirty(true);
			} else {
				var prevVal = String($input.val() || '');
				$input.val(val).hide().trigger('change');
				if (prevVal !== val) {
					this.setDirty(true);
				}
			}
		},

		/**
		 * Refresh the cached WordPress AI Client model catalog via AJAX.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onRefreshAiModels: function(e) {
			e.preventDefault();
			var strings = this.getL10n();
			var $btn = $(e.currentTarget);
			var $wrap = $btn.closest('.aips-setting-control, td');
			var $spinner = $wrap.find('.spinner');
			var $result = $('#aips-refresh-models-result');

			$btn.prop('disabled', true);
			$spinner.addClass('is-active');
			$result.text('');

			$.post((window.aipsAjax && aipsAjax.ajaxUrl) ? aipsAjax.ajaxUrl : ajaxurl, {
				action: 'aips_refresh_ai_models',
				nonce: (window.aipsAjax && aipsAjax.nonce) ? aipsAjax.nonce : ''
			}).done(function(response) {
				if (response && response.success && response.data && (response.data.groups || response.data.connectorGroups)) {
					var groups = response.data.groups || {};
					var allConnectorGroups = response.data.connectorGroups || groups;
					$('.aips-model-select').each(function() {
						var $select = $(this);
						var targetId = $select.attr('data-aips-model-target');
						var modelType = $select.attr('data-model-type') || 'text';
						var connectorId = String($select.attr('data-connector-id') || '');
						var $input = targetId ? $('#' + targetId) : $();
						var currentVal = $input.length ? String($input.val() || '') : '';
						var $defaultOpt = $select.find('option[value=""]').first().clone();
						var $customOpt = $select.find('option[value="__custom__"]').first().clone();
						$defaultOpt.prop('selected', false).removeAttr('selected');
						$customOpt.prop('selected', false).removeAttr('selected');

						$select.empty().append($defaultOpt);
						var matched = (currentVal === '');

						if (connectorId) {
							var typeGroups = (allConnectorGroups && allConnectorGroups[modelType]) ? allConnectorGroups[modelType] : {};
							var connectorGroup = typeGroups[connectorId] || {};
							$.each(connectorGroup.models || {}, function(modelId, modelLabel) {
								var $opt = $('<option>').val(modelId).text(modelLabel);
								if (modelId === currentVal) {
									$opt.prop('selected', true);
									matched = true;
								}
								$select.append($opt);
							});
						} else {
							var connectorGroups = (groups && groups[modelType]) ? groups[modelType] : {};
							$.each(connectorGroups, function(cId, group) {
								var $optgroup = $('<optgroup>').attr('label', group.label || cId).attr('data-connector-id', cId);
								$.each(group.models || {}, function(modelId, modelLabel) {
									var $opt = $('<option>').val(modelId).text(modelLabel);
									if (modelId === currentVal) {
										$opt.prop('selected', true);
										matched = true;
									}
									$optgroup.append($opt);
								});
								$select.append($optgroup);
							});
						}

						if (!matched && currentVal !== '') {
							$customOpt.prop('selected', true);
						}
						$select.append($customOpt);
						$select.val(matched ? currentVal : '__custom__');
						$input.val(currentVal).toggle(!matched && currentVal !== '');
					});
					$result.text(strings.modelsRefreshed || 'Models refreshed.');
				} else {
					$result.text(strings.modelsRefreshError || 'Failed to refresh models.');
				}
			}).fail(function() {
				$result.text(strings.modelsRefreshError || 'Failed to refresh models.');
			}).always(function() {
				$btn.prop('disabled', false);
				$spinner.removeClass('is-active');
			});
		}
	};

	$(document).ready(function() {
		if ($('#aips-settings-tab-nav').length || $('#aips-settings-form').length) {
			AIPS.Settings.init();
		}

		if (typeof AIPS.AIAssistance !== 'undefined') {
			AIPS.AIAssistance.init({ formContext: 'content_strategy' });
		}
	});

})(jQuery);

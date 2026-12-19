/**
 * Monetization tab, "Ads" view: manage Ad-Slot Profiles and their Ad Sets.
 *
 * Markup lives in templates/admin/partials/monetization-ad-config.php. The
 * view is lazy-loaded the first time the Monetization sub-nav fires
 * `aips:monetization:view` with "ad-config". All requests go to
 * AIPS_Ad_Config_Controller (aips_ad_profiles_list, aips_ad_profile_save,
 * aips_ad_profile_delete, aips_ad_sets_list, aips_ad_set_save,
 * aips_ad_set_delete).
 *
 * AIPS.AdsTxt drives the ads.txt card in the same view through
 * AIPS_Ads_Txt_Controller (aips_ads_txt_get, aips_ads_txt_validate,
 * aips_ads_txt_save).
 *
 * The per-row "Stats" button (.aips-ad-set-stats-btn) is rendered here but
 * wired up by the ad analytics script.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */
(function($) {
	'use strict';

	window.AIPS = window.AIPS || {};
	var AIPS = window.AIPS;
	var l10n = window.aipsAdConfigL10n || {};

	AIPS.AdConfig = {
		/** @type {boolean} Whether the profile list has been requested once. */
		loaded: false,

		/** @type {Array<Object>} Profiles from the last list request. */
		profiles: [],

		/** @type {Array<Object>} Ad sets of the selected profile. */
		sets: [],

		/** @type {number} Profile whose ad sets are shown (0 = none). */
		currentProfileId: 0,

		/** @type {Object|null} Reused wp.media frame. */
		mediaFrame: null,

		/** @type {number|null} Debounce timer for the HTML preview. */
		previewTimer: null,

		/**
		 * Bootstrap the module when the Ads view is on the page.
		 *
		 * @return {void}
		 */
		init: function() {
			if (!$('#aips-adcfg-view').length) {
				return;
			}
			this.bindEvents();

			if (!$('#aips-adcfg-view').hasClass('aips-is-hidden')) {
				this.ensureLoaded();
			}
		},

		/**
		 * Register delegated event listeners.
		 *
		 * @return {void}
		 */
		bindEvents: function() {
			$(document).on('aips:monetization:view', this.onViewChange.bind(this));

			$(document).on('click', '#aips-adcfg-add-profile-btn, .aips-adcfg-add-profile-trigger', this.onAddProfile.bind(this));
			$(document).on('click', '.aips-adcfg-edit-profile-btn', this.onEditProfile.bind(this));
			$(document).on('click', '.aips-adcfg-delete-profile-btn', this.onDeleteProfile.bind(this));
			$(document).on('click', '.aips-adcfg-sets-btn', this.onShowSets.bind(this));
			$(document).on('click', '#aips-adcfg-profiles-retry-btn', this.loadProfiles.bind(this));
			$(document).on('click', '#aips-adcfg-profile-save-btn', this.onSaveProfile.bind(this));
			$(document).on('submit', '#aips-adcfg-profile-form', this.onSaveProfile.bind(this));
			$(document).on('change', '#aips-adcfg-profile-placement', this.onPlacementChange.bind(this));
			$(document).on('click', '#aips-adcfg-days-clear-btn', this.onClearDays.bind(this));

			$(document).on('click', '#aips-adcfg-add-set-btn, .aips-adcfg-add-set-trigger', this.onAddSet.bind(this));
			$(document).on('click', '.aips-adcfg-edit-set-btn', this.onEditSet.bind(this));
			$(document).on('click', '.aips-adcfg-delete-set-btn', this.onDeleteSet.bind(this));
			$(document).on('click', '#aips-adcfg-close-sets-btn', this.onCloseSets.bind(this));
			$(document).on('click', '#aips-adcfg-sets-retry-btn', this.loadSets.bind(this));
			$(document).on('click', '#aips-adcfg-set-save-btn', this.onSaveSet.bind(this));
			$(document).on('submit', '#aips-adcfg-set-form', this.onSaveSet.bind(this));
			$(document).on('change', 'input[name="aips-adcfg-set-type"]', this.onTypeChange.bind(this));
			$(document).on('input', '#aips-adcfg-set-html', this.onHtmlInput.bind(this));
			$(document).on('click', '#aips-adcfg-set-image-btn', this.onChooseImage.bind(this));
			$(document).on('click', '#aips-adcfg-set-image-clear-btn', this.onClearImage.bind(this));

			$(document).on('click', '.aips-adcfg-copy-btn', this.onCopy.bind(this));
			$(document).on('click', '.aips-adcfg-modal-dismiss', this.onDismissModal.bind(this));
			$(document).on('keydown', this.onKeydown.bind(this));
		},

		// ------------------------------------------------------------------
		// Helpers
		// ------------------------------------------------------------------

		/**
		 * POST an action to admin-ajax with the plugin nonce.
		 *
		 * @param {string} action AJAX action.
		 * @param {Object} data   Extra fields.
		 * @return {jqXHR}
		 */
		request: function(action, data) {
			return $.post(l10n.ajaxUrl || window.ajaxurl, $.extend({ action: action, nonce: l10n.nonce }, data || {}));
		},

		/**
		 * Message from a failed AJAX response, or a fallback.
		 *
		 * @param {Object}  response JSON response.
		 * @param {string}  fallback Fallback message.
		 * @return {string}
		 */
		errorMessage: function(response, fallback) {
			return (response && response.data && response.data.message) ? response.data.message : (fallback || l10n.requestFailed);
		},

		/**
		 * Replace %s / %d / %1$s style placeholders in order.
		 *
		 * @param {string} format Format string.
		 * @return {string}
		 */
		format: function(format) {
			var args = Array.prototype.slice.call(arguments, 1);
			var index = 0;
			return String(format || '').replace(/%(?:(\d+)\$)?[sd]/g, function(match, position) {
				var value = position ? args[parseInt(position, 10) - 1] : args[index++];
				return value === undefined ? '' : String(value);
			});
		},

		/**
		 * Integer value of a field, or null when it is not a whole number
		 * inside the field's min/max.
		 *
		 * @param {string} selector Input selector.
		 * @return {number|null}
		 */
		readInt: function(selector) {
			var $input = $(selector);
			var raw = String($input.val() || '').trim();
			if (!/^\d+$/.test(raw)) {
				return null;
			}
			var value = parseInt(raw, 10);
			var min = $input.attr('min') !== undefined ? parseInt($input.attr('min'), 10) : null;
			var max = $input.attr('max') !== undefined ? parseInt($input.attr('max'), 10) : null;
			if ((min !== null && value < min) || (max !== null && value > max)) {
				return null;
			}
			return value;
		},

		/**
		 * Show a validation warning and focus the offending field.
		 *
		 * @param {string} message  Message.
		 * @param {string} selector Field selector.
		 * @return {void}
		 */
		invalid: function(message, selector) {
			AIPS.Utilities.showToast(message, 'warning');
			$(selector).trigger('focus');
		},

		/**
		 * Whether a DB flag value is on.
		 *
		 * @param {*} value Value from a row.
		 * @return {boolean}
		 */
		isOn: function(value) {
			return value === true || value === 1 || value === '1';
		},

		/**
		 * Show one modal; hide is done with the aips-is-hidden class.
		 *
		 * admin.js hides .aips-modal with inline display:none when a
		 * .aips-modal-close is clicked, so also call show().
		 *
		 * @param {string} selector Modal selector.
		 * @return {void}
		 */
		openModal: function(selector) {
			$(selector).removeClass('aips-is-hidden').show();
		},

		/**
		 * Hide the ad configuration modals.
		 *
		 * @return {void}
		 */
		closeModals: function() {
			$('.aips-adcfg-modal').addClass('aips-is-hidden');
		},

		/**
		 * Find a cached profile by ID.
		 *
		 * @param {number} id Profile ID.
		 * @return {Object|null}
		 */
		findProfile: function(id) {
			for (var i = 0; i < this.profiles.length; i++) {
				if (parseInt(this.profiles[i].id, 10) === id) {
					return this.profiles[i];
				}
			}
			return null;
		},

		/**
		 * Find a cached ad set by ID.
		 *
		 * @param {number} id Ad set ID.
		 * @return {Object|null}
		 */
		findSet: function(id) {
			for (var i = 0; i < this.sets.length; i++) {
				if (parseInt(this.sets[i].id, 10) === id) {
					return this.sets[i];
				}
			}
			return null;
		},

		// ------------------------------------------------------------------
		// View lifecycle
		// ------------------------------------------------------------------

		/**
		 * Lazy-load when the Ads sub-view is opened.
		 *
		 * @param {Event}  e    Custom event.
		 * @param {string} view Sub-view key.
		 * @return {void}
		 */
		onViewChange: function(e, view) {
			if (view === 'ad-config') {
				this.ensureLoaded();
			}
		},

		/**
		 * Load the profile list once.
		 *
		 * @return {void}
		 */
		ensureLoaded: function() {
			if (this.loaded) {
				return;
			}
			this.loaded = true;
			this.loadProfiles();
		},

		/**
		 * Toggle loading / error / table / empty states of a list.
		 *
		 * @param {string} prefix List prefix ("profiles" or "sets").
		 * @param {string} state  loading | error | table | empty.
		 * @return {void}
		 */
		setListState: function(prefix, state) {
			$('#aips-adcfg-' + prefix + '-loading').toggleClass('aips-is-hidden', state !== 'loading');
			$('#aips-adcfg-' + prefix + '-error').toggleClass('aips-is-hidden', state !== 'error');
			$('#aips-adcfg-' + prefix + '-table').toggleClass('aips-is-hidden', state !== 'table');
			$('#aips-adcfg-' + prefix + '-empty').toggleClass('aips-is-hidden', state !== 'empty');
		},

		// ------------------------------------------------------------------
		// Profiles
		// ------------------------------------------------------------------

		/**
		 * Fetch and render the profile list.
		 *
		 * @return {void}
		 */
		loadProfiles: function() {
			var self = this;
			this.setListState('profiles', 'loading');

			this.request('aips_ad_profiles_list').done(function(response) {
				if (!response || !response.success) {
					$('#aips-adcfg-profiles-error-text').text(self.errorMessage(response, l10n.loadProfilesFailed));
					self.setListState('profiles', 'error');
					return;
				}
				self.profiles = (response.data && response.data.profiles) ? response.data.profiles : [];
				self.renderProfiles();
			}).fail(function() {
				$('#aips-adcfg-profiles-error-text').text(l10n.loadProfilesFailed);
				self.setListState('profiles', 'error');
			});
		},

		/**
		 * Render the cached profiles.
		 *
		 * @return {void}
		 */
		renderProfiles: function() {
			var self = this;
			var $tbody = $('#aips-adcfg-profiles-tbody').empty();

			if (!this.profiles.length) {
				this.setListState('profiles', 'empty');
				this.hideSets();
				return;
			}

			this.profiles.forEach(function(profile) {
				var id = parseInt(profile.id, 10);
				var active = self.isOn(profile.is_active);
				var selected = id === self.currentProfileId;
				$tbody.append(AIPS.Templates.render('aips-tmpl-adcfg-profile-row', {
					id: id,
					name: profile.name,
					slug: profile.slug,
					row_class: selected ? 'is-selected' : '',
					selected: selected ? 'true' : 'false',
					placement_label: self.placementLabel(profile.placement_position),
					rules: self.describeRules(profile),
					status_class: active ? 'aips-badge-success' : 'aips-badge-neutral',
					status_label: active ? l10n.active : l10n.inactive,
					sets_label: l10n.adSets,
					edit_label: self.format(l10n.editProfileLabel, profile.name),
					delete_label: self.format(l10n.deleteProfileLabel, profile.name)
				}));
			});

			this.setListState('profiles', 'table');

			if (this.currentProfileId) {
				var current = this.findProfile(this.currentProfileId);
				if (current) {
					$('#aips-adcfg-sets-profile-name').text(current.name);
				} else {
					this.hideSets();
				}
			}
		},

		/**
		 * Human label for a placement position.
		 *
		 * @param {string} position Stored placement_position.
		 * @return {string}
		 */
		placementLabel: function(position) {
			var labels = l10n.placements || {};
			return labels[position] || position || '';
		},

		/**
		 * One-line summary of a profile's rules.
		 *
		 * @param {Object} profile Profile row.
		 * @return {string}
		 */
		describeRules: function(profile) {
			var parts = [];
			var maxPerSet = parseInt(profile.max_per_set, 10) || 0;

			if (profile.placement_position === 'after_paragraphs' || !profile.placement_position) {
				parts.push(this.format(l10n.ruleInterval, parseInt(profile.paragraph_interval, 10) || 1, parseInt(profile.max_ads_per_post, 10) || 1));
			}
			if ((parseInt(profile.min_post_chars, 10) || 0) > 0) {
				parts.push(this.format(l10n.ruleMinChars, parseInt(profile.min_post_chars, 10)));
			}
			parts.push(profile.allowed_days_of_month ? this.format(l10n.ruleDays, String(profile.allowed_days_of_month).split(',').join(', ')) : l10n.ruleAnyDay);
			parts.push(this.format(l10n.ruleRotation, maxPerSet > 0 ? maxPerSet : l10n.unlimited, parseInt(profile.repeat_spacing, 10) || 0));

			return parts.join(' \u00b7 ');
		},

		/**
		 * Open the profile modal for a new profile.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onAddProfile: function(e) {
			e.preventDefault();
			this.fillProfileForm(null);
			this.openModal('#aips-adcfg-profile-modal');
			$('#aips-adcfg-profile-name').trigger('focus');
		},

		/**
		 * Open the profile modal for an existing profile.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onEditProfile: function(e) {
			e.preventDefault();
			var profile = this.findProfile(parseInt($(e.currentTarget).data('profile-id'), 10));
			if (!profile) {
				return;
			}
			this.fillProfileForm(profile);
			this.openModal('#aips-adcfg-profile-modal');
		},

		/**
		 * Fill the profile form from a row, or with defaults.
		 *
		 * @param {Object|null} profile Profile row.
		 * @return {void}
		 */
		fillProfileForm: function(profile) {
			var p = profile || {};
			var self = this;
			var pick = function(key, fallback) {
				return (p[key] !== undefined && p[key] !== null && p[key] !== '') ? p[key] : fallback;
			};

			$('#aips-adcfg-profile-modal-title').text(profile ? l10n.editProfile : l10n.addProfile);
			$('#aips-adcfg-profile-id').val(profile ? p.id : '');
			$('#aips-adcfg-profile-name').val(pick('name', ''));
			$('#aips-adcfg-profile-slug').val(pick('slug', ''));
			$('#aips-adcfg-profile-active').prop('checked', profile ? self.isOn(p.is_active) : true);
			$('#aips-adcfg-profile-placement').val(pick('placement_position', 'after_paragraphs'));
			$('#aips-adcfg-profile-interval').val(pick('paragraph_interval', 3));
			$('#aips-adcfg-profile-max-ads').val(pick('max_ads_per_post', 3));
			$('#aips-adcfg-profile-min-before').val(pick('min_paragraphs_before_first', 2));
			$('#aips-adcfg-profile-avoid-end').prop('checked', profile ? self.isOn(p.avoid_post_end) : true);
			$('#aips-adcfg-profile-avoid-adjacent').prop('checked', profile ? self.isOn(p.avoid_adjacent_monetization) : true);
			$('#aips-adcfg-profile-max-per-set').val(pick('max_per_set', 1));
			$('#aips-adcfg-profile-repeat-spacing').val(pick('repeat_spacing', 1));
			$('#aips-adcfg-profile-min-chars').val(pick('min_post_chars', 500));

			var days = String(pick('allowed_days_of_month', '')).split(',').map(function(day) {
				return String(parseInt(day, 10));
			});
			$('.aips-adcfg-day-cb').each(function() {
				$(this).prop('checked', days.indexOf($(this).val()) !== -1);
			});

			if (!$('#aips-adcfg-profile-placement').val()) {
				$('#aips-adcfg-profile-placement').val('after_paragraphs');
			}
			this.onPlacementChange();
		},

		/**
		 * Show the paragraph fields only for "every few paragraphs".
		 *
		 * @return {void}
		 */
		onPlacementChange: function() {
			var everyFew = $('#aips-adcfg-profile-placement').val() === 'after_paragraphs';
			$('.aips-adcfg-after-paragraphs-only').toggleClass('aips-is-hidden', !everyFew);
		},

		/**
		 * Untick every day-of-month box.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onClearDays: function(e) {
			e.preventDefault();
			$('.aips-adcfg-day-cb').prop('checked', false);
		},

		/**
		 * Validate the profile form and build the request payload.
		 *
		 * @return {Object|null} Payload, or null when invalid.
		 */
		collectProfile: function() {
			var name = String($('#aips-adcfg-profile-name').val() || '').trim();
			if (!name) {
				this.invalid(l10n.profileNameRequired, '#aips-adcfg-profile-name');
				return null;
			}

			var placement = $('#aips-adcfg-profile-placement').val() || 'after_paragraphs';
			var everyFew = placement === 'after_paragraphs';
			var numbers = {
				max_per_set: '#aips-adcfg-profile-max-per-set',
				repeat_spacing: '#aips-adcfg-profile-repeat-spacing',
				min_post_chars: '#aips-adcfg-profile-min-chars'
			};
			var defaults = {
				paragraph_interval: 3,
				max_ads_per_post: 3,
				min_paragraphs_before_first: 2
			};
			var payload = {
				id: $('#aips-adcfg-profile-id').val() || 0,
				name: name,
				slug: String($('#aips-adcfg-profile-slug').val() || '').trim(),
				is_active: $('#aips-adcfg-profile-active').is(':checked') ? 1 : 0,
				placement_position: placement,
				avoid_post_end: $('#aips-adcfg-profile-avoid-end').is(':checked') ? 1 : 0,
				avoid_adjacent_monetization: $('#aips-adcfg-profile-avoid-adjacent').is(':checked') ? 1 : 0
			};

			if (everyFew) {
				numbers.paragraph_interval = '#aips-adcfg-profile-interval';
				numbers.max_ads_per_post = '#aips-adcfg-profile-max-ads';
				numbers.min_paragraphs_before_first = '#aips-adcfg-profile-min-before';
			} else {
				payload.paragraph_interval = this.readInt('#aips-adcfg-profile-interval') || defaults.paragraph_interval;
				payload.max_ads_per_post = this.readInt('#aips-adcfg-profile-max-ads') || defaults.max_ads_per_post;
				payload.min_paragraphs_before_first = this.readInt('#aips-adcfg-profile-min-before');
				if (payload.min_paragraphs_before_first === null) {
					payload.min_paragraphs_before_first = defaults.min_paragraphs_before_first;
				}
			}

			for (var key in numbers) {
				if (!Object.prototype.hasOwnProperty.call(numbers, key)) {
					continue;
				}
				var value = this.readInt(numbers[key]);
				if (value === null) {
					var $field = $(numbers[key]);
					var label = $('label[for="' + $field.attr('id') + '"]').text();
					this.invalid(this.format(l10n.numberOutOfRange, label, $field.attr('min'), $field.attr('max')), numbers[key]);
					return null;
				}
				payload[key] = value;
			}

			var days = [];
			$('.aips-adcfg-day-cb:checked').each(function() {
				days.push(parseInt($(this).val(), 10));
			});
			// Ticking every day is the same as no restriction.
			payload.allowed_days_of_month = days.length === 31 ? '' : days.join(',');

			return payload;
		},

		/**
		 * Save the profile form.
		 *
		 * @param {Event} e Click or submit event.
		 * @return {void}
		 */
		onSaveProfile: function(e) {
			e.preventDefault();
			var $btn = $('#aips-adcfg-profile-save-btn');
			if ($btn.data('aips-in-flight') || $btn.prop('disabled')) {
				return;
			}
			var self = this;
			var payload = this.collectProfile();
			if (!payload) {
				return;
			}

			var req = this.request('aips_ad_profile_save', payload).done(function(response) {
				if (!response || !response.success) {
					AIPS.Utilities.showToast(self.errorMessage(response, l10n.saveFailed), 'error');
					return;
				}
				AIPS.Utilities.showToast(response.data.message || l10n.profileSaved, 'success');
				self.closeModals();
				self.loadProfiles();
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.saveFailed, 'error');
			});

			AIPS.Utilities.withLock($btn, req, { loadingText: l10n.saving });
		},

		/**
		 * Confirm and delete a profile (with its ad sets and tracked links).
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onDeleteProfile: function(e) {
			e.preventDefault();
			var self = this;
			var $btn = $(e.currentTarget);
			var id = parseInt($btn.data('profile-id'), 10);
			var profile = this.findProfile(id);
			if (!profile) {
				return;
			}

			AIPS.Utilities.confirm(
				this.format(l10n.confirmDeleteProfile, profile.name),
				l10n.confirmDeleteProfileTitle,
				[
					{ label: l10n.cancel, className: 'aips-btn aips-btn-secondary' },
					{ label: l10n.deleteProfile, className: 'aips-btn aips-btn-danger', action: function() {
						self.deleteProfile(id, $btn);
					} }
				]
			);
		},

		/**
		 * Delete a profile after confirmation.
		 *
		 * @param {number} id   Profile ID.
		 * @param {jQuery} $btn Delete button.
		 * @return {void}
		 */
		deleteProfile: function(id, $btn) {
			var self = this;
			var req = this.request('aips_ad_profile_delete', { id: id }).done(function(response) {
				if (!response || !response.success) {
					AIPS.Utilities.showToast(self.errorMessage(response, l10n.deleteFailed), 'error');
					return;
				}
				AIPS.Utilities.showToast(response.data.message || l10n.profileDeleted, 'success');
				if (self.currentProfileId === id) {
					self.hideSets();
				}
				self.loadProfiles();
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.deleteFailed, 'error');
			});

			AIPS.Utilities.withLock($btn, req);
		},

		// ------------------------------------------------------------------
		// Ad sets
		// ------------------------------------------------------------------

		/**
		 * Show the ad sets of the clicked profile.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onShowSets: function(e) {
			e.preventDefault();
			var id = parseInt($(e.currentTarget).data('profile-id'), 10);
			var profile = this.findProfile(id);
			if (!profile) {
				return;
			}

			this.currentProfileId = id;
			this.sets = [];
			$('.aips-adcfg-profile-row').removeClass('is-selected');
			$('.aips-adcfg-sets-btn').attr('aria-pressed', 'false');
			$('.aips-adcfg-profile-row[data-profile-id="' + id + '"]').addClass('is-selected');
			$(e.currentTarget).attr('aria-pressed', 'true');

			$('#aips-adcfg-sets-profile-name').text(profile.name);
			$('#aips-adcfg-sets-panel').attr('data-profile-id', id).removeClass('aips-is-hidden');
			this.loadSets();

			var panel = document.getElementById('aips-adcfg-sets-panel');
			if (panel && panel.scrollIntoView) {
				panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
			}
		},

		/**
		 * Close the ad sets panel.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onCloseSets: function(e) {
			e.preventDefault();
			this.hideSets();
		},

		/**
		 * Hide the ad sets panel and clear the selection.
		 *
		 * @return {void}
		 */
		hideSets: function() {
			this.currentProfileId = 0;
			this.sets = [];
			$('#aips-adcfg-sets-panel').addClass('aips-is-hidden').attr('data-profile-id', '');
			$('#aips-adcfg-sets-tbody').empty();
			$('.aips-adcfg-profile-row').removeClass('is-selected');
			$('.aips-adcfg-sets-btn').attr('aria-pressed', 'false');
		},

		/**
		 * Fetch and render the selected profile's ad sets.
		 *
		 * @return {void}
		 */
		loadSets: function() {
			var self = this;
			var profileId = this.currentProfileId;
			if (!profileId) {
				return;
			}
			this.setListState('sets', 'loading');

			this.request('aips_ad_sets_list', { profile_id: profileId }).done(function(response) {
				if (profileId !== self.currentProfileId) {
					return; // Another profile was selected meanwhile.
				}
				if (!response || !response.success) {
					$('#aips-adcfg-sets-error-text').text(self.errorMessage(response, l10n.loadSetsFailed));
					self.setListState('sets', 'error');
					return;
				}
				self.sets = (response.data && response.data.ad_sets) ? response.data.ad_sets : [];
				self.renderSets();
			}).fail(function() {
				if (profileId !== self.currentProfileId) {
					return;
				}
				$('#aips-adcfg-sets-error-text').text(l10n.loadSetsFailed);
				self.setListState('sets', 'error');
			});
		},

		/**
		 * Render the cached ad sets.
		 *
		 * @return {void}
		 */
		renderSets: function() {
			var self = this;
			var $tbody = $('#aips-adcfg-sets-tbody').empty();

			if (!this.sets.length) {
				this.setListState('sets', 'empty');
				return;
			}

			this.sets.forEach(function(set) {
				var id = parseInt(set.id, 10);
				var active = self.isOn(set.is_active);
				var isImage = set.ad_type === 'image';
				var $row = $($.trim(AIPS.Templates.render('aips-tmpl-adcfg-set-row', {
					id: id,
					name: set.name,
					summary: isImage ? (set.target_url || l10n.noDestination) : self.format(l10n.htmlChars, String(set.html_content || '').length),
					type_label: isImage ? l10n.typeImage : l10n.typeHtml,
					weight: parseInt(set.weight, 10) || 1,
					status_class: active ? 'aips-badge-success' : 'aips-badge-neutral',
					status_label: active ? l10n.active : l10n.inactive,
					stats_label: l10n.stats,
					edit_label: self.format(l10n.editSetLabel, set.name),
					delete_label: self.format(l10n.deleteSetLabel, set.name)
				})));
				$row.find('.aips-adcfg-tracked-cell').html(self.trackedCell(set));
				$tbody.append($row);
			});

			this.setListState('sets', 'table');
		},

		/**
		 * HTML for the "Tracked Link" cell of an ad set.
		 *
		 * @param {Object} set Ad set row.
		 * @return {string}
		 */
		trackedCell: function(set) {
			if (set.ad_type !== 'image') {
				return AIPS.Templates.render('aips-tmpl-adcfg-muted', { text: l10n.trackedNotApplicable });
			}
			if (set.tracked_url) {
				return AIPS.Templates.render('aips-tmpl-adcfg-tracked-link', {
					url: set.tracked_url,
					target_url: set.target_url || '',
					copy_label: l10n.copyLink
				});
			}

			var reason = l10n.trackedMissing;
			if (!set.target_url) {
				reason = l10n.trackedNoDestination;
			} else if (!this.isOn(set.is_active)) {
				reason = l10n.trackedInactive;
			}
			return AIPS.Templates.render('aips-tmpl-adcfg-muted', { text: reason });
		},

		/**
		 * Open the ad set modal for a new ad set.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onAddSet: function(e) {
			e.preventDefault();
			if (!this.currentProfileId) {
				return;
			}
			this.fillSetForm(null);
			this.openModal('#aips-adcfg-set-modal');
			$('#aips-adcfg-set-name').trigger('focus');
		},

		/**
		 * Open the ad set modal for an existing ad set.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onEditSet: function(e) {
			e.preventDefault();
			var set = this.findSet(parseInt($(e.currentTarget).data('ad-set-id'), 10));
			if (!set) {
				return;
			}
			this.fillSetForm(set);
			this.openModal('#aips-adcfg-set-modal');
		},

		/**
		 * Fill the ad set form from a row, or with defaults.
		 *
		 * @param {Object|null} set Ad set row.
		 * @return {void}
		 */
		fillSetForm: function(set) {
			var s = set || {};
			var type = s.ad_type === 'image' ? 'image' : 'html';

			$('#aips-adcfg-set-modal-title').text(set ? l10n.editSet : l10n.addSet);
			$('#aips-adcfg-set-id').val(set ? s.id : '');
			$('#aips-adcfg-set-name').val(s.name || '');
			$('input[name="aips-adcfg-set-type"][value="' + type + '"]').prop('checked', true);
			$('#aips-adcfg-set-html').val(s.html_content || '');
			$('#aips-adcfg-set-image-id').val(parseInt(s.image_id, 10) || '');
			$('#aips-adcfg-set-image-url').val(s.image_url || '');
			$('#aips-adcfg-set-target-url').val(s.target_url || '');
			$('#aips-adcfg-set-weight').val(parseInt(s.weight, 10) || 1);
			$('#aips-adcfg-set-active').prop('checked', set ? this.isOn(s.is_active) : true);
			$('#aips-adcfg-set-tracked-url').val(s.tracked_url || '');
			$('.aips-adcfg-tracked-row').toggleClass('aips-is-hidden', !s.tracked_url);

			this.onTypeChange();
		},

		/**
		 * Show the fields of the chosen ad type and refresh the preview.
		 *
		 * @return {void}
		 */
		onTypeChange: function() {
			var isImage = this.currentType() === 'image';
			$('.aips-adcfg-type-html').toggleClass('aips-is-hidden', isImage);
			$('.aips-adcfg-type-image').toggleClass('aips-is-hidden', !isImage);
			$('.aips-adcfg-tracked-row').toggleClass('aips-is-hidden', !isImage || !$('#aips-adcfg-set-tracked-url').val());
			this.updatePreview();
		},

		/**
		 * Selected ad type.
		 *
		 * @return {string} "html" or "image".
		 */
		currentType: function() {
			return $('input[name="aips-adcfg-set-type"]:checked').val() === 'image' ? 'image' : 'html';
		},

		/**
		 * Debounce the HTML preview while typing.
		 *
		 * @return {void}
		 */
		onHtmlInput: function() {
			var self = this;
			clearTimeout(this.previewTimer);
			this.previewTimer = setTimeout(function() {
				self.updatePreview();
			}, 300);
		},

		/**
		 * Render the creative preview. HTML goes into a sandboxed iframe
		 * (no scripts, no same-origin access); images into an <img>.
		 *
		 * @return {void}
		 */
		updatePreview: function() {
			var $frame = $('#aips-adcfg-set-preview-frame');
			var $img = $('#aips-adcfg-set-preview-img');
			var $empty = $('#aips-adcfg-set-preview-empty');
			var html = String($('#aips-adcfg-set-html').val() || '');
			var imageUrl = AIPS.Utilities.sanitizeUrl ? AIPS.Utilities.sanitizeUrl($('#aips-adcfg-set-image-url').val() || '') : '';

			$frame.addClass('aips-is-hidden');
			$img.addClass('aips-is-hidden');
			$empty.removeClass('aips-is-hidden');

			if (this.currentType() === 'image') {
				$frame.attr('srcdoc', '');
				if (imageUrl) {
					$img.attr({ src: imageUrl, alt: $('#aips-adcfg-set-name').val() || '' }).removeClass('aips-is-hidden');
					$empty.addClass('aips-is-hidden');
				} else {
					$img.removeAttr('src');
				}
				return;
			}

			$img.removeAttr('src');
			if (html.trim()) {
				$frame.attr('srcdoc', html).removeClass('aips-is-hidden');
				$empty.addClass('aips-is-hidden');
			} else {
				$frame.attr('srcdoc', '');
			}
		},

		/**
		 * Pick the banner image from the Media Library.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onChooseImage: function(e) {
			e.preventDefault();
			if (!window.wp || !window.wp.media) {
				AIPS.Utilities.showToast(l10n.mediaUnavailable, 'error');
				return;
			}

			if (!this.mediaFrame) {
				this.mediaFrame = window.wp.media({
					title: l10n.chooseImage,
					button: { text: l10n.useImage },
					library: { type: 'image' },
					multiple: false
				});
				this.mediaFrame.on('select', this.onImageSelected.bind(this));
			}
			this.mediaFrame.open();
		},

		/**
		 * Store the chosen attachment's ID and URL.
		 *
		 * @return {void}
		 */
		onImageSelected: function() {
			var attachment = this.mediaFrame.state().get('selection').first();
			if (!attachment) {
				return;
			}
			var data = attachment.toJSON();
			$('#aips-adcfg-set-image-id').val(parseInt(data.id, 10) || '');
			$('#aips-adcfg-set-image-url').val(data.url || '');
			this.updatePreview();
		},

		/**
		 * Remove the chosen banner image.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onClearImage: function(e) {
			e.preventDefault();
			$('#aips-adcfg-set-image-id').val('');
			$('#aips-adcfg-set-image-url').val('');
			this.updatePreview();
		},

		/**
		 * Validate the ad set form and build the request payload.
		 *
		 * @return {Object|null} Payload, or null when invalid.
		 */
		collectSet: function() {
			var name = String($('#aips-adcfg-set-name').val() || '').trim();
			var type = this.currentType();
			var html = String($('#aips-adcfg-set-html').val() || '');
			var imageUrl = String($('#aips-adcfg-set-image-url').val() || '').trim();
			var targetUrl = String($('#aips-adcfg-set-target-url').val() || '').trim();
			var weight = this.readInt('#aips-adcfg-set-weight');

			if (!name) {
				this.invalid(l10n.setNameRequired, '#aips-adcfg-set-name');
				return null;
			}
			if (type === 'html' && !html.trim()) {
				this.invalid(l10n.htmlRequired, '#aips-adcfg-set-html');
				return null;
			}
			if (type === 'image' && !imageUrl) {
				this.invalid(l10n.imageRequired, '#aips-adcfg-set-image-btn');
				return null;
			}
			if (targetUrl && !/^https?:\/\/[^\s]+$/i.test(targetUrl)) {
				this.invalid(l10n.targetUrlInvalid, '#aips-adcfg-set-target-url');
				return null;
			}
			if (weight === null) {
				var $weight = $('#aips-adcfg-set-weight');
				this.invalid(this.format(l10n.numberOutOfRange, $('label[for="aips-adcfg-set-weight"]').text(), $weight.attr('min'), $weight.attr('max')), '#aips-adcfg-set-weight');
				return null;
			}

			return {
				id: $('#aips-adcfg-set-id').val() || 0,
				profile_id: this.currentProfileId,
				name: name,
				ad_type: type,
				html_content: html,
				image_id: parseInt($('#aips-adcfg-set-image-id').val(), 10) || 0,
				image_url: imageUrl,
				target_url: targetUrl,
				weight: weight,
				is_active: $('#aips-adcfg-set-active').is(':checked') ? 1 : 0
			};
		},

		/**
		 * Save the ad set form.
		 *
		 * @param {Event} e Click or submit event.
		 * @return {void}
		 */
		onSaveSet: function(e) {
			e.preventDefault();
			var $btn = $('#aips-adcfg-set-save-btn');
			if ($btn.data('aips-in-flight') || $btn.prop('disabled')) {
				return;
			}
			var self = this;
			var payload = this.collectSet();
			if (!payload) {
				return;
			}

			var req = this.request('aips_ad_set_save', payload).done(function(response) {
				if (!response || !response.success) {
					AIPS.Utilities.showToast(self.errorMessage(response, l10n.saveFailed), 'error');
					return;
				}
				AIPS.Utilities.showToast(response.data.message || l10n.setSaved, 'success');
				if (response.data.warning) {
					// The ad set was saved, but its /go/ad-<id> redirect could not be synced.
					AIPS.Utilities.showToast(self.format(l10n.redirectWarning, response.data.warning), 'warning', { duration: 12000 });
				}
				self.closeModals();
				self.loadSets();
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.saveFailed, 'error');
			});

			AIPS.Utilities.withLock($btn, req, { loadingText: l10n.saving });
		},

		/**
		 * Confirm and delete an ad set.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onDeleteSet: function(e) {
			e.preventDefault();
			var self = this;
			var $btn = $(e.currentTarget);
			var id = parseInt($btn.data('ad-set-id'), 10);
			var set = this.findSet(id);
			if (!set) {
				return;
			}

			AIPS.Utilities.confirm(
				this.format(set.tracked_url ? l10n.confirmDeleteImageSet : l10n.confirmDeleteSet, set.name, id),
				l10n.confirmDeleteSetTitle,
				[
					{ label: l10n.cancel, className: 'aips-btn aips-btn-secondary' },
					{ label: l10n.deleteSet, className: 'aips-btn aips-btn-danger', action: function() {
						self.deleteSet(id, $btn);
					} }
				]
			);
		},

		/**
		 * Delete an ad set after confirmation.
		 *
		 * @param {number} id   Ad set ID.
		 * @param {jQuery} $btn Delete button.
		 * @return {void}
		 */
		deleteSet: function(id, $btn) {
			var self = this;
			var req = this.request('aips_ad_set_delete', { id: id }).done(function(response) {
				if (!response || !response.success) {
					AIPS.Utilities.showToast(self.errorMessage(response, l10n.deleteFailed), 'error');
					return;
				}
				AIPS.Utilities.showToast(response.data.message || l10n.setDeleted, 'success');
				self.loadSets();
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.deleteFailed, 'error');
			});

			AIPS.Utilities.withLock($btn, req);
		},

		// ------------------------------------------------------------------
		// Shared UI
		// ------------------------------------------------------------------

		/**
		 * Copy a tracked link to the clipboard.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onCopy: function(e) {
			e.preventDefault();
			var $btn = $(e.currentTarget);
			var text = $btn.data('copy-text') || $($btn.data('copy-target')).val() || '';
			if (!text) {
				return;
			}

			var done = function() {
				AIPS.Utilities.showToast(l10n.copied, 'success');
			};

			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(String(text)).then(done, function() {
					AIPS.Utilities.showToast(l10n.copyFailed, 'error');
				});
				return;
			}

			var $tmp = $('<textarea readonly></textarea>').val(String(text)).css({ position: 'fixed', top: '-1000px' }).appendTo('body');
			$tmp[0].select();
			try {
				document.execCommand('copy');
				done();
			} catch (err) {
				AIPS.Utilities.showToast(l10n.copyFailed, 'error');
			}
			$tmp.remove();
		},

		/**
		 * Close a modal from its overlay, X or Cancel button.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onDismissModal: function(e) {
			e.preventDefault();
			this.closeModals();
		},

		/**
		 * Escape closes an open ad configuration modal.
		 *
		 * @param {Event} e Keydown event.
		 * @return {void}
		 */
		onKeydown: function(e) {
			if (e.key === 'Escape' && $('.aips-adcfg-modal:not(.aips-is-hidden)').length && !$('.aips-confirm-overlay').length) {
				this.closeModals();
			}
		}
	};

	/**
	 * ads.txt card in the Ads view (AIPS_Ads_Txt_Controller: aips_ads_txt_get,
	 * aips_ads_txt_validate, aips_ads_txt_save). Loaded with the Ads view.
	 */
	AIPS.AdsTxt = {
		/** @type {boolean} Whether the current state has been requested once. */
		loaded: false,

		/**
		 * Bootstrap the card when it is on the page.
		 *
		 * @return {void}
		 */
		init: function() {
			if (!$('#aips-adstxt-panel').length) {
				return;
			}
			this.bindEvents();

			if (!$('#aips-adcfg-view').hasClass('aips-is-hidden')) {
				this.ensureLoaded();
			}
		},

		/**
		 * Register delegated event listeners.
		 *
		 * @return {void}
		 */
		bindEvents: function() {
			$(document).on('aips:monetization:view', this.onViewChange.bind(this));
			$(document).on('click', '#aips-adstxt-retry-btn', this.load.bind(this));
			$(document).on('click', '#aips-adstxt-validate-btn', this.onValidate.bind(this));
			$(document).on('click', '#aips-adstxt-save-btn', this.onSave.bind(this));
		},

		/**
		 * Lazy-load when the Ads sub-view is opened.
		 *
		 * @param {Event}  e    Custom event.
		 * @param {string} view Sub-view key.
		 * @return {void}
		 */
		onViewChange: function(e, view) {
			if (view === 'ad-config') {
				this.ensureLoaded();
			}
		},

		/**
		 * Load the state once.
		 *
		 * @return {void}
		 */
		ensureLoaded: function() {
			if (this.loaded) {
				return;
			}
			this.loaded = true;
			this.load();
		},

		/**
		 * Toggle loading / error / form states.
		 *
		 * @param {string} state loading | error | form.
		 * @return {void}
		 */
		setState: function(state) {
			$('#aips-adstxt-loading').toggleClass('aips-is-hidden', state !== 'loading');
			$('#aips-adstxt-error').toggleClass('aips-is-hidden', state !== 'error');
			$('#aips-adstxt-form').toggleClass('aips-is-hidden', state !== 'form');
		},

		/**
		 * Fetch the stored body, switch and serving status.
		 *
		 * @return {void}
		 */
		load: function() {
			var self = this;
			this.setState('loading');

			AIPS.AdConfig.request('aips_ads_txt_get').done(function(response) {
				if (!response || !response.success) {
					$('#aips-adstxt-error-text').text(AIPS.AdConfig.errorMessage(response, l10n.adsTxtLoadFailed));
					self.setState('error');
					return;
				}
				self.applyState(response.data || {});
				self.setState('form');
			}).fail(function() {
				$('#aips-adstxt-error-text').text(l10n.adsTxtLoadFailed);
				self.setState('error');
			});
		},

		/**
		 * Fill the card from a state payload.
		 *
		 * @param {Object} data State from aips_ads_txt_get / aips_ads_txt_save.
		 * @return {void}
		 */
		applyState: function(data) {
			$('#aips-adstxt-body').val(data.body || '');
			$('#aips-adstxt-enabled').prop('checked', !!data.enabled);
			$('#aips-adstxt-url').attr('href', data.public_url || '#').text(data.public_url || '');
			$('#aips-adstxt-notice-physical').toggleClass('aips-is-hidden', !data.physical_file_exists);
			$('#aips-adstxt-notice-subdir').toggleClass('aips-is-hidden', data.served_at_root !== false);

			var $status = $('#aips-adstxt-status').removeClass('aips-is-hidden aips-badge-success aips-badge-warning aips-badge-neutral');
			if (data.is_serving) {
				$status.addClass('aips-badge-success').text(l10n.adsTxtServing);
			} else if (data.enabled) {
				$status.addClass('aips-badge-warning').text(l10n.adsTxtNotServing);
			} else {
				$status.addClass('aips-badge-neutral').text(l10n.adsTxtOff);
			}

			this.renderResults(data.validation);
		},

		/**
		 * Show a validation summary and the per-line errors and warnings.
		 *
		 * @param {Object|undefined} validation Validation result.
		 * @return {void}
		 */
		renderResults: function(validation) {
			var $results = $('#aips-adstxt-results');
			var $list = $('#aips-adstxt-issues').empty();

			if (!validation) {
				$results.addClass('aips-is-hidden');
				return;
			}

			var errors = validation.errors || [];
			var warnings = validation.warnings || [];
			var records = (validation.stats && validation.stats.records) ? validation.stats.records : 0;
			var summary;

			if (errors.length) {
				summary = AIPS.AdConfig.format(l10n.adsTxtSummaryErrors, errors.length, warnings.length);
			} else if (warnings.length) {
				summary = AIPS.AdConfig.format(l10n.adsTxtSummaryWarnings, records, warnings.length);
			} else {
				summary = AIPS.AdConfig.format(l10n.adsTxtSummaryValid, records);
			}
			$('#aips-adstxt-summary').text(summary);

			var addIssue = function(issue, isError) {
				$list.append(AIPS.Templates.render('aips-tmpl-adstxt-issue', {
					badge_class: isError ? 'aips-badge-error' : 'aips-badge-warning',
					severity_label: isError ? l10n.adsTxtError : l10n.adsTxtWarning,
					line_label: issue.line > 0 ? AIPS.AdConfig.format(l10n.adsTxtLine, issue.line) : l10n.adsTxtWholeFile,
					message: issue.message || '',
					content: issue.content || ''
				}));
			};
			errors.forEach(function(issue) { addIssue(issue, true); });
			warnings.forEach(function(issue) { addIssue(issue, false); });

			$results.removeClass('aips-is-hidden');
		},

		/**
		 * Validate the typed content without saving it.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onValidate: function(e) {
			e.preventDefault();
			var self = this;
			var $btn = $('#aips-adstxt-validate-btn').prop('disabled', true);

			AIPS.AdConfig.request('aips_ads_txt_validate', { body: $('#aips-adstxt-body').val() }).done(function(response) {
				if (!response || !response.success) {
					AIPS.Utilities.showToast(AIPS.AdConfig.errorMessage(response), 'error');
					return;
				}
				self.renderResults(response.data.validation);
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.requestFailed, 'error');
			}).always(function() {
				$btn.prop('disabled', false);
			});
		},

		/**
		 * Save the content and the serving switch.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onSave: function(e) {
			e.preventDefault();
			var self = this;
			var $btn = $('#aips-adstxt-save-btn');
			var label = $btn.text();
			$btn.prop('disabled', true).text(l10n.saving);

			AIPS.AdConfig.request('aips_ads_txt_save', {
				body: $('#aips-adstxt-body').val(),
				enabled: $('#aips-adstxt-enabled').is(':checked') ? '1' : '0'
			}).done(function(response) {
				if (!response || !response.success) {
					if (response && response.data && response.data.validation) {
						self.renderResults(response.data.validation);
					}
					AIPS.Utilities.showToast(AIPS.AdConfig.errorMessage(response, l10n.saveFailed), 'error');
					return;
				}
				self.applyState(response.data);
				AIPS.Utilities.showToast(response.data.message || l10n.adsTxtSaved, 'success');
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.saveFailed, 'error');
			}).always(function() {
				$btn.prop('disabled', false).text(label);
			});
		}
	};

	$(document).ready(function() {
		AIPS.AdConfig.init();
		AIPS.AdsTxt.init();
	});
})(jQuery);

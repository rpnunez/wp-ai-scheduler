/**
 * Campaigns Page JavaScript
 *
 * Handles AJAX interactions for the Campaigns admin page and Campaign Detail workspace.
 * After a change, the page content is re-fetched and swapped in place (refreshView),
 * so the page never needs a full reload.
 *
 * @package AI_Post_Scheduler
 */

(function($) {
	'use strict';

	if (typeof AIPS === 'undefined') {
		console.error('AIPS object not found');
		return;
	}

	/**
	 * Read a localized campaigns string, falling back to the given English text.
	 *
	 * @param {string} key      Key in aipsCampaignsL10n.
	 * @param {string} fallback Fallback text.
	 * @return {string}
	 */
	function l10n(key, fallback) {
		if (typeof aipsCampaignsL10n !== 'undefined' && aipsCampaignsL10n[key]) {
			return aipsCampaignsL10n[key];
		}
		return fallback;
	}

	/**
	 * Return the message from an AJAX response, or the fallback text.
	 *
	 * @param {Object} response AJAX response.
	 * @param {string} fallback Fallback text.
	 * @return {string}
	 */
	function responseMessage(response, fallback) {
		if (response && response.data && response.data.message) {
			return response.data.message;
		}
		return fallback;
	}

	/**
	 * Replace {placeholder} tokens in a localized string.
	 *
	 * @param {string} text   Text with {name} tokens.
	 * @param {Object} values Token values.
	 * @return {string}
	 */
	function format(text, values) {
		return String(text).replace(/\{(\w+)\}/g, function(match, name) {
			return Object.prototype.hasOwnProperty.call(values, name) ? values[name] : match;
		});
	}

	AIPS.Campaigns = {

		/**
		 * Initialize campaigns page.
		 */
		init: function() {
			this.bindEvents();
		},

		/**
		 * Bind event handlers.
		 */
		bindEvents: function() {
			$(document).on('click', '.aips-toggle-campaign', this.handleToggleCampaign.bind(this));
			$(document).on('click', '.aips-duplicate-campaign', this.handleDuplicateCampaign.bind(this));
			$(document).on('click', '.aips-archive-campaign', this.handleArchiveCampaign.bind(this));
			$(document).on('click', '.aips-restore-campaign', this.handleRestoreCampaign.bind(this));
			$(document).on('click', '.aips-delete-campaign', this.handleDeleteCampaign.bind(this));
			$(document).on('click', '.aips-campaign-run-now', this.handleRunNow.bind(this));
			$(document).on('click', '.aips-run-campaign-all-btn', this.handleRunAllTemplates.bind(this));

			// Quick Create modal handlers
			$(document).on('click', '#aips-open-quick-create-modal, #aips-open-quick-create-modal-empty', this.handleOpenQuickCreateModal.bind(this));
			$(document).on('submit', '#aips-quick-create-campaign-form', this.handleSubmitQuickCreate.bind(this));

			// Template linking handlers
			$(document).on('click', '#aips-open-link-template-modal, #aips-open-link-template-modal-empty', this.handleOpenLinkTemplateModal.bind(this));
			$(document).on('submit', '#aips-link-template-form', this.handleSubmitLinkTemplate.bind(this));
			$(document).on('click', '.aips-unlink-template-btn', this.handleUnlinkTemplate.bind(this));

			// Template overrides handlers
			$(document).on('click', '.aips-edit-overrides-btn', this.handleOpenOverridesModal.bind(this));
			$(document).on('submit', '#aips-template-overrides-form', this.handleSubmitOverrides.bind(this));

			// Topic Silo toggle handler
			$(document).on('change', '#silo_enabled', function() {
				$('#aips-silo-settings-wrapper').toggleClass('aips-hidden', !this.checked);
			});

			// Close only the modal that holds the close button or backdrop.
			$(document).on('click', '.aips-modal-close, .aips-modal-cancel, .aips-modal-backdrop', this.handleCloseModal.bind(this));
		},

		/**
		 * Re-fetch the current page and swap the campaigns content and closed modals in place.
		 *
		 * @return {jQuery.Deferred}
		 */
		refreshView: function() {
			var refreshError = l10n('errorRefresh', 'The page could not be refreshed. Please reload it to see the latest changes.');

			return $.get(window.location.href).done(function(html) {
				var $fetched = $('<div>').append($.parseHTML(html, document, false));
				var $newContent = $fetched.find('.aips-campaigns-page').first();

				if (!$newContent.length) {
					AIPS.Utilities.showToast(refreshError, 'warning');
					return;
				}

				$('.aips-campaigns-page').first().replaceWith($newContent);

				$fetched.find('.aips-modal[id]').each(function() {
					var $current = $('#' + this.id);
					if ($current.length && $current.is('[hidden]')) {
						$current.replaceWith(this);
					}
				});
			}).fail(function() {
				AIPS.Utilities.showToast(refreshError, 'warning');
			});
		},

		/**
		 * Open a modal by element ID.
		 *
		 * @param {string} id Modal element ID.
		 */
		openModal: function(id) {
			$('#' + id).removeAttr('hidden').fadeIn(150);
		},

		/**
		 * Hide a modal element.
		 *
		 * @param {jQuery} $modal Modal element.
		 */
		closeModal: function($modal) {
			$modal.fadeOut(150, function() {
				$(this).attr('hidden', true);
			});
		},

		/**
		 * Open Quick Create modal.
		 */
		handleOpenQuickCreateModal: function(e) {
			e.preventDefault();
			this.openModal('aips-quick-create-campaign-modal');
			$('#aips-quick-campaign-name').trigger('focus');
		},

		/**
		 * Open Link Template modal.
		 */
		handleOpenLinkTemplateModal: function(e) {
			e.preventDefault();
			this.openModal('aips-link-template-modal');
		},

		/**
		 * Close the modal that contains the clicked close button, cancel button or backdrop.
		 */
		handleCloseModal: function(e) {
			var $target = $(e.target);
			if ($target.closest('.aips-modal-content').length && !$target.closest('.aips-modal-close, .aips-modal-cancel').length) {
				return;
			}
			e.preventDefault();
			this.closeModal($target.closest('.aips-modal'));
		},

		/**
		 * Submit quick campaign creation.
		 */
		handleSubmitQuickCreate: function(e) {
			e.preventDefault();
			var $form = $(e.currentTarget);
			var $btn = $form.find('#aips-quick-create-submit-btn');
			var name = $.trim($('#aips-quick-campaign-name').val());
			var goal = $.trim($('#aips-quick-campaign-goal').val());

			if (!name) {
				AIPS.Utilities.showToast(l10n('nameRequired', 'Please enter a campaign name.'), 'warning');
				return;
			}

			$btn.prop('disabled', true);
			$.ajax({
				url: ajaxurl,
				type: 'POST',
				data: {
					action: 'aips_quick_create_campaign',
					nonce: aipsAjax.nonce,
					name: name,
					content_goal: goal
				},
				success: function(response) {
					var redirectUrl = (response.data && (response.data.redirect_url || response.data.detail_url)) || null;
					if (response.success && redirectUrl) {
						window.location.href = redirectUrl;
					} else {
						AIPS.Utilities.showToast(responseMessage(response, l10n('errorCreate', 'Failed to create campaign.')), 'error');
						$btn.prop('disabled', false);
					}
				},
				error: function() {
					AIPS.Utilities.showToast(l10n('errorNetwork', 'Network error. Please try again.'), 'error');
					$btn.prop('disabled', false);
				}
			});
		},

		/**
		 * Submit linking an existing template to the campaign.
		 */
		handleSubmitLinkTemplate: function(e) {
			e.preventDefault();
			var self = this;
			var $form = $(e.currentTarget);
			var $btn = $form.find('#aips-link-template-submit-btn');
			var campaignId = $form.find('input[name="campaign_id"]').val();
			var templateId = $form.find('select[name="template_id"]').val();
			var structId = $form.find('select[name="override_structure_id"]').val();
			var postStatus = $form.find('select[name="override_post_status"]').val();

			if (!templateId) {
				AIPS.Utilities.showToast(l10n('selectTemplateRequired', 'Please select a template to link.'), 'warning');
				return;
			}

			var overrides = {};
			if (structId) {
				overrides.article_structure_id = parseInt(structId, 10);
			}
			if (postStatus) {
				overrides.post_status = postStatus;
			}

			$btn.prop('disabled', true);
			$.ajax({
				url: ajaxurl,
				type: 'POST',
				data: {
					action: 'aips_link_campaign_template',
					nonce: aipsAjax.nonce,
					campaign_id: campaignId,
					template_id: templateId,
					overrides: overrides
				},
				success: function(response) {
					if (response.success) {
						AIPS.Utilities.showToast(responseMessage(response, l10n('linkTemplateSuccess', 'Template linked to campaign.')), 'success');
						self.closeModal($form.closest('.aips-modal'));
						self.refreshView();
					} else {
						AIPS.Utilities.showToast(responseMessage(response, l10n('errorLinkTemplate', 'Failed to link template.')), 'error');
					}
					$btn.prop('disabled', false);
				},
				error: function() {
					AIPS.Utilities.showToast(l10n('errorNetwork', 'Network error. Please try again.'), 'error');
					$btn.prop('disabled', false);
				}
			});
		},

		/**
		 * Handle unlinking a template from the campaign.
		 */
		handleUnlinkTemplate: function(e) {
			e.preventDefault();
			var self = this;
			var $btn = $(e.currentTarget);
			var campaignId = $btn.data('campaign-id') || $('input[name="campaign_id"]').first().val();
			var templateId = $btn.data('template-id');

			AIPS.Utilities.confirm(
				l10n('confirmUnlinkTemplate', 'Unlink this template from the campaign? The template itself will not be deleted.'),
				l10n('unlinkTemplateTitle', 'Unlink Template'),
				[
					{ label: l10n('cancelAction', 'Cancel'), className: 'aips-btn aips-btn-secondary' },
					{
						label: l10n('unlinkAction', 'Unlink'),
						className: 'aips-btn aips-btn-danger',
						action: function() {
							var req = $.ajax({
								url: ajaxurl,
								type: 'POST',
								data: {
									action: 'aips_unlink_campaign_template',
									nonce: aipsAjax.nonce,
									campaign_id: campaignId,
									template_id: templateId
								},
								success: function(response) {
									if (response.success) {
										AIPS.Utilities.showToast(responseMessage(response, l10n('unlinkTemplateSuccess', 'Template unlinked from campaign.')), 'success');
										self.refreshView();
									} else {
										AIPS.Utilities.showToast(responseMessage(response, l10n('errorUnlinkTemplate', 'Failed to unlink template.')), 'error');
									}
								},
								error: function() {
									AIPS.Utilities.showToast(l10n('errorNetwork', 'Network error. Please try again.'), 'error');
								}
							});

							AIPS.Utilities.withLock($btn, req, { loadingText: l10n('processing', 'Processing...') });
						}
					}
				]
			);
		},

		/**
		 * Open Template Overrides Modal.
		 */
		handleOpenOverridesModal: function(e) {
			e.preventDefault();
			var $btn = $(e.currentTarget);
			var templateId = $btn.data('template-id');
			var templateName = $btn.data('template-name');
			var overrides = $btn.data('overrides') || {};

			if (typeof overrides === 'string') {
				try {
					overrides = JSON.parse(overrides);
				} catch (err) {
					overrides = {};
				}
			}

			var categories = overrides.post_category || overrides.categories || '';
			if ($.isArray(categories)) {
				categories = categories.join(', ');
			}
			var tags = overrides.post_tags || overrides.tags || '';
			if ($.isArray(tags)) {
				tags = tags.join(', ');
			}

			$('#aips-override-template-id').val(templateId);
			$('#aips-override-template-name-label').text(templateName);
			$('#aips-override-structure-id').val(overrides.article_structure_id || '');
			$('#aips-override-post-status').val(overrides.post_status || '');
			$('#aips-override-voice-id').val(overrides.voice_id || '');
			$('#aips-override-author-id').val(overrides.post_author || overrides.author_id || '');
			$('#aips-override-categories').val(categories);
			$('#aips-override-tags').val(tags);

			this.openModal('aips-template-overrides-modal');
		},

		/**
		 * Submit template overrides form.
		 */
		handleSubmitOverrides: function(e) {
			e.preventDefault();
			var self = this;
			var $form = $(e.currentTarget);
			var $btn = $form.find('#aips-save-overrides-submit-btn');
			var campaignId = $form.find('input[name="campaign_id"]').val();
			var templateId = $form.find('#aips-override-template-id').val();

			var overrides = {
				article_structure_id: $('#aips-override-structure-id').val() || '',
				post_status: $('#aips-override-post-status').val() || '',
				voice_id: $('#aips-override-voice-id').val() || '',
				post_author: $('#aips-override-author-id').val() || '',
				post_category: $('#aips-override-categories').val() || '',
				post_tags: $('#aips-override-tags').val() || ''
			};

			$btn.prop('disabled', true);
			$.ajax({
				url: ajaxurl,
				type: 'POST',
				data: {
					action: 'aips_update_campaign_template_overrides',
					nonce: aipsAjax.nonce,
					campaign_id: campaignId,
					template_id: templateId,
					overrides: overrides
				},
				success: function(response) {
					if (response.success) {
						AIPS.Utilities.showToast(responseMessage(response, l10n('overridesSaved', 'Template overrides updated.')), 'success');
						self.closeModal($form.closest('.aips-modal'));
						self.refreshView();
					} else {
						AIPS.Utilities.showToast(responseMessage(response, l10n('errorUpdateOverrides', 'Failed to update overrides.')), 'error');
					}
					$btn.prop('disabled', false);
				},
				error: function() {
					AIPS.Utilities.showToast(l10n('errorNetwork', 'Network error. Please try again.'), 'error');
					$btn.prop('disabled', false);
				}
			});
		},

		/**
		 * Handle toggle campaign (pause/resume).
		 *
		 * @param {Event} e Click event.
		 */
		handleToggleCampaign: function(e) {
			e.preventDefault();
			var self = this;
			var $button = $(e.currentTarget);
			var campaignId = $button.data('campaign-id');
			var isActive = parseInt($button.data('is-active'), 10) === 1;

			var req = $.ajax({
				url: ajaxurl,
				type: 'POST',
				data: {
					action: 'aips_toggle_campaign',
					nonce: aipsAjax.nonce,
					campaign_id: campaignId,
					is_active: isActive ? 0 : 1
				},
				success: function(response) {
					if (response.success) {
						AIPS.Utilities.showToast(responseMessage(response, l10n('toggleSuccess', 'Campaign updated.')), 'success');
						self.refreshView();
					} else {
						AIPS.Utilities.showToast(responseMessage(response, l10n('errorToggle', 'Failed to update campaign.')), 'error');
					}
				},
				error: function() {
					AIPS.Utilities.showToast(l10n('errorNetwork', 'Network error. Please try again.'), 'error');
				}
			});

			AIPS.Utilities.withLock($button, req, { loadingText: l10n('processing', 'Processing...') });
		},

		/**
		 * Handle duplicate campaign.
		 *
		 * @param {Event} e Click event.
		 */
		handleDuplicateCampaign: function(e) {
			e.preventDefault();
			var self = this;
			var $button = $(e.currentTarget);
			var campaignId = $button.data('campaign-id');

			AIPS.Utilities.confirm(
				l10n('confirmDuplicate', 'Duplicate this campaign?'),
				l10n('duplicateTitle', 'Duplicate Campaign'),
				[
					{ label: l10n('cancelAction', 'Cancel'), className: 'aips-btn aips-btn-secondary' },
					{
						label: l10n('duplicateAction', 'Duplicate'),
						className: 'aips-btn aips-btn-primary',
						action: function() {
							var req = $.ajax({
								url: ajaxurl,
								type: 'POST',
								data: {
									action: 'aips_duplicate_campaign',
									nonce: aipsAjax.nonce,
									campaign_id: campaignId
								},
								success: function(response) {
									if (response.success) {
										AIPS.Utilities.showToast(responseMessage(response, l10n('duplicateSuccess', 'Campaign duplicated.')), 'success');
										self.refreshView();
									} else {
										AIPS.Utilities.showToast(responseMessage(response, l10n('errorDuplicate', 'Failed to duplicate campaign.')), 'error');
									}
								},
								error: function() {
									AIPS.Utilities.showToast(l10n('errorNetwork', 'Network error. Please try again.'), 'error');
								}
							});

							AIPS.Utilities.withLock($button, req, { loadingText: l10n('processing', 'Processing...') });
						}
					}
				]
			);
		},

		/**
		 * Handle archive campaign.
		 *
		 * @param {Event} e Click event.
		 */
		handleArchiveCampaign: function(e) {
			e.preventDefault();
			var self = this;
			var $button = $(e.currentTarget);
			var campaignId = $button.data('campaign-id');

			AIPS.Utilities.confirm(
				l10n('confirmArchive', 'Archive this campaign?'),
				l10n('archiveTitle', 'Archive Campaign'),
				[
					{ label: l10n('cancelAction', 'Cancel'), className: 'aips-btn aips-btn-secondary' },
					{
						label: l10n('archiveAction', 'Archive'),
						className: 'aips-btn aips-btn-secondary',
						action: function() {
							var req = $.ajax({
								url: ajaxurl,
								type: 'POST',
								data: {
									action: 'aips_archive_campaign',
									nonce: aipsAjax.nonce,
									campaign_id: campaignId
								},
								success: function(response) {
									if (response.success) {
										AIPS.Utilities.showToast(responseMessage(response, l10n('archiveSuccess', 'Campaign archived.')), 'success');
										self.refreshView();
									} else {
										AIPS.Utilities.showToast(responseMessage(response, l10n('errorArchive', 'Failed to archive campaign.')), 'error');
									}
								},
								error: function() {
									AIPS.Utilities.showToast(l10n('errorNetwork', 'Network error. Please try again.'), 'error');
								}
							});

							AIPS.Utilities.withLock($button, req, { loadingText: l10n('archiving', 'Archiving...') });
						}
					}
				]
			);
		},

		/**
		 * Handle restore campaign (unarchive).
		 *
		 * @param {Event} e Click event.
		 */
		handleRestoreCampaign: function(e) {
			e.preventDefault();
			var self = this;
			var $button = $(e.currentTarget);
			var campaignId = $button.data('campaign-id');

			var req = $.post(ajaxurl, {
				action: 'aips_restore_campaign',
				nonce: aipsAjax.nonce,
				campaign_id: campaignId
			}).done(function(response) {
				if (response.success) {
					AIPS.Utilities.showToast(responseMessage(response, l10n('restoreSuccess', 'Campaign restored.')), 'success');
					self.refreshView();
				} else {
					AIPS.Utilities.showToast(responseMessage(response, l10n('errorRestore', 'Failed to restore campaign.')), 'error');
				}
			}).fail(function() {
				AIPS.Utilities.showToast(l10n('errorNetwork', 'Network error. Please try again.'), 'error');
			});

			AIPS.Utilities.withLock($button, req, { loadingText: l10n('restoring', 'Restoring...') });
		},

		/**
		 * Handle immediate generation for a single campaign schedule.
		 *
		 * @param {Event} e Click event.
		 */
		handleRunNow: function(e) {
			e.preventDefault();
			var self = this;
			var $button = $(e.currentTarget);
			var scheduleId = $button.data('schedule-id');
			var errorMessage = l10n('errorRunNow', 'Failed to run campaign schedule.');

			if (!scheduleId) {
				AIPS.Utilities.showToast(errorMessage, 'error');
				return;
			}

			AIPS.Utilities.confirm(
				l10n('confirmRunNow', 'Run this campaign schedule now? This will immediately generate content.'),
				l10n('runNowTitle', 'Run Now'),
				[
					{ label: l10n('cancelAction', 'Cancel'), className: 'aips-btn aips-btn-secondary' },
					{
						label: l10n('runNowAction', 'Run Now'),
						className: 'aips-btn aips-btn-primary',
						action: function() {
							var req = $.ajax({
								url: ajaxurl,
								type: 'POST',
								data: {
									action: 'aips_run_now',
									nonce: aipsAjax.nonce,
									schedule_id: scheduleId
								},
								success: function(response) {
									if (response.success) {
										AIPS.Utilities.showToast(responseMessage(response, l10n('runNowSuccess', 'Campaign schedule completed.')), 'success');
										self.refreshView();
									} else {
										AIPS.Utilities.showToast(responseMessage(response, errorMessage), 'error');
									}
								},
								error: function() {
									AIPS.Utilities.showToast(l10n('errorNetwork', 'Network error. Please try again.'), 'error');
								}
							});

							AIPS.Utilities.withLock($button, req, { loadingText: l10n('running', 'Running...'), timeout: 300000 });
						}
					}
				]
			);
		},

		/**
		 * Confirm, then run every active template of a campaign.
		 *
		 * @param {Event} e Click event.
		 */
		handleRunAllTemplates: function(e) {
			e.preventDefault();
			var self = this;
			var $button = $(e.currentTarget);
			var campaignId = $button.data('campaign-id');

			if (!campaignId || $button.prop('disabled')) {
				return;
			}

			AIPS.Utilities.confirm(
				l10n('confirmRunAll', 'Run all active templates linked to this campaign now?'),
				l10n('runAllTitle', 'Run All Templates'),
				[
					{ label: l10n('cancelAction', 'Cancel'), className: 'aips-btn aips-btn-secondary' },
					{
						label: l10n('runNowAction', 'Run Now'),
						className: 'aips-btn aips-btn-primary',
						action: function() {
							self.runAllTemplates($button, campaignId);
						}
					}
				]
			);
		},

		/**
		 * Fetch the campaign's active templates, then generate one post per template in turn,
		 * one request each, showing progress on the button.
		 *
		 * @param {jQuery}        $button    Button that started the run.
		 * @param {number|string} campaignId Campaign ID.
		 */
		runAllTemplates: function($button, campaignId) {
			var self = this;
			var originalHtml = $button.html();
			var $runButtons = $('.aips-run-campaign-all-btn').filter(function() {
				return String($(this).data('campaign-id')) === String(campaignId);
			});

			function setProgress(text) {
				$button.empty()
					.append($('<span />', { 'class': 'spinner is-active aips-btn-spinner' }))
					.append(document.createTextNode(' ' + text));
			}

			function finish() {
				$runButtons.prop('disabled', false);
				$button.html(originalHtml);
			}

			$runButtons.prop('disabled', true);
			setProgress(l10n('processing', 'Processing...'));

			$.post(ajaxurl, {
				action: 'aips_run_campaign_all_templates',
				nonce: aipsAjax.nonce,
				campaign_id: campaignId
			}).done(function(response) {
				if (!response.success || !response.data || !$.isArray(response.data.templates)) {
					AIPS.Utilities.showToast(responseMessage(response, l10n('runAllError', 'Failed to execute campaign templates.')), 'error');
					finish();
					return;
				}

				var templates = response.data.templates;
				var generated = 0;
				var errors = [];

				function report() {
					finish();
					var summary = format(
						l10n('runAllSummary', 'Generated {generated} of {total} posts.'),
						{ generated: generated, total: templates.length }
					);
					if (errors.length) {
						AIPS.Utilities.showToast(summary + ' ' + errors.join(' '), generated ? 'warning' : 'error', { duration: 0 });
					} else {
						AIPS.Utilities.showToast(summary, 'success');
					}
					if (generated) {
						self.refreshView();
					}
				}

				function runNext(index) {
					if (index >= templates.length) {
						report();
						return;
					}

					setProgress(format(
						l10n('runAllProgress', 'Generating {current} of {total}...'),
						{ current: index + 1, total: templates.length }
					));

					$.post(ajaxurl, {
						action: 'aips_run_campaign_all_templates',
						nonce: aipsAjax.nonce,
						campaign_id: campaignId,
						template_id: templates[index].id
					}).done(function(result) {
						if (result.success) {
							generated++;
						} else {
							errors.push(responseMessage(result, templates[index].name));
							// Another run of this campaign is in progress; stop instead of racing it.
							if (result.data && result.data.code === 'campaign_run_locked') {
								report();
								return;
							}
						}
						runNext(index + 1);
					}).fail(function() {
						errors.push(templates[index].name + ': ' + l10n('errorNetwork', 'Network error. Please try again.'));
						runNext(index + 1);
					});
				}

				runNext(0);
			}).fail(function() {
				AIPS.Utilities.showToast(l10n('errorNetwork', 'Network error. Please try again.'), 'error');
				finish();
			});
		},

		/**
		 * Handle delete campaign (permanent removal).
		 *
		 * @param {Event} e Click event.
		 */
		handleDeleteCampaign: function(e) {
			e.preventDefault();
			var self = this;
			var $button = $(e.currentTarget);
			var campaignId = $button.data('campaign-id');
			var onDetailPage = $button.closest('.aips-campaign-detail-workspace').length > 0;

			AIPS.Utilities.confirm(
				l10n('confirmDelete', 'Delete this campaign?'),
				l10n('deleteTitle', 'Delete Campaign'),
				[
					{ label: l10n('cancelAction', 'Cancel'), className: 'aips-btn aips-btn-secondary' },
					{
						label: l10n('deleteAction', 'Delete'),
						className: 'aips-btn aips-btn-danger-solid',
						action: function() {
							var req = $.post(ajaxurl, {
								action: 'aips_delete_campaign',
								nonce: aipsAjax.nonce,
								campaign_id: campaignId
							}).done(function(response) {
								if (!response.success) {
									AIPS.Utilities.showToast(responseMessage(response, l10n('errorDelete', 'Failed to delete campaign.')), 'error');
									return;
								}
								// The detail page no longer exists once its campaign is gone.
								if (onDetailPage) {
									window.location.href = l10n('campaignsUrl', 'admin.php?page=aips-campaigns');
									return;
								}
								AIPS.Utilities.showToast(responseMessage(response, l10n('deleteSuccess', 'Campaign deleted.')), 'success');
								self.refreshView();
							}).fail(function() {
								AIPS.Utilities.showToast(l10n('errorNetwork', 'Network error. Please try again.'), 'error');
							});

							AIPS.Utilities.withLock($button, req, { loadingText: l10n('deleting', 'Deleting...') });
						}
					}
				]
			);
		}
	};

	// Initialize on document ready
	$(document).ready(function() {
		if ($('.aips-campaigns-page').length || $('#aips-quick-create-campaign-modal').length) {
			AIPS.Campaigns.init();
		}
	});

})(jQuery);

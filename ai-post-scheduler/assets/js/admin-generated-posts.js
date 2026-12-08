/**
 * Generated Posts Admin JavaScript
 *
 * Handles the Generated Posts and Partial Generations tabs.
 * View Session functionality is in admin-view-session.js.
 *
 * @package AI_Post_Scheduler
 * @since 2.0.0
 */
(function($) {
	'use strict';

	window.AIPS = window.AIPS || {};
	var AIPS = window.AIPS;

	AIPS.GeneratedPosts = {

		/**
		 * Initialize the Generated Posts / Partial Generations UI.
		 *
		 * @return {void}
		 */
		init: function() {
			this.bindEvents();
		},

		/**
		 * Bind delegated event listeners for preview modal and partial repairs.
		 *
		 * @return {void}
		 */
		bindEvents: function() {
			var self = this;

			// Post Preview Modal
			$(document).on('click', '.aips-preview-trigger', function() {
				var postId = $(this).data('post-id');
				var siteUrl = (window.aipsGeneratedPostsConfig && aipsGeneratedPostsConfig.siteUrl) ? aipsGeneratedPostsConfig.siteUrl : '';
				var previewUrl = siteUrl + '/?p=' + postId + '&preview=true';

				$('#aips-post-preview-iframe').attr('src', previewUrl);
				$('#aips-post-preview-modal').fadeIn(200);
			});

			$(document).on('click', '#aips-post-preview-modal .aips-modal-close', function(e) {
				e.preventDefault();
				self.closePreviewModal();
			});

			$(document).on('keydown', function(e) {
				if (e.key === 'Escape' && $('#aips-post-preview-modal').is(':visible')) {
					self.closePreviewModal();
				}
			});

			// Partial Generations selection checkboxes
			$(document).on('change', '#aips-partial-cb-all', this.onSelectAllPartials.bind(this));
			$(document).on('change', '.aips-partial-cb', this.onPartialCheckboxChange.bind(this));

			// Single-row partial repair
			$(document).on('click', '.aips-repair-partial-post', this.onRepairSingleClick.bind(this));

			// Bulk partial action Apply button
			$(document).on('click', '#aips-partial-bulk-apply', this.onPartialBulkApply.bind(this));
		},

		/**
		 * Fade out the post preview modal and clear the iframe `src`.
		 *
		 * @return {void}
		 */
		closePreviewModal: function() {
			var $previewModal = $('#aips-post-preview-modal');
			var $previewIframe = $('#aips-post-preview-iframe');
			$previewModal.fadeOut(200, function() {
				$previewIframe.attr('src', '');
			});
		},

		/**
		 * Toggle all visible partial-post checkboxes when `#aips-partial-cb-all` changes.
		 *
		 * @param {Event} e Change event.
		 * @return {void}
		 */
		onSelectAllPartials: function(e) {
			var checked = $(e.currentTarget).prop('checked');
			$('.aips-partial-cb').prop('checked', checked);
		},

		/**
		 * Keep `#aips-partial-cb-all` synchronized with individual row checkboxes.
		 *
		 * @return {void}
		 */
		onPartialCheckboxChange: function() {
			var total = $('.aips-partial-cb').length;
			var checked = $('.aips-partial-cb:checked').length;
			$('#aips-partial-cb-all').prop('checked', total > 0 && checked === total);
		},

		/**
		 * Get an array of currently checked partial post IDs.
		 *
		 * @return {number[]}
		 */
		getSelectedPartialIds: function() {
			var ids = [];
			$('.aips-partial-cb:checked').each(function() {
				var id = parseInt($(this).val(), 10);
				if (id > 0) {
					ids.push(id);
				}
			});
			return ids;
		},

		/**
		 * Update a partial-post table row in place to reflect completion or updated error state.
		 *
		 * @param {number} postId Post ID.
		 * @param {Object} data   Optional result payload (`status`, `errors`).
		 * @return {void}
		 */
		updatePartialRow: function(postId, data) {
			var l10n = window.aipsGeneratedPostsL10n || {};
			var $row = $('tr[data-post-id="' + postId + '"]');
			if (!$row.length) {
				return;
			}

			data = data || {};
			var status = String(data.status || 'complete');

			if (status === 'complete') {
				if (AIPS.Templates && AIPS.Templates.has('aips-tmpl-partial-badge')) {
					$row.find('.aips-partial-missing-cell').html(
						AIPS.Templates.render('aips-tmpl-partial-badge', {
							badge_class: 'aips-badge-success',
							label: l10n.resolvedLabel || 'Resolved'
						})
					);
					$row.find('.aips-partial-state-cell').html(
						AIPS.Templates.render('aips-tmpl-partial-badge', {
							badge_class: 'aips-badge-success',
							label: l10n.stateComplete || 'Complete'
						})
					);
				}
				$row.find('.aips-repair-partial-post').remove();
				$row.find('.aips-partial-cb').prop('checked', false);
				this.onPartialCheckboxChange();
				return;
			}

			var stateLabel = status === 'partial_exhausted'
				? (l10n.stateExhausted || 'Exhausted')
				: (l10n.stateRetryable || 'Retryable');
			var stateClass = status === 'partial_exhausted' ? 'aips-badge-error' : 'aips-badge-warning';

			if (AIPS.Templates && AIPS.Templates.has('aips-tmpl-partial-badge')) {
				var $stateCell = $row.find('.aips-partial-state-cell');
				$stateCell.find('.aips-badge').first().replaceWith(
					AIPS.Templates.render('aips-tmpl-partial-badge', {
						badge_class: stateClass,
						label: stateLabel
					})
				);

				if (data.errors && typeof data.errors === 'object') {
					var errorMsgs = Object.keys(data.errors).map(function(k) {
						return data.errors[k];
					}).filter(Boolean);
					if (errorMsgs.length && AIPS.Templates.has('aips-tmpl-partial-error')) {
						var fullErr = errorMsgs.join('; ');
						var shortErr = fullErr.length > 80 ? fullErr.substring(0, 77) + '…' : fullErr;
						$stateCell.find('.aips-partial-last-error').remove();
						$stateCell.append(
							AIPS.Templates.render('aips-tmpl-partial-error', {
								full_error: fullErr,
								short_error: shortErr
							})
						);
					}
				}
			}
		},

		/**
		 * Handle single-row `.aips-repair-partial-post` click.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onRepairSingleClick: function(e) {
			e.preventDefault();

			var self = this;
			var l10n = window.aipsGeneratedPostsL10n || {};
			var $btn = $(e.currentTarget);
			var postId = parseInt($btn.data('post-id'), 10);

			if (!postId) {
				return;
			}

			var nonce = l10n.nonce || (window.aipsAjax && aipsAjax.nonce) || '';
			var ajaxUrl = (window.aipsAjax && aipsAjax.ajaxUrl) ? aipsAjax.ajaxUrl : ajaxurl;

			var req = $.post(ajaxUrl, {
				action: 'aips_repair_partial_post',
				nonce: nonce,
				post_id: postId
			}).done(function(response) {
				if (response && response.success && response.data) {
					var res = response.data;
					self.updatePartialRow(postId, res);

					if (res.status === 'complete') {
						AIPS.Utilities.showToast(l10n.repairSuccess || 'Missing components repaired successfully.', 'success');
					} else {
						var errList = res.errors ? Object.keys(res.errors).map(function(k) { return res.errors[k]; }).join('; ') : '';
						var partialTpl = l10n.repairPartial || 'Repair finished with remaining issues: %s';
						AIPS.Utilities.showToast(partialTpl.replace('%s', errList || res.status), 'warning');
					}
				} else {
					var errMsg = (response && response.data && response.data.message) ? response.data.message : (l10n.repairFailed || 'Failed to repair partial post.');
					AIPS.Utilities.showToast(errMsg, 'error');
				}
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.requestFailed || 'Request failed. Please try again.', 'error');
			});

			AIPS.Utilities.withLock($btn, req, {
				loadingText: l10n.repairing || 'Repairing…',
				timeout: 120000
			});
		},

		/**
		 * Handle `#aips-partial-bulk-apply` click.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onPartialBulkApply: function(e) {
			e.preventDefault();

			var self = this;
			var l10n = window.aipsGeneratedPostsL10n || {};
			var $btn = $(e.currentTarget);
			var action = $('#aips-partial-bulk-action').val();

			if (!action) {
				AIPS.Utilities.showToast(l10n.selectBulkAction || 'Please select a bulk action.', 'warning');
				return;
			}

			var postIds = this.getSelectedPartialIds();
			if (!postIds.length) {
				AIPS.Utilities.showToast(l10n.selectAtLeastOnePost || 'Please select at least one post.', 'warning');
				return;
			}

			if (action !== 'regenerate_missing') {
				AIPS.Utilities.showToast(l10n.unsupportedBulkAction || 'This bulk action is not yet supported.', 'warning');
				return;
			}

			var confirmMsg = (l10n.confirmBulkRepairMessage || 'Regenerate missing components for %d selected post(s)?').replace('%d', postIds.length);
			var cancelLabel = (window.aipsAdminL10n && aipsAdminL10n.confirmCancelButton) ? aipsAdminL10n.confirmCancelButton : 'Cancel';

			AIPS.Utilities.confirm(
				confirmMsg,
				l10n.confirmBulkRepairTitle || 'Regenerate Missing Components',
				[
					{ label: cancelLabel, className: 'aips-btn aips-btn-secondary' },
					{
						label: l10n.confirmBulkRepairBtn || 'Yes, Regenerate Missing',
						className: 'aips-btn aips-btn-primary',
						action: function() {
							var nonce = l10n.nonce || (window.aipsAjax && aipsAjax.nonce) || '';
							var ajaxUrl = (window.aipsAjax && aipsAjax.ajaxUrl) ? aipsAjax.ajaxUrl : ajaxurl;

							var req = $.post(ajaxUrl, {
								action: 'aips_repair_partial_posts_bulk',
								nonce: nonce,
								post_ids: postIds
							}).done(function(response) {
								if (response && response.success && response.data) {
									var repaired = parseInt(response.data.repaired || 0, 10);
									var failed = parseInt(response.data.failed || 0, 10);
									var repairedIds = Array.isArray(response.data.repaired_ids)
										? response.data.repaired_ids
										: (failed === 0 ? postIds : []);

									repairedIds.forEach(function(id) {
										self.updatePartialRow(parseInt(id, 10), { status: 'complete' });
									});

									if (failed === 0) {
										var okTpl = l10n.bulkRepairSuccess || 'Repaired %d post(s).';
										AIPS.Utilities.showToast(okTpl.replace('%d', repaired), 'success');
									} else {
										var partTpl = l10n.bulkRepairPartial || 'Repaired %1$d post(s), %2$d still incomplete or failed.';
										AIPS.Utilities.showToast(partTpl.replace('%1$d', repaired).replace('%2$d', failed), 'warning');
									}
								} else {
									var errMsg = (response && response.data && response.data.message) ? response.data.message : (l10n.bulkRepairFailed || 'Bulk partial repair failed.');
									AIPS.Utilities.showToast(errMsg, 'error');
								}
							}).fail(function() {
								AIPS.Utilities.showToast(l10n.requestFailed || 'Request failed. Please try again.', 'error');
							});

							AIPS.Utilities.withLock($btn, req, {
								loadingText: l10n.repairing || 'Repairing…',
								timeout: 180000
							});
						}
					}
				]
			);
		}
	};

	$(document).ready(function() {
		AIPS.GeneratedPosts.init();
	});

})(jQuery);

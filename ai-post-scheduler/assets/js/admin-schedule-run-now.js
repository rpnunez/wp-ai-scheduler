/**
 * Run Now modal for Automations → Schedules.
 *
 * Opens straight away with what the table row knows, then fills in Template or
 * Persona details from `aips_get_schedule_details`. The schedule can still be
 * run while those details load, or when they fail to load.
 *
 * The run itself goes through AIPS.executeUnifiedRunNow (admin.js). Backdrop,
 * Escape and `.aips-modal-close` are handled globally by admin.js.
 *
 * @package AI_Post_Scheduler
 */
(function($) {
	'use strict';

	window.AIPS = window.AIPS || {};
	var AIPS = window.AIPS;

	var MODAL = '#aips-run-now-modal';

	AIPS.ScheduleRunNow = {

		/** @type {jQuery|null} The Run Now button that opened the modal. */
		$trigger: null,

		/** @type {jqXHR|null} In-flight details request. */
		request: null,

		init: function() {
			if (!$(MODAL).length) {
				return;
			}
			this.bindEvents();
		},

		bindEvents: function() {
			$(document).on('click', '.aips-unified-run-now', this.open.bind(this));
			$(document).on('submit', '#aips-run-now-form', this.onSubmit.bind(this));
			$(document).on('click', MODAL + ' .aips-modal-close', this.onClosed.bind(this));
			$(document).on('click', MODAL, this.onBackdropClick.bind(this));
			$(document).on('keydown', this.onKeydown.bind(this));
		},

		/**
		 * Open the modal for the clicked schedule row.
		 *
		 * @param {Event} e Click event.
		 */
		open: function(e) {
			e.preventDefault();

			var $btn = $(e.currentTarget);
			if (!$btn.data('id') || !$btn.data('type')) {
				return;
			}

			this.$trigger = $btn;

			var $modal = $(MODAL);
			$modal.find('#aips-run-now-name').text($btn.attr('data-name') || '');
			$modal.find('#aips-run-now-type').html($btn.closest('tr').find('.aips-sched-type').first().clone());
			$modal.find('.aips-run-now-mode-text').each(function() {
				$(this).text($(this).attr('data-default'));
			});
			$modal.find('input[name="aips_run_now_mode"][value="advance"]').prop('checked', true);
			$modal.find('#aips-run-now-summary').empty();
			$modal.find('#aips-run-now-sources').html(AIPS.Templates.render('aips-tmpl-run-now-loading', {}));
			$modal.show();
			$modal.find('.aips-modal-body').scrollTop(0);
			$modal.find('input[name="aips_run_now_mode"]:checked').trigger('focus');

			this.loadDetails($btn.data('id'), $btn.data('type'));
		},

		/**
		 * @param {number} id   Schedule ID.
		 * @param {string} type Schedule type.
		 */
		loadDetails: function(id, type) {
			var self = this;

			this.abortRequest();

			var request = $.ajax({
				url: aipsAjax.ajaxUrl,
				type: 'POST',
				data: {
					action: 'aips_get_schedule_details',
					nonce: aipsAjax.nonce,
					id: id,
					type: type
				}
			});
			this.request = request;

			request.done(function(response) {
				if (self.request !== request) {
					return;
				}
				if (response && response.success && response.data && response.data.run) {
					self.renderDetails(response.data.run);
				} else {
					self.renderError();
				}
			}).fail(function() {
				// A newer request, or closing the modal, replaced this one.
				if (self.request === request) {
					self.renderError();
				}
			});
		},

		/**
		 * @param {Object} run `run` payload from AIPS_Schedule_Run_Preview.
		 */
		renderDetails: function(run) {
			var $modal = $(MODAL);

			$modal.find('#aips-run-now-summary').html(AIPS.Templates.render('aips-tmpl-run-now-summary', run));
			$modal.find('#aips-run-now-sources').html($.trim(AIPS.Templates.render('aips-tmpl-run-now-sources', run)));
			var modes = run && typeof run.modes === 'object' && run.modes ? run.modes : {};
			$modal.find('.aips-run-now-mode-text').each(function() {
				var text = modes[$(this).attr('data-mode')];
				if (text) {
					$(this).text(text);
				}
			});
		},

		renderError: function() {
			$('#aips-run-now-sources').html(AIPS.Templates.render('aips-tmpl-run-now-error', {}));
		},

		onSubmit: function(e) {
			e.preventDefault();

			var $btn    = this.$trigger;
			var advance = $(MODAL).find('input[name="aips_run_now_mode"]:checked').val() !== 'independent';

			$(MODAL).hide();
			this.onClosed();

			if ($btn) {
				AIPS.executeUnifiedRunNow($btn, $btn.data('id'), $btn.data('type'), advance);
			}
		},

		onBackdropClick: function(e) {
			if ($(e.target).is(MODAL)) {
				this.onClosed();
			}
		},

		/**
		 * Return focus on Escape and keep Tab inside the open modal.
		 *
		 * @param {Event} e Keydown event.
		 */
		onKeydown: function(e) {
			if (!this.$trigger) {
				return;
			}

			if (e.key === 'Escape') {
				this.onClosed();
				return;
			}

			if (e.key !== 'Tab') {
				return;
			}

			// Only the checked radio of a group is a Tab stop.
			var $modal = $(MODAL);
			var $stops = $modal.find('a[href], button, input').filter(':visible').not('input[type="radio"]:not(:checked)');
			var first  = $stops.get(0);
			var last   = $stops.get($stops.length - 1);
			if (!first || !last) {
				return;
			}

			if (!$modal.get(0).contains(document.activeElement)) {
				e.preventDefault();
				(e.shiftKey ? last : first).focus();
			} else if (e.shiftKey && document.activeElement === first) {
				e.preventDefault();
				last.focus();
			} else if (!e.shiftKey && document.activeElement === last) {
				e.preventDefault();
				first.focus();
			}
		},

		/** Clean up after the modal is hidden, however it was closed. */
		onClosed: function() {
			this.abortRequest();
			if (this.$trigger) {
				this.$trigger.trigger('focus');
				this.$trigger = null;
			}
		},

		abortRequest: function() {
			var request = this.request;
			this.request = null;
			if (request) {
				request.abort();
			}
		}
	};

	$(document).ready(function() {
		AIPS.ScheduleRunNow.init();
	});

})(jQuery);

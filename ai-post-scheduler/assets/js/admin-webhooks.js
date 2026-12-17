/**
 * Settings > Integrations: webhook endpoint editor and delivery log.
 *
 * @since 3.10.0
 */
(function($) {
	'use strict';
	window.AIPS = window.AIPS || {};
	var AIPS = window.AIPS;
	var l10n = window.aipsWebhooksL10n || {};

	AIPS.Webhooks = {
		init() {
			if (!$('#aips-webhook-endpoints-list').length) {
				return;
			}
			this.bindEvents();
			this.renderEndpoints(l10n.endpoints || []);
			this.loadDeliveries();
		},

		bindEvents() {
			$(document).on('click', '#aips-add-webhook-btn', this.onAdd.bind(this));
			$(document).on('click', '#aips-save-webhooks-btn', this.onSave.bind(this));
			$(document).on('click', '.aips-test-webhook-btn', this.onTest.bind(this));
			$(document).on('click', '.aips-remove-webhook-btn', this.onRemove.bind(this));
			// Enter in an endpoint field must not submit the surrounding settings form.
			$(document).on('keydown', '#aips-webhook-endpoints-list input', function(e) {
				if (e.key === 'Enter') {
					e.preventDefault();
				}
			});
		},

		request(action, data) {
			return $.ajax({
				url: aipsAjax.ajaxUrl,
				type: 'POST',
				dataType: 'json',
				data: $.extend({ action: action, nonce: aipsAjax.nonce }, data)
			});
		},

		showError(response) {
			var data = response && (response.data || (response.responseJSON && response.responseJSON.data));
			AIPS.Utilities.showToast((data && data.message) || l10n.error, 'error');
		},

		addRow(endpoint) {
			var $row = $($.trim(AIPS.Templates.render('aips-tmpl-webhook-endpoint', {})));

			if (endpoint) {
				$row.attr('data-endpoint-id', endpoint.id);
				['name', 'type', 'url', 'secret', 'access_token'].forEach(function(field) {
					$row.find('[data-field="' + field + '"]').val(endpoint[field]);
				});
				$row.find('[data-field="events"]').val((endpoint.events || []).join(', '));
				$row.find('[data-field="is_active"]').prop('checked', !!endpoint.is_active);
			} else {
				// A test needs a saved endpoint.
				$row.find('.aips-test-webhook-btn').prop('disabled', true);
			}

			$('#aips-webhook-endpoints-list').append($row);
			this.toggleEmpty();
		},

		renderEndpoints(endpoints) {
			var self = this;
			$('#aips-webhook-endpoints-list').empty();
			endpoints.forEach(function(endpoint) {
				self.addRow(endpoint);
			});
			this.toggleEmpty();
		},

		toggleEmpty() {
			$('#aips-webhook-empty').prop('hidden', $('.aips-webhook-endpoint-row').length > 0);
		},

		collect() {
			return $('.aips-webhook-endpoint-row').map(function() {
				var $row = $(this);
				var field = function(name) {
					return $row.find('[data-field="' + name + '"]');
				};

				return {
					id: $row.attr('data-endpoint-id') || 0,
					name: field('name').val(),
					type: field('type').val(),
					url: field('url').val(),
					secret: field('secret').val(),
					access_token: field('access_token').val(),
					events: field('events').val().split(',').map(function(event) {
						return event.trim();
					}).filter(Boolean),
					is_active: field('is_active').is(':checked')
				};
			}).get();
		},

		onAdd() {
			this.addRow();
		},

		onSave(e) {
			var self = this;
			var request = this.request('aips_save_webhooks', { endpoints: JSON.stringify(this.collect()) })
				.done(function(response) {
					if (!response || !response.success) {
						self.showError(response);
						return;
					}
					self.renderEndpoints(response.data.endpoints || []);
					AIPS.Utilities.showToast(l10n.saved, 'success');
				})
				.fail(this.showError.bind(this));

			AIPS.Utilities.withLock($(e.currentTarget), request, { loadingText: l10n.saving });
		},

		onTest(e) {
			var self = this;
			var $button = $(e.currentTarget);
			var id = $button.closest('.aips-webhook-endpoint-row').attr('data-endpoint-id');
			var request = this.request('aips_test_webhook', { endpoint_id: id })
				.done(function(response) {
					if (!response || !response.success) {
						self.showError(response);
						return;
					}
					AIPS.Utilities.showToast(l10n.testSent, 'success');
				})
				.fail(this.showError.bind(this))
				.always(this.loadDeliveries.bind(this));

			AIPS.Utilities.withLock($button, request, { loadingText: l10n.sending });
		},

		onRemove(e) {
			var self = this;
			var $row = $(e.currentTarget).closest('.aips-webhook-endpoint-row');

			AIPS.Utilities.confirm(l10n.removeText, l10n.removeTitle, [
				{ label: l10n.cancel, className: 'aips-btn aips-btn-secondary' },
				{
					label: l10n.removeButton,
					className: 'aips-btn aips-btn-danger',
					action: function() {
						$row.remove();
						self.toggleEmpty();
					}
				}
			]);
		},

		loadDeliveries() {
			this.request('aips_get_webhook_deliveries', { limit: 25 }).done(function(response) {
				if (!response || !response.success) {
					return;
				}
				var rows = (response.data.deliveries || []).map(function(delivery) {
					return AIPS.Templates.render('aips-tmpl-webhook-delivery', $.extend({}, delivery, {
						endpoint: delivery.endpoint_name || '#' + delivery.endpoint_id,
						last_error: delivery.last_error || ''
					}));
				});
				$('#aips-webhook-deliveries-table tbody').html(
					rows.length ? rows.join('') : AIPS.Templates.render('aips-tmpl-webhook-no-deliveries', {})
				);
			});
		}
	};

	$(document).ready(function() { AIPS.Webhooks.init(); });
})(jQuery);

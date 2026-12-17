/**
 * Monetization tab, Blocks view: list, create, edit, enable/disable, delete
 * and preview monetization blocks (comparison tables, lead capture,
 * WooCommerce cross-sell and paywall teasers).
 *
 * Loads lazily the first time the "blocks" sub-view is opened
 * (`aips:monetization:view` event fired by templates/admin/affiliate-links.php).
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */
(function($) {
	'use strict';

	window.AIPS = window.AIPS || {};
	var AIPS = window.AIPS;
	var l10n = window.aipsMonetizationBlocksL10n || {};

	/**
	 * Neutral styles for the preview iframe, so the block is readable
	 * without the site's theme.
	 *
	 * @type {string}
	 */
	var PREVIEW_CSS = 'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;font-size:15px;line-height:1.5;color:#1d2327;margin:12px;}' +
		'.aips-monetization-block{border:1px solid #dcdcde;border-radius:6px;padding:16px;background:#fff;}' +
		'.aips-monetization-block h4{margin:0 0 8px;font-size:17px;}' +
		'.aips-monetization-block table{width:100%;border-collapse:collapse;}' +
		'.aips-monetization-block th,.aips-monetization-block td{border-bottom:1px solid #f0f0f1;padding:8px;text-align:left;}' +
		'.aips-cta-btn{display:inline-block;background:#2271b1;color:#fff;padding:6px 14px;border-radius:4px;text-decoration:none;}';

	AIPS.MonetizationBlocks = {
		initialized: false,
		blocks: [],
		previewTimer: null,
		previewRequest: null,

		/**
		 * Bind events and load the list once.
		 */
		init: function() {
			if (this.initialized || !$('#aips-mblk-view').length) {
				return;
			}
			this.initialized = true;
			this.bindEvents();
			this.load();
		},

		bindEvents: function() {
			$(document).on('click', '#aips-mblk-add-btn, #aips-mblk-empty-add-btn', this.onAdd.bind(this));
			$(document).on('click', '#aips-mblk-refresh-btn, #aips-mblk-retry-btn', this.load.bind(this));
			$(document).on('click', '.aips-mblk-edit', this.onEdit.bind(this));
			$(document).on('click', '.aips-mblk-toggle', this.onToggle.bind(this));
			$(document).on('click', '.aips-mblk-delete', this.onDelete.bind(this));

			$(document).on('click', '.aips-mblk-modal-close', this.closeModal.bind(this));
			$(document).on('click', '#aips-mblk-modal .aips-modal-overlay', this.closeModal.bind(this));
			$(document).on('keydown', this.onModalKeydown.bind(this));
			$(document).on('click', '#aips-mblk-save-btn', this.onSave.bind(this));
			$(document).on('change', '#aips-mblk-type', this.onTypeChange.bind(this));

			$(document).on('click', '#aips-mblk-add-row-btn', this.onAddRow.bind(this));
			$(document).on('click', '.aips-mblk-row-up', this.onMoveRow.bind(this, -1));
			$(document).on('click', '.aips-mblk-row-down', this.onMoveRow.bind(this, 1));
			$(document).on('click', '.aips-mblk-row-remove', this.onRemoveRow.bind(this));

			$(document).on('click', '#aips-mblk-wc-search-btn', this.onProductSearch.bind(this));
			$(document).on('keydown', '#aips-mblk-wc-search', this.onProductSearchKey.bind(this));
			$(document).on('click', '.aips-mblk-wc-pick', this.onProductPick.bind(this));
			$(document).on('change', '#aips-mblk-wc-product-id', this.onProductIdChange.bind(this));

			$(document).on('click', '#aips-mblk-preview-btn', this.refreshPreview.bind(this));
			$(document).on('input change', '#aips-mblk-modal .aips-modal-body :input:not(#aips-mblk-wc-search)', this.schedulePreview.bind(this));
		},

		request: function(action, data) {
			return $.post(window.ajaxurl || l10n.ajaxUrl, $.extend({ action: action, nonce: l10n.nonce }, data || {}));
		},

		errorMessage: function(response) {
			return (response && response.data && response.data.message) || l10n.requestFailed;
		},

		// ------------------------------------------------------------------
		// List
		// ------------------------------------------------------------------

		load: function() {
			var self = this;
			$('#aips-mblk-error-state, #aips-mblk-empty-state').addClass('aips-is-hidden');
			$('#aips-mblk-table').removeClass('aips-is-hidden');
			$('#aips-mblk-tbody').html(AIPS.Templates.render('aips-tmpl-mblk-message-row', { message: l10n.loading }));

			this.request('aips_monetization_blocks_list').done(function(response) {
				if (!response || !response.success) {
					self.showError(self.errorMessage(response));
					return;
				}
				self.blocks = (response.data && response.data.blocks) || [];
				self.renderList();
			}).fail(function() {
				self.showError(l10n.requestFailed);
			});
		},

		showError: function(message) {
			$('#aips-mblk-table').addClass('aips-is-hidden');
			$('#aips-mblk-error-message').text(message);
			$('#aips-mblk-error-state').removeClass('aips-is-hidden');
		},

		renderList: function() {
			var self = this;

			if (!this.blocks.length) {
				$('#aips-mblk-tbody').empty();
				$('#aips-mblk-table').addClass('aips-is-hidden');
				$('#aips-mblk-empty-state').removeClass('aips-is-hidden');
				return;
			}

			$('#aips-mblk-empty-state').addClass('aips-is-hidden');
			$('#aips-mblk-table').removeClass('aips-is-hidden');

			var html = $.map(this.blocks, function(block) {
				var active = parseInt(block.is_active, 10) === 1;
				return AIPS.Templates.render('aips-tmpl-mblk-row', {
					id: block.id,
					name: block.name,
					typeLabel: (l10n.types && l10n.types[block.block_type]) || block.block_type,
					placementLabel: (l10n.placements && l10n.placements[block.placement_position]) || block.placement_position,
					matching: self.matchingSummary(block),
					statusClass: active ? 'aips-badge-success' : 'aips-badge-neutral',
					statusLabel: active ? l10n.active : l10n.inactive,
					editLabel: l10n.edit,
					toggleLabel: active ? l10n.disable : l10n.enable,
					deleteLabel: l10n.deleteLabel
				});
			}).join('');

			$('#aips-mblk-tbody').html(html);
		},

		/**
		 * Plain-text summary of a block's category and keyword rules.
		 *
		 * @param {Object} block Block row.
		 * @return {string}
		 */
		matchingSummary: function(block) {
			var names = $.map(this.parseCategoryIds(block.category_ids), function(id) {
				return (l10n.categories && l10n.categories[id]) || ('#' + id);
			});
			var keywords = $.trim(block.keywords || '');
			var parts = [];

			parts.push(l10n.categoriesPrefix + ' ' + (names.length ? names.join(', ') : l10n.anyCategory));
			parts.push(l10n.keywordsPrefix + ' ' + (keywords ? keywords : l10n.anyKeyword));
			return parts.join(' · ');
		},

		/**
		 * Category IDs are stored as a JSON array, but older rows may hold a
		 * comma list; mirror AIPS_Monetization_Block_Service::normalize_category_ids().
		 *
		 * @param {*} raw Stored value.
		 * @return {number[]}
		 */
		parseCategoryIds: function(raw) {
			var list = raw;
			if (typeof raw === 'string') {
				try {
					list = JSON.parse(raw);
				} catch (e) {
					list = raw.split(/[\s,]+/);
				}
			}
			if (!$.isArray(list)) {
				list = (list === null || list === undefined || list === '') ? [] : [list];
			}
			var seen = {};
			return $.grep($.map(list, function(id) { return parseInt(id, 10) || null; }), function(id) {
				if (!id || seen[id]) {
					return false;
				}
				seen[id] = true;
				return true;
			});
		},

		parseConfig: function(raw) {
			if (raw && typeof raw === 'object') {
				return raw;
			}
			try {
				var parsed = JSON.parse(raw || '{}');
				return (parsed && typeof parsed === 'object') ? parsed : {};
			} catch (e) {
				return {};
			}
		},

		findBlock: function(id) {
			id = parseInt(id, 10);
			for (var i = 0; i < this.blocks.length; i++) {
				if (parseInt(this.blocks[i].id, 10) === id) {
					return this.blocks[i];
				}
			}
			return null;
		},

		onToggle: function(e) {
			var self = this;
			var $btn = $(e.currentTarget);
			var block = this.findBlock($btn.data('id'));
			if (!block) {
				return;
			}

			// The save endpoint replaces every column, so resend the whole row.
			var payload = {
				id: block.id,
				name: block.name,
				block_type: block.block_type,
				placement_position: block.placement_position,
				keywords: block.keywords || '',
				category_ids: this.parseCategoryIds(block.category_ids),
				config_json: JSON.stringify(this.parseConfig(block.config_json)),
				is_active: parseInt(block.is_active, 10) === 1 ? '0' : '1'
			};

			$btn.prop('disabled', true);
			this.request('aips_monetization_block_save', payload).done(function(response) {
				if (!response || !response.success) {
					AIPS.Utilities.showToast(self.errorMessage(response), 'error');
					return;
				}
				AIPS.Utilities.showToast(payload.is_active === '1' ? l10n.enabled : l10n.disabled, 'success');
				self.load();
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.requestFailed, 'error');
			}).always(function() {
				$btn.prop('disabled', false);
			});
		},

		onDelete: function(e) {
			var self = this;
			var block = this.findBlock($(e.currentTarget).data('id'));
			if (!block) {
				return;
			}

			AIPS.Utilities.confirm(l10n.confirmDelete.replace('%s', block.name), l10n.confirmDeleteTitle, [
				{ label: l10n.cancel, className: 'aips-btn aips-btn-secondary' },
				{
					label: l10n.deleteBlock,
					className: 'aips-btn aips-btn-danger-solid',
					action: function() {
						self.request('aips_monetization_block_delete', { id: block.id }).done(function(response) {
							if (!response || !response.success) {
								AIPS.Utilities.showToast(self.errorMessage(response), 'error');
								return;
							}
							AIPS.Utilities.showToast(response.data.message || l10n.deleted, 'success');
							self.load();
						}).fail(function() {
							AIPS.Utilities.showToast(l10n.requestFailed, 'error');
						});
					}
				}
			]);
		},

		// ------------------------------------------------------------------
		// Modal
		// ------------------------------------------------------------------

		onAdd: function() {
			this.openModal(null);
		},

		onEdit: function(e) {
			var block = this.findBlock($(e.currentTarget).data('id'));
			if (block) {
				this.openModal(block);
			}
		},

		resetForm: function() {
			var $modal = $('#aips-mblk-modal');
			$modal.find('input[type="text"], input[type="url"], input[type="number"], input[type="search"], input[type="hidden"], textarea').val('');
			$('#aips-mblk-type').val('comparison_table');
			$('#aips-mblk-placement').val('append');
			$('#aips-mblk-active').prop('checked', true);
			$('#aips-mblk-categories').val([]);
			$('#aips-mblk-rows').empty();
			$('#aips-mblk-wc-results').addClass('aips-is-hidden').empty();
			$('#aips-mblk-wc-product-name').text('');
			this.setPreview('', l10n.previewIntro);
		},

		openModal: function(block) {
			this.resetForm();

			if (block) {
				var config = this.parseConfig(block.config_json);
				$('#aips-mblk-modal-title').text(l10n.editTitle);
				$('#aips-mblk-id').val(block.id);
				$('#aips-mblk-name').val(block.name);
				$('#aips-mblk-type').val(block.block_type);
				$('#aips-mblk-placement').val(block.placement_position);
				$('#aips-mblk-active').prop('checked', parseInt(block.is_active, 10) === 1);
				$('#aips-mblk-categories').val($.map(this.parseCategoryIds(block.category_ids), String));
				$('#aips-mblk-keywords').val(block.keywords || '');
				this.fillConfig(block.block_type, config);
			} else {
				$('#aips-mblk-modal-title').text(l10n.addTitle);
				this.addRow({});
			}

			this.onTypeChange();
			$('#aips-mblk-modal').removeClass('aips-is-hidden').show();
			$('#aips-mblk-name').trigger('focus');

			if (block) {
				this.refreshPreview();
			}
		},

		closeModal: function() {
			if (this.previewRequest) {
				this.previewRequest.abort();
				this.previewRequest = null;
			}
			clearTimeout(this.previewTimer);
			$('#aips-mblk-modal').addClass('aips-is-hidden').hide();
		},

		onTypeChange: function() {
			var type = $('#aips-mblk-type').val();
			$('.aips-mblk-type-section').addClass('aips-is-hidden');
			$('.aips-mblk-type-section[data-type="' + type + '"]').removeClass('aips-is-hidden');
			if (type === 'comparison_table' && !$('#aips-mblk-rows tr').length) {
				this.addRow({});
			}
			this.updateRowsEmpty();
		},

		fillConfig: function(type, config) {
			var self = this;
			switch (type) {
				case 'comparison_table':
					$.each($.isArray(config.rows) ? config.rows : [], function(i, row) {
						self.addRow(row || {});
					});
					break;
				case 'woocommerce':
					$('#aips-mblk-wc-product-id').val(parseInt(config.product_id, 10) > 0 ? parseInt(config.product_id, 10) : '');
					$('#aips-mblk-wc-fallback-title').val(config.fallback_title || '');
					$('#aips-mblk-wc-fallback-url').val(config.fallback_url || '');
					this.lookupProductName();
					break;
				case 'paywall':
					$('#aips-mblk-paywall-heading').val(config.heading || '');
					$('#aips-mblk-paywall-cta-text').val(config.cta_text || '');
					$('#aips-mblk-paywall-cta-url').val(config.cta_url || '');
					break;
				case 'lead_gen':
				default:
					$('#aips-mblk-lead-heading').val(config.heading || '');
					$('#aips-mblk-lead-body').val(config.body || '');
					$('#aips-mblk-lead-cta-text').val(config.cta_text || '');
					$('#aips-mblk-lead-cta-url').val(config.cta_url || '');
					break;
			}
		},

		/**
		 * Build the config object for the selected type. Empty fields are
		 * left out so the service falls back to its own defaults.
		 *
		 * @return {Object}
		 */
		collectConfig: function() {
			var type = $('#aips-mblk-type').val();
			var config = {};
			var put = function(key, selector) {
				var value = $.trim($(selector).val() || '');
				if (value !== '') {
					config[key] = value;
				}
			};

			switch (type) {
				case 'comparison_table':
					config.rows = [];
					$('#aips-mblk-rows .aips-mblk-comparison-row').each(function() {
						var $row = $(this);
						var row = {};
						$.each(['title', 'price', 'cta', 'url'], function(i, key) {
							var value = $.trim($row.find('.aips-mblk-row-' + key).val() || '');
							if (value !== '') {
								row[key] = value;
							}
						});
						if (!$.isEmptyObject(row)) {
							config.rows.push(row);
						}
					});
					break;
				case 'woocommerce':
					var productId = parseInt($('#aips-mblk-wc-product-id').val(), 10);
					if (productId > 0) {
						config.product_id = productId;
					}
					put('fallback_title', '#aips-mblk-wc-fallback-title');
					put('fallback_url', '#aips-mblk-wc-fallback-url');
					break;
				case 'paywall':
					put('heading', '#aips-mblk-paywall-heading');
					put('cta_text', '#aips-mblk-paywall-cta-text');
					put('cta_url', '#aips-mblk-paywall-cta-url');
					break;
				case 'lead_gen':
				default:
					put('heading', '#aips-mblk-lead-heading');
					put('body', '#aips-mblk-lead-body');
					put('cta_text', '#aips-mblk-lead-cta-text');
					put('cta_url', '#aips-mblk-lead-cta-url');
					break;
			}

			return config;
		},

		collectPayload: function() {
			return {
				id: $('#aips-mblk-id').val() || 0,
				name: $.trim($('#aips-mblk-name').val() || ''),
				block_type: $('#aips-mblk-type').val(),
				placement_position: $('#aips-mblk-placement').val(),
				keywords: $.trim($('#aips-mblk-keywords').val() || ''),
				category_ids: $('#aips-mblk-categories').val() || [],
				config_json: JSON.stringify(this.collectConfig()),
				is_active: $('#aips-mblk-active').is(':checked') ? '1' : '0'
			};
		},

		onSave: function() {
			var self = this;
			var payload = this.collectPayload();

			if (!payload.name) {
				AIPS.Utilities.showToast(l10n.nameRequired, 'error');
				$('#aips-mblk-name').trigger('focus');
				return;
			}

			if (payload.block_type === 'comparison_table') {
				var rows = this.collectConfig().rows || [];
				var missingTitle = $.grep(rows, function(row) { return !row.title; }).length > 0;
				if (!rows.length) {
					AIPS.Utilities.showToast(l10n.rowsRequired, 'error');
					return;
				}
				if (missingTitle) {
					AIPS.Utilities.showToast(l10n.rowTitleRequired, 'error');
					return;
				}
			}

			var $btn = $('#aips-mblk-save-btn').prop('disabled', true).text(l10n.saving);
			this.request('aips_monetization_block_save', payload).done(function(response) {
				if (!response || !response.success) {
					AIPS.Utilities.showToast(self.errorMessage(response), 'error');
					return;
				}
				AIPS.Utilities.showToast(response.data.message || l10n.saved, 'success');
				self.closeModal();
				self.load();
			}).fail(function() {
				AIPS.Utilities.showToast(l10n.requestFailed, 'error');
			}).always(function() {
				$btn.prop('disabled', false).text(l10n.saveBlock);
			});
		},

		// ------------------------------------------------------------------
		// Comparison rows
		// ------------------------------------------------------------------

		addRow: function(row) {
			$('#aips-mblk-rows').append(AIPS.Templates.render('aips-tmpl-mblk-comparison-row', {
				title: row.title || '',
				price: row.price || '',
				cta: row.cta || '',
				url: row.url || '',
				titleLabel: l10n.rowTitle,
				priceLabel: l10n.rowPrice,
				ctaLabel: l10n.rowCta,
				urlLabel: l10n.rowUrl,
				ctaPlaceholder: l10n.rowCtaPlaceholder,
				upLabel: l10n.moveUp,
				downLabel: l10n.moveDown,
				removeLabel: l10n.removeRow
			}));
			this.updateRowsEmpty();
		},

		onAddRow: function() {
			this.addRow({});
			$('#aips-mblk-rows tr:last .aips-mblk-row-title').trigger('focus');
		},

		onMoveRow: function(direction, e) {
			var $row = $(e.currentTarget).closest('tr');
			if (direction < 0) {
				$row.prev('tr').before($row);
			} else {
				$row.next('tr').after($row);
			}
			this.schedulePreview();
		},

		onRemoveRow: function(e) {
			$(e.currentTarget).closest('tr').remove();
			this.updateRowsEmpty();
			this.schedulePreview();
		},

		updateRowsEmpty: function() {
			$('#aips-mblk-rows-empty').toggleClass('aips-is-hidden', $('#aips-mblk-rows tr').length > 0);
		},

		// ------------------------------------------------------------------
		// WooCommerce product search
		// ------------------------------------------------------------------

		onProductSearchKey: function(e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				this.onProductSearch();
			}
		},

		onProductSearch: function() {
			var self = this;
			var $results = $('#aips-mblk-wc-results');
			$results.removeClass('aips-is-hidden').html($('<li class="aips-text-muted"></li>').text(l10n.searching));

			this.request('aips_monetization_wc_products', { search: $.trim($('#aips-mblk-wc-search').val() || '') }).done(function(response) {
				if (!response || !response.success) {
					$results.html($('<li class="aips-text-muted"></li>').text(self.errorMessage(response)));
					return;
				}
				var data = response.data || {};
				if (!data.available) {
					$results.html($('<li class="aips-text-muted"></li>').text(data.message || l10n.wcInactive));
					return;
				}
				if (!data.products || !data.products.length) {
					$results.html($('<li class="aips-text-muted"></li>').text(l10n.noProducts));
					return;
				}
				$results.html($.map(data.products, function(product) {
					return AIPS.Templates.render('aips-tmpl-mblk-wc-result', {
						id: product.id,
						name: product.name,
						price: product.price || ''
					});
				}).join(''));
			}).fail(function() {
				$results.html($('<li class="aips-text-muted"></li>').text(l10n.requestFailed));
			});
		},

		onProductPick: function(e) {
			var $btn = $(e.currentTarget);
			$('#aips-mblk-wc-product-id').val($btn.data('id'));
			$('#aips-mblk-wc-product-name').text(l10n.selectedProduct.replace('%s', String($btn.data('name'))));
			$('#aips-mblk-wc-results').addClass('aips-is-hidden').empty();
			this.schedulePreview();
		},

		/**
		 * Clear stale product name text when the product ID input is edited manually.
		 *
		 * @return {void}
		 */
		onProductIdChange: function() {
			$('#aips-mblk-wc-product-name').text('');
		},

		/**
		 * Show the saved product's name under the ID field (WooCommerce only).
		 *
		 * @return {void}
		 */
		lookupProductName: function() {
			var id = parseInt($('#aips-mblk-wc-product-id').val(), 10);
			if (!l10n.wcActive || !(id > 0)) {
				return;
			}
			this.request('aips_monetization_wc_products', { include: [id] }).done(function(response) {
				if (!$('#aips-mblk-modal').is(':visible') || parseInt($('#aips-mblk-wc-product-id').val(), 10) !== id) {
					return;
				}
				if (response && response.success && response.data && response.data.available === false) {
					$('#aips-mblk-wc-product-name').text('');
					return;
				}
				var products = response && response.success && response.data && response.data.products;
				if (products && products.length) {
					$('#aips-mblk-wc-product-name').text(l10n.selectedProduct.replace('%s', products[0].name));
				} else {
					$('#aips-mblk-wc-product-name').text(l10n.productNotFound);
				}
			});
		},

		// ------------------------------------------------------------------
		// Preview
		// ------------------------------------------------------------------

		/**
		 * Close the block modal when Escape is pressed.
		 *
		 * @param {Event} e Keydown event.
		 * @return {void}
		 */
		onModalKeydown: function(e) {
			if (e.key === 'Escape' && $('#aips-mblk-modal').is(':visible')) {
				this.closeModal();
			}
		},

		schedulePreview: function() {
			var self = this;
			if (!$('#aips-mblk-modal').is(':visible')) {
				return;
			}
			clearTimeout(this.previewTimer);
			this.previewTimer = setTimeout(function() {
				if ($('#aips-mblk-modal').is(':visible')) {
					self.refreshPreview();
				}
			}, 600);
		},

		refreshPreview: function() {
			var self = this;
			clearTimeout(this.previewTimer);
			if (this.previewRequest) {
				this.previewRequest.abort();
			}

			var payload = this.collectPayload();
			$('#aips-mblk-preview-status').text(l10n.previewLoading);

			var request = this.request('aips_monetization_block_preview', payload);
			this.previewRequest = request;
			request.done(function(response) {
				if (!response || !response.success) {
					self.setPreview('', self.errorMessage(response));
					return;
				}
				var data = response.data || {};
				if (data.empty) {
					self.setPreview('', l10n.previewEmpty);
					return;
				}
				self.setPreview(data.html || '', l10n.previewIntro);
			}).fail(function(xhr, status) {
				if (status !== 'abort') {
					self.setPreview('', l10n.requestFailed);
				}
			}).always(function() {
				if (self.previewRequest === request) {
					self.previewRequest = null;
				}
			});
		},

		/**
		 * Put rendered block HTML into the sandboxed iframe. The iframe has an
		 * empty sandbox attribute, so nothing in it can run scripts, submit
		 * forms or navigate this page.
		 *
		 * @param {string} html    Server-rendered block HTML.
		 * @param {string} message Status line under the heading.
		 */
		setPreview: function(html, message) {
			var frame = document.getElementById('aips-mblk-preview-frame');
			$('#aips-mblk-preview-status').text(message || '');
			if (!frame) {
				return;
			}
			frame.srcdoc = html ? '<!DOCTYPE html><html><head><meta charset="utf-8"><style>' + PREVIEW_CSS + '</style></head><body>' + html + '</body></html>' : '';
		}
	};

	$(document).on('aips:monetization:view', function(e, view) {
		if (view === 'blocks') {
			AIPS.MonetizationBlocks.init();
		}
	});

})(jQuery);

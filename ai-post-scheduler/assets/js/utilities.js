/**
 * AIPS Shared Utilities
 *
 * Common/shared utility functions used across all AIPS admin pages.
 * Exposes methods under the window.AIPS.Utilities namespace.
 *
 * @package AI_Post_Scheduler
 * @since 1.8.0
 */

(function($) {
    'use strict';

    window.AIPS = window.AIPS || {};

    // Shared constant reused by escapeAttribute — defined once to avoid per-call allocation.
    var AIPS_ATTR_ENTITY_MAP = {
        '&':  '&amp;',
        '"':  '&quot;',
        "'":  '&#039;',
        '<':  '&lt;',
        '>':  '&gt;',
        '\r': '&#13;',
        '\n': '&#10;',
        '\t': '&#9;'
    };

    // Built-in fallback markup for AIPS.Utilities.confirmWithWord(), registered into
    // AIPS.Templates on first use for any admin page that doesn't render its own
    // #aips-tmpl-confirm-word-dialog tag. Kept as a single AIPS.Templates-rendered
    // string (never hand-concatenated) so there is one source of truth for this markup.
    var CONFIRM_WORD_DIALOG_TEMPLATE =
        '<div class="aips-confirm-dialog">' +
        '  <div class="aips-confirm-header"><h3 id="{{headingId}}" class="aips-confirm-heading">{{heading}}</h3></div>' +
        '  <div class="aips-confirm-body">' +
        '    <p class="aips-confirm-message">{{message}}</p>' +
        '    <div style="margin-top:14px; padding:10px 12px; background:#f9f9f9; border:1px solid #e2e4e7; border-radius:4px;">' +
        '      <label for="{{inputId}}" style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">' +
        '        Please type <code style="color:#d63638; font-weight:bold; font-size:14px;">{{requiredWord}}</code> to confirm:' +
        '      </label>' +
        '      <input type="text" id="{{inputId}}" class="aips-form-input aips-confirm-word-input" style="width:100%; font-size:14px; text-transform:uppercase;" autocomplete="off" placeholder="{{requiredWord}}">' +
        '    </div>' +
        '  </div>' +
        '  <div class="aips-confirm-footer">' +
        '    <button type="button" class="aips-btn aips-btn-secondary aips-word-cancel-btn">{{cancelLabel}}</button>' +
        '    <button type="button" class="{{confirmClass}} aips-word-confirm-btn" disabled>{{confirmLabel}}</button>' +
        '  </div>' +
        '</div>';

    AIPS.Templates.register('aips-tmpl-processing-row-indicator', '<span class="aips-row-processing-indicator" role="status" aria-live="polite"><span class="dashicons dashicons-update aips-spin" aria-hidden="true"></span> <span class="aips-processing-label">{{label}}</span></span>');
    AIPS.Templates.register('aips-tmpl-processing-overlay', '<div class="aips-processing-overlay" role="status" aria-live="polite"><span class="dashicons dashicons-update aips-spin aips-processing-spinner" aria-hidden="true"></span><span class="aips-processing-label">{{label}}</span></div>');

    window.AIPS.Utilities = {

        /**
         * Placeholder initialisation hook for the Utilities namespace.
         *
         * Called on `document.ready`. Initializes global action lock.
         */
        init: function() {
            this.initActionLock();
        },

        /**
         * Initialize action lock handlers.
         *
         * Only binds to explicitly marked async forms (`form[data-aips-async]`) and
         * buttons with `[data-aips-lock]`, avoiding blanket interference with native
         * WordPress forms or non-AJAX controls.
         */
        initActionLock: function() {
            var self = this;

            // Blanket block any click on busy or in-flight controls
            $(document).on('click', '.is-busy, [data-aips-in-flight], [disabled]', function(e) {
                if ($(this).data('aips-in-flight') || $(this).hasClass('is-busy')) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                    return false;
                }
            });

            // Handle explicitly marked async forms
            $(document).on('submit', 'form[data-aips-async]', function(e) {
                var $form = $(this);
                if ($form.data('aips-submitting')) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                    return false;
                }

                var $submitBtn = $form.find('input[type="submit"], button[type="submit"]').first();
                if ($submitBtn.length) {
                    $form.data('aips-submitting', true);
                    self.setButtonLoading($submitBtn, true);
                }
            });

            // Handle declarative locked buttons
            $(document).on('click', '[data-aips-lock]', function(e) {
                var $btn = $(this);
                if ($btn.data('aips-in-flight') || $btn.hasClass('is-busy') || $btn.prop('disabled')) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                    return false;
                }

                var href = $btn.attr('href');
                if ($btn.is('a') && (!href || href === '#' || href.indexOf('javascript:') === 0 || $btn.data('aips-prevent-default') || $btn.data('aips-async'))) {
                    e.preventDefault();
                }

                var loadingText = $btn.data('aips-loading-text') || '';
                var timeout = parseInt($btn.data('aips-timeout'), 10) || 30000;
                self.lockButton($btn, timeout, loadingText);
            });
        },

        /**
         * Lock a button in-flight with an automatic safety fallback timeout.
         *
         * @param {jQuery|string|HTMLElement} btn
         * @param {number} [timeout=30000] Fallback timeout in ms (default 30 seconds).
         * @param {string} [loadingLabel] Optional loading text.
         * @param {Object} [opts] Optional settings passed to setButtonLoading.
         * @return {jQuery}
         */
        lockButton: function(btn, timeout, loadingLabel, opts) {
            var $btn = $(btn);
            if (!$btn || !$btn.length || $btn.data('aips-in-flight')) {
                return $btn;
            }

            this.setButtonLoading($btn, true, loadingLabel, opts);

            var fallbackTimeout = typeof timeout === 'number' && timeout > 0 ? timeout : 30000;
            var timer = setTimeout(function() {
                AIPS.Utilities.unlockButton($btn);
            }, fallbackTimeout);

            $btn.data('aips-lock-timer', timer);
            return $btn;
        },

        /**
         * Unlock a specific button and restore its previous state.
         *
         * @param {jQuery|string|HTMLElement} btn
         * @return {jQuery}
         */
        unlockButton: function(btn) {
            return this.setButtonLoading(btn, false);
        },

        /**
         * Execute an asynchronous action with bulletproof button locking and automatic restoration.
         *
         * Accepts a button and either a Promise / jQuery Deferred or an async executor function.
         * Automatically sets button loading state, sets a safety fallback timeout, and guarantees
         * unlocking on success, error, or abort.
         *
         * @param {jQuery|string|HTMLElement} btn
         * @param {Promise|jQuery.Deferred|Function} asyncAction
         * @param {Object} [options]
         * @param {string} [options.loadingText] Optional loading text (e.g. 'Saving...').
         * @param {number} [options.timeout=30000] Safety timeout in ms (default 30 seconds).
         * @param {boolean} [options.isHtml] Whether loadingText is raw HTML.
         * @return {Promise|jQuery.Deferred}
         */
        withLock: function(btn, asyncAction, options) {
            options = options || {};
            var $btn = $(btn);
            var self = this;
            var timeout = options.timeout || 30000;
            var loadingText = options.loadingText || '';
            var opts = { isHtml: options.isHtml || false };

            if ($btn && $btn.length) {
                self.lockButton($btn, timeout, loadingText, opts);
            }

            var promise;
            if (typeof asyncAction === 'function') {
                try {
                    promise = asyncAction();
                } catch (err) {
                    if ($btn && $btn.length) {
                        self.unlockButton($btn);
                    }
                    throw err;
                }
            } else {
                promise = asyncAction;
            }

            if (promise && typeof promise.always === 'function') {
                // jQuery Deferred / jqXHR
                promise.always(function() {
                    if ($btn && $btn.length) {
                        self.unlockButton($btn);
                    }
                });
            } else if (promise && typeof promise.finally === 'function') {
                // Native ES6 Promise
                promise.finally(function() {
                    if ($btn && $btn.length) {
                        self.unlockButton($btn);
                    }
                });
            } else {
                // Synchronous or non-promise return
                if ($btn && $btn.length) {
                    self.unlockButton($btn);
                }
            }

            return promise;
        },

        /**
         * Release all currently locked action buttons and submitting forms.
         */
        releaseAllLockedButtons: function() {
            var self = this;
            $('.is-busy, [data-aips-in-flight]').each(function() {
                self.unlockButton($(this));
            });
            $('form').removeData('aips-submitting');
        },

        /**
         * Displays a toast notification centered ~1/3 down from the top of the screen,
         * aligned to the horizontal center of .aips-page-container when present.
         *
         * Accepts plain text or pre-built HTML (for links). Plain-text messages
         * are auto-escaped; if you pass HTML, set `isHtml` to true.
         *
         * @param {string}  message           - The message to display.
         * @param {string}  [type='info']     - One of 'success', 'error', 'warning', 'info'.
         * @param {Object}  [opts]            - Optional settings.
         * @param {boolean} [opts.isHtml]     - If true, message is inserted as raw HTML.
         * @param {number}  [opts.duration]   - Auto-dismiss delay in ms (0 = no auto-dismiss). Default 6000.
         */
        showToast: function(message, type, opts) {
            var validTypes = ['success', 'error', 'warning', 'info'];
            type = (type && validTypes.indexOf(type) !== -1) ? type : 'info';
            opts = opts || {};
            var duration = opts.duration !== undefined ? opts.duration : 6000;
            var isHtml   = opts.isHtml || false;

            var iconMap = { success: '\u2713', error: '\u2715', warning: '\u26A0', info: '\u2139' };
            var toastIcon = iconMap[type] || '\u2139';

            var $container = $('#aips-toast-container');
            if (!$container.length) {
                $container = $('<div id="aips-toast-container"></div>');
                $('body').append($container);
                AIPS.Utilities._positionToastContainer($container);
            }

            var closeLabel = (window.aipsUtilitiesL10n && aipsUtilitiesL10n.closeLabel) ? aipsUtilitiesL10n.closeLabel : 'Close notification';
            var safeMessage = isHtml ? message : $('<div>').text(message || '').html();

            var $toast = $('<div class="aips-toast ' + type + '">')
              .append('<span class="aips-toast-icon">' + toastIcon + '</span>')
              .append('<div class="aips-toast-message">' + safeMessage + '</div>')
              .append($('<button class="aips-toast-close">&times;</button>').attr('aria-label', closeLabel));

            $container.append($toast);

            $toast.find('.aips-toast-close').on('click', function() {
                $toast.addClass('closing');
                setTimeout(function() { $toast.remove(); }, 300);
            });

            if (duration > 0) {
                setTimeout(function() {
                    if ($toast.parent().length) {
                        $toast.addClass('closing');
                        setTimeout(function() { $toast.remove(); }, 300);
                    }
                }, duration);
            }
        },

        /**
         * Aligns the toast container's horizontal center to .aips-page-container
         * (or #wpcontent as a fallback) so toasts appear centered within the
         * plugin's content area rather than the full viewport.
         *
         * Also attaches a debounced window resize listener so the position stays
         * correct if the browser window is resized or the sidebar is toggled.
         *
         * @param {jQuery} $container - The #aips-toast-container element.
         * @private
         */
        _positionToastContainer: function($container) {
            var self = this;

            /**
             * Recalculate and apply the horizontal centre position of the
             * toast container based on the current bounding rect of the
             * `.aips-page-container` element (or `#wpcontent` as a fallback).
             *
             * Called immediately and again on every debounced `resize` event so
             * the container stays centred when the window or admin sidebar changes
             * size.
             *
             * @private
             */
            function reposition() {
                var el = document.querySelector('.aips-page-container') ||
                         document.getElementById('wpcontent');
                if (!el) { return; }
                var rect = el.getBoundingClientRect();
                $container.css('left', Math.round(rect.left + rect.width / 2) + 'px');
            }

            reposition();

            var resizeTimer;
            $(window).off('resize.aips-toast').on('resize.aips-toast', function() {
                clearTimeout(resizeTimer);
                resizeTimer = setTimeout(reposition, 100);
            });
        },

        /**
         * Shows a styled modal confirmation dialog.
         *
         * Replaces the native browser confirm() with a non-blocking, styled modal.
         * The caller provides an action callback on the relevant button.
         *
         * @param {string} message            - The message/body text to display.
         * @param {string} [heading='Notice'] - The modal heading/title.
         * @param {Array}  [buttons]          - Array of button config objects. Each object may contain:
         *   @param {string}   buttons[].label     - Button label text.
         *   @param {string}   [buttons[].className] - CSS class(es) for the button (e.g. 'aips-btn aips-btn-danger-solid').
         *   @param {Function} [buttons[].action]   - Callback invoked when this button is clicked.
         *                                            If omitted the modal simply closes.
         *
         * @example
         * // Simple one-button alert
         * AIPS.Utilities.confirm('Something happened.');
         *
         * @example
         * // Delete confirmation
         * AIPS.Utilities.confirm(
         *     "You're about to delete this item. Are you sure?",
         *     'Notice',
         *     [
         *         { label: 'No, cancel',  className: 'aips-btn aips-btn-secondary' },
         *         { label: 'Yes, delete', className: 'aips-btn aips-btn-danger-solid', action: function() { doDelete(); } }
         *     ]
         * );
         */
        confirm: function(message, heading, buttons) {
            heading = heading || 'Notice';

            if (!buttons || !buttons.length) {
                buttons = [
                    { label: 'OK', className: 'aips-btn aips-btn-primary' }
                ];
            }


            var headingId = 'aips-confirm-heading-' + Date.now() + '-' + Math.floor(Math.random() * 1000000);

            // Build the overlay
            var $overlay = $('<div></div>')
                .addClass('aips-confirm-overlay')
                .attr({ role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': headingId });

            var $dialog = $('<div class="aips-confirm-dialog"></div>');

            var $header = $('<div class="aips-confirm-header"></div>')
                .append($('<h3></h3>').attr({ id: headingId, 'class': 'aips-confirm-heading' }).text(heading));

            var $body = $('<div class="aips-confirm-body"></div>')
                .append($('<p class="aips-confirm-message"></p>').text(message));

            var $footer = $('<div class="aips-confirm-footer"></div>');

            /**
             * Animate the dialog overlay out and remove it from the DOM.
             *
             * Also unbinds the `keydown.aips-confirm` event handler that was
             * registered to close the dialog on Escape.
             *
             * @private
             */
            function closeDialog() {
                $overlay.addClass('aips-confirm-closing');
                setTimeout(function() { $overlay.remove(); }, 200);
                $(document).off('keydown.aips-confirm');
            }

            $.each(buttons, function(i, btn) {
                var label     = btn.label     || btn.text  || 'OK';
                var className = btn.className || btn.class || 'aips-btn aips-btn-secondary';
                var action    = typeof btn.action === 'function' ? btn.action : (typeof btn.callback === 'function' ? btn.callback : null);

                var $btn = $('<button type="button"></button>')
                    .addClass(className)
                    .text(label);

                $btn.on('click', function() {
                    closeDialog();
                    if (action) {
                        action();
                    }
                });

                $footer.append($btn);
            });

            $dialog.append($header, $body, $footer);
            $overlay.append($dialog);
            $('body').append($overlay);

            // Focus the first button for accessibility
            $footer.find('button').first().trigger('focus');

            // Close on Escape key
            $(document).on('keydown.aips-confirm', function(e) {
                if (e.key === 'Escape') {
                    closeDialog();
                }
            });

            // Close when clicking the backdrop (outside the dialog)
            $overlay.on('click', function(e) {
                if ($(e.target).is($overlay)) {
                    closeDialog();
                }
            });
        },

        /**
         * Display a destructive action confirmation modal requiring the user to type
         * a specific confirmation word (e.g., 'PURGE', 'DELETE') to unlock the confirm button.
         *
         * Uses AIPS.Templates if 'aips-tmpl-confirm-word-dialog' template is available,
         * or dynamically constructs the accessible modal structure.
         *
         * @param {Object}   options                    Configuration options.
         * @param {string}   [options.heading]          Dialog title.
         * @param {string}   options.message            Explanation / warning message.
         * @param {string}   [options.word='PURGE']     Required confirmation word.
         * @param {string}   [options.confirmLabel]     Confirm button text (default: "Confirm").
         * @param {string}   [options.cancelLabel]      Cancel button text (default: "Cancel").
         * @param {string}   [options.confirmClass]     Button class (default: "aips-btn aips-btn-danger-solid").
         * @param {Function} [options.onConfirm]        Optional callback when confirmed.
         * @param {Function} [options.onCancel]         Optional callback when canceled.
         * @return {Promise<boolean>} Resolves true when confirmed, false when canceled.
         */
        confirmWithWord: function(options) {
            options = options || {};
            var heading      = options.heading || 'Confirm Destructive Action';
            var message      = options.message || 'This action cannot be undone.';
            var requiredWord = (options.word || 'PURGE').toUpperCase();
            var confirmLabel = options.confirmLabel || 'Confirm';
            var cancelLabel  = options.cancelLabel || 'Cancel';
            var confirmClass = options.confirmClass || 'aips-btn aips-btn-danger-solid';

            return new Promise(function(resolve) {
                var dialogId  = 'aips-word-confirm-' + Date.now();
                var headingId = dialogId + '-heading';
                var inputId   = dialogId + '-input';

                var $overlay = $('<div></div>')
                    .addClass('aips-confirm-overlay')
                    .attr({ role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': headingId });

                // Ensure a template is available under this ID even on pages that
                // don't render #aips-tmpl-confirm-word-dialog themselves (this is a
                // shared utility, not tied to one admin page) — register the
                // built-in markup once rather than hand-concatenating HTML here.
                if (!AIPS.Templates.has('aips-tmpl-confirm-word-dialog')) {
                    AIPS.Templates.register('aips-tmpl-confirm-word-dialog', CONFIRM_WORD_DIALOG_TEMPLATE);
                }

                var html = AIPS.Templates.renderRaw('aips-tmpl-confirm-word-dialog', {
                    headingId:    headingId,
                    heading:      AIPS.Templates.escape(heading),
                    message:      AIPS.Templates.escape(message),
                    inputId:      inputId,
                    requiredWord: AIPS.Templates.escape(requiredWord),
                    confirmLabel: AIPS.Templates.escape(confirmLabel),
                    cancelLabel:  AIPS.Templates.escape(cancelLabel),
                    confirmClass: confirmClass
                });

                $overlay.html(html);
                $('body').append($overlay);

                var $input      = $overlay.find('#' + inputId).length ? $overlay.find('#' + inputId) : $overlay.find('.aips-confirm-word-input');
                var $confirmBtn = $overlay.find('.aips-word-confirm-btn');
                var $cancelBtn  = $overlay.find('.aips-word-cancel-btn');

                function closeDialog(result) {
                    $overlay.addClass('aips-confirm-closing');
                    setTimeout(function() { $overlay.remove(); }, 200);
                    $(document).off('keydown.' + dialogId);
                    if (result) {
                        if (typeof options.onConfirm === 'function') {
                            options.onConfirm();
                        }
                        resolve(true);
                    } else {
                        if (typeof options.onCancel === 'function') {
                            options.onCancel();
                        }
                        resolve(false);
                    }
                }

                $input.on('input keyup', function() {
                    var val = $(this).val().trim().toUpperCase();
                    if (val === requiredWord) {
                        $confirmBtn.prop('disabled', false);
                    } else {
                        $confirmBtn.prop('disabled', true);
                    }
                });

                $confirmBtn.on('click', function() {
                    if (!$confirmBtn.prop('disabled')) {
                        closeDialog(true);
                    }
                });

                $cancelBtn.on('click', function() {
                    closeDialog(false);
                });

                $(document).on('keydown.' + dialogId, function(e) {
                    if (e.key === 'Escape') {
                        closeDialog(false);
                    } else if (e.key === 'Enter' && !$confirmBtn.prop('disabled')) {
                        closeDialog(true);
                    }
                });

                $overlay.on('click', function(e) {
                    if ($(e.target).is($overlay)) {
                        closeDialog(false);
                    }
                });

                setTimeout(function() {
                    $input.trigger('focus');
                }, 100);
            });
        },

        /**
         * Display a modal dialog with optional form inputs.
         *
         * This is a more flexible version of `confirm()` that supports form inputs.
         * Form field values are collected and passed to button action callbacks.
         *
         * @param {Object} options - Configuration object.
         * @param {string} options.heading - Modal heading/title.
         * @param {string} [options.message] - Optional message to display above form fields.
         * @param {Array} [options.fields] - Array of form field config objects. Each may contain:
         *   @param {string}   fields[].type        - Input type: 'text', 'number', 'select', 'textarea', 'checkbox'.
         *   @param {string}   fields[].name        - Field name (used as key in formData object passed to callbacks).
         *   @param {string}   fields[].label       - Label text for the field.
         *   @param {string}   [fields[].id]        - Optional input ID (auto-generated if not provided).
         *   @param {string}   [fields[].className] - Optional CSS class(es) for the input.
         *   @param {*}        [fields[].value]     - Default/initial value.
         *   @param {string}   [fields[].placeholder] - Placeholder text.
         *   @param {string}   [fields[].description] - Helper text shown below the field.
         *   @param {number}   [fields[].min]       - Min value (for number inputs).
         *   @param {number}   [fields[].max]       - Max value (for number inputs).
         *   @param {Array}    [fields[].options]   - Array of {value, label} objects (for select inputs).
         *   @param {boolean}  [fields[].required]  - Whether field is required.
         *   @param {Function} [fields[].validate]  - Custom validation function(value). Return error message string or null if valid.
         * @param {Array} options.buttons - Array of button config objects. Each may contain:
         *   @param {string}   buttons[].label            - Button label text.
         *   @param {string}   [buttons[].className]      - CSS class(es) for the button.
         *   @param {Function} [buttons[].action]         - Callback invoked with formData object: action(formData).
         *   @param {boolean}  [buttons[].submit]         - If true, validates form before calling action.
         *   @param {boolean}  [buttons[].closeAfterAction] - If true (default), closes modal before calling action.
         *
         * @example
         * AIPS.Utilities.showModal({
         *     heading: 'Generate Posts',
         *     message: 'How many posts would you like to generate?',
         *     fields: [
         *         {
         *             type: 'number',
         *             name: 'quantity',
         *             label: 'Number of Posts',
         *             value: 3,
         *             min: 1,
         *             max: 10,
         *             required: true
         *         }
         *     ],
         *     buttons: [
         *         { label: 'Cancel', className: 'aips-btn aips-btn-primary' },
         *         {
         *             label: 'Generate',
         *             className: 'aips-btn aips-btn-author-posts',
         *             submit: true,
         *             action: function(formData) {
         *                 console.log('Quantity:', formData.quantity);
         *             }
         *         }
         *     ]
         * });
         */
        showModal: function(options) {
            options = options || {};
            var heading = options.heading || 'Notice';
            var message = options.message || '';
            var fields  = options.fields  || [];
            var buttons = options.buttons || [{ label: 'OK', className: 'aips-btn aips-btn-primary' }];

            var headingId = 'aips-modal-heading-' + Date.now() + '-' + Math.floor(Math.random() * 1000000);
            var uniqueId  = Date.now() + '-' + Math.floor(Math.random() * 1000000);

            // Build the overlay
            var $overlay = $('<div></div>')
                .addClass('aips-confirm-overlay')
                .attr({ role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': headingId });

            var $dialog = $('<div class="aips-confirm-dialog"></div>');

            var $header = $('<div class="aips-confirm-header"></div>')
                .append($('<h3></h3>').attr({ id: headingId, 'class': 'aips-confirm-heading' }).text(heading));

            var $body = $('<div class="aips-confirm-body"></div>');

            if (message) {
                $body.append($('<p class="aips-confirm-message"></p>').text(message));
            }

            // Build form fields
            var fieldMap = {}; // Map field names to jQuery input elements

            $.each(fields, function(i, field) {
                var fieldId = field.id || ('aips-modal-field-' + uniqueId + '-' + i);
                var fieldName = field.name || ('field_' + i);
                var fieldType = field.type || 'text';

                var $formGroup = $('<div class="form-group"></div>')
                    .css({ marginTop: i > 0 ? '15px' : '10px' });

                var $label = $('<label></label>')
                    .attr('for', fieldId)
                    .text(field.label || fieldName);

                if (field.required) {
                    $label.append(' <span style="color: #d63638;">*</span>');
                }

                $formGroup.append($label);

                var $input;

                if (fieldType === 'select') {
                    $input = $('<select></select>')
                        .attr('id', fieldId)
                        .css({ width: '100%', padding: '8px', marginTop: '5px' });

                    if (field.options && field.options.length) {
                        $.each(field.options, function(j, opt) {
                            var $option = $('<option></option>')
                                .val(opt.value)
                                .text(opt.label || opt.value);
                            if (opt.value === field.value) {
                                $option.attr('selected', 'selected');
                            }
                            $input.append($option);
                        });
                    }
                } else if (fieldType === 'textarea') {
                    $input = $('<textarea></textarea>')
                        .attr('id', fieldId)
                        .css({ width: '100%', padding: '8px', marginTop: '5px', minHeight: '80px' })
                        .val(field.value || '');

                    if (field.placeholder) {
                        $input.attr('placeholder', field.placeholder);
                    }
                } else if (fieldType === 'checkbox') {
                    $input = $('<input type="checkbox" />')
                        .attr('id', fieldId)
                        .css({ marginTop: '5px' });

                    if (field.value) {
                        $input.prop('checked', true);
                    }
                } else {
                    // text, number, email, etc.
                    $input = $('<input />')
                        .attr({ type: fieldType, id: fieldId })
                        .css({ width: '100%', padding: '8px', marginTop: '5px' })
                        .val(field.value || '');

                    if (field.placeholder) {
                        $input.attr('placeholder', field.placeholder);
                    }
                    if (fieldType === 'number') {
                        if (field.min !== undefined) {
                            $input.attr('min', field.min);
                        }
                        if (field.max !== undefined) {
                            $input.attr('max', field.max);
                        }
                    }
                }

                if (field.className) {
                    $input.addClass(field.className);
                }

                // Store reference for later retrieval
                fieldMap[fieldName] = {
                    $input: $input,
                    type: fieldType,
                    required: field.required || false,
                    validate: field.validate || null
                };

                $formGroup.append($input);

                if (field.description) {
                    $formGroup.append(
                        $('<p class="description"></p>')
                            .css({ marginTop: '6px' })
                            .text(field.description)
                    );
                }

                $body.append($formGroup);
            });

            var $footer = $('<div class="aips-confirm-footer"></div>');

            var keydownNamespace = 'keydown.aips-modal-' + uniqueId;

            function closeDialog() {
                $overlay.addClass('aips-confirm-closing');
                setTimeout(function() { $overlay.remove(); }, 200);
                $(document).off(keydownNamespace);
            }

            /**
             * Collect form field values into an object.
             * @returns {Object} Object with field names as keys and input values as values.
             */
            function getFormData() {
                var formData = {};
                $.each(fieldMap, function(fieldName, fieldInfo) {
                    var val;
                    if (fieldInfo.type === 'checkbox') {
                        val = fieldInfo.$input.prop('checked');
                    } else if (fieldInfo.type === 'number') {
                        val = parseFloat(fieldInfo.$input.val());
                        if (isNaN(val)) {
                            val = null;
                        }
                    } else {
                        val = fieldInfo.$input.val();
                    }
                    formData[fieldName] = val;
                });
                return formData;
            }

            /**
             * Validate all form fields.
             * @returns {string|null} Error message if validation fails, null if all valid.
             */
            function validateForm() {
                var firstError = null;

                $.each(fieldMap, function(fieldName, fieldInfo) {
                    if (firstError) {
                        return; // already found error
                    }

                    var val = fieldInfo.type === 'checkbox' ? fieldInfo.$input.prop('checked') : fieldInfo.$input.val();

                    // Required validation
                    if (fieldInfo.required) {
                        var labelText = fieldInfo.$input.prev('label').text() || fieldName;
                        var requiredTpl = (window.aipsUtilitiesL10n && aipsUtilitiesL10n.fieldRequired) || '%s is required.';
                        var requiredMsg = requiredTpl.replace('%s', labelText);

                        if (fieldInfo.type === 'checkbox') {
                            if (!val) {
                                firstError = requiredMsg;
                                return;
                            }
                        } else {
                            if (!val || (typeof val === 'string' && val.trim() === '')) {
                                firstError = requiredMsg;
                                return;
                            }
                        }
                    }

                    // Custom validation
                    if (fieldInfo.validate && typeof fieldInfo.validate === 'function') {
                        var error = fieldInfo.validate(val);
                        if (error) {
                            firstError = error;
                            return;
                        }
                    }
                });

                return firstError;
            }

            // Build buttons
            $.each(buttons, function(i, btn) {
                var label            = btn.label            || 'OK';
                var className        = btn.className        || 'aips-btn aips-btn-secondary';
                var action           = typeof btn.action === 'function' ? btn.action : null;
                var submit           = btn.submit           || false;
                var closeAfterAction = btn.closeAfterAction !== undefined ? btn.closeAfterAction : true;

                var $btn = $('<button type="button"></button>')
                    .addClass(className)
                    .text(label);

                $btn.on('click', function() {
                    if (submit) {
                        // Validate form before calling action
                        var error = validateForm();
                        if (error) {
                            AIPS.Utilities.showToast(error, 'error');
                            return;
                        }
                    }

                    if (action) {
                        var formData = getFormData();
                        if (closeAfterAction) {
                            closeDialog();
                        }
                        action(formData);
                    } else {
                        closeDialog();
                    }
                });

                $footer.append($btn);
            });

            $dialog.append($header, $body, $footer);
            $overlay.append($dialog);
            $('body').append($overlay);

            // Focus the first input or first button for accessibility
            if (fields.length > 0 && fieldMap[fields[0].name]) {
                setTimeout(function() {
                    fieldMap[fields[0].name].$input.trigger('focus');
                    if (fieldMap[fields[0].name].type !== 'checkbox') {
                        fieldMap[fields[0].name].$input.trigger('select');
                    }
                }, 100);
            } else {
                $footer.find('button').first().trigger('focus');
            }

            // Close on Escape key
            $(document).on(keydownNamespace, function(e) {
                if (e.key === 'Escape') {
                    closeDialog();
                }
            });

            // Close when clicking the backdrop (outside the dialog)
            $overlay.on('click', function(e) {
                if ($(e.target).is($overlay)) {
                    closeDialog();
                }
            });
        },

        /**
		 * Show feedback in the wizard notice region and toast system.
		 *
		 * @param {string} type    Notice type: success, error, warning, or info.
		 * @param {string} message Plain-text notice message.
		 * @return {void}
		 */
		showNotice: function(arg1, arg2) {
			var validTypes = ['success', 'error', 'warning', 'info'];
			var type = 'info';
			var message = '';

			if (typeof arg1 === 'string' && validTypes.indexOf(arg1.toLowerCase()) !== -1) {
				type = arg1.toLowerCase();
				message = arg2 || '';
			} else if (typeof arg2 === 'string' && validTypes.indexOf(arg2.toLowerCase()) !== -1) {
				type = arg2.toLowerCase();
				message = arg1 || '';
			} else {
				message = arg1 || '';
				type = 'info';
			}

			var noticeClass = type === 'success' ? 'notice notice-success' : (type === 'warning' ? 'notice notice-warning' : (type === 'info' ? 'notice notice-info' : 'notice notice-error'));
			var $notice = $(document.createElement('div')).addClass(noticeClass);
			var $message = $(document.createElement('p')).text(this.sanitizePlainText(message));

			$('#aips-campaign-wizard-notice').empty().append($notice.append($message));
			this.showToast(message, type);
		},

        /**
         * Opens a non-dismissable progress-bar modal to give feedback during a
         * long-running async operation (e.g. bulk post generation).
         *
         * The bar advances linearly from 0 % to a configurable `stallAt`
         * percentage over `totalSeconds`. Once the caller invokes `complete()`,
         * the bar jumps to 100 %, the status line updates, and the modal
         * auto-closes after a short pause.
         *
         * @param {Object} options
         * @param {string}   [options.title]        - Modal heading.  Defaults to 'Processing…'.
         * @param {string}   [options.message]       - Subtitle / description shown below the heading.
         * @param {number}   [options.totalSeconds]  - Estimated total duration in seconds. Default 30.
         * @param {number}   [options.stallAt]       - Percentage at which the bar pauses to wait for
         *                                             the real completion signal (0–99). Default 92.
         *
         * @returns {{ complete: function(string, string): void,
         *             cancel:   function(): void }}
         *   `complete(message, type)` — jump the bar to 100 %, show `message`, close after 1.2 s.
         *   `cancel()`               — close the modal immediately without animation.
         *
         * @example
         * var ctrl = AIPS.Utilities.showProgressBar({
         *     title:        'Generating Posts',
         *     message:      'Please wait…',
         *     totalSeconds: 60
         * });
         *
         * $.ajax({ ... }).always(function(resp) {
         *     var ok = resp && resp.success;
         *     ctrl.complete(
         *         ok ? 'Done!' : 'Finished with errors.',
         *         ok ? 'success' : 'warning'
         *     );
         * });
         */
        showProgressBar: function(options) {
            options = options || {};

            // Use caller-supplied strings → aipsUtilitiesL10n (always available on every
            // AIPS admin page) → bare English fallbacks.  Never couple to aipsAuthorsL10n.
            var l10n = options.l10n || window.aipsUtilitiesL10n || {};

            var title        = options.title        || 'Processing…';
            var message      = options.message      || '';
            var totalSeconds = options.totalSeconds  > 0 ? options.totalSeconds : 30;
            var stallAt      = (options.stallAt !== undefined) ? options.stallAt : 92;

            stallAt = Math.min(Math.max(stallAt, 10), 99);

            // ── Build DOM ──────────────────────────────────────────────────
            var headingId = 'aips-progress-heading-' + Date.now() + '-' + Math.floor(Math.random() * 1e6);

            // The overlay is a modal container; aria-live does NOT belong here
            // (it would cause every descendant text change to be announced).
            var $overlay = $('<div></div>')
                .addClass('aips-confirm-overlay aips-progress-overlay')
                .attr({ role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': headingId });

            var $dialog = $('<div class="aips-confirm-dialog aips-progress-dialog"></div>');

            var $header = $('<div class="aips-confirm-header"></div>')
                .append($('<h3></h3>').attr({ id: headingId, 'class': 'aips-confirm-heading' }).text(title));

            var $body = $('<div class="aips-confirm-body aips-progress-body"></div>');

            if (message) {
                $body.append($('<p class="aips-confirm-message aips-progress-description"></p>').text(message));
            }

            var $barWrap = $('<div class="aips-progress-bar-wrap"></div>');
            var $barFill = $('<div class="aips-progress-bar-fill"></div>')
                .attr({
                    role: 'progressbar',
                    'aria-valuemin': '0',
                    'aria-valuemax': '100',
                    'aria-valuenow': '0'
                })
                .css('width', '0%');
            $barWrap.append($barFill);
            $body.append($barWrap);

            // Visual-only countdown (updated every 500 ms, no aria-live).
            var $statusLine = $('<p class="aips-progress-status"></p>');
            $body.append($statusLine);

            // Separate hidden live region updated at most every 5 s so screen
            // readers get occasional progress announcements without being spammed.
            var $liveRegion = $('<span class="screen-reader-text" aria-live="polite" aria-atomic="true"></span>');
            $body.append($liveRegion);

            $dialog.append($header, $body);
            $overlay.append($dialog);
            $('body').append($overlay);

            // Move keyboard focus into the dialog when it opens.
            $dialog.attr('tabindex', '-1');
            setTimeout(function() {
                $dialog.focus();
            }, 0);

            // ── Timer helpers ──────────────────────────────────────────────
            var startTime        = Date.now();
            var tickInterval;
            var closed           = false;
            var overdue          = false; // true once the estimated time has elapsed
            var lastAnnounceTime = 0;
            var ANNOUNCE_INTERVAL_MS = 5000; // announce to screen readers at most every 5 s

            function tick() {
                if (closed) { return; }

                var elapsed   = (Date.now() - startTime) / 1000;
                var remaining = Math.max(0, totalSeconds - elapsed);

                // Once the estimated time has elapsed, switch to indeterminate mode.
                if (remaining <= 0) {
                    if (!overdue) {
                        overdue = true;
                        $barFill
                            .css('width', '100%')
                            .attr('aria-valuenow', '100')
                            .addClass('aips-progress-bar-fill--indeterminate');
                        var overdueMsg = l10n.takingLonger || 'Taking a little bit longer than expected…';
                        $statusLine.text(overdueMsg);
                        $liveRegion.text(overdueMsg); // Announce to screen readers.
                    }
                    return;
                }

                var progress = Math.min((elapsed / totalSeconds) * 100, stallAt);
                var pct      = progress.toFixed(1);

                $barFill.css('width', pct + '%').attr('aria-valuenow', Math.round(progress));

                var tpl      = l10n.estimatedTimeRemaining || 'Estimated time remaining: %s';
                var timeText = tpl.replace('%s', AIPS.DateTime.formatCountdown(remaining, l10n));

                // Update the visible countdown on every tick.
                $statusLine.text(timeText);

                // Only update the screen-reader live region every 5 s.
                var now = Date.now();
                if (now - lastAnnounceTime >= ANNOUNCE_INTERVAL_MS) {
                    $liveRegion.text(timeText);
                    lastAnnounceTime = now;
                }
            }

            tickInterval = setInterval(tick, 500);
            tick(); // Immediate first paint

            // ── Public controller ──────────────────────────────────────────
            /**
             * Signal that the operation has finished.
             *
             * @param {string} [completionMessage] - Optional text shown to the user.
             * @param {string} [type]              - 'success' | 'warning' | 'error'. Unused visually
             *                                       but available for future styling.
             */
            function complete(completionMessage, type) {
                if (closed) { return; }
                clearInterval(tickInterval);
                $barFill
                    .removeClass('aips-progress-bar-fill--indeterminate')
                    .css('width', '100%')
                    .attr('aria-valuenow', '100');

                var msg = completionMessage || l10n.generationComplete || 'Generation complete!';
                $statusLine.text(msg);
                $liveRegion.text(msg); // Announce completion immediately.

                // Close the modal after a short pause so the user sees 100%.
                setTimeout(function() { cancel(); }, 1200);
            }

            /**
             * Close (remove) the modal immediately, cancelling any pending timer.
             */
            function cancel() {
                if (closed) { return; }
                closed = true;
                clearInterval(tickInterval);
                $overlay.addClass('aips-confirm-closing');
                setTimeout(function() { $overlay.remove(); }, 200);
            }

            return { complete: complete, cancel: cancel };
        },

        // ── Action-state helpers ────────────────────────────────────────────────

        /**
         * Puts a button into a loading state.
         *
         * Saves the button's current HTML to a private data attribute so that
         * `resetButton()` can restore it exactly, then disables the button and
        /**
         * Set or reset the visual and functional loading state on a button.
         *
         * Supports both:
         * - setButtonLoading($btn, true/false, loadingLabel, opts)
         * - setButtonLoading($btn, loadingLabel, opts)  (defaults to true)
         *
         * When entering loading state:
         * - Saves original HTML and disabled state in jQuery data cache.
         * - Disables the button, marks in-flight, and adds '.is-busy'.
         * - Injects a rotating Dashicon spinner with loading text.
         *
         * When exiting loading state:
         * - Restores original HTML and original disabled state.
         * - Removes '.is-busy' and clears in-flight flags and timers.
         *
         * @param {jQuery|string|HTMLElement} btn          - The button element to update.
         * @param {string|boolean}           loadingLabel - The loading text or boolean toggle.
         * @param {Object|string}            [opts]       - Optional settings or loading text if param 2 is boolean.
         * @return {jQuery}
         */
        setButtonLoading: function(btn, loadingLabel, opts) {
            var $btn = $(btn);
            if (!$btn || !$btn.length) {
                return $btn;
            }

            var isLoading = true;
            var text = '';
            var options = {};

            if (typeof loadingLabel === 'boolean') {
                isLoading = loadingLabel;
                if (typeof opts === 'string') {
                    text = opts;
                } else if (opts && typeof opts === 'object') {
                    options = opts;
                    text = options.text || options.label || '';
                }
            } else if (typeof loadingLabel === 'string') {
                isLoading = true;
                text = loadingLabel;
                options = opts || {};
            } else if (loadingLabel && typeof loadingLabel === 'object') {
                isLoading = true;
                options = loadingLabel;
                text = options.text || options.label || '';
            }

            if (isLoading) {
                if ($btn.data('aips-in-flight')) {
                    return $btn;
                }

                $btn.data('aips-btn-original', $btn.html());
                $btn.data('aips-original-disabled', $btn.prop('disabled'));
                $btn.data('aips-in-flight', true);
                $btn.addClass('is-busy');
                $btn.prop('disabled', true);

                if (text) {
                    if (options.isHtml || text.indexOf('<') !== -1) {
                        $btn.html(text);
                    } else {
                        var safeText = $('<div>').text(text).html();
                        $btn.html('<span class="dashicons dashicons-update aips-spin" aria-hidden="true"></span> ' + safeText);
                    }
                } else if (!$btn.find('.aips-spin').length) {
                    $btn.prepend('<span class="dashicons dashicons-update aips-spin" aria-hidden="true"></span> ');
                }

                var $form = $btn.closest('form');
                if ($form.length) {
                    $form.data('aips-submitting', true);
                }
            } else {
                var timer = $btn.data('aips-lock-timer');
                if (timer) {
                    clearTimeout(timer);
                    $btn.removeData('aips-lock-timer');
                }

                var original = $btn.data('aips-btn-original');
                if (original !== undefined) {
                    $btn.html(original);
                    $btn.removeData('aips-btn-original');
                }

                var origDisabled = $btn.data('aips-original-disabled');
                $btn.prop('disabled', origDisabled !== undefined ? origDisabled : false);
                $btn.removeData('aips-original-disabled');

                var $parentForm = $btn.closest('form');
                if ($parentForm.length) {
                    $parentForm.removeData('aips-submitting');
                }

                $btn.removeData('aips-in-flight');
                $btn.removeClass('is-busy');
            }

            return $btn;
        },

        /**
         * Restores a button that was disabled by `setButtonLoading()`.
         *
         * Re-enables the element and restores its original HTML (saved by
         * `setButtonLoading()`). Safe to call even if `setButtonLoading()` was
         * never called — the button will simply be re-enabled with no label change.
         *
         * @param {jQuery|string|HTMLElement} btn - The button element to reset.
         * @return {jQuery}
         */
        resetButton: function(btn) {
            return this.setButtonLoading(btn, false);
        },

        /**
         * Set or reset the visual processing state on cards, table rows, or containers.
         *
         * For cards/panels: mounts a semi-transparent frosted overlay with a spinning icon and status label.
         * For table rows (tr): adds .is-processing class and appends an inline status indicator in the primary column.
         * Also disables child checkboxes, inputs, and buttons to prevent duplicate interaction.
         *
         * @param {jQuery|string|HTMLElement} elements - Card(s) or table row(s).
         * @param {boolean} [isProcessing=true] - Whether to apply or remove the processing state.
         * @param {Object} [options] - Options.
         * @param {string} [options.label] - Status label (e.g. 'Publishing...', 'Deleting...').
         * @return {jQuery} The affected element(s).
         */
        setItemProcessing: function(elements, isProcessing, options) {
            var $elements = $(elements);
            if (!$elements || !$elements.length) {
                return $elements;
            }

            if (isProcessing === undefined) {
                isProcessing = true;
            }
            options = options || {};
            var l10n = window.aipsUtilitiesL10n || {};
            var label = options.label || l10n.processing || 'Processing\u2026';

            $elements.each(function() {
                var $el = $(this);
                if (isProcessing) {
                    $el.addClass('is-processing');
                    $el.find('input, button, select, a').prop('disabled', true).attr('aria-disabled', 'true');

                    if ($el.is('tr')) {
                        // Table row: inject inline indicator in primary content cell, never in the checkbox column.
                        // Pick by explicit priority because jQuery .first() returns DOM order, not selector order.
                        var $targetCell = $el.find('td.column-primary').not('.check-column, .column-cb').first();
                        if (!$targetCell.length) {
                            $targetCell = $el.find('td.column-title, td.title, td.row-title').not('.check-column, .column-cb').first();
                        }
                        if (!$targetCell.length) {
                            $targetCell = $el.find('td').not('.check-column, .column-cb').first();
                        }
                        if ($targetCell.length && !$targetCell.find('.aips-row-processing-indicator').length) {
                            var $indicator = $(AIPS.Templates.render('aips-tmpl-processing-row-indicator', { label: label }));
                            $targetCell.append($indicator);
                        }
                    } else {
                        // Card or container: mount overlay if not present
                        var $overlay = $el.children('.aips-processing-overlay');
                        if (!$overlay.length) {
                            $overlay = $(AIPS.Templates.render('aips-tmpl-processing-overlay', { label: label }));
                            $el.append($overlay);
                        }
                        $overlay.find('.aips-processing-label').text(label);
                    }
                } else {
                    $el.removeClass('is-processing is-success-flash');
                    $el.find('input, button, select, a').prop('disabled', false).removeAttr('aria-disabled');
                    $el.children('.aips-processing-overlay').remove();
                    $el.find('.aips-row-processing-indicator').remove();
                }
            });

            return $elements;
        },

        /**
         * Finish the processing state on elements with optional success flash animation and fadeOut removal.
         *
         * @param {jQuery|string|HTMLElement} elements - Card(s) or table row(s).
         * @param {boolean} isSuccess - Whether the operation succeeded.
         * @param {Object} [options] - Options.
         * @param {string} [options.successLabel] - Label during success flash (default: 'Done!').
         * @param {number} [options.flashDuration] - Flash duration in ms (default: 400).
         * @param {boolean} [options.remove=true] - Whether to fadeOut and remove the element from DOM on success.
         * @param {Function} [onComplete] - Callback executed after completion.
         * @return {jQuery}
         */
        finishItemProcessing: function(elements, isSuccess, options, onComplete) {
            var $elements = $(elements);
            if (!$elements || !$elements.length) {
                if (typeof onComplete === 'function') {
                    onComplete();
                }
                return $elements;
            }

            if (typeof options === 'function') {
                onComplete = options;
                options = {};
            }
            options = options || {};
            var l10n = window.aipsUtilitiesL10n || {};
            var successLabel = options.successLabel || l10n.done || 'Done!';
            var flashDuration = typeof options.flashDuration === 'number' ? options.flashDuration : 400;
            var shouldRemove = options.remove !== false;
            var self = this;

            if (isSuccess) {
                $elements.each(function() {
                    var $el = $(this);
                    $el.addClass('is-success-flash');
                    var $overlay = $el.children('.aips-processing-overlay');
                    if ($overlay.length) {
                        $overlay.addClass('is-success-flash');
                        $overlay.find('.aips-processing-spinner')
                            .removeClass('dashicons-update aips-spin')
                            .addClass('dashicons-yes-alt');
                        $overlay.find('.aips-processing-label').text(successLabel);
                    }
                    var $rowInd = $el.find('.aips-row-processing-indicator');
                    if ($rowInd.length) {
                        $rowInd.addClass('is-success-flash');
                        $rowInd.find('.dashicons')
                            .removeClass('dashicons-update aips-spin')
                            .addClass('dashicons-yes-alt');
                        $rowInd.find('.aips-processing-label').text(successLabel);
                    }
                });

                if (shouldRemove) {
                    var doneCount = 0;
                    var total = $elements.length;
                    setTimeout(function() {
                        $elements.fadeOut(300, function() {
                            $(this).remove();
                            doneCount++;
                            if (doneCount === total && typeof onComplete === 'function') {
                                onComplete();
                            }
                        });
                    }, flashDuration);
                } else {
                    setTimeout(function() {
                        self.setItemProcessing($elements, false);
                        if (typeof onComplete === 'function') {
                            onComplete();
                        }
                    }, flashDuration);
                }
            } else {
                // Revert processing state on failure
                this.setItemProcessing($elements, false);
                if (typeof onComplete === 'function') {
                    onComplete();
                }
            }

            return $elements;
        },

        // ── String / escaping helpers ───────────────────────────────────────────

        /**
         * Escape a plain-text value for safe insertion as HTML content.
         *
         * Uses a temporary <div> element and the browser's own textContent
         * setter so the browser handles all entity encoding natively.
         * Returns an empty string for null / undefined input.
         *
         * @param  {*}      text - Value to escape (coerced to string if needed).
         * @return {string} HTML-safe string.
         */
        escapeHtml: function(text) {
            if (text === null || text === undefined) {
                return '';
            }
            var div = document.createElement('div');
            div.textContent = String(text);
            return div.innerHTML;
        },

        /**
         * Escape a plain-text value for safe use in an HTML attribute.
         *
         * Escapes &, ", ', <, >, and control characters (CR, LF, TAB) that are
         * meaningful inside attribute values.  Do not pass already-encoded
         * entities — they will be double-encoded.
         *
         * @param  {*}      text - Value to escape (coerced to string if needed).
         * @return {string} Attribute-safe string.
         */
        escapeAttribute: function(text) {
            if (text === null || text === undefined) {
                return '';
            }
            return String(text).replace(/[&"'<>\r\n\t]/g, function(match) {
                return AIPS_ATTR_ENTITY_MAP[match];
            });
        },

        /**
         * Sanitize a plain-text scalar by stripping ASCII control characters.
         *
         * Suitable for short single-line values such as action names, step keys,
         * and notice text. Newlines and tabs are removed.
         *
         * @param {*} value Value to sanitize.
         * @return {string} Sanitized plain-text value.
         */
        sanitizePlainText: function(value) {
            if (value === null || value === undefined) {
                return '';
            }

            return String(value).replace(/[\u0000-\u001F\u007F]/g, '').trim();
        },

        /**
         * Sanitize textarea text while preserving user-authored formatting.
         *
         * Removes null bytes and non-printable ASCII controls, but keeps line
         * breaks and tabs intact so multi-line prompts remain readable.
         *
         * @param {*} value Value to sanitize.
         * @return {string} Sanitized multi-line text.
         */
        sanitizeTextareaText: function(value) {
            if (value === null || value === undefined) {
                return '';
            }

            return String(value).replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/g, '').trim();
        },

        /**
         * Sanitize a URL value for safe use in an href attribute.
         *
         * Validates the protocol and rejects dangerous schemes (javascript:,
         * data:, vbscript:, file:).  Absolute http(s) URLs are normalised via
         * the URL constructor; root-relative paths are returned as-is.
         * Returns an empty string for any value that does not match an allowed
         * pattern.
         *
         * @param  {*}      url - URL value to sanitize (coerced to string).
         * @return {string} Safe URL string, or '' when the input is invalid.
         */
        sanitizeUrl: function(url) {
            if (!url) {
                return '';
            }
            var urlStr = String(url).trim();
            if (!urlStr) {
                return '';
            }
            var dangerous = ['javascript:', 'data:', 'vbscript:', 'file:'];
            var lower = urlStr.toLowerCase();
            for (var i = 0; i < dangerous.length; i++) {
                if (lower.indexOf(dangerous[i]) === 0) {
                    return '';
                }
            }
            if (urlStr.indexOf('http://') === 0 || urlStr.indexOf('https://') === 0) {
                try {
                    return new URL(urlStr).href;
                } catch (e) {
                    return '';
                }
            }
            // Allow root-relative paths (/path/to/page) but reject protocol-relative
            // URLs (//evil.example) to avoid external navigation via same-origin bypass.
            if (urlStr.indexOf('/') === 0 && urlStr.indexOf('//') !== 0) {
                return urlStr;
            }
            return '';
        },

        /**
         * Convert a string to Title Case.
         *
         * Lowercases the full input, replaces underscores and hyphens with
         * spaces, then capitalises the first letter of every word.  Suitable
         * for converting slug-style values ("in_progress", "well-researched")
         * or mixed-case labels into human-readable headings.
         *
         * @param  {*}      text - Value to convert (coerced to string).
         * @return {string} Title-cased string.
         */
        toTitleCase: function(text) {
            if (text === null || text === undefined) {
                return '';
            }
            return String(text)
                .toLowerCase()
                .replace(/[_-]/g, ' ')
                .replace(/\b\w/g, function(letter) {
                    return letter.toUpperCase();
                });
        },

        /**
         * Apply alpha transparency to a hex colour string.
         *
         * @param {string} hex   Six-digit hex colour with leading '#' (e.g. '#2271b1').
         * @param {number} alpha Opacity between 0 and 1.
         * @return {string} rgba() CSS colour string, or 'rgba(0,0,0,0)' for invalid input.
         */
        toAlpha: function(hex, alpha) {
            var normalizedAlpha;
            var r;
            var g;
            var b;

            if (typeof hex !== 'string' || !/^#[0-9a-fA-F]{6}$/.test(hex)) {
                return 'rgba(0,0,0,0)';
            }

            normalizedAlpha = Number(alpha);

            if (!isFinite(normalizedAlpha)) {
                return 'rgba(0,0,0,0)';
            }

            normalizedAlpha = Math.max(0, Math.min(1, normalizedAlpha));
            r = parseInt(hex.slice(1, 3), 16);
            g = parseInt(hex.slice(3, 5), 16);
            b = parseInt(hex.slice(5, 7), 16);

            return 'rgba(' + r + ',' + g + ',' + b + ',' + normalizedAlpha + ')';
        }
    };

    // ---------------------------------------------------------------------------
    // Backward-compatibility shims
    // ---------------------------------------------------------------------------
    window.AIPS.showToast = function(message, type, opts) {
        window.AIPS.Utilities.showToast(message, type, opts);
    };

    window.AIPS.escapeHtml = function(text) {
        return window.AIPS.Utilities.escapeHtml(text);
    };

    window.AIPS.escapeAttribute = function(text) {
        return window.AIPS.Utilities.escapeAttribute(text);
    };

    $(document).ready(function() {
        AIPS.Utilities.init();
    });

})(jQuery);

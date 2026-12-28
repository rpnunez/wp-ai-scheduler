(function($) {
    'use strict';

    window.AIPS = window.AIPS || {};
    var AIPS = window.AIPS;

    // System variables that should not be treated as AI Variables
    var SYSTEM_VARIABLES = ['date', 'year', 'month', 'day', 'time', 'site_name', 'site_description', 'random_number', 'subject', 'topic', 'title'];

	function subjectPolicy(selector, saved) {
		const panel = $(selector);
		const values = {};
		const defaults = panel.data('defaults') || {};
		const schedule = selector === '#schedule_subject_policy';
		const parent = schedule ? $('#schedule_template option:selected').data('subject-policy') || {} : {};
		if (typeof saved === 'string') {
			try { saved = JSON.parse(saved); } catch (error) { saved = {}; }
		}
		let enabledState = '0';
		let enabledSource = 'global';
		panel.find('[data-policy]').each(function() {
			const key = this.dataset.policy;
			if (saved !== undefined) {
				this.value = (saved || {})[key] ?? '';
			}
			values[key] = this.value;
			const effective = this.value || String(parent[key] ?? defaults[key]);
			const label = this.options ? Array.from(this.options).find(option => option.value === effective)?.text : effective;
			const source = this.value !== ''
				? (schedule ? 'schedule' : 'template')
				: (parent[key] != null && parent[key] !== '' ? 'template' : 'global');
			if (key === 'enabled') {
				enabledState = effective;
				enabledSource = source;
			}
			$(this).siblings('small').text(panel.attr('data-' + source + '-label') + ' \u00b7 ' + (label ?? effective));
		});
		const badge = panel.find('.aips-policy-summary-badge');
		if (badge.length) {
			const hasFixedSubject = schedule && ($('#schedule_topic').val() || '').trim() !== '';
			badge.removeClass('is-enabled is-bypassed');
			if (hasFixedSubject) {
				badge.addClass('is-bypassed').text(panel.attr('data-bypassed-label') || 'Bypassed \u2014 Subject is set');
			} else {
				const isEnabled = String(enabledState) === '1';
				const stateText = isEnabled
					? (panel.attr('data-enabled-label') || 'Enabled')
					: (panel.attr('data-disabled-label') || 'Disabled');
				const srcText = panel.attr('data-' + enabledSource + '-label') || enabledSource;
				badge.toggleClass('is-enabled', isEnabled).text(stateText + ' \u00b7 ' + srcText);
			}
		}
		return values;
	}

	function updateScheduleTemplateSnapshot() {
		const $card = $('#aips-schedule-template-snapshot');
		if (!$card.length) {
			return;
		}
		const $opt = $('#schedule_template option:selected');
		const tplId = $('#schedule_template').val();
		if (!tplId) {
			$card.hide();
			return;
		}
		const hasSubjectPrompt = String($opt.attr('data-has-subject-prompt')) === '1';
		const postQty = parseInt($opt.attr('data-post-quantity'), 10) || 1;
		const voiceName = $opt.attr('data-voice-name') || 'Default';
		let warnings = [];
		try {
			warnings = JSON.parse($opt.attr('data-warnings') || '[]') || [];
		} catch (e) {
			warnings = [];
		}
		const policyBadgeText = $('#schedule_subject_policy .aips-policy-summary-badge').text() || '\u2014';

		$('#aips-tpl-snap-name').text($opt.text().trim());
		$('#aips-tpl-snap-edit').attr('href', $opt.attr('data-edit-url') || '#');
		$('#aips-tpl-snap-subject-mode').text(hasSubjectPrompt ? 'Custom Subject Prompt' : 'Inferred from template');
		$('#aips-tpl-snap-qty').text(postQty + (postQty === 1 ? ' post' : ' posts'));
		$('#aips-tpl-snap-voice').text(voiceName);
		$('#aips-tpl-snap-policy').text(policyBadgeText);

		const $warnList = $('#aips-tpl-snap-warnings').empty();
		if (warnings.length) {
			warnings.forEach(function(msg) {
				$warnList.append($('<li></li>').text(msg));
			});
			$warnList.show();
		} else {
			$warnList.hide();
		}
		$card.show();
	}

	function updateScheduleSubjectSummary() {
		const $strip = $('#aips-schedule-subject-summary');
		if (!$strip.length) {
			return;
		}
		const subjectVal = ($('#schedule_topic').val() || '').trim();
		const $opt = $('#schedule_template option:selected');
		const tplSelected = !!$('#schedule_template').val();
		const hasSubjectPrompt = String($opt.attr('data-has-subject-prompt')) === '1';
		const policyBadge = $('#schedule_subject_policy .aips-policy-summary-badge').text() || '';

		if (subjectVal !== '') {
			$strip.addClass('is-fixed').text(
				'Fixed subject: "' + subjectVal + '" \u2014 automatic duplicate checks are bypassed for this schedule.'
			);
			return;
		}

		$strip.removeClass('is-fixed');
		if (!tplSelected) {
			$strip.text('Blank subject \u2014 each run will auto-generate a subject based on the selected template.');
		} else if (hasSubjectPrompt) {
			$strip.text('Blank subject \u2014 uses the template\'s Subject Prompt for each post (' + (policyBadge || 'duplicate checks follow inheritance') + ').');
		} else {
			$strip.text('Blank subject \u2014 infers a subject from the template for each post (' + (policyBadge || 'duplicate checks follow inheritance') + ').');
		}
	}

	/**
	 * Warn that a schedule in a paused or archived campaign does not run.
	 *
	 * Shown under the campaign, and next to "Schedule is active" while that is on.
	 */
	function updateScheduleCampaignNotice() {
		const notice = $('#schedule_campaign option:selected').attr('data-notice') || '';
		$('#schedule_campaign_notice').text(notice).toggle(!!notice);
		$('#schedule_active_campaign_notice').text(notice).toggle(!!notice && $('#schedule_is_active').is(':checked'));
	}

	function updateScheduleCampaignRotationGuard() {
		const $group = $('#aips-campaign-rotation-group');
		if (!$group.length) {
			return;
		}
		const hasCampaign = !!$('#schedule_campaign').val();
		$group.prop('disabled', !hasCampaign);
		$group.find('option').prop('disabled', !hasCampaign);
		$('#aips-rotation-campaign-note').toggle(!hasCampaign);
		if (!hasCampaign) {
			const val = $('#rotation_pattern').val();
			if (val === 'campaign_all' || val === 'campaign_rotate') {
				$('#rotation_pattern').val('');
			}
		}
	}

	/**
	 * Keep either an article structure or a structure rotation, never both.
	 *
	 * @param {string} keep Selector of the field that keeps its value.
	 */
	function keepOneStructureChoice(keep) {
		const rotates = ['sequential', 'random', 'weighted', 'alternating'].indexOf($('#rotation_pattern').val()) !== -1;
		if (rotates && $('#article_structure_id').val()) {
			$(keep === '#rotation_pattern' ? '#article_structure_id' : '#rotation_pattern').val('');
		}
	}

	function computeNextScheduleRuns(count) {
		const startRaw = ($('#schedule_start_time').val() || '').trim();
		const freq = ($('#schedule_frequency').val() || 'weekly').trim();
		const results = [];
		const base = startRaw ? new Date(startRaw.replace(' ', 'T')) : null;
		if (!base || isNaN(base.getTime())) {
			return results;
		}
		const fmt = function(d) {
			try {
				return d.toLocaleString(undefined, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });
			} catch (e) {
				return d.toString();
			}
		};
		const hourSteps = {
			fifteen_minutes: 0.25,
			hourly: 1,
			every_2_hours: 2,
			every_4_hours: 4,
			every_6_hours: 6,
			every_8_hours: 8,
			every_12_hours: 12
		};
		// monthly keeps the start day; monthly_29, monthly_30 and monthly_last name theirs.
		const monthly = freq.match(/^monthly(?:_(29|30|last))?$/);
		for (let i = 0; i < count; i++) {
			const d = new Date(base.getTime());
			if (freq === 'once') {
				if (i > 0) break;
			} else if (hourSteps[freq]) {
				d.setMinutes(d.getMinutes() + hourSteps[freq] * 60 * i);
			} else if (freq === 'daily') {
				d.setDate(d.getDate() + i);
			} else if (monthly) {
				const origDay = monthly[1] === 'last' ? 31 : (parseInt(monthly[1], 10) || base.getDate());
				d.setDate(1);
				d.setMonth(d.getMonth() + i);
				const lastDayOfTarget = new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate();
				d.setDate(Math.min(origDay, lastDayOfTarget));
			} else if (freq === 'bi_weekly') {
				d.setDate(d.getDate() + 14 * i);
			} else {
				const match = freq.match(/^every_(\d+)_(hours|days|weeks)$/);
				if (match) {
					const n = parseInt(match[1], 10) || 1;
					const unit = match[2];
					if (unit === 'hours') d.setHours(d.getHours() + n * i);
					else if (unit === 'weeks') d.setDate(d.getDate() + 7 * n * i);
					else d.setDate(d.getDate() + n * i);
				} else {
					d.setDate(d.getDate() + 7 * i);
				}
			}
			results.push(fmt(d));
		}
		return results;
	}

	function updateScheduleModalSummary() {
		const $summary = $('#aips-schedule-wizard-summary');
		if (!$summary.length) {
			return;
		}
		updateScheduleCampaignNotice();
		const titleVal = ($('#schedule_title').val() || '').trim();
		const $campOpt = $('#schedule_campaign option:selected');
		const $tplOpt = $('#schedule_template option:selected');
		const subjectVal = ($('#schedule_topic').val() || '').trim();
		const hasSubjectPrompt = String($tplOpt.attr('data-has-subject-prompt')) === '1';
		const structVal = $('#article_structure_id').val();
		const rotVal = $('#rotation_pattern').val();
		const structText = structVal ? $('#article_structure_id option:selected').text().trim() : 'Default';
		const rotText = rotVal ? $('#rotation_pattern option:selected').text().trim() : 'No Rotation';

		$('#summary_sched_title').text(titleVal || '(Untitled)');
		$('#summary_sched_campaign').text($('#schedule_campaign').val() ? $campOpt.text().trim() : 'None (Standalone)');
		$('#summary_sched_template').text($('#schedule_template').val() ? $tplOpt.text().trim() : '\u2014');
		$('#summary_sched_cadence').text($('#aips-summary-card-title').text().trim() || ($('#schedule_frequency').val() || 'weekly'));
		$('#summary_sched_subject').text(subjectVal !== '' ? 'Fixed: ' + subjectVal : (hasSubjectPrompt ? 'Auto (Subject Prompt)' : 'Auto (Inferred)'));
		$('#summary_sched_policy').text($('#schedule_subject_policy .aips-policy-summary-badge').text() || '\u2014');
		$('#summary_sched_structure').text(structText + ' / ' + rotText);
		$('#summary_sched_ad_slot').text($('#schedule_ad_slot_profile_id option:selected').text().trim() || "Use template's profile");

		const $runsList = $('#aips-schedule-next-runs-list').empty();
		const runs = computeNextScheduleRuns(3);
		if (runs.length) {
			runs.forEach(function(r) {
				$runsList.append($('<li></li>').text(r));
			});
			$('#aips-schedule-next-runs').show();
		} else {
			$('#aips-schedule-next-runs').hide();
		}
	}

	$(document).on('change', '#schedule_template, [data-policy]', function() {
		subjectPolicy('#schedule_subject_policy');
		subjectPolicy('#template_subject_policy');
		updateScheduleTemplateSnapshot();
		updateScheduleSubjectSummary();
	});

	$(document).on('input change', '#schedule_topic', function() {
		subjectPolicy('#schedule_subject_policy');
		updateScheduleSubjectSummary();
		updateScheduleTemplateSnapshot();
	});

	$(document).on('change', '#article_structure_id, #rotation_pattern', function() {
		keepOneStructureChoice('#' + this.id);
	});

	$(document).on('change', '#schedule_campaign, #schedule_is_active', updateScheduleCampaignNotice);

	$(document).on('change', '#schedule_campaign', function() {
		updateScheduleCampaignRotationGuard();
	});

	$(document).on('click', '.aips-var-chip', function(e) {
		e.preventDefault();
		const $chip = $(this);
		const token = String($chip.data('var') || '');
		const targetSel = $chip.closest('.aips-var-chips-bar').data('target');
		const $target = targetSel ? $(targetSel) : $();
		if (!token || !$target.length) {
			return;
		}
		const el = $target[0];
		const val = el.value || '';
		const start = (typeof el.selectionStart === 'number') ? el.selectionStart : val.length;
		const end = (typeof el.selectionEnd === 'number') ? el.selectionEnd : val.length;
		el.value = val.slice(0, start) + token + val.slice(end);
		el.focus();
		if (typeof el.setSelectionRange === 'function') {
			const nextPos = start + token.length;
			el.setSelectionRange(nextPos, nextPos);
		}
		$target.trigger('input').trigger('change');
		$chip.addClass('is-inserted');
		window.setTimeout(function() { $chip.removeClass('is-inserted'); }, 700);
	});

    // Required-field rules for the template wizard, shared by validateWizardStep and getFirstInvalidStep.
    // Each entry maps a 1-based step number to its required field selector and l10n message key.
    var WIZARD_REQUIRED_FIELDS = [
        { step: 1, selector: '#template_name',   messageKey: 'templateNameRequired' },
        { step: 2, selector: '#prompt_template', messageKey: 'contentPromptRequired' }
    ];

    // Required-field rules for the schedule wizard.
    var SCHEDULE_WIZARD_REQUIRED_FIELDS = [
        { step: 1, selector: '#sw_schedule_template', messageKey: 'scheduleTemplateRequired' }
    ];

    /**
     * Decode the fixed set of HTML entities produced by WordPress's esc_html()
     * (&amp; &lt; &gt; &quot; &#039;) back into literal characters.
     *
     * History log messages are escaped with esc_html() before being sent over
     * AJAX; inserting them with jQuery's .text() displays the raw "&quot;"
     * markup instead of the intended character. This decodes via a plain
     * string replace (never innerHTML/DOM parsing) so the result stays safe
     * to insert as text. &amp; is decoded last so a literal "&amp;lt;" in the
     * source doesn't get mistaken for an encoded "<".
     *
     * @param {string} str - Entity-escaped string.
     * @return {string} Decoded plain text.
     */
    function decodeHtmlEntities(str) {
        if (str === null || str === undefined) {
            return '';
        }
        return String(str)
            .replace(/&lt;/g, '<')
            .replace(/&gt;/g, '>')
            .replace(/&quot;/g, '"')
            .replace(/&#0?39;/g, '\'')
            .replace(/&amp;/g, '&');
    }

    Object.assign(AIPS, {
        generatedPostPreviewMap: {},

        /**
         * Refresh a specific content panel dynamically to avoid a full page reload.
         *
         * Before the first item exists, or after the last one is removed, the page
         * shows an empty-state panel in place of the list; that panel is used then.
         *
         * @param {string} contentSelector - Selector for the main content to find and replace.
         * @param {string} emptyStateSelector - Optional. Fallback selector for the empty state container if the content doesn't exist yet.
         * @param {function} callback - Optional callback after successful replacement.
         */
        refreshContentPanel: function(contentSelector, emptyStateSelector, callback) {
            var showError = function() {
                AIPS.Utilities.showToast(aipsAdminL10n.listRefreshFailed, 'warning');
            };

            var findPanel = function($root) {
                var $panel = $root.find(contentSelector).closest('.aips-content-panel, .aips-list-table-wrap');
                if (!$panel.length && emptyStateSelector) {
                    $panel = $root.find(emptyStateSelector).closest('.aips-content-panel');
                }
                return $panel.length ? $panel : $root.find('.aips-content-panel').has('.aips-empty-state').first();
            };

            $.get(location.href, function(html) {
                var $new = findPanel($('<div>').append($.parseHTML(html)));
                var $old = findPanel($(document));

                if (!$new.length || !$old.length) {
                    showError();
                    return;
                }

                $old.replaceWith($new);
                if (typeof callback === 'function') {
                    callback();
                }
            }).fail(showError);
        },

        /**
         * Bootstrap the AIPS admin interface.
         *
         * Registers all delegated event listeners, runs the initial AI variables
         * scan, activates any tab referenced by the URL hash, and auto-opens the
         * schedule modal when a template ID is passed via query parameter.
         */
        init: function() {
            this.bindEvents();
            this.initAIVariablesScanner();
            this.handleInitialTabFromHash();
            this.initScheduleAutoOpen();
            this.initTemplateAutoOpen();
            this.initScheduleStatusStrip();
            this.initListTables();
        },

        initScheduleStatusStrip: function() {
            if (!$('#aips-schedule-status-strip').length) {
                return;
            }

            $.post(ajaxurl, { action: 'aips_get_schedule_status_read_model', nonce: aipsAjax.nonce }, function(resp) {
                if (!resp || !resp.success || !resp.data) {
                    $('#aips-schedule-status-summary').text(aipsScheduleL10n.scheduleStatusLoadFailed);
                    return;
                }

                var d = resp.data;
                var typeLabels = {
                    template_schedule: aipsScheduleL10n.typeTemplateLabel,
                    author_topic_gen: aipsScheduleL10n.typeAuthorTopicLabel,
                    author_post_gen: aipsScheduleL10n.typeAuthorPostLabel,
                    blueprint: aipsScheduleL10n.typeBlueprintLabel || aipsScheduleL10n.typeAuthorWorkflowLabel || 'Blueprint',
                    author_workflow: aipsScheduleL10n.typeBlueprintLabel || aipsScheduleL10n.typeAuthorWorkflowLabel || 'Blueprint'
                };

                var queueTotal = 0;
                $.each(d.queue_depth || {}, function(_, count) {
                    queueTotal += parseInt(count || 0, 10);
                });

                var counts = d.schedule_counts || {};
                var rateLimiter = d.rate_limiter || { enabled: false, remaining: 0, max_requests: 0 };
                var cards = [
                    {
                        label: aipsScheduleL10n.activeSchedulesLabel,
                        value: parseInt(counts.active || 0, 10),
                        tone: 'neutral'
                    },
                    {
                        label: aipsScheduleL10n.upcomingSchedulesLabel,
                        value: parseInt(counts.upcoming_24h || 0, 10),
                        tone: 'success'
                    },
                    {
                        label: aipsScheduleL10n.queueDepthLabel,
                        value: queueTotal,
                        tone: 'info'
                    },
                    {
                        label: rateLimiter.enabled ? 'Rate Limit Remaining' : 'Rate Limiting',
                        value: rateLimiter.enabled ? (rateLimiter.remaining + ' / ' + rateLimiter.max_requests) : 'Disabled',
                        tone: rateLimiter.enabled && rateLimiter.remaining === 0 ? 'error' : (rateLimiter.enabled ? 'success' : 'neutral')
                    }
                ];

                var cardsHtml = cards.map(function(card) {
                    return '<div class="aips-schedule-status-card aips-schedule-status-card-' + AIPS.Utilities.escapeHtml(card.tone) + '">' +
                        '<div class="aips-schedule-status-card-label">' + AIPS.Utilities.escapeHtml(card.label) + '</div>' +
                        '<div class="aips-schedule-status-card-value">' + AIPS.Utilities.escapeHtml(card.value) + '</div>' +
                    '</div>';
                });
                $('#aips-schedule-status-summary').html(cardsHtml.join(''));

                if ($('#aips-schedule-status-timeline').length) {
                    var scheduleTimelineItems = (d.timeline || []).sort(function(a, b) {
                        return a.timestamp - b.timestamp;
                    }).slice(0, 12).map(function(item) {
                        var typeLabel = typeLabels[item.type] || item.type || '';
                        var dt = new Date(item.timestamp * 1000);
                        dt.setSeconds(0, 0);
                        return '<div class="aips-schedule-status-event">' +
                            '<div class="aips-schedule-status-event-top">' +
                                '<span class="aips-badge aips-badge-neutral">' + AIPS.Utilities.escapeHtml(typeLabel) + '</span>' +
                                '<span class="aips-schedule-status-event-time">' + AIPS.Utilities.escapeHtml(dt.toLocaleString()) + '</span>' +
                            '</div>' +
                            '<div class="aips-schedule-status-event-title">' + AIPS.Utilities.escapeHtml(item.title || item.cron_hook || '') + '</div>' +
                        '</div>';
                    });

                    $('#aips-schedule-status-timeline').html(
                        scheduleTimelineItems.length ? scheduleTimelineItems.join('') : '<div class="aips-schedule-status-empty">' + AIPS.Utilities.escapeHtml(aipsScheduleL10n.noScheduleRunsNext24h) + '</div>'
                    );
                }

                if ($('#aips-schedule-status-queue-timeline').length) {
                    var queueTimelineItems = (d.queue_timeline || []).sort(function(a, b) {
                        return a.timestamp - b.timestamp;
                    }).slice(0, 12).map(function(item) {
                        var dt = new Date(item.timestamp * 1000);
                        dt.setSeconds(0, 0);
                        return '<div class="aips-schedule-status-event">' +
                            '<div class="aips-schedule-status-event-top">' +
                                '<span class="aips-badge aips-badge-neutral">' + AIPS.Utilities.escapeHtml(item.hook || '') + '</span>' +
                                '<span class="aips-schedule-status-event-time">' + AIPS.Utilities.escapeHtml(dt.toLocaleString()) + '</span>' +
                            '</div>' +
                            '<div class="aips-schedule-status-event-title">' + AIPS.Utilities.escapeHtml((item.count || 0) + ' job(s)') + '</div>' +
                        '</div>';
                    });

                    $('#aips-schedule-status-queue-timeline').html(
                        queueTimelineItems.length ? queueTimelineItems.join('') : '<div class="aips-schedule-status-empty">' + AIPS.Utilities.escapeHtml(aipsScheduleL10n.noQueueEventsNext24h) + '</div>'
                    );
                }

                var warnings = [];
                if (d.last_error) {
                    warnings.push('<div class="notice notice-error inline"><p>' + AIPS.Utilities.escapeHtml(aipsScheduleL10n.lastErrorDetected) + ' <a href="' + AIPS.Utilities.sanitizeUrl(d.quick_links.history) + '">' + AIPS.Utilities.escapeHtml(aipsScheduleL10n.viewHistory) + '</a> · <a href="' + AIPS.Utilities.sanitizeUrl(d.quick_links.system_status) + '">' + AIPS.Utilities.escapeHtml(aipsScheduleL10n.systemStatus) + '</a></p></div>');
                }
                if (d.retry_pending) {
                    warnings.push('<div class="notice notice-warning inline"><p>' + AIPS.Utilities.escapeHtml(aipsScheduleL10n.retryPending) + ' <a href="' + AIPS.Utilities.sanitizeUrl(d.quick_links.notifications) + '">' + AIPS.Utilities.escapeHtml(aipsScheduleL10n.notifications) + '</a></p></div>');
                }
                if (parseInt((counts.overdue || 0), 10) > 0) {
                    warnings.push('<div class="notice notice-warning inline"><p>' + aipsScheduleL10n.overdueSchedulesWarning.replace('%d', counts.overdue) + '</p></div>');
                }
                $('#aips-schedule-status-warnings').html(warnings.join(''));
            });
        },

        /**
         * Activate the tab matching the current URL hash on page load.
         *
         * Reads `window.location.hash`, strips the leading `#`, and triggers
         * a click on the corresponding in-page tab link so the
         * correct tab panel is displayed immediately after navigation.
         */
        handleInitialTabFromHash: function() {
            var tabId = '';
            var hash = window.location.hash;
            if (hash) {
                tabId = hash.substring(1).replace(/^\/+/, '');
            }

            if (!tabId) {
                try {
                    var urlParams = new URLSearchParams(window.location.search);
                    tabId = urlParams.get('tab') || '';
                } catch (e) {}
            }

            var page = '';
            try {
                page = new URLSearchParams(window.location.search).get('page') || '';
            } catch (e) {}

            // Older links used a fragment for a server-rendered hub section.
            // PHP cannot see fragments, so route these known pages through the
            // query parameter before trying to activate an in-page tab.
            if (tabId && (page === 'aips-settings' || page === 'aips-generated-posts')) {
                var legacyRoute = '';
                var canonicalHash = tabId;
                if (page === 'aips-settings') {
                    if (tabId === 'content-strategy') {
                        legacyRoute = 'settings-content-strategy';
                    } else {
                        var $settingsLink = $('#aips-settings-tab-nav [data-tab]').filter(function() {
                            return $(this).attr('data-tab') === tabId;
                        });
                        if ($settingsLink.length) {
                            legacyRoute = tabId;
                        } else {
                            var section = document.getElementById(tabId) || document.getElementById(tabId + '_card');
                            if (section) {
                                var panelId = $(section).closest('.aips-tab-content').attr('id') || '';
                                legacyRoute = panelId.replace(/-tab$/, '');
                                canonicalHash = section.id;
                            }
                        }
                    }
                } else if (document.getElementById(tabId + '-tab')) {
                    legacyRoute = tabId;
                }
                if (legacyRoute) {
                    try {
                        var legacyUrl = new URL(window.location.href);
                        if (legacyUrl.searchParams.get('tab') !== legacyRoute || legacyUrl.hash !== '#' + canonicalHash) {
                            legacyUrl.searchParams.set('tab', legacyRoute);
                            legacyUrl.hash = canonicalHash;
                            window.location.replace(legacyUrl.toString());
                            return;
                        }
                    } catch (e) {}
                }
            }

            // Do not restore a remembered tab when the URL has no tab and no hash.
            // Hub submenu clicks (Settings, Content, Studio, …) must keep the
            // server-rendered default instead of jumping to the last visited section.

            if (tabId) {
                // Handle aliases
                if (tabId === 'engine' || tabId === 'settings-engine' || tabId === 'ai') {
                    tabId = 'settings-ai';
                } else if (tabId === 'linking' || tabId === 'internal-linking') {
                    tabId = 'settings-linking';
                } else if (tabId === 'clusters' || tabId === 'post-clusters' || tabId === 'content-clusters') {
                    tabId = 'aips-content-clusters';
                } else if (tabId === 'cannibalization' || tabId === 'content-cannibalization') {
                    tabId = 'aips-content-cannibalization';
                }

                var $tabLink = AIPS.findTabLink(tabId);
                if ($tabLink.length && !$tabLink.hasClass('active')) {
                    $tabLink.trigger('click');
                }
            }

            // Bind hashchange listener once so browser navigation works
            if (!this._hashChangeListenerBound) {
                this._hashChangeListenerBound = true;
                $(window).on('hashchange.aips', function() {
                    if (window.location.hash) {
                        AIPS.handleInitialTabFromHash();
                    }
                });
            }
        },

        /**
         * Find the tab link for a tab ID taken from the URL hash or `tab` query arg.
         *
         * An exact `data-tab` match wins. Otherwise a `data-route-tab` match is
         * used only when it is unique: several inner tabs can share one hub
         * route (e.g. Authors List and Generation Queue both route to
         * `authors`), and then the server-rendered default must stay selected.
         *
         * @param {string} tabId Tab ID or route key.
         * @return {jQuery} Matching link, or an empty set.
         */
        findTabLink: function(tabId) {
            var $links = $('.aips-tab-link[data-tab], .aips-rail-item[data-tab]').filter(function() {
                var href = $(this).attr('href');
                return !href || href === '#' || href.charAt(0) === '#';
            });
            var $byTab = $links.filter(function() {
                return String($(this).attr('data-tab')) === tabId;
            });
            if ($byTab.length) {
                return $byTab.first();
            }

            var $byRoute = $links.filter(function() {
                return String($(this).attr('data-route-tab')) === tabId;
            });
            return $byRoute.length === 1 ? $byRoute : $();
        },

        /**
         * Register delegated jQuery event listeners for the admin UI.
         *
         * Registers core global listeners and selectively invokes feature-specific
         * sub-binders when their corresponding elements are present in the DOM.
         */
        bindEvents: function() {
            this.bindCoreEvents();

            if ($('#aips-template-modal, .aips-templates-list, .aips-add-template-btn, #aips-template-search, .aips-wizard-modal').length) {
                this.bindTemplateEvents();
            }

            if ($('#aips-schedule-modal, #aips-schedule-wizard-modal, .aips-schedules-list, .aips-add-schedule-btn, #aips-schedule-search, #cb-select-all-schedules').length) {
                this.bindScheduleEvents();
            }

            if ($('#cb-select-all-unified, .aips-unified-checkbox, .aips-unified-toggle-schedule, #aips-unified-search, #aips-schedule-status-strip, .aips-tab, #aips-catchup-banner').length) {
                this.bindUnifiedScheduleEvents();
            }

            if ($('#aips-voice-modal, .aips-voices-list, .aips-add-voice-btn, #aips-voice-search').length) {
                this.bindVoiceEvents();
            }

            if ($('#aips-structure-modal, .aips-structures-list, .aips-add-structure-btn, #aips-structure-search').length) {
                this.bindStructureEvents();
            }

            if ($('#aips-section-modal, .aips-sections-list, .aips-add-section-btn, #aips-section-search').length) {
                this.bindSectionEvents();
            }

            if ($('#aips-author-search, .aips-authors-list').length) {
                this.bindAuthorEvents();
            }

            if ($('#aips-test-connection, #aips-settings-form').length) {
                this.bindSettingsEvents();
            }
        },

        /**
         * Register core global event listeners needed across all admin screens.
         */
        bindCoreEvents: function() {
            if (this._coreEventsBound) {
                return;
            }
            this._coreEventsBound = true;

            // Modals
            $(document).on('click', '.aips-modal-close', this.closeModal);
            $(document).on('click', '.aips-modal', function(e) {
                if ($(e.target).hasClass('aips-modal')) {
                    $(e.target).hide();
                }
            });

            $(document).on('keydown', function(e) {
                if (e.key === 'Escape') {
                    AIPS.closeTopModal();
                    AIPS.closeAllRowActionMenus();
                }
            });

            // Tabs
            $(document).on('click', '.aips-tab-link, .aips-rail-item[data-tab]', this.switchAipsTab);

            // Preserve tab hash on form submissions
            $(document).on('submit', '.aips-post-review-filters, form[action*="aips-generated-posts"]', this.preserveTabOnSubmit);

            // Copy to Clipboard
            $(document).on('click', '.aips-copy-btn', this.copyToClipboard);

            // Row Action Menus
            $(document).on('click', '.aips-row-action-overflow-toggle', this.onRowActionOverflowToggle);
            $(document).on('click', '.aips-row-action-menu .aips-row-action-item', this.closeAllRowActionMenus);
            $(document).on('click', function(e) {
                if (!$(e.target).closest('.aips-row-action-group, .aips-row-action-menu, .aips-card-footer-right').length) {
                    AIPS.closeAllRowActionMenus();
                }
            });

            // List Table Progressive Disclosure & Expandable Rows
            $(document).on('click', '.aips-row-expand-toggle', this.onRowExpandToggle);
        },

        /**
         * Register event listeners for Templates and the Template Wizard.
         */
        bindTemplateEvents: function() {
            if (this._templateEventsBound) {
                return;
            }
            this._templateEventsBound = true;

            $(document).on('click', '.aips-add-template-btn', this.openTemplateModal);
            $(document).on('click', '.aips-edit-template', this.editTemplate);
            $(document).on('click', '.aips-clone-template', this.cloneTemplate);
            $(document).on('click', '.aips-delete-template', this.deleteTemplate);
            $(document).on('click', '.aips-save-template', this.saveTemplate);
            $(document).on('click', '.aips-save-draft-template', this.saveDraftTemplate);
            $(document).on('click', '.aips-test-template', this.testTemplate);
            $(document).on('click', '.aips-run-now', this.runNow);
            $(document).on('click', '.aips-quick-preview-post', this.openGeneratedPostPreview);
            $(document).on('change', '#generate_featured_image', this.toggleImagePrompt);
            $(document).on('change', '#generate_slug', this.toggleSlugPrompt);
            $(document).on('change', '#affiliate_links_enabled', this.toggleAffiliateOffer);
            $(document).on('change', '#featured_image_source', this.toggleFeaturedImageSourceFields);
            $(document).on('change', '.aips-image-source-select', function() {
                AIPS.toggleFeaturedImageSourceFields($(this).closest('.aips-image-settings-group'));
            });
            $(document).on('change', '#template_post_type', this.toggleTemplatePostTypeFields);
            $(document).on('change', '#template_content_sections input[type="checkbox"]', function() {
                AIPS.toggleContentSectionsFields();
            });
            $(document).on('click', '#featured_image_media_select, .aips-media-select-btn', this.openMediaLibrary);
            $(document).on('click', '#featured_image_media_clear, .aips-media-clear-btn', this.clearMediaSelection);
            $(document).on('click', '.aips-add-post-image-btn', this.addPostImageRow);
            $(document).on('click', '.aips-remove-post-image-btn', this.removePostImageRow);
            $(document).on('keyup', '#voice_search', this.searchVoices);

            // Toggle source groups panel when Include Sources? checkbox changes.
            $(document).on('change', '#include_sources', this.toggleSourceGroupsSelector);

            // Wizard navigation
            $(document).on('click', '.aips-wizard-next', this.wizardNext);
            $(document).on('click', '.aips-wizard-back', this.wizardBack);
            $(document).on('click', '.aips-wizard-modal .aips-wizard-step', this.wizardStepClick);

            // Post-save next steps
            $(document).on('click', '#aips-quick-schedule-btn', this.quickSchedule);
            $(document).on('click', '#aips-quick-run-now-btn', this.quickRunNow);
            $(document).on('click', '#aips-post-save-done-btn', function() {
                $('#aips-template-modal').hide();
                AIPS.refreshContentPanel('.aips-templates-list', '#aips-template-search-no-results');
            });

            // Preview drawer
            $(document).on('click', '.aips-preview-prompts', this.previewPrompts);
            $(document).on('click', '.aips-preview-drawer-handle', this.togglePreviewDrawer);

            // AI Variables scanning
            $(document).on('input', '.aips-ai-var-input', function() {
                AIPS.scanAllAIVariables();
            });
            $(document).on('click', '.aips-ai-var-tag', this.copyAIVariable);

            // Template Search
            $(document).on('keyup search', '#aips-template-search', this.filterTemplates);
            $(document).on('click', '#aips-template-search-clear', this.clearTemplateSearch);
            $(document).on('click', '.aips-clear-search-btn', this.clearTemplateSearch);
        },

        /**
         * Register event listeners for Schedules and the Schedule Cadence Builder.
         */
        bindScheduleEvents: function() {
            if (this._scheduleEventsBound) {
                return;
            }
            this._scheduleEventsBound = true;

            $(document).on('click', '.aips-add-schedule-btn', this.openScheduleModal);
            $(document).on('click', '.aips-edit-schedule', this.editSchedule);
            $(document).on('click', '.aips-clone-schedule', this.cloneSchedule);
            $(document).on('click', '.aips-run-now-schedule', this.runNowSchedule);
            $(document).on('click', '.aips-save-schedule', this.saveSchedule);
            $(document).on('click', '.aips-save-schedule-wizard', this.saveScheduleWizard);
            $(document).on('click', '.aips-schedule-day-btn', this.onScheduleDayPick);
            $(document).on('click', '.aips-cadence-tab', this.onScheduleCadenceTabClick);
            $(document).on('click', '.aips-hourly-step-btn', this.onScheduleHourlyStepPick);
            $(document).on('click', '.aips-monthly-day-btn', this.onScheduleMonthlyDayPick);
            $(document).on('click', '.aips-time-chip', this.onScheduleTimeChipPick);
            $(document).on('change input', '#schedule_builder_time, #schedule_builder_date, #schedule_builder_start_date, #schedule_builder_advanced_frequency', this.onScheduleBuilderInputChange);
            $(document).on('click', '.aips-delete-schedule', this.deleteSchedule);
            $(document).on('change', '.aips-toggle-schedule', this.toggleSchedule);
            $(document).on('click', '.aips-view-schedule-history', this.viewScheduleHistory);

            // Schedule Bulk Actions
            $(document).on('change', '#cb-select-all-schedules', this.toggleAllSchedules);
            $(document).on('change', '.aips-schedule-checkbox', this.toggleScheduleSelection);
            $(document).on('click', '#aips-schedule-select-all', this.selectAllSchedules);
            $(document).on('click', '#aips-schedule-unselect-all', this.unselectAllSchedules);
            $(document).on('click', '#aips-schedule-bulk-apply', this.applyScheduleBulkAction);

            // Schedule Search
            $(document).on('keyup search', '#aips-schedule-search', this.filterSchedules);
            $(document).on('click', '#aips-schedule-search-clear', this.clearScheduleSearch);
            $(document).on('click', '.aips-clear-schedule-search-btn', this.clearScheduleSearch);
        },

        /**
         * Register event listeners for the Unified Schedule page.
         */
        bindUnifiedScheduleEvents: function() {
            if (this._unifiedScheduleEventsBound) {
                return;
            }
            this._unifiedScheduleEventsBound = true;

            $(document).on('change', '#cb-select-all-unified, #cb-select-all-1, #cb-select-all-2, #aips-schedules-select-all', this.toggleAllUnified);
            $(document).on('change', '.aips-unified-checkbox', this.toggleUnifiedSelection);
            $(document).on('click', '#aips-unified-select-all', this.selectAllUnified);
            $(document).on('click', '#aips-unified-unselect-all', this.unselectAllUnified);
            $(document).on('click', '#aips-unified-bulk-apply, #doaction, #doaction2', this.applyUnifiedBulkAction);
            $(document).on('change', '.aips-unified-toggle-schedule', this.toggleUnifiedSchedule);
            $(document).on('click', '.aips-view-unified-history', this.viewUnifiedScheduleHistory);
            $(document).on('change', '#aips-unified-type-filter', this.filterUnifiedByType);
            $(document).on('keyup search', '#aips-unified-search, #aips-schedule-search-search-input', this.filterUnifiedSchedules);
            $(document).on('click', '#aips-unified-search-clear', this.clearUnifiedSearch);
            $(document).on('click', '.aips-clear-unified-search-btn', this.clearUnifiedSearch);
            $(document).on('click', '.aips-tab', this.switchScheduleTab);
            $(document).on('click', '.aips-reset-circuit', this.resetScheduleCircuit);
            $(document).on('click', '.aips-resume-batch', this.resumeScheduleBatch);
            $(document).on('click', '.aips-catchup-preview-btn', this.previewCatchup);
            $(document).on('click', '.aips-catchup-run-btn', this.runCatchup);
            $(document).on('click', '.aips-catchup-skip-btn', this.skipCatchup);
        },

        /**
         * Register event listeners for Voices.
         */
        bindVoiceEvents: function() {
            if (this._voiceEventsBound) {
                return;
            }
            this._voiceEventsBound = true;

            $(document).on('click', '.aips-add-voice-btn', this.openVoiceModal);
            $(document).on('click', '.aips-edit-voice', this.editVoice);
            $(document).on('click', '.aips-delete-voice', this.deleteVoice);
            $(document).on('click', '.aips-save-voice', this.saveVoice);

            // Voice Search
            $(document).on('keyup search', '#aips-voice-search', this.filterVoices);
            $(document).on('click', '#aips-voice-search-clear', this.clearVoiceSearch);
            $(document).on('click', '.aips-clear-voice-search-btn', this.clearVoiceSearch);
        },

        /**
         * Register event listeners for Article Structures.
         */
        bindStructureEvents: function() {
            if (this._structureEventsBound) {
                return;
            }
            this._structureEventsBound = true;

            $(document).on('click', '.aips-add-structure-btn', this.openAddStructureModal);
            $(document).on('click', '.aips-save-structure', this.saveStructure);
            $(document).on('click', '.aips-edit-structure', this.editStructure);
            $(document).on('click', '.aips-delete-structure', this.deleteStructure);

            // Structure Search
            $(document).on('keyup search', '#aips-structure-search', this.filterStructures);
            $(document).on('click', '#aips-structure-search-clear', this.clearStructureSearch);
            $(document).on('click', '.aips-clear-structure-search-btn', this.clearStructureSearch);
        },

        /**
         * Register event listeners for Prompt Sections.
         */
        bindSectionEvents: function() {
            if (this._sectionEventsBound) {
                return;
            }
            this._sectionEventsBound = true;

            $(document).on('click', '.aips-add-section-btn', this.openAddSectionModal);
            $(document).on('click', '.aips-save-section', this.saveSection);
            $(document).on('click', '.aips-edit-section', this.editSection);
            $(document).on('click', '.aips-delete-section', this.deleteSection);

            // Section Search
            $(document).on('keyup search', '#aips-section-search', this.filterSections);
            $(document).on('click', '#aips-section-search-clear', this.clearSectionSearch);
            $(document).on('click', '.aips-clear-section-search-btn', this.clearSectionSearch);
        },

        /**
         * Register event listeners for Authors search.
         */
        bindAuthorEvents: function() {
            if (this._authorEventsBound) {
                return;
            }
            this._authorEventsBound = true;

            $(document).on('keyup search', '#aips-author-search', this.filterAuthors);
            $(document).on('click', '#aips-author-search-clear', this.clearAuthorSearch);
            $(document).on('click', '.aips-clear-author-search-btn', this.clearAuthorSearch);
        },

        /**
         * Register event listeners for Settings page actions.
         */
        bindSettingsEvents: function() {
            if (this._adminCoreSettingsEventsBound) {
                return;
            }
            this._adminCoreSettingsEventsBound = true;

            $(document).on('click', '#aips-test-connection', this.testConnection);
        },

        /**
         * Copy the `data-clipboard-text` value of the clicked button to the
         * user's clipboard.
         *
         * On success, briefly swaps the button label to "Copied!" (or swaps the
         * dashicon to a checkmark for icon-only `.aips-copy-btn-small` buttons).
         * Falls back to `document.execCommand('copy')` when the Clipboard API
         * is unavailable.
         *
         * @param {Event} e - Click event from an `.aips-copy-btn` element.
         */
        copyToClipboard: function(e) {
            e.preventDefault();
            var $btn = $(this);
            var text = $btn.data('clipboard-text');

            if (!text) return;

            var showSuccess = function() {
                // If button has specific small/icon class or no text content, swap icon
                if ($btn.hasClass('aips-copy-btn-small') || $btn.text().trim().length === 0) {
                    var $icon = $btn.find('.dashicons');
                    if ($icon.length) {
                        var originalClass = $icon.attr('class');
                        $icon.removeClass().addClass('dashicons dashicons-yes');
                        setTimeout(function() {
                            $icon.attr('class', originalClass);
                        }, 2000);
                        return;
                    }
                }

                // Standard text swap
                var originalText = $btn.text();
                // Store original HTML if needed, but text() is usually enough for text buttons
                // For safety, let's use html() to be robust
                var originalHtml = $btn.html();

                $btn.text('Copied!');
                setTimeout(function() {
                    $btn.html(originalHtml);
                }, 2000);
            };

            // Fallback for older browsers
            if (!navigator.clipboard) {
                var textArea = document.createElement("textarea");
                textArea.value = text;
                document.body.appendChild(textArea);
                textArea.select();
                try {
                    document.execCommand('copy');
                    showSuccess();
                } catch (err) {
                    console.error('Fallback: Oops, unable to copy', err);
                }
                document.body.removeChild(textArea);
                return;
            }

            navigator.clipboard.writeText(text).then(function() {
                showSuccess();
            }, function(err) {
                console.error('Async: Could not copy text: ', err);
            });
        },

        /**
         * Test the connection to the configured AI engine.
         *
         * Sends an AJAX request to the `aips_test_connection` action and
         * displays a success or error status message next to the button.
         *
         * @param {Event} e - Click event from the `#aips-test-connection` button.
         */
        testConnection: function(e) {
            e.preventDefault();
            var $btn = $(this);
            var $spinner = $btn.next('.spinner');
            var $result = $spinner.next('#aips-connection-result');

            $btn.prop('disabled', true);
            $spinner.addClass('is-active');
            $result.removeClass('aips-status-ok aips-status-error').text('');

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_test_connection',
                    nonce: aipsAjax.nonce
                },
                success: function(response) {
                    // The message is plain text and can include AI provider
                    // error text, so it is always escaped before insertion.
                    var message = AIPS.Utilities.escapeHtml((response && response.data && response.data.message) || '');
                    if (response && response.success) {
                        $result.addClass('aips-status-ok').html('<span class="dashicons dashicons-yes"></span> ' + message);
                    } else {
                        $result.addClass('aips-status-error').html('<span class="dashicons dashicons-warning"></span> ' + message);
                    }
                },
                error: function() {
                    $result.addClass('aips-status-error').text(aipsAdminL10n.errorTryAgain);
                },
                complete: function() {
                    $btn.prop('disabled', false);
                    $spinner.removeClass('is-active');
                }
            });
        },

        /**
         * Switch to an AIPS sub-tab identified by the clicked `.aips-tab-link`'s
         * `data-tab` attribute.
         *
         * Toggles the `.active` class on the tab links, shows the matching
         * `.aips-tab-content` panel, and fires the custom `aips:tabSwitch` event
         * on `document` so other modules can react.
         *
         * @param {Event} e - Click event from an `.aips-tab-link` element.
         */
        switchAipsTab: function(e) {
            var $tabLink = $(e.currentTarget);
            var tabId = $tabLink.data('tab');
            var routeTab = $tabLink.attr('data-route-tab') || '';

            // Links without data-tab (for example Diagnostics top-level tabs)
            // are regular navigation links and should not be intercepted.
            if (!tabId) {
                return;
            }

            var href = $tabLink.attr('href');
            var isRegularUrl = href && href !== '#' && href.indexOf('#') !== 0 && !href.startsWith('javascript:');

            // Server-rendered hub links always navigate, even if an unrelated panel
            // happens to have the same ID elsewhere in the document.
            if (isRegularUrl) {
                return;
            }

            e.preventDefault();
            var $tabNav = $tabLink.closest('.aips-tab-nav, .aips-topics-tabs, .aips-page-tabs, .aips-rail-nav, .aips-rail-sidebar');

            if (!$tabNav.length) {
                $tabNav = $tabLink.parent();
            }
            var tabGroup = $tabNav.attr('data-aips-tab-group') || $tabNav.attr('id') || '';

            // Update active state only for the local tab nav
            $tabNav.find('.aips-tab-link, .aips-rail-item').removeClass('active').attr('aria-selected', 'false');
            $tabLink.addClass('active').attr('aria-selected', 'true');

            // Check if within vertical rail layout
            var $railLayout = $tabNav.closest('.aips-rail-layout');
            if ($railLayout.length) {
                var $railMain = $railLayout.find('.aips-rail-main');
                var $targetTab = $railMain.find('#' + tabId + '-tab, #' + tabId).first();
                if ($targetTab.length) {
                    var $parentContainer = $targetTab.parent();
                    $parentContainer.children('.aips-tab-content').hide().removeClass('active').attr('aria-hidden', 'true');
                    $targetTab.show().addClass('active').attr('aria-hidden', 'false');
                    $targetTab.find('.aips-tab-content:not(.active)').hide().attr('aria-hidden', 'true');
                    $targetTab.find('.aips-tab-content.active').show().attr('aria-hidden', 'false');
                }

                AIPS.syncPageHeaderFromRail($tabLink);
                AIPS.syncDocumentTitleFromRail($tabLink, routeTab || tabId);

                // Scroll page back to top when switching tabs in vertical rail layout or settings
                try {
                    var prefersReducedMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
                    window.scrollTo({
                        top: 0,
                        left: 0,
                        behavior: prefersReducedMotion ? 'auto' : 'smooth'
                    });
                } catch (scrollErr) {
                    window.scrollTo(0, 0);
                }
            } else {
                var $container = $tabNav.parent();
                var $scopedTabs = $container.children('.aips-tab-content');

                if ($scopedTabs.length) {
                    $scopedTabs.hide().removeClass('active').addClass('aips-is-hidden').attr('aria-hidden', 'true');
                    var $targetTab = $container.children('#' + tabId + '-tab, #' + tabId);
                    if ($targetTab.length) {
                        $targetTab.removeClass('aips-is-hidden').show().addClass('active').attr('aria-hidden', 'false');
                        // Ensure active inner tab within the newly revealed panel is visible
                        $targetTab.find('.aips-tab-content:not(.active)').hide().attr('aria-hidden', 'true');
                        $targetTab.find('.aips-tab-content.active').show().attr('aria-hidden', 'false');
                    }
                } else {
                    var $scope = $tabNav.closest('.aips-page-container, .aips-modal-content, .aips-modal-body, .wrap');
                    if (!$scope.length) {
                        $scope = $(document);
                    }
                    $scope.children('.aips-tab-content').hide().removeClass('active').addClass('aips-is-hidden').attr('aria-hidden', 'true');
                    var $targetTab = $scope.find('#' + tabId + '-tab, #' + tabId).first();
                    if ($targetTab.length) {
                        $targetTab.removeClass('aips-is-hidden').show().addClass('active').attr('aria-hidden', 'false');
                        $targetTab.find('.aips-tab-content:not(.active)').hide().attr('aria-hidden', 'true');
                        $targetTab.find('.aips-tab-content.active').show().attr('aria-hidden', 'false');
                    }
                }

                // Route-mapped page tabs (e.g. Studio structures / structure-sections)
                // change the server tab, so keep document.title in step with it.
                if (routeTab && !$tabLink.closest('.aips-modal').length) {
                    AIPS.syncDocumentTitleFromRail($tabLink, routeTab);
                }
            }

            // In-page tabs without a route keep the server tab, and modal tabs
            // do not change the page URL at all.
            var isModalTab = !!$tabLink.closest('.aips-modal').length;
            if (routeTab || !isModalTab) {
                try {
                    if (window.history && window.history.replaceState) {
                        var currentUrl = new URL(window.location.href);
                        if (routeTab) {
                            currentUrl.searchParams.set('tab', routeTab);
                        }
                        if (!isModalTab) {
                            currentUrl.hash = tabId;
                        }
                        window.history.replaceState(null, '', currentUrl.toString());
                    } else if (!isModalTab) {
                        window.location.hash = tabId;
                    }
                } catch (err) {
                    if (!isModalTab) {
                        window.location.hash = tabId;
                    }
                }
            }

            // Keep form referer updated with active tab so server redirects preserve tab
            var $refererInputs = $('input[name="_wp_http_referer"]');
            if (routeTab && $refererInputs.length) {
                $refererInputs.each(function() {
                    var val = $(this).val();
                    if (val) {
                        try {
                            var refUrl = new URL(val, window.location.origin);
                            refUrl.searchParams.set('tab', routeTab);
                            $(this).val(refUrl.pathname + refUrl.search + refUrl.hash);
                        } catch (e) {
                            if (val.indexOf('tab=') > -1) {
                                val = val.replace(/([?&])tab=[^&#]*/, '$1tab=' + encodeURIComponent(routeTab));
                            } else {
                                val += (val.indexOf('?') > -1 ? '&' : '?') + 'tab=' + encodeURIComponent(routeTab);
                            }
                            $(this).val(val);
                        }
                    }
                });
            }

            // Update any hidden active_tab fields
            if (routeTab) {
                $('input[name="active_tab"], #aips_active_tab').val(tabId);
            }

            // Notify other modules of the tab switch.
            // Passes tabId (string) as the first argument: $(document).on('aips:tabSwitch', function(e, tabId) { ... })
            $(document).trigger('aips:tabSwitch', [tabId, { group: tabGroup, routeTab: routeTab }]);
        },

        /**
         * Keep the page header breadcrumb and subtitle aligned with the active rail item.
         *
         * @param {jQuery} $tabLink Active rail or tab link.
         * @return {void}
         */
        syncPageHeaderFromRail: function($tabLink) {
            var label = String($tabLink.find('.aips-rail-title').first().text() || '').trim();
            var desc = String($tabLink.find('.aips-rail-desc').first().text() || '').trim();
            var $header = $tabLink.closest('.aips-page-container').find('.aips-page-header').first();
            if (!$header.length) {
                return;
            }

            var $current = $header.find('.aips-title-breadcrumb-current').last();
            if ($current.length && label) {
                $current.text(label);
            } else if (label) {
                var $ctx = $header.find('.aips-page-context-label');
                if ($ctx.length) {
                    $ctx.text(label);
                }
            }

            if (desc) {
                var $desc = $header.find('.aips-page-description');
                if ($desc.length) {
                    $desc.text(desc);
                } else {
                    $header.find('.aips-page-title').after($('<p/>', {
                        'class': 'aips-page-description',
                        text: desc
                    }));
                }
            }
        },

        /**
         * Keep `document.title` synchronized when switching rail or route-mapped tabs client-side.
         *
         * Preserves the `‹ AI Post Scheduler ‹ Site Name — WordPress` suffix rendered
         * by PHP while updating the leading `{Section} ‹ {Hub}` segment.
         *
         * @param {jQuery} $tabLink Active rail link.
         * @param {string} tabId    Active tab key.
         * @return {void}
         */
        syncDocumentTitleFromRail: function($tabLink, tabId) {
            if (typeof aipsAdminL10n === 'undefined' || !aipsAdminL10n.hubTitle || !aipsAdminL10n.pluginTitle) {
                return;
            }

            var sectionLabels = aipsAdminL10n.sectionLabels || {};
            var label = (tabId && Object.prototype.hasOwnProperty.call(sectionLabels, tabId))
                ? String(sectionLabels[tabId] || '').trim()
                : String($tabLink.find('.aips-rail-title').first().text() || '').trim();
            if (!label && typeof $tabLink.text === 'function') {
                label = String($tabLink.text() || '').trim();
            }
            var hubTitle = String(aipsAdminL10n.hubTitle).trim();
            var pluginTitle = String(aipsAdminL10n.pluginTitle).trim();
            var defaultTab = String(aipsAdminL10n.defaultTab || '').trim();
            var sep = ' \u2039 ';
            var marker = sep + pluginTitle;
            var currentTitle = String(document.title || '');
            var markerIndex = currentTitle.indexOf(marker);
            var suffix = markerIndex !== -1 ? currentTitle.slice(markerIndex) : marker;
            var prefix = (label && label !== hubTitle && (!defaultTab || tabId !== defaultTab))
                ? (label + sep + hubTitle)
                : hubTitle;

            document.title = prefix + suffix;
        },

        /**
         * Append the current URL hash to a form's `action` attribute before
         * submission so that the active tab is preserved after the page reloads.
         *
         * Bound to the `submit` event on `.aips-post-review-filters` and
         * `form[action*="aips-generated-posts"]`.
         *
         * @param {Event} e - Submit event from the form element.
         */
        preserveTabOnSubmit: function(e) {
            var $form = $(this);
            var tabId = '';
            var hash = window.location.hash;
            if (hash) {
                tabId = hash.substring(1).replace(/^\/+/, '');
            }
            if (!tabId) {
                try {
                    tabId = new URLSearchParams(window.location.search).get('tab') || '';
                } catch (err) {}
            }
            if (!tabId) {
                var $activeTab = $form.closest('.aips-tab-content');
                if ($activeTab.length && $activeTab.attr('id')) {
                    tabId = $activeTab.attr('id').replace(/-tab$/, '');
                }
            }
            if (tabId) {
                var $tabInput = $form.find('input[name="tab"]');
                if (!$tabInput.length) {
                    $form.append($('<input type="hidden" name="tab">').val(tabId));
                } else {
                    $tabInput.val(tabId);
                }
            }
            if (hash) {
                var action = $form.attr('action') || window.location.pathname + window.location.search;
                action = action.split('#')[0];
                $form.attr('action', action + hash);
            }
        },

        /**
         * Show or hide the Source Groups selector based on the Include Sources checkbox.
         *
         * @return {void}
         */
        toggleSourceGroupsSelector: function() {
            var checked = $('#include_sources').is(':checked');
            $('#template-source-groups-selector').toggle(checked);
        },

        /**
         * Counts each time the template form is loaded for a new or existing
         * template, so a slow save can tell its form has since been replaced.
         *
         * @type {number}
         */
        templateFormSession: 0,

        /**
         * Reset and open the template modal in "Add New" mode.
         *
         * Clears the form, resets the media selection and AI variables panel,
         * initialises the wizard to step 1, and displays the modal.
         *
         * @param {Event} e - Click event from an `.aips-add-template-btn` element.
         */
        openTemplateModal: function(e) {
            if (e) {
                e.preventDefault();
            }
            AIPS.bindTemplateEvents();
            AIPS.templateFormSession++;
            $('#aips-template-form .aips-unavailable-option').remove();
            $('#aips-template-form')[0].reset();
            AIPS.resetIntegrationsPanel();
			subjectPolicy('#template_subject_policy', {});
            $('#template_id').val('');
            $('#template_affiliate_link_override_id').val('');
            AIPS.toggleAffiliateOffer();
            $('#template_ad_slot_profile_id').val('0');
            AIPS.setContentSections(null);
            AIPS.setTemplateVoice(0);
            $('#aips-template-modal').find('.aips-modal-title').text(aipsTemplatesL10n.addNewTemplate);
            $('#featured_image_source').val('ai_prompt');
            $('#featured_image_unsplash_keywords').val('');
            $('#template_post_type').val('post').prop('disabled', false);
            $('#template_post_type_locked_notice').hide();
            AIPS.toggleTemplatePostTypeFields();
            AIPS.setMediaSelection([]);
            AIPS.toggleImagePrompt();
            $('#aips-template-post-images-list .aips-post-image-card').remove();
            $('#aips-template-post-images-list .aips-post-images-empty-state').show();
            $('#generate_slug').prop('checked', false);
            $('#slug_prompt').val('');
            AIPS.toggleSlugPrompt();
            // Reset AI Variables panel
            AIPS.updateAIVariablesPanel([]);
            // Reset source groups
            $('.aips-template-source-group-cb').prop('checked', false);
            $('#template-source-groups-selector').hide();
            // Initialize wizard to step 1
            AIPS.wizardGoToStep(1, $('#aips-template-modal'));
            $('#aips-template-modal').show();
        },

        /**
         * Select an ad-slot profile in a template or schedule form.
         *
         * Falls back to "0" (none / inherit) when the saved profile is not in
         * the list any more (for example, it was deleted), so the select never
         * ends up with no option chosen.
         *
         * @param {string}             selector  Select element selector.
         * @param {number|string|null} profileId Saved ad_slot_profile_id.
         */
        setAdSlotProfileSelect: function(selector, profileId) {
            var $select = $(selector);
            if (!$select.length) {
                return;
            }
            var value = String(parseInt(profileId, 10) || 0);
            if (!$select.find('option[value="' + value + '"]').length) {
                value = '0';
            }
            $select.val(value);
        },

        /**
         * Read the template wizard's content section fields.
         *
         * Each field carries `data-aips-content-section` with its settings
         * key. Checkboxes send 1/0 and numbers their value; the server
         * normalises and clamps everything (AIPS_Content_Sections).
         *
         * @return {Object} Settings keyed by name, or an empty object when the fieldset is absent.
         */
        collectContentSections: function() {
            var settings = {};
            $('#template_content_sections [data-aips-content-section]').each(function() {
                var $field = $(this);
                var key = $field.data('aips-content-section');
                settings[key] = $field.is(':checkbox') ? ($field.is(':checked') ? 1 : 0) : $field.val();
            });
            return settings;
        },

        /**
         * Fill the template wizard's content section fields.
         *
         * @param {Object|string|null} settings Saved settings (object or JSON string); empty resets to the defaults in the markup.
         */
        setContentSections: function(settings) {
            if (typeof settings === 'string') {
                try {
                    settings = settings ? JSON.parse(settings) : {};
                } catch (parseErr) {
                    settings = {};
                }
            }
            settings = settings || {};

            $('#template_content_sections [data-aips-content-section]').each(function() {
                var $field = $(this);
                var key = $field.data('aips-content-section');
                if ($field.is(':checkbox')) {
                    $field.prop('checked', settings[key] == 1 || settings[key] === true);
                } else {
                    $field.val(Object.prototype.hasOwnProperty.call(settings, key) ? settings[key] : $field.prop('defaultValue'));
                }
            });
            AIPS.toggleContentSectionsFields();
        },

        /**
         * Show each content section's extra fields only while it is on.
         */
        toggleContentSectionsFields: function() {
            $('#template_content_sections [data-aips-content-sections-for]').each(function() {
                var $sub = $(this);
                var key = $sub.data('aips-content-sections-for');
                $sub.toggle($('#template_content_sections [data-aips-content-section="' + key + '"]').is(':checked'));
            });
        },

        /**
         * Select a saved value in a form dropdown, adding it when it is missing.
         *
         * A dropdown can stop offering a saved value: the template or structure
         * was switched off, or the author's role changed. Selecting nothing would
         * make the next save clear the value, so it is added as "(unavailable)".
         *
         * @param {string}             selector Select element selector.
         * @param {number|string|null} saved    Saved value; empty selects the blank option.
         * @param {string}             [label]  Name to show for a missing value.
         */
        setSavedSelectValue: function(selector, saved, label) {
            var $select = $(selector);
            var value = (saved && String(saved) !== '0') ? String(saved) : '';

            $select.find('.aips-unavailable-option').remove();

            var exists = $select.find('option').filter(function() {
                return this.value === value;
            }).length > 0;

            if (value && !exists) {
                var names = $select.data('unavailable') || {};
                var name = label || names[value] || ('#' + value);
                $select.append(
                    $('<option class="aips-unavailable-option">').val(value)
                        .text((aipsAdminL10n.savedChoiceUnavailable || '%s').replace('%s', function() { return name; }))
                );
            }
            $select.val(value);
        },

        /**
         * Select a voice in the template wizard's `#voice_id` dropdown.
         *
         * The voice list is filled over AJAX, so it may arrive after the
         * template data. The wanted voice is kept on the select until
         * `searchVoices()` finds it in the list, so saving an edited template
         * never clears its voice.
         *
		 * @param {number|string|null} voiceId Voice ID, or 0/empty for no voice.
		 * @param {string} voiceName Voice label returned with the template.
         */
		setTemplateVoice: function(voiceId, voiceName) {
            var $select = $('#voice_id');
            var value = voiceId ? String(voiceId) : '0';

            if (value === '0') {
                $select.removeData('aipsSelectedVoice').val('0');
                return;
            }

            if ($select.find('option[value="' + value + '"]').length) {
                $select.removeData('aipsSelectedVoice').val(value);
                return;
            }

			$select
				.append($('<option>').val(value).text(voiceName || value))
				.val(value)
				.data('aipsSelectedVoice', value);
        },

        /**
         * Clear the integrations panel so it never shows another template's fields.
         */
        resetIntegrationsPanel: function() {
            if (AIPS.Integrations && typeof AIPS.Integrations.resetPanel === 'function') {
                AIPS.Integrations.resetPanel();
            }
        },

        /**
         * Fetch a template's data via AJAX and open the modal in "Edit" mode.
         *
         * Reads the template ID from the clicked element's `data-id` attribute,
         * then populates every form field (including media selection and voice)
         * before showing the modal at wizard step 1.
         *
         * @param {Event} e - Click event from an `.aips-edit-template` element.
         */
        editTemplate: function(e) {
            e.preventDefault();
            var id = $(this).data('id');
            var $btn = $(this);

            $btn.prop('disabled', true);

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_get_template',
                    nonce: aipsAjax.nonce,
                    template_id: id
                },
                success: function(response) {
                    if (response.success) {
                        var t = response.data.template;
                        var selectedCategories = [];
                        if (Array.isArray(t.post_category)) {
                            selectedCategories = t.post_category.map(String);
                        } else if (typeof t.post_category === 'string' && t.post_category.length) {
                            try {
                                var parsedPostCategory = JSON.parse(t.post_category);
                                if (Array.isArray(parsedPostCategory)) {
                                    selectedCategories = parsedPostCategory.map(String);
                                } else if (Number.isInteger(parsedPostCategory) && parsedPostCategory > 0) {
                                    selectedCategories = [String(parsedPostCategory)];
                                }
                            } catch (err) {
                                var parsedCategory = parseInt(t.post_category, 10);
                                if (!isNaN(parsedCategory) && parsedCategory > 0) {
                                    selectedCategories = [String(parsedCategory)];
                                }
                            }
                        } else if (Number.isInteger(t.post_category) && t.post_category > 0) {
                            selectedCategories = [String(t.post_category)];
                        }
                        AIPS.templateFormSession++;
                        AIPS.resetIntegrationsPanel();
                        $('#template_id').val(t.id);
                        $('#template_name').val(t.name);
                        $('#template_description').val(t.description || '');
                        $('#prompt_template').val(t.prompt_template);
                        $('#title_prompt').val(t.title_prompt);
						$('#subject_prompt').val(t.subject_prompt || '');
						subjectPolicy('#template_subject_policy', t.subject_policy || {});
                        $('#post_quantity').val(t.post_quantity || 1);
						AIPS.setTemplateVoice(t.voice_id, t.voice_name);
                        $('#generate_featured_image').prop('checked', t.generate_featured_image == 1);
                        $('#image_prompt').val(t.image_prompt || '');
                        $('#featured_image_source').val(t.featured_image_source || 'ai_prompt');
                        $('#featured_image_unsplash_keywords').val(t.featured_image_unsplash_keywords || '');
                        AIPS.setMediaSelection(t.featured_image_media_ids || '');
                        $('#template_post_type').val(t.post_type || 'post').prop('disabled', true);
                        $('#template_post_type_locked_notice').show();
                        AIPS.toggleTemplatePostTypeFields();
                        AIPS.setSavedSelectValue('#post_status', t.post_status || 'draft', t.post_status);
                        $('#post_category').val(selectedCategories);
                        $('#post_tags').val(t.post_tags);
                        AIPS.setSavedSelectValue('#post_author', t.post_author, t.post_author_name);
                        $('#is_active').prop('checked', t.is_active == 1);
                        $('#generate_slug').prop('checked', t.generate_slug == 1);
                        $('#slug_prompt').val(t.slug_prompt || '');
                        AIPS.toggleSlugPrompt();
                        AIPS.toggleImagePrompt();
                        AIPS.toggleFeaturedImageSourceFields();

                        // Populate Post Content Images
                        $('#aips-template-post-images-list .aips-post-image-card').remove();
                        if (t.post_images && t.post_images.length && AIPS.PostImages) {
                            $('#aips-template-post-images-list .aips-post-images-empty-state').hide();
                            t.post_images.forEach(function(img, idx) {
                                AIPS.PostImages.renderCard($('#aips-template-post-images-list'), img, idx, 'template_post_images');
                            });
                        } else {
                            $('#aips-template-post-images-list .aips-post-images-empty-state').show();
                        }

                        // Restore affiliate links setting.
                        $('#affiliate_links_enabled').prop('checked', t.affiliate_links_enabled == 1);
                        AIPS.setSavedSelectValue('#template_affiliate_link_override_id', t.affiliate_link_override_id);
                        AIPS.toggleAffiliateOffer();
                        AIPS.setAdSlotProfileSelect('#template_ad_slot_profile_id', t.ad_slot_profile_id);
                        AIPS.setContentSections(t.content_sections);

                        // Restore source group settings.
                        var includeSources = t.include_sources == 1;
                        $('#include_sources').prop('checked', includeSources);
                        $('#template-source-groups-selector').toggle(includeSources);
                        $('.aips-template-source-group-cb').prop('checked', false);
                        var sgIds = [];
                        try {
                            sgIds = JSON.parse(t.source_group_ids || '[]');
                        } catch (parseErr) {
                            sgIds = [];
                        }
                        sgIds.forEach(function(tid) {
                            $('.aips-template-source-group-cb[value="' + tid + '"]').prop('checked', true);
                        });

                        // Scan for AI Variables after loading template data
                        AIPS.initAIVariablesScanner();
                        $('#aips-template-modal').find('.aips-modal-title').text(aipsTemplatesL10n.editTemplate);
                        // Initialize wizard to step 1
                        AIPS.wizardGoToStep(1, $('#aips-template-modal'));
                        $('#aips-template-modal').show();
                    } else {
                        AIPS.Utilities.showToast(response.data.message, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                },
                complete: function() {
                    $btn.prop('disabled', false);
                }
            });
        },

        /**
         * Duplicate an existing template via AJAX after user confirmation.
         *
         * Shows a confirmation dialog, then sends the `aips_clone_template`
         * AJAX action. On success, refreshes the template list and automatically
         * opens the wizard in edit mode for the newly cloned template to streamline
         * the duplication flow.
         *
         * @param {Event} e - Click event from an `.aips-clone-template` element.
         */
        cloneTemplate: function(e) {
            e.preventDefault();
            var $btn = $(this);
            var id = $btn.data('id');

            AIPS.Utilities.confirm('Are you sure you want to clone this template?', 'Confirm', [
                { label: aipsAdminL10n.confirmCancelButton || 'Cancel', className: 'aips-btn aips-btn-secondary' },
                { label: 'Yes, clone', className: 'aips-btn aips-btn-primary', action: function() {
                    var req = $.ajax({
                        url: aipsAjax.ajaxUrl,
                        type: 'POST',
                        data: {
                            action: 'aips_clone_template',
                            nonce: aipsAjax.nonce,
                            template_id: id
                        },
                        success: function(response) {
                            if (response.success) {
                                AIPS.refreshContentPanel('.aips-templates-list', '#aips-template-search-no-results', function() {
                                    if (response.data.template_id) {
                                        // Find the edit button for the newly cloned template and trigger it
                                        var $editBtn = $('.aips-edit-template[data-id="' + response.data.template_id + '"]');
                                        if ($editBtn.length) {
                                            $editBtn.trigger('click');
                                        }
                                    }
                                });
                            } else {
                                AIPS.Utilities.showToast(response.data.message, 'error');
                            }
                        },
                        error: function() {
                            AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                        }
                    });

                    AIPS.Utilities.withLock($btn, req, { loadingText: 'Cloning...' });
                }}
            ]);
        },

        /**
         * Delete a template.
         *
         * Confirms deletion using the standard AIPS.Utilities.confirm modal.
         * On confirm, sends the `aips_delete_template` AJAX action and removes
         * the table row on success.
         *
         * @param {Event} e - Click event from an `.aips-delete-template` element.
         */
        deleteTemplate: function(e) {
            e.preventDefault();
            var $btn = $(this);
            var id = $btn.data('id');
            var $row = $btn.closest('tr');

            AIPS.Utilities.confirm(aipsAdminL10n.deleteTemplateConfirm || 'Are you sure you want to delete this template?', 'Confirm', [
                { label: aipsAdminL10n.confirmCancelButton || 'Cancel', className: 'aips-btn aips-btn-secondary' },
                { label: aipsAdminL10n.confirmDeleteButton || 'Delete', className: 'aips-btn aips-btn-danger-solid', action: function() {
                    var req = $.ajax({
                        url: aipsAjax.ajaxUrl,
                        type: 'POST',
                        data: {
                            action: 'aips_delete_template',
                            nonce: aipsAjax.nonce,
                            template_id: id
                        },
                        success: function(response) {
                            if (response.success) {
                                if (response.data.paused_schedules) {
                                    AIPS.Utilities.showToast(response.data.message, 'warning');
                                }
                                $row.fadeOut(function() {
                                    $(this).remove();
                                });
                            } else {
                                AIPS.Utilities.showToast(response.data.message || 'Failed to delete template.', 'error');
                            }
                        },
                        error: function() {
                            AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain || 'Failed to delete template.', 'error');
                        }
                    });

                    AIPS.Utilities.withLock($btn, req, { loadingText: 'Deleting...' });
                }}
            ]);
        },

        /**
         * Validate and save the template form via AJAX.
         *
         * Runs HTML5 form validation before submitting. On success, stores the
         * returned template ID and switches the wizard to the post-save actions
         * panel via `showPostSaveActions()`.
         *
         * @param {Event} e - Click event from an `.aips-save-template` element.
         */
        saveTemplate: function(e) {
            e.preventDefault();
            var $btn = $(this);
            var $form = $('#aips-template-form');

            // Cross-step validation: navigate to the first step with an unfilled required field.
            var invalid = AIPS.getFirstInvalidStep($('#aips-template-modal'));
            if (invalid) {
                AIPS.Utilities.showToast(invalid.message, 'warning');
                AIPS.wizardGoToStep(invalid.step, $('#aips-template-modal'));
                $(invalid.selector).focus();
                return;
            }

            if (!$form[0].checkValidity()) {
                $form[0].reportValidity();
                return;
            }

            var formSession = AIPS.templateFormSession;
            var req = $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_save_template',
                    nonce: aipsAjax.nonce,
                    template_id: $('#template_id').val(),
                    name: $('#template_name').val(),
                    description: $('#template_description').val(),
                    prompt_template: $('#prompt_template').val(),
                    title_prompt: $('#title_prompt').val(),
					subject_prompt: $('#subject_prompt').val(),
					subject_policy: subjectPolicy('#template_subject_policy'),
                    voice_id: $('#voice_id').val(),
                    post_quantity: $('#post_quantity').val(),
                    generate_featured_image: $('#generate_featured_image').is(':checked') ? 1 : 0,
                    generate_slug: $('#generate_slug').is(':checked') ? 1 : 0,
                    slug_prompt: $('#slug_prompt').val() || '',
                    image_prompt: $('#image_prompt').val(),
                    featured_image_source: $('#featured_image_source').val(),
                    featured_image_unsplash_keywords: $('#featured_image_unsplash_keywords').val(),
                    featured_image_media_ids: $('#featured_image_media_ids').val(),
                    template_post_images: (AIPS.PostImages && typeof AIPS.PostImages.collectImages === 'function') ? AIPS.PostImages.collectImages($('#aips-template-post-images-list')) : [],
                    post_type: $('#template_post_type').val(),
                    post_status: $('#post_status').val(),
                    post_category: $('#post_category').val(),
                    post_tags: $('#post_tags').val(),
                    post_author: $('#post_author').val(),
                    include_sources: $('#include_sources').is(':checked') ? 1 : 0,
                    affiliate_links_enabled: $('#affiliate_links_enabled').is(':checked') ? 1 : 0,
                    affiliate_link_override_id: $('#template_affiliate_link_override_id').val() || null,
                    ad_slot_profile_id: $('#template_ad_slot_profile_id').val() || 0,
                    content_sections: AIPS.collectContentSections(),
                    source_group_ids: AIPS.getTemplateSourceGroupIds(),
                    is_active: $('#is_active').is(':checked') ? 1 : 0
                },
                success: function(response) {
                    if (response.success) {
                        var savedId = response.data.template_id;
                        if (response.data && response.data.slicing_notice && response.data.slicing_notice.message) {
                            AIPS.Utilities.showToast(response.data.slicing_notice.message, 'warning');
                        }
                        if (response.data.schedule_notice) {
                            AIPS.Utilities.showToast(response.data.schedule_notice, 'warning');
                        }
                        AIPS.lastSavedTemplateId = savedId;
                        if (formSession !== AIPS.templateFormSession) {
                            // Another template was opened while saving; leave its form alone.
                            AIPS.Utilities.showToast(response.data.message, 'success');
                            AIPS.refreshContentPanel('.aips-templates-list', '#aips-template-search-no-results');
                            return;
                        }
                        AIPS.showPostSaveActions(savedId);
                    } else {
                        AIPS.Utilities.showToast(response.data.message, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                }
            });

            AIPS.Utilities.withLock($btn, req, { loadingText: aipsAdminL10n.saving });
        },

        /**
         * Save the current template form as an inactive draft.
         *
         * Requires at least the template name to be filled in. Sends the
         * `aips_save_template` AJAX action with `is_active=0` and updates the
         * template_id on success without reloading the page.
         *
         * @param {Event} e - Click event from an `.aips-save-draft-template` element.
         */
        saveDraftTemplate: function(e) {
            e.preventDefault();
            var $btn = $(this);

            // Validate at least name is provided
            var nameRule = WIZARD_REQUIRED_FIELDS.filter(function(r) { return r.step === 1; })[0];
            if (nameRule && !$(nameRule.selector).val().trim()) {
                AIPS.Utilities.showToast(aipsTemplatesL10n[nameRule.messageKey], 'warning');
                $(nameRule.selector).focus();
                AIPS.wizardGoToStep(1, $('#aips-template-modal'));
                return;
            }

            var formSession = AIPS.templateFormSession;
            var req = $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_save_template',
                    nonce: aipsAjax.nonce,
                    template_id: $('#template_id').val(),
                    name: $('#template_name').val(),
                    description: $('#template_description').val(),
                    prompt_template: $('#prompt_template').val() || '',
                    title_prompt: $('#title_prompt').val(),
					subject_prompt: $('#subject_prompt').val(),
					subject_policy: subjectPolicy('#template_subject_policy'),
                    voice_id: $('#voice_id').val(),
                    post_quantity: $('#post_quantity').val(),
                    generate_featured_image: $('#generate_featured_image').is(':checked') ? 1 : 0,
                    generate_slug: $('#generate_slug').is(':checked') ? 1 : 0,
                    slug_prompt: $('#slug_prompt').val() || '',
                    image_prompt: $('#image_prompt').val(),
                    featured_image_source: $('#featured_image_source').val(),
                    featured_image_unsplash_keywords: $('#featured_image_unsplash_keywords').val(),
                    featured_image_media_ids: $('#featured_image_media_ids').val(),
                    template_post_images: (AIPS.PostImages && typeof AIPS.PostImages.collectImages === 'function') ? AIPS.PostImages.collectImages($('#aips-template-post-images-list')) : [],
                    post_type: $('#template_post_type').val(),
                    post_status: $('#post_status').val(),
                    post_category: $('#post_category').val(),
                    post_tags: $('#post_tags').val(),
                    post_author: $('#post_author').val(),
                    include_sources: $('#include_sources').is(':checked') ? 1 : 0,
                    affiliate_links_enabled: $('#affiliate_links_enabled').is(':checked') ? 1 : 0,
                    affiliate_link_override_id: $('#template_affiliate_link_override_id').val() || null,
                    ad_slot_profile_id: $('#template_ad_slot_profile_id').val() || 0,
                    content_sections: AIPS.collectContentSections(),
                    source_group_ids: AIPS.getTemplateSourceGroupIds(),
                    is_active: 0 // Save as inactive draft
                },
                success: function(response) {
                    if (response.success) {
                        // Update the template_id so subsequent saves update the same draft,
                        // unless another template was opened while the draft was saving.
                        if (response.data && response.data.template_id && formSession === AIPS.templateFormSession) {
                            $('#template_id').val(response.data.template_id);
                            AIPS.lastSavedTemplateId = response.data.template_id;
                            // Later saves update this draft, so the modal is now editing it.
                            $('#aips-template-modal').find('.aips-modal-title').text(aipsTemplatesL10n.editTemplate);

                            // post_type is write-once server-side as of this save;
                            // lock the field so the UI doesn't imply it's still changeable.
                            $('#template_post_type').prop('disabled', true);
                            $('#template_post_type_locked_notice').show();
                            AIPS.toggleTemplatePostTypeFields();
                        }

                        AIPS.Utilities.showToast(aipsTemplatesL10n.draftSaved, 'success');

                        if (response.data && response.data.slicing_notice && response.data.slicing_notice.message) {
                            AIPS.Utilities.showToast(response.data.slicing_notice.message, 'warning');
                        }
                        AIPS.refreshContentPanel('.aips-templates-list', '#aips-template-search-no-results');
                    } else {
                        AIPS.Utilities.showToast(response.data.message, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                }
            });

            AIPS.Utilities.withLock($btn, req, {
                loadingText: '<span class="dashicons dashicons-cloud-saved"></span> ' + aipsAdminL10n.saving,
                isHtml: true,
                timeout: 30000
            });
        },

        /**
         * Collect the source group IDs ticked in the template form.
         *
         * @return {string[]} Checked source group term IDs.
         */
        getTemplateSourceGroupIds: function() {
            return $('.aips-template-source-group-cb:checked').map(function() {
                return $(this).val();
            }).get();
        },

        /**
         * Run a one-off test generation using the current template form values.
         *
         * Cross-validates all required wizard fields across steps. If any required
         * field is missing (like template name or content prompt), it automatically
         * navigates to the first invalid step and focuses the field. Sends the
         * `aips_test_template` AJAX action with `post_quantity` forced to 1, then
         * displays the generated title, excerpt, content, and optional image prompt
         * in the test-result modal.
         *
         * @param {Event} e - Click event from an `.aips-test-template` element.
         */
        testTemplate: function(e) {
            e.preventDefault();

            // Cross-step validation: navigate to the first step with an unfilled required field.
            var invalid = AIPS.getFirstInvalidStep($('#aips-template-modal'));
            if (invalid) {
                AIPS.Utilities.showToast(invalid.message, 'warning');
                AIPS.wizardGoToStep(invalid.step, $('#aips-template-modal'));
                $(invalid.selector).focus();
                return;
            }

            var $btn = $(this);

            // Gather all form data
            var data = {
                action: 'aips_test_template',
                nonce: aipsAjax.nonce,
                template_id: $('#template_id').val(),
                name: $('#template_name').val(),
                description: $('#template_description').val(),
                prompt_template: $('#prompt_template').val(),
                title_prompt: $('#title_prompt').val(),
					subject_prompt: $('#subject_prompt').val(),
					subject_policy: subjectPolicy('#template_subject_policy'),
                voice_id: $('#voice_id').val(),
                post_quantity: 1, // Force 1 for test
                generate_featured_image: $('#generate_featured_image').is(':checked') ? 1 : 0,
                generate_slug: $('#generate_slug').is(':checked') ? 1 : 0,
                slug_prompt: $('#slug_prompt').val() || '',
                template_post_images: (AIPS.PostImages && typeof AIPS.PostImages.collectImages === 'function') ? JSON.stringify(AIPS.PostImages.collectImages($('#aips-template-post-images-list'))) : '[]',
                image_prompt: $('#image_prompt').val(),
                featured_image_source: $('#featured_image_source').val(),
                featured_image_unsplash_keywords: $('#featured_image_unsplash_keywords').val(),
                featured_image_media_ids: $('#featured_image_media_ids').val(),
                post_status: $('#post_status').val(),
                post_category: $('#post_category').val(),
                post_tags: $('#post_tags').val(),
                post_author: $('#post_author').val(),
                content_sections: AIPS.collectContentSections(),
                include_sources: $('#include_sources').is(':checked') ? 1 : 0,
                source_group_ids: AIPS.getTemplateSourceGroupIds()
            };

            var req = $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: data,
                success: function(response) {
                    if (response.success) {
                        var result = response.data.result;

                        // Populate modal
                        $('#aips-test-title').text(result.title || '-');
                        if (result.slug) {
                            $('#aips-test-slug-row').show();
                            $('#aips-test-slug').text(result.slug);
                        } else {
                            $('#aips-test-slug-row').hide();
                        }
                        $('#aips-test-excerpt').text(result.excerpt || '-');
                        $('#aips-test-result-modal').find('.aips-modal-content-body').html(result.content || '-');

                        if (result.image_prompt) {
                            $('#aips-test-image-row').show();
                            $('#aips-test-image').text(result.image_prompt);
                        } else {
                            $('#aips-test-image-row').hide();
                        }

                        $('#aips-test-result-modal').show();
                    } else {
                        AIPS.Utilities.showToast(response.data.message || aipsAdminL10n.generationFailed, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                }
            });

            AIPS.Utilities.withLock($btn, req, {
                loadingText: '<span class="spinner is-active" style="float:none; margin:0 5px 0 0;"></span> ' + aipsAdminL10n.generating,
                isHtml: true,
                timeout: 180000
            });
        },

        /**
         * Immediately generate a post from a template without waiting for its
         * scheduled run.
         *
         * Sends the `aips_run_now` AJAX action with the template ID taken from
         * the clicked element's `data-id` attribute. Displays the success modal
         * with an optional edit link on success.
         *
         * @param {Event} e - Click event from an `.aips-run-now` element.
         */
        runNow: function(e) {
            e.preventDefault();
            var id = $(this).data('id');
            var $btn = $(this);

            var req = $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_run_now',
                    nonce: aipsAjax.nonce,
                    template_id: id
                },
                success: function(response) {
                    if (response.success) {
                        AIPS.showGeneratedPostsModal(response.data);
                    } else {
                        AIPS.Utilities.showToast(response.data.message, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                }
            });

            AIPS.Utilities.withLock($btn, req, {
                loadingText: aipsAdminL10n.generating,
                timeout: 180000
            });
        },

        /**
         * Render and display the generated-posts success modal.
         *
         * Uses server-provided summary text plus the per-post preview payload to
         * build the modal body with AIPS HTML templates.
         *
         * @param {Object} data - AJAX success payload from `aips_run_now`.
         */
        showGeneratedPostsModal: function(data) {
            var generatedCount = parseInt(data && data.generated_count, 10);
            var posts = $.isArray(data && data.posts) ? data.posts : [];
            var summaryMessage = data && data.summary_message ? data.summary_message : '';
            var noticeMessage = data && data.notice_message ? data.notice_message : '';
            var templateEngine = AIPS.Templates || null;
            var rowsHtml = '';
            var tableHtml = '';
            var $modalTitle = $('#aips-post-success-modal').find('.aips-modal-title');
            var $summary = $('#aips-success-message');
            var $notice = $('#aips-success-note');
            var $results = $('#aips-post-results-container');

            AIPS.generatedPostPreviewMap = {};

            if (isNaN(generatedCount) || generatedCount < 1) {
                generatedCount = posts.length;
            }

            if ($modalTitle.length) {
                $modalTitle.text(
                    generatedCount === 1
                        ? ($modalTitle.data('singularTitle') || 'Post Successfully Generated')
                        : ($modalTitle.data('pluralTitle') || 'Posts Successfully Generated')
                );
            }

            if ($summary.length) {
                $summary.text(summaryMessage || (generatedCount === 1 ? '1 post has been generated.' : generatedCount + ' posts have been generated.'));
            }

            if ($notice.length) {
                if (noticeMessage) {
                    $notice.text(noticeMessage).show();
                } else {
                    $notice.text('').hide();
                }
            }

            if ($results.length) {
                $results.empty();

                if (templateEngine && posts.length) {
                    $.each(posts, function(index, post) {
                        var postId = parseInt(post.id, 10);

                        if (!isNaN(postId) && postId > 0) {
                            AIPS.generatedPostPreviewMap[postId] = {
                                title: post.title || '',
                                excerpt: post.excerpt || '',
                                post_content: post.post_content || ''
                            };
                        }

                        rowsHtml += templateEngine.render('aips-tmpl-generated-post-row', {
                            post_id: postId || 0,
                            title: post.title || '',
                            excerpt: post.excerpt || '',
                            content_snippet: post.content_snippet || '',
                            edit_url: post.edit_url || '',
                            view_url: post.view_url || ''
                        });
                    });

                    tableHtml = templateEngine.renderRaw('aips-tmpl-generated-posts-table', {
                        rows: rowsHtml
                    });

                    $results.html(tableHtml);
                }
            }

            $('#aips-post-success-modal').show();
        },

        /**
         * Open the quick-preview modal for a generated post from the success table.
         *
         * @param {Event} e - Click event from `.aips-quick-preview-post`.
         */
        openGeneratedPostPreview: function(e) {
            e.preventDefault();

            var postId = parseInt($(this).data('postId'), 10);
            var preview = !isNaN(postId) ? AIPS.generatedPostPreviewMap[postId] : null;

            if (!preview) {
                AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                return;
            }

            $('#aips-post-preview-title').text(preview.title || '(no title)');
            $('#aips-post-preview-excerpt').text(preview.excerpt || 'No excerpt available.');
            $('#aips-post-preview-content').html(preview.post_content || '<p>No content available.</p>');
            $('#aips-post-quick-preview-modal').show();
        },

        /**
         * Search for voices matching the current input value and repopulate the
         * `#voice_id` select element.
         *
         * Sends the `aips_search_voices` AJAX action. The currently selected
         * value is preserved across the repopulation.
         *
         * Bound to the `keyup` event on `#voice_search`.
         */
        searchVoices: function() {
            var search = $(this).val();
            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_search_voices',
                    nonce: aipsAjax.nonce,
                    search: search
                },
                success: function(response) {
                    if (response.success) {
                        var $select = $('#voice_id');
                        // A template opened for editing records its voice here, so the
                        // selection survives even when this list loads after the form.
                        var pendingVal = $select.data('aipsSelectedVoice');
                        var currentVal = (pendingVal !== undefined && pendingVal !== null) ? String(pendingVal) : $select.val();
                        var $current = $select.find('option[value="' + currentVal + '"]');
                        var currentText = $current.length ? $current.text() : '';
                        var found = false;

                        $select.empty().append($('<option>').val('0').text(aipsAdminL10n.noVoiceDefault));
                        $.each(response.data.voices, function(i, voice) {
                            if (String(voice.id) === String(currentVal)) {
                                found = true;
                            }
                            $select.append($('<option>').val(voice.id).text(voice.name));
                        });

                        // Keep the selected voice even when a search filters it out,
                        // otherwise saving the form would silently clear it.
                        if (!found && currentVal && currentVal !== '0' && currentText) {
                            $select.append($('<option>').val(currentVal).text(currentText));
                            found = true;
                        }

                        if (found) {
                            $select.val(currentVal);
                            $select.removeData('aipsSelectedVoice');
                        } else {
                            $select.val('0');
                        }
                    }
                }
            });
        },

        /**
         * Reset and open the voice modal in "Add New" mode.
         *
         * Clears the voice form, empties the hidden ID field, sets the modal
         * title to "Add New Voice", and displays the modal.
         *
         * @param {Event} e - Click event from an `.aips-add-voice-btn` element.
         */
        openVoiceModal: function(e) {
            if (e) {
                e.preventDefault();
            }
            AIPS.bindVoiceEvents();
            $('#aips-voice-form')[0].reset();
            $('#voice_id').val('');
            $('#aips-voice-modal').find('.aips-modal-title').text(aipsVoicesL10n.addNewVoice);
            $('#aips-voice-modal').show();
        },

        /**
         * Fetch a voice's data via AJAX and open the voice modal in "Edit" mode.
         *
         * Reads the voice ID from the clicked element's `data-id` attribute,
         * then populates every voice form field before showing the modal.
         *
         * @param {Event} e - Click event from an `.aips-edit-voice` element.
         */
        editVoice: function(e) {
            e.preventDefault();
            var id = $(this).data('id');
            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_get_voice',
                    nonce: aipsAjax.nonce,
                    voice_id: id
                },
                success: function(response) {
                    if (response.success) {
                        var v = response.data.voice;
                        $('#voice_id').val(v.id);
                        $('#voice_name').val(v.name);
                        $('#voice_title_prompt').val(v.title_prompt);
                        $('#voice_content_instructions').val(v.content_instructions);
                        $('#voice_excerpt_instructions').val(v.excerpt_instructions || '');
                        $('#voice_is_active').prop('checked', v.is_active == 1);
                        $('#aips-voice-modal').find('.aips-modal-title').text(aipsVoicesL10n.editVoice);
                        $('#aips-voice-modal').show();
                    }
                }
            });
        },

        /**
         * Confirm and permanently delete a voice via AJAX.
         *
         * Shows a confirmation dialog. On confirmation, sends the
         * `aips_delete_voice` AJAX action and fades out the table row on success.
         *
         * @param {Event} e - Click event from an `.aips-delete-voice` element.
         */
        deleteVoice: function(e) {
            e.preventDefault();
            var $el = $(this);
            var id = $el.data('id');
            var $row = $el.closest('tr');
            AIPS.Utilities.confirm(aipsVoicesL10n.deleteVoiceConfirm, 'Confirm', [
                { label: aipsAdminL10n.confirmCancelButton || 'Cancel', className: 'aips-btn aips-btn-secondary' },
                { label: aipsAdminL10n.confirmDeleteButton, className: 'aips-btn aips-btn-danger-solid', action: function() {
                    $.ajax({
                        url: aipsAjax.ajaxUrl,
                        type: 'POST',
                        data: {
                            action: 'aips_delete_voice',
                            nonce: aipsAjax.nonce,
                            voice_id: id
                        },
                        success: function(response) {
                            if (response.success) {
                                $row.fadeOut(function() { $(this).remove(); });
                            } else {
                                AIPS.Utilities.showToast(response.data.message, 'error');
                            }
                        }
                    });
                }}
            ]);
        },

        /**
         * Validate and save the voice form via AJAX.
         *
         * Runs HTML5 form validation before submitting. Sends the
         * `aips_save_voice` AJAX action and reloads the page on success.
         *
         * @param {Event} e - Click event from an `.aips-save-voice` element.
         */
        saveVoice: function(e) {
            e.preventDefault();
            var $btn = $(this);
            var $form = $('#aips-voice-form');
            if (!$form[0].checkValidity()) {
                $form[0].reportValidity();
                return;
            }
            var req = $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_save_voice',
                    nonce: aipsAjax.nonce,
                    voice_id: $('#voice_id').val(),
                    name: $('#voice_name').val(),
                    title_prompt: $('#voice_title_prompt').val(),
                    content_instructions: $('#voice_content_instructions').val(),
                    excerpt_instructions: $('#voice_excerpt_instructions').val(),
                    is_active: $('#voice_is_active').is(':checked') ? 1 : 0
                },
                success: function(response) {
                    if (response.success) {
                        AIPS.Utilities.showToast(response.data.message, 'success');
                        $('#aips-voice-modal').hide();

                        // Dynamically update the voices table
                        AIPS.refreshContentPanel('.aips-voices-list', '.aips-voices-container');
                    } else {
                        AIPS.Utilities.showToast(response.data.message, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                }
            });

            AIPS.Utilities.withLock($btn, req, {
                loadingText: aipsAdminL10n.saving,
                timeout: 30000
            });
        },

        /**
         * Reset the legacy modal's "Repeat on" day picker: hide it, clear the
         * hidden day value, and un-highlight all day buttons.
         */
        resetScheduleDayPicker: function() {
            $('#schedule_repeat_day').val('');
            $('.aips-schedule-day-btn').removeClass('aips-btn-primary').addClass('aips-btn-secondary');
            $('#aips-schedule-repeat-on-row').hide();
        },

        /**
         * Apply a `frequency` value (as stored on a schedule row) to the legacy
         * modal's Frequency select and "Repeat on" day picker.
         *
         * The Frequency dropdown no longer lists the 7 day-specific values
         * (`every_monday` ... `every_sunday`) directly, so a day-specific
         * frequency is presented as "Weekly" with the matching day pre-selected.
         *
         * @param {string} frequency
         */
        /**
         * Reset the Schedule "Repeat on" day picker to Monday.
         */
        resetScheduleDayPicker: function() {
            $('.aips-schedule-day-btn').removeClass('active');
            $('#schedule_repeat_day').val('monday');
            $('.aips-schedule-day-btn[data-day="monday"]').addClass('active');
        },

        /**
         * Apply a `frequency` value to the Schedule Builder form.
         *
         * @param {string} frequency
         * @param {string|number|null} nextRun
         * @param {string} [nextRunLocal]
         */
        applyScheduleFrequencyToForm: function(frequency, nextRun, nextRunLocal) {
            AIPS.initScheduleBuilder(frequency, nextRun, nextRunLocal);
        },

        /**
         * Saved cadence of the schedule being edited, or null once the user
         * changes the cadence. While set, saving sends it back unchanged.
         */
        scheduleBuilderStored: null,

        /**
         * Day of month for the monthly cadence: 1-31, or 'last'.
         */
        scheduleBuilderMonthDay: 1,

        /**
         * Initialize the Schedule & Cadence Builder with data.
         *
         * @param {string} frequency
         * @param {string|number|null} nextRun
         * @param {string} [nextRunLocal] Next run in the site timezone (YYYY-MM-DDTHH:MM). Preferred over
         *                                nextRun, whose conversion uses today's UTC offset.
         */
        initScheduleBuilder: function(frequency, nextRun, nextRunLocal) {
            frequency = frequency || 'weekly';
            var cadence = 'weekly';
            var repeatDay = 'monday';
            var timeValue = '09:00';
            var targetDate = '';

            // Detect Day-specific weekly: every_monday ... every_sunday
            var dayMatch = /^every_(monday|tuesday|wednesday|thursday|friday|saturday|sunday)$/.exec(frequency);
            if (dayMatch) {
                cadence = 'weekly';
                repeatDay = dayMatch[1];
            } else if (frequency === 'weekly') {
                cadence = 'weekly';
                repeatDay = 'monday';
            } else if (frequency === 'daily') {
                cadence = 'daily';
            } else if (frequency === 'hourly' || frequency === 'every_2_hours' || frequency === 'every_4_hours' || frequency === 'every_6_hours' || frequency === 'every_12_hours') {
                cadence = 'hourly';
            } else if (/^monthly(_29|_30|_last)?$/.test(frequency)) {
                cadence = 'monthly';
            } else if (frequency === 'once') {
                cadence = 'once';
            } else {
                cadence = 'advanced';
            }

            var dayNames = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
            var pad = function(n) { return n < 10 ? '0' + n : n; };
            var localMatch = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}:\d{2})$/.exec(nextRunLocal || '');

            // Parse time from nextRun if available
            if (localMatch) {
                timeValue = localMatch[4];
                targetDate = localMatch[1] + '-' + localMatch[2] + '-' + localMatch[3];
                if (!dayMatch && cadence === 'weekly') {
                    repeatDay = dayNames[new Date(Date.UTC(+localMatch[1], +localMatch[2] - 1, +localMatch[3])).getUTCDay()];
                }
            } else if (nextRun) {
                var offsetSeconds = (typeof aipsScheduleL10n !== 'undefined' && aipsScheduleL10n.gmtOffsetSeconds) ? aipsScheduleL10n.gmtOffsetSeconds : 0;
                var dt = AIPS.DateTime ? AIPS.DateTime.parse(nextRun) : new Date(nextRun);
                if (dt) {
                    var localTs = dt.getTime() + (offsetSeconds * 1000);
                    var siteDate = new Date(localTs);
                    timeValue = pad(siteDate.getUTCHours()) + ':' + pad(siteDate.getUTCMinutes());
                    targetDate = siteDate.getUTCFullYear() + '-' + pad(siteDate.getUTCMonth() + 1) + '-' + pad(siteDate.getUTCDate());

                    if (!dayMatch && cadence === 'weekly') {
                        repeatDay = dayNames[siteDate.getUTCDay()];
                    }
                }
            } else {
                var now = new Date();
                if (!dayMatch) {
                    repeatDay = dayNames[now.getDay()];
                }
                targetDate = now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate());
            }

            // Set the day of month
            if (frequency === 'monthly_last') {
                AIPS.scheduleBuilderMonthDay = 'last';
            } else if (frequency === 'monthly_29' || frequency === 'monthly_30') {
                AIPS.scheduleBuilderMonthDay = parseInt(frequency.slice(-2), 10);
            } else {
                AIPS.scheduleBuilderMonthDay = (cadence === 'monthly' && nextRun && targetDate) ? parseInt(targetDate.slice(-2), 10) : 1;
            }
            $('.aips-monthly-day-btn').removeClass('active');
            $('.aips-monthly-day-btn[data-month-day="' + AIPS.scheduleBuilderMonthDay + '"]').addClass('active');

            if (cadence === 'advanced') {
                $('#schedule_builder_advanced_frequency').val(frequency);
            }

            AIPS.scheduleBuilderStored = nextRun && targetDate
                ? { frequency: frequency, startTime: targetDate + 'T' + timeValue }
                : null;

            // Keep the date a saved advanced schedule runs on when only its time changes.
            AIPS.scheduleBuilderSavedDate = (cadence === 'advanced' && nextRun) ? targetDate : '';
            AIPS.scheduleBuilderStartDatePicked = false;

            // Set active cadence tab
            $('.aips-cadence-tab').removeClass('active').attr('aria-selected', 'false');
            $('.aips-cadence-tab[data-cadence="' + cadence + '"]').addClass('active').attr('aria-selected', 'true');

            // Show matching pane
            $('.aips-cadence-pane').hide();
            $('#aips-pane-' + cadence).show();

            // Set repeat day
            $('#schedule_repeat_day').val(repeatDay);
            $('.aips-schedule-day-btn').removeClass('active');
            $('.aips-schedule-day-btn[data-day="' + repeatDay + '"]').addClass('active');

            // Set hourly step button
            if (cadence === 'hourly') {
                $('.aips-hourly-step-btn').removeClass('active');
                $('.aips-hourly-step-btn[data-freq="' + frequency + '"]').addClass('active');
            }

            // Set time input & preset chips
            $('#schedule_builder_time').val(timeValue);
            $('.aips-time-chip').removeClass('active');
            $('.aips-time-chip[data-time="' + timeValue + '"]').addClass('active');

            // Set date input for one-time; a new schedule gets the next date its time is still ahead
            $('#schedule_builder_date').val(nextRun ? targetDate : '');

            $('#aips-builder-time-row').toggle(cadence !== 'hourly');

            AIPS.updateScheduleBuilderSummary();
        },

        onScheduleCadenceTabClick: function(e) {
            e.preventDefault();
            var $tab = $(this);
            var cadence = $tab.data('cadence');

            $('.aips-cadence-tab').removeClass('active').attr('aria-selected', 'false');
            $tab.addClass('active').attr('aria-selected', 'true');

            $('.aips-cadence-pane').hide();
            $('#aips-pane-' + cadence).show();

            $('#aips-builder-time-row').toggle(cadence !== 'hourly');

            AIPS.onScheduleCadenceChanged();
        },

        /**
         * Stop preserving the saved cadence once the user picks a new one.
         */
        onScheduleCadenceChanged: function() {
            AIPS.scheduleBuilderStored = null;
            AIPS.updateScheduleBuilderSummary();
        },

        onScheduleDayPick: function(e) {
            e.preventDefault();
            var $btn = $(this);
            $('.aips-schedule-day-btn').removeClass('active');
            $btn.addClass('active');
            $('#schedule_repeat_day').val($btn.data('day'));
            AIPS.onScheduleCadenceChanged();
        },

        onScheduleHourlyStepPick: function(e) {
            e.preventDefault();
            var $btn = $(this);
            $('.aips-hourly-step-btn').removeClass('active');
            $btn.addClass('active');
            AIPS.onScheduleCadenceChanged();
        },

        onScheduleMonthlyDayPick: function(e) {
            e.preventDefault();
            var $btn = $(this);
            $('.aips-monthly-day-btn').removeClass('active');
            $btn.addClass('active');
            // .data() turns "15" into a number but leaves "last" a string.
            AIPS.scheduleBuilderMonthDay = $btn.data('month-day');
            AIPS.onScheduleCadenceChanged();
        },

        onScheduleTimeChipPick: function(e) {
            e.preventDefault();
            var $chip = $(this);
            var timeVal = $chip.data('time');
            $('.aips-time-chip').removeClass('active');
            $chip.addClass('active');
            $('#schedule_builder_time').val(timeVal);
            AIPS.onScheduleCadenceChanged();
        },

        onScheduleBuilderInputChange: function(e) {
            var timeVal = $('#schedule_builder_time').val();
            $('.aips-time-chip').removeClass('active');
            $('.aips-time-chip[data-time="' + timeVal + '"]').addClass('active');
            if (e && e.target && e.target.id === 'schedule_builder_start_date') {
                AIPS.scheduleBuilderStartDatePicked = true;
            }
            AIPS.onScheduleCadenceChanged();
        },

        /**
         * Get the current date and time of the site, whatever timezone the browser is in.
         *
         * @return {Date} Date whose local getters return site time.
         */
        getSiteNow: function() {
            var offsetSeconds = (typeof aipsScheduleL10n !== 'undefined' && aipsScheduleL10n.gmtOffsetSeconds) ? aipsScheduleL10n.gmtOffsetSeconds : 0;
            var now = new Date();
            return new Date(now.getTime() + (now.getTimezoneOffset() * 60000) + (offsetSeconds * 1000));
        },

        /**
         * Format a date the way date and datetime-local inputs do.
         *
         * @param  {Date}   date
         * @return {string} YYYY-MM-DDTHH:MM
         */
        formatLocalDateTime: function(date) {
            var pad = function(n) { return n < 10 ? '0' + n : n; };
            return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate()) + 'T' + pad(date.getHours()) + ':' + pad(date.getMinutes());
        },

        /**
         * Get the first date, on or after another one, whose run time is still ahead.
         *
         * @param  {string} date  First date to try (YYYY-MM-DD).
         * @param  {string} time  Run time (HH:MM).
         * @param  {number} [stepDays] Days between the dates to try.
         * @return {string} YYYY-MM-DD
         */
        getNextFreeDate: function(date, time, stepDays) {
            var now = AIPS.formatLocalDateTime(AIPS.getSiteNow());
            while (date + 'T' + time <= now) {
                var parts = date.split('-');
                date = AIPS.formatLocalDateTime(new Date(+parts[0], parts[1] - 1, +parts[2] + (stepDays || 1))).slice(0, 10);
            }
            return date;
        },

        /**
         * Check that the date picked for a schedule has not passed.
         *
         * A saved date the user did not change is always accepted.
         *
         * @return {{step: number, selector: string, message: string}|null} Error, or null when the date is fine.
         */
        getScheduleStartError: function() {
            var cadence = $('.aips-cadence-tab.active').data('cadence');
            if (AIPS.scheduleBuilderStored || (cadence !== 'once' && cadence !== 'advanced')) {
                return null;
            }
            if ($('#schedule_start_time').val() >= AIPS.formatLocalDateTime(AIPS.getSiteNow())) {
                return null;
            }
            return {
                step: 2,
                selector: cadence === 'once' ? '#schedule_builder_date' : '#schedule_builder_start_date',
                message: aipsScheduleL10n.startDateInPast
            };
        },

        /**
         * Update the Live Summary Card and sync backend form fields.
         */
        updateScheduleBuilderSummary: function() {
            var cadence = $('.aips-cadence-tab.active').data('cadence') || 'weekly';
            var timeStr = $('#schedule_builder_time').val() || '09:00';

            // Format human time: 09:00 -> 9:00 AM
            var timeParts = timeStr.split(':');
            var hours = parseInt(timeParts[0], 10) || 0;
            var minutes = parseInt(timeParts[1], 10) || 0;
            var ampm = hours >= 12 ? 'PM' : 'AM';
            var dispHours = hours % 12 || 12;
            var dispMinutes = minutes < 10 ? '0' + minutes : minutes;
            var formattedTime = dispHours + ':' + dispMinutes + ' ' + ampm;

            var pad = function(n) { return n < 10 ? '0' + n : n; };
            var monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
            var dayNamesFull = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

            var siteNow = AIPS.getSiteNow();
            var siteToday = AIPS.formatLocalDateTime(siteNow).slice(0, 10);
            var startTimeOfDay = pad(hours) + ':' + pad(minutes);
            $('#schedule_builder_date, #schedule_builder_start_date').attr('min', siteToday);

            var heading = '';
            var subtext = '';
            var finalFrequency = 'weekly';
            var startTimeFormatted = '';

            if (cadence === 'weekly') {
                var dayKey = $('#schedule_repeat_day').val() || 'monday';
                var dayKeys = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
                var targetDayIdx = dayKeys.indexOf(dayKey);
                if (targetDayIdx === -1) { targetDayIdx = 1; }

                var curDayIdx = siteNow.getDay();
                var daysAhead = (targetDayIdx - curDayIdx + 7) % 7;

                // If same day, check if time has already passed today
                var curMinutes = siteNow.getHours() * 60 + siteNow.getMinutes();
                var targetMinutes = hours * 60 + minutes;
                if (daysAhead === 0 && curMinutes >= targetMinutes) {
                    daysAhead = 7;
                }

                var nextExecDate = new Date(siteNow.getTime() + (daysAhead * 86400000));
                var dateStr = monthNames[nextExecDate.getMonth()] + ' ' + nextExecDate.getDate() + ', ' + nextExecDate.getFullYear();
                var dayName = dayNamesFull[targetDayIdx];

                heading = 'Every ' + dayName + ' at ' + formattedTime;
                var countdown = daysAhead === 0 ? 'today' : (daysAhead === 1 ? 'tomorrow' : 'in ' + daysAhead + ' days');
                subtext = 'First run: ' + dayName + ', ' + dateStr + ' at ' + formattedTime + ' (' + countdown + ')';

                finalFrequency = 'every_' + dayKey;
                startTimeFormatted = nextExecDate.getFullYear() + '-' + pad(nextExecDate.getMonth() + 1) + '-' + pad(nextExecDate.getDate()) + 'T' + pad(hours) + ':' + pad(minutes);

            } else if (cadence === 'daily') {
                var curMinutes = siteNow.getHours() * 60 + siteNow.getMinutes();
                var targetMinutes = hours * 60 + minutes;
                var isTomorrow = curMinutes >= targetMinutes;
                var nextExecDate = new Date(siteNow.getTime() + (isTomorrow ? 86400000 : 0));
                var dateStr = monthNames[nextExecDate.getMonth()] + ' ' + nextExecDate.getDate() + ', ' + nextExecDate.getFullYear();

                heading = 'Every Day at ' + formattedTime;
                var countdown = isTomorrow ? 'tomorrow' : 'today';
                subtext = 'First run: ' + dateStr + ' at ' + formattedTime + ' (' + countdown + ')';

                finalFrequency = 'daily';
                startTimeFormatted = nextExecDate.getFullYear() + '-' + pad(nextExecDate.getMonth() + 1) + '-' + pad(nextExecDate.getDate()) + 'T' + pad(hours) + ':' + pad(minutes);

            } else if (cadence === 'hourly') {
                var hourlyFreq = $('.aips-hourly-step-btn.active').data('freq') || 'hourly';
                finalFrequency = hourlyFreq;
                var stepLabels = {
                    'hourly': 'Every 1 Hour',
                    'every_2_hours': 'Every 2 Hours',
                    'every_4_hours': 'Every 4 Hours',
                    'every_6_hours': 'Every 6 Hours',
                    'every_12_hours': 'Every 12 Hours'
                };
                heading = stepLabels[hourlyFreq] || 'Every Hour';
                subtext = 'Starts immediately on next recurring cron interval.';
                startTimeFormatted = '';

            } else if (cadence === 'monthly') {
                var isLastDay = AIPS.scheduleBuilderMonthDay === 'last' || Number(AIPS.scheduleBuilderMonthDay) === 31;
                var chosenDay = isLastDay ? 31 : (parseInt(AIPS.scheduleBuilderMonthDay, 10) || 1);
                var dayInMonth = function(monthIndex) {
                    return Math.min(chosenDay, new Date(siteNow.getFullYear(), monthIndex + 1, 0).getDate());
                };
                var targetDayNum = dayInMonth(siteNow.getMonth());
                var typeLabel = 'last day of the month';

                if (!isLastDay) {
                    var suffix = { 1: 'st', 2: 'nd', 3: 'rd', 21: 'st', 22: 'nd', 23: 'rd' }[chosenDay] || 'th';
                    typeLabel = chosenDay + suffix + ' of the month';
                }

                heading = 'Monthly on the ' + typeLabel + ' at ' + formattedTime;
                var nextMonth = siteNow.getMonth();
                if (siteNow.getDate() > targetDayNum || (siteNow.getDate() === targetDayNum && (siteNow.getHours() * 60 + siteNow.getMinutes()) >= (hours * 60 + minutes))) {
                    nextMonth++;
                }
                var nextExecDate = new Date(siteNow.getFullYear(), nextMonth, dayInMonth(nextMonth));
                var dateStr = monthNames[nextExecDate.getMonth()] + ' ' + nextExecDate.getDate() + ', ' + nextExecDate.getFullYear();
                subtext = 'First run: ' + dateStr + ' at ' + formattedTime;

                finalFrequency = isLastDay ? 'monthly_last' : (chosenDay > 28 ? 'monthly_' + chosenDay : 'monthly');
                startTimeFormatted = nextExecDate.getFullYear() + '-' + pad(nextExecDate.getMonth() + 1) + '-' + pad(nextExecDate.getDate()) + 'T' + pad(hours) + ':' + pad(minutes);

            } else if (cadence === 'once') {
                var inputDate = $('#schedule_builder_date').val();
                if (!inputDate) {
                    inputDate = AIPS.getNextFreeDate(siteToday, startTimeOfDay);
                    $('#schedule_builder_date').val(inputDate);
                }
                heading = 'One-Time Execution';
                subtext = 'Runs once on ' + inputDate + ' at ' + formattedTime + ' and completes.';
                finalFrequency = 'once';
                startTimeFormatted = inputDate + 'T' + pad(hours) + ':' + pad(minutes);

            } else if (cadence === 'advanced') {
                var $advanced = $('#schedule_builder_advanced_frequency');
                finalFrequency = $advanced.val() || 'bi_weekly';
                var $startDate = $('#schedule_builder_start_date');
                var startDate = AIPS.scheduleBuilderStartDatePicked ? $startDate.val() : '';
                if (!startDate) {
                    // Step a saved two-week schedule by two weeks, so it stays on its own weeks.
                    startDate = AIPS.scheduleBuilderStored
                        ? AIPS.scheduleBuilderSavedDate
                        : AIPS.getNextFreeDate(
                            AIPS.scheduleBuilderSavedDate || siteToday,
                            startTimeOfDay,
                            AIPS.scheduleBuilderSavedDate && finalFrequency === 'bi_weekly' ? 14 : 1
                        );
                    // Leave the input alone while the user is typing a date in it.
                    if (!AIPS.scheduleBuilderStartDatePicked) {
                        $startDate.val(startDate);
                    }
                }
                var startParts = startDate.split('-');
                heading = $advanced.find('option:selected').text() || finalFrequency;
                subtext = 'First run: ' + monthNames[startParts[1] - 1] + ' ' + (+startParts[2]) + ', ' + startParts[0] + ' at ' + formattedTime;
                startTimeFormatted = startDate + 'T' + startTimeOfDay;
            }

            // Editing other fields must not move the schedule or change its cadence.
            if (AIPS.scheduleBuilderStored) {
                finalFrequency = AIPS.scheduleBuilderStored.frequency;
                startTimeFormatted = AIPS.scheduleBuilderStored.startTime;
                subtext = 'Next run: ' + startTimeFormatted.replace('T', ' ');
            }

            $('#aips-summary-card-title').text(heading);
            $('#aips-summary-card-subtitle').text(subtext);

            $('#schedule_frequency').val(finalFrequency);
            $('#schedule_start_time').val(startTimeFormatted);
        },

        /**
         * Counts each time the schedule form is loaded, like templateFormSession.
         *
         * @type {number}
         */
        scheduleFormSession: 0,

        /**
         * Open the schedule modal in "Add New" mode.
         *
         * @param {Event} e - Click event from an `.aips-add-schedule-btn` element.
         */
        openScheduleModal: function(e) {
            if (e) {
                e.preventDefault();
            }
            AIPS.bindScheduleEvents();
            var $wizardModal = $('#aips-schedule-wizard-modal');
            if (!$wizardModal.length) {
                AIPS.scheduleFormSession++;
                $('#aips-schedule-form .aips-unavailable-option').remove();
                $('#aips-schedule-form')[0].reset();
                subjectPolicy('#schedule_subject_policy', {});
                $('#schedule_id').val('');
                $('#schedule_run_now_after_save').prop('checked', false);
                AIPS.setAdSlotProfileSelect('#schedule_ad_slot_profile_id', 0);
                AIPS.initScheduleBuilder('weekly', null);
                updateScheduleCampaignRotationGuard();
                updateScheduleCampaignNotice();
                updateScheduleTemplateSnapshot();
                updateScheduleSubjectSummary();
                var $schedModal = $('#aips-schedule-modal');
                $schedModal.data('wizard-mode', 'add');
                $schedModal.find('.aips-modal-title').text(aipsScheduleL10n.addNewSchedule || 'Add New Schedule');
                AIPS.wizardGoToStep(1, $schedModal);
                $schedModal.show();
                return;
            }
            $('#aips-schedule-wizard-form')[0].reset();
            $('#sw_schedule_id').val('');
            $wizardModal.find('#aips-schedule-wizard-modal-title').text(aipsScheduleL10n.addNewSchedule || 'Add New Schedule');
            AIPS.wizardGoToStep(1, $wizardModal);
            $wizardModal.show();
        },

        /**
         * Opens the schedule modal pre-filled with the existing schedule's data.
         *
         * @param {Event} e - Click event from the edit button.
         */
        editSchedule: function(e) {
            e.preventDefault();

            var $row = $(this).closest('tr');
            var scheduleId = $row.data('schedule-id');
            var templateId = $row.data('template-id');
            var scheduleTitle = $row.data('title');
            var frequency = $row.data('frequency');
            var topic = $row.data('topic');
            var articleStructureId = $row.data('article-structure-id');
            var rotationPattern = $row.data('rotation-pattern');
            var campaignId = $row.data('campaign-id');
            var adSlotProfileId = $row.data('ad-slot-profile-id');
            var nextRun = $row.data('next-run');
            var nextRunLocal = $row.attr('data-next-run-local');
            var isActive = $row.data('is-active');

            var $wizardModal = $('#aips-schedule-wizard-modal');
            if (!$wizardModal.length) {
                AIPS.scheduleFormSession++;
                $('#aips-schedule-form .aips-unavailable-option').remove();
                $('#aips-schedule-form')[0].reset();
                $('#schedule_id').val(scheduleId);
                $('#schedule_title').val(scheduleTitle || '');
                AIPS.setSavedSelectValue('#schedule_template', templateId);
                subjectPolicy('#schedule_subject_policy', $row.data('subject-policy') || {});
                AIPS.initScheduleBuilder(frequency, nextRun, nextRunLocal);
                $('#schedule_topic').val(topic || '');
                AIPS.setSavedSelectValue('#article_structure_id', articleStructureId);
                $('#schedule_campaign').val(campaignId ? String(campaignId) : '');
                updateScheduleCampaignRotationGuard();
                updateScheduleCampaignNotice();
                $('#rotation_pattern').val(rotationPattern || '');
                // A run uses the saved structure when both are set, unless it was switched off.
                keepOneStructureChoice($('#article_structure_id .aips-unavailable-option').length ? '#rotation_pattern' : '#article_structure_id');
                AIPS.setAdSlotProfileSelect('#schedule_ad_slot_profile_id', adSlotProfileId);
                $('#schedule_is_active').prop('checked', isActive == 1);
                $('#schedule_run_now_after_save').prop('checked', false);
                subjectPolicy('#schedule_subject_policy');
                updateScheduleTemplateSnapshot();
                updateScheduleSubjectSummary();
                var $schedModal = $('#aips-schedule-modal');
                $schedModal.data('wizard-mode', 'edit');
                $schedModal.find('.aips-modal-title').text(aipsScheduleL10n.editSchedule || 'Edit Schedule');
                AIPS.wizardGoToStep(1, $schedModal);
                $schedModal.show();
                return;
            }

            $('#aips-schedule-wizard-form')[0].reset();
            $('#sw_schedule_id').val(scheduleId);
            $('#sw_schedule_title').val(scheduleTitle || '');
            $('#sw_schedule_template').val(templateId);
            $('#sw_schedule_frequency').val(frequency);
            $('#sw_schedule_topic').val(topic || '');
            $('#sw_article_structure_id').val(articleStructureId || '');
            $('#sw_rotation_pattern').val(rotationPattern || '');
            $('#sw_schedule_is_active').prop('checked', isActive == 1);

            if (nextRun) {
                var dt = AIPS.DateTime.parse(nextRun);
                if (dt) {
                    var pad = function(n) { return n < 10 ? '0' + n : n; };
                    var localValue = dt.getFullYear() + '-' + pad(dt.getMonth() + 1) + '-' + pad(dt.getDate()) +
                        'T' + pad(dt.getHours()) + ':' + pad(dt.getMinutes());
                    $('#sw_schedule_start_time').val(localValue);
                }
            }

            $wizardModal.find('#aips-schedule-wizard-modal-title').text(aipsScheduleL10n.editSchedule || 'Edit Schedule');
            AIPS.wizardGoToStep(1, $wizardModal);
            $wizardModal.show();
        },

        /**
         * Copy an existing schedule's settings into the modal in "Add New" mode.
         *
         * @param {Event} e - Click event from an `.aips-clone-schedule` element.
         */
        cloneSchedule: function(e) {
            e.preventDefault();

            var $row = $(this).closest('tr');
            var templateId = $row.data('template-id');
            var scheduleTitle = $row.data('title');
            var frequency = $row.data('frequency');
            var topic = $row.data('topic');
            var articleStructureId = $row.data('article-structure-id');
            var rotationPattern = $row.data('rotation-pattern');
            var campaignId = $row.data('campaign-id');
            var adSlotProfileId = $row.data('ad-slot-profile-id');

            var $wizardModal = $('#aips-schedule-wizard-modal');
            if (!$wizardModal.length) {
                AIPS.scheduleFormSession++;
                $('#aips-schedule-form .aips-unavailable-option').remove();
                $('#aips-schedule-form')[0].reset();
                $('#schedule_id').val('');
                $('#schedule_title').val(scheduleTitle || '');
                AIPS.setSavedSelectValue('#schedule_template', templateId);
                subjectPolicy('#schedule_subject_policy', $row.data('subject-policy') || {});
                AIPS.initScheduleBuilder(frequency, null);
                $('#schedule_topic').val(topic);
                AIPS.setSavedSelectValue('#article_structure_id', articleStructureId);
                $('#schedule_campaign').val(campaignId ? String(campaignId) : '');
                updateScheduleCampaignRotationGuard();
                updateScheduleCampaignNotice();
                $('#rotation_pattern').val(rotationPattern || '');
                keepOneStructureChoice($('#article_structure_id .aips-unavailable-option').length ? '#rotation_pattern' : '#article_structure_id');
                AIPS.setAdSlotProfileSelect('#schedule_ad_slot_profile_id', adSlotProfileId);
                $('#schedule_run_now_after_save').prop('checked', false);
                subjectPolicy('#schedule_subject_policy');
                updateScheduleTemplateSnapshot();
                updateScheduleSubjectSummary();
                var $schedModal = $('#aips-schedule-modal');
                $schedModal.data('wizard-mode', 'add');
                $schedModal.find('.aips-modal-title').text(aipsScheduleL10n.cloneSchedule || 'Clone Schedule');
                AIPS.wizardGoToStep(1, $schedModal);
                $schedModal.show();
                return;
            }

            $('#aips-schedule-wizard-form')[0].reset();
            $('#sw_schedule_id').val('');
            $('#sw_schedule_title').val(scheduleTitle || '');
            $('#sw_schedule_template').val(templateId);
            $('#sw_schedule_frequency').val(frequency);
            $('#sw_schedule_topic').val(topic);
            $('#sw_article_structure_id').val(articleStructureId);
            $('#sw_rotation_pattern').val(rotationPattern);
            $('#sw_schedule_start_time').val('');

            $wizardModal.find('#aips-schedule-wizard-modal-title').text(aipsScheduleL10n.cloneSchedule || 'Clone Schedule');
            AIPS.wizardGoToStep(1, $wizardModal);
            $wizardModal.show();
        },

        /**
         * Validate and save the schedule form via AJAX.
         *
         * @param {Event} e - Click event from an `.aips-save-schedule` element.
         */
        saveSchedule: function(e) {
            e.preventDefault();

            var $btn = $(this);
            var $modal = $('#aips-schedule-modal');
            var invalid = AIPS.getFirstInvalidStep($modal);
            if (invalid) {
                AIPS.wizardGoToStep(invalid.step, $modal);
                AIPS.Utilities.showToast(invalid.message || 'Please complete required fields.', 'error');
                $(invalid.selector).focus();
                return;
            }

            var runNowAfterSave = $('#schedule_run_now_after_save').is(':checked');
            var existingId = $('#schedule_id').val();
            var frequency = $('#schedule_frequency').val() || 'weekly';
            var startTime = $('#schedule_start_time').val() || '';

            var formSession = AIPS.scheduleFormSession;
            var req = $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_save_schedule',
                    nonce: aipsAjax.nonce,
                    schedule_id: existingId,
                    schedule_title: $('#schedule_title').val(),
                    template_id: $('#schedule_template').val(),
                    frequency: frequency,
                    start_time: startTime,
                    topic: $('#schedule_topic').val(),
					schedule_subject_policy: subjectPolicy('#schedule_subject_policy'),
                    article_structure_id: $('#article_structure_id').val(),
                    rotation_pattern: $('#rotation_pattern').val(),
                    campaign_id: $('#schedule_campaign').val() || 0,
                    ad_slot_profile_id: $('#schedule_ad_slot_profile_id').val() || 0,
                    is_active: $('#schedule_is_active').is(':checked') ? 1 : 0
                },
                success: function(response) {
                    if (response.success) {
                        var savedId = (response.data && (response.data.schedule_id || response.data.id)) || existingId;
                        AIPS.Utilities.showToast(response.data.message || 'Schedule saved successfully', 'success');
                        // Keep the modal open if another schedule was opened while saving.
                        if (formSession === AIPS.scheduleFormSession) {
                            $modal.hide();
                        }

                        var refreshSchedules = function() {
                            AIPS.refreshContentPanel('.aips-schedules-table', '', function() {
                                AIPS.updateScheduleBulkActions();
                            });
                        };

                        if (runNowAfterSave && savedId) {
                            $.ajax({
                                url: aipsAjax.ajaxUrl,
                                type: 'POST',
                                data: {
                                    action: 'aips_run_now',
                                    nonce: aipsAjax.nonce,
                                    schedule_id: savedId
                                },
                                success: function(runResp) {
                                    if (runResp && runResp.success) {
                                        AIPS.Utilities.showToast((runResp.data && runResp.data.message) || aipsScheduleL10n.scheduleRunStarted || 'Schedule run started.', 'success');
                                    } else {
                                        var errMsg = (runResp && runResp.data && runResp.data.message) || aipsScheduleL10n.scheduleRunFailedAfterSave || 'Schedule saved, but Run Now failed to start.';
                                        AIPS.Utilities.showToast(errMsg, 'warning');
                                    }
                                },
                                error: function() {
                                    AIPS.Utilities.showToast(aipsScheduleL10n.scheduleRunFailedAfterSave || 'Schedule saved, but Run Now failed to start.', 'warning');
                                },
                                complete: function() {
                                    refreshSchedules();
                                }
                            });
                        } else {
                            // Dynamically update the schedules table
                            refreshSchedules();
                        }
                    } else {
                        AIPS.Utilities.showToast(response.data.message, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                }
            });

            AIPS.Utilities.withLock($btn, req, {
                loadingText: aipsAdminL10n.saving,
                timeout: 30000
            });
        },

        /**
         * Validate and save the schedule wizard form via AJAX.
         *
         * Reads values from the schedule wizard form fields (`sw_*` prefixed IDs),
         * runs cross-step validation, then sends the `aips_save_schedule` AJAX
         * action and refreshes the schedules table on success.
         *
         * @param {Event} e - Click event from an `.aips-save-schedule-wizard` element.
         */
        saveScheduleWizard: function(e) {
            e.preventDefault();

            var $btn = $(this);
            var $wizardModal = $('#aips-schedule-wizard-modal');

            // Cross-step validation
            var invalid = AIPS.getFirstInvalidStep($wizardModal);
            if (invalid) {
                AIPS.Utilities.showToast(invalid.message, 'warning');
                AIPS.wizardGoToStep(invalid.step, $wizardModal);
                $(invalid.selector).focus();
                return;
            }

            var req = $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_save_schedule',
                    nonce: aipsAjax.nonce,
                    schedule_id: $('#sw_schedule_id').val(),
                    schedule_title: $('#sw_schedule_title').val(),
                    template_id: $('#sw_schedule_template').val(),
                    frequency: $('#sw_schedule_frequency').val(),
                    start_time: $('#sw_schedule_start_time').val(),
                    topic: $('#sw_schedule_topic').val(),
                    article_structure_id: $('#sw_article_structure_id').val(),
                    rotation_pattern: $('#sw_rotation_pattern').val(),
                    is_active: $('#sw_schedule_is_active').is(':checked') ? 1 : 0
                },
                success: function(response) {
                    if (response.success) {
                        AIPS.Utilities.showToast(response.data.message || aipsScheduleL10n.scheduleSavedSuccess || 'Schedule saved successfully', 'success');
                        $wizardModal.hide();

                        // Dynamically update the schedules table
                        AIPS.refreshContentPanel('.aips-schedules-table', '', function() {
                            AIPS.updateScheduleBulkActions();
                        });
                    } else {
                        AIPS.Utilities.showToast(response.data.message, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                }
            });

            AIPS.Utilities.withLock($btn, req, {
                loadingText: aipsAdminL10n.saving,
                timeout: 30000
            });
        },

        /**
         * Confirm and permanently delete a schedule via AJAX.
         *
         * Shows a confirmation dialog. On confirmation, sends the
         * `aips_delete_schedule` AJAX action and fades out the table row on
         * success.
         *
         * @param {Event} e - Click event from an `.aips-delete-schedule` element.
         */
        deleteSchedule: function(e) {
            e.preventDefault();

            var $el = $(this);
            var id = $el.data('id');
            var $row = $el.closest('tr');

            AIPS.Utilities.confirm(aipsScheduleL10n.deleteScheduleConfirm, 'Notice', [
                { label: aipsAdminL10n.confirmCancelButton || 'Cancel', className: 'aips-btn aips-btn-secondary' },
                { label: aipsAdminL10n.confirmDeleteButton, className: 'aips-btn aips-btn-danger-solid', action: function() {
                    $.ajax({
                        url: aipsAjax.ajaxUrl,
                        type: 'POST',
                        data: {
                            action: 'aips_delete_schedule',
                            nonce: aipsAjax.nonce,
                            schedule_id: id
                        },
                        success: function(response) {
                            if (response.success) {
                                $row.fadeOut(function() {
                                    $(this).remove();
                                });
                            } else {
                                AIPS.Utilities.showToast(response.data.message, 'error');
                            }
                        },
                        error: function() {
                            AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                        }
                    });
                }}
            ]);
        },

        /**
         * Triggers immediate execution of a specific schedule via its schedule_id.
         *
         * @param {Event} e - Click event from the Run Now button.
         */
        runNowSchedule: function(e) {
            e.preventDefault();

            var $btn = $(this);
            var scheduleId = $btn.data('id');

            if (!scheduleId) {
                return;
            }

            var req = $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_run_now',
                    nonce: aipsAjax.nonce,
                    schedule_id: scheduleId
                },
                success: function(response) {
                    if (response.success) {
                        var msg = AIPS.Utilities.escapeHtml(response.data.message || 'Post generated successfully!');

                        if (response.data.edit_url) {
                            var safeEditUrl = AIPS.Utilities.sanitizeUrl(response.data.edit_url);
                            if (safeEditUrl) {
                                msg += ' <a href="' + AIPS.Utilities.escapeAttribute(safeEditUrl) + '" target="_blank">Edit Post</a>';
                            }
                        }

                        AIPS.Utilities.showToast(msg, 'success', { isHtml: true, duration: 8000 });
                    } else {
                        AIPS.Utilities.showToast(response.data.message || aipsAdminL10n.generationFailed, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                }
            });

            AIPS.Utilities.withLock($btn, req, {
                loadingText: '<span class="dashicons dashicons-update aips-spin"></span>',
                isHtml: true,
                timeout: 180000
            });
        },

        /**
         * Toggle a schedule's active/inactive status via AJAX.
         *
         * Reads the schedule ID and the new checked state from the toggle
         * checkbox, then updates the adjacent status badge and icon to reflect
         * the server-confirmed state. Reverts the checkbox on AJAX error.
         *
         * Bound to the `change` event on `.aips-toggle-schedule`.
         */
        toggleSchedule: function() {
            var $toggle = $(this);
            var id = $toggle.data('id');
            var isActive = $toggle.is(':checked') ? 1 : 0;
            var $wrapper = $toggle.closest('.aips-schedule-status-wrapper');
            var $badge = $wrapper.find('.aips-badge');
            var $icon = $badge.find('.dashicons');

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_toggle_schedule',
                    nonce: aipsAjax.nonce,
                    schedule_id: id,
                    is_active: isActive
                },
                success: function() {
                    $badge.removeClass('aips-badge-success aips-badge-neutral aips-badge-error');
                    $icon.removeClass('dashicons-yes-alt dashicons-minus dashicons-warning');

                    // Remove all text nodes (avoids picking wrong node when whitespace creates multiple)
                    $badge.contents().filter(function() { return this.nodeType === 3; }).remove();

                    if (isActive) {
                        $badge.addClass('aips-badge-success');
                        $icon.addClass('dashicons-yes-alt');
                        $icon.after(' Active');
                    } else {
                        $badge.addClass('aips-badge-neutral');
                        $icon.addClass('dashicons-minus');
                        $icon.after(' Inactive');
                    }

                    $toggle.closest('tr').data('is-active', isActive);
                },
                error: function() {
                    $toggle.prop('checked', !isActive);

                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                }
            });
        },

        /**
         * Open the Schedule History modal and load history entries for the given schedule.
         *
         * Fetches all activity/error log entries from the schedule's persistent
         * lifecycle history container via AJAX and renders a timeline list.
         *
         * @param {Event} e - Click event from an `.aips-view-schedule-history` element.
         */
        viewScheduleHistory: function(e) {
            e.preventDefault();

            var $btn = $(this);
            var scheduleId = $btn.data('id');
            var scheduleName = $btn.data('name') || scheduleId;

            if (!scheduleId) {
                return;
            }

            var $modal = $('#aips-schedule-history-modal');
            var $title = $modal.find('#aips-schedule-history-modal-title');
            var $loading = $modal.find('#aips-schedule-history-loading');
            var $empty = $modal.find('#aips-schedule-history-empty');
            var $list = $modal.find('#aips-schedule-history-list');

            // Reset state
            $title.text('Schedule History: ' + scheduleName);
            $loading.show();
            $empty.hide();
            $list.hide().empty();
            $modal.show();

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_get_schedule_history',
                    nonce: aipsAjax.nonce,
                    schedule_id: scheduleId
                },
                success: function(response) {
                    $loading.hide();

                    if (!response.success) {
                        AIPS.Utilities.showToast(response.data.message || aipsScheduleL10n.failedToLoadHistory, 'error');
                        $modal.hide();
                        return;
                    }

                    var entries = response.data.entries;

                    if (!entries || entries.length === 0) {
                        $empty.show();
                        return;
                    }

                    var iconMap = {
                        'schedule_created':  { icon: 'dashicons-plus-alt',        cls: 'aips-timeline-created'  },
                        'schedule_updated':  { icon: 'dashicons-edit',             cls: 'aips-timeline-updated'  },
                        'schedule_enabled':  { icon: 'dashicons-yes-alt',          cls: 'aips-timeline-enabled'  },
                        'schedule_disabled': { icon: 'dashicons-minus',            cls: 'aips-timeline-disabled' },
                        'schedule_executed': { icon: 'dashicons-controls-play',    cls: 'aips-timeline-executed' },
                        'manual_schedule_started':   { icon: 'dashicons-controls-play', cls: 'aips-timeline-executed' },
                        'manual_schedule_completed': { icon: 'dashicons-yes',           cls: 'aips-timeline-success'  },
                        'manual_schedule_failed':    { icon: 'dashicons-warning',        cls: 'aips-timeline-error'    },
                        'schedule_failed':   { icon: 'dashicons-warning',          cls: 'aips-timeline-error'    },
                        'schedule_skipped':  { icon: 'dashicons-minus',            cls: 'aips-timeline-disabled' },
                        'post_published':    { icon: 'dashicons-media-document',   cls: 'aips-timeline-success'  },
                        'post_draft':        { icon: 'dashicons-media-document',   cls: 'aips-timeline-draft'    },
                        'post_generated':    { icon: 'dashicons-media-document',   cls: 'aips-timeline-draft'    },
                    };
                    var defaultIcon = { icon: 'dashicons-info', cls: '' };

                    entries.forEach(function(entry) {
                        var info = iconMap[entry.event_type] || defaultIcon;
                        var isError = (entry.history_type_id === 2 || entry.event_status === 'failed');
                        if (isError && !info.cls) {
                            info = { icon: 'dashicons-warning', cls: 'aips-timeline-error' };
                        }

                        var $item = $('<li>', { 'class': 'aips-timeline-item ' + info.cls });
                        var $icon = $('<span>', { 'class': 'aips-timeline-icon', 'aria-hidden': 'true' })
                            .append($('<span>', { 'class': 'dashicons ' + info.icon }));
                        var $content = $('<div>', { 'class': 'aips-timeline-content' });
                        var $msg = $('<p>', { 'class': 'aips-timeline-message' }).text(entry.message || entry.log_type);
                        var $time = $('<time>', { 'class': 'aips-timeline-timestamp', 'datetime': entry.timestamp })
                            .text(entry.timestamp);

                        $content.append($msg).append($time);
                        $item.append($icon).append($content);
                        $list.append($item);
                    });

                    $list.show();
                },
                error: function() {
                    $loading.hide();
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                    $modal.hide();
                }
            });
        },
        /**
         * Sync all individual schedule checkboxes with the "select all" state.
         *
         * Reads the checked state of `#cb-select-all-schedules` and applies it
         * to every `.aips-schedule-checkbox`, then updates bulk-action controls.
         *
         * Bound to the `change` event on `#cb-select-all-schedules`.
         */
        toggleAllSchedules: function() {
            var isChecked = $(this).prop('checked');
            $('.aips-schedule-checkbox').prop('checked', isChecked);
            AIPS.updateScheduleBulkActions();
        },

        /**
         * Keep the "select all" checkbox in sync with individual row selections.
         *
         * Checks whether every `.aips-schedule-checkbox` is checked and updates
         * `#cb-select-all-schedules` accordingly, then refreshes bulk-action
         * controls.
         *
         * Bound to the `change` event on `.aips-schedule-checkbox`.
         */
        toggleScheduleSelection: function() {
            var total = $('.aips-schedule-checkbox').length;
            var checked = $('.aips-schedule-checkbox:checked').length;
            $('#cb-select-all-schedules').prop('checked', total > 0 && checked === total);
            AIPS.updateScheduleBulkActions();
        },

        /**
         * Check every schedule row checkbox and update bulk-action controls.
         *
         * Sets all `.aips-schedule-checkbox` and `#cb-select-all-schedules` to
         * checked, then calls `updateScheduleBulkActions`.
         */
        selectAllSchedules: function() {
            $('.aips-schedule-checkbox').prop('checked', true);
            $('#cb-select-all-schedules').prop('checked', true);
            AIPS.updateScheduleBulkActions();
        },

        /**
         * Uncheck every schedule row checkbox and update bulk-action controls.
         *
         * Sets all `.aips-schedule-checkbox` and `#cb-select-all-schedules` to
         * unchecked, then calls `updateScheduleBulkActions`.
         */
        unselectAllSchedules: function() {
            $('.aips-schedule-checkbox').prop('checked', false);
            $('#cb-select-all-schedules').prop('checked', false);
            AIPS.updateScheduleBulkActions();
        },

        /**
         * Update the schedule bulk-action toolbar to reflect the current
         * selection count.
         *
         * Enables or disables the Apply and Unselect-All buttons, and shows or
         * hides the "N selected" label based on the number of checked rows.
         */
        updateScheduleBulkActions: function() {
            var count = $('.aips-schedule-checkbox:checked').length;
            var $applyBtn = $('#aips-schedule-bulk-apply');
            var $unselectBtn = $('#aips-schedule-unselect-all');
            var $countLabel = $('#aips-schedule-selected-count');

            $applyBtn.prop('disabled', count === 0);
            $unselectBtn.prop('disabled', count === 0);

            if (count > 0) {
                $countLabel.text(count + ' selected').show();
            } else {
                $countLabel.hide();
            }
        },

        /**
         * Dispatch the selected bulk action against all checked schedule rows.
         *
         * Supported actions: `delete`, `pause`, `activate`, `run_now`.
         * For `delete` and `run_now`, a confirmation dialog is shown first.
         * For `run_now`, the estimated post count is fetched via AJAX before
         * the confirm to give the user an accurate preview.
         *
         * @param {Event} e - Click event from `#aips-schedule-bulk-apply`.
         */
        applyScheduleBulkAction: function(e) {
            e.preventDefault();

            var action = $('#aips-schedule-bulk-action').val();
            if (!action) {
                AIPS.Utilities.showToast('Please select a bulk action.', 'warning');
                return;
            }

            var ids = [];
            $('.aips-schedule-checkbox:checked').each(function() {
                ids.push($(this).val());
            });

            if (ids.length === 0) {
                AIPS.Utilities.showToast(aipsScheduleL10n.selectAtLeastOneSchedule, 'warning');
                return;
            }

            if (action === 'delete') {
                var deleteMsg = ids.length === 1
                    ? aipsScheduleL10n.deleteOneScheduleConfirm
                    : aipsScheduleL10n.deleteMultipleSchedulesConfirm.replace('%d', ids.length);
                AIPS.Utilities.confirm(
                    deleteMsg,
                    'Delete Schedules',
                    [
                        { label: aipsAdminL10n.confirmCancelButton, className: 'aips-btn aips-btn-secondary' },
                        { label: aipsAdminL10n.confirmDeleteButton, className: 'aips-btn aips-btn-danger-solid', action: function() { AIPS.bulkDeleteSchedules(ids); } }
                    ]
                );
            } else if (action === 'pause') {
                AIPS.bulkToggleSchedules(ids, 0);
            } else if (action === 'activate') {
                AIPS.bulkToggleSchedules(ids, 1);
            } else if (action === 'run_now') {
                // Fetch estimated post count then confirm
                $.ajax({
                    url: aipsAjax.ajaxUrl,
                    type: 'POST',
                    data: {
                        action: 'aips_get_schedules_post_count',
                        nonce: aipsAjax.nonce,
                        ids: ids
                    },
                    success: function(response) {
                        var count = response.success ? (response.data.count || ids.length) : ids.length;
                        var runMsg = count === 1
                            ? aipsScheduleL10n.runPostsConfirmSingular
                            : aipsScheduleL10n.runPostsConfirmPlural.replace('%d', count);
                        AIPS.Utilities.confirm(
                            runMsg,
                            aipsScheduleL10n.runSchedulesNow,
                            [
                                { label: aipsScheduleL10n.cancel, className: 'aips-btn aips-btn-secondary' },
                                { label: aipsScheduleL10n.yesRunNow, className: 'aips-btn aips-btn-primary', action: function() { AIPS.bulkRunNowSchedules(ids); } }
                            ]
                        );
                    },
                    error: function() {
                        var runMsg = ids.length === 1
                            ? aipsScheduleL10n.runOneScheduleConfirm
                            : aipsScheduleL10n.runMultipleSchedulesConfirm.replace('%d', ids.length);
                        AIPS.Utilities.confirm(
                            runMsg,
                            aipsScheduleL10n.runSchedulesNow,
                            [
                                { label: aipsScheduleL10n.cancel, className: 'aips-btn aips-btn-secondary' },
                                { label: aipsScheduleL10n.yesRunNow, className: 'aips-btn aips-btn-primary', action: function() { AIPS.bulkRunNowSchedules(ids); } }
                            ]
                        );
                    }
                });
            }
        },

        /**
         * Delete multiple schedules at once via the `aips_bulk_delete_schedules`
         * AJAX action.
         *
         * On success, fades out each affected table row, unchecks the "select
         * all" checkbox, and refreshes the bulk-action toolbar.
         *
         * @param {Array<string>} ids - Array of schedule ID strings to delete.
         */
        bulkDeleteSchedules: function(ids) {
            var $applyBtn = $('#aips-schedule-bulk-apply');
            AIPS.Utilities.setButtonLoading($applyBtn, 'Deleting...');

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_bulk_delete_schedules',
                    nonce: aipsAjax.nonce,
                    ids: ids
                },
                success: function(response) {
                    if (response.success) {
                        AIPS.Utilities.showToast(response.data.message, 'success');
                        ids.forEach(function(id) {
                            $('tr[data-schedule-id="' + id + '"]').fadeOut(function() {
                                $(this).remove();
                            });
                        });
                        $('#cb-select-all-schedules').prop('checked', false);
                        AIPS.updateScheduleBulkActions();
                    } else {
                        AIPS.Utilities.showToast(response.data.message || aipsScheduleL10n.failedToDeleteSchedules, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                },
                complete: function() {
                    AIPS.Utilities.resetButton($applyBtn);
                    AIPS.updateScheduleBulkActions();
                }
            });
        },

        /**
         * Activate or pause multiple schedules at once via the
         * `aips_bulk_toggle_schedules` AJAX action.
         *
         * On success, updates the toggle checkbox and status badge for each
         * affected row to reflect the new state.
         *
         * @param {Array<string>} ids      - Array of schedule ID strings to update.
         * @param {number}        isActive - `1` to activate, `0` to pause.
         */
        bulkToggleSchedules: function(ids, isActive) {
            var $applyBtn = $('#aips-schedule-bulk-apply');
            AIPS.Utilities.setButtonLoading($applyBtn, isActive ? 'Activating...' : 'Pausing...');

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_bulk_toggle_schedules',
                    nonce: aipsAjax.nonce,
                    ids: ids,
                    is_active: isActive
                },
                success: function(response) {
                    if (response.success) {
                        AIPS.Utilities.showToast(response.data.message, 'success');
                        ids.forEach(function(id) {
                            var $row = $('tr[data-schedule-id="' + id + '"]');
                            var $toggle = $row.find('.aips-toggle-schedule');
                            var $wrapper = $row.find('.aips-schedule-status-wrapper');
                            var $badge = $wrapper.find('.aips-badge');
                            var $icon = $badge.find('.dashicons');

                            $toggle.prop('checked', isActive === 1);
                            $badge.removeClass('aips-badge-success aips-badge-neutral aips-badge-error');
                            $icon.removeClass('dashicons-yes-alt dashicons-minus dashicons-warning');
                            // nodeType === 3 = TEXT_NODE; removes leftover status text without touching child elements
                            $badge.contents().filter(function() { return this.nodeType === 3; }).remove();

                            if (isActive) {
                                $badge.addClass('aips-badge-success');
                                $icon.addClass('dashicons-yes-alt');
                                $icon.after(' Active');
                            } else {
                                $badge.addClass('aips-badge-neutral');
                                $icon.addClass('dashicons-minus');
                                $icon.after(' Inactive');
                            }
                            $row.data('is-active', isActive);
                        });
                    } else {
                        AIPS.Utilities.showToast(response.data.message || 'Failed to update schedules.', 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                },
                complete: function() {
                    AIPS.Utilities.resetButton($applyBtn);
                    AIPS.updateScheduleBulkActions();
                }
            });
        },

        /**
         * Immediately run multiple schedules at once via the
         * `aips_bulk_run_now_schedules` AJAX action.
         *
         * Shows a persistent success toast with a longer duration on success to
         * give the user time to read the result.
         *
         * @param {Array<string>} ids - Array of schedule ID strings to run.
         */
        bulkRunNowSchedules: function(ids) {
            var $applyBtn = $('#aips-schedule-bulk-apply');
            AIPS.Utilities.setButtonLoading($applyBtn, 'Running...');

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_bulk_run_now_schedules',
                    nonce: aipsAjax.nonce,
                    ids: ids
                },
                success: function(response) {
                    if (response.success) {
                        AIPS.Utilities.showToast(response.data.message, 'success', { duration: 8000 });
                    } else {
                        AIPS.Utilities.showToast(response.data.message || aipsScheduleL10n.bulkRunFailed, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                },
                complete: function() {
                    AIPS.Utilities.resetButton($applyBtn);
                    AIPS.updateScheduleBulkActions();
                }
            });
        },

        // =====================================================================
        // Unified Schedule Page handlers
        // =====================================================================

        /**
         * Navigate to the schedules page filtered by type when the type
         * dropdown changes.
         *
         * @param {Event} e - Change event from `#aips-unified-type-filter`.
         */
        filterUnifiedByType: function(e) {
            var type = $(this).val();
            var url  = window.location.href.split('?')[0];
            var params = new URLSearchParams(window.location.search);
            params.delete('schedule_type');
            if (type) {
                params.set('schedule_type', type);
            }
            var qs = params.toString();
            window.location.href = url + (qs ? '?' + qs : '');
        },

        /**
         * Live-filter the unified schedule table rows by the search term.
         *
         * @param {Event} e - Keyup / search event from `#aips-unified-search`.
         */
        filterUnifiedSchedules: function(e) {
            var term = $(this).val().toLowerCase().trim();
            var $clear = $('#aips-unified-search-clear');
            $clear.toggle(term.length > 0);

            var $rows = $('.aips-unified-row');
            var found = 0;

            $rows.each(function() {
                var text = $(this).text().toLowerCase();
                var match = !term || text.indexOf(term) !== -1;
                $(this).toggle(match);
                if (match) { found++; }
            });

            $('#aips-unified-search-no-results').toggle(found === 0 && $rows.length > 0);
        },

        /**
         * Clear the unified schedule search field and restore all rows.
         *
         * Bound to `#aips-unified-search-clear` and `.aips-clear-unified-search-btn`.
         *
         * @param {Event} e - Click event.
         */
        clearUnifiedSearch: function(e) {
            e.preventDefault();
            $('#aips-unified-search').val('');
            $('.aips-unified-row').show();
            $('#aips-unified-search-clear').hide();
            $('#aips-unified-search-no-results').hide();
        },

        /**
         * Switch between schedule tabs (All/Content/Author).
         *
         * @param {Event} e - Click event on .aips-tab
         */
        switchScheduleTab: function(e) {
            e.preventDefault();

            var $tab = $(this);
            var tabCategory = $tab.data('tab');

            // Update active tab
            $('.aips-tab').removeClass('aips-tab-active active');
            $tab.addClass('aips-tab-active active');

            // Filter rows by tab category
            if (tabCategory === 'all') {
                $('.aips-unified-row').show();
            } else {
                $('.aips-unified-row').each(function() {
                    var rowCategory = $(this).data('tab-category');
                    if (rowCategory === tabCategory) {
                        $(this).show();
                    } else {
                        $(this).hide();
                    }
                });
            }

            // Update bulk action state
            AIPS.updateUnifiedBulkActions();
        },

        /**
         * Reset circuit breaker for a specific schedule.
         *
         * @param {Event} e - Click event on .aips-reset-circuit
         */
        resetScheduleCircuit: function(e) {
            e.preventDefault();

            var $btn = $(this);
            var id = $btn.data('id');
            var type = $btn.data('type');

            AIPS.Utilities.confirm(
                'Reset the circuit breaker for this schedule? This will allow it to attempt generation on its next run.',
                'Reset Circuit Breaker',
                [
                    { label: aipsAdminL10n.confirmCancelButton || 'Cancel', className: 'aips-btn aips-btn-secondary' },
                    {
                        label: 'Yes, Reset',
                        className: 'aips-btn aips-btn-primary',
                        action: function() {
                            $btn.prop('disabled', true).find('.dashicons').addClass('aips-spin');

                            $.post(aipsAjax.ajaxUrl, {
                                action: 'aips_reset_schedule_circuit',
                                nonce: aipsAjax.nonce,
                                id: id,
                                type: type
                            })
                            .done(function(response) {
                                if (response && response.success) {
                                    AIPS.Utilities.showToast((response.data && response.data.message) || 'Circuit breaker reset successfully.', 'success');

                                    // The button may live in the row's ⋯ menu or in its details row,
                                    // so resolve the schedule row by key rather than by DOM ancestry.
                                    var $row = $('tr.aips-unified-row[data-row-key="' + type + ':' + id + '"]');
                                    $row.attr('data-circuit-state', 'closed');
                                    $row.find('.aips-reset-circuit, .aips-sched-alert, .aips-sched-alert + .screen-reader-text').remove();
                                    $btn.remove();

                                    // Re-fetch the details row so Health reflects the reset.
                                    $(document).trigger('aips:schedule-changed', [type, id]);
                                } else {
                                    AIPS.Utilities.showToast((response && response.data && response.data.message) || 'Failed to reset circuit breaker.', 'error');
                                    $btn.prop('disabled', false).find('.dashicons').removeClass('aips-spin');
                                }
                            })
                            .fail(function() {
                                AIPS.Utilities.showToast('An error occurred while resetting the circuit breaker.', 'error');
                                $btn.prop('disabled', false).find('.dashicons').removeClass('aips-spin');
                            });
                        }
                    }
                ]
            );
        },

        /**
         * Resume an incomplete batch for a specific schedule.
         *
         * @param {Event} e - Click event on .aips-resume-batch
         */
        resumeScheduleBatch: function(e) {
            e.preventDefault();

            var $btn = $(this);
            var id = $btn.data('id');
            var type = $btn.data('type');

            AIPS.Utilities.confirm(
                'Resume the incomplete batch for this schedule? This will continue generation from where it left off.',
                'Resume Batch',
                [
                    { label: aipsAdminL10n.confirmCancelButton || 'Cancel', className: 'aips-btn aips-btn-secondary' },
                    {
                        label: 'Yes, Resume',
                        className: 'aips-btn aips-btn-primary',
                        action: function() {
                            $btn.prop('disabled', true).find('.dashicons').addClass('aips-spin');

                            $.post(aipsAjax.ajaxUrl, {
                                action: 'aips_resume_schedule_batch',
                                nonce: aipsAjax.nonce,
                                id: id,
                                type: type
                            })
                            .done(function(response) {
                                if (response && response.success) {
                                    AIPS.Utilities.showToast((response.data && response.data.message) || 'Batch resumed successfully.', 'success');

                                    // Update the row in place (no page reload): drop the resume
                                    // triggers and re-fetch the details row.
                                    var $row = $('tr.aips-unified-row[data-row-key="' + type + ':' + id + '"]');
                                    $row.attr('data-has-incomplete-batch', '0');
                                    $row.find('.aips-resume-batch').remove();
                                    $btn.remove();
                                    $(document).trigger('aips:schedule-changed', [type, id]);
                                } else {
                                    AIPS.Utilities.showToast((response && response.data && response.data.message) || 'Failed to resume batch.', 'error');
                                    $btn.prop('disabled', false).find('.dashicons').removeClass('aips-spin');
                                }
                            })
                            .fail(function() {
                                AIPS.Utilities.showToast('An error occurred while resuming the batch.', 'error');
                                $btn.prop('disabled', false).find('.dashicons').removeClass('aips-spin');
                            });
                        }
                    }
                ]
            );
        },

        /**
         * Update the catch-up banner summary text and preview details box.
         *
         * @param {Object} data Preview payload from `aips_catchup_preview`.
         */
        updateCatchupBanner: function(data) {
            var l10n    = window.aipsScheduleL10n || {};
            var $banner = $('#aips-catchup-banner');
            if (!$banner.length) {
                return;
            }

            var slots = parseInt((data && data.slots) || 0, 10);
            var posts = parseInt((data && data.posts) || 0, 10);
            var calls = parseInt((data && data.estimated_ai_calls) || 0, 10);

            if (slots <= 0) {
                $banner.slideUp(150, function() {
                    $banner.remove();
                });
                return;
            }

            var summaryTpl = slots === 1
                ? (l10n.catchupSummarySingular || '%1$d missed slot (%2$d post, ~%3$d AI calls)')
                : (l10n.catchupSummaryPlural || '%1$d missed slots (%2$d posts, ~%3$d AI calls)');
            var summaryText = summaryTpl
                .replace('%1$d', slots)
                .replace('%2$d', posts)
                .replace('%3$d', calls);

            $banner.find('.aips-catchup-summary').text(summaryText);

            var $details = $banner.find('.aips-catchup-preview-details');
            if ($details.length && AIPS.Templates && AIPS.Templates.has('aips-tmpl-catchup-preview')) {
                var html = AIPS.Templates.render('aips-tmpl-catchup-preview', {
                    slots: slots,
                    posts: posts,
                    estimated_ai_calls: calls,
                    tick_budget: parseInt((data && data.tick_budget) || 0, 10),
                    breaker_status: (data && data.breaker_blocking)
                        ? (l10n.catchupBreakerBlocked || 'Blocked (circuit breaker open)')
                        : (l10n.catchupBreakerClear || 'Clear')
                });
                $details.html(html).removeAttr('hidden').show();
            }
        },

        /**
         * Dry-run preview of pending missed-run catch-up slots (`aips_catchup_preview`).
         *
         * @param {Event} e Click event on `.aips-catchup-preview-btn`.
         */
        previewCatchup: function(e) {
            e.preventDefault();

            var l10n = window.aipsScheduleL10n || {};
            var $btn = $(this);

            var req = $.post(aipsAjax.ajaxUrl, {
                action: 'aips_catchup_preview',
                nonce: aipsAjax.nonce
            }).done(function(response) {
                if (response && response.success && response.data) {
                    AIPS.updateCatchupBanner(response.data);
                    if (parseInt(response.data.slots || 0, 10) <= 0) {
                        AIPS.Utilities.showToast(l10n.catchupNoPending || 'No missed catch-up slots pending.', 'info');
                    } else {
                        AIPS.Utilities.showToast(l10n.catchupPreviewLoaded || 'Catch-up preview updated.', 'info');
                    }
                } else {
                    var errMsg = (response && response.data && response.data.message) || l10n.catchupPreviewFailed || 'Failed to load catch-up preview.';
                    AIPS.Utilities.showToast(errMsg, 'error');
                }
            }).fail(function() {
                AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain || 'An error occurred. Please try again.', 'error');
            });

            AIPS.Utilities.withLock($btn, req, { timeout: 30000 });
        },

        /**
         * Run manual catch-up tick (`aips_catchup_run`).
         *
         * @param {Event} e Click event on `.aips-catchup-run-btn`.
         */
        runCatchup: function(e) {
            e.preventDefault();

            var l10n    = window.aipsScheduleL10n || {};
            var $btn    = $(this);
            var $banner = $('#aips-catchup-banner');
            var mode    = String($banner.data('catchup-mode') || 'off');

            if ($btn.prop('disabled') || mode === 'off') {
                AIPS.Utilities.showToast(
                    l10n.catchupModeOffNotice || 'Catch-Up Mode is currently set to Off (Preview only). Change Catch-Up Mode in Settings to enable running catch-up.',
                    'warning'
                );
                return;
            }

            AIPS.Utilities.confirm(
                l10n.catchupConfirmRunMessage || 'Run catch-up now for pending missed schedule slots within the configured recovery budget?',
                l10n.catchupConfirmRunTitle || 'Run Missed Schedule Catch-Up',
                [
                    { label: l10n.cancel || 'Cancel', className: 'aips-btn aips-btn-secondary' },
                    {
                        label: l10n.catchupConfirmRunBtn || 'Yes, Run Catch-Up',
                        className: 'aips-btn aips-btn-primary',
                        action: function() {
                            var req = $.post(aipsAjax.ajaxUrl, {
                                action: 'aips_catchup_run',
                                nonce: aipsAjax.nonce
                            }).done(function(response) {
                                if (!response || !response.success || !response.data) {
                                    var errMsg = (response && response.data && response.data.message) || l10n.catchupRunFailed || 'Catch-up run failed.';
                                    AIPS.Utilities.showToast(errMsg, 'error');
                                    return;
                                }

                                var d = response.data;
                                var status = String(d.status || '');
                                if (status === 'skipped') {
                                    var reasonText = String(d.reason || status);
                                    var skipTpl = l10n.catchupSkippedStatus || 'Catch-up skipped (%s).';
                                    AIPS.Utilities.showToast(skipTpl.replace('%s', reasonText), 'warning');
                                    return;
                                }

                                if (status === 'deferred_for_regular' || status === 'zero_budget' || status === 'ai_calls_disabled' || status === 'locked') {
                                    var warnTpl = l10n.catchupSkippedStatus || 'Catch-up skipped (%s).';
                                    AIPS.Utilities.showToast(warnTpl.replace('%s', status), 'warning');
                                    return;
                                }

                                var created = parseInt(d.posts_created || 0, 10);
                                var expired = parseInt(d.expired || 0, 10);
                                var doneTpl = l10n.catchupRunCompleted || 'Catch-up completed: %1$d post(s) created, %2$d expired.';
                                AIPS.Utilities.showToast(doneTpl.replace('%1$d', created).replace('%2$d', expired), 'success');

                                $.post(aipsAjax.ajaxUrl, {
                                    action: 'aips_catchup_preview',
                                    nonce: aipsAjax.nonce
                                }).done(function(previewResp) {
                                    if (previewResp && previewResp.success && previewResp.data) {
                                        AIPS.updateCatchupBanner(previewResp.data);
                                    }
                                });
                            }).fail(function() {
                                AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain || 'An error occurred. Please try again.', 'error');
                            });

                            AIPS.Utilities.withLock($btn, req, {
                                loadingText: l10n.catchupRunning || 'Running Catch-Up…',
                                timeout: 120000
                            });
                        }
                    }
                ]
            );
        },

        /**
         * Skip all pending missed-run catch-up slots (`aips_catchup_skip`).
         *
         * @param {Event} e Click event on `.aips-catchup-skip-btn`.
         */
        skipCatchup: function(e) {
            e.preventDefault();

            var l10n = window.aipsScheduleL10n || {};
            var $btn = $(this);

            AIPS.Utilities.confirm(
                l10n.catchupConfirmSkipMessage || 'Mark all pending missed schedule slots as skipped? They will not be generated by catch-up.',
                l10n.catchupConfirmSkipTitle || 'Skip All Missed Slots',
                [
                    { label: l10n.cancel || 'Cancel', className: 'aips-btn aips-btn-secondary' },
                    {
                        label: l10n.catchupConfirmSkipBtn || 'Yes, Skip All',
                        className: 'aips-btn aips-btn-danger-solid',
                        action: function() {
                            var req = $.post(aipsAjax.ajaxUrl, {
                                action: 'aips_catchup_skip',
                                nonce: aipsAjax.nonce
                            }).done(function(response) {
                                if (response && response.success && response.data) {
                                    var skipped = parseInt(response.data.skipped || 0, 10);
                                    var tpl = l10n.catchupSkipCompleted || 'Skipped %d missed slot(s).';
                                    AIPS.Utilities.showToast(tpl.replace('%d', skipped), 'success');
                                    AIPS.updateCatchupBanner({ slots: 0, posts: 0, estimated_ai_calls: 0 });
                                } else {
                                    var errMsg = (response && response.data && response.data.message) || l10n.catchupSkipFailed || 'Failed to skip catch-up slots.';
                                    AIPS.Utilities.showToast(errMsg, 'error');
                                }
                            }).fail(function() {
                                AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain || 'An error occurred. Please try again.', 'error');
                            });

                            AIPS.Utilities.withLock($btn, req, { timeout: 30000 });
                        }
                    }
                ]
            );
        },

        /**
         * Sync all unified-schedule checkboxes with the "select all" header.
         */
        toggleAllUnified: function() {
            var isChecked = $(this).prop('checked');
            $('.aips-unified-checkbox:visible').prop('checked', isChecked);
            $('#cb-select-all-unified, #cb-select-all-1, #cb-select-all-2, #aips-schedules-select-all').prop('checked', isChecked);
            AIPS.updateUnifiedBulkActions();
        },

        /**
         * Keep the "select all" in sync when individual rows are toggled.
         */
        toggleUnifiedSelection: function() {
            var total   = $('.aips-unified-checkbox:visible').length;
            var checked = $('.aips-unified-checkbox:visible:checked').length;
            $('#cb-select-all-unified, #cb-select-all-1, #cb-select-all-2, #aips-schedules-select-all').prop('checked', total > 0 && checked === total);
            AIPS.updateUnifiedBulkActions();
        },

        /** Check all visible rows. */
        selectAllUnified: function() {
            $('.aips-unified-checkbox:visible').prop('checked', true);
            $('#cb-select-all-unified, #cb-select-all-1, #cb-select-all-2, #aips-schedules-select-all').prop('checked', true);
            AIPS.updateUnifiedBulkActions();
        },

        /** Uncheck all rows. */
        unselectAllUnified: function() {
            $('.aips-unified-checkbox').prop('checked', false);
            $('#cb-select-all-unified, #cb-select-all-1, #cb-select-all-2, #aips-schedules-select-all').prop('checked', false);
            AIPS.updateUnifiedBulkActions();
        },

        /**
         * Enable or disable the unified bulk-action Apply button and show the
         * selection count.
         */
        updateUnifiedBulkActions: function() {
            var count      = $('.aips-unified-checkbox:checked').length;
            var $apply     = $('#aips-unified-bulk-apply, #doaction, #doaction2');
            var $unselect  = $('#aips-unified-unselect-all');
            var $countLbl  = $('#aips-unified-selected-count');

            $apply.prop('disabled', count === 0);
            $unselect.prop('disabled', count === 0);

            if (count > 0) {
                $countLbl.text(count + ' selected').show();
            } else {
                $countLbl.hide();
            }
        },

        /**
         * Parse selected unified-schedule checkboxes and dispatch the chosen
         * bulk action.
         *
         * Supported actions: `run_now`, `pause`, `resume`, `delete`.
         *
         * @param {Event} e - Click event from `#aips-unified-bulk-apply`.
         */
        applyUnifiedBulkAction: function(e) {
            e.preventDefault();

            var $btn = $(this);
            var action = $('#aips-unified-bulk-action').val() || $btn.closest('.bulkactions').find('select[name^="action"]').val() || $('select[name="action"]').val() || $('select[name="action2"]').val();
            if (!action || action === '-1') {
                AIPS.Utilities.showToast(aipsScheduleL10n.selectBulkAction || 'Please select a bulk action.', 'warning');
                return;
            }

            var items = [];
            $('.aips-unified-checkbox:checked').each(function() {
                var $checkbox = $(this);
                var $row = $checkbox.closest('tr');
                var parts = $(this).val().split(':');
                if (parts.length === 2) {
                    items.push({
                        type: parts[0],
                        id: parseInt(parts[1], 10),
                        title: $row.data('title') || ('ID ' + parts[1]),
                        canDelete: String($row.data('can-delete')) === '1'
                    });
                }
            });

            if (items.length === 0) {
                AIPS.Utilities.showToast(aipsScheduleL10n.selectAtLeastOne || 'Please select at least one schedule.', 'warning');
                return;
            }

            if (action === 'run_now') {
                AIPS.Utilities.confirm(
                    aipsScheduleL10n.runSchedulesNow
                        ? aipsScheduleL10n.runSchedulesNow
                        : 'Run ' + items.length + ' schedule(s) now?',
                    'Run Now',
                    [
                        { label: aipsScheduleL10n.cancel || 'Cancel', className: 'aips-btn aips-btn-secondary' },
                        { label: aipsScheduleL10n.yesRunNow || 'Yes, Run Now', className: 'aips-btn aips-btn-primary', action: function() {
                            AIPS.unifiedBulkRunNow(items);
                        }}
                    ]
                );
            } else if (action === 'pause') {
                AIPS.unifiedBulkToggle(items, 0);
            } else if (action === 'resume') {
                AIPS.unifiedBulkToggle(items, 1);
            } else if (action === 'delete') {
                AIPS.confirmUnifiedBulkDelete(items);
            }
        },

        /**
         * Confirm unified bulk delete and include a list of schedule names.
         *
         * @param {Array<{type: string, id: number, title: string, canDelete: boolean}>} items
         */
        confirmUnifiedBulkDelete: function(items) {
            var deletableItems = items.filter(function(item) {
                return item && item.canDelete;
            });

            if (deletableItems.length === 0) {
                AIPS.Utilities.showToast(
                    aipsScheduleL10n.noDeletableSchedulesSelected || 'None of the selected schedules can be deleted.',
                    'warning'
                );
                return;
            }

            var listLines = deletableItems.map(function(item, index) {
                return (index + 1) + '. ' + item.title;
            }).join('\n');

            var message = (aipsScheduleL10n.deleteSchedulesListIntro || 'The following schedules will be deleted:') +
                '\n\n' + listLines;

            var skippedCount = items.length - deletableItems.length;
            if (skippedCount > 0) {
                var skipTemplate = aipsScheduleL10n.deleteSchedulesSkipNotice || '%d selected schedule(s) cannot be deleted and will be skipped.';
                message += '\n\n' + skipTemplate.replace('%d', skippedCount);
            }

            message += '\n\n' + (aipsScheduleL10n.deleteSchedulesFinalConfirm || 'This action cannot be undone. Continue?');

            AIPS.Utilities.confirm(
                message,
                aipsScheduleL10n.deleteSchedulesHeading || 'Delete Schedules',
                [
                    { label: aipsAdminL10n.confirmCancelButton || 'Cancel', className: 'aips-btn aips-btn-secondary' },
                    {
                        label: aipsAdminL10n.confirmDeleteButton || 'Delete',
                        className: 'aips-btn aips-btn-danger-solid',
                        action: function() {
                            AIPS.unifiedBulkDelete(deletableItems);
                        }
                    }
                ]
            );
        },

        /**
         * Bulk run-now for mixed-type schedules via `aips_unified_bulk_run_now`.
         *
         * @param {Array<{type: string, id: number}>} items
         */
        unifiedBulkRunNow: function(items) {
            var $applyBtn = $('#aips-unified-bulk-apply');
            AIPS.Utilities.setButtonLoading($applyBtn, 'Running…');

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_unified_bulk_run_now',
                    nonce: aipsAjax.nonce,
                    items: items
                },
                success: function(response) {
                    if (response.success) {
                        AIPS.Utilities.showToast(response.data.message, 'success', { duration: 8000 });
                    } else {
                        AIPS.Utilities.showToast(response.data.message || aipsAdminL10n.errorOccurred, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                },
                complete: function() {
                    AIPS.Utilities.resetButton($applyBtn);
                    AIPS.updateUnifiedBulkActions();
                }
            });
        },

        /**
         * Bulk pause/resume mixed-type schedules via `aips_unified_bulk_toggle`.
         *
         * @param {Array<{type: string, id: number}>} items
         * @param {number} isActive 1 to resume, 0 to pause.
         */
        unifiedBulkToggle: function(items, isActive) {
            var $applyBtn = $('#aips-unified-bulk-apply');
            AIPS.Utilities.setButtonLoading($applyBtn, isActive ? 'Resuming\u2026' : 'Pausing\u2026');

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_unified_bulk_toggle',
                    nonce: aipsAjax.nonce,
                    items: items,
                    is_active: isActive
                },
                success: function(response) {
                    if (response.success) {
                        var data = response.data || {};
                        var updatedItems = Array.isArray(data.updated_items) ? data.updated_items : null;
                        var failedItems  = Array.isArray(data.failed_items) ? data.failed_items : null;
                        var errorItems   = (!updatedItems && Array.isArray(data.errors)) ? data.errors : null;

                        var failedKeysMap = {};
                        var successfulItems;

                        // Normalize failed items from either failed_items or errors.
                        if (failedItems) {
                            failedItems.forEach(function(item) {
                                if (item && item.type && typeof item.id !== 'undefined') {
                                    failedKeysMap[item.type + ':' + item.id] = true;
                                }
                            });
                        } else if (errorItems) {
                            errorItems.forEach(function(item) {
                                if (item && item.type && typeof item.id !== 'undefined') {
                                    failedKeysMap[item.type + ':' + item.id] = true;
                                }
                            });
                            failedItems = errorItems;
                        }

                        if (updatedItems) {
                            // Backend explicitly told us which items were updated.
                            successfulItems = updatedItems;
                        } else if (Object.keys(failedKeysMap).length > 0) {
                            // Infer successes as "requested items minus failed".
                            successfulItems = items.filter(function(item) {
                                var key = item.type + ':' + item.id;
                                return !failedKeysMap[key];
                            });
                        } else {
                            // No per-item info available; fall back to previous behavior.
                            successfulItems = items;
                        }

                        AIPS.Utilities.showToast(data.message, 'success');

                        // Update each successful row's badge and toggle to reflect new state.
                        successfulItems.forEach(function(item) {
                            if (!item || !item.type || typeof item.id === 'undefined') {
                                return;
                            }
                            var key  = item.type + ':' + item.id;
                            var $row = $('tr[data-row-key="' + key + '"]');
                            if ($row.length) {
                                AIPS.updateUnifiedRowStatus($row, isActive);
                                // In partial success, unselect only successful rows to keep failures visible.
                                if (Object.keys(failedKeysMap).length > 0) {
                                    $row.find('.aips-unified-select').prop('checked', false);
                                }
                            }
                        });

                        // If there were no known failures, keep existing behavior (unselect all).
                        if (Object.keys(failedKeysMap).length === 0) {
                            AIPS.unselectAllUnified();
                        }
                    } else {
                        AIPS.Utilities.showToast((response.data && response.data.message) || aipsAdminL10n.errorOccurred, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                },
                complete: function() {
                    AIPS.Utilities.resetButton($applyBtn);
                    AIPS.updateUnifiedBulkActions();
                }
            });
        },

        /**
         * Bulk-delete template schedules selected from the unified table.
         *
         * @param {Array<{type: string, id: number}>} items
         */
        unifiedBulkDelete: function(items) {
            var $applyBtn = $('#aips-unified-bulk-apply');
            $applyBtn.prop('disabled', true).text('Deleting...');

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_unified_bulk_delete',
                    nonce: aipsAjax.nonce,
                    items: items
                },
                success: function(response) {
                    if (response.success) {
                        var data = response.data || {};
                        var deletedItems = Array.isArray(data.deleted_items) ? data.deleted_items : [];

                        $('#aips-unified-bulk-action').val('');

                        deletedItems.forEach(function(item) {
                            if (!item || !item.type || typeof item.id === 'undefined') {
                                return;
                            }

                            var rowKey = item.type + ':' + item.id;
                            $('tr[data-row-key="' + rowKey + '"]').fadeOut(250, function() {
                                $(this).remove();
                                AIPS.updateUnifiedBulkActions();
                            });
                        });

                        AIPS.Utilities.showToast(data.message || 'Schedules deleted successfully.', 'success');
                    } else {
                        AIPS.Utilities.showToast((response.data && response.data.message) || aipsScheduleL10n.failedToDeleteSchedules, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                },
                complete: function() {
                    $applyBtn.prop('disabled', false).text('Apply');
                    AIPS.updateUnifiedBulkActions();
                }
            });
        },

        /**
         * Toggle a single unified schedule's active status.
         *
         * Bound to the `change` event on `.aips-unified-toggle-schedule`.
         */
        toggleUnifiedSchedule: function() {
            var $toggle  = $(this);
            var id       = $toggle.data('id');
            var type     = $toggle.data('type');
            var isActive = $toggle.is(':checked') ? 1 : 0;
            var $row     = $toggle.closest('tr');

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_unified_toggle',
                    nonce: aipsAjax.nonce,
                    id: id,
                    type: type,
                    is_active: isActive
                },
                success: function(response) {
                    if (response.success) {
                        AIPS.updateUnifiedRowStatus($row, isActive);
                    } else {
                        // Revert the toggle
                        $toggle.prop('checked', !isActive);
                        AIPS.Utilities.showToast(response.data.message || aipsAdminL10n.errorOccurred, 'error');
                    }
                },
                error: function() {
                    $toggle.prop('checked', !isActive);
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                }
            });
        },

        /**
         * Update the status badge and toggle for a unified schedule row.
         *
         * @param {jQuery} $row     The `<tr>` element to update.
         * @param {number} isActive 1 = active/resumed, 0 = paused.
         */
        updateUnifiedRowStatus: function($row, isActive) {
            isActive = isActive ? 1 : 0;

            // The Enabled / Paused label lives inside the switch and follows :checked via CSS.
            $row.find('.aips-unified-toggle-schedule').prop('checked', isActive === 1);
            $row.toggleClass('is-paused', isActive === 0)
                .attr('data-is-active', String(isActive))
                .data('is-active', isActive);

            $(document).trigger('aips:schedule-changed', [$row.data('type'), $row.data('id')]);
        },

        /** Execute a unified schedule using the selected schedule-advance mode. */
        executeUnifiedRunNow: function($btn, id, type, advanceSchedule) {
            var req = $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_unified_run_now',
                    nonce: aipsAjax.nonce,
                    id: id,
                    type: type,
                    advance_schedule: advanceSchedule ? 1 : 0
                },
                success: function(response) {
                    if (response.success) {
                        var msg = AIPS.Utilities.escapeHtml(response.data.message || 'Executed successfully!');
                        if (response.data.edit_url) {
                            var safeEditUrl = AIPS.Utilities.sanitizeUrl(response.data.edit_url);
                            if (safeEditUrl) {
                                msg += ' <a href="' + AIPS.Utilities.escapeAttribute(safeEditUrl) + '" target="_blank">Edit Post</a>';
                            }
                        }
                        AIPS.Utilities.showToast(msg, 'success', { isHtml: true, duration: 8000 });
                        // New output exists now; refresh the row's details if they were loaded.
                        $(document).trigger('aips:schedule-changed', [type, id]);
                    } else {
                        AIPS.Utilities.showToast(response.data.message || aipsAdminL10n.generationFailed, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                }
            });

            AIPS.Utilities.withLock($btn, req, {
                loadingText: '<span class="dashicons dashicons-update aips-spin"></span>',
                isHtml: true,
                timeout: 180000
            });
        },

        /**
         * Open the Schedule History modal and load entries for any schedule type.
         *
         * @param {Event} e - Click event from `.aips-view-unified-history`.
         */
        viewUnifiedScheduleHistory: function(e) {
            e.preventDefault();

            var $btn  = $(this);
            var id    = $btn.data('id');
            var type  = $btn.data('type');
            var name  = $btn.data('name') || id;
            var limit = $btn.data('limit') || 0;

            if (!id || !type) { return; }

            var $modal   = $('#aips-schedule-history-modal');
            var $title   = $modal.find('#aips-schedule-history-modal-title');
            var $loading = $modal.find('#aips-schedule-history-loading');
            var $empty   = $modal.find('#aips-schedule-history-empty');
            var $list    = $modal.find('#aips-schedule-history-list');

            $title.text(name + ' ' + (aipsScheduleL10n.recentHistoryTitle || 'Recent History'));
            $loading.show();
            $empty.hide();
            $list.hide().empty();
            $modal.show();

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_get_unified_schedule_history',
                    nonce: aipsAjax.nonce,
                    id: id,
                    type: type,
                    limit: limit
                },
                success: function(response) {
                    $loading.hide();

                    if (!response.success) {
                        AIPS.Utilities.showToast(response.data.message || aipsAdminL10n.errorOccurred, 'error');
                        $modal.hide();
                        return;
                    }

                    var entries = response.data.entries;
                    if (!entries || entries.length === 0) {
                        $empty.show();
                        return;
                    }

                    var iconMap = {
                        'schedule_created':          { icon: 'dashicons-plus-alt',      cls: 'aips-timeline-created'  },
                        'schedule_updated':          { icon: 'dashicons-edit',           cls: 'aips-timeline-updated'  },
                        'schedule_enabled':          { icon: 'dashicons-yes-alt',        cls: 'aips-timeline-enabled'  },
                        'schedule_disabled':         { icon: 'dashicons-minus',          cls: 'aips-timeline-disabled' },
                        'schedule_executed':         { icon: 'dashicons-controls-play',  cls: 'aips-timeline-executed' },
                        'manual_schedule_started':   { icon: 'dashicons-controls-play',  cls: 'aips-timeline-executed' },
                        'manual_schedule_completed': { icon: 'dashicons-yes',            cls: 'aips-timeline-success'  },
                        'manual_schedule_failed':    { icon: 'dashicons-warning',        cls: 'aips-timeline-error'    },
                        'schedule_failed':           { icon: 'dashicons-warning',        cls: 'aips-timeline-error'    },
                        'schedule_skipped':          { icon: 'dashicons-minus',          cls: 'aips-timeline-disabled' },
                        'post_published':            { icon: 'dashicons-media-document', cls: 'aips-timeline-success'  },
                        'post_draft':                { icon: 'dashicons-media-document', cls: 'aips-timeline-draft'    },
                        'post_generated':            { icon: 'dashicons-media-document', cls: 'aips-timeline-draft'    },
                        'author_topic_generation':   { icon: 'dashicons-tag',            cls: 'aips-timeline-executed' },
                        'author_post_generation':    { icon: 'dashicons-admin-users',    cls: 'aips-timeline-executed' },
                        'topic_post_generation':     { icon: 'dashicons-admin-users',    cls: 'aips-timeline-executed' },
                    };
                    var defaultIcon = { icon: 'dashicons-info', cls: '' };

                    entries.forEach(function(entry) {
                        var info    = iconMap[entry.event_type] || defaultIcon;
                        var isError = (entry.history_type_id === 2 || entry.event_status === 'failed');
                        if (isError && !info.cls) {
                            info = { icon: 'dashicons-warning', cls: 'aips-timeline-error' };
                        }

                        var $item    = $('<li>', { 'class': 'aips-timeline-item ' + info.cls });
                        var $icon    = $('<span>', { 'class': 'aips-timeline-icon', 'aria-hidden': 'true' })
                                           .append($('<span>', { 'class': 'dashicons ' + info.icon }));
                        var $content = $('<div>', { 'class': 'aips-timeline-content' });
                        var $msg     = $('<p>', { 'class': 'aips-timeline-message' })
                                           .text(decodeHtmlEntities(entry.message || entry.log_type));
                        var $time    = $('<time>', {
                            'class': 'aips-timeline-timestamp',
                            'datetime': entry.timestamp_iso || ''
                        }).text(entry.timestamp_display || entry.timestamp || '');

                        $content.append($msg).append($time);

                        var posts = Array.isArray(entry.posts) ? entry.posts : [];
                        if (posts.length) {
                            $content.append(AIPS.buildHistoryPostsList(posts));
                        }

                        $item.append($icon).append($content);
                        $list.append($item);
                    });

                    $list.show();
                },
                error: function() {
                    $loading.hide();
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                    $modal.hide();
                }
            });
        },

        /**
         * Build the "posts generated" block for a schedule history entry.
         *
         * Renders each post as a clickable title (opens the editor) with a
         * publish-status badge and generation date. When more than one post
         * was generated, only the first is shown by default with a toggle to
         * expand the rest.
         *
         * @param {Array} posts - Post summaries from the AJAX response: {id, title, status, status_label, edit_url, date_display}.
         * @return {jQuery} Wrapper element containing the posts list.
         */
        buildHistoryPostsList: function(posts) {
            var $wrap = $('<div>', { 'class': 'aips-timeline-posts' });
            var $list = $('<ul>', { 'class': 'aips-timeline-posts-list' });

            posts.forEach(function(post, index) {
                var $post  = $('<li>', { 'class': 'aips-timeline-post-item' });
                var title  = post.title || ('#' + post.id);
                var statusCls = post.status === 'publish' ? 'aips-badge-success'
                    : (post.status === 'draft' ? 'aips-badge-neutral' : 'aips-badge-info');

                if (post.edit_url) {
                    $post.append($('<a>', {
                        href: post.edit_url,
                        target: '_blank',
                        rel: 'noopener noreferrer',
                        'class': 'aips-timeline-post-title'
                    }).text(title));
                } else {
                    $post.append($('<span>', { 'class': 'aips-timeline-post-title' }).text(title));
                }

                if (post.status_label) {
                    $post.append($('<span>', { 'class': 'aips-badge ' + statusCls }).text(post.status_label));
                }

                if (post.date_display) {
                    $post.append($('<span>', { 'class': 'aips-timeline-post-date' }).text(post.date_display));
                }

                if (index > 0) {
                    $post.hide();
                }

                $list.append($post);
            });

            $wrap.append($list);

            if (posts.length > 1) {
                var moreLabel = (aipsScheduleL10n.andNMorePosts || 'and %d more').replace('%d', posts.length - 1);
                var lessLabel = aipsScheduleL10n.showLess || 'Show less';
                var $toggle = $('<button>', {
                    type: 'button',
                    'class': 'aips-timeline-posts-toggle aips-link-button'
                }).text(moreLabel);

                $toggle.on('click', function() {
                    var $rest = $list.find('li').slice(1);
                    var expanded = $rest.is(':visible');
                    $rest.toggle(!expanded);
                    $toggle.text(expanded ? moreLabel : lessLabel);
                });

                $wrap.append($toggle);
            }

            return $wrap;
        },

        /**
         * Show or hide the featured-image settings block based on the state of
         * the `#generate_featured_image` checkbox.
         *
         * When the checkbox is checked, also calls
         * `toggleFeaturedImageSourceFields` to ensure the correct sub-field
         * panel is visible.
         *
         * Bound to the `change` event on `#generate_featured_image`.
         *
         * @param {Event} [e] - Change event (optional when called programmatically).
         */
        toggleImagePrompt: function(e) {
            var isChecked = $('#generate_featured_image').is(':checked');

            $('.aips-featured-image-settings').toggle(isChecked);
            $('#featured_image_source').prop('disabled', !isChecked);

            if (isChecked) {
                AIPS.toggleFeaturedImageSourceFields($('#aips-template-featured-image-settings'));
            }
        },

        /**
         * Show or hide the slug settings panel based on the state of `#generate_slug`.
         *
         * @param {Event} [e] - Change event.
         */
        toggleSlugPrompt: function(e) {
            var isChecked = $('#generate_slug').is(':checked');
            $('.aips-slug-settings').toggle(isChecked);
        },

        /**
         * Show the pinned offer only while affiliate links are on, because it is ignored otherwise.
         */
        toggleAffiliateOffer: function() {
            $('#template_affiliate_link_override_row').toggle($('#affiliate_links_enabled').is(':checked'));
        },

        /**
         * Show the correct image source sub-panel based on the current
         * value of the image source select within the group.
         *
         * @param {jQuery|string} [context] Optional container or group.
         */
        toggleFeaturedImageSourceFields: function(context) {
            var $groups;
            if (context && $(context).hasClass('aips-image-settings-group')) {
                $groups = $(context);
            } else if (context) {
                $groups = $(context).find('.aips-image-settings-group');
            } else {
                $groups = $('.aips-image-settings-group');
            }

            if (!$groups.length) {
                var legacySource = $('#featured_image_source').val();
                $('.aips-image-source').hide();
                if (legacySource === 'unsplash') {
                    $('.aips-image-source-unsplash').show();
                } else if (legacySource === 'media_library') {
                    $('.aips-image-source-media').show();
                } else {
                    $('.aips-image-source-ai').show();
                }
                return;
            }

            $groups.each(function() {
                var $group = $(this);
                var $select = $group.find('.aips-image-source-select');
                var source = $select.length ? $select.val() : 'ai_prompt';

                $group.find('.aips-image-source-panel-ai').toggle(source === 'ai_prompt');
                $group.find('.aips-image-source-panel-unsplash').toggle(source === 'unsplash');
                $group.find('.aips-image-source-panel-media').toggle(source === 'media_library');

                if (source === 'unsplash') {
                    var hasKey = (typeof aipsAdminL10n !== 'undefined' && Boolean(aipsAdminL10n.hasUnsplashAccessKey)) ||
                                 (typeof aipsTemplatesL10n !== 'undefined' && Boolean(aipsTemplatesL10n.hasUnsplashAccessKey));
                    $group.find('.aips-unsplash-missing-key-notice').toggle(!hasKey);
                }
            });
        },

        /**
         * Show the Categories and Tags rows when the selected post type supports
         * those taxonomies, and otherwise a note that none are set.
         */
        toggleTemplatePostTypeFields: function() {
            var postType = $('#template_post_type').val();
            var support = (aipsTemplatesL10n.postTypeTaxonomySupport || {})[postType] || {};

            $('#post_category_row').toggle(!!support.supports_category);
            $('#post_category_unavailable').toggle(!support.supports_category);
            $('#post_tags_row').toggle(!!support.supports_post_tag);
            $('#post_tags_unavailable').toggle(!support.supports_post_tag);
        },

        /**
         * Store the given media attachment IDs in the hidden field and update
         * the preview text.
         *
         * @param {Array<number|string>|string} ids - Attachment IDs to select.
         * @param {jQuery} [$picker] - Scoped picker element, if available.
         */
        setMediaSelection: function(ids, $picker) {
            var parsedIds = [];

            if (Array.isArray(ids)) {
                parsedIds = ids;
            } else if (typeof ids === 'string') {
                parsedIds = ids.split(',').filter(function(id) {
                    return id.trim().length > 0;
                });
            }

            var count = parsedIds.length;
            var text = count ? (count === 1 ? '1 image selected' : count + ' images selected') : 'No images selected.';

            if ($picker && $picker.length) {
                $picker.find('.aips-media-ids-input').val(parsedIds.join(','));
                $picker.find('.aips-media-preview-container').text(text);
            } else {
                $('#featured_image_media_ids').val(parsedIds.join(','));
                $('#featured_image_media_preview, #featured_image_media_ids ~ .aips-media-preview-container').text(text);
            }
        },

        openMediaLibrary: function(e) {
            e.preventDefault();

            if (typeof wp === 'undefined' || !wp.media) {
                AIPS.Utilities.showToast('Media library is not available.', 'warning');
                return;
            }

            var $btn = $(e.currentTarget);
            var $picker = $btn.closest('.aips-media-library-picker');
            if (!$picker.length) {
                $picker = $('#featured_image_media_ids').closest('.aips-media-library-picker');
            }

            var mediaFrame = wp.media({
                title: 'Select Images',
                multiple: true,
                library: { type: 'image' },
                button: { text: 'Use these images' }
            });

            mediaFrame.on('select', function() {
                var selection = mediaFrame.state().get('selection');
                var ids = [];

                selection.each(function(attachment) {
                    ids.push(attachment.id);
                });

                AIPS.setMediaSelection(ids, $picker);
            });

            mediaFrame.open();
        },

        clearMediaSelection: function(e) {
            if (e) {
                e.preventDefault();
            }
            var $btn = e ? $(e.currentTarget) : null;
            var $picker = $btn ? $btn.closest('.aips-media-library-picker') : null;
            if ($picker && $picker.length) {
                AIPS.setMediaSelection([], $picker);
            } else {
                AIPS.setMediaSelection([]);
            }
        },

        addPostImageRow: function(e) {
            e.preventDefault();
            var $btn = $(this);
            var containerSel = $btn.data('container');
            var $container = $(containerSel);
            if (!$container.length) {
                return;
            }

            var maxLimit = parseInt($btn.data('max-limit') || 5, 10);
            var currentCards = $container.find('.aips-post-image-card');
            if (currentCards.length >= maxLimit) {
                AIPS.Utilities.showToast('Maximum of ' + maxLimit + ' post images allowed.', 'warning');
                return;
            }

            var prefix = $btn.data('prefix') || 'post_images';
            if (AIPS.PostImages) {
                AIPS.PostImages.renderCard($container, {}, currentCards.length, prefix);
                AIPS.PostImages.reindexCards($container, prefix);
            }
        },

        removePostImageRow: function(e) {
            e.preventDefault();
            var $card = $(this).closest('.aips-post-image-card');
            var $container = $card.closest('.aips-post-images-list');
            var prefix = $container.data('context') === 'author' ? 'author_post_images' : 'template_post_images';
            $card.remove();
            if (AIPS.PostImages) {
                AIPS.PostImages.reindexCards($container, prefix);
            }
        },

        /**
         * Filter the templates table in real time by the typed search term.
         *
         * Matches against the `.column-name` and `.column-category` cells of
         * each row. Shows a "no results" notice and hides the table when no rows
         * match a non-empty term.
         *
         * Bound to the `keyup` and `search` events on `#aips-template-search`.
         */
        filterTemplates: function() {
            var term = $('#aips-template-search').val().toLowerCase().trim();
            var $rows = $('.aips-templates-list tbody tr');
            var $noResults = $('#aips-template-search-no-results');
            var $table = $('.aips-templates-list table');
            var $clearBtn = $('#aips-template-search-clear');
            var hasVisible = false;

            if (term.length > 0) {
                $clearBtn.show();
            } else {
                $clearBtn.hide();
            }

            $rows.each(function() {
                var $row = $(this);
                var name = $row.find('.column-name').text().toLowerCase();
                var category = $row.find('.column-category').text().toLowerCase();

                if (name.indexOf(term) > -1 || category.indexOf(term) > -1) {
                    $row.show();
                    hasVisible = true;
                } else {
                    $row.hide();
                }
            });

            if (!hasVisible && term.length > 0) {
                $table.hide();
                $noResults.show();
            } else {
                $table.show();
                $noResults.hide();
            }
        },

        /**
         * Clear the template search input and re-run the filter to show all rows.
         *
         * @param {Event} e - Click event from `#aips-template-search-clear` or
         *                    `.aips-clear-search-btn`.
         */
        clearTemplateSearch: function(e) {
            e.preventDefault();
            $('#aips-template-search').val('').trigger('keyup');
        },

        /**
         * Filter the schedules table in real time by the typed search term.
         *
         * Matches against the `.column-template`, `.column-structure`, and
         * `.column-frequency` cells of each row.
         *
         * Bound to the `keyup` and `search` events on `#aips-schedule-search`.
         */
        filterSchedules: function() {
            var term = $('#aips-schedule-search').val().toLowerCase().trim();
            var $rows = $('.aips-schedule-table tbody tr');
            var $noResults = $('#aips-schedule-search-no-results');
            var $table = $('.aips-schedule-table');
            var $clearBtn = $('#aips-schedule-search-clear');
            var hasVisible = false;

            if (term.length > 0) {
                $clearBtn.show();
            } else {
                $clearBtn.hide();
            }

            $rows.each(function() {
                var $row = $(this);
                var template = $row.find('.column-template').text().toLowerCase();
                var structure = $row.find('.column-structure').text().toLowerCase();
                var frequency = $row.find('.column-frequency').text().toLowerCase();

                if (template.indexOf(term) > -1 || structure.indexOf(term) > -1 || frequency.indexOf(term) > -1) {
                    $row.show();
                    hasVisible = true;
                } else {
                    $row.hide();
                }
            });

            if (!hasVisible && term.length > 0) {
                $table.hide();
                $noResults.show();
            } else {
                $table.show();
                $noResults.hide();
            }
        },

        /**
         * Clear the schedule search input and re-run the filter to show all rows.
         *
         * @param {Event} e - Click event from `#aips-schedule-search-clear` or
         *                    `.aips-clear-schedule-search-btn`.
         */
        clearScheduleSearch: function(e) {
            e.preventDefault();
            $('#aips-schedule-search').val('').trigger('keyup');
        },

        /**
         * Filter the voices table in real time by the typed search term.
         *
         * Matches against the `.column-name` cell of each row.
         *
         * Bound to the `keyup` and `search` events on `#aips-voice-search`.
         */
        filterVoices: function() {
            var term = $('#aips-voice-search').val().toLowerCase().trim();
            var $rows = $('.aips-voices-list tbody tr');
            var $noResults = $('#aips-voice-search-no-results');
            var $table = $('.aips-voices-list');
            var $clearBtn = $('#aips-voice-search-clear');
            var hasVisible = false;

            if (term.length > 0) {
                $clearBtn.show();
            } else {
                $clearBtn.hide();
            }

            $rows.each(function() {
                var $row = $(this);
                var name = $row.find('.column-name').text().toLowerCase();

                if (name.indexOf(term) > -1) {
                    $row.show();
                    hasVisible = true;
                } else {
                    $row.hide();
                }
            });

            if (!hasVisible && term.length > 0) {
                $table.hide();
                $noResults.show();
            } else {
                $table.show();
                $noResults.hide();
            }
        },

        /**
         * Clear the voice search input and re-run the filter to show all rows.
         *
         * @param {Event} e - Click event from `#aips-voice-search-clear` or
         *                    `.aips-clear-voice-search-btn`.
         */
        clearVoiceSearch: function(e) {
            e.preventDefault();
            $('#aips-voice-search').val('').trigger('keyup');
        },

        /**
         * Filter the prompt sections table in real time by the typed search term.
         *
         * Matches against the `.column-name`, `.column-key code`, and
         * `.column-description` cells of each row.
         *
         * Bound to the `keyup` and `search` events on `#aips-section-search`.
         */
        filterSections: function() {
            var term = $('#aips-section-search').val().toLowerCase().trim();
            var $rows = $('.aips-sections-list tbody tr');
            var $noResults = $('#aips-section-search-no-results');
            var $table = $('.aips-sections-list');
            var $clearBtn = $('#aips-section-search-clear');
            var hasVisible = false;

            if (term.length > 0) {
                $clearBtn.show();
            } else {
                $clearBtn.hide();
            }

            $rows.each(function() {
                var $row = $(this);
                var name = $row.find('.column-name').text().toLowerCase();
                var key = $row.find('.column-key code').text().toLowerCase();
                var description = $row.find('.column-description').text().toLowerCase();

                if (name.indexOf(term) > -1 || key.indexOf(term) > -1 || description.indexOf(term) > -1) {
                    $row.show();
                    hasVisible = true;
                } else {
                    $row.hide();
                }
            });

            if (!hasVisible && term.length > 0) {
                $table.hide();
                $noResults.show();
            } else {
                $table.show();
                $noResults.hide();
            }
        },

        /**
         * Clear the section search input and re-run the filter to show all rows.
         *
         * @param {Event} e - Click event from `#aips-section-search-clear` or
         *                    `.aips-clear-section-search-btn`.
         */
        clearSectionSearch: function(e) {
            e.preventDefault();
            $('#aips-section-search').val('').trigger('keyup');
        },

        /**
         * Filter the article structures table in real time by the typed search
         * term.
         *
         * Matches against the `.column-name` and `.column-description` cells of
         * each row.
         *
         * Bound to the `keyup` and `search` events on `#aips-structure-search`.
         */
        filterStructures: function() {
            var term = $('#aips-structure-search').val().toLowerCase().trim();
            var $rows = $('.aips-structures-list tbody tr');
            var $noResults = $('#aips-structure-search-no-results');
            var $table = $('.aips-structures-list');
            var $clearBtn = $('#aips-structure-search-clear');
            var hasVisible = false;

            if (term.length > 0) {
                $clearBtn.show();
            } else {
                $clearBtn.hide();
            }

            $rows.each(function() {
                var $row = $(this);
                var name = $row.find('.column-name').text().toLowerCase();
                var description = $row.find('.column-description').text().toLowerCase();

                if (name.indexOf(term) > -1 || description.indexOf(term) > -1) {
                    $row.show();
                    hasVisible = true;
                } else {
                    $row.hide();
                }
            });

            if (!hasVisible && term.length > 0) {
                $table.hide();
                $noResults.show();
            } else {
                $table.show();
                $noResults.hide();
            }
        },

        /**
         * Clear the structure search input and re-run the filter to show all rows.
         *
         * @param {Event} e - Click event from `#aips-structure-search-clear` or
         *                    `.aips-clear-structure-search-btn`.
         */
        clearStructureSearch: function(e) {
            e.preventDefault();
            $('#aips-structure-search').val('').trigger('keyup');
        },

        /**
         * Filter the authors table in real time by the typed search term.
         *
         * Matches against the `.column-name` and `.column-field` cells of each
         * row.
         *
         * Bound to the `keyup` and `search` events on `#aips-author-search`.
         */
        filterAuthors: function() {
            var term = $('#aips-author-search').val().toLowerCase().trim();
            var $rows = $('.aips-authors-table tbody tr');
            var $noResults = $('#aips-author-search-no-results');
            var $table = $('.aips-authors-table');
            var $clearBtn = $('#aips-author-search-clear');
            var hasVisible = false;

            if (term.length > 0) {
                $clearBtn.show();
            } else {
                $clearBtn.hide();
            }

            $rows.each(function() {
                var $row = $(this);
                var name = $row.find('.column-name').text().toLowerCase();
                var field = ($row.data('field-niche') || '').toString().toLowerCase();

                if (name.indexOf(term) > -1 || field.indexOf(term) > -1) {
                    $row.show();
                    hasVisible = true;
                } else {
                    $row.hide();
                }
            });

            if (!hasVisible && term.length > 0) {
                $table.hide();
                $noResults.show();
            } else {
                $table.show();
                $noResults.hide();
            }
        },

        /**
         * Clear the author search input and re-run the filter to show all rows.
         *
         * @param {Event} e - Click event from `#aips-author-search-clear` or
         *                    `.aips-clear-author-search-btn`.
         */
        clearAuthorSearch: function(e) {
            e.preventDefault();
            $('#aips-author-search').val('').trigger('keyup');
        },

        // Article Structures handlers

        /**
         * Reset and open the article structure modal in "Add New" mode.
         *
         * Clears the structure form, empties the hidden ID field, sets the
         * modal title to "Add New Article Structure", and displays the modal.
         *
         * @param {Event} e - Click event from an `.aips-add-structure-btn` element.
         */
        openAddStructureModal: function(e) {
            if (e) {
                e.preventDefault();
            }
            AIPS.bindStructureEvents();
            $('#aips-structure-form')[0].reset();
            $('#structure_id').val('');
            $('#aips-structure-modal').find('.aips-modal-title').text('Add New Article Structure');
            $('#aips-structure-modal').show();
        },

        /**
         * Save the article structure form via AJAX.
         *
         * Sends the `aips_save_structure` AJAX action with all structure form
         * fields. On success, renders the updated row using `AIPS.Templates` and
         * replaces or inserts it in the structures table without a page reload.
         *
         * Bound to the `click` event on `.aips-save-structure`.
         */
        saveStructure: function() {
            var $btn = $(this);

            var data = {
                action: 'aips_save_structure',
                nonce: aipsAjax.nonce,
                structure_id: $('#structure_id').val(),
                name: $('#structure_name').val(),
                description: $('#structure_description').val(),
                prompt_template: $('#prompt_template').val(),
                sections: $('#structure_sections').val() || [],
                is_active: $('#structure_is_active').is(':checked') ? 1 : 0,
            };

            var req = $.post(aipsAjax.ajaxUrl, data, function(response){
                if (response.success) {
                    AIPS.Utilities.showToast(response.data.message || 'Structure saved successfully', 'success');
                    $('#aips-structure-modal').hide();

                    var structure = response.data.structure;
                    if (structure) {
                        var T = AIPS.Templates;
                        var activeBadge = structure.is_active == 1
                            ? '<span class="aips-badge aips-badge-success"><span class="dashicons dashicons-yes-alt"></span> ' + T.escape(aipsAdminL10n.activeLabel) + '</span>'
                            : '<span class="aips-badge aips-badge-neutral"><span class="dashicons dashicons-minus"></span> ' + T.escape(aipsAdminL10n.inactiveLabel) + '</span>';
                        var scheduleUrl = (aipsAjax.schedulePageUrl || '') + '&schedule_structure=' + T.escape(String(structure.id));

                        var rowHtml = T.renderRaw('aips-tmpl-structure-row', {
                            id: T.escape(String(structure.id)),
                            name: T.escape(structure.name || ''),
                            description: T.escape(structure.description || ''),
                            activeBadge: activeBadge,
                            scheduleUrl: scheduleUrl,
                        });

                        var $existingRow = $('tr[data-structure-id="' + parseInt(structure.id, 10) + '"]');
                        if ($existingRow.length) {
                            $existingRow.replaceWith(rowHtml);
                        } else {
                            var $tbody = $('.aips-structures-list tbody');
                            if ($tbody.length) {
                                $tbody.append(rowHtml);
                            }
                        }
                    }
                } else {
                    AIPS.Utilities.showToast(response.data.message || aipsStructuresL10n.saveStructureFailed, 'error');
                }
            }).fail(function(){
                AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
            });

            AIPS.Utilities.withLock($btn, req, {
                loadingText: aipsAdminL10n.saving,
                timeout: 30000
            });
        },

        /**
         * Fetch an article structure's data via AJAX and open the modal in
         * "Edit" mode.
         *
         * Reads the structure ID from the clicked element's `data-id` attribute.
         * Parses the `structure_data` JSON field to populate the prompt template
         * and sections fields.
         *
         * Bound to the `click` event on `.aips-edit-structure`.
         */
        editStructure: function() {
            var id = $(this).data('id');
            $.post(aipsAjax.ajaxUrl, {action: 'aips_get_structure', nonce: aipsAjax.nonce, structure_id: id}, function(response){
                if (response.success) {
                    var s = response.data.structure;
                    var structureData = {};

                    if (s.structure_data) {
                        try {
                            structureData = JSON.parse(s.structure_data) || {};
                        } catch (e) {
                            console.error('Invalid structure_data JSON for structure ID ' + s.id, e);
                            structureData = {};
                        }
                    }

                    $('#structure_id').val(s.id);
                    $('#structure_name').val(s.name);
                    $('#structure_description').val(s.description);
                    $('#prompt_template').val(structureData.prompt_template || '');
                    var sections = structureData.sections || [];
                    $('#structure_sections').val(sections);
                    $('#structure_is_active').prop('checked', s.is_active == 1);
                    $('#aips-structure-modal').find('.aips-modal-title').text('Edit Article Structure');
                    $('#aips-structure-modal').show();
                } else {
                    AIPS.Utilities.showToast(response.data.message || aipsStructuresL10n.loadStructureFailed, 'error');
                }
            }).fail(function(){
                AIPS.Utilities.showToast(aipsAdminL10n.errorOccurred, 'error');
            });
        },

        /**
         * Confirm and permanently delete an article structure via AJAX.
         *
         * Shows a confirmation dialog. On confirmation, sends the
         * `aips_delete_structure` AJAX action and fades out the table row on
         * success.
         *
         * Bound to the `click` event on `.aips-delete-structure`.
         */
        deleteStructure: function() {
            var $el = $(this);
            var id = $el.data('id');
            var $row = $el.closest('tr');
            AIPS.Utilities.confirm(aipsStructuresL10n.deleteStructureConfirm, 'Confirm', [
                { label: aipsAdminL10n.confirmCancelButton || 'Cancel', className: 'aips-btn aips-btn-secondary' },
                { label: aipsAdminL10n.confirmDeleteButton, className: 'aips-btn aips-btn-danger-solid', action: function() {
                    $.post(aipsAjax.ajaxUrl, {action: 'aips_delete_structure', nonce: aipsAjax.nonce, structure_id: id}, function(response){
                        if (response.success) {
                            $row.fadeOut(function(){ $(this).remove(); });
                        } else {
                            AIPS.Utilities.showToast(response.data.message || aipsStructuresL10n.deleteStructureFailed, 'error');
                        }
                    }).fail(function(){ AIPS.Utilities.showToast(aipsAdminL10n.errorOccurred, 'error'); });
                }}
            ]);
        },

        // Prompt Sections handlers

        /**
         * Reset and open the prompt section modal in "Add New" mode.
         *
         * Clears the section form, empties the hidden ID field, sets the modal
         * title to "Add New Prompt Section", and displays the modal.
         *
         * @param {Event} e - Click event from an `.aips-add-section-btn` element.
         */
        openAddSectionModal: function(e) {
            if (e) {
                e.preventDefault();
            }
            AIPS.bindSectionEvents();
            $('#aips-section-form')[0].reset();
            $('#section_id').val('');
            $('#aips-section-modal').find('.aips-modal-title').text('Add New Prompt Section');
            $('#aips-section-modal').show();
        },

        /**
         * Save the prompt section form via AJAX.
         *
         * Sends the `aips_save_prompt_section` AJAX action with all section form
         * fields. On success, renders the updated row using `AIPS.Templates` and
         * replaces or inserts it in the sections table, then refreshes the
         * `#structure_sections` select options — all without a page reload.
         *
         * Bound to the `click` event on `.aips-save-section`.
         */
        saveSection: function() {
            var $btn = $(this);

            var data = {
                action: 'aips_save_prompt_section',
                nonce: aipsAjax.nonce,
                section_id: $('#section_id').val(),
                name: $('#section_name').val(),
                section_key: $('#section_key').val(),
                description: $('#section_description').val(),
                content: $('#section_content').val(),
                is_active: $('#section_is_active').is(':checked') ? 1 : 0
            };

            var req = $.post(aipsAjax.ajaxUrl, data, function(response){
                if (response.success) {
                    AIPS.Utilities.showToast(response.data.message || 'Section saved successfully', 'success');
                    $('#aips-section-modal').hide();

                    var section = response.data.section;
                    if (section) {
                        var T = AIPS.Templates;
                        var activeBadge = section.is_active == 1
                            ? '<span class="aips-badge aips-badge-success"><span class="dashicons dashicons-yes-alt"></span> ' + T.escape(aipsAdminL10n.activeLabel) + '</span>'
                            : '<span class="aips-badge aips-badge-neutral"><span class="dashicons dashicons-minus"></span> ' + T.escape(aipsAdminL10n.inactiveLabel) + '</span>';

                        var rowHtml = T.renderRaw('aips-tmpl-section-row', {
                            id: T.escape(String(section.id)),
                            name: T.escape(section.name || ''),
                            section_key: T.escape(section.section_key || ''),
                            description: T.escape(section.description || ''),
                            activeBadge: activeBadge,
                        });

                        var $existingRow = $('tr[data-section-id="' + parseInt(section.id, 10) + '"]');
                        if ($existingRow.length) {
                            $existingRow.replaceWith(rowHtml);
                        } else {
                            var $tbody = $('.aips-sections-list tbody');
                            if ($tbody.length) {
                                $tbody.append(rowHtml);
                            }
                        }

                        // Refresh the section option in the structure modal's multi-select.
                        var sectionKey = section.section_key || '';
                        var optionHtml = T.renderRaw('aips-tmpl-section-option', {
                            section_key: T.escape(sectionKey),
                            name: T.escape(section.name || ''),
                        });
                        var $select = $('#structure_sections');
                        var $existingOption = $select.find('option[value="' + T.escape(sectionKey) + '"]');
                        if ($existingOption.length) {
                            $existingOption.replaceWith(optionHtml);
                        } else {
                            $select.append(optionHtml);
                        }
                    }
                } else {
                    AIPS.Utilities.showToast(response.data.message || aipsStructuresL10n.saveSectionFailed, 'error');
                }
            }).fail(function(){
                AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
            });

            AIPS.Utilities.withLock($btn, req, {
                loadingText: aipsAdminL10n.saving,
                timeout: 30000
            });
        },

        /**
         * Fetch a prompt section's data via AJAX and open the modal in "Edit"
         * mode.
         *
         * Reads the section ID from the clicked element's `data-id` attribute
         * and populates all section form fields.
         *
         * Bound to the `click` event on `.aips-edit-section`.
         */
        editSection: function() {
            var id = $(this).data('id');
            $.post(aipsAjax.ajaxUrl, {action: 'aips_get_prompt_section', nonce: aipsAjax.nonce, section_id: id}, function(response){
                if (response.success) {
                    var s = response.data.section;
                    $('#section_id').val(s.id);
                    $('#section_name').val(s.name);
                    $('#section_key').val(s.section_key);
                    $('#section_description').val(s.description);
                    $('#section_content').val(s.content);
                    $('#section_is_active').prop('checked', s.is_active == 1);
                    $('#aips-section-modal').find('.aips-modal-title').text('Edit Prompt Section');
                    $('#aips-section-modal').show();
                } else {
                    AIPS.Utilities.showToast(response.data.message || aipsStructuresL10n.loadSectionFailed, 'error');
                }
            }).fail(function(){
                AIPS.Utilities.showToast(aipsAdminL10n.errorOccurred, 'error');
            });
        },

        /**
         * Confirm and permanently delete a prompt section via AJAX.
         *
         * Shows a confirmation dialog. On confirmation, sends the
         * `aips_delete_prompt_section` AJAX action and fades out the table row
         * on success.
         *
         * Bound to the `click` event on `.aips-delete-section`.
         */
        deleteSection: function() {
            var $el = $(this);
            var id = $el.data('id');
            var $row = $el.closest('tr');
            AIPS.Utilities.confirm(aipsStructuresL10n.deleteSectionConfirm, 'Confirm', [
                { label: aipsAdminL10n.confirmCancelButton || 'Cancel', className: 'aips-btn aips-btn-secondary' },
                { label: aipsAdminL10n.confirmDeleteButton, className: 'aips-btn aips-btn-danger-solid', action: function() {
                    $.post(aipsAjax.ajaxUrl, {action: 'aips_delete_prompt_section', nonce: aipsAjax.nonce, section_id: id}, function(response){
                        if (response.success) {
                            $row.fadeOut(function(){ $(this).remove(); });
                        } else {
                            AIPS.Utilities.showToast(response.data.message || aipsStructuresL10n.deleteSectionFailed, 'error');
                        }
                    }).fail(function(){ AIPS.Utilities.showToast(aipsAdminL10n.errorOccurred, 'error'); });
                }}
            ]);
        },

        /**
         * Close the nearest ancestor `.aips-modal` of the clicked element, or
         * hide all open modals if the click did not originate from inside one.
         *
         * Bound to the `click` event on `.aips-modal-close` and called directly
         * by the modal-backdrop and Escape-key handlers.
         */
        closeModal: function() {
            var $target = $(this).closest('.aips-modal');
            if ($target.length) {
                $target.hide();
            } else {
                $('.aips-modal').hide();
            }
        },

        /**
         * Hide the frontmost visible modal, leaving any modal behind it open.
         */
        closeTopModal: function() {
            var top = null;
            var topIndex = -Infinity;

            $('.aips-modal:visible').each(function() {
                var index = parseInt($(this).css('z-index'), 10) || 0;
                // At the same z-index the later element is in front.
                if (index >= topIndex) {
                    top = this;
                    topIndex = index;
                }
            });

            if (top) {
                $(top).hide();
            }
        },

        /**
         * Toggle the row action overflow dropdown menu.
         *
         * @param {Event} e - Click event from `.aips-row-action-overflow-toggle`.
         */
        onRowActionOverflowToggle: function(e) {
            e.preventDefault();
            e.stopPropagation();

            var $toggle = $(this);
            var menuId = $toggle.attr('aria-controls');
            var $menu = menuId ? $('#' + menuId) : $toggle.siblings('.aips-row-action-menu');

            if (!$menu.length) {
                return;
            }

            var isExpanded = $toggle.attr('aria-expanded') === 'true';
            AIPS.closeAllRowActionMenus();

            if (!isExpanded) {
                $toggle.attr('aria-expanded', 'true');
                $menu.prop('hidden', false);
            }
        },

        /**
         * Close all open row action overflow menus.
         */
        closeAllRowActionMenus: function() {
            $('.aips-row-action-overflow-toggle[aria-expanded="true"]').attr('aria-expanded', 'false');
            $('.aips-row-action-menu').prop('hidden', true);
        },

        /**
         * Displays the post-save "Next Steps" panel inside the template wizard.
         *
         * Replaces the hard page reload after a successful template save,
         * keeping the user in-context with actionable next steps.
         *
         * @param {number} templateId - The ID of the just-saved template.
         */
        showPostSaveActions: function(templateId) {
            var $modal = $('#aips-template-modal');
            $modal.find('.aips-wizard-step-content').hide();
            $modal.find('.aips-post-save-step').show();

            $modal.find('.aips-wizard-progress').hide();
            $modal.find('.aips-wizard-footer').hide();

            var scheduleUrl = (typeof aipsAjax !== 'undefined' && aipsAjax.schedulePageUrl)
                ? aipsAjax.schedulePageUrl + '&schedule_template=' + templateId
                : 'admin.php?page=aips-schedule&schedule_template=' + templateId;
            $('#aips-quick-schedule-btn').attr('href', scheduleUrl).data('template-id', templateId);
            $('#aips-quick-run-now-btn').data('template-id', templateId);
        },

        /**
         * Triggers Quick Schedule for the just-saved template from the post-save panel.
         *
         * @param {Event} e - Click event.
         */
        quickSchedule: function(e) {
            // Allow modified clicks (Ctrl/Cmd-click, middle-click) to open in a new tab as usual
            if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) {
                return;
            }
            e.preventDefault();
            var $btn = $(this);
            var templateId = $btn.data('template-id');

            if (!templateId) return;

            // Use the aipsAjax.schedulePageUrl if available or fallback
            var scheduleUrlBase = (typeof aipsAjax !== 'undefined' && aipsAjax.schedulePageUrl)
                ? aipsAjax.schedulePageUrl
                : 'admin.php?page=aips-schedule';

            // Build the URL safely, handling whether scheduleUrlBase already contains a query string
            var url = new URL(scheduleUrlBase, window.location.href);
            url.searchParams.set('schedule_template', templateId);
            url.hash = 'open_schedule_modal';
            window.location.href = url.toString();
        },

        /**
         * Triggers "Run Now" for the just-saved template from the post-save panel.
         *
         * @param {Event} e - Click event.
         */
        quickRunNow: function(e) {
            e.preventDefault();
            var $btn = $(this);
            var templateId = $btn.data('template-id');

            if (!templateId) return;

            AIPS.Utilities.setButtonLoading($btn, '<span class="dashicons dashicons-update aips-spin"></span> ' + aipsAdminL10n.generating, {isHtml: true});

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'aips_run_now',
                    nonce: aipsAjax.nonce,
                    template_id: templateId
                },
                success: function(response) {
                    if (response.success) {
                        $('#aips-template-modal').hide();
                        AIPS.showGeneratedPostsModal(response.data);
                    } else {
                        AIPS.Utilities.showToast(response.data.message, 'error');
                    }
                },
                error: function() {
                    AIPS.Utilities.showToast(aipsAdminL10n.errorTryAgain, 'error');
                },
                complete: function() {
                    AIPS.Utilities.resetButton($btn);
                }
            });
        },

        /**
         * Read the current page's query string.
         *
         * @return {URLSearchParams}
         */
        getQueryParams: function() {
            try {
                return new URLSearchParams(window.location.search);
            } catch (e) {
                return { get: function() { return null; } };
            }
        },

        /**
         * Drop one-shot query parameters from the address bar so a refresh
         * does not repeat the action they triggered.
         *
         * @param {string[]} keys Query parameter names.
         */
        removeQueryParams: function(keys) {
            if (!window.history || !window.history.replaceState) {
                return;
            }
            try {
                var url = new URL(window.location.href);
                keys.forEach(function(key) {
                    url.searchParams.delete(key);
                });
                window.history.replaceState(null, '', url.toString());
            } catch (e) {
                // Leave the address bar alone when the URL API is unavailable.
            }
        },

        /**
         * Open the template editor from a deep link.
         *
         * Campaign pages link to the templates tab with ?action=new to add a
         * template, or ?action=edit&template_id=<id> to edit one.
         */
        initTemplateAutoOpen: function() {
            if (!$('#aips-template-modal').length) {
                return;
            }

            var params = AIPS.getQueryParams();
            var action = params.get('action');
            var templateId = parseInt(params.get('template_id'), 10);

            if ('new' === action) {
                AIPS.openTemplateModal();
            } else if ('edit' === action && templateId > 0) {
                var $trigger = $('.aips-edit-template[data-id="' + templateId + '"]').first();
                if (!$trigger.length) {
                    $trigger = $('<button type="button"></button>').attr('data-id', templateId);
                }
                AIPS.editTemplate.call($trigger[0], { preventDefault: function() {} });
            } else {
                return;
            }

            AIPS.removeQueryParams(['action', 'template_id']);
        },

        /**
         * Auto-opens the schedule wizard with a pre-selected template when
         * the schedule page is loaded with a ?schedule_template= query parameter.
         */
        initScheduleAutoOpen: function() {
            var $wizardModal = $('#aips-schedule-wizard-modal');
            var $legacyModal = $('#aips-schedule-modal');

            // Use wizard modal if available, fall back to legacy modal.
            var $modal = $wizardModal.length ? $wizardModal : $legacyModal;
            if (!$modal.length) return;

            // Prefer preselect from data attribute, then fall back to URL query param.
            var preselectId = $modal.data('preselect-template');
            var preselectStructureId = $modal.data('preselect-structure');

            if (!preselectId && !preselectStructureId) {
                var urlParams = null;

                try {
                    // Use URL API when available (already used elsewhere in this file)
                    // and fall back to URLSearchParams if needed
                    urlParams = new URL(window.location.href).searchParams;
                } catch (e) {
                    try {
                        urlParams = new URLSearchParams(window.location.search);
                    } catch (e2) {
                        urlParams = null;
                    }
                }

                if (urlParams) {
                    if (urlParams.get('schedule_template')) {
                        preselectId = urlParams.get('schedule_template');
                    } else if (urlParams.get('schedule_structure')) {
                        preselectStructureId = urlParams.get('schedule_structure');
                    }
                }
            }

            // Campaign pages link here with ?edit=<schedule id> to edit one of the
            // campaign's schedules, or ?campaign_id=<id> to add a schedule to it.
            var deepLinkParams = AIPS.getQueryParams();
            var editScheduleId = parseInt(deepLinkParams.get('edit'), 10);
            var preselectCampaignIdNum = parseInt(deepLinkParams.get('campaign_id'), 10);

            if (editScheduleId > 0) {
                var $editTrigger = $('tr.aips-unified-row[data-type="template_schedule"][data-id="' + editScheduleId + '"] .aips-edit-schedule').first();
                if ($editTrigger.length) {
                    $editTrigger.trigger('click');
                } else {
                    AIPS.Utilities.showToast(aipsScheduleL10n.scheduleNotFound || 'That schedule is not in this list.', 'warning');
                }
                AIPS.removeQueryParams(['edit']);
                return;
            }

            // Only proceed with a valid positive integer template, structure or campaign ID
            var preselectIdNum = parseInt(preselectId, 10);
            var preselectStructureIdNum = parseInt(preselectStructureId, 10);

            if ((!preselectIdNum || preselectIdNum <= 0) && (!preselectStructureIdNum || preselectStructureIdNum <= 0) && (!preselectCampaignIdNum || preselectCampaignIdNum <= 0)) {
                return;
            }

            if ($wizardModal.length) {
                // Use wizard modal
                var $wizardForm = $('#aips-schedule-wizard-form');
                if (!$wizardForm.length) return;

                $wizardForm[0].reset();
                $('#sw_schedule_id').val('');

                if (preselectIdNum > 0) {
                    $('#sw_schedule_template').val(preselectIdNum);
                }
                if (preselectStructureIdNum > 0) {
                    $('#sw_article_structure_id').val(preselectStructureIdNum);
                }

                $wizardModal.find('#aips-schedule-wizard-modal-title').text(aipsScheduleL10n.addNewSchedule || 'Add New Schedule');
                AIPS.wizardGoToStep(1, $wizardModal);
                $wizardModal.show();
            } else {
                // Fall back to legacy modal
                var $legacyForm = $('#aips-schedule-form');
                if (!$legacyForm.length) return;

                $legacyForm[0].reset();
                subjectPolicy('#schedule_subject_policy', {});
                $('#schedule_id').val('');
                $('#schedule_run_now_after_save').prop('checked', false);
                AIPS.setAdSlotProfileSelect('#schedule_ad_slot_profile_id', 0);
                AIPS.initScheduleBuilder('weekly', null);

                if (preselectIdNum > 0) {
                    $('#schedule_template').val(preselectIdNum);
                }
                if (preselectStructureIdNum > 0) {
                    $('#article_structure_id').val(preselectStructureIdNum);
                }
                if (preselectCampaignIdNum > 0) {
                    $('#schedule_campaign').val(String(preselectCampaignIdNum));
                }

                subjectPolicy('#schedule_subject_policy');
                updateScheduleCampaignRotationGuard();
                updateScheduleCampaignNotice();
                updateScheduleTemplateSnapshot();
                updateScheduleSubjectSummary();
                $legacyModal.data('wizard-mode', 'add');
                $('#aips-schedule-modal').find('.aips-modal-title').text(aipsScheduleL10n.addNewSchedule || 'Add New Schedule');
                AIPS.wizardGoToStep(1, $legacyModal);
                $legacyModal.show();
            }

            // Clean the URL to prevent re-triggering on refresh
            if (window.history && window.history.replaceState) {
                try {
                    var cleanUrlObj = new URL(window.location.href);
                    cleanUrlObj.searchParams.delete('schedule_template');
                    cleanUrlObj.searchParams.delete('schedule_structure');
                    cleanUrlObj.searchParams.delete('campaign_id');
                    cleanUrlObj.hash = '';
                    window.history.replaceState(null, '', cleanUrlObj.toString());
                } catch (e) {
                    // Fallback to regex cleanup if URL API unavailable
                    var cleanUrl = window.location.href.replace(/[?&]schedule_template=[^&]*/, '');
                    cleanUrl = cleanUrl.replace(/[?&]schedule_structure=[^&]*/, '');
                    cleanUrl = cleanUrl.replace(/\?&/, '?');  // Fix orphaned ?& when param was first
                    cleanUrl = cleanUrl.replace(/\?$/, '');
                    cleanUrl = cleanUrl.replace(/#open_schedule_modal$/, '');
                    window.history.replaceState(null, '', cleanUrl);
                }
            }
        },

        // Wizard Navigation Functions

        /**
         * Navigate a wizard modal to a specific step.
         *
         * Scopes all DOM queries to `$modal` so multiple wizard modals on the
         * same page (e.g. Template Wizard and Schedule Wizard) do not interfere
         * with each other. Reads the total number of steps from the modal's
         * `data-wizard-steps` attribute, or counts `.aips-wizard-step-content`
         * elements (excluding the post-save panel). Updates progress indicators,
         * toggles Back/Next buttons, and calls `updateWizardSummary` when
         * advancing to the last step.
         *
         * @param {number}  step   - 1-based step index to navigate to.
         * @param {jQuery}  $modal - The wizard modal element to operate on.
         */
        wizardGoToStep: function(step, $modal) {
            $modal = $modal || AIPS.currentWizardModal;
            if (!$modal || !$modal.length) return;

            var totalSteps = parseInt($modal.data('wizard-steps'), 10) ||
                $modal.find('.aips-wizard-step-content').not('.aips-post-save-step').length;

            // Restore the progress nav and footer in case they were hidden by showPostSaveActions.
            $modal.find('.aips-wizard-progress').show();
            $modal.find('.aips-wizard-footer').show();

            // Hide all steps, then show the target step
            $modal.find('.aips-wizard-step-content').hide();
            $modal.find('.aips-wizard-step-content[data-step="' + step + '"]').show();

            // Update progress indicator
            $modal.find('.aips-wizard-step').removeClass('active completed').each(function() {
                var stepNum = parseInt($(this).data('step'), 10);
                if (stepNum < step) {
                    $(this).addClass('completed');
                } else if (stepNum === step) {
                    $(this).addClass('active');
                }
            });

            // Toggle Back / Next button visibility
            if (step === 1) {
                $modal.find('.aips-wizard-back').hide();
            } else {
                $modal.find('.aips-wizard-back').show();
            }

            if (step === totalSteps) {
                $modal.find('.aips-wizard-next').hide();
                $modal.find('.aips-wizard-save-btn').removeClass('aips-btn-secondary').addClass('aips-btn-primary');
                // Populate the summary step
                AIPS.updateWizardSummary($modal);
            } else {
                $modal.find('.aips-wizard-next').show();
                $modal.find('.aips-wizard-save-btn').removeClass('aips-btn-primary').addClass('aips-btn-secondary');
            }

            // Store the current step on the modal element so each wizard tracks
            // its own state independently.
            $modal.data('current-step', step);
            AIPS.currentWizardModal = $modal;
            AIPS.currentWizardStep = step; // backward-compat alias
        },

        /**
         * Advance the wizard to the next step after validating the current one.
         *
         * Derives the modal context from the clicked element. Calls
         * `validateWizardStep` for the current step and only proceeds if
         * validation passes.
         *
         * @param {Event} e - Click event from an `.aips-wizard-next` element.
         */
        wizardNext: function(e) {
            e.preventDefault();
            var $modal = $(this).closest('.aips-wizard-modal');
            if (!$modal.length) return;
            var currentStep = parseInt($modal.data('current-step'), 10) || 1;
            var totalSteps = parseInt($modal.data('wizard-steps'), 10) ||
                $modal.find('.aips-wizard-step-content').not('.aips-post-save-step').length;

            // Validate current step before proceeding
            if (!AIPS.validateWizardStep(currentStep, $modal)) {
                return;
            }

            if (currentStep < totalSteps) {
                AIPS.wizardGoToStep(currentStep + 1, $modal);
            }
        },

        /**
         * Go back to the previous wizard step.
         *
         * Derives the modal context from the clicked element.
         *
         * @param {Event} e - Click event from an `.aips-wizard-back` element.
         */
        wizardBack: function(e) {
            e.preventDefault();
            var $modal = $(this).closest('.aips-wizard-modal');
            if (!$modal.length) return;
            var currentStep = parseInt($modal.data('current-step'), 10) || 1;

            if (currentStep > 1) {
                AIPS.wizardGoToStep(currentStep - 1, $modal);
            }
        },

        /**
         * Handle clicking directly on a progress indicator step.
         *
         * Allows navigating directly to previous steps, or advancing to future
         * steps provided all intermediate steps pass validation.
         *
         * @param {Event} e - Click event from an `.aips-wizard-step` element.
         */
        wizardStepClick: function(e) {
            e.preventDefault();
            var $modal = $(this).closest('.aips-wizard-modal');
            if (!$modal.length) return;
            var currentStep = parseInt($modal.data('current-step'), 10) || 1;
            var targetStep = parseInt($(this).data('step'), 10);

            if (!targetStep || targetStep === currentStep) {
                return;
            }

            // If going backwards or in edit mode, allow direct jump
            if (targetStep < currentStep || $modal.data('wizard-mode') === 'edit') {
                AIPS.wizardGoToStep(targetStep, $modal);
                return;
            }

            // If going forwards, validate all intermediate steps
            for (var i = currentStep; i < targetStep; i++) {
                if (!AIPS.validateWizardStep(i, $modal)) {
                    // Validation failed on step 'i', so we can't proceed past it.
                    // If we are not already on the step that failed, go to it.
                    if (currentStep !== i) {
                        AIPS.wizardGoToStep(i, $modal);
                    }
                    return;
                }
            }

            // If all validation passed, go to the target step
            AIPS.wizardGoToStep(targetStep, $modal);
        },

        /**
         * Return the first wizard step that contains an unfilled required field,
         * or `null` if all required fields are valid.
         *
         * Selects the appropriate rule set based on the modal's `id`. Used by
         * both `validateWizardStep` (per-step Next-click validation) and the
         * save functions (full pre-save validation across all steps).
         *
         * @param  {jQuery} $modal - The wizard modal element.
         * @return {{ step: number, selector: string, message: string }|null}
         */
        getFirstInvalidStep: function($modal) {
            $modal = $modal || AIPS.currentWizardModal;
            var modalId = $modal ? $modal.attr('id') : '';
            var rules = (modalId === 'aips-schedule-wizard-modal')
                ? SCHEDULE_WIZARD_REQUIRED_FIELDS
                : (modalId === 'aips-schedule-modal'
                    ? [{ step: 1, selector: '#schedule_template', messageKey: 'scheduleTemplateRequired' }]
                    : WIZARD_REQUIRED_FIELDS);
            var L10n = (modalId === 'aips-schedule-wizard-modal' || modalId === 'aips-schedule-modal') ? aipsScheduleL10n : aipsTemplatesL10n;

            for (var i = 0; i < rules.length; i++) {
                var rule = rules[i];
                if (modalId === 'aips-schedule-modal' && rule.selector === '#schedule_template' && $('#schedule_campaign').val() && ($('#rotation_pattern').val() === 'campaign_all' || $('#rotation_pattern').val() === 'campaign_rotate')) {
                    continue;
                }
                var val = $(rule.selector).val();
                if (!String(val === null || val === undefined ? '' : val).trim()) {
                    return { step: rule.step, selector: rule.selector, message: L10n[rule.messageKey] };
                }
            }
            return AIPS.getWizardChoiceError(modalId);
        },

        /**
         * Check the wizard choices that are only required in combination with others.
         *
         * @param  {string} modalId - ID of the wizard modal.
         * @return {{step: number, selector: string, message: string}|null} First problem, or null.
         */
        getWizardChoiceError: function(modalId) {
            if (modalId === 'aips-schedule-modal') {
                return AIPS.getScheduleStartError();
            }
            return modalId === 'aips-template-modal' ? AIPS.getFeaturedImageError() : null;
        },

        /**
         * Check that a featured image source has something to choose an image from.
         *
         * @return {{step: number, selector: string, message: string}|null} Error, or null.
         */
        getFeaturedImageError: function() {
            if (!$('#generate_featured_image').is(':checked')) {
                return null;
            }
            var source = $('#featured_image_source').val();
            if (source === 'unsplash' && !($('#featured_image_unsplash_keywords').val() || '').trim()) {
                return { step: 3, selector: '#featured_image_unsplash_keywords', message: aipsTemplatesL10n.unsplashKeywordsRequired };
            }
            if (source === 'media_library' && !$('#featured_image_media_ids').val()) {
                return { step: 3, selector: '#featured_image_media_select', message: aipsTemplatesL10n.mediaImagesRequired };
            }
            return null;
        },

        /**
         * Validate the required fields for a given wizard step.
         *
         * Selects the appropriate rule set based on the modal's `id`. Steps
         * with no required fields always pass. Shows an error toast and focuses
         * the invalid field when validation fails.
         *
         * @param  {number}  step   - The 1-based wizard step number to validate.
         * @param  {jQuery}  $modal - The wizard modal element.
         * @return {boolean} `true` if validation passes, `false` otherwise.
         */
        validateWizardStep: function(step, $modal) {
            $modal = $modal || AIPS.currentWizardModal;
            var modalId = $modal ? $modal.attr('id') : '';
            var rules = (modalId === 'aips-schedule-wizard-modal')
                ? SCHEDULE_WIZARD_REQUIRED_FIELDS
                : (modalId === 'aips-schedule-modal'
                    ? [{ step: 1, selector: '#schedule_template', messageKey: 'scheduleTemplateRequired' }]
                    : WIZARD_REQUIRED_FIELDS);
            var L10n = (modalId === 'aips-schedule-wizard-modal' || modalId === 'aips-schedule-modal') ? aipsScheduleL10n : aipsTemplatesL10n;

            for (var i = 0; i < rules.length; i++) {
                var rule = rules[i];
                if (modalId === 'aips-schedule-modal' && rule.selector === '#schedule_template' && $('#schedule_campaign').val() && ($('#rotation_pattern').val() === 'campaign_all' || $('#rotation_pattern').val() === 'campaign_rotate')) {
                    continue;
                }
                var val = $(rule.selector).val();
                if (rule.step === step && !String(val === null || val === undefined ? '' : val).trim()) {
                    AIPS.Utilities.showToast(L10n[rule.messageKey], 'error');
                    $(rule.selector).focus();
                    return false;
                }
            }

            var choiceError = AIPS.getWizardChoiceError(modalId);
            if (choiceError && choiceError.step === step) {
                AIPS.Utilities.showToast(choiceError.message, 'error');
                $(choiceError.selector).focus();
                return false;
            }
            return true;
        },

        /**
         * Populate the final summary step of the active wizard.
         *
         * Dispatches to the appropriate summary renderer based on the modal's
         * `id`; the template wizard and schedule wizard have different fields.
         *
         * @param {jQuery} $modal - The wizard modal element.
         */
        updateWizardSummary: function($modal) {
            $modal = $modal || AIPS.currentWizardModal;
            if (!$modal || !$modal.length) return;

            if ($modal.attr('id') === 'aips-schedule-wizard-modal') {
                AIPS.updateScheduleWizardSummary($modal);
            } else if ($modal.attr('id') === 'aips-schedule-modal') {
                updateScheduleModalSummary();
            } else {
                AIPS.updateTemplateWizardSummary($modal);
            }
        },

        /**
         * Populate the template wizard's final summary step with form values.
         *
         * Reads template name, description, title prompt, content prompt, voice,
         * post quantity, and featured-image settings, then updates the
         * corresponding `#summary_*` elements.
         *
         * @param {jQuery} $modal - The template wizard modal element.
         */
        updateTemplateWizardSummary: function($modal) {
            $modal = $modal || AIPS.currentWizardModal;

            $modal.find('#summary_name').text($('#template_name').val() || '-');
            $modal.find('#summary_description').text($('#template_description').val() || '-');

            var titlePrompt = $('#title_prompt').val();
            $modal.find('#summary_title_prompt').text(titlePrompt || aipsTemplatesL10n.autoGenerateFromContent);

            var contentPrompt = $('#prompt_template').val();
            if (contentPrompt.length > 100) {
                contentPrompt = contentPrompt.substring(0, 100) + '...';
            }
            $modal.find('#summary_content_prompt').text(contentPrompt || '-');

            var voiceText = $('#voice_id option:selected').text();
            $modal.find('#summary_voice').text(voiceText || aipsAdminL10n.noneOption);

            $modal.find('#summary_quantity').text($('#post_quantity').val() || '1');

            var featuredImage = $('#generate_featured_image').is(':checked');
            if (featuredImage) {
                var source = $('#featured_image_source option:selected').text();
                $modal.find('#summary_featured_image').text(aipsTemplatesL10n.featuredImageYes.replace('%s', source));
            } else {
                $modal.find('#summary_featured_image').text(aipsTemplatesL10n.featuredImageNo);
            }

            var generateSlug = $('#generate_slug').is(':checked');
            if (generateSlug) {
                var slugPrompt = $('#slug_prompt').val();
                $modal.find('#summary_generate_slug').text(slugPrompt ? (aipsTemplatesL10n.slugYesCustom || 'Yes (Custom Prompt)') : (aipsTemplatesL10n.slugYesStandard || 'Yes (SEO Standard)'));
            } else {
                $modal.find('#summary_generate_slug').text(aipsTemplatesL10n.slugNo || 'No');
            }
        },

        /**
         * Populate the schedule wizard's Review step with the current form values.
         *
         * Reads all schedule wizard fields and updates the corresponding
         * `#sw_summary_*` elements in the Review step.
         *
         * @param {jQuery} $modal - The schedule wizard modal element.
         */
        updateScheduleWizardSummary: function($modal) {
            $modal = $modal || AIPS.currentWizardModal;

            var title = $('#sw_schedule_title').val();
            var templateText = $('#sw_schedule_template option:selected').text();
            var topic = $('#sw_schedule_topic').val();
            var frequencyText = $('#sw_schedule_frequency option:selected').text();
            var startTime = $('#sw_schedule_start_time').val();
            var structureText = $('#sw_article_structure_id option:selected').text();
            var rotationText = $('#sw_rotation_pattern option:selected').text();
            var isActive = $('#sw_schedule_is_active').is(':checked');

            $modal.find('#sw_summary_title').text(title || '(' + (aipsScheduleL10n.noTitle || 'No title') + ')');
            $modal.find('#sw_summary_template').text(templateText || '-');
            $modal.find('#sw_summary_topic').text(topic || aipsScheduleL10n.noneOption || '-');
            $modal.find('#sw_summary_frequency').text(frequencyText || '-');
            $modal.find('#sw_summary_start_time').text(startTime || aipsScheduleL10n.startNow || 'Now');
            $modal.find('#sw_summary_structure').text(structureText || aipsScheduleL10n.useDefault || 'Use Default');
            $modal.find('#sw_summary_rotation').text(rotationText || aipsScheduleL10n.noneOption || '-');
            $modal.find('#sw_summary_active').text(isActive ? (aipsScheduleL10n.yes || 'Yes') : (aipsScheduleL10n.no || 'No'));
        },

        // AI Variables feature methods

        /**
         * Perform an initial scan of all `.aips-ai-var-input` fields and
         * populate the AI variables panel.
         *
         * Called on modal open and whenever the template form is loaded with
         * existing data so the panel reflects the current state immediately.
         */
        initAIVariablesScanner: function() {
            // Initial scan when modal opens or form loads
            if ($('.aips-ai-var-input').length) {
                AIPS.scanAllAIVariables();
            }
        },

        /**
         * Scan all `.aips-ai-var-input` fields, collect unique AI variable names,
         * and update the AI variables panel.
         *
         * Deduplicates variable names across all inputs before passing the list
         * to `updateAIVariablesPanel`.
         */
        scanAllAIVariables: function() {
            var allVariables = [];
            $('.aips-ai-var-input').each(function() {
                var text = $(this).val() || '';
                var vars = AIPS.extractAIVariables(text);
                vars.forEach(function(v) {
                    if (allVariables.indexOf(v) === -1) {
                        allVariables.push(v);
                    }
                });
            });
            AIPS.updateAIVariablesPanel(allVariables);
        },

        /**
         * Extract custom `{{variable}}` tokens from a text string.
         *
         * Matches all `{{...}}` patterns, trims whitespace from each name, and
         * skips names that appear in the `SYSTEM_VARIABLES` list or have already
         * been collected. Returns a deduplicated array of unique variable names.
         *
         * @param  {string}          text - The text to scan for variable tokens.
         * @return {Array<string>}        Array of unique custom variable names.
         */
        extractAIVariables: function(text) {
            var variables = [];
            var regex = /\{\{([^}]+)\}\}/g;
            var match;

            while ((match = regex.exec(text)) !== null) {
                var varName = match[1].trim();
                // Exclude system variables
                if (SYSTEM_VARIABLES.indexOf(varName) === -1 && variables.indexOf(varName) === -1) {
                    variables.push(varName);
                }
            }

            return variables;
        },

        /**
         * Render clickable `{{variable}}` tag chips in the AI variables panel.
         *
         * Hides the panel when `variables` is empty; otherwise builds an HTML
         * string of `.aips-ai-var-tag` spans with `data-variable` attributes and
         * injects it into `#aips-ai-variables-list`, then shows the panel.
         *
         * @param {Array<string>} variables - List of variable names to display.
         */
        updateAIVariablesPanel: function(variables) {
            var $panel = $('.aips-ai-variables-panel');
            var $list = $('#aips-ai-variables-list');

            if (variables.length === 0) {
                $panel.hide();
                return;
            }

            // Build the variable tags
            var html = '';
            variables.forEach(function(varName) {
                html += '<span class="aips-ai-var-tag" data-variable="{{' + AIPS.Utilities.escapeAttribute(varName) + '}}" title="' + aipsTemplatesL10n.clickToCopy + '">';
                html += '<span class="dashicons dashicons-tag"></span>';
                html += '{{' + AIPS.Utilities.escapeHtml(varName) + '}}';
                html += '</span>';
            });

            $list.html(html);
            $panel.show();
        },

        /**
         * Fetch a fully rendered preview of the current template's prompts and
         * display them in the collapsible preview drawer.
         *
         * Expands the drawer if it is currently collapsed, shows a loading
         * indicator, then sends the `aips_preview_template_prompts` AJAX action
         * with the current form values. On success, populates the content, title,
         * excerpt, and (optionally) image prompt sections along with voice and
         * structure metadata.
         *
         * @param {Event} e - Click event from an `.aips-preview-prompts` element.
         */
        previewPrompts: function(e) {
            e.preventDefault();

            var $drawer = $('#aips-preview-drawer');
            var $content = $drawer.find('.aips-preview-drawer-content');
            var $loading = $drawer.find('.aips-preview-loading');
            var $error = $drawer.find('.aips-preview-error');
            var $sections = $drawer.find('.aips-preview-sections');

            // Expand drawer if collapsed
            if (!$drawer.hasClass('expanded')) {
                AIPS.togglePreviewDrawer.call($drawer.find('.aips-preview-drawer-handle'));
            }

            // Show loading state
            $content.show();
            $loading.show();
            $error.hide();
            $sections.hide();

            // Gather form data
            var formData = {
                action: 'aips_preview_template_prompts',
                nonce: aipsAjax.nonce,
                prompt_template: $('#prompt_template').val(),
                title_prompt: $('#title_prompt').val(),
					subject_prompt: $('#subject_prompt').val(),
					subject_policy: subjectPolicy('#template_subject_policy'),
                voice_id: parseInt($('#voice_id').val()) || 0,
                article_structure_id: parseInt($('#article_structure_id').val()) || 0,
                image_prompt: $('#image_prompt').val(),
                generate_featured_image: $('#generate_featured_image').is(':checked') ? 1 : 0,
                featured_image_source: $('#featured_image_source').val(),
                include_sources: $('#include_sources').is(':checked') ? 1 : 0,
                content_sections: AIPS.collectContentSections(),
                source_group_ids: AIPS.getTemplateSourceGroupIds()
            };

            $.ajax({
                url: aipsAjax.ajaxUrl,
                type: 'POST',
                data: formData,
                success: function(response) {
                    $loading.hide();

                    if (response.success) {
                        var prompts = response.data.prompts;
                        var metadata = response.data.metadata;

                        // Update metadata section
                        if (metadata.voice) {
                            $('#aips-preview-voice').show().find('.aips-preview-voice-name').text(metadata.voice);
                        } else {
                            $('#aips-preview-voice').hide();
                        }

                        if (metadata.article_structure) {
                            $('#aips-preview-structure').show().find('.aips-preview-structure-name').text(metadata.article_structure);
                        } else {
                            $('#aips-preview-structure').hide();
                        }

                        $('.aips-preview-sample-topic').text(metadata.sample_topic || aipsTemplatesL10n.exampleTopic);

                        // Update prompt sections
                        $('#aips-preview-content-prompt').text(prompts.content || '-');
                        $('#aips-preview-title-prompt').text(prompts.title || '-');
                        $('#aips-preview-excerpt-prompt').text(prompts.excerpt || '-');

                        if (prompts.image) {
                            $('#aips-preview-image-section').show();
                            $('#aips-preview-image-prompt').text(prompts.image);
                        } else {
                            $('#aips-preview-image-section').hide();
                        }

                        $sections.show();
                    } else {
                        var errorMsg = response.data.message || aipsTemplatesL10n.failedToGeneratePreview;
                        $error.text(errorMsg).show();
                    }
                },
                error: function() {
                    $loading.hide();
                    $error.text(aipsTemplatesL10n.previewNetworkError).show();
                }
            });
        },

        /**
         * Toggle the prompt preview drawer open or closed.
         *
         * Adds/removes the `.expanded` class on `#aips-preview-drawer` and
         * slides the `.aips-preview-drawer-content` panel accordingly.
         *
         * @param {Event} [e] - Click event from `.aips-preview-drawer-handle`
         *                      (optional when called programmatically).
         */
        togglePreviewDrawer: function(e) {
            if (e) {
                e.preventDefault();
            }

            var $drawer = $('#aips-preview-drawer');
            var $content = $drawer.find('.aips-preview-drawer-content');

            if ($drawer.hasClass('expanded')) {
                $drawer.removeClass('expanded');
                $content.slideUp(300);
            } else {
                $drawer.addClass('expanded');
                $content.slideDown(300);
            }
        },

        /**
         * Copy the `{{variable}}` token stored in a clicked `.aips-ai-var-tag`'s
         * `data-variable` attribute to the clipboard.
         *
         * Briefly applies the `.aips-ai-var-copied` CSS class to provide visual
         * feedback. Falls back to `document.execCommand('copy')` when the
         * Clipboard API is unavailable.
         *
         * @param {Event} e - Click event from an `.aips-ai-var-tag` element.
         */
        copyAIVariable: function(e) {
            e.preventDefault();
            var $tag = $(this);
            var variable = $tag.data('variable');

            if (!variable) return;

            // Use the existing copy functionality
            var showSuccess = function() {
                $tag.addClass('aips-ai-var-copied');
                setTimeout(function() {
                    $tag.removeClass('aips-ai-var-copied');
                }, 1500);
            };

            // Fallback for older browsers
            if (!navigator.clipboard) {
                var textArea = document.createElement('textarea');
                textArea.value = variable;
                document.body.appendChild(textArea);
                textArea.select();
                try {
                    document.execCommand('copy');
                    showSuccess();
                } catch (err) {
                    console.error('Fallback: Unable to copy', err);
                }
                document.body.removeChild(textArea);
                return;
            }

            navigator.clipboard.writeText(variable).then(function() {
                showSuccess();
            }, function(err) {
                console.error('Could not copy text: ', err);
            });
        },

        /**
         * Toggle expandable row details drawer in list tables.
         *
         * @param {Event} e - Click event from `.aips-row-expand-toggle`.
         */
        onRowExpandToggle: function(e) {
            e.preventDefault();
            e.stopPropagation();
            var $btn = $(this);
            var isExpanded = $btn.attr('aria-expanded') === 'true';
            var targetId = $btn.attr('aria-controls');
            var $detailsRow = targetId ? $('#' + targetId) : $btn.closest('tr').next('.aips-row-details');
            var $icon = $btn.find('.dashicons');

            if (isExpanded) {
                $btn.attr('aria-expanded', 'false');
                $btn.attr('title', (window.aipsAdminL10n && aipsAdminL10n.expandDetails) || 'Expand details');
                $icon.removeClass('dashicons-arrow-down-alt2').addClass('dashicons-arrow-right-alt2');
                $detailsRow.prop('hidden', true).removeClass('is-expanded');
            } else {
                $btn.attr('aria-expanded', 'true');
                $btn.attr('title', (window.aipsAdminL10n && aipsAdminL10n.collapseDetails) || 'Collapse details');
                $icon.removeClass('dashicons-arrow-right-alt2').addClass('dashicons-arrow-down-alt2');
                $detailsRow.prop('hidden', false).addClass('is-expanded');
                // Lets page modules lazily fill the details row (e.g. AIPS.SchedulesTable).
                $detailsRow.trigger('aips:row-expanded');
            }
            // Plugin-specific class: WordPress core reserves `tr.is-expanded` for its
            // responsive column toggle (.toggle-row), so it must not be reused here.
            $btn.closest('tr').toggleClass('aips-row-open', !isExpanded);
        },

        /**
         * Initialize List Table filter persistence and responsive enhancements.
         */
        initListTables: function() {
            var persistEnabled = typeof aipsAdminL10n !== 'undefined' && aipsAdminL10n.persistTableFilters;

            $('.aips-list-table-wrap').each(function() {
                var $wrap = $(this);
                var tableId = $wrap.data('table-id') || 'default';
                var storageKey = 'aips_table_filters_' + tableId;
                var $form = $wrap.find('form');

                if (!persistEnabled || !$wrap.data('persist-filters')) {
                    return;
                }

                // Check if current URL already has search or filter query params
                var urlParams = new URLSearchParams(window.location.search);
                var hasExplicitFilters = false;
                var filterParamKeys = ['s', 'author_status', 'schedule_type', 'topic_status', 'campaign_id', 'post_status', 'offer_id'];

                for (var i = 0; i < filterParamKeys.length; i++) {
                    if (urlParams.get(filterParamKeys[i])) {
                        hasExplicitFilters = true;
                        break;
                    }
                }

                if (hasExplicitFilters) {
                    var currentFilters = {};
                    for (var j = 0; j < filterParamKeys.length; j++) {
                        var k = filterParamKeys[j];
                        var val = urlParams.get(k);
                        if (val) {
                            currentFilters[k] = val;
                        }
                    }
                    try {
                        localStorage.setItem(storageKey, JSON.stringify(currentFilters));
                    } catch (err) {}
                }

                // Saved filters are available on demand. A route with no filter
                // parameters is an intentional view, including All Schedules.
                if (!hasExplicitFilters) {
                    try {
                        var savedFilters = JSON.parse(localStorage.getItem(storageKey) || 'null');
                        var validSavedFilters = savedFilters && typeof savedFilters === 'object' &&
                            filterParamKeys.some(function(key) { return !!savedFilters[key]; });
                        if (validSavedFilters) {
                            var restoreButton = document.createElement('button');
                            restoreButton.type = 'button';
                            restoreButton.className = 'aips-btn aips-btn-sm aips-btn-secondary aips-restore-table-filters';
                            restoreButton.textContent = aipsAdminL10n.restoreTableFilters || 'Restore saved filters';
                            $wrap.prepend(restoreButton);
                        }
                    } catch (err) {}
                }

                $wrap.on('click', '.aips-restore-table-filters', function() {
                    try {
                        var savedFilters = JSON.parse(localStorage.getItem(storageKey) || 'null');
                        if (!savedFilters || typeof savedFilters !== 'object') {
                            return;
                        }
                        var url = new URL(window.location.href);
                        url.searchParams.delete('paged');
                        filterParamKeys.forEach(function(key) {
                            url.searchParams.delete(key);
                            if (savedFilters[key]) {
                                url.searchParams.set(key, savedFilters[key]);
                            }
                        });
                        window.location.href = url.toString();
                    } catch (err) {}
                });

                // Save on search/filter submit
                $form.on('submit', function() {
                    var submittedFilters = {};
                    var sVal = $form.find('input[type="search"]').val();
                    if (sVal) {
                        submittedFilters['s'] = sVal;
                    }
                    $form.find('select').each(function() {
                        var $select = $(this);
                        var name = $select.attr('name');
                        var val = $select.val();
                        // Bulk-action selects are one-off commands, not filters; never persist them.
                        if (name === 'action' || name === 'action2') {
                            return;
                        }
                        if (name && val && val !== '-1' && val !== 'all') {
                            submittedFilters[name] = val;
                        }
                    });
                    try {
                        localStorage.setItem(storageKey, JSON.stringify(submittedFilters));
                    } catch (err) {}
                });

                // Clear filters
                $wrap.on('click', '.aips-clear-filters, a.aips-filter-reset', function() {
                    try {
                        localStorage.removeItem(storageKey);
                    } catch (err) {}
                });
            });
        }
    });

    AIPS.PostImages = {
        renderCard: function($container, item, index, prefix) {
            item = item || {};
            prefix = prefix || ($container.data('context') === 'author' ? 'author_post_images' : 'template_post_images');

            var placement = item.placement || 'auto';
            var source = item.source || 'ai_prompt';
            var mediaIds = item.media_ids || '';

            var mediaCount = 0;
            if (mediaIds) {
                mediaCount = String(mediaIds).split(',').filter(function(x) { return x.trim().length > 0; }).length;
            }

            var html = AIPS.Templates.render('aips-tmpl-post-image-card', {
                index: index,
                displayIndex: index + 1,
                id: item.id || '',
                prefix: prefix,
                idPrefix: prefix + '_' + index,
                prompt: item.image_prompt || '',
                unsplashKeywords: item.unsplash_keywords || '',
                mediaIds: mediaIds,
                mediaPreviewText: mediaCount > 0 ? (mediaCount === 1 ? '1 image selected' : mediaCount + ' images selected') : 'No images selected.',
                aiDisplay: source === 'ai_prompt' ? '' : 'display: none;',
                unsplashDisplay: source === 'unsplash' ? '' : 'display: none;',
                mediaDisplay: source === 'media_library' ? '' : 'display: none;',
                selectedPlacementAuto: placement === 'auto' ? 'selected' : '',
                selectedPlacement1: placement === 'after_section_1' ? 'selected' : '',
                selectedPlacement2: placement === 'after_section_2' ? 'selected' : '',
                selectedPlacement3: placement === 'after_section_3' ? 'selected' : '',
                selectedPlacement4: placement === 'after_section_4' ? 'selected' : '',
                selectedPlacement5: placement === 'after_section_5' ? 'selected' : '',
                selectedSourceAi: source === 'ai_prompt' ? 'selected' : '',
                selectedSourceUnsplash: source === 'unsplash' ? 'selected' : '',
                selectedSourceMedia: source === 'media_library' ? 'selected' : ''
            });

            if (!html) {
                return;
            }

            var $card = $(html);
            $container.append($card);
            $container.find('.aips-post-images-empty-state').hide();

            // A source disabled in Settings has no option, so sync panels to what the select shows.
            AIPS.toggleFeaturedImageSourceFields($card.find('.aips-image-settings-group'));
        },

        reindexCards: function($container, prefix) {
            prefix = prefix || ($container.data('context') === 'author' ? 'author_post_images' : 'template_post_images');
            var $cards = $container.find('.aips-post-image-card');
            if ($cards.length === 0) {
                $container.find('.aips-post-images-empty-state').show();
                return;
            }
            $container.find('.aips-post-images-empty-state').hide();

            $cards.each(function(newIndex) {
                var $card = $(this);
                var displayIndex = newIndex + 1;
                var idPrefix = prefix + '_' + newIndex;

                $card.attr('data-index', newIndex);
                $card.find('.aips-post-image-index-display').text(displayIndex);
                $card.find('.aips-post-image-order-input').val(displayIndex);

                $card.find('input, select, textarea').each(function() {
                    var name = $(this).attr('name');
                    if (name) {
                        var updatedName = name.replace(new RegExp('^' + prefix + '\\[\\d+\\]'), prefix + '[' + newIndex + ']');
                        $(this).attr('name', updatedName);
                    }
                });

                $card.find('.aips-image-settings-group').attr('data-id-prefix', idPrefix);
            });
        },

        collectImages: function($container) {
            var images = [];
            $container.find('.aips-post-image-card').each(function(i) {
                var $card = $(this);
                images.push({
                    id: $card.find('.aips-post-image-id-input').val() || 0,
                    image_order: i + 1,
                    placement: $card.find('.aips-image-placement-select').val() || 'auto',
                    source: $card.find('.aips-image-source-select').val() || 'ai_prompt',
                    image_prompt: $card.find('.aips-image-prompt-textarea').val() || '',
                    unsplash_keywords: $card.find('.aips-unsplash-keywords-input').val() || '',
                    media_ids: $card.find('.aips-media-ids-input').val() || ''
                });
            });
            return images;
        }
    };

    $(document).ready(function() {
        AIPS.init();
        // Load voices on template page load
        if ($('#voice_search').length) {
            AIPS.searchVoices.call($('#voice_search'));
        }

        // Templates page: #prompt_template only exists in the content-template
        // wizard form, so its presence is used to feature-detect this page
        // (admin.js is loaded globally across admin pages).
        if (typeof AIPS.AIAssistance !== 'undefined' && $('#prompt_template').length) {
            AIPS.AIAssistance.init({ formContext: 'templates' });
        }
    });

})(jQuery);

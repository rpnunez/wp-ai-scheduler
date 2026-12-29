/**
 * Regression tests for AIPS.Settings in assets/js/admin-settings.js.
 *
 * Run: node --test ai-post-scheduler/tests/js/admin-settings.test.js
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const settingsPath = path.resolve(__dirname, '../../assets/js/admin-settings.js');
const settingsSource = fs.readFileSync(settingsPath, 'utf8');

/**
 * Create a lightweight DOM + jQuery test harness capable of executing admin-settings.js.
 */
function createSettingsHarness(options) {
	const opts = options || {};
	const nodes = [];
	const boundEvents = [];
	const historyCalls = [];
	const timers = [];
	let confirmResult = opts.confirmResult !== undefined ? opts.confirmResult : true;
	let postResponse = opts.postResponse || { success: false };

	function createNode(tag, spec) {
		const cfg = spec || {};
		const node = {
			__isNode: true,
			tag: String(tag || 'div').toLowerCase(),
			tagName: String(tag || 'div').toUpperCase(),
			id: cfg.id || '',
			classes: new Set(cfg.classes || []),
			attrs: Object.assign({}, cfg.attrs || {}),
			props: Object.assign({}, cfg.props || {}),
			value: cfg.value !== undefined ? String(cfg.value) : '',
			defaultValue: cfg.defaultValue !== undefined ? String(cfg.defaultValue) : (cfg.value !== undefined ? String(cfg.value) : ''),
			checked: !!cfg.checked,
			defaultChecked: cfg.defaultChecked !== undefined ? !!cfg.defaultChecked : !!cfg.checked,
			selected: !!cfg.selected,
			defaultSelected: cfg.defaultSelected !== undefined ? !!cfg.defaultSelected : !!cfg.selected,
			textContent: cfg.text !== undefined ? String(cfg.text) : '',
			visible: cfg.visible !== undefined ? !!cfg.visible : true,
			dataStore: Object.assign({}, cfg.data || {}),
			children: [],
			parent: null,
			offsetWidth: 1,
			scrollIntoViewCalls: [],
			scrollIntoView(arg) {
				this.scrollIntoViewCalls.push(arg);
			},
			focusCalled: false,
			focus() {
				this.focusCalled = true;
			},
			get options() {
				return this.children.filter(function(child) {
					return child.tag === 'option';
				});
			}
		};
		nodes.push(node);
		return node;
	}

	function appendChild(parent, child) {
		child.parent = parent;
		parent.children.push(child);
		return child;
	}

	function walk(node, visit) {
		visit(node);
		node.children.forEach(function(child) {
			walk(child, visit);
		});
	}

	function matchesSimple(node, token) {
		if (!token) {
			return false;
		}
		if (token.charAt(0) === '#') {
			return node.id === token.slice(1);
		}
		if (token.charAt(0) === '.') {
			return node.classes.has(token.slice(1));
		}
		if (token === ':input[name]') {
			return node.attrs.name !== undefined;
		}
		if (token === ':visible') {
			return !!node.visible;
		}
		const attrMatch = token.match(/^\[([\w-]+)(?:="([^"]*)")?\]$/);
		if (attrMatch) {
			const attrName = attrMatch[1];
			let actual;
			if (attrName === 'id') {
				actual = node.id || node.attrs.id;
			} else if (attrName === 'value') {
				actual = node.attrs.value !== undefined ? node.attrs.value : node.value;
			} else {
				actual = node.attrs[attrName];
			}
			if (attrMatch[2] === undefined) {
				return actual !== undefined;
			}
			return String(actual || '') === attrMatch[2];
		}
		return node.tag === token.toLowerCase();
	}

	function matchesCompound(node, selector) {
		const trimmed = selector.trim();
		if (!trimmed) {
			return false;
		}
		if (trimmed.indexOf(' ') !== -1) {
			const parts = trimmed.split(/\s+/);
			const last = parts[parts.length - 1];
			if (!matchesCompound(node, last)) {
				return false;
			}
			let cur = node.parent;
			let idx = parts.length - 2;
			while (cur && idx >= 0) {
				if (matchesCompound(cur, parts[idx])) {
					idx--;
				}
				cur = cur.parent;
			}
			return idx < 0;
		}
		const tokens = trimmed.match(/\[[^\]]+\]|:[A-Za-z0-9_-]+(?:\[[^\]]+\])?|[#.]?[A-Za-z0-9_-]+/g) || [];
		return tokens.length > 0 && tokens.every(function(tok) {
			return matchesSimple(node, tok);
		});
	}

	function matchesSelectorList(node, selector) {
		return String(selector).split(',').some(function(part) {
			return matchesCompound(node, part);
		});
	}

	function queryAll(selector, rootNodes) {
		const found = [];
		const roots = rootNodes || nodes.filter(function(n) { return !n.parent; });
		roots.forEach(function(root) {
			walk(root, function(node) {
				if (matchesSelectorList(node, selector) && found.indexOf(node) === -1) {
					found.push(node);
				}
			});
		});
		return found;
	}

	function wrap(input) {
		let items = [];
		if (Array.isArray(input)) {
			items = input.slice();
		} else if (input && input.__jq) {
			return input;
		} else if (input && input.__isNode) {
			items = [input];
		} else if (input === documentObj || input === windowObj) {
			items = [input];
		} else if (typeof input === 'string') {
			const trimmed = input.trim();
			if (trimmed.charAt(0) === '<') {
				const tagMatch = trimmed.match(/^<([a-zA-Z0-9_-]+)/);
				items = [createNode(tagMatch ? tagMatch[1] : 'div')];
			} else {
				items = queryAll(trimmed);
			}
		}

		const jq = {
			__jq: true,
			get length() {
				return items.length;
			},
			get(idx) {
				return items[idx];
			},
			first() {
				return wrap(items.length ? [items[0]] : []);
			},
			eq(idx) {
				return wrap(items[idx] ? [items[idx]] : []);
			},
			each(fn) {
				items.forEach(function(el, i) {
					fn.call(el, i, el);
				});
				return jq;
			},
			filter(selectorOrFn) {
				if (typeof selectorOrFn === 'function') {
					return wrap(items.filter(function(el, i) {
						return selectorOrFn.call(el, i, el);
					}));
				}
				return wrap(items.filter(function(el) {
					return el.__isNode && matchesSelectorList(el, selectorOrFn);
				}));
			},
			not(selectorOrJq) {
				const excluded = (selectorOrJq && selectorOrJq.__jq)
					? selectorOrJq._items()
					: null;
				return wrap(items.filter(function(el) {
					if (excluded) {
						return excluded.indexOf(el) === -1;
					}
					return el.__isNode && !matchesSelectorList(el, selectorOrJq);
				}));
			},
			find(selector) {
				const found = [];
				items.forEach(function(el) {
					if (!el.__isNode) {
						return;
					}
					el.children.forEach(function(child) {
						walk(child, function(desc) {
							if (matchesSelectorList(desc, selector) && found.indexOf(desc) === -1) {
								found.push(desc);
							}
						});
					});
				});
				return wrap(found);
			},
			siblings(selector) {
				const found = [];
				items.forEach(function(el) {
					if (!el.parent) {
						return;
					}
					el.parent.children.forEach(function(sib) {
						if (sib !== el && (!selector || matchesSelectorList(sib, selector)) && found.indexOf(sib) === -1) {
							found.push(sib);
						}
					});
				});
				return wrap(found);
			},
			closest(selector) {
				const found = [];
				items.forEach(function(el) {
					let cur = el;
					while (cur && cur.__isNode) {
						if (matchesSelectorList(cur, selector)) {
							if (found.indexOf(cur) === -1) {
								found.push(cur);
							}
							break;
						}
						cur = cur.parent;
					}
				});
				return wrap(found);
			},
			on(events, selectorOrHandler, maybeHandler) {
				const selector = typeof selectorOrHandler === 'string' ? selectorOrHandler : null;
				const handler = typeof selectorOrHandler === 'function' ? selectorOrHandler : maybeHandler;
				items.forEach(function(target) {
					boundEvents.push({
						target: target,
						targetId: target.id || (target === documentObj ? 'document' : (target === windowObj ? 'window' : 'node')),
						events: events,
						selector: selector,
						handler: handler
					});
				});
				return jq;
			},
			ready() {
				return jq;
			},
			addClass(cls) {
				items.forEach(function(el) {
					String(cls).split(/\s+/).filter(Boolean).forEach(function(c) { el.classes.add(c); });
				});
				return jq;
			},
			removeClass(cls) {
				items.forEach(function(el) {
					String(cls).split(/\s+/).filter(Boolean).forEach(function(c) { el.classes.delete(c); });
				});
				return jq;
			},
			toggleClass(cls, state) {
				items.forEach(function(el) {
					const on = state === undefined ? !el.classes.has(cls) : !!state;
					if (on) { el.classes.add(cls); } else { el.classes.delete(cls); }
				});
				return jq;
			},
			hasClass(cls) {
				return items.some(function(el) {
					return el.__isNode && el.classes.has(cls);
				});
			},
			attr(name, val) {
				if (arguments.length === 1) {
					if (!items[0] || !items[0].__isNode) {
						return undefined;
					}
					return name === 'id' ? (items[0].id || items[0].attrs.id) : items[0].attrs[name];
				}
				items.forEach(function(el) {
					if (el.__isNode) {
						if (name === 'id') {
							el.id = String(val);
						} else {
							el.attrs[name] = String(val);
						}
					}
				});
				return jq;
			},
			removeAttr(name) {
				items.forEach(function(el) {
					if (el.__isNode) {
						delete el.attrs[name];
					}
				});
				return jq;
			},
			prop(name, val) {
				if (arguments.length === 1) {
					return items[0] ? items[0][name] : undefined;
				}
				items.forEach(function(el) {
					el[name] = val;
					if (name === 'selected' && val && el.parent && el.parent.tag === 'select') {
						el.parent.value = el.value;
					}
				});
				return jq;
			},
			data(key, val) {
				if (arguments.length === 1) {
					if (!items[0] || !items[0].__isNode) {
						return undefined;
					}
					if (key in items[0].dataStore) {
						return items[0].dataStore[key];
					}
					return items[0].attrs['data-' + key];
				}
				items.forEach(function(el) {
					el.dataStore[key] = val;
				});
				return jq;
			},
			val(value) {
				if (arguments.length === 0) {
					return items[0] ? items[0].value : undefined;
				}
				const next = value === undefined || value === null ? '' : String(value);
				items.forEach(function(el) {
					el.value = next;
					if (el.tag === 'select') {
						el.options.forEach(function(opt) {
							opt.selected = (opt.value === next);
						});
					}
				});
				return jq;
			},
			text(val) {
				if (arguments.length === 0) {
					return items.map(function(el) { return el.textContent; }).join('');
				}
				items.forEach(function(el) {
					el.textContent = String(val);
				});
				return jq;
			},
			show() {
				items.forEach(function(el) { el.visible = true; });
				return jq;
			},
			hide() {
				items.forEach(function(el) { el.visible = false; });
				return jq;
			},
			toggle(show) {
				items.forEach(function(el) { el.visible = !!show; });
				return jq;
			},
			is(selector) {
				if (selector === ':hidden') {
					return items.some(function(el) { return !el.visible; });
				}
				if (selector === ':visible') {
					return items.some(function(el) { return !!el.visible; });
				}
				return items.some(function(el) { return el.__isNode && matchesSelectorList(el, selector); });
			},
			empty() {
				items.forEach(function(el) { el.children = []; });
				return jq;
			},
			append(childOrJq) {
				const toAppend = childOrJq && childOrJq.__jq ? childOrJq._items() : [childOrJq];
				items.forEach(function(parent) {
					toAppend.forEach(function(child) {
						if (child && child.__isNode) {
							appendChild(parent, child);
						}
					});
				});
				return jq;
			},
			clone() {
				return wrap(items.map(function(el) {
					return createNode(el.tag, {
						id: el.id,
						classes: Array.from(el.classes),
						attrs: Object.assign({}, el.attrs),
						value: el.value,
						text: el.textContent,
						selected: el.selected,
						visible: el.visible
					});
				}));
			},
			trigger() {
				return jq;
			},
			focus() {
				if (items[0] && typeof items[0].focus === 'function') {
					items[0].focus();
				}
				return jq;
			},
			_items() {
				return items;
			}
		};

		return jq;
	}

	function $(target) {
		return wrap(target);
	}

	$.each = function(obj, cb) {
		if (Array.isArray(obj)) {
			obj.forEach(function(val, idx) { cb(idx, val); });
		} else if (obj && typeof obj === 'object') {
			Object.keys(obj).forEach(function(key) { cb(key, obj[key]); });
		}
	};

	$.post = function() {
		const deferred = {
			done(cb) {
				this._done = cb;
				return this;
			},
			fail(cb) {
				this._fail = cb;
				return this;
			},
			always(cb) {
				if (this._done) {
					this._done(postResponse);
				}
				if (cb) {
					cb();
				}
				return this;
			}
		};
		return deferred;
	};

	const windowObj = {
		AIPS: {
			syncPageHeaderFromRailCalls: [],
			syncDocumentTitleFromRailCalls: [],
			syncPageHeaderFromRail($link) {
				this.syncPageHeaderFromRailCalls.push($link);
			},
			syncDocumentTitleFromRail($link, tabId) {
				this.syncDocumentTitleFromRailCalls.push({ $link, tabId });
			}
		},
		aipsSettingsL10n: {
			unsavedTabSwitch: 'Unsaved changes confirm?'
		},
		aipsAjax: {
			ajaxUrl: 'https://example.test/wp-admin/admin-ajax.php',
			nonce: 'nonce-123'
		},
		ajaxurl: 'https://example.test/wp-admin/admin-ajax.php',
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=aips-settings&tab=settings-general#stale',
			hash: ''
		},
		history: {
			replaceState(state, title, url) {
				historyCalls.push(url);
				windowObj.location.href = url;
			}
		},
		confirm() {
			return confirmResult;
		}
	};

	const documentObj = { __isDoc: true };
	windowObj.jQuery = $;

	const context = {
		window: windowObj,
		document: documentObj,
		aipsAjax: windowObj.aipsAjax,
		ajaxurl: windowObj.ajaxurl,
		jQuery: $,
		$: $,
		URL: URL,
		URLSearchParams: URLSearchParams,
		setTimeout(fn, delay) {
			timers.push({ fn: fn, delay: delay });
			return timers.length;
		}
	};

	vm.runInNewContext(settingsSource, context, { filename: settingsPath });

	return {
		AIPS: windowObj.AIPS,
		Settings: windowObj.AIPS.Settings,
		$: $,
		createNode: createNode,
		appendChild: appendChild,
		boundEvents: boundEvents,
		historyCalls: historyCalls,
		timers: timers,
		window: windowObj,
		document: documentObj,
		setConfirmResult(val) { confirmResult = !!val; },
		setPostResponse(resp) { postResponse = resp; }
	};
}

test('normalizeTabId resolves ai-models, models, monetization, affiliate, and canonical keys', function() {
	const harness = createSettingsHarness();
	const normalize = harness.Settings.normalizeTabId.bind(harness.Settings);

	assert.equal(normalize('ai-models'), 'settings-ai-models');
	assert.equal(normalize('models'), 'settings-ai-models');
	assert.equal(normalize('monetization'), 'settings-monetization');
	assert.equal(normalize('affiliate'), 'settings-monetization');
	assert.equal(normalize('settings-ai-models'), 'settings-ai-models');
	assert.equal(normalize('settings-general'), 'settings-general');
});

test('onTabSwitch is absent and bindEvents scopes tab click guard to #aips-settings-tab-nav', function() {
	assert.doesNotMatch(settingsSource, /onTabSwitch|aips:tabSwitch\.aipsSettings/);

	const harness = createSettingsHarness();
	harness.createNode('nav', { id: 'aips-settings-tab-nav' });
	assert.equal(typeof harness.Settings.onTabSwitch, 'undefined');

	assert.doesNotThrow(function() {
		harness.Settings.bindEvents();
	});

	const tabBindings = harness.boundEvents.filter(function(entry) {
		return entry.events.indexOf('click.aipsSettingsTab') !== -1;
	});
	assert.equal(tabBindings.length, 1);
	assert.equal(tabBindings[0].targetId, '#aips-settings-tab-nav'.slice(1) ? 'aips-settings-tab-nav' : '');
	assert.equal(tabBindings[0].selector, '.aips-rail-item, .aips-tab-link');

	const docTabBindings = harness.boundEvents.filter(function(entry) {
		return entry.target === harness.document && entry.events.indexOf('click.aipsSettingsTab') !== -1;
	});
	assert.equal(docTabBindings.length, 0);
});

test('onSearchResultClick switches #<tabId>-tab, toggles hidden/aria-hidden, preserves .aips-dep-hidden, and highlights row', function() {
	const harness = createSettingsHarness();
	const nav = harness.createNode('nav', { id: 'aips-settings-tab-nav' });
	const generalLink = harness.createNode('a', {
		classes: ['aips-rail-item', 'active'],
		attrs: { 'data-tab': 'settings-general', 'aria-selected': 'true', 'aria-current': 'page' }
	});
	const modelsLink = harness.createNode('a', {
		classes: ['aips-rail-item'],
		attrs: { 'data-tab': 'settings-ai-models', 'aria-selected': 'false' }
	});
	harness.appendChild(nav, generalLink);
	harness.appendChild(nav, modelsLink);

	const form = harness.createNode('form', { id: 'aips-settings-form' });
	const activeTabInput = harness.createNode('input', {
		id: 'aips_active_tab',
		attrs: { type: 'hidden', name: 'aips_active_tab' },
		value: 'settings-general'
	});
	const generalPanel = harness.createNode('div', {
		id: 'settings-general-tab',
		classes: ['aips-tab-content', 'active'],
		attrs: { 'data-tab-key': 'settings-general', 'aria-hidden': 'false' },
		visible: true
	});
	const modelsPanel = harness.createNode('div', {
		id: 'settings-ai-models-tab',
		classes: ['aips-tab-content'],
		attrs: { 'data-tab-key': 'settings-ai-models', 'aria-hidden': 'true', hidden: 'hidden' },
		visible: false
	});
	const normalRow = harness.createNode('tr', { visible: true });
	const depHiddenRow = harness.createNode('tr', { classes: ['aips-dep-hidden'], visible: false });
	harness.appendChild(modelsPanel, normalRow);
	harness.appendChild(modelsPanel, depHiddenRow);
	harness.appendChild(form, activeTabInput);
	harness.appendChild(form, generalPanel);
	harness.appendChild(form, modelsPanel);

	// 1. Dirty prompt cancellation must keep existing tab and dirty flag intact.
	harness.Settings.setDirty(true);
	harness.setConfirmResult(false);
	const cancelBtn = harness.createNode('button', {
		data: {
			searchItem: { tabKey: 'ai-models', $row: harness.$(normalRow) }
		}
	});
	harness.Settings.onSearchResultClick({ preventDefault() {}, currentTarget: cancelBtn });
	assert.equal(activeTabInput.value, 'settings-general');
	assert.equal(generalPanel.classes.has('active'), true);
	assert.equal(modelsPanel.classes.has('active'), false);
	assert.equal(harness.Settings.isDirty, true);

	// 2. Confirmed switch activates target panel and preserves .aips-dep-hidden visibility.
	harness.Settings.setDirty(false);
	const depBtn = harness.createNode('button', {
		data: {
			searchItem: { tabKey: 'ai-models', $row: harness.$(depHiddenRow) }
		}
	});
	harness.Settings.onSearchResultClick({ preventDefault() {}, currentTarget: depBtn });

	assert.equal(generalPanel.classes.has('active'), false);
	assert.equal(generalPanel.attrs['aria-hidden'], 'true');
	assert.equal(generalPanel.attrs.hidden, 'hidden');
	assert.equal(generalPanel.visible, false);

	assert.equal(modelsPanel.classes.has('active'), true);
	assert.equal(modelsPanel.attrs['aria-hidden'], 'false');
	assert.equal(modelsPanel.attrs.hidden, undefined);
	assert.equal(modelsPanel.visible, true);

	assert.equal(activeTabInput.value, 'settings-ai-models');
	assert.equal(generalLink.classes.has('active'), false);
	assert.equal(modelsLink.classes.has('active'), true);
	assert.equal(modelsLink.attrs['aria-current'], 'page');
	assert.equal(harness.historyCalls.length, 1);
	assert.equal(new URL(harness.historyCalls[0]).searchParams.get('tab'), 'settings-ai-models');
	assert.equal(new URL(harness.historyCalls[0]).hash, '');

	assert.equal(depHiddenRow.visible, false, '.aips-dep-hidden row must stay hidden across cross-tab jump.');
	assert.equal(harness.timers.length, 1);
	harness.timers[0].fn();
	assert.equal(depHiddenRow.classes.has('aips-setting-highlight'), true);
});

test('resetTabInputs syncs model selectors, custom inputs, switch aria-checked, slider labels, and dependencies', function() {
	const harness = createSettingsHarness();
	let evalCount = 0;
	let authorCount = 0;
	harness.Settings.evaluateDependencies = function() { evalCount++; };
	harness.Settings.updateAuthorApprovalFields = function() { authorCount++; };

	const tab = harness.createNode('div', { id: 'settings-ai-models-tab', classes: ['aips-tab-content', 'active'] });

	// Switch control
	const switchWrap = harness.createNode('label', { classes: ['aips-switch'] });
	const switchInput = harness.createNode('input', {
		attrs: { type: 'checkbox', role: 'switch', name: 'aips_enable_retry', 'aria-checked': 'false' },
		checked: false,
		defaultChecked: true
	});
	switchInput.type = 'checkbox';
	harness.appendChild(switchWrap, switchInput);
	harness.appendChild(tab, switchWrap);

	// Slider control
	const sliderWrap = harness.createNode('div');
	const sliderInput = harness.createNode('input', {
		classes: ['aips-slider-input'],
		attrs: { type: 'range', name: 'aips_ai_temperature' },
		value: '1.4',
		defaultValue: '0.7'
	});
	const sliderLabel = harness.createNode('span', { classes: ['aips-slider-value'], text: '1.4' });
	harness.appendChild(sliderWrap, sliderInput);
	harness.appendChild(sliderWrap, sliderLabel);
	harness.appendChild(tab, sliderWrap);

	// Known model restored -> select switches back from __custom__ to known option and hides input.
	const knownSelect = harness.createNode('select', {
		classes: ['aips-model-select'],
		attrs: { 'data-aips-model-target': 'aips_ai_model_text' },
		value: '__custom__'
	});
	harness.appendChild(knownSelect, harness.createNode('option', { value: '' }));
	harness.appendChild(knownSelect, harness.createNode('option', { value: 'gpt-4o' }));
	harness.appendChild(knownSelect, harness.createNode('option', { value: '__custom__', selected: true }));
	const knownInput = harness.createNode('input', {
		id: 'aips_ai_model_text',
		classes: ['aips-model-custom-input'],
		attrs: { type: 'text', name: 'aips_ai_model_text' },
		value: 'my-temp-model',
		defaultValue: 'gpt-4o',
		visible: true
	});
	harness.appendChild(tab, knownSelect);
	harness.appendChild(tab, knownInput);

	// Custom model restored -> select switches to __custom__ and reveals input.
	const customSelect = harness.createNode('select', {
		classes: ['aips-model-select'],
		attrs: { 'data-aips-model-target': 'aips_ai_model_json' },
		value: ''
	});
	harness.appendChild(customSelect, harness.createNode('option', { value: '', selected: true }));
	harness.appendChild(customSelect, harness.createNode('option', { value: 'gpt-4o' }));
	harness.appendChild(customSelect, harness.createNode('option', { value: '__custom__' }));
	const customInput = harness.createNode('input', {
		id: 'aips_ai_model_json',
		classes: ['aips-model-custom-input'],
		attrs: { type: 'text', name: 'aips_ai_model_json' },
		value: '',
		defaultValue: 'custom-json-model',
		visible: false
	});
	harness.appendChild(tab, customSelect);
	harness.appendChild(tab, customInput);

	harness.Settings.resetTabInputs(harness.$(tab));

	assert.equal(switchInput.checked, true);
	assert.equal(switchInput.attrs['aria-checked'], 'true');
	assert.equal(sliderInput.value, '0.7');
	assert.equal(sliderLabel.textContent, '0.7');
	assert.equal(knownInput.value, 'gpt-4o');
	assert.equal(knownSelect.value, 'gpt-4o');
	assert.equal(knownInput.visible, false);
	assert.equal(customInput.value, 'custom-json-model');
	assert.equal(customSelect.value, '__custom__');
	assert.equal(customInput.visible, true);
	assert.equal(evalCount, 1);
	assert.equal(authorCount, 1);
});

test('onRefreshAiModels isolates per-connector selects via data-connector-id while preserving legacy optgroups', function() {
	const harness = createSettingsHarness();
	const td = harness.createNode('td');
	const btn = harness.createNode('button', { id: 'aips-refresh-ai-models' });
	const spinner = harness.createNode('span', { classes: ['spinner'] });
	const resultSpan = harness.createNode('span', { id: 'aips-refresh-models-result' });
	harness.appendChild(td, btn);
	harness.appendChild(td, spinner);
	harness.appendChild(td, resultSpan);

	// Per-connector select (Anthropic only)
	const anthropicSelect = harness.createNode('select', {
		classes: ['aips-model-select'],
		attrs: {
			'data-aips-model-target': 'aips_connector_model_anthropic_text',
			'data-connector-id': 'anthropic',
			'data-model-type': 'text'
		}
	});
	harness.appendChild(anthropicSelect, harness.createNode('option', { value: '', text: 'Use this connector’s default' }));
	harness.appendChild(anthropicSelect, harness.createNode('option', { value: '__custom__', text: 'Custom model ID…' }));
	const anthropicInput = harness.createNode('input', {
		id: 'aips_connector_model_anthropic_text',
		attrs: { type: 'text', name: 'aips_wp_ai_connector_models[anthropic][text]' },
		value: 'claude-sonnet-4-20250514',
		visible: true
	});

	// Legacy shared select (no data-connector-id)
	const legacySelect = harness.createNode('select', {
		classes: ['aips-model-select'],
		attrs: {
			'data-aips-model-target': 'aips_ai_model_text',
			'data-model-type': 'text'
		}
	});
	harness.appendChild(legacySelect, harness.createNode('option', { value: '', text: 'Use connector default' }));
	harness.appendChild(legacySelect, harness.createNode('option', { value: '__custom__', text: 'Custom model ID…' }));
	const legacyInput = harness.createNode('input', {
		id: 'aips_ai_model_text',
		attrs: { type: 'text', name: 'aips_ai_model_text' },
		value: 'custom-unlisted-model',
		visible: false
	});

	harness.setPostResponse({
		success: true,
		data: {
			message: 'Refreshed.',
			groups: {
				text: {
					openai: {
						label: 'OpenAI',
						models: { 'gpt-4o': 'GPT-4o' }
					}
				}
			},
			connectorGroups: {
				text: {
					anthropic: {
						label: 'Anthropic',
						models: { 'claude-sonnet-4-20250514': 'Claude Sonnet 4' }
					},
					openai: {
						label: 'OpenAI',
						models: { 'gpt-4o': 'GPT-4o' }
					}
				}
			}
		}
	});

	harness.Settings.onRefreshAiModels({ preventDefault() {}, currentTarget: btn });

	// Per-connector select must contain flat options only for anthropic (no optgroups, no openai models).
	const anthropicOptgroups = anthropicSelect.children.filter(function(c) { return c.tag === 'optgroup'; });
	const anthropicValues = anthropicSelect.options.map(function(o) { return o.value; });
	assert.equal(anthropicOptgroups.length, 0);
	assert.deepEqual(anthropicValues, ['', 'claude-sonnet-4-20250514', '__custom__']);
	assert.equal(anthropicSelect.value, 'claude-sonnet-4-20250514');
	assert.equal(anthropicInput.visible, false);

	// Legacy select uses groups (allowed connectors) with optgroups and keeps custom fallback visible.
	const legacyOptgroups = legacySelect.children.filter(function(c) { return c.tag === 'optgroup'; });
	assert.equal(legacyOptgroups.length, 1);
	assert.equal(legacyOptgroups[0].attrs['data-connector-id'], 'openai');
	assert.equal(legacySelect.value, '__custom__');
	assert.equal(legacyInput.value, 'custom-unlisted-model');
	assert.equal(legacyInput.visible, true);
});

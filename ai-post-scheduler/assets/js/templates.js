/**
 * AIPS HTML Templates Engine
 *
 * Thin shim over WordPress core's `wp.template` (Underscore micro-templating,
 * bundled via the `wp-util` script handle) that preserves the existing
 * `AIPS.Templates` call signature used across the admin scripts.
 *
 * Template sources, in lookup order:
 *   1. Templates registered in JS with `AIPS.Templates.register(id, html)`.
 *   2. `<script type="text/html" id="...">` elements on the page, by the full
 *      legacy ID (`aips-tmpl-silo-card`) or the native `wp.template`
 *      convention (`silo-card` resolves `#tmpl-silo-card`).
 *
 * Syntax:
 *   - Native `wp.template` syntax is recommended for new and migrated
 *     templates: `{{ data.title }}` (HTML-escaped), `{{{ data.rowsHtml }}}`
 *     (raw, trusted HTML only) and `<# ... #>` blocks for logic such as
 *     `<# if ( data.url ) { #>` or `<# _.each( data.items, function( item ) { #>`.
 *   - Legacy bare tokens (`{{variable}}`, no spaces, no dotted path) keep
 *     working: `render()` escapes them and `renderRaw()` does not.
 *
 * Errors in a template are logged to the console with the template ID and the
 * call returns an empty string, so one broken template cannot break the page.
 * If Underscore is missing (templates.js enqueued without `wp-util`), the
 * shim falls back to the legacy token engine and logs a single warning.
 *
 * Usage:
 *   // In a PHP template:
 *   <script type="text/html" id="aips-tmpl-my-card">
 *     <div class="aips-my-card">
 *       <h4>{{ data.name }}</h4>
 *       <# if ( data.description ) { #><p>{{ data.description }}</p><# } #>
 *     </div>
 *   </script>
 *
 *   // In JS:
 *   var html = AIPS.Templates.render('aips-tmpl-my-card', { name: 'Alex', description: 'Bio...' });
 *   $('#container').html(html);
 *
 * See docs/JS_TEMPLATES.md for the full authoring guide.
 *
 * @since 1.7.2
 */
(function ($) {
	'use strict';

	window.AIPS = window.AIPS || {};
	var AIPS = window.AIPS;

	/**
	 * Template sources registered from JS via AIPS.Templates.register(),
	 * keyed by template ID.
	 *
	 * @type {Object<string, string>}
	 */
	var _registered = {};

	/**
	 * Compiled-template caches, keyed by the ID passed to render()/renderRaw().
	 * Escaped and raw variants are cached separately because the legacy
	 * bare-token rewrite differs between the two (see transformLegacyTokens).
	 *
	 * @type {Object<string, Function>}
	 */
	var _compiledEscaped = {};
	var _compiledRaw = {};

	/**
	 * Whether the "Underscore missing" warning has already been logged.
	 *
	 * @type {boolean}
	 */
	var _warnedNoUnderscore = false;

	/**
	 * Settings `wp.template` compiles with. Used when `wp.template` itself is
	 * not on the page (for example in unit tests).
	 *
	 * @type {Object}
	 */
	var WP_TEMPLATE_SETTINGS = {
		evaluate: /<#([\s\S]+?)#>/g,
		interpolate: /\{\{\{([\s\S]+?)\}\}\}/g,
		escape: /\{\{([^\{][\s\S]+?)\}\}/g,
		variable: 'data'
	};

	/**
	 * Log a template problem to the console, if one is available.
	 *
	 * @param {string} level   - 'error' or 'warn'.
	 * @param {string} message - What went wrong.
	 * @param {*}      [error] - The caught error, if any.
	 * @return {void}
	 */
	function log(level, message, error) {
		if (window.console && typeof window.console[level] === 'function') {
			if (error !== undefined) {
				window.console[level]('AIPS.Templates: ' + message, error);
			} else {
				window.console[level]('AIPS.Templates: ' + message);
			}
		}
	}

	/**
	 * Resolve the DOM element ID backing a given template ID, supporting
	 * both the legacy (full ID) and native wp.template (`tmpl-{id}`)
	 * conventions.
	 *
	 * @param {string} id - The template ID as passed by the caller.
	 * @return {string|null} The actual DOM element ID, or null if not found.
	 */
	function resolveElementId(id) {
		if (document.getElementById(id)) {
			return id;
		}

		if (document.getElementById('tmpl-' + id)) {
			return 'tmpl-' + id;
		}

		return null;
	}

	/**
	 * Get the raw source for a template: a JS-registered template first,
	 * then a `<script type="text/html">` element on the page.
	 *
	 * @param {string} id - The template ID.
	 * @return {string|null} The template source, or null if not found.
	 */
	function getSource(id) {
		if (Object.prototype.hasOwnProperty.call(_registered, id)) {
			return _registered[id];
		}

		var elementId = resolveElementId(id);
		return elementId ? document.getElementById(elementId).innerHTML : null;
	}

	/**
	 * Rewrite legacy bare `{{key}}` tokens (no whitespace, no dotted path —
	 * the only form the old regex-based engine ever supported) into
	 * `wp.template`-compatible references against the `data` object.
	 *
	 * Native tokens (`{{{ ... }}}`, `{{ data.x }}`, `<# ... #>`) never match
	 * the bare-token pattern and pass through unchanged.
	 *
	 * @param {string}  source  - The raw template HTML.
	 * @param {boolean} rawMode - When true, bare tokens are rewritten to the
	 *                            unescaped `{{{ }}}` form (renderRaw());
	 *                            otherwise to the auto-escaped `{{ }}` form.
	 * @return {string} The rewritten template source.
	 */
	function transformLegacyTokens(source, rawMode) {
		return source.replace(/\{\{\{(\w+)\}\}\}|\{\{(\w+)\}\}/g, function (match, tripleKey, doubleKey) {
			if (tripleKey !== undefined) {
				return '{{{ data.' + tripleKey + ' }}}';
			}

			return rawMode ? '{{{ data.' + doubleKey + ' }}}' : '{{ data.' + doubleKey + ' }}';
		});
	}

	/**
	 * Legacy token engine, used only when Underscore is not loaded. Supports
	 * bare `{{key}}` tokens only, exactly like the pre-wp.template engine.
	 *
	 * @param {string}  source  - The raw template HTML.
	 * @param {boolean} rawMode - Whether to skip HTML-escaping.
	 * @return {Function} A `function(data)` returning rendered HTML.
	 */
	function compileLegacy(source, rawMode) {
		return function (data) {
			return source.replace(/\{\{(\w+)\}\}/g, function (match, key) {
				if (!Object.prototype.hasOwnProperty.call(data, key) || data[key] === null || data[key] === undefined) {
					return '';
				}

				return rawMode ? String(data[key]) : AIPS.Templates.escape(data[key]);
			});
		};
	}

	/**
	 * Get (and cache) a compiled template function for the given template
	 * ID, compiled with the same evaluate/escape/interpolate settings
	 * `wp.template` itself uses.
	 *
	 * @param {string}  id      - The template ID.
	 * @param {boolean} rawMode - Whether bare legacy tokens should render raw.
	 * @return {Function|null} A `function(data)` returning rendered HTML, or null.
	 */
	function getCompiled(id, rawMode) {
		var cache = rawMode ? _compiledRaw : _compiledEscaped;

		if (Object.prototype.hasOwnProperty.call(cache, id)) {
			return cache[id];
		}

		var source = getSource(id);
		if (source === null) {
			return null;
		}

		if (!window._ || typeof window._.template !== 'function') {
			if (!_warnedNoUnderscore) {
				_warnedNoUnderscore = true;
				log('warn', 'Underscore is not loaded (enqueue templates.js with the "wp-util" dependency). Falling back to legacy {{token}} rendering.');
			}

			cache[id] = compileLegacy(source, rawMode);
			return cache[id];
		}

		var options = (window.wp && window.wp.template && window.wp.template.options) || WP_TEMPLATE_SETTINGS;

		try {
			cache[id] = window._.template(transformLegacyTokens(source, rawMode), options);
		} catch (e) {
			log('error', 'could not compile template "' + id + '".', e);
			cache[id] = null;
		}

		return cache[id];
	}

	/**
	 * Compile (if needed) and render a template.
	 *
	 * @param {string}  id      - The template ID.
	 * @param {Object}  data    - Values for the template.
	 * @param {boolean} rawMode - Whether bare legacy tokens should render raw.
	 * @return {string} The rendered HTML, or an empty string on failure.
	 */
	function renderTemplate(id, data, rawMode) {
		var compiled = getCompiled(id, rawMode);
		if (!compiled) {
			return '';
		}

		try {
			return compiled(data || {});
		} catch (e) {
			log('error', 'could not render template "' + id + '".', e);
			return '';
		}
	}

	/**
	 * @namespace AIPS.Templates
	 */
	AIPS.Templates = {

		/**
		 * Retrieve the raw source for a template: a registered template, or
		 * the HTML of a `<script type="text/html">` element found by its
		 * legacy full ID or native `tmpl-{id}` ID.
		 *
		 * @param {string} id - The template ID.
		 * @return {string} The raw template string, or an empty string if not found.
		 */
		get: function (id) {
			var source = getSource(id);
			return source === null ? '' : source;
		},

		/**
		 * Render a template, auto-escaping legacy bare `{{key}}` tokens and
		 * honoring native `wp.template` escape/raw/evaluate syntax.
		 *
		 * @param {string} id   - The template ID to render.
		 * @param {Object} data - Key-value map used to populate the template.
		 * @return {string} The rendered HTML string.
		 */
		render: function (id, data) {
			return renderTemplate(id, data, false);
		},

		/**
		 * Render a template without HTML-escaping legacy bare `{{key}}`
		 * tokens. Native `{{ }}` and `{{{ }}}` tokens behave the same in both
		 * methods, so new templates should use render() and mark the few raw
		 * values with `{{{ data.x }}}` in the template itself.
		 *
		 * Use this variant only when values are already safe HTML (e.g. trusted
		 * server-rendered markup or output from `render()` itself).
		 *
		 * @param {string} id   - The template ID to render.
		 * @param {Object} data - Key-value map used to populate the template.
		 * @return {string} The rendered HTML string.
		 */
		renderRaw: function (id, data) {
			return renderTemplate(id, data, true);
		},

		/**
		 * Whether a template with this ID exists on the page or has been registered.
		 *
		 * @param {string} id - The template ID.
		 * @return {boolean}
		 */
		has: function (id) {
			return getSource(id) !== null;
		},

		/**
		 * Register a template string under the given ID, so render()/renderRaw()
		 * can use it even when no matching <script type="text/html"> element
		 * exists on the current page. A registered template takes precedence
		 * over a page element with the same ID; registering again replaces it.
		 *
		 * Use this for a shared JS module (not tied to one admin page) that needs
		 * a built-in fallback template, instead of hand-concatenating HTML.
		 *
		 * @param {string} id   - The template ID to register (same namespace as DOM template IDs).
		 * @param {string} html - The raw template HTML (legacy or native syntax).
		 * @return {string} The registered HTML, for convenience.
		 */
		register: function (id, html) {
			_registered[id] = String(html);
			delete _compiledEscaped[id];
			delete _compiledRaw[id];
			return _registered[id];
		},

		/**
		 * HTML-escape a string so it is safe to insert into the DOM.
		 *
		 * @param {string} str - The raw string to escape.
		 * @return {string} The escaped string.
		 */
		escape: function (str) {
			return String(str)
				.replace(/&/g, '&amp;')
				.replace(/</g, '&lt;')
				.replace(/>/g, '&gt;')
				.replace(/"/g, '&quot;')
				.replace(/'/g, '&#039;');
		},

		/**
		 * Clear the in-memory compiled-template caches. Registered templates
		 * are kept.
		 *
		 * Useful in tests or when templates are dynamically added to the DOM
		 * after initial page load.
		 *
		 * @return {void}
		 */
		clearCache: function () {
			_compiledEscaped = {};
			_compiledRaw = {};
		}
	};

})(jQuery);

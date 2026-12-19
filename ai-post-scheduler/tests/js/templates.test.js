/**
 * Unit tests for AIPS.Templates (assets/js/templates.js), the shim over
 * WordPress core's wp.template. Run with: node --test ai-post-scheduler/tests/js
 */
const assert = require('node:assert/strict');
const test = require('node:test');
const { loadTemplates, SKIP_NO_UNDERSCORE } = require('./helpers/templates-harness');

const needsUnderscore = { skip: SKIP_NO_UNDERSCORE };

test('legacy {{key}} tokens: render() escapes values', needsUnderscore, () => {
	const { Templates, document } = loadTemplates();
	document.defineTemplate('aips-tmpl-card', '<div><h4>{{name}}</h4><p>{{bio}}</p></div>');

	const html = Templates.render('aips-tmpl-card', { name: '<b>Alex</b>', bio: 'Loves "quotes"' });

	assert.match(html, /&lt;b&gt;Alex&lt;\/b&gt;/);
	assert.match(html, /&quot;quotes&quot;/);
	assert.doesNotMatch(html, /<b>Alex<\/b>/);
});

test('legacy {{key}} tokens: renderRaw() does not escape values', needsUnderscore, () => {
	const { Templates, document } = loadTemplates();
	document.defineTemplate('aips-tmpl-card', '<div><h4>{{name}}</h4></div>');

	assert.equal(Templates.renderRaw('aips-tmpl-card', { name: '<b>Alex</b>' }), '<div><h4><b>Alex</b></h4></div>');
});

test('legacy {{key}} tokens: missing, null and undefined values render as empty', needsUnderscore, () => {
	const { Templates, document } = loadTemplates();
	document.defineTemplate('aips-tmpl-card', '<h4>{{name}}</h4><p>{{bio}}</p><i>{{note}}</i>');

	assert.equal(Templates.render('aips-tmpl-card', { name: 'Alex', note: null }), '<h4>Alex</h4><p></p><i></i>');
	assert.equal(Templates.renderRaw('aips-tmpl-card', { name: 0 }), '<h4>0</h4><p></p><i></i>');
});

test('legacy {{{key}}} tokens render raw instead of failing', needsUnderscore, () => {
	const { Templates, document, logs } = loadTemplates();
	document.defineTemplate('aips-tmpl-card', '<div>{{{body}}} {{title}}</div>');

	assert.equal(Templates.render('aips-tmpl-card', { body: '<em>x</em>', title: '<b>' }), '<div><em>x</em> &lt;b&gt;</div>');
	assert.equal(logs.length, 0);
});

test('ID resolution: legacy full element ID', needsUnderscore, () => {
	const { Templates, document } = loadTemplates();
	document.defineTemplate('aips-tmpl-silo-card', '<div>{{title}}</div>');

	assert.equal(Templates.has('aips-tmpl-silo-card'), true);
	assert.equal(Templates.render('aips-tmpl-silo-card', { title: 'Hi' }), '<div>Hi</div>');
});

test('ID resolution: native wp.template tmpl-{id} convention', needsUnderscore, () => {
	const { Templates, document } = loadTemplates();
	document.defineTemplate('tmpl-silo-card', '<div>{{ data.title }}</div>');

	assert.equal(Templates.has('silo-card'), true);
	assert.equal(Templates.render('silo-card', { title: 'Hi' }), '<div>Hi</div>');
});

test('missing templates return an empty string and has() is false', needsUnderscore, () => {
	const { Templates } = loadTemplates();

	assert.equal(Templates.render('does-not-exist', {}), '');
	assert.equal(Templates.renderRaw('does-not-exist', {}), '');
	assert.equal(Templates.get('does-not-exist'), '');
	assert.equal(Templates.has('does-not-exist'), false);
});

test('native syntax: dotted references, raw interpolation, if and _.each blocks', needsUnderscore, () => {
	const { Templates, document } = loadTemplates();
	document.defineTemplate(
		'aips-tmpl-native',
		'<div>{{ data.title }}<# if ( data.items.length ) { #>' +
			'<# _.each( data.items, function( item ) { #><span>{{ item }}</span><# } ); #>' +
			'<# } #>{{{ data.rawHtml }}}</div>'
	);

	const html = Templates.render('aips-tmpl-native', { title: 'Hi', items: ['a', '<b>'], rawHtml: '<em>raw</em>' });

	assert.equal(html, '<div>Hi<span>a</span><span>&lt;b&gt;</span><em>raw</em></div>');
});

test('native syntax: renderRaw() still escapes {{ data.x }}', needsUnderscore, () => {
	const { Templates, document } = loadTemplates();
	document.defineTemplate('aips-tmpl-native', '<p>{{ data.title }}</p>');

	assert.equal(Templates.renderRaw('aips-tmpl-native', { title: '<b>' }), '<p>&lt;b&gt;</p>');
});

test('uses wp.template.options when WordPress core defines them', needsUnderscore, () => {
	const { Templates, document } = loadTemplates({
		wp: {
			template: {
				options: {
					evaluate: /<#([\s\S]+?)#>/g,
					interpolate: /\{\{\{([\s\S]+?)\}\}\}/g,
					escape: /\{\{([^\{][\s\S]+?)\}\}/g,
					variable: 'data',
				},
			},
		},
	});
	document.defineTemplate('aips-tmpl-native', '<span>{{ data.title }}</span>');

	assert.equal(Templates.render('aips-tmpl-native', { title: 'From wp.template.options' }), '<span>From wp.template.options</span>');
});

test('register(): registered templates render, and has()/get() see them', needsUnderscore, () => {
	const { Templates } = loadTemplates();

	assert.equal(Templates.has('aips-tmpl-confirm-word-dialog'), false);
	Templates.register('aips-tmpl-confirm-word-dialog', '<h3 id="{{headingId}}">{{heading}}</h3>');

	assert.equal(Templates.has('aips-tmpl-confirm-word-dialog'), true);
	assert.equal(Templates.get('aips-tmpl-confirm-word-dialog'), '<h3 id="{{headingId}}">{{heading}}</h3>');
	assert.equal(Templates.renderRaw('aips-tmpl-confirm-word-dialog', { headingId: 'h1', heading: 'Delete?' }), '<h3 id="h1">Delete?</h3>');
});

test('register(): registering again replaces the compiled template', needsUnderscore, () => {
	const { Templates } = loadTemplates();
	Templates.register('aips-tmpl-x', '<p>{{a}}</p>');
	assert.equal(Templates.render('aips-tmpl-x', { a: 1 }), '<p>1</p>');

	Templates.register('aips-tmpl-x', '<div>{{a}}</div>');
	assert.equal(Templates.render('aips-tmpl-x', { a: 1 }), '<div>1</div>');
});

test('register(): a registered template takes precedence over a page element', needsUnderscore, () => {
	const { Templates, document } = loadTemplates();
	document.defineTemplate('aips-tmpl-x', '<p>page</p>');
	Templates.register('aips-tmpl-x', '<p>registered</p>');

	assert.equal(Templates.render('aips-tmpl-x', {}), '<p>registered</p>');
});

test('clearCache() re-reads page elements and keeps registered templates', needsUnderscore, () => {
	const { Templates, document } = loadTemplates();
	document.defineTemplate('aips-tmpl-card', '<div>{{name}}</div>');
	Templates.register('aips-tmpl-reg', '<i>{{name}}</i>');
	assert.equal(Templates.render('aips-tmpl-card', { name: 'first' }), '<div>first</div>');

	document.defineTemplate('aips-tmpl-card', '<div>{{name}} (updated)</div>');
	assert.equal(Templates.render('aips-tmpl-card', { name: 'first' }), '<div>first</div>');

	Templates.clearCache();
	assert.equal(Templates.render('aips-tmpl-card', { name: 'first' }), '<div>first (updated)</div>');
	assert.equal(Templates.render('aips-tmpl-reg', { name: 'kept' }), '<i>kept</i>');
});

test('a template that throws while rendering logs the template ID and returns empty', needsUnderscore, () => {
	const { Templates, document, logs } = loadTemplates();
	document.defineTemplate('aips-tmpl-broken', '<p>{{ data.missing.deep }}</p>');

	assert.equal(Templates.render('aips-tmpl-broken', {}), '');
	assert.equal(logs.length, 1);
	assert.equal(logs[0][0], 'error');
	assert.match(logs[0][1], /aips-tmpl-broken/);
});

test('a template that fails to compile logs the template ID and returns empty', needsUnderscore, () => {
	const { Templates, document, logs } = loadTemplates();
	document.defineTemplate('aips-tmpl-bad-syntax', '<p><# if ( data.x { #>x<# } #></p>');

	assert.equal(Templates.render('aips-tmpl-bad-syntax', { x: 1 }), '');
	assert.equal(Templates.render('aips-tmpl-bad-syntax', { x: 1 }), '');
	assert.equal(logs.length, 1, 'compile errors are logged once, not on every call');
	assert.match(logs[0][1], /aips-tmpl-bad-syntax/);
});

test('without Underscore: falls back to legacy tokens and warns once', () => {
	const { Templates, document, logs } = loadTemplates({ underscore: false });
	document.defineTemplate('aips-tmpl-card', '<h4>{{name}}</h4><p>{{bio}}</p>');
	Templates.register('aips-tmpl-reg', '<i>{{name}}</i>');

	assert.equal(Templates.render('aips-tmpl-card', { name: '<b>' }), '<h4>&lt;b&gt;</h4><p></p>');
	assert.equal(Templates.renderRaw('aips-tmpl-card', { name: '<b>' }), '<h4><b></h4><p></p>');
	assert.equal(Templates.render('aips-tmpl-reg', { name: 'x' }), '<i>x</i>');
	assert.equal(logs.filter((entry) => entry[0] === 'warn').length, 1);
	assert.match(logs[0][1], /wp-util/);
});

test('escape() escapes the standard HTML-unsafe characters', () => {
	const { Templates } = loadTemplates({ underscore: false });

	assert.equal(Templates.escape(`<script>&"'</script>`), '&lt;script&gt;&amp;&quot;&#039;&lt;/script&gt;');
});

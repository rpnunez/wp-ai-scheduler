# JS templates (AIPS.Templates and wp.template)

`AIPS.Templates` (`ai-post-scheduler/assets/js/templates.js`) is a thin shim over WordPress core's
`wp.template`, the Underscore templating that ships with the `wp-util` script handle. Admin JS
builds all dynamic markup through it; never build HTML by joining strings in JS.

## Where templates live

- In the PHP admin template that owns the screen, as
  `<script type="text/html" id="aips-tmpl-...">...</script>`.
- Shared JS modules with no owning page can register a fallback with
  `AIPS.Templates.register(id, html)`, after checking `AIPS.Templates.has(id)`.
- Define each template ID in one file only. If two screens need it, move it to a partial that
  both include. Two copies drift apart, and a page that includes both gets a duplicate DOM ID.

## Syntax (use for new and edited templates)

| Write | Result |
| --- | --- |
| `{{ data.title }}` | HTML-escaped value. Use for all text, attributes and IDs. |
| `{{{ data.rowsHtml }}}` | Raw value. Only for HTML that is already safe: output of another `render()` call, or values the server already escaped. Say so in a comment. |
| `<# if ( data.url ) { #> ... <# } else { #> ... <# } #>` | Conditionals. Use instead of computing `checked`, `hidden`, CSS classes or whole snippets in JS. |
| `<# _.each( data.items, function( item ) { #> ... {{ item.name }} ... <# } ); #>` | Loops. Use instead of calling `render()` once per item and joining strings. |

```php
<script type="text/html" id="aips-tmpl-example-row">
	<tr data-id="{{ data.id }}" class="<# if ( ! data.active ) { #>is-paused<# } #>">
		<td>
			<# if ( data.edit_url ) { #>
			<a href="{{ data.edit_url }}">{{ data.title }}</a>
			<# } else { #>
			{{ data.title }}
			<# } #>
		</td>
		<td><?php esc_html_e('Tags', 'ai-post-scheduler'); ?>:
			<# _.each( data.tags, function( tag ) { #><span class="aips-badge">{{ tag }}</span><# } ); #>
		</td>
	</tr>
</script>
```

```js
var html = AIPS.Templates.render('aips-tmpl-example-row', row);
```

Notes:

- Inside `{{ }}` and `<# #>` the content is JavaScript, with the template's values on `data`.
  `_` (Underscore) is available.
- Translated labels go in the template with `esc_html_e()` / `esc_attr_e()`, not in JS strings.
- Use `render()` for new templates. In native syntax `{{ }}` always escapes and `{{{ }}}` never
  does, in both `render()` and `renderRaw()`, so the template itself says what is raw.

## Legacy syntax (existing templates)

Bare `{{key}}` tokens still work: `render()` escapes them and `renderRaw()` prints them raw.
When you edit a legacy template, prefer converting it to native syntax and switching its caller
to `render()`. `renderRaw()` exists only for legacy templates.

## Errors and loading

- A template that fails to compile or throws while rendering logs
  `AIPS.Templates: could not ... template "<id>"` to the browser console and renders as an
  empty string. Check the console when a section comes up blank.
- PHP must load the script through `AIPS_Admin_Assets::register_templates_script()` followed by
  `wp_enqueue_script('aips-templates-script')`, so it always gets the `wp-util` dependency. If
  Underscore is missing, the shim falls back to legacy `{{key}}` rendering and logs a warning.

## Tests

`make test-js` (or `node --test ai-post-scheduler/tests/js/*.test.js`) runs the JS tests with
Node's built-in runner; no npm install is needed. Rendering tests use WordPress core's
`wp-includes/js/underscore.min.js`, found through `AIPS_UNDERSCORE_PATH`, `WP_CORE_DIR`,
`.docker/wp-html` (`make sync-wp-core`) or `/var/www/html`. Without it those tests are skipped.
`all-templates-compile.test.js` checks that every template block in the plugin compiles.

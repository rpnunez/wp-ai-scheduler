# Code Review Findings

Whole-plugin review of `wp-ai-scheduler` at `main` @ `9a97a1f4e` (2026-12-19). Scope: about 152k lines of PHP in `ai-post-scheduler/includes/` and 60 JS files in `ai-post-scheduler/assets/js/`, weighted toward security.

**Status:** Findings 1–4 and the extra finding found while fixing them are fixed in the PR that adds this file. Findings 5–9 and the coverage gaps are still open.

## What is in good shape

- **AJAX:** a scripted check of all 359 `wp_ajax_*` handlers found a nonce check and a capability check in every one. No handler uses `nopriv`, and every shared `verify_request()` helper stops the request on failure.
- **SQL:** `tools/check-repository-boundary.php` passes. The sampled SQL that is not run through `prepare()` only interpolates table names or columns from a fixed list.
- **Templates:** no unescaped echoes of variables in `templates/`.
- **Other:** `php -l` is clean on every file in `includes/` and `templates/admin/`. No hardcoded secrets, and no `eval`, `exec` or `unserialize`.
- **History refactor (#2536, #2537):** nothing still refers to the deleted `AIPS_History` class.

## Findings

### Medium

#### 1. AI Edit wrote to the database before checking access to the post, and could skip its ownership check — FIXED

`includes/class-aips-ai-edit-controller.php`

- `ajax_get_post_components` and `ajax_regenerate_component` called `AIPS_History_Container::resolve_or_create()` before checking `current_user_can('edit_post', $post_id)`. Anyone with `edit_posts`, such as a Contributor, could send any `post_id`, including one that does not exist, and create a `completed` generation history row. That also skewed history and stats.
- The ownership check was `isset($context['post_id']) && ...`. A history row with a null `post_id`, such as a failed generation, skipped the check. A Contributor could send their own `post_id` with another record's `history_id`, then read that generation's template, author and topic, or regenerate their post with it.

**Fix:** the `edit_post` check now runs before any history lookup or write. A new `history_context_matches_post()` helper requires the context's `post_id` to equal the requested post, so a record with no post never matches. All three handlers that check ownership use it.

#### 2. Post Insights let a Contributor read details of any post — FIXED

`includes/class-aips-post-insights-controller.php`

`ajax_get_post_ai_insights` only checked `edit_posts`. For any post ID, including other users' drafts and private posts, it returned generation details: template and topic titles, author, tokens, cost, and cluster and pillar titles. The other two handlers in the controller already checked `edit_post`.

**Fix:** the handler now also requires `current_user_can('edit_post', $post_id)`.

#### 3. Server error text was inserted into the page as HTML — FIXED

- `includes/class-aips-settings-ajax.php` returned `$result->get_error_message()` from the AI provider without escaping, and `assets/js/admin.js` inserted it with `.html()`.
- The same pattern was in `assets/js/admin-post-review.js` (preview error) and `assets/js/authors.js` (topics load error).

**Fix:** the connection test now returns plain text for both success and error, with tags stripped as defense in depth. `admin.js` escapes the message before inserting it. `admin-ai-errors.js` already used `.text()`. The other two sinks now escape too.

### Extra finding (found while fixing finding 2) — FIXED

#### `AIPS_Ajax_Response::forbidden()` and `::invalid_nonce()` did not exist

`includes/class-aips-post-insights-controller.php` called these methods seven times. A request with a bad nonce or without access hit a PHP fatal error (HTTP 500) instead of getting a JSON error. Code after the call still did not run, so this was not an access bypass, but the client got no usable response.

**Fix:** both methods were added to `includes/class-aips-ajax-response.php`. `forbidden()` returns the same response as `permission_denied()`; `invalid_nonce()` returns code `invalid_nonce` with HTTP 403.

### Low

#### 4. The source-fetch lock could get stuck for good — FIXED

`includes/class-aips-sources-fetch-lease.php`

If the stored lock value was not an array (corrupt or hand-edited), `acquire()` returned `false` every time. Manual and scheduled source fetches stopped permanently with nothing logged.

**Fix:** a value that is not a lease array is taken over like an expired lease, through the same compare-and-swap `UPDATE`. A row that disappears between the insert attempt and the read returns `false`, so the next attempt can insert.

#### 5. Authors can change a site-wide setting — OPEN

`ajax_toggle_single_pillar` only needs `edit_post` on the author's own post, so an Author can replace a pillar an admin confirmed in the shared `aips_post_clusters` option. The post must belong to the cluster, so this may be intended. It should be a deliberate decision.

#### 6. JS files break the project's own rules in `CLAUDE.md` — OPEN

- Native `alert()` and `confirm()` in `admin-content-auditor.js`, `admin-embeddings.js`, `admin-logs.js` and `admin-editor-tinymce.js`.
- 30 `location.reload()` calls, five of them in `admin-db.js`.
- About 66 places build HTML by joining strings. Most only use translated strings, which is safe, but they still break the `AIPS.Templates` rule.

#### 7. `extract()` in rendering code — OPEN

`templates/admin/content.php` (lines 120–199) and `includes/class-aips-content-indexer-controller.php` (lines 370–504). With the default overwrite mode, a key in the view data can silently replace local variables, such as the controller variables used further down in `content.php`.

#### 8. Class name casing — OPEN

`includes/class-aips-ajax-registry.php` (lines 243–245) maps actions to `AIPS_Settings_Ajax`, but the class is declared as `AIPS_Settings_AJAX`. Composer's classmap lookup is case-sensitive, so these requests miss it and fall back to the file-probing autoloader. It works, but more slowly.

#### 9. Unfiltered HTML in a translated string — OPEN

`templates/admin/dashboard.php` (line 120): a translated string containing HTML is echoed without `wp_kses_post()`, which a translation file could exploit.

## Test coverage gaps

No test file mentions these classes (line counts in brackets):

| Class | Lines | Class | Lines |
|---|---|---|---|
| `AIPS_Silo_Service` | 897 | `AIPS_Post_Slices_Controller` | 257 |
| `AIPS_Link_Report_Controller` | 737 | `AIPS_Consolidation_Controller` | 246 |
| `AIPS_Dashboard_Controller` | 633 | `AIPS_Redirects_Controller` | 206 |
| `AIPS_Consolidation_Service` | 583 | `AIPS_Broken_Links_Controller` | 186 |
| `AIPS_Link_Rules_Service` | 302 | plus 6 smaller controllers | |

`AIPS_Post_Insights_Controller` was also on this list. The fix PR adds `tests/Test_AIPS_Post_Insights_Controller.php`.

## Next steps

1. ~~Fix findings 1–3 with tests.~~ Done.
2. ~~Fix finding 4 with a test.~~ Done.
3. Add a lint rule for `alert(`, `confirm(` and `location.reload` in `assets/js` so finding 6 does not grow, then clean up the existing cases file by file.
4. Fill the controller test gaps, starting with the link and SEO controllers that change data (Redirects, Link Rules, Broken Links, Consolidation).
5. Decide whether finding 5 is intended.

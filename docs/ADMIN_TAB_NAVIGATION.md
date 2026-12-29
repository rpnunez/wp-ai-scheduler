# Admin tab navigation

The admin UI has two kinds of navigation. Hub sections and Settings rail items are server routes: their links use `admin.php?page=...&tab=...` and the browser follows the link. In-page tabs use `.aips-tab-link[data-tab]` inside a navigation element with `data-aips-tab-group`. The shared handler in `assets/js/admin.js` changes only the local panel and emits `aips:tabSwitch` with the tab ID and `{ group, routeTab }`.

An in-page tab that represents a hub section must set `data-route-tab` to the canonical server tab. An in-page tab without that attribute leaves the `tab` query parameter alone. Tabs inside modals do not write a page hash. Feature modules may listen for `aips:tabSwitch` to load content, but must check the group and must not independently toggle `.aips-tab-content` or rewrite the URL.

Links to Settings or Content sections must include the server `tab` query parameter. The shared startup handler recognizes older hash-only links on those two pages and replaces them with canonical query routes, so existing bookmarks and sent notifications still reach their sections.

The shared handler owns the Authors, Internal Links, Structures, and Taxonomy in-page tabs. Settings, Automations, Diagnostics, Studio, and Content hub sections use server routes. Content Indexer loads its graph for the rendered page. History and Content Auditor have specialized controls within their own content and do not use the shared hub tab event.

When adding a tab, decide whether it needs a server page load. For a server route, use an absolute admin URL and let the browser navigate. For an in-page tab, add a unique group, a `data-tab` ID, a matching panel where applicable, and `data-route-tab` only when the URL should point to a different hub section. Test a direct URL, a hub landing URL, refresh, and back/forward navigation.

The Content screen queries, renders and loads scripts for the active section only. To add a Content section, register it and its aliases in `AIPS_Admin_Page_Context`, add a case to `AIPS_Generated_Posts_Controller::render_tab_content()`, and add its scripts to `AIPS_Admin_Assets::enqueue_content_tab_assets()`. A section's script must not depend on another section's markup or scripts. `Test_AIPS_Content_Tabs` fails when a registered section has no test case.

Saved list table filters are never applied during page load. When persistence is enabled and filters have been saved for a table, a **Restore saved filters** button applies them only after a click. This keeps unfiltered views and hub links stable.

## [Unreleased]

- Retrying one failed AI request no longer pauses the AI connector, which made the rest of that post and other posts fail with "No allowed WordPress AI connector is currently available". A connector still pauses after two failed requests in a row, and at once for API key, billing or quota errors. When a retry does find the connector paused, History and the log also show the error that came before.
- Settings > Resilience & Limits has a new WordPress AI Connector Timeouts section: how long to wait for an AI response, and how long to pause a connector after failed requests or after account errors. The defaults are the previous fixed values (90, 60 and 900 seconds).
- The plugin restores its own recurring WP-Cron events (post generation, author posts and topics, missed-run check, cleanup and others) when they go missing, on the next admin page load, WP-Cron request or WP-CLI command, and logs a warning. Before, scheduled generation stopped until someone clicked Flush WP-Cron Events. **Behavior change:** an event removed by hand comes back; use the `aips_restore_missing_cron_hooks` filter to keep it off.
- **Behavior change:** the plugin's scheduled tasks run when cron is started with `wp cron event run`, so a site that uses WP-CLI for cron starts generating its due posts.
- The Add/Edit Schedule modal is now a 4-step wizard (Basics & Template, Cadence, Subject & Content, Summary & Activate). It shows the chosen template's settings and warnings, previews the next three runs, and can run the schedule right after saving.
- The Template Wizard shows the Subject → Headline → Content flow and has clickable variables that insert at the cursor. The duplicate prevention panel shows its current status.
- The Template Wizard header says "Edit Template" when editing, the Save button is readable on the last step of both wizards, and the optional Subject Prompt now comes after the Title Prompt.
- Opening another template or schedule while a save is still running no longer mixes the two up or closes the one you opened, and screen readers announce the title of both wizards.
- Categories and Tags appear in the Template Wizard again. They were hidden for every post type.
- The Third-Party Plugin Integrations panel in the Template Wizard loads again, so field mappings can be saved, and it no longer shows another template's fields.
- Template prompts are saved exactly as typed. Text such as "Q&A", "a < b" or "<placeholder>" was changed or removed before it reached the AI.
- Editing a template or schedule keeps its author, post status, article structure and template when that choice is no longer offered. Saving used to clear them, and a schedule with an inactive template could not be saved.
- A schedule Subject no longer makes posts with an Article Structure ignore the template's Content Prompt. **Behavior change:** these posts now follow both.
- Sequential and alternating Article Structure Rotation move on with every post, including several posts in one run and partial posts, and are used instead of the campaign's default structure. **Behavior change:** each rotation starts again from its first structure after updating.
- Changing the time of an "Every 2 Weeks" schedule keeps its date, and Advanced schedules have a Start Date. New dates for one-time schedules can no longer be in the past.
- The Schedule Wizard keeps either an Article Structure or a structure rotation, and explains what a campaign overrides and what Run Now after saving does to the next run.
- **Behavior change:** Pausing or archiving a campaign now stops all scheduled posts of its schedules, including queued batches, retries and catch-up. After updating, active schedules in paused or archived campaigns stop publishing until the campaign is resumed. Run Now still works, and Run All Templates Now also works on a paused campaign.
- **Behavior change:** Resuming a campaign moves each overdue schedule to its next regular date and time instead of running it at once. A one-time schedule whose date has passed is turned off; use Run Now or give it a new date.
- Resuming a campaign no longer turns on schedules you had paused yourself. For campaigns paused before this update the plugin cannot tell which ones those were, so the first resume still turns on all their schedules, except failed and completed ones.
- Paused and archived campaigns are labelled in the Schedule Wizard, which explains that their schedules do not run. The Schedules list marks those schedules, and the campaign page explains what pausing does.
- A featured image with a blank Image Prompt is made from the post title. Active templates that use Unsplash or the Media Library need keywords or an image, because their posts were all held as drafts.
- Custom AI variables such as `{{audience}}` are filled in integration field instructions.
- The Template Wizard explains voice title prompts, affiliate matching and post types without categories or tags. It offers a pinned offer only while affiliate links are on, and shows image variables with the correct double braces.
- Saving a schedule updates the Schedules list in place, and the wizards are no longer partly covered by the admin menu on medium screens.
- Redesign the Run Now modal on Schedules: it shows the schedule's timing and warnings, the Template, campaign Templates or Persona it will run, and what each run option does to the next run date.
- Fix modals on Schedules sitting off-center or under the admin bar on small screens, and hide the Screen Options tab while a modal is open.

### Changed - Background Processes: Jobs (3.12.2)
- The Jobs table says what started each job ("Initiated by: Author: Jane Doe · Manual"), puts the actions on one line, and has Pause and Resume for each job that can be controlled here. A pending or paused job is cancelled rather than stopped. The page buttons are hidden when there is only one page.
- Job details show the metadata in two columns, then status and progress with the reason a job is waiting, then a timeline of the job's history, newest first. Payload and result are no longer shown.
- History records are linked to the background job that created them (`aips_history.job_id`), and jobs store what started them (`aips_jobs.origin_json`). Jobs that generate no posts keep an activity record of their own, which is not shown on the History page and is deleted with the job.
- Jobs created before this version may have an incomplete timeline.
- Resume and Retry are refused while another job of a type that runs one at a time is open.
- History and jobs are still saved while the 3.12.2 database upgrade is unfinished.
- The Jobs table and the job timeline load names and posts together instead of one query for each.

### Fixed - Pausing and resuming background jobs
- Pausing a job during its last batch no longer leaves it paused with that batch done, so resuming it cannot make the same posts again and a schedule is not held back.
- Resuming a job or an auto-link run while its previous batch is still running waits for that batch instead of starting a second one on the same items. This also holds when the database connection drops during a long AI call (`aips_jobs.slice_until`).
- Bulk post generation, bulk publishing, author topic embeddings and auto-link runs save their position after each item, so an interrupted batch repeats at most one item.
- A job stops with an error when its position cannot be saved, instead of repeating finished items.
- Resuming a job that used up its AI call limit reports an error when the limit cannot be cleared, instead of pausing again.
- The summary of an auto-link run includes skipped posts and links that could not be added, and each failed link is logged.
- Pause, Resume, Cancel and Retry no longer overwrite a status that changed in the meantime.
- Escape or a click outside closes only the front dialog on the plugin's pages.
- The topic similarity check no longer starts a new Author Topic Embeddings job while one is paused.
- Two requests at the same moment can no longer start, resume or retry two jobs of a type that runs one at a time. A link scan also cannot start while an older one that was retried is still open.
- The timeline no longer misses entries when two requests write a job's first entries at the same time.
- History created during an auto-link run is linked to the run.
- Timeline entries of the same second are always shown in the same order.
- Bulk runs started without a signed-in user, such as from WP-CLI, are shown as Manual.
- A job that cannot be loaded because of a database error is no longer reported as removed, and scheduling and database failures of background jobs are logged.
- Job details say when the history could not be loaded, instead of showing an empty timeline.
- The Job details dialog is no longer partly covered by the admin menu on medium screens.
- The Jobs table refreshes after Pause, Resume, Cancel or Retry gets no answer, because the change may still have been made.
- A database error no longer adds repeated "Waiting" entries to a job's timeline.
- The log says which step of the 3.12.2 database upgrade failed, and when timeline entries, their cleanup or an Author Topic Embeddings job could not be saved.
- Deleting history records stops and reports an error when their log entries cannot be deleted, instead of leaving those entries behind.

### Fixed - Persona Run Now
- Run Now on a Persona or Blueprint schedule with "Use the next scheduled run" now moves a future next run forward one interval, so the slot no longer runs twice. A failed run leaves the slot in place.

### Fixed - Schedules ignored the template's post type
- Scheduled, manual, batched, catch-up and campaign runs now create the post type chosen on the template instead of always creating a post. Campaign post type overrides still win, and an empty or unregistered type still creates a post.
- **Behavior change:** existing schedules whose template uses a type other than Post (for example Page) start creating that type on their next run. Posts already created are not converted. Review the post type of scheduled templates after updating; it cannot be changed on an existing template, so create a new template if you want to keep creating posts.

### Fixed - Template settings ignored or lost
- Scheduled, batched, catch-up, campaign, planner, trending-topic, onboarding and review-regeneration runs now use the voice saved on the template. A campaign's voice still wins.
- The template form saves "Generate slug" and the slug prompt, and scheduled runs follow them. Updates that leave the two fields out keep the saved values.
- Catch-up posts for a campaign schedule now follow that campaign's post status, directives, defaults and overrides, and are linked to the campaign.
- Generating a post for a campaign that has a voice no longer fails with "Binding not found".
- Test Generation uses the source groups selected in the form.
- **Behavior change:** existing schedules whose template has a voice start using it on their next run. "Generate slug" was never saved from the form, so tick it again on templates that need it.

### Fixed - Schedule timing and campaign rules
- Turning a paused schedule back on moves a run date that has passed to its next regular day and time, instead of running it at once. This also applies when you turn it on by editing it, and to author topic and post schedules that have run before.
- Turning a schedule back on no longer makes its next run count posts from an old, interrupted run, and a run waiting to resume keeps its regular time.
- Activating a schedule that is already active, or changing only its title, no longer hides its missed runs.
- When cron comes after a schedule's time window has closed, the posts are made when the window opens again and the schedule keeps its regular weekday and time.
- The schedule form keeps the cadence you pick, and editing a schedule no longer resets it.
- Campaign schedules follow the wizard's timing and post type rules, and a post moved off a blocked date keeps its time of day.

### Fixed - Failed, stuck and partial runs
- A run that fails is reported as failed instead of completed, and a provider outage postpones a schedule instead of switching it off. Reactivating a schedule clears its failed status.
- Background jobs whose worker died or whose cron event was lost are restarted every hour, then marked failed once their retries run out. A job that cannot be saved reports an error.
- Large batches finish when every post exists, whatever order their slices run in. Resume generates only the missing posts, also when catch-up or a retry already made some of them, and slices of an older run are ignored.
- A batch stopped by the "prevent AI generation" setting can still be resumed after its schedule was paused and turned back on.
- A large Run Now that fails part-way gives back the scheduled run it replaced, unless the schedule's date was changed in the meantime.
- Retrying a scheduled post from History follows the schedule's post type rules, article structure and topic.
- **Behavior change:** Run Now works on a paused schedule and no longer deletes a one-time schedule. Resume Batch queues the remaining posts instead of generating them in the request.

### Fixed - Lost content and safety limits
- Regenerating a post from the review queue creates the new version first and deletes the old draft only when that worked. It also keeps the campaign's settings.
- **Behavior change:** drafts and pending posts count toward the generation limits. They were never counted, so sites that generate drafts can now reach a limit.
- Backslashes in generated content (code samples, Windows paths, regular expressions) are kept.
- Titles are checked for duplicates within the post's own type, and the partial status is updated for custom post types too.
- Retrying a failed author topic from History marks the topic as generated, so the next scheduled run does not write it again.

### Fixed - Catch-up, templates and campaigns
- Catch-up generates a campaign schedule's missed posts from the campaign's templates or post type rules, in the right number, instead of only from the schedule's own template.
- A missed run is picked up again when the worker handling it died, and a batch that stopped long ago no longer blocks catch-up for its schedule.
- Run Now, catch-up, moving a schedule and pausing it no longer cause extra "missed" posts at times that were never scheduled.
- **Behavior change:** deleting a template pauses the schedules that depend on it and says how many. Saving a template as inactive warns about schedules that will wait. Schedules that rotate through or run all campaign templates keep running without their own template.
- A template that could not be saved is reported as an error instead of "saved".
- Campaign default categories accept category names, as the form suggests. Names that do not exist are ignored.
- Editing a campaign template's overrides keeps its post type, and the campaign wizard keeps the voice when you pick an existing template.
- Schedules that belong to a campaign can no longer be deleted from the Schedules page.
- Retrying a failed scheduled post from History closes its missed run, so catch-up and a postponed run no longer write the same post again. This works for posts that failed after this update.
- **Behavior change:** an article structure chosen on a schedule now wins over the campaign's default structure. A template override still wins over both.
- Structure rotation on a new schedule starts from the first structure instead of counting posts the template made before.
- Saving the first template or schedule updates the list without reloading the page.

### Performance - audit fixes (#2576)
- Source scheduling no longer takes the fetch lease or queries sources on every request; it reconciles only when sources change, the event is missing, or the plugin version changes (`aips_sources_cron_state`, `aips_sources_changed`). Removes an `wp_options` INSERT and DELETE from every admin page load.
- The critical-table check (`SHOW TABLES` x2) is cached for a day per plugin version (`aips_critical_tables_verified`).
- Background-process toolbar summary is served stale-while-revalidate (60 s fresh, refreshed once after the response, never more than 5 minutes old) instead of rebuilding about 39 queries on a 15 s timer.
- Draft-post count shown in the menu on every admin page is cached for 60 s and flushed on post status changes.
- Diagnostics "Plugin Database Schema" uses one `information_schema` query instead of 86 `SHOW COLUMNS` queries.
- Monetized Posts list matches affiliate URLs in one cached PHP pass instead of an OR of two `LIKE '%url%'` terms per offer.
- Dashboard "executed schedules" limits history rows before joining schedules.
- `AIPS_Embeddings_Repository::get_stats()` is memoized in the object cache and invalidated by writes.
- WP AI connector health is not rewritten on every successful call (at most every 5 minutes while healthy).
- AI call counter buffers increments in memory and writes the option once per request (on `shutdown`, or on the next read).
- Generation limiter `clear_cache()` bumps one version option instead of deleting 4 x (1 + N) transients per generated post.
- Orphan detection's content-scan fallback (used while the link index is unbuilt) caches results for an hour and is capped at 5 uncached lookups per request; unmeasured posts are not flagged as unlinked.
- Repeated identical embedding failures (provider paused) are logged once per minute instead of once per post.
- Stress Test page asks the provider for availability once instead of twice.
- History at scale (re-scan after #2571): the collapsed list scans a bounded lookahead past the requested page instead of the whole filtered history (`total_estimated` flags a lower-bound total); the `creation_method` filter is index-friendly; stalled-run detection prefilters on `created_at`; the dashboard median duration fetches only the middle rows; the draft-posts "latest run" subquery drives from draft posts; the campaign metrics query probes per campaign.
- Slow aggregates (>150 ms) are kept in a short transient when the repository cache driver is the per-request default, so Dashboard, Diagnostics, Studio and Automations totals are not recomputed on every page load. Fast results are never stored.
- Opt-in history run retention (`aips_history_retention_enabled`, off by default; `aips_history_retention_value` 365, `aips_history_retention_unit` days). The automated prune deletes finished runs older than the window unless their post still exists; their log rows are cleaned up as orphans. Lifetime totals shrink with the pruned rows.
- Partial-generation reconciliation runs once per post state instead of twice per `wp_update_post()` (`save_post` and `wp_after_insert_post`).
- Orphan analysis starts the link index backfill in the background (at most once an hour) when the index is unbuilt, so the slow content-scan fallback goes away on its own.
- Cache system: new default driver `auto` (WP object cache when a persistent backend is installed, otherwise request-scoped; saved choices are kept); slow-result transients are retired by a global epoch bumped on any repository mutation; expired rows in the DB cache table are pruned by the automated prune; the WP object-cache driver shares flush generations between instances and `delete_group()` now works.
- History: generated, indexed `aips_history.has_context` column (migration 3.12.3, with a fallback to the old expression) replaces the five-column orphan guard on the default list.
- Schema 3.12.3: history `status_method`, `kind_status_author`, `kind_method_created`; history log `history_ts`.
- Schema: new history indexes (`kind_created_status`, `kind_method`, `kind_status_template`, `method_created`, `campaign_cover`) and `aips_link_index.link_summary`; version 3.12.3. Large sites should expect the upgrade request to build these indexes.
- Schema 3.12.3: history `post_status` also covers `record_kind`, so the draft count in the admin menu reads only the index; dropped history `campaign_id` and link index `link_type`, which `campaign_cover` and `link_summary` cover.

### Fixed - review of the performance audit (#2576)
- Pruning no longer ends in a fatal error after deleting rows.
- Reinstalling or importing tables resets the `aips_history_has_context` record and re-adds the column; generated columns are left out of backups, exports and inserts, so history rows are restored. Reinstall DB reports rows it could not restore.
- Monetized Posts works with hundreds of offers (the URL regex is split below PCRE's size limit).
- The Monetized Posts list and inbound-link counts stay cached between requests on sites without a persistent object cache (`aips_posts_version`).
- Orphan analysis uses the link index only once every published post has been scanned.
- Sources added by an import, restore or reinstall are scheduled for fetching.
- The slow-result cache is always retired after the last write of a burst, and by relationship and link index writes. Embedding totals are cleared after each write and expire after 5 minutes.
- The `has_context` migration holds its lock until the index is built, and failed index builds count toward its three attempts.
- Slow-result transients keep one key per query, so old rows no longer pile up in `wp_options`.
- Object-cache group deletes and flushes persist when the backend returns integers as strings.
- A History page number past the end shows the last page.
- The generation limiter counts posts directly from the database when it reserves a slot, so overlapping runs cannot pass the limit on an old cached count.
- A failed database query no longer switches off automatic source fetching; scheduling is retried on the next request.
- Results of failed queries are no longer cached (slow totals, draft count, embedding totals, Monetized Posts, inbound-link counts).
- Post Clusters says how many posts were not checked for inbound links instead of showing a partial number as final.
- The performance seeder's `cleanup` deletes only the rows it inserted.
- A failed history index change during an upgrade is logged with the database error and retried up to twice from cron.
- The log for a failed `has_context` migration gives the database error instead of always blaming an unsupported column type.
- Missing plugin tables are noticed on the next request after an import, wipe or reinstall, not up to a day later.
- A failed cleanup of expired cache rows is logged and reported as an error instead of 0 rows.
- The Link Report's cached search count is reused between requests, and asking for uncached System Info totals now always recounts.
- Deactivating the plugin clears its pending history upgrade events.
- The "N+ entries" count in History no longer exceeds the real number.
- The history run retention settings explain what they delete.
- The History button in the Posts list AI Insights popover opens the post's latest generation run again, and no longer logs PHP warnings.

## 3.12.0

- Restore manual and scheduled generation with blank subjects. Generate the headline before writing the article and bind both title aliases to it.
- Add optional subject prompts, inherited duplicate controls, automatic title prompt migration and per-post variable snapshots.
- Recheck automatic subjects against concurrent reservations and expire abandoned reservations after an hour.
- Keep the selected subject during review regeneration and preserve retry context.
- Show the effective source of each duplicate setting and report incomplete subject upgrades.
- Verify the batch index during upgrade and protect later edits during prompt recovery.
- Treat posts skipped as duplicates as a normal result: no failure notification, no failed job and no catch-up for the same slot.
- Retry schedules after a pending subject upgrade, a busy reservation or an unreadable subject history instead of deactivating them.
- Run the subject upgrade under WP-CLI cron, on databases without `GET_LOCK` and after importing an older backup. One prompt that cannot be upgraded no longer blocks other templates.
- Store `{{subject}}` whenever a template or voice title prompt is saved, and search Unsplash by the subject instead of the headline.
- Add recent titles, content format and post style to the headline prompt, and match affiliate offers by the same subject before and after generation.
- Report that the slug was skipped when "regenerate all" stops because the title failed.
- Compare at most 25 recent subjects by meaning (`aips_subject_semantic_limit`), and keep the draft hold when a held duplicate is regenerated from review.

### Changed - JS templates (PR #2283)
- `AIPS.Templates` now runs on WordPress core's `wp.template` (Underscore, via `wp-util`). Existing `{{key}}` templates work unchanged; new templates can use `{{ data.x }}`, `{{{ data.x }}}`, `<# if #>` and `<# _.each #>`. See `docs/JS_TEMPLATES.md`.
- templates.js is registered in one place, `AIPS_Admin_Assets::register_templates_script()`, which always adds the `wp-util` dependency.
- Dashboard tables refreshed by the date filter, plus the planner topic list, AI Assist history and Internal Links pagination, build their markup in templates instead of JS; the dashboard row actions are now translatable.
- A template that fails to compile or render now logs its ID to the browser console instead of failing silently.
- JS unit tests run with Node's built-in runner (`make test-js`), with no npm packages.

### Changed - JS template loops (issue #2284)
- Broken Links, Link Report, the post editor's link panel, Internal Links insert locations, Suggested Authors and the Content Indexer audit table each render a list with one template call; the templates loop with `<# _.each #>` and decide badges, hidden actions and disabled buttons themselves instead of JS passing class strings.
- Fixed: the Content Indexer audit group header showed the source badge as escaped HTML text instead of the badge.
- Fixed: Content Indexer audit groups and rows for author topics showed a Post badge and a Consolidate button, because the script read entity keys the audit never returns (`source_type` / `target_type` instead of `source_post_type` / `target_post_type`).
- Removed 26 JS template IDs: 18 that nothing rendered (old Generation History modal templates, three Internal Links buttons, an audit empty state) and 8 row, badge and button templates now written inline in the loop templates above.
- The dashboard's four row templates still render one row per call, on purpose: one loop serves all four tabs.

### Fixed - Duplicated JS templates
- The Authors tab now shows the same topic actions as the Author Topics tab (the overflow "More actions" menu, edit tooltips and the secondary date column); its older copies of 14 topic templates had drifted. Both tabs now include one partial, `templates/partials/js-templates/author-topics.php`.
- The Stress Test tab and its History view share one partial for the run modal templates, `templates/partials/js-templates/stress-test-runs.php`; the History view's copies used classes with no CSS.
- Content Indexer audit rows use the styled `.aips-entity-badge` badge on every screen. The Content page included two different templates with the same ID, and which one won depended on the page.
- New test: every JS template ID is defined in only one file.

### Fixed - JS escaping and dead template fallbacks
- Stress-test compare and single-run modals escape case labels, summaries (often raw provider error text), statuses, dates, providers and models instead of inserting them as HTML.
- The onboarding wizard notice escapes the server message (new `aips-tmpl-onboarding-notice` template; onboarding.js now depends on `aips-templates-script`).
- Removed the inline-HTML fallbacks in the Content Indexer audit table and Research page for when AIPS.Templates was missing; those scripts always load it. Research and Taxonomy no longer fall back to an escape function that did not escape.

### Performance (PR #2573 / #2572)
- **Related Posts:** Lazy-load `AIPS_Related_Posts_Service` and `AIPS_Embeddings_Service` so `AIPS_AI_Service` is not instantiated on every request; serve only stored relationships on page views and queue a daily-throttled rebuild when a post with an embedding has too few; enqueue `aips-related-posts` CSS only when auto-append is enabled or when rendered.
- **Cache:** Hash DB cache keys exceeding 191 characters and log failed writes; add `auto` cache driver default that selects `wp_object_cache` when Redis/Memcached or an external object cache is present.
- **Upgrade & Heartbeat:** Gate `check_upgrades()` to `is_admin()` (preserving `#2419` self-heal); skip redundant `aips_bg_summary` transient writes when unchanged; move Link Report 5s polling onto WordPress Heartbeat.
- **Generation Limiter & DB:** Replace `WP_Query` in `AIPS_Post_Generation_Limiter::get_count_for_period()` with a direct `COUNT(*)` query cached for 15 minutes and invalidated on `transition_post_status` / `delete_post`; bump DB version to `3.11.1` to drop redundant leftmost-prefix indexes and autoload `aips_redirects_index`.

### Fixed
- AI Edit (`aips_get_post_components`, `aips_regenerate_component`) checks `edit_post` on the requested post before it looks up or creates a history record, so a user who cannot edit a post can no longer create history rows for it.
- AI Edit rejects a `history_id` whose record has no `post_id` (or a different one) instead of skipping the ownership check.
- `aips_get_post_ai_insights` requires `edit_post` on the post, like the other Post Insights actions.
- The AI connection test returns plain text and `admin.js` escapes it before inserting it, so provider error text cannot inject HTML. The AI Edit preview error and the Authors topics error are escaped too.
- `AIPS_Ajax_Response::forbidden()` and `AIPS_Ajax_Response::invalid_nonce()` exist. Post Insights called them, so a denied or bad-nonce request returned a PHP fatal error (HTTP 500) instead of a JSON error.
- A corrupt `aips_sources_fetch_lease` value no longer blocks source fetching forever; it is taken over like an expired lease.
- Post editor AI Edit boxes rendered twice: In the block editor each "AI Edit: ..." box (Post Title, Slug, Excerpt, Content, Featured Image, Post Images) appeared once in the sidebar panels and again as a classic meta box below the editor. The classic meta boxes are now flagged classic-editor-only (`__back_compat_meta_box`), as the AI Edit & Directives box already was, so the block editor shows one set. The Classic Editor is unchanged.

### Changed - AIPS_History split into focused classes and removed
- `AIPS_History` (922 lines covering labels, eight AJAX endpoints, CSV export, retry, page rendering and about fifteen forwarding methods) is deleted. Its work now lives in six classes:
  - `AIPS_History_Controller`: the eight History AJAX endpoints (`aips_bulk_delete_history`, `aips_clear_history`, `aips_export_history`, `aips_get_history_details`, `aips_get_history_logs`, `aips_get_history_modal_html`, `aips_reload_history`, `aips_retry_generation`), with the same responses as before.
  - `AIPS_History_Page`: renders the History admin page.
  - `AIPS_History_Filters`: reads the list filters once for the page, reload and export, and holds the per-page Screen Option (moved from `AIPS_History_Modal_Builder::get_per_page`).
  - `AIPS_History_Labels`: creation-method labels, display titles and `humanize_post_type_label` (moved from the modal builder).
  - `AIPS_History_Retry_Service`: repair-in-place or regenerate for the Retry button.
  - `AIPS_History_Csv_Exporter`: the CSV export, including formula neutralizing.
- `AIPS_Ajax_Registry` maps the History actions to `AIPS_History_Controller`.
- `AIPS_History::is_generation_method()` is gone; callers compare `AIPS_History_Record_Kind::for_creation_method()` with `AIPS_History_Record_Kind::GENERATION`.
- Templates receive `$history_renderer` (an `AIPS_History_Renderer`) instead of `$history_handler`. The Templates page reads template stats from `AIPS_History_Analytics_Repository`.
- A History page request with `paged=0` now shows page 1.
- The campaign scope added in #2308 moved with the code: `AIPS_History_Filters` reads `campaign_id`, the History page, reload and export pass it to the repository and the stats, and the campaign detail page's History tab calls `AIPS_History_Page::render()` with `campaign_id` and `is_embedded`.

### Fixed
- Campaign detail tabs navigate to their server-rendered content while View Session modal tabs continue switching within the modal.

### Added - Campaigns as containers (PR #2308)
- **Campaigns hold templates and schedules.** Templates link to campaigns through the new `aips_campaign_templates` pivot (one template can serve several campaigns), each link can override post status, type, author, categories, tags and article structure, and campaigns carry a content goal, prompt directives and defaults that generation applies after template overrides.
- **Campaign workspace:** the campaign page has Overview, Templates, Schedules, Directives & Defaults, Generated Posts and History tabs, with pause, resume, duplicate, archive, restore and delete. Duplicating a campaign also copies its templates' integration mappings and images.
- **Campaign schedules:** a schedule can belong to a campaign and either rotate through the campaign's active templates (`campaign_rotate`, one template per run, tracked in `aips_schedule.campaign_template_cursor`) or run all of them (`campaign_all`). Both work for inline runs and large background batches.
- **Run All Templates Now** generates one post per active campaign template, one template per request, with a per-campaign lock (`aips_run_campaign_all_templates`; error `campaign_run_locked` while a run is in progress).
- **Topic silos per campaign:** campaigns can name a pillar post; newly published campaign posts queue an inbound link suggestion from it, and the Silos page filters by campaign.
- **Migration 3.11.0** moves `aips_templates.campaign_id` into the pivot, drops that column, and adds the campaign silo and schedule cursor columns. See `docs/MIGRATIONS.md`.

### Changed - Campaigns
- Deleting a campaign keeps its history records, so generated posts stay attributed; campaigns with generated posts can only be archived.
- Linking a template that is already linked returns `already_linked` instead of replacing the link and its overrides.
- Saving a schedule from the schedules page keeps its campaign, blackout dates, time window, day preferences and season end date unless the form sends them.
- AI Assistance history reads apply the retention period themselves, so expired suggestions stay hidden while the hourly cleanup has not run.
- A `campaign_rotate` schedule whose run goes through the batch queue moves to its next template when the last slice finishes, so a failed run retries the same template.
- The campaign wizard's "Use existing template" links that template instead of copying it, and keeps the wizard's post status, type, category, tags and author as campaign overrides. A template that no longer exists stops the wizard with `campaign_template_not_found`.

### Changed - History modal builder split into focused classes
- `AIPS_History_Modal_Builder` (1,509 lines) now only assembles the modal payload; the payload it returns is unchanged. The work moved to `AIPS_History_Display_Logs_Builder` (log normalization, AI request/response pairing, filter counts), `AIPS_History_Trigger_Resolver`, `AIPS_History_Run_Summary_Analyzer`, `AIPS_History_Modal_Overview_Builder` (header, summary, detail cards, metrics, suggested action), `AIPS_History_Timeline_Builder`, `AIPS_History_Json_Tree_Renderer`, and the static helpers `AIPS_History_Ai_Phase` and `AIPS_History_Display_Format`.
- Removed the modal builder's unused repository constructor argument, its public `build_history_timeline_data()`, `analyze_history_modal_summary()`, `extract_history_trigger_info()` and `format_duration_for_display()`. `AIPS_History_Controller` builds the modal builder with no arguments, and tests use the new classes directly.

### Fixed - Content Intelligence scan controls (issue #2493 follow-up)
- **Resume Now resumes the scan**, and the scan also resumes on its own when an auto-cooldown runs out. Before, Resume Now only hid the banner.
- **Start Scan toggles to Pause Scan** while a scan runs. The Pause button never appeared because jQuery `show()` cannot override the `aips-hidden` class.
- **Pause keeps its place:** the scan's position is stored on the server (`AIPS_Indexer_Scan_State`), so Resume continues after a pause, a cooldown, a reload or from another tab.
- **Every open tab follows the scan** over the Heartbeat API (counts, Pause/Resume button, cooldown banner), and only one tab drives it. New AJAX action `aips_indexer_pause_scan` pauses it from any tab.
- **Vector Model card** shows the configured model and size instead of the first model stored in the table.
- **Separate rate-limit windows:** embeddings and text generation each get their own window of Max Requests per Window, so a re-index cannot use up text generation's budget. The text window keeps the old transient.
- Re-index All Content now starts only after the clear finishes, and Clear Index asks for confirmation again (the click event had been read as "skip confirmation").

### Added - Monetization analytics, statistics modals and CSV export (issue #2507)
- **Analytics view** in Monetization: 7/30/90-day or custom UTC date range, KPI cards (ad impressions, clicks split into ad and affiliate, ad CTR, conversions, estimated revenue, EPC, ad RPM), a daily trend chart, and sortable ad-set and offer tables built only from recorded events, with loading, error and empty states and a "How this is measured" note.
- **Statistics modals:** `AIPS.MonetizationAnalytics.openAdSetStats(id, name)` and `openOfferStats(id, name)`, opened by any `.aips-ad-set-stats-btn` or `.aips-afl-offer-stats-btn`; offer rows now have a Stats button. They use the same range as the Analytics view.
- **New AJAX actions:** `aips_attribution_offer_stats` (clicks, conversions, revenue, EPC, daily trend for one offer) and `aips_attribution_export_csv` (streamed CSV of the active range, one row per ad set and offer: `type, id, name, impressions, clicks, ctr, conversions, revenue, epc, range_start, range_end, generated_at_utc`; cells starting with `= + - @`, tab or CR are prefixed with `'`).
- Every attribution endpoint accepts `days` or `start_date` + `end_date` (Y-m-d, UTC, at most 366 days) and returns the resolved `range`. Preset ranges now start at 00:00 UTC, so they line up with the daily buckets.

### Changed - Attribution metrics report unavailable values as null (issue #2507)
- `aips_attribution_metrics`, `aips_attribution_analytics` and `aips_attribution_ad_set_stats` return `null` instead of `0` for CTR, EPC and RPM when the denominator is zero, and for revenue when no conversion was recorded.
- CTR is ad-set clicks over ad-set impressions; affiliate clicks are no longer counted against ad impressions. EPC is offer revenue over offer clicks. RPM is ad-set revenue over ad impressions (ad RPM, not page RPM). `total_impressions` counts only impressions tied to an ad set.
- Totals add `ad_clicks`, `offer_clicks`, `ad_conversions`, `offer_conversions`, `ad_revenue`, `offer_revenue` and `ctr`; ad-set rows add `conversions`, `revenue` and `rpm`; daily rows add `ad_clicks`, `offer_clicks` and `conversions` and cover every day of the range.
- A failed nonce check on attribution endpoints now answers HTTP 403 with code `invalid_nonce` (it was HTTP 200 with code `403`).

### Added - Ad configuration administration (issue #2499)
- **Ads view in Monetization:** a new "Ads" sub-view lists ad-slot profiles and lets you add, edit and delete them. The profile form covers every setting, including max uses of one ad set per post (`max_per_set`, 0 = no limit), repeat spacing (`repeat_spacing`, 0 = back-to-back allowed), paragraphs before the first ad, keeping ads away from the post end and from other monetization, and a day-of-month picker for `allowed_days_of_month`. Deleting a profile warns that its ad sets and their tracked links go with it, and also removes those ad sets' click and impression rows from `aips_affiliate_clicks`, as deleting a single ad set does.
- **Ad sets per profile:** open a profile to manage its ad sets: HTML snippets (saved through `wp_kses_post`, previewed in a sandboxed frame) or Media Library banner images with a destination URL, weight and active switch. Image ads show their tracked `/go/ad-<id>` link with a copy button; a failed redirect sync is shown as a warning. Each row has a Stats button (`.aips-ad-set-stats-btn`) for the ad analytics view.
- `aips_ad_sets_list` now returns `tracked_url` for each ad set (empty unless a live `/go/ad-<id>` redirect exists).
- **Template and schedule selectors:** the template wizard and the schedule form have an "Ad-slot profile" select. A schedule's profile overrides its template's; "Use template's profile" keeps the template's. Schedule rows carry `data-ad-slot-profile-id` so editing or cloning keeps the override.
- New `assets/js/admin-ad-config.js` (`AIPS.AdConfig`) and `assets/css/admin-ad-config.css`, loaded only on the Monetization tab, which now also loads the Media Library.
- **ads.txt management:** an ads.txt card in the Ads view edits the site's ads.txt, checks it line by line against the IAB ads.txt 1.1 format and serves it at `/ads.txt` once "Serve this file" is switched on (off by default). Errors (fewer than three fields, an advertising-system field that is not a plain domain, a relationship other than DIRECT or RESELLER, an empty `contact` value, an empty or non-domain `subdomain`/`inventorypartnerdomain`/`ownerdomain`/`managerdomain` value, more than 64 KB) block saving; warnings (unknown variables, duplicate sellers, extra fields, no seller records) do not. Line endings are normalized to LF and a UTF-8 BOM is removed.
- `/ads.txt` is answered on `parse_request` for an exact GET or HEAD request, as `text/plain; charset=utf-8` with `Cache-Control: public, max-age=300`. Nothing is served while the switch is off, when the saved file is empty, or when the site's home URL is not at the domain root (subdirectory installs and subdirectory multisite sub-sites); the card says so. An `ads.txt` file on disk, which the web server sends before WordPress runs, is detected and reported.
- New `AIPS_Ads_Txt_Service` and `AIPS_Ads_Txt_Controller` with `aips_ads_txt_get`, `aips_ads_txt_validate` and `aips_ads_txt_save`. The content and the switch are stored in the non-autoloaded options `aips_ads_txt_body` and `aips_ads_txt_enabled`.
- A failed nonce check on the ad configuration and attribution actions now answers with HTTP 403 and code `invalid_nonce`, like a missing capability does. It used to answer HTTP 200 with the number 403 as its code.

### Added - Monetization blocks administration (issue #2499)
- **Blocks view in Automations > Monetization:** lists monetization blocks with type, placement, category/keyword matching and status, with loading, empty and error states, enable/disable, and delete behind a confirmation.
- **Create/edit modal:** name, type, placement, active flag, categories and keywords, plus type-specific settings: comparison rows (add, remove, reorder), lead capture heading/text/button, WooCommerce cross-sell product and fallback, and paywall teaser heading/button.
- **WooCommerce product search:** new read-only `aips_monetization_wc_products` action (uses `wc_get_products()`); without WooCommerce it answers `available: false` and the modal shows a notice and the fallback fields only.
- **Rendered preview:** new read-only `aips_monetization_block_preview` action renders the unsaved block through `AIPS_Monetization_Block_Service::render_block()` and never saves; the modal shows it in a sandboxed iframe.
- **Validation:** `aips_monetization_block_save` now rejects unknown block types and placements instead of silently saving a different block.
- A failed nonce check on the monetization block actions now answers with HTTP 403 and code `invalid_nonce`, like a missing capability does. It used to answer HTTP 200 with the number 403 as its code.
- New `templates/admin/partials/monetization-blocks.php`, `assets/js/admin-monetization-blocks.js` and `assets/css/admin-monetization-blocks.css`, loaded only on the Monetization tab.

### Added - Monetization lifecycle wiring (issue #2480)
- **Product JSON-LD on the frontend:** `AIPS_Schema_Jsonld_Service` now prints its `<script type="application/ld+json">` in `wp_head` on singular views of published, non-password-protected posts that have product custom fields. The new `aips_output_product_jsonld` filter (default `true`) turns it off per post. It defaults to `false` on `product` posts when WooCommerce or Yoast WooCommerce SEO is active, and on posts with a Rank Math Product schema, because those plugins print their own. New `aips_product_jsonld_schema` filter adjusts the schema.
- **JSON-LD fields:** `description` (excerpt, or the start of the content), `image` (featured image), `url`, `availability` (only when the `availability` field maps to a schema.org value) and `priceValidUntil` (from `offer_expires_at`). The JSON is encoded with `JSON_HEX_TAG | JSON_HEX_AMP`, so a value containing `</script>` cannot break out of the tag.
- **Deal expiration cron:** new hourly `aips_process_offer_expirations` hook in `AIPS_Cron_Registry` (cleared on deactivation with the other plugin hooks). It starts an `offer_expiration` batch job when work is waiting; the job processes published posts whose `offer_expires_at` has passed, 50 rows per slice (`aips_offer_expiration_batch_size`), and keeps its progress in the job payload. Processed posts are marked with `_aips_offer_expired_at` / `_aips_offer_expiry_action`, so repeat runs change nothing. Outcomes are logged. New `aips_offer_expired` action.
- **Expiry parsing:** digits are a Unix timestamp; `YYYY-MM-DD` is valid through the end of that day in the site timezone; `YYYY-MM-DD HH:MM[:SS]` is site time unless it carries `Z` or an offset. Other values are treated as invalid and never expire a post.
- **Fallback validation:** `fallback_offer_id` must be an existing, enabled affiliate offer with a URL that is not one of the post's own injected offers. With a valid fallback, links to the retired offers in that post's content are rewritten to the fallback's public (`/go/`) URL and `_aips_affiliate_injected` is updated. An invalid fallback is logged and the no-fallback policy applies.
- **Expired deals get no new offers:** post-save affiliate injection (`AIPS_Affiliate_Links_Service::inject_for_post()`) and the retroactive suggestion scan skip expired deal posts.
- **Offer-to-offer replacement rewrites content:** `aips_affiliate_replace_offer` now goes through `AIPS_Affiliate_Links_Service::replace_offer()`. Besides `_aips_affiliate_injected`, it starts the existing affiliate URL replacement job for the source offer's `/go/` and raw URLs (`rewrite_content`, default true), supports `dry_run` for affected counts, and refuses a disabled target offer.
- New setting `aips_offer_expiry_unpublish` (Settings > Monetization > Deal Expiration, default off).
- **Offer-level expiry columns:** `aips_affiliate_links` gains `expires_at` (DATETIME, UTC, NULL = never expires), `fallback_offer_id` (NULL = none) and an `expires_at` index. `aips_affiliate_links_create` / `aips_affiliate_links_update` accept `expires_at` (`YYYY-MM-DD`, valid through that day, or `YYYY-MM-DD HH:MM`, both in the site timezone; empty clears) and `fallback_offer_id` (must exist, be enabled, not be the offer itself, and its fallback chain must not lead back to the offer or exceed 10 offers; empty or 0 clears). Each is only changed when sent. List, get, create and update responses return `expires_at` (UTC) plus `expires_at_site`, `expires_at_display`, `is_expired` and `fallback_offer_id`.
- **Expired offers are not injected:** offers whose `expires_at` has passed are skipped by tag injection, generation-time offer selection, global fallbacks, the retroactive scan and applying staged suggestions. An expired pinned template/author override is replaced by the first usable offer on its fallback chain. Offer replacement refuses an expired target.
- **Offer expiry in the job:** the same `offer_expiration` job also walks expired offers in bounded slices. Posts that still record an expired offer in `_aips_affiliate_injected` have its links rewritten to the first enabled, non-expired offer on its fallback chain; without one, content is left unchanged and the post is marked in `_aips_expired_offers` (drafted only when `aips_offer_expiry_unpublish` is on). Repeat runs change nothing. New `aips_affiliate_offer_expired_in_post` action. Offers and click attribution are never deleted or rewritten.
- **Offer form expiry fields:** the offer modal has an **Expires** date and time (site timezone, empty = never) and a **Fallback Offer After Expiry** picker listing the other offers (disabled ones cannot be picked). Saved on `aips_affiliate_links_create` / `_update` as `expires_at` and `fallback_offer_id`; on update each is sent only when changed. Offer rows show an **Expired** or **Expires …** badge.

### Changed - Monetization lifecycle behaviour (issue #2480)
- **No unpublishing by default:** an expired deal post without a valid fallback is now marked expired and stays published with its content untouched. It is moved to draft only when `aips_offer_expiry_unpublish` is on. Before, `process_post_expiration()` always drafted it.
- **`offer_expires_at` is kept** after a fallback swap (it was deleted before); the processed marker replaces it as the idempotency guard.
- **No invented JSON-LD values:** `priceCurrency` no longer defaults to `USD`, so an Offer is emitted only when both a numeric `price` and a 3-letter `currency` are set. `availability` no longer defaults to `InStock`. `aggregateRating` needs both `rating` and `rating_count` (it no longer fakes a count of 1) and no longer asserts `bestRating` 5 / `worstRating` 1. A post with neither an Offer nor a rating gets no Product markup, and an expired deal's Offer is omitted.
- **Offer Expiration on Background Processes:** the expiry sweep runs on the batch job system (`AIPS_Job_Registry::TYPE_OFFER_EXPIRATION`) instead of options and a lock. It is listed on the Background Processes page and in the admin bar with progress, Start, Pause/Resume and Stop, like the other jobs. Only one job is open at a time, and a paused job holds back the hourly run. An offer whose posts are all handled is recorded in the new `expiry_swept_sig` column, so later runs skip it until its expiry date or fallback changes. The offer pass now pages by rows read rather than matches found, so a post whose meta only looks like the offer no longer ends a pass early.
- **Version 3.10.0 and migration:** `migrate_to_3_10_0()` confirms the new `aips_affiliate_links` columns (including `expiry_swept_sig`) and index after dbDelta, removes the old `aips_offer_expiration_cursor` and `aips_offer_expiry_state` options, and syncs recurring cron schedules, so sites upgrading in place get the hourly `aips_process_offer_expirations` event.
- **Expired fallback offers on deal posts:** a deal post whose `fallback_offer_id` has itself expired now uses the first usable offer on that offer's fallback chain; `validate_fallback()` rejects an expired offer (`aips_fallback_expired`).
- **URL replacement keeps backslashes:** `AIPS_Affiliate_Url_Replace_Process` now slashes content before `wp_update_post()`, so escapes such as `\u0026` in Gutenberg block attributes survive. Its matching logic is exposed as `replace_url_in_content()`.

### Added - Affiliate offer administration (issue #2499, slices 1-3)
- **Affiliate Links v2 fields in the offer modal:** promo code, preferred anchors, injection mode (`ai_only` / `fallback_only` / `hybrid`) and cloak slug, with a `/go/<slug>` preview and copy button.
- **Associated Posts modal:** a paginated list of posts that carry an offer, with edit and view links, backed by `aips_affiliate_offer_posts` (rows now include `edit_link` and `view_link`).
- **Orphaned offers:** scan for posts that still reference deleted offers and move them to a live offer, using `aips_affiliate_orphans_scan` and `aips_affiliate_replace_offer`.
- Ported from the three slice PRs (#2515, #2517, #2518) that were merged into `feat/monetization-admin-2499` but never reached `main`.
- **Monetization sub-views:** each view in the Monetization tab is now a `.aips-monetization-view` panel with a `data-view`, and switching views fires `aips:monetization:view` so later views (ad configuration, blocks, analytics) can load their own scripts.

### Fixed - Retroactive Suggestions Queue never opened (issue #2499)
- The Monetization tab's view switcher called `.show()` on panels hidden with `.aips-is-hidden`, which is `display: none !important`, so the Suggestions Queue and its Scan button stayed hidden. The switcher now toggles the class.
- Offers saved without the optional label showed as "(unnamed #ID)" in the Monetization analytics overview. `AIPS_Attribution_Repository::get_stats_by_offer()` now falls back to the offer's tag when its label is empty.

### Added - Embeddings model picker and re-index warnings (issue #2493)
- **Available models in Settings:** the Embeddings Model field now suggests the embedding models your WordPress AI connectors advertise (via the AI Client model registry, cached for an hour), plus presets for `gemini-embedding-2`, `gemini-embedding-001`, `text-embedding-3-small` and `text-embedding-3-large`. Any model ID can still be typed.
- **Where embeddings run:** under the model field, a notice says whether embeddings run on a WordPress AI connector, fall back to AI Engine while text uses WordPress AI, or cannot run at all.
- **Vector size guidance:** Vector Dimensions shows the selected model's supported range and recommended sizes, and warns when the value is out of range.
- **Model change detection:** Content Intelligence now raises its re-index banner when stored vectors were made with a different model than the active one, not only when dimensions differ. `aips_indexer_get_status` returns `stored_models`, `active_model` and `model_mismatch`.
- New `AIPS_Embeddings_Model_Catalog` and `AIPS_Embeddings_Model_Field`; filters `aips_embeddings_model_presets` and `aips_embeddings_model_registry`.

### Fixed - Embeddings use WordPress AI connectors natively (issue #2493)
- **Native WordPress AI embeddings:** `AIPS_WP_AI_Client_Provider::generate_embedding()` now calls `wp_ai_client_embedding()` (WordPress 7.2+) on the first allowed, configured connector that supports the configured embeddings model, with the same failover and connector cooldown rules as text. Before, it probed the prompt builder (which has no embeddings method) with an empty prompt and always fell back to AI Engine, so embeddings kept going to OpenAI after text moved to Gemini.
- AI Engine is now only a fallback when no connector supports the model natively (for example `text-embedding-3-small` with only the Google connector). A connector that supports the model and then fails throws its error instead of silently switching to AI Engine.
- `AIPS_Embeddings_Service` passes `aips_embeddings_dimensions` to the provider and includes it in the raw-vector cache key, so a size change cannot return old-size vectors. AI Engine ignores the dimensions parameter.
- New filter `aips_wp_ai_client_embedding_builder` for supplying a prebuilt embedding builder.

### Fixed - Embedding failures no longer block text generation (issue #2493)
- **Separate circuit breaker for embeddings:** `AIPS_Resilience_Service` now keeps one breaker per capability (`text` for text/JSON/images, `embedding` for embeddings). An OpenAI 429 or `insufficient_quota` on an embedding call opens only the embeddings breaker, so text generation on another provider (for example Gemini) keeps running. The text breaker keeps the old `aips_circuit_breaker_state` transient, so existing state carries over.
- `is_blocking()`, `check_circuit_breaker()`, `record_success()`, `record_failure()`, `get_circuit_breaker_status()` take an optional capability (default `text`). `reset_circuit_breaker()` with no argument resets every breaker. New `get_all_circuit_breaker_statuses()`.
- `aips_circuit_breaker_opened` / `aips_circuit_breaker_closed` payloads include `capability`; embedding events use their own dedupe keys. Closing the embeddings breaker no longer schedules a missed-run catch-up.
- System Status shows a row per breaker with its own Reset button. Breaker notifications say which requests are blocked.
- Embedding errors are now parsed by the provider that served the call instead of the text provider.

### Added - Affiliate Marketing Links & Generation-Time Monetization
- **Generation-Time AI Link Injection:**
  - Extended `AIPS_Prompt_Builder_Post_Content` to assemble structured affiliate instructions, anchor keywords, and custom prompt guidance when an offer is resolved for the generation context.
  - Added hybrid safety net in `AIPS_Post_Generation_Strategy` that inspects model content, automatically normalizes `rel="nofollow sponsored"` and `target="_blank"`, injects fallback CTA blocks if omitted by the model, and renders FTC disclosure banners (top or bottom).
- **Multi-Factor Offer Matching & Pinned Overrides:**
  - Enhanced `AIPS_Affiliate_Links_Repository` with multi-factor matching across tags, keywords, and category IDs, plus global fallback offers.
  - Added optional pinned `affiliate_link_override_id` on Templates and Author personas (`AIPS_Template_Context` & `AIPS_Topic_Context`).
- **Retroactive Suggestions Queue & Background Scan:**
  - Added `aips_affiliate_link_suggestions` table and repository (`AIPS_Affiliate_Link_Suggestions_Repository`).
  - Added `AIPS_Affiliate_Scan_Process` background job worker (`AIPS_Job_Manager`) to analyze existing published posts and stage inline link suggestions with review, single-click approve, and bulk actions.
- **Mass URL Replacement & Link Index Synchronization:**
  - Added `AIPS_Affiliate_Url_Replace_Process` to batch mass-update published posts and synchronize `aips_link_index` when an affiliate URL changes.
  - Added in-modal URL change detector that prompts admin when editing an offer with published links.
- **Content Hub: Monetized Posts List Table:**
  - Added "Monetized Posts" sub-rail under Content Hub powered by `AIPS_Monetized_Posts_List_Table`, allowing filtering by offer, search, link details, and click metrics.
- **Monetization Settings Tab:**
  - Added dedicated "Monetization" tab in plugin Settings (`aips-settings`) exposing FTC disclosure controls, notice placement, maximum links per post, and sponsored rel attributes.

### Fixed
- **Research gap generation notice:** Preserve the generated-topic success message when navigating to Trending Topics, with a translated fallback if session storage is unavailable.
- **Admin flyout review follow-ups:** Retain compact section links on touch layouts, prevent Escape focus restoration from reopening the panel, and document the flyout and Link Report JavaScript modules.
- **Author Topic Generation Skipped Days on Provider Outages:**
  - `AIPS_Author_Topics_Scheduler::generate_topics_for_author()` no longer advances an author's topic slot when generation fails with a system-wide error (quota exhausted, rate limit, open circuit breaker, missing connector). The due slot is retried on the next hourly `aips_generate_author_topics` tick, and the catch-up in `calculate_next_run()` keeps the time of day once a run succeeds. Author-specific failures still advance the schedule.
  - `AIPS_Author_Post_Generator::is_systemic_generation_error()` also stops an author post batch when a plain-text provider 429, 5xx or timeout arrives as `generation_failed`, using the same message check as `AIPS_AI_Error_Classifier`.
- **Template Code Samples Failed the Placeholder Check:**
  - `AIPS_Generation_Component_Validator::has_unresolved_placeholders()` now ignores `{{ }}` inside `<pre>`, `<code>` and Markdown code, so Blade, Twig and Vue samples in generated posts no longer fail quality validation as `unresolved_placeholders`. A leaked template variable in prose is still flagged.
  - `AIPS_Template_Processor` now replaces template variables written with spaces inside the braces, such as `{{ topic }}`.
  - Code stripping applies to post content only; titles, excerpts and slugs keep the strict check. A spaced `{{ title }}` in a custom slug prompt still resolves to the article title.
- **Affiliate Links Mapping Modal Styling:**
  - Fixed transparent floating modal in Automations / Monetization by replacing missing CSS classes with native `.aips-modal-overlay` and `.aips-modal-large` structures.

### Removed
- **Telemetry and Cache Monitor:** Removed the Telemetry collection/UI/pruning subsystem and the Cache Monitor admin UI, AJAX, cron, and cache-index tables. Upgrades stamp **3.8.1** and drop `aips_telemetry`, `aips_cache_index`, and `aips_cache_events` (including sites already on 3.8.0); Diagnostics Refresh System no longer lists telemetry prune/purge or cache-monitor maintenance tasks. The remaining database-prune cron now reads `aips_db_prune_interval`.

### Added
- **Background Jobs panel (issue #2455):**
  - Diagnostics → Background Processes now lists every background job (`wp_aips_jobs`) in one **Jobs** panel below the Processes table, replacing the two duplicate static "Recent runs" and "Background Jobs (Unified Infrastructure)" tables.
  - Status pills with counts (All, Open, Running, Pending, Paused, Failed, Completed, Stopped), job type and group filters, search by job ID prefix or error text, and pagination. Filters are kept in the URL.
  - Per-job **Details** (full error, payload and result JSON), **Retry** for failed jobs and **Stop** for open jobs (same wording as the Processes table). Failed schedule runs (`schedule_post_generation`) get no Retry button: re-running one starts the schedule over and can create duplicate posts (filter: `aips_jobs_non_retryable_types`). Job types not managed by `AIPS_Job_Manager` (such as the Link Index Scan backfill) are read-only and refused server-side.
  - **View jobs** link on each job-backed process row filters the panel to that process's jobs. Rows update over the existing Heartbeat; no extra polling.
  - New `AIPS_Background_Jobs_Controller` (`aips_jobs_query`, `aips_jobs_get`, `aips_jobs_cancel`, `aips_jobs_retry`); `AIPS_Job_Repository` filters accept multiple statuses/types, a `search` term, and filtered status counts.
- **Post generation ceilings:** Added configurable hourly, daily, weekly, and 30-day limits for selected post types and statuses. Atomic in-flight reservations ensure overlapping scheduled runs cannot both consume the final available slot.
- **Diagnostics Logs Viewer:**
  - Added dedicated **Logs** rail tab to the Diagnostics Hub (`admin.php?page=aips-diagnostics&tab=logs`) and registered an administrative redirect shortcut (`admin.php?page=aips-logs`).
  - Implemented a master-detail layout with human-friendly date titles, file sizes, timestamps without seconds, and active status in the sidebar.
  - Implemented multi-level filtering (All, Error, Warning, Info, Debug) allowing multiple log levels to be viewed simultaneously.
  - Redesigned toolbar with unified Auto-Refresh button group, compact line limits (100–2,000 entries), native segmented Formatted/Raw switch, live keyword search, clipboard copying, and direct full file download streaming.
  - Added log management actions with confirmation dialogs supporting both emptying (truncating to 0 bytes) and deleting log files from disk.
  - Added path traversal guards, strict regex validation, capability checks, and comprehensive unit tests in `Test_AIPS_Diagnostics_Logs.php`.

### Fixed
- **Background process polish (issue #2439, H-11/H-12/H-15):**
  - Enforce a per-run AI call budget (`ai_budget` payload) in author topic embeddings and internal links indexing: a slice caps its work to the remaining budget and pauses the job once the budget is reached while items remain, clearing the exhausted budget on explicit resume. Budget consumption counts provider calls (successful items **and** genuine failures), not successes alone, so a run no longer overshoots its budget when items fail; rate-limit/exhaustion stalls never consume budget.
  - Expose `can_rebuild_all` in the Relationships Recompute snapshot and the Background Processes controller so the "Rebuild all" button stays available when no posts are missing relationships but indexed posts exist.
  - Harden the Planner's synchronous bulk-generate hard-limit rejection (`ajax_bulk_generate_now()`): the "Too many topics selected" error now also requires that no posts were generated, so a future soft limit mode cannot wrongly report a rejection and discard generated posts.
- **Template settings persistence:** Template descriptions and affiliate link injection now persist through template creation and updates. Slug generation and its prompt are also forwarded through the template save service.
- **Background Processes mobile layout:** Stack Processes and Recent runs table cells with translated field labels at widths up to 782px, allowing long text to wrap and keeping action buttons accessible on phones.
- **Settings dropdowns after the Settings refactor:** restored choices to empty select and multiselect controls, retained saved values when dynamic choices disappear, and kept custom-rendered field descriptions in the shared renderer.
- **Summarized Notification Digest Batching & Settings Persistence:**
  - Enabled the summarized digest by default in the settings registry and DevStackTips setup script, batching frequent transactional emails.
  - Added post ID deduplication and automatic post_generated to post_ready_for_review upgrades for draft posts in AIPS_Notifications::enqueue_digest_notification().
- **Template voice lost on edit:** the template wizard did not restore the saved voice, so opening a template and saving it reset `voice_id` to "No Voice". The voice is now selected when the template loads, and stays selected when the voice list arrives later or a voice search filters it out.
- **Failed content runs hide the cause:** when the post content request fails, the History run and the returned `WP_Error` now carry the provider's reason (`cause_code`, `cause_message`, e.g. `rate_limit_exceeded`) instead of only "Post generation failed before a usable Post Content could be created."
- **Author batches after a system-wide error:** an author post batch stops after `rate_limit_exceeded`, `circuit_breaker_open`, `ai_unavailable` or `no_connector` instead of failing every remaining topic. The remaining topics stay approved for the next run (filter: `aips_author_batch_stop_error_codes`).
- **Author topic auto-approval stalls:** a topic whose niche relevance cannot be measured (embeddings unavailable) now stays pending even when the fallback is `rejected`. Each topic-generation run re-checks up to 20 pending topics that never got an auto-approval decision, or whose relevance could not be measured (`AIPS_Author_Topics_Generator::recheck_pending_auto_approval()`, filter: `aips_author_topic_approval_recheck_limit`).
- **Generation Strategy Xray follow-ups (issue #2400 / PR #2413):**
  - Variant JSON parsing now uses `AIPS_JSON_Extractor` and ignores nested non-scalars instead of calling `trim()` on arrays/objects.
  - Content regeneration injects the same `build_content_context` AI Engine channel as initial generate.
  - Internal-link insertion locations use text generation plus JSON extraction for every `AIPS_AI_Service_Interface` implementation.
  - Universal AI Edit regeneration failures return HTTP 200 with a generic message (details logged).
  - Admin boot no longer constructs the full generation registry from `AIPS_Editor_Directive_Service`; embeddings/AI component constructors are lazy.
  - `AIPS_Generation_Pipeline` is no longer bound as a posts-only container singleton.
  - Planner/topic/taxonomy user-facing generation errors are localized.
- **Post Components Parity & Conversational Integration:**
  - Resolved `post_slug` status tracking in `AIPS_Generator::generate_post_from_context()`, ensuring slug failures record properly in component statuses while preventing optional slug failures from inappropriately marking posts as incomplete or forcing draft status.
  - Eliminated `post_images` key pollution in posts without configured content images by checking `$context->has_content_images()` before status initialization.
  - Added zero-row guard in `AIPS_Post_Manager::reconcile_generation_status_meta_from_post()` preventing empty image collections from falsely reporting success.
  - Extended `AIPS_Partial_Generation_State_Reconciler::on_post_components_updated()` with handlers for `slug` and `post_images`, enabling full partial-generation reconciliation when saving updates from AI Edit.
  - Connected content image prompt resolution into Turn 2 of Conversational Mode and Combined Metadata Turn (`AIPS_Prompt_Builder_Post_Metadata` and `AIPS_Generator::generate_metadata_turn()`).
  - Added preview parity for Post Slug and Post Images in `AIPS_Generator::generate_preview()`.
  - Fixed shortcode leakage in `AIPS_Component_Regeneration_Service::regenerate_content()`, ensuring placeholder substitution and stripping of unplaced `[post_image index="N"]` tags during content regeneration.
- **Slug Prompt Context Cap:** Stateless slug prompts (`AIPS_Prompt_Builder_Post_Slug`) now condense the article to 3,000 characters by default (`AIPS_Prompt_Builder_Post_Slug::CONTEXT_MAX_CHARS`) instead of inheriting the 12,000 character `AIPS_Content_Digest` default, matching the title prompt's cap. A slug is three to six keywords and the title is already in the prompt, so the extra article text only inflated the request. The `aips_slug_context_max_chars` filter still overrides the cap; sites that filtered it are unaffected, and sites that relied on the old default now send at most 3,000 characters of context. Conversational runs are unchanged (issue #2405).

### Added
- **Interactive "Processing" UI State Infrastructure:**
  - Introduced `.aips-processing-overlay` and `.aips-row-processing-indicator` CSS in `admin.css` and `admin-post-review.css` featuring frosted-glass backdrop, Dashicon spinner animations (`.aips-spin`), status labels, and green checkmark `.is-success-flash` completion transitions.
  - Added reusable `AIPS.Utilities.setItemProcessing($elements, isProcessing, options)` and `AIPS.Utilities.finishItemProcessing($elements, isSuccess, options, onComplete)` helpers in `utilities.js` providing multi-tiered visual state handling for cards, panels, and table rows (`tr`).
  - Integrated the processing state into `admin-post-review.js` for Pending Review bulk publish, bulk delete, bulk regenerate, and single item actions in both Card and List views.
  - Integrated the processing state into `authors.js` for Author Topics bulk actions, queue generation, and single topic publish/generate.
  - Integrated the processing state into `admin-history.js` for bulk delete, clear processing runs, and single retry generation.
  - Registered localized processing strings across `aipsUtilitiesL10n`, `aipsPostReviewL10n`, `aipsAuthorsL10n`, and `aipsHistoryL10n` in `class-aips-admin-assets.php`.
- **Deterministic Developer Data Seeder Tooling (`seed-dev-data`):**
  - Added `scripts/seed-dev-data.sh` and `ai-post-scheduler/bin/dev-seeder-runner.php` allowing developers to seed deterministic dummy data (Templates, Pending Review posts, Published posts, Authors, Topics) for UI testing without making external AI API calls.
  - Added realistic JSON fixtures in `ai-post-scheduler/bin/fixtures/` and integrated the `make seed-dev-data` target with `--clean`, `--preset`, `--count`, and `--include` options.
- **Refactor Background Callers onto AIPS_Job_Manager (Issue #2390):**
  - **Slice 1:** Retired `AIPS_Bulk_Batch_Processor` and `AIPS_Bulk_Batch_Job_Store` onto `AIPS_Job_Manager` with registered job types `bulk_post_generation` and `bulk_post_publish`. Migrated bulk generation slice execution and all callers (`AIPS_Autolink_Run_Service`, `AIPS_Link_Index_Service`, `AIPS_System_Totals_Repository`, `AIPS_System_Diagnostics_Service`) to `AIPS_Job_Repository`. Added database migration `migrate_to_3_8_0()` copying in-flight records from `wp_aips_bulk_batch_jobs` into `wp_aips_jobs` while retaining the legacy table for historical data safety.
  - **Slice 2:** Retired `AIPS_Schedule_Processor` into `AIPS_Schedule_Generation_Service` integrating directly with `AIPS_Job_Manager` slice execution. Updated `AIPS_Scheduler` to dispatch staggered background post generation jobs (`schedule_post_generation` and `schedule_batch_slice`). Moved legacy hook `aips_process_single_due_schedule` to `AIPS_Cron_Registry::get_legacy_hooks()`.
  - **Slice 3:** Retired legacy `AIPS_Managed_Background_Process` hierarchy and adapters, copying known in-flight `wp_aips_background_processes` records into `wp_aips_jobs` via `migrate_to_3_8_0()` while retaining the legacy table schema. Extracted domain services `AIPS_Author_Embeddings_Service`, `AIPS_Internal_Links_Indexing_Service`, and `AIPS_Relationships_Recompute_Service` as native job slice handlers. Unified background process observability and controls in `AIPS_Background_Processes_Controller` and migrated `AIPS_Author_Topics_Controller`, `AIPS_Internal_Links_Controller`, `AIPS_Similarity_Evaluator`, `AIPS_Admin_Bar`, and Heartbeat handler onto `AIPS_Job_Manager`.
- **Settings Subsystem Architecture Refactoring (`AIPS_Settings_Registry`, `AIPS_Setting_Definition`, `AIPS_Settings_Form_Renderer`, `AIPS_Settings_Manager`) (issue #2392):**
  - Introduced `AIPS_Setting_Definition`: strongly typed metadata value object defining option keys, types, defaults, tabs, sections, labels, descriptions, control types, control options, sanitization callbacks, and dependencies.
  - Introduced `AIPS_Settings_Registry`: single source of truth for all plugin options, tabs, sections, and default values. `AIPS_Config::get_default_options()` now derives directly from the registry without duplicated default arrays. Bound `AIPS_Settings_Registry::class` in `AIPS_Container`.
  - Introduced `AIPS_Settings_Form_Renderer`: reusable, accessible (ARIA-compliant) component renderer for toggles, text, number, select, multiselect, secret/password with reveal toggle, textarea, and range sliders with coupled indicators.
  - Introduced `AIPS_Settings_Manager`: orchestrates WordPress Settings API (`register_setting`, `add_settings_section`, `add_settings_field`) via a generic dispatcher callback calling `AIPS_Settings_Form_Renderer`. Bound `AIPS_Settings_Manager::class` in `AIPS_Container`.
  - Streamlined `AIPS_Settings` (`class-aips-settings.php`) by delegating `register_settings()`, `register_setting_schema()`, and `get_registered_settings_args()` to the registry and manager, reducing procedural boilerplate by ~2,000 lines while preserving 100% backward compatibility.
  - Updated `templates/admin/settings.php` to derive rail navigation tabs directly from `AIPS_Settings_Registry` and dynamically render tab sections and fields, replacing ~340 lines of redundant markup.
  - Pruned over 120 repetitive inline HTML field callbacks from `AIPS_Settings_UI`, retaining bespoke callbacks for niche settings (AI connectors priority list, Google Search Console credentials, quota meters, digest actions, composite autolink controls) and delegating legacy callbacks dynamically via magic `__call()` to `AIPS_Settings_Form_Renderer` for backward compatibility.
  - Updated `AIPS_Settings_AJAX` to validate option keys and data types dynamically via the registry without hardcoded option lists.
  - Added comprehensive unit tests in `Test_AIPS_Setting_Definition.php`, `Test_AIPS_Settings_Registry.php`, `Test_AIPS_Settings_Form_Renderer.php`, and `Test_AIPS_Settings_Manager.php`.
- **Universal Generation Strategy & Component Framework — Phase 4 (issue #2400):**
  - Implemented `AIPS_Internal_Links_Post_Component` (`post_internal_links`) and migrated `AIPS_Editor_Link_Weave_Service` onto it.
  - Added single-call 3-variant JSON generation (`generate_variants()`) to `AIPS_Title_Post_Component`, `AIPS_Slug_Post_Component`, and `AIPS_Excerpt_Post_Component`, migrating `AIPS_Editor_Directive_Service::generate_component_variants()` onto the unified component registry.
  - Enabled Universal AI Edit across Post, Author Topic, and Campaign entities via `aips_universal_ai_edit` and `aips_get_editable_components` AJAX endpoints in `AIPS_AI_Edit_Controller` (registered in `AIPS_Ajax_Registry::$map`).
  - Refactored `AIPS_AI_Edit_Controller::ajax_regenerate_component()` to remove its hardcoded component `switch` and inline sticky-override post-meta handling in favor of `AIPS_Component_Regeneration_Service::regenerate_component()` and `resolve_and_persist_component_overrides()`.
  - Migrated `AIPS_Taxonomy_Controller::generate_taxonomy_items()` onto `AIPS_Taxonomy_Generation_Strategy` + `AIPS_Taxonomy_Suggestion_Component`, `AIPS_Planner::ajax_generate_topics()` onto `AIPS_Planner_Topic_Strategy` + `AIPS_Planner_Topics_Component`, and `AIPS_Editor_Directive_Service::apply_directive()` onto `AIPS_Content_Post_Component::rewrite_with_directive()`.
  - Migrated Tier 2 enrichment and audit services onto the unified pipeline: `AIPS_Consolidation_Service` (`AIPS_Consolidation_Generation_Strategy` + `AIPS_Post_Consolidation_Component`), `AIPS_Similarity_Evaluator::generate_gap_suggestions()` (`AIPS_Competitor_Gap_Component` under `AIPS_Research_Generation_Strategy`), `AIPS_Integration_Manager` (`AIPS_Integration_Fields_Post_Component`), `AIPS_Affiliate_Link_Inserter_Service` (`AIPS_Affiliate_Links_Post_Component`), and `AIPS_Content_Auditor_Engine` / `AIPS_Content_Auditor` (`AIPS_Content_Audit_Strategy` + `AIPS_Content_Audit_Pass_Component`).
  - Marked legacy procedural entry points in `AIPS_Generator` (`generate_title()`, `generate_excerpt()`, and raw template-object `generate_post()` usage) as `@deprecated 3.7.25` in favor of `AIPS_Generation_Pipeline` and registered components.
- **Universal Generation Strategy & Component Framework — Phase 3 (issue #2400):**
  - Added `AIPS_Campaign_Generation_Context` and `AIPS_Research_Generation_Context` in `includes/generation/`.
  - Implemented `AIPS_Campaign_Generation_Strategy`, `AIPS_Campaign_Pillar_Component`, and `AIPS_Campaign_Cluster_Component`, migrating `AIPS_Campaigns_Controller::ajax_ai_generate_campaign()` onto `AIPS_Generation_Pipeline`.
  - Implemented `AIPS_Research_Generation_Strategy`, `AIPS_Trending_Topics_Component`, `AIPS_Topic_Freshness_Component`, and `AIPS_Topic_Comparison_Component`, migrating `AIPS_Research_Service` onto `AIPS_Generation_Pipeline` with typed `*_result()` methods.
  - Registered Phase 3 components and strategies in `AIPS_Generation_Component_Registry` and `AIPS_Container`.
- **Universal Generation Strategy & Component Framework — Phase 2 (issue #2400):**
  - Added `AIPS_Pipeline_Executable_Strategy_Interface`, `AIPS_Abstract_Generation_Context`, `AIPS_Author_Topic_Generation_Context`, and `AIPS_Author_Persona_Generation_Context` in `includes/generation/` so `AIPS_Generation_Pipeline` dispatches domain strategies polymorphically.
  - Implemented `AIPS_Topic_Generation_Strategy` and concrete Topic Components (`AIPS_Topic_Title_Component`, `AIPS_Topic_Prompt_Component`, `AIPS_Topic_Keywords_Component`, `AIPS_Topic_Embedding_Component`) with history container tracking (`topic_generation`) and partial-generation status detection.
  - Implemented `AIPS_Author_Persona_Strategy` and `AIPS_Author_Persona_Component`.
  - Migrated `AIPS_Author_Topics_Generator` and `AIPS_Author_Suggestions_Service` onto `AIPS_Generation_Pipeline` with full backward compatibility and new typed `*_result()` methods, and registered Phase 2 components/strategies in `AIPS_Generation_Component_Registry` and `AIPS_Container`.
- **Universal Generation Strategy & Component Framework — Phase 1 (issue #2400):**
  - Introduced core contracts and pipeline infrastructure in `includes/generation/`: `AIPS_Generation_Strategy_Interface`, `AIPS_Generation_Component_Interface`, `AIPS_Post_Component_Interface`, `AIPS_Abstract_Post_Component`, `AIPS_Generation_Component_Registry`, `AIPS_Generation_Pipeline`, `AIPS_Post_Generation_Strategy`, and `AIPS_Component_Regeneration_Coordinator`.
  - Implemented 8 concrete Post Components in `includes/generation/components/`: `AIPS_Content_Post_Component`, `AIPS_Title_Post_Component`, `AIPS_Excerpt_Post_Component`, `AIPS_Slug_Post_Component`, `AIPS_Featured_Image_Post_Component`, `AIPS_Content_Images_Post_Component`, `AIPS_Taxonomy_Post_Component`, and `AIPS_Custom_Meta_Post_Component`.
  - Extended `AIPS_Generation_Result` with universal `$data` / `$history_id` fields, `from_data()` factory, and getters while maintaining full backward compatibility.
  - Unified `AIPS_Component_Regeneration_Service` to delegate single-component regeneration through `AIPS_Component_Regeneration_Coordinator` and `AIPS_Generation_Component_Registry`, eliminating duplicated generation logic.
  - Delegated `AIPS_Generator::generate_post_from_context()` and `AIPS_Generator::generate_preview()` through `AIPS_Generation_Pipeline` + `AIPS_Post_Generation_Strategy` with backward-compatible proxy methods, and registered framework singletons in `AIPS_Container` and `AIPS_Autoloader`.
- **Conversational & Combined Metadata Modes Optimization & Conversation Persistence:**
  - Registered `AIPS_History_Type::AI_CONVERSATION` and mapped `conversation_transcript` in `AIPS_History_Container` to store serialized multi-turn transcripts in `wp_aips_history_log`.
  - Persisted the generation transcript in `AIPS_Generator::generate_post_from_context()` before closing the conversational session.
  - Updated `AIPS_History_Repository::get_conversation_transcript_for_post()` and `AIPS_Component_Regeneration_Service::build_conversation()` to rehydrate original conversational transcripts during component regeneration, eliminating prompt drift from dynamic template variables.
  - Added graceful standalone excerpt fallback in `AIPS_Generator::resolve_generated_excerpt()` when a combined metadata turn produces a blank excerpt, preventing unwarranted draft downgrades.
  - Added combined metadata turn evaluation in `AIPS_Generator::generate_preview()` to ensure template previews match production execution.
  - Harmonized stateless slug prompt context limit in `AIPS_Prompt_Builder_Post_Slug` to 3,000 characters matching the title prompt builder.
  - Updated History Modal content to include `AI_CONVERSATION` entries in filter counts and AI Calls views, updated misleading setting copy in `AIPS_Settings_UI`, and corrected option keys in `README.md` (issue #2408, parent #2405).
- **Unified Background Job Infrastructure — Slice 3:** Connected `AIPS_Job_Manager` with `AIPS_Cron_Backend_Interface` and container DI; migrated `AIPS_Job_Dispatcher` and `AIPS_Managed_Background_Process` to `AIPS_Cron_Manager`; enhanced `AIPS_Batch_Queue_Service` and `AIPS_Bulk_Generation_Process` to clear and inspect pending ActionScheduler slices alongside WP-Cron; unified Heartbeat payload and Diagnostics UI to surface active jobs from `AIPS_Job_Manager::get_jobs()`; registered `aips_job_tick` in `AIPS_Cron_Registry` with common dispatch closure and deactivation cleanup; added comprehensive end-to-end integration tests in `Test_AIPS_Job_Integration.php` (issue #2376).
- **Unified Background Job Infrastructure — Slice 2:** Introduced `AIPS_Job_Manager` (asynchronous, synchronous, batched, and staggered dispatching, lifecycle pause/resume/cancel/retry controls, and runner tick processing with retry backoff), `AIPS_Job_Context` (time and memory budgeting guards), and `AIPS_Job_Slice_Result` (issue #2376). Registered `AIPS_Job_Manager` in `AIPS_Container`.
- **Unified Background Job Infrastructure — Slice 1:** Introduced the unified `aips_jobs` database schema via `AIPS_DB_Manager`, strongly-typed domain model `AIPS_Job_Record`, specification value object `AIPS_Job_Type`, database repository `AIPS_Job_Repository`, and declarative definition registry `AIPS_Job_Registry` (issue #2376). Registered services in `AIPS_Container`.
- **Scheduling Backend Deactivation Cleanup & Diagnostics — Slice 3:** Updated `AIPS_Cron_Manager::unschedule_all_plugin_crons()` and `unschedule_all_for_hook()` to clear ActionScheduler actions across all registered hooks and groups on plugin deactivation, guaranteeing zero orphaned actions across both backends (AS-A5). Enhanced `AIPS_System_Diagnostics_Scheduler_Provider` to surface scheduled actions across WP-Cron and ActionScheduler and display the active scheduling backend adapter in system health (AS-A7, issue #2375).
- **Scheduling Backend Call Sites & AS-A4 Fix — Slice 2:** Migrated `AIPS_Content_Indexer_Service`, `AIPS_Internal_Links_Controller`, and `AIPS_Embeddings_Cron` from opportunistic `function_exists('as_*')` checks and raw `wp_schedule_*` calls to `AIPS_Cron_Backend_Interface` and registry group constants (issue #2375). Fixed AS-A4 argument spreading defect in `AIPS_Embeddings_Cron` so that author embedding batches receive their payload array intact across both backends.
- **Scheduling Backend Adapter (`AIPS_Cron_Backend_*`) — Slice 1:** Introduced `AIPS_Cron_Backend_Interface`, `AIPS_Cron_Backend_WP_Cron` (delegating to `AIPS_Cron_Manager`), `AIPS_Cron_Backend_ActionScheduler` (ActionScheduler adapter with argument normalization), and `AIPS_Cron_Backend_Resolver` (issue #2375). ActionScheduler groups are declared centrally in `AIPS_Cron_Registry`. Bound `AIPS_Cron_Backend_Interface::class` in `AIPS_Container`.

### Changed
- **Atlas refactor skill:** open Atlas PR count is advisory (`scheduled` keeps an overridable soft cap). New `propose` mode writes Ask First designs to `.artifacts/atlas/`. Measurement covers templates, magic-number and duplicate-body signals, and `--json-out`. Scheduled runs no-op without targeted PHPUnit. Journal index: `.build/atlas/INDEX.md`. Operator handbook: `docs/ATLAS_REFACTOR.md`.
- **Unified Conversational Generation with Implied Metadata Turn:** Simplified conversational post generation so that enabling `aips_conversational_generation` automatically implies the Combined Metadata Turn by default. Deprecated the redundant `aips_conversational_metadata_turn` setting field from the settings UI (preventing accidental high-cost separate-turn configurations), while keeping the option default to `true` and filterable via `aips_conversational_metadata_turn` for programmatic customization (issue #2405).
- **Schedule Controller & Diagnostics Cron Cleanup:** Migrated `AIPS_Schedule_Controller` next-run and queue status lookups to `AIPS_Cron_Manager` and ActionScheduler visibility, updated `AIPS_System_Diagnostics_Logs_Provider` to query `AIPS_Cron_Manager`, and updated `AIPS_System_Diagnostics_Service::repair_legacy_review_notifications()` to clear legacy notifications via `AIPS_Cron_Manager::unschedule_all_for_hook()`.
- **Pure-Cron Leaf Migration — Slice 2:** Migrated `AIPS_Sources_Cron`, `AIPS_Sources_Maintenance`, and `AIPS_Schedule_Processor` (due schedule singles and batch yields) from direct `wp_schedule_*`, `wp_clear_scheduled_hook`, and `wp_next_scheduled` calls to `AIPS_Cron_Manager` methods (issue #2372).
- **Pure-Cron Leaf Migration — Slice 1:** Migrated `AIPS_Duplicate_Group_Service`, `AIPS_GSC_Keywords_Service`, and `AIPS_Publish_Linking_Service` from direct `wp_schedule_*` and `wp_clear_scheduled_hook` primitives to `AIPS_Cron_Manager` methods (issue #2372).
- **WP-Cron Core Layer (`AIPS_Cron_Registry` / `AIPS_Cron_Manager`):** Introduced a declarative registry and a single, testable WP-Cron wrapper as the one layer between the plugin and WordPress cron (issue #2369). The plugin lifecycle (`activate()`, `deactivate()`, `boot_cron()`, `boot_admin()`), `AIPS_Settings`, `AIPS_System_Diagnostics_Service`, the Diagnostics scheduler provider, and `AIPS_DB_Manager` now schedule, reconcile and clear cron hooks through this layer instead of ad-hoc `wp_schedule_*` calls. Deactivation now unschedules **every** recurring, optional, parameterised single-event, and legacy plugin hook (via `wp_unschedule_hook`), eliminating orphaned events. `boot_cron()` registers lazy dispatch closures from the registry, and the per-request `ensure_schedule()` object construction in `boot_admin()` is replaced by a lightweight drift-safety reconcile plus event-driven reconciliation. `AI_Post_Scheduler::get_cron_events()` is retained as a backward-compatible shim over the registry. (Leaf services still self-schedule in this phase; migrating their internal call sites is tracked as a follow-up.)
- **DevStackTips setup script v3** (`scripts/setup-devstacktips-content.php`): dry run by default, `apply` writes a JSON backup first, `rollback <file>` restores it. Seeds only objects that are missing and changes only v3-managed fields, so live edits are kept. Turns on AI slugs, per-template title prompts, featured and in-content AI images (no Unsplash), per-schedule article structures, template voices, source groups for every sourced template (two new groups with eight feeds), and score-based topic approval with a daily 1-post cadence for the original authors.
- Added `scripts/export-aips-snapshot.php`, a read-only WP-CLI export of the AIPS configuration and 90-day stats, and `docs/devstacktips/SNAPSHOT_ANALYSIS_2026-11-08.md`.
- Streamlined Classic and Block Editor AI Edit panels, clarified inserted candidate feedback, and aligned Insights and Internal Links panel controls.

### Performance
- **AI Prompt Bloat Optimization & Input Token Reduction:**
  - Pruned redundant `content_format` and `post_slice` diversity blocks in `AIPS_Prompt_Builder_Post_Metadata::append_diversity_blocks()` during metadata follow-up turns on established conversations, saving ~300 input tokens per post.
  - Eliminated duplicate voice content instructions in `AIPS_Prompt_Builder::build_content_context()` when called for `AIPS_Generation_Context`, avoiding redundant injection across both prompt body and AI Engine context options.
  - Reduced default article digest size in `AIPS_Prompt_Builder_Post_Title::build_base_prompt()` from 12,000 characters (`DEFAULT_MAX_CHARS`) to 3,000 characters, saving ~1,500–2,500 input tokens per post on stateless title generation requests without compromising headline relevance.

### Added
- **AI Edit Prompt Steering, Cascading Alignment & Creativity Controls:**
  - Added Split Button & Quick Steering Popover (`[Re-generate ▾]`) allowing 1-click regeneration or dropdown directive selection with quick preset chips (`Make Punchier`, `SEO Focused`, `Conversational`, `Technical & Precise`, `Concise Summary`) and custom instruction inputs across Classic Editor and Gutenberg.
  - Added Pre-Accept Checkbox ("Sync Downstream") in the Side-by-Side Diff Comparison footer: accepting a new Title or Content can automatically trigger cascading downstream regeneration of related components (e.g. Title -> Excerpt, Content -> Excerpt & Featured Image) with updated upstream context.
  - Added Collapsible Accordion ("Advanced Directives & Model") featuring AI Model dropdown selector and Temperature/Creativity slider (0.0 to 1.0) with sticky post-meta persistence per component and 1-click "Reset to Template Default".
  - Enhanced directive prompt assembly in `AIPS_Component_Regeneration_Service`, `AIPS_Generator`, and `AIPS_Editor_Directive_Service`.
- **Per-Component AI Edit Meta Boxes & Gutenberg Document Panels:**
  - Redesigned the Edit Post screen (Classic Editor and Gutenberg Block Editor) with dedicated per-component AI Edit widgets/panels for Title, Excerpt, Content, and Featured Image, replacing the disconnected candidate-only workflow.
  - Implemented the canonical AI Edit interface across every component: Re-generate action, Side-by-Side comparison slot (Current Version vs Newly Regenerated Draft) with 1-click Accept & Replace and Discard, editable view/preview, and collapsible View Revisions drawer with instant restore.
  - Retained optional multi-candidate generation ("3 Candidates") for Title and Excerpt.
- **AI Edit History & Timeline Logging Integrity:**
  - Resolved and associated post history containers across all AI Edit generation and editing operations, automatically recording discrete `ai_request` and `ai_response` logs so they appear in the post's History modal under "Technical" and "AI Calls" tabs.
  - Automatically record a `"Post {Component} regenerated via AI Edit"` timeline event upon saving or restoring any component revision, cleanly displayed in the History container "Timeline" tab as `"Post {Component} regenerated"`.
  - Added graceful fallback resolution in `AIPS_Generation_Context_Factory` for posts without explicit template or author/topic context.
- **Per-component Post Slug AI Edit:** Classic Editor and Gutenberg each have a Post Slug widget with re-generate, side-by-side compare, accept, discard, and revision restore. Accepting a slug saves `post_name` through `sanitize_title` after script and style blocks are removed, and writes a `Post Slug regenerated via AI Edit` timeline event on the post's generation history container. Regenerate-all still skips slug generation when the template or author has it disabled. An empty draft permalink does not mark an otherwise complete generation as incomplete.
- **Dedicated post slug generation:**
  - Templates and authors can opt in to an SEO slug step (`generate_slug`, `slug_prompt`) that runs with metadata generation and falls back to a title-based WordPress slug when the model returns nothing.
  - AI Edit can revise, regenerate, and restore the post slug. The tabbed modal includes a Post Slug panel with the same comparison, accept/discard, and revision flow as the other components. Gutenberg and Classic Editor AI Edit panels can generate three slug candidates and apply one to the permalink. Session details list slug requests and revisions with the other components.
  - Migration 3.7.23 adds `generate_slug` and `slug_prompt` to `aips_templates` and `aips_authors`. It is numbered after 3.7.22 so sites already on the index-consolidation release still receive the columns. 3.7.20 remains the history log index migration.
- **Featured Image for Authors & Post Content Images Component (3.7.24):**
  - Extended "Generate featured image" into Author Topic Post Generation flow with identical field options (AI Prompt, Unsplash, Media Library).
  - Extracted featured image options into a reusable partial `image-settings-field.php` and client-side repeater card template `post-image-card-template.php`.
  - Added "Post Images" as a new core post component allowing both Templates and Authors to configure and generate distributed content images up to configurable limit (`aips_max_post_images_limit`).
  - Added dedicated database tables `aips_post_images` and `aips_post_images_generated` with ID-preserving sync and cloning support.
  - Posts with content images stay in draft until every image is injected, then move to their intended status; any failed image leaves the post as a draft and is reported as a missing "Post Images" component.
  - Featured image generation no longer forces posts to draft on its own: the post keeps its intended status unless the image actually fails.
  - Implemented AI-guided placeholder injection (`[post_image index="N"]`) and DOM fallback injection for heading sections (`after_section_N`) and natural paragraph distribution.
  - Added a Post Images tab to the AI Edit modal, alongside Featured Image. Each content image has its own side-by-side comparison, Re-generate action, and View Revisions history. Accepted images are written into the post on Save.
  - Placeholder index N is the Nth configured content image. A stored order of 0, a duplicate, or a gap cannot make the second image resolve as the third. Regeneration replaces only that image's figure, a failed attempt leaves the generated row unchanged until Save, and each history run only lists its own images.
  - Migration `3.7.24` adds the author featured-image columns and confirms the post-image tables. It is numbered after 3.7.23 so sites already stamped with the slug release still receive this schema. The slug migration is unchanged.
- **Comprehensive Post Lifecycle Deletion Cleanup:**
  - Added `AIPS_Post_Cleanup_Service` orchestrated via WordPress `before_delete_post` hook to reliably clean up plugin data when posts are permanently deleted.
  - Purges embedding vectors in `wp_aips_embeddings` and bidirectional relationship pairings in `wp_aips_relationships`.
  - Purges internal link suggestions in `wp_aips_internal_links`, link index records in `wp_aips_link_index`, and link click counts in `wp_aips_link_clicks`.
  - Purges history containers in `wp_aips_history` and detailed event logs in `wp_aips_history_log`, with automatic history cache invalidation.
  - Deactivates pointing redirect rules in `wp_aips_redirects` (`enabled = 0`, `target_post_id = 0`) to prevent 404 redirection loops, and deletes origin redirects.
  - Disassociates author topic generation logs (`wp_aips_author_topic_logs.post_id = NULL`) to preserve audit trails without automatically re-queuing the topic.
  - Introduced `AIPS_Post_Cleanup_Service::without_history_deletion()` and pre-disassociation in Review Queue post regeneration flows to protect active history containers during regeneration deletions.
  - Added revision and autosave guards (`wp_is_post_revision`, `wp_is_post_autosave`) to prevent premature cleanup when editing posts.
  - Added extensibility hooks `aips_before_post_cleanup`, `aips_post_cleanup_executed`, and filter `aips_should_cleanup_post`.
- **Diagnostics → System Info "Totals & Counts" section:**
  - New section listing lifetime totals: posts generated, generation runs and success rate, generations by method, history containers by kind, authors, author topics and author posts, logged AI requests, AI Assistance requests, background-job AI calls, embeddings, content relationships, internal link suggestions, indexed links, templates/schedules/campaigns, trending topics, sources and fetched source pages, and bulk batch jobs. Included in the "Copy System Report" Markdown.
  - New per-provider AI call counter (`AIPS_AI_Call_Counter`, non-autoloaded option `aips_ai_call_counters`) recorded by `AIPS_AI_Service`, shown as "AI Calls (WP AI Connector)" and "AI Calls (Meow AI Engine)" with a by-type breakdown. History logs never recorded the provider, so these counts start from the first AI call after upgrading.
  - Totals come from the new read-only `AIPS_System_Totals_Repository`, cached for 10 minutes.
- **Interactive Cards Redesign for Posts Pending Review & Floating Bulk Actions (#2334, #2340):**
  - Modernized the Content > Pending Review tab from an HTML table into a responsive 3-column card grid with featured image display, fallback banner placeholders, post type badges, and context attribution.
  - Added instant 1-click publishing without modal confirmation, including smooth card fade-out animation, draft counter synchronization, and toast notification with direct editor links.
  - Added floating bulk actions bar anchored towards the bottom center of the viewport with dynamic selection counters, mass select/unselect all toggle, action selector, and escape key dismissal.
  - Implemented live debounced AJAX filtering for post search and template / post type dropdowns.
  - Added hybrid infinite scrolling that auto-loads subsequent pages on scroll for the initial pages and presents an explicit "Load More Posts" button with loading spinner for deeper queues.
  - Hydrated draft post queries with excerpt/content snippets, featured images, and pre-primed thumbnail caches.
  - Constrained list table column widths preventing horizontal layout overflow.
- **Native Post Editor "AI Edit" Integration (Gutenberg & Classic Editor):**
  - Expanded AI Edit beyond the list table modal directly into the native WordPress Post Editor canvas.
  - Added dedicated Gutenberg Document Settings panel (`PluginDocumentSettingPanel`) for post-level Title, Excerpt, and Featured Image variant generation.
  - Added inline Gutenberg Block Toolbar extension (`BlockControls`) on paragraphs, headings, and lists with floating directive popover, standard presets (Make Punchier, Expand with Examples, Simplify & Clarify, Tone Polish), custom prompt input, and 1-vs-3 candidate toggle.
  - Added multi-variant candidate selector cards (`[Variant 1] [Variant 2] [Variant 3]`) for 1-click insertion into the active editor block.
  - Added Context-Aware Internal Linking ("Weave Internal Links") that identifies published site posts and prompts the AI to insert natural contextual links with visual confirmation badges and 1-click accept/dismiss controls.
  - Added full Classic Editor parity with a dedicated sidebar meta box and custom TinyMCE toolbar button for selection-level rewriting.
  - Added a Post Images meta box and Gutenberg panel. Each content image can be re-generated, compared, accepted into the matching figure, discarded, or restored from revisions. Save uses the shared post-component endpoint so generated image rows stay in sync, and the history timeline records "Post Images regenerated via AI Edit".
  - Implemented unified Pure AJAX backend in `AIPS_Editor_Controller`, `AIPS_Editor_Directive_Service`, and `AIPS_Editor_Link_Weave_Service`.
- **AI Edit Surface Exposure & Modal Upgrades:**
  - Exposed "AI Edit" link directly on the standard WordPress All Posts list table (`edit.php`) row actions adjacent to "Edit" for all posts generated by AI Post Scheduler.
  - Promoted the "AI Edit" button on the Generated Posts tab (`aips-generated-posts`) into the primary row action group alongside "Edit" without burying it inside the overflow menu.
  - Added "AI Edit" action button to the History table row actions and the History Details modal header links for posts with generation history.
  - Modernized the AI Edit modal with tabbed navigation (`Overview`, `Title`, `Excerpt`, `Content`, `Featured Image`, `Post Images`), component status badges (`Regenerated`, `Modified`), side-by-side comparison with per-component "Accept & Replace", and a batch "Accept All Regenerations" workflow.
  - Added dynamic in-place DOM row updates on save without requiring a full page reload.
  - Hardened `AIPS_AI_Edit_Controller::ajax_get_post_components()` to resolve generation context via post ID fallback when `history_id` is omitted.
  - Preserved backslashes across saves in `AIPS_AI_Edit_Controller::ajax_save_post_components()` using `wp_slash()`.
- **Summarized Notification Digest & Batch Threshold:**
  - Added configurable summarized notification digest in Settings > Notifications to batch frequent generation and review emails (e.g. Post Generated, Post Ready For Review) into a single digest email instead of sending individual emails per post.
  - Exposed customizable batch threshold (clamped 2–50, default 5) to trigger instant digest dispatch when accumulated count is met.
  - Added maximum delay fallback window (15m, 30m, 1h default, 2h, 6h) via recurring 15-minute WP-Cron check (`aips_notif_digest_cron`) to dispatch pending notifications even if below threshold.
  - Added "Send Pending Digest Now" admin action for immediate manual queue testing and flush.
  - Preserved instant database notification logging in the WordPress admin bar and notification center while intercepting only email delivery into the digest.

### Fixed
- **Content Indexer cooldown banner:** The hub, clusters, and cannibalization pages read `active` and `until` from the embeddings rate limiter, which reports `is_paused` and `paused_until` (`aips_indexer_paused_until`, `aips_indexer_pause_reason`). The banner and countdown now map those fields, including remaining seconds computed from `paused_until` and the pause reason. `process_indexing_batch()` includes a `cooldown` payload (`active`, `until`, `remaining_seconds`, `reason`) while the limiter is paused, which is the shape `admin-content-indexer.js` uses to show the banner and stop the scan. The rate limiter itself is unchanged.
- **Post slug prompt variables and voice precedence:** Slug instructions now substitute `{{title}}` with the generated article title before the template processor runs, so the processor's topic alias for `{{title}}` no longer replaces the title. A voice `slug_prompt` overrides the template prompt on the legacy builder and on template generation context, matching title and excerpt precedence. Voices still have no `slug_prompt` column, so a stored voice without that property keeps the template prompt. Author slug prompts are unchanged.
- **AI Edit cascade, featured-image revisions, and timeline output:**
  - Accepting a title or content draft with Sync Downstream waits for `aips_save_post_components` and sends the accepted text as upstream context, so the cascaded excerpt (including its conversation replay) follows that draft.
  - Featured-image revision snapshots accept a bare attachment ID from the editor, so the current image is captured before regeneration.
  - Saving a featured image records the attachment ID in the History timeline output instead of an empty payload.
- **History stays consistent when a regeneration delete or a history-log delete fails:**
  - Single and bulk review regeneration restore the history container's status, post association, and error message when `wp_delete_post()` is vetoed (`pre_delete_post`) or otherwise fails, instead of leaving the original draft detached.
  - `AIPS_History_Repository::delete_by_post_id()` returns false and leaves parent containers in place when deleting child `wp_aips_history_log` rows fails, so a failed log delete cannot orphan those logs.
  - History updates now persist an explicit `post_id` or `error_message` of null, so regeneration can clear and later restore those fields.
  - Topic-log disassociation on post delete updates `wp_aips_author_topic_logs` (`$table_name`). The previous `$table` property access aborted cleanup.

### Fixed
- Pending Review selection count and bulk publish/delete now use the same posts: after Cards → expanded List → Cards, IDs that are no longer rendered are dropped instead of being counted and then skipped.
- Capped Pending Review `review_per_page` and the cards draft-list AJAX `per_page` at 100. Screen Options above the old 50 limit are still honored up to that ceiling.

### Sources reliability (3.7.19)
- Schedule source fetching at the earliest configured due time, preserving independent source intervals and disabled mode. Shared, expiring leases prevent manual and scheduled workers from overlapping; bounded runs continue remaining work after 60 seconds.
- Reject unusable or potentially truncated responses, bound response bodies to 2 MiB, and track the most recent attempt separately from the last successful fetch. Duplicate content preserves its original fetch time; identical text from a different URL has separate provenance.
- Require source groups when enabling sources on templates/authors. Preserve legacy generation with actionable diagnostics, current-URL archive selection, least-used/FIFO rotation, and a 16,000-character total snippet budget.
- Keep previews read-only and record source usage at AI submission. Usage indicates submitted reference material, not proof that an AI relied on or cited it.
- Report duplicate archive edits and group/schedule save failures accurately; replace source groups atomically. Pending archive rows remain editable and do not queue fetching.
- Add opt-in source archive retention (0 days disables deletion), an eligible-row review count, and bounded daily cleanup preserving the newest usable snapshot for each current URL. Generation metadata survives deletion of full archived content.
- Record references for content regeneration at the first provider attempt, skip locally rejected requests, and deduplicate usage across retries/JSON fallbacks. Restore identical Pending/Failed snapshots after a successful fetch, retry failed schema upgrades, and preserve the site-wide autoloaded-options cache during lease operations.

### Performance
- **Embeddings, Similarity & Clustering Performance Hardening (#2218):**
  - Eliminated N+1 database queries in `AIPS_Similarity_Evaluator::find_similar_topics()`, `suggest_related_topics()`, and `calculate_max_similarity_for_topic()` by batch reading embeddings via `get_by_source_ids()` / `get_by_topic_ids()`.
  - Removed unbounded inline AI API calls during topic similarity checks when embeddings are missing; enqueued missing embeddings to `AIPS_Author_Embeddings_Process` background worker with an explicit opt-in parameter (`$compute_missing = false`).
  - Added multi-tier persistent caching and L2 unit-normalization in `AIPS_Embeddings_Repository::decode_and_normalize_embedding()` to accelerate cosine dot products without repeated norm recalculations or option queries.
  - Added post cache priming (`_prime_post_caches`) in `detect_post_clusters()` and `get_orphan_posts()` to avoid individual database queries per post for title, permalink, and edit link resolution.
  - Exposed cluster candidate truncation state and candidate metadata (`truncated`, `total_candidates`, `analyzed_candidates`, `max_candidates`) in `AIPS_Content_Indexer_Controller::ajax_get_post_clusters()` and `AIPS_Similarity_Evaluator::get_last_cluster_meta()`.
  - Replaced method-level static caches in `table_exists()` and `topics_table_exists()` with test-resettable class-level static cache and `reset_table_cache()`.
### Added
- **AIPS_Secret_Encryption Test Suite:**
  - Added unit test suite `Test_AIPS_Secret_Encryption` covering AES-256-CBC encryption, HMAC-SHA256 authenticated decryption, prefix handling, and resistance to tampering and malformed payloads.
- **History `record_kind` Column:**
  - Every History row now stores what it is: `generation` (a run that produces or regenerates a post), `job` (content indexing, embeddings, bulk slices, source fetches and other background work) or `event` (lifecycle containers, topic-generation wrappers, review actions, notifications). Run lists, run statistics and the status sync filter on the stored kind instead of guessing from `creation_method` names, so a new container type can no longer leak into them: anything unclassified is an event.
  - The generator tags every run as a generation whatever its `creation_method`, and the bulk-generation summary container is a job, which separates it from the Planner's per-post runs that share its name. `AIPS_History_Record_Kind` classifies everything else; the `aips_generation_run_creation_methods` and `aips_history_job_creation_methods` filters extend it.
  - Migration 3.7.17 adds the column (indexed with the status and post), classifies existing rows in batches, and re-runs the `post_type` backfill and the status repair, which select rows by kind. A failed statement leaves the version unstamped so the next request retries, and the log lists any creation methods whose rows with a post were left as events so a misjudged run type can be fixed with the filter and a re-run of `backfill_record_kind()`.

### Fixed
- **AI Errors Intelligence Console:**
  - Exports include every matching error up to 2,000 rows. JSON and CSV report the real match count, the number of rows written, and whether the file was truncated at that bound.
  - Category totals classify each error once, using the same rules as each row. An error that matches two signatures is counted in the winning category only, and unclassified errors stay in General.
  - Secret redaction walks nested JSON fields such as `api_key` and `access_token`, including provider keys that do not start with `sk-`.
- **Capture Original & Current Post Component Values in AI Edit Revisions:**
  - Resolved an issue in the AI Edit component regeneration flow where the pre-regeneration state (original/current post value) was not recorded as a revision snapshot, leaving only the newly generated draft in "View Revisions".
  - Updated `AIPS_AI_Edit_Controller::ajax_regenerate_component()` and `ajax_regenerate_all_components()` to capture the current component state (from client payload or falling back to `$post`) before invoking AI regeneration, with intelligent deduplication against recent revisions to avoid duplicate snapshots across multiple regenerations.
  - Updated `AIPS_Generator::generate_and_resolve_metadata()` to record baseline `ai_response` history entries for `title` and `excerpt` during initial post generation.
  - Enhanced `admin-ai-edit.js` to transmit `current_value` and `current_source` across single and batch regenerations, refreshed revision panels on regeneration, and added localized "Original Version" revision labels.
- **Preserve Backslashes on AI Edit Save:**
  - Resolved an issue in `AIPS_AI_Edit_Controller::ajax_save_post_components()` and `ajax_restore_component_revision()` where post components had their backslashes stripped when saved via `wp_update_post()`, because sanitized components were unslashed and `wp_update_post()` expects slashed data.
- **Settings Navigation Page Scroll:**
  - Fixed page scroll position not resetting to top when clicking Settings tabs from the left-hand navigation rail.
- **Stress Test Modal & History UI Refinements:**
  - Resolved unscrollable modal dialog by enforcing max-height, flex-column constraints, and scrollable body container.
  - Positioned History tab header action buttons side-by-side and disabled "Compare 2 Selected Runs" with clear visual styling and ARIA attributes until exactly two runs are selected.
  - Dynamically set modal title to "Stress Test Run Details" when viewing a single run versus "Stress Test Comparison & Diff" for comparative diffs.
  - Capitalized all status badge labels across diff and run detail views.
  - Added spacing between the summary card element and test case table.
  - Standardized time formatting across stress test and history views (< 1s in ms, >= 1s in seconds with 1 decimal place).
- **History: Move Remaining Name-Based Row Checks to `record_kind` (#2213):**
  - Migrated `AIPS_History_Repository::get_by_post_id()` to query `record_kind = 'generation'`, preventing background jobs (such as `content_indexing`) from masquerading as a post's generation history in AI Edit, History Container, and Post History UI quick links.
  - Migrated `AIPS_History_Repository::post_has_history_and_completed()` review-gate validation to require completed or partial generation runs, preventing review queue operations (publish, delete, regenerate) on posts that were merely indexed.
  - Migrated History modal Timeline milestones to check the row's `record_kind`, suppressing generation milestones (title, image, content) for background jobs and event wrappers.
  - Scoped `AIPS_History_Repository::get_stalled_summary()` and "Clear In-Progress" (`close_stalled_processing_rows()`) to `generation` runs by default via `AIPS_History_Repository::kind_condition()`, aligning stuck job counts with Overview tiles without terminating background jobs or lifecycle containers.
  - Updated default History list visibility in `get_history()` to filter on `record_kind IN ('generation', 'job')`, hiding all internal event containers and wrappers without hand-kept method name allowlists.
  - Scoped `get_template_stats()`, `get_all_template_stats()`, `count_completed_for_schedule()`, `get_daily_success_failure_trend()`, `get_average_duration_by_flow()`, and `get_top_failure_reasons()` to `record_kind = 'generation'`, and wired up `correlation_id` filtering in `AIPS_History_Repository::build_history_where()`.
- **History Status Sync Targets the Generation Run:**
  - Moving a post's History status between `completed` and `partial` (when its components become incomplete or are repaired) now updates the post's newest generation run, the row the Pending Review and Partial Generations tabs show. It used to update the post's newest non-event row, which for an indexed post is the `content_indexing` row: that row was marked partial while the real run kept its old status, and a failed indexing row blocked the update entirely.
  - Migration 3.7.16 resets background-job rows that were wrongly marked partial and puts the status back on the generation run.

### Added
- **Diagnostics — Data & Storage overview:** New "Data Storage" section on the System Info tab showing live row counts and storage size (data + index) for every plugin database table, plus a Total Plugin Storage summary, reusing the same table-status data source as the System Health management tools.

### Fixed
- **Diagnostics — re-linked table management tools:** The "Database Storage & Table Status" matrix (with its Prune/Purge/Clean Orphans/Optimize buttons, built earlier but accidentally left on an unreachable page) now renders on the System Health & Tools tab, where it's actually visible. Also fixed the per-subsystem Cache Rebuild results container, which had the same problem and never rendered.

## [3.7.14] - 2026-10-13

### Fixed
- **History, Dashboard and Metrics Statistics Count Generation Runs Only:**
  - History stats and the daily chart, the dashboard summary, daily chart and recent posts, and the metrics repository (generation counts, duration percentiles, average AI calls, queue-health partial/failed/retry counts, recent outcomes) now count only post-generation runs. Topic-generation wrappers, review actions, notifications, lifecycle containers and content-indexing/background-job rows are no longer included, so totals and the success rate are no longer inflated and each failure counts once instead of once for the run and once for its wrapper.
  - The dashboard "posts by topic" list shows a topic once; the run and its topic-generation wrapper both matched before.
  - Queue health no longer logs a database error and reports 0 stalled runs when nothing is in progress (the stalled-run condition rendered a `CASE` with no `WHEN`).
  - The dashboard no longer keeps its own list of excluded creation methods; the History list still hides lifecycle and notification rows as before.
  - History page: the stat tiles are now labelled as generation runs (Failed runs, Runs in progress, Stalled runs, Run success rate, Median run duration) and clicking one filters the list to generation runs, so the tile and the list count the same rows. A new Background jobs tile shows content-indexing, bulk, source-fetch and similar work (with failed and stalled counts) and filters the list to it. "Generation runs" and "Background jobs" are also available in the Domain filter.
- **History Run Queries (Partial Generations, Campaign Recent Posts):**
  - Partial Generations and the campaign recent-posts list now resolve each post to its newest generation run instead of its newest History row, so topic-generation wrappers, review actions, content-indexing runs and notifications no longer replace the run (wrong row, wrong history link).
  - Pending Review also lists runs whose `creation_method` is the container default `post_generation`, which the first Pending Review fix left out.
  - The Partial Generations post-type filter now works; it was passed by the page but ignored by the query.
  - Migration 3.7.15 backfills `aips_history.post_type` for generation runs written before the column was populated, so the History post-type filter no longer hides them.
- **Author Post Generation Race Condition & Duplicate Runs (#2203):**
  - Added atomic compare-and-swap (CAS) topic claim lock (`claimed_at`) with TTL (default 15 minutes) and historical post check (`NOT EXISTS` in `aips_author_topic_logs`) before post generation starts.
  - Added per-author post generation run lock (`post_generation_lock`) with TTL (default 15 minutes) on `aips_authors` to prevent concurrent slice executions or overlapping manual/scheduled generation runs for the same author.
  - Implemented automatic claim release on generation failure or exception so topics can be retried on subsequent schedule runs.
  - Supported post regeneration flows by allowing claim override when `allow_regenerate` is explicitly requested.
  - Added database migration `migrate_to_3_7_14()` adding `post_generation_lock` and `claimed_at` columns and index keys.

### Removed
- **MCP Bridge:** Removed `mcp-bridge.php`, its schema, validator, test script, example clients and `docs/MCP_BRIDGE.md`. The `AIPS_MCP_BRIDGE_ENABLED` and `AIPS_MCP_BRIDGE_TOKEN` constants are no longer used and can be deleted from `wp-config.php`.

### Fixed
- **Author Topic Auto-Approval:** Global Settings → Authors now actually control authors set to "Use Global Settings".
  - New `AIPS_Author_Topic_Approval_Policy::resolve()` is the single policy resolver; the generator passes the resolved policy to `evaluate_author_topic_auto_approval()` instead of the evaluator re-deriving it from the author row.
  - Removed the hidden, UI-less option family (`aips_author_topic_auto_approval_enabled`, `..._approval_mode`, `..._min_relevance`, `..._max_duplicate`, `..._fallback_action`); the global default mode is now `manual`.
  - Quality score and niche relevance are separate settings, columns (`topic_auto_approval_min_relevance`) and Authors-form fields; settings gain the `score` mode and `pending` fallback, and legacy `reject`/`embeddings`/`none` values are normalized.
  - Similarity mode no longer auto-approves topics whose niche relevance could not be measured (embeddings disabled or failing); the fallback applies instead. Author max-similarity is now clamped to 0.50-0.99, and saving an author in `manual`/`inherit` mode resets that author's stored thresholds to defaults.
  - Migration 3.7.18 switches existing authors on `manual` (the old column default) to `inherit`; explicit `score`/`all`/`similarity` authors are unchanged.
- **Pending Review Duplicate Rows:**
  - A draft is now listed once, however many History rows reference it. Topic-generation wrappers, review-queue actions, content-indexing runs and notifications carry the same post ID and finish as completed; the list, its total and the dashboard draft count now use only the newest generation run per post (`AIPS_History_Repository::generation_run_condition()` / `latest_generation_run_subquery()`).
  - The Type column reads the post's own type, so History rows written before the `post_type` column existed no longer show a dash.
  - The template and search filters on Pending Review now match each post's newest generation run.
- **Stress Test Data Privacy:**
  - Stress test cases that create content (`save_post`, `save_page`, `author_post`, `post_with_taxonomies`, `cpt_complex_meta`, and `meta_fields_*`) now strictly create data as `private` and never `publish`.
  - Added `enforce_private_status()` helper to guarantee post, page, custom post type, and featured image attachment fixtures are private.
- **Stress Test Controls & Execution:**
  - Added a "Stop All Tests" button alongside "Run Selected" that immediately aborts in-flight requests and stops test queue execution.
  - Consolidated test case checkbox selection with dynamic selected-count badge and synchronized indeterminate header checkbox state.
  - Re-synced leftover test data count on test cancellation.

## [3.7.8] - 2026-09-24

### Added
- **Performance & Cache Architecture Hardening:**
  - Multi-tiered caching with in-memory request L1 LRU store, reducing duplicate driver reads within single web requests and cron batches.
  - Multi-key driver batching (`get_multiple()`, `set_multiple()`, `delete_multiple()`) across Database, Transients, and Object Cache drivers.
  - Asynchronous / shutdown write buffering for `AIPS_Cache_Index` to minimize blocking database writes and access telemetry updates during request execution.
  - In-memory group purging for `AIPS_Cache_Index` to avoid resurrecting flushed cache group entries on request shutdown.
  - Compound database indexes on `wp_aips_cache_index` (`(cache_group, last_accessed_at)` and `(expires_at, last_accessed_at)`).
  - 2-stage pagination for generation history queries to eliminate large table scans on offset pagination.
- **Scheduler Load Pacing & Execution Resilience:**
  - Dynamic time-budget tracking with graceful pre-timeout yield and cooldown-based resumption via single cron events.
  - Staggered cron schedule execution to prevent concurrent batch stampedes.
  - Inter-generation delay pacing (`aips_generation_delay_seconds`) to smooth AI API consumption and server load.
  - Fallback recurrence resolution when resuming yielded batches with past or missing claim timestamps.

## [3.7.7] - 2026-09-24

### Added
- **Redirects:** a lightweight redirect manager, found in the new **Content → Redirects** tab.
  - AIPS keeps its own record of every redirect it creates in the new `aips_redirects` table (schema 3.7.7). Each record holds the source path, target, 301/302/307/308/410, origin, hits, and which plugin serves the redirect, with that plugin's ID.
  - Redirects are handed to **Redirection**, **Yoast SEO Premium** or **Rank Math** when one is active. "Automatic" picks the first available, or you can choose one. Otherwise AIPS serves them itself: a `template_redirect` lookup against a cached hash index keeps the query string and counts hits.
  - If a provider refuses a redirect, AIPS serves it and shows why.
  - **Save and Move Existing Redirects** moves every AIPS redirect to another provider, for example after installing or removing a redirect plugin.
  - You can also add a redirect by hand (search for a post or paste a URL), disable, re-enable or delete redirects, and search or filter them.
  - Guards: loops, the home page, WordPress system paths, and sources on other sites are all rejected.
  - Tested against Redirection 5.10.1 and Rank Math 1.0.279. The Yoast SEO Premium adapter uses Yoast's documented redirect manager API but hasn't been tested.
  - New classes: `AIPS_Redirects_Service`, `AIPS_Redirects_Repository`, `AIPS_Redirects_Controller`, and the provider interface `AIPS_Redirect_Provider`.
  - New hooks: `aips_redirect_providers`, `aips_redirection_group_id` and `aips_redirect_created`.
- **Consolidate overlapping posts:** post-vs-post pairs in **Cannibalization Shield** now have a **Consolidate** button.
  - Choose which post to keep. The other one is moved to draft, its old URL gets a 301 redirect to the kept post (through the redirect manager, origin "consolidation"), and every indexed internal link to it is re-pointed to the kept post. Links in the kept post itself are removed instead, keeping their text.
  - Optional **AI-merged draft**: AI writes one article from both posts, based on the kept post and adding what only the other covers. You can review and edit the HTML, preview it in a sandboxed frame, then either **save it as a revision** of the kept post (the live post is unchanged until you restore it) or **rewrite** the kept post with it now.
  - A new **Posts Consolidated** notification type (DB + email by default) can be set under **Settings → Notifications** like the others.
  - The new **Recent Consolidations** card lists each consolidation with **Undo**. Undo republishes the retired post, removes the redirect, restores the re-pointed links, and deletes the saved revision or restores the pre-merge content. It skips, and reports, any step whose post was edited since.
  - New classes: `AIPS_Consolidation_Service`, `AIPS_Consolidation_Controller` (AJAX `aips_consolidation_preview/merge/run/undo/history`) and `AIPS_Prompt_Builder_Consolidation`. New hooks: `aips_posts_consolidated` and `aips_posts_consolidation_undone`.

- **Silos** (new **Content → Silos** tab): a silo is a Topic Cluster whose pillar you confirmed.
  - Each silo card shows a health score, how many articles link up to the pillar, and how the pillar reaches its articles (through its text or the guide list), with a per-article breakdown.
  - **Fix Silo** adds the missing article → pillar links to the articles' text. It is an auto-link run limited to that silo's articles and exempt from the per-post inbound cap. It follows **Bulk Auto-Linking**: confident links are inserted, the rest go to review, and the run appears in the Link Report history as "Silo: …", where **Undo run** removes its links.
  - **Clusters Without a Pillar:** AIPS suggests a pillar from inbound links (40%), length (30%) and closeness to the cluster's topic (30%). Nothing happens until you click **Use This** or pick another article. Pillars chosen in Topic Clusters count as confirmed too.
  - **"In this guide" list:** each pillar gets a list of its articles when it is displayed. The pillar's content is never edited, and the list updates as articles join or leave. It leaves out articles the pillar already links to, lists the closest matches first, and is capped (10 by default).
  - A new **Settings → Internal Linking → Topic Silos** card controls the list: on/off, heading, position (end of post or after the first paragraph), how many articles, and style. Style is either an AIPS box that uses the theme's colours, or plain HTML for the theme to style.
  - The `[aips_silo_guide]` shortcode places the list by hand. The link index counts the list's links.
  - New `AIPS_Silo_Service` and `AIPS_Silos_Controller` (AJAX `aips_silos_overview/confirm_pillar/fix/refresh`). Topic Clusters now store `pillar_confirmed` and a per-post `topic_score`. `AIPS_Inbound_Links_Service::generate_for_target()` accepts a fixed list of source posts, and `AIPS_Autolink_Run_Service` has a `silo` scope.
  - New hooks: `aips_silo_guide_items`, `aips_silo_guide_html`, `aips_link_index_render_html` and `aips_link_index_hash_salt`.

### Fixed (code review pass over the whole branch)
- **Generation-time linking:** undoing a publish-linking run (Link Report → Undo run) now clears the post's one-time "already linked" flag; a plain save of that post afterwards (not only a publish transition) re-qualifies it for another pass. New action `aips_autolink_run_undone`.
- **Auto-link runs:** batch a target's inbound-link counts in one query instead of one query per suggestion.
- **Broken-link fixer:** prime the post cache before scoring candidate replacements, instead of one lookup per candidate (up to ~100 per broken link).
- **Silos:** re-detecting Topic Clusters now only re-indexes pillars whose own membership changed, instead of every confirmed pillar on every re-detection.
- **Link click tracking:** the per-visitor rate limit increments atomically when a persistent object cache (Redis, Memcached, ...) is available, closing a race that let a burst of concurrent clicks slip past the cap.
- **Redirects:** a bare path typed by hand (e.g. `/old-post/`) on a subdirectory WordPress install is now prefixed with the install's own path, so it matches the request the native provider sees.

### Fixed
- **Cannibalization Shield:** the audit results table called `AIPS.Templates.has()`, which did not exist, so rendering results threw a JavaScript error. `AIPS.Templates.has()` has been added.

## [3.7.6] - 2026-09-24

### Added
- **Keyword Link Rules:** New "Link Rules" section in the Content hub side navigation (below Link Report). Each rule links a keyword or phrase to a chosen post wherever it appears in published content (up to N times per post per rule, capped per post by **Settings → Internal Linking → Keyword Link Rules**, default 3). Rules are applied when a post is displayed (`the_content`, priority 9, cached per post and rule version), never written into post content, so editing, disabling or deleting a rule takes effect immediately. Longer keywords win, links go only into body text (never headings, existing links, code, buttons or shortcodes), a post never links to itself, and targets already linked are skipped. The link index counts rule links (`AIPS_Link_Rules_Service`, `AIPS_Link_Rules_Controller`; AJAX `aips_link_rules_list/save/toggle/delete`).
- **Internal link click tracking (opt-in):** New **Settings → Internal Linking → Link Click Tracking** (off by default, retention 365 days). Internal links in single posts are tagged with `data-aips-src` and a small deferred script sends a beacon to the new `POST /wp-json/aips/v1/link-click` endpoint. Only a daily count per source → target post pair is stored in the new `aips_link_clicks` table (schema 3.7.6); no IP addresses, cookies or visitor IDs. Clicks by logged-in editors, bots, links a post does not contain, and more than 30 clicks per visitor per 10 minutes are ignored. The Link Report gains a clicks stat card, a "Clicks (30d)" column, per-link clicks in the "View Links" drill-down and a "Most-Clicked Internal Links" card. New filters `aips_link_click_is_bot` and `aips_link_click_report_days`.
- **Google Search Console target keywords:** New "Google Search Console" field on **Settings → API Keys**. Search Console data is private, so it connects with a Google Cloud service account JSON key (stored encrypted with the site's salts and never shown again; a plain API key cannot read Search Console) plus the property name, with Test Connection, Sync Keywords Now and Disconnect buttons and setup steps. A daily `aips_gsc_sync` cron reads the last 28 days of page × query data (`AIPS_GSC_Client` with a JWT bearer token, `AIPS_GSC_Keywords_Service`) and stores each post's top 10 queries of 2–6 words in `_aips_gsc_queries`. Inbound link suggestions try those real search queries first as anchor text, score them higher, and label them "Search query" in the Link Report. New filter `aips_gsc_max_rows`; new helper `AIPS_Secret_Encryption`.
- **Linking at generation time:** when a post generated by AIPS is published, whether at generation, from an approved draft, or when a scheduled post goes live, older related posts get links to it in both directions. This runs about two minutes later in a background `aips_publish_linking` event. The new **Settings → Internal Linking → Link New AIPS Posts on Publish** option chooses Off, Review (the default: suggestions only) or Insert automatically, which applies the auto-link thresholds and caps. It can also queue outbound suggestions from the new post. Each publish appears in the Link Report run history as "New post: …", where **Undo run** removes its links. Links are inserted as the post author or an administrator, so kses doesn't strip embeds. New `AIPS_Publish_Linking_Service`, `AIPS_Autolink_Run_Service::run_now()`, and the hooks `aips_publish_linking_qualifies`, `aips_publish_linking_user` and `aips_publish_linking_completed`.

## [3.7.5] - 2026-09-24

### Added
- **Link Index (storage):** New `aips_link_index` table and `AIPS_Link_Index_Repository` recording every `<a href>` found in post content (source, resolved target post, URL, anchor, internal/external, rel/nofollow, AIPS-inserted flag). Provides inbound/outbound/external/broken counts per post, true orphan detection (zero inbound internal links), a paginated Link Report query, and site totals. Internal only in this release; indexing hooks and the Link Report page follow.
- **Link Report:** New "Link Report" section in the Content hub side navigation (below Content Indexer) showing inbound, outbound, external and broken link counts for every published post, an orphans filter, sortable columns, search, a per-post "View Links" drill-down, and background link scans you can pause, resume or cancel: scan only new/never-scanned posts, posts updated in the last N days, or a full rescan.
- **Automatic link indexing:** Links are re-read whenever a published post is saved (`AIPS_Link_Index_Service`); deleting a post turns links to it into broken internal links; background scans index existing content in batches (a chain of `aips_link_index_scan_tick` cron events that stops cleanly on pause or cancel). Configurable under the new **Settings → Internal Linking** tab (on by default, posts and pages), including scan speed: posts per batch (default 50) and pause between batches (default 20s).
- **Inbound link suggestions:** "Suggest Links" on any Link Report row finds existing posts that should link to it: semantic neighbours from embeddings first, then a keyword fallback for posts without embeddings. Anchor text is picked locally from the target's title and Yoast / Rank Math focus keyword and only placed in body text (never headings, existing links, code, buttons or the first paragraph). Each suggestion shows its context and confidence and can be inserted, dismissed or undone (the original text is restored exactly; edits made since insertion are detected). New actions `aips_internal_link_inserted` / `aips_internal_link_reverted` and filter `aips_inbound_anchor_phrases`.
- **Automatic Linking runs:** New "Automatic Linking" section in the Link Report. A run finds inbound links for orphans (or posts with fewer than 3 inbound links) in the background; with Bulk Auto-Linking enabled, links at or above the auto-apply threshold are inserted and the rest go to the review queue (Internal Links page, pre-filtered to inbound + pending), otherwise runs only create suggestions (dry run). Runs can be paused, resumed, cancelled and undone as a whole; they act as the admin who started them (so saved content is not stripped by kses) and skip semantic re-indexing for link-only edits (new filter `aips_content_indexer_skip_post_save`).
- **Internal Links editor panel:** A separate "Internal Links" panel in the Classic Editor (sidebar meta box) and Block Editor (document panel) shows the post's inbound / outbound / external / broken link counts, orphan status, the posts linking to it, and inbound link suggestions with Insert, Dismiss and Undo, plus a link to the Link Report. The edited post is always the link target, so inserting links only changes other posts.
- **Broken-link fixer:** New "Broken Internal Links" section in the Link Report lists links to pages that no longer exist, each with the live posts it most likely meant (matched from the dead URL's slug and the anchor text). Re-point the link to a suggested post or any post you search for, or remove the link and keep its text. One fix covers every http/https/www/trailing-slash variant of the same URL in the post, and every fix can be undone exactly (edits made since are detected).
- **Suggestion storage:** `aips_internal_links` gains `origin`, `confidence`, `anchor_source`, `match_context`, `batch_id`, `before_snippet`, `after_snippet` and `applied_at` (schema 3.7.5); regenerating outbound suggestions no longer deletes pending inbound ones.
- **Link Extractor & URL Resolver:** `AIPS_Link_Extractor` (quote-aware `<a href>` parsing that ignores comments/block JSON, scripts and non-page schemes) and `AIPS_Link_Url_Resolver` (internal/external classification and cached URL-to-post resolution incl. `?p=`, attachments and old slugs). New filters `aips_link_resolver_url` and `aips_link_resolver_internal_hosts`.
- **Link Insertion Engine:** `AIPS_Link_Insertion_Engine` finds whole-word anchor phrases only in linkable text (never in headings, existing links, code, buttons, shortcodes or HTML blocks), inserts links without touching surrounding markup, and reverts them with conflict detection. New filter `aips_link_insertion_skip_blocks`.
- **Internal Link Automation settings:** New card on the Settings → Internal Linking tab with bulk auto-linking toggle (off by default), auto-apply/review confidence thresholds, per-post/per-target link caps, first-paragraph skip and rel/new-tab options, evaluated by `AIPS_Autolink_Policy` (apply / review / skip with reason codes).

### Fixed
- **UI primitives:** `AIPS_Admin_UI_Primitives::render_card()` ignored a body callback passed as its second argument (the card partial read an undefined `$body_callback`), rendering an empty card body.
- **Settings defaults:** Added the missing `aips_author_topic_auto_approval_*` defaults to `AIPS_Config::get_default_options()` (matching the Settings UI fallbacks), which raised "Undefined array key" warnings whenever settings were registered.
- **AJAX registry:** Registered `aips_save_author_topic`, which returned `0` because it was missing from `AIPS_Ajax_Registry`.

## [3.7.3] - 2026-09-07

### Fixed
- **Rail Sidebar Styles & Layout:** Fortified CSS specificity and width constraints on `.aips-rail-layout`, `.aips-rail-sidebar`, and `.aips-rail-item` across both anchor links and button triggers to eliminate unstyled link fallbacks and prevent responsive collapse on desktop viewports.
- **Asset Versioning:** Bumped version to 3.7.3 to invalidate cached admin stylesheets.

## [3.7.2] - 2026-09-07

### Added
- **Admin UI Primitives:** Introduced `AIPS_Admin_UI_Primitives` class with reusable partial templates for Hub Shells, Page Headers, Vertical Rails, Action Toolbars, Content Panels, Badges, Empty States, and Error Fallbacks.

### Fixed
- **Content Indexer Subtabs:** Fixed initial tab stacking where all 4 nested subtabs rendered simultaneously on load.
- **Server-rendered Rail Navigation:** Fixed click interception in `switchAipsTab` allowing native URL navigation for server-rendered multi-tab pages (Automations, Diagnostics).
- **CSS & Asset Cache:** Bumped plugin version to bust admin asset cache.

## [3.6.7] - 2026-09-07

### Added
- **8 Core Hub Navigation:** Streamlined top-level menu down to 8 core hubs (Dashboard, Automations, Studio, Research, Content, History, Settings, Diagnostics).
- **Studio Launchpad:** Workspace grid with quick actions, live counts, and drill-down navigation for Templates, Voices, Structures, and Post Slices.
- **Automations Vertical Rail:** Left-aligned vertical navigation rail with active state indicators and seamless tab switching.
- **Content Hub Integration:** Integrated Content Indexer as a tab alongside Generated Posts, Partial Generations, and Pending Review.

### Changed
- **Grouped Blueprint Schedules:** Consolidated persona topic-generation and post-generation schedules into single Blueprint rows with stages, resolving row count inflation.
- **Vector Storage Optimization**: Migrated embeddings storage from JSON to IEEE 754 Float32 binary packing (`MEDIUMBLOB`), yielding an 82% storage reduction (down to 6.1 KB per vector) and faster decoding.
- **Resilient DB Migration**: Added a highly resilient background migration script that chunk-converts legacy JSON vectors to binary, with pacing and timeout protections for high-volume production sites.

### Fixed
- **Terminal Outcome Metrics:** Success and failure rates now compute over terminal outcomes via `AIPS_Outcome_Rate`, with accurate post attribution and zero-value tile handling.
- **Accessibility & Contrast (WCAG 2.2 SC 1.4.3):** Dimmed text, muted labels, and telemetry empty-state contrast raised to AA standards ($\ge 4.5:1$ on composited backgrounds).
- **History Grouping:** Fixed double-firing click events on history group expand/collapse.

### Removed
- **Schedule Calendar:** Fully removed Schedule Calendar views, controllers, assets, endpoints, and tests in favor of the consolidated schedule view and upcoming runs panel.

## [3.6.6] - 2026-09-04

### Added
- **Content Indexing History:** Added domain filtering, optional verbose embedding logs, and collapsible contiguous activity groups with bulk selection.

### Fixed
- **History Accuracy:** Content indexing persistence failures now remain failed, modal summaries read nested indexing metrics, and grouped rows report in-progress items.

## [3.6.5] - 2026-08-28

### Added
- **Unified Semantic Vector Core**: Introduced `wp_aips_embeddings` (polymorphic store for posts, CPTs, and author topics) and `wp_aips_relationships` (precomputed cosine similarity matrix).
- **Database Migration (`migrate_to_3_6_5`)**: Automated schema upgrade backfilling legacy vectors with post type resolution and dropping legacy tables.
- **Top-Level Content Indexer Suite**: Centralized admin hub under **AI Post Scheduler → Content Indexer** featuring:
  - Interactive SVG force-directed semantic graph visualizer with live similarity threshold controls and node inspection drawer.
  - Progressive chunked backfill scanner with pause/resume controls and multi-CPT coverage counters.
  - Duplicate & cannibalization clustering audit engine.
- **AI-Powered Related Posts Presentation Layer**: Dynamic shortcode (`[aips_related_posts]`), Gutenberg block (`aips/related-posts`), auto-append single post filter, and customizable card grid and list layouts.
- **Decoupled Embeddings Provider**: Independent vector engine configuration (`aips_embeddings_provider`) with auto-discovery of Meow AI Engine custom environments (Percona Server pgvector, OpenAI, Pinecone, Qdrant, Ollama, Chroma) and WP AI Client connector fallback.
- **Vector Dimension Mismatch Guard**: Detection of dimension variance between stored vectors and active environments with one-click guided re-index.
- **Continuous Sync on Publish**: Automatically generates embeddings and updates relationship pairings when posts are published or updated.
- **Prompt Context Injection**: Injects semantically related published articles directly into AI generation prompts across all context and legacy template flows.

### Added
- **AI Edit Surface Exposure & Modal Upgrades:**
  - Exposed "AI Edit" link directly on the standard WordPress All Posts list table (`edit.php`) row actions adjacent to "Edit" for all posts generated by AI Post Scheduler.
  - Promoted the "AI Edit" button on the Generated Posts tab (`aips-generated-posts`) into the primary row action group alongside "Edit" without burying it inside the overflow menu.
  - Added "AI Edit" action button to the History table row actions and the History Details modal header links for posts with generation history.
  - Modernized the AI Edit modal with tabbed navigation (`Overview`, `Title`, `Excerpt`, `Content`, `Featured Image`, `Post Images`), component status badges (`Regenerated`, `Modified`), side-by-side comparison with per-component "Accept & Replace", and a batch "Accept All Regenerations" workflow.
  - Added dynamic in-place DOM row updates on save without requiring a full page reload.
  - Hardened `AIPS_AI_Edit_Controller::ajax_get_post_components()` to resolve generation context via post ID fallback when `history_id` is omitted.
  - Preserved backslashes across saves in `AIPS_AI_Edit_Controller::ajax_save_post_components()` using `wp_slash()`.

### Added
- **System Status / Diagnostics maintenance improvements:**
  - "Rebuild Cache" now shows one status row per subsystem (green check / red X), matching the "Maintenance & Recovery Tasks" results styling, instead of a single concatenated message.
  - New destructive "Clean Stress Test Data" System Maintenance task, deleting every post/attachment generated by the Stress Test page plus any embeddings left orphaned afterward. The Stress Test page's own "Delete Data" button now calls this same shared endpoint (`aips_status_clean_stress_test_data`) instead of a separate, duplicated cleanup code path.
- **Database Retention & Telemetry Optimization:**
  - Strict telemetry disabling: when telemetry collection is toggled off, events are never recorded, buffered in memory, flushed on shutdown, or inserted into MySQL.
  - Dedicated "Database & Retention" settings section to configure automated pruning intervals and retention age thresholds for telemetry events, generation history logs, orphaned embeddings, and expired topics.
  - Automated WP-Cron background cleanup runner (`aips_database_prune_cleanup`) that executes chunked retention purges and conditionally defragments tables.
  - "Database Storage & Table Status" matrix on the System Status diagnostics page displaying real-time records, data size, index size, storage engine, and overhead per plugin table.
  - Manual maintenance controls on System Status: batched "Prune Old" with automatic defragmentation, "Purge All" (instant table truncation to 0 MB), "Clean Orphans" for post embeddings, and table optimization.
  - Reusable destructive confirmation modal `AIPS.Utilities.confirmWithWord(options)` requiring users to type a confirmation word (e.g. "PURGE") before executing irreversible operations.

### Fixed
- **Database Retention & Telemetry Optimization — review follow-ups:**
  - Added a dedicated `timestamp` index to `aips_history_log` so retention pruning no longer does a full table scan on each batch.
  - Removed a generic-nonce fallback on the System Status AJAX controller that would have accepted the plugin-wide `aips_ajax_nonce` for destructive maintenance actions (prune, purge, optimize) instead of requiring their own scoped nonces.
  - Escaped the `message` parameter in `AIPS.Utilities.confirmWithWord()` to prevent a future caller from introducing a DOM XSS via unescaped HTML interpolation.
  - Fixed a PHP syntax error in the system diagnostics service's refresh-task definitions that would fatal the plugin on load.
  - "Refresh System" no longer bundles telemetry/history-log pruning and orphaned-embeddings cleanup into its default-selected, unconfirmed bulk action; these destructive tasks are now opt-in, visually flagged, and gated behind an extra confirmation.
  - Automated background pruning (`run_automated_prune()`) now rotates its task order and stops within a time budget instead of chaining all four cleanup tasks unconditionally, so a slow run defers remaining tasks to the next tick rather than letting them starve indefinitely.
  - Cascading-delete transactions in the prune repository now check whether `START TRANSACTION` actually succeeded before issuing `COMMIT`/`ROLLBACK`, and no longer abort a batch loop early just because a concurrent cleanup already removed the rows it was about to delete.
  - The automated database-prune cron is no longer scheduled on plugin activation when automatic pruning is disabled, and the "Database & Retention" settings now read through `AIPS_Config` instead of raw `get_option()` calls.
  - The System Status table-size matrix now recomputes its grand-totals row immediately after a prune/purge/optimize action instead of only on a full manual refresh.
  - `AIPS.Utilities.confirmWithWord()`'s dialog markup is now always rendered through `AIPS.Templates` (a new `AIPS.Templates.register()` API backs this) instead of a hand-maintained string-concatenation fallback.
  - The "Database & Data Retention" settings section (automatic pruning toggle, telemetry/history-log retention windows, prune schedule, orphan-cleanup toggles) was registered with the Settings API but never rendered anywhere — it's now exposed as its own card on the Settings page's Performance tab.

- **Accessibility:** Added missing `aria-label` attributes to checkboxes in the Planner and Research admin templates to improve screen reader accessibility.

- **Performance:** Fixed N+1 queries in Generated Posts controller by batching `get_post()` calls using `_prime_post_caches()`.
- **Content Intelligence Suite & Dedicated Pages**: Restructured the tab-heavy Content Indexer into the modern **Content Intelligence** suite using a Hybrid 2-Level architecture:
  - **Primary Hub (`aips-content-intelligence`)**: Interactive Semantic Graph Visualizer, multi-dimensional vector health metrics, and backfill scan coverage controls.
  - **Dedicated Topic Clusters & Gaps Page (`aips-post-clusters`)**: Standalone workflow page for thematic topic clusters, core Pillar Post designation, community cohesion meters, and AI gap topic generation with 1-click author assignment.
  - **Dedicated Cannibalization & Duplicate Audit Page (`aips-cannibalization`)**: Standalone risk audit page with grouped risk tiers, pairwise similarity comparisons, and direct editorial action links.
  - **Seamless Navigation & Backward Compatibility**: Persistent suite navigation tabs across all sub-pages and automatic redirection from legacy `?page=aips-content-indexer` URLs.
- **Vector Embeddings Scope Filtering**: Added configurable indexing scope filters (`aips_only`, `date_range`, `all`) defaulting conservatively to AIPS-generated posts (`_aips_generated_post = '1'`) to prevent runaway token usage on sites with large legacy archives.
- **Embeddings Rate Limiting & Quota Protection**: Added persistent sliding-window usage tracking across rolling 24h, 7d, and 30d windows with automated backfill scan halting and quota alert notifications upon breach. Persisted in `wp_options` (`autoload = false`) to guarantee resilience across AIPS Cache flushes and object cache invalidations.
- **Settings > AI Vector Configuration Consolidation**: Consolidated all Vector Embeddings controls (master toggle, scope filter, rate limits, model, environment ID, dimensions) under the dedicated **Settings > AI** section, with live usage gauges and deep links in the Content Indexer hub.
- **Embeddings System Enable/Disable Toggle**: Added global toggle (`aips_embeddings_enabled`) allowing administrators to fully enable or disable vector embeddings generation, continuous post indexing on publish/update, background topic embeddings cron jobs, and semantic duplicate detection.
- **Author Topic Auto-Approval Policies**: Added configurable auto-approval policies per author with support for "Auto-Approve All", AI Quality Score thresholds, and Semantic Similarity Deduplication Guards, along with configurable fallback actions (`pending` vs `rejected`), full audit logging to topic logs, and dynamic UI controls in the Author management modal.
- **WordPress AI Connector Routing**: Added Settings > AI controls for using all available WordPress AI connectors or an ordered allowlist, with connector-specific failover and short-lived health cooldowns. Request validation and content-policy failures are surfaced without provider shopping.
- **Prompt Context Digest**: Added bounded beginning/outline/conclusion context for stateless title and excerpt requests, preserving article-wide signal without resending unbounded bodies.

### Changed
- **Prompt Hardening**: Source and article content are now delimited as reference data with explicit prompt-injection boundaries, metadata generation preserves voice excerpt instructions, and structured metadata schemas reject unexpected properties.
- **Title Regeneration**: Template and topic regeneration now use the same context-aware path and include saved post content when conversational replay is unavailable.
- **Stress Test: Integration (meta field) cases**: The Diagnostics > Stress Test page gained four cases that exercise the Integration generation engine end to end — a single native custom field, a batched multi-field run (the N-fields-to-one-call path), native custom fields written onto a generated **custom post type** post, and (only when ACF is installed and active) an ACF field-group case. Each drives the real `AIPS_Integration_Manager` against the page's isolated AI service and reads the written values back to verify them.
- **Stress Test: Export Results**: An "Export Results" button downloads the full run — provider/model/version snapshot, per-case status, timings, compared values, and the complete AI request/response log — as a single JSON file for sharing and analysis.
- **Meta-field template setup script**: `scripts/create-meta-field-templates.php` (WP-CLI `wp eval-file`) creates two ready-to-run Templates wired to native WordPress custom fields, for exercising integration generation without ACF.

### Changed
- **Cache Read Refactor**: Refactored `AIPS_Cacheable_Repository::cache_read` God method into smaller components to enforce Separation of Concerns.


### Fixed
- **Content Auditor Tab**: Fixed fatal error `Class "AIPS_Author_Repository" not found` in `templates/admin/tab-content-auditor.php` by correcting class name to `AIPS_Authors_Repository`.
- **Short-form AI Responses**: Reserve at least 1200 output tokens for title and excerpt requests so reasoning-capable connector models do not cut off visible responses after spending the smaller configured budget on internal reasoning. The global Max Tokens Limit remains authoritative.
- **WordPress AI Client Detection**: Treat locally registered connectors with configured credentials as available without requiring a successful remote model-catalog request during admin page loads. Live generation now surfaces the AI Client's connector/model error instead of showing a false missing-provider notice.
- **Stress Test Reliability**: Give AIPS-scoped WordPress AI Client requests a 90-second timeout, retry one transient provider failure during interactive stress tests, and provide sufficient structured-output budget for reasoning-capable models.
- **Integration Field Mappings Hardening**: The Integrations save endpoint now validates each submitted field key against its own integration's adapter (instead of assuming every row shares the first row's adapter) and rejects rows referencing an unavailable integration. Native WordPress Custom Field generation now refuses to overwrite WordPress-core-internal or AIPS-owned meta keys (`_wp_*`, `_edit_*`, `_oembed_*`, `_menu_item_*`, `_thumbnail_id`, `_aips*`) even when "Show Advanced Custom Meta Fields" is enabled, and hides those reserved keys from discovery. Single-line integration fields are sanitized as single-line text, and a non-text AI value for a text field is now rejected instead of writing the literal string `Array`. Native-meta discovery also surfaces meta registered site-wide (no post-type subtype), not just per-post-type registrations.

### Security
- **Dev Tools Gating**: Cache Monitor and the Seeder are now disabled by default and properly enforce their feature flags (`aips_cache_monitor_enabled`, `aips_developer_mode`) at every layer — menu, Diagnostics tab, page render, and AJAX handlers — closing gaps where the flag was only checked for UI visibility. The AI scaffold generator ("Dev Tools") AJAX handler now also re-checks `aips_developer_mode`.
- **MCP Bridge**: `mcp-bridge.php` is now disabled by default and can only be enabled by defining `AIPS_MCP_BRIDGE_ENABLED` and a shared-secret `AIPS_MCP_BRIDGE_TOKEN` in `wp-config.php` — it can no longer be turned on from the WordPress admin UI. All HTTP requests must now present a matching `token` field, closing a CSRF gap on this previously cookie-auth-only endpoint. See `docs/MCP_BRIDGE.md`.

## [3.5.1] - 2026-07-25

### Changed
- **Advanced Custom Meta Fields toggle for native WordPress Custom Fields**: protected/internal meta keys (`_`-prefixed) are no longer hard-rejected by the "WordPress Custom Fields" integration. They stay hidden from the fields dropdown by default, but a new "Show Advanced Custom Meta Fields" radio in the Template editor's Integrations panel lets an admin opt in to see and map them, and they can now be saved and written like any other field once selected.

## [3.5.0] - 2026-07-25

### Added
- **Native WordPress Custom Field support**: a new "WordPress Custom Fields" integration lets a Template generate content directly into plain post meta on any post type — native (`post`/`page`) or custom — with no ACF (or any other plugin) required. Fields registered via `register_post_meta()` are auto-discovered; the Template editor's Integrations panel also lets an admin hand-add any other meta key via a growable "+ Add Another Field" repeater, with protected/internal meta keys (`_`-prefixed) rejected both in the picker and on save.

## [3.4.0] - 2026-07-25

### Added
- **Post Type Awareness in History & Content**: `aips_history` now records the post type of every post it generates (backfilled for existing rows via a one-time migration). The History page and the Content page (Generated Posts / Partial Generations / Pending Review tabs) all gained a "Type" column and a post type filter, so a mixed library of `post` and custom-post-type content stays fully navigable.

### Fixed
- **History link hidden on custom post types**: The "View AI History" link/row-action was incorrectly hidden on any post type other than `post`, even when AIPS generated that post. It now shows correctly for any post type.

## [3.3.0] - 2026-07-25

### Added
- **Per-Template Post Type**: Templates can now target any public WordPress post type (native or custom, including CPTs registered by other plugins) via a new "Post Type" selector in the Template editor. The choice is locked once the template is saved — it can't be changed on an existing template — since changing it later would orphan already-generated posts and any Integrations field mappings scoped to the old type. The Categories/Tags fields now hide themselves for post types that don't support those taxonomies, and the Integrations panel's ACF field-group picker is now scoped to the template's actual post type instead of showing every field group on the site.

## [3.2.0] - 2026-07-24

### Added
- **Third-Party Plugin Bridge**: New `AIPS_Integration_Interface` contract, `AIPS_Integration_Registry`, and `AIPS_Integration_Manager` let AIPS generate content directly into fields owned by other plugins. Ships with an Advanced Custom Fields (ACF) adapter — map a template's fields to an ACF field group (with per-field custom prompts) in the Template editor's new "Third-Party Plugin Integrations" panel, and generated posts get those ACF fields populated automatically. Other plugins can register their own adapter via the `aips_integrations_registry` filter without any AIPS core changes.

## [3.0.1] - 2026-07-07

### Added
- **Generated Post Marker**: All plugin-created posts now receive `_aips_generated_post = '1'`, making them easy to identify and filter.

### Changed
- **Private Post Meta Normalization**: Standardized plugin-owned post meta on the private `_aips_*` convention and added a migration to rename legacy partial-generation keys.

## [3.0.0] - 2026-06-21

### Added
- **Dashboard Redesign**: Complete overhaul of the admin dashboard with a new layout and improved UX. ([#1774](../../pull/1774))
- **Cache Monitor**: Full driver introspection, metadata index, and 8-tab admin UI supporting Array, DB, and WP Object Cache drivers. ([#1707](../../pull/1707))
- **Diagnostics Page**: New consolidated admin page combining status checks, seeder, telemetry, and dev tools. ([#1698](../../pull/1698))
- **Multi-Category Support for Templates**: Templates now support multiple categories (v2.9.1). ([#1728](../../pull/1728))
- **Settings Page AJAX Save**: Settings page now saves without a full page reload via AJAX. ([#1717](../../pull/1717))
- **History Page Timeline Layout**: Refactored History page into an 80/20 layout with a timeline sidebar and heartbeat auto-refresh. ([#1720](../../pull/1720))
- **DST Production Seed Script**: Added DevStackTips production seeder script. ([#1756](../../pull/1756))

### Changed
- **Planner Queue Management**: Staggered bulk-scheduled 'once' topics to improve background queue efficiency.
- **Admin History**: Replaced full page reload with AJAX table reload when retrying failed generations to improve user flow.
- Refactored multiple admin UI actions to update DOM tables dynamically without a full page reload for a smoother user experience.
- **Cache Drivers**: Reduced available cache drivers to Array, WP Object Cache, and Database for simplicity and reliability. ([#1708](../../pull/1708))
- **Sources Flow**: Optimized the NunezScheduler sources flow for better performance. ([#1723](../../pull/1723))
- **Automations Tab**: Restored Automations tab header actions and fixed embedded rendering, submenu mapping, and tab navigation semantics. ([#1731](../../pull/1731), [#1742](../../pull/1742))
- **Admin Modals**: Standardized admin modal structure and button classes across the plugin. ([#1695](../../pull/1695))
- **Author Topics UX**: Refined Author Topics action UX, accessibility, and date formatting. ([#1680](../../pull/1680))
- **Campaign Detail Page**: Enhanced Campaign detail page with additional data and features. ([#1683](../../pull/1683))
- **Edit Author Modal**: Added loading indicator to the Edit Author modal. ([#1678](../../pull/1678))
- **History Lifecycle Entries**: Finalized auxiliary history entries and hidden lifecycle containers from the History view. ([#1726](../../pull/1726))
- **Generated Posts Controller**: Hoisted date and time format options outside of loops for improved performance. ([#1750](../../pull/1750))
- **AI Agent Instructions**: Consolidated and condensed AI agent instructions files. ([#1781](../../pull/1781), [#1741](../../pull/1741))
- **DevStackTips Setup Script**: Hardened idempotency, scheduling, and rollback in the DST setup script. ([#1729](../../pull/1729))
- **WP Test Bootstrap**: Hardened against partial installs and clarified env-var scope in testing documentation. ([#1674](../../pull/1674))
- **Repository-Scale Cache Hardening**: Strengthened caching across all repository layers for stability and performance. ([#1696](../../pull/1696))

### Fixed
- **Cache Index Memory Exhaustion**: Fixed infinite recursion and unsafe `maybe_serialize()` call in `AIPS_Cache_Index` that caused memory exhaustion. ([#1718](../../pull/1718))
- **DB Cache Driver**: Fixed critical issue in the Database cache driver. ([#1705](../../pull/1705))
- **DST Seeder**: Fixed various issues in the DST seeder. ([#1787](../../pull/1787))
- **Test Suite**: Fixed `pipefail` error in test configuration. ([#1753](../../pull/1753))

# Change Log

All notable changes to this project will be documented in this file.

## [2.6.1] - 2026-05-12
### Added - Campaign Wizard & Advanced Features
- **Campaign Wizard**: Multi-step guided campaign creation flow with transaction-safe persistence
  - Per-user draft storage (`aips_campaign_wizard_draft_{user_id}`) with auto-save
  - Five-step wizard: Goal → Template → Defaults → Schedule → Review
  - Template mode selection (create new or use existing)
  - Author persona assignment for topic-based workflows
  - Multi-post-type rules: configure multiple post types per campaign with individual quantities and prompt overrides
  - Advanced scheduling: time windows, day preferences, blackout dates, seasonal end dates
  - Real-time validation and summary review before finalization
- **Campaigns Dashboard**: Dedicated admin page for campaign management
  - Campaigns list with metrics: posts generated, success rate, last/next run
  - Summary statistics: total campaigns, active, archived
  - Quick actions: pause/resume, duplicate, archive
  - AJAX-powered updates with optimistic UI
- **Multi-Post-Type Support**: Single campaigns can target multiple post types
  - Per-type quantity configuration (e.g., "3 blog posts + 2 case studies per week")
  - Optional prompt override per post type
  - JSON-encoded rules stored in `post_type_rules` column
- **Advanced Scheduling Controls**: Fine-grained timing and constraints
  - Time windows: restrict generation to specific hours (HH:MM format)
  - Day preferences: limit posting to selected weekdays (M-Su checkboxes)
  - Blackout dates: skip posting on specified dates (YYYY-MM-DD format)
  - Seasonal campaigns: auto-deactivate after end date (Unix timestamp storage)
- **Database Schema**: Extended `aips_schedule` table with 10 new columns
  - `author_id bigint(20)` - linked author persona
  - `campaign_mode varchar(20)` - template/author/hybrid workflow
  - `post_type_rules longtext` - JSON array of post-type configurations
  - `blackout_dates text` - newline-separated skip dates
  - `time_window_start varchar(5)` - HH:MM start time
  - `time_window_end varchar(5)` - HH:MM end time
  - `day_preferences varchar(255)` - comma-separated day numbers (1-7)
  - `season_end_date bigint(20) unsigned` - Unix timestamp
  - `dynamic_quantity_rules text` - future extensibility
  - `campaign_metadata longtext` - flexible JSON storage
  - Indexed: `author_id`, `campaign_mode`, `season_end_date`

### Added - Operations & System Management
- **Operations Insights Dashboard**: Unified view of system operations
  - Telemetry data export (CSV/JSON) with date range filtering
  - Bulk batch jobs monitoring and export
  - Combined system status operations panel
  - Secure AJAX actions with operation-specific nonces
- **Batch Queue System**: Large-batch processing for scheduled generation
  - Threshold-based queue activation (>10 items triggers batching)
  - `AIPS_Batch_Queue_Service` for slice-based WP-Cron scheduling
  - `AIPS_Bulk_Batch_Processor` for async multi-item jobs
  - Job strategies: `author_topic_post`, `planner_post`, `trending_topic_post`
  - Persistent state in `aips_bulk_batch_jobs` table
  - Progress tracking and automatic cleanup (daily cron)
- **Post Slices**: Sub-post content management with prompt injection
  - `AIPS_Post_Slices_Repository` with bulk operations
  - Integrated with Authors admin page for prompt customization
  - Avoid-titles diversity injection to prevent repetition
  - Per-run uniqueness seed for content variation

### Added - History & Observability
- **Enhanced History Page**: Improved generation tracking and filtering
  - Duration display for completed generations
  - Direct post links from history entries
  - Type filters (manual, scheduled, bulk)
  - Creation method badges
  - Copy session JSON button
  - View Logs modal with structured event timeline
- **Source Content Fetching**: Content-type-aware parsing
  - RSS/Atom feed support with `AIPS_Sources_Fetcher`
  - JSON and HTML content extraction
  - Fallback strategies for mixed/unknown content types
  - Daily fetch cron with persistent storage

### Added - UX & Author Workflows
- **Generate Posts Button**: Authors page quick-action bulk generation
  - Modal with template selection for trending topics
  - Batch job creation for large operations
  - Progress feedback with job status tracking
- **Datetime Standardization**: Unified time handling in cron operations
  - `AIPS_DateTime` consistency across scheduler, topics, and posts
  - Eliminates 1970 UI date bugs from mixed timestamp formats

### Changed
- **Planner Queue Management**: Staggered bulk-scheduled 'once' topics to improve background queue efficiency.
- **Template Post Duplication Fix**: Resolved issue causing duplicate posts from single template runs
- **System Status Operations**: Separated nonces per operation, direct logic execution, configurable batch sizes
- **Performance Tab**: Renamed "Cache" to "Performance" with "Enable Cache System" toggle

### Technical
- Campaign wizard uses AJAX registry pattern for centralized routing
- All advanced scheduling fields properly sanitized and validated
- Supports PHP 7.4+ compatibility (no PHP 8.2-specific syntax)
- Database migrations handle column additions via `dbDelta()`
- Version bump triggers automatic schema updates on activation

## [2.4.1] - 2026-04-15
### Added
- **Telemetry filters and richer request summaries**: the Telemetry admin page now supports AJAX filtering by request type, event category, request method, page slug search, and issue-only rows.
- **Cache observability**: all `AIPS_Cache` operations now emit telemetry events so admins can inspect cache activity, hit/miss trends, and cache-heavy requests.
- **Query diagnostics**: telemetry payloads now summarize slow queries and duplicate queries when `SAVEQUERIES` is available, using `AIPS_TELEMETRY_SLOW_QUERY_MS` and bounded query samples.

### Changed
- **Planner Queue Management**: Staggered bulk-scheduled 'once' topics to improve background queue efficiency.
- **Telemetry schema**: `aips_telemetry` now stores top-level request type, event categories, cache counters, total event count, and query anomaly counters for server-side filtering and faster list rendering.

## [2.3.1] - 2026-04-09
### Performance
- **Composite DB indexes on `aips_notifications`**: Added `KEY is_read_created_at (is_read, created_at)` and `KEY dedupe_key_created_at (dedupe_key, created_at)` to eliminate filesorts on the two hottest queries (`get_unread()` / `count_unread()` and `was_recently_sent()`). Schema updated in `AIPS_DB_Manager::get_schema()` and applied via a versioned `AIPS_Upgrades` migration (`migrate_to_2_3_1`).

## [2.0.1] - 2026-03-28
### Added
- **Observability baseline metrics**: scheduler and generation reliability metrics reviewable from System Status.
  - New `AIPS_Metrics_Repository` class — collects and exposes summary metrics from existing plugin tables (including `aips_history_log` metrics log entries; no schema changes); results are cached in WordPress transients (15-minute TTL, invalidate-able via `invalidate_cache()`).
  - **Generation metrics** (windowed, default 30 days): success rate, failure rate, partial rate, average/p50/p95 generation duration, average AI calls per completed post, image-generation failure rate, scheduled-run success rate, and recent generation outcomes (last 10 records).
  - **Queue-depth surrogates**: active schedule count and approved-topic count from existing tables.
  - New `scheduler health` section in System Status — cron hook registration status, active schedule count, approved topic queue depth, and 30-day schedule success rate.
  - New `generation metrics` section in System Status — 30-day success/failure rates with counts, generation duration percentiles, average AI call count, image failure rate, and an expandable list of the last 10 generation outcomes with status and duration.
  - 20 new PHPUnit tests covering baseline metric shapes, zero-data edge cases, window-day normalization, cache invalidation, and ISO-8601 timestamp format.
- **Correlation IDs**: run-level traceability across all history records and operational notifications.
  - New `AIPS_Correlation_ID` static class (`generate()` / `get()` / `set()` / `reset()`).
  - New `AIPS_Utilities` static helpers class with a shared `generate_uuid()` method (delegates to `wp_generate_uuid4()`, falls back to `random_int()`-based UUID v4). Removes UUID duplication previously spread across `AIPS_History_Container` and `AIPS_Correlation_ID`.
  - `correlation_id varchar(36)` column (indexed) added to `aips_history` table via the existing `dbDelta` upgrade path.
  - `AIPS_History_Repository::get_by_correlation_id()` — retrieves all records for a single run in chronological order.
  - `AIPS_History_Container` auto-inherits the active correlation ID on construction (explicit `correlation_id` in metadata takes precedence); new `get_correlation_id()` accessor.
  - `AIPS_History_Repository::create()` persists `correlation_id`; `get_history()` projects and filters by it.
  - Correlation ID propagated at scheduler/generator entry points:
    - `AIPS_Schedule_Processor` — generated at the start of automated and manual runs; reset in `finally`; included in error notification payloads.
    - `AIPS_Author_Topics_Scheduler` — scoped per-author topic generation run; reset in `finally`.
    - `AIPS_Author_Post_Generator` — scoped per-author post generation run; loop wrapped in `try/catch(\Throwable)/finally`: catch logs via logger and records a structured error entry in a history container; `finally` always resets the ID. Included in exception notification payloads.
  - 16 new PHPUnit tests covering ID lifecycle, container auto-inheritance, explicit override, cross-container sharing within a run, run isolation, and repository payload correctness.

## [refactor-post-generation-flow] - 2026-02-07
### Changed
- **Planner Queue Management**: Staggered bulk-scheduled 'once' topics to improve background queue efficiency.
- **MAJOR**: Refactored post generation to use AI Engine's Chatbot feature for conversational context
  - Content, title, and excerpt now generated in a single conversation with shared context
  - AI "remembers" previously generated components, resulting in better coherence
  - All components closely linked through conversational memory (chatId)

### Added
- Added `generate_with_chatbot()` method to `AIPS_AI_Service` for chatbot-based text generation
- Added `generate_post_components_with_chatbot()` method to `AIPS_Generator` for coordinated generation
- Added `aips_chatbot_id` setting in admin interface (Settings → Chatbot ID)
- Added comprehensive history logging for each chatbot interaction step
- Added chatbot-specific tests to validate conversation continuity
- Added `CHATBOT_GENERATION.md` documentation

### Fixed
- Fixed `AIPS_Generator` constructor to properly initialize `generation_logger` without undefined property
- Updated generator hooks test for compatibility with new chatbot-based architecture

### Technical Details
- Uses `$mwai_core->simpleChatbotQuery()` with chatId for conversation continuity
- Three-step generation: content → title (with content context) → excerpt (with full context)
- Full backward compatibility: template key still provided in hooks for template contexts
- Resilience features maintained (circuit breaker, rate limiting, retries)

## [sentinel-fix-import-sql-injection] - 2025-01-06
### Security
- [2025-01-06] Fixed a Critical SQL Injection vulnerability in `AIPS_Data_Management_Import_MySQL::import` that allowed arbitrary SQL execution (e.g., `DELETE`) by enforcing a strict whitelist of allowed SQL commands (`INSERT`, `DROP`, `CREATE`, `SET`, `LOCK`, `UNLOCK`) and validating target tables.

## [wizard-run-schedule-now] - 2025-01-05
### Added
- Added "Run Schedule Now" capability to `AIPS_Scheduler` and `AIPS_Schedule_Controller`, allowing immediate execution of schedules regardless of their timing or active status.
- Added `run_schedule_now($schedule_id)` method to `AIPS_Scheduler` for manual execution logic.
- Updated `ajax_run_now` in `AIPS_Schedule_Controller` to support `schedule_id` alongside `template_id`.

### Removed
- Removed obsolete `AIPS_Activity_Repository` and `AIPS_Activity_Controller` classes and `ACTIVITY_MIGRATION_TODO.md` file as migration to `AIPS_History_Service` is complete.

## [wizard-authors-search] - 2025-12-27
### Added
- Added client-side search functionality to the Authors list admin page.
- 
## [wizard-activity-search] - 2025-01-02
### Added
- Added server-side search functionality to the Activity Log page, allowing users to search by message and metadata.

## [wizard-clone-template] - 2025-01-01
### Added
- Added "Clone Template" functionality to allow users to easily duplicate templates with a single click.
- Added `ajax_clone_template` to `AIPS_Templates_Controller` to handle secure duplication.

## [wizard-sections-search-copy] - 2025-12-25
### Added
- Added client-side search functionality to the Prompt Sections admin page.
- Added "Copy to Clipboard" button for Prompt Section keys with visual feedback.

## [1.6.0] - 2025-12-24
### Added - Trending Topics Research Feature
- **NEW FEATURE:** AI-powered Trending Topics Research system
- Added `AIPS_Research_Service` class for AI-based trend discovery and analysis
- Added `AIPS_Trending_Topics_Repository` class for persistent topic storage
- Added `AIPS_Research_Controller` class for research workflow orchestration
- Added new database table `wp_aips_trending_topics` for storing research results
- Added "Trending Topics" admin page with filterable library interface
- Added bulk scheduling capability for trending topics
- Added topic relevance scoring system (1-100 scale)
- Added topic freshness analysis based on temporal and seasonal indicators
- Added keyword extraction and tagging for topics
- Added research statistics dashboard
- Added automated scheduled research via WordPress cron (`aips_scheduled_research`)
- Added 41 comprehensive test cases for research functionality
- Added AJAX endpoints for research operations:
  - `aips_research_topics` - Execute new research
  - `aips_get_trending_topics` - Retrieve stored topics
  - `aips_delete_trending_topic` - Remove topics
  - `aips_schedule_trending_topics` - Bulk schedule topics
- Added events for extensibility:
  - `aips_trending_topic_scheduled` - Fired when topic scheduled
  - `aips_scheduled_research_completed` - Fired after automated research

### Enhanced
- Enhanced AI Engine integration to support trend analysis prompts
- Enhanced scheduling system to support bulk operations from trending topics
- Updated plugin version to 1.6.0
- Updated documentation with Trending Topics feature information

### Technical
- Implemented Service Layer pattern for research logic
- Implemented Repository pattern for data persistence
- Implemented Controller pattern for workflow orchestration
- Added database migration system for version 1.6.0
- Added comprehensive DocBlocks for all new classes and methods
- Maintained 100% backward compatibility with existing features

## [bolt-optimize-planner-bulk-insert] - 2024-05-23
### Improved
- Optimized the Planner's "Schedule All" feature by replacing N+1 database `INSERT` queries with a single bulk `INSERT` statement, significantly reducing database load during bulk scheduling.

## [hunter-fix-scheduler-id-collision-15743482046909698209] - 2025-12-21
### Fixed
- Resolved a critical SQL column collision in the scheduler where `SELECT *` joins caused the Template ID to overwrite the Schedule ID, potentially updating the wrong database records.

## [wizard-add-history-search-8755203055436621760] - 2025-12-21
### Added
- [2025-12-21 01:48:42] Added search functionality to the Generation History page to filter posts by title.

## [bug-hunter/fix-logger-performance-12349646298244550070] - 2025-12-20
### Fixed
- 2026-05-23: Improved log reading performance by replacing O(N) `SplFileObject` seek with O(1) `fseek` tail reading, preventing potential crashes on large log files.

## [palette-a11y-fix-9149112686241413741] - 2025-12-20
### Fixed
- 2026-05-23: Improved accessibility by adding labels to voice search inputs and hiding decorative icons from screen readers.

## [bolt-logger-optimization-13857484038144494642] - 2025-12-20
### Improved
- 2026-05-23: Optimized `AIPS_Logger::get_logs` to use tail reading for large log files, improving performance from O(N) to O(1) for files larger than 100KB.

## [1.4.0] - 2025-12-21
- Refactor: Split 'admin.js' into modular files 'admin-planner.js' and 'admin-db.js' for better maintainability.

## [sentinel-secure-urls-template-controller] - 2024-05-23
### Security
- [2026-05-23] Fixed a potential XSS vulnerability in `AIPS_Templates_Controller::ajax_get_template_posts` by escaping URLs using `esc_url()`.

## [sentinel-prevent-directory-listing] - 2024-05-24
### Security
- [2026-05-24] Added empty `index.php` files to all plugin subdirectories to prevent directory listing and information disclosure.
- [2026-05-24] 🛡️ Sentinel: Fixed CRITICAL Complete Data Wipes in History Deletion. Addressed vulnerability in `AIPS_History_Repository::delete_by_status()` and `clear_history()` where passing empty arguments implicitly led to `DELETE FROM table`, erasing all history. Required explicit `all` argument to protect against accidental mass deletions.

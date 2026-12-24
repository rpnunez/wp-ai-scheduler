# Plan: Background Jobs visibility on Diagnostics → Background Processes

> **Status (2026-12-23, AIPS 3.11.1):** Implemented — `AIPS_Background_Jobs_Controller` (`class-aips-background-jobs-controller.php`) is present on `main`.

Issue: [rpnunez/wp-ai-scheduler#2455](https://github.com/rpnunez/wp-ai-scheduler/issues/2455)
Related: #2396, #2420

## 1. What exists today

| Piece | Where | Notes |
|---|---|---|
| Process table (6 rows, Start/Pause/Resume/Stop) | `templates/admin/background-processes.php:33-108` | Built from `AIPS_Background_Processes_Controller::get_snapshots()`, refreshed through Heartbeat (`aips_bg`). |
| "Recent runs" table | `templates/admin/background-processes.php:110-155` | `get_recent_runs(15)` → `$this->job_repo->query( array(), 15 )`. |
| "Background Jobs (Unified Infrastructure)" table | `templates/admin/background-processes.php:157-191` | `$job_manager->get_jobs( array(), 15 )` → **the same query** as "Recent runs". |
| Repository | `includes/job/class-aips-job-repository.php` | `query()` / `count()` filter on `job_type`, `status`, `group_name`; `search` is in the docblock but not wired in. `get_status_counts()` exists but only counts a subset by default. |
| Lifecycle | `AIPS_Job_Manager::pause/resume/cancel/retry` | All take a `job_id`. They operate on the registry hook (`aips_job_tick`). |
| Retention | `class-aips-cron-registry.php:527` | Finished jobs are pruned after 7 days. |

So most of the confusion comes from the page itself: it already lists jobs twice, under two different names.

### How processes relate to jobs

- **Process** = a named capability the admin knows about ("Internal Links Indexing", "Bulk Post Generation"). It's a *roll-up*:
  - Single-flight processes (Author Embeddings, Internal Links Indexing, Related Posts Recompute) have **at most one open job** each, so a process action equals a job action.
  - Bulk Post Generation rolls up **many** open jobs (`bulk_*`, `author_topic_post`, `planner_post`, …).
  - Link Index Scan is a `wp_aips_jobs` row of type `link_index_backfill`. That type is **not registered** in `AIPS_Job_Registry`; it runs on its own `SCAN_TICK_HOOK` and its own transitions (`AIPS_Link_Index_Service::pause_backfill()` etc.).
  - Content Indexer Queue is **not a job at all** (it's a queue plus a paused flag).
- **Job** = one concrete row in `wp_aips_jobs`. Several job types have **no process row**: `schedule_post_generation`, `schedule_batch_slice`, `author_topic_slice`. Today the admin has no way to see or act on them except the static 15-row tables.

## 2. Recommendation: one page, two zoom levels

Keep the single **Background Processes** rail item. Don't add a separate "Background Jobs" rail item or tab. Restructure the page into:

1. **Processes** (existing table, unchanged): what the plugin does in the background, with Start/Pause/Resume/Stop.
2. **Jobs** (new, replaces both "Recent runs" and "Background Jobs (Unified Infrastructure)"): every individual run in `wp_aips_jobs`, filterable and paginated.

Copy that explains the relationship once, in the Jobs panel subtitle:

> Each process runs as one or more jobs. This list shows every job, newest first. Finished jobs are kept for 7 days.

Link the two levels instead of separating them:

- Each process row whose work is job-backed gets a **"View jobs"** link. It sets the Jobs filter to that process's job types (for example Bulk Post Generation → its type list from `aips_bulk_generation_job_types`). Content Indexer Queue gets no link.
- A job row whose type belongs to a process shows the process name as a secondary label ("Part of: Bulk Post Generation").

Why not a separate tab: it's the same data at two levels of detail. Splitting it makes the admin cross-reference two screens. It also gives the impression that there are two separate systems, which is exactly the confusion we want to remove. The process table is only 6 rows, so the page stays short.

## 3. Should Jobs have Start / Pause buttons?

| Control | Per-job? | Reason |
|---|---|---|
| **Start** | **No** | A job is always created by something that knows its inputs: a process Start, topic selection on Author Topics / Planner / Research, or a schedule firing. A "Start" on a row has nothing to start. Starting stays on process rows and feature screens. |
| **Retry** (failed) | **Yes, with one exception** | This is the real gap: nothing in the UI can retry a failed job today. For registered types it maps to `AIPS_Job_Manager::retry()`. **Do not offer Retry for `schedule_post_generation`:** a failed schedule job is not a resume. A manual ("Run now") run always starts at index 0, so retrying one that created posts before failing would create duplicates; a cron run has already moved `next_run`, so a retry finds nothing due and completes without work. The Jobs panel hides the button, the details modal points admins to the Schedules screen, and `aips_jobs_retry` refuses the type (`aips_jobs_non_retryable_types`). |
| **Stop** (pending/running/paused; action `aips_jobs_cancel`) | **Yes** | Needed for jobs that have no process row (schedule and author-topic jobs). Also useful for stopping **one** bulk batch without stopping all of them, which is what the process-level Stop does. |
| **Pause / Resume** | **Not in v1** | For single-flight types it duplicates the process button. For the rest, Stop covers the "stop this" need. Each extra per-row button adds paused states the process card has to reconcile and the admin has to understand. If a real need shows up, it's cheap to add later, because the AJAX layer below is built so one more action is a few lines. |
| **Details** | **Yes** | Opens a modal with the error message, payload/result JSON, attempts and all timestamps. |

**Safety gate (required):** per-job actions are only offered for job types that `AIPS_Job_Registry::has()` knows. Unregistered or legacy rows are **read-only**. Use the process-specific copy ("Managed by Link Index Scan") only when the type maps to that process (including `link_index_backfill`). Any other unknown type gets a generic unmanaged-type explanation, not the Link Index Scan label. The reason for the backfill gate: `Job_Manager::retry()`/`resume()` would set status `pending` and schedule `aips_job_tick`. But the scan's own tick only proceeds when the status is `running`, so the scan would stall. The controller must refuse the action server-side, not just hide the button.

## 4. Implementation slices

Each slice can be merged on its own and comes with its tests.

### Slice 1: Repository filtering (`AIPS_Job_Repository`)

- Extract a private `build_where( array $filters ): array` (returns `[ $sql_fragment, $params ]`). `query()` and `count()` both use it, so the duplicate WHERE code goes away.
- `status`: accept a string **or** an array of statuses, rendered as `status IN (...)`. The repository does **not** whitelist values: an unknown value matches no rows instead of being dropped, because dropping it would silently widen the result. Whitelisting user input against the six `AIPS_Job_Record::STATUS_*` values is the controller's job (slice 2). The "Open" pill uses `array( 'pending', 'running', 'paused' )` (the controller maps the pill to that array).
- `job_type`: also accept an array (needed for "View jobs" from Bulk Post Generation, which covers several types).
- `search`: `( job_id LIKE 'term%' OR error_message LIKE '%term%' )` built with `$wpdb->esc_like()`. Trim it and cap it at 100 chars.
- `get_status_counts( array $statuses = …, array $filters = array() )`: add an optional `$filters` (applied **without** its `status` key) so the pill counts respect the type/group/search filters. The default arguments keep the current behaviour for existing callers.
- No schema change. The existing keys (`type_status`, `group_status`, `status_next_run`) cover the filters, and the 7-day pruning keeps the table small enough for `ORDER BY created_at DESC`. Revisit a `created_at` key only if benchmarks say so.
- Tests (`tests/Test_AIPS_Job_Repository.php`): each filter alone and combined, array status/type, search on job_id prefix and error text (including `%`/`_` escaping), limit/offset, `count()` parity with `query()`, filtered status counts, unknown status matches no rows.

### Slice 2: Jobs AJAX controller

New `AIPS_Background_Jobs_Controller` (`includes/class-aips-background-jobs-controller.php`). It's a separate class because `AIPS_Background_Processes_Controller` is already 1,400 lines and is about processes. Bind it in the container like the processes controller and register the actions in `AIPS_Ajax_Registry::$map`:

| Action | Purpose |
|---|---|
| `aips_jobs_query` | Filters (`status` pill key, `job_type[]`, `group_name`, `search`, `page`, `per_page` ≤ 100, default 25) → `{ jobs, total, page, per_page, status_counts }` |
| `aips_jobs_get` | One job's full detail for the modal (payload/result JSON, truncated server-side above ~50 KB) |
| `aips_jobs_cancel` | `AIPS_Job_Manager::cancel()` |
| `aips_jobs_retry` | `AIPS_Job_Manager::retry()` |

- Auth: `manage_options` plus the existing `aips_bg_nonce` (the page already localizes it). Typed input parsing: `sanitize_key` for type/status (validated against `AIPS_Job_Registry::get_definitions()` and the pill whitelist); `sanitize_text_field` for `group_name`, then exact match against `get_groups()` — do not run `sanitize_key` on groups, because it can rewrite a valid registered group (for example a space-containing extension group) and then drop the filter, widening the query to all groups; `absint` for paging.
- One row formatter, `format_job( AIPS_Job_Record )`. It returns label (registry label, falling back to the slug), group, status plus a translated status label, processed/total/failed/percent, attempts/max_retries, raw timestamps **and** `wp_date()` strings, a truncated error, `process_label` (when the type belongs to a process), and `can_cancel` / `can_retry`. The two flags are derived from status **and** `AIPS_Job_Registry::has()`.
- Cancel/retry re-check eligibility server-side (registered type, correct status) and return `AIPS_Ajax_Response` errors with translated messages. After a successful action, call `AIPS_Background_Processes_Controller::flush_summary()` so the process cards update on the next tick.
- Tests (`tests/Test_AIPS_Background_Jobs_Controller.php`): nonce missing/invalid, non-admin denied, filter sanitization (unknown type/status ignored, per_page clamped), response shape, cancel/retry happy paths, retry on a non-failed job refused, **cancel/retry on a `link_index_backfill` row refused**.

### Slice 3: UI

- `templates/admin/background-processes.php`: delete the "Recent runs" and "Unified Infrastructure" panels. Add a **Jobs** panel with:
  - Status pills with counts: All · Open · Running · Pending · Paused · Failed · Completed · Stopped.
  - Type `<select>` (registry labels) and Group `<select>`; a search box (debounced at 300 ms).
  - Columns: Job (short id with a copy button, type label, "Part of …"), Status chip, Progress bar (`processed / total`, failed count), Attempts, Created / Next run / Finished, Actions (Details, Stop, Retry). The visible label is **Stop** / **Stopped**, matching the Processes table; internal names keep `cancel`.
  - Pagination footer ("1–25 of 312", Prev/Next).
  - `<script type="text/html">` row/empty/modal templates for `AIPS.Templates.render()` (escaped). No string concatenation.
- New `assets/js/background-jobs.js` (`AIPS.BackgroundJobs`, standard module pattern), enqueued only on this tab:
  - Fetches page 1 on load. Mirrors filters into the URL with `history.replaceState`, so "View jobs" links and reloads keep their state.
  - Stop asks for confirmation through `AIPS.Utilities.confirm()`; results show via `AIPS.Utilities.showToast()`; then the current page is re-fetched (no `location.reload()`).
  - **Refresh without new polling:** the Heartbeat payload already carries `jobs` (open jobs' `to_array()`). On `heartbeat-tick`, patch progress in place for visible rows by `job_id`, and re-fetch the current page once whenever the set of open jobs (ID + status) changes. *As built:* the re-fetch returns fresh pill counts, so the planned `aips_bg_jobs` flag and Heartbeat `status_counts` were not needed and the Heartbeat payload is unchanged.
- `background-processes.js` / template: add the "View jobs" link to job-backed process rows. It sets the Jobs filter and scrolls to the panel.
- CSS for pills, the progress bar (reuse `.aips-bg-progress-bar`) and the JSON `<pre>` in the modal. Use existing `aips-btn`, `aips-table` and `.aips-modal` structures.
- All strings go through `__()`/`esc_html__()` with translator comments for placeholders; the JS strings are localized via `wp_localize_script`.

### Slice 4: Cleanup and docs

- Remove `AIPS_Background_Processes_Controller::get_recent_runs()` and the `$jobs` / `$bg_runs` variables in `render_background_processes_tab()` (`includes/class-aips-diagnostics-controller.php:406-416`). Its only other caller is `tests/Test_AIPS_Background_Processes_Controller.php:194`; update or remove that test.
- Update the tab description at `class-aips-diagnostics-controller.php:175` to something like "Processes and the jobs they run".
- Update the docblock header of `background-processes.php`, `CHANGELOG.md`, and the Background processes note in `CLAUDE.md`/`AGENTS.md` if it lists page sections.

## 5. Risks to verify during implementation

- **Retry idempotency:** `retry()` resets `attempts` and resumes from `cursor_id`, which is the same as an automatic retry. Still, check with the `background-job-reviewer` agent that `schedule_post_generation` (batch_size 1) can't create a duplicate post when the failure happened after the post was inserted.
- **Cancel during a running tick:** `Job_Manager::cancel()` unschedules the hook and sets `cancelled`. Confirm that `handle_tick()` re-reads the status before it writes progress, so an in-flight slice doesn't flip the job back to `running`/`completed`.
- **Pruning vs. the open UI:** a row can disappear between fetches when the 7-day prune runs. The UI must treat a 404 from `aips_jobs_get`, cancel or retry as "job no longer exists" (show a toast and re-fetch), not as an error.
- **Extensions:** `aips_registered_jobs` and `aips_bulk_generation_job_types` are filterable. The type dropdown and the "Part of" mapping must read them at runtime, not from constants.

## 6. Verification

```
make test-session ARGS="tests/Test_AIPS_Job_Repository.php tests/Test_AIPS_Background_Jobs_Controller.php tests/Test_AIPS_Background_Processes_Controller.php tests/Test_AIPS_Job_Manager.php tests/Test_AIPS_Diagnostics_Embedded_Templates.php"
cd ai-post-scheduler && composer lint:repository-boundary
```

Manual check: seed jobs in every status (including a failed `schedule_post_generation` and a `link_index_backfill` row). Then on the page, check that the pills, filters, search and paging work; that Stop and Retry work and that the process cards follow on the next Heartbeat tick; that the backfill row shows no actions; and that "View jobs" from Bulk Post Generation filters correctly.

Suggested reviewers per slice: `db-migration-reviewer` (slice 1), `ajax-controller-reviewer` (slice 2), `background-job-reviewer` (slices 2–3), `l10n-reviewer` (slice 3).

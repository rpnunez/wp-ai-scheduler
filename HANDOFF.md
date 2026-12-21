# HANDOFF: performance audit (#2576), PR #2585

Branch: `codex/optimize-aips` (latest commit `4b2787c89`). Issue: #2576 (findings list in the pinned comment). Plugin version: 3.11.3.

**Nothing on this branch has been test-run.** Only `php -l` has been run. Tests were written alongside each change. The first job is to run them and fix what they find.

## 1. Verify first (nothing here is confirmed)

### 1a. Run PHPUnit
Follow the agent test protocol in `TESTING.md`: one `make test-session ARGS="..."` call with all files, no `&&`/`;` chains or pipes, and stop only containers you started. Never use `make down` or `-v`.

Touched or new test files:
- New: `Test_AIPS_Dashboard_Recent_Activity`, `Test_AIPS_Monetized_Posts_List_Table`, `Test_AIPS_History_Scale_Fixes`, `Test_AIPS_History_Retention`, `Test_AIPS_Cache_Improvements`
- Extended: `Test_AIPS_Sources_Cron`, `Test_AIPS_DB_Migrations`, `Test_AIPS_Background_Processes_Controller`, `Test_AIPS_Post_Review_Repository`, `Test_AIPS_System_Info_Provider`, `Test_AIPS_WP_AI_Client_Provider`, `Test_AIPS_Embeddings_Repository`, `Test_AIPS_Embeddings_Service_Dimensions`, `Test_AIPS_AI_Call_Log`, `Test_AIPS_AI_Service_With_Provider`, `Test_AIPS_Post_Generation_Limiter`
- Existing suites most likely to break (they cover code that changed): `Test_AIPS_Cache_*`, `Test_AIPS_Repository_Cache_*`, `Test_AIPS_History_*`, `Test_AIPS_Generation_Run_Stats`, `Test_AIPS_Generation_Run_Pending_Review`, `Test_AIPS_Similarity_Evaluator_*`, `Test_AIPS_DB_Prune_*`, settings registry and cron registry tests, `Test_AIPS_Sources_Controller`.

### 1b. Known unexplained failures
- `Test_AIPS_Sources_Controller::test_manual_fetch_exception_records_attempt_reconciles_schedule_and_releases_lease` failed at line 81 (`wp_next_scheduled(HOOK)` returned false) with the first F-01 change applied. Nobody has checked whether it also fails on `main`. It may be a regression from `AIPS_Sources_Cron` (reconcile only on change, `aips_sources_cron_state`).
- `Test_AIPS_Singleton_Instances::test_ai_service_singleton` failed in an earlier run. It looks unrelated and probably pre-exists.
- The same Sources_Controller file had 6 "risky" output-buffer tests.

### 1c. Not exercised against real data
- **`has_context` virtual column** (`AIPS_DB_Migrations::migrate_to_3_11_3()`, `AIPS_History_Sql::has_context_condition()`). The migration ran on the dev DB (index `kind_context_created` exists), but the option `aips_history_has_context` read `0` afterwards, probably because two concurrent requests raced. The migration now re-checks and the daily table check retries it. Confirm the option becomes `1`, then load the History page and confirm the list returns the same rows and is fast. Test DBs use `install_tables()`, not migrations, so the fallback expression is what unit tests exercise.
- **`aips_cache_driver = auto`** on a site with a persistent object cache (Redis or Memcached). Every repository cache becomes persistent there. Look for stale data after edits.
- **Slow-result transient layer** (`AIPS_Repository_Cache_Config::remember_if_slow()` plus the epoch bump in `trait-aips-cacheable-repository.php`).

## 2. Audit harness (re-measure after tests pass)
Everything lives in `scripts/perf-audit/` (see its README). The dev site is http://localhost:18080/wp-admin/ (admin/admin), with the Google AI connector active.
- The dev DB still holds about 100x seed data (about 512,800 history rows). `docker exec <web> wp --allow-root eval-file /tmp/seed-scale.php cleanup` removes it. The script is at `scripts/perf-audit/seed-scale.php`; copy it into the container first.
- The mu-plugin recorder `aips-perf-recorder.php` is installed in the web container's `wp-content/mu-plugins/`.
- Page audit: `node run-audit.mjs pages --skip=<names> --warm=2 --expired=0 --out=<dir>`. The full run takes more than 10 minutes at this data size, so run it in the background or in slices with `--skip`. Results are written at the end; summarize with `.artifacts/audit/summarize-pass.mjs <dir>`.
- EXPLAIN pass: `node explain-queries.mjs --from=<recorder line offset> --out=<dir> --tag=<tag> --top=45`.
- Before and after data: `.artifacts/audit/rescan-post-2571/` (before) and `rescan-after-fixes/` (after, before the `has_context` and `auto` driver work). `.artifacts/` is git-ignored.
- Last measured (100x): History 41.9 s to 0.30 s, Dashboard 35.4 s to 0.98 s, Diagnostics 13.1 s to 0.02 s, Campaigns 5.8 s to 0.05 s. These were warm medians taken before the latest two changes.
- Never run the audit and PHPUnit at the same time.

## 3. Open findings (full list in the issue comment)
| ID | Status | Notes |
|---|---|---|
| F-11 | Partial | Image post-processing is mostly WordPress core (`wp_insert_attachment`, metadata generation, `wp_update_post` firing `save_post`). The AIPS share was the duplicated reconcile, now fixed. Re-measure with live AI calls via the Stress Test page (Google quota permitting). |
| F-12 | Partial | `AIPS_Partial_Generation_State_Reconciler` reconciled twice per `wp_update_post()`; now once per post state (signature in `reconcile_from_post_object()`). Check it does not skip a legitimate second pass in the block-editor REST flow, where `_thumbnail_id` is set after `save_post` (it is part of the signature, so it should not). |
| F-13 | Deliberately skipped | History log INSERT buffering. `add_log_entry` returns the insert id and the `aips_history_log_added` hook depends on it. |
| F-14 | Open | History duplicate queries; recheck against current History code. |
| F-15 | Open | Profile admin PHP time (Stress Test page, core Plugins page took 7.8 s) to separate plugin cost from Docker overhead. |
| S-07 | Open | Same as F-15. |
| F-18 | Mostly done | The fallback is cached and capped; the backfill auto-starts. Confirm the auto-start does not dispatch real jobs inside evaluator tests. |
| F-24 | Done, off by default | Opt-in `aips_history_retention_*` settings, 365 days. Not wired to the settings UI beyond the registry entries; check they render in the Settings, Cache tab. |

Other known costs left after the fixes (100x): Dashboard daily-stats closure about 290 ms, `get_partial_generations` about 230 ms, recent-runs closure about 200 ms, `plan_collapsed_page` first batch about 190 ms, `diag-bgproc` embeddings count about 54 ms.

## 4. Risks to watch
- **Large-site upgrade:** index builds happen in the upgrade request (8 history indexes, `history_ts`, `link_summary`). The virtual column is cheap; the indexes are not.
- **Estimated History totals:** on very large histories `get_history()` returns `total_estimated => true` and a lower-bound total. Check how `templates/admin/history.php` and the pager display it (the label can understate the count).
- **Staleness:** slow aggregates (over 150 ms) can be stale for up to 2 minutes if no repository mutation bumps the epoch. Direct `remember_if_slow()` callers (system totals 10 minutes, analytics stats 2 minutes, template stats and link report) rely on the epoch too.
- **Settings and prune tests:** new settings (`aips_history_retention_*`, `aips_cache_driver` default `auto`) and prune tasks (`history_rows`, `expired_cache`) may trip tests that assert counts.
- **Embeddings stash conflict:** the user has an older stash, "On main: pre-PR2302 checkout: local embeddings repository edits". This branch edits `class-aips-embeddings-repository.php` and `Test_AIPS_Embeddings_Repository.php`, so popping that stash may conflict. Do not `git stash` on this repo.

## 5. Working rules
- Commit and push only when asked. Commits end with `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`; PR bodies end with `🤖 Generated with [Claude Code](https://claude.com/claude-code)`.
- SSH push fails on this machine. HTTPS works with `git -c "credential.helper=!gh auth git-credential" push https://github.com/rpnunez/wp-ai-scheduler.git codex/optimize-aips`.
- Schema changes go in `AIPS_DB_Manager::get_schema()` with a version bump (`Version:` header and `AIPS_VERSION`); `has_context` is the exception (see above).
- Do not put the user's email in any external request.
- `scripts/perf-audit/package-lock.json` is untracked on purpose; do not commit it.

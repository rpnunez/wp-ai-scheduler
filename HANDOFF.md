# AIPS Bench implementation handoff

Branch: `codex/aips-bench`. One branch and one PR for all phases. User authorized implementation on 2026-12-08; do not merge.

Plan: `docs/superpowers/plans/2026-12-08-aips-bench.md`.
Design: `docs/superpowers/specs/2026-12-08-aips-bench-design.md`.

## Status

**LATEST (supersedes older session notes below):** Docker Desktop is blocked with “Docker Desktop is unable to start”; the mandatory `make test-session` PHPUnit protocol has not run since that infrastructure failure. No host PHPUnit substitute is being used. The isolated XAMPP V2 site is healthy: private MariaDB is on `127.0.0.1:33378`, Apache is on `http://localhost:18078` in owned session **83362**, and the official WP-CLI phar is installed under `.artifacts/aips-bench-setup/`. The first successful live functional run is `24848c19-a01c-451b-8d92-e5201310f4d9`: 2/2 posts persisted, zero duplicates/incomplete/unaccounted identities, real `apache2handler` generation SAPI, 22.89 seconds, and website-capacity evidence explicitly unsupported because competing traffic is disabled. The prior apparent “zero posts” result was an accounting bug: `get_posts()` hid private generated posts for the unauthenticated CLI user even though history and postmeta proved they existed. `AIPS_Bench_Repository::posts()` now uses a read-only repository query over post rows and ownership meta. Read-only SQL diagnostics confirmed the cause and the corrected result. V1 MariaDB crash data remains preserved; no recovery flags or deletion used.

- Phase 0: complete; contracts in `docs/AIPS_BENCH_CONTRACTS.md`; base is fetched main `dc5a67c8d`.
- Phase 1: scenario/fixture guards and crash-intent recovery passed in expanded batches. Schema artifact parses.
- Phase 2: provider/runtime/timing foundations passed. Legacy resilience fixture repair passed. Added replay-independent logical identity and shared incident-clock tests: observed red, now implemented, verifying.
- Phase 3: runner/CI/verifier and generation observer seams implemented. Below-threshold and repeated-run resource test passed. Batch direct repository contract passed (raw/cached state agree and slot persists), but reused static scheduler later reports slot=0. CI now snapshots/resets/restores static scheduler in addition to DI singletons to avoid old repository cache-driver references across PHPUnit resets; not yet verified. Do not invent slot IDs or weaken ownership checks.
- Phase 4: parser, child-process and unarmed-preflight tests passed in expanded run. Loader ownership/collision tests observed red, loader file writer/remover now implemented but unverified. Runtime boot_development_site and inline-worker tracking tests written but red not observed due Docker failure; those runtime methods are not implemented. Actual CLI registration and live load lifecycle remain unimplemented.
- Phases 5–8: active implementation. Workload-path expansion, traffic/resource observation, scorecards/comparison, HTTP realism, CI wiring, and operator docs remain outstanding; do not claim capacity coverage from the functional canary.
- No PR yet. Unique Docker stack was manually started successfully (97982 finished); subsequent sessions left it running intentionally. Docker Desktop then failed. **Cleanup pending:** stop only project `aips-bench-278c` db/web with `make stop` when daemon is restored; do not affect unrelated containers. An async question asks user to restore Docker or keep blocker documented. Do not retry until state changes and do not substitute host PHPUnit.

## Contracts found

- Scheduler due discovery defaults: limit 25, stagger 30 seconds. Preserve production settings.
- Provider interface supports text/JSON/images/embeddings; service constructor injection exists but independent cron requests use a fixed factory registry.
- `request_type` reaches AI service options; verify it survives provider option normalization before implementing fixture selection.
- Actual post persistence is `AIPS_Post_Manager`, not legacy `AIPS_Post_Creator`.
- Generation strategy fires `aips_post_generation_started`, `aips_post_generation_before_post_create`, `aips_post_generated` and incomplete events. Started carries context ID/topic; completion carries context.
- Persistent jobs use atomic repository claims. Template schedules, author schedules and bulk must use their existing entrypoints.
- Template repository `create()` requires name/prompt_template/post_status; schedule repository `create()` requires template_id/frequency/next_run.
- History repository supports delete-by-post and explicit IDs. Do not globally delete history or shared cron hooks.

## Rulings

- Existing isolated worktree is reused; create branch here, no additional worktree.
- Approved plan is organized by phases, not skill task-parser format: record phase progress here and in a local ledger rather than rewriting the approved plan to fit a task parser.
- Keep all runtime changes opt-in and narrow. Related open PRs include settings #2072, diagnostics/history #2473 and abilities stress cases #1877; no separate Bench implementation identified. Avoid their broad refactors.
- Repair only the real-options setup in `Test_AIPS_Resilience_Improvements`: eight failures were observed before Bench runtime changes, and the helpers write a global array unused by real `AIPS_Config`. Do not change production retry policy to satisfy these broken fixtures.

## Verification evidence

Latest completed batch: 91 tests / 194 assertions. The eight legacy resilience fixture failures are fixed and passed. Expected Phase 3 red: 5 missing runner/verifier errors; 3 new scenario-validation failures and 1 old request_type-omission assertion. These are now addressed; session 43265 verifies the implementation. New Phase 1 schema JSON parses; production-seam PHP syntax passed.

Subsequent evidence:
- 131 tests / 397 assertions: all passed except two Bench batch-boundary cases (no output). Root cause: CI runner initially drained persistent jobs only; large schedules still use direct `aips_process_schedule_batch` cron events. Runner updated to execute real registered callback and cleanup exact owned events.
- 139 tests / 406 assertions: repeated-run resource test passed; batch cases now execute but refuse owned identity (diagnostic added). New provider replay/incident-clock tests failed as expected and are now implemented. Phase 4 tests failed as expected for missing classes and are now implemented to their initial scope.
- Current focused session 69430: schedule/accounting/resource/provider/runtime files. No other live command sessions at last update.

Newest completed run (69430): 15 tests / 32 assertions; two batch identity errors and one cached-provider-stop failure. Replay-independent identity and shared incident clock passed. Cached-stop guard now implemented with atomic run-wide attempt ceiling; outbound HTTP guard test added (red not yet observed). All containers from that session stopped. No PHPUnit run currently active; session 97982 is infrastructure startup.

Later runs (supersede old session notes):
- 75266: 190 tests / 452 assertions, 2 batch errors + new HTTP guard red + two existing-provider failures (Meow reply model default, image exception Bearer redaction), 1 skip. Cached-stop check passed. Existing-provider failures need baseline attribution; do not silently fix unrelated code.
- 12429: 21 tests / 45 assertions, 3 errors / 2 failures: batch identity, missing Loader (expected red), unfinished-inline-worker cleanup (expected red). Raw batch-dispatch repository contract passed. HTTP guard and parser/process/preflight checks passed.
- 67782: **infrastructure failure**, “Docker Desktop is unable to start.” PHPUnit never executed; automatic cleanup also could not reach daemon. No PHPUnit command currently running.
- New guards/loader/static-scheduler refresh require verification once Docker is restored.

## Current continuation checkpoint

- Commit `968f3c4ec` contains the Bench foundations plus the private-post accounting fix.
- Local CLI `validate` and `run --dry-run` pass against the isolated site. Live run `24848c19-a01c-451b-8d92-e5201310f4d9` is the first end-to-end green functional web-cron result.
- Commits `d53a2f29f` adds the first Phase 6/7 vertical slice: bounded traffic event recording, route/status/duration accounting, offline JSON/CSV/HTML scorecards, and compatible-run comparison. These classes are syntax-checked and the report formats were exercised against the green local run; PHPUnit remains the required gate once Docker is restored.
- Commit `d03124d3` adds validated presets for `burst-100-15m`, `daily-500`, `many-schedules`, `heavy-components`, and `incident-recovery`. Validation against the isolated WP-CLI site passed for all five; these presets describe finite workloads and do not claim capacity until actually run for their configured durations.
- Commits `de6095431` and `169d76561` add explicit template-schedule, author-posts, bulk, and mixed workload adapter contracts plus a factory and PHPUnit coverage. The adapters delegate to injected production entrypoints and are intentionally not reported as live coverage until each path is wired into its real scheduler/bulk lifecycle.
- Commit `b9aff0f7` adds `docs/AIPS_BENCH.md` with XAMPP setup, CLI lifecycle, scenario precedence, ownership cleanup, PHPUnit protocol, and evidence limitations. The isolated CLI preset listing now exposes all seven bundled presets.
- The live runner now emits bounded competing traffic during the generation window when `requests_per_second` is configured. Preset `local-traffic-canary` passed as run `bd4c5f1b-0a6b-4c84-87c3-861c3e9f0c40`: 2/2 posts, 3/3 HTTP samples delivered, zero HTTP errors, Apache generation SAPI. This is a small traffic canary, not a capacity envelope; resource collectors and adequate p95 sample windows remain outstanding.
- The resource collector is now integrated into local lifecycle heartbeats. Run `f5b3a108-e8f9-41f5-9e48-2f20f2b9f4d9` passed the traffic canary with 3 resource samples, 69,206,016-byte PHP peak memory, and process CPU counters; host load average was correctly recorded as unavailable on Windows.
- The traffic observer now computes route-level p50 and p95 metrics with a 20-sample minimum. Run `7a5cf431-8da2-49ca-9770-e0e59577b5ae` recorded 3 admin samples and correctly marked p95 `inconclusive` rather than presenting a three-sample percentile as capacity evidence.
- Commit pending phase-clock verification: the local lifecycle now uses a monotonic phase clock for observation labels and reports requested warmup/baseline/load/drain/cooldown windows explicitly. Run `5e1393a6-eeff-46e2-93be-5ed0eda3acfe` remained green with the canary's zero-duration windows.
- The local runner now executes configured warmup and baseline traffic before schedule admission and cooldown traffic after drain. Preset `local-phase-canary` run `ca300ccb-b36b-4b44-97dd-0ae8ea804801` passed with 5/5 traffic deliveries and requested 1-second warmup, baseline, and cooldown windows; p95 remains inconclusive at five samples.
- Phase 4's first 20-post run `5a5284ce-af18-42dd-817c-8140694da7a4` intentionally failed its short correctness gate: 6/20 posts persisted before the 180-second drain timeout, with eight production batch continuation events still pending. The revised zero-fault `local-20-post` preset now allows the real batch window. Run `2a5d65e1-6069-45cd-a9cd-c7edd5277d34` then passed 20/20 after 711.29 seconds with 137 resource samples and real `apache2handler` generation SAPI. The successful owned run cleaned up; both results remain evidence of backlog sensitivity versus eventual completion.
- Commit `614fc470d` adds the optional HTTP fixture transport and focused tests for successful JSON, malformed payload, server-error, timeout/error normalization. Normal Bench operation remains in-process; the HTTP adapter is only used with an explicitly owned local endpoint.
- Remaining Phase 5 work expands actual author/topic, bulk and mixed entrypoints plus interruption/recovery fixtures. Remaining Phase 6/7/8 work must wire the traffic driver into the lifecycle, add resource collectors, full preset catalog, long-run evidence, HTTP realism, cleanup audit, CI workflow checks, and operator documentation.

| Run | Result |
|---|---|
| Phase 1 red | Missing `tools/bench/bootstrap.php`, expected; session stopped its db+web. |
| Phase 1 initial green | 17 tests, 27 assertions, passed. |
| Phase 2 red + existing resilience baseline | 55 tests, 103 assertions; 6 new missing-seam errors, 1 new missing-filter failure, 8 existing fixture failures. |
| Phase 1/2 expanded | 73 tests, 148 assertions; all new tests passed, the same 8 existing fixture failures remained. |
| Current combined batch | Session 19832, web startup/health pending; includes fixture repair, new invalid-input guards' red cases, and Phase 3 red cases. |
| Static | All `tools/bench/*.php` syntax checks passed; schema JSON parsed; `git diff --check` passed. |

Current startup diagnosis: own web container health says port 80 is not listening while entrypoint continues. Do not mistake this for a PHPUnit failure or restart solely due to an observation timeout. Native Windows PowerShell is used after pwsh's host-memory allocation failure.

## Next actions

1. Docker tests are blocked, not running. Check for a user reply to the pending Docker-restoration question. Preserve mandatory `make test-session` protocol; no host PHPUnit or test-route substitution. Static checks and the separately authorized local WP-CLI benchmark may continue; they do not replace required PHPUnit evidence.
2. Local setup session **35344** is live (WP core/theme/plugin install); poll it. Apache runs in owned PTY session **83362**, isolated config `.artifacts/aips-bench-setup/httpd.conf`, loopback port **18078**. MariaDB owned PID **12740**, own data directory/config under `.artifacts/aips-bench-setup/mariadb`, loopback port **33378**. Stop Apache gracefully via Ctrl-C on 83362 when done; shut down only this MariaDB with `mysqladmin --no-defaults --host=127.0.0.1 --port=33378 --user=root shutdown` after verifying ownership. Do not stop a user's shared XAMPP services.
3. Implement/verify live CLI registration and lifecycle after observing the missing command on the isolated site. Runtime boot/worker tests are pending (do not claim green). Finish missing worker tracking, development boot, run-wide lightweight counters, heartbeats, loader use and safe cleanup before exposing actual live run.
4. Continue through every remaining phase; maintain concrete test/live evidence here. All work stays on `codex/aips-bench` and one PR (none yet).
5. Follow `TESTING.md`; no host PHPUnit, direct test script, chained test sessions or output filtering. Keep unrelated containers untouched.

## Important remaining integration issues

- Native discovery hook is hourly. Live cron polling alone must not be presented as faster discovery. Record cadence; any owned initial kick or faster discovery experiment must be explicit.
- Provider per-request attempts need run-wide durable attempt limits and shared attempt accounting before live use.
- Runtime needs outbound HTTP guard, heartbeat expiry and provider validation on each call, not only initial resolution.
- Durable output identities currently include run/database IDs; replay decisions now accept a separate stable logical identity. CI maps these; local admission must do the same.
- No `wp` command/phar found on PATH or XAMPP root yet. Provision isolated XAMPP site + official WP-CLI when Phase 4 live verification is ready; do not reuse existing site data.
- Local setup now prepared: official WP-CLI 3.0.1 downloaded to ignored `.artifacts/aips-bench-setup/wp-cli.phar`, SHA256 `9FA301A5A49818ABC77F5A0C70656978487CEFC53150C1ABC3AC2562D733A161`; runs with XAMPP PHP 8.2.12. Fresh WordPress 7.2 downloaded to `C:/xampp/htdocs/aips-bench-278c`; new config names database `aips_bench_278c`, local environment and AIPS_BENCH_ENABLED=true. Plugin junction points to this worktree. No XAMPP server or database was started/created yet, WordPress is not installed yet; no existing local site data reused. Complete live setup after tests stabilize.
- Latest local setup supersedes that paragraph: isolated servers started as above; database created and WordPress installed with `--skip-email`; theme Twenty Twenty-Five 1.5 installed, activation/plugin activation still in session 35344. Private local login credentials are in `.artifacts/aips-bench-setup/access.json`; never print or commit them or include them in reports. Prepend `C:/xampp/mysql/bin;` to process PATH for WP-CLI DB commands (otherwise WP-CLI cannot find mysql). No shared site/database/config was modified.
- Guard must also suppress mail during Bench runs; local core install used `--skip-email` and no external AI calls were made.
- Hot provider counters currently rewrite the whole run option on each call; refactor to lightweight atomic counter/lease records before high-volume live runs to avoid measurement distortion. Keep SQL in Bench repository.
- No implementation PR exists yet; create a single ready-for-review PR after a usable verified milestone and keep updating it.

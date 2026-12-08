# AIPS Bench implementation handoff

Branch: `codex/aips-bench`. One branch and one PR for all phases. User authorized implementation on 2026-12-08; do not merge.

Plan: `docs/superpowers/plans/2026-12-08-aips-bench.md`.
Design: `docs/superpowers/specs/2026-12-08-aips-bench-design.md`.

## Status

- Phase 0: complete; contracts in `docs/AIPS_BENCH_CONTRACTS.md`; base is fetched main `dc5a67c8d`.
- Phase 1: core scenario/fixture implementation passed 17 tests / 27 assertions; additional crash-intent test and schema artifact pending verification.
- Phase 2: provider/runtime/timing tests written; red batch running (session 18522).
- Phases 2–8: pending. Do not narrow the goal to Phase 1.
- No PR yet. Unique stack `aips-bench-278c` started/stopped automatically by each test session; unrelated `hardcore_spence` untouched.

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

## Next actions

1. Poll Phase 2 red batch; do not start another test run while it is active.
2. Complete Phase 1 schema and crash-intent verification; implement Phase 2 provider/runtime/timing after observing red.
3. Finish the Phase 0 inventory and proceed through every remaining phase; maintain concrete test/live evidence here.
4. Follow `TESTING.md`; no host PHPUnit, direct test script, chained test sessions or output filtering. Keep unrelated containers untouched.

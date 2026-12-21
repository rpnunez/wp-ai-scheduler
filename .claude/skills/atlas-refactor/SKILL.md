---
name: atlas-refactor
description: Find and rank architectural and refactor opportunities in wp-ai-scheduler (oversized functions, singleton/new coupling, interface hygiene, magic option strings, god objects and $wpdb leaks, missing DocBlocks, dead code, naming) with measured signals, then optionally apply ONE small backward-compatible refactor with tests, an Atlas journal entry, and an Atlas PR. Use for "what should we refactor", tech-debt/architecture scans, a scheduled Atlas run, or a propose report for Ask First work.
argument-hint: "[scan|refactor|scheduled|propose] [lens: mon..sun|all | path::Symbol] [capacity=N|unlimited]"
---

# Atlas Refactor

Canonical cross-agent skill specification: [`.agents/skills/atlas-refactor/SKILL.md`](../../../.agents/skills/atlas-refactor/SKILL.md)
Human handbook: [`docs/ATLAS_REFACTOR.md`](../../../docs/ATLAS_REFACTOR.md)
Measurement tool: [`.agents/skills/atlas-refactor/resources/atlas-measure.php`](../../../.agents/skills/atlas-refactor/resources/atlas-measure.php)

Read and follow the canonical spec without diverging from it. Summary:

1. **Pick the mode** from the arguments: `scan` (read-only ranked report in `.artifacts/atlas/`), `refactor` (one target, stops before commit), `scheduled` (unattended, ends in an Atlas PR or a no-op), or `propose` (design report for Ask First work in `.artifacts/atlas/`). No argument → `scan` when the user is present, `scheduled` if unattended; `propose` is never the default.
2. **Preflight**: fetch, compute the weekday with PHP (not `TZ=… date`), list open and recently closed Atlas PRs with `gh --jq` and the title regex `^[^A-Za-z]*Atlas(]|:)` (sanity-check an empty result), build the CLAIMED and CONTESTED sets, print open Atlas PR count; `scheduled` only honors a soft cap (`ATLAS_MAX_OPEN_PRS` / `capacity=N`, default 3, `0`/unlimited disables it; named targets ignore it), and read `.build/atlas/` from `origin/main`.
3. **Measure**: `php .agents/skills/atlas-refactor/resources/atlas-measure.php --lens=<lens> --top=15`, then read the top candidates to confirm them. Exclude claimed, contested, and recently refactored targets.
4. **Ask First** (new pattern/layer, >3-file split, schema change, provider contract change): `propose` writes the propose report; `scheduled` skips and records "needs human decision"; `scan` lists them in the scan report; `refactor` asks the user with `AskUserQuestion` and waits — never guess.
5. **Refactor (`refactor` / `scheduled` only):** one target with strict backward compatibility (hooks, options, cron/AJAX names, public signatures, schema), optional-parameter DI fallbacks, and DocBlocks.
6. **Verify (`refactor` / `scheduled` only):** `php -l`, `composer lint:repository-boundary`, and the targeted tests (covering plus new test files) in one `make test-session ARGS="..."` per `TESTING.md`. They must pass. The full suite is not a gate, because `main` has known pre-existing failures. In `scheduled` mode, unavailable targeted PHPUnit is a no-op (revert changes, write `.artifacts/atlas/YYYY-MM-DD-noop.md`, no PR); in `refactor`, finish Phase 5 (journal + INDEX rewrite) then stop without commit/PR unless the user accepts tests-deferred work.
7. **Journal (`refactor` / `scheduled` only):** write a new `.build/atlas/YYYY-MM-DD-<slug>.md` and run `php .agents/skills/atlas-refactor/resources/atlas-index.php --write` only after targeted tests passed, or in `refactor` mode on the tests-deferred path from item 6 (journal + INDEX, then stop without commit/PR unless the user accepts). A `scheduled` PHPUnit no-op from item 6 must not create a journal or rewrite INDEX. Commit, push, or open a PR only when the user asks (or in `scheduled` mode when tests passed), with the `Atlas-Target`/`Atlas-Lens`/`Atlas-Files` header lines.

## Useful agents
- `.claude/agents/bootstrap-dependency-reviewer.md` — container bindings, constructor side effects, class moves (Tue/Fri lenses).
- `.claude/agents/db-migration-reviewer.md` — `$wpdb` moves into repositories (Fri lens).
- `.claude/agents/ajax-controller-reviewer.md` — logic extracted out of controllers.
- `.claude/agents/generation-pipeline-reviewer.md` — refactors touching `AIPS_Generator` or generation strategies.

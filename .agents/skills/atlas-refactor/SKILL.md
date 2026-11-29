---
name: atlas-refactor
description: Find and rank architectural and code-quality refactor opportunities in wp-ai-scheduler (oversized functions, singleton/new coupling, interface hygiene, magic option strings, god objects and $wpdb leaks, missing DocBlocks, dead code and naming) using measured signals, then optionally apply ONE small backward-compatible refactor with tests, a journal entry, and an Atlas PR. Supports read-only scan, interactive refactor, unattended scheduled (Jules) runs, and a propose report for Ask First work.
---

# Atlas Refactor (v4.2)

Atlas finds the structural bottleneck worth fixing next, proves it with numbers, and fixes **one** of them per run without breaking anything. Read `AGENTS.md` and `TESTING.md` first; the Layer separation, Settings pattern, and Dependency injection sections of `CLAUDE.md` define what "correct" looks like.

**Human handbook** (modes, lenses, CLI flags, artifacts, Jules): [`docs/ATLAS_REFACTOR.md`](../../../docs/ATLAS_REFACTOR.md). This skill file is the **run procedure**. Do not copy the handbook into the session unless the operator asked how to *use* Atlas rather than to *run* a mode. When executing a named mode, follow the phases below; if a human-facing detail is missing here, read the matching section of the handbook once.

Measurement tool (read-only, host PHP): [`resources/atlas-measure.php`](resources/atlas-measure.php)

## Modes

Pick the mode from the invocation; when no argument is given, use `scan` if a human is in the session and `scheduled` if the run is unattended.

| Mode | Invocation | Phases | Writes code? | Opens PR? |
|---|---|---|---|---|
| `scan` | `atlas-refactor scan [lens\|all]` | 0 (steps 1–7; never stop for scheduled capacity), 1, 2 → report | No | No |
| `refactor` | `atlas-refactor refactor [lens\|path::Symbol]` | 0–5, then stop | Yes, one target | Only if the user asks |
| `scheduled` | `atlas-refactor scheduled` (Jules / cron) | 0–6 | Yes, one target | Yes |
| `propose` | `atlas-refactor propose [lens\|path::Symbol]` | 0 (steps 1–7; never stop for scheduled capacity), 1, 2 → propose report | No | No |

Mode differences that matter:

- **`propose`:** same research as `scan`, but the output is a design for an Ask First (or user-named) target. Write `.artifacts/atlas/YYYY-MM-DD-propose.md` from `resources/propose-template.md`. Make no code changes. Optionally say that `feature-slicing` can turn the proposal into slices; do not run that skill unless the user asks.
- In `scheduled` mode, Ask First targets are still skipped (nobody can approve). `propose` is how a human captures them instead of losing them.
- **Lens**: `scheduled` uses the weekday rotation. `scan`, `propose`, and `refactor` use the lens or target the user named, else the weekday lens.
- **Capacity (Phase 0.5):** open Atlas PR count is **advisory**, not a hard stop.
  - `scan`, `propose`, and `refactor` always continue. List open Atlas PRs and note the count.
  - `scheduled` uses a **soft cap**: if open Atlas PRs ≥ limit, no-op with "No-op: scheduled capacity reached" unless the invocation set an override. Default limit is `3`. Override with env `ATLAS_MAX_OPEN_PRS` (integer; `0` = unlimited) or a plain argument `capacity=N` / `unlimited`.
  - An explicit target (`path::Symbol` or a path under `ai-post-scheduler/`) **ignores the cap** in every mode. CLAIMED, CONTESTED, and "file already in an open PR" still skip that target.
- **Commit, push, PR**: in `refactor` mode only when the user asks for them. `scheduled` mode always ends in a PR or a no-op report.

## Phase 0: Preflight (mandatory, before touching any code)

1. `git fetch --all --prune`. Get the weekday in the schedule's timezone with PHP, which honors IANA zones everywhere:
   `php -r 'echo (new DateTime("now", new DateTimeZone("America/New_York")))->format("N"), PHP_EOL;'` (1 = Mon … 7 = Sun).
   Do not use `TZ=America/New_York date +%u`: on Git for Windows it silently falls back to UTC, and on runners the bare clock is UTC.
2. **Collect existing work.** Jules opens PRs under the repo owner's account, so authorship does not identify agents; the **title prefix** does. Atlas PR = title matches `^[^A-Za-z]*Atlas(]|:)` case-insensitively. That covers "[Atlas] Sat: …" (the Phase 6 format), "Atlas: …", "🏗️ Atlas: …", and "⚡ Atlas: …": the leading `[^A-Za-z]*` already absorbs emoji and an opening `[`, and `(]|:)` accepts either the closing bracket or the colon. The pattern needs no backslashes, so it survives every shell. Do not "improve" it with bracket classes such as `[[]`: `gh`'s jq regex engine (Oniguruma) reads `[[]` as a nested class and the filter then silently matches nothing. Use `gh`'s built-in `--jq` (standalone `jq` may not be installed):
   - Open Atlas PRs:
     `gh pr list --state open --limit 100 --json number,title,headRefName,body,files,labels --jq '.[] | select(.title|test("^[^A-Za-z]*Atlas(]|:)";"i"))'`
   - All open PRs (any agent or human), for the conflict check:
     `gh pr list --state open --limit 100 --json number,title,headRefName,files --jq '.[] | {number,title,files:[.files[].path]}'`
   - Recently closed/merged Atlas PRs: `gh pr list --state closed --limit 100 --json number,title,headRefName,body,files,mergedAt,closedAt`, filtered with the same title test (`--jq '.[] | select(.title|test("^[^A-Za-z]*Atlas(]|:)";"i"))'`), keeping entries merged or closed within the last 30 days.
   - **Sanity check:** an empty Atlas list is suspicious when `.build/atlas/` on `main` has recent entries or the legacy journal shows recent runs. Cross-check with the loose filter `select(.title|test("atlas";"i"))`. If that finds Atlas-style titles the strict filter missed, the filter is broken: STOP and report it rather than continuing with empty CLAIMED/CONTESTED sets.
   - If `gh` is missing, unauthenticated, or errors, try any other GitHub tooling you have (e.g. a GitHub MCP server). If you still cannot list PRs: **STOP, no-op, report the limitation.** Do not guess from remote branch names; Jules names its own branches and old ones are never deleted.
3. Build a **CLAIMED set**: every file path, class, and function named in Atlas PR titles, bodies, and `Atlas-Target:` lines, plus every file those PRs changed (open, or merged/closed in the last 30 days). Ignore `.build/**`, `ai-post-scheduler/vendor/**`, `composer.lock`, `coverage/` when comparing files. Any open PR from ANY agent (Bolt, Sentinel, Palette, Vera, Quill, …) or human touching a candidate file is a conflict.
4. Build a **CONTESTED set**: any target with two or more Atlas PRs closed unmerged in the last 30 days, or one open Atlas PR plus one closed unmerged. Contested targets are skipped (record "needs human decision").
5. **Capacity:** count open Atlas PRs from step 2.
   - Always print the list and the count in the final report.
   - Resolve limit: argument `capacity=N` or `unlimited` wins; else `ATLAS_MAX_OPEN_PRS`; else `3`.
   - `scan` / `propose` / `refactor`: never stop because of this count.
   - `scheduled`: if limit > 0 and count ≥ limit and the user did not name an explicit target, STOP with "No-op: scheduled capacity reached" and list the PRs. Do not open another PR.
   - Never treat capacity as permission to touch CLAIMED/CONTESTED files.
6. **Read memory** from `main`, not your working tree: `git ls-tree --name-only origin/main .build/atlas/` and `MSYS_NO_PATHCONV=1 git show origin/main:.build/atlas/<entry>.md` for entries from the last 30 days, plus the legacy `.build/atlas-journal.md` (`MSYS_NO_PATHCONV=1 git show origin/main:.build/atlas-journal.md`, read-only; skim its tail). The `MSYS_NO_PATHCONV=1` prefix is harmless elsewhere; on Git for Windows (Git Bash) it is required, because without it the `rev:path` argument is rewritten as a Windows path and `git show` fails with "ambiguous argument". For each open Atlas PR, read any `.build/atlas/*.md` it adds (from its files list). Never edit or delete existing entries.
7. **Journal index (Phase 0.6):** after step 6, also `MSYS_NO_PATHCONV=1 git show origin/main:.build/atlas/INDEX.md` when that path exists on `main`. INDEX is generated from journal files; do not treat it as authoritative over the journals themselves. When ranking in Phase 2, treat a journal **Follow-up** other than `none`/empty as a candidate **boost** for the same `path::Symbol` named in **Target** (do not auto-select that target in `scheduled` if the follow-up work is Ask First).

## Phase 1: Choose the lens

Weekday rotation (used by `scheduled`, and as the default otherwise):

| Day | Lens | Tool section |
|---|---|---|
| Mon | Oversized functions (>20 LOC) → extract composable private/protected helpers | `mon` |
| Tue | Hard coupling: `::get_instance()` / `::instance()` singleton calls and `new` of collaborators inside methods → constructor injection via `AIPS_Container` and existing interfaces (`includes/interface-aips-*.php`). Do NOT flag `$mwai` inside `includes/providers/`. | `tue` |
| Wed | Interface/contract hygiene: public methods that callers use through a concrete class although an `interface-aips-*.php` exists (or the interface is missing a method the implementation exposes); type-hints on concrete classes where the interface suffices. Behavior-neutral. | `wed` |
| Thu | Hardcoded option names, magic strings/numbers → `AIPS_Config` defaults / class constants, following the Settings pattern in `CLAUDE.md` | `thu` |
| Fri | God objects / mixed responsibilities → SRP split, including `$wpdb` leaking outside repositories (cf. `composer lint:repository-boundary`) and logic in controllers or templates. Max 3 files per pass. | `fri` |
| Sat | Missing or stale DocBlocks and comments on recently changed code (`git log --since=30.days`) | `sat` |
| Sun | Dead code, duplicate logic (Rule of Three), naming inconsistent with `class-aips-*` / `AIPS_*` conventions | `sun` |

Test-coverage gaps belong to Vera; do not open tests-only PRs.

## Phase 2: Measure and select ONE target

1. **Measure, don't eyeball.** `phpcs`/`phpmd` are not configured here. Run the bundled tool from the repo root (it writes nothing unless `--json-out` is set):
   ```bash
   php .agents/skills/atlas-refactor/resources/atlas-measure.php --lens=<mon|tue|wed|thu|fri|sat|sun|all> --top=15
   ```
   Options: `--json` (machine-readable), `--json-out=PATH` (write that JSON to PATH as well as stdout when `--json` is set), `--min-loc=N` (Mon threshold, default 20), `--since-days=N` (Sat window, default 30), `--exclude-path=REL` (repeatable; skip files whose repo-relative path contains this substring), `--class=AIPS_Foo` (only rows whose file, symbol, option, where, or members contain this string), `--extra-dir=REL` (repeatable extra PHP trees; `includes/` and `templates/` are already scanned). If its output is long, redirect it to a file in your scratch directory and read that.
   Supplement with `rg`, `wc -l`, and `cd ai-post-scheduler && composer lint:repository-boundary`. Any extra throwaway script goes in a scratch directory **outside the repo**.
   Treat the numbers as ranking signals, not verdicts. Known blind spots: dynamic calls; intentional `$wpdb` in DB manager/migrations/cache/job stores; magic numbers in array indexes may still appear; duplicate hash misses reformatted copies; JS/CSS not measured.
2. **Verify the top candidates by reading them.** Confirm the problem is real and that the fix fits Phase 3's constraints before ranking it first. Check callers with `rg` (including `tests/` and `templates/`).
3. **Exclude** any candidate that is in the CLAIMED or CONTESTED set, shares a file with any open PR, or was refactored by Atlas in the last 30 days (per `.build/atlas/`), unless an entry explicitly lists a follow-up.
4. **Ask First targets** (new architectural pattern or layer, split into more than 3 files, DB schema change, provider adapter contract change):
   - `refactor`: ask the user and wait; never guess.
   - `scheduled`: skip and record "needs human decision".
   - `scan`: list them in the scan report.
   - `propose`: write the propose report for the highest-ranked Ask First candidate (or the named target) and stop. If none, no-op with why.
5. Take the highest-ranked remaining candidate. If none qualifies for the lens, try the next lens in the table. If none qualifies at all: **No-op, report why, open no PR.** `propose` does not continue to step 5; it stops per step 4 and the propose mode output section.

### `scan` mode output

Stop after step 5 and write `.artifacts/atlas/YYYY-MM-DD-scan.md` (gitignored; never commit it) with, per lens scanned: the top candidates with their measurement, a one-line diagnosis for each one you verified by reading, the recommended technique, an S/M/L effort estimate, and the exclusions (CLAIMED, CONTESTED, Ask First) with reasons. End with the single recommended next target. Make no code changes; `git status` must be clean of tracked changes.

### `propose` mode output

Stop after the Ask First handling in step 4 (highest-ranked Ask First candidate, or the user-named target) and write `.artifacts/atlas/YYYY-MM-DD-propose.md` from [`resources/propose-template.md`](resources/propose-template.md) (gitignored; never commit it). Make no code changes; `git status` must be clean of tracked changes. No journal entry.

## Phase 3: Refactor (small and incremental)

- One logical domain. No "Big Bang" changes. Preserve strict backward compatibility: hooks (`do_action`/`apply_filters` names and args), option names, cron hook names, AJAX action names (`AIPS_Ajax_Registry::$map`), public method signatures, and DB schema. Verify variable scoping and side effects when moving code.
- When injecting a dependency, keep the old constructor signature working (optional parameter with a container/default fallback) so existing callers and tests don't break. Pattern already used in the codebase: `?AIPS_Foo $foo = null` then `$this->foo = $foo ?: AIPS_Container::get_instance()->make(AIPS_Foo::class)` (or `new AIPS_Foo()` when unregistered). Prefer the interface type when one exists.
- Respect request-context boot: don't make a constructor eagerly build collaborators that the current context (`boot_cron`/`boot_ajax`/`boot_admin`/`boot_frontend`) never needs; lazy getters are fine.
- Do not refactor logic you don't fully understand. Don't abstract prematurely (Rule of Three).
- Apply the Campground Rule. Add meaningful comments. Create or update a DocBlock for every function you add or modify.
- A new class follows the `class-aips-*.php` filename convention, tabs, `array()` syntax, and the `ABSPATH` guard (`AGENTS.md`).
- Keep scratch work (extraction scripts, notes, `.txt` dumps) outside the repo. Nothing but intended source, test, and journal files may be committed.

## Phase 4: Verify

- `php -l` on every touched PHP file, and `cd ai-post-scheduler && composer lint:repository-boundary`.
- Add or update PHPUnit tests that pin the behavior you preserved: new files named `Test_AIPS_<Name>.php` (class `Test_AIPS_<Name>`, extends `WP_UnitTestCase`), matching neighbors in `ai-post-scheduler/tests/`.
- **Test gate: targeted tests.** Run the test files that cover the touched code plus every test file you added or changed, all in one invocation per the Agent test protocol in `TESTING.md`: `make test-session ARGS="tests/Test_A.php tests/Test_B.php"`. Every one of them must pass. Find the covering files with `rg -l "<ClassName>" ai-post-scheduler/tests`. Do not filter output through `grep`/`head`/`tail`; redirect to a scratch file if long. Without Docker (CI parity): `make test-ci`, or `cd ai-post-scheduler && AIPS_WP_TEST_SKIP_DB_CREATE=true composer test` (needs a WP test library and MySQL; `composer test:setup` prepares it).
- The full suite (`make test-session` with no ARGS) is **not** required. `main` carries known pre-existing failures, so it cannot serve as a pass/fail gate. If you do run it, report its counts in the PR, but don't gate on them.
- If a targeted test fails, even for a reason unrelated to your change, do not open a PR; report the failure.
- `refactor`: if targeted tests cannot be run, still complete Phase 5 (write the journal and run `atlas-index.php --write`), then stop: tell the user, and do not commit or open a PR unless they explicitly accept a comments-only / tests-deferred change.
- `scheduled`: if targeted tests cannot be run, **No-op**: revert or discard the working tree changes (including the new journal file), write a gitignored `.artifacts/atlas/YYYY-MM-DD-noop.md` explaining Docker/PHPUnit was unavailable, and open **no** PR. Do not claim a run that did not happen.
- A comments-only DocBlock change still needs the covering test file to run if one was added or required by Phase 4. No exception for "comments only".
- A fresh worktree has no `.env`, so Docker Compose falls back to fixed container names that collide with other checkouts. Copy `.env.example` to `.env` and set unique `AIPS_WEB_CONTAINER`/`AIPS_DB_CONTAINER`/`AIPS_PMA_CONTAINER` and free `WP_PORT`/`MYSQL_PORT`/`PHPMYADMIN_PORT`/`XDEBUG_PORT` before the first test run. Never `make down` or `-v`.
- Report what you started and stopped (containers), per `TESTING.md` cleanup rules.

## Phase 5: Journal (one new file per run, never edit old ones)

Create `.build/atlas/YYYY-MM-DD-<target-slug>.md`:

```markdown
# YYYY-MM-DD - [Refactor Title]

- **Target:** [path/to/file.php::Class_or_function]
- **Lens:** [the lens]
- **Context:** [The structural problem identified, with the measurement]
- **Decision:** [The pattern or technique applied]
- **Backward compatibility:** [Steps taken]
- **Consequence:** [Trade-offs accepted]
- **Follow-up:** [Remaining work on this target, or "none"]
- **Tests:** [Tests added/updated, and exactly what was run]
```

After writing the journal file, rebuild the index from the repo root (rewrites only `.build/atlas/INDEX.md`):

```bash
php .agents/skills/atlas-refactor/resources/atlas-index.php --write
```

`refactor` mode stops here: summarize the change, the test results, the journal path, and the updated INDEX, and ask whether to commit / open a PR.

## Phase 6: Re-check, then present (`scheduled`, or `refactor` when asked)

1. Re-run the open-PR query. Abort (no PR) if any open PR now shares your target or files, OR any open PR body contains the same `jules.google.com/task/<id>` as your task (a second submission of the same task is a duplicate).
2. Diff allowlist: `git diff --name-only origin/main` may list only files under `ai-post-scheduler/(includes|templates|assets|tests|config)/`, plus your `.build/atlas/` journal entry and `.build/atlas/INDEX.md`. Anything else (scratch scripts, `.txt` dumps, `.artifacts/`, `vendor/`, `composer.lock`) must be removed first.
3. Branch (requested; Jules may rename it): `atlas/<lens>-<target-slug>`. Title: `[Atlas] <Lens>: <Target>`. Add the label `atlas` only if it already exists (`gh label list --search atlas`).
4. PR body must begin with these machine-readable lines (future runs parse them), then a blank line:

   ```
   Atlas-Target: path/to/file.php::Symbol
   Atlas-Lens: <lens>
   Atlas-Files: <comma-separated files changed>
   ```

   Then include: **Tangle** (the bottleneck, with the measurement that ranked it), **Detangle** (the approach), **Tests** (what was added and what was run), **Journal** (the entry path), and **Not Chosen** (other candidates skipped, and why).

## Final report (every mode)

State the mode and lens, the target (or "No-op" and why), the top measurements, exclusions with reasons, Ask First items needing a human decision, exactly which tests ran with results, containers started/stopped, the journal path and `.build/atlas/INDEX.md` when a journal was written, the gitignored noop path when `scheduled` could not run tests, and the PR link, the scan report path, or the propose report path.

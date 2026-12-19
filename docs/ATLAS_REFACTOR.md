# Atlas Refactor — handbook

Atlas is the measured refactor skill for this repository. It finds the next structural bottleneck, ranks it with numbers, and (when you ask) applies **one** small backward-compatible change with tests and a journal entry.

This file is the **human handbook**: how to invoke it, what each mode and lens does, which knobs exist, and where reports land. Agents that *run* Atlas still follow the step-by-step procedure in [`.agents/skills/atlas-refactor/SKILL.md`](../.agents/skills/atlas-refactor/SKILL.md). Do not paste this handbook into the skill; the skill is the runbook, this page is the operator guide.

| Audience | Read |
|---|---|
| You (operator) | This file, then pick a mode below |
| Agent implementing a run | `SKILL.md` (procedure). Open this handbook only if a human-facing explanation is missing from the skill |
| Jules / cron | `scheduled` mode in the skill, plus [Capacity](#capacity) and [Unattended runs](#unattended-runs-jules--cron) here |

---

## High-level summary

**What it is.** A weekday-rotated “pick the worst hotspot and cut one slice” loop. It is not a full rewrite, not PR Xray, and not matrix-review. Those remain separate skills.

**Four modes.**

| Mode | Changes code? | Opens a PR? | When to use it |
|---|---|---|---|
| `scan` | No | No | “What should we refactor next?” Ranked report only |
| `refactor` | Yes, **one** target | Only if you ask | Interactive session; stops after journal |
| `propose` | No | No | Ask First work (new layer, >3-file split, schema, provider contract) as a design, not a guess |
| `scheduled` | Yes, one target | Yes, or a no-op | Unattended Jules/cron. Skips anything that needs a human |

**Lenses** pick *what kind* of problem to look for (`mon` … `sun`, or `all` in `scan`). If you omit the lens, Atlas uses today’s weekday in `America/New_York`.

**Capacity.** Open Atlas PR count is **advisory**. Interactive modes always run. `scheduled` has a soft cap (default 3) you can disable. File conflicts (CLAIMED / CONTESTED / another open PR on the same files) still skip a target.

**Hard rules that never go away.** One logical domain per run. Strict backward compatibility (hooks, options, cron/AJAX names, public signatures, schema). Targeted PHPUnit must pass before a `scheduled` PR. Never edit old journal files; only append a new one and rewrite `.build/atlas/INDEX.md`.

---

## How to call it

Arguments are **plain words**, not strict flags. The skill reads the first matching mode, then an optional lens or target, then optional capacity.

### Claude Code

```
/atlas-refactor
/atlas-refactor scan
/atlas-refactor scan tue
/atlas-refactor scan all
/atlas-refactor refactor
/atlas-refactor refactor fri
/atlas-refactor refactor ai-post-scheduler/includes/class-aips-cron-registry.php::AIPS_Cron_Registry
/atlas-refactor propose
/atlas-refactor propose wed
/atlas-refactor scheduled
/atlas-refactor scheduled unlimited
/atlas-refactor scheduled capacity=0
```

With no argument: **`scan`** if a human is in the session, **`scheduled`** if the run is unattended. `propose` is never the default.

Phrases like `/atlas-refactor scan the coupling lens` also work; the agent maps “coupling” to `tue`.

### Codex, Jules, or any other agent

Point them at the skill:

> Follow `.agents/skills/atlas-refactor/SKILL.md` in **scan** mode with lens **all**.

> Follow `.agents/skills/atlas-refactor/SKILL.md` in **scheduled** mode with `capacity=0`.

### Measurement only (no skill, no git writes)

From the **repository root**, host PHP:

```bash
php .agents/skills/atlas-refactor/resources/atlas-measure.php --lens=tue --top=15
php .agents/skills/atlas-refactor/resources/atlas-measure.php --lens=all --json
php .agents/skills/atlas-refactor/resources/atlas-measure.php --lens=thu --class=AIPS_Config --json-out=.artifacts/atlas/measure.json
```

---

## Modes in detail

### `scan`

1. Preflight (fetch, Atlas PRs, CLAIMED/CONTESTED, print capacity, read journals + INDEX).
2. Measure the named lens, or `all`, or today’s weekday.
3. Read the top candidates; exclude claimed / contested / recently refactored files.
4. Write **`.artifacts/atlas/YYYY-MM-DD-scan.md`** (gitignored).

The report lists, per lens: measurement, a one-line diagnosis you (the agent) verified by reading code, a recommended technique, S/M/L effort, exclusions, and **one recommended next target**. Working tree must stay clean of tracked changes.

### `refactor`

Same research, then:

1. If the target is Ask First → **ask you and wait**. Never guess.
2. Apply one backward-compatible refactor (Phase 3 in the skill).
3. `php -l`, `composer lint:repository-boundary`, targeted `make test-session ARGS="…"`.
4. New journal + `atlas-index.php --write`.
5. **Stop.** Summarize. Commit / PR only if you ask.

If tests cannot be run at all: still write the journal and INDEX, then stop without commit/PR unless you explicitly accept tests-deferred work.

### `propose`

Same research as `scan`, but the output is a **design** for an Ask First (or user-named) target, using [`.agents/skills/atlas-refactor/resources/propose-template.md`](../.agents/skills/atlas-refactor/resources/propose-template.md).

Writes **`.artifacts/atlas/YYYY-MM-DD-propose.md`**. No code, no journal, no PR. Optional next step: ask for `feature-slicing` (not auto-run).

Use this when `scheduled` would skip the item as “needs human decision.”

### `scheduled`

Unattended full loop (Phases 0–6): research → one refactor → tests → journal → INDEX → PR titled `[Atlas] <Lens>: <Target>`, or a no-op.

Because nobody can answer:

- Ask First targets are **skipped** (use `propose` later).
- Soft capacity can stop the run (see below).
- If targeted PHPUnit cannot run: **discard all changes**, write `.artifacts/atlas/YYYY-MM-DD-noop.md`, **open no PR**. Do not journal a failed run.

---

## Lenses (weekday rotation)

Timezone for the default lens is always **`America/New_York`**, computed with PHP `DateTimeZone` (not `TZ=… date`, which is wrong on Git for Windows).

| Arg | Day | Looks for | Typical fix |
|---|---|---|---|
| `mon` | Mon | Functions over 20 code lines (`--min-loc` to change) | Extract private/protected helpers |
| `tue` | Tue | `::get_instance()` / `::instance()` / `new AIPS_*` inside methods | Constructor injection via `AIPS_Container`; skip `$mwai` in `includes/providers/` |
| `wed` | Wed | Concrete type-hints where an `interface-aips-*.php` exists; public methods missing from the interface | Type-hint the interface; extend the interface if needed (behavior-neutral) |
| `thu` | Thu | Hardcoded `aips_*` option literals; magic-number signals | `AIPS_Config` defaults / class constants |
| `fri` | Fri | God objects, `$wpdb` outside repositories (including templates) | SRP split, max 3 files per pass unless you approve more |
| `sat` | Sat | Missing DocBlocks on files changed in the last `--since-days` (default 30) | Comments only, still with covering tests |
| `sun` | Sun | Unreferenced private methods, duplicate bodies, `AIPS_*` / `class-aips-*` naming | Delete, extract, or rename |
| `all` | — | Every section above | `scan` only, in practice |

**Not Atlas’s job:** tests-only PRs (Vera), UI copy (Palette), isolated bugs (Hunter).

You can also name a **target** instead of a lens:

```
ai-post-scheduler/includes/class-aips-foo.php::AIPS_Foo
```

A path under `ai-post-scheduler/` counts as an explicit target (capacity ignore, see below).

---

## Capacity

| Situation | Behavior |
|---|---|
| `scan` / `propose` / `refactor` | Always continue. Report how many Atlas PRs are open |
| `scheduled`, default | If open Atlas PRs ≥ **3**, no-op: “No-op: scheduled capacity reached” |
| Override | Env `ATLAS_MAX_OPEN_PRS` (integer; **`0` = unlimited**) or argument `capacity=N` / `unlimited`. Argument wins over env |
| Explicit target | Cap is **ignored** in every mode |

**Still blocking (not capacity):**

- **CLAIMED** — file/class/function on an Atlas PR (open, or merged/closed in the last 30 days)
- **CONTESTED** — two+ unmerged Atlas attempts in 30 days, or one open + one closed unmerged
- Any **open PR** (any agent or human) that already touches the candidate file

Atlas PRs are detected by title, not author:

```
^[^A-Za-z]*Atlas(]|:)
```

That matches `[Atlas] Sat: …`, `Atlas: …`, and emoji-prefixed titles. Do not “improve” the regex with `[[]` — `gh --jq` (Oniguruma) treats that as a nested class and matches nothing.

---

## Ask First

These need a human before code:

- Brand-new architectural pattern or layer
- Split into **more than 3 files**
- DB schema change
- Provider adapter contract (`includes/providers/`, `AIPS_AI_Provider_Interface`)

| Mode | What happens |
|---|---|
| `refactor` | Ask and wait |
| `scheduled` | Skip; record “needs human decision” |
| `scan` | List in the scan report |
| `propose` | Write the propose report for the top Ask First item (or the named target) |

---

## Measurement CLI

Script: [`.agents/skills/atlas-refactor/resources/atlas-measure.php`](../.agents/skills/atlas-refactor/resources/atlas-measure.php)

Read-only except `--json-out`. Scans `ai-post-scheduler/includes/` and `ai-post-scheduler/templates/` by default. Numbers are **ranking signals**, not verdicts — always read the code.

| Flag | Meaning |
|---|---|
| `--lens=` | `mon` … `sun` or `all` (default `all`) |
| `--top=N` | Rows per section (default 15) |
| `--json` | JSON on stdout |
| `--json-out=PATH` | Always write JSON to PATH; stdout JSON only if `--json` also set |
| `--root=` | Treat this directory as the repo root (used by fixtures) |
| `--min-loc=N` | Mon oversized-function threshold (default 20) |
| `--since-days=N` | Sat recency window (default 30) |
| `--exclude-path=REL` | Repeatable. Skip paths containing this substring |
| `--class=AIPS_Foo` | Keep rows whose `file` / `symbol` / `option` / `where` / `members` contain this string. Applied **before** `--top` (`total` = all matches) |
| `--extra-dir=REL` | Repeatable extra PHP trees |

Unknown `--lens` exits **2**.

**Sections you will see**

- `mon` — oversized functions  
- `tue` — coupling score per class  
- `wed_hints` / `wed_gaps` — concrete hints and interface gaps  
- `thu` — `aips_*` option literals; `thu_magic` — numeric literals (allowlist 0, 1, 2, -1, 100; skips `$var[n]` when detected)  
- `fri_god` / `fri_wpdb` / `fri_templates` — size, `$wpdb` outside `*-repository.php`, `$wpdb` in templates  
- `sat` — undocumented functions in recently changed files  
- `sun_dead` / `sun_dup` / `sun_naming` — unreferenced privates, duplicate bodies, naming  

**Known blind spots:** dynamic calls (`call_user_func`, `$this->$method()`, string hook callbacks) can look “dead”; `$wpdb` in DB manager / migrations / cache / job stores is often intentional; duplicate hash misses reformatted copies; JS/CSS is not measured.

Fixtures for the script live under `.agents/skills/atlas-refactor/resources/fixtures/` and are **not** scanned in a normal run (pass `--root=` at that tree to self-test).

---

## Journal and INDEX

Each successful (or tests-deferred `refactor`) run adds **one new file**:

`.build/atlas/YYYY-MM-DD-<target-slug>.md`

Required fields: Target, Lens, Context, Decision, Backward compatibility, Consequence, Follow-up, Tests.

Then rebuild the index (the only file in that directory a run may rewrite):

```bash
php .agents/skills/atlas-refactor/resources/atlas-index.php
php .agents/skills/atlas-refactor/resources/atlas-index.php --write
```

Without `--write`, prints the table to stdout. With `--write`, writes `.build/atlas/INDEX.md`.

Columns: `date`, `target`, `lens`, `follow-up`, `tests_run` (`yes` / `no` / `unknown`), `file`.

- Empty Follow-up becomes `none`.
- `tests_run=no` if Tests mentions `NOT been run`, `could not run`, or `deferred`.
- `tests_run=yes` if Tests mentions `phpunit`, `test-session`, or `passed` (and did not match the no-pattern first).

Preflight reads journals and INDEX from **`origin/main`**, not your dirty tree. A Follow-up other than `none` **boosts** that `path::Symbol` in ranking. `scheduled` still will not auto-pick Ask First follow-ups.

Never edit or delete old journal entries.

---

## Tests (write modes)

Follow `TESTING.md` (Agent test protocol):

```bash
make test-session ARGS="tests/Test_A.php tests/Test_B.php"
```

One invocation, covering files plus any tests you added. Full suite is **not** a gate (`main` has known failures).

| Mode | Tests cannot run |
|---|---|
| `refactor` | Journal + INDEX, then stop; no PR unless you accept tests-deferred |
| `scheduled` | Revert everything, write gitignored noop report, **no PR**, no journal |

Comments-only DocBlock work still needs the covering test file to run if Phase 4 added or required one.

---

## PR shape (`scheduled`, or `refactor` when you ask)

- Branch: `atlas/<lens>-<target-slug>`
- Title: `[Atlas] <Lens>: <Target>`
- Label `atlas` only if it already exists
- Diff allowlist: `ai-post-scheduler/(includes|templates|assets|tests|config)/` plus the new journal and `INDEX.md`
- Body **must start with**:

```
Atlas-Target: path/to/file.php::Symbol
Atlas-Lens: <lens>
Atlas-Files: <comma-separated files changed>
```

Then: **Tangle**, **Detangle**, **Tests**, **Journal**, **Not Chosen**.

Abort the PR if another open PR now shares the files, or if a Jules task id is duplicated in another PR body.

---

## Artifacts (what appears where)

| Path | Committed? | Who writes it |
|---|---|---|
| `.artifacts/atlas/YYYY-MM-DD-scan.md` | No (`.artifacts/` gitignored) | `scan` |
| `.artifacts/atlas/YYYY-MM-DD-propose.md` | No | `propose` |
| `.artifacts/atlas/YYYY-MM-DD-noop.md` | No | `scheduled` when PHPUnit cannot run |
| `.artifacts/atlas/*.json` | No | `--json-out` |
| `.build/atlas/YYYY-MM-DD-*.md` | Yes | `refactor` / `scheduled` journal |
| `.build/atlas/INDEX.md` | Yes | `atlas-index.php --write` |
| `.build/atlas-journal.md` | Legacy, read-only | Historic runs |

---

## Unattended runs (Jules / cron)

Replace a pasted Atlas v4.2 prompt with:

> Follow `.agents/skills/atlas-refactor/SKILL.md` in scheduled mode.

To ignore the open-PR pile-up:

> … in scheduled mode with `capacity=0`.

The agent must have `gh` (or another GitHub API) authenticated. If it cannot list PRs, it **stops** — it must not guess from leftover Jules branches.

---

## Related skills (do not merge into Atlas)

| Skill | Relationship |
|---|---|
| `feature-slicing` | Optional after `propose` |
| `pr-xray` | Deep review of **one** Atlas PR after it exists |
| `matrix-review` | Scenario-traced review of a risky split / DI move |
| `pr-portfolio-triage` | Rank many open PRs, including Atlas ones |

Atlas remains “measure and cut one slice.” Review skills remain “prove it.”

---

## Operator checklist

1. Want a map? `/atlas-refactor scan all`
2. Want a cut you will review? `/atlas-refactor refactor` (or name a file)
3. Want a design for a scary split? `/atlas-refactor propose`
4. Want Jules to keep the campground tidy? scheduled, with `capacity=0` if you are happy to have more than three Atlas PRs open
5. After merge, skim `.build/atlas/INDEX.md` for Follow-up rows that are not `none`

---

## File map (implementation)

| Path | Role |
|---|---|
| `.agents/skills/atlas-refactor/SKILL.md` | Canonical **run procedure** for every agent |
| `.claude/skills/atlas-refactor/SKILL.md` | Thin Claude Code wrapper |
| `.codex/skills/atlas-refactor/SKILL.md` | Thin Codex wrapper |
| `.agents/skills/atlas-refactor/resources/atlas-measure.php` | Ranking CLI |
| `.agents/skills/atlas-refactor/resources/atlas-index.php` | INDEX generator |
| `.agents/skills/atlas-refactor/resources/propose-template.md` | Propose report shape |
| `docs/ATLAS_REFACTOR.md` | This handbook |

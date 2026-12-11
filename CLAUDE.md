# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Canonical references

`AGENTS.md` is the canonical cross-agent instruction source. It is imported here so it is always in context:

@AGENTS.md

This file adds Claude Code-specific orientation and does not duplicate what is already there.

## Claude Code subagents and skills

Project-scoped subagents live in `.claude/agents/` and are auto-delegated by Claude Code based on their `description` field, or invoked by name:

| Subagent | When to use |
|---|---|
| `qa-reviewer` | Read-only acceptance-criteria, test-quality, edge-case, and verification review for PR Xray |
| `ajax-controller-reviewer` | Reviewing complete AJAX action paths, authorization, typed input, responses, and denied paths |
| `db-migration-reviewer` | Reviewing schema, migrations, persistence, queries, upgrade safety, and data preservation |
| `background-job-reviewer` | Reviewing cron, batch, managed background processes, lifecycle state, idempotency, and cleanup |
| `l10n-reviewer` | Reviewing translation APIs, placeholders, plurals, language stores, and output-context escaping |
| `feature-slicer` | Breaking a feature request into independently testable, mergeable slices |
| `generation-pipeline-reviewer` | Reviewing generation semantics across contexts, prompts, providers, entry points, and recovery |
| `bootstrap-dependency-reviewer` | Reviewing autoloading, boot contexts, container bindings, class moves, and optional dependencies |
| `pr-portfolio-analyst` | Ranking multiple PRs by readiness, overlap, blockers, risk, and merge order |
| `pr-xray-coordinator` | Resolving one PR's intent, commits, risk, reviewer routing, and coverage ownership |
| `pr-xray-adjudicator` | Validating and consolidating PR Xray evidence and assigning the final verdict |
| `pr-xray-report-assembler` | Writing PR Xray reports and creating a validated downloadable ZIP |

Skills (step-by-step implementation guides) live in `.claude/skills/`:
`ajax-controller-changes`, `db-changes`, `feature-slicing`, `generation-changes`, `pr-portfolio-triage`, `pr-xray`, `matrix-review`, `admin-ui-changes`, `batch-job-changes`, `sql-batch` (read-only SQL diagnostics on dev/prod via `make sql-batch`), `atlas-refactor` (scan / refactor / scheduled / propose; measured ranking; advisory Atlas PR count; scheduled requires targeted PHPUnit; handbook [`docs/ATLAS_REFACTOR.md`](docs/ATLAS_REFACTOR.md)), `aips-grill-me` (one-question-at-a-time requirements interview, with a recommended default each time, for underspecified tasks before implementation).

Saved multi-agent workflows live in `.claude/workflows/`:
- `.claude/workflows/ajax-security-sweep.md` — fans out one agent per AJAX controller to audit security compliance.
- `.claude/workflows/db-migration-audit.md` — audits table schemas, `$wpdb` repository isolation, and migrations.
- `.claude/workflows/generation-pipeline-sweep.md` — sweeps generation contexts, prompt builders, logging, and retry backoff.
- `.claude/workflows/pr-portfolio-triage.md` — ranks and routes multiple open PRs without claiming deep-review approval.
- `.claude/workflows/pr-xray.md` — deep single-PR review with routed domain reviewers, adjudication, and report packaging.
- `.claude/workflows/matrix-review.md` — two-phase scenario-matrix and execution-traced deep code review with unified diff patches.

## Claude Code project config

- `.claude/settings.json` holds the shared permission allow/deny rules and hooks. The hooks live in `.claude/hooks/aips-hooks.php` (PHP, so they run anywhere PHP does):
  - **PreToolUse(Bash):** denies what `TESTING.md` forbids (`make down/clean/prune`, volume removal, `bash -lc` wrappers, calling `run-docker-test.sh` directly, filtering or chaining test runs). Raw `phpunit` / `composer test` triggers an approval prompt instead, except in cloud sessions.
  - **PostToolUse(Write|Edit):** `php -l` on PHP, the repository-boundary lint on controllers/services, and a check that blocks newly added `alert()` / `confirm()` / `location.reload()` in `assets/js/`.
  - **SessionStart:** reports this checkout's instance, URLs and container state.
- The `run-aips` skill (`.claude/skills/run-aips/`) covers launching and driving this checkout's WordPress to verify a change in the real app.
- `.claude/launch.json` defines the Browser pane dev server `aips-wordpress` (`make preview`, `scripts/preview-wp.sh`).
- `.worktreeinclude` copies `.env` into new worktrees. The copied instance id is detected, and the worktree gets its own containers and ports (`scripts/lib/aips-instance.sh`, shared by `start-dev.sh`, `make test*` and `make preview`).
- Cloud environment plan: `.claude/docs/2026-11-24-cloud-environment-setup-plan.md`.

## Commands

Run PHPUnit ONLY as specified in the "Agent test protocol" in `TESTING.md`: `make test-session ARGS="tests/Test_A.php tests/Test_B.php"` (all files in one invocation; stops the containers it started). Do not use PowerShell/`bash.exe -lc` wrappers, `scripts/run-docker-test.sh` directly, `&&`/`;` chains or `grep`/`head`/`tail` pipes, and do not run `./start-dev.sh` just to test. Run `make composer-install` once for the dev dependencies. Clean up: stop any containers you started (never `make down`/`-v`), delete scratch files, and report what you started/stopped.

```bash
# Tests in the web container, against a separate wp_tests DB
make test-session ARGS="tests/Test_AIPS_DB_Migrations.php"   # single file, stops what it started (preferred)
make test ARGS="tests/Test_AIPS_DB_Migrations.php"           # same, leaves the stack up
make test                                            # full suite
make test ARGS="--fresh"                             # recreate wp_tests first
make test-coverage                                   # HTML in ai-post-scheduler/coverage/ (let it finish)

# Same thing without make
bash scripts/run-docker-test.sh tests/Test_AIPS_DB_Migrations.php

# CI-parity host runner (needs host PHP + Composer)
make test-ci            # = bash scripts/run-wp-tests-docker.sh

# Directly (when a WP test env is already installed in the shell); run from ai-post-scheduler/
cd ai-post-scheduler
composer test
composer test:verbose
composer test:coverage

# Skip DB creation (host/CI environments without create permissions)
export AIPS_WP_TEST_SKIP_DB_CREATE=true
cd ai-post-scheduler && composer test

# Repository boundary lint
cd ai-post-scheduler && composer lint:repository-boundary
```

Docker development environment:

```bash
./start-dev.sh          # First-time provisioning (also: make start-dev). Prompts for GOOGLE_API_KEY;
                        # --import-sql dump.sql seeds the DB; logs to .artifacts/start-dev-*.log
make start              # Start existing containers
make stop               # Stop (keeps containers and data)
make down               # Remove containers (keeps volumes)
make shell              # Bash in WordPress container
make logs               # Follow all container logs
make test               # PHPUnit in the web container
make test-coverage      # Coverage (text + HTML)
make urls               # Print all service URLs
```

Local URLs (Docker, default ports; ports are auto-assigned per checkout and stored in `.env`, run `make urls`): WordPress `http://localhost:8080` · Admin `http://localhost:8080/wp-admin` (admin/admin) · phpMyAdmin `http://localhost:8082`

Performance benchmarks:

```bash
cd ai-post-scheduler
php bin/benchmark.php --wp-core-dir=/tmp/wordpress
php bin/benchmark.php --wp-core-dir=/tmp/wordpress --baseline-file=../.github/performance-baseline.json --fail-on-regression
```

## Architecture

### Request-context boot

`AI_Post_Scheduler::init()` (in `ai-post-scheduler/ai-post-scheduler.php`) is the context-dispatch entry point, registered on the `init` hook. The singleton itself is created on `plugins_loaded` (priority 5) via `aips_init()`. `init()` always calls `boot_common()`, then exactly one context branch:

| Context | Boot method | What it loads |
|---|---|---|
| WP-Cron | `boot_cron()` | Lazy closures for schedulers, batch processors, embeddings, sources, notifications |
| AJAX | `boot_ajax()` | One controller resolved from `AIPS_Ajax_Registry` |
| Admin | `boot_admin()` | Admin menu, assets, settings, onboarding, notifications, reconciler |
| Frontend | `boot_frontend()` | Admin toolbar node only |

This means only the classes required for the current request type are ever instantiated.

### AJAX routing

Every `wp_ajax_*` action must be registered in `AIPS_Ajax_Registry::$map` (`includes/class-aips-ajax-registry.php`) mapping `action_name => ControllerClass`. `boot_ajax()` reads `$_REQUEST['action']`, resolves the controller, and constructs it — the constructor registers the hook, WordPress fires it. Never add ad hoc AJAX registrations outside the registry.

### Dependency injection

`AIPS_Container::get_instance()->make(ClassName::class)` resolves registered singletons and interface aliases. Core bindings are registered in `AI_Post_Scheduler::register_container_bindings()`. Interface aliases (e.g. `AIPS_History_Service_Interface` → `AIPS_History_Service`) are also registered there.

### Layer separation (enforced)

- **Controllers** (`class-aips-*-controller.php`): AJAX hook registration, nonce/capability checks, sanitization, `AIPS_Ajax_Response` JSON responses.
- **Repositories** (`class-aips-*-repository.php`): all `$wpdb` SQL. Never write SQL in controllers, services, or templates.
- **Services** (`class-aips-*-service.php`): business logic and orchestration — no direct DB calls.
- **Templates** (`templates/admin/*.php`): presentation only; no SQL, no heavy logic.

### Settings pattern

Three mandatory steps for any new option:
1. Default in `AIPS_Config::get_default_options()`.
2. Register via `register_setting()` in `AIPS_Settings::register_settings()`, reading default from step 1.
3. Read via `AIPS_Config::get_instance()->get_option('key')`.

### Schema changes

1. Update `AIPS_DB_Manager::get_schema()`.
2. `install_tables()` + `dbDelta` do the rest — no extra wiring.
3. Bump `Version:` header and `AIPS_VERSION` in `ai-post-scheduler.php`.
4. Create a repository class for any new table.

Migrations entry point: `AIPS_DB_Migrations::check_and_run()`.

### Generation pipeline

The core content-generation flow uses context objects rather than ad hoc parameters: `AIPS_Template_Context`, `AIPS_Topic_Context`, and `AIPS_Generation_Context` (built by `AIPS_Generation_Context_Factory`). `AIPS_Generator` drives generation; `AIPS_Generation_Logger` + `AIPS_History_Service` + `AIPS_Correlation_Id` provide observability. Prompt assembly goes through shared prompt builders, never string concatenation in callers.

### Bulk/batch jobs

Background jobs (post generation, indexing, embeddings, recomputes, scans) are unified under `AIPS_Job_Manager` and defined in `AIPS_Job_Registry`.

### Background processes

Background jobs and processes are coordinated through `AIPS_Job_Manager` and `AIPS_Background_Processes_Controller`. Domain services (`AIPS_Author_Embeddings_Service`, `AIPS_Internal_Links_Indexing_Service`, `AIPS_Relationships_Recompute_Service`, `AIPS_Schedule_Generation_Service`, `AIPS_Bulk_Generator_Service`, `AIPS_Link_Index_Service`) act as job slice handlers. The UI (admin bar pulse, Internal Links card, Diagnostics → Background Processes) is driven by `assets/js/background-processes.js` over the Heartbeat API; never poll separately. The Diagnostics tab shows two levels of the same work: **Processes** (`AIPS_Background_Processes_Controller`, one row per process with Start/Pause/Resume/Stop) and **Jobs** (`AIPS_Background_Jobs_Controller` + `assets/js/background-jobs.js`, every `wp_aips_jobs` row with filters, details, Stop and Retry). Per-job Stop/Retry is allowed only for types registered in `AIPS_Job_Registry`; process-owned job types are listed in `AIPS_Background_Processes_Controller::get_process_directory()`. New heavy background jobs should register in `AIPS_Job_Registry`.

### JavaScript module pattern

Each JS file in `assets/js/` follows the same structure:
```js
(function($) {
  'use strict';
  window.AIPS = window.AIPS || {};
  var AIPS = window.AIPS;

  AIPS.ModuleName = {
    init() { this.bindEvents(); },
    bindEvents() { $(document).on('event', '.selector', this.handler.bind(this)); },
    handler(e) { ... }
  };

  $(document).ready(function() { AIPS.ModuleName.init(); });
})(jQuery);
```

Key JS rules:
- **HTML generation**: always `AIPS.Templates.render(id, data)` (auto-escaped) or `AIPS.Templates.renderRaw(id, data)` (trusted HTML only). Never string concatenation.
- **Toasts**: `AIPS.Utilities.showToast(message, type)` — never `alert()`.
- **Confirm dialogs**: `AIPS.Utilities.confirm(message, heading, buttons)` — never `confirm()`.
- **DOM refresh**: re-fetch via AJAX and re-render with `AIPS.Templates`; never `location.reload()`.

### Template layout structure

Admin pages follow: `div.wrap.aips-wrap` → `div.aips-page-container` → `div.aips-page-header` / `div.aips-content-panel`. Buttons use `aips-btn` with variants (`aips-btn-primary`, `aips-btn-danger`, etc.). Tables use `table.aips-table`. Modals: `.aips-modal` → `.aips-modal-content` → `.aips-modal-header` / `.aips-modal-body` / `.aips-modal-footer`.

## Testing policy

Run PHPUnit for code changes: run the tests that cover (or were added for) the touched code, plus static/syntax checks on touched files, and note any suite you could not run in the response. Run tests with `make test-session ARGS="tests/Test_X.php"` (see the Agent test protocol in `TESTING.md`); for host-side `composer test`, use `AIPS_WP_TEST_SKIP_DB_CREATE=true` if DB creation is unavailable.

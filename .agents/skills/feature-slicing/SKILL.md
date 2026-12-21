---
name: feature-slicing
description: Decompose large wp-ai-scheduler features or refactors into small, vertical, independently testable and mergeable implementation slices across schema, repositories, services, AJAX controllers, and admin UI. Use when planning multi-part initiatives or splitting large work.
---

# Feature Slicing Skill

Use this skill to break a `wp-ai-scheduler` feature or refactor into implementation slices that are independently testable, reviewable, and mergeable. Read `AGENTS.md` and `TESTING.md` before planning.

## Scope
- Planning and decomposition for plugin features across DB schema/migrations, repositories, services, cron/background jobs, AJAX controllers, admin UI, and PHPUnit tests.

## Required Workflow
1. **Define Outcomes First**
   - Write concrete user-visible outcomes and technical acceptance criteria for the overall initiative.
2. **Slice by Dependency Chain**
   - Suggested order when cross-layer work must be staged:
     1. Schema, migrations, and repository layer (`AIPS_DB_Manager`, `AIPS_DB_Migrations`, `AIPS_*_Repository`),
     2. Services, generation contexts, or background process logic (`AIPS_Container` bindings),
     3. AJAX routing and controller wiring (`AIPS_Ajax_Registry`),
     4. Admin UI templates, JS (`AIPS.Templates`), and localization (`AIPS_Admin_L10n`),
     5. Telemetry, diagnostics, and observability polish.
3. **Keep Slices Vertical Where Practical**
   - Each slice must leave the plugin in a working state and include the minimal production code plus PHPUnit tests needed for high confidence.
4. **Set Merge Gates & Risk Labels Per Slice**
   - Specify exact `make test-session ARGS="..."` suites to pass for each slice.
   - Note applicable risk labels (e.g., `schema-change`, `ajax-registry`, `generation-pipeline`, `admin-ui`, `security-sensitive`) and rollback/fallback considerations.
5. **Cross-Check Overlap**
   - Confirm no open PR already owns or conflicts with the same files or acceptance criteria before starting implementation.

## Guardrails
- Avoid monolithic PRs mixing unrelated refactors with feature delivery.
- Preserve repository SQL boundaries, `AIPS_Ajax_Registry` routing, atomic repeater sync, and relational clone invariants inside every slice.
- Ensure each slice can be reviewed and reverted independently.

## Useful References
- `AGENTS.md`
- `TESTING.md`
- `docs/DEVELOPMENT_GUIDELINES.md`
- `docs/AI_AGENT_REFERENCE.md`
- `ai-post-scheduler/tests/`

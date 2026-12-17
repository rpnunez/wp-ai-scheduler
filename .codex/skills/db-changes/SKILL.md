---
name: db-changes
description: Implement or review database schema updates, table definitions, indexes, version bumps, repositories, and upgrade migrations in wp-ai-scheduler via AIPS_DB_Manager and AIPS_DB_Migrations.
---

# DB Changes Skill

Canonical skill definition: [`.agents/skills/db-changes/SKILL.md`](../../../.agents/skills/db-changes/SKILL.md)

Read and follow [`.agents/skills/db-changes/SKILL.md`](../../../.agents/skills/db-changes/SKILL.md) without duplicating or diverging from its workflow:
1. Prefer additive `dbDelta`-safe updates in `AIPS_DB_Manager::get_schema()`, add idempotent upgrade logic in `AIPS_DB_Migrations::check_and_run()`, and bump both `Version:` and `AIPS_VERSION` in `ai-post-scheduler/ai-post-scheduler.php`.
2. Isolate all `$wpdb` SQL inside `AIPS_*_Repository` classes (preserving atomic repeater sync and clone parity) and verify via `php -l` and `make test-session ARGS="..."` per `TESTING.md`.

## Useful agents
- `.codex/agents/db-migration-reviewer.toml` — post-implementation schema, migration, and repository review

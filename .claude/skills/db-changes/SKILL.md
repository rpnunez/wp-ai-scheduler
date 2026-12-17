---
name: db-changes
description: Implement or review database schema updates, table definitions, indexes, version bumps, repositories, and upgrade migrations in wp-ai-scheduler via AIPS_DB_Manager and AIPS_DB_Migrations.
---

# DB Changes Skill

Canonical cross-agent skill specification: [`.agents/skills/db-changes/SKILL.md`](../../../.agents/skills/db-changes/SKILL.md)

Use this skill when implementing or reviewing database schema, table, index, repository, or upgrade migration changes in `wp-ai-scheduler`.

## Required workflow

Follow [`.agents/skills/db-changes/SKILL.md`](../../../.agents/skills/db-changes/SKILL.md):

1. **Update schema, migrations & version**: Prefer additive changes in `AIPS_DB_Manager::get_schema()`, add idempotent upgrade logic in `AIPS_DB_Migrations::check_and_run()` when needed, and bump both `Version:` and `AIPS_VERSION` in `ai-post-scheduler/ai-post-scheduler.php`.
2. **Enforce repository & relational invariants**: Keep all `$wpdb` SQL in `AIPS_*_Repository` classes, provide atomic group sync for repeater/collection child rows, and duplicate relational mappings on clone operations.
3. **Validate**: Run `php -l`, `composer lint:repository-boundary`, and targeted schema/migration PHPUnit tests via `make test-session ARGS="..."` per `TESTING.md`.

## Useful agents
- `.claude/agents/db-migration-reviewer.md` — review pass across schema, migrations, persistence, queries, and upgrade safety

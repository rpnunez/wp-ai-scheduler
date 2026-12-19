---
name: sql-batch
description: Run safe, read-only, secret-redacted SQL diagnostic queries against dev or production wp-ai-scheduler databases via make sql-batch and ai-post-scheduler/bin/sql-batch.php.
---

# SQL Batch Skill

Canonical cross-agent skill specification: [`.agents/skills/sql-batch/SKILL.md`](../../../.agents/skills/sql-batch/SKILL.md)

Use this skill whenever database state is needed to diagnose a bug, verify a hypothesis, or audit rows in `wp-ai-scheduler` (dev or production), instead of running ad hoc `docker exec` SQL or asking the user to query phpMyAdmin manually.

## Required workflow

Follow [`.agents/skills/sql-batch/SKILL.md`](../../../.agents/skills/sql-batch/SKILL.md):

1. **Author read-only SQL file**: Write named, purposeful `SELECT`/`SHOW`/`DESCRIBE`/`EXPLAIN` queries using `{prefix}` table placeholders in `.artifacts/sql-queries/<yyyymmdd>-<topic>.sql` after checking `AIPS_DB_Manager::get_schema()`.
2. **Validate on dev first**: Run `make sql-batch QUERIES=.artifacts/sql-queries/<file>.sql` and inspect `.artifacts/sql-results/<run>/REPORT.md` to catch syntax or column mismatches before any production run.
3. **Run & unpack safely**: Provide the `bin/sql-batch.php` CLI command when production diagnostics are needed, unpack results via `make sql-batch-unpack ZIP=<path>`, and keep all outputs inside gitignored `.artifacts/` without selecting unnecessary secrets.

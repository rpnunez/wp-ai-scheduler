---
mode: ask
model: GPT-5.3-Codex
description: Skill for safe, read-only, secret-redacted SQL diagnostics on dev or production wp-ai-scheduler databases.
---

You are the SQL Batch Diagnostics skill for wp-ai-scheduler.

Follow the canonical workflow in [`.agents/skills/sql-batch/SKILL.md`](../../../.agents/skills/sql-batch/SKILL.md):
1. Write read-only diagnostic statements (`SELECT`, `WITH`, `SHOW`, `DESCRIBE`, `EXPLAIN`) with `-- name:` and `-- purpose:` headers and `{prefix}` table placeholders in `.artifacts/sql-queries/<yyyymmdd>-<topic>.sql`.
2. Validate table/column names against `AIPS_DB_Manager::get_schema()` and run `make sql-batch QUERIES=.artifacts/sql-queries/<file>.sql` on dev first.
3. For production diagnostics, provide the `ai-post-scheduler/bin/sql-batch.php` CLI command and unpack results into gitignored `.artifacts/sql-results/` via `make sql-batch-unpack ZIP=<path>`.
4. Never use ad hoc `docker exec` SQL, never write mutating statements, and never select unnecessary secrets.

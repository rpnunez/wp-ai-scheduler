---
name: sql-batch
description: Run safe, read-only, secret-redacted SQL diagnostic queries against dev or production wp-ai-scheduler databases via make sql-batch and ai-post-scheduler/bin/sql-batch.php.
---

# SQL Batch Skill

Canonical skill definition: [`.agents/skills/sql-batch/SKILL.md`](../../../.agents/skills/sql-batch/SKILL.md)

Read and follow [`.agents/skills/sql-batch/SKILL.md`](../../../.agents/skills/sql-batch/SKILL.md) without duplicating or diverging from its workflow:
1. Write read-only diagnostic queries (`SELECT`, `WITH`, `SHOW`, `DESCRIBE`, `EXPLAIN`) using `{prefix}` table placeholders in `.artifacts/sql-queries/<yyyymmdd>-<topic>.sql` after checking `AIPS_DB_Manager::get_schema()`.
2. Validate on dev first via `make sql-batch QUERIES=.artifacts/sql-queries/<file>.sql`, use `ai-post-scheduler/bin/sql-batch.php` + `make sql-batch-unpack ZIP=<path>` for production runs, and keep all outputs inside gitignored `.artifacts/`.

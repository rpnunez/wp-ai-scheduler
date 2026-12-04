---
name: sql-batch
description: Run safe, read-only, secret-redacted SQL diagnostic queries against dev or production wp-ai-scheduler databases via make sql-batch and ai-post-scheduler/bin/sql-batch.php. Use whenever database state is needed to diagnose a bug, verify a hypothesis, or audit rows instead of using docker exec SQL or phpMyAdmin.
---

# SQL Batch Skill

Use this skill whenever you need data from a database to diagnose a bug, verify a hypothesis, or audit state in `wp-ai-scheduler` (dev or the user's production site), instead of running ad hoc `docker exec` SQL or asking the user to paste queries into phpMyAdmin.

## Scope
- Tool: `ai-post-scheduler/bin/sql-batch.php` (reads credentials from `wp-config.php`), driven on dev by `make sql-batch` / `scripts/sql-batch.sh`.
- Runner guarantees: CLI only, read-only statements only (`SELECT`, `WITH`, `SHOW`, `DESCRIBE`, `EXPLAIN`), read-only transaction, 60 s timeout, 10,000-row cap, secrets redacted (`[REDACTED]`), output never written inside the WordPress directory.

## Required Workflow
1. **Write the queries to a file**, never inline in a shell command: `.artifacts/sql-queries/<yyyymmdd>-<topic>.sql` (gitignored).
   ```sql
   -- name: stuck_batch_jobs
   -- purpose: Are there bulk jobs stuck in "running" for over an hour? (bug #123)
   SELECT id, status, updated_at FROM {prefix}aips_bulk_batch_jobs WHERE status = 'running' AND updated_at < NOW() - INTERVAL 1 HOUR;
   ```
   - One statement per query, terminated with `;`. Give every query a `-- name:` (letters, digits, `_`, `-`) and a `-- purpose:` (shown in the report, stating what the answer decides).
   - Use `{prefix}` for the table prefix, never a hard-coded `wp_`.
   - Prefer targeted queries (`COUNT(*)`, `GROUP BY`, `LIMIT`, explicit column lists) over `SELECT *`; select only needed columns so personal data and long text stay out of the report. Verify real table/column names in `AIPS_DB_Manager::get_schema()` first.
2. **Validate on dev first**: `make sql-batch QUERIES=.artifacts/sql-queries/<file>.sql`. This catches syntax errors and wrong column names before the user spends a production run. Read `.artifacts/sql-results/<run>/REPORT.md` and fix any `ERROR`/`REFUSED` entries. Dev data may be empty—you are validating the SQL, not the production answer.
3. **Give the user the production command** (the file may need to be uploaded or pasted via a heredoc; see "SQL diagnostics" in `TESTING.md`):
   ```bash
   php /home/USER/sites/SITE/public_html/wp-content/plugins/ai-post-scheduler/bin/sql-batch.php ~/queries.sql
   ```
   Tell them it prints `RESULTS_ZIP=...`, to download that zip, and then to run `make sql-batch-unpack ZIP=<path>` (or tell you where they saved it so you can unpack it).
4. **Read the results** from `.artifacts/sql-results/<run>/`: read `REPORT.md` first (environment fingerprint, per-query status, first 25 rows), then `queries/NN_name.json` for full rows. Confirm the fingerprint (site URL, plugin version/commit) matches expectations, and check `truncated` / redaction counts before drawing conclusions.

## Guardrails
- Redaction is best effort (sensitive columns even when aliased, keys inside serialized/JSON values, value columns of queries filtering on secret-looking option/meta names). Never `SELECT` secrets you do not need, and treat all results as sensitive.
- Never run ad hoc SQL through `docker exec`, `wp db query`, `mysql`, or dev phpMyAdmin; `sql-batch` is the one sanctioned path because it is consistent and read-only.
- Never write `UPDATE`/`DELETE`/`INSERT`/`DROP`/etc.; mutating statements are refused. If data must change, write a proper plugin fix or `AIPS_DB_Migrations` routine instead.
- Do not pass `--no-redact` or `--yes` on your own initiative, and never point the runner at a non-dev database from this machine.
- Keep unpacked results under `.artifacts/` (gitignored), never commit them, and redact further before quoting in issues or PRs.
- If a query triggers a false positive in the keyword filter, rewrite the query (e.g., avoid SQL-keyword column aliases) rather than attempting to bypass the filter.

## Useful Files
- `ai-post-scheduler/bin/sql-batch.php`
- `scripts/sql-batch.sh`
- `TESTING.md`
- `ai-post-scheduler/includes/class-aips-db-manager.php`
- `ai-post-scheduler/tests/Test_AIPS_Sql_Batch.php`

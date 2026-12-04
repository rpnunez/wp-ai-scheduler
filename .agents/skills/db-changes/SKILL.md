---
name: db-changes
description: Implement or review database schema updates, table definitions, indexes, version bumps, repositories, and upgrade migrations in wp-ai-scheduler via AIPS_DB_Manager and AIPS_DB_Migrations. Use whenever changing plugin tables, columns, indexes, or data migrations.
---

# DB Changes Skill

Use this skill when implementing or reviewing database schema, table, index, repository, or upgrade migration changes in `wp-ai-scheduler`. Read `AGENTS.md`, `TESTING.md`, and `docs/MIGRATIONS.md` before editing.

## Scope
- WordPress plugin database schema, `dbDelta` compatibility, and upgrade safety.
- Tables managed by `AIPS_DB_Manager`, migrations in `AIPS_DB_Migrations`, and persistence isolated in `AIPS_*_Repository` classes.

## Required Workflow
1. **Locate Schema & Migration Ownership**
   - Confirm table definitions live in `AIPS_DB_Manager::get_schema()` (`ai-post-scheduler/includes/class-aips-db-manager.php`).
   - Confirm versioned data/schema migration routines live in `AIPS_DB_Migrations::check_and_run()` (`ai-post-scheduler/includes/class-aips-db-migrations.php`).
2. **Design for Backward Compatibility & Idempotency**
   - Prefer additive schema changes that `dbDelta` can apply cleanly on both fresh installs and upgrades.
   - Never drop or rename columns/tables without an explicit idempotent migration and compatibility bridge; guard against missing legacy tables or re-runs.
3. **Implement Through `AIPS_DB_Manager`, `AIPS_DB_Migrations` & Version Bump**
   - Update `AIPS_DB_Manager::get_schema()` following strict `dbDelta` formatting rules (two spaces after `PRIMARY KEY`, explicit key names, matching types).
   - Bump both the `Version:` plugin header and `AIPS_VERSION` constant in `ai-post-scheduler/ai-post-scheduler.php` when schema or version-gated migrations change.
   - Add or extend idempotent upgrade logic in `AIPS_DB_Migrations` when existing rows/options/tables require transformation.
4. **Enforce Repository & Relational Invariants**
   - Create or update a dedicated `AIPS_*_Repository` class under `ai-post-scheduler/includes/` for all `$wpdb` SQL—never place SQL in controllers, services, or templates.
   - If the table stores child collections/repeaters, provide atomic group sync to purge removed records and ensure entity clone flows duplicate child mappings.
5. **Validation**
   - Run `php -l` on touched PHP files and `composer lint:repository-boundary` when appropriate.
   - Add/run targeted PHPUnit tests for schema installation, upgrade migrations, and repository methods via `make test-session ARGS="tests/Test_AIPS_DB_Schema.php tests/Test_AIPS_DB_Migrations.php ..."` per `TESTING.md`.

## Guardrails
- Target PHP 8.2+ and WordPress 5.8+.
- Follow plugin PHP style conventions (`if (!defined('ABSPATH')) { exit; }`, tabs, `array()`).
- Use `AIPS_DateTime` for timestamp columns and comparisons.

## Useful Files
- `ai-post-scheduler/ai-post-scheduler.php`
- `ai-post-scheduler/includes/class-aips-db-manager.php`
- `ai-post-scheduler/includes/class-aips-db-migrations.php`
- `docs/MIGRATIONS.md`
- `ai-post-scheduler/tests/Test_AIPS_DB_Schema.php`
- `ai-post-scheduler/tests/Test_AIPS_DB_Migrations.php`

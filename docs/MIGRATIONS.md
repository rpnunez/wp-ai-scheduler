# AI Post Scheduler - Database Schema Updates

## Template excerpt prompt (3.12.4)

`aips_templates` gains `excerpt_prompt` (`text NULL`). `dbDelta` adds it from `AIPS_DB_Manager::get_schema()`; `migrate_to_3_12_4()` adds it when that did not happen, and can run again. Existing templates keep NULL and use the standard excerpt. A failed ALTER restores the previous version gate and the next request retries. Test: `tests/Test_AIPS_DB_Migrations.php`.

## Wider `post_status`, two redundant indexes dropped (3.12.3)

`aips_history.post_status` becomes `(post_id, status, record_kind)`. `dbDelta` cannot change an existing index, so `migrate_performance_audit_indexes()` drops and re-adds it in the same `ALTER TABLE` as the other new indexes. `aips_history.campaign_id` and `aips_link_index.link_type` are dropped once `campaign_cover` and `link_summary`, which start with the same column, exist.

## Performance audit indexes and `has_context` (3.12.3)

For existing sites below 3.12.3, `migrate_performance_audit_indexes()` adds the new `aips_history` indexes in one `ALTER TABLE` before `dbDelta` runs. The `aips_migrate_history_has_context` cron event then adds the generated `aips_history.has_context` column and its index. The column is optional: queries use the longer expression until it exists. The gate is 3.12.3 because 3.12.1 and 3.12.3 are the migrations below, so sites already on those versions still run both steps.

## Job history link (3.12.2)

`migrate_to_3_12_2()` adds `aips_history.job_id` (`varchar(36) NULL`) with the `job_id` index, `aips_jobs.origin_json` (`text NULL`) and `aips_jobs.slice_until` (`bigint unsigned`, default 0: until when a running slice is considered alive). Each change is made only when `SHOW COLUMNS` / `SHOW INDEX` does not find it, so it can run again; a failed change restores the previous version gate and the next request retries. Existing rows keep NULL. The same columns are in `AIPS_DB_Manager::get_schema()`. Tests: `tests/Test_AIPS_DB_Migrations.php`, `tests/Test_AIPS_Job_History_Link.php`.

## Paused campaigns hold back their schedules (3.12.1)

There is no schema change. Pausing or archiving a campaign used to set `is_active = 0` on its schedules, and resuming set it back to 1 on all of them. Now `aips_campaigns.is_active` and `is_archived` hold the schedules back, and their own `is_active` is left alone.

`migrate_to_3_12_1()` sets `is_active = 1` on schedules with `status = 'active'` in paused and archived campaigns, so they run again when the campaign resumes. They do not run before that. Schedules the user had paused individually in those campaigns cannot be told apart, so the first resume turns them on, as it did before. Failed and completed schedules stay off. The step is guarded by the version gate, so it runs once.

For rollback, turn off the schedules of paused and archived campaigns before restoring the previous plugin: earlier versions ignore the campaign's state and would publish from them. Tests: `tests/Test_AIPS_Paused_Campaigns.php`.

## Subject and title resolution (3.12.0)

The existing schedule topic column stores the optional Subject. dbDelta adds subject_prompt and subject_policy to templates, schedule_subject_policy to schedules and aips_subject_runs for per-history snapshots and reservations. Blank policy fields inherit. Existing settings remain unchanged.

The upgrade replaces topic and title placeholders only in template and voice title instructions. Body references now receive the final headline automatically. Existing subject references use the built-in meaning. See the non-autoloaded aips_312_subject_migration option for affected IDs. Original title instructions are stored under aips_312_original_aips_templates_ID or aips_312_original_aips_voices_ID. For rollback, back up the database, stop generation, restore the previous plugin and restore each original only if the current prompt still matches its migrated version. Preserve later edits. Keep the added columns and snapshots until recovery is verified.

The first admin or WP-Cron request after an update can start the migration. A database advisory lock serializes concurrent upgrades. The installer preserves an existing database version until data migration succeeds. The upgrade checks the subject columns and the ordered subject_batch index, reads prompts in groups of 100, verifies each changed title prompt, and invalidates cached schedules as well as templates and voices. A failed check keeps the previous database version and displays an error on Templates. Resolve the logged database error and allow the upgrade to retry. A valid body placeholder needs no intervention.

For targeted recovery while this version is active, pause generation and back up the database. Call AIPS_Subject_Repository::restore_prompt('aips_templates', $id) or use 'aips_voices' for voice instructions. The method returns false if the backup is missing or the current text no longer exactly matches the migrated text. Restoring old title references can reintroduce a circular prompt. Correct those references before resuming generation on this version.

Unlinked reservations stop blocking generation after one hour. The daily WordPress wp_scheduled_delete hook removes up to 500 snapshots older than a day when neither the post nor the history row exists.

## Campaign container (3.11.0)

`migrate_to_3_11_0()` runs three idempotent steps and only acknowledges 3.11.0 when all of them succeed; a failed step restores the previous version gate so the next request retries.

1. `migrate_campaign_templates_pivot()` makes sure `aips_campaign_templates` exists (it calls `install_tables()` when it is missing), adds the strategy and default columns to `aips_campaigns` (`prompt_directives`, `default_article_structure_id`, `default_post_status`, `default_voice_id`, `default_author_id`, `default_categories`, `default_tags`), copies each `aips_templates.campaign_id` that points at an existing campaign into the pivot with `INSERT IGNORE`, checks that no such template was missed, and only then drops the `campaign_id` index and column from `aips_templates`. Templates that point at a campaign that no longer exists are not linked.
2. `migrate_campaign_silo_columns()` adds `silo_enabled`, `pillar_post_id`, `pillar_template_id` and `pillar_anchor_keywords` to `aips_campaigns`, with indexes on `silo_enabled` and `pillar_post_id`.
3. `migrate_schedule_campaign_cursor()` adds `aips_schedule.campaign_template_cursor` (`int unsigned NOT NULL DEFAULT 0`), the index of the campaign template a `campaign_rotate` schedule uses on its next run.

Every column is added only after `SHOW COLUMNS` reports it missing, so re-running the step is a no-op. The same columns are in `AIPS_DB_Manager::get_schema()`, so new installs get them from `dbDelta`. Tests: `tests/Test_AIPS_Campaigns_Migration.php`.

## Offer-level expiry (3.10.0)

`aips_affiliate_links` gains `expires_at` (`datetime NULL DEFAULT NULL`, stored in UTC), `fallback_offer_id` (`bigint(20) unsigned NULL DEFAULT NULL`), `expiry_swept_sig` (`varchar(32) NULL DEFAULT NULL`, set when the offer expiration job has handled every post of an expired offer) and the `expires_at` index. They are in `AIPS_DB_Manager::get_schema()`, so `install_tables()` (dbDelta) adds them on upgrade; `migrate_to_3_10_0()` then confirms each column and the index with `SHOW COLUMNS` / `SHOW INDEX`, adding any that are missing, deletes the `aips_offer_expiration_cursor` and `aips_offer_expiry_state` options left by earlier builds of this branch, and calls `AIPS_Cron_Manager::sync_recurring_schedules()` so existing installs get the hourly `aips_process_offer_expirations` event (in-place updates skip activation). A failed check restores the previous version gate so the next request retries. Existing offers keep NULL in both columns, so nothing expires because of the upgrade. Unlike most plugin time columns (BIGINT Unix timestamps), `expires_at` is a DATETIME by request; it is not listed in `get_datetime_column_map()`, so the Date/Time repair tool leaves it alone.

## Remove Telemetry and Cache Monitor tables (3.8.1)

`migrate_to_3_7_26()` drops `{prefix}aips_telemetry`, `{prefix}aips_cache_index`, and `{prefix}aips_cache_events` (`DROP TABLE IF EXISTS`). The upgrade gate is **3.8.1** so sites already stamped `3.8.0` on `main` still run the drop. Those tables are also gone from `AIPS_DB_Manager::get_schema()`, so new installs never create them and dbDelta does not recreate them on upgrade. The migration copies `aips_telemetry_prune_interval` to `aips_db_prune_interval` when the new option is unset, deletes the retired Telemetry / Cache Monitor options, and unschedules `aips_cache_monitor_maintenance`. Every step is idempotent.

## Author featured images and post content images (3.7.24)

`aips_authors` gains `image_prompt`, `featured_image_unsplash_keywords`, and `featured_image_media_ids` (all text, nullable). `aips_post_images` stores content-image configuration per template or author. `aips_post_images_generated` stores each generated image per post and history run. Featured-image settings stay on the template and author rows.

`migrate_to_3_7_24()` runs for any stored version below 3.7.24, including sites already stamped 3.7.22 or 3.7.23. It does not reuse `migrate_to_3_7_23()`, which remains the slug-column migration. Each author column is added only after `SHOW COLUMNS` reports it missing, and the post-image tables are confirmed with `SHOW TABLES` plus `SHOW COLUMNS` on the columns generation reads. A failed check restores the previous version gate so the next request retries. `dbDelta` also creates the tables and columns from `AIPS_DB_Manager::get_schema()` during the same upgrade. Fresh installs receive the schema from `dbDelta`; the ALTER is a no-op once the columns exist.

## Post slug settings (3.7.23)

`aips_templates` and `aips_authors` gain `generate_slug` (tinyint, default 0) and `slug_prompt` (text, nullable). The guarded `migrate_to_3_7_23()` ALTERs are idempotent and run for any stored version below 3.7.23, including sites already stamped 3.7.22. 3.7.20 stays the `history_type_ts` index migration and is not reused for these columns. A failed ALTER restores the previous version gate so the next request retries. `dbDelta` also adds the columns from `AIPS_DB_Manager::get_schema()` during the same upgrade.

## Sources reliability (3.7.19)

The Sources table adds nullable `last_fetch_attempt_at`, `last_fetch_status`, and `last_fetch_error`. Legacy attempt state remains unknown until the next fetch; `last_fetched_at` continues to mean last successful fetch. `next_fetch_at` becomes nullable so disabling automatic fetching can clear it under strict MySQL. The guarded migration preserves existing due timestamps and can run repeatedly. It verifies the structural changes before acknowledging version 3.7.19 and restores the previous version gate on failure so the next request retries. Atomic group replacement requires a transactional source-group table, normally InnoDB; verify the storage engine on legacy installations.

Snapshot deduplication now hashes the current URL plus normalized text, allowing identical text fetched from a changed URL to retain separate provenance. Lookups also recognize legacy text-only hashes by exact URL/text match, leaving historical fetch timestamps intact. The existing `(source_id, content_hash)` uniqueness constraint remains; no extra selection index is added without a measured EXPLAIN benefit. Validate the anti-join winner query and bounded maintenance DELETE on the target MySQL/MariaDB instance before enabling retention.

## How Database Schema Updates Work

The AI Post Scheduler uses WordPress's built-in `dbDelta()` function to manage database schema updates. This is the standard WordPress approach for database migrations.

### Key Points

- **Single Source of Truth**: All database schema is defined in `AIPS_DB_Manager::get_schema()`
- **Automatic Updates**: When the plugin is updated, `dbDelta()` automatically:
  - Creates missing tables
  - Adds missing columns
  - Updates column types where needed
- **Idempotent**: Safe to run multiple times - won't duplicate or break existing data
- **Version Tracking**: Plugin tracks DB version in `aips_db_version` option

## Version-Specific Data Migrations

### 3.7.18 - Author topic auto-approval consolidation

Runs after `install_tables()` adds `aips_authors.topic_auto_approval_min_relevance`:

- Copies `topic_auto_approval_min_score` into `topic_auto_approval_min_relevance` for authors in `similarity`/`embeddings` mode.
- Switches authors with mode `manual`, empty or NULL (the old column default) to `inherit`; explicit `score`, `all` and `similarity` modes are unchanged.
- Renames the stored global fallback `reject` to `rejected`.
- Deletes the retired option family (`aips_author_topic_auto_approval_enabled`, `aips_author_topic_approval_mode`, `aips_author_topic_min_relevance`, `aips_author_topic_max_duplicate`, `aips_author_topic_fallback_action`).

## How Updates Are Applied

### On Plugin Activation or Update

1. Plugin detects version change by comparing `aips_db_version` with `AIPS_VERSION`
2. If update needed, calls `AIPS_Upgrades::check_and_run()`
3. This calls `AIPS_DB_Manager::install_tables()` which:
   - Runs `dbDelta()` with current schema definition
   - Seeds default data (prompt sections and article structures)
4. Updates `aips_db_version` to current plugin version

### For Developers

If you need to modify the database schema:

1. **Update the schema** in `AIPS_DB_Manager::get_schema()`
2. **Increment the plugin version** in `ai-post-scheduler.php`
3. **Test the upgrade** by:
   - Installing the old version
   - Upgrading to your new version
   - Verifying tables/columns are updated correctly

### Example: Adding a New Column

```php
// In AIPS_DB_Manager::get_schema()
$sql[] = "CREATE TABLE $table_name (
    id bigint(20) NOT NULL AUTO_INCREMENT,
    existing_column varchar(255),
    new_column text DEFAULT NULL,  // Add your new column here
    PRIMARY KEY  (id)
) $charset_collate;";
```

When users upgrade, `dbDelta()` will automatically add the `new_column` to existing tables.

## System Status Page

The System Status page (`Settings > System Status`) shows database health:
- All tables exist
- All expected columns are present
- Uses `AIPS_DB_Manager` as source of truth for expected schema

## Database Tables

Current tables managed by the plugin:
- `aips_history` - Generation history
- `aips_templates` - Post templates
- `aips_schedule` - Scheduling configuration
- `aips_voices` - Writing voices/styles
- `aips_article_structures` - Article structure definitions
- `aips_prompt_sections` - Reusable prompt sections
- `aips_trending_topics` - Trending topic research

## Troubleshooting

### Tables or Columns Missing

Go to Settings > System Status and click "Repair Database" to re-run schema creation.

### Fresh Installation

To completely reinstall the database:
1. Go to Settings > System Status
2. Click "Reinstall Database" (backs up data by default)
3. Or use "Wipe Data" to remove all plugin data

## Notes

- ✅ **No data loss** - `dbDelta()` only adds/modifies, never removes
- ✅ **Safe to re-run** - Schema creation is idempotent
- ✅ **WordPress standard** - Uses native WordPress database functions
- ✅ **Default data** - Automatically seeds prompt sections and article structures

# AI Agent Reference

Detailed context for AI agents working on AI Post Scheduler. [AGENTS.md](../AGENTS.md) is the canonical high-level instruction file; this document holds longer inventories that should not be duplicated there or in tool-specific instruction files.

## Runtime boot shape

`AI_Post_Scheduler::init()` boots only the request context needed:

- `boot_common()`: text domain, DI bindings, and `aips_source_group` taxonomy.
- `boot_cron()`: lazy WP-Cron closures for schedulers, batch processors, embeddings, sources, notifications, reconciler, and cleanup.
- `boot_ajax()`: resolves `AIPS_Ajax_Registry` and instantiates one mapped controller; legacy lazy hooks may remain for unmapped plugin actions.
- `boot_admin()`: admin menu, assets, settings, onboarding, admin bar, notifications, reconciler, history, and internal links.
- `boot_frontend()`: admin bar only for users with `manage_options`.

## Key subsystems

- Scheduling: `AIPS_Unified_Schedule_Service`, `AIPS_Scheduler`, `AIPS_Author_Topics_Scheduler`, `AIPS_Author_Post_Generator`.
- Batch/bulk jobs: `AIPS_Batch_Queue_Service`, `AIPS_Bulk_Batch_Processor`, `AIPS_Bulk_Batch_Job_Store`, `AIPS_Bulk_Generator_Service`, and `includes/job/`.
- Resilience: `AIPS_Resilience_Service::retry_with_backoff()`.
- Cache: `AIPS_Cache`, `AIPS_Cache_Factory`, `AIPS_Cache_Invalidation_Bus`, repository cache traits/config.
- Partial generation recovery: `AIPS_Partial_Generation_Notifications`, `AIPS_Partial_Generation_State_Reconciler`, `AIPS_Component_Regeneration_Service`, `AIPS_Session_To_JSON`. Posts with incomplete generation are tracked via two post meta keys: `aips_post_generation_incomplete` (string `'true'`/`'false'`) and `aips_post_generation_component_statuses` (JSON object mapping component names to boolean completion status). `AIPS_History_Repository::get_partial_generations()` queries these to surface the list in the Generated Posts UI.
- Sources: `AIPS_Sources_*` classes and the `aips_source_group` taxonomy.
- Embeddings & Semantic Intelligence: `AIPS_Embeddings_Repository` (`wp_aips_embeddings`), `AIPS_Relationships_Repository` (`wp_aips_relationships`), `AIPS_Embeddings_Service`, `AIPS_Content_Indexer_Service`, `AIPS_Related_Posts_Service`, `AIPS_Deduplication_Service`, `AIPS_Related_Posts_Frontend`.
- Content Indexer: `AIPS_Content_Indexer_Controller` (`aips-content-indexer`), interactive semantic graph visualizer, continuous sync on publish, and cannibalization audit.
- Generated post feedback: `AIPS_Post_Feedback_Repository`, policy resolver, retrieval service, and bounded prompt context. Global enablement is a core kill switch; effective precedence is Template > Author > global, with nullable/partial overrides inheriting. Reactions are append-only events (`liked`, `disliked`, `cleared`) with optional categorized reasons, sanitized comments, content hash, origin IDs, and timestamps. Do not copy a reaction during regeneration; new output is unrated and links to `_aips_predecessor_post_id`.
- Internal links: `AIPS_Internal_Links_Controller`, services/repository, and the `aips_index_posts_batch` cron.
- Notifications: registry, senders, templates, event handler, plus `AIPS_Notifications_Repository`.
- Campaigns, post slices, AI assistance, operations insights, taxonomy, onboarding, and diagnostics each have dedicated controllers, repositories, and services.

## Admin/UI reference

- Admin menu registration lives in `AIPS_Admin_Menu::add_menu_pages()`.
- Settings are split across `AIPS_Settings`, `AIPS_Settings_UI`, and `AIPS_Settings_Ajax`.
- Dashboard is rendered by `AIPS_Dashboard_Controller`.
- System status uses `AIPS_System_Status_Controller`, `AIPS_System_Diagnostics_Service`, and providers in `includes/diagnostics/`.
- Hidden pages include `aips-author-topics`, `aips-campaign-wizard`, and `aips-campaign-detail`.

## Data and schema

- Schema changes go through `AIPS_DB_Manager::get_schema()` and `AIPS_DB_Manager::install_tables()` using `dbDelta`.
- `AIPS_DB_Migrations::check_and_run()` is the migration entry point; `class-aips-upgrades.php` is a compatibility alias.
- There is no standalone migrations directory.
- Plugin tables include history/logs, templates, schedules, voices, structures, prompt sections, trending topics, authors/topics/logs/topic feedback, generated post feedback (`aips_post_feedback`), campaigns, post slices, notifications, sources/data/groups, taxonomy, embeddings, internal links, cache, telemetry, AI assistance, and bulk batch jobs.
- `AIPS_DB_Manager::get_full_table_names()` is the central lifecycle catalog used by JSON/MySQL export and import, backup/restore, repair, reinstall, wipe, and drop operations. Keep `aips_post_feedback` in that catalog. Post deletion or trashing must not mutate its audit events; cleanup is explicit and repository-owned.

## Generated post feedback safety and lifecycle

- The feature is opt-in on fresh installs and upgrades. With the master switch off, Author and Template settings are ineffective and generation performs no feedback query, embedding, or prompt mutation.
- Allowed reason categories are tone/style, originality, relevance, accuracy, structure, depth, engagement, SEO, policy/safety, and other. Free text is untrusted input: retain it for the administrative audit trail but never place it in generation prompts.
- Retrieval is semantic and weighted by reaction, reason, similarity, recency, scope, and content integrity. It converts selected events into fixed taxonomy-derived guidance under a strict budget; rated-version snapshot embeddings are queued with bounded retries and failures are non-fatal.
- JSON and MySQL portability include the complete feedback audit table. Reinstall with backup preserves it; reinstall/wipe without preservation removes it. Ordinary post publish, edit, trash, or delete operations retain audit rows.
- Full regeneration generates while predecessor feedback is still available, records `_aips_predecessor_post_id` on the replacement, includes `predecessor_post_id` in history context, and never clones feedback state.

## Cron hooks

Recurring hooks:

- `aips_generate_scheduled_posts`
- `aips_generate_author_topics`
- `aips_generate_author_posts`
- `aips_scheduled_research`
- `aips_notification_rollups`
- `aips_cleanup_export_files`
- `aips_fetch_sources`
- `aips_cleanup_bulk_batch_jobs`
- `aips_database_prune_cleanup`
- `aips_process_offer_expirations` (hourly; deal-post and offer-level expiration, see `AIPS_Deal_Expiration_Service`)

Single-event hooks:

- `aips_process_schedule_batch`
- `aips_process_author_topics_slice`
- `aips_retry_failed_author_slices_topics`
- `aips_process_author_post_slice`
- `aips_retry_failed_author_slices_posts`
- `aips_process_bulk_batch`
- `aips_process_author_embeddings`
- `aips_index_posts_batch`

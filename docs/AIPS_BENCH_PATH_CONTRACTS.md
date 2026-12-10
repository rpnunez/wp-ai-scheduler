# AIPS Bench production-path contracts

This inventory is the Phase 0 boundary for replacing callback-only workload adapters with real production entrypoints. It is intentionally descriptive; the current Bench adapters do not invoke these paths yet.

## Template schedules

- Dispatch: `AIPS_Scheduler::process()` in `includes/class-aips-scheduler.php`.
- Due discovery and batching: `AIPS_Schedule_Generation_Service::process_due_schedules()` in `includes/class-aips-schedule-generation-service.php`.
- Generation: schedule callbacks flow through the existing batch/job services into the template generation context and `AIPS_Post_Manager`.
- Current Bench status: live-tested through web-cron and real persisted posts; this is the implemented path.

## Author topics and author posts

- Topic scheduling hook: `AIPS_Author_Topics_Scheduler::SLICE_HOOK` (`aips_process_author_topics_slice`) in `includes/class-aips-author-topics-scheduler.php`.
- Topic entrypoint: `AIPS_Author_Topics_Scheduler::generate_now($author_id, $advance_schedule, $apply_auto_approval)`.
- Post scheduling hook: `AIPS_Author_Post_Generator::SLICE_HOOK` (`aips_process_author_post_slice`) in `includes/class-aips-author-post-generator.php`.
- Post entrypoint: `AIPS_Author_Post_Generator::generate_now($topic_id, $creation_method, $trigger_context)`.
- AJAX callers: `AIPS_Authors_Controller` and `AIPS_Author_Topics_Controller` delegate to those services; Bench must call the service/scheduler boundary rather than an AJAX controller.
- Required ownership fields: author ID, topic ID, creation method, trigger context, slice claim/progress, generated post ID and history correlation.
- Current Bench status: contract-only adapter; live path wiring and reconciliation remain outstanding.

## Bulk generation

- User entrypoint: `AIPS_Planner::ajax_bulk_generate_now()` in `includes/class-aips-planner.php`, registered as `aips_bulk_generate_now`.
- Service boundary: `AIPS_Bulk_Generator_Service` in `includes/class-aips-bulk-generator-service.php`.
- Author-topic delegation: the bulk service can delegate selected author-topic work to `AIPS_Author_Post_Generator::generate_now()`.
- Trigger metadata: `AIPS_Generation_Trigger` recognizes `bulk_generate`, `bulk_generate_now`, `bulk_generation` and `bulk_regenerate`.
- Required ownership fields: bulk operation ID/request identity, selected source IDs, per-item claim/progress, generated post ID, history record and retry state.
- Current Bench status: contract-only adapter; direct production service invocation, overlap behavior and bulk accounting remain outstanding.

## Next implementation boundary

The next path adapter should seed real author/topic or bulk entities through their repositories, dispatch the service/slice entrypoint, advance the configured backend, and reconcile persisted posts/history against per-item identities. It must preserve the existing provider/runtime seams and use the same ownership ledger and cleanup verifier as template schedules.

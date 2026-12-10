# AIPS Bench integration contracts

Phase 0 investigation, 2026-12-08, base `dc5a67c8d`.

## Execution paths

- Template: `AIPS_Scheduler::process()` -> `AIPS_Schedule_Generation_Service::process_due_schedules()` -> due claims/deferred schedule callbacks -> synchronous generation or `AIPS_Batch_Queue_Service` -> persistent job/slice handler -> `AIPS_Template_Context` -> generator strategy -> AI service/provider -> `AIPS_Post_Manager`.
- Author: recurring `aips_generate_author_posts` -> `AIPS_Author_Post_Generator::process()` -> `generate_posts_for_author()` -> `generate_post_from_topic()` -> topic context and the shared generator. Topics are prepared through the author-topics path; do not simulate author generation by changing a template label.
- Bulk: `AIPS_Bulk_Generator_Service::run()` -> inline callback for small work or registered strategy/persistent job for large work -> per-item generator. An unregistered async strategy is not a valid bulk test.
- `AIPS_Job_Manager::handle_tick()` atomically claims via the job repository before invoking handlers. Recovery/duplicate tests need separate database connections or processes.
- Large schedule batches still use direct `aips_process_schedule_batch` single events through `AIPS_Job_Scheduler`/dispatcher, alongside persistent job-manager rows for staggered schedules. CI must drain both queues through real callbacks. The first boundary tests caught the runner's omission of this legacy event path; no production scheduler defect was inferred.
- Configured cron backend is selected through `AIPS_Cron_Backend_Resolver`; record WP-Cron versus Action Scheduler, not just the trigger URL.

## Scheduling constraints

- Due discovery defaults: fetch 25 schedules, stagger 30 seconds. Ten due schedules can therefore be spread over more than two minutes before any generation cost. A 120-second lateness target may fail because of this real policy; Bench must show it.
- The recurring `aips_generate_scheduled_posts` hook is declared hourly. A one-minute cron request cadence does not imply one-minute due discovery. Report native discovery timing, and distinguish any explicit benchmark kick/cadence experiment.
- Large-batch threshold is 5 posts; default spread is 600 seconds and maximum slices is 10. Test below/at/above threshold and preserve actual settings during capacity runs.
- Schedule repository creates actual `template_id`, `frequency`, `next_run`, active status and topic. Template quantity determines generated quantity.
- Generation kill switches, daily quotas, breaker deferral and batch cursor persistence remain active.

## Provider and observation seams

- `AIPS_AI_Service` accepts an injected provider, but independently booted cron requests resolve from the fixed provider factory. Add an opt-in factory override before any provider instance is returned.
- `AIPS_AI_Request_Options_Builder` uses `request_type` for budgeting but currently omits it from provider parameters. Forward this canonical operation metadata for typed fixtures; providers can ignore it. Do not classify requests by searching prompt wording.
- Resilience uses direct `time()` and `sleep()` calls. Add an optional clock/sleeper while preserving old constructor arguments and real defaults.
- Generation emits started (context ID/topic), before-post-create (creation data), completed (post/template/history/context) and incomplete (post/statuses/context/history) events. Creation data and trigger context must carry stable Bench ownership before persistence, not only in a completion callback.
- Post manager writes `_aips_schedule_id` and `_aips_schedule_slot`; lookup by slot exists. This is evidence for reconciliation, not a proof of atomic exactly-once persistence. Crash-after-save tests must check actual behavior.

## Fixture and cleanup contracts

- Templates/schedules use existing repository create/delete methods. History repository has explicit-ID and post-ID deletion methods.
- No fixture metadata column exists on templates/schedules: journal intent before creation with an exact namespaced deterministic name and reconcile repository results against that intent. Do not delete arbitrary prefix matches.
- CI event boundaries must clear request-local caches to model independent cron requests; otherwise a batch callback can observe a pre-dispatch schedule snapshot. This is a harness modeling constraint until live evidence establishes any separate production cache defect.
- A non-autoloaded option lease is sufficient; no plugin schema migration is required. Atomic creation/release belong in a Bench repository boundary.
- Cleanup must inspect exact owned cron arguments and job IDs; shared recurring hooks and unrelated entities are never globally cleared.

## Environment and overlap

- Current worktree was detached at fetched main; implementation branch is `codex/aips-bench`.
- Related open PRs: #2072 settings/limits, #2473 history/diagnostics, #1877 abilities and interactive stress cases. Avoid their refactors; keep default behavior unchanged.
- Docker daemon available. Tests use unique Compose project `aips-bench-278c` and separate ports/containers. Live Bench targets XAMPP as designed; CI continues using `make test-session`.
- Existing `bin/benchmark.php` measures bootstrap/query/memory behavior and remains separate.

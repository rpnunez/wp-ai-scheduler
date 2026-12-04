---
name: batch-job-changes
description: Implement or modify bulk batch jobs, WP-Cron slice handlers, and managed background processes in wp-ai-scheduler using AIPS_Bulk_Batch_Processor, AIPS_Bulk_Batch_Job_Store, AIPS_Batch_Queue_Service, and AIPS_Managed_Background_Process. Use whenever adding or changing background tasks, batch queues, or cron processing flows.
---

# Batch Job & Background Processing Skill

Use this skill when adding or modifying bulk batch jobs, WP-Cron slice handlers, or managed background processes in `wp-ai-scheduler`. Read `AGENTS.md`, `TESTING.md`, and `docs/AI_AGENT_REFERENCE.md` before editing.

## Scope
- Bulk generation item strategies registered with `AIPS_Bulk_Batch_Processor`, persisted in `AIPS_Bulk_Batch_Job_Store`, and sliced via `AIPS_Batch_Queue_Service` (`aips_process_bulk_batch`).
- Long-running managed background processes extending `AIPS_Managed_Background_Process` or `AIPS_Embeddings_Background_Process` and registered in `AIPS_Background_Process_Manager` (`aips_bg_process_tick`).
- Self-scheduling pipeline adapters implementing `AIPS_Background_Process_Interface` (such as `AIPS_Bulk_Generation_Process`).

## Choose the Right Execution Model

1. **Managed Background Process (Preferred for new heavy/long-running jobs)**
   - Use for indexing, scans, recomputes, backfills, or multi-slice background runs needing pause/resume/cancel, progress snapshots, locks, or AI quota/cooldown awareness.
   - Extend `AIPS_Managed_Background_Process` (CPU/DB-bound) or `AIPS_Embeddings_Background_Process` (AI/embeddings-bound) rather than scheduling a custom cron chain.
   - Register the process key and class in `AIPS_Background_Process_Manager` (or via the `aips_background_processes` filter).
2. **Bulk Generation Strategy (`AIPS_Bulk_Batch_Processor`)**
   - Use when adding a bulk post-generation job type (alongside `author_topic_post`, `planner_post`, `trending_topic_post`) where items are queued upfront in `AIPS_Bulk_Batch_Job_Store` and processed item-by-item across `aips_process_bulk_batch` slices.

## Required Workflow

### Path A — Bulk Generation Strategy (`AIPS_Bulk_Batch_Processor`)
1. **Register Strategy in Cron Boot**
   - Register the `snake_case` job type in `AI_Post_Scheduler::boot_cron()` (`ai-post-scheduler/ai-post-scheduler.php`) via `$processor->register('strategy_name', $callable)`.
   - Remember that `$callable` is invoked **per item** as `callable($item, string $job_id, array $job)`, while `AIPS_Bulk_Batch_Processor` handles slice extraction and progress accounting.
2. **Ensure Per-Item Idempotency & Context Usage**
   - Make each item callback safe to retry without creating duplicate posts or corrupting state.
   - Build generation inputs through `AIPS_Generation_Context_Factory` (`AIPS_Generation_Context`), never ad hoc prompt assembly.
3. **Queue & Slice Dispatch**
   - Persist job descriptors and item arrays via `AIPS_Bulk_Batch_Job_Store`.
   - Use `AIPS_Batch_Queue_Service` to split large batches across `aips_process_bulk_batch` single-event cron ticks (`AIPS_Bulk_Generation_Process` exposes pause/resume/cancel over active bulk jobs).
   - Log per-item errors with `AIPS_Logger` / `AIPS_History_Service` and `AIPS_Correlation_Id` without aborting healthy items in the batch.

### Path B — Managed Background Process (`AIPS_Managed_Background_Process`)
1. **Implement Slice & Remaining Counters**
   - Implement `count_remaining(): int` and `process_slice(int $cursor, int $limit, array $options): array` returning `array('processed' => ..., 'failed' => ..., 'cursor' => ..., 'done' => ...)`.
   - Keep each slice bounded (`get_batch_size()`, `get_delay()`) and idempotent across cursor boundaries; never run unbounded loops in a single request.
2. **Respect Locks, Quotas & Lifecycle Transitions**
   - Rely on `AIPS_Managed_Background_Process` (`aips_bg_process_tick`, `LOCK_TTL`, `WATCHDOG_DELAY`, `AIPS_Background_Process_Repository`) for single-flight locking, crash recovery, and pause/resume/cancel between slices.
   - Override `can_run()`, `check_limits()`, `get_allowance()`, and `count_ai_calls()` when external dependencies (e.g., Meow Apps AI Engine) or rate limits apply.
3. **Register & Surface Status via Heartbeat**
   - Register the process in `AIPS_Background_Process_Manager` so Diagnostics, the admin bar pulse, and `assets/js/background-processes.js` (WordPress Heartbeat API) reflect persisted run state automatically—never add separate JS polling loops.

### Validation
- Run `php -l` on all touched PHP files.
- Add or extend PHPUnit tests covering enqueue/start, slice progression, duplicate/lock safety, per-item failure resilience, pause/resume/cancel, and terminal state cleanup.
- Execute targeted tests via `make test-session ARGS="..."` per `TESTING.md`.

## Guardrails
- Never execute raw `$wpdb` SQL inside batch strategies, background processes, or schedulers; route all persistence through repository classes (`AIPS_Background_Process_Repository`, `AIPS_Bulk_Batch_Job_Store`, etc.).
- Use `AIPS_DateTime` for timestamp and timezone handling.
- Check global generation kill-switches and handle missing Meow Apps AI Engine gracefully.

## Useful Files
- `ai-post-scheduler/includes/class-aips-bulk-batch-processor.php`
- `ai-post-scheduler/includes/class-aips-bulk-batch-job-store.php`
- `ai-post-scheduler/includes/class-aips-batch-queue-service.php`
- `ai-post-scheduler/includes/class-aips-bulk-generator-service.php`
- `ai-post-scheduler/includes/class-aips-bulk-generation-process.php`
- `ai-post-scheduler/includes/class-aips-managed-background-process.php`
- `ai-post-scheduler/includes/class-aips-embeddings-background-process.php`
- `ai-post-scheduler/includes/class-aips-background-process-manager.php`
- `ai-post-scheduler/includes/class-aips-background-process-repository.php`
- `ai-post-scheduler/tests/Test_AIPS_Batch_Queue_Service.php`
- `ai-post-scheduler/tests/Test_AIPS_Bulk_Generator_Service.php`
- `ai-post-scheduler/tests/Test_AIPS_Background_Process_Manager.php`
- `ai-post-scheduler/tests/Test_AIPS_Background_Process_Adapters.php`

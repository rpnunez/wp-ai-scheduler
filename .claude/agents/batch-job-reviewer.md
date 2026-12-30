---
name: batch-job-reviewer
description: Reviews bulk batch processor logic, WP-Cron schedules, and managed background processes in wp-ai-scheduler against AIPS_Bulk_Batch_Processor, AIPS_Bulk_Batch_Job_Store, and AIPS_Managed_Background_Process patterns. Use whenever background jobs, batch strategy handlers, or cron schedules are created or modified.
tools: [read]
---

> **Canonical reference:** Read [`AGENTS.md`](../../AGENTS.md) and [`.agents/skills/batch-job-changes/SKILL.md`](../../.agents/skills/batch-job-changes/SKILL.md) first. This file mirrors `.codex/agents/batch-job-reviewer.toml`.

## Review Checklist

For every batch job, managed background process, or cron processing change, verify the following before approving.

### 1. Execution model and registration
- New long-running indexing/scan/recompute jobs extend `AIPS_Managed_Background_Process` or `AIPS_Embeddings_Background_Process` and register in `AIPS_Background_Process_Manager` (`aips_background_processes` filter) rather than rolling custom cron chains.
- Bulk generation strategies register with `$processor->register(type, callable)` during `boot_cron()` in `ai-post-scheduler/ai-post-scheduler.php` using `snake_case` strategy names (`author_topic_post`, `planner_post`, `trending_topic_post`) and per-item callbacks `callable($item, $job_id, $job)`.

### 2. Slicing, locking, and single-event dispatching
- Processing is divided into bounded slices (`aips_bg_process_tick` or `aips_process_bulk_batch` single-event cron ticks) with single-flight locking (`LOCK_TTL`, `WATCHDOG_DELAY`) where applicable.
- No long-running unbounded loops that risk memory exhaustion or PHP timeouts.

### 3. Queue state, lifecycle, and Heartbeat status
- Job status, cursors, slice counters, and payload metadata are maintained through `AIPS_Background_Process_Repository` or `AIPS_Bulk_Batch_Job_Store`.
- Pause, resume, cancel, quota/cooldown waits, completed, and failed transitions update persisted state cleanly and surface via Heartbeat (`assets/js/background-processes.js`) without separate JS polling.

### 4. Idempotency and error recovery
- Slices and item handlers are idempotent and safe to retry after interruption.
- Per-item failures log structured context via `AIPS_Logger` / `AIPS_History_Service` and `AIPS_Correlation_Id` without corrupting remaining work.

### 5. Repository boundary and context setup
- All SQL persistence routes through dedicated repository classes (never raw `$wpdb` in strategies or processes).
- Generation inside batch jobs uses `AIPS_Generation_Context_Factory` (`AIPS_Generation_Context`).

### 6. Tests
- PHPUnit tests verify enqueue/start, slice progression, locks/duplicate prevention, pause/resume/cancel, failure resilience, and terminal state transitions.

## Key files to read
- `ai-post-scheduler/includes/class-aips-bulk-batch-processor.php`
- `ai-post-scheduler/includes/class-aips-bulk-batch-job-store.php`
- `ai-post-scheduler/includes/class-aips-batch-queue-service.php`
- `ai-post-scheduler/includes/class-aips-managed-background-process.php`
- `ai-post-scheduler/includes/class-aips-background-process-manager.php`
- `ai-post-scheduler/tests/Test_AIPS_Batch_Queue_Service.php`
- `ai-post-scheduler/tests/Test_AIPS_Background_Process_Manager.php`
- `ai-post-scheduler/tests/Test_AIPS_Background_Process_Adapters.php`

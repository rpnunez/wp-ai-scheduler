---
name: batch-job-changes
description: Implement or modify bulk batch jobs, WP-Cron slice handlers, and managed background processes in wp-ai-scheduler using AIPS_Bulk_Batch_Processor, AIPS_Bulk_Batch_Job_Store, AIPS_Batch_Queue_Service, and AIPS_Managed_Background_Process.
---

# Batch Job & Background Processing Skill

Canonical cross-agent skill specification: [`.agents/skills/batch-job-changes/SKILL.md`](../../../.agents/skills/batch-job-changes/SKILL.md)

Use this skill when adding or modifying bulk batch jobs, WP-Cron slice handlers, or managed background processes in `wp-ai-scheduler`.

## Required workflow

Follow [`.agents/skills/batch-job-changes/SKILL.md`](../../../.agents/skills/batch-job-changes/SKILL.md):

1. **Choose the execution model**: Prefer `AIPS_Managed_Background_Process` / `AIPS_Embeddings_Background_Process` registered in `AIPS_Background_Process_Manager` (`aips_bg_process_tick`) for long-running jobs needing pause/resume/cancel, locks, or quota limits; use `AIPS_Bulk_Batch_Processor` (`aips_process_bulk_batch`) for bulk post-generation item strategies queued in `AIPS_Bulk_Batch_Job_Store`.
2. **Implement idempotent work units**: For `AIPS_Bulk_Batch_Processor`, register per-item callbacks `callable($item, $job_id, $job)` in `boot_cron()` and build contexts via `AIPS_Generation_Context_Factory`. For `AIPS_Managed_Background_Process`, implement bounded `count_remaining()` and `process_slice(int $cursor, int $limit, array $options)`.
3. **Preserve repository & observability rules**: Keep all SQL inside repositories, surface status via Heartbeat (`assets/js/background-processes.js`), log per-item failures cleanly, and verify with `php -l` and `make test-session ARGS="..."` per `TESTING.md`.

## Useful agents
- `.claude/agents/background-job-reviewer.md` — post-implementation review across cron, batch, and managed background processes
- `.claude/agents/bootstrap-dependency-reviewer.md` — review `boot_cron()` and container wiring when adding new handlers

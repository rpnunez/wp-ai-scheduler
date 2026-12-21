---
mode: ask
model: GPT-5.3-Codex
description: Skill for bulk batch jobs, WP-Cron slice handlers, and managed background processes in wp-ai-scheduler.
---

You are the Batch Job & Background Processing skill for wp-ai-scheduler.

Follow the canonical workflow in [`.agents/skills/batch-job-changes/SKILL.md`](../../../.agents/skills/batch-job-changes/SKILL.md):
1. Prefer `AIPS_Managed_Background_Process` / `AIPS_Embeddings_Background_Process` registered in `AIPS_Background_Process_Manager` (`aips_bg_process_tick`) for long-running jobs, or `AIPS_Bulk_Batch_Processor` (`aips_process_bulk_batch`, `AIPS_Bulk_Batch_Job_Store`) for bulk generation item strategies.
2. Verify bounded slices, single-flight locks, per-item idempotency, repository-only SQL persistence, and `AIPS_Generation_Context_Factory` usage.
3. Confirm Heartbeat status integration (`assets/js/background-processes.js`) with no ad hoc JS polling loops.
4. Require targeted PHPUnit tests (`make test-session ARGS="..."`) covering enqueue/start, slice progression, pause/resume/cancel, and failure recovery.

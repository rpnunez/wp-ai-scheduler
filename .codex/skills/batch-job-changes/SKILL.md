---
name: batch-job-changes
description: Implement or modify bulk batch jobs, WP-Cron slice handlers, and managed background processes in wp-ai-scheduler using AIPS_Bulk_Batch_Processor, AIPS_Bulk_Batch_Job_Store, AIPS_Batch_Queue_Service, and AIPS_Managed_Background_Process.
---

# Batch Job & Background Processing Skill

Canonical skill definition: [`.agents/skills/batch-job-changes/SKILL.md`](../../../.agents/skills/batch-job-changes/SKILL.md)

Read and follow [`.agents/skills/batch-job-changes/SKILL.md`](../../../.agents/skills/batch-job-changes/SKILL.md) without duplicating or diverging from its workflow:
1. Choose `AIPS_Managed_Background_Process` / `AIPS_Embeddings_Background_Process` (`AIPS_Background_Process_Manager`, `aips_bg_process_tick`) for long-running background runs, or `AIPS_Bulk_Batch_Processor` (`aips_process_bulk_batch`, `AIPS_Bulk_Batch_Job_Store`) for bulk post-generation item strategies.
2. Keep slices/item callbacks bounded and idempotent, isolate all SQL in repositories, use `AIPS_Generation_Context_Factory` for generation work, and verify with `php -l` and `make test-session ARGS="..."` per `TESTING.md`.

## Useful agents
- `.codex/agents/batch-job-reviewer.toml` — post-implementation review across bulk batch jobs, WP-Cron slices, and managed background processes

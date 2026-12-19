---
name: generation-changes
description: Implement or modify AI post generation, component regeneration, prompt builders, generation contexts, retry resilience, and partial-generation recovery flows in wp-ai-scheduler.
---

# Generation Changes Skill

Canonical skill definition: [`.agents/skills/generation-changes/SKILL.md`](../../../.agents/skills/generation-changes/SKILL.md)

Read and follow [`.agents/skills/generation-changes/SKILL.md`](../../../.agents/skills/generation-changes/SKILL.md) without duplicating or diverging from its workflow:
1. Route generation inputs through `AIPS_Generation_Context_Factory` (`AIPS_Generation_Context`, `AIPS_Template_Context`, `AIPS_Topic_Context`) and assemble prompts exclusively via `AIPS_Prompt_Builder*` classes.
2. Preserve `AIPS_History_Service` / `AIPS_Generation_Logger` / `AIPS_Correlation_Id` tracing, `AIPS_Resilience_Service::retry_with_backoff()`, missing AI Engine safety, and partial-generation recovery, and verify via `make test-session ARGS="..."` per `TESTING.md`.

## Useful agents
- `.codex/agents/generation-pipeline-reviewer.toml` — post-implementation generation pipeline review

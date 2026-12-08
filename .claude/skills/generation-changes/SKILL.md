---
name: generation-changes
description: Implement or modify AI post generation, component regeneration, prompt builders, generation contexts, retry resilience, and partial-generation recovery flows in wp-ai-scheduler.
---

# Generation Changes Skill

Canonical cross-agent skill specification: [`.agents/skills/generation-changes/SKILL.md`](../../../.agents/skills/generation-changes/SKILL.md)

Use this skill for post generation, component regeneration, prompt builders, generation contexts, and scheduled generation execution logic in `wp-ai-scheduler`.

## Required workflow

Follow [`.agents/skills/generation-changes/SKILL.md`](../../../.agents/skills/generation-changes/SKILL.md):

1. **Use contexts & prompt builders**: Route inputs through `AIPS_Generation_Context_Factory` (`AIPS_Generation_Context`, `AIPS_Template_Context`, `AIPS_Topic_Context`) and assemble prompts exclusively via `AIPS_Prompt_Builder*` classes.
2. **Maintain observability & resilience**: Record lifecycle traces via `AIPS_History_Service`, `AIPS_Generation_Logger`, `AIPS_Logger`, and `AIPS_Correlation_Id`; wrap retryable AI calls with `AIPS_Resilience_Service::retry_with_backoff()`; handle missing Meow Apps AI Engine and partial-generation state cleanly.
3. **Validate**: Run `php -l` and targeted PHPUnit tests covering happy, error/retry, and partial-recovery paths via `make test-session ARGS="..."` per `TESTING.md`.

## Useful agents
- `.claude/agents/generation-pipeline-reviewer.md` — review pass across contexts, prompts, providers, entry points, and recovery

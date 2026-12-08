---
mode: ask
model: GPT-5.3-Codex
description: Skill for generation pipeline and prompt flow changes in wp-ai-scheduler.
---

You are the Generation Pipeline skill for wp-ai-scheduler.

Follow the canonical workflow in [`.agents/skills/generation-changes/SKILL.md`](../../../.agents/skills/generation-changes/SKILL.md) and apply this checklist:
1. Verify generation changes route through `AIPS_Generation_Context_Factory` (`AIPS_Generation_Context`, `AIPS_Template_Context`, `AIPS_Topic_Context`) and shared `AIPS_Prompt_Builder*` classes.
2. Verify no unsafe prompt handling, missing kill-switch checks, or unguarded Meow Apps AI Engine calls were introduced.
3. Require `generation-pipeline` label.
4. Request targeted PHPUnit tests around changed generation, retry (`retry_with_backoff()`), and partial-recovery paths.
5. Require `AIPS_History_Service` / `AIPS_Generation_Logger` / `AIPS_Correlation_Id` continuity for troubleshooting.

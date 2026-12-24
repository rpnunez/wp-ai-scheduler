---
name: pr-portfolio-triage
description: Rank and route multiple open wp-ai-scheduler pull requests by readiness, overlap, risk, blockers, and recommended merge order. Use for portfolio-level PR prioritization, not deep review of one change set.
---

# PR Portfolio Triage Skill

Canonical skill definition: [`.agents/skills/pr-portfolio-triage/SKILL.md`](../../../.agents/skills/pr-portfolio-triage/SKILL.md)

Read and follow [`.agents/skills/pr-portfolio-triage/SKILL.md`](../../../.agents/skills/pr-portfolio-triage/SKILL.md) and `.agents/workflows/pr-portfolio-triage.md` without duplicating or diverging from the canonical workflow.

## Useful agents
- `.codex/agents/pr-portfolio-analyst.toml` — portfolio ranking, overlap, blocker, and merge-order assessment
- `.codex/agents/pr-triage.toml` — incoming PR overlap and risk triage

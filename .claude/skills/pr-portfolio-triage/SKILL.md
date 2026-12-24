---
name: pr-portfolio-triage
description: Rank and route multiple open wp-ai-scheduler pull requests by readiness, overlap, risk, blockers, and recommended merge order. Use for portfolio-level PR prioritization, not deep review of one change set.
---

# PR Portfolio Triage Skill

Canonical cross-agent skill specification: [`.agents/skills/pr-portfolio-triage/SKILL.md`](../../../.agents/skills/pr-portfolio-triage/SKILL.md)

Use this skill when ranking, prioritizing, or detecting overlaps across multiple open pull requests.

## Required workflow

Follow [`.agents/skills/pr-portfolio-triage/SKILL.md`](../../../.agents/skills/pr-portfolio-triage/SKILL.md) and `.agents/workflows/pr-portfolio-triage.md` (mirrored in `.claude/workflows/pr-portfolio-triage.md`).

## Useful agents
- `.claude/agents/pr-portfolio-analyst.md` — rank multiple PRs by readiness, overlap, blockers, risk, and merge order

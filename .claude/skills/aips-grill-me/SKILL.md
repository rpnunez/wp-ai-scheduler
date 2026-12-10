---
name: aips-grill-me
description: Interview the user one question at a time, each with a recommended default, to settle real design decisions before implementing an underspecified wp-ai-scheduler task.
---

# Grill Me Skill

Canonical cross-agent skill specification: [`.agents/skills/aips-grill-me/SKILL.md`](../../../.agents/skills/aips-grill-me/SKILL.md)

Use this skill when a task description leaves real decisions unmade — scope, data model, concurrency, auth, UX, or migration strategy — and getting it wrong would mean rework.

## Required workflow

Follow [`.agents/skills/aips-grill-me/SKILL.md`](../../../.agents/skills/aips-grill-me/SKILL.md):

1. **Explore, then ask one question at a time**: Read the relevant code, `AGENTS.md`, and `CLAUDE.md` first, never ask something they already answer, and ask a single, one-line question per turn, each shaped by the previous answer.
2. **Always propose a recommended default**: Mark your pick `(Recommended)` with a one-sentence trade-off, preferably via `AskUserQuestion`, so accepting the default is the easy path.
3. **Stop once scope is agreed, then summarize**: End the interview once no open question would change the implementation, restate the agreed scope in a few bullets, and hand off to `feature-slicing` if the work is large enough to slice.

## Useful agents
- `.claude/agents/feature-slicer.md` — slice the agreed scope into mergeable pieces once requirements are settled

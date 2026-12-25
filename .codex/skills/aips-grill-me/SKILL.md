---
name: aips-grill-me
description: Interview the user one question at a time, each with a recommended default, to settle real design decisions before implementing an underspecified wp-ai-scheduler task. Use when a request is underspecified, involves a design trade-off, or is a risky refactor/migration where getting scope wrong would mean rework.
---

# Grill Me Skill

Canonical skill definition: [`.agents/skills/aips-grill-me/SKILL.md`](../../../.agents/skills/aips-grill-me/SKILL.md)

Read and follow [`.agents/skills/aips-grill-me/SKILL.md`](../../../.agents/skills/aips-grill-me/SKILL.md) without duplicating or diverging from its workflow:
1. Explore the codebase and docs before asking anything.
2. Ask one question at a time, always with a `(Recommended)` default and one-sentence trade-off.
3. Stop once scope is agreed, summarize the decisions, and hand off to `feature-slicing` or implementation.

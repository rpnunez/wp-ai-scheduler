---
name: feature-to-pr
description: Deliver an explicitly requested wp-ai-scheduler feature or bug fix from planning and approval through implementation, targeted testing, PR creation, full branch review, fixes, and final PR updates. Use when the user invokes $feature-to-pr or asks for this complete delivery workflow.
---

# Feature to PR Skill

Canonical cross-agent skill specification: [`.agents/skills/feature-to-pr/SKILL.md`](../../../.agents/skills/feature-to-pr/SKILL.md)

Use this skill only when the user explicitly requests the full feature-to-PR delivery workflow.

## Required workflow

Follow [`.agents/skills/feature-to-pr/SKILL.md`](../../../.agents/skills/feature-to-pr/SKILL.md):

1. **Scope, research, and plan**: Inspect git state/base branch, present the mandatory implementation plan, and **stop for explicit user approval** before branching or editing.
2. **Branch & implement**: Create a dedicated branch from the verified base ref and implement strictly within the approved scope following `AGENTS.md`.
3. **Verify & deliver**: Run targeted PHPUnit tests via `make test-session ARGS="..."` per `TESTING.md`, open the PR using `.agents/skills/feature-to-pr/resources/pull_request_template.md`, run full branch review, fix findings, and update the PR.

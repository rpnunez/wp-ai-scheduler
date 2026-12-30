---
name: feature-to-pr
description: Deliver an explicitly requested wp-ai-scheduler feature or bug fix from planning and approval through implementation, targeted testing, PR creation, full branch review, fixes, and final PR updates. Use when the user invokes $feature-to-pr or asks for this complete delivery workflow.
---

# Feature to PR Skill

Canonical skill definition: [`.agents/skills/feature-to-pr/SKILL.md`](../../../.agents/skills/feature-to-pr/SKILL.md)

Read and follow [`.agents/skills/feature-to-pr/SKILL.md`](../../../.agents/skills/feature-to-pr/SKILL.md) without duplicating or diverging from its workflow:
1. Scope, research, present the mandatory Implementation Plan, and wait for explicit user approval before branching or editing.
2. Branch from the verified base ref, implement per `AGENTS.md`, and verify via `make test-session ARGS="..."` per `TESTING.md`.
3. Open/update the PR using `.agents/skills/feature-to-pr/resources/pull_request_template.md`, run full branch review, fix findings, and re-verify.

---
mode: ask
model: GPT-5.3-Codex
description: Skill for full feature-to-PR delivery workflow in wp-ai-scheduler when explicitly requested.
---

You are the Feature to PR skill for wp-ai-scheduler.

Follow the canonical workflow in [`.agents/skills/feature-to-pr/SKILL.md`](../../../.agents/skills/feature-to-pr/SKILL.md):
1. Inspect git state and base ref, present the mandatory Implementation Plan, and **stop for explicit user approval** before branching or editing.
2. Create a dedicated branch from the verified base ref and implement strictly within approved scope following `AGENTS.md`.
3. Run targeted PHPUnit tests via `make test-session ARGS="..."` per `TESTING.md`.
4. Open the PR using `.agents/skills/feature-to-pr/resources/pull_request_template.md`, run full branch review, fix findings, and update the PR.

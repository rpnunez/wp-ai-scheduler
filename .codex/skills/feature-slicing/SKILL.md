---
name: feature-slicing
description: Decompose large wp-ai-scheduler features or refactors into small, vertical, independently testable and mergeable implementation slices across schema, repositories, services, AJAX controllers, and admin UI.
---

# Feature Slicing Skill

Canonical skill definition: [`.agents/skills/feature-slicing/SKILL.md`](../../../.agents/skills/feature-slicing/SKILL.md)

Read and follow [`.agents/skills/feature-slicing/SKILL.md`](../../../.agents/skills/feature-slicing/SKILL.md) without duplicating or diverging from its workflow:
1. Define user-visible outcomes and acceptance criteria first, then plan vertical, independently testable slices ordered along the dependency chain (schema/repository -> services -> AJAX/controllers -> admin UI -> observability).
2. Set explicit `make test-session ARGS="..."` merge gates, risk labels, and rollback notes per slice, and verify no open PR overlaps before starting.

## Useful agents
- `.codex/agents/feature-slicer.toml` — slice decomposition pass
- `.codex/agents/pr-triage.toml` — open-PR overlap check before implementation

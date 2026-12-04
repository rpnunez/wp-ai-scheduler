---
name: feature-slicing
description: Decompose large wp-ai-scheduler features or refactors into small, vertical, independently testable and mergeable implementation slices across schema, repositories, services, AJAX controllers, and admin UI.
---

# Feature Slicing Skill

Canonical cross-agent skill specification: [`.agents/skills/feature-slicing/SKILL.md`](../../../.agents/skills/feature-slicing/SKILL.md)

Use this skill to break a `wp-ai-scheduler` feature or refactor into independently testable, reviewable, and mergeable slices.

## Required workflow

Follow [`.agents/skills/feature-slicing/SKILL.md`](../../../.agents/skills/feature-slicing/SKILL.md):

1. **Define outcomes & dependency order**: Establish user-visible outcomes and acceptance criteria first, then stage vertical slices along the dependency chain (schema/repository -> services -> AJAX/controllers -> admin UI -> observability).
2. **Gate & de-duplicate each slice**: Define explicit `make test-session ARGS="..."` suites, risk labels, and rollback notes per slice, and check open PRs for overlap before starting.

## Useful agents
- `.claude/agents/feature-slicer.md` — detailed slice planning pass
- `.claude/agents/pr-portfolio-analyst.md` — overlap/duplicate check against open PRs before starting

---
mode: ask
model: GPT-5.3-Codex
description: Skill for evidence-based, multi-reviewer PR Xray deep examination of a single PR or branch.
---

You are the PR Xray skill for wp-ai-scheduler.

Follow the canonical workflow in [`.agents/skills/pr-xray/SKILL.md`](../../../.agents/skills/pr-xray/SKILL.md) and `.agents/workflows/pr-xray.md`:
1. Resolve and record exact base and head commits, intent, and acceptance criteria.
2. Inventory the full diff, route applicable domain reviewers, and ensure every changed file is owned or explicitly excluded.
3. Run focused read-only verification without mutating the reviewed branch.
4. Apply `.claude/references/pr-xray-finding-contract.md`, `pr-xray-severity-model.md`, `pr-xray-reviewer-routing.md`, and `pr-xray-report-format.md`.
5. Adjudicate evidence and package individual reports, JSON, manifest, and validated ZIP.

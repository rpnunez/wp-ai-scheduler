---
name: pr-xray
description: Perform an evidence-based, multi-reviewer deep examination of one wp-ai-scheduler pull request or branch, adjudicate findings, and package individual reports plus a ZIP archive.
---

# PR Xray Skill

Canonical cross-agent skill specification: [`.agents/skills/pr-xray/SKILL.md`](../../../.agents/skills/pr-xray/SKILL.md)

Use this skill for a deep, multi-reviewer audit of a single PR or branch against its base.

## Required workflow

Follow [`.agents/skills/pr-xray/SKILL.md`](../../../.agents/skills/pr-xray/SKILL.md) and `.agents/workflows/pr-xray.md` (mirrored in `.claude/workflows/pr-xray.md`).

## Useful agents & references
- `.claude/agents/pr-xray-coordinator.md`, `pr-xray-adjudicator.md`, `pr-xray-report-assembler.md`, `qa-reviewer.md`
- `.claude/references/pr-xray-*.md` and `.claude/templates/pr-xray/`

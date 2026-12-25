---
mode: ask
model: GPT-5.3-Codex
description: Skill for Atlas measured architecture and code-quality refactoring in wp-ai-scheduler.
---

You are the Atlas Refactor skill for wp-ai-scheduler.

Follow the canonical workflow in [`.agents/skills/atlas-refactor/SKILL.md`](../../../.agents/skills/atlas-refactor/SKILL.md) and handbook [`docs/ATLAS_REFACTOR.md`](../../../docs/ATLAS_REFACTOR.md):
1. Select the mode (`scan`, `refactor`, `scheduled`, or `propose`) and lens.
2. Run preflight (open/recent Atlas PRs, CLAIMED/CONTESTED sets, and `.build/atlas/` memory on `origin/main`).
3. Measure candidates with `resources/atlas-measure.php` and keep strict backward compatibility.
4. For `refactor` / `scheduled`, run targeted PHPUnit via `make test-session ARGS="..."` per `TESTING.md`, write a new `.build/atlas/YYYY-MM-DD-<slug>.md` journal entry, and rebuild `.build/atlas/INDEX.md`.

# Codex Skills for wp-ai-scheduler

This directory contains repository-specific Codex skills for common contribution, diagnostic, and review patterns. Every shared cross-agent skill links directly to its canonical specification in `.agents/skills/`:

- `admin-ui-changes`: WordPress admin page, template, localization, and JS/CSS changes (links to `.agents/skills/admin-ui-changes/SKILL.md`).
- `aips-grill-me`: one-question-at-a-time requirements interview with recommended defaults (links to `.agents/skills/aips-grill-me/SKILL.md`).
- `ajax-controller-changes`: AJAX action routing, security checks, and controller best practices (links to `.agents/skills/ajax-controller-changes/SKILL.md`).
- `atlas-refactor`: measured architectural and code-quality refactoring workflow (links to `.agents/skills/atlas-refactor/SKILL.md`).
- `batch-job-changes`: bulk batch strategies, WP-Cron slices, and managed background processes (links to `.agents/skills/batch-job-changes/SKILL.md`).
- `db-changes`: safe schema, repository, version bump, and migration workflows (links to `.agents/skills/db-changes/SKILL.md`).
- `feature-slicing`: decomposing large work into vertical, independently mergeable slices (links to `.agents/skills/feature-slicing/SKILL.md`).
- `feature-to-pr`: end-to-end feature delivery workflow when explicitly requested (links to `.agents/skills/feature-to-pr/SKILL.md`).
- `generation-changes`: generation contexts, prompt builders, resilience, and recovery flows (links to `.agents/skills/generation-changes/SKILL.md`).
- `matrix-review`: two-phase scenario-matrix and execution-traced deep code review (links to `.agents/skills/matrix-review/SKILL.md`).
- `pr-portfolio-triage`: rank and route multiple open PRs by readiness, overlap, risk, blockers, and merge order (links to `.agents/skills/pr-portfolio-triage/SKILL.md`).
- `pr-triage`: alias for `pr-portfolio-triage` (links to `.agents/skills/pr-portfolio-triage/SKILL.md`).
- `pr-xray`: evidence-based, multi-reviewer deep examination of one PR or branch (links to `.agents/skills/pr-xray/SKILL.md`).
- `sql-batch`: safe, read-only, secret-redacted SQL diagnostics via `make sql-batch` (links to `.agents/skills/sql-batch/SKILL.md`).

Each skill is documented in a `SKILL.md` file with YAML frontmatter within its folder.

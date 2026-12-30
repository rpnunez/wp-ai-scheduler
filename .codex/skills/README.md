# Codex Skills for wp-ai-scheduler

This directory contains repository-specific Codex skills for common contribution, diagnostic, and review patterns. Shared cross-agent skills link directly to their canonical specifications in `.agents/skills/`:

- `admin-ui-changes`: WordPress admin page, template, localization, and JS/CSS changes (links to `.agents/skills/admin-ui-changes/SKILL.md`).
- `ajax-controller-changes`: AJAX action routing, security checks, and controller best practices (links to `.agents/skills/ajax-controller-changes/SKILL.md`).
- `batch-job-changes`: bulk batch strategies, WP-Cron slices, and managed background processes (links to `.agents/skills/batch-job-changes/SKILL.md`).
- `db-changes`: safe schema, repository, version bump, and migration workflows (links to `.agents/skills/db-changes/SKILL.md`).
- `feature-slicing`: decomposing large work into vertical, independently mergeable slices (links to `.agents/skills/feature-slicing/SKILL.md`).
- `generation-changes`: generation contexts, prompt builders, resilience, and recovery flows (links to `.agents/skills/generation-changes/SKILL.md`).
- `matrix-review`: two-phase scenario-matrix and execution-traced deep code review (links to `.agents/skills/matrix-review/SKILL.md`).
- `pr-triage`: overlap detection and review-risk triage.
- `sql-batch`: safe, read-only, secret-redacted SQL diagnostics via `make sql-batch` (links to `.agents/skills/sql-batch/SKILL.md`).
- `aips-codex-start`: start and verify the prepared Codex Cloud Docker environment (links to `.agents/skills/aips-codex-start/SKILL.md`).

Each skill is documented in a `SKILL.md` file with YAML frontmatter within its folder.

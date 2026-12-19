# Copilot skill prompts (`.github/prompts/skills`)

These files are **manual prompt assets** for agent and reviewer workflows.  
They are plain Markdown prompt templates (`*.prompt.md`) that delegate to canonical cross-agent skill definitions in `.agents/skills/` (when shared) and are **not runtime plugin code**.

## IDE/editor support

These prompts are intended for environments where **GitHub Copilot Chat** can open and use repository prompt files, including:

- VS Code
- Visual Studio
- JetBrains IDEs (via GitHub Copilot plugin)
- GitHub.com Copilot surfaces that support prompt files

If a client does not support repository prompt-file flows, these can still be copied/pasted manually into chat.

## Skill catalog

| File | Workflow intent | Typical use cases |
|---|---|---|
| `admin-ui-skill.prompt.md` | **Copilot Chat + code review prep** | Reviewing admin template/JS changes, selector/localization stability checks, browser test checklisting, accessibility/escaping regression review. |
| `ajax-controllers-skill.prompt.md` | **Copilot Chat + code review prep** | Validating AJAX action registration, capability/nonce checks, boolean parsing, sanitization, JSON response handling, and required denied/happy-path tests. |
| `batch-job-changes-skill.prompt.md` | **Copilot Chat + code review prep** | Implementing or reviewing bulk batch strategies (`AIPS_Bulk_Batch_Processor`), WP-Cron slices, and managed background processes (`AIPS_Managed_Background_Process`). |
| `db-changes-skill.prompt.md` | **Copilot Chat + PR prep + code review prep** | Planning/reviewing schema updates, version bump expectations (`Version:` + `AIPS_VERSION`), migration risk/rollback notes, and migration/repository tests. |
| `feature-slicing-skill.prompt.md` | **PR prep** | Breaking large initiatives into safe mergeable slices, defining per-slice verification/risk labels, and identifying inter-slice dependencies/blockers. |
| `generation-pipeline-skill.prompt.md` | **Copilot Chat + code review prep** | Checking generation context/prompt-builder scope, guard/safety regressions, retry resilience, and logging/history continuity in changed paths. |
| `matrix-review-skill.prompt.md` | **Deep code review (2-phase)** | Building a Tier A/B/C mechanism map and boundary test matrix (with approval pause), then tracing execution paths, caller-callee contracts, retired-code parity, and unified diff patches. |
| `pr-triage-skill.prompt.md` | **Triage workflows** | Ranking the most recent open PRs by merge complexity, highlighting quick wins/blockers, and producing structured triage output. |
| `sql-batch-skill.prompt.md` | **Diagnostics workflow** | Authoring and validating safe, read-only, secret-redacted SQL diagnostic batches via `make sql-batch` and `ai-post-scheduler/bin/sql-batch.php`. |

## Notes

- Shared implementation and review prompts point to `.agents/skills/*/SKILL.md` so guardrails stay synchronized across Copilot, Antigravity, Claude Code, and Codex.
- Update checklist items when repository guardrails evolve (labels, test expectations, security checks, or release policy).

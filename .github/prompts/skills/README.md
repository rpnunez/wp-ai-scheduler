# Copilot skill prompts (`.github/prompts/skills`)

These files are **manual prompt assets** for agent and reviewer workflows.  
They are plain Markdown prompt templates (`*.prompt.md`) that delegate to canonical cross-agent skill definitions in `.agents/skills/` and are **not runtime plugin code**.

## IDE/editor support

These prompts are intended for environments where **GitHub Copilot Chat** can open and use repository prompt files, including:

- VS Code
- Visual Studio
- JetBrains IDEs (via GitHub Copilot plugin)
- GitHub.com Copilot surfaces that support prompt files

If a client does not support repository prompt-file flows, these can still be copied/pasted manually into chat.

## Skill catalog

| File | Canonical skill | Typical use cases |
|---|---|---|
| `admin-ui-skill.prompt.md` | `admin-ui-changes` | Reviewing admin template/JS changes, selector/localization stability checks, browser test checklisting, accessibility/escaping regression review. |
| `aips-grill-me-skill.prompt.md` | `aips-grill-me` | One-question-at-a-time requirements interview with recommended defaults before implementing underspecified tasks. |
| `ajax-controllers-skill.prompt.md` | `ajax-controller-changes` | Validating AJAX action registration, capability/nonce checks, boolean parsing, sanitization, JSON response handling, and required denied/happy-path tests. |
| `atlas-refactor-skill.prompt.md` | `atlas-refactor` | Measured architectural and code-quality refactoring (`scan`, `refactor`, `scheduled`, `propose`) with `.build/atlas/` journal memory. |
| `batch-job-changes-skill.prompt.md` | `batch-job-changes` | Implementing or reviewing bulk batch strategies (`AIPS_Bulk_Batch_Processor`), WP-Cron slices, and managed background processes (`AIPS_Managed_Background_Process`). |
| `db-changes-skill.prompt.md` | `db-changes` | Planning/reviewing schema updates, version bump expectations (`Version:` + `AIPS_VERSION`), migration risk/rollback notes, and migration/repository tests. |
| `feature-slicing-skill.prompt.md` | `feature-slicing` | Breaking large initiatives into safe mergeable slices, defining per-slice verification/risk labels, and identifying inter-slice dependencies/blockers. |
| `feature-to-pr-skill.prompt.md` | `feature-to-pr` | End-to-end delivery from plan approval through implementation, testing, PR creation, review, fixes, and PR updates when explicitly requested. |
| `generation-pipeline-skill.prompt.md` | `generation-changes` | Checking generation context/prompt-builder scope, guard/safety regressions, retry resilience, and logging/history continuity in changed paths. |
| `matrix-review-skill.prompt.md` | `matrix-review` | Building a Tier A/B/C mechanism map and boundary test matrix (with approval pause), then tracing execution paths, caller-callee contracts, retired-code parity, and unified diff patches. |
| `pr-triage-skill.prompt.md` | `pr-portfolio-triage` | Ranking open PRs by readiness, overlap, risk, blockers, and recommended merge order. |
| `pr-xray-skill.prompt.md` | `pr-xray` | Deep, evidence-based multi-reviewer audit of one PR or branch with adjudicated findings and ZIP report packaging. |
| `sql-batch-skill.prompt.md` | `sql-batch` | Authoring and validating safe, read-only, secret-redacted SQL diagnostic batches via `make sql-batch` and `ai-post-scheduler/bin/sql-batch.php`. |

## Notes

- Every prompt points to `.agents/skills/*/SKILL.md` so guardrails stay synchronized across Copilot, Antigravity, Claude Code, and Codex.
- Update checklist items when repository guardrails evolve (labels, test expectations, security checks, or release policy).

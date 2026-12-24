# Locking branch review and test follow-up

> **Status (2026-12-23, AIPS 3.11.1):** Historical follow-up log for `codex/ownership-safe-repair-locking`. `AIPS_Lock` (`class-aips-lock.php`) is present on `main`.

Branch: `codex/ownership-safe-repair-locking`. Continue on this branch.

## Findings and implementation plan

- [x] Review the complete diff, new repository, tests, and repair/catch-up callers. Independent WordPress review found no confirmed production correctness or security defects.
- [x] Diagnose the existing development stack failure without changing its database: MariaDB rejects the web container host with error 1130 before PHPUnit starts.
- [x] Run the same focused `make test-session` command in a separate Compose project, using the existing web image with fresh project-scoped database/WordPress volumes and distinct ports/container names. Preserve the original database, credentials, and user-started Docker Desktop.
- [x] Close review coverage gaps: active/expired catch-up leases, stale WordPress options caches, and blog-scoped ownership (multisite only).
- [x] F1 (P2): Preserve reservation-contention retry budgets. Catch-up's fallback treats `aips_generation_reservation_busy` as systemic but the shared classifier's default list omits it. Pass the catch-up-specific code through the classifier's existing extra-codes parameter. Verify direct and wrapped contention errors defer without incrementing attempts.
- [x] F2 (P2): Include deferred pending slots in global previews. `preview()` uses a due-only query while schedule previews and skip operations include pending backoff work. Use the existing repository timestamp argument to include deferred pending rows in previews only; leave execution's due-time filter intact. Verify preview parity and existing controller counts.
- [x] For any PHPUnit failures, verify the cause against current code, implement the smallest correction, and add or repair regression coverage. Record each finding and disposition below.
- [x] Rerun all affected test files together, lint touched PHP files, run repository-boundary and whitespace checks, and verify session cleanup.

## Validation and dispositions

First isolated batch: 53 tests, 263 assertions, three failures, one multisite skip. Locking/repair regression tests passed. F1 caused the reservation-busy service test failure. F2 caused the breaker reset and schedule preview controller test failures. Both defects already exist in main's catch-up code and are included under the user's instruction to fix findings from this batch.

The optional review test gaps are coverage improvements, not confirmed production defects. The isolated test environment avoids modifying grants or data in the existing development database. Do not delete Docker volumes for cleanup.

Final validation (2026-12-08):
- F1 fixed in `class-aips-schedule-catchup-service.php`: classifier receives the local reservation-busy extra code. Direct and wrapped contention regressions pass without incrementing attempts.
- F2 fixed in the same service: preview includes deferred pending rows. Preview parity, due-state preservation, breaker-reset summary, and admin preview/skip regressions pass.
- Incremental independent review found no remaining actionable issues.
- Six-file `make test-session` batch: **80 tests, 421 assertions, zero failures, one skip**, exit code 0. The only skip is the ownership isolation test requiring multisite; this run used single-site WordPress.
- PHP lint passed on all seven changed PHP files. Repository-boundary and whitespace checks passed.
- Both attempted default-stack services and isolated services were stopped by test-session. Docker Desktop was started by the user and left running. Volumes were preserved.

Focused batch:
```text
make test-session ARGS="tests/Test_AIPS_Lock.php tests/Test_AIPS_Partial_Generation_Repair_Service.php tests/Test_AIPS_Schedule_Catchup_Service.php tests/Test_AIPS_Catchup_And_Partials_Controllers.php tests/Test_AIPS_AI_Error_Classifier.php tests/Test_AIPS_Schedule_Missed_Runs_Repository.php"
```

Test environment used `COMPOSE_PROJECT_NAME=aips-lock-review-202b`, container names `aips-lock-review-202b-db` and `aips-lock-review-202b-web`, host ports 3308/8089/9009, and fresh project-scoped volumes. A temporary Compose override selected the already-built `wp-ai-scheduler-web` image. Test-only database/user/password were wordpress/wordpress/wordpress with root password root; `WP_CORE_SOURCE=image`. The temporary override was removed after verification. The original development database still requires its host-access configuration repaired; no grants, credentials, or existing data were changed.

# Ownership-safe repair locking implementation plan

> **Status (2026-12-23, AIPS 3.11.1):** Implemented — `AIPS_Lock` (`ai-post-scheduler/includes/class-aips-lock.php`) is present on `main`.

Goal: serialize partial repairs and convert catchable failures to WP_Error.
Architecture: shared static AIPS_Lock API with per-request ownership, backed by an insert-only wp_options repository and conditional deletion. Repair keeps business logic in repair_unlocked and releases its five-minute lease in finally.
Spec: user-approved plan in this chat (2026-12-08).

- [x] Pull main in its existing worktree; create codex/ownership-safe-repair-locking from main.
- [x] Add lock tests for expiry, competing stale observers, ownership-safe release, nested acquisition, legacy transients, and non-autoloaded rows.
- [x] Implement AIPS_Lock_Repository and retain acquire/release/is_locked/with_lock signatures.
- [x] Extract repair_unlocked; add repair_in_progress and Throwable-to-repair_failed handling with finally cleanup.
- [x] Add repair tests for Exception, Error, forced contention, expired recovery, and WP_Error cleanup.
- [x] Run touched-file PHP lint and repository-boundary checks; both pass. Generation and background reviews complete; fixed scheduled contention budget consumption.
- [x] Complete PHPUnit runtime verification: follow-up isolated six-file test batch passed (80 tests, 421 assertions, one multisite skip). See `2026-12-08-locking-review-followup.md` for review fixes and final evidence.

Ruling: use INSERT IGNORE rather than an option API upsert, ensuring cached reads cannot cause replacement of an existing lease. Database reads bypass option caches; mutations invalidate option and notoptions cache entries.
Ruling: legacy transients block new acquisition until expiration; old code cannot observe new option leases, so mixed-version workers require a deployment drain for complete exclusion.
Ruling: five-minute TTL is a lease, not a lifetime guarantee; ownership prevents stale cleanup but does not renew long-running work.

Validation (2026-12-08):
- `make test-session ARGS="tests/Test_AIPS_Lock.php tests/Test_AIPS_Partial_Generation_Repair_Service.php tests/Test_AIPS_Schedule_Catchup_Service.php tests/Test_AIPS_Catchup_And_Partials_Controllers.php"` attempted twice. First attempt failed because Docker Desktop Linux engine was unavailable. Started Docker Desktop; second attempt started db and web, but web became unhealthy before PHPUnit. No tests executed.
- PHP syntax checks passed on all five changed PHP files. Repository boundary check and git diff --check passed.
- Runner stopped db and web on exit. No volumes removed. Rerun the same test batch after the development stack's web-to-database startup check is repaired.

Follow-up: the original environment blocker was bypassed using an isolated Compose project; focused runtime verification is now complete. Two existing catch-up defects exposed by the batch were fixed and reviewed, as recorded in the follow-up plan.

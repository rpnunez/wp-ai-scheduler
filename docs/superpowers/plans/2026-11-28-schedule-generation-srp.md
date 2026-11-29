# Schedule Generation SRP Implementation Plan

> **For agentic workers:** Execute in this session. Facade public API must not change.

**Goal:** Split `AIPS_Schedule_Generation_Service` into a Job_Registry facade plus three collaborators (due-queue/lock, single-run execute, batch-slice/yield) without changing cron hooks, job types, or constructor argument order.

**Architecture:** Existing 9 constructor parameters stay first and optional. After resolving repositories/logger/runner, the facade constructs (or accepts) `AIPS_Schedule_Batch_Slice_Service`, `AIPS_Schedule_Run_Executor`, and `AIPS_Schedule_Due_Queue_Service`. Public methods on the facade become delegates. Private methods that tests reflect (`defer_yielded_batch`) remain as private wrappers. Constants `QUEUED_DUE_SCHEDULE_HOOK`, `RUN_STATE_YIELDED`, `MIN_TIME_BUDGET_MARGIN` stay on the facade; collaborators reference those constants.

**Tech Stack:** PHP 8.2, WordPress, existing `AIPS_Autoloader` (`class-aips-*.php` in `includes/`).

## Global Constraints

- Do not change `aips_process_single_due_schedule`, job types `schedule_post_generation` / `schedule_batch_slice`, payload keys, `run_state` JSON, or `do_action` names.
- Do not reorder or remove the existing 9 constructor parameters.
- `AIPS_Scheduler` and tests keep `new AIPS_Schedule_Generation_Service(...)`.
- Tabs and `array()` syntax. `ABSPATH` guard.
- Targeted tests: `Test_AIPS_Schedule_Batch_Slice_Regression.php`, `Test_AIPS_Performance_Hardening.php`, `Test_AIPS_Schedule_Processor_Global_AI_Disable.php`, `Test_AIPS_Cron_Leaf_Services.php` via `make test-session`.

## File map

| File | Role |
|---|---|
| `includes/class-aips-schedule-batch-slice-service.php` | Slice loop, yield, large-batch dispatch, run_state decode/skip |
| `includes/class-aips-schedule-run-executor.php` | `process_single_schedule` + `execute_schedule_logic` |
| `includes/class-aips-schedule-due-queue-service.php` | Due drain, queued hook runner, claim-first lock |
| `includes/class-aips-schedule-generation-service.php` | Facade + `handle_job_slice` |
| `.build/atlas/YYYY-MM-DD-schedule-generation-srp.md` + INDEX | Atlas journal |

Construction order: batch slice → run executor (needs slice) → due queue (needs executor + slice for `get_decoded_run_state`).

Setters (`set_generator`, `set_repository`, `set_template_repository`, `set_runner`, `set_batch_queue_service`) must update collaborators.

---

### Task 1: Extract batch-slice service

Move: `process_batch_slice`, `do_process_batch_slice`, `execute_batch_progress`, `defer_yielded_batch`, `dispatch_large_batch`, `should_skip_batch_redispatch`, `should_skip_batch_slice`, `get_decoded_run_state`, `is_time_exhausted`, `build_schedule_trigger_context`, `get_batch_queue_service`.

### Task 2: Extract run executor

Move: `process_single_schedule`, `execute_schedule_logic`, `resolve_post_quantity`, `terminate_run_by_setting`. Call batch-slice for progress/yield/dispatch.

### Task 3: Extract due-queue service

Move: `process_due_schedules`, `process_queued_due_schedule`, `execute_schedule_with_lock`.

### Task 4: Slim facade, journal, tests

Delegate public API. Keep private `defer_yielded_batch` wrapper for existing Reflection tests. Journal + `atlas-index.php --write`. Run targeted PHPUnit.

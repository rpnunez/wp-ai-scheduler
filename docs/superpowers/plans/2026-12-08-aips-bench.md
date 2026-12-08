# AIPS Bench Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans for native execution; use superpowers:subagent-driven-development only if separately authorized. Steps use checkbox (`- [ ]`) syntax for tracking. This document does not authorize implementation.

**Goal:** Build configurable PHPUnit stress tests and a realistic local WP-CLI load benchmark that prove scheduling correctness and measure WordPress responsiveness under generation load.

**Architecture:** Share scenario validation, fixtures, provider simulation and reconciliation across a controlled PHPUnit runner and an independent-process local runner. Exercise existing cron/job/generation paths; introduce only narrow provider/timing/observation seams in production. Keep the development harness outside ordinary runtime loading.

**Tech Stack:** PHP 8.2+, WordPress 5.8+, PHPUnit 9.6, WP-CLI, JSON scenarios, existing WordPress/MySQL or MariaDB repositories, optional local HTTP mock service. XAMPP is the primary local benchmark environment; PHPUnit follows the repository's existing Docker protocol.

**Spec:** [AIPS Bench design](../specs/2026-12-08-aips-bench-design.md).

## Global constraints

- PHP 8.2+ and WordPress 5.8+.
- Follow `AGENTS.md` and `TESTING.md`; production PHP uses tabs, `array()`, `AIPS_` classes and ABSPATH guards.
- Existing default scheduling, generation limits, retry policies and ordinary frontend bootstrap remain unchanged.
- No real provider calls, production-site benchmarking, new public generation endpoint, new queue or schema migration.
- All persistent fixture operations use existing repositories/services; Bench SQL belongs in a dedicated repository only if no existing operation can support the required atomic ownership lease.
- Distinguish deterministic CI evidence, actual concurrent database evidence, CLI throughput and web-runtime capacity.
- No global clock virtualization claims; real local delays and real cron policy remain intact.
- No claim of completion until every phase's gates and the acceptance matrix pass, including local HTTP traffic and recovery.
- Inspect current branch, open PR overlap and relevant source before each implementation slice. Do not use this plan as authorization to push or create PRs.

## Review focus

1. A background request arrives after the controller dies: expired context must block Bench work without falling through to a real provider (Phase 2/4 tests).
2. A process dies after post persistence but before progress persistence: verification must detect duplicates or missing reconciliation and retain a failing result (Phase 5 tests).
3. Offered HTTP traffic outpaces the driver's concurrency cap: count dropped/delayed arrivals and fail delivery rather than showing artificially healthy latency (Phase 6 tests).
4. Another process changes settings or owns a similarly named entity during cleanup: preserve that state and report conflicts (Phase 1/8 tests).
5. A requested backend/cache/metric cannot be verified: return unsupported/inconclusive evidence instead of a passing zero measurement (Phase 4/6/7 tests).

## Execution and test conventions

File paths below are repository-relative. New Bench classes live in `ai-post-scheduler/tools/bench/`; an explicit `bootstrap.php` loads them for CLI/test/development requests. Production seams remain in `ai-post-scheduler/includes/`. Existing Composer production classmap remains primary; do not move the development harness into frontend loading.

Each phase is a reviewable slice, with tests included rather than postponed. Before implementing a phase, write the named failing tests, run the phase's single batch, implement, rerun that same batch and inspect results. Once passing, run focused `php -l` on modified/new PHP files and validate JSON fixtures. Commit only when execution is authorized; keep one phase's unrelated refactors out of the diff.

All listed `make` commands run from the repository root because the root Makefile is the documented entrypoint. Each gate passes all relevant files in ONE `ARGS` invocation; never invoke the Docker test script directly, chain test sessions or filter output. Install development dependencies once with `make composer-install` if absent. `make test-session` stops only the stack it started. If startup fails, report infrastructure failure separately and follow the user's environment instructions.

The new test filenames below are proposed files, not tests already present or executed. No tests need to run for this documentation-only change.

## Phase 0: Confirm integration contracts and freeze fixtures

**Outcome:** A small contract inventory ties scenario identities and observations to every actual execution path before adding seams.

**Files:** Extend `docs/superpowers/specs/2026-12-08-aips-bench-design.md`; inspect `ai-post-scheduler/includes/class-aips-{scheduler,schedule-generation-service,batch-queue-service,ai-service,ai-provider-factory,resilience-service,container}.php`, job manager/registry, cron backends, author paths and bulk-generator service. Inspect `tests/bootstrap.php`, state-reset listener and existing benchmark.

- [ ] Trace one template schedule, author-topic/post schedule and bulk operation from dispatch through persisted post/history and retry. Record exact hook payloads, context metadata, ownership fields and service factories.
- [ ] Record effective batch threshold/window, due-fetch/stagger settings, rate limits, daily cap, breaker state storage and job stale-claim interval. Identify direct SDK/network and timing paths that bypass proposed seams.
- [ ] Define fixtures for text, JSON, images and embeddings; prove each matches the actual component contract and requires no external asset.
- [ ] Check overlap with current PRs; settle ownership before touching shared scheduler/bootstrap files.
- [ ] Review scope against the design. Any unavailable contract becomes an explicit narrow task, not a silent omission or replacement runner.

**Gate:** Source-level contract checklist completed for all three workload paths; no code change. Risk: architecture assumptions. Fallback: revise design before proceeding.

## Phase 1: Scenario, run ownership and fixture lifecycle

**Outcome:** One finite workload can be validated, seeded, reconciled and removed without touching unrelated data.

**Create:** `ai-post-scheduler/tools/bench/bootstrap.php`, `class-aips-bench-scenario.php`, `class-aips-bench-run-store.php`, `class-aips-bench-fixture-manager.php`, `schema/scenario-v1.json`, `presets/ci-smoke.json`; `ai-post-scheduler/tests/Test_AIPS_Bench_Scenario.php`, `Test_AIPS_Bench_Fixtures.php` and fixtures under `tests/support/bench/`.

**Interfaces:** `AIPS_Bench_Scenario::from_array(array $input): self`, `to_array(): array`, `hash(): string`; `AIPS_Bench_Run_Store::create(AIPS_Bench_Scenario $scenario): string`, `read(string $run_id): array`, `transition(string $run_id, string $phase): void`; `AIPS_Bench_Fixture_Manager::seed(string $run_id, AIPS_Bench_Scenario $scenario): array`, `cleanup(string $run_id, bool $dry_run = false): array`.

- [ ] Test exact precedence, unknown fields, overflow, invalid percentages, duplicate IDs, zero/unbounded limits and four-burst arrival accounting (exactly 400 identities).
- [ ] Test exclusive site/blog lease acquisition with independent database connections; failed acquisition must create no fixture data. Implement lease state in non-autoloaded options using atomic WordPress/database semantics through the owning persistence module, with expiry recovery guarded by owner token.
- [ ] Test ownership journaling at each fixture-create crash boundary, relation cleanup, idempotent cleanup, foreign sentinels and conflict-preserving option restoration.
- [ ] Implement immutable resolved scenario, UUID run manifest, finite limit validation, ownership ledger and fixture adapters through existing repositories/services.
- [ ] Verify the single batch below; inspect diff for accidental site configuration/global cron mutation.

**Gate:** `make test-session ARGS="tests/Test_AIPS_Bench_Scenario.php tests/Test_AIPS_Bench_Fixtures.php"`

**Risk/fallback:** `security-sensitive`, data preservation. Keep fixture creation unavailable outside tests/development until all ownership checks pass; revert the harness without changing ordinary plugin data.

## Phase 2: Provider simulation and deterministic timing seams

**Outcome:** Real AI service/resilience behavior runs against typed repeatable responses and bounded failures.

**Create:** `tools/bench/class-aips-bench-provider.php`, `class-aips-bench-runtime.php`, fixture files and timing fakes under `tests/support/bench/` (all under `ai-post-scheduler/`). Create `tests/Test_AIPS_Bench_Provider.php`, `Test_AIPS_Bench_Runtime.php` and `Test_AIPS_Bench_Timing.php`.

**Modify:** `includes/class-aips-ai-provider-factory.php`, `class-aips-resilience-service.php`, and only verified construction sites requiring optional injection. Add a default clock/sleeper interface/adapter in `includes/` if needed; retain constructor compatibility and container conventions. Add operation context only where Phase 0 proves it missing.

**Interfaces:** `AIPS_Bench_Provider implements AIPS_AI_Provider_Interface`; its constructor consumes resolved scenario/run context. `AIPS_Bench_Runtime::activate(string $run_id): void`, `deactivate(): void`. Timing contract: `now(): int`, `sleep(int $seconds): void`; default adapter uses `AIPS_DateTime` and normal sleeping. A factory filter accepts/returns a validated provider instance and defaults to existing selection; it is not a new selectable production provider.

- [ ] Test fixtures through actual text/JSON/image/embedding methods, response normalization and canonical error classification; same seed/item/component/attempt gives the same decision despite invocation order.
- [ ] Test 5% transient/1% permanent rule validity, scripted success-on-attempt, slow-tail latency selection, real failure exhaustion, circuit transitions and global-versus-item incident behavior. Statistical sampling validates configuration interpretation, not an exact random percentage in a small run.
- [ ] Test fake time advances retry waits without real sleeping; confirm unadapted WP timestamps are handled explicitly by the CI driver.
- [ ] Test ordinary provider selection/cache remains unchanged, a stale Bench lease never selects a real provider, and teardown removes factory hooks/cache state.
- [ ] Implement the narrow seams and provider; verify no fixture branch skips real retry or parsing behavior.

**Gate:** `make test-session ARGS="tests/Test_AIPS_Bench_Provider.php tests/Test_AIPS_Bench_Runtime.php tests/Test_AIPS_Bench_Timing.php tests/Test_AIPS_Resilience_Service.php tests/Test_AIPS_Resilience_Improvements.php"`

**Risk/fallback:** `generation-pipeline`, bootstrap, retry timing. Optional dependencies retain current defaults; revert seams and development harness together if compatibility fails.

## Phase 3: PHPUnit end-to-end scheduling stress runner

**Outcome:** CI catches correctness and resource-growth regressions along actual scheduling/batch paths.

**Create:** `tools/bench/class-aips-bench-runner.php`, `class-aips-bench-ci-runner.php`, `class-aips-bench-verifier.php`; `tests/Test_AIPS_Bench_Scheduling.php`, `Test_AIPS_Bench_Accounting.php`, `Test_AIPS_Bench_Resource_Growth.php`.

**Interfaces:** `AIPS_Bench_Runner::run(AIPS_Bench_Scenario $scenario): array`; `AIPS_Bench_CI_Runner::execute(string $run_id, AIPS_Bench_Scenario $scenario): array`; `AIPS_Bench_Verifier::verify(string $run_id): array`. Result carries phase, per-dimension verdict, evidence class and reconciliation counts; do not expose only a Boolean.

- [ ] Test due-discovery -> deferred cron -> generation -> persisted posts/history for 20-post smoke and a 100-post burst. Execute existing callbacks with actual job records, not mocked `generate_post()`.
- [ ] Test counts immediately below/at/above the actual batch threshold; many schedules versus few schedules; paused/inactive schedules; daily cap and global disable; missed-run policy, deferred fairness and no starvation.
- [ ] Test work accounting identities and outcomes independently of callback success; injected permanent faults are expected only for selected identities. Test schedule deletion/advancement according to current once/recurring semantics.
- [ ] Measure query deltas at N/2N, choose reviewed tolerances from observed healthy behavior, and test warmed memory growth. Avoid fixed exact query counts or wall-time performance gates.
- [ ] Implement CI event advancement through the existing backend seam and explicit due timestamps. Restore singletons/options/hooks/provider and all fixtures after each test.

**Gate:** `make test-session ARGS="tests/Test_AIPS_Bench_Scheduling.php tests/Test_AIPS_Bench_Accounting.php tests/Test_AIPS_Bench_Resource_Growth.php tests/Test_AIPS_Schedule_Batch_Slice_Regression.php tests/Test_AIPS_Schedule_Timing_Drift.php tests/Test_AIPS_Scheduler_Breaker_Defer.php tests/Test_AIPS_Job_Integration.php"`

**Risk/fallback:** scheduling and persistence. Keep these tests additive; report any newly exposed production defect as a separate fix rather than weakening an assertion to green.

## Phase 4: Standalone WP-CLI controller and real cron execution

**Outcome:** A short local web-runtime load run creates actual posts, records results and safely stops.

**Create:** `tools/bench/class-aips-bench-command.php`, `class-aips-bench-local-runner.php`, development MU-loader template, `tests/Test_AIPS_Bench_Command.php`, `Test_AIPS_Bench_Local_Lifecycle.php`. Modify only the necessary WP-CLI branch of `ai-post-scheduler/ai-post-scheduler.php` to explicitly register the command when `WP_CLI` is active.

**Interfaces:** WP-CLI methods `presets`, `validate`, `run`, `status`, `stop`, `report`, `compare`, `cleanup` use standard `$args, $assoc_args`; unsupported later-stage features must return an explicit unavailable status. `AIPS_Bench_Local_Runner::execute(string $run_id, AIPS_Bench_Scenario $scenario): array` consumes Phase 1/2 contracts.

- [ ] Test command validation/dry-run causes no mutation; development environment, dedicated-site checks, no external network paths, output-directory privacy, MU-loader ownership and atomic run lease are enforced.
- [ ] Test separate-request bootstrap obtains the provider before AI services are created; expired context blocks remaining Bench jobs. Test no provider availability dependency on Meow installation.
- [ ] Implement web-cron, traffic-cron, external-cron and controlled adapters using actual configured backend semantics, monotonic deadlines, process handles and heartbeats. Detect web SAPI from generation events.
- [ ] Test portable process argument handling including spaces, stopped/missing child handles, parent death and stale lease. Never assume a state file proves a live process.
- [ ] Implement finite lifecycle, status/stop, terminal/JSON results and cleanup; current phase may report later traffic/recovery coverage unavailable rather than pass it.
- [ ] Run a 20-post local scenario on isolated XAMPP; verify generated outputs, actual cron/backend/SAPI, no external calls, stop and cleanup. Record environment and artifact paths.

**Gate:** `make test-session ARGS="tests/Test_AIPS_Bench_Command.php tests/Test_AIPS_Bench_Local_Lifecycle.php tests/Test_AIPS_Bench_Runtime.php tests/Test_AIPS_Cron_Backend.php tests/Test_AIPS_Cron_Backend_Call_Sites.php"`; plus the independent local 20-post run. PHPUnit alone cannot satisfy this phase.

**Risk/fallback:** bootstrap, subprocess lifecycle, local data. Disable explicit Bench activation and remove only its owned MU loader after quiescence; retain failed run artifacts.

## Phase 5: Workload paths, incidents, overlap and recovery

**Outcome:** The same system tests author/topic, bulk and mixed workloads, including interruption and retries.

**Create:** path adapters beneath `tools/bench/paths/`, recovery fixtures; `tests/Test_AIPS_Bench_Workload_Paths.php`, `Test_AIPS_Bench_Recovery.php`, `Test_AIPS_Bench_Concurrency.php`.

**Interfaces:** Each adapter implements `seed(string $run_id, array $workload): array`, `schedule(string $run_id, array $identities): void`, `reconcile(string $run_id): array`; scheduling delegates to the actual path's entrypoint verified in Phase 0. Fault checkpoints identify persisted phase boundaries without replacing production behavior.

- [ ] Test template schedules, author topics/posts, manual bulk and weighted mixed workloads with real output/source mappings and per-path totals.
- [ ] Test timeout/429/503/malformed output, five-minute outage, circuit half-open, rate/daily cap deferral, component-only failure and retry amplification across provider/job layers.
- [ ] Test overlapping due scans and atomic claims with independent connections/processes, stale-claim recovery and bounded cursor progression.
- [ ] Test stop/restart at all recovery boundaries from the design, especially post-save-before-progress. The verifier must fail a duplicated side effect; add a separately scoped production idempotency fix only after review.
- [ ] Perform actual local owned-child termination/restart. Clearly label cooperative web checkpoints and unsupported shared-web hard-kill coverage.

**Gate:** `make test-session ARGS="tests/Test_AIPS_Bench_Workload_Paths.php tests/Test_AIPS_Bench_Recovery.php tests/Test_AIPS_Bench_Concurrency.php tests/Test_AIPS_Schedule_Batch_Resume_Service.php tests/Test_AIPS_Schedule_Catchup_Service.php tests/Test_AIPS_Bulk_Generator_Service.php tests/Test_AIPS_Job_Manager.php"`; plus local incident and overlap/crash runs with reconciled artifacts.

**Risk/fallback:** background jobs, generation pipeline and potentially exposed production bugs. Preserve failing fixtures/evidence; never claim an expected crash excuses lost work.

## Phase 6: Competing WordPress traffic and resource observers

**Outcome:** Bench measures whether normal WordPress requests degrade under real web-background generation.

**Create:** `tools/bench/class-aips-bench-traffic-driver.php`, `class-aips-bench-observer.php`, platform collectors under `tools/bench/collectors/`; `tests/Test_AIPS_Bench_Traffic.php`, `Test_AIPS_Bench_Metrics.php`.

**Interfaces:** `AIPS_Bench_Traffic_Driver::run(array $traffic, string $run_id, int $duration_seconds): array`; `AIPS_Bench_Observer::record(array $event): void`, `sample(string $run_id): array`. Traffic runs independently of the controller/generation process and writes bounded append-only events.

- [ ] Test independent open arrival scheduling, max concurrency, timeouts, delayed/dropped arrivals, expected body/status checks, authenticated-route redirects and route weights.
- [ ] Test route/phase quantiles and minimum samples using known timing vectors; missing CPU/admin/cache evidence stays null/unavailable. Verify latency including dispatch lag and network-only duration separately.
- [ ] Implement seeded warmup/baseline/load/drain/cooldown with the same traffic; verified cached/uncached profiles and ephemeral local admin session handling.
- [ ] Implement low-overhead per-request provider/job/post correlation, query deltas and process memory; platform metrics are optional. No default global query recording or prompt retention.
- [ ] Run identical local idle/load traffic on XAMPP in web-cron mode; validate achieved arrival rate and measured execution SAPI. Compare observer overhead using three repeats with observation on/off.

**Gate:** `make test-session ARGS="tests/Test_AIPS_Bench_Traffic.php tests/Test_AIPS_Bench_Metrics.php tests/Test_AIPS_Bench_Local_Lifecycle.php"`; plus local HTTP load artifacts with adequate samples and a documented overhead result.

**Risk/fallback:** measurement validity, authentication and instrumentation overhead. Fail or mark inconclusive when delivery/samples are inadequate; disable intrusive collectors without inventing substitute measurements.

## Phase 7: Scorecards, comparison, ramp and soak

**Outcome:** Operators can identify bottlenecks, compare compatible runs and find a qualified capacity envelope.

**Create:** `tools/bench/class-aips-bench-report.php`, static HTML report assets, remaining preset JSON files; `tests/Test_AIPS_Bench_Report.php`, `Test_AIPS_Bench_Thresholds.php`, `Test_AIPS_Bench_Presets.php`.

**Interfaces:** `AIPS_Bench_Report::render(string $run_id, string $format): string`, `compare(string $baseline_id, string $candidate_id): array`. Summary schema contains per-dimension verdict/reason/evidence availability, phase metrics, work accounting, limits and environment comparability.

- [ ] Test pass/fail/inconclusive/aborted/unsupported aggregation, threshold boundaries, short baselines, missing samples, expected faults and cleanup-error exit-code precedence.
- [ ] Test JSON/CSV/HTML exports, escaped untrusted strings, secret redaction and offline HTML with no external scripts. Charts correlate latency, backlog, generation rate, retries and breaker state over phases.
- [ ] Test rejection/labeling of incompatible comparison runs and reporting median/spread across at least three compatible repeats.
- [ ] Add the design's full catalog; test exact offered totals, boundary timing and finite stop conditions. Ramp requires three steady windows and records inherited backlog or resets to an equivalent initial state.
- [ ] Run daily-500 and 24-hour soak for real elapsed time, burst, many-schedules, heavy components, incident and ramp. They may fail capacity gates; the deliverable is a truthful measured result, not predetermined performance success.

**Gate:** `make test-session ARGS="tests/Test_AIPS_Bench_Report.php tests/Test_AIPS_Bench_Thresholds.php tests/Test_AIPS_Bench_Presets.php tests/Test_AIPS_Bench_Accounting.php"`; inspect rendered HTML locally and preserve all required live-run results. Do not substitute accelerated time for long-run acceptance.

**Risk/fallback:** misleading conclusions. Reports state coverage, duration, cache/backend/SAPI and sample limits prominently; unmatched comparisons remain exploratory.

## Phase 8: HTTP realism, CI delivery and operator documentation

**Outcome:** The complete suite is usable in CI and locally, with optional transport realism and verified cleanup.

**Create:** optional mock HTTP service and transport under `tools/bench/http/`; `tests/Test_AIPS_Bench_HTTP_Transport.php`, `Test_AIPS_Bench_Cleanup.php`; `docs/AIPS_BENCH.md`. Modify `.github/workflows/phpunit-tests.yml` or add a dedicated Bench workflow only after reviewing existing job overlap; update `TESTING.md` with the supported Bench test invocation and evidence limits.

- [ ] Test actual local HTTP response delays, malformed payloads, timeout/connection errors and retry classification. Mock server runs outside the measured PHP pool; record its host/resource placement and verify shutdown ownership.
- [ ] Audit cleanup for active workers, crash-journal recovery, all path relations, generated media, exact owned event args, settings conflicts, foreign loader preservation and idempotency. Test dry-run output lists every deletion candidate.
- [ ] Wire PR fast checks, nightly/manual extended checks, artifact upload on failure and finite CI timeouts. Keep tests within existing WP harness, exclude support files from discovery and avoid running Bench tests twice through overlapping suite entries.
- [ ] Document complete XAMPP setup, CLI registration, explicit development MU activation, preflight, dry-run, scenario editing, run/status/stop/report/compare/cleanup commands and troubleshooting. No Docker requirement for local live Bench.
- [ ] Run all new Bench test files in one `make test-session ARGS="..."` invocation, plus existing touched-code tests; expand the explicit file list at execution time. Run the full repository suite only when required for authorized PR delivery or requested by the user.
- [ ] Re-run a short local web-cron scenario, HTTP-mock scenario, cancellation and failed-run cleanup. Verify no owned subprocess/server remains and unrelated site data/settings are unchanged. Keep reports and remove scratch files.

**Gate:** Focused batch `make test-session ARGS="tests/Test_AIPS_Bench_HTTP_Transport.php tests/Test_AIPS_Bench_Cleanup.php tests/Test_AIPS_Bench_Command.php tests/Test_AIPS_Bench_Runtime.php"`, consolidated final Bench batch, PHP/JSON checks and live operator walkthrough. Long-run evidence from Phase 7 remains required.

**Risk/fallback:** CI cost, cleanup and optional networking. Default transport remains in-process; unsupported HTTP environments cannot claim transport coverage. Reverting Bench leaves the existing application defaults intact.

## Acceptance and evidence matrix

| Requirement | Implementation owner | Required evidence |
|---|---|---|
| Configurable posts/templates/schedules/authors/topics and finite seeds | 1, 5, 7 | Schema tests, effective scenarios and exact arrival accounting. |
| Real scheduling, batching and persistence | 3, 4, 5 | PHPUnit integration plus observed local backend/SAPI and persisted output. |
| Mock latency, failure selection and retries | 2, 5, 8 | Real resilience tests, local delayed calls, incident timeline and HTTP transport results. |
| Correctness under overlap/crash/resume | 3, 5 | Independent claim test, real owned-process interruption and persisted-state reconciliation. |
| Website responsiveness during generation | 6 | Concurrent valid HTTP traffic, idle/load per-route distributions and traffic-delivery accounting. |
| 500/day and 100/15-minute workloads | 7 | Actual-duration daily run and one-hour burst report; no simulated capacity inference. |
| Resource and scalability regressions in CI | 3, 8 | Passing PR/extended jobs and query/memory-growth artifacts. |
| Ramp/soak and component-heavy behavior | 5, 7 | Environment-qualified live reports and finite stop reasons. |
| Useful output and comparison | 7 | Terminal/JSON/CSV outputs, inspected HTML and compatible three-repeat comparison. |
| No real API calls or unrelated mutation | 1, 2, 4, 8 | Fail-closed tests, outbound guard, ownership sentinels and cleanup audit. |
| Portable local operation and complete usage | 4, 8 | XAMPP walkthrough, portable subprocess evidence and documented Linux support limits. |
| Honest missing/unsupported evidence | All | No overall pass with missing mandatory coverage; unsupported metrics remain unavailable. |

## Completion and review handoff

Before declaring implementation complete, reconcile this matrix against actual files, test output, live artifacts, process state and site state. Report product defects discovered by Bench separately from harness defects and environment limitations. No benchmark result can promise capacity for a different host, plugin mix, cache configuration or real AI provider.

This plan is complete as a planning artifact, not as software. The next action is design review. Implementation starts only after the user authorizes it; no execution-method decision is required to review these documents.

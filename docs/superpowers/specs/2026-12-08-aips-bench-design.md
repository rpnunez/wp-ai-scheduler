# AIPS Bench design

Date: 2026-12-08. Status: approved by the user; phased implementation authorized and tracked in the root HANDOFF.md.

## Purpose and decisions

AIPS Bench measures whether the real AIPS scheduling system completes a configurable workload correctly while WordPress remains usable. It provides a PHPUnit stress suite for CI and a standalone `wp aips bench` command for realistic local load testing. The user accepted the recommended defaults from all 16 discovery questions; the numerical defaults below are initial engineering choices, not measured AIPS capacity claims.

Success has three independent dimensions: work correctness, sustainable generation throughput, and website responsiveness. A run can pass correctness and fail responsiveness. Results must never collapse these into an unexplained single score.

100 posts every 15 minutes means 400 posts/hour and 9,600/day. 500/day means approximately 20.83/hour, or one arrival every 172.8 seconds. Neither number alone establishes feasibility: components per post, provider latency, retry amplification, cron cadence, PHP workers, database size, and competing traffic determine capacity.

Deliverables:

- Shared, versioned JSON scenarios with presets and validated CLI overrides.
- Provider-boundary mocking with realistic delays, repeatable failures, real post persistence, and no real AI expenditure.
- Deterministic PHPUnit integration stress coverage using the WordPress test database.
- Live WP-CLI orchestration of actual cron/background execution and independent HTTP traffic.
- Recovery, concurrency, fairness, and data-integrity checks.
- Terminal scorecards, machine-readable results, HTML timelines, and comparable-run analysis.
- Explicit run ownership, stopping, inspection, and scoped cleanup.

## Current architecture and integration points

Verified in the current checkout during planning:

| Existing component | Bench relationship |
|---|---|
| `includes/class-aips-scheduler.php` | Public scheduling facade; delegates processing and manual execution. |
| `includes/class-aips-schedule-generation-service.php` | Due discovery, deferred dispatch, locks, large-batch processing, slice execution, missed-run sweep. Current due-fetch default is 25 and stagger default is 30 seconds through filters. Preserve and record these settings. |
| `includes/class-aips-batch-queue-service.php` | Existing large-batch threshold, slice configuration and spread window. Test threshold boundaries and actual configured behavior. |
| `includes/job/class-aips-job-manager.php` | Persistent job dispatch, atomic claims, ticks, pause/resume, retries and recovery scheduling. |
| `includes/class-aips-schedule-batch-resume-service.php` | Resumes persisted schedule cursors; verify recovery through this path. |
| `includes/class-aips-cron-registry.php`, `class-aips-cron-manager.php` | Registered hooks and cron primitives, including scheduled posts, author topics and author posts. |
| `includes/interface-aips-cron-backend-interface.php` and backend resolver | WP-Cron and Action Scheduler variants must be recorded and tested separately when available. |
| `includes/interface-aips-ai-provider-interface.php` | Low-level text, JSON, image and embedding boundary; the preferred mock seam. |
| `includes/class-aips-ai-service.php` | Constructor already accepts a provider. Keep real service normalization, logging and resilience. |
| `includes/class-aips-ai-provider-factory.php` | Fixed production registry and per-request cache. Independent cron requests need a narrowly scoped provider resolution seam; replacing a CLI object alone is insufficient. |
| `includes/class-aips-resilience-service.php` | Retry, rate limiting and circuit breaking; direct `sleep()` and `time()` calls require small injectable timing seams for deterministic tests. |
| `includes/class-aips-stress-test-service.php` | Existing provider/pipeline diagnostics, including a three-post bulk case; retain its separate purpose. |
| `bin/benchmark.php` | Existing bootstrap/query/memory benchmark; does not establish scheduled-load capacity. Keep historical results distinct. |
| `tests/`, `tests/support/`, `phpunit.xml`, `TESTING.md` | Extend the existing WordPress PHPUnit harness and state-reset conventions. |

Paths in this table are relative to `ai-post-scheduler/`. No schema migration, admin screen, AJAX benchmark controller, public benchmark endpoint, or new production queue is proposed. Recheck open PR overlap before implementation.

## Approaches considered

1. A PHPUnit-only generator loop is inexpensive but misses independent requests, actual cron dispatch, PHP web-worker contention and realistic time. Retain this style only for small isolated checks.
2. An external black-box load generator alone measures website symptoms but gives weak control over AI failures and poor attribution of lost work. Use external traffic as one observer, not the entire system.
3. **Selected: a shared scenario engine with two runners.** PHPUnit uses production services, real test-database records, a deterministic provider and controlled timing. WP-CLI orchestrates real background execution, blocking provider delays, persistent run state and concurrent HTTP probes. Both share workload definitions and correctness checks; evidence labels distinguish their conclusions.

## Architecture and package boundaries

Production seams stay under `includes/`; Bench itself lives in `tools/bench/`, excluded from ordinary runtime bootstrap and loaded explicitly by a small WP-CLI registration branch. Composer remains primary autoloading; explicitly load development Bench classes from its bootstrap rather than silently adding them to normal request class loading.

Proposed focused modules:

| Module | Responsibility |
|---|---|
| `AIPS_Bench_Scenario` | Schema validation, defaults, effective configuration, preset resolution and hash. |
| `AIPS_Bench_Run_Store` | Run manifest, phase transitions, append-only artifacts and bounded event storage. |
| `AIPS_Bench_Fixture_Manager` | Create schedules/templates/authors/topics/posts through existing services/repositories, record ownership and clean up owned relations. |
| `AIPS_Bench_Provider` | Implements the existing provider interface; typed fixtures, latency and failure decisions. |
| `AIPS_Bench_Runtime` | Validates the active run, installs scoped provider/observer bindings in each background request, fails closed. |
| `AIPS_Bench_Runner` | Common lifecycle and stop decisions; delegates execution to a runner adapter. |
| `AIPS_Bench_CI_Runner` | Controlled due ticks and fake timing; no operating-system load claims. |
| `AIPS_Bench_Local_Runner` | Independent processes, cron triggering, web-runtime evidence and watchdog. |
| `AIPS_Bench_Traffic_Driver` | Independent arrival schedule, bounded HTTP concurrency, request outcomes and timing. |
| `AIPS_Bench_Observer` | Job/schedule/provider/post events and resource samples with correlation IDs. |
| `AIPS_Bench_Verifier` | Reconciles intended work with persisted state and classifies invariants. |
| `AIPS_Bench_Report` | Terminal/JSON/CSV/HTML output and baseline comparison. |
| `AIPS_Bench_Command` | WP-CLI parsing, preflight, lifecycle commands and exit codes. |

Do not build all abstractions before a working slice. The implementation plan introduces each module with an executable scenario.

### Preserve the production execution path

Live flow: seed actual entities -> real scheduled due time -> configured cron backend -> real job/batch handlers -> real generation contexts/prompt builders -> real AI service/resilience -> Bench provider -> real post creation/history -> independent reconciliation.

The benchmark must not bypass batch windows, locks, quotas, generation limits or rate limiting to produce a better number. Record effective settings; explicitly requested tuning runs form a separate experiment series. A disabled generation setting or reached cap is a reported constraint, never a silent success.

### Timing

Use `AIPS_DateTime` for application timestamps. Introduce a minimal clock/sleeper dependency only where direct timing prevents deterministic resilience tests, retaining current production defaults. CI's fake sleeper advances that clock; it does not remove retry/backoff decisions. Capture measured durations with a monotonic timer separately from application time.

Do not claim that replacing one clock advances all WordPress cron, SQL timestamps or third-party backends. CI explicitly controls due timestamps at runner boundaries and labels clock coverage. Any unadapted timing path is tested with bounded real time or marked unsupported, never assumed simulated. Fake time never enters realistic local runs.

## Scenario contract

JSON is the initial format, avoiding a YAML dependency. Precedence is built-in defaults < preset < scenario file < explicit CLI overrides. Reject unknown fields, unsupported combinations, negative quantities, invalid probabilities, excessive concurrency, arithmetic overflow and unbounded runs. Emit the fully resolved configuration before execution.

Example design contract (proposed command and fields, not available yet):

```json
{
  "schema_version": 1,
  "name": "burst-100-per-15m",
  "seed": 74291,
  "runner": "local",
  "workload": {
    "path": "template_schedule",
    "templates": 10,
    "schedules": 10,
    "posts_per_schedule": 10,
    "arrival": {"mode": "burst", "every_seconds": 900, "bursts": 4},
    "post_profile": "standard",
    "post_status": "private"
  },
  "execution": {
    "mode": "web_cron",
    "backend": "site_default",
    "cron_tick_seconds": 60,
    "max_trigger_processes": 1,
    "preserve_site_limits": true
  },
  "ai": {
    "transport": "in_process",
    "latency": {"distribution": "weighted", "fast_ms": [500, 2000], "slow_ms": [8000, 15000], "slow_probability": 0.05},
    "failures": {"transient_probability": 0.05, "permanent_probability": 0.01},
    "incidents": []
  },
  "traffic": {
    "requests_per_second": 2,
    "max_in_flight": 8,
    "timeout_seconds": 10,
    "routes": "default_mix",
    "cache_profile": "uncached_verified"
  },
  "measurement": {"warmup_seconds": 30, "baseline_seconds": 120, "cooldown_seconds": 60, "sample_seconds": 5},
  "limits": {"arrival_seconds": 3600, "drain_seconds": 900, "max_posts": 400, "max_total_seconds": 7200},
  "thresholds": {"frontend_p95_ms": 2000, "admin_p95_ms": 3000, "max_p95_ratio": 2.0, "http_error_fraction": 0.01},
  "cleanup": {"on_success": "delete_owned_data", "on_failure": "retain"}
}
```

Burst schedule count multiplied by quantity defines posts per burst. `bursts: 4` emits at elapsed 0, 900, 1800 and 2700 seconds, then stops arrivals; there is no fifth arrival at 3600. `max_posts` caps logical work, not provider attempts. Retry attempts have a separate finite ceiling derived from the effective retry policy and an emergency scenario cap.

Each arrival has an identity `(run_id, source_entity_id, scheduled_slot, item_index)`. Scenario seed, identity, component and attempt determine fixture/failure choices without depending on worker completion order. Different worker schedules can still yield different real circuit-breaker histories; record this rather than promising bit-for-bit concurrent reproducibility.

Additional configurable dimensions: author/topic counts and path mix; active/inactive schedule ratio; article words; metadata/terms; content images; custom fields; existing site-data size; recurrence staggering; daily generation caps; cron outages; batch boundaries; component enablement; traffic rate/route weights; latency per component; permanent/transient failure rules; retained artifacts and sampling. Mixed paths must have weights summing to one and explicit per-path target totals.

## Initial workload catalog

| Preset | Workload | Main question |
|---|---|---|
| `ci-smoke` | 20 posts, 4 schedules, 2 templates | Basic end-to-end accounting and isolation. |
| `daily-500` | 500 arrivals evenly distributed over a real 24 hours | Sustained target and growing database behavior. |
| `burst-100-per-15m` | 10 schedules x 10 posts, four bursts over one hour | Repeated burst recovery while traffic continues. |
| `many-schedules` | 500 schedules x 1 post, compared with 5 x 100 | Due-discovery/stagger overhead and fairness at equal volume. |
| `backlog-recovery` | 500 eligible overdue work items after a 30-minute cron outage | Missed-run policy, bounded catch-up and drain time. |
| `component-heavy` | 100 posts with 2,000-word bodies, terms/meta, excerpt, local images and internal links | Pipeline/database/file-system overhead beyond basic content. |
| `provider-incident` | 200 posts, 5% transient failures, 1% permanent failures, one five-minute outage | Circuit breaking, bounded retries and recovery. |
| `overlap-and-crash` | 100 posts, controlled overlapping ticks and worker termination checkpoints | Claim safety, cursors, duplicate/lost work. |
| `ramp-capacity` | 15-minute steps at 25/50/100/200 requested posts per 15 minutes | Sustainable capacity envelope and first failing step. |
| `soak` | 24 hours at configurable rate, initially 500/day | Accumulating backlog, state growth and long-running degradation. |

CI analogues use reduced counts or controlled timestamps; never label a compressed 24-hour scenario as a measured 24-hour capacity run. Local default ceiling is 10,000 logical posts and 24 hours; overrides require explicit finite values and preflight disk/budget estimates. These are guard defaults, not promised capacity.

Ramp results identify a bracket, not an exact maximum. Start each comparison step from a recorded equivalent baseline or report inherited backlog. Require at least three passing windows after warmup before calling a rate sustainable; report duration and uncertainty. A soak result carries more evidence than a short ramp.

## AI simulation and failure injection

Mock only external AI behavior. Keep prompt assembly, response parsing, resilience, history, database writes, terms, post hooks and selected local media processing real.

- Fixtures return component-appropriate text/JSON, local image URLs and deterministic embedding vectors of the configured dimension. Do not return identical raw text for every operation or parse prompts with fragile keyword matching. Propagate stable operation/context metadata at the provider boundary if needed.
- Default latency is 95% uniformly 0.5–2 seconds and 5% 8–15 seconds per AI call. Record the actual calls/post and service time/post; offer measured-latency profiles later. A slow fixture holds the executing PHP worker and therefore models blocking occupancy, not provider quality.
- Fault choices are mutually exclusive per attempt. Permanent work-item faults remain permanent across retries. Transient rules can specify success on attempt N. Incident rules use live elapsed time locally and controlled time in CI.
- Support canonical 429, timeout, 500/503, permanent authorization/validation failure, malformed JSON, empty output and one-component failure. Route errors through the existing provider error classification and real resilience layer.
- Retry-after behavior is tested only to the extent the current provider/service contract carries it; any missing transport semantics require an explicit seam and test, not a fictitious assertion.
- A later optional local HTTP mock transport tests real HTTP timeouts, connection failures and payload transfer. Its server uses separate execution capacity from the measured PHP web pool. In-process delays cannot prove HTTP transport behavior.
- Record failure decisions before invocation and outcomes afterward. Count provider attempts, post attempts and job retries separately to expose compounded retries.

## Runners and evidence classes

### PHPUnit CI

Use `WP_UnitTestCase`, existing test bootstrap and real `wp_tests` repositories. The primary suite injects the provider rather than mocking `generate_post()` or replacing the scheduler. Smaller component tests may mock collaborators, but cannot stand in for stress integration coverage.

Fast checks run on each PR, targeting at most five minutes for the additional Bench job after dependency/environment setup. Extended checks run manually and nightly with a 20-minute budget, larger fixture counts and a real multi-process local database test where available. Initial query budgets are captured and reviewed at implementation time; they are not guessed from this design.

Assertions: unique output for logical work identities; expected terminal outcomes; no lost work; bounded provider/job attempts; correct cursor progression; no pending owned cron events after cleanup; unchanged unrelated records/options; repeatable failure selection; sensible due-fetch and query growth; no retained run state between tests. Compare query counts at N and 2N with documented allowances; avoid brittle exact counts across WordPress versions. Memory growth is sampled after warmup and bounded conservatively, with raw data retained.

CI does not gate on subsecond absolute timings, real CPU saturation or frontend p95 on shared runners. Deterministic tests of simulated overlap are distinct from actual simultaneous-claim tests using independent connections/processes.

### Local WP-CLI

First target: Windows/XAMPP with PHP 8.2+ and compatible MariaDB, using an existing isolated local WordPress site. Also support Linux; Docker is optional for live testing. The repository's Docker-based PHPUnit protocol remains unchanged.

Modes:

1. `web_cron` (default capacity mode): the CLI controller triggers the site's actual cron HTTP entrypoint on a cadence and observes the configured backend. Generation executes in the web SAPI. Record actual execution SAPI and backend; if generation runs only in CLI, the website-capacity claim is unavailable.
2. `traffic_cron`: normal frontend arrivals trigger WP-Cron, preserving real WordPress cron locking. Low-traffic and absent-traffic periods test schedule lateness. Do not also run a hidden forced ticker.
3. `external_cron`: a controlled independent CLI runner executes the existing backend's due work. Useful for sites using external cron; report its process budget separately from web workers.
4. `controlled`: explicit bounded ticks for reproducible diagnosis; report as diagnostic throughput, not web-worker capacity.

Do not introduce a new generation HTTP endpoint. Cron-request locks and Action Scheduler semantics remain intact. `max_trigger_processes` bounds the controller's concurrency; it does not promise AIPS parallelism or modify server worker limits. A cron backend unable to run in the requested mode causes a clear preflight rejection.

The controller, HTTP traffic driver and generation must operate independently. Launch child PHP processes with portable argument arrays/process APIs, never shell-built command strings; do not require `pcntl` or POSIX signals on Windows. Detect process-launch limitations during preflight. A parent heartbeat and run lease make abandoned runs fail closed. Track only owned process handles/PIDs; never terminate arbitrary web-server or database processes.

### Cross-request mock activation

CLI injection alone does not reach WP-Cron or Action Scheduler requests. Use an explicitly installed development-only MU loader pointing to `tools/bench/bootstrap.php`, activated by a site-specific local config constant and an active leased run. The command can prepare/remove this loader; record its prior existence and never overwrite a foreign loader.

The loader reads a non-autoloaded run manifest, validates site/blog identity, environment type, expiry and ownership, then installs the scoped provider-resolution seam before AIPS creates services. Keep Bench out of the production provider dropdown. One active run per site/blog by atomic lease acquisition. Default requirement: a dedicated development/local site with no unrelated runnable AIPS work; reject otherwise. Mixed workload means Bench-owned paths, not interception of existing production schedules.

Expired/missing/invalid Bench context must never fall back to a real provider for remaining Bench work. Mark benchmark-owned jobs as blocked, retain evidence and require recovery or cleanup. A development-site outbound guard rejects non-allowlisted HTTP destinations while a run is active; preflight also verifies the selected paths do not use direct SDK networking outside that guard. Local fixtures, site loopback and explicitly named mock services are allowed. Unsupported network paths fail preflight.

The strict site isolation avoids global breaker/rate-limit state and setting overrides contaminating unrelated work. Snapshot effective settings and pre-existing cron state; record any explicitly authorized experiment setting changes and restore only values still equal to Bench's last write, reporting conflicts rather than overwriting intervening changes.

## Website traffic and measurements

Run phases: preflight -> seed -> warmup -> idle generation baseline -> load arrivals -> drain -> cooldown -> verify -> report -> cleanup. Baseline occurs after fixtures are seeded so baseline and load have the same initial database size. Record growth during load; optionally run a second post-load idle baseline. No baseline traffic triggers Bench arrivals before the scheduled load start.

Default offered traffic is 2 requests/second, max 8 in flight, 10-second timeout. Initial mix is homepage 30%, representative post 30%, search 20%, REST read 10%, authenticated admin list 10%. Admin credentials use an ephemeral local session and are never written to artifacts. Without configured admin access, mark admin coverage unavailable and renormalize the requested mix explicitly; do not report an admin pass.

Traffic uses an open arrival model: do not wait for one response before scheduling the next arrival. Record offered/sent/completed/failed/dropped requests, dispatch lag and in-flight count. Concurrency saturation and dropped arrivals fail traffic delivery criteria rather than quietly reducing load. Latency includes dispatch delay as well as network duration; report both to avoid hiding overload.

Cache profiles are explicit. A query string alone does not prove cache bypass. Verify cache headers or server instrumentation; otherwise label cache status unknown. Cached and verified uncached runs are separate experiments. Probe actual responses and expected status/content markers, so a fast error/login redirect is not counted as a successful page.

Collect p50/p95/p99, throughput and error fractions by route class and phase. Five-second resource samples include backlog depth/oldest age, running/deferred jobs, completed posts, calls, retries, breaker state, PHP process peak memory and query-count deltas. No global `SAVEQUERIES` by default: it can distort memory and timing. Query timing and slow-query diagnostics are opt-in, identified as instrumented runs. Server CPU/RAM, database connections/locks, worker utilization and disk metrics are optional collectors; unsupported metrics are null with a reason, never zero.

Observers batch/stream output, bound in-memory buffers and avoid storing complete prompts or sensitive SQL. Compare observer-on/off overhead on a representative scenario; target less than 5% median throughput overhead on calibrated local hardware. Flag intrusive observation rather than treating that target as universally guaranteed.

## Correctness and performance verdicts

Maintain a work ledger separate from scheduler progress. Reconcile planned, not-yet-admitted, admitted, queued, running, deferred, succeeded, permanently failed, cancelled and unaccounted identities. Each admitted identity occupies one current state; successful persisted output is reconciled independently of callbacks. At a complete drained run, unaccounted and duplicate outputs must both be zero. Distinguish target-not-reached because admission stopped from lost admitted work.

Check quantities, source mappings, template/author coverage, next-run policy, partial component state and history consistency. An injected permanent failure counts as an expected failure only when the scenario's rule selected that identity; unrelated failures remain unexpected. Retry exhaustion has its own outcome.

Initial local pass limits, all configurable:

| Dimension | Gate |
|---|---|
| Correctness | Zero duplicate/lost/unaccounted admitted items and zero unexpected permanent failures. |
| Website | Frontend p95 <= 2s; admin p95 <= 3s; each route-class p95 <= 2x its idle baseline; HTTP error fraction < 1%. |
| Traffic delivery | Zero unreported dropped arrivals; default gate requires zero dropped arrivals. |
| Scheduling | p95 first-attempt lateness <= 120s; report dispatch-policy-induced lateness separately, but do not subtract it from the verdict. |
| Drain | All finite admitted work reaches its expected terminal state within the configured 15-minute drain allowance. |
| Sustainability | No rising backlog/oldest-age trend across at least three steady windows; completed successful work meets successful offered demand within the declared tolerance (default 5%). |
| Retry safety | Attempts stay within effective per-layer policies and scenario emergency ceiling; no hot retry loop. |

At least 100 valid requests per route/phase are required to gate p95; p99 is descriptive below 1,000. Too few samples yields inconclusive for that metric. A bad baseline is reported before load, not normalized into a healthy result. Small absolute baselines can make ratios sensitive; both the ratio and absolute gate remain visible.

Verdicts are `pass`, `fail`, `inconclusive`, `aborted` and `unsupported`, with individual dimensions. Overall pass requires all mandatory dimensions to have valid passing evidence. Safety aborts are never passes. Intentionally crashing a worker is a scenario event; a recovered run can pass only after reconciliation proves its expected outcomes.

Approximate service occupancy: requested posts/second x mean blocking service seconds/post estimates concurrent generation occupancy before queue overhead. For 400/hour and 12 seconds/post, that is about 1.33 occupied workers on average. This illustrative calculation is not a capacity prediction and excludes retry bursts and other WordPress work.

## Recovery matrix

Test transient provider error then success; permanent error without endless retry; five-minute outage and half-open recovery; quota deferral and later resumption; overlapping due discovery; simultaneous claims; interruption before claim, after claim, after one component, after post save but before cursor update, and between slices; stale lease; parent-controller death; low/no traffic; and cancellation during a blocking call.

Do not assume exactly-once side effects already exist. In particular, post-save-before-progress failure may expose an actual production idempotency gap. Keep that result failing with evidence and propose a separate production fix; do not insert Bench-only deduplication into generation. On Windows, use cooperative checkpoints or terminate only a dedicated CLI child for hard-kill tests; killing a shared Apache/PHP process is unsupported. Web-process hard-crash coverage is inconclusive until an isolated harness can prove it safely.

## Run lifecycle, artifacts and cleanup

Commands proposed:

```text
wp aips bench presets
wp aips bench validate --scenario=path/to/scenario.json
wp aips bench run --preset=burst-100-per-15m --dry-run
wp aips bench run --scenario=path/to/scenario.json --seed=74291
wp aips bench status <run-id>
wp aips bench stop <run-id>
wp aips bench report <run-id> --format=html
wp aips bench compare <baseline-run-id> <candidate-run-id>
wp aips bench cleanup <run-id> --dry-run
wp aips bench cleanup <run-id>
```

Run directory: repository `.artifacts/aips-bench/<run-id>/`, outside the web document root where possible. Refuse public unprotected destinations. Artifacts: `manifest.json`, `effective-scenario.json`, `events.ndjson`, `metrics.csv`, `work-ledger.ndjson`, `summary.json`, `report.html`, `cleanup.json`. Manifest includes schema/report version, code commit/dirty status, scenario/fixture hashes, seed, site/blog fingerprint, WP/PHP/DB versions, execution SAPI/backend, theme/plugins, cache/opcache/debug settings, environment limits, actual phases and collector availability. Redact secrets/cookies/tokens and private content.

Use a UUID run ID and repository/service boundaries for persistent fixtures. Ownership must survive a crash between object creation and manifest update: insert with ownership metadata where supported; otherwise use a pre-recorded creation intent and deterministic Bench-only key, followed by reconciliation. For tables without metadata, use namespaced identifiers plus the run's mapping; never infer ownership from a generic name prefix alone.

Stop ceases new arrivals and disables fixture schedules, then drains for the bounded grace interval or cancels owned jobs. Remove only cron events whose exact arguments/ownership belong to the run; do not unschedule a shared recurring hook. Running calls may finish; wait for owned workers to quiesce before deleting data. If they cannot be confirmed stopped, retain the lease guard and report cleanup incomplete.

Cleanup defaults to delete owned entities on success and retain failed/aborted fixtures for diagnosis. Always retain reports. Delete related mappings, histories, generated attachments and Bench-owned pending events in dependency order using existing repositories/services. Restore configuration with conflict detection, remove only the loader Bench created, release lease last, and verify unrelated sentinel records. Cleanup is resumable and idempotent. `cleanup --dry-run` lists exact counts/IDs before any deletion.

Stop limits include total duration, admitted posts, provider attempts, artifact/disk budget, process memory where measurable and website slowdown. Default emergency stop: >5% HTTP errors or frontend p95 >5s in two consecutive valid 30-second windows; still report any earlier normal-threshold breach. Optional CPU/memory emergency limits apply only when collectors exist. All outcomes include stopping reason and unreconciled work.

CLI exit codes: 0 pass; 1 verified benchmark failure; 2 invalid configuration/preflight failure; 3 aborted/inconclusive/unsupported required coverage; 4 infrastructure or incomplete-cleanup failure. More severe infrastructure/cleanup status takes precedence; detailed dimensions remain in JSON.

Comparison requires matching schema/fixture/scenario hashes except explicitly declared experimental dimensions, matching relevant environment/backend/cache settings, traffic delivery, and adequate samples. Repeat at least three times, report median and spread; unmatched runs are exploratory, not regression gates. No production AI cost claims arise from mocked runs.

## Scope and delivery boundaries

The first usable milestone is a deterministic scheduled-post CI test plus a short local web-cron run producing terminal/JSON results and safe cleanup. The full initiative includes author/topic and bulk paths, incidents/recovery, website probes, HTML/CSV comparison, ramp/soak, and optional HTTP transport realism. Later phases are not optional substitutes for the requested complete system; they make the implementation reviewable.

No implementation, tests, Docker stack, benchmark processes, site mutation or real provider calls were performed for this design. Numerical performance thresholds require calibration when implemented. The companion plan assigns verification and delivery gates to each phase.

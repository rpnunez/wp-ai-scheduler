# AIPS Bench

AIPS Bench is an opt-in development harness for exercising the scheduling and generation pipeline with deterministic AI fixtures. It has two execution surfaces:

- PHPUnit stress tests run inside the existing WordPress test harness and use the real scheduler, repositories, queues, retry service, and persistence paths.
- `wp aips bench` runs a finite workload against a dedicated local WordPress site. Its provider is mocked, but generation still crosses the configured WordPress cron and web request boundary.

Bench never activates on a normal site. Local execution requires `WP_ENVIRONMENT_TYPE=local` or `development`, `AIPS_BENCH_ENABLED=true`, a loopback site URL, and an artifact directory outside the document root. It takes an exclusive option lease and refuses to start when unrelated AIPS schedules or open jobs exist.

## Local setup

Use an isolated XAMPP site and a private database. Do not point Bench at an existing development or production site. Install the official WP-CLI phar and make sure the PHP binary used by WP-CLI is the same PHP binary serving the site. The site configuration should define:

```php
define('WP_ENVIRONMENT_TYPE', 'local');
define('AIPS_BENCH_ENABLED', true);
define('AIPS_BENCH_ARTIFACT_DIR', 'C:/private/path/outside/document-root');
```

The live runner validates the cron backend, loopback host, private artifact path, single-site requirement, and process support before it creates fixtures. It installs a temporary owned MU loader only after the run lease and fixture journal exist.

## Scenario commands

List the bundled scenarios:

```text
wp aips bench presets
```

Resolve a preset and inspect the effective scenario without changing the site:

```text
wp aips bench validate --preset=local-canary
wp aips bench run --preset=local-canary --dry-run
```

Scenario files are JSON. CLI numeric overrides take precedence over the preset file, and the file takes precedence over the bundled preset. Unknown fields, path traversal, non-finite numbers, excessive counts, and workloads above `limits.max_posts` are rejected.

Useful finite presets include `local-canary`, `burst-100-15m`, `daily-500`, `many-schedules`, `heavy-components`, and `incident-recovery`. The 100-post and 500-post presets describe workloads; they do not promise that a site can sustain them.

Run a local functional workload:

```text
wp aips bench run --preset=local-canary
```

Inspect a run or request cooperative stopping:

```text
wp aips bench status <run-id>
wp aips bench stop <run-id>
```

Render persisted evidence:

```text
wp aips bench report <run-id> --format=json
wp aips bench report <run-id> --format=csv
wp aips bench report <run-id> --format=html
wp aips bench compare <baseline-run-id> <candidate-run-id>
```

Clean up a completed or retained run. Preview first when investigating a failed run:

```text
wp aips bench cleanup <run-id> --dry-run
wp aips bench cleanup <run-id>
```

Cleanup refuses to delete while owned workers or persistent jobs are still active. It removes only rows, posts, schedules, templates, cron events, options, and loader files recorded in that run's ownership journal. A foreign MU loader at the Bench path is never overwritten or removed.

## Evidence limits

The `local-canary` preset is a functional web-cron check with competing traffic disabled. Its report can prove that mocked generation crossed the configured web SAPI and persisted the planned outputs. It must report website-capacity evidence as unsupported.

Capacity claims require a traffic-enabled scenario with adequate delivered samples, route/status checks, cache profile, phase timing, and resource evidence. Missing CPU, memory, cache, or traffic samples remain unavailable; the report must not infer them from generation duration. Native AIPS discovery cadence is preserved. An explicitly recorded initial Bench event is separate from native hourly discovery and must be identified in the report.

The provider fixture uses deterministic logical identities, bounded latency, transient/permanent faults, incident windows, and a durable run-wide attempt ceiling. Provider calls are local and no external AI, HTTP, mail, or redirect fallback is allowed while Bench owns the site.

For HTTP realism, the repository also includes a dependency-free external fixture router at `ai-post-scheduler/tools/bench/http/router.php`. It is intended to run as an owned PHP development-server child, outside the WordPress PHP pool:

```powershell
$env:AIPS_BENCH_HTTP_CONFIG = '{"delay_ms":250,"status":200,"body":{"text":"fixture"}}'
php -S 127.0.0.1:8787 ai-post-scheduler/tools/bench/http/router.php
```

The router exposes `/health`, applies a bounded delay (0–30 seconds), and can return a chosen status, JSON body, or deliberately malformed JSON. `AIPS_Bench_Http_Server` owns the child process, passes configuration without shell interpolation, waits for `/health`, restricts binding to loopback, and terminates the child on teardown. Set `ai.transport` to `http` and provide `ai.http.url` in a local scenario to enable it; the local runner records the owned endpoint in `manifest.json` and stops the fixture in all exit paths. The default remains the in-process provider.

## PHPUnit

Run Bench tests through the repository's required protocol, with every selected test file in one invocation:

```text
make test-session ARGS="tests/Test_AIPS_Bench_Scenario.php tests/Test_AIPS_Bench_Fixtures.php tests/Test_AIPS_Bench_Provider.php tests/Test_AIPS_Bench_Runtime.php tests/Test_AIPS_Bench_Scheduling.php tests/Test_AIPS_Bench_Accounting.php tests/Test_AIPS_Bench_Workload_Paths.php tests/Test_AIPS_Bench_Traffic.php tests/Test_AIPS_Bench_Metrics.php tests/Test_AIPS_Bench_Report.php"
```

Do not substitute host PHPUnit or a direct test script. If Docker cannot start, record the infrastructure failure separately and continue only with static checks and the isolated local WP-CLI surface.

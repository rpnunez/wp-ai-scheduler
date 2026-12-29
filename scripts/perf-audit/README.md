# AIPS performance audit tooling (dev only)

- `aips-perf-recorder.php`: mu-plugin. Appends one JSON line per request to `wp-content/aips-perf/requests.jsonl` (AIPS-attributed query count/time, writes by table, duplicates, top callers, slowest queries, wall time, peak memory). Tag requests with the `X-AIPS-Perf-Label` header.
- `run-audit.mjs`: Playwright runner.
  - `node run-audit.mjs pages [--out=DIR]` loads every admin screen cold / warm x3 (plus expired-cache for a few) and writes `results-pages.json` and screenshots. `--only=content` limits the run to the Content screen and all its tabs; `--skip=a,b` leaves pages out.
  - `node run-audit.mjs stress --runs=N` drives Diagnostics > Stress Test and records per-case metrics.

Setup:

```bash
docker cp scripts/perf-audit/aips-perf-recorder.php <web-container>:/var/www/html/wp-content/mu-plugins/
cd scripts/perf-audit && npm install && npx playwright install chromium
node run-audit.mjs pages
```

Env/flags: `WP_USER`, `WP_PASS`, `--base=`, `--container=`. Never install the recorder on production. It writes an Apache deny rule next to its log; on nginx, block `/wp-content/aips-perf/` yourself, because the log holds full URLs and SQL. Output goes to the git-ignored `.artifacts/audit/`.

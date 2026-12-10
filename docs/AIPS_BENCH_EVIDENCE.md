# AIPS Bench evidence matrix

This matrix records what the current branch proves. A `pass` here means the behavior has evidence; it does not imply that the site has an established production capacity limit.

| Area | Current evidence | Status and limit |
| --- | --- | --- |
| Scenario configuration | Schema validation, precedence, finite counts, seven bundled presets, including `burst-100-15m` and `daily-500` | Pass; long presets are runnable definitions, not completed capacity runs |
| Ownership and cleanup | Exclusive option lease, fixture journal, loader ownership, dry-run cleanup, retained failed-run artifacts, and author embedding-job cleanup | Pass in focused PHPUnit and live author cleanup; path-relation/media/HTTP crash audits remain to be expanded |
| Mock AI behavior | Deterministic text/JSON/image/embedding fixtures, latency tails, transient/permanent faults, incidents, durable attempt ceiling | Pass in focused PHPUnit; full provider fault matrix remains incomplete |
| CI scheduler stress | Real scheduler/batch callbacks, persisted post/history accounting, overlap/resource tests | Pass: 102 tests and 231 assertions; CI suite is still the required integration gate |
| Local web-cron generation | Green 2-post and 20-post runs through Apache/web-cron with persisted outputs | Pass; 20-post run completed 20/20 in 711.29 seconds after production batch continuation windows |
| Batch-window sensitivity | Short 20-post run persisted 6/20 before 180-second drain and retained eight continuation events | Pass as diagnostic evidence; demonstrates why drain limits must match production cadence |
| Competing traffic | Local traffic canary `f08c7711-771e-4454-9c67-9428b91b1ba3` delivered 3/3 concurrent WordPress requests with zero errors while 2/2 posts persisted; resource samples recorded | Delivery pass for this canary; p95 is correctly inconclusive at 3 samples and no full capacity envelope exists |
| Quantiles and reporting | JSON, CSV, offline escaped HTML, scenario-compatible comparison, sample-aware p50/p95 | Pass for implemented formats; charts and multi-repeat comparison remain incomplete |
| HTTP realism | External router/server lifecycle, loopback ownership, live success run `b71db6cb-4c8b-481a-ac25-13d178806f93`, 503 run `7525d6b1-3d83-4030-a5a0-7f03079751fa`, and malformed JSON run `dbbc8da4-bc7d-4684-bd3b-dfd278b879c4` | Pass for delayed success, `server_error`/503, and `empty_response`/malformed classification; broader timeout/outage matrix remains incomplete |
| Author/topic, bulk, mixed paths | Author run `db880fff-60f1-48a9-92ac-8ad3a26a6d53`, bulk run `db9f9550-3c88-41fc-b3c0-feb64aa1f5f9`, and mixed run `bcb9127e-2f93-4def-8d38-ddcad8ad6c81` persisted their planned outputs through separate Apache web-cron requests | Author, bulk, and mixed paths pass small functional canaries with cleanup; larger weighted/concurrency workloads remain incomplete |
| Full repository regression | Full `make test-session`: 3,392 tests, 13,615 assertions, 3 errors, 89 failures, 70 skipped, 16 risky | Broad suite is not green; failures are outside the focused Bench gate and were reported without unverified baseline attribution |

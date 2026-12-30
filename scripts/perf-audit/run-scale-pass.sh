#!/usr/bin/env bash
# One scale pass: seed to Nx, audit all screens (History excluded), then ANALYZE the slowest queries.
# Usage: bash run-scale-pass.sh 10   (results in ../../.artifacts/audit/scale-10x/)
set -euo pipefail
export MSYS_NO_PATHCONV=1
M="$1"; C="${CONTAINER:-wp-ai-scheduler-web-paischeduler-4629}"
OUT="../../.artifacts/audit/scale-${M}x"; mkdir -p "$OUT"
docker cp seed-scale.php "$C:/tmp/seed-scale.php"
docker exec "$C" bash -c "cd /var/www/html && wp --allow-root eval-file /tmp/seed-scale.php $M" | tee "$OUT/seed.log"
docker exec "$C" bash -c "cd /var/www/html && wp --allow-root db query \"SELECT table_name, table_rows, ROUND((data_length+index_length)/1048576,1) mb FROM information_schema.tables WHERE table_schema=DATABASE() ORDER BY (data_length+index_length) DESC LIMIT 15\"" > "$OUT/table-sizes.txt"
FROM=$(docker exec "$C" bash -c "wc -l < /var/www/html/wp-content/aips-perf/requests.jsonl")
node run-audit.mjs pages --skip="${SKIP:-history}" --warm=2 --expired=0 --out="$OUT" | tee "$OUT/pages.log"
node explain-queries.mjs --from="$FROM" --out="$OUT" --tag="${M}x" --top=45 | tee "$OUT/explain.log"
echo "PASS ${M}x DONE"

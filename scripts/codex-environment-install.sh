#!/usr/bin/env bash
# Prepare the reusable Codex filesystem; never replace the managed Docker daemon.
set -euo pipefail
REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

# Remember service ownership even when installation fails midway through.
TO_STOP=()
cleanup() {
	if [ "${#TO_STOP[@]}" -gt 0 ]; then
		docker compose stop "${TO_STOP[@]}"
	fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Recover an interrupted earlier setup without touching unrelated projects.
# All commands below target the checkout-specific Compose project.

python3 scripts/codex/environment.py prepare --build
for service in db web; do
	if ! docker compose ps --status running --services | grep -qx "$service"; then
		TO_STOP+=("$service")
	fi
done
docker compose build web
docker compose pull db
docker compose up -d --wait --wait-timeout 300 db web

# The shared entrypoint installs production dependencies only.
make composer-install
bash scripts/codex-environment-start.sh
echo '[aips-codex] Installation verified. Setup-owned services will be stopped; volumes are retained.'

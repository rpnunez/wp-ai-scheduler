#!/usr/bin/env bash
# Start the prepared Codex profile. No rebuild, reset, or paid API call.
set -euo pipefail
REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"
python3 scripts/codex/environment.py prepare
docker compose up -d --pull never --wait --wait-timeout 300 db web

# The WordPress volume may not contain mu-plugins on its first boot. The PHP
# auto-prepend file handles proxy constants; install the HTTP CA hook afterwards.
docker compose exec -T web mkdir -p /var/www/html/wp-content/mu-plugins
docker compose cp scripts/codex/runtime.php web:/var/www/html/wp-content/mu-plugins/aips-codex-runtime.php

for plugin in ai-post-scheduler ai ai-provider-for-google; do
	docker compose exec -T web wp plugin is-active "$plugin" --allow-root
done
# Some managed placeholder formats match the shared entrypoint's placeholder
# rejection rules. Set connector options from the process, never from CLI args.
docker compose exec -T web wp eval '
$key = getenv("GOOGLE_API_KEY");
if ($key) {
	update_option("connectors_ai_google_api_key", $key);
	update_option("connectors_ai_provider_google_api_key", $key);
}
if ("wp_ai_client" !== get_option("aips_ai_provider")) {
	WP_CLI::error("AIPS is not configured to use the WordPress AI Client.");
}
' --allow-root
docker compose exec -T web test -f /var/www/html/wp-content/plugins/ai-post-scheduler/vendor/bin/phpunit
curl --fail --silent --show-error --max-time 20 --output /dev/null http://127.0.0.1:3000/wp-login.php
python3 scripts/codex/environment.py report

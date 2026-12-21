#!/usr/bin/env bash
# Tests the dev-stack version pins (no Docker, no network):
#   scripts/lib/dev-versions.sh    pin lookup and version helpers
#   scripts/lib/wp-version-sync.sh entrypoint sync, against a stub `wp`
#   scripts/update-deps.sh         check / bump, against canned wordpress.org answers
# Usage: bash scripts/tests/test-dev-versions.sh

set -uo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
FAILED=0

check() {
	local name="$1" got="$2" want="$3"
	if [ "$got" = "$want" ]; then
		echo "ok:   $name"
	else
		echo "FAIL: $name"
		echo "  got:  ${got//$'\n'/ | }"
		echo "  want: ${want//$'\n'/ | }"
		FAILED=1
	fi
}

# check_has NAME HAYSTACK NEEDLE: NEEDLE appears in HAYSTACK.
check_has() {
	if [[ "$2" == *"$3"* ]]; then echo "ok:   $1"; else echo "FAIL: $1"; echo "  missing: $3"; echo "  in: ${2//$'\n'/ | }"; FAILED=1; fi
}

check_lacks() {
	if [[ "$2" != *"$3"* ]]; then echo "ok:   $1"; else echo "FAIL: $1"; echo "  unexpected: $3"; FAILED=1; fi
}

# ---------------------------------------------------------------- dev-versions.sh
LIB_ROOT="$WORK/lib-root"
mkdir -p "$LIB_ROOT"
cat > "$LIB_ROOT/docker-compose.yml" <<'YML'
      WP_CORE_VERSION: "${WP_CORE_VERSION:-7.2.0}"
      AI_PLUGIN_VERSION: "${AI_PLUGIN_VERSION:-1.6.0}"
YML
printf 'AI_PLUGIN_VERSION="1.5.0"\r\n' > "$LIB_ROOT/.env"

lib() {
	(unset WP_CORE_VERSION AI_PLUGIN_VERSION
	 AIPS_DEV_VERSIONS_ROOT="$LIB_ROOT"
	 source "$REPO_ROOT/scripts/lib/dev-versions.sh"
	 eval "$1")
}

check "full version of x.y" "$(lib 'aips_full_wp_version 7.2')" "7.2.0"
check "full version of x.y.z" "$(lib 'aips_full_wp_version 7.2.1')" "7.2.1"
check "compose default" "$(lib 'aips_dev_version WP_CORE_VERSION')" "7.2.0"
check ".env (quotes, CRLF) beats compose" "$(lib 'aips_dev_version AI_PLUGIN_VERSION')" "1.5.0"
check "environment beats .env" "$(lib 'AI_PLUGIN_VERSION=9.9.9 aips_dev_version AI_PLUGIN_VERSION')" "9.9.9"
check "slug of the AI plugin pin" "$(lib 'aips_dev_version_slug AI_PLUGIN_VERSION')" "ai"
check "slug of a connector pin" "$(lib 'aips_dev_version_slug AI_PROVIDER_ANTHROPIC_VERSION')" "ai-provider-for-anthropic"
check "core pin has no slug" "$(lib 'aips_dev_version_slug WP_CORE_VERSION')" ""

# ------------------------------------------------------------ wp-version-sync.sh
STUB="$WORK/stub"
mkdir -p "$STUB/bin"
# A fake WP-CLI: state lives in files (core = core version, p_<slug> = plugin
# version, a_<slug> = active). FAIL=1 makes downloads fail. Every call is logged.
cat > "$STUB/bin/wp" <<'SH'
#!/usr/bin/env bash
ST="$STUB_STATE"; echo "wp $*" >> "$ST/log"
version=""; for a in "$@"; do case "$a" in --version=*) version="${a#--version=}" ;; esac; done
case "$1 $2" in
	"core version") cat "$ST/core" ;;
	"core update")
		[ "${FAIL:-0}" = 1 ] && exit 1
		if [[ " $* " == *" --minor "* ]]; then [ -f "$ST/minor" ] && cp "$ST/minor" "$ST/core"; exit 0; fi
		# wordpress.org has no wordpress-x.y.0 archive.
		[[ "$version" == *.*.0 ]] && exit 1
		echo "${version:-$(cat "$ST/latest_core")}" > "$ST/core" ;;
	"core update-db") ;;
	"plugin is-installed") [ -f "$ST/p_$3" ] ;;
	"plugin is-active") [ -f "$ST/a_$3" ] ;;
	"plugin activate") touch "$ST/a_$3" ;;
	"plugin get") [ -f "$ST/p_$3" ] && cat "$ST/p_$3" ;;
	"plugin install")
		[ "${FAIL:-0}" = 1 ] && exit 1
		echo "${version:-9.9.9}" > "$ST/p_$3"
		[[ " $* " == *" --activate "* ]] && touch "$ST/a_$3"; true ;;
	"plugin update") echo 9.9.9 > "$ST/p_$3" ;;
esac
SH
cat > "$STUB/bin/chown" <<'SH'
#!/usr/bin/env bash
echo "chown $*" >> "$STUB_STATE/log"
SH
chmod +x "$STUB/bin/wp" "$STUB/bin/chown"

reset_state() {
	rm -rf "$STUB/state" "$STUB/html"
	mkdir -p "$STUB/state" "$STUB/html/wp-admin" "$STUB/html/wp-includes" "$STUB/html/wp-content/plugins/ai" "$STUB/html/wp-content/uploads"
	touch "$STUB/html/index.php"
	echo 7.2.1 > "$STUB/state/latest_core"
}

# sync 'shell code': run it with the library sourced; print its output, then the wp/chown log.
sync() {
	(export PATH="$STUB/bin:$PATH" STUB_STATE="$STUB/state" WP_PATH="$STUB/html" WP_CORE_SOURCE="${WP_CORE_SOURCE:-image}"
	 unset WP_CORE_VERSION AI_PLUGIN_VERSION AI_PROVIDER_GOOGLE_VERSION AI_PROVIDER_OPENAI_VERSION AI_PROVIDER_ANTHROPIC_VERSION
	 source "$REPO_ROOT/scripts/lib/wp-version-sync.sh"
	 eval "$1"
	 echo "rc=$?")
	echo "--log--"
	cat "$STUB/state/log" 2>/dev/null
	rm -f "$STUB/state/log"
}

reset_state; echo 7.2 > "$STUB/state/core"
out="$(sync 'WP_CORE_VERSION=7.2.0 sync_core_version')"
check_has "core: installed 7.2 matches pin 7.2.0" "$out" "matches WP_CORE_VERSION=7.2.0"
check_lacks "core: no download when it matches" "$out" "core update"

reset_state; echo 7.1.3 > "$STUB/state/core"
out="$(sync 'WP_CORE_VERSION=7.2.0 sync_core_version')"
check_has "core: pin 7.2.0 downloads release '7.2'" "$out" "wp core update --version=7.2 --force"
check_has "core: upgrade runs update-db" "$out" "wp core update-db"
check "core: upgraded" "$(cat "$STUB/state/core")" "7.2"
check_has "core: ownership fixed on wp-admin" "$out" "chown -R www-data:www-data $STUB/html/wp-admin"
check_lacks "core: uploads not walked" "$out" "uploads"
check_lacks "core: plugins not walked" "$out" "wp-content/plugins"

reset_state; echo 7.2.1 > "$STUB/state/core"
out="$(sync 'WP_CORE_VERSION=7.2 sync_core_version')"
check_lacks "core: x.y pin never downgrades a patch (review M1)" "$out" "--version="
check_has "core: x.y pin checks for patches" "$out" "wp core update --minor"
check "core: still on 7.2.1" "$(cat "$STUB/state/core")" "7.2.1"

reset_state; echo 7.1.3 > "$STUB/state/core"; echo 7.2.1 > "$STUB/state/minor"
out="$(sync 'WP_CORE_VERSION=7.2 sync_core_version')"
check_has "core: x.y pin switches line" "$out" "wp core update --version=7.2 --force"
check "core: then takes the newest patch" "$(cat "$STUB/state/core")" "7.2.1"

reset_state; echo 7.2.1 > "$STUB/state/core"
out="$(sync 'WP_CORE_VERSION=7.1.3 sync_core_version')"
check_has "core: downgrade warns about db_version" "$out" "database keeps the newer db_version"
check "core: downgraded to the exact pin" "$(cat "$STUB/state/core")" "7.1.3"

reset_state; echo 7.1.3 > "$STUB/state/core"
out="$(FAIL=1 sync 'WP_CORE_VERSION=7.2.0 sync_core_version')"
check_has "core: failed download warns" "$out" "WARNING: Could not install WordPress 7.2.0"
check_has "core: failed download still returns 0" "$out" "rc=0"

reset_state; echo 7.1.3 > "$STUB/state/core"
out="$(sync 'WP_CORE_VERSION=latest sync_core_version')"
check "core: latest updates" "$(cat "$STUB/state/core")" "7.2.1"

reset_state; echo 7.1.3 > "$STUB/state/core"
out="$(sync 'WP_CORE_VERSION= sync_core_version')"
check_lacks "core: empty pin is unmanaged" "$out" "core update"

reset_state; echo 7.1.3 > "$STUB/state/core"
out="$(WP_CORE_SOURCE=trunk sync 'WP_CORE_VERSION=7.2.0 sync_core_version')"
check_lacks "core: trunk skips the pin" "$out" "core update"

reset_state
out="$(sync 'sync_plugin_version ai 1.6.0 AI')"
check_has "plugin: fresh install at the pin" "$out" "wp plugin install ai --version=1.6.0 --activate"
check_has "plugin: ownership fixed on its folder only" "$out" "chown -R www-data:www-data $STUB/html/wp-content/plugins/ai"

reset_state; echo 1.2.0 > "$STUB/state/p_ai"; touch "$STUB/state/a_ai"
out="$(sync 'sync_plugin_version ai 1.6.0 AI')"
check_has "plugin: drift is corrected with --force" "$out" "wp plugin install ai --version=1.6.0 --force"
check "plugin: now at the pin" "$(cat "$STUB/state/p_ai")" "1.6.0"

reset_state; echo 1.6.0 > "$STUB/state/p_ai"
out="$(sync 'sync_plugin_version ai 1.6.0 AI')"
check_lacks "plugin: match is not reinstalled" "$out" "plugin install"
check_has "plugin: inactive plugin is activated" "$out" "wp plugin activate ai"

reset_state; echo 1.2.0 > "$STUB/state/p_ai"
out="$(sync 'sync_plugin_version ai latest AI')"
check_has "plugin: latest updates" "$out" "wp plugin update ai"

reset_state
out="$(FAIL=1 sync 'sync_plugin_version ai 1.6.0 AI')"
check_has "plugin: failed install warns" "$out" "WARNING: Failed to install AI (ai) 1.6.0"

out="$(sync 'connector_pin_var ai-provider-for-google; AI_PROVIDER_ANTHROPIC_VERSION=1.0.6 connector_pin ai-provider-for-anthropic; connector_pin some-other-plugin; echo end')"
check_has "connector: google pin variable" "$out" "AI_PROVIDER_GOOGLE_VERSION"
check_has "connector: anthropic uses its own pin" "$out" "1.0.6"$'\n'"end"

reset_state; echo 7.2 > "$STUB/state/core"; echo 1.6.0 > "$STUB/state/p_ai"
out="$(sync 'WP_CORE_VERSION=7.2.0 AI_PLUGIN_VERSION=1.6.0 AI_PROVIDER_ANTHROPIC_VERSION=1.0.6 print_pin_summary ai-provider-for-anthropic')"
check_has "summary: core OK" "$out" "WordPress core           pin 7.2.0      installed 7.2        OK"
check_has "summary: missing connector flagged" "$out" "ai-provider-for-anthropic pin 1.0.6      installed <none>     MISSING"
check_has "summary: warns when a pin was not applied" "$out" "WARNING: Some version pins could not be applied"

reset_state; echo 7.2 > "$STUB/state/core"; echo 1.6.0 > "$STUB/state/p_ai"
out="$(sync 'WP_CORE_VERSION=7.2.0 AI_PLUGIN_VERSION=1.6.0 print_pin_summary ""')"
check_lacks "summary: no warning when all pins hold" "$out" "WARNING"

# ---------------------------------------------------------------- update-deps.sh
setup_repo() {
	rm -rf "$WORK/repo"
	mkdir -p "$WORK/repo/scripts/lib" "$WORK/fix"
	cp "$REPO_ROOT/scripts/update-deps.sh" "$WORK/repo/scripts/"
	cp "$REPO_ROOT/scripts/lib/dev-versions.sh" "$WORK/repo/scripts/lib/"
	cat > "$WORK/repo/docker-compose.yml" <<'YML'
        WP_IMAGE_TAG: "${WP_IMAGE_TAG:-7.1-php8.3-apache}"
      WP_CORE_SOURCE: "${WP_CORE_SOURCE:-image}"
      WP_CORE_VERSION: "${WP_CORE_VERSION:-7.1.3}"
      AI_PLUGIN_VERSION: "${AI_PLUGIN_VERSION:-1.2.0}"
      AI_PROVIDER_GOOGLE_VERSION: "${AI_PROVIDER_GOOGLE_VERSION:-1.3.1}"
      AI_PROVIDER_OPENAI_VERSION: "${AI_PROVIDER_OPENAI_VERSION:-1.3.1}"
      AI_PROVIDER_ANTHROPIC_VERSION: "${AI_PROVIDER_ANTHROPIC_VERSION:-1.0.6}"
YML
	printf 'ARG WP_IMAGE_TAG=7.1-php8.3-apache\nFROM wordpress:${WP_IMAGE_TAG}\n' > "$WORK/repo/Dockerfile"
	rm -rf "$WORK/fix"; mkdir -p "$WORK/fix"
	echo '{"offers":[{"response":"upgrade","version":"7.2"}]}' > "$WORK/fix/core.json"
	echo '{"name":"AI","slug":"ai","version":"1.6.0"}' > "$WORK/fix/plugin-ai.json"
	echo '{"slug":"ai-provider-for-google","version":"1.3.1"}' > "$WORK/fix/plugin-ai-provider-for-google.json"
	echo '{"slug":"ai-provider-for-openai","version":"1.3.1"}' > "$WORK/fix/plugin-ai-provider-for-openai.json"
	echo '{"slug":"ai-provider-for-anthropic","version":"1.0.6"}' > "$WORK/fix/plugin-ai-provider-for-anthropic.json"
	touch "$WORK/fix/tag-7.2-php8.3-apache"
}

deps() {
	(unset WP_CORE_VERSION AI_PLUGIN_VERSION AI_PROVIDER_GOOGLE_VERSION AI_PROVIDER_OPENAI_VERSION AI_PROVIDER_ANTHROPIC_VERSION WP_IMAGE_TAG WP_CORE_SOURCE
	 AIPS_UPDATE_DEPS_FIXTURES="$WORK/fix" bash "$WORK/repo/scripts/update-deps.sh" "$@"
	 echo "rc=$?")
}

setup_repo
out="$(deps --check)"
check_has "deps: check flags a stale core pin" "$out" "WordPress core                       7.1.3        7.2.0        behind"
check_has "deps: check exits 1 when behind" "$out" "rc=1"
check_has "deps: each connector checked against its own plugin" "$out" "ai-provider-for-anthropic            1.0.6        1.0.6        up to date"

out="$(deps)"
check_has "deps: write bumps" "$out" "rc=0"
compose="$(cat "$WORK/repo/docker-compose.yml")"
check_has "deps: core pinned as x.y.z" "$compose" '${WP_CORE_VERSION:-7.2.0}'
check_has "deps: plugin bumped" "$compose" '${AI_PLUGIN_VERSION:-1.6.0}'
check_has "deps: image tag follows the core line" "$compose" '${WP_IMAGE_TAG:-7.2-php8.3-apache}'
check "deps: Dockerfile tag follows" "$(head -n1 "$WORK/repo/Dockerfile")" "ARG WP_IMAGE_TAG=7.2-php8.3-apache"

out="$(deps --signal-unchanged)"
check_has "deps: --signal-unchanged exits 3 when nothing moved" "$out" "rc=3"
out="$(deps)"
check_has "deps: plain run exits 0 when nothing moved" "$out" "rc=0"

setup_repo; rm "$WORK/fix/tag-7.2-php8.3-apache"
out="$(deps)"
check_has "deps: missing Docker Hub tag keeps the image" "$out" "is not on Docker Hub yet; keeping 7.1-php8.3-apache"

setup_repo; sed -i.bak 's/WP_CORE_VERSION:-7.1.3/WP_CORE_VERSION:-7.2/' "$WORK/repo/docker-compose.yml"
out="$(deps --check)"
check_has "deps: x.y pin reported as tracking its line" "$out" "tracks newest 7.2.x"

setup_repo; sed -i.bak 's/WP_CORE_VERSION:-7.1.3/WP_CORE_VERSION:-7.1/' "$WORK/repo/docker-compose.yml"
deps >/dev/null
check_has "deps: outdated x.y pin moves to the new line" "$(cat "$WORK/repo/docker-compose.yml")" '${WP_CORE_VERSION:-7.2}'

setup_repo; echo "WP_CORE_SOURCE=trunk" > "$WORK/repo/.env"
out="$(deps --check)"
check_has "deps: trunk skips the core pin" "$out" "skipped (WP_CORE_SOURCE=trunk)"

setup_repo
out="$(deps --local)"
check "deps: --local writes .env only" "$(sort "$WORK/repo/.env")" $'AI_PLUGIN_VERSION=1.6.0\nWP_CORE_VERSION=7.2.0'
check_has "deps: --local leaves compose alone" "$(cat "$WORK/repo/docker-compose.yml")" '${WP_CORE_VERSION:-7.1.3}'

out="$(deps --check)"
check_has "deps: .env override is pointed out" "$out" "Note: .env sets WP_CORE_VERSION=7.2.0"

exit "$FAILED"

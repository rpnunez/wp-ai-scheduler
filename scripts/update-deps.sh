#!/usr/bin/env bash
# Check or bump the pinned dev-stack versions: WordPress core, the official
# WordPress AI plugin (ai) and each AI connector plugin (ai-provider-for-*).
#
# Usage:
#   bash scripts/update-deps.sh            # bump the committed pins to the latest releases
#   bash scripts/update-deps.sh --check    # report only; exit 1 when a pin is behind
#   bash scripts/update-deps.sh --local    # write the latest releases to .env only (try before committing)
#   --signal-unchanged                     # with the default or --local mode: exit 3 when nothing changed
#
# The committed pins are the defaults in docker-compose.yml. The default mode
# rewrites them (plus the WP_IMAGE_TAG default in docker-compose.yml and the
# Dockerfile), so the bump is a reviewable diff. The web container applies the
# pins on its next start (docker-entrypoint.sh, "Version pins").
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
AIPS_DEV_VERSIONS_ROOT="$REPO_ROOT"
# shellcheck source=scripts/lib/dev-versions.sh
source "$SCRIPT_DIR/lib/dev-versions.sh"

COMPOSE_FILE="$REPO_ROOT/docker-compose.yml"
DOCKERFILE="$REPO_ROOT/Dockerfile"
ENV_FILE="$REPO_ROOT/.env"

MODE="write"
SIGNAL_UNCHANGED=0
for arg in "$@"; do
	case "$arg" in
		--check) MODE="check" ;;
		--local) MODE="local" ;;
		--signal-unchanged) SIGNAL_UNCHANGED=1 ;;
		-h|--help)
			sed -n '2,14p' "$0" | sed 's/^# \{0,1\}//'
			exit 0
			;;
		*)
			echo "Unknown option: $arg (use --check, --local, --signal-unchanged or --help)" >&2
			exit 2
			;;
	esac
done

# Tests set AIPS_UPDATE_DEPS_FIXTURES to a directory of canned answers
# (core.json, plugin-<slug>.json, tag-<tag>) instead of calling the network.
FIXTURES="${AIPS_UPDATE_DEPS_FIXTURES:-}"

fetch() {
	if command -v curl >/dev/null 2>&1; then
		curl -fsSL --max-time 20 "$1"
	else
		wget -qO- --timeout=20 "$1"
	fi
}

# First "version":"..." value in a JSON document.
json_version() {
	grep -o '"version":"[^"]*"' | head -n1 | sed 's/"version":"\(.*\)"/\1/'
}

latest_core() {
	if [ -n "$FIXTURES" ]; then json_version < "$FIXTURES/core.json"; return; fi
	fetch "https://api.wordpress.org/core/version-check/1.7/" | json_version
}

latest_plugin() {
	if [ -n "$FIXTURES" ]; then json_version < "$FIXTURES/plugin-$1.json"; return; fi
	fetch "https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request%5Bslug%5D=$1&request%5Bfields%5D%5Bsections%5D=0" | json_version
}

docker_tag_exists() {
	if [ -n "$FIXTURES" ]; then [ -e "$FIXTURES/tag-$1" ]; return; fi
	fetch "https://hub.docker.com/v2/repositories/library/wordpress/tags/$1" >/dev/null 2>&1
}

# Replace the compose default of KEY: "${KEY:-old}" -> "${KEY:-new}".
set_compose_default() {
	local key="$1" value="$2"
	sed "s|\${${key}:-[^}]*}|\${${key}:-${value}}|" "$COMPOSE_FILE" > "$COMPOSE_FILE.tmp"
	mv "$COMPOSE_FILE.tmp" "$COMPOSE_FILE"
}

set_env_file_value() {
	local key="$1" value="$2"
	touch "$ENV_FILE"
	if grep -q "^${key}=" "$ENV_FILE"; then
		sed "s|^${key}=.*|${key}=${value}|" "$ENV_FILE" > "$ENV_FILE.tmp" && mv "$ENV_FILE.tmp" "$ENV_FILE"
	else
		printf '%s=%s\n' "$key" "$value" >> "$ENV_FILE"
	fi
}

echo "Checking wordpress.org for the latest releases..."
for key in $AIPS_DEV_VERSION_KEYS; do
	slug="$(aips_dev_version_slug "$key")"
	if [ -z "$slug" ]; then
		latest="$(latest_core || true)"
		# Pin core as x.y.z: an exact "7.2.0", never "7.2" (which the entrypoint reads as "newest 7.2.x").
		[ -z "$latest" ] || latest="$(aips_full_wp_version "$latest")"
	else
		latest="$(latest_plugin "$slug" || true)"
	fi
	if [ -z "$latest" ]; then
		echo "Error: could not read the latest version of ${slug:-WordPress core} from wordpress.org." >&2
		exit 1
	fi
	printf -v "LATEST_${key}" '%s' "$latest"
done

label() {
	case "$1" in
		WP_CORE_VERSION) echo "WordPress core" ;;
		*) aips_dev_version_slug "$1" ;;
	esac
}

CORE_SOURCE="$(aips_dev_version WP_CORE_SOURCE)"

OUTDATED=0
CHANGED=0
printf '\n%-36s %-12s %-12s %s\n' "Component" "Pinned" "Latest" "Status"
for key in $AIPS_DEV_VERSION_KEYS; do
	latest_var="LATEST_${key}"
	latest="${!latest_var}"
	if [ "$MODE" = "local" ]; then
		pinned="$(aips_env_file_value "$key")"
		[ -n "$pinned" ] || pinned="$(aips_compose_default "$key")"
	elif [ "$MODE" = "check" ]; then
		pinned="$(aips_dev_version "$key")"
	else
		pinned="$(aips_compose_default "$key")"
	fi

	cmp_pinned="$pinned"; cmp_latest="$latest"
	if [ "$key" = "WP_CORE_VERSION" ]; then
		cmp_pinned="$(aips_full_wp_version "$pinned")"
	fi

	if [ "$key" = "WP_CORE_VERSION" ] && [ "$CORE_SOURCE" = "trunk" ]; then
		status="skipped (WP_CORE_SOURCE=trunk)"
	elif [ -z "$pinned" ]; then
		status="unmanaged (empty pin)"
	elif [ "$pinned" = "latest" ]; then
		status="tracks latest"
	elif [ "$key" = "WP_CORE_VERSION" ] && [[ "$pinned" =~ ^[0-9]+\.[0-9]+$ ]] \
		&& [ "$pinned" = "$(printf '%s' "$latest" | cut -d. -f1-2)" ]; then
		status="tracks newest ${pinned}.x"
	elif [ "$cmp_pinned" = "$cmp_latest" ]; then
		status="up to date"
	else
		status="behind"
		OUTDATED=1
		new_pin="$latest"
		if [ "$key" = "WP_CORE_VERSION" ] && [[ "$pinned" =~ ^[0-9]+\.[0-9]+$ ]]; then
			new_pin="$(printf '%s' "$latest" | cut -d. -f1-2)"
		fi
		if [ "$MODE" = "write" ]; then
			set_compose_default "$key" "$new_pin"
			status="bumped"
			CHANGED=1
		elif [ "$MODE" = "local" ]; then
			set_env_file_value "$key" "$new_pin"
			status="set in .env"
			CHANGED=1
		fi
	fi
	printf '%-36s %-12s %-12s %s\n' "$(label "$key")" "${pinned:-<none>}" "$latest" "$status"
done

# Keep the base image on the same WordPress minor line as the core pin, so a
# fresh volume starts from the right core. The entrypoint updates core in an
# existing volume either way.
if [ "$MODE" = "write" ]; then
	CURRENT_TAG="$(aips_compose_default WP_IMAGE_TAG)"
	CORE_PIN="$(aips_compose_default WP_CORE_VERSION)"
	if [ -n "$CURRENT_TAG" ] && [ -n "$CORE_PIN" ] && [ "$CORE_PIN" != "latest" ]; then
		CORE_MINOR="$(printf '%s' "$CORE_PIN" | cut -d. -f1-2)"
		TAG_SUFFIX="${CURRENT_TAG#*-}"
		NEW_TAG="${CORE_MINOR}-${TAG_SUFFIX}"
		if [ "$NEW_TAG" != "$CURRENT_TAG" ]; then
			if docker_tag_exists "$NEW_TAG"; then
				set_compose_default WP_IMAGE_TAG "$NEW_TAG"
				sed "s|^ARG WP_IMAGE_TAG=.*|ARG WP_IMAGE_TAG=${NEW_TAG}|" "$DOCKERFILE" > "$DOCKERFILE.tmp"
				mv "$DOCKERFILE.tmp" "$DOCKERFILE"
				echo ""
				echo "Base image: ${CURRENT_TAG} -> ${NEW_TAG}"
				CHANGED=1
			else
				echo ""
				echo "Base image: wordpress:${NEW_TAG} is not on Docker Hub yet; keeping ${CURRENT_TAG}."
			fi
		fi
	fi
fi

# Local .env values shadow the committed pins; say so, or a bump looks ignored.
if [ "$MODE" != "local" ]; then
	for key in $AIPS_DEV_VERSION_KEYS WP_IMAGE_TAG; do
		if aips_env_file_has "$key"; then
			echo ""
			echo "Note: .env sets ${key}=$(aips_env_file_value "$key"), which overrides the committed pin."
			echo "      Remove that line from .env to follow docker-compose.yml."
		fi
	done
fi

echo ""
case "$MODE" in
	check)
		if [ "$OUTDATED" = "1" ]; then
			echo "Some pins are behind. Run 'make update-deps' to bump them."
			exit 1
		fi
		echo "All pins are current."
		;;
	write)
		if [ "$CHANGED" = "1" ]; then
			echo "Updated the pins in docker-compose.yml (and the Dockerfile when the base image moved)."
			echo "Next: recreate the web container, run the tests, and commit the bump as its own change."
		else
			echo "Nothing to change."
		fi
		;;
	local)
		if [ "$CHANGED" = "1" ]; then
			echo "Wrote the new versions to .env. Remove those lines to return to the committed pins."
		else
			echo "Nothing to change."
		fi
		;;
esac

if [ "$MODE" != "check" ] && [ "$CHANGED" = "0" ] && [ "$SIGNAL_UNCHANGED" = "1" ]; then
	exit 3
fi

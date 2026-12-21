# shellcheck shell=bash
# Shared helpers for the pinned dev-stack versions (WordPress core, the AI
# plugin and the AI connector plugin). Source this file; it defines functions
# only and changes nothing.
#
# The committed pins are the defaults in docker-compose.yml, written as
# "${KEY:-value}". A value in .env (or the environment) overrides them locally.
# Resolution order for aips_dev_version: environment, .env, compose default.

AIPS_DEV_VERSIONS_ROOT="${AIPS_DEV_VERSIONS_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"
AIPS_DEV_VERSION_KEYS="WP_CORE_VERSION AI_PLUGIN_VERSION AI_PROVIDER_GOOGLE_VERSION AI_PROVIDER_OPENAI_VERSION AI_PROVIDER_ANTHROPIC_VERSION"

# wordpress.org slug a pin belongs to: AI_PLUGIN_VERSION -> ai,
# AI_PROVIDER_GOOGLE_VERSION -> ai-provider-for-google. Empty for core.
aips_dev_version_slug() {
	case "$1" in
		AI_PLUGIN_VERSION) echo "ai" ;;
		AI_PROVIDER_*_VERSION)
			local name="${1#AI_PROVIDER_}"
			name="${name%_VERSION}"
			printf 'ai-provider-for-%s\n' "$(printf '%s' "$name" | tr '[:upper:]_' '[:lower:]-')"
			;;
	esac
}

# Print the default of KEY in docker-compose.yml ("${KEY:-value}" -> value).
aips_compose_default() {
	local key="$1" file="${2:-$AIPS_DEV_VERSIONS_ROOT/docker-compose.yml}"
	[ -f "$file" ] || return 0
	sed -n "s/.*\${${key}:-\([^}]*\)}.*/\1/p" "$file" | head -n1
}

# Print the value of KEY in .env (last occurrence, CR and quotes stripped).
aips_env_file_value() {
	local key="$1" file="${2:-$AIPS_DEV_VERSIONS_ROOT/.env}"
	[ -f "$file" ] || return 0
	grep "^${key}=" "$file" 2>/dev/null | tail -n1 | cut -d= -f2- | tr -d '\r' \
		| sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/" || true
}

# Success (0) when .env sets KEY, so it shadows the committed default.
aips_env_file_has() {
	local key="$1" file="${2:-$AIPS_DEV_VERSIONS_ROOT/.env}"
	[ -f "$file" ] && grep -q "^${key}=" "$file" 2>/dev/null
}

# Print the effective value of KEY: environment, then .env, then compose default.
aips_dev_version() {
	local key="$1"
	if [ -n "${!key+x}" ]; then
		printf '%s\n' "${!key}"
	elif aips_env_file_has "$key"; then
		aips_env_file_value "$key"
	else
		aips_compose_default "$key"
	fi
}

# Full x.y.z form of a WordPress version: WordPress names x.y.0 releases "x.y",
# so "7.2" -> "7.2.0". Core pins are committed in this form.
aips_full_wp_version() {
	case "$1" in
		*.*.*) printf '%s\n' "$1" ;;
		*.*) printf '%s\n' "$1.0" ;;
		*) printf '%s\n' "$1" ;;
	esac
}

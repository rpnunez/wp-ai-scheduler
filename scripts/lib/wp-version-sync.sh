# shellcheck shell=bash
# Version pins for the Docker dev stack: bring WordPress core and the AI
# plugins in the web root to the pinned versions. Sourced by
# docker-entrypoint.sh (copied into the image) and by
# scripts/tests/test-dev-versions.sh, which runs it against a stub `wp`.
#
# Pins (committed defaults in docker-compose.yml, bumped with `make update-deps`):
#   WP_CORE_VERSION                 WordPress core
#   AI_PLUGIN_VERSION               official AI plugin (ai)
#   AI_PROVIDER_<NAME>_VERSION      connector plugin ai-provider-for-<name>
# Values: an exact version (core as x.y.z, e.g. 7.2.0), an x.y core line
# ("7.2" = newest 7.2.x, checked on every start), "latest" (update on every
# start), or empty (leave whatever is installed). A failed download only
# warns, so an offline start still boots with what is installed.

: "${WP_PATH:=/var/www/html}"
: "${AIPS_WEB_OWNER:=www-data:www-data}"

# WordPress names x.y.0 releases "x.y". Compare in full form: "7.2" -> "7.2.0".
full_wp_version() {
  case "$1" in
    *.*.*) printf '%s\n' "$1" ;;
    *.*) printf '%s\n' "$1.0" ;;
    *) printf '%s\n' "$1" ;;
  esac
}

# WordPress's own spelling for downloads: "7.2.0" -> "7.2" (there is no wordpress-7.2.0.zip).
wp_release_name() {
  case "$1" in
    *.*.0) printf '%s\n' "${1%.0}" ;;
    *) printf '%s\n' "$1" ;;
  esac
}

# "7.2.1" -> "7.2"
major_minor() {
  printf '%s\n' "$1" | cut -d. -f1-2
}

# Success (0) when version $1 is lower than version $2.
version_lt() {
  [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | head -n1)" = "$1" ]
}

# Name of the pin variable for a connector slug:
# ai-provider-for-google -> AI_PROVIDER_GOOGLE_VERSION. Other slugs have none.
connector_pin_var() {
  case "$1" in
    ai-provider-for-?*)
      printf 'AI_PROVIDER_%s_VERSION\n' "$(printf '%s' "${1#ai-provider-for-}" | tr '[:lower:]-' '[:upper:]_')"
      ;;
  esac
}

# Pin for a connector slug, or empty (unmanaged) when it has no pin variable.
connector_pin() {
  local var
  var="$(connector_pin_var "$1")"
  [ -n "${var}" ] && printf '%s\n' "${!var:-}"
  return 0
}

# WP-CLI runs as root: hand what it wrote to the web server user. Only the
# paths that changed are walked, never uploads or the bind-mounted plugin.
own_plugin_files() {
  [ -d "${WP_PATH}/wp-content/plugins/$1" ] || return 0
  chown -R "${AIPS_WEB_OWNER}" "${WP_PATH}/wp-content/plugins/$1" 2>/dev/null || true
}

own_core_files() {
  local d
  for d in wp-admin wp-includes; do
    [ -d "${WP_PATH}/${d}" ] && chown -R "${AIPS_WEB_OWNER}" "${WP_PATH}/${d}" 2>/dev/null
  done
  find "${WP_PATH}" -maxdepth 1 -type f -exec chown "${AIPS_WEB_OWNER}" {} + 2>/dev/null || true
}

sync_core_version() {
  local pin="${WP_CORE_VERSION:-}" before after
  if [ -z "${pin}" ]; then
    echo "[entrypoint] WP_CORE_VERSION is empty; leaving WordPress core as installed."
    return 0
  fi
  if [ "${WP_CORE_SOURCE:-image}" = "trunk" ]; then
    echo "[entrypoint] WP_CORE_SOURCE=trunk; skipping the WP_CORE_VERSION pin (${pin})."
    return 0
  fi

  before="$(wp core version --path="${WP_PATH}" --allow-root 2>/dev/null || true)"
  if [ "${pin}" = "latest" ]; then
    echo "[entrypoint] WP_CORE_VERSION=latest; checking for a WordPress core update (installed: ${before:-unknown})..."
    wp core update --path="${WP_PATH}" --allow-root || {
      echo "[entrypoint] WARNING: WordPress core update failed; keeping ${before:-the installed version}."
      return 0
    }
  elif [[ "${pin}" =~ ^[0-9]+\.[0-9]+$ ]]; then
    # An x.y pin means "the newest x.y.z": switch line if needed, then take its latest patch.
    if [ "$(major_minor "${before}")" != "${pin}" ]; then
      echo "[entrypoint] WordPress core ${before:-unknown} is not on the ${pin} line; switching..."
      wp core update --version="${pin}" --force --path="${WP_PATH}" --allow-root || {
        echo "[entrypoint] WARNING: Could not install WordPress ${pin}; keeping ${before:-the installed version}."
        return 0
      }
    fi
    wp core update --minor --path="${WP_PATH}" --allow-root || {
      echo "[entrypoint] WARNING: Could not check for ${pin}.x patch releases."
    }
  elif [ "$(full_wp_version "${before}")" = "$(full_wp_version "${pin}")" ]; then
    echo "[entrypoint] WordPress core ${before} matches WP_CORE_VERSION=${pin}."
    return 0
  else
    if [ -n "${before}" ] && version_lt "$(full_wp_version "${pin}")" "$(full_wp_version "${before}")"; then
      echo "[entrypoint] WARNING: WP_CORE_VERSION=${pin} is older than the installed ${before}. The files are downgraded; the database keeps the newer db_version (WordPress has no database downgrade)."
    fi
    echo "[entrypoint] WordPress core ${before:-unknown} differs from WP_CORE_VERSION=${pin}; switching..."
    wp core update --version="$(wp_release_name "${pin}")" --force --path="${WP_PATH}" --allow-root || {
      echo "[entrypoint] WARNING: Could not install WordPress ${pin}; keeping ${before:-the installed version}."
      return 0
    }
  fi

  after="$(wp core version --path="${WP_PATH}" --allow-root 2>/dev/null || true)"
  if [ "${after}" != "${before}" ]; then
    echo "[entrypoint] WordPress core is now ${after}; running the database upgrade..."
    wp core update-db --path="${WP_PATH}" --allow-root || true
    own_core_files
  fi
}

# sync_plugin_version SLUG PIN LABEL: install, then upgrade or downgrade to PIN, then activate.
sync_plugin_version() {
  local slug="$1" pin="$2" label="$3" installed=""
  local version_args=()
  if [ -n "${pin}" ] && [ "${pin}" != "latest" ]; then
    version_args=(--version="${pin}")
  fi

  echo "[entrypoint] Checking ${label} (${slug}), pin: ${pin:-unmanaged}..."
  if ! wp plugin is-installed "${slug}" --path="${WP_PATH}" --allow-root 2>/dev/null; then
    echo "[entrypoint] Installing ${label} (${slug}) ${pin:-latest}..."
    if wp plugin install "${slug}" "${version_args[@]}" --activate --path="${WP_PATH}" --allow-root; then
      own_plugin_files "${slug}"
    else
      echo "[entrypoint] WARNING: Failed to install ${label} (${slug}) ${pin:-latest}."
    fi
    return 0
  fi

  installed="$(wp plugin get "${slug}" --field=version --path="${WP_PATH}" --allow-root 2>/dev/null || true)"
  if [ "${pin}" = "latest" ]; then
    if wp plugin update "${slug}" --path="${WP_PATH}" --allow-root; then
      own_plugin_files "${slug}"
    else
      echo "[entrypoint] WARNING: Failed to update ${label} (${slug}); keeping ${installed:-the installed version}."
    fi
  elif [ -n "${pin}" ] && [ "${installed}" != "${pin}" ]; then
    echo "[entrypoint] ${label} ${installed:-unknown} differs from the pin ${pin}; switching..."
    if wp plugin install "${slug}" "${version_args[@]}" --force --path="${WP_PATH}" --allow-root; then
      own_plugin_files "${slug}"
    else
      echo "[entrypoint] WARNING: Could not install ${label} ${pin}; keeping ${installed:-the installed version}."
    fi
  else
    echo "[entrypoint] ${label} ${installed:-unknown} is installed."
  fi

  if ! wp plugin is-active "${slug}" --path="${WP_PATH}" --allow-root 2>/dev/null; then
    echo "[entrypoint] Activating ${label} (${slug})..."
    wp plugin activate "${slug}" --path="${WP_PATH}" --allow-root 2>/dev/null || true
  fi
}

# pin_status PIN INSTALLED [core]: OK, MISMATCH, MISSING, latest or unmanaged.
pin_status() {
  local pin="$1" installed="$2" kind="${3:-}"
  if [ -z "${installed}" ]; then
    echo "MISSING"
  elif [ -z "${pin}" ]; then
    echo "unmanaged"
  elif [ "${pin}" = "latest" ]; then
    echo "latest"
  elif [ "${kind}" = "core" ] && [[ "${pin}" =~ ^[0-9]+\.[0-9]+$ ]]; then
    [ "$(major_minor "${installed}")" = "${pin}" ] && echo "OK" || echo "MISMATCH"
  elif [ "${kind}" = "core" ]; then
    [ "$(full_wp_version "${installed}")" = "$(full_wp_version "${pin}")" ] && echo "OK" || echo "MISMATCH"
  else
    [ "${installed}" = "${pin}" ] && echo "OK" || echo "MISMATCH"
  fi
}

# print_pin_summary CONNECTOR_SLUG: one line per component, so a pin that could
# not be applied is visible at the end of the log rather than buried in it.
print_pin_summary() {
  local connector="$1" core ai conn line problems=0 status
  core="$(wp core version --path="${WP_PATH}" --allow-root 2>/dev/null || true)"
  ai="$(wp plugin get ai --field=version --path="${WP_PATH}" --allow-root 2>/dev/null || true)"
  conn=""
  if [ -n "${connector}" ]; then
    conn="$(wp plugin get "${connector}" --field=version --path="${WP_PATH}" --allow-root 2>/dev/null || true)"
  fi

  echo "[entrypoint] Version pins:"
  for line in \
    "WordPress core|${WP_CORE_VERSION:-}|${core}|core" \
    "ai|${AI_PLUGIN_VERSION:-}|${ai}|" \
    "${connector}|$(connector_pin "${connector}")|${conn}|"; do
    IFS='|' read -r name pin installed kind <<< "${line}"
    [ -n "${name}" ] || continue
    if [ "${name}" = "WordPress core" ] && [ "${WP_CORE_SOURCE:-image}" = "trunk" ]; then
      status="trunk"
    else
      status="$(pin_status "${pin}" "${installed}" "${kind}")"
    fi
    case "${status}" in MISMATCH|MISSING) problems=1 ;; esac
    printf '[entrypoint]   %-24s pin %-10s installed %-10s %s\n' "${name}" "${pin:-<none>}" "${installed:-<none>}" "${status}"
  done
  if [ "${problems}" = "1" ]; then
    echo "[entrypoint] WARNING: Some version pins could not be applied; see the warnings above."
  fi
}

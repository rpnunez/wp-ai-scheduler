#!/usr/bin/env bash
# The ONE implementation of .env provisioning for the dev/test stack: per-checkout
# instance identity (container names), host-port allocation and `compose up`
# collision recovery. Sourced by start-dev.sh, scripts/test-session.sh and
# scripts/run-docker-test.sh. Do not copy these functions into callers; extend
# them here so provisioning and testing can never disagree about a checkout.
#
# Every function works on ./.env, so callers must cd to the repository root.
# Compose commands use the caller's COMPOSE array when set, else `docker compose`.

# ---------------------------------------------------------------------------
# .env access
# ---------------------------------------------------------------------------

# Upsert KEY=VALUE in .env: replace an existing line, otherwise append.
set_env_var() {
    local key="$1" value="$2"
    # Escape characters that are special in the sed replacement string.
    value="$(printf '%s' "$value" | sed -e 's/[\\&|]/\\&/g')"
    if grep -q "^${key}=" .env 2>/dev/null; then
        sed "s|^${key}=.*|${key}=${value}|" .env > .env.tmp && mv .env.tmp .env
    else
        printf '%s=%s\n' "$key" "$value" >> .env
    fi
}

# Print the value of KEY from .env (last occurrence, CR and surrounding quotes
# stripped). Prints nothing when absent; never fails under `set -e`.
get_env_var() {
    grep "^${1}=" .env 2>/dev/null | tail -n1 | cut -d= -f2- | tr -d '\r' \
        | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/" || true
}

_aips_compose() {
    if [ -n "${COMPOSE[*]+x}" ]; then
        "${COMPOSE[@]}" "$@"
    else
        docker compose "$@"
    fi
}

# ---------------------------------------------------------------------------
# Instance identity
# ---------------------------------------------------------------------------

# Slug of the checkout directory that prefixes AIPS_INSTANCE_ID: last 12 of its
# lowercase alphanumerics (wp-ai-scheduler -> paischeduler). Changing this
# re-provisions every existing checkout, so do not.
aips_dir_slug() {
    local slug
    slug="$(basename "$PWD" | tr '[:upper:]' '[:lower:]' | tr -cd 'a-z0-9' | tail -c 12)"
    printf '%s' "${slug:-dev}"
}

# The compose project this checkout runs under: COMPOSE_PROJECT_NAME from the
# environment or .env, else Compose's default (the directory name, normalized).
aips_compose_project() {
    local p="${COMPOSE_PROJECT_NAME:-}"
    [ -z "$p" ] && p="$(get_env_var COMPOSE_PROJECT_NAME)"
    [ -z "$p" ] && p="$(basename "$PWD" | tr '[:upper:]' '[:lower:]' | tr -cd 'a-z0-9_-')"
    printf '%s' "$p"
}

# Same path for comparison whatever form Docker or the shell reports it in
# (Docker Desktop labels hold C:\..., Git Bash has /c/...).
_aips_norm_path() {
    if command -v cygpath >/dev/null 2>&1; then
        cygpath -m "$1" | tr '[:upper:]' '[:lower:]'
    else
        printf '%s' "$1"
    fi
}

# A new "<slug>-<4 hex>" ID whose container names are not taken.
generate_unique_instance_id() {
    local slug="$1" candidate attempt=0 names
    names="$(docker ps -a --format '{{.Names}}' 2>/dev/null || true)"
    while [ "$attempt" -lt 100 ]; do
        candidate="${slug}-$(printf '%04x' $((RANDOM % 65536)))"
        if ! printf '%s\n' "$names" | grep -qE "^wp-ai-scheduler-(web|db|phpmyadmin)-${candidate}$"; then
            printf '%s' "$candidate"
            return 0
        fi
        attempt=$((attempt + 1))
    done
    printf '%s' "${slug}-$(date +%s | tail -c 5)"
}

# Ensure .env exists (copied from .env.example) and holds an AIPS_INSTANCE_ID
# and container names that belong to THIS checkout. A new identity is made when
# $1 is 1, when none exists or names are the shared defaults, when the ID was
# copied from another checkout's .env, or when a container with our web name
# belongs to another project/directory. The compose project is never changed,
# so the stack's DB volume is kept.
# Sets AIPS_ENV_CREATED (1 if .env was created) and AIPS_INSTANCE_ID_VAL.
aips_ensure_instance_env() {
    local force_new="${1:-0}"
    AIPS_ENV_CREATED=0
    if [ ! -f ".env" ]; then
        if [ -f ".env.example" ]; then
            cp .env.example .env
        else
            touch .env
        fi
        AIPS_ENV_CREATED=1
    fi

    local dir_slug cur_id cur_web need_new=0
    dir_slug="$(aips_dir_slug)"
    cur_id="$(get_env_var AIPS_INSTANCE_ID)"
    cur_web="$(get_env_var AIPS_WEB_CONTAINER)"

    if [ "$force_new" = "1" ] || [ -z "$cur_id" ] || [ -z "$cur_web" ] || [ "$cur_web" = "wp-ai-scheduler-web" ]; then
        need_new=1
    else
        case "$cur_id" in
            "${dir_slug}-"*) ;;
            *) need_new=1 ;;   # .env copied from another worktree
        esac

        if [ "$need_new" = "0" ] && docker ps -a --format '{{.Names}}' 2>/dev/null | grep -qx "$cur_web"; then
            local existing_project existing_dir
            existing_project="$(docker inspect -f '{{ index .Config.Labels "com.docker.compose.project" }}' "$cur_web" 2>/dev/null || true)"
            existing_dir="$(docker inspect -f '{{ index .Config.Labels "com.docker.compose.project.working_dir" }}' "$cur_web" 2>/dev/null || true)"
            if [ -n "$existing_project" ] && [ "$existing_project" != "$(aips_compose_project)" ]; then
                need_new=1
            elif [ -n "$existing_dir" ] && [ "$(_aips_norm_path "$existing_dir")" != "$(_aips_norm_path "$PWD")" ]; then
                need_new=1
            fi
        fi
    fi

    if [ "$need_new" = "1" ]; then
        AIPS_INSTANCE_ID_VAL="$(generate_unique_instance_id "$dir_slug")"
        set_env_var AIPS_INSTANCE_ID   "${AIPS_INSTANCE_ID_VAL}"
        set_env_var AIPS_WEB_CONTAINER "wp-ai-scheduler-web-${AIPS_INSTANCE_ID_VAL}"
        set_env_var AIPS_DB_CONTAINER  "wp-ai-scheduler-db-${AIPS_INSTANCE_ID_VAL}"
        set_env_var AIPS_PMA_CONTAINER "wp-ai-scheduler-phpmyadmin-${AIPS_INSTANCE_ID_VAL}"
    else
        AIPS_INSTANCE_ID_VAL="$cur_id"
    fi
    AIPS_INSTANCE_ID_VAL="${AIPS_INSTANCE_ID_VAL:-default}"
}

# ---------------------------------------------------------------------------
# Host ports
# ---------------------------------------------------------------------------

# Split `docker ps --no-trunc --format '{{.ID}} {{.Ports}}'` lines ($2) into
# OWN_PUBLISHED_PORTS (containers whose full ID is listed in $1, one per line)
# and DOCKER_PUBLISHED_PORTS (every other running container, compose-managed or
# not, e.g. a stray `docker run` that holds 3307).
aips_classify_published_ports() {
    local own_ids="$1" all_lines="$2" id ports
    OWN_PUBLISHED_PORTS=""
    DOCKER_PUBLISHED_PORTS=""
    while IFS=' ' read -r id ports; do
        [ -z "$id" ] && continue
        if [ -n "$own_ids" ] && printf '%s\n' "$own_ids" | grep -qx "$id"; then
            OWN_PUBLISHED_PORTS+="${ports}"$'\n'
        else
            DOCKER_PUBLISHED_PORTS+="${ports}"$'\n'
        fi
    done <<< "$all_lines"
}

aips_init_port_probe() {
    ALLOCATED_PORTS=()
    # Docker is the only reliable source: on Docker Desktop for Windows a port
    # published by a container can refuse host TCP connects and still let
    # Python bind() it, so the socket probes below miss it. Never filter with
    # `label=com.docker.compose.project!=X`; that drops unlabeled containers.
    local own_ids all_lines
    own_ids="$(_aips_compose ps -q 2>/dev/null | tr -d '\r' || true)"
    all_lines="$(docker ps --no-trunc --format '{{.ID}} {{.Ports}}' 2>/dev/null | tr -d '\r' || true)"
    aips_classify_published_ports "$own_ids" "$all_lines"

    # A python that really runs (skips the Microsoft Store stub, which exits 49
    # on every call and would make every port look busy); empty if none.
    PY_BIN=""
    local candidate_py
    for candidate_py in python3 python; do
        if command -v "$candidate_py" >/dev/null 2>&1 && "$candidate_py" -c 'import socket' >/dev/null 2>&1; then
            PY_BIN="$candidate_py"
            break
        fi
    done
    # Bound the /dev/tcp connect probe: it can take seconds per port on Windows.
    TIMEOUT_BIN=""
    command -v timeout >/dev/null 2>&1 && TIMEOUT_BIN="timeout 1"
}

port_in_allocated_list() {
    local p="$1" ap
    for ap in ${ALLOCATED_PORTS[@]+"${ALLOCATED_PORTS[@]}"}; do
        [ "$ap" -eq "$p" ] && return 0
    done
    return 1
}

port_is_free() {
    local port="$1"
    [ -z "$port" ] && return 1
    port_in_allocated_list "$port" && return 1

    # Published by another container (also matches ranges such as 8100-8102->80).
    if printf '%s\n' "$DOCKER_PUBLISHED_PORTS" | grep -qE "[:-]${port}(-[0-9]+)?->"; then
        return 1
    fi

    # Our own running stack owns its published ports; the probes below would
    # otherwise mistake those listeners for someone else's.
    if printf '%s\n' "$OWN_PUBLISHED_PORTS" | grep -qE "[:-]${port}(-[0-9]+)?->"; then
        return 0
    fi

    # Something accepts connections on localhost (only exit 0 counts; a
    # timeout or refusal means nothing is listening).
    if $TIMEOUT_BIN bash -c "exec 3<>/dev/tcp/127.0.0.1/$port" 2>/dev/null; then
        return 1
    fi

    # Socket bind check. Only the explicit exit 99 means "in use"; any other
    # failure is an unusable interpreter, not a busy port.
    if [ -n "$PY_BIN" ]; then
        local rc=0
        "$PY_BIN" -c "import socket, sys
s = socket.socket()
try:
    s.bind(('', int(sys.argv[1])))
except OSError:
    sys.exit(99)
finally:
    s.close()" "$port" >/dev/null 2>&1 || rc=$?
        [ "$rc" -eq 99 ] && return 1
    fi

    return 0
}

# Results come back in PICKED_PORT (not stdout) so ALLOCATED_PORTS updates are
# not lost in a $(...) subshell.
find_random_free_port() {
    local min="$1" max="$2"
    local span=$(( max - min + 1 ))
    local candidate attempt=0
    PICKED_PORT=""

    while [ "$attempt" -lt 100 ]; do
        candidate=$(( min + (RANDOM % span) ))
        if port_is_free "$candidate"; then
            ALLOCATED_PORTS+=("$candidate")
            PICKED_PORT="$candidate"
            return 0
        fi
        attempt=$((attempt + 1))
    done

    candidate="$min"
    while [ "$candidate" -le "$max" ]; do
        if port_is_free "$candidate"; then
            ALLOCATED_PORTS+=("$candidate")
            PICKED_PORT="$candidate"
            return 0
        fi
        candidate=$((candidate + 1))
    done

    echo "Error: Could not find a free port in range ${min}-${max}" >&2
    return 1
}

pick_or_keep_port() {
    local current="$1" min="$2" max="$3" force_random="${4:-0}"
    if [ "$force_random" != "1" ] && [ "${AIPS_RANDOMIZE_PORTS:-0}" != "1" ] && [ -n "$current" ] && port_is_free "$current"; then
        ALLOCATED_PORTS+=("$current")
        PICKED_PORT="$current"
    else
        find_random_free_port "$min" "$max"
    fi
}

# Keep each host port in .env that is free (or already ours), move the others to
# a free port in their range. $1=1 moves all of them.
aips_ensure_free_ports() {
    local force_random="${1:-0}"
    aips_init_port_probe

    local key range min max
    for spec in WP_PORT:8100-8899 PHPMYADMIN_PORT:8900-9699 MYSQL_PORT:3310-3999 XDEBUG_PORT:9700-9999; do
        key="${spec%%:*}"; range="${spec#*:}"; min="${range%-*}"; max="${range#*-}"
        pick_or_keep_port "$(get_env_var "$key")" "$min" "$max" "$force_random" || return 1
        if ! [[ "$PICKED_PORT" =~ ^[0-9]+$ ]] || [ "$PICKED_PORT" -le 0 ] || [ "$PICKED_PORT" -gt 65535 ]; then
            echo "Error: Invalid port allocated for ${key}: '${PICKED_PORT}'." >&2
            return 1
        fi
        set_env_var "$key" "$PICKED_PORT"
    done
}

# Full preflight for the test runners: identity + free ports, and
# AIPS_SKIP_API_KEY_CHECK=1 when .env was just created (tests need no AI key).
aips_ensure_test_env() {
    local force_new="${1:-0}"
    aips_ensure_instance_env "$force_new"
    if [ "$AIPS_ENV_CREATED" = "1" ]; then
        set_env_var AIPS_SKIP_API_KEY_CHECK "1"
        echo "[env] Created .env from .env.example (instance: ${AIPS_INSTANCE_ID_VAL})."
    fi
    aips_ensure_free_ports "$force_new"
}

# ---------------------------------------------------------------------------
# compose up with collision recovery
# ---------------------------------------------------------------------------

# Run `compose up <args...>`, streaming its output. Another stack (a sibling
# worktree, a stray `docker run`, a parallel agent that raced us to a port) can
# still take a port between the preflight and `up`, so recover instead of
# failing: a port collision moves only this stack's ports (identity, project
# and DB volume are kept); a container-name clash gets a new identity. Up to
# AIPS_UP_ATTEMPTS (default 3) attempts. Returns compose's exit code.
aips_compose_up() {
    local attempts="${AIPS_UP_ATTEMPTS:-3}" attempt=1 rc log
    log="$(mktemp "${TMPDIR:-/tmp}/aips-compose-up.XXXXXX")"
    while :; do
        # compose's own status, with or without pipefail; `|| true` keeps a
        # caller's `set -e` from exiting before we can retry.
        rc=0
        { _aips_compose up "$@" 2>&1 | tee "$log"; rc="${PIPESTATUS[0]}"; } || true
        [ "$rc" -eq 0 ] && break
        if [ "$attempt" -ge "$attempts" ]; then
            echo "[env] docker compose up failed after ${attempt} attempts." >&2
            break
        fi
        if grep -qiE 'port is already allocated|address already in use|ports are not available' "$log"; then
            echo "[env] Host port collision; picking new free ports in .env and retrying (${attempt}/${attempts})..." >&2
            aips_ensure_free_ports 1 || break
        elif grep -qiE 'is already in use by container|Conflict\.' "$log"; then
            echo "[env] Container name collision; new instance identity in .env, retrying (${attempt}/${attempts})..." >&2
            aips_ensure_instance_env 1
        else
            break
        fi
        attempt=$((attempt + 1))
    done
    rm -f "$log"
    return "$rc"
}

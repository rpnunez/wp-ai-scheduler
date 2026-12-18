#!/usr/bin/env bash
# Shared .env, instance ID, container name, and free-port provisioning helpers.
# Sourced by scripts/test-session.sh and scripts/run-docker-test.sh (start-dev.sh
# still carries its own copy of the port/instance logic).

# Upsert KEY=VALUE in .env: replace an existing line, otherwise append.
set_env_var() {
    local key="$1" value="$2"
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

generate_unique_instance_id() {
    local slug="${1:-aips}"
    local suffix
    suffix="$(od -An -N2 -tx1 /dev/urandom 2>/dev/null | tr -d ' \n')"
    if [ -z "$suffix" ]; then
        suffix="$(printf '%04x' $(( RANDOM % 65536 )))"
    fi
    printf '%s-%s' "$slug" "$suffix"
}

# Ensure .env exists (from .env.example) and has a non-colliding
# AIPS_INSTANCE_ID, COMPOSE_PROJECT_NAME, and container names.
# Sets AIPS_ENV_CREATED=1 if .env was newly created, and AIPS_INSTANCE_ID_VAL.
aips_ensure_instance_env() {
    local force_new="${1:-0}"
    AIPS_ENV_CREATED=0

    if [ ! -f ".env" ]; then
        if [ -f ".env.example" ]; then
            cp .env.example .env
            AIPS_ENV_CREATED=1
        else
            touch .env
            AIPS_ENV_CREATED=1
        fi
    fi

    local dir_slug
    dir_slug="$(basename "$PWD" | tr '[:upper:]' '[:lower:]' | sed -e 's/[^a-z0-9]/-/g' -e 's/-\+/-/g' -e 's/^-//' -e 's/-$//' | cut -c1-12)"
    dir_slug="${dir_slug:-aips}"

    local cur_instance_id cur_web_container cur_compose_project
    cur_instance_id="$(get_env_var AIPS_INSTANCE_ID)"
    cur_web_container="$(get_env_var AIPS_WEB_CONTAINER)"
    cur_compose_project="$(get_env_var COMPOSE_PROJECT_NAME)"

    # A missing COMPOSE_PROJECT_NAME is NOT a reason to regenerate: stacks made
    # by start-dev.sh run under the default project (the directory name), and
    # switching projects would orphan their containers and DB volume.
    local need_new_instance=0
    if [ "$force_new" = "1" ] || [ -z "$cur_instance_id" ] || [ -z "$cur_web_container" ] || [ "$cur_web_container" = "wp-ai-scheduler-web" ]; then
        need_new_instance=1
    else
        case "$cur_instance_id" in
            "${dir_slug}-"*) ;;
            *) need_new_instance=1 ;;
        esac

        if [ "$need_new_instance" = "0" ] && docker ps -a --format '{{.Names}}' 2>/dev/null | grep -q "^${cur_web_container}$"; then
            local existing_project existing_dir
            existing_project="$(docker inspect -f '{{ index .Config.Labels "com.docker.compose.project" }}' "$cur_web_container" 2>/dev/null || true)"
            if [ -n "$cur_compose_project" ] && [ -n "$existing_project" ] && [ "$existing_project" != "$cur_compose_project" ]; then
                need_new_instance=1
            else
                existing_dir="$(docker inspect -f '{{ index .Config.Labels "com.docker.compose.project.working_dir" }}' "$cur_web_container" 2>/dev/null || true)"
                local current_dir="$PWD"
                if [ -n "$existing_dir" ] && command -v cygpath >/dev/null 2>&1; then
                    # Docker Desktop labels use Windows paths; Git Bash uses /c/ paths.
                    existing_dir="$(cygpath -m "$existing_dir")"
                    current_dir="$(cygpath -m "$current_dir")"
                fi
                if [ -n "$existing_dir" ] && [ "$existing_dir" != "$current_dir" ]; then
                    need_new_instance=1
                fi
            fi
        fi
    fi

    if [ "$need_new_instance" = "1" ]; then
        AIPS_INSTANCE_ID_VAL="$(generate_unique_instance_id "$dir_slug")"
        set_env_var AIPS_INSTANCE_ID     "${AIPS_INSTANCE_ID_VAL}"
        set_env_var COMPOSE_PROJECT_NAME "wp-ai-scheduler-${AIPS_INSTANCE_ID_VAL}"
        set_env_var AIPS_WEB_CONTAINER   "wp-ai-scheduler-web-${AIPS_INSTANCE_ID_VAL}"
        set_env_var AIPS_DB_CONTAINER    "wp-ai-scheduler-db-${AIPS_INSTANCE_ID_VAL}"
        set_env_var AIPS_PMA_CONTAINER   "wp-ai-scheduler-phpmyadmin-${AIPS_INSTANCE_ID_VAL}"
    else
        AIPS_INSTANCE_ID_VAL="$cur_instance_id"
    fi
    AIPS_INSTANCE_ID_VAL="${AIPS_INSTANCE_ID_VAL:-default}"
}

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
    local own_ids all_lines compose_cmd
    if [ -n "${COMPOSE[*]+x}" ]; then
        compose_cmd=("${COMPOSE[@]}")
    else
        compose_cmd=(docker compose)
    fi
    own_ids="$("${compose_cmd[@]}" ps -q 2>/dev/null | tr -d '\r' || true)"
    all_lines="$(docker ps --no-trunc --format '{{.ID}} {{.Ports}}' 2>/dev/null | tr -d '\r' || true)"
    aips_classify_published_ports "$own_ids" "$all_lines"
    PY_BIN=""
    for candidate_py in python3 python; do
        if command -v "$candidate_py" >/dev/null 2>&1 && "$candidate_py" -c 'import socket' >/dev/null 2>&1; then
            PY_BIN="$candidate_py"
            break
        fi
    done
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

    if printf '%s\n' "$DOCKER_PUBLISHED_PORTS" | grep -qE "[:-]${port}(-[0-9]+)?->"; then
        return 1
    fi

    # A running stack already owns its published ports. The TCP/bind probes
    # below would otherwise mistake those listeners for another clone.
    if printf '%s\n' "$OWN_PUBLISHED_PORTS" | grep -qE "[:-]${port}(-[0-9]+)?->"; then
        return 0
    fi

    if $TIMEOUT_BIN bash -c "exec 3<>/dev/tcp/127.0.0.1/$port" 2>/dev/null; then
        return 1
    fi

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

# Validate or allocate free ports in .env. Pass force_random=1 to force new ports.
aips_ensure_free_ports() {
    local force_random="${1:-0}"
    aips_init_port_probe

    local cur_wp cur_pma cur_mysql cur_xdebug
    cur_wp="$(get_env_var WP_PORT)"
    cur_pma="$(get_env_var PHPMYADMIN_PORT)"
    cur_mysql="$(get_env_var MYSQL_PORT)"
    cur_xdebug="$(get_env_var XDEBUG_PORT)"

    local wp_pick pma_pick mysql_pick xdebug_pick
    pick_or_keep_port "$cur_wp"     8100 8899 "$force_random"; wp_pick="$PICKED_PORT"
    pick_or_keep_port "$cur_pma"    8900 9699 "$force_random"; pma_pick="$PICKED_PORT"
    pick_or_keep_port "$cur_mysql"  3310 3999 "$force_random"; mysql_pick="$PICKED_PORT"
    pick_or_keep_port "$cur_xdebug" 9700 9999 "$force_random"; xdebug_pick="$PICKED_PORT"

    set_env_var WP_PORT         "${wp_pick}"
    set_env_var PHPMYADMIN_PORT "${pma_pick}"
    set_env_var MYSQL_PORT      "${mysql_pick}"
    set_env_var XDEBUG_PORT     "${xdebug_pick}"
}

# Full preflight for test runners: ensure .env, unique instance/project, free ports,
# and AIPS_SKIP_API_KEY_CHECK=1 when .env was newly created.
aips_ensure_test_env() {
    local force_new="${1:-0}"
    aips_ensure_instance_env "$force_new"
    if [ "$AIPS_ENV_CREATED" = "1" ]; then
        set_env_var AIPS_SKIP_API_KEY_CHECK "1"
        echo "[test-env] Created .env from .env.example (instance: ${AIPS_INSTANCE_ID_VAL})."
    fi
    aips_ensure_free_ports "$force_new"
}

#!/usr/bin/env bash
# Tests run-docker-test.sh argument parsing and scripts/lib/env-provision.sh
# (no stack needed; reads `docker ps` when Docker is available).
# Usage: bash scripts/tests/test-run-docker-test.sh

set -uo pipefail

SCRIPT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/run-docker-test.sh"
FAILED=0

# expect <name> <expected FILES=> <expected ARGS=> -- <runner args...>
expect() {
  local name="$1" want_files="$2" want_args="$3"
  shift 4
  local out
  out="$(AIPS_TEST_DRY_RUN=1 bash "$SCRIPT" "$@")"
  if [ "$out" != "FILES=$want_files"$'\n'"ARGS=$want_args" ]; then
    echo "FAIL: $name"
    echo "  got:  ${out//$'\n'/ | }"
    echo "  want: FILES=$want_files | ARGS=$want_args"
    FAILED=1
  else
    echo "ok:   $name"
  fi
}

expect "no args runs the whole suite" "" "--fail-on-empty-test-suite --no-coverage" --
expect "one file" "tests/A.php" "--fail-on-empty-test-suite --no-coverage" -- tests/A.php
expect "several files" "tests/A.php tests/B.php" "--fail-on-empty-test-suite --no-coverage" -- tests/A.php tests/B.php
expect "filter value is not a file" "tests/A.php" "--fail-on-empty-test-suite --filter foo.php --no-coverage" -- tests/A.php --filter foo.php
expect "leading-slash filter kept intact" "tests/A.php" "--fail-on-empty-test-suite --filter /^Test_A/ --no-coverage" -- tests/A.php --filter '/^Test_A/'
expect "option values that are not .php stay options" "" "--fail-on-empty-test-suite --default-time-limit 5 --testdox-html out.html --no-coverage" -- --default-time-limit 5 --testdox-html out.html
expect "--bootstrap value is not a test file" "tests/A.php" "--fail-on-empty-test-suite --bootstrap tests/boot.php --no-coverage" -- --bootstrap tests/boot.php tests/A.php
expect "--fresh is consumed" "" "--fail-on-empty-test-suite --no-coverage" -- --fresh
expect "explicit coverage disables --no-coverage" "tests/A.php tests/B.php" "--fail-on-empty-test-suite --coverage-text" -- tests/A.php tests/B.php --coverage-text
expect "--list-tests passes through" "" "--fail-on-empty-test-suite --list-tests --no-coverage" -- --list-tests

# A running stack's published port must survive preflight even when a TCP
# probe sees its listener; another project's published port must not.
source "$(dirname "$SCRIPT")/lib/env-provision.sh"
ALLOCATED_PORTS=()
OWN_PUBLISHED_PORTS='0.0.0.0:8199->80/tcp'
DOCKER_PUBLISHED_PORTS='0.0.0.0:8299->80/tcp'
TIMEOUT_BIN=true
PY_BIN=""
if port_is_free 8199 && ! port_is_free 8299; then
  echo "ok:   keep own published port and reject another project's port"
else
  echo "FAIL: own and foreign published port handling"
  FAILED=1
fi

# Classification is by container ID: a container with no compose label (a stray
# `docker run` holding 3307) must count as foreign, and our own stack's ports
# must stay ours.
aips_classify_published_ports "ownid1" "ownid1 0.0.0.0:3350->3306/tcp
strayid 0.0.0.0:3307->3306/tcp, [::]:3307->3306/tcp
idleid 8082/tcp"
ALLOCATED_PORTS=()
if ! port_is_free 3307 && port_is_free 3350; then
  echo "ok:   unlabeled foreign container's port is busy, own port is kept"
else
  echo "FAIL: classification by container ID"
  FAILED=1
fi

# ---- identity and compose-up recovery (scripts/lib/env-provision.sh) -------
# Each case runs in a throwaway directory named like a checkout.
SANDBOX="$(mktemp -d)"
trap 'rm -rf "$SANDBOX"' EXIT

ok() { echo "ok:   $1"; }
fail() { echo "FAIL: $1"; FAILED=1; }

# start-dev.sh and the test runners must agree on the slug, or a test run
# re-provisions (and orphans) a stack start-dev.sh created.
mkdir -p "$SANDBOX/wp-ai-scheduler"
(
  cd "$SANDBOX/wp-ai-scheduler" || exit 1
  [ "$(aips_dir_slug)" = "paischeduler" ] || exit 1
  printf 'AIPS_INSTANCE_ID=paischeduler-ab12\nAIPS_WEB_CONTAINER=wp-ai-scheduler-web-paischeduler-ab12\n' > .env
  aips_ensure_instance_env
  [ "$AIPS_INSTANCE_ID_VAL" = "paischeduler-ab12" ] && [ "$AIPS_ENV_CREATED" = "0" ]
) && ok "identity created by start-dev.sh is kept" || fail "identity created by start-dev.sh is kept"

# An .env copied from another checkout gets its own identity.
(
  cd "$SANDBOX/wp-ai-scheduler" || exit 1
  printf 'AIPS_INSTANCE_ID=othercheckout-ab12\nAIPS_WEB_CONTAINER=wp-ai-scheduler-web-othercheckout-ab12\n' > .env
  aips_ensure_instance_env
  case "$AIPS_INSTANCE_ID_VAL" in paischeduler-????) ;; *) exit 1 ;; esac
  [ "$(get_env_var AIPS_WEB_CONTAINER)" = "wp-ai-scheduler-web-${AIPS_INSTANCE_ID_VAL}" ]
) && ok "copied .env gets a new identity" || fail "copied .env gets a new identity"

# A port collision at `up` moves ports but keeps the identity, then retries.
(
  cd "$SANDBOX/wp-ai-scheduler" || exit 1
  printf 'AIPS_INSTANCE_ID=paischeduler-ab12\nAIPS_WEB_CONTAINER=wp-ai-scheduler-web-paischeduler-ab12\nMYSQL_PORT=3307\n' > .env
  # compose runs inside a pipeline (a subshell), so count calls in a file.
  : > up_calls
  fake_compose() {
    case "$1" in
      ps) return 0 ;;
      up)
        echo x >> up_calls
        if [ "$(wc -l < up_calls)" -eq 1 ]; then
          echo "Bind for 0.0.0.0:3307 failed: port is already allocated"
          return 1
        fi
        echo "started" ;;
    esac
  }
  COMPOSE=(fake_compose)
  aips_compose_up -d db web >/dev/null 2>&1 || exit 1
  [ "$(wc -l < up_calls)" -eq 2 ] \
    && [ "$(get_env_var MYSQL_PORT)" != "3307" ] \
    && [ "$(get_env_var AIPS_INSTANCE_ID)" = "paischeduler-ab12" ]
) && ok "port collision at up: new ports, same identity, retried" || fail "port collision at up: new ports, same identity, retried"

# A failure that is not a collision is returned at once, not retried.
(
  cd "$SANDBOX/wp-ai-scheduler" || exit 1
  : > up_calls
  fake_compose() { [ "$1" = up ] && { echo x >> up_calls; echo "unhealthy"; return 3; }; return 0; }
  COMPOSE=(fake_compose)
  rc=0; aips_compose_up -d >/dev/null 2>&1 || rc=$?
  [ "$rc" -eq 3 ] && [ "$(wc -l < up_calls)" -eq 1 ]
) && ok "other up failures return compose's code without retry" || fail "other up failures return compose's code without retry"

exit "$FAILED"

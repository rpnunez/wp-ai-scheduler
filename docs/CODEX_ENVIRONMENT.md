# AIPS on Codex Cloud

This profile prepares a private, reusable Linux environment with managed Docker,
the existing WordPress/MariaDB stack, PHPUnit, an authenticated WordPress preview,
and Google Gemini through the WordPress AI Client. It is independent of the
Cursor and Claude environment PRs; neither needs to merge first.

## Environment fields

| Field | Value |
| --- | --- |
| Environment name | `AIPS — Development` |
| Description | `WordPress AI Post Scheduler development with managed Docker, PHPUnit, private WordPress preview, and live Google Gemini generation.` |
| Repository | `rpnunez/wp-ai-scheduler`; use the implementation branch while preparing, then `main` after merge |
| Start skill | Paste the startup instructions below |
| Install script | `bash scripts/codex-environment-install.sh` |
| Working directory | Absolute repository checkout root reported by `pwd` in the cloud setup session |
| Enable all public internet access | Off |
| Enable package manager domains | On |
| SSH access | Off |
| HTTP preview port | `3000` |
| Environment variables | `WP_PORT=3000`, `AIPS_SKIP_API_KEY_CHECK=1`, `XDEBUG_MODE=off`, `WP_CORE_SOURCE=image` |
| HTTP secret | Key `GOOGLE_API_KEY`; privately enter the real key; allowed domain `generativelanguage.googleapis.com` |
| Privacy / Who can use | Only me |
| Delete environment | No action |
| Publish | After setup verification; validate again in a new task |

Start skill field:

```text
Read and follow .agents/skills/aips-codex-start/SKILL.md in the checked-out
wp-ai-scheduler repository. Discover the current port-3000 HTTP preview origin,
then run bash scripts/codex-environment-start.sh from the repository root with
AIPS_CODEX_PREVIEW_URL set to that origin. Report WordPress/plugins, PHPUnit
prerequisites, preview, and Gemini readiness separately. Do not make AI calls
automatically or print environment, proxy, or credential values.
```

No extra repositories, SSH, database preview ports, MCP servers, or browser
automation packages are required. Working directory must be the cloud checkout,
not a Windows path or another agent provider's `/agent` directory.

### Allowed domains

Add the following hosts when not already covered by the effective package-manager
preset. Validate image pulls, builds, Composer installs, and WordPress plugin
downloads in setup; add only additional redirect hosts actually required.

| Purpose | Hosts |
| --- | --- |
| Composer | `getcomposer.org`, `packagist.org`, `repo.packagist.org` |
| GitHub API/assets | `api.github.com`, `raw.githubusercontent.com` |
| Docker images | `auth.docker.io`, `registry-1.docker.io`, `production.cloudflare.docker.com` |
| PHP extension | `pecl.php.net` |
| WordPress | `wordpress.org`, `api.wordpress.org`, `downloads.wordpress.org` |
| Gemini | `generativelanguage.googleapis.com` |

Keep the managed proxy and TLS verification enabled. Codex's package-manager
preset also supplies base OS package and GitHub release hosts; verify the current
effective policy rather than assuming all dependency hosts are included.

### Gemini secret

Enter the real key only under **HTTP secrets** in Codex settings. Do not add a
direct environment variable named `GOOGLE_API_KEY`, paste the key into a chat, or
copy a local `.env` into this environment. Codex gives the process a placeholder
and substitutes the real value on matching HTTPS requests to the allowed domain
on port 443. The connector stores only that placeholder.

The managed proxy and CA must reach the **web container**, not just a host curl
command. Startup configures WordPress proxy constants, the managed CA bundle,
and the connector options. A configured placeholder is reported separately from
successful live generation. PHPUnit does not require a real provider key.

## Prepare and publish

1. Create a Codex Cloud environment with a checkout containing these files.
   Select the implementation branch until it has merged. Configure the fields
   above. Have Codex determine the actual checkout root and save it as the working
   directory for both scripts.
2. In setup, confirm Linux, Python 3, Bash, Make, managed Docker/Compose, inherited
   HTTPS proxy, and `CODEX_PROXY_CERT` are available. The scripts use the existing
   managed daemon; they do not install a second daemon or change socket permissions.
3. Run the install script. It builds the repository Dockerfile using a temporary
   BuildKit CA secret, pulls MariaDB, starts only `db` and `web`, runs
   `make composer-install`, and checks prerequisites. It stops services it started
   even on failure and preserves data volumes and services already running.
4. Discover the environment's current authenticated port-3000 portal. In the
   startup shell, set its exact HTTPS origin and start the site:

   ```bash
   export AIPS_CODEX_PREVIEW_URL='https://THE-VERIFIED-PREVIEW-HOST'
   bash scripts/codex-environment-start.sh
   ```

   Replace the example host with the portal reported by Codex; do not use it
   literally. Startup reuses cached images and regenerates task-specific settings.
5. Validate the acceptance checks below. Save the environment configuration and
   publish. Start a **new task** from that published version and repeat the checks
   to verify snapshot restore. Existing tasks keep their own state.

Codex's install/start fields and network-secret semantics are documented in
[Cloud environments](https://learn.chatgpt.com/docs/environments/cloud-environments).

## Generated configuration and lifecycle

If the checkout already has a local `.env`, the helper moves it to the private,
ignored `.artifacts/codex-environment/previous.env` before creating the cloud
profile. It never overwrites that backup; restore it manually if you need the
earlier Compose project. Its generated `.env` selects a checkout-specific Compose project and the ignored configuration under
`.artifacts/codex-environment/`. Consequently ordinary `docker compose` and `make`
commands from the root use the same isolated stack. Avoid overriding `COMPOSE_FILE`
or `COMPOSE_PROJECT_NAME` in your shell.

Configuration is derived from the current repository's resolved Compose file on
each startup. It removes database/debugger port publishing, leaves phpMyAdmin
behind an unused profile, and exposes only WordPress on `0.0.0.0:3000`. A port
conflict fails instead of silently switching ports. No production plugin setting
or Docker daemon configuration changes.

The CA bundle combines system roots with the managed proxy CA. Builds mount it
only during RUN steps and map the managed proxy hostname for BuildKit. The web container mounts it read-only, alongside the
development-only PHP bootstrap. The WordPress HTTP CA hook is mounted as a
directory before the first entrypoint run, so connector downloads can use it. The bootstrap defines proxy settings before
WordPress loads, supplies its HTTP API with the CA bundle, and enables HTTPS/home
URLs only for the explicitly configured preview host. Local health checks retain
their localhost origin. No arbitrary forwarded-host headers are trusted.
The entrypoint leaves the bind-mounted plugin checkout owned by the cloud user.
The runtime bootstrap allows WordPress's official HTTPS plugin archives through
the managed proxy when container DNS cannot resolve their hostname.

An admin password is generated on the first install and retained in the ignored,
owner-readable `.env`. For manual login, retrieve only that specific value in the
private cloud setup UI or reset the development admin password privately; do not
dump the file into task logs. Username is `admin`. Do not publish credentials in
the setup report.

The `.env` and generated Compose file are private runtime configuration: the latter
contains proxy values and the provider placeholder. Never print or commit them.
Generated configuration, certificates, and attachments are excluded from Docker's
build context. Rebuild and republish when the Dockerfile or dependencies change;
ordinary startup does not rebuild or run `start-dev.sh`.

## Acceptance checks

- Run installation twice and startup twice. Confirm the same site data survives
  and only setup-owned services stop on normal exit. After a forced termination,
  rerun installation to recover this checkout's stack; signal traps cannot run
  after a forced kill. Check failures for missing Docker/proxy/CA,
  denied dependency hosts, a pre-existing `.env` and backup, uncached images, and occupied port
  3000. A missing secret should report Gemini pending while leaving coding/tests
  available.
- Through the authenticated preview, log in, open an AIPS admin page, and verify
  CSS/JS, AJAX, REST, and redirects stay on the preview origin. Check WordPress's
  debug log for errors without exposing credentials.
- Explicitly request **one short draft** through AIPS. Confirm the selected provider
  is WordPress AI Client with Google, and generation succeeds. Do not publish,
  schedule, or use a batch. Never make a paid request automatically on startup.
- Run the existing test protocol from the repository root:

  ```bash
  make test-session ARGS="tests/Test_AIPS_Admin_Menu.php tests/Test_AIPS_DB_Migrations.php"
  ```

  All selected files belong to one invocation. Services already running for the
  preview remain running. When finished with a task-owned preview, use `make stop`;
  never use `down`, `down -v`, reset, or prune as cleanup. Report what started and
  stopped. See [TESTING.md](../TESTING.md) for the canonical policy and full-suite
  requirement before opening a PR.
- Run focused tooling checks:

  ```bash
  bash -n scripts/codex-environment-install.sh scripts/codex-environment-start.sh
  python3 -m unittest discover -s scripts/codex/tests -v
  php -l scripts/codex/runtime.php
  ```

Keep the setup report explicit: service/plugin readiness, focused PHPUnit result,
preview browser result, live Gemini draft result, and fresh-published-task result.
Do not label pending cloud-only checks as passed based on local syntax checks.

## Troubleshooting and updates

- **Docker unavailable:** verify the selected environment's managed Docker status
  and socket. Request platform recovery rather than replacing the daemon.
- **Existing `.env` backup:** if `previous.env` already exists and `.env` has been
  replaced with another profile, inspect and preserve both files before retrying.
- **Build/download denied:** check the actual failed host and redirect against the
  saved policy. Distinguish proxy, CA, registry, and service authorization errors.
  Do not disable TLS verification or enable unrestricted access as a shortcut.
- **Preview pending or redirecting:** discover the current portal, export its
  exact HTTPS origin, and rerun startup. The hostname must match the request host.
- **Gemini pending/unauthorized:** check the HTTP secret key, allowed domain and
  HTTPS proxy/CA inside WordPress. Recreate the web container through startup after
  secret changes, then explicitly repeat the draft check. A host-only API call is
  insufficient proof of the connector path.
- **PHPUnit missing:** with the prepared stack up, run `make composer-install` once.
  Composer installs can regenerate tracked vendor metadata; inspect the diff and
  keep incidental generated changes out of the environment implementation commit.
- **Changed dependencies/image:** update setup from the desired revision, rerun
  installation, verify, and republish. Verify again from a new task.

## Implementation verification status

Local checks on 2026-12-09:

- The generator/bootstrap tests pass, including validation of the generated model
  by the actual Compose CLI, both `extra_hosts` formats, isolated ports, managed
  proxy/CA propagation, missing-key behavior, changed preview origins, and rejection
  of untrusted preview hosts.
- Bash syntax and PHP syntax checks pass. The helper correctly refuses installation
  on a Windows workstation before writing cloud configuration.
- The focused PHPUnit batch above passed on the pre-existing development stack:
  **50 tests, 243 assertions**. It started/stopped no services and preserved both
  running services. This verifies the existing test path, not the Codex cloud profile.

At the time of those local checks, cloud installation and validation had not run.

Cloud setup check on 2026-12-21: the image built, Composer installed development
dependencies, and WordPress plus AIPS, AI, and the Google connector started.
The local login request returned HTTP 200. The Codex helper tests passed (10
passed, 4 skipped because host PHP is unavailable). A focused lock test ran 10
tests with 41 assertions and one skip. The documented admin/menu plus migration
batch ran 55 tests with 27 failures; a fresh test database produced the same
failures, including menu expectation and missing migration table assertions.
Authenticated preview/browser checks, live Gemini generation, and a new-task
snapshot restore have not been verified.

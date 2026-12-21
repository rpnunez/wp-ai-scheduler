#!/usr/bin/env python3
"""Generate an isolated Compose profile from the repository's current configuration.

Only the ignored .env and .artifacts/codex-environment/ files are generated.
Proxy addresses, CA paths and secret placeholders are refreshed for each task.
"""

import argparse
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import platform
import re
import secrets
import socket
import subprocess
import sys
from urllib.parse import urlsplit

ROOT = Path(__file__).resolve().parents[2]
STATE = ROOT / '.artifacts' / 'codex-environment'
MARKER = '# AIPS Codex environment: generated; do not copy to local development.'


def run(*args, capture=False, env=None):
    return subprocess.run(args, cwd=ROOT, check=True, text=True,
                          stdout=subprocess.PIPE if capture else None, env=env)


def preview_url(value):
    """Accept an explicit origin, never trust arbitrary incoming forwarded hosts."""
    if not value:
        return ''
    parsed = urlsplit(value)
    if (parsed.scheme != 'https' or not parsed.hostname or parsed.username
            or parsed.password or parsed.query or parsed.fragment
            or parsed.path not in ('', '/') or parsed.port not in (None, 443)):
        raise ValueError('AIPS_CODEX_PREVIEW_URL must be an HTTPS origin without a path or credentials.')
    return value.rstrip('/')


def proxy_hosts(environ):
    """Map the managed proxy hostname for inner containers without changing its URL."""
    hosts = {}
    for key in ('HTTP_PROXY', 'HTTPS_PROXY', 'http_proxy', 'https_proxy'):
        if not environ.get(key):
            continue
        parsed = urlsplit(environ[key])
        if parsed.scheme not in ('http', 'https') or not parsed.hostname:
            raise ValueError('The managed proxy configuration has an unsupported URL.')
        address = socket.gethostbyname(parsed.hostname)
        if ipaddress.ip_address(address).is_loopback:
            raise ValueError('The managed proxy resolves to loopback and cannot be used in the web container.')
        hosts[parsed.hostname] = address
    return hosts


def configure(config, environ, state, repo):
    """Apply cloud-only changes to a resolved, ordinary Compose configuration."""
    web = config['services']['web']
    db = config['services']['db']
    # Use the normal names within an isolated project; do not share local containers.
    for service in config['services'].values():
        service.pop('container_name', None)
    db['ports'] = []
    web['ports'] = [{'target': 80, 'published': '3000', 'host_ip': '0.0.0.0', 'protocol': 'tcp'}]
    config['services']['phpmyadmin']['profiles'] = ['codex-unused']
    config['services']['phpmyadmin']['ports'] = []
    web['image'] = config['name'] + '-web:codex'
    web['build']['context'] = str(repo)
    web['build']['dockerfile'] = str(state / 'Dockerfile')
    web['build']['secrets'] = ['codex_ca']
    build_args = dict(web['build'].get('args', {}))
    for key in ('HTTP_PROXY', 'HTTPS_PROXY', 'http_proxy', 'https_proxy', 'NO_PROXY', 'no_proxy'):
        if environ.get(key):
            build_args[key] = environ[key]
    web['build']['args'] = build_args
    config['secrets'] = {'codex_ca': {'file': str(state / 'ca-certificates.crt')}}
    web['volumes'].extend([
        {'type': 'bind', 'source': str(state / 'ca-certificates.crt'),
         'target': '/etc/ssl/certs/ca-certificates.crt', 'read_only': True},
        {'type': 'bind', 'source': str(repo / 'scripts/codex/runtime.php'),
         'target': '/opt/aips-codex/runtime.php', 'read_only': True},
        {'type': 'bind', 'source': str(repo / 'scripts/codex/mu-plugins'),
         'target': '/var/www/html/wp-content/mu-plugins', 'read_only': True},
        {'type': 'bind', 'source': str(state / 'runtime.ini'),
         'target': '/usr/local/etc/php/conf.d/zzz-codex.ini', 'read_only': True},
    ])
    env = web['environment']
    # Resolved Compose models can contain paths relative to their original file.
    for service in config['services'].values():
        for volume in service.get('volumes', []):
            if volume.get('type') == 'bind' and not Path(volume['source']).is_absolute():
                volume['source'] = str(repo / volume['source'])
    for key in ('HTTP_PROXY', 'HTTPS_PROXY', 'http_proxy', 'https_proxy'):
        env[key] = environ.get(key, '')
    bypass = environ.get('NO_PROXY', environ.get('no_proxy', ''))
    env['NO_PROXY'] = env['no_proxy'] = ','.join(filter(None, [bypass, 'localhost,127.0.0.1,db,web']))
    env.update({
        'AIPS_CODEX_ENVIRONMENT': '1',
        'WP_SITE_URL': 'http://localhost:3000',
        'AIPS_CODEX_PREVIEW_URL': preview_url(environ.get('AIPS_CODEX_PREVIEW_URL', '')),
        'AIPS_AI_PROVIDER': 'wp_ai_client',
        'DEFAULT_AI_CONNECTOR_PLUGIN': 'ai-provider-for-google',
        'GOOGLE_API_KEY': environ.get('GOOGLE_API_KEY', ''),
        'OPENAI_API_KEY': '', 'ANTHROPIC_API_KEY': '',
        'XDEBUG_MODE': 'off', 'WP_CORE_SOURCE': 'image', 'ENTRYPOINT_DEBUG': '0',
        'CURL_CA_BUNDLE': '/etc/ssl/certs/ca-certificates.crt',
        'SSL_CERT_FILE': '/etc/ssl/certs/ca-certificates.crt',
        'COMPOSER_CAFILE': '/etc/ssl/certs/ca-certificates.crt',
    })
    # Compose versions emit either a mapping or HOST=IP strings.
    existing_hosts = web.get('extra_hosts', {})
    if isinstance(existing_hosts, list):
        existing_hosts = dict(item.split('=', 1) if '=' in item else item.split(':', 1)
                              for item in existing_hosts)
    managed_hosts = proxy_hosts(environ)
    web['extra_hosts'] = dict(existing_hosts, **managed_hosts)
    # BuildKit does not inherit service extra_hosts; PECL and apt need the same
    # proxy hostname mapping while building the image.
    web['build']['extra_hosts'] = managed_hosts
    return config


def ensure_dotenv(dotenv, state, project):
    """Preserve an existing local profile before selecting the Codex profile."""
    if dotenv.exists() and dotenv.read_text().startswith(MARKER):
        return
    if dotenv.exists():
        backup = state / 'previous.env'
        if backup.exists():
            raise ValueError('Existing .env is not owned by this Codex profile and its backup already exists.')
        # Keep the previous stack's ports, project name, and credentials intact.
        dotenv.replace(backup)
        backup.chmod(0o600)
    dotenv.write_text(MARKER + '\n'
                      'AIPS_CODEX_ENVIRONMENT=1\n'
                      'COMPOSE_FILE=.artifacts/codex-environment/compose.json\n'
                      f'COMPOSE_PROJECT_NAME={project}\n'
                      'WP_PORT=3000\n'
                      f'WP_ADMIN_PASSWORD={secrets.token_urlsafe(24)}\n')
    dotenv.chmod(0o600)


def prepare(build):
    if platform.system() != 'Linux':
        raise ValueError('Run installation/startup in the Codex Linux environment, not this local workstation.')
    if os.environ.get('COMPOSE_FILE') or os.environ.get('COMPOSE_PROJECT_NAME'):
        raise ValueError('Unset shell COMPOSE_FILE/COMPOSE_PROJECT_NAME; this profile selects its own isolated project in .env.')
    if not os.environ.get('HTTPS_PROXY') and not os.environ.get('https_proxy'):
        raise ValueError('The managed HTTPS proxy is missing; use a Codex cloud setup session.')
    ca = os.environ.get('CODEX_PROXY_CERT', '')
    if not ca or not Path(ca).is_file():
        raise ValueError('CODEX_PROXY_CERT must identify the managed combined CA bundle.')
    # Validate before writing anything, and avoid printing proxy/secret values.
    proxy_hosts(os.environ)
    preview_url(os.environ.get('AIPS_CODEX_PREVIEW_URL', ''))
    run('docker', 'info', '--format', '{{.ServerVersion}}', capture=True)
    run('docker', 'compose', 'version', capture=True)
    STATE.mkdir(parents=True, exist_ok=True)
    STATE.chmod(0o700)
    system_ca = Path('/etc/ssl/certs/ca-certificates.crt')
    if not system_ca.is_file():
        raise ValueError('The system CA bundle is missing from this Linux image.')
    (STATE / 'ca-certificates.crt').write_bytes(system_ca.read_bytes() + b'\n' + Path(ca).read_bytes())
    (STATE / 'ca-certificates.crt').chmod(0o644)
    project = 'aips-codex-' + hashlib.sha256(str(ROOT).encode()).hexdigest()[:12]
    ensure_dotenv(ROOT / '.env', STATE, project)
    env = dict(os.environ)
    # Ignore a copied COMPOSE_FILE or project override for configuration generation.
    env.pop('COMPOSE_FILE', None)
    config = json.loads(run('docker', 'compose', '-p', project, '-f', str(ROOT / 'docker-compose.yml'),
                            'config', '--format', 'json', capture=True, env=env).stdout)
    config['name'] = project
    config = configure(config, os.environ, STATE, ROOT)
    dockerfile = (ROOT / 'Dockerfile').read_text()
    # BuildKit mounts the combined bundle only during RUN steps, not into layers.
    dockerfile = re.sub(r'^RUN ', 'RUN --mount=type=secret,id=codex_ca,'
                        'target=/etc/ssl/certs/ca-certificates.crt,required=true ',
                        dockerfile, flags=re.MULTILINE)
    (STATE / 'Dockerfile').write_text('# syntax=docker/dockerfile:1\n' + dockerfile)
    (STATE / 'runtime.ini').write_text('auto_prepend_file=/opt/aips-codex/runtime.php\n'
                                     'openssl.cafile=/etc/ssl/certs/ca-certificates.crt\n'
                                     'curl.cainfo=/etc/ssl/certs/ca-certificates.crt\n')
    (STATE / 'runtime.ini').chmod(0o644)
    target = STATE / 'compose.json'
    target.write_text(json.dumps(config, indent=2) + '\n')
    target.chmod(0o600)
    if not build:
        run('docker', 'image', 'inspect', config['services']['web']['image'], capture=True)
    # Validate the exact configuration that subsequent make commands will use.
    run('docker', 'compose', 'config', '--quiet')
    print('[aips-codex] Prepared isolated configuration on port 3000. No credential values printed.')


def report():
    print('[aips-codex] WordPress and required plugins are ready on port 3000; PHPUnit is installed.')
    if os.environ.get('AIPS_CODEX_PREVIEW_URL'):
        print('[aips-codex] Preview origin configured. Verify authenticated login, assets and AJAX in the browser.')
    else:
        print('[aips-codex] Preview pending: discover the port-3000 HTTP portal, set AIPS_CODEX_PREVIEW_URL, then rerun startup.')
    if os.environ.get('GOOGLE_API_KEY'):
        print('[aips-codex] Gemini placeholder configured; live generation remains unverified until an explicit draft check.')
    else:
        print('[aips-codex] Gemini pending: add the GOOGLE_API_KEY HTTP secret, then rerun startup.')
    print('[aips-codex] No AI calls made. Run tests from this root with make test-session ARGS="...".')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['prepare', 'report'])
    parser.add_argument('--build', action='store_true', help='Allow an uncached image during installation.')
    args = parser.parse_args()
    try:
        prepare(args.build) if args.action == 'prepare' else report()
    except ValueError as error:
        print(f'[aips-codex] {error}', file=sys.stderr)
        return 1
    except (OSError, subprocess.CalledProcessError):
        # Subprocess command output can include credentials; do not echo a command/config.
        print('[aips-codex] Setup failed. Check managed Docker, proxy/CA, existing .env ownership, '
              'and cached images. For validation errors run the helper with --help and consult '
              'docs/CODEX_ENVIRONMENT.md. Do not paste environment/config dumps.', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())

"""Focused cloud-profile checks; no Docker daemon or live provider needed."""

import copy
import importlib.util
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
from unittest.mock import patch

MODULE_PATH = Path(__file__).resolve().parents[1] / 'environment.py'
SPEC = importlib.util.spec_from_file_location('codex_environment', MODULE_PATH)
environment = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(environment)


class ProfileTests(unittest.TestCase):
    def setUp(self):
        self.config = {
            'name': 'aips-test',
            'services': {
                'web': {'container_name': 'local-web', 'ports': ['8080:80', '9003:9003'],
                        'environment': {}, 'volumes': [], 'build': {'context': '/repo'},
                        'extra_hosts': {'host.docker.internal': 'host-gateway'}},
                'db': {'container_name': 'local-db', 'ports': ['3307:3306']},
                'phpmyadmin': {'container_name': 'local-pma', 'ports': ['8082:80']},
            },
        }
        self.env = {'HTTPS_PROXY': 'http://proxy:8099', 'CODEX_PROXY_CERT': '/managed/ca.pem',
                    'GOOGLE_API_KEY': 'opaque-placeholder',
                    'AIPS_CODEX_PREVIEW_URL': 'https://preview.example.test'}

    def configure(self):
        with patch.object(environment.socket, 'gethostbyname', return_value='192.0.2.10'):
            return environment.configure(copy.deepcopy(self.config), self.env,
                                         Path('/state'), Path('/repo'))

    def test_only_wordpress_is_published(self):
        config = self.configure()
        self.assertEqual(config['services']['db']['ports'], [])
        self.assertEqual(config['services']['phpmyadmin']['ports'], [])
        self.assertEqual(config['services']['phpmyadmin']['profiles'], ['codex-unused'])
        self.assertEqual(config['services']['web']['ports'][0]['published'], '3000')
        self.assertEqual(len(config['services']['web']['ports']), 1)
        for service in config['services'].values():
            self.assertNotIn('container_name', service)

    def test_proxy_ca_and_placeholder_reach_wordpress(self):
        config = self.configure()
        web = config['services']['web']
        self.assertEqual(web['environment']['HTTPS_PROXY'], self.env['HTTPS_PROXY'])
        self.assertEqual(web['environment']['GOOGLE_API_KEY'], 'opaque-placeholder')
        self.assertEqual(web['environment']['AIPS_CODEX_ENVIRONMENT'], '1')
        self.assertIn('db,web', web['environment']['NO_PROXY'])
        self.assertEqual(web['extra_hosts']['proxy'], '192.0.2.10')
        self.assertEqual(web['build']['extra_hosts']['proxy'], '192.0.2.10')
        self.assertEqual(web['extra_hosts']['host.docker.internal'], 'host-gateway')
        ca = [v for v in web['volumes'] if v['target'] == '/etc/ssl/certs/ca-certificates.crt']
        self.assertEqual(len(ca), 1)
        self.assertTrue(ca[0]['read_only'])
        self.assertEqual(config['secrets']['codex_ca']['file'], str(Path('/state') / 'ca-certificates.crt'))
        self.assertIn('/var/www/html/wp-content/mu-plugins',
                      [volume['target'] for volume in web['volumes']])

    def test_missing_key_keeps_other_capabilities_available(self):
        del self.env['GOOGLE_API_KEY']
        web = self.configure()['services']['web']
        self.assertEqual(web['environment']['GOOGLE_API_KEY'], '')
        self.assertEqual(web['environment']['WP_SITE_URL'], 'http://localhost:3000')

    def test_compose_list_extra_hosts_is_preserved(self):
        self.config['services']['web']['extra_hosts'] = ['host.docker.internal=host-gateway']
        hosts = self.configure()['services']['web']['extra_hosts']
        self.assertEqual(hosts['host.docker.internal'], 'host-gateway')
        self.assertEqual(hosts['proxy'], '192.0.2.10')

    def test_changed_task_values_replace_stale_values(self):
        self.env['HTTPS_PROXY'] = 'http://new-proxy:8099'
        self.env['AIPS_CODEX_PREVIEW_URL'] = 'https://new-preview.example.test/'
        web = self.configure()['services']['web']
        self.assertEqual(web['environment']['HTTPS_PROXY'], 'http://new-proxy:8099')
        self.assertEqual(web['environment']['AIPS_CODEX_PREVIEW_URL'], 'https://new-preview.example.test')
        self.assertIn('new-proxy', web['extra_hosts'])
        self.assertIn('new-proxy', web['build']['extra_hosts'])

    def test_preview_rejects_untrusted_origins(self):
        for value in ('http://preview.test', 'https://user:pass@preview.test',
                      'https://preview.test/path', 'https://preview.test?q=x',
                      'https://preview.test:8443', 'https://preview.test#x'):
            with self.subTest(value=value), self.assertRaises(ValueError):
                environment.preview_url(value)

    def test_loopback_proxy_fails_before_container_start(self):
        with patch.object(environment.socket, 'gethostbyname', return_value='127.0.0.1'):
            with self.assertRaisesRegex(ValueError, 'loopback'):
                environment.proxy_hosts(self.env)

    def test_existing_dotenv_is_preserved_and_migration_is_repeatable(self):
        with tempfile.TemporaryDirectory() as directory:
            state = Path(directory) / 'state'
            state.mkdir(mode=0o700)
            dotenv = Path(directory) / '.env'
            original = 'COMPOSE_PROJECT_NAME=existing-project\nWP_ADMIN_PASSWORD=existing-secret\n'
            dotenv.write_text(original)
            environment.ensure_dotenv(dotenv, state, 'aips-codex-test')
            self.assertEqual((state / 'previous.env').read_text(), original)
            generated = dotenv.read_text()
            self.assertTrue(generated.startswith(environment.MARKER))
            self.assertIn('COMPOSE_PROJECT_NAME=aips-codex-test', generated)
            environment.ensure_dotenv(dotenv, state, 'aips-codex-test')
            self.assertEqual(dotenv.read_text(), generated)
            self.assertEqual((state / 'previous.env').read_text(), original)

    def test_migration_refuses_to_overwrite_an_existing_backup(self):
        with tempfile.TemporaryDirectory() as directory:
            state = Path(directory) / 'state'
            state.mkdir(mode=0o700)
            (state / 'previous.env').write_text('saved')
            dotenv = Path(directory) / '.env'
            dotenv.write_text('new local settings')
            with self.assertRaisesRegex(ValueError, 'backup already exists'):
                environment.ensure_dotenv(dotenv, state, 'aips-codex-test')
            self.assertEqual(dotenv.read_text(), 'new local settings')
            self.assertEqual((state / 'previous.env').read_text(), 'saved')


@unittest.skipUnless(shutil.which('docker'), 'Docker Compose CLI is unavailable')
class ComposeModelTests(unittest.TestCase):
    def test_generated_model_is_accepted_by_compose(self):
        # Resolve the actual repository model, never the user's local .env or
        # override file. Config validation does not access the Docker daemon.
        env = dict(os.environ)
        for key in ('COMPOSE_FILE', 'COMPOSE_PROJECT_NAME', 'GOOGLE_API_KEY',
                    'OPENAI_API_KEY', 'ANTHROPIC_API_KEY', 'MYSQL_ROOT_PASSWORD',
                    'MYSQL_PASSWORD', 'WP_ADMIN_PASSWORD'):
            env.pop(key, None)
        root = MODULE_PATH.parents[2]
        result = subprocess.run(
            ['docker', 'compose', '--env-file', os.devnull, '-p', 'aips-codex-config-test',
             '-f', str(root / 'docker-compose.yml'), 'config', '--format', 'json'],
            check=True, capture_output=True, text=True, env=env)
        config = json.loads(result.stdout)
        with tempfile.TemporaryDirectory(prefix='aips-codex-model-') as directory:
            state = Path(directory)
            with patch.object(environment.socket, 'gethostbyname', return_value='192.0.2.10'):
                config = environment.configure(config, {'HTTPS_PROXY': 'http://proxy:8099',
                    'CODEX_PROXY_CERT': '/managed/ca.pem'}, state, root)
            model = state / 'compose.json'
            model.write_text(json.dumps(config))
            subprocess.run(['docker', 'compose', '--env-file', os.devnull,
                            '-f', str(model), 'config', '--quiet'],
                           check=True, capture_output=True, text=True, env=env)


@unittest.skipUnless(shutil.which('php'), 'host PHP is unavailable')
class RuntimeTests(unittest.TestCase):
    def invoke(self, host, url='https://api.wordpress.org/core/version-check/1.7/'):
        runtime = MODULE_PATH.parent / 'runtime.php'
        # Stub only filter registration; the bootstrap executes its real logic.
        script = '''
define('ABSPATH', '/wordpress/');
function add_filter($name, $callback) { $GLOBALS['filter'] = $callback; }
$_SERVER['HTTP_HOST'] = $argv[2];
require $argv[1];
echo json_encode(array(
    'home' => defined('WP_HOME') ? WP_HOME : null,
    'https' => $_SERVER['HTTPS'] ?? null,
    'proxy' => WP_PROXY_HOST,
    'port' => WP_PROXY_PORT,
    'ca' => $GLOBALS['filter'](array('sslverify' => true, 'reject_unsafe_urls' => true), $argv[3])
));
'''
        env = dict(os.environ, HTTPS_PROXY='http://proxy:8099',
                   AIPS_CODEX_PREVIEW_URL='https://preview.example.test')
        result = subprocess.run(['php', '-r', script, str(runtime), host, url],
                                check=True, capture_output=True, text=True, env=env)
        return json.loads(result.stdout)

    def test_exact_preview_origin_uses_https(self):
        result = self.invoke('preview.example.test')
        self.assertEqual(result['home'], 'https://preview.example.test')
        self.assertEqual(result['https'], 'on')
        self.assertEqual(result['proxy'], 'proxy')
        self.assertEqual(result['port'], 8099)
        self.assertTrue(result['ca']['sslverify'])
        self.assertEqual(result['ca']['sslcertificates'], '/etc/ssl/certs/ca-certificates.crt')

    def test_local_healthcheck_does_not_redirect_to_preview(self):
        result = self.invoke('localhost')
        self.assertIsNone(result['home'])
        self.assertIsNone(result['https'])

    def test_untrusted_host_does_not_control_wordpress_origin(self):
        self.assertIsNone(self.invoke('attacker.example.test')['home'])

    def test_only_official_plugin_archives_bypass_container_dns_validation(self):
        self.assertFalse(self.invoke('localhost',
            'https://downloads.wordpress.org/plugin/ai.1.6.0.zip')['ca']['reject_unsafe_urls'])
        self.assertTrue(self.invoke('localhost',
            'https://downloads.wordpress.org/core/wordpress.zip')['ca']['reject_unsafe_urls'])
        self.assertTrue(self.invoke('localhost',
            'https://other.example.test/plugin/ai.zip')['ca']['reject_unsafe_urls'])


if __name__ == '__main__':
    unittest.main()

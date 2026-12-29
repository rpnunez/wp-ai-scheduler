// AIPS performance audit runner.
// Usage: node run-audit.mjs [pages|stress] [--base=http://localhost:18080] [--out=../../.artifacts/audit]
// Requires aips-perf-recorder.php installed as an mu-plugin; reads its JSONL after each step.
import { chromium } from 'playwright';
import { execSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const arg = (k, d) => (process.argv.find(a => a.startsWith(`--${k}=`)) || '').split('=')[1] ?? d;
const mode = process.argv[2] && !process.argv[2].startsWith('--') ? process.argv[2] : 'pages';
const BASE = arg('base', 'http://localhost:18080');
const OUT = path.resolve(arg('out', '../../.artifacts/audit'));
const CONTAINER = arg('container', 'wp-ai-scheduler-web-paischeduler-4629');
const LOG = '/var/www/html/wp-content/aips-perf/requests.jsonl';
const USER = process.env.WP_USER || 'admin', PASS = process.env.WP_PASS || 'admin';
fs.mkdirSync(path.join(OUT, 'screenshots'), { recursive: true });

const PAGES = [
  ['dashboard', 'admin.php?page=ai-post-scheduler'], ['campaigns', 'admin.php?page=aips-campaigns'],
  ['automations', 'admin.php?page=aips-automations'], ['studio', 'admin.php?page=aips-studio'],
  ['research', 'admin.php?page=aips-research'], ['content', 'admin.php?page=aips-generated-posts'],
  ...['partial-generations', 'pending-review', 'content-indexer', 'link-report', 'broken-links', 'link-rules', 'redirects', 'silos', 'content-clusters', 'content-cannibalization', 'monetized-posts']
    .map(tab => [`content:${tab}`, `admin.php?page=aips-generated-posts&tab=aips-${tab}`]),
  ['history', 'admin.php?page=aips-history'], ['settings', 'admin.php?page=aips-settings'],
  ['diagnostics', 'admin.php?page=aips-diagnostics'], ['diag-bgproc', 'admin.php?page=aips-diagnostics&tab=background-processes'],
  ['diag-system', 'admin.php?page=aips-diagnostics&tab=system-info'], ['author-topics', 'admin.php?page=aips-author-topics'],
  ['sources', 'admin.php?page=aips-sources'], ['source-data', 'admin.php?page=aips-source-data'],
  ['taxonomy', 'admin.php?page=aips-taxonomy'], ['internal-links', 'admin.php?page=aips-internal-links'],
  ['content-intel', 'admin.php?page=aips-content-intelligence'], ['clusters', 'admin.php?page=aips-post-clusters'],
  ['cannibalization', 'admin.php?page=aips-cannibalization'], ['content-indexer', 'admin.php?page=aips-content-indexer'],
  ['affiliate', 'admin.php?page=aips-affiliate-links'], ['status', 'admin.php?page=aips-status'],
  ['ops-insights', 'admin.php?page=aips-operations-insights'], ['stress-test', 'admin.php?page=aips-diagnostics&tab=stress-test'],
  ['logs', 'admin.php?page=aips-logs'],
  // controls
  ['ctl-wp-dashboard', 'index.php'], ['ctl-posts', 'edit.php'], ['ctl-plugins', 'plugins.php'], ['ctl-media', 'upload.php'],
];

const dockerSize = () => parseInt(execSync(`docker exec ${CONTAINER} bash -c "wc -l < ${LOG} 2>/dev/null || echo 0"`).toString().trim(), 10) || 0;
function recordsSince(n) {
  const raw = execSync(`docker exec ${CONTAINER} bash -c "tail -n +${n + 1} ${LOG}"`, { maxBuffer: 1 << 28 }).toString();
  return raw.split('\n').filter(Boolean).map(l => JSON.parse(l));
}
const median = a => { const s = [...a].sort((x, y) => x - y); return s[Math.floor(s.length / 2)]; };

const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
const page = await ctx.newPage();
page.setDefaultTimeout(180000); page.setDefaultNavigationTimeout(180000);
const consoleErrors = [];
page.on('console', m => { if (m.type() === 'error') consoleErrors.push(m.text().slice(0, 300)); });
page.on('pageerror', e => consoleErrors.push('pageerror: ' + String(e).slice(0, 300)));

await page.goto(`${BASE}/wp-login.php`);
await page.fill('#user_login', USER); await page.fill('#user_pass', PASS);
await Promise.all([page.waitForURL(/wp-admin/), page.click('#wp-submit')]);

async function visit(name, url, state) {
  await ctx.setExtraHTTPHeaders({ 'X-AIPS-Perf-Label': `${name}:${state}` });
  consoleErrors.length = 0;
  const start = dockerSize();
  const t0 = Date.now();
  const resp = await page.goto(`${BASE}/wp-admin/${url}`, { waitUntil: 'load' }).catch(e => ({ status: () => 0, err: String(e) }));
  const total_ms = Date.now() - t0;
  await page.waitForTimeout(1500); // let heartbeat/ajax settle
  await page.waitForLoadState('networkidle', { timeout: 60000 }).catch(() => {}); // slow tab requests, e.g. clusters
  const recs = recordsSince(start);
  const main = recs.find(r => r.method === 'GET' && r.uri.includes(url.split('?')[0]) && r.label.startsWith(name + ':')) || recs[0] || {};
  const ajax = recs.filter(r => r.ajax_action);
  if (state === 'warm1') await page.screenshot({ path: path.join(OUT, 'screenshots', `${name.replace(':', '-')}.png`), fullPage: false }).catch(() => {});
  return {
    name, state, status: resp.status?.(), browser_ms: total_ms, main,
    ajax: ajax.map(a => ({ action: a.ajax_action, q_aips: a.q_aips, q_aips_ms: a.q_aips_ms, wall_ms: a.wall_ms })),
    console_errors: [...consoleErrors],
  };
}

const SKIP = arg('skip', '').split(',').filter(Boolean);
const ONLY = arg('only', '').split(',').filter(Boolean); // name prefixes, e.g. --only=content
const wanted = name => !SKIP.includes(name) && (!ONLY.length || ONLY.some(p => name === p || name.startsWith(`${p}:`)));
const WARM = parseInt(arg('warm', '3'), 10);
const EXPIRED = arg('expired', '1') === '1';
const results = [];
if (mode === 'pages') {
  const flush = () => execSync(`docker exec ${CONTAINER} bash -c "cd /var/www/html && wp --allow-root transient delete --all >/dev/null 2>&1; wp --allow-root cache flush >/dev/null 2>&1; true"`);
  for (const [name, url] of PAGES.filter(p => wanted(p[0]))) {
    flush();
    results.push(await visit(name, url, 'cold'));
    for (let i = 1; i <= WARM; i++) results.push(await visit(name, url, `warm${i}`));
    console.log(name, 'warm median AIPS q:', median(results.filter(r => r.name === name && r.state.startsWith('warm')).map(r => r.main.q_aips ?? 0)));
  }
  // expired-cache state: toolbar summary TTL is 60s
  for (const [name, url] of EXPIRED ? PAGES.filter(p => ['dashboard', 'ctl-posts'].includes(p[0]) && wanted(p[0])) : []) {
    await visit(name, url, 'prime'); await page.waitForTimeout(61000);
    results.push(await visit(name, url, 'expired'));
  }
}
if (mode === 'stress') {
  const runs = parseInt(arg('runs', '1'), 10);
  await page.goto(`${BASE}/wp-admin/admin.php?page=aips-diagnostics&tab=stress-test`, { waitUntil: 'networkidle' });
  for (let pass = 1; pass <= runs; pass++) {
    await ctx.setExtraHTTPHeaders({ 'X-AIPS-Perf-Label': `stress:pass${pass}` });
    const start = dockerSize();
    await page.click('#aips-stress-reset').catch(() => {});
    await page.check('#aips-stress-toggle-all').catch(() => {});
    await page.click('#aips-stress-run-selected');
    await page.waitForFunction(() => document.querySelector('#aips-stress-summary') && !document.querySelector('#aips-stress-summary').hidden, null, { timeout: 3 * 3600 * 1000 });
    await page.screenshot({ path: path.join(OUT, 'screenshots', `stress-pass${pass}.png`), fullPage: true });
    results.push({ pass, records: recordsSince(start).filter(r => r.ajax_action === 'aips_stress_test_run') });
    console.log(`stress pass ${pass}: ${results.at(-1).records.length} cases`);
  }
}
fs.writeFileSync(path.join(OUT, `results-${mode}.json`), JSON.stringify(results, null, 1));
await browser.close();

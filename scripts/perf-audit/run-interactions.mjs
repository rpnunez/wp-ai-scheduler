// Safe interaction audit: tabs, search, filters, pagination, modals, admin-bar menu, idle heartbeat,
// plus per-page console/network errors, accessibility basics and narrow-viewport overflow.
// Never clicks destructive or AI-triggering controls (see DENY). Usage: node run-interactions.mjs [--out=DIR]
import { chromium } from 'playwright';
import { execSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const arg = (k, d) => (process.argv.find(a => a.startsWith(`--${k}=`)) || '').split('=').slice(1).join('=') || d;
const BASE = arg('base', 'http://localhost:18080'), C = arg('container', 'wp-ai-scheduler-web-paischeduler-4629');
const OUT = path.resolve(arg('out', '../../.artifacts/audit/interactions')), IDLE = parseInt(arg('idle', '60'), 10);
const LOG = '/var/www/html/wp-content/aips-perf/requests.jsonl';
fs.mkdirSync(path.join(OUT, 'screenshots'), { recursive: true });
const env = { ...process.env, MSYS_NO_PATHCONV: '1' };
const lines = () => parseInt(execSync(`docker exec ${C} bash -c "wc -l < ${LOG}"`, { env }).toString().trim(), 10) || 0;
const since = n => execSync(`docker exec ${C} bash -c "tail -n +${n + 1} ${LOG}"`, { env, maxBuffer: 1 << 28 }).toString().split('\n').filter(Boolean).map(l => JSON.parse(l));
const DENY = /delete|remove|trash|purge|clear|reset|stop|cancel|generate|regenerate|run|start|publish|apply|approve|reject|fetch|index|scan|recompute|import|export|bulk|save|submit|update|sync|activate|deactivate|retry|resume|pause|dismiss|mark|uninstall|install|backup|restore/i;
const OPEN = /^\s*(view|details?|edit|add|new|create|configure|preview|logs?|manage|settings?|info|compare)\b/i;

const PAGES = ['aips-campaigns', 'aips-automations', 'aips-studio', 'aips-research', 'aips-generated-posts', 'aips-settings', 'aips-diagnostics',
  'aips-author-topics', 'aips-sources', 'aips-source-data', 'aips-taxonomy', 'aips-internal-links', 'aips-content-intelligence', 'aips-post-clusters',
  'aips-cannibalization', 'aips-content-indexer', 'aips-affiliate-links', 'aips-status', 'aips-operations-insights', 'aips-logs', 'ai-post-scheduler'];

const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
const page = await ctx.newPage();
let errors = [], failed = [];
page.on('console', m => { if (m.type() === 'error') errors.push(m.text().slice(0, 200)); });
page.on('pageerror', e => errors.push('pageerror: ' + String(e).slice(0, 200)));
page.on('response', r => { if (r.status() >= 400) failed.push(`${r.status()} ${r.url().replace(BASE, '').slice(0, 120)}`); });
await page.goto(`${BASE}/wp-login.php`);
await page.fill('#user_login', 'admin'); await page.fill('#user_pass', 'admin');
await Promise.all([page.waitForURL(/wp-admin/), page.click('#wp-submit')]);

const results = [];
async function step(pageSlug, name, fn) {
  await ctx.setExtraHTTPHeaders({ 'X-AIPS-Perf-Label': `interact:${pageSlug}:${name}` });
  const n = lines(); const t0 = Date.now(); let note = '';
  try { note = (await fn()) || ''; } catch (e) { note = 'ERR ' + String(e).split('\n')[0].slice(0, 120); }
  await page.waitForTimeout(1200);
  const recs = since(n).filter(r => r.label.startsWith('interact:'));
  const ajax = recs.filter(r => r.ajax_action || r.method === 'POST');
  results.push({ page: pageSlug, step: name, note, ms: Date.now() - t0, requests: recs.length,
    q_aips: recs.reduce((s, r) => s + r.q_aips, 0), q_aips_ms: +recs.reduce((s, r) => s + r.q_aips_ms, 0).toFixed(1),
    ajax: ajax.map(a => `${a.ajax_action || a.uri.slice(0, 40)}:${a.q_aips}q/${a.q_aips_ms}ms/${a.wall_ms}ms`),
    slowest: recs.flatMap(r => r.slowest || []).sort((a, b) => b.ms - a.ms).slice(0, 2).map(q => `${q.ms}ms ${q.caller}`),
    errors: errors.splice(0), failed: failed.splice(0) });
}

for (const slug of PAGES) {
  const url = `${BASE}/wp-admin/admin.php?page=${slug}`;
  await step(slug, 'load', async () => { await page.goto(url, { waitUntil: 'networkidle' }); await page.screenshot({ path: path.join(OUT, 'screenshots', `${slug}.png`) }); });

  // accessibility basics + overflow
  const a11y = await page.evaluate(() => {
    const vis = e => !!(e.offsetWidth || e.offsetHeight);
    const nm = e => (e.getAttribute('aria-label') || e.getAttribute('title') || e.textContent || '').trim();
    return {
      imgs_no_alt: [...document.querySelectorAll('#wpbody img:not([alt])')].filter(vis).length,
      buttons_no_name: [...document.querySelectorAll('#wpbody button, #wpbody [role=button]')].filter(e => vis(e) && !nm(e) && !e.querySelector('img[alt]')).length,
      inputs_no_label: [...document.querySelectorAll('#wpbody input:not([type=hidden]):not([type=submit]), #wpbody select, #wpbody textarea')].filter(e => vis(e) && !e.id?.length ? true : vis(e) && !document.querySelector(`label[for="${e.id}"]`) && !e.getAttribute('aria-label') && !e.closest('label')).length,
      scripts: document.querySelectorAll('script[src*="ai-post-scheduler"]').length, styles: document.querySelectorAll('link[href*="ai-post-scheduler"]').length,
    };
  });
  await page.setViewportSize({ width: 782, height: 900 });
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  await page.screenshot({ path: path.join(OUT, 'screenshots', `${slug}-782.png`) });
  await page.setViewportSize({ width: 1440, height: 900 });
  results.push({ page: slug, step: 'a11y+layout', note: JSON.stringify({ ...a11y, overflow_px_at_782: overflow }) });

  // tabs
  const tabs = await page.$$('.nav-tab-wrapper a.nav-tab, .aips-tabs a, [role=tab]');
  for (let i = 0; i < Math.min(tabs.length, 8); i++) {
    const t = (await page.$$('.nav-tab-wrapper a.nav-tab, .aips-tabs a, [role=tab]'))[i]; if (!t) break;
    const label = ((await t.innerText().catch(() => '')) || `tab${i}`).trim().slice(0, 30);
    if (DENY.test(label)) continue;
    await step(slug, `tab:${label}`, async () => { await t.click(); await page.waitForLoadState('networkidle').catch(() => {}); });
  }
  // search
  const search = await page.$('input[type=search]:visible, #wpbody input[name=s]:visible, .aips-search-input:visible');
  if (search) await step(slug, 'search', async () => { await search.fill('QA7'); await search.press('Enter'); await page.waitForLoadState('networkidle').catch(() => {}); });
  // filters
  const selects = await page.$$('#wpbody select:visible');
  for (let i = 0; i < Math.min(selects.length, 3); i++) {
    const opts = await selects[i].$$eval('option', os => os.map(o => o.value).filter(Boolean).slice(0, 3));
    for (const v of opts) await step(slug, `filter${i}=${v.slice(0, 20)}`, async () => { await selects[i].selectOption(v); await page.waitForLoadState('networkidle').catch(() => {}); });
  }
  // pagination
  for (let k = 0; k < 3; k++) {
    const next = await page.$('.tablenav-pages a.next-page:visible, .aips-pagination .next:visible, button[data-page]:visible:text-matches("next|›|»", "i"), a.page-numbers.next:visible');
    if (!next) break;
    await step(slug, `page-next-${k + 1}`, async () => { await next.click(); await page.waitForLoadState('networkidle').catch(() => {}); });
  }
  // modals
  const btns = await page.$$('#wpbody button:visible, #wpbody a.aips-btn:visible');
  let opened = 0;
  for (const b of btns) {
    if (opened >= 2) break;
    const text = ((await b.innerText().catch(() => '')) || '').trim();
    if (!text || DENY.test(text) || !OPEN.test(text)) continue;
    if ((await b.getAttribute('type')) === 'submit') continue;
    await step(slug, `open:${text.slice(0, 24)}`, async () => { await b.click(); await page.waitForTimeout(800); await page.screenshot({ path: path.join(OUT, 'screenshots', `${slug}-modal${opened}.png`) }); await page.keyboard.press('Escape'); });
    opened++;
  }
}

// admin bar + idle heartbeat
await page.goto(`${BASE}/wp-admin/admin.php?page=ai-post-scheduler`, { waitUntil: 'networkidle' });
await step('adminbar', 'hover-menu', async () => { const li = await page.$('#wp-admin-bar-root-default li[id*="aips"], #wp-admin-bar-root-default li[id*="ai-post"]'); if (li) { await li.hover(); await page.waitForTimeout(800); await page.screenshot({ path: path.join(OUT, 'screenshots', 'adminbar.png') }); return 'hovered'; } return 'no aips admin-bar node'; });
await step('idle', `heartbeat-${IDLE}s`, async () => { await page.waitForTimeout(IDLE * 1000); });

fs.writeFileSync(path.join(OUT, 'interactions.json'), JSON.stringify(results, null, 1));
const heavy = results.filter(r => r.q_aips_ms > 100 || r.q_aips > 60 || (r.errors && r.errors.length) || (r.failed && r.failed.length));
console.log(`${results.length} steps; ${heavy.length} flagged`);
for (const r of heavy) console.log(`${r.page} / ${r.step}: ${r.q_aips}q ${r.q_aips_ms}ms err=${(r.errors || []).length} failed=${(r.failed || []).length}`);
await browser.close();

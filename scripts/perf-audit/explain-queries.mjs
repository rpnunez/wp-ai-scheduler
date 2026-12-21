// Runs ANALYZE FORMAT=JSON on the slowest SELECTs the recorder captured since a log offset.
// Usage: node explain-queries.mjs --from=<jsonl line offset> --out=<dir> [--top=40] [--tag=10x]
import { execSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const arg = (k, d) => (process.argv.find(a => a.startsWith(`--${k}=`)) || '').split('=').slice(1).join('=') || d;
const C = arg('container', 'wp-ai-scheduler-web-paischeduler-4629');
const FROM = parseInt(arg('from', '0'), 10), TOP = parseInt(arg('top', '40'), 10), TAG = arg('tag', 'scale');
const OUT = path.resolve(arg('out', '../../.artifacts/audit'));
fs.mkdirSync(OUT, { recursive: true });
const env = { ...process.env, MSYS_NO_PATHCONV: '1' };

const raw = execSync(`docker exec ${C} bash -c "tail -n +${FROM + 1} /var/www/html/wp-content/aips-perf/requests.jsonl"`, { maxBuffer: 1 << 29, env }).toString();
const groups = new Map();
for (const line of raw.split('\n').filter(Boolean)) {
  const r = JSON.parse(line);
  const screen = (r.label || r.ajax_action || r.uri).split(':')[0];
  for (const q of r.slowest || []) {
    if (!/^\s*SELECT/i.test(q.sql)) continue;
    const g = groups.get(q.sql) || { sql: q.sql, maxMs: 0, n: 0, screens: new Set(), caller: q.caller };
    g.maxMs = Math.max(g.maxMs, q.ms); g.n++; g.screens.add(screen); groups.set(q.sql, g);
  }
}
const top = [...groups.values()].sort((a, b) => b.maxMs - a.maxMs).slice(0, TOP);

function walk(node, acc) {
  if (Array.isArray(node)) { node.forEach(n => walk(n, acc)); return; }
  if (!node || typeof node !== 'object') return;
  if (node.table_name && node.access_type) acc.tables.push({ table: node.table_name, access: node.access_type, key: node.key || null, rows: node.rows, r_rows: node.r_rows, r_filtered: node.r_filtered, ms: node.r_total_time_ms ?? node.r_table_time_ms, join_buffer: !!node['block-nl-join'] });
  if (node.filesort) acc.filesort = Math.max(acc.filesort, node.filesort.r_loops ? (node.filesort.r_total_time_ms ?? 1) : 1);
  if (node.temporary_table) acc.temp = true;
  for (const v of Object.values(node)) walk(v, acc);
}

const results = [];
for (const g of top) {
  const truncated = g.sql.length >= 4000;
  let analysis = null, err = null;
  if (!truncated) {
    const p = spawnSync('docker', ['exec', '-i', C, 'bash', '-c', 'cd /var/www/html && wp --allow-root db query'], { input: 'ANALYZE FORMAT=JSON ' + g.sql, env, maxBuffer: 1 << 26 });
    const out = p.stdout.toString(); const lines = out.split('\n').filter(Boolean);
    try { analysis = JSON.parse((lines[1] || '').replace(/\\n/g, '\n').replace(/\\t/g, '\t')); } catch (e) { err = (p.stderr.toString() + out).slice(0, 300); }
  }
  const acc = { tables: [], filesort: 0, temp: false };
  if (analysis) walk(analysis, acc);
  const total = analysis?.query_block?.r_total_time_ms;
  const flags = [];
  for (const t of acc.tables) {
    if (t.access === 'ALL' && (t.r_rows ?? 0) > 2000) flags.push(`full scan ${t.table} (${t.r_rows} rows)`);
    if (t.r_rows > 20000 && t.r_filtered != null && t.r_filtered < 10) flags.push(`${t.table} reads ${t.r_rows} rows, keeps ${t.r_filtered}%`);
    if (t.join_buffer) flags.push(`join buffer on ${t.table}`);
  }
  if (acc.filesort) flags.push('filesort'); if (acc.temp) flags.push('temporary table');
  results.push({ tag: TAG, caller: g.caller, screens: [...g.screens], seen: g.n, recorded_ms: g.maxMs, analyze_ms: total, tables: acc.tables, flags, truncated, err, sql: g.sql });
  console.log(`${String(g.maxMs).padStart(8)}ms ${g.caller} ${flags.join('; ')}`);
}
fs.writeFileSync(path.join(OUT, `explain-${TAG}.json`), JSON.stringify(results, null, 1));

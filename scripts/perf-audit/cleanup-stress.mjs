// Deletes Stress Test data through the Diagnostics > Stress Test "Delete Data" button.
import { chromium } from 'playwright';
const BASE = process.env.BASE || 'http://localhost:18080';
const b = await chromium.launch(); const p = await (await b.newContext()).newPage();
p.on('dialog', d => d.accept());
await p.goto(`${BASE}/wp-login.php`); await p.fill('#user_login', process.env.WP_USER || 'admin'); await p.fill('#user_pass', process.env.WP_PASS || 'admin');
await Promise.all([p.waitForURL(/wp-admin/), p.click('#wp-submit')]);
await p.goto(`${BASE}/wp-admin/admin.php?page=aips-diagnostics&tab=stress-test`, { waitUntil: 'networkidle' });
await p.click('#aips-stress-cleanup');
await p.waitForTimeout(1500);
const confirm = p.locator('.aips-modal:visible .aips-btn-danger, .aips-confirm-btn, button:has-text("Delete")').last();
if (await confirm.isVisible().catch(() => false)) await confirm.click();
await p.waitForTimeout(4000);
await p.reload({ waitUntil: 'networkidle' });
console.log('remaining badge:', await p.locator('#aips-stress-cleanup .aips-badge, #aips-stress-cleanup span').allInnerTexts());
await b.close();

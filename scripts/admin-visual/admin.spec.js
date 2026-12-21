const { test, expect } = require('@playwright/test');

let cookies;
test.beforeEach(async ({ page }) => {
	if (cookies) {
		await page.context().addCookies(cookies);
		return;
	}
	await page.goto('/wp-login.php');
	await page.fill('#user_login', process.env.WP_ADMIN_USER);
	await page.fill('#user_pass', process.env.WP_ADMIN_PASSWORD);
	await page.click('#wp-submit', { timeout: 90000 });
	cookies = await page.context().cookies();
	await expect(page).toHaveURL(/\/wp-admin\//);
});

async function visit(page, route) {
	const response = await page.goto('/wp-admin/admin.php?page=aips-' + route, { waitUntil: 'domcontentloaded' });
	expect(response.ok()).toBeTruthy();
	await expect(page.locator('.aips-wrap').first()).toBeVisible({ timeout: 30000 });
	await page.evaluate(() => document.fonts.ready);
	await page.waitForLoadState('load');
}

async function capture(page, name, selector = 'html') {
	const el = page.locator(selector).first();
	await expect(el).toBeVisible();
	const file = test.info().outputPath(name + '.png');
	await page.screenshot({ path: file, animations: 'disabled' });
	await test.info().attach(name, { path: file, contentType: 'image/png' });
	const overflow = await el.evaluate(node => [node, ...node.querySelectorAll('.aips-modal-body, .aips-modal-footer, .aips-wizard-progress')]
		.filter(item => item.clientWidth && item.scrollWidth > item.clientWidth + 1)
		.map(item => [item.className || item.tagName, item.scrollWidth - item.clientWidth]));
	expect.soft(overflow, name).toEqual([]);
}

test('template wizard and cross-page search', async ({ page }) => {
	await visit(page, 'studio&tab=templates');
	const rows = page.locator('tr[data-template-id]');
	await expect(rows.first()).toBeVisible();
	expect(await rows.count()).toBeLessThanOrEqual(50);
	const modal = '#aips-template-modal';
	await page.locator('.aips-add-template-btn').first().click({ timeout: 8000 });
	await capture(page, 'add', modal);
	await page.fill('#template_name', 'Local layout check');
	for (let step = 2; step <= 4; step++) {
		await page.click(modal + ' .aips-wizard-next');
		await expect(page.locator(modal + ' .aips-wizard-step-content[data-step="' + step + '"]')).toBeVisible();
		if (step === 2) await page.fill('#prompt_template', 'Local layout check');
		await capture(page, 'step-' + step, modal);
	}
	await page.click(modal + ' .aips-wizard-back');
	await page.click(modal + ' .aips-modal-header .aips-modal-close');
	await expect(page.locator(modal)).toBeHidden();
	const next = page.locator('.aips-templates-list + .tablenav .next');
	if (await next.count()) {
		const first = await rows.first().getAttribute('data-template-id');
		const name = await rows.first().locator('.cell-primary').first().innerText();
		await next.click({ timeout: 90000 });
		await expect(page).toHaveURL(/tpl_page=2/);
		await expect(rows.first()).not.toHaveAttribute('data-template-id', first);
		await page.waitForFunction(() => window.AIPS?._templateEventsBound);
		await page.fill('#aips-template-search', name.trim());
		await expect(page).toHaveURL(/tpl_search=/, { timeout: 45000 });
		await expect(page.locator('tr[data-template-id="' + first + '"]')).toBeVisible({ timeout: 30000 });
	}
	await rows.first().locator('.aips-edit-template').click();
	await expect(page.locator('#template_name')).not.toHaveValue('', { timeout: 45000 });
	await capture(page, 'edit', modal);
});




const surfaces = [
	['automations&tab=sources', [['#aips-add-source-btn', 'source'], ['#aips-manage-source-groups-btn', 'groups']]],
	['automations&tab=authors', [['.aips-add-author-btn', 'author'], ['#aips-suggest-authors-btn', 'suggest-authors']]],
	['automations&tab=schedules', [['.aips-add-schedule-btn', 'schedule']]],
	['automations&tab=taxonomy', [['#aips-open-generate-modal', 'generate-taxonomy']]],
	['studio&tab=voices', [['.aips-add-voice-btn', 'voice']]],
	['studio&tab=structures', [['.aips-add-structure-btn', 'structure'], ['.aips-add-section-btn', 'section', '[data-tab="aips-structure-sections"]']]],
	['studio&tab=post-slices', [['.aips-add-slice-btn', 'post-slice']]],
	['campaigns', [['#aips-open-quick-create-modal', 'quick-create-campaign']]],
	['campaign-detail&campaign_id=1', [['#aips-open-link-template-modal', 'link-template'], ['.aips-edit-overrides-btn', 'template-overrides']]],
	['automations&tab=author-topics&author_id=1', [['.aips-approve-topic', 'feedback']]],
	['research', [['#aips-generate-selected-topics', 'generate-now', '.topic-checkbox']]],
	['research&tab=gap-analysis', [['.aips-action-add-topic', 'add-to-author']]],
	['generated-posts&tab=aips-content-clusters'],
	['generated-posts&tab=aips-content-cannibalization'],
	['generated-posts&tab=aips-content-indexer'],
	['diagnostics&tab=insights'],
	['diagnostics&tab=logs']
];

for (const [route, cases = []] of surfaces) {
	test('surface ' + route, async ({ page }) => {
		await visit(page, route);
		await capture(page, 'page');
		for (const [trigger, id, prerequisite] of cases) {
			if (prerequisite) {
				const setup = page.locator(prerequisite + ':visible').first();
				test.skip(!await setup.count(), 'Missing fixture for ' + id);
				await setup.click();
			}
			const button = page.locator(trigger + ':visible').first();
			if (['feedback', 'template-overrides', 'add-to-author'].includes(id)) {
				test.skip(!await button.count(), 'Missing fixture for ' + id);
			}
			await button.click();
			const selector = '#aips-' + id + '-modal';
			await capture(page, id, selector);
			const close = page.locator(selector + ' .aips-modal-header .aips-modal-close').first();
			await close.click();
			await expect(page.locator(selector)).toBeHidden();
		}
	});
}

test('shared dialogs, toast and admin toolbar', async ({ page }) => {
	await visit(page, 'automations&tab=sources');
	await page.evaluate(() => {
		window.AIPS.Utilities.confirm('https://example.org/' + 'long-path/'.repeat(90), 'Confirm action');
	});
	await capture(page, 'confirm', '.aips-confirm-dialog');
	await page.keyboard.press('Escape');
	await expect(page.locator('.aips-confirm-dialog')).toBeHidden();
	await page.evaluate(() => {
		window.AIPS.Utilities.showModal({ heading: 'Test form', fields: [{ type: 'text', name: 'title', label: 'Title' }] });
	});
	await capture(page, 'form', '.aips-confirm-dialog');
	await page.keyboard.press('Escape');
	await expect(page.locator('.aips-confirm-dialog')).toBeHidden();
	await page.evaluate(() => { window.AIPS.Utilities.showToast('Local visual check', 'success'); });
	await capture(page, 'toast', '.aips-toast');
	await expect(page.locator('.aips-toast')).toBeInViewport({ ratio: 0.99 });
	await page.click('.aips-toast-close');
	await expect(page.locator('.aips-toast')).toBeHidden();
	const toolbar = page.locator('#wp-admin-bar-aips-toolbar');
	if (test.info().project.use.hasTouch) {
		await toolbar.locator('> .ab-item').tap();
	} else {
		await toolbar.hover();
	}
	const menu = '#wp-admin-bar-aips-toolbar > .ab-sub-wrapper';
	await capture(page, 'notifications', menu);
	await expect(page.locator(menu)).toBeInViewport({ ratio: 0.98 });
	if (test.info().project.use.hasTouch) {
		const groups = await page.locator(menu + ' > ul.ab-submenu').evaluateAll(items =>
			items.map(item => item.clientWidth / item.parentElement.clientWidth));
		expect(groups.length).toBeGreaterThan(1);
		for (const ratio of groups) expect(ratio).toBeGreaterThan(0.95);
	}
});

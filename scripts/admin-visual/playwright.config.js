const { defineConfig } = require('@playwright/test');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
process.loadEnvFile(path.join(root, '.env'));
const baseURL = process.env.WP_SITE_URL;
if (!/^http:\/\/(localhost|127\.0\.0\.1)(:\d+)?\/?$/.test(baseURL)) {
	throw new Error('Use a local WordPress instance.');
}
const outputDir = path.join(root, '.artifacts/admin-visual', process.env.AIPS_VISUAL_RUN || 'latest');
module.exports = defineConfig({
	workers: 1,
	timeout: 150000,
	outputDir: path.join(outputDir, 'screens'),
	reporter: [['list'], ['html', { open: 'never', outputFolder: path.join(outputDir, 'report') }]],
	use: { baseURL, actionTimeout: 12000, navigationTimeout: 90000, screenshot: 'only-on-failure' },
	projects: [
		{ name: 'desktop', use: { viewport: { width: 1440, height: 900 } } },
		{ name: 'phone', use: { viewport: { width: 360, height: 740 }, hasTouch: true } }
	]
});

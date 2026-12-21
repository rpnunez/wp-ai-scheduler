const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const source = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin-view-session.js'), 'utf8');
const modal = fs.readFileSync(path.resolve(__dirname, '../../templates/partials/view-session-modal.php'), 'utf8');
const detail = fs.readFileSync(path.resolve(__dirname, '../../templates/admin/campaign-detail.php'), 'utf8');

test('session tab clicks are bound only within the View Session modal', function() {
	assert.match(source, /\$\(document\)\.on\('click', '#aips-session-modal \.aips-tab-nav a', handleTabSwitch\)/);
	assert.match(modal, /id="aips-session-modal"/);
	assert.match(modal, /class="aips-tab-nav"/);
});

test('campaign detail uses server links outside the session modal', function() {
	assert.match(detail, /class="aips-tab-nav aips-panel-tab-nav aips-campaign-tabs"/);
	assert.match(detail, /'tab'\s*=>\s*\$tab_slug/);
	assert.match(detail, /<a href="<\?php echo esc_url\(\$tab_url\); \?>" class="aips-tab-link/);
});

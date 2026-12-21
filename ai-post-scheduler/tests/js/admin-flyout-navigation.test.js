/**
 * Contract tests for the shared admin flyout module.
 *
 * Run: node --test ai-post-scheduler/tests/js/admin-flyout-navigation.test.js
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const sourcePath = path.resolve(__dirname, '../../assets/js/admin-flyout-navigation.js');
const source = fs.readFileSync(sourcePath, 'utf8');
const adminSource = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin.js'), 'utf8');
const structuresTemplate = fs.readFileSync(path.resolve(__dirname, '../../templates/admin/structures.php'), 'utf8');
const readTemplate = function(name) {
	return fs.readFileSync(path.resolve(__dirname, '../../templates/admin/' + name), 'utf8');
};

test('flyout module is valid JavaScript', function() {
	assert.doesNotThrow(function() {
		new vm.Script(source, { filename: sourcePath });
	});
});

test('flyout follows the established jQuery and AIPS module pattern', function() {
	assert.match(source, /\(function\(\$\)/);
	assert.match(source, /window\.AIPS = window\.AIPS \|\| \{\}/);
	assert.match(source, /AIPS\.AdminFlyoutNavigation = \{/);
	assert.match(source, /\}\)\(jQuery\);/);
});

test('flyout renders markup through AIPS Templates', function() {
	assert.match(source, /AIPS\.Templates\.render\('aips-tmpl-admin-flyout-item'/);
	assert.match(source, /AIPS\.Templates\.renderRaw\('aips-tmpl-admin-flyout-group'/);
	assert.match(source, /AIPS\.Templates\.renderRaw\('aips-tmpl-admin-flyout-column'/);
	assert.match(source, /AIPS\.Templates\.renderRaw\('aips-tmpl-admin-flyout'/);
	assert.doesNotMatch(source, /'<(?:nav|section|a|span|div)\b/);
});

test('flyout includes hover intent, keyboard, responsive, and cleanup behavior', function() {
	assert.match(source, /config\.openDelay \|\| 120/);
	assert.match(source, /config\.closeDelay \|\| 200/);
	assert.match(source, /event\.key === 'Escape'/);
	assert.match(source, /event\.key === 'Home'/);
	assert.match(source, /event\.key === 'End'/);
	assert.match(source, /\(hover: none\) and \(pointer: coarse\)/);
	assert.match(source, /destroy: function\(\)/);
	assert.match(source, /ignoreTriggerFocus/);
	assert.match(source, /ensureFallbackNav/);
	assert.match(source, /isOpen: function\(\)/);
});

test('in-page hub navigation is built on every device, not only compact or touch layouts', function() {
	// ensureFallbackNav() runs before the compact/touch check so desktop users never need to hover the admin menu.
	assert.match(source, /this\.unbindFlyout\(\);[\s\S]{0,300}this\.ensureFallbackNav\(\);[\s\S]{0,60}if \(this\.isDisabled\(\)\) \{[\s\S]{0,30}return;/);
	assert.match(source, /ensureFallbackNav: function\(\)[\s\S]*?\.aips-admin-hub-nav/);
	assert.match(source, /AIPS\.Templates\.render\('aips-tmpl-admin-hub-nav-item'/);
});

test('restoring focus after Escape does not reopen the flyout', function() {
	assert.match(source, /focusin\.aipsFlyout',[\s\S]*?hub && !self\.ignoreTriggerFocus/);
	assert.match(source, /this\.ignoreTriggerFocus = true;\s*this\.\$trigger\.focus\(\);/);
});

test('flyout listeners use separate jQuery bindings', function() {
	assert.doesNotMatch(source, /\)\s*\n\s*\.on\(/);
});

test('hub landing pages do not restore a remembered tab from localStorage', function() {
	assert.doesNotMatch(adminSource, /localStorage\.getItem\('aips_active_tab_' \+ page\)/);
	assert.doesNotMatch(adminSource, /window\.location\.search = newParams\.toString\(\)/);
	assert.match(adminSource, /on\('click', '\.aips-restore-table-filters'/);
	const settingsSource = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin-settings.js'), 'utf8');
	assert.doesNotMatch(settingsSource, /localStorage\.getItem\('aips_active_tab_aips-settings'\)/);
	assert.doesNotMatch(settingsSource, /activateTabFromHash|aips:tabSwitch\.aipsSettings/);
});

test('server routes and local tab groups have separate switch paths', function() {
	const indexerSource = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin-content-indexer.js'), 'utf8');
	const internalLinksSource = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin-internal-links.js'), 'utf8');
	const taxonomySource = fs.readFileSync(path.resolve(__dirname, '../../assets/js/taxonomy.js'), 'utf8');
	assert.match(adminSource, /if \(isRegularUrl\) \{\s*return;/);
	assert.match(adminSource, /aips:tabSwitch', \[tabId, \{ group: tabGroup, routeTab: routeTab \}\]/);
	assert.match(adminSource, /if \(routeTab\) \{\s*currentUrl\.searchParams\.set\('tab', routeTab\)/);
	assert.match(adminSource, /isModalTab = !!\$tabLink\.closest\('\.aips-modal'\)\.length/);
	assert.doesNotMatch(indexerSource, /on\('click', '\.aips-tab-link'/);
	assert.doesNotMatch(internalLinksSource, /on\('click', '\.aips-tab-link'/);
	assert.doesNotMatch(taxonomySource, /on\('click', '\.aips-tab-link'/);
	assert.match(taxonomySource, /aips:tabSwitch\.aipsTaxonomy/);
	assert.match(readTemplate('authors.php'), /data-aips-tab-group="authors"/);
});

test('Structure sub-tabs preserve canonical Studio route keys', function() {
	assert.match(adminSource, /attr\('data-route-tab'\) \|\| ''/);
	assert.match(adminSource, /searchParams\.set\('tab', routeTab\)/);
	assert.match(adminSource, /syncPageHeaderFromRail/);
	assert.match(adminSource, /findTabLink: function\(tabId\)/);
	assert.match(adminSource, /\$byRoute\.length === 1 \? \$byRoute : \$\(\)/);
	assert.match(structuresTemplate, /data-route-tab="structures"/);
	assert.match(structuresTemplate, /data-route-tab="structure-sections"/);
});

test('flyout badge labels distinguish singular and plural pending reviews', function() {
	assert.match(source, /formatPendingReviewLabel/);
	assert.match(source, /pendingReviewSingularLabel/);
	assert.match(source, /pendingReviewLabel/);
});

test('inner hub tabs keep their hub route in the URL', function() {
	assert.equal((readTemplate('authors.php').match(/data-route-tab="authors"/g) || []).length, 2);
	assert.equal((readTemplate('internal-links.php').match(/data-route-tab="internal-links"/g) || []).length, 2);
	assert.equal((readTemplate('taxonomy.php').match(/data-route-tab="taxonomy"/g) || []).length, 2);
});

test('remembered tabs are no longer written to localStorage', function() {
	const settingsSource = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin-settings.js'), 'utf8');
	assert.doesNotMatch(adminSource, /aips_active_tab_/);
	assert.doesNotMatch(settingsSource, /aips_active_tab_/);
});

test('no script depends on the removed hub rail', function() {
	const linkReport = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin-link-report.js'), 'utf8');
	const research = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin-research.js'), 'utf8');
	assert.doesNotMatch(linkReport, /aips-rail-item/);
	assert.doesNotMatch(adminSource, /aips-rail-item\.active\[data-tab\]/);
	assert.doesNotMatch(research, /\.aips-tab-link\[data-tab="trending"\]/);
	assert.match(research, /searchParams\.set\('tab', 'trending'\)/);
});

test('gap-generated topic success message survives the Trending Topics redirect', function() {
	const research = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin-research.js'), 'utf8');
	const assets = fs.readFileSync(path.resolve(__dirname, '../../includes/class-aips-admin-assets.php'), 'utf8');
	assert.match(research, /sessionStorage\.setItem\(GAP_IDEAS_SUCCESS_TOAST_KEY, response\.data\.message\)/);
	assert.match(research, /sessionStorage\.getItem\(GAP_IDEAS_SUCCESS_TOAST_KEY\)/);
	assert.match(research, /searchParams\.get\('aips_research_notice'\)/);
	assert.match(assets, /'gapIdeasGenerated'\s*=>\s*__\(/);
});

test('flyout exposes aria-controls and directional arrow keys', function() {
	assert.match(source, /'aria-controls': PANEL_ID/);
	assert.match(source, /self\.isRtl\(\) \? 'ArrowLeft' : 'ArrowRight'/);
	assert.match(source, /var backKey = this\.isRtl\(\) \? 'ArrowRight' : 'ArrowLeft'/);
	assert.match(source, /this\.close\(true\);\s*return;/);
	const flyoutTemplates = fs.readFileSync(path.resolve(__dirname, '../../templates/admin/partials/admin-flyout-templates.php'), 'utf8');
	assert.match(flyoutTemplates, /<nav id="\{\{id\}\}" class="aips-admin-flyout"/);
});

test('flyout keeps a hover-flyout WordPress submenu open while in use', function() {
	assert.match(source, /holdMenu: function\(\)/);
	assert.match(source, /addClass\('opensub'\)/);
	assert.match(source, /releaseMenu: function\(\)/);
});

test('a late-injected hub nav is given the scroll hint', function() {
	assert.match(source, /\$host\.prepend\(navHtml\);[\s\S]{0,200}AIPS\.HubNav\.init\(\)/);
});

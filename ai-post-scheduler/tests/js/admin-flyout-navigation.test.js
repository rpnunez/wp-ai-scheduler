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

test('hub landing pages do not restore a remembered tab from localStorage', function() {
	assert.doesNotMatch(adminSource, /localStorage\.getItem\('aips_active_tab_' \+ page\)/);
	const settingsSource = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin-settings.js'), 'utf8');
	assert.doesNotMatch(settingsSource, /localStorage\.getItem\('aips_active_tab_aips-settings'\)/);
});

test('Structure sub-tabs preserve canonical Studio route keys', function() {
	assert.match(adminSource, /data\('route-tab'\) \|\| tabId/);
	assert.match(adminSource, /searchParams\.set\('tab', routeTab\)/);
	assert.match(adminSource, /syncPageHeaderFromRail/);
	assert.match(adminSource, /data\('route-tab'\) === tabId \|\| \$el\.attr\('data-route-tab'\) === tabId/);
	assert.match(structuresTemplate, /data-route-tab="structures"/);
	assert.match(structuresTemplate, /data-route-tab="structure-sections"/);
});

test('flyout badge labels distinguish singular and plural pending reviews', function() {
	assert.match(source, /formatPendingReviewLabel/);
	assert.match(source, /pendingReviewSingularLabel/);
	assert.match(source, /pendingReviewLabel/);
});

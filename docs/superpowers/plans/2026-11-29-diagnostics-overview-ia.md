# Diagnostics Overview IA Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Rebuild Diagnostics navigation around four areas (Overview, Observe, Repair, Lab), delete the dead System Status mega-page, unify legacy URLs onto Overview, split “see” from “do”, and make Overview an honest status + support-bundle landing page.

**Architecture:** Keep the existing `aips-diagnostics` hub and `?tab=` URLs. Add tab metadata `group`, default tab `overview`, and a read-only `AIPS_Diagnostics_Overview_Service` that assembles status cards from cron, AI provider, circuit breaker, jobs, history, and DB version. Repair stays on `tab=health` but loses status widgets and stops checking destructive refresh tasks. Do not reintroduce Telemetry or Cache Monitor (PR #2433).

**Tech Stack:** WordPress 5.8+ admin PHP templates, `AIPS_Admin_UI_Primitives::render_rail()`, existing AJAX (`AIPS_System_Status_Controller`, `AIPS_DB_Manager`, Diagnostics logs/AI errors), PHPUnit via `make test-session`.

## Global Constraints

- Rebase/merge onto `main` **after** [PR #2433](https://github.com/rpnunez/wp-ai-scheduler/pull/2433) (`Remove Telemetry and Cache Monitor`) lands. If it is not merged yet, merge that branch first. Do not add Telemetry or Cache Monitor tabs, AJAX, prune tasks, or templates.
- PHP 8.2+, WordPress 5.8+, tabs in PHP, `array()` syntax, `if (!defined('ABSPATH')) { exit; }`.
- Controllers: nonce + `manage_options`. Templates: escape output. SQL stays in repositories.
- Do not bump `AIPS_VERSION` unless a later task explicitly ships a user-facing plugin release; this is admin IA only (no schema).
- Tests: `make test-session ARGS="..."` per `TESTING.md`; one invocation listing every touched test file.
- Out of scope (matrix suggestions 5–9): collapsing duplicate maintenance AJAX, merging Ops+Insights into one page, merging AI Errors/Logs, gating Stress Test, deleting deprecated `AIPS_Cache_Policy` subsystems.

**Target information architecture**

| Rail group | Tab key | Label | Notes |
| :--- | :--- | :--- | :--- |
| Overview | `overview` | Overview | **New default.** Status cards, next action, Copy Support Bundle. |
| Observe | `operations` | Operational Status | Unchanged body. |
| Observe | `insights` | Insights | Unchanged body. |
| Observe | `ai-errors` | AI Errors | Unchanged body. |
| Observe | `logs` | Logs | Unchanged body. |
| Observe | `system-info` | System Info | Specs + copy report stay here; header PHP/WP chips removed (live on Overview). |
| Repair | `health` | Repair | Former System Health & Tools. Tools only. |
| Lab | `background-processes` | Background Processes | Always visible. |
| Lab | `stress-test` | Stress Test | Always visible (gating is out of scope). |
| Lab | `dev-tools` | Dev Tools | Still `aips_developer_mode` only. |

**Legacy URL remaps (all must land on Overview)**

| Incoming | Resolved tab |
| :--- | :--- |
| no `tab`, empty, unknown | `overview` |
| `status` | `overview` |
| `operations-insights` | `insights` (unchanged) |
| `admin.php?page=aips-status` | redirect `tab=overview` |
| `AIPS_Admin_Menu_Helper::get_page_url('system_status')` | `tab=overview` |
| `AIPS_Admin_Page_Context` child `aips-status` | `overview` |

---

## File map

| File | Responsibility |
| :--- | :--- |
| Create `ai-post-scheduler/includes/class-aips-diagnostics-overview-service.php` | Read-only snapshot: overall status, cards, recommended action, support-bundle markdown. |
| Create `ai-post-scheduler/templates/admin/diagnostics-overview.php` | Overview markup. |
| Create `ai-post-scheduler/tests/Test_AIPS_Diagnostics_Overview_Service.php` | Snapshot + remap tests. |
| Modify `ai-post-scheduler/includes/class-aips-diagnostics-controller.php` | Groups, default tab, remaps, render overview, honest `get_page_context()`. |
| Modify `ai-post-scheduler/templates/admin/diagnostics.php` | Grouped rail items; drop telemetry copy. |
| Modify `ai-post-scheduler/templates/admin/partials/admin-rail.php` | Optional `group` headings. |
| Modify `ai-post-scheduler/templates/admin/system-health.php` | Tools only; destructive unchecked; wrap DB table/wipe in Advanced. |
| Modify `ai-post-scheduler/includes/class-aips-admin-menu-helper.php` | `system_status` → `overview`. |
| Modify `ai-post-scheduler/includes/class-aips-admin-page-context.php` | Hub sections + `aips-status` → `overview`; default_tab `overview`. |
| Modify `ai-post-scheduler/includes/class-aips-admin-menu.php` | `render_status_page()` redirect to `overview`; comment fix. |
| Modify `ai-post-scheduler/includes/class-aips-admin-assets.php` | Enqueue status JS on `overview` + `health`. |
| Delete `ai-post-scheduler/templates/admin/system-status.php` | Dead mega-page. |
| Modify `ai-post-scheduler/includes/class-aips-system-status.php` | Remove `render_page()`; keep `condense_database_checks()` only if still tested, otherwise delete the class. |
| Modify tests listed in Task 8 | URL, rail, template, destructive checkbox, overview cards. |
| Modify `docs/AI_AGENT_REFERENCE.md`, `ai-post-scheduler/CHANGELOG.md` | Hub IA. |

---

### Task 1: Wait for #2433, then lock tab inventory

**Files:**
- Read: `ai-post-scheduler/includes/class-aips-diagnostics-controller.php` (`get_tabs()`, `is_tab_available()`, `get_active_tab_key()`)
- Read: `ai-post-scheduler/includes/class-aips-admin-page-context.php` (HUB_DIAGNOSTICS)
- Do not implement Telemetry/Cache Monitor if they are already gone.

**Interfaces:**
- Consumes: post-#2433 `get_tabs()` keys
- Produces: confirmed allowed keys = `overview`, `operations`, `insights`, `ai-errors`, `logs`, `system-info`, `health`, `background-processes`, `stress-test`, plus gated `dev-tools`

- [ ] **Step 1: Confirm main has no telemetry/cache-monitor tabs**

```bash
git fetch origin main
git log -1 --oneline origin/main
rg -n "telemetry|cache-monitor" ai-post-scheduler/includes/class-aips-diagnostics-controller.php
```

Expected after #2433: no `telemetry` / `cache-monitor` entries in `get_tabs()`. If they remain, merge `feature/remove-telemetry-and-cache-monitor` (or wait for merge) before any IA commit.

- [ ] **Step 2: Commit nothing yet** (inventory only)

---

### Task 2: Grouped rail + Overview tab registration (no snapshot yet)

**Files:**
- Modify: `ai-post-scheduler/templates/admin/partials/admin-rail.php`
- Modify: `ai-post-scheduler/includes/class-aips-diagnostics-controller.php`
- Modify: `ai-post-scheduler/templates/admin/diagnostics.php`
- Modify: `ai-post-scheduler/includes/class-aips-admin-page-context.php`
- Test: `ai-post-scheduler/tests/Test_AIPS_Diagnostics_Controller.php` (create if missing; otherwise extend `Test_AIPS_Admin_Menu.php`)

**Interfaces:**
- Consumes: existing `get_tabs()` shape `{label, icon, description}`
- Produces: each tab also has `group` ∈ `{overview, observe, repair, lab}`; `DEFAULT_TAB = 'overview'`; `is_tab_available('overview') === true`

- [ ] **Step 1: Write failing tests for tab keys, groups, and default**

Add `ai-post-scheduler/tests/Test_AIPS_Diagnostics_Controller.php`:

```php
<?php
if (!defined('ABSPATH')) {
	exit;
}

class Test_AIPS_Diagnostics_Controller extends WP_UnitTestCase {

	public function test_default_tab_is_overview() {
		$controller = new AIPS_Diagnostics_Controller();
		$_GET = array();
		$this->assertSame('overview', AIPS_Diagnostics_Controller::get_active_tab_key());
		$tabs = $controller->get_tabs();
		$this->assertArrayHasKey('overview', $tabs);
		$this->assertSame('overview', $tabs['overview']['group']);
		$this->assertSame('observe', $tabs['operations']['group']);
		$this->assertSame('repair', $tabs['health']['group']);
		$this->assertSame('lab', $tabs['background-processes']['group']);
		$this->assertArrayNotHasKey('telemetry', $tabs);
		$this->assertArrayNotHasKey('cache-monitor', $tabs);
	}

	public function test_legacy_status_tab_remaps_to_overview() {
		$_GET['tab'] = 'status';
		$this->assertSame('overview', AIPS_Diagnostics_Controller::get_active_tab_key());
	}
}
```

- [ ] **Step 2: Run tests (expect FAIL — overview missing)**

```bash
make test-session ARGS="tests/Test_AIPS_Diagnostics_Controller.php"
```

Expected: FAIL (`overview` not a tab / default still `system-info`).

- [ ] **Step 3: Extend the rail partial to emit group headings**

In `admin-rail.php`, before the `foreach ($items as $item)` loop, track `$current_group`. When `$item['group']` is non-empty and differs from `$current_group`, close nothing (items stay in one `<ul>`) and output:

```php
<?php
$item_group = isset($item['group']) ? (string) $item['group'] : '';
if ($item_group && $item_group !== $current_group) {
	$current_group = $item_group;
	$group_labels  = array(
		'overview' => __('Overview', 'ai-post-scheduler'),
		'observe'  => __('Observe', 'ai-post-scheduler'),
		'repair'   => __('Repair', 'ai-post-scheduler'),
		'lab'      => __('Lab', 'ai-post-scheduler'),
	);
	$group_label = isset($group_labels[$item_group]) ? $group_labels[$item_group] : $item_group;
	echo '<li class="aips-rail-group" aria-hidden="true"><span class="aips-rail-group-label">' . esc_html($group_label) . '</span></li>';
}
?>
```

Add a small CSS rule in the existing admin diagnostics/rail stylesheet (search `.aips-rail-nav` in `ai-post-scheduler/assets/css/`) for uppercase, muted, smaller group labels. Do not invent a new CSS file if the rail already has a home.

- [ ] **Step 4: Register Overview and groups in `get_tabs()`**

In `AIPS_Diagnostics_Controller`:

```php
private const DEFAULT_TAB = 'overview';

public function get_tabs() {
	$tabs = array(
		'overview' => array(
			'label'       => __('Overview', 'ai-post-scheduler'),
			'icon'        => 'dashicons-dashboard',
			'description' => __('Status, next action, and support bundle', 'ai-post-scheduler'),
			'group'       => 'overview',
		),
		'operations' => array(
			'label'       => __('Operational Status', 'ai-post-scheduler'),
			'icon'        => 'dashicons-chart-bar',
			'description' => __('Scheduler, queue & pipeline metrics', 'ai-post-scheduler'),
			'group'       => 'observe',
		),
		'insights' => array(
			'label'       => __('Insights', 'ai-post-scheduler'),
			'icon'        => 'dashicons-lightbulb',
			'description' => __('Generation analytics & trends', 'ai-post-scheduler'),
			'group'       => 'observe',
		),
		'ai-errors' => array(
			'label'       => __('AI Errors', 'ai-post-scheduler'),
			'icon'        => 'dashicons-warning',
			'description' => __('AI call failures & generation error log', 'ai-post-scheduler'),
			'group'       => 'observe',
		),
		'logs' => array(
			'label'       => __('Logs', 'ai-post-scheduler'),
			'icon'        => 'dashicons-media-text',
			'description' => __('View, search, tail, and manage plugin log files', 'ai-post-scheduler'),
			'group'       => 'observe',
		),
		'system-info' => array(
			'label'       => __('System Info', 'ai-post-scheduler'),
			'icon'        => 'dashicons-info',
			'description' => __('Environment & server specifications', 'ai-post-scheduler'),
			'group'       => 'observe',
		),
		'health' => array(
			'label'       => __('Repair', 'ai-post-scheduler'),
			'icon'        => 'dashicons-admin-tools',
			'description' => __('Maintenance, recovery & database tools', 'ai-post-scheduler'),
			'group'       => 'repair',
		),
		'background-processes' => array(
			'label'       => __('Background Processes', 'ai-post-scheduler'),
			'icon'        => 'dashicons-update',
			'description' => __('Indexing & other long-running jobs', 'ai-post-scheduler'),
			'group'       => 'lab',
		),
		'stress-test' => array(
			'label'       => __('Stress Test', 'ai-post-scheduler'),
			'icon'        => 'dashicons-superhero',
			'description' => __('AI provider load & reliability', 'ai-post-scheduler'),
			'group'       => 'lab',
		),
	);

	if (self::is_tab_available('dev-tools')) {
		$tabs['dev-tools'] = array(
			'label'       => __('Dev Tools', 'ai-post-scheduler'),
			'icon'        => 'dashicons-admin-tools',
			'description' => __('Seeder & developer utilities', 'ai-post-scheduler'),
			'group'       => 'lab',
		);
	}

	return $tabs;
}
```

Update `is_tab_available()` always-on list: add `overview`; keep `status` as a **legacy alias only** (remap, not a real tab). Remove `telemetry` / `cache-monitor` if #2433 already did.

`get_active_tab_key()`:

```php
if ('operations-insights' === $active_tab) {
	$active_tab = 'insights';
} elseif ('status' === $active_tab) {
	$active_tab = 'overview';
}
```

`render_tab_content()`: add `case 'overview':` that for now includes a stub template (Task 5 replaces it). Pass `group` through in `diagnostics.php` when building `$rail_items`.

Update `AIPS_Admin_Page_Context` HUB_DIAGNOSTICS: `default_tab` => `overview`; `sections` keys match `get_tabs()`; `child_pages['aips-status']` => `'overview'`. Drop telemetry/cache-monitor section keys if still present.

- [ ] **Step 5: Re-run tests**

```bash
make test-session ARGS="tests/Test_AIPS_Diagnostics_Controller.php"
```

Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add ai-post-scheduler/includes/class-aips-diagnostics-controller.php \
  ai-post-scheduler/templates/admin/diagnostics.php \
  ai-post-scheduler/templates/admin/partials/admin-rail.php \
  ai-post-scheduler/includes/class-aips-admin-page-context.php \
  ai-post-scheduler/tests/Test_AIPS_Diagnostics_Controller.php \
  ai-post-scheduler/assets/css/
git commit -m "feat(diagnostics): group rail into Overview, Observe, Repair, Lab"
```

---

### Task 3: Unify leftover System Status URLs onto Overview

**Files:**
- Modify: `ai-post-scheduler/includes/class-aips-admin-menu-helper.php` (`$diagnostics_tabs['system_status']`)
- Modify: `ai-post-scheduler/includes/class-aips-admin-menu.php` (`render_status_page()`)
- Test: `ai-post-scheduler/tests/Test_AIPS_Admin_Menu.php` and/or `Test_AIPS_Diagnostics_Controller.php`

**Interfaces:**
- Consumes: `redirect_to_hub($page, $tab)`
- Produces: `get_page_url('system_status')` contains `tab=overview`; hidden `aips-status` redirect uses `overview`

- [ ] **Step 1: Failing test**

```php
public function test_system_status_helper_url_points_at_overview() {
	$url = AIPS_Admin_Menu_Helper::get_page_url('system_status');
	$this->assertStringContainsString('page=aips-diagnostics', $url);
	$this->assertStringContainsString('tab=overview', $url);
}
```

- [ ] **Step 2: Run (FAIL while helper still maps to `status`)**

```bash
make test-session ARGS="tests/Test_AIPS_Diagnostics_Controller.php"
```

- [ ] **Step 3: Implementation**

```php
// class-aips-admin-menu-helper.php
'system_status' => 'overview',
```

```php
// class-aips-admin-menu.php
public function render_status_page() {
	$this->redirect_to_hub('aips-diagnostics', 'overview');
}
```

Fix the docblock that still says it delegates to `AIPS_System_Status`.

- [ ] **Step 4: Tests PASS + commit**

```bash
git commit -m "fix(diagnostics): send legacy System Status URLs to Overview"
```

---

### Task 4: Delete the dead System Status mega-page

**Files:**
- Delete: `ai-post-scheduler/templates/admin/system-status.php`
- Modify or delete: `ai-post-scheduler/includes/class-aips-system-status.php`
- Modify: `ai-post-scheduler/includes/class-aips-diagnostics-controller.php` (remove `render_status_tab()`)
- Modify: `ai-post-scheduler/tests/Test_AIPS_Diagnostics_Embedded_Templates.php` (remove `test_system_status_template_renders_as_partial`)
- Modify: `ai-post-scheduler/tests/Test_AIPS_System_Status.php` — if `condense_database_checks()` is unused after deletion, delete the test file and the class; if Operational Status still wants condensed DB rows, move the method to `AIPS_System_Status_Diagnostics_Service` first.

**Interfaces:**
- Consumes: none (dead path)
- Produces: `class_exists('AIPS_System_Status')` is false **or** the class no longer includes a template; `render_status_tab` gone

- [ ] **Step 1: Failing test that the mega-template is gone**

In `Test_AIPS_Diagnostics_Embedded_Templates`, replace the system-status test with:

```php
public function test_legacy_system_status_template_is_removed() {
	$this->assertFileDoesNotExist(AIPS_PLUGIN_DIR . 'templates/admin/system-status.php');
}
```

- [ ] **Step 2: Run (FAIL while file exists)**

```bash
make test-session ARGS="tests/Test_AIPS_Diagnostics_Embedded_Templates.php tests/Test_AIPS_System_Status.php"
```

- [ ] **Step 3: Delete template; collapse PHP class**

1. `git rm ai-post-scheduler/templates/admin/system-status.php`
2. Delete `render_status_tab()` from the diagnostics controller.
3. Grep `AIPS_System_Status` (not `AIPS_System_Status_Controller` / `_Diagnostics_Service`). If only `render_page()` + `condense_database_checks()` remain:
   - Move `condense_database_checks()` onto `AIPS_System_Status_Diagnostics_Service` (public, same signature).
   - Point `Test_AIPS_System_Status` at the service **or** fold those two tests into `Test_AIPS_System_Status_Diagnostics_Service`.
   - `git rm ai-post-scheduler/includes/class-aips-system-status.php` if empty of remaining duties.
4. Composer classmap: run `make composer-install` or the project’s usual dump-autoload so the deleted class is not required.

- [ ] **Step 4: Tests PASS + commit**

```bash
git commit -m "chore(diagnostics): remove unused System Status mega-page"
```

---

### Task 5: Overview snapshot service (honest status)

**Files:**
- Create: `ai-post-scheduler/includes/class-aips-diagnostics-overview-service.php`
- Modify: `ai-post-scheduler/ai-post-scheduler.php` container binding next to other diagnostics singletons
- Test: `ai-post-scheduler/tests/Test_AIPS_Diagnostics_Overview_Service.php`

**Interfaces:**
- Consumes: `AIPS_AI_Provider_Factory::create()`, `wp_next_scheduled('aips_generate_scheduled_posts')`, `AIPS_Resilience_Service::get_circuit_breaker_status()`, `AIPS_Background_Processes_Controller::get_snapshots()`, `AIPS_History_Repository::get_history()`, `AIPS_Config::get_option('aips_db_version')`, `AIPS_VERSION`, `AIPS_Logger::get_log_files()` + validated file read, `AIPS_System_Info_Provider::get_markdown_report()`, AI error count if a cheap repository method exists after #2433
- Produces:

```php
public function get_snapshot(): array {
	// array(
	//   'overall' => array('label' => string, 'type' => 'success'|'warning'|'error'),
	//   'cards' => array<int, array{
	//     'key' => string,
	//     'label' => string,
	//     'value' => string,
	//     'type' => string,
	//     'href' => string, // diagnostics tab URL or empty
	//   }>,
	//   'recommended' => array('label' => string, 'href' => string),
	// )
}

public function get_support_bundle_markdown(): string
```

Card keys (required): `cron`, `ai_provider`, `circuit`, `jobs`, `last_generation`, `db_version`.

Overall type rules (first match wins): `error` if AI unavailable **or** circuit `state === 'open'` **or** cron missing; else `warning` if DB version mismatch **or** last generation status is `failed` **or** any snapshot `is_active` with a failed message; else `success` with label `Operational`.

Recommended action (first match): missing cron → Repair (`tab=health`); circuit open → Repair; AI unavailable → Settings (`AIPS_Admin_Menu_Helper::get_page_url('settings')`); DB mismatch → Repair; active jobs → Background Processes; else Insights.

- [ ] **Step 1: Failing tests**

```php
public function test_snapshot_reports_inactive_cron_as_error() {
	wp_unschedule_hook('aips_generate_scheduled_posts');
	$service  = new AIPS_Diagnostics_Overview_Service();
	$snapshot = $service->get_snapshot();
	$cron     = wp_list_filter($snapshot['cards'], array('key' => 'cron'));
	$cron     = array_values($cron)[0];
	$this->assertSame('error', $cron['type']);
	$this->assertSame('error', $snapshot['overall']['type']);
}

public function test_support_bundle_includes_system_report_heading() {
	$md = (new AIPS_Diagnostics_Overview_Service())->get_support_bundle_markdown();
	$this->assertStringContainsString('#', $md);
	$this->assertNotEmpty(trim($md));
}
```

Mocking: if constructing the real service is too heavy in WP tests, inject optional constructor deps (`?AIPS_History_Repository`, `?AIPS_Resilience_Service`, `?AIPS_Background_Processes_Controller`, `?AIPS_Logger`). Default to container/`new` like other diagnostics services.

Last generation: `$this->history_repository->get_history(array('per_page' => 1, 'page' => 1, 'record_kind' => 'generation'))` (adjust `record_kind` to whatever `generation_run_condition()` uses; if the list mixes stress tests, add `'creation_method'` exclude or a dedicated `get_latest_generation_run()` on the repository — prefer a 15-line repo method over filtering in the service).

Jobs: count snapshots where `!empty($snapshot['is_active'])`. Value example: `2 running` or `Idle`. Href: `tab=background-processes`.

Circuit: `$status['state']` → Closed / Open / Half-open.

DB version: `version_compare((string) $stored, AIPS_VERSION, '==')`.

Support bundle markdown sections, in order:
1. Output of `AIPS_System_Info_Provider::get_markdown_report()`
2. `## Overview snapshot` — overall label + one line per card
3. `## Last log lines` — last 80 lines of the active log file via `AIPS_Logger::validate_log_filename()` + `file()`; if none, `(no log files)`
4. `## Recent AI errors` — if an errors repository `count()` / `get_recent(5)` exists, list them; else `(see Diagnostics → AI Errors)`

Do **not** include API keys, log filename secrets beyond the already-secret log path contents the admin can already download.

- [ ] **Step 2: Run FAIL**

```bash
make test-session ARGS="tests/Test_AIPS_Diagnostics_Overview_Service.php"
```

- [ ] **Step 3: Implement the service + container singleton**

Bind in `AI_Post_Scheduler::register_container_bindings()`:

```php
$container->singleton(AIPS_Diagnostics_Overview_Service::class, function () {
	return new AIPS_Diagnostics_Overview_Service();
});
```

- [ ] **Step 4: Tests PASS + commit**

```bash
git commit -m "feat(diagnostics): add Overview snapshot service"
```

---

### Task 6: Overview template, header chips, Copy Support Bundle

**Files:**
- Create: `ai-post-scheduler/templates/admin/diagnostics-overview.php`
- Modify: `ai-post-scheduler/includes/class-aips-diagnostics-controller.php` (`render_tab_content`, `get_page_context`)
- Modify: `ai-post-scheduler/includes/class-aips-admin-assets.php` (enqueue `admin-system-status.js` for `overview` so copy-to-clipboard can share the System Info copy helper, **or** add 15 lines to an existing diagnostics JS)
- Modify: `ai-post-scheduler/templates/admin/system-info.php` — remove the header PHP/WP duplicate if Overview now shows them (keep Copy System Report on System Info)

**Interfaces:**
- Consumes: `AIPS_Diagnostics_Overview_Service::get_snapshot()` and `get_support_bundle_markdown()`
- Produces: Overview HTML with cards linking to tabs; clipboard textarea `#aips-support-bundle-raw`

- [ ] **Step 1: Failing template test**

In `Test_AIPS_Diagnostics_Embedded_Templates`:

```php
public function test_overview_template_renders_cards_and_bundle() {
	$output = $this->render_template(
		'diagnostics-overview.php',
		array(
			'snapshot' => array(
				'overall'     => array('label' => 'Operational', 'type' => 'success'),
				'cards'       => array(
					array('key' => 'cron', 'label' => 'Cron', 'value' => 'Active', 'type' => 'success', 'href' => ''),
				),
				'recommended' => array('label' => 'View insights', 'href' => '#'),
			),
			'support_bundle' => "# report\n",
		)
	);
	$this->assertStringContainsString('aips-diagnostics-overview', $output);
	$this->assertStringContainsString('Copy Support Bundle', $output);
	$this->assertStringContainsString('Cron', $output);
}
```

- [ ] **Step 2: FAIL then implement template**

`diagnostics-overview.php` structure:

```php
<div class="aips-status-page aips-diagnostics-overview">
	<div class="aips-system-health-header aips-flex-header">
		<div>
			<h2><?php esc_html_e('Overview', 'ai-post-scheduler'); ?></h2>
			<p><?php esc_html_e('Live plugin health. Repair tools live under Repair; specs live under System Info.', 'ai-post-scheduler'); ?></p>
		</div>
		<div>
			<textarea id="aips-support-bundle-raw" class="aips-clipboard-hidden" readonly><?php echo esc_textarea($support_bundle); ?></textarea>
			<button type="button" class="aips-btn aips-btn-secondary aips-copy-support-bundle">
				<?php esc_html_e('Copy Support Bundle', 'ai-post-scheduler'); ?>
			</button>
		</div>
	</div>
	<!-- overall badge from $snapshot['overall'] -->
	<!-- cards grid: foreach $snapshot['cards'] as links when href set -->
	<!-- recommended: aips-btn-primary to $snapshot['recommended']['href'] -->
</div>
```

Wire `render_tab_content` `overview` case to resolve the service from the container, call `get_snapshot()` / `get_support_bundle_markdown()`, include the template.

`get_page_context('overview')` summary_items: overall label, cron value, jobs value (from the same snapshot; call the service once and reuse, do not query twice).

Remove hardcoded `'Operational'` from `get_page_context('health')`. Health chips: `'Repair tools'` / `'Advanced'` or omit extra chips.

Copy button: reuse the System Info clipboard pattern in `admin-system-status.js` (search `aips-copy-system-report`). Duplicate the handler for `.aips-copy-support-bundle` / `#aips-support-bundle-raw`. Enqueue those assets for `overview`.

- [ ] **Step 3: Tests + commit**

```bash
make test-session ARGS="tests/Test_AIPS_Diagnostics_Embedded_Templates.php tests/Test_AIPS_Diagnostics_Controller.php tests/Test_AIPS_Diagnostics_Overview_Service.php"
git commit -m "feat(diagnostics): render honest Overview with support bundle"
```

---

### Task 7: Repair tab — tools only, destructive opt-in, Advanced drawer

**Files:**
- Modify: `ai-post-scheduler/templates/admin/system-health.php`
- Test: new assertions in `Test_AIPS_Diagnostics_Embedded_Templates` (render health with fixture `refresh_task_groups` + `tables_status`)

**Interfaces:**
- Consumes: `get_refresh_task_groups()` already includes `'destructive' => bool`
- Produces: HTML checkboxes for destructive tasks **without** `checked`; class `aips-refresh-task-destructive` so existing JS confirm still runs; Cron Status + AI Provider panels **removed** from this template (they live on Overview)

- [ ] **Step 1: Failing test**

Render `system-health.php` with one destructive and one safe task. Assert:
- safe input has `checked`
- destructive input does **not** contain `checked`
- output contains `aips-refresh-task-destructive`
- output contains `aips-advanced-maintenance` (details wrapper)
- output does **not** contain the Cron Status heading (moved)

You will need to inject the same variables the template currently creates internally. If the template instantiates services at the top, **refactor it** to use variables set by the controller (`$refresh_task_groups`, `$tables_status`) like Overview, so tests can pass fixtures. Move that bootstrap into `render_tab_content` `case 'health':`.

- [ ] **Step 2: FAIL then implement**

Checkbox loop (match the unused mega-page, which already had this right):

```php
$is_destructive = !empty($task['destructive']);
$checkbox_class = $is_destructive ? 'aips-refresh-task aips-refresh-task-destructive' : 'aips-refresh-task';
?>
<input type="checkbox" class="<?php echo esc_attr($checkbox_class); ?>"
	name="aips_refresh_tasks[]" value="<?php echo esc_attr($task['step']); ?>"
	<?php echo $is_destructive ? '' : 'checked'; ?>>
```

Wrap **Database Storage & Table Status** and **Database Management** (Repair/Reinstall/Wipe) in:

```php
<details class="aips-advanced-maintenance">
	<summary><?php esc_html_e('Advanced maintenance', 'ai-post-scheduler'); ?></summary>
	... existing two panels ...
</details>
```

Keep on the default Repair surface: Maintenance & Recovery task checkboxes, Cache Subsystems rebuild, Refresh System / Rebuild Cache / Toggle All.

Delete the Cron Status and AI Provider Status panels from `system-health.php` (Overview cards cover them; Test Connection remains on Settings).

Rename visible H2 from “System Health & Tools” to “Repair”.

- [ ] **Step 3: Confirm JS already confirms destructive**

`assets/js/admin-system-status.js` `refreshSystem()` already checks `.aips-refresh-task-destructive:checked`. No JS change unless the class name was missing on the live template (it was).

- [ ] **Step 4: Tests PASS + commit**

```bash
git commit -m "feat(diagnostics): make Repair tools-only with opt-in destructive tasks"
```

---

### Task 8: Docs, assets enqueue, orphan grep, full focused suite

**Files:**
- Modify: `docs/AI_AGENT_REFERENCE.md` (Diagnostics hub paragraph)
- Modify: `ai-post-scheduler/CHANGELOG.md` (Unreleased)
- Modify: `ai-post-scheduler/includes/class-aips-admin-assets.php` — `is_diagnostics_tab($page, 'overview')` in the status-assets condition; remove telemetry enqueue if #2433 left a stub
- Grep: `system-status.php`, `render_status_tab`, `tab=status`, `System Health & Tools`, `Telemetry Stream`

- [ ] **Step 1: Grep orphans**

```bash
rg -n "system-status\\.php|render_status_tab|System Health & Tools|tab=status" ai-post-scheduler docs --glob '!vendor/**'
```

Expected: only remap comments / changelog / this plan.

- [ ] **Step 2: Changelog entry**

Under Unreleased:

```markdown
### Changed
- Diagnostics hub now defaults to Overview (status cards + support bundle) with Observe / Repair / Lab rail groups. Legacy `aips-status` and `tab=status` open Overview. Repair no longer selects destructive refresh tasks by default.
```

- [ ] **Step 3: Focused PHPUnit (one invocation)**

```bash
make test-session ARGS="tests/Test_AIPS_Diagnostics_Controller.php tests/Test_AIPS_Diagnostics_Overview_Service.php tests/Test_AIPS_Diagnostics_Embedded_Templates.php tests/Test_AIPS_Admin_Menu.php tests/Test_AIPS_System_Diagnostics_Service.php tests/Test_AIPS_System_Status_Controller.php tests/Test_AIPS_System_Status_Diagnostics_Service.php"
```

If `Test_AIPS_System_Status.php` still exists after Task 4, include it.

- [ ] **Step 4: Commit docs**

```bash
git commit -m "docs(diagnostics): document Overview hub IA"
```

---

### Task 9: Manual admin smoke (after automated tests)

Use Docker `make start` if the stack is already provisioned; do not run `./start-dev.sh` unless the environment was never provisioned.

Checklist (admin / admin):

1. `wp-admin/admin.php?page=aips-diagnostics` → Overview, grouped rail, real cron/AI/jobs chips (not a hardcoded Operational on a broken site).
2. Copy Support Bundle → clipboard has system report + snapshot.
3. `admin.php?page=aips-diagnostics&tab=status` → Overview.
4. `admin.php?page=aips-status` → Overview.
5. Repair: destructive prune checkboxes unchecked; Refresh System without them does not confirm-delete; checking one shows confirm.
6. Advanced maintenance disclosure hides table optimize / wipe until opened.
7. Observe tabs (operations, insights, AI errors, logs, system info) still render.
8. Lab: background processes + stress test; Dev Tools only with developer mode.
9. No Telemetry / Cache Monitor rail items.

---

## Suggested PR slices (if splitting)

Ship as **one PR** if the branch stays small. If review load is high, split:

1. Tasks 2–4 (IA + URL unify + delete mega-page) — safe, little UX copy.
2. Tasks 5–7 (Overview honesty + Repair split) — the user-visible change.
3. Task 8 docs ride with slice 2.

Do not split Overview registration from URL remaps (users would hit a missing default tab).

---

## Spec coverage

| Requested item | Tasks |
| :--- | :--- |
| 1. Four areas Overview / Observe / Repair / Lab | 2, 6 |
| 2. Kill unused mega-page | 4 |
| 3. Unify `aips-status` / `tab=status` / helper URLs | 2–3 |
| 4. Split see vs do; destructive unchecked; Advanced | 6–7 |
| 10. Honest Overview + jobs/last gen/DB CTA + support bundle | 5–6 |
| Ignore Telemetry / Cache Monitor (#2433) | 1, global constraints |

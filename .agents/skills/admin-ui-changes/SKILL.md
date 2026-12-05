---
name: admin-ui-changes
description: Implement or modify WordPress admin pages, menus, PHP templates, localization strings, and admin JS or CSS assets in wp-ai-scheduler following AIPS_Admin_Menu, AIPS.Templates, and AIPS.Utilities conventions. Use whenever touching templates/admin, assets/js, assets/css, or admin controllers.
---

# Admin UI Changes Skill

Use this skill when adding or modifying WordPress admin pages, menus, templates, localization, and admin JS/CSS in `wp-ai-scheduler`. Read `AGENTS.md` and `TESTING.md` before editing.

## Scope
- Admin menus/routes and admin-facing rendering (`AIPS_Admin_Menu`, `AIPS_Admin_Assets`, `AIPS_Admin_L10n`).
- `ai-post-scheduler/templates/admin/`, `ai-post-scheduler/assets/js/`, `ai-post-scheduler/assets/css/`, and admin page controllers.

## Required Workflow
1. **Map Page Ownership**
   - Verify route/menu registration in `AIPS_Admin_Menu::add_menu_pages()`.
   - Identify the controller that prepares view data and enqueues page assets via `AIPS_Admin_Assets` / `AIPS_Admin_L10n`.
2. **Separate Concerns**
   - Put business logic in `ai-post-scheduler/includes/` service/controller classes and all SQL in repository classes.
   - Keep templates in `ai-post-scheduler/templates/admin/` strictly focused on presentation.
3. **Security & WordPress Hygiene**
   - Escape all output according to context (`esc_html()`, `esc_attr()`, `esc_url()`, `wp_kses_post()`).
   - Verify nonces and `current_user_can('manage_options')` for state-changing actions, and parse AJAX booleans with `filter_var($val, FILTER_VALIDATE_BOOLEAN)`.
4. **Asset Updates & JS Module Pattern**
   - Follow the standard IIFE module pattern in `ai-post-scheduler/assets/js/`: `window.AIPS.ModuleName = { init(), bindEvents(), ... }`.
   - Dynamic HTML generation **must** use `AIPS.Templates.render(id, data)` (auto-escaped) or `AIPS.Templates.renderRaw(id, data)` (trusted HTML only)—never string concatenation.
   - Use `AIPS.Utilities.showToast(message, type)` instead of `alert()`, and `AIPS.Utilities.confirm(message, heading, buttons)` instead of `confirm()`.
   - Refresh DOM state via AJAX and re-render with `AIPS.Templates`; never call `location.reload()`.
5. **CSS Layout Structure**
   - Wrap admin pages in `div.wrap.aips-wrap` -> `div.aips-page-container` -> `div.aips-page-header` / `div.aips-content-panel`.
   - Reuse standard button classes (`aips-btn`, `aips-btn-primary`, `aips-btn-danger`), table classes (`table.aips-table`), and modal classes (`.aips-modal` -> `.aips-modal-content` -> `.aips-modal-header` / `.aips-modal-body` / `.aips-modal-footer`).
6. **Validation**
   - Run `php -l` on touched PHP files and relevant PHPUnit tests via `make test-session ARGS="..."` per `TESTING.md`.
   - Verify affected admin flows, selectors, localization keys, and escaping in the browser when applicable.

## Guardrails
- Do not register menu pages in `AIPS_Settings`; use `AIPS_Admin_Menu`.
- Avoid render-time controller reinstantiation or raw `$wpdb` calls in templates.
- Never use direct string concatenation for HTML generation in JS; use `AIPS.Templates`.
- Follow plugin PHP style conventions (`if (!defined('ABSPATH')) { exit; }`, tabs, `array()`).

## Useful Files & References
- `ai-post-scheduler/includes/class-aips-admin-menu.php`
- `ai-post-scheduler/includes/class-aips-admin-assets.php`
- `ai-post-scheduler/includes/class-aips-admin-ui-primitives.php`
- `ai-post-scheduler/templates/admin/`
- `ai-post-scheduler/assets/js/`
- `ai-post-scheduler/assets/css/`
- `.github/instructions/templates-php.instructions.md`
- `.github/instructions/assets-js.instructions.md`

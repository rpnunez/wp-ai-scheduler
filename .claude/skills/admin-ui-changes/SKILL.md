---
name: admin-ui-changes
description: Implement or modify WordPress admin pages, menus, PHP templates, localization strings, and admin JS or CSS assets in wp-ai-scheduler following AIPS_Admin_Menu, AIPS.Templates, and AIPS.Utilities conventions.
---

# Admin UI Changes Skill

Canonical cross-agent skill specification: [`.agents/skills/admin-ui-changes/SKILL.md`](../../../.agents/skills/admin-ui-changes/SKILL.md)

Use this skill when changing WordPress admin pages, menus, templates, localization, and admin JS/CSS in `wp-ai-scheduler`.

## Required workflow

Follow [`.agents/skills/admin-ui-changes/SKILL.md`](../../../.agents/skills/admin-ui-changes/SKILL.md):

1. **Map ownership & separate concerns**: Register routes in `AIPS_Admin_Menu::add_menu_pages()`, keep business logic in controllers/services and SQL in repositories, and keep `templates/admin/*.php` presentation-only with context-appropriate escaping (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`).
2. **Follow JS & CSS patterns**: Use the `window.AIPS.ModuleName` IIFE pattern, generate dynamic HTML solely via `AIPS.Templates.render()` / `renderRaw()`, use `AIPS.Utilities.showToast()` / `confirm()` (never `alert()`, `confirm()`, or `location.reload()`), and wrap layouts in `div.wrap.aips-wrap` -> `div.aips-page-container`.
3. **Validate**: Run `php -l` and targeted PHPUnit tests via `make test-session ARGS="..."` per `TESTING.md`, and verify affected admin flows.

## Useful agents
- `.claude/agents/l10n-reviewer.md` — review translation strings, `AIPS_Admin_L10n`, and output-context escaping
- `.claude/agents/qa-reviewer.md` — acceptance-criteria, UI edge-case, and verification review

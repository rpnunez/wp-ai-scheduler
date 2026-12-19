---
name: admin-ui-changes
description: Implement or modify WordPress admin pages, menus, PHP templates, localization strings, and admin JS or CSS assets in wp-ai-scheduler following AIPS_Admin_Menu, AIPS.Templates, and AIPS.Utilities conventions.
---

# Admin UI Changes Skill

Canonical skill definition: [`.agents/skills/admin-ui-changes/SKILL.md`](../../../.agents/skills/admin-ui-changes/SKILL.md)

Read and follow [`.agents/skills/admin-ui-changes/SKILL.md`](../../../.agents/skills/admin-ui-changes/SKILL.md) without duplicating or diverging from its workflow:
1. Map routes in `AIPS_Admin_Menu::add_menu_pages()`, keep business logic in controllers/services and SQL in repositories, and escape all output in `templates/admin/*.php`.
2. Follow the `window.AIPS.ModuleName` IIFE pattern, render dynamic HTML via `AIPS.Templates.render()` / `renderRaw()`, use `AIPS.Utilities.showToast()` / `confirm()` without `location.reload()`, wrap pages in `div.wrap.aips-wrap` -> `div.aips-page-container`, and verify via `php -l` and `make test-session ARGS="..."` per `TESTING.md`.

## Useful agents
- `.codex/agents/wordpress-reviewer.toml` — WordPress escaping, capability, and hygiene review
- `.codex/agents/l10n-reviewer.toml` — translation and localization review

---
name: ajax-controller-changes
description: Add or modify wp_ajax endpoints, controller handlers, and AIPS_Ajax_Registry routes in wp-ai-scheduler with proper nonce checks, capability checks, input sanitization, and AIPS_Ajax_Response JSON formatting.
---

# AJAX Controller Changes Skill

Canonical cross-agent skill specification: [`.agents/skills/ajax-controller-changes/SKILL.md`](../../../.agents/skills/ajax-controller-changes/SKILL.md)

Use this skill when adding or modifying plugin AJAX endpoints and controller handlers in `wp-ai-scheduler`.

## Required workflow

Follow [`.agents/skills/ajax-controller-changes/SKILL.md`](../../../.agents/skills/ajax-controller-changes/SKILL.md):

1. **Route & authorize**: Register every `wp_ajax_*` action in `AIPS_Ajax_Registry::$map`, bind hooks in the controller constructor, verify nonces with `check_ajax_referer(..., 'nonce', false)` and `current_user_can('manage_options')`, and return `AIPS_Ajax_Response::error()` on failure rather than `wp_die()`.
2. **Sanitize & isolate persistence**: Sanitize inputs with WordPress helpers, parse booleans with `filter_var($val, FILTER_VALIDATE_BOOLEAN)`, format responses with `AIPS_Ajax_Response`, and keep all `$wpdb` SQL inside repository classes.
3. **Validate**: Run `php -l` and PHPUnit tests covering both authorized happy paths and denied/invalid requests via `make test-session ARGS="..."` per `TESTING.md`.

## Useful agents
- `.claude/agents/ajax-controller-reviewer.md` — post-implementation review of routing, authorization, typed input, and responses

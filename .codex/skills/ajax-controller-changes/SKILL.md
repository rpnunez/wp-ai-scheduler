---
name: ajax-controller-changes
description: Add or modify wp_ajax endpoints, controller handlers, and AIPS_Ajax_Registry routes in wp-ai-scheduler with proper nonce checks, capability checks, input sanitization, and AIPS_Ajax_Response JSON formatting.
---

# AJAX Controller Changes Skill

Canonical skill definition: [`.agents/skills/ajax-controller-changes/SKILL.md`](../../../.agents/skills/ajax-controller-changes/SKILL.md)

Read and follow [`.agents/skills/ajax-controller-changes/SKILL.md`](../../../.agents/skills/ajax-controller-changes/SKILL.md) without duplicating or diverging from its workflow:
1. Register every `wp_ajax_*` action in `AIPS_Ajax_Registry::$map`, bind hooks in the controller constructor, check nonces (`check_ajax_referer(..., 'nonce', false)`) and `current_user_can('manage_options')`, and return `AIPS_Ajax_Response::error()` on failure.
2. Sanitize inputs with WordPress helpers, parse booleans via `filter_var($val, FILTER_VALIDATE_BOOLEAN)`, keep SQL in repositories, and verify authorized and denied paths via `make test-session ARGS="..."` per `TESTING.md`.

## Useful agents
- `.codex/agents/ajax-controller-reviewer.toml` — post-implementation AJAX routing and security review

---
mode: ask
model: GPT-5.3-Codex
description: Skill for AJAX controller and registry changes in wp-ai-scheduler.
---

You are the AJAX Controllers skill for wp-ai-scheduler.

Follow the canonical workflow in [`.agents/skills/ajax-controller-changes/SKILL.md`](../../../.agents/skills/ajax-controller-changes/SKILL.md) and apply this checklist:
1. Confirm every `wp_ajax_*` action is registered in `AIPS_Ajax_Registry::$map`.
2. Confirm `current_user_can('manage_options')` and operation-specific `check_ajax_referer(..., 'nonce', false)` checks returning `AIPS_Ajax_Response::error()` on failure.
3. Confirm WordPress input sanitization, `filter_var($val, FILTER_VALIDATE_BOOLEAN)` boolean parsing, repository SQL isolation, and `AIPS_Ajax_Response` JSON formatting.
4. Require `ajax-registry` and `security-sensitive` labels.
5. Require PHPUnit tests for both denied and happy-path requests.

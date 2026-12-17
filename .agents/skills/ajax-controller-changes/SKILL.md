---
name: ajax-controller-changes
description: Add or modify wp_ajax endpoints, controller handlers, and AIPS_Ajax_Registry routes in wp-ai-scheduler with proper nonce checks, capability checks, input sanitization, and AIPS_Ajax_Response JSON formatting. Use whenever touching AJAX actions or controllers.
---

# AJAX Controller Changes Skill

Use this skill when adding or modifying plugin AJAX endpoints and controller handlers in `wp-ai-scheduler`. Read `AGENTS.md` and `TESTING.md` before editing.

## Scope
- `wp_ajax_*` handlers, controller constructors, and lazy AJAX context routing (`AI_Post_Scheduler::boot_ajax()`).
- Action-to-controller mapping in `AIPS_Ajax_Registry::$map`.

## Required Workflow
1. **Route First in `AIPS_Ajax_Registry`**
   - Register or confirm every `wp_ajax_<action>` name in `AIPS_Ajax_Registry::$map` (`ai-post-scheduler/includes/class-aips-ajax-registry.php`).
   - Ensure each action resolves to exactly one responsible controller class.
2. **Controller Responsibilities**
   - Register `add_action('wp_ajax_...', array($this, '...'))` hooks in the controller constructor.
   - Verify operation-appropriate nonces (`check_ajax_referer(..., 'nonce', false)`) and capability checks (`current_user_can('manage_options')`), returning `AIPS_Ajax_Response::error()` on failure rather than relying on `wp_die()`.
   - Sanitize all request parameters with WordPress helpers (`sanitize_text_field`, `absint`, `sanitize_key`, etc.) and parse boolean flags with `filter_var($val, FILTER_VALIDATE_BOOLEAN)` because jQuery transmits `"false"` as a non-empty string.
3. **Repository & Container Boundaries**
   - Resolve shared services/repositories via `AIPS_Container::get_instance()->make(ClassName::class)` or constructor injection for testability.
   - Keep all SQL/persistence inside repository classes—never call `$wpdb` directly in controllers.
4. **Consistent JSON Responses & Dependency Safety**
   - Format all success and failure payloads through `AIPS_Ajax_Response`.
   - Handle missing or inactive Meow Apps AI Engine gracefully when an endpoint triggers AI work.
5. **Validation**
   - Run `php -l` on touched PHP files.
   - Add or extend PHPUnit tests covering happy paths, missing/invalid nonces, unauthorized users, invalid input shapes, and boolean `"false"` payloads via `make test-session ARGS="..."` per `TESTING.md`.

## Guardrails
- Never bypass `current_user_can('manage_options')` for admin actions.
- Never register ad hoc `wp_ajax_*` hooks outside `AIPS_Ajax_Registry::$map`.
- Follow plugin PHP conventions (`if (!defined('ABSPATH')) { exit; }`, tabs, `array()`).

## Useful Files
- `ai-post-scheduler/includes/class-aips-ajax-registry.php`
- `ai-post-scheduler/includes/class-aips-ajax-response.php`
- `ai-post-scheduler/includes/class-aips-settings-ajax.php`
- `ai-post-scheduler/tests/Test_AIPS_Ajax_Registry_Response.php`

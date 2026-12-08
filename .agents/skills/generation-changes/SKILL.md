---
name: generation-changes
description: Implement or modify AI post generation, component regeneration, prompt builders, generation contexts, retry resilience, and partial-generation recovery flows in wp-ai-scheduler. Use whenever touching AIPS_Generator, prompt builders, generation contexts, or post-generation schedulers.
---

# Generation Changes Skill

Use this skill when working on post generation, component regeneration, prompt builders, generation contexts, or scheduled generation flows in `wp-ai-scheduler`. Read `AGENTS.md`, `TESTING.md`, and `docs/AI_AGENT_REFERENCE.md` before editing.

## Scope
- Context-driven generation (`AIPS_Generation_Context`, `AIPS_Template_Context`, `AIPS_Topic_Context`, `AIPS_Generation_Context_Factory`).
- Prompt builders (`AIPS_Prompt_Builder*`), `AIPS_Generator`, `AIPS_Author_Post_Generator`, resilience/retry flows, and partial-generation recovery.

## Required Workflow
1. **Use Context-Based Generation**
   - Route generation inputs through `AIPS_Generation_Context` and `AIPS_Generation_Context_Factory` (`AIPS_Template_Context`, `AIPS_Topic_Context`).
   - Avoid introducing raw template-array or ad hoc parameter pipelines when context abstractions apply.
2. **Prompt Assembly Discipline**
   - Reuse shared or specialized prompt builders (`AIPS_Prompt_Builder*`) and site-wide strategy options (`AIPS_Settings::get_content_strategy_options()`).
   - Keep prompt composition isolated from AI transport/execution code.
3. **Lifecycle Observability**
   - Record lifecycle events, inputs, and outcomes via `AIPS_History_Service`, `AIPS_History_Container`, `AIPS_Generation_Logger`, `AIPS_Logger`, and `AIPS_Correlation_Id`.
4. **Resilience, Kill-Switches & Dependency Safety**
   - Use `AIPS_Resilience_Service::retry_with_backoff()` for retryable AI operations and handle missing or unconfigured Meow Apps AI Engine gracefully.
   - Respect global generation kill-switches (e.g., prevented scheduled AI generation) and ensure cron/batch slice callers remain idempotent on retry.
   - Preserve partial-generation tracking (`aips_post_generation_incomplete`, `aips_post_generation_component_statuses`, `AIPS_Partial_Generation_State_Reconciler`, `AIPS_Component_Regeneration_Service`) when touching component flows.
5. **Validation**
   - Run `php -l` on touched PHP files.
   - Cover happy paths, `WP_Error`/missing-engine failures, retry behavior, and partial-generation recovery via `make test-session ARGS="..."` per `TESTING.md`.

## Guardrails
- Keep scheduling orchestration in scheduler/service classes and all SQL in repository classes.
- Resolve shared collaborators via `AIPS_Container::get_instance()->make(...)` where registered.
- Follow plugin PHP conventions (`if (!defined('ABSPATH')) { exit; }`, tabs, `array()`).

## Useful Files
- `ai-post-scheduler/includes/class-aips-generation-context-factory.php`
- `ai-post-scheduler/includes/class-aips-generator.php`
- `ai-post-scheduler/includes/class-aips-author-post-generator.php`
- `ai-post-scheduler/includes/class-aips-resilience-service.php`
- `ai-post-scheduler/includes/class-aips-partial-generation-state-reconciler.php`
- `ai-post-scheduler/includes/class-aips-component-regeneration-service.php`

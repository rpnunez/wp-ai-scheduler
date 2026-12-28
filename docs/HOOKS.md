# AI Post Scheduler Hooks Documentation

This document lists all the actions and filters available in the AI Post Scheduler plugin. Developers can use these hooks to extend the plugin's functionality.

## AI Provider Filters

### `aips_wp_ai_client_prompt_builder`
Filters an optional prebuilt WordPress AI Client prompt builder before AIPS calls `wp_ai_client_prompt()`.

* **Arguments:**
  * `object|WP_Error|null $builder`: Replacement builder, or `null` to use WordPress core.
  * `string $prompt`: Prompt text for the request.
  * `AIPS_WP_AI_Client_Provider $provider`: Current provider adapter.

### `aips_wp_ai_client_connectors`
Filters active WordPress AI connectors before AIPS applies its connector allowlist and failover policy.

* **Arguments:**
  * `array $connectors`: Active AI connector definitions keyed by connector ID.

## Action Hooks

### Generation Framework

#### `aips_register_generation_components`
Fires once after a generation component registry has registered its built-in defaults. Use this to register or replace components.

*   **Arguments:**
    *   `AIPS_Generation_Component_Registry $registry`: The registry receiving extensions.

### Post Generation

#### `aips_post_generation_started`
Fires when the post generation process begins.

*   **Arguments:**
    *   `int $template_id`: The ID of the template being used.
    *   `string $topic`: The topic of the post (if applicable).

#### `aips_post_generation_failed`
Fires when the post generation process fails.

*   **Arguments:**
    *   `int $template_id`: The ID of the template being used.
    *   `string $error_message`: The error message describing the failure.
    *   `string $topic`: The topic of the post (if applicable).

#### `aips_post_generated`
Fires after a post has been successfully generated and saved.

*   **Arguments:**
    *   `int $post_id`: The ID of the newly created WordPress post.
    *   `object $template`: The template object used for generation.
    *   `int $history_id`: The ID of the history record associated with this generation.

#### `aips_post_generation_incomplete`
Fires after a post has been created but one or more requested components failed to generate.

*   **Arguments:**
    *   `int $post_id`: The ID of the created WordPress post.
    *   `array $component_statuses`: Per-component success map keyed by `post_title`, `post_excerpt`, `post_content`, and `featured_image`.
    *   `AIPS_Generation_Context $context`: The generation context used for the request.
    *   `int $history_id`: The ID of the history record associated with this generation.

#### `aips_post_components_updated`
Fires after AI Assistance saves updated post components.

*   **Arguments:**
    *   `int $post_id`: The updated post ID.
    *   `array $updated_components`: Updated component keys (`title`, `excerpt`, `content`, `featured_image`).
    *   `array $components`: Raw component payload submitted by AI Assistance.

#### `aips_generation_failed`
Fires when a non-scheduled/manual generation flow fails and should create a high-priority notification.

*   **Arguments:**
    *   `array $payload`: Associative payload containing keys such as `resource_label`, `error_code`, `error_message`, `context_type`, `context_id`, `history_id`, `creation_method`, `url`, `dedupe_key`, and `dedupe_window`.

#### `aips_quota_alert`
Fires when the AI service detects quota/rate-limit/circuit-breaker conditions that should notify administrators.

*   **Arguments:**
    *   `array $payload`: Associative payload containing keys such as `request_type`, `error_code`, `error_message`, `url`, `dedupe_key`, and `dedupe_window`.

#### `aips_integration_error`
Fires when the AI Engine integration is unavailable or misconfigured.

*   **Arguments:**
    *   `array $payload`: Associative payload containing keys such as `request_type`, `error_code`, `error_message`, `url`, `dedupe_key`, and `dedupe_window`.

#### `aips_partial_generation_state_reconciled`
Fires after partial-generation metadata is reconciled from current post values.

*   **Arguments:**
    *   `int $post_id`: The reconciled post ID.
    *   `array $component_statuses`: Normalized component status map.
    *   `string $source`: Reconciliation source (`save_post` or `aips_post_components_updated`).

### Schedule Execution

#### `aips_schedule_execution_started`
Fires when a specific schedule item begins execution.

*   **Arguments:**
    *   `int $schedule_id`: The ID of the schedule being executed.

#### `aips_schedule_execution_failed`
Fires when a schedule item fails to execute.

*   **Arguments:**
    *   `int $schedule_id`: The ID of the schedule.
    *   `string $error_message`: The error message.

#### `aips_scheduler_error`
Fires when a scheduled automation run fails or cannot obtain its execution lock and should create a high-priority notification.

*   **Arguments:**
    *   `array $payload`: Associative payload containing keys such as `schedule_id`, `template_id`, `schedule_name`, `error_code`, `error_message`, `frequency`, `history_id`, `url`, `dedupe_key`, and `dedupe_window`.

#### `aips_schedule_execution_completed`
Fires when a schedule item is successfully executed.

*   **Arguments:**
    *   `int $schedule_id`: The ID of the schedule.
    *   `int $result`: The result of the execution (post ID).

### Research & Trending Topics

#### `aips_trending_topic_scheduled`
Fires when a trending topic is converted into a schedule.

*   **Arguments:**
    *   `int $schedule_id`: The ID of the newly created schedule.
    *   `string $topic`: The topic text.
    *   `int $template_id`: The ID of the template assigned to the schedule.

#### `aips_scheduled_research_completed`
Fires when the automated research background process completes.

*   **Arguments:**
    *   `string $niche`: The niche that was researched.
    *   `int $saved_count`: The number of new topics saved.
    *   `array $topics`: The array of raw topic data retrieved.

### System / Operational Errors

#### `aips_system_error`
Fires when a plugin-level operational error occurs during activation, upgrade, or cron execution and should create a high-priority notification.

*   **Arguments:**
    *   `array $payload`: Associative payload containing keys such as `title`, `error_code`, `error_message`, `schedule_id`, `template_id`, `url`, `dedupe_key`, and `dedupe_window`.

### Planner

#### `aips_planner_topics_generated`
Fires after topics have been successfully generated by AI in the Planner.

*   **Arguments:**
    *   `array $topics`: Array of generated topic strings.
    *   `string $niche`: The niche/topic prompt used for generation.

#### `aips_planner_bulk_scheduled`
Fires after a bulk scheduling operation in the Planner is completed.

*   **Arguments:**
    *   `int $count`: The number of items scheduled.
    *   `int $template_id`: The ID of the template used.

### Article Structures

#### `aips_structure_created`
Fires after a new article structure is created.

*   **Arguments:**
    *   `int $id`: The ID of the new structure.
    *   `string $structure_data`: JSON encoded structure data.

#### `aips_structure_updated`
Fires after an article structure is updated.

*   **Arguments:**
    *   `int $structure_id`: The ID of the updated structure.
    *   `string $structure_data`: JSON encoded structure data.

#### `aips_structure_deleted`
Fires after an article structure is deleted.

*   **Arguments:**
    *   `int $structure_id`: The ID of the deleted structure.

### Prompt Builder

#### `aips_before_build_content_prompt`
Fires immediately before the content prompt is constructed.

*   **Arguments:**
    *   `object $template`: The template object.
    *   `string $topic`: The topic being processed.

---

### Integrations (Third-Party Plugin Bridge)

Despite the name, this framework isn't limited to third-party plugins —
`native_meta` (`AIPS_Integration_Native_Meta`) ships as a core adapter that
generates into plain WordPress post meta ("custom fields") on any post
type, no plugin required.

#### `aips_before_build_integration_field_prompt`
Fires immediately before the fallback single-field prompt for a mapped third-party field (e.g. an ACF field) is constructed. Only used when the batched prompt call fails and the manager falls back to one call per field — see `aips_before_build_integration_batch_prompt` for the normal (batched) path.

*   **Arguments:**
    *   `array $field_def`: Field definition (`key`, `label`, `native_type`, `instructions`).
    *   `AIPS_Generation_Context $context`: The generation context driving this post.

#### `aips_before_build_integration_batch_prompt`
Fires immediately before the batched prompt covering every generatable mapped field for one integration is constructed. This is the normal generation path — all mapped fields are generated in a single AI call rather than one call per field.

*   **Arguments:**
    *   `array $items`: List of `{mapping, field_def}` pairs, one per field in the batch.
    *   `AIPS_Generation_Context $context`: The generation context driving this post.

#### `aips_integration_fields_applied`
Fires after a batch of mapped fields has been generated and written for one integration on a post.

*   **Arguments:**
    *   `int $post_id`: The post the fields were written to.
    *   `string $integration_id`: Integration identifier (e.g. `acf`).
    *   `array $results`: `field_key => true|WP_Error` outcome map.

---

## Filter Hooks

### Prompt Builder

#### `aips_content_prompt`
Filters the final content prompt before it is sent to the AI service.

*   **Arguments:**
    *   `string $content_prompt`: The constructed prompt string.
    *   `object $template`: The template object.
    *   `string $topic`: The topic being processed.

---

### Integrations (Third-Party Plugin Bridge)

#### `aips_integrations_registry`
Registers a third-party plugin as an "AIPS-compatible plugin". Any plugin can add its own adapter here without modifying AIPS core — see `docs/AI_AGENT_REFERENCE.md` for the `AIPS_Integration_Interface` contract.

*   **Arguments:**
    *   `array $map`: `integration_id => class name implementing AIPS_Integration_Interface`.

```php
add_filter('aips_integrations_registry', function ($map) {
    $map['my_plugin'] = 'My_Plugin_AIPS_Integration';
    return $map;
});
```

#### `aips_integration_field_prompt`
Filters the fallback single-field prompt (used only when the batched call fails).

*   **Arguments:**
    *   `string $prompt`: The constructed prompt string.
    *   `array $field_def`: Field definition (`key`, `label`, `native_type`, `instructions`).
    *   `AIPS_Generation_Context $context`: The generation context driving this post.

#### `aips_integration_batch_prompt`
Filters the batched prompt covering every generatable mapped field for one integration — the normal generation path.

*   **Arguments:**
    *   `string $prompt`: The constructed prompt string.
    *   `array $items`: List of `{mapping, field_def}` pairs, one per field in the batch.
    *   `AIPS_Generation_Context $context`: The generation context driving this post.

---

## Deprecated/Removed Hooks

The following hooks have been removed or deprecated in recent versions:

*   `aips_post_generation_completed` (Removed in v1.7.0) - Use `aips_post_generated` instead.

---

## Batch Queue &amp; Async Generation Filters (added in 2.6.0)

### `aips_large_batch_threshold`

Filters the minimum item count that triggers async batch-queue dispatch. When `queue_job_type` is set in `AIPS_Bulk_Generator_Service::run()` and the item count is at or above this value, the job is persisted to `AIPS_Bulk_Batch_Job_Store` and dispatched as a series of cron events instead of running synchronously. Also used by `AIPS_Batch_Queue_Service::should_dispatch_as_batch()`.

*   **Type:** `filter`
*   **Default:** `5`
*   **Arguments:**
    *   `int $threshold` The minimum item count threshold.

---

### `aips_batch_max_jobs`

Filters the maximum number of individual cron events that `AIPS_Batch_Queue_Service` will schedule per large-batch run. Capped at `ceil(quantity / 2)` so there is always at least one item per event.

*   **Type:** `filter`
*   **Default:** `10`
*   **Arguments:**
    *   `int $max_jobs` Maximum number of batch cron events.

---

### `aips_batch_queue_window_seconds`

Filters the total time window (in seconds) over which `AIPS_Batch_Queue_Service` staggers the scheduled cron events of a large-batch run. Events are spread evenly across this window to reduce simultaneous AI load.

*   **Type:** `filter`
*   **Default:** `600` (10 minutes)
*   **Arguments:**
    *   `int $seconds` Total spread window in seconds.

---

### `aips_author_topics_batch_threshold`

Filters the minimum number of due authors that triggers per-author batching in `AIPS_Author_Topics_Scheduler`. When this many or more authors are due for topic generation, individual `aips_process_author_topics_slice` single events are dispatched instead of processing all authors inline.

*   **Type:** `filter`
*   **Default:** `3`
*   **Arguments:**
    *   `int $threshold` The minimum due-author count.

---

### `aips_author_topics_slice_stagger_seconds`

Filters the number of seconds between each staggered `aips_process_author_topics_slice` single event. Increase this value to spread AI requests out over a wider window and reduce simultaneous load.

*   **Type:** `filter`
*   **Default:** `10`
*   **Arguments:**
    *   `int $seconds` Seconds between consecutive author slice events.

---

### `aips_author_post_batch_threshold`

Filters the minimum number of due authors that triggers per-author batching in `AIPS_Author_Post_Generator`. When this many or more authors are due for post generation, individual `aips_process_author_post_slice` single events are dispatched instead of processing all authors inline.

*   **Type:** `filter`
*   **Default:** `3`
*   **Arguments:**
    *   `int $threshold` The minimum due-author count.

---

### `aips_author_post_slice_stagger_seconds`

Filters the number of seconds between each staggered `aips_process_author_post_slice` single event.

*   **Type:** `filter`
*   **Default:** `15`
*   **Arguments:**
    *   `int $seconds` Seconds between consecutive author post-slice events.

---

### `aips_default_topic_quantity`

Filters the fallback topic-generation quantity used by `AIPS_Prompt_Builder_Topic` when an author's `topic_generation_quantity` value is unset or less than 1.

*   **Type:** `filter`
*   **Default:** `5`
*   **Arguments:**
    *   `int $quantity` The fallback quantity.

---

### `aips_sources_cron_max_per_run`

Filters the maximum number of source-index rows processed per `AIPS_Sources_Cron` run. Increase this to process more sources per invocation when server resources allow; decrease it to avoid HTTP timeouts on shared hosting.

*   **Type:** `filter`
*   **Default:** `10` (`AIPS_Sources_Cron::MAX_PER_RUN`)
*   **Arguments:**
    *   `int $max` The maximum number of sources per run.

---

### `aips_restore_missing_cron_hooks`

Filters the recurring plugin cron hooks that `AIPS_Cron_Manager::restore_missing_recurring_events()` restores when they are enabled but missing from WP-Cron. It runs on admin page loads, WP-Cron requests and WP-CLI commands. Remove a hook to keep it unscheduled, or return an empty array to turn automatic restoring off.

*   **Type:** `filter`
*   **Default:** every missing, enabled hook
*   **Arguments:**
    *   `string[] $hooks` Hook names of enabled recurring events that are not scheduled.

---

### `aips_topic_expansion_context_limit`

Filters the maximum number of similar approved topics used as expanded context when `AIPS_Author_Post_Generator` generates a post from an author topic via `AIPS_Topic_Expansion_Service::get_expanded_context()`.

*   **Type:** `filter`
*   **Default:** `5`
*   **Arguments:**
    *   `int $limit` Maximum context topics.

---

## Semantic Embeddings & Related Posts Filters (added in 3.6.5)

### `aips_related_posts_query_args`

Filters query parameters before fetching related posts from `wp_aips_relationships`.

*   **Type:** `filter`
*   **Arguments:**
    *   `array $args`: Array containing `limit`, `min_similarity`, `post_types`.
    *   `int $post_id`: The source post ID.

---

### `aips_related_posts_html`

Filters the rendered HTML output for the Related Posts block, shortcode, or auto-append content.

*   **Type:** `filter`
*   **Arguments:**
    *   `string $html`: The rendered HTML.
    *   `int $post_id`: The source post ID.
    *   `array $posts`: The list of related post arrays.


---

### Link Index

#### `aips_link_resolver_url`
Filters a link URL after it has been made absolute and its fragment removed, before it is classified as internal/external and resolved to a post ID. Useful for multilingual setups that map language domains or path prefixes onto the primary site URL.

*   **Type:** `filter`
*   **Arguments:**
    *   `string $url`: Absolute `http(s)` URL without fragment.

#### `aips_link_resolver_internal_hosts`
Filters the host names treated as internal when classifying links. Hosts compare case-insensitively and ignore a leading `www.`.

*   **Type:** `filter`
*   **Arguments:**
    *   `string[] $hosts`: Defaults to the hosts of `home_url()` and `site_url()`.

#### `aips_link_insertion_skip_blocks`
Filters the Gutenberg blocks whose content never receives inserted internal links.

*   **Type:** `filter`
*   **Arguments:**
    *   `string[] $blocks`: Block names, e.g. `core/heading`, `core/code`, `core/html`, `core/buttons`, `core/navigation`.

#### `aips_link_click_is_bot`
Filters whether an internal link click comes from a bot and should not be counted (click tracking, 3.7.6).

*   **Type:** `filter`
*   **Arguments:**
    *   `bool $is_bot`: Whether the user agent matched the built-in bot pattern (or was empty).
    *   `string $user_agent`: The visitor's user agent.

#### `aips_link_click_report_days`
Filters how many days of internal link clicks the Link Report shows (default 30).

*   **Type:** `filter`
*   **Arguments:**
    *   `int $days`: Report window in days.

#### `aips_gsc_max_rows`
Filters the maximum number of Google Search Console rows (page × query) read per keyword sync (3.7.6).

*   **Type:** `filter`
*   **Arguments:**
    *   `int $max_rows`: Default `100000` (four API pages of 25,000 rows).

#### `aips_publish_linking_qualifies`
Filters whether a newly published post gets generation-time linking (3.7.6). By default a post qualifies when it was generated by AIPS, is published, is in the link index scope, and hasn't been linked yet.

*   **Type:** `filter`
*   **Arguments:**
    *   `bool $qualifies`: Default decision.
    *   `WP_Post $post`: The published post.

#### `aips_publish_linking_user`
Filters the user that generation-time linking acts as when it inserts links from cron. That user must be able to post unfiltered HTML, so embeds survive kses. Return `0` to only create suggestions.

*   **Type:** `filter`
*   **Arguments:**
    *   `int $user_id`: Default: the post author if they can post unfiltered HTML and edit others' posts, otherwise the first administrator.
    *   `int $post_id`: The published post.

#### `aips_publish_linking_completed`
Fires after a newly published AIPS post has been linked into the site.

*   **Type:** `action`
*   **Arguments:**
    *   `int $post_id`: The published post.
    *   `array $run`: Inbound run summary (`job_id`, `applied`, `review`, `skipped`).
    *   `int $outbound`: The number of outbound suggestions queued for review.

#### `aips_redirect_providers`
Filters the redirect providers AIPS can use (3.7.7). The order matters for "Automatic": the first available provider wins. The built-in provider is always added last if it's missing.

*   **Type:** `filter`
*   **Arguments:**
    *   `AIPS_Redirect_Provider[] $providers`: The Redirection, Yoast SEO Premium, Rank Math and built-in providers.

#### `aips_redirection_group_id`
Filters the Redirection plugin group that AIPS adds redirects to.

*   **Type:** `filter`
*   **Arguments:**
    *   `int $group_id`: Defaults to `0`, which means the first group of Redirection's WordPress module.

#### `aips_redirect_created`
Fires after AIPS creates a redirect.

*   **Type:** `action`
*   **Arguments:**
    *   `object $redirect`: The stored `aips_redirects` row (`source_path`, `target_url`, `status_code`, `provider`, `provider_ref`, `origin`, ...).

#### `aips_posts_consolidated`
Fires after two overlapping posts were consolidated (Cannibalization Shield → Consolidate).

*   **Type:** `action`
*   **Arguments:**
    *   `array $record`: `id`, `keep_id`, `retire_id`, `retire_url`, `previous_status`, `redirect_id`, `content_mode` (`none`, `revision` or `rewrite`), `revision_id`, `fixes`, `links_repointed`, `link_failures`, `user_id`, `time`.

#### `aips_posts_consolidation_undone`
Fires after a consolidation was undone.

*   **Type:** `action`
*   **Arguments:**
    *   `array $record`: The consolidation record (see `aips_posts_consolidated`).
    *   `string[] $warnings`: Steps that were skipped because a post was edited in the meantime.

#### `aips_silo_guide_items`
Filters the articles listed in a silo pillar's "In this guide" list.

*   **Type:** `filter`
*   **Arguments:**
    *   `array[] $items`: Items with `id`, `title`, `url` and `score` (closest to the pillar first, capped by the setting).
    *   `int $pillar_id`: The pillar post.

#### `aips_silo_guide_html`
Filters the HTML of a silo pillar's "In this guide" list.

*   **Type:** `filter`
*   **Arguments:**
    *   `string $html`: The `<nav class="aips-silo-guide">` markup.
    *   `array[] $items`: The listed items.
    *   `int $pillar_id`: The pillar post.

#### `aips_link_index_render_html`
Filters the HTML the link index reads for a post, after keyword link rules, so that links added when the post is displayed are counted. Silos use it for the "In this guide" list.

*   **Type:** `filter`
*   **Arguments:**
    *   `string $html`: HTML to index.
    *   `int $post_id`: The post.

#### `aips_link_index_hash_salt`
Filters extra state mixed into a post's link index hash. When the salt changes, the next scan re-indexes the post.

*   **Type:** `filter`
*   **Arguments:**
    *   `string $salt`: Extra state (default empty).
    *   `int $post_id`: The post.

#### `aips_inbound_anchor_phrases`
Filters the phrases used to place inbound links to a post (most specific first). Defaults to the post's top Google Search Console queries (when connected), the Yoast / Rank Math focus keyword(s), the full title when it has 2–8 words, and 2–4 word runs of the title that do not start or end with a stop word.

*   **Type:** `filter`
*   **Arguments:**
    *   `string[] $phrases`: Anchor phrases.
    *   `WP_Post $target`: The post that should receive links.

#### `aips_internal_link_inserted`
Fires after a suggested internal link is inserted into its source post.

*   **Type:** `action`
*   **Arguments:**
    *   `int $suggestion_id`: Row ID in `aips_internal_links`.
    *   `int $source_id`: Post that received the link.
    *   `int $target_id`: Post being linked to.

#### `aips_internal_link_reverted`
Fires after an inserted internal link is undone and the original text restored.

*   **Type:** `action`
*   **Arguments:**
    *   `int $suggestion_id`: Row ID in `aips_internal_links`.
    *   `int $source_id`: Post the link was removed from.

#### `aips_inbound_suggest_below`
Filters the inbound-link count below which the Link Report offers "Suggest Links" for a post.

*   **Type:** `filter`
*   **Arguments:**
    *   `int $threshold`: Default `3` (posts linked from 0–2 other posts).

#### `aips_content_indexer_skip_post_save`
Skip semantic re-indexing (embeddings + relationships) for a post save. Auto-link runs return `true` while inserting links, because adding an `<a>` tag does not change a post's text.

*   **Type:** `filter`
*   **Arguments:**
    *   `bool $skip`: Default `false`.
    *   `int $post_id`: Post being saved.

### Sources reliability hooks

- `aips_pre_generate_post`: filter called with the current `AIPS_Generation_Context` before post generation. Return a `WP_Error` to reject generation. The built-in generation limiter uses this hook and reserves quota until the pipeline finishes.
- `aips_generation_rate_limit_exceeded`: action fired when an hourly, daily, weekly, or monthly ceiling is reached; receives period, limit, count, context, and optional post type.

- `aips_fetch_sources`: earliest-due single-event fetch dispatcher. It replaces the legacy recurring event, preserving individual Source intervals. No event remains when no active Source has automatic fetching enabled.
- `aips_fetch_sources_continue`: one single event after 60 seconds when overdue work remains or worker ownership is busy; every run rechecks due state. Default batch size is ten (`aips_sources_cron_max_per_run`), with a 20-second soft budget checked between Sources and an expiring 300-second owner lease shared with manual fetching.
- `aips_sources_selection_diagnostic`: action with one associative payload: `reason` (`no_groups`, `no_active_sources`, `no_content`, `prompt_budget`), `group_ids`, `source_ids`, `omitted_source_ids`. Generation records diagnostics; previews return them without recording usage.
- `aips_source_snapshots_injected`: compatible three-argument action (`snapshots`, `term_ids`, `sources`) at usage recording for a submitted AI request, including content regeneration. Render-only prompt previews emit no usage action. An AI-generated post preview submits a real request and counts usage. Usage records once at the first provider attempt, including failed calls and retries; unavailable providers, open circuits, and local rate-limit rejections do not count. Usage does not establish model reliance or publication.
- `aips_sources_archive_maintenance`: daily cleanup only when `aips_source_archive_retention_days` is nonzero (default 0, maximum 3650).
- `aips_sources_archive_maintenance_continue`: single 60-second continuation for remaining expired snapshots. Each run deletes at most 100 rows and protects the newest usable current-URL snapshot. Metadata in generation history is retained. Both maintenance hooks are cleared when retention is disabled or the plugin is deactivated.

Response and prompt limits default through `AIPS_Config`: `aips_source_fetch_max_response_bytes` (2097152 bytes; responses reaching the limit are rejected) and `aips_source_prompt_total_max_chars` (16000 Unicode snippet characters). Per-Source limits remain in effect. Archive selection projects one least-used/FIFO snapshot per eligible Source without loading raw HTML.

Injected `AIPS_AI_Service_Interface` implementations must support the internal `_aips_on_submission` option: invoke its callable immediately before the first provider attempt, after local guards, and strip it from provider parameters and logs. Preserve the same one-shot callback across retries and JSON fallbacks. The default service implements this boundary; rendering alone never invokes it.

### Monetization lifecycle (issue #2480)

- `aips_process_offer_expirations`: hourly cron (registered in `AIPS_Cron_Registry`, cleared on deactivation). It only starts an `offer_expiration` batch job (`AIPS_Job_Registry::TYPE_OFFER_EXPIRATION`, handler `AIPS_Deal_Expiration_Service`) when expired deals or unswept expired offers are waiting and no such job is open; a paused job holds back the next run. The job processes published posts whose `offer_expires_at` custom field has passed, then each expired offer's posts, one bounded slice per tick, and keeps its position in the job payload. It is listed on Background Processes (and in the admin bar while it runs) as Offer Expiration, with Start, Pause/Resume and Stop. Processed posts get `_aips_offer_expired_at`, `_aips_offer_expiry_action` (`swapped`, `expired`, `archived`) and, after a swap, `_aips_offer_fallback_applied`, so re-runs do nothing.
  - `offer_expires_at` parsing: digits are a Unix timestamp (UTC); `YYYY-MM-DD` expires at 23:59:59 site time; `YYYY-MM-DD HH:MM[:SS]` (space or `T`) is site time unless it carries `Z` or an offset; anything else is invalid and never expires the post.
  - With a valid `fallback_offer_id` (an enabled affiliate offer that is not one of the post's own injected offers), links to the retired offers in that post's content are rewritten to the fallback's public URL and `_aips_affiliate_injected` becomes the fallback. Without one, the post is only marked expired and stays published; it is moved to draft only when the `aips_offer_expiry_unpublish` setting is on (default off).
- `aips_offer_expiration_batch_size` (filter): rows read per job slice (deal posts, or posts checked for one expired offer). Default `50`, clamped to 1-500.
- `aips_offer_expired` (action): `( int $post_id, string $action, int $fallback_id )` after a deal post's expiry is processed.
- Offer-level expiry (3.10.0): offers in `aips_affiliate_links` have `expires_at` (DATETIME, UTC, NULL = never) and `fallback_offer_id` (NULL = none). Offers with `expires_at` at or before now are excluded from tag injection, generation-time selection (including an expired pinned override, which is replaced by the first usable offer on its fallback chain), global fallbacks, the retroactive scan and applying staged suggestions. The same `aips_process_offer_expirations` run then walks expired offers: each post whose `_aips_affiliate_injected` still records one has that offer's links swapped to the first enabled, non-expired offer on its fallback chain (at most 10 hops); without one, content is left unchanged and the post is only marked (drafted only when `aips_offer_expiry_unpublish` is on). Per-post markers live in `_aips_expired_offers` (`offer_id => array( action, at, fallback )`). When every post of an expired offer has been handled, the offer row's `expiry_swept_sig` stores an md5 of its `expires_at` and fallback, so later runs skip it until either changes. A deal post whose `fallback_offer_id` has expired uses that offer's chain the same way.
- `aips_affiliate_offer_expired_in_post` (action): `( int $post_id, int $offer_id, string $action, int $fallback_id )` after the run handled one post's link to an expired offer. `$action` is `swapped`, `expired` or `archived`.
- `aips_output_product_jsonld` (filter): `( bool $output, int $post_id )`. Whether AIPS prints Product JSON-LD in `wp_head` for a singular published post. Defaults to `true`, except `false` on `product` posts when WooCommerce or Yoast WooCommerce SEO is active, and on posts with a Rank Math Product schema, because those plugins print their own.
- `aips_product_jsonld_schema` (filter): `( array $schema, int $post_id )`. Adjust the Product schema before encoding; return `null` to print nothing. Properties are only emitted when their custom fields hold real data: no default currency or availability, and no `aggregateRating` without both `rating` and `rating_count`.
- `aips_output_faq_jsonld` (filter, 3.12.4): `( bool $output, int $post_id )`. Whether AIPS prints FAQPage JSON-LD in `wp_head`. Defaults to `true` only for posts generated with the template's "Add FAQ structured data" setting on (post meta `_aips_faq_schema`), and `false` when the post contains the FAQ block of Yoast SEO, Rank Math, All in One SEO or SEOPress, or has a Rank Math FAQ schema.
- `aips_faq_jsonld_schema` (filter, 3.12.4): `( array $schema, int $post_id )`. Adjust the FAQPage schema before encoding; return `null` to print nothing. Questions and answers are read from the FAQ accordion in the saved post content, so edits made in the editor are reflected.
- `aips_content_sections_prompt_block` (filter, 3.12.4): `( string $block, array $settings, mixed $subject )`. The prompt block for a template's content sections (FAQ, pros and cons, who should buy, table of contents, paragraph and subheading rules). Empty when none are on.
- `aips_content_section_headings` (filter, 3.12.4): `( array $headings )`. Headings the prompt asks for and the post-processor recognises, keyed `faq`, `pros_cons`, `pros`, `cons`, `who_should_buy`. The first entry of each list is the one named in the prompt.
- `aips_toc_min_headings` (filter, 3.12.4): `( int $min )`. Fewest H2/H3 headings a post needs before a table of contents is added. Default `3`.

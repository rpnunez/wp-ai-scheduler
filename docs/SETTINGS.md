# AI Post Scheduler Settings Reference

This document catalogs plugin option keys and defaults. For setup guidance, see the [development setup guide](SETUP.md).

The tables below document registered option keys and defaults that operators commonly configure. They are not an exhaustive dump of every key in `AIPS_Settings_Registry`; treat the registry as the source of truth for unlisted options.

### 1. Vector Embeddings, Indexer & Background Queue

| Option Key | Type | Default | UI Location | Description |
| :--- | :--- | :--- | :--- | :--- |
| `aips_embeddings_enabled` | `boolean` | `true` | Indexer / AI Settings | Global kill-switch for the vector embeddings subsystem. |
| `aips_embeddings_provider` | `string` | `""` | Indexer / AI Settings | Active embeddings provider. Empty means auto-detect. Registered ids that support embeddings are `'meow'` and `'wp_ai_client'`. |
| `aips_embeddings_model` | `string` | `'text-embedding-3-small'` | Indexer / AI Settings | AI vector model used for embeddings generation. |
| `aips_embeddings_dimensions` | `integer` | `1536` | Indexer / AI Settings | Vector coordinate dimensions (e.g. 1536 for OpenAI, 768 for Gemini). |
| `aips_embeddings_env_id` | `string` | `""` | Indexer / AI Settings | Optional Meow Apps AI Engine environment ID for embeddings. |
| `aips_indexer_post_types` | `array` | `['post']` | Indexer / Scope | Array of public WordPress post types eligible for semantic indexing. |
| `aips_embeddings_scope` | `string` | `'aips_only'` | Indexer / Scope | Scope of posts indexed (`aips_only`, `all`, `date_range`). Legacy `'all_posts'` is sanitized to `'all'`. |
| `aips_auto_index_on_publish` | `boolean` | `true` | Indexer / Scope | Master toggle for automatically processing posts when published. |
| `aips_indexer_publish_execution_timing` | `string` | `'queued'` | Indexer / Scope | Execution mode on publish: `'queued'` (debounced batch), `'immediate'` (sync), `'disabled'`. |
| `aips_indexer_batch_size` | `integer` | `10` | Indexer / Scope | Number of posts processed per background batch slice. |
| `aips_indexer_queue_debounce_seconds` | `integer` | `15` | Indexer / Scope | Delay in seconds before a scheduled batch queue executes. |
| `aips_indexer_quota_pause_enabled` | `boolean` | `true` | Indexer / Scope | Auto-pauses background indexing when approaching remote quota limits. |
| `aips_indexer_queue_notifications_enabled`| `boolean` | `true` | Indexer / Scope | Dispatches admin email notifications when queue auto-pauses on quota limits. |
| `aips_indexer_error_pause_duration` | `integer` | `30` | Indexer / Scope | Duration for which indexing halts upon encountering remote rate limit errors. |
| `aips_indexer_error_pause_unit` | `string` | `'minutes'` | Indexer / Scope | Time unit for auto-cooldown duration (`'minutes'`, `'hours'`, `'days'`). |
| `aips_indexer_consecutive_error_threshold`| `integer` | `2` | Indexer / Scope | Number of consecutive remote rate limit errors before triggering cooldown. |
| `aips_indexer_similarity_threshold` | `float` | `0.65` | Indexer / Scope | Minimum cosine similarity (0.10–1.00) for two posts to be considered related. |
| `aips_indexer_post_cluster_threshold` | `float` | `0.65` | Indexer / Clusters | Minimum similarity threshold for grouping connected posts into thematic clusters. |
| `aips_enable_post_insights_ui` | `boolean` | `true` | Settings > General | Toggles AI Insights column, duplication badges, and editor panels on WP screens. |
| `aips_indexer_topics_continuous_sync` | `boolean` | `true` | Indexer / Scope | Automatically indexes Author Topics into the vector store upon creation. |
| `aips_indexer_topics_execution_timing` | `string` | `'immediate'` | Indexer / Scope | Execution mode on topic creation: `'immediate'` (sync) or `'queued'`. |
| `aips_indexer_scan_entity_scope` | `string` | `'all'` | Indexer / Scope | Default entity scope for backfill scanning (`'all'`, `'posts'`, `'topics'`). |
| `aips_embeddings_rate_limits_enabled` | `boolean` | `true` | Indexer / Limits | Enforces sliding-window API quotas to protect API budgets. |
| `aips_embeddings_daily_limit` | `integer` | `50` | Indexer / Limits | Maximum embedding API calls permitted within a rolling 24-hour window. |
| `aips_embeddings_weekly_limit` | `integer` | `200` | Indexer / Limits | Maximum embedding API calls permitted within a rolling 7-day window. |
| `aips_embeddings_monthly_limit` | `integer` | `500` | Indexer / Limits | Maximum embedding API calls permitted within a rolling 30-day window. |
| `aips_indexer_verbose_history` | `boolean` | `false` | Indexer / Scope | Logs granular step-by-step vector indexing events in the History tab. |

### 2. Author Topics & Semantic Gatekeeper

| Option Key | Type | Default | UI Location | Description |
| :--- | :--- | :--- | :--- | :--- |
| `aips_author_topic_auto_approval_mode` | `string` | `'manual'` | Settings > Feedback & Topics | Global policy for authors set to "Use Global Settings": `'manual'`, `'all'`, `'score'`, or `'similarity'`. |
| `aips_author_topic_auto_approval_min_score` | `integer` | `70` | Settings > Feedback & Topics | Minimum AI quality score (1-100) for `'score'` mode. |
| `aips_author_topic_auto_approval_min_relevance` | `integer` | `65` | Settings > Feedback & Topics | Minimum niche relevance percentage (1-100) for `'similarity'` mode. |
| `aips_author_topic_auto_approval_max_similarity` | `float` | `0.85` | Settings > Feedback & Topics | Maximum duplicate similarity ceiling (0.50-0.99) for `'similarity'` mode. |
| `aips_author_topic_auto_approval_fallback` | `string` | `'smart_split'` | Settings > Feedback & Topics | Non-qualifying handling: `'pending'`, `'rejected'`, or `'smart_split'` (reject duplicates, hold the rest). |

### 3. General & Editorial Workflow

| Option Key | Type | Default | UI Location | Description |
| :--- | :--- | :--- | :--- | :--- |
| `aips_default_post_status` | `string` | `'draft'` | Settings > General | Default WordPress post status (`draft`, `pending`, `publish`) for generated content. |
| `aips_default_post_author` | `integer` | `1` | Settings > General | Default WordPress user ID assigned as author to generated posts. |
| `aips_default_category` | `integer` | `0` | Settings > General | Default WordPress category ID assigned to newly generated posts (`0` means none selected). |
| `aips_bulk_publish_async_threshold` | `integer` | `30` | Settings > General | On Pending Review, publishing this many drafts or more runs in the background (clamped 2–500). |
| `aips_max_post_images_limit` | `integer` | `5` | Settings > General | Maximum number of images inserted into generated content (0–20). |
| `aips_allowed_image_sources` | `array` | `['ai_prompt', 'unsplash', 'media_library']` | Settings > General | Enabled sources for content image insertion. |

### 4. AI Generation, Providers & Token Budgets

| Option Key | Type | Default | UI Location | Description |
| :--- | :--- | :--- | :--- | :--- |
| `aips_ai_provider` | `string` | `""` | Settings > Engine | Content generation AI provider. Empty means auto-detect. Registered ids are `'meow'` and `'wp_ai_client'`; other values fall through to auto-detect. |
| `aips_ai_model` | `string` | `""` | Settings > Engine | Specific LLM model name used for content generation. |
| `aips_ai_env_id` | `string` | `""` | Settings > Engine | Optional AI environment ID (for example a Meow Apps AI Engine environment). |
| `aips_wp_ai_connectors` | `ui` | n/a | Settings > Engine | Composite WordPress AI connector control (not a stored option). Backed by the three keys below. |
| `aips_wp_ai_connector_mode` | `string` | `'all'` | Settings > Engine | Connector selection mode (`'all'` or `'selected'`). |
| `aips_wp_ai_connector_ids` | `array` | `[]` | Settings > Engine | Ordered connector ids used when mode is `'selected'`. |
| `aips_wp_ai_connector_failover` | `boolean` | `true` | Settings > Engine | Try the next allowed connector after a connector-specific failure. |
| `aips_prevent_scheduled_ai_generation` | `boolean` | `false` | Settings > Engine | Temporarily pauses background generation schedules without changing other configuration. |
| `aips_max_tokens_limit` | `integer` | `16000` | Settings > Engine | Maximum overall token budget ceiling for AI generation requests. |
| `aips_max_tokens_title` | `integer` | `150` | Settings > Engine | Max token allocation for article title generation. |
| `aips_max_tokens_content` | `integer` | `4000` | Settings > Engine | Max token allocation for article body generation. |
| `aips_max_tokens_excerpt` | `integer` | `300` | Settings > Engine | Max token allocation for post excerpt generation. |
| `aips_conversational_generation` | `boolean` | `false` | Settings > Engine | Generates post components conversationally with a combined metadata turn to cut API calls and save tokens. |
| `aips_conversational_metadata_turn` | `boolean` | `true` | Developer / Filter | Implied by conversational generation; controls whether metadata is combined in one turn (filterable via `aips_conversational_metadata_turn`). |

### 5. Frontend Related Posts Engine

| Option Key | Type | Default | UI Location | Description |
| :--- | :--- | :--- | :--- | :--- |
| `aips_related_posts_enabled` | `boolean` | `true` | Settings > Engine | Enables automated semantic related posts retrieval for frontend use. |
| `aips_related_posts_auto_append` | `boolean` | `false` | Settings > Engine | Automatically appends related post recommendations to post content. |
| `aips_related_posts_heading` | `string` | `'Related Articles'` | Settings > Engine | Heading title displayed above the related posts section. |
| `aips_related_posts_count` | `integer` | `4` | Settings > Engine | Number of semantic related posts to display (1–12). |
| `aips_related_posts_layout` | `string` | `'grid'` | Settings > Engine | Visual layout for related posts (`'grid'` or `'list'`). |

### 6. Semantic Deduplication & Cannibalization Prevention

| Option Key | Type | Default | UI Location | Description |
| :--- | :--- | :--- | :--- | :--- |
| `aips_deduplication_mode` | `string` | `'warn'` | Settings > Feedback & Topics | Action on duplicate detected: `'warn'` (log warning) or `'block'` (abort generation). |
| `aips_deduplication_threshold` | `float` | `0.85` | Settings > Feedback & Topics | Minimum cosine similarity (0.50–0.99) to flag duplicate content. |
| `aips_topic_similarity_threshold` | `float` | `0.85` | Settings > Feedback & Topics | Similarity threshold for flagging duplicate topic suggestions in Feedback. |

### 7. Resilience, Retries & Circuit Breaker

| Option Key | Type | Default | UI Location | Description |
| :--- | :--- | :--- | :--- | :--- |
| `aips_enable_retry` | `boolean` | `false` | Settings > Resilience & Limits | Automatically retries failed external API requests. |
| `aips_retry_max_attempts` | `integer` | `3` | Settings > Resilience & Limits | Maximum retry attempts before recording a permanent failure. |
| `aips_retry_initial_delay` | `integer` | `1` | Settings > Resilience & Limits | Initial backoff delay in seconds between retries. |
| `aips_wp_ai_request_timeout` | `integer` | `90` | Settings > Resilience & Limits | Seconds to wait for one WordPress AI Client response (30–300). The `aips_wp_ai_client_request_timeout` filter still overrides it. |
| `aips_wp_ai_connector_cooldown` | `integer` | `60` | Settings > Resilience & Limits | Seconds a WordPress AI connector is paused after two failed requests in a row (0–3600; 0 means no pause). |
| `aips_wp_ai_connector_config_cooldown` | `integer` | `900` | Settings > Resilience & Limits | Seconds a WordPress AI connector is paused after one API key, approval, billing, or quota error (0–86400; 0 means no pause). |
| `aips_enable_rate_limiting` | `boolean` | `false` | Settings > Resilience & Limits | Throttles outbound AI generation requests. |
| `aips_rate_limit_requests` | `integer` | `10` | Settings > Resilience & Limits | Maximum requests permitted per rate limit window. |
| `aips_rate_limit_period` | `integer` | `60` | Settings > Resilience & Limits | Rate limit sliding window duration in seconds. |
| `aips_enable_circuit_breaker` | `boolean` | `false` | Settings > Resilience & Limits | Trips open to protect external services during consecutive outages. |
| `aips_circuit_breaker_threshold` | `integer` | `5` | Settings > Resilience & Limits | Number of consecutive failures before tripping the circuit breaker. |
| `aips_circuit_breaker_timeout` | `integer` | `300` | Settings > Resilience & Limits | Cooldown duration in seconds before testing circuit recovery. |

### 8. Site-Wide Content Strategy & Identity

| Option Key | Type | Default | UI Location | Description |
| :--- | :--- | :--- | :--- | :--- |
| `aips_site_niche` | `string` | `""` | Settings > Content Strategy | Primary topic / subject matter niche of the website. |
| `aips_site_target_audience` | `string` | `""` | Settings > Content Strategy | Description of the intended target audience persona. |
| `aips_site_content_goals` | `string` | `""` | Settings > Content Strategy | Primary goals of generated content (e.g. educate, convert). |
| `aips_default_article_structure_id` | `integer` | `0` | Settings > Content Strategy | Default article structure template ID applied to posts. |
| `aips_site_brand_voice` | `string` | `""` | Settings > Content Strategy | Brand voice and tone instructions passed to AI generation prompts. |
| `aips_site_content_language` | `string` | `'en'` | Settings > Content Strategy | Primary language code for article generation. |
| `aips_site_content_guidelines` | `string` | `""` | Settings > Content Strategy | Editorial rules, formatting guidelines, and stylistic constraints. |
| `aips_site_excluded_topics` | `string` | `""` | Settings > Content Strategy | Negative keywords and forbidden topics excluded from generation. |
| `aips_research_niches` | `array` | `[]` | Settings > Content Strategy | Stored topic research niches and search term configurations. |

### 9. Notifications, Cache & Performance

| Option Key | Type | Default | UI Location | Description |
| :--- | :--- | :--- | :--- | :--- |
| `aips_review_notifications_email` | `string` | `""` | Settings > Notifications | Destination email for scheduler failure and quota warnings. Empty falls back to `admin_email` at runtime. |
| `aips_notification_preferences` | `array` | `[...]` | Settings > Notifications | Enabled notification event channels (failures, completions, pauses). |
| `aips_cache_driver` | `string` | `'array'` | Settings > Performance | Caching driver (`'array'`, `'wp_object_cache'`, `'db'`). |
| `aips_cache_default_ttl` | `integer` | `3600` | Settings > Performance | Default cache time-to-live in seconds for cached entities. |
| `aips_cache_db_prefix` | `string` | `""` | Settings > Performance | Optional key prefix for cache isolation. |

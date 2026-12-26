# HANDOFF — PR #2541 (`enhance_aips_settings_page`)

> **⚠️ DELETE THIS FILE BEFORE MERGING INTO `main`.**  
> This temporary handoff consolidates the Teamwork `SPEC.md`, Gate 2 shard reviews (`gate2_shard1_review.md`, `gate2_shard2_review.md`, `gate2_shard3_review.md`), and empirical `challenge_report.md` so the next agent has full context without re-running discovery.

- **PR**: #2541 — `feat(settings,ai): overhaul Settings page, extend AI model configurability, and add sticky save bar & search`
- **Base**: `origin/main` (`7c9abed08`)
- **Branch**: `origin/enhance_aips_settings_page` (previous pushed HEAD: `8b15d3b4`)
- **State**: Milestones 1–4 implemented all 15 `SPEC.md` findings (`F1`–`F15`) in code; Milestone 5 wrote/updated tests; Gate 2 reviews completed and surfaced **4 remaining bugs** to fix before running PHPUnit and merging.
- **Note**: PHPUnit (`make test-session`) has **not** yet been run after the Milestone 1–5 edits.

---

## 1. Remaining Work Needed

> **UPDATE (latest commit):** R1–R4 below are already implemented in code (`route_cache_safe` accepts `get_embedding_connector_ids()`, cache key includes `$provider_id`, `get_model_for_connector()` and `ajax_refresh_ai_models()` sanitize connector IDs, `'sending'` l10n key exists). Stale `Test_AIPS_Config` cache-driver default fixed (`'auto'`).
>
> **Still open — PHPUnit failures seen in a targeted run (NOT yet root-caused; run was stopped by user, tests were NOT re-run after fixes):**
> - `Test_AIPS_Embeddings_Service_Dimensions`: `test_empty_model_setting_still_sends_the_active_model` (undefined `model` key), `test_negative_dimensions_share_the_default_size_cache_entry` (2 calls vs 1), `test_wp_ai_client_failover_off_resolves_primary_model_and_caches_deterministically` (got `google:default, openai:default`, expected `connector-default`).
> - `Test_AIPS_Settings_Ajax::test_ajax_export_and_import_settings_exclude_secrets` (line 341: `'both'` is not false).
> - `Test_AIPS_Notification_Digest::test_should_intercept_for_digest` and `Test_AIPS_Content_Indexer_Service` (11 tests, `embeddings_disabled`) failed even in isolation — suspect stale `wp_tests` DB state; re-run with `make test-session ARGS="--fresh ..."` first.
> - `Test_AIPS_Settings_Form_Renderer` (3 tests, `selected='selected'` vs `selected`) — renderer and tests are identical to `origin/main`; likely pre-existing/env-related.

### R1. [High] `S3-F1` — Embedding caching disabled on WordPress 7.2+ native embeddings (`wp_ai_client_embedding()`)
- **Files**:
  - `ai-post-scheduler/includes/class-aips-embeddings-service.php` (lines `304–315`)
  - `ai-post-scheduler/includes/providers/class-aips-wp-ai-client-provider.php` (lines `1308–1324`, `1454–1462`)
- **Problem**: `generate_embedding()` gates both `$this->embedding_cache` and the 7-day transient cache (`aips_raw_emb_*`) on `$wp_provider->supports_native_embeddings()`, which only inspects `wp_ai_client_prompt('')` for `generate_embedding()`. On WP 7.2+ (`wp_ai_client_embedding()`), `supports_native_embeddings()` returns `false`, disabling all embedding caching.
- **Fix**: Keep `supports_native_embeddings()` unchanged (preserves existing test), and in `AIPS_Embeddings_Service::generate_embedding()` use:
  ```php
  $has_native_embeddings = $wp_provider
  	&& $wp_provider->is_available()
  	&& ( ! empty( $wp_provider->get_embedding_connector_ids() ) || $wp_provider->supports_native_embeddings() );
  $route_cache_safe = ( ! $is_wp_ai_client || $has_native_embeddings )
  	&& ( '' === $route_signature || $state['single_route'] );
  ```

### R2. [Medium] `Shard1-#1 / S2-2 / S3-F2 / C4` — Connector ID `sanitize_key()` mismatch across PHP & JS
- **Files**:
  - `ai-post-scheduler/includes/class-aips-settings-ajax.php` (lines `412–421`, `ajax_refresh_ai_models`)
  - `ai-post-scheduler/assets/js/admin-settings.js` (lines `1398`, `1410–1412`, `onRefreshAiModels`)
  - `ai-post-scheduler/includes/providers/class-aips-wp-ai-client-provider.php` (lines `1720–1724`, `get_model_for_connector`)
- **Problem**: `sanitize_wp_ai_connector_models()` and `render_connector_model_settings()` normalize connector IDs via `sanitize_key()`, emitting `data-connector-id="<sanitized_id>"`. However:
  1. `ajax_refresh_ai_models()` returns `connectorGroups[$type]` keyed by raw `$connector_id`.
  2. `onRefreshAiModels()` looks up `typeGroups[connectorId]` only by the sanitized attribute.
  3. `get_model_for_connector()` reads `$models[$connector_id][$type]` without falling back to `$models[sanitize_key($connector_id)][$type]`.
- **Fix**:
  - Key `connectorGroups[$type]` by `sanitize_key((string) $connector_id)` in `ajax_refresh_ai_models()`.
  - In `get_model_for_connector()`, fall back to `$models[sanitize_key($connector_id)][$type]` when non-empty.
  - Optionally in `onRefreshAiModels()`, fall back to matching sanitized key in `typeGroups`.

### R3. [Medium] `C2` — Embedding cache key omits `$provider_id`, colliding across `meow` ↔ `wp_ai_client`
- **File**: `ai-post-scheduler/includes/class-aips-embeddings-service.php`
- **Problem**: Cache key `md5($text . '_' . $cache_model . '_' . $dimensions)` omits `$provider_id` when `$model` is non-empty. Switching `aips_embeddings_provider` between `meow` and `wp_ai_client` for the same model string (e.g. `text-embedding-3-small`) returns stale cached vectors from the previous provider.
- **Fix**: Include `$provider_id` (or route namespace) in the cache key.

### R4. [Low] `Shard1-#2 / S2-1 / C1` — Missing `'sending'` key in `aipsSettingsL10n`
- **Files**:
  - `ai-post-scheduler/includes/class-aips-admin-assets.php` (lines `2374–2411`)
  - `ai-post-scheduler/assets/js/admin-settings.js` (line `950`)
- **Problem**: `onFlushNotificationDigest()` reads `strings.sending || 'Sending...'`, but `'sending'` is omitted from `aipsSettingsL10n`.
- **Fix**: Add `'sending' => __('Sending…', 'ai-post-scheduler'),` to `aipsSettingsL10n` in `enqueue_settings_assets()`.

### R5. Verification & Cleanup
1. Review/finish any interrupted edits in the 9 test files listed in Section 4.
2. Run `php -l` on all modified PHP files.
3. Run `node --test ai-post-scheduler/tests/js/*.test.js` (baseline post-M4 was **68 passed, 0 failed, 29 skipped**).
4. Run targeted PHPUnit in **one** invocation from `ai-post-scheduler/` per `TESTING.md`:
   ```bash
   make test-session ARGS="tests/Test_AIPS_Admin_Page_Context.php tests/Test_AIPS_Admin_Flyout_Navigation.php tests/Test_AIPS_Admin_UI_Primitives.php tests/Test_AIPS_Admin_Menu.php tests/Test_AIPS_Context_Boot.php tests/Test_AIPS_Setting_Definition.php tests/Test_AIPS_Settings_Registry.php tests/Test_AIPS_Settings_Manager.php tests/Test_AIPS_Settings_Form_Renderer.php tests/Test_AIPS_Settings_Ajax.php tests/Test_AIPS_Settings_UI_Cache_Driver.php tests/Test_AIPS_Settings_Global_AI_Disable.php tests/Test_AIPS_Ajax_Registry_Response.php tests/Test_AIPS_Config.php tests/Test_AIPS_Config_Option_Cache.php tests/Test_AIPS_Notification_Digest.php tests/Test_AIPS_Post_Generation_Limiter.php tests/Test_AIPS_Ad_Config_Admin.php tests/Test_AIPS_Cron_Manager.php tests/Test_AIPS_Cron_Registry.php tests/Test_AIPS_WP_AI_Client_Provider.php tests/Test_AIPS_WP_AI_Client_Embeddings.php tests/Test_AIPS_AI_Service.php tests/Test_AIPS_AI_Service_With_Provider.php tests/Test_AIPS_AI_Request_Options_Builder.php tests/Test_AIPS_AI_Provider_Factory.php tests/Test_AIPS_AI_Assistance_Settings.php tests/Test_AIPS_AI_Conversation.php tests/Test_AIPS_Generator_Conversational.php tests/Test_AIPS_Image_Service.php tests/Test_AIPS_Token_Budget.php tests/Test_AIPS_Provider_Availability.php tests/Test_AIPS_Resilience_Capability_Breakers.php tests/Test_AIPS_Embeddings_Model_Catalog.php tests/Test_AIPS_Embeddings_Service_Dimensions.php tests/Test_AIPS_Embeddings_Rate_Limiter.php tests/Test_AIPS_Embeddings_Toggle.php tests/Test_AIPS_Author_Embeddings_Service.php tests/Test_AIPS_Author_Topic_Approval_Policy.php tests/Test_AIPS_Author_Topic_Auto_Approval.php tests/Test_AIPS_Content_Indexer_Controller.php tests/Test_AIPS_Content_Indexer_Service.php tests/Test_AIPS_Related_Posts_Service.php tests/Test_AIPS_Similarity_Evaluator_Topics.php tests/Test_AIPS_Similarity_Evaluator_Clusters.php tests/Test_AIPS_Sources_Fetcher.php tests/Test_AIPS_Cache.php tests/Test_AIPS_Cache_Array_Driver.php tests/Test_AIPS_Cache_Db_Driver.php tests/Test_AIPS_Cache_Wp_Object_Cache_Driver.php tests/Test_AIPS_Cache_Disabled.php tests/Test_AIPS_Cache_Factory.php tests/Test_AIPS_Cacheable_Repository.php tests/Test_AIPS_Repository_Cache_Config.php"
   ```
5. **Delete `HANDOFF.md`** before merging PR #2541 into `main`.

---

## 2. All 15 `SPEC.md` Findings — Status After Milestones 1–4 & Gate 2

| ID | Severity | Area | Status |
| :--- | :--- | :--- | :--- |
| **F1** | Critical | `AIPS_Admin_Page_Context` (restored `get_hub_tabs`, `flyout_groups`, `short_description`, `hub_key`/`section_key`, `HUB_STUDIO`/`HUB_CONTENT`/`HUB_DIAGNOSTICS`, `settings-monetization`, `settings-ai-models`, `'ai-models'`/`'models'` aliases) | **PASS** (Gate 2) |
| **F2** | Critical | `admin-settings.js` (removed `this.onTabSwitch` fatal `TypeError`; scoped click guard to `#aips-settings-tab-nav`) | **PASS** (Gate 2 + JS tests) |
| **F3** | Critical | `admin-settings.js` (`switchToTab(tabId)` for cross-tab search jumps; preserves `.aips-dep-hidden`; syncs `?tab=`) | **PASS** (Gate 2) |
| **F4** | High | `templates/admin/content-intelligence.php` (restored `'Pause Scan'`, `model_mismatch` heading, `aips-stat-active-model`/`dims` IDs) | **PASS** (Gate 2) |
| **F5** | High | Per-connector `data-connector-id`, `ajax_refresh_ai_models` `groups` + `connectorGroups`, `__custom__` dirty marking, `resetTabInputs` model sync | **MINOR GAP** → see **R2** |
| **F6** | High | `wp_ai_client` embeddings active-model helper, failover-aware single-route detection, mismatch banner, multi-connector default probing | **GAP** → see **R1** (cache safe) & **C3** trade-off note |
| **F7** | High | Restored defaults `aips_notif_digest_enabled => true`, `aips_generation_limit_monthly => 3500`; `prepare_options()` keeps `'model'` for non-`wp_ai_client` | **PASS** (Gate 2 + Probe 2 & 6) |
| **F8** | Medium | `templates/admin/settings.php` restored `render_wrap_open()` / `render_wrap_close()` | **PASS** (Gate 2) |
| **F9** | Medium | Tab alias parity across `settings.php`, `AIPS_Admin_Page_Context`, and `admin-settings.js` `normalizeTabId()` | **PASS** (Gate 2 + Probe 3) |
| **F10** | Medium | `ajax_import_settings()` skips tabless internal options & checks `get_settings_errors()` | **PASS** (Gate 2 + Probe 5) |
| **F11** | Medium | Localized JS strings in `aipsSettingsL10n` + tabs indentation in `enqueue_settings_assets()` | **MINOR GAP** → see **R4** (`'sending'`) |
| **F12** | Low | Added responsive/RTL CSS for `.aips-connector-model-settings*` & `.aips-model-selector-wrap` | **PASS** (Gate 2) |
| **F13** | High | `TYPE_BOOL` scalar coercion via `filter_var(..., FILTER_VALIDATE_BOOLEAN)` in `AIPS_Settings_AJAX` | **PASS** (Gate 2 + Probe 5) |
| **F14** | Medium | `resetTabInputs()` syncs `aria-checked`, `.aips-slider-value`, `evaluateDependencies()`, `updateAuthorApprovalFields()` | **PASS** (Gate 2) |
| **F15** | Low | `sanitize_key($connector_id)` in `render_connector_model_settings()` | **PASS** (see **R2** for runtime lookup parity) |

---

## 3. Empirical Probes & Non-Actionable Trade-Off Notes

- **Verified PASS in Gate 2 / Challenger**:
  - `php -l` across all 32 changed PHP files: **0 syntax errors**.
  - `node --check admin-settings.js` & `admin.js`: **0 syntax errors**.
  - `node --test ai-post-scheduler/tests/js/*.test.js`: **68 passed, 0 failed, 29 skipped** (no local `WP_CORE_DIR`).
  - `AIPS_Config::get_default_options()` vs `AIPS_Settings_Registry`: **0 default mismatches**.
  - All 14 `HUB_SETTINGS` tabs, `$tab_aliases`, `normalize_tab_key()`, and `normalizeTabId()` match 1-to-1.
  - All 7 AJAX actions registered in `AIPS_Ajax_Registry::$map` with `verify_request()`.
  - `ajax_import_settings()` rejects `aips_db_version`, skips `aips_openai_api_key`, aborts on validation error.
- **Non-actionable / Trade-off notes**:
  - **C3**: With a single non-OpenAI connector (e.g. `google`) on connector default (`''`), factory default `aips_embeddings_model = 'text-embedding-3-small'` is intentionally honored to preserve `Test_AIPS_Embeddings_Model_Catalog::test_content_intelligence_banner_flags_model_change`.
  - `aips_research_niches` hidden from UI (`TYPE_ARRAY`), `aips_source_*` wiring, `aips_wp_ai_connector_models` omitting `dependencies`, sticky save bar ancestors, `window.location.reload()` after reset/import, synchronous `window.confirm` in `onRailTabClick`.
  - Pre-existing copy: `content-intelligence-clusters.php:115` mentions `Settings → Engine` (alias still routes to `settings-ai`).
  - Minor RTL polish: `.aips-settings-search-icon` / `.aips-settings-search-clear` / `.aips-settings-search-item` (`admin.css:8456–8520`) use physical `left`/`right`.

---

## 4. Files Changed in This Commit

**Source (14 files)**:
- `ai-post-scheduler/assets/css/admin.css`
- `ai-post-scheduler/assets/js/admin-settings.js`
- `ai-post-scheduler/includes/class-aips-admin-assets.php`
- `ai-post-scheduler/includes/class-aips-admin-page-context.php`
- `ai-post-scheduler/includes/class-aips-ai-request-options-builder.php`
- `ai-post-scheduler/includes/class-aips-ai-service.php`
- `ai-post-scheduler/includes/class-aips-content-indexer-controller.php`
- `ai-post-scheduler/includes/class-aips-content-indexer-service.php`
- `ai-post-scheduler/includes/class-aips-embeddings-service.php`
- `ai-post-scheduler/includes/class-aips-settings-ajax.php`
- `ai-post-scheduler/includes/class-aips-settings-registry.php`
- `ai-post-scheduler/includes/providers/class-aips-wp-ai-client-provider.php`
- `ai-post-scheduler/templates/admin/content-intelligence.php`
- `ai-post-scheduler/templates/admin/settings.php`

**Tests (9 files — review for completeness before final push)**:
- `ai-post-scheduler/tests/Test_AIPS_AI_Request_Options_Builder.php`
- `ai-post-scheduler/tests/Test_AIPS_Admin_Page_Context.php`
- `ai-post-scheduler/tests/Test_AIPS_Embeddings_Model_Catalog.php`
- `ai-post-scheduler/tests/Test_AIPS_Embeddings_Service_Dimensions.php`
- `ai-post-scheduler/tests/Test_AIPS_Setting_Definition.php`
- `ai-post-scheduler/tests/Test_AIPS_Settings_Ajax.php`
- `ai-post-scheduler/tests/Test_AIPS_Settings_Registry.php`
- `ai-post-scheduler/tests/Test_AIPS_WP_AI_Client_Embeddings.php`
- `ai-post-scheduler/tests/js/admin-settings.test.js` (new)

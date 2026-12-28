# Template and Schedule Wizard fields

Every input in both wizards and where its value is stored. Use it to follow one
field at a time. `Test_AIPS_Wizard_Field_Persistence.php` saves and clears these
fields through the real controllers.

"Checked" means a non-default value reached the database, loaded back into the
form, and could be changed back, cleared or unchecked.

## Template Wizard

Form: `templates/admin/templates.php`. Save: `aips_save_template` →
`AIPS_Templates_Controller::ajax_save_template()` → `AIPS_Templates::save()` →
`AIPS_Template_Repository`. Table: `aips_templates`, unless noted.

| # | Field | Element | Column | Saved | Notes |
|---|---|---|---|---|---|
| 1 | Name | `#template_name` | `name` | Checked | Required, 255 characters |
| 2 | Description | `#template_description` | `description` | Checked | |
| 3 | Post type | `#template_post_type` | `post_type` | Checked | Set on create only |
| 4 | Title Prompt | `#title_prompt` | `title_prompt` | Checked | `{{topic}}` and `{{title}}` become `{{subject}}` |
| 5 | Subject Prompt | `#subject_prompt` | `subject_prompt` | Checked | Rejected when it uses subject or title variables |
| 6 | Duplicate prevention: enabled | `[data-policy=enabled]` | `subject_policy` (JSON) | Checked | Blank inherits |
| 7 | Duplicate prevention: window | `[data-policy=window]` | `subject_policy` | Checked | 1-500 |
| 8 | Duplicate prevention: attempts | `[data-policy=attempts]` | `subject_policy` | Checked | 1-10 |
| 9 | Duplicate prevention: threshold | `[data-policy=threshold]` | `subject_policy` | Checked | 1-100 |
| 10 | Duplicate prevention: fallback | `[data-policy=fallback]` | `subject_policy` | Checked | `skip`, `draft` or `accept` |
| 11 | Excerpt Prompt | `#excerpt_prompt` | `excerpt_prompt` | Checked | Blank uses the standard excerpt; a voice's excerpt instructions replace it |
| 12 | Generate slug | `#generate_slug` | `generate_slug` | Checked | Checkbox, always posts 1 or 0 |
| 13 | Slug Prompt | `#slug_prompt` | `slug_prompt` | Checked | |
| 14 | Content Prompt | `#prompt_template` | `prompt_template` | Checked | Required |
| 15 | Voice search | `#voice_search` | none | n/a | Filters the Voice list |
| 16 | Voice | `#voice_id` | `voice_id` | Checked | Its title prompt, when set, replaces the Title Prompt |
| 17 | Number of posts | `#post_quantity` | `post_quantity` | Checked | Minimum 1 |
| 18 | Include Sources | `#include_sources` | `include_sources` | Not reviewed | Handled in PR 2583 |
| 19 | Source Groups | `.aips-template-source-group-cb` | `source_group_ids` (JSON) | Not reviewed | Handled in PR 2583 |
| 20 | Inject Affiliate Links | `#affiliate_links_enabled` | `affiliate_links_enabled` | Checked | Checkbox, always posts 1 or 0 |
| 21 | Pinned Affiliate Offer | `#template_affiliate_link_override_id` | `affiliate_link_override_id` | Checked | Shown and used only while affiliate links are on; lists enabled offers |
| 22 | Ad-slot profile | `#template_ad_slot_profile_id` | `ad_slot_profile_id` | Checked | |
| 23 | Generate featured image | `#generate_featured_image` | `generate_featured_image` | Checked | Checkbox, always posts 1 or 0 |
| 24 | Featured image source | `#featured_image_source` | `featured_image_source` | Checked | A source turned off in Settings is replaced by the first allowed one |
| 25 | Image Prompt | `#image_prompt` | `image_prompt` | Checked | Blank uses the post title |
| 26 | Unsplash keywords | `#featured_image_unsplash_keywords` | `featured_image_unsplash_keywords` | Checked | Required for this source on an active template |
| 27 | Media Library images | `#featured_image_media_ids` | `featured_image_media_ids` | Checked | Required for this source on an active template. Stored value only; the media picker was not used |
| 28 | Post image: placement | `.aips-image-placement-select` | `aips_post_images.placement` | Checked | One row per image card |
| 29 | Post image: source | `.aips-image-source-select` | `aips_post_images.source` | Checked | |
| 30 | Post image: prompt | `.aips-image-prompt-textarea` | `aips_post_images.image_prompt` | Checked | |
| 31 | Post image: Unsplash keywords | `.aips-unsplash-keywords-input` | `aips_post_images.unsplash_keywords` | Checked | |
| 32 | Post image: media | `.aips-media-ids-input` | `aips_post_images.media_ids` | Checked | Stored value only |
| 33 | Post status | `#post_status` | `post_status` | Checked | |
| 34 | Categories | `#post_category` | `post_category` (JSON) | Checked | Shown when the post type uses categories, otherwise a note |
| 35 | Tags | `#post_tags` | `post_tags` | Checked | Shown when the post type uses tags, otherwise a note |
| 36 | Author | `#post_author` | `post_author` | Checked | |
| 37 | Template is active | `#is_active` | `is_active` | Checked | Checkbox; Save Draft always stores 0 |

### Third-party integrations panel

Saved by its own **Save Field Mappings** button (`aips_save_field_mappings`),
not by Save Template. Table: `aips_integration_field_mappings`. Checked with the
WordPress Custom Fields integration only, not ACF.

| # | Field | Element | Column | Saved |
|---|---|---|---|---|
| 38 | Integration | `#aips-integration-select` | `integration_id` | Checked |
| 39 | Field Group | `#aips-integration-group-select` | `source_key` | Checked |
| 40 | Standard / advanced fields | `aips-integration-field-visibility` | none | n/a, filters the list |
| 41 | Field, or custom key | `.aips-integration-field-key-select`, `.aips-integration-custom-field-key-input` | `field_key`, `field_label` | Custom key checked |
| 42 | Field type | `.aips-integration-custom-field-shape-select` | `field_type` | Checked |
| 43 | Generate? | `.aips-integration-field-enabled` | `is_active` | Checked |
| 44 | Generation Instructions | `.aips-integration-field-prompt` | `custom_prompt` | Checked |

## Schedule Wizard

Form: `templates/admin/schedule.php`. Save: `aips_save_schedule` →
`AIPS_Schedule_Controller::ajax_save_schedule()` →
`AIPS_Scheduler::save_schedule()` → `AIPS_Schedule_Repository`. Table:
`aips_schedule`.

| # | Field | Element | Column | Saved | Notes |
|---|---|---|---|---|---|
| 1 | Title | `#schedule_title` | `title` | Checked | |
| 2 | Campaign | `#schedule_campaign` | `campaign_id` | Checked | None detaches it. The campaign's defaults replace the template's and its directives join the prompts. Paused and archived campaigns are labelled; a schedule in one does not run until the campaign is resumed, except with Run Now |
| 3 | Template | `#schedule_template` | `template_id` | Checked | Required |
| 4 | Cadence tab | `.aips-cadence-tab` | `frequency` | Checked | All six tabs |
| 5 | Day of week | `.aips-schedule-day-btn` | `frequency` | Checked | Stored as `every_monday` and so on |
| 6 | Hourly interval | `.aips-hourly-step-btn` | `frequency` | Checked | |
| 7 | Day of month | `.aips-monthly-day-btn` | `frequency`, `next_run` | Checked | 15th and last day |
| 8 | One-time date | `#schedule_builder_date` | `next_run` | Checked | A new date must be in the future |
| 9 | Custom recurrence | `#schedule_builder_advanced_frequency` | `frequency` | Checked | |
| 9a | Start Date (Advanced tab) | `#schedule_builder_start_date` | `next_run` | Tests written | Kept when only the time changes |
| 10 | Time of day | `#schedule_builder_time` | `next_run` | Checked | Site time, stored as UTC |
| 11 | Subject | `#schedule_topic` | `topic` | Checked | `<` is stored as `&lt;` and codes like `%20` are removed |
| 12 | Duplicate prevention: enabled | `[data-policy=enabled]` | `schedule_subject_policy` (JSON) | Checked | Blank inherits |
| 13 | Duplicate prevention: window | `[data-policy=window]` | `schedule_subject_policy` | Checked | 1-500 |
| 14 | Duplicate prevention: attempts | `[data-policy=attempts]` | `schedule_subject_policy` | Checked | 1-10 |
| 15 | Duplicate prevention: threshold | `[data-policy=threshold]` | `schedule_subject_policy` | Checked | 1-100 |
| 16 | Duplicate prevention: fallback | `[data-policy=fallback]` | `schedule_subject_policy` | Checked | |
| 17 | Article Structure | `#article_structure_id` | `article_structure_id` | Checked | Choosing one clears a structure rotation, and the reverse |
| 18 | Rotation Pattern | `#rotation_pattern` | `rotation_pattern` | Checked | Campaign patterns need a campaign. A structure rotation moves on with every post and beats the campaign's default structure |
| 19 | Ad-slot profile | `#schedule_ad_slot_profile_id` | `ad_slot_profile_id` | Checked | |
| 20 | Schedule is active | `#schedule_is_active` | `is_active` | Checked | Checkbox, always posts 1 or 0 |
| 21 | Run Now after saving | `#schedule_run_now_after_save` | none | n/a | One-time action, not a setting. Replaces the next scheduled run |

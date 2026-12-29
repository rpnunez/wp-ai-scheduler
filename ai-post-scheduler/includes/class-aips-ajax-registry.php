<?php
/**
 * AJAX Registry
 *
 * Centralized registry mapping AJAX action names to their controller classes.
 * Provides a single source of truth for all AJAX routing in the plugin.
 *
 * @package AI_Post_Scheduler
 * @since 2.4.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Ajax_Registry
 *
 * Static registry mapping ~100+ AJAX action names to controller class names.
 * Used by the AJAX router to resolve which controller handles a given action.
 */
class AIPS_Ajax_Registry {

	/**
	 * Map of AJAX action names to controller class names.
	 *
	 * Format: 'action_name' => Controller_Class::class
	 *
	 * @var array<string, string>
	 */
	private static $map = array(
		// Templates Controller
		'aips_save_template'              => 'AIPS_Templates_Controller',
		'aips_delete_template'            => 'AIPS_Templates_Controller',
		'aips_get_template'               => 'AIPS_Templates_Controller',
		'aips_test_template'              => 'AIPS_Templates_Controller',
		'aips_clone_template'             => 'AIPS_Templates_Controller',
		'aips_preview_template_prompts'   => 'AIPS_Templates_Controller',

		// Schedule Controller
		'aips_save_schedule'              => 'AIPS_Schedule_Controller',
		'aips_delete_schedule'            => 'AIPS_Schedule_Controller',
		'aips_toggle_schedule'            => 'AIPS_Schedule_Controller',
		'aips_run_now'                    => 'AIPS_Schedule_Controller',
		'aips_bulk_delete_schedules'      => 'AIPS_Schedule_Controller',
		'aips_bulk_toggle_schedules'      => 'AIPS_Schedule_Controller',
		'aips_bulk_run_now_schedules'     => 'AIPS_Schedule_Controller',
		'aips_get_schedules_post_count'   => 'AIPS_Schedule_Controller',
		'aips_get_schedule_history'       => 'AIPS_Schedule_Controller',
		'aips_unified_run_now'            => 'AIPS_Schedule_Controller',
		'aips_unified_toggle'             => 'AIPS_Schedule_Controller',
		'aips_unified_bulk_toggle'        => 'AIPS_Schedule_Controller',
		'aips_unified_bulk_run_now'       => 'AIPS_Schedule_Controller',
		'aips_unified_bulk_delete'        => 'AIPS_Schedule_Controller',
		'aips_get_unified_schedule_history' => 'AIPS_Schedule_Controller',
		'aips_get_schedule_details'       => 'AIPS_Schedule_Controller',
		'aips_get_schedule_status_read_model' => 'AIPS_Schedule_Controller',
		'aips_reset_schedule_circuit'     => 'AIPS_Schedule_Controller',
		'aips_resume_schedule_batch'      => 'AIPS_Schedule_Controller',
		'aips_catchup_preview'            => 'AIPS_Schedule_Controller',
		'aips_catchup_run'                => 'AIPS_Schedule_Controller',
		'aips_catchup_skip'               => 'AIPS_Schedule_Controller',

		// Admin Campaign Wizard
		'aips_campaign_wizard_save_draft'    => 'AIPS_Campaigns_Controller',
		'aips_campaign_wizard_validate_step' => 'AIPS_Campaigns_Controller',
		'aips_campaign_wizard_finalize'      => 'AIPS_Campaigns_Controller',
		'aips_campaign_wizard_ai_generate'   => 'AIPS_Campaigns_Controller',

		// Campaigns Controller
		'aips_get_campaigns'                     => 'AIPS_Campaigns_Controller',
		'aips_get_campaign_metrics'              => 'AIPS_Campaigns_Controller',
		'aips_toggle_campaign'                   => 'AIPS_Campaigns_Controller',
		'aips_duplicate_campaign'                => 'AIPS_Campaigns_Controller',
		'aips_archive_campaign'                  => 'AIPS_Campaigns_Controller',
		'aips_restore_campaign'                  => 'AIPS_Campaigns_Controller',
		'aips_delete_campaign'                   => 'AIPS_Campaigns_Controller',
		'aips_quick_create_campaign'             => 'AIPS_Campaigns_Controller',
		'aips_link_campaign_template'            => 'AIPS_Campaigns_Controller',
		'aips_unlink_campaign_template'          => 'AIPS_Campaigns_Controller',
		'aips_update_campaign_template_overrides' => 'AIPS_Campaigns_Controller',
		'aips_run_campaign_all_templates'        => 'AIPS_Campaigns_Controller',

		// Author Topics Controller
		'aips_approve_topic'              => 'AIPS_Author_Topics_Controller',
		'aips_reject_topic'               => 'AIPS_Author_Topics_Controller',
		'aips_edit_topic'                 => 'AIPS_Author_Topics_Controller',
		'aips_delete_topic'               => 'AIPS_Author_Topics_Controller',
		'aips_generate_post_from_topic'   => 'AIPS_Author_Topics_Controller',
		'aips_get_topic_logs'             => 'AIPS_Author_Topics_Controller',
		'aips_get_topic_feedback'         => 'AIPS_Author_Topics_Controller',
		'aips_bulk_approve_topics'        => 'AIPS_Author_Topics_Controller',
		'aips_bulk_reject_topics'         => 'AIPS_Author_Topics_Controller',
		'aips_bulk_delete_topics'         => 'AIPS_Author_Topics_Controller',
		'aips_bulk_generate_topics'       => 'AIPS_Author_Topics_Controller',
		'aips_bulk_delete_feedback'       => 'AIPS_Author_Topics_Controller',
		'aips_regenerate_post'            => 'AIPS_Post_Review',
		'aips_delete_generated_post'      => 'AIPS_Author_Topics_Controller',
		'aips_get_similar_topics'         => 'AIPS_Author_Topics_Controller',
		'aips_suggest_related_topics'     => 'AIPS_Author_Topics_Controller',
		'aips_compute_topic_embeddings'   => 'AIPS_Author_Topics_Controller',
		'aips_get_generation_queue'       => 'AIPS_Author_Topics_Controller',
		'aips_bulk_generate_from_queue'   => 'AIPS_Author_Topics_Controller',
		'aips_get_bulk_generate_estimate' => 'AIPS_Author_Topics_Controller',
		'aips_save_author_topic'          => 'AIPS_Author_Topics_Controller',

		// Authors Controller
		'aips_save_author'                => 'AIPS_Authors_Controller',
		'aips_delete_author'              => 'AIPS_Authors_Controller',
		'aips_get_author'                 => 'AIPS_Authors_Controller',
		'aips_get_author_topics'          => 'AIPS_Authors_Controller',
		'aips_get_author_posts'           => 'AIPS_Authors_Controller',
		'aips_get_author_feedback'        => 'AIPS_Authors_Controller',
		'aips_generate_topics_now'        => 'AIPS_Authors_Controller',
		'aips_get_topic_posts'            => 'AIPS_Authors_Controller',
		'aips_suggest_authors'            => 'AIPS_Authors_Controller',

		// Post Slices Controller
		'aips_get_post_slices'            => 'AIPS_Post_Slices_Controller',
		'aips_get_post_slice'             => 'AIPS_Post_Slices_Controller',
		'aips_save_post_slice'            => 'AIPS_Post_Slices_Controller',
		'aips_delete_post_slice'          => 'AIPS_Post_Slices_Controller',
		'aips_toggle_post_slice_active'   => 'AIPS_Post_Slices_Controller',
		'aips_bulk_toggle_post_slices'    => 'AIPS_Post_Slices_Controller',
		'aips_bulk_delete_post_slices'    => 'AIPS_Post_Slices_Controller',

		// AI Edit Controller
		'aips_get_post_components'        => 'AIPS_AI_Edit_Controller',
		'aips_regenerate_component'       => 'AIPS_AI_Edit_Controller',
		'aips_regenerate_all_components'  => 'AIPS_AI_Edit_Controller',
		'aips_save_post_components'       => 'AIPS_AI_Edit_Controller',
		'aips_get_component_revisions'    => 'AIPS_AI_Edit_Controller',
		'aips_restore_component_revision' => 'AIPS_AI_Edit_Controller',
		'aips_reset_component_overrides'  => 'AIPS_AI_Edit_Controller',
		'aips_universal_ai_edit'          => 'AIPS_AI_Edit_Controller',
		'aips_get_editable_components'    => 'AIPS_AI_Edit_Controller',

		// Editor Controller (Gutenberg & Classic Editor)
		'aips_editor_apply_directive'              => 'AIPS_Editor_Controller',
		'aips_editor_weave_internal_links'         => 'AIPS_Editor_Controller',
		'aips_editor_generate_component_variants'  => 'AIPS_Editor_Controller',

		// Generated Posts Controller
		'aips_get_post_session'           => 'AIPS_Generated_Posts_Controller',
		'aips_get_session_json'           => 'AIPS_Generated_Posts_Controller',
		'aips_download_session_json'      => 'AIPS_Generated_Posts_Controller',
		'aips_repair_partial_post'        => 'AIPS_Generated_Posts_Controller',
		'aips_repair_partial_posts_bulk'  => 'AIPS_Generated_Posts_Controller',

		// Structures Controller
		'aips_get_structures'             => 'AIPS_Structures_Controller',
		'aips_get_structure'              => 'AIPS_Structures_Controller',
		'aips_save_structure'             => 'AIPS_Structures_Controller',
		'aips_delete_structure'           => 'AIPS_Structures_Controller',
		'aips_toggle_structure_active'    => 'AIPS_Structures_Controller',

		// Prompt Sections Controller
		'aips_get_prompt_sections'        => 'AIPS_Prompt_Sections_Controller',
		'aips_get_prompt_section'         => 'AIPS_Prompt_Sections_Controller',
		'aips_save_prompt_section'        => 'AIPS_Prompt_Sections_Controller',
		'aips_delete_prompt_section'      => 'AIPS_Prompt_Sections_Controller',
		'aips_toggle_prompt_section_active' => 'AIPS_Prompt_Sections_Controller',

		// Research Controller
		'aips_research_topics'            => 'AIPS_Research_Controller',
		'aips_get_trending_topics'        => 'AIPS_Research_Controller',
		'aips_delete_trending_topic'      => 'AIPS_Research_Controller',
		'aips_delete_trending_topic_bulk' => 'AIPS_Research_Controller',
		'aips_schedule_trending_topics'   => 'AIPS_Research_Controller',
		'aips_generate_trending_topics_bulk' => 'AIPS_Research_Controller',
		'aips_get_trending_topic_posts'   => 'AIPS_Research_Controller',
		'aips_perform_gap_analysis'       => 'AIPS_Research_Controller',
		'aips_generate_topics_from_gap'   => 'AIPS_Research_Controller',

		// Content Auditor Controller
		'aips_auditor_scan_step'          => 'AIPS_Content_Auditor_Controller',
		'aips_auditor_graph_step'         => 'AIPS_Content_Auditor_Controller',
		'aips_auditor_analyze_step'       => 'AIPS_Content_Auditor_Controller',
		'aips_auditor_synthesize_step'    => 'AIPS_Content_Auditor_Controller',
		'aips_auditor_get_latest'         => 'AIPS_Content_Auditor_Controller',
		'aips_auditor_get_history'        => 'AIPS_Content_Auditor_Controller',
		'aips_auditor_get_audit'          => 'AIPS_Content_Auditor_Controller',
		'aips_auditor_delete_audit'       => 'AIPS_Content_Auditor_Controller',

		// History
		'aips_bulk_delete_history'        => 'AIPS_History_Controller',
		'aips_clear_history'              => 'AIPS_History_Controller',
		'aips_export_history'             => 'AIPS_History_Controller',
		'aips_get_history_details'        => 'AIPS_History_Controller',
		'aips_get_history_logs'           => 'AIPS_History_Controller',
		'aips_get_history_modal_html'     => 'AIPS_History_Controller',
		'aips_load_history_group' => 'AIPS_History_Controller',
		'aips_reload_history'             => 'AIPS_History_Controller',
		'aips_retry_generation'           => 'AIPS_History_Controller',

		// Voices
		'aips_save_voice'                 => 'AIPS_Voices',
		'aips_delete_voice'               => 'AIPS_Voices',
		'aips_get_voice'                  => 'AIPS_Voices',
		'aips_search_voices'              => 'AIPS_Voices',

		// Seeder Admin
		'aips_process_seeder'             => 'AIPS_Seeder_Admin',

		// DB Manager
		'aips_repair_db'                  => 'AIPS_DB_Manager',
		'aips_fix_datetime_values'        => 'AIPS_DB_Manager',
		'aips_reinstall_db'               => 'AIPS_DB_Manager',
		'aips_wipe_db'                    => 'AIPS_DB_Manager',
		'aips_flush_cron_events'          => 'AIPS_DB_Manager',

		// Post Review
		'aips_get_draft_posts'            => 'AIPS_Post_Review',
		'aips_publish_post'               => 'AIPS_Post_Review',
		'aips_bulk_publish_posts'         => 'AIPS_Post_Review',
		'aips_bulk_delete_draft_posts'    => 'AIPS_Post_Review',
		'aips_bulk_regenerate_posts'      => 'AIPS_Post_Review',
		'aips_get_post_preview'           => 'AIPS_Post_Review',
		'aips_delete_draft_post'          => 'AIPS_Post_Review',

		// Admin Bar
		'aips_mark_notification_read'     => 'AIPS_Admin_Bar',
		'aips_mark_all_notifications_read' => 'AIPS_Admin_Bar',

		// Planner
		'aips_generate_topics'            => 'AIPS_Planner',
		'aips_bulk_schedule'              => 'AIPS_Planner',
		'aips_bulk_generate_now'          => 'AIPS_Planner',

		// Taxonomy Controller
		'aips_get_taxonomy_items'         => 'AIPS_Taxonomy_Controller',
		'aips_generate_taxonomy'          => 'AIPS_Taxonomy_Controller',
		'aips_approve_taxonomy'           => 'AIPS_Taxonomy_Controller',
		'aips_reject_taxonomy'            => 'AIPS_Taxonomy_Controller',
		'aips_delete_taxonomy'            => 'AIPS_Taxonomy_Controller',
		'aips_bulk_approve_taxonomy'      => 'AIPS_Taxonomy_Controller',
		'aips_bulk_reject_taxonomy'       => 'AIPS_Taxonomy_Controller',
		'aips_bulk_delete_taxonomy'       => 'AIPS_Taxonomy_Controller',
		'aips_bulk_create_taxonomy_terms' => 'AIPS_Taxonomy_Controller',
		'aips_create_taxonomy_term'       => 'AIPS_Taxonomy_Controller',
		'aips_search_posts'               => 'AIPS_Taxonomy_Controller',

		// Settings Ajax
		'aips_save_settings'              => 'AIPS_Settings_AJAX',
		'aips_test_connection'            => 'AIPS_Settings_AJAX',
		'aips_flush_notification_digest'  => 'AIPS_Settings_AJAX',
		'aips_reset_settings_tab'         => 'AIPS_Settings_AJAX',
		'aips_export_settings'            => 'AIPS_Settings_AJAX',
		'aips_import_settings'            => 'AIPS_Settings_AJAX',
		'aips_refresh_ai_models'          => 'AIPS_Settings_AJAX',

		// Sources Controller
		'aips_get_sources'                => 'AIPS_Sources_Controller',
		'aips_save_source'                => 'AIPS_Sources_Controller',
		'aips_delete_source'              => 'AIPS_Sources_Controller',
		'aips_toggle_source_active'       => 'AIPS_Sources_Controller',
		'aips_fetch_source_now'           => 'AIPS_Sources_Controller',
		'aips_get_source_data'            => 'AIPS_Sources_Controller',
		'aips_save_source_data'            => 'AIPS_Sources_Controller',
		'aips_delete_source_data'          => 'AIPS_Sources_Controller',
		'aips_get_source_groups'          => 'AIPS_Sources_Controller',
		'aips_save_source_group'          => 'AIPS_Sources_Controller',
		'aips_delete_source_group'        => 'AIPS_Sources_Controller',
		'aips_research_from_sources'      => 'AIPS_Research_Controller',

		// Onboarding Wizard
		'aips_onboarding_save_strategy'   => 'AIPS_Onboarding_Wizard',
		'aips_onboarding_create_author'   => 'AIPS_Onboarding_Wizard',
		'aips_onboarding_create_template' => 'AIPS_Onboarding_Wizard',
		'aips_onboarding_generate_topics' => 'AIPS_Onboarding_Wizard',
		'aips_onboarding_generate_post'   => 'AIPS_Onboarding_Wizard',
		'aips_onboarding_reset'           => 'AIPS_Onboarding_Wizard',
		'aips_onboarding_complete'        => 'AIPS_Onboarding_Wizard',
		'aips_onboarding_skip'            => 'AIPS_Onboarding_Wizard',

		// Dev Tools
		'aips_generate_scaffold'          => 'AIPS_Dev_Tools',

		// Diagnostics Controller
		'aips_get_ai_errors'              => 'AIPS_Diagnostics_Controller',
		'aips_get_ai_error_details'       => 'AIPS_Diagnostics_Controller',
		'aips_get_ai_error_summary'       => 'AIPS_Diagnostics_Controller',
		'aips_export_ai_errors'           => 'AIPS_Diagnostics_Controller',
		'aips_get_log_files'              => 'AIPS_Diagnostics_Controller',
		'aips_get_log_content'            => 'AIPS_Diagnostics_Controller',
		'aips_clear_log'                  => 'AIPS_Diagnostics_Controller',
		'aips_download_log'               => 'AIPS_Diagnostics_Controller',

		// System Status
		'aips_reset_circuit_breaker'      => 'AIPS_System_Status_Controller',
		'aips_status_reschedule_missed_cron' => 'AIPS_System_Status_Controller',
		'aips_status_retry_failed_slices' => 'AIPS_System_Status_Controller',
		'aips_status_repair_campaign_data' => 'AIPS_System_Status_Controller',
		'aips_status_clear_partial_generations' => 'AIPS_System_Status_Controller',
		'aips_status_cleanup_stale_jobs_cache' => 'AIPS_System_Status_Controller',
		'aips_rebuild_caches'            => 'AIPS_System_Status_Controller',
		'aips_status_refresh_system'     => 'AIPS_System_Status_Controller',
		'aips_status_clear_embeddings_cache' => 'AIPS_System_Status_Controller',
		'aips_status_cleanup_notifications' => 'AIPS_System_Status_Controller',
		'aips_status_reset_resilience'   => 'AIPS_System_Status_Controller',
		'aips_status_repair_datetime'    => 'AIPS_System_Status_Controller',
		'aips_status_prune_history_logs' => 'AIPS_System_Status_Controller',
		'aips_status_prune_ai_errors'    => 'AIPS_System_Status_Controller',
		'aips_status_clean_orphaned_embeddings' => 'AIPS_System_Status_Controller',
		'aips_status_optimize_table'     => 'AIPS_System_Status_Controller',
		'aips_status_get_tables'         => 'AIPS_System_Status_Controller',
		'aips_status_clean_stress_test_data' => 'AIPS_System_Status_Controller',

		// Internal Links Controller
		'aips_internal_links_get_suggestions'        => 'AIPS_Internal_Links_Controller',
		'aips_internal_links_generate_suggestions'   => 'AIPS_Internal_Links_Controller',
		'aips_internal_links_update_status'          => 'AIPS_Internal_Links_Controller',
		'aips_internal_links_update_anchor'          => 'AIPS_Internal_Links_Controller',
		'aips_internal_links_delete'                 => 'AIPS_Internal_Links_Controller',
		'aips_internal_links_bulk_action'            => 'AIPS_Internal_Links_Controller',
		'aips_internal_links_start_indexing'         => 'AIPS_Internal_Links_Controller',
		'aips_internal_links_get_status'             => 'AIPS_Internal_Links_Controller',
		'aips_internal_links_reindex_post'           => 'AIPS_Internal_Links_Controller',
		'aips_internal_links_clear_index'            => 'AIPS_Internal_Links_Controller',
		'aips_internal_links_get_post_for_insertion' => 'AIPS_Internal_Links_Controller',
		'aips_internal_links_find_insert_locations'  => 'AIPS_Internal_Links_Controller',
		'aips_internal_links_apply_insertion'        => 'AIPS_Internal_Links_Controller',
		'aips_internal_links_apply_bulk_insertions'  => 'AIPS_Internal_Links_Controller',

		// Post Insights Controller
		'aips_get_post_ai_insights'                  => 'AIPS_Post_Insights_Controller',
		'aips_reindex_single_post'                   => 'AIPS_Post_Insights_Controller',
		'aips_toggle_single_pillar'                  => 'AIPS_Post_Insights_Controller',

		// Link Report Controller
		'aips_link_report_get'             => 'AIPS_Link_Report_Controller',
		'aips_link_report_get_post_links'  => 'AIPS_Link_Report_Controller',
		'aips_link_report_start_backfill'  => 'AIPS_Link_Report_Controller',
		'aips_link_report_backfill_status' => 'AIPS_Link_Report_Controller',
		'aips_link_report_pause_backfill'  => 'AIPS_Link_Report_Controller',
		'aips_link_report_resume_backfill' => 'AIPS_Link_Report_Controller',
		'aips_link_report_cancel_backfill' => 'AIPS_Link_Report_Controller',
		'aips_link_report_suggest'            => 'AIPS_Link_Report_Controller',
		'aips_link_report_get_suggestions'    => 'AIPS_Link_Report_Controller',
		'aips_link_report_apply_suggestion'   => 'AIPS_Link_Report_Controller',
		'aips_link_report_revert_suggestion'  => 'AIPS_Link_Report_Controller',
		'aips_link_report_dismiss_suggestion' => 'AIPS_Link_Report_Controller',
		'aips_link_report_get_post_panel'     => 'AIPS_Link_Report_Controller',
		'aips_autolink_start'                 => 'AIPS_Link_Report_Controller',
		'aips_autolink_status'                => 'AIPS_Link_Report_Controller',
		'aips_autolink_pause'                 => 'AIPS_Link_Report_Controller',
		'aips_autolink_resume'                => 'AIPS_Link_Report_Controller',
		'aips_autolink_cancel'                => 'AIPS_Link_Report_Controller',
		'aips_autolink_undo_run'              => 'AIPS_Link_Report_Controller',

		// Broken Links Controller
		'aips_broken_links_get'          => 'AIPS_Broken_Links_Controller',
		'aips_broken_links_fix'          => 'AIPS_Broken_Links_Controller',
		'aips_broken_links_undo_fix'     => 'AIPS_Broken_Links_Controller',
		'aips_broken_links_search_posts' => 'AIPS_Broken_Links_Controller',

		// Google Search Console Controller
		'aips_gsc_test'       => 'AIPS_GSC_Controller',
		'aips_gsc_sync'       => 'AIPS_GSC_Controller',
		'aips_gsc_disconnect' => 'AIPS_GSC_Controller',

		// Background Processes Controller
		'aips_bg_list'      => 'AIPS_Background_Processes_Controller',
		'aips_bg_estimate'  => 'AIPS_Background_Processes_Controller',
		'aips_bg_start'     => 'AIPS_Background_Processes_Controller',
		'aips_bg_pause'     => 'AIPS_Background_Processes_Controller',
		'aips_bg_resume'    => 'AIPS_Background_Processes_Controller',
		'aips_bg_cancel'    => 'AIPS_Background_Processes_Controller',
		'aips_bg_pause_all' => 'AIPS_Background_Processes_Controller',

		// Background Jobs Controller (Jobs panel on Diagnostics → Background Processes)
		'aips_jobs_query'  => 'AIPS_Background_Jobs_Controller',
		'aips_jobs_get'    => 'AIPS_Background_Jobs_Controller',
		'aips_jobs_pause'  => 'AIPS_Background_Jobs_Controller',
		'aips_jobs_resume' => 'AIPS_Background_Jobs_Controller',
		'aips_jobs_cancel' => 'AIPS_Background_Jobs_Controller',
		'aips_jobs_retry'  => 'AIPS_Background_Jobs_Controller',

		// Redirects Controller
		'aips_redirects_list'         => 'AIPS_Redirects_Controller',
		'aips_redirects_create'       => 'AIPS_Redirects_Controller',
		'aips_redirects_toggle'       => 'AIPS_Redirects_Controller',
		'aips_redirects_delete'       => 'AIPS_Redirects_Controller',
		'aips_redirects_set_provider' => 'AIPS_Redirects_Controller',

		// Consolidation (Cannibalization Shield)
		'aips_consolidation_preview'  => 'AIPS_Consolidation_Controller',
		'aips_consolidation_merge'    => 'AIPS_Consolidation_Controller',
		'aips_consolidation_run'      => 'AIPS_Consolidation_Controller',
		'aips_consolidation_undo'     => 'AIPS_Consolidation_Controller',
		'aips_consolidation_history'  => 'AIPS_Consolidation_Controller',
		'aips_duplicate_groups'       => 'AIPS_Consolidation_Controller',
		'aips_duplicate_dismiss'      => 'AIPS_Consolidation_Controller',
		'aips_duplicate_reset_dismissed' => 'AIPS_Consolidation_Controller',

		// Silos (Content hub)
		'aips_silos_overview'         => 'AIPS_Silos_Controller',
		'aips_silos_confirm_pillar'   => 'AIPS_Silos_Controller',
		'aips_silos_fix'              => 'AIPS_Silos_Controller',
		'aips_silos_refresh'          => 'AIPS_Silos_Controller',

		// Keyword Link Rules Controller
		'aips_link_rules_list'   => 'AIPS_Link_Rules_Controller',
		'aips_link_rules_save'   => 'AIPS_Link_Rules_Controller',
		'aips_link_rules_toggle' => 'AIPS_Link_Rules_Controller',
		'aips_link_rules_delete' => 'AIPS_Link_Rules_Controller',

		// AI Assistance Controller
		'aips_ai_field_assist'          => 'AIPS_AI_Assistance_Controller',
		'aips_get_field_assist_history' => 'AIPS_AI_Assistance_Controller',
		'aips_delete_field_assist_history' => 'AIPS_AI_Assistance_Controller',
		'aips_clear_field_assist_history' => 'AIPS_AI_Assistance_Controller',

		// Stress Test Controller
		'aips_stress_test_run'                 => 'AIPS_Stress_Test_Controller',
		'aips_stress_test_status'              => 'AIPS_Stress_Test_Controller',
		'aips_stress_test_save_run'            => 'AIPS_Stress_Test_Controller',
		'aips_stress_test_get_history'         => 'AIPS_Stress_Test_Controller',
		'aips_stress_test_get_run'             => 'AIPS_Stress_Test_Controller',
		'aips_stress_test_diff_runs'           => 'AIPS_Stress_Test_Controller',

		// Dashboard Controller
		'aips_get_dashboard_data'              => 'AIPS_Dashboard_Controller',

		// Integrations Controller
		'aips_get_available_integrations'      => 'AIPS_Integrations_Controller',
		'aips_get_integration_schema'          => 'AIPS_Integrations_Controller',
		'aips_get_field_mappings'              => 'AIPS_Integrations_Controller',
		'aips_save_field_mappings'             => 'AIPS_Integrations_Controller',
		'aips_delete_field_mapping'            => 'AIPS_Integrations_Controller',
		// Affiliate Links Controller
		'aips_affiliate_links_list'                 => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_links_get'                  => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_links_create'               => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_links_update'               => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_links_delete'               => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_links_toggle'               => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_links_inject_post'          => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_links_count_affected_posts' => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_suggestions_list'           => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_suggestions_apply'          => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_suggestions_reject'         => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_suggestions_bulk'           => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_scan_start'                 => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_url_replace_start'          => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_offer_posts'                => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_orphans_scan'               => 'AIPS_Affiliate_Links_Controller',
		'aips_affiliate_replace_offer'              => 'AIPS_Affiliate_Links_Controller',
		// Ad Configuration System
		'aips_ad_profiles_list'                     => 'AIPS_Ad_Config_Controller',
		'aips_ad_profile_save'                      => 'AIPS_Ad_Config_Controller',
		'aips_ad_profile_delete'                    => 'AIPS_Ad_Config_Controller',
		'aips_ad_sets_list'                         => 'AIPS_Ad_Config_Controller',
		'aips_ad_set_save'                          => 'AIPS_Ad_Config_Controller',
		'aips_ad_set_delete'                        => 'AIPS_Ad_Config_Controller',
		// ads.txt management
		'aips_ads_txt_get'                          => 'AIPS_Ads_Txt_Controller',
		'aips_ads_txt_save'                         => 'AIPS_Ads_Txt_Controller',
		'aips_ads_txt_validate'                     => 'AIPS_Ads_Txt_Controller',
		// Unified Monetization Blocks
		'aips_monetization_blocks_list'             => 'AIPS_Monetization_Blocks_Controller',
		'aips_monetization_block_save'              => 'AIPS_Monetization_Blocks_Controller',
		'aips_monetization_block_delete'            => 'AIPS_Monetization_Blocks_Controller',
		'aips_monetization_block_preview'           => 'AIPS_Monetization_Blocks_Controller',
		'aips_monetization_wc_products'             => 'AIPS_Monetization_Blocks_Controller',
		// Revenue & Conversion Attribution
		'aips_attribution_metrics'                  => 'AIPS_Attribution_Controller',
		'aips_attribution_record_event'             => 'AIPS_Attribution_Controller',
		'aips_attribution_ad_set_stats'             => 'AIPS_Attribution_Controller',
		'aips_attribution_analytics'                => 'AIPS_Attribution_Controller',
		'aips_attribution_offer_stats'              => 'AIPS_Attribution_Controller',
		'aips_attribution_export_csv'               => 'AIPS_Attribution_Controller',

		// Content Indexer Controller
		'aips_indexer_get_status'              => 'AIPS_Content_Indexer_Controller',
		'aips_indexer_process_batch'           => 'AIPS_Content_Indexer_Controller',
		'aips_indexer_clear_index'             => 'AIPS_Content_Indexer_Controller',
		'aips_indexer_get_graph'               => 'AIPS_Content_Indexer_Controller',
		'aips_indexer_run_cannibalization_audit'=> 'AIPS_Content_Indexer_Controller',
		'aips_indexer_save_settings'           => 'AIPS_Content_Indexer_Controller',
		'aips_indexer_search_posts'            => 'AIPS_Content_Indexer_Controller',
		'aips_indexer_fetch_meow_environments' => 'AIPS_Content_Indexer_Controller',
		'aips_indexer_pause_scan'              => 'AIPS_Content_Indexer_Controller',
		'aips_indexer_get_post_clusters'       => 'AIPS_Content_Indexer_Controller',
		'aips_indexer_save_pillar'             => 'AIPS_Content_Indexer_Controller',
		'aips_indexer_rename_post_cluster'     => 'AIPS_Content_Indexer_Controller',
		'aips_indexer_generate_gap_ideas'      => 'AIPS_Content_Indexer_Controller',
		'aips_indexer_commit_gap_topics'       => 'AIPS_Content_Indexer_Controller',
		'aips_indexer_resume_cooldown'         => 'AIPS_Content_Indexer_Controller',

		// Post Insights Controller
		'aips_get_post_ai_insights'            => 'AIPS_Post_Insights_Controller',
		'aips_reindex_single_post'             => 'AIPS_Post_Insights_Controller',
		'aips_toggle_single_pillar'            => 'AIPS_Post_Insights_Controller',
	);

	/**
	 * Get the controller class name for a given AJAX action.
	 *
	 * @param string $action The AJAX action name (e.g., 'aips_save_template').
	 * @return string|null The controller class name, or null if not registered.
	 */
	public static function get_controller_for($action) {
		return isset(self::$map[$action]) ? self::$map[$action] : null;
	}

	/**
	 * Get all registered AJAX action names.
	 *
	 * @return array<string> List of all registered action names.
	 */
	public static function all_actions() {
		return array_keys(self::$map);
	}

	/**
	 * Check if an action is registered in the registry.
	 *
	 * @param string $action The AJAX action name.
	 * @return bool True if registered, false otherwise.
	 */
	public static function has_action($action) {
		return isset(self::$map[$action]);
	}

	/**
	 * Get the total count of registered AJAX actions.
	 *
	 * @return int Total number of registered actions.
	 */
	public static function count() {
		return count(self::$map);
	}
}

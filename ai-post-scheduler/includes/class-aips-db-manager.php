<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

class AIPS_DB_Manager {

    private static $tables = array(
        'aips_history',
        'aips_subject_runs',
        'aips_history_log',
        'aips_campaigns',
        'aips_campaign_templates',
        'aips_templates',
        'aips_schedule',
        'aips_schedule_missed_runs',
        'aips_voices',
        'aips_article_structures',
        'aips_prompt_sections',
        'aips_trending_topics',
        'aips_authors',
        'aips_post_slices',
        'aips_author_topics',
        'aips_author_topic_logs',
        'aips_topic_feedback',
        'aips_notifications',
        'aips_sources',
        'aips_source_group_terms',
        'aips_sources_data',
        'aips_taxonomy',
        'aips_embeddings',
        'aips_relationships',
        'aips_internal_links',
        'aips_affiliate_links',
        'aips_cache',
        'aips_ai_assistance',
        'aips_bulk_batch_jobs',
        'aips_integration_field_mappings',
        'aips_content_audits',
        'aips_link_index',
        'aips_link_clicks',
        'aips_redirects',
        'aips_background_processes',
        'aips_affiliate_link_suggestions',
        'aips_post_images',
        'aips_post_images_generated',
        'aips_jobs',
        'aips_ad_slot_profiles',
        'aips_ad_sets',
        'aips_monetization_blocks',
        'aips_affiliate_clicks',
    );

    public function __construct() {
        add_action('wp_ajax_aips_repair_db', array($this, 'ajax_repair_db'));
        add_action('wp_ajax_aips_fix_datetime_values', array($this, 'ajax_fix_datetime_values'));
        add_action('wp_ajax_aips_reinstall_db', array($this, 'ajax_reinstall_db'));
        add_action('wp_ajax_aips_wipe_db', array($this, 'ajax_wipe_db'));
        add_action('wp_ajax_aips_flush_cron_events', array($this, 'ajax_flush_cron_events'));
    }

    /**
     * Get the list of plugin tables (without prefix)
     */
    public static function get_table_names() {
        return self::$tables;
    }

    /**
     * Get the list of plugin tables with full prefix
     */
    public static function get_full_table_names() {
        global $wpdb;
        $full_names = array();
        foreach (self::$tables as $table) {
            $full_names[$table] = $wpdb->prefix . $table;
        }
        return $full_names;
    }

    public function get_schema() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $tables = self::get_full_table_names();

        $table_history = $tables['aips_history'];
        $table_history_log = $tables['aips_history_log'];
        $table_campaigns = $tables['aips_campaigns'];
        $table_campaign_templates = $tables['aips_campaign_templates'];
        $table_templates = $tables['aips_templates'];
        $table_schedule = $tables['aips_schedule'];
        $table_schedule_missed_runs = $tables['aips_schedule_missed_runs'];
        $table_voices = $tables['aips_voices'];
        $table_structures = $tables['aips_article_structures'];
        $table_sections = $tables['aips_prompt_sections'];
        $table_trending_topics = $tables['aips_trending_topics'];
        $table_authors = $tables['aips_authors'];
        $table_post_slices = $tables['aips_post_slices'];
        $table_author_topics = $tables['aips_author_topics'];
        $table_author_topic_logs = $tables['aips_author_topic_logs'];
        $table_topic_feedback = $tables['aips_topic_feedback'];
        $table_notifications        = $tables['aips_notifications'];
        $table_sources              = $tables['aips_sources'];
        $table_source_group_terms   = $tables['aips_source_group_terms'];
        $table_sources_data         = $tables['aips_sources_data'];
        $table_taxonomy             = $tables['aips_taxonomy'];
        $table_embeddings           = $tables['aips_embeddings'];
        $table_relationships        = $tables['aips_relationships'];
        $table_internal_links       = $tables['aips_internal_links'];
        $table_affiliate_links      = $tables['aips_affiliate_links'];
        $table_cache                = $tables['aips_cache'];
        $table_ai_assistance        = $tables['aips_ai_assistance'];
        $table_bulk_batch_jobs      = $tables['aips_bulk_batch_jobs'];
        $table_integration_field_mappings = $tables['aips_integration_field_mappings'];
        $table_content_audits       = $tables['aips_content_audits'];
        $table_link_index           = $tables['aips_link_index'];
        $table_link_clicks          = $tables['aips_link_clicks'];
        $table_redirects            = $tables['aips_redirects'];
        $table_background_processes = $tables['aips_background_processes'];
        $table_affiliate_link_suggestions = $tables['aips_affiliate_link_suggestions'];
        $table_post_images          = $tables['aips_post_images'];
        $table_post_images_generated = $tables['aips_post_images_generated'];
        $table_jobs                 = $tables['aips_jobs'];
        $table_ad_slot_profiles     = $tables['aips_ad_slot_profiles'];
        $table_ad_sets              = $tables['aips_ad_sets'];
        $table_monetization_blocks  = $tables['aips_monetization_blocks'];
        $table_affiliate_clicks     = $tables['aips_affiliate_clicks'];

        $sql = array();

        $sql[] = "CREATE TABLE $table_history (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            uuid varchar(36) DEFAULT NULL,
            correlation_id varchar(36) DEFAULT NULL,
            job_id varchar(36) DEFAULT NULL,
            post_id bigint(20) DEFAULT NULL,
            post_type varchar(50) DEFAULT NULL,
            template_id bigint(20) DEFAULT NULL,
            campaign_id bigint(20) DEFAULT NULL,
            author_id bigint(20) DEFAULT NULL,
            topic_id bigint(20) DEFAULT NULL,
            creation_method varchar(64) DEFAULT NULL,
            record_kind varchar(16) NOT NULL DEFAULT 'event',
            status varchar(50) NOT NULL DEFAULT 'pending',
            prompt text,
            generated_title varchar(500),
            generated_content longtext,
            generation_log longtext,
            error_message text,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            completed_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY uuid (uuid),
            KEY post_type (post_type),
            KEY author_id (author_id),
            KEY topic_id (topic_id),
            KEY created_at (created_at),
            KEY status_created (status, created_at),
            KEY template_created (template_id, created_at),
            KEY template_status (template_id, status),
            KEY post_status (post_id, status, record_kind),
            KEY record_kind_status_post (record_kind, status, post_id),
            KEY kind_created_status (record_kind, created_at, status),
            KEY kind_status_template (record_kind, status, template_id),
            KEY method_created (creation_method, created_at),
            KEY campaign_cover (campaign_id, record_kind, status, post_id),
            KEY status_method (status, creation_method),
            KEY kind_status_author (record_kind, status, author_id, post_id),
            KEY kind_method_created (record_kind, creation_method, created_at),
            KEY correlation_id (correlation_id),
            KEY job_id (job_id)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_history_log (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            history_id bigint(20) NOT NULL,
            history_type_id int DEFAULT 1,
            event_type varchar(64) DEFAULT NULL,
            event_status varchar(32) DEFAULT NULL,
            timestamp bigint(20) unsigned NOT NULL DEFAULT 0,
            details longtext,
            PRIMARY KEY  (id),
            KEY history_type_ts (history_type_id, timestamp),
            KEY history_type_timestamp (history_id, history_type_id, timestamp),
            KEY history_ts (history_id, timestamp),
            KEY event_status (event_status),
            KEY event_type_timestamp (event_type, timestamp),
            KEY timestamp (timestamp)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_campaigns (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            content_goal text,
            prompt_directives text DEFAULT NULL,
            default_article_structure_id bigint(20) DEFAULT NULL,
            default_post_status varchar(50) DEFAULT NULL,
            default_voice_id bigint(20) DEFAULT NULL,
            default_author_id bigint(20) DEFAULT NULL,
            default_categories text DEFAULT NULL,
            default_tags text DEFAULT NULL,
            silo_enabled tinyint(1) NOT NULL DEFAULT 0,
            pillar_post_id bigint(20) DEFAULT NULL,
            pillar_template_id bigint(20) DEFAULT NULL,
            pillar_anchor_keywords text DEFAULT NULL,
            campaign_mode varchar(20) DEFAULT 'template',
            is_active tinyint(1) NOT NULL DEFAULT 1,
            is_archived tinyint(1) NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY is_archived (is_archived),
            KEY campaign_mode (campaign_mode),
            KEY default_article_structure_id (default_article_structure_id),
            KEY default_voice_id (default_voice_id),
            KEY default_author_id (default_author_id),
            KEY silo_enabled (silo_enabled),
            KEY pillar_post_id (pillar_post_id),
            KEY active_archived (is_active, is_archived)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_campaign_templates (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            campaign_id bigint(20) NOT NULL,
            template_id bigint(20) NOT NULL,
            overrides longtext DEFAULT NULL,
            sort_order int(11) NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY campaign_template (campaign_id, template_id),
            KEY template_id (template_id)
        ) $charset_collate;";

		$table_runs = $tables['aips_subject_runs'];
		$sql[] = "CREATE TABLE $table_runs (
			history_id bigint(20) unsigned NOT NULL,
			template_id bigint(20) unsigned NOT NULL,
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			subject text NOT NULL,
			batch_key varchar(64) NOT NULL DEFAULT '',
			snapshot longtext NOT NULL,
			created_at bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (history_id),
			KEY template_history (template_id,history_id),
			KEY subject_batch (batch_key,template_id),
			KEY post_id (post_id)
		) $charset_collate;";

        $sql[] = "CREATE TABLE $table_templates (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            description text,
            prompt_template text NOT NULL,
            title_prompt text,
            subject_prompt text,
            subject_policy text,
            excerpt_prompt text,
            slug_prompt text,
            voice_id bigint(20) DEFAULT NULL,
            post_quantity int DEFAULT 1,
            image_prompt text,
            generate_featured_image tinyint(1) DEFAULT 0,
            generate_slug tinyint(1) DEFAULT 0,
            featured_image_source varchar(50) DEFAULT 'ai_prompt',
            featured_image_unsplash_keywords text,
            featured_image_media_ids text,
            post_status varchar(50) DEFAULT 'draft',
            post_type varchar(50) DEFAULT 'post',
            post_category text DEFAULT NULL,
            post_tags text,
            post_author bigint(20) DEFAULT NULL,
            include_sources tinyint(1) DEFAULT 0,
            source_group_ids text DEFAULT NULL,
            affiliate_links_enabled tinyint(1) DEFAULT 0,
            affiliate_link_override_id bigint(20) DEFAULT 0,
            ad_slot_profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
            is_active tinyint(1) DEFAULT 1,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_schedule (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            template_id bigint(20) NOT NULL,
            title varchar(255) DEFAULT NULL,
            article_structure_id bigint(20) DEFAULT NULL,
            rotation_pattern varchar(50) DEFAULT NULL,
            frequency varchar(50) NOT NULL DEFAULT 'daily',
            topic TEXT DEFAULT NULL,
            schedule_subject_policy text,
            next_run bigint(20) unsigned NOT NULL DEFAULT 0,
            last_run bigint(20) unsigned NOT NULL DEFAULT 0,
            last_success_run bigint(20) unsigned NOT NULL DEFAULT 0,
            is_active tinyint(1) DEFAULT 1,
            status varchar(20) DEFAULT 'active',
            schedule_history_id bigint(20) DEFAULT NULL,
            schedule_type varchar(50) NOT NULL DEFAULT 'post_generation',
            circuit_state varchar(20) NOT NULL DEFAULT 'closed',
            run_state text DEFAULT NULL,
            batch_progress longtext DEFAULT NULL,
            author_id bigint(20) DEFAULT NULL,
            campaign_id bigint(20) DEFAULT NULL,
            campaign_template_cursor int(10) unsigned NOT NULL DEFAULT 0,
            campaign_mode varchar(20) DEFAULT 'template',
            post_type_rules longtext DEFAULT NULL,
            blackout_dates text DEFAULT NULL,
            time_window_start varchar(5) DEFAULT NULL,
            time_window_end varchar(5) DEFAULT NULL,
            day_preferences varchar(255) DEFAULT NULL,
            season_end_date bigint(20) unsigned DEFAULT NULL,
            dynamic_quantity_rules text DEFAULT NULL,
            campaign_metadata longtext DEFAULT NULL,
            ad_slot_profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY template_id (template_id),
            KEY article_structure_id (article_structure_id),
            KEY author_id (author_id),
            KEY campaign_id (campaign_id),
            KEY next_run (next_run),
            KEY is_active_next_run (is_active, next_run),
            KEY status (status),
            KEY schedule_history_id (schedule_history_id),
            KEY schedule_type (schedule_type),
            KEY circuit_state (circuit_state),
            KEY campaign_mode (campaign_mode),
            KEY season_end_date (season_end_date)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_schedule_missed_runs (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            schedule_id bigint(20) NOT NULL,
            slot_time bigint(20) unsigned NOT NULL,
            reason varchar(50) NOT NULL DEFAULT 'failed_run',
            remaining_quantity int unsigned NOT NULL DEFAULT 1,
            status varchar(20) NOT NULL DEFAULT 'pending',
            attempts int unsigned NOT NULL DEFAULT 0,
            next_attempt_at bigint(20) unsigned NOT NULL DEFAULT 0,
            claimed_at bigint(20) unsigned NOT NULL DEFAULT 0,
            post_ids longtext DEFAULT NULL,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY schedule_slot (schedule_id, slot_time),
            KEY status_next_attempt (status, next_attempt_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_voices (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            title_prompt text NOT NULL,
            content_instructions text NOT NULL,
            excerpt_instructions text,
            is_active tinyint(1) DEFAULT 1,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_structures (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            description text,
            structure_data longtext NOT NULL,
            is_active tinyint(1) DEFAULT 1,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
			KEY is_active (is_active)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_sections (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            description text,
            section_key varchar(100) NOT NULL,
            content text NOT NULL,
            is_active tinyint(1) DEFAULT 1,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY section_key (section_key),
            KEY is_active (is_active)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_trending_topics (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            niche varchar(255) NOT NULL,
            topic varchar(500) NOT NULL,
            score int(11) NOT NULL DEFAULT 50,
            reason text DEFAULT NULL,
            keywords text DEFAULT NULL,
            status varchar(20) NOT NULL DEFAULT 'new',
            researched_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY niche_idx (niche),
            KEY score_idx (score),
            KEY status_idx (status),
            KEY researched_at_idx (researched_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_authors (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            field_niche varchar(500) NOT NULL,
            description text,
            keywords text,
            details text,
            article_structure_id bigint(20) DEFAULT NULL,
            topic_generation_prompt text,
            topic_generation_frequency varchar(50) DEFAULT 'weekly',
            topic_generation_quantity int DEFAULT 5,
            topic_generation_next_run bigint(20) unsigned NOT NULL DEFAULT 0,
            topic_generation_last_run bigint(20) unsigned NOT NULL DEFAULT 0,
            topic_generation_is_active tinyint(1) DEFAULT 1,
            post_generation_frequency varchar(50) DEFAULT 'daily',
            post_generation_next_run bigint(20) unsigned NOT NULL DEFAULT 0,
            post_generation_last_run bigint(20) unsigned NOT NULL DEFAULT 0,
            post_generation_is_active tinyint(1) DEFAULT 1,
            post_generation_lock bigint(20) unsigned NOT NULL DEFAULT 0,
            post_status varchar(50) DEFAULT 'draft',
            post_category bigint(20) DEFAULT NULL,
            post_tags text,
            post_author bigint(20) DEFAULT NULL,
            image_prompt text,
            generate_featured_image tinyint(1) DEFAULT 0,
            generate_slug tinyint(1) DEFAULT 0,
            slug_prompt text,
            featured_image_source varchar(50) DEFAULT 'ai_prompt',
            featured_image_unsplash_keywords text,
            featured_image_media_ids text,
            voice_tone varchar(500) DEFAULT NULL,
            writing_style varchar(500) DEFAULT NULL,
            target_audience varchar(500) DEFAULT NULL,
            expertise_level varchar(50) DEFAULT NULL,
            content_goals text DEFAULT NULL,
            excluded_topics text DEFAULT NULL,
            preferred_content_length varchar(50) DEFAULT NULL,
            language varchar(10) DEFAULT 'en',
            max_posts_per_topic int DEFAULT 1,
            manual_post_generation_quantity int DEFAULT 1,
            scheduled_post_generation_quantity int DEFAULT 1,
            include_sources tinyint(1) DEFAULT 0,
            source_group_ids text DEFAULT NULL,
            affiliate_links_enabled tinyint(1) DEFAULT 0,
            affiliate_link_override_id bigint(20) DEFAULT 0,
            topic_auto_approval_mode varchar(50) DEFAULT 'inherit',
            topic_auto_approval_min_score int DEFAULT 70,
            topic_auto_approval_min_relevance int DEFAULT 65,
            topic_auto_approval_max_similarity decimal(5,4) DEFAULT 0.8000,
            topic_auto_approval_fallback varchar(50) DEFAULT 'pending',
            is_active tinyint(1) DEFAULT 1,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY article_structure_id (article_structure_id),
            KEY is_active (is_active),
          KEY topic_generation_next_run (topic_generation_next_run),
          KEY post_generation_next_run (post_generation_next_run),
          KEY post_generation_lock (post_generation_lock)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_post_slices (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            description text DEFAULT NULL,
            sort_order int(11) NOT NULL DEFAULT 0,
            is_active tinyint(1) NOT NULL DEFAULT 1,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY name (name),
            KEY is_active (is_active),
            KEY sort_order (sort_order)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_author_topics (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            author_id bigint(20) NOT NULL,
            topic_title varchar(500) NOT NULL,
            topic_prompt text,
            status varchar(20) DEFAULT 'pending',
            score int DEFAULT 50,
            metadata longtext,
            attempts int unsigned NOT NULL DEFAULT 0,
            last_error text DEFAULT NULL,
            claimed_at bigint(20) unsigned NOT NULL DEFAULT 0,
            generated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            reviewed_at bigint(20) unsigned NOT NULL DEFAULT 0,
            reviewed_by bigint(20) DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY claimed_at (claimed_at),
            KEY generated_at (generated_at),
            KEY author_id_status_score (author_id, status, score),
            KEY status_score_reviewed (status, score, reviewed_at),
            KEY status_attempts_id (status, attempts, id)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_author_topic_logs (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            author_topic_id bigint(20) NOT NULL,
            post_id bigint(20) DEFAULT NULL,
            action varchar(50) NOT NULL,
            user_id bigint(20) DEFAULT NULL,
            notes text,
            metadata longtext,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY author_topic_id (author_topic_id),
            KEY post_id (post_id),
            KEY action (action),
            KEY created_at (created_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_topic_feedback (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            author_topic_id bigint(20) NOT NULL,
            action varchar(20) NOT NULL,
            user_id bigint(20) DEFAULT NULL,
            reason text,
            reason_category varchar(50) DEFAULT 'other',
            source varchar(50) DEFAULT 'UI',
            notes text,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY author_topic_id (author_topic_id),
            KEY action (action),
            KEY user_id (user_id),
            KEY reason_category (reason_category),
            KEY source (source),
            KEY created_at (created_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_notifications (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            type varchar(100) NOT NULL,
            title varchar(255) DEFAULT NULL,
            message text NOT NULL,
            url varchar(500) DEFAULT NULL,
            level varchar(20) NOT NULL DEFAULT 'info',
            meta longtext DEFAULT NULL,
            dedupe_key varchar(191) DEFAULT NULL,
            is_read tinyint(1) NOT NULL DEFAULT 0,
            read_at bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY type (type),
            KEY level (level),
            KEY dedupe_key (dedupe_key),
            KEY is_read (is_read),
            KEY created_at (created_at),
            KEY is_read_created_at (is_read, created_at),
            KEY dedupe_key_created_at (dedupe_key, created_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_sources (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            url varchar(2083) NOT NULL,
            label varchar(255) DEFAULT NULL,
            description text DEFAULT NULL,
            is_active tinyint(1) NOT NULL DEFAULT 1,
            fetch_interval varchar(50) DEFAULT NULL,
            last_fetched_at bigint(20) unsigned NOT NULL DEFAULT 0,
            last_fetch_attempt_at bigint(20) unsigned DEFAULT NULL,
            last_fetch_status varchar(20) DEFAULT NULL,
            last_fetch_error text DEFAULT NULL,
            next_fetch_at bigint(20) unsigned DEFAULT NULL,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY is_active (is_active),
            KEY fetch_interval (fetch_interval),
            KEY next_fetch_at (next_fetch_at),
            KEY created_at (created_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_source_group_terms (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            source_id bigint(20) NOT NULL,
            term_id bigint(20) NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY source_term (source_id, term_id),
            KEY source_id (source_id),
            KEY term_id (term_id)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_sources_data (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            source_id bigint(20) NOT NULL,
            url varchar(2083) NOT NULL DEFAULT '',
            page_title varchar(500) DEFAULT NULL,
            meta_description text DEFAULT NULL,
            extracted_text longtext DEFAULT NULL,
            raw_html longtext DEFAULT NULL,
            char_count int NOT NULL DEFAULT 0,
            content_hash varchar(64) DEFAULT NULL,
            num_used int NOT NULL DEFAULT 0,
            fetch_status varchar(20) NOT NULL DEFAULT 'pending',
            http_status int DEFAULT NULL,
            error_message text DEFAULT NULL,
            fetched_at bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY source_content_hash (source_id, content_hash),
            KEY source_id (source_id),
            KEY fetch_status (fetch_status),
            KEY fetched_at (fetched_at),
            KEY num_used (num_used)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_taxonomy (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            taxonomy_type varchar(50) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            base_post_ids text DEFAULT NULL,
            generation_prompt text DEFAULT NULL,
            term_id bigint(20) DEFAULT NULL,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY taxonomy_type (taxonomy_type),
            KEY status (status),
            KEY term_id (term_id),
            KEY created_at (created_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_embeddings (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            object_type varchar(32) NOT NULL DEFAULT 'post',
            object_post_type varchar(50) DEFAULT '',
            object_id bigint(20) NOT NULL,
            content_hash varchar(64) DEFAULT '',
            embedding mediumblob NOT NULL,
            dimensions int(11) DEFAULT 0,
            model varchar(100) DEFAULT '',
            indexed_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY object_lookup (object_type, object_id),
            KEY object_post_type (object_post_type),
            KEY model_dim (model, dimensions),
            KEY indexed_at (indexed_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_relationships (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            source_type varchar(32) NOT NULL DEFAULT 'post',
            source_id bigint(20) NOT NULL,
            target_type varchar(32) NOT NULL DEFAULT 'post',
            target_id bigint(20) NOT NULL,
            similarity decimal(5,4) NOT NULL DEFAULT 0.0000,
            relation_type varchar(32) NOT NULL DEFAULT 'related_post',
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY source_target_rel (source_type, source_id, target_type, target_id, relation_type),
            KEY source_idx (source_type, source_id),
            KEY target_idx (target_type, target_id),
            KEY similarity_idx (similarity),
            KEY updated_at (updated_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_internal_links (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            source_post_id bigint(20) NOT NULL,
            target_post_id bigint(20) NOT NULL,
            similarity_score float NOT NULL DEFAULT 0,
            anchor_text varchar(500) DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'pending',
            origin varchar(20) NOT NULL DEFAULT 'outbound',
            confidence decimal(5,4) NOT NULL DEFAULT 0.0000,
            anchor_source varchar(20) NOT NULL DEFAULT '',
            match_context text,
            batch_id varchar(36) DEFAULT NULL,
            before_snippet longtext,
            after_snippet longtext,
            applied_at bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY source_post_id (source_post_id),
            KEY target_post_id (target_post_id),
            KEY status (status),
            KEY similarity_score (similarity_score),
            KEY target_status (target_post_id, status),
            KEY origin (origin),
            KEY batch_id (batch_id),
            UNIQUE KEY source_target (source_post_id, target_post_id)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_link_index (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            source_post_id bigint(20) NOT NULL,
            target_post_id bigint(20) NOT NULL DEFAULT 0,
            target_url text NOT NULL,
            url_hash char(32) NOT NULL DEFAULT '',
            anchor_text varchar(500) DEFAULT '',
            link_type varchar(10) NOT NULL DEFAULT 'internal',
            rel varchar(100) DEFAULT '',
            is_nofollow tinyint(1) NOT NULL DEFAULT 0,
            inserted_by_aips tinyint(1) NOT NULL DEFAULT 0,
            position int(11) NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY source_post_id (source_post_id),
            KEY target_link (target_post_id, link_type),
            KEY url_hash (url_hash),
            KEY link_summary (link_type, source_post_id, target_post_id)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_link_clicks (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            source_post_id bigint(20) NOT NULL,
            target_post_id bigint(20) NOT NULL,
            day_start bigint(20) unsigned NOT NULL DEFAULT 0,
            clicks int(11) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY link_day (source_post_id, target_post_id, day_start),
            KEY target_day (target_post_id, day_start),
            KEY day_start (day_start)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_redirects (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            source_path varchar(500) NOT NULL,
            source_hash char(32) NOT NULL,
            target_url text NOT NULL,
            target_post_id bigint(20) NOT NULL DEFAULT 0,
            status_code smallint(3) NOT NULL DEFAULT 301,
            provider varchar(20) NOT NULL DEFAULT 'aips',
            provider_ref varchar(191) NOT NULL DEFAULT '',
            provider_error varchar(255) NOT NULL DEFAULT '',
            origin varchar(30) NOT NULL DEFAULT 'manual',
            origin_ref bigint(20) NOT NULL DEFAULT 0,
            enabled tinyint(1) NOT NULL DEFAULT 1,
            hits bigint(20) unsigned NOT NULL DEFAULT 0,
            last_hit_at bigint(20) unsigned NOT NULL DEFAULT 0,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY source_hash (source_hash),
            KEY provider (provider),
            KEY origin (origin, origin_ref),
            KEY target_post_id (target_post_id)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_affiliate_links (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            tag varchar(255) NOT NULL,
            label varchar(255) NOT NULL DEFAULT '',
            affiliate_url text NOT NULL,
            enabled tinyint(1) NOT NULL DEFAULT 1,
            cta_html longtext,
            cta_position varchar(20) NOT NULL DEFAULT 'append',
            cta_heading varchar(255) DEFAULT NULL,
            cta_match_text varchar(255) DEFAULT NULL,
            cta_max_insertions tinyint(3) unsigned NOT NULL DEFAULT 1,
            use_ai_injection tinyint(1) NOT NULL DEFAULT 0,
            keywords text DEFAULT NULL,
            category_ids text DEFAULT NULL,
            prompt_guidance text DEFAULT NULL,
            is_global_fallback tinyint(1) NOT NULL DEFAULT 0,
            promo_code varchar(100) DEFAULT NULL,
            preferred_anchors text DEFAULT NULL,
            injection_mode varchar(32) NOT NULL DEFAULT 'hybrid',
            cloak_slug varchar(191) DEFAULT NULL,
            expires_at datetime NULL DEFAULT NULL,
            fallback_offer_id bigint(20) unsigned NULL DEFAULT NULL,
            expiry_swept_sig varchar(32) NULL DEFAULT NULL,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY tag (tag),
            KEY enabled (enabled),
            KEY is_global_fallback (is_global_fallback),
            KEY expires_at (expires_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_affiliate_link_suggestions (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            post_id bigint(20) NOT NULL,
            affiliate_link_id bigint(20) NOT NULL,
            anchor_text varchar(500) DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'pending',
            match_type varchar(50) NOT NULL DEFAULT 'in_content',
            before_snippet longtext,
            after_snippet longtext,
            applied_at bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY post_id (post_id),
            KEY affiliate_link_id (affiliate_link_id),
            KEY status (status)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_cache (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            cache_key varchar(191) NOT NULL,
            cache_group varchar(100) NOT NULL DEFAULT 'default',
            value longtext NOT NULL,
            expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY cache_key_group (cache_key, cache_group),
            KEY expires_at (expires_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_ai_assistance (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            session_id varchar(64) NOT NULL,
            user_id bigint(20) DEFAULT NULL,
            form_context varchar(100) NOT NULL,
            field_key varchar(100) NOT NULL,
            request_object longtext NOT NULL,
            prompt text NOT NULL,
            response longtext NOT NULL,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY session_id (session_id),
            KEY form_context_field (form_context, field_key),
            KEY user_id (user_id),
            KEY created_at (created_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_bulk_batch_jobs (
            job_id varchar(36) NOT NULL,
            job_type varchar(100) NOT NULL,
            items_json longtext NOT NULL,
            options_json longtext NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            total int(11) NOT NULL DEFAULT 0,
            processed int(11) NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (job_id),
            KEY job_type (job_type),
            KEY status (status),
            KEY created_at (created_at),
            KEY status_updated (status, updated_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_background_processes (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            process_key varchar(64) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'running',
            total int(11) NOT NULL DEFAULT 0,
            processed int(11) NOT NULL DEFAULT 0,
            failed int(11) NOT NULL DEFAULT 0,
            cursor_id bigint(20) unsigned NOT NULL DEFAULT 0,
            ai_calls_used int(11) NOT NULL DEFAULT 0,
            ai_calls_budget int(11) NOT NULL DEFAULT 0,
            options_json longtext,
            message varchar(500) DEFAULT NULL,
            next_run_at bigint(20) unsigned NOT NULL DEFAULT 0,
            last_tick_at bigint(20) unsigned NOT NULL DEFAULT 0,
            started_by bigint(20) unsigned NOT NULL DEFAULT 0,
            started_at bigint(20) unsigned NOT NULL DEFAULT 0,
            finished_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY process_status (process_key, status),
            KEY status_updated (status, updated_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_integration_field_mappings (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            template_id bigint(20) DEFAULT NULL,
            integration_id varchar(50) NOT NULL,
            source_key varchar(191) NOT NULL,
            field_key varchar(191) NOT NULL,
            field_label varchar(191) DEFAULT NULL,
            field_type varchar(50) DEFAULT NULL,
            custom_prompt text,
            is_active tinyint(1) DEFAULT 1,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY template_integration_field (template_id, integration_id, field_key),
            KEY template_id (template_id),
            KEY integration_id (integration_id)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_content_audits (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            niche varchar(255) NOT NULL,
            overall_score int(11) NOT NULL DEFAULT 0,
            freshness_score int(11) NOT NULL DEFAULT 0,
            link_score int(11) NOT NULL DEFAULT 0,
            cannibalization_score int(11) NOT NULL DEFAULT 0,
            gap_score int(11) NOT NULL DEFAULT 0,
            total_posts int(11) NOT NULL DEFAULT 0,
            orphan_count int(11) NOT NULL DEFAULT 0,
            decay_count int(11) NOT NULL DEFAULT 0,
            conflict_count int(11) NOT NULL DEFAULT 0,
            gap_count int(11) NOT NULL DEFAULT 0,
            audit_report longtext NOT NULL,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY niche_idx (niche),
            KEY overall_score_idx (overall_score),
            KEY created_at_idx (created_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_post_images (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            entity_type varchar(50) NOT NULL,
            entity_id bigint(20) NOT NULL,
            image_type varchar(50) NOT NULL DEFAULT 'content',
            image_order int(11) NOT NULL DEFAULT 0,
            source varchar(50) NOT NULL DEFAULT 'ai_prompt',
            image_prompt text,
            unsplash_keywords text,
            media_ids text,
            placement varchar(50) DEFAULT 'auto',
            caption text,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY entity_lookup (entity_type, entity_id, image_type),
            KEY entity_order (entity_type, entity_id, image_order)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_post_images_generated (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            post_id bigint(20) NOT NULL,
            history_id bigint(20) DEFAULT NULL,
            config_image_id bigint(20) DEFAULT NULL,
            image_index int(11) NOT NULL DEFAULT 1,
            attachment_id bigint(20) NOT NULL DEFAULT 0,
            image_source varchar(50) NOT NULL DEFAULT 'ai_prompt',
            image_prompt text,
            image_url text,
            placement varchar(50) DEFAULT 'auto',
            status varchar(32) NOT NULL DEFAULT 'completed',
            error_message text,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY config_image_id (config_image_id),
            KEY post_status (post_id, status)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_jobs (
            job_id varchar(36) NOT NULL,
            job_type varchar(100) NOT NULL,
            group_name varchar(64) NOT NULL DEFAULT 'aips-default',
            status varchar(20) NOT NULL DEFAULT 'pending',
            total int(11) NOT NULL DEFAULT 0,
            processed int(11) NOT NULL DEFAULT 0,
            failed int(11) NOT NULL DEFAULT 0,
            cursor_id bigint(20) unsigned NOT NULL DEFAULT 0,
            payload_json longtext,
            result_json longtext,
            origin_json text DEFAULT NULL,
            error_message text DEFAULT NULL,
            attempts int(11) NOT NULL DEFAULT 0,
            max_retries int(11) NOT NULL DEFAULT 3,
            next_run_at bigint(20) unsigned NOT NULL DEFAULT 0,
            last_tick_at bigint(20) unsigned NOT NULL DEFAULT 0,
            slice_until bigint(20) unsigned NOT NULL DEFAULT 0,
            started_at bigint(20) unsigned NOT NULL DEFAULT 0,
            finished_at bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (job_id),
            KEY type_status (job_type, status),
            KEY group_status (group_name, status),
            KEY status_next_run (status, next_run_at),
            KEY updated_at (updated_at)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_ad_slot_profiles (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(191) NOT NULL,
            slug varchar(191) NOT NULL,
            is_active tinyint(1) NOT NULL DEFAULT 1,
            paragraph_interval int(11) NOT NULL DEFAULT 3,
            max_ads_per_post int(11) NOT NULL DEFAULT 3,
            min_post_chars int(11) NOT NULL DEFAULT 500,
            allowed_days_of_month varchar(191) DEFAULT NULL,
            placement_position varchar(32) NOT NULL DEFAULT 'after_paragraphs',
            max_per_set int(11) NOT NULL DEFAULT 1,
            repeat_spacing int(11) NOT NULL DEFAULT 1,
            min_paragraphs_before_first int(11) NOT NULL DEFAULT 2,
            avoid_post_end tinyint(1) NOT NULL DEFAULT 1,
            avoid_adjacent_monetization tinyint(1) NOT NULL DEFAULT 1,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY slug (slug),
            KEY is_active (is_active)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_ad_sets (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
            name varchar(191) NOT NULL,
            ad_type varchar(32) NOT NULL DEFAULT 'html',
            html_content longtext DEFAULT NULL,
            image_id bigint(20) unsigned NOT NULL DEFAULT 0,
            image_url varchar(500) DEFAULT NULL,
            target_url varchar(500) DEFAULT NULL,
            is_active tinyint(1) NOT NULL DEFAULT 1,
            weight int(11) NOT NULL DEFAULT 1,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY profile_id (profile_id),
            KEY is_active (is_active)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_monetization_blocks (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(191) NOT NULL,
            block_type varchar(32) NOT NULL DEFAULT 'lead_gen',
            keywords text DEFAULT NULL,
            category_ids text DEFAULT NULL,
            placement_position varchar(32) NOT NULL DEFAULT 'append',
            config_json longtext DEFAULT NULL,
            is_active tinyint(1) NOT NULL DEFAULT 1,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY block_type (block_type),
            KEY is_active (is_active)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE $table_affiliate_clicks (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            offer_id bigint(20) unsigned NOT NULL DEFAULT 0,
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            ad_set_id bigint(20) unsigned NOT NULL DEFAULT 0,
            event_type varchar(32) NOT NULL DEFAULT 'click',
            revenue_estimate decimal(10,4) NOT NULL DEFAULT 0.0000,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY offer_id (offer_id),
            KEY post_id (post_id),
            KEY ad_set_id (ad_set_id),
            KEY event_type (event_type),
            KEY created_at (created_at)
        ) $charset_collate;";

        return $sql;
    }

    public static function install_tables(bool $initialize_version = true) {
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        $instance = new self();
        $schema = $instance->get_schema();
        global $wpdb;

        foreach ($schema as $sql) {
            $pre_error = $wpdb->last_error;
            dbDelta($sql);

            if (!empty($wpdb->last_error) && $wpdb->last_error !== $pre_error) {
                if (self::is_ignorable_dbdelta_error($wpdb->last_error)) {
                    // dbDelta can report duplicate index/column messages on some
                    // MariaDB/MySQL versions for already-existing schema elements.
                    // Treat these as no-op so upgrades remain idempotent.
                    $wpdb->last_error = $pre_error;
                    continue;
                }

                return new WP_Error('db_install_failed', $wpdb->last_error);
            }
        }

        // The tables may have just been recreated without the generated history column.
        AIPS_DB_Migrations::sync_history_context_state();

        // Seed default data for new installations or upgrades
        self::seed_default_data();

		// Repairs must never advance a pending data migration. Only initialize
		// a missing version on a standalone installation.
		if ($initialize_version) {
			add_option('aips_db_version', AIPS_VERSION);
		}

        return true;
    }

    /**
     * Determine whether a dbDelta error is a safe no-op for existing schema.
     *
     * @param string $error_message Raw database error message.
     * @return bool
     */
    private static function is_ignorable_dbdelta_error($error_message) {
        if (!is_string($error_message) || '' === $error_message) {
            return false;
        }

        $normalized = strtolower($error_message);

        return false !== strpos($normalized, 'duplicate key name')
            || false !== strpos($normalized, 'duplicate column name');
    }

    /**
     * Return the plugin-wide map of datetime/timestamp-backed columns.
     *
     * @return array
     */
    public static function get_datetime_column_map() {
        return array(
            'aips_history' => array(
                array( 'created_at', false ),
                array( 'completed_at', false ),
            ),
            'aips_history_log' => array(
                array( 'timestamp', false ),
            ),
            'aips_templates' => array(
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_schedule' => array(
                array( 'next_run', false ),
                array( 'last_run', false ),
                array( 'last_success_run', false ),
                array( 'created_at', false ),
            ),
            'aips_schedule_missed_runs' => array(
                array( 'slot_time', false ),
                array( 'next_attempt_at', false ),
                array( 'claimed_at', false ),
                array( 'created_at', false ),
            ),
            'aips_voices' => array(
                array( 'created_at', false ),
            ),
            'aips_article_structures' => array(
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_prompt_sections' => array(
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_trending_topics' => array(
                array( 'researched_at', false ),
            ),
            'aips_authors' => array(
                array( 'topic_generation_next_run', false ),
                array( 'topic_generation_last_run', false ),
                array( 'post_generation_next_run', false ),
                array( 'post_generation_last_run', false ),
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_post_slices' => array(
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_author_topics' => array(
                array( 'generated_at', false ),
                array( 'reviewed_at', false ),
            ),
            'aips_author_topic_logs' => array(
                array( 'created_at', false ),
            ),
            'aips_topic_feedback' => array(
                array( 'created_at', false ),
            ),
            'aips_notifications' => array(
                array( 'read_at', false ),
                array( 'created_at', false ),
            ),
            'aips_sources' => array(
                array( 'last_fetched_at', false ),
                array( 'next_fetch_at', false ),
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_sources_data' => array(
                array( 'fetched_at', false ),
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_taxonomy' => array(
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_post_embeddings' => array(
                array( 'indexed_at', false ),
            ),
            'aips_ai_assistance' => array(
                array( 'created_at', false ),
            ),
            'aips_internal_links' => array(
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_affiliate_links' => array(
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_affiliate_link_suggestions' => array(
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_link_index' => array(
                array( 'created_at', false ),
            ),
            'aips_link_clicks' => array(
                array( 'day_start', false ),
            ),
            'aips_redirects' => array(
                array( 'last_hit_at', false ),
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_cache' => array(
                array( 'expires_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_post_images' => array(
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_post_images_generated' => array(
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_ad_slot_profiles' => array(
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_ad_sets' => array(
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_monetization_blocks' => array(
                array( 'created_at', false ),
                array( 'updated_at', false ),
            ),
            'aips_affiliate_clicks' => array(
                array( 'created_at', false ),
            ),
        );
    }

    /**
     * Convert a single DATETIME or TIMESTAMP column to BIGINT UNSIGNED on an
     * existing table, preserving data via a temporary column rename strategy:
     *
     *   1. ADD a temporary BIGINT column.
     *   2. UPDATE it with UNIX_TIMESTAMP(original) for all rows.
     *   3. DROP the original DATETIME column.
     *   4. RENAME the temporary column to the original name.
     *
     * If the column is already BIGINT, or does not exist, the method returns
     * false immediately (no-op). This makes it safe to call on fresh installs
     * where dbDelta has already created BIGINT columns from get_schema().
     *
     * This is the single canonical implementation. Both AIPS_DB_Migrations and
     * AIPS_Date_Time_DB_Repair delegate here rather than duplicating the logic.
     *
     * @param string $table    Full table name including WordPress prefix.
     * @param string $col_name Name of the column to convert.
     * @return bool            True if the conversion was performed; false if it
     *                         was a no-op (column absent or already BIGINT).
     */
    public static function convert_datetime_column_to_bigint( $table, $col_name ) {
        global $wpdb;

        $col_info = $wpdb->get_row( $wpdb->prepare(
            "SHOW COLUMNS FROM `{$table}` WHERE Field = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $col_name
        ) );

        if ( ! $col_info ) {
            return false; // Column doesn't exist; dbDelta will create it.
        }

        $type_lower = strtolower( $col_info->Type );

        if ( false !== strpos( $type_lower, 'bigint' ) ) {
            return false; // Already BIGINT — nothing to do.
        }

        if ( false === strpos( $type_lower, 'datetime' ) && false === strpos( $type_lower, 'timestamp' ) ) {
            return false; // Not a temporal column — skip.
        }

        $tmp_col = $col_name . '_ts_tmp';

        // 1. Add temporary BIGINT column.
        $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `{$tmp_col}` bigint(20) unsigned NOT NULL DEFAULT 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        // 2. Populate from the existing DATETIME.
        $wpdb->query( "UPDATE `{$table}` SET `{$tmp_col}` = IFNULL(UNIX_TIMESTAMP(`{$col_name}`), 0)" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        // 3. Drop the original DATETIME column.
        $wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$col_name}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        // 4. Rename temp column to the original name.
        $wpdb->query( "ALTER TABLE `{$table}` CHANGE `{$tmp_col}` `{$col_name}` bigint(20) unsigned NOT NULL DEFAULT 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        return true;
    }

    public function drop_tables() {
        global $wpdb;
        $tables = self::get_full_table_names();

        foreach ($tables as $table) {
            $table_escaped = '`' . esc_sql($table) . '`';
            $wpdb->query("DROP TABLE IF EXISTS {$table_escaped}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
    }

    public function truncate_tables() {
        global $wpdb;
        $tables = self::get_full_table_names();

        foreach ($tables as $table) {
            $table_escaped = '`' . esc_sql($table) . '`';
            $wpdb->query("TRUNCATE TABLE {$table_escaped}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
    }

    /**
     * Forget cached state after plugin rows were replaced without going through
     * their repositories (wipe, reinstall, restore or import).
     *
     * @return void
     */
    public static function notify_data_replaced() {
        AIPS_Embeddings_Repository::flush_stats_cache();
        AIPS_Repository_Cache_Config::bump_slow_epoch();

        // An import or reinstall can leave a table missing; check again on the next request.
        delete_option(AIPS_DB_Migrations::TABLES_VERIFIED_OPTION);

        // Lets AIPS_Sources_Cron schedule fetching for sources that were just added.
        do_action('aips_sources_changed');
    }

    public function backup_data() {
        $data = array();
        $repository = new AIPS_Data_Management_Repository();

        foreach (self::get_full_table_names() as $key => $table_name) {
            $data[$key] = $repository->table_exists($table_name) ? $repository->get_table_rows($table_name) : array();
        }

        return $data;
    }

    /**
     * Insert backed-up rows.
     *
     * @param array $data Rows keyed by table slug, from backup_data().
     * @return int Number of rows that could not be inserted.
     */
    public function restore_data($data) {
        if (empty($data)) return 0;

        $failed = 0;
        $repository = new AIPS_Data_Management_Repository();
        $tables = self::get_full_table_names();

        foreach ($data as $key => $rows) {
            if (empty($rows)) continue;
            if (!isset($tables[$key])) continue;

            $table_name = $tables[$key];

            foreach ($rows as $row) {
                if (!$repository->insert_row($table_name, $row)) {
                    $failed++;
                }
            }
        }

        return $failed;
    }

    public function ajax_repair_db() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }
        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::error('Unauthorized');
        }

        self::install_tables();
        AIPS_Ajax_Response::success(array('message' => 'Database tables repaired successfully.'));
    }

    /**
     * AJAX: Normalize legacy date/time storage and backfill missing next-run values.
     *
     * @return void
     */
    public function ajax_fix_datetime_values() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }
        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::error('Unauthorized');
        }

        $summary = ( new AIPS_Date_Time_DB_Repair() )->run();

        AIPS_Ajax_Response::success(
            array(
                'message' => __('Date/time values repaired successfully.', 'ai-post-scheduler'),
                'details' => $summary,
            )
        );
    }

    public function ajax_reinstall_db() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }
        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::error('Unauthorized');
        }

        $backup = isset($_POST['backup']) && $_POST['backup'] === 'true';
        $data = null;

        if ($backup) {
            $data = $this->backup_data();
        }

        $this->drop_tables();
        self::install_tables();

        $failed = ($backup && $data) ? $this->restore_data($data) : 0;
        self::notify_data_replaced();

        if ($failed > 0) {
            AIPS_Ajax_Response::error(sprintf(
                /* translators: %d: number of rows */
                _n(
                    'Database tables were reinstalled, but %d row could not be restored.',
                    'Database tables were reinstalled, but %d rows could not be restored.',
                    $failed,
                    'ai-post-scheduler'
                ),
                $failed
            ));
        }

        AIPS_Ajax_Response::success(array('message' => 'Database tables reinstalled successfully.'));
    }

    public function ajax_wipe_db() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }
        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::error('Unauthorized');
        }

        $this->truncate_tables();
        self::notify_data_replaced();
        AIPS_Ajax_Response::success(array('message' => 'Plugin data wiped successfully.'));
    }

    /**
     * AJAX handler: flush all plugin WP-Cron events and re-register each exactly once.
     *
     * Removes every scheduled instance of every plugin cron hook (handles
     * cases where duplicate/stacked events have accumulated), then schedules
     * each hook once with its configured recurrence.
     *
     * @return void
     */
    public function ajax_flush_cron_events() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }
        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::error(__('Unauthorized', 'ai-post-scheduler'));
        }

        $cron_events    = AI_Post_Scheduler::get_cron_events();
        $cron_manager   = AIPS_Container::get_instance()->make(AIPS_Cron_Manager::class);
        $unscheduled    = array();
        $rescheduled    = array();
        $failed         = array();

        foreach ($cron_events as $hook => $config) {
            $schedule = isset($config['schedule']) ? $config['schedule'] : 'hourly';
            $label    = isset($config['label']) ? $config['label'] : $hook;

            // Remove all existing instances of this hook from the cron table.
            $cron_manager->unschedule_all_for_hook($hook);
            $unscheduled[] = $label;

            // Re-register exactly once. Use a 60-second offset to avoid an
            // immediate burst of AI calls right after flushing.
            if ($cron_manager->schedule_recurring($hook, $schedule, time() + 60)) {
                $rescheduled[] = $label;
            } else {
                $failed[] = $label;
            }
        }

        if (!empty($failed)) {
            AIPS_Ajax_Response::error(array(
                'message' => sprintf(
                    /* translators: %s: comma-separated hook labels that failed to reschedule */
                    __('Cron events flushed but some hooks could not be rescheduled: %s', 'ai-post-scheduler'),
                    implode(', ', $failed)
                ),
                'details' => array(
                    'unscheduled' => $unscheduled,
                    'rescheduled' => $rescheduled,
                    'failed'      => $failed,
                ),
            ));
            return;
        }

        AIPS_Ajax_Response::success(array(
            'message' => sprintf(
                /* translators: %d: number of cron hooks flushed and rescheduled */
                _n(
                    '%d WP-Cron event flushed and rescheduled successfully.',
                    '%d WP-Cron events flushed and rescheduled successfully.',
                    count($rescheduled),
                    'ai-post-scheduler'
                ),
                count($rescheduled)
            ),
            'details' => array(
                'unscheduled' => $unscheduled,
                'rescheduled' => $rescheduled,
            ),
        ));
    }

    /**
     * Parse column names from CREATE TABLE SQL statement
     *
     * @param string $sql CREATE TABLE SQL statement
     * @return array Column names
     */
    public static function parse_columns_from_sql($sql) {
        $columns = array();

        // Extract content between CREATE TABLE ... ( and the closing )
        if (preg_match('/CREATE TABLE[^(]+\((.+)\)/s', $sql, $matches)) {
            $table_def = $matches[1];

            // Split by lines and process each
            $lines = explode("\n", $table_def);
            foreach ($lines as $line) {
                $line = trim($line);

                // Skip empty lines, PRIMARY KEY, KEY, UNIQUE KEY lines
                if (empty($line) ||
                    stripos($line, 'PRIMARY KEY') !== false ||
                    preg_match('/^KEY\s+/i', $line) ||
                    stripos($line, 'UNIQUE KEY') !== false) {
                    continue;
                }

                // Extract column name (first word after trimming)
                if (preg_match('/^`?(\w+)`?\s+/', $line, $col_matches)) {
                    $columns[] = $col_matches[1];
                }
            }
        }

        return $columns;
    }

    /**
     * Get expected columns for each table by parsing the schema
     *
     * @return array Associative array of table_name => array of column names
     */
    public static function get_expected_columns() {
        $instance = new self();
        $schema = $instance->get_schema();
        $expected = array();

        foreach ($schema as $sql) {
            // Extract table name
            if (preg_match('/CREATE TABLE\s+(\S+)\s*\(/i', $sql, $matches)) {
                $full_table_name = $matches[1];
                // Remove $wpdb->prefix to get just the table name
                global $wpdb;
                $table_name = str_replace($wpdb->prefix, '', $full_table_name);

                $expected[$table_name] = self::parse_columns_from_sql($sql);
            }
        }

        return $expected;
    }

    /**
     * Seed default data for prompt sections and article structures
     * Only inserts if data doesn't already exist (idempotent)
     */
    private static function seed_default_data() {
        global $wpdb;
        $tables = self::get_full_table_names();
        $table_sections = $tables['aips_prompt_sections'];
        $table_structures = $tables['aips_article_structures'];
        $table_post_slices = $tables['aips_post_slices'];

        // Seed default prompt sections
        $default_sections = array(
            array(
                'name' => 'Introduction',
                'section_key' => 'introduction',
                'description' => 'Opening paragraph that hooks the reader',
                'content' => 'Write an engaging introduction that captures attention and clearly states what the article will cover.',
            ),
            array(
                'name' => 'Prerequisites',
                'section_key' => 'prerequisites',
                'description' => 'Required knowledge or tools',
                'content' => 'List any prerequisites, required tools, or background knowledge needed.',
            ),
            array(
                'name' => 'Step-by-Step Instructions',
                'section_key' => 'steps',
                'description' => 'Detailed procedural steps',
                'content' => 'Provide clear, numbered step-by-step instructions with explanations.',
            ),
            array(
                'name' => 'Code Examples',
                'section_key' => 'examples',
                'description' => 'Practical code samples',
                'content' => 'Include relevant code examples with explanations of how they work.',
            ),
            array(
                'name' => 'Tips and Best Practices',
                'section_key' => 'tips',
                'description' => 'Expert advice and recommendations',
                'content' => 'Share helpful tips, best practices, and common pitfalls to avoid.',
            ),
            array(
                'name' => 'Troubleshooting',
                'section_key' => 'troubleshooting',
                'description' => 'Common issues and solutions',
                'content' => 'Address common problems readers might encounter and provide solutions.',
            ),
            array(
                'name' => 'Conclusion',
                'section_key' => 'conclusion',
                'description' => 'Wrap-up and next steps',
                'content' => 'Summarize key points and suggest next steps or related topics.',
            ),
            array(
                'name' => 'Resources',
                'section_key' => 'resources',
                'description' => 'Additional learning materials',
                'content' => 'Provide links to documentation, further reading, or related resources.',
            ),
        );

        foreach ($default_sections as $section) {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $table_sections WHERE section_key = %s",
                $section['section_key']
            ));

            if (!$exists) {
                $wpdb->insert($table_sections, $section);
            }
        }

        $default_post_slices = array(
            'beginner onboarding',
            'tool selection',
            'prompt design',
            'memory patterns',
            'agent orchestration',
            'human-in-the-loop approval',
            'failure modes',
            'observability',
            'security and permissions',
            'testing and evaluation',
            'cost control',
            'real business use cases',
            'build vs buy',
            'multi-agent coordination',
            'production rollout mistakes',
        );

        foreach ($default_post_slices as $index => $slice_name) {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $table_post_slices WHERE name = %s",
                $slice_name
            ));

            if (!$exists) {
                $now = AIPS_DateTime::now()->timestamp();
                $wpdb->insert(
                    $table_post_slices,
                    array(
                        'name' => $slice_name,
                        'description' => '',
                        'sort_order' => $index + 1,
                        'is_active' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ),
                    array('%s', '%s', '%d', '%d', '%d', '%d')
                );
            }
        }

        // Seed default article structures
        $default_structures = array(
            array(
                'name' => 'How-To Guide',
                'description' => 'Step-by-step guide for accomplishing a specific task',
                'structure_data' => wp_json_encode(array(
                    'sections' => array('introduction', 'prerequisites', 'steps', 'tips', 'troubleshooting', 'conclusion'),
                    'prompt_template' => "Write a comprehensive how-to guide about {{topic}}.\n\n{{section:introduction}}\n\n{{section:prerequisites}}\n\n{{section:steps}}\n\n{{section:tips}}\n\n{{section:troubleshooting}}\n\n{{section:conclusion}}",
                )),
            ),
            array(
                'name' => 'Tutorial',
                'description' => 'In-depth educational content with practical examples',
                'structure_data' => wp_json_encode(array(
                    'sections' => array('introduction', 'prerequisites', 'examples', 'steps', 'tips', 'resources', 'conclusion'),
                    'prompt_template' => "Create a detailed tutorial on {{topic}}.\n\n{{section:introduction}}\n\n{{section:prerequisites}}\n\n{{section:examples}}\n\n{{section:steps}}\n\n{{section:tips}}\n\n{{section:resources}}\n\n{{section:conclusion}}",
                )),
            ),
            array(
                'name' => 'Library Reference',
                'description' => 'Technical documentation for a library or API',
                'structure_data' => wp_json_encode(array(
                    'sections' => array('introduction', 'prerequisites', 'examples', 'resources'),
                    'prompt_template' => "Write technical reference documentation for {{topic}}.\n\n{{section:introduction}}\n\n{{section:prerequisites}}\n\n{{section:examples}}\n\nInclude comprehensive API documentation with parameter descriptions, return values, and usage examples.\n\n{{section:resources}}",
                )),
            ),
            array(
                'name' => 'Listicle',
                'description' => 'List-based article with multiple items or tips',
                'structure_data' => wp_json_encode(array(
                    'sections' => array('introduction', 'conclusion'),
                    'prompt_template' => "Write a comprehensive listicle about {{topic}}.\n\n{{section:introduction}}\n\nPresent the main content as a numbered or bulleted list with detailed explanations for each item.\n\n{{section:conclusion}}",
                )),
            ),
            array(
                'name' => 'Case Study',
                'description' => 'Real-world example with analysis and insights',
                'structure_data' => wp_json_encode(array(
                    'sections' => array('introduction', 'examples', 'conclusion'),
                    'prompt_template' => "Write a detailed case study about {{topic}}.\n\n{{section:introduction}}\n\nProvide background context and the problem/challenge being addressed.\n\n{{section:examples}}\n\nAnalyze the results, lessons learned, and key takeaways.\n\n{{section:conclusion}}",
                )),
            ),
            array(
                'name' => 'Opinion/Editorial',
                'description' => 'Thought leadership or opinion piece',
                'structure_data' => wp_json_encode(array(
                    'sections' => array('introduction', 'tips', 'conclusion'),
                    'prompt_template' => "Write an opinion piece or editorial about {{topic}}.\n\n{{section:introduction}}\n\nPresent your main arguments with supporting evidence and examples.\n\n{{section:tips}}\n\nAddress counterarguments or alternative perspectives.\n\n{{section:conclusion}}",
                )),
            ),
        );

        foreach ($default_structures as $structure) {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $table_structures WHERE name = %s",
                $structure['name']
            ));

            if (!$exists) {
                $wpdb->insert($table_structures, $structure);
                $exists = $wpdb->insert_id;
            }

            if ($structure['name'] === 'How-To Guide' && false === get_option('aips_default_article_structure_id', null)) {
                update_option('aips_default_article_structure_id', absint($exists));
            }
        }
    }
}

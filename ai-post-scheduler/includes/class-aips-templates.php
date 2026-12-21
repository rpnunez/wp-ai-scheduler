<?php
if (!defined('ABSPATH')) {
    exit;
}

class AIPS_Templates {
    
    private $table_name;
    
    /**
     * @var AIPS_Template_Repository Repository for database operations
     */
    private $repository;
    
    /**
     * @var AIPS_Schedule_Repository Repository for schedule database operations
     */
    private $schedule_repository;
    
    /**
     * @var AIPS_Interval_Calculator Handles schedule interval calculations
     */
    private $interval_calculator;
    
    public function __construct() {
        global $wpdb;
        $this->table_name          = $wpdb->prefix . 'aips_templates';
        $this->repository          = new AIPS_Template_Repository();
        $this->schedule_repository = new AIPS_Schedule_Repository();
        $this->interval_calculator = new AIPS_Interval_Calculator();
    }
    
    public function get_all($active_only = false) {
        return $this->repository->get_all($active_only);
    }
    
    public function get($id) {
        return $this->repository->get_by_id($id);
    }
    
    public function save($data) {
        $allowed_sources = array('ai_prompt', 'unsplash', 'media_library');
        $selected_source = isset($data['featured_image_source']) ? sanitize_text_field($data['featured_image_source']) : 'ai_prompt';
        $featured_image_source = in_array($selected_source, $allowed_sources, true) ? $selected_source : 'ai_prompt';

        $media_ids = '';
        if (!empty($data['featured_image_media_ids'])) {
            $parsed_ids = array_filter(array_map('absint', explode(',', $data['featured_image_media_ids'])));
            if (!empty($parsed_ids)) {
                $media_ids = implode(',', array_unique($parsed_ids));
            }
        }

        $template_data = array(
            'name' => sanitize_text_field($data['name']),
            'description' => isset($data['description']) ? sanitize_textarea_field($data['description']) : '',
            'prompt_template' => wp_kses_post($data['prompt_template']),
            'title_prompt' => isset($data['title_prompt']) ? sanitize_text_field($data['title_prompt']) : '',
            'slug_prompt' => isset($data['slug_prompt']) ? sanitize_textarea_field($data['slug_prompt']) : '',
            'voice_id' => isset($data['voice_id']) ? absint($data['voice_id']) : null,
            'post_quantity' => isset($data['post_quantity']) ? absint($data['post_quantity']) : 1,
            'image_prompt' => isset($data['image_prompt']) ? wp_kses_post($data['image_prompt']) : '',
            'generate_featured_image' => isset($data['generate_featured_image']) ? (int) $data['generate_featured_image'] : 0,
            'generate_slug' => isset($data['generate_slug']) ? (int) $data['generate_slug'] : 0,
            'featured_image_source' => $featured_image_source,
            'featured_image_unsplash_keywords' => isset($data['featured_image_unsplash_keywords']) ? sanitize_textarea_field($data['featured_image_unsplash_keywords']) : '',
            'featured_image_media_ids' => $media_ids,
            'post_status' => sanitize_text_field($data['post_status']),
            'post_category' => isset($data['post_category']) ? $data['post_category'] : array(),
            'post_tags' => isset($data['post_tags']) ? sanitize_text_field($data['post_tags']) : '',
            'post_author' => isset($data['post_author']) ? absint($data['post_author']) : get_current_user_id(),
            'include_sources' => isset($data['include_sources']) ? (filter_var($data['include_sources'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : 0,
            'source_group_ids' => isset($data['source_group_ids']) ? sanitize_text_field($data['source_group_ids']) : wp_json_encode(array()),
            'affiliate_links_enabled' => isset($data['affiliate_links_enabled']) ? (filter_var($data['affiliate_links_enabled'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : 0,
            'affiliate_link_override_id' => isset($data['affiliate_link_override_id']) ? absint($data['affiliate_link_override_id']) : 0,
            'is_active' => isset($data['is_active']) ? (filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : 0,
        );
        
        // Forwarded only when supplied, so an update without it keeps the saved profile.
        if (isset($data['ad_slot_profile_id'])) {
            $template_data['ad_slot_profile_id'] = absint($data['ad_slot_profile_id']);
        }

        // post_type is write-once: only forwarded when the caller supplied it
        // (the controller only does so when creating a new template).
        if (isset($data['post_type'])) {
            $template_data['post_type'] = sanitize_key($data['post_type']);
        }

        if (!empty($data['id'])) {
            $this->repository->update(absint($data['id']), $template_data);
            return absint($data['id']);
        } else {
            return $this->repository->create($template_data);
        }
    }
    
    public function delete($id) {
        return $this->repository->delete($id);
    }
    
    public function get_pending_stats($template_id) {
        $schedules = $this->schedule_repository->get_active_schedules_by_template($template_id);

        $stats = array(
            'today' => 0,
            'week' => 0,
            'month' => 0
        );

        if (empty($schedules)) {
            return $stats;
        }

        // Use AIPS_DateTime for consistent UTC-first timestamp handling
        $now = AIPS_DateTime::now()->timestamp();
        $today_end = AIPS_DateTime::now()->advance('today 23:59:59')->timestamp();
        $week_end = AIPS_DateTime::now()->advance('+7 days')->timestamp();
        $month_end = AIPS_DateTime::now()->advance('+30 days')->timestamp();

        foreach ($schedules as $schedule) {
            $cursor = $this->normalize_schedule_timestamp($schedule->next_run);
            // Zero means "unset"/legacy default in DB schema; skip those rows.
            if ($cursor <= 0) {
                continue;
            }
            $frequency = $schedule->frequency;

            // Limit iterations to prevent infinite loops or excessive processing
            $max_iterations = 100;
            $i = 0;

            while ($cursor <= $month_end && $i < $max_iterations) {
                if ($cursor < $now) {
                    // Skip past events that haven't run yet but update cursor?
                    // Actually if next_run is in past, it will run next cron.
                    // So count it as imminent.
                }

                if ($cursor <= $today_end) {
                    $stats['today']++;
                }

                if ($cursor <= $week_end) {
                    $stats['week']++;
                }

                if ($cursor <= $month_end) {
                    $stats['month']++;
                } else {
                    break;
                }

                if ($frequency === 'once') {
                    break;
                }

                // Calculate next run
                $cursor = $this->calculate_next_run($frequency, $cursor);
                $i++;
            }
        }

        return $stats;
    }

    public function get_all_pending_stats() {
        $cached_stats = get_transient('aips_pending_schedule_stats');
        if ($cached_stats !== false) {
            return $cached_stats;
        }

        // Get all active schedules ordered by template_id via repository
        // OPTIMIZATION: Only select necessary columns to reduce memory usage (Bolt)
        $schedules = $this->schedule_repository->get_active_schedules();

        $stats = array();
        if (empty($schedules)) {
            set_transient('aips_pending_schedule_stats', $stats, HOUR_IN_SECONDS);
            return $stats;
        }

        $now = AIPS_DateTime::now();
        $today_end = $now->toSiteTimezone()->advance('tomorrow')->advance('-1 second')->toUtc()->timestamp();
        $week_end = $now->advance('+7 days')->timestamp();
        $month_end = $now->advance('+30 days')->timestamp();

        foreach ($schedules as $schedule) {
            $tid = $schedule->template_id;
            if (!isset($stats[$tid])) {
                $stats[$tid] = array('today' => 0, 'week' => 0, 'month' => 0);
            }

            $cursor = $this->normalize_schedule_timestamp($schedule->next_run);
            // Zero means "unset"/legacy default in DB schema; skip those rows.
            if ($cursor <= 0) {
                continue;
            }
            $frequency = $schedule->frequency;

            // Limit iterations to prevent infinite loops or excessive processing
            $max_iterations = 100;
            $i = 0;

            while ($cursor <= $month_end && $i < $max_iterations) {
                // If cursor is in the past, it's considered imminent (Today)
                if ($cursor <= $today_end) {
                    $stats[$tid]['today']++;
                }

                if ($cursor <= $week_end) {
                    $stats[$tid]['week']++;
                }

                if ($cursor <= $month_end) {
                    $stats[$tid]['month']++;
                } else {
                    break;
                }

                if ($frequency === 'once') {
                    break;
                }

                // Calculate next run
                $cursor = $this->calculate_next_run($frequency, $cursor);
                $i++;
            }
        }

        set_transient('aips_pending_schedule_stats', $stats, HOUR_IN_SECONDS);
        return $stats;
    }

    private function calculate_next_run($frequency, $base_time) {
        // The occurrence strictly after $base_time. calculate_next_run() is
        // not usable here: it takes a timestamp (a datetime string is read as
        // "now") and returns a future base unchanged, so the stats loops never
        // advanced and every schedule counted up to their iteration cap.
        $base_time = (int) $base_time;
        $next_run  = $this->interval_calculator->calculate_next_occurrence_after(
            $frequency,
            $base_time,
            $base_time + 1
        );

        return $this->normalize_schedule_timestamp($next_run);
    }

    private function normalize_schedule_timestamp($value) {
        if (is_numeric($value)) {
            return (int) $value;
        }

        $date_time = AIPS_DateTime::fromMysqlOrNull((string) $value);
        return $date_time ? $date_time->timestamp() : 0;
    }
    

	/** Filter the full Studio list before limiting the number of rendered rows. */
	public static function list_page($templates, $categories, $campaigns, $mappings, $filters, $page) {
		$per_page = 50;
		$matches = array_filter($templates, static function ($template) use ($categories, $campaigns, $mappings, $filters) {
			$ids = $mappings[$template->id] ?? array();
			if ($filters['campaign'] && !in_array($filters['campaign'], $ids)) {
				return false;
			}
			if ($filters['status'] !== '' && (bool) $template->is_active !== ('active' === $filters['status'])) {
				return false;
			}
			if (!$filters['category'] && '' === $filters['search']) {
				return true;
			}
			$terms = AIPS_Template_Data::parse_post_categories($template->post_category ?? null);
			if ($filters['category'] && !in_array($filters['category'], $terms)) {
				return false;
			}
			$labels = array($template->name);
			foreach ($terms as $term) {
				$labels[] = $categories[$term] ?? '';
			}
			foreach ($ids as $id) {
				$labels[] = $campaigns[$id]->name ?? '';
			}
			return false !== stripos(implode(' ', $labels), $filters['search']);
		});
		$total = count($matches);
		$pages = max(1, (int) ceil($total / $per_page));
		$page = max(1, min($page, $pages));
		return array(array_slice($matches, ($page - 1) * $per_page, $per_page), $total, $page, $pages);
	}

    public function render_page() {
        $templates = $this->get_all();
        $categories = get_categories(array('hide_empty' => false));
		$has_templates = !empty($templates);
		$campaigns_repo = AIPS_Campaigns_Repository::instance();
		$campaign_options = $campaigns_repo->get_campaign_filter_options();
		$campaign_map = array_column($campaign_options, null, 'id');
		$template_campaign_map = $campaigns_repo->get_template_campaign_mappings();
		$category_name_map = wp_list_pluck($categories, 'name', 'term_id');
		$status = sanitize_key(wp_unslash($_GET['tpl_status'] ?? ''));
		$filters = array(
			'campaign' => absint($_GET['tpl_campaign'] ?? 0),
			'category' => absint($_GET['tpl_category'] ?? 0),
			'status'   => in_array($status, array('active', 'inactive'), true) ? $status : '',
			'search'   => sanitize_text_field(wp_unslash($_GET['tpl_search'] ?? '')),
		);
		list($templates, $template_count, $current_page, $total_pages) = self::list_page(
			$templates, $category_name_map, $campaign_map, $template_campaign_map, $filters, absint($_GET['tpl_page'] ?? 1)
		);
		$all_generated_counts = $templates ? AIPS_History_Analytics_Repository::instance()->get_all_template_stats(wp_list_pluck($templates, 'id')) : array();
		$all_pending_stats = $templates ? $this->get_all_pending_stats() : array();
        $users = get_users(array('role__in' => array('administrator', 'editor', 'author')));
        $selectable_post_types = AIPS_Utilities::get_selectable_post_types();

        include AIPS_PLUGIN_DIR . 'templates/admin/templates.php';
    }
}

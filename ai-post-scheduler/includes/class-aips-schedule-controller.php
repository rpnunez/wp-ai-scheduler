<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Schedule_Controller {

    private $scheduler;

    /**
     * @var AIPS_Schedule_Repository_Interface
     */
    private $schedule_repository;

    /**
     * @var AIPS_History_Repository_Interface
     */
    private $history_repository;

    /**
     * @var AIPS_Cron_Manager
     */
    private $cron_manager;

    public function __construct(
        $scheduler = null,
        ?AIPS_Schedule_Repository_Interface $schedule_repository = null,
        ?AIPS_History_Repository_Interface $history_repository = null,
        ?AIPS_Cron_Manager $cron_manager = null
    ) {
        $container = AIPS_Container::get_instance();
        $this->scheduler           = $scheduler ?: $container->makeIfExists(AIPS_Scheduler::class, function() {
            return new AIPS_Scheduler();
        });
        $this->schedule_repository = $schedule_repository ?: $container->makeIfExists(AIPS_Schedule_Repository_Interface::class, function() {
            return new AIPS_Schedule_Repository();
        });
        $this->history_repository  = $history_repository ?: $container->makeIfExists(AIPS_History_Repository_Interface::class, function() {
            return new AIPS_History_Repository();
        });
        $this->cron_manager        = $cron_manager ?: ( $container->has( AIPS_Cron_Manager::class ) ? $container->make( AIPS_Cron_Manager::class ) : new AIPS_Cron_Manager() );

        add_action('wp_ajax_aips_save_schedule', array($this, 'ajax_save_schedule'));
        add_action('wp_ajax_aips_delete_schedule', array($this, 'ajax_delete_schedule'));
        add_action('wp_ajax_aips_toggle_schedule', array($this, 'ajax_toggle_schedule'));
        add_action('wp_ajax_aips_run_now', array($this, 'ajax_run_now'));
        add_action('wp_ajax_aips_bulk_delete_schedules', array($this, 'ajax_bulk_delete_schedules'));
        add_action('wp_ajax_aips_bulk_toggle_schedules', array($this, 'ajax_bulk_toggle_schedules'));
        add_action('wp_ajax_aips_bulk_run_now_schedules', array($this, 'ajax_bulk_run_now_schedules'));
        add_action('wp_ajax_aips_get_schedules_post_count', array($this, 'ajax_get_schedules_post_count'));
        add_action('wp_ajax_aips_get_schedule_history', array($this, 'ajax_get_schedule_history'));

        // Unified schedule endpoints (all types)
        add_action('wp_ajax_aips_unified_run_now', array($this, 'ajax_unified_run_now'));
        add_action('wp_ajax_aips_unified_toggle', array($this, 'ajax_unified_toggle'));
        add_action('wp_ajax_aips_unified_bulk_toggle', array($this, 'ajax_unified_bulk_toggle'));
        add_action('wp_ajax_aips_unified_bulk_run_now', array($this, 'ajax_unified_bulk_run_now'));
        add_action('wp_ajax_aips_unified_bulk_delete', array($this, 'ajax_unified_bulk_delete'));
        add_action('wp_ajax_aips_get_unified_schedule_history', array($this, 'ajax_get_unified_schedule_history'));
        add_action('wp_ajax_aips_get_schedule_details', array($this, 'ajax_get_schedule_details'));
        add_action('wp_ajax_aips_get_schedule_status_read_model', array($this, 'ajax_get_schedule_status_read_model'));
        add_action('wp_ajax_aips_reset_schedule_circuit', array($this, 'ajax_reset_schedule_circuit'));
        add_action('wp_ajax_aips_resume_schedule_batch', array($this, 'ajax_resume_schedule_batch'));
        add_action('wp_ajax_aips_catchup_preview', array($this, 'ajax_catchup_preview'));
        add_action('wp_ajax_aips_catchup_run', array($this, 'ajax_catchup_run'));
        add_action('wp_ajax_aips_catchup_skip', array($this, 'ajax_catchup_skip'));
    }

    public function ajax_get_schedule_status_read_model() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }
        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::error(__('Unauthorized.', 'ai-post-scheduler'));
        }

        $cache = AIPS_Cache_Factory::make();
        $cache_key = 'aips_schedule_status_strip_v2';
        $cached = $cache->get($cache_key);
        if (is_array($cached)) {
            AIPS_Ajax_Response::success($cached);
        }

        $families = array(
            AIPS_Unified_Schedule_Service::TYPE_TEMPLATE => 'aips_generate_scheduled_posts',
            AIPS_Unified_Schedule_Service::TYPE_AUTHOR_TOPIC => 'aips_generate_author_topics',
            AIPS_Unified_Schedule_Service::TYPE_AUTHOR_POST => 'aips_generate_author_posts',
        );

        $next_runs = array();
        foreach ($families as $family => $hook) {
            $next_runs[$family] = $this->cron_manager->next_scheduled($hook) ?: null;
        }

        $queue_hooks = array(
            'aips_process_schedule_batch',
            'aips_process_author_topics_slice',
            'aips_retry_failed_author_slices_topics',
            'aips_process_author_post_slice',
            'aips_retry_failed_author_slices_posts',
            'aips_job_tick',
            'aips_process_author_embeddings',
            'aips_index_posts_batch',
        );
        $queue_depth = array_fill_keys($queue_hooks, 0);
        $queue_timeline = array();
        $now = time();
        $next_24h = $now + DAY_IN_SECONDS;
        $cron = _get_cron_array();
        if (is_array($cron)) {
            foreach ($cron as $timestamp => $hooks) {
                if ((int) $timestamp > $next_24h) {
                    continue;
                }
                foreach ($queue_hooks as $hook) {
                    if (!isset($hooks[$hook])) {
                        continue;
                    }
                    $count = is_array($hooks[$hook]) ? count($hooks[$hook]) : 0;
                    $queue_depth[$hook] += $count;
                    $queue_timeline[] = array(
                        'hook' => $hook,
                        'timestamp' => (int) $timestamp,
                        'count' => $count,
                    );
                }
            }
        }

        if ( function_exists( 'as_get_scheduled_actions' ) ) {
            foreach ( $queue_hooks as $hook ) {
                $as_actions = as_get_scheduled_actions( array(
                    'hook'     => $hook,
                    'status'   => 'pending',
                    'per_page' => 100,
                ) );
                if ( is_array( $as_actions ) ) {
                    $as_count = count( $as_actions );
                    $queue_depth[$hook] += $as_count;
                    foreach ( $as_actions as $action ) {
                        if ( is_object( $action ) && method_exists( $action, 'get_schedule' ) ) {
                            $sched = $action->get_schedule();
                            if ( $sched && method_exists( $sched, 'get_date' ) && $sched->get_date() ) {
                                $action_time = $sched->get_date()->getTimestamp();
                                if ( $action_time <= $next_24h ) {
                                    $queue_timeline[] = array(
                                        'hook'      => $hook,
                                        'timestamp' => (int) $action_time,
                                        'count'     => 1,
                                    );
                                }
                            }
                        }
                    }
                }
            }
        }

        // Build schedule timeline from the same unified source the table uses,
        // so the strip matches "Next Run" values shown to operators.
        $unified_service = new AIPS_Unified_Schedule_Service();
        $all_schedules = $unified_service->get_all_grouped('', false);
        $timeline = array();
        $active_schedules = 0;
        $overdue_schedules = 0;

        foreach ($all_schedules as $schedule) {
            $is_active = !empty($schedule['is_active']) && empty($schedule['campaign_on_hold']);
            if ($is_active) {
                $active_schedules++;
            }

            $next_run = isset($schedule['next_run']) ? (int) $schedule['next_run'] : 0;
            if (!$is_active || $next_run <= 0) {
                continue;
            }

            if ($next_run < $now) {
                $overdue_schedules++;
                continue;
            }

            if ($next_run > $next_24h) {
                continue;
            }

            $timeline[] = array(
                'id' => isset($schedule['id']) ? (int) $schedule['id'] : 0,
                'type' => isset($schedule['type']) ? (string) $schedule['type'] : '',
                'title' => isset($schedule['title']) ? sanitize_text_field((string) $schedule['title']) : '',
                'cron_hook' => isset($schedule['cron_hook']) ? (string) $schedule['cron_hook'] : '',
                'timestamp' => $next_run,
            );
        }

        usort($timeline, function ($a, $b) {
            return (int) $a['timestamp'] - (int) $b['timestamp'];
        });

        $job_repo    = AIPS_Container::get_instance()->get_job_repository();
        $bulk_counts = $job_repo->get_status_counts(array('pending', 'running', 'failed'));
        if (isset($bulk_counts['running'])) {
            $bulk_counts['processing'] = $bulk_counts['running'];
        }

        $last_success = array();
        foreach ($families as $family => $hook) {
            $runs = $this->history_repository->get_history(array(
                'creation_method' => $family,
                'status' => 'completed',
                'per_page' => 1,
            ));
            $last_success[$family] = !empty($runs[0]->completed_at) ? (int) $runs[0]->completed_at : null;
        }

        // Get rate limiter status
        $rate_limiter_status = array(
            'enabled' => false,
            'remaining' => 0,
            'max_requests' => 0,
        );
        if (class_exists('AIPS_Resilience_Service')) {
            $resilience_service = new AIPS_Resilience_Service();
            if (method_exists($resilience_service, 'get_rate_limiter_status')) {
                $rate_limiter_status = $resilience_service->get_rate_limiter_status();
            }
        }

        $payload = array(
            'next_runs' => $next_runs,
            'timeline' => $timeline,
            'queue_timeline' => $queue_timeline,
            'queue_depth' => $queue_depth,
            'bulk_jobs' => $bulk_counts,
            'schedule_counts' => array(
                'active' => $active_schedules,
                'upcoming_24h' => count($timeline),
                'overdue' => $overdue_schedules,
            ),
            'last_success' => $last_success,
            'retry_pending' => ($queue_depth['aips_retry_failed_author_slices_topics'] + $queue_depth['aips_retry_failed_author_slices_posts']) > 0,
            'last_error' => $bulk_counts['failed'] > 0,
            'rate_limiter' => $rate_limiter_status,
            'quick_links' => array(
                'history' => AIPS_Admin_Menu_Helper::get_page_url('history'),
                'notifications' => AIPS_Admin_Menu_Helper::get_page_url('settings', array('tab' => 'notifications')),
                'system_status' => AIPS_Admin_Menu_Helper::get_page_url('system-status'),
            ),
        );

        $cache->set($cache_key, $payload, 60);
        AIPS_Ajax_Response::success($payload);
    }

    /**
     * Build the generated-post preview payload used by the Templates run-now modal.
     *
     * @param array $post_ids Generated post IDs.
     * @return array<int, array<string, mixed>>
     */
    private function get_generated_post_modal_data($post_ids) {
        $posts = array();

        if (!empty($post_ids) && function_exists('_prime_post_caches')) {
            _prime_post_caches(array_unique(array_filter(array_map('intval', $post_ids))), false, true);
        }

        foreach ($post_ids as $post_id) {
            $post_id = absint($post_id);

            if (!$post_id) {
                continue;
            }

            $post = get_post($post_id);

            if (!$post instanceof WP_Post) {
                continue;
            }

            $title = get_the_title($post_id);
            if ('' === trim($title)) {
                $title = __('(no title)', 'ai-post-scheduler');
            }

            $excerpt = wp_strip_all_tags(get_the_excerpt($post));
            if ('' === trim($excerpt)) {
                $excerpt = __('No excerpt available.', 'ai-post-scheduler');
            }

            $content_snippet = wp_trim_words(
                wp_strip_all_tags((string) $post->post_content),
                28,
                '...'
            );

            if ('' === trim($content_snippet)) {
                $content_snippet = __('No content available.', 'ai-post-scheduler');
            }

            $view_url = 'publish' === $post->post_status
                ? get_permalink($post_id)
                : get_preview_post_link($post);

            if (!$view_url) {
                $view_url = get_edit_post_link($post_id, 'raw');
            }

            $posts[] = array(
                'id'              => $post_id,
                'title'           => $title,
                'excerpt'         => $excerpt,
                'content_snippet' => $content_snippet,
                'post_content'    => wpautop(wp_kses_post((string) $post->post_content)),
                'edit_url'        => esc_url_raw(get_edit_post_link($post_id, 'raw')),
                'view_url'        => esc_url_raw($view_url),
            );
        }

        return $posts;
    }

    /**
     * Record a bulk slicing notice in history.
     *
     * @param string $history_type History container type.
     * @param string $message      Human-readable message.
     * @param array  $context      Structured context payload.
     * @return void
     */
    private function log_bulk_slicing_notice($history_type, $message, $context = array()) {
        $history_service = new AIPS_History_Service($this->history_repository);
        $history = $history_service->create($history_type, array(
            'creation_method' => $history_type,
            'user_id'         => get_current_user_id(),
            'source'          => 'manual_ui',
        ));

        if (!$history) {
            return;
        }

        $history->record(
            'activity',
            $message,
            array(
                'event_type'   => 'bulk_slicing_notice',
                'event_status' => 'success',
            ),
            null,
            $context
        );
        $history->complete_success();
    }

    public function ajax_save_schedule() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $data = array(
            'id' => isset($_POST['schedule_id']) ? absint($_POST['schedule_id']) : 0,
            'template_id' => isset($_POST['template_id']) ? absint($_POST['template_id']) : 0,
            'title' => isset($_POST['schedule_title']) ? sanitize_text_field(wp_unslash($_POST['schedule_title'])) : '',
            'frequency' => isset($_POST['frequency']) ? sanitize_text_field(wp_unslash($_POST['frequency'])) : 'daily',
            'start_time' => isset($_POST['start_time']) ? sanitize_text_field(wp_unslash($_POST['start_time'])) : null,
            'is_active' => isset($_POST['is_active']) && 1 === absint($_POST['is_active']) ? 1 : 0,
            'topic' => isset($_POST['topic']) ? sanitize_text_field(wp_unslash($_POST['topic'])) : '',
        );

        // Blank means "use the default"; omitted means "leave the saved value alone".
        if (isset($_POST['article_structure_id'])) {
            $data['article_structure_id'] = '' !== $_POST['article_structure_id'] ? absint($_POST['article_structure_id']) : null;
        }
        if (isset($_POST['rotation_pattern'])) {
            $data['rotation_pattern'] = '' !== $_POST['rotation_pattern'] ? sanitize_text_field(wp_unslash($_POST['rotation_pattern'])) : null;
        }

		if (isset($_POST['schedule_subject_policy'])) {
			$data['schedule_subject_policy'] = AIPS_Subject_Run::clean(wp_unslash($_POST['schedule_subject_policy']));
		}
        // Omitted means "leave the saved override alone" (see AIPS_Scheduler::save_schedule()).
        if (isset($_POST['ad_slot_profile_id'])) {
            $data['ad_slot_profile_id'] = absint($_POST['ad_slot_profile_id']);
        }

        // Omitted means "leave the saved campaign alone"; 0 detaches the schedule.
        if (isset($_POST['campaign_id'])) {
            $data['campaign_id'] = absint($_POST['campaign_id']);
        }

        if (empty($data['template_id']) && !AIPS_Campaign_Schedule_Plan::is_campaign_pattern($data['rotation_pattern'] ?? null)) {
            AIPS_Ajax_Response::error(__('Please select a template.', 'ai-post-scheduler'));
        }

        if (!empty($data['campaign_id']) && !AIPS_Campaigns_Repository::instance()->get_campaign_by_id($data['campaign_id'])) {
            AIPS_Ajax_Response::error(__('The selected campaign no longer exists.', 'ai-post-scheduler'), 'campaign_not_found', 404);
        }

        if (AIPS_Campaign_Schedule_Plan::is_campaign_pattern($data['rotation_pattern'] ?? null)) {
            $campaign_id = isset($data['campaign_id']) ? $data['campaign_id'] : 0;
            if (!$campaign_id && !empty($data['id'])) {
                $existing = $this->schedule_repository->get_by_id($data['id']);
                $campaign_id = ($existing && !empty($existing->campaign_id)) ? absint($existing->campaign_id) : 0;
            }
            if (!$campaign_id) {
                AIPS_Ajax_Response::error(__('Choose a campaign to run its templates on this schedule.', 'ai-post-scheduler'), 'campaign_required');
            }
        }

        $interval_calculator = new AIPS_Interval_Calculator();
        if (!$interval_calculator->is_valid_frequency($data['frequency'])) {
            AIPS_Ajax_Response::error(__('Invalid frequency selected.', 'ai-post-scheduler'));
        }

        if ($this->is_past_one_time_date($data)) {
            AIPS_Ajax_Response::error(__('That date and time have already passed. Choose a later one.', 'ai-post-scheduler'), 'start_time_in_past');
        }

        $id = $this->scheduler->save_schedule($data);

        if ($id) {
            AIPS_Ajax_Response::success(array(
                'message' => __('Schedule saved successfully.', 'ai-post-scheduler'),
                'schedule_id' => $id
            ));
        } else {
            AIPS_Ajax_Response::error(__('Failed to save schedule.', 'ai-post-scheduler'));
        }
    }

    /**
     * Whether a submitted one-time schedule has a new date that has already passed.
     *
     * A saved date that did not change is accepted, so other fields of a completed
     * or overdue schedule can still be edited.
     *
     * @param array $data Submitted schedule fields.
     * @return bool
     */
    private function is_past_one_time_date(array $data): bool {
        if ('once' !== $data['frequency'] || empty($data['start_time'])) {
            return false;
        }

        try {
            $start = AIPS_DateTime::fromSiteLocal($data['start_time'])->toUtc()->timestamp();
        } catch (\InvalidArgumentException $e) {
            return false;
        }

        // The form sends dates without seconds, so the current minute is not in the past.
        if ($start >= AIPS_DateTime::now()->timestamp() - MINUTE_IN_SECONDS) {
            return false;
        }

        $existing = $data['id'] ? $this->schedule_repository->get_by_id($data['id']) : null;

        return !$existing
            || 'once' !== $existing->frequency
            || intdiv($start, MINUTE_IN_SECONDS) !== intdiv((int) $existing->next_run, MINUTE_IN_SECONDS);
    }

    public function ajax_delete_schedule() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $id = isset($_POST['schedule_id']) ? absint($_POST['schedule_id']) : 0;

        if (!$id) {
            AIPS_Ajax_Response::error(__('Invalid schedule ID.', 'ai-post-scheduler'));
        }

        $schedule = $this->schedule_repository->get_by_id($id);
        if ($schedule && !empty($schedule->campaign_id)) {
            AIPS_Ajax_Response::error(__('This schedule cannot be deleted here because it belongs to a campaign. Delete it from the Campaigns page.', 'ai-post-scheduler'));
        }

        if ($this->schedule_repository->delete($id)) {
            $this->record_schedule_event(AIPS_History_Event_Type::SCHEDULE_DELETED, $id, $schedule, true);
            AIPS_Ajax_Response::success(array(), __('Schedule deleted successfully.', 'ai-post-scheduler'));
        } else {
            $this->record_schedule_event(AIPS_History_Event_Type::SCHEDULE_DELETED, $id, $schedule, false);
            AIPS_Ajax_Response::error(__('Failed to delete schedule.', 'ai-post-scheduler'));
        }
    }

    public function ajax_toggle_schedule() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $id = isset($_POST['schedule_id']) ? absint($_POST['schedule_id']) : 0;
        $is_active = isset($_POST['is_active']) ? absint($_POST['is_active']) : 0;

        if (!$id) {
            AIPS_Ajax_Response::error(__('Invalid schedule ID.', 'ai-post-scheduler'));
        }

        $result = $this->scheduler->toggle_active($id, $is_active);

        if ($result !== false) {
            AIPS_Ajax_Response::success(array(), __('Schedule updated.', 'ai-post-scheduler'));
        } else {
            AIPS_Ajax_Response::error(__('Failed to update schedule.', 'ai-post-scheduler'));
        }
    }

    public function ajax_run_now() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        // If schedule_id is provided, use the scheduler to run the schedule logic
        $schedule_id = isset($_POST['schedule_id']) ? absint($_POST['schedule_id']) : 0;
        if ($schedule_id) {
            $result = $this->scheduler->run_schedule_now($schedule_id);
            if (AIPS_Schedule_Result_Handler::is_duplicate_skip($result)) {
                AIPS_Ajax_Response::success(array(
                    'message'  => $result->get_error_message(),
                    'post_ids' => array(),
                    'edit_url' => '',
                ));
                return;
            }
            if (is_wp_error($result)) {
                AIPS_Ajax_Response::error(array('message' => $result->get_error_message()));
            } elseif (is_array($result) && isset($result['num_batches'])) {
                // Large-batch path returns a dispatch summary, not post IDs.
                AIPS_Ajax_Response::success(array(
                    'message'       => sprintf(
                        /* translators: %d: number of background slices */
                        __('Large batch queued across %d background slices.', 'ai-post-scheduler'),
                        (int) $result['num_batches']
                    ),
                    'batch_queued'  => true,
                    'batch_summary' => $result,
                    'post_ids'      => array(),
                ));
            } else {
                $post_ids = is_array($result) ? $result : array($result);
                $first_post_id = !empty($post_ids) ? $post_ids[0] : 0;
                $edit_url = $first_post_id ? esc_url_raw(get_edit_post_link($first_post_id, 'raw')) : '';

                $msg = sprintf(
                    _n('%d post generated successfully!', '%d posts generated successfully!', count($post_ids), 'ai-post-scheduler'),
                    count($post_ids)
                );

                 AIPS_Ajax_Response::success(array(
                    'message' => $msg,
                    'post_ids' => $post_ids,
                    'edit_url' => $edit_url
                ));
            }
            return;
        }

        $template_id = isset($_POST['template_id']) ? absint($_POST['template_id']) : 0;

        if (!$template_id) {
            AIPS_Ajax_Response::error(__('Invalid template ID.', 'ai-post-scheduler'));
        }

        $templates = new AIPS_Templates();
        $template = $templates->get($template_id);

        if (!$template) {
            AIPS_Ajax_Response::error(__('Template not found.', 'ai-post-scheduler'));
        }

        $voice = null;
        if (!empty($template->voice_id)) {
            $voices = new AIPS_Voices();
            $voice = $voices->get($template->voice_id);
        }

        $quantity = max(1, absint($template->post_quantity ?: 1));

        $post_ids = array();
        $errors = array();

        $generator = new AIPS_Generator();
		$batch_id = wp_generate_uuid4();
        $topic = isset($_POST['topic']) ? sanitize_text_field(wp_unslash($_POST['topic'])) : '';

        for ($i = 0; $i < $quantity; $i++) {
            $result = $generator->generate_post($template, $voice, $topic, array(
                'creation_method' => 'manual',
                'trigger_context' => array('correlation_id' => $batch_id, 'detail' => __('Run now from Schedules', 'ai-post-scheduler')),
            ));

            if ($result instanceof WP_Error) {
                $errors[] = $result->get_error_message();
            } else {
                $post_ids[] = $result;
            }
        }

        if (empty($post_ids) && !empty($errors)) {
            // All attempts failed
            $error_msg = count($errors) > 1
                ? __('All generation attempts failed.', 'ai-post-scheduler')
                : $errors[0];
            AIPS_Ajax_Response::error(array('message' => $error_msg, 'errors' => $errors));
        }

        $generated_count = count($post_ids);
        $generated_posts = $this->get_generated_post_modal_data($post_ids);

        $summary_message = sprintf(
            _n('%d post has been generated.', '%d posts have been generated.', $generated_count, 'ai-post-scheduler'),
            $generated_count
        );

        $notice_parts = array();

        if (!empty($errors)) {
            $notice_parts[] = sprintf(
                _n('%d generation attempt failed.', '%d generation attempts failed.', count($errors), 'ai-post-scheduler'),
                count($errors)
            );
        }

        $notice_message = implode(' ', $notice_parts);
        $message        = $summary_message;

        if ('' !== $notice_message) {
            $message .= ' ' . $notice_message;
        }

        AIPS_Ajax_Response::success(array(
            'message'         => $message,
            'summary_message' => $summary_message,
            'notice_message'  => $notice_message,
            'generated_count' => $generated_count,
            'post_ids'        => $post_ids,
            'posts'           => $generated_posts,
            'errors'          => $errors,
            'edit_url'        => !empty($post_ids) ? esc_url_raw(get_edit_post_link($post_ids[0], 'raw')) : ''
        ));
    }

    /**
     * Record a schedule lifecycle change (delete, circuit reset) in History.
     *
     * @param string      $event_type  AIPS_History_Event_Type schedule constant.
     * @param int         $schedule_id Schedule ID.
     * @param object|null $schedule    Schedule row, if known (used for the label).
     * @param bool        $success     Whether the operation succeeded.
     * @return void
     */
    private function record_schedule_event($event_type, $schedule_id, $schedule, $success) {
        $label = ($schedule && !empty($schedule->title)) ? (string) $schedule->title : '';
        $verbs = array(
            AIPS_History_Event_Type::SCHEDULE_DELETED       => array(__('deleted', 'ai-post-scheduler'), __('delete', 'ai-post-scheduler')),
            AIPS_History_Event_Type::SCHEDULE_CIRCUIT_RESET => array(__('circuit breaker reset', 'ai-post-scheduler'), __('reset the circuit breaker for', 'ai-post-scheduler')),
        );
        $verb = isset($verbs[$event_type]) ? $verbs[$event_type] : array($event_type, $event_type);

        AIPS_History_Event_Recorder::instance()->record_entity_change(
            $event_type,
            'schedule_lifecycle',
            AIPS_History_Subject::TYPE_SCHEDULE,
            $schedule_id,
            $label,
            $success,
            __('Schedule', 'ai-post-scheduler'),
            $verb[0],
            $verb[1]
        );
    }

    /**
     * Record a bulk schedule deletion in History.
     *
     * @param int[] $ids     Schedule IDs requested.
     * @param int   $deleted Number actually deleted.
     * @param bool  $success Whether the operation succeeded.
     * @param array $items   Optional list of array(id, type) pairs, for mixed schedule types.
     * @return void
     */
    private function record_schedule_bulk_delete(array $ids, $deleted, $success, array $items = array()) {
        $message = $success
            ? sprintf(_n('%d schedule deleted', '%d schedules deleted', $deleted, 'ai-post-scheduler'), $deleted)
            : __('Failed to delete schedules', 'ai-post-scheduler');
        $input   = array('schedule_ids' => array_values(array_map('intval', $ids)), 'deleted' => (int) $deleted);
        if (!empty($items)) {
            $input['items'] = array_values($items);
        }
        $event   = $success
            ? AIPS_History_Event::success(AIPS_History_Event_Type::SCHEDULE_DELETED, $message, null, array(), $input)
            : AIPS_History_Event::failure(AIPS_History_Event_Type::SCHEDULE_DELETED, $message, null, array(), $input);

        AIPS_History_Event_Recorder::instance()->record_lifecycle(
            $event,
            'schedule_lifecycle',
            array('event' => __('Bulk schedule delete', 'ai-post-scheduler'), 'detail' => sprintf(__('%d schedules selected', 'ai-post-scheduler'), count($ids)))
        );
    }

    public function ajax_bulk_delete_schedules() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $ids = isset($_POST['ids']) && is_array($_POST['ids']) ? array_map('absint', $_POST['ids']) : array();
        $ids = array_filter($ids);

        if (empty($ids)) {
            AIPS_Ajax_Response::error(__('No schedule IDs provided.', 'ai-post-scheduler'));
        }

        $campaign_owned = $this->schedule_repository->get_campaign_owned_ids($ids);
        if (!empty($campaign_owned)) {
            AIPS_Ajax_Response::error(__('One or more selected schedules belong to a campaign and cannot be deleted here.', 'ai-post-scheduler'));
        }

        $deleted = $this->schedule_repository->delete_bulk($ids);
        $this->record_schedule_bulk_delete($ids, ($deleted !== false) ? (int) $deleted : 0, $deleted !== false);

        if ($deleted !== false) {
            AIPS_Ajax_Response::success(array(
                'message' => sprintf(
                    _n('%d schedule deleted successfully.', '%d schedules deleted successfully.', $deleted, 'ai-post-scheduler'),
                    $deleted
                ),
                'deleted' => $deleted,
            ));
        } else {
            AIPS_Ajax_Response::error(__('Failed to delete schedules.', 'ai-post-scheduler'));
        }
    }

    public function ajax_bulk_toggle_schedules() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $ids = isset($_POST['ids']) && is_array($_POST['ids']) ? array_map('absint', $_POST['ids']) : array();
        $ids = array_filter($ids);
        $is_active = isset($_POST['is_active']) ? absint($_POST['is_active']) : 0;

        if (empty($ids)) {
            AIPS_Ajax_Response::error(__('No schedule IDs provided.', 'ai-post-scheduler'));
        }

        $updated = $this->schedule_repository->set_active_bulk($ids, $is_active);

        if ($updated !== false) {
            $count = (int) $updated ?: count($ids);
            $action_label = $is_active ? __('activated', 'ai-post-scheduler') : __('paused', 'ai-post-scheduler');
            AIPS_Ajax_Response::success(array(
                'message' => sprintf(
                    /* translators: 1: number of schedules, 2: action label (activated/paused) */
                    _n('%1$d schedule %2$s successfully.', '%1$d schedules %2$s successfully.', $count, 'ai-post-scheduler'),
                    $count,
                    $action_label
                ),
                'updated' => $updated,
                'is_active' => $is_active,
            ));
        } else {
            AIPS_Ajax_Response::error(__('Failed to update schedules.', 'ai-post-scheduler'));
        }
    }

    public function ajax_bulk_run_now_schedules() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $ids = isset($_POST['ids']) && is_array($_POST['ids']) ? array_map('absint', $_POST['ids']) : array();
        $ids = array_filter($ids);

        if (empty($ids)) {
            AIPS_Ajax_Response::error(__('No schedule IDs provided.', 'ai-post-scheduler'));
        }

        $slice_plan = (new AIPS_Batch_Slicer())->get_slice_plan(count($ids), array(
            'context' => 'schedule',
        ));
        if (!empty($slice_plan['needs_slicing'])) {
            $this->log_bulk_slicing_notice(
                'bulk_schedule_run_now',
                sprintf(
                    /* translators: 1: selected schedules, 2: slice count, 3: threshold */
                    __('Bulk Run Now selected %1$d schedules. Processing will be split into %2$d slices because it exceeds threshold %3$d.', 'ai-post-scheduler'),
                    count($ids),
                    (int) $slice_plan['slice_count'],
                    (int) $slice_plan['threshold']
                ),
                array(
                    'item_count'   => count($ids),
                    'slice_count'  => (int) $slice_plan['slice_count'],
                    'slice_size'   => (int) $slice_plan['slice_size'],
                    'threshold'    => (int) $slice_plan['threshold'],
                    'endpoint'     => 'aips_bulk_run_now_schedules',
                )
            );
        }

        $post_ids = array();
        $errors = array();
        $queued = 0;

        $slice_size = isset($slice_plan['slice_size']) ? max(1, (int) $slice_plan['slice_size']) : count($ids);
        $id_slices  = array_chunk($ids, $slice_size);

        foreach ($id_slices as $id_slice) {
            foreach ($id_slice as $schedule_id) {
                $result = $this->scheduler->run_schedule_now($schedule_id);
                if (AIPS_Schedule_Result_Handler::is_duplicate_skip($result)) {
                    continue; // Finished without posts; not a failure.
                }
                if (is_wp_error($result)) {
                    $errors[] = sprintf(
                        /* translators: 1: schedule ID, 2: error message */
                        __('Schedule #%1$d: %2$s', 'ai-post-scheduler'),
                        $schedule_id,
                        $result->get_error_message()
                    );
                } elseif (is_array($result) && isset($result['num_batches'])) {
                    $queued++; // Large batch: its posts are generated in the background.
                } else {
                    $schedule_post_ids = array_filter(is_array($result) ? $result : array($result));
                    $post_ids = array_merge($post_ids, $schedule_post_ids);
                }
            }
        }

        if (empty($post_ids) && !$queued && !empty($errors)) {
            AIPS_Ajax_Response::error(array(
                'message' => __('All schedule runs failed.', 'ai-post-scheduler'),
                'errors'  => $errors,
            ));
        }

        $message = sprintf(
            _n('%d post generated successfully!', '%d posts generated successfully!', count($post_ids), 'ai-post-scheduler'),
            count($post_ids)
        );

        if ($queued) {
            $queued_message = sprintf(
                /* translators: %d: number of schedules */
                _n('%d large batch queued in the background.', '%d large batches queued in the background.', $queued, 'ai-post-scheduler'),
                $queued
            );
            $message = $post_ids ? $message . ' ' . $queued_message : $queued_message;
        }

        if (!empty($errors)) {
            $message .= ' ' . sprintf(
                _n('(%d failed)', '(%d failed)', count($errors), 'ai-post-scheduler'),
                count($errors)
            );
        }

        AIPS_Ajax_Response::success(array(
            'message'  => $message,
            'post_ids' => $post_ids,
            'queued'   => $queued,
            'errors'   => $errors,
        ));
    }

    public function ajax_get_schedules_post_count() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $ids = isset($_POST['ids']) && is_array($_POST['ids']) ? array_map('absint', $_POST['ids']) : array();
        $ids = array_filter($ids);

        if (empty($ids)) {
            AIPS_Ajax_Response::success(array('count' => 0));
        }

        $count = $this->schedule_repository->get_post_count_for_schedules($ids);

        AIPS_Ajax_Response::success(array('count' => $count));
    }

    /**
     * AJAX handler to fetch the history log for a specific schedule.
     *
     * Returns all activity-type history entries associated with the schedule's
     * persistent lifecycle history container.
     */
    public function ajax_get_schedule_history() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $schedule_id = isset($_POST['schedule_id']) ? absint($_POST['schedule_id']) : 0;
        if (!$schedule_id) {
            AIPS_Ajax_Response::error(__('Invalid schedule ID.', 'ai-post-scheduler'));
        }

        $schedule = $this->schedule_repository->get_by_id($schedule_id);

        if (!$schedule) {
            AIPS_Ajax_Response::error(__('Schedule not found.', 'ai-post-scheduler'));
        }

        if (empty($schedule->schedule_history_id)) {
            AIPS_Ajax_Response::success(array('entries' => array()));
        }

        $logs = $this->history_repository->get_logs_by_history_id(
            absint($schedule->schedule_history_id),
            array(AIPS_History_Type::ACTIVITY, AIPS_History_Type::ERROR)
        );

        // Normalize via the shared read model so event_type/event_status are
        // canonicalized and the record shape matches every other consumer.
        $entries = AIPS_History_Event_View::from_logs($logs);

        AIPS_Ajax_Response::success(array('entries' => $entries));
    }

    /**
     * AJAX: Run any schedule type immediately.
     *
     * Expects POST: id (int), type (string), quantity (optional int for author_post_gen).
     */
    public function ajax_unified_run_now() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $id       = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $type     = isset($_POST['type']) ? sanitize_key(wp_unslash($_POST['type'])) : '';
        $quantity = isset($_POST['quantity']) ? min(AIPS_Author_Post_Generator::MAX_POSTS_PER_RUN, max(1, absint($_POST['quantity']))) : null;
        $advance_schedule = !isset($_POST['advance_schedule']) || rest_sanitize_boolean(wp_unslash($_POST['advance_schedule']));

        if (!$id || empty($type)) {
            AIPS_Ajax_Response::error(__('Invalid parameters.', 'ai-post-scheduler'));
        }

        $service = new AIPS_Unified_Schedule_Service();
        $result  = $service->run_now($id, $type, $quantity, $advance_schedule);

        if (AIPS_Schedule_Result_Handler::is_duplicate_skip($result)) {
            AIPS_Ajax_Response::success(array(
                'message'  => $result->get_error_message(),
                'post_ids' => array(),
                'edit_url' => '',
            ));
            return;
        }

        if (is_wp_error($result)) {
            AIPS_Ajax_Response::error(array('message' => $result->get_error_message()));
        }

        // Large-batch path returns a dispatch summary, not post IDs.
        if (is_array($result) && isset($result['num_batches'])) {
            AIPS_Ajax_Response::success(array(
                'message'       => sprintf(
                    /* translators: %d: number of background slices */
                    __('Large batch queued across %d background slices.', 'ai-post-scheduler'),
                    (int) $result['num_batches']
                ),
                'batch_queued'  => true,
                'batch_summary' => $result,
                'post_ids'      => array(),
            ));
            return;
        }

        // Format the success message based on type.
        if ($type === AIPS_Unified_Schedule_Service::TYPE_TEMPLATE) {
            $post_ids = is_array($result) ? $result : array($result);
            $first_post_id = !empty($post_ids) ? $post_ids[0] : 0;
            $edit_url = $first_post_id ? esc_url_raw(get_edit_post_link($first_post_id, 'raw')) : '';

            $msg = sprintf(
                _n('Schedule executed — %d post generated successfully!', 'Schedule executed — %d posts generated successfully!', count($post_ids), 'ai-post-scheduler'),
                count($post_ids)
            );

            AIPS_Ajax_Response::success(array(
                'message'  => $msg,
                'post_ids' => $post_ids,
                'post_id'  => $first_post_id, // keep post_id for backward compatibility
                'edit_url' => $edit_url,
            ));
        } elseif ($type === AIPS_Unified_Schedule_Service::TYPE_AUTHOR_TOPIC) {
            $count = is_array($result) ? count($result) : 0;
            AIPS_Ajax_Response::success(array(
                'message' => sprintf(
                    _n('%d topic generated successfully!', '%d topics generated successfully!', $count, 'ai-post-scheduler'),
                    $count
                ),
            ));
        } elseif ($type === AIPS_Unified_Schedule_Service::TYPE_AUTHOR_POST) {
            $post_ids = is_array($result) ? array_values(array_filter(array_map('absint', $result))) : array();
            $post_id  = !empty($post_ids) ? $post_ids[0] : 0;
            $edit_url = 1 === count($post_ids) && $post_id ? esc_url_raw(get_edit_post_link($post_id, 'raw')) : '';
            AIPS_Ajax_Response::success(array(
                'message'  => sprintf(
                    _n('%d post generated successfully from author topics!', '%d posts generated successfully from author topics!', count($post_ids), 'ai-post-scheduler'),
                    count($post_ids)
                ),
                'post_ids' => $post_ids,
                'post_id'  => $post_id,
                'edit_url' => $edit_url,
            ));
        } elseif ($type === AIPS_Unified_Schedule_Service::TYPE_BLUEPRINT || $type === AIPS_Unified_Schedule_Service::TYPE_AUTHOR_WORKFLOW) {
            $topics = isset($result[AIPS_Unified_Schedule_Service::TYPE_AUTHOR_TOPIC]) ? $result[AIPS_Unified_Schedule_Service::TYPE_AUTHOR_TOPIC] : array();
            $posts  = isset($result[AIPS_Unified_Schedule_Service::TYPE_AUTHOR_POST]) ? $result[AIPS_Unified_Schedule_Service::TYPE_AUTHOR_POST] : array();

            $topic_count = is_array($topics) ? count($topics) : 0;
            $post_ids    = is_array($posts) ? array_values(array_filter(array_map('absint', $posts))) : array();
            $post_id     = !empty($post_ids) ? $post_ids[0] : 0;
            $edit_url    = 1 === count($post_ids) && $post_id ? esc_url_raw(get_edit_post_link($post_id, 'raw')) : '';

            AIPS_Ajax_Response::success(array(
                'message'  => sprintf(
                    /* translators: 1: number of topics generated, 2: number of posts generated */
                    __('Blueprint executed — %1$d topics and %2$d posts generated.', 'ai-post-scheduler'),
                    $topic_count,
                    count($post_ids)
                ),
                'post_ids' => $post_ids,
                'post_id'  => $post_id,
                'edit_url' => $edit_url,
            ));
        } else {
            AIPS_Ajax_Response::success(array(), __('Schedule executed successfully.', 'ai-post-scheduler'));
        }
    }

    /**
     * AJAX: Toggle active status for any schedule type.
     *
     * Expects POST: id (int), type (string), is_active (0|1).
     */
    public function ajax_unified_toggle() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $id        = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $type      = isset($_POST['type']) ? sanitize_key(wp_unslash($_POST['type'])) : '';
        $is_active = isset($_POST['is_active']) ? absint($_POST['is_active']) : 0;

        if (!$id || empty($type)) {
            AIPS_Ajax_Response::error(__('Invalid parameters.', 'ai-post-scheduler'));
        }

        $service = new AIPS_Unified_Schedule_Service();
        $result  = $service->toggle($id, $type, $is_active);

        if ($result !== false) {
            $label = $is_active
                ? __('Schedule activated.', 'ai-post-scheduler')
                : __('Schedule paused.', 'ai-post-scheduler');
            AIPS_Ajax_Response::success(array('message' => $label, 'is_active' => $is_active));
        } else {
            AIPS_Ajax_Response::error(__('Failed to update schedule.', 'ai-post-scheduler'));
        }
    }

    /**
     * AJAX: Bulk pause or resume multiple schedules of mixed types.
     *
     * Expects POST: items (array of {id, type}), is_active (0|1).
     */
    public function ajax_unified_bulk_toggle() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $items     = isset($_POST['items']) && is_array($_POST['items']) ? $_POST['items'] : array();
        $is_active = isset($_POST['is_active']) ? absint($_POST['is_active']) : 0;

        if (empty($items)) {
            AIPS_Ajax_Response::error(__('No items provided.', 'ai-post-scheduler'));
        }

        $service = new AIPS_Unified_Schedule_Service();
        $updated = 0;
        $errors  = array();

        foreach ($items as $item) {
            $id   = isset($item['id']) ? absint($item['id']) : 0;
            $type = isset($item['type']) ? sanitize_key($item['type']) : '';
            if (!$id || empty($type)) {
                continue;
            }
            $result = $service->toggle($id, $type, $is_active);
            if ($result !== false) {
                $updated++;
            } else {
                $errors[] = $id;
            }
        }

        $action_label = $is_active
            ? __('activated', 'ai-post-scheduler')
            : __('paused', 'ai-post-scheduler');

        AIPS_Ajax_Response::success(array(
            'message' => sprintf(
                /* translators: 1: count, 2: action */
                _n('%1$d schedule %2$s.', '%1$d schedules %2$s.', $updated, 'ai-post-scheduler'),
                $updated,
                $action_label
            ),
            'updated'   => $updated,
            'errors'    => $errors,
            'is_active' => $is_active,
        ));
    }

    /**
     * AJAX: Bulk run-now for multiple schedules of mixed types.
     *
     * Expects POST: items (array of {id, type}).
     */
    public function ajax_unified_bulk_run_now() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $items = isset($_POST['items']) && is_array($_POST['items']) ? $_POST['items'] : array();

        if (empty($items)) {
            AIPS_Ajax_Response::error(__('No items provided.', 'ai-post-scheduler'));
        }

        $slice_plan = (new AIPS_Batch_Slicer())->get_slice_plan(count($items), array(
            'context' => 'schedule',
        ));
        if (!empty($slice_plan['needs_slicing'])) {
            $this->log_bulk_slicing_notice(
                'bulk_unified_run_now',
                sprintf(
                    /* translators: 1: selected schedules, 2: slice count, 3: threshold */
                    __('Unified Bulk Run Now selected %1$d schedules. Processing will be split into %2$d slices because it exceeds threshold %3$d.', 'ai-post-scheduler'),
                    count($items),
                    (int) $slice_plan['slice_count'],
                    (int) $slice_plan['threshold']
                ),
                array(
                    'item_count'   => count($items),
                    'slice_count'  => (int) $slice_plan['slice_count'],
                    'slice_size'   => (int) $slice_plan['slice_size'],
                    'threshold'    => (int) $slice_plan['threshold'],
                    'endpoint'     => 'aips_unified_bulk_run_now',
                )
            );
        }

        $service  = new AIPS_Unified_Schedule_Service();
        $success  = 0;
        $queued   = 0;
        $errors   = array();

        $slice_size  = isset($slice_plan['slice_size']) ? max(1, (int) $slice_plan['slice_size']) : count($items);
        $item_slices = array_chunk($items, $slice_size);

        foreach ($item_slices as $item_slice) {
            foreach ($item_slice as $item) {
                $id   = isset($item['id']) ? absint($item['id']) : 0;
                $type = isset($item['type']) ? sanitize_key($item['type']) : '';
                if (!$id || empty($type)) {
                    continue;
                }

                $result = $service->run_now($id, $type);
                if (is_wp_error($result) && !AIPS_Schedule_Result_Handler::is_duplicate_skip($result)) {
                    $errors[] = sprintf(
                        /* translators: 1: ID, 2: error */
                        __('ID %1$d (%2$s): %3$s', 'ai-post-scheduler'),
                        $id,
                        $type,
                        $result->get_error_message()
                    );
                } elseif (is_array($result) && isset($result['num_batches'])) {
                    $queued++;
                } else {
                    $success++;
                }
            }
        }

        if ($success === 0 && $queued === 0 && !empty($errors)) {
            AIPS_Ajax_Response::error(array(
                'message' => __('All scheduled runs failed.', 'ai-post-scheduler'),
                'errors'  => $errors,
            ));
        }

        $message = sprintf(
            _n('%d schedule ran successfully!', '%d schedules ran successfully!', $success, 'ai-post-scheduler'),
            $success
        );
        if ($queued > 0) {
            $queued_msg = sprintf(
                _n('%d large batch queued in the background.', '%d large batches queued in the background.', $queued, 'ai-post-scheduler'),
                $queued
            );
            $message = $success ? $message . ' ' . $queued_msg : $queued_msg;
        }
        if (!empty($errors)) {
            $message .= ' ' . sprintf(
                _n('(%d failed)', '(%d failed)', count($errors), 'ai-post-scheduler'),
                count($errors)
            );
        }

        AIPS_Ajax_Response::success(array(
            'message' => $message,
            'success' => $success,
            'queued'  => $queued,
            'errors'  => $errors,
        ));
    }

    /**
     * AJAX: Bulk delete schedules of mixed types.
     *
     * Expects POST: items (array of {id, type}).
     * Only template schedules are deletable.
     */
    public function ajax_unified_bulk_delete() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $items = isset($_POST['items']) && is_array($_POST['items']) ? $_POST['items'] : array();

        if (empty($items)) {
            AIPS_Ajax_Response::error(__('No items provided.', 'ai-post-scheduler'));
        }

        $service       = new AIPS_Unified_Schedule_Service();
        $deleted_count = 0;
        $deleted_items = array();
        $failed_items  = array();

        foreach ($items as $item) {
            $id   = isset($item['id']) ? absint($item['id']) : 0;
            $type = isset($item['type']) ? sanitize_key($item['type']) : '';

            if (!$id || empty($type)) {
                continue;
            }

            $result = $service->delete($id, $type);
            if (is_wp_error($result)) {
                $failed_items[] = array(
                    'id'      => $id,
                    'type'    => $type,
                    'message' => $result->get_error_message(),
                );
            } else {
                $deleted_count++;
                $deleted_items[] = array(
                    'id'   => $id,
                    'type' => $type,
                );
            }
        }

        if (!empty($deleted_items)) {
            $this->record_schedule_bulk_delete(array_column($deleted_items, 'id'), $deleted_count, true, $deleted_items);
        }

        if ($deleted_count === 0) {
            AIPS_Ajax_Response::error(array(
                'message'      => __('No selected schedules could be deleted.', 'ai-post-scheduler'),
                'deleted'      => 0,
                'deleted_items'=> array(),
                'failed_items' => $failed_items,
            ));
        }

        $message = sprintf(
            _n('%d schedule deleted successfully.', '%d schedules deleted successfully.', $deleted_count, 'ai-post-scheduler'),
            $deleted_count
        );

        if (!empty($failed_items)) {
            $message .= ' ' . sprintf(
                _n('(%d could not be deleted)', '(%d could not be deleted)', count($failed_items), 'ai-post-scheduler'),
                count($failed_items)
            );
        }

        AIPS_Ajax_Response::success(array(
            'message'      => $message,
            'deleted'      => $deleted_count,
            'deleted_items'=> $deleted_items,
            'failed_items' => $failed_items,
        ));
    }

    /**
     * AJAX: Get run-history for any schedule type.
     *
     * Expects POST: id (int), type (string).
     */
    public function ajax_get_unified_schedule_history() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $id    = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $type  = isset($_POST['type']) ? sanitize_key(wp_unslash($_POST['type'])) : '';
        $limit = isset($_POST['limit']) ? absint($_POST['limit']) : 0;

        if (!$id || empty($type)) {
            AIPS_Ajax_Response::error(__('Invalid parameters.', 'ai-post-scheduler'));
        }

        $service = new AIPS_Unified_Schedule_Service();
        $entries = $service->get_history($id, $type, $limit);

        AIPS_Ajax_Response::success(array('entries' => $entries));
    }

    /**
     * AJAX: Details for a schedule row's expandable section
     * (activity, health and the 10 most recent generated items).
     *
     * Expects POST: id (int), type (string).
     */
    public function ajax_get_schedule_details() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $id   = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $type = isset($_POST['type']) ? sanitize_key(wp_unslash($_POST['type'])) : '';

        if (!$id || empty($type)) {
            AIPS_Ajax_Response::invalid_request(__('Invalid parameters.', 'ai-post-scheduler'));
        }

        $service = new AIPS_Unified_Schedule_Service();
        $details = $service->get_details($id, $type, 5);

        if (is_wp_error($details)) {
            AIPS_Ajax_Response::error($details->get_error_message(), $details->get_error_code());
        }

        AIPS_Ajax_Response::success($details);
    }

    /**
     * AJAX: Reset circuit breaker for a specific schedule.
     *
     * Expects POST: id (int), type (string).
     */
    public function ajax_reset_schedule_circuit() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $id   = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $type = isset($_POST['type']) ? sanitize_key(wp_unslash($_POST['type'])) : '';

        if (!$id || empty($type)) {
            AIPS_Ajax_Response::error(__('Invalid parameters.', 'ai-post-scheduler'));
        }

        // Only template schedules have per-schedule circuit state
        if ($type !== AIPS_Unified_Schedule_Service::TYPE_TEMPLATE) {
            AIPS_Ajax_Response::error(__('Circuit reset is only available for template schedules.', 'ai-post-scheduler'));
        }

        // Reset the circuit state to 'closed' for this schedule.
        $result = $this->schedule_repository->update($id, array('circuit_state' => 'closed'));
        $this->record_schedule_event(AIPS_History_Event_Type::SCHEDULE_CIRCUIT_RESET, $id, $this->schedule_repository->get_by_id($id), (bool) $result);

        if ($result) {
            AIPS_Ajax_Response::success(array(
                'message' => __('Circuit breaker reset successfully. The schedule will attempt to run on its next trigger.', 'ai-post-scheduler'),
                'circuit_state' => 'closed',
            ));
        } else {
            AIPS_Ajax_Response::error(__('Failed to reset circuit breaker.', 'ai-post-scheduler'));
        }
    }

    /**
     * AJAX: Dry-run preview of pending catch-up slots (creates zero posts).
     */
    public function ajax_catchup_preview() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }
        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $schedule_id = isset($_POST['schedule_id']) ? absint($_POST['schedule_id']) : 0;
        $service     = new AIPS_Schedule_Catchup_Service();
        $preview     = $service->preview($schedule_id > 0 ? $schedule_id : null);

        AIPS_Ajax_Response::success($preview);
    }

    /**
     * AJAX: Execute manual catch-up within configured budget.
     */
    public function ajax_catchup_run() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }
        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $schedule_id = isset($_POST['schedule_id']) ? absint($_POST['schedule_id']) : 0;
        $service     = new AIPS_Schedule_Catchup_Service();
        $result      = $service->run_manual_catchup($schedule_id > 0 ? $schedule_id : null);

        AIPS_Ajax_Response::success($result);
    }

    /**
     * AJAX: Skip pending catch-up ledger slots.
     */
    public function ajax_catchup_skip() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }
        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $schedule_id = isset($_POST['schedule_id']) ? absint($_POST['schedule_id']) : 0;
        $service     = new AIPS_Schedule_Catchup_Service();
        $skipped     = $service->skip_slots($schedule_id > 0 ? $schedule_id : null);

        AIPS_Ajax_Response::success(array('skipped' => $skipped));
    }

    /**
     * AJAX: Resume an incomplete batch for a specific schedule.
     *
     * Expects POST: id (int), type (string).
     */
    public function ajax_resume_schedule_batch() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $id   = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $type = isset($_POST['type']) ? sanitize_key(wp_unslash($_POST['type'])) : '';

        if (!$id || empty($type)) {
            AIPS_Ajax_Response::error(__('Invalid parameters.', 'ai-post-scheduler'));
        }

        // Only template schedules have batch progress
        if ($type !== AIPS_Unified_Schedule_Service::TYPE_TEMPLATE) {
            AIPS_Ajax_Response::error(__('Batch resume is only available for template schedules.', 'ai-post-scheduler'));
        }

        // Get the schedule
        $schedule = $this->schedule_repository->get_by_id($id);
        if (!$schedule) {
            AIPS_Ajax_Response::error(__('Schedule not found.', 'ai-post-scheduler'));
        }

        $result = $this->scheduler->resume_batch($id);

        if (is_wp_error($result)) {
            AIPS_Ajax_Response::error(array('message' => $result->get_error_message()));
            return;
        }

        $remaining = (int) $result['remaining'];

        AIPS_Ajax_Response::success(array(
            'message'      => sprintf(
                /* translators: %d: number of posts left in the batch */
                _n('Batch resumed: %d remaining post queued.', 'Batch resumed: %d remaining posts queued.', $remaining, 'ai-post-scheduler'),
                $remaining
            ),
            'batch_queued' => true,
            'remaining'    => $remaining,
            'post_ids'     => array(),
        ));
    }
}

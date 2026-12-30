<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Planner {

    /**
     * @var AIPS_Bulk_Generator_Service Shared bulk generation harness.
     */
    private $bulk_generator_service;

    public function __construct() {
        $this->bulk_generator_service = $this->make_bulk_generator_service();
        add_action('wp_ajax_aips_generate_topics', array($this, 'ajax_generate_topics'));
        add_action('wp_ajax_aips_bulk_schedule', array($this, 'ajax_bulk_schedule'));
        add_action('wp_ajax_aips_bulk_generate_now', array($this, 'ajax_bulk_generate_now'));
    }

    public function ajax_generate_topics() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $niche = isset($_POST['niche']) ? sanitize_text_field(wp_unslash($_POST['niche'])) : '';
        $count = isset($_POST['count']) ? absint($_POST['count']) : 10;

        if (empty($niche)) {
            AIPS_Ajax_Response::error(__('Please provide a niche or topic.', 'ai-post-scheduler'));
        }

        if ($count < 1 || $count > 50) {
            $count = 10;
        }

        $generator = $this->make_generator();
        $context   = new AIPS_Planner_Topic_Generation_Context($niche, $count);
        $registry  = new AIPS_Generation_Component_Registry();
        $registry->register_default_planner_components($generator);

        $strategy = new AIPS_Planner_Topic_Strategy($registry, $generator);
        $pipeline = new AIPS_Generation_Pipeline($strategy, $registry);
        $result   = $pipeline->execute($context);

        if ($result->is_failure()) {
            $last_error = $strategy->get_last_error();
            $message    = ($last_error instanceof WP_Error)
                ? $last_error->get_error_message()
                : __('Failed to generate topics.', 'ai-post-scheduler');

            if ($last_error instanceof WP_Error && 'ai_unavailable' === $last_error->get_error_code()) {
                AIPS_Ajax_Response::error($message);
            }

            AIPS_Ajax_Response::error(array('message' => $message));
        }

        $topics = $result->get_data();

        do_action('aips_planner_topics_generated', $topics, $niche);

        AIPS_Ajax_Response::success(array('topics' => $topics));
    }

    public function ajax_bulk_schedule() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $topics = isset($_POST['topics']) ? wp_unslash((array) $_POST['topics']) : array();
        $template_id = isset($_POST['template_id']) ? absint($_POST['template_id']) : 0;
        $start_date = isset($_POST['start_date']) ? sanitize_text_field(wp_unslash($_POST['start_date'])) : '';
        $frequency = isset($_POST['frequency']) ? sanitize_text_field(wp_unslash($_POST['frequency'])) : 'daily';

        if (empty($topics) || empty($template_id) || empty($start_date)) {
            AIPS_Ajax_Response::error(__('Missing required fields.', 'ai-post-scheduler'));
        }

        // Sanitize topics
        $topics = AIPS_Utilities::sanitize_string_array($topics);

        $scheduler = $this->make_scheduler();
        $count = 0;

        // The form shows and submits site-local time.
        try {
            $base_time = AIPS_DateTime::fromSiteLocal($start_date)->toUtc()->timestamp();
        } catch (\InvalidArgumentException $e) {
            AIPS_Ajax_Response::error(__('Invalid start date provided.', 'ai-post-scheduler'));
            return;
        }

        $frequency = AIPS_Interval_Calculator::instance()->anchor_monthly_frequency($frequency, $base_time);

        // Optimization: Use single bulk INSERT query instead of loop
        // This reduces N database calls to 1, significantly improving performance for large batches
        $schedules = array();

        foreach ($topics as $index => $topic) {
            if ($frequency === 'once') {
                // Stagger one-off topics by 10 minutes (600 seconds)
                $topic_next_run = $base_time + ($index * 600);
            } else {
                // Recurring frequencies must share the exact same initial next_run
                $topic_next_run = $base_time;
            }

            $schedules[] = array(
                'template_id' => $template_id,
                'frequency' => $frequency,
                'next_run' => $topic_next_run,
                'is_active' => 1,
                'topic' => $topic
            );
        }

        $count = $scheduler->save_schedule_bulk($schedules);

        if ($count === false || $count === 0) {
            AIPS_Ajax_Response::error(__('Failed to schedule topics.', 'ai-post-scheduler'));
        }

        do_action('aips_planner_bulk_scheduled', $count, $template_id);

        AIPS_Ajax_Response::success(array(
            'message' => sprintf(__('%d topics scheduled successfully.', 'ai-post-scheduler'), $count),
            'count' => $count
        ));
    }

    public function ajax_bulk_generate_now() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $raw_topics  = isset($_POST['topics']) ? wp_unslash((array) $_POST['topics']) : array();
        $topics      = array_values(array_filter(AIPS_Utilities::sanitize_string_array($raw_topics)));
        $template_id = isset($_POST['template_id']) ? absint($_POST['template_id']) : 0;

        if (empty($topics) || empty($template_id)) {
            AIPS_Ajax_Response::error(__('Missing required fields.', 'ai-post-scheduler'));
        }

        $template = $this->get_template_by_id($template_id);

        if (!$template) {
            AIPS_Ajax_Response::error(__('Template not found.', 'ai-post-scheduler'));
        }

        $generator = $this->make_generator();

        if (!$generator->is_available()) {
            AIPS_Ajax_Response::error(__('AI Engine is not available.', 'ai-post-scheduler'));
        }

        // Delegate limit enforcement and async queuing to the service.
        // When the item count is large, the service will queue the job and return
        // was_queued = true instead of running synchronously.
        $result = $this->bulk_generator_service->run(
            $topics,
            function ( $topic ) use ( $generator, $template ) {
                return $generator->generate_post($template, null, $topic, array(
                    'creation_method' => 'bulk_generate',
                    'trigger_context' => array('detail' => __('Planner bulk generation', 'ai-post-scheduler')),
                ));
            },
            array(
                'queue_job_type'  => 'planner_post',
                'history_type'    => 'bulk_generate_now',
                'trigger_name'    => 'ajax_bulk_generate_now',
                'user_action'     => 'bulk_generate_now',
                'user_message'    => sprintf(
                    /* translators: %d: number of topics */
                    __('User initiated bulk generation for %d topics', 'ai-post-scheduler'),
                    count($topics)
                ),
                // Pass template_id so the cron strategy can reconstruct the generator context.
                'history_meta'    => array( 'template_id' => $template_id ),
                'error_formatter' => function ( $topic, $msg ) {
                    /* translators: 1: topic string, 2: error message */
                    return sprintf(__('Topic "%1$s": %2$s', 'ai-post-scheduler'), $topic, $msg);
                },
            )
        );

        // Async queued path: large batch dispatched to cron workers.
        if ( $result->was_queued ) {
            AIPS_Ajax_Response::success(array(
                'message'  => sprintf(
                    /* translators: %d: number of topics */
                    __('Bulk generation queued for %d topics. Posts will be created in the background.', 'ai-post-scheduler'),
                    count($topics)
                ),
                'queued'   => true,
                'job_id'   => $result->job_id,
                'post_ids' => array(),
                'errors'   => array(),
            ));
            return;
        }

        // Synchronous hard-limit rejection (e.g. when aips_large_batch_threshold > max_bulk).
        // Guard on empty post_ids so this only fires for a true hard-mode rejection where no
        // posts were generated. In soft limit_mode was_limited is also set AFTER posts are
        // generated (and failed_count then means actual failures, not the selected count), so
        // without this guard a soft-mode caller would wrongly report a rejection and drop results.
        if ( $result->was_limited && empty( $result->post_ids ) ) {
            AIPS_Ajax_Response::error(array(
                'message' => sprintf(
                    /* translators: 1: selected count, 2: max allowed */
                    __('Too many topics selected (%1$d). Please select no more than %2$d at a time for immediate generation.', 'ai-post-scheduler'),
                    $result->failed_count,
                    $result->max_bulk
                ),
            ));
            return;
        }

        if (empty($result->post_ids) && !empty($result->errors)) {
            AIPS_Ajax_Response::error(array(
                'message' => __('All topic generations failed.', 'ai-post-scheduler'),
                'errors'  => $result->errors,
            ));
            return;
        }

        $message = sprintf(
            /* translators: %d: number of posts */
            _n('%d post generated successfully!', '%d posts generated successfully!', count($result->post_ids), 'ai-post-scheduler'),
            count($result->post_ids)
        );

        if (!empty($result->errors)) {
            $message .= ' ' . sprintf(
                /* translators: %d: number of failed topics */
                _n('(%d failed)', '(%d failed)', count($result->errors), 'ai-post-scheduler'),
                count($result->errors)
            );
        }

        AIPS_Ajax_Response::success(array(
            'message'  => $message,
            'post_ids' => $result->post_ids,
            'errors'   => $result->errors,
        ));
    }

    /**
     * Factory method for AIPS_Scheduler. Overrideable in tests.
     *
     * @return AIPS_Scheduler
     */
    protected function make_scheduler() {
        return new AIPS_Scheduler();
    }

    /**
     * Factory method for AIPS_Generator. Overrideable in tests.
     *
     * @return AIPS_Generator
     */
    protected function make_generator() {
        return new AIPS_Generator();
    }

    /**
     * Factory method for AIPS_Bulk_Generator_Service. Overrideable in tests.
     *
     * @return AIPS_Bulk_Generator_Service
     */
    protected function make_bulk_generator_service() {
        return new AIPS_Bulk_Generator_Service();
    }

    /**
     * Retrieve a template by ID. Overrideable in tests.
     *
     * @param int $template_id
     * @return object|null
     */
    protected function get_template_by_id( $template_id ) {
        $templates = new AIPS_Templates();
        return $templates->get($template_id);
    }
}

<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Scheduler
 *
 * Top-level orchestrator for the template-schedule generation pipeline.
 *
 * Implements AIPS_Cron_Generation_Handler so it participates in the standard
 * cron handler contract alongside other generation handlers.
 */
class AIPS_Scheduler implements AIPS_Cron_Generation_Handler {

    /**
     * @var self|null Singleton instance.
     */
    private static $instance = null;

    /**
     * Get the shared singleton instance.
     *
     * @return self
     */
    public static function instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private $schedule_table;
    private $templates_table;
    private $interval_calculator;
    private $template_type_selector;
    
    /**
     * @var AIPS_Generator|null Generator instance (for dependency injection)
     */
    private $generator;

    /**
     * @var AIPS_Schedule_Repository_Interface Repository for database operations
     */
    private $repository;

    /**
     * @var AIPS_Template_Repository Repository for templates
     */
    private $template_repository;
    
    /**
     * @var AIPS_History_Service Service for history logging
     */
    private $history_service;

    /**
     * @var AIPS_History_Repository Repository for history operations
     */
    private $history_repository;

    /**
     * @var AIPS_Schedule_Generation_Service Processor for executing schedules
     */
    private $processor;

    /**
     * @var AIPS_Schedule_Batch_Resume_Service|null Lazily built resume service
     */
    private $batch_resume_service;
    
    public function __construct() {
        global $wpdb;
        $this->schedule_table = $wpdb->prefix . 'aips_schedule';
        $this->templates_table = $wpdb->prefix . 'aips_templates';
        $this->interval_calculator = new AIPS_Interval_Calculator();
        $this->repository = new AIPS_Schedule_Repository();
        $this->template_repository = new AIPS_Template_Repository();
        $this->history_repository = new AIPS_History_Repository();
        $this->history_service = new AIPS_History_Service($this->history_repository);
        $this->template_type_selector = new AIPS_Template_Type_Selector();
        
        $this->processor = new AIPS_Schedule_Generation_Service(
            $this->repository,
            $this->template_repository,
            null, // Generator will be lazy loaded or set via set_generator
            $this->history_service,
            $this->template_type_selector
        );

    }

    /**
     * Set a custom generator instance (dependency injection).
     *
     * @param AIPS_Generator $generator
     */
    public function set_generator($generator) {
        $this->generator = $generator;
        if ($this->processor) {
            $this->processor->set_generator($generator);
        }
    }

    /**
     * Set a custom repository instance (dependency injection).
     *
     * @param AIPS_Schedule_Repository_Interface $repository
     */
    public function set_repository(AIPS_Schedule_Repository_Interface $repository) {
        $this->repository = $repository;
        if ($this->processor) {
            $this->processor->set_repository($repository);
        }
    }

    /**
     * Set a custom template repository instance (dependency injection).
     *
     * @param AIPS_Template_Repository $repository
     */
    public function set_template_repository($repository) {
        $this->template_repository = $repository;
        if ($this->processor) {
            $this->processor->set_template_repository($repository);
        }
    }

    /**
     * Set a custom processor instance (dependency injection).
     *
     * @param AIPS_Schedule_Generation_Service $processor
     */
    public function set_processor($processor) {
        $this->processor = $processor;
    }
    
    /**
     * Get all available scheduling intervals.
     *
     * @return array Associative array of intervals.
     */
    public function get_intervals() {
        return $this->interval_calculator->get_intervals();
    }

    /**
     * Add custom cron intervals to WordPress.
     *
     * @param array $schedules Existing WordPress cron schedules.
     * @return array Modified schedules array.
     */
    public function add_cron_intervals($schedules) {
        return $this->interval_calculator->merge_with_wp_schedules($schedules);
    }
    
    public function get_all_schedules() {
        return $this->repository->get_all();
    }
    
    public function get_schedule($id) {
        return $this->repository->get_by_id($id);
    }
    
    public function save_schedule($data) {
        $frequency = sanitize_text_field($data['frequency']);

        if (isset($data['next_run'])) {
            $next_run = sanitize_text_field($data['next_run']);
        } else {
            // Use start_time as the initial run time if provided, otherwise start now.
				$start_time_raw = isset($data['start_time']) && !empty($data['start_time'])
					? sanitize_text_field($data['start_time'])
					: '';

				// Parse start_time from datetime-local input (YYYY-MM-DDTHH:MM) or fallback to now.
				// The input has no timezone of its own; treat it as the WordPress site
				// timezone (matching how it is displayed elsewhere) rather than PHP's
				// ambient runtime timezone, which may not match the site's configured one.
				if (!empty($start_time_raw)) {
					try {
						$start_timestamp = AIPS_DateTime::fromSiteLocal($start_time_raw)->toUtc()->timestamp();
					} catch (\InvalidArgumentException $e) {
						$start_timestamp = AIPS_DateTime::now()->timestamp();
					}
				} else {
					$start_timestamp = AIPS_DateTime::now()->timestamp();
				}

				// Default behaviour: reset next_run to start_time.
				$next_run = $start_timestamp;
            // Hunter: Fix for schedule reset bug.
            // When updating a schedule, if the proposed start_time is in the past (likely the original start date populated in the form)
            // and the schedule is already running in the future, we should NOT reset the timeline to the past.
            if (!empty($data['id'])) {
                $existing_schedule = $this->repository->get_by_id(absint($data['id']));
                if ($existing_schedule) {
                    $existing_next_run_timestamp = (int) $existing_schedule->next_run;
                    $now_timestamp = AIPS_DateTime::now()->timestamp();

                    // Heuristic: If start_time is significantly in the past (older than 1 min ago to allow for 'now')
                    // and the existing schedule is healthy (next_run is in the future), preserve the existing schedule.
                    if ($start_timestamp < ($now_timestamp - 60) && $existing_next_run_timestamp > $now_timestamp) {
                        $next_run = $existing_next_run_timestamp;
                    }
                }
            }
        }

        if (is_numeric($next_run)) {
            $frequency = $this->interval_calculator->anchor_monthly_frequency($frequency, (int) $next_run);
        }

        $schedule_data = array(
            'template_id' => absint($data['template_id']),
            'title' => isset($data['title']) ? sanitize_text_field($data['title']) : '',
            'frequency' => $frequency,
            'next_run' => $next_run,
            'is_active' => isset($data['is_active']) && 1 === absint($data['is_active']) ? 1 : 0,
            'topic' => isset($data['topic']) ? sanitize_text_field($data['topic']) : '',
            'author_id' => isset($data['author_id']) ? absint($data['author_id']) : null,
        );

        // Null clears a saved structure or pattern; an omitted key keeps it.
        if (array_key_exists('article_structure_id', $data) || empty($data['id'])) {
            $schedule_data['article_structure_id'] = !empty($data['article_structure_id']) ? absint($data['article_structure_id']) : null;
        }
        if (array_key_exists('rotation_pattern', $data) || empty($data['id'])) {
            $schedule_data['rotation_pattern'] = !empty($data['rotation_pattern']) ? sanitize_text_field($data['rotation_pattern']) : null;
        }

		if (isset($data['schedule_subject_policy'])) {
			$schedule_data['schedule_subject_policy'] = $data['schedule_subject_policy'];
		}
        // Campaign and timing fields are only written when the caller supplies them,
        // so saving a schedule from a form that does not show them (the schedules
        // page) keeps its campaign, blackout dates, time window and season intact.
        if (array_key_exists('campaign_id', $data)) {
            $schedule_data['campaign_id'] = !empty($data['campaign_id']) ? absint($data['campaign_id']) : null;
        }
        if (array_key_exists('campaign_mode', $data)) {
            $schedule_data['campaign_mode'] = sanitize_key($data['campaign_mode']);
        } elseif (empty($data['id'])) {
            $schedule_data['campaign_mode'] = 'template';
        }
        if (array_key_exists('post_type_rules', $data)) {
            $schedule_data['post_type_rules'] = $data['post_type_rules'];
        }
        if (array_key_exists('blackout_dates', $data)) {
            $schedule_data['blackout_dates'] = $data['blackout_dates'];
        }
        if (array_key_exists('time_window_start', $data)) {
            $schedule_data['time_window_start'] = null !== $data['time_window_start'] ? sanitize_text_field($data['time_window_start']) : null;
        }
        if (array_key_exists('time_window_end', $data)) {
            $schedule_data['time_window_end'] = null !== $data['time_window_end'] ? sanitize_text_field($data['time_window_end']) : null;
        }
        if (array_key_exists('day_preferences', $data)) {
            $schedule_data['day_preferences'] = null !== $data['day_preferences'] ? sanitize_text_field($data['day_preferences']) : null;
        }
        if (array_key_exists('season_end_date', $data)) {
            $schedule_data['season_end_date'] = null !== $data['season_end_date'] ? absint($data['season_end_date']) : null;
        }

        // Only touch the per-schedule Ad-Slot Profile override when the caller supplies it.
        if (array_key_exists('ad_slot_profile_id', $data)) {
            $schedule_data['ad_slot_profile_id'] = absint($data['ad_slot_profile_id']);
        }

        $existing = !empty($data['id']) ? $this->repository->get_by_id(absint($data['id'])) : null;

        // The edit form sends dates without seconds; the same minute means the date did not change.
        if (
            $existing
            && is_numeric($next_run)
            && intdiv((int) $next_run, MINUTE_IN_SECONDS) === intdiv((int) $existing->next_run, MINUTE_IN_SECONDS)
        ) {
            $next_run                  = (int) $existing->next_run;
            $schedule_data['next_run'] = $next_run;
        }

        // Start on a day and time the schedule's timing rules allow.
        $rule_keys = array('blackout_dates', 'time_window_start', 'time_window_end', 'day_preferences', 'season_end_date');
        $rules     = array_intersect_key($schedule_data, array_flip($rule_keys));
        if ($existing) {
            $rules = array_merge(array_intersect_key((array) $existing, array_flip($rule_keys)), $rules);
        }
        if (is_numeric($next_run) && array_filter($rules)) {
            $rules['frequency']        = $frequency;
            $schedule_data['next_run'] = AIPS_Schedule_Rules::next_allowed((object) $rules, (int) $next_run);
        }

        // Saving a paused schedule as active turns it back on, as the on/off switch does.
        // Moving a recurring one out of a paused campaign lets it run again too.
        if ($existing && !empty($schedule_data['is_active']) && is_numeric($next_run)) {
            $campaigns   = AIPS_Campaigns_Repository::instance();
            $was_on_hold = 'once' !== $frequency
                && array_key_exists('campaign_id', $schedule_data)
                && $campaigns->is_on_hold($existing->campaign_id ?? 0)
                && !$campaigns->is_on_hold($schedule_data['campaign_id']);

            $schedule_data = array_merge(
                $schedule_data,
                $this->repository->get_reactivation_data($existing, array_merge($schedule_data, array('next_run' => $next_run)), $was_on_hold)
            );
        }

        if (!empty($data['id'])) {
            $schedule_id = absint($data['id']);
            if (
                $existing
                && ((string) $existing->next_run !== (string) $schedule_data['next_run'] || $existing->frequency !== $frequency)
            ) {
                // Slots of the old timetable must not be counted as missed.
                $schedule_data['last_success_run'] = 0;
            }
            $this->repository->update($schedule_id, $schedule_data);

            // Record update event in the schedule's persistent history container
            $history_container = $this->get_or_create_schedule_history($schedule_id, $existing);
            if ($history_container) {
                $user = wp_get_current_user();
                $user_label = ($user && $user->ID) ? $user->user_login : __('Unknown user', 'ai-post-scheduler');

                // Detect frequency change for a descriptive message
                $old_frequency = $existing ? $existing->frequency : '';
                if ($old_frequency && $old_frequency !== $frequency) {
                    $message = sprintf(
                        /* translators: 1: old frequency, 2: new frequency, 3: user login */
                        __('Schedule interval updated from "%1$s" to "%2$s" by %3$s', 'ai-post-scheduler'),
                        $old_frequency,
                        $frequency,
                        $user_label
                    );
                } else {
                    $message = sprintf(
                        /* translators: 1: user login */
                        __('Schedule updated by %s', 'ai-post-scheduler'),
                        $user_label
                    );
                }

                $history_container->record(
                    'activity',
                    $message,
                    array(
                        'event_type' => 'schedule_updated',
                        'event_status' => 'success',
                    ),
                    null,
                    array(
                        'schedule_id' => $schedule_id,
                        'user_id' => ($user ? $user->ID : 0),
                        'frequency' => $frequency,
                        'old_frequency' => $old_frequency,
                    )
                );
            }

            return $schedule_id;
        } else {
            $new_id = $this->repository->create($schedule_data);

            if ($new_id) {
                // Create a new persistent history container for this schedule
                $history_container = $this->history_service->create('schedule_lifecycle', array(
                    'schedule_id' => $new_id,
                ));

                if ($history_container && $history_container->get_id()) {
                    // Persist the history container ID on the schedule record
                    $this->repository->update($new_id, array(
                        'schedule_history_id' => $history_container->get_id(),
                    ));

                    $user = wp_get_current_user();
                    $user_label = ($user && $user->ID) ? $user->user_login : __('Unknown user', 'ai-post-scheduler');

                    $history_container->record(
                        'activity',
                        sprintf(
                            /* translators: 1: frequency, 2: user login */
                            __('Schedule created to run %1$s by %2$s', 'ai-post-scheduler'),
                            $frequency,
                            $user_label
                        ),
                        array(
                            'event_type' => 'schedule_created',
                            'event_status' => 'success',
                        ),
                        null,
                        array(
                            'schedule_id' => $new_id,
                            'user_id' => ($user ? $user->ID : 0),
                            'frequency' => $frequency,
                        )
                    );
                }
            }

            return $new_id;
        }
    }

    /**
     * Bulk-create schedule entries using the underlying repository.
     *
     * Uses the repository bulk method when available, with a safe fallback to
     * per-record creation so interface-compatible repository implementations do
     * not fatally error if they do not expose create_bulk().
     *
     * @param array $schedules Array of schedule data arrays.
     * @return int|false Number of rows inserted, or false on failure.
     */
    public function save_schedule_bulk( array $schedules ) {
        if ( empty( $schedules ) ) {
            return 0;
        }

        if ( is_callable( array( $this->repository, 'create_bulk' ) ) ) {
            return $this->repository->create_bulk( $schedules );
        }

        $created_count = 0;

        foreach ( $schedules as $schedule ) {
            $new_id = $this->repository->create( $schedule );

            if ( ! $new_id ) {
                return false;
            }

            $created_count++;
        }

        return $created_count;
    }

    /**
     * Load or create a persistent schedule lifecycle history container.
     *
     * If the schedule already has a schedule_history_id, load that container.
     * Otherwise create a new one and attach it.
     *
     * @param int         $schedule_id  Schedule ID.
     * @param object|null $schedule     Optional existing schedule record (avoids extra DB query).
     * @return AIPS_History_Container|null Container instance or null on failure.
     */
    private function get_or_create_schedule_history($schedule_id, $schedule = null) {
        if ($schedule === null) {
            $schedule = $this->repository->get_by_id($schedule_id);
        }

        if (!$schedule) {
            return null;
        }

        $history_repository = $this->history_repository;

        if (!empty($schedule->schedule_history_id)) {
            $container = AIPS_History_Container::load_existing($history_repository, $schedule->schedule_history_id);
            if ($container) {
                return $container;
            }
        }

        // No existing container — create one and attach it
        $container = $this->history_service->create('schedule_lifecycle', array(
            'schedule_id' => $schedule_id,
        ));

        if ($container && $container->get_id()) {
            $this->repository->update($schedule_id, array(
                'schedule_history_id' => $container->get_id(),
            ));
        }

        return $container;
    }

    public function toggle_active($id, $is_active) {
        $existing = $this->repository->get_by_id($id);
        $result = $this->repository->set_active($id, $is_active);

        if ($result !== false) {
            // Record enable/disable event in the schedule's persistent history container
            $history_container = $this->get_or_create_schedule_history($id, $existing);
            if ($history_container) {
                $user = wp_get_current_user();
                $user_label = ($user && $user->ID) ? $user->user_login : __('Unknown user', 'ai-post-scheduler');
                $action_label = $is_active ? __('enabled', 'ai-post-scheduler') : __('disabled', 'ai-post-scheduler');

                $history_container->record(
                    'activity',
                    sprintf(
                        /* translators: 1: enabled/disabled, 2: user login */
                        __('Schedule %1$s by %2$s', 'ai-post-scheduler'),
                        $action_label,
                        $user_label
                    ),
                    array(
                        'event_type' => $is_active ? 'schedule_enabled' : 'schedule_disabled',
                        'event_status' => 'success',
                    ),
                    null,
                    array(
                        'schedule_id' => $id,
                        'user_id' => ($user ? $user->ID : 0),
                        'is_active' => (int) $is_active,
                    )
                );
            }
        }

        return $result;
    }
    
    /**
     * Calculate the next run time for a schedule.
     *
     * @param string      $frequency  The frequency identifier.
     * @param string|null $start_time Optional start time.
     * @return string The next run time in MySQL datetime format.
     */
    public function calculate_next_run($frequency, $start_time = null) {
        return $this->interval_calculator->calculate_next_run($frequency, $start_time);
    }
    
    /**
     * Run a specific schedule immediately.
     *
     * @param int      $schedule_id      The schedule ID.
     * @param int|null $quantity_override Optional number of posts to generate, overriding the template's post_quantity.
     * @param bool     $advance_schedule Whether this run consumes the next scheduled occurrence.
     * @return int|WP_Error Post ID on success, or WP_Error on failure.
     */
    public function run_schedule_now($schedule_id, $quantity_override = null, $advance_schedule = true) {
        return $this->processor->process_single_schedule($schedule_id, $quantity_override, $advance_schedule);
    }

    /**
     * Continue an unfinished batch in the background.
     *
     * @param int $schedule_id Schedule ID.
     * @return array|WP_Error Dispatch summary with a `remaining` count.
     */
    public function resume_batch($schedule_id) {
        return $this->processor->resume_batch((int) $schedule_id);
    }

    /**
     * Run one due schedule queued as a single cron event.
     *
     * Called by WordPress cron on the aips_process_single_due_schedule hook.
     *
     * @param int $schedule_id Schedule ID.
     * @return void
     */
    public function process_queued_due_schedule($schedule_id) {
        $this->processor->process_queued_due_schedule((int) $schedule_id);
    }

    /**
     * Process scheduled posts that are due.
     *
     * Called by WordPress cron on the aips_generate_scheduled_posts hook.
     * Implements AIPS_Cron_Generation_Handler::process().
     */
    public function process(): void {
        $this->processor->process_due_schedules();
    }

    /**
     * Resume large-batch runs that were terminated before they finished.
     *
     * Called by the aips_resume_terminated_batches cron hook, which is queued
     * when the "Prevent AI Generation" setting is switched back off.
     *
     * @return array{resumed: int, finished: int, skipped: int, failed: int}
     */
    public function resume_terminated_batches(): array {
        if ($this->batch_resume_service === null) {
            $this->batch_resume_service = new AIPS_Schedule_Batch_Resume_Service(
                $this->repository,
                new AIPS_Batch_Queue_Service(),
                new AIPS_Schedule_Result_Handler(
                    $this->repository,
                    $this->history_service,
                    $this->history_repository,
                    new AIPS_Logger()
                ),
                new AIPS_Logger()
            );
        }

        return $this->batch_resume_service->resume_all();
    }

    /**
     * Process a single batch slice dispatched by the large-batch queue.
     *
     * Called by WordPress cron on the aips_process_schedule_batch hook.
     * Each invocation generates a specific slice of posts defined by
     * $start_index and $batch_size within a larger $total_quantity run.
     *
     * @param int    $schedule_id    Schedule ID.
     * @param int    $start_index    Zero-based index of the first post in this slice.
     * @param int    $batch_size     Number of posts to generate in this slice.
     * @param int    $total_quantity Total posts the schedule should generate overall.
     * @param string $correlation_id Correlation ID for distributed tracing.
     * @return void
     */
    public function process_batch(
        int $schedule_id,
        int $start_index,
        int $batch_size,
        int $total_quantity,
        string $correlation_id = ''
    ): void {
        $this->processor->process_batch_slice(
            $schedule_id,
            $start_index,
            $batch_size,
            $total_quantity,
            $correlation_id
        );
    }
}

<?php
/**
 * AIPS_Schedule_Result_Handler
 *
 * Handles post-execution logic for scheduled post generations:
 * cleanup, failure logging, success logging, and history container logic.
 *
 * @package AI_Post_Scheduler
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Schedule_Result_Handler {

    /**
     * @var AIPS_Schedule_Repository_Interface
     */
    private $repository;

    /**
     * @var AIPS_History_Service_Interface
     */
    private $history_service;

    /**
     * @var AIPS_History_Repository_Interface
     */
    private $history_repository;

    /**
     * @var AIPS_Logger_Interface
     */
    private $logger;

    /**
     * Constructor.
     *
     * @param AIPS_Schedule_Repository_Interface $repository
     * @param AIPS_History_Service_Interface $history_service
     * @param AIPS_History_Repository_Interface $history_repository
     * @param AIPS_Logger_Interface $logger
     */
    public function __construct(
        $repository,
        $history_service,
        $history_repository,
        $logger
    ) {
        $this->repository = $repository;
        $this->history_service = $history_service;
        $this->history_repository = $history_repository;
        $this->logger = $logger;
    }

    /**
     * Error codes considered systemic/transient infrastructure blocks where a
     * one-time schedule should back off and retry rather than deactivate.
     */
    const SYSTEMIC_ERROR_CODES = array(
        'circuit_breaker_open',
        'rate_limit_exceeded',
        'insufficient_quota',
        'ai_unavailable',
        'no_connector',
        'aips_generation_rate_limit_exceeded',
        'aips_generation_reservation_busy',
        'aips_subject_upgrade_pending',
        'aips_subject_busy',
        'aips_subject_history_unavailable',
    );

    /**
     * Determine whether a WP_Error represents a systemic/infrastructure failure.
     *
     * Shares AIPS_AI_Error_Classifier with the other generation flows, so provider
     * outages, timeouts and auth failures are deferred here too.
     *
     * @param WP_Error $error Error instance.
     * @return bool
     */
    public function is_systemic_error(WP_Error $error) {
        if (in_array((string) $error->get_error_code(), self::SYSTEMIC_ERROR_CODES, true)) {
            return true;
        }

        return AIPS_AI_Error_Classifier::is_systemic_generation_error($error, self::SYSTEMIC_ERROR_CODES);
    }

    /**
     * Determine whether a result means every post was deliberately skipped as a duplicate.
     *
     * @param mixed $result Post ID, array of post IDs, or WP_Error.
     * @return bool
     */
    public static function is_duplicate_skip($result): bool {
        return is_wp_error($result) && 'aips_duplicate_subject' === $result->get_error_code();
    }

    /**
     * Handle cleanup after automated execution (delete one-time, update recurring).
     *
     * @param object $schedule
     * @param mixed  $result Array of post IDs on success, WP_Error on failure.
     */
    public function handle_post_execution_cleanup($schedule, $result) {
        $is_skipped = self::is_duplicate_skip($result);
        $is_success = !is_wp_error($result);
        $now        = AIPS_DateTime::now()->timestamp();

        if ($schedule->frequency === 'once') {
            if ($is_success || $is_skipped) {
                // If it's a one-time schedule and successful or deliberately skipped, delete it
                $this->repository->delete($schedule->schedule_id);
                $this->logger->log($is_skipped ? 'One-time schedule skipped due to duplicate subjects and deleted' : 'One-time schedule completed and deleted', 'info', array('schedule_id' => $schedule->schedule_id));
            } else {
                if ($result instanceof WP_Error && $this->is_systemic_error($result)) {
                    $run_state = array();
                    if (!empty($schedule->run_state)) {
                        $decoded = is_string($schedule->run_state) ? json_decode($schedule->run_state, true) : (array) $schedule->run_state;
                        if (is_array($decoded)) {
                            $run_state = $decoded;
                        }
                    }

                    $attempts     = isset($run_state['systemic_attempts']) ? (int) $run_state['systemic_attempts'] + 1 : 1;
                    $max_attempts = max(1, (int) apply_filters('aips_once_schedule_max_systemic_attempts', 5));

                    if ($attempts < $max_attempts) {
                        $backoff  = min(6 * HOUR_IN_SECONDS, 300 * (int) pow(2, $attempts - 1));
                        $next_run = $now + $backoff;

                        $this->repository->update($schedule->schedule_id, array(
                            'is_active' => 1,
                            'status'    => 'active',
                            'next_run'  => $next_run,
                        ));
                        // Keep the batch progress so the retry only generates the missing posts.
                        $progress = array_intersect_key($run_state, array_flip(array('completed', 'total', 'done', 'slot_time', 'campaign_plan')));
                        $this->repository->update_run_state($schedule->schedule_id, array_merge($progress, array(
                            'status'            => 'deferred',
                            'error_code'        => $result->get_error_code(),
                            'error_message'     => $result->get_error_message(),
                            'systemic_attempts' => $attempts,
                            'next_run'          => $next_run,
                            'timestamp'         => AIPS_DateTime::now()->toIso8601(),
                        )));

                        $this->logger->log('One-time schedule deferred after systemic error', 'warning', array(
                            'schedule_id'       => $schedule->schedule_id,
                            'systemic_attempts' => $attempts,
                            'next_run'          => $next_run,
                            'error_code'        => $result->get_error_code(),
                        ));
                        return;
                    }
                }

                // If failed, deactivate it and set status to 'failed' to prevent infinite daily retries
				$this->repository->update($schedule->schedule_id, array(
					'is_active' => 0,
					'status' => 'failed',
					'last_run' => $now
				));
                $this->logger->log('One-time schedule failed and deactivated', 'info', array('schedule_id' => $schedule->schedule_id));

                // Log to the schedule's persistent lifecycle history container
                $fail_history = $this->get_or_create_schedule_history($schedule->schedule_id);
                if ($fail_history) {
                    $fail_history->record(
                        'activity',
                        sprintf(
                            __('One-time schedule "%s" failed and was deactivated', 'ai-post-scheduler'),
                            $schedule->name
                        ),
                        array(
                            'event_type' => 'schedule_failed',
                            'event_status' => 'failed',
                        ),
                        null,
                        array(
                            'schedule_id' => $schedule->schedule_id,
                            'template_id' => $schedule->template_id,
                            'error' => $result->get_error_message(),
                            'frequency' => $schedule->frequency,
                        )
                    );
                }
            }
		} else {
			// For recurring schedules, update last_run (attempted) and only update
			// last_success_run when at least one post was actually created.
			$this->repository->update_last_run($schedule->schedule_id, $now);
			if ($is_success && !empty($result)) {
				$success_ts = isset($schedule->slot_time) && (int) $schedule->slot_time > 0
					? (int) $schedule->slot_time
					: $now;
				$this->repository->update_last_success_run($schedule->schedule_id, $success_ts);
			} elseif ($is_skipped) {
				// The slot was handled. Without a ledger row the missed-run sweep would queue it again.
				if (!empty($schedule->slot_time) && class_exists('AIPS_Schedule_Missed_Runs_Repository')) {
					(new AIPS_Schedule_Missed_Runs_Repository())->record_skipped_slot((int) $schedule->schedule_id, (int) $schedule->slot_time);
				}
			} elseif (!$is_success && empty($schedule->missed_run_recorded) && class_exists('AIPS_Schedule_Missed_Runs_Repository')) {
				$slot_time = isset($schedule->slot_time) && (int) $schedule->slot_time > 0
					? (int) $schedule->slot_time
					: $now;
				$error_data = $result instanceof WP_Error ? $result->get_error_data() : array();
				$remaining  = is_array($error_data) && isset($error_data['remaining_quantity'])
					? max(1, (int) $error_data['remaining_quantity'])
					: max(1, (int) ($schedule->run_quantity ?? $schedule->post_quantity ?? 1));
				$post_ids   = is_array($error_data) && !empty($error_data['post_ids']) && is_array($error_data['post_ids'])
					? array_values(array_map('absint', $error_data['post_ids']))
					: array();
				$reason     = ($result instanceof WP_Error && 'failed_batch_slice' === $result->get_error_code())
					? 'failed_batch_slice'
					: 'failed_run';
				$missed_repo = new AIPS_Schedule_Missed_Runs_Repository();
				$missed_repo->record_missed_slot((int) $schedule->schedule_id, $slot_time, $reason, $remaining, $post_ids);
			}
		}
	}

    /**
     * Handle failure logging.
     *
     * @param object $schedule
     * @param WP_Error $result
     * @param object $history
     * @param bool $is_manual
     */
    public function handle_execution_failure($schedule, $result, $history, $is_manual) {
        $error_msg = $result->get_error_message();
        $history_id = (is_object($history) && method_exists($history, 'get_id')) ? $history->get_id() : 0;

        $this->logger->log('Schedule failed: ' . $error_msg, 'error', array(
            'schedule_id' => $schedule->schedule_id
        ));

        // Update the history record
        if ($history) {
            $history->record(
                'activity',
                sprintf(
                    $is_manual ? __('Manual execution of schedule "%s" failed: %s', 'ai-post-scheduler') : __('Schedule "%s" failed to generate post: %s', 'ai-post-scheduler'),
                    $schedule->name,
                    $error_msg
                ),
                array(
                    'event_type' => $is_manual ? 'manual_schedule_failed' : 'schedule_failed',
                    'event_status' => 'failed',
                ),
                null,
                array(
                    'schedule_id' => $schedule->schedule_id,
                    'template_id' => $schedule->template_id,
                    'error' => $error_msg,
                    'frequency' => $schedule->frequency,
                )
            );
        }

        if (!$is_manual) {
            do_action('aips_scheduler_error', array(
                'schedule_id'    => $schedule->schedule_id,
                'template_id'    => $schedule->template_id,
                'schedule_name'  => $schedule->name,
                'error_code'     => $result->get_error_code(),
                'error_message'  => $error_msg,
                'frequency'      => $schedule->frequency,
                'history_id'     => $history_id,
                'correlation_id' => class_exists('AIPS_Correlation_ID') ? AIPS_Correlation_ID::get() : '',
                'creation_method'=> 'scheduled',
                'url'            => class_exists('AIPS_Admin_Menu_Helper') ? AIPS_Admin_Menu_Helper::get_page_url('schedule') : '',
                'dedupe_key'     => 'scheduler_failure_' . absint($schedule->schedule_id) . '_' . sanitize_key($result->get_error_code()),
                'dedupe_window'  => 900,
            ));

            // Dispatch schedule execution failed event
            do_action('aips_schedule_execution_failed', $schedule->schedule_id, $error_msg);
        }
    }

    /**
     * Record a run where every post was skipped as a duplicate.
     *
     * A skip is a configured outcome, so it raises no error notification and
     * dispatches neither the failed nor the completed event.
     *
     * @param object      $schedule  Schedule object.
     * @param WP_Error    $result    Skip result.
     * @param object|null $history   Schedule history container.
     * @param bool        $is_manual Whether the run was started by hand.
     * @return void
     */
    public function handle_execution_skipped($schedule, WP_Error $result, $history, $is_manual) {
        $this->logger->log('Schedule skipped: ' . $result->get_error_message(), 'info', array(
            'schedule_id' => $schedule->schedule_id
        ));

        if (!$history) {
            return;
        }

        $history->record(
            'activity',
            sprintf(
                /* translators: 1: schedule name, 2: reason the run was skipped */
                __('Schedule "%1$s" created no posts: %2$s', 'ai-post-scheduler'),
                $schedule->name,
                $result->get_error_message()
            ),
            array(
                'event_type'   => AIPS_History_Event_Type::SCHEDULE_SKIPPED,
                'event_status' => AIPS_History_Event_Status::SKIPPED,
            ),
            null,
            array(
                'schedule_id' => $schedule->schedule_id,
                'template_id' => isset($schedule->template_id) ? $schedule->template_id : 0,
                'frequency'   => isset($schedule->frequency) ? $schedule->frequency : '',
                'is_manual'   => (bool) $is_manual,
            )
        );
    }

    /**
     * Handle success logging.
     *
     * @param object $schedule
     * @param mixed $result
     * @param object $history
     * @param bool $is_manual
     */
    public function handle_execution_success($schedule, $result, $history, $is_manual) {
        // Handle $result as an array of post IDs (or a single ID for safety/legacy callers)
        $post_ids = is_array($result) ? $result : array($result);

        $this->logger->log('Schedule completed successfully', 'info', array(
            'schedule_id' => $schedule->schedule_id,
            'post_ids' => $post_ids
        ));

        // For logging, we'll base the status on the first post generated, or summarize
        $first_post_id = !empty($post_ids) ? $post_ids[0] : 0;
        $post = get_post($first_post_id);

        if ($post) {
            $event_status = ($post->post_status === 'draft') ? 'draft' : 'success';
            $event_type = ($post->post_status === 'draft') ? 'post_draft' : 'post_published';

            if ($is_manual) {
                $event_type = 'manual_schedule_completed';
                $event_status = 'success';
            }

            $post_title_summary = $post->post_title;
            if (count($post_ids) > 1) {
                $post_title_summary .= ' ' . sprintf(__('(and %d more)', 'ai-post-scheduler'), count($post_ids) - 1);
            }

            // Update the history record
            $history->record(
                'activity',
                sprintf(
                    __('%s created by schedule "%s": %s', 'ai-post-scheduler'),
                    (count($post_ids) > 1) ? __('Posts', 'ai-post-scheduler') : (($post->post_status === 'draft') ? __('Draft', 'ai-post-scheduler') : __('Post', 'ai-post-scheduler')),
                    $schedule->name,
                    $post_title_summary
                ),
                array(
                    'event_type' => $event_type,
                    'event_status' => $event_status,
                ),
                null,
                array(
                    'schedule_id' => $schedule->schedule_id,
                    'post_id' => $result,
                    'template_id' => $schedule->template_id,
                    'post_status' => $post->post_status,
                    'frequency' => $schedule->frequency,
                )
            );
        }

        if (!$is_manual) {
            // Dispatch schedule execution completed event
            do_action('aips_schedule_execution_completed', $schedule->schedule_id, $result, $schedule);
        }
    }

    /**
     * Handle early termination when a higher-level setting blocks AI execution.
     *
     * @param object $schedule
     * @param object $history
     * @param bool   $is_manual
     * @param string $setting_label
     * @param array  $options {
     *     Optional termination behavior.
     *
     *     @type string $message_override Custom history/log message.
     *     @type string $event_type       Custom history event type.
     *     @type int    $total            Optional requested quantity.
     *     @type int    $completed        Optional completed quantity.
     *     @type bool   $update_last_run  Whether to persist last_run.
     *     @type int    $restore_next_run Optional timestamp restored onto the schedule.
     *     @type array  $run_state        Extra run_state fields.
     * }
     * @return WP_Error
     */
    public function handle_execution_terminated_by_setting($schedule, $history, $is_manual, $setting_label, array $options = array()) {
        $setting_label = (string) $setting_label;
        $message = isset($options['message_override']) && is_string($options['message_override']) && $options['message_override'] !== ''
            ? $options['message_override']
            : sprintf(
                /* translators: %s: name of the setting that blocked the run. */
                __('Schedule was terminated early due to %s being enabled.', 'ai-post-scheduler'),
                $setting_label
            );
        $event_type = isset($options['event_type']) && is_string($options['event_type']) && $options['event_type'] !== ''
            ? $options['event_type']
            : ($is_manual
                ? AIPS_History_Event_Type::MANUAL_SCHEDULE_TERMINATED
                : AIPS_History_Event_Type::SCHEDULE_TERMINATED);
        $completed = isset($options['completed']) ? max(0, absint($options['completed'])) : 0;
        $total = isset($options['total']) ? max(0, absint($options['total'])) : 0;
        $run_state = array(
            'status'        => AIPS_History_Event_Status::TERMINATED,
            'error_code'    => 'ai_calls_disabled',
            'error_message' => $message,
            'completed'     => $completed,
            'total'         => $total,
            'timestamp'     => AIPS_DateTime::now()->toIso8601(),
        );

        if (isset($options['run_state']) && is_array($options['run_state'])) {
            $run_state = array_merge($run_state, $options['run_state']);
        }

        if (!isset($run_state['systemic_attempts']) && !empty($schedule->run_state)) {
            $prior_run_state = is_string($schedule->run_state) ? json_decode($schedule->run_state, true) : (array) $schedule->run_state;
            if (is_array($prior_run_state) && isset($prior_run_state['systemic_attempts'])) {
                $run_state['systemic_attempts'] = (int) $prior_run_state['systemic_attempts'];
            }
        }

        $this->repository->update_run_state($schedule->schedule_id, $run_state);

        if (array_key_exists('restore_next_run', $options) && $options['restore_next_run'] !== null) {
            $this->repository->update($schedule->schedule_id, array(
                'next_run' => (int) $options['restore_next_run'],
            ));
        }

        if (!empty($options['update_last_run'])) {
            $this->repository->update_last_run($schedule->schedule_id, AIPS_DateTime::now()->timestamp());
        }

        $this->logger->log(
            'Schedule execution terminated by setting: ' . $message,
            'info',
            array(
                'schedule_id' => $schedule->schedule_id,
                'event_type'  => $event_type,
            )
        );

        if ($history) {
            $history->record(
                'activity',
                $message,
                array(
                    'event_type'   => $event_type,
                    'event_status' => AIPS_History_Event_Status::TERMINATED,
                ),
                null,
                array(
                    'schedule_id'   => $schedule->schedule_id,
                    'template_id'   => isset($schedule->template_id) ? $schedule->template_id : 0,
                    'frequency'     => isset($schedule->frequency) ? $schedule->frequency : '',
                    'setting_name'  => $setting_label,
                    'completed'     => $completed,
                    'total'         => $total,
                    'correlation_id'=> class_exists('AIPS_Correlation_ID') ? AIPS_Correlation_ID::get() : '',
                )
            );

            // Close the container with its own terminal status. Without this the
            // history row stays in 'processing' forever, and metrics that count
            // terminated runs by status would never see the run.
            $history->complete_terminated($message);
        }

        return new WP_Error('ai_calls_disabled', $message);
    }

    /**
     * Load the schedule's persistent lifecycle history container, or create one if missing.
     *
     * @param int $schedule_id Schedule ID.
     * @return AIPS_History_Container|null Container instance or null on failure.
     */
    public function get_or_create_schedule_history($schedule_id) {
        $schedule = $this->repository->get_by_id($schedule_id);

        if (!$schedule) {
            return null;
        }

        if (!empty($schedule->schedule_history_id)) {
            $container = class_exists('AIPS_History_Container') ? AIPS_History_Container::load_existing($this->history_repository, $schedule->schedule_history_id) : null;
            if ($container) {
                return $container;
            }
        }

        // No existing container — create one and attach it to the schedule
        $container = $this->history_service->create('schedule_lifecycle', array(
            'schedule_id'     => $schedule_id,
            'creation_method' => 'schedule_lifecycle',
        ));

        if ($container && $container->get_id()) {
            $this->repository->update($schedule_id, array(
                'schedule_history_id' => $container->get_id(),
            ));
        }

        return $container;
    }
}

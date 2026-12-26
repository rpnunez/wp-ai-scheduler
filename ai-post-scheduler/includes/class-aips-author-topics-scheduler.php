<?php
/**
 * Author Topics Scheduler
 *
 * Handles scheduled generation of topics for authors.
 * Separate from post generation scheduling.
 *
 * @package AI_Post_Scheduler
 * @since 1.8.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Author_Topics_Scheduler
 *
 * Schedules and executes topic generation for authors.
 */
class AIPS_Author_Topics_Scheduler extends AIPS_Author_Slice_Scheduler_Base {

	/**
	 * WordPress cron hook name for per-author topic-generation slices.
	 *
	 * @var string
	 */
	const SLICE_HOOK = 'aips_process_author_topics_slice';

	/**
	 * Default minimum number of due authors that triggers per-author batching.
	 *
	 * When more than this many authors are due, individual single events are
	 * dispatched for each author rather than processing all of them inline.
	 * Override via the 'aips_author_topics_batch_threshold' filter.
	 *
	 * @var int
	 */
	const DEFAULT_BATCH_THRESHOLD = 3;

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

	/**
	 * @var AIPS_Author_Topics_Generator Generator for topics
	 */
	private $topics_generator;

	/**
	 * @var AIPS_Interval_Calculator Calculator for scheduling intervals
	 */
	private $interval_calculator;

	/**
	 * @var AIPS_Notifications Notifications service
	 */
	private $notifications;

	/**
	 * @var AIPS_Batch_Queue_Service|null Lazy-loaded batch queue service.
	 */
	private $batch_queue_service;

	/**
	 * @var bool Whether the most recent generate_topics_for_author() call hit a systemic error.
	 */
	private $last_run_was_systemic_error = false;

	/**
	 * Initialize the scheduler.
	 */
	public function __construct() {
		$this->authors_repository = new AIPS_Authors_Repository();
		$this->topics_generator = new AIPS_Author_Topics_Generator();
		$this->logger = new AIPS_Logger();
		$this->interval_calculator = new AIPS_Interval_Calculator();
		$this->history_service = new AIPS_History_Service();
		$this->notifications = new AIPS_Notifications();
		$this->job_scheduler = new AIPS_Job_Scheduler();
	}

	/**
	 * Get the cron hook name for this scheduler's slice processing.
	 *
	 * @return string The WordPress cron hook name.
	 */
	protected function get_slice_hook(): string {
		return self::SLICE_HOOK;
	}

	/**
	 * Get the filter name for stagger seconds configuration.
	 *
	 * @return string The WordPress filter name.
	 */
	protected function get_stagger_filter(): string {
		return 'aips_author_topics_slice_stagger_seconds';
	}

	/**
	 * Get the default stagger seconds value.
	 *
	 * @return int Default number of seconds between author slices.
	 */
	protected function get_default_stagger_seconds(): int {
		return 10;
	}

	/**
	 * Get the history service type for this scheduler.
	 *
	 * @return string Type string for history service.
	 */
	protected function get_history_type(): string {
		return 'author_topic_generation';
	}

	/**
	 * Get the human-readable log type for this scheduler.
	 *
	 * @return string Log type.
	 */
	protected function get_log_type(): string {
		return 'author-topics';
	}

	/**
	 * Get the retry cron hook name for this scheduler.
	 *
	 * @return string The WordPress cron hook name for retries.
	 */
	protected function get_retry_hook(): string {
		return 'aips_retry_failed_author_slices_topics';
	}

	/**
	 * Lazy-load the batch queue service.
	 *
	 * @return AIPS_Batch_Queue_Service
	 */
	private function get_batch_queue_service(): AIPS_Batch_Queue_Service {
		if ( $this->batch_queue_service === null ) {
			$this->batch_queue_service = new AIPS_Batch_Queue_Service();
		}
		return $this->batch_queue_service;
	}
	
	/**
	 * Process topic generation for all due authors.
	 *
	 * When the number of due authors meets or exceeds the configured threshold
	 * (aips_author_topics_batch_threshold), individual single cron events are
	 * dispatched for each author instead of processing all of them inline.
	 * This prevents PHP timeout issues when many authors are due simultaneously.
	 *
	 * This is called by WordPress cron on the scheduled interval.
	 */
	public function process_topic_generation() {
		$this->logger->log('Starting scheduled topic generation', 'info');

		$config = AIPS_Config::get_instance();
		if ($config->is_scheduled_ai_generation_prevented()) {
			$this->logger->log('Scheduled topic generation paused: AI generation is globally prevented.', 'info');
			return;
		}

		$resilience = AIPS_Container::get_instance()->has(AIPS_Resilience_Service::class)
			? AIPS_Container::get_instance()->make(AIPS_Resilience_Service::class)
			: new AIPS_Resilience_Service($this->logger, $config);
		if ($resilience->is_blocking()) {
			$this->logger->log('Circuit breaker is open; deferring scheduled topic generation.', 'warning');
			return;
		}
		
		// Get all authors due for topic generation
		$due_authors = $this->authors_repository->get_due_for_topic_generation();
		
		if (empty($due_authors)) {
			$this->logger->log('No authors due for topic generation', 'info');
			return;
		}

		$author_count = count($due_authors);
		$this->logger->log("Found {$author_count} authors due for topic generation", 'info');

		// Determine whether to dispatch per-author slices.
		$threshold = max(1, (int) apply_filters('aips_author_topics_batch_threshold', self::DEFAULT_BATCH_THRESHOLD));

		if ( $author_count >= $threshold ) {
			$this->dispatch_author_slices( $due_authors );
			return;
		}
		
		// Below threshold — process inline (original behaviour).
		foreach ($due_authors as $author) {
			AIPS_Correlation_ID::generate();
			try {
				$this->generate_topics_for_author($author);
			} finally {
				AIPS_Correlation_ID::reset();
			}
			if ($this->last_run_was_systemic_error) {
				$this->logger->log('Stopping inline topic generation batch after system-wide error.', 'warning');
				break;
			}
		}
		
		$this->logger->log('Completed scheduled topic generation', 'info');
	}

	/**
	 * Job-manager slice for one author. Payload key is author_id.
	 *
	 * @param AIPS_Job_Context $context
	 * @return AIPS_Job_Slice_Result
	 */
	public function handle_job_slice( AIPS_Job_Context $context ): AIPS_Job_Slice_Result {
		$payload   = $context->get_payload();
		$author_id = isset( $payload['author_id'] ) ? (int) $payload['author_id'] : ( isset( $payload['id'] ) ? (int) $payload['id'] : 0 );
		if ( $author_id <= 0 ) {
			return AIPS_Job_Slice_Result::failure( array( 'Author topic slice is missing author_id.' ) );
		}

		$correlation_id = isset( $payload['correlation_id'] ) ? (string) $payload['correlation_id'] : '';
		$succeeded      = $this->run_author_slice( $author_id, $correlation_id );
		if ( ! $succeeded ) {
			return AIPS_Job_Slice_Result::failure( array( sprintf( 'Topic generation failed for author %d.', $author_id ) ) );
		}

		return AIPS_Job_Slice_Result::success( 1 );
	}

	/**
	 * Execute topic generation for a single author slice.
	 *
	 * @param int    $author_id      ID of the author to process.
	 * @param string $correlation_id Correlation ID for tracing.
	 * @return bool True on success, false when author is missing, paused, deferred, or generation fails.
	 */
	private function run_author_slice( int $author_id, string $correlation_id = '' ): bool {
		if ( ! empty( $correlation_id ) ) {
			AIPS_Correlation_ID::set( $correlation_id );
		} else {
			AIPS_Correlation_ID::generate();
		}

		try {
			$config = AIPS_Config::get_instance();
			if ( $config->is_scheduled_ai_generation_prevented() ) {
				$this->logger->log( "Author topics slice {$author_id} paused: AI generation is globally prevented.", 'info' );
				return false;
			}

			$resilience = AIPS_Container::get_instance()->has( AIPS_Resilience_Service::class )
				? AIPS_Container::get_instance()->make( AIPS_Resilience_Service::class )
				: new AIPS_Resilience_Service( $this->logger, $config );
			if ( $resilience->is_blocking() ) {
				$this->logger->log( "Circuit breaker is open; deferring author topics slice {$author_id}.", 'warning' );
				return false;
			}

			$author = $this->authors_repository->get_by_id( $author_id );
			if ( ! $author ) {
				$this->logger->log(
					"Author topics slice: author {$author_id} not found — skipping.",
					'warning'
				);
				return false;
			}

			return (bool) $this->generate_topics_for_author( $author );
		} finally {
			AIPS_Correlation_ID::reset();
		}
	}

	/**
	 * Process topic generation for a single author slice.
	 *
	 * This is the callback for the `aips_process_author_topics_slice` cron hook.
	 * It loads the author by ID and calls generate_topics_for_author().
	 *
	 * @param int    $author_id      ID of the author to process.
	 * @param string $correlation_id Correlation ID for tracing.
	 */
	public function process_author_slice( int $author_id, string $correlation_id = '' ): void {
		$this->run_author_slice( $author_id, $correlation_id );
	}

	/**
	 * Retry failed author topic slices.
	 *
	 * This is the callback for the `aips_retry_failed_author_slices_topics` cron hook.
	 * It re-attempts to dispatch slice events for authors that failed to schedule earlier.
	 *
	 * @param string $author_ids_json JSON-encoded array of author IDs.
	 * @param string $correlation_id  Correlation ID for tracing.
	 */
	public function retry_failed_topic_slices( string $author_ids_json, string $correlation_id = '' ): void {
		$this->retry_failed_slices( $author_ids_json, $correlation_id );
	}

	/**
	 * Record what triggered an author topic generation history container.
	 *
	 * @param object $history         History container.
	 * @param object $author          Author object.
	 * @param string $creation_method Creation method ('scheduled' or 'manual').
	 * @return void
	 */
	private function record_topic_generation_trigger($history, $author, $creation_method) {
		AIPS_Generation_Trigger::record(
			$history,
			array(
				'event'       => __('Author topic generation', 'ai-post-scheduler'),
				'author_id'   => (int) $author->id,
				'author_name' => isset($author->name) ? (string) $author->name : '',
			),
			$creation_method
		);
	}

	/**
	 * Record the outcome of a topic generation run in its own History container.
	 *
	 * @param object          $author          Author object.
	 * @param array|WP_Error  $result          Generator result.
	 * @param string          $creation_method 'scheduled' or 'manual'.
	 * @return void
	 */
	private function record_topic_generation_history($author, $result, $creation_method) {
		$history = $this->history_service->create('author_topic_generation', array(
			'author_id' => $author->id,
		));
		if (!$history) {
			return;
		}
		$this->record_topic_generation_trigger($history, $author, $creation_method);
		$this->record_sources_selection_history($history);

		if (is_wp_error($result)) {
			$history->record(
				'activity',
				sprintf(
					__('Failed to generate topics for author "%s": %s', 'ai-post-scheduler'),
					$author->name,
					$result->get_error_message()
				),
				array(
					'event_type' => 'author_topic_generation',
					'event_status' => 'failed',
				),
				null,
				array(
					'author_id' => $author->id,
					'author_name' => $author->name,
					'field_niche' => $author->field_niche,
					'requested_quantity' => $author->topic_generation_quantity,
					'error' => $result->get_error_message(),
				)
			);
			$history->complete_failure($result->get_error_message());
			return;
		}

		// $result is an array of topic data on success
		$topic_count = is_array($result) ? count($result) : 0;
		$history->record(
			'activity',
			sprintf(
				__('Generated %d topics for author "%s"', 'ai-post-scheduler'),
				$topic_count,
				$author->name
			),
			array(
				'event_type' => 'author_topic_generation',
				'event_status' => 'success',
			),
			null,
			array(
				'author_id' => $author->id,
				'author_name' => $author->name,
				'field_niche' => $author->field_niche,
				'topics_generated' => $topic_count,
				'requested_quantity' => $author->topic_generation_quantity,
			)
		);
		$history->complete_success();
	}

	/** Preserve diagnostics and provenance for successful and failed topic requests. */
	private function record_sources_selection_history($history) {
		if (!$this->topics_generator || !method_exists($this->topics_generator, 'get_last_sources_selection')) {
			return;
		}
		$selection = $this->topics_generator->get_last_sources_selection();
		foreach ($selection['diagnostics'] ?? array() as $diagnostic) {
			$history->record('warning', __('Source selection needs attention.', 'ai-post-scheduler'), $diagnostic, null, array(
				'component' => 'topics',
				'source_selection_diagnostic' => $diagnostic,
			));
		}
		if (!empty($selection['snapshots'])) {
			$history->record('activity', __('Included source references in topic generation request.', 'ai-post-scheduler'), array('snapshots' => $selection['snapshots']), null, array(
				'component' => 'topics',
				'source_snapshots' => $selection['snapshots'],
				'source_group_ids' => $selection['group_ids'] ?? array(),
			));
		}
	}

	/**
	 * Generate topics for a specific author.
	 *
	 * @param object $author          Author object from database.
	 * @param string $creation_method Creation method recorded in History. Defaults to 'scheduled'.
	 * @return bool True on success, false on failure.
	 */
	public function generate_topics_for_author($author, $creation_method = 'scheduled') {
		$this->last_run_was_systemic_error = false;
		$this->logger->log("Generating topics for author: {$author->name} (ID: {$author->id})", 'info');
		
		// Generate topics using the generator
		$result = $this->topics_generator->generate_topics($author);
		
		if (is_wp_error($result)) {
			$this->logger->log("Failed to generate topics for author {$author->id}: " . $result->get_error_message(), 'error');
			
			$this->record_topic_generation_history($author, $result, $creation_method);

			// Quota, rate limit, open breaker or missing connector: the provider
			// is unavailable, not this author. Keep the due slot so the next
			// hourly tick retries it; on success, update_author_schedule() catches
			// up to the next future slot with the phase preserved.
			if (AIPS_AI_Error_Classifier::is_systemic_generation_error($result)) {
				$this->last_run_was_systemic_error = true;
				$this->logger->log(
					sprintf(
						'Keeping topic slot for author %d after a system-wide error (%s); it will be retried on the next run.',
						(int) $author->id,
						AIPS_AI_Error_Classifier::get_generation_error_cause($result)
					),
					'warning'
				);
				return false;
			}

			// Author-specific failure: advance so a bad prompt can't retry forever.
			$this->update_author_schedule($author);
			return false;
		}
		
		// Update the author's next run time
		$this->update_author_schedule($author);
		
		$topic_count = is_array($result) ? count($result) : 0;
		$this->record_topic_generation_history($author, $result, $creation_method);
		
		$this->logger->log("Successfully generated topics for author {$author->id}", 'info');

		// Create admin bar notification
		$this->notifications->author_topics_generated($author->name, $topic_count, $author->id);

		return true;
	}
	
	/**
	 * Update the author's topic generation schedule.
	 *
	 * @param object $author          Author object from database.
	 * @param bool   $use_future_slot Whether this run uses up a slot that is not due yet. Only
	 *                                successful manual runs do; otherwise a future slot stays put.
	 * @param bool   $succeeded       Whether topic generation succeeded.
	 */
	private function update_author_schedule($author, $use_future_slot = false, $succeeded = true) {
		$base_run = !empty($author->topic_generation_next_run) ? (int) $author->topic_generation_next_run : AIPS_DateTime::now()->timestamp();

		// Advance from the scheduled slot to preserve phase and time-of-day.
		$next_run = $use_future_slot
			? $this->interval_calculator->calculate_next_run_after_using_slot($author->topic_generation_frequency, $base_run)
			: $this->interval_calculator->calculate_next_run($author->topic_generation_frequency, $base_run);

		// On failure with a future slot that stayed put, avoid overwriting topic_generation_last_run.
		if (!$succeeded && !empty($author->topic_generation_next_run) && (int) $next_run === (int) $author->topic_generation_next_run) {
			return;
		}
		
		$this->authors_repository->update_topic_generation_schedule($author->id, $next_run);
		
		$this->logger->log("Updated topic generation schedule for author {$author->id}. Next run: {$next_run}", 'info');
	}
	
	/**
	 * Manually trigger topic generation for an author (e.g., from admin UI).
	 *
	 * @param int  $author_id           Author ID.
	 * @param bool $advance_schedule    Whether to update the author's next run.
	 * @param bool $apply_auto_approval Whether to apply author auto-approval rules. Default true.
	 * @param bool $use_future_slot     Whether a successful advancing run also uses up a slot that is
	 *                                  not due yet. Default true.
	 * @return array|WP_Error Array of generated topics or WP_Error on failure.
	 */
	public function generate_now($author_id, $advance_schedule = true, $apply_auto_approval = true, $use_future_slot = true) {
		$author = $this->authors_repository->get_by_id($author_id);
		
		if (!$author) {
			return new WP_Error('invalid_author', 'Author not found');
		}

		$result = $this->topics_generator->generate_topics($author, $apply_auto_approval);

		// Manual runs get the same History container as cron runs.
		$this->record_topic_generation_history($author, $result, 'manual');

		// Keep manual "Run Now" behavior aligned with cron runs: preserve the
		// scheduled slot on system-wide provider errors, while still advancing on
		// success or author-specific errors.
		if ($advance_schedule && (!is_wp_error($result) || !AIPS_AI_Error_Classifier::is_systemic_generation_error($result))) {
			// A failed run leaves a future slot in place, as template schedules do.
			$this->update_author_schedule($author, $use_future_slot && !is_wp_error($result), !is_wp_error($result));
		}

		return $result;
	}
}

<?php
/**
 * Embeddings Cron Handler
 *
 * Background worker for processing topic embeddings in batches.
 * Processes approved topics incrementally to avoid timeouts.
 *
 * @package AI_Post_Scheduler
 * @since 2.1.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Embeddings_Cron
 *
 * Handles background processing of topic embeddings for authors.
 */
class AIPS_Embeddings_Cron {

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
	 * @var AIPS_Logger_Interface Logger instance
	 */
	private $logger;

	/**
	 * @var AIPS_History_Service_Interface History service for logging
	 */
	private $history_service;

	/**
	 * @var AIPS_Job_Scheduler Job scheduler service
	 */
	private $job_scheduler;

	/**
	 * @var AIPS_Cron_Backend_Interface Cron backend adapter
	 */
	private $cron_backend;

	/**
	 * Initialize the cron handler.
	 *
	 * @param AIPS_Logger_Interface|null          $logger          Logger instance.
	 * @param AIPS_History_Service_Interface|null $history_service History service.
	 * @param AIPS_Job_Scheduler|null             $job_scheduler   Job scheduler service.
	 * @param AIPS_Cron_Backend_Interface|null    $cron_backend    Cron backend adapter.
	 */
	public function __construct(
		?AIPS_Logger_Interface $logger = null,
		?AIPS_History_Service_Interface $history_service = null,
		?AIPS_Job_Scheduler $job_scheduler = null,
		?AIPS_Cron_Backend_Interface $cron_backend = null
	) {
		$container             = AIPS_Container::get_instance();
		$this->logger          = $logger ?: ($container->has(AIPS_Logger_Interface::class) ? $container->make(AIPS_Logger_Interface::class) : new AIPS_Logger());
		$this->history_service = $history_service ?: ($container->has(AIPS_History_Service_Interface::class) ? $container->make(AIPS_History_Service_Interface::class) : new AIPS_History_Service());
		$this->job_scheduler   = $job_scheduler ?: new AIPS_Job_Scheduler();
		$this->cron_backend    = $cron_backend ?: ($container->has(AIPS_Cron_Backend_Interface::class) ? $container->make(AIPS_Cron_Backend_Interface::class) : AIPS_Cron_Backend_Resolver::resolve());
	}

	/**
	 * Process a batch of topic embeddings for an author.
	 *
	 * Called by the 'aips_process_author_embeddings' action hook.
	 * Re-schedules itself if more work remains for the author.
	 *
	 * @param array $args Arguments array with keys: author_id, batch_size, last_processed_id.
	 * @return void
	 */
	public function process_author_embeddings($args) {
		$author_id = isset($args['author_id']) ? absint($args['author_id']) : 0;
		$batch_size = isset($args['batch_size']) ? absint($args['batch_size']) : 20;
		$last_processed_id = isset($args['last_processed_id']) ? absint($args['last_processed_id']) : 0;

		if (!$author_id) {
			$this->logger->log('Embeddings cron: Invalid author_id', 'error');
			return;
		}

		if (!AIPS_Config::get_instance()->get_option('aips_embeddings_enabled', true)) {
			$this->logger->log('Embeddings cron: Vector embeddings system is disabled in settings. Skipping author embeddings batch.', 'info');
			delete_transient("aips_embeddings_progress_{$author_id}");
			return;
		}

		$this->logger->log(
			sprintf(
				'Processing embeddings batch for author %d (batch_size: %d, last_processed_id: %d)',
				$author_id,
				$batch_size,
				$last_processed_id
			),
			'info'
		);

		// Get or create history container for this author's embeddings processing
		$history = $this->get_or_create_history_container($author_id);

		// Record batch start
		$history->record(
			'activity',
			sprintf(
				__('Processing embeddings batch: batch_size=%d, last_processed_id=%d', 'ai-post-scheduler'),
				$batch_size,
				$last_processed_id
			),
			array(
				'event_type' => 'embeddings_batch_start',
				'event_status' => 'processing',
			),
			null,
			array(
				'author_id'         => $author_id,
				'batch_size'        => $batch_size,
				'last_processed_id' => $last_processed_id,
			)
		);

		$similarity_evaluator = AIPS_Container::get_instance()->has(AIPS_Similarity_Evaluator::class)
			? AIPS_Container::get_instance()->make(AIPS_Similarity_Evaluator::class)
			: new AIPS_Similarity_Evaluator();

		// Process the batch
		$result = $similarity_evaluator->process_approved_embeddings_batch(
			$author_id,
			$batch_size,
			$last_processed_id
		);

		if (is_wp_error($result)) {
			$this->logger->log(
				sprintf(
					'Embeddings batch failed for author %d: %s',
					$author_id,
					$result->get_error_message()
				),
				'error'
			);

			// Log error to history
			$history->record_error(
				sprintf(
					__('Embeddings batch processing failed: %s', 'ai-post-scheduler'),
					$result->get_error_message()
				),
				array(
					'author_id' => $author_id,
					'error_code' => 'EMBEDDINGS_BATCH_FAILED',
				),
				$result
			);

			$this->history_service->update_history_record(
				$history->get_id(),
				array(
					'status' => 'failed',
					'error_message' => $result->get_error_message(),
					'completed_at' => AIPS_DateTime::now()->timestamp(),
				)
			);

			// Delete progress transient on error
			delete_transient("aips_embeddings_progress_{$author_id}");
			return;
		}

		// Record batch completion
		$history->record(
			'activity',
			sprintf(
				__('Batch completed: %d success, %d failed, %d skipped', 'ai-post-scheduler'),
				$result['success'],
				$result['failed'],
				$result['skipped']
			),
			array(
				'event_type' => 'embeddings_batch_complete',
				'event_status' => 'success',
			),
			null,
			array(
				'author_id'         => $author_id,
				'success'           => $result['success'],
				'failed'            => $result['failed'],
				'skipped'           => $result['skipped'],
				'last_processed_id' => $result['last_processed_id'],
				'done'              => $result['done'],
				'processed_count'   => $result['processed_count'],
			)
		);

		// Store progress in transient for UI tracking
		$progress_data = array(
			'success'           => $result['success'],
			'failed'            => $result['failed'],
			'skipped'           => $result['skipped'],
			'last_processed_id' => $result['last_processed_id'],
			'done'              => $result['done'],
			'processed_count'   => $result['processed_count'],
			'timestamp'         => AIPS_DateTime::now()->timestamp(),
		);

		set_transient("aips_embeddings_progress_{$author_id}", $progress_data, HOUR_IN_SECONDS);

		// If not done, re-schedule the job
		if (!$result['done']) {
			$this->logger->log(
				sprintf(
					'More work remains for author %d (last_processed_id: %d). Re-scheduling...',
					$author_id,
					$result['last_processed_id']
				),
				'info'
			);

			$this->schedule_next_batch($author_id, $batch_size, $result['last_processed_id']);
		} else {
			$this->logger->log(
				sprintf(
					'Embeddings processing complete for author %d. Total: %d success, %d failed, %d skipped.',
					$author_id,
					$result['success'],
					$result['failed'],
					$result['skipped']
				),
				'info'
			);

			// Complete the history container
			$history->complete_success(array(
				'author_id' => $author_id,
				'total_success' => $result['success'],
				'total_failed' => $result['failed'],
				'total_skipped' => $result['skipped'],
			));

			// Delete progress transient on completion
			delete_transient("aips_embeddings_progress_{$author_id}");

			// Fire completion action hook
			do_action('aips_author_embeddings_completed', $author_id, $result);
		}
	}

	/**
	 * Get or create a history container for author embeddings processing.
	 *
	 * Looks for an existing incomplete container for this author, or creates a new one.
	 *
	 * @param int $author_id Author ID.
	 * @return AIPS_History_Container History container instance.
	 */
	private function get_or_create_history_container($author_id) {
		// Try to find existing incomplete container for this author
		$existing = $this->history_service->find_incomplete('author_embeddings', array(
			'author_id' => $author_id,
		));

		if ($existing) {
			return $existing;
		}

		// Create new history container
		$container = $this->history_service->create('author_embeddings', array(
			'author_id' => $author_id,
			'creation_method' => 'author_embeddings',
		));

		AIPS_Generation_Trigger::record(
			$container,
			array(
				'event'     => __('Embeddings processing', 'ai-post-scheduler'),
				'author_id' => (int) $author_id,
			),
			'author_embeddings'
		);

		return $container;
	}

	/**
	 * Schedule the next batch for an author.
	 *
	 * @param int $author_id         Author ID.
	 * @param int $batch_size        Batch size.
	 * @param int $last_processed_id Last processed topic ID.
	 * @return void
	 */
	private function schedule_next_batch($author_id, $batch_size, $last_processed_id) {
		$args = array(
			'author_id'         => $author_id,
			'batch_size'        => $batch_size,
			'last_processed_id' => $last_processed_id,
		);

		// Schedule to run in a few seconds via the central cron backend.
		// advance() takes a relative modifier string, not a bare number.
		$timestamp = AIPS_DateTime::now()->advance('+5 seconds')->timestamp();

		$this->cron_backend->schedule_single(
			$timestamp,
			'aips_process_author_embeddings',
			array($args),
			AIPS_Cron_Registry::GROUP_EMBEDDINGS
		);
	}
}

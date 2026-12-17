<?php
/**
 * Content Indexer Service
 *
 * Centralized semantic indexing engine for posts, custom post types, and topics.
 * Manages dual-engine batch processing (interactive AJAX & WP-Cron), vectorization,
 * relationship precomputation, and History API logging.
 *
 * @package AI_Post_Scheduler
 * @since 3.0.0
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Content_Indexer_Service
 *
 * Orchestrates indexing WordPress content into the unified vector store.
 */
class AIPS_Content_Indexer_Service {

	/**
	 * Legacy option flag set while an administrator paused the background queue.
	 */
	const QUEUE_PAUSED_OPTION = 'aips_indexer_queue_paused';

	/**
	 * Legacy option keys storing pending post and topic IDs prior to wp_aips_jobs migration.
	 */
	const LEGACY_POST_QUEUE_OPTION  = 'aips_pending_index_queue';
	const LEGACY_TOPIC_QUEUE_OPTION = 'aips_pending_topic_index_queue';

	/**
	 * Monotonic epoch options incremented by clear_index() to guard in-flight indexing writes.
	 */
	const CLEAR_EPOCH_POST_OPTION  = 'aips_indexer_clear_epoch_post';
	const CLEAR_EPOCH_TOPIC_OPTION = 'aips_indexer_clear_epoch_topic';

	/**
	 * @var AIPS_Embeddings_Repository
	 */
	private $embeddings_repo;

	/**
	 * @var AIPS_Relationships_Repository
	 */
	private $relationships_repo;

	/**
	 * @var AIPS_Embeddings_Service
	 */
	private $embeddings_service;

	/**
	 * @var AIPS_History_Service_Interface
	 */
	private $history_service;

	/**
	 * @var AIPS_Logger_Interface
	 */
	private $logger;

	/**
	 * @var AIPS_Author_Topics_Repository
	 */
	private $topics_repo;

	/**
	 * @var AIPS_Config
	 */
	private $config;

	/**
	 * @var AIPS_Similarity_Evaluator
	 */
	private $similarity_evaluator;

	/**
	 * @var AIPS_Cron_Backend_Interface
	 */
	private $cron_backend;

	/**
	 * @var AIPS_Relationship_Builder|null
	 */
	private $relationship_builder = null;

	/**
	 * @var AIPS_Job_Repository|null
	 */
	private $job_repo = null;

	/**
	 * @var AIPS_Job_Manager|null
	 */
	private $job_manager = null;

	/**
	 * Re-entrancy guard while importing legacy option-backed queues into wp_aips_jobs.
	 *
	 * @var bool
	 */
	private $migrating_legacy_queue = false;

	/**
	 * Initialize the content indexer service.
	 */
	public function __construct(
		?AIPS_Embeddings_Repository $embeddings_repo = null,
		?AIPS_Relationships_Repository $relationships_repo = null,
		?AIPS_Embeddings_Service $embeddings_service = null,
		?AIPS_History_Service_Interface $history_service = null,
		?AIPS_Logger_Interface $logger = null,
		?AIPS_Config $config = null,
		?AIPS_Author_Topics_Repository $topics_repo = null,
		?AIPS_Similarity_Evaluator $similarity_evaluator = null,
		?AIPS_Cron_Backend_Interface $cron_backend = null,
		?AIPS_Job_Repository $job_repo = null,
		?AIPS_Job_Manager $job_manager = null
	) {
		$container = AIPS_Container::get_instance();

		$this->embeddings_repo      = $embeddings_repo ?: ($container->has(AIPS_Embeddings_Repository::class) ? $container->make(AIPS_Embeddings_Repository::class) : new AIPS_Embeddings_Repository());
		$this->relationships_repo   = $relationships_repo ?: ($container->has(AIPS_Relationships_Repository::class) ? $container->make(AIPS_Relationships_Repository::class) : new AIPS_Relationships_Repository());
		$this->embeddings_service   = $embeddings_service ?: ($container->has(AIPS_Embeddings_Service::class) ? $container->make(AIPS_Embeddings_Service::class) : new AIPS_Embeddings_Service());
		$this->history_service      = $history_service ?: ($container->has(AIPS_History_Service_Interface::class) ? $container->make(AIPS_History_Service_Interface::class) : new AIPS_History_Service());
		$this->logger               = $logger ?: ($container->has(AIPS_Logger_Interface::class) ? $container->make(AIPS_Logger_Interface::class) : new AIPS_Logger());
		$this->config               = $config ?: AIPS_Config::get_instance();
		$this->topics_repo          = $topics_repo ?: ($container->has(AIPS_Author_Topics_Repository::class) ? $container->make(AIPS_Author_Topics_Repository::class) : new AIPS_Author_Topics_Repository());
		$this->similarity_evaluator = $similarity_evaluator ?: ($container->has(AIPS_Similarity_Evaluator::class) ? $container->make(AIPS_Similarity_Evaluator::class) : new AIPS_Similarity_Evaluator($this->config, $this->embeddings_repo, $this->embeddings_service));
		$this->cron_backend         = $cron_backend ?: ($container->has(AIPS_Cron_Backend_Interface::class) ? $container->make(AIPS_Cron_Backend_Interface::class) : AIPS_Cron_Backend_Resolver::resolve());
		$this->job_repo             = $job_repo;
		$this->job_manager          = $job_manager;
	}

	/**
	 * Lazily resolve AIPS_Job_Repository from the container when not injected.
	 *
	 * @return AIPS_Job_Repository
	 */
	private function get_job_repo(): AIPS_Job_Repository {
		if (null === $this->job_repo) {
			$this->job_repo = AIPS_Container::get_instance()->get_job_repository();
		}

		return $this->job_repo;
	}

	/**
	 * Lazily resolve AIPS_Job_Manager from the container when not injected.
	 *
	 * @return AIPS_Job_Manager
	 */
	private function get_job_manager(): AIPS_Job_Manager {
		if (null === $this->job_manager) {
			$this->job_manager = AIPS_Container::get_instance()->get_job_manager();
		}

		return $this->job_manager;
	}

	/**
	 * Read the current clear-epoch counter for an entity type ('post' or 'topic').
	 *
	 * @param string $object_type Entity type ('post' or 'topic').
	 * @return int
	 */
	private function get_clear_epoch(string $object_type): int {
		$option = ('topic' === $object_type) ? self::CLEAR_EPOCH_TOPIC_OPTION : self::CLEAR_EPOCH_POST_OPTION;
		return (int) get_option($option, 0);
	}

	/**
	 * Increment the clear-epoch counter(s) so in-flight indexing slices do not resurrect cleared vectors.
	 *
	 * @param string $object_type Optional entity filter ('post', 'topic', or '' for all).
	 * @return void
	 */
	private function bump_clear_epoch(string $object_type = ''): void {
		if ('' === $object_type || 'post' === $object_type) {
			update_option(self::CLEAR_EPOCH_POST_OPTION, $this->get_clear_epoch('post') + 1, false);
		}
		if ('' === $object_type || 'topic' === $object_type) {
			update_option(self::CLEAR_EPOCH_TOPIC_OPTION, $this->get_clear_epoch('topic') + 1, false);
		}
	}

	/**
	 * Index a single WordPress post or Custom Post Type.
	 *
	 * Generates embedding vector, stores it in aips_embeddings, precomputes relationships,
	 * and logs the event to History.
	 *
	 * @param int  $post_id WordPress post ID.
	 * @param bool $compute_relationships Whether to automatically compute related posts.
	 * @return true|WP_Error
	 */
	public function index_post($post_id, $compute_relationships = true) {
		if (!$this->embeddings_service->is_enabled()) {
			return new WP_Error('embeddings_disabled', __('The vector embeddings system is disabled in settings.', 'ai-post-scheduler'));
		}

		$post_id = absint($post_id);
		$post    = get_post($post_id);

		if (!$post) {
			return new WP_Error('post_not_found', __('Post not found.', 'ai-post-scheduler'));
		}

		$text = $this->get_post_text($post);
		if (empty($text)) {
			return new WP_Error('empty_content', __('Post has no indexable content.', 'ai-post-scheduler'));
		}

		$content_hash = md5($text);
		$existing     = $this->embeddings_repo->get_by_post_id($post_id);

		// Skip if text hasn't changed
		if ($existing && !empty($existing->content_hash) && $existing->content_hash === $content_hash) {
			if ($compute_relationships) {
				$this->recompute_relationships_for_post($post_id);
			}
			return true;
		}

		$start_time = microtime(true);
		$ai_config  = $this->config->get_ai_config();
		$configured_model = (string) $this->config->get_option('aips_embeddings_model');
		if ($configured_model === '') {
			$configured_model = !empty($ai_config['model']) ? (string) $ai_config['model'] : 'text-embedding-3-small';
		}
		$model    = $configured_model;
		$provider = (string) $this->config->get_option('aips_embeddings_provider');
		if ($provider === '') {
			$provider = 'default';
		}

		// Rich per-step logging (ai_request/ai_response/intermediate activities) can
		// balloon the history log for large reindex runs, so it is opt-in via setting.
		$verbose = (bool) $this->config->get_option('aips_indexer_verbose_history', false);

		// Create History container at the start of indexing. Only columns actually
		// persisted by AIPS_History_Repository::create() are passed; anything else
		// belongs in individual log entries below.
		$container = $this->history_service->create('content_indexing', array(
			'post_id'         => $post_id,
			'post_type'       => $post->post_type,
			'generated_title' => $post->post_title,
			'creation_method' => 'content_indexing',
			'correlation_id'  => AIPS_Correlation_ID::get(),
		));

		// Trigger entries add two log rows per indexed post, so (like the other
		// per-step logging) they are only written when verbose history is enabled.
		if ($verbose) {
			AIPS_Generation_Trigger::record(
				$container,
				array(
					'event'   => __('Content indexing', 'ai-post-scheduler'),
					'post_id' => $post_id,
				),
				AIPS_Generation_Trigger::detect_creation_method()
			);
		}

		$container->record(
			'activity',
			sprintf(__('Started content indexing for post #%d: "%s"', 'ai-post-scheduler'), $post_id, $post->post_title),
			array(
				'post_id'        => $post_id,
				'post_type'      => $post->post_type,
				'title'          => $post->post_title,
				'content_length' => mb_strlen($text),
			)
		);

		if ($verbose) {
			$text_sample = mb_strlen($text) > 400 ? mb_substr($text, 0, 400) . '...' : $text;

			$container->record(
				'ai_request',
				sprintf(__('AI request: Sent post #%d content for embedding generation', 'ai-post-scheduler'), $post_id),
				array(
					'component'   => 'embeddings',
					'model'       => $model,
					'provider'    => $provider,
					'text_sample' => $text_sample,
					'text_length' => mb_strlen($text),
					'post_id'     => $post_id,
				),
				null,
				array('component' => 'embeddings')
			);
		}

		$post_epoch = $this->get_clear_epoch('post');
		$embedding  = $this->embeddings_service->generate_embedding($text);

		if (is_wp_error($embedding)) {
			$duration      = round(microtime(true) - $start_time, 3);
			$error_message = $embedding->get_error_message();
			$error_details = array(
				'post_id'    => $post_id,
				'error_code' => $embedding->get_error_code(),
				'duration'   => $duration,
			);

			$container->complete_failure($error_message, $error_details);

			$this->logger->log(
				sprintf('Failed to generate embedding for post %d (%s): %s', $post_id, $post->post_type, $error_message),
				'error'
			);
			return $embedding;
		}

		$dimensions = count($embedding);
		$duration   = round(microtime(true) - $start_time, 3);

		if ($verbose) {
			$sample_preview = array();
			for ($i = 0; $i < min(5, $dimensions); $i++) {
				$sample_preview[] = round($embedding[$i], 6);
			}

			$container->record(
				'ai_response',
				sprintf(
					/* translators: 1: vector dimensions count, 2: duration seconds. */
					__('AI response: Received %1$d-dimensional embedding vector in %2$ss', 'ai-post-scheduler'),
					$dimensions,
					$duration
				),
				null,
				array(
					'component'      => 'embeddings',
					'dimensions'     => $dimensions,
					'model'          => $model,
					'provider'       => $provider,
					'duration'       => $duration,
					'sample_vector'  => $sample_preview,
					'vector_summary' => sprintf(
						/* translators: 1: total dimensions, 2: comma-separated preview values. */
						__('5 of %1$d dimensions preview: [%2$s, ...]', 'ai-post-scheduler'),
						$dimensions,
						implode(', ', $sample_preview)
					),
				),
				array('component' => 'embeddings')
			);
		}

		if ($this->get_clear_epoch('post') !== $post_epoch) {
			$container->record(
				'activity',
				sprintf(
					/* translators: %d: WordPress post ID. */
					__('Skipped persisting embedding for post #%d because the post index was cleared while indexing was in flight.', 'ai-post-scheduler'),
					$post_id
				),
				array('post_id' => $post_id)
			);
			$container->complete_success(array(
				'status'          => 'completed',
				'generated_title' => $post->post_title,
			));
			return true;
		}

		$persisted = $this->embeddings_repo->upsert(
			'post',
			$post_id,
			$embedding,
			$model,
			$dimensions,
			$content_hash,
			$post->post_type
		);

		if ($persisted === false) {
			$error_message = sprintf(
				/* translators: %d: WordPress post ID. */
				__('Could not save the embedding vector for post #%d.', 'ai-post-scheduler'),
				$post_id
			);
			$error = new WP_Error('embedding_persistence_failed', $error_message);

			$container->complete_failure(
				$error_message,
				array(
					'post_id'    => $post_id,
					'dimensions' => $dimensions,
					'model'      => $model,
					'provider'   => $provider,
				)
			);
			$this->logger->log(
				sprintf('Failed to persist embedding for post %d (%s).', $post_id, $post->post_type),
				'error'
			);

			return $error;
		}

		if ($verbose) {
			$container->record(
				'activity',
				sprintf(
					/* translators: 1: dimensions, 2: post id. */
					__('Saved %1$d-dimension vector to embeddings database for post #%2$d', 'ai-post-scheduler'),
					$dimensions,
					$post_id
				),
				array(
					'post_id'    => $post_id,
					'dimensions' => $dimensions,
					'model'      => $model,
				)
			);
		}

		$rel_count = 0;
		if ($compute_relationships && $this->get_clear_epoch('post') === $post_epoch) {
			$rel_count = (int) $this->recompute_relationships_for_post($post_id);
			if ($verbose) {
				$container->record(
					'info',
					sprintf(__('Recomputed top related post relationships (%d matches)', 'ai-post-scheduler'), $rel_count),
					array(
						'post_id'             => $post_id,
						'relationships_saved' => $rel_count,
					)
				);
			}
		}

		$total_duration = round(microtime(true) - $start_time, 3);
		$completion_details = array(
			'dimensions' => $dimensions,
			'duration'   => $total_duration,
			'model'      => $model,
			'provider'   => $provider,
		);
		if ($compute_relationships) {
			$completion_details['relationships_saved'] = $rel_count;
		}

		// complete_success only merges columns whitelisted by the repository update;
		// dimensions/duration/relationships live in the final activity log entry.
		$completion_message = $compute_relationships
			? sprintf(
				/* translators: 1: dimensions, 2: total duration seconds, 3: related-post count. */
				__('Indexed post: %1$d dims, %2$ss, %3$d related', 'ai-post-scheduler'),
				$dimensions,
				$total_duration,
				$rel_count
			)
			: sprintf(
				/* translators: 1: dimensions, 2: total duration seconds. */
				__('Indexed post: %1$d dims, %2$ss', 'ai-post-scheduler'),
				$dimensions,
				$total_duration
			);
		$container->record(
			'activity',
			$completion_message,
			$completion_details
		);

		$container->complete_success(array(
			'status'          => 'completed',
			'generated_title' => $post->post_title,
		));

		$this->logger->log(
			sprintf('Indexed post %d (%s, %d dims) in %ss.', $post_id, $post->post_type, $dimensions, $total_duration),
			'debug'
		);

		return true;
	}

	/**
	 * Index a single Author Topic.
	 *
	 * Computes the embedding vector via AIPS_Embeddings_Service, persists it,
	 * and precomputes cross-entity similarity against published posts to flag
	 * potential keyword cannibalization.
	 *
	 * @param int    $topic_id Topic ID.
	 * @param string $title    Optional topic title (kept for signature compatibility).
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function index_topic($topic_id, $title = '') {
		$topic_id = absint($topic_id);
		if ($topic_id <= 0) {
			return new WP_Error('invalid_topic_id', __('Invalid topic ID.', 'ai-post-scheduler'));
		}

		$topic_epoch = $this->get_clear_epoch('topic');
		$embedding   = $this->embeddings_service->compute_topic_embedding($topic_id);
		if (is_wp_error($embedding)) {
			return $embedding;
		}

		if (!is_array($embedding) || empty($embedding)) {
			return new WP_Error('empty_embedding', __('Failed to compute topic embedding.', 'ai-post-scheduler'));
		}

		if ($this->get_clear_epoch('topic') !== $topic_epoch) {
			return true;
		}

		$dimensions = count($embedding);

		// Precompute cross-entity similarity against published posts to flag potential cannibalization
		$post_vectors = $this->embeddings_repo->get_all_for_similarity_by_type('post', 'publish');
		if (!empty($post_vectors)) {
			$min_sim = (float) $this->config->get_option('aips_indexer_similarity_threshold', 0.65);
			$matches = array();
			foreach ($post_vectors as $pv) {
				$p_vec = $this->embeddings_repo->decode_embedding($pv->embedding);
				if (!empty($p_vec) && count($p_vec) === $dimensions) {
					$sim = $this->similarity_evaluator->cosine_similarity($embedding, $p_vec);
					if ($sim >= $min_sim) {
						$matches[] = array(
							'target_type' => 'post',
							'target_id'   => (int) $pv->post_id,
							'similarity'  => (float) $sim,
						);
					}
				}
			}
			if (!empty($matches)) {
				$this->relationships_repo->sync_for_source('topic', $topic_id, $matches, 'similar');
			}
		}

		return true;
	}

	/**
	 * Process a batch of unindexed items (posts or topics).
	 *
	 * @param int             $batch_size   Number of items to vectorize in this slice.
	 * @param int             $last_post_id Cursor pagination for posts: process IDs > this.
	 * @param string[]|string $post_types   Post types to index.
	 * @param string          $post_status  Post status to index.
	 * @param string          $entity_scope Entity scope ('all', 'posts', 'topics'). Default 'all'.
	 * @return array
	 */
	public function process_indexing_batch(
		$batch_size = 10,
		$last_post_id = 0,
		$post_types = array('post'),
		$post_status = 'publish',
		$entity_scope = 'all'
	) {
		$post_types = (array) $post_types;
		if (empty($post_types)) {
			$post_types = (array) $this->config->get_option('aips_indexer_post_types', array('post'));
		}

		$rate_limiter = $this->embeddings_service->get_rate_limiter();
		$cooldown     = $rate_limiter->get_cooldown_status();

		if ($cooldown['is_paused']) {
			$status = $this->get_indexing_status($post_types, $post_status);
			return $this->with_batch_cooldown(array(
				'success'             => 0,
				'failed'              => 0,
				'last_post_id'        => $last_post_id,
				'done'                => true,
				'total_indexed'       => $status['indexed'],
				'total_posts'         => $status['total_posts'],
				'percent'             => $status['percent'],
				'status'              => $status,
				'rate_limit_exceeded' => true,
				'rate_limit_error'    => array(
					'message' => $cooldown['reason'],
					'data'    => $cooldown,
				),
				'rate_limits'         => $status['rate_limits'],
			), $cooldown);
		}

		// Entity Scope: Topics only
		if ($entity_scope === 'topics') {
			$topic_ids = $this->embeddings_repo->get_unindexed_topic_ids($batch_size);
			$success   = 0;
			$failed    = 0;
			$rate_err  = null;

			foreach ($topic_ids as $tid) {
				$res = $this->index_topic($tid);
				if (is_wp_error($res)) {
					$failed++;
					$rate_limiter->record_failure($res);
					if ($rate_limiter->is_rate_limit_or_exhaustion_error($res)) {
						$rate_err = array('message' => $res->get_error_message());
						break;
					}
				} else {
					$success++;
					$rate_limiter->record_success();
				}
			}

			$status = $this->get_indexing_status($post_types, $post_status);
			return $this->with_batch_cooldown(array(
				'success'             => $success,
				'failed'              => $failed,
				'last_post_id'        => 0,
				'done'                => empty($topic_ids) || count($topic_ids) < $batch_size || !empty($rate_err),
				'total_indexed'       => $status['indexed_topics'],
				'total_posts'         => $status['total_topics'],
				'percent'             => $status['topics_percent'],
				'status'              => $status,
				'rate_limit_exceeded' => !empty($rate_err),
				'rate_limit_error'    => $rate_err,
				'rate_limits'         => $status['rate_limits'],
				'entity_scope'        => 'topics',
			));
		}

		$post_ids = $this->embeddings_repo->get_unindexed_post_ids(
			$batch_size,
			$last_post_id,
			$post_types,
			$post_status
		);

		$success     = 0;
		$failed      = 0;
		$new_last_id = $last_post_id;

		$correlation_id        = AIPS_Correlation_ID::get();
		$generated_correlation = false;
		if (empty($correlation_id)) {
			$correlation_id        = AIPS_Correlation_ID::generate();
			$generated_correlation = true;
		}

		$rate_limit_error = null;
		$indexed_ids      = array();

		try {
			foreach ($post_ids as $post_id) {
				// Relationships are computed once for the whole batch below, not per post.
				$result = $this->index_post($post_id, false);

				if (is_wp_error($result)) {
					$failed++;
					$cooldown_res = $rate_limiter->record_failure($result);

					if ($rate_limiter->is_rate_limit_or_exhaustion_error($result) || $result->get_error_code() === 'rate_limit_exceeded' || $result->get_error_code() === 'embeddings_cooldown_active') {
						$rate_limit_error = array(
							'message' => $result->get_error_message(),
							'data'    => $result->get_error_data(),
						);
						break;
					}
				} else {
					$rate_limiter->record_success();
					$success++;
					$indexed_ids[] = $post_id;
				}

				$new_last_id = max($new_last_id, $post_id);
			}

			$this->recompute_relationships_for_posts($indexed_ids);
		} finally {
			if ($generated_correlation) {
				AIPS_Correlation_ID::reset();
			}
		}

		$status = $this->get_indexing_status($post_types, $post_status);

		if ($entity_scope === 'all' && empty($rate_limit_error)) {
			if (empty($post_ids) || count($post_ids) < $batch_size || $status['unindexed'] === 0) {
				$topic_batch = $batch_size - $success;
				if ($topic_batch > 0 && $status['unindexed_topics'] > 0) {
					$topic_ids = $this->embeddings_repo->get_unindexed_topic_ids($topic_batch);
					foreach ($topic_ids as $tid) {
						$res = $this->index_topic($tid);
						if (is_wp_error($res)) {
							$failed++;
							$rate_limiter->record_failure($res);
							if ($rate_limiter->is_rate_limit_or_exhaustion_error($res)) {
								$rate_limit_error = array('message' => $res->get_error_message());
								break;
							}
						} else {
							$success++;
							$rate_limiter->record_success();
						}
					}
					$status = $this->get_indexing_status($post_types, $post_status);
				}
			}
			$done = ($status['unindexed'] === 0 && $status['unindexed_topics'] === 0) || !empty($rate_limit_error);
		} else {
			$done = empty($post_ids) || count($post_ids) < $batch_size || $status['unindexed'] === 0 || !empty($rate_limit_error);
		}

		return $this->with_batch_cooldown(array(
			'success'             => $success,
			'failed'              => $failed,
			'last_post_id'        => $new_last_id,
			'done'                => $done,
			'total_indexed'       => $status['indexed'],
			'total_posts'         => $status['total_posts'],
			'percent'             => $status['percent'],
			'status'              => $status,
			'rate_limit_exceeded' => !empty($rate_limit_error),
			'rate_limit_error'    => $rate_limit_error,
			'rate_limits'         => $status['rate_limits'],
			'entity_scope'        => $entity_scope,
		));
	}

	/**
	 * Attach the cooldown payload the indexer admin script reads.
	 *
	 * admin-content-indexer.js shows the banner when data.cooldown.active is
	 * set, and uses until, remaining_seconds, and reason for the countdown.
	 * The key is omitted while the rate limiter is not paused.
	 *
	 * @param array      $result   Batch result.
	 * @param array|null $cooldown Limiter status. Read again when omitted so a
	 *                             pause engaged during the batch is included.
	 * @return array
	 */
	private function with_batch_cooldown(array $result, ?array $cooldown = null): array {
		if ($cooldown === null) {
			$cooldown = $this->embeddings_service->get_rate_limiter()->get_cooldown_status();
		}

		if (empty($cooldown['is_paused'])) {
			return $result;
		}

		$paused_until = isset($cooldown['paused_until']) ? (int) $cooldown['paused_until'] : 0;
		$now          = AIPS_DateTime::now()->timestamp();

		$result['cooldown'] = array(
			'active'            => true,
			'until'             => $paused_until,
			'remaining_seconds' => max(0, $paused_until - $now),
			'reason'            => isset($cooldown['reason']) ? (string) $cooldown['reason'] : '',
		);

		return $result;
	}

	/**
	 * Recompute and persist top-K related post relationships for a given post.
	 *
	 * @param int   $post_id WordPress post ID.
	 * @param int   $top_k   Number of top neighbors to precompute.
	 * @param float $min_sim Minimum similarity threshold.
	 * @return int Number of relationships saved.
	 */
	public function recompute_relationships_for_post($post_id, $top_k = 15, $min_sim = 0.50) {
		$saved = $this->recompute_relationships_for_posts(array(absint($post_id)), $top_k, $min_sim);

		return isset($saved[absint($post_id)]) ? (int) $saved[absint($post_id)] : 0;
	}

	/**
	 * Recompute related-post relationships for several posts in one pass over the
	 * stored vectors. Prefer this over calling recompute_relationships_for_post()
	 * in a loop: the cost of reading and decoding every vector is shared by the
	 * whole batch (see AIPS_Relationship_Builder).
	 *
	 * @param int[] $post_ids Source post IDs.
	 * @param int   $top_k    Number of top neighbors to precompute.
	 * @param float $min_sim  Minimum similarity threshold.
	 * @return array<int,int> Source post ID => relationships saved.
	 */
	public function recompute_relationships_for_posts(array $post_ids, $top_k = 15, $min_sim = 0.50) {
		if (empty($post_ids)) {
			return array();
		}

		return $this->get_relationship_builder()->compute_for_posts($post_ids, (int) $top_k, (float) $min_sim);
	}

	/**
	 * @return AIPS_Relationship_Builder
	 */
	private function get_relationship_builder() {
		if ($this->relationship_builder === null) {
			$this->relationship_builder = new AIPS_Relationship_Builder($this->embeddings_repo, $this->relationships_repo, $this->config);
		}

		return $this->relationship_builder;
	}

	/**
	 * Check if a post is within the configured indexing scope.
	 *
	 * @param int|WP_Post $post Post ID or WP_Post object.
	 * @return bool True if within scope, false otherwise.
	 */
	public function is_post_in_scope($post): bool {
		$post = get_post($post);
		if (!$post) {
			return false;
		}

		$scope = (string) $this->config->get_option('aips_embeddings_scope', 'aips_only');

		if ('aips_only' === $scope) {
			$meta = get_post_meta($post->ID, '_aips_generated_post', true);
			return !empty($meta);
		}

		if ('date_range' === $scope) {
			$date_after = (string) $this->config->get_option('aips_embeddings_date_after', '');
			$date_days  = (int) $this->config->get_option('aips_embeddings_date_days', 30);

			$raw_date  = $post->post_date_gmt && '0000-00-00 00:00:00' !== $post->post_date_gmt ? $post->post_date_gmt : $post->post_date;
			$dt        = AIPS_DateTime::fromMysqlOrNull($raw_date);
			$post_time = $dt ? $dt->timestamp() : 0;

			if (!empty($date_after)) {
				try {
					$after_time = AIPS_DateTime::fromDate($date_after)->timestamp();
					return $post_time >= $after_time;
				} catch (\Exception $e) {
					// Invalid date fallback
				}
			}

			if ($date_days > 0) {
				$cutoff = AIPS_DateTime::now()->timestamp() - ($date_days * DAY_IN_SECONDS);
				return $post_time >= $cutoff;
			}
		}

		return true; // 'all' scope
	}

	/**
	 * Get indexing status across configured post types and scope.
	 *
	 * @param string[]|string $post_types  Post types to check.
	 * @param string          $post_status Status to filter.
	 * @return array
	 */
	public function get_indexing_status($post_types = array('post'), $post_status = 'publish') {
		$post_types  = (array) $post_types;
		$post_status = sanitize_key($post_status);

		if (empty($post_types)) {
			$post_types = (array) $this->config->get_option('aips_indexer_post_types', array('post'));
		}

		$scope       = (string) $this->config->get_option('aips_embeddings_scope', 'aips_only');
		$total_posts = $this->embeddings_repo->count_total_posts_for_scope($post_types, $post_status, $scope);
		$indexed     = $this->embeddings_repo->count_indexed_for_types($post_types, $post_status, $scope);
		$unindexed   = max(0, $total_posts - $indexed);
		$percent     = $total_posts > 0 ? min(100, (int) round(($indexed / $total_posts) * 100)) : 0;

		$total_topics     = $this->embeddings_repo->get_total_topic_count();
		$unindexed_topics = $this->embeddings_repo->get_unindexed_topic_count();
		$indexed_topics   = max(0, $total_topics - $unindexed_topics);
		$topics_percent   = $total_topics > 0 ? min(100, (int) round(($indexed_topics / $total_topics) * 100)) : 0;

		$rate_limiter = $this->embeddings_service->get_rate_limiter();
		$usage_stats  = $rate_limiter->get_usage_stats();

		return array(
			'total_posts'        => $total_posts,
			'indexed'            => $indexed,
			'unindexed'          => $unindexed,
			'percent'            => $percent,
			'total_topics'       => $total_topics,
			'indexed_topics'     => $indexed_topics,
			'unindexed_topics'   => $unindexed_topics,
			'topics_percent'     => $topics_percent,
			'posts'              => array(
				'total'     => $total_posts,
				'indexed'   => $indexed,
				'unindexed' => $unindexed,
				'percent'   => $percent,
			),
			'topics'             => array(
				'total'     => $total_topics,
				'indexed'   => $indexed_topics,
				'unindexed' => $unindexed_topics,
				'percent'   => $topics_percent,
			),
			'combined'           => array(
				'total'     => $total_posts + $total_topics,
				'indexed'   => $indexed + $indexed_topics,
				'unindexed' => $unindexed + $unindexed_topics,
				'percent'   => ($total_posts + $total_topics) > 0 ? min(100, (int) round((($indexed + $indexed_topics) / ($total_posts + $total_topics)) * 100)) : 0,
			),
			'post_types'         => $post_types,
			'scope'              => $scope,
			'embeddings_enabled' => $this->embeddings_service->is_enabled(),
			'rate_limits'        => $usage_stats,
		);
	}

	/**
	 * Clear all embeddings and precomputed relationships.
	 *
	 * @param string $object_type Optional entity filter.
	 * @return void
	 */
	public function clear_index($object_type = '') {
		$object_type = (string) $object_type;
		$this->bump_clear_epoch($object_type);

		$this->embeddings_repo->clear_all($object_type);
		$this->relationships_repo->clear_all();
		$this->embeddings_service->clear_cache();

		if (empty($object_type)) {
			$this->clear_queue();
			return;
		}

		if ('post' === $object_type) {
			delete_option(self::LEGACY_POST_QUEUE_OPTION);
		} elseif ('topic' === $object_type) {
			delete_option(self::LEGACY_TOPIC_QUEUE_OPTION);
		}

		if ('post' === $object_type || 'topic' === $object_type) {
			$this->maybe_migrate_legacy_queue();

			$open_jobs     = $this->get_job_repo()->get_open_jobs(AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE);
			$open_statuses = array(
				AIPS_Job_Record::STATUS_PENDING,
				AIPS_Job_Record::STATUS_RUNNING,
				AIPS_Job_Record::STATUS_PAUSED,
			);

			foreach ($open_jobs as $job) {
				$job_id = $job->get_job_id();

				for ($attempt = 0; $attempt < 5; $attempt++) {
					$current = $this->get_job_repo()->find($job_id);
					if (!$current || !in_array($current->get_status(), $open_statuses, true)) {
						break;
					}

					$status        = $current->get_status();
					$cursor        = max(0, $current->get_cursor_id());
					$expected_json = $current->get_payload_json();
					$payload       = $current->get_payload();
					$items         = isset($payload['items']) && is_array($payload['items']) ? array_values($payload['items']) : array();

					if (AIPS_Job_Record::STATUS_RUNNING === $status) {
						$has_remaining = false;
						$changed       = false;
						$new_items     = $items;

						foreach ($items as $idx => $item) {
							if ($idx < $cursor) {
								continue;
							}
							$item_type = isset($item['type']) ? (string) $item['type'] : 'post';
							if ('cleared' === $item_type) {
								continue;
							}
							if ($item_type === $object_type) {
								$new_items[$idx] = array(
									'type' => 'cleared',
									'id'   => 0,
								);
								$changed = true;
							} else {
								$has_remaining = true;
							}
						}

						if (!$has_remaining) {
							$rows = $this->get_job_repo()->compare_and_cancel($job_id, $status, $cursor, $expected_json);
							if (1 === $rows) {
								$this->cron_backend->unschedule(AIPS_Job_Registry::DEFAULT_TICK_HOOK, array($job_id));
								wp_clear_scheduled_hook(AIPS_Job_Registry::DEFAULT_TICK_HOOK, array($job_id));
								break;
							}
							if (false === $rows) {
								break;
							}
							continue;
						}

						if (!$changed) {
							break;
						}

						$payload['items'] = $new_items;
						$rows             = $this->get_job_repo()->compare_and_swap_payload(
							$job_id,
							$status,
							$cursor,
							$expected_json,
							$payload,
							count($new_items)
						);
						if (1 === $rows || false === $rows) {
							break;
						}
						continue;
					}

					$prefix    = array_slice($items, 0, $cursor);
					$tail      = array_slice($items, $cursor);
					$remaining = array();
					$changed   = false;

					foreach ($tail as $item) {
						$item_type = isset($item['type']) ? (string) $item['type'] : 'post';
						if ('cleared' === $item_type || $item_type === $object_type) {
							$changed = true;
							continue;
						}
						$remaining[] = $item;
					}

					if (empty($remaining)) {
						$rows = $this->get_job_repo()->compare_and_cancel($job_id, $status, $cursor, $expected_json);
						if (1 === $rows) {
							$this->cron_backend->unschedule(AIPS_Job_Registry::DEFAULT_TICK_HOOK, array($job_id));
							wp_clear_scheduled_hook(AIPS_Job_Registry::DEFAULT_TICK_HOOK, array($job_id));
							break;
						}
						if (false === $rows) {
							break;
						}
						continue;
					}

					if (!$changed) {
						break;
					}

					$new_items        = array_merge($prefix, $remaining);
					$payload['items'] = $new_items;
					$rows             = $this->get_job_repo()->compare_and_swap_payload(
						$job_id,
						$status,
						$cursor,
						$expected_json,
						$payload,
						count($new_items)
					);
					if (1 === $rows || false === $rows) {
						break;
					}
				}
			}
		}
	}

	/**
	 * Hook callback for save_post / transition_post_status to auto-index published posts.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @return void
	 */
	public function on_post_save($post_id, $post) {
		if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
			return;
		}

		/**
		 * Skip semantic re-indexing for this save.
		 *
		 * Bulk link insertion returns true here: adding an <a> tag does not
		 * change a post's text, and recomputing relationships on every edit
		 * of a bulk run would rescan every stored vector each time.
		 *
		 * @param bool $skip    Default false.
		 * @param int  $post_id Post being saved.
		 */
		if (apply_filters('aips_content_indexer_skip_post_save', false, $post_id)) {
			return;
		}

		if (!$this->embeddings_service->is_enabled()) {
			return;
		}

		if (!$this->config->get_option('aips_auto_index_on_publish', true)) {
			return;
		}

		$post_types = (array) $this->config->get_option('aips_indexer_post_types', array('post'));
		if (!in_array($post->post_type, $post_types, true)) {
			return;
		}

		// Enforce scope check on real-time continuous indexing
		if (!$this->is_post_in_scope($post)) {
			return;
		}

		if ('publish' === $post->post_status) {
			$timing = (string) $this->config->get_option('aips_indexer_publish_execution_timing', 'queued');
			if ('immediate' === $timing) {
				$this->index_post($post_id, true);
			} else {
				$this->enqueue_post_for_indexing($post_id);
			}
		} else {
			// If post moved to draft/trash, delete its relationships and embedding
			$this->embeddings_repo->delete_by_post_id($post_id);
			$this->relationships_repo->delete_for_object('post', $post_id);
		}
	}

	/**
	 * Buffer multiple WordPress post IDs into the debounced background indexing queue in a single operation.
	 *
	 * @param array $post_ids Array of post IDs.
	 * @return void
	 */
	public function enqueue_posts_for_indexing(array $post_ids): void {
		$this->enqueue_typed_items('post', $post_ids);
	}

	/**
	 * Buffer a WordPress post ID into the debounced background indexing queue.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return void
	 */
	public function enqueue_post_for_indexing(int $post_id): void {
		$this->enqueue_posts_for_indexing(array($post_id));
	}

	/**
	 * Buffer multiple Author Topic IDs into the debounced background indexing queue in a single operation.
	 *
	 * @param array $topic_ids Array of Author Topic IDs.
	 * @return void
	 */
	public function enqueue_topics_for_indexing(array $topic_ids): void {
		$this->enqueue_typed_items('topic', $topic_ids);
	}

	/**
	 * Buffer an Author Topic ID into the debounced background indexing queue.
	 *
	 * @param int $topic_id Author Topic ID.
	 * @return void
	 */
	public function enqueue_topic_for_indexing(int $topic_id): void {
		$this->enqueue_topics_for_indexing(array($topic_id));
	}

	/**
	 * Lazily import any pre-3.8.x option-backed indexing queues and paused flag
	 * into wp_aips_jobs (`content_indexer_queue`), then remove the legacy options.
	 *
	 * @return void
	 */
	public function maybe_migrate_legacy_queue(): void {
		if ($this->migrating_legacy_queue) {
			return;
		}

		$raw_posts  = get_option(self::LEGACY_POST_QUEUE_OPTION, null);
		$raw_topics = get_option(self::LEGACY_TOPIC_QUEUE_OPTION, null);
		$raw_paused = get_option(self::QUEUE_PAUSED_OPTION, null);

		if (null === $raw_posts && null === $raw_topics && null === $raw_paused) {
			return;
		}

		$this->migrating_legacy_queue = true;
		try {
			$post_ids  = is_array($raw_posts) ? $raw_posts : array();
			$topic_ids = is_array($raw_topics) ? $raw_topics : array();
			$is_paused = !empty($raw_paused);

			delete_option(self::LEGACY_POST_QUEUE_OPTION);
			delete_option(self::LEGACY_TOPIC_QUEUE_OPTION);
			wp_clear_scheduled_hook('aips_process_pending_indexer_queue');
			$this->cron_backend->unschedule_all('aips_process_pending_indexer_queue', AIPS_Cron_Registry::GROUP_INDEXER);

			if (!empty($post_ids)) {
				$this->enqueue_typed_items('post', $post_ids);
			}
			if (!empty($topic_ids)) {
				$this->enqueue_typed_items('topic', $topic_ids);
			}

			if ($is_paused) {
				$open_jobs = $this->get_job_repo()->get_open_jobs(AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE);
				if (!empty($open_jobs)) {
					delete_option(self::QUEUE_PAUSED_OPTION);
					$this->get_job_manager()->pause_all(AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE);
				}
			} else {
				delete_option(self::QUEUE_PAUSED_OPTION);
			}
		} finally {
			$this->migrating_legacy_queue = false;
		}
	}

	/**
	 * Append typed items (`{type, id}`) to the open content_indexer_queue job,
	 * or dispatch a new debounced job if none is open.
	 *
	 * @param string $type Item type ('post' or 'topic').
	 * @param array  $ids  Entity IDs.
	 * @return void
	 */
	private function enqueue_typed_items(string $type, array $ids): void {
		$this->maybe_migrate_legacy_queue();

		$clean_ids = array();
		foreach ($ids as $id) {
			$id = absint($id);
			if ($id > 0) {
				$clean_ids[$id] = $id;
			}
		}
		$clean_ids = array_values($clean_ids);

		if (empty($clean_ids)) {
			return;
		}

		$open_statuses = array(
			AIPS_Job_Record::STATUS_PENDING,
			AIPS_Job_Record::STATUS_RUNNING,
			AIPS_Job_Record::STATUS_PAUSED,
		);

		for ($attempt = 0; $attempt < 5; $attempt++) {
			$open_jobs = $this->get_job_repo()->get_open_jobs(AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE);

			if (empty($open_jobs)) {
				$items = array();
				foreach ($clean_ids as $id) {
					$items[] = array(
						'type' => $type,
						'id'   => $id,
					);
				}

				$was_paused_flag = (bool) get_option(self::QUEUE_PAUSED_OPTION, false);
				$debounce        = max(5, (int) $this->config->get_option('aips_indexer_queue_debounce_seconds', 15));
				$job_id          = $this->get_job_manager()->dispatch(
					AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE,
					array('items' => $items),
					array(
						'delay'          => $debounce,
						'total'          => count($items),
						'defer_schedule' => true,
					)
				);

				if ($was_paused_flag) {
					delete_option(self::QUEUE_PAUSED_OPTION);
					$this->get_job_manager()->pause($job_id);
				} elseif (!$this->get_job_manager()->schedule_tick($job_id)) {
					$this->logger->log(
						sprintf('Failed to schedule initial tick for content_indexer_queue job %s; will retry on next enqueue.', $job_id),
						'warning'
					);
				}
				return;
			}

			$job = $this->get_job_repo()->find($open_jobs[0]->get_job_id());
			if (!$job || !in_array($job->get_status(), $open_statuses, true)) {
				continue;
			}

			$status        = $job->get_status();
			$cursor        = max(0, $job->get_cursor_id());
			$expected_json = $job->get_payload_json();
			$payload       = $job->get_payload();
			$items         = isset($payload['items']) && is_array($payload['items']) ? array_values($payload['items']) : array();

			$pending_keys = array();
			foreach (array_slice($items, $cursor) as $existing_item) {
				if (isset($existing_item['type'], $existing_item['id']) && 'cleared' !== $existing_item['type']) {
					$pending_keys[$existing_item['type'] . ':' . (int) $existing_item['id']] = true;
				}
			}

			$added = false;
			foreach ($clean_ids as $id) {
				$key = $type . ':' . $id;
				if (!isset($pending_keys[$key])) {
					$pending_keys[$key] = true;
					$items[]            = array(
						'type' => $type,
						'id'   => $id,
					);
					$added = true;
				}
			}

			if (!$added) {
				if (AIPS_Job_Record::STATUS_PENDING === $status) {
					$this->get_job_manager()->ensure_scheduled($job->get_job_id());
				}
				return;
			}

			$payload['items'] = $items;
			$rows             = $this->get_job_repo()->compare_and_swap_payload(
				$job->get_job_id(),
				$status,
				$cursor,
				$expected_json,
				$payload,
				count($items)
			);

			if (1 === $rows) {
				if (AIPS_Job_Record::STATUS_PENDING === $status) {
					$this->get_job_manager()->ensure_scheduled($job->get_job_id());
				}
				return;
			}

			if (false === $rows) {
				return;
			}
		}
	}

	/**
	 * Whether an administrator has paused the background queue.
	 *
	 * @return bool
	 */
	public function is_queue_paused(): bool {
		$this->maybe_migrate_legacy_queue();

		if ((bool) get_option(self::QUEUE_PAUSED_OPTION, false)) {
			return true;
		}

		$paused = $this->get_job_repo()->query(
			array(
				'job_type' => AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE,
				'status'   => AIPS_Job_Record::STATUS_PAUSED,
			),
			1
		);

		return !empty($paused);
	}

	/**
	 * Pause or unpause the background queue.
	 *
	 * @param bool $paused True to pause.
	 * @return void
	 */
	public function set_queue_paused(bool $paused): void {
		$this->maybe_migrate_legacy_queue();

		if ($paused) {
			$open = $this->get_job_repo()->get_open_jobs(AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE);
			if (empty($open)) {
				update_option(self::QUEUE_PAUSED_OPTION, 1, false);
				return;
			}
			delete_option(self::QUEUE_PAUSED_OPTION);
			$this->get_job_manager()->pause_all(AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE);
			return;
		}

		delete_option(self::QUEUE_PAUSED_OPTION);

		$paused_jobs = $this->get_job_repo()->query(
			array(
				'job_type' => AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE,
				'status'   => AIPS_Job_Record::STATUS_PAUSED,
			),
			50
		);
		foreach ($paused_jobs as $job) {
			$this->get_job_manager()->resume($job->get_job_id());
		}
	}

	/**
	 * Drop every queued post and topic (they are re-queued when next saved).
	 *
	 * @return void
	 */
	public function clear_queue(): void {
		delete_option(self::LEGACY_POST_QUEUE_OPTION);
		delete_option(self::LEGACY_TOPIC_QUEUE_OPTION);
		delete_option(self::QUEUE_PAUSED_OPTION);
		wp_clear_scheduled_hook('aips_process_pending_indexer_queue');
		$this->cron_backend->unschedule_all('aips_process_pending_indexer_queue', AIPS_Cron_Registry::GROUP_INDEXER);

		$open_jobs = $this->get_job_repo()->get_open_jobs(AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE);
		foreach ($open_jobs as $job) {
			$this->get_job_manager()->cancel($job->get_job_id());
		}
	}

	/**
	 * Get the state of the background indexer queue.
	 *
	 * @return array{is_running: bool, pending_count: int, pending_posts: int, pending_topics: int}
	 */
	public function get_queue_status(): array {
		$this->maybe_migrate_legacy_queue();

		$open_jobs      = $this->get_job_repo()->get_open_jobs(AIPS_Job_Registry::TYPE_CONTENT_INDEXER_QUEUE);
		$is_running     = false;
		$pending_posts  = 0;
		$pending_topics = 0;

		foreach ($open_jobs as $job) {
			if ($job->is_active()) {
				$is_running = true;
			}

			$payload = $job->get_payload();
			$items   = isset($payload['items']) && is_array($payload['items']) ? array_values($payload['items']) : array();
			$cursor  = max(0, $job->get_cursor_id());

			foreach (array_slice($items, $cursor) as $item) {
				$type = isset($item['type']) ? (string) $item['type'] : 'post';
				if ('cleared' === $type) {
					continue;
				}
				if ('topic' === $type) {
					$pending_topics++;
				} elseif ('post' === $type) {
					$pending_posts++;
				}
			}
		}

		return array(
			'is_running'     => $is_running,
			'pending_count'  => $pending_posts + $pending_topics,
			'pending_posts'  => $pending_posts,
			'pending_topics' => $pending_topics,
		);
	}

	/**
	 * Job Manager slice handler for the content_indexer_queue job.
	 *
	 * Respects quota auto-pause, cooldown status, post types, scope, rate limits,
	 * and concurrent enqueues arriving mid-slice.
	 *
	 * @param AIPS_Job_Context $context Slice execution context.
	 * @return AIPS_Job_Slice_Result
	 */
	public function handle_job_slice(AIPS_Job_Context $context): AIPS_Job_Slice_Result {
		$record = $context->get_job();
		$cursor = max(0, $record->get_cursor_id());

		if (!$this->embeddings_service->is_enabled()) {
			$this->logger->log('Embeddings queue waiting: vector embeddings are disabled in settings.', 'info');
			return AIPS_Job_Slice_Result::continue(0, $cursor, 0)->with_retry_delay(60);
		}

		$rate_limiter = $this->embeddings_service->get_rate_limiter();
		$cooldown     = $rate_limiter->get_cooldown_status();

		// If currently in cooldown, yield and reschedule after cooldown expiry.
		if (!empty($cooldown['is_paused'])) {
			$paused_until = isset($cooldown['paused_until']) ? (int) $cooldown['paused_until'] : 0;
			$now          = AIPS_DateTime::now()->timestamp();
			$delay        = $paused_until > $now ? ($paused_until - $now + 5) : 60;
			return AIPS_Job_Slice_Result::continue(0, $cursor, 0)->with_retry_delay($delay);
		}

		// If approaching hard quota (>=90%), yield until daily reset.
		$quota_pause = (bool) $this->config->get_option('aips_indexer_quota_pause_enabled', true);
		if ($quota_pause && $rate_limiter->is_approaching_quota(0.90)) {
			$stats = $rate_limiter->get_usage_stats();
			$delay = max(3600, (int) ($stats['daily_reset_in'] ?? 3600) + 60);
			$this->logger->log('Embeddings queue auto-paused: approaching API quota limit.', 'info');
			return AIPS_Job_Slice_Result::continue(0, $cursor, 0)->with_retry_delay($delay);
		}

		$payload = $record->get_payload();
		$items   = isset($payload['items']) && is_array($payload['items']) ? array_values($payload['items']) : array();

		if ($cursor >= count($items)) {
			$latest = $this->get_job_repo()->find($context->get_job_id());
			if (!$latest) {
				return AIPS_Job_Slice_Result::complete();
			}

			$latest_payload = $latest->get_payload();
			$items          = isset($latest_payload['items']) && is_array($latest_payload['items']) ? array_values($latest_payload['items']) : array();
			if ($cursor >= count($items)) {
				return AIPS_Job_Slice_Result::complete();
			}
		}

		$batch_size          = max(1, min(50, (int) $this->config->get_option('aips_indexer_batch_size', 10)));
		$total_count         = count($items);
		$work_done           = 0;
		$success             = 0;
		$failed              = 0;
		$advanced            = 0;
		$broke_early         = false;
		$indexed_post_epochs = array();

		while ($work_done < $batch_size && ($cursor + $advanced) < $total_count) {
			if ($advanced > 0) {
				if ($context->should_yield()) {
					break;
				}

				$live_job = $this->get_job_repo()->find($context->get_job_id());
				if (!$live_job || AIPS_Job_Record::STATUS_RUNNING !== $live_job->get_status()) {
					$broke_early = true;
					break;
				}

				$live_payload = $live_job->get_payload();
				$items        = isset($live_payload['items']) && is_array($live_payload['items']) ? array_values($live_payload['items']) : array();
				$total_count  = count($items);
				if (($cursor + $advanced) >= $total_count) {
					break;
				}
			}

			$item = $items[$cursor + $advanced];
			$type = isset($item['type']) ? (string) $item['type'] : 'post';

			if ('cleared' === $type) {
				$advanced++;
				continue;
			}

			$id              = isset($item['id']) ? (int) $item['id'] : 0;
			$item_post_epoch = $this->get_clear_epoch('post');

			if ('post' === $type) {
				$post = get_post($id);
				if (!$post || 'publish' !== $post->post_status || !$this->is_post_in_scope($post)) {
					$advanced++;
					continue;
				}
				// Relationships are computed once for the whole slice below, not per post.
				$result = $this->index_post($id, false);
			} else {
				$result = $this->index_topic($id);
			}

			if (is_wp_error($result)) {
				$rate_limiter->record_failure($result);

				if ($rate_limiter->is_rate_limit_or_exhaustion_error($result) || $result->get_error_code() === 'rate_limit_exceeded' || $result->get_error_code() === 'embeddings_cooldown_active') {
					$broke_early = true;
					break;
				}

				$failed++;
				$work_done++;
				$advanced++;
			} else {
				$rate_limiter->record_success();
				$success++;
				$work_done++;
				$advanced++;
				if ('post' === $type && $this->get_clear_epoch('post') === $item_post_epoch) {
					$indexed_post_epochs[$id] = $item_post_epoch;
				}
			}
		}

		$current_post_epoch = $this->get_clear_epoch('post');
		$indexed_ids        = array();
		foreach ($indexed_post_epochs as $post_id => $epoch) {
			if ($epoch === $current_post_epoch) {
				$indexed_ids[] = $post_id;
			}
		}
		if (!empty($indexed_ids)) {
			$this->recompute_relationships_for_posts($indexed_ids);
		}

		$next_cursor  = $cursor + $advanced;
		$latest       = $this->get_job_repo()->find($context->get_job_id());
		$latest_items = ($latest && isset($latest->get_payload()['items']) && is_array($latest->get_payload()['items'])) ? array_values($latest->get_payload()['items']) : $items;
		$latest_count = count($latest_items);
		$remaining    = 0;
		for ($i = $next_cursor; $i < $latest_count; $i++) {
			$item_type = isset($latest_items[$i]['type']) ? (string) $latest_items[$i]['type'] : 'post';
			if ('cleared' !== $item_type) {
				$remaining++;
			}
		}

		if ((bool) $this->config->get_option('aips_indexer_queue_notifications_enabled', true)) {
			$this->logger->log(
				sprintf('Processed background indexing queue slice: %d succeeded, %d failed, %d remaining.', $success, $failed, $remaining),
				'info'
			);
		}

		if ($broke_early || $remaining > 0) {
			$cooldown_after = $rate_limiter->get_cooldown_status();
			if (!empty($cooldown_after['is_paused'])) {
				$paused_until = isset($cooldown_after['paused_until']) ? (int) $cooldown_after['paused_until'] : 0;
				$now          = AIPS_DateTime::now()->timestamp();
				$delay        = $paused_until > $now ? ($paused_until - $now + 5) : 60;
			} elseif ($broke_early) {
				$delay = 60;
			} else {
				$delay = 5;
			}

			return AIPS_Job_Slice_Result::continue($success, $next_cursor, $failed)->with_retry_delay($delay);
		}

		return AIPS_Job_Slice_Result::complete($success, $failed);
	}

	/**
	 * Extract plain indexable text from a post.
	 *
	 * @param WP_Post $post Post object.
	 * @return string Clean plain text representation.
	 */
	private function get_post_text($post) {
		$parts = array(
			$post->post_title,
			$post->post_excerpt,
			wp_strip_all_tags($post->post_content),
		);

		return trim(implode(' ', array_filter($parts)));
	}
}

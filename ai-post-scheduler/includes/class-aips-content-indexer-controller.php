<?php
/**
 * Content Indexer Controller
 *
 * Handles Admin UI rendering and AJAX actions for Content Indexing,
 * Semantic Graph Visualization, Cannibalization Audits, and Embeddings Configuration.
 *
 * @package AI_Post_Scheduler
 * @since 3.0.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Content_Indexer_Controller
 */
class AIPS_Content_Indexer_Controller {

	/**
	 * @var AIPS_Content_Indexer_Service
	 */
	private $indexer_service;

	/**
	 * @var AIPS_Related_Posts_Service
	 */
	private $related_service;

	/**
	 * @var AIPS_Deduplication_Service
	 */
	private $deduplication_service;

	/**
	 * @var AIPS_Embeddings_Repository
	 */
	private $embeddings_repo;

	/**
	 * @var AIPS_Config
	 */
	private $config;

	/**
	 * @var AIPS_Similarity_Evaluator
	 */
	private $similarity_evaluator;

	/**
	 * @var AIPS_Embeddings_Rate_Limiter
	 */
	private $rate_limiter;

	/**
	 * @var AIPS_Author_Topics_Repository
	 */
	private $topics_repo;

	/**
	 * @var AIPS_Authors_Repository
	 */
	private $authors_repo;

	/**
	 * @var AIPS_Embeddings_Service
	 */
	private $embeddings_service;

	/**
	 * Initialize controller and register AJAX actions.
	 */
	public function __construct(
		?AIPS_Content_Indexer_Service $indexer_service = null,
		?AIPS_Related_Posts_Service $related_service = null,
		?AIPS_Deduplication_Service $deduplication_service = null,
		?AIPS_Embeddings_Repository $embeddings_repo = null,
		?AIPS_Config $config = null,
		?AIPS_Similarity_Evaluator $similarity_evaluator = null,
		?AIPS_Embeddings_Rate_Limiter $rate_limiter = null,
		?AIPS_Author_Topics_Repository $topics_repo = null,
		?AIPS_Authors_Repository $authors_repo = null,
		?AIPS_Embeddings_Service $embeddings_service = null
	) {
		$container = AIPS_Container::get_instance();

		$this->indexer_service       = $indexer_service ?: ($container->has(AIPS_Content_Indexer_Service::class) ? $container->make(AIPS_Content_Indexer_Service::class) : new AIPS_Content_Indexer_Service());
		$this->related_service       = $related_service ?: ($container->has(AIPS_Related_Posts_Service::class) ? $container->make(AIPS_Related_Posts_Service::class) : new AIPS_Related_Posts_Service());
		$this->deduplication_service = $deduplication_service ?: ($container->has(AIPS_Deduplication_Service::class) ? $container->make(AIPS_Deduplication_Service::class) : new AIPS_Deduplication_Service());
		$this->embeddings_repo       = $embeddings_repo ?: ($container->has(AIPS_Embeddings_Repository::class) ? $container->make(AIPS_Embeddings_Repository::class) : new AIPS_Embeddings_Repository());
		$this->config                = $config ?: AIPS_Config::get_instance();
		$this->similarity_evaluator  = $similarity_evaluator ?: ($container->has(AIPS_Similarity_Evaluator::class) ? $container->make(AIPS_Similarity_Evaluator::class) : new AIPS_Similarity_Evaluator());
		$this->rate_limiter          = $rate_limiter ?: ($container->has(AIPS_Embeddings_Rate_Limiter::class) ? $container->make(AIPS_Embeddings_Rate_Limiter::class) : new AIPS_Embeddings_Rate_Limiter());
		$this->topics_repo           = $topics_repo ?: ($container->has(AIPS_Author_Topics_Repository::class) ? $container->make(AIPS_Author_Topics_Repository::class) : new AIPS_Author_Topics_Repository());
		$this->authors_repo          = $authors_repo ?: ($container->has(AIPS_Authors_Repository::class) ? $container->make(AIPS_Authors_Repository::class) : new AIPS_Authors_Repository());

		if ($embeddings_service !== null) {
			$this->embeddings_service = $embeddings_service;
		} elseif ($config !== null && $config !== AIPS_Config::get_instance()) {
			$this->embeddings_service = new AIPS_Embeddings_Service(null, null, $this->config);
		} else {
			$this->embeddings_service = $container->has(AIPS_Embeddings_Service::class)
				? $container->make(AIPS_Embeddings_Service::class)
				: new AIPS_Embeddings_Service(null, null, $this->config);
		}

		// Register AJAX handlers
		add_action('wp_ajax_aips_indexer_get_status', array($this, 'ajax_get_status'));
		add_action('wp_ajax_aips_indexer_process_batch', array($this, 'ajax_process_batch'));
		add_action('wp_ajax_aips_indexer_clear_index', array($this, 'ajax_clear_index'));
		add_action('wp_ajax_aips_indexer_get_graph', array($this, 'ajax_get_graph'));
		add_action('wp_ajax_aips_indexer_run_cannibalization_audit', array($this, 'ajax_run_cannibalization_audit'));
		add_action('wp_ajax_aips_indexer_save_settings', array($this, 'ajax_save_settings'));
		add_action('wp_ajax_aips_indexer_search_posts', array($this, 'ajax_search_posts'));
		add_action('wp_ajax_aips_indexer_fetch_meow_environments', array($this, 'ajax_fetch_meow_environments'));
		add_action('wp_ajax_aips_indexer_get_post_clusters', array($this, 'ajax_get_post_clusters'));
		add_action('wp_ajax_aips_indexer_save_pillar', array($this, 'ajax_save_pillar'));
		add_action('wp_ajax_aips_indexer_rename_post_cluster', array($this, 'ajax_rename_post_cluster'));
		add_action('wp_ajax_aips_indexer_generate_gap_ideas', array($this, 'ajax_generate_gap_ideas'));
		add_action('wp_ajax_aips_indexer_commit_gap_topics', array($this, 'ajax_commit_gap_topics'));
		add_action('wp_ajax_aips_indexer_resume_cooldown', array($this, 'ajax_resume_cooldown'));
		add_action('wp_ajax_aips_indexer_pause_scan', array($this, 'ajax_pause_scan'));
	}

	/**
	 * Scan state shared by every open Content Intelligence tab.
	 *
	 * @return AIPS_Indexer_Scan_State
	 */
	private function scan_state(): AIPS_Indexer_Scan_State {
		return new AIPS_Indexer_Scan_State();
	}

	/**
	 * Prepare shared base view data and banner alerts for Content Intelligence pages.
	 *
	 * @return array
	 */
	private function get_shared_view_data(): array {
		$post_types = (array) $this->config->get_option('aips_indexer_post_types', array('post'));

		try {
			$status = $this->indexer_service->get_indexing_status($post_types);
		} catch (\Throwable $e) {
			$status = array(
				'total_posts'        => 0,
				'indexed'            => 0,
				'unindexed'          => 0,
				'percent'            => 0,
				'total_topics'       => 0,
				'indexed_topics'     => 0,
				'unindexed_topics'   => 0,
				'topics_percent'     => 0,
				'posts'              => array('total' => 0, 'indexed' => 0, 'unindexed' => 0, 'percent' => 0),
				'topics'             => array('total' => 0, 'indexed' => 0, 'unindexed' => 0, 'percent' => 0),
				'combined'           => array('total' => 0, 'indexed' => 0, 'unindexed' => 0, 'percent' => 0),
				'post_types'         => $post_types,
				'scope'              => 'aips_only',
				'embeddings_enabled' => true,
				'rate_limits'        => array(),
			);
		}

		try {
			$stats = $this->embeddings_repo->get_stats();
		} catch (\Throwable $e) {
			$stats = array(
				'total'        => 0,
				'posts'        => 0,
				'topics'       => 0,
				'by_post_type' => array(),
				'models'       => array(),
			);
		}

		try {
			$stored_dims = $this->embeddings_repo->get_stored_dimensions();
		} catch (\Throwable $e) {
			$stored_dims = array();
		}

		$active_dims = (int) $this->config->get_option('aips_embeddings_dimensions', 1536);

		try {
			$cooldown_status = $this->rate_limiter->get_cooldown_status();
		} catch (\Throwable $e) {
			$cooldown_status = array(
				'is_paused'         => false,
				'paused_until'      => 0,
				'remaining_seconds' => 0,
				'reason'            => '',
			);
		}

		try {
			$queue_status = $this->indexer_service->get_queue_status();
		} catch (\Throwable $e) {
			$queue_status = array('is_running' => false, 'pending_count' => 0);
		}

		$model_state        = $this->get_model_mismatch_state();
		$stored_models      = $model_state['stored_models'];
		$active_model       = $model_state['active_model'];
		$model_mismatch     = $model_state['mismatch'];
		$dimension_mismatch = (!empty($stored_dims) && (count($stored_dims) > 1 || !in_array($active_dims, $stored_dims, true)));

		$settings = array(
			'embeddings_enabled'             => (bool) $this->config->get_option('aips_embeddings_enabled', true),
			'embeddings_provider'            => (string) $this->config->get_option('aips_embeddings_provider', ''),
			'embeddings_model'               => (string) $this->config->get_option('aips_embeddings_model', 'text-embedding-3-small'),
			'embeddings_env_id'              => (string) $this->config->get_option('aips_embeddings_env_id', ''),
			'embeddings_dimensions'          => $active_dims,
			'post_types'                     => $post_types,
			'similarity_threshold'           => (float) $this->config->get_option('aips_indexer_similarity_threshold', 0.65),
			'auto_index_on_publish'          => (bool) $this->config->get_option('aips_auto_index_on_publish', true),
			'verbose_history'                => (bool) $this->config->get_option('aips_indexer_verbose_history', false),
			'embeddings_scope'               => (string) $this->config->get_option('aips_embeddings_scope', 'aips_only'),
			'embeddings_rate_limits_enabled' => (bool) $this->config->get_option('aips_embeddings_rate_limits_enabled', true),
			'embeddings_daily_limit'         => (int) $this->config->get_option('aips_embeddings_daily_limit', 50),
			'embeddings_weekly_limit'        => (int) $this->config->get_option('aips_embeddings_weekly_limit', 200),
			'embeddings_monthly_limit'       => (int) $this->config->get_option('aips_embeddings_monthly_limit', 500),
			'rate_limits'                    => isset($status['rate_limits']) ? $status['rate_limits'] : array(),
			'related_posts_enabled'          => (bool) $this->config->get_option('aips_related_posts_enabled', true),
			'related_posts_auto_append'      => (bool) $this->config->get_option('aips_related_posts_auto_append', false),
			'related_posts_count'            => (int) $this->config->get_option('aips_related_posts_count', 4),
			'related_posts_heading'          => (string) $this->config->get_option('aips_related_posts_heading', 'Related Articles'),
			'related_posts_layout'           => (string) $this->config->get_option('aips_related_posts_layout', 'grid'),
			'deduplication_mode'             => (string) $this->config->get_option('aips_deduplication_mode', 'warn'),
			'deduplication_threshold'        => (float) $this->config->get_option('aips_deduplication_threshold', 0.85),
			'publish_execution_timing'       => (string) $this->config->get_option('aips_indexer_publish_execution_timing', 'queued'),
			'batch_size'                     => (int) $this->config->get_option('aips_indexer_batch_size', 10),
			'queue_debounce_seconds'         => (int) $this->config->get_option('aips_indexer_queue_debounce_seconds', 15),
			'quota_pause_enabled'            => (bool) $this->config->get_option('aips_indexer_quota_pause_enabled', true),
			'queue_notifications_enabled'    => (bool) $this->config->get_option('aips_indexer_queue_notifications_enabled', true),
			'error_pause_duration'           => (int) $this->config->get_option('aips_indexer_error_pause_duration', 30),
			'error_pause_unit'               => (string) $this->config->get_option('aips_indexer_error_pause_unit', 'minutes'),
			'consecutive_error_threshold'    => (int) $this->config->get_option('aips_indexer_consecutive_error_threshold', 2),
			'post_cluster_threshold'         => $this->resolve_cluster_threshold(),
			'scan_entity_scope'              => (string) $this->config->get_option('aips_indexer_scan_entity_scope', 'all'),
			'topics_continuous_sync'         => (bool) $this->config->get_option('aips_indexer_topics_continuous_sync', true),
			'topics_execution_timing'        => (string) $this->config->get_option('aips_indexer_topics_execution_timing', 'immediate'),
			'cooldown'                       => $cooldown_status,
			'queue_status'                   => $queue_status,
		);

		// Format Dimension / Model Mismatch Message
		$mismatch_messages = array();
		if ($dimension_mismatch) {
			$mismatch_messages[] = sprintf(
				/* translators: 1: stored dimensions, 2: active dimensions */
				esc_html__('Stored vector embeddings use %1$s dimensions, but your active environment is configured for %2$s dimensions. Cosine similarity comparisons cannot cross mismatched dimensions.', 'ai-post-scheduler'),
				'<strong>' . esc_html(implode(', ', (array) $stored_dims)) . '</strong>',
				'<strong>' . esc_html((string) $active_dims) . '</strong>'
			);
		}
		if ($model_mismatch) {
			$mismatch_messages[] = sprintf(
				/* translators: 1: stored model IDs, 2: active model ID */
				esc_html__('Stored vector embeddings were made with %1$s, but the active embeddings model is %2$s. Vectors from different models cannot be compared, so similarity, duplicate checks, and internal links are unreliable until you re-index.', 'ai-post-scheduler'),
				'<strong>' . esc_html(implode(', ', $stored_models)) . '</strong>',
				'<strong>' . esc_html($active_model) . '</strong>'
			);
		}
		$dim_mismatch_message = implode(' ', $mismatch_messages);

		// Format Rate Limit Message
		$rate_limits_info   = isset($status['rate_limits']) ? $status['rate_limits'] : array();
		$is_rate_limited    = !empty($rate_limits_info['is_rate_limited']);
		$exceeded_limit     = !empty($rate_limits_info['exceeded_limit']) ? (string) $rate_limits_info['exceeded_limit'] : '';
		$rate_limit_message = '';
		if ($is_rate_limited) {
			if (!empty($exceeded_limit)) {
				$rate_limit_message = sprintf(
					/* translators: 1: period */
					esc_html__('The %1$s vector embedding rate limit quota has been reached to protect your API budget. Scanning is paused.', 'ai-post-scheduler'),
					esc_html($exceeded_limit)
				);
			} else {
				$rate_limit_message = esc_html__('Vector embedding rate limit quota reached. Scanning paused.', 'ai-post-scheduler');
			}
		}

		// The rate limiter reports is_paused / paused_until. The banner and
		// countdown read active / until / remaining_seconds.
		$cooldown_banner = $this->format_cooldown_banner($cooldown_status);

		$banners = array(
			'embeddings_disabled' => empty($settings['embeddings_enabled']),
			'dimension_mismatch'  => array(
				'active'         => $dimension_mismatch || $model_mismatch,
				'stored_dims'    => $stored_dims,
				'active_dims'    => $active_dims,
				'model_mismatch' => $model_mismatch,
				'stored_models'  => $stored_models,
				'active_model'   => $active_model,
				'message'        => $dim_mismatch_message,
			),
			'rate_limit'          => array(
				'active'         => $is_rate_limited,
				'exceeded_limit' => $exceeded_limit,
				'message'        => $rate_limit_message,
			),
			'cooldown'            => $cooldown_banner,
		);

		return compact(
			'status',
			'stats',
			'stored_dims',
			'active_dims',
			'cooldown_status',
			'queue_status',
			'dimension_mismatch',
			'settings',
			'banners'
		);
	}

	/**
	 * Resolve the active embeddings model from the embeddings service with config fallback.
	 *
	 * @return string
	 */
	private function get_active_embeddings_model(): string {
		$active_model = $this->embeddings_service->get_active_model();
		if ('' === $active_model) {
			$active_model = AIPS_Embeddings_Model_Catalog::sanitize_model($this->config->get_option('aips_embeddings_model', AIPS_Embeddings_Model_Catalog::DEFAULT_MODEL));
		}

		return $active_model;
	}

	/**
	 * Compare the models in stored vectors with the active embeddings model.
	 *
	 * @return array{stored_models:string[],active_model:string,mismatch:bool}
	 */
	private function get_model_mismatch_state() {
		try {
			$stored_models = array_values(array_filter(array_map('strval', (array) $this->embeddings_repo->get_stored_models())));
		} catch (\Throwable $e) {
			$stored_models = array();
		}

		$active_model = $this->get_active_embeddings_model();

		return array(
			'stored_models' => $stored_models,
			'active_model'  => $active_model,
			'mismatch'      => !empty($stored_models) && (count($stored_models) > 1 || !in_array($active_model, $stored_models, true)),
		);
	}

	/**
	 * Map limiter cooldown status onto the banner the Content Intelligence templates render.
	 *
	 * Remaining seconds are computed from paused_until so the countdown matches
	 * the option the rate limiter actually stores (aips_indexer_paused_until).
	 *
	 * @param array $cooldown_status Status from AIPS_Embeddings_Rate_Limiter::get_cooldown_status().
	 * @return array{active: bool, remaining_seconds: int, remaining_formatted: string, until: int, reason: string, message: string}
	 */
	private function format_cooldown_banner(array $cooldown_status): array {
		$paused_until       = isset($cooldown_status['paused_until']) ? (int) $cooldown_status['paused_until'] : 0;
		$now                = AIPS_DateTime::now()->timestamp();
		$is_cooldown_active = !empty($cooldown_status['is_paused']);
		$cooldown_until     = $is_cooldown_active ? $paused_until : 0;
		$cooldown_remaining = $is_cooldown_active ? max(0, $paused_until - $now) : 0;
		$cooldown_reason    = isset($cooldown_status['reason']) ? (string) $cooldown_status['reason'] : '';
		$cooldown_message   = '';

		if (!empty($cooldown_reason)) {
			$cooldown_message = sprintf(
				/* translators: 1: reason */
				esc_html__('Remote provider reported: "%s". Operations are temporarily halted to respect remote rate limits.', 'ai-post-scheduler'),
				esc_html($cooldown_reason)
			);
		} else {
			$cooldown_message = esc_html__('Remote rate limits encountered. Operations are temporarily paused.', 'ai-post-scheduler');
		}

		return array(
			'active'              => $is_cooldown_active,
			'remaining_seconds'   => $cooldown_remaining,
			'remaining_formatted' => gmdate('i:s', $cooldown_remaining),
			'until'               => $cooldown_until,
			'reason'              => $cooldown_reason,
			'message'             => $cooldown_message,
		);
	}

	/**
	 * Prepare view data for the primary Content Intelligence Hub page.
	 *
	 * @return array
	 */
	public function get_intelligence_hub_view_data(): array {
		$shared = $this->get_shared_view_data();
		extract($shared);

		$total_posts    = isset($status['total_posts']) ? (int) $status['total_posts'] : 0;
		$indexed        = isset($status['indexed']) ? (int) $status['indexed'] : 0;
		$unindexed      = isset($status['unindexed']) ? (int) $status['unindexed'] : 0;
		$percent        = isset($status['percent']) ? (int) $status['percent'] : 0;

		$total_topics       = isset($status['total_topics']) ? (int) $status['total_topics'] : 0;
		$indexed_topics     = isset($status['indexed_topics']) ? (int) $status['indexed_topics'] : 0;
		$unindexed_topics   = isset($status['unindexed_topics']) ? (int) $status['unindexed_topics'] : 0;
		$topics_percent     = isset($status['topics_percent']) ? (int) $status['topics_percent'] : 0;
		$combined_unindexed = $unindexed + $unindexed_topics;

		// The card shows the active model and size (what new embeddings use),
		// not whichever model happens to be stored first in the table.
		$active_model = $this->get_active_embeddings_model();
		$active_dims  = (int) $this->config->get_option('aips_embeddings_dimensions', 1536);

		$metrics = array(
			'total_posts'               => $total_posts,
			'indexed'                   => $indexed,
			'unindexed'                 => $unindexed,
			'percent'                   => $percent,
			'total_topics'              => $total_topics,
			'indexed_topics'            => $indexed_topics,
			'unindexed_topics'          => $unindexed_topics,
			'topics_percent'            => $topics_percent,
			'combined_unindexed'        => $combined_unindexed,
			'unindexed_breakdown_label' => sprintf(
				/* translators: 1: unindexed posts, 2: unindexed topics */
				esc_html__('%1$d posts, %2$d topics pending', 'ai-post-scheduler'),
				$unindexed,
				$unindexed_topics
			),
			'active_model'              => $active_model,
			'active_dims'               => $active_dims,
		);

		// Post Types Breakdown
		$all_post_types = get_post_types(array('public' => true), 'objects');
		if (isset($all_post_types['attachment'])) {
			unset($all_post_types['attachment']);
		}

		$post_type_breakdown = array();
		if (is_array($all_post_types)) {
			foreach ($all_post_types as $pt_slug => $pt_obj) {
				$in_scope     = in_array($pt_slug, $settings['post_types'], true);
				$pt_counts    = wp_count_posts($pt_slug);
				$pt_published = (is_object($pt_counts) && isset($pt_counts->publish)) ? (int) $pt_counts->publish : 0;
				$pt_indexed   = isset($stats['by_post_type'][$pt_slug]) ? (int) $stats['by_post_type'][$pt_slug] : 0;
				$pt_pct       = $pt_published > 0 ? (int) min(100, round(($pt_indexed / $pt_published) * 100)) : 0;
				$label        = (is_object($pt_obj) && isset($pt_obj->labels->singular_name)) ? $pt_obj->labels->singular_name : (string) $pt_slug;

				$post_type_breakdown[] = array(
					'slug'             => $pt_slug,
					'label'            => $label,
					'in_scope'         => $in_scope,
					'published_count'  => $pt_published,
					'indexed_count'    => $pt_indexed,
					'coverage_percent' => $pt_pct,
				);
			}
		}

		return array_merge($shared, compact('metrics', 'post_type_breakdown', 'all_post_types'));
	}

	/**
	 * Prepare view data for the Topic Clusters & Content Gaps page.
	 *
	 * @return array
	 */
	public function get_clusters_view_data(): array {
		$shared = $this->get_shared_view_data();
		extract($shared);

		$cluster_threshold = isset($settings['post_cluster_threshold']) ? (float) $settings['post_cluster_threshold'] : 0.65;
		$cluster_config    = array(
			'threshold'         => $cluster_threshold,
			'threshold_percent' => (int) round($cluster_threshold * 100),
			'min_size'          => max(2, (int) $this->config->get_option('aips_cluster_default_min_size', 3)),
		);

		try {
			$authors = $this->authors_repo->get_all(true);
		} catch (\Throwable $e) {
			$authors = array();
		}

		return array_merge($shared, compact('cluster_config', 'authors'));
	}

	/**
	 * Prepare view data for the Cannibalization Audit page.
	 *
	 * @return array
	 */
	public function get_cannibalization_view_data(): array {
		return $this->get_shared_view_data();
	}

	/**
	 * Render the primary Content Intelligence Hub Admin Page (Graph Visualizer & Health).
	 */
	public function render_intelligence_hub() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'ai-post-scheduler'));
		}

		extract($this->get_intelligence_hub_view_data());
		include AIPS_PLUGIN_DIR . 'templates/admin/content-intelligence.php';
	}

	/**
	 * Render the dedicated Topic Clusters & Content Gaps Admin Page.
	 */
	public function render_clusters_page() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'ai-post-scheduler'));
		}

		extract($this->get_clusters_view_data());
		include AIPS_PLUGIN_DIR . 'templates/admin/content-intelligence-clusters.php';
	}

	/**
	 * Render the dedicated Cannibalization & Semantic Duplicate Audit Admin Page.
	 */
	public function render_cannibalization_page() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'ai-post-scheduler'));
		}

		extract($this->get_cannibalization_view_data());
		include AIPS_PLUGIN_DIR . 'templates/admin/content-intelligence-cannibalization.php';
	}

	/**
	 * Render the Content Indexer Admin Page (legacy backward compatibility).
	 */
	public function render_page() {
		$this->render_intelligence_hub();
	}

	/**
	 * AJAX: Get current indexing status and metrics.
	 */
	public function ajax_get_status() {
		$this->verify_request();

		$post_types  = (array) $this->config->get_option('aips_indexer_post_types', array('post'));
		$status      = $this->indexer_service->get_indexing_status($post_types);
		$stats       = $this->embeddings_repo->get_stats();
		$stored_dims = $this->embeddings_repo->get_stored_dimensions();
		$active_dims = (int) $this->config->get_option('aips_embeddings_dimensions', 1536);

		$dimension_mismatch = (!empty($stored_dims) && (count($stored_dims) > 1 || !in_array($active_dims, $stored_dims, true)));
		$model_state        = $this->get_model_mismatch_state();

		AIPS_Ajax_Response::success(array(
			'stored_models'      => $model_state['stored_models'],
			'active_model'       => $model_state['active_model'],
			'model_mismatch'     => $model_state['mismatch'],
			'embeddings_enabled' => (bool) $this->config->get_option('aips_embeddings_enabled', true),
			'status'             => $status,
			'stats'              => $stats,
			'stored_dimensions'  => $stored_dims,
			'active_dimensions'  => $active_dims,
			'dimension_mismatch' => $dimension_mismatch,
			'cooldown'           => $this->rate_limiter->get_cooldown_status(),
			'queue_status'       => $this->indexer_service->get_queue_status(),
			'scan'               => $this->scan_state()->get(),
		));
	}

	/**
	 * AJAX: Process a progressive indexing batch.
	 */
	public function ajax_process_batch() {
		$this->verify_request();

		if (!$this->config->get_option('aips_embeddings_enabled', true)) {
			AIPS_Ajax_Response::error(__('The vector embeddings system is disabled in settings.', 'ai-post-scheduler'));
		}

		$batch_size   = isset($_POST['batch_size']) ? absint($_POST['batch_size']) : 10;
		$last_post_id = isset($_POST['last_post_id']) ? absint($_POST['last_post_id']) : 0;
		$entity_scope = isset($_POST['entity_scope']) ? sanitize_key($_POST['entity_scope']) : (string) $this->config->get_option('aips_indexer_scan_entity_scope', 'all');
		$post_types   = (array) $this->config->get_option('aips_indexer_post_types', array('post'));
		$owner        = isset($_POST['scan_owner']) ? sanitize_key(wp_unslash($_POST['scan_owner'])) : '';
		$is_start     = !empty($_POST['scan_start']);

		$scan_state = $this->scan_state();

		if ($owner !== '') {
			$claim = $scan_state->claim($owner, $entity_scope, $last_post_id, $is_start);
			if (!$claim['allowed']) {
				// Paused from another tab, or another tab is running the scan.
				AIPS_Ajax_Response::success(array(
					'scan_stopped' => true,
					'stop_reason'  => $claim['reason'],
					'last_post_id' => $claim['last_post_id'],
					'scan'         => $scan_state->get(),
				));
			}
			$last_post_id = $claim['last_post_id'];
		}

		$result = $this->indexer_service->process_indexing_batch($batch_size, $last_post_id, $post_types, 'publish', $entity_scope);

		if ($owner !== '') {
			$scan_state->record_batch($owner, $result);
			$result['scan'] = $scan_state->get();
		}

		AIPS_Ajax_Response::success($result);
	}

	/**
	 * AJAX: Pause the scan from any tab, keeping its position.
	 */
	public function ajax_pause_scan() {
		$this->verify_request();

		AIPS_Ajax_Response::success(array(
			'scan' => $this->scan_state()->pause(),
		));
	}

	/**
	 * AJAX: Clear all embeddings and relationships index.
	 */
	public function ajax_clear_index() {
		$this->verify_request();

		$this->indexer_service->clear_index();
		$this->scan_state()->reset();

		AIPS_History_Event_Recorder::instance()->record_simple(
			AIPS_History_Event_Type::CONTENT_INDEX_CLEARED,
			true,
			__('Content index cleared', 'ai-post-scheduler'),
			'content_index_operation',
			array('event' => __('Clear content index', 'ai-post-scheduler')),
			'manual'
		);

		AIPS_Ajax_Response::success(array(
			'message' => __('Index cleared successfully.', 'ai-post-scheduler'),
		));
	}

	/**
	 * AJAX: Fetch graph data for a specific post.
	 */
	public function ajax_get_graph() {
		$this->verify_request();

		$post_id        = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
		$source_type    = isset($_POST['source_type']) ? sanitize_key($_POST['source_type']) : 'post';
		$limit          = isset($_POST['limit']) ? absint($_POST['limit']) : 15;
		$min_similarity = isset($_POST['min_similarity']) ? (float) $_POST['min_similarity'] : 0.50;

		if ($post_id <= 0) {
			if ('topic' === $source_type) {
				$indexed_topics = $this->embeddings_repo->get_all_topics_for_similarity();
				if (!empty($indexed_topics)) {
					$post_id = (int) $indexed_topics[0]->object_id;
				}
			} else {
				$post_types  = (array) $this->config->get_option('aips_indexer_post_types', array('post'));
				$indexed_ids = $this->embeddings_repo->get_all_for_similarity('post', $post_types, 'publish');
				if (!empty($indexed_ids)) {
					$post_id = (int) $indexed_ids[0]->object_id;
				}
			}
		}

		if ($post_id <= 0) {
			AIPS_Ajax_Response::error(__('No indexed items found to visualize.', 'ai-post-scheduler'));
		}

		$graph = $this->related_service->get_graph_data_for_post($post_id, $limit, $min_similarity, $source_type);

		AIPS_Ajax_Response::success(array(
			'post_id'     => $post_id,
			'source_type' => $source_type,
			'graph'       => $graph,
		));
	}

	/**
	 * AJAX: Run site-wide Cannibalization / Duplicate Post audit.
	 */
	public function ajax_run_cannibalization_audit() {
		$this->verify_request();

		$threshold   = isset($_POST['threshold']) ? (float) $_POST['threshold'] : (float) $this->config->get_option('aips_deduplication_threshold', 0.85);
		$limit       = isset($_POST['limit']) ? absint($_POST['limit']) : (int) $this->config->get_option('aips_audit_result_limit', 50);
		$entity_type = isset($_POST['entity_type']) ? sanitize_key($_POST['entity_type']) : 'all';

		$results = $this->deduplication_service->get_cannibalization_audit_results($threshold, $limit, $entity_type);

		AIPS_History_Event_Recorder::instance()->record_simple(
			AIPS_History_Event_Type::CANNIBALIZATION_AUDIT_RUN,
			true,
			sprintf(__('Cannibalization audit found %d clusters', 'ai-post-scheduler'), count($results)),
			'content_index_operation',
			array('event' => __('Cannibalization audit', 'ai-post-scheduler'), 'detail' => sprintf(__('Threshold %1$s, entity type %2$s', 'ai-post-scheduler'), $threshold, $entity_type)),
			'manual',
			array('threshold' => $threshold, 'limit' => $limit, 'entity_type' => $entity_type, 'clusters' => count($results))
		);

		AIPS_Ajax_Response::success(array(
			'clusters'    => $results,
			'count'       => count($results),
			'entity_type' => $entity_type,
		));
	}

	/**
	 * AJAX: Search indexed posts for graph visualizer selector.
	 */
	public function ajax_search_posts() {
		$this->verify_request();

		$query      = isset($_POST['q']) ? sanitize_text_field($_POST['q']) : '';
		$post_types = (array) $this->config->get_option('aips_indexer_post_types', array('post'));

		$args = array(
			'post_type'      => $post_types,
			'post_status'    => 'publish',
			'posts_per_page' => 15,
		);

		if (!empty($query)) {
			$args['s'] = $query;
		}

		$posts = get_posts($args);

		$results = array();
		if (!empty($posts)) {
			$post_ids    = wp_list_pluck($posts, 'ID');
			$indexed_map = $this->embeddings_repo->get_by_post_ids($post_ids);

			foreach ($posts as $p) {
				$is_indexed = isset($indexed_map[$p->ID]);
				$results[]  = array(
					'id'         => $p->ID,
					'title'      => $p->post_title,
					'label'      => $p->post_title . " ({$p->post_type} #{$p->ID})",
					'post_type'  => $p->post_type,
					'is_indexed' => $is_indexed,
				);
			}
		}

		AIPS_Ajax_Response::success(array('results' => $results));
	}

	/**
	 * AJAX: Fetch configured embedding environments / connections from Meow Apps AI Engine.
	 */
	public function ajax_fetch_meow_environments() {
		$this->verify_request();

		$meow = new AIPS_Meow_AI_Provider();
		if (!$meow->is_available()) {
			AIPS_Ajax_Response::error(__('Meow Apps AI Engine is not available.', 'ai-post-scheduler'));
		}

		$environments = $meow->get_embeddings_environments();

		AIPS_Ajax_Response::success(array(
			'environments' => $environments,
			'count'        => count($environments),
		));
	}

	/**
	 * AJAX: Save Content Indexer and Related Posts configuration.
	 */
	public function ajax_save_settings() {
		$this->verify_request();

		if (isset($_POST['embeddings_enabled'])) {
			$embeddings_enabled = filter_var($_POST['embeddings_enabled'], FILTER_VALIDATE_BOOLEAN);
			$this->config->set_option('aips_embeddings_enabled', $embeddings_enabled);
		}

		if (isset($_POST['embeddings_provider'])) {
			$this->config->set_option('aips_embeddings_provider', sanitize_key($_POST['embeddings_provider']));
		}

		if (isset($_POST['embeddings_model'])) {
			$this->config->set_option('aips_embeddings_model', sanitize_text_field($_POST['embeddings_model']));
		}

		if (isset($_POST['embeddings_env_id'])) {
			$this->config->set_option('aips_embeddings_env_id', sanitize_text_field($_POST['embeddings_env_id']));
		}

		if (isset($_POST['embeddings_dimensions'])) {
			$this->config->set_option('aips_embeddings_dimensions', max(1, absint($_POST['embeddings_dimensions'])));
		}

		if (isset($_POST['post_types']) && is_array($_POST['post_types'])) {
			$post_types = array_map('sanitize_key', $_POST['post_types']);
			$this->config->set_option('aips_indexer_post_types', $post_types);
		}

		if (isset($_POST['similarity_threshold'])) {
			$this->config->set_option('aips_indexer_similarity_threshold', (float) $_POST['similarity_threshold']);
		}

		if (isset($_POST['auto_index_on_publish'])) {
			$auto_index = filter_var($_POST['auto_index_on_publish'], FILTER_VALIDATE_BOOLEAN);
			$this->config->set_option('aips_auto_index_on_publish', $auto_index);
		}

		if (isset($_POST['verbose_history'])) {
			$verbose_history = filter_var($_POST['verbose_history'], FILTER_VALIDATE_BOOLEAN);
			$this->config->set_option('aips_indexer_verbose_history', $verbose_history);
		}

		if (isset($_POST['related_posts_enabled'])) {
			$rel_enabled = filter_var($_POST['related_posts_enabled'], FILTER_VALIDATE_BOOLEAN);
			$this->config->set_option('aips_related_posts_enabled', $rel_enabled);
		}

		if (isset($_POST['related_posts_auto_append'])) {
			$auto_append = filter_var($_POST['related_posts_auto_append'], FILTER_VALIDATE_BOOLEAN);
			$this->config->set_option('aips_related_posts_auto_append', $auto_append);
		}

		if (isset($_POST['related_posts_count'])) {
			$this->config->set_option('aips_related_posts_count', max(1, min(12, absint($_POST['related_posts_count']))));
		}

		if (isset($_POST['related_posts_heading'])) {
			$this->config->set_option('aips_related_posts_heading', sanitize_text_field($_POST['related_posts_heading']));
		}

		if (isset($_POST['related_posts_layout'])) {
			$layout = sanitize_key($_POST['related_posts_layout']);
			$this->config->set_option('aips_related_posts_layout', in_array($layout, array('grid', 'list'), true) ? $layout : 'grid');
		}

		if (isset($_POST['deduplication_mode'])) {
			$mode = sanitize_key($_POST['deduplication_mode']);
			$this->config->set_option('aips_deduplication_mode', in_array($mode, array('warn', 'block'), true) ? $mode : 'warn');
		}

		if (isset($_POST['deduplication_threshold'])) {
			$this->config->set_option('aips_deduplication_threshold', (float) $_POST['deduplication_threshold']);
		}

		if (isset($_POST['publish_execution_timing'])) {
			$timing = sanitize_key($_POST['publish_execution_timing']);
			$this->config->set_option('aips_indexer_publish_execution_timing', in_array($timing, array('immediate', 'queued', 'disabled'), true) ? $timing : 'queued');
		}

		if (isset($_POST['batch_size'])) {
			$this->config->set_option('aips_indexer_batch_size', max(1, min(50, absint($_POST['batch_size']))));
		}

		if (isset($_POST['queue_debounce_seconds'])) {
			$this->config->set_option('aips_indexer_queue_debounce_seconds', max(5, min(300, absint($_POST['queue_debounce_seconds']))));
		}

		if (isset($_POST['quota_pause_enabled'])) {
			$this->config->set_option('aips_indexer_quota_pause_enabled', filter_var($_POST['quota_pause_enabled'], FILTER_VALIDATE_BOOLEAN));
		}

		if (isset($_POST['queue_notifications_enabled'])) {
			$this->config->set_option('aips_indexer_queue_notifications_enabled', filter_var($_POST['queue_notifications_enabled'], FILTER_VALIDATE_BOOLEAN));
		}

		if (isset($_POST['error_pause_duration'])) {
			$this->config->set_option('aips_indexer_error_pause_duration', max(1, absint($_POST['error_pause_duration'])));
		}

		if (isset($_POST['error_pause_unit'])) {
			$unit = sanitize_key($_POST['error_pause_unit']);
			$this->config->set_option('aips_indexer_error_pause_unit', in_array($unit, array('minutes', 'hours', 'days'), true) ? $unit : 'minutes');
		}

		if (isset($_POST['consecutive_error_threshold'])) {
			$this->config->set_option('aips_indexer_consecutive_error_threshold', max(1, min(10, absint($_POST['consecutive_error_threshold']))));
		}

		if (isset($_POST['post_cluster_threshold'])) {
			$clamped_threshold = max(0.1, min(0.99, (float) $_POST['post_cluster_threshold']));
			$this->config->set_option('aips_indexer_similarity_threshold', $clamped_threshold);
			delete_option('aips_indexer_post_cluster_threshold');
		}

		if (isset($_POST['embeddings_scope'])) {
			$scope = sanitize_key($_POST['embeddings_scope']);
			$this->config->set_option('aips_embeddings_scope', in_array($scope, array('aips_only', 'all_posts'), true) ? $scope : 'aips_only');
		}

		if (isset($_POST['embeddings_rate_limits_enabled'])) {
			$this->config->set_option('aips_embeddings_rate_limits_enabled', filter_var($_POST['embeddings_rate_limits_enabled'], FILTER_VALIDATE_BOOLEAN));
		}

		if (isset($_POST['embeddings_daily_limit'])) {
			$this->config->set_option('aips_embeddings_daily_limit', absint($_POST['embeddings_daily_limit']));
		}

		if (isset($_POST['embeddings_weekly_limit'])) {
			$this->config->set_option('aips_embeddings_weekly_limit', absint($_POST['embeddings_weekly_limit']));
		}

		if (isset($_POST['embeddings_monthly_limit'])) {
			$this->config->set_option('aips_embeddings_monthly_limit', absint($_POST['embeddings_monthly_limit']));
		}

		if (isset($_POST['scan_entity_scope'])) {
			$scope = sanitize_key($_POST['scan_entity_scope']);
			$this->config->set_option('aips_indexer_scan_entity_scope', in_array($scope, array('all', 'posts', 'topics'), true) ? $scope : 'all');
		}

		if (isset($_POST['topics_continuous_sync'])) {
			$this->config->set_option('aips_indexer_topics_continuous_sync', filter_var($_POST['topics_continuous_sync'], FILTER_VALIDATE_BOOLEAN));
		}

		if (isset($_POST['topics_execution_timing'])) {
			$timing = sanitize_key($_POST['topics_execution_timing']);
			$this->config->set_option('aips_indexer_topics_execution_timing', in_array($timing, array('immediate', 'queued'), true) ? $timing : 'immediate');
		}

		AIPS_Ajax_Response::success(array(
			'message' => __('Settings saved successfully.', 'ai-post-scheduler'),
		));
	}

	/**
	 * Resolve effective semantic/cluster threshold with backward-compatible legacy fallback.
	 *
	 * @return float
	 */
	private function resolve_cluster_threshold(): float {
		$primary = (float) $this->config->get_option('aips_indexer_similarity_threshold', 0.65);
		$legacy  = $this->config->has_option('aips_indexer_post_cluster_threshold')
			? (float) $this->config->get_option('aips_indexer_post_cluster_threshold', 0.65)
			: null;
		return ($legacy !== null && abs($primary - 0.65) < 0.0001 && abs($legacy - 0.65) >= 0.0001)
			? $legacy
			: $primary;
	}

	/**
	 * AJAX: Get post clusters and orphan posts.
	 */
	public function ajax_get_post_clusters() {
		$this->verify_request();

		$threshold = isset($_POST['threshold']) ? (float) $_POST['threshold'] : $this->resolve_cluster_threshold();
		$min_size  = isset($_POST['min_size']) ? max(2, absint($_POST['min_size'])) : 2;
		$clusters  = $this->similarity_evaluator->detect_post_clusters($threshold, $min_size);

		// An orphan is a post that is not in any displayed cluster. Posts with no
		// inbound internal links are a separate (link) problem, so they are counted
		// separately instead of being mixed into the topic orphan list.
		$clustered_ids = array();
		foreach ($clusters as $c) {
			$clustered_ids = array_merge($clustered_ids, isset($c['member_ids']) ? (array) $c['member_ids'] : array());
		}
		$flagged        = $this->similarity_evaluator->get_orphan_posts($threshold, 'hybrid', $clustered_ids);
		$orphans        = array();
		$unlinked_posts = 0;
		foreach ($flagged as $row) {
			$type = isset($row['orphan_type']) ? $row['orphan_type'] : '';
			if ($type !== 'unlinked_post') {
				$orphans[] = $row;
			}
			if ($type === 'unlinked_post' || $type === 'isolated_and_unlinked') {
				$unlinked_posts++;
			}
		}

		$total_clusters  = count($clusters);
		$clustered_posts = 0;
		$cohesion_sum    = 0.0;
		foreach ($clusters as $c) {
			$clustered_posts += isset($c['post_count']) ? (int) $c['post_count'] : (isset($c['posts']) ? count($c['posts']) : 0);
			$cohesion_sum    += isset($c['cohesion_pct']) ? (float) $c['cohesion_pct'] : 0.0;
		}
		$avg_cohesion = $total_clusters > 0 ? round($cohesion_sum / $total_clusters, 1) : 0;
		$orphan_count = count($orphans);
		$cluster_meta = $this->similarity_evaluator->get_last_cluster_meta();

		AIPS_Ajax_Response::success(array(
			'clusters'  => array_values($clusters),
			'orphans'   => $orphans,
			'count'     => $total_clusters,
			'truncated' => !empty($cluster_meta['truncated']),
			'meta'      => $cluster_meta,
			'stats'     => array(
				'total_clusters'  => $total_clusters,
				'clustered_posts' => $clustered_posts,
				'avg_cohesion'    => $avg_cohesion,
				'orphan_posts'    => $orphan_count,
				'unlinked_posts'  => $unlinked_posts,
			),
		));
	}

	/**
	 * AJAX: Designate a pillar post for a post cluster.
	 */
	public function ajax_save_pillar() {
		$this->verify_request();

		$cluster_id     = isset($_POST['cluster_id']) ? sanitize_text_field($_POST['cluster_id']) : '';
		$pillar_post_id = isset($_POST['pillar_post_id']) ? absint($_POST['pillar_post_id']) : 0;

		if (empty($cluster_id) || $pillar_post_id <= 0) {
			AIPS_Ajax_Response::error(__('Missing cluster ID or valid pillar post ID.', 'ai-post-scheduler'));
		}

		$success = $this->similarity_evaluator->set_pillar_post($cluster_id, $pillar_post_id);

		if ($success) {
			AIPS_Ajax_Response::success(array('message' => __('Pillar post designated successfully.', 'ai-post-scheduler')));
		} else {
			AIPS_Ajax_Response::error(__('Failed to save pillar post designation.', 'ai-post-scheduler'));
		}
	}

	/**
	 * AJAX: Rename a post cluster.
	 */
	public function ajax_rename_post_cluster() {
		$this->verify_request();

		$cluster_id  = isset($_POST['cluster_id']) ? sanitize_text_field($_POST['cluster_id']) : '';
		$custom_name = isset($_POST['custom_name']) ? sanitize_text_field($_POST['custom_name']) : '';

		if (empty($cluster_id) || empty($custom_name)) {
			AIPS_Ajax_Response::error(__('Cluster ID and custom name are required.', 'ai-post-scheduler'));
		}

		$this->similarity_evaluator->rename_post_cluster($cluster_id, $custom_name);

		AIPS_Ajax_Response::success(array('message' => __('Cluster renamed successfully.', 'ai-post-scheduler')));
	}

	/**
	 * AJAX: Generate AI content gap suggestions for a post cluster.
	 */
	public function ajax_generate_gap_ideas() {
		$this->verify_request();

		$cluster_id = isset($_POST['cluster_id']) ? sanitize_text_field($_POST['cluster_id']) : '';
		$post_id    = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;

		if ($post_id <= 0 && !empty($cluster_id)) {
			$clusters = (array) $this->config->get_option('aips_post_clusters', array());
			if (isset($clusters[$cluster_id]['pillar_id'])) {
				$post_id = (int) $clusters[$cluster_id]['pillar_id'];
			}
		}

		if ($post_id <= 0) {
			AIPS_Ajax_Response::error(__('Missing target post ID or valid cluster pillar post ID.', 'ai-post-scheduler'));
		}

		$suggestions = $this->similarity_evaluator->generate_gap_suggestions($post_id, $cluster_id);

		if (is_wp_error($suggestions)) {
			AIPS_Ajax_Response::error($suggestions->get_error_message());
		}

		AIPS_Ajax_Response::success(array(
			'cluster_id'  => $cluster_id,
			'suggestions' => $suggestions,
			'count'       => count($suggestions),
		));
	}

	/**
	 * AJAX: Commit content gap ideas directly into Author Topics pending approval.
	 */
	public function ajax_commit_gap_topics() {
		$this->verify_request();

		$author_id = isset($_POST['author_id']) ? absint($_POST['author_id']) : 0;
		$topics    = isset($_POST['topics']) && is_array($_POST['topics']) ? array_map('sanitize_text_field', $_POST['topics']) : array();

		if ($author_id <= 0) {
			AIPS_Ajax_Response::error(__('Please select a valid author.', 'ai-post-scheduler'));
		}

		if (empty($topics)) {
			AIPS_Ajax_Response::error(__('No topics provided to commit.', 'ai-post-scheduler'));
		}

		$author = $this->authors_repo->get_by_id($author_id);
		if (!$author) {
			AIPS_Ajax_Response::error(__('Selected author does not exist.', 'ai-post-scheduler'));
		}

		$inserted = 0;
		foreach ($topics as $title) {
			$title = trim($title);
			if (empty($title)) {
				continue;
			}

			$id = $this->topics_repo->create(array(
				'author_id'    => $author_id,
				'topic_title'  => $title,
				'status'       => 'pending',
				'generated_at' => AIPS_DateTime::now()->timestamp(),
			));

			if ($id) {
				$inserted++;
			}
		}

		AIPS_Ajax_Response::success(array(
			'message'  => sprintf(
				/* translators: 1: number of topics, 2: author name */
				__('Successfully committed %1$d topic(s) to author "%2$s".', 'ai-post-scheduler'),
				$inserted,
				$author->name
			),
			'inserted' => $inserted,
		));
	}

	/**
	 * AJAX: Clear active cooldown and resume indexing.
	 */
	public function ajax_resume_cooldown() {
		$this->verify_request();

		$this->rate_limiter->clear_cooldown();

		AIPS_Ajax_Response::success(array(
			'message'  => __('Cooldown cleared. Indexing operations have been resumed.', 'ai-post-scheduler'),
			'cooldown' => $this->rate_limiter->get_cooldown_status(),
		));
	}

	/**
	 * Verify nonce and capability for AJAX calls.
	 */
	private function verify_request() {
		if (!check_ajax_referer('aips_ajax_nonce', 'nonce', false)) {
			AIPS_Ajax_Response::error(__('Security check failed. Please refresh the page.', 'ai-post-scheduler'), 'invalid_nonce');
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::error(__('Permission denied.', 'ai-post-scheduler'), 'forbidden');
		}
	}
}

if (!class_exists('AIPS_Content_Intelligence_Controller')) {
	class_alias(AIPS_Content_Indexer_Controller::class, 'AIPS_Content_Intelligence_Controller');
}


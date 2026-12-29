<?php
/**
 * Deduplication Service
 *
 * 360° Semantic Deduplication and Content Cannibalization Shield.
 * Evaluates candidate topics against both existing topics and published articles,
 * provides pre-generation duplicate gatekeeping, and site-wide cannibalization audits.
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
 * Class AIPS_Deduplication_Service
 *
 * Service for semantic duplicate detection across topics, posts, and CPTs.
 */
class AIPS_Deduplication_Service {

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
	 * @var AIPS_Config
	 */
	private $config;

	/**
	 * @var AIPS_Logger_Interface
	 */
	private $logger;

	/**
	 * @var AIPS_Similarity_Evaluator
	 */
	private $similarity_evaluator;

	/**
	 * @var object|null Topics repository for resolving matched topic titles.
	 */
	private $topics_repo;

	/**
	 * Initialize deduplication service.
	 */
	public function __construct(
		?AIPS_Embeddings_Repository $embeddings_repo = null,
		?AIPS_Relationships_Repository $relationships_repo = null,
		$embeddings_service = null,
		?AIPS_Config $config = null,
		?AIPS_Logger_Interface $logger = null,
		?AIPS_Similarity_Evaluator $similarity_evaluator = null,
		$topics_repo = null
	) {
		$container = AIPS_Container::get_instance();

		$this->embeddings_repo      = $embeddings_repo      ?: ($container->has(AIPS_Embeddings_Repository::class) ? $container->make(AIPS_Embeddings_Repository::class) : new AIPS_Embeddings_Repository());
		$this->relationships_repo   = $relationships_repo   ?: ($container->has(AIPS_Relationships_Repository::class) ? $container->make(AIPS_Relationships_Repository::class) : new AIPS_Relationships_Repository());
		$this->embeddings_service   = $embeddings_service   ?: ($container->has(AIPS_Embeddings_Service::class) ? $container->make(AIPS_Embeddings_Service::class) : new AIPS_Embeddings_Service());
		$this->config               = $config               ?: AIPS_Config::get_instance();
		$this->logger               = $logger               ?: ($container->has(AIPS_Logger_Interface::class) ? $container->make(AIPS_Logger_Interface::class) : new AIPS_Logger());
		$this->similarity_evaluator = $similarity_evaluator ?: ($container->has(AIPS_Similarity_Evaluator::class) ? $container->make(AIPS_Similarity_Evaluator::class) : new AIPS_Similarity_Evaluator($this->config, $this->embeddings_repo, $this->embeddings_service));
		$this->topics_repo          = $topics_repo;
	}

	/**
	 * Evaluate candidate topics for duplicates against existing topics AND published posts.
	 *
	 * @param array    $topics    Array of topic data arrays.
	 * @param int|null $author_id Optional author ID filter.
	 * @return array Augmented topic arrays with metadata and adjusted scores.
	 */
	public function evaluate_topics_for_duplicates(array $topics, ?int $author_id = null) {
		if (empty($topics) || !$this->embeddings_service->is_embeddings_supported()) {
			return $topics;
		}

		$threshold = (float) $this->config->get_option('aips_deduplication_threshold', 0.85);

		// 1. Gather existing published post embeddings
		$post_types      = (array) $this->config->get_option('aips_indexer_post_types', array('post'));
		$post_embeddings = $this->embeddings_repo->get_all_for_similarity('post', $post_types, 'publish');

		$candidate_posts = array();
		foreach ($post_embeddings as $p_row) {
			$vec = $this->embeddings_repo->decode_embedding($p_row->embedding, 'post', (int) $p_row->object_id, !empty($p_row->content_hash) ? $p_row->content_hash : '');
			if (!empty($vec)) {
				$candidate_posts[] = array(
					'id'        => (int) $p_row->object_id,
					'type'      => 'post',
					'title'     => get_the_title((int) $p_row->object_id),
					'embedding' => $vec,
				);
			}
		}

		// 2. Gather existing topic embeddings
		$topic_embeddings = $this->embeddings_repo->get_all_for_similarity('topic');
		$candidate_topics = array();
		foreach ($topic_embeddings as $t_row) {
			$vec = $this->embeddings_repo->decode_embedding($t_row->embedding, 'topic', (int) $t_row->object_id, !empty($t_row->content_hash) ? $t_row->content_hash : '');
			if (!empty($vec)) {
				$candidate_topics[] = array(
					'id'        => (int) $t_row->object_id,
					'type'      => 'topic',
					'title'     => '', // filled if matched
					'embedding' => $vec,
				);
			}
		}

		$all_candidates = array_merge($candidate_posts, $candidate_topics);

		foreach ($topics as &$topic) {
			$text = isset($topic['topic_title']) ? (string) $topic['topic_title'] : '';
			if (empty($text)) {
				continue;
			}

			$embedding = $this->embeddings_service->generate_embedding($text);
			if (is_wp_error($embedding) || !is_array($embedding)) {
				continue;
			}

			$best_similarity = 0.0;
			$best_match      = '';
			$best_type       = '';
			$best_id         = 0;

			// Exclude the topic's own stored entry so a persisted topic (e.g. one
			// being re-checked after an embeddings outage) is not matched against
			// itself at ~1.0 similarity. New, unpersisted topics have no id and so
			// match nothing here.
			$self_id    = isset($topic['id']) ? (int) $topic['id'] : 0;
			$candidates = $all_candidates;
			if ($self_id > 0) {
				$candidates = array_values(array_filter(
					$all_candidates,
					static function ($candidate) use ($self_id) {
						return !('topic' === $candidate['type'] && (int) $candidate['id'] === $self_id);
					}
				));
			}

			$matches = $this->similarity_evaluator->find_top_matches($embedding, $candidates, 0.0, 1);
			if (!empty($matches)) {
				$top             = $matches[0];
				$best_similarity = (float) $top['similarity'];
				$best_type       = $top['type'];
				$best_id         = $top['id'];
				$resolved_title  = !empty($top['title']) ? (string) $top['title'] : '';
				if ('' === $resolved_title && 'topic' === $best_type && $best_id > 0) {
					$resolved_title = $this->resolve_topic_title((int) $best_id, $author_id);
				}
				$best_match = '' !== $resolved_title ? $resolved_title : "{$top['type']} #{$top['id']}";
			}

			$metadata = isset($topic['metadata']) ? json_decode($topic['metadata'], true) : array();
			if (!is_array($metadata)) {
				$metadata = array();
			}

			// Keep the vector in memory for same-request reuse (relevance scoring,
			// auto-approval), but never persist it: a ~1,536-float array bloats
			// aips_author_topics.metadata by ~50 KB/row and the canonical copy
			// lives in aips_embeddings.
			$topic['embedding'] = $embedding;

			if ($best_similarity >= $threshold) {
				$metadata['potential_duplicate']  = true;
				$metadata['duplicate_similarity'] = round($best_similarity, 4);
				$metadata['duplicate_match']      = $best_match;
				$metadata['duplicate_type']       = $best_type;
				$metadata['duplicate_id']         = $best_id;

				// Lower score for potential duplicate
				$topic['score'] = max(0, ((int) (isset($topic['score']) ? $topic['score'] : 50)) - 20);
			} else {
				$metadata['potential_duplicate'] = false;
			}

			$topic['metadata'] = wp_json_encode($metadata);
		}
		unset($topic);

		return $topics;
	}

	/**
	 * Pre-generation gatekeeper guard: check if a topic/title is semantically too similar to an existing post.
	 *
	 * @param string $title     Title/topic to evaluate.
	 * @param string $post_type Target post type.
	 * @return array{is_duplicate: bool, similarity: float, matched_post_id: int, matched_title: string, action: string}
	 */
	public function check_pre_generation_duplicate($title, $post_type = 'post') {
		$title = trim((string) $title);
		if (empty($title) || !$this->embeddings_service->is_embeddings_supported()) {
			return array(
				'is_duplicate'    => false,
				'similarity'      => 0.0,
				'matched_post_id' => 0,
				'matched_title'   => '',
				'action'          => 'allow',
			);
		}

		$threshold = (float) $this->config->get_option('aips_deduplication_threshold', 0.85);
		$mode      = (string) $this->config->get_option('aips_deduplication_mode', 'warn'); // 'warn' or 'block'

		$embedding = $this->embeddings_service->generate_embedding($title);
		if (is_wp_error($embedding) || !is_array($embedding)) {
			return array(
				'is_duplicate'    => false,
				'similarity'      => 0.0,
				'matched_post_id' => 0,
				'matched_title'   => '',
				'action'          => 'allow',
			);
		}

		$candidates = $this->embeddings_repo->get_all_for_similarity('post', array($post_type), 'publish');
		$matches    = $this->similarity_evaluator->find_top_matches($embedding, $candidates, 0.0, 1, 'post');

		$best_sim   = 0.0;
		$best_id    = 0;
		$best_title = '';

		if (!empty($matches)) {
			$best_sim   = (float) $matches[0]['similarity'];
			$best_id    = (int) $matches[0]['id'];
			$best_title = get_the_title($best_id);
		}

		$is_dup = ($best_sim >= $threshold);
		if ($is_dup && $best_id > 0) {
			$best_title = get_the_title($best_id);
		}

		$action = 'allow';
		if ($is_dup) {
			$action = ('block' === $mode) ? 'block' : 'warn';
			$this->logger->log(
				sprintf(
					'Pre-generation duplicate check: "%s" matches existing post #%d ("%s") with similarity %.2f%% (Action: %s)',
					$title,
					$best_id,
					$best_title,
					$best_sim * 100,
					$action
				),
				('block' === $mode) ? 'warning' : 'info'
			);
		}

		return array(
			'is_duplicate'    => $is_dup,
			'similarity'      => round($best_sim, 4),
			'matched_post_id' => $best_id,
			'matched_title'   => $best_title,
			'action'          => $action,
		);
	}

	/**
	 * Run a site-wide Content Cannibalization / Duplicate Post audit.
	 *
	 * @param float  $threshold   Minimum similarity threshold (default: 0.80).
	 * @param int    $limit       Max clusters to return.
	 * @param string $entity_type Entity filter ('all', 'posts', 'topics'). Default 'all'.
	 * @return array List of cannibalizing post pairs with similarity scores and URLs.
	 */
	public function get_cannibalization_audit_results($threshold = 0.80, $limit = 50, $entity_type = 'all') {
		$threshold   = (float) $threshold;
		$limit       = absint($limit);
		$entity_type = sanitize_key($entity_type);

		$pairs = $this->relationships_repo->get_top_duplicate_pairs($threshold, $limit, $entity_type);
		$results = array();

		foreach ($pairs as $pair) {
			$s_type = !empty($pair->source_post_type) ? $pair->source_post_type : 'post';
			$t_type = !empty($pair->target_post_type) ? $pair->target_post_type : 'post';

			$results[] = array(
				'source_id'        => (int) $pair->source_id,
				'source_title'     => $pair->source_title,
				'source_post_type' => $s_type,
				'source_url'       => $s_type === 'topic' ? admin_url('admin.php?page=aips-authors') : get_permalink((int) $pair->source_id),
				'source_edit_url'  => $s_type === 'topic' ? admin_url('admin.php?page=aips-authors') : get_edit_post_link((int) $pair->source_id, ''),
				'source_date'      => $pair->source_date,
				'target_id'        => (int) $pair->target_id,
				'target_title'     => $pair->target_title,
				'target_post_type' => $t_type,
				'target_url'       => $t_type === 'topic' ? admin_url('admin.php?page=aips-authors') : get_permalink((int) $pair->target_id),
				'target_edit_url'  => $t_type === 'topic' ? admin_url('admin.php?page=aips-authors') : get_edit_post_link((int) $pair->target_id, ''),
				'target_date'      => $pair->target_date,
				'similarity'       => round((float) $pair->similarity, 4),
				'similarity_pct'   => round(((float) $pair->similarity) * 100, 1),
				'audit_type'       => !empty($pair->audit_type) ? $pair->audit_type : 'post_duplicate',
			);
		}

		return $results;
	}

	/**
	 * Resolve a stored topic's title for duplicate metadata reporting.
	 *
	 * @param int      $topic_id  Topic ID.
	 * @param int|null $author_id Optional author ID for repository doubles that only implement get_by_author().
	 * @return string
	 */
	private function resolve_topic_title(int $topic_id, ?int $author_id = null): string {
		$repo = $this->topics_repo ?: new AIPS_Author_Topics_Repository();
		if (is_callable(array($repo, 'get_by_id'))) {
			$row = $repo->get_by_id($topic_id);
			return ($row && !empty($row->topic_title)) ? (string) $row->topic_title : '';
		}

		if (is_object($repo) && $author_id !== null && is_callable(array($repo, 'get_by_author'))) {
			foreach ((array) $repo->get_by_author($author_id) as $row) {
				if (isset($row->id) && (int) $row->id === $topic_id && !empty($row->topic_title)) {
					return (string) $row->topic_title;
				}
			}
		}

		return '';
	}
}

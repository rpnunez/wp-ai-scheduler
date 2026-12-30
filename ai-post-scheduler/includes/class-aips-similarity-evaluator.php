<?php
/**
 * Similarity Evaluator
 *
 * Centralized service for semantic similarity calculations, risk classification,
 * candidate vector matching, post duplicate risk evaluation, and author topic auto-approval.
 *
 * @package AI_Post_Scheduler
 * @since 3.7.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Similarity_Evaluator
 */
class AIPS_Similarity_Evaluator {

	/** Max uncached content-scan lookups per request while the link index is unbuilt. */
	const FALLBACK_SCAN_BUDGET = 5;

	/** @var int Content-scan lookups spent in this request. */
	private static $fallback_scans = 0;

	/** Reset the per-request fallback budget (tests). */
	public static function reset_fallback_budget(): void {
		self::$fallback_scans = 0;
	}

	/**
	 * @var AIPS_Config
	 */
	private $config;

	/**
	 * @var AIPS_Embeddings_Repository|null
	 */
	private $embeddings_repo;

	/**
	 * @var AIPS_Embeddings_Service|null
	 */
	private $embeddings_service;

	/**
	 * @var AIPS_Relationships_Repository|null
	 */
	private $relationships_repo;

	/**
	 * @var AIPS_AI_Service_Interface|null
	 */
	private $ai_service;

	/**
	 * @var AIPS_Deduplication_Service|null
	 */
	private $deduplication_service;

	/**
	 * @var AIPS_Logger_Interface|null
	 */
	private $logger;

	/**
	 * Metadata from the most recent cluster detection run.
	 *
	 * @var array{truncated: bool, total_candidates: int, analyzed_candidates: int, max_candidates: int}
	 */
	private array $last_cluster_meta = array(
		'truncated'           => false,
		'total_candidates'    => 0,
		'analyzed_candidates' => 0,
		'max_candidates'      => 0,
	);

	/**
	 * Posts whose inbound links the most recent orphan analysis could not count.
	 *
	 * @var int
	 */
	private int $last_unmeasured_links = 0;

	/**
	 * Default minimum similarity score for internal links suggestions.
	 *
	 * @var float
	 */
	const DEFAULT_INTERNAL_LINKS_THRESHOLD = 0.70;

	/**
	 * Default maximum number of suggestions per source entity.
	 *
	 * @var int
	 */
	const DEFAULT_MAX_SUGGESTIONS = 5;

	/**
	 * Default post duplicate risk threshold.
	 *
	 * @var float
	 */
	const DEFAULT_POST_THRESHOLD = 0.85;

	/**
	 * Default topic similarity threshold.
	 *
	 * @var float
	 */
	const DEFAULT_TOPIC_THRESHOLD = 0.80;

	/**
	 * Palette of distinct cluster colors for graph visualization.
	 *
	 * @var string[]
	 */
	private static $cluster_palette = array(
		'#2563eb', // Blue
		'#7c3aed', // Violet
		'#059669', // Emerald
		'#d97706', // Amber
		'#dc2626', // Red
		'#0891b2', // Cyan
		'#4f46e5', // Indigo
		'#db2777', // Pink
		'#65a30d', // Lime
		'#ea580c', // Orange
		'#9333ea', // Purple
		'#0d9488', // Teal
	);

	/**
	 * Constructor.
	 *
	 * @param AIPS_Config|null                $config                Config instance.
	 * @param AIPS_Embeddings_Repository|null $embeddings_repo       Embeddings repository.
	 * @param AIPS_Embeddings_Service|null    $embeddings_service    Embeddings service.
	 * @param AIPS_Relationships_Repository|null $relationships_repo Relationships repository.
	 * @param AIPS_AI_Service_Interface|null $ai_service             AI service.
	 * @param AIPS_Deduplication_Service|null $deduplication_service Deduplication service.
	 * @param AIPS_Logger_Interface|null      $logger                Logger instance.
	 */
	public function __construct(
		?AIPS_Config $config = null,
		?AIPS_Embeddings_Repository $embeddings_repo = null,
		?AIPS_Embeddings_Service $embeddings_service = null,
		?AIPS_Relationships_Repository $relationships_repo = null,
		?AIPS_AI_Service_Interface $ai_service = null,
		?AIPS_Deduplication_Service $deduplication_service = null,
		?AIPS_Logger_Interface $logger = null
	) {
		$container                   = class_exists('AIPS_Container') ? AIPS_Container::get_instance() : null;
		$this->config                = $config ?: ($container && $container->has(AIPS_Config::class) ? $container->make(AIPS_Config::class) : AIPS_Config::get_instance());
		$this->embeddings_repo       = $embeddings_repo;
		$this->embeddings_service    = $embeddings_service;
		$this->relationships_repo    = $relationships_repo;
		$this->ai_service            = $ai_service;
		$this->deduplication_service = $deduplication_service;
		$this->logger                = $logger;
	}

	/**
	 * Lazy getter for embeddings repository.
	 *
	 * @return AIPS_Embeddings_Repository
	 */
	public function get_embeddings_repository(): AIPS_Embeddings_Repository {
		if ($this->embeddings_repo === null) {
			$container = AIPS_Container::get_instance();
			$this->embeddings_repo = $container->has(AIPS_Embeddings_Repository::class)
				? $container->make(AIPS_Embeddings_Repository::class)
				: new AIPS_Embeddings_Repository();
		}
		return $this->embeddings_repo;
	}

	/**
	 * Lazy getter for embeddings service.
	 *
	 * @return AIPS_Embeddings_Service|null
	 */
	public function get_embeddings_service(): ?AIPS_Embeddings_Service {
		if ($this->embeddings_service === null) {
			$container = AIPS_Container::get_instance();
			$this->embeddings_service = $container->has(AIPS_Embeddings_Service::class)
				? $container->make(AIPS_Embeddings_Service::class)
				: null;
		}
		return $this->embeddings_service;
	}

	/**
	 * Lazy getter for relationships repository.
	 *
	 * @return AIPS_Relationships_Repository
	 */
	public function get_relationships_repository(): AIPS_Relationships_Repository {
		if ($this->relationships_repo === null) {
			$container = AIPS_Container::get_instance();
			$this->relationships_repo = $container->has(AIPS_Relationships_Repository::class)
				? $container->make(AIPS_Relationships_Repository::class)
				: new AIPS_Relationships_Repository();
		}
		return $this->relationships_repo;
	}

	/**
	 * Lazy getter for AI service.
	 *
	 * @return AIPS_AI_Service_Interface
	 */
	public function get_ai_service(): AIPS_AI_Service_Interface {
		if ($this->ai_service === null) {
			$container = AIPS_Container::get_instance();
			$this->ai_service = $container->has(AIPS_AI_Service_Interface::class)
				? $container->make(AIPS_AI_Service_Interface::class)
				: new AIPS_AI_Service();
		}
		return $this->ai_service;
	}

	/**
	 * Lazy getter for deduplication service.
	 *
	 * @return AIPS_Deduplication_Service
	 */
	public function get_deduplication_service(): AIPS_Deduplication_Service {
		if ($this->deduplication_service === null) {
			$container = AIPS_Container::get_instance();
			$this->deduplication_service = $container->has(AIPS_Deduplication_Service::class)
				? $container->make(AIPS_Deduplication_Service::class)
				: new AIPS_Deduplication_Service($this->config, $this->get_embeddings_repository(), $this->get_embeddings_service(), $this->get_relationships_repository(), $this);
		}
		return $this->deduplication_service;
	}

	/**
	 * Lazy getter for logger.
	 *
	 * @return AIPS_Logger_Interface
	 */
	public function get_logger(): AIPS_Logger_Interface {
		if ($this->logger === null) {
			$container = AIPS_Container::get_instance();
			$this->logger = $container->has(AIPS_Logger_Interface::class)
				? $container->make(AIPS_Logger_Interface::class)
				: new AIPS_Logger();
		}
		return $this->logger;
	}

	/**
	 * Get the configured or default threshold for a given context.
	 *
	 * @param string $context Context ('post', 'topic', 'internal_links', etc.).
	 * @return float Similarity threshold (0.0 to 1.0).
	 */
	public function get_default_threshold(string $context = 'post'): float {
		if ($context === 'topic') {
			$raw = $this->config->get_option('aips_topic_similarity_threshold', self::DEFAULT_TOPIC_THRESHOLD);
			return is_numeric($raw) ? (float) $raw : self::DEFAULT_TOPIC_THRESHOLD;
		}

		if ($context === 'internal_link' || $context === 'internal_links') {
			$raw = $this->config->get_option('aips_indexer_similarity_threshold', self::DEFAULT_INTERNAL_LINKS_THRESHOLD);
			return is_numeric($raw) ? (float) $raw : self::DEFAULT_INTERNAL_LINKS_THRESHOLD;
		}

		$raw = $this->config->get_option('aips_deduplication_threshold', self::DEFAULT_POST_THRESHOLD);
		return is_numeric($raw) ? (float) $raw : self::DEFAULT_POST_THRESHOLD;
	}

	/**
	 * Get the default maximum suggestions limit.
	 *
	 * @return int
	 */
	public function get_default_max_suggestions(): int {
		return self::DEFAULT_MAX_SUGGESTIONS;
	}

	/**
	 * Normalize a raw similarity score and return a standardized evaluation payload.
	 *
	 * Risk tiers:
	 * - critical: score >= 0.90
	 * - high:     score >= 0.80
	 * - medium:   score >= 0.65
	 * - low:      score >= 0.50
	 * - clean:    score < 0.50
	 *
	 * @param float  $score   Cosine similarity score (0.0 to 1.0).
	 * @param string $context Evaluation context ('post', 'topic', 'author', 'internal_links').
	 * @return array{
	 *     score: float,
	 *     percentage: int,
	 *     risk_tier: string,
	 *     risk_level: string,
	 *     risk_label: string,
	 *     badge_class: string,
	 *     topic_badge_class: string,
	 *     is_duplicate: bool,
	 *     threshold: float
	 * } Standardized evaluation DTO.
	 */
	public function evaluate_similarity(float $score, string $context = 'post'): array {
		$score     = max(0.0, min(1.0, (float) $score));
		$pct       = (int) round($score * 100);
		$threshold = $this->get_default_threshold($context);

		if ($score >= 0.90) {
			$tier        = 'critical';
			$label       = __('Critical Risk', 'ai-post-scheduler');
			$badge_class = 'aips-risk-critical';
		} elseif ($score >= 0.80) {
			$tier        = 'high';
			$label       = __('High Risk', 'ai-post-scheduler');
			$badge_class = 'aips-risk-high';
		} elseif ($score >= 0.65) {
			$tier        = 'medium';
			$label       = __('Moderate Risk', 'ai-post-scheduler');
			$badge_class = 'aips-risk-medium';
		} elseif ($score >= 0.50) {
			$tier        = 'low';
			$label       = __('Low Risk', 'ai-post-scheduler');
			$badge_class = 'aips-risk-low';
		} else {
			$tier        = 'clean';
			$label       = __('Clean', 'ai-post-scheduler');
			$badge_class = 'aips-risk-clean';
		}

		// Topic-specific inline badge CSS
		if ($pct > 75) {
			$topic_badge_class = 'aips-topic-similarity-high';
		} elseif ($pct > 50) {
			$topic_badge_class = 'aips-topic-similarity-medium';
		} else {
			$topic_badge_class = 'aips-topic-similarity-low';
		}

		return array(
			'score'             => $score,
			'percentage'        => $pct,
			'risk_tier'         => $tier,
			'risk_level'        => $tier,
			'risk_label'        => $label,
			'badge_class'       => $badge_class,
			'topic_badge_class' => $topic_badge_class,
			'is_duplicate'      => ($score >= $threshold),
			'threshold'         => $threshold,
		);
	}

	/**
	 * Compute cosine similarity between two vector arrays.
	 *
	 * Mathematical Foundation:
	 * Given two vectors A and B of equal dimension n:
	 *   Cosine Similarity = (A · B) / (||A|| * ||B||)
	 *                     = (Σ A_i * B_i) / (sqrt(Σ A_i^2) * sqrt(Σ B_i^2))
	 *
	 * Algorithm Steps:
	 * 1. Validate that both vectors have non-zero and matching dimensions.
	 * 2. In a single linear scan (O(n)), calculate the dot product and the
	 *    sum of squares (norms) for both vectors to maximize cache locality.
	 * 3. Multiply the square roots of the vector norms to compute the denominator.
	 * 4. Apply an epsilon check ($divisor < 1e-9) to prevent division-by-zero
	 *    or extreme distortion for zero-magnitude vectors.
	 * 5. Clamp the final quotient to [0.0, 1.0] to eliminate floating-point
	 *    precision artifacts (e.g., 1.0000000000000002).
	 *
	 * @param array $vec_a First vector (float[]).
	 * @param array $vec_b Second vector (float[]).
	 * @return float Cosine similarity score clamped between 0.0 and 1.0.
	 */
	public function cosine_similarity(array $vec_a, array $vec_b): float {
		$count_a = count($vec_a);
		$count_b = count($vec_b);

		// Step 1: Dimension validation guard
		if ($count_a === 0 || $count_a !== $count_b) {
			return 0.0;
		}

		$dot_product = 0.0;
		$norm_a      = 0.0;
		$norm_b      = 0.0;

		// Step 2: Accumulate dot product and L2 norms in a single linear pass
		for ($i = 0; $i < $count_a; $i++) {
			$val_a        = (float) $vec_a[$i];
			$val_b        = (float) $vec_b[$i];
			$dot_product += $val_a * $val_b;
			$norm_a      += $val_a * $val_a;
			$norm_b      += $val_b * $val_b;
		}

		// Step 3: Compute Euclidean norm product divisor
		$divisor = sqrt($norm_a) * sqrt($norm_b);

		// Step 4: Division-by-zero epsilon guard
		if ($divisor < 1e-9) {
			return 0.0;
		}

		// Step 5: Normalize and clamp within unit range [0.0, 1.0]
		$sim = $dot_product / $divisor;
		return (float) max(0.0, min(1.0, $sim));
	}

	/**
	 * Find top matching candidates for a source vector.
	 *
	 * Centralizes candidate vector extraction, on-the-fly binary/JSON decoding,
	 * pairwise cosine similarity calculation, threshold filtering, risk classification,
	 * and top-N ranking. Eliminates duplicate comparison loops across Deduplication,
	 * Content Indexer, Related Posts, and Topic Expansion services.
	 *
	 * Algorithm Steps:
	 * ----------------
	 * 1. Early Return: Validate non-empty source vector and candidates.
	 * 2. Polymorphic Candidate Unpacking:
	 *    Candidates may arrive as stdClass database rows (e.g. from $wpdb queries)
	 *    or associative arrays. Keys may vary (e.g., `object_id` vs `id`,
	 *    `topic_title` vs `title`). This loop normalizes them into unified local variables.
	 * 3. Lazy Vector Decoding:
	 *    If the candidate's embedding is still a packed binary MEDIUMBLOB or JSON
	 *    string, it is passed to AIPS_Embeddings_Repository::decode_embedding()
	 *    which leverages 3-tier caching (memory -> object cache -> transient).
	 * 4. Dimensionality Consistency Guard:
	 *    Verifies that candidate vector length matches the source vector length.
	 *    Mismatched vectors (e.g. from different AI models) are skipped safely.
	 * 5. Cosine Similarity & Threshold Gate:
	 *    Calculates exact mathematical cosine similarity. Candidates failing
	 *    $min_threshold are immediately filtered out.
	 * 6. Standardized Evaluation DTO:
	 *    Attaches risk labels, badge classes, and percentage conversions via evaluate_similarity().
	 * 7. Descending Rank & Limit Slicing:
	 *    Sorts all qualifying matches descending by similarity and returns the top $limit items.
	 *
	 * @param array  $source_vector Source vector array (float[]).
	 * @param array  $candidates    List of candidate records or arrays containing embeddings.
	 * @param float  $min_threshold Minimum similarity threshold to include (0.0 to 1.0).
	 * @param int    $limit         Maximum number of top matches to return.
	 * @param string $context       Context for evaluation ('post', 'topic').
	 * @return array<int, array<string, mixed>> Sorted list of matches with IDs, titles, scores, and evaluation DTOs.
	 */
	public function find_top_matches(
		array $source_vector,
		array $candidates,
		float $min_threshold = 0.0,
		int $limit = 5,
		string $context = 'post'
	): array {
		// Step 1: Input sanity check
		if (empty($source_vector) || empty($candidates)) {
			return array();
		}

		$dimensions = count($source_vector);
		$matches    = array();

		// Step 2-5: Iterate, unpack, decode, and score candidates
		foreach ($candidates as $cand) {
			$cand_vec = array();
			$cand_id  = 0;
			$title    = '';
			$type     = $context;

			// Step 2: Polymorphic unpacking for objects vs arrays
			if (is_object($cand)) {
				$cand_id = isset($cand->object_id) ? (int) $cand->object_id : (isset($cand->id) ? (int) $cand->id : 0);
				$type    = isset($cand->object_type) ? (string) $cand->object_type : $context;
				$title   = isset($cand->title) ? (string) $cand->title : (isset($cand->topic_title) ? (string) $cand->topic_title : '');

				// Step 3: Lazy decoding via repository cache
				if (isset($cand->embedding)) {
					$emb_repo = $this->get_embeddings_repository();
					$cand_vec = is_array($cand->embedding)
						? $cand->embedding
						: ($emb_repo ? $emb_repo->decode_embedding($cand->embedding, $type, $cand_id, isset($cand->content_hash) ? $cand->content_hash : '') : array());
				}
			} elseif (is_array($cand)) {
				$cand_id = isset($cand['object_id']) ? (int) $cand['object_id'] : (isset($cand['id']) ? (int) $cand['id'] : 0);
				$type    = isset($cand['object_type']) ? (string) $cand['object_type'] : (isset($cand['type']) ? (string) $cand['type'] : $context);
				$title   = isset($cand['title']) ? (string) $cand['title'] : (isset($cand['topic_title']) ? (string) $cand['topic_title'] : '');

				// Step 3: Lazy decoding via repository cache
				if (isset($cand['embedding'])) {
					$emb_repo = $this->get_embeddings_repository();
					$cand_vec = is_array($cand['embedding'])
						? $cand['embedding']
						: ($emb_repo ? $emb_repo->decode_embedding($cand['embedding'], $type, $cand_id, isset($cand['content_hash']) ? $cand['content_hash'] : '') : array());
				}
			}

			// Step 4: Dimension consistency guard
			if (empty($cand_vec) || count($cand_vec) !== $dimensions) {
				continue;
			}

			// Step 5: Cosine similarity calculation & threshold filter
			$sim = $this->cosine_similarity($source_vector, $cand_vec);
			if ($sim >= $min_threshold) {
				// Step 6: Attach standardized evaluation metadata
				$eval = $this->evaluate_similarity($sim, $context);
				$matches[] = array(
					'id'         => $cand_id,
					'type'       => $type,
					'title'      => $title,
					'similarity' => $sim,
					'score'      => $sim,
					'evaluation' => $eval,
					'candidate'  => $cand,
				);
			}
		}

		// Step 7: Sort descending by similarity score
		usort($matches, function ($a, $b) {
			return $b['similarity'] <=> $a['similarity'];
		});

		// Step 8: Return top N results
		return array_slice($matches, 0, max(1, $limit));
	}

	/**
	 * Measure a topic's relevance against the author baseline vector.
	 *
	 * Reuses $candidate_vec when supplied (e.g. computed during deduplication);
	 * otherwise embeds the title and returns the generated vector via $candidate_vec.
	 *
	 * @param string     $topic_title         Topic title.
	 * @param array|null $author_baseline_vec Composite author baseline vector.
	 * @param array|null $candidate_vec       Precomputed candidate vector (by reference).
	 * @return float|null Cosine similarity, or null when it cannot be measured.
	 */
	protected function measure_topic_relevance(string $topic_title, ?array $author_baseline_vec, ?array &$candidate_vec = null): ?float {
		if (empty($author_baseline_vec)) {
			return null;
		}

		if (empty($candidate_vec)) {
			$embeddings_svc = $this->get_embeddings_service();
			if ('' === $topic_title || !$embeddings_svc || !$embeddings_svc->is_enabled()) {
				return null;
			}
			$generated = $embeddings_svc->generate_embedding($topic_title);
			if (is_wp_error($generated) || !is_array($generated)) {
				return null;
			}
			$candidate_vec = $generated;
		}

		if (count($candidate_vec) !== count($author_baseline_vec)) {
			return null;
		}

		return $this->cosine_similarity($candidate_vec, $author_baseline_vec);
	}

	/**
	 * Evaluate author topic auto-approval rules and return the decision and metadata.
	 *
	 * Decouples auto-approval logic from AIPS_Author_Topics_Generator and centralizes
	 * quality score thresholds, dual-boundary semantic gating, and fallback resolution.
	 *
	 * Decision Policies:
	 * ------------------
	 * 1. 'all':
	 *    Unconditionally approves all topics generated for this author.
	 * 2. 'score':
	 *    Evaluates the topic's LLM-assigned quality score against the author's
	 *    `min_score` policy threshold (default 70).
	 * 3. 'similarity' / 'embeddings':
	 *    Applies Dual-Boundary Semantic Gating using vector embeddings:
	 *    a) Upper Boundary (Cannibalization Guard):
	 *       If duplicate similarity to published posts or existing topics meets or
	 *       exceeds `max_similarity` (default 0.85 / 85%), the topic
	 *       is marked as an auto-rejected duplicate.
	 *    b) Lower Boundary (Niche Relevance Floor):
	 *       If cosine similarity against the author's composite persona baseline
	 *       vector falls below `min_relevance` (default 0.65 / 65%),
	 *       the topic fails to qualify due to off-topic drifting.
	 *    c) Acceptance Corridor:
	 *       Topics falling inside the corridor (relevance >= min AND duplicate < 85%)
	 *       are automatically approved.
	 * 4. Fallback Routing:
	 *    When a topic does not qualify:
	 *    - 'pending': Topic is held in pending review for human editorial sign-off.
	 *    - 'rejected': Topic is rejected immediately.
	 *    - 'smart_split': Cannibalization duplicates are rejected immediately to keep
	 *      the queue clean, while borderline low-relevance topics stay in 'pending'.
	 *
	 * @param array      $topic               Topic data array.
	 * @param object     $author              Author configuration object.
	 * @param array|null $author_baseline_vec Optional composite author baseline vector.
	 * @param array|null $policy              Optional resolved policy from
	 *                                        AIPS_Author_Topic_Approval_Policy::resolve(); resolved from
	 *                                        $author when null.
	 * @return array{
	 *     qualifies: bool,
	 *     decision: string,
	 *     reason: string,
	 *     note: string,
	 *     is_dup_rejection: bool,
	 *     meta: array<string, mixed>
	 * } Evaluation result.
	 */
	public function evaluate_author_topic_auto_approval(array $topic, object $author, ?array $author_baseline_vec = null, ?array $policy = null): array {
		// Step 1: Decode existing topic metadata
		$meta = isset($topic['metadata']) && is_string($topic['metadata'])
			? json_decode($topic['metadata'], true)
			: (isset($topic['metadata']) && is_array($topic['metadata']) ? $topic['metadata'] : array());
		if (!is_array($meta)) {
			$meta = array();
		}

		// Step 2: Use the supplied policy, or resolve the effective one (author
		// columns, or global options for 'inherit') so every caller agrees.
		if ($policy === null) {
			$policy = AIPS_Author_Topic_Approval_Policy::resolve($author);
		}
		$mode           = AIPS_Author_Topic_Approval_Policy::normalize_mode(isset($policy['mode']) ? $policy['mode'] : 'manual');
		$min_score      = isset($policy['min_score']) ? (int) $policy['min_score'] : AIPS_Author_Topic_Approval_Policy::DEFAULT_MIN_SCORE;
		$min_relevance  = isset($policy['min_relevance']) ? (float) $policy['min_relevance'] : AIPS_Author_Topic_Approval_Policy::DEFAULT_MIN_RELEVANCE / 100;
		$max_similarity = isset($policy['max_similarity']) ? (float) $policy['max_similarity'] : AIPS_Author_Topic_Approval_Policy::DEFAULT_MAX_SIMILARITY;
		$fallback       = AIPS_Author_Topic_Approval_Policy::normalize_fallback(isset($policy['fallback']) ? $policy['fallback'] : 'pending');
		$source         = isset($policy['source']) ? (string) $policy['source'] : 'author';

		$qualifies        = false;
		$is_dup_rejection = false;
		$reason           = '';
		$note             = '';

		// Step 3: Evaluate approval based on configured policy mode
		switch ($mode) {
			case 'all':
				$qualifies = true;
				$reason    = 'auto_approve_all';
				$note      = __('Auto-approved: Policy is set to auto-approve all topics.', 'ai-post-scheduler');
				break;

			case 'score':
				$score = isset($topic['score']) ? (int) $topic['score'] : 50;
				if ($score >= $min_score) {
					$qualifies = true;
					$reason    = 'quality_score_threshold_met';
					$note      = sprintf(
						/* translators: 1: topic quality score, 2: minimum required score */
						__('Auto-approved: Quality score %1$d met or exceeded minimum threshold of %2$d.', 'ai-post-scheduler'),
						$score,
						$min_score
					);
				} else {
					$qualifies = false;
					$reason    = 'quality_score_below_threshold';
					$note      = sprintf(
						/* translators: 1: topic quality score, 2: minimum required score */
						__('Did not qualify: Quality score %1$d is below minimum threshold of %2$d.', 'ai-post-scheduler'),
						$score,
						$min_score
					);
				}
				$meta['auto_approval_score']     = $score;
				$meta['auto_approval_min_score'] = $min_score;
				break;

			case 'similarity':
			case 'embeddings':
				$dup_sim = isset($meta['duplicate_similarity'])
					? (float) $meta['duplicate_similarity']
					: (!empty($meta['potential_duplicate']) ? 1.0 : 0.0);

				$topic_title = isset($topic['topic_title']) ? (string) $topic['topic_title'] : '';
				// null when relevance cannot be measured (embeddings disabled, no
				// baseline vector, or the embedding call failed).
				// Reuse a candidate vector already computed by deduplication when present.
				$candidate_vec = null;
				if (!empty($topic['embedding']) && is_array($topic['embedding'])) {
					$candidate_vec = $topic['embedding'];
				} elseif (!empty($meta['embedding']) && is_array($meta['embedding'])) {
					$candidate_vec = $meta['embedding'];
				}
				$rel_sim = $this->measure_topic_relevance($topic_title, $author_baseline_vec, $candidate_vec);
				// The candidate vector is used for scoring only; it is intentionally
				// not stored in $meta (persisted to aips_author_topics.metadata) —
				// a ~50 KB/row float array whose canonical copy lives in
				// aips_embeddings. See AIPS_Deduplication_Service.
				unset($meta['embedding']);

				$meta['auto_approval_relevance']      = null === $rel_sim ? null : round($rel_sim, 4);
				$meta['auto_approval_duplicate_sim']  = round($dup_sim, 4);
				$meta['auto_approval_min_relevance']  = round($min_relevance, 4);
				$meta['auto_approval_max_similarity'] = round($max_similarity, 4);

				// Step 3c: Dual-boundary semantic evaluation
				if ($dup_sim >= $max_similarity) {
					// Upper boundary breached: Cannibalization duplicate
					$qualifies        = false;
					$is_dup_rejection = true;
					$reason           = 'rejected_duplicate_cannibalization';
					$note             = sprintf(
						/* translators: 1: duplicate percentage, 2: max threshold percentage */
						__('Auto-rejected: Duplicate similarity %.1f%% met or exceeded maximum threshold of %.1f%%.', 'ai-post-scheduler'),
						$dup_sim * 100,
						$max_similarity * 100
					);
				} elseif (null === $rel_sim) {
					// Never auto-approve a topic whose niche relevance was not measured.
					$qualifies        = false;
					$is_dup_rejection = false;
					$reason           = 'relevance_unavailable';
					$note             = __('Did not qualify: Niche relevance could not be measured (embeddings unavailable).', 'ai-post-scheduler');
				} elseif ($rel_sim < $min_relevance) {
					// Lower boundary breached: Off-niche drift
					$qualifies        = false;
					$is_dup_rejection = false;
					$reason           = 'low_niche_relevance';
					$note             = sprintf(
						/* translators: 1: niche relevance percentage, 2: min required percentage */
						__('Did not qualify: Niche relevance %.1f%% is below minimum required %.1f%%.', 'ai-post-scheduler'),
						$rel_sim * 100,
						$min_relevance * 100
					);
				} else {
					// Inside the quality corridor: Auto-approved
					$qualifies = true;
					$reason    = 'semantic_dual_gate_passed';
					$note      = sprintf(
						/* translators: 1: niche relevance percentage, 2: duplicate similarity percentage */
						__('Auto-approved: Passed semantic gate (Relevance: %.1f%%, Duplicate: %.1f%%).', 'ai-post-scheduler'),
						$rel_sim * 100,
						$dup_sim * 100
					);
				}
				break;

			default:
				$qualifies = false;
				$reason    = 'manual_review_required';
				$note      = __('Held for review: Author auto-approval mode is set to manual.', 'ai-post-scheduler');
				break;
		}

		// Step 4: Resolve final decision and apply fallback routing
		if ($qualifies) {
			$decision                     = 'approved';
			$meta['auto_approved']        = true;
			$meta['auto_approval_rule']   = $mode;
			$meta['auto_approval_source'] = $source;
			$meta['auto_approval_reason'] = $reason;
			$meta['auto_approval_note']   = $note;
		} else {
			// An embeddings outage is not a verdict on the topic: when relevance could
			// not be measured the topic stays pending (and is re-checked later), even
			// when the fallback would otherwise reject it.
			$should_reject = ('relevance_unavailable' !== $reason)
				&& (($fallback === 'rejected') || ($fallback === 'smart_split' && $is_dup_rejection));
			$decision      = $should_reject ? 'rejected' : 'pending';

			$meta['auto_approved']        = false;
			$meta['auto_approval_rule']   = $mode;
			$meta['auto_approval_source'] = $source;
			$meta['auto_approval_reason'] = $reason;
			$meta['auto_approval_note']   = $note;
		}

		return array(
			'qualifies'        => $qualifies,
			'decision'         => $decision,
			'reason'           => $reason,
			'note'             => $note,
			'is_dup_rejection' => $is_dup_rejection,
			'meta'             => $meta,
		);
	}

	/**
	 * Evaluate post duplicate risk and return top duplicates with formatted evaluation DTOs.
	 *
	 * Algorithm Steps:
	 * 1. Verify post ID exists and post object is valid.
	 * 2. Check if post has a stored vector in `aips_embeddings`.
	 *    If unindexed, return 'unindexed' risk status with appropriate badge styling.
	 * 3. Retrieve precomputed top duplicate relationships from `aips_relationships`.
	 * 4. Scan candidate duplicate pairs, discard deleted target posts, and track
	 *    the maximum pairwise cosine similarity.
	 * 5. Format each duplicate match with URL, edit link, similarity percentage,
	 *    and risk tier styling.
	 * 6. Construct overall post evaluation summary for the WP Posts list table column
	 *    and the block/Classic editor sidebars.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return array<string, mixed> Evaluated post duplicate risk summary.
	 */
	public function evaluate_post_duplicate_risk(int $post_id): array {
		$post = get_post($post_id);
		if (!$post) {
			return array(
				'post_id'            => $post_id,
				'max_similarity'     => 0.0,
				'max_similarity_pct' => 0,
				'overall_risk'       => 'clean',
				'overall_label'      => __('Clean', 'ai-post-scheduler'),
				'badge_class'        => 'aips-risk-clean',
				'top_duplicates'     => array(),
			);
		}

		$raw_duplicates  = array();
		$embeddings_repo = $this->get_embeddings_repository();
		if ($embeddings_repo) {
			$emb = $embeddings_repo->get_by_post_id($post_id);
			if (!$emb) {
				return array(
					'post_id'            => $post_id,
					'max_similarity'     => 0.0,
					'max_similarity_pct' => 0,
					'overall_risk'       => 'unindexed',
					'overall_label'      => __('Unindexed', 'ai-post-scheduler'),
					'badge_class'        => 'aips-risk-unindexed',
					'top_duplicates'     => array(),
				);
			}

			$relationships_repo = $this->get_relationships_repository();
			if ($relationships_repo) {
				$raw_duplicates = $relationships_repo->get_top_duplicates($post_id, 5);
			}
		}

		$top_duplicates = array();
		$max_similarity = 0.0;

		foreach ($raw_duplicates as $d) {
			$m_id = (int) $d->matched_id;
			if (!get_post($m_id)) {
				continue;
			}

			$sim = (float) $d->similarity;
			if ($sim > $max_similarity) {
				$max_similarity = $sim;
			}

			$eval = $this->evaluate_similarity($sim, 'post');

			$top_duplicates[] = array(
				'post_id'        => $m_id,
				'title'          => get_the_title($m_id),
				'url'            => get_permalink($m_id),
				'edit_url'       => get_edit_post_link($m_id, ''),
				'post_date'      => get_the_date('', $m_id),
				'similarity'     => $sim,
				'similarity_pct' => $eval['percentage'],
				'risk_level'     => $eval['risk_tier'],
				'risk_label'     => $eval['risk_label'],
				'badge_class'    => $eval['badge_class'],
			);
		}

		$overall_eval = $this->evaluate_similarity($max_similarity, 'post');

		return array(
			'post_id'            => $post_id,
			'title'              => get_the_title($post_id),
			'post_type'          => $post->post_type,
			'post_date'          => get_the_date('', $post_id),
			'max_similarity'     => $max_similarity,
			'max_similarity_pct' => $overall_eval['percentage'],
			'overall_risk'       => $overall_eval['risk_tier'],
			'overall_label'      => $overall_eval['risk_label'],
			'badge_class'        => $overall_eval['badge_class'],
			'top_duplicates'     => $top_duplicates,
		);
	}


	/**
	 * Find similar topics to a given topic.
	 *
	 * @param int         $topic_id        The topic ID to find similar topics for.
	 * @param int         $author_id       Author ID to limit search to.
	 * @param int         $limit           Maximum number of similar topics to return.
	 * @param string|null $status          Optional. Filter by status (pending, approved, rejected).
	 * @param bool        $compute_missing Optional. Opt-in to synchronously compute missing embeddings. Default false.
	 * @return array Array of similar topics with similarity scores.
	 */
	public function find_similar_topics(int $topic_id, int $author_id, int $limit = 5, ?string $status = null, bool $compute_missing = false): array {
		$emb_svc = $this->get_embeddings_service();
		if (!$emb_svc) {
			return array();
		}

		$target_embedding = $emb_svc->get_topic_embedding($topic_id);

		if (!$target_embedding) {
			if (!$emb_svc->is_enabled()) {
				return array();
			}

			if ($compute_missing) {
				$res = $emb_svc->compute_topic_embedding($topic_id);
				if (is_wp_error($res)) {
					return array();
				}
				$target_embedding = $emb_svc->get_topic_embedding($topic_id);
			} else {
				$this->enqueue_missing_topic_embeddings($author_id);
				return array();
			}
		}

		if (!$target_embedding) {
			return array();
		}

		$topics_repo = new AIPS_Author_Topics_Repository();
		$all_topics  = $topics_repo->get_by_author($author_id, $status);

		$candidate_topics = array();
		$candidate_ids    = array();
		foreach ($all_topics as $candidate_topic) {
			$cid = (int) $candidate_topic->id;
			if ($cid === $topic_id) {
				continue;
			}
			$candidate_topics[$cid] = $candidate_topic;
			$candidate_ids[]        = $cid;
		}

		if (empty($candidate_ids)) {
			return array();
		}

		$embeddings  = $emb_svc->get_topic_embeddings($candidate_ids);
		$has_missing = count($embeddings) < count($candidate_ids);

		if ($has_missing) {
			if ($compute_missing && $emb_svc->is_enabled()) {
				foreach ($candidate_ids as $cid) {
					if (!isset($embeddings[$cid])) {
						$res = $emb_svc->compute_topic_embedding($cid);
						if (!is_wp_error($res)) {
							$emb = $emb_svc->get_topic_embedding($cid);
							if ($emb) {
								$embeddings[$cid] = $emb;
							}
						}
					}
				}
			} elseif ($emb_svc->is_enabled()) {
				$this->enqueue_missing_topic_embeddings($author_id);
			}
		}

		$candidates = array();
		foreach ($candidate_topics as $cid => $candidate_topic) {
			if (isset($embeddings[$cid])) {
				$candidates[] = array(
					'id'        => $cid,
					'embedding' => $embeddings[$cid],
					'data'      => array(
						'topic_title' => $candidate_topic->topic_title,
						'status'      => $candidate_topic->status,
					),
				);
			}
		}

		$raw_threshold = $this->config->get_option('aips_topic_similarity_threshold', 0.80);
		$threshold     = is_numeric($raw_threshold) ? min(1.0, max(0.1, (float) $raw_threshold)) : 0.80;
		$matches       = $this->find_top_matches($target_embedding, $candidates, $threshold, $limit, 'topic');

		return array_map(function($m) {
			return array(
				'id'         => $m['id'],
				'similarity' => $m['similarity'],
				'data'       => isset($m['candidate']['data']) ? $m['candidate']['data'] : array(),
				'evaluation' => $m['evaluation'],
			);
		}, $matches);
	}

	/**
	 * Suggest related topics for an author based on approved topics.
	 *
	 * @param int  $author_id       Author ID.
	 * @param int  $limit           Number of suggestions to return.
	 * @param bool $compute_missing Optional. Opt-in to synchronously compute missing embeddings. Default false.
	 * @return array Array of suggested topics with scores.
	 */
	public function suggest_related_topics(int $author_id, int $limit = 10, bool $compute_missing = false): array {
		$topics_repo     = new AIPS_Author_Topics_Repository();
		$approved_topics = $topics_repo->get_by_author($author_id, 'approved');
		$pending_topics  = $topics_repo->get_by_author($author_id, 'pending');

		if (empty($approved_topics) || empty($pending_topics)) {
			return array();
		}

		$emb_svc = $this->get_embeddings_service();
		if (!$emb_svc) {
			return array();
		}

		$approved_ids = array_map(function($t) { return (int) $t->id; }, $approved_topics);
		$pending_ids  = array_map(function($t) { return (int) $t->id; }, $pending_topics);

		$approved_embeddings = $emb_svc->get_topic_embeddings($approved_ids);
		$pending_embeddings  = $emb_svc->get_topic_embeddings($pending_ids);

		$missing_approved = count($approved_embeddings) < count($approved_ids);
		$missing_pending  = count($pending_embeddings) < count($pending_ids);

		if (($missing_approved || $missing_pending) && $emb_svc->is_enabled()) {
			if ($compute_missing) {
				foreach ($pending_ids as $pid) {
					if (!isset($pending_embeddings[$pid])) {
						$res = $emb_svc->compute_topic_embedding($pid);
						if (!is_wp_error($res)) {
							$emb = $emb_svc->get_topic_embedding($pid);
							if ($emb) {
								$pending_embeddings[$pid] = $emb;
							}
						}
					}
				}
				foreach ($approved_ids as $aid) {
					if (!isset($approved_embeddings[$aid])) {
						$res = $emb_svc->compute_topic_embedding($aid);
						if (!is_wp_error($res)) {
							$emb = $emb_svc->get_topic_embedding($aid);
							if ($emb) {
								$approved_embeddings[$aid] = $emb;
							}
						}
					}
				}
			} else {
				$this->enqueue_missing_topic_embeddings($author_id);
			}
		}

		$suggestions = array();

		foreach ($pending_topics as $pending_topic) {
			$pid = (int) $pending_topic->id;
			if (!isset($pending_embeddings[$pid])) {
				continue;
			}
			$pending_embedding = $pending_embeddings[$pid];

			$max_similarity = 0.0;
			foreach ($approved_embeddings as $approved_embedding) {
				$sim = $this->cosine_similarity($pending_embedding, $approved_embedding);
				if ($sim > $max_similarity) {
					$max_similarity = $sim;
				}
			}

			if ($max_similarity > 0) {
				$eval          = $this->evaluate_similarity($max_similarity, 'topic');
				$suggestions[] = array(
					'topic_id'         => $pid,
					'topic_title'      => $pending_topic->topic_title,
					'similarity_score' => $max_similarity,
					'similarity_pct'   => $eval['percentage'],
					'percentage'       => $eval['percentage'],
					'risk_tier'        => $eval['risk_tier'],
					'risk_label'       => $eval['risk_label'],
					'badge_class'      => $eval['topic_badge_class'],
					'is_duplicate'     => $eval['is_duplicate'],
				);
			}
		}

		usort($suggestions, function($a, $b) {
			return $b['similarity_score'] <=> $a['similarity_score'];
		});

		return array_slice($suggestions, 0, $limit);
	}

	/**
	 * Calculate the maximum similarity score for a pending topic embedding against approved topics.
	 *
	 * Batches vector embedding retrieval for approved topics, avoiding N+1 queries.
	 * Does not make external AI API calls unless compute_missing is explicitly enabled.
	 *
	 * @param array                        $pending_embedding Vector array for the pending topic.
	 * @param array<int, object>           $approved_topics   Array of approved topic database objects.
	 * @param AIPS_Embeddings_Service|null $emb_svc           Optional embeddings service instance.
	 * @param bool                         $compute_missing   Optional. Opt-in to synchronously compute missing embeddings. Default false.
	 * @param int                          $author_id         Optional author ID for background enqueuing.
	 * @return float The highest cosine similarity score found (0.0 to 1.0).
	 */
	public function calculate_max_similarity_for_topic(array $pending_embedding, array $approved_topics, ?AIPS_Embeddings_Service $emb_svc = null, bool $compute_missing = false, int $author_id = 0): float {
		$emb_svc        = $emb_svc ?: $this->get_embeddings_service();
		$max_similarity = 0.0;

		if (empty($approved_topics) || !$emb_svc) {
			return 0.0;
		}

		$approved_ids = array_map(function($t) { return (int) $t->id; }, $approved_topics);
		$embeddings   = $emb_svc->get_topic_embeddings($approved_ids);

		$has_missing = count($embeddings) < count($approved_ids);
		if ($has_missing && $emb_svc->is_enabled()) {
			if ($compute_missing) {
				foreach ($approved_ids as $aid) {
					if (!isset($embeddings[$aid])) {
						$res = $emb_svc->compute_topic_embedding($aid);
						if (!is_wp_error($res)) {
							$emb = $emb_svc->get_topic_embedding($aid);
							if ($emb) {
								$embeddings[$aid] = $emb;
							}
						}
					}
				}
			} elseif ($author_id > 0) {
				$this->enqueue_missing_topic_embeddings($author_id);
			}
		}

		foreach ($embeddings as $approved_embedding) {
			$sim = $this->cosine_similarity($pending_embedding, $approved_embedding);
			if ($sim > $max_similarity) {
				$max_similarity = $sim;
			}
		}

		return (float) $max_similarity;
	}

	/**
	 * Get expanded context from approved topics for prompt enhancement.
	 *
	 * @param int $author_id     Author ID.
	 * @param int $topic_id      Current topic ID.
	 * @param int $context_limit Number of similar approved topics to include.
	 * @return string Enhanced context string for prompts.
	 */
	public function get_expanded_context(int $author_id, int $topic_id, int $context_limit = 5): string {
		$similar_topics = $this->find_similar_topics($topic_id, $author_id, $context_limit, 'approved');

		if (empty($similar_topics)) {
			return '';
		}

		$context_parts = array();
		foreach ($similar_topics as $similar) {
			if (!empty($similar['data']['topic_title'])) {
				$context_parts[] = $similar['data']['topic_title'];
			}
		}

		if (empty($context_parts)) {
			return '';
		}

		return "Related approved topics:\n- " . implode("\n- ", $context_parts);
	}

	/**
	 * Process a batch of approved topics for embeddings generation.
	 *
	 * Uses ID-based pagination to avoid slow OFFSET queries.
	 *
	 * @param int $author_id         Author ID.
	 * @param int $batch_size        Number of topics to process in this batch. Default 20.
	 * @param int $last_processed_id Last processed topic ID for pagination. Default 0.
	 * @return array Array with keys: success, failed, skipped, last_processed_id, done, processed_count.
	 */
	public function process_approved_embeddings_batch(int $author_id, int $batch_size = 20, int $last_processed_id = 0): array {
		$batch_size  = max(1, min(100, $batch_size));
		$topics_repo = new AIPS_Author_Topics_Repository();
		$emb_svc     = $this->get_embeddings_service();

		$history_service = AIPS_Container::get_instance()->has(AIPS_History_Service_Interface::class)
			? AIPS_Container::get_instance()->make(AIPS_History_Service_Interface::class)
			: new AIPS_History_Service();

		$history = $history_service->find_incomplete('author_embeddings', array('author_id' => $author_id))
			?: $history_service->create('author_embeddings', array('author_id' => $author_id, 'creation_method' => 'author_embeddings'));

		$topics = $topics_repo->get_approved_for_generation($author_id, $batch_size, $last_processed_id, false);

		$stats = array(
			'success'           => 0,
			'failed'            => 0,
			'skipped'           => 0,
			'last_processed_id' => $last_processed_id,
			'done'              => empty($topics),
			'processed_count'   => 0,
		);

		if (empty($topics)) {
			return $stats;
		}

		$rate_limiter = $emb_svc ? $emb_svc->get_rate_limiter() : null;

		foreach ($topics as $topic) {
			$stats['last_processed_id'] = (int) $topic->id;
			$stats['processed_count']++;

			$existing_embedding = $emb_svc ? $emb_svc->get_topic_embedding((int) $topic->id) : null;
			if ($existing_embedding) {
				$stats['skipped']++;
				continue;
			}

			$res = $emb_svc ? $emb_svc->compute_topic_embedding((int) $topic->id) : new WP_Error('no_emb_svc', 'Embeddings service unavailable');
			if (is_wp_error($res)) {
				$stats['failed']++;
				if ($rate_limiter && $rate_limiter->is_rate_limit_or_exhaustion_error($res)) {
					break;
				}
			} else {
				$stats['success']++;
			}
		}

		$stats['done'] = (count($topics) < $batch_size) || ($rate_limiter && $rate_limiter->is_in_cooldown());

		return $stats;
	}

	// -------------------------------------------------------------------------
	// Post clusters, orphans, pillars and content gaps
	// (consolidated from the former AIPS_Post_Clusters_Service)
	// -------------------------------------------------------------------------

	/**
	 * Detect organic Post Clusters using connected community graph traversal.
	 *
	 * @param float|null $threshold Similarity threshold (defaults to option value).
	 * @param int        $min_size  Minimum number of posts for a group to count as a cluster (min 2).
	 * @return array Detected post clusters with metrics and member posts.
	 */
	public function detect_post_clusters(?float $threshold = null, int $min_size = 2): array {
		$min_size = max(2, $min_size);

		if ($threshold === null) {
			$threshold = (float) $this->config->get_option('aips_indexer_post_cluster_threshold', 0.65);
		}

		$post_types = (array) $this->config->get_option('aips_indexer_post_types', array('post'));
		$candidates = $this->get_embeddings_repository()->get_all_for_similarity('post', $post_types, 'publish');

		if (empty($candidates)) {
			return array();
		}

		// Cap candidate posts for cluster detection to preserve response time and avoid execution timeouts on large libraries
		$total_candidates = count($candidates);
		$max_candidates   = $this->get_cluster_max_posts();
		$is_truncated     = $total_candidates > $max_candidates;
		if ($is_truncated) {
			$candidates = array_slice($candidates, -$max_candidates);
		}

		$this->last_cluster_meta = array(
			'truncated'           => $is_truncated,
			'total_candidates'    => $total_candidates,
			'analyzed_candidates' => count($candidates),
			'max_candidates'      => $max_candidates,
		);

		// Prime post caches to prevent individual DB queries per post for title, permalink, edit link
		$candidate_ids = array();
		foreach ($candidates as $row) {
			if (isset($row->object_id)) {
				$candidate_ids[] = (int) $row->object_id;
			}
		}
		if (!empty($candidate_ids)) {
			_prime_post_caches($candidate_ids, false, false);
		}

		// Decode and unit-normalize post vectors with persistent multi-tier caching
		$posts = array();
		$repo  = $this->get_embeddings_repository();
		foreach ($candidates as $row) {
			$pid          = (int) $row->object_id;
			$content_hash = !empty($row->content_hash) ? $row->content_hash : '';
			$vec          = $repo->decode_and_normalize_embedding($row->embedding, 'post', $pid, $content_hash);
			if (!empty($vec)) {
				$posts[$pid] = array(
					'id'        => $pid,
					'title'     => get_the_title($pid),
					'post_type' => isset($row->object_post_type) ? $row->object_post_type : (isset($row->post_type) ? $row->post_type : 'post'),
					'url'       => get_permalink($pid),
					'edit_url'  => get_edit_post_link($pid, ''),
					'embedding' => $vec,
				);
			}
		}

		$post_ids = array_keys($posts);
		$total    = count($post_ids);
		if ($total < 2) {
			return array();
		}

		// Build similarity adjacency graph with execution time guard
		$adjacency = array();
		foreach ($post_ids as $pid) {
			$adjacency[$pid] = array();
		}

		$time_budget = $this->get_cluster_time_budget();
		$start_time = microtime(true);
		for ($i = 0; $i < $total; $i++) {
			// Enforce 8-second time budget guard to guarantee server never hits 30s timeout
			if (($i % 25 === 0) && (microtime(true) - $start_time > $time_budget)) {
				break;
			}

			$id_a  = $post_ids[$i];
			$vec_a = $posts[$id_a]['embedding'];
			$dim   = count($vec_a);

			for ($j = $i + 1; $j < $total; $j++) {
				$id_b  = $post_ids[$j];
				$vec_b = $posts[$id_b]['embedding'];

				if ($dim === count($vec_b)) {
					// Fast single-pass dot product on pre-normalized vectors
					$sim = 0.0;
					for ($k = 0; $k < $dim; $k++) {
						$sim += $vec_a[$k] * $vec_b[$k];
					}

					if ($sim >= $threshold) {
						$adjacency[$id_a][$id_b] = $sim;
						$adjacency[$id_b][$id_a] = $sim;
					}
				}
			}
		}

		// Group posts by linkage. Plain connected components chain A~B and B~C into one
		// cluster even when A and C are unrelated, so a site where everything is loosely
		// related collapses into a single giant cluster. The tightness setting requires a
		// post to be close to a share of the cluster it joins instead.
		$components = array();
		foreach ($this->group_by_linkage($adjacency, $post_ids, $this->get_cluster_link_ratio()) as $component) {
			// Retain components that reach the minimum cluster size
			if (count($component) >= $min_size) {
				$components[] = $component;
			}
		}

		// Sort clusters descending by size
		usort($components, function ($a, $b) {
			return count($b) <=> count($a);
		});

		$saved_clusters = (array) $this->config->get_option('aips_post_clusters', array());
		$used_saved     = array();
		$clusters       = array();
		$color_index    = 0;
		$palette_count  = count(self::$cluster_palette);

		foreach ($components as $index => $comp_ids) {
			$cluster_key = 'cluster_' . ($index + 1);
			// Cluster numbers change from scan to scan (they follow size order), so carry the
			// saved name and pillar over by shared members instead of by key.
			$saved = $this->match_saved_cluster($comp_ids, $saved_clusters, $used_saved);

			// Compute centroid vector and cohesion score
			$dim = count($posts[$comp_ids[0]]['embedding']);
			$centroid = array_fill(0, $dim, 0.0);
			$pair_sims = array();

			foreach ($comp_ids as $cid) {
				for ($d = 0; $d < $dim; $d++) {
					$centroid[$d] += $posts[$cid]['embedding'][$d];
				}
			}
			for ($d = 0; $d < $dim; $d++) {
				$centroid[$d] /= count($comp_ids);
			}

			// Cohesion = average similarity between members
			for ($a = 0; $a < count($comp_ids); $a++) {
				for ($b = $a + 1; $b < count($comp_ids); $b++) {
					$ida = $comp_ids[$a];
					$idb = $comp_ids[$b];
					if (isset($adjacency[$ida][$idb])) {
						$pair_sims[] = $adjacency[$ida][$idb];
					}
				}
			}
			$cohesion = !empty($pair_sims) ? (array_sum($pair_sims) / count($pair_sims)) : $threshold;

			// Determine pillar post: saved preference, or highest degree centrality
			$pillar_id        = 0;
			$pillar_confirmed = false;
			if (isset($saved['pillar_id']) && in_array((int) $saved['pillar_id'], $comp_ids, true)) {
				$pillar_id = (int) $saved['pillar_id'];
				// Chosen by a person (Topic Clusters or Silos), not by degree.
				$pillar_confirmed = !empty($saved['pillar_confirmed']);
			} else {
				// Highest connection degree
				$best_degree = -1;
				foreach ($comp_ids as $cid) {
					$deg = count($adjacency[$cid]);
					if ($deg > $best_degree) {
						$best_degree = $deg;
						$pillar_id = $cid;
					}
				}
			}

			// Cluster name: saved name or fallback
			// Auto-generated names are rebuilt each scan; only a name someone typed is kept.
			$custom_name = !empty($saved['name']) && !preg_match('/^Post Cluster #\d+: /', (string) $saved['name']);
			$name        = $custom_name
				? $saved['name']
				: sprintf(__('Post Cluster #%d: %s', 'ai-post-scheduler'), $index + 1, $posts[$pillar_id]['title']);

			$color = self::$cluster_palette[$color_index % $palette_count];
			$color_index++;

			// Format member posts list
			$member_posts = array();
			foreach ($comp_ids as $cid) {
				$member_posts[] = array(
					'id'                     => $cid,
					'title'                  => $posts[$cid]['title'],
					'post_type'              => $posts[$cid]['post_type'],
					'url'                    => $posts[$cid]['url'],
					'view_url'               => $posts[$cid]['url'],
					'edit_url'               => $posts[$cid]['edit_url'],
					'post_date'              => $this->format_post_date($cid),
					'is_pillar'              => ($cid === $pillar_id),
					// How close the post is to the cluster's overall topic (0-1).
					'topic_score'            => round((float) $this->cosine_similarity($posts[$cid]['embedding'], $centroid), 4),
					'similarity_to_centroid' => round((float) $this->cosine_similarity($posts[$cid]['embedding'], $centroid), 4),
				);
			}

			$clusters[$cluster_key] = array(
				'id'               => $cluster_key,
				'name'             => $name,
				'pillar_id'        => $pillar_id,
				'pillar_post_id'   => $pillar_id,
				'pillar_title'     => $posts[$pillar_id]['title'],
				'pillar_confirmed' => $pillar_confirmed,
				'color'            => $color,
				'post_count'       => count($comp_ids),
				'cohesion_score'   => round($cohesion, 4),
				'cohesion_pct'     => round($cohesion * 100, 1),
				'member_ids'       => $comp_ids,
				'posts'            => $member_posts,
			);

			// Sync pillar_spoke relationships for the designated pillar
			$this->sync_pillar_spokes($pillar_id, $comp_ids, $adjacency);
		}

		// Persist updated clusters metadata
		$this->config->set_option('aips_post_clusters', $clusters);

		return $clusters;
	}

	/**
	 * Identify orphan posts lacking semantic density or incoming internal links.
	 *
	 * @param float|null $threshold
	 * @param string     $sensitivity 'hybrid', 'semantic', or 'links'.
	 * @param int[]|null $clustered_ids When provided, a post is a semantic island if it is not in this
	 *                                  list (i.e. not in any displayed cluster) instead of having <= 1 neighbour.
	 * @return array List of orphan post records with classification tags.
	 */
	public function get_orphan_posts(?float $threshold = null, string $sensitivity = 'hybrid', ?array $clustered_ids = null): array {
		$this->last_unmeasured_links = 0;

		if ($threshold === null) {
			$threshold = (float) $this->config->get_option('aips_indexer_post_cluster_threshold', 0.65);
		}

		$post_types = (array) $this->config->get_option('aips_indexer_post_types', array('post'));
		$candidates = $this->get_embeddings_repository()->get_all_for_similarity('post', $post_types, 'publish');

		if (empty($candidates)) {
			return array();
		}

		// Cap candidate posts for orphan analysis to prevent execution timeouts on large sites
		$max_candidates = $this->get_cluster_max_posts();
		if (count($candidates) > $max_candidates) {
			$candidates = array_slice($candidates, -$max_candidates);
		}

		// Prime post caches to avoid individual DB queries for title, permalink, edit link
		$candidate_ids = array();
		foreach ($candidates as $row) {
			if (isset($row->object_id)) {
				$candidate_ids[] = (int) $row->object_id;
			}
		}
		if (!empty($candidate_ids)) {
			_prime_post_caches($candidate_ids, false, false);
		}

		// Decode and unit-normalize post vectors with persistent caching
		$posts = array();
		$repo  = $this->get_embeddings_repository();
		foreach ($candidates as $row) {
			$pid          = (int) $row->object_id;
			$content_hash = !empty($row->content_hash) ? $row->content_hash : '';
			$vec          = $repo->decode_and_normalize_embedding($row->embedding, 'post', $pid, $content_hash);
			if (!empty($vec)) {
				$posts[$pid] = array(
					'id'        => $pid,
					'title'     => get_the_title($pid),
					'post_type' => isset($row->object_post_type) ? $row->object_post_type : (isset($row->post_type) ? $row->post_type : 'post'),
					'url'       => get_permalink($pid),
					'edit_url'  => get_edit_post_link($pid, ''),
					'embedding' => $vec,
					'neighbors' => 0,
					'best_sim'  => 0.0,
					'best_id'   => 0,
				);
			}
		}

		$post_ids = array_keys($posts);
		$total    = count($post_ids);

		// Calculate semantic neighbors with time budget guard
		$time_budget = $this->get_cluster_time_budget();
		$start_time = microtime(true);
		for ($i = 0; $i < $total; $i++) {
			if (($i % 25 === 0) && (microtime(true) - $start_time > $time_budget)) {
				break;
			}

			$id_a  = $post_ids[$i];
			$vec_a = $posts[$id_a]['embedding'];
			$dim   = count($vec_a);

			for ($j = $i + 1; $j < $total; $j++) {
				$id_b  = $post_ids[$j];
				$vec_b = $posts[$id_b]['embedding'];

				if ($dim === count($vec_b)) {
					$sim = 0.0;
					for ($k = 0; $k < $dim; $k++) {
						$sim += $vec_a[$k] * $vec_b[$k];
					}

					if ($sim >= $threshold) {
						$posts[$id_a]['neighbors']++;
						$posts[$id_b]['neighbors']++;
					}
					if ($sim > $posts[$id_a]['best_sim']) {
						$posts[$id_a]['best_sim'] = $sim;
						$posts[$id_a]['best_id']  = $id_b;
					}
					if ($sim > $posts[$id_b]['best_sim']) {
						$posts[$id_b]['best_sim'] = $sim;
						$posts[$id_b]['best_id']  = $id_a;
					}
				}
			}
		}

		// Prefer the link index (real <a href> links, one batched query); fall back
		// to the content LIKE scan while the index is missing or incomplete: a source
		// that is not scanned yet would read as "no inbound links".
		$link_index      = new AIPS_Link_Index_Repository();
		$link_service    = new AIPS_Link_Index_Service($link_index);
		$use_link_index  = $link_service->is_complete();
		$allow_autostart = (bool) apply_filters('aips_link_index_autostart_enabled', !defined('WP_TESTS_DOMAIN'));
		if ($allow_autostart && !$use_link_index && $link_service->is_enabled() && false === get_transient('aips_link_index_autostart')) {
			// The content-scan fallback is slow and inexact. Build the index in the
			// background (at most once an hour) so later runs use it.
			set_transient('aips_link_index_autostart', 1, HOUR_IN_SECONDS);
			$link_service->start_backfill(AIPS_Link_Index_Service::MODE_MISSING, 30, AIPS_Job_Origin::SOURCE_POST_CLUSTERS, AIPS_Generation_Trigger::METHOD_AUTOMATIC);
		}
		$link_counts    = $use_link_index ? $link_index->get_counts_for_posts(array_keys($posts)) : array();

		// Map each clustered post to its cluster name so an orphan can show the
		// cluster its most similar post belongs to.
		$cluster_names = array();
		foreach ((array) $this->config->get_option('aips_post_clusters', array()) as $saved_cluster) {
			foreach ((array) (isset($saved_cluster['member_ids']) ? $saved_cluster['member_ids'] : array()) as $member_id) {
				$cluster_names[(int) $member_id] = isset($saved_cluster['name']) ? (string) $saved_cluster['name'] : '';
			}
		}
		$clustered_lookup = $clustered_ids !== null ? array_flip(array_map('intval', $clustered_ids)) : null;

		$orphans = array();
		foreach ($posts as $pid => $pdata) {
			$is_island = ($clustered_lookup !== null) ? !isset($clustered_lookup[$pid]) : ($pdata['neighbors'] <= 1);
			$incoming_links = $use_link_index
				? (isset($link_counts[$pid]) ? $link_counts[$pid]['inbound'] : 0)
				: $this->count_incoming_internal_links($pid);
			// null means "not measured yet" (fallback budget spent): never flag as unlinked,
			// but count it so the screen does not present the result as complete.
			$is_unlinked = ($incoming_links === 0);
			if ($incoming_links === null) {
				$this->last_unmeasured_links++;
			}

			$qualifies = false;
			$orphan_type = '';

			if ($sensitivity === 'semantic' && $is_island) {
				$qualifies = true;
				$orphan_type = 'semantic_island';
			} elseif ($sensitivity === 'links' && $is_unlinked) {
				$qualifies = true;
				$orphan_type = 'unlinked_post';
			} elseif ($sensitivity === 'hybrid' && ($is_island || $is_unlinked)) {
				$qualifies = true;
				if ($is_island && $is_unlinked) {
					$orphan_type = 'isolated_and_unlinked';
				} elseif ($is_island) {
					$orphan_type = 'semantic_island';
				} else {
					$orphan_type = 'unlinked_post';
				}
			}

			if ($qualifies) {
				$orphans[] = array(
					'id'             => $pid,
					'title'          => $pdata['title'],
					'post_type'      => $pdata['post_type'],
					'url'            => $pdata['url'],
					'edit_url'       => $pdata['edit_url'],
					'neighbors'      => $pdata['neighbors'],
					'incoming_links' => $incoming_links,
					'orphan_type'    => $orphan_type,
					'post_date'      => $this->format_post_date($pid),
					'closest_post_id'            => $pdata['best_id'],
					'closest_cluster_name'       => isset($cluster_names[$pdata['best_id']]) ? $cluster_names[$pdata['best_id']] : '',
					'closest_cluster_similarity' => round((float) $pdata['best_sim'], 4),
				);
			}
		}

		return $orphans;
	}

	/**
	 * Find the previously saved cluster that best overlaps a new cluster.
	 *
	 * @param int[]                           $member_ids Members of the new cluster.
	 * @param array<string,array>             $saved      Saved clusters keyed by cluster ID.
	 * @param array<string,bool>              $used       Saved clusters already claimed (updated).
	 * @return array Saved cluster record, or an empty array when none overlaps enough.
	 */
	private function match_saved_cluster(array $member_ids, array $saved, array &$used): array {
		$best_key   = '';
		$best_score = 0.0;
		$members    = array_flip(array_map('intval', $member_ids));

		foreach ($saved as $key => $record) {
			if (isset($used[$key]) || empty($record['member_ids'])) {
				continue;
			}
			$old   = array_map('intval', (array) $record['member_ids']);
			$share = count(array_intersect_key(array_flip($old), $members));
			$union = count($old) + count($members) - $share;
			$score = $union > 0 ? $share / $union : 0.0;
			if ($score > $best_score) {
				$best_score = $score;
				$best_key   = $key;
			}
		}

		if ($best_key === '' || $best_score < 0.5) {
			return array();
		}

		$used[$best_key] = true;
		return (array) $saved[$best_key];
	}

	/**
	 * Maximum posts compared per cluster scan (Settings > Engine).
	 *
	 * @return int
	 */
	private function get_cluster_max_posts(): int {
		$value = (int) $this->config->get_option('aips_cluster_detection_max_posts', 250);
		return max(2, (int) apply_filters('aips_cluster_detection_max_posts', $value));
	}

	/**
	 * Get metadata from the last cluster detection run.
	 *
	 * @return array{truncated: bool, total_candidates: int, analyzed_candidates: int, max_candidates: int}
	 */
	public function get_last_cluster_meta(): array {
		return $this->last_cluster_meta;
	}

	/**
	 * Number of posts the last get_orphan_posts() call could not check for inbound links.
	 *
	 * Above zero, the number of unlinked posts it returned is a minimum.
	 *
	 * @return int
	 */
	public function get_last_unmeasured_link_count(): int {
		return $this->last_unmeasured_links;
	}

	/**
	 * Queue the author topic embeddings job unless one is already open.
	 *
	 * @param int $author_id Author ID (0 for all authors).
	 * @return void
	 */
	private function enqueue_missing_topic_embeddings(int $author_id = 0): void {
		$container = AIPS_Container::get_instance();
		if ( $container->has( AIPS_Job_Manager::class ) ) {
			$logger = $this->get_logger();
			// The result does not matter: when another request holds the lock, it is
			// already opening this job.
			AIPS_Job_Type_Lock::run(
				AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS,
				static function () use ( $container, $author_id, $logger ) {
					// Paused counts as open: a new job here would undo the pause.
					if ( ! empty( $container->get_job_repository()->get_open_jobs( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS ) ) ) {
						return;
					}

					$service   = new AIPS_Author_Embeddings_Service();
					$remaining = $service->count_remaining( $author_id );
					if ( $remaining <= 0 || is_wp_error( $service->can_run() ) ) {
						return;
					}

					try {
						$container->get_job_manager()->dispatch(
							AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS,
							array( 'author_id' => $author_id ),
							array(
								'total'  => $remaining,
								'origin' => array(
									'source'    => AIPS_Job_Origin::SOURCE_SIMILARITY_CHECK,
									'method'    => AIPS_Generation_Trigger::METHOD_AUTOMATIC,
									'author_id' => $author_id,
								),
							)
						);
					} catch ( RuntimeException $e ) {
						// Optional background work: the next evaluation queues it again.
						$logger->log( 'The Author Topic Embeddings job could not be queued: ' . $e->getMessage() . ' ' . $container->get_job_repository()->get_last_error(), 'error' );
					}
				}
			);
		}
	}

	/**
	 * Share of cross pairs that must be similar for two groups to merge, from
	 * Settings > Engine > Cluster tightness.
	 *
	 * @return float 0 < ratio <= 1.
	 */
	private function get_cluster_link_ratio(): float {
		switch ((string) $this->config->get_option('aips_cluster_tightness', 'balanced')) {
			case 'loose':
				return 0.0001; // Any single link joins two groups (connected components).
			case 'strict':
				return 1.0;
			default:
				return 0.5;
		}
	}

	/**
	 * Similarity recorded for pillar-to-post links (Settings > Engine).
	 *
	 * @return float
	 */
	private function get_pillar_spoke_similarity(): float {
		return max(0.30, min(1.0, (float) $this->config->get_option('aips_pillar_spoke_similarity', 0.75)));
	}

	/**
	 * Agglomerative grouping over a similarity adjacency list.
	 *
	 * Strongest pairs merge first. Two groups merge only when at least $ratio of
	 * the possible cross pairs are similar, so one stray link cannot fuse two
	 * topics. A ratio near 0 reproduces connected components; 1.0 is complete
	 * linkage.
	 *
	 * @param array<int,array<int,float>> $adjacency Post ID => (neighbour ID => similarity).
	 * @param int[]                       $post_ids  Every post, in a stable order.
	 * @param float                       $ratio     Required share of cross pairs.
	 * @return array<int,int[]> Groups of post IDs, singletons included.
	 */
	private function group_by_linkage(array $adjacency, array $post_ids, float $ratio): array {
		$edges = array();
		foreach ($adjacency as $a => $neighbours) {
			foreach ($neighbours as $b => $sim) {
				if ($a < $b) {
					$edges[] = array($a, $b, $sim);
				}
			}
		}
		usort($edges, function ($x, $y) {
			return $y[2] <=> $x[2];
		});

		$group_of = array();
		$groups   = array();
		foreach ($post_ids as $id) {
			$group_of[$id] = count($groups);
			$groups[]      = array($id);
		}

		$rejected = array(); // 'ga:gb' => combined size when last rejected.
		foreach ($edges as $edge) {
			$ga = $group_of[$edge[0]];
			$gb = $group_of[$edge[1]];
			if ($ga === $gb) {
				continue;
			}

			$size = count($groups[$ga]) + count($groups[$gb]);
			$key  = $ga < $gb ? $ga . ':' . $gb : $gb . ':' . $ga;
			if (isset($rejected[$key]) && $rejected[$key] === $size) {
				continue;
			}

			$needed  = $ratio * count($groups[$ga]) * count($groups[$gb]);
			$present = 0;
			foreach ($groups[$ga] as $x) {
				foreach ($groups[$gb] as $y) {
					if (isset($adjacency[$x][$y])) {
						$present++;
					}
				}
			}
			if ($present < $needed) {
				$rejected[$key] = $size;
				continue;
			}

			foreach ($groups[$gb] as $id) {
				$group_of[$id] = $ga;
			}
			$groups[$ga] = array_merge($groups[$ga], $groups[$gb]);
			$groups[$gb] = array();
		}

		return array_values(array_filter($groups));
	}

	/**
	 * Seconds a cluster scan may spend comparing posts (Settings > Engine).
	 *
	 * @return float
	 */
	private function get_cluster_time_budget(): float {
		$value = (int) $this->config->get_option('aips_cluster_detection_time_budget', 8);
		return (float) max(2, min(25, $value));
	}

	/**
	 * Format a post's publish date for admin tables.
	 *
	 * @param int $post_id Post ID.
	 * @return string Localized date, or an empty string when unavailable.
	 */
	private function format_post_date(int $post_id): string {
		$date = get_the_date('', $post_id);
		return $date ? (string) $date : '';
	}

	/**
	 * Designate a post as cluster pillar and update relational sync.
	 *
	 * @param string $cluster_id
	 * @param int    $post_id
	 * @return bool
	 */
	public function set_pillar_post(string $cluster_id, int $post_id): bool {
		$clusters = (array) $this->config->get_option('aips_post_clusters', array());
		if (!isset($clusters[$cluster_id])) {
			return false;
		}

		$post_id = absint($post_id);
		if (!in_array($post_id, array_map('intval', isset($clusters[$cluster_id]['member_ids']) ? (array) $clusters[$cluster_id]['member_ids'] : array()), true)) {
			return false;
		}

		$clusters[$cluster_id]['pillar_id']        = $post_id;
		$clusters[$cluster_id]['pillar_title']     = get_the_title($post_id);
		$clusters[$cluster_id]['pillar_confirmed'] = true;

		if (!empty($clusters[$cluster_id]['posts'])) {
			foreach ($clusters[$cluster_id]['posts'] as &$p) {
				$p['is_pillar'] = ((int) $p['id'] === $post_id);
			}
			unset($p);
		}

		$this->config->set_option('aips_post_clusters', $clusters);

		// Sync pillar_spoke relationships
		$member_ids = isset($clusters[$cluster_id]['member_ids']) ? (array) $clusters[$cluster_id]['member_ids'] : array();
		if (!empty($member_ids)) {
			$targets = array();
			foreach ($member_ids as $mid) {
				if ((int) $mid === $post_id) {
					continue;
				}
				$targets[] = array(
					'target_type' => 'post',
					'target_id'   => (int) $mid,
					'similarity'  => $this->get_pillar_spoke_similarity(),
				);
			}
			$this->get_relationships_repository()->sync_for_source('post', $post_id, $targets, 'pillar_spoke');
		}

		return true;
	}

	/**
	 * Rename a post cluster.
	 *
	 * @param string $cluster_id
	 * @param string $new_name
	 * @return bool
	 */
	public function rename_post_cluster(string $cluster_id, string $new_name): bool {
		$clusters = (array) $this->config->get_option('aips_post_clusters', array());
		if (!isset($clusters[$cluster_id])) {
			return false;
		}

		$clusters[$cluster_id]['name'] = sanitize_text_field(wp_unslash($new_name));
		$this->config->set_option('aips_post_clusters', $clusters);
		return true;
	}

	/**
	 * Generate AI content gap suggestions for an orphan post or cluster.
	 *
	 * Dispatches prompt to AIPS_AI_Service (provider-agnostic: works across AI Engine and WP AI Connectors).
	 *
	 * @param int         $post_id
	 * @param string|null $cluster_id
	 * @return array|WP_Error Array of 3-5 suggestions with titles, rationales, and briefs.
	 */
	public function generate_gap_suggestions(int $post_id, ?string $cluster_id = null) {
		$post = get_post($post_id);
		if (!$post) {
			return new WP_Error('post_not_found', __('Post not found.', 'ai-post-scheduler'));
		}

		$post_title   = $post->post_title;
		$post_excerpt = !empty($post->post_excerpt) ? $post->post_excerpt : wp_trim_words($post->post_content, 40);

		$cluster_name = '';
		if (!empty($cluster_id)) {
			$clusters = (array) $this->config->get_option('aips_post_clusters', array());
			if (isset($clusters[$cluster_id]['name'])) {
				$cluster_name = $clusters[$cluster_id]['name'];
			}
		}

		$context = new AIPS_Research_Generation_Context(
			AIPS_Research_Generation_Context::MODE_GAP_SUGGESTIONS,
			array(
				'niche' => $cluster_name !== '' ? $cluster_name : $post_title,
				'topic' => array(
					'post_title'   => $post_title,
					'post_excerpt' => $post_excerpt,
					'cluster_name' => $cluster_name,
				),
			)
		);

		$ai_service = $this->get_ai_service();
		$registry   = new AIPS_Generation_Component_Registry();
		$registry->register_default_research_components($ai_service);

		$strategy = new AIPS_Research_Generation_Strategy($registry, $ai_service);
		$pipeline = new AIPS_Generation_Pipeline($strategy, $registry);
		$result   = $pipeline->execute($context);

		if ($result->is_failure()) {
			$last_error = $strategy->get_last_error();
			if ($last_error instanceof WP_Error) {
				return $last_error;
			}

			$errors  = $result->get_errors();
			$message = !empty($errors) ? $errors[0] : __('Failed to generate gap suggestions.', 'ai-post-scheduler');
			return new WP_Error('gap_suggestions_failed', $message);
		}

		return (array) $result->get_data();
	}

	/**
	 * Sync pillar_spoke relationships for a pillar post.
	 *
	 * @param int   $pillar_id
	 * @param int[] $member_ids
	 * @param array $adjacency
	 * @return void
	 */
	private function sync_pillar_spokes(int $pillar_id, array $member_ids, array $adjacency): void {
		$targets = array();
		foreach ($member_ids as $mid) {
			if ((int) $mid === $pillar_id) {
				continue;
			}
			$sim = isset($adjacency[$pillar_id][$mid]) ? (float) $adjacency[$pillar_id][$mid] : 0.70;
			$targets[] = array(
				'target_type' => 'post',
				'target_id'   => (int) $mid,
				'similarity'  => $sim,
			);
		}

		$this->get_relationships_repository()->sync_for_source('post', $pillar_id, $targets, 'pillar_spoke');
	}

	/**
	 * Count incoming internal links to a post across published content.
	 *
	 * @param int $post_id
	 * @return int|null Null when unknown: the per-request scan budget is spent or the scan failed.
	 */
	private function count_incoming_internal_links(int $post_id): ?int {
		// Read the version before scanning, so a post saved meanwhile retires the result.
		$version   = AIPS_Repository_Cache_Config::posts_version();
		$cache_key = 'aips_inlinks_' . $post_id;
		$cached    = get_transient($cache_key);
		if (is_array($cached) && isset($cached['version'], $cached['count']) && $version === $cached['version']) {
			return (int) $cached['count'];
		}

		// Each uncached lookup is a full wp_posts content scan. Bound them per
		// request; the rest are measured on later loads (results are cached).
		if (self::$fallback_scans >= self::FALLBACK_SCAN_BUDGET) {
			return null;
		}

		$permalink = get_permalink($post_id);
		if (empty($permalink)) {
			return 0;
		}

		$path = wp_parse_url($permalink, PHP_URL_PATH);
		$search_term = !empty($path) ? $path : $permalink;

		self::$fallback_scans++;
		$errors = AIPS_Repository_Cache_Config::query_error_count();
		$count  = $this->get_relationships_repository()->count_incoming_internal_links($post_id, $search_term);
		if (AIPS_Repository_Cache_Config::query_error_count() !== $errors) {
			return null;
		}
		set_transient($cache_key, array('version' => $version, 'count' => (int) $count), HOUR_IN_SECONDS);

		return $count;
	}
}

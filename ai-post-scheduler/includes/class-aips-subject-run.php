<?php
/**
 * Subject run.
 *
 * Resolves and holds the subject, headline and variables of one generated post.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.0
 */
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * One post's resolved values.
 *
 * The subject is chosen first, the headline is written from it, and the body is
 * written last. While a post is generated its run is on a stack, so template
 * variables resolve to that post. Nested generation restores the outer scope.
 */
final class AIPS_Subject_Run {
	/**
	 * Default number of newest subjects compared by meaning.
	 *
	 * @var int
	 */
	private const SEMANTIC_LIMIT = 25;

	/**
	 * Active runs; the last one is current.
	 *
	 * @var AIPS_Subject_Run[]
	 */
	private static array $stack = array();

	/**
	 * Short subject of the post.
	 *
	 * @var string
	 */
	public string $subject = '';

	/**
	 * Generated headline.
	 *
	 * @var string
	 */
	public string $title = '';

	/**
	 * Resolved AI variables, as name => value.
	 *
	 * @var array
	 */
	public array $variables = array();

	/**
	 * History record of the run, or 0 when there is none.
	 *
	 * @var int
	 */
	public int $history_id = 0;

	/**
	 * Template that generates the post, or 0 for other sources.
	 *
	 * @var int
	 */
	public int $template_id = 0;

	/**
	 * Whether the post must stay a draft because its subject repeats.
	 *
	 * @var bool
	 */
	public bool $draft = false;

	/**
	 * Where the subject came from: 'supplied', 'prompt', 'inferred', 'retry' or
	 * 'regeneration'.
	 *
	 * @var string
	 */
	public string $origin = '';

	/**
	 * Hash shared by all posts of one batch.
	 *
	 * @var string
	 */
	public string $batch_key = '';

	/**
	 * Make this run the current one.
	 *
	 * Always pair with leave() in a finally block.
	 *
	 * @return void
	 */
	public function enter(): void {
		self::$stack[] = $this;
	}

	/**
	 * Leave the current run and restore the outer one.
	 *
	 * @return void
	 */
	public function leave(): void {
		array_pop(self::$stack);
	}

	/**
	 * Get the run of the post being generated.
	 *
	 * @return self|null Null outside generation.
	 */
	public static function current(): ?self {
		return end(self::$stack) ?: null;
	}

	/**
	 * Replace {{title}} and {{topic}} with {{subject}}.
	 *
	 * Both old variables now hold the headline, so a title prompt that uses them
	 * would refer to its own result.
	 *
	 * @param string $prompt Title prompt or search keywords.
	 * @return string
	 */
	public static function migrate_title(string $prompt): string {
		return preg_replace('/\{\{\s*(?:title|topic)\s*\}\}/', '{{subject}}', $prompt);
	}

	/**
	 * Check whether a prompt depends on its own result.
	 *
	 * @param string $prompt Subject prompt.
	 * @param string $title  Title prompt.
	 * @return bool
	 */
	public static function circular(string $prompt, string $title): bool {
		return self::migrate_title($title) !== $title || preg_match('/\{\{\s*(subject|topic|title)\s*\}\}/', $prompt);
	}

	/**
	 * Sanitize duplicate settings and keep only valid values.
	 *
	 * A missing or invalid setting is left out, so it is inherited.
	 *
	 * @param array|string|null $input Settings as an array or a JSON string.
	 * @return array Any of enabled, window, threshold, attempts and fallback.
	 */
	public static function clean($input): array {
		$data = is_string($input) ? json_decode($input, true) : $input;

		if (!is_array($data)) {
			return array();
		}

		// Accept true/false and yes/no as well as 1/0. An unknown value becomes
		// null and is dropped below.
		if (isset($data['enabled']) && '' !== $data['enabled']) {
			$enabled = filter_var($data['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
			$data['enabled'] = null === $enabled ? null : (int) $enabled;
		}

		$out = array();

		// Limit each number to its allowed range. Only "enabled" may be 0.
		foreach (array('enabled' => 1, 'window' => 500, 'threshold' => 100, 'attempts' => 10) as $key => $max) {
			if (isset($data[$key]) && is_numeric($data[$key])) {
				$out[$key] = min($max, max('enabled' === $key ? 0 : 1, (int) $data[$key]));
			}
		}

		if (in_array($data['fallback'] ?? '', array('skip', 'draft', 'accept'), true)) {
			$out['fallback'] = $data['fallback'];
		}

		return $out;
	}

	/**
	 * Combine duplicate settings; schedule overrides template overrides global.
	 *
	 * @param array|string|null $template Template settings.
	 * @param array|string|null $schedule Schedule settings.
	 * @return array Complete settings.
	 */
	public static function policy($template = array(), $schedule = array()): array {
		$config = AIPS_Config::get_instance();
		$defaults = array();

		foreach (array('enabled', 'window', 'attempts', 'threshold', 'fallback') as $key) {
			$defaults[$key] = $config->get_option('aips_subject_' . $key);
		}

		// Fall back to the general deduplication threshold, stored as 0 to 1.
		if (!$defaults['threshold']) {
			$defaults['threshold'] = round(100 * $config->get_option('aips_deduplication_threshold', 0.85));
		}

		$defaults['enabled'] = (int) filter_var($defaults['enabled'], FILTER_VALIDATE_BOOLEAN);

		if (!in_array($defaults['fallback'], array('draft', 'skip', 'accept'), true)) {
			$defaults['fallback'] = 'skip';
		}

		// clean() drops unset values, so each setting inherits on its own.
		return array_replace(self::clean($defaults), self::clean($template), self::clean($schedule));
	}

	/**
	 * Compare two subjects by their words, ignoring case and punctuation.
	 *
	 * @param string $a First subject.
	 * @param string $b Second subject.
	 * @return float 0.0 for no shared words, up to 1.0 for the same words.
	 */
	public static function similarity(string $a, string $b): float {
		$tokens = static function ($value) {
			return preg_split(
				'/[^\pL\pN]+/u',
				function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value),
				-1,
				PREG_SPLIT_NO_EMPTY
			);
		};

		$x = array_unique($tokens($a));
		$y = array_unique($tokens($b));

		// Dice coefficient: shared words against the average number of words.
		return 2 * count(array_intersect($x, $y)) / max(1, count($x) + count($y));
	}

	/**
	 * Score a candidate against recent subjects by words and by meaning.
	 *
	 * @param string   $candidate Suggested subject.
	 * @param string[] $recent    Recent subjects, newest first.
	 * @param array    $vectors   Embeddings by text, reused between calls.
	 * @param string   $semantic  Set to 'checked' or 'unavailable'; unchanged when the
	 *                            word check was enough.
	 * @return float Highest similarity found.
	 */
	private function score(string $candidate, array $recent, array &$vectors, &$semantic): float {
		$best = 0.0;

		// The word check is free, so it covers every recent subject.
		foreach ($recent as $previous) {
			$best = max($best, self::similarity($candidate, $previous));
		}

		// Nothing to compare with, or already an exact repeat.
		if (!$recent || $best >= 1.0) {
			return $best;
		}

		try {
			$service = AIPS_Container::get_instance()->make(AIPS_Embeddings_Service::class);

			if (!$service->is_embeddings_supported()) {
				$semantic = 'unavailable';

				return $best;
			}

			$evaluator = AIPS_Container::get_instance()->make(AIPS_Similarity_Evaluator::class);

			// Each uncached subject costs one provider request. The local check above
			// covers the whole window; compare meaning only with the newest subjects.
			$limit = max(1, (int) apply_filters('aips_subject_semantic_limit', self::SEMANTIC_LIMIT, $this->template_id));
			$recent = array_slice($recent, 0, $limit);

			foreach (array_merge($recent, array($candidate)) as $text) {
				$vectors[$text] ??= $service->generate_embedding($text);

				if (!is_array($vectors[$text]) || !$vectors[$text]) {
					$semantic = 'unavailable';

					return $best;
				}
			}

			foreach ($recent as $text) {
				$best = max($best, $evaluator->cosine_similarity($vectors[$text], $vectors[$candidate]));
			}

			$semantic = 'checked';
		} catch (Throwable $error) {
			// A provider problem must not stop generation; use the word score.
			$semantic = 'unavailable';
		}

		return $best;
	}

	/**
	 * Resolve the subject and headline before the body is written.
	 *
	 * @param AIPS_Generation_Context $context   Generation context of the post.
	 * @param AIPS_Generator          $generator Generator used for AI requests.
	 * @param object|null             $history   History container, or null for none.
	 * @return true|WP_Error True when the values are resolved and saved.
	 */
	public function prepare($context, $generator, $history = null) {
		// Old title prompts and missing tables would give wrong results.
		$version = get_option('aips_db_version', '');

		if (version_compare((string) $version, '3.12.0', '<')) {
			return new WP_Error('aips_subject_upgrade_pending', __('The subject database upgrade is pending. Retry generation after the upgrade completes.', 'ai-post-scheduler'));
		}

		// A campaign wraps the template context that holds the settings.
		$source = AIPS_Campaign_Context::unwrap($context);
		$trigger = method_exists($source, 'get_trigger_context') ? $source->get_trigger_context() : array();

		// Posts of one schedule slot share a key; other runs share a correlation ID.
		$batch = !empty($trigger['slot_time'])
			? ($trigger['schedule_id'] ?? 0) . ':' . $trigger['slot_time']
			: ($trigger['correlation_id'] ?? AIPS_Correlation_ID::get());

		$this->batch_key = $batch ? hash('sha256', (string) $batch) : '';
		$this->history_id = $history ? (int) $history->get_id() : 0;
		$this->template_id = $source instanceof AIPS_Template_Context ? (int) $source->get_id() : 0;

		$template = $source instanceof AIPS_Template_Context ? $source->get_template() : null;

		// A template entry has no subject settings, so load the stored template.
		if ($template instanceof AIPS_Template_Entry) {
			$template = AIPS_Template_Repository::instance()->get_by_id($this->template_id);
		}

		$schedule = !empty($trigger['schedule_id'])
			? AIPS_Schedule_Repository::instance()->get_by_id($trigger['schedule_id'])
			: null;

		$policy = self::policy($template->subject_policy ?? array(), $schedule->schedule_subject_policy ?? array());

		$this->subject = trim((string) $context->get_topic());
		$this->origin = 'supplied';

		// A retry reuses the values of the failed run instead of choosing again.
		if (!empty($trigger['retry_history_id'])) {
			$snapshot = AIPS_Subject_Repository::load((int) $trigger['retry_history_id']);
			$this->subject = $snapshot['subject'] ?? $this->subject;
			$this->title = $snapshot['title'] ?? '';
			$this->variables = $snapshot['variables'] ?? array();
			$this->draft = $snapshot['draft'] ?? false;
			$this->origin = 'retry';
		}

		if (!empty($trigger['hold_draft'])) {
			$this->draft = true; // Regenerating a held duplicate keeps the hold.
		}

		$prompt = trim((string) ($template->subject_prompt ?? ''));
		$title = (string) $context->get_title_prompt();

		// The subject prompt only matters when no subject was supplied.
		if (self::circular('' === $this->subject ? $prompt : '', $title)) {
			return new WP_Error('aips_subject_cycle', __('A prompt references its own result. Use {{subject}} in title prompts and remove subject or title references from subject prompts.', 'ai-post-scheduler'));
		}

		// Choose a subject. Supplied subjects skip this and the duplicate check.
		if ('' === $this->subject) {
			$this->origin = $prompt ? 'prompt' : 'inferred';

			if ('' !== $prompt) {
				$prompt = $generator->prepare_subject_prompt($context, $prompt);

				if (preg_match('/\{\{[^}]+\}\}/', $prompt)) {
					return new WP_Error('aips_subject_variable', __('Unresolved variable in subject instructions.', 'ai-post-scheduler'));
				}
			}

			$instructions = AIPS_Subject_Prompt_Builder::build($context, $prompt);
			$result = $this->select($generator, $instructions, $policy, $history);

			if (is_wp_error($result)) {
				return $result;
			}
		}

		// Write the headline, unless a retry already has one.
		if (!$this->title) {
			$result = $generator->generate_subject_title($context, $this);

			if (is_wp_error($result)) {
				return $result;
			}

			$this->title = trim(sanitize_text_field($result), " \t\n\r\"'");
		}

		// Reject refusals and placeholders before paying for the body.
		$validation = (new AIPS_Generation_Component_Validator())->validate_title($this->title, array('min_length' => 1));

		if (!$validation['valid']) {
			return new WP_Error('aips_invalid_title', __('The AI returned an invalid post title.', 'ai-post-scheduler'));
		}

		if ($history) {
			$history->record('info', 'Subject and title resolved', array(
				'origin' => $this->origin,
				'policy' => $policy,
				'draft' => $this->draft,
			));
		}

		// Save now, so a retry can reuse the values if the body fails.
		return AIPS_Subject_Repository::save($this)
			?: new WP_Error('aips_snapshot', __('Could not save generation values.', 'ai-post-scheduler'));
	}

	/**
	 * Ask the AI for a subject until one is different enough.
	 *
	 * Rejected suggestions are named in the next request. After the last attempt the
	 * fallback setting decides what happens to the least similar suggestion.
	 *
	 * @param AIPS_Generator $generator    Generator used for AI requests.
	 * @param string         $instructions Subject selection prompt.
	 * @param array          $policy       Complete duplicate settings.
	 * @param object|null    $history      History container, or null for none.
	 * @return true|WP_Error True when a subject is set; 'aips_duplicate_subject' when
	 *                       the post is skipped.
	 */
	private function select($generator, $instructions, $policy, $history) {
		$check = !empty($policy['enabled']);
		$vectors = $rejected = array();

		for ($attempt = 1; $attempt <= $policy['attempts']; ++$attempt) {
			// Read again on each attempt, because other runs may add subjects.
			$recent = $check
				? AIPS_Subject_Repository::recent($this->template_id, $policy['window'], $this->batch_key)
				: array();

			if (is_wp_error($recent)) {
				return $recent;
			}

			$avoid = array_merge($recent, $rejected);

			$result = $generator->generate_content(
				$instructions . ($avoid ? "\nAvoid these prior subjects: " . wp_json_encode($avoid) : ''),
				array('conversation_turn' => false),
				'subject'
			);

			if (is_wp_error($result)) {
				return $result;
			}

			// Refuse empty answers and unresolved variables.
			$candidate = sanitize_text_field($result);

			if ('' === $candidate || str_contains($candidate, '{{')) {
				return new WP_Error('aips_invalid_subject', __('The AI returned an invalid subject.', 'ai-post-scheduler'));
			}

			// Score outside the lock. A competing reservation invalidates the
			// whole ranking, including the least-similar fallback.
			$final = $attempt === $policy['attempts'];
			$choices = $final ? array_unique(array_merge($rejected, array($candidate))) : array($candidate);

			// Rescore when another run reserves a subject meanwhile, at most 4 times.
			for ($pass = 0; $pass < 4; ++$pass) {
				$best = INF;

				// Find the least similar choice.
				foreach ($choices as $choice) {
					$method = 'local';
					$similarity = $this->score($choice, $recent, $vectors, $method);

					if ($similarity < $best) {
						$best = $similarity;
						$selected = $choice;
						$semantic = $method;
					}
				}

				// Hold the lock only to confirm the ranking and reserve the subject.
				if ($check && !AIPS_Subject_Repository::lock($this->template_id)) {
					break;
				}

				try {
					if ($check) {
						$current = AIPS_Subject_Repository::recent($this->template_id, $policy['window'], $this->batch_key);

						if (is_wp_error($current)) {
							return $current;
						}

						if ($recent !== $current) {
							$recent = $current;
							continue;
						}
					}

					// The threshold is a percentage; scores run from 0 to 1.
					$duplicate = $check && $best >= $policy['threshold'] / 100;
					$decision = !$duplicate ? 'unique' : ($final ? $policy['fallback'] : 'retry');

					if (!$check) {
						$decision = 'disabled';
					}

					// Reserve the subject inside the lock, so no other run can take it.
					if (!in_array($decision, array('retry', 'skip'), true)) {
						$this->subject = $selected;
						$this->draft = 'draft' === $decision;

						if (!AIPS_Subject_Repository::save($this)) {
							return new WP_Error('aips_snapshot', __('Could not reserve the subject.', 'ai-post-scheduler'));
						}
					}
				} finally {
					if ($check) {
						AIPS_Subject_Repository::lock($this->template_id, true);
					}
				}

				if ($history) {
					$score = $best;
					$history->record('info', 'Subject similarity', compact('attempt', 'score', 'semantic', 'policy', 'decision'));
				}

				// Continue with the next attempt, not the next pass.
				if ('retry' === $decision) {
					$rejected[] = $candidate;
					continue 2;
				}

				if ('skip' === $decision) {
					return new WP_Error('aips_duplicate_subject', __('Post skipped because all suggested subjects were too similar.', 'ai-post-scheduler'));
				}

				return true;
			}

			// The lock was unavailable or the history kept changing.
			return new WP_Error('aips_subject_busy', __('Another post is reserving a subject. Please retry.', 'ai-post-scheduler'));
		}
	}
}

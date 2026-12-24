<?php
if (!defined('ABSPATH')) { exit; }

/** One post's resolved values. Nested generation restores the outer scope. */
final class AIPS_Subject_Run {
	private const SEMANTIC_LIMIT = 25;
	private static array $stack = array();
	public string $subject = '';
	public string $title = '';
	public array $variables = array();
	public int $history_id = 0;
	public int $template_id = 0;
	public bool $draft = false;
	public string $origin = '';
	public string $batch_key = '';

	public function enter(): void {
		self::$stack[] = $this;
	}

	public function leave(): void {
		array_pop(self::$stack);
	}

	public static function current(): ?self {
		return end(self::$stack) ?: null;
	}

	public static function migrate_title(string $prompt): string {
		return preg_replace('/\{\{\s*(?:title|topic)\s*\}\}/', '{{subject}}', $prompt);
	}

	public static function circular(string $prompt, string $title): bool {
		return self::migrate_title($title) !== $title || preg_match('/\{\{\s*(subject|topic|title)\s*\}\}/', $prompt);
	}

	public static function clean($input): array {
		$data = is_string($input) ? json_decode($input, true) : $input;
		if (!is_array($data)) {
			return array();
		}
		if (isset($data['enabled']) && '' !== $data['enabled']) {
			$enabled = filter_var($data['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
			$data['enabled'] = null === $enabled ? null : (int) $enabled;
		}
		$out = array();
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

	public static function policy($template = array(), $schedule = array()): array {
		$config = AIPS_Config::get_instance();
		$defaults = array();
		foreach (array('enabled', 'window', 'attempts', 'threshold', 'fallback') as $key) {
			$defaults[$key] = $config->get_option('aips_subject_' . $key);
		}
		if (!$defaults['threshold']) {
			$defaults['threshold'] = round(100 * $config->get_option('aips_deduplication_threshold', 0.85));
		}
		$defaults['enabled'] = (int) filter_var($defaults['enabled'], FILTER_VALIDATE_BOOLEAN);
		if (!in_array($defaults['fallback'], array('draft', 'skip', 'accept'), true)) {
			$defaults['fallback'] = 'skip';
		}
		return array_replace(self::clean($defaults), self::clean($template), self::clean($schedule));
	}

	public static function similarity(string $a, string $b): float {
		$tokens = static function ($value) {
			return preg_split('/[^\pL\pN]+/u', function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value), -1, PREG_SPLIT_NO_EMPTY);
		};
		$x = array_unique($tokens($a));
		$y = array_unique($tokens($b));
		return 2 * count(array_intersect($x, $y)) / max(1, count($x) + count($y));
	}

	private function score(string $candidate, array $recent, array &$vectors, &$semantic): float {
		$best = 0.0;
		foreach ($recent as $previous) {
			$best = max($best, self::similarity($candidate, $previous));
		}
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
			$semantic = 'unavailable';
		}
		return $best;
	}

	public function prepare($context, $generator, $history = null) {
		$version = get_option('aips_db_version', '');
		if (version_compare((string) $version, '3.12.0', '<')) {
			return new WP_Error('aips_subject_upgrade_pending', __('The subject database upgrade is pending. Retry generation after the upgrade completes.', 'ai-post-scheduler'));
		}
		$source = AIPS_Campaign_Context::unwrap($context);
		$trigger = method_exists($source, 'get_trigger_context') ? $source->get_trigger_context() : array();
		$batch = !empty($trigger['slot_time']) ? ($trigger['schedule_id'] ?? 0) . ':' . $trigger['slot_time'] : ($trigger['correlation_id'] ?? AIPS_Correlation_ID::get());
		$this->batch_key = $batch ? hash('sha256', (string) $batch) : '';
		$this->history_id = $history ? (int) $history->get_id() : 0;
		$this->template_id = $source instanceof AIPS_Template_Context ? (int) $source->get_id() : 0;
		$template = $source instanceof AIPS_Template_Context ? $source->get_template() : null;
		if ($template instanceof AIPS_Template_Entry) {
			$template = AIPS_Template_Repository::instance()->get_by_id($this->template_id);
		}
		$schedule = !empty($trigger['schedule_id']) ? AIPS_Schedule_Repository::instance()->get_by_id($trigger['schedule_id']) : null;
		$policy = self::policy($template->subject_policy ?? array(), $schedule->schedule_subject_policy ?? array());
		$this->subject = trim((string) $context->get_topic());
		$this->origin = 'supplied';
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
		if (self::circular('' === $this->subject ? $prompt : '', $title)) {
			return new WP_Error('aips_subject_cycle', __('A prompt references its own result. Use {{subject}} in title prompts and remove subject or title references from subject prompts.', 'ai-post-scheduler'));
		}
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
		if (!$this->title) {
			$result = $generator->generate_subject_title($context, $this);
			if (is_wp_error($result)) {
				return $result;
			}
			$this->title = trim(sanitize_text_field($result), " \t\n\r\"'");
		}
		$validation = (new AIPS_Generation_Component_Validator())->validate_title($this->title, array('min_length' => 1));
		if (!$validation['valid']) {
			return new WP_Error('aips_invalid_title', __('The AI returned an invalid post title.', 'ai-post-scheduler'));
		}
		if ($history) {
			$history->record('info', 'Subject and title resolved', array('origin' => $this->origin, 'policy' => $policy, 'draft' => $this->draft));
		}
		return AIPS_Subject_Repository::save($this) ?: new WP_Error('aips_snapshot', __('Could not save generation values.', 'ai-post-scheduler'));
	}

	private function select($generator, $instructions, $policy, $history) {
		$check = !empty($policy['enabled']);
		$vectors = $rejected = array();
		for ($attempt = 1; $attempt <= $policy['attempts']; ++$attempt) {
			$recent = $check ? AIPS_Subject_Repository::recent($this->template_id, $policy['window'], $this->batch_key) : array();
			if (is_wp_error($recent)) {
				return $recent;
			}
			$avoid = array_merge($recent, $rejected);
			$result = $generator->generate_content($instructions . ($avoid ? "\nAvoid these prior subjects: " . wp_json_encode($avoid) : ''), array('conversation_turn' => false), 'subject');
			if (is_wp_error($result)) {
				return $result;
			}
			$candidate = sanitize_text_field($result);
			if ('' === $candidate || str_contains($candidate, '{{')) {
				return new WP_Error('aips_invalid_subject', __('The AI returned an invalid subject.', 'ai-post-scheduler'));
			}
			// Score outside the lock. A competing reservation invalidates the
			// whole ranking, including the least-similar fallback.
			$final = $attempt === $policy['attempts'];
			$choices = $final ? array_unique(array_merge($rejected, array($candidate))) : array($candidate);
			for ($pass = 0; $pass < 4; ++$pass) {
				$best = INF;
				foreach ($choices as $choice) {
					$method = 'local';
					$similarity = $this->score($choice, $recent, $vectors, $method);
					if ($similarity < $best) {
						$best = $similarity;
						$selected = $choice;
						$semantic = $method;
					}
				}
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
					$duplicate = $check && $best >= $policy['threshold'] / 100;
					$decision = !$duplicate ? 'unique' : ($final ? $policy['fallback'] : 'retry');
					if (!$check) {
						$decision = 'disabled';
					}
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
				if ('retry' === $decision) {
					$rejected[] = $candidate;
					continue 2;
				}
				if ('skip' === $decision) {
					return new WP_Error('aips_duplicate_subject', __('Post skipped because all suggested subjects were too similar.', 'ai-post-scheduler'));
				}
				return true;
			}
			return new WP_Error('aips_subject_busy', __('Another post is reserving a subject. Please retry.', 'ai-post-scheduler'));
		}
	}
}

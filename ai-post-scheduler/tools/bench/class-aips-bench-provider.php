<?php
/** Typed deterministic transport fixtures below the real AI service and resilience layer. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Provider implements AIPS_AI_Provider_Interface {
	protected array $scenario;
	private $sleeper;
	private $observer;
	private string $identity = '';
	private string $decision_identity = '';
	private array $counts = array();
	private array $calls = array();
	private float $started_at;
	private $elapsed;
	private ?AIPS_Bench_Http_Transport $http_transport = null;

	public function __construct(AIPS_Bench_Scenario $scenario, ?callable $sleeper = null, ?callable $observer = null, ?callable $elapsed = null) {
		$this->scenario = $scenario->to_array();
		$this->sleeper = $sleeper ?: static function ($milliseconds) { usleep($milliseconds * 1000); };
		$this->observer = $observer;
		$this->started_at = microtime(true);
		$this->elapsed = $elapsed ?: fn() => microtime(true) - $this->started_at;
		if ('http' === $this->scenario['ai']['transport']) {
			$this->http_transport = new AIPS_Bench_Http_Transport();
		}
	}

	public function get_id(): string { return 'aips_bench'; }
	public function get_label(): string { return 'AIPS Bench development fixture'; }
	public function is_available(): bool { return true; }
	public function get_unavailable_reason(): string { return ''; }
	public function supports_native_json(): bool { return true; }
	public function supports_embeddings(): bool { return true; }
	public function supports_conversation(): bool { return true; }
	public function set_identity(string $identity, ?string $decision_identity = null): void {
		$this->identity = $identity;
		$this->decision_identity = $decision_identity ?? $identity;
	}
	public function attempts(): array { return $this->calls; }

	private function random(string $key): float {
		return hexdec(substr(hash('sha256', $this->scenario['seed'] . ':' . $key), 0, 8)) / 4294967296;
	}

	/** Decisions are a pure function of seed/work/component/attempt, not process order. */
	public function decision(string $identity, string $component, int $attempt): array {
		$ai = $this->scenario['ai'];
		$permanent = $this->random($identity . ':permanent') < $ai['failures']['permanent_probability'];
		$transient_probability = $ai['failures']['permanent_probability'] >= 1 ? 0 : $ai['failures']['transient_probability'] / (1 - $ai['failures']['permanent_probability']);
		$transient = $this->random($identity . ':' . $component . ':' . $attempt . ':transient') < $transient_probability;
		$error = $permanent ? 'invalid_request_error' : ($transient ? 'server_error' : '');
		$latency = $ai['latency'];
		$slow = 'weighted' === $latency['distribution'] && $this->random($identity . ':' . $component . ':' . $attempt . ':slow') < $latency['slow_probability'];
		$range = $latency[$slow ? 'slow_ms' : 'fast_ms'];
		$ms = 'fixed' === $latency['distribution'] ? $range[0] : $range[0] + (int) floor($this->random($identity . ':' . $component . ':' . $attempt . ':duration') * ($range[1] - $range[0] + 1));
		return array('identity' => $identity, 'component' => $component, 'attempt' => $attempt, 'latency_ms' => $ms, 'error' => $error);
	}

	private function invoke(string $component): array {
		if ('' === $this->identity) {
			throw new RuntimeException('bench_context_missing: No owned work identity; external calls are forbidden.');
		}
		$key = $this->identity . ':' . $component;
		$attempt = ($this->counts[$key] ?? 0) + 1;
		$this->counts[$key] = $attempt;
		if (count($this->calls) >= $this->scenario['limits']['max_provider_attempts']) {
			throw new RuntimeException('invalid_request_error: Bench provider attempt safety ceiling reached.');
		}
		$decision = $this->decision($this->decision_identity, $component, $attempt);
		$decision['identity'] = $this->identity;
		$elapsed = call_user_func($this->elapsed);
		foreach ($this->scenario['ai']['incidents'] as $incident) {
			if ($elapsed >= $incident['start_seconds'] && $elapsed < $incident['start_seconds'] + $incident['duration_seconds'] && (!isset($incident['component']) || $incident['component'] === $component)) {
				$decision['error'] = $incident['error'];
			}
		}
		if ($this->http_transport) {
			$http = $this->http_transport->request($this->scenario['ai']['http']['url'], array('identity' => $this->identity, 'component' => $component, 'attempt' => $attempt), $this->scenario['ai']['http']['timeout_seconds']);
			$decision['http_status'] = (int) ($http['status'] ?? 0);
			if (!$http['ok']) {
				$decision['error'] = $http['error_code'] ?: 'server_error';
			}
		} else {
			call_user_func($this->sleeper, $decision['latency_ms']);
		}
		$this->calls[] = $decision;
		if ($this->observer) {
			call_user_func($this->observer, array_merge(array('event' => 'provider_attempt', 'at' => microtime(true)), $decision));
		}
		if ('' !== $decision['error']) {
			throw new RuntimeException($decision['error'] . ': Injected Bench fixture failure.');
		}
		return $decision;
	}

	public function generate_text(string $prompt, array $params): string {
		$type = $params['request_type'] ?? '';
		if (!is_string($type) || '' === $type) {
			throw new RuntimeException('invalid_request_error: Bench requires typed request metadata.');
		}
		$this->invoke($type);
		$suffix = substr(hash('sha256', $this->identity), 0, 12);
		switch ($type) {
			case 'title':
			case 'title_variants': return 'AIPS Bench ' . $suffix;
			case 'slug':
			case 'slug_variants': return 'aips-bench-' . $suffix;
			case 'excerpt':
			case 'excerpt_variants': return 'A practical fixture article for measuring WordPress generation load.';
			case 'post_metadata': return wp_json_encode($this->metadata($suffix));
			case 'content':
			case 'content_preview':
			case 'content_variants':
			case 'post_ai_variables':
				return '<h2>Practical guidance</h2><p>' . str_repeat('Useful fixture content for realistic database persistence and parsing. ', max(1, (int) ceil($this->scenario['workload']['article_words'] / 10))) . '</p>';
			default: throw new RuntimeException('invalid_request_error: Unsupported Bench text fixture type: ' . $type);
		}
	}

	private function metadata(string $suffix): array {
		return array('title' => 'AIPS Bench ' . $suffix, 'excerpt' => 'A practical generated fixture.', 'slug' => 'aips-bench-' . $suffix, 'meta_description' => 'A practical generated fixture.', 'tags' => array('Bench'), 'focus_keyword' => 'benchmark');
	}

	public function generate_json(?string $prompt, array $params): ?array {
		$type = $params['request_type'] ?? '';
		$this->invoke($type ?: 'json');
		if (in_array($type, array('post_metadata', 'author_topic_metadata', 'topic_metadata'), true)) {
			return $this->metadata(substr(hash('sha256', $this->identity), 0, 12));
		}
		throw new RuntimeException('invalid_request_error: Unsupported Bench JSON fixture type: ' . $type);
	}

	public function generate_image(string $prompt, array $params): string {
		$this->invoke('image');
		// A tiny local fixture; exercises decoding/persistence without external assets.
		return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jL1sAAAAASUVORK5CYII=';
	}

	public function generate_embedding(string $text, array $params): array {
		$this->invoke('embedding');
		$values = array();
		for ($i = 0; $i < $this->scenario['ai']['embedding_dimensions']; $i++) {
			$values[] = $this->random($text . ':embedding:' . $i) * 2 - 1;
		}
		return $values;
	}

	public function extract_error_code(string $message): string {
		$code = strstr($message, ':', true);
		return in_array($code, array('invalid_request_error', 'server_error', 'rate_limit_exceeded', 'timeout', 'empty_response', 'bench_context_missing'), true) ? $code : '';
	}
}

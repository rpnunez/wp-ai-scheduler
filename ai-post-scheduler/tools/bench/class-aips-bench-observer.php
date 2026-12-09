<?php
/** Bounded low-overhead event observer; no prompts or global query logging. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Observer {
	private string $path;
	private int $bytes = 0;
	private int $limit;
	private array $counts = array();
	private array $durations = array();

	public function __construct(string $artifact_dir, int $limit = 10485760) {
		if (!is_dir($artifact_dir) && !wp_mkdir_p($artifact_dir)) {
			throw new RuntimeException('Cannot create observer artifact directory.');
		}
		$this->path = rtrim($artifact_dir, '/\\') . '/traffic-events.jsonl';
		$this->limit = $limit;
	}

	public function record(array $event): void {
		$event = array('at' => microtime(true), 'kind' => sanitize_key((string) ($event['kind'] ?? 'event')), 'status' => (int) ($event['status'] ?? 0), 'duration_ms' => max(0, (float) ($event['duration_ms'] ?? 0)), 'route' => sanitize_text_field((string) ($event['route'] ?? '')));
		$line = wp_json_encode($event, JSON_UNESCAPED_SLASHES) . "\n";
		if ($this->bytes + strlen($line) > $this->limit) {
			throw new RuntimeException('Bench observer artifact budget exceeded.');
		}
		if (false === file_put_contents($this->path, $line, FILE_APPEND | LOCK_EX)) {
			throw new RuntimeException('Cannot append Bench observer event.');
		}
		$this->bytes += strlen($line);
		$key = $event['kind'] . ':' . $event['route'];
		$this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
		$this->durations[$key][] = (float) $event['duration_ms'];
	}

	public function sample(string $run_id): array {
		$quantiles = array();
		foreach ($this->durations as $dimension => $values) {
			sort($values, SORT_NUMERIC);
			$count = count($values);
			$quantiles[$dimension] = array(
				'samples' => $count,
				'min_samples_for_p95' => 20,
				'p50_ms' => $count ? $values[(int) floor(($count - 1) * 0.50)] : null,
				'p95_ms' => $count >= 20 ? $values[(int) floor(($count - 1) * 0.95)] : null,
				'verdict' => $count >= 20 ? 'measured' : 'inconclusive',
			);
		}
		return array('run_id' => $run_id, 'events' => array_sum($this->counts), 'by_dimension' => $this->counts, 'quantiles' => $quantiles, 'artifact' => $this->path, 'evidence' => $this->bytes ? 'recorded' : 'unavailable');
	}
}

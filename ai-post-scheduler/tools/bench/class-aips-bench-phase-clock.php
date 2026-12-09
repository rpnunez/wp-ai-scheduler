<?php
/** Monotonic lifecycle phase boundaries for warmup, baseline, load, drain, and cooldown. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Phase_Clock {
	private float $started;
	private array $windows;

	public function __construct(array $measurement, float $started) {
		$this->started = $started;
		$this->windows = array(
			'warmup' => max(0, (int) ($measurement['warmup_seconds'] ?? 0)),
			'baseline' => max(0, (int) ($measurement['baseline_seconds'] ?? 0)),
			'load' => 0,
			'drain' => 0,
			'cooldown' => max(0, (int) ($measurement['cooldown_seconds'] ?? 0)),
		);
	}

	public function phase(float $now, bool $draining = false): string {
		$elapsed = max(0, $now - $this->started);
		$warmup = $this->windows['warmup'];
		$baseline = $warmup + $this->windows['baseline'];
		if ($elapsed < $warmup) { return 'warmup'; }
		if ($elapsed < $baseline) { return 'baseline'; }
		return $draining ? 'drain' : 'load';
	}

	public function durations(): array {
		return $this->windows;
	}
}

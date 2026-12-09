<?php
/** Deterministic offline scorecard rendering for completed Bench runs. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Report {
	public function scorecard(string $run_id): array {
		$state = (new AIPS_Bench_Run_Store())->read($run_id);
		$summary = $state['summary'] ?? array();
		$correctness = $summary['correctness'] ?? array();
		$verdict = $summary['verdict'] ?? ('verified' === ($state['phase'] ?? '') ? 'pass' : 'inconclusive');
		if (!empty($state['infrastructure_error'])) {
			$verdict = 'aborted';
		}
		return array(
			'schema_version' => 1,
			'run_id' => $run_id,
			'verdict' => $verdict,
			'evidence_class' => $summary['evidence_class'] ?? 'unknown',
			'phase' => $state['phase'] ?? 'unknown',
			'scenario_hash' => $state['scenario_hash'] ?? '',
			'scenario' => array(
				'name' => $state['scenario']['name'] ?? '',
				'runner' => $state['scenario']['runner'] ?? '',
				'path' => $state['scenario']['workload']['path'] ?? '',
				'planned_posts' => AIPS_Bench_Scenario::from_array($state['scenario'])->total_posts(),
			),
			'correctness' => $correctness,
			'duration_seconds' => $summary['duration_seconds'] ?? null,
			'provider_attempts' => $state['provider_attempts'] ?? 0,
			'generation_sapis' => $summary['generation_sapis'] ?? array_keys($state['generation_sapis'] ?? array()),
			'website_capacity' => $summary['website_capacity'] ?? array('verdict' => 'unsupported', 'reason' => 'No traffic evidence was recorded.'),
			'resources' => $summary['resources'] ?? array('samples' => 0, 'evidence' => 'unavailable'),
			'traffic_metrics' => $summary['traffic_metrics'] ?? array('events' => 0, 'evidence' => 'unavailable'),
			'phase_windows_requested' => $summary['phase_windows_requested'] ?? array(),
			'infrastructure_error' => $state['infrastructure_error'] ?? null,
			'environment' => array(
				'wordpress' => $state['environment']['wordpress_version'] ?? get_bloginfo('version'),
				'php' => $state['environment']['php_sapi'] ?? PHP_SAPI,
				'backend' => $state['environment']['backend'] ?? '',
			),
		);
	}

	public function render(string $run_id, string $format = 'json'): string {
		if (!in_array(strtolower($format), array('json', 'csv', 'html'), true)) {
			throw new InvalidArgumentException('Unsupported report format. Use json, csv, or html.');
		}
		$data = $this->scorecard($run_id);
		switch (strtolower($format)) {
			case 'json':
				return wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
			case 'csv':
				$stream = fopen('php://temp', 'r+');
				fputcsv($stream, array('dimension', 'value'));
				foreach (array('run_id', 'verdict', 'evidence_class', 'phase', 'duration_seconds', 'provider_attempts') as $key) {
					fputcsv($stream, array($key, is_scalar($data[$key] ?? null) ? (string) $data[$key] : ''));
				}
				fputcsv($stream, array('correctness', wp_json_encode($data['correctness'])));
				fputcsv($stream, array('website_capacity', wp_json_encode($data['website_capacity'])));
				rewind($stream);
				$output = stream_get_contents($stream);
				fclose($stream);
				return $output;
			case 'html':
				$title = esc_html('AIPS Bench ' . $run_id);
				$rows = '';
				foreach (array('verdict', 'evidence_class', 'phase', 'duration_seconds', 'provider_attempts') as $key) {
					$rows .= '<tr><th>' . esc_html($key) . '</th><td>' . esc_html((string) ($data[$key] ?? '')) . '</td></tr>';
				}
				$rows .= '<tr><th>correctness</th><td><pre>' . esc_html(wp_json_encode($data['correctness'], JSON_PRETTY_PRINT)) . '</pre></td></tr>';
				return '<!doctype html><meta charset="utf-8"><title>' . $title . '</title><h1>' . $title . '</h1><table>' . $rows . '</table>';
			default:
				return '';
		}
	}

	public function compare(string $baseline_id, string $candidate_id): array {
		$baseline = $this->scorecard($baseline_id);
		$candidate = $this->scorecard($candidate_id);
		if ($baseline['scenario_hash'] !== $candidate['scenario_hash']) {
			return array('verdict' => 'inconclusive', 'reason' => 'Runs have incompatible scenario hashes.', 'baseline' => $baseline_id, 'candidate' => $candidate_id);
		}
		return array('verdict' => 'comparable', 'baseline' => $baseline_id, 'candidate' => $candidate_id, 'duration_delta_seconds' => ($candidate['duration_seconds'] ?? 0) - ($baseline['duration_seconds'] ?? 0), 'provider_attempt_delta' => $candidate['provider_attempts'] - $baseline['provider_attempts'], 'baseline' => $baseline, 'candidate' => $candidate);
	}
}

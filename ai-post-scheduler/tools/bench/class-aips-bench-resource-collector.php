<?php
/** Optional low-overhead process/resource samples; unavailable metrics remain null. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Resource_Collector {
	private array $samples = array();

	public function sample(string $phase): array {
		$sample = array(
			'at' => microtime(true),
			'phase' => sanitize_key($phase),
			'php_memory_bytes' => memory_get_usage(true),
			'php_peak_memory_bytes' => memory_get_peak_usage(true),
			'process_cpu_user_seconds' => null,
			'process_cpu_system_seconds' => null,
			'load_average_1m' => null,
		);
		if (function_exists('getrusage')) {
			$usage = getrusage();
			$sample['process_cpu_user_seconds'] = (($usage['ru_utime.tv_sec'] ?? 0) + (($usage['ru_utime.tv_usec'] ?? 0) / 1000000));
			$sample['process_cpu_system_seconds'] = (($usage['ru_stime.tv_sec'] ?? 0) + (($usage['ru_stime.tv_usec'] ?? 0) / 1000000));
		}
		if (function_exists('sys_getloadavg')) {
			$load = sys_getloadavg();
			$sample['load_average_1m'] = isset($load[0]) ? (float) $load[0] : null;
		}
		$this->samples[] = $sample;
		return $sample;
	}

	public function summary(): array {
		if (!$this->samples) {
			return array('samples' => 0, 'peak_php_memory_bytes' => null, 'cpu_user_seconds' => null, 'cpu_system_seconds' => null, 'load_average_1m' => null);
		}
		$last = $this->samples[count($this->samples) - 1];
		return array(
			'samples' => count($this->samples),
			'peak_php_memory_bytes' => max(array_column($this->samples, 'php_peak_memory_bytes')),
			'cpu_user_seconds' => $last['process_cpu_user_seconds'],
			'cpu_system_seconds' => $last['process_cpu_system_seconds'],
			'load_average_1m' => $last['load_average_1m'],
		);
	}
}

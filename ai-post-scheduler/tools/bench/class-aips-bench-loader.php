<?php
/** Installs an explicitly owned development-only MU loader for independent cron requests. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Loader {
	public function ensure(string $run_id, ?string $directory = null): array {
		$directory = $directory ?? WPMU_PLUGIN_DIR;
		if (!is_dir($directory) && !wp_mkdir_p($directory)) {
			throw new RuntimeException('Cannot create the development MU-loader directory.');
		}
		$path = rtrim($directory, '/\\') . '/aips-bench-development.php';
		$bootstrap = var_export(__DIR__ . '/bootstrap.php', true);
		$content = "<?php\n/** AIPS_BENCH_DEVELOPMENT_LOADER_V1 */\nif (!defined('ABSPATH')) { exit; }\nrequire_once " . $bootstrap . ";\nadd_action('plugins_loaded', static function () {\n\tif (!class_exists('AIPS_AI_Provider_Factory')) { return; }\n\tif (is_callable(array('AIPS_Bench_Runtime', 'boot_development_site'))) {\n\t\tAIPS_Bench_Runtime::boot_development_site();\n\t} else {\n\t\tadd_filter('aips_ai_provider_override', static function () { return new AIPS_Bench_Blocked_Provider(); }, PHP_INT_MAX);\n\t}\n\tadd_action('aips_bench_process_bulk', static function (\$run_id) { (new AIPS_Bench_Bulk_Dispatcher())->dispatch((string) \$run_id); }, 10, 1);\n}, 6);\n";
		$hash = hash('sha256', $content);
		$created = !file_exists($path);
		if (!$created && (!is_file($path) || !hash_equals($hash, hash_file('sha256', $path)))) {
			throw new RuntimeException('A foreign MU-loader file occupies the Bench path; refusing to overwrite it.');
		}
		$record = array('path' => $path, 'sha256' => $hash, 'created' => $created);
		(new AIPS_Bench_Run_Store())->mutate($run_id, static function ($state) use ($record) { $state['mu_loader'] = $record; return $state; });
		if ($created) {
			$stream = @fopen($path, 'x');
			if (!$stream) {
				throw new RuntimeException('Development loader path changed concurrently; refusing to overwrite it.');
			}
			try {
				if (fwrite($stream, $content) !== strlen($content)) {
					throw new RuntimeException('Incomplete development loader write; inspect the recorded path.');
				}
			} finally {
				fclose($stream);
			}
		}
		return $record;
	}

	public function remove(string $run_id): void {
		$state = (new AIPS_Bench_Run_Store())->read($run_id);
		if (!empty($state['workers'])) {
			throw new RuntimeException('Workers have not quiesced; retain the blocking development loader.');
		}
		$record = $state['mu_loader'] ?? null;
		if (!$record || !$record['created'] || !file_exists($record['path'])) {
			return;
		}
		if (!is_file($record['path']) || !hash_equals($record['sha256'], hash_file('sha256', $record['path']))) {
			throw new RuntimeException('Development loader changed; refusing to remove a foreign file.');
		}
		if (!unlink($record['path'])) {
			throw new RuntimeException('Cannot remove owned development loader.');
		}
	}
}

<?php
/** WP-CLI input boundary; scenario resolution is pure and independently testable. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Command {
	/** Register explicit entrypoints so internal public helpers never become CLI commands. */
	public static function register(): void {
		$command = new self();
		WP_CLI::add_command('aips bench presets', array($command, 'presets'));
		WP_CLI::add_command('aips bench validate', array($command, 'validate'), array(
			'synopsis' => '[--preset=<name>] [--scenario=<path>] [--seed=<number>] [--runner=<runner>] [--templates=<number>] [--schedules=<number>] [--posts-per-schedule=<number>] [--authors=<number>] [--topics-per-author=<number>] [--mode=<mode>] [--backend=<backend>]',
		));
		WP_CLI::add_command('aips bench run', array($command, 'run'), array('synopsis' => '[--preset=<name>] [--scenario=<path>] [--seed=<number>] [--runner=<runner>] [--templates=<number>] [--schedules=<number>] [--posts-per-schedule=<number>] [--mode=<mode>] [--backend=<backend>] [--output-dir=<path>] [--dry-run]'));
		WP_CLI::add_command('aips bench status', array($command, 'status'), array('synopsis' => '<run-id>'));
		WP_CLI::add_command('aips bench stop', array($command, 'stop'), array('synopsis' => '<run-id>'));
		WP_CLI::add_command('aips bench cleanup', array($command, 'cleanup'), array('synopsis' => '<run-id> [--dry-run]'));
		WP_CLI::add_command('aips bench report', array($command, 'report'), array('synopsis' => '<run-id> [--format=<json|csv|html>]'));
		WP_CLI::add_command('aips bench compare', array($command, 'compare'), array('synopsis' => '<baseline-run-id> <candidate-run-id>'));
	}

	public static function resolve_scenario(array $args): AIPS_Bench_Scenario {
		$allowed = array('preset', 'scenario', 'seed', 'runner', 'templates', 'schedules', 'posts-per-schedule', 'authors', 'topics-per-author', 'mode', 'backend', 'dry-run', 'output-dir');
		if (array_diff(array_keys($args), $allowed)) {
			throw new InvalidArgumentException('Unknown Bench option: ' . implode(', ', array_diff(array_keys($args), $allowed)));
		}
		$preset_name = $args['preset'] ?? 'ci-smoke';
		if (!is_string($preset_name) || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $preset_name)) {
			throw new InvalidArgumentException('Invalid preset name.');
		}
		$preset = self::read_json(__DIR__ . '/presets/' . $preset_name . '.json');
		$file = isset($args['scenario']) ? self::read_json($args['scenario']) : array();
		$overrides = array();
		foreach (array('seed', 'templates', 'schedules', 'posts-per-schedule', 'authors', 'topics-per-author') as $key) {
			if (!isset($args[$key])) {
				continue;
			}
			if (!is_scalar($args[$key]) || !preg_match('/^\d{1,9}$/D', (string) $args[$key])) {
				throw new InvalidArgumentException('Expected a bounded integer for --' . $key);
			}
			if ('seed' === $key) {
				$overrides['seed'] = (int) $args[$key];
			} else {
				$overrides['workload'][str_replace('-', '_', $key)] = (int) $args[$key];
			}
		}
		foreach (array('mode', 'backend') as $key) {
			if (isset($args[$key])) {
				$overrides['execution'][$key] = $args[$key];
			}
		}
		if (isset($args['runner'])) {
			$overrides['runner'] = $args['runner'];
		}
		return AIPS_Bench_Scenario::resolve($preset, $file, $overrides);
	}

	private static function read_json(string $path): array {
		if (!is_file($path) || !is_readable($path) || filesize($path) > 1048576) {
			throw new InvalidArgumentException('Scenario/preset file is missing, unreadable, or exceeds one megabyte.');
		}
		try {
			$value = json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
		} catch (JsonException $error) {
			throw new InvalidArgumentException('Invalid scenario JSON: ' . $error->getMessage());
		}
		if (!is_array($value)) {
			throw new InvalidArgumentException('Scenario root must be an object.');
		}
		return $value;
	}

	/** List bundled scenario presets. */
	public function presets($args, $assoc_args): void {
		foreach (glob(__DIR__ . '/presets/*.json') as $file) {
			WP_CLI::line(basename($file, '.json'));
		}
	}

	/** Validate a scenario without creating data. */
	public function validate($args, $assoc_args): void {
		try {
			WP_CLI::line(wp_json_encode(self::resolve_scenario($assoc_args)->to_array(), JSON_PRETTY_PRINT));
		} catch (Throwable $error) {
			WP_CLI::error($error->getMessage(), false);
			WP_CLI::halt(2);
		}
	}

	/** Run a finite local workload, or preview it without creating data. */
	public function run($args, $assoc_args): void {
		try {
			$assoc_args = array_merge(array('preset' => 'local-canary'), $assoc_args);
			$scenario = self::resolve_scenario($assoc_args);
			$runner = new AIPS_Bench_Local_Runner($assoc_args['output-dir'] ?? null);
			if (isset($assoc_args['dry-run'])) {
				WP_CLI::line(wp_json_encode(array('scenario' => $scenario->to_array(), 'preflight' => $runner->preflight($scenario)), JSON_PRETTY_PRINT));
				return;
			}
			$result = $runner->run($scenario);
		} catch (Throwable $error) {
			WP_CLI::error($error->getMessage(), false);
			WP_CLI::halt(2);
			return;
		}
		WP_CLI::line(wp_json_encode($result, JSON_PRETTY_PRINT));
		if (!empty($result['exit_code'])) { WP_CLI::halt($result['exit_code']); }
	}

	/** Inspect a run without exposing credentials or full fixture payloads. */
	public function status($args, $assoc_args): void {
		try {
			$state = (new AIPS_Bench_Run_Store())->read($args[0]);
			WP_CLI::line(wp_json_encode(array('run_id' => $state['run_id'], 'phase' => $state['phase'], 'heartbeat_at' => $state['heartbeat_at'], 'stop_requested' => $state['stop_requested'], 'active_workers' => count($state['workers'] ?? array()), 'provider_attempts' => $state['provider_attempts'] ?? 0, 'last_provider_event' => $state['last_provider_event'] ?? null, 'summary' => $state['summary'] ?? null, 'infrastructure_error' => $state['infrastructure_error'] ?? null), JSON_PRETTY_PRINT));
		} catch (Throwable $error) { WP_CLI::error($error->getMessage()); }
	}

	/** Stop new admissions; running owned calls remain guarded until they finish. */
	public function stop($args, $assoc_args): void {
		try {
			$id = $args[0];
			(new AIPS_Bench_Run_Store())->mutate($id, static function ($state) { $state['stop_requested'] = true; $state['phase'] = 'stopping'; return $state; });
			$fixtures = (new AIPS_Bench_Fixture_Manager())->owned($id);
			foreach ($fixtures['schedules'] as $schedule_id) { (new AIPS_Schedule_Repository())->update($schedule_id, array('is_active' => 0)); }
			$this->status($args, $assoc_args);
		} catch (Throwable $error) { WP_CLI::error($error->getMessage()); }
	}

	/** Remove only a specific run's owned data after workers have quiesced. */
	public function cleanup($args, $assoc_args): void {
		try {
			$dry_run = isset($assoc_args['dry-run']);
			$result = (new AIPS_Bench_Fixture_Manager())->cleanup($args[0], $dry_run);
			if (!$dry_run) { (new AIPS_Bench_Loader())->remove($args[0]); }
			WP_CLI::line(wp_json_encode($result, JSON_PRETTY_PRINT));
		} catch (Throwable $error) {
			WP_CLI::error($error->getMessage(), false);
			WP_CLI::halt(4);
		}
	}

	/** Show the stored functional scorecard. HTML/comparison are added by the reporting phase. */
	public function report($args, $assoc_args): void {
		try {
			$format = isset($assoc_args['format']) ? (string) $assoc_args['format'] : 'json';
			WP_CLI::line((new AIPS_Bench_Report())->render($args[0], $format));
		} catch (Throwable $error) { WP_CLI::error($error->getMessage()); }
	}

	/** Compare compatible persisted scorecards without rerunning either workload. */
	public function compare($args, $assoc_args): void {
		try {
			WP_CLI::line(wp_json_encode((new AIPS_Bench_Report())->compare($args[0], $args[1]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
		} catch (Throwable $error) { WP_CLI::error($error->getMessage()); }
	}
}

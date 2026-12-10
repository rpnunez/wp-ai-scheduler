<?php
/** Owns one child process; array arguments avoid shell interpretation on Windows and Unix. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Bench_Process {
	private $handle = null;
	private array $pipes = array();
	private string $stdout = '';
	private string $stderr = '';
	private ?int $exit_code = null;

	public function start(array $command, array $environment = array(), bool $capture_output = true): void {
		if ($this->handle || !$command || !function_exists('proc_open')) {
			throw new RuntimeException('Bench process launch is unavailable or already active.');
		}
		$options = array('bypass_shell' => true);
		if ($environment) {
			$inherited_environment = getenv();
			$options['env'] = array_merge(is_array($inherited_environment) ? $inherited_environment : array(), $environment);
		}
		$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
		$descriptors = $capture_output
			? array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'))
			: array(0 => array('pipe', 'r'), 1 => array('file', $null, 'a'), 2 => array('file', $null, 'a'));
		$this->handle = proc_open($command, $descriptors, $this->pipes, null, null, $options);
		if (!is_resource($this->handle)) {
			$this->handle = null;
			throw new RuntimeException('Could not launch owned Bench child.');
		}
		fclose($this->pipes[0]);
		unset($this->pipes[0]);
		if ($capture_output) {
			stream_set_blocking($this->pipes[1], false);
			stream_set_blocking($this->pipes[2], false);
		}
	}

	public function is_running(): bool {
		if (!is_resource($this->handle)) {
			return false;
		}
		$this->drain();
		$status = proc_get_status($this->handle);
		if (!$status['running'] && $status['exitcode'] >= 0) {
			$this->exit_code = (int) $status['exitcode'];
		}
		return (bool) $status['running'];
	}

	private function drain(): void {
		if (isset($this->pipes[1])) {
			$this->stdout .= stream_get_contents($this->pipes[1]);
			$this->stderr .= stream_get_contents($this->pipes[2]);
		}
		if (strlen($this->stdout) + strlen($this->stderr) > 1048576) {
			proc_terminate($this->handle);
			throw new RuntimeException('Owned child exceeded the one-megabyte output budget.');
		}
	}

	public function finish(int $timeout_seconds = 30): array {
		$deadline = microtime(true) + $timeout_seconds;
		while ($this->is_running()) {
			if (microtime(true) >= $deadline) {
				proc_terminate($this->handle);
				$this->reap_after_termination();
				throw new RuntimeException('Owned child timed out; termination requested.');
			}
			usleep(10000);
		}
		$this->drain();
		foreach ($this->pipes as $pipe) {
			fclose($pipe);
		}
		$this->pipes = array();
		if (is_resource($this->handle)) {
			$closed_code = proc_close($this->handle);
			if (null === $this->exit_code) {
				$this->exit_code = $closed_code;
			}
		}
		$this->handle = null;
		return array('exit_code' => $this->exit_code, 'stdout' => $this->stdout, 'stderr' => $this->stderr);
	}

	/** Reap a timed-out child so a failed run cannot retain a zombie or stale handle. */
	private function reap_after_termination(): void {
		$deadline = microtime(true) + 5;
		while (is_resource($this->handle) && $this->is_running() && microtime(true) < $deadline) {
			usleep(10000);
		}
		$this->drain();
		foreach ($this->pipes as $pipe) {
			if (is_resource($pipe)) {
				fclose($pipe);
			}
		}
		$this->pipes = array();
		if (is_resource($this->handle)) {
			$closed_code = proc_close($this->handle);
			if (null === $this->exit_code && $closed_code >= 0) {
				$this->exit_code = $closed_code;
			}
		}
		$this->handle = null;
	}

	public function terminate(): void {
		if (is_resource($this->handle) && $this->is_running()) {
			proc_terminate($this->handle);
		}
	}

	public function __destruct() {
		$this->terminate();
	}
}

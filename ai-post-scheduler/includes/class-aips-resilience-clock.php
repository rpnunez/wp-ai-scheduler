<?php
/** Default resilience timing; tests may substitute a clock without bypassing backoff. */
if (!defined('ABSPATH')) {
	exit;
}

class AIPS_Resilience_Clock {
	public function now(): int {
		return AIPS_DateTime::now()->timestamp();
	}

	public function sleep(int $seconds): void {
		if ($seconds > 0) {
			sleep($seconds);
		}
	}
}

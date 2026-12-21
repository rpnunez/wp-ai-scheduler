<?php
/**
 * Fixture for Thursday magic-number signals.
 */

class AIPS_Magic {

	/**
	 * Pauses.
	 *
	 * @return void
	 */
	public function pause() {
		sleep(7);
	}

	/**
	 * Hex and legacy octal literals.
	 *
	 * @return int
	 */
	public function pause_hex() {
		sleep(0x10);
		$mask = 0xffff;
		$legacy = 010;
		return $mask + $legacy;
	}

	/**
	 * Binary, explicit octal, and underscore literals.
	 *
	 * @return int
	 */
	public function pause_bases() {
		$bin = 0b1010;
		$oct = 0o17;
		$sep = 1_000;
		return $bin + $oct + $sep;
	}
}

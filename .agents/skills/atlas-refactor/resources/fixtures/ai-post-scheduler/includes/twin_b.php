<?php
/**
 * Fixture twin with a different method name than twin_a.php.
 */

class AIPS_Twin_B {

	/**
	 * Ten-line body shared with the other twin.
	 *
	 * @return int
	 */
	private function beta_copy() {
		$a = 1;
		$b = 2;
		$c = $b + $a;
		$d = $a + $c;
		$e = $b + $d;
		$f = $c + $e;
		$g = $d + $f;
		$h = $e + $g;
		$i = $f + $h;
		return $i + $a;
	}
}

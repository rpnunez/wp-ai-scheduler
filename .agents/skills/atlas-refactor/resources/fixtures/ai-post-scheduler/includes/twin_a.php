<?php
/**
 * Fixture twin with a different method name than twin_b.php.
 */

class AIPS_Twin_A {

	/**
	 * Ten-line body shared with the other twin.
	 *
	 * @return int
	 */
	private function alpha_copy() {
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

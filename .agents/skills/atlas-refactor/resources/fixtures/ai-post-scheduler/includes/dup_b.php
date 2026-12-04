<?php
/**
 * Fixture twin B for Sunday duplicate-body detection.
 */

class AIPS_Dup_B {

	/**
	 * Ten-line body shared with the other twin.
	 *
	 * @return int
	 */
	private function shared_work() {
		$a = 1;
		$b = 2;
		$c = $a + $b;
		$d = $c + $a;
		$e = $d + $b;
		$f = $e + $c;
		$g = $f + $d;
		$h = $g + $e;
		$i = $h + $f;
		return $i;
	}
}

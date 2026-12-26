<?php
/**
 * Ensure templates reuse the shared interval calculator logic.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Templates_Interval extends WP_UnitTestCase {

	public function test_calculate_next_run_matches_interval_calculator() {
		$templates = new AIPS_Templates();
		$calculator = new AIPS_Interval_Calculator();

		// Both sides work in UTC Unix timestamps. The template stats need the
		// occurrence strictly after the base time (see calculate_next_run()).
		$base_time   = time();
		$frequencies = array('hourly', 'monthly', 'every_wednesday');

		foreach ($frequencies as $frequency) {
			$template_next = $this->invoke_private_method($templates, 'calculate_next_run', array($frequency, $base_time));
			$expected_next = (int) $calculator->calculate_next_occurrence_after($frequency, $base_time, $base_time + 1);

			$this->assertSame($expected_next, $template_next, $frequency);
			$this->assertGreaterThan($base_time, $template_next, $frequency);
		}
	}

	private function invoke_private_method($object, $method, $args = array()) {
		$reflection = new ReflectionMethod($object, $method);
		$reflection->setAccessible(true);

		return $reflection->invokeArgs($object, $args);
	}
}

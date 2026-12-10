<?php
/** Explicit development harness loader; never included by normal frontend bootstrap. */
if (!defined('ABSPATH')) {
	exit;
}

spl_autoload_register(static function ($class) {
	if (0 !== strpos($class, 'AIPS_Bench_')) {
		return;
	}
	$file = __DIR__ . '/class-' . str_replace('_', '-', strtolower($class)) . '.php';
	$files = array($file, __DIR__ . '/paths/class-' . str_replace('_', '-', strtolower($class)) . '.php', __DIR__ . '/paths/interface-' . str_replace('_', '-', strtolower($class)) . '.php');
	foreach ($files as $candidate) {
		if (is_file($candidate)) {
			require_once $candidate;
			return;
		}
	}
});

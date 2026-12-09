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
	if (is_file($file)) {
		require_once $file;
	}
});

<?php
/**
 * Plugin Name: AIPS Perf Recorder (dev only)
 * Description: Appends one JSON line per request (query counts, AIPS attribution, writes, duplicates, timing, memory) to wp-content/aips-perf/requests.jsonl. Requires SAVEQUERIES (Query Monitor's db.php drop-in enables it).
 *
 * Install: copy to wp-content/mu-plugins/. Never ship to production.
 * Tag a request with the X-AIPS-Perf-Label header (the Playwright runner does this).
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!defined('SAVEQUERIES')) {
	define('SAVEQUERIES', true);
}

$GLOBALS['aips_perf_phases'] = array();
$aips_perf_start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
foreach (array('plugins_loaded', 'init', 'wp_loaded', 'admin_init', 'current_screen') as $aips_perf_hook) {
	add_action($aips_perf_hook, static function () use ($aips_perf_hook, $aips_perf_start) {
		$GLOBALS['aips_perf_phases'][$aips_perf_hook] = round((microtime(true) - $aips_perf_start) * 1000, 1);
	}, PHP_INT_MAX);
}

add_action('shutdown', static function () use ($aips_perf_start) {
	global $wpdb;

	if (defined('WP_CLI') && WP_CLI && empty($_SERVER['AIPS_PERF_CLI'])) {
		return;
	}

	$queries = is_array($wpdb->queries ?? null) ? $wpdb->queries : array();
	$is_aips = static function ($caller) {
		return false !== stripos($caller, 'aips') || false !== stripos($caller, 'ai-post-scheduler');
	};

	$total = 0;
	$aips = 0;
	$aips_time = 0.0;
	$total_time = 0.0;
	$writes = array();
	$by_caller = array();
	$sql_counts = array();
	$slow = array();

	foreach ($queries as $q) {
		$sql = (string) $q[0];
		$time = (float) $q[1];
		$caller = (string) $q[2];
		$total++;
		$total_time += $time;
		$mine = $is_aips($caller);

		if ($mine) {
			$aips++;
			$aips_time += $time;
			$parts = array_map('trim', explode(',', $caller));
			$key = '';
			foreach (array_reverse($parts) as $p) {
				if (false !== stripos($p, 'aips')) {
					$key = $p;
					break;
				}
			}
			$key = $key ?: end($parts);
			$by_caller[$key] = ($by_caller[$key] ?? array('n' => 0, 'ms' => 0.0));
			$by_caller[$key]['n']++;
			$by_caller[$key]['ms'] += $time * 1000;

			$norm = preg_replace('/\s+/', ' ', trim($sql));
			$sql_counts[$norm] = ($sql_counts[$norm] ?? 0) + 1;
			$slow[] = array('ms' => round($time * 1000, 2), 'caller' => $key, 'sql' => substr($norm, 0, 4000));
		}

		if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\s+(?:INTO\s+|IGNORE\s+)?`?([\w]+)`?/i', $sql, $m) && $mine) {
			$tbl = strtolower($m[1]) . ':' . $m[2];
			$writes[$tbl] = ($writes[$tbl] ?? 0) + 1;
		}
	}

	usort($slow, static function ($a, $b) {
		return $b['ms'] <=> $a['ms'];
	});
	uasort($by_caller, static function ($a, $b) {
		return $b['n'] <=> $a['n'];
	});

	$dupes = array();
	foreach ($sql_counts as $sql => $n) {
		if ($n > 1) {
			$dupes[] = array('n' => $n, 'sql' => substr($sql, 0, 200));
		}
	}
	usort($dupes, static function ($a, $b) {
		return $b['n'] <=> $a['n'];
	});

	$callers = array();
	foreach (array_slice($by_caller, 0, 15, true) as $k => $v) {
		$callers[] = array('caller' => $k, 'n' => $v['n'], 'ms' => round($v['ms'], 2));
	}

	$included_files = get_included_files();
	$aips_included  = 0;
	foreach ($included_files as $inc_file) {
		if (false !== stripos($inc_file, 'ai-post-scheduler')) {
			$aips_included++;
		}
	}
	$phases             = is_array($GLOBALS['aips_perf_phases'] ?? null) ? $GLOBALS['aips_perf_phases'] : array();
	$phases['shutdown'] = round((microtime(true) - $aips_perf_start) * 1000, 1);

	$record = array(
		'ts'                  => gmdate('c'),
		'label'               => isset($_SERVER['HTTP_X_AIPS_PERF_LABEL']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_AIPS_PERF_LABEL'])) : '',
		'method'              => $_SERVER['REQUEST_METHOD'] ?? 'CLI',
		'uri'                 => $_SERVER['REQUEST_URI'] ?? '',
		'ajax_action'         => isset($_REQUEST['action']) && wp_doing_ajax() ? sanitize_key($_REQUEST['action']) : '',
		'case'                => isset($_REQUEST['case']) ? sanitize_key($_REQUEST['case']) : '',
		'wall_ms'             => round((microtime(true) - $aips_perf_start) * 1000, 1),
		'peak_mb'             => round(memory_get_peak_usage(true) / 1048576, 1),
		'included_files'      => count($included_files),
		'aips_included_files' => $aips_included,
		'phases_ms'           => $phases,
		'q_total'             => $total,
		'q_total_ms'          => round($total_time * 1000, 1),
		'q_aips'              => $aips,
		'q_aips_ms'           => round($aips_time * 1000, 1),
		'aips_writes'         => $writes,
		'top_callers'         => $callers,
		'duplicates'          => array_slice($dupes, 0, 10),
		'slowest'             => array_slice($slow, 0, 10),
	);

	$dir = WP_CONTENT_DIR . '/aips-perf';
	if (!is_dir($dir)) {
		wp_mkdir_p($dir);
	}
	// The log holds full request URIs and SQL text: never serve it over HTTP.
	if (!is_file($dir . '/.htaccess')) {
		@file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n");
	}
	if (!is_file($dir . '/index.php')) {
		@file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
	}
	@file_put_contents($dir . '/requests.jsonl', wp_json_encode($record) . "\n", FILE_APPEND | LOCK_EX);
}, PHP_INT_MAX);

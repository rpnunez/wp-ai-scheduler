<?php
/**
 * Read-only dead-code scanner for the ai-post-scheduler plugin.
 *
 * Usage (from the repository root):
 *   php scripts/dead-code-scan.php                 # candidates with no production references
 *   php scripts/dead-code-scan.php --test-only     # also list symbols used only by tests
 *   php scripts/dead-code-scan.php <plugin_dir> <repo_root> [--test-only]
 *
 * Method: tokenizes every production PHP file (ai-post-scheduler.php, includes/,
 * templates/) with token_get_all(), so comments are ignored, and records each
 * class, interface, trait, method, function and class constant declaration. It
 * then counts every identifier (and every word inside string literals) across
 * production code, tests/, assets/js/ and bin/, scripts/, config/, tools/.
 * A symbol is a candidate when its name never appears in production code
 * outside its own declaration.
 *
 * Matching is by name only, so it is conservative: a name shared with anything
 * that is called counts as used. Callbacks registered as strings (hooks,
 * array($this, 'method')) count as references.
 *
 * A candidate is NOT proof of dead code. Verify each one before removing it.
 * Known false-positive patterns:
 *   - WP_List_Table callbacks (column_*, column_default, extra_tablenav,
 *     display_tablenav, ...) are called by WordPress core by building the name
 *     at runtime.
 *   - Getters reached through built names, e.g. 'get_' . $field
 *     (AIPS_Job_Record::get_started_at via AIPS_Background_Jobs_Controller).
 *   - Methods declared on an interface or abstract parent, or that other
 *     plugins may call on objects passed out through do_action/apply_filters.
 *   - Public functions meant for themes (aips_get_related_posts(), ...).
 *   - Constants whose string values are also stored in the database.
 *
 * Output columns: kind, visibility, symbol, then reference counts in tests,
 * JS and other tooling, then the declaration's file:line (relative to the
 * plugin directory). The summary line goes to STDERR.
 */
$args      = array_values(array_filter(array_slice($argv, 1), function ($a) { return $a !== '--test-only'; }));
$test_only = in_array('--test-only', $argv, true);
$root      = rtrim($args[1] ?? dirname(__DIR__), '/\\');
$plugin    = rtrim($args[0] ?? $root . '/ai-post-scheduler', '/\\');
if (!is_dir("$plugin/includes")) {
	fwrite(STDERR, "Plugin directory not found: $plugin\n");
	exit(2);
}

function files_in($dir, $ext) {
	$out = array();
	if (!is_dir($dir)) return $out;
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $f) {
		$p = str_replace('\\', '/', $f->getPathname());
		if (strpos($p, '/vendor/') !== false || strpos($p, '/node_modules/') !== false) continue;
		if (substr($p, -strlen($ext)) === $ext) $out[] = $p;
	}
	sort($out);
	return $out;
}

$prod = array_merge(array("$plugin/ai-post-scheduler.php"), files_in("$plugin/includes", '.php'), files_in("$plugin/templates", '.php'));
$test = files_in("$plugin/tests", '.php');
$js   = files_in("$plugin/assets/js", '.js');
$other = array_merge(files_in("$plugin/bin", '.php'), files_in("$root/scripts", '.py'), files_in("$root/scripts", '.sh'), files_in("$plugin/config", '.php'), files_in("$plugin/tools", '.php'));

$decls = array(); // list of [kind, class, name, file, line, vis]
$declpos = array(); // "file:tokenIndex" => true
$counts = array('prod' => array(), 'test' => array(), 'js' => array(), 'other' => array());

function bump(&$arr, $name) { $k = strtolower($name); $arr[$k] = ($arr[$k] ?? 0) + 1; }

function scan_php($file, $bucket, $record_decls) {
	global $decls, $counts, $plugin;
	$toks = token_get_all(file_get_contents($file));
	$rel = substr($file, strlen($plugin) + 1);
	$n = count($toks);
	$class = null; $depth = 0; $classDepth = -1; $skip = array();
	for ($i = 0; $i < $n; $i++) {
		$t = $toks[$i];
		if (!is_array($t)) {
			if ($t === '{') $depth++;
			if ($t === '}') { $depth--; if ($class !== null && $depth === $classDepth) { $class = null; $classDepth = -1; } }
			continue;
		}
		list($id, $text, $line) = $t;
		if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; continue; }
		if ($id === T_COMMENT || $id === T_DOC_COMMENT || $id === T_WHITESPACE) continue;
		// declarations
		if (in_array($id, array(T_CLASS, T_INTERFACE, T_TRAIT), true)) {
			// skip ::class
			$prev = $i - 1; while ($prev >= 0 && is_array($toks[$prev]) && $toks[$prev][0] === T_WHITESPACE) $prev--;
			if ($prev >= 0 && is_array($toks[$prev]) && $toks[$prev][0] === T_DOUBLE_COLON) continue;
			$j = $i + 1; while ($j < $n && is_array($toks[$j]) && $toks[$j][0] === T_WHITESPACE) $j++;
			if ($j < $n && is_array($toks[$j]) && $toks[$j][0] === T_STRING) {
				$class = $toks[$j][1]; $classDepth = $depth; $skip[$j] = true;
				if ($record_decls) $decls[] = array('class', $class, $class, $rel, $toks[$j][2], '');
			}
			continue;
		}
		if ($id === T_FUNCTION) {
			$j = $i + 1; while ($j < $n && is_array($toks[$j]) && in_array($toks[$j][0], array(T_WHITESPACE), true)) $j++;
			if ($j < $n && $toks[$j] === '&') { $j++; while (is_array($toks[$j]) && $toks[$j][0] === T_WHITESPACE) $j++; }
			if ($j < $n && is_array($toks[$j]) && $toks[$j][0] === T_STRING) {
				$skip[$j] = true;
				if ($record_decls) {
					$vis = 'public';
					for ($k = $i - 1; $k >= 0 && $k > $i - 12; $k--) {
						if (!is_array($toks[$k])) break;
						if ($toks[$k][0] === T_PRIVATE) { $vis = 'private'; break; }
						if ($toks[$k][0] === T_PROTECTED) { $vis = 'protected'; break; }
						if ($toks[$k][0] === T_PUBLIC) break;
					}
					$decls[] = array($class !== null && $depth === $classDepth + 1 ? 'method' : 'function', $class, $toks[$j][1], $rel, $toks[$j][2], $vis);
				}
			}
			continue;
		}
		if ($id === T_CONST && $class !== null) {
			$j = $i + 1;
			while ($j < $n && $toks[$j] !== ';') {
				if (is_array($toks[$j]) && $toks[$j][0] === T_STRING) {
					// const NAME = ... ; NAME followed by '='
					$k = $j + 1; while (is_array($toks[$k]) && $toks[$k][0] === T_WHITESPACE) $k++;
					if ($toks[$k] === '=') { $skip[$j] = true; if ($record_decls) $decls[] = array('const', $class, $toks[$j][1], $rel, $toks[$j][2], ''); }
				}
				$j++;
			}
			continue;
		}
		if ($id === T_STRING && !isset($skip[$i])) { bump($counts[$bucket], $text); continue; }
		if ($id === T_NAME_QUALIFIED || $id === T_NAME_FULLY_QUALIFIED) { bump($counts[$bucket], ltrim(substr(strrchr('\\' . $text, '\\'), 1), '\\')); continue; }
		if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE || $id === T_INLINE_HTML) {
			if (preg_match_all('/[A-Za-z_][A-Za-z0-9_]*/', $text, $m)) foreach ($m[0] as $w) bump($counts[$bucket], $w);
		}
	}
}

foreach ($prod as $f) scan_php($f, 'prod', true);
foreach ($test as $f) scan_php($f, 'test', false);
foreach ($js as $f) { $s = file_get_contents($f); if (preg_match_all('/[A-Za-z_][A-Za-z0-9_]*/', $s, $m)) foreach ($m[0] as $w) bump($counts['js'], $w); }
foreach ($other as $f) {
	if (substr($f, -4) === '.php') { scan_php($f, 'other', false); continue; }
	$s = file_get_contents($f); if (preg_match_all('/[A-Za-z_][A-Za-z0-9_]*/', $s, $m)) foreach ($m[0] as $w) bump($counts['other'], $w);
}

$magic = array('__construct','__destruct','__call','__callstatic','__get','__set','__isset','__unset','__tostring','__invoke','__clone','__sleep','__wakeup','__serialize','__unserialize','__set_state','__debuginfo','jsonserialize','getiterator','count','offsetget','offsetset','offsetexists','offsetunset');
$out = array('none' => array(), 'test-only' => array());
foreach ($decls as $d) {
	list($kind, $class, $name, $file, $line, $vis) = $d;
	$k = strtolower($name);
	if (in_array($k, $magic, true)) continue;
	$p = $counts['prod'][$k] ?? 0;
	if ($p > 0) continue;
	$bucket = ($counts['test'][$k] ?? 0) > 0 ? 'test-only' : 'none';
	if ($bucket === 'test-only' && !$test_only) continue;
	$out[$bucket][] = sprintf("%-6s %-9s %-60s test=%3d js=%d other=%d  %s:%d", $kind, $vis, ($class ? "$class::" : '') . $name, $counts['test'][$k] ?? 0, $counts['js'][$k] ?? 0, $counts['other'][$k] ?? 0, $file, $line);
}
foreach ($out as $bucket => $rows) {
	if ($bucket === 'test-only' && !$test_only) continue;
	echo "== No production references, bucket=$bucket (" . count($rows) . ") ==\n";
	echo $rows ? implode("\n", $rows) . "\n" : "  (none)\n";
	echo "\n";
}
fwrite(STDERR, sprintf("files: prod=%d test=%d js=%d other=%d | declarations=%d | candidates: none=%d test-only=%d\n", count($prod), count($test), count($js), count($other), count($decls), count($out['none']), count($out['test-only'])));

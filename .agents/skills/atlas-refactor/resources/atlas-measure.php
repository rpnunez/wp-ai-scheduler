<?php
/**
 * Atlas measurement tool: ranks refactor candidates under includes/ (+ templates/ and --extra-dir).
 *
 * Read-only scan. --json-out=PATH always writes JSON to PATH; stdout is JSON only when --json is set. Run from the repository root:
 *
 *   php .agents/skills/atlas-refactor/resources/atlas-measure.php [--lens=all] [--top=15] [--json]
 *
 * Lenses: mon (oversized functions), tue (hard coupling), wed (interface hygiene),
 * thu (magic option strings / magic-number signals), fri (god objects / $wpdb leaks),
 * sat (missing DocBlocks on recently changed files), sun (dead private methods /
 * duplicate bodies / naming), all.
 *
 * --exclude-path=REL   Repeatable. Skip files whose repo-relative path contains this substring.
 * --class=AIPS_Foo     Only emit rows whose file, symbol, option, where, or members
 *                      contains this string. Applied before --top: total counts every
 *                      match, and rows are still capped.
 * --extra-dir=REL      Repeatable extra PHP trees (default already includes templates/).
 * --json-out=PATH      Always write JSON to PATH; stdout JSON only with --json.
 *
 * The numbers are signals for ranking, not verdicts: always read the code before choosing.
 */

if (PHP_SAPI !== 'cli') {
	exit(1);
}

$opts = getopt('', array(
	'lens::',
	'top::',
	'json',
	'root::',
	'since-days::',
	'min-loc::',
	'exclude-path::',
	'class::',
	'extra-dir::',
	'json-out::',
));
$lens = isset($opts['lens']) ? strtolower((string) $opts['lens']) : 'all';
$top = isset($opts['top']) ? max(1, (int) $opts['top']) : 15;
$as_json = isset($opts['json']);
$root = isset($opts['root']) ? rtrim((string) $opts['root'], '/\\') : getcwd();
$root_real = realpath($root);
if (false !== $root_real) {
	$root = $root_real;
}
$since_days = isset($opts['since-days']) ? max(1, (int) $opts['since-days']) : 30;
$min_loc = isset($opts['min-loc']) ? max(1, (int) $opts['min-loc']) : 20;
$exclude_paths = array();
if (isset($opts['exclude-path'])) {
	$raw = is_array($opts['exclude-path']) ? $opts['exclude-path'] : array($opts['exclude-path']);
	foreach ($raw as $ex) {
		$exclude_paths[] = str_replace('\\', '/', (string) $ex);
	}
}
$class_filter = isset($opts['class']) ? (string) $opts['class'] : '';
$extra_dirs = array();
if (isset($opts['extra-dir'])) {
	$raw = is_array($opts['extra-dir']) ? $opts['extra-dir'] : array($opts['extra-dir']);
	foreach ($raw as $d) {
		$extra_dirs[] = $d;
	}
}
$json_out = isset($opts['json-out']) ? (string) $opts['json-out'] : '';

$valid_lenses = array('mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun', 'all');
if (!in_array($lens, $valid_lenses, true)) {
	fwrite(STDERR, "Unknown --lens. Use one of: " . implode(', ', $valid_lenses) . "\n");
	exit(2);
}

$includes = $root . '/ai-post-scheduler/includes';
if (!is_dir($includes)) {
	fwrite(STDERR, "Run from the repository root (missing ai-post-scheduler/includes).\n");
	exit(2);
}

$t_name_qualified = defined('T_NAME_QUALIFIED') ? T_NAME_QUALIFIED : -1;
$t_name_fq = defined('T_NAME_FULLY_QUALIFIED') ? T_NAME_FULLY_QUALIFIED : -1;
$t_nullsafe = defined('T_NULLSAFE_OBJECT_OPERATOR') ? T_NULLSAFE_OBJECT_OPERATOR : -1;
$t_readonly = defined('T_READONLY') ? T_READONLY : -1;
$t_attribute = defined('T_ATTRIBUTE') ? T_ATTRIBUTE : -1;

/**
 * Return a repo-relative path with forward slashes.
 *
 * @param string $root Repository root.
 * @param string $path Absolute path.
 * @return string
 */
function atlas_rel($root, $path) {
	$path = str_replace('\\', '/', $path);
	$root = str_replace('\\', '/', $root);
	return ltrim(substr($path, strlen($root)), '/');
}

/**
 * Index of the next non-whitespace, non-comment token after $i, or -1.
 *
 * @param array $tokens Token list.
 * @param int   $i      Start index (exclusive).
 * @return int
 */
function atlas_next($tokens, $i) {
	$n = count($tokens);
	for ($j = $i + 1; $j < $n; $j++) {
		$t = $tokens[$j];
		if (is_array($t) && in_array($t[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
			continue;
		}
		return $j;
	}
	return -1;
}

/**
 * Index of the previous non-whitespace, non-comment token before $i, or -1.
 *
 * @param array $tokens Token list.
 * @param int   $i      Start index (exclusive).
 * @return int
 */
function atlas_prev($tokens, $i) {
	for ($j = $i - 1; $j >= 0; $j--) {
		$t = $tokens[$j];
		if (is_array($t) && in_array($t[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
			continue;
		}
		return $j;
	}
	return -1;
}

/**
 * Whether token $t opens a brace scope.
 *
 * @param mixed $t Token.
 * @return bool
 */
function atlas_is_open($t) {
	if ('{' === $t) {
		return true;
	}
	return is_array($t) && in_array($t[0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true);
}

/**
 * Line number of token $i, including single-character tokens such as '{'.
 *
 * @param array $tokens Token list.
 * @param int   $i      Token index.
 * @return int
 */
function atlas_token_line($tokens, $i) {
	$t = $tokens[$i];
	if (is_array($t)) {
		return (int) $t[2];
	}
	for ($q = $i - 1; $q >= 0; $q--) {
		if (is_array($tokens[$q])) {
			return (int) $tokens[$q][2] + substr_count($tokens[$q][1], "\n");
		}
	}
	return 1;
}

/**
 * Normalized body hash. Empty when fewer than 8 non-comment lines remain.
 * The slice is the body after '{' through the closing line. Declaration lines
 * are dropped so twins with different method names still collide.
 *
 * @param string $src        File source.
 * @param int    $start_line First body line (1-based), inclusive.
 * @param int    $end_line   Closing line (1-based), inclusive.
 * @return string
 */
function atlas_fn_hash($src, $start_line, $end_line) {
	if ($end_line < $start_line) {
		return '';
	}
	$lines = explode("\n", str_replace("\r\n", "\n", $src));
	$slice = array_slice($lines, max(0, $start_line - 1), max(1, $end_line - $start_line + 1));
	$norm = array();
	foreach ($slice as $line) {
		$line = preg_replace('/\s+/', ' ', trim($line));
		if ('' === $line || 0 === strpos($line, '//') || 0 === strpos($line, '*') || 0 === strpos($line, '/*')) {
			continue;
		}
		if (preg_match('/\bfunction\s+(&\s*)?[A-Za-z_\x80-\xff]/', $line)) {
			continue;
		}
		$norm[] = $line;
	}
	if (count($norm) < 8) {
		return '';
	}
	return md5(implode("\n", $norm));
}

/**
 * Whether token $i is the index of a variable: T_VARIABLE '[' number ']'.
 *
 * @param array $tokens Token list.
 * @param int   $i      Number token index.
 * @return bool
 */
function atlas_is_var_index($tokens, $i) {
	$p = atlas_prev($tokens, $i);
	if ($p < 0 || '[' !== $tokens[$p]) {
		return false;
	}
	$pp = atlas_prev($tokens, $p);
	return $pp > -1 && is_array($tokens[$pp]) && T_VARIABLE === $tokens[$pp][0];
}

/**
 * Parse a PHP integer or float literal, including 0x, 0b, 0o, legacy octal, and underscores.
 * Do not cast the raw token with (float): (float) '0xffff' is 0.
 *
 * @param string $text Token text.
 * @return int|float
 */
function atlas_parse_literal($text) {
	$text = str_replace('_', '', (string) $text);
	if (preg_match('/^0[xX]([0-9A-Fa-f]+)$/', $text, $m)) {
		return atlas_intish(hexdec($m[1]));
	}
	if (preg_match('/^0[bB]([01]+)$/', $text, $m)) {
		return atlas_intish(bindec($m[1]));
	}
	if (preg_match('/^0[oO]([0-7]+)$/', $text, $m)) {
		return atlas_intish(octdec($m[1]));
	}
	if (preg_match('/^0[0-7]+$/', $text)) {
		return atlas_intish(octdec($text));
	}
	if (preg_match('/^[0-9]+$/', $text)) {
		return atlas_intish(0 + $text);
	}
	return (float) $text;
}

/**
 * Coerce a whole number to int when it fits.
 *
 * @param int|float $n Value.
 * @return int|float
 */
function atlas_intish($n) {
	if (is_int($n)) {
		return $n;
	}
	if (is_float($n) && is_finite($n) && $n == floor($n) && $n <= PHP_INT_MAX && $n >= PHP_INT_MIN) {
		return (int) $n;
	}
	return $n;
}

/**
 * Numeric value of a T_LNUMBER or T_DNUMBER, including a leading unary minus.
 *
 * @param array $tokens Token list.
 * @param int   $i      Number token index.
 * @return int|float
 */
function atlas_num_value($tokens, $i) {
	$raw = atlas_parse_literal($tokens[$i][1]);
	$p = atlas_prev($tokens, $i);
	if ($p < 0 || '-' !== $tokens[$p]) {
		return $raw;
	}
	$pp = atlas_prev($tokens, $p);
	if ($pp > -1) {
		$ppt = $tokens[$pp];
		if (')' === $ppt || ']' === $ppt) {
			return $raw;
		}
		if (is_array($ppt) && in_array($ppt[0], array(T_VARIABLE, T_LNUMBER, T_DNUMBER, T_STRING, T_CONSTANT_ENCAPSED_STRING), true)) {
			return $raw;
		}
	}
	return 0 - $raw;
}

/**
 * True when a numeric value is on the magic-number allowlist.
 *
 * @param float $num Value.
 * @return bool
 */
function atlas_num_allowed($num) {
	foreach (array(0, 1, 2, -1, 100) as $allow) {
		if ((float) $allow === (float) $num) {
			return true;
		}
	}
	return false;
}

/**
 * Resolve an extra scan directory against the repository root.
 *
 * @param string $root Repository root.
 * @param string $dir  Relative or absolute directory.
 * @return string
 */
function atlas_resolve_dir($root, $dir) {
	$dir = str_replace('\\', '/', (string) $dir);
	if ('' === $dir) {
		return '';
	}
	$absolute = (0 === strpos($dir, '/')) || (1 === preg_match('/^[A-Za-z]:\//', $dir));
	if (!$absolute) {
		$dir = rtrim(str_replace('\\', '/', $root), '/') . '/' . ltrim($dir, '/');
	}
	return $dir;
}

// ---------------------------------------------------------------------------
// Collect files.
// ---------------------------------------------------------------------------
$scan_dirs = array($includes);
$templates = $root . '/ai-post-scheduler/templates';
if (is_dir($templates)) {
	$scan_dirs[] = $templates;
}
foreach ($extra_dirs as $extra) {
	$resolved = atlas_resolve_dir($root, $extra);
	if ('' !== $resolved && is_dir($resolved)) {
		$scan_dirs[] = $resolved;
	}
}

$files = array();
$seen_files = array();
foreach ($scan_dirs as $scan_dir) {
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($scan_dir, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $info) {
		if (!$info->isFile() || 'php' !== strtolower($info->getExtension())) {
			continue;
		}
		$path = $info->getPathname();
		$rel = atlas_rel($root, $path);
		$skip = false;
		foreach ($exclude_paths as $ex) {
			if ('' !== $ex && false !== strpos($rel, $ex)) {
				$skip = true;
				break;
			}
		}
		if ($skip) {
			continue;
		}
		$key = str_replace('\\', '/', $path);
		if (isset($seen_files[$key])) {
			continue;
		}
		$seen_files[$key] = true;
		$files[] = $path;
	}
}
sort($files);

$file_rows = array();      // per-file metrics
$functions = array();      // per-function metrics
$classes = array();        // per-class metrics
$option_uses = array();    // option literal => [file => count]
$wpdb_leaks = array();     // file => count
$naming = array();         // naming issues
$dead_private = array();   // private methods with no reference in their file

foreach ($files as $path) {
	$rel = atlas_rel($root, $path);
	$src = file_get_contents($path);
	if (false === $src) {
		continue;
	}
	$tokens = token_get_all($src);
	$n = count($tokens);
	$base = basename($path);
	$is_repository = (bool) preg_match('/-repository\.php$/', $base);
	$in_providers = false !== strpos($rel, '/includes/providers/');

	$file_rows[$rel] = array(
		'file' => $rel,
		'loc' => substr_count($src, "\n") + 1,
	);

	// Pass 1: classes and functions with brace tracking.
	$depth = 0;
	$class_stack = array(); // each: [name, depth_at_body]
	$pending_class = null;
	$fn_stack = array();    // each: index into $functions, depth_at_body
	$wpdb_count = 0;

	for ($i = 0; $i < $n; $i++) {
		$t = $tokens[$i];

		if (is_array($t) && T_VARIABLE === $t[0] && '$wpdb' === $t[1]) {
			$nx = atlas_next($tokens, $i);
			if ($nx > -1 && is_array($tokens[$nx]) && T_OBJECT_OPERATOR === $tokens[$nx][0]) {
				$wpdb_count++;
			}
		}

		// Option literals: get_option('aips_x'), update_option, add_option, delete_option.
		if (is_array($t) && T_STRING === $t[0] && in_array(strtolower($t[1]), array('get_option', 'update_option', 'add_option', 'delete_option'), true)) {
			$p = atlas_prev($tokens, $i);
			$is_method = $p > -1 && is_array($tokens[$p]) && in_array($tokens[$p][0], array(T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION), true);
			$o = atlas_next($tokens, $i);
			if (!$is_method && $o > -1 && '(' === $tokens[$o]) {
				$a = atlas_next($tokens, $o);
				if ($a > -1 && is_array($tokens[$a]) && T_CONSTANT_ENCAPSED_STRING === $tokens[$a][0]) {
					$name = trim($tokens[$a][1], "'\"");
					if (0 === strpos($name, 'aips_')) {
						$option_uses[$name][$rel] = (isset($option_uses[$name][$rel]) ? $option_uses[$name][$rel] : 0) + 1;
					}
				}
			}
		}

		// Class-like declarations (skip "::class" and anonymous "new class").
		if (is_array($t) && in_array($t[0], array(T_CLASS, T_INTERFACE, T_TRAIT), true)) {
			$p = atlas_prev($tokens, $i);
			if ($p > -1 && (is_array($tokens[$p]) && in_array($tokens[$p][0], array(T_DOUBLE_COLON, T_NEW), true))) {
				continue;
			}
			$nm = atlas_next($tokens, $i);
			if ($nm > -1 && is_array($tokens[$nm]) && T_STRING === $tokens[$nm][0]) {
				$implements = array();
				$extends = null;
				for ($k = $nm + 1; $k < $n && !atlas_is_open($tokens[$k]); $k++) {
					if (is_array($tokens[$k]) && T_IMPLEMENTS === $tokens[$k][0]) {
						for ($m = $k + 1; $m < $n && !atlas_is_open($tokens[$m]); $m++) {
							if (is_array($tokens[$m]) && in_array($tokens[$m][0], array(T_STRING, $t_name_qualified, $t_name_fq), true)) {
								$implements[] = ltrim($tokens[$m][1], '\\');
							}
						}
						break;
					}
					if (is_array($tokens[$k]) && T_EXTENDS === $tokens[$k][0]) {
						$e = atlas_next($tokens, $k);
						if ($e > -1 && is_array($tokens[$e])) {
							$extends = ltrim($tokens[$e][1], '\\');
						}
					}
				}
				$kind = T_CLASS === $t[0] ? 'class' : (T_INTERFACE === $t[0] ? 'interface' : 'trait');
				$pending_class = array(
					'name' => $tokens[$nm][1],
					'kind' => $kind,
					'file' => $rel,
					'line' => $t[2],
					'implements' => $implements,
					'extends' => $extends,
				);
			}
			continue;
		}

		// Functions / methods.
		if (is_array($t) && T_FUNCTION === $t[0]) {
			$nm = atlas_next($tokens, $i);
			if ($nm > -1 && '&' === $tokens[$nm]) {
				$nm = atlas_next($tokens, $nm);
			}
			if ($nm < 0 || !is_array($tokens[$nm]) || T_STRING !== $tokens[$nm][0]) {
				continue; // closure: its body is counted inside the enclosing function.
			}
			// Modifiers and docblock.
			$modifiers = array();
			$has_doc = false;
			for ($b = $i - 1; $b >= 0; $b--) {
				$bt = $tokens[$b];
				if (is_array($bt) && in_array($bt[0], array(T_WHITESPACE, T_COMMENT), true)) {
					continue;
				}
				if (is_array($bt) && in_array($bt[0], array(T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL, $t_readonly), true)) {
					$modifiers[] = strtolower($bt[1]);
					continue;
				}
				if (is_array($bt) && T_DOC_COMMENT === $bt[0]) {
					$has_doc = true;
				}
				break;
			}
			// Parameter list and body.
			$paren = 0;
			$params = array();
			$body = -1;
			for ($k = $nm + 1; $k < $n; $k++) {
				$kt = $tokens[$k];
				if ('(' === $kt) {
					$paren++;
				} elseif (')' === $kt) {
					$paren--;
				} elseif ($paren > 0 && is_array($kt) && in_array($kt[0], array(T_STRING, $t_name_qualified, $t_name_fq), true)) {
					$params[] = ltrim($kt[1], '\\');
				} elseif (0 === $paren && ';' === $kt) {
					break; // abstract / interface method
				} elseif (0 === $paren && atlas_is_open($kt)) {
					$body = $k;
					break;
				}
			}
			$cls = empty($class_stack) ? null : $class_stack[count($class_stack) - 1][0];
			$visibility = 'public';
			foreach (array('private', 'protected', 'public') as $v) {
				if (in_array($v, $modifiers, true)) {
					$visibility = $v;
				}
			}
			$functions[] = array(
				'file' => $rel,
				'class' => $cls,
				'name' => $tokens[$nm][1],
				'line' => $t[2],
				'end' => $t[2],
				'start_line' => $t[2],
				'end_line' => $t[2],
				'loc' => 0,
				'visibility' => $visibility,
				'static' => in_array('static', $modifiers, true),
				'has_doc' => $has_doc,
				'has_body' => $body > -1,
				'params' => $params,
				'singleton_calls' => array(),
				'new_aips' => array(),
				'code_lines' => array(),
				'body_hash' => '',
				'body_line' => 0,
				'magic' => array(),
				'magic_hits' => 0,
			);
			if ($body > -1) {
				$functions[count($functions) - 1]['body_line'] = atlas_token_line($tokens, $body);
				// Jump to the body brace; the generic brace handling below opens the scope.
				$fn_stack[] = array(count($functions) - 1, $depth + 1);
				$depth++;
				$i = $body;
			}
			continue;
		}

		// Record code lines and coupling for every open function.
		if (!empty($fn_stack)) {
			if (is_array($t) && !in_array($t[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
				foreach ($fn_stack as $f) {
					$functions[$f[0]]['code_lines'][$t[2]] = true;
				}
			}
			$cur = $fn_stack[count($fn_stack) - 1][0];
			if (is_array($t) && (T_LNUMBER === $t[0] || T_DNUMBER === $t[0]) && !atlas_is_var_index($tokens, $i)) {
				$num = atlas_num_value($tokens, $i);
				if (!atlas_num_allowed($num)) {
					$functions[$cur]['magic_hits']++;
					if (count($functions[$cur]['magic']) < 3) {
						$stored = $num;
						if (is_float($stored) && is_finite($stored) && $stored == floor($stored) && $stored <= PHP_INT_MAX && $stored >= PHP_INT_MIN) {
							$stored = (int) $stored;
						}
						$functions[$cur]['magic'][] = array(
							'line' => $t[2],
							'value' => $stored,
						);
					}
				}
			}
			if (is_array($t) && T_DOUBLE_COLON === $t[0]) {
				$p = atlas_prev($tokens, $i);
				$m = atlas_next($tokens, $i);
				if ($p > -1 && $m > -1 && is_array($tokens[$m]) && T_STRING === $tokens[$m][0] && in_array(strtolower($tokens[$m][1]), array('get_instance', 'instance'), true)) {
					$target = is_array($tokens[$p]) ? ltrim($tokens[$p][1], '\\') : '?';
					$functions[$cur]['singleton_calls'][] = $target . '::' . $tokens[$m][1] . '()';
				}
			}
			if (is_array($t) && T_NEW === $t[0]) {
				$m = atlas_next($tokens, $i);
				if ($m > -1 && is_array($tokens[$m]) && in_array($tokens[$m][0], array(T_STRING, $t_name_qualified, $t_name_fq), true)) {
					$cn = ltrim($tokens[$m][1], '\\');
					if (0 === stripos($cn, 'AIPS_')) {
						$functions[$cur]['new_aips'][] = $cn;
					}
				}
			}
			if (is_array($t) && T_VARIABLE === $t[0] && '$mwai' === $t[1] && !$in_providers) {
				$functions[$cur]['singleton_calls'][] = '$mwai';
			}
		}

		// Brace tracking.
		if (atlas_is_open($t)) {
			$depth++;
			if (null !== $pending_class) {
				$class_stack[] = array($pending_class['name'], $depth);
				$pending_class['body_depth'] = $depth;
				$classes[$pending_class['name']] = $pending_class + array('end' => $pending_class['line']);
				$pending_class = null;
			}
		} elseif ('}' === $t) {
			$line = 0;
			for ($q = $i - 1; $q >= 0; $q--) {
				if (is_array($tokens[$q])) {
					$line = $tokens[$q][2] + substr_count($tokens[$q][1], "\n");
					break;
				}
			}
			if (!empty($fn_stack) && $fn_stack[count($fn_stack) - 1][1] === $depth) {
				$f = array_pop($fn_stack);
				$functions[$f[0]]['end'] = $line;
				$functions[$f[0]]['end_line'] = $line;
				$functions[$f[0]]['loc'] = count($functions[$f[0]]['code_lines']);
				if ($functions[$f[0]]['has_body'] && $functions[$f[0]]['loc'] >= 8 && $functions[$f[0]]['body_line'] > 0) {
					$functions[$f[0]]['body_hash'] = atlas_fn_hash($src, $functions[$f[0]]['body_line'] + 1, $line);
				}
			}
			if (!empty($class_stack) && $class_stack[count($class_stack) - 1][1] === $depth) {
				$c = array_pop($class_stack);
				$classes[$c[0]]['end'] = $line;
			}
			$depth--;
		}
	}

	if ($wpdb_count > 0 && !$is_repository) {
		$wpdb_leaks[$rel] = $wpdb_count;
	}

	// Private methods never referenced elsewhere in their file (cheap dead-code signal).
	$refs = array();
	for ($i = 0; $i < $n; $i++) {
		$t = $tokens[$i];
		if (is_array($t) && T_STRING === $t[0]) {
			$p = atlas_prev($tokens, $i);
			if ($p > -1 && is_array($tokens[$p]) && in_array($tokens[$p][0], array(T_OBJECT_OPERATOR, T_DOUBLE_COLON, $t_nullsafe), true)) {
				$refs[strtolower($t[1])] = true;
			}
		}
		if (is_array($t) && T_CONSTANT_ENCAPSED_STRING === $t[0]) {
			$refs[strtolower(trim($t[1], "'\""))] = true; // array($this, 'cb') callbacks
		}
	}
	foreach ($functions as $f) {
		if ($f['file'] === $rel && 'private' === $f['visibility'] && 0 !== strpos($f['name'], '__') && !isset($refs[strtolower($f['name'])])) {
			$dead_private[] = array('file' => $rel, 'symbol' => $f['class'] . '::' . $f['name'] . '()', 'line' => $f['line'], 'loc' => $f['loc']);
		}
	}
}

// ---------------------------------------------------------------------------
// Derived metrics.
// ---------------------------------------------------------------------------

// Naming: class name must map to class-aips-*.php / interface-aips-*.php.
foreach ($classes as $name => $c) {
	$base = basename($c['file']);
	$slug = strtolower(str_replace('_', '-', $name));
	$expected = ('interface' === $c['kind'] ? 'interface-' : ('trait' === $c['kind'] ? 'trait-' : 'class-')) . $slug . '.php';
	$alt = 'class-' . $slug . '.php';
	$issues = array();
	if (0 !== strpos($name, 'AIPS_') && 'AI_Post_Scheduler' !== $name) {
		$issues[] = 'missing AIPS_ prefix';
	}
	if ($base !== $expected && $base !== $alt && !preg_match('/^interface-' . preg_quote(preg_replace('/-interface$/', '', $slug), '/') . '(-interface)?\.php$/', $base)) {
		$issues[] = "file is {$base}, convention expects {$expected}";
	}
	if (!empty($issues)) {
		$naming[] = array('file' => $c['file'], 'symbol' => $name, 'issue' => implode('; ', $issues));
	}
}

// Interface hygiene: concrete type-hints where an interface exists; public methods missing from interface.
$impl_of = array(); // concrete class => [interfaces]
foreach ($classes as $name => $c) {
	if ('class' === $c['kind'] && !empty($c['implements'])) {
		foreach ($c['implements'] as $iface) {
			if (isset($classes[$iface]) && 'interface' === $classes[$iface]['kind']) {
				$impl_of[$name][] = $iface;
			}
		}
	}
}
$methods_by_class = array();
foreach ($functions as $f) {
	if (null !== $f['class']) {
		$methods_by_class[$f['class']][strtolower($f['name'])] = $f;
	}
}
$concrete_hints = array();
foreach ($functions as $f) {
	foreach (array_unique($f['params']) as $hint) {
		if (isset($impl_of[$hint]) && $f['class'] !== $hint) {
			$concrete_hints[] = array(
				'file' => $f['file'],
				'symbol' => ($f['class'] ? $f['class'] . '::' : '') . $f['name'] . '()',
				'line' => $f['line'],
				'hint' => $hint,
				'interface' => implode(', ', $impl_of[$hint]),
			);
		}
	}
}
$iface_gaps = array();
foreach ($impl_of as $cls => $ifaces) {
	$declared = array();
	foreach ($ifaces as $iface) {
		$declared += isset($methods_by_class[$iface]) ? $methods_by_class[$iface] : array();
	}
	$extra = array();
	foreach (isset($methods_by_class[$cls]) ? $methods_by_class[$cls] : array() as $lname => $m) {
		if ('public' === $m['visibility'] && !$m['static'] && 0 !== strpos($m['name'], '__') && !isset($declared[$lname])) {
			$extra[] = $m['name'];
		}
	}
	if (!empty($extra)) {
		$iface_gaps[] = array(
			'file' => $classes[$cls]['file'],
			'symbol' => $cls,
			'interface' => implode(', ', $ifaces),
			'count' => count($extra),
			'methods' => implode(', ', array_slice($extra, 0, 8)) . (count($extra) > 8 ? ', ...' : ''),
		);
	}
}

// God objects.
$god = array();
foreach ($classes as $name => $c) {
	if ('class' !== $c['kind']) {
		continue;
	}
	$methods = isset($methods_by_class[$name]) ? $methods_by_class[$name] : array();
	$public = 0;
	$collab = array();
	foreach ($methods as $m) {
		if ('public' === $m['visibility']) {
			$public++;
		}
		foreach (array_merge($m['new_aips'], $m['singleton_calls'], $m['params']) as $ref) {
			$ref = preg_replace('/::.*$/', '', $ref);
			if (0 === stripos($ref, 'AIPS_') && $ref !== $name && 'AIPS_Container' !== $ref) {
				$collab[$ref] = true;
			}
		}
	}
	$god[] = array(
		'file' => $c['file'],
		'symbol' => $name,
		'loc' => $c['end'] - $c['line'] + 1,
		'methods' => count($methods),
		'public' => $public,
		'collaborators' => count($collab),
		'wpdb' => isset($wpdb_leaks[$c['file']]) ? $wpdb_leaks[$c['file']] : 0,
	);
}

// Recently changed files (Sat lens).
$recent = array();
$git = @shell_exec('git -C ' . escapeshellarg($root) . ' log --since=' . (int) $since_days . '.days --name-only --pretty=format: -- ai-post-scheduler/includes 2>' . (DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null'));
if (is_string($git)) {
	foreach (preg_split('/\R/', $git) as $line) {
		$line = trim($line);
		if ('' !== $line) {
			$recent[$line] = true;
		}
	}
}

// ---------------------------------------------------------------------------
// Build report sections.
// ---------------------------------------------------------------------------
$sections = array();

/**
 * Sort rows by a numeric key descending and slice.
 *
 * @param array  $rows Rows.
 * @param string $key  Sort key.
 * @param int    $top  Limit.
 * @return array
 */
function atlas_top($rows, $key, $top) {
	usort($rows, function ($a, $b) use ($key) {
		return $b[$key] <=> $a[$key];
	});
	return array_slice($rows, 0, $top);
}

/**
 * Whether a row matches --class (file, symbol, option, where, or members).
 *
 * @param array  $row          Row.
 * @param string $class_filter Filter string. Empty matches everything.
 * @return bool
 */
function atlas_match_class($row, $class_filter) {
	if ('' === $class_filter) {
		return true;
	}
	foreach (array('file', 'symbol', 'option', 'where', 'members') as $field) {
		if (isset($row[$field]) && false !== strpos((string) $row[$field], $class_filter)) {
			return true;
		}
	}
	return false;
}

/**
 * Apply --class before capping. Total is the full match count; rows are sliced to $top.
 *
 * @param array       $rows         Rows.
 * @param string|null $key          Sort key, or null to keep the current order.
 * @param int         $top          Row cap.
 * @param string      $class_filter Class substring.
 * @return array
 */
function atlas_limit($rows, $key, $top, $class_filter) {
	if ('' !== $class_filter) {
		$kept = array();
		foreach ($rows as $row) {
			if (atlas_match_class($row, $class_filter)) {
				$kept[] = $row;
			}
		}
		$rows = $kept;
	}
	$total = count($rows);
	if (null === $key || '' === $key) {
		return array($total, array_slice($rows, 0, $top));
	}
	return array($total, atlas_top($rows, $key, $top));
}

if (in_array($lens, array('mon', 'all'), true)) {
	$rows = array();
	foreach ($functions as $f) {
		if ($f['has_body'] && $f['loc'] > $min_loc) {
			$rows[] = array('file' => $f['file'], 'symbol' => ($f['class'] ? $f['class'] . '::' : '') . $f['name'] . '()', 'line' => $f['line'], 'loc' => $f['loc'], 'visibility' => $f['visibility']);
		}
	}
	list($mon_total, $mon_rows) = atlas_limit($rows, 'loc', $top, $class_filter);
	$sections['mon'] = array('title' => "Mon: oversized functions (> {$min_loc} code lines)", 'total' => $mon_total, 'rows' => $mon_rows);
}

if (in_array($lens, array('tue', 'all'), true)) {
	$per_class = array();
	foreach ($functions as $f) {
		$calls = $f['singleton_calls'];
		if ('__construct' === $f['name']) {
			// Container/default fallbacks in constructors are the accepted DI pattern.
			$calls = array_values(array_filter($calls, function ($c) {
				return 0 !== strpos($c, 'AIPS_Container::');
			}));
		}
		$hits = count($calls) + count($f['new_aips']);
		if (0 === $hits) {
			continue;
		}
		$key = $f['file'] . '|' . ($f['class'] ?: '(global)');
		if (!isset($per_class[$key])) {
			$per_class[$key] = array('file' => $f['file'], 'symbol' => $f['class'] ?: '(global)', 'score' => 0, 'singletons' => 0, 'new' => 0, 'worst_method' => '', 'worst' => 0, 'targets' => array());
		}
		$per_class[$key]['singletons'] += count($calls);
		$per_class[$key]['new'] += count($f['new_aips']);
		$per_class[$key]['score'] += $hits;
		foreach (array_merge($calls, $f['new_aips']) as $tg) {
			$per_class[$key]['targets'][preg_replace('/::.*$/', '', $tg)] = true;
		}
		if ($hits > $per_class[$key]['worst']) {
			$per_class[$key]['worst'] = $hits;
			$per_class[$key]['worst_method'] = $f['name'] . "() x{$hits}";
		}
	}
	$rows = array();
	foreach ($per_class as $r) {
		$targets = array_keys($r['targets']);
		$r['targets'] = implode(', ', array_slice($targets, 0, 5)) . (count($targets) > 5 ? ', ...' : '');
		unset($r['worst']);
		$rows[] = $r;
	}
	list($tue_total, $tue_rows) = atlas_limit($rows, 'score', $top, $class_filter);
	$sections['tue'] = array('title' => 'Tue: hard coupling (::get_instance()/::instance()/$mwai/new AIPS_* inside methods; container fallbacks in constructors excluded)', 'total' => $tue_total, 'rows' => $tue_rows);
}

if (in_array($lens, array('wed', 'all'), true)) {
	list($hint_total, $hint_rows) = atlas_limit($concrete_hints, null, $top, $class_filter);
	list($gap_total, $gap_rows) = atlas_limit($iface_gaps, 'count', $top, $class_filter);
	$sections['wed_hints'] = array('title' => 'Wed: parameters type-hinted on a concrete class that implements an interface', 'total' => $hint_total, 'rows' => $hint_rows);
	$sections['wed_gaps'] = array('title' => 'Wed: public methods an implementation exposes beyond its interface(s)', 'total' => $gap_total, 'rows' => $gap_rows);
}

if (in_array($lens, array('thu', 'all'), true)) {
	$rows = array();
	foreach ($option_uses as $name => $by_file) {
		$files_using = array_keys($by_file);
		$rows[] = array('option' => $name, 'files' => count($files_using), 'uses' => array_sum($by_file), 'where' => implode(', ', array_map('basename', array_slice($files_using, 0, 4))) . (count($files_using) > 4 ? ', ...' : ''));
	}
	list($thu_total, $thu_rows) = atlas_limit($rows, 'files', $top, $class_filter);
	$sections['thu'] = array('title' => 'Thu: hardcoded aips_* option-name literals in get/update/add/delete_option() calls (rank by spread). Non-numeric magic: search with rg.', 'total' => $thu_total, 'rows' => $thu_rows);
	$magic_rows = array();
	foreach ($functions as $f) {
		if (empty($f['magic'])) {
			continue;
		}
		$symbol = ($f['class'] ? $f['class'] . '::' : '') . $f['name'] . '()';
		foreach ($f['magic'] as $hit) {
			$magic_rows[] = array(
				'file' => $f['file'],
				'symbol' => $symbol,
				'line' => $hit['line'],
				'value' => $hit['value'],
				'hits' => $f['magic_hits'],
			);
		}
	}
	list($magic_total, $magic_shown) = atlas_limit($magic_rows, 'hits', $top, $class_filter);
	$sections['thu_magic'] = array(
		'title' => 'Thu: magic-number signals inside functions (allowlist 0, 1, 2, -1, 100; these are signals; rg still needed for non-numeric magic)',
		'total' => $magic_total,
		'rows' => $magic_shown,
	);
}

if (in_array($lens, array('fri', 'all'), true)) {
	list($god_total, $god_rows) = atlas_limit($god, 'loc', $top, $class_filter);
	$sections['fri_god'] = array('title' => 'Fri: largest classes (god-object candidates)', 'total' => $god_total, 'rows' => $god_rows);
	$rows = array();
	$template_rows = array();
	foreach ($wpdb_leaks as $file => $count) {
		$row = array('file' => $file, 'wpdb_calls' => $count);
		if (false !== strpos($file, '/templates/')) {
			$template_rows[] = $row;
		} else {
			$rows[] = $row;
		}
	}
	list($wpdb_total, $wpdb_rows) = atlas_limit($rows, 'wpdb_calls', $top, $class_filter);
	list($tpl_total, $tpl_rows) = atlas_limit($template_rows, 'wpdb_calls', $top, $class_filter);
	$sections['fri_wpdb'] = array('title' => 'Fri: $wpdb-> usage outside *-repository.php (broader than lint:repository-boundary, which checks only controllers/services; DB manager/migrations are expected)', 'total' => $wpdb_total, 'rows' => $wpdb_rows);
	$sections['fri_templates'] = array('title' => 'Fri: $wpdb-> usage under templates/ (always a leak; templates are never *-repository.php)', 'total' => $tpl_total, 'rows' => $tpl_rows);
}

if (in_array($lens, array('sat', 'all'), true)) {
	$rows = array();
	foreach ($functions as $f) {
		if (!$f['has_doc'] && isset($recent[$f['file']])) {
			$rows[] = array('file' => $f['file'], 'symbol' => ($f['class'] ? $f['class'] . '::' : '') . $f['name'] . '()', 'line' => $f['line'], 'loc' => $f['loc']);
		}
	}
	list($sat_total, $sat_rows) = atlas_limit($rows, 'loc', $top, $class_filter);
	$sections['sat'] = array('title' => "Sat: functions without a DocBlock in files changed in the last {$since_days} days (" . count($recent) . ' files changed)', 'total' => $sat_total, 'rows' => $sat_rows);
}

if (in_array($lens, array('sun', 'all'), true)) {
	list($dead_total, $dead_rows) = atlas_limit($dead_private, 'loc', $top, $class_filter);
	$sections['sun_dead'] = array('title' => 'Sun: private methods with no reference in their own file (verify: dynamic calls and hooks can hide uses)', 'total' => $dead_total, 'rows' => $dead_rows);
	$by_hash = array();
	foreach ($functions as $f) {
		if ('' === $f['body_hash']) {
			continue;
		}
		$by_hash[$f['body_hash']][] = $f;
	}
	$dup_rows = array();
	foreach ($by_hash as $hash => $group) {
		if (count($group) < 2) {
			continue;
		}
		$files_in = array();
		$classes_in = array();
		foreach ($group as $g) {
			$files_in[$g['file']] = true;
			$classes_in[(string) $g['class']] = true;
		}
		if (count($files_in) < 2 && count($classes_in) < 2) {
			continue;
		}
		$members = array();
		foreach ($group as $g) {
			$members[] = ($g['class'] ? $g['class'] . '::' : '') . $g['name'] . '()';
		}
		$dup_rows[] = array(
			'hash8' => substr($hash, 0, 8),
			'loc' => $group[0]['loc'],
			'members' => implode(', ', $members),
		);
	}
	list($dup_total, $dup_shown) = atlas_limit($dup_rows, 'loc', $top, $class_filter);
	$sections['sun_dup'] = array(
		'title' => 'Sun: duplicate function bodies (normalized hash; same body in different files or classes)',
		'total' => $dup_total,
		'rows' => $dup_shown,
	);
	list($name_total, $name_rows) = atlas_limit($naming, null, $top, $class_filter);
	$sections['sun_naming'] = array('title' => 'Sun: names that break the AIPS_* / class-aips-*.php convention', 'total' => $name_total, 'rows' => $name_rows);
}

$summary = array(
	'files' => count($file_rows),
	'classes' => count($classes),
	'functions' => count($functions),
	'largest_files' => atlas_top(array_values($file_rows), 'loc', min($top, 10)),
);

$payload = array('summary' => $summary, 'sections' => $sections);
if ($json_out !== '') {
	$dir = dirname($json_out);
	if ($dir && !is_dir($dir)) {
		mkdir($dir, 0777, true);
	}
	file_put_contents($json_out, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}
if ($as_json) {
	echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
	exit(0);
}

/**
 * Print rows as a Markdown table.
 *
 * @param array $rows Rows (associative arrays with identical keys).
 * @return void
 */
function atlas_table($rows) {
	if (empty($rows)) {
		echo "_No candidates._\n\n";
		return;
	}
	$keys = array_keys($rows[0]);
	echo '| ' . implode(' | ', $keys) . " |\n";
	echo '|' . str_repeat(' --- |', count($keys)) . "\n";
	foreach ($rows as $r) {
		$cells = array();
		foreach ($keys as $k) {
			$v = isset($r[$k]) ? $r[$k] : '';
			if (is_bool($v)) {
				$v = $v ? 'yes' : 'no';
			}
			$cells[] = str_replace('|', '\\|', (string) $v);
		}
		echo '| ' . implode(' | ', $cells) . " |\n";
	}
	echo "\n";
}

echo "# Atlas measurement\n\n";
echo "Scanned {$summary['files']} files, {$summary['classes']} class-likes, {$summary['functions']} functions under includes/ (+ templates/ and --extra-dir).\n";
echo "LOC for functions counts lines that contain code (blank and comment-only lines excluded).\n\n";
echo "## Largest files\n\n";
atlas_table($summary['largest_files']);
foreach ($sections as $s) {
	echo "## {$s['title']}\n\n";
	echo "Total candidates: {$s['total']} (showing up to {$top})\n\n";
	atlas_table($s['rows']);
}

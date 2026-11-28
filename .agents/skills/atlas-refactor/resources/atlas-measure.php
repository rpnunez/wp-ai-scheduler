<?php
/**
 * Atlas measurement tool: ranks refactor candidates under ai-post-scheduler/includes/.
 *
 * Read-only. Never writes to the repository. Run from the repository root:
 *
 *   php .agents/skills/atlas-refactor/resources/atlas-measure.php [--lens=all] [--top=15] [--json]
 *
 * Lenses: mon (oversized functions), tue (hard coupling), wed (interface hygiene),
 * thu (magic option strings), fri (god objects / $wpdb leaks), sat (missing DocBlocks on
 * recently changed files), sun (dead private methods / naming), all.
 *
 * The numbers are signals for ranking, not verdicts: always read the code before choosing.
 */

if (PHP_SAPI !== 'cli') {
	exit(1);
}

$opts = getopt('', array('lens::', 'top::', 'json', 'root::', 'since-days::', 'min-loc::'));
$lens = isset($opts['lens']) ? strtolower((string) $opts['lens']) : 'all';
$top = isset($opts['top']) ? max(1, (int) $opts['top']) : 15;
$as_json = isset($opts['json']);
$root = isset($opts['root']) ? rtrim((string) $opts['root'], '/\\') : getcwd();
$since_days = isset($opts['since-days']) ? max(1, (int) $opts['since-days']) : 30;
$min_loc = isset($opts['min-loc']) ? max(1, (int) $opts['min-loc']) : 20;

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

// ---------------------------------------------------------------------------
// Collect files.
// ---------------------------------------------------------------------------
$files = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($includes, FilesystemIterator::SKIP_DOTS));
foreach ($it as $info) {
	if ($info->isFile() && 'php' === strtolower($info->getExtension())) {
		$files[] = $info->getPathname();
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
				'loc' => 0,
				'visibility' => $visibility,
				'static' => in_array('static', $modifiers, true),
				'has_doc' => $has_doc,
				'has_body' => $body > -1,
				'params' => $params,
				'singleton_calls' => array(),
				'new_aips' => array(),
				'code_lines' => array(),
			);
			if ($body > -1) {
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
				$functions[$f[0]]['loc'] = count($functions[$f[0]]['code_lines']);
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

if (in_array($lens, array('mon', 'all'), true)) {
	$rows = array();
	foreach ($functions as $f) {
		if ($f['has_body'] && $f['loc'] > $min_loc) {
			$rows[] = array('file' => $f['file'], 'symbol' => ($f['class'] ? $f['class'] . '::' : '') . $f['name'] . '()', 'line' => $f['line'], 'loc' => $f['loc'], 'visibility' => $f['visibility']);
		}
	}
	$sections['mon'] = array('title' => "Mon: oversized functions (> {$min_loc} code lines)", 'total' => count($rows), 'rows' => atlas_top($rows, 'loc', $top));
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
	$sections['tue'] = array('title' => 'Tue: hard coupling (::get_instance()/::instance()/$mwai/new AIPS_* inside methods; container fallbacks in constructors excluded)', 'total' => count($rows), 'rows' => atlas_top($rows, 'score', $top));
}

if (in_array($lens, array('wed', 'all'), true)) {
	$sections['wed_hints'] = array('title' => 'Wed: parameters type-hinted on a concrete class that implements an interface', 'total' => count($concrete_hints), 'rows' => array_slice($concrete_hints, 0, $top));
	$sections['wed_gaps'] = array('title' => 'Wed: public methods an implementation exposes beyond its interface(s)', 'total' => count($iface_gaps), 'rows' => atlas_top($iface_gaps, 'count', $top));
}

if (in_array($lens, array('thu', 'all'), true)) {
	$rows = array();
	foreach ($option_uses as $name => $by_file) {
		$files_using = array_keys($by_file);
		$rows[] = array('option' => $name, 'files' => count($files_using), 'uses' => array_sum($by_file), 'where' => implode(', ', array_map('basename', array_slice($files_using, 0, 4))) . (count($files_using) > 4 ? ', ...' : ''));
	}
	$sections['thu'] = array('title' => 'Thu: hardcoded aips_* option-name literals in get/update/add/delete_option() calls (rank by spread). Magic numbers: search with rg.', 'total' => count($rows), 'rows' => atlas_top($rows, 'files', $top));
}

if (in_array($lens, array('fri', 'all'), true)) {
	$sections['fri_god'] = array('title' => 'Fri: largest classes (god-object candidates)', 'total' => count($god), 'rows' => atlas_top($god, 'loc', $top));
	$rows = array();
	foreach ($wpdb_leaks as $file => $count) {
		$rows[] = array('file' => $file, 'wpdb_calls' => $count);
	}
	$sections['fri_wpdb'] = array('title' => 'Fri: $wpdb-> usage outside *-repository.php (broader than lint:repository-boundary, which checks only controllers/services; DB manager/migrations are expected)', 'total' => count($rows), 'rows' => atlas_top($rows, 'wpdb_calls', $top));
}

if (in_array($lens, array('sat', 'all'), true)) {
	$rows = array();
	foreach ($functions as $f) {
		if (!$f['has_doc'] && isset($recent[$f['file']])) {
			$rows[] = array('file' => $f['file'], 'symbol' => ($f['class'] ? $f['class'] . '::' : '') . $f['name'] . '()', 'line' => $f['line'], 'loc' => $f['loc']);
		}
	}
	$sections['sat'] = array('title' => "Sat: functions without a DocBlock in files changed in the last {$since_days} days (" . count($recent) . ' files changed)', 'total' => count($rows), 'rows' => atlas_top($rows, 'loc', $top));
}

if (in_array($lens, array('sun', 'all'), true)) {
	$sections['sun_dead'] = array('title' => 'Sun: private methods with no reference in their own file (verify: dynamic calls and hooks can hide uses)', 'total' => count($dead_private), 'rows' => atlas_top($dead_private, 'loc', $top));
	$sections['sun_naming'] = array('title' => 'Sun: names that break the AIPS_* / class-aips-*.php convention', 'total' => count($naming), 'rows' => array_slice($naming, 0, $top));
}

$summary = array(
	'files' => count($file_rows),
	'classes' => count($classes),
	'functions' => count($functions),
	'largest_files' => atlas_top(array_values($file_rows), 'loc', min($top, 10)),
);

if ($as_json) {
	echo json_encode(array('summary' => $summary, 'sections' => $sections), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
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
echo "Scanned {$summary['files']} files, {$summary['classes']} class-likes, {$summary['functions']} functions under ai-post-scheduler/includes/.\n";
echo "LOC for functions counts lines that contain code (blank and comment-only lines excluded).\n\n";
echo "## Largest files\n\n";
atlas_table($summary['largest_files']);
foreach ($sections as $s) {
	echo "## {$s['title']}\n\n";
	echo "Total candidates: {$s['total']} (showing up to {$top})\n\n";
	atlas_table($s['rows']);
}

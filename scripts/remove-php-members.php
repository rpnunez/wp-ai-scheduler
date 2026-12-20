<?php
/**
 * Remove class methods and class constants from a PHP file, with their docblocks.
 *
 * Companion to scripts/dead-code-scan.php: once a candidate is verified as dead,
 * this deletes it cleanly instead of hand-editing line ranges.
 *
 * Usage:
 *   php scripts/remove-php-members.php <file> <Member> [<Member> ...]
 *   php scripts/remove-php-members.php --dry-run <file> <Member> ...
 *
 * <Member> is a method name (e.g. get_jobs) or a constant name prefixed with
 * "const:" (e.g. const:STATUS_PROCESSING). Matching is by exact name within the
 * file; if a file declares the name in more than one class, qualify it as
 * Class::name (e.g. AIPS_Foo::get_jobs or AIPS_Foo::const:BAR).
 *
 * For each member the script removes, using token_get_all():
 *   - the docblock and any attributes or modifiers directly above it,
 *   - the declaration itself (through the closing brace or semicolon),
 *   - one following blank line, so the surrounding spacing stays tidy.
 * Constants are removed only when declared alone (const A = 1;), not from a
 * grouped "const A = 1, B = 2;" statement. Abstract or interface methods
 * (ending in ";") are supported.
 *
 * The script fails (exit 1) without writing anything when a member is not found
 * or is ambiguous. It does not check whether the member is still referenced:
 * run scripts/dead-code-scan.php and grep before removing anything.
 */

$args    = array_slice($argv, 1);
$dry_run = false;
if (isset($args[0]) && $args[0] === '--dry-run') {
	$dry_run = true;
	array_shift($args);
}
if (count($args) < 2) {
	fwrite(STDERR, "Usage: php scripts/remove-php-members.php [--dry-run] <file> <Member> [<Member> ...]\n");
	exit(2);
}
$file    = array_shift($args);
$members = $args;
if (!is_file($file)) {
	fwrite(STDERR, "File not found: $file\n");
	exit(2);
}

$src  = file_get_contents($file);
$toks = token_get_all($src);
$n    = count($toks);

// Byte offset of every token.
$offsets = array();
$pos     = 0;
for ($i = 0; $i < $n; $i++) {
	$offsets[$i] = $pos;
	$pos        += strlen(is_array($toks[$i]) ? $toks[$i][1] : $toks[$i]);
}
$offsets[$n] = $pos;

function tok_id($t) { return is_array($t) ? $t[0] : null; }
function tok_text($t) { return is_array($t) ? $t[1] : $t; }

// Find declarations: [kind, class, name, start_token, end_token_inclusive].
$decls      = array();
$class      = null;
$depth      = 0;
$classDepth = -1;
$modifiers  = array(T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL);
if (defined('T_READONLY')) $modifiers[] = T_READONLY;

/** Walk back from a declaration keyword over modifiers, attributes, whitespace and a docblock. */
function decl_start($toks, $i, $modifiers) {
	$start = $i;
	$k     = $i - 1;
	while ($k >= 0) {
		$id = tok_id($toks[$k]);
		if ($id === T_WHITESPACE) { $k--; continue; }
		if (in_array($id, $modifiers, true)) { $start = $k; $k--; continue; }
		if ($id === T_DOC_COMMENT) { $start = $k; break; }
		if (defined('T_ATTRIBUTE') && tok_text($toks[$k]) === ']') {
			// Skip back over a #[...] attribute.
			$d = 0;
			while ($k >= 0) {
				$t = tok_text($toks[$k]);
				if ($t === ']') $d++;
				if ($t === '[') $d--;
				if (tok_id($toks[$k]) === T_ATTRIBUTE) { $d--; }
				if ($d <= 0 && tok_id($toks[$k]) === T_ATTRIBUTE) break;
				$k--;
			}
			$start = $k;
			$k--;
			continue;
		}
		break;
	}
	return $start;
}

for ($i = 0; $i < $n; $i++) {
	$t  = $toks[$i];
	$id = tok_id($t);
	if ($id === null) {
		if ($t === '{') $depth++;
		if ($t === '}') {
			$depth--;
			if ($class !== null && $depth === $classDepth) { $class = null; $classDepth = -1; }
		}
		continue;
	}
	if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; continue; }
	if (in_array($id, array(T_CLASS, T_INTERFACE, T_TRAIT), true)) {
		$p = $i - 1; while ($p >= 0 && tok_id($toks[$p]) === T_WHITESPACE) $p--;
		if ($p >= 0 && tok_id($toks[$p]) === T_DOUBLE_COLON) continue;
		$j = $i + 1; while ($j < $n && tok_id($toks[$j]) === T_WHITESPACE) $j++;
		if ($j < $n && tok_id($toks[$j]) === T_STRING) { $class = $toks[$j][1]; $classDepth = $depth; }
		continue;
	}
	if ($class === null || $depth !== $classDepth + 1) continue;
	if ($id === T_FUNCTION) {
		$j = $i + 1; while ($j < $n && (tok_id($toks[$j]) === T_WHITESPACE || $toks[$j] === '&')) $j++;
		if ($j >= $n || tok_id($toks[$j]) !== T_STRING) continue;
		$name = $toks[$j][1];
		// Find the body: first '{' or ';' at this nesting level after the parameter list.
		$k = $j + 1; $paren = 0; $end = null;
		for (; $k < $n; $k++) {
			$tt = tok_text($toks[$k]);
			if ($tt === '(') $paren++;
			if ($tt === ')') $paren--;
			if ($paren === 0 && $tt === ';') { $end = $k; break; }
			if ($paren === 0 && $tt === '{') {
				$d = 0;
				for (; $k < $n; $k++) {
					$tt = tok_text($toks[$k]);
					$tid = tok_id($toks[$k]);
					if ($tt === '{' || $tid === T_CURLY_OPEN || $tid === T_DOLLAR_OPEN_CURLY_BRACES) $d++;
					if ($tt === '}') { $d--; if ($d === 0) { $end = $k; break; } }
				}
				break;
			}
		}
		if ($end === null) continue;
		$decls[] = array('method', $class, $name, decl_start($toks, $i, $modifiers), $end);
		continue;
	}
	if ($id === T_CONST) {
		$names = array(); $k = $i + 1; $end = null;
		for (; $k < $n; $k++) {
			if ($toks[$k] === ';') { $end = $k; break; }
			if (tok_id($toks[$k]) === T_STRING) {
				$m = $k + 1; while (tok_id($toks[$m]) === T_WHITESPACE) $m++;
				if ($toks[$m] === '=') $names[] = $toks[$k][1];
			}
		}
		if ($end !== null && count($names) === 1) {
			$decls[] = array('const', $class, $names[0], decl_start($toks, $i, $modifiers), $end);
		}
	}
}

// Resolve requested members.
$ranges = array();
$errors = array();
foreach ($members as $spec) {
	$want_class = null;
	if (strpos($spec, '::') !== false) list($want_class, $spec) = explode('::', $spec, 2);
	$kind = 'method';
	if (strpos($spec, 'const:') === 0) { $kind = 'const'; $spec = substr($spec, 6); }
	$hits = array();
	foreach ($decls as $d) {
		if ($d[0] === $kind && $d[2] === $spec && ($want_class === null || $d[1] === $want_class)) $hits[] = $d;
	}
	if (count($hits) !== 1) {
		$errors[] = sprintf('%s %s%s: %d matches', $kind, $want_class ? "$want_class::" : '', $spec, count($hits));
		continue;
	}
	$ranges[] = $hits[0];
}
if ($errors) {
	fwrite(STDERR, "Nothing written.\n  " . implode("\n  ", $errors) . "\n");
	exit(1);
}

// Convert to byte ranges: from the start of the first line of the declaration
// through the end of its last line, plus one following blank line.
$byte_ranges = array();
foreach ($ranges as $r) {
	$from = $offsets[$r[3]];
	$ls   = strrpos(substr($src, 0, $from), "\n");
	$from = ($ls === false) ? 0 : $ls + 1;
	$to   = $offsets[$r[4] + 1];
	$nl   = strpos($src, "\n", $to);
	$to   = ($nl === false) ? strlen($src) : $nl + 1;
	// Swallow one following whitespace-only line.
	if (preg_match('/\G[ \t]*\r?\n/', $src, $m, 0, $to)) $to += strlen($m[0]);
	$byte_ranges[] = array($from, $to, $r);
}
usort($byte_ranges, function ($a, $b) { return $b[0] - $a[0]; });

$out = $src;
foreach ($byte_ranges as $br) {
	list($from, $to, $r) = $br;
	printf("%s %s::%s  lines %d-%d\n", $dry_run ? 'would remove' : 'removed', $r[1], $r[2],
		substr_count($src, "\n", 0, $from) + 1, substr_count($src, "\n", 0, $to));
	$out = substr($out, 0, $from) . substr($out, $to);
}
if (!$dry_run) file_put_contents($file, $out);

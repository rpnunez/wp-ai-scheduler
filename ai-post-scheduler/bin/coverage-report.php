#!/usr/bin/env php
<?php
/**
 * Per-file PHPUnit coverage report.
 *
 * Reads a Clover XML file written by PHPUnit (--coverage-clover) and prints
 * line coverage for each source file, the files with the most missed lines
 * first, plus the methods that never ran. Use it to track progress toward
 * full coverage and to pick the next files to test.
 *
 * Usage:
 *   php bin/coverage-report.php <clover.xml> [--limit=N] [--csv=path] [--min=PCT]
 *
 *   --limit=N   Rows to print (default 40, 0 for all).
 *   --csv=path  Also write every file to a CSV (file, lines, covered, missed,
 *               line %, methods, methods never run, their names).
 *   --min=PCT   Exit with status 1 when total line coverage is below PCT.
 *
 * `make coverage-report` runs the suite with Clover output and then this script.
 *
 * @package AI_Post_Scheduler
 */

if (php_sapi_name() !== 'cli') {
	die("This script must be run from the command line.\n");
}

$args    = array_slice($argv, 1);
$clover  = '';
$limit   = 40;
$csv     = '';
$minimum = null;

foreach ($args as $arg) {
	if (0 === strpos($arg, '--limit=')) {
		$limit = max(0, (int) substr($arg, 8));
	} elseif (0 === strpos($arg, '--csv=')) {
		$csv = substr($arg, 6);
	} elseif (0 === strpos($arg, '--min=')) {
		$minimum = (float) substr($arg, 6);
	} elseif ('' === $clover) {
		$clover = $arg;
	}
}

if ('' === $clover || !is_readable($clover)) {
	fwrite(STDERR, "Usage: php bin/coverage-report.php <clover.xml> [--limit=N] [--csv=path] [--min=PCT]\n");
	exit(2);
}

$xml = simplexml_load_file($clover);
if (false === $xml) {
	fwrite(STDERR, "Could not parse {$clover}.\n");
	exit(2);
}

$plugin_dir = str_replace('\\', '/', dirname(__DIR__)) . '/';
$files      = array();

foreach ($xml->xpath('//file') as $file) {
	$metrics = $file->metrics;
	$lines   = (int) $metrics['statements'];
	$covered = (int) $metrics['coveredstatements'];

	$never_run = array();
	$methods   = 0;
	foreach ($file->line as $line) {
		if ('method' !== (string) $line['type']) {
			continue;
		}
		$methods++;
		if (0 === (int) $line['count']) {
			$never_run[] = (string) $line['name'];
		}
	}

	// Normalize Windows separators from host-side runs.
	$name = str_replace('\\', '/', (string) $file['name']);
	// Clover paths are absolute and differ between the container and the host.
	$position = strpos($name, '/includes/');
	if (false !== $position) {
		$name = substr($name, $position + 1);
	} elseif (0 === strpos($name, $plugin_dir)) {
		$name = substr($name, strlen($plugin_dir));
	}

	$files[] = array(
		'file'      => $name,
		'lines'     => $lines,
		'covered'   => $covered,
		'missed'    => $lines - $covered,
		'percent'   => $lines > 0 ? round(100 * $covered / $lines, 1) : 100.0,
		'methods'   => $methods,
		'never_run' => $never_run,
	);
}

usort($files, static function ($a, $b) {
	return $b['missed'] <=> $a['missed'] ?: strcmp($a['file'], $b['file']);
});

$total_lines   = array_sum(array_column($files, 'lines'));
$total_covered = array_sum(array_column($files, 'covered'));
$total_percent = $total_lines > 0 ? 100 * $total_covered / $total_lines : 100.0;
$complete      = count(array_filter($files, static function ($row) {
	return 0 === $row['missed'];
}));
$untested      = count(array_filter($files, static function ($row) {
	return $row['lines'] > 0 && 0 === $row['covered'];
}));

printf(
	"Lines: %.2f%% (%d of %d), %d missed. Files: %d, %d at 100%%, %d at 0%%.\n\n",
	$total_percent,
	$total_covered,
	$total_lines,
	$total_lines - $total_covered,
	count($files),
	$complete,
	$untested
);

printf("%7s  %6s  %s\n", 'Missed', 'Lines%', 'File (methods never run)');
$shown = 0;
foreach ($files as $row) {
	if (0 === $row['missed'] || ($limit > 0 && $shown >= $limit)) {
		break;
	}
	printf(
		"%7d  %5.1f%%  %s (%d/%d)\n",
		$row['missed'],
		$row['percent'],
		$row['file'],
		count($row['never_run']),
		$row['methods']
	);
	$shown++;
}

if ('' !== $csv) {
	$handle = fopen($csv, 'w');
	if (false === $handle) {
		fwrite(STDERR, "Could not write {$csv}.\n");
		exit(2);
	}
	fputcsv($handle, array('file', 'lines', 'covered', 'missed', 'line_pct', 'methods', 'methods_never_run', 'never_run_method_names'));
	foreach ($files as $row) {
		fputcsv($handle, array(
			$row['file'],
			$row['lines'],
			$row['covered'],
			$row['missed'],
			$row['percent'],
			$row['methods'],
			count($row['never_run']),
			implode(' ', $row['never_run']),
		));
	}
	fclose($handle);
	echo "\nCSV written to {$csv}\n";
}

if (null !== $minimum && $total_percent < $minimum) {
	printf("\nLine coverage %.2f%% is below the required %.2f%%.\n", $total_percent, $minimum);
	exit(1);
}

exit(0);

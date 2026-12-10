<?php
/**
 * AIPS Bench external HTTP fixture router.
 *
 * Run with PHP's development server, for example:
 *   php -S 127.0.0.1:8787 router.php
 *
 * Configuration is supplied through AIPS_BENCH_HTTP_CONFIG as JSON. The
 * router deliberately has no WordPress dependency so its delay and failures
 * execute outside the measured WordPress PHP request.
 */

declare(strict_types=1);

$config = array(
	'delay_ms' => 0,
	'status' => 200,
	'body' => array('text' => 'AIPS Bench HTTP fixture'),
	'malformed' => false,
	'health_path' => '/health',
);
$raw_config = getenv('AIPS_BENCH_HTTP_CONFIG');
if (false !== $raw_config && '' !== $raw_config) {
	$decoded = json_decode($raw_config, true);
	if (is_array($decoded)) {
		$config = array_merge($config, $decoded);
	}
}

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === $config['health_path']) {
	header('Content-Type: application/json');
	echo json_encode(array('ok' => true), JSON_UNESCAPED_SLASHES);
	return;
}

$delay = max(0, min(30000, (int) $config['delay_ms']));
if ($delay > 0) {
	usleep($delay * 1000);
}

$status = max(100, min(599, (int) $config['status']));
http_response_code($status);
if (!empty($config['malformed'])) {
	header('Content-Type: application/json');
	echo '{malformed fixture';
	return;
}

header('Content-Type: application/json');
$body = $config['body'];
if (!is_array($body)) {
	$body = array('value' => $body);
}
echo json_encode($body, JSON_UNESCAPED_SLASHES);

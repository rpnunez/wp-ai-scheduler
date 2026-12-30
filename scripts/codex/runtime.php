<?php
/**
 * Development-only Codex bootstrap: PHP auto-prepend and WordPress MU plugin.
 * Mounted by the cloud profile, never loaded by the distributable AIPS plugin.
 */

// Auto-prepend executes before WordPress defines ABSPATH.
if ('/opt/aips-codex/runtime.php' !== __FILE__ && !defined('ABSPATH')) {
	exit;
}

$aips_codex_proxy = getenv('HTTPS_PROXY') ?: getenv('https_proxy');
$aips_codex_parts = $aips_codex_proxy ? parse_url($aips_codex_proxy) : false;
if (is_array($aips_codex_parts) && !defined('WP_PROXY_HOST')) {
	define('WP_PROXY_HOST', $aips_codex_parts['host']);
	define('WP_PROXY_PORT', $aips_codex_parts['port'] ?? ('https' === ($aips_codex_parts['scheme'] ?? '') ? 443 : 80));
	define('WP_PROXY_BYPASS_HOSTS', getenv('NO_PROXY') ?: 'localhost,127.0.0.1,db,web');
	if (isset($aips_codex_parts['user'])) {
		define('WP_PROXY_USERNAME', rawurldecode($aips_codex_parts['user']));
		define('WP_PROXY_PASSWORD', rawurldecode($aips_codex_parts['pass'] ?? ''));
	}
}

// Trust only the configured preview origin, never an arbitrary forwarded host.
$aips_codex_origin = getenv('AIPS_CODEX_PREVIEW_URL');
$aips_codex_host = $aips_codex_origin ? parse_url($aips_codex_origin, PHP_URL_HOST) : false;
if ($aips_codex_host && isset($_SERVER['HTTP_HOST']) &&
	0 === strcasecmp($_SERVER['HTTP_HOST'], $aips_codex_host)) {
	if (!defined('WP_HOME')) {
		define('WP_HOME', $aips_codex_origin);
	}
	if (!defined('WP_SITEURL')) {
		define('WP_SITEURL', $aips_codex_origin);
	}
	$_SERVER['HTTPS'] = 'on';
	$_SERVER['SERVER_PORT'] = '443';
}

// WordPress otherwise supplies its own CA bundle instead of the managed CA.
if (function_exists('add_filter')) {
    add_filter('http_request_args', function ($args, $url) {
		$args['sslcertificates'] = '/etc/ssl/certs/ca-certificates.crt';
		// WP-CLI validates download hosts with container DNS before using the
		// managed proxy. DNS is unavailable there, but the proxy resolves the
		// official WordPress plugin archive host itself.
		$parts = parse_url($url);
		if (is_array($parts) && 'https' === ($parts['scheme'] ?? '') &&
			'downloads.wordpress.org' === ($parts['host'] ?? '') &&
			!isset($parts['user']) && !isset($parts['pass']) &&
			!isset($parts['port']) &&
			str_starts_with($parts['path'] ?? '', '/plugin/')) {
			$args['reject_unsafe_urls'] = false;
		}
		return $args;
	}, 10, 2);
}
unset($aips_codex_proxy, $aips_codex_parts, $aips_codex_origin, $aips_codex_host);

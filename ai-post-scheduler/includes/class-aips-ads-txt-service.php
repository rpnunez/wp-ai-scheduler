<?php
/**
 * Ads.txt Service
 *
 * Stores, validates and serves the site's ads.txt (IAB Tech Lab ads.txt 1.1).
 *
 * The body is kept in a non-autoloaded option and is only served once the
 * admin turns the "managed" switch on. Serving happens on `parse_request`
 * for an exact `/ads.txt` request at the domain root, before WordPress
 * builds a query, so neither the 404 handler nor canonical redirects run.
 *
 * Validation returns per-line errors (lines buyers would ignore or misread:
 * missing fields, a bad advertising-system domain, an unknown relationship)
 * and warnings (lines that are valid but suspicious: unknown variables,
 * duplicates, extra fields). Saving refuses hard errors so a typo cannot
 * silently drop an authorized seller; warnings are saved.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Ads_Txt_Service
 */
class AIPS_Ads_Txt_Service {

	/**
	 * Option holding the ads.txt body (not autoloaded).
	 */
	const BODY_OPTION = 'aips_ads_txt_body';

	/**
	 * Option holding the "managed by AIPS" switch (not autoloaded; default off).
	 */
	const ENABLED_OPTION = 'aips_ads_txt_enabled';

	/**
	 * Largest body accepted, in bytes (after line endings are normalized).
	 */
	const MAX_BYTES = 65536;

	/**
	 * Browser/proxy cache lifetime of the served file, in seconds.
	 */
	const CACHE_MAX_AGE = 300;

	/**
	 * Request path the file is served at.
	 */
	const REQUEST_PATH = '/ads.txt';

	/**
	 * Allowed values of the third field of a data record.
	 *
	 * @var string[]
	 */
	const RELATIONSHIPS = array('DIRECT', 'RESELLER');

	/**
	 * Variables defined by ads.txt 1.1 (names are case-insensitive).
	 *
	 * @var string[]
	 */
	const VARIABLES = array('CONTACT', 'SUBDOMAIN', 'INVENTORYPARTNERDOMAIN', 'OWNERDOMAIN', 'MANAGERDOMAIN');

	/**
	 * Variables whose value must be a domain name.
	 *
	 * @var string[]
	 */
	const DOMAIN_VARIABLES = array('SUBDOMAIN', 'INVENTORYPARTNERDOMAIN', 'OWNERDOMAIN', 'MANAGERDOMAIN');

	/**
	 * @var AIPS_Config
	 */
	private $config;

	/**
	 * @param AIPS_Config|null $config Config.
	 */
	public function __construct(?AIPS_Config $config = null) {
		$this->config = $config ?: AIPS_Config::get_instance();
	}

	// ------------------------------------------------------------------
	// Storage
	// ------------------------------------------------------------------

	/**
	 * Stored ads.txt body (normalized), or '' when none was saved.
	 *
	 * @return string
	 */
	public function get_body(): string {
		$body = $this->config->has_option(self::BODY_OPTION)
			? $this->config->get_option(self::BODY_OPTION)
			: '';
		return is_string($body) ? $body : '';
	}

	/**
	 * Whether the admin turned on serving /ads.txt from the plugin.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->config->has_option(self::ENABLED_OPTION)
			&& (bool) (int) $this->config->get_option(self::ENABLED_OPTION);
	}

	/**
	 * Validate and store the body and the managed switch.
	 *
	 * Nothing is stored when the body has hard errors (including the size
	 * cap); warnings do not block saving.
	 *
	 * @param string $body    Raw body as typed.
	 * @param bool   $enabled Whether to serve /ads.txt.
	 * @return array{saved:bool, body:string, validation:array}
	 */
	public function save(string $body, bool $enabled): array {
		$normalized = $this->normalize($body);
		$validation = $this->validate($normalized, true);

		if (!$validation['valid']) {
			return array(
				'saved'      => false,
				'body'       => $normalized,
				'validation' => $validation,
			);
		}

		// update_option() returns false when the value is unchanged, so only
		// write what changed; the autoload flag is applied on every write.
		if ($normalized !== $this->get_body()) {
			$this->config->set_option(self::BODY_OPTION, $normalized, false);
		}
		$enabled_value = $enabled ? 1 : 0;
		if ($enabled !== $this->is_enabled() || !$this->config->has_option(self::ENABLED_OPTION)) {
			$this->config->set_option(self::ENABLED_OPTION, $enabled_value, false);
		}

		return array(
			'saved'      => true,
			'body'       => $normalized,
			'validation' => $validation,
		);
	}

	/**
	 * Everything the admin screen shows about ads.txt.
	 *
	 * @return array
	 */
	public function get_state(): array {
		$body           = $this->get_body();
		$enabled        = $this->is_enabled();
		$served_at_root = $this->is_served_at_root();
		$physical       = $this->physical_file_exists();

		return array(
			'body'                 => $body,
			'enabled'              => $enabled,
			'validation'           => $this->validate($body, true),
			'public_url'           => $this->get_public_url(),
			'served_at_root'       => $served_at_root,
			'physical_file_exists' => $physical,
			'is_serving'           => $enabled && $served_at_root && !$physical && trim($body) !== '',
			'max_bytes'            => self::MAX_BYTES,
		);
	}

	// ------------------------------------------------------------------
	// Parsing and validation
	// ------------------------------------------------------------------

	/**
	 * Normalize a body: UTF-8 BOM removed, CRLF/CR turned into LF, invalid
	 * UTF-8 and control characters (other than tab and LF) removed, trailing
	 * whitespace trimmed from each line, and exactly one final newline.
	 *
	 * @param string $body Raw body.
	 * @return string Normalized body ('' when there is no content).
	 */
	public function normalize(string $body): string {
		if (strncmp($body, "\xEF\xBB\xBF", 3) === 0) {
			$body = substr($body, 3);
		}
		$body = str_replace(array("\r\n", "\r"), "\n", $body);
		$body = wp_check_invalid_utf8($body, true);
		$body = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $body);

		$lines = explode("\n", $body);
		foreach ($lines as $i => $line) {
			$lines[$i] = rtrim($line, " \t");
		}
		$body = rtrim(implode("\n", $lines), "\n");

		return $body === '' ? '' : $body . "\n";
	}

	/**
	 * Parse a body into typed lines.
	 *
	 * Each entry has `line` (1-based), `type` (blank, comment, record,
	 * variable or invalid) and, by type, `domain`, `publisher_id`,
	 * `relationship`, `cert_authority_id`, `extra_fields`, `extension`
	 * (records) or `name`, `value` (variables). `raw` is the line as stored.
	 *
	 * @param string $body Body (normalized or not).
	 * @return array[]
	 */
	public function parse(string $body): array {
		$body = str_replace(array("\r\n", "\r"), "\n", $body);
		$body = rtrim($body, "\n");
		if ($body === '') {
			return array();
		}

		$parsed = array();
		foreach (explode("\n", $body) as $index => $raw) {
			$parsed[] = $this->parse_line($raw, $index + 1);
		}
		return $parsed;
	}

	/**
	 * Parse one line.
	 *
	 * @param string $raw  Line without its newline.
	 * @param int    $line 1-based line number.
	 * @return array
	 */
	private function parse_line(string $raw, int $line): array {
		$entry = array('line' => $line, 'raw' => $raw);

		// Everything after "#" is a comment (inline comments are allowed).
		$hash    = strpos($raw, '#');
		$content = trim($hash === false ? $raw : substr($raw, 0, $hash));

		if ($content === '') {
			$entry['type'] = (trim($raw) === '') ? 'blank' : 'comment';
			return $entry;
		}

		// Variable: NAME=value, where NAME has no dot or comma (so a record's
		// domain can never be mistaken for one).
		if (preg_match('/^([A-Za-z][A-Za-z0-9_-]*)\s*=\s*(.*)$/', $content, $m)) {
			$entry['type']  = 'variable';
			$entry['name']  = strtoupper($m[1]);
			$entry['value'] = trim($m[2]);
			return $entry;
		}

		// Data record: fields before an optional ";" extension.
		$extension = '';
		$semicolon = strpos($content, ';');
		if ($semicolon !== false) {
			$extension = trim(substr($content, $semicolon + 1));
			$content   = substr($content, 0, $semicolon);
		}

		$fields = array_map('trim', explode(',', $content));

		$entry['type']              = 'record';
		$entry['domain']            = isset($fields[0]) ? $fields[0] : '';
		$entry['publisher_id']      = isset($fields[1]) ? $fields[1] : '';
		$entry['relationship']      = isset($fields[2]) ? $fields[2] : '';
		$entry['cert_authority_id'] = isset($fields[3]) ? $fields[3] : '';
		$entry['field_count']       = count($fields);
		$entry['extension']         = $extension;

		return $entry;
	}

	/**
	 * Validate a body.
	 *
	 * Errors and warnings are lists of `line` (0 for the whole file),
	 * `code`, `message` and `content` (the line, trimmed and shortened).
	 *
	 * @param string $body             Body to check.
	 * @param bool   $already_normalized Whether $body went through normalize().
	 * @return array{valid:bool, errors:array[], warnings:array[], stats:array}
	 */
	public function validate(string $body, bool $already_normalized = false): array {
		if (!$already_normalized) {
			$body = $this->normalize($body);
		}

		$errors   = array();
		$warnings = array();
		$stats    = array(
			'lines'     => 0,
			'records'   => 0,
			'direct'    => 0,
			'reseller'  => 0,
			'variables' => 0,
			'comments'  => 0,
			'bytes'     => strlen($body),
		);

		if (strlen($body) > self::MAX_BYTES) {
			$errors[] = $this->issue(0, 'too_large', sprintf(
				/* translators: 1: size of the file in KB, 2: maximum size in KB */
				__('ads.txt is %1$s KB; the most that can be saved is %2$s KB.', 'ai-post-scheduler'),
				number_format_i18n(strlen($body) / 1024, 1),
				number_format_i18n(self::MAX_BYTES / 1024)
			), '');

			return array('valid' => false, 'errors' => $errors, 'warnings' => $warnings, 'stats' => $stats);
		}

		$seen = array();
		foreach ($this->parse($body) as $entry) {
			$stats['lines']++;
			$line    = $entry['line'];
			$content = $entry['raw'];

			switch ($entry['type']) {
				case 'blank':
					break;

				case 'comment':
					$stats['comments']++;
					break;

				case 'variable':
					$stats['variables']++;
					$this->check_variable($entry, $errors, $warnings);
					break;

				case 'record':
					$ok = $this->check_record($entry, $errors, $warnings);
					if (!$ok) {
						break;
					}
					$stats['records']++;
					$relationship = strtoupper($entry['relationship']);
					$stats[strtolower($relationship)]++;

					$key = strtolower($entry['domain']) . '|' . strtolower($entry['publisher_id']) . '|' . $relationship;
					if (isset($seen[$key])) {
						$warnings[] = $this->issue($line, 'duplicate_record', sprintf(
							/* translators: %d: line number of the first copy */
							__('Same seller as line %d.', 'ai-post-scheduler'),
							$seen[$key]
						), $content);
					} else {
						$seen[$key] = $line;
					}
					break;
			}
		}

		if (trim($body) === '') {
			$warnings[] = $this->issue(0, 'empty', __('ads.txt is empty. Nothing is served until it has at least one line.', 'ai-post-scheduler'), '');
		} elseif ($stats['records'] === 0 && empty($errors)) {
			$warnings[] = $this->issue(0, 'no_records', __('There are no seller records. Buyers read a file without records as "no authorized sellers".', 'ai-post-scheduler'), '');
		}

		return array(
			'valid'    => empty($errors),
			'errors'   => $errors,
			'warnings' => $warnings,
			'stats'    => $stats,
		);
	}

	/**
	 * Check a data record.
	 *
	 * @param array $entry    Parsed record.
	 * @param array $errors   Errors (appended to).
	 * @param array $warnings Warnings (appended to).
	 * @return bool Whether the record is usable (no errors).
	 */
	private function check_record(array $entry, array &$errors, array &$warnings): bool {
		$line    = $entry['line'];
		$content = $entry['raw'];

		if ($entry['field_count'] < 3 || $entry['domain'] === '' || $entry['publisher_id'] === '' || $entry['relationship'] === '') {
			$errors[] = $this->issue($line, 'missing_fields', __('A seller record needs at least three comma-separated fields: advertising system domain, publisher account ID and DIRECT or RESELLER.', 'ai-post-scheduler'), $content);
			return false;
		}

		$ok = true;

		if (!$this->is_valid_domain($entry['domain'])) {
			$ok       = false;
			$errors[] = $this->issue($line, 'invalid_domain', sprintf(
				/* translators: %s: the value found in the first field */
				__('"%s" is not a domain name. The first field is the advertising system\'s domain, such as google.com, without http:// or a path.', 'ai-post-scheduler'),
				$entry['domain']
			), $content);
		}

		if (!in_array(strtoupper($entry['relationship']), self::RELATIONSHIPS, true)) {
			$ok       = false;
			$errors[] = $this->issue($line, 'invalid_relationship', sprintf(
				/* translators: %s: the value found in the third field */
				__('"%s" is not a valid relationship. The third field must be DIRECT or RESELLER.', 'ai-post-scheduler'),
				$entry['relationship']
			), $content);
		}

		if (preg_match('/\s/', $entry['publisher_id'])) {
			$warnings[] = $this->issue($line, 'publisher_id_whitespace', __('The publisher account ID contains a space. Check that a comma is not missing.', 'ai-post-scheduler'), $content);
		}

		if ($entry['cert_authority_id'] !== '' && !preg_match('/^[A-Za-z0-9]+$/', $entry['cert_authority_id'])) {
			$warnings[] = $this->issue($line, 'invalid_cert_authority', __('The certification authority ID (fourth field) should contain only letters and digits.', 'ai-post-scheduler'), $content);
		}

		if ($entry['field_count'] > 4) {
			$warnings[] = $this->issue($line, 'extra_fields', __('This record has more than four fields; buyers ignore the extra ones. Put extension data after a semicolon instead.', 'ai-post-scheduler'), $content);
		}

		return $ok;
	}

	/**
	 * Check a variable line.
	 *
	 * @param array $entry    Parsed variable.
	 * @param array $errors   Errors (appended to).
	 * @param array $warnings Warnings (appended to).
	 * @return void
	 */
	private function check_variable(array $entry, array &$errors, array &$warnings): void {
		$line    = $entry['line'];
		$content = $entry['raw'];
		$name    = $entry['name'];
		$value   = $entry['value'];

		if (!in_array($name, self::VARIABLES, true)) {
			$warnings[] = $this->issue($line, 'unknown_variable', sprintf(
				/* translators: 1: variable name, 2: list of known variable names */
				__('"%1$s" is not an ads.txt variable; buyers ignore it. Known variables: %2$s.', 'ai-post-scheduler'),
				$name,
				implode(', ', self::VARIABLES)
			), $content);
			return;
		}

		if ($value === '') {
			$errors[] = $this->issue($line, 'empty_variable', sprintf(
				/* translators: %s: variable name */
				__('%s has no value.', 'ai-post-scheduler'),
				$name
			), $content);
			return;
		}

		if (in_array($name, self::DOMAIN_VARIABLES, true)) {
			// MANAGERDOMAIN may carry a country code: "example.com,US".
			$domain = $value;
			if ($name === 'MANAGERDOMAIN' && strpos($value, ',') !== false) {
				list($domain, $country) = array_map('trim', explode(',', $value, 2));
				if (!preg_match('/^[A-Za-z]{2}$/', $country)) {
					$warnings[] = $this->issue($line, 'invalid_country', __('The country after the MANAGERDOMAIN domain should be a two-letter code, such as US.', 'ai-post-scheduler'), $content);
				}
			}
			if (!$this->is_valid_domain($domain)) {
				$errors[] = $this->issue($line, 'invalid_domain', sprintf(
					/* translators: 1: variable name, 2: the value found */
					__('%1$s must be a domain name; "%2$s" is not.', 'ai-post-scheduler'),
					$name,
					$domain
				), $content);
			}
		}
	}

	/**
	 * Whether a value is a plain domain name (no scheme, port or path).
	 *
	 * @param string $domain Value.
	 * @return bool
	 */
	public function is_valid_domain(string $domain): bool {
		if ($domain === '' || strlen($domain) > 253) {
			return false;
		}
		$labels = explode('.', strtolower($domain));
		if (count($labels) < 2) {
			return false;
		}
		foreach ($labels as $label) {
			if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label)) {
				return false;
			}
		}
		// The top-level label must not be all digits (rules out IP addresses).
		return !ctype_digit(end($labels));
	}

	/**
	 * Build one issue.
	 *
	 * @param int    $line    1-based line (0 = whole file).
	 * @param string $code    Machine-readable code.
	 * @param string $message Message for the admin.
	 * @param string $content Line content.
	 * @return array
	 */
	private function issue(int $line, string $code, string $message, string $content): array {
		$content = trim($content);
		if (function_exists('mb_strlen') && mb_strlen($content) > 200) {
			$content = mb_substr($content, 0, 200) . '…';
		} elseif (strlen($content) > 200) {
			$content = substr($content, 0, 200) . '…';
		}

		return array(
			'line'    => $line,
			'code'    => $code,
			'message' => $message,
			'content' => $content,
		);
	}

	// ------------------------------------------------------------------
	// Environment checks
	// ------------------------------------------------------------------

	/**
	 * Whether the site lives at the domain root (ads.txt must be at
	 * https://example.com/ads.txt). False for subdirectory installs and for
	 * subdirectory multisite sub-sites, whose home URL has a path.
	 *
	 * @return bool
	 */
	public function is_served_at_root(): bool {
		$path = (string) wp_parse_url(home_url(), PHP_URL_PATH);
		return trim($path, '/') === '';
	}

	/**
	 * Address crawlers fetch: the root of the home URL's host.
	 *
	 * @return string
	 */
	public function get_public_url(): string {
		$home   = home_url();
		$scheme = (string) wp_parse_url($home, PHP_URL_SCHEME);
		$host   = (string) wp_parse_url($home, PHP_URL_HOST);
		$port   = wp_parse_url($home, PHP_URL_PORT);

		if ($host === '') {
			return home_url(self::REQUEST_PATH);
		}

		return ($scheme !== '' ? $scheme : 'https') . '://' . $host . ($port ? ':' . (int) $port : '') . self::REQUEST_PATH;
	}

	/**
	 * Whether a real ads.txt file sits where the web server would serve it
	 * before WordPress runs (in which case the plugin cannot answer).
	 *
	 * @return bool
	 */
	public function physical_file_exists(): bool {
		foreach ($this->get_physical_file_candidates() as $path) {
			if (@is_file($path)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may forbid the check.
				return true;
			}
		}
		return false;
	}

	/**
	 * Paths where a physical ads.txt would shadow the plugin: ABSPATH, the
	 * home path when WordPress has its own directory, and the document root.
	 *
	 * @return string[]
	 */
	protected function get_physical_file_candidates(): array {
		$dirs = array(ABSPATH);

		if (function_exists('get_home_path')) {
			$dirs[] = get_home_path();
		}
		if (!empty($_SERVER['DOCUMENT_ROOT']) && is_string($_SERVER['DOCUMENT_ROOT'])) {
			$dirs[] = wp_unslash($_SERVER['DOCUMENT_ROOT']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- filesystem path, only checked with is_file().
		}

		$paths = array();
		foreach ($dirs as $dir) {
			$dir = (string) $dir;
			if ($dir === '') {
				continue;
			}
			$paths[] = trailingslashit(wp_normalize_path($dir)) . 'ads.txt';
		}

		return array_values(array_unique($paths));
	}

	// ------------------------------------------------------------------
	// Serving
	// ------------------------------------------------------------------

	/**
	 * Hook the server into front-end requests.
	 *
	 * `parse_request` runs for every front-end request once WordPress has the
	 * request but before it queries posts, sends 404 headers or runs canonical
	 * redirects. Matching on the raw path (not rewrite rules) also works with
	 * plain permalinks and needs no rewrite flush.
	 *
	 * @return void
	 */
	public function register_frontend(): void {
		add_action('parse_request', array($this, 'maybe_serve'), 1);
	}

	/**
	 * Serve /ads.txt when this request is for it and serving is on.
	 *
	 * @return void
	 */
	public function maybe_serve(): void {
		if (!$this->is_ads_txt_request()) {
			return;
		}

		$response = $this->build_response();
		if ($response === null) {
			return;
		}

		$this->send($response);
	}

	/**
	 * Whether the current request is exactly GET or HEAD /ads.txt.
	 *
	 * @param string|null $request_uri Request URI (defaults to the current one).
	 * @param string|null $method      HTTP method (defaults to the current one).
	 * @return bool
	 */
	public function is_ads_txt_request(?string $request_uri = null, ?string $method = null): bool {
		if ($request_uri === null) {
			$request_uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only.
		}
		if ($method === null) {
			$method = isset($_SERVER['REQUEST_METHOD']) ? (string) wp_unslash($_SERVER['REQUEST_METHOD']) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only.
		}

		if (!in_array(strtoupper($method), array('GET', 'HEAD'), true)) {
			return false;
		}

		$path = (string) wp_parse_url($request_uri, PHP_URL_PATH);
		return $path === self::REQUEST_PATH;
	}

	/**
	 * The response to send for /ads.txt, or null to let WordPress handle the
	 * request (switch off, site not at the domain root, or nothing saved).
	 *
	 * A physical file is not checked here: when one exists the web server
	 * answers before WordPress, so this never runs for it.
	 *
	 * @return array{status:int, headers:array<string,string>, body:string}|null
	 */
	public function build_response(): ?array {
		if (!$this->is_enabled() || !$this->is_served_at_root()) {
			return null;
		}

		$body = $this->get_body();
		if (trim($body) === '') {
			// An empty 200 would read as "no authorized sellers"; a 404 means
			// "no ads.txt", which is the safer answer.
			return null;
		}

		return array(
			'status'  => 200,
			'headers' => array(
				'Content-Type'           => 'text/plain; charset=utf-8',
				'Cache-Control'          => 'public, max-age=' . self::CACHE_MAX_AGE,
				'X-Content-Type-Options' => 'nosniff',
				'Content-Length'         => (string) strlen($body),
			),
			'body'    => $body,
		);
	}

	/**
	 * Send a built response and end the request.
	 *
	 * @param array $response From build_response().
	 * @return void
	 */
	protected function send(array $response): void {
		if (!headers_sent()) {
			status_header((int) $response['status']);
			foreach ($response['headers'] as $name => $value) {
				header($name . ': ' . $value);
			}
		}

		$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) wp_unslash($_SERVER['REQUEST_METHOD'])) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only.
		if ($method !== 'HEAD') {
			echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/plain file body, served with nosniff.
		}

		$this->finish_request();
	}

	/**
	 * End the request after serving (overridable in tests).
	 *
	 * @return void
	 */
	protected function finish_request(): void {
		AIPS_Request_Terminator::terminate('finish_request');
	}
}

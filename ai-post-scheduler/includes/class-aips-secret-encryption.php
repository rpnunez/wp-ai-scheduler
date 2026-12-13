<?php
/**
 * Secret Encryption
 *
 * Encrypts secrets stored in wp_options (AES-256-CBC keyed from the site's
 * auth salts) so a database dump alone does not reveal them. If the salts
 * change, stored secrets can no longer be read and must be entered again.
 *
 * @package AI_Post_Scheduler
 * @since 3.7.6
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Secret_Encryption
 */
class AIPS_Secret_Encryption {

	/**
	 * Prefix marking an encrypted value.
	 */
	const PREFIX = 'aipsenc:';

	/**
	 * Cipher.
	 */
	const CIPHER = 'aes-256-cbc';

	/**
	 * Submitted value that removes a stored secret (sent by the "Remove saved
	 * key" control; an empty submission keeps the stored value instead).
	 */
	const CLEAR_SENTINEL = '__aips_clear__';

	/**
	 * Options cleared during this request.
	 *
	 * A save runs the sanitizer up to three times (setting definition,
	 * sanitize_option(), update_option()); after the first pass has turned the
	 * clear sentinel into '', later passes must not read that '' as "keep the
	 * stored value".
	 *
	 * @var array<string,bool>
	 */
	private static $cleared = array();

	/**
	 * Settings sanitizer for an encrypted secret option (e.g. an API key).
	 *
	 * Empty input keeps the stored value (secret fields are never pre-filled, but
	 * the settings form posts every input on the tab), the clear sentinel removes
	 * it, an already-encrypted value passes through (the sanitizer runs more than
	 * once per save), and anything else is encrypted.
	 *
	 * @param mixed  $value  Submitted value.
	 * @param string $option Option name.
	 * @return string Value to store.
	 */
	public static function sanitize_secret_option($value, string $option): string {
		$value = is_string($value) ? trim($value) : '';

		if ($value === self::CLEAR_SENTINEL) {
			self::$cleared[$option] = true;
			return '';
		}

		if ($value === '') {
			if (isset(self::$cleared[$option])) {
				return '';
			}

			return (string) AIPS_Config::get_instance()->get_option($option, '');
		}

		if (self::is_encrypted($value)) {
			return $value;
		}

		unset(self::$cleared[$option]);

		return self::encrypt(sanitize_text_field($value));
	}

	/**
	 * Forget which options were cleared in this request.
	 *
	 * Production requests end after one save; tests that save repeatedly in one
	 * process need this.
	 *
	 * @return void
	 */
	public static function reset_cleared_state(): void {
		self::$cleared = array();
	}

	/**
	 * Whether a stored value is already encrypted.
	 *
	 * @param mixed $value Stored value.
	 * @return bool
	 */
	public static function is_encrypted($value): bool {
		return is_string($value) && strpos($value, self::PREFIX) === 0;
	}

	/**
	 * Encrypt a secret. Falls back to the plain value when OpenSSL is missing.
	 *
	 * @param string $plain Secret.
	 * @return string
	 */
	public static function encrypt(string $plain): string {
		if ($plain === '' || !function_exists('openssl_encrypt')) {
			return $plain;
		}

		$iv     = random_bytes(16);
		$cipher = openssl_encrypt($plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv);
		if ($cipher === false) {
			return $plain;
		}

		$mac = hash_hmac('sha256', $iv . $cipher, self::key(), true);

		return self::PREFIX . base64_encode($iv . $mac . $cipher);
	}

	/**
	 * Decrypt a stored value. Plain values are returned unchanged.
	 *
	 * @param string $stored Stored value.
	 * @return string Secret, or '' when it cannot be decrypted.
	 */
	public static function decrypt(string $stored): string {
		if (!self::is_encrypted($stored)) {
			return $stored;
		}

		if (!function_exists('openssl_decrypt')) {
			return '';
		}

		$raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
		if ($raw === false || strlen($raw) < 49) {
			return '';
		}

		$iv     = substr($raw, 0, 16);
		$mac    = substr($raw, 16, 32);
		$cipher = substr($raw, 48);

		if (!hash_equals(hash_hmac('sha256', $iv . $cipher, self::key(), true), $mac)) {
			return '';
		}

		$plain = openssl_decrypt($cipher, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv);

		return $plain === false ? '' : $plain;
	}

	/**
	 * 32-byte key derived from the site's auth salts.
	 *
	 * @return string
	 */
	private static function key(): string {
		return hash('sha256', 'aips-secret|' . wp_salt('auth'), true);
	}
}

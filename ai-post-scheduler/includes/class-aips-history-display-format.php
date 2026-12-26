<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Formatting helpers shared by the History modal builders: badge classes,
 * durations, timestamps and escaped multiline text.
 */
final class AIPS_History_Display_Format {
	/**
	 * Return the CSS class for a history container status badge.
	 *
	 * @param string $status Container status.
	 * @return string
	 */
	public static function status_class($status) {
		if ($status === 'completed' || $status === 'indexed') {
			return 'aips-badge-success';
		}

		if ($status === 'failed') {
			return 'aips-badge-error';
		}

		if ($status === 'processing') {
			return 'aips-badge-info';
		}

		if ($status === 'stalled' || $status === 'partial') {
			return 'aips-badge-warning';
		}

		return 'aips-badge-neutral';
	}

	/**
	 * Return the CSS class for a history type badge.
	 *
	 * @param int $type_id History type ID.
	 * @return string
	 */
	public static function type_class($type_id) {
		$map = array(
			1 => 'aips-badge-neutral',
			2 => 'aips-badge-error',
			3 => 'aips-badge-warning',
			4 => 'aips-badge-info',
			5 => 'aips-badge-ai',
			6 => 'aips-badge-ai',
			7 => 'aips-badge-neutral',
			8 => 'aips-badge-success',
			9 => 'aips-badge-neutral',
			10 => 'aips-badge-neutral',
		);

		return isset($map[$type_id]) ? $map[$type_id] : 'aips-badge-neutral';
	}

	/**
	 * Format a duration label for display.
	 *
	 * @param int|null $duration_seconds Duration in seconds.
	 * @return string
	 */
	public static function duration_label($duration_seconds) {
		if ($duration_seconds === null) {
			return '';
		}

		if ($duration_seconds < 60) {
			return sprintf(__('%d seconds', 'ai-post-scheduler'), $duration_seconds);
		}

		return sprintf(
			__('%d min %d sec', 'ai-post-scheduler'),
			intdiv((int) $duration_seconds, 60),
			((int) $duration_seconds) % 60
		);
	}

	/**
	 * Convert stored timestamps into a unix timestamp when possible.
	 *
	 * @param mixed $value Raw timestamp value.
	 * @return int|null
	 */
	public static function to_unix_timestamp($value) {
		if ($value === null || $value === '') {
			return null;
		}

		if (is_numeric($value)) {
			$int_value = (int) $value;
			if ($int_value > 100000000) {
				return $int_value;
			}
		}

		$parsed = strtotime((string) $value);
		return $parsed !== false ? $parsed : null;
	}

	/**
	 * Format a stored log timestamp (unix or datetime string) for display.
	 *
	 * @param mixed $value Raw timestamp value.
	 * @return string
	 */
	public static function log_timestamp($value) {
		$ts = self::to_unix_timestamp($value);
		if ($ts === null) {
			return (string) $value;
		}

		return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $ts);
	}

	/**
	 * Format a multiline text value for HTML display.
	 *
	 * @param mixed $value Raw text value.
	 * @return string
	 */
	public static function multiline_text($value) {
		return nl2br(esc_html((string) $value));
	}
}

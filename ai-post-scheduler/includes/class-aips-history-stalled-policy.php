<?php
/**
 * History Stalled Policy
 *
 * Decides when an in-progress History run counts as stalled. The per-row badge
 * (resolve_effective_status()) and the SQL condition used by the history
 * repositories (AIPS_History_Sql::stalled_condition()) both read their
 * thresholds from here, so they cannot drift apart.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.2
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_History_Stalled_Policy
 */
class AIPS_History_Stalled_Policy {

	/**
	 * Seconds without activity after which an in-progress run is shown as stalled.
	 */
	const AFTER_SECONDS = 900;

	/**
	 * Seconds without activity after which a long-running chained job (indexing,
	 * embeddings, batches) is shown as stalled. These jobs legitimately wait on
	 * rate limits and cron slices between log entries.
	 */
	const AFTER_CHAIN_SECONDS = 21600;

	/**
	 * Inactivity threshold (seconds) after which a processing run counts as stalled.
	 *
	 * @param string|null $creation_method Raw creation_method.
	 * @return int
	 */
	public static function threshold_seconds($creation_method = '') {
		$default = AIPS_History_Record_Kind::is_chain_method($creation_method) ? self::AFTER_CHAIN_SECONDS : self::AFTER_SECONDS;

		/**
		 * Filters how long (seconds) an in-progress History run may go without
		 * logged activity before it is shown as Stalled.
		 *
		 * @param int    $seconds         Threshold in seconds.
		 * @param string $creation_method Run creation method.
		 */
		return max(60, (int) apply_filters('aips_history_stalled_after_seconds', $default, (string) $creation_method));
	}

	/**
	 * Resolve the display status of a run: 'stalled' replaces 'processing' once the
	 * run has been idle past its threshold; every other status is returned as is.
	 *
	 * @param string      $status          Stored status.
	 * @param string|null $creation_method Raw creation_method.
	 * @param int         $last_activity   Unix time of the newest log entry or the run start.
	 * @param int|null    $now             Current time (defaults to now).
	 * @return string
	 */
	public static function resolve_effective_status($status, $creation_method, $last_activity, $now = null) {
		if ((string) $status !== 'processing') {
			return (string) $status;
		}

		$now = $now === null ? AIPS_DateTime::now()->timestamp() : (int) $now;

		return ($now - (int) $last_activity) >= self::threshold_seconds($creation_method) ? 'stalled' : 'processing';
	}
}

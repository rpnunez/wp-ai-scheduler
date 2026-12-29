<?php
/**
 * Schedule timing rules.
 *
 * Applies the campaign wizard's time window, preferred days, blackout dates and
 * season end date. All rules are read in the site timezone.
 *
 * @package AI_Post_Scheduler
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Schedule_Rules
 */
class AIPS_Schedule_Rules {

	/**
	 * Whether the season end date has passed. The end date itself still runs.
	 *
	 * @param object $schedule  Schedule row.
	 * @param int    $timestamp UTC Unix timestamp.
	 * @return bool
	 */
	public static function has_ended($schedule, int $timestamp): bool {
		$end = isset($schedule->season_end_date) ? (int) $schedule->season_end_date : 0;

		// The end date is stored as midnight UTC of the chosen calendar day.
		return $end > 0 && self::local($timestamp)->format('Y-m-d') > gmdate('Y-m-d', $end);
	}

	/**
	 * Whether the schedule may generate at a given moment.
	 *
	 * @param object $schedule  Schedule row.
	 * @param int    $timestamp UTC Unix timestamp.
	 * @return bool
	 */
	public static function is_allowed($schedule, int $timestamp): bool {
		return !self::has_ended($schedule, $timestamp)
			&& self::is_date_allowed($schedule, $timestamp)
			&& self::is_time_allowed($schedule, $timestamp);
	}

	/**
	 * First moment at or after a timestamp when the schedule may generate.
	 *
	 * On a blocked date, daily or slower schedules skip to their next occurrence;
	 * other schedules move to the next day.
	 *
	 * @param object $schedule  Schedule row.
	 * @param int    $timestamp UTC Unix timestamp.
	 * @return int UTC Unix timestamp. Returned unchanged when no rule applies.
	 */
	public static function next_allowed($schedule, int $timestamp): int {
		$calculator = AIPS_Interval_Calculator::instance();
		$frequency  = isset($schedule->frequency) ? (string) $schedule->frequency : '';
		$by_cadence = 'once' !== $frequency && $calculator->get_interval_duration($frequency) >= DAY_IN_SECONDS;

		foreach ($by_cadence ? array(true, false) : array(false) as $use_cadence) {
			$candidate = $timestamp;
			for ($i = 0; $i < 400; $i++) {
				if (!self::is_date_allowed($schedule, $candidate)) {
					$candidate = $use_cadence
						? (int) $calculator->calculate_next_timestamp($frequency, $candidate)
						: self::next_day_opening($schedule, $candidate);
				} elseif (!self::is_time_allowed($schedule, $candidate)) {
					$start     = self::window($schedule)[0];
					$local     = self::local($candidate);
					$candidate = $local->format('H:i') < $start
						? $local->setTime(...array_map('intval', explode(':', $start)))->getTimestamp()
						: self::next_day_opening($schedule, $candidate);
				} else {
					return $candidate;
				}
			}
			// The cadence never lands on an allowed day (e.g. every Monday, Tuesdays only).
		}

		return $timestamp;
	}

	/**
	 * Run that waits for the time window to open again after cron came too late.
	 *
	 * The entry counts only while the schedule still has the date it was given.
	 *
	 * @param object $schedule Schedule row.
	 * @return array Empty, or `next_run`, the regular `slot_time` it stands for and
	 *               `resume_next_run`, the regular date after it.
	 */
	public static function postponed_run($schedule): array {
		$state = $schedule->run_state ?? array();
		$state = is_string($state) ? json_decode($state, true) : $state;
		$run   = is_array($state) && isset($state['postponed']) && is_array($state['postponed']) ? array_map('intval', $state['postponed']) : array();

		if (empty($run['next_run']) || empty($run['slot_time']) || empty($run['resume_next_run'])) {
			return array();
		}

		return $run['next_run'] === (int) $schedule->next_run ? $run : array();
	}

	/**
	 * Next run after a manual run takes the place of the scheduled one.
	 *
	 * Always moves strictly past now and past the current date, so running a healthy
	 * future schedule does not leave its date unchanged. A postponed run is replaced
	 * by the manual one, so the schedule goes on from its regular date.
	 *
	 * @param object $schedule Schedule row.
	 * @return int UTC Unix timestamp.
	 */
	public static function next_run_after_manual_run($schedule): int {
		$now       = AIPS_DateTime::now()->timestamp();
		$postponed = self::postponed_run($schedule);
		$base      = !empty($schedule->next_run) ? (int) $schedule->next_run : $now;

		return self::next_allowed($schedule, (int) AIPS_Interval_Calculator::instance()->calculate_next_occurrence_after(
			$schedule->frequency,
			$postponed ? $postponed['resume_next_run'] : $base,
			($postponed ? $now : max($now, $base)) + 1
		));
	}

	/**
	 * Check preferred days and blackout dates.
	 *
	 * @param object $schedule  Schedule row.
	 * @param int    $timestamp UTC Unix timestamp.
	 * @return bool
	 */
	public static function is_date_allowed($schedule, int $timestamp): bool {
		$local = self::local($timestamp);
		$days  = isset($schedule->day_preferences) ? array_filter(array_map('absint', explode(',', (string) $schedule->day_preferences))) : array();

		if ($days && !in_array((int) $local->format('N'), $days, true)) {
			return false;
		}

		$blackouts = isset($schedule->blackout_dates) ? preg_split('/[\s,]+/', (string) $schedule->blackout_dates, -1, PREG_SPLIT_NO_EMPTY) : array();

		return !in_array($local->format('Y-m-d'), $blackouts, true);
	}

	/**
	 * Check the time window. A window that ends before it starts runs overnight.
	 *
	 * @param object $schedule  Schedule row.
	 * @param int    $timestamp UTC Unix timestamp.
	 * @return bool
	 */
	private static function is_time_allowed($schedule, int $timestamp): bool {
		list($start, $end) = self::window($schedule);
		$time = self::local($timestamp)->format('H:i');

		return $start <= $end
			? ($time >= $start && $time <= $end)
			: ($time >= $start || $time <= $end);
	}

	/**
	 * Time window as zero-padded H:i bounds, open-ended where unset or invalid.
	 *
	 * @param object $schedule Schedule row.
	 * @return string[] Start and end.
	 */
	private static function window($schedule): array {
		$bounds = array('00:00', '23:59');
		foreach (array('time_window_start', 'time_window_end') as $i => $key) {
			if (!empty($schedule->$key) && preg_match('/^([01]\d|2[0-3]):[0-5]\d/', (string) $schedule->$key, $match)) {
				$bounds[$i] = $match[0];
			}
		}
		return $bounds;
	}

	/**
	 * When the time window opens on the following day.
	 *
	 * @param object $schedule  Schedule row.
	 * @param int    $timestamp UTC Unix timestamp.
	 * @return int UTC Unix timestamp.
	 */
	private static function next_day_opening($schedule, int $timestamp): int {
		return self::local($timestamp)
			->modify('+1 day')
			->setTime(...array_map('intval', explode(':', self::window($schedule)[0])))
			->getTimestamp();
	}

	/**
	 * Timestamp as a date in the site timezone.
	 *
	 * @param int $timestamp UTC Unix timestamp.
	 * @return DateTimeImmutable
	 */
	private static function local(int $timestamp): DateTimeImmutable {
		return (new DateTimeImmutable('@' . $timestamp))->setTimezone(wp_timezone());
	}
}

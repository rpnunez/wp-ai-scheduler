<?php
/**
 * Interval Calculator Service
 *
 * Handles calculation of scheduling intervals and next run times.
 * Separates scheduling math from the scheduler's orchestration logic.
 *
 * @package AI_Post_Scheduler
 * @since 1.4.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Interval_Calculator
 *
 * Provides interval calculation and WordPress cron schedule management
 * for the AI Post Scheduler plugin.
 */
class AIPS_Interval_Calculator {

    /**
     * @var self|null Singleton instance.
     */
    private static $instance = null;

    /**
     * Get the shared singleton instance.
     *
     * @return self
     */
    public static function instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Get all available scheduling intervals.
     *
     * Returns an associative array of interval IDs and their configurations,
     * including interval duration in seconds and human-readable display names.
     *
     * @return array Associative array of intervals with 'interval' (seconds) and 'display' (name).
     */
    public function get_intervals() {
        $intervals = array();

        $intervals['fifteen_minutes'] = array(
            'interval' => 900,
            'display'  => __('Every 15 Minutes', 'ai-post-scheduler'),
            'type'     => 'fixed',
        );

        $intervals['hourly'] = array(
            'interval' => 3600,
            'display' => __('Hourly', 'ai-post-scheduler'),
            'type' => 'fixed'
        );

        $intervals['every_2_hours'] = array(
            'interval' => 7200,
            'display' => __('Every 2 Hours', 'ai-post-scheduler'),
            'type' => 'fixed'
        );

        $intervals['every_4_hours'] = array(
            'interval' => 14400,
            'display' => __('Every 4 Hours', 'ai-post-scheduler'),
            'type' => 'fixed'
        );

        $intervals['every_6_hours'] = array(
            'interval' => 21600,
            'display' => __('Every 6 Hours', 'ai-post-scheduler'),
            'type' => 'fixed'
        );

        $intervals['every_8_hours'] = array(
            'interval' => 28800,
            'display' => __('Every 8 Hours', 'ai-post-scheduler'),
            'type' => 'fixed'
        );
        
        $intervals['every_12_hours'] = array(
            'interval' => 43200,
            'display' => __('Every 12 Hours', 'ai-post-scheduler'),
            'type' => 'fixed'
        );
        
        $intervals['daily'] = array(
            'interval' => 86400,
            'display' => __('Daily', 'ai-post-scheduler'),
            'type' => 'calendar'
        );

        $intervals['weekly'] = array(
            'interval' => 604800,
            'display' => __('Once Weekly', 'ai-post-scheduler'),
            'type' => 'calendar'
        );

        $intervals['bi_weekly'] = array(
            'interval' => 1209600,
            'display' => __('Every 2 Weeks', 'ai-post-scheduler'),
            'type' => 'calendar'
        );

        $intervals['monthly'] = array(
            'interval' => 2592000,
            'display' => __('Monthly', 'ai-post-scheduler'),
            'type' => 'calendar'
        );

        // Day-of-month anchors. The day lives in the key because the previous run's
        // date cannot tell "the 28th" from "the 31st, shortened for February".
        $intervals['monthly_29'] = array(
            'interval' => 2592000,
            'display' => __('Monthly (29th, or last day)', 'ai-post-scheduler'),
            'type' => 'calendar'
        );

        $intervals['monthly_30'] = array(
            'interval' => 2592000,
            'display' => __('Monthly (30th, or last day)', 'ai-post-scheduler'),
            'type' => 'calendar'
        );

        $intervals['monthly_last'] = array(
            'interval' => 2592000,
            'display' => __('Monthly (last day)', 'ai-post-scheduler'),
            'type' => 'calendar'
        );

        $intervals['once'] = array(
            'interval' => 86400, // Default to daily interval, but handled specially
            'display' => __('Once', 'ai-post-scheduler'),
            'type' => 'fixed'
        );

        // Add day-specific intervals
        $days = array('Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday');
        foreach ($days as $day) {
            $intervals['every_' . strtolower($day)] = array(
                'interval' => 604800,
                'display' => sprintf(__('Every %s', 'ai-post-scheduler'), $day),
                'type' => 'calendar' // Day-specific is calendar-based (e.g. "next Monday")
            );
        }
        
        return $intervals;
    }
    
    /**
     * Calculate the next run time for a given frequency.
     *
     * Determines when a scheduled task should run next based on its frequency setting.
     * Handles various interval types including hourly, daily, weekly, and day-specific schedules.
     *
     * All values are UTC Unix timestamps.
     *
     * @param string   $frequency  The frequency identifier (e.g., 'daily', 'hourly', 'every_monday').
     * @param int|null $start_time Optional. UTC Unix timestamp to calculate from. Defaults to current time.
     * @return int UTC Unix timestamp for the next run.
     */
    public function calculate_next_run($frequency, $start_time = null) {
        $base_time = is_numeric($start_time) && (int) $start_time > 0
            ? (int) $start_time
            : AIPS_DateTime::now()->timestamp();
        $now = AIPS_DateTime::now()->timestamp();
        
        // If start time is in the past or now, advance forward until future (Catch-up logic)
        // This prevents schedule drift by preserving the phase and time-of-day of the schedule
        if ($base_time <= $now) {
            $interval_duration = $this->get_interval_duration($frequency);
            $intervals = $this->get_intervals();
            $interval_type = isset($intervals[$frequency]['type']) ? $intervals[$frequency]['type'] : 'fixed';
            
            // For fixed intervals (with known duration), use mathematical calculation.
            // But skip for calendar types (like monthly or day-specific) which vary in length.
            if ($interval_duration > 0 && $interval_type !== 'calendar') {
                $time_diff = $now - $base_time;
                $intervals_needed = (int) floor($time_diff / $interval_duration) + 1;
                
                // Safety check: if more than 1000 intervals are needed, something is likely wrong
                if ($intervals_needed > 1000) {
                    $base_time = $this->calculate_next_timestamp($frequency, $now);
                } else {
                    $base_time += ($intervals_needed * $interval_duration);
                }
            } else {
                // For day-specific intervals or calendar intervals (e.g., every_monday, monthly), iterate with safety limit
                $limit = 1000;
                while ($base_time <= $now && $limit > 0) {
                    $base_time = $this->calculate_next_timestamp($frequency, $base_time);
                    $limit--;
                }
                
                if ($limit === 0) {
                    $base_time = $this->calculate_next_timestamp($frequency, $now);
                }
            }
            return $base_time;
        }
        
        return $base_time;
    }

    /**
     * Next run after a manual run uses up the scheduled slot.
     *
     * calculate_next_run() returns a future slot unchanged, so the slot would
     * still run again. Here a future slot moves one interval forward; a due slot
     * catches up exactly as it does under cron.
     *
     * @param string $frequency Frequency identifier.
     * @param int    $slot      UTC Unix timestamp of the scheduled slot.
     * @return int UTC Unix timestamp.
     */
    public function calculate_next_run_after_using_slot($frequency, $slot) {
        $slot = (int) $slot;

        if ($slot > AIPS_DateTime::now()->timestamp()) {
            return (int) $this->calculate_next_occurrence_after($frequency, $slot, $slot + 1);
        }

        return (int) $this->calculate_next_run($frequency, $slot);
    }

    /**
     * Enumerate missed occurrence timestamps in the half-open interval [$from, $to).
     *
     * Handles fixed, weekly/day-specific, monthly, and DST-aware calendar intervals,
     * capped at $cap entries to bound memory and runtime.
     *
     * @param string $frequency Frequency identifier.
     * @param int    $from      Inclusive start UTC Unix timestamp.
     * @param int    $to        Exclusive end UTC Unix timestamp.
     * @param int    $cap       Maximum occurrences to return. Default 100.
     * @return int[] Sorted ascending list of UTC Unix timestamps.
     */
    public function get_missed_occurrences( $frequency, $from, $to, $cap = 100 ) {
        $from = (int) $from;
        $to   = (int) $to;
        $cap  = max( 0, (int) $cap );

        if ( $cap === 0 || $from <= 0 || $from >= $to || 'once' === $frequency ) {
            return array();
        }

        $occurrences = array();
        $cursor      = $from;

        while ( $cursor < $to && count( $occurrences ) < $cap ) {
            $occurrences[] = $cursor;
            $next          = (int) $this->calculate_next_timestamp( $frequency, $cursor );
            if ( $next <= $cursor ) {
                break;
            }
            $cursor = $next;
        }

        return $occurrences;
    }

    /**
     * Calculate the first scheduled occurrence on or after a given target date.
     *
     * All values are UTC Unix timestamps.
     *
     * @param string $frequency   The frequency identifier.
     * @param int    $last_run    UTC Unix timestamp for the last run (base time).
     * @param int    $target_date UTC Unix timestamp to find the next occurrence after.
     * @return int UTC Unix timestamp.
     */
    public function calculate_next_occurrence_after($frequency, $last_run, $target_date) {
        $base_time = is_numeric($last_run) ? (int) $last_run : 0;
        $target    = is_numeric($target_date) ? (int) $target_date : 0;

        // If the base time is already after the target, return it
        if ($base_time >= $target) {
            return $base_time;
        }

        // Iterate with a high limit (e.g. 100,000 iterations covers ~11 years of hourly data)
        // This is safe for DST and variable length intervals as it uses calculate_next_timestamp logic
        $limit = 100000;

        while ($base_time < $target && $limit > 0) {
            $base_time = $this->calculate_next_timestamp($frequency, $base_time);
            $limit--;
        }

        return $base_time;
    }
    
    /**
     * Calculate the next run timestamp for a given frequency.
     *
     * Performs single-step timestamp calculation from a base timestamp. Days,
     * weeks, weekdays and months are counted in the site timezone, so a run keeps
     * its local weekday and time of day across UTC midnight and DST changes.
     *
     * @param string $frequency The frequency identifier.
     * @param int    $base_time The base timestamp to calculate from.
     * @return int The next run timestamp.
     */
    public function calculate_next_timestamp($frequency, $base_time) {
        $utc = AIPS_DateTime::fromTimestamp($base_time);
        $dt  = $utc->setTimezone(wp_timezone());
        switch ($frequency) {
            case 'fifteen_minutes':
                return (int) $utc->modify('+15 minutes')->timestamp();

            case 'hourly':
                return (int) $utc->modify('+1 hour')->timestamp();

            case 'every_2_hours':
                return (int) $utc->modify('+2 hours')->timestamp();
                
            case 'every_4_hours':
                return (int) $utc->modify('+4 hours')->timestamp();
                
            case 'every_6_hours':
                return (int) $utc->modify('+6 hours')->timestamp();

            case 'every_8_hours':
                return (int) $utc->modify('+8 hours')->timestamp();
                
            case 'every_12_hours':
                return (int) $utc->modify('+12 hours')->timestamp();
                
            case 'daily':
                return (int) $dt->modify('+1 day')->timestamp();
                
            case 'weekly':
                return (int) $dt->modify('+1 week')->timestamp();
                
            case 'bi_weekly':
                return (int) $dt->modify('+2 weeks')->timestamp();
                
            case 'monthly':
                return $this->next_month_on_day($dt, (int) $dt->format('j'));

            case 'monthly_29':
                return $this->next_month_on_day($dt, 29);

            case 'monthly_30':
                return $this->next_month_on_day($dt, 30);

            case 'monthly_last':
                return $this->next_month_on_day($dt, 31);

            default:
                return $this->calculate_day_specific_interval($frequency, $base_time);
        }
    }
    
    /**
     * Same time of day on a given day of the next month, clamped to its last day.
     *
     * @param AIPS_DateTime $dt  Base time in the site timezone.
     * @param int           $day Day of month, 1-31.
     * @return int
     */
    private function next_month_on_day($dt, $day) {
        $next_month = $dt->modify('first day of next month');
        $target_day = min($day, (int) $next_month->format('t'));

        return (int) $next_month
            ->setDate((int) $next_month->format('Y'), (int) $next_month->format('n'), $target_day)
            ->getTimestamp();
    }

    /**
     * Frequency key that keeps a monthly schedule on its chosen day.
     *
     * Days 29-31 do not exist in every month, so plain "monthly" would settle on
     * the shortest month's last day after its first February.
     *
     * @param string $frequency Frequency identifier.
     * @param int    $timestamp First run, UTC Unix timestamp.
     * @return string
     */
    public function anchor_monthly_frequency($frequency, $timestamp) {
        if ('monthly' !== $frequency) {
            return $frequency;
        }

        $day = (int) AIPS_DateTime::fromTimestamp((int) $timestamp)->setTimezone(wp_timezone())->format('j');
        if ($day < 29) {
            return $frequency;
        }

        return 31 === $day ? 'monthly_last' : 'monthly_' . $day;
    }

    /**
     * Calculate next run time for day-specific intervals (e.g., "every_monday").
     *
     * Handles special cases where the frequency is set to a specific day of the week.
     * Preserves the time component while advancing to the next occurrence of that day.
     *
     * @param string $frequency The frequency identifier (should start with 'every_').
     * @param int    $base_time The base timestamp to calculate from.
     * @return int The next run timestamp, or default to +1 day if invalid.
     */
    private function calculate_day_specific_interval($frequency, $base_time) {
        if (strpos($frequency, 'every_') !== 0) {
            return (int) AIPS_DateTime::fromTimestamp($base_time)->setTimezone(wp_timezone())->modify('+1 day')->timestamp();
        }
        
        $day = ucfirst(str_replace('every_', '', $frequency));
        $valid_days = array('Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday');

        if (!in_array($day, $valid_days, true)) {
            return (int) AIPS_DateTime::fromTimestamp($base_time)->setTimezone(wp_timezone())->modify('+1 day')->timestamp();
        }
        
        // Calculate next occurrence of the day while preserving time. A bare
        // "next Monday" resets the time to midnight, so a weekday schedule
        // would lose its time of day after its first run.
        $dt = AIPS_DateTime::fromTimestamp($base_time)->setTimezone(wp_timezone());
        $next_dt = $dt->modify("next $day " . $dt->format('H:i:s'));
        
        return (int) $next_dt->timestamp();
    }
    
    /**
     * Get interval duration in seconds for a given frequency.
     *
     * Useful for calculating time spans and displaying durations.
     *
     * @param string $frequency The frequency identifier.
     * @return int The interval duration in seconds, or 0 if unknown.
     */
    public function get_interval_duration($frequency) {
        $intervals = $this->get_intervals();
        
        if (isset($intervals[$frequency])) {
            return $intervals[$frequency]['interval'];
        }
        
        return 0;
    }
    
    /**
     * Get human-readable display name for a frequency.
     *
     * @param string $frequency The frequency identifier.
     * @return string The display name, or the frequency itself if not found.
     */
    public function get_interval_display($frequency) {
        $intervals = $this->get_intervals();
        
        if (isset($intervals[$frequency])) {
            return $intervals[$frequency]['display'];
        }
        
        return $frequency;
    }
    
    /**
     * Get an associative array of all frequency IDs to their display labels.
     *
     * @param array $allowed Optional subset of frequency IDs to include.
     * @return array Key/value pairs of frequency => display label.
     */
    public function get_all_interval_displays($allowed = array()) {
        $intervals = $this->get_intervals();

        if (!empty($allowed)) {
            $intervals = array_intersect_key($intervals, array_flip($allowed));
        }

        $displays = array();
        foreach ($intervals as $key => $data) {
            $displays[$key] = isset($data['display']) ? $data['display'] : $key;
        }

        return $displays;
    }
    
    /**
     * Validate that a frequency identifier is valid.
     *
     * @param string $frequency The frequency identifier to validate.
     * @return bool True if valid, false otherwise.
     */
    public function is_valid_frequency($frequency) {
        $intervals = $this->get_intervals();
        return isset($intervals[$frequency]);
    }
    
    /**
     * Merge intervals into WordPress cron schedules.
     *
     * Callback for the 'cron_schedules' filter. Adds plugin-specific intervals
     * to WordPress's built-in cron system.
     *
     * @param array $schedules Existing WordPress cron schedules.
     * @return array Modified schedules array with plugin intervals added.
     */
    public function merge_with_wp_schedules($schedules) {
        $intervals = $this->get_intervals();

        // Merge our intervals into WP schedules
        // Note: 'hourly' is a default WP interval, so we might overlap, but that's fine.
        foreach ($intervals as $key => $data) {
            if (!isset($schedules[$key])) {
                $schedules[$key] = $data;
            }
        }

        return $schedules;
    }
}

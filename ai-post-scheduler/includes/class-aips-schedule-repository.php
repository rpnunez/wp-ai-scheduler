<?php
/**
 * Schedule Repository
 *
 * Database abstraction layer for schedule operations.
 * Provides a clean interface for CRUD operations on the schedule table.
 *
 * @package AI_Post_Scheduler
 * @since 1.5.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

if (!trait_exists('AIPS_Cacheable_Repository')) {
    require_once __DIR__ . '/trait-aips-cacheable-repository.php';
}

/**
 * Class AIPS_Schedule_Repository
 *
 * Repository pattern implementation for schedule data access.
 * Encapsulates all database operations related to scheduling.
 */
class AIPS_Schedule_Repository implements AIPS_Schedule_Repository_Interface {
    use AIPS_Cacheable_Repository;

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
     * @var string The schedule table name (with prefix)
     */
    private $schedule_table;
    
    /**
     * @var string The templates table name (with prefix)
     */
    private $templates_table;
    
    /**
     * @var wpdb WordPress database abstraction object
     */
    private $wpdb;

    /**
     * Initialize the repository.
     */
    public function __construct() {
        global $wpdb;
        $this->wpdb = $wpdb;
        $this->schedule_table = $wpdb->prefix . 'aips_schedule';
        $this->templates_table = $wpdb->prefix . 'aips_templates';
    }
    
    /**
     * Get all schedules with optional template details.
     *
     * Results are cached with a medium-tier persistent cache and invalidated
     * whenever a schedule is created, updated, or deleted.
     *
     * @param bool $active_only Optional. Return only active schedules. Default false.
     * @return array Array of schedule objects with template names.
     */
    public function get_all($active_only = false) {
        $active_only = (bool) $active_only;
        return $this->cache_read(
            'schedules.get_all',
            array( 'active_only' => $active_only ),
            function() use ( $active_only ) {
                $where = $active_only ? "WHERE s.is_active = 1" : "";
                return $this->wpdb->get_results( "
                    SELECT s.*, t.name as template_name
                    FROM {$this->schedule_table} s
                    LEFT JOIN {$this->templates_table} t ON s.template_id = t.id
                    $where
                    ORDER BY s.next_run ASC
                " );
            }
        );
    }
    
    /**
     * Get a single schedule by ID.
     *
     * Non-null results are cached with a long-tier persistent cache.
     * Null results (record not found) are never cached.
     *
     * @param int $id Schedule ID.
     * @return object|null Schedule object or null if not found.
     */
    public function get_by_id($id) {
        $id = absint( $id );
        return $this->cache_read(
            'schedules.get_by_id',
            array( 'schedule_id' => $id ),
            function() use ( $id ) {
                return $this->wpdb->get_row( $this->wpdb->prepare(
                    "SELECT * FROM {$this->schedule_table} WHERE id = %d",
                    $id
                ) );
            }
        );
    }
    
    /**
     * Titles of several rows, loaded with one query.
     *
     * @param int[] $ids IDs.
     * @return array<int,string> Keyed by ID; IDs that do not exist are left out.
     */
    public function get_names( array $ids ): array {
        $ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
        if ( empty( $ids ) ) {
            return array();
        }

        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $rows         = $this->wpdb->get_results( $this->wpdb->prepare( "SELECT id, title FROM {$this->schedule_table} WHERE id IN ($placeholders)", $ids ) );

        return array_map( 'strval', wp_list_pluck( (array) $rows, 'title', 'id' ) );
    }

    /**
     * Get schedules that are due to run.
     *
     * Results are cached at request scope only. The timestamp parameter
     * creates a unique cache key per second, so request-scoped caching
     * deduplicates calls within one cron invocation without polluting the
     * persistent cache with many near-identical time-keyed entries.
     *
     * @param int  $current_time Optional. UTC Unix timestamp. Default current time.
     * @param int  $limit        Optional. Maximum number of schedules to retrieve. Default 5.
     * @return array Array of schedule objects that should run now.
     */
    public function get_due_schedules($current_time = null, $limit = 5) {
        if ($current_time === null) {
            $current_time = AIPS_DateTime::now()->timestamp();
        }
        $current_time = (int) $current_time;
        $limit        = (int) $limit;
        return $this->cache_read(
            'schedules.get_due_schedules',
            array( 'current_time' => $current_time, 'limit' => $limit ),
            function() use ( $current_time, $limit ) {
                // Select t.* first, then s.* to let schedule fields override template fields where they overlap,
                // but alias s.id as schedule_id to avoid confusion with template id.
                return $this->wpdb->get_results( $this->wpdb->prepare( "
                    SELECT t.*, s.*, s.id AS schedule_id,
                           COALESCE(NULLIF(s.ad_slot_profile_id, 0), t.ad_slot_profile_id, 0) AS ad_slot_profile_id
                    FROM {$this->schedule_table} s
                    LEFT JOIN {$this->templates_table} t ON s.template_id = t.id
                    WHERE s.is_active = 1
                    AND s.next_run <= %d
                    AND {$this->runnable_template_sql()}
                    AND {$this->not_on_hold_sql()}
                    ORDER BY s.next_run ASC
                    LIMIT %d
                ", $current_time, $limit ) );
            }
        );
    }

    /**
     * SQL condition for schedules that have a template to generate from.
     *
     * Schedules that run their campaign's templates do not need their own.
     *
     * @return string
     */
    private function runnable_template_sql() {
        return $this->wpdb->prepare(
            '(t.is_active = 1 OR (s.campaign_id > 0 AND s.rotation_pattern IN (%s, %s)))',
            AIPS_Campaign_Schedule_Plan::ROTATE,
            AIPS_Campaign_Schedule_Plan::ALL
        );
    }

    /**
     * SQL condition for schedules `s` whose campaign is not paused or archived.
     *
     * @return string
     */
    private function not_on_hold_sql(): string {
        return AIPS_Campaigns_Repository::not_on_hold_sql('s.campaign_id');
    }

    /**
     * Fetch one schedule, merged with its template, only if it is still due.
     *
     * Deliberately uncached: queued single-schedule events use this to decide
     * whether another worker already claimed the run, so it must see the
     * current next_run.
     *
     * @param int      $id           Schedule ID.
     * @param int|null $current_time Unix timestamp. Defaults to now.
     * @return object|null Same shape as a get_due_schedules() row, or null.
     */
    public function get_due_schedule_by_id($id, $current_time = null) {
        if ($current_time === null) {
            $current_time = AIPS_DateTime::now()->timestamp();
        }

        return $this->wpdb->get_row( $this->wpdb->prepare( "
            SELECT t.*, s.*, s.id AS schedule_id,
                           COALESCE(NULLIF(s.ad_slot_profile_id, 0), t.ad_slot_profile_id, 0) AS ad_slot_profile_id
            FROM {$this->schedule_table} s
            LEFT JOIN {$this->templates_table} t ON s.template_id = t.id
            WHERE s.id = %d
            AND s.is_active = 1
            AND s.next_run <= %d
            AND {$this->runnable_template_sql()}
            AND {$this->not_on_hold_sql()}
            LIMIT 1
        ", (int) $id, (int) $current_time ) );
    }

    /**
     * Get upcoming active schedules.
     *
     * @param int $limit Number of schedules to retrieve. Default 5.
     * @return array Array of schedule objects with template names.
     */
    public function get_upcoming($limit = 5) {
        return $this->wpdb->get_results($this->wpdb->prepare("
            SELECT s.*, t.name as template_name
            FROM {$this->schedule_table} s
            LEFT JOIN {$this->templates_table} t ON s.template_id = t.id
            WHERE s.is_active = 1
            AND {$this->not_on_hold_sql()}
            ORDER BY s.next_run ASC
            LIMIT %d
        ", $limit));
    }
    
    /**
     * Get schedules by template ID.
     *
     * @param int $template_id Template ID.
     * @return array Array of schedule objects for this template.
     */
    public function get_by_template($template_id) {
        return $this->wpdb->get_results($this->wpdb->prepare("
            SELECT * FROM {$this->schedule_table} WHERE template_id = %d ORDER BY next_run ASC
        ", $template_id));
    }

    /**
     * Get schedules for multiple template IDs.
     *
     * @param array $template_ids Array of Template IDs.
     * @return array Array of schedule objects.
     */
    public function get_by_template_ids(array $template_ids) {
        if (empty($template_ids)) {
            return array();
        }

        $template_ids = array_map('absint', $template_ids);
        $placeholders = implode(',', array_fill(0, count($template_ids), '%d'));

        return $this->wpdb->get_results($this->wpdb->prepare("
            SELECT * FROM {$this->schedule_table} WHERE template_id IN ($placeholders) ORDER BY next_run ASC
        ", ...$template_ids));
    }
    
    /**
     * Create a new schedule.
     *
     * @param array $data {
     *     Schedule data.
     *
     *     @type int    $template_id           Template ID.
     *     @type int    $article_structure_id  Optional article structure ID.
     *     @type string $rotation_pattern      Optional rotation pattern (sequential, random, weighted, alternating).
     *     @type string $frequency             Frequency identifier (daily, weekly, etc.).
     *     @type string $next_run              Next run datetime in MySQL format.
     *     @type int    $is_active             Active status (1 or 0).
     *     @type string $topic                 Optional topic for generation.
     *     @type string $schedule_type         Optional schedule type discriminator (default: post_generation).
     *     @type string $circuit_state         Optional circuit-breaker state (open|half_open|closed). Defaults to 'closed'.
     *     @type string $run_state             Optional JSON string capturing current run outcome. Defaults to NULL.
     *     @type string $batch_progress        Optional JSON string for resumable batch cursor. Defaults to NULL.
     * }
     * @return int|false The inserted ID on success, false on failure.
     */
    public function create($data) {
        $next_run = $this->normalize_datetime_input(isset($data['next_run']) ? $data['next_run'] : 0);

        $insert_data = array(
            'template_id' => absint($data['template_id']),
            'title' => isset($data['title']) ? sanitize_text_field($data['title']) : '',
            'frequency' => sanitize_text_field($data['frequency']),
            'next_run' => $next_run,
            'is_active' => isset($data['is_active']) && 1 === absint($data['is_active']) ? 1 : 0,
            'status' => isset($data['status']) ? sanitize_text_field($data['status']) : 'active',
            'topic' => isset($data['topic']) ? sanitize_text_field($data['topic']) : '',
            'campaign_id' => !empty($data['campaign_id']) ? absint($data['campaign_id']) : null,
            'schedule_type' => isset($data['schedule_type']) ? sanitize_key($data['schedule_type']) : 'post_generation',
            // Structure rotation counts posts made since this time.
            'created_at' => AIPS_DateTime::now()->timestamp(),
        );

        $format = array('%d', '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s', '%d');
        
		if (isset($data['schedule_subject_policy'])) {
			$insert_data['schedule_subject_policy'] = wp_json_encode(AIPS_Subject_Run::clean($data['schedule_subject_policy']));
			$format[] = '%s';
		}

        if (isset($data['article_structure_id'])) {
            $insert_data['article_structure_id'] = !empty($data['article_structure_id']) ? absint($data['article_structure_id']) : null;
            $format[] = '%d';
        }
        
        if (isset($data['rotation_pattern'])) {
            $insert_data['rotation_pattern'] = !empty($data['rotation_pattern']) ? sanitize_text_field($data['rotation_pattern']) : null;
            $format[] = '%s';
        }

        if (isset($data['ad_slot_profile_id'])) {
            $insert_data['ad_slot_profile_id'] = absint($data['ad_slot_profile_id']);
            $format[] = '%d';
        }

        if (isset($data['author_id'])) {
            $insert_data['author_id'] = !empty($data['author_id']) ? absint($data['author_id']) : null;
            $format[] = '%d';
        }

        if (isset($data['campaign_mode'])) {
            $insert_data['campaign_mode'] = sanitize_key($data['campaign_mode']);
            $format[] = '%s';
        }

        if (array_key_exists('post_type_rules', $data)) {
            $insert_data['post_type_rules'] = !empty($data['post_type_rules']) ? $data['post_type_rules'] : null;
            $format[] = '%s';
        }

        if (array_key_exists('blackout_dates', $data)) {
            $insert_data['blackout_dates'] = !empty($data['blackout_dates']) ? sanitize_textarea_field($data['blackout_dates']) : null;
            $format[] = '%s';
        }

        if (array_key_exists('time_window_start', $data)) {
            $insert_data['time_window_start'] = !empty($data['time_window_start']) ? sanitize_text_field($data['time_window_start']) : null;
            $format[] = '%s';
        }

        if (array_key_exists('time_window_end', $data)) {
            $insert_data['time_window_end'] = !empty($data['time_window_end']) ? sanitize_text_field($data['time_window_end']) : null;
            $format[] = '%s';
        }

        if (array_key_exists('day_preferences', $data)) {
            $insert_data['day_preferences'] = !empty($data['day_preferences']) ? sanitize_text_field($data['day_preferences']) : null;
            $format[] = '%s';
        }

        if (array_key_exists('season_end_date', $data)) {
            $insert_data['season_end_date'] = !empty($data['season_end_date']) ? absint($data['season_end_date']) : null;
            $format[] = '%d';
        }

        if (isset($data['circuit_state'])) {
            $allowed_circuit_states = array('open', 'half_open', 'closed');
            $state = sanitize_key($data['circuit_state']);
            $insert_data['circuit_state'] = in_array($state, $allowed_circuit_states, true) ? $state : 'closed';
            $format[] = '%s';
        }

        if (array_key_exists('run_state', $data)) {
            $insert_data['run_state'] = !empty($data['run_state']) ? $data['run_state'] : null;
            $format[] = '%s';
        }

        if (array_key_exists('batch_progress', $data)) {
            $insert_data['batch_progress'] = !empty($data['batch_progress']) ? $data['batch_progress'] : null;
            $format[] = '%s';
        }
        
        $result = $this->wpdb->insert($this->schedule_table, $insert_data, $format);
        // Read insert_id before cache invalidation: invalidation can write
        // to other tables (cache, cache index), which overwrites it.
        $insert_id = $result ? (int) $this->wpdb->insert_id : 0;
        
        if ($result) {
            delete_transient('aips_pending_schedule_stats');
            $this->invalidate_cache_domain( 'schedule', array(), 'schedule_created' );
        }

        return $result ? $insert_id : false;
    }
    
    /**
     * Update an existing schedule.
     *
     * @param int   $id   Schedule ID.
     * @param array $data Data to update (same structure as create).
     * @return bool True on success, false on failure.
     */
	public function update($id, $data) {
        $update_data = array();
        $format = array();
        
        if (isset($data['template_id'])) {
            $update_data['template_id'] = absint($data['template_id']);
            $format[] = '%d';
        }
        
        if (isset($data['title'])) {
            $update_data['title'] = sanitize_text_field($data['title']);
            $format[] = '%s';
        }
        
        if (isset($data['frequency'])) {
            $update_data['frequency'] = sanitize_text_field($data['frequency']);
            $format[] = '%s';
        }
        
        if (isset($data['next_run'])) {
            $update_data['next_run'] = $this->normalize_datetime_input($data['next_run']);
            $format[] = '%d';
        }
        
        if (isset($data['last_run'])) {
            $update_data['last_run'] = $this->normalize_datetime_input($data['last_run']);
            $format[] = '%d';
        }

        if (isset($data['last_success_run'])) {
            $update_data['last_success_run'] = $this->normalize_datetime_input($data['last_success_run']);
            $format[] = '%d';
        }
        
        if (isset($data['is_active'])) {
            $update_data['is_active'] = $data['is_active'] ? 1 : 0;
            $format[] = '%d';

            // Turning a schedule back on clears its old "failed" or "completed" status.
            if ($data['is_active'] && !isset($data['status'])) {
                $data['status'] = 'active';
            }
        }
        
		if (isset($data['schedule_subject_policy'])) {
			$update_data['schedule_subject_policy'] = wp_json_encode(AIPS_Subject_Run::clean($data['schedule_subject_policy']));
			$format[] = '%s';
		}

        if (isset($data['topic'])) {
            $update_data['topic'] = sanitize_text_field($data['topic']);
            $format[] = '%s';
        }

        if (array_key_exists('campaign_id', $data)) {
            $update_data['campaign_id'] = !empty($data['campaign_id']) ? absint($data['campaign_id']) : null;
            $format[] = '%d';
        }
        
        // Null clears the saved value; an omitted key leaves it alone.
        if (array_key_exists('article_structure_id', $data)) {
            $update_data['article_structure_id'] = !empty($data['article_structure_id']) ? absint($data['article_structure_id']) : null;
            $format[] = '%d';
        }
        
        if (array_key_exists('rotation_pattern', $data)) {
            $update_data['rotation_pattern'] = !empty($data['rotation_pattern']) ? sanitize_text_field($data['rotation_pattern']) : null;
            $format[] = '%s';
        }

        if (isset($data['campaign_template_cursor'])) {
            $update_data['campaign_template_cursor'] = absint($data['campaign_template_cursor']);
            $format[] = '%d';
        }

        if (isset($data['ad_slot_profile_id'])) {
            $update_data['ad_slot_profile_id'] = absint($data['ad_slot_profile_id']);
            $format[] = '%d';
        }

        if (isset($data['author_id'])) {
            $update_data['author_id'] = !empty($data['author_id']) ? absint($data['author_id']) : null;
            $format[] = '%d';
        }

        if (isset($data['campaign_mode'])) {
            $update_data['campaign_mode'] = sanitize_key($data['campaign_mode']);
            $format[] = '%s';
        }

        if (array_key_exists('post_type_rules', $data)) {
            $update_data['post_type_rules'] = !empty($data['post_type_rules']) ? $data['post_type_rules'] : null;
            $format[] = '%s';
        }

        if (array_key_exists('blackout_dates', $data)) {
            $update_data['blackout_dates'] = !empty($data['blackout_dates']) ? sanitize_textarea_field($data['blackout_dates']) : null;
            $format[] = '%s';
        }

        if (array_key_exists('time_window_start', $data)) {
            $update_data['time_window_start'] = !empty($data['time_window_start']) ? sanitize_text_field($data['time_window_start']) : null;
            $format[] = '%s';
        }

        if (array_key_exists('time_window_end', $data)) {
            $update_data['time_window_end'] = !empty($data['time_window_end']) ? sanitize_text_field($data['time_window_end']) : null;
            $format[] = '%s';
        }

        if (array_key_exists('day_preferences', $data)) {
            $update_data['day_preferences'] = !empty($data['day_preferences']) ? sanitize_text_field($data['day_preferences']) : null;
            $format[] = '%s';
        }

        if (array_key_exists('season_end_date', $data)) {
            $update_data['season_end_date'] = !empty($data['season_end_date']) ? absint($data['season_end_date']) : null;
            $format[] = '%d';
        }
        
        if (isset($data['status'])) {
            $update_data['status'] = sanitize_text_field($data['status']);
            $format[] = '%s';
        }

        if (isset($data['schedule_history_id'])) {
            $update_data['schedule_history_id'] = !empty($data['schedule_history_id']) ? absint($data['schedule_history_id']) : null;
            $format[] = '%d';
        }

        if (isset($data['schedule_type'])) {
            $update_data['schedule_type'] = sanitize_key($data['schedule_type']);
            $format[] = '%s';
        }

        if (isset($data['circuit_state'])) {
            $allowed_circuit_states = array('open', 'half_open', 'closed');
            $state = sanitize_key($data['circuit_state']);
            $update_data['circuit_state'] = in_array($state, $allowed_circuit_states, true) ? $state : 'closed';
            $format[] = '%s';
        }

        if (array_key_exists('run_state', $data)) {
            $update_data['run_state'] = !empty($data['run_state']) ? $data['run_state'] : null;
            $format[] = '%s';
        }

        if (array_key_exists('batch_progress', $data)) {
            $update_data['batch_progress'] = !empty($data['batch_progress']) ? $data['batch_progress'] : null;
            $format[] = '%s';
        }
        
        if (empty($update_data)) {
            return false;
        }
        
        $result = $this->wpdb->update(
            $this->schedule_table,
            $update_data,
            array('id' => $id),
            $format,
            array('%d')
        );

        if ($result !== false) {
            delete_transient('aips_pending_schedule_stats');
            $this->invalidate_cache_domain( 'schedule', array( 'schedule_id' => absint( $id ) ), 'schedule_updated' );
        }

		return $result !== false;
	}

	/**
	 * Atomically claim a due schedule by advancing next_run only when the row
	 * still has the expected due timestamp.
	 *
	 * This acts as a compare-and-swap lock for cron workers: only the first
	 * worker that updates the matching row gets to process the schedule. It also
	 * fails when the schedule's campaign was paused after the row was read.
	 *
	 * @param int $id Schedule ID.
	 * @param int $expected_next_run Previously-read next_run timestamp.
	 * @param int $new_next_run New next_run timestamp.
	 * @return bool True when the schedule was claimed, false otherwise.
	 */
	public function claim_due_schedule($id, $expected_next_run, $new_next_run) {
		$result = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->schedule_table} s
				SET s.next_run = %d
				WHERE s.id = %d
				AND s.is_active = 1
				AND s.next_run = %d
				AND {$this->not_on_hold_sql()}",
				(int) $new_next_run,
				(int) $id,
				(int) $expected_next_run
			)
		);

		if ($result !== false && $result > 0) {
			delete_transient('aips_pending_schedule_stats');
			$this->invalidate_cache_domain( 'schedule', array( 'schedule_id' => absint( $id ) ), 'schedule_claimed' );
			return true;
		}

		return false;
	}
    
	/**
	 * Get the position of a schedule in its article structure rotation.
	 *
	 * The position shares its column with the campaign template rotation: a schedule
	 * has one rotation pattern, so it only ever uses one of the two.
	 *
	 * @param int $id Schedule ID.
	 * @return int Number of posts created so far.
	 */
	public function get_structure_rotation_position(int $id): int {
		return (int) $this->wpdb->get_var($this->wpdb->prepare("SELECT campaign_template_cursor FROM {$this->schedule_table} WHERE id = %d", $id));
	}

	/**
	 * Move a schedule to the next article structure of its rotation.
	 *
	 * Called once for each post created. Does nothing for a schedule without an
	 * ordered structure rotation.
	 *
	 * @param int $id Schedule ID.
	 * @return void
	 */
	public function advance_structure_rotation(int $id): void {
		$this->wpdb->query($this->wpdb->prepare(
			"UPDATE {$this->schedule_table}
			SET campaign_template_cursor = campaign_template_cursor + 1
			WHERE id = %d
			AND rotation_pattern IN ('sequential', 'alternating')",
			$id
		));
	}

    /**
     * Delete a schedule by ID.
     *
     * @param int $id Schedule ID.
     * @return bool True on success, false on failure.
     */
    public function delete($id) {
        $result = $this->wpdb->delete($this->schedule_table, array('id' => $id), array('%d'));

        if ($result !== false) {
            delete_transient('aips_pending_schedule_stats');
            $this->invalidate_cache_domain( 'schedule', array( 'schedule_id' => absint( $id ) ), 'schedule_deleted' );
        }

        return $result !== false;
    }

    /**
     * Count schedules owned by a campaign.
     *
     * @param int $campaign_id Campaign ID.
     * @return int
     */
    public function count_by_campaign($campaign_id) {
        return (int) $this->wpdb->get_var($this->wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->schedule_table} WHERE campaign_id = %d",
            absint($campaign_id)
        ));
    }

    /**
     * Return the subset of the given IDs that belong to a campaign.
     *
     * Uses a single IN() query instead of one get_by_id() call per ID,
     * avoiding the N+1 pattern in bulk-delete guards.
     *
     * @param int[] $ids Array of schedule IDs to check.
     * @return int[] Schedule IDs that have a non-NULL campaign_id.
     */
    public function get_campaign_owned_ids(array $ids) {
        $ids = array_filter(array_map('absint', $ids));

        if (empty($ids)) {
            return array();
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));
        $rows = $this->wpdb->get_col(
            $this->wpdb->prepare(
                "SELECT id FROM {$this->schedule_table} WHERE id IN ($placeholders) AND campaign_id IS NOT NULL",
                $ids
            )
        );

        return array_map('intval', $rows);
    }

    /**
     * Delete all schedules for a template.
     *
     * @param int $template_id Template ID.
     * @return int|false Number of rows affected or false on failure.
     */
    public function delete_by_template($template_id) {
        $result = $this->wpdb->delete($this->schedule_table, array('template_id' => $template_id), array('%d'));

        if ($result !== false) {
            delete_transient('aips_pending_schedule_stats');
            $this->invalidate_cache_domain( 'schedule', array(), 'schedule_template_deleted' );
        }

        return $result;
    }

    /**
     * Update the last_run timestamp for a schedule.
     *
     * @param int      $id        Schedule ID.
     * @param int|null $timestamp Optional. UTC Unix timestamp. Default current time.
     * @return bool True on success, false on failure.
     */
    public function update_last_run($id, $timestamp = null) {
        if ($timestamp === null) {
            $timestamp = AIPS_DateTime::now()->timestamp();
        }
        
        return $this->update($id, array('last_run' => (int) $timestamp));
    }

    /**
     * Update the last_success_run timestamp for a schedule.
     *
     * @param int      $id        Schedule ID.
     * @param int|null $timestamp Optional. UTC Unix timestamp. Default current time.
     * @return bool True on success, false on failure.
     */
    public function update_last_success_run($id, $timestamp = null) {
        if ($timestamp === null) {
            $timestamp = AIPS_DateTime::now()->timestamp();
        }

        return $this->update($id, array('last_success_run' => (int) $timestamp));
    }
    
    /**
     * Update the next_run timestamp for a schedule.
     *
     * @param int $id        Schedule ID.
     * @param int $timestamp UTC Unix timestamp.
     * @return bool True on success, false on failure.
     */
    public function update_next_run($id, $timestamp) {
        return $this->update($id, array('next_run' => (int) $timestamp));
    }
    
    /**
     * Toggle schedule active status.
     *
     * @param int  $id        Schedule ID.
     * @param bool $is_active Active status.
     * @return bool True on success, false on failure.
     */
    public function set_active($id, $is_active) {
        $data = array('is_active' => $is_active);
        $existing = $is_active ? $this->get_by_id($id) : null;
        if ($existing) {
            $data = array_merge($data, $this->get_reactivation_data($existing));
        }
        return $this->update($id, $data);
    }

    /**
     * Fields to change when a paused schedule is turned back on.
     *
     * A run date that passed while paused moves to the next occurrence the timing
     * rules allow, so the schedule keeps its weekday and time of day. What is left
     * of the old run is then dropped. A run whose date is still ahead is kept, so
     * it can finish.
     *
     * @param object $schedule    Schedule row before the change.
     * @param array  $changes     Other fields saved at the same time, such as a new run date.
     * @param bool   $was_on_hold Whether a paused or archived campaign held back the schedule until now.
     * @return array Empty when the schedule is already active, so a due run or a batch in progress is left alone.
     */
    public function get_reactivation_data($schedule, array $changes = array(), bool $was_on_hold = false): array {
        if (!empty($schedule->is_active) && !$was_on_hold) {
            return array();
        }

        // Slots that passed while the schedule was paused are not missed runs.
        $data     = array('last_success_run' => 0);
        $now      = AIPS_DateTime::now()->timestamp();
        $old_run  = (int) $schedule->next_run;
        $next_run = isset($changes['next_run']) ? (int) $changes['next_run'] : $old_run;
        // The edit form sends dates without seconds.
        $new_date = intdiv($next_run, MINUTE_IN_SECONDS) !== intdiv($old_run, MINUTE_IN_SECONDS);
        $state    = !empty($schedule->run_state) ? json_decode((string) $schedule->run_state, true) : array();
        $waiting  = AIPS_Schedule_Rules::postponed_run($schedule);
        $merged   = (object) array_merge((array) $schedule, $changes);
        $is_past  = $next_run <= ($new_date ? $now - MINUTE_IN_SECONDS : $now);

        if ('once' !== $merged->frequency && $is_past) {
            // An interrupted run has a short retry date; its regular date is kept in the run state.
            $regular_run = (int) ($waiting['resume_next_run'] ?? $state['resume_next_run'] ?? 0);
            if (!$new_date && $regular_run > 0) {
                $next_run = $regular_run;
            }
            $next_run         = (int) AIPS_Interval_Calculator::instance()->calculate_next_occurrence_after(
                $merged->frequency,
                $next_run > 0 ? $next_run : $now,
                $now + 1
            );
            $data['next_run'] = AIPS_Schedule_Rules::next_allowed($merged, $next_run);
            $new_date         = true;
        }

        if ($new_date) {
            // The next run is a different one, so it must not continue the old run's posts.
            $data['run_state']      = null;
            $data['batch_progress'] = null;
        } elseif (!$waiting && empty($state['resumable']) && !in_array($state['status'] ?? '', array('yielded', 'deferred', 'batch_queued', 'batch_processing'), true)) {
            $data['run_state'] = null;
        }

        if ($was_on_hold) {
            $status = $state['status'] ?? '';
            if (!empty($state['is_manual']) && in_array($status, array('batch_queued', 'batch_processing'), true)) {
                // Run Now works while a campaign is paused; its batch may still be going.
                unset($data['run_state'], $data['batch_progress']);
            } elseif (array_key_exists('run_state', $data) && in_array($status, array('batch_queued', 'batch_processing', 'cancelled'), true)) {
                // Slices still queued for the stopped run read this and skip themselves.
                $data['run_state'] = wp_json_encode(array_merge($state, array('status' => 'cancelled')));
            }
        }

        return $data;
    }

    /**
     * Fields to change on a schedule when its paused campaign resumes.
     *
     * A recurring schedule goes on from its next regular date. A one-time schedule
     * whose date has passed has no next date, so it is turned off for the user to
     * run or reschedule. A schedule the user paused is left alone.
     *
     * @param object $schedule Schedule row.
     * @return array Empty when nothing changes.
     */
    public function get_campaign_resume_data($schedule): array {
        if (empty($schedule->is_active)) {
            return array();
        }

        if ('once' === $schedule->frequency) {
            return (int) $schedule->next_run <= AIPS_DateTime::now()->timestamp() ? array('is_active' => 0) : array();
        }

        return $this->get_reactivation_data($schedule, array(), true);
    }

    /**
     * Load decoded batch-progress JSON for a schedule.
     *
     * @param int $id Schedule ID.
     * @return array|null Progress payload, or null when none is stored.
     */
    public function get_batch_progress($id) {
        $schedule = $this->get_by_id($id);
        if (!$schedule || empty($schedule->batch_progress)) {
            return null;
        }

        $decoded = json_decode($schedule->batch_progress, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Persist batch progress for a schedule.
     *
     * Records how many posts in a multi-post batch have been generated so
     * that an interrupted run can resume from the correct index on the next
     * cron invocation.
     *
     * Storing the generated post IDs in the cursor makes resumption more
     * robust: if the process crashes after a post is created but before this
     * method runs, the next cron tick uses `count(post_ids)` as the
     * authoritative completed count and pre-populates the post-ID list, so
     * the batch resumes from the right position without creating duplicates.
     *
     * This method writes directly to the DB without invalidating the
     * `aips_pending_schedule_stats` transient because it is called once per
     * successfully generated post and the transient is not affected by
     * in-flight progress data.
     *
     * @param int   $id        Schedule ID.
     * @param int   $completed Number of posts successfully generated so far.
     * @param int   $total     Total posts expected for this batch.
     * @param int   $last_index Zero-based index of the last post before the first missing one, or -1.
     * @param array $post_ids  IDs of all posts generated so far (prior runs + current session).
     * @return bool True on success, false on failure.
     */
    public function update_batch_progress($id, $completed, $total, $last_index, $post_ids = array()) {
        $progress = wp_json_encode(array(
            'completed'  => absint($completed),
            'total'      => absint($total),
            'last_index' => max(-1, (int) $last_index),
            'post_ids'   => array_values(array_map('absint', $post_ids)),
        ));
        $result = $this->wpdb->update(
            $this->schedule_table,
            array('batch_progress' => $progress),
            array('id' => absint($id)),
            array('%s'),
            array('%d')
        );
        if ( $result !== false ) {
            $this->invalidate_cache_domain( 'schedule', array( 'schedule_id' => absint( $id ) ), 'schedule_batch_progress_updated' );
        }
        return $result !== false;
    }

    /**
     * Clear batch progress for a schedule once a batch finishes successfully.
     *
     * @param int $id Schedule ID.
     * @return bool True on success, false on failure.
     */
    public function clear_batch_progress($id) {
        return $this->update($id, array('batch_progress' => null));
    }

    /**
     * Store the current run state for a schedule as a structured JSON object.
     *
     * Captures the outcome of the most recent run attempt including success/failure
     * status, post counts, and any error details.  Replaces the single `last_error`
     * text field so callers can store richer context (e.g. partial successes, error
     * codes, timestamps) that can drive future circuit-breaker logic.
     *
     * @param int   $id    Schedule ID.
     * @param array $state Associative array to serialise as JSON.
     *                     Recommended keys:
     *                       - 'status'      string  'success' | 'partial' | 'failed'
     *                       - 'error_code'  string  WP_Error error code, if any
     *                       - 'error_message' string Human-readable error text, if any
     *                       - 'completed'   int     Posts successfully generated
     *                       - 'total'       int     Posts requested for this run
     *                       - 'timestamp'   string  ISO-8601 timestamp of this state capture
     *                       - 'resumable'   bool    Set when a large batch stopped part-way
     *                                               through and can be re-dispatched
     *                       - 'resume_index' int    Absolute index the next slice starts at
     * @return bool True on success, false on failure.
     */
    public function update_run_state($id, array $state) {
        return $this->update($id, array('run_state' => wp_json_encode($state)));
    }

    /**
     * Get active schedules that carry a run_state payload.
     *
     * The payload is returned as the raw JSON string on each row; callers decode
     * it and decide what to do. This is intentionally a coarse filter — the
     * schedules table is small, and matching JSON substrings in SQL would couple
     * the query to wp_json_encode's exact output.
     *
     * @return array Array of schedule row objects (may be empty).
     */
    public function get_schedules_with_run_state() {
        return $this->wpdb->get_results( "
            SELECT s.*, t.name as template_name
            FROM {$this->schedule_table} s
            LEFT JOIN {$this->templates_table} t ON s.template_id = t.id
            WHERE s.is_active = 1
              AND s.run_state IS NOT NULL
              AND s.run_state <> ''
            ORDER BY s.id ASC
        " );
    }

    /**
     * Create multiple schedules in a single query.
     *
     * @param array $schedules Array of schedule data arrays.
     * @return int Number of rows inserted.
     */
    public function create_bulk($schedules) {
        if (empty($schedules)) {
            return 0;
        }

        $values = array();
        $placeholders = array();
        $query = "INSERT INTO {$this->schedule_table} (template_id, frequency, next_run, is_active, topic, article_structure_id, rotation_pattern, created_at) VALUES ";

        foreach ($schedules as $data) {
            array_push($values,
                absint($data['template_id']),
                sanitize_text_field($data['frequency']),
                $this->normalize_datetime_input(isset($data['next_run']) ? $data['next_run'] : 0),
                isset($data['is_active']) ? (int) $data['is_active'] : 0,
                isset($data['topic']) ? sanitize_text_field($data['topic']) : '',
                isset($data['article_structure_id']) ? absint($data['article_structure_id']) : null,
                isset($data['rotation_pattern']) ? sanitize_text_field($data['rotation_pattern']) : null,
                AIPS_DateTime::now()->timestamp()
            );
            $placeholders[] = "(%d, %s, %d, %d, %s, %d, %s, %d)";
        }

        $query .= implode(', ', $placeholders);

        $result = $this->wpdb->query($this->wpdb->prepare($query, $values));

        if ($result) {
            delete_transient('aips_pending_schedule_stats');
            $this->invalidate_cache_domain( 'schedule', array(), 'schedule_bulk_created' );
        }

        return $result;
    }

    /**
     * Delete multiple schedules by ID.
     *
     * @param int[] $ids Array of schedule IDs to delete.
     * @return int Number of rows deleted, or false on failure.
     */
    public function delete_bulk(array $ids) {
        if (empty($ids)) {
            return 0;
        }

        $ids = array_map('absint', $ids);
        $ids = array_filter($ids);

        if (empty($ids)) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));
        $result = $this->wpdb->query(
            $this->wpdb->prepare(
                "DELETE FROM {$this->schedule_table} WHERE id IN ($placeholders)",
                $ids
            )
        );

        if ($result !== false) {
            delete_transient('aips_pending_schedule_stats');
            $this->invalidate_cache_domain( 'schedule', array(), 'schedule_bulk_deleted' );
        }

        return $result;
    }

    /**
     * Set the active status for multiple schedules.
     *
     * @param int[] $ids       Array of schedule IDs.
     * @param int   $is_active 1 to activate, 0 to pause.
     * @return int|false Number of rows updated, or false on failure.
     */
    public function set_active_bulk(array $ids, $is_active) {
        if (empty($ids)) {
            return 0;
        }

        $ids = array_map('absint', $ids);
        $ids = array_filter($ids);

        if (empty($ids)) {
            return 0;
        }

        $is_active = $is_active ? 1 : 0;
        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));
        $query_args = array_merge(array($is_active), $ids);
        $status_sql = $is_active ? ", status = 'active'" : '';
        $paused     = $is_active
            ? $this->wpdb->get_results(
                $this->wpdb->prepare("SELECT * FROM {$this->schedule_table} WHERE is_active = 0 AND id IN ($placeholders)", $ids)
            )
            : array();
        $result = $this->wpdb->query(
            $this->wpdb->prepare(
                "UPDATE {$this->schedule_table} SET is_active = %d{$status_sql} WHERE id IN ($placeholders)",
                $query_args
            )
        );

        if ($result !== false) {
            foreach ((array) $paused as $schedule) {
                $this->update((int) $schedule->id, $this->get_reactivation_data($schedule));
            }
            delete_transient('aips_pending_schedule_stats');
            $this->invalidate_cache_domain( 'schedule', array(), 'schedule_bulk_active_updated' );
        }

        return $result;
    }

    /**
     * Get post count for a set of schedule IDs (sum of template post_quantity).
     *
     * Each schedule runs once and generates as many posts as its template's
     * post_quantity setting specifies (minimum 1).
     *
     * @param int[] $ids Array of schedule IDs.
     * @return int Total number of posts that would be generated.
     */
    public function get_post_count_for_schedules(array $ids) {
        if (empty($ids)) {
            return 0;
        }

        $ids = array_map('absint', $ids);
        $ids = array_filter($ids);

        if (empty($ids)) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));
        $result = $this->wpdb->get_var(
            $this->wpdb->prepare(
                "SELECT SUM(COALESCE(NULLIF(t.post_quantity, 0), 1))
                 FROM {$this->schedule_table} s
                 LEFT JOIN {$this->templates_table} t ON s.template_id = t.id
                 WHERE s.id IN ($placeholders)",
                $ids
            )
        );

        return (int) $result;
    }

    /**
     * Get all active schedules, except those a paused or archived campaign holds back.
     *
     * Returns schedules with only the columns needed for schedule calculations
     * (template_id, next_run, frequency), ordered by template_id.
     *
     * Results are cached with a medium-tier persistent cache and invalidated
     * whenever a schedule is created, updated, or deleted.
     *
     * @return array Array of schedule objects (template_id, next_run, frequency).
     */
    public function get_active_schedules() {
        return $this->cache_read(
            'schedules.get_active',
            array(),
            function() {
                return $this->wpdb->get_results(
                    "SELECT s.template_id, s.next_run, s.frequency FROM {$this->schedule_table} s WHERE s.is_active = 1 AND {$this->not_on_hold_sql()} ORDER BY s.template_id"
                );
            }
        );
    }

    /**
     * Get active schedules for a specific template.
     *
     * @param int $template_id Template ID.
     * @return array Array of active schedule objects for this template.
     */
    public function get_active_schedules_by_template($template_id) {
        return $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT * FROM {$this->schedule_table} WHERE template_id = %d AND is_active = 1",
            absint($template_id)
        ));
    }

    /**
     * Count schedules by status.
     *
     * @return array {
     *     @type int $total  Total number of schedules.
     *     @type int $active Number of active schedules that no paused or archived campaign holds back.
     * }
     */
    public function count_by_status() {
        $results = $this->wpdb->get_row("
            SELECT
                COUNT(*) as total,
                SUM(CASE WHEN s.is_active = 1 AND {$this->not_on_hold_sql()} THEN 1 ELSE 0 END) as active
            FROM {$this->schedule_table} s
        ");
        
        return array(
            'total' => isset($results->total) ? (int) $results->total : 0,
            'active' => isset($results->active) ? (int) $results->active : 0,
        );
    }

    /**
     * Normalize legacy MySQL datetimes and timestamp-like values to UTC timestamps.
     *
     * The schedule schema stores bigint timestamps, but some older call sites and
     * tests still pass MySQL datetime strings.
     *
     * @param mixed $value Timestamp or datetime-like input.
     * @return int UTC Unix timestamp, or 0 when the value cannot be parsed.
     */
    private function normalize_datetime_input($value) {
        if ($value instanceof AIPS_DateTime) {
            return $value->timestamp();
        }

        if (is_numeric($value)) {
            return max(0, (int) $value);
        }

        if (is_string($value)) {
            $parsed = AIPS_DateTime::fromMysqlOrNull(sanitize_text_field($value));
            if ($parsed !== null) {
                return $parsed->timestamp();
            }
        }

        return 0;
    }

    /**
     * Drop every cached schedule, for changes made outside this repository.
     *
     * @return void
     */
    public function flush_cache(): void {
        delete_transient('aips_pending_schedule_stats');
        $this->invalidate_cache_domain( 'schedule', array(), 'schedules_changed' );
    }

    /**
     * Return the repository cache group for schedule reads.
     *
     * @return string
     */
    protected function repository_cache_group(): string {
        return 'aips_schedules';
    }

    /**
     * Return the explicit repository cache policies for schedule reads.
     *
     * @return array
     */
    protected function repository_cache_policies(): array {
        return array(
            'schedules.get_all'           => array(
                'tier'        => 'medium',
                'tags'        => array( 'schedules' ),
                'description' => 'Cache schedule list reads including active-only filtering.',
            ),
            'schedules.get_by_id'         => array(
                'tier'        => 'long',
                'tags'        => array( 'schedules', 'schedule:{schedule_id}' ),
                'cache_null'  => false,
                'description' => 'Cache single schedule reads by ID.',
            ),
            'schedules.get_due_schedules' => array(
                'tier'        => 'request',
                'tags'        => array( 'schedules' ),
                'description' => 'Request-scoped cache for due schedules; avoids persistent pollution from timestamp-keyed entries.',
            ),
            'schedules.get_active'        => array(
                'tier'        => 'medium',
                'tags'        => array( 'schedules' ),
                'description' => 'Cache active schedule list for scheduling-calculation callers.',
            ),
        );
    }
}

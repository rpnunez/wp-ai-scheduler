<?php
/**
 * Campaigns Repository
 *
 * Canonical parent-model repository for campaigns and their owned child rows.
 *
 * @package AI_Post_Scheduler
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

if (!trait_exists('AIPS_Cacheable_Repository')) {
	require_once __DIR__ . '/trait-aips-cacheable-repository.php';
}

class AIPS_Campaigns_Repository {
	use AIPS_Cacheable_Repository;

	/**
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * @var wpdb
	 */
	private $wpdb;

	/**
	 * @var string
	 */
	private $campaigns_table;

	/**
	 * @var string
	 */
	private $campaign_templates_table;

	/**
	 * @var string
	 */
	private $templates_table;

	/**
	 * @var string
	 */
	private $schedule_table;

	/**
	 * @var string
	 */
	private $history_table;

	/**
	 * @var string
	 */
	private $history_log_table;

	/**
	 * @var AIPS_Template_Repository
	 */
	private $template_repository;

	/**
	 * @var AIPS_Schedule_Repository
	 */
	private $schedule_repository;


	/**
	 * Get singleton instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if (self::$instance === null) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	public function __construct($template_repository = null, $schedule_repository = null) {
		global $wpdb;

		$this->wpdb = $wpdb;
		$this->campaigns_table = $wpdb->prefix . 'aips_campaigns';
		$this->campaign_templates_table = $wpdb->prefix . 'aips_campaign_templates';
		$this->templates_table = $wpdb->prefix . 'aips_templates';
		$this->schedule_table = $wpdb->prefix . 'aips_schedule';
		$this->history_table = $wpdb->prefix . 'aips_history';
		$this->history_log_table = $wpdb->prefix . 'aips_history_log';
		$this->template_repository = $template_repository ?: AIPS_Template_Repository::instance();
		$this->schedule_repository = $schedule_repository ?: AIPS_Schedule_Repository::instance();
	}

	/**
	 * Fetch campaigns with ownership and generation metrics.
	 *
	 * @param bool|null $archived Optional archive filter.
	 * @param int|null  $campaign_id Optional campaign ID filter.
	 * @return array
	 */
	public function get_campaigns($archived = null, $campaign_id = null) {
		$where_clauses = array();
		$where_args = array();

		if ($archived !== null) {
			$where_clauses[] = 'c.is_archived = %d';
			$where_args[] = $archived ? 1 : 0;
		}

		if ($campaign_id !== null) {
			$campaign_id = absint($campaign_id);
			if (!$campaign_id) {
				return array();
			}

			$where_clauses[] = 'c.id = %d';
			$where_args[] = $campaign_id;
		}

		$where_sql = empty($where_clauses) ? '' : 'WHERE ' . implode(' AND ', $where_clauses);
		$order_sql = null === $campaign_id ? 'ORDER BY c.is_archived ASC, c.created_at DESC' : '';

		$sql = $this->build_campaign_metrics_query($where_sql, $order_sql, $campaign_id ? (int) $campaign_id : 0);

		$rows = empty($where_args)
			? $this->wpdb->get_results($sql)
			: $this->wpdb->get_results($this->wpdb->prepare($sql, $where_args));

		if (empty($rows)) {
			return array();
		}

		foreach ($rows as $row) {
			$this->normalize_campaign_row($row);
		}

		return $rows;
	}

	/**
	 * Fetch one campaign row.
	 *
	 * Non-null results are cached with a long-tier persistent cache.
	 * Null results (campaign not found) are never cached.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return object|null
	 */
	public function get_campaign_by_id($campaign_id) {
		$campaign_id = absint($campaign_id);
		if (!$campaign_id) {
			return null;
		}

		return $this->cache_read(
			'campaigns.get_campaign_by_id',
			array( 'campaign_id' => $campaign_id ),
			function() use ( $campaign_id ) {
				$sql  = $this->build_campaign_metrics_query('WHERE c.id = %d', '', $campaign_id);
				$rows = $this->wpdb->get_results($this->wpdb->prepare($sql, $campaign_id));
				if (empty($rows)) {
					return null;
				}
				$row = $rows[0];
				$this->normalize_campaign_row($row);
				return $row;
			}
		);
	}

	/**
	 * Get summary stats for the campaigns page.
	 *
	 * @return array
	 */
	public function get_summary_stats() {
		$stats = $this->wpdb->get_row("
			SELECT
				COUNT(*) AS total_campaigns,
				SUM(CASE WHEN is_archived = 0 THEN 1 ELSE 0 END) AS active_campaigns,
				SUM(CASE WHEN is_archived = 1 THEN 1 ELSE 0 END) AS archived_campaigns
			FROM {$this->campaigns_table}
		");

		return array(
			'total'    => isset($stats->total_campaigns) ? (int) $stats->total_campaigns : 0,
			'active'   => isset($stats->active_campaigns) ? (int) $stats->active_campaigns : 0,
			'archived' => isset($stats->archived_campaigns) ? (int) $stats->archived_campaigns : 0,
		);
	}

	/**
	 * Get campaign metrics payload.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array
	 */
	public function get_campaign_metrics($campaign_id) {
		$campaign = $this->get_campaign_by_id($campaign_id);

		if (!$campaign) {
			return array(
				'posts_generated' => 0,
				'last_run' => null,
				'next_run' => null,
				'template_count' => 0,
				'schedule_count' => 0,
			);
		}

		return array(
			'posts_generated' => (int) $campaign->generated_posts_count,
			'last_run' => !empty($campaign->last_run) ? (int) $campaign->last_run : null,
			'next_run' => !empty($campaign->next_run) ? (int) $campaign->next_run : null,
			'template_count' => (int) $campaign->linked_template_count,
			'schedule_count' => (int) $campaign->linked_schedule_count,
		);
	}

	/**
	 * Get health counters and warning inputs for one campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array
	 */
	public function get_campaign_health($campaign_id) {
		$campaign_id = absint($campaign_id);
		if (!$campaign_id) {
			return array(
				'failed_generation_count' => 0,
				'pending_review_count' => 0,
				'inactive_schedule_count' => 0,
				'empty_template_prompt_count' => 0,
				'has_future_run' => false,
				'failed_last_run' => false,
			);
		}

		$posts_table = $this->wpdb->posts;
		$now = AIPS_DateTime::now()->timestamp();

		$history_stats = $this->wpdb->get_row($this->wpdb->prepare(
			"SELECT
				SUM(CASE WHEN h.status = 'failed' THEN 1 ELSE 0 END) AS failed_generation_count,
				COUNT(DISTINCT CASE WHEN h.status IN ('completed', 'partial') AND h.post_id IS NOT NULL AND p.post_status IN ('draft', 'pending') THEN h.post_id END) AS pending_review_count
			FROM {$this->history_table} h
			LEFT JOIN {$posts_table} p ON h.post_id = p.ID
			WHERE h.campaign_id = %d",
			$campaign_id
		));

		$schedule_stats = $this->wpdb->get_row($this->wpdb->prepare(
			"SELECT
				SUM(CASE WHEN is_active = 0 OR status != 'active' THEN 1 ELSE 0 END) AS inactive_schedule_count,
				SUM(CASE WHEN is_active = 1 AND next_run > %d THEN 1 ELSE 0 END) AS future_run_count
			FROM {$this->schedule_table}
			WHERE campaign_id = %d",
			$now,
			$campaign_id
		));

		$empty_prompt_count = (int) $this->wpdb->get_var($this->wpdb->prepare(
			"SELECT COUNT(*) FROM {$this->templates_table} t
			INNER JOIN {$this->campaign_templates_table} ct ON ct.template_id = t.id
			WHERE ct.campaign_id = %d AND TRIM(COALESCE(t.prompt_template, '')) = ''",
			$campaign_id
		));

		$last_history_status = $this->wpdb->get_var($this->wpdb->prepare(
			"SELECT status FROM {$this->history_table} WHERE campaign_id = %d ORDER BY id DESC LIMIT 1",
			$campaign_id
		));

		return array(
			'failed_generation_count' => isset($history_stats->failed_generation_count) ? (int) $history_stats->failed_generation_count : 0,
			'pending_review_count' => isset($history_stats->pending_review_count) ? (int) $history_stats->pending_review_count : 0,
			'inactive_schedule_count' => isset($schedule_stats->inactive_schedule_count) ? (int) $schedule_stats->inactive_schedule_count : 0,
			'empty_template_prompt_count' => $empty_prompt_count,
			'has_future_run' => isset($schedule_stats->future_run_count) && (int) $schedule_stats->future_run_count > 0,
			'failed_last_run' => 'failed' === $last_history_status,
		);
	}

	/**
	 * Get recent campaign activity across history and history log rows.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @param int $limit Number of activity rows.
	 * @return array
	 */
	public function get_recent_activity($campaign_id, $limit = 10) {
		$campaign_id = absint($campaign_id);
		$limit = max(1, min(50, absint($limit)));
		if (!$campaign_id) {
			return array();
		}

		$sql = "
			(SELECT
				'history' AS activity_source,
				h.id AS activity_id,
				h.id AS history_id,
				h.status AS activity_type,
				COALESCE(NULLIF(h.generated_title, ''), NULLIF(h.error_message, ''), h.creation_method, 'History entry') AS activity_details,
				h.created_at AS activity_timestamp,
				h.post_id AS post_id,
				h.template_id AS template_id
			FROM {$this->history_table} h
			WHERE h.campaign_id = %d)
			UNION ALL
			(SELECT
				'history_log' AS activity_source,
				l.id AS activity_id,
				h.id AS history_id,
				COALESCE(JSON_UNQUOTE(JSON_EXTRACT(l.details, '$.log_subtype')), CAST(l.history_type_id AS CHAR)) AS activity_type,
				COALESCE(NULLIF(l.details, ''), 'Log entry') AS activity_details,
				l.timestamp AS activity_timestamp,
				h.post_id AS post_id,
				h.template_id AS template_id
			FROM {$this->history_log_table} l
			INNER JOIN {$this->history_table} h ON l.history_id = h.id
			WHERE h.campaign_id = %d)
			ORDER BY activity_timestamp DESC, activity_id DESC
			LIMIT %d
		";

		return $this->wpdb->get_results($this->wpdb->prepare($sql, $campaign_id, $campaign_id, $limit));
	}

	/**
	 * Get recent generated posts attributed to a campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @param int $limit Number of posts.
	 * @return array
	 */
	public function get_recent_generated_posts($campaign_id, $limit = 10) {
		$campaign_id = absint($campaign_id);
		$limit = max(1, min(50, absint($limit)));
		if (!$campaign_id) {
			return array();
		}

		$posts_table = $this->wpdb->posts;
		// Newest generation run of this campaign per post; event rows are never "the post's run".
		$latest_run  = AIPS_History_Sql::latest_generation_run_subquery(array('campaign_id' => $campaign_id));

		return $this->wpdb->get_results($this->wpdb->prepare(
			"SELECT
				h.id AS history_id,
				h.post_id,
				h.generated_title,
				h.created_at,
				h.completed_at,
				p.post_title,
				p.post_status,
				p.post_date,
				p.post_modified,
				t.name AS template_name
			FROM {$this->history_table} h
			INNER JOIN {$latest_run} latest ON latest.latest_history_id = h.id
			INNER JOIN {$posts_table} p ON h.post_id = p.ID
			LEFT JOIN {$this->templates_table} t ON h.template_id = t.id
			ORDER BY COALESCE(NULLIF(h.completed_at, 0), h.created_at) DESC, h.id DESC
			LIMIT %d",
			$limit
		));
	}

	/**
	 * Get campaigns for content filter dropdowns.
	 *
	 * @return array
	 */
	public function get_campaign_filter_options() {
		return $this->wpdb->get_results("
			SELECT id, name, is_active, is_archived
			FROM {$this->campaigns_table}
			ORDER BY is_archived ASC, name ASC
		");
	}

	/**
	 * Whether a campaign is paused or archived, so its schedules must not run on their own.
	 *
	 * Deliberately uncached: long runs check it between posts. A campaign that no
	 * longer exists does not hold its schedules back.
	 *
	 * @param int|null $campaign_id Campaign ID, or empty for a standalone schedule.
	 * @return bool
	 */
	public function is_on_hold($campaign_id): bool {
		$campaign_id = absint($campaign_id);

		return $campaign_id > 0 && null !== $this->wpdb->get_var($this->wpdb->prepare(
			"SELECT id FROM {$this->campaigns_table} WHERE id = %d AND (is_active = 0 OR is_archived = 1)",
			$campaign_id
		));
	}

	/**
	 * IDs of all paused and archived campaigns.
	 *
	 * @return int[]
	 */
	public function get_on_hold_ids(): array {
		return array_map('intval', (array) $this->wpdb->get_col("SELECT id FROM {$this->campaigns_table} WHERE is_active = 0 OR is_archived = 1"));
	}

	/**
	 * SQL condition for schedules that no paused or archived campaign holds back.
	 *
	 * @param string $campaign_id_column Trusted column reference, such as `s.campaign_id`.
	 * @return string
	 */
	public static function not_on_hold_sql(string $campaign_id_column): string {
		global $wpdb;

		return "NOT EXISTS (
			SELECT 1 FROM {$wpdb->prefix}aips_campaigns held_campaign
			WHERE held_campaign.id = {$campaign_id_column} AND (held_campaign.is_active = 0 OR held_campaign.is_archived = 1)
		)";
	}

	/**
	 * Create and finalize a new campaign with owned child records.
	 *
	 * @param array $payload Wizard payload.
	 * @return array{campaign_id:int,template_id:int,schedule_id:int}|WP_Error
	 */
	public function create_campaign_bundle($payload) {
		$started_transaction = $this->start_transaction();
		$campaign_id = $this->create_campaign(array(
			'name'          => $payload['campaign_name'],
			'content_goal'  => $payload['content_goal'],
			'campaign_mode' => $payload['campaign_mode'],
			'is_active'     => $payload['is_active'],
			'is_archived'   => 0,
		));

		if (!$campaign_id) {
			return $this->rollback_with_error(
				$started_transaction,
				$this->build_campaign_error('campaign_create_failed', __('Campaign could not be saved.', 'ai-post-scheduler'))
			);
		}

		// "Use existing template" links that template as it is, with the wizard's
		// post settings kept as campaign overrides, instead of copying it.
		$link_overrides = array();
		if (isset($payload['template_mode']) && 'existing' === $payload['template_mode']) {
			$template_id = isset($payload['template_id']) ? absint($payload['template_id']) : 0;
			if (!$template_id || !$this->template_repository->get_by_id($template_id)) {
				return $this->rollback_with_error(
					$started_transaction,
					$this->build_campaign_error('campaign_template_not_found', __('The selected template no longer exists.', 'ai-post-scheduler'))
				);
			}
			$link_overrides = $this->wizard_post_overrides($payload);
		} else {
			$template_id = $this->create_campaign_template($campaign_id, $payload);
		}
		if (is_wp_error($template_id)) {
			return $this->rollback_with_error($started_transaction, $template_id);
		}

		if (!$template_id) {
			return $this->rollback_with_error(
				$started_transaction,
				$this->build_campaign_error('campaign_template_create_failed', __('Template could not be saved.', 'ai-post-scheduler'))
			);
		}

		$link_result = $this->link_template($campaign_id, $template_id, $link_overrides);
		if (is_wp_error($link_result)) {
			return $this->rollback_with_error($started_transaction, $link_result);
		}

		$scheduler = new AIPS_Scheduler();
		$schedule_id = $scheduler->save_schedule(array(
			'template_id'           => $template_id,
			'campaign_id'           => $campaign_id,
			'title'                 => $payload['campaign_name'],
			'frequency'             => $payload['frequency'],
			'start_time'            => $payload['start_time'],
			// A campaign created paused holds this schedule back until it is resumed.
			'is_active'             => 1,
			'topic'                 => $payload['content_goal'],
			'article_structure_id'  => $payload['article_structure_id'],
			'rotation_pattern'      => $payload['rotation_pattern'],
			'author_id'             => $payload['author_id'],
			'campaign_mode'         => $payload['campaign_mode'],
			'post_type_rules'       => $payload['post_type_rules'],
			'blackout_dates'        => $payload['blackout_dates'],
			'time_window_start'     => $payload['time_window_start'],
			'time_window_end'       => $payload['time_window_end'],
			'day_preferences'       => $payload['day_preferences'],
			'season_end_date'       => $payload['season_end_date'],
		));

		if (is_wp_error($schedule_id)) {
			return $this->rollback_with_error($started_transaction, $schedule_id);
		}

		if (!$schedule_id) {
			return $this->rollback_with_error(
				$started_transaction,
				$this->build_campaign_error('campaign_schedule_create_failed', __('Schedule could not be created.', 'ai-post-scheduler'))
			);
		}

		if ($started_transaction) {
			$this->wpdb->query('COMMIT');
		}

		$this->invalidate_cache_domain( 'campaign', array( 'campaign_id' => absint( $campaign_id ) ), 'campaign_updated' );

		return array(
			'campaign_id' => (int) $campaign_id,
			'template_id' => (int) $template_id,
			'schedule_id' => (int) $schedule_id,
		);
	}

	/**
	 * Duplicate a campaign as a new parent with new child rows.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return int|WP_Error
	 */
	public function duplicate_campaign($campaign_id) {
		$campaign_id = absint($campaign_id);
		if (!$campaign_id) {
			return $this->build_campaign_error('invalid_campaign_id', __('Invalid campaign ID.', 'ai-post-scheduler'));
		}

		$campaign = $this->get_campaign_by_id($campaign_id);
		if (!$campaign) {
			return $this->build_campaign_error('campaign_not_found', __('Campaign not found.', 'ai-post-scheduler'));
		}

		$templates = $this->get_templates_by_campaign($campaign_id);
		$schedules = $this->get_schedules_by_campaign($campaign_id);
		$started_transaction = $this->start_transaction();

		$new_campaign_id = $this->create_campaign(array(
			'name'                         => $campaign->name . ' ' . __('(Copy)', 'ai-post-scheduler'),
			'content_goal'                 => $campaign->content_goal,
			'prompt_directives'            => isset($campaign->prompt_directives) ? $campaign->prompt_directives : '',
			'default_article_structure_id' => !empty($campaign->default_article_structure_id) ? $campaign->default_article_structure_id : null,
			'default_post_status'          => !empty($campaign->default_post_status) ? $campaign->default_post_status : null,
			'default_voice_id'             => !empty($campaign->default_voice_id) ? $campaign->default_voice_id : null,
			'default_author_id'            => !empty($campaign->default_author_id) ? $campaign->default_author_id : null,
			'default_categories'           => !empty($campaign->default_categories) ? $campaign->default_categories : null,
			'default_tags'                 => !empty($campaign->default_tags) ? $campaign->default_tags : null,
			'campaign_mode'                => $campaign->campaign_mode,
			'silo_enabled'                 => !empty($campaign->silo_enabled) ? 1 : 0,
			'pillar_post_id'               => null,
			'pillar_template_id'           => !empty($campaign->pillar_template_id) ? (int) $campaign->pillar_template_id : null,
			'pillar_anchor_keywords'       => isset($campaign->pillar_anchor_keywords) ? $campaign->pillar_anchor_keywords : null,
			'is_active'                    => 0,
			'is_archived'                  => 0,
		));

		if (!$new_campaign_id) {
			return $this->rollback_with_error(
				$started_transaction,
				$this->build_campaign_error('campaign_duplicate_failed', __('Campaign could not be duplicated.', 'ai-post-scheduler'))
			);
		}

		$template_map = array();
		foreach ($templates as $template) {
			$overrides     = !empty($template->campaign_overrides) ? json_decode($template->campaign_overrides, true) : array();
			$template_data = get_object_vars($template);
			unset($template_data['id'], $template_data['created_at'], $template_data['updated_at'], $template_data['campaign_overrides'], $template_data['sort_order'], $template_data['linked_at']);
			$template_data['name'] = $template->name . ' ' . __('(Copy)', 'ai-post-scheduler');
			$new_template_id = $this->template_repository->create($template_data);

			if (!$new_template_id) {
				return $this->rollback_with_error(
					$started_transaction,
					$this->build_campaign_error('campaign_template_duplicate_failed', __('Campaign template could not be duplicated.', 'ai-post-scheduler'))
				);
			}

			// Copy what a template clone copies: integration field mappings and attached images.
			if (!$this->get_integration_mappings_repository()->clone_template_mappings((int) $template->id, (int) $new_template_id)) {
				return $this->rollback_with_error(
					$started_transaction,
					$this->build_campaign_error('campaign_template_duplicate_failed', __('Campaign template could not be duplicated.', 'ai-post-scheduler'))
				);
			}
			$this->get_post_images_repository()->clone_for_entity('template', (int) $template->id, 'template', (int) $new_template_id);

			$link_result = $this->link_template($new_campaign_id, (int) $new_template_id, is_array($overrides) ? $overrides : array(), isset($template->sort_order) ? (int) $template->sort_order : 0);
			if (is_wp_error($link_result)) {
				return $this->rollback_with_error($started_transaction, $link_result);
			}

			$template_map[(int) $template->id] = (int) $new_template_id;
		}

		if (!empty($campaign->pillar_template_id) && isset($template_map[(int) $campaign->pillar_template_id])) {
			$this->wpdb->update(
				$this->campaigns_table,
				array('pillar_template_id' => $template_map[(int) $campaign->pillar_template_id]),
				array('id' => $new_campaign_id)
			);
		}

		foreach ($schedules as $schedule) {
			$schedule_data = get_object_vars($schedule);
			unset($schedule_data['id'], $schedule_data['schedule_history_id'], $schedule_data['last_run'], $schedule_data['created_at']);
			$schedule_data['template_id'] = isset($template_map[(int) $schedule->template_id]) ? $template_map[(int) $schedule->template_id] : (int) $schedule->template_id;
			$schedule_data['campaign_id'] = $new_campaign_id;
			$schedule_data['title'] = $schedule->title . ' ' . __('(Copy)', 'ai-post-scheduler');
			// The copy is paused, which holds back its schedules. Ones paused in the original stay paused.
			$now = AIPS_DateTime::now()->timestamp();
			// A one-time copy keeps a date still ahead; otherwise resuming the copy would turn it off as overdue.
			$schedule_data['next_run'] = 'once' === $schedule->frequency ? max($now, (int) $schedule->next_run) : $now;

			$new_schedule_id = (new AIPS_Scheduler())->save_schedule($schedule_data);
			if (is_wp_error($new_schedule_id)) {
				return $this->rollback_with_error($started_transaction, $new_schedule_id);
			}

			if (!$new_schedule_id) {
				return $this->rollback_with_error(
					$started_transaction,
					$this->build_campaign_error('campaign_schedule_duplicate_failed', __('Campaign schedule could not be duplicated.', 'ai-post-scheduler'))
				);
			}
		}

		if ($started_transaction) {
			$this->wpdb->query('COMMIT');
		}

		$this->invalidate_cache_domain( 'campaign', array( 'campaign_id' => absint( $new_campaign_id ) ), 'campaign_duplicated' );

		return (int) $new_campaign_id;
	}

	/**
	 * Integration field mappings repository, used when duplicating campaign templates.
	 *
	 * @return AIPS_Integration_Mappings_Repository
	 */
	protected function get_integration_mappings_repository() {
		return new AIPS_Integration_Mappings_Repository();
	}

	/**
	 * Post images repository, used when duplicating campaign templates.
	 *
	 * @return AIPS_Post_Images_Repository
	 */
	protected function get_post_images_repository() {
		return new AIPS_Post_Images_Repository();
	}

	/**
	 * Pause or resume a campaign.
	 *
	 * A paused campaign holds back its schedules without turning them off, so
	 * resuming never turns on one the user had paused. Before a campaign resumes,
	 * the runs that came due meanwhile are moved on.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @param int $is_active Active flag.
	 * @return bool|WP_Error
	 */
	public function set_active($campaign_id, $is_active) {
		$campaign_id = absint($campaign_id);
		$is_active = $is_active ? 1 : 0;
		if (!$campaign_id) {
			return $this->build_campaign_error('invalid_campaign_id', __('Invalid campaign ID.', 'ai-post-scheduler'));
		}

		$campaign = $this->get_campaign_by_id($campaign_id);
		if (!$campaign) {
			return $this->build_campaign_error('campaign_not_found', __('Campaign not found.', 'ai-post-scheduler'));
		}

		if ((int) $campaign->is_active === $is_active && (int) $campaign->is_archived === 0) {
			return true;
		}

		// Moved first: cron can claim an overdue schedule as soon as the campaign is active.
		if ($is_active) {
			foreach ($this->get_schedules_by_campaign($campaign_id) as $schedule) {
				$changes = $this->schedule_repository->get_campaign_resume_data($schedule);
				if ($changes) {
					$this->schedule_repository->update((int) $schedule->id, $changes);
				}
			}
		}

		return $this->update_campaign($campaign_id, array('is_active' => $is_active));
	}

	/**
	 * Archive a campaign, which also holds back its schedules.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool|WP_Error
	 */
	public function archive_campaign($campaign_id) {
		$campaign_id = absint($campaign_id);
		if (!$campaign_id) {
			return $this->build_campaign_error('invalid_campaign_id', __('Invalid campaign ID.', 'ai-post-scheduler'));
		}

		$campaign = $this->get_campaign_by_id($campaign_id);
		if (!$campaign) {
			return $this->build_campaign_error('campaign_not_found', __('Campaign not found.', 'ai-post-scheduler'));
		}

		if ((int) $campaign->is_archived === 1 && (int) $campaign->is_active === 0) {
			return true;
		}

		return $this->update_campaign($campaign_id, array(
			'is_active' => 0,
			'is_archived' => 1,
		));
	}

	/**
	 * Restore an archived campaign as paused, so its schedules stay held back.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool|WP_Error
	 */
	public function restore_campaign($campaign_id) {
		$campaign_id = absint($campaign_id);
		if (!$campaign_id) {
			return $this->build_campaign_error('invalid_campaign_id', __('Invalid campaign ID.', 'ai-post-scheduler'));
		}

		$campaign = $this->get_campaign_by_id($campaign_id);
		if (!$campaign) {
			return $this->build_campaign_error('campaign_not_found', __('Campaign not found.', 'ai-post-scheduler'));
		}

		if ((int) $campaign->is_archived === 0 && (int) $campaign->is_active === 0) {
			return true;
		}

		return $this->update_campaign($campaign_id, array(
			'is_archived' => 0,
			'is_active' => 0,
		));
	}

	/**
	 * Delete a campaign when no generated posts are attached.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool|WP_Error
	 */
	public function delete_campaign($campaign_id) {
		$campaign_id = absint($campaign_id);

		if (!$campaign_id) {
			return $this->build_campaign_error('invalid_campaign_id', __('Invalid campaign ID.', 'ai-post-scheduler'));
		}

		if (!$this->can_delete_campaign($campaign_id)) {
			return $this->build_campaign_error('delete_blocked', __('This campaign has generated posts and can only be archived.', 'ai-post-scheduler'));
		}

		$started_transaction = $this->start_transaction();

		// Unlink templates from this campaign.
		$unlinked = $this->wpdb->delete(
			$this->campaign_templates_table,
			array('campaign_id' => $campaign_id),
			array('%d')
		);

		if (false === $unlinked) {
			return $this->rollback_with_error(
				$started_transaction,
				$this->build_campaign_error('campaign_template_unlink_failed', __('Failed to unlink campaign templates.', 'ai-post-scheduler'))
			);
		}

		foreach ($this->get_schedules_by_campaign($campaign_id) as $schedule) {
			if (!$this->schedule_repository->delete((int) $schedule->id)) {
				return $this->rollback_with_error(
					$started_transaction,
					$this->build_campaign_error('campaign_schedule_delete_failed', __('Failed to delete campaign schedule.', 'ai-post-scheduler'))
				);
			}
		}


		$deleted = $this->wpdb->delete(
			$this->campaigns_table,
			array('id' => $campaign_id),
			array('%d')
		);

		if ($deleted === false) {
			return $this->rollback_with_error(
				$started_transaction,
				$this->build_campaign_error('campaign_delete_failed', __('Campaign could not be deleted.', 'ai-post-scheduler'))
			);
		}

		// History rows are kept: they are the audit trail of what happened to this
		// campaign, including the record of its deletion.

		if ($started_transaction) {
			$this->wpdb->query('COMMIT');
		}

		$this->invalidate_cache_domain( 'campaign', array( 'campaign_id' => absint( $campaign_id ) ), 'campaign_updated' );

		return true;
	}

	/**
	 * Check whether a campaign can be deleted.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool
	 */
	public function can_delete_campaign($campaign_id) {
		return $this->get_generated_post_count($campaign_id) === 0;
	}

	/**
	 * Count historical generated post rows attached to a campaign.
	 *
	 * Lifecycle events and logs that did not generate a post are excluded
	 * so empty campaigns can be safely deleted.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return int
	 */
	public function get_generated_post_count($campaign_id) {
		return (int) $this->wpdb->get_var($this->wpdb->prepare(
			"SELECT COUNT(*) FROM {$this->history_table} WHERE campaign_id = %d AND record_kind = 'generation' AND (post_id IS NOT NULL OR status IN ('completed', 'partial'))",
			absint($campaign_id)
		));
	}

	/**
	 * IDs of posts a campaign has generated, from its history records.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return int[]
	 */
	public function get_generated_post_ids($campaign_id) {
		$campaign_id = absint($campaign_id);
		if (!$campaign_id) {
			return array();
		}

		$rows = $this->wpdb->get_col($this->wpdb->prepare(
			"SELECT DISTINCT post_id FROM {$this->history_table} WHERE campaign_id = %d AND post_id IS NOT NULL",
			$campaign_id
		));

		return array_values(array_filter(array_map('intval', (array) $rows)));
	}

	/**
	 * Invalidate cache for a specific campaign or all campaigns.
	 *
	 * @param int $campaign_id Optional campaign ID. If omitted or 0, invalidates all campaigns.
	 * @return void
	 */
	public function flush_campaign_cache($campaign_id = 0) {
		$campaign_id = absint($campaign_id);
		$context     = $campaign_id > 0 ? array('campaign_id' => $campaign_id) : array();

		$this->invalidate_cache_domain('campaign', $context, 'campaign_flushed');
	}

	/**
	 * Create a campaign parent row.
	 *
	 * @param array $data Campaign data.
	 * @return int|false
	 */
	public function create_campaign($data) {
		$now = AIPS_DateTime::now()->timestamp();
		$result = $this->wpdb->insert(
			$this->campaigns_table,
			array(
				'name'                         => sanitize_text_field($data['name']),
				'content_goal'                 => isset($data['content_goal']) ? sanitize_textarea_field($data['content_goal']) : '',
				'prompt_directives'            => isset($data['prompt_directives']) ? wp_kses_post($data['prompt_directives']) : '',
				'default_article_structure_id' => !empty($data['default_article_structure_id']) ? absint($data['default_article_structure_id']) : null,
				'default_post_status'          => isset($data['default_post_status']) ? sanitize_key($data['default_post_status']) : null,
				'default_voice_id'             => !empty($data['default_voice_id']) ? absint($data['default_voice_id']) : null,
				'default_author_id'            => !empty($data['default_author_id']) ? absint($data['default_author_id']) : null,
				'default_categories'           => isset($data['default_categories']) ? sanitize_text_field($data['default_categories']) : null,
				'default_tags'                 => isset($data['default_tags']) ? sanitize_text_field($data['default_tags']) : null,
				'silo_enabled'                 => !empty($data['silo_enabled']) ? 1 : 0,
				'pillar_post_id'               => !empty($data['pillar_post_id']) ? absint($data['pillar_post_id']) : null,
				'pillar_template_id'           => !empty($data['pillar_template_id']) ? absint($data['pillar_template_id']) : null,
				'pillar_anchor_keywords'       => isset($data['pillar_anchor_keywords']) ? sanitize_textarea_field($data['pillar_anchor_keywords']) : null,
				'campaign_mode'                => isset($data['campaign_mode']) ? sanitize_key($data['campaign_mode']) : 'template',
				'is_active'                    => isset($data['is_active']) ? absint($data['is_active']) : 1,
				'is_archived'                  => isset($data['is_archived']) ? absint($data['is_archived']) : 0,
				'created_at'                   => $now,
				'updated_at'                   => $now,
			),
			array('%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%d')
		);

		if (!$result) {
			return false;
		}

		$campaign_id = (int) $this->wpdb->insert_id;
		$this->invalidate_cache_domain( 'campaign', array( 'campaign_id' => absint( $campaign_id ) ), 'campaign_created' );

		return $campaign_id;
	}

	/**
	 * Update a campaign parent row.
	 *
	 * @param int   $campaign_id Campaign ID.
	 * @param array $data Update data.
	 * @return bool|WP_Error
	 */
	public function update_campaign($campaign_id, $data) {
		$campaign_id = absint($campaign_id);
		if (!$campaign_id) {
			return $this->build_campaign_error('invalid_campaign_id', __('Invalid campaign ID.', 'ai-post-scheduler'));
		}

		$update_data = array();
		$format = array();

		if (isset($data['name'])) {
			$update_data['name'] = sanitize_text_field($data['name']);
			$format[] = '%s';
		}

		if (isset($data['content_goal'])) {
			$update_data['content_goal'] = sanitize_textarea_field($data['content_goal']);
			$format[] = '%s';
		}

		if (array_key_exists('prompt_directives', $data)) {
			$update_data['prompt_directives'] = wp_kses_post($data['prompt_directives']);
			$format[] = '%s';
		}

		if (array_key_exists('default_article_structure_id', $data)) {
			$update_data['default_article_structure_id'] = !empty($data['default_article_structure_id']) ? absint($data['default_article_structure_id']) : null;
			$format[] = '%d';
		}

		if (array_key_exists('default_post_status', $data)) {
			$update_data['default_post_status'] = !empty($data['default_post_status']) ? sanitize_key($data['default_post_status']) : null;
			$format[] = '%s';
		}

		if (array_key_exists('default_voice_id', $data)) {
			$update_data['default_voice_id'] = !empty($data['default_voice_id']) ? absint($data['default_voice_id']) : null;
			$format[] = '%d';
		}

		if (array_key_exists('default_author_id', $data)) {
			$update_data['default_author_id'] = !empty($data['default_author_id']) ? absint($data['default_author_id']) : null;
			$format[] = '%d';
		}

		if (array_key_exists('default_categories', $data)) {
			$update_data['default_categories'] = !empty($data['default_categories']) ? sanitize_text_field($data['default_categories']) : null;
			$format[] = '%s';
		}

		if (array_key_exists('default_tags', $data)) {
			$update_data['default_tags'] = !empty($data['default_tags']) ? sanitize_text_field($data['default_tags']) : null;
			$format[] = '%s';
		}

		if (array_key_exists('silo_enabled', $data)) {
			$update_data['silo_enabled'] = !empty($data['silo_enabled']) ? 1 : 0;
			$format[] = '%d';
		}

		if (array_key_exists('pillar_post_id', $data)) {
			$update_data['pillar_post_id'] = !empty($data['pillar_post_id']) ? absint($data['pillar_post_id']) : null;
			$format[] = '%d';
		}

		if (array_key_exists('pillar_template_id', $data)) {
			$update_data['pillar_template_id'] = !empty($data['pillar_template_id']) ? absint($data['pillar_template_id']) : null;
			$format[] = '%d';
		}

		if (array_key_exists('pillar_anchor_keywords', $data)) {
			$update_data['pillar_anchor_keywords'] = !empty($data['pillar_anchor_keywords']) ? sanitize_textarea_field($data['pillar_anchor_keywords']) : null;
			$format[] = '%s';
		}

		if (isset($data['campaign_mode'])) {
			$update_data['campaign_mode'] = sanitize_key($data['campaign_mode']);
			$format[] = '%s';
		}

		if (array_key_exists('is_active', $data)) {
			$update_data['is_active'] = $data['is_active'] ? 1 : 0;
			$format[] = '%d';
		}

		if (array_key_exists('is_archived', $data)) {
			$update_data['is_archived'] = $data['is_archived'] ? 1 : 0;
			$format[] = '%d';
		}

		if (empty($update_data)) {
			return true;
		}

		$update_data['updated_at'] = AIPS_DateTime::now()->timestamp();
		$format[] = '%d';

		$updated = $this->wpdb->update(
			$this->campaigns_table,
			$update_data,
			array('id' => $campaign_id),
			$format,
			array('%d')
		);

		if ($updated === false) {
			return $this->build_campaign_error('campaign_update_failed', __('Campaign could not be updated.', 'ai-post-scheduler'));
		}

		if ($updated !== false) {
			$this->invalidate_cache_domain( 'campaign', array( 'campaign_id' => absint( $campaign_id ) ), 'campaign_updated' );
			if (isset($update_data['is_active']) || isset($update_data['is_archived'])) {
				// Lists of due and planned runs leave out campaigns on hold.
				delete_transient('aips_pending_schedule_stats');
				$this->invalidate_cache_domain( 'schedule', array(), 'campaign_status_updated' );
			}
		}

		return true;
	}

	/**
	 * Assign the pillar post only while the campaign does not have one.
	 *
	 * A stored pillar that was deleted or trashed counts as unset, so the next
	 * pillar-template post replaces it.
	 *
	 * The predicate is in the UPDATE so two generations that both observed an
	 * empty pillar cannot overwrite each other. The first committed claim wins;
	 * a later claim matches zero rows and leaves the stored post in place.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @param int $post_id     Post ID to store as the pillar.
	 * @return bool True when this call claimed the pillar.
	 */
	public function claim_pillar_post_if_unset($campaign_id, $post_id) {
		$campaign_id = absint($campaign_id);
		$post_id = absint($post_id);
		if (!$campaign_id || !$post_id) {
			return false;
		}

		$updated = $this->wpdb->query($this->wpdb->prepare(
			"UPDATE {$this->campaigns_table}
			SET pillar_post_id = %d, updated_at = %d
			WHERE id = %d
			AND (
				pillar_post_id IS NULL
				OR pillar_post_id = 0
				OR NOT EXISTS (
					SELECT 1 FROM {$this->wpdb->posts} p
					WHERE p.ID = pillar_post_id AND p.post_status <> 'trash'
				)
			)",
			$post_id,
			AIPS_DateTime::now()->timestamp(),
			$campaign_id
		));

		if (false === $updated || (int) $updated < 1) {
			return false;
		}

		$this->invalidate_cache_domain('campaign', array('campaign_id' => $campaign_id), 'campaign_updated');

		return true;
	}

	/**
	 * Get linked templates by campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array
	 */
	public function get_templates_by_campaign($campaign_id) {
		$campaign_id = absint($campaign_id);
		if (!$campaign_id) {
			return array();
		}

		$sql = "
			SELECT t.*, ct.overrides AS campaign_overrides, ct.overrides, ct.sort_order, ct.created_at AS linked_at
			FROM {$this->templates_table} t
			INNER JOIN {$this->campaign_templates_table} ct ON ct.template_id = t.id
			WHERE ct.campaign_id = %d
			ORDER BY ct.sort_order ASC, t.id ASC
		";

		return $this->wpdb->get_results($this->wpdb->prepare($sql, $campaign_id));
	}

	/**
	 * Link a template to a campaign.
	 *
	 * @param int   $campaign_id Campaign ID.
	 * @param int   $template_id Template ID.
	 * @param array $overrides Optional per-template overrides.
	 * @param int   $sort_order Optional sort order.
	 * @return bool|WP_Error
	 */
	public function link_template($campaign_id, $template_id, $overrides = array(), $sort_order = 0) {
		$campaign_id = absint($campaign_id);
		$template_id = absint($template_id);

		if (!$campaign_id || !$template_id) {
			return $this->build_campaign_error('invalid_ids', __('Invalid campaign or template ID.', 'ai-post-scheduler'));
		}

		if ($this->is_template_linked($campaign_id, $template_id)) {
			return $this->build_campaign_error('already_linked', __('This template is already linked to the campaign.', 'ai-post-scheduler'));
		}

		$overrides_json = !empty($overrides) ? wp_json_encode($overrides) : null;
		$now = AIPS_DateTime::now()->timestamp();

		$result = $this->wpdb->insert(
			$this->campaign_templates_table,
			array(
				'campaign_id' => $campaign_id,
				'template_id' => $template_id,
				'overrides'   => $overrides_json,
				'sort_order'  => absint($sort_order),
				'created_at'  => $now,
			),
			array('%d', '%d', '%s', '%d', '%d')
		);

		if ($result === false) {
			return $this->build_campaign_error('link_failed', __('Failed to link template to campaign.', 'ai-post-scheduler'));
		}

		$this->invalidate_cache_domain('campaign', array('campaign_id' => $campaign_id), 'template_linked');
		return true;
	}

	/**
	 * Unlink a template from a campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @param int $template_id Template ID.
	 * @return bool|WP_Error
	 */
	public function unlink_template($campaign_id, $template_id) {
		$campaign_id = absint($campaign_id);
		$template_id = absint($template_id);

		if (!$campaign_id || !$template_id) {
			return $this->build_campaign_error('invalid_ids', __('Invalid campaign or template ID.', 'ai-post-scheduler'));
		}

		$deleted = $this->wpdb->delete(
			$this->campaign_templates_table,
			array(
				'campaign_id' => $campaign_id,
				'template_id' => $template_id,
			),
			array('%d', '%d')
		);

		if ($deleted === false) {
			return $this->build_campaign_error('unlink_failed', __('Failed to unlink template from campaign.', 'ai-post-scheduler'));
		}

		$this->invalidate_cache_domain('campaign', array('campaign_id' => $campaign_id), 'template_unlinked');
		return true;
	}

	/**
	 * Update per-template overrides for a campaign.
	 *
	 * @param int   $campaign_id Campaign ID.
	 * @param int   $template_id Template ID.
	 * @param array $overrides Overrides array.
	 * @return bool|WP_Error
	 */
	public function update_template_overrides($campaign_id, $template_id, $overrides = array()) {
		$campaign_id = absint($campaign_id);
		$template_id = absint($template_id);

		$overrides_json = !empty($overrides) ? wp_json_encode($overrides) : null;

		$updated = $this->wpdb->update(
			$this->campaign_templates_table,
			array('overrides' => $overrides_json),
			array('campaign_id' => $campaign_id, 'template_id' => $template_id),
			array('%s'),
			array('%d', '%d')
		);

		if ($updated === false) {
			return $this->build_campaign_error('update_overrides_failed', __('Failed to update template overrides.', 'ai-post-scheduler'));
		}

		// 0 rows changed means either the values were unchanged or the link doesn't exist.
		if (0 === $updated && !$this->is_template_linked($campaign_id, $template_id)) {
			return $this->build_campaign_error('template_not_linked', __('This template is not linked to the campaign.', 'ai-post-scheduler'));
		}

		$this->invalidate_cache_domain('campaign', array('campaign_id' => $campaign_id), 'overrides_updated');
		return true;
	}

	/**
	 * Check whether a template is linked to a campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @param int $template_id Template ID.
	 * @return bool
	 */
	public function is_template_linked($campaign_id, $template_id) {
		$campaign_id = absint($campaign_id);
		$template_id = absint($template_id);
		if (!$campaign_id || !$template_id) {
			return false;
		}

		$count = $this->wpdb->get_var($this->wpdb->prepare(
			"SELECT COUNT(*) FROM {$this->campaign_templates_table} WHERE campaign_id = %d AND template_id = %d",
			$campaign_id,
			$template_id
		));

		return (int) $count > 0;
	}

	/**
	 * Get the per-template overrides stored on a campaign link.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @param int $template_id Template ID.
	 * @return array
	 */
	public function get_template_overrides($campaign_id, $template_id) {
		$campaign_id = absint($campaign_id);
		$template_id = absint($template_id);
		if (!$campaign_id || !$template_id) {
			return array();
		}

		$json = $this->wpdb->get_var($this->wpdb->prepare(
			"SELECT overrides FROM {$this->campaign_templates_table} WHERE campaign_id = %d AND template_id = %d",
			$campaign_id,
			$template_id
		));
		$decoded = $json ? json_decode($json, true) : array();

		return is_array($decoded) ? $decoded : array();
	}
	/**
	 * Get campaign IDs linked to a template.
	 *
	 * @param int $template_id Template ID.
	 * @return int[]
	 */
	public function get_campaign_ids_by_template($template_id) {
		$template_id = absint($template_id);
		if (!$template_id) {
			return array();
		}

		$ids = $this->wpdb->get_col($this->wpdb->prepare(
			"SELECT campaign_id FROM {$this->campaign_templates_table} WHERE template_id = %d ORDER BY campaign_id ASC",
			$template_id
		));

		return array_map('absint', $ids ?: array());
	}

	/**
	 * Get campaign link rows for a template.
	 *
	 * @param int $template_id Template ID.
	 * @return object[] Array of campaign template link records.
	 */
	public function get_campaign_links_by_template($template_id) {
		$template_id = absint($template_id);
		if (!$template_id) {
			return array();
		}

		$results = $this->wpdb->get_results($this->wpdb->prepare(
			"SELECT campaign_id, template_id, overrides, sort_order FROM {$this->campaign_templates_table} WHERE template_id = %d",
			$template_id
		));

		return is_array($results) ? $results : array();
	}

	/**
	 * Get count of linked templates grouped by campaign ID.
	 *
	 * Pre-fetches counts in a single query to eliminate N+1 overhead in lists.
	 *
	 * @param int[] $campaign_ids List of campaign IDs.
	 * @return array<int, int> Map of campaign_id => template_count.
	 */
	public function get_template_counts_by_campaign_ids($campaign_ids) {
		$campaign_ids = array_filter(array_map('absint', (array) $campaign_ids));
		if (empty($campaign_ids)) {
			return array();
		}

		$in_placeholders = implode(',', array_fill(0, count($campaign_ids), '%d'));
		$sql = $this->wpdb->prepare(
			"SELECT campaign_id, COUNT(*) AS count
			FROM {$this->campaign_templates_table}
			WHERE campaign_id IN ({$in_placeholders})
			GROUP BY campaign_id",
			$campaign_ids
		);

		$rows = $this->wpdb->get_results($sql);
		$counts = array();
		if (!empty($rows)) {
			foreach ($rows as $row) {
				$counts[(int) $row->campaign_id] = (int) $row->count;
			}
		}

		return $counts;
	}

	/**
	 * Get mapping of template_id to array of campaign_ids.
	 *
	 * Uses persistent tier caching to avoid SHOW TABLES and repeated queries on Templates page.
	 *
	 * @return array<int, int[]> Map of template_id => array of campaign_ids.
	 */
	public function get_template_campaign_mappings() {
		return $this->cache_read(
			'campaigns.template_campaign_mappings',
			array(),
			function() {
				$rows = $this->wpdb->get_results(
					"SELECT campaign_id, template_id FROM {$this->campaign_templates_table}"
				);
				$map = array();
				if (!empty($rows)) {
					foreach ($rows as $row) {
						$map[(int) $row->template_id][] = (int) $row->campaign_id;
					}
				}
				return $map;
			}
		);
	}

	/**
	 * Get child schedules by campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array
	 */
	public function get_schedules_by_campaign($campaign_id) {
		return $this->wpdb->get_results($this->wpdb->prepare(
			"SELECT * FROM {$this->schedule_table} WHERE campaign_id = %d ORDER BY id ASC",
			absint($campaign_id)
		));
	}

	/**
	 * Create a campaign-owned template.
	 *
	 * @param int   $campaign_id Campaign ID.
	 * @param array $payload Wizard payload.
	 * @return int|WP_Error|false
	 */
	private function create_campaign_template($campaign_id, $payload) {
		$template_data = array(
			'name'                 => $payload['campaign_name'],
			'prompt_template'      => $this->resolve_prompt_template($payload),
			'title_prompt'         => $payload['title_prompt'],
			'voice_id'             => $payload['voice_id'],
			'post_quantity'        => 1,
			'post_status'          => $payload['post_status'],
			'post_type'            => $payload['post_type'],
			'post_category'        => $payload['post_category'],
			'post_tags'            => $payload['post_tags'],
			'post_author'          => $payload['post_author'],
			'is_active'            => 1,
		);

		if ('existing' === $payload['template_mode']) {
			$existing_template = $this->template_repository->get_by_id($payload['template_id']);
			if ($existing_template) {
				$template_data = array_merge(get_object_vars($existing_template), $template_data);
				unset($template_data['id'], $template_data['created_at'], $template_data['updated_at']);
			}
		}

		return $this->template_repository->create($template_data);
	}

	/**
	 * Post settings chosen in the wizard, as campaign template overrides.
	 *
	 * AIPS_Campaign_Context applies these keys when the campaign generates from
	 * a template it links rather than owns. Empty values are left out so the
	 * template's own setting applies.
	 *
	 * @param array $payload Wizard payload.
	 * @return array
	 */
	private function wizard_post_overrides($payload) {
		$overrides = array();
		foreach (array('post_status', 'post_type', 'post_category', 'post_tags', 'post_author', 'voice_id') as $key) {
			if (!empty($payload[$key])) {
				$overrides[$key] = $payload[$key];
			}
		}

		return $overrides;
	}

	/**
	 * Build a user-safe campaign mutation error.
	 *
	 * @param string $code Error code.
	 * @param string $message Display message.
	 * @return WP_Error
	 */
	private function build_campaign_error($code, $message) {
		$error = new WP_Error($code, $message);

		if (!empty($this->wpdb->last_error)) {
			$error->add_data(array('db_error' => $this->wpdb->last_error));
		}

		return $error;
	}

	/**
	 * Roll back transaction when active and return error.
	 *
	 * @param bool     $started_transaction Whether transaction started here.
	 * @param WP_Error $error Error to return.
	 * @return WP_Error
	 */
	private function rollback_with_error($started_transaction, WP_Error $error) {
		if ($started_transaction) {
			$this->wpdb->query('ROLLBACK');
		}

		return $error;
	}

	/**
	 * Resolve prompt template content from wizard state.
	 *
	 * @param array $payload Wizard payload.
	 * @return string
	 */
	private function resolve_prompt_template($payload) {
		if ('existing' === $payload['template_mode']) {
			$template = $this->template_repository->get_by_id($payload['template_id']);
			if ($template && !empty($payload['prompt_template'])) {
				return $payload['prompt_template'];
			}

			return $template ? $template->prompt_template : '';
		}

		return $payload['prompt_template'];
	}

	/**
	 * Start a DB transaction when supported.
	 *
	 * @return bool
	 */
	private function start_transaction() {
		return $this->wpdb->query('START TRANSACTION') !== false;
	}

	/**
	 * Normalize aggregate fields on a fetched campaign row.
	 *
	 * @param object $row Campaign row.
	 * @return void
	 */
	private function normalize_campaign_row($row) {
		$row->generated_posts_count = isset($row->generated_posts_count) ? (int) $row->generated_posts_count : 0;
		$row->total_history_count = isset($row->total_history_count) ? (int) $row->total_history_count : 0;
		$row->linked_template_count = isset($row->linked_template_count) ? (int) $row->linked_template_count : 0;
		$row->linked_schedule_count = isset($row->linked_schedule_count) ? (int) $row->linked_schedule_count : 0;
		$row->active_schedule_count = isset($row->active_schedule_count) ? (int) $row->active_schedule_count : 0;
		$row->primary_template_id = !empty($row->primary_template_id) ? (int) $row->primary_template_id : null;
		$row->primary_schedule_id = !empty($row->primary_schedule_id) ? (int) $row->primary_schedule_id : null;
		$row->silo_enabled = !empty($row->silo_enabled) ? 1 : 0;
		$row->pillar_post_id = !empty($row->pillar_post_id) ? (int) $row->pillar_post_id : null;
		$row->pillar_template_id = !empty($row->pillar_template_id) ? (int) $row->pillar_template_id : null;
		$row->pillar_anchor_keywords = isset($row->pillar_anchor_keywords) ? (string) $row->pillar_anchor_keywords : '';
		$row->can_delete = 0 === $row->generated_posts_count;
	}

	/**
	 * Build the aggregate campaign query.
	 *
	 * When $single_campaign_id > 0, subqueries are filtered directly by campaign_id
	 * to prevent full table scans on history, schedule, and template link tables.
	 *
	 * @param string $where_sql           WHERE clause for the outer query.
	 * @param string $order_sql           ORDER clause for the outer query.
	 * @param int    $single_campaign_id  Optional single campaign ID to push into subqueries.
	 * @return string
	 */
	private function build_campaign_metrics_query($where_sql = '', $order_sql = '', $single_campaign_id = 0) {
		$single_campaign_id = absint($single_campaign_id);

		$t_where = $single_campaign_id > 0 ? "WHERE campaign_id = {$single_campaign_id}" : '';
		$s_where = $single_campaign_id > 0 ? "WHERE campaign_id = {$single_campaign_id}" : 'WHERE campaign_id IS NOT NULL';
		// Probe per existing campaign (campaign_cover index) instead of scanning every
		// history row that has any campaign_id.
		$h_where = $single_campaign_id > 0 ? "WHERE campaign_id = {$single_campaign_id}" : "WHERE campaign_id IN (SELECT id FROM {$this->campaigns_table})";

		return "
			SELECT
				c.*,
				COALESCE(t.linked_template_count, 0) AS linked_template_count,
				COALESCE(s.linked_schedule_count, 0) AS linked_schedule_count,
				COALESCE(h.generated_posts_count, 0) AS generated_posts_count,
				COALESCE(h.total_history_count, 0) AS total_history_count,
				s.last_run AS last_run,
				CASE WHEN c.is_active = 1 AND c.is_archived = 0 THEN s.next_run END AS next_run,
				COALESCE(s.active_schedule_count, 0) AS active_schedule_count,
				t.primary_template_id AS primary_template_id,
				s.primary_schedule_id AS primary_schedule_id
			FROM {$this->campaigns_table} c
			LEFT JOIN (
				SELECT campaign_id, COUNT(*) AS linked_template_count, MIN(template_id) AS primary_template_id
				FROM {$this->campaign_templates_table}
				{$t_where}
				GROUP BY campaign_id
			) t ON t.campaign_id = c.id
			LEFT JOIN (
				SELECT
					campaign_id,
					COUNT(*) AS linked_schedule_count,
					SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active_schedule_count,
					MAX(last_run) AS last_run,
					MIN(CASE WHEN is_active = 1 AND next_run > 0 THEN next_run END) AS next_run,
					MIN(id) AS primary_schedule_id
				FROM {$this->schedule_table}
				{$s_where}
				GROUP BY campaign_id
			) s ON s.campaign_id = c.id
			LEFT JOIN (
				SELECT
					campaign_id,
					SUM(CASE WHEN record_kind = 'generation' AND (post_id IS NOT NULL OR status IN ('completed', 'partial')) THEN 1 ELSE 0 END) AS generated_posts_count,
					COUNT(*) AS total_history_count
				FROM {$this->history_table}
				{$h_where}
				GROUP BY campaign_id
			) h ON h.campaign_id = c.id
			{$where_sql}
			{$order_sql}
		";
	}

	/**
	 * Return the repository cache group for campaign reads.
	 *
	 * @return string
	 */
	protected function repository_cache_group(): string {
		return 'aips_campaigns';
	}

	/**
	 * Return the explicit repository cache policies for campaign reads.
	 *
	 * @return array
	 */
	protected function repository_cache_policies(): array {
		return array(
			'campaigns.get_campaign_by_id' => array(
				'tier'        => 'long',
				'tags'        => array( 'campaigns', 'campaign:{campaign_id}' ),
				'cache_null'  => false,
				'description' => 'Cache single campaign reads by ID including metrics aggregates.',
			),
			'campaigns.template_campaign_mappings' => array(
				'tier'        => 'long',
				'tags'        => array( 'campaigns' ),
				'cache_null'  => false,
				'description' => 'Cache template-to-campaign mappings for template lists.',
			),
		);
	}
}

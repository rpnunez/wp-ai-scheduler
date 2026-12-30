<?php
/**
 * Campaign schedule plan.
 *
 * Works out which campaign templates a campaign-driven schedule run generates
 * from: one template per run for `campaign_rotate`, every active template for
 * `campaign_all`. The plan is a plain array so it can be stored in a schedule's
 * run_state and read back by the background batch slices of the same run.
 *
 * @package AI_Post_Scheduler
 * @since   3.11.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Campaign_Schedule_Plan
 */
class AIPS_Campaign_Schedule_Plan {

	/**
	 * Rotation pattern: each run uses the next campaign template in sort order.
	 */
	const ROTATE = 'campaign_rotate';

	/**
	 * Rotation pattern: each run generates the schedule quantity for every campaign template.
	 */
	const ALL = 'campaign_all';

	/**
	 * Plan mode: one run of the schedule's own template split over several post types.
	 */
	const POST_TYPES = 'post_type_rules';

	/**
	 * @var AIPS_Campaigns_Repository
	 */
	private $campaigns;

	/**
	 * @param AIPS_Campaigns_Repository|null $campaigns Campaigns repository.
	 */
	public function __construct($campaigns = null) {
		$this->campaigns = $campaigns ? $campaigns : AIPS_Campaigns_Repository::instance();
	}

	/**
	 * Whether a rotation pattern runs campaign templates instead of the schedule's own template.
	 *
	 * @param string|null $pattern Rotation pattern.
	 * @return bool
	 */
	public static function is_campaign_pattern($pattern) {
		return in_array((string) $pattern, array(self::ROTATE, self::ALL), true);
	}

	/**
	 * Whether a schedule generates from its campaign's templates instead of its own.
	 *
	 * @param object $schedule Schedule row.
	 * @return bool
	 */
	public static function runs_campaign_templates($schedule) {
		return !empty($schedule->campaign_id) && self::is_campaign_pattern($schedule->rotation_pattern ?? '');
	}

	/**
	 * Stand-in for the own template of a campaign-driven schedule when that was deleted.
	 *
	 * @param object $schedule Schedule row.
	 * @return object
	 */
	public static function placeholder_template($schedule) {
		return (object) array(
			'id'            => (int) $schedule->template_id,
			'name'          => !empty($schedule->title) ? (string) $schedule->title : __('Campaign schedule', 'ai-post-scheduler'),
			'post_quantity' => 1,
		);
	}

	/**
	 * Build the plan for one run of a schedule.
	 *
	 * @param object $schedule      Schedule row (raw or merged with its template).
	 * @param int    $post_quantity Posts per template for this run.
	 * @param int|null $quantity_override Exact number of posts asked for by a manual run.
	 * @return array|null|WP_Error Plan array, null when the schedule is not campaign-driven,
	 *                             or WP_Error when the campaign has no active templates.
	 */
	public function build($schedule, $post_quantity, $quantity_override = null) {
		$pattern     = isset($schedule->rotation_pattern) ? (string) $schedule->rotation_pattern : '';
		$campaign_id = !empty($schedule->campaign_id) ? absint($schedule->campaign_id) : 0;

		if (!$campaign_id) {
			return null;
		}
		if (!self::is_campaign_pattern($pattern)) {
			return $this->build_post_type_plan($schedule, $campaign_id, (int) $quantity_override);
		}

		$template_ids = array();
		foreach ($this->get_active_template_rows($campaign_id) as $row) {
			$template_ids[] = (int) $row->id;
		}

		if (empty($template_ids)) {
			return new WP_Error(
				'no_campaign_templates',
				__('This schedule runs its campaign\'s templates, but the campaign has no active templates linked.', 'ai-post-scheduler'),
				array('campaign_id' => $campaign_id)
			);
		}

		$post_quantity = max(1, (int) $post_quantity);

		if (self::ROTATE === $pattern) {
			$cursor = isset($schedule->campaign_template_cursor) ? absint($schedule->campaign_template_cursor) : 0;
			$index  = $cursor % count($template_ids);

			return array(
				'mode'         => self::ROTATE,
				'campaign_id'  => $campaign_id,
				'template_ids' => array($template_ids[$index]),
				'per_template' => $post_quantity,
				'total'        => $post_quantity,
				'next_cursor'  => ($index + 1) % count($template_ids),
			);
		}

		return array(
			'mode'         => self::ALL,
			'campaign_id'  => $campaign_id,
			'template_ids' => $template_ids,
			'per_template' => $post_quantity,
			'total'        => $post_quantity * count($template_ids),
			'next_cursor'  => null,
		);
	}

	/**
	 * Build the plan for a schedule with post type rules.
	 *
	 * @param object $schedule          Schedule row.
	 * @param int    $campaign_id       Campaign ID.
	 * @param int    $quantity_override Exact number of posts to generate, or 0 for one full cycle.
	 * @return array|null Null when the schedule has no usable rules.
	 */
	private function build_post_type_plan($schedule, $campaign_id, $quantity_override) {
		$decoded     = !empty($schedule->post_type_rules) ? json_decode((string) $schedule->post_type_rules, true) : null;
		$template_id = !empty($schedule->template_id) ? absint($schedule->template_id) : 0;
		$rules       = array();

		foreach (is_array($decoded) ? $decoded : array() as $rule) {
			if (is_array($rule) && !empty($rule['post_type']) && post_type_exists($rule['post_type'])) {
				$rules[] = array(
					'post_type'       => sanitize_key($rule['post_type']),
					'quantity'        => max(1, isset($rule['quantity']) ? (int) $rule['quantity'] : 1),
					'prompt_override' => isset($rule['prompt_override']) ? (string) $rule['prompt_override'] : '',
				);
			}
		}

		if (!$rules || !$template_id) {
			return null;
		}

		$linked = array_map('intval', wp_list_pluck($this->get_active_template_rows($campaign_id), 'id'));
		if (!in_array($template_id, $linked, true)) {
			return null;
		}

		$total = $quantity_override > 0 ? $quantity_override : array_sum(wp_list_pluck($rules, 'quantity'));

		return array(
			'mode'         => self::POST_TYPES,
			'campaign_id'  => $campaign_id,
			'template_ids' => array($template_id),
			'per_template' => $total,
			'total'        => $total,
			'next_cursor'  => null,
			'rules'        => $rules,
		);
	}

	/**
	 * Post type rule that applies to a zero-based index of the run.
	 *
	 * @param array $plan  Plan array.
	 * @param int   $index Zero-based post index.
	 * @return int|null Index into the plan's rules, or null when it has none.
	 */
	private static function rule_position(array $plan, $index) {
		if (empty($plan['rules']) || !is_array($plan['rules'])) {
			return null;
		}

		$offset = max(0, (int) $index) % array_sum(array_column($plan['rules'], 'quantity'));
		foreach ($plan['rules'] as $position => $rule) {
			$offset -= (int) $rule['quantity'];
			if ($offset < 0) {
				return $position;
			}
		}

		return null;
	}

	/**
	 * Key of the generation context shared by posts with the same template and rule.
	 *
	 * @param array $plan  Plan array.
	 * @param int   $index Zero-based post index.
	 * @return string
	 */
	public static function context_key_for_index(array $plan, $index) {
		return self::template_id_for_index($plan, $index) . ':' . self::rule_position($plan, $index);
	}

	/**
	 * Template row for a post, with its post type rule applied.
	 *
	 * @param array  $plan  Plan array.
	 * @param object $row   Campaign template row.
	 * @param int    $index Zero-based post index.
	 * @return object
	 */
	public static function row_for_index(array $plan, $row, $index) {
		$position = self::rule_position($plan, $index);
		if (null === $position) {
			return $row;
		}

		$rule      = $plan['rules'][$position];
		$row       = clone $row;
		$overrides = !empty($row->campaign_overrides) ? json_decode((string) $row->campaign_overrides, true) : array();
		$overrides = is_array($overrides) ? $overrides : array();

		// The campaign context applies these, so the rule also beats a linked template's override.
		$overrides['post_type']  = $rule['post_type'];
		$row->campaign_overrides = wp_json_encode($overrides);
		$row->post_type          = $rule['post_type'];
		if ('' !== $rule['prompt_override']) {
			$row->prompt_template = $rule['prompt_override'];
		}

		return $row;
	}

	/**
	 * Validate a plan read back from a schedule's run_state.
	 *
	 * @param mixed $plan Stored plan.
	 * @return array|null The plan, or null when it is missing or malformed.
	 */
	public static function from_run_state($plan) {
		if (!is_array($plan) || empty($plan['template_ids']) || !is_array($plan['template_ids']) || empty($plan['campaign_id'])) {
			return null;
		}

		$plan['template_ids'] = array_values(array_filter(array_map('absint', $plan['template_ids'])));
		$plan['campaign_id']  = absint($plan['campaign_id']);
		$plan['per_template'] = max(1, isset($plan['per_template']) ? (int) $plan['per_template'] : 1);

		return empty($plan['template_ids']) ? null : $plan;
	}

	/**
	 * Template that generates the post at a zero-based index of the run.
	 *
	 * Posts are grouped by template: indexes 0..per_template-1 use the first
	 * template, the next block the second, and so on.
	 *
	 * @param array $plan  Plan array.
	 * @param int   $index Zero-based post index within the whole run.
	 * @return int Template ID.
	 */
	public static function template_id_for_index(array $plan, $index) {
		$ids      = $plan['template_ids'];
		$position = intdiv(max(0, (int) $index), max(1, (int) $plan['per_template']));

		return (int) $ids[min(count($ids) - 1, $position)];
	}

	/**
	 * Load the campaign template rows a plan refers to, keyed by template ID.
	 *
	 * Rows carry the link's `campaign_overrides`. A template that was unlinked or
	 * paused since the plan was made is left out.
	 *
	 * @param array $plan Plan array.
	 * @return array<int, object>
	 */
	public function load_template_rows(array $plan) {
		$wanted = array_flip($plan['template_ids']);
		$rows   = array();

		foreach ($this->get_active_template_rows($plan['campaign_id']) as $row) {
			if (isset($wanted[(int) $row->id])) {
				$rows[(int) $row->id] = $row;
			}
		}

		return $rows;
	}

	/**
	 * Active templates linked to a campaign, in the campaign's sort order.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return object[]
	 */
	private function get_active_template_rows($campaign_id) {
		$rows = $this->campaigns->get_templates_by_campaign($campaign_id);
		if (empty($rows)) {
			return array();
		}

		return array_values(array_filter($rows, function($row) {
			return !isset($row->is_active) || (int) $row->is_active === 1;
		}));
	}
}

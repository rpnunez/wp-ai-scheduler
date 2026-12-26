<?php
/**
 * History Retry Service
 *
 * Retries the generation behind a History row. A row that points at an
 * incomplete or partial post is repaired in place, so no duplicate post is
 * made. Otherwise the original generation context is rebuilt (template,
 * schedule or author-topic runs) and generated again, falling back to the
 * row's template.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_History_Retry_Service
 */
class AIPS_History_Retry_Service {

	/** @var AIPS_Partial_Generation_Repair_Service|null */
	private $repair_service;

	/** @var AIPS_Component_Regeneration_Service|null */
	private $regen_service;

	/** @var AIPS_Generator|null */
	private $generator;

	/** @var AIPS_Templates|null */
	private $templates;

	/**
	 * Collaborators are created on first use when not given, because a retry
	 * needs only one of the two paths.
	 *
	 * @param AIPS_Partial_Generation_Repair_Service|null $repair_service Repairs partial posts in place.
	 * @param AIPS_Component_Regeneration_Service|null    $regen_service  Rebuilds a row's generation context.
	 * @param AIPS_Generator|null                         $generator      Generates the post again.
	 * @param AIPS_Templates|null                         $templates      Loads the row's template for the fallback.
	 */
	public function __construct($repair_service = null, $regen_service = null, $generator = null, $templates = null) {
		$this->repair_service = $repair_service;
		$this->regen_service  = $regen_service;
		$this->generator      = $generator;
		$this->templates      = $templates;
	}

	/**
	 * Retry the generation behind a History row.
	 *
	 * On success the array holds `message` and `post_id`, plus `repaired`
	 * (component list) when the post was repaired in place. On failure the
	 * WP_Error's data, when it is an array, holds extra response fields
	 * (`status`, `repaired`, `errors` for an incomplete repair).
	 *
	 * @param object $history_item History row from AIPS_History_Repository::get_by_id().
	 * @return array|WP_Error
	 */
	public function retry($history_item) {
		if ($this->should_repair_in_place($history_item)) {
			return $this->repair_in_place(absint($history_item->post_id));
		}

		return $this->regenerate($history_item);
	}

	/**
	 * Whether the row points at an existing incomplete or partial post.
	 *
	 * @param object $history_item History row.
	 * @return bool
	 */
	private function should_repair_in_place($history_item): bool {
		if (empty($history_item->post_id)) {
			return false;
		}

		$post_id = absint($history_item->post_id);
		if ($post_id <= 0 || !get_post($post_id)) {
			return false;
		}

		$is_incomplete = ('true' === (string) get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));

		return $is_incomplete || 'partial' === (string) $history_item->status;
	}

	/**
	 * Repair a partial post in place.
	 *
	 * @param int $post_id Partial post ID.
	 * @return array|WP_Error
	 */
	private function repair_in_place(int $post_id) {
		$repair_result = $this->repair_service()->repair($post_id, true);
		if (is_wp_error($repair_result)) {
			return $repair_result;
		}

		if (!is_array($repair_result) || AIPS_Partial_Generation_Repair_Service::STATE_COMPLETE !== ($repair_result['status'] ?? '')) {
			$error_list = isset($repair_result['errors']) && is_array($repair_result['errors']) ? array_values($repair_result['errors']) : array();
			$message    = !empty($error_list) ? implode('; ', $error_list) : __('Partial post repair did not complete; some components remain invalid.', 'ai-post-scheduler');

			return new WP_Error('aips_repair_incomplete', $message, array(
				'status'   => isset($repair_result['status']) ? $repair_result['status'] : '',
				'repaired' => isset($repair_result['repaired']) ? $repair_result['repaired'] : array(),
				'errors'   => isset($repair_result['errors']) ? $repair_result['errors'] : array(),
			));
		}

		return array(
			'message'  => __('Partial post repaired successfully!', 'ai-post-scheduler'),
			'post_id'  => $post_id,
			'repaired' => isset($repair_result['repaired']) ? $repair_result['repaired'] : array(),
		);
	}

	/**
	 * Generate the post again from the row's rebuilt context or its template.
	 *
	 * @param object $history_item History row.
	 * @return array|WP_Error
	 */
	private function regenerate($history_item) {
		$slot_key = $this->find_schedule_slot((int) $history_item->id);
		if ('' === $slot_key) {
			return $this->generate_again($history_item);
		}

		// The post belongs to a scheduled run. Hold that run's missed slot while
		// generating, so catch-up does not write the same post.
		list($schedule_id, $slot_time) = array_map('absint', explode(':', $slot_key));
		$in_use = new WP_Error('schedule_slot_in_use', __('This scheduled post already exists, or it is being generated now.', 'ai-post-scheduler'));
		if ((new AIPS_Post_Manager())->has_post_for_slot($slot_key)) {
			return $in_use;
		}

		$missed_runs = new AIPS_Schedule_Missed_Runs_Repository();
		$row         = $missed_runs->get_by_schedule_and_slot($schedule_id, $slot_time);
		$claimed     = $row && $missed_runs->claim_slot((int) $row->id);
		if ($row && !$claimed && in_array($row->status, array('pending', 'running'), true)) {
			return $in_use;
		}

		$result = null;
		try {
			$result = $this->generate_again($history_item, array(
				'schedule_id'   => $schedule_id,
				'slot_time'     => $slot_time,
				'schedule_slot' => $slot_key,
			));
		} finally {
			if ($claimed && (null === $result || is_wp_error($result))) {
				$missed_runs->defer_slot((int) $row->id, (int) $row->next_attempt_at);
			}
		}

		if (!is_wp_error($result) && $row && 'done' !== $row->status && $missed_runs->add_post($row, (int) $result['post_id'])) {
			$this->advance_campaign_rotation($schedule_id, (int) $history_item->template_id);
		}

		return $result;
	}

	/**
	 * Find the schedule slot a History row was generated for.
	 *
	 * @param int $history_id History row ID.
	 * @return string "<schedule_id>:<slot_time>:<index>", or '' when it was not a scheduled post.
	 */
	private function find_schedule_slot(int $history_id): string {
		foreach ((new AIPS_History_Repository())->get_logs_by_history_id($history_id) as $log) {
			$details = json_decode((string) $log->details, true);
			$slot    = $details['input']['schedule_slot'] ?? '';
			if (is_string($slot) && preg_match('/^[1-9]\d*:[1-9]\d*:\d+$/', $slot)) {
				return $slot;
			}
		}

		return '';
	}

	/**
	 * Move a rotating campaign schedule past the template a retried run used.
	 *
	 * @param int $schedule_id Schedule ID.
	 * @param int $template_id Template the retried post was generated from.
	 * @return void
	 */
	private function advance_campaign_rotation(int $schedule_id, int $template_id) {
		$schedules = new AIPS_Schedule_Repository();
		$schedule  = $schedules->get_by_id($schedule_id);
		$plan      = $schedule ? (new AIPS_Campaign_Schedule_Plan())->build($schedule, 1) : null;

		if (is_array($plan) && isset($plan['next_cursor']) && array($template_id) === $plan['template_ids']) {
			$schedules->update($schedule_id, array('campaign_template_cursor' => (int) $plan['next_cursor']));
		}
	}

	/**
	 * Generate from the row's rebuilt context, or from its template.
	 *
	 * @param object $history_item History row.
	 * @param array  $trigger      Extra trigger context, such as the schedule slot.
	 * @return array|WP_Error
	 */
	private function generate_again($history_item, array $trigger = array()) {
		$history_id = (int) $history_item->id;
		$trigger   += array(
			'detail'           => sprintf(__('Retry of History #%d', 'ai-post-scheduler'), $history_id),
			'retry_history_id' => $history_id,
		);

		// Rebuild the real generation context (supports both template/schedule and author-topic rows).
		$rebuilt = $this->regen_service()->get_generation_context($history_id);
		if (!is_wp_error($rebuilt) && !empty($trigger['schedule_slot']) && ($rebuilt['generation_context'] ?? null) instanceof AIPS_Generation_Context) {
			$rebuilt['generation_context'] = $this->build_slot_context($history_item, $trigger['schedule_slot'], $rebuilt['generation_context']);
		}

		if (!is_wp_error($rebuilt) && !empty($rebuilt['generation_context']) && $rebuilt['generation_context'] instanceof AIPS_Generation_Context) {
			if (method_exists($rebuilt['generation_context'], 'set_trigger_context')) {
				$context = $rebuilt['generation_context'];
				$current = method_exists($context, 'get_trigger_context') ? (array) $context->get_trigger_context() : array();
				$context->set_trigger_context(array_merge($current, $trigger));
			}
			$result = $this->generate_from_context($rebuilt['generation_context'], $history_item);
		} elseif (!empty($history_item->template_id)) {
			$template = $this->templates()->get($history_item->template_id);
			if (!$template) {
				return new WP_Error('aips_template_missing', __('Template no longer exists.', 'ai-post-scheduler'));
			}
			$result = $this->generator()->generate_post($template, null, null, array(
				'creation_method' => 'retry',
				'trigger_context' => $trigger,
			));
		} else {
			return new WP_Error('aips_retry_no_context', __('History item has no recoverable template or author topic context.', 'ai-post-scheduler'));
		}

		if (is_wp_error($result)) {
			return $result;
		}

		return array(
			'message' => __('Post regenerated successfully!', 'ai-post-scheduler'),
			'post_id' => $result,
		);
	}

	/**
	 * Context of a scheduled post, with its schedule's settings and post type rule.
	 *
	 * @param object                  $history_item History row.
	 * @param string                  $slot_key     "<schedule_id>:<slot_time>:<index>".
	 * @param AIPS_Generation_Context $rebuilt      Context rebuilt from the History row alone.
	 * @return AIPS_Generation_Context The rebuilt context when the schedule or template is gone.
	 */
	private function build_slot_context($history_item, string $slot_key, $rebuilt) {
		list($schedule_id, , $index) = array_map('absint', explode(':', $slot_key));

		$template_id = absint($history_item->template_id ?? 0);
		$schedule    = (new AIPS_Schedule_Repository())->get_by_id($schedule_id);
		$row         = $template_id ? (new AIPS_Template_Repository())->get_by_id($template_id) : null;
		if (!$schedule || !$row) {
			return $rebuilt;
		}

		$quantity = max(1, (int) ($row->post_quantity ?? 1));
		$planner  = new AIPS_Campaign_Schedule_Plan();
		$plan     = $planner->build($schedule, $quantity);
		if (is_array($plan)) {
			// The rotation may have moved on since; the row names the template the run used.
			$plan['template_ids'] = array($template_id);
			$quantity             = (int) $plan['per_template'];
			$rows                 = $planner->load_template_rows($plan);
			$row                  = AIPS_Campaign_Schedule_Plan::row_for_index($plan, $rows[$template_id] ?? $row, $index);
		}

		return AIPS_Generation_Context_Factory::create_for_schedule(
			$schedule,
			$row,
			$template_id,
			$quantity,
			new AIPS_Template_Type_Selector(),
			null,
			(string) $rebuilt->get_topic()
		);
	}

	/**
	 * Generate from a rebuilt context, keeping an author topic's records in step.
	 *
	 * An author topic is claimed first and marked as generated afterwards.
	 * Otherwise the author's next scheduled run writes the same topic again.
	 *
	 * @param AIPS_Generation_Context $context      Rebuilt context.
	 * @param object                  $history_item History row.
	 * @return int|WP_Error New post ID, or an error.
	 */
	private function generate_from_context($context, $history_item) {
		$topic_id  = absint($history_item->topic_id ?? 0);
		$author_id = absint($history_item->author_id ?? 0);

		if (!empty($history_item->template_id) || !$topic_id || !$author_id) {
			return $this->generator()->generate_post($context);
		}

		$topics  = new AIPS_Author_Topics_Repository();
		$claimed = $topics->claim_topic_for_generation($topic_id);
		if (!$claimed) {
			$topic = $topics->get_by_id($topic_id);
			// Scheduled runs never pick up a topic that is not approved, so it needs no claim.
			if ($topic && 'approved' === $topic->status) {
				return new WP_Error('topic_already_claimed', __('This topic already has a post, or one is being generated now.', 'ai-post-scheduler'));
			}
		}

		$result = null;
		try {
			$result = $this->generator()->generate_post($context);
		} finally {
			if ($claimed && (null === $result || is_wp_error($result))) {
				$topics->release_topic_claim($topic_id);
			}
		}

		if (!is_wp_error($result)) {
			(new AIPS_Author_Topic_Logs_Repository())->log_post_generation($topic_id, $result, wp_json_encode(array('author_id' => $author_id)));
			$topics->invalidate_topic_cache($topic_id, $author_id);
		}

		return $result;
	}

	/**
	 * @return AIPS_Partial_Generation_Repair_Service
	 */
	private function repair_service() {
		if (null === $this->repair_service) {
			$this->repair_service = new AIPS_Partial_Generation_Repair_Service();
		}
		return $this->repair_service;
	}

	/**
	 * @return AIPS_Component_Regeneration_Service
	 */
	private function regen_service() {
		if (null === $this->regen_service) {
			$this->regen_service = new AIPS_Component_Regeneration_Service();
		}
		return $this->regen_service;
	}

	/**
	 * @return AIPS_Generator
	 */
	private function generator() {
		if (null === $this->generator) {
			$this->generator = new AIPS_Generator();
		}
		return $this->generator;
	}

	/**
	 * @return AIPS_Templates
	 */
	private function templates() {
		if (null === $this->templates) {
			$this->templates = new AIPS_Templates();
		}
		return $this->templates;
	}
}

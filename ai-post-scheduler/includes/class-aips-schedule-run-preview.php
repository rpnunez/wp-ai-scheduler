<?php
/**
 * Schedule run preview.
 *
 * Describes what a manual "Run Now" of a schedule will generate and how each
 * run mode changes the schedule. Read-only: it never runs or updates anything.
 *
 * @package AI_Post_Scheduler
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Schedule_Run_Preview
 */
class AIPS_Schedule_Run_Preview {

	/**
	 * @var AIPS_Schedule_Repository
	 */
	private $schedules;

	/**
	 * @var AIPS_Template_Repository
	 */
	private $templates;

	/**
	 * @var AIPS_Authors_Repository
	 */
	private $authors;

	/**
	 * @var AIPS_Campaigns_Repository
	 */
	private $campaigns;

	/**
	 * @var AIPS_Interval_Calculator
	 */
	private $intervals;

	/**
	 * Initialise the repositories the preview reads from.
	 *
	 * @param AIPS_Schedule_Repository|null  $schedules Optional schedule repository.
	 * @param AIPS_Template_Repository|null  $templates Optional template repository.
	 * @param AIPS_Authors_Repository|null   $authors   Optional authors repository.
	 * @param AIPS_Campaigns_Repository|null $campaigns Optional campaigns repository.
	 * @param AIPS_Interval_Calculator|null  $intervals Optional interval calculator.
	 */
	public function __construct(
		$schedules = null,
		$templates = null,
		$authors = null,
		$campaigns = null,
		$intervals = null
	) {
		$this->schedules = $schedules ?: new AIPS_Schedule_Repository();
		$this->templates = $templates ?: new AIPS_Template_Repository();
		$this->authors   = $authors ?: new AIPS_Authors_Repository();
		$this->campaigns = $campaigns ?: AIPS_Campaigns_Repository::instance();
		$this->intervals = $intervals ?: new AIPS_Interval_Calculator();
	}

	/**
	 * Build the preview for one schedule row.
	 *
	 * @param array $row    Normalised row from AIPS_Unified_Schedule_Service.
	 * @param array $health Health panel data for the same row.
	 * @return array{frequency: string, next_run: string, last_run: string, notices: string[], source_label: string, sources: array, modes: array{advance: string, independent: string}}
	 */
	public function build(array $row, array $health) {
		$is_template = AIPS_Unified_Schedule_Service::TYPE_TEMPLATE === $row['type'];
		$source      = $is_template
			? $this->describe_template_source((int) $row['id'])
			: $this->describe_persona_source($row);

		return array(
			'frequency'    => $this->frequency_label($row),
			'next_run'     => empty($row['is_active']) || !empty($row['campaign_on_hold'])
				? __('Paused', 'ai-post-scheduler')
				: $this->format_time($row['next_run'] ?? 0, __('Not scheduled', 'ai-post-scheduler')),
			'last_run'     => $this->format_time($row['last_run'] ?? 0, __('Never', 'ai-post-scheduler')),
			'notices'      => array_merge($this->build_notices($row, $health), $source['notices']),
			'source_label' => $source['label'],
			'sources'      => $source['sources'],
			'modes'        => $is_template ? $this->template_modes($row) : $this->persona_modes($row),
		);
	}

	/**
	 * Warnings about the schedule's current state.
	 *
	 * @param array $row    Normalised schedule row.
	 * @param array $health Health panel data.
	 * @return string[]
	 */
	private function build_notices(array $row, array $health) {
		$notices = array();

		if (empty($row['is_active'])) {
			$notices[] = __('This schedule is paused. Running it now won\'t turn it back on.', 'ai-post-scheduler');
		} elseif (AIPS_Unified_Schedule_Service::TYPE_BLUEPRINT === $row['type']) {
			foreach ((array) ($row['stages'] ?? array()) as $stage) {
				if (empty($stage['is_active'])) {
					$notices[] = AIPS_Unified_Schedule_Service::TYPE_AUTHOR_TOPIC === $stage['type']
						? __('The topics stage is paused, but Run Now will still run it without turning it back on.', 'ai-post-scheduler')
						: __('The posts stage is paused, but Run Now will still run it without turning it back on.', 'ai-post-scheduler');
				}
			}
		}

		if (!empty($row['campaign_on_hold'])) {
			$notices[] = __('This schedule\'s campaign is paused or archived. Running it now won\'t resume the campaign.', 'ai-post-scheduler');
		}

		$circuit_state = isset($row['circuit_state']) ? $row['circuit_state'] : 'closed';
		$last_error    = !empty($health['last_error']['message']) ? $health['last_error']['message'] : '';

		if ('open' === $circuit_state) {
			$notices[] = __('This schedule\'s circuit breaker is open after repeated failures.', 'ai-post-scheduler');
		} elseif ('half_open' === $circuit_state) {
			$notices[] = __('This schedule is recovering from recent failures.', 'ai-post-scheduler');
		} elseif (isset($health['state']) && 'error' === $health['state']) {
			$notices[] = '' !== $last_error
				/* translators: %s: error message */
				? sprintf(__('The last run failed: %s', 'ai-post-scheduler'), $last_error)
				: __('The last run failed.', 'ai-post-scheduler');
		}

		if (!empty($row['has_incomplete_batch']) && is_array($row['batch_progress'] ?? null)) {
			$notices[] = sprintf(
				/* translators: 1: completed posts, 2: total posts */
				__('An earlier batch is unfinished (%1$s of %2$s posts). To continue it, use Resume Batch instead.', 'ai-post-scheduler'),
				number_format_i18n((int) $row['batch_progress']['completed']),
				number_format_i18n((int) $row['batch_progress']['total'])
			);
		}

		return $notices;
	}

	/**
	 * Template(s) a template schedule generates from on its next manual run.
	 *
	 * @param int $schedule_id Schedule ID.
	 * @return array{label: string, sources: array, notices: string[]}
	 */
	private function describe_template_source($schedule_id) {
		$result   = array('label' => __('Template', 'ai-post-scheduler'), 'sources' => array(), 'notices' => array());
		$schedule = $this->schedules->get_by_id($schedule_id);
		$template = $schedule ? $this->templates->get_by_id((int) $schedule->template_id) : null;
		if (!$template && $schedule && AIPS_Campaign_Schedule_Plan::runs_campaign_templates($schedule)) {
			// The campaign supplies the templates, so the schedule's own one may be gone.
			$template = AIPS_Campaign_Schedule_Plan::placeholder_template($schedule);
		}

		if (!$template) {
			$result['notices'][] = __('This schedule\'s Template no longer exists, so a run will fail.', 'ai-post-scheduler');
			return $result;
		}

		$quantity = max(1, (int) ($template->post_quantity ?? 1));
		$planner  = new AIPS_Campaign_Schedule_Plan($this->campaigns);
		$plan     = $planner->build($schedule, $quantity);

		if (is_wp_error($plan)) {
			$result['notices'][] = $plan->get_error_message();
			return $result;
		}

		if (null === $plan) {
			$result['sources'][] = $this->describe_template($template, $schedule, $quantity);
			return $result;
		}

		$rows = $planner->load_template_rows($plan);
		if (AIPS_Campaign_Schedule_Plan::POST_TYPES === $plan['mode']) {
			// One entry per rule: they differ in post type and quantity.
			$row   = $rows[$plan['template_ids'][0]] ?? $template;
			$index = 0;
			foreach ($plan['rules'] as $rule) {
				$result['sources'][] = $this->describe_template(AIPS_Campaign_Schedule_Plan::row_for_index($plan, $row, $index), $schedule, $rule['quantity']);
				$index              += $rule['quantity'];
			}
			return $result;
		}

		foreach ($plan['template_ids'] as $template_id) {
			if (isset($rows[$template_id])) {
				$result['sources'][] = $this->describe_template($rows[$template_id], $schedule, $quantity);
			}
		}

		if (AIPS_Campaign_Schedule_Plan::ALL === $plan['mode']) {
			$result['label'] = sprintf(
				/* translators: 1: number of templates, 2: total number of posts */
				__('Campaign Templates: %1$s (total posts: %2$s)', 'ai-post-scheduler'),
				number_format_i18n(count($result['sources'])),
				number_format_i18n($plan['total'])
			);
			return $result;
		}

		$result['label'] = __('Campaign Template for this run', 'ai-post-scheduler');

		$rotation                   = clone $schedule;
		$rotation->rotation_pattern = AIPS_Campaign_Schedule_Plan::ALL;
		$all                        = $planner->build($rotation, $quantity);
		if (is_array($all) && count($all['template_ids']) > 1 && !empty($result['sources'])) {
			$result['sources'][0]['fields'][] = $this->field(
				__('Rotation order', 'ai-post-scheduler'),
				implode(', ', wp_list_pluck($planner->load_template_rows($all), 'name'))
			);
		}

		return $result;
	}

	/**
	 * Describe one template using the same contexts a run generates with, so
	 * campaign defaults and per-template overrides are reflected.
	 *
	 * @param object $template Template row (campaign rows carry `campaign_overrides`).
	 * @param object $schedule Schedule row.
	 * @param int    $quantity Posts this template generates.
	 * @return array{name: string, edit_url: string, edit_label: string, fields: array}
	 */
	private function describe_template($template, $schedule, $quantity) {
		$template_id = (int) $template->id;
		$context     = new AIPS_Template_Context(
			AIPS_Template_Entry::from_template_and_overrides($template_id, $template, $quantity),
			null,
			null,
			'manual'
		);

		$campaign_id = !empty($schedule->campaign_id) ? absint($schedule->campaign_id) : 0;
		$campaign    = $campaign_id ? $this->campaigns->get_campaign_by_id($campaign_id) : null;
		if ($campaign) {
			if (isset($template->campaign_overrides)) {
				$decoded   = json_decode((string) $template->campaign_overrides, true);
				$overrides = is_array($decoded) ? $decoded : array();
			} else {
				$overrides = (array) $this->campaigns->get_template_overrides($campaign_id, $template_id);
			}
			$context = new AIPS_Campaign_Context($context, $campaign, $overrides);
		}

		return array(
			'name'       => (string) $template->name,
			'edit_url'   => esc_url_raw(add_query_arg(
				array('action' => 'edit', 'template_id' => $template_id),
				AIPS_Admin_Menu_Helper::get_page_url('templates')
			)),
			'edit_label' => __('Edit Template', 'ai-post-scheduler'),
			'fields'     => array_merge(
				array($this->field(__('Output', 'ai-post-scheduler'), $this->posts_label($quantity))),
				$this->publishing_fields(
					$context->get_post_type(),
					$context->get_post_status(),
					$context->get_post_category(),
					$context->get_post_tags(),
					$context->get_post_author(),
					$context->should_generate_featured_image() ? $context->get_featured_image_source() : ''
				)
			),
		);
	}

	/**
	 * Persona a topic, post or Blueprint schedule runs for.
	 *
	 * @param array $row Normalised schedule row.
	 * @return array{label: string, sources: array, notices: string[]}
	 */
	private function describe_persona_source(array $row) {
		$result    = array('label' => __('Persona', 'ai-post-scheduler'), 'sources' => array(), 'notices' => array());
		$author_id = !empty($row['author_id']) ? (int) $row['author_id'] : (int) $row['id'];
		$author    = $this->authors->get_by_id($author_id);

		if (!$author) {
			$result['notices'][] = __('This schedule\'s Persona no longer exists, so a run will fail.', 'ai-post-scheduler');
			return $result;
		}

		$is_blueprint = AIPS_Unified_Schedule_Service::TYPE_BLUEPRINT === $row['type'];
		$fields       = array();

		if ($is_blueprint || AIPS_Unified_Schedule_Service::TYPE_AUTHOR_TOPIC === $row['type']) {
			$topics   = max(1, (int) ($author->topic_generation_quantity ?? 5));
			$fields[] = $this->field(
				$is_blueprint ? __('Stage 1: Topics', 'ai-post-scheduler') : __('Output', 'ai-post-scheduler'),
				/* translators: %s: number of topics */
				sprintf(_n('Up to %s topic', 'Up to %s topics', $topics, 'ai-post-scheduler'), number_format_i18n($topics))
			);
		}

		if ($is_blueprint || AIPS_Unified_Schedule_Service::TYPE_AUTHOR_POST === $row['type']) {
			$posts    = AIPS_Author_Post_Generator::get_run_quantity($author, 'manual');
			$fields[] = $this->field(
				$is_blueprint ? __('Stage 2: Posts', 'ai-post-scheduler') : __('Output', 'ai-post-scheduler'),
				/* translators: %s: number of posts */
				sprintf(_n('Up to %s post from approved topics', 'Up to %s posts from approved topics', $posts, 'ai-post-scheduler'), number_format_i18n($posts))
			);
			$fields   = array_merge($fields, $this->publishing_fields(
				'post',
				$author->post_status ?? 'draft',
				$author->post_category ?? null,
				$author->post_tags ?? '',
				$author->post_author ?? 0,
				!empty($author->generate_featured_image) ? ($author->featured_image_source ?? 'ai_prompt') : ''
			));
		}

		$result['sources'][] = array(
			'name'       => (string) $author->name,
			'edit_url'   => esc_url_raw(add_query_arg('author_id', $author_id, AIPS_Admin_Menu_Helper::get_page_url('authors'))),
			'edit_label' => __('Edit Persona', 'ai-post-scheduler'),
			'fields'     => $fields,
		);

		return $result;
	}

	/**
	 * Display fields for how generated posts are published.
	 *
	 * @param string $post_type    Post type slug.
	 * @param string $post_status  Post status slug.
	 * @param mixed  $categories   Raw category value.
	 * @param mixed  $tags         Comma-separated tags.
	 * @param mixed  $user_id      WordPress user ID; empty means the user who runs it.
	 * @param string $image_source Featured image source, or '' when disabled.
	 * @return array<int, array{label: string, value: string}>
	 */
	private function publishing_fields($post_type, $post_status, $categories, $tags, $user_id, $image_source) {
		$type_object   = get_post_type_object($post_type);
		$status_object = get_post_status_object($post_status);

		$category_names = array();
		foreach (AIPS_Template_Entry::parse_post_categories($categories) as $term_id) {
			$term = get_term($term_id, 'category');
			if ($term instanceof WP_Term) {
				$category_names[] = wp_specialchars_decode($term->name, ENT_QUOTES);
			}
		}

		$user      = get_userdata(absint($user_id) ?: get_current_user_id());
		$tag_names = array_filter(array_map('trim', explode(',', (string) $tags)), 'strlen');

		$image_labels = array(
			'ai_prompt'     => __('AI generated', 'ai-post-scheduler'),
			'unsplash'      => __('Unsplash', 'ai-post-scheduler'),
			'media_library' => __('Media Library', 'ai-post-scheduler'),
		);

		return array(
			$this->field(__('Post type', 'ai-post-scheduler'), $type_object ? $type_object->labels->singular_name : $post_type),
			$this->field(__('Saved as', 'ai-post-scheduler'), $status_object && $status_object->label ? $status_object->label : ucfirst((string) $post_status)),
			$this->field(__('Category', 'ai-post-scheduler'), $category_names ? implode(', ', $category_names) : __('Site default', 'ai-post-scheduler')),
			$this->field(__('Author', 'ai-post-scheduler'), $user ? $user->display_name : __('Unknown', 'ai-post-scheduler')),
			$this->field(__('Tags', 'ai-post-scheduler'), $tag_names ? implode(', ', $tag_names) : __('None', 'ai-post-scheduler')),
			$this->field(__('Featured image', 'ai-post-scheduler'), '' === $image_source ? __('None', 'ai-post-scheduler') : ($image_labels[$image_source] ?? $image_source)),
		);
	}

	/**
	 * Effect of each run mode on a template schedule.
	 *
	 * Mirrors AIPS_Schedule_Generation_Service::process_single_schedule().
	 *
	 * @param array $row Normalised schedule row.
	 * @return array{advance: string, independent: string}
	 */
	private function template_modes(array $row) {
		$independent = $this->independent_text($row);

		if ('once' === $row['frequency']) {
			return array(
				'advance'     => __('Runs now, then marks this one-time schedule as completed and turns it off.', 'ai-post-scheduler'),
				'independent' => $independent,
			);
		}

		$now      = AIPS_DateTime::now()->timestamp();
		$current  = (int) $row['next_run'];
		$schedule = $this->schedules->get_by_id((int) $row['id']);
		$next     = AIPS_Schedule_Rules::next_run_after_manual_run($schedule ?: (object) $row);
		$next_str = $this->format_time($next, '');

		if (empty($row['is_active'])) {
			/* translators: %s: date and time */
			$advance = sprintf(__('Runs now and moves the saved next run to %s. The schedule stays paused.', 'ai-post-scheduler'), $next_str);
		} elseif ($current > $now) {
			/* translators: 1: current next run, 2: new next run */
			$advance = sprintf(__('Runs now instead of %1$s. The next run moves to %2$s.', 'ai-post-scheduler'), $this->format_time($current, ''), $next_str);
		} else {
			/* translators: %s: date and time */
			$advance = sprintf(__('Runs now. The next run moves to %s.', 'ai-post-scheduler'), $next_str);
		}

		return array('advance' => $advance, 'independent' => $independent);
	}

	/**
	 * Effect of each run mode on a Persona schedule or Blueprint.
	 *
	 * Mirrors update_author_schedule() in the Persona schedulers: a manual run
	 * that uses a future slot moves it one interval forward.
	 *
	 * @param array $row Normalised schedule row.
	 * @return array{advance: string, independent: string}
	 */
	private function persona_modes(array $row) {
		if (AIPS_Unified_Schedule_Service::TYPE_BLUEPRINT !== $row['type']) {
			$next = $this->format_time($this->persona_next_run($row), '');

			return array(
				/* translators: %s: date and time */
				'advance'     => sprintf(__('Runs now and counts as a scheduled run. The next run will be %s.', 'ai-post-scheduler'), $next),
				'independent' => $this->independent_text($row),
			);
		}

		$author_id = !empty($row['author_id']) ? (int) $row['author_id'] : (int) $row['id'];
		$author    = $this->authors->get_by_id($author_id);
		$indexed   = array();
		foreach ((array) ($row['stages'] ?? array()) as $stage) {
			$indexed[$stage['type']] = $stage;
		}

		$stage_specs = array(
			AIPS_Unified_Schedule_Service::TYPE_AUTHOR_TOPIC => array(
				/* translators: %s: date and time */
				'label'     => __('Next topics run: %s.', 'ai-post-scheduler'),
				'frequency' => $author->topic_generation_frequency ?? '',
				'next_run'  => $author->topic_generation_next_run ?? 0,
			),
			AIPS_Unified_Schedule_Service::TYPE_AUTHOR_POST => array(
				/* translators: %s: date and time */
				'label'     => __('Next posts run: %s.', 'ai-post-scheduler'),
				'frequency' => $author->post_generation_frequency ?? '',
				'next_run'  => $author->post_generation_next_run ?? 0,
			),
		);

		$stages = array();
		foreach ($stage_specs as $stage_type => $fallback) {
			$stage    = isset($indexed[$stage_type]) ? $indexed[$stage_type] : $fallback;
			$stages[] = sprintf($fallback['label'], $this->format_time($this->persona_next_run($stage), ''));
		}

		return array(
			'advance'     => trim(__('Runs both stages now and counts as a scheduled run.', 'ai-post-scheduler') . ' ' . implode(' ', $stages)),
			'independent' => __('Runs both stages now. Neither stage\'s schedule changes.', 'ai-post-scheduler'),
		);
	}

	/**
	 * Next run a Persona stage has after a run that counts as scheduled.
	 *
	 * @param array $stage Row or stage with `frequency` and `next_run`.
	 * @return int Unix timestamp.
	 */
	private function persona_next_run(array $stage) {
		$base = !empty($stage['next_run']) ? (int) $stage['next_run'] : AIPS_DateTime::now()->timestamp();

		return (int) $this->intervals->calculate_next_run_after_using_slot($stage['frequency'], $base);
	}

	/**
	 * Effect of a run that does not touch the schedule.
	 *
	 * @param array $row Normalised schedule row.
	 * @return string
	 */
	private function independent_text(array $row) {
		if (empty($row['is_active']) || (int) $row['next_run'] <= AIPS_DateTime::now()->timestamp()) {
			return __('Runs now without changing the schedule.', 'ai-post-scheduler');
		}

		/* translators: %s: date and time */
		return sprintf(__('Runs now without changing the schedule. The next run stays on %s.', 'ai-post-scheduler'), $this->format_time($row['next_run'], ''));
	}

	/**
	 * Frequency label for a row; Blueprint stages can run on different cadences.
	 *
	 * @param array $row Normalised schedule row.
	 * @return string
	 */
	private function frequency_label(array $row) {
		if (!empty($row['mixed_frequency'])) {
			return __('Mixed', 'ai-post-scheduler');
		}

		return 'once' === $row['frequency'] ? __('Once', 'ai-post-scheduler') : $this->intervals->get_interval_display($row['frequency']);
	}

	/**
	 * @param int $quantity Number of posts.
	 * @return string
	 */
	private function posts_label($quantity) {
		/* translators: %s: number of posts */
		return sprintf(_n('%s post', '%s posts', $quantity, 'ai-post-scheduler'), number_format_i18n($quantity));
	}

	/**
	 * Short date and time in the site timezone, matching the Schedules table.
	 *
	 * @param mixed  $timestamp Unix timestamp.
	 * @param string $empty     Text when there is no timestamp.
	 * @return string
	 */
	private function format_time($timestamp, $empty) {
		if ((int) $timestamp <= 0) {
			return $empty;
		}

		$date     = AIPS_DateTime::fromTimestamp((int) $timestamp);
		$date_fmt = $date->toDisplay('Y') === AIPS_DateTime::now()->toDisplay('Y')
			? _x('M j', 'short date format without year', 'ai-post-scheduler')
			: _x('M j, Y', 'short date format with year', 'ai-post-scheduler');

		return $date->toDisplay($date_fmt . ', ' . get_option('time_format', 'g:i a'));
	}

	/**
	 * @param string $label Field label.
	 * @param mixed  $value Field value.
	 * @return array{label: string, value: string}
	 */
	private function field($label, $value) {
		return array('label' => $label, 'value' => (string) $value);
	}
}

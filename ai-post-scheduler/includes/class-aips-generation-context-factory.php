<?php
/**
 * Generation Context Factory
 *
 * Factory class responsible for creating generation context objects
 * from a history ID. This encapsulates the logic for retrieving the
 * correct context (Template or Topic) for regeneration tasks.
 *
 * @package AI_Post_Scheduler
 * @since 2.1.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Generation_Context_Factory
 *
 * Creates generation context objects.
 */
class AIPS_Generation_Context_Factory {

	/**
	 * @var AIPS_History_Repository
	 */
	private $history_repository;

	/**
	 * @var AIPS_Template_Repository
	 */
	private $template_repository;

	/**
	 * @var AIPS_Author_Topics_Repository
	 */
	private $author_topics_repository;

	/**
	 * @var AIPS_Authors_Repository
	 */
	private $authors_repository;

	/**
	 * @var AIPS_Voices_Repository
	 */
	private $voices_repository;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->history_repository = new AIPS_History_Repository();
		$this->template_repository = new AIPS_Template_Repository();
		$this->author_topics_repository = new AIPS_Author_Topics_Repository();
		$this->authors_repository = new AIPS_Authors_Repository();
		$this->voices_repository = new AIPS_Voices_Repository();
	}

	/**
	 * Create a generation context from a history record ID.
	 *
	 * Retrieves the original generation context (Template or Topic) used to generate
	 * a post so that components can be regenerated with the same context.
	 *
	 * @param int $history_id History record ID.
	 * @return array|WP_Error Context array with 'generation_context' key containing AIPS_Generation_Context object, or error on failure.
	 */
	public function create_from_history_id($history_id) {
		// Fetch history record
		$history = $this->history_repository->get_by_id($history_id);

		if (!$history) {
			return new WP_Error('invalid_history', __('Invalid history record.', 'ai-post-scheduler'));
		}

		$context = array(
			'history_id' => $history_id,
			'post_id'    => $history->post_id,
			'generation_context' => null,
			'context_type' => null,
			'context_name' => null,
		);

		// Determine the generation context type and reconstruct the context object
		if ($history->template_id) {
			// This is a Template-based post
			$template = $this->template_repository->get_by_id($history->template_id);
			if (!$template) {
				return new WP_Error('missing_template', __('Template data not found.', 'ai-post-scheduler'));
			}

			// Fetch voice if available
			$voice = null;
			if (!empty($template->voice_id)) {
				$voice = $this->voices_repository->get_by_id($template->voice_id);
			}

			// Get topic string if available from topic_id
			$snapshot = AIPS_Subject_Repository::load((int) $history_id, (int) ($history->post_id ?? 0));
			$topic_string = $snapshot['subject'] ?? null;
			if (!$topic_string && $history->topic_id) {
				$topic_data = $this->author_topics_repository->get_by_id($history->topic_id);
				if ($topic_data) {
					$topic_string = $topic_data->topic_title;
				}
			}

			// Create Template Context
			$context['generation_context'] = new AIPS_Template_Context($template, $voice, $topic_string);
			$context['context_type'] = 'template';
			$context['context_name'] = $template->name;

		} elseif ($history->author_id && $history->topic_id) {
			// This is a Topic-based post (Author + Topic)
			$author = $this->authors_repository->get_by_id($history->author_id);
			if (!$author) {
				return new WP_Error('missing_author', __('Author data not found.', 'ai-post-scheduler'));
			}

			$topic = $this->author_topics_repository->get_by_id($history->topic_id);
			if (!$topic) {
				return new WP_Error('missing_topic', __('Topic data not found.', 'ai-post-scheduler'));
			}

			// Create Topic Context
			$context['generation_context'] = new AIPS_Topic_Context($author, $topic);
			$context['context_type'] = 'topic';
			$context['context_name'] = $author->name . ': ' . $topic->topic_title;

		} elseif (!empty($history->post_id)) {
			// Fallback: build a lightweight context from the post itself
			$post = get_post($history->post_id);
			if ($post) {
				$template_obj = (object) array(
					'id'             => 0,
					'name'           => $post->post_title ? $post->post_title : __('Standard Post', 'ai-post-scheduler'),
					'post_type'      => (string) $post->post_type,
					'article_prompt' => '',
					'title_prompt'   => '',
					'excerpt_prompt' => '',
					'image_prompt'   => '',
					'system_prompt'  => '',
					'model'          => '',
				);
				$context['generation_context'] = new AIPS_Template_Context($template_obj, null, $post->post_title);
				$context['context_type']       = 'post';
				$context['context_name']       = $post->post_title ? $post->post_title : __('Post Context', 'ai-post-scheduler');
			} else {
				return new WP_Error('invalid_context', __('Unable to determine generation context type.', 'ai-post-scheduler'));
			}
		} else {
			return new WP_Error('invalid_context', __('Unable to determine generation context type.', 'ai-post-scheduler'));
		}

		if ($context['generation_context'] instanceof AIPS_Generation_Context) {
			// Regenerate with the same per-template campaign overrides the
			// post was first generated with (post status, author, etc.).
			$context['generation_context'] = self::wrap_in_campaign(
				$context['generation_context'],
				(int) ($history->campaign_id ?? 0),
				(int) ($history->template_id ?? 0)
			);
		}

		return $context;
	}

	/**
	 * Build the context of a scheduled post that is written outside its regular run.
	 *
	 * Applies the schedule's article structure, ad slots, topic and campaign, so
	 * catch-up and retries create the same post the run would have created.
	 *
	 * @param object                      $schedule        Schedule row.
	 * @param object                      $row             Template row (a campaign template row carries `campaign_overrides`).
	 * @param int                         $template_id     Template ID.
	 * @param int                         $quantity        Posts this template generates.
	 * @param AIPS_Template_Type_Selector $selector        Chooses the article structure.
	 * @param string|null                 $creation_method Creation method.
	 * @param string|null                 $topic           Topic to use instead of the schedule's own.
	 * @return AIPS_Generation_Context
	 */
	public static function create_for_schedule(object $schedule, object $row, int $template_id, int $quantity, AIPS_Template_Type_Selector $selector, ?string $creation_method = null, ?string $topic = null): AIPS_Generation_Context {
		$merged              = AIPS_Template_Entry::merge_schedule($row, $schedule);
		$merged->schedule_id = (int) $schedule->id;
		$merged->template_id = $template_id;
		$merged->name        = $row->name;

		$structure_id = $selector->select_structure($merged);
		$entry        = AIPS_Template_Entry::from_template_and_overrides($template_id, $merged, $quantity, $structure_id ? (int) $structure_id : null);
		if (null === $topic || '' === $topic) {
			$topic = isset($schedule->topic) && '' !== $schedule->topic ? (string) $schedule->topic : null;
		}

		return self::wrap_in_campaign(
			new AIPS_Template_Context($entry, null, $topic, $creation_method),
			absint($schedule->campaign_id ?? 0),
			$template_id,
			$row,
			$selector->rotates_structures($schedule) ? (int) $structure_id : $selector->get_own_structure($schedule)
		);
	}

	/**
	 * Wrap a generation context in its campaign, applying the campaign's
	 * directives, defaults and per-template overrides.
	 *
	 * @param AIPS_Generation_Context $context      Inner context.
	 * @param int                     $campaign_id  Campaign ID, or 0 for none.
	 * @param int                     $template_id  Template the context generates from, or 0.
	 * @param object|null             $template_row Optional template row; a campaign template row carries `campaign_overrides`.
	 * @param int                     $schedule_structure_id Article structure chosen or rotated by the schedule, or 0. It wins over the campaign default but not over a per-template override.
	 * @return AIPS_Generation_Context The wrapped context, or the inner one when there is no such campaign.
	 */
	public static function wrap_in_campaign(AIPS_Generation_Context $context, int $campaign_id, int $template_id, $template_row = null, int $schedule_structure_id = 0): AIPS_Generation_Context {
		if ($campaign_id <= 0) {
			return $context;
		}

		$campaigns = AIPS_Campaigns_Repository::instance();
		$campaign  = $campaigns->get_campaign_by_id($campaign_id);
		if (!$campaign) {
			return $context;
		}

		if (is_object($template_row) && isset($template_row->campaign_overrides)) {
			$decoded   = json_decode((string) $template_row->campaign_overrides, true);
			$overrides = is_array($decoded) ? $decoded : array();
		} else {
			$overrides = (array) $campaigns->get_template_overrides($campaign_id, $template_id);
		}

		if ($schedule_structure_id > 0 && empty($overrides['article_structure_id'])) {
			$overrides['article_structure_id'] = $schedule_structure_id;
		}

		return new AIPS_Campaign_Context($context, $campaign, $overrides);
	}
}

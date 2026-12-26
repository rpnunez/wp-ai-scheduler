<?php
/**
 * Campaigns Controller
 *
 * Canonical controller for campaign page management and campaign wizard flow.
 *
 * @package AI_Post_Scheduler
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

class AIPS_Campaigns_Controller {

	const PAGE_SLUG = 'aips-campaign-wizard';

	/**
	 * Campaign detail page slug.
	 */
	const DETAIL_PAGE_SLUG = 'aips-campaign-detail';

	/**
	 * @var string
	 */
	private $draft_option = 'aips_campaign_wizard_draft';

	/**
	 * @var AIPS_Campaigns_Repository
	 */
	private $campaigns_repository;

	/**
	 * @var AIPS_Template_Repository
	 */
	private $template_repository;

	/**
	 * @var AIPS_Unified_Schedule_Service
	 */
	private $unified_schedule_service;

	/**
	 * @var AIPS_Config
	 */
	private $config;

	/**
	 * @var AIPS_AI_Service_Interface
	 */
	private $ai_service;

	/**
	 * Constructor.
	 */
	public function __construct(
		?AIPS_Campaigns_Repository $campaigns_repository = null,
		?AIPS_Template_Repository $template_repository = null,
		?AIPS_Unified_Schedule_Service $unified_schedule_service = null,
		?AIPS_Config $config = null,
		?AIPS_AI_Service_Interface $ai_service = null
	) {
		$container = AIPS_Container::get_instance();

		$this->campaigns_repository = $campaigns_repository ?: $container->makeIfExists(AIPS_Campaigns_Repository::class, function() {
			return AIPS_Campaigns_Repository::instance();
		});
		$this->template_repository = $template_repository ?: $container->makeIfExists(AIPS_Template_Repository::class, function() {
			return AIPS_Template_Repository::instance();
		});
		$this->unified_schedule_service = $unified_schedule_service ?: $container->makeIfExists(AIPS_Unified_Schedule_Service::class, function() {
			return new AIPS_Unified_Schedule_Service();
		});
		$this->config = $config ?: $container->makeIfExists(AIPS_Config::class, function() {
			return AIPS_Config::get_instance();
		});
		$this->ai_service = $this->resolve_ai_service($ai_service);

		add_action('wp_ajax_aips_get_campaigns', array($this, 'ajax_get_campaigns'));
		add_action('wp_ajax_aips_get_campaign_metrics', array($this, 'ajax_get_campaign_metrics'));
		add_action('wp_ajax_aips_toggle_campaign', array($this, 'ajax_toggle_campaign'));
		add_action('wp_ajax_aips_duplicate_campaign', array($this, 'ajax_duplicate_campaign'));
		add_action('wp_ajax_aips_archive_campaign', array($this, 'ajax_archive_campaign'));
		add_action('wp_ajax_aips_restore_campaign', array($this, 'ajax_restore_campaign'));
		add_action('wp_ajax_aips_delete_campaign', array($this, 'ajax_delete_campaign'));
		add_action('wp_ajax_aips_quick_create_campaign', array($this, 'ajax_quick_create_campaign'));
		add_action('wp_ajax_aips_link_campaign_template', array($this, 'ajax_link_campaign_template'));
		add_action('wp_ajax_aips_unlink_campaign_template', array($this, 'ajax_unlink_campaign_template'));
		add_action('wp_ajax_aips_update_campaign_template_overrides', array($this, 'ajax_update_campaign_template_overrides'));
		add_action('wp_ajax_aips_run_campaign_all_templates', array($this, 'ajax_run_campaign_all_templates'));
		add_action('wp_ajax_aips_campaign_wizard_save_draft', array($this, 'ajax_save_draft'));
		add_action('wp_ajax_aips_campaign_wizard_validate_step', array($this, 'ajax_validate_step'));
		add_action('wp_ajax_aips_campaign_wizard_finalize', array($this, 'ajax_finalize_campaign'));
		add_action('wp_ajax_aips_campaign_wizard_ai_generate', array($this, 'ajax_ai_generate_campaign'));
	}

	/**
	 * Render campaigns page.
	 */
	public function render_page() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have permission to access this page.', 'ai-post-scheduler'));
		}

		$active_campaigns   = $this->campaigns_repository->get_campaigns(false);
		$archived_campaigns = $this->campaigns_repository->get_campaigns(true);
		$stats              = $this->campaigns_repository->get_summary_stats();

		include AIPS_PLUGIN_DIR . 'templates/admin/campaigns.php';
	}

	/**
	 * Render campaign wizard page.
	 */
	public function render_wizard_page() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have permission to access this page.', 'ai-post-scheduler'));
		}

		$draft           = $this->get_draft();
		$templates       = $this->template_repository->get_all(true);
		$categories      = get_categories(array('hide_empty' => false));
		$post_types      = $this->get_supported_post_types();
		$voices          = (new AIPS_Voices_Repository())->get_all();
		$structures      = (new AIPS_Article_Structure_Repository())->get_all(true);
		$authors         = AIPS_Authors_Repository::instance()->get_all(true);
		$frequencies     = (new AIPS_Interval_Calculator())->get_intervals();
		$aips_config     = $this->config;
		$default_summary = $this->build_summary($this->normalise_payload($draft));

		include AIPS_PLUGIN_DIR . 'templates/admin/campaign-wizard.php';
	}


	/**
	 * Render campaign detail page.
	 */
	public function render_detail_page() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have permission to access this page.', 'ai-post-scheduler'));
		}

		$campaign_id = isset($_GET['campaign_id']) ? absint(wp_unslash($_GET['campaign_id'])) : 0;
		$campaign = $campaign_id ? $this->campaigns_repository->get_campaign_by_id($campaign_id) : null;
		$detail_notice = null;
		$detail_notice_map = array(
			'save' => __('Campaign updated.', 'ai-post-scheduler'),
			'pause' => __('Campaign paused.', 'ai-post-scheduler'),
			'resume' => $this->get_resumed_message(),
			'archive' => __('Campaign archived.', 'ai-post-scheduler'),
			'restore' => __('Campaign restored.', 'ai-post-scheduler'),
		);

		if (!$campaign) {
			wp_die(esc_html__('Campaign not found.', 'ai-post-scheduler'));
		}

		$detail_notice_key = isset($_GET['detail_notice']) ? sanitize_key(wp_unslash($_GET['detail_notice'])) : '';
		if (isset($detail_notice_map[$detail_notice_key])) {
			$detail_notice = array(
				'type' => 'success',
				'message' => $detail_notice_map[$detail_notice_key],
			);
		}

		if (isset($_POST['aips_campaign_detail_nonce'])) {
			if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['aips_campaign_detail_nonce'])), 'aips_campaign_detail_save_' . $campaign_id)) {
				wp_die(esc_html__('Security check failed.', 'ai-post-scheduler'));
			}

			$detail_action = isset($_POST['detail_action']) ? sanitize_key(wp_unslash($_POST['detail_action'])) : 'save';
			$result = true;

			if ('save' === $detail_action) {
				$name                         = isset($_POST['campaign_name']) ? sanitize_text_field(wp_unslash($_POST['campaign_name'])) : '';
				$content_goal                 = isset($_POST['content_goal']) ? sanitize_textarea_field(wp_unslash($_POST['content_goal'])) : '';

				if ('' === $name) {
					$detail_action = 'empty_name';
				} else {
					$result = $this->campaigns_repository->update_campaign($campaign_id, array_merge(
						array(
							'name'         => $name,
							'content_goal' => $content_goal,
						),
						$this->read_campaign_defaults_from_request(true)
					));
					if (!is_wp_error($result) && $result) {
						$this->record_campaign_lifecycle_activity($campaign_id, AIPS_History_Event_Type::CAMPAIGN_UPDATED, __('updated', 'ai-post-scheduler'));
					}
				}
			}

			if ('pause' === $detail_action) {
				$result = $this->campaigns_repository->set_active($campaign_id, 0);
				if (!is_wp_error($result) && $result) {
					$this->record_campaign_lifecycle_activity($campaign_id, 'campaign_paused', __('paused', 'ai-post-scheduler'));
				}
			} elseif ('resume' === $detail_action) {
				$result = $this->campaigns_repository->set_active($campaign_id, 1);
				if (!is_wp_error($result) && $result) {
					$this->record_campaign_lifecycle_activity($campaign_id, 'campaign_resumed', __('resumed', 'ai-post-scheduler'));
				}
			} elseif ('archive' === $detail_action) {
				$result = $this->campaigns_repository->archive_campaign($campaign_id);
				if (!is_wp_error($result) && $result) {
					$this->record_campaign_lifecycle_activity($campaign_id, 'campaign_archived', __('archived', 'ai-post-scheduler'));
				}
			} elseif ('restore' === $detail_action) {
				$result = $this->campaigns_repository->restore_campaign($campaign_id);
				if (!is_wp_error($result) && $result) {
					$this->record_campaign_lifecycle_activity($campaign_id, 'campaign_restored', __('restored', 'ai-post-scheduler'));
				}
			}

			if (is_wp_error($result)) {
				$detail_notice = array(
					'type' => 'error',
					'message' => $result->get_error_message(),
				);
			} else {
				$redirect_args = array(
					'page'          => 'aips-campaign-detail',
					'campaign_id'   => $campaign_id,
					'detail_notice' => isset($detail_notice_map[$detail_action]) ? $detail_action : 'save',
				);
				if (!empty($_POST['current_tab'])) {
					$redirect_args['tab'] = sanitize_key(wp_unslash($_POST['current_tab']));
				}
				$redirect_url = add_query_arg($redirect_args, admin_url('admin.php'));

				wp_safe_redirect($redirect_url);
				return;
			}
		}

		$templates              = $this->campaigns_repository->get_templates_by_campaign($campaign_id);
		$schedules              = $this->campaigns_repository->get_schedules_by_campaign($campaign_id);
		$campaign_health        = $this->campaigns_repository->get_campaign_health($campaign_id);
		$recent_activity        = $this->campaigns_repository->get_recent_activity($campaign_id, 10);
		$recent_generated_posts = $this->campaigns_repository->get_recent_generated_posts($campaign_id, 10);
		$campaign_warnings      = $this->build_campaign_warnings($campaign, $campaign_health);
		$stats                  = array(
			'active_schedules' => isset($campaign->active_schedule_count) ? (int) $campaign->active_schedule_count : 0,
			'generated_posts'  => isset($campaign->generated_posts_count) ? (int) $campaign->generated_posts_count : 0,
			'last_run'         => !empty($campaign->last_run) ? (int) $campaign->last_run : null,
			'next_run'         => !empty($campaign->next_run) ? (int) $campaign->next_run : null,
		);

		$active_tab             = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'overview';
		$templates_handler      = new AIPS_Templates();
		$all_templates          = $templates_handler->get_all(true);
		$voices_repo            = new AIPS_Voices_Repository();
		$voices                 = $voices_repo->get_all(true);
		$structure_manager      = new AIPS_Article_Structure_Manager();
		$article_structures     = $structure_manager->get_active_structures();
		$authors                = get_users(array(
			'fields'  => array('ID', 'display_name'),
			'orderby' => 'display_name',
		));

		$pillar_post_options    = $this->get_pillar_post_options($campaign);
		$silo_view_data         = null;
		if ('silo' === $active_tab) {
			$container      = AIPS_Container::get_instance();
			$silos          = $container->has(AIPS_Silos_Controller::class)
				? $container->make(AIPS_Silos_Controller::class)
				: new AIPS_Silos_Controller();
			$silo_view_data = $silos->get_view_data();
		}

		include AIPS_PLUGIN_DIR . 'templates/admin/campaign-detail.php';
	}

	/**
	 * Posts offered as the campaign's pillar post.
	 *
	 * The current pillar is always included, even when it is not published or
	 * not among the most recent posts, so saving the form never clears it.
	 *
	 * @param object $campaign Campaign row.
	 * @return WP_Post[]
	 */
	private function get_pillar_post_options($campaign) {
		$posts = get_posts(array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'orderby'        => 'title',
			'order'          => 'ASC',
		));

		$current_id = !empty($campaign->pillar_post_id) ? (int) $campaign->pillar_post_id : 0;
		if ($current_id && !in_array($current_id, wp_list_pluck($posts, 'ID'), true)) {
			$current = get_post($current_id);
			if ($current) {
				array_unshift($posts, $current);
			}
		}

		return $posts;
	}

	/**
	 * Build campaign detail warning messages.
	 *
	 * @param object $campaign Campaign row.
	 * @param array  $campaign_health Health counters.
	 * @return array
	 */
	private function build_campaign_warnings($campaign, $campaign_health) {
		$warnings = array();

		if (!AIPS_AI_Provider_Factory::has_available_provider()) {
			$warnings[] = array(
				'type' => 'missing_ai_provider',
				'message' => __('No AI provider is available. Campaign generation will fail until the Meow Apps AI Engine plugin is activated or a WordPress AI Client connector is configured.', 'ai-post-scheduler'),
			);
		}

		if (!empty($campaign_health['inactive_schedule_count'])) {
			$warnings[] = array(
				'type' => 'inactive_schedules',
				'message' => sprintf(
					/* translators: %d: inactive schedule count. */
					_n('%d campaign schedule is inactive.', '%d campaign schedules are inactive.', (int) $campaign_health['inactive_schedule_count'], 'ai-post-scheduler'),
					(int) $campaign_health['inactive_schedule_count']
				),
			);
		}

		if (!empty($campaign_health['empty_template_prompt_count'])) {
			$warnings[] = array(
				'type' => 'empty_template_prompt',
				'message' => sprintf(
					/* translators: %d: empty prompt template count. */
					_n('%d campaign template has an empty prompt.', '%d campaign templates have empty prompts.', (int) $campaign_health['empty_template_prompt_count'], 'ai-post-scheduler'),
					(int) $campaign_health['empty_template_prompt_count']
				),
			);
		}

		if (empty($campaign_health['has_future_run']) && empty($campaign->is_archived) && (!isset($campaign->is_active) || (int) $campaign->is_active)) {
			$warnings[] = array(
				'type' => 'no_future_run',
				'message' => __('No active campaign schedule has a future run time.', 'ai-post-scheduler'),
			);
		}

		if (!empty($campaign_health['failed_last_run'])) {
			$warnings[] = array(
				'type' => 'failed_last_run',
				'message' => __('The most recent campaign generation failed. Review recent activity for details before running again.', 'ai-post-scheduler'),
			);
		}

		return $warnings;
	}

	/**
	 * Record campaign lifecycle activity in history.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $event_type  Event type key.
	 * @param string $action_label Localized action label.
	 * @return void
	 */
	private function record_campaign_lifecycle_activity($campaign_id, $event_type, $action_label) {
		$history_service = new AIPS_History_Service();
		$history = $history_service->create('campaign_lifecycle', array(
			'campaign_id'     => absint($campaign_id),
			'creation_method' => 'campaign_lifecycle',
			'user_id'         => get_current_user_id(),
			'source'          => 'manual_ui',
		));

		if (!$history) {
			return;
		}

		AIPS_Generation_Trigger::record(
			$history,
			array(
				'event'       => __('Campaign lifecycle change', 'ai-post-scheduler'),
				'campaign_id' => absint($campaign_id),
			),
			'campaign_lifecycle'
		);

		$user = wp_get_current_user();
		$user_label = ($user && $user->ID) ? $user->user_login : __('Unknown user', 'ai-post-scheduler');

		$history->record(
			'activity',
			sprintf(
				/* translators: 1: action label, 2: user login */
				__('Campaign %1$s by %2$s', 'ai-post-scheduler'),
				$action_label,
				$user_label
			),
			array(
				'event_type' => $event_type,
				'event_status' => 'success',
			),
			null,
			array(
				'campaign_id' => absint($campaign_id),
				'user_id'     => ($user ? (int) $user->ID : 0),
				'action'      => sanitize_key($event_type),
			)
		);

		$history->complete_success();
	}

	/**
	 * AJAX: fetch campaigns.
	 */
	public function ajax_get_campaigns() {
		$this->ajax_guard();

		$active = $this->campaigns_repository->get_campaigns(false);
		$archived = $this->campaigns_repository->get_campaigns(true);

		AIPS_Ajax_Response::success(array(
			'campaigns' => $active,
			'archived_campaigns' => $archived,
			'stats' => $this->campaigns_repository->get_summary_stats(),
		));
	}

	/**
	 * AJAX: fetch campaign metrics.
	 */
	public function ajax_get_campaign_metrics() {
		$this->ajax_guard();

		$campaign_id = $this->get_campaign_id_from_request();
		if (!$campaign_id) {
			AIPS_Ajax_Response::error(__('Invalid campaign ID.', 'ai-post-scheduler'), 'invalid_id', 400);
		}

		AIPS_Ajax_Response::success(array(
			'metrics' => $this->campaigns_repository->get_campaign_metrics($campaign_id),
		));
	}

	/**
	 * Message shown after resuming a campaign.
	 *
	 * @return string
	 */
	private function get_resumed_message() {
		return __('Campaign resumed. Overdue schedules continue on their next regular date. One-time schedules whose date has passed were turned off; use Run Now or give them a new date.', 'ai-post-scheduler');
	}

	/**
	 * AJAX: toggle campaign active state.
	 */
	public function ajax_toggle_campaign() {
		$this->ajax_guard();

		$campaign_id = $this->get_campaign_id_from_request();
		$is_active = isset($_POST['is_active']) ? absint($_POST['is_active']) : 0;

		if (!$campaign_id) {
			AIPS_Ajax_Response::error(__('Invalid campaign ID.', 'ai-post-scheduler'), 'invalid_id', 400);
		}

		$result = $this->campaigns_repository->set_active($campaign_id, $is_active);
		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error($result->get_error_message(), $result->get_error_code(), $this->map_campaign_error_status($result));
		}

		if ($result) {
			$this->record_campaign_lifecycle_activity($campaign_id, $is_active ? 'campaign_resumed' : 'campaign_paused', $is_active ? __('resumed', 'ai-post-scheduler') : __('paused', 'ai-post-scheduler'));
			$message = $is_active ? $this->get_resumed_message() : __('Campaign paused.', 'ai-post-scheduler');
			AIPS_Ajax_Response::success(array('is_active' => $is_active), $message);
		}

		AIPS_Ajax_Response::error(__('Failed to update campaign status.', 'ai-post-scheduler'), 'update_failed', 500);
	}

	/**
	 * AJAX: duplicate campaign.
	 */
	public function ajax_duplicate_campaign() {
		$this->ajax_guard();

		$campaign_id = $this->get_campaign_id_from_request();
		if (!$campaign_id) {
			AIPS_Ajax_Response::error(__('Invalid campaign ID.', 'ai-post-scheduler'), 'invalid_id', 400);
		}

		$new_campaign_id = $this->campaigns_repository->duplicate_campaign($campaign_id);
		if (is_wp_error($new_campaign_id)) {
			AIPS_Ajax_Response::error($new_campaign_id->get_error_message(), $new_campaign_id->get_error_code(), $this->map_campaign_error_status($new_campaign_id));
		}

		$this->record_campaign_lifecycle_activity($new_campaign_id, AIPS_History_Event_Type::CAMPAIGN_DUPLICATED, sprintf(__('duplicated from campaign #%d', 'ai-post-scheduler'), $campaign_id));

		AIPS_Ajax_Response::success(array(
			'campaign' => $this->campaigns_repository->get_campaign_by_id($new_campaign_id),
		), __('Campaign duplicated successfully.', 'ai-post-scheduler'));
	}

	/**
	 * AJAX: archive campaign.
	 */
	public function ajax_archive_campaign() {
		$this->ajax_guard();

		$campaign_id = $this->get_campaign_id_from_request();
		if (!$campaign_id) {
			AIPS_Ajax_Response::error(__('Invalid campaign ID.', 'ai-post-scheduler'), 'invalid_id', 400);
		}

		$result = $this->campaigns_repository->archive_campaign($campaign_id);
		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error($result->get_error_message(), $result->get_error_code(), $this->map_campaign_error_status($result));
		}

		if ($result) {
			$this->record_campaign_lifecycle_activity($campaign_id, 'campaign_archived', __('archived', 'ai-post-scheduler'));
			AIPS_Ajax_Response::success(array(), __('Campaign archived successfully.', 'ai-post-scheduler'));
		}

		AIPS_Ajax_Response::error(__('Failed to archive campaign.', 'ai-post-scheduler'), 'archive_failed', 500);
	}

	/**
	 * AJAX: restore campaign.
	 */
	public function ajax_restore_campaign() {
		$this->ajax_guard();

		$campaign_id = $this->get_campaign_id_from_request();
		if (!$campaign_id) {
			AIPS_Ajax_Response::error(__('Invalid campaign ID.', 'ai-post-scheduler'), 'invalid_id', 400);
		}

		$result = $this->campaigns_repository->restore_campaign($campaign_id);
		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error($result->get_error_message(), $result->get_error_code(), $this->map_campaign_error_status($result));
		}

		if ($result) {
			$this->record_campaign_lifecycle_activity($campaign_id, 'campaign_restored', __('restored', 'ai-post-scheduler'));
			AIPS_Ajax_Response::success(array(), __('Campaign restored successfully.', 'ai-post-scheduler'));
		}

		AIPS_Ajax_Response::error(__('Failed to restore campaign.', 'ai-post-scheduler'), 'restore_failed', 500);
	}

	/**
	 * AJAX: delete campaign.
	 */
	public function ajax_delete_campaign() {
		$this->ajax_guard();

		$campaign_id = $this->get_campaign_id_from_request();
		if (!$campaign_id) {
			AIPS_Ajax_Response::error(__('Invalid campaign ID.', 'ai-post-scheduler'), 'invalid_id', 400);
		}

		if (!$this->campaigns_repository->can_delete_campaign($campaign_id)) {
			AIPS_Ajax_Response::error(__('This campaign has generated posts and can only be archived.', 'ai-post-scheduler'), 'delete_blocked', 400);
		}

		$result = $this->campaigns_repository->delete_campaign($campaign_id);
		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error($result->get_error_message(), $result->get_error_code(), $this->map_campaign_error_status($result));
		}

		if ($result) {
			AIPS_Ajax_Response::success(array(), __('Campaign deleted successfully.', 'ai-post-scheduler'));
		}

		AIPS_Ajax_Response::error(__('Failed to delete campaign.', 'ai-post-scheduler'), 'delete_failed', 500);
	}

	/**
	 * Read and sanitize the prompt directives and default_* campaign fields from $_POST.
	 *
	 * @param bool $include_missing When true, absent fields are returned as cleared values.
	 * @return array
	 */
	private function read_campaign_defaults_from_request($include_missing) {
		$data = array();

		if ($include_missing || isset($_POST['prompt_directives'])) {
			$data['prompt_directives'] = isset($_POST['prompt_directives']) ? wp_kses_post(wp_unslash($_POST['prompt_directives'])) : '';
		}

		foreach (array('default_article_structure_id', 'default_voice_id', 'default_author_id') as $key) {
			if ($include_missing || isset($_POST[$key])) {
				$data[$key] = !empty($_POST[$key]) ? absint($_POST[$key]) : null;
			}
		}

		if ($include_missing || isset($_POST['default_post_status'])) {
			$status = !empty($_POST['default_post_status']) ? sanitize_key(wp_unslash($_POST['default_post_status'])) : '';
			$data['default_post_status'] = ('' !== $status && in_array($status, get_post_stati(), true)) ? $status : null;
		}

		foreach (array('default_categories', 'default_tags') as $key) {
			if ($include_missing || isset($_POST[$key])) {
				$data[$key] = !empty($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : null;
			}
		}

		if ($include_missing || isset($_POST['silo_enabled'])) {
			$data['silo_enabled'] = (isset($_POST['silo_enabled']) && filter_var(wp_unslash($_POST['silo_enabled']), FILTER_VALIDATE_BOOLEAN)) ? 1 : 0;
		}

		foreach (array('pillar_post_id', 'pillar_template_id') as $key) {
			if ($include_missing || isset($_POST[$key])) {
				$data[$key] = !empty($_POST[$key]) ? absint($_POST[$key]) : null;
			}
		}

		if ($include_missing || isset($_POST['pillar_anchor_keywords'])) {
			$data['pillar_anchor_keywords'] = !empty($_POST['pillar_anchor_keywords']) ? sanitize_textarea_field(wp_unslash($_POST['pillar_anchor_keywords'])) : null;
		}

		return $data;
	}

	/**
	 * Read per-template overrides from $_POST, keeping only supported keys.
	 *
	 * Maps form field aliases (categories -> post_category, tags -> post_tags, author_id -> post_author),
	 * sanitizes/casts values to appropriate types, and rejects a post status, post type or
	 * author that doesn't exist on this site.
	 *
	 * @return array|WP_Error Clean overrides, or WP_Error 'invalid_overrides'.
	 */
	private function read_template_overrides_from_request() {
		if (!isset($_POST['overrides']) || !is_array($_POST['overrides'])) {
			return array();
		}

		$raw   = wp_unslash($_POST['overrides']);
		$clean = array();

		// Field mapping aliases: input field name => canonical context key
		$alias_map = array(
			'categories' => 'post_category',
			'tags'       => 'post_tags',
			'author_id'  => 'post_author',
		);
		foreach ($alias_map as $alias => $canonical) {
			if (isset($raw[$alias]) && !isset($raw[$canonical])) {
				$raw[$canonical] = $raw[$alias];
			}
		}

		if (!empty($raw['post_status'])) {
			$post_status = sanitize_key($raw['post_status']);
			if (!in_array($post_status, get_post_stati(), true)) {
				return new WP_Error('invalid_overrides', __('The selected post status does not exist.', 'ai-post-scheduler'));
			}
			$clean['post_status'] = $post_status;
		}

		if (!empty($raw['post_type'])) {
			$post_type = sanitize_key($raw['post_type']);
			if (!post_type_exists($post_type)) {
				return new WP_Error('invalid_overrides', __('The selected post type does not exist.', 'ai-post-scheduler'));
			}
			$clean['post_type'] = $post_type;
		}

		if (!empty($raw['post_category'])) {
			$clean['post_category'] = AIPS_Template_Data::resolve_category_list($raw['post_category']);
		}

		if (!empty($raw['post_tags'])) {
			$clean['post_tags'] = is_array($raw['post_tags'])
				? array_map('sanitize_text_field', array_filter($raw['post_tags'], 'is_scalar'))
				: sanitize_text_field((string) $raw['post_tags']);
		}

		if (!empty($raw['post_author'])) {
			$post_author = absint($raw['post_author']);
			if (!$post_author || !get_userdata($post_author)) {
				return new WP_Error('invalid_overrides', __('The selected author does not exist.', 'ai-post-scheduler'));
			}
			$clean['post_author'] = $post_author;
		}

		if (!empty($raw['article_structure_id'])) {
			$clean['article_structure_id'] = absint($raw['article_structure_id']);
		}

		if (!empty($raw['voice_id'])) {
			$clean['voice_id'] = absint($raw['voice_id']);
		}

		return $clean;
	}

	/**
	 * AJAX: Quick create a campaign with basic information.
	 */
	public function ajax_quick_create_campaign() {
		$this->ajax_guard();

		$name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
		$content_goal = isset($_POST['content_goal']) ? sanitize_textarea_field(wp_unslash($_POST['content_goal'])) : '';

		if (empty($name)) {
			AIPS_Ajax_Response::error(__('Campaign name is required.', 'ai-post-scheduler'), 'missing_name', 400);
		}

		$campaign_id = $this->campaigns_repository->create_campaign(array(
			'name'         => $name,
			'content_goal' => $content_goal,
			'is_active'    => 1,
			'is_archived'  => 0,
		));

		if (!$campaign_id) {
			AIPS_Ajax_Response::error(__('Failed to create campaign.', 'ai-post-scheduler'), 'create_failed', 500);
		}

		$this->record_campaign_lifecycle_activity($campaign_id, AIPS_History_Event_Type::CAMPAIGN_CREATED, __('created', 'ai-post-scheduler'));

		$detail_url = add_query_arg(
			array('page' => 'aips-campaign-detail', 'campaign_id' => $campaign_id),
			admin_url('admin.php')
		);

		AIPS_Ajax_Response::success(array(
			'campaign_id'  => $campaign_id,
			'redirect_url' => $detail_url,
			'detail_url'   => $detail_url,
		), __('Campaign created successfully.', 'ai-post-scheduler'));
	}

	/**
	 * AJAX: Link a template to a campaign.
	 */
	public function ajax_link_campaign_template() {
		$this->ajax_guard();

		$campaign_id = $this->get_campaign_id_from_request();
		$template_id = isset($_POST['template_id']) ? absint($_POST['template_id']) : 0;
		$overrides   = $this->read_template_overrides_from_request();

		if (!$campaign_id || !$template_id) {
			AIPS_Ajax_Response::error(__('Invalid campaign or template ID.', 'ai-post-scheduler'), 'invalid_id', 400);
		}

		if (is_wp_error($overrides)) {
			AIPS_Ajax_Response::error($overrides->get_error_message(), $overrides->get_error_code(), 400);
		}

		$result = $this->campaigns_repository->link_template($campaign_id, $template_id, $overrides);
		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error($result->get_error_message(), $result->get_error_code(), 400);
		}

		$this->record_campaign_lifecycle_activity($campaign_id, 'campaign_template_linked', __('template linked', 'ai-post-scheduler'));
		AIPS_Ajax_Response::success(array('template_id' => $template_id), __('Template linked to campaign.', 'ai-post-scheduler'));
	}

	/**
	 * AJAX: Unlink a template from a campaign.
	 */
	public function ajax_unlink_campaign_template() {
		$this->ajax_guard();

		$campaign_id = $this->get_campaign_id_from_request();
		$template_id = isset($_POST['template_id']) ? absint($_POST['template_id']) : 0;

		if (!$campaign_id || !$template_id) {
			AIPS_Ajax_Response::error(__('Invalid campaign or template ID.', 'ai-post-scheduler'), 'invalid_id', 400);
		}

		$result = $this->campaigns_repository->unlink_template($campaign_id, $template_id);
		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error($result->get_error_message(), $result->get_error_code(), 400);
		}

		$this->record_campaign_lifecycle_activity($campaign_id, 'campaign_template_unlinked', __('template unlinked', 'ai-post-scheduler'));
		AIPS_Ajax_Response::success(array('template_id' => $template_id), __('Template unlinked from campaign.', 'ai-post-scheduler'));
	}

	/**
	 * AJAX: Update template overrides for a campaign.
	 */
	public function ajax_update_campaign_template_overrides() {
		$this->ajax_guard();

		$campaign_id = $this->get_campaign_id_from_request();
		$template_id = isset($_POST['template_id']) ? absint($_POST['template_id']) : 0;
		$overrides   = $this->read_template_overrides_from_request();

		if (!$campaign_id || !$template_id) {
			AIPS_Ajax_Response::error(__('Invalid campaign or template ID.', 'ai-post-scheduler'), 'invalid_id', 400);
		}

		if (is_wp_error($overrides)) {
			AIPS_Ajax_Response::error($overrides->get_error_message(), $overrides->get_error_code(), 400);
		}

		// The form does not show the post type override, so keep the saved one.
		if (!isset($_POST['overrides']['post_type'])) {
			$saved = $this->campaigns_repository->get_template_overrides($campaign_id, $template_id);
			if (!empty($saved['post_type'])) {
				$overrides['post_type'] = $saved['post_type'];
			}
		}

		$result = $this->campaigns_repository->update_template_overrides($campaign_id, $template_id, $overrides);
		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error($result->get_error_message(), $result->get_error_code(), 400);
		}

		AIPS_Ajax_Response::success(array('template_id' => $template_id), __('Template overrides updated.', 'ai-post-scheduler'));
	}

	/**
	 * AJAX: Run every active template of a campaign, one template per request.
	 *
	 * Called without a template_id it returns the active templates to run, so the
	 * browser can step through them and show progress. Called with a template_id it
	 * generates one post for that template under a per-campaign lock, so one long
	 * request can't time out and two clicks can't run the same campaign twice.
	 */
	public function ajax_run_campaign_all_templates() {
		$this->ajax_guard();

		$campaign_id = $this->get_campaign_id_from_request();
		if (!$campaign_id) {
			AIPS_Ajax_Response::error(__('Invalid campaign ID.', 'ai-post-scheduler'), 'invalid_id', 400);
		}

		$campaign = $this->campaigns_repository->get_campaign_by_id($campaign_id);
		if (!$campaign) {
			AIPS_Ajax_Response::error(__('Campaign not found.', 'ai-post-scheduler'), 'campaign_not_found', 404);
		}

		// A paused campaign only holds back its schedules; this is a deliberate manual run.
		if (!empty($campaign->is_archived)) {
			AIPS_Ajax_Response::error(__('Restore this campaign before running its templates.', 'ai-post-scheduler'), 'campaign_not_runnable', 400);
		}

		$templates = $this->campaigns_repository->get_templates_by_campaign($campaign_id);
		if (empty($templates)) {
			AIPS_Ajax_Response::error(__('No templates are linked to this campaign.', 'ai-post-scheduler'), 'no_templates', 400);
		}

		$active_templates = array();
		foreach ($templates as $template) {
			if (!isset($template->is_active) || (int) $template->is_active) {
				$active_templates[(int) $template->id] = $template;
			}
		}

		if (empty($active_templates)) {
			AIPS_Ajax_Response::error(__('No active templates are linked to this campaign.', 'ai-post-scheduler'), 'no_active_templates', 400);
		}

		$template_id = isset($_POST['template_id']) ? absint($_POST['template_id']) : 0;

		if (!$template_id) {
			$plan = array();
			foreach ($active_templates as $template) {
				$plan[] = array(
					'id'   => (int) $template->id,
					'name' => (string) $template->name,
				);
			}

			AIPS_Ajax_Response::success(array(
				'campaign_id' => $campaign_id,
				'templates'   => $plan,
			));
		}

		if (!isset($active_templates[$template_id])) {
			AIPS_Ajax_Response::error(__('That template is not an active template of this campaign.', 'ai-post-scheduler'), 'template_not_in_campaign', 400);
		}

		$lock_key = 'aips_campaign_run_' . $campaign_id;
		if (!AIPS_Lock::acquire($lock_key, 5 * MINUTE_IN_SECONDS)) {
			AIPS_Ajax_Response::error(__('This campaign is already generating a post. Please wait for it to finish.', 'ai-post-scheduler'), 'campaign_run_locked', 409);
		}

		try {
			$template = $active_templates[$template_id];
			$result   = $this->generate_campaign_template_post($campaign, $template);
		} finally {
			AIPS_Lock::release($lock_key);
		}

		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error(
				sprintf(
					/* translators: 1: template name, 2: error message */
					__('%1$s: %2$s', 'ai-post-scheduler'),
					$template->name,
					$result->get_error_message()
				),
				'generation_failed',
				500
			);
		}

		$this->record_campaign_lifecycle_activity(
			$campaign_id,
			'campaign_run_template',
			sprintf(
				/* translators: %s: template name */
				__('ran template "%s"', 'ai-post-scheduler'),
				$template->name
			)
		);

		AIPS_Ajax_Response::success(array(
			'template_id' => $template_id,
			'post_id'     => (int) $result,
		), __('Post generated.', 'ai-post-scheduler'));
	}

	/**
	 * Generate one post for a campaign template, applying the campaign's overrides.
	 *
	 * @param object $campaign Campaign row.
	 * @param object $template Template row from get_templates_by_campaign().
	 * @return int|WP_Error Post ID on success.
	 */
	private function generate_campaign_template_post($campaign, $template) {
		$overrides = array();
		if (!empty($template->campaign_overrides)) {
			$decoded = json_decode($template->campaign_overrides, true);
			if (is_array($decoded)) {
				$overrides = $decoded;
			}
		}

		if (!empty($overrides['article_structure_id'])) {
			$article_structure_id = absint($overrides['article_structure_id']);
		} elseif (!empty($campaign->default_article_structure_id)) {
			$article_structure_id = absint($campaign->default_article_structure_id);
		} else {
			$article_structure_id = null;
		}

		$template_entry = AIPS_Template_Entry::from_template_and_overrides(
			(int) $template->id,
			$template,
			1,
			$article_structure_id
		);

		$base_context = new AIPS_Template_Context($template_entry, null, null, 'manual');
		$context      = new AIPS_Campaign_Context($base_context, $campaign, $overrides);

		$generator = new AIPS_Generator();
		return $generator->generate_post($context);
	}

	/**
	 * AJAX: save wizard draft.
	 */
	public function ajax_save_draft() {
		$this->ajax_guard();

		$payload = $this->get_request_payload();
		$draft = $this->normalise_payload(array_merge($this->get_draft(), $payload));
		$step = isset($_POST['step']) ? sanitize_key(wp_unslash($_POST['step'])) : '';
		$errors = $this->validate_step($step, $draft);

		if (!empty($errors)) {
			AIPS_Ajax_Response::error(
				__('Please fix the highlighted fields before continuing.', 'ai-post-scheduler'),
				'validation_failed',
				400,
				array('errors' => $errors)
			);
		}

		update_option($this->get_draft_option_name(), $draft, false);

		AIPS_Ajax_Response::success(array(
			'draft' => $draft,
			'summary' => $this->build_summary($draft),
		), __('Draft saved.', 'ai-post-scheduler'));
	}

	/**
	 * AJAX: validate wizard step.
	 */
	public function ajax_validate_step() {
		$this->ajax_guard();

		$payload = $this->normalise_payload(array_merge($this->get_draft(), $this->get_request_payload()));
		$step = isset($_POST['step']) ? sanitize_key(wp_unslash($_POST['step'])) : '';
		$errors = $this->validate_step($step, $payload);

		if (!empty($errors)) {
			AIPS_Ajax_Response::error(
				__('Step validation failed.', 'ai-post-scheduler'),
				'validation_failed',
				400,
				array('errors' => $errors)
			);
		}

		AIPS_Ajax_Response::success(array(
			'summary' => $this->build_summary($payload),
		), __('Step is valid.', 'ai-post-scheduler'));
	}

	/**
	 * AJAX: finalize campaign creation.
	 */
	public function ajax_finalize_campaign() {
		$this->ajax_guard();

		$payload = $this->normalise_payload(array_merge($this->get_draft(), $this->get_request_payload()));
		$payload['season_end_date'] = $this->normalise_season_end_date($payload['season_end_date']);
		$errors = $this->validate_payload($payload);

		if (!empty($errors)) {
			AIPS_Ajax_Response::error(
				__('Campaign validation failed.', 'ai-post-scheduler'),
				'validation_failed',
				400,
				array('errors' => $errors)
			);
		}

		$result = $this->campaigns_repository->create_campaign_bundle($payload);
		if (is_wp_error($result)) {
			AIPS_Ajax_Response::error($result->get_error_message(), $result->get_error_code(), $this->map_campaign_error_status($result));
		}

		$this->record_campaign_lifecycle_activity($result['campaign_id'], AIPS_History_Event_Type::CAMPAIGN_CREATED, __('created', 'ai-post-scheduler'));

		delete_option($this->get_draft_option_name());

		AIPS_Ajax_Response::success(array(
			'campaign_id' => $result['campaign_id'],
			'template_id' => $result['template_id'],
			'schedule_id' => $result['schedule_id'],
			'schedule' => $this->find_unified_schedule($result['schedule_id']),
			'summary' => $this->build_summary($payload),
			'redirect_url' => AIPS_Admin_Menu_Helper::get_page_url('campaigns'),
		), __('Campaign created and scheduled.', 'ai-post-scheduler'));
	}

	/**
	 * AJAX: generate campaign wizard values using Guided AI Setup intake.
	 *
	 * @return void
	 */
	public function ajax_ai_generate_campaign() {
		if (!check_ajax_referer('aips_campaign_wizard_ai_generate', 'nonce', false)) {
			AIPS_Ajax_Response::permission_denied();
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}

		if (!$this->ai_service || !$this->ai_service->is_available()) {
			AIPS_Ajax_Response::error(__('AI Engine is not available.', 'ai-post-scheduler'), 'ai_unavailable', 503);
		}

		$intake  = $this->get_ai_intake_payload();
		$context = new AIPS_Campaign_Generation_Context(
			$intake,
			array_keys((new AIPS_Interval_Calculator())->get_intervals()),
			array_keys($this->get_supported_post_types()),
			$this->get_allowed_output_styles()
		);

		$registry = new AIPS_Generation_Component_Registry();
		$registry->register_default_campaign_components($this->ai_service);
		$strategy = new AIPS_Campaign_Generation_Strategy($registry, $this->ai_service);
		$pipeline = new AIPS_Generation_Pipeline($strategy, $registry);
		$result   = $pipeline->execute($context);

		if ($result->is_failure()) {
			$last_error = $strategy->get_last_error();
			$error_code = ($last_error instanceof WP_Error) ? $last_error->get_error_code() : 'ai_generation_failed';
			$error_msg  = ($last_error instanceof WP_Error) ? $last_error->get_error_message() : __('Campaign generation failed.', 'ai-post-scheduler');

			if ('ai_unavailable' === $error_code) {
				AIPS_Ajax_Response::error($error_msg, 'ai_unavailable', 503);
			}
			if ('invalid_ai_response' === $error_code) {
				AIPS_Ajax_Response::error($error_msg, 'invalid_ai_response', 500);
			}

			AIPS_Ajax_Response::error($error_msg, 'ai_generation_failed', 500);
		}

		$response = $result->get_data();
		if (!is_array($response)) {
			AIPS_Ajax_Response::error(__('AI response was not valid JSON.', 'ai-post-scheduler'), 'invalid_ai_response', 500);
		}

		$draft = $this->normalise_payload(array_merge($this->get_draft(), $this->prepare_ai_payload($response, $intake)));
		update_option($this->get_draft_option_name(), $draft, false);

		AIPS_Ajax_Response::success(array(
			'draft'   => $draft,
			'summary' => $this->build_summary($draft),
			'preview' => $this->build_ai_strategy_preview($draft, $intake, $response),
		), __('Campaign fields generated successfully.', 'ai-post-scheduler'));
	}

	/**
	 * Common AJAX guard.
	 */
	private function ajax_guard() {
		if (!check_ajax_referer('aips_ajax_nonce', 'nonce', false)) {
			AIPS_Ajax_Response::permission_denied();
		}

		if (!current_user_can('manage_options')) {
			AIPS_Ajax_Response::permission_denied();
		}
	}

	/**
	 * Map campaign WP_Error codes to HTTP status for AJAX responses.
	 *
	 * @param WP_Error $error Error object.
	 * @return int
	 */
	private function map_campaign_error_status($error) {
		$code = $error->get_error_code();

		if (in_array($code, array('invalid_campaign_id', 'delete_blocked'), true)) {
			return 400;
		}

		if ('campaign_not_found' === $code) {
			return 404;
		}

		return 500;
	}

	/**
	 * Get campaign ID from request.
	 *
	 * @return int
	 */
	private function get_campaign_id_from_request() {
		if (isset($_POST['campaign_id'])) {
			return absint($_POST['campaign_id']);
		}

		return 0;
	}

	/**
	 * Parse payload from request.
	 *
	 * @return array
	 */
	private function get_request_payload() {
		$payload = isset($_POST['payload']) ? wp_unslash($_POST['payload']) : array();
		if (is_string($payload)) {
			$decoded = json_decode($payload, true);
			$payload = is_array($decoded) ? $decoded : array();
		}

		return is_array($payload) ? $payload : array();
	}

	/**
	 * Parse AI intake payload from request.
	 *
	 * @return array{
	 *     topic_niche: string,
	 *     target_audience: string,
	 *     content_tone: string,
	 *     publishing_goal: string,
	 *     frequency: string,
	 *     post_type: string,
	 *     output_style: string
	 * }
	 */
	private function get_ai_intake_payload() {
		$intake = isset($_POST['intake']) ? wp_unslash($_POST['intake']) : array();
		if (is_string($intake)) {
			$decoded = json_decode($intake, true);
			$intake = is_array($decoded) ? $decoded : array();
		}

		$interval_calculator = new AIPS_Interval_Calculator();
		$frequency = isset($intake['frequency']) ? sanitize_key($intake['frequency']) : 'daily';
		if (!$interval_calculator->is_valid_frequency($frequency)) {
			$frequency = 'daily';
		}

		$output_style = isset($intake['output_style']) ? sanitize_key($intake['output_style']) : 'how_to_guide';
		$allowed_styles = $this->get_allowed_output_styles();
		if (!isset($allowed_styles[$output_style])) {
			$output_style = 'how_to_guide';
		}

		return array(
			'topic_niche'      => isset($intake['topic_niche']) ? sanitize_text_field($intake['topic_niche']) : '',
			'target_audience'  => isset($intake['target_audience']) ? sanitize_text_field($intake['target_audience']) : '',
			'content_tone'     => isset($intake['content_tone']) ? sanitize_text_field($intake['content_tone']) : '',
			'publishing_goal'  => isset($intake['publishing_goal']) ? sanitize_text_field($intake['publishing_goal']) : '',
			'frequency'        => $frequency,
			'post_type'        => $this->normalise_post_type($intake['post_type'] ?? 'post'),
			'output_style'     => $output_style,
		);
	}

	/**
	 * Prepare AI payload for wizard field normalization.
	 *
	 * @param array $response AI response payload.
	 * @param array $intake Intake payload.
	 * @return array
	 */
	private function prepare_ai_payload($response, $intake) {
		$fallback_campaign_name = !empty($intake['topic_niche'])
			? ucfirst($intake['topic_niche']) . ' Campaign'
			: __('Guided AI Setup Campaign', 'ai-post-scheduler');

		$fallback_prompt_template = sprintf(
			/* translators: %s campaign output style label */
			__('Write a high-quality article about {{topic}} with clear headings and practical examples. Use a %s format.', 'ai-post-scheduler'),
			$this->get_output_style_label($intake['output_style'] ?? 'how_to_guide')
		);

		$response = is_array($response) ? $response : array();

		return array(
			'campaign_name' => isset($response['campaign_name']) ? sanitize_text_field($response['campaign_name']) : $fallback_campaign_name,
			'content_goal' => isset($response['content_goal']) ? sanitize_textarea_field($response['content_goal']) : $intake['publishing_goal'],
			'post_type' => isset($response['post_type']) ? sanitize_key($response['post_type']) : $intake['post_type'],
			'template_mode' => 'custom',
			'template_id' => 0,
			'prompt_template' => $this->normalise_topic_placeholder(isset($response['prompt_template']) ? wp_kses_post($response['prompt_template']) : $fallback_prompt_template),
			'title_prompt' => AIPS_Subject_Run::migrate_title($this->normalise_topic_placeholder(isset($response['title_prompt']) ? sanitize_text_field($response['title_prompt']) : __('Create a concise, SEO-friendly title for an article about {{subject}}.', 'ai-post-scheduler'))),
			'campaign_mode' => isset($response['campaign_mode']) ? sanitize_key($response['campaign_mode']) : 'template',
			'review_policy' => isset($response['review_policy']) ? sanitize_key($response['review_policy']) : 'draft',
			'frequency' => isset($response['frequency']) ? sanitize_key($response['frequency']) : $intake['frequency'],
			'time_window_start' => isset($response['time_window_start']) ? sanitize_text_field($response['time_window_start']) : '',
			'time_window_end' => isset($response['time_window_end']) ? sanitize_text_field($response['time_window_end']) : '',
			'post_tags' => isset($response['post_tags']) ? sanitize_text_field($response['post_tags']) : sanitize_text_field($intake['topic_niche']),
			'post_category' => isset($response['post_category']) ? absint($response['post_category']) : 0,
			'is_active' => 1,
			'start_time' => AIPS_DateTime::now()->toDisplay('Y-m-d\TH:i'),
		);
	}

	/**
	 * Build strategy preview data for Guided AI Setup review.
	 *
	 * @param array $draft AI generated draft.
	 * @param array $intake Intake payload.
	 * @param array $response Raw AI response.
	 * @return array
	 */
	private function build_ai_strategy_preview($draft, $intake, $response) {
		$response = is_array($response) ? $response : array();
		$ideas = $this->normalise_preview_list($response['sample_article_ideas'] ?? array());
		$risks = $this->normalise_preview_list($response['risks_assumptions'] ?? array());

		if (empty($ideas)) {
			$ideas = array(
				sprintf(
					/* translators: %s campaign topic */
					__('Top beginner mistakes in %s', 'ai-post-scheduler'),
					!empty($intake['topic_niche']) ? $intake['topic_niche'] : __('this niche', 'ai-post-scheduler')
				),
				sprintf(
					/* translators: %s campaign topic */
					__('Step-by-step playbook for %s', 'ai-post-scheduler'),
					!empty($intake['topic_niche']) ? $intake['topic_niche'] : __('your audience', 'ai-post-scheduler')
				),
				sprintf(
					/* translators: %s campaign topic */
					__('How to measure ROI from %s content', 'ai-post-scheduler'),
					!empty($intake['topic_niche']) ? $intake['topic_niche'] : __('this strategy', 'ai-post-scheduler')
				),
			);
		}

		if (empty($risks)) {
			$risks = array(
				__('Assumes readers are early in their learning journey.', 'ai-post-scheduler'),
				__('May need niche examples tailored to your products/services.', 'ai-post-scheduler'),
			);
		}

		$frequency = sanitize_key($draft['frequency'] ?? $intake['frequency'] ?? 'daily');
		$intervals = (new AIPS_Interval_Calculator())->get_intervals();

		return array(
			'campaign_name' => sanitize_text_field($draft['campaign_name'] ?? ''),
			'audience' => sanitize_text_field($intake['target_audience'] ?? ''),
			'content_angle' => sanitize_textarea_field($draft['content_goal'] ?? $intake['publishing_goal'] ?? ''),
			'posting_cadence' => isset($intervals[$frequency]['display']) ? sanitize_text_field($intervals[$frequency]['display']) : sanitize_text_field($frequency),
			'recommended_tone' => sanitize_text_field($intake['content_tone'] ?? ''),
			'template_style' => $this->get_output_style_label($response['template_style'] ?? ($intake['output_style'] ?? 'how_to_guide')),
			'sample_article_ideas' => $ideas,
			'risks_assumptions' => $risks,
		);
	}

	/**
	 * Normalize preview list values to sanitized non-empty strings.
	 *
	 * @param mixed $value Raw preview list value.
	 * @return array
	 */
	private function normalise_preview_list($value) {
		if (is_string($value) && !empty($value)) {
			$value = preg_split('/\r\n|\r|\n/', $value);
		}

		if (!is_array($value)) {
			return array();
		}

		$value = array_map('sanitize_text_field', $value);
		$value = array_values(array_filter($value));

		return array_slice($value, 0, 5);
	}

	/**
	 * Normalize topic placeholder to {{topic}} regardless of what the AI returned.
	 *
	 * Converts common variants ([TOPIC], [topic], {{topic}}, {{TOPIC}}, {TOPIC})
	 * to the canonical lowercase double-curly-brace form used by the template processor.
	 *
	 * @param string $text Raw text from AI response or fallback.
	 * @return string
	 */
	private function normalise_topic_placeholder($text) {
		return preg_replace('/\[TOPIC\]|\[topic\]|\{\{TOPIC\}\}|\{\{topic\}\}|\{TOPIC\}/i', '{{topic}}', (string) $text);
	}

	/**
	 * Return allowed Guided AI Setup output styles.
	 *
	 * @return array
	 */
	private function get_allowed_output_styles() {
		return array(
			'educational_tutorial' => __('Educational/tutorial', 'ai-post-scheduler'),
			'listicle' => __('Listicle', 'ai-post-scheduler'),
			'comparison' => __('Comparison', 'ai-post-scheduler'),
			'how_to_guide' => __('How-to guide', 'ai-post-scheduler'),
			'opinion_editorial' => __('Opinion/editorial', 'ai-post-scheduler'),
			'faq_based' => __('FAQ-based', 'ai-post-scheduler'),
			'case_study_style' => __('Case-study style', 'ai-post-scheduler'),
			'news_analysis' => __('News analysis', 'ai-post-scheduler'),
		);
	}

	/**
	 * Resolve display label for an output style key.
	 *
	 * @param string $style Output style key.
	 * @return string
	 */
	private function get_output_style_label($style) {
		$style = sanitize_key($style);
		$styles = $this->get_allowed_output_styles();

		return isset($styles[$style]) ? $styles[$style] : $styles['how_to_guide'];
	}

	/**
	 * Resolve AI service dependency with fallback chain.
	 *
	 * Resolution order:
	 * 1) Explicitly injected $ai_service dependency
	 * 2) Container binding for AIPS_AI_Service_Interface
	 * 3) New AIPS_AI_Service instance
	 *
	 * @param AIPS_AI_Service_Interface|null $ai_service Optional injected AI service.
	 * @return AIPS_AI_Service_Interface
	 */
	private function resolve_ai_service($ai_service) {
		if ($ai_service instanceof AIPS_AI_Service_Interface) {
			return $ai_service;
		}

		$container = AIPS_Container::get_instance();
		$resolved = $container->makeIfExists(AIPS_AI_Service_Interface::class, function() {
			return new AIPS_AI_Service();
		});
		if ($resolved instanceof AIPS_AI_Service_Interface) {
			return $resolved;
		}

		return new AIPS_AI_Service();
	}

	/**
	 * Get current user draft.
	 *
	 * @return array
	 */
	private function get_draft() {
		$draft = get_option($this->get_draft_option_name(), array());
		return is_array($draft) ? $draft : array();
	}

	/**
	 * Get per-user draft option name.
	 *
	 * @return string
	 */
	private function get_draft_option_name() {
		return $this->draft_option . '_' . get_current_user_id();
	}

	/**
	 * Normalize wizard payload.
	 *
	 * @param array $payload Raw payload.
	 * @return array
	 */
	private function normalise_payload($payload) {
		$payload = is_array($payload) ? $payload : array();
		$default_status = $this->config->get_option('aips_default_post_status');

		$review_policy = isset($payload['review_policy']) ? sanitize_key($payload['review_policy']) : 'draft';
		$post_status = $this->post_status_for_review_policy($review_policy, $default_status);

		return array(
			'campaign_name'          => isset($payload['campaign_name']) ? sanitize_text_field($payload['campaign_name']) : '',
			'content_goal'           => isset($payload['content_goal']) ? sanitize_textarea_field($payload['content_goal']) : '',
			'post_type'              => $this->normalise_post_type($payload['post_type'] ?? 'post'),
			'template_mode'          => isset($payload['template_mode']) && 'existing' === $payload['template_mode'] ? 'existing' : 'custom',
			'template_id'            => isset($payload['template_id']) ? absint($payload['template_id']) : 0,
			'prompt_template'        => isset($payload['prompt_template']) ? wp_kses_post($payload['prompt_template']) : '',
			'title_prompt'           => AIPS_Subject_Run::migrate_title(isset($payload['title_prompt']) ? sanitize_text_field($payload['title_prompt']) : ''),
			'voice_id'               => isset($payload['voice_id']) ? absint($payload['voice_id']) : 0,
			'article_structure_id'   => isset($payload['article_structure_id']) ? absint($payload['article_structure_id']) : absint($this->config->get_option('aips_default_article_structure_id')),
			'rotation_pattern'       => isset($payload['rotation_pattern']) ? sanitize_key($payload['rotation_pattern']) : 'sequential',
			'author_id'              => isset($payload['author_id']) ? absint($payload['author_id']) : 0,
			'campaign_mode'          => isset($payload['campaign_mode']) ? sanitize_key($payload['campaign_mode']) : 'template',
			'post_type_rules'        => $this->normalise_post_type_rules($payload),
			'post_category'          => isset($payload['post_category']) ? absint($payload['post_category']) : absint($this->config->get_option('aips_default_category')),
			'post_tags'              => isset($payload['post_tags']) ? sanitize_text_field($payload['post_tags']) : '',
			'post_author'            => isset($payload['post_author']) ? absint($payload['post_author']) : absint($this->config->get_option('aips_default_post_author')),
			'frequency'              => isset($payload['frequency']) ? sanitize_key($payload['frequency']) : 'daily',
			'start_time'             => isset($payload['start_time']) ? sanitize_text_field($payload['start_time']) : AIPS_DateTime::now()->toDisplay('Y-m-d\TH:i'),
			'is_active'              => isset($payload['is_active']) ? absint($payload['is_active']) : 1,
			'time_window_start'      => isset($payload['time_window_start']) ? sanitize_text_field($payload['time_window_start']) : '',
			'time_window_end'        => isset($payload['time_window_end']) ? sanitize_text_field($payload['time_window_end']) : '',
			'day_preferences'        => $this->normalise_day_preferences($payload),
			'blackout_dates'         => isset($payload['blackout_dates']) ? sanitize_textarea_field($payload['blackout_dates']) : '',
			'season_end_date'        => isset($payload['season_end_date']) ? sanitize_text_field($payload['season_end_date']) : '',
			'review_policy'          => $review_policy,
			'post_status'            => $post_status,
		);
	}

	/**
	 * Validate full payload.
	 *
	 * @param array $payload Payload.
	 * @return array
	 */
	private function validate_payload($payload) {
		$errors = array();
		foreach (array('goal', 'template', 'defaults', 'schedule', 'review') as $step) {
			$errors = array_merge($errors, $this->validate_step($step, $payload));
		}

		return $errors;
	}

	/**
	 * Validate one wizard step.
	 *
	 * @param string $step Step key.
	 * @param array  $payload Payload.
	 * @return array
	 */
	private function validate_step($step, $payload) {
		$errors = array();

		if ($step === '' || 'goal' === $step) {
			if ($payload['campaign_name'] === '') {
				$errors['campaign_name'] = __('Campaign name is required.', 'ai-post-scheduler');
			}
			if ($payload['content_goal'] === '') {
				$errors['content_goal'] = __('Content goal is required.', 'ai-post-scheduler');
			}
			if (!$this->post_type_exists($payload['post_type'])) {
				$errors['post_type'] = __('Select a valid public post type.', 'ai-post-scheduler');
			}
		}

		if ($step === '' || 'template' === $step) {
			if ('existing' === $payload['template_mode']) {
				if (!$payload['template_id'] || !$this->template_repository->get_by_id($payload['template_id'])) {
					$errors['template_id'] = __('Select a valid template.', 'ai-post-scheduler');
				}
			} elseif ($payload['prompt_template'] === '') {
				$errors['prompt_template'] = __('Prompt template is required.', 'ai-post-scheduler');
			}
		}

		if ($step === '' || 'defaults' === $step) {
			if ($payload['post_author'] && !get_user_by('id', $payload['post_author'])) {
				$errors['post_author'] = __('Select a valid post author.', 'ai-post-scheduler');
			}
		}

		if ($step === '' || 'schedule' === $step) {
			$interval_calculator = new AIPS_Interval_Calculator();
			if (!$interval_calculator->is_valid_frequency($payload['frequency'])) {
				$errors['frequency'] = __('Select a valid cadence.', 'ai-post-scheduler');
			}
			if (strtotime($payload['start_time']) === false) {
				$errors['start_time'] = __('Select a valid start date and time.', 'ai-post-scheduler');
			}
		}

		if ($step === '' || 'review' === $step) {
			if (!in_array($payload['review_policy'], array('auto_publish', 'draft', 'approval'), true)) {
				$errors['review_policy'] = __('Select a valid review policy.', 'ai-post-scheduler');
			}
		}

		return $errors;
	}

	/**
	 * Build wizard summary payload.
	 *
	 * @param array $payload Payload.
	 * @return array
	 */
	private function build_summary($payload) {
		$template_label = __('New custom template', 'ai-post-scheduler');
		if (!empty($payload['template_id'])) {
			$template = $this->template_repository->get_by_id($payload['template_id']);
			if ($template) {
				$template_label = $template->name;
			}
		}

		$post_type_obj = get_post_type_object($payload['post_type']);

		return array(
			'campaign_name' => $payload['campaign_name'],
			'content_goal'  => $payload['content_goal'],
			'post_type'     => $post_type_obj ? $post_type_obj->labels->singular_name : $payload['post_type'],
			'template'      => $template_label,
			'frequency'     => $payload['frequency'],
			'start_time'    => $payload['start_time'],
			'review_policy' => $payload['review_policy'],
			'post_status'   => $payload['post_status'],
		);
	}

	/**
	 * Find schedule in unified list.
	 *
	 * @param int $schedule_id Schedule ID.
	 * @return array|null
	 */
	private function find_unified_schedule($schedule_id) {
		$schedules = $this->unified_schedule_service->get_all(AIPS_Unified_Schedule_Service::TYPE_TEMPLATE, false);
		foreach ($schedules as $schedule) {
			if (isset($schedule['id']) && (int) $schedule['id'] === (int) $schedule_id) {
				return $schedule;
			}
		}

		return null;
	}

	/**
	 * Resolve post status from review policy.
	 *
	 * @param string $review_policy Review policy.
	 * @param string $default_status Default status.
	 * @return string
	 */
	private function post_status_for_review_policy($review_policy, $default_status) {
		if ('auto_publish' === $review_policy) {
			return 'publish';
		}
		if ('approval' === $review_policy) {
			return 'pending';
		}

		return $default_status ?: 'draft';
	}

	/**
	 * Get supported post types.
	 *
	 * @return array
	 */
	private function get_supported_post_types() {
		$post_types = get_post_types(array('public' => true), 'objects');
		unset($post_types['attachment']);
		return $post_types;
	}

	/**
	 * Normalize post type.
	 *
	 * @param string $post_type Post type key.
	 * @return string
	 */
	private function normalise_post_type($post_type) {
		$post_type = sanitize_key((string) $post_type);
		return $this->post_type_exists($post_type) ? $post_type : 'post';
	}

	/**
	 * Normalize post type rules.
	 *
	 * @param array $payload Payload.
	 * @return string
	 */
	private function normalise_post_type_rules($payload) {
		if (!isset($payload['post_type_rules']) || !is_array($payload['post_type_rules'])) {
			return '';
		}

		$rules = array();
		foreach ($payload['post_type_rules'] as $rule) {
			if (!is_array($rule)) {
				continue;
			}

			$post_type = isset($rule['post_type']) ? sanitize_key($rule['post_type']) : '';
			if (!$this->post_type_exists($post_type)) {
				continue;
			}

			$rules[] = array(
				'post_type'       => $post_type,
				'quantity'        => isset($rule['quantity']) ? absint($rule['quantity']) : 1,
				'prompt_override' => isset($rule['prompt_override']) ? sanitize_text_field($rule['prompt_override']) : '',
			);
		}

		return !empty($rules) ? wp_json_encode($rules) : '';
	}

	/**
	 * Normalize day preferences.
	 *
	 * @param array $payload Payload.
	 * @return string
	 */
	private function normalise_day_preferences($payload) {
		if (!isset($payload['day_preferences']) || !is_array($payload['day_preferences'])) {
			return '';
		}

		$valid_days = array();
		foreach ($payload['day_preferences'] as $day) {
			$day = absint($day);
			if ($day >= 1 && $day <= 7) {
				$valid_days[] = $day;
			}
		}

		return !empty($valid_days) ? implode(',', $valid_days) : '';
	}

	/**
	 * Normalize season end date to timestamp.
	 *
	 * @param string $date_string Input date string.
	 * @return int
	 */
	private function normalise_season_end_date($date_string) {
		if (empty($date_string)) {
			return 0;
		}

		$timestamp = strtotime($date_string);
		return $timestamp !== false ? $timestamp : 0;
	}

	/**
	 * Validate post type existence.
	 *
	 * @param string $post_type Post type key.
	 * @return bool
	 */
	private function post_type_exists($post_type) {
		$post_type_obj = get_post_type_object($post_type);
		return $post_type_obj && !empty($post_type_obj->public) && 'attachment' !== $post_type;
	}
}

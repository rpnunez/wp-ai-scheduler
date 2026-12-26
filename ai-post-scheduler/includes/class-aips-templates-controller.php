<?php
if (!defined('ABSPATH')) {
    exit;
}

class AIPS_Templates_Controller {

    private $templates;
	private $voices_repository;

	public function __construct($templates = null, $voices_repository = null) {
        $this->templates = $templates ?: new AIPS_Templates();
		$this->voices_repository = $voices_repository ?: new AIPS_Voices_Repository();

        add_action('wp_ajax_aips_save_template', array($this, 'ajax_save_template'));
        add_action('wp_ajax_aips_delete_template', array($this, 'ajax_delete_template'));
        add_action('wp_ajax_aips_get_template', array($this, 'ajax_get_template'));
        add_action('wp_ajax_aips_test_template', array($this, 'ajax_test_template'));
        add_action('wp_ajax_aips_clone_template', array($this, 'ajax_clone_template'));
        add_action('wp_ajax_aips_preview_template_prompts', array($this, 'ajax_preview_template_prompts'));
    }

    /**
     * Record a template-level lifecycle notice when runs will be sliced.
     *
     * @param int    $template_id   Template ID.
     * @param string $template_name Template name.
     * @param int    $post_quantity Configured posts per run.
     * @return array<string, int|string>|null Notice payload for UI toast, or null.
     */
    private function maybe_log_template_slicing_notice($template_id, $template_name, $post_quantity) {
        $post_quantity = max(1, absint($post_quantity));
        $batch_service = new AIPS_Batch_Queue_Service();
        $threshold     = $batch_service->get_large_batch_threshold();

        if ($post_quantity <= $threshold) {
            return null;
        }

        $config      = $batch_service->calculate_config($post_quantity);
        $slice_count = isset($config['num_batches']) ? max(1, absint($config['num_batches'])) : 1;
        $notice_message = sprintf(
            /* translators: 1: configured quantity, 2: threshold, 3: slice count */
            __('This template is configured for %1$d posts. With threshold %2$d, runs will be split into %3$d slices.', 'ai-post-scheduler'),
            $post_quantity,
            $threshold,
            $slice_count
        );

        $history_service = new AIPS_History_Service();
        $history = $history_service->create('template_lifecycle', array(
            'template_id'     => absint($template_id),
            'creation_method' => 'template_lifecycle',
            'user_id'         => get_current_user_id(),
            'source'          => 'manual_ui',
        ));

        if (!$history) {
            return null;
        }

        $history->record(
            'activity',
            sprintf(
                /* translators: 1: template name, 2: post quantity, 3: threshold, 4: slice count */
                __('Template "%1$s" saved with %2$d posts per run. Quantities above threshold (%3$d) will be split into %4$d slices at runtime.', 'ai-post-scheduler'),
                $template_name,
                $post_quantity,
                $threshold,
                $slice_count
            ),
            array(
                'event_type'   => 'template_slicing_notice',
                'event_status' => 'success',
            ),
            null,
            array(
                'template_id'   => absint($template_id),
                'post_quantity' => $post_quantity,
                'threshold'     => $threshold,
                'slice_count'   => $slice_count,
            )
        );

        $history->complete_success();

        return array(
            'message'       => $notice_message,
            'slice_count'   => $slice_count,
            'threshold'     => $threshold,
            'post_quantity' => $post_quantity,
        );
    }

    /**
     * Record a template create/update/delete/clone in History.
     *
     * @param string               $event_type  AIPS_History_Event_Type template constant.
     * @param int                  $template_id Template ID.
     * @param string               $name        Template name (may be empty).
     * @param bool                 $success     Whether the operation succeeded.
     * @param array<string,mixed>  $extra       Extra context stored with the event.
     * @return void
     */
    private function record_template_event($event_type, $template_id, $name, $success, array $extra = array()) {
        $verbs = array(
            AIPS_History_Event_Type::TEMPLATE_CREATED => array(__('created', 'ai-post-scheduler'), __('create', 'ai-post-scheduler')),
            AIPS_History_Event_Type::TEMPLATE_UPDATED => array(__('updated', 'ai-post-scheduler'), __('update', 'ai-post-scheduler')),
            AIPS_History_Event_Type::TEMPLATE_DELETED => array(__('deleted', 'ai-post-scheduler'), __('delete', 'ai-post-scheduler')),
            AIPS_History_Event_Type::TEMPLATE_CLONED  => array(__('cloned', 'ai-post-scheduler'), __('clone', 'ai-post-scheduler')),
        );
        $verb = isset($verbs[$event_type]) ? $verbs[$event_type] : array($event_type, $event_type);

        AIPS_History_Event_Recorder::instance()->record_entity_change(
            $event_type,
            'template_lifecycle',
            AIPS_History_Subject::TYPE_TEMPLATE,
            $template_id,
            $name,
            $success,
            __('Template', 'ai-post-scheduler'),
            $verb[0],
            $verb[1],
            array_merge(array('template_name' => $name), $extra)
        );
    }

    public function ajax_save_template() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $generate_featured_image = isset($_POST['generate_featured_image']) ? $_POST['generate_featured_image'] : 0;

        $data = array(
            'id' => isset($_POST['template_id']) ? absint($_POST['template_id']) : 0,
            'name' => isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '',
            'description' => isset($_POST['description']) ? sanitize_textarea_field(wp_unslash($_POST['description'])) : '',
            'prompt_template' => isset($_POST['prompt_template']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['prompt_template'])) : '',
			'subject_prompt' => AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['subject_prompt'] ?? '')),
			'subject_policy' => AIPS_Subject_Run::clean(wp_unslash($_POST['subject_policy'] ?? array())),
            'title_prompt' => isset($_POST['title_prompt']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['title_prompt']), true) : '',
            'voice_id' => isset($_POST['voice_id']) ? absint($_POST['voice_id']) : 0,
            'post_quantity' => isset($_POST['post_quantity']) ? absint($_POST['post_quantity']) : 1,
            'image_prompt' => isset($_POST['image_prompt']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['image_prompt'])) : '',
            'generate_featured_image' => $this->normalize_boolean_flag($generate_featured_image),
            'featured_image_source' => (new AIPS_Post_Images_Service())->normalize_source(isset($_POST['featured_image_source']) ? wp_unslash($_POST['featured_image_source']) : 'ai_prompt'),
            'featured_image_unsplash_keywords' => isset($_POST['featured_image_unsplash_keywords']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['featured_image_unsplash_keywords'])) : '',
            'featured_image_media_ids' => isset($_POST['featured_image_media_ids']) ? sanitize_text_field(wp_unslash($_POST['featured_image_media_ids'])) : '',
            'generate_slug' => isset($_POST['generate_slug']) ? $this->normalize_boolean_flag($_POST['generate_slug']) : 0,
            'slug_prompt' => isset($_POST['slug_prompt']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['slug_prompt'])) : '',
            'post_status' => isset($_POST['post_status']) ? sanitize_text_field(wp_unslash($_POST['post_status'])) : 'draft',
            'post_category' => $this->extract_post_categories( isset($_POST['post_category']) ? $_POST['post_category'] : null ),
            'post_tags' => isset($_POST['post_tags']) ? sanitize_text_field(wp_unslash($_POST['post_tags'])) : '',
            'post_author' => isset($_POST['post_author']) ? absint($_POST['post_author']) : get_current_user_id(),
            'include_sources' => isset($_POST['include_sources']) && filter_var(wp_unslash($_POST['include_sources']), FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'affiliate_links_enabled' => isset($_POST['affiliate_links_enabled']) && filter_var(wp_unslash($_POST['affiliate_links_enabled']), FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'affiliate_link_override_id' => isset($_POST['affiliate_link_override_id']) ? absint($_POST['affiliate_link_override_id']) : 0,
            'source_group_ids' => isset($_POST['source_group_ids']) && is_array($_POST['source_group_ids'])
                ? wp_json_encode(array_map('absint', $_POST['source_group_ids']))
                : wp_json_encode(array()),
            'is_active' => isset($_POST['is_active']) ? (filter_var(wp_unslash($_POST['is_active']), FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : 1,
        );

        if ($data['include_sources'] && empty(array_filter(json_decode($data['source_group_ids'], true)))) {
            AIPS_Ajax_Response::error(__('Select at least one source group when sources are enabled.', 'ai-post-scheduler'));
        }

        if (isset($_POST['ad_slot_profile_id'])) {
            $data['ad_slot_profile_id'] = absint($_POST['ad_slot_profile_id']);
        }

        // Content sections are only written when the form sends them, so
        // older clients keep a template's saved settings.
        if (isset($_POST['content_sections'])) {
            $data['content_sections'] = AIPS_Content_Sections::from_request($_POST['content_sections']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalised to known keys.
        }

        // post_type is write-once: only honor it when creating a new template
        // (no template_id yet). Existing templates ignore any post_type sent
        // with the request — see AIPS_Template_Repository::update().
        if (!$data['id'] && isset($_POST['post_type'])) {
            $data['post_type'] = sanitize_key(wp_unslash($_POST['post_type']));
        }

		if (AIPS_Subject_Run::circular($data['subject_prompt'], $data['title_prompt'])) {
			AIPS_Ajax_Response::error(__('Remove subject and title references from Subject Prompt. In Title Prompt use {{subject}} instead of {{topic}} or {{title}}.', 'ai-post-scheduler'));
		}
		// Older clients omit the controls. Explicit blanks still reset to inheritance.
		if ($data['id']) {
			foreach (array('subject_prompt', 'subject_policy', 'generate_slug', 'slug_prompt') as $field) {
				if (!isset($_POST[$field])) {
					unset($data[$field]);
				}
			}
		}
        if (empty(trim($data['name'])) || empty(trim($data['prompt_template']))) {
            AIPS_Ajax_Response::error(__('Name and prompt template are required.', 'ai-post-scheduler'));
        }

        if (mb_strlen($data['name']) > 255) {
            AIPS_Ajax_Response::error(__('Template name cannot exceed 255 characters.', 'ai-post-scheduler'));
        }

        if ($data['post_quantity'] < 1) {
            $data['post_quantity'] = 1;
        }

        // A draft may be incomplete; an active template would hold every post back as a draft.
        if ($data['is_active'] && $data['generate_featured_image']) {
            if ('unsplash' === $data['featured_image_source'] && '' === trim($data['featured_image_unsplash_keywords'])) {
                AIPS_Ajax_Response::error(__('Enter Unsplash keywords for the featured image, or choose another image source.', 'ai-post-scheduler'));
            }
            if ('media_library' === $data['featured_image_source'] && !array_filter(array_map('absint', explode(',', $data['featured_image_media_ids'])))) {
                AIPS_Ajax_Response::error(__('Select at least one Media Library image for the featured image, or choose another image source.', 'ai-post-scheduler'));
            }
        }

        // A dropdown with nothing selected posts an empty value; never store that.
        $data['post_status'] = sanitize_key($data['post_status']);
        if (!in_array($data['post_status'], get_post_stati(), true)) {
            $data['post_status'] = 'draft';
        }
        if (!$data['post_author']) {
            $data['post_author'] = get_current_user_id();
        }

        $id = $this->templates->save($data);

        if ($id) {
            $post_images_repo = new AIPS_Post_Images_Repository();
            $submitted_post_images = isset($_POST['template_post_images']) ? $_POST['template_post_images'] : (isset($_POST['post_images']) ? $_POST['post_images'] : array());
            $template_post_images = (new AIPS_Post_Images_Service())->normalize_submitted_rows($submitted_post_images);
            $post_images_repo->sync_for_entity('template', $id, $template_post_images, 'content');

            $slicing_notice = $this->maybe_log_template_slicing_notice($id, $data['name'], $data['post_quantity']);

            $this->record_template_event($data['id'] ? AIPS_History_Event_Type::TEMPLATE_UPDATED : AIPS_History_Event_Type::TEMPLATE_CREATED, absint($id), $data['name'], true);

            do_action('aips_template_changed', array(
                'action'        => $data['id'] ? 'updated' : 'created',
                'template_id'   => absint($id),
                'template_name' => $data['name'],
                'user_id'       => get_current_user_id(),
            ));

            $waiting         = ($data['id'] && empty($data['is_active'])) ? count($this->templates->get_dependent_schedule_ids($id)) : 0;
            $schedule_notice = $waiting > 0 ? sprintf(
                /* translators: %d: number of schedules */
                _n('%d active schedule uses this template and will not run while the template is inactive.', '%d active schedules use this template and will not run while the template is inactive.', $waiting, 'ai-post-scheduler'),
                $waiting
            ) : '';

            AIPS_Ajax_Response::success(array(
                'message' => __('Template saved successfully.', 'ai-post-scheduler'),
                'template_id' => $id,
                'slicing_notice' => $slicing_notice,
                'schedule_notice' => $schedule_notice,
            ));
        } else {
            $this->record_template_event($data['id'] ? AIPS_History_Event_Type::TEMPLATE_UPDATED : AIPS_History_Event_Type::TEMPLATE_CREATED, absint($data['id']), $data['name'], false);
            AIPS_Ajax_Response::error(__('Failed to save template.', 'ai-post-scheduler'));
        }
    }

    public function ajax_delete_template() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $id = isset($_POST['template_id']) ? absint($_POST['template_id']) : 0;

        if ($id <= 0) {
            AIPS_Ajax_Response::error(__('Invalid template ID.', 'ai-post-scheduler'));
        }

        $template       = $this->templates->get($id);
        $schedule_count = count($this->templates->get_dependent_schedule_ids($id));

        if ($this->templates->delete($id)) {
            (new AIPS_Post_Images_Repository())->delete_for_entity('template', $id);
            if (class_exists('AIPS_Campaigns_Repository')) {
                $campaigns_repo = AIPS_Campaigns_Repository::instance();
                foreach ($campaigns_repo->get_campaign_ids_by_template($id) as $cid) {
                    $campaigns_repo->unlink_template((int) $cid, $id);
                }
            }

            $this->record_template_event(AIPS_History_Event_Type::TEMPLATE_DELETED, $id, ($template && !empty($template->name)) ? (string) $template->name : '', true);

            do_action('aips_template_changed', array(
                'action'        => 'deleted',
                'template_id'   => $id,
                'template_name' => ($template && !empty($template->name)) ? $template->name : __('Template', 'ai-post-scheduler'),
                'user_id'       => get_current_user_id(),
            ));

            $message = __('Template deleted successfully.', 'ai-post-scheduler');
            if ($schedule_count > 0) {
                $message .= ' ' . sprintf(
                    /* translators: %d: number of schedules */
                    _n('%d schedule that used it was paused.', '%d schedules that used it were paused.', $schedule_count, 'ai-post-scheduler'),
                    $schedule_count
                );
            }
            AIPS_Ajax_Response::success(array('paused_schedules' => $schedule_count), $message);
        } else {
            $this->record_template_event(AIPS_History_Event_Type::TEMPLATE_DELETED, $id, ($template && !empty($template->name)) ? (string) $template->name : '', false);
            AIPS_Ajax_Response::error(__('Failed to delete template.', 'ai-post-scheduler'));
        }
    }

    public function ajax_get_template() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $id = isset($_POST['template_id']) ? absint($_POST['template_id']) : 0;

        if ($id <= 0) {
            AIPS_Ajax_Response::error(__('Invalid template ID.', 'ai-post-scheduler'));
        }

        $template = $this->templates->get($id);

        if ($template) {
			$template->post_author_name = '';
			$author = !empty($template->post_author) ? get_userdata((int) $template->post_author) : false;
			if ($author) {
				$template->post_author_name = (string) $author->display_name;
			}
			$template->voice_name = '';
			if (!empty($template->voice_id)) {
				$voice = $this->voices_repository->get_by_id((int) $template->voice_id);
				if ($voice) {
					$template->voice_name = (string) $voice->name;
				}
			}
            $post_images_repo = new AIPS_Post_Images_Repository();
            $template->post_images = $post_images_repo->get_content_images_for_entity('template', $id);
            AIPS_Ajax_Response::success(array('template' => $template));
        } else {
            AIPS_Ajax_Response::error(__('Template not found.', 'ai-post-scheduler'));
        }
    }

    public function ajax_clone_template() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $id = isset($_POST['template_id']) ? absint($_POST['template_id']) : 0;

        if ($id <= 0) {
            AIPS_Ajax_Response::error(__('Invalid template ID.', 'ai-post-scheduler'));
        }

        $template = $this->templates->get($id);

        if (!$template) {
            AIPS_Ajax_Response::error(__('Template not found.', 'ai-post-scheduler'));
        }

        $new_data = array(
            'name' => $template->name . ' ' . __('(Copy)', 'ai-post-scheduler'),
            'description' => isset($template->description) ? $template->description : '',
            'prompt_template' => $template->prompt_template,
			'subject_prompt' => $template->subject_prompt ?? '',
			'subject_policy' => $template->subject_policy ?? '',
            'title_prompt' => $template->title_prompt,
            'voice_id' => $template->voice_id,
            'post_quantity' => $template->post_quantity,
            'image_prompt' => $template->image_prompt,
            'generate_featured_image' => $template->generate_featured_image,
            'featured_image_source' => $template->featured_image_source,
            'featured_image_unsplash_keywords' => $template->featured_image_unsplash_keywords,
            'featured_image_media_ids' => $template->featured_image_media_ids,
            'generate_slug' => isset($template->generate_slug) ? $template->generate_slug : 0,
            'slug_prompt' => isset($template->slug_prompt) ? $template->slug_prompt : '',
            'post_status' => $template->post_status,
            'post_type' => isset($template->post_type) ? $template->post_type : 'post',
            'post_category' => $template->post_category,
            'post_tags' => $template->post_tags,
            'post_author' => $template->post_author,
            'include_sources' => isset($template->include_sources) ? $template->include_sources : 0,
            'affiliate_links_enabled' => isset($template->affiliate_links_enabled) ? $template->affiliate_links_enabled : 0,
            'affiliate_link_override_id' => isset($template->affiliate_link_override_id) ? $template->affiliate_link_override_id : 0,
            'ad_slot_profile_id' => isset($template->ad_slot_profile_id) ? absint($template->ad_slot_profile_id) : 0,
            'content_sections' => AIPS_Content_Sections::to_json(isset($template->content_sections) ? $template->content_sections : null),
            'source_group_ids' => isset($template->source_group_ids) ? $template->source_group_ids : wp_json_encode(array()),
            'is_active' => $template->is_active,
        );

        $new_id = $this->templates->save($new_data);

        if ($new_id) {
            $mappings_repo = new AIPS_Integration_Mappings_Repository();
            $mappings_repo->clone_template_mappings($id, $new_id);

            $post_images_repo = new AIPS_Post_Images_Repository();
            $post_images_repo->clone_for_entity('template', $id, 'template', $new_id);

            if (class_exists('AIPS_Campaigns_Repository')) {
                $campaigns_repo = AIPS_Campaigns_Repository::instance();
                $campaign_links = $campaigns_repo->get_campaign_links_by_template($id);
                if (!empty($campaign_links)) {
                    foreach ($campaign_links as $link) {
                        $overrides = !empty($link->overrides) ? json_decode($link->overrides, true) : array();
                        $campaigns_repo->link_template(
                            (int) $link->campaign_id,
                            (int) $new_id,
                            is_array($overrides) ? $overrides : array(),
                            isset($link->sort_order) ? (int) $link->sort_order : 0
                        );
                    }
                }
            }

            $this->record_template_event(AIPS_History_Event_Type::TEMPLATE_CLONED, absint($new_id), $new_data['name'], true, array('cloned_from' => $id));

            do_action('aips_template_changed', array(
                'action'        => 'cloned',
                'template_id'   => absint($new_id),
                'template_name' => $new_data['name'],
                'user_id'       => get_current_user_id(),
            ));

            AIPS_Ajax_Response::success(array(
                'message' => __('Template cloned successfully.', 'ai-post-scheduler'),
                'template_id' => $new_id
            ));
        } else {
            $this->record_template_event(AIPS_History_Event_Type::TEMPLATE_CLONED, $id, $new_data['name'], false, array('cloned_from' => $id));
            AIPS_Ajax_Response::error(__('Failed to clone template.', 'ai-post-scheduler'));
        }
    }

    public function ajax_test_template() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $generate_featured_image = isset($_POST['generate_featured_image']) ? $_POST['generate_featured_image'] : 0;

        // Collect template data from POST
        $data = array(
            'id' => isset($_POST['template_id']) ? absint($_POST['template_id']) : 0,
            'name' => isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : 'Test Template',
            'description' => isset($_POST['description']) ? sanitize_textarea_field(wp_unslash($_POST['description'])) : '',
            'prompt_template' => isset($_POST['prompt_template']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['prompt_template'])) : '',
			'subject_prompt' => AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['subject_prompt'] ?? '')),
			'subject_policy' => AIPS_Subject_Run::clean(wp_unslash($_POST['subject_policy'] ?? array())),
            'title_prompt' => isset($_POST['title_prompt']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['title_prompt']), true) : '',
            'voice_id' => isset($_POST['voice_id']) ? absint($_POST['voice_id']) : 0,
            'article_structure_id' => isset($_POST['article_structure_id']) ? absint($_POST['article_structure_id']) : 0,
            'post_quantity' => 1,
            'image_prompt' => isset($_POST['image_prompt']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['image_prompt'])) : '',
            'generate_featured_image' => $this->normalize_boolean_flag($generate_featured_image),
            'generate_slug' => isset($_POST['generate_slug']) ? $this->normalize_boolean_flag($_POST['generate_slug']) : 0,
            'slug_prompt' => isset($_POST['slug_prompt']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['slug_prompt'])) : '',
            'featured_image_source' => isset($_POST['featured_image_source']) ? sanitize_text_field(wp_unslash($_POST['featured_image_source'])) : 'ai_prompt',
            'featured_image_unsplash_keywords' => isset($_POST['featured_image_unsplash_keywords']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['featured_image_unsplash_keywords'])) : '',
            'featured_image_media_ids' => isset($_POST['featured_image_media_ids']) ? sanitize_text_field(wp_unslash($_POST['featured_image_media_ids'])) : '',
            'post_status' => isset($_POST['post_status']) ? sanitize_text_field(wp_unslash($_POST['post_status'])) : 'draft',
            'post_category' => $this->extract_post_categories( isset($_POST['post_category']) ? $_POST['post_category'] : null ),
            'post_tags' => isset($_POST['post_tags']) ? sanitize_text_field(wp_unslash($_POST['post_tags'])) : '',
            'post_author' => isset($_POST['post_author']) ? absint($_POST['post_author']) : get_current_user_id(),
            'include_sources' => isset($_POST['include_sources']) && filter_var(wp_unslash($_POST['include_sources']), FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'source_group_ids' => isset($_POST['source_group_ids']) && is_array($_POST['source_group_ids'])
                ? wp_json_encode(array_map('absint', $_POST['source_group_ids']))
                : wp_json_encode(array()),
            'affiliate_links_enabled' => isset($_POST['affiliate_links_enabled']) && filter_var(wp_unslash($_POST['affiliate_links_enabled']), FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'affiliate_link_override_id' => isset($_POST['affiliate_link_override_id']) ? absint($_POST['affiliate_link_override_id']) : 0,
            'ad_slot_profile_id' => isset($_POST['ad_slot_profile_id']) ? absint($_POST['ad_slot_profile_id']) : 0,
            'content_sections' => AIPS_Content_Sections::from_request(isset($_POST['content_sections']) ? $_POST['content_sections'] : null), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalised to known keys.
        );

        if (empty(trim($data['prompt_template']))) {
            AIPS_Ajax_Response::error(__('Prompt template is required.', 'ai-post-scheduler'));
        }

        if (mb_strlen($data['name']) > 255) {
            AIPS_Ajax_Response::error(__('Template name cannot exceed 255 characters.', 'ai-post-scheduler'));
        }

        $raw_post_images = null;
        if (isset($_POST['post_images'])) {
            $raw_post_images = is_string($_POST['post_images']) ? json_decode(wp_unslash($_POST['post_images']), true) : $_POST['post_images'];
        } elseif (isset($_POST['template_post_images'])) {
            $raw_post_images = is_string($_POST['template_post_images']) ? json_decode(wp_unslash($_POST['template_post_images']), true) : $_POST['template_post_images'];
        }
        if (is_array($raw_post_images)) {
            $data['post_images'] = $raw_post_images;
        }

        // Convert to object for context
        $template = (object) $data;

        // Get voice if selected
        $voice = null;
        if ($template->voice_id) {
            $prompt_builder = new AIPS_Prompt_Builder();
            $voice = $prompt_builder->get_voice($template->voice_id);
        }

        // Create context
        $context = new AIPS_Template_Context($template, $voice, null, 'preview');

        $generator = new AIPS_Generator();
        $result = $generator->generate_preview($context);

        if (is_wp_error($result)) {
            AIPS_Ajax_Response::error(array('message' => $result->get_error_message()));
        }

        AIPS_Ajax_Response::success(array(
            'result' => $result,
            'message' => __('Test generation successful.', 'ai-post-scheduler')
        ));
    }

    /**
     * Preview the prompts that will be generated for a template.
     *
     * This endpoint processes the template configuration and returns the actual prompts
     * that would be sent to the AI service, including voice and article structure integration.
     *
     * Uses AIPS_Prompt_Builder to ensure consistency with actual generation.
     *
     * @since 1.7.0
     */
    public function ajax_preview_template_prompts() {
        if ( ! check_ajax_referer('aips_ajax_nonce', 'nonce', false) ) {
            AIPS_Ajax_Response::error(__('Invalid nonce.', 'ai-post-scheduler'));
        }

        if (!current_user_can('manage_options')) {
            AIPS_Ajax_Response::permission_denied();
        }

        $generate_featured_image = isset($_POST['generate_featured_image']) ? $_POST['generate_featured_image'] : 0;

        // Collect template data from POST
        $template_data = (object) array(
            'prompt_template' => isset($_POST['prompt_template']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['prompt_template'])) : '',
			'subject_prompt' => AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['subject_prompt'] ?? '')),
			'subject_policy' => AIPS_Subject_Run::clean(wp_unslash($_POST['subject_policy'] ?? array())),
            'title_prompt' => isset($_POST['title_prompt']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['title_prompt']), true) : '',
            'voice_id' => isset($_POST['voice_id']) ? absint($_POST['voice_id']) : 0,
            'article_structure_id' => isset($_POST['article_structure_id']) ? absint($_POST['article_structure_id']) : 0,
            'image_prompt' => isset($_POST['image_prompt']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['image_prompt'])) : '',
            'generate_featured_image' => $this->normalize_boolean_flag($generate_featured_image),
            'generate_slug' => isset($_POST['generate_slug']) ? $this->normalize_boolean_flag($_POST['generate_slug']) : 0,
            'slug_prompt' => isset($_POST['slug_prompt']) ? AIPS_Utilities::sanitize_prompt(wp_unslash($_POST['slug_prompt'])) : '',
            'featured_image_source' => isset($_POST['featured_image_source']) ? sanitize_text_field(wp_unslash($_POST['featured_image_source'])) : 'ai_prompt',
            'include_sources' => isset($_POST['include_sources']) && filter_var(wp_unslash($_POST['include_sources']), FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'affiliate_links_enabled' => isset($_POST['affiliate_links_enabled']) && filter_var(wp_unslash($_POST['affiliate_links_enabled']), FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'affiliate_link_override_id' => isset($_POST['affiliate_link_override_id']) ? absint($_POST['affiliate_link_override_id']) : 0,
            'ad_slot_profile_id' => isset($_POST['ad_slot_profile_id']) ? absint($_POST['ad_slot_profile_id']) : 0,
            'content_sections' => AIPS_Content_Sections::from_request(isset($_POST['content_sections']) ? $_POST['content_sections'] : null), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalised to known keys.
            'source_group_ids' => isset($_POST['source_group_ids']) && is_array($_POST['source_group_ids'])
                ? wp_json_encode(array_map('absint', $_POST['source_group_ids']))
                : wp_json_encode(array()),
        );

        if (empty(trim($template_data->prompt_template))) {
            AIPS_Ajax_Response::error(__('Please enter a content prompt to generate the preview.', 'ai-post-scheduler'));
        }

        // Use Prompt Builder to build all prompts
        $prompt_builder = new AIPS_Prompt_Builder();

        // Get voice if selected
        $voice = $prompt_builder->get_voice($template_data->voice_id);

        $sample_topic = 'Example Topic';

		$preview_context = new AIPS_Template_Context($template_data, $voice, $sample_topic);
		$run = new AIPS_Subject_Run();
		$run->subject = $sample_topic;
		$run->title = __('Example generated headline', 'ai-post-scheduler');
		$run->enter();
		try {
			$content_prompt = $prompt_builder->get_post_content_builder()->build($preview_context);
			$title_processor = new AIPS_Template_Processor();
			$title_prompt = (new AIPS_Prompt_Builder_Post_Metadata($title_processor))->resolve_title_instructions($preview_context, $sample_topic);
			$title_prompt = $title_processor->process(AIPS_Subject_Run::migrate_title($title_prompt), $sample_topic);
			$sample_content = '[Generated article content would appear here]';
			$excerpt_prompt = $prompt_builder->get_post_excerpt_builder()->build($run->title, $sample_content, $voice, $sample_topic);
			$image_prompt_processed = $prompt_builder->get_post_featured_image_builder()->build($template_data, $sample_topic);
		} finally {
			$run->leave();
		}

        // Get voice name if applicable
        $voice_name = '';
        if ($voice && isset($voice->name)) {
            $voice_name = $voice->name;
        }

        // Get article structure name if applicable
        $structure_name = '';
        if (isset($template_data->article_structure_id) && $template_data->article_structure_id > 0) {
            $structure_manager = new AIPS_Article_Structure_Manager();
            $structure = $structure_manager->get_structure($template_data->article_structure_id);
            if ($structure && !is_wp_error($structure) && isset($structure['name'])) {
                $structure_name = $structure['name'];
            }
        }

        $result = array(
            'prompts' => array(
                'content' => $content_prompt,
                'title' => $title_prompt,
                'excerpt' => $excerpt_prompt,
                'image' => $image_prompt_processed,
            ),
            'metadata' => array(
                'voice' => $voice_name,
                'article_structure' => $structure_name,
                'sample_topic' => $sample_topic,
                'include_sources' => !empty($template_data->include_sources),
                'sources_selection' => $prompt_builder->get_post_content_builder()->get_sources_selection(),
            ),
        );

        AIPS_Ajax_Response::success($result);
    }

    /**
     * Normalize checkbox/radio-like values to an integer flag for persistence.
     *
     * @param mixed $value Raw request value.
     * @return int 1 when enabled, 0 when disabled.
     */
    private function normalize_boolean_flag($value) {
        if (is_array($value)) {
            $value = reset($value);
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    }

    /**
     * Extract and sanitise the post_category array from a POST superglobal value.
     *
     * Accepts a PHP array (multi-select submit) or a scalar integer string (legacy
     * single-value submit) and always returns an array of positive int term IDs.
     *
     * @param mixed $raw Raw $_POST['post_category'] value.
     * @return array<int>
     */
    private function extract_post_categories( $raw ): array {
        if ( is_array( $raw ) ) {
            return array_values( array_filter( array_map( 'intval', $raw ), static function ( $id ) {
                return $id > 0;
            } ) );
        }
        $single = intval( $raw );
        return $single > 0 ? array( $single ) : array();
    }
}

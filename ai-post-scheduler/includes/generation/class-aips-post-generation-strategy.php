<?php
/**
 * Post Generation Strategy
 *
 * Implements AIPS_Generation_Strategy_Interface for WordPress post creation,
 * coordinating the 6 lifecycle stages (Content, Metadata, Persistence, Media,
 * Integrations, Finalization) through registered Post Components.
 *
 * @package AI_Post_Scheduler
 * @since   3.7.25
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Post_Generation_Strategy
 */
class AIPS_Post_Generation_Strategy implements AIPS_Pipeline_Executable_Strategy_Interface {

	/**
	 * @var AIPS_Generation_Component_Registry
	 */
	private $registry;

	/**
	 * @var AIPS_Generator
	 */
	private $generator;

	/**
	 * @var AIPS_Post_Manager
	 */
	private $post_manager;

	/**
	 * @var AIPS_History_Service_Interface
	 */
	private $history_service;

	/**
	 * @var AIPS_Logger_Interface
	 */
	private $logger;

	/**
	 * Logger for finalization warnings (status downgrade/release failures).
	 *
	 * @var AIPS_Logger_Interface
	 */
	private $generation_logger;

	/**
	 * @var AIPS_Template_Processor
	 */
	private $template_processor;

	/**
	 * Last WP_Error encountered during a failed run, preserved for legacy proxy callers.
	 *
	 * @var WP_Error|null
	 */
	private $last_error = null;

	/**
	 * Constructor.
	 *
	 * @param AIPS_Generation_Component_Registry|null $registry          Optional component registry.
	 * @param AIPS_Generator|null                     $generator         Optional generator service.
	 * @param AIPS_Post_Manager|object|null           $post_manager      Optional post manager (or compatible double).
	 * @param AIPS_History_Service_Interface|null     $history_service   Optional history service.
	 * @param AIPS_Logger_Interface|null              $logger            Optional logger.
	 * @param AIPS_Logger_Interface|null              $generation_logger Optional logger for finalization warnings; defaults to $logger.
	 */
	public function __construct(
		?AIPS_Generation_Component_Registry $registry = null,
		?AIPS_Generator $generator = null,
		$post_manager = null,
		?AIPS_History_Service_Interface $history_service = null,
		?AIPS_Logger_Interface $logger = null,
		?AIPS_Logger_Interface $generation_logger = null
	) {
		$container = AIPS_Container::get_instance();

		$this->generator          = $generator ?: new AIPS_Generator();
		$this->post_manager       = $post_manager ?: new AIPS_Post_Manager();
		$this->history_service    = $history_service ?: ($container->has(AIPS_History_Service_Interface::class) ? $container->make(AIPS_History_Service_Interface::class) : new AIPS_History_Service());
		$this->logger             = $logger ?: ($container->has(AIPS_Logger_Interface::class) ? $container->make(AIPS_Logger_Interface::class) : new AIPS_Logger());
		$this->generation_logger  = $generation_logger ?: $this->logger;
		$this->template_processor = new AIPS_Template_Processor();

		if ($registry !== null) {
			$this->registry = $registry;
		} else {
			$this->registry = new AIPS_Generation_Component_Registry();
			$this->registry->register_default_post_components($this->generator, null, $this->post_manager);
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_key(): string {
		return 'posts';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label(): string {
		return __('Posts', 'ai-post-scheduler');
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_stages(): array {
		return array(
			AIPS_Post_Component_Interface::STAGE_CONTENT,
			AIPS_Post_Component_Interface::STAGE_METADATA,
			AIPS_Post_Component_Interface::STAGE_PERSISTENCE,
			AIPS_Post_Component_Interface::STAGE_MEDIA,
			AIPS_Post_Component_Interface::STAGE_INTEGRATIONS,
			AIPS_Post_Component_Interface::STAGE_FINALIZATION,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_components(AIPS_Generation_Context $context): array {
		$ordered = array();
		foreach ($this->get_stages() as $stage) {
			foreach ($this->registry->get_by_stage($stage, $this->get_key()) as $component) {
				if ($component->is_enabled($context)) {
					$ordered[] = $component;
				}
			}
		}

		return $ordered;
	}

	/**
	 * {@inheritdoc}
	 */
	public function before_pipeline(AIPS_Generation_Context $context): void {
		$this->last_error = null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function after_pipeline(AIPS_Generation_Context $context, AIPS_Generation_Result $result): AIPS_Generation_Result {
		return $result;
	}

	/**
	 * Return the last WP_Error produced by execute_run() (or null if none).
	 *
	 * @return WP_Error|null
	 */
	public function get_last_error(): ?WP_Error {
		return $this->last_error;
	}

	/** Preserve a pre-execution rejection for legacy generator callers. */
	public function set_last_error(WP_Error $error): void {
		$this->last_error = $error;
	}

	/**
	 * Execute the full 6-stage post generation lifecycle.
	 *
	 * @param AIPS_Generation_Context $context Generation context.
	 * @return AIPS_Generation_Result
	 */
	public function execute_run(AIPS_Generation_Context $context): AIPS_Generation_Result {
		$this->last_error = null;
		$generation_start = microtime(true);

		$component_statuses = array(
			'post_title'     => false,
			'post_slug'      => true, // Optional: a failed slug falls back to WordPress's title-based slug.
			'post_excerpt'   => false,
			'featured_image' => !$context->should_generate_featured_image(),
			'post_content'   => false,
		);

		if ($context->has_content_images()) {
			$component_statuses['post_images'] = false;
		}

		// Dispatch post generation started event.
		do_action('aips_post_generation_started', $context->get_id(), $context->get_topic() ? $context->get_topic() : '');

		// Initialize history container for this run.
		$history_metadata = array();
		$source_context   = AIPS_Campaign_Context::unwrap($context);
		if ($source_context instanceof AIPS_Template_Context) {
			$history_metadata['template_id'] = $source_context->get_id();
		} elseif ($source_context instanceof AIPS_Topic_Context) {
			$history_metadata['topic_id'] = $source_context->get_id();
			$author = $source_context->get_author();
			if ($author && isset($author->id)) {
				$history_metadata['author_id'] = $author->id;
			}
		}

		// Campaign attribution comes only from the campaign context decorator:
		// templates can belong to several campaigns, so they carry no campaign_id.
		if ($context instanceof AIPS_Campaign_Context && $context->get_campaign_id()) {
			$history_metadata['campaign_id'] = $context->get_campaign_id();
		}

		$creation_method = $context->get_creation_method() ?: 'manual';
		$history_metadata['creation_method'] = $creation_method;
		$history_metadata['record_kind']     = AIPS_History_Record_Kind::GENERATION;

		$history = $this->history_service->create('post_generation', $history_metadata)->with_session($context);
		$this->generator->set_history_container($history);

		if (!$history->get_id()) {
			$this->logger->log('Failed to create history record', 'error');
		}

		$this->record_generation_trigger($history, $context);

		$topic_validation = $this->validate_topic_requirements($context);
		if (is_wp_error($topic_validation)) {
			$this->last_error = $topic_validation;
			$error_data       = is_array($topic_validation->get_error_data()) ? $topic_validation->get_error_data() : array();

			$history->record_error(
				$topic_validation->get_error_message(),
				$error_data,
				$topic_validation
			);
			$history->complete_failure(
				$topic_validation->get_error_message(),
				$error_data
			);

			$this->logger->log($topic_validation->get_error_message(), 'error', $error_data);

			return AIPS_Generation_Result::from_wp_error(
				$topic_validation,
				microtime(true) - $generation_start,
				(int) $history->get_id()
			);
		}

		// Full post generation delegates each multi-turn stage (content, metadata, post-processing)
		// through AIPS_Generator's stage bridge methods (run_content_stage, run_metadata_stage,
		// run_post_processing_stage) to preserve conversational session continuity, telemetry,
		// and historical lifecycle hooks.

		// Stage 1: Content (opens conversational session if enabled).
		$this->generator->open_conversation_session();

		$content = $this->generator->run_content_stage($context, $component_statuses, $generation_start);
		if (is_wp_error($content)) {
			$this->last_error = $content;
			// Close the conversational session opened above before bailing, or it leaks
			// (every other exit path — success, create-post failure, preview — closes it).
			$this->generator->close_conversation_session();
			return AIPS_Generation_Result::from_wp_error(
				$content,
				microtime(true) - $generation_start,
				(int) $history->get_id()
			);
		}

		$component_statuses['post_content'] = true;

		// Stage 2: Metadata (combined metadata turn + excerpt fallback + gated content image deficit recovery + slug telemetry).
		$metadata_result                = $this->generator->run_metadata_stage($context, $content);
		$title                          = $metadata_result['title'];
		$slug                           = $metadata_result['slug'];
		$excerpt                        = $metadata_result['excerpt'];
		$resolved_image_prompt          = $metadata_result['resolved_image_prompt'];
		$resolved_content_image_prompts = isset($metadata_result['resolved_content_image_prompts']) ? $metadata_result['resolved_content_image_prompts'] : array();

		$component_statuses['post_title']   = $metadata_result['title_success'];
		$component_statuses['post_excerpt'] = $metadata_result['excerpt_success'];
		if (array_key_exists('slug_success', $metadata_result)) {
			$component_statuses['post_slug'] = (bool) $metadata_result['slug_success'];
		}

		// Image components are resolved after post persistence; post_slug is optional.
		$pre_image_statuses = $component_statuses;
		unset($pre_image_statuses['featured_image'], $pre_image_statuses['post_images'], $pre_image_statuses['post_slug']);

		$pre_image_incomplete  = in_array(false, $pre_image_statuses, true);
		$generation_incomplete = $pre_image_incomplete;

		$intended_post_status = $context->get_post_status();
		$hold_for_post_images = !$pre_image_incomplete && $context->has_content_images();
		$initial_post_status  = ($pre_image_incomplete || $hold_for_post_images) ? 'draft' : $intended_post_status;

		// Content sections (issue #2548), first pass: FAQ accordion, pros and
		// cons, who should buy and the formatting check. Paragraphs inside
		// those sections are held while affiliate CTAs, ads and monetization
		// blocks are injected, so nothing lands inside them; the table of
		// contents is built after injection (second pass below).
		$content_sections_settings = AIPS_Content_Sections::for_subject($context);
		$content_sections_result   = null;
		$content_sections_service  = null;
		if (AIPS_Content_Sections::any_enabled($content_sections_settings) && !empty($content)) {
			$content_sections_service = new AIPS_Content_Sections_Service();
			$content_sections_result  = $content_sections_service->process($content, $content_sections_settings, array(
				'skip_toc'        => true,
				'hold_paragraphs' => true,
			));
			$content                  = $content_sections_result['content'];
		}

		// Generation-time affiliate link injection & hybrid fallback guardrail.
		$applied_offer_ids = array();
		if ($context instanceof AIPS_Generation_Context && $context->get_affiliate_links_enabled() && !empty($content)) {
			$aff_service = new AIPS_Affiliate_Links_Service();
			$offers      = $aff_service->resolve_offers_for_context($context);
			if (!empty($offers)) {
				$inserter           = new AIPS_Affiliate_Link_Inserter_Service();
				$enforce_sponsored  = (bool) AIPS_Config::get_instance()->get_option('aips_affiliate_enforce_sponsored_rel', true);
				$has_affiliate_link = false;

				foreach ($offers as $offer) {
					$url      = (string) $offer->affiliate_url;
					$cloak    = !empty($offer->cloak_slug) ? home_url('/go/' . sanitize_title($offer->cloak_slug)) : '';
					$mode     = !empty($offer->injection_mode) ? (string) $offer->injection_mode : 'hybrid';
					$targets  = array_filter(array($url, $cloak));
					$variants = array();
					foreach ($targets as $t) {
						$variants[] = $t;
						$variants[] = esc_url_raw($t);
						$variants[] = esc_url($t);
						$variants[] = htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
					}
					$variants = array_unique($variants);
					$found    = false;
					if ('fallback_only' !== $mode) {
						foreach ($variants as $v) {
							if ('' !== $v && strpos($content, $v) !== false) {
								$found = true;
								break;
							}
						}
						if (!$found && '' !== $url && class_exists('WP_HTML_Tag_Processor')) {
							$target_parts = wp_parse_url($url);
							if (!empty($target_parts['host'])) {
								$target_host = strtolower($target_parts['host']);
								$target_path = isset($target_parts['path']) ? untrailingslashit($target_parts['path']) : '';
								$proc        = new WP_HTML_Tag_Processor($content);
								while ($proc->next_tag('a')) {
									$href = $proc->get_attribute('href');
									if (is_string($href) && '' !== $href) {
										$hp = wp_parse_url(html_entity_decode($href, ENT_QUOTES, 'UTF-8'));
										if (!empty($hp['host']) && strtolower($hp['host']) === $target_host && (isset($hp['path']) ? untrailingslashit($hp['path']) : '') === $target_path) {
											$found = true;
											break;
										}
									}
								}
							}
						}
					}
					if ($found) {
						// AI model successfully embedded the link; normalize rel/target attributes and restore query params.
						$content = $inserter->verify_and_restore_query_params($content, $url, $enforce_sponsored);
						if ($enforce_sponsored) {
							$content = $inserter->normalize_affiliate_attributes($content, $url);
							if ('' !== $cloak) {
								$content = $inserter->normalize_affiliate_attributes($content, $cloak);
							}
						}
						$has_affiliate_link  = true;
						$applied_offer_ids[] = (int) $offer->id;
					} elseif ('ai_only' !== $mode) {
						// Hybrid/Fallback: AI model missed the link; inject CTA or in-content anchor.
						$updated_content = $inserter->inject_into_content($content, array($offer));
						if ($updated_content !== $content) {
							$content             = $updated_content;
							$has_affiliate_link  = true;
							$applied_offer_ids[] = (int) $offer->id;
						}
					}
				}

				// Apply FTC disclosure notice if enabled.
				if ($has_affiliate_link) {
					$content = $inserter->apply_disclosure($content);
				}
			}
		}

		// Generation-time Ad Configuration System injection (must run before create_post).
		if ($context instanceof AIPS_Generation_Context && method_exists($context, 'get_ad_slot_profile_id') && !empty($content)) {
			$ad_profile_id = absint($context->get_ad_slot_profile_id());
			if ($ad_profile_id > 0) {
				$ad_service = new AIPS_Ad_Injection_Service();
				$content    = $ad_service->inject_for_profile($content, $ad_profile_id);
			}
		}

		// Generation-time Unified Monetization Blocks (category/keyword matched, placed per block).
		if (!empty($content)) {
			$content = (new AIPS_Monetization_Block_Service())->apply_to_content(
				$content,
				($context instanceof AIPS_Generation_Context) ? $context->get_post_category() : 0
			);
		}

		// Content sections, second pass: release the held paragraphs and build
		// the table of contents from the final headings.
		if (null !== $content_sections_result) {
			$content = AIPS_Content_Sections_Service::release_paragraphs($content);
			if ($content_sections_settings['toc'] && !empty($content)) {
				$toc_result = $content_sections_service->process($content, $content_sections_settings, array('only_toc' => true));
				$content    = $toc_result['content'];
				$content_sections_result['applied'] = array_merge($content_sections_result['applied'], $toc_result['applied']);
				$content_sections_result['missing'] = array_merge($content_sections_result['missing'], $toc_result['missing']);
			}
			$this->record_content_sections($content_sections_result, $history);
		}

		$placeholder_components = array();
		if (empty($component_statuses['post_title'])) {
			$placeholder_components[] = 'post_title';
		}

		// Stage 3: Persistence.
		$post_creation_data = array(
			'title'                  => $title,
			'slug'                   => $slug,
			'content'                => $content,
			'excerpt'                => $excerpt,
			'context'                => $context,
			'post_status'            => $initial_post_status,
			'focus_keyword'          => $context->get_topic() ? $context->get_topic() : $title,
			'meta_description'       => $excerpt,
			'seo_title'              => $title,
			'generation_incomplete'  => $generation_incomplete,
			'component_statuses'     => $component_statuses,
			'placeholder_components' => $placeholder_components,
		);

		do_action('aips_post_generation_before_post_create', $post_creation_data);

		$post_id = $this->post_manager->create_post($post_creation_data);

		if (is_wp_error($post_id)) {
			$this->last_error = $post_id;
			$history->complete_failure($post_id->get_error_message(), array(
				'component'      => 'post_creation',
				'title'          => $title,
				'content_length' => strlen($content),
			));

			$history->record(
				'metric_generation_result',
				'Generation failed — post could not be created',
				array(
					'outcome'          => 'failed',
					'duration_seconds' => (int) round(microtime(true) - $generation_start),
					'image_attempted'  => false,
					'image_success'    => null,
				)
			);

			$this->generator->close_conversation_session();

			return AIPS_Generation_Result::from_wp_error(
				$post_id,
				microtime(true) - $generation_start,
				(int) $history->get_id()
			);
		}

		if (!empty($applied_offer_ids)) {
			update_post_meta($post_id, AIPS_Affiliate_Link_Inserter_Service::INJECTED_META_KEY, array_values(array_unique($applied_offer_ids)));
		}

		if (null !== $content_sections_result) {
			$content_sections_service->save_post_meta((int) $post_id, $content_sections_result, $content_sections_settings);
		}

		// Stage 4 & 5: Custom Meta & Media components.
		$source_snapshots = $this->generator->get_current_source_snapshots();
		$meta_component   = $this->registry->get('post_meta', $this->get_key());
		if (!empty($source_snapshots)) {
			if ($meta_component instanceof AIPS_Post_Component_Interface) {
				$meta_component->apply_to_post((int) $post_id, array('aips_source_snapshots_used' => $source_snapshots));
			} else {
				update_post_meta($post_id, 'aips_source_snapshots_used', $source_snapshots);
			}
		}

		// Featured image component.
		$featured_image_success   = !$context->should_generate_featured_image();
		$featured_image_component = $this->registry->get('featured_image', $this->get_key());
		if ($featured_image_component instanceof AIPS_Post_Component_Interface && $featured_image_component->is_enabled($context)) {
			$fi_result = $featured_image_component->generate($context, null, array(
				'post_id'                  => $post_id,
				'title'                    => $title,
				'content'                  => $content,
				'precomputed_image_prompt' => $resolved_image_prompt,
			));
			$featured_image_success = is_array($fi_result) && !empty($fi_result['success']);
		} elseif ($context->should_generate_featured_image()) {
			$this->generator->resolve_and_attach_featured_image(
				$context,
				$post_id,
				$title,
				$featured_image_success,
				$content,
				$resolved_image_prompt
			);
		}
		$component_statuses['featured_image'] = (bool) $featured_image_success;

		// Content images component.
		if ($context->has_content_images()) {
			$content_images_component = $this->registry->get('post_images', $this->get_key());
			if ($content_images_component instanceof AIPS_Post_Component_Interface) {
				$post_images_result = $content_images_component->generate($context, null, array(
					'post_id'             => $post_id,
					'title'               => $title,
					'content'             => $content,
					'precomputed_prompts' => $resolved_content_image_prompts,
				));
			} else {
				$post_images_result = $this->generator->generate_and_inject_content_images(
					$context,
					$post_id,
					$title,
					$content,
					$resolved_content_image_prompts
				);
			}

			if (is_wp_error($post_images_result) || !is_array($post_images_result)) {
				$component_statuses['post_images'] = false;
			} else {
				$content                           = isset($post_images_result['content']) ? (string) $post_images_result['content'] : $content;
				$component_statuses['post_images'] = !empty($post_images_result['success']);
				wp_update_post(array(
					'ID'           => $post_id,
					'post_content' => wp_slash($content),
				));
			}
		}

		// Stage 6: Finalization (status reconciliation, draft downgrade/release, history, metrics, hooks, transcript persistence).
		$required_final_statuses = $component_statuses;
		unset($required_final_statuses['post_slug']);
		$generation_incomplete = in_array(false, $required_final_statuses, true);
		$this->post_manager->update_generation_status_meta($post_id, $component_statuses, $generation_incomplete);

		if ($generation_incomplete && !$pre_image_incomplete && $initial_post_status !== 'draft') {
			$downgrade_result = $this->post_manager->force_post_status($post_id, 'draft');
			if (is_wp_error($downgrade_result)) {
				$this->generation_logger->log(
					'Failed to downgrade post status to draft after featured image failure: ' . $downgrade_result->get_error_message(),
					'error',
					array('post_id' => $post_id)
				);
			}
		}

		if ($hold_for_post_images && !$generation_incomplete && $intended_post_status !== 'draft') {
			$release_result = $this->post_manager->force_post_status($post_id, $intended_post_status);
			if (is_wp_error($release_result)) {
				$this->generation_logger->log(
					'Failed to apply intended post status after post image injection: ' . $release_result->get_error_message(),
					'error',
					array('post_id' => $post_id)
				);
			}
		}

		if ($generation_incomplete) {
			do_action('aips_post_generation_incomplete', $post_id, $component_statuses, $context, $history->get_id() ? $history->get_id() : 0);
		}

		$completion_data = array(
			'post_id'               => $post_id,
			'post_type'             => $context->get_post_type(),
			'generated_title'       => $title,
			'generated_content'     => $content,
			'generation_incomplete' => $generation_incomplete,
			'component_statuses'    => $component_statuses,
		);
		if ($generation_incomplete) {
			$history->complete_partial('', $completion_data);
		} else {
			$history->complete_success($completion_data);
		}

		if ($context instanceof AIPS_Campaign_Context && $context->get_campaign_id()) {
			$this->finalize_campaign_post($context, $post_id, $history);
		}

		$elapsed             = microtime(true) - $generation_start;
		$image_was_attempted = $context->should_generate_featured_image();
		$history->record(
			'metric_generation_result',
			'Generation metric snapshot',
			array(
				'outcome'            => $generation_incomplete ? 'partial' : 'completed',
				'duration_seconds'   => (int) round($elapsed),
				'image_attempted'    => $image_was_attempted,
				'image_success'      => $image_was_attempted ? (bool) $featured_image_success : null,
				'word_count'         => str_word_count(wp_strip_all_tags((string) $content)),
				'char_count'         => mb_strlen((string) $content),
				'component_statuses' => $component_statuses,
			)
		);

		if ($generation_incomplete) {
			$history->record(
				'warning',
				sprintf('Post "%s" generated with missing components', $title),
				null,
				null,
				array(
					'post_id'            => $post_id,
					'context_type'       => $context->get_type(),
					'context_id'         => $context->get_id(),
					'component_statuses' => $component_statuses,
				)
			);

			$this->logger->log('Post generated with missing components', 'warning', array(
				'post_id'            => $post_id,
				'context_type'       => $context->get_type(),
				'context_id'         => $context->get_id(),
				'title'              => $title,
				'component_statuses' => $component_statuses,
			));
		} else {
			$history->record(
				'activity',
				sprintf('Post "%s" generated successfully', $title),
				null,
				null,
				array(
					'post_id'      => $post_id,
					'context_type' => $context->get_type(),
					'context_id'   => $context->get_id(),
				)
			);

			$this->logger->log('Post generated successfully', 'info', array(
				'post_id'      => $post_id,
				'context_type' => $context->get_type(),
				'context_id'   => $context->get_id(),
				'title'        => $title,
			));
		}

		if ($source_context instanceof AIPS_Template_Context) {
			$template_obj = $source_context->get_template();
			do_action('aips_post_generated', $post_id, $template_obj, $history->get_id(), $context);
		} else {
			do_action('aips_post_generated', $post_id, $context, $history->get_id(), $context);
		}

		$conversation = $this->generator->get_active_conversation();
		if ($conversation !== null && !$conversation->is_empty()) {
			$history->record(
				'conversation_transcript',
				'Conversation transcript for post generation',
				null,
				array(
					'exchanges_count'  => $conversation->count_exchanges(),
					'estimated_tokens' => $conversation->estimated_tokens(),
					'transcript'       => $conversation->to_array(),
				),
				array(
					'component' => 'conversation',
					'post_id'   => $post_id,
				)
			);
		}

		$this->generator->close_conversation_session();

		if ($generation_incomplete) {
			return AIPS_Generation_Result::partial(
				(int) $post_id,
				array(),
				$component_statuses,
				$elapsed,
				(int) $history->get_id()
			);
		}

		return AIPS_Generation_Result::success(
			(int) $post_id,
			$component_statuses,
			$elapsed,
			(int) $history->get_id()
		);
	}

	/**
	 * Record what the content sections passes did on the run's history.
	 *
	 * Sections the model left out and formatting rules it broke are logged
	 * as warnings; the post is still created.
	 *
	 * @param array                        $result  Merged result of AIPS_Content_Sections_Service::process().
	 * @param AIPS_History_Container|mixed $history History container for this run.
	 * @return void
	 */
	private function record_content_sections(array $result, $history) {
		if (!is_object($history) || !method_exists($history, 'record')) {
			return;
		}

		if (!empty($result['applied'])) {
			$history->record('info', 'Content sections applied: ' . implode(', ', $result['applied']), array('applied' => $result['applied']));
		}

		if (!empty($result['missing'])) {
			$history->record('warning', 'Content sections not found in the generated content: ' . implode(', ', $result['missing']), array('missing' => $result['missing']));
		}

		$report   = isset($result['report']) ? (array) $result['report'] : array();
		$problems = array();
		if (!empty($report['long_paragraphs'])) {
			$problems[] = sprintf('%d paragraph(s) longer than %d sentences', (int) $report['long_paragraphs'], (int) $report['max_sentences']);
		}
		if (!empty($report['long_stretches'])) {
			$problems[] = sprintf('%d stretch(es) longer than %d words without a subheading (longest %d)', (int) $report['long_stretches'], (int) $report['subheading_words'], (int) $report['longest_stretch_words']);
		}
		if (!empty($report['dom_unavailable'])) {
			$problems[] = 'the PHP DOM extension is not available, so sections were not applied';
		}
		if (!empty($problems)) {
			$history->record('warning', 'Formatting check: ' . implode('; ', $problems) . '.', $report);
		}
	}

	/**
	 * Validate that any {{topic}} placeholder referenced by active prompts has a non-empty topic.
	 *
	 * @param AIPS_Generation_Context $context Generation context.
	 * @return true|WP_Error True when valid, WP_Error when {{topic}} is referenced without a topic.
	 */
	private function validate_topic_requirements(AIPS_Generation_Context $context) {
		$topic = $context->get_topic();
		if (is_string($topic) && '' !== trim($topic)) {
			return true;
		}

		$referenced_in = array();

		$content_prompt = (string) $context->get_content_prompt();
		$voice_content  = '';
		if ($context->get_type() === 'template' && $context->get_voice_id()) {
			$voice = $context->get_voice();
			if ($voice && !empty($voice->content_instructions)) {
				$voice_content = (string) $voice->content_instructions;
			}
		}

		$campaign_content = ($context instanceof AIPS_Campaign_Context) ? (string) $context->build_content_directives_block() : '';
		if ($this->template_processor->references_variable($content_prompt, 'topic')
			|| $this->template_processor->references_variable($voice_content, 'topic')
			|| $this->template_processor->references_variable($campaign_content, 'topic')) {
			$referenced_in[] = 'content';
		}

		if ($this->template_processor->references_variable((string) $context->get_title_prompt(), 'topic')) {
			$referenced_in[] = 'title';
		}

		if ($context->should_generate_slug() && $this->template_processor->references_variable((string) $context->get_slug_prompt(), 'topic')) {
			$referenced_in[] = 'slug';
		}

		$has_image_topic_ref = false;
		if ($context->should_generate_featured_image()) {
			$image_source = $context->get_featured_image_source();
			if ($image_source === 'ai_prompt' && $this->template_processor->references_variable((string) $context->get_image_prompt(), 'topic')) {
				$has_image_topic_ref = true;
			} elseif ($image_source === 'unsplash' && $this->template_processor->references_variable((string) $context->get_unsplash_keywords(), 'topic')) {
				$has_image_topic_ref = true;
			}
		}

		if (!$has_image_topic_ref && $context->has_content_images()) {
			foreach ($context->get_content_images() as $img) {
				$img_prompt = '';
				if (is_object($img) && !empty($img->image_prompt)) {
					$img_prompt = (string) $img->image_prompt;
				} elseif (is_array($img) && !empty($img['image_prompt'])) {
					$img_prompt = (string) $img['image_prompt'];
				}
				if ('' !== $img_prompt && $this->template_processor->references_variable($img_prompt, 'topic')) {
					$has_image_topic_ref = true;
					break;
				}
			}
		}

		if ($has_image_topic_ref) {
			$referenced_in[] = 'image';
		}

		if (empty($referenced_in)) {
			return true;
		}

		$message = sprintf(
			/* translators: 1: template/context name, 2: comma-separated list of prompt types */
			__('Template "%1$s" references {{topic}} in its %2$s prompt(s), but no topic was provided by the Schedule or caller.', 'ai-post-scheduler'),
			$context->get_name(),
			implode(', ', $referenced_in)
		);

		return new WP_Error(
			'aips_unresolved_topic_variable',
			$message,
			array(
				'referenced_in' => $referenced_in,
				'context_type'  => $context->get_type(),
				'context_id'    => $context->get_id(),
			)
		);
	}

	/**
	 * Execute a preview run without creating a WordPress post.
	 *
	 * Maintains full preview parity (conversational mode, combined metadata
	 * turn + deficit recovery, slug fallback, featured image prompt, and
	 * content image mock preview cards).
	 *
	 * @param AIPS_Generation_Context $context Generation context.
	 * @return array|WP_Error
	 */
	public function execute_preview_run(AIPS_Generation_Context $context) {
		$this->generator->open_conversation_session();

		$content = $this->generator->run_preview_content_stage($context);
		if (is_wp_error($content)) {
			$this->generator->close_conversation_session();
			return $content;
		}

		$resolved_image_prompt          = null;
		$resolved_content_image_prompts = array();
		$slug                           = '';

		if ($this->generator->is_metadata_turn_active()) {
			$metadata_result                = $this->generator->run_metadata_stage($context, $content);
			$title                          = $metadata_result['title'];
			$excerpt                        = $metadata_result['excerpt'];
			$slug                           = isset($metadata_result['slug']) ? $metadata_result['slug'] : '';
			$resolved_image_prompt          = $metadata_result['resolved_image_prompt'];
			$resolved_content_image_prompts = isset($metadata_result['resolved_content_image_prompts'])
				? (array) $metadata_result['resolved_content_image_prompts']
				: array();
		} else {
			$metadata_preview = $this->generator->run_preview_standalone_metadata($context, $content);
			$title            = $metadata_preview['title'];
			$excerpt          = $metadata_preview['excerpt'];
			$slug             = $metadata_preview['slug'];
		}

		$content_sections_settings = AIPS_Content_Sections::for_subject($context);
		if (AIPS_Content_Sections::any_enabled($content_sections_settings) && !empty($content)) {
			$sections = (new AIPS_Content_Sections_Service())->process($content, $content_sections_settings);
			$content  = $sections['content'];
		}

		$result = array(
			'title'        => $title,
			'slug'         => $slug,
			'content'      => $content,
			'excerpt'      => $excerpt,
			'image_prompt' => '',
			'image_source' => $context->get_featured_image_source(),
			'post_images'  => array(),
		);

		if ($context->should_generate_featured_image()) {
			if ($context->get_featured_image_source() === 'ai_prompt') {
				$result['image_prompt'] = ($resolved_image_prompt !== null && $resolved_image_prompt !== '')
					? $resolved_image_prompt
					: $this->generator->process_featured_image_prompt($context, $content, $title);
			} elseif ($context->get_featured_image_source() === 'unsplash') {
				$keywords               = $context->get_unsplash_keywords();
				$topic_str              = $context->get_topic();
				$result['image_prompt'] = $this->template_processor->process($keywords, $topic_str);
			}
		}

		if ($context->has_content_images()) {
			$content_images = AIPS_Post_Images_Service::limited_content_images($context->get_content_images());
			$total_images   = count($content_images);
			foreach ($content_images as $img) {
				$order     = (int) $img->placeholder_index;
				$source    = !empty($img->source) ? $img->source : 'ai_prompt';
				$placement = !empty($img->placement) ? $img->placement : 'auto';
				$prompt    = '';
				if ($source === 'ai_prompt' && isset($resolved_content_image_prompts[$order]) && '' !== trim((string) $resolved_content_image_prompts[$order])) {
					$prompt = trim((string) $resolved_content_image_prompts[$order]);
				} elseif (!empty($img->image_prompt)) {
					$prompt = $this->template_processor->process($img->image_prompt, $context->get_topic());
				}

				$result['post_images'][] = array(
					'image_index'  => $order,
					'source'       => $source,
					'placement'    => $placement,
					'image_prompt' => $prompt,
				);

				$preview_markup = sprintf(
					'<figure class="wp-block-image size-large aips-preview-image" data-preview-index="%d"><div style="border: 2px dashed #999; padding: 16px; text-align: center; background: #f9f9f9;"><strong>%s %d (%s)</strong><br/><small>%s</small></div></figure>',
					$order,
					esc_html__('Content Image', 'ai-post-scheduler'),
					$order,
					esc_html($source),
					esc_html($prompt ? $prompt : $title)
				);
				$content = $this->generator->inject_single_post_image($content, $order, $placement, $preview_markup, $total_images);
			}
			$content           = AIPS_Post_Images_Service::strip_unresolved_placeholders($content);
			$result['content'] = $content;
		}

		$this->generator->close_conversation_session();

		return $result;
	}

	/**
	 * Attribute a generated post to its campaign and, for silo campaigns,
	 * claim it as the pillar when it came from the pillar template.
	 *
	 * The pillar is claimed whatever the post status: campaigns usually
	 * generate drafts, and silo linking checks the pillar is published before
	 * it links to it. The repository writes pillar_post_id only while it is
	 * unset (or points to a post that no longer exists), so the first committed
	 * claim wins even when two runs see an empty pillar.
	 *
	 * @param AIPS_Campaign_Context        $context Campaign generation context.
	 * @param int                          $post_id Created post ID.
	 * @param AIPS_History_Container|mixed $history History container for this run.
	 * @return void
	 */
	private function finalize_campaign_post(AIPS_Campaign_Context $context, $post_id, $history): void {
		$campaign_id = $context->get_campaign_id();
		update_post_meta($post_id, '_aips_campaign_id', $campaign_id);

		$campaigns_repo = AIPS_Campaigns_Repository::instance();

		$pillar_template_id = (int) $context->get_pillar_template_id();
		if ($context->is_silo_enabled() && $pillar_template_id > 0 && $pillar_template_id === (int) $context->get_id()) {
			if ($campaigns_repo->claim_pillar_post_if_unset($campaign_id, (int) $post_id) && $history) {
				$history->record(
					'activity',
					sprintf('Post #%d set as the pillar post of campaign #%d', (int) $post_id, $campaign_id),
					null,
					null,
					array('post_id' => (int) $post_id, 'campaign_id' => $campaign_id)
				);
			}
		}

		$campaigns_repo->flush_campaign_cache($campaign_id);
	}

	/**
	 * Record trigger source and method in the history container.
	 *
	 * @param AIPS_History_Container|object $history History container (or a compatible double with record()).
	 * @param AIPS_Generation_Context       $context Generation context.
	 * @return void
	 */
	private function record_generation_trigger($history, AIPS_Generation_Context $context): void {
		$trigger = AIPS_Generation_Trigger::describe($context);
		$method  = (string) $context->get_creation_method();

		AIPS_Generation_Trigger::record(
			$history,
			$trigger['source'],
			$method !== '' ? $method : AIPS_Generation_Trigger::METHOD_MANUAL
		);
	}
}

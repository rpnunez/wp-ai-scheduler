<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * AIPS_Generator
 *
 * Responsible for orchestrating the AI content generation pipeline:
 * - Building prompts
 * - Calling the AI service for text and images
 * - Creating posts and updating history
 * - Tracking a per-request generation session for observability
 */
class AIPS_Generator {

    /**
     * Upper bound for a stored post excerpt, in characters.
     *
     * The excerpt prompt targets 40-60 words; this leaves headroom above that so
     * a normal response is never trimmed, while still bounding a model that
     * ignores the instruction. The SEO meta description is capped separately at
     * 160 characters by AIPS_Post_Manager.
     */
    const EXCERPT_MAX_CHARS = 400;

    private $ai_service;
    private $logger;

    /**
     * @var AIPS_History_Service_Interface History service for unified logging
     */
    private $history_service;

    /**
     * @var AIPS_History_Container|null Current history container
     */
    private $current_history;

    private $template_processor;
    private $content_ai_variables = array();
    private $image_service;
    private $structure_manager;
    private $post_manager;
    private $prompt_builder;
    private $post_content_prompt_builder;
    private $post_title_prompt_builder;
    private $post_slug_prompt_builder;
    private $post_excerpt_prompt_builder;
    private $post_featured_image_prompt_builder;
    private $post_metadata_prompt_builder;

    /**
     * @var AIPS_AI_Conversation|null Transcript for the current generation run.
     *
     * Non-null only while a conversational run is in progress. When null, every
     * prompt is built self-contained exactly as before.
     */
    private $conversation = null;

    /**
     * Source-data snapshots selected for the current content prompt.
     *
     * @var array<int,array<string,mixed>>
     */
    private $current_source_snapshots = array();

    private $pending_sources_selection = array();

    /**
     * @var AIPS_Markdown_Parser Markdown parser
     */
    private $markdown_parser;

    /**
     * Constructor.
     *
     * Accepts dependencies for easier testing; falls back to concrete
     * implementations when not provided.
     *
    * @param AIPS_Logger_Interface|null $logger
    * @param AIPS_AI_Service_Interface|null $ai_service
     * @param object|null $template_processor
     * @param object|null $image_service
     * @param object|null $structure_manager
     * @param object|null $post_manager
    * @param AIPS_History_Service_Interface|null $history_service
     * @param object|null $prompt_builder
     * @param object|null $markdown_parser
     */
    public function __construct(
        ?AIPS_Logger_Interface $logger = null,
        ?AIPS_AI_Service_Interface $ai_service = null,
        $template_processor = null,
        $image_service = null,
        $structure_manager = null,
        $post_manager = null,
        ?AIPS_History_Service_Interface $history_service = null,
        $prompt_builder = null,
        $markdown_parser = null
    ) {
        $container = AIPS_Container::get_instance();
        $this->logger             = $logger ?: ($container->has(AIPS_Logger_Interface::class) ? $container->make(AIPS_Logger_Interface::class) : new AIPS_Logger());
        $this->ai_service         = $ai_service ?: ($container->has(AIPS_AI_Service_Interface::class) ? $container->make(AIPS_AI_Service_Interface::class) : new AIPS_AI_Service());
        $this->template_processor = $template_processor ?: new AIPS_Template_Processor();
        $this->image_service      = $image_service ?: new AIPS_Image_Service( $this->ai_service );
        $this->structure_manager  = $structure_manager ?: new AIPS_Article_Structure_Manager();
        $this->post_manager       = $post_manager ?: new AIPS_Post_Manager();
        $this->history_service    = $history_service ?: ($container->has(AIPS_History_Service_Interface::class) ? $container->make(AIPS_History_Service_Interface::class) : new AIPS_History_Service());
        $this->prompt_builder     = $prompt_builder ?: new AIPS_Prompt_Builder( $this->template_processor, $this->structure_manager );
        $this->post_content_prompt_builder = $this->prompt_builder->get_post_content_builder();
        $this->post_title_prompt_builder = $this->prompt_builder->get_post_title_builder();
        $this->post_slug_prompt_builder = $this->prompt_builder->get_post_slug_builder();
        $this->post_excerpt_prompt_builder = $this->prompt_builder->get_post_excerpt_builder();
        $this->post_featured_image_prompt_builder = $this->prompt_builder->get_post_featured_image_builder();

        if ( $markdown_parser ) {
            $this->markdown_parser = $markdown_parser;
        } elseif ( class_exists( 'AIPS_Markdown_Parser' ) ) {
            $this->markdown_parser = new AIPS_Markdown_Parser();
        } else {
            $this->markdown_parser = null;
        }

    }

    /**
     * Check if AI is available in the configured AI service.
     *
     * @return bool True if AI Engine is available, false otherwise.
     */
    public function is_available() {
        return $this->ai_service->is_available();
    }

    /**
     * Generate content using AI.
     *
     * Wrapper method that uses the AI Service to generate text content and
     * records the call in the session log. Returns generated text or WP_Error.
     *
     * @param string $prompt   The prompt to send to AI.
     * @param array  $options  Optional AI generation options.
     * @param string $log_type Optional type label for logging.
     * @return string|WP_Error The generated content or WP_Error on failure.
     */
    public function generate_content($prompt, $options = array(), $log_type = 'content') {
        $selection = $options['_aips_sources_selection'] ?? $this->pending_sources_selection;
        unset($options['_aips_sources_selection']);
        if (in_array($log_type, array('content', 'content_preview'), true)) {
            $this->pending_sources_selection = array();
        } else {
            $selection = array();
        }
        // Identify the operation even when the caller supplies an explicit token cap.
        $options['request_type'] = $options['request_type'] ?? $log_type;

        // Snapshot the caller's options for history records. The request options are
        // mutated below to carry the conversation transcript, which holds the whole
        // article and must never be serialized into a history row.
        $loggable_options = $options;
        unset($loggable_options['_aips_on_submission'], $loggable_options['api_key'], $loggable_options['apiKey']);

        // Log AI request before making the call
        if ($this->current_history) {
            $this->current_history->record(
                'ai_request',
                "Requesting AI generation for {$log_type}",
                array(
                    'prompt' => $prompt,
                    'options' => $loggable_options,
                ),
                null,
                array('component' => $log_type)
            );
        }

        // Replay the run's transcript so the model can refer back to text it has
        // already produced instead of receiving another copy of it in the prompt.
        if ($this->conversation !== null && !$this->conversation->is_empty()) {
            $options['conversation'] = $this->conversation;
        }

        if ($selection) {
            $submitted = false;
            // Injected AI services must invoke this once transport is attempted,
            // after their local availability, circuit-breaker and rate-limit guards.
            $options['_aips_on_submission'] = function () use ($selection, &$submitted) {
                if (!$submitted) {
                    $submitted = true;
                    $this->submit_sources_selection($selection);
                }
            };
        }
        $result = $this->ai_service->generate_text($prompt, $options);

        // Record the exchange only on success; a failed call contributed no model
        // turn, and a half-exchange would break the transcript's alternation.
        // Auxiliary calls (AI variable resolution) read the transcript but pass
        // 'conversation_turn' => false so their bookkeeping output does not end up
        // between the article and the follow-up that should refer to it.
        $records_turn = !isset($options['conversation_turn']) || $options['conversation_turn'] !== false;

        if ($this->conversation !== null && $records_turn && !is_wp_error($result)) {
            $this->conversation->add_exchange($prompt, (string) $result);
        }

        // Normalize values for logging to avoid deprecation warnings when null.
        $prompt_for_length  = (string) $prompt;
        $result_for_length  = is_string($result) ? $result : '';

        if (is_wp_error($result)) {
            $error_options = $loggable_options;
            if (method_exists($this->ai_service, 'get_last_request_params')) {
                $resolved_params = $this->ai_service->get_last_request_params();
                if (is_array($resolved_params) && !empty($resolved_params)) {
                    $error_options = array_merge($error_options, $resolved_params);
                }
            }

            // Log the error
            if ($this->current_history) {
                $this->current_history->record(
                    'error',
                    "AI generation failed for {$log_type}: " . $result->get_error_message(),
                    array(
                        'prompt' => $prompt,
                        'options' => $error_options,
                    ),
                    null,
                    array('component' => $log_type, 'error' => $result->get_error_message())
                );
            }

            $this->logger->log($result->get_error_message(), 'error', array(
                'component'      => $log_type,
                'prompt_length'  => strlen($prompt_for_length),
            ));
        } else {
            // Log successful AI response
            if ($this->current_history) {
                $this->current_history->record(
                    'ai_response',
                    "AI generation successful for {$log_type}",
                    null,
                    $result,
                    array('component' => $log_type)
                );
            }

            $this->logger->log('Content generated successfully', 'info', array(
                'component'       => $log_type,
                'prompt_length'   => strlen($prompt_for_length),
                'response_length' => strlen($result_for_length),
            ));
        }

        return $result;
    }

    /**
     * Whether this run should generate components as one conversation.
     *
     * Requires both the site setting and a provider that can replay history —
     * without provider support the transcript would be silently dropped and the
     * follow-up prompts, which omit the article, would have no context at all.
     *
     * @return bool
     */
    private function use_conversation() {
        if (!AIPS_Config::get_instance()->get_option('aips_conversational_generation')) {
            return false;
        }

        return (bool) $this->ai_service->supports_conversation();
    }

    /**
     * Lazily build the combined metadata prompt builder.
     *
     * Only constructed when the metadata turn actually runs, matching the lazy
     * getters on AIPS_Prompt_Builder — every generation instantiates the
     * generator, but almost none of them need this builder.
     *
     * @return AIPS_Prompt_Builder_Post_Metadata
     */
    private function get_post_metadata_prompt_builder() {
        if (null === $this->post_metadata_prompt_builder) {
            $this->post_metadata_prompt_builder = new AIPS_Prompt_Builder_Post_Metadata($this->template_processor);
        }

        return $this->post_metadata_prompt_builder;
    }

    /**
     * Whether the remaining components should be requested in one structured turn.
     *
     * Conversational generation implies the combined metadata turn by default,
     * collapsing title, excerpt, slug, and image prompt into a single structured
     * response. A filter is provided for programmatic control or testing.
     *
     * @return bool
     */
    private function use_metadata_turn() {
        if ($this->conversation === null) {
            return false;
        }

        $enabled = (bool) AIPS_Config::get_instance()->get_option('aips_conversational_metadata_turn', true);

        return (bool) apply_filters('aips_conversational_metadata_turn', $enabled, $this);
    }

    /**
     * Begin a fresh transcript for a generation run, when enabled.
     *
     * @return void
     */
    private function start_conversation() {
        $this->conversation = $this->use_conversation() ? new AIPS_AI_Conversation() : null;
        $this->content_ai_variables = array();
    }

    /**
     * Discard the current transcript.
     *
     * Called once a run finishes so a reused generator instance (the component
     * regeneration service keeps one) never leaks turns between posts.
     *
     * @return void
     */
    private function end_conversation() {
        $this->conversation = null;
        $this->content_ai_variables = array();
    }

    /**
     * Whether conversational generation is available for this request.
     *
     * Exposed so callers that drive individual components — component
     * regeneration in particular — can decide whether it is worth rebuilding a
     * transcript before invoking the generator.
     *
     * @return bool
     */
    public function supports_conversation() {
        return $this->use_conversation();
    }

    /**
     * Seed the generator with an existing transcript.
     *
     * Used when regenerating a single component of an already-generated post: the
     * original article is replayed as a model turn so the follow-up prompt can
     * refer back to it instead of pasting the body in again.
     *
     * Pass null to clear.
     *
     * @param AIPS_AI_Conversation|null $conversation Transcript to resume, or null.
     * @return void
     */
    public function set_conversation($conversation = null) {
        if ($conversation !== null && !($conversation instanceof AIPS_AI_Conversation)) {
            return;
        }

        // Honour the same setting/provider gate as a full run; without provider
        // support the transcript would be dropped and the follow-up prompts, which
        // omit the article, would have no context at all.
        if ($conversation !== null && !$this->use_conversation()) {
            return;
        }

        $this->conversation = $conversation;
    }

    /**
     * Generate a post title for a context, optionally continuing a conversation.
     *
     * Public entry point for callers that already hold a generation context —
     * notably component regeneration, which must not go through the legacy
     * template/voice/topic argument list.
     *
     * @param AIPS_Generation_Context $context      Generation context.
     * @param string                  $content      Article content used as context
     *                                              when no conversation is active.
     * @param array                   $ai_variables Optional resolved AI variables.
     * @param array                   $options      AI options.
     * @return string|WP_Error Generated title or WP_Error on failure.
     */
	public function prepare_subject_prompt($context, $prompt) {
		$prompt = $this->template_processor->process($prompt);
		return $this->prepare_content_ai_variables($prompt, $context);
	}

	public function generate_subject_title($context, AIPS_Subject_Run $run) {
		$instructions = $this->get_post_metadata_prompt_builder()->resolve_title_instructions($context, $run->subject);
		$prompt = $this->post_title_prompt_builder->build_for_subject($context, $run->subject, $instructions);
		$prompt = $this->prepare_content_ai_variables($prompt, $context);
		if (preg_match('/\{\{[^}]+\}\}/', $prompt)) {
			return new WP_Error('aips_title_variable', __('Unresolved variable in title instructions.', 'ai-post-scheduler'));
		}
		return $this->generate_content($prompt, array('conversation_turn' => false), 'title');
	}

    public function generate_title_for_context($context, $content = '', $ai_variables = array(), $options = array()) {
        return $this->generate_title_from_context($context, $content, $ai_variables, $options);
    }

    /**
     * Resolve AI Variables for a template.
     *
     * Extracts AI Variables from the title prompt and uses AI to generate
     * appropriate values based on the content context.
     *
     * @param object      $template Template object containing prompts.
     * @param string      $content  Generated article content for context.
     * @param object|null $voice    Optional voice object with title prompt.
     * @return array Associative array of resolved AI variable values.
     */
    public function resolve_ai_variables($template, $content, $voice = null) {
        $this->content_ai_variables = array();
        // For backward compatibility, convert to context and delegate
        $context = new AIPS_Template_Context($template, $voice, null);
        return $this->resolve_ai_variables_from_context($context, $content);
    }

    /**
     * Resolve AI Variables from a generation context.
     *
     * Extracts AI Variables from the title prompt and optional component
     * instructions, then uses AI to generate appropriate values based on the
     * content context.
     *
     * @param AIPS_Generation_Context $context Generation context.
     * @param string                  $content                 Generated article content for context.
     * @param string                  $additional_instructions Optional component instructions that can contain AI variables.
     * @return array Associative array of resolved AI variable values.
     */
    private function resolve_ai_variables_from_context($context, $content, $additional_instructions = '') {
        // Get the title prompt from context
        $title_prompt = $context->get_title_prompt();

        // For template contexts with voice, voice takes precedence
        if ($context->get_type() === 'template' && $context->get_voice_id()) {
            $voice_obj = $context->get_voice();
            if ($voice_obj && !empty($voice_obj->title_prompt)) {
                $title_prompt = $voice_obj->title_prompt;
            }
        }

        // Avoid building the content context when the title prompt does not
        // contain any AI variables to resolve.
        $ai_variables = $this->template_processor->extract_ai_variables($title_prompt);
        if ($additional_instructions !== '') {
            $ai_variables = array_values(array_unique(array_merge(
                $ai_variables,
                $this->template_processor->extract_ai_variables($additional_instructions)
            )));
        }
        $requested_variables = $ai_variables;
        if (empty($requested_variables)) {
            return array();
        }
		if ($run = AIPS_Subject_Run::current()) {
			$this->content_ai_variables = $run->variables;
		}
        $cached_variables = array_intersect_key($this->content_ai_variables, array_flip($requested_variables));
        $ai_variables = array_values(array_diff($ai_variables, array_keys($this->content_ai_variables)));
        if (empty($ai_variables)) {
            return $cached_variables;
        }

        // Build context from content prompt and generated content only when AI
        // variables are present. Use smart truncation to preserve context from
        // both beginning and end of content.
        //
        // In a conversation the article is already the preceding model turn, so
        // re-sending a truncated copy would be pure waste — and a truncation the
        // model can only reason about partially.
        if ($this->conversation !== null) {
            $context_str = 'Use the article you just wrote as the context.';
        } else {
            $context_str = "Content Prompt: " . $context->get_content_prompt() . "\n\n";
            $context_str .= "Generated Article Content:\n" . $this->smart_truncate_content($content, 2000);
        }

        return array_merge($cached_variables, $this->resolve_ai_variables_for_template_string(
            implode(' ', array_map(static function ($name) { return '{{' . $name . '}}'; }, $ai_variables)),
            $context_str,
            'ai_variables'
        ));
    }

    /**
     * Resolve custom content AI variables in a prompt before the article request,
     * leaving code examples and injected source data literal.
     *
     * @param string                  $prompt  Built content prompt.
     * @param AIPS_Generation_Context $context Generation context.
     * @return string Prompt with resolved content AI variables.
     */
    public function prepare_content_prompt($prompt, $context) {
        return $this->prepare_content_ai_variables($prompt, $context);
    }

    /**
     * Resolve custom content AI variables in a prompt before the article request,
     * leaving code examples and injected source data literal.
     *
     * @param string                  $prompt  Built content prompt.
     * @param AIPS_Generation_Context $context Generation context.
     * @return string Prompt with resolved content AI variables.
     */
    private function prepare_content_ai_variables($prompt, $context) {
		$run = AIPS_Subject_Run::current();
		$this->content_ai_variables = $run ? $run->variables : array();
        $protected_pattern = '/(<source_data\b[^>]*>[\s\S]*?<\/source_data\s*>|<pre\b[^>]*>[\s\S]*?<\/pre\s*>|<code\b[^>]*>[\s\S]*?<\/code\s*>|````[\s\S]*?````|~~~~[\s\S]*?~~~~|```[\s\S]*?```|~~~[\s\S]*?~~~|``[^`\r\n]*``|`[^`\r\n]+`)/i';
        $parts = preg_split($protected_pattern, $prompt, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $prompt;
        }
        $plain = implode("\n", array_filter($parts, static function ($index) { return $index % 2 === 0; }, ARRAY_FILTER_USE_KEY));
		$needed = array_diff($this->template_processor->extract_ai_variables($plain), array_keys($this->content_ai_variables));
		if (!$needed && !$this->content_ai_variables) {
            return $prompt;
        }
		if ($needed) {
			$names = '{{' . implode('}} {{', $needed) . '}}';
			$this->content_ai_variables += $this->resolve_ai_variables_for_template_string($names, 'Prompt: ' . $plain . "\nKnown values: " . wp_json_encode($this->content_ai_variables), 'ai_variables');
			if ($run) {
				$run->variables = $this->content_ai_variables;
				if ('' !== $run->subject) {
					AIPS_Subject_Repository::save($run);
				}
			}
		}
        if (empty($this->content_ai_variables)) {
            return $prompt;
        }
        $topic = $context->get_topic();
        foreach ($parts as $index => $part) {
            if ($index % 2 === 0) {
                $parts[$index] = $this->template_processor->process_with_ai_variables($part, $topic, $this->content_ai_variables);
            }
        }
        return implode('', $parts);
    }

    /**
     * Resolve AI variables for a template string using context text.
     *
     * @param string $template_string Template that may include AI variables.
     * @param string $context_str     Context used to resolve variable values.
     * @param string $log_type        Log component label for observability.
     * @return array Associative array of resolved AI variable values.
     */
    private function resolve_ai_variables_for_template_string($template_string, $context_str, $log_type = 'ai_variables') {
        $ai_variables = $this->template_processor->extract_ai_variables($template_string);

        if (empty($ai_variables)) {
            return array();
        }

        $resolve_prompt = $this->template_processor->build_ai_variables_prompt($ai_variables, $context_str);

        // Max tokens of 200 is sufficient for JSON responses with typical variable values.
        // This is bookkeeping rather than post content, so it reads the transcript
        // but does not append to it — the title turn should follow the article directly.
        $options = array(
            'request_type'      => 'post_ai_variables',
            'max_tokens'        => 200,
            'conversation_turn' => false,
        );
        $result = $this->generate_content($resolve_prompt, $options, $log_type);

        if (is_wp_error($result)) {
            $message = 'Failed to resolve AI variables: ' . $result->get_error_message();
            $this->logger->log($message, 'warning');
            if ($this->current_history) {
                $this->current_history->record('warning', $message, null, null, array('component' => $log_type));
            }
            return array();
        }

        $resolved_values = $this->template_processor->parse_ai_variables_response($result, $ai_variables);

        if (empty($resolved_values)) {
            $message = 'AI variables response contained no parsable variables. This may indicate invalid JSON or an unexpected format.';
            $context = array('variables' => $ai_variables, 'component' => $log_type);
            $this->logger->log($message, 'warning', $context);
            if ($this->current_history) {
                $this->current_history->record('warning', $message, array('variables' => $ai_variables, 'component' => $log_type));
            }
        } else {
            $this->logger->log('Resolved AI variables', 'info', array('variables' => $ai_variables, 'component' => $log_type));
        }

		if ($run = AIPS_Subject_Run::current()) {
			$run->variables += $resolved_values;
		}
        return $resolved_values;
    }

    /**
     * Build context text for featured image AI variable resolution.
     *
     * @param AIPS_Generation_Context $context Generation context.
     * @param string                  $content Generated content.
     * @param string                  $title   Generated title.
     * @return string
     */
    private function build_featured_image_variable_context($context, $content = '', $title = '') {
        $context_parts = array();

        if (!empty($context->get_content_prompt())) {
            $context_parts[] = 'Content Prompt: ' . $context->get_content_prompt();
        }

        if (!empty($title)) {
            $context_parts[] = 'Generated Post Title: ' . $title;
        }

        if (!empty($content)) {
            $context_parts[] = "Generated Article Content:\n" . $this->smart_truncate_content($content, 1600);
        }

		$subject = AIPS_Subject_Run::current()?->subject ?: $context->get_topic();
		if (!empty($subject)) {
			$context_parts[] = 'Topic: ' . $subject;
		}

        return implode("\n\n", $context_parts);
    }

    /**
     * Build featured image variable context for a conversational run.
     *
     * The article and title are already turns in the transcript, so only the
     * topic is worth restating.
     *
     * @param AIPS_Generation_Context $context Generation context.
     * @return string
     */
    private function build_featured_image_variable_context_conversational($context) {
        $context_parts = array('Use the article and title from this conversation as the context.');

		$subject = AIPS_Subject_Run::current()?->subject ?: $context->get_topic();
		if (!empty($subject)) {
			$context_parts[] = 'Topic: ' . $subject;
		}

        return implode("\n\n", $context_parts);
    }

    /**
     * Process featured image prompt with basic template variables and AI variables.
     *
     * Resolves any AI variables (custom {{VariableName}} placeholders not in the
     * system variable list) using the generated content and title as context,
     * then processes standard template variables such as {{topic}}.
     *
     * @param AIPS_Generation_Context $context Generation context.
     * @param string                  $content Generated article content.
     * @param string                  $title   Generated post title.
     * @return string Processed image prompt with all variables replaced.
     */
    public function process_featured_image_prompt($context, $content = '', $title = '') {
        $image_prompt = $this->post_featured_image_prompt_builder->build($context, $context->get_topic());

        if (empty($image_prompt)) {
            return '';
        }

        $topic_str = $context->get_topic();
        $resolved_ai_variables = array();

        if ($this->template_processor->has_ai_variables($image_prompt)) {
            $requested = $this->template_processor->extract_ai_variables($image_prompt);
            $this->content_ai_variables = AIPS_Subject_Run::current()?->variables ?? $this->content_ai_variables;
            $cached = array_intersect_key($this->content_ai_variables, array_flip($requested));
            $missing = array_values(array_diff($requested, array_keys($this->content_ai_variables)));

            if (!empty($missing)) {
                $image_context = ($this->conversation !== null)
                    ? $this->build_featured_image_variable_context_conversational($context)
                    : $this->build_featured_image_variable_context($context, $content, $title);

                $missing_template = implode(' ', array_map(static function ($name) { return '{{' . $name . '}}'; }, $missing));
                $resolved_ai_variables = array_merge($cached, $this->resolve_ai_variables_for_template_string($missing_template, $image_context, 'ai_variables_featured_image'));
            } else {
                $resolved_ai_variables = $cached;
            }
        }

        $processed_prompt = $this->template_processor->process_with_ai_variables($image_prompt, $topic_str, $resolved_ai_variables);

        return $this->remove_unresolved_template_placeholders($processed_prompt);
    }

    /**
     * Remove any unresolved template placeholders from a processed prompt.
     *
     * This is a defensive cleanup step for public featured image prompt
     * processing so downstream preview and generation paths never receive raw
     * {{Variable}} tokens when AI-variable resolution is partial.
     *
     * @param string $prompt Processed prompt text.
     * @return string Prompt with unresolved placeholders removed.
     */
    private function remove_unresolved_template_placeholders($prompt) {
        $prompt = (string) $prompt;
        $prompt = preg_replace('/\{\{[^{}]+\}\}/', '', $prompt);

        if (!is_string($prompt)) {
            return '';
        }

        return trim(preg_replace('/\s+/', ' ', $prompt));
    }

    /**
     * Smart truncate content to preserve key information from both beginning and end.
     *
     * Instead of simply truncating from the beginning, this method takes content
     * from both the start and end of the text to provide better context for AI
     * variable resolution. Articles often have introductions at the start and
     * conclusions/summaries at the end, both of which are valuable for context.
     *
     * @param string $content    The content to truncate.
     * @param int    $max_length Maximum total length of the result. Minimum of 100 chars.
     * @return string Truncated content with beginning and end preserved.
     */
    private function smart_truncate_content($content, $max_length = 2000) {
        $content_length = mb_strlen($content);

        // If content fits within limit, return as-is
        if ($content_length <= $max_length) {
            return $content;
        }

        // Define separator and calculate its length
        $separator = "\n\n[...]\n\n";
        $separator_length = mb_strlen($separator);

        // Ensure minimum length to avoid negative values
        $min_length = $separator_length + 40; // At least 20 chars on each end
        if ($max_length < $min_length) {
            $max_length = $min_length;
        }

        // Calculate how much to take from each end
        // Take 60% from the beginning (introductions, key points) and 40% from the end (conclusions)
        $available_length = $max_length - $separator_length;
        $start_length = (int) ($available_length * 0.6);
        $end_length = $available_length - $start_length;

        $start_content = mb_substr($content, 0, $start_length);
        $end_content = mb_substr($content, -$end_length);

        return $start_content . $separator . $end_content;
    }

    /**
     * Generate a post title based on the generated content, template, and optional voice/topic.
     *
     * Delegates title prompt construction to AIPS_Prompt_Builder_Post_Title for consistency
     * and to follow the Single Responsibility Principle.
     *
     * @param object      $template Template object containing prompts and settings.
     * @deprecated 3.7.25 Use AIPS_Title_Post_Component via AIPS_Generation_Component_Registry or AIPS_Generation_Pipeline.
     *
     * @param object|null $voice    Optional voice object with overrides.
     * @param string|null $topic    Optional topic to be injected into prompts.
     * @param string      $content  Generated article content used as context.
     * @param array       $options  AI options (e.g., model, max_tokens override).
     * @param array       $ai_variables Optional resolved AI variables.
     * @return string|WP_Error      Generated title string or WP_Error on failure.
     */
    public function generate_title($template, $voice = null, $topic = null, $content = '', $options = array(), $ai_variables = array()) {
        // For backward compatibility, convert to context and delegate
        $context = new AIPS_Template_Context($template, $voice, $topic);
        return $this->generate_title_from_context($context, $content, $ai_variables, $options);
    }

    /**
     * Generate a post title from a generation context.
     *
     * Delegates title prompt construction to AIPS_Prompt_Builder_Post_Title.
     * Strips surrounding quotes from the AI output before returning.
     *
     * @param AIPS_Generation_Context $context      Generation context.
     * @param string                  $content      Generated article content used as context.
     * @param array                   $ai_variables Optional resolved AI variables.
     * @param array                   $options      AI options (e.g., model, max_tokens override).
     * @return string|WP_Error Generated title string or WP_Error on failure.
     */
    private function generate_title_from_context($context, $content = '', $ai_variables = array(), $options = array()) {
        // In a conversation the article is the preceding model turn, so the prompt
        // refers back to it instead of carrying another full copy.
        if ($this->conversation !== null) {
            $prompt = $this->post_title_prompt_builder->build_followup($context);
        } else {
            $prompt = $this->post_title_prompt_builder->build($context, null, null, $content);
        }

        // Apply resolved AI variables so that any {{VariableName}} placeholders in the
        // title instructions are substituted before the prompt is sent to the AI.
        // Without this step, raw placeholder syntax reaches the model and causes it to
        // respond with only the variable value (e.g. a single word) instead of a full title.
        if ($run = AIPS_Subject_Run::current()) {
            $prompt = $this->prepare_content_ai_variables($prompt, $context);
            if (!empty($ai_variables)) {
                $prompt = $this->template_processor->process_with_ai_variables(
                    $prompt,
                    $run->subject,
                    $ai_variables
                );
            }
        } elseif (!empty($ai_variables)) {
            $prompt = $this->template_processor->process_with_ai_variables(
                $prompt,
                $context->get_topic(),
                $ai_variables
            );
        }

        if (!empty($options['custom_directive'])) {
            $prompt .= "\n\n" . sprintf(__('Follow this directive for the title: %s', 'ai-post-scheduler'), $options['custom_directive']);
        }

        // Request title from AI service
        $result = $this->generate_content($prompt, $options, 'title');

        if (is_wp_error($result)) {
            return $result;
        }

        $title = trim($result);

        // Strip surrounding quotes from AI responses
        $title = preg_replace('/^["\']|["\']$/', '', $title);

        return $title;
    }

    /**
     * Generate an excerpt (short summary) for a post.
     *
     * Delegates excerpt prompt construction to AIPS_Prompt_Builder_Post_Excerpt.
     * Ensures the excerpt length is within a reasonable limit and removes
     * surrounding quotes from the AI output.
     *
     * @deprecated 3.7.25 Use AIPS_Excerpt_Post_Component via AIPS_Generation_Component_Registry or AIPS_Generation_Pipeline.
     *
     * @param string                         $title   Title of the generated article.
     * @param string                         $content The article content to summarize.
     * @param object|null                    $voice   Optional voice object with excerpt instructions.
     * @param string|null                    $topic   Optional topic to be injected into prompts.
     * @param array                          $options AI options.
     * @param object|AIPS_Generation_Context $subject Optional template/author object or generation context for diversity injection.
     * @return string Excerpt string (40-60 words as prompted). Empty string on failure.
     */
    public function generate_excerpt($title, $content, $voice = null, $topic = null, $options = array(), $subject = null) {
        return $this->generate_excerpt_text($title, $content, $voice, $topic, $options, $subject);
    }

    /**
     * Non-deprecated excerpt primitive shared by the deprecated generate_excerpt()
     * wrapper and AIPS_Excerpt_Post_Component, so the component does not depend on a
     * deprecated method. (The component is the public entry point; this is the shared
     * internal implementation until the AI-Edit unification moves it.)
     *
     * @param string                         $title
     * @param string                         $content
     * @param object|null                    $voice
     * @param string|null                    $topic
     * @param array                          $options
     * @param object|AIPS_Generation_Context $subject
     * @return string Excerpt string, or empty string on failure.
     */
    public function generate_excerpt_text($title, $content, $voice = null, $topic = null, $options = array(), $subject = null) {
        // In a conversation the article and title are already turns in the
        // transcript, so neither is pasted back into the prompt.
        if ($this->conversation !== null) {
            $excerpt_prompt = $this->post_excerpt_prompt_builder->build_followup($voice, $topic);
        } else {
            $excerpt_prompt = $this->post_excerpt_prompt_builder->build($title, $content, $voice, $topic, $subject);
        }

        // Request excerpt from AI service
        $result = $this->generate_content($excerpt_prompt, $options, 'excerpt');

        if (is_wp_error($result)) {
            // Return a safe empty excerpt when excerpt generation fails
            return '';
        }

        $excerpt = trim($result);
        $excerpt = preg_replace('/^["\']|["\']$/', '', $excerpt);

        return self::truncate_excerpt($excerpt);
    }

    /**
     * Generate an excerpt from a generation context.
     *
     * @param string                  $title   Title of the generated article.
     * @param string                  $content The article content to summarize.
     * @param AIPS_Generation_Context $context Generation context.
     * @param array                   $options AI options.
     * @param bool|null               $generation_success Output parameter. Set to true on success, false on failure.
     * @return string Excerpt string (40-60 words as prompted). Empty string on failure.
     */
    private function generate_excerpt_from_context($title, $content, $context, $options = array(), &$generation_success = null) {
        // For template contexts with voice, pass voice object to prompt builder
        $voice_obj = null;
        if ($context->get_type() === 'template' && $context->get_voice_id()) {
            $voice_obj = $context->get_voice();
        }

        $topic_str = $context->get_topic();

        // In a conversation the article and title are the two preceding turns, so
        // neither is pasted back into the prompt.
        if ($this->conversation !== null) {
            $excerpt_prompt = $this->post_excerpt_prompt_builder->build_followup($voice_obj, $topic_str);
        } else {
            $excerpt_prompt = $this->post_excerpt_prompt_builder->build($title, $content, $voice_obj, $topic_str, $context);
        }

        if (!empty($options['custom_directive'])) {
            $excerpt_prompt .= "\n\n" . sprintf(__('Follow this directive for the excerpt: %s', 'ai-post-scheduler'), $options['custom_directive']);
        }

        // Request excerpt from AI service
        $result = $this->generate_content($excerpt_prompt, $options, 'excerpt');

        if (is_wp_error($result)) {
            $generation_success = false;
            // Return a safe empty excerpt when excerpt generation fails
            return '';
        }

        $generation_success = true;
        $excerpt = trim($result);
        $excerpt = preg_replace('/^["\']|["\']$/', '', $excerpt);

        return self::truncate_excerpt($excerpt);
    }

    /**
     * Safety net for excerpt length.
     *
     * The excerpt prompt asks for 40-60 words (roughly 250-350 characters) and
     * that full text is what gets stored as post_excerpt. This is only a guard
     * against a model that ignores the word limit entirely — it is NOT the SEO
     * meta-description cap. AIPS_Post_Manager::sanitize_meta_description()
     * independently trims the meta description to 160 characters, so capping
     * here as well would truncate every excerpt to less than half the length the
     * prompt asked for.
     *
     * Uses mb_substr because a byte-wise cut can land mid-character and produce
     * invalid UTF-8, and backs off to the last word boundary so the excerpt does
     * not end mid-word.
     *
     * @param string $excerpt Excerpt text.
     * @return string
     */
    public static function truncate_excerpt($excerpt) {
        $excerpt = (string) $excerpt;
        $limit   = self::EXCERPT_MAX_CHARS;

        if (mb_strlen($excerpt) <= $limit) {
            return $excerpt;
        }

        $truncated = mb_substr($excerpt, 0, $limit);
        $last_space = mb_strrpos($truncated, ' ');

        // Only back off to a word boundary when doing so keeps most of the text;
        // a very long single token should still be cut rather than emptied.
        if ($last_space !== false && $last_space >= (int) ($limit * 0.6)) {
            $truncated = mb_substr($truncated, 0, $last_space);
        }

        return rtrim($truncated);
    }

    /**
     * Request every remaining component in one structured turn.
     *
     * Collapses AI variable resolution, title, excerpt, and featured image prompt
     * into a single JSON request on the conversation that already holds the
     * article. Returns null when the turn fails or comes back unusable, in which
     * case the caller falls back to the separate per-component requests.
     *
     * @param AIPS_Generation_Context $context Generation context.
     * @return array|null Array with 'title', 'excerpt', 'image_prompt', and
     *                    'ai_variables' keys, or null to fall back.
     */
    private function generate_metadata_turn($context) {
        $image_prompt_template = '';

        if ($context->should_generate_featured_image() && $context->get_featured_image_source() === 'ai_prompt') {
            $image_prompt_template = (string) $this->post_featured_image_prompt_builder->build($context, $context->get_topic());
        }

        $content_image_templates = array();
        if ($context->has_content_images()) {
            // Only content images configured with the 'ai_prompt' source require AI-generated prompts.
            // Other sources (Unsplash keyword search, Media Library selection) do not query the model during the metadata turn.
            $configured_images = AIPS_Post_Images_Service::limited_content_images($context->get_content_images());
            foreach ($configured_images as $img) {
                $src = !empty($img->source) ? $img->source : 'ai_prompt';
                if ($src === 'ai_prompt') {
                    $order = (int) $img->placeholder_index;
                    $tpl = !empty($img->image_prompt)
                        ? $this->template_processor->process($img->image_prompt, $context->get_topic())
                        : sprintf('An illustrative editorial photograph for the article section, on the topic "%s"', AIPS_Subject_Run::current()?->subject ?: $context->get_topic());
                    $content_image_templates[$order] = $tpl;
                }
            }
        }

        // Collect the placeholders appearing across templates so the model
        // resolves them once, in the same turn that consumes them.
        $include_slug = $context->should_generate_slug();

        $title_instructions = AIPS_Subject_Run::current()?->title ? '' : $this->get_post_metadata_prompt_builder()->resolve_title_instructions($context, $context->get_topic());
        $slug_instructions  = $include_slug ? $this->post_slug_prompt_builder->resolve_slug_instructions($context, $context->get_topic()) : '';

        $extracted_variables = array_merge(
            (array) $this->template_processor->extract_ai_variables($title_instructions),
            (array) $this->template_processor->extract_ai_variables($slug_instructions),
            (array) $this->template_processor->extract_ai_variables($image_prompt_template)
        );

        foreach ($content_image_templates as $tpl) {
            $extracted_variables = array_merge($extracted_variables, (array) $this->template_processor->extract_ai_variables($tpl));
        }

        $ai_variables = array_values(array_unique($extracted_variables));
        if (!empty($this->content_ai_variables)) {
            $ai_variables = array_values(array_diff($ai_variables, array_keys($this->content_ai_variables)));
            if ($image_prompt_template !== '') {
                $image_prompt_template = $this->template_processor->process_with_ai_variables($image_prompt_template, $context->get_topic(), $this->content_ai_variables);
            }
            foreach ($content_image_templates as $order => $tpl) {
                $content_image_templates[$order] = $this->template_processor->process_with_ai_variables($tpl, $context->get_topic(), $this->content_ai_variables);
            }
        }

        $prompt = $this->get_post_metadata_prompt_builder()->build($context, $ai_variables, $image_prompt_template, $include_slug, $content_image_templates);
        if ($run = AIPS_Subject_Run::current()) {
			$prompt = $this->template_processor->process_with_ai_variables($prompt, $run->subject, $run->variables);
		}
        $schema = $this->get_post_metadata_prompt_builder()->get_schema($ai_variables, $image_prompt_template !== '', $include_slug, $content_image_templates);

        if ($this->current_history) {
            $this->current_history->record(
                'ai_request',
                'Requesting AI generation for post metadata',
                array('prompt' => $prompt),
                null,
                array('component' => 'metadata')
            );
        }

        $options = array(
            'request_type' => 'post_metadata',
            'json_schema'  => $schema,
            'max_tokens'   => 1200,
            'conversation' => $this->conversation,
        );

        $result = $this->ai_service->generate_json($prompt, $options);

        if (is_wp_error($result) || !is_array($result)) {
            $message = is_wp_error($result) ? $result->get_error_message() : 'Metadata turn returned no usable JSON.';

            $this->logger->log('Combined metadata turn failed; falling back to separate requests: ' . $message, 'warning');

            if ($this->current_history) {
                $this->current_history->record(
                    'warning',
                    'Combined metadata turn failed; falling back to separate requests: ' . $message,
                    null,
                    null,
                    array('component' => 'metadata')
                );
            }

            return null;
        }

        $title   = AIPS_Subject_Run::current()?->title ?: (isset($result['title']) ? trim((string) $result['title']) : '');
        $excerpt = isset($result['excerpt']) ? trim((string) $result['excerpt']) : '';

        // Without a title there is nothing to salvage; the fallback path produces a
        // better result than half a metadata set.
        if ($title === '') {
            $this->logger->log('Combined metadata turn returned no title; falling back to separate requests.', 'warning');

            return null;
        }

        // The conversation must reflect what the model actually produced so any
        // later turn (for example the image prompt fallback) stays coherent.
        if ($this->conversation !== null) {
            $this->conversation->add_exchange($prompt, wp_json_encode($result));
        }

        if ($this->current_history) {
            $this->current_history->record(
                'ai_response',
                'AI generation successful for post metadata',
                null,
                wp_json_encode($result),
                array('component' => 'metadata')
            );
        }

        $ai_variable_values = array();

        if (isset($result['ai_variables']) && is_array($result['ai_variables'])) {
            foreach ($result['ai_variables'] as $name => $value) {
                if (is_scalar($value)) {
                    $ai_variable_values[$name] = (string) $value;
                }
            }
        }

		if ($run = AIPS_Subject_Run::current()) {
			$run->variables += $ai_variable_values;
		}
        $image_prompt = isset($result['image_prompt']) ? trim((string) $result['image_prompt']) : '';
        $slug         = isset($result['slug']) ? trim((string) $result['slug']) : '';
        $content_image_prompts = array();
        if (isset($result['content_image_prompts']) && is_array($result['content_image_prompts'])) {
            foreach ($result['content_image_prompts'] as $k => $v) {
                if (is_scalar($v)) {
                    $content_image_prompts[$k] = trim((string) $v);
                }
            }
        }

        return array(
            'title'                 => preg_replace('/^["\']|["\']$/', '', $title),
            'slug'                  => preg_replace('/^["\']|["\']$/', '', $slug),
            'excerpt'               => $excerpt,
            'image_prompt'          => $image_prompt !== '' ? $this->remove_unresolved_template_placeholders($image_prompt) : '',
            'content_image_prompts' => $content_image_prompts,
            'ai_variables'          => $ai_variable_values,
        );
    }

    /**
     * Build a post-generation pipeline bound to this generator instance.
     *
     * @return AIPS_Generation_Pipeline
     */
    private function create_post_pipeline(): AIPS_Generation_Pipeline {
        $registry = new AIPS_Generation_Component_Registry();
        $registry->register_default_post_components($this, $this->image_service, $this->post_manager);

        $strategy = new AIPS_Post_Generation_Strategy(
            $registry,
            $this,
            $this->post_manager,
            $this->history_service,
            $this->logger
        );

        return new AIPS_Generation_Pipeline($strategy, $registry);
    }

    /**
     * Open a conversational session for the active run when enabled.
     *
     * @return void
     */
    public function open_conversation_session(): void {
        $this->start_conversation();
    }

    /**
     * Close and clear the active conversational session.
     *
     * @return void
     */
    public function close_conversation_session(): void {
        $this->end_conversation();
    }

    /**
     * Return the active conversation transcript, or null when inactive.
     *
     * @return AIPS_AI_Conversation|null
     */
    public function get_active_conversation(): ?AIPS_AI_Conversation {
        return $this->conversation;
    }

    /**
     * Whether combined metadata turn mode is active for this run.
     *
     * @return bool
     */
    public function is_metadata_turn_active(): bool {
        return $this->use_metadata_turn();
    }

    /**
     * Return source snapshots recorded during the current content prompt build.
     *
     * @return array
     */
    public function get_current_source_snapshots(): array {
        return is_array($this->current_source_snapshots) ? $this->current_source_snapshots : array();
    }

    /**
     * Execute the content generation, normalization, and leading-title strip stage.
     *
     * @param AIPS_Generation_Context $context            Generation context.
     * @param array                   $component_statuses Initial component statuses.
     * @param float                   $generation_start   Run start timestamp.
     * @return string|WP_Error
     */
    public function run_content_stage(AIPS_Generation_Context $context, array $component_statuses, float $generation_start) {
        $content = $this->generate_and_normalize_content($context, $component_statuses, $generation_start);
        if (is_wp_error($content)) {
            return $content;
        }

        return $this->strip_leading_title_block_from_content($content);
    }

    /**
     * Execute the metadata resolution stage (combined turn + excerpt fallback + gated content image deficit recovery + slug telemetry).
     *
     * @param AIPS_Generation_Context $context Generation context.
     * @param string                  $content Generated post content.
     * @return array
     */
    public function run_metadata_stage(AIPS_Generation_Context $context, string $content): array {
        return $this->generate_and_resolve_metadata($context, $content);
    }

    /**
     * Execute the preview content generation stage without persisting history failures.
     *
     * @param AIPS_Generation_Context $context Generation context.
     * @return string|WP_Error
     */
    public function run_preview_content_stage(AIPS_Generation_Context $context) {
        $this->current_source_snapshots = array();

        $content_prompt                  = $this->post_content_prompt_builder->build($context);
        $content_prompt                  = $this->prepare_content_ai_variables($content_prompt, $context);
        $this->pending_sources_selection = $this->post_content_prompt_builder->get_sources_selection();

        $content_context = $this->prompt_builder->build_content_context($context);
        $content_options = array();

        if (!empty($content_context)) {
            $content_options['context'] = $content_context;
        }

        $content = $this->generate_content($content_prompt, $content_options, 'content_preview');
        if (is_wp_error($content)) {
            return $content;
        }

        $content = $this->normalize_generated_content_for_wordpress($content);
        return $this->strip_leading_title_block_from_content($content);
    }

    /**
     * Execute standalone (non-metadata-turn) preview metadata generation.
     *
     * @param AIPS_Generation_Context $context Generation context.
     * @param string                  $content Generated preview content.
     * @return array{title:string,excerpt:string,slug:string}
     */
    public function run_preview_standalone_metadata(AIPS_Generation_Context $context, string $content): array {
        $ai_variables = $this->resolve_ai_variables_from_context($context, $content);

        $title = AIPS_Subject_Run::current()?->title ?: $this->generate_title_from_context($context, $content, $ai_variables);
        if (is_wp_error($title)) {
            $title = __('Error generating title', 'ai-post-scheduler');
        }

        $excerpt = $this->generate_excerpt_from_context($title, $content, $context);
        $slug    = '';

        if ($context->should_generate_slug()) {
            $slug_success   = false;
            $generated_slug = $this->generate_slug_from_context($context, $content, $title, array(), $slug_success);
            if (!is_wp_error($generated_slug) && $slug_success && '' !== trim((string) $generated_slug)) {
                $slug = trim((string) $generated_slug);
            } else {
                $slug = sanitize_title($title);
            }
        }

        return array(
            'title'   => (string) $title,
            'excerpt' => (string) $excerpt,
            'slug'    => (string) $slug,
        );
    }

    /**
     * Public bridge for featured image component resolution and attachment.
     *
     * @param AIPS_Generation_Context $context                  Generation context.
     * @param int                     $post_id                  WordPress post ID.
     * @param string                  $title                    Post title.
     * @param bool|null               $component_success        Output flag.
     * @param string                  $content                  Post content.
     * @param string|null             $precomputed_image_prompt Optional precomputed prompt.
     * @return int|false
     */
    public function resolve_and_attach_featured_image(
        AIPS_Generation_Context $context,
        int $post_id,
        string $title,
        &$component_success = null,
        string $content = '',
        ?string $precomputed_image_prompt = null
    ) {
        return $this->set_featured_image_from_context(
            $context,
            $post_id,
            $title,
            $component_success,
            $content,
            $precomputed_image_prompt
        );
    }

    /**
     * Public bridge for content images component generation and injection.
     *
     * @param AIPS_Generation_Context $context             Generation context.
     * @param int                     $post_id             WordPress post ID.
     * @param string                  $title               Post title.
     * @param string                  $content             Post content.
     * @param array                   $precomputed_prompts Optional precomputed prompts.
     * @return array{content:string,success:bool}
     */
    public function generate_and_inject_content_images(
        AIPS_Generation_Context $context,
        int $post_id,
        string $title,
        string $content,
        array $precomputed_prompts = array()
    ): array {
        return $this->generate_and_inject_post_images($context, $post_id, $title, $content, $precomputed_prompts);
    }

    /**
     * Generate a preview of a post from a context without creating it in WordPress.
     *
     * Delegates through AIPS_Generation_Pipeline and AIPS_Post_Generation_Strategy.
     *
     * @param AIPS_Generation_Context $context Generation context.
     * @return array|WP_Error Array with title, slug, content, excerpt, image prompt, and post_images, or WP_Error.
     */
    public function generate_preview($context) {
        return $this->create_post_pipeline()->execute_preview($context);
    }

    /**
     * Execute full post generation and return the typed AIPS_Generation_Result DTO.
     *
     * @param AIPS_Generation_Context $context Generation context.
     * @return AIPS_Generation_Result
     */
    public function generate_post_result(AIPS_Generation_Context $context): AIPS_Generation_Result {
        return $this->create_post_pipeline()->execute($context);
    }

    /**
     * Main entry point to generate a post from a context (template, topic, etc.).
     *
     * Supports both legacy template-based calls and new context-based calls.
     *
     * Steps performed:
     * 1. Start a generation session and create a history record
     * 2. Build content prompt and request body content from AI
     * 3. Generate title and excerpt
     * 4. Create the WordPress post and optionally the featured image
     * 5. Complete session, update history, and dispatch hooks
     *
     * @deprecated 3.7.25 Passing a raw template object is deprecated; prefer AIPS_Generation_Pipeline::execute() or generate_post_result() with an AIPS_Generation_Context.
     *
     * @param object|AIPS_Generation_Context $template_or_context Template object (legacy) or Generation Context.
     * @param object|null $voice Optional voice object with overrides (legacy).
     * @param string|null $topic Optional topic to be injected into prompts (legacy).
     * @param array|null $trigger Optional trigger info for legacy template calls:
     *                            'creation_method' (e.g. 'bulk_generate', 'retry') and
     *                            'trigger_context' (e.g. array('detail' => 'Planner bulk job')).
     * @return int|WP_Error ID of created post or WP_Error on failure.
     */
    public function generate_post($template_or_context, $voice = null, $topic = null, $trigger = null) {
        // Check if we're using the new context-based approach
        if ($template_or_context instanceof AIPS_Generation_Context) {
            $result = $this->generate_post_from_context($template_or_context);

            if (is_wp_error($result) && !in_array($template_or_context->get_creation_method(), array('scheduled', 'catchup'), true)) {
                $this->emit_generation_failure_notification($template_or_context, $result);
            }

            return $result;
        }

        // Legacy template-based approach - convert to context and delegate
        $template = $template_or_context;
        $trigger = is_array($trigger) ? $trigger : array();
        $context = new AIPS_Template_Context(
            $template,
            $voice,
            $topic,
            !empty($trigger['creation_method']) ? (string) $trigger['creation_method'] : null
        );
        if (!empty($trigger['trigger_context']) && is_array($trigger['trigger_context'])) {
            $context->set_trigger_context($trigger['trigger_context']);
        }
        $result = $this->generate_post_from_context($context);

        if (is_wp_error($result)) {
            $this->emit_generation_failure_notification($context, $result);
        }

        return $result;
    }

    /**
     * Generate a post from a Generation Context.
     *
     * Delegates to AIPS_Generation_Pipeline + AIPS_Post_Generation_Strategy and
     * returns the legacy int|WP_Error shape for backward compatibility.
     *
     * @param AIPS_Generation_Context $context Generation context.
     * @return int|WP_Error ID of created post or WP_Error on failure.
     */
    private function generate_post_from_context($context) {
        $pipeline = $this->create_post_pipeline();
        $result   = $pipeline->execute($context);

        if ($result->has_post()) {
            return (int) $result->post_id;
        }

        $strategy = $pipeline->get_strategy();
        if ($strategy instanceof AIPS_Post_Generation_Strategy) {
            $last_error = $strategy->get_last_error();
            if ($last_error instanceof WP_Error) {
                return $last_error;
            }
        }

        $errors = $result->get_errors();
        $message = !empty($errors) ? $errors[0] : __('Post generation failed.', 'ai-post-scheduler');

        return new WP_Error('generation_failed', $message);
    }

    /**
     * Record source selection diagnostics and snapshot usage once a prompt is submitted.
     *
     * @param array $selection Source selection payload from AIPS_Prompt_Builder::build_sources_selection().
     * @return void
     */
    private function submit_sources_selection(array $selection) {
        foreach ($selection['diagnostics'] ?? array() as $diagnostic) {
            $reason = $diagnostic['reason'] ?? '';
            $this->logger->log('Source selection warning: ' . $reason, 'warning', $diagnostic);
            if ($this->current_history) {
                $this->current_history->record(
                    'warning',
                    $this->get_source_selection_warning_message($reason),
                    $diagnostic,
                    null,
                    array('component' => 'content', 'source_selection_diagnostic' => $diagnostic)
                );
            }
        }
        $snapshots = $selection['snapshots'] ?? array();
        $this->prompt_builder->record_sources_usage($snapshots);
        if ($snapshots) {
            $this->record_source_snapshots_injected($snapshots, $selection['group_ids'] ?? array(), $selection['sources'] ?? array());
            do_action('aips_source_snapshots_injected', $snapshots, $selection['group_ids'] ?? array(), $selection['sources'] ?? array());
        }
    }

    /**
     * Map a source selection diagnostic reason to a clear History warning message.
     *
     * @param string $reason Diagnostic reason code.
     * @return string Localized warning message.
     */
    private function get_source_selection_warning_message($reason) {
        if ('no_groups' === $reason || 'no_active_sources' === $reason) {
            return __('No sources or sources selected are disabled. Continuing generation without source references.', 'ai-post-scheduler');
        }

        return __('Source selection needs attention.', 'ai-post-scheduler');
    }

    public function record_source_snapshots_injected($snapshots, $term_ids = array(), $sources = array()) {
        if (empty($snapshots) || !is_array($snapshots)) {
            return;
        }

        $normalized = array();
        $ids = array();

        foreach ($snapshots as $snapshot) {
            if (empty($snapshot['source_data_id'])) {
                continue;
            }

            $source_data_id = absint($snapshot['source_data_id']);
            $ids[] = $source_data_id;
            $normalized[] = array(
                'source_data_id' => $source_data_id,
                'source_id'      => isset($snapshot['source_id']) ? absint($snapshot['source_id']) : 0,
                'label'          => isset($snapshot['label']) ? sanitize_text_field($snapshot['label']) : '',
                'url'            => isset($snapshot['url']) ? esc_url_raw($snapshot['url']) : '',
                'page_title'     => isset($snapshot['page_title']) ? sanitize_text_field($snapshot['page_title']) : '',
                'fetched_at'     => isset($snapshot['fetched_at']) ? absint($snapshot['fetched_at']) : 0,
                'char_count'     => isset($snapshot['char_count']) ? absint($snapshot['char_count']) : 0,
            );
        }

        if (empty($normalized)) {
            return;
        }

        $this->current_source_snapshots = $normalized;

        if ($this->current_history) {
            $this->current_history->record(
                'activity',
                __('Injected source snapshots into content prompt', 'ai-post-scheduler'),
                array(
                    'source_data_ids' => array_values(array_unique($ids)),
                    'snapshots'       => $normalized,
                ),
                null,
                array(
                    'component'         => 'content',
                    'source_data_ids'   => array_values(array_unique($ids)),
                    'source_snapshots'  => $normalized,
                    'source_group_ids'  => array_map('absint', (array) $term_ids),
                )
            );
        }
    }

    /**
     * Emit a generation failure notification for non-scheduled runs.
     *
     * @param AIPS_Generation_Context $context Generation context.
     * @param WP_Error                $error   Error object.
     * @return void
     */
    private function emit_generation_failure_notification($context, WP_Error $error) {
        // A duplicate skip is a configured outcome, not a failure.
        if (AIPS_Schedule_Result_Handler::is_duplicate_skip($error)) {
            return;
        }

        $resource_label = __('Manual generation', 'ai-post-scheduler');
        $dedupe_parts = array('generation_failed', $context->get_type(), $context->get_id(), $error->get_error_code());

        $effective_context = AIPS_Campaign_Context::unwrap($context);

        if ($effective_context instanceof AIPS_Template_Context) {
            $template = $effective_context->get_template();
            if ($template && !empty($template->name)) {
                $resource_label = sprintf(__('template "%s"', 'ai-post-scheduler'), $template->name);
            }
        } elseif ($effective_context instanceof AIPS_Topic_Context && !empty($effective_context->get_topic())) {
            $resource_label = sprintf(__('author topic "%s"', 'ai-post-scheduler'), $effective_context->get_topic());
        }

        do_action('aips_generation_failed', array(
            'resource_label'  => $resource_label,
            'error_code'      => $error->get_error_code(),
            'error_message'   => $error->get_error_message(),
            'context_type'    => $context->get_type(),
            'context_id'      => $context->get_id(),
            'history_id'      => $this->current_history ? $this->current_history->get_id() : 0,
            'creation_method' => $context->get_creation_method(),
            'topic'           => $context->get_topic(),
            'url'             => AIPS_Admin_Menu_Helper::get_page_url('history'),
            'dedupe_key'      => implode('_', array_map('sanitize_key', array_map('strval', $dedupe_parts))),
            'dedupe_window'   => 900,
        ));
    }

    /**
     * Generate or select and set the featured image for a post from a context.
     *
     * Uses the context configuration to decide the source (AI prompt,
     * Unsplash, or media library). Logs any errors into the current
     * generation session.
     *
     * @param AIPS_Generation_Context $context Generation context.
     * @param int                     $post_id ID of the post to attach the image to.
     * @param string                  $title   Title of the generated post, used as image alt text/context.
     * @return int|null ID of the featured image attachment or null on failure/disabled.
     */
    private function set_featured_image_from_context($context, $post_id, $title, &$component_success = null, $content = '', $precomputed_image_prompt = null) {
        $featured_image_id = null;
        $featured_image_source = '';

        if (!$context->should_generate_featured_image()) {
            $component_success = true;
            return null;
        }

        $featured_image_source = $context->get_featured_image_source();
        $allowed_sources = array('ai_prompt', 'unsplash', 'media_library');

        if (!in_array($featured_image_source, $allowed_sources, true)) {
            $featured_image_source = 'ai_prompt';
        }

        $image_generation_start = microtime(true);
        $featured_image_result = null;

        if ($featured_image_source === 'unsplash') {
            if (!$this->image_service->has_unsplash_access_key()) {
                $component_success = false;
                $skip_message = __('Unsplash API key is missing, skipped featured image generation', 'ai-post-scheduler');
                $this->logger->log($skip_message, 'warning');

                if ($this->current_history) {
                    $this->current_history->record(
                        'warning',
                        $skip_message,
                        array('source' => 'unsplash'),
                        null,
                        array('component' => 'featured_image', 'reason' => 'unsplash_key_missing')
                    );
                    $this->current_history->record(
                        'metric_generation_result',
                        'Featured image generation metric snapshot',
                        array(
                            'outcome'          => 'failed',
                            'duration_seconds' => 0,
                            'image_attempted'  => true,
                            'image_success'    => false,
                            'image_source'     => 'unsplash',
                        ),
                        null,
                        array('component' => 'featured_image')
                    );
                }

                do_action('aips_integration_error', array(
                    'title'          => __('Unsplash Integration Error', 'ai-post-scheduler'),
                    'error_message'  => __('Featured image generation attempt requested with Unsplash, but there is no API key set.', 'ai-post-scheduler'),
                    'message'        => __('Featured image generation attempt requested with Unsplash, but there is no API key set.', 'ai-post-scheduler'),
                    'error_code'     => 'unsplash_key_missing',
                    'request_type'   => 'featured_image_unsplash',
                    'dedupe_key'     => 'integration_error_unsplash_key_missing',
                    'dedupe_window'  => 1800,
                    'url'            => admin_url('admin.php?page=aips-settings&tab=settings-api-keys#aips_api_keys_section_card'),
                ));

                return null;
            }

            // Search by the short subject; {{topic}} now holds the full headline.
            $keywords = AIPS_Subject_Run::migrate_title((string) $context->get_unsplash_keywords());
            $topic_str = $context->get_topic();

            $processed_keywords = $this->template_processor->process($keywords, $topic_str);
            $featured_image_result = $this->image_service->fetch_and_upload_unsplash_image($processed_keywords, $title);

            if (!is_wp_error($featured_image_result)) {
                $featured_image_id = $featured_image_result;

                $this->post_manager->set_featured_image($post_id, $featured_image_id);
                $component_success = true;
            }
        } elseif ($featured_image_source === 'media_library') {
            $media_ids = $context->get_media_library_ids();
            $featured_image_result = $this->image_service->select_media_library_image($media_ids);

            if (!is_wp_error($featured_image_result)) {
                $this->post_manager->set_featured_image($post_id, $featured_image_result);

                $featured_image_id = $featured_image_result;
                $component_success = true;
            }
        } elseif ($context->get_image_prompt()) {
            // The combined metadata turn already produced a fully resolved prompt;
            // reuse it rather than spending another call to rebuild the same thing.
            $processed_image_prompt = ($precomputed_image_prompt !== null && $precomputed_image_prompt !== '')
                ? $precomputed_image_prompt
                : $this->process_featured_image_prompt($context, $content, $title);

            // Log AI request for featured image
            if ($this->current_history) {
                $this->current_history->record(
                    'ai_request',
                    "Requesting AI generation for featured image",
                    array(
                        'prompt' => $processed_image_prompt,
                        'title' => $title,
                    ),
                    null,
                    array('component' => 'featured_image')
                );
            }

            $featured_image_result = $this->image_service->generate_and_upload_featured_image($processed_image_prompt, $title);

            if (!is_wp_error($featured_image_result)) {
                $featured_image_id = $featured_image_result;

                $this->post_manager->set_featured_image($post_id, $featured_image_id);
                $component_success = true;

                // Log successful featured image generation
                if ($this->current_history) {
                    $this->current_history->record(
                        'ai_response',
                        "Featured image generated successfully",
                        null,
                        array('featured_image_id' => $featured_image_id),
                        array('component' => 'featured_image')
                    );
                }
            }
        } else {
            $featured_image_result = new WP_Error('missing_image_prompt', __('Image prompt is required to generate a featured image.', 'ai-post-scheduler'));
        }

        if (is_wp_error($featured_image_result)) {
            $component_success = false;
            $this->logger->log('Featured image handling failed: ' . $featured_image_result->get_error_message(), 'error');

            // Log featured image generation error
            if ($this->current_history) {
                $this->current_history->record(
                    'error',
                    "Featured image generation failed: " . $featured_image_result->get_error_message(),
                    array('prompt' => isset($processed_image_prompt) ? $processed_image_prompt : ''),
                    null,
                    array('component' => 'featured_image', 'error' => $featured_image_result->get_error_message())
                );
            }
        }

        if ($this->current_history) {
            $this->current_history->record(
                'metric_generation_result',
                'Featured image generation metric snapshot',
                array(
                    'outcome'          => is_wp_error($featured_image_result) ? 'failed' : 'completed',
                    'duration_seconds' => (int) round( microtime(true) - $image_generation_start ),
                    'image_attempted'  => true,
                    'image_success'    => !is_wp_error($featured_image_result),
                    'image_source'     => $featured_image_source,
                ),
                null,
                array('component' => 'featured_image')
            );
        }

        return $featured_image_id;
    }

    /**
     * Generate and inject post content images into post content.
     *
     * @param AIPS_Generation_Context $context Current generation context.
     * @param int                     $post_id Post ID.
     * @param string                  $title   Post title.
     * @param string                  $content Current post content HTML.
     * @return array Array with 'content' and 'success' (true when every image resolved) keys.
     */
    private function generate_and_inject_post_images($context, $post_id, $title, $content, $precomputed_prompts = array()) {
        $images = AIPS_Post_Images_Service::with_placeholder_indexes($context->get_content_images());
        if (empty($images)) {
            return array('content' => $content, 'success' => true);
        }

        $generated_repo = new AIPS_Post_Images_Generated_Repository();
        $history_id = $this->current_history ? $this->current_history->get_id() : 0;
        $total_images = count($images);
        $all_succeeded = true;

        foreach ($images as $img) {
            $order     = (int) $img->placeholder_index;
            $source    = !empty($img->source) ? $img->source : 'ai_prompt';
            $placement = !empty($img->placement) ? $img->placement : 'auto';
            $caption   = !empty($img->caption) ? $img->caption : '';

            $precomputed = isset($precomputed_prompts[$order])
                ? $precomputed_prompts[$order]
                : (isset($precomputed_prompts[(string) $order]) ? $precomputed_prompts[(string) $order] : null);

            $resolved = $this->resolve_post_image($img, $title, AIPS_Subject_Run::current()?->subject ?: $context->get_topic(), $precomputed);
            $is_success = $resolved['attachment_id'] > 0;
            $all_succeeded = $all_succeeded && $is_success;

            $gen_id = (int) $generated_repo->create(array(
                'post_id'         => $post_id,
                'history_id'      => $history_id,
                'config_image_id' => !empty($img->id) ? (int) $img->id : 0,
                'image_index'     => $order,
                'attachment_id'   => $resolved['attachment_id'],
                'image_source'    => $source,
                'image_prompt'    => $resolved['prompt'],
                'image_url'       => $resolved['image_url'],
                'placement'       => $placement,
                'status'          => $is_success ? 'completed' : 'failed',
                'error_message'   => $resolved['error'],
            ));

            $markup = $is_success
                ? $this->build_post_image_markup($gen_id, $resolved['attachment_id'], $resolved['image_url'], $title, $caption)
                : sprintf('<!-- aips-image-placeholder id="%d" -->', $gen_id);

            $content = $this->inject_single_post_image($content, $order, $placement, $markup, $total_images);
        }

        $content = AIPS_Post_Images_Service::strip_unresolved_placeholders($content);

        return array('content' => $content, 'success' => $all_succeeded);
    }

    /**
     * Produce the attachment for one post image configuration.
     *
     * Shared by first-time generation and AI Edit regeneration so both honour
     * the same sources, keywords and prompt processing.
     *
     * @param object      $image Image configuration (source, image_prompt, unsplash_keywords, media_ids).
     * @param string      $title Post title.
     * @param string|null $topic Generation topic.
     * @return array Array with 'attachment_id', 'image_url', 'prompt' and 'error' keys.
     */
    public function resolve_post_image($image, $title, $topic, $precomputed_prompt = null) {
        $source = !empty($image->source) ? $image->source : 'ai_prompt';
        $resolved = array(
            'attachment_id' => 0,
            'image_url'     => '',
            'prompt'        => '',
            'error'         => '',
        );

        if (!in_array($source, AIPS_Config::get_instance()->get_allowed_image_sources(), true)) {
            $resolved['error'] = __('This image source is disabled in Settings.', 'ai-post-scheduler');
            return $resolved;
        }

        if ($source === 'unsplash') {
            if (!$this->image_service->has_unsplash_access_key()) {
                $resolved['error'] = __('Unsplash API key is missing.', 'ai-post-scheduler');
                return $resolved;
            }

            $keywords = AIPS_Subject_Run::migrate_title(!empty($image->unsplash_keywords) ? (string) $image->unsplash_keywords : '');
            $resolved['prompt'] = $this->template_processor->process($keywords, $topic);
            $result = $this->image_service->fetch_and_upload_unsplash_image($resolved['prompt'], $title);
        } elseif ($source === 'media_library') {
            $result = $this->image_service->select_media_library_image(!empty($image->media_ids) ? $image->media_ids : '');
        } else {
            if (!empty($precomputed_prompt)) {
                $resolved['prompt'] = (string) $precomputed_prompt;
            } elseif (!empty($image->image_prompt)) {
                $raw_prompt = $image->image_prompt;
                if ($this->template_processor->has_ai_variables($raw_prompt)) {
                    $requested = $this->template_processor->extract_ai_variables($raw_prompt);
                    $this->content_ai_variables = AIPS_Subject_Run::current()?->variables ?? $this->content_ai_variables;
                    $cached = array_intersect_key($this->content_ai_variables, array_flip($requested));
                    $missing = array_values(array_diff($requested, array_keys($this->content_ai_variables)));

                    if (!empty($missing)) {
                        $missing_template = implode(' ', array_map(static function ($name) { return '{{' . $name . '}}'; }, $missing));
                        $ai_vars = array_merge($cached, $this->resolve_ai_variables_for_template_string($missing_template, $topic, 'ai_variables_content_image'));
                    } else {
                        $ai_vars = $cached;
                    }
                    $resolved['prompt'] = $this->template_processor->process_with_ai_variables($raw_prompt, $topic, $ai_vars);
                } else {
                    $resolved['prompt'] = $this->template_processor->process($raw_prompt, $topic);
                }
            } else {
                $resolved['prompt'] = sprintf('An illustrative editorial photograph for the article section titled "%s", on the topic "%s"', $title, $topic);
            }
            $resolved['prompt'] = $this->remove_unresolved_template_placeholders($resolved['prompt']);
            $result = $this->image_service->generate_and_upload_featured_image($resolved['prompt'], $title);
        }

        if (is_wp_error($result)) {
            $resolved['error'] = $result->get_error_message();
            return $resolved;
        }

        $resolved['attachment_id'] = (int) $result;
        $resolved['image_url'] = (string) wp_get_attachment_url($resolved['attachment_id']);

        return $resolved;
    }

    /**
     * Build the figure markup for a generated post image.
     *
     * @param int    $generated_id  Generated image row ID.
     * @param int    $attachment_id Attachment ID.
     * @param string $image_url     Attachment URL.
     * @param string $title         Post title, used when the attachment has no alt text.
     * @param string $caption       Optional caption.
     * @return string Figure HTML.
     */
    public function build_post_image_markup($generated_id, $attachment_id, $image_url, $title, $caption = '') {
        $alt = get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
        if (empty($alt)) {
            $alt = $title;
        }

        return sprintf(
            '<figure class="wp-block-image size-large" data-aips-image-id="%d"><img src="%s" alt="%s" class="wp-image-%d"/>%s</figure>',
            $generated_id,
            esc_url($image_url),
            esc_attr($alt),
            $attachment_id,
            !empty($caption) ? sprintf('<figcaption class="wp-element-caption">%s</figcaption>', esc_html($caption)) : ''
        );
    }

    /**
     * Inject a single post image markup into content by replacing placeholder or fallback DOM injection.
     *
     * @param string $content      Post content HTML.
     * @param int    $order        Image index / order number.
     * @param string $placement    Placement rule ('auto', 'after_section_1', etc.).
     * @param string $markup       HTML markup to inject.
     * @param int    $total_images Number of images being distributed through the post.
     * @return string Updated post content.
     */
    public function inject_single_post_image($content, $order, $placement, $markup, $total_images = 1) {
        // Pattern for placeholder: [post_image index="N"] or [post_image index=N] or [post_image index='N']
        $pattern = '/<p>\s*\[post_image\s+index=["\']?' . preg_quote((string) $order, '/') . '["\']?\s*\]\s*<\/p>|\[post_image\s+index=["\']?' . preg_quote((string) $order, '/') . '["\']?\s*\]/i';

        if (preg_match($pattern, $content)) {
            // A callback keeps "$" and "\" in the markup (e.g. a title used as alt text) literal.
            return preg_replace_callback($pattern, static function () use ($markup) {
                return "\n" . $markup . "\n";
            }, $content, 1);
        }

        // Fallback: If placeholder was omitted by LLM, inject based on placement rule
        if ($placement !== 'auto' && preg_match('/^after_section_(\d+)$/', $placement, $matches)) {
            $section_num = (int) $matches[1];
            if (preg_match_all('/<h[2-4][^>]*>.*?<\/h[2-4]>/is', $content, $headings, PREG_OFFSET_CAPTURE)) {
                if (isset($headings[0][$section_num - 1])) {
                    $heading_match = $headings[0][$section_num - 1];
                    $heading_end = $heading_match[1] + strlen($heading_match[0]);
                    $after_heading = substr($content, $heading_end);
                    if (preg_match('/<\/p>/i', $after_heading, $p_match, PREG_OFFSET_CAPTURE)) {
                        $insert_pos = $heading_end + $p_match[0][1] + strlen($p_match[0][0]);
                        return substr($content, 0, $insert_pos) . "\n" . $markup . "\n" . substr($content, $insert_pos);
                    }
                    return substr($content, 0, $heading_end) . "\n" . $markup . "\n" . substr($content, $heading_end);
                }
            }
        }

        // Fallback for 'auto' or when targeted section is not found: spread the
        // images evenly across the post's paragraphs.
        if (preg_match_all('/<\/p>/i', $content, $paragraphs, PREG_OFFSET_CAPTURE)) {
            $total_p = count($paragraphs[0]);
            $count = max(1, (int) $total_images);
            $position = max(1, min($count, (int) $order));
            // 1-based position: image 2 of 3 lands between image 1 and image 3.
            $target_p_index = (int) floor((($position - 0.5) / $count) * $total_p);
            $target_p_index = min($total_p - 1, max(0, $target_p_index));
            $p_match = $paragraphs[0][$target_p_index];
            $insert_pos = $p_match[1] + strlen($p_match[0]);
            return substr($content, 0, $insert_pos) . "\n" . $markup . "\n" . substr($content, $insert_pos);
        }

        return $content . "\n" . $markup;
    }

    /**
     * Normalize generated content so post bodies are consistently stored as HTML.
     *
     * Public so diagnostic surfaces can show the exact before/after of this step
     * without re-implementing it; it is a pure transform with no side effects.
     *
     * @param string $content Raw generated content.
     * @return string Sanitized HTML content.
     */
    public function normalize_generated_content_for_wordpress($content) {
        if (!is_string($content)) {
            return '';
        }

        $normalized_content = trim($content);

        if ($normalized_content === '') {
            return '';
        }

        if ( $this->markdown_parser && $this->markdown_parser->is_markdown( $normalized_content ) && ! $this->markdown_parser->contains_html( $normalized_content ) ) {
            $normalized_content = $this->markdown_parser->parse( $normalized_content );
        }

        return wp_kses_post($normalized_content);
    }

    /**
     * Remove a prepended title block from generated content when present.
     *
     * Some models occasionally emit an article title at the start of content
     * (for example as <h1>Title</h1> or Markdown "# Title"). WordPress already
     * renders the post title separately, so keeping this heading creates a
     * duplicated "second title" in the article body.
     *
     * @param string $content Generated content.
     * @return string Content without a leading title block.
     */
    public function strip_leading_title_block_from_content($content) {
        if (!is_string($content)) {
            return '';
        }

        $cleaned = ltrim($content);

        // Remove a leading HTML <h1>...</h1> title block.
        $cleaned = preg_replace('/^<h1\b[^>]*>[\s\S]*?<\/h1>\s*/i', '', $cleaned, 1);

        // Remove a leading Markdown "# Title" block when Markdown slipped through.
        $cleaned = preg_replace('/^#\\s+[^\\n]+\\s*/u', '', $cleaned, 1);


        return ltrim((string) $cleaned);
    }

    /**
     * Set the history container for logging
     *
     * Allows external code to set a specific history container for logging.
     * Useful for component regeneration where we want to log to a specific container.
     *
     * @param AIPS_History_Container $history_container History container instance
     */
    public function set_history_container($history_container) {
        $this->current_history = $history_container;
    }

	/**
	 * Generates and normalizes the post content.
	 *
	 * @param AIPS_Generation_Context $context            Generation context.
	 * @param array                   $component_statuses Current component statuses for failure diagnostics.
	 * @param float                   $generation_start   Generation start timestamp.
	 * @return string|WP_Error
	 */
	private function generate_and_normalize_content($context, $component_statuses, $generation_start) {
		// Build the full content prompt from context and capture source snapshot usage.
		$this->current_source_snapshots = array();
		$content_prompt = $this->post_content_prompt_builder->build($context);
		$content_prompt = $this->prepare_content_ai_variables($content_prompt, $context);
		$this->pending_sources_selection = $this->post_content_prompt_builder->get_sources_selection();

		if ($this->current_history) {
			$this->current_history->record(
				'log',
				'Built content prompt',
				array('prompt' => isset($content_prompt) ? $content_prompt : ''),
				null,
				array('component' => 'content')
			);
		}

		// Build contextual instructions to pass through AI Engine context channel.
		$content_context = $this->prompt_builder->build_content_context($context);
		$content_options = array();

		if (!empty($content_context)) {
			$content_options['context'] = $content_context;
		}

		$content = $this->generate_content($content_prompt, $content_options, 'content');
		$content_error = null;

		if (is_wp_error($content)) {
			$content_error = $content;
			$this->current_history->record_error($content->get_error_message(), array(
				'component' => 'content',
				'prompt'    => $content_prompt,
			));
			$content = '';
		}

		$content = $this->normalize_generated_content_for_wordpress($content);
		$content = $this->strip_leading_title_block_from_content($content);

		if ($content !== '' && null === $content_error) {
			$validator          = new AIPS_Generation_Component_Validator();
			$content_validation = $validator->validate_content($content, array(
				'min_words'     => (int) apply_filters('aips_generator_content_min_words', 1),
				'require_block' => (bool) apply_filters('aips_generator_content_require_block', false),
			));
			if (!$content_validation['valid']) {
				$content_error = new WP_Error(
					'invalid_content',
					sprintf(
						/* translators: %s: validation failure reason */
						__('Generated post content failed quality validation (%s).', 'ai-post-scheduler'),
						$content_validation['reason']
					)
				);
				if ($this->current_history) {
					$this->current_history->record_error($content_error->get_error_message(), array(
						'component' => 'content',
						'reason'    => $content_validation['reason'],
					));
				}
				$content = '';
			}
		}

		if ($content === '') {
			// Keep the provider's reason (rate limit, timeout, quota...) on the run, so
			// History and the returned error say why instead of only that it failed.
			$cause_code    = $content_error ? (string) $content_error->get_error_code() : 'empty_content';
			$cause_message = $content_error
				? (string) $content_error->get_error_message()
				: __('The AI returned no usable content.', 'ai-post-scheduler');

			$error_message = sprintf(
				/* translators: %s: underlying reason the content request failed */
				__('Post generation failed before a usable Post Content could be created. Cause: %s', 'ai-post-scheduler'),
				$cause_message
			);

			$error = new WP_Error(
				'aips_generation_missing_required_content',
				$error_message,
				array(
					'component_statuses' => $component_statuses,
					'cause_code'         => $cause_code,
					'cause_message'      => $cause_message,
				)
			);

			$this->current_history->complete_failure($error_message, array(
				'component'          => 'post_content',
				'component_statuses' => $component_statuses,
				'content_length'     => mb_strlen($content),
				'cause_code'         => $cause_code,
				'cause_message'      => $cause_message,
			));

			$this->current_history->record(
				'metric_generation_result',
				'Generation failed - required Post Content was not generated',
				array(
					'outcome'          => 'failed',
					'duration_seconds' => (int) round(microtime(true) - $generation_start),
					'image_attempted'  => false,
					'image_success'    => null,
				)
			);

			$this->logger->log('Post generation failed before post creation', 'error', array(
				'context_type'       => $context->get_type(),
				'context_id'         => $context->get_id(),
				'component_statuses' => $component_statuses,
			));

			$this->end_conversation();

			return $error;
		}

		return $content;
	}

	/**
	 * Generates and resolves metadata components.
	 *
	 * @param AIPS_Generation_Context $context Generation context.
	 * @param string                  $content Generated post content.
	 * @return array
	 */
	private function generate_and_resolve_metadata($context, $content) {
		// A failed combined turn falls back to the established per-component requests.
		$metadata = $this->use_metadata_turn() ? $this->generate_metadata_turn($context) : null;

		$title_result   = $this->resolve_generated_title($context, $content, $metadata);
		$excerpt_result = $this->resolve_generated_excerpt($title_result['title'], $content, $context, $metadata);
		$slug_result    = $this->resolve_generated_slug($title_result['title'], $content, $context, $metadata);

		$resolved_image_prompt          = $metadata !== null ? $metadata['image_prompt'] : null;
		$resolved_content_image_prompts = ($metadata !== null && !empty($metadata['content_image_prompts'])) ? (array) $metadata['content_image_prompts'] : array();

		// Check for content image prompts deficit when context has content images configured
		// and a metadata turn was executed (non-null $metadata). When no metadata turn ran (e.g. non-conversational),
		// individual images resolve their prompts directly in resolve_post_image() without triggering deficit recovery.
		if ($context->has_content_images() && $metadata !== null) {
			$configured_images    = AIPS_Post_Images_Service::limited_content_images($context->get_content_images());
			$missing_indexes      = array();
			$configured_templates = array();

			foreach ($configured_images as $img) {
				$src = !empty($img->source) ? $img->source : 'ai_prompt';
				if ($src === 'ai_prompt') {
					$order = (int) $img->placeholder_index;
					if (!empty($img->image_prompt)) {
						$configured_templates[$order] = $img->image_prompt;
					}
					$existing_prompt = isset($resolved_content_image_prompts[$order])
						? trim((string) $resolved_content_image_prompts[$order])
						: (isset($resolved_content_image_prompts[(string) $order]) ? trim((string) $resolved_content_image_prompts[(string) $order]) : '');
					if ($existing_prompt === '') {
						$missing_indexes[] = $order;
					}
				}
			}

			if (!empty($missing_indexes)) {
				$recovered = array();
				$builder   = $this->get_post_metadata_prompt_builder();

				// When conversational generation is active, request missing prompts via a follow-up mini-turn.
				if ($this->conversation !== null) {
					$conv_prompt = $builder->build_conversational_recovery_prompt($missing_indexes, $configured_templates);
					$recovered   = $this->execute_content_image_recovery($context, $missing_indexes, $conv_prompt, $this->conversation, 'conversational');
				}

				// Check which indexes remain unresolved.
				$still_missing = array();
				foreach ($missing_indexes as $idx) {
					if (!isset($recovered[$idx])) {
						$still_missing[] = $idx;
					}
				}

				// Fall back to standalone prompt generation for unresolved indexes.
				if (!empty($still_missing)) {
					$standalone_prompt    = $builder->build_standalone_recovery_prompt($still_missing, $content, $title_result['title'], $configured_templates);
					$standalone_recovered = $this->execute_content_image_recovery($context, $still_missing, $standalone_prompt, null, 'standalone');
					foreach ($standalone_recovered as $k => $v) {
						$recovered[$k] = $v;
					}
				}

				foreach ($recovered as $idx => $prompt_str) {
					$resolved_content_image_prompts[$idx] = $prompt_str;
				}
			}
		}

		return array(
			'title'                          => $title_result['title'],
			'title_success'                  => $title_result['success'],
			'slug'                           => $slug_result['slug'],
			'slug_success'                   => $slug_result['success'],
			'excerpt'                        => $excerpt_result['excerpt'],
			'excerpt_success'                => $excerpt_result['success'],
			'resolved_image_prompt'          => $resolved_image_prompt,
			'resolved_content_image_prompts' => $resolved_content_image_prompts,
		);
	}

	/**
	 * Resolves the generated slug and its component status.
	 *
	 * @param string                  $title    Resolved post title.
	 * @param string                  $content  Generated post content.
	 * @param AIPS_Generation_Context $context  Generation context.
	 * @param array|null              $metadata Combined metadata response, when available.
	 * @return array
	 */
	private function resolve_generated_slug($title, $content, $context, $metadata) {
		if (!$context->should_generate_slug()) {
			return array(
				'slug'    => '',
				'success' => true,
			);
		}

		$slug_success = false;
		$slug         = '';

		if ($metadata !== null) {
			// The metadata turn already answered; do not spend another AI call if it left the slug blank.
			$raw_slug     = isset($metadata['slug']) ? (string) $metadata['slug'] : '';
			$validator    = new AIPS_Generation_Component_Validator();
			$slug         = ($raw_slug !== '' && !$validator->has_unresolved_placeholders($raw_slug)) ? sanitize_title($raw_slug) : '';
			$slug_success = ($slug !== '');
		} else {
			$slug = $this->generate_slug_from_context($context, $content, $title, array(), $slug_success);
			if (is_wp_error($slug)) {
				$slug         = '';
				$slug_success = false;
			} else {
				$slug_success = $slug_success && ($slug !== '');
			}
		}

		if ($slug === '') {
			$slug = sanitize_title($title);
			// Determine if the fallback impacts component success tracking:
			// If no custom slug prompt was defined, deriving the slug from $title is a standard, acceptable default (success = true).
			// If the user explicitly provided a custom slug prompt that the model failed to follow, record component failure (success = false)
			// in component status history while gracefully utilizing the title-based permalink without forcing a draft downgrade.
			$has_custom_prompt = '' !== trim((string) $context->get_slug_prompt());
			$slug_success      = !$has_custom_prompt;

			if ($slug_success) {
				if ($this->current_history) {
					$this->current_history->record(
						'info',
						'Post slug derived from title (no custom prompt)',
						array('slug' => $slug, 'fallback' => true),
						null,
						array('component' => 'post_slug')
					);
				}
			} else {
				if ($this->current_history) {
					$this->current_history->record(
						'error',
						'Post slug generation failed to satisfy custom prompt',
						array('slug' => $slug, 'fallback' => true),
						null,
						array('component' => 'post_slug')
					);
				}
			}
		} else {
			if ($this->current_history) {
				$this->current_history->record(
					'info',
					'Post slug generated',
					array('slug' => $slug),
					null,
					array('component' => 'post_slug')
				);
			}
		}

		return array(
			'slug'    => $slug,
			'success' => (bool) $slug_success,
		);
	}

	/**
	 * Execute a content image prompt recovery request against the AI service.
	 *
	 * @param AIPS_Generation_Context   $context         Generation context.
	 * @param int[]                     $missing_indexes Missing placeholder indexes.
	 * @param string                    $prompt          Recovery prompt.
	 * @param AIPS_AI_Conversation|null $conversation    Optional active conversation for mini-turns.
	 * @param string                    $stage           Recovery stage ('conversational' or 'standalone').
	 * @return array<int,string> Recovered prompts indexed by integer placeholder index.
	 */
	private function execute_content_image_recovery($context, array $missing_indexes, string $prompt, ?AIPS_AI_Conversation $conversation = null, string $stage = 'conversational'): array {
		if (empty($missing_indexes)) {
			return array();
		}

		$builder = $this->get_post_metadata_prompt_builder();
		$schema  = $builder->build_recovery_schema($missing_indexes);

		if ($this->current_history) {
			$this->current_history->record(
				'ai_request',
				sprintf('Requesting %s recovery for missing content image prompts', $stage),
				array('missing_indexes' => $missing_indexes, 'prompt' => $prompt),
				null,
				array('component' => 'post_images')
			);
		}

		$options = array(
			'request_type' => 'post_image_prompt_recovery',
			'json_schema'  => $schema,
			'max_tokens'   => 400,
		);
		if ($conversation !== null) {
			$options['conversation'] = $conversation;
		}

		$result = $this->ai_service->generate_json($prompt, $options);
		if (is_wp_error($result) || !is_array($result)) {
			$error_msg = is_wp_error($result) ? $result->get_error_message() : 'Response was not valid JSON.';
			$this->logger->log(sprintf('Content image prompt recovery (%s) failed: %s', $stage, $error_msg), 'warning');

			if ($this->current_history) {
				$this->current_history->record(
					'warning',
					sprintf('Content image prompt recovery (%s) failed: %s', $stage, $error_msg),
					null,
					null,
					array('component' => 'post_images')
				);
			}

			return array();
		}

		if ($conversation !== null) {
			$conversation->add_exchange($prompt, wp_json_encode($result));
		}

		if ($this->current_history) {
			$this->current_history->record(
				'ai_response',
				sprintf('Content image prompt recovery (%s) successful', $stage),
				null,
				wp_json_encode($result),
				array('component' => 'post_images')
			);
		}

		$payload = (isset($result['content_image_prompts']) && is_array($result['content_image_prompts']))
			? $result['content_image_prompts']
			: $result;

		$clean = array();
		foreach ($payload as $k => $v) {
			$k_int = (int) $k;
			if (in_array($k_int, $missing_indexes, true) && is_scalar($v) && '' !== trim((string) $v)) {
				$clean[$k_int] = trim((string) $v);
			}
		}

		return $clean;
	}

	/**
	 * Generate a post slug from a generation context.
	 *
	 * @param AIPS_Generation_Context $context            Generation context.
	 * @param string                  $content            Generated article content.
	 * @param string                  $title              Generated article title.
	 * @param array                   $options            AI options.
	 * @param bool|null               $generation_success Output parameter. Set to true on success, false on failure.
	 * @return string|WP_Error Generated slug string or WP_Error on failure.
	 */
	public function generate_slug_from_context($context, $content = '', $title = '', $options = array(), &$generation_success = null) {
		if ($this->conversation !== null) {
			$slug_prompt = $this->post_slug_prompt_builder->build_followup($context, $title);
		} else {
			$slug_prompt = $this->post_slug_prompt_builder->build($context, null, null, $content, $title);
		}

		$slug_instructions = $this->post_slug_prompt_builder->resolve_slug_instructions($context, $context->get_topic(), $title);
		$ai_variables      = $this->resolve_ai_variables_from_context($context, $content, $slug_instructions);
		if (!empty($ai_variables)) {
			$slug_prompt = $this->template_processor->process_with_ai_variables(
				$slug_prompt,
				$context->get_topic(),
				$ai_variables
			);
		}

		if (!empty($options['custom_directive'])) {
			$slug_prompt .= "\n\n" . sprintf(__('Follow this directive for the slug: %s', 'ai-post-scheduler'), $options['custom_directive']);
		}

		$result = $this->generate_content($slug_prompt, $options, 'slug');

		if (is_wp_error($result)) {
			$generation_success = false;
			return $result;
		}

		$generation_success = true;
		$slug = trim($result);
		if ((new AIPS_Generation_Component_Validator())->has_unresolved_placeholders($slug)) {
			$generation_success = false;
			return '';
		}

		$slug = preg_replace('/^["\']|["\']$/', '', $slug);

		return sanitize_title($slug);
	}

	/**
	 * Resolves the generated title and its component status.
	 *
	 * @param AIPS_Generation_Context $context  Generation context.
	 * @param string                  $content  Generated post content.
	 * @param array|null              $metadata Combined metadata response, when available.
	 * @return array
	 */
	private function resolve_generated_title($context, $content, $metadata) {
		if (AIPS_Subject_Run::current()?->title) {
			return array('title' => AIPS_Subject_Run::current()->title, 'success' => true, 'is_placeholder' => false);
		}
		if ($metadata !== null) {
			$title = $metadata['title'];
		} else {
			$ai_variables = $this->resolve_ai_variables_from_context($context, $content);
			$title        = $this->generate_title_from_context($context, $content, $ai_variables);
		}

		if ($this->current_history) {
			$this->current_history->record(
				'info',
				'Post title generated',
				array(),
				null,
				array('component' => 'title')
			);
		}

		$validator        = new AIPS_Generation_Component_Validator();
		$title_validation = is_wp_error($title)
			? array('valid' => false, 'reason' => 'wp_error')
			: $validator->validate_title((string) $title, array('min_length' => 1));

		$has_unresolved_placeholders = !is_wp_error($title)
			&& is_string($title)
			&& $validator->has_unresolved_placeholders($title);

		if ($has_unresolved_placeholders) {
			$warning_context = array(
				'context_type' => $context->get_type(),
				'context_id'   => $context->get_id(),
				'topic'        => $context->get_topic(),
			);
			$warning_message = 'Generated title contains unresolved AI variables; falling back to safe default title.';

			$this->logger->log($warning_message, 'warning', $warning_context);
			if ($this->current_history) {
				$this->current_history->record('warning', $warning_message, null, null, $warning_context);
			}
		}

		$title_success = $title_validation['valid'];

		if (!$title_success) {
			$base_title = __('AIPS Generated Post', 'ai-post-scheduler');
			$topic      = $context->get_topic();

			if (!empty($topic)) {
				$base_title .= ': ' . mb_substr($topic, 0, 50) . (mb_strlen($topic) > 50 ? '...' : '');
			}

			$title = $base_title . ' - ' . AIPS_DateTime::now()->toDisplay();
		} elseif ($this->current_history) {
			$this->current_history->record(
				'ai_response',
				'Post title generated successfully',
				null,
				$title,
				array('component' => 'title')
			);
		}

		return array(
			'title'          => $title,
			'success'        => $title_success,
			'is_placeholder' => !$title_success,
		);
	}

	/**
	 * Resolves the generated excerpt and its component status.
	 *
	 * @param string                  $title    Resolved post title.
	 * @param string                  $content  Generated post content.
	 * @param AIPS_Generation_Context $context  Generation context.
	 * @param array|null              $metadata Combined metadata response, when available.
	 * @return array
	 */
	private function resolve_generated_excerpt($title, $content, $context, $metadata) {
		if ($metadata !== null) {
			$excerpt         = self::truncate_excerpt(isset($metadata['excerpt']) ? $metadata['excerpt'] : '');
			$excerpt_success = ($excerpt !== '');
			if (!$excerpt_success) {
				$this->logger->log('Metadata turn returned empty excerpt; falling back to separate excerpt generation.', 'warning');
				if ($this->current_history) {
					$this->current_history->record(
						'warning',
						'Metadata turn returned empty excerpt; falling back to separate excerpt generation.',
						null,
						null,
						array('component' => 'excerpt')
					);
				}
				$excerpt = $this->generate_excerpt_from_context($title, $content, $context, array(), $excerpt_success);
			}
		} else {
			$excerpt_success = false;
			$excerpt         = $this->generate_excerpt_from_context($title, $content, $context, array(), $excerpt_success);
		}

		if ($excerpt_success) {
			$validator          = new AIPS_Generation_Component_Validator();
			$excerpt_validation = $validator->validate_excerpt((string) $excerpt, array(
				'title'      => (string) $title,
				'min_length' => 1,
			));
			$excerpt_success = $excerpt_validation['valid'];

			if ($excerpt_success && $metadata !== null && $this->current_history) {
				$this->current_history->record(
					'ai_response',
					'Post excerpt generated successfully',
					null,
					$excerpt,
					array('component' => 'excerpt')
				);
			} elseif (!$excerpt_success) {
				$warning_message = sprintf('Generated excerpt failed validation (%s); clearing invalid excerpt.', $excerpt_validation['reason']);
				$this->logger->log($warning_message, 'warning', array('component' => 'excerpt', 'reason' => $excerpt_validation['reason']));
				if ($this->current_history) {
					$this->current_history->record('warning', $warning_message, null, null, array('component' => 'excerpt', 'reason' => $excerpt_validation['reason']));
				}
				$excerpt = '';
			}
		}

		return array(
			'excerpt' => $excerpt,
			'success' => (bool) $excerpt_success,
		);
	}
}

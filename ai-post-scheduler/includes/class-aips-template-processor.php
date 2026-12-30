<?php
/**
 * Template Variable Processor
 *
 * Handles the processing of template variables (e.g., {{date}}, {{topic}}, {{site_name}})
 * in prompt templates, separating this concern from content generation.
 *
 * Also supports AI Variables - custom variables that are resolved dynamically by AI
 * during content generation. AI Variables are any {{VariableName}} that is not in the
 * predefined list of system variables.
 *
 * @package AI_Post_Scheduler
 * @since 1.4.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
    exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Template_Processor
 *
 * Provides template variable replacement functionality with extensibility
 * through WordPress filters. Also supports AI Variables that are resolved
 * dynamically using AI during content generation.
 */
class AIPS_Template_Processor {
    
    /**
     * Process template variables in a given string.
     *
     * Replaces placeholders like {{date}}, {{topic}}, {{site_name}} with actual values.
     * Variables are extensible through the 'aips_template_variables' filter.
     * Note: AI Variables are NOT processed here - use process_with_ai_variables() instead.
     *
     * @param string      $template The template string containing variables to replace.
     * @param string|null $topic    Optional topic value for {{topic}} and {{title}} variables.
     * @return string The processed template with variables replaced.
     */
    public function process($template, $topic = null) {
        $variables = $this->get_variables($topic);
        $names     = array();
        foreach (array_keys($variables) as $key) {
            $names[] = str_replace(array('{{', '}}'), '', $key);
        }
        $template  = $this->normalize_variable_spacing((string) $template, $names);
        return strtr($template, $variables);
    }

    /**
     * Check whether a template string references a given variable name.
     *
     * Matches exact `{{name}}` as well as spaced `{{ name }}` forms handled by
     * normalize_variable_spacing().
     *
     * @param string $template Template string to inspect.
     * @param string $name     Variable name without braces (e.g. 'topic').
     * @return bool True if the variable is referenced.
     */
    public function references_variable($template, $name) {
        $template = (string) $template;
        $name     = trim((string) $name);

        if ($template === '' || $name === '') {
            return false;
        }

        return (bool) preg_match('/\{\{\s*' . preg_quote($name, '/') . '\s*\}\}/', $template);
    }

    /**
     * Rewrite `{{ name }}` as `{{name}}` for the given variable names.
     *
     * extract_ai_variables() trims names, so `{{ topic }}` is treated as a known
     * variable, but the replacements match `{{topic}}` exactly. Without this the
     * spaced form reaches the model verbatim and fails quality validation.
     *
     * @param string   $template Template text.
     * @param string[] $names    Variable names without braces.
     * @return string
     */
    private function normalize_variable_spacing($template, array $names) {
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }
            // Callback, not a replacement string, so a name like `$1` stays literal.
            $normalized = preg_replace_callback(
                '/\{\{\s*' . preg_quote($name, '/') . '\s*\}\}/',
                static function () use ($name) {
                    return '{{' . $name . '}}';
                },
                $template
            );
            if (is_string($normalized)) {
                $template = $normalized;
            }
        }

        return $template;
    }
    
    /**
     * Process template with AI variable resolution.
     *
     * First resolves AI variables (custom variables not in the predefined list) using
     * the AI service, then processes standard template variables.
     *
     * @param string             $template    The template string containing variables.
     * @param string|null        $topic       Optional topic value for {{topic}} variables.
     * @param array              $ai_values   Pre-resolved AI variable values (key => value).
     * @return string The processed template with all variables replaced.
     */
    public function process_with_ai_variables($template, $topic = null, $ai_values = array()) {
        // First replace AI variables with their resolved values
        if (!empty($ai_values)) {
            $template = $this->normalize_variable_spacing((string) $template, array_map('strval', array_keys($ai_values)));
            foreach ($ai_values as $var_name => $value) {
                $var_name = trim((string) $var_name);
				// A stale snapshot or extra AI response key must not override a built-in.
				if (in_array($var_name, array('subject', 'topic', 'title'), true)) {
					continue;
				}
                // Sanitize AI-provided values before inserting into the template
                if (is_string($value)) {
                    $safe_value = sanitize_textarea_field($value);
                } else {
                    $safe_value = sanitize_textarea_field((string) $value);
                }
                
                $template = str_replace('{{' . $var_name . '}}', $safe_value, $template);
            }
        }
        
        // Then process standard template variables
        return $this->process($template, $topic);
    }
    
    /**
     * Extract AI variables from a template string.
     *
     * AI Variables are any {{VariableName}} that is NOT in the predefined list
     * of system variables. These are intended to be resolved dynamically by AI.
     *
     * Note: Variables added via the 'aips_template_variables' filter are treated
     * as system variables and will not be extracted as AI variables. This ensures
     * that developer-defined variables are processed normally rather than sent to AI.
     *
     * Example:
     * - System variables: {{date}}, {{topic}}, {{site_name}}, etc.
     * - AI variables: {{PHPFramework1}}, {{ProductCategory}}, etc.
     * - Filter-added variables (via 'aips_template_variables'): treated as system vars
     *
     * @since 1.6.0
     * @param string $template The template string to extract AI variables from.
     * @return array Array of AI variable names (without braces).
     */
    public function extract_ai_variables($template) {
        $ai_variables = array();
        // Get system variables including any added via filter.
        // Variables added via filter will be treated as system variables, not AI variables.
        $system_variables = $this->get_variable_names();
        
        // Extract all variables from the template
        preg_match_all('/\{\{([^}]+)\}\}/', $template, $matches);
        
        if (!empty($matches[1])) {
            foreach ($matches[1] as $var_name) {
                $var_name = trim($var_name);
                
                // If it's not a system variable, it's an AI variable
                if (!in_array($var_name, $system_variables)) {
                    $ai_variables[] = $var_name;
                }
            }
        }
        
        // Remove duplicates and re-index
        return array_values(array_unique($ai_variables));
    }
    
    /**
     * Check if a template contains AI variables.
     *
     * @param string $template The template string to check.
     * @return bool True if the template contains AI variables.
     */
    public function has_ai_variables($template) {
        return !empty($this->extract_ai_variables($template));
    }
    
    /**
     * Build a prompt for AI to resolve AI variables.
     *
     * Creates a structured prompt that asks the AI to provide values for
     * the specified AI variables based on the content context.
     *
     * @param array  $ai_variables Array of AI variable names to resolve.
     * @param string $context      The content context/prompt to help AI understand what values to generate.
     * @return string The prompt to send to AI for variable resolution.
     */
    public function build_ai_variables_prompt($ai_variables, $context) {
        if (empty($ai_variables)) {
            return '';
        }
        
        $variables_list = implode(', ', $ai_variables);
        
        $prompt = "Based on the following content context, provide creative and appropriate values for these variables: {$variables_list}\n\n";
        $prompt .= "Content Context:\n{$context}\n\n";
        $prompt .= "IMPORTANT: Respond ONLY with a JSON object containing the variable names as keys and their values. ";
        $prompt .= "Do not include any explanation or extra text. ";
        $prompt .= "Example format: {\"VariableName1\": \"Value1\", \"VariableName2\": \"Value2\"}\n\n";
        $prompt .= "Provide values that are specific, relevant, and would make sense in the context of the content. ";
        $prompt .= "For comparison articles, ensure the values are distinct from each other.";
        
        return $prompt;
    }
    
    /**
     * Parse AI response for variable values.
     *
     * Extracts variable values from the AI's JSON response.
     * Handles common AI response formats including raw JSON and markdown-wrapped code blocks.
     *
     * @param string $response      The AI response containing variable values.
     * @param array  $ai_variables  The expected AI variable names.
     * @return array Associative array of variable names and their values.
     */
    public function parse_ai_variables_response($response, $ai_variables) {
        $values = array();

        $decoded = AIPS_JSON_Extractor::decode_json_response($response);

        if (is_wp_error($decoded)) {
            return $values;
        }
        
        if (is_array($decoded)) {
            foreach ($ai_variables as $var_name) {
                if (isset($decoded[$var_name])) {
                    $raw_value = $decoded[$var_name];

                    // Normalize non-scalar values to a string representation
                    if (is_array($raw_value) || is_object($raw_value)) {
                        $raw_value = wp_json_encode($raw_value);
                    }

                    // Sanitize the value before returning it for use in titles/prompts
                    $values[$var_name] = sanitize_text_field($raw_value);
                }
            }
        }
        
        return $values;
    }
    
    /**
     * Get all available template variables and their values.
     *
     * Builds an associative array of variable placeholders and their replacement values.
     * Core variables include date/time values, site information, and dynamic content.
     *
     * @param string|null $topic Optional topic value for topic-related variables.
     * @return array Associative array of variable placeholders and their values.
     */
    public function get_variables($topic = null) {
        $variables = array(
            '{{date}}' => AIPS_DateTime::now()->toDisplay('F j, Y'),
            '{{year}}' => AIPS_DateTime::now()->toDisplay('Y'),
            '{{month}}' => AIPS_DateTime::now()->toDisplay('F'),
            '{{day}}' => AIPS_DateTime::now()->toDisplay('l'),
            '{{time}}' => AIPS_DateTime::now()->toDisplay('H:i'),
            '{{site_name}}' => get_bloginfo('name'),
            '{{site_description}}' => get_bloginfo('description'),
            '{{random_number}}' => rand(1, 1000),
            '{{subject}}' => AIPS_Subject_Run::current()?->subject ?? (string) $topic,
            '{{topic}}' => AIPS_Subject_Run::current()?->title ?? (string) $topic,
            '{{title}}' => AIPS_Subject_Run::current()?->title ?? (string) $topic, // Alias for topic
        );
        
        /**
         * Filter template variables.
         *
         * Allows developers to add custom template variables or modify existing ones.
         *
         * @param array       $variables Associative array of variable placeholders and values.
         * @param string|null $topic     The current topic being processed, if any.
         */
        return apply_filters('aips_template_variables', $variables, $topic);
    }
    
    /**
     * Get a list of all available variable names (without braces).
     *
     * Useful for documentation and UI display purposes.
     *
     * @param string|null $topic Optional topic value to use when building the list.
     * @return array Array of variable names (e.g., ['date', 'year', 'month']).
     */
    public function get_variable_names($topic = null) {
        $variables = $this->get_variables($topic);
        $names = array();
        
        foreach (array_keys($variables) as $key) {
            // Remove {{ and }} from variable keys
            $names[] = str_replace(array('{{', '}}'), '', $key);
        }
        
        return $names;
    }
    
    /**
     * Validate that a template string has valid variable syntax.
     *
     * Checks for common issues like unclosed braces. AI Variables (custom variables
     * not in the predefined list) are now allowed and will be resolved by AI.
     *
     * @param string $template          The template string to validate.
     * @param bool   $allow_ai_variables Whether to allow AI variables. Default true.
     * @return bool|WP_Error True if valid, WP_Error with details if invalid.
     */
    public function validate_template($template, $allow_ai_variables = true) {
        // Check for unclosed braces
        $open_count = substr_count($template, '{{');
        $close_count = substr_count($template, '}}');
        
        if ($open_count !== $close_count) {
            return new WP_Error(
                'unclosed_braces',
                __('Template has unclosed variable braces. Each {{ must have a matching }}.', 'ai-post-scheduler')
            );
        }
        
        // If AI variables are allowed, we only check brace syntax, not variable names
        if ($allow_ai_variables) {
            return true;
        }
        
        // Legacy behavior: validate that all variables are in the predefined list
        preg_match_all('/\{\{([^}]+)\}\}/', $template, $matches);
        
        if (!empty($matches[1])) {
            $available_vars = $this->get_variable_names();
            
            foreach ($matches[1] as $var_name) {
                $var_name = trim($var_name);
                
                if (!in_array($var_name, $available_vars)) {
                    return new WP_Error(
                        'invalid_variable',
                        sprintf(
                            __('Unknown variable: {{%s}}. Available variables: %s', 'ai-post-scheduler'),
                            $var_name,
                            implode(', ', array_map(function($v) { return '{{' . $v . '}}'; }, $available_vars))
                        )
                    );
                }
            }
        }
        
        return true;
    }
}

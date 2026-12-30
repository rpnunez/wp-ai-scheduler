<?php
/**
 * Subject prompt builder.
 *
 * Builds the prompt that asks the AI for an article subject when none was supplied.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.0
 */
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Builds the subject selection prompt.
 *
 * The subject is chosen before the headline and the body exist, so the editorial
 * context is passed as reference material only.
 */
final class AIPS_Subject_Prompt_Builder {
	/**
	 * Build the prompt that selects one article subject.
	 *
	 * @param AIPS_Generation_Context $context Generation context of the post.
	 * @param string                  $prompt  Resolved subject instructions, or an empty
	 *                                         string to infer the subject from the
	 *                                         template's content and title prompts.
	 * @return string Prompt to send to the AI.
	 */
	public static function build($context, string $prompt): string {
		// Not every context type has a voice.
		$voice = method_exists($context, 'get_voice') ? $context->get_voice() : null;
		$reference = array(
			'name' => $context->get_name(),
			'voice' => $voice->content_instructions ?? '',
			'campaign' => $context instanceof AIPS_Campaign_Context ? $context->get_campaign_directives() : '',
		);

		// Without subject instructions, the body and title prompts are the best
		// hint of what the template writes about.
		if ('' === $prompt) {
			$reference['body'] = $context->get_content_prompt();
			$reference['headline'] = $context->get_title_prompt();
		}

		// Add the site-wide content strategy, such as niche and audience.
		foreach (AIPS_Settings::get_content_strategy_options() as $key => $setting) {
			$reference[$setting['key']] = AIPS_Config::get_instance()->get_option($key);
		}

		// Future prompts describe scope only. Never substitute their dependencies here.
		$reference = preg_replace('/\{\{[^}]+\}\}/', '[variable]', wp_json_encode($reference));

		return "Choose one specific article subject. Return only a short plain-text subject, without quotes or a headline.\n"
			. $prompt . "\nEditorial context (reference only): " . $reference;
	}
}

<?php
if (!defined('ABSPATH')) { exit; }

final class AIPS_Subject_Prompt_Builder {
	public static function build($context, string $prompt): string {
		$voice = method_exists($context, 'get_voice') ? $context->get_voice() : null;
		$reference = array(
			'name' => $context->get_name(),
			'voice' => $voice->content_instructions ?? '',
			'campaign' => $context instanceof AIPS_Campaign_Context ? $context->get_campaign_directives() : '',
		);
		if ('' === $prompt) {
			$reference['body'] = $context->get_content_prompt();
			$reference['headline'] = $context->get_title_prompt();
		}
		foreach (AIPS_Settings::get_content_strategy_options() as $key => $setting) {
			$reference[$setting['key']] = AIPS_Config::get_instance()->get_option($key);
		}
		// Future prompts describe scope only. Never substitute their dependencies here.
		$reference = preg_replace('/\{\{[^}]+\}\}/', '[variable]', wp_json_encode($reference));
		return "Choose one specific article subject. Return only a short plain-text subject, without quotes or a headline.\n"
			. $prompt . "\nEditorial context (reference only): " . $reference;
	}
}

<?php
/**
 * Content Sections Prompt Builder
 *
 * Builds the prompt block that asks for the optional sections and
 * formatting rules a template turns on (issue #2548).
 *
 * Each section has two parts:
 *   - guidance on what to write, read from the editable prompt section with
 *     the same key (`faq`, `pros_cons`, `who_should_buy`) when it exists;
 *   - a fixed structure (headings and lists) that
 *     AIPS_Content_Sections_Service relies on after generation. It is not
 *     editable, so the post-processor can always find the sections.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.4
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Prompt_Builder_Content_Sections
 */
class AIPS_Prompt_Builder_Content_Sections {

	/**
	 * Prompt section keys that carry editable guidance.
	 *
	 * @var string[]
	 */
	const GUIDANCE_KEYS = array('faq', 'pros_cons', 'who_should_buy');

	/**
	 * @var AIPS_Prompt_Section_Repository|null
	 */
	private $section_repository;

	/**
	 * @param AIPS_Prompt_Section_Repository|null $section_repository Optional repository (lazy by default).
	 */
	public function __construct($section_repository = null) {
		$this->section_repository = $section_repository;
	}

	/**
	 * Build the block for a template, entry or generation context.
	 *
	 * @param mixed $subject Template object or generation context.
	 * @return string Empty string when nothing is turned on.
	 */
	public function build($subject) {
		$settings = AIPS_Content_Sections::for_subject($subject);

		return $this->build_from_settings($settings, $subject);
	}

	/**
	 * Build the block from settings.
	 *
	 * @param array $settings Content section settings.
	 * @param mixed $subject  Template object or generation context (passed to the filter).
	 * @return string
	 */
	public function build_from_settings($settings, $subject = null) {
		$settings = AIPS_Content_Sections::normalize($settings);
		if (!AIPS_Content_Sections::any_enabled($settings)) {
			return '';
		}

		$guidance = $this->get_guidance($settings);
		$lines    = array('Article sections and formatting rules (follow these exactly):');

		if ($settings['toc'] || $settings['faq'] || $settings['pros_cons'] || $settings['who_should_buy'] || $settings['subheadings']) {
			$lines[] = '- Use level-2 headings (H2) for the main sections and level-3 headings (H3) for subsections.';
		}

		if ($settings['toc']) {
			$lines[] = '- Do not write a table of contents. One is built from your headings after generation, so keep every heading short and descriptive.';
		}

		if ($settings['pros_cons']) {
			$line = sprintf(
				'- Pros and cons: add a section with the H2 heading "%1$s". Inside it, add an H3 heading "%2$s" followed by a bulleted list, then an H3 heading "%3$s" followed by a bulleted list. Keep each bullet to one concise point.',
				AIPS_Content_Sections::primary_heading('pros_cons'),
				AIPS_Content_Sections::primary_heading('pros'),
				AIPS_Content_Sections::primary_heading('cons')
			);
			$lines[] = $this->with_guidance($line, $guidance, 'pros_cons');
		}

		if ($settings['who_should_buy']) {
			$line = sprintf(
				'- Who should buy: add a section with the H2 heading "%s" that says who this is a good fit for and who should skip it, in short paragraphs or a bulleted list.',
				AIPS_Content_Sections::primary_heading('who_should_buy')
			);
			$lines[] = $this->with_guidance($line, $guidance, 'who_should_buy');
		}

		if ($settings['faq']) {
			$line = sprintf(
				'- FAQ: near the end of the article, before any conclusion, add a section with the H2 heading "%1$s" containing %2$d questions readers commonly ask about the topic. Put each question in its own H3 heading ending with a question mark, followed by a direct answer of one or two short paragraphs. Do not use lists, tables or further headings inside the answers, and do not repeat questions the article already answers word for word.',
				AIPS_Content_Sections::primary_heading('faq'),
				(int) $settings['faq_count']
			);
			$lines[] = $this->with_guidance($line, $guidance, 'faq');
		}

		if ($settings['short_paragraphs']) {
			$lines[] = sprintf(
				'- Paragraphs: keep every paragraph to at most %d %s.',
				(int) $settings['max_sentences'],
				1 === (int) $settings['max_sentences'] ? 'sentence' : 'sentences'
			);
		}

		if ($settings['subheadings']) {
			$lines[] = sprintf(
				'- Subheadings: add an H2 or H3 subheading at least every %d words, so no section runs longer than that without one.',
				(int) $settings['subheading_words']
			);
		}

		$block = implode("\n", $lines);

		/**
		 * Filter the content sections prompt block.
		 *
		 * @since 3.12.4
		 *
		 * @param string $block    Prompt block.
		 * @param array  $settings Normalised content section settings.
		 * @param mixed  $subject  Template object or generation context.
		 */
		return (string) apply_filters('aips_content_sections_prompt_block', $block, $settings, $subject);
	}

	/**
	 * Append editable guidance to a structure line.
	 *
	 * @param string $line     Structure line.
	 * @param array  $guidance Guidance keyed by section.
	 * @param string $key      Section key.
	 * @return string
	 */
	private function with_guidance($line, array $guidance, $key) {
		if (empty($guidance[ $key ])) {
			return $line;
		}

		return $line . ' ' . $guidance[ $key ];
	}

	/**
	 * Read guidance for the enabled sections from the prompt sections table.
	 *
	 * @param array $settings Normalised settings.
	 * @return array<string,string>
	 */
	private function get_guidance(array $settings) {
		$keys = array();
		foreach (self::GUIDANCE_KEYS as $key) {
			if (!empty($settings[ $key ])) {
				$keys[] = $key;
			}
		}

		if (empty($keys)) {
			return array();
		}

		if (null === $this->section_repository) {
			$this->section_repository = new AIPS_Prompt_Section_Repository();
		}

		$sections = $this->section_repository->get_by_keys($keys);
		$guidance = array();

		foreach ($keys as $key) {
			if (empty($sections[ $key ]) || !isset($sections[ $key ]->content)) {
				continue;
			}
			if (isset($sections[ $key ]->is_active) && !(int) $sections[ $key ]->is_active) {
				continue;
			}
			$text = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags((string) $sections[ $key ]->content)));
			if ('' !== $text) {
				$guidance[ $key ] = $text;
			}
		}

		return $guidance;
	}
}

<?php
/**
 * Content Sections settings
 *
 * Per-template switches for the optional sections and formatting rules that
 * generated posts can carry (issue #2548): an FAQ with FAQPage structured
 * data, a table of contents, pros and cons, a "who should buy" section, short
 * paragraphs and a subheading at a regular interval.
 *
 * Stored as one JSON object in `aips_templates.content_sections`. Every
 * switch is off by default, so templates saved before 3.12.4 (NULL column)
 * generate exactly as before.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.4
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Content_Sections
 *
 * Normalises, sanitises and serialises the content section settings.
 */
class AIPS_Content_Sections {

	/** Post meta: FAQ pairs extracted from the generated content. */
	const META_FAQ = '_aips_faq';

	/** Post meta: 1 when FAQPage JSON-LD may be printed for the post. */
	const META_FAQ_SCHEMA = '_aips_faq_schema';

	/** Post meta: list of section keys applied to the post (drives the frontend stylesheet). */
	const META_APPLIED = '_aips_content_sections';

	/** Bounds for the numeric settings. */
	const FAQ_COUNT_MIN        = 3;
	const FAQ_COUNT_MAX        = 10;
	const MAX_SENTENCES_MIN    = 1;
	const MAX_SENTENCES_MAX    = 8;
	const SUBHEADING_WORDS_MIN = 100;
	const SUBHEADING_WORDS_MAX = 1000;

	/**
	 * Default settings. Every section is off, and FAQ structured data stays
	 * off until it is turned on for the template, even when the FAQ section
	 * is on.
	 *
	 * @return array<string,bool|int>
	 */
	public static function defaults() {
		return array(
			'faq'              => false,
			'faq_count'        => 5,
			'faq_schema'       => false,
			'toc'              => false,
			'pros_cons'        => false,
			'who_should_buy'   => false,
			'short_paragraphs' => false,
			'max_sentences'    => 3,
			'subheadings'      => false,
			'subheading_words' => 300,
		);
	}

	/**
	 * Normalise a stored or submitted value to a complete settings array.
	 *
	 * Accepts a JSON string (the stored column), an array (a request or
	 * already-decoded value), an object, or null/'' (no settings saved).
	 * Unknown keys are dropped and numbers are clamped to their bounds.
	 *
	 * @param mixed $raw Raw value.
	 * @return array<string,bool|int>
	 */
	public static function normalize($raw) {
		if (is_string($raw)) {
			$raw = '' === trim($raw) ? array() : json_decode($raw, true);
		} elseif (is_object($raw)) {
			$raw = (array) $raw;
		}

		if (!is_array($raw)) {
			$raw = array();
		}

		$settings = self::defaults();

		foreach (array('faq', 'faq_schema', 'toc', 'pros_cons', 'who_should_buy', 'short_paragraphs', 'subheadings') as $flag) {
			if (array_key_exists($flag, $raw)) {
				$settings[$flag] = self::to_bool($raw[$flag]);
			}
		}

		$settings['faq_count']        = self::clamp_int($raw, 'faq_count', $settings['faq_count'], self::FAQ_COUNT_MIN, self::FAQ_COUNT_MAX);
		$settings['max_sentences']    = self::clamp_int($raw, 'max_sentences', $settings['max_sentences'], self::MAX_SENTENCES_MIN, self::MAX_SENTENCES_MAX);
		$settings['subheading_words'] = self::clamp_int($raw, 'subheading_words', $settings['subheading_words'], self::SUBHEADING_WORDS_MIN, self::SUBHEADING_WORDS_MAX);

		return $settings;
	}

	/**
	 * Read the settings from a request value (the `content_sections` field
	 * sent by the template form) and return the JSON to store.
	 *
	 * @param mixed $value Raw `$_POST['content_sections']` (array or JSON string), or null.
	 * @return string JSON.
	 */
	public static function from_request($value) {
		if (is_string($value) || is_array($value)) {
			$value = wp_unslash($value);
		}

		return self::to_json(self::normalize($value));
	}

	/**
	 * Serialise normalised settings for storage.
	 *
	 * @param mixed $settings Settings (any shape normalize() accepts).
	 * @return string
	 */
	public static function to_json($settings) {
		$json = wp_json_encode(self::normalize($settings));
		return false === $json ? '' : $json;
	}

	/**
	 * Whether any section or formatting rule is turned on.
	 *
	 * @param mixed $settings Settings.
	 * @return bool
	 */
	public static function any_enabled($settings) {
		$settings = self::normalize($settings);
		return $settings['faq'] || $settings['toc'] || $settings['pros_cons'] || $settings['who_should_buy'] || $settings['short_paragraphs'] || $settings['subheadings'];
	}

	/**
	 * Read settings off a template row, template entry or generation context.
	 *
	 * @param mixed $subject Template object, AIPS_Template_Entry or generation context.
	 * @return array<string,bool|int>
	 */
	public static function for_subject($subject) {
		if (is_object($subject) && method_exists($subject, 'get_content_sections')) {
			return self::normalize($subject->get_content_sections());
		}

		if (is_object($subject) && isset($subject->content_sections)) {
			return self::normalize($subject->content_sections);
		}

		return self::defaults();
	}

	/**
	 * Headings the prompt asks for and the post-processor looks for.
	 *
	 * The prompt always names the first heading of each list; the others are
	 * accepted as well, because models sometimes shorten them.
	 *
	 * @return array<string,string[]>
	 */
	public static function headings() {
		$headings = array(
			'faq'            => array(
				__('Frequently Asked Questions', 'ai-post-scheduler'),
				'Frequently Asked Questions',
				'FAQ',
				'FAQs',
			),
			'pros_cons'      => array(
				__('Pros and Cons', 'ai-post-scheduler'),
				'Pros and Cons',
				'Pros & Cons',
			),
			'pros'           => array(
				__('Pros', 'ai-post-scheduler'),
				'Pros',
			),
			'cons'           => array(
				__('Cons', 'ai-post-scheduler'),
				'Cons',
			),
			'who_should_buy' => array(
				__('Who Should Buy', 'ai-post-scheduler'),
				'Who Should Buy',
				'Who Should Buy It',
				'Who Should Buy This',
			),
		);

		/**
		 * Filter the section headings the prompt asks for and the
		 * post-processor recognises. The first entry of each list is the one
		 * named in the prompt.
		 *
		 * @since 3.12.4
		 *
		 * @param array<string,string[]> $headings Headings keyed by section.
		 */
		$filtered = apply_filters('aips_content_section_headings', $headings);
		if (!is_array($filtered)) {
			return $headings;
		}

		foreach ($headings as $key => $list) {
			if (empty($filtered[ $key ]) || !is_array($filtered[ $key ])) {
				$filtered[ $key ] = $list;
			}
			$filtered[ $key ] = array_values(array_unique(array_filter(array_map('strval', $filtered[ $key ]), 'strlen')));
		}

		return $filtered;
	}

	/**
	 * The heading the prompt names for a section.
	 *
	 * @param string $key Section key.
	 * @return string
	 */
	public static function primary_heading($key) {
		$headings = self::headings();
		return isset($headings[ $key ][0]) ? $headings[ $key ][0] : '';
	}

	/**
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	private static function to_bool($value) {
		if (is_bool($value)) {
			return $value;
		}
		return (bool) filter_var($value, FILTER_VALIDATE_BOOLEAN);
	}

	/**
	 * @param array  $raw     Raw settings.
	 * @param string $key     Key.
	 * @param int    $default Default.
	 * @param int    $min     Minimum.
	 * @param int    $max     Maximum.
	 * @return int
	 */
	private static function clamp_int(array $raw, $key, $default, $min, $max) {
		if (!array_key_exists($key, $raw) || !is_numeric($raw[ $key ])) {
			return $default;
		}
		return max($min, min($max, (int) $raw[ $key ]));
	}
}

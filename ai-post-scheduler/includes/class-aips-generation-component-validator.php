<?php
/**
 * Generation Component Validator
 *
 * Centralizes validation rules for generated post components (title, excerpt,
 * content, and slug) so the generator, post manager, reconciler, and repair
 * service share a single source of truth.
 *
 * @package AI_Post_Scheduler
 * @since 3.8.4
 */

// @codeCoverageIgnoreStart
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_Generation_Component_Validator
 */
class AIPS_Generation_Component_Validator {

	/**
	 * Validate a post title.
	 *
	 * @param string $title   Candidate title.
	 * @param array  $options {
	 *     Optional validation options.
	 *
	 *     @type array $placeholder_components Components flagged as placeholders via meta.
	 *     @type int   $min_length             Minimum character length after stripping tags/quotes.
	 *     @type int   $max_length             Maximum character length.
	 * }
	 * @return array{valid: bool, reason: string}
	 */
	public function validate_title( $title, array $options = array() ): array {
		$raw = (string) $title;

		if ( $this->has_unresolved_placeholders( $raw ) ) {
			return array( 'valid' => false, 'reason' => 'unresolved_placeholders' );
		}

		$placeholder_components = isset( $options['placeholder_components'] ) && is_array( $options['placeholder_components'] )
			? $options['placeholder_components']
			: array();
		if ( in_array( 'post_title', $placeholder_components, true ) || in_array( 'title', $placeholder_components, true ) ) {
			return array( 'valid' => false, 'reason' => 'placeholder_meta' );
		}

		$cleaned = $this->strip_wrapping_quotes( trim( wp_strip_all_tags( $raw ) ) );
		if ( '' === $cleaned ) {
			return array( 'valid' => false, 'reason' => 'empty' );
		}

		if ( $this->is_placeholder_title( $cleaned ) ) {
			return array( 'valid' => false, 'reason' => 'fallback_title' );
		}

		$min_length = isset( $options['min_length'] )
			? (int) $options['min_length']
			: (int) apply_filters( 'aips_validator_title_min_length', 3 );
		$max_length = isset( $options['max_length'] )
			? (int) $options['max_length']
			: (int) apply_filters( 'aips_validator_title_max_length', 300 );

		$len = mb_strlen( $cleaned );
		if ( $len < $min_length ) {
			return array( 'valid' => false, 'reason' => 'too_short' );
		}
		if ( $max_length > 0 && $len > $max_length ) {
			return array( 'valid' => false, 'reason' => 'too_long' );
		}

		return array( 'valid' => true, 'reason' => 'valid' );
	}

	/**
	 * Validate a post excerpt.
	 *
	 * @param string $excerpt Candidate excerpt.
	 * @param array  $options {
	 *     Optional validation options.
	 *
	 *     @type string $title      Post title to check against for duplication.
	 *     @type int    $min_length Minimum character length. Default 20.
	 * }
	 * @return array{valid: bool, reason: string}
	 */
	public function validate_excerpt( $excerpt, array $options = array() ): array {
		$raw = (string) $excerpt;

		if ( $this->has_unresolved_placeholders( $raw ) ) {
			return array( 'valid' => false, 'reason' => 'unresolved_placeholders' );
		}

		$cleaned = $this->strip_wrapping_quotes( trim( wp_strip_all_tags( $raw ) ) );
		if ( '' === $cleaned ) {
			return array( 'valid' => false, 'reason' => 'empty' );
		}

		if ( $this->is_refusal_text( $cleaned ) ) {
			return array( 'valid' => false, 'reason' => 'refusal_text' );
		}

		if ( isset( $options['title'] ) ) {
			$cleaned_title = $this->strip_wrapping_quotes( trim( wp_strip_all_tags( (string) $options['title'] ) ) );
			if ( '' !== $cleaned_title && mb_strtolower( $cleaned ) === mb_strtolower( $cleaned_title ) ) {
				return array( 'valid' => false, 'reason' => 'equals_title' );
			}
		}

		$min_length = isset( $options['min_length'] )
			? (int) $options['min_length']
			: (int) apply_filters( 'aips_validator_excerpt_min_length', 20 );

		if ( $min_length > 0 && mb_strlen( $cleaned ) < $min_length ) {
			return array( 'valid' => false, 'reason' => 'too_short' );
		}

		return array( 'valid' => true, 'reason' => 'valid' );
	}

	/**
	 * Validate post body content.
	 *
	 * @param string $content Candidate content.
	 * @param array  $options {
	 *     Optional validation options.
	 *
	 *     @type int  $min_words     Minimum word count. Default 50.
	 *     @type bool $require_block Require at least one HTML/Gutenberg block element. Default true.
	 * }
	 * @return array{valid: bool, reason: string}
	 */
	public function validate_content( $content, array $options = array() ): array {
		$raw = (string) $content;

		if ( $this->has_unresolved_placeholders( $raw, true ) ) {
			return array( 'valid' => false, 'reason' => 'unresolved_placeholders' );
		}

		$plain = trim( wp_strip_all_tags( $raw ) );
		if ( '' === $plain ) {
			return array( 'valid' => false, 'reason' => 'empty' );
		}

		if ( $this->is_refusal_text( $plain ) ) {
			return array( 'valid' => false, 'reason' => 'refusal_text' );
		}

		$min_words = isset( $options['min_words'] )
			? (int) $options['min_words']
			: (int) apply_filters( 'aips_validator_content_min_words', 50 );

		if ( $min_words > 0 ) {
			$word_count = $this->count_words( $plain );
			if ( $word_count < $min_words ) {
				return array( 'valid' => false, 'reason' => 'too_short' );
			}
		}

		$require_block = isset( $options['require_block'] )
			? (bool) $options['require_block']
			: (bool) apply_filters( 'aips_validator_content_require_block', true );

		if ( $require_block && ! $this->has_block_element( $raw ) ) {
			return array( 'valid' => false, 'reason' => 'missing_block_element' );
		}

		return array( 'valid' => true, 'reason' => 'valid' );
	}

	/**
	 * Validate a post slug (optional component).
	 *
	 * @param string $slug    Candidate slug.
	 * @param array  $options Optional validation options.
	 * @return array{valid: bool, reason: string}
	 */
	public function validate_slug( $slug, array $options = array() ): array {
		$raw = trim( (string) $slug );
		if ( '' === $raw ) {
			return array( 'valid' => false, 'reason' => 'empty' );
		}

		if ( $this->has_unresolved_placeholders( $raw ) ) {
			return array( 'valid' => false, 'reason' => 'unresolved_placeholders' );
		}

		return array( 'valid' => true, 'reason' => 'valid' );
	}

	/**
	 * Check whether text contains unresolved {{variable}} placeholders.
	 *
	 * @param string $text                Input text.
	 * @param bool   $ignore_code_regions Skip <pre>, <code> and Markdown code before checking.
	 *                                    Only post content may hold code samples, so titles,
	 *                                    excerpts and slugs keep the strict check.
	 * @return bool
	 */
	public function has_unresolved_placeholders( string $text, bool $ignore_code_regions = false ): bool {
		$haystack = $ignore_code_regions ? $this->strip_code_regions( $text ) : $text;
		return (bool) preg_match( '/\{\{[^{}]+\}\}/', $haystack );
	}

	/**
	 * Remove code samples before placeholder detection.
	 *
	 * Template engines such as Blade, Twig, Vue and Handlebars use {{ ... }}
	 * as real syntax, so a code sample in <pre>/<code> or a Markdown fence is
	 * not a leaked AIPS variable.
	 *
	 * @param string $text Input text.
	 * @return string Text without code regions.
	 */
	private function strip_code_regions( string $text ): string {
		// One pass so HTML tags, fences and inline spans can't cross each other;
		// a space keeps braces on either side of a removed span from joining.
		$stripped = preg_replace(
			'#<pre\b[^>]*>.*?</pre\s*>|<code\b[^>]*>.*?</code\s*>|(`{3,}|~{3,})[\s\S]*?\1|(?<!`)(`{1,2})(?!`)[^\n]+?\2(?!`)#is',
			' ',
			$text
		);

		return is_string( $stripped ) ? $stripped : $text;
	}

	/**
	 * Check whether a title matches a known AIPS/AI fallback placeholder pattern.
	 *
	 * @param string $title Plain title text.
	 * @return bool
	 */
	public function is_placeholder_title( string $title ): bool {
		$trimmed = trim( $title );
		if ( '' === $trimmed ) {
			return false;
		}

		if ( preg_match( '/^(?:AIPS|AI)\s+Generated\s+Post(?:\s*[:\-]|$|\s*\(\d+\))/i', $trimmed ) ) {
			return true;
		}

		$localized_prefixes = array_unique( array_filter( array(
			__( 'AIPS Generated Post', 'ai-post-scheduler' ),
			__( 'AI Generated Post', 'ai-post-scheduler' ),
		) ) );

		foreach ( $localized_prefixes as $prefix ) {
			if ( preg_match( '/^' . preg_quote( $prefix, '/' ) . '(?:\s*[:\-]|$|\s*\(\d+\))/iu', $trimmed ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether text appears to be an AI model refusal or policy apology.
	 *
	 * @param string $plain_text Plain text without HTML tags.
	 * @return bool
	 */
	public function is_refusal_text( string $plain_text ): bool {
		$patterns = array(
			'/^\s*(?:I[\'’]m sorry|I am sorry),?\s+(?:but\s+)?I\s+(?:can[\'’]t|cannot|am unable to)\b/iu',
			'/^\s*I\s+(?:cannot|can[\'’]t|am unable to)\s+(?:fulfill|assist|complete|generate|write|comply)\b/iu',
			'/^\s*As an AI(?:\s+language\s+model)?,?\s+I\s+(?:can[\'’]t|cannot|don[\'’]t|do not)\b/iu',
		);

		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $plain_text ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether content contains at least one HTML or Gutenberg block element.
	 *
	 * @param string $html Raw HTML/block content.
	 * @return bool
	 */
	private function has_block_element( string $html ): bool {
		if ( false !== strpos( $html, '<!-- wp:' ) ) {
			return true;
		}

		return (bool) preg_match( '/<(?:p|h[1-6]|ul|ol|blockquote|pre|div|section|article|table|figure)\b/i', $html );
	}

	/**
	 * Count words across Latin, non-Latin, and CJK/Hangul scripts.
	 *
	 * @param string $plain_text Plain text without HTML tags.
	 * @return int
	 */
	private function count_words( string $plain_text ): int {
		$count = preg_match_all( '/\p{Han}|\p{Hiragana}|\p{Katakana}|\p{Hangul}|[\p{L}\p{N}]+(?:[\'_’-][\p{L}\p{N}]+)*/u', $plain_text );
		if ( false === $count ) {
			return str_word_count( $plain_text );
		}

		return (int) $count;
	}

	/**
	 * Strip leading and trailing quotation marks and surrounding whitespace from a string.
	 *
	 * @param string $text Input text.
	 * @return string
	 */
	private function strip_wrapping_quotes( string $text ): string {
		$stripped = preg_replace( '/^[\s"\'`\x{201C}\x{201D}\x{2018}\x{2019}]+|[\s"\'`\x{201C}\x{201D}\x{2018}\x{2019}]+$/u', '', $text );
		if ( null === $stripped ) {
			$quote_chars = "\"'`\xE2\x80\x9C\xE2\x80\x9D\xE2\x80\x98\xE2\x80\x99";
			$current     = trim( $text );
			do {
				$previous = $current;
				$current  = trim( trim( $current, $quote_chars ) );
			} while ( $current !== $previous );

			return $current;
		}

		return $stripped;
	}
}

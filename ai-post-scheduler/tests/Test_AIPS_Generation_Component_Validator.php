<?php
/**
 * Tests for AIPS_Generation_Component_Validator.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Generation_Component_Validator extends WP_UnitTestCase {

	/** @var AIPS_Generation_Component_Validator */
	private $validator;

	public function setUp(): void {
		parent::setUp();
		$this->validator = new AIPS_Generation_Component_Validator();
	}

	public function test_validate_title_rejects_empty_and_quotes_only() {
		$empty = $this->validator->validate_title('');
		$this->assertFalse($empty['valid']);
		$this->assertSame('empty', $empty['reason']);

		$quotes = $this->validator->validate_title('  "   "  ');
		$this->assertFalse($quotes['valid']);
		$this->assertSame('empty', $quotes['reason']);

		$tags = $this->validator->validate_title('<span>   </span>');
		$this->assertFalse($tags['valid']);
		$this->assertSame('empty', $tags['reason']);
	}

	public function test_validate_title_rejects_fallback_and_unresolved_placeholders() {
		$aips_fallback = $this->validator->validate_title('AIPS Generated Post: AI Security - 2026-12-06');
		$this->assertFalse($aips_fallback['valid']);
		$this->assertSame('fallback_title', $aips_fallback['reason']);

		$ai_fallback = $this->validator->validate_title('AI Generated Post (2)');
		$this->assertFalse($ai_fallback['valid']);
		$this->assertSame('fallback_title', $ai_fallback['reason']);

		$unresolved = $this->validator->validate_title('Guide to {{topic}} in 2026');
		$this->assertFalse($unresolved['valid']);
		$this->assertSame('unresolved_placeholders', $unresolved['reason']);

		$meta_flagged = $this->validator->validate_title('Valid Looking Title', array(
			'placeholder_components' => array('post_title'),
		));
		$this->assertFalse($meta_flagged['valid']);
		$this->assertSame('placeholder_meta', $meta_flagged['reason']);
	}

	public function test_validate_title_accepts_valid_title() {
		$res = $this->validator->validate_title('Understanding WordPress Cron Locking');
		$this->assertTrue($res['valid']);
		$this->assertSame('valid', $res['reason']);
	}

	public function test_validate_excerpt_rejects_short_duplicate_and_placeholders() {
		$empty = $this->validator->validate_excerpt('');
		$this->assertFalse($empty['valid']);

		$short = $this->validator->validate_excerpt('Too short');
		$this->assertFalse($short['valid']);
		$this->assertSame('too_short', $short['reason']);

		$same = $this->validator->validate_excerpt('Understanding WordPress Cron Locking', array(
			'title' => 'Understanding WordPress Cron Locking',
		));
		$this->assertFalse($same['valid']);
		$this->assertSame('equals_title', $same['reason']);

		$placeholder = $this->validator->validate_excerpt('Learn all about {{topic}} in this detailed guide.');
		$this->assertFalse($placeholder['valid']);
		$this->assertSame('unresolved_placeholders', $placeholder['reason']);

		$valid = $this->validator->validate_excerpt('A practical guide to keeping scheduled WordPress jobs resilient.');
		$this->assertTrue($valid['valid']);
	}

	public function test_validate_content_rejects_refusal_placeholders_short_and_missing_blocks() {
		$refusal = $this->validator->validate_content(
			"<p>I'm sorry, but I can't assist with that request.</p>",
			array('min_words' => 1)
		);
		$this->assertFalse($refusal['valid']);
		$this->assertSame('refusal_text', $refusal['reason']);

		$placeholder = $this->validator->validate_content('<p>Write about {{topic}} here with enough words.</p>', array('min_words' => 1));
		$this->assertFalse($placeholder['valid']);
		$this->assertSame('unresolved_placeholders', $placeholder['reason']);

		$too_short = $this->validator->validate_content('<p>Just a few words.</p>');
		$this->assertFalse($too_short['valid']);
		$this->assertSame('too_short', $too_short['reason']);

		$no_block = $this->validator->validate_content(str_repeat('word ', 60));
		$this->assertFalse($no_block['valid']);
		$this->assertSame('missing_block_element', $no_block['reason']);

		$valid = $this->validator->validate_content('<p>' . str_repeat('word ', 55) . '</p>');
		$this->assertTrue($valid['valid']);
	}

	public function test_validate_title_preserves_legitimate_titles_and_enforces_boundaries() {
		$legit_plural = $this->validator->validate_title('AI Generated Posts: Pros and Cons');
		$this->assertTrue($legit_plural['valid']);

		$legit_ideas = $this->validator->validate_title('AI Generated Post Ideas for 2026');
		$this->assertTrue($legit_ideas['valid']);

		$stacked_fallback = $this->validator->validate_title('AI Generated Post (2) (2)');
		$this->assertFalse($stacked_fallback['valid']);
		$this->assertSame('fallback_title', $stacked_fallback['reason']);

		$short = $this->validator->validate_title('AB');
		$this->assertFalse($short['valid']);
		$this->assertSame('too_short', $short['reason']);

		$long = $this->validator->validate_title(str_repeat('a', 301));
		$this->assertFalse($long['valid']);
		$this->assertSame('too_long', $long['reason']);
	}

	public function test_validate_title_rejects_translated_fallback_prefix() {
		$filter = static function ($translation, $text, $domain) {
			if ('ai-post-scheduler' === $domain && 'AI Generated Post' === $text) {
				return 'Entrada generada por IA';
			}
			return $translation;
		};
		add_filter('gettext', $filter, 10, 3);
		try {
			$translated = $this->validator->validate_title('Entrada generada por IA: Tema 2026');
			$this->assertFalse($translated['valid']);
			$this->assertSame('fallback_title', $translated['reason']);

			$legit = $this->validator->validate_title('Entrada generada por IA avanzada');
			$this->assertTrue($legit['valid']);
		} finally {
			remove_filter('gettext', $filter, 10);
		}
	}

	public function test_validate_content_accepts_non_latin_scripts_and_curly_apostrophe_refusals() {
		$japanese = $this->validator->validate_content('<p>これは日本語のテスト記事です。</p>', array('min_words' => 1, 'require_block' => false));
		$this->assertTrue($japanese['valid']);

		$cyrillic = $this->validator->validate_content('<p>Статья на русском языке</p>', array('min_words' => 1, 'require_block' => false));
		$this->assertTrue($cyrillic['valid']);

		$punctuation_only = $this->validator->validate_content('<p>!!! --- ...</p>', array('min_words' => 1, 'require_block' => false));
		$this->assertFalse($punctuation_only['valid']);
		$this->assertSame('too_short', $punctuation_only['reason']);

		$curly_refusal = $this->validator->validate_content('<p>I’m sorry, but I can’t assist with that request.</p>', array('min_words' => 1));
		$this->assertFalse($curly_refusal['valid']);
		$this->assertSame('refusal_text', $curly_refusal['reason']);
	}

	public function test_validate_excerpt_rejects_quoted_duplicate_and_refusal() {
		$quoted_same = $this->validator->validate_excerpt('"Understanding WordPress Cron Locking"', array(
			'title'      => 'Understanding WordPress Cron Locking',
			'min_length' => 1,
		));
		$this->assertFalse($quoted_same['valid']);
		$this->assertSame('equals_title', $quoted_same['reason']);

		$refusal = $this->validator->validate_excerpt("I'm sorry, but I cannot summarize this topic.", array('min_length' => 1));
		$this->assertFalse($refusal['valid']);
		$this->assertSame('refusal_text', $refusal['reason']);
	}

	public function test_has_unresolved_placeholders_ignores_template_syntax_in_code_samples() {
		$blade = '<p>Render the title:</p><pre><code>&lt;h1&gt;{{ $post-&gt;title }}&lt;/h1&gt;</code></pre>';
		$this->assertFalse($this->validator->has_unresolved_placeholders($blade, true));

		$twig = '<p>Use <code>{{ user.name|upper }}</code> in Twig.</p>';
		$this->assertFalse($this->validator->has_unresolved_placeholders($twig, true));

		$fenced = "Example:\n```\n{{ \$slot }}\n```";
		$this->assertFalse($this->validator->has_unresolved_placeholders($fenced, true));

		$leaked = '<p>Compare {{PHPFramework1}} with Laravel.</p><pre><code>{{ $ok }}</code></pre>';
		$this->assertTrue($this->validator->has_unresolved_placeholders($leaked, true));
	}

	public function test_code_stripping_edge_cases() {
		// A leak between a stripped <code> span and a later backtick is still caught.
		$this->assertTrue($this->validator->has_unresolved_placeholders('<p>Use `<code>{{ $x }}</code>` and {{leaked}} and `y`</p>', true));
		// Removed spans don't glue the braces around them into a placeholder.
		$this->assertFalse($this->validator->has_unresolved_placeholders('{<code>x</code>{topic}}', true));
		// Four-backtick, tilde and double-backtick code are all skipped.
		$this->assertFalse($this->validator->has_unresolved_placeholders("````\n```\n{{ \$title }}\n```\n````", true));
		$this->assertFalse($this->validator->has_unresolved_placeholders("~~~\n{{ \$a }}\n~~~", true));
		$this->assertFalse($this->validator->has_unresolved_placeholders('`` `{{ $title }}` ``', true));
	}

	public function test_only_content_ignores_code_regions() {
		$slug = $this->validator->validate_slug('`{{MissingSlug}}`');
		$this->assertFalse($slug['valid']);
		$this->assertSame('unresolved_placeholders', $slug['reason']);

		$title = $this->validator->validate_title('<code>{{topic}}</code>');
		$this->assertFalse($title['valid']);
		$this->assertSame('unresolved_placeholders', $title['reason']);

		$this->assertTrue($this->validator->has_unresolved_placeholders('<code>{{topic}}</code>'));
	}

	public function test_has_unresolved_placeholders_ignores_multiline_code_braces_and_validate_slug() {
		$code = "<pre>function demo() {\n  return {\n    ok: true\n  };\n}\n</pre>";
		$this->assertFalse($this->validator->has_unresolved_placeholders($code, true));

		$empty_slug = $this->validator->validate_slug('   ');
		$this->assertFalse($empty_slug['valid']);
		$this->assertSame('empty', $empty_slug['reason']);

		$placeholder_slug = $this->validator->validate_slug('{{MissingSlug}}');
		$this->assertFalse($placeholder_slug['valid']);
		$this->assertSame('unresolved_placeholders', $placeholder_slug['reason']);

		$valid_slug = $this->validator->validate_slug('wordpress-cron-locking');
		$this->assertTrue($valid_slug['valid']);
	}
}

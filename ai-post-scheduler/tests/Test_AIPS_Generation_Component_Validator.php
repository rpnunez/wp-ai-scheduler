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
}

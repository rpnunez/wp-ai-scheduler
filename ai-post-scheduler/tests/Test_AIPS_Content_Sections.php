<?php
/**
 * Content sections (issue #2548): per-template settings, the prompt block,
 * post-processing (FAQ accordion, pros and cons, who should buy, table of
 * contents, formatting check), FAQPage JSON-LD and template persistence.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Content_Sections extends WP_UnitTestCase {

	/** @var int[] Template IDs created by these tests. */
	private $template_ids = array();

	public function setUp(): void {
		parent::setUp();
		AIPS_DB_Manager::install_tables();

		// Admins keep unfiltered_html, so kses does not rewrite test content.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tearDown(): void {
		$repository = new AIPS_Template_Repository();
		foreach ( $this->template_ids as $template_id ) {
			$repository->delete( $template_id );
		}
		$this->template_ids = array();

		remove_all_filters( 'aips_output_faq_jsonld' );
		remove_all_filters( 'aips_output_product_jsonld' );
		remove_all_filters( 'aips_toc_min_headings' );
		remove_all_filters( 'aips_content_section_headings' );
		parent::tearDown();
	}

	// -------------------------------------------------------------------------
	// Fixtures
	// -------------------------------------------------------------------------

	private function article_html() {
		return '<p>Standing desks changed how I work. This guide covers the basics.</p>'
			. '<h2>Why it matters</h2><p>Sitting all day is hard on your back.</p>'
			. '<h3>The research</h3><p>Studies point both ways.</p>'
			. '<h2>Pros and Cons</h2>'
			. '<h3>Pros</h3><ul><li>Better posture</li><li>More energy</li></ul>'
			. '<h3>Cons:</h3><ul><li>Expensive</li></ul>'
			. '<h2>Who Should Buy</h2><p>People who work at a desk all day.</p><ul><li>Skip it if you rarely sit.</li></ul>'
			. '<h2>Frequently Asked Questions</h2>'
			. '<h3>Is standing all day better?</h3><p>No. Alternate between sitting and standing.</p>'
			. '<h3>How high should the desk be?</h3><p>At elbow height.</p><p>Keep wrists straight.</p>'
			. '<h2>Conclusion</h2><p>Try one for a month.</p>'
			. "\n[post_image index=\"1\"]\n";
	}

	private function all_on() {
		return array(
			'faq'            => 1,
			'faq_schema'     => 1,
			'toc'            => 1,
			'pros_cons'      => 1,
			'who_should_buy' => 1,
		);
	}

	private function make_post( $content, $faq_schema = true ) {
		$post_id = self::factory()->post->create( array(
			'post_title'   => 'Standing desks',
			'post_content' => $content,
			'post_status'  => 'publish',
		) );
		if ( $faq_schema ) {
			update_post_meta( $post_id, AIPS_Content_Sections::META_FAQ_SCHEMA, 1 );
		}
		return $post_id;
	}

	private function decode_script( $markup ) {
		$this->assertMatchesRegularExpression( '#^<script type="application/ld\+json">(.+)</script>$#s', $markup );
		preg_match( '#^<script type="application/ld\+json">(.+)</script>$#s', $markup, $m );
		$data = json_decode( $m[1], true );
		$this->assertIsArray( $data );
		return $data;
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function test_defaults_are_all_off_including_faq_structured_data() {
		$settings = AIPS_Content_Sections::normalize( null );

		$this->assertSame( AIPS_Content_Sections::defaults(), $settings );
		$this->assertFalse( $settings['faq'] );
		$this->assertFalse( $settings['faq_schema'] );
		$this->assertFalse( AIPS_Content_Sections::any_enabled( $settings ) );

		// Turning the FAQ on does not turn its structured data on.
		$this->assertFalse( AIPS_Content_Sections::normalize( array( 'faq' => '1' ) )['faq_schema'] );
	}

	public function test_normalize_accepts_json_and_request_values_and_clamps_numbers() {
		$settings = AIPS_Content_Sections::normalize( '{"faq":"true","faq_count":"99","max_sentences":"0","subheading_words":"50","toc":"false","bogus":1}' );

		$this->assertTrue( $settings['faq'] );
		$this->assertFalse( $settings['toc'] );
		$this->assertSame( AIPS_Content_Sections::FAQ_COUNT_MAX, $settings['faq_count'] );
		$this->assertSame( AIPS_Content_Sections::MAX_SENTENCES_MIN, $settings['max_sentences'] );
		$this->assertSame( AIPS_Content_Sections::SUBHEADING_WORDS_MIN, $settings['subheading_words'] );
		$this->assertArrayNotHasKey( 'bogus', $settings );

		$json = AIPS_Content_Sections::from_request( array( 'pros_cons' => '1', 'faq' => '0' ) );
		$this->assertTrue( json_decode( $json, true )['pros_cons'] );
		$this->assertFalse( json_decode( $json, true )['faq'] );

		$this->assertSame( AIPS_Content_Sections::defaults(), AIPS_Content_Sections::normalize( 'not json' ) );
	}

	// -------------------------------------------------------------------------
	// Prompt
	// -------------------------------------------------------------------------

	public function test_prompt_block_is_empty_when_nothing_is_on() {
		$builder = new AIPS_Prompt_Builder_Content_Sections();

		$this->assertSame( '', $builder->build( (object) array( 'prompt_template' => 'x' ) ) );
		$this->assertSame( '', $builder->build( (object) array( 'content_sections' => AIPS_Content_Sections::to_json( array() ) ) ) );
	}

	public function test_prompt_block_names_structure_and_uses_prompt_section_guidance() {
		$repo = new class() {
			public function get_by_keys( $keys ) {
				return array(
					'faq' => (object) array( 'section_key' => 'faq', 'content' => 'Answer like a <b>friendly expert</b>.', 'is_active' => 1 ),
					'pros_cons' => (object) array( 'section_key' => 'pros_cons', 'content' => 'Inactive guidance.', 'is_active' => 0 ),
				);
			}
		};
		$builder = new AIPS_Prompt_Builder_Content_Sections( $repo );
		$block   = $builder->build_from_settings( array(
			'faq'              => 1,
			'faq_count'        => 4,
			'toc'              => 1,
			'pros_cons'        => 1,
			'short_paragraphs' => 1,
			'max_sentences'    => 2,
			'subheadings'      => 1,
			'subheading_words' => 250,
		) );

		$this->assertStringContainsString( 'H2 heading "Frequently Asked Questions" containing 4 questions', $block );
		$this->assertStringContainsString( 'Answer like a friendly expert.', $block );
		$this->assertStringContainsString( 'H2 heading "Pros and Cons"', $block );
		$this->assertStringNotContainsString( 'Inactive guidance.', $block );
		$this->assertStringContainsString( 'Do not write a table of contents', $block );
		$this->assertStringContainsString( 'at most 2 sentences', $block );
		$this->assertStringContainsString( 'every 250 words', $block );
		$this->assertStringNotContainsString( 'Who should buy', $block );
	}

	public function test_post_content_prompt_includes_block_only_for_templates_that_turn_sections_on() {
		$builder = new AIPS_Prompt_Builder_Post_Content();

		$plain = $builder->build( (object) array( 'prompt_template' => 'Write about desks.', 'article_structure_id' => null ) );
		$this->assertStringNotContainsString( 'Article sections and formatting rules', $plain );

		$template = (object) array(
			'prompt_template'      => 'Write about desks.',
			'article_structure_id' => null,
			'content_sections'     => AIPS_Content_Sections::to_json( array( 'faq' => 1 ) ),
		);
		$legacy = $builder->build( $template );
		$this->assertStringContainsString( 'Frequently Asked Questions', $legacy );

		$context = new AIPS_Template_Context( $template, null, 'Standing desks' );
		$this->assertStringContainsString( 'Frequently Asked Questions', $builder->build( $context ) );
	}

	// -------------------------------------------------------------------------
	// Post-processing
	// -------------------------------------------------------------------------

	public function test_process_leaves_content_untouched_when_nothing_is_on() {
		$html   = $this->article_html();
		$result = ( new AIPS_Content_Sections_Service() )->process( $html, array() );

		$this->assertSame( $html, $result['content'] );
		$this->assertSame( array(), $result['applied'] );
	}

	public function test_faq_becomes_accessible_accordion_and_returns_pairs() {
		$result = ( new AIPS_Content_Sections_Service() )->process( $this->article_html(), array( 'faq' => 1 ) );
		$html   = $result['content'];

		$this->assertSame( array( 'faq' ), $result['applied'] );
		$this->assertCount( 2, $result['faq'] );
		$this->assertSame( 'Is standing all day better?', $result['faq'][0]['question'] );
		$this->assertSame( 'At elbow height. Keep wrists straight.', $result['faq'][1]['answer'] );

		$this->assertStringContainsString( '<h2>Frequently Asked Questions</h2><div class="aips-faq">', $html );
		$this->assertSame( 2, substr_count( $html, '<details class="aips-faq__item">' ) );
		$this->assertStringContainsString( '<summary class="aips-faq__question"><h3 class="aips-faq__question-text">Is standing all day better?</h3></summary>', $html );
		$this->assertStringContainsString( '<div class="aips-faq__answer"><p>At elbow height.</p><p>Keep wrists straight.</p></div>', $html );
		// Content after the FAQ and shortcodes are kept.
		$this->assertStringContainsString( '<h2>Conclusion</h2><p>Try one for a month.</p>', $html );
		$this->assertStringContainsString( '[post_image index="1"]', $html );

		// The saved markup reads back to the same pairs.
		$this->assertSame( $result['faq'], ( new AIPS_Content_Sections_Service() )->extract_faq_from_markup( $html ) );
	}

	public function test_pros_cons_and_who_should_buy_are_wrapped() {
		$result = ( new AIPS_Content_Sections_Service() )->process( $this->article_html(), array( 'pros_cons' => 1, 'who_should_buy' => 1 ) );
		$html   = $result['content'];

		$this->assertSame( array( 'pros_cons', 'who_should_buy' ), $result['applied'] );
		$this->assertStringContainsString( '<h2>Pros and Cons</h2><div class="aips-pros-cons"><div class="aips-pros-cons__column aips-pros-cons__pros"><h3>Pros</h3><ul><li>Better posture</li>', $html );
		$this->assertStringContainsString( '<div class="aips-pros-cons__column aips-pros-cons__cons"><h3>Cons:</h3><ul><li>Expensive</li></ul></div></div>', $html );
		$this->assertStringContainsString( '<h2>Who Should Buy</h2><div class="aips-who-should-buy"><p>People who work at a desk all day.</p><ul><li>Skip it if you rarely sit.</li></ul></div>', $html );
	}

	public function test_table_of_contents_links_headings_and_nests_h3() {
		$result = ( new AIPS_Content_Sections_Service() )->process( $this->article_html(), $this->all_on() );
		$html   = $result['content'];

		$this->assertContains( 'toc', $result['applied'] );
		// Inserted before the first heading, after the intro.
		$this->assertMatchesRegularExpression( '#^<p>Standing desks changed how I work\. This guide covers the basics\.</p><nav class="aips-toc" aria-label="Table of contents">#', $html );
		$this->assertStringContainsString( '<h2 id="why-it-matters">Why it matters</h2>', $html );
		$this->assertStringContainsString( '<li><a href="#why-it-matters">Why it matters</a><ol><li><a href="#the-research">The research</a></li></ol></li>', $html );
		$this->assertStringContainsString( '<a href="#frequently-asked-questions">Frequently Asked Questions</a>', $html );
		// FAQ questions and the Pros/Cons column headings stay out of the list.
		$this->assertStringNotContainsString( 'href="#is-standing-all-day-better"', $html );
		$this->assertStringNotContainsString( 'href="#pros"', $html );
	}

	public function test_table_of_contents_needs_enough_headings_and_keeps_ids_unique() {
		$service = new AIPS_Content_Sections_Service();

		$few = $service->process( '<p>Intro.</p><h2>One</h2><p>a</p><h2>Two</h2><p>b</p>', array( 'toc' => 1 ) );
		$this->assertSame( array( 'toc' ), $few['missing'] );
		$this->assertSame( '<p>Intro.</p><h2>One</h2><p>a</p><h2>Two</h2><p>b</p>', $few['content'] );

		$dupes = $service->process( '<h2 id="setup">Intro</h2><h2>Setup</h2><h2>Setup</h2>', array( 'toc' => 1 ) );
		$this->assertStringContainsString( '<h2 id="setup">Intro</h2>', $dupes['content'] );
		$this->assertStringContainsString( '<h2 id="setup-2">Setup</h2><h2 id="setup-3">Setup</h2>', $dupes['content'] );
	}

	public function test_sections_the_model_left_out_are_reported_missing() {
		$result = ( new AIPS_Content_Sections_Service() )->process( '<p>No sections here.</p>', array( 'faq' => 1, 'pros_cons' => 1, 'who_should_buy' => 1 ) );

		$this->assertSame( array( 'pros_cons', 'who_should_buy', 'faq' ), $result['missing'] );
		$this->assertSame( '<p>No sections here.</p>', $result['content'] );
	}

	public function test_processing_twice_does_not_duplicate_sections() {
		$service = new AIPS_Content_Sections_Service();
		$once    = $service->process( $this->article_html(), $this->all_on() );
		$twice   = $service->process( $once['content'], $this->all_on() );

		$this->assertSame( 1, substr_count( $twice['content'], 'class="aips-toc"' ) );
		$this->assertSame( 1, substr_count( $twice['content'], 'class="aips-faq"' ) );
		$this->assertSame( 1, substr_count( $twice['content'], 'class="aips-pros-cons"' ) );
	}

	public function test_formatting_check_reports_long_paragraphs_and_stretches() {
		$long = '<p>' . str_repeat( 'word ', 120 ) . '</p>';
		$html = '<p>One. Two. Three. Four.</p><h2>Part</h2>' . $long . $long . '<h2>End</h2><p>Short.</p>';

		$result = ( new AIPS_Content_Sections_Service() )->process( $html, array(
			'short_paragraphs' => 1,
			'max_sentences'    => 3,
			'subheadings'      => 1,
			'subheading_words' => 200,
		) );

		$this->assertSame( 1, $result['report']['long_paragraphs'] );
		$this->assertSame( 4, $result['report']['longest_paragraph'] );
		$this->assertSame( 1, $result['report']['long_stretches'] );
		$this->assertSame( 240, $result['report']['longest_stretch_words'] );
		// The check never rewrites content.
		$this->assertSame( $html, $result['content'] );
	}

	public function test_save_post_meta_marks_faq_schema_only_when_turned_on() {
		$service = new AIPS_Content_Sections_Service();
		$result  = $service->process( $this->article_html(), array( 'faq' => 1, 'toc' => 1 ) );

		$off = self::factory()->post->create();
		$service->save_post_meta( $off, $result, array( 'faq' => 1, 'toc' => 1 ) );
		$this->assertSame( array( 'faq', 'toc' ), get_post_meta( $off, AIPS_Content_Sections::META_APPLIED, true ) );
		$this->assertSame( '', get_post_meta( $off, AIPS_Content_Sections::META_FAQ_SCHEMA, true ) );

		$on = self::factory()->post->create();
		$service->save_post_meta( $on, $result, array( 'faq' => 1, 'faq_schema' => 1, 'toc' => 1 ) );
		$this->assertSame( '1', (string) get_post_meta( $on, AIPS_Content_Sections::META_FAQ_SCHEMA, true ) );
	}

	public function test_faq_intro_text_stays_above_the_accordion() {
		$html   = '<p>Intro.</p><h2>Frequently Asked Questions</h2><p>Quick answers below.</p><h3>Does it fold?</h3><p>Yes.</p><h2>End</h2><p>Bye.</p>';
		$result = ( new AIPS_Content_Sections_Service() )->process( $html, array( 'faq' => 1 ) );

		$this->assertStringContainsString( '<h2>Frequently Asked Questions</h2><p>Quick answers below.</p><div class="aips-faq">', $result['content'] );
		$this->assertStringContainsString( '</details></div><h2>End</h2><p>Bye.</p>', $result['content'] );
	}

	public function test_pros_cons_columns_take_only_their_lists() {
		$html   = '<h2>Pros and Cons</h2><p>Quick view.</p><h3>Pros</h3><ul><li>Fast</li></ul><h3>Cons</h3><ul><li>Loud</li></ul><p>Overall a good buy.</p><h2>Next</h2>';
		$result = ( new AIPS_Content_Sections_Service() )->process( $html, array( 'pros_cons' => 1 ) );

		$this->assertSame( array( 'pros_cons' ), $result['applied'] );
		$this->assertStringContainsString( '<h2>Pros and Cons</h2><p>Quick view.</p><div class="aips-pros-cons">', $result['content'] );
		$this->assertStringContainsString( '<h3>Cons</h3><ul><li>Loud</li></ul></div></div><p>Overall a good buy.</p><h2>Next</h2>', $result['content'] );
	}

	public function test_pros_cons_without_lists_is_left_alone() {
		$html   = '<h2>Pros and Cons</h2><h3>Pros</h3><p>Fast.</p><h3>Cons</h3><p>Loud.</p>';
		$result = ( new AIPS_Content_Sections_Service() )->process( $html, array( 'pros_cons' => 1 ) );

		$this->assertSame( array( 'pros_cons' ), $result['missing'] );
		$this->assertSame( $html, $result['content'] );
	}

	private function block_markup() {
		return "<!-- wp:paragraph -->\n<p>Intro&nbsp;text with <a href=\"https://example.test/?a=1&b=2\">a link</a> &amp; \u{201C}quotes\u{201D}.</p>\n<!-- /wp:paragraph -->\n\n"
			. "<!-- wp:image {\"id\":5,\"sizeSlug\":\"large\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"a.jpg\" alt=\"\" class=\"wp-image-5\"/><figcaption>Caption</figcaption></figure>\n<!-- /wp:image -->\n\n"
			. "<!-- wp:embed -->\n<figure class=\"wp-block-embed\"><div class=\"wp-block-embed__wrapper\"><iframe src=\"https://www.youtube.com/embed/x\" width=\"560\" height=\"315\" allowfullscreen></iframe></div></figure>\n<!-- /wp:embed -->\n"
			. "<p>Line<br/>break <video controls><source src=\"v.mp4\" type=\"video/mp4\"></video></p>\n"
			. "<p>[gallery ids=\"1,2\"] [post_image index=\"1\"]</p>\n";
	}

	public function test_content_outside_the_sections_keeps_its_exact_markup() {
		$outside = $this->block_markup();
		$html    = $outside
			. '<h2>Why it matters</h2>' . $outside
			. '<h2>Pros and Cons</h2><h3>Pros</h3><ul><li>Fast</li></ul><h3>Cons</h3><ul><li>Loud</li></ul>'
			. '<h2>Who Should Buy</h2><p>Desk workers.</p>'
			. '<h2>Frequently Asked Questions</h2><h3>Is it loud?</h3><p>No.</p>'
			. '<h2>Conclusion</h2>' . $outside;

		$result = ( new AIPS_Content_Sections_Service() )->process( $html, $this->all_on() );

		$this->assertSame( array( 'pros_cons', 'who_should_buy', 'faq', 'toc' ), $result['applied'] );
		// Every copy outside the sections survives byte for byte: block
		// comments, &nbsp;, the unescaped & in a URL, self-closing tags,
		// the iframe, <source> without a closing tag, shortcodes.
		$this->assertSame( 3, substr_count( $result['content'], $outside ) );
		$this->assertStringStartsWith( $outside . '<nav class="aips-toc"', $result['content'] );
		$this->assertStringContainsString( '<h2 id="why-it-matters">Why it matters</h2>' . $outside, $result['content'] );
		$this->assertStringEndsWith( '<h2 id="conclusion">Conclusion</h2>' . $outside, $result['content'] );
	}

	public function test_toc_keeps_heading_tags_and_their_attributes() {
		$html   = '<H2 class="x">One</H2><p>a</p><h2 id="two">Two</h2><h3 data-note="1">Three &amp; more</h3>';
		$result = ( new AIPS_Content_Sections_Service() )->process( $html, array( 'toc' => 1 ) );

		$this->assertStringContainsString( '<H2 id="one" class="x">One</H2><p>a</p><h2 id="two">Two</h2><h3 id="three-more" data-note="1">Three &amp; more</h3>', $result['content'] );
		$this->assertStringContainsString( '<a href="#three-more">Three &amp; more</a>', $result['content'] );
	}

	public function test_nothing_is_touched_when_heading_tags_cannot_be_matched_to_the_parsed_headings() {
		$html   = '<!-- <h2>Old heading</h2> --><h2>A</h2><p>a</p><h2>B</h2><h2>Frequently Asked Questions</h2><h3>Q?</h3><p>A.</p>';
		$result = ( new AIPS_Content_Sections_Service() )->process( $html, array( 'toc' => 1, 'faq' => 1 ) );

		$this->assertSame( array( 'faq', 'toc' ), $result['missing'] );
		$this->assertSame( $html, $result['content'] );
	}

	public function test_held_paragraphs_keep_ad_injection_out_of_sections() {
		$service = new AIPS_Content_Sections_Service();
		$held    = $service->process( $this->article_html(), $this->all_on(), array( 'skip_toc' => true, 'hold_paragraphs' => true ) );

		$this->assertNotContains( 'toc', $held['applied'] );
		$this->assertStringNotContainsString( 'aips-toc', $held['content'] );
		$this->assertStringContainsString( '<aips-hold-p>At elbow height.</aips-hold-p>', $held['content'] );

		// Injectors split on </p>: only the article's own four paragraphs are slots.
		$this->assertSame( 4, substr_count( $held['content'], '</p>' ) );

		$released = AIPS_Content_Sections_Service::release_paragraphs( $held['content'] );
		$this->assertStringNotContainsString( 'aips-hold-p', $released );
		$this->assertStringContainsString( '<div class="aips-faq__answer"><p>At elbow height.</p><p>Keep wrists straight.</p></div>', $released );
		$this->assertSame( $released, AIPS_Content_Sections_Service::release_paragraphs( $released ) );
	}

	public function test_toc_pass_after_injection_skips_injected_headings() {
		$service  = new AIPS_Content_Sections_Service();
		$held     = $service->process( $this->article_html(), $this->all_on(), array( 'skip_toc' => true, 'hold_paragraphs' => true ) );
		$injected = AIPS_Content_Sections_Service::release_paragraphs( $held['content'] )
			. '<div class="aips-ad-slot" data-ad-set-id="1"><h2>Sponsored</h2></div>'
			. '<div class="aips-monetization-block"><h3>Deal</h3></div>';

		$toc = $service->process( $injected, $this->all_on(), array( 'only_toc' => true ) );

		$this->assertSame( array( 'toc' ), $toc['applied'] );
		$this->assertStringContainsString( '<div class="aips-toc__title">Contents</div>', $toc['content'] );
		$this->assertStringNotContainsString( '>Sponsored</a>', $toc['content'] );
		$this->assertStringNotContainsString( '>Deal</a>', $toc['content'] );
		$this->assertSame( 1, substr_count( $toc['content'], 'class="aips-faq"' ) );
	}

	public function test_content_regeneration_applies_sections() {
		$generator = $this->getMockBuilder( AIPS_Generator::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'set_conversation', 'prepare_content_prompt', 'generate_content', 'normalize_generated_content_for_wordpress' ) )
			->getMock();
		$generator->method( 'prepare_content_prompt' )->willReturnArgument( 0 );
		$generator->method( 'generate_content' )->willReturn( $this->article_html() );
		$generator->method( 'normalize_generated_content_for_wordpress' )->willReturnArgument( 0 );

		$template = (object) array(
			'id'                   => 0,
			'prompt_template'      => 'Write about desks.',
			'article_structure_id' => null,
			'post_status'          => 'draft',
			'content_sections'     => AIPS_Content_Sections::to_json( array( 'faq' => 1, 'faq_schema' => 1, 'toc' => 1 ) ),
		);
		$context = new AIPS_Template_Context( $template, null, 'Standing desks' );
		$post_id = self::factory()->post->create();

		$component = new AIPS_Content_Post_Component( $generator );
		$result    = $component->regenerate( $post_id, $context, null, '', array( 'preserve_placeholders' => true ) );

		$this->assertIsString( $result );
		$this->assertStringContainsString( 'class="aips-faq"', $result );
		$this->assertStringContainsString( 'class="aips-toc"', $result );
		$this->assertSame( '1', (string) get_post_meta( $post_id, AIPS_Content_Sections::META_FAQ_SCHEMA, true ) );
	}

	// -------------------------------------------------------------------------
	// FAQPage JSON-LD
	// -------------------------------------------------------------------------

	public function test_faq_jsonld_is_built_from_the_saved_accordion() {
		$processed = ( new AIPS_Content_Sections_Service() )->process( $this->article_html(), array( 'faq' => 1 ) );
		$post_id   = $this->make_post( $processed['content'] );
		$service   = new AIPS_Schema_Jsonld_Service();

		$data = $this->decode_script( $service->render_faq_script_tag( $post_id ) );
		$this->assertSame( 'FAQPage', $data['@type'] );
		$this->assertCount( 2, $data['mainEntity'] );
		$this->assertSame( 'Question', $data['mainEntity'][0]['@type'] );
		$this->assertSame( 'Is standing all day better?', $data['mainEntity'][0]['name'] );
		$this->assertSame( 'Answer', $data['mainEntity'][0]['acceptedAnswer']['@type'] );
		$this->assertSame( 'No. Alternate between sitting and standing.', $data['mainEntity'][0]['acceptedAnswer']['text'] );
	}

	public function test_faq_jsonld_needs_opt_in_and_respects_filter_and_seo_plugin_blocks() {
		$processed = ( new AIPS_Content_Sections_Service() )->process( $this->article_html(), array( 'faq' => 1 ) );
		$service   = new AIPS_Schema_Jsonld_Service();

		$not_opted = $this->make_post( $processed['content'], false );
		$this->assertFalse( $service->should_output_faq_for_post( $not_opted ) );

		$opted = $this->make_post( $processed['content'] );
		$this->assertTrue( $service->should_output_faq_for_post( $opted ) );

		add_filter( 'aips_output_faq_jsonld', '__return_false' );
		$this->assertFalse( $service->should_output_faq_for_post( $opted ) );
		remove_all_filters( 'aips_output_faq_jsonld' );

		$yoast = $this->make_post( '<!-- wp:yoast/faq-block {"questions":[]} --><div class="schema-faq"></div><!-- /wp:yoast/faq-block -->' . $processed['content'] );
		$this->assertTrue( $service->has_conflicting_faq_schema( $yoast ) );
		$this->assertFalse( $service->should_output_faq_for_post( $yoast ) );
	}

	public function test_faq_jsonld_printed_in_head_alongside_product() {
		$processed = ( new AIPS_Content_Sections_Service() )->process( $this->article_html(), array( 'faq' => 1 ) );
		$post_id   = $this->make_post( $processed['content'] );
		update_post_meta( $post_id, 'price', '10' );
		update_post_meta( $post_id, 'currency', 'USD' );

		$this->go_to( get_permalink( $post_id ) );

		ob_start();
		( new AIPS_Schema_Jsonld_Service() )->print_head_markup();
		$output = ob_get_clean();

		$this->assertSame( 2, substr_count( $output, 'application/ld+json' ) );
		$this->assertStringContainsString( '"@type":"FAQPage"', $output );
		$this->assertStringContainsString( '"@type":"Product"', $output );
	}

	public function test_faq_jsonld_empty_without_accordion() {
		$post_id = $this->make_post( '<p>No FAQ.</p>' );
		$this->assertSame( '', ( new AIPS_Schema_Jsonld_Service() )->render_faq_script_tag( $post_id ) );
	}

	// -------------------------------------------------------------------------
	// Persistence and contexts
	// -------------------------------------------------------------------------

	public function test_template_saves_updates_and_keeps_content_sections() {
		$templates   = new AIPS_Templates();
		$template_id = $templates->save( array(
			'name'             => 'Content sections test',
			'prompt_template'  => 'Write about {{topic}}',
			'post_status'      => 'draft',
			'content_sections' => array( 'faq' => 1, 'toc' => 1 ),
		) );
		$this->assertNotFalse( $template_id );
		$this->template_ids[] = (int) $template_id;

		$repository = new AIPS_Template_Repository();
		$saved      = AIPS_Content_Sections::normalize( $repository->get_by_id( $template_id )->content_sections );
		$this->assertTrue( $saved['faq'] );
		$this->assertTrue( $saved['toc'] );
		$this->assertFalse( $saved['faq_schema'] );

		// An update without content_sections keeps them.
		$templates->save( array(
			'id'              => $template_id,
			'name'            => 'Content sections test (renamed)',
			'prompt_template' => 'Write about {{topic}}',
			'post_status'     => 'draft',
		) );
		$this->assertTrue( AIPS_Content_Sections::normalize( $repository->get_by_id( $template_id )->content_sections )['faq'] );

		// An update with them replaces them.
		$templates->save( array(
			'id'               => $template_id,
			'name'             => 'Content sections test',
			'prompt_template'  => 'Write about {{topic}}',
			'post_status'      => 'draft',
			'content_sections' => array( 'pros_cons' => 1 ),
		) );
		$updated = AIPS_Content_Sections::normalize( $repository->get_by_id( $template_id )->content_sections );
		$this->assertFalse( $updated['faq'] );
		$this->assertTrue( $updated['pros_cons'] );
	}

	public function test_template_without_settings_reads_as_all_off() {
		$templates   = new AIPS_Templates();
		$template_id = $templates->save( array(
			'name'            => 'No sections',
			'prompt_template' => 'Write about {{topic}}',
			'post_status'     => 'draft',
		) );
		$this->template_ids[] = (int) $template_id;

		$row     = ( new AIPS_Template_Repository() )->get_by_id( $template_id );
		$context = new AIPS_Template_Context( $row, null, 'Desks' );

		$this->assertFalse( AIPS_Content_Sections::any_enabled( $context->get_content_sections() ) );
	}

	public function test_template_entry_and_context_carry_settings() {
		$row = (object) array(
			'name'             => 'Entry',
			'prompt_template'  => 'Write',
			'post_status'      => 'draft',
			'content_sections' => AIPS_Content_Sections::to_json( array( 'who_should_buy' => 1 ) ),
		);

		$entry   = AIPS_Template_Entry::from_template_and_overrides( 7, $row, 1 );
		$context = new AIPS_Template_Context( $entry, null, 'Desks' );

		$this->assertTrue( $context->get_content_sections()['who_should_buy'] );
	}

	public function test_migration_adds_content_sections_column() {
		global $wpdb;
		$table = $wpdb->prefix . 'aips_templates';

		$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `content_sections`" );
		$this->assertNull( $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'content_sections'" ) );

		$method = new ReflectionMethod( AIPS_DB_Migrations::class, 'migrate_to_3_12_0' );
		$method->setAccessible( true );
		$this->assertTrue( $method->invoke( new AIPS_DB_Migrations() ) );
		$this->assertSame( 'content_sections', $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'content_sections'" ) );

		// Idempotent.
		$this->assertTrue( $method->invoke( new AIPS_DB_Migrations() ) );
	}

	public function test_default_prompt_sections_are_seeded() {
		$sections = ( new AIPS_Prompt_Section_Repository() )->get_by_keys( array( 'faq', 'pros_cons', 'who_should_buy' ) );

		$this->assertArrayHasKey( 'faq', $sections );
		$this->assertArrayHasKey( 'pros_cons', $sections );
		$this->assertArrayHasKey( 'who_should_buy', $sections );
	}
}

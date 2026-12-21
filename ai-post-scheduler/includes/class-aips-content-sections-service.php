<?php
/**
 * Content Sections Service
 *
 * Applies a template's content sections to generated HTML after the content
 * stage (issue #2548):
 *   - FAQ: the "Frequently Asked Questions" section becomes an accordion of
 *     native <details>/<summary> items, which are keyboard and screen-reader
 *     accessible without JavaScript. AIPS_Schema_Jsonld_Service reads the
 *     accordion back from the saved post to print FAQPage JSON-LD, so edits
 *     made in the editor stay in the markup.
 *   - Pros and cons: the two lists are wrapped in a two-column block.
 *   - Who should buy: the section body is wrapped in a callout.
 *   - Table of contents: built from the post's H2/H3 headings with jump
 *     links, inserted before the first heading.
 *   - Formatting rules: paragraphs and the words between subheadings are
 *     counted and reported; content is never rewritten for them.
 *
 * The content is parsed with DOMDocument only to find things. Each section
 * is rebuilt from its own slice (its H2 up to the next top-level H1/H2) and
 * spliced back, and the table of contents and heading ids are written into
 * the original string, so markup outside the sections keeps its exact bytes
 * (block comments, entities, self-closing tags, embeds). A section heading
 * must be a top-level H2. When heading tags in the string cannot be matched
 * to the parsed headings, or the DOM extension is missing, content is
 * returned unchanged.
 *
 * @package AI_Post_Scheduler
 * @since 3.12.0
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Class AIPS_Content_Sections_Service
 */
class AIPS_Content_Sections_Service {

	/** Root element id used while the fragment is parsed. */
	const ROOT_ID = 'aips-content-sections-root';

	/** Frontend stylesheet handle. */
	const STYLE_HANDLE = 'aips-content-sections';

	/**
	 * Stand-in tag for paragraphs inside the section wrappers while ads,
	 * monetization blocks and affiliate CTAs are injected. Those injectors
	 * place content after `</p>`, so without it they could land inside an
	 * FAQ answer, the pros/cons columns or the "who should buy" callout.
	 */
	const HOLD_TAG = 'aips-hold-p';

	/**
	 * Wrapper classes whose paragraphs are held during injection.
	 *
	 * @var string[]
	 */
	const SECTION_CLASSES = array('aips-faq', 'aips-pros-cons', 'aips-who-should-buy', 'aips-toc');

	/**
	 * Classes whose headings stay out of the table of contents: the FAQ and
	 * pros/cons headings, and headings inside injected ads, monetization
	 * blocks and the affiliate disclosure.
	 *
	 * @var string[]
	 */
	const TOC_EXCLUDED_CLASSES = array('aips-faq', 'aips-pros-cons', 'aips-ad-slot', 'aips-monetization-block', 'aips-affiliate-disclosure');

	/**
	 * Register the frontend stylesheet for posts that carry sections.
	 *
	 * @return void
	 */
	public function register_frontend() {
		add_action('wp_enqueue_scripts', array($this, 'enqueue_assets'));
	}

	/**
	 * Enqueue the stylesheet on singular views of posts with applied sections.
	 *
	 * @return void
	 */
	public function enqueue_assets() {
		if (!is_singular()) {
			return;
		}

		$post_id = get_queried_object_id();
		if (!$post_id || empty(get_post_meta($post_id, AIPS_Content_Sections::META_APPLIED, true))) {
			return;
		}

		wp_enqueue_style(
			self::STYLE_HANDLE,
			AIPS_PLUGIN_URL . 'assets/css/content-sections.css',
			array(),
			AIPS_VERSION
		);
	}

	/**
	 * Apply content sections to generated HTML.
	 *
	 * The generation pipeline runs this in two passes around ad, block and
	 * affiliate injection: first with `skip_toc` and `hold_paragraphs`
	 * (sections and the formatting check), then, after release_paragraphs(),
	 * with `only_toc`, so the table of contents is built last and injected
	 * content never lands inside it. Previews and regeneration use one pass.
	 *
	 * @param string $html     Generated post content (HTML).
	 * @param mixed  $settings Content section settings.
	 * @param array  $options  {
	 *     @type bool $skip_toc        Leave the table of contents for a later pass.
	 *     @type bool $only_toc        Build only the table of contents.
	 *     @type bool $hold_paragraphs Swap paragraphs inside the section wrappers for HOLD_TAG.
	 * }
	 * @return array{content:string,applied:string[],missing:string[],faq:array,report:array}
	 */
	public function process($html, $settings, array $options = array()) {
		$settings = AIPS_Content_Sections::normalize($settings);
		$only_toc = !empty($options['only_toc']);
		if ($only_toc) {
			$settings = array_merge(AIPS_Content_Sections::defaults(), array('toc' => $settings['toc']));
		} elseif (!empty($options['skip_toc'])) {
			$settings['toc'] = false;
		}

		$result   = array(
			'content' => (string) $html,
			'applied' => array(),
			'missing' => array(),
			'faq'     => array(),
			'report'  => array(),
		);

		if ('' === trim((string) $html) || !AIPS_Content_Sections::any_enabled($settings)) {
			return $result;
		}

		$parsed = $this->parse($html);
		if (null === $parsed) {
			$result['report']['dom_unavailable'] = true;
			return $result;
		}

		list($doc, $root) = $parsed;

		// The formatting check only reads the original content.
		if ($settings['short_paragraphs'] || $settings['subheadings']) {
			$result['report'] = $this->check_formatting($root, $settings);
		}

		// Sections: each is rebuilt from its own slice of the content (its H2
		// up to the next top-level H1/H2) and spliced back, so markup outside
		// the sections keeps its exact bytes (block comments, entities,
		// self-closing tags, embeds).
		$content = (string) $html;
		$ranges  = array();
		$keys    = array_values(array_filter(array('pros_cons', 'who_should_buy', 'faq'), function ($key) use ($settings) {
			return !empty($settings[ $key ]);
		}));

		if (!empty($keys)) {
			$ranges = $this->find_section_ranges($content, $doc, $root, $keys);
		}

		$applied = array();
		krsort($ranges); // Splice from the end so earlier offsets stay valid.
		foreach ($ranges as $range) {
			$outcome = $this->rebuild_section($content, $range, !empty($options['hold_paragraphs']));
			if (null === $outcome) {
				continue;
			}
			$content                   = $outcome['content'];
			$applied[ $range['key'] ] = true;
			if ('faq' === $range['key']) {
				$result['faq'] = $outcome['faq'];
			}
		}

		foreach ($keys as $key) {
			if (isset($applied[ $key ])) {
				$result['applied'][] = $key;
			} else {
				$result['missing'][] = $key;
			}
		}

		if ($settings['toc']) {
			$with_toc = $this->apply_toc_to_string($content);
			if (null !== $with_toc) {
				$content             = $with_toc;
				$result['applied'][] = 'toc';
			} else {
				$result['missing'][] = 'toc';
			}
		}

		$result['content'] = $content;

		return $result;
	}

	/**
	 * Locate each enabled section in the content string.
	 *
	 * The section heading must be a top-level H2. Its slice runs from the
	 * heading's opening tag to the next top-level H1/H2 (or the end). Offsets
	 * come from the opening tags in the string, matched one-to-one with the
	 * parsed H1/H2 elements; when the two lists disagree (for example a
	 * heading tag inside a comment or an attribute), nothing is touched.
	 *
	 * @param string      $content Content.
	 * @param DOMDocument $doc     Parsed content.
	 * @param DOMElement  $root    Root element.
	 * @param string[]    $keys    Enabled section keys.
	 * @return array<int,array{key:string,start:int,end:int}> Keyed by start offset.
	 */
	private function find_section_ranges($content, DOMDocument $doc, DOMElement $root, array $keys) {
		$xpath = new DOMXPath($doc);
		$nodes = array();
		foreach ($xpath->query('.//h1 | .//h2', $root) as $node) {
			$nodes[] = $node;
		}

		$tags = $this->opening_tag_offsets($content, array('h1', 'h2'));
		if (count($tags) !== count($nodes)) {
			return array();
		}
		foreach ($nodes as $index => $node) {
			if (strtolower($node->nodeName) !== $tags[ $index ]['name']) {
				return array();
			}
		}

		$ranges = array();
		foreach ($keys as $key) {
			foreach ($nodes as $index => $node) {
				if ('h2' !== strtolower($node->nodeName) || !$node->parentNode->isSameNode($root) || !$this->heading_matches($node, $key)) {
					continue;
				}

				$end = strlen($content);
				for ($next = $index + 1; $next < count($nodes); $next++) {
					if ($nodes[ $next ]->parentNode->isSameNode($root)) {
						$end = $tags[ $next ]['offset'];
						break;
					}
				}

				$ranges[ $tags[ $index ]['offset'] ] = array(
					'key'   => $key,
					'start' => $tags[ $index ]['offset'],
					'end'   => $end,
				);
				break;
			}
		}

		return $ranges;
	}

	/**
	 * Rebuild one section slice and splice it back into the content.
	 *
	 * @param string $content         Content.
	 * @param array  $range           Range from find_section_ranges().
	 * @param bool   $hold_paragraphs Whether to hold the section's paragraphs.
	 * @return array{content:string,faq:array}|null Null when the section could not be built.
	 */
	private function rebuild_section($content, array $range, $hold_paragraphs) {
		$slice  = substr($content, $range['start'], $range['end'] - $range['start']);
		$parsed = $this->parse($slice);
		if (null === $parsed) {
			return null;
		}

		list($doc, $root) = $parsed;
		$faq = array();

		switch ($range['key']) {
			case 'faq':
				$faq = $this->apply_faq($doc, $root);
				$ok  = !empty($faq);
				break;
			case 'pros_cons':
				$ok = $this->apply_pros_cons($doc, $root);
				break;
			case 'who_should_buy':
				$ok = $this->apply_who_should_buy($doc, $root);
				break;
			default:
				$ok = false;
		}

		if (!$ok) {
			return null;
		}

		if ($hold_paragraphs) {
			$this->hold_section_paragraphs($doc, $root);
		}

		return array(
			'content' => substr($content, 0, $range['start']) . $this->inner_html($doc, $root) . substr($content, $range['end']),
			'faq'     => $faq,
		);
	}

	/**
	 * Byte offsets of the opening tags of the given elements, in order.
	 *
	 * @param string   $content Content.
	 * @param string[] $names   Lower-case tag names.
	 * @return array<int,array{name:string,offset:int,tag:string}>
	 */
	private function opening_tag_offsets($content, array $names) {
		$pattern = '/<(' . implode('|', array_map('preg_quote', $names)) . ')(?=[\s>\/])[^>]*>/i';
		if (!preg_match_all($pattern, (string) $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
			return array();
		}

		$tags = array();
		foreach ($matches as $match) {
			$tags[] = array(
				'name'   => strtolower($match[1][0]),
				'offset' => (int) $match[0][1],
				'tag'    => $match[0][0],
			);
		}

		return $tags;
	}

	/**
	 * Restore the paragraphs held by process( ..., array( 'hold_paragraphs' => true ) ).
	 *
	 * @param string $html Content.
	 * @return string
	 */
	public static function release_paragraphs($html) {
		if (false === stripos((string) $html, self::HOLD_TAG)) {
			return (string) $html;
		}

		return str_ireplace(
			array('<' . self::HOLD_TAG, '</' . self::HOLD_TAG . '>'),
			array('<p', '</p>'),
			(string) $html
		);
	}

	/**
	 * Swap paragraphs inside the section wrappers for HOLD_TAG.
	 *
	 * @param DOMDocument $doc  Document.
	 * @param DOMElement  $root Root element.
	 * @return bool Whether anything was swapped.
	 */
	private function hold_section_paragraphs(DOMDocument $doc, DOMElement $root) {
		$paragraphs = array();
		foreach ($root->getElementsByTagName('p') as $paragraph) {
			foreach (self::SECTION_CLASSES as $class) {
				if ($this->inside_class($paragraph, $root, $class)) {
					$paragraphs[] = $paragraph;
					break;
				}
			}
		}

		foreach ($paragraphs as $paragraph) {
			$held = $doc->createElement(self::HOLD_TAG);
			foreach ($paragraph->attributes as $attribute) {
				$held->setAttribute($attribute->nodeName, $attribute->nodeValue);
			}
			while ($paragraph->firstChild) {
				$held->appendChild($paragraph->firstChild);
			}
			$paragraph->parentNode->replaceChild($held, $paragraph);
		}

		return !empty($paragraphs);
	}

	/**
	 * Store what was applied on the created post: the list of sections (for
	 * the frontend stylesheet) and whether FAQPage JSON-LD may be printed.
	 *
	 * @param int   $post_id  Post ID.
	 * @param array $result   Result of process().
	 * @param mixed $settings Content section settings.
	 * @return void
	 */
	public function save_post_meta($post_id, array $result, $settings) {
		$post_id  = absint($post_id);
		$settings = AIPS_Content_Sections::normalize($settings);
		if (!$post_id) {
			return;
		}

		$applied = isset($result['applied']) ? array_values(array_unique(array_map('sanitize_key', (array) $result['applied']))) : array();
		if (!empty($applied)) {
			update_post_meta($post_id, AIPS_Content_Sections::META_APPLIED, $applied);
		}

		if (in_array('faq', $applied, true) && $settings['faq_schema']) {
			update_post_meta($post_id, AIPS_Content_Sections::META_FAQ_SCHEMA, 1);
		}
	}

	/**
	 * Read FAQ pairs back from accordion markup (the saved post content).
	 *
	 * @param string $html Post content.
	 * @return array<int,array{question:string,answer:string}>
	 */
	public function extract_faq_from_markup($html) {
		if (false === strpos((string) $html, 'aips-faq')) {
			return array();
		}

		$parsed = $this->parse($html);
		if (null === $parsed) {
			return array();
		}

		list($doc, $root) = $parsed;
		$xpath = new DOMXPath($doc);
		$items = $xpath->query('.//details[contains(concat(" ", normalize-space(@class), " "), " aips-faq__item ")]', $root);
		$pairs = array();

		foreach ($items as $item) {
			$question = '';
			$answer   = '';
			foreach ($item->childNodes as $child) {
				if (!($child instanceof DOMElement)) {
					continue;
				}
				if ('summary' === strtolower($child->nodeName)) {
					$question = $this->clean_text($child->textContent);
				} elseif ($this->has_class($child, 'aips-faq__answer')) {
					$parts = array();
					foreach ($child->childNodes as $answer_node) {
						$parts[] = $answer_node->textContent;
					}
					$answer = $this->clean_text(implode(' ', $parts));
				}
			}
			if ('' !== $question && '' !== $answer) {
				$pairs[] = array(
					'question' => $question,
					'answer'   => $answer,
				);
			}
		}

		return $pairs;
	}

	// -------------------------------------------------------------------------
	// Sections
	// -------------------------------------------------------------------------

	/**
	 * Turn the FAQ section into an accordion and return its pairs.
	 *
	 * @param DOMDocument $doc  Document.
	 * @param DOMElement  $root Root element.
	 * @return array<int,array{question:string,answer:string}>
	 */
	private function apply_faq(DOMDocument $doc, DOMElement $root) {
		if ($this->has_descendant_class($doc, $root, 'aips-faq')) {
			return array();
		}

		$heading = $this->find_section_heading($doc, $root, 'faq');
		if (null === $heading) {
			return array();
		}

		$body  = $this->section_body($heading);
		$items = array();
		$index = -1;

		foreach ($body as $node) {
			if ($node instanceof DOMElement && in_array(strtolower($node->nodeName), array('h3', 'h4'), true)) {
				$items[] = array(
					'heading' => $node,
					'answer'  => array(),
				);
				$index++;
				continue;
			}
			if ($index >= 0) {
				$items[ $index ]['answer'][] = $node;
			}
		}

		$pairs     = array();
		$container = $doc->createElement('div');
		$container->setAttribute('class', 'aips-faq');

		foreach ($items as $item) {
			$question = $this->clean_text($item['heading']->textContent);
			$answer   = '';
			foreach ($item['answer'] as $node) {
				$answer .= ' ' . $node->textContent;
			}
			$answer = $this->clean_text($answer);

			if ('' === $question || '' === $answer) {
				continue;
			}

			$details = $doc->createElement('details');
			$details->setAttribute('class', 'aips-faq__item');

			$summary = $doc->createElement('summary');
			$summary->setAttribute('class', 'aips-faq__question');

			$question_heading = $doc->createElement(strtolower($item['heading']->nodeName));
			$question_heading->setAttribute('class', 'aips-faq__question-text');
			while ($item['heading']->firstChild) {
				$question_heading->appendChild($item['heading']->firstChild);
			}
			$summary->appendChild($question_heading);
			$details->appendChild($summary);

			$answer_wrap = $doc->createElement('div');
			$answer_wrap->setAttribute('class', 'aips-faq__answer');
			foreach ($item['answer'] as $node) {
				$answer_wrap->appendChild($node);
			}
			$details->appendChild($answer_wrap);
			$container->appendChild($details);

			$pairs[] = array(
				'question' => $question,
				'answer'   => $answer,
			);
		}

		if (empty($pairs)) {
			return array();
		}

		// The accordion takes the place of the first question, so any text
		// between the FAQ heading and the first question stays above it.
		$first_question = $items[0]['heading'];
		$first_question->parentNode->insertBefore($container, $first_question);

		// Remove the original question headings (answers were moved).
		foreach ($items as $item) {
			if ($item['heading']->parentNode) {
				$item['heading']->parentNode->removeChild($item['heading']);
			}
		}
		// Drop whitespace-only text left between the moved nodes.
		foreach ($body as $node) {
			if ($node instanceof DOMText && $node->parentNode && '' === trim($node->nodeValue)) {
				$node->parentNode->removeChild($node);
			}
		}

		return $pairs;
	}

	/**
	 * Wrap the Pros and Cons lists in a two-column block.
	 *
	 * @param DOMDocument $doc  Document.
	 * @param DOMElement  $root Root element.
	 * @return bool
	 */
	private function apply_pros_cons(DOMDocument $doc, DOMElement $root) {
		if ($this->has_descendant_class($doc, $root, 'aips-pros-cons')) {
			return false;
		}

		$heading = $this->find_section_heading($doc, $root, 'pros_cons');
		if (null === $heading) {
			return false;
		}

		$body   = $this->section_body($heading);
		$groups = array(
			'pros' => null,
			'cons' => null,
		);
		$current = null;

		foreach ($body as $node) {
			if ($node instanceof DOMElement && $this->is_heading($node)) {
				$current = null;
				foreach (array('pros', 'cons') as $key) {
					if (null === $groups[ $key ] && $this->heading_matches($node, $key)) {
						$groups[ $key ] = array($node);
						$current        = $key;
						break;
					}
				}
				continue;
			}
			if (null === $current) {
				continue;
			}
			// Each column takes its heading and the lists right after it;
			// anything else (a summary paragraph) ends the column and stays
			// where it is.
			if ($node instanceof DOMText && '' === trim($node->nodeValue)) {
				$groups[ $current ][] = $node;
				continue;
			}
			if ($node instanceof DOMElement && in_array(strtolower($node->nodeName), array('ul', 'ol'), true)) {
				$groups[ $current ][] = $node;
				continue;
			}
			$current = null;
		}

		if (!$this->group_has_list($groups['pros']) || !$this->group_has_list($groups['cons'])) {
			return false;
		}

		// The block takes the place of whichever column heading comes first.
		$first = $groups['pros'][0];
		foreach ($body as $node) {
			if ($node->isSameNode($groups['pros'][0]) || $node->isSameNode($groups['cons'][0])) {
				$first = $node;
				break;
			}
		}
		$placeholder = $doc->createComment('aips-pros-cons');
		$first->parentNode->insertBefore($placeholder, $first);

		$wrapper = $doc->createElement('div');
		$wrapper->setAttribute('class', 'aips-pros-cons');

		foreach (array('pros', 'cons') as $key) {
			$column = $doc->createElement('div');
			$column->setAttribute('class', 'aips-pros-cons__column aips-pros-cons__' . $key);
			foreach ($groups[ $key ] as $node) {
				$column->appendChild($node);
			}
			$wrapper->appendChild($column);
		}

		$placeholder->parentNode->replaceChild($wrapper, $placeholder);

		return true;
	}

	/**
	 * Whether a pros/cons group holds a list after its heading.
	 *
	 * @param DOMNode[]|null $group Heading followed by its nodes.
	 * @return bool
	 */
	private function group_has_list($group) {
		if (empty($group)) {
			return false;
		}
		foreach ($group as $node) {
			if ($node instanceof DOMElement && in_array(strtolower($node->nodeName), array('ul', 'ol'), true)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Wrap the "Who Should Buy" section body in a callout.
	 *
	 * @param DOMDocument $doc  Document.
	 * @param DOMElement  $root Root element.
	 * @return bool
	 */
	private function apply_who_should_buy(DOMDocument $doc, DOMElement $root) {
		if ($this->has_descendant_class($doc, $root, 'aips-who-should-buy')) {
			return false;
		}

		$heading = $this->find_section_heading($doc, $root, 'who_should_buy');
		if (null === $heading) {
			return false;
		}

		$body = $this->section_body($heading);
		$has_content = false;
		foreach ($body as $node) {
			if ($node instanceof DOMElement || '' !== trim($node->textContent)) {
				$has_content = true;
				break;
			}
		}
		if (!$has_content) {
			return false;
		}

		$wrapper = $doc->createElement('div');
		$wrapper->setAttribute('class', 'aips-who-should-buy');
		foreach ($body as $node) {
			$wrapper->appendChild($node);
		}

		$this->insert_after($heading, $wrapper);

		return true;
	}

	/**
	 * Build a table of contents from H2/H3 headings and insert it before the
	 * first of them. Headings without an id get one.
	 *
	 * The content is parsed only to read the headings; the ids and the
	 * table of contents are written into the original string, so nothing
	 * else in the post is re-serialised.
	 *
	 * @param string $content Content.
	 * @return string|null New content, or null when no table of contents was added.
	 */
	private function apply_toc_to_string($content) {
		$parsed = $this->parse($content);
		if (null === $parsed) {
			return null;
		}

		list($doc, $root) = $parsed;
		if ($this->has_descendant_class($doc, $root, 'aips-toc')) {
			return null;
		}

		$xpath = new DOMXPath($doc);
		$nodes = array();
		foreach ($xpath->query('.//h2 | .//h3', $root) as $node) {
			$nodes[] = $node;
		}

		$tags = $this->opening_tag_offsets($content, array('h2', 'h3'));
		if (count($tags) !== count($nodes)) {
			return null;
		}

		$headings = array();
		foreach ($nodes as $index => $node) {
			if (strtolower($node->nodeName) !== $tags[ $index ]['name']) {
				return null;
			}

			// FAQ questions and Pros/Cons column headings would only crowd the
			// list, and injected ads or blocks are not part of the article.
			$excluded = false;
			foreach (self::TOC_EXCLUDED_CLASSES as $class) {
				if ($this->inside_class($node, $root, $class)) {
					$excluded = true;
					break;
				}
			}
			if ($excluded) {
				continue;
			}

			$text = $this->clean_text($node->textContent);
			if ('' === $text) {
				continue;
			}

			$headings[] = array(
				'tag'   => $tags[ $index ],
				'id'    => $node->getAttribute('id'),
				'level' => 'h2' === strtolower($node->nodeName) ? 2 : 3,
				'text'  => $text,
			);
		}

		/**
		 * Filter the fewest headings a post needs for a table of contents.
		 *
		 * @since 3.12.0
		 *
		 * @param int $min Default 3.
		 */
		$min = max(1, (int) apply_filters('aips_toc_min_headings', 3));
		if (count($headings) < $min) {
			return null;
		}

		$used = array();
		foreach ($xpath->query('.//*[@id]', $root) as $with_id) {
			$used[ $with_id->getAttribute('id') ] = true;
		}

		$nav_doc = new DOMDocument('1.0', 'UTF-8');
		$nav     = $nav_doc->createElement('nav');
		$nav->setAttribute('class', 'aips-toc');
		$nav->setAttribute('aria-label', __('Table of contents', 'ai-post-scheduler'));
		$nav_doc->appendChild($nav);

		// A div, not a paragraph: ad and block injection counts paragraphs.
		$title = $nav_doc->createElement('div');
		$title->setAttribute('class', 'aips-toc__title');
		$title->appendChild($nav_doc->createTextNode(__('Contents', 'ai-post-scheduler')));
		$nav->appendChild($title);

		$list = $nav_doc->createElement('ol');
		$list->setAttribute('class', 'aips-toc__list');
		$nav->appendChild($list);

		$edits        = array();
		$last_h2_item = null;

		foreach ($headings as $heading) {
			$id = $heading['id'];
			if ('' === $id) {
				$id      = $this->unique_id($heading['text'], $used);
				$tag     = $heading['tag']['tag'];
				$name    = substr($tag, 0, 3); // "<h2" / "<h3" in the original case.
				$edits[] = array(
					'offset' => $heading['tag']['offset'],
					'length' => strlen($tag),
					'text'   => $name . ' id="' . esc_attr($id) . '"' . substr($tag, 3),
				);
			}

			$item = $nav_doc->createElement('li');
			$link = $nav_doc->createElement('a');
			$link->setAttribute('href', '#' . $id);
			$link->appendChild($nav_doc->createTextNode($heading['text']));
			$item->appendChild($link);

			if (3 === $heading['level'] && null !== $last_h2_item) {
				$sublist = null;
				foreach ($last_h2_item->childNodes as $child) {
					if ($child instanceof DOMElement && 'ol' === strtolower($child->nodeName)) {
						$sublist = $child;
						break;
					}
				}
				if (null === $sublist) {
					$sublist = $nav_doc->createElement('ol');
					$last_h2_item->appendChild($sublist);
				}
				$sublist->appendChild($item);
				continue;
			}

			$list->appendChild($item);
			if (2 === $heading['level']) {
				$last_h2_item = $item;
			}
		}

		$edits[] = array(
			'offset' => $headings[0]['tag']['offset'],
			'length' => 0,
			'text'   => $nav_doc->saveHTML($nav),
			'first'  => true,
		);

		// Apply from the end. At the first heading's offset the table of
		// contents goes in front of that heading's (possibly rewritten) tag.
		usort($edits, function ($a, $b) {
			if ($a['offset'] === $b['offset']) {
				return empty($a['first']) ? -1 : 1;
			}
			return $b['offset'] - $a['offset'];
		});

		foreach ($edits as $edit) {
			$content = substr($content, 0, $edit['offset']) . $edit['text'] . substr($content, $edit['offset'] + $edit['length']);
		}

		return $content;
	}

	/**
	 * Count sentences per paragraph and words between subheadings.
	 *
	 * @param DOMElement $root     Root element.
	 * @param array      $settings Normalised settings.
	 * @return array
	 */
	private function check_formatting(DOMElement $root, array $settings) {
		$report = array();

		if ($settings['short_paragraphs']) {
			$limit   = (int) $settings['max_sentences'];
			$over    = 0;
			$longest = 0;
			foreach ($root->getElementsByTagName('p') as $paragraph) {
				if ($this->inside_class($paragraph, $root, 'aips-toc')) {
					continue;
				}
				$count   = $this->count_sentences($paragraph->textContent);
				$longest = max($longest, $count);
				if ($count > $limit) {
					$over++;
				}
			}
			$report['max_sentences']          = $limit;
			$report['long_paragraphs']        = $over;
			$report['longest_paragraph']      = $longest;
		}

		if ($settings['subheadings']) {
			$limit   = (int) $settings['subheading_words'];
			$runs    = array();
			$current = 0;
			$this->walk_word_runs($root, $runs, $current);
			$runs[] = $current;

			$over = 0;
			foreach ($runs as $run) {
				if ($run > $limit) {
					$over++;
				}
			}
			$report['subheading_words']       = $limit;
			$report['long_stretches']         = $over;
			$report['longest_stretch_words']  = empty($runs) ? 0 : max($runs);
		}

		return $report;
	}

	/**
	 * Walk the tree in document order, adding paragraph and list-item words
	 * to the current run and starting a new run at every heading.
	 *
	 * @param DOMNode $node    Node.
	 * @param array   $runs    Completed runs (by reference).
	 * @param int     $current Current run (by reference).
	 * @return void
	 */
	private function walk_word_runs(DOMNode $node, array &$runs, &$current) {
		foreach ($node->childNodes as $child) {
			if (!($child instanceof DOMElement)) {
				continue;
			}
			$name = strtolower($child->nodeName);
			if ($this->is_heading($child)) {
				$runs[]  = $current;
				$current = 0;
				continue;
			}
			if ('nav' === $name) {
				continue;
			}
			if (in_array($name, array('p', 'li', 'blockquote', 'pre'), true)) {
				$current += $this->count_words($child->textContent);
				continue;
			}
			$this->walk_word_runs($child, $runs, $current);
		}
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Parse an HTML fragment into a document with a wrapping root element.
	 *
	 * @param string $html HTML fragment.
	 * @return array{0:DOMDocument,1:DOMElement}|null
	 */
	private function parse($html) {
		if (!class_exists('DOMDocument')) {
			return null;
		}

		$doc      = new DOMDocument('1.0', 'UTF-8');
		$previous = libxml_use_internal_errors(true);
		$loaded   = $doc->loadHTML(
			'<?xml encoding="utf-8" ?><div id="' . self::ROOT_ID . '">' . $html . '</div>',
			LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
		);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);

		if (!$loaded) {
			return null;
		}

		$xpath = new DOMXPath($doc);
		$found = $xpath->query('//div[@id="' . self::ROOT_ID . '"]');
		if (!$found || 0 === $found->length) {
			return null;
		}

		return array($doc, $found->item(0));
	}

	/**
	 * Serialise the children of the root element.
	 *
	 * @param DOMDocument $doc  Document.
	 * @param DOMElement  $root Root element.
	 * @return string
	 */
	private function inner_html(DOMDocument $doc, DOMElement $root) {
		$html = '';
		foreach ($root->childNodes as $child) {
			$html .= $doc->saveHTML($child);
		}
		return $html;
	}

	/**
	 * Find the H2 that opens a section.
	 *
	 * @param DOMDocument $doc  Document.
	 * @param DOMElement  $root Root element.
	 * @param string      $key  Section key.
	 * @return DOMElement|null
	 */
	private function find_section_heading(DOMDocument $doc, DOMElement $root, $key) {
		$xpath = new DOMXPath($doc);
		foreach ($xpath->query('.//h2', $root) as $heading) {
			if ($this->heading_matches($heading, $key)) {
				return $heading;
			}
		}
		return null;
	}

	/**
	 * The siblings after a heading, up to the next heading of the same or a
	 * higher level.
	 *
	 * @param DOMElement $heading Heading.
	 * @return DOMNode[]
	 */
	private function section_body(DOMElement $heading) {
		$level = (int) substr(strtolower($heading->nodeName), 1);
		$nodes = array();

		for ($node = $heading->nextSibling; null !== $node; $node = $node->nextSibling) {
			if ($node instanceof DOMElement && $this->is_heading($node) && (int) substr(strtolower($node->nodeName), 1) <= $level) {
				break;
			}
			$nodes[] = $node;
		}

		return $nodes;
	}

	/**
	 * Whether a heading's text names a section.
	 *
	 * Exact match, or the name followed by more words (for example
	 * "Frequently Asked Questions About Standing Desks", "Pros:").
	 *
	 * @param DOMElement $heading Heading.
	 * @param string     $key     Section key.
	 * @return bool
	 */
	private function heading_matches(DOMElement $heading, $key) {
		$headings = AIPS_Content_Sections::headings();
		if (empty($headings[ $key ])) {
			return false;
		}

		$text = $this->normalize_heading($heading->textContent);
		if ('' === $text) {
			return false;
		}

		foreach ($headings[ $key ] as $candidate) {
			$candidate = $this->normalize_heading($candidate);
			if ('' === $candidate) {
				continue;
			}
			if ($text === $candidate || 0 === strpos($text, $candidate . ' ')) {
				// "Pros" must not match the "Pros and Cons" heading itself.
				if (in_array($key, array('pros', 'cons'), true) && $this->heading_matches_key_exact($text, 'pros_cons')) {
					return false;
				}
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string $normalized Normalised heading text.
	 * @param string $key        Section key.
	 * @return bool
	 */
	private function heading_matches_key_exact($normalized, $key) {
		$headings = AIPS_Content_Sections::headings();
		foreach ((array) $headings[ $key ] as $candidate) {
			$candidate = $this->normalize_heading($candidate);
			if ('' !== $candidate && ($normalized === $candidate || 0 === strpos($normalized, $candidate . ' '))) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Lower-case heading text with numbering, punctuation and symbols removed.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function normalize_heading($text) {
		$text = html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8');
		$text = str_replace('&', ' and ', $text);
		$text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
		$text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);
		$text = preg_replace('/^\s*\d+\s+/u', '', (string) $text);
		return trim((string) preg_replace('/\s+/u', ' ', (string) $text));
	}

	/**
	 * @param DOMElement $node Node.
	 * @return bool
	 */
	private function is_heading(DOMElement $node) {
		return (bool) preg_match('/^h[1-6]$/i', $node->nodeName);
	}

	/**
	 * @param DOMElement $node  Node.
	 * @param string     $class Class name.
	 * @return bool
	 */
	private function has_class(DOMElement $node, $class) {
		return in_array($class, preg_split('/\s+/', trim($node->getAttribute('class'))), true);
	}

	/**
	 * Whether a node sits inside an element with a class (below the root).
	 *
	 * @param DOMNode    $node  Node.
	 * @param DOMElement $root  Root element.
	 * @param string     $class Class name.
	 * @return bool
	 */
	private function inside_class(DOMNode $node, DOMElement $root, $class) {
		for ($parent = $node->parentNode; null !== $parent && !$parent->isSameNode($root); $parent = $parent->parentNode) {
			if ($parent instanceof DOMElement && $this->has_class($parent, $class)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param DOMDocument $doc   Document.
	 * @param DOMElement  $root  Root element.
	 * @param string      $class Class name.
	 * @return bool
	 */
	private function has_descendant_class(DOMDocument $doc, DOMElement $root, $class) {
		$xpath = new DOMXPath($doc);
		$found = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]', $root);
		return $found && $found->length > 0;
	}

	/**
	 * @param DOMNode $reference Node to insert after.
	 * @param DOMNode $node      Node to insert.
	 * @return void
	 */
	private function insert_after(DOMNode $reference, DOMNode $node) {
		if ($reference->nextSibling) {
			$reference->parentNode->insertBefore($node, $reference->nextSibling);
		} else {
			$reference->parentNode->appendChild($node);
		}
	}

	/**
	 * A heading id that is not yet used in the document.
	 *
	 * @param string $text Heading text.
	 * @param array  $used Used ids (by reference).
	 * @return string
	 */
	private function unique_id($text, array &$used) {
		$base = sanitize_title($text);
		if ('' === $base) {
			$base = 'section';
		}

		$id     = $base;
		$suffix = 2;
		while (isset($used[ $id ])) {
			$id = $base . '-' . $suffix;
			$suffix++;
		}
		$used[ $id ] = true;

		return $id;
	}

	/**
	 * @param string $text Text.
	 * @return string
	 */
	private function clean_text($text) {
		return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8')));
	}

	/**
	 * Approximate sentence count: runs of text ending in . ! or ?.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private function count_sentences($text) {
		$text = $this->clean_text($text);
		if ('' === $text) {
			return 0;
		}

		$parts = preg_split('/(?<=[.!?])["\'”’)\]]*\s+(?=\S)/u', $text);
		return is_array($parts) ? count(array_filter($parts, 'strlen')) : 1;
	}

	/**
	 * @param string $text Text.
	 * @return int
	 */
	private function count_words($text) {
		$text = $this->clean_text($text);
		if ('' === $text) {
			return 0;
		}
		$words = preg_split('/\s+/u', $text);
		return is_array($words) ? count($words) : 0;
	}
}

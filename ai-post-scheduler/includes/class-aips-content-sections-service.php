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
 * Content is only re-serialised when a section changed it. When the DOM
 * extension is missing, content is returned unchanged.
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
	 * @param string $html     Generated post content (HTML).
	 * @param mixed  $settings Content section settings.
	 * @return array{content:string,applied:string[],missing:string[],faq:array,report:array}
	 */
	public function process($html, $settings) {
		$settings = AIPS_Content_Sections::normalize($settings);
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
		$changed = false;

		if ($settings['pros_cons']) {
			if ($this->apply_pros_cons($doc, $root)) {
				$result['applied'][] = 'pros_cons';
				$changed             = true;
			} else {
				$result['missing'][] = 'pros_cons';
			}
		}

		if ($settings['who_should_buy']) {
			if ($this->apply_who_should_buy($doc, $root)) {
				$result['applied'][] = 'who_should_buy';
				$changed             = true;
			} else {
				$result['missing'][] = 'who_should_buy';
			}
		}

		if ($settings['faq']) {
			$faq = $this->apply_faq($doc, $root);
			if (!empty($faq)) {
				$result['faq']       = $faq;
				$result['applied'][] = 'faq';
				$changed             = true;
			} else {
				$result['missing'][] = 'faq';
			}
		}

		if ($settings['toc']) {
			if ($this->apply_toc($doc, $root)) {
				$result['applied'][] = 'toc';
				$changed             = true;
			} else {
				$result['missing'][] = 'toc';
			}
		}

		if ($settings['short_paragraphs'] || $settings['subheadings']) {
			$result['report'] = $this->check_formatting($root, $settings);
		}

		if ($changed) {
			$result['content'] = $this->inner_html($doc, $root);
		}

		return $result;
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

		$this->insert_after($heading, $container);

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
			if (null !== $current) {
				$groups[ $current ][] = $node;
			}
		}

		if (empty($groups['pros']) || empty($groups['cons']) || count($groups['pros']) < 2 || count($groups['cons']) < 2) {
			return false;
		}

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

		$this->insert_after($heading, $wrapper);

		return true;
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
	 * Build a table of contents from H2/H3 headings and insert it before
	 * the first of them. Headings without an id get one.
	 *
	 * @param DOMDocument $doc  Document.
	 * @param DOMElement  $root Root element.
	 * @return bool
	 */
	private function apply_toc(DOMDocument $doc, DOMElement $root) {
		if ($this->has_descendant_class($doc, $root, 'aips-toc')) {
			return false;
		}

		$xpath    = new DOMXPath($doc);
		$nodes    = $xpath->query('.//h2 | .//h3', $root);
		$headings = array();

		foreach ($nodes as $node) {
			// FAQ questions and the Pros/Cons column headings would only crowd the list.
			if ($this->inside_class($node, $root, 'aips-faq') || $this->inside_class($node, $root, 'aips-pros-cons')) {
				continue;
			}
			$text = $this->clean_text($node->textContent);
			if ('' === $text) {
				continue;
			}
			$headings[] = array(
				'node'  => $node,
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
			return false;
		}

		$used = array();
		foreach ($xpath->query('.//*[@id]', $root) as $with_id) {
			$used[ $with_id->getAttribute('id') ] = true;
		}

		$nav = $doc->createElement('nav');
		$nav->setAttribute('class', 'aips-toc');
		$nav->setAttribute('aria-label', __('Table of contents', 'ai-post-scheduler'));

		$title = $doc->createElement('p');
		$title->setAttribute('class', 'aips-toc__title');
		$title->appendChild($doc->createTextNode(__('Contents', 'ai-post-scheduler')));
		$nav->appendChild($title);

		$list = $doc->createElement('ol');
		$list->setAttribute('class', 'aips-toc__list');
		$nav->appendChild($list);

		$last_h2_item = null;

		foreach ($headings as $heading) {
			$id = $heading['node']->getAttribute('id');
			if ('' === $id) {
				$id = $this->unique_id($heading['text'], $used);
				$heading['node']->setAttribute('id', $id);
			}

			$item = $doc->createElement('li');
			$link = $doc->createElement('a');
			$link->setAttribute('href', '#' . $id);
			$link->appendChild($doc->createTextNode($heading['text']));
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
					$sublist = $doc->createElement('ol');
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

		$first = $headings[0]['node'];
		$first->parentNode->insertBefore($nav, $first);

		return true;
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

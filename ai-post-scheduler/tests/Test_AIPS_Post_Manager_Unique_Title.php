<?php
/**
 * Tests for the duplicate-title guard in AIPS_Post_Manager::create_post().
 *
 * @package AI_Post_Scheduler
 */

if (!defined('ABSPATH')) {
	exit;
}

class Test_AIPS_Post_Manager_Unique_Title extends WP_UnitTestCase {

	/**
	 * Create content through the post manager and return the saved post.
	 *
	 * @param string $post_type   Post type set on the template.
	 * @param bool   $use_context Whether to pass a generation context instead of the template.
	 * @return WP_Post
	 */
	private function create_generated($post_type, $use_context = false) {
		$template = (object) array(
			'id'          => 1,
			'name'        => 'Unique Title Template',
			'post_status' => 'draft',
			'post_type'   => $post_type,
			'post_author' => 1,
			'post_tags'   => '',
		);

		$data = array(
			'title'   => 'Shared Headline',
			'content' => 'Generated content body.',
			'excerpt' => 'Generated excerpt.',
		);
		if ($use_context) {
			$data['context'] = new AIPS_Template_Context($template);
		} else {
			$data['template'] = $template;
		}

		$post_id = (new AIPS_Post_Manager())->create_post($data);
		$this->assertIsInt($post_id);

		return get_post($post_id);
	}

	/**
	 * @dataProvider provide_types_and_sources
	 *
	 * @param string $post_type   Post type.
	 * @param bool   $use_context Whether a generation context is used.
	 */
	public function test_duplicate_title_of_same_type_gets_suffix($post_type, $use_context) {
		$this->factory->post->create(array('post_type' => $post_type, 'post_title' => 'Shared Headline'));

		$created = $this->create_generated($post_type, $use_context);

		$this->assertSame($post_type, $created->post_type);
		$this->assertSame('Shared Headline (2)', $created->post_title);
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public function provide_types_and_sources() {
		return array(
			'post from template' => array('post', false),
			'page from template' => array('page', false),
			'post from context'  => array('post', true),
			'page from context'  => array('page', true),
		);
	}

	public function test_title_used_only_by_another_type_is_kept() {
		$this->factory->post->create(array('post_type' => 'post', 'post_title' => 'Shared Headline'));

		$this->assertSame('Shared Headline', $this->create_generated('page')->post_title);
	}

	public function test_unregistered_type_is_checked_as_post() {
		$this->factory->post->create(array('post_type' => 'post', 'post_title' => 'Shared Headline'));

		$created = $this->create_generated('aips_missing_type');

		$this->assertSame('post', $created->post_type);
		$this->assertSame('Shared Headline (2)', $created->post_title);
	}

	public function test_duplicate_title_of_registered_custom_post_type_gets_suffix() {
		register_post_type('aips_book', array('public' => true));
		try {
			$this->factory->post->create(array('post_type' => 'aips_book', 'post_title' => 'Shared Headline'));

			$created = $this->create_generated('aips_book', true);

			$this->assertSame('aips_book', $created->post_type);
			$this->assertSame('Shared Headline (2)', $created->post_title);
		} finally {
			unregister_post_type('aips_book');
		}
	}
}

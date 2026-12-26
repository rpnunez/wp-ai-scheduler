<?php
/**
 * Tests for AIPS_Partial_Generation_State_Reconciler
 *
 * Covers the metadata_exists() fast-path short-circuit added in the
 * on_save_post() handler to avoid 3 get_post_meta() calls for posts that
 * have no AIPS generation metadata at all.
 *
 * @package AI_Post_Scheduler
 */

class Test_Partial_Generation_State_Reconciler extends WP_UnitTestCase {

	/** @var AIPS_Partial_Generation_State_Reconciler */
	private $reconciler;

	public function setUp(): void {
		parent::setUp();
		$this->reconciler = new AIPS_Partial_Generation_State_Reconciler();
	}

	public function tearDown(): void {
		parent::tearDown();
	}

	// -----------------------------------------------------------------------
	// Helper
	// -----------------------------------------------------------------------

	/**
	 * Build a minimal WP_Post-like object.
	 *
	 * @param string $post_type
	 * @return object
	 */
	private function make_post($post_type = 'post') {
		$p = new stdClass();
		$p->post_type = $post_type;
		$p->ID = 42;
		return $p;
	}

	// -----------------------------------------------------------------------
	// Early-out guards (unchanged logic, regression checks)
	// -----------------------------------------------------------------------

	/**
	 * on_save_post() must do nothing when $update is false (new post).
	 */
	public function test_skips_when_not_update() {
		$actions_fired = array();
		add_action('aips_partial_generation_state_reconciled', function() use (&$actions_fired) {
			$actions_fired[] = true;
		});

		$this->reconciler->on_save_post(42, $this->make_post(), false);

		$this->assertEmpty($actions_fired, 'Should not fire hook for new posts.');
	}

	/**
	 * The reconciler should listen to the later wp_after_insert_post hook too.
	 */
	public function test_registers_after_insert_post_hook() {
		$this->assertNotFalse(has_action('wp_after_insert_post', array($this->reconciler, 'on_after_insert_post')));
	}

	/**
	 * on_save_post() must do nothing for a page that was not AI-generated.
	 */
	public function test_skips_page_without_generation_meta() {
		$actions_fired = array();
		add_action('aips_partial_generation_state_reconciled', function() use (&$actions_fired) {
			$actions_fired[] = true;
		});

		$page_id = $this->factory->post->create(array('post_type' => 'page'));
		$this->reconciler->on_save_post($page_id, get_post($page_id), true);

		$this->assertEmpty($actions_fired, 'Should not fire hook for a page without generation metadata.');
		$this->assertFalse(metadata_exists('post', $page_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES));
	}

	/**
	 * Editing an incomplete generated post or page must re-evaluate its components.
	 *
	 * @dataProvider provide_generated_post_types
	 *
	 * @param string $post_type Post type.
	 */
	public function test_editing_incomplete_generated_content_updates_status($post_type) {
		global $wpdb;

		$is_custom_type = ('post' !== $post_type && 'page' !== $post_type);
		if ($is_custom_type) {
			register_post_type($post_type, array('public' => true));
		}

		try {
			$post_id = $this->factory->post->create(array(
				'post_type'    => $post_type,
				'post_title'   => 'Reconciled Content',
				'post_name'    => 'reconciled-content',
				'post_excerpt' => 'A short summary of the generated content.',
				'post_content' => '',
			));
			update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
				'post_title'     => true,
				'post_excerpt'   => true,
				'post_content'   => false,
				'featured_image' => true,
				'post_slug'      => true,
			)));
			update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');

			$wpdb->insert($wpdb->prefix . 'aips_history', array(
				'status'          => 'partial',
				'record_kind'     => 'generation',
				'creation_method' => 'manual',
				'post_id'         => $post_id,
				'created_at'      => time(),
				'completed_at'    => time(),
			));
			$history_id = (int) $wpdb->insert_id;

			wp_update_post(array(
				'ID'           => $post_id,
				'post_content' => '<p>The missing body has now been written by an editor.</p>',
			));

			$statuses = json_decode((string) get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true), true);
			$this->assertTrue($statuses['post_content']);
			$this->assertSame('false', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
			$this->assertSame(
				'completed',
				$wpdb->get_var($wpdb->prepare("SELECT status FROM {$wpdb->prefix}aips_history WHERE id = %d", $history_id))
			);
		} finally {
			if ($is_custom_type) {
				unregister_post_type($post_type);
			}
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function provide_generated_post_types() {
		return array(
			'post'              => array('post'),
			'page'              => array('page'),
			'custom post type'  => array('aips_book'),
		);
	}

	// -----------------------------------------------------------------------
	// metadata_exists() fast-path (the new short-circuit)
	// -----------------------------------------------------------------------

	/**
	 * When the primary key (_aips_post_generation_component_statuses) does NOT
	 * exist in post meta, on_save_post() must return early without calling
	 * reconcile_generation_status_meta_from_post() or firing the hook.
	 */
	public function test_fast_path_skips_when_primary_meta_absent() {
		global $aips_test_meta;
		$aips_test_meta = array(); // no AIPS meta on this post

		$actions_fired = array();
		add_action('aips_partial_generation_state_reconciled', function() use (&$actions_fired) {
			$actions_fired[] = true;
		});

		$this->reconciler->on_save_post(42, $this->make_post(), true);

		$this->assertEmpty($actions_fired, 'Hook must not fire when primary meta key is absent.');
		$this->assertEmpty($aips_test_meta, 'No meta must be written (no side effects) when the fast-path short-circuits.');
	}

	/**
	 * When metadata_exists() returns true (primary key is set), the handler
	 * must proceed past the fast-path check and attempt reconciliation.
	 * Because all three get_post_meta() values are non-empty, $has_generation_meta
	 * is true and reconcile_generation_status_meta_from_post() is called.
	 */
	public function test_proceeds_when_primary_meta_exists() {
		global $aips_test_meta;
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Meta Exists Post',
		));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, 'some_value');
		$aips_test_meta = array(
			$post_id => array(
				AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES => 'some_value',
			),
		);

		$actions_fired = array();
		add_action('aips_partial_generation_state_reconciled', function() use (&$actions_fired) {
			$actions_fired[] = true;
		});

		$this->reconciler->on_save_post($post_id, get_post($post_id), true);

		$this->assertNotEmpty($actions_fired, 'Hook must fire when primary meta key exists and reconcile returns data.');
	}

	/**
	 * When the primary key exists but its value is an empty string (e.g. the
	 * value was cleared after metadata_exists() became true), the reconciler
	 * must still run — the metadata_exists() guard is the sole gate, so any
	 * post that ever had AIPS meta will be reconciled and stale/empty values
	 * will be repaired with current post-content state.
	 */
	public function test_reconciles_when_meta_key_exists_with_empty_value() {
		global $aips_test_meta;
		$post_id = $this->factory->post->create(array(
			'post_title' => 'Meta Exists Empty Value Post',
		));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, '');
		// metadata_exists returns true because the row exists (even with an empty value).
		$aips_test_meta = array(
			$post_id => array(
				AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES => '',
				AIPS_Post_Manager::META_GENERATION_INCOMPLETE         => '',
				AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL        => '',
			),
		);

		$actions_fired = array();
		add_action('aips_partial_generation_state_reconciled', function() use (&$actions_fired) {
			$actions_fired[] = true;
		});

		$this->reconciler->on_save_post($post_id, get_post($post_id), true);

		// The metadata_exists fast-path passes → reconcile runs → hook fires.
		$this->assertNotEmpty($actions_fired, 'Hook must fire when a meta key exists, even with an empty value.');
	}

	/**
	 * A partially generated post should be marked resolved once the stored post
	 * content is complete, even if the title still carries the AI prefix.
	 */
	public function test_reconciles_partial_post_after_manual_save() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'AIPS Generated Post: Observability Stack Review',
			'post_excerpt' => '',
			'post_content' => '',
			'post_status'  => 'draft',
		));

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'     => false,
			'post_excerpt'   => false,
			'featured_image' => true,
			'post_content'   => false,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, 'true');

		wp_update_post(array(
			'ID'           => $post_id,
			'post_title'   => 'Observability Stack Review',
			'post_excerpt' => 'Resolved excerpt',
			'post_content' => 'Resolved content',
		));

		$this->reconciler->on_save_post($post_id, get_post($post_id), true);

		$this->assertSame('false', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
		$this->assertSame('true', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, true));

		$statuses = json_decode((string) get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true), true);
		$this->assertIsArray($statuses);
		$this->assertTrue($statuses['post_title']);
		$this->assertTrue($statuses['post_excerpt']);
		$this->assertTrue($statuses['post_content']);
		$this->assertTrue($statuses['featured_image']);
	}

	/**
	 * An empty draft permalink is not a missing required component.
	 */
	public function test_empty_draft_slug_does_not_mark_generation_history_partial() {
		global $wpdb;

		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Complete Draft',
			'post_excerpt' => 'Excerpt',
			'post_content' => 'Content body',
			'post_status'  => 'draft',
		));
		$wpdb->update($wpdb->posts, array('post_name' => ''), array('ID' => $post_id));
		clean_post_cache($post_id);

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'     => true,
			'post_excerpt'   => true,
			'featured_image' => true,
			'post_content'   => true,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'false');

		$wpdb->insert($wpdb->prefix . 'aips_history', array(
			'status'          => 'completed',
			'record_kind'     => 'generation',
			'creation_method' => 'manual',
			'post_id'         => $post_id,
			'created_at'      => time(),
			'completed_at'    => time(),
		));
		$history_id = (int) $wpdb->insert_id;

		$this->reconciler->on_save_post($post_id, get_post($post_id), true);

		$this->assertSame('false', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
		$this->assertSame(
			'completed',
			$wpdb->get_var($wpdb->prepare("SELECT status FROM {$wpdb->prefix}aips_history WHERE id = %d", $history_id))
		);
	}

	/**
	 * The later after-insert hook should also reconcile the current post state.
	 */
	public function test_reconciles_partial_post_after_after_insert_hook() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'AIPS Generated Post: Edit Screen Refresh',
			'post_excerpt' => '',
			'post_content' => '',
			'post_status'  => 'draft',
		));

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'     => false,
			'post_excerpt'   => false,
			'featured_image' => true,
			'post_content'   => false,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, 'true');

		wp_update_post(array(
			'ID'           => $post_id,
			'post_title'   => 'Edit Screen Refresh',
			'post_excerpt' => 'Edit screen excerpt',
			'post_content' => 'Edit screen content',
		));

		$this->reconciler->on_after_insert_post($post_id, get_post($post_id), true, null);

		$this->assertSame('false', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
		$this->assertSame('true', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, true));

		$statuses = json_decode((string) get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true), true);
		$this->assertIsArray($statuses);
		$this->assertTrue($statuses['post_title']);
		$this->assertTrue($statuses['post_excerpt']);
		$this->assertTrue($statuses['post_content']);
	}

	/**
	 * The after-insert callback should remain callable when WordPress does not
	 * provide a post_before argument.
	 */
	public function test_after_insert_hook_accepts_optional_post_before_argument() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Optional Argument',
			'post_excerpt' => '',
			'post_content' => '',
			'post_status'  => 'draft',
		));

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'     => false,
			'post_excerpt'   => false,
			'featured_image' => true,
			'post_content'   => false,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, 'true');

		wp_update_post(array(
			'ID'           => $post_id,
			'post_excerpt' => 'Optional argument excerpt',
			'post_content' => 'Optional argument content',
		));

		$this->reconciler->on_after_insert_post($post_id, get_post($post_id), true);

		$this->assertSame('false', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
		$statuses = json_decode((string) get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true), true);
		$this->assertIsArray($statuses);
		$this->assertTrue($statuses['post_excerpt']);
		$this->assertTrue($statuses['post_content']);
	}

	/**
	 * The featured-image path must reconcile after the thumbnail is persisted.
	 */
	public function test_reconciles_featured_image_after_thumbnail_update() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Featured Image Repair',
			'post_excerpt' => 'Resolved excerpt',
			'post_content' => 'Resolved content',
			'post_status'  => 'draft',
		));

		$attachment_id = $this->factory->post->create(array(
			'post_type'      => 'attachment',
			'post_mime_type' => 'image/jpeg',
			'post_status'    => 'inherit',
		));

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'     => true,
			'post_excerpt'   => true,
			'featured_image' => false,
			'post_content'   => true,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, 'true');

		$this->reconciler->on_save_post($post_id, get_post($post_id), true);
		$this->assertSame('true', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));

		update_post_meta($post_id, '_thumbnail_id', $attachment_id);
		$this->reconciler->on_post_components_updated($post_id, array('featured_image'), array(
			'featured_image_id' => $attachment_id,
		));

		$this->assertSame('false', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
		$this->assertSame('true', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, true));

		$statuses = json_decode((string) get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true), true);
		$this->assertIsArray($statuses);
		$this->assertTrue($statuses['featured_image']);
	}

	public function test_on_post_components_updated_reconciles_slug() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Resolved Title',
			'post_name'    => 'custom-slug',
			'post_excerpt' => 'Resolved excerpt',
			'post_content' => 'Resolved content',
			'post_status'  => 'draft',
		));

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'   => true,
			'post_slug'    => false,
			'post_excerpt' => true,
			'post_content' => true,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');

		$this->reconciler->on_post_components_updated($post_id, array('slug'), array(
			'slug' => 'custom-slug',
		));

		$statuses = json_decode((string) get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true), true);
		$this->assertIsArray($statuses);
		$this->assertTrue($statuses['post_slug']);
	}

	public function test_on_post_components_updated_reconciles_post_images() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Resolved Title',
			'post_excerpt' => 'Resolved excerpt',
			'post_content' => 'Resolved content',
			'post_status'  => 'draft',
		));

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'   => true,
			'post_excerpt' => true,
			'post_images'  => false,
			'post_content' => true,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');

		$repo = new AIPS_Post_Images_Generated_Repository();
		$row_id = $repo->create(array(
			'post_id'           => $post_id,
			'placeholder_index' => 1,
			'status'            => 'completed',
			'attachment_id'     => 123,
		));

		$this->reconciler->on_post_components_updated($post_id, array('post_images'), array());

		$statuses = json_decode((string) get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true), true);
		$this->assertIsArray($statuses);
		$this->assertTrue($statuses['post_images']);
	}

	public function test_reconcile_preserves_legacy_post_images_true_when_no_generated_rows() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Legacy Post',
			'post_excerpt' => 'Legacy excerpt',
			'post_content' => 'Legacy content without content images',
			'post_status'  => 'publish',
		));

		$manager = new AIPS_Post_Manager();
		$manager->update_generation_status_meta($post_id, array(
			'post_title'     => true,
			'post_excerpt'   => true,
			'post_content'   => true,
			'featured_image' => true,
			'post_images'    => true,
		), false);

		$reconciled = $manager->reconcile_generation_status_meta_from_post($post_id);
		$this->assertIsArray($reconciled);
		$this->assertTrue($reconciled['post_images'], 'Legacy post_images: true must be preserved when no generated rows exist.');

		$incomplete = get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true);
		$this->assertSame('false', $incomplete);
	}

	public function test_on_post_components_updated_matches_post_image_id_when_not_first_in_array() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Multi Component Update',
			'post_excerpt' => 'Excerpt',
			'post_content' => 'Content',
			'post_status'  => 'draft',
		));

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'   => true,
			'post_excerpt' => true,
			'post_images'  => false,
			'post_content' => true,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');

		$repo = new AIPS_Post_Images_Generated_Repository();
		$repo->create(array(
			'post_id'           => $post_id,
			'placeholder_index' => 1,
			'status'            => 'completed',
			'attachment_id'     => 456,
		));

		// Pass 'post_image_1' as second element in updated_components array.
		$this->reconciler->on_post_components_updated($post_id, array('content', 'post_image_1'), array());

		$statuses = json_decode((string) get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true), true);
		$this->assertIsArray($statuses);
		$this->assertTrue($statuses['post_images'], 'post_images override must be applied when post_image_{id} is not the first element in updated_components.');
	}

	/**
	 * Saving a post with a fallback placeholder title must NOT launder post_title
	 * into valid or clear the incomplete flag.
	 */
	public function test_placeholder_title_is_not_laundered_by_save_post() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'AIPS Generated Post: Security Topic - 2026-12-06',
			'post_excerpt' => 'A valid excerpt describing the security topic.',
			'post_content' => '<p>A valid post body.</p>',
			'post_status'  => 'draft',
		));

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'     => false,
			'post_excerpt'   => true,
			'featured_image' => true,
			'post_content'   => true,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_HAD_PARTIAL, 'true');
		update_post_meta($post_id, AIPS_Post_Manager::META_PLACEHOLDER_COMPONENTS, wp_json_encode(array('post_title')));

		$this->reconciler->on_save_post($post_id, get_post($post_id), true);

		$this->assertSame('true', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true), 'Placeholder title must keep post marked incomplete.');
		$statuses = json_decode((string) get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true), true);
		$this->assertFalse($statuses['post_title'], 'Placeholder title must remain invalid after save_post.');
	}

	/**
	 * Updating only excerpt via aips_post_components_updated to match the persisted
	 * post_title must still fail equals_title validation.
	 */
	public function test_on_post_components_updated_rejects_excerpt_equal_to_persisted_title() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'Understanding WordPress Cron Locking',
			'post_excerpt' => 'Understanding WordPress Cron Locking',
			'post_content' => '<p>Detailed article content.</p>',
			'post_status'  => 'draft',
		));

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'     => true,
			'post_excerpt'   => false,
			'featured_image' => true,
			'post_content'   => true,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');

		$this->reconciler->on_post_components_updated($post_id, array('excerpt'), array(
			'excerpt' => 'Understanding WordPress Cron Locking',
		));

		$this->assertSame('true', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
		$statuses = json_decode((string) get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, true), true);
		$this->assertFalse($statuses['post_excerpt']);
	}

	/**
	 * Reconciling a post with a fallback title records post_title in placeholder meta,
	 * and replacing it with a real title clears placeholder meta.
	 */
	public function test_reconcile_tracks_and_clears_placeholder_meta_across_title_updates() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'AIPS Generated Post: Legacy Topic',
			'post_excerpt' => 'Valid excerpt text.',
			'post_content' => '<p>Valid body text.</p>',
			'post_status'  => 'draft',
		));

		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'     => false,
			'post_excerpt'   => true,
			'featured_image' => true,
			'post_content'   => true,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');

		$this->reconciler->on_save_post($post_id, get_post($post_id), true);
		$placeholders = json_decode((string) get_post_meta($post_id, AIPS_Post_Manager::META_PLACEHOLDER_COMPONENTS, true), true);
		$this->assertSame(array('post_title'), $placeholders);

		wp_update_post(array(
			'ID'         => $post_id,
			'post_title' => 'Real Human Edited Title',
		));
		$this->reconciler->on_save_post($post_id, get_post($post_id), true);

		$this->assertFalse(metadata_exists('post', $post_id, AIPS_Post_Manager::META_PLACEHOLDER_COMPONENTS));
		$this->assertSame('false', get_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, true));
	}

	/**
	 * Post component reconcile_status() implementations match validator rules.
	 */
	public function test_post_components_reconcile_status_use_validator_rules() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'AIPS Generated Post: Bad Title',
			'post_excerpt' => 'AIPS Generated Post: Bad Title',
			'post_content' => "<p>I'm sorry, but I cannot assist with that request.</p>",
			'post_name'    => 'valid-slug',
		));

		$this->assertFalse((new AIPS_Title_Post_Component())->reconcile_status($post_id));
		$this->assertFalse((new AIPS_Excerpt_Post_Component())->reconcile_status($post_id));
		$this->assertFalse((new AIPS_Content_Post_Component())->reconcile_status($post_id));
		$this->assertTrue((new AIPS_Slug_Post_Component())->reconcile_status($post_id));
	}

	/**
	 * Placeholder title notice requires edit_post capability for the target post.
	 */
	public function test_render_placeholder_title_notice_requires_edit_post_capability() {
		$post_id = $this->factory->post->create(array(
			'post_title'  => 'AIPS Generated Post: Placeholder Notice',
			'post_status' => 'draft',
		));
		update_post_meta($post_id, AIPS_Post_Manager::META_PLACEHOLDER_COMPONENTS, wp_json_encode(array('post_title')));

		$prev_get = $_GET;
		$prev_screen = isset($GLOBALS['current_screen']) ? $GLOBALS['current_screen'] : null;

		try {
			$_GET['post'] = $post_id;
			set_current_screen('post');

			// Subscriber without edit_post capability must not see the notice.
			$subscriber_id = $this->factory->user->create(array('role' => 'subscriber'));
			wp_set_current_user($subscriber_id);

			ob_start();
			$this->reconciler->render_placeholder_title_notice();
			$subscriber_output = ob_get_clean();
			$this->assertSame('', $subscriber_output);

			// Administrator with edit_post capability sees the warning notice.
			$admin_id = $this->factory->user->create(array('role' => 'administrator'));
			wp_set_current_user($admin_id);

			ob_start();
			$this->reconciler->render_placeholder_title_notice();
			$admin_output = ob_get_clean();
			$this->assertStringContainsString('notice-warning', $admin_output);
			$this->assertStringContainsString('fallback placeholder title', $admin_output);
		} finally {
			$_GET = $prev_get;
			$GLOBALS['current_screen'] = $prev_screen;
		}
	}

	/**
	 * F-12: wp_update_post() fires save_post and wp_after_insert_post for the same
	 * post state — the second pass must be skipped when unchanged, but must still
	 * run when _thumbnail_id is updated between hooks (block-editor REST flow).
	 */
	public function test_duplicate_reconcile_is_skipped_when_unchanged_but_runs_when_thumbnail_changes() {
		$post_id = $this->factory->post->create(array(
			'post_title'   => 'REST Thumbnail Reconcile Post',
			'post_excerpt' => 'Excerpt text',
			'post_content' => 'Body content',
			'post_status'  => 'draft',
		));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_COMPONENT_STATUSES, wp_json_encode(array(
			'post_title'     => true,
			'post_excerpt'   => true,
			'featured_image' => false,
			'post_content'   => true,
		)));
		update_post_meta($post_id, AIPS_Post_Manager::META_GENERATION_INCOMPLETE, 'true');

		$reconcile_sources = array();
		$listener = function ($pid, $statuses, $source) use ($post_id, &$reconcile_sources) {
			if ((int) $pid === (int) $post_id) {
				$reconcile_sources[] = $source;
			}
		};
		add_action('aips_partial_generation_state_reconciled', $listener, 10, 3);

		try {
			$post = get_post($post_id);
			$this->reconciler->on_save_post($post_id, $post, true);
			$this->reconciler->on_after_insert_post($post_id, $post, true, $post);

			$this->assertSame(array('save_post'), $reconcile_sources, 'Unchanged second pass must be skipped.');

			// Simulate block-editor REST flow setting _thumbnail_id between save_post and wp_after_insert_post.
			$attachment_id = $this->factory->post->create(array(
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
			));
			update_post_meta($post_id, '_thumbnail_id', $attachment_id);

			$this->reconciler->on_after_insert_post($post_id, $post, true, $post);

			$this->assertSame(
				array('save_post', 'wp_after_insert_post'),
				$reconcile_sources,
				'Changing _thumbnail_id must trigger the second reconcile pass.'
			);
		} finally {
			remove_action('aips_partial_generation_state_reconciled', $listener, 10);
		}
	}
}

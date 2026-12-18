<?php
/**
 * Tests for the server-side Content Intelligence scan state: one tab drives the
 * scan, any tab can pause it, and the scan keeps its place.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Indexer_Scan_State extends WP_UnitTestCase {

	/** @var AIPS_Indexer_Scan_State */
	private $state;

	public function setUp(): void {
		parent::setUp();
		$this->state = new AIPS_Indexer_Scan_State();
		$this->state->reset();
	}

	public function tearDown(): void {
		$this->state->reset();
		parent::tearDown();
	}

	public function test_starts_idle() {
		$state = $this->state->get();
		$this->assertSame('idle', $state['status']);
		$this->assertFalse($state['running']);
	}

	public function test_start_claims_and_marks_running() {
		$claim = $this->state->claim('taba', 'all', 0, true);

		$this->assertTrue($claim['allowed']);
		$this->assertTrue($this->state->get()['running']);
		$this->assertSame('taba', $this->state->get()['owner']);
	}

	public function test_second_tab_cannot_start_while_first_runs() {
		$this->state->claim('taba', 'all', 0, true);

		$claim = $this->state->claim('tabb', 'all', 0, true);

		$this->assertFalse($claim['allowed']);
		$this->assertSame('running_elsewhere', $claim['reason']);
	}

	public function test_pause_from_any_tab_stops_the_running_tab_and_keeps_position() {
		$this->state->claim('taba', 'all', 0, true);
		$this->state->record_batch('taba', array('last_post_id' => 120, 'done' => false));

		$this->state->pause();
		$next = $this->state->claim('taba', 'all', 120, false);

		$this->assertFalse($next['allowed'], 'A continuation batch must stop after a pause.');
		$this->assertSame('paused', $next['reason']);
		$this->assertSame(120, $this->state->get()['last_post_id']);
	}

	public function test_resume_continues_from_saved_position_even_from_another_tab() {
		$this->state->claim('taba', 'all', 0, true);
		$this->state->record_batch('taba', array('last_post_id' => 300, 'done' => false));
		$this->state->pause();

		$claim = $this->state->claim('tabb', 'all', 0, true);

		$this->assertTrue($claim['allowed']);
		$this->assertSame(300, $claim['last_post_id']);
		$this->assertSame('tabb', $this->state->get()['owner']);
	}

	public function test_cooldown_keeps_position_for_resume() {
		$this->state->claim('taba', 'posts', 0, true);
		$this->state->record_batch('taba', array('last_post_id' => 55, 'done' => true, 'rate_limit_exceeded' => true));

		$this->assertSame('cooldown', $this->state->get()['status']);
		$this->assertSame(55, $this->state->claim('taba', 'posts', 0, true)['last_post_id']);
	}

	public function test_a_different_scope_starts_from_its_own_position() {
		$this->state->claim('taba', 'posts', 0, true);
		$this->state->record_batch('taba', array('last_post_id' => 55, 'done' => false));
		$this->state->pause();

		$this->assertSame(0, $this->state->claim('taba', 'topics', 0, true)['last_post_id']);
	}

	public function test_done_resets_position() {
		$this->state->claim('taba', 'all', 0, true);
		$this->state->record_batch('taba', array('last_post_id' => 900, 'done' => true));

		$state = $this->state->get();
		$this->assertSame('idle', $state['status']);
		$this->assertSame(0, $state['last_post_id']);
	}

	public function test_stale_running_scan_counts_as_paused_with_its_position() {
		update_option(AIPS_Indexer_Scan_State::OPTION, array(
			'status'       => 'running',
			'owner'        => 'gone',
			'entity_scope' => 'all',
			'last_post_id' => 42,
			'updated_at'   => time() - AIPS_Indexer_Scan_State::STALE_AFTER - 5,
		), false);

		$state = $this->state->get();
		$this->assertFalse($state['running']);
		$this->assertSame('paused', $state['status']);

		$claim = $this->state->claim('tabb', 'all', 0, true);
		$this->assertTrue($claim['allowed'], 'A tab that was closed must not block a new start.');
		$this->assertSame(42, $claim['last_post_id']);
	}

	public function test_live_state_reports_configured_model_and_scan() {
		update_option('aips_embeddings_model', 'gemini-embedding-2');
		update_option('aips_embeddings_dimensions', 1024);
		AIPS_Config::get_instance()->flush_option_cache();
		$this->state->claim('taba', 'all', 0, true);

		$live = AIPS_Container::get_instance()->make(AIPS_Content_Indexer_Service::class)->get_live_state(array('post'));

		$this->assertSame('gemini-embedding-2', $live['active_model']);
		$this->assertSame(1024, $live['active_dims']);
		$this->assertTrue($live['scan']['running']);
		$this->assertArrayHasKey('indexed', $live['status']);
		$this->assertArrayHasKey('active', $live['cooldown']);

		delete_option('aips_embeddings_model');
		delete_option('aips_embeddings_dimensions');
		AIPS_Config::get_instance()->flush_option_cache();
	}
	public function test_new_start_ignores_a_stale_client_position() {
		// Tab A remembers position 300, but the index was cleared in another tab.
		$claim = $this->state->claim('taba', 'all', 300, true);

		$this->assertSame(0, $claim['last_post_id'], 'Starting from idle must not skip posts.');
	}

	public function test_last_batch_finishing_after_a_cross_tab_pause_ends_idle() {
		$this->state->claim('taba', 'all', 0, true);
		$this->state->pause();

		$this->state->record_batch('taba', array('last_post_id' => 900, 'done' => true));

		$this->assertSame('idle', $this->state->get()['status']);
		$this->assertSame(0, $this->state->get()['last_post_id']);
	}

	public function test_live_state_reports_dimension_mismatch() {
		$live = AIPS_Container::get_instance()->make(AIPS_Content_Indexer_Service::class)->get_live_state(array('post'));

		$this->assertArrayHasKey('dimension_mismatch', $live);
		$this->assertIsBool($live['dimension_mismatch']);
	}
}

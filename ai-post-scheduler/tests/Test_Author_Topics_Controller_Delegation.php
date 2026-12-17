<?php
/**
 * Tests proving AIPS_Author_Topics_Controller delegates to injected services/repositories
 * rather than instantiating them inline.
 *
 * Covers controller -> service -> repository delegation boundaries for:
 *   - ajax_get_similar_topics     -> expansion_service->find_similar_topics()
 *   - ajax_suggest_related_topics -> expansion_service->suggest_related_topics()
 *   - ajax_compute_topic_embeddings -> Author Topic Embeddings background process
 *   - ajax_get_bulk_generate_estimate -> history_analytics->get_estimated_generation_time()
 *
 * @package AI_Post_Scheduler
 */

class Test_Author_Topics_Controller_Delegation extends WP_UnitTestCase {

	/** @var int */
	private $admin_user_id;

	/** @var int */
	private $subscriber_user_id;

	public function setUp(): void {
		parent::setUp();

		$this->admin_user_id      = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$this->subscriber_user_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );
	}

	public function tearDown(): void {
		global $wpdb;
		$wpdb->query(
			"DELETE FROM {$wpdb->prefix}aips_authors WHERE name IN ('Author One', 'Author Two')"
		);
		$_POST    = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	/**
	 * Capture JSON output produced by a controller AJAX method.
	 *
	 * @param callable $callable Controller method to invoke.
	 * @return array Decoded response array.
	 */
	private function call_ajax( callable $callable ) {
		// WordPress nonce validation reads from $_REQUEST, not $_POST, so keep them in sync.
		$_REQUEST = array_merge( $_REQUEST, $_POST );
		ob_start();
		try {
			$callable();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected after wp_send_json_*.
		}
		return json_decode( ob_get_clean(), true );
	}

// -----------------------------------------------------------------------
// ajax_get_similar_topics -> expansion_service->find_similar_topics()
// -----------------------------------------------------------------------

/**
 * ajax_get_similar_topics must delegate to expansion_service->find_similar_topics().
 */
public function test_get_similar_topics_delegates_to_expansion_service() {
		wp_set_current_user( $this->admin_user_id );

		$mock_expansion = $this->getMockBuilder( 'AIPS_Similarity_Evaluator' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'find_similar_topics' ) )
			->getMock();

		$mock_expansion->expects( $this->once() )
			->method( 'find_similar_topics' )
			->with( 10, 5, 3 )
			->willReturn( array() );

		$controller = new AIPS_Author_Topics_Controller( $mock_expansion );

		$_POST = array(
			'nonce'     => wp_create_nonce( 'aips_ajax_nonce' ),
			'topic_id'  => 10,
			'author_id' => 5,
			'limit'     => 3,
		);

		$response = $this->call_ajax( array( $controller, 'ajax_get_similar_topics' ) );

		$this->assertTrue( $response['success'] );
		$this->assertIsArray( $response['data']['similar_topics'] );
}

/**
 * ajax_get_similar_topics returns an error when topic_id or author_id is missing.
 */
public function test_get_similar_topics_requires_topic_and_author_id() {
		wp_set_current_user( $this->admin_user_id );

		$mock_expansion = $this->getMockBuilder( 'AIPS_Similarity_Evaluator' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'find_similar_topics' ) )
			->getMock();

		$mock_expansion->expects( $this->never() )
			->method( 'find_similar_topics' );

		$controller = new AIPS_Author_Topics_Controller( $mock_expansion );

		$_POST = array(
			'nonce'    => wp_create_nonce( 'aips_ajax_nonce' ),
			'topic_id' => 0,  // missing
		);

		$response = $this->call_ajax( array( $controller, 'ajax_get_similar_topics' ) );

		$this->assertFalse( $response['success'] );
}

// -----------------------------------------------------------------------
// ajax_suggest_related_topics -> expansion_service->suggest_related_topics()
// -----------------------------------------------------------------------

/**
 * ajax_suggest_related_topics must delegate to expansion_service->suggest_related_topics().
 */
public function test_suggest_related_topics_delegates_to_expansion_service() {
		wp_set_current_user( $this->admin_user_id );

		$mock_expansion = $this->getMockBuilder( 'AIPS_Similarity_Evaluator' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'suggest_related_topics' ) )
			->getMock();

		$mock_expansion->expects( $this->once() )
			->method( 'suggest_related_topics' )
			->with( 7, 10 )
			->willReturn( array( array( 'topic' => 'Test suggestion' ) ) );

		$controller = new AIPS_Author_Topics_Controller( $mock_expansion );

		$_POST = array(
			'nonce'     => wp_create_nonce( 'aips_ajax_nonce' ),
			'author_id' => 7,
			'limit'     => 10,
		);

		$response = $this->call_ajax( array( $controller, 'ajax_suggest_related_topics' ) );

		$this->assertTrue( $response['success'] );
		$this->assertCount( 1, $response['data']['suggestions'] );
}

// -----------------------------------------------------------------------
// ajax_compute_topic_embeddings -> Author Topic Embeddings background process
// -----------------------------------------------------------------------

/**
 * Create an unembedded topic for an author.
 *
 * @param int    $author_id Author ID.
 * @param string $title     Topic title.
 * @return int Topic ID.
 */
private function create_unembedded_topic( $author_id, $title ) {
		$repo = new AIPS_Author_Topics_Repository();
		return (int) $repo->create( array(
			'author_id'   => $author_id,
			'topic_title' => $title,
			'status'      => 'approved',
		) );
}

/**
 * Remove the background run and topics created by the embeddings tests.
 */
private function reset_embeddings_run() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_jobs WHERE job_type = 'author_topic_embeddings'" );
		// Start from a clean slate so topics left by other tests cannot change the counts.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_author_topics" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aips_embeddings WHERE object_type = 'topic'" );
}

/**
 * ajax_compute_topic_embeddings with author_id > 0 starts the Author Topic
 * Embeddings process scoped to that author.
 */
public function test_compute_embeddings_for_author_starts_the_background_process() {
		AIPS_DB_Manager::install_tables();
		$this->reset_embeddings_run();
		wp_set_current_user( $this->admin_user_id );

		$this->create_unembedded_topic( 3, 'Embedding test one' );

		$controller = new AIPS_Author_Topics_Controller();

		$_POST = array(
			'nonce'     => wp_create_nonce( 'aips_ajax_nonce' ),
			'author_id' => 3,
		);

		$response = $this->call_ajax( array( $controller, 'ajax_compute_topic_embeddings' ) );

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 1, $response['data']['queued_count'] );

		$jobs = AIPS_Container::get_instance()->get_job_repository()->get_active_jobs( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS );
		$this->assertNotEmpty( $jobs );
		$this->assertSame( 3, (int) $jobs[0]->get_payload()['author_id'] );

		$this->reset_embeddings_run();
}

/**
 * ajax_compute_topic_embeddings with no author_id starts one run for every author.
 */
public function test_compute_embeddings_for_all_starts_one_run() {
		AIPS_DB_Manager::install_tables();
		$this->reset_embeddings_run();
		wp_set_current_user( $this->admin_user_id );

		$this->create_unembedded_topic( 11, 'Embedding test a' );
		$this->create_unembedded_topic( 12, 'Embedding test b' );

		$controller = new AIPS_Author_Topics_Controller();

		$_POST = array(
			'nonce'     => wp_create_nonce( 'aips_ajax_nonce' ),
			'author_id' => 0,
		);

		$response = $this->call_ajax( array( $controller, 'ajax_compute_topic_embeddings' ) );

		$this->assertTrue( $response['success'] );
		$this->assertGreaterThanOrEqual( 2, $response['data']['queued_count'] );

		$jobs = AIPS_Container::get_instance()->get_job_repository()->get_active_jobs( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS );
		$this->assertNotEmpty( $jobs );
		$this->assertSame( 0, (int) $jobs[0]->get_payload()['author_id'] );

		$this->reset_embeddings_run();
}

/**
 * When there is nothing left to embed, the request succeeds without starting a run.
 */
public function test_compute_embeddings_reports_when_nothing_is_queued() {
		AIPS_DB_Manager::install_tables();
		$this->reset_embeddings_run();
		wp_set_current_user( $this->admin_user_id );

		$controller = new AIPS_Author_Topics_Controller();

		// An author with no topics: nothing to embed.
		$_POST = array(
			'nonce'     => wp_create_nonce( 'aips_ajax_nonce' ),
			'author_id' => 987654,
		);

		$response = $this->call_ajax( array( $controller, 'ajax_compute_topic_embeddings' ) );

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 0, $response['data']['queued_count'] );
		$this->assertEmpty( AIPS_Container::get_instance()->get_job_repository()->get_active_jobs( AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS ) );
}

/**
 * Ask for embeddings for an author while a run in the given state is open.
 *
 * @param int    $run_author Author the open run is scoped to (0 = every author).
 * @param string $run_status Status of the open run.
 * @param int    $requested  Author the request is for.
 * @return array Decoded AJAX response.
 */
private function compute_embeddings_with_open_run( $run_author, $run_status, $requested ) {
		AIPS_DB_Manager::install_tables();
		$this->reset_embeddings_run();
		wp_set_current_user( $this->admin_user_id );

		$job_manager = AIPS_Container::get_instance()->get_job_manager();
		$job_id      = $job_manager->dispatch(
			AIPS_Job_Registry::TYPE_AUTHOR_TOPIC_EMBEDDINGS,
			array( 'author_id' => $run_author ),
			array( 'total' => 5 )
		);
		if ( 'paused' === $run_status ) {
			$job_manager->pause( $job_id );
		}

		$_POST = array(
			'nonce'     => wp_create_nonce( 'aips_ajax_nonce' ),
			'author_id' => $requested,
		);

		$response = $this->call_ajax( array( new AIPS_Author_Topics_Controller(), 'ajax_compute_topic_embeddings' ) );

		$this->reset_embeddings_run();

		return $response;
}

/**
 * The open run already covers the request (same author, or every author): succeed, queue nothing.
 */
public function test_compute_embeddings_succeeds_when_an_open_run_already_covers_the_request() {
		$same_author = $this->compute_embeddings_with_open_run( 3, 'running', 3 );
		$this->assertTrue( $same_author['success'] );
		$this->assertEquals( 0, $same_author['data']['queued_count'] );

		$all_authors = $this->compute_embeddings_with_open_run( 0, 'running', 5 );
		$this->assertTrue( $all_authors['success'], 'A run for every author covers any one author.' );
		$this->assertEquals( 0, $all_authors['data']['queued_count'] );
}

/**
 * A run for a different author does not cover the request, so it is reported as an error rather than a false success.
 */
public function test_compute_embeddings_errors_when_the_open_run_is_for_another_author() {
		$other_author = $this->compute_embeddings_with_open_run( 3, 'running', 5 );
		$this->assertFalse( $other_author['success'] );
		$this->assertStringContainsString( 'another author', $other_author['data']['message'] );

		$all_requested = $this->compute_embeddings_with_open_run( 3, 'running', 0 );
		$this->assertFalse( $all_requested['success'], 'A run for one author does not cover every author.' );
}

/**
 * A paused run processes nothing, so asking for embeddings must say so instead of claiming progress.
 */
public function test_compute_embeddings_errors_when_the_open_run_is_paused() {
		$response = $this->compute_embeddings_with_open_run( 3, 'paused', 3 );

		$this->assertFalse( $response['success'] );
		$this->assertStringContainsString( 'paused', $response['data']['message'] );
}

// -----------------------------------------------------------------------
// ajax_get_bulk_generate_estimate -> history_analytics->get_estimated_generation_time()
// -----------------------------------------------------------------------

/**
 * ajax_get_bulk_generate_estimate must delegate to
 * history_analytics->get_estimated_generation_time(), not instantiate
 * AIPS_History_Analytics_Repository inline.
 */
public function test_get_bulk_generate_estimate_delegates_to_history_repository() {
		wp_set_current_user( $this->admin_user_id );

		$mock_history_repo = $this->getMockBuilder( 'AIPS_History_Analytics_Repository' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_estimated_generation_time' ) )
			->getMock();

		$mock_history_repo->expects( $this->once() )
			->method( 'get_estimated_generation_time' )
			->with( 20 )
			->willReturn( array( 'per_post_seconds' => 45, 'sample_size' => 10 ) );

		$mock_expansion = $this->getMockBuilder( 'AIPS_Similarity_Evaluator' )
			->disableOriginalConstructor()
			->getMock();

		$controller = new AIPS_Author_Topics_Controller( $mock_expansion, $mock_history_repo );

		$_POST = array(
			'nonce' => wp_create_nonce( 'aips_ajax_nonce' ),
		);

		$response = $this->call_ajax( array( $controller, 'ajax_get_bulk_generate_estimate' ) );

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 45, $response['data']['per_post_seconds'] );
		$this->assertEquals( 10, $response['data']['sample_size'] );
}

/**
 * ajax_get_bulk_generate_estimate must deny non-admin users.
 */
public function test_get_bulk_generate_estimate_permission_denied() {
		wp_set_current_user( $this->subscriber_user_id );

		$mock_expansion = $this->getMockBuilder( 'AIPS_Similarity_Evaluator' )
			->disableOriginalConstructor()
			->getMock();

		$controller = new AIPS_Author_Topics_Controller( $mock_expansion );

		$_POST = array(
			'nonce' => wp_create_nonce( 'aips_ajax_nonce' ),
		);

		$response = $this->call_ajax( array( $controller, 'ajax_get_bulk_generate_estimate' ) );

		$this->assertFalse( $response['success'] );
		$this->assertEquals( 'Permission denied.', $response['data']['message'] );
}
}

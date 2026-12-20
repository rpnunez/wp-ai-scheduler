<?php
/**
 * Tests for AIPS_Post_Insights_Controller authorization and responses.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Post_Insights_Controller extends WP_UnitTestCase {

	/** @var int */
	private $admin_id;

	public function setUp(): void {
		parent::setUp();
		$this->admin_id = $this->factory->user->create(array('role' => 'administrator'));
		wp_set_current_user($this->admin_id);
	}

	public function tearDown(): void {
		$_POST    = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	/**
	 * Build a controller whose collaborators are mocks, so no index or
	 * cluster data is needed.
	 *
	 * @param bool $expect_compile Whether the insights payload may be read.
	 * @return AIPS_Post_Insights_Controller
	 */
	private function make_controller($expect_compile) {
		$repo = $this->getMockBuilder('AIPS_Post_Insights_Repository')
			->disableOriginalConstructor()
			->getMock();
		$repo->expects($expect_compile ? $this->any() : $this->never())
			->method('get_post_generation_details')
			->willReturn(array());
		$repo->method('get_post_embedding_status')->willReturn(null);
		$repo->method('get_top_duplicates')->willReturn(array());

		$evaluator = $this->getMockBuilder('AIPS_Similarity_Evaluator')
			->disableOriginalConstructor()
			->getMock();
		$evaluator->method('evaluate_similarity')->willReturn(array(
			'percentage'  => 0,
			'risk_tier'   => 'low',
			'risk_label'  => 'Low',
			'badge_class' => 'aips-badge-success',
		));

		return new AIPS_Post_Insights_Controller(null, $repo, $evaluator);
	}

	/**
	 * Run a handler and return the decoded JSON response.
	 *
	 * @param AIPS_Post_Insights_Controller $controller Controller under test.
	 * @param string                        $method     Handler method name.
	 * @param array                         $post       Request fields.
	 * @return array
	 */
	private function run_handler($controller, $method, array $post) {
		$_POST    = $post;
		$_REQUEST = $post;

		ob_start();
		try {
			$controller->$method();
		} catch (WPAjaxDieContinueException $e) {
			// Expected: wp_send_json_* ends the request.
		} finally {
			$output = ob_get_clean();
		}

		return json_decode((string) $output, true);
	}

	public function test_contributor_cannot_read_insights_for_another_users_post() {
		$post_id = $this->factory->post->create(array('post_author' => $this->admin_id, 'post_status' => 'draft'));
		wp_set_current_user($this->factory->user->create(array('role' => 'contributor')));

		$response = $this->run_handler($this->make_controller(false), 'ajax_get_post_ai_insights', array(
			'post_id' => $post_id,
			'nonce'   => wp_create_nonce('aips_insights_nonce'),
		));

		$this->assertFalse($response['success']);
		$this->assertSame('permission_denied', $response['data']['code']);
	}

	public function test_contributor_can_read_insights_for_own_post() {
		$contributor_id = $this->factory->user->create(array('role' => 'contributor'));
		$post_id        = $this->factory->post->create(array('post_author' => $contributor_id, 'post_status' => 'draft'));
		wp_set_current_user($contributor_id);

		$response = $this->run_handler($this->make_controller(true), 'ajax_get_post_ai_insights', array(
			'post_id' => $post_id,
			'nonce'   => wp_create_nonce('aips_insights_nonce'),
		));

		$this->assertTrue($response['success']);
	}

	public function test_invalid_nonce_returns_json_error() {
		$post_id = $this->factory->post->create();

		$response = $this->run_handler($this->make_controller(false), 'ajax_get_post_ai_insights', array(
			'post_id' => $post_id,
			'nonce'   => 'bad-nonce',
		));

		$this->assertFalse($response['success']);
		$this->assertSame('invalid_nonce', $response['data']['code']);
	}

	public function test_toggle_pillar_without_edit_access_returns_json_error() {
		$post_id = $this->factory->post->create(array('post_author' => $this->admin_id));
		wp_set_current_user($this->factory->user->create(array('role' => 'contributor')));

		$response = $this->run_handler($this->make_controller(false), 'ajax_toggle_single_pillar', array(
			'post_id'    => $post_id,
			'cluster_id' => 'cluster_1',
			'nonce'      => wp_create_nonce('aips_insights_nonce'),
		));

		$this->assertFalse($response['success']);
		$this->assertSame('permission_denied', $response['data']['code']);
	}
}

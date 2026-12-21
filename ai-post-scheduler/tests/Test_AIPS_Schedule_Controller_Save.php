<?php
/**
 * Tests for AIPS_Schedule_Controller schedule save AJAX endpoint.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Schedule_Controller_Save extends WP_UnitTestCase {

	/** @var AIPS_Schedule_Controller */
	private $controller;

	/** @var AIPS_Scheduler|\PHPUnit\Framework\MockObject\MockObject */
	private $scheduler;

	/** @var int */
	private $admin_user_id;

	public function setUp(): void {
		parent::setUp();

		$this->admin_user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		$this->scheduler = $this->getMockBuilder( 'AIPS_Scheduler' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'save_schedule' ) )
			->getMock();

		$this->controller = new AIPS_Schedule_Controller( $this->scheduler );
	}

	public function tearDown(): void {
		$_POST    = array();
		$_REQUEST = array();

		parent::tearDown();
	}

	/**
	 * Call a controller method and capture its JSON output.
	 *
	 * @param callable $callable Controller callback.
	 * @return array Decoded JSON response.
	 */
	private function call_ajax( callable $callable ) {
		ob_start();
		try {
			$callable();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected when wp_send_json_* is called.
		} catch ( WPAjaxDieStopException $e ) {
			// Expected for wp_die()-style early exits.
		}

		$output = ob_get_clean();

		return json_decode( strtok( trim( $output ), "\r\n" ), true );
	}

	public function test_ajax_save_schedule_passes_inactive_value_when_zero_is_posted() {
		wp_set_current_user( $this->admin_user_id );

		$_POST = array(
			'nonce'       => wp_create_nonce( 'aips_ajax_nonce' ),
			'template_id' => 42,
			'frequency'   => 'daily',
			'is_active'   => '0',
			'topic'       => 'Inactive topic',
		);
		$_REQUEST = $_POST;

		$this->scheduler->expects( $this->once() )
			->method( 'save_schedule' )
			->with(
				$this->callback(
					function ( $data ) {
						return isset( $data['is_active'] )
							&& 0 === $data['is_active']
							&& 42 === $data['template_id']
							&& 'daily' === $data['frequency'];
					}
				)
			)
			->willReturn( 99 );

		$response = $this->call_ajax( array( $this->controller, 'ajax_save_schedule' ) );

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 99, $response['data']['schedule_id'] );
	}
	public function test_ajax_save_schedule_passes_posted_campaign_id() {
		wp_set_current_user( $this->admin_user_id );

		$campaign_id = AIPS_Campaigns_Repository::instance()->create_campaign( array( 'name' => 'Schedule save campaign' ) );
		$this->assertNotEmpty( $campaign_id );

		$_POST = array(
			'nonce'       => wp_create_nonce( 'aips_ajax_nonce' ),
			'template_id' => 42,
			'frequency'   => 'daily',
			'is_active'   => '1',
			'campaign_id' => (string) $campaign_id,
		);
		$_REQUEST = $_POST;

		$this->scheduler->expects( $this->once() )
			->method( 'save_schedule' )
			->with(
				$this->callback(
					function ( $data ) use ( $campaign_id ) {
						return isset( $data['campaign_id'] ) && (int) $campaign_id === $data['campaign_id'];
					}
				)
			)
			->willReturn( 100 );

		$response = $this->call_ajax( array( $this->controller, 'ajax_save_schedule' ) );

		$this->assertTrue( $response['success'] );
	}

	public function test_ajax_save_schedule_omits_campaign_id_when_not_posted() {
		wp_set_current_user( $this->admin_user_id );

		$_POST = array(
			'nonce'       => wp_create_nonce( 'aips_ajax_nonce' ),
			'template_id' => 42,
			'frequency'   => 'daily',
			'is_active'   => '1',
		);
		$_REQUEST = $_POST;

		$this->scheduler->expects( $this->once() )
			->method( 'save_schedule' )
			->with(
				$this->callback(
					function ( $data ) {
						return ! array_key_exists( 'campaign_id', $data );
					}
				)
			)
			->willReturn( 101 );

		$response = $this->call_ajax( array( $this->controller, 'ajax_save_schedule' ) );

		$this->assertTrue( $response['success'] );
	}

	public function test_ajax_save_schedule_rejects_unknown_campaign() {
		wp_set_current_user( $this->admin_user_id );

		$_POST = array(
			'nonce'       => wp_create_nonce( 'aips_ajax_nonce' ),
			'template_id' => 42,
			'frequency'   => 'daily',
			'is_active'   => '1',
			'campaign_id' => '987654',
		);
		$_REQUEST = $_POST;

		$this->scheduler->expects( $this->never() )->method( 'save_schedule' );

		$response = $this->call_ajax( array( $this->controller, 'ajax_save_schedule' ) );

		$this->assertFalse( $response['success'] );
	}

	public function test_ajax_save_schedule_requires_campaign_for_campaign_rotation() {
		wp_set_current_user( $this->admin_user_id );

		$_POST = array(
			'nonce'            => wp_create_nonce( 'aips_ajax_nonce' ),
			'template_id'      => 42,
			'frequency'        => 'daily',
			'is_active'        => '1',
			'rotation_pattern' => 'campaign_rotate',
			'campaign_id'      => '0',
		);
		$_REQUEST = $_POST;

		$this->scheduler->expects( $this->never() )->method( 'save_schedule' );

		$response = $this->call_ajax( array( $this->controller, 'ajax_save_schedule' ) );

		$this->assertFalse( $response['success'] );
	}
}
